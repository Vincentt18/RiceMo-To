<?php
declare(strict_types=1);

// Run: C:\xampp\php\php.exe tests\shift_test.php
// Staff time in / time out: entry checks, durations, and totals per person.
require_once __DIR__ . '/../src/services/ReportService.php';
require_once __DIR__ . '/../src/services/ShiftService.php';
date_default_timezone_set('Asia/Manila');

$assertSame = static function (mixed $expected, mixed $actual, string $message): void {
    if ($expected !== $actual) {
        throw new RuntimeException($message . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
};
$at = static fn(string $value): DateTimeImmutable => new DateTimeImmutable($value);
$now = $at('2026-12-06 15:30:00');

// Reading datetime-local values
$assertSame('2026-12-06 08:05:00', ShiftService::parseLocal('2026-12-06T08:05')?->format('Y-m-d H:i:s'), 'Minutes');
$assertSame('2026-12-06 08:05:30', ShiftService::parseLocal('2026-12-06T08:05:30')?->format('Y-m-d H:i:s'), 'Seconds');
foreach (['', '2026-12-06', '2026-02-31T08:00', '2026-12-06T25:00', '2026-12-06 08:00', "2026-12-06T08:00' OR 1=1", '8:00 AM'] as $bad) {
    $assertSame(null, ShiftService::parseLocal($bad), "Rejected: $bad");
}

// Entry checks
$assertSame('', ShiftService::validateEntry($at('2026-12-06 08:00'), $at('2026-12-06 14:00'), $now), 'Normal shift');
$assertSame('', ShiftService::validateEntry($at('2026-12-05 20:00'), $at('2026-12-06 04:00'), $now), 'Overnight shift');
$assertSame('', ShiftService::validateEntry($at('2026-12-06 08:00'), null, $now), 'Still working');
$assertSame('Enter a valid time in.', ShiftService::validateEntry(null, null, $now), 'Missing time in');
$assertSame('Time in can’t be in the future.', ShiftService::validateEntry($at('2026-12-06 16:00'), null, $now), 'Future time in');
$assertSame('Time out must be after time in.', ShiftService::validateEntry($at('2026-12-06 09:00'), $at('2026-12-06 09:00'), $now), 'Zero-length shift');
$assertSame('Time out must be after time in.', ShiftService::validateEntry($at('2026-12-06 09:00'), $at('2026-12-06 08:00'), $now), 'Time out before time in');
$assertSame('Time out can’t be in the future.', ShiftService::validateEntry($at('2026-12-06 09:00'), $at('2026-12-06 16:00'), $now), 'Future time out');
$assertSame(true, str_contains(ShiftService::validateEntry($at('2026-12-04 08:00'), $at('2026-12-05 09:00'), $now), 'longer than 24 hours'), 'Over 24 hours');
$assertSame('', ShiftService::validateEntry($at('2026-12-05 08:00'), $at('2026-12-06 08:00'), $now), 'Exactly 24 hours is allowed');
$assertSame(true, str_contains(ShiftService::validateEntry($at('2026-12-05 08:00'), null, $now), 'Enter the time out'), 'Open entry from over 24 hours ago');

// Reasons
$assertSame('forgot to time out', ShiftService::cleanReason("  forgot   to\ttime out "), 'Reason is tidied');
foreach (['', '  ', 'ok', str_repeat('x', ShiftService::REASON_MAX + 1)] as $bad) {
    try {
        ShiftService::cleanReason($bad);
        throw new RuntimeException('Bad reason accepted: ' . var_export($bad, true));
    } catch (InvalidArgumentException) {
    }
}

// Durations
$assertSame('0m', ShiftService::formatDuration(0), 'Zero');
$assertSame('0m', ShiftService::formatDuration(-50), 'Negative is zero');
$assertSame('45m', ShiftService::formatDuration(45 * 60 + 59), 'Minutes round down');
$assertSame('1h 00m', ShiftService::formatDuration(3600), 'One hour');
$assertSame('7h 05m', ShiftService::formatDuration(7 * 3600 + 5 * 60), 'Hours and minutes');
$assertSame('7.50', ShiftService::hoursDecimal(27000), 'Decimal hours');
$assertSame('0.00', ShiftService::hoursDecimal(0), 'No hours');
$assertSame(false, ShiftService::isLong(14 * 3600), 'Exactly 14 hours is not flagged');
$assertSame(true, ShiftService::isLong(14 * 3600 + 1), 'Over 14 hours is flagged');

// Totals per person
$summary = ShiftService::summarize([
    ['user_id' => 2, 'name' => 'Ben', 'role' => 'rider', 'clock_in_at' => '2026-12-05 09:00:00', 'seconds' => 4 * 3600, 'open' => false],
    ['user_id' => 1, 'name' => 'Ana', 'role' => 'staff', 'clock_in_at' => '2026-12-06 08:00:00', 'seconds' => 3 * 3600, 'open' => true],
    ['user_id' => 1, 'name' => 'Ana', 'role' => 'staff', 'clock_in_at' => '2026-12-05 13:00:00', 'seconds' => 2 * 3600, 'open' => false],
    ['user_id' => 1, 'name' => 'Ana', 'role' => 'staff', 'clock_in_at' => '2026-12-05 08:00:00', 'seconds' => 4 * 3600, 'open' => false],
]);
$assertSame([
    ['user_id' => 1, 'name' => 'Ana', 'role' => 'staff', 'days' => 2, 'shifts' => 3, 'seconds' => 9 * 3600, 'average' => intdiv(9 * 3600, 2), 'open' => 1],
    ['user_id' => 2, 'name' => 'Ben', 'role' => 'rider', 'days' => 1, 'shifts' => 1, 'seconds' => 4 * 3600, 'average' => 4 * 3600, 'open' => 0],
], $summary, 'Split shifts on one day count as one day worked; most hours first');
$assertSame([], ShiftService::summarize([]), 'No entries');

echo "Shift tests passed.\n";
