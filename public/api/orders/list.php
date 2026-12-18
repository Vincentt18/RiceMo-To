<?php
declare(strict_types=1);
require_once __DIR__ . '/../../../src/includes/bootstrap.php';
require_once __DIR__ . '/../../../src/includes/rider_availability.php';
$user = require_api_role(['customer','staff','admin','rider']);
try {
    // The kitchen board, Track Order and the rider app all refresh this list: a good moment to cancel
    // online orders left unpaid for 30 minutes (each is checked with PayMongo first) and return their
    // stock. It runs at most once a minute site-wide, so it works even when no staff are signed in.
    expire_unpaid_online_orders(db());
    $params = [];
    $where = '';
    if ($user['role'] === 'customer') { $where = 'WHERE o.user_id=?'; $params[] = $user['id']; }
    elseif ($user['role'] === 'rider') { $where = "WHERE o.rider_id=? AND o.status='out_for_delivery'"; $params[] = $user['id']; }
    else { $where = "WHERE o.status NOT IN ('completed','cancelled')"; }
    $stmt = db()->prepare("SELECT o.id,o.order_number,o.status,o.order_type,o.confirmed_at,o.kitchen_ticket_printed_at,o.rider_id,o.total,o.payment_method,o.payment_status,o.paid_via,o.customer_name,o.customer_phone,o.delivery_address,o.delivery_lat,o.delivery_lng,o.delivery_distance_km,o.delivery_route_json,o.created_at,o.completed_at,u.name AS rider_name,dt.label AS table_label FROM orders o LEFT JOIN users u ON u.id=o.rider_id LEFT JOIN table_sessions ts ON ts.id=o.table_session_id LEFT JOIN dining_tables dt ON dt.id=ts.table_id $where ORDER BY o.created_at DESC LIMIT 100");
    $stmt->execute($params);
    $orders = $stmt->fetchAll();
    if ($orders) {
        $ids = array_map(static fn(array $order): int => (int)$order['id'], $orders);
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $itemStmt = db()->prepare("SELECT oi.order_id,oi.menu_item_id,oi.item_name,oi.quantity,oi.unit_price,oi.options_json,mi.image_url FROM order_items oi LEFT JOIN menu_items mi ON mi.id=oi.menu_item_id WHERE oi.order_id IN ($placeholders)");
        $itemStmt->execute($ids);
        $itemsByOrder = [];
        foreach ($itemStmt->fetchAll() as $item) $itemsByOrder[(int)$item['order_id']][] = $item;
        $historyStmt = db()->prepare("SELECT order_id,status,created_at FROM order_status_history WHERE order_id IN ($placeholders) ORDER BY created_at");
        $historyStmt->execute($ids);
        $historyByOrder = [];
        foreach ($historyStmt->fetchAll() as $entry) $historyByOrder[(int)$entry['order_id']][] = $entry;
        // Customers see their own rating and whether they can still rate (14 days after completion).
        $ratings = $user['role'] === 'customer' ? (new OrderRatingService(db()))->forOrders($ids) : [];
        $now = new DateTimeImmutable();
        foreach ($orders as &$order) {
            $orderId = (int)$order['id'];
            $order['items'] = $itemsByOrder[$orderId] ?? [];
            $order['history'] = $historyByOrder[$orderId] ?? [];
            // Route map for riders and for customers whose order is on the way.
            $showRoute = $order['order_type'] === 'delivery' && $order['delivery_lat'] !== null && $order['delivery_lng'] !== null
                && ($user['role'] !== 'customer' || $order['status'] === 'out_for_delivery');
            $order['route'] = $showRoute ? order_route_for_map($order) : null;
            unset($order['delivery_route_json']);
            if ($user['role'] === 'customer') {
                $order['rating'] = $ratings[$orderId] ?? null;
                $order['can_rate'] = OrderRatingService::canRate((string)$order['status'], $order['completed_at'], (string)$order['created_at'], $now);
            }
            // Customers see only the rider's first name.
            if ($user['role'] === 'customer' && $order['rider_name'] !== null) {
                $order['rider_name'] = strtok(trim((string)$order['rider_name']), ' ') ?: null;
            }
        }
        unset($order);
    }
    // The server clock, so the kitchen board's auto-print can compare times without trusting the device clock.
    $response = ['orders' => $orders, 'server_time' => (new DateTimeImmutable())->format(DATE_ATOM)];
    $store = db()->query('SELECT latitude,longitude FROM store_settings WHERE id=1')->fetch();
    if ($store) $response['store'] = ['lat' => (float)$store['latitude'], 'lng' => (float)$store['longitude']];
    if (in_array($user['role'], ['staff','admin'], true)) {
        // Riders with their workload and break status; the kitchen board refreshes this list on every poll.
        $response['riders'] = rider_assignment_list(db());
    }
    json_response($response);
} catch (Throwable $e) {
    report_error($e);
    json_response(['error' => 'Orders are temporarily unavailable'], 500);
}

/**
 * The saved road route, or a straight-line fallback (path null). Travel time is the slower of the
 * routing service's figure (car speed, often optimistic in town) and the motorbike estimate.
 */
function order_route_for_map(array $order): array
{
    $route = DeliveryService::decodeRoute($order['delivery_route_json'] ?? null);
    $km = $order['delivery_distance_km'];
    $bikeMinutes = $km !== null ? DeliveryService::estimateMinutes((int)round((float)$km * 1000)) : null;
    $minutes = max($route['minutes'] ?? 0, $bikeMinutes ?? 0);
    return [
        'path' => $route['path'] ?? null,
        'minutes' => $minutes > 0 ? $minutes : null,
        'estimated' => ($route['path'] ?? null) === null,
    ];
}
