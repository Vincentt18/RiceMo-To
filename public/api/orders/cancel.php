<?php
declare(strict_types=1);
require_once __DIR__ . '/../../../src/includes/bootstrap.php';

$user = require_api_role(['customer']);
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(['error' => 'Method not allowed'], 405);
}
verify_csrf();
$data = read_json();
$orderNumber = trim((string)($data['order_number'] ?? ''));
if ($orderNumber === '' || strlen($orderNumber) > 24) {
    json_response(['error' => 'Choose an order to cancel.'], 400);
}

$pdo = db();
try {
    $pdo->beginTransaction();
    $stmt = $pdo->prepare('SELECT id,status,payment_method,payment_status FROM orders WHERE order_number=? AND user_id=? FOR UPDATE');
    $stmt->execute([$orderNumber, (int)$user['id']]);
    $order = $stmt->fetch();
    if (!$order) {
        $pdo->rollBack();
        json_response(['error' => 'That order could not be found in your account.'], 404);
    }
    if ($order['status'] !== 'pending') {
        throw new DomainException('This order can only be cancelled while it is pending. Please contact the store for help.');
    }

    $orderId = (int)$order['id'];
    (new InventoryService($pdo))->restoreForOrder($orderId, (int)$user['id']);
    $pdo->prepare("UPDATE orders SET status='cancelled',cancelled_at=NOW() WHERE id=? AND status='pending'")
        ->execute([$orderId]);
    $pdo->prepare("INSERT INTO order_status_history (order_id,status,changed_by) VALUES (?,'cancelled',?)")
        ->execute([$orderId, (int)$user['id']]);
    $pdo->prepare("INSERT INTO activity_logs (user_id,action,entity_type,entity_id) VALUES (?,'order_cancelled_by_customer','order',?)")
        ->execute([(int)$user['id'], $orderId]);
    $pdo->commit();
    $response = ['ok' => true, 'status' => 'cancelled'];
    // Paid online already: the money goes back automatically (or an admin finishes it from the dashboard).
    if ($order['payment_method'] === 'online' && $order['payment_status'] === 'paid') {
        $refunded = (new PayMongoService($pdo))->refund($orderId, (int)$user['id'], 'Cancelled by the customer');
        $response['payment_status'] = $refunded ? 'refunded' : 'paid';
        $response['message'] = $refunded
            ? 'Your order was cancelled and your payment is being refunded. Refunds usually appear within 5 to 10 business days.'
            : 'Your order was cancelled. We will refund your online payment shortly.';
    }
    json_response($response);
} catch (DomainException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    json_response(['error' => $e->getMessage()], 422);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    report_error($e);
    json_response(['error' => 'Unable to cancel this order right now. Please try again.'], 500);
}
