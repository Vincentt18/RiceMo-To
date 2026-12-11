<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/config/database.php';
require_once __DIR__ . '/../src/includes/store_hours.php';
require_once __DIR__ . '/../src/services/CheckoutQuoteService.php';
require_once __DIR__ . '/../src/middleware/auth_guard.php';
date_default_timezone_set('Asia/Manila');

$assertSame = static function (mixed $expected, mixed $actual, string $message): void {
    if ($expected !== $actual) {
        throw new RuntimeException($message . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
};
$assertThrows = static function (callable $fn, string $message): void {
    try {
        $fn();
    } catch (InvalidArgumentException) {
        return;
    }
    throw new RuntimeException($message . ': expected an InvalidArgumentException');
};

// Philippine mobile numbers
$assertSame('09171234567', CheckoutQuoteService::normalizePhilippinePhone('0917 123 4567'), 'Local format with spaces');
$assertSame('09171234567', CheckoutQuoteService::normalizePhilippinePhone('+63 (917) 123-4567'), '+63 format with punctuation');
$assertThrows(static fn() => CheckoutQuoteService::normalizePhilippinePhone('0917123456'), 'Too few digits');
$assertThrows(static fn() => CheckoutQuoteService::normalizePhilippinePhone('08171234567'), 'Non-mobile prefix');
$assertThrows(static fn() => CheckoutQuoteService::normalizePhilippinePhone(''), 'Empty number');

// Store hours
$at = static fn(string $time): DateTimeImmutable => new DateTimeImmutable('2026-12-01 ' . $time);
$assertSame(true, is_within_business_hours('09:00', '21:00', $at('12:00')), 'Daytime hours, open');
$assertSame(false, is_within_business_hours('09:00', '21:00', $at('21:00')), 'Closing time is exclusive');
$assertSame(false, is_within_business_hours('09:00', '21:00', $at('08:59')), 'Before opening');
$assertSame(true, is_within_business_hours('18:00', '02:00', $at('01:30')), 'Overnight hours after midnight');
$assertSame(false, is_within_business_hours('18:00', '02:00', $at('03:00')), 'Overnight hours, closed');
$assertSame(null, is_within_business_hours('', '21:00', $at('12:00')), 'Missing opening time');
$assertSame(false, store_is_effectively_open(['is_open' => 0, 'open_time' => '09:00', 'close_time' => '21:00'], $at('12:00')), 'Manual close overrides hours');
$assertSame(true, store_is_effectively_open(['is_open' => 1, 'open_time' => null, 'close_time' => null], $at('03:00')), 'No hours set follows manual flag');
$assertSame('Daily · 9:00 AM – 9:00 PM', format_business_hours_display('09:00', '21:00'), 'Business hours label');

// Client IP resolution for rate limiting
$_SERVER['REMOTE_ADDR'] = '203.0.113.5';
$_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.9';
putenv('TRUSTED_PROXIES=');
$assertSame('203.0.113.5', client_ip(), 'Forwarded header ignored without trusted proxies');
putenv('TRUSTED_PROXIES=203.0.113.5');
$assertSame('198.51.100.9', client_ip(), 'Forwarded client used behind a trusted proxy');
$_SERVER['HTTP_X_FORWARDED_FOR'] = '1.1.1.1, 198.51.100.9';
$assertSame('198.51.100.9', client_ip(), 'Spoofed leftmost hop is ignored');
putenv('TRUSTED_PROXIES=192.0.2.10');
$assertSame('203.0.113.5', client_ip(), 'Forwarded header ignored when direct peer is not trusted');
putenv('TRUSTED_PROXIES=203.0.113.5');
$_SERVER['HTTP_X_FORWARDED_FOR'] = 'not-an-ip';
$assertSame('203.0.113.5', client_ip(), 'Invalid forwarded value falls back to peer');

// Accounts may use any email provider (not only Gmail).
foreach (['ana@gmail.com', 'ben.cruz@yahoo.com', 'chef@ricemoto.ph', 'a+tag@outlook.com'] as $good) {
    $assertSame(true, is_account_email($good), 'Accepted email ' . $good);
}
foreach (['', 'ana', 'ana@localhost', 'ana@@gmail.com', 'ana @gmail.com', str_repeat('a', 180) . '@example.com'] as $bad) {
    $assertSame(false, is_account_email($bad), 'Refused email ' . $bad);
}

echo "Validation tests passed.\n";
