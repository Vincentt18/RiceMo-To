<?php
declare(strict_types=1);
require_once __DIR__ . '/../../../src/includes/bootstrap.php';

// Track Order asks this after the customer returns from PayMongo (works even when webhooks can't reach the site).
$user = require_api_role(['customer']);
if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_response(['error' => 'Method not allowed'], 405);
verify_csrf();
$data = read_json();
$orderNumber = strtoupper(trim((string)($data['order_number'] ?? '')));
if ($orderNumber === '' || strlen($orderNumber) > 24) json_response(['error' => 'Choose an order.'], 422);
$pdo = db();
try {
    $retryAfter = (new PublicApiRateLimiter($pdo))->consume('payment-status', client_ip(), 20);
    if ($retryAfter !== null) {
        header('Retry-After: ' . $retryAfter);
        json_response(['error' => 'Too many checks. Please wait a moment.'], 429);
    }
    $stmt = $pdo->prepare("SELECT id,payment_status FROM orders WHERE order_number=? AND user_id=? AND payment_method='online'");
    $stmt->execute([$orderNumber, (int)$user['id']]);
    $order = $stmt->fetch();
    if (!$order) json_response(['error' => 'That order could not be found in your account.'], 404);
    if ($order['payment_status'] === 'unpaid' && PayMongoService::enabled()) {
        (new PayMongoService($pdo))->syncOrder((int)$order['id']);
        $stmt->execute([$orderNumber, (int)$user['id']]);
        $order = $stmt->fetch();
    }
    json_response(['ok' => true, 'payment_status' => $order['payment_status']]);
} catch (Throwable $e) {
    report_error($e);
    json_response(['error' => 'We could not check your payment just now. It will update shortly.'], 502);
}
