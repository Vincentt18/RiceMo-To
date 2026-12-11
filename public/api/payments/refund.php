<?php
declare(strict_types=1);
require_once __DIR__ . '/../../../src/includes/bootstrap.php';

// Dashboard → "Online refunds to finish": retry the PayMongo refund, or record one the admin made
// in the PayMongo dashboard.
$admin = require_api_role(['admin']);
if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_response(['error' => 'Method not allowed'], 405);
verify_csrf();
$data = read_json();
$orderId = filter_var($data['order_id'] ?? null, FILTER_VALIDATE_INT);
$action = (string)($data['action'] ?? '');
if (!$orderId || !in_array($action, ['retry', 'mark'], true)) json_response(['error' => 'Choose an order and an action.'], 422);
$pdo = db();
try {
    $stmt = $pdo->prepare("SELECT id FROM orders WHERE id=? AND payment_method='online' AND payment_status='paid' AND status='cancelled'");
    $stmt->execute([$orderId]);
    if (!$stmt->fetchColumn()) json_response(['error' => 'This order has no refund waiting.'], 422);
    $service = new PayMongoService($pdo);
    if ($action === 'mark') {
        $service->markRefunded((int)$orderId, (int)$admin['id']);
        json_response(['ok' => true, 'message' => 'Marked as refunded.']);
    }
    if (!$service->refund((int)$orderId, (int)$admin['id'], 'Cancelled order')) {
        json_response(['error' => 'PayMongo did not accept the refund. Refund it in the PayMongo dashboard, then choose “I refunded it”.'], 502);
    }
    json_response(['ok' => true, 'message' => 'Refund sent.']);
} catch (Throwable $e) {
    report_error($e);
    json_response(['error' => 'Unable to update this refund right now.'], 500);
}
