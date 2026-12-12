<?php
declare(strict_types=1);
require_once __DIR__ . '/../../../src/includes/bootstrap.php';

// Scheduled clean-up for hosts without cron (shared hosting): an outside scheduler such as
// cron-job.org opens this address every 5 minutes. It cancels online orders left unpaid for
// 30 minutes and returns their stock, and deletes delivery photos older than 90 days, the same as
// scripts/expire-unpaid-orders.php.
//   https://YOUR-SITE/api/cron/expire-unpaid.php?token=CRON_TOKEN
// The token comes from CRON_TOKEN in .env (32+ characters). Without one this address does not exist.
// Runs at most once a minute site-wide, so a leaked token cannot be used to load the database.
header('X-Robots-Tag: noindex, nofollow');
load_project_env();
$token = trim((string)env_value('CRON_TOKEN'));
if (strlen($token) < 32) {
    json_response(['error' => 'Not found'], 404);
}
$given = (string)($_SERVER['HTTP_X_CRON_TOKEN'] ?? ($_GET['token'] ?? ''));
if ($given === '' || !hash_equals($token, $given)) {
    json_response(['error' => 'Not found'], 404);
}
$photos = DeliveryProofRetention::purgeExpiredThrottled(db());
if (!PayMongoService::enabled()) {
    json_response(['ok' => true, 'skipped' => 'online payments are off', 'photos_deleted' => $photos]);
}
$cancelled = expire_unpaid_online_orders(db());
json_response(['ok' => true, 'cancelled' => count($cancelled), 'photos_deleted' => $photos]);
