<?php
declare(strict_types=1);
require_once __DIR__ . '/../../../src/includes/bootstrap.php';

// POST {"order_id"}: an admin confirms the rider handed over the cash for a completed COD delivery.
$admin = api_post_endpoint(['admin']);
$data = read_json();
$orderId = filter_var($data['order_id'] ?? null, FILTER_VALIDATE_INT);
if (!$orderId) json_response(['error' => 'A valid order is required'], 422);

api_respond(static function () use ($admin, $orderId): array {
    $pdo = db();
    Transaction::run($pdo, static function () use ($pdo, $admin, $orderId): void {
        $stmt = $pdo->prepare('SELECT o.id,o.payment_method,o.paid_via,o.status,p.cod_remitted_at FROM orders o JOIN delivery_proofs p ON p.order_id=o.id WHERE o.id=? FOR UPDATE');
        $stmt->execute([$orderId]);
        $order = $stmt->fetch();
        if (!$order || $order['payment_method'] !== 'cod' || $order['paid_via'] !== null || $order['status'] !== 'completed') throw new DomainException('This order is not awaiting COD remittance');
        if ($order['cod_remitted_at'] !== null) throw new DomainException('Remittance has already been confirmed');
        $pdo->prepare('UPDATE delivery_proofs SET cod_remitted_at=NOW() WHERE order_id=?')->execute([$orderId]);
        $pdo->prepare("INSERT INTO activity_logs (user_id,action,entity_type,entity_id) VALUES (?,'cod_remittance_confirmed','order',?)")->execute([$admin['id'], $orderId]);
    });
    return ['ok' => true];
}, 'Unable to confirm remittance');
