<?php
declare(strict_types=1);
require_once __DIR__ . '/../../../src/includes/bootstrap.php';

// "Order again": returns the meals from a past order at today's prices, ready for the cart.
// Meals no longer on the menu are skipped, and add-ons no longer offered are left off;
// both are listed so the customer knows what changed.
$user = api_post_endpoint(['customer']);
$data = read_json();
$orderNumber = trim((string)($data['order_number'] ?? ''));
if ($orderNumber === '' || strlen($orderNumber) > 24) {
    json_response(['error' => 'Choose an order to reorder'], 400);
}

$pdo = db();
try {
    $orderStmt = $pdo->prepare('SELECT id,order_type FROM orders WHERE order_number=? AND user_id=?');
    $orderStmt->execute([$orderNumber, (int)$user['id']]);
    $order = $orderStmt->fetch();
    if (!$order) {
        json_response(['error' => 'That order could not be found in your account.'], 404);
    }

    $itemStmt = $pdo->prepare('SELECT menu_item_id,item_name,quantity,options_json FROM order_items WHERE order_id=? ORDER BY id');
    $itemStmt->execute([(int)$order['id']]);
    $menuStmt = $pdo->prepare('SELECT is_available AND ' . MenuRepository::notSoldOutSql('menu_items') . ' AS is_available, EXISTS(SELECT 1 FROM recipes WHERE menu_item_id=menu_items.id) AS has_recipe FROM menu_items WHERE id=?');
    $addonStmt = $pdo->prepare('SELECT is_available AND ' . MenuRepository::notSoldOutSql('addons') . ' FROM addons WHERE id=?');

    $items = [];
    $skipped = [];       // meals that can't be ordered now
    $droppedAddons = []; // extras left off meals that were added
    foreach ($itemStmt->fetchAll() as $item) {
        $name = (string)$item['item_name'];
        if ($item['menu_item_id'] === null) {
            $skipped[] = $name;
            continue;
        }
        $menuStmt->execute([(int)$item['menu_item_id']]);
        $menu = $menuStmt->fetch();
        if (!$menu || !(int)$menu['is_available'] || !(int)$menu['has_recipe']) {
            $skipped[] = $name;
            continue;
        }
        $options = json_decode((string)($item['options_json'] ?? '[]'), true);
        $addons = [];
        $spice = 'regular';
        foreach (is_array($options) ? $options : [] as $option) {
            if (!is_array($option)) continue;
            if (isset($option['addon_id'])) {
                $addonStmt->execute([(int)$option['addon_id']]);
                $available = $addonStmt->fetchColumn();
                if ($available !== false && (int)$available === 1) {
                    $addons[] = ['id' => (int)$option['addon_id']];
                } else {
                    $droppedAddons[] = (string)($option['name'] ?? 'an extra');
                }
            }
            // An unknown saved level (e.g. from an older menu) falls back to regular instead of blocking the reorder.
            if (isset($option['spice']) && in_array($option['spice'], ['mild', 'regular', 'extra-hot'], true)) $spice = $option['spice'];
        }
        $items[] = ['id' => (int)$item['menu_item_id'], 'quantity' => (int)$item['quantity'], 'addons' => $addons, 'spice' => $spice];
    }
    if (!$items) {
        json_response(['error' => $skipped
            ? 'None of the meals from this order are on the menu right now. Browse the menu to choose something else.'
            : 'This order has no saved items to reorder.', 'skipped' => array_values(array_unique($skipped))], 422);
    }

    $quoteService = new CheckoutQuoteService($pdo);
    $orderType = (string)$order['order_type'];
    $pdo->beginTransaction(); // the quote reads prices with shared locks
    $quote = $quoteService->quote(['order_type' => $orderType, 'items' => $items], $quoteService->prepareDelivery(['order_type' => $orderType], false));
    $pdo->commit();
    json_response([
        'ok' => true,
        'items' => $quote['lines'],
        'skipped' => array_values(array_unique($skipped)),
        'dropped_addons' => array_values(array_unique($droppedAddons)),
    ]);
} catch (InvalidArgumentException|DomainException $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    json_response(['error' => $e->getMessage()], 422);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    report_error($e);
    json_response(['error' => 'This order could not be reordered right now. Please try again.'], 503);
}
