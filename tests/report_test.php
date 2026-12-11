<?php
declare(strict_types=1);

// Run: C:\xampp\php\php.exe tests\report_test.php
require_once __DIR__ . '/../src/services/Money.php';
require_once __DIR__ . '/../src/services/ReportService.php';
date_default_timezone_set('Asia/Manila');

$assertSame = static function (mixed $expected, mixed $actual, string $message): void {
    if ($expected !== $actual) {
        throw new RuntimeException($message . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
};
$days = static fn(ReportPeriod $p): string => $p->from->format('Y-m-d') . '..' . $p->to->format('Y-m-d');
$today = new DateTimeImmutable('2026-12-06 15:30:00');

// Presets
$assertSame('2026-11-30..2026-12-06', $days(ReportPeriod::fromRequest([], $today)), 'Default is the last 7 days');
$assertSame('2026-12-06..2026-12-06', $days(ReportPeriod::fromRequest(['range' => 'today'], $today)), 'Today');
$assertSame('2026-12-05..2026-12-05', $days(ReportPeriod::fromRequest(['range' => 'yesterday'], $today)), 'Yesterday');
$assertSame('2026-11-07..2026-12-06', $days(ReportPeriod::fromRequest(['range' => '30d'], $today)), 'Last 30 days');
$assertSame('2026-12-01..2026-12-06', $days(ReportPeriod::fromRequest(['range' => 'this_month'], $today)), 'This month so far');
$assertSame('2026-11-01..2026-11-30', $days(ReportPeriod::fromRequest(['range' => 'last_month'], $today)), 'Last month');
$assertSame('7d', ReportPeriod::fromRequest(['range' => 'bogus'], $today)->preset, 'Unknown preset falls back');
$assertSame('7d', ReportPeriod::fromRequest(['range' => ['x']], $today)->preset, 'Array input is ignored');

// Previous period
$assertSame('2026-11-23..2026-11-29', $days(ReportPeriod::fromRequest([], $today)->previous()), 'Previous 7 days');
$assertSame('2026-12-05..2026-12-05', $days(ReportPeriod::fromRequest(['range' => 'today'], $today)->previous()), 'Day before today');
$assertSame('2026-11-01..2026-11-06', $days(ReportPeriod::fromRequest(['range' => 'this_month'], $today)->previous()), 'Same days of last month');
$assertSame('2026-10-01..2026-10-30', $days(ReportPeriod::fromRequest(['range' => 'last_month'], $today)->previous()), 'Month before, same length');
$march = ReportPeriod::fromRequest(['range' => 'last_month'], new DateTimeImmutable('2026-04-10'));
$assertSame('2026-02-01..2026-02-28', $days($march->previous()), 'February is shorter than March');

// Custom dates
$custom = ReportPeriod::fromRequest(['range' => 'custom', 'from' => '2026-11-10', 'to' => '2026-11-20'], $today);
$assertSame(['custom', '2026-11-10..2026-11-20', 11, ''], [$custom->preset, $days($custom), $custom->days(), $custom->error], 'Custom range');
$assertSame('2026-10-30..2026-11-09', $days($custom->previous()), 'Previous custom range');
$assertSame(['2026-11-10 00:00:00', '2026-11-21 00:00:00'], [$custom->sqlStart(), $custom->sqlEnd()], 'SQL range covers the whole last day');
$assertSame(['range' => 'custom', 'from' => '2026-11-10', 'to' => '2026-11-20'], $custom->query(), 'Custom range query string');
$assertSame('2026-11-10..2026-11-20', $days(ReportPeriod::fromRequest(['range' => 'custom', 'from' => '2026-11-20', 'to' => '2026-11-10'], $today)), 'Reversed dates are swapped');
$assertSame('2026-12-01..2026-12-06', $days(ReportPeriod::fromRequest(['range' => 'custom', 'from' => '2026-12-01', 'to' => '2027-01-31'], $today)), 'Future end date stops at today');
foreach ([
    [['range' => 'custom', 'from' => '2026-02-31', 'to' => '2026-03-05'], 'Impossible date'],
    [['range' => 'custom', 'from' => '2026-11-01'], 'Missing end date'],
    [['range' => 'custom', 'from' => "2026-11-01' OR 1=1", 'to' => '2026-11-02'], 'Injection attempt'],
    [['range' => 'custom', 'from' => '2024-01-01', 'to' => '2026-12-01'], 'More than 366 days'],
    [['range' => 'custom', 'from' => '2027-01-01', 'to' => '2027-01-05'], 'Only future dates'],
] as [$query, $label]) {
    $period = ReportPeriod::fromRequest($query, $today);
    $assertSame('7d', $period->preset, "$label falls back to 7 days");
    $assertSame(true, $period->error !== '', "$label explains why");
}

$assertSame('Choose both a start and an end date.', ReportPeriod::fromRequest(['range' => 'custom', 'from' => '2026-11-01', 'to' => ''], $today)->error, 'Missing date message');
$assertSame(true, str_contains(ReportPeriod::fromRequest(['range' => 'custom', 'from' => '2026-02-31', 'to' => '2026-03-05'], $today)->error, 'not a real date'), 'Impossible date message');

// Labels
$assertSame('Dec 6, 2026', ReportPeriod::fromRequest(['range' => 'today'], $today)->label(), 'One-day label');
$assertSame('Nov 30 – Dec 6, 2026', ReportPeriod::fromRequest([], $today)->label(), 'Same-year label');

// Add-ons (one per unit of the item; spice choices are not add-ons)
$addons = ReportService::aggregateAddons([
    ['quantity' => 2, 'options_json' => '[{"addon_id":3,"name":"Fried Egg","price":"20.00"},{"spice":"mild"}]'],
    ['quantity' => 1, 'options_json' => '[{"addon_id":3,"name":"Fried Egg","price":"20.00"},{"addon_id":5,"name":"Iced Tea","price":"35.00"}]'],
    ['quantity' => 3, 'options_json' => 'not json'],
    ['quantity' => 1, 'options_json' => null],
    ['quantity' => 1, 'options_json' => '[{"addon_id":9,"price":"oops"}]'],
]);
$assertSame([
    ['name' => 'Fried Egg', 'quantity' => 3, 'revenue' => 6000],
    ['name' => 'Iced Tea', 'quantity' => 1, 'revenue' => 3500],
    ['name' => 'Add-on #9', 'quantity' => 1, 'revenue' => 0],
], $addons, 'Add-on totals');

// Ranking and categories
$items = ReportService::rankItems([
    ['name' => 'B', 'category' => 'Rice', 'quantity' => 5, 'revenue' => 50000],
    ['name' => 'A', 'category' => 'Rice', 'quantity' => 5, 'revenue' => 90000],
    ['name' => 'C', 'category' => 'Drinks', 'quantity' => 9, 'revenue' => 30000],
]);
$assertSame(['C', 'A', 'B'], array_column($items, 'name'), 'Most sold first, then higher revenue');
$assertSame([
    ['name' => 'Rice', 'quantity' => 10, 'revenue' => 140000, 'items' => 2],
    ['name' => 'Drinks', 'quantity' => 9, 'revenue' => 30000, 'items' => 1],
], ReportService::categories($items), 'Categories by revenue');

// Change vs previous period
$assertSame(50.0, ReportService::change(150, 100), 'Up 50%');
$assertSame(-25.0, ReportService::change(75, 100), 'Down 25%');
$assertSame(null, ReportService::change(100, 0), 'Nothing to compare with');

// CSV cells that a spreadsheet would run as formulas are neutralized; numbers are not.
$assertSame("'=HYPERLINK(\"x\")", ReportService::csvCell('=HYPERLINK("x")'), 'Formula');
$assertSame("'@SUM(A1)", ReportService::csvCell('@SUM(A1)'), 'At sign');
$assertSame("'+639171234567x", ReportService::csvCell('+639171234567x'), 'Plus text');
$assertSame('-25.50', ReportService::csvCell('-25.50'), 'Negative number is kept');
$assertSame('Tapsilog', ReportService::csvCell('Tapsilog'), 'Plain text');
$assertSame('', ReportService::csvCell(null), 'Empty');

echo "Report tests passed.\n";
