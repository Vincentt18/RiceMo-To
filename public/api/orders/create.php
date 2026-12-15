<?php
declare(strict_types=1);
require_once __DIR__ . '/../../../src/includes/bootstrap.php';

// POST: place an order from checkout or the counter. The work is in OrderService::place().
$user = api_post_endpoint(['customer', 'staff', 'admin']);
if ($user['role'] !== 'customer') {
    require_api_ability($user, StaffAccess::COUNTER); // a counter sale: not for cooks
}
$pdo = db();
try {
    $retryAfter = (new PublicApiRateLimiter($pdo))->consume('order-create', client_ip(), 20);
} catch (Throwable $e) {
    report_error($e);
    json_response(['error' => 'Unable to place order right now'], 503);
}
if ($retryAfter !== null) {
    header('Retry-After: ' . $retryAfter);
    json_response(['error' => 'Too many order requests. Please wait a moment and try again.'], 429);
}
$data = read_json();

api_respond(static function () use ($pdo, $user, $data): array {
    $order = (new OrderService($pdo))->place($user, $data);
    $response = ['ok' => true, 'order_number' => $order['order_number'], 'total' => $order['total'], 'tracking_url' => $order['tracking_url']];
    if ($order['payment_url'] !== null) {
        $response['payment_url'] = $order['payment_url'];
    }
    return $response;
}, 'Unable to place order right now', 201);
