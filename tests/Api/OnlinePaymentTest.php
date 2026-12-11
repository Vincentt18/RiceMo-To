<?php
declare(strict_types=1);

/**
 * "Pay online" orders through (fake) PayMongo: checkout, the webhook, and refunds.
 * The site must believe PayMongo's API, never the webhook body, and must never refund twice.
 */
final class OnlinePaymentTest extends ApiTestCase
{
    /**
     * @param list<array{0:string, 1:int, 2?:list<string>}> $items
     * @return array{0: Browser, 1: array<string, mixed>} The customer and their unpaid online order.
     */
    private function onlineOrder(array $items = [['tapsilog-supreme', 2]]): array
    {
        $customer = $this->signedIn('customer');
        $response = $this->placeOrder($customer, $items, ['payment_method' => 'online']);
        $this->assertStatus(201, $response);
        $order = $this->order((string)$response->json()['order_number']);
        self::assertStringStartsWith('https://checkout.fake-paymongo.test/cs_', (string)$response->json()['payment_url']);
        return [$customer, $order];
    }

    /** @return array{0: Browser, 1: array<string, mixed>} The customer and their paid online order. */
    private function paidOnlineOrder(): array
    {
        [$customer, $order] = $this->onlineOrder();
        $this->payMongo->pay((string)$order['payment_reference']);
        $this->assertStatus(200, $this->sendPaidWebhook((string)$order['payment_reference']));
        $order = $this->refreshOrder($order);
        self::assertSame('paid', $order['payment_status']);
        return [$customer, $order];
    }

    public function testCheckoutIsForTheExactOrderTotal(): void
    {
        [, $order] = $this->onlineOrder([['tapsilog-supreme', 2], ['iced-tea', 1]]);

        $session = $this->payMongo->state()['sessions'][$order['payment_reference']] ?? null;
        self::assertIsArray($session, 'The order keeps its PayMongo checkout session');
        self::assertSame(42700, $session['amount'], '₱427.00 in centavos');
        self::assertSame($order['order_number'], $session['reference']);
        self::assertSame(['pending', 'unpaid'], [$order['status'], $order['payment_status']]);
    }

    public function testWebhookWithABadSignatureIsRefused(): void
    {
        [, $order] = $this->onlineOrder();
        $sessionId = (string)$order['payment_reference'];
        $this->payMongo->pay($sessionId);

        $this->assertStatus(401, $this->sendPaidWebhook($sessionId, secret: 'whsk_wrongSecret'));
        $this->assertStatus(401, $this->sendPaidWebhook($sessionId, timestamp: time() - 3600), 'A replayed old event');
        $this->assertStatus(401, $this->anonymous()->request('POST', '/api/payments/webhook.php', '{"data":{}}', ['Content-Type: application/json']), 'No signature');
        self::assertSame('unpaid', $this->refreshOrder($order)['payment_status']);
    }

    public function testLiveEventIsIgnoredWhileUsingATestKey(): void
    {
        [, $order] = $this->onlineOrder();
        $this->payMongo->pay((string)$order['payment_reference']);

        $response = $this->sendPaidWebhook((string)$order['payment_reference'], liveMode: true);
        $this->assertStatus(200, $response);
        self::assertSame('mode', $response->json()['ignored'] ?? null);
        self::assertSame('unpaid', $this->refreshOrder($order)['payment_status']);
    }

    public function testWebhookAloneCannotMarkAnOrderPaid(): void
    {
        [, $order] = $this->onlineOrder();

        // A correctly signed event, but PayMongo's API says nobody has paid.
        $this->assertStatus(200, $this->sendPaidWebhook((string)$order['payment_reference']));
        self::assertSame('unpaid', $this->refreshOrder($order)['payment_status']);
    }

    public function testPaymentIsRecordedOnceEvenIfTheWebhookRepeats(): void
    {
        [, $order] = $this->paidOnlineOrder();
        $this->assertStatus(200, $this->sendPaidWebhook((string)$order['payment_reference']), 'PayMongo retries events');

        $order = $this->refreshOrder($order);
        self::assertSame(['paid', 'gcash', 'pending'], [$order['payment_status'], $order['paid_via'], $order['status']]);
        self::assertNotNull($order['paid_at']);
        self::assertSame(1, $this->rowCount('activity_logs', "action='online_payment_received' AND entity_id=?", [$order['id']]));
    }

    public function testAPaymentOfTheWrongAmountIsNotAccepted(): void
    {
        [, $order] = $this->onlineOrder();
        $this->payMongo->pay((string)$order['payment_reference'], 100);

        $this->assertStatus(500, $this->sendPaidWebhook((string)$order['payment_reference']));
        self::assertSame('unpaid', $this->refreshOrder($order)['payment_status']);
        self::assertStringContainsString('does not match', $this->env->errors());
    }

    public function testKitchenWaitsForPaymentAndFindsItWithoutTheWebhook(): void
    {
        [, $order] = $this->onlineOrder();
        $kitchen = $this->signedIn('staff');

        $this->assertError(422, 'Waiting for the customer’s online payment', $this->changeStatus($kitchen, $order, 'confirmed'));

        // Paid, but the webhook never arrived (InfinityFree may block it): the kitchen asks PayMongo.
        $this->payMongo->pay((string)$order['payment_reference'], method: 'paymaya');
        $this->assertStatus(200, $this->changeStatus($kitchen, $order, 'confirmed'));
        $order = $this->refreshOrder($order);
        self::assertSame(['confirmed', 'paid', 'paymaya'], [$order['status'], $order['payment_status'], $order['paid_via']]);
    }

    public function testCancellingAPaidOrderRefundsItInFullOnce(): void
    {
        $before = $this->allStock();
        [, $order] = $this->paidOnlineOrder();
        $kitchen = $this->signedIn('staff');

        $response = $this->changeStatus($kitchen, $order, 'cancelled');
        $this->assertStatus(200, $response);
        self::assertStringContainsString('is being refunded', (string)$response->json()['notice']);

        $refunds = $this->payMongo->refunds();
        self::assertCount(1, $refunds);
        self::assertSame(37800, $refunds[0]['amount'], 'The whole ₱378.00');
        self::assertStringStartsWith('pay_', $refunds[0]['payment_id']);
        $order = $this->refreshOrder($order);
        self::assertSame(['cancelled', 'refunded'], [$order['status'], $order['payment_status']]);
        self::assertSame($before, $this->allStock());

        $this->assertStatus(422, $this->signedIn('admin')->postJson('/api/payments/refund.php', ['order_id' => (int)$order['id'], 'action' => 'retry']));
        self::assertCount(1, $this->payMongo->refunds(), 'Nothing is refunded twice');
    }

    public function testFailedRefundWaitsForAnAdminToRetry(): void
    {
        [$customer, $order] = $this->paidOnlineOrder();
        $this->payMongo->failRefunds();

        $response = $customer->postJson('/api/orders/cancel.php', ['order_number' => $order['order_number']]);
        $this->assertStatus(200, $response);
        self::assertSame('paid', $response->json()['payment_status'], 'Not refunded yet');
        self::assertSame(1, $this->rowCount('activity_logs', "action='online_refund_failed' AND entity_id=?", [$order['id']]));

        $retry = ['order_id' => (int)$order['id'], 'action' => 'retry'];
        $this->assertStatus(403, $this->signedIn('staff')->postJson('/api/payments/refund.php', $retry), 'Only an admin handles refunds');
        $admin = $this->signedIn('admin');
        $this->assertStatus(502, $admin->postJson('/api/payments/refund.php', $retry));
        self::assertSame('paid', $this->refreshOrder($order)['payment_status']);

        $this->payMongo->failRefunds(false);
        $this->assertStatus(200, $admin->postJson('/api/payments/refund.php', $retry));
        self::assertSame('refunded', $this->refreshOrder($order)['payment_status']);
        self::assertCount(1, $this->payMongo->refunds());

        $this->assertError(422, 'no refund waiting', $admin->postJson('/api/payments/refund.php', $retry));
        self::assertCount(1, $this->payMongo->refunds());
    }

    public function testAdminCanRecordARefundMadeInThePayMongoDashboard(): void
    {
        [$customer, $order] = $this->paidOnlineOrder();
        $this->payMongo->failRefunds();
        $this->assertStatus(200, $customer->postJson('/api/orders/cancel.php', ['order_number' => $order['order_number']]));

        $this->assertStatus(200, $this->signedIn('admin')->postJson('/api/payments/refund.php', ['order_id' => (int)$order['id'], 'action' => 'mark']));
        self::assertSame('refunded', $this->refreshOrder($order)['payment_status']);
        self::assertSame([], $this->payMongo->refunds(), 'Marking does not call PayMongo');
    }

    public function testPaymentArrivingAfterTheOrderWasCancelledIsRefunded(): void
    {
        [$customer, $order] = $this->onlineOrder();
        $this->assertStatus(200, $customer->postJson('/api/orders/cancel.php', ['order_number' => $order['order_number']]));

        // The customer finishes paying on PayMongo's page anyway.
        $this->payMongo->pay((string)$order['payment_reference']);
        $this->assertStatus(200, $this->sendPaidWebhook((string)$order['payment_reference']));

        $order = $this->refreshOrder($order);
        self::assertSame(['cancelled', 'refunded'], [$order['status'], $order['payment_status']]);
        self::assertCount(1, $this->payMongo->refunds());
    }

    public function testOnlinePaymentIsForCustomersOnly(): void
    {
        $this->assertError(422, 'Online payment is not available', $this->placeOrder($this->signedIn('staff'), [['tapsilog-supreme', 1]], ['payment_method' => 'online']));
    }

    public function testPayMongoMinimumIsEnforced(): void
    {
        $this->env->db->exec("UPDATE menu_items SET price=15.00 WHERE slug='iced-tea'");
        $customer = $this->signedIn('customer');
        $before = $this->allStock();

        $this->assertError(502, 'at least ₱20.00', $this->placeOrder($customer, [['iced-tea', 1]], ['payment_method' => 'online']));
        self::assertSame($before, $this->allStock(), 'The refused order gives its stock back');
        self::assertSame('cancelled', $this->value('SELECT status FROM orders'));
    }
}
