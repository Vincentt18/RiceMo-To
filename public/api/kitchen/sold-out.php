<?php
declare(strict_types=1);
require_once __DIR__ . '/../../../src/includes/bootstrap.php';

// Kitchen board → Sold out (MenuSoldOutService).
//   GET:  {"items": [{"kind","id","name","category","sold_out","back_label"}]}  dishes, then add-ons
//   POST {"kind": "dish"|"addon" (default dish), "item_id", "sold_out": true|false}: {"ok": true, "item": {...}}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    require_api_role(['staff', 'admin']);
    api_respond(static fn (): array => ['items' => (new MenuSoldOutService(db()))->items()], 'Could not load the menu');
}

$user = api_post_endpoint(['staff', 'admin']);
require_api_ability($user, StaffAccess::KITCHEN); // cooks (and kitchen-and-counter staff), not cashiers
$data = read_json();
$itemId = filter_var($data['item_id'] ?? null, FILTER_VALIDATE_INT);
$soldOut = $data['sold_out'] ?? null;
$kind = $data['kind'] ?? 'dish';

api_respond(static function () use ($user, $itemId, $soldOut, $kind): array {
    if ($itemId === false || $itemId < 1 || !is_bool($soldOut) || !is_string($kind)) {
        throw new InvalidArgumentException('Choose a dish and whether it is sold out');
    }
    return ['ok' => true, 'item' => (new MenuSoldOutService(db()))->set((int)$user['id'], $kind, $itemId, $soldOut)];
}, 'Could not update the dish');
