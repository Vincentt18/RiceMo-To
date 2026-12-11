<?php
declare(strict_types=1);
require_once __DIR__ . '/../src/includes/bootstrap.php';

db()->query('SELECT 1')->fetchColumn();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
echo '{"status":"ok"}';
