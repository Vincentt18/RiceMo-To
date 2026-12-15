<?php
declare(strict_types=1);

/**
 * Staff positions (StaffAccess): cooks run the kitchen, cashiers run the counter, "Staff" accounts
 * (kitchen and counter) and admins do both. Admins choose the position on the Team page.
 */
final class StaffPositionsTest extends ApiTestCase
{
    public function testACookCooksButDoesNotTakeMoneyOrHandOrdersOver(): void
    {
        $cook = $this->signedIn('staff', ['staff_position' => 'cook']);
        $order = $this->placedOrder($this->signedIn('customer'), [['chicken-inasal', 1]]);

        foreach (['confirmed', 'preparing', 'ready'] as $next) {
            $this->assertStatus(200, $this->changeStatus($cook, $order, $next), "A cook can move an order to {$next}");
        }
        $this->assertError(403, 'Only a cashier', $this->changeStatus($cook, $order, 'completed'));
        $this->assertError(403, 'Only a cashier', $this->changeStatus($cook, $order, 'cancelled'));
        self::assertSame('ready', $this->refreshOrder($order)['status']);
        self::assertSame('unpaid', $this->refreshOrder($order)['payment_status']);

        // No counter: sales, table bills, order slips.
        $this->assertError(403, 'Only a cashier', $this->counterSale($cook));
        $this->assertError(403, 'Only a cashier', $cook->get('/api/tables/bills.php'));
        $this->assertError(403, 'Only a cashier', $cook->postJson('/api/tables/settle.php', ['session_id' => 1, 'cash_received' => '100']));
        $pos = $cook->get('/staff/pos.php');
        $this->assertStatus(403, $pos);
        self::assertStringContainsString('Only a cashier or the owner can do this.', html_entity_decode($pos->body));
        self::assertStringContainsString('(Cook)', $pos->body);
        $this->assertStatus(403, $cook->get('/staff/print-order.php?copy=slip&order=' . $order['order_number']));
        $this->assertStatus(403, $cook->get('/staff/print-bill.php?bill=1'));
        $this->assertStatus(200, $cook->get('/staff/print-order.php?order=' . $order['order_number']), 'A cook prints kitchen tickets');

        // The kitchen's own tools.
        $this->assertStatus(200, $cook->postJson('/api/kitchen/sold-out.php', ['item_id' => $this->itemId('bicol-express'), 'sold_out' => true]));
        $board = $cook->get('/staff/kitchen-board.php');
        $this->assertStatus(200, $board);
        self::assertStringContainsString('can:{"counter":false,"kitchen":true}', $board->body);
        self::assertStringContainsString('data-sold-out-open', $board->body);
        self::assertStringNotContainsString('Walk-in order', $board->body);
        self::assertStringContainsString('<small>Cook</small>', $board->body);
    }

    public function testACashierRunsTheCounterButDoesNotCook(): void
    {
        $cashier = $this->signedIn('staff', ['staff_position' => 'cashier']);
        $cook = $this->signedIn('staff', ['staff_position' => 'cook']);

        $this->assertStatus(200, $cashier->get('/staff/pos.php'));
        $sale = $this->counterSale($cashier);
        $this->assertStatus(201, $sale);
        $order = $this->order((string)$sale->json()['order_number']);

        $this->assertStatus(200, $this->changeStatus($cashier, $order, 'confirmed'), 'A cashier can accept a new order');
        $this->assertError(403, 'Only the kitchen', $this->changeStatus($cashier, $order, 'preparing'));
        $this->assertStatus(200, $this->changeStatus($cook, $order, 'preparing'));
        $this->assertStatus(200, $this->changeStatus($cook, $order, 'ready'));
        $this->assertStatus(200, $this->changeStatus($cashier, $order, 'completed'), 'The cashier hands it over');
        self::assertSame('completed', $this->refreshOrder($order)['status']);

        $other = $this->placedOrder($this->signedIn('customer'), [['iced-tea', 1]]);
        $this->assertStatus(200, $this->changeStatus($cashier, $other, 'cancelled'), 'A cashier can cancel');
        $this->assertStatus(200, $cashier->get('/staff/print-order.php?copy=slip&order=' . $order['order_number']));
        $this->assertStatus(200, $cashier->get('/api/tables/bills.php'));

        $this->assertError(403, 'Only the kitchen', $cashier->postJson('/api/kitchen/sold-out.php', ['item_id' => $this->itemId('bicol-express'), 'sold_out' => true]));
        $board = $cashier->get('/staff/kitchen-board.php');
        self::assertStringContainsString('can:{"counter":true,"kitchen":false}', $board->body);
        self::assertStringNotContainsString('data-sold-out-open', $board->body);
        self::assertStringContainsString('Walk-in order', $board->body);
    }

    public function testKitchenAndCounterStaffAndAdminsCanDoBoth(): void
    {
        foreach ([$this->signedIn('staff'), $this->signedIn('admin')] as $person) {
            $sale = $this->counterSale($person);
            $this->assertStatus(201, $sale);
            $order = $this->order((string)$sale->json()['order_number']);
            foreach (['confirmed', 'preparing', 'ready', 'completed'] as $next) {
                $this->assertStatus(200, $this->changeStatus($person, $order, $next));
            }
        }
    }

    public function testTheAdminChoosesCashierOrCookOnTheTeamPage(): void
    {
        $admin = $this->signedIn('admin');
        $created = $admin->postForm('/admin/users.php', ['action' => 'create_member', 'name' => 'Carla Cook', 'email' => 'carla@example.test', 'phone' => '', 'role' => 'cook']);
        $this->assertStatus(200, $created);
        self::assertStringContainsString('<dd>Cook</dd>', $created->body);
        $id = $this->userId('carla@example.test');
        self::assertSame(['staff', 'cook'], $this->roleAndPosition($id));

        $this->assertSaved('Account updated.', $admin->postForm('/admin/users.php', ['id' => (string)$id, 'role' => 'cashier', 'is_active' => 'on']));
        self::assertSame(['staff', 'cashier'], $this->roleAndPosition($id));
        $listed = $admin->get('/admin/users.php?role=cashier');
        self::assertStringContainsString('carla@example.test', $listed->body);
        self::assertStringContainsString('>Cashier</span>', $listed->body);
        self::assertStringNotContainsString('carla@example.test', $admin->get('/admin/users.php?role=cook')->body);
        self::assertStringContainsString('carla@example.test', $admin->get('/admin/users.php?role=staff')->body, '"All staff" includes every position');

        $this->assertSaved('Account updated.', $admin->postForm('/admin/users.php', ['id' => (string)$id, 'role' => 'rider', 'is_active' => 'on']));
        self::assertSame(['rider', 'all'], $this->roleAndPosition($id), 'A position only applies to staff');
        $this->assertRejected('Choose Staff, Cashier, Cook, Rider or Admin', $admin->postForm('/admin/users.php', ['action' => 'create_member', 'name' => 'X', 'email' => 'x@example.test', 'phone' => '', 'role' => 'chef']));
    }

    /** A cash walk-in sale from the POS. */
    private function counterSale(Browser $browser): HttpResponse
    {
        return $this->placeOrder($browser, [['tapsilog-supreme', 1]], [
            'order_type' => 'takeout', 'customer_name' => 'Walk-in customer', 'customer_phone' => '',
            'pos_cash' => true, 'cash_received' => '5000',
        ]);
    }

    /** @return array{0:string, 1:string} */
    private function roleAndPosition(int $userId): array
    {
        $stmt = $this->env->db->prepare('SELECT role, staff_position FROM users WHERE id=?');
        $stmt->execute([$userId]);
        $row = $stmt->fetch();
        return [(string)$row['role'], (string)$row['staff_position']];
    }
}
