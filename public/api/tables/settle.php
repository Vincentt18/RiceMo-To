<?php
declare(strict_types=1);
require_once __DIR__ . '/../../../src/includes/bootstrap.php';

// POS → Open tables → Settle: the table pays its bill in cash (TableService::settle).
//   POST {"session_id", "cash_received"} → {"ok": true, "table_label","total","cash","change","order_numbers"}
$user = api_post_endpoint(['staff', 'admin']);
require_api_ability($user, StaffAccess::COUNTER);
$data = read_json();
$sessionId = filter_var($data['session_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

api_respond(static function () use ($user, $sessionId, $data): array {
    if ($sessionId === false) {
        throw new InvalidArgumentException('Choose a table bill');
    }
    return ['ok' => true] + (new TableService(db()))->settle((int)$user['id'], $sessionId, $data['cash_received'] ?? null);
}, 'Could not settle the table bill');
