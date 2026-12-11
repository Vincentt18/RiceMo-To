<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/services/Money.php';

$assertSame = static function (mixed $expected, mixed $actual, string $message): void {
    if ($expected !== $actual) {
        throw new RuntimeException($message . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
};

$assertSame(1234, Money::toCents('12.34'), 'Parsing a decimal amount');
$assertSame(1200, Money::toCents('12'), 'Parsing a whole amount');
$assertSame(1230, Money::toCents('12.3'), 'Parsing one decimal place');
$assertSame('1234.56', Money::fromCents(Money::toCents('1234.56')), 'Formatting exact decimal output');
$assertSame('-0.01', Money::fromCents(-1), 'Formatting a negative cent');
$assertSame('1,234.56', Money::display('1234.56'), 'Formatting currency for display');
$assertSame(4197, (Money::toCents('12.99') + Money::toCents('1.00')) * 3, 'Calculating a line total');
$assertSame(156, Money::percentageOf(1555, 1000), 'Rounding a percentage discount to cents');
$assertSame(1555, Money::percentageOf(1555, 10000), 'Applying a 100 percent discount');
$assertSame(750, Money::multiplyRatio(500, 1500, 1000), 'Calculating a distance-based fee');
$assertSame(1, Money::multiplyRatio(1, 500, 1000), 'Rounding a fraction of a cent up');

foreach (['', '12.345', 'one dollar'] as $invalidAmount) {
    try {
        Money::toCents($invalidAmount);
    } catch (InvalidArgumentException) {
        continue;
    }
    throw new RuntimeException('Invalid amount was accepted: ' . var_export($invalidAmount, true));
}

echo "Money tests passed.\n";
