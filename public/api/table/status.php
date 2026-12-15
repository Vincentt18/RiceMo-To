<?php
declare(strict_types=1);
require_once __DIR__ . '/../../../src/includes/bootstrap.php';

// QR table page (table.php): this phone's orders on the table's open bill, for the "Your orders"
// list it refreshes. No sign-in; only orders sent from this phone (its guest cookie) are shown.
//   GET ?t=code → {"orders": [{"order_number","status","status_text","total","summary","placed_at"}],
//                  "bill_total", "ordering_open"}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    header('Allow: GET');
    json_response(['error' => 'Method not allowed'], 405);
}
$pdo = db();
try {
    $retryAfter = (new PublicApiRateLimiter($pdo))->consume('table-status', client_ip(), 240);
} catch (Throwable $e) {
    report_error($e);
    json_response(['error' => 'Could not load your orders right now.'], 503);
}
if ($retryAfter !== null) {
    header('Retry-After: ' . $retryAfter);
    json_response(['error' => 'Too many requests. Please wait a moment.'], 429);
}

api_respond(static function () use ($pdo): array {
    $tables = new TableService($pdo);
    $table = $tables->byCode((string)($_GET['t'] ?? ''));
    if ($table === null) {
        throw new NotFoundException('This table’s QR code no longer works. Please ask a staff member.');
    }
    $hash = TableService::guestTokenHash(false);
    $status = $hash === null ? ['orders' => [], 'bill_total' => '0.00'] : $tables->guestStatus($table['id'], $hash);
    return $status + ['ordering_open' => $tables->qrEnabled()];
}, 'Could not load your orders right now.');
