<?php
declare(strict_types=1);

/**
 * How a payment taken at the counter was made: a POS sale (OrderService::place with pos_cash) or
 * a QR table's bill (TableService::settle). Saved as orders.paid_via, with the GCash reference
 * number in orders.counter_reference. These orders keep payment_method 'cod' (paid at the store),
 * so riders never owe cash for them: remittance only counts cod orders with no paid_via.
 */
final class CounterPayment
{
    public const CASH = 'cash';
    public const GCASH = 'gcash';
    public const METHODS = [self::CASH => 'Cash', self::GCASH => 'GCash'];

    /** The method from a request, cash by default. */
    public static function method(mixed $value): string
    {
        $method = $value === null || $value === '' ? self::CASH : $value;
        if (!is_string($method) || !isset(self::METHODS[$method])) {
            throw new InvalidFieldException('payment_method', 'Choose Cash or GCash.');
        }
        return $method;
    }

    /**
     * The GCash reference number as typed (spaces removed), or null when left empty. Optional:
     * it's for matching the sale against the GCash account later.
     */
    public static function reference(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (!is_string($value)) {
            throw new InvalidFieldException('payment_reference', 'Enter the GCash reference number.');
        }
        $reference = (string)preg_replace('/\s+/', '', $value);
        if ($reference === '') {
            return null;
        }
        if (preg_match('/^[A-Za-z0-9-]{4,40}$/', $reference) !== 1) {
            throw new InvalidFieldException('payment_reference', 'Enter the GCash reference number as shown in the GCash message (letters and digits).');
        }
        return $reference;
    }

    /**
     * "Cash", "GCash" or "GCash · Ref 1234…" for an order row (paid_via, counter_reference).
     * @param array<string, mixed> $order
     */
    public static function label(array $order): string
    {
        $method = self::METHODS[(string)($order['paid_via'] ?? self::CASH)] ?? 'Cash';
        $reference = (string)($order['counter_reference'] ?? '');
        return $reference !== '' ? "{$method} · Ref {$reference}" : $method;
    }
}
