<?php
declare(strict_types=1);

require_once __DIR__ . '/rider_availability.php';

/**
 * Live alerts for the bell in the admin/kitchen top bar.
 * Each alert: key, level (urgent|attention|info), count, title, detail, href.
 * Only alerts with something to act on are returned, most urgent first.
 */
function admin_notifications(PDO $pdo, string $role): array
{
    $orders = $pdo->query(
        "SELECT
            SUM(status='pending' AND created_at>DATE_SUB(NOW(),INTERVAL 10 MINUTE)) AS new_orders,
            SUM(status IN ('pending','confirmed') AND created_at<=DATE_SUB(NOW(),INTERVAL 10 MINUTE)) AS waiting,
            SUM(status='ready' AND order_type='delivery') AS ready_delivery,
            SUM(status='ready' AND order_type<>'delivery') AS ready_pickup
         FROM orders
         WHERE status IN ('pending','confirmed','ready')"
    )->fetch() ?: [];
    $count = static fn(string $key): int => (int)($orders[$key] ?? 0);
    $plural = static fn(int $n, string $one, string $many): string => $n . ' ' . ($n === 1 ? $one : $many);
    $kitchen = '/staff/kitchen-board.php';
    $alerts = [];

    $waiting = $count('waiting');
    if ($waiting > 0) {
        $alerts[] = ['key' => 'waiting', 'level' => 'urgent', 'count' => $waiting,
            'title' => $plural($waiting, 'order', 'orders') . ' waiting over 10 min',
            'detail' => 'Confirm or start preparing them.', 'href' => $kitchen];
    }

    $readyDelivery = $count('ready_delivery');
    if ($readyDelivery > 0) {
        $assignable = (int)$pdo->query('SELECT COUNT(*) FROM users u WHERE ' . RIDER_ASSIGNABLE_SQL)->fetchColumn();
        $alerts[] = ['key' => 'ready_delivery', 'level' => $assignable > 0 ? 'attention' : 'urgent', 'count' => $readyDelivery,
            'title' => $plural($readyDelivery, 'delivery', 'deliveries') . ' ready for a rider',
            'detail' => $assignable > 0
                ? $plural($assignable, 'rider is', 'riders are') . ' available to assign.'
                : 'No rider is available right now.',
            'href' => $kitchen];
    }

    $newOrders = $count('new_orders');
    if ($newOrders > 0) {
        $alerts[] = ['key' => 'new_orders', 'level' => 'attention', 'count' => $newOrders,
            'title' => $plural($newOrders, 'new order', 'new orders') . ' to confirm',
            'detail' => 'Waiting on the kitchen board.', 'href' => $kitchen];
    }

    $readyPickup = $count('ready_pickup');
    if ($readyPickup > 0) {
        $alerts[] = ['key' => 'ready_pickup', 'level' => 'info', 'count' => $readyPickup,
            'title' => $plural($readyPickup, 'order', 'orders') . ' ready for pickup',
            'detail' => 'Takeout or dine-in orders to hand over.', 'href' => $kitchen];
    }

    if ($role === 'admin') {
        $lowStock = (int)$pdo->query('SELECT COUNT(*) FROM ingredients WHERE quantity<=low_stock_threshold')->fetchColumn();
        if ($lowStock > 0) {
            $alerts[] = ['key' => 'low_stock', 'level' => 'attention', 'count' => $lowStock,
                'title' => $plural($lowStock, 'ingredient', 'ingredients') . ' low on stock',
                'detail' => 'Restock before they run out.', 'href' => '/admin/inventory.php'];
        }
        $cod = $pdo->query("SELECT COUNT(*) AS n, COALESCE(SUM(o.total),0) AS total FROM orders o JOIN delivery_proofs p ON p.order_id=o.id WHERE o.payment_method='cod' AND o.paid_via IS NULL AND o.status='completed' AND p.cod_remitted_at IS NULL")->fetch() ?: [];
        $codCount = (int)($cod['n'] ?? 0);
        if ($codCount > 0) {
            $alerts[] = ['key' => 'cod', 'level' => 'info', 'count' => $codCount,
                'title' => $plural($codCount, 'cash payment', 'cash payments') . ' to collect from riders',
                'detail' => '₱' . Money::display((string)($cod['total'] ?? '0')) . ' not yet remitted.',
                'href' => '/admin/dashboard.php#cod-remittance'];
        }
        // Online payments to give back (paid, then cancelled, automatic refund failed).
        $refunds = (int)$pdo->query("SELECT COUNT(*) FROM orders WHERE payment_method='online' AND payment_status='paid' AND status='cancelled'")->fetchColumn();
        if ($refunds > 0) {
            $alerts[] = ['key' => 'refunds', 'level' => 'urgent', 'count' => $refunds,
                'title' => $plural($refunds, 'online refund', 'online refunds') . ' to finish',
                'detail' => 'Paid online, then cancelled.', 'href' => '/admin/dashboard.php#online-refunds'];
        }
        // Shifts left open too long: someone probably forgot to time out. Kept separate so a
        // database that hasn't been upgraded yet (no staff_shifts table) doesn't break the bell.
        try {
            $longShifts = (int)$pdo->query('SELECT COUNT(*) FROM staff_shifts WHERE clock_out_at IS NULL AND clock_in_at < NOW() - INTERVAL ' . (int)ShiftService::LONG_SHIFT_HOURS . ' HOUR')->fetchColumn();
        } catch (Throwable) {
            $longShifts = 0;
        }
        if ($longShifts > 0) {
            $alerts[] = ['key' => 'long_shifts', 'level' => 'info', 'count' => $longShifts,
                'title' => $plural($longShifts, 'shift', 'shifts') . ' open over ' . ShiftService::LONG_SHIFT_HOURS . ' hours',
                'detail' => 'Someone may have forgotten to time out.', 'href' => '/admin/staff.php'];
        }
    }

    $rank = ['urgent' => 0, 'attention' => 1, 'info' => 2];
    usort($alerts, static fn(array $a, array $b): int => $rank[$a['level']] <=> $rank[$b['level']]);
    // The badge counts things someone needs to act on now (not info-only alerts).
    $badge = 0;
    foreach ($alerts as $alert) {
        if ($alert['level'] !== 'info') $badge += $alert['count'];
    }
    return ['alerts' => $alerts, 'badge' => $badge];
}
