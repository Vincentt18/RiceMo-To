<?php
declare(strict_types=1);
require_once __DIR__ . '/../../../src/includes/bootstrap.php';

// "Pay now" on Track Order: a new PayMongo page for an online order that is still waiting for payment.
$user = require_api_role(['customer']);
if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_response(['error' => 'Method not allowed'], 405);
verify_csrf();
if (!PayMongoService::enabled()) json_response(['error' => 'Online payment is not available right now.'], 422);
$data = read_json();
$orderNumber = strtoupper(trim((string)($data['order_number'] ?? '')));
if ($orderNumber === '' || strlen($orderNumber) > 24) json_response(['error' => 'Choose an order to pay.'], 422);
$pdo = db();
try {
    $retryAfter = (new PublicApiRateLimiter($pdo))->consume('payment-pay', client_ip(), 10);
    if ($retryAfter !== null) {
        header('Retry-After: ' . $retryAfter);
        json_response(['error' => 'Too many tries. Please wait a moment.'], 429);
    }
    $stmt = $pdo->prepare("SELECT id FROM orders WHERE order_number=? AND user_id=? AND payment_method='online'");
    $stmt->execute([$orderNumber, (int)$user['id']]);
    $orderId = (int)$stmt->fetchColumn();
    if ($orderId === 0) json_response(['error' => 'That order could not be found in your account.'], 404);
    $service = new PayMongoService($pdo);
    // Already paid on an earlier page? Then there is nothing to pay.
    if ($service->syncOrder($orderId)) json_response(['ok' => true, 'payment_status' => 'paid']);
    json_response(['ok' => true, 'payment_url' => $service->createCheckout($orderId)]);
} catch (DomainException $e) {
    json_response(['error' => $e->getMessage()], 422);
} catch (Throwable $e) {
    report_error($e);
    json_response(['error' => 'Online payment is unavailable right now. Please try again in a moment.'], 502);
}
