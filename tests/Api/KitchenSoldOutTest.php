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
        $listed = $this->listed($kitchen, 'dish');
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
        $listed = $this->listed($this->signedIn('admin'), 'dish');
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
        self::assertArrayNotHasKey($id, $this->listed($kitchen, 'dish'));
        self::assertNull($this->value('SELECT sold_out_until FROM menu_items WHERE id=?', [$id]));
        $this->assertError(422, 'Choose a dish or add-on', $kitchen->postJson(self::API, ['kind' => 'drink', 'item_id' => $id, 'sold_out' => true]));
    }

    public function testSoldOutAddOnCannotBeOrdered(): void
    {
        $kitchen = $this->signedIn('staff');
        $customer = $this->signedIn('customer');
        $egg = $this->addonId('Fried Egg');

        $response = $kitchen->postJson(self::API, ['kind' => 'addon', 'item_id' => $egg, 'sold_out' => true]);
        $this->assertStatus(200, $response);
        self::assertSame(['kind' => 'addon', 'id' => $egg, 'name' => 'Fried Egg', 'category' => 'Add-ons', 'sold_out' => true], array_diff_key($response->json()['item'], ['back_label' => 1]));
        self::assertNotNull($this->value('SELECT sold_out_until FROM addons WHERE id=?', [$egg]));
        self::assertSame(1, $this->rowCount('activity_logs', "action='addon_sold_out' AND entity_type='addon' AND entity_id=?", [$egg]));
        self::assertTrue($this->listed($kitchen, 'addon')[$egg]['sold_out']);

        // The meal with the egg is refused, naming the egg; the same meal without it sells.
        $this->assertError(422, 'Fried Egg is sold out', $this->placeOrder($customer, [['tapsilog-supreme', 1, ['Fried Egg']]]));
        $this->placedOrder($customer, [['tapsilog-supreme', 1]]);
        self::assertNull($this->value('SELECT sold_out_until FROM menu_items WHERE id=?', [$this->itemId('tapsilog-supreme')]), 'The dish itself is untouched');

        $this->assertStatus(200, $kitchen->postJson(self::API, ['kind' => 'addon', 'item_id' => $egg, 'sold_out' => false]));
        $this->placedOrder($customer, [['tapsilog-supreme', 1, ['Fried Egg']]]);
    }

    /** @return array<int, array<string, mixed>> the kitchen's list of one kind, by id */
    private function listed(Browser $browser, string $kind): array
    {
        $items = array_filter($browser->get(self::API)->json()['items'], static fn (array $item): bool => $item['kind'] === $kind);
        return array_column($items, null, 'id');
    }
}
