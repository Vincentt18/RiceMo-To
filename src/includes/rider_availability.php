<?php
declare(strict_types=1);

/*
 * Rider availability, shared by the rider header, the kitchen board and dispatch.
 *
 *   Online   rider_online=1, no break running      -> can be assigned
 *   On break rider_online=1, rider_break_until > NOW() -> not assignable; becomes
 *            Online by itself when the time passes (no phone or cron needed)
 *   Offline  rider_online=0                         -> not assignable
 *
 * Times are compared inside MySQL (session time zone +08:00), so the PHP and
 * database clocks never have to agree.
 */

/** Break lengths a rider can choose, in minutes. */
const RIDER_BREAK_MINUTES = [15, 30, 45, 60];

/** SQL condition (table alias "u") for a rider who can take a new delivery right now. */
const RIDER_ASSIGNABLE_SQL = "u.role='rider' AND u.is_active=1 AND u.rider_online=1 AND (u.rider_break_until IS NULL OR u.rider_break_until<=NOW())";

/**
 * Current availability of one rider.
 *
 * @return array{state:string,break_seconds_left:int,active_deliveries:int}
 */
function rider_availability(PDO $pdo, int $riderId): array
{
    $stmt = $pdo->prepare(
        "SELECT u.rider_online,
                GREATEST(0, COALESCE(TIMESTAMPDIFF(SECOND, NOW(), u.rider_break_until), 0)) AS break_seconds_left,
                (SELECT COUNT(*) FROM orders o WHERE o.rider_id=u.id AND o.status='out_for_delivery') AS active_deliveries
         FROM users u WHERE u.id=?"
    );
    $stmt->execute([$riderId]);
    $row = $stmt->fetch() ?: ['rider_online' => 1, 'break_seconds_left' => 0, 'active_deliveries' => 0];
    $breakLeft = (int)$row['break_seconds_left'];
    $state = (int)$row['rider_online'] !== 1 ? 'offline' : ($breakLeft > 0 ? 'break' : 'online');
    return [
        'state' => $state,
        'break_seconds_left' => $state === 'break' ? $breakLeft : 0,
        'active_deliveries' => (int)$row['active_deliveries'],
    ];
}

/**
 * Riders for the kitchen's "Assign rider" list: everyone who is Online or on a
 * break (offline riders are left out), with how many deliveries each is carrying.
 * Assignable riders come first, least busy first, so work is spread evenly.
 *
 * @return list<array{id:int,name:string,active_deliveries:int,break_seconds_left:int,assignable:bool}>
 */
function rider_assignment_list(PDO $pdo): array
{
    $rows = $pdo->query(
        "SELECT u.id,u.name,
                (SELECT COUNT(*) FROM orders o WHERE o.rider_id=u.id AND o.status='out_for_delivery') AS active_deliveries,
                GREATEST(0, COALESCE(TIMESTAMPDIFF(SECOND, NOW(), u.rider_break_until), 0)) AS break_seconds_left
         FROM users u
         WHERE u.role='rider' AND u.is_active=1 AND u.rider_online=1
         ORDER BY (break_seconds_left > 0), active_deliveries, u.name"
    )->fetchAll();
    return array_map(static fn(array $row): array => [
        'id' => (int)$row['id'],
        'name' => (string)$row['name'],
        'active_deliveries' => (int)$row['active_deliveries'],
        'break_seconds_left' => (int)$row['break_seconds_left'],
        'assignable' => (int)$row['break_seconds_left'] === 0,
    ], $rows);
}
