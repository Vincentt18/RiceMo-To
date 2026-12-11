<?php
declare(strict_types=1);

final class Money
{
    public static function toCents(string $amount): int
    {
        $amount = trim($amount);
        if (!preg_match('/^([+-]?)(\d+)(?:\.(\d{1,2}))?$/D', $amount, $parts)) {
            throw new InvalidArgumentException('Enter a valid amount with no more than two decimal places.');
        }

        $whole = (int)$parts[2];
        if ($whole > intdiv(PHP_INT_MAX - 99, 100)) {
            throw new InvalidArgumentException('The amount is too large.');
        }
        $fraction = (int)str_pad($parts[3] ?? '', 2, '0');
        $cents = $whole * 100 + $fraction;

        return ($parts[1] ?? '') === '-' ? -$cents : $cents;
    }

    public static function fromCents(int $cents): string
    {
        $negative = $cents < 0;
        $absolute = abs($cents);
        return ($negative ? '-' : '')
            . intdiv($absolute, 100)
            . '.'
            . str_pad((string)($absolute % 100), 2, '0', STR_PAD_LEFT);
    }

    public static function display(string $amount): string
    {
        return self::displayCents(self::toCents($amount));
    }

    public static function displayCents(int $cents): string
    {
        $negative = $cents < 0;
        $absolute = abs($cents);
        return ($negative ? '-' : '')
            . number_format(intdiv($absolute, 100), 0, '.', ',')
            . '.'
            . str_pad((string)($absolute % 100), 2, '0', STR_PAD_LEFT);
    }

    public static function percentageOf(int $amountCents, int $percentageCents): int
    {
        return intdiv($amountCents * $percentageCents + 5000, 10000);
    }

    public static function multiplyRatio(int $amountCents, int $numerator, int $denominator): int
    {
        if ($amountCents < 0 || $numerator < 0 || $denominator < 1) {
            throw new InvalidArgumentException('Money ratios require non-negative values and a positive denominator.');
        }
        return intdiv($amountCents * $numerator + intdiv($denominator, 2), $denominator);
    }
}
