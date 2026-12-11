<?php
declare(strict_types=1);
require_once __DIR__ . '/../../../src/includes/bootstrap.php';

// Time in / time out for the signed-in staff member or rider.
// GET:  current shift state.
// POST: {"action":"in"} | {"action":"out"}
// A rider who times in becomes Online; timing out makes them Offline (deliveries they carry stay theirs).
$person = require_api_role(ShiftService::TRACKED_ROLES);
$personId = (int)$person['id'];
$method = $_SERVER['REQUEST_METHOD'];
if ($method !== 'GET' && $method !== 'POST') json_response(['error' => 'Method not allowed'], 405);

$shifts = new ShiftService(db());
try {
    if ($method === 'GET') {
        json_response(['ok' => true] + $shifts->status($personId));
    }

    verify_csrf();
    $action = read_json()['action'] ?? null;
    if (!in_array($action, ['in', 'out'], true)) json_response(['error' => 'Choose time in or time out.'], 422);
    $status = $action === 'in' ? $shifts->clockIn($personId, $personId) : $shifts->clockOut($personId, $personId);
    json_response(['ok' => true] + $status);
} catch (DomainException $e) {
    // Already timed in/out (for example from another tab): send the real state so the page can catch up.
    try {
        $state = $shifts->status($personId);
    } catch (Throwable) {
        $state = [];
    }
    json_response(['error' => $e->getMessage()] + $state, 409);
} catch (Throwable $e) {
    report_error($e);
    json_response(['error' => 'Your time could not be saved. Please try again.'], 500);
}
