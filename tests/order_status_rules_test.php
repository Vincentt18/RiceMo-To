<?php
declare(strict_types=1);

// Run: C:\xampp\php\php.exe tests\order_status_rules_test.php
require_once __DIR__ . '/../src/services/OrderStatusRules.php';

$assertSame = static function (mixed $expected, mixed $actual, string $message): void {
    if ($expected !== $actual) {
        throw new RuntimeException($message . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
};
$assertRejected = static function (callable $change, string $expectedText, string $message): void {
    try {
        $change();
    } catch (DomainException $e) {
        if (!str_contains($e->getMessage(), $expectedText)) {
            throw new RuntimeException($message . ': wrong error "' . $e->getMessage() . '"');
        }
        return;
    }
    throw new RuntimeException($message . ': the change was allowed');
};
$plan = static fn(string $type, string $status, string $payment, string $next, ?int $rider = null, ?int $requested = null): array
    => OrderStatusRules::plan($type, $status, $payment, $next, $rider, $requested);

// Bug 1: counter (takeout / dine-in) cash orders count as paid when completed.
$assertSame(true, $plan('takeout', 'ready', 'cod', 'completed')['mark_paid'], 'Completed takeout cash order is paid');
$assertSame(true, $plan('dine_in', 'ready', 'cod', 'completed')['mark_paid'], 'Completed dine-in cash order is paid');
$assertSame(false, $plan('takeout', 'ready', 'sandbox', 'completed')['mark_paid'], 'Online-paid order is left as it is');
$assertSame(false, $plan('takeout', 'ready', 'cod', 'cancelled')['mark_paid'], 'Cancelled order is not marked paid');
$assertRejected(fn() => $plan('delivery', 'ready', 'cod', 'completed'), 'proof of delivery', 'Kitchen cannot complete a delivery');

// Bug 2: an active delivery can be handed to another rider.
$reassign = $plan('delivery', 'out_for_delivery', 'cod', 'out_for_delivery', 7, 8);
$assertSame(true, $reassign['is_reassign'], 'Reassigning an active delivery is allowed');
$assertSame(true, $reassign['needs_rider'], 'Reassigning checks the new rider');
$assertRejected(fn() => $plan('delivery', 'out_for_delivery', 'cod', 'out_for_delivery', 7, 7), 'already with that rider', 'Reassigning to the same rider');
$assertRejected(fn() => $plan('delivery', 'out_for_delivery', 'cod', 'completed', 7), 'proof of delivery', 'Kitchen cannot complete an active delivery');
$assertSame(false, $plan('delivery', 'out_for_delivery', 'cod', 'cancelled', 7)['is_reassign'], 'Cancelling an active delivery is still allowed');

// Bug 3: no dispatch without a rider, and only deliveries go out with a rider.
$assertRejected(fn() => $plan('delivery', 'ready', 'cod', 'out_for_delivery'), 'Choose a rider', 'Dispatch without a rider');
$assertRejected(fn() => $plan('takeout', 'ready', 'cod', 'out_for_delivery', null, 7), 'Only delivery orders', 'Takeout sent out with a rider');
$assertRejected(fn() => $plan('dine_in', 'ready', 'cod', 'out_for_delivery', null, 7), 'Only delivery orders', 'Dine-in sent out with a rider');
$assertSame(false, $plan('delivery', 'ready', 'cod', 'out_for_delivery', null, 7)['is_reassign'], 'First dispatch is not a reassignment');

// The normal kitchen flow, and steps that must not be skipped.
foreach ([['pending', 'confirmed'], ['confirmed', 'preparing'], ['preparing', 'ready'], ['ready', 'completed'], ['pending', 'cancelled']] as [$from, $to]) {
    $plan('takeout', $from, 'cod', $to);
}
$assertRejected(fn() => $plan('takeout', 'pending', 'cod', 'completed'), 'not allowed', 'Skipping from pending to completed');
$assertRejected(fn() => $plan('takeout', 'completed', 'cod', 'cancelled'), 'not allowed', 'Changing a completed order');
$assertRejected(fn() => $plan('takeout', 'cancelled', 'cod', 'confirmed'), 'not allowed', 'Reopening a cancelled order');

// Online payments (PayMongo): not cooked until paid; can always be cancelled.
$assertRejected(fn() => OrderStatusRules::plan('delivery', 'pending', 'online', 'confirmed', null, null, 'unpaid'), 'online payment', 'Unpaid online order confirmed');
$assertSame(false, OrderStatusRules::plan('delivery', 'pending', 'online', 'confirmed', null, null, 'paid')['mark_paid'], 'Paid online order can be confirmed');
$assertSame(false, OrderStatusRules::plan('takeout', 'pending', 'online', 'cancelled', null, null, 'unpaid')['mark_paid'], 'Unpaid online order can be cancelled');
$assertSame(false, OrderStatusRules::plan('takeout', 'ready', 'online', 'completed', null, null, 'paid')['mark_paid'], 'Completing an online order does not mark it paid again');

echo "Order status rule tests passed.\n";
