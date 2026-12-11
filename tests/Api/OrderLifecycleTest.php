<?php
declare(strict_types=1);

/** The kitchen's status changes and cancellations: stock is reserved once and given back once. */
final class OrderLifecycleTest extends ApiTestCase
{
    public function testCustomerCancelGivesStockBackExactlyOnce(): void
    {
        $customer = $this->signedIn('customer');
        $before = $this->allStock();
        $order = $this->placedOrder($customer, [['crispy-porksilog', 2, ['Extra Garlic Rice', 'Extra Chili Oil']]]);
        self::assertNotSame($before, $this->allStock());

        $this->assertStatus(200, $customer->postJson('/api/orders/cancel.php', ['order_number' => $order['order_number']]));
        self::assertSame($before, $this->allStock());
        self::assertSame('cancelled', $this->refreshOrder($order)['status']);

        $this->assertError(422, 'only be cancelled while it is pending', $customer->postJson('/api/orders/cancel.php', ['order_number' => $order['order_number']]));
        self::assertSame($before, $this->allStock(), 'A second cancel must not add the stock back again');
        self::assertSame(
            $this->rowCount('inventory_logs', "order_id=? AND action='deduction'", [$order['id']]),
            $this->rowCount('inventory_logs', "order_id=? AND action='restock'", [$order['id']])
        );
    }

    public function testCustomerCannotCancelSomeoneElsesOrder(): void
    {
        $owner = $this->signedIn('customer');
        $order = $this->placedOrder($owner, [['chicken-inasal', 1]]);

        $this->assertStatus(404, $this->signedIn('customer')->postJson('/api/orders/cancel.php', ['order_number' => $order['order_number']]));
        self::assertSame('pending', $this->refreshOrder($order)['status']);
    }

    public function testCustomerCannotCancelOnceTheKitchenConfirmed(): void
    {
        $customer = $this->signedIn('customer');
        $order = $this->placedOrder($customer, [['chicken-inasal', 1]]);
        $this->assertStatus(200, $this->changeStatus($this->signedIn('staff'), $order, 'confirmed'));

        $this->assertError(422, 'only be cancelled while it is pending', $customer->postJson('/api/orders/cancel.php', ['order_number' => $order['order_number']]));
        self::assertSame('confirmed', $this->refreshOrder($order)['status']);
    }

    public function testTakeoutFromPlacedToCompletedDeductsStockOnceAndCollectsCash(): void
    {
        $customer = $this->signedIn('customer');
        $kitchen = $this->signedIn('staff');
        $order = $this->placedOrder($customer, [['bicol-express', 1]]);
        $afterPlacing = $this->allStock();

        foreach (['confirmed', 'preparing', 'ready', 'completed'] as $status) {
            $this->assertStatus(200, $this->changeStatus($kitchen, $order, $status), "Changing to {$status}");
        }

        self::assertSame($afterPlacing, $this->allStock(), 'Confirming must not deduct the stock a second time');
        $order = $this->refreshOrder($order);
        self::assertSame(['completed', 'paid'], [$order['status'], $order['payment_status']], 'Counter cash is collected on completion');
        self::assertNotNull($order['confirmed_at']);
        self::assertNotNull($order['completed_at']);
        self::assertSame(5, $this->rowCount('order_status_history', 'order_id=?', [$order['id']]));
        $this->assertError(422, 'not allowed', $this->changeStatus($kitchen, $order, 'cancelled'), 'A completed order stays completed');

        $subjects = array_column($this->env->capturedEmails(), 'subject');
        self::assertContains("We’ve got your order {$order['order_number']}", $subjects);
        self::assertContains("Thanks for your order {$order['order_number']}", $subjects);
    }

    public function testKitchenCancelGivesStockBackExactlyOnce(): void
    {
        $customer = $this->signedIn('customer');
        $kitchen = $this->signedIn('staff');
        $before = $this->allStock();
        $order = $this->placedOrder($customer, [['tapsilog-supreme', 1, ['Fried Egg']]]);
        $this->assertStatus(200, $this->changeStatus($kitchen, $order, 'confirmed'));
        $this->assertStatus(200, $this->changeStatus($kitchen, $order, 'preparing'));

        $this->assertStatus(200, $this->changeStatus($kitchen, $order, 'cancelled'));
        self::assertSame($before, $this->allStock());

        $this->assertError(422, 'not allowed', $this->changeStatus($kitchen, $order, 'cancelled'));
        $this->assertError(422, 'not allowed', $this->changeStatus($kitchen, $order, 'confirmed'), 'A cancelled order cannot come back');
        self::assertSame($before, $this->allStock());

        $emails = $this->env->capturedEmails();
        self::assertSame("Order {$order['order_number']} was cancelled", end($emails)['subject']);
        self::assertSame('customer1@example.test', end($emails)['to']);
    }

    public function testKitchenCannotSkipStepsOrSendTakeoutWithARider(): void
    {
        $kitchen = $this->signedIn('staff');
        $order = $this->placedOrder($this->signedIn('customer'), [['chicken-inasal', 1]]);

        $this->assertError(422, 'not allowed', $this->changeStatus($kitchen, $order, 'completed'));
        $this->assertError(422, 'not allowed', $this->changeStatus($kitchen, $order, 'ready'));
        $this->assertError(422, 'Only delivery orders', $this->changeStatus($kitchen, $order, 'out_for_delivery', ['rider_id' => 1]));
        $this->assertError(422, 'Invalid order status', $this->changeStatus($kitchen, $order, 'eaten'));
        self::assertSame('pending', $this->refreshOrder($order)['status']);
    }

    public function testCustomersWhoTurnedOffOrderEmailsGetNone(): void
    {
        $customer = $this->signedIn('customer', ['order_emails' => 0]);
        $order = $this->placedOrder($customer, [['chicken-inasal', 1]]);
        $this->assertStatus(200, $this->changeStatus($this->signedIn('staff'), $order, 'confirmed'));

        self::assertSame([], $this->env->capturedEmails());
    }
}
