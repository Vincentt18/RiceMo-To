<?php
declare(strict_types=1);
require_once __DIR__ . '/../../../src/includes/bootstrap.php';
require_once __DIR__ . '/../../../src/includes/admin_notifications.php';

// Polled by the top-bar bell. It does not count as activity, so an open tab
// still signs out after 30 idle minutes.
$user = require_api_role(['staff', 'admin'], false);
if ($_SERVER['REQUEST_METHOD'] !== 'GET') json_response(['error' => 'Method not allowed'], 405);
header('Cache-Control: no-store');
try {
    json_response(admin_notifications(db(), (string)$user['role']));
} catch (Throwable $e) {
    report_error($e);
    json_response(['error' => 'Unable to load notifications'], 500);
}
