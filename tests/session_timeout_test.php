<?php
declare(strict_types=1);

// Run: C:\xampp\php\php.exe tests\session_timeout_test.php
// Idle sign-out limits: kitchen staff and riders last a shift; customers and admins 30 minutes.
require_once __DIR__ . '/../src/config/database.php';
require_once __DIR__ . '/../src/middleware/auth_guard.php';

$assertSame = static function (mixed $expected, mixed $actual, string $message): void {
    if ($expected !== $actual) {
        throw new RuntimeException($message . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
};

putenv('STAFF_IDLE_TIMEOUT_MINUTES');
$assertSame(720 * 60, session_idle_seconds('staff'), 'Kitchen staff: 12 hours by default');
$assertSame(720 * 60, session_idle_seconds('rider'), 'Riders: 12 hours by default');
$assertSame(30 * 60, session_idle_seconds('admin'), 'Admins keep 30 minutes (they can change prices, staff and refunds)');
$assertSame(30 * 60, session_idle_seconds('customer'), 'Customers keep 30 minutes');
$assertSame(30 * 60, session_idle_seconds(''), 'Unknown role: the short limit');

putenv('STAFF_IDLE_TIMEOUT_MINUTES=480');
$assertSame(480 * 60, session_idle_seconds('staff'), 'Shift length from .env');
$assertSame(30 * 60, session_idle_seconds('admin'), 'The setting never lengthens admin sign-ins');
putenv('STAFF_IDLE_TIMEOUT_MINUTES=5');
$assertSame(720 * 60, session_idle_seconds('staff'), 'Below 30 minutes is ignored');
putenv('STAFF_IDLE_TIMEOUT_MINUTES=99999');
$assertSame(720 * 60, session_idle_seconds('rider'), 'Above 24 hours is ignored');
putenv('STAFF_IDLE_TIMEOUT_MINUTES=abc');
$assertSame(720 * 60, session_idle_seconds('staff'), 'Not a number is ignored');
putenv('STAFF_IDLE_TIMEOUT_MINUTES');

echo "Session timeout tests passed.\n";
