<?php
declare(strict_types=1);
require_once __DIR__ . '/../../../src/includes/bootstrap.php';

// A rider's completed deliveries.
//   ?period=today|week|month|all  (week = last 7 days, month = last 30 days; default week)
//   ?offset=N                     (pages of 20, newest first)
$rider = require_api_role(['rider']);
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    json_response(['error' => 'Method not allowed'], 405);
}

$periods = [
    'today' => 'o.completed_at >= CURDATE()',
    'week' => 'o.completed_at >= CURDATE() - INTERVAL 6 DAY',
    'month' => 'o.completed_at >= CURDATE() - INTERVAL 29 DAY',
    'all' => '1=1',
];
$period = (string)($_GET['period'] ?? 'week');
if (!isset($periods[$period])) $period = 'week';
$offset = filter_var($_GET['offset'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 10000]]);
if ($offset === false) $offset = 0;
$pageSize = 20;
$riderId = (int)$rider['id'];
// $periods values are fixed strings above, never user input.
$where = "o.rider_id=? AND o.order_type='delivery' AND o.status='completed' AND " . $periods[$period];
// Latest dispatch, so a reassigned delivery is timed from when this rider got it.
$dispatchedAt = "(SELECT MAX(h.created_at) FROM order_status_history h WHERE h.order_id=o.id AND h.status='out_for_delivery')";

try {
    $pdo = db();
    $deliveriesStmt = $pdo->prepare(
        "SELECT o.id,o.order_number,o.customer_name,o.delivery_address,o.total,o.payment_method,o.paid_via,o.completed_at,p.cod_remitted_at,(p.image_path<>'') AS has_photo,
                $dispatchedAt AS dispatched_at,
                (SELECT COALESCE(SUM(oi.quantity),0) FROM order_items oi WHERE oi.order_id=o.id) AS item_count
         FROM orders o
         JOIN delivery_proofs p ON p.order_id=o.id AND p.rider_id=o.rider_id
         WHERE $where
         ORDER BY o.completed_at DESC,o.id DESC
         LIMIT " . ($pageSize + 1) . " OFFSET " . (int)$offset
    );
    $deliveriesStmt->execute([$riderId]);
    $rows = $deliveriesStmt->fetchAll();
    $hasMore = count($rows) > $pageSize;
    $deliveries = array_map(static function (array $row): array {
        $minutes = null;
        if ($row['dispatched_at'] && $row['completed_at']) {
            $seconds = strtotime((string)$row['completed_at']) - strtotime((string)$row['dispatched_at']);
            if ($seconds >= 0) $minutes = (int)round($seconds / 60);
        }
        $row['item_count'] = (int)$row['item_count'];
        $row['has_photo'] = (bool)$row['has_photo']; // false once deleted after DeliveryProofRetention::KEEP_DAYS days
        $row['delivery_minutes'] = $minutes;
        return $row;
    }, array_slice($rows, 0, $pageSize));

    $summaryStmt = $pdo->prepare(
        "SELECT COUNT(*) AS completed_count,
                AVG(TIMESTAMPDIFF(MINUTE, $dispatchedAt, o.completed_at)) AS avg_minutes,
                COALESCE(SUM(CASE WHEN o.payment_method='cod' AND o.paid_via IS NULL THEN o.total ELSE 0 END),0) AS cash_collected
         FROM orders o
         JOIN delivery_proofs p ON p.order_id=o.id AND p.rider_id=o.rider_id
         WHERE $where"
    );
    $summaryStmt->execute([$riderId]);
    $summary = $summaryStmt->fetch() ?: [];

    // Cash still to hand over is about every delivery, not just the chosen period.
    $dueStmt = $pdo->prepare(
        "SELECT COALESCE(SUM(o.total),0) AS cod_due, COUNT(*) AS cod_due_count
         FROM orders o
         JOIN delivery_proofs p ON p.order_id=o.id AND p.rider_id=o.rider_id
         WHERE o.rider_id=? AND o.order_type='delivery' AND o.status='completed' AND o.payment_method='cod' AND o.paid_via IS NULL AND p.cod_remitted_at IS NULL"
    );
    $dueStmt->execute([$riderId]);
    $due = $dueStmt->fetch() ?: [];

    json_response([
        'period' => $period,
        'offset' => $offset,
        'has_more' => $hasMore,
        'deliveries' => $deliveries,
        'summary' => [
            'completed_count' => (int)($summary['completed_count'] ?? 0),
            'avg_minutes' => isset($summary['avg_minutes']) ? (int)round((float)$summary['avg_minutes']) : null,
            'cash_collected' => round((float)($summary['cash_collected'] ?? 0), 2),
            'cod_due' => round((float)($due['cod_due'] ?? 0), 2),
            'cod_due_count' => (int)($due['cod_due_count'] ?? 0),
        ],
    ]);
} catch (Throwable $e) {
    report_error($e);
    json_response(['error' => 'Delivery history is temporarily unavailable'], 500);
}
