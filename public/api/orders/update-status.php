<?php
declare(strict_types=1);
require_once __DIR__ . '/../../../src/includes/bootstrap.php';
require_once __DIR__ . '/../../../src/includes/rider_availability.php';

// Kitchen board only. Riders finish deliveries with the proof-of-delivery form (api/deliveries/complete.php).
$user = require_api_role(['staff', 'admin']);
if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_response(['error' => 'Method not allowed'], 405);
verify_csrf();
$data = read_json();
$orderId = filter_var($data['order_id'] ?? null, FILTER_VALIDATE_INT);
$next = (string)($data['status'] ?? '');
if (!$orderId || !in_array($next, ['confirmed','preparing','ready','out_for_delivery','completed','cancelled'], true)) {
    json_response(['error' => 'Invalid order status'], 422);
}
$pdo = db();
// An online order paid while PayMongo's webhook couldn't reach us: ask PayMongo before deciding
// (outside the transaction, so no order row stays locked during the network call).
if ($next !== 'cancelled' && PayMongoService::enabled()) {
    try {
        $check = $pdo->prepare("SELECT 1 FROM orders WHERE id=? AND payment_method='online' AND payment_status='unpaid'");
        $check->execute([$orderId]);
        if ($check->fetchColumn()) (new PayMongoService($pdo))->syncOrder((int)$orderId);
    } catch (Throwable $e) {
        error_log('PayMongo check before status change failed: ' . $e->getMessage());
    }
}
try {
    $pdo->beginTransaction();
    $stmt = $pdo->prepare('SELECT * FROM orders WHERE id=? FOR UPDATE');
    $stmt->execute([$orderId]);
    $order = $stmt->fetch();
    if (!$order) throw new DomainException('Order not found');
    $riderId = $order['rider_id'] !== null ? (int)$order['rider_id'] : null;
    $requestedRider = filter_var($data['rider_id'] ?? null, FILTER_VALIDATE_INT) ?: null;
    // Validates the change (see src/services/OrderStatusRules.php, covered by tests).
    $plan = OrderStatusRules::plan((string)$order['order_type'], (string)$order['status'], (string)$order['payment_method'], $next, $riderId, $requestedRider, (string)$order['payment_status']);
    $isReassign = $plan['is_reassign'];
    $markPaid = $plan['mark_paid'];

    if ($next === 'confirmed') {
        $inventory = new InventoryService($pdo);
        if (!$inventory->hasDeductionsForOrder((int)$orderId)) {
            try {
                $inventory->deductForOrder((int)$orderId, (int)$user['id']);
            } catch (InventoryException $e) {
                throw new DomainException($e->getMessage(), 0, $e);
            }
        }
    }
    if ($next === 'cancelled') {
        (new InventoryService($pdo))->restoreForOrder((int)$orderId, (int)$user['id']);
    }
    if ($plan['needs_rider']) {
        // The chosen rider must be able to take a delivery right now.
        $riderStmt = $pdo->prepare('SELECT u.id FROM users u WHERE u.id=? AND ' . RIDER_ASSIGNABLE_SQL);
        $riderStmt->execute([$requestedRider]);
        if (!$riderStmt->fetch()) throw new DomainException('That rider is offline, on a break, or no longer available. Choose another rider.');
        $riderId = $requestedRider;
    }
    $pdo->prepare("UPDATE orders SET status=?,rider_id=?,payment_status=IF(?,'paid',payment_status),confirmed_at=IF(?='confirmed',NOW(),confirmed_at),completed_at=IF(?='completed',NOW(),completed_at),cancelled_at=IF(?='cancelled',NOW(),cancelled_at) WHERE id=?")
        ->execute([$next,$riderId,$markPaid ? 1 : 0,$next,$next,$next,$orderId]);
    $pdo->prepare('INSERT INTO order_status_history (order_id,status,changed_by) VALUES (?,?,?)')->execute([$orderId,$next,$user['id']]);
    if ($isReassign) {
        $pdo->prepare("INSERT INTO activity_logs (user_id,action,entity_type,entity_id,details_json) VALUES (?,'order_rider_reassigned','order',?,JSON_OBJECT('from_rider',?,'to_rider',?))")
            ->execute([$user['id'],$orderId,$order['rider_id'],$riderId]);
    } else {
        $pdo->prepare('INSERT INTO activity_logs (user_id,action,entity_type,entity_id) VALUES (?,?,?,?)')->execute([$user['id'],'order_status_'.$next,'order',$orderId]);
    }
    $pdo->commit();
    $response = ['ok' => true, 'status' => $next];
    // A cancelled order that was paid online gets its money back automatically.
    if ($next === 'cancelled' && $order['payment_method'] === 'online' && $order['payment_status'] === 'paid') {
        $refunded = (new PayMongoService($pdo))->refund((int)$orderId, (int)$user['id'], 'Cancelled by the store');
        $response['notice'] = $refunded
            ? 'The online payment of ₱' . Money::display((string)$order['total']) . ' is being refunded to the customer.'
            : 'The online payment could not be refunded automatically. An admin can finish it from the dashboard.';
    }
    if (!$isReassign) OrderNotificationService::queue((int)$orderId, $next);
    json_response($response);
} catch (DomainException $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    json_response(['error' => $e->getMessage()], 422);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    report_error($e);
    json_response(['error' => 'Unable to update order'], 500);
}
