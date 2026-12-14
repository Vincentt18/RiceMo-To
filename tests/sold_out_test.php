<?php
declare(strict_types=1);

// Run: C:\xampp\php\php.exe tests\sold_out_test.php
// Kitchen "sold out": when a sold-out dish comes back (the next business session), and its label.
require_once __DIR__ . '/../src/includes/store_hours.php';
require_once __DIR__ . '/../src/services/MenuSoldOutService.php';
date_default_timezone_set('Asia/Manila');

$assertSame = static function (mixed $expected, mixed $actual, string $message): void {
    if ($expected !== $actual) {
        throw new RuntimeException($message . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
};
$clears = static fn(?string $open, ?string $close, string $now): string
    => sold_out_clears_at($open, $close, new DateTimeImmutable($now))->format('Y-m-d H:i');

// Daytime hours, 10:00–22:00
$assertSame('2026-12-15 10:00', $clears('10:00:00', '22:00:00', '2026-12-14 14:30'), 'During hours: back at the next opening');
$assertSame('2026-12-15 10:00', $clears('10:00:00', '22:00:00', '2026-12-14 10:00'), 'Right at opening: back tomorrow');
$assertSame('2026-12-15 10:00', $clears('10:00:00', '22:00:00', '2026-12-14 08:00'), 'Before opening: lasts through today’s session');
$assertSame('2026-12-16 10:00', $clears('10:00:00', '22:00:00', '2026-12-14 23:00'), 'After closing: lasts through tomorrow’s session');

// Overnight hours, 18:00–02:00
$assertSame('2026-12-14 18:00', $clears('18:00:00', '02:00:00', '2026-12-14 01:00'), 'After midnight, still open: back at tonight’s opening');
$assertSame('2026-12-15 18:00', $clears('18:00:00', '02:00:00', '2026-12-14 20:00'), 'Evening, open: back tomorrow evening');
$assertSame('2026-12-15 18:00', $clears('18:00:00', '02:00:00', '2026-12-14 03:00'), 'Closed in the morning: lasts through tonight');

// No hours, or open all day: the next midnight
$assertSame('2026-12-15 00:00', $clears(null, null, '2026-12-14 14:30'), 'No hours set');
$assertSame('2026-12-15 00:00', $clears('00:00:00', '00:00:00', '2026-12-14 14:30'), 'Open all day');
$assertSame('2026-12-15 00:00', $clears('bad', '22:00:00', '2026-12-14 14:30'), 'Invalid hours');

// Labels
$now = new DateTimeImmutable('2026-12-14 14:30');
$assertSame('Back at 10:00 AM tomorrow', MenuSoldOutService::backLabel(new DateTimeImmutable('2026-12-15 10:00'), $now), 'Tomorrow');
$assertSame('Back at 6:00 PM today', MenuSoldOutService::backLabel(new DateTimeImmutable('2026-12-14 18:00'), $now), 'Today');
$assertSame('Back at 10:00 AM Wed, Dec 16', MenuSoldOutService::backLabel(new DateTimeImmutable('2026-12-16 10:00'), $now), 'Later');

echo "Sold out tests passed.\n";
