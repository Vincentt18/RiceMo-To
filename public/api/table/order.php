<?php
declare(strict_types=1);
require_once __DIR__ . '/../../../src/includes/bootstrap.php';

// QR table ordering (table.php): a diner sends an order from their table. No sign-in; the request
// needs the table's secret code, the page's form token and this phone's guest cookie
// (TableService::guestTokenHash). See OrderService::placeTableOrder.
//   POST {"t": code, "customer_name", "items": [{"id", "quantity", "addons": [ids], "spice"}],
//         "notes", "accept_legal": true}
//   → 201 {"ok": true, "order_number", "total", "status": "pending" | "confirmed"}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    json_response(['error' => 'Method not allowed'], 405);
}
verify_csrf();
$pdo = db();
try {
    // Per address, loose enough for a full restaurant sharing the shop's Wi-Fi.
    $retryAfter = (new PublicApiRateLimiter($pdo))->consume('table-order', client_ip(), 20);
} catch (Throwable $e) {
    report_error($e);
    json_response(['error' => 'Could not send your order. Please try again or order at the counter.'], 503);
}
if ($retryAfter !== null) {
    header('Retry-After: ' . $retryAfter);
    json_response(['error' => 'Too many orders at once. Please wait a moment and try again.'], 429);
}
$data = read_json();

api_respond(static function () use ($pdo, $data): array {
    $table = (new TableService($pdo))->byCode((string)($data['t'] ?? ''));
    if ($table === null) {
        throw new NotFoundException('This table’s QR code no longer works. Please ask a staff member.');
    }
    $placed = (new OrderService($pdo))->placeTableOrder($table['id'], (string)TableService::guestTokenHash(), $data);
    return ['ok' => true, 'order_number' => $placed['order_number'], 'total' => $placed['total'], 'status' => $placed['status']];
}, 'Could not send your order. Please try again or order at the counter.', 201);
