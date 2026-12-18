<?php
declare(strict_types=1);
require_once __DIR__ . '/../../../src/includes/bootstrap.php';

// POS → Open tables → Settle: the table pays its bill in cash or by GCash (TableService::settle).
//   POST {"session_id", "payment_method": "cash"|"gcash" (default cash), "cash_received" (cash),
//         "payment_reference" (GCash, optional)}
//   → {"ok": true, "table_label","method","total","cash","change","order_numbers"}
$user = api_post_endpoint(['staff', 'admin']);
require_api_ability($user, StaffAccess::COUNTER);
$data = read_json();
$sessionId = filter_var($data['session_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

api_respond(static function () use ($user, $sessionId, $data): array {
    if ($sessionId === false) {
        throw new InvalidArgumentException('Choose a table bill');
    }
    return ['ok' => true] + (new TableService(db()))->settle((int)$user['id'], $sessionId, $data['cash_received'] ?? null, $data['payment_method'] ?? null, $data['payment_reference'] ?? null);
}, 'Could not settle the table bill');
