<?php
declare(strict_types=1);

/**
 * QR table ordering: diners order from table.php with a name only, a phone's first order waits for
 * staff, later ones go straight to the kitchen, and the table pays its whole bill at the POS.
 */
final class TableOrderingTest extends ApiTestCase
{
    public function testFirstOrderFromAPhoneWaitsForStaffAndLaterOnesGoStraightToTheKitchen(): void
    {
        $this->enableQr();
        $code = $this->createTable('4');
        $kitchen = $this->signedIn('staff');
        $ana = $this->diner($code);

        $first = $this->tableOrder($ana, $code, [['tapsilog-supreme', 1, ['Fried Egg']]], ['customer_name' => '  Ana   Cruz ']);
        $this->assertStatus(201, $first);
        self::assertSame('pending', $first->json()['status']);
        $order = $this->order((string)$first->json()['order_number']);
        self::assertSame('dine_in', $order['order_type']);
        self::assertSame('Ana Cruz', $order['customer_name']);
        self::assertSame('', $order['customer_phone']);
        self::assertNull($order['user_id']);
        self::assertSame('unpaid', $order['payment_status']);
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', (string)$order['guest_token_hash']);
        self::assertSame(1, $this->rowCount('activity_logs', "action='policy_accepted' AND user_id IS NULL AND entity_id=?", [$order['id']]));

        // Staff see it on the kitchen board with its table, and accept it.
        $board = $kitchen->get('/api/orders/list.php')->json()['orders'];
        self::assertSame('4', $board[0]['table_label']);
        $this->assertStatus(200, $this->changeStatus($kitchen, $order, 'confirmed'));

        $second = $this->tableOrder($ana, $code, [['iced-tea', 2]]);
        $this->assertStatus(201, $second);
        self::assertSame('confirmed', $second->json()['status'], 'An accepted phone’s next order goes straight to the kitchen');
        $secondOrder = $this->order((string)$second->json()['order_number']);
        self::assertSame($order['table_session_id'], $secondOrder['table_session_id'], 'Both orders are on one bill');
        self::assertNotNull($secondOrder['confirmed_at']);

        // Another phone at the same table joins the bill but still waits for staff.
        $ben = $this->diner($code);
        $third = $this->tableOrder($ben, $code, [['chicken-inasal', 1]], ['customer_name' => 'Ben']);
        $this->assertStatus(201, $third);
        self::assertSame('pending', $third->json()['status']);
        self::assertSame($order['table_session_id'], $this->order((string)$third->json()['order_number'])['table_session_id']);

        // Each phone sees only its own orders, and the whole table's bill.
        $status = $ana->get('/api/table/status.php?t=' . $code)->json();
        self::assertSame([$second->json()['order_number'], $first->json()['order_number']], array_column($status['orders'], 'order_number'));
        self::assertSame('Sent to the kitchen', $status['orders'][1]['status_text']);
        $billCents = 0;
        foreach ([$first, $second, $third] as $placed) {
            $billCents += Money::toCents((string)$placed->json()['total']);
        }
        self::assertSame(Money::fromCents($billCents), $status['bill_total']);
        self::assertCount(1, $ben->get('/api/table/status.php?t=' . $code)->json()['orders']);
        self::assertSame([], $this->anonymous()->get('/api/table/status.php?t=' . $code)->json()['orders'], 'A phone that never ordered sees nothing');

        // The kitchen ticket and slip name the table.
        $ticket = $kitchen->get('/staff/print-order.php?order=' . $first->json()['order_number']);
        self::assertStringContainsString('TABLE 4', $ticket->body);
        $slip = $kitchen->get('/staff/print-order.php?copy=slip&order=' . $first->json()['order_number']);
        self::assertStringContainsString('Table bill, pay at the counter', $slip->body);
    }

    public function testSettlingTheBillMarksItsOrdersPaidAndTheNextDinersStartANewBill(): void
    {
        $this->enableQr();
        $code = $this->createTable('7');
        $kitchen = $this->signedIn('staff');
        $ana = $this->diner($code);
        $placed = $this->tableOrder($ana, $code, [['bicol-express', 2]]);
        $this->assertStatus(201, $placed);
        $order = $this->order((string)$placed->json()['order_number']);
        foreach (['confirmed', 'preparing', 'ready', 'completed'] as $next) {
            $this->assertStatus(200, $this->changeStatus($kitchen, $order, $next));
        }
        self::assertSame('unpaid', $this->refreshOrder($order)['payment_status'], 'Serving a table order doesn’t mark it paid');

        $ben = $this->diner($code);
        $waiting = $this->order((string)$this->tableOrder($ben, $code, [['iced-tea', 1]], ['customer_name' => 'Ben'])->json()['order_number']);

        $bills = $kitchen->get('/api/tables/bills.php')->json()['bills'];
        self::assertCount(1, $bills);
        self::assertSame('7', $bills[0]['table_label']);
        self::assertSame(1, $bills[0]['waiting']);
        $sessionId = $bills[0]['session_id'];

        $this->assertError(422, 'waiting in New', $kitchen->postJson('/api/tables/settle.php', ['session_id' => $sessionId, 'cash_received' => '5000']));
        $this->assertStatus(200, $this->changeStatus($kitchen, $waiting, 'cancelled'));
        $total = (string)$order['total'];
        self::assertSame($total, $kitchen->get('/api/tables/bills.php')->json()['bills'][0]['total_due'], 'A cancelled order is not on the bill');

        $short = $kitchen->postJson('/api/tables/settle.php', ['session_id' => $sessionId, 'cash_received' => '1.00']);
        $this->assertError(422, 'must cover', $short);
        self::assertSame('cash_received', $short->json()['field']);

        $settled = $kitchen->postJson('/api/tables/settle.php', ['session_id' => $sessionId, 'cash_received' => '1000']);
        $this->assertStatus(200, $settled);
        self::assertSame($total, $settled->json()['total']);
        self::assertSame(Money::fromCents(100000 - Money::toCents($total)), $settled->json()['change']);
        self::assertSame([$order['order_number']], $settled->json()['order_numbers']);
        self::assertSame('paid', $this->refreshOrder($order)['payment_status']);
        self::assertSame('unpaid', $this->refreshOrder($waiting)['payment_status']);
        self::assertNotNull($this->value('SELECT closed_at FROM table_sessions WHERE id=?', [$sessionId]));
        self::assertSame(1, $this->rowCount('activity_logs', "action='table_bill_settled' AND entity_id=?", [$sessionId]));
        self::assertSame([], $kitchen->get('/api/tables/bills.php')->json()['bills']);
        $this->assertError(422, 'already settled', $kitchen->postJson('/api/tables/settle.php', ['session_id' => $sessionId, 'cash_received' => '1000']));

        $bill = $kitchen->get('/staff/print-bill.php?bill=' . $sessionId . '&cash=1000');
        $this->assertStatus(200, $bill);
        self::assertStringContainsString('TABLE 7', $bill->body);
        self::assertStringContainsString('PAID', $bill->body);
        self::assertStringNotContainsString($waiting['order_number'], $bill->body);

        // The same phone after the bill is closed: a new bill, checked by staff again.
        $again = $this->tableOrder($ana, $code, [['iced-tea', 1]]);
        $this->assertStatus(201, $again);
        self::assertSame('pending', $again->json()['status']);
        self::assertNotSame($order['table_session_id'], $this->order((string)$again->json()['order_number'])['table_session_id']);
    }

    public function testTableOrdersAreRefusedWhenTheyShouldBe(): void
    {
        $code = $this->createTable('2');

        // Off by default.
        $page = $this->anonymous()->get('/table.php?t=' . $code);
        $this->assertStatus(200, $page);
        self::assertStringContainsString('Ordering from the table is off right now', $page->body);
        $diner = $this->anonymous();
        $diner->useToken($this->tokenFrom($this->anonymous()->get('/login.php')->body) ?? '');
        $this->assertStatus(419, $diner->postJson('/api/table/order.php', $this->orderBody($code, [['iced-tea', 1]])), 'A token from another visitor’s session is refused');

        $this->enableQr();
        $diner = $this->diner($code);
        $this->setQrSetting(false);
        $this->assertError(422, 'not available', $this->tableOrder($diner, $code, [['iced-tea', 1]]));
        $this->enableQr();

        $this->assertError(404, 'no longer works', $this->tableOrder($diner, str_repeat('a', 32), [['iced-tea', 1]]));
        $this->assertStatus(404, $this->anonymous()->get('/table.php?t=' . str_repeat('a', 32)));
        $this->assertStatus(419, $diner->postJson('/api/table/order.php', $this->orderBody($code, [['iced-tea', 1]]), false));

        $noName = $this->tableOrder($diner, $code, [['iced-tea', 1]], ['customer_name' => '   ']);
        $this->assertError(422, 'Enter your name', $noName);
        self::assertSame('customer_name', $noName->json()['field']);
        $this->assertError(422, 'Privacy Notice', $this->tableOrder($diner, $code, [['iced-tea', 1]], ['accept_legal' => false]));

        $this->setStoreOpen(false);
        $this->assertError(422, 'closed', $this->tableOrder($diner, $code, [['iced-tea', 1]]));
        self::assertStringContainsString('We’re closed right now', $this->anonymous()->get('/table.php?t=' . $code)->body);
        $this->setStoreOpen(true);

        $this->env->db->prepare('UPDATE dining_tables SET is_active=0 WHERE code=?')->execute([$code]);
        $this->assertError(404, 'no longer works', $this->tableOrder($diner, $code, [['iced-tea', 1]]));
        self::assertSame(0, $this->rowCount('orders'));
    }

    public function testAdminManagesTablesAndPrintsTheirQrCodes(): void
    {
        $admin = $this->signedIn('admin');
        $this->assertSaved('Table Patio 1 added. Print its QR code below.', $admin->postForm('/admin/tables.php', ['action' => 'create', 'label' => ' Patio  1 ']));
        $this->assertRejected('already a table called Patio 1', $admin->postForm('/admin/tables.php', ['action' => 'create', 'label' => 'Patio 1']));
        $this->assertRejected('Enter a table name', $admin->postForm('/admin/tables.php', ['action' => 'create', 'label' => '']));
        $id = (int)$this->value("SELECT id FROM dining_tables WHERE label='Patio 1'");
        $code = (string)$this->value('SELECT code FROM dining_tables WHERE id=?', [$id]);
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $code);

        $this->assertSaved('Table renamed to Patio 2. Its QR code still works.', $admin->postForm('/admin/tables.php', ['action' => 'rename', 'table_id' => $id, 'label' => 'Patio 2']));
        $sheet = $admin->get('/admin/table-qr.php');
        $this->assertStatus(200, $sheet);
        self::assertStringContainsString('Table Patio 2', $sheet->body);
        self::assertStringContainsString('<svg', $sheet->body);

        $admin->postForm('/admin/tables.php', ['action' => 'new_code', 'table_id' => $id]);
        self::assertNotSame($code, $this->value('SELECT code FROM dining_tables WHERE id=?', [$id]), 'The old QR code stops working');

        $admin->postForm('/admin/tables.php', ['action' => 'set_active', 'table_id' => $id, 'active' => '0']);
        self::assertSame(0, (int)$this->value('SELECT is_active FROM dining_tables WHERE id=?', [$id]));
        self::assertStringNotContainsString('Table Patio 2', $admin->get('/admin/table-qr.php')->body, 'A stopped table is left off the sheet');

        self::assertSame(0, (int)$this->value('SELECT qr_ordering_enabled FROM store_settings WHERE id=1'), 'QR ordering starts off');
        $this->assertSaved('Table QR ordering is on. Diners can order by scanning a table’s QR code.', $admin->postForm('/admin/tables.php', ['action' => 'set_qr', 'enabled' => '1']));
        self::assertSame(1, (int)$this->value('SELECT qr_ordering_enabled FROM store_settings WHERE id=1'));
        self::assertSame(1, $this->rowCount('activity_logs', "action='qr_ordering_enabled'"));
    }

    // ---- Helpers ---------------------------------------------------------------------------

    private function enableQr(): void
    {
        $this->setQrSetting(true);
    }

    private function setQrSetting(bool $on): void
    {
        $this->env->db->prepare('UPDATE store_settings SET qr_ordering_enabled=? WHERE id=1')->execute([$on ? 1 : 0]);
    }

    /** A table taking orders; returns its QR code. */
    private function createTable(string $label): string
    {
        $code = bin2hex(random_bytes(16));
        $this->env->db->prepare('INSERT INTO dining_tables (label,code) VALUES (?,?)')->execute([$label, $code]);
        return $code;
    }

    /** A phone that opened the table's page (which gives it a form token and a guest cookie). */
    private function diner(string $code): Browser
    {
        $browser = $this->anonymous();
        $page = $browser->get('/table.php?t=' . $code);
        $this->assertStatus(200, $page);
        $token = $this->tokenFrom($page->body);
        self::assertNotNull($token, 'The table page gives a form token');
        $browser->useToken($token);
        return $browser;
    }

    private function tokenFrom(string $html): ?string
    {
        if (preg_match('/"csrf":"([a-f0-9]{64})"/', $html, $match) === 1 || preg_match('/name="csrf_token" value="([a-f0-9]{64})"/', $html, $match) === 1) {
            return $match[1];
        }
        return null;
    }

    /**
     * @param list<array{0:string, 1:int, 2?:list<string>}> $items
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private function orderBody(string $code, array $items, array $extra = []): array
    {
        return array_merge([
            't' => $code,
            'customer_name' => 'Ana',
            'accept_legal' => true,
            'items' => array_map(fn (array $item): array => [
                'id' => $this->itemId($item[0]),
                'quantity' => $item[1],
                'addons' => array_map(fn (string $addon): int => $this->addonId($addon), $item[2] ?? []),
            ], $items),
        ], $extra);
    }

    /**
     * @param list<array{0:string, 1:int, 2?:list<string>}> $items
     * @param array<string, mixed> $extra
     */
    private function tableOrder(Browser $diner, string $code, array $items, array $extra = []): HttpResponse
    {
        return $diner->postJson('/api/table/order.php', $this->orderBody($code, $items, $extra));
    }
}
