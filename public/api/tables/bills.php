<?php
declare(strict_types=1);
require_once __DIR__ . '/../../../src/includes/bootstrap.php';

// POS → Open tables: every QR table bill not yet settled (TableService::openBills).
//   GET → {"bills": [{"session_id","table_label","opened_at","orders":[...],"waiting","total_due"}]}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    header('Allow: GET');
    json_response(['error' => 'Method not allowed'], 405);
}
require_api_ability(require_api_role(['staff', 'admin']), StaffAccess::COUNTER);
api_respond(static fn (): array => ['bills' => (new TableService(db()))->openBills()], 'Could not load the table bills');
