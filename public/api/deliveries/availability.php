<?php
declare(strict_types=1);
require_once __DIR__ . '/../../../src/includes/bootstrap.php';
require_once __DIR__ . '/../../../src/includes/rider_availability.php';

// GET:  the rider's current availability (used to resync the break countdown).
// POST: {"state":"online"} | {"state":"offline"} | {"state":"break","minutes":15|30|45|60}
//       ({"online":true|false} from older pages is still accepted.)
// Offline riders and riders on a break are not offered new deliveries; deliveries
// already assigned to them stay theirs.
$rider = require_api_role(['rider']);
$riderId = (int)$rider['id'];
$method = $_SERVER['REQUEST_METHOD'];
if ($method !== 'GET' && $method !== 'POST') json_response(['error' => 'Method not allowed'], 405);

try {
    $pdo = db();
    if ($method === 'GET') {
        json_response(['ok' => true] + rider_availability($pdo, $riderId));
    }

    verify_csrf();
    $data = read_json();
    $state = $data['state'] ?? null;
    if ($state === null && isset($data['online']) && is_bool($data['online'])) $state = $data['online'] ? 'online' : 'offline';
    if (!in_array($state, ['online', 'offline', 'break'], true)) json_response(['error' => 'Choose Online, Offline, or a break'], 422);

    if ($state === 'break') {
        $minutes = filter_var($data['minutes'] ?? null, FILTER_VALIDATE_INT);
        if (!in_array($minutes, RIDER_BREAK_MINUTES, true)) {
            json_response(['error' => 'Choose a break of ' . implode(', ', RIDER_BREAK_MINUTES) . ' minutes'], 422);
        }
        $pdo->prepare("UPDATE users SET rider_online=1, rider_break_until=NOW() + INTERVAL ? MINUTE WHERE id=? AND role='rider'")
            ->execute([$minutes, $riderId]);
        $details = json_encode(['minutes' => $minutes]);
    } else {
        $pdo->prepare("UPDATE users SET rider_online=?, rider_break_until=NULL WHERE id=? AND role='rider'")
            ->execute([$state === 'online' ? 1 : 0, $riderId]);
        $details = null;
    }
    $pdo->prepare('INSERT INTO activity_logs (user_id,action,entity_type,entity_id,details_json) VALUES (?,?,?,?,?)')
        ->execute([$riderId, 'rider_' . $state, 'user', $riderId, $details]);

    $availability = rider_availability($pdo, $riderId);
    // Kept for pages that still read the old boolean field.
    json_response(['ok' => true, 'online' => $availability['state'] === 'online'] + $availability);
} catch (Throwable $e) {
    report_error($e);
    json_response(['error' => 'Availability could not be saved. Please try again.'], 500);
}
