<?php
declare(strict_types=1);
require_once __DIR__ . '/../../../src/includes/bootstrap.php';

// POST {"order_id","status","rider_id"?}: the kitchen board moves an order on (OrderService::changeStatus).
// Riders finish deliveries with the proof-of-delivery form (api/deliveries/complete.php) instead.
// Staff positions (StaffAccess): Start preparing / Mark ready need the kitchen; Complete, Dispatch,
// Reassign and Cancel need the counter; accepting a new order is open to both.
$user = api_post_endpoint(['staff', 'admin']);
$data = read_json();
$orderId = filter_var($data['order_id'] ?? null, FILTER_VALIDATE_INT);
$requestedRider = filter_var($data['rider_id'] ?? null, FILTER_VALIDATE_INT) ?: null;
$ability = StaffAccess::abilityForStatus((string)($data['status'] ?? ''));
if ($ability !== null) {
    require_api_ability($user, $ability);
}

api_respond(
    static fn (): array => ['ok' => true] + (new OrderService(db()))->changeStatus($user, $orderId ?: 0, (string)($data['status'] ?? ''), $requestedRider),
    'Unable to update order'
);
