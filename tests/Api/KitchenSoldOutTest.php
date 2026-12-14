<?php
declare(strict_types=1);

/**
 * Kitchen board → Sold out (GET/POST /api/kitchen/sold-out.php): a dish the kitchen marks sold out
 * can't be ordered until the store next opens. The tests keep the store open all day, so a mark
 * lasts until the next midnight.
 */
final class KitchenSoldOutTest extends ApiTestCase
{
    private const API = '/api/kitchen/sold-out.php';

    public function testSoldOutDishCannotBeOrderedUntilBackOnSale(): void
    {
        $kitchen = $this->signedIn('staff');
        $customer = $this->signedIn('customer');
        $id = $this->itemId('tapsilog-supreme');

        $response = $kitchen->postJson(self::API, ['item_id' => $id, 'sold_out' => true]);
        $this->assertStatus(200, $response);
        $item = $response->json()['item'];
        self::assertTrue($item['sold_out']);
        self::assertSame('Back at 12:00 AM tomorrow', $item['back_label']);
        self::assertSame(
            (new DateTimeImmutable('tomorrow'))->format('Y-m-d H:i:s'),
            $this->value('SELECT sold_out_until FROM menu_items WHERE id=?', [$id])
        );
        self::assertSame(1, $this->rowCount('activity_logs', "action='menu_sold_out' AND entity_id=?", [$id]));

        // The kitchen's list puts it first in "sold out"; the public menu shows it as unavailable.
        $listed = array_column($kitchen->get(self::API)->json()['items'], null, 'id');
        self::assertTrue($listed[$id]['sold_out']);
        self::assertFalse($listed[$this->itemId('chicken-inasal')]['sold_out']);
        $menu = array_column($this->anonymous()->get('/api/menu.php')->json()['items'], null, 'id');
        self::assertSame(0, (int)$menu[$id]['is_available']);

        // Online and at the counter, the order is refused; other dishes still sell.
        $this->assertError(422, 'Tapsilog Supreme is sold out', $this->placeOrder($customer, [['tapsilog-supreme', 1]]));
        $this->assertError(422, 'sold out', $this->placeOrder($kitchen, [['tapsilog-supreme', 1]]));
        $this->placedOrder($customer, [['chicken-inasal', 1]]);

        $response = $kitchen->postJson(self::API, ['item_id' => $id, 'sold_out' => false]);
        $this->assertStatus(200, $response);
        self::assertFalse($response->json()['item']['sold_out']);
        self::assertNull($this->value('SELECT sold_out_until FROM menu_items WHERE id=?', [$id]));
        self::assertSame(1, $this->rowCount('activity_logs', "action='menu_back_on_sale' AND entity_id=?", [$id]));
        $this->placedOrder($customer, [['tapsilog-supreme', 1]]);
    }

    public function testExpiredMarkNoLongerBlocksOrders(): void
    {
        $id = $this->itemId('tapsilog-supreme');
        $this->env->db->prepare('UPDATE menu_items SET sold_out_until=? WHERE id=?')
            ->execute([(new DateTimeImmutable('-1 minute'))->format('Y-m-d H:i:s'), $id]);

        $this->placedOrder($this->signedIn('customer'), [['tapsilog-supreme', 1]]);
        $listed = array_column($this->signedIn('admin')->get(self::API)->json()['items'], null, 'id');
        self::assertFalse($listed[$id]['sold_out']);
    }

    public function testOnlyKitchenAndAdminsCanUseIt(): void
    {
        $request = ['item_id' => $this->itemId('tapsilog-supreme'), 'sold_out' => true];
        $this->assertStatus(401, $this->anonymous()->get(self::API));
        foreach (['customer', 'rider'] as $role) {
            $browser = $this->signedIn($role);
            $this->assertStatus(403, $browser->get(self::API), $role);
            $this->assertStatus(403, $browser->postJson(self::API, $request), $role);
        }
        $this->assertStatus(419, $this->signedIn('staff')->postJson(self::API, $request, false));
        $this->assertStatus(200, $this->signedIn('admin')->postJson(self::API, $request));
    }

    public function testRefusesInvalidRequests(): void
    {
        $kitchen = $this->signedIn('staff');
        $id = $this->itemId('tapsilog-supreme');
        $this->assertError(422, 'Choose a dish', $kitchen->postJson(self::API, ['item_id' => $id, 'sold_out' => 'yes']));
        $this->assertError(422, 'Choose a dish', $kitchen->postJson(self::API, ['item_id' => 'abc', 'sold_out' => true]));
        $this->assertError(404, 'no longer on the menu', $kitchen->postJson(self::API, ['item_id' => 999999, 'sold_out' => true]));

        // A dish an admin hid is not the kitchen's to change, and is not listed.
        $this->env->db->prepare('UPDATE menu_items SET is_available=0 WHERE id=?')->execute([$id]);
        $this->assertError(422, 'hidden from the menu', $kitchen->postJson(self::API, ['item_id' => $id, 'sold_out' => true]));
        self::assertNotContains($id, array_column($kitchen->get(self::API)->json()['items'], 'id'));
        self::assertNull($this->value('SELECT sold_out_until FROM menu_items WHERE id=?', [$id]));
    }
}
