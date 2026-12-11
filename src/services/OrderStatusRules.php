<?php
declare(strict_types=1);

/**
 * Which order status changes the kitchen (staff/admin) may make, and what each one implies.
 * Kept free of database access so it can be unit-tested (tests/order_status_rules_test.php).
 */
final class OrderStatusRules
{
    /** Allowed next statuses. out_for_delivery -> out_for_delivery means "hand to another rider". */
    private const TRANSITIONS = [
        'pending' => ['confirmed', 'cancelled'],
        'confirmed' => ['preparing', 'cancelled'],
        'preparing' => ['ready', 'cancelled'],
        'ready' => ['out_for_delivery', 'completed', 'cancelled'],
        'out_for_delivery' => ['out_for_delivery', 'cancelled'],
    ];

    /**
     * Checks a status change and describes it.
     *
     * @return array{is_reassign:bool, needs_rider:bool, mark_paid:bool}
     * @throws DomainException with a message safe to show to staff
     */
    public static function plan(
        string $orderType,
        string $currentStatus,
        string $paymentMethod,
        string $next,
        ?int $currentRiderId,
        ?int $requestedRiderId,
        string $paymentStatus = 'unpaid'
    ): array {
        $isDelivery = $orderType === 'delivery';
        if ($isDelivery && $next === 'completed') {
            throw new DomainException('A delivery must be completed by its assigned rider with proof of delivery');
        }
        if (!$isDelivery && $next === 'out_for_delivery') {
            throw new DomainException('Only delivery orders can be sent out with a rider. Mark this order as completed instead.');
        }
        if (!in_array($next, self::TRANSITIONS[$currentStatus] ?? [], true)) {
            throw new DomainException('This status transition is not allowed');
        }
        // "Pay online" orders are cooked only once PayMongo has the money (cancelling is always allowed).
        if ($paymentMethod === 'online' && $paymentStatus !== 'paid' && $next !== 'cancelled') {
            throw new DomainException('Waiting for the customer’s online payment. The order can be confirmed once it is paid.');
        }

        $isReassign = $currentStatus === 'out_for_delivery' && $next === 'out_for_delivery';
        $needsRider = $next === 'out_for_delivery';
        if ($needsRider && !$requestedRiderId) {
            throw new DomainException('Choose a rider for this delivery.');
        }
        if ($isReassign && $requestedRiderId === $currentRiderId) {
            throw new DomainException('This delivery is already with that rider. Choose a different rider.');
        }

        return [
            'is_reassign' => $isReassign,
            'needs_rider' => $needsRider,
            // Takeout / dine-in cash is collected at the counter, so completing it means it is paid.
            // Deliveries are marked paid when the rider uploads proof of delivery.
            'mark_paid' => $next === 'completed' && !$isDelivery && $paymentMethod === 'cod',
        ];
    }
}
