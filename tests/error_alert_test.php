<?php
declare(strict_types=1);

// Run: C:\xampp\php\php.exe tests\error_alert_test.php
// Server-error emails: at most one per 15 minutes, with no personal details.
require_once __DIR__ . '/../src/services/ErrorAlertService.php';
require_once __DIR__ . '/../src/services/DailySummaryService.php';

$assertSame = static function (mixed $expected, mixed $actual, string $message): void {
    if ($expected !== $actual) {
        throw new RuntimeException($message . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
};

// Throttling
$t = 1_000_000;
[$send, $state] = ErrorAlertService::decide([], $t);
$assertSame([0, ['last_sent' => $t, 'suppressed' => 0]], [$send, $state], 'First error sends');
[$send, $state] = ErrorAlertService::decide($state, $t + 60);
$assertSame([null, 1], [$send, $state['suppressed']], 'A minute later: counted, not sent');
[$send, $state] = ErrorAlertService::decide($state, $t + 899);
$assertSame([null, 2], [$send, $state['suppressed']], 'Still inside 15 minutes');
[$send, $state] = ErrorAlertService::decide($state, $t + 900);
$assertSame([2, ['last_sent' => $t + 900, 'suppressed' => 0]], [$send, $state], 'After 15 minutes: sends, with the 2 counted errors');
[$send] = ErrorAlertService::decide(['last_sent' => $t + 5000, 'suppressed' => 3], $t);
$assertSame(3, $send, 'Clock moved backwards: sends instead of staying silent');

// Personal details are blanked
$assertSame("Duplicate entry '[email]' for key 'email'", ErrorAlertService::redact("Duplicate entry 'ana.cruz+1@gmail.com' for key 'email'"), 'Email');
$assertSame('Call [number] now', ErrorAlertService::redact('Call 0917 123 4567 now'), 'Phone with spaces');
$assertSame('Phone [number]', ErrorAlertService::redact('Phone +639171234567'), 'Phone +63');
$assertSame('Order RM-1042 failed at line 88', ErrorAlertService::redact('Order RM-1042 failed at line 88'), 'Short numbers are kept');

// Email text
$body = ErrorAlertService::summary(new RuntimeException('Customer ana@example.com could not pay'), '/api/orders/create.php', 'post', 3, new DateTimeImmutable('2026-12-09 14:05:09'));
foreach (['Dec 9, 2026 2:05:09 PM', 'POST /api/orders/create.php', 'RuntimeException', 'Customer [email] could not pay', 'tests/error_alert_test.php:', '3 more errors since the last alert'] as $part) {
    $assertSame(true, str_contains($body, $part), "Email mentions: $part");
}
$assertSame(false, str_contains($body, 'ana@example.com'), 'No email address in the email');
$fatal = ErrorAlertService::summary('Fatal PHP error: Allowed memory size exhausted in x.php:10', '/admin/reports.php', 'GET', 0, new DateTimeImmutable('2026-12-09 08:00:00'));
$assertSame(true, str_contains($fatal, 'PHP error') && !str_contains($fatal, 'more error'), 'Fatal error text, no counter line');

// Dashboard stock wording
$assertSame('1.25 kg left · alert at 2 kg', DailySummaryService::stockText(1250, 2000, 'grams'), 'Kilograms');
$assertSame('300 g left · alert at 500 g', DailySummaryService::stockText(300, 500, 'grams'), 'Grams');
$assertSame('Out of stock · alert at 10 pcs', DailySummaryService::stockText(0, 10, 'pcs'), 'Out of stock');
$assertSame('750 ml left · alert at 1.5 L', DailySummaryService::stockText(750, 1500, 'ml'), 'Litres');
$assertSame('2.5 pcs left · alert at 4 pcs', DailySummaryService::stockText(2.5, 4, 'pcs'), 'Decimals');

echo "Error alert and summary tests passed.\n";
