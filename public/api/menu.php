<?php
declare(strict_types=1);
require_once __DIR__ . '/../../src/includes/bootstrap.php';
try {
    $items = (new MenuRepository(db()))->all();
    json_response(['items' => $items]);
} catch (Throwable $e) {
    report_error($e);
    json_response(['error' => 'Menu is temporarily unavailable'], is_database_unavailable($e) ? 503 : 500);
}
