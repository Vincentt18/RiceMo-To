<?php
declare(strict_types=1);
require_once __DIR__ . '/../../../src/includes/bootstrap.php';

$user = require_api_role(['customer', 'staff', 'admin']);
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(['error' => 'Method not allowed'], 405);
}
verify_csrf();
$pdo = db();
try {
    $retryAfter = (new PublicApiRateLimiter($pdo))->consume(
        'order-create',
        client_ip(),
        20
    );
    if ($retryAfter !== null) {
        header('Retry-After: ' . $retryAfter);
        json_response(['error' => 'Too many order requests. Please wait a moment and try again.'], 429);
    }
} catch (Throwable $e) {
    report_error($e);
    json_response(['error' => 'Unable to place order right now'], 503);
}
// Free stock still held by abandoned online orders before this order checks availability.
expire_unpaid_online_orders($pdo);
$data = read_json();
if ($user['role'] === 'customer' && ($data['accept_legal'] ?? false) !== true) {
    json_response(['error' => 'Please accept the Privacy Notice and Terms to place your order.'], 422);
}
$items = $data['items'] ?? [];
if (!is_array($items) || !$items || count($items) > 40) {
    json_response(['error' => 'Add at least one menu item'], 422);
}

$type = $data['order_type'] ?? 'delivery';
$payment = $data['payment_method'] ?? 'cod';
if (!in_array($type, ['delivery', 'takeout', 'dine_in'], true) || !in_array($payment, ['cod', 'sandbox', 'online'], true)) {
    json_response(['error' => 'Invalid order or payment type'], 422);
}
if ($payment === 'online' && (!PayMongoService::enabled() || $user['role'] !== 'customer')) {
    json_response(['error' => 'Online payment is not available right now. Please choose cash.'], 422);
}
$sandboxEnabled = payment_sandbox_enabled();
if ($payment === 'sandbox' && !$sandboxEnabled) {
    json_response(['error' => 'Demo online payment is disabled'], 422);
}
$name = trim((string)($data['customer_name'] ?? $user['name']));
$phoneInput = trim((string)($data['customer_phone'] ?? ''));
if ($name === '' || strlen($name) > 120) {
    json_response(['error' => 'A valid customer name and phone number are required'], 422);
}
try {
    $phone = CheckoutQuoteService::normalizePhilippinePhone($phoneInput);
} catch (InvalidArgumentException $e) {
    json_response(['error' => $e->getMessage(), 'field' => 'customer_phone'], 422);
}

$quoteService = new CheckoutQuoteService($pdo);
try {
    $preparedDelivery = $quoteService->prepareDelivery($data, true);
    $pdo->beginTransaction();
    $store = $pdo->query('SELECT is_open, open_time, close_time, business_hours FROM store_settings WHERE id=1 LOCK IN SHARE MODE')->fetch();
    if (!$store || !store_is_effectively_open($store)) {
        $hours = $store ? store_hours_label($store) : '';
        $message = 'The store is currently closed';
        if ($hours !== '') {
            $message .= ' (Business hours: ' . $hours . ')';
        }
        throw new DomainException($message);
    }
    $promoUserId = $user['role'] === 'customer' ? (int)$user['id'] : null;
    $quote = $quoteService->quote($data, $preparedDelivery, $promoUserId);
    $subtotal = $quote['subtotal'];
    $deliveryFee = $quote['delivery_fee'] ?? '0.00';
    $distance = $quote['distance_km'];
    // The road route the fee was based on, shown to the rider and the customer later.
    $routeJson = $type === 'delivery' && $quote['delivery_lat'] !== null
        ? DeliveryService::encodeRoute($quote['route_path'] ?? null, $quote['duration_minutes'] ?? null)
        : null;
    $lat = $quote['delivery_lat'];
    $lng = $quote['delivery_lng'];
    $deliveryAddress = $type === 'delivery' ? $quote['delivery_address'] : null;
    $discount = $quote['discount'];
    $promoCode = $quote['promo_code'];
    $total = $quote['total'];
    $notes = trim((string)($data['notes'] ?? ''));
    $landmark = $type === 'delivery' ? trim((string)($data['landmark_instructions'] ?? '')) : '';
    if (strlen($notes) > 500 || strlen($landmark) > 300) {
        throw new InvalidArgumentException('Notes must be 500 characters or fewer and delivery instructions 300 characters or fewer');
    }
    $savedNotes = implode("\n", array_filter([
        $landmark !== '' ? 'Landmark / delivery instructions: ' . $landmark : '',
        $notes !== '' ? 'Kitchen notes: ' . $notes : '',
    ]));
    if (strlen($savedNotes) > 500) {
        throw new InvalidArgumentException('Combined delivery instructions and kitchen notes must be 500 characters or fewer');
    }
    $paymentStatus = $payment === 'sandbox' && $sandboxEnabled ? 'paid' : 'unpaid';
    if (in_array($user['role'], ['staff','admin'], true) && !empty($data['pos_cash'])) {
        $cashReceived = $data['cash_received'] ?? null;
        if (!is_string($cashReceived) && !is_int($cashReceived) && !is_float($cashReceived)) {
            throw new InvalidArgumentException('Enter a valid cash amount.');
        }
        if ($payment !== 'cod' || Money::toCents((string)$cashReceived) < Money::toCents((string)$total)) {
            throw new InvalidArgumentException('Cash received must cover the order total');
        }
        $paymentStatus = 'paid';
    }
    $number = 'RM' . date('ymd') . strtoupper(bin2hex(random_bytes(3)));
    $stmt = $pdo->prepare('INSERT INTO orders (order_number,user_id,created_by,order_type,payment_method,payment_status,subtotal,discount,delivery_fee,total,promo_code,customer_name,customer_phone,delivery_address,delivery_lat,delivery_lng,delivery_distance_km,delivery_route_json,notes) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
    $stmt->execute([$number, $user['role'] === 'customer' ? $user['id'] : null, $user['role'] !== 'customer' ? $user['id'] : null, $type, $payment, $paymentStatus, $subtotal, $discount, $deliveryFee, $total, $promoCode ?: null, $name, $phone, $deliveryAddress, $type === 'delivery' ? $lat : null, $type === 'delivery' ? $lng : null, $distance, $routeJson, $savedNotes]);
    $orderId = (int)$pdo->lastInsertId();
    $insertItem = $pdo->prepare('INSERT INTO order_items (order_id,menu_item_id,item_name,quantity,unit_price,line_total,options_json) VALUES (?,?,?,?,?,?,?)');
    foreach ($quote['lines'] as $line) {
        $insertItem->execute([$orderId, $line['id'], $line['name'], $line['quantity'], $line['unit_price'], $line['line_total'], json_encode($line['options'])]);
    }
    try {
        $inventory = new InventoryService($pdo);
        $inventory->assertOrderIngredientsAboveThreshold($orderId);
        $inventory->deductForOrder($orderId, (int)$user['id'], 'Order placed; stock reserved');
    } catch (InventoryException $e) {
        throw new DomainException($e->getMessage(), 0, $e);
    }
    $pdo->prepare("INSERT INTO order_status_history (order_id,status,changed_by) VALUES (?,'pending',?)")->execute([$orderId, $user['id']]);
    $pdo->prepare("INSERT INTO activity_logs (user_id,action,entity_type,entity_id) VALUES (?,'order_created','order',?)")->execute([$user['id'], $orderId]);
    if ($user['role'] === 'customer') {
        record_policy_acceptance($pdo, (int)$user['id'], 'checkout', $orderId);
    }
    $pdo->commit();
    $trackingUrl = '/customer/orders.php?number=' . rawurlencode($number);
    if ($payment === 'online') {
        // Send the customer to PayMongo. If no payment page can be made, undo the order so
        // nothing is left waiting for a payment that can't happen.
        try {
            $paymentUrl = (new PayMongoService($pdo))->createCheckout($orderId);
        } catch (Throwable $e) {
            $friendly = $e instanceof DomainException ? $e->getMessage() : 'Online payment is unavailable right now. Please try again or choose cash.';
            if (!$e instanceof DomainException) report_error($e);
            $pdo->beginTransaction();
            (new InventoryService($pdo))->restoreForOrder($orderId, (int)$user['id']);
            $pdo->prepare("UPDATE orders SET status='cancelled',cancelled_at=NOW() WHERE id=?")->execute([$orderId]);
            $pdo->prepare("INSERT INTO order_status_history (order_id,status,changed_by) VALUES (?,'cancelled',NULL)")->execute([$orderId]);
            $pdo->prepare("INSERT INTO activity_logs (user_id,action,entity_type,entity_id) VALUES (?,'online_checkout_failed','order',?)")->execute([$user['id'], $orderId]);
            $pdo->commit();
            json_response(['error' => $friendly], 502);
        }
        json_response(['ok' => true, 'order_number' => $number, 'total' => $total, 'tracking_url' => $trackingUrl, 'payment_url' => $paymentUrl], 201);
    }
    json_response(['ok' => true, 'order_number' => $number, 'total' => $total, 'tracking_url' => $trackingUrl], 201);
} catch (InvalidArgumentException|DomainException $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    json_response(['error' => $e->getMessage()], 422);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    report_error($e);
    json_response(['error' => 'Unable to place order right now'], 500);
}
