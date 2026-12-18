<?php
declare(strict_types=1);

/** Placing orders (POST /api/orders/create.php): prices, stock, store hours, promos and counter cash. */
final class OrderCreationTest extends ApiTestCase
{
    public function testServerPricesTheOrderAndReservesStock(): void
    {
        $customer = $this->signedIn('customer');
        $before = $this->allStock();
        $lines = [
            // A tampered client: prices and totals sent by the browser must be ignored.
            ['id' => $this->itemId('tapsilog-supreme'), 'quantity' => 2, 'addons' => [$this->addonId('Fried Egg')], 'price' => 1, 'unit_price' => 1],
            ['id' => $this->itemId('iced-tea'), 'quantity' => 1, 'price' => 1],
        ];
        $response = $customer->postJson('/api/orders/create.php', [
            'items' => $lines, 'order_type' => 'takeout', 'payment_method' => 'cod', 'customer_name' => 'Juan Dela Cruz',
            'customer_phone' => '0917 123 4567', 'accept_legal' => true, 'total' => '1.00', 'subtotal' => '1.00', 'discount' => '999.00',
        ]);

        $this->assertStatus(201, $response);
        self::assertSame('467.00', $response->json()['total'], '2 × (Tapsilog ₱189 + egg ₱20) + iced tea ₱49');
        $order = $this->order((string)$response->json()['order_number']);
        self::assertSame(['467.00', '0.00', '0.00', '467.00'], [$order['subtotal'], $order['discount'], $order['delivery_fee'], $order['total']]);
        self::assertSame(['pending', 'unpaid', 'takeout'], [$order['status'], $order['payment_status'], $order['order_type']]);
        self::assertSame('09171234567', $order['customer_phone'], 'Phone numbers are stored without spaces');
        self::assertSame(2, $this->rowCount('order_items', 'order_id=?', [$order['id']]));

        $used = array_map(static fn (float $was, float $now): float => $was - $now, $before, $this->allStock());
        self::assertEquals([
            'Beef' => 260.0, 'Bottled Drink' => 1.0, 'Chicken' => 0.0, 'Cooking Oil' => 0.0,
            'Egg' => 4.0, 'Packaging' => 3.0, 'Pork' => 0.0, 'Rice' => 500.0,
            'Berries' => 0.0, 'Calamansi' => 0.0, 'Noodles' => 0.0, 'Potatoes' => 0.0, 'Salmon' => 0.0, 'Vegetables' => 0.0,
        ], array_combine(array_keys($before), $used), 'Stock reserved: the recipes × quantities, add-ons included');
    }

    public function testClosedStoreTakesNoOrders(): void
    {
        $customer = $this->signedIn('customer');
        $this->setStoreOpen(false);
        $before = $this->allStock();

        $this->assertError(422, 'closed', $this->placeOrder($customer, [['chicken-inasal', 1]]));
        self::assertSame(0, $this->rowCount('orders'));
        self::assertSame($before, $this->allStock());
    }

    public function testRunningOutOfAnIngredientRefusesTheWholeOrder(): void
    {
        $customer = $this->signedIn('customer');
        $this->setStock('Beef', 200, 0); // two Tapsilog need 260 g
        $before = $this->allStock();

        $this->assertError(422, 'Not enough stock for Beef', $this->placeOrder($customer, [['tapsilog-supreme', 2]]));

        // Rice is deducted before beef: that partial deduction must be rolled back too.
        self::assertSame($before, $this->allStock());
        self::assertSame(0, $this->rowCount('orders'));
        self::assertSame(0, $this->rowCount('order_items'));
        self::assertSame(0, $this->rowCount('inventory_logs'));
    }

    public function testItemAtItsLowStockLevelIsUnavailable(): void
    {
        $customer = $this->signedIn('customer');
        $this->setStock('Beef', 1000, 1000);

        $this->assertError(422, 'Low stock for Beef', $this->placeOrder($customer, [['tapsilog-supreme', 1]]));
        $this->assertStatus(201, $this->placeOrder($customer, [['chicken-inasal', 1]]), 'Items without beef can still be ordered');
    }

    public function testInvalidItemsAreRefused(): void
    {
        $customer = $this->signedIn('customer');
        $this->assertError(422, 'Invalid item quantity', $this->placeOrder($customer, [['tapsilog-supreme', 0]]));
        $this->assertError(422, 'Invalid item quantity', $this->placeOrder($customer, [['tapsilog-supreme', 51]]));
        $this->assertError(422, 'unavailable', $customer->postJson('/api/orders/create.php', [
            'items' => [['id' => 999999, 'quantity' => 1]], 'order_type' => 'takeout', 'payment_method' => 'cod',
            'customer_name' => 'Juan', 'customer_phone' => self::PHONE, 'accept_legal' => true,
        ]));
        $this->env->db->exec("UPDATE menu_items SET is_available=0 WHERE slug='bicol-express'");
        $this->assertError(422, 'unavailable', $this->placeOrder($customer, [['bicol-express', 1]]));
        self::assertSame(0, $this->rowCount('orders'));
    }

    public function testCustomerMustAcceptThePrivacyNoticeAndTerms(): void
    {
        $customer = $this->signedIn('customer');
        $this->assertError(422, 'Privacy Notice', $this->placeOrder($customer, [['tapsilog-supreme', 1]], ['accept_legal' => false]));
        self::assertSame(0, $this->rowCount('orders'));
    }

    public function testPromoCodeMinimumDiscountAndOneUsePerCustomer(): void
    {
        $customer = $this->signedIn('customer');

        $this->assertError(422, 'minimum order', $this->placeOrder($customer, [['tapsilog-supreme', 1]], ['promo_code' => 'RICE10']));

        $first = $this->placedOrder($customer, [['tapsilog-supreme', 2]], ['promo_code' => 'rice10']);
        self::assertSame(['378.00', '37.80', '340.20', 'RICE10'], [$first['subtotal'], $first['discount'], $first['total'], $first['promo_code']], '10% off ₱378');

        $this->assertError(422, 'usage limit', $this->placeOrder($customer, [['tapsilog-supreme', 2]], ['promo_code' => 'RICE10']));

        // A cancelled order gives the use back.
        $this->assertStatus(200, $customer->postJson('/api/orders/cancel.php', ['order_number' => $first['order_number']]));
        $this->assertStatus(201, $this->placeOrder($customer, [['tapsilog-supreme', 2]], ['promo_code' => 'RICE10']));
    }

    public function testPromoCodeStopsAtItsTotalLimit(): void
    {
        $this->env->db->exec("UPDATE promos SET max_uses=1 WHERE code='RICE10'");
        $this->placedOrder($this->signedIn('customer'), [['tapsilog-supreme', 2]], ['promo_code' => 'RICE10']);

        $this->assertError(422, 'maximum number of uses', $this->placeOrder($this->signedIn('customer'), [['tapsilog-supreme', 2]], ['promo_code' => 'RICE10']));
    }

    public function testUnknownOrInactivePromoCodeIsRefused(): void
    {
        $customer = $this->signedIn('customer');
        $this->assertError(422, 'invalid', $this->placeOrder($customer, [['tapsilog-supreme', 2]], ['promo_code' => 'FREEFOOD']));
        $this->env->db->exec("UPDATE promos SET active=0 WHERE code='RICE10'");
        $this->assertError(422, 'invalid', $this->placeOrder($customer, [['tapsilog-supreme', 2]], ['promo_code' => 'RICE10']));
    }

    public function testCounterCashMustCoverTheTotal(): void
    {
        $staff = $this->signedIn('staff');

        $this->assertError(422, 'must cover the order total', $this->placeOrder($staff, [['tapsilog-supreme', 1]], ['pos_cash' => true, 'cash_received' => '188.99']));
        $this->assertError(422, 'valid cash amount', $this->placeOrder($staff, [['tapsilog-supreme', 1]], ['pos_cash' => true, 'cash_received' => ['189']]));
        self::assertSame(0, $this->rowCount('orders'));

        $order = $this->placedOrder($staff, [['tapsilog-supreme', 1]], ['pos_cash' => true, 'cash_received' => '200.00']);
        self::assertSame('paid', $order['payment_status']);
        self::assertNull($order['user_id'], 'A walk-in order belongs to no customer account');
    }

    public function testWalkInSaleNeedsNoPhoneButDeliveriesDo(): void
    {
        $staff = $this->signedIn('staff');
        $cash = ['pos_cash' => true, 'cash_received' => '1000'];
        self::assertSame('', $this->placedOrder($staff, [['tapsilog-supreme', 1]], $cash + ['customer_phone' => ''])['customer_phone']);
        self::assertSame('', $this->placedOrder($staff, [['tapsilog-supreme', 1]], $cash + ['customer_phone' => 'N/A', 'order_type' => 'dine_in'])['customer_phone'], 'Older POS pages send N/A');
        $this->assertError(422, 'valid Philippine mobile number', $this->placeOrder($staff, [['tapsilog-supreme', 1]], $cash + ['customer_phone' => '12345']));
        $this->assertError(422, 'valid Philippine mobile number', $this->placeOrder($staff, [['tapsilog-supreme', 1]], $cash + [
            'customer_phone' => '', 'order_type' => 'delivery', 'delivery_address' => 'Lemery, Batangas', 'delivery_lat' => 13.88, 'delivery_lng' => 120.91,
        ]));
        $this->assertError(422, 'valid Philippine mobile number', $this->placeOrder($this->signedIn('customer'), [['tapsilog-supreme', 1]], ['customer_phone' => '']));
    }

    public function testCustomerCannotMarkTheirOwnOrderPaid(): void
    {
        $customer = $this->signedIn('customer');
        $order = $this->placedOrder($customer, [['tapsilog-supreme', 1]], ['pos_cash' => true, 'cash_received' => '500']);
        self::assertSame('unpaid', $order['payment_status']);

        $this->assertError(422, 'Demo online payment is disabled', $this->placeOrder($customer, [['tapsilog-supreme', 1]], ['payment_method' => 'sandbox']));
    }
}
