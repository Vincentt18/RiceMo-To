<?php
declare(strict_types=1);

/**
 * Quick POS sales with add-ons and spice, and counter payments by GCash (CounterPayment): POS sales
 * and QR table bills, how they print, how reports count them and that riders never owe cash for them.
 */
final class CounterPaymentTest extends ApiTestCase
{
    public function testPosSaleWithAddOnsAndSpiceIsPricedLikeTheMenu(): void
    {
        $staff = $this->signedIn('staff');
        $response = $staff->postJson('/api/orders/create.php', [
            'items' => [
                ['id' => $this->itemId('tapsilog-supreme'), 'quantity' => 2, 'addons' => [$this->addonId('Fried Egg')], 'spice' => 'mild'],
                ['id' => $this->itemId('tapsilog-supreme'), 'quantity' => 1, 'addons' => [], 'spice' => 'regular'],
            ],
            'order_type' => 'dine_in', 'payment_method' => 'cod', 'customer_name' => 'Walk-in customer', 'customer_phone' => '',
            'pos_cash' => true, 'pos_payment' => 'cash', 'cash_received' => '1000',
        ]);
        $this->assertStatus(201, $response);
        $order = $this->order((string)$response->json()['order_number']);
        self::assertSame('607.00', (string)$order['total'], '2 × (189 + 20) + 189');
        self::assertSame('cash', $order['paid_via']);
        self::assertNull($order['counter_reference']);

        $lines = $this->env->db->prepare('SELECT unit_price,quantity,options_json FROM order_items WHERE order_id=? ORDER BY id');
        $lines->execute([$order['id']]);
        $rows = $lines->fetchAll();
        self::assertSame(['209.00', '189.00'], array_column($rows, 'unit_price'));
        $options = json_decode((string)$rows[0]['options_json'], true);
        self::assertSame('Fried Egg', $options[0]['name']);
        self::assertSame(['spice' => 'mild'], $options[1]);
    }

    public function testPosSalePaidByGcashNeedsNoCashAndKeepsTheReference(): void
    {
        $staff = $this->signedIn('staff');
        $gcash = ['pos_cash' => true, 'pos_payment' => 'gcash'];

        $bad = $this->placeOrder($staff, [['tapsilog-supreme', 1]], $gcash + ['payment_reference' => 'ref#1']);
        $this->assertError(422, 'GCash reference', $bad);
        self::assertSame('payment_reference', $bad->json()['field']);
        $this->assertError(422, 'Cash or GCash', $this->placeOrder($staff, [['tapsilog-supreme', 1]], ['pos_cash' => true, 'pos_payment' => 'maya']));
        self::assertSame(0, $this->rowCount('orders'));

        $order = $this->placedOrder($staff, [['tapsilog-supreme', 1]], $gcash + ['payment_reference' => ' 1012 345 678 ']);
        self::assertSame('paid', $order['payment_status']);
        self::assertSame('cod', $order['payment_method']);
        self::assertSame('gcash', $order['paid_via']);
        self::assertSame('1012345678', $order['counter_reference']);
        self::assertNotNull($order['paid_at']);

        $plain = $this->placedOrder($staff, [['tapsilog-supreme', 1]], $gcash);
        self::assertSame('gcash', $plain['paid_via']);
        self::assertNull($plain['counter_reference'], 'The reference number is optional');

        $slip = $staff->get('/staff/print-order.php?order=' . rawurlencode((string)$order['order_number']) . '&copy=slip');
        $this->assertStatus(200, $slip);
        self::assertStringContainsString('GCash · Ref 1012345678', $slip->body);

        $listed = array_column($staff->get('/api/orders/list.php')->json()['orders'] ?? [], 'paid_via', 'order_number');
        self::assertSame('gcash', $listed[$order['order_number']] ?? null, 'The kitchen board can show GCASH · PAID');

        // A customer can't use the counter payment to mark their own order paid.
        $own = $this->placedOrder($this->signedIn('customer'), [['tapsilog-supreme', 1]], $gcash);
        self::assertSame('unpaid', $own['payment_status']);
        self::assertNull($own['paid_via']);
    }

    public function testTableBillCanBeSettledByGcash(): void
    {
        $this->env->db->exec('UPDATE store_settings SET qr_ordering_enabled=1 WHERE id=1');
        $code = bin2hex(random_bytes(16));
        $this->env->db->prepare("INSERT INTO dining_tables (label,code) VALUES ('4',?)")->execute([$code]);
        $diner = $this->anonymous();
        $page = $diner->get('/table.php?t=' . $code);
        self::assertSame(1, preg_match('/"csrf":"([a-f0-9]{64})"/', $page->body, $token));
        $diner->useToken($token[1]);
        $placed = $diner->postJson('/api/table/order.php', [
            't' => $code, 'customer_name' => 'Ana', 'accept_legal' => true,
            'items' => [['id' => $this->itemId('bicol-express'), 'quantity' => 1, 'addons' => []]],
        ]);
        $this->assertStatus(201, $placed);
        $cashier = $this->signedIn('staff');
        $order = $this->order((string)$placed->json()['order_number']);
        $this->assertStatus(200, $this->changeStatus($cashier, $order, 'confirmed'));
        $sessionId = $cashier->get('/api/tables/bills.php')->json()['bills'][0]['session_id'];

        $this->assertError(422, 'GCash reference', $cashier->postJson('/api/tables/settle.php', ['session_id' => $sessionId, 'payment_method' => 'gcash', 'payment_reference' => '!!']));
        $settled = $cashier->postJson('/api/tables/settle.php', ['session_id' => $sessionId, 'payment_method' => 'gcash', 'payment_reference' => '5566778899']);
        $this->assertStatus(200, $settled);
        self::assertSame('gcash', $settled->json()['method']);
        self::assertSame('5566778899', $settled->json()['reference']);
        self::assertSame('0.00', $settled->json()['change']);

        $order = $this->refreshOrder($order);
        self::assertSame('paid', $order['payment_status']);
        self::assertSame('gcash', $order['paid_via']);
        self::assertSame('5566778899', $order['counter_reference']);

        $bill = $cashier->get('/staff/print-bill.php?bill=' . $sessionId);
        $this->assertStatus(200, $bill);
        self::assertStringContainsString('PAID · GCash · Ref 5566778899', $bill->body);
    }

    public function testReportsCountCounterGcashApartFromCash(): void
    {
        $staff = $this->signedIn('staff');
        $this->placedOrder($staff, [['tapsilog-supreme', 1]], ['pos_cash' => true, 'pos_payment' => 'cash', 'cash_received' => '500']);
        $this->placedOrder($staff, [['tapsilog-supreme', 2]], ['pos_cash' => true, 'pos_payment' => 'gcash']);

        $period = ReportPeriod::fromRequest(['range' => 'today'], new DateTimeImmutable('now', new DateTimeZone(date_default_timezone_get())));
        $rows = array_column((new ReportService($this->env->db))->breakdown($period, 'payment_method'), null, 'key');
        self::assertSame(1, $rows['cod']['orders']);
        self::assertSame(1, $rows['gcash_counter']['orders']);
        self::assertSame(37800, $rows['gcash_counter']['net']);
        self::assertSame('GCash at the counter', $rows['gcash_counter']['label']);
    }

    public function testRidersNeverOweCashForOrdersPaidAtTheCounter(): void
    {
        $staff = $this->signedIn('staff');
        $riderBrowser = $this->signedIn('rider', ['email' => 'rico@example.test']);
        $riderId = $this->userId('rico@example.test');

        $counter = $this->placedOrder($staff, [['tapsilog-supreme', 1]], ['pos_cash' => true, 'pos_payment' => 'gcash']);
        $onDelivery = $this->placedOrder($this->signedIn('customer'), [['tapsilog-supreme', 1]]);
        foreach ([$counter, $onDelivery] as $order) {
            $this->env->db->prepare("UPDATE orders SET order_type='delivery',status='completed',completed_at=NOW(),payment_status='paid',rider_id=? WHERE id=?")->execute([$riderId, $order['id']]);
            $this->env->db->prepare("INSERT INTO delivery_proofs (order_id,rider_id,image_path) VALUES (?,?,'proof.jpg')")->execute([$order['id'], $riderId]);
        }

        $summary = $riderBrowser->get('/api/deliveries/history.php?period=all')->json()['summary'];
        self::assertSame(1, $summary['cod_due_count']);
        self::assertSame((float)$onDelivery['total'], (float)$summary['cod_due']);

        $admin = $this->signedIn('admin');
        $dashboard = $admin->get('/admin/dashboard.php')->body;
        self::assertStringContainsString((string)$onDelivery['order_number'], $dashboard);
        self::assertStringNotContainsString((string)$counter['order_number'], $dashboard);
        $this->assertError(422, 'not awaiting COD remittance', $admin->postJson('/api/deliveries/remit.php', ['order_id' => $counter['id']]));
    }
}
