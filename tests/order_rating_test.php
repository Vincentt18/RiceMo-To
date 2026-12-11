<?php
declare(strict_types=1);

// Run: C:\xampp\php\php.exe tests\order_rating_test.php
// Customer order ratings: input checks, the 14-day window, and report totals.
require_once __DIR__ . '/../src/services/ReportService.php';
require_once __DIR__ . '/../src/services/OrderRatingService.php';
date_default_timezone_set('Asia/Manila');

$assertSame = static function (mixed $expected, mixed $actual, string $message): void {
    if ($expected !== $actual) {
        throw new RuntimeException($message . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
};

$assertSame([5, null], OrderRatingService::validate(5, ''), 'Five stars, no comment');
$assertSame([3, 'Rice was cold'], OrderRatingService::validate('3', "  Rice was cold \x07"), 'String number; comment tidied, control characters removed');
$assertSame([4, "Line one\nLine two"], OrderRatingService::validate(4, "Line one\nLine two"), 'Line breaks are kept');
$assertSame([1, null], OrderRatingService::validate(1, null), 'No comment');
foreach ([0, 6, -1, 'abc', '4.5', null, true, [5]] as $bad) {
    try {
        OrderRatingService::validate($bad, '');
        throw new RuntimeException('Bad rating accepted: ' . var_export($bad, true));
    } catch (InvalidArgumentException) {
    }
}
foreach ([str_repeat('x', 501), ['array']] as $bad) {
    try {
        OrderRatingService::validate(5, $bad);
        throw new RuntimeException('Bad comment accepted');
    } catch (InvalidArgumentException) {
    }
}
$assertSame(5, OrderRatingService::validate(5, str_repeat('é', 500))[0], '500 characters (not bytes) is fine');

$now = new DateTimeImmutable('2026-12-09 12:00:00');
$assertSame(true, OrderRatingService::canRate('completed', '2026-12-09 11:00:00', '2026-12-09 10:30:00', $now), 'Just completed');
$assertSame(true, OrderRatingService::canRate('completed', '2026-11-25 12:00:00', '2026-11-25 11:00:00', $now), 'Exactly 14 days');
$assertSame(false, OrderRatingService::canRate('completed', '2026-11-25 11:59:00', '2026-11-25 11:00:00', $now), 'Over 14 days');
$assertSame(true, OrderRatingService::canRate('completed', null, '2026-12-01 10:00:00', $now), 'Older orders without a completion time use the order time');
foreach (['pending', 'preparing', 'out_for_delivery', 'cancelled'] as $status) {
    $assertSame(false, OrderRatingService::canRate($status, null, '2026-12-09 10:00:00', $now), "Not while $status");
}

$summary = OrderRatingService::summarize([
    ['rating' => 5, 'comment' => 'Great!'],
    ['rating' => '4', 'comment' => ''],
    ['rating' => 2, 'comment' => 'Late'],
    ['rating' => 5, 'comment' => null],
], 1);
$assertSame(4, $summary['count'], 'Count');
$assertSame(4.0, $summary['average'], 'Average');
$assertSame([5 => 2, 4 => 1, 3 => 0, 2 => 1, 1 => 0], $summary['distribution'], 'Stars breakdown');
$assertSame(['Great!'], array_column($summary['recent'], 'comment'), 'Only comments, newest first, up to the limit');
$assertSame(['count' => 0, 'average' => 0.0, 'distribution' => [5 => 0, 4 => 0, 3 => 0, 2 => 0, 1 => 0], 'recent' => []], OrderRatingService::summarize([]), 'No ratings');

echo "Order rating tests passed.\n";
