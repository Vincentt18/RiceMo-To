<?php
declare(strict_types=1);

// Cancels online orders left unpaid for 30 minutes and returns their stock.
// The site already does this on its own while people use it (order list, placing orders); run this
// from Task Scheduler or cron every 5 minutes where you have one, so it also happens overnight:
//   C:\xampp\php\php.exe C:\xampp\htdocs\Rice_Moto\scripts\expire-unpaid-orders.php
//   */5 * * * * php /path/to/Rice_Moto/scripts/expire-unpaid-orders.php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/../src/includes/bootstrap.php';

if (!PayMongoService::enabled()) {
    echo "Online payments are off (no PAYMONGO_SECRET_KEY); nothing to do.\n";
    exit(0);
}
$cancelled = expire_unpaid_online_orders(db(), false);
echo $cancelled
    ? 'Cancelled unpaid online orders: ' . implode(', ', $cancelled) . "\n"
    : "No unpaid online orders to cancel.\n";
