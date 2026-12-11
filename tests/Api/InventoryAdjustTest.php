<?php
declare(strict_types=1);

/**
 * Admin → Inventory: stock received and wastage (POST /api/inventory/adjust.php).
 */
final class InventoryAdjustTest extends ApiTestCase
{
    private const API = '/api/inventory/adjust.php';

    public function testRecordsStockInAndWastage(): void
    {
        $admin = $this->signedIn('admin');
        $this->setStock('Rice', 1000);
        $id = $this->ingredientId('Rice');

        $response = $admin->postJson(self::API, ['ingredient_id' => $id, 'action' => 'stock_in', 'quantity' => 250.5, 'note' => '  Delivery from supplier  ']);
        $this->assertStatus(200, $response);
        self::assertEquals(1250.5, $response->json()['quantity']);
        self::assertEqualsWithDelta(1250.5, $this->stock('Rice'), 0.0001);

        $response = $admin->postJson(self::API, ['ingredient_id' => $id, 'action' => 'wastage', 'quantity' => '0.0004']);
        $this->assertError(422, 'at least 0.001', $response);
        $response = $admin->postJson(self::API, ['ingredient_id' => $id, 'action' => 'wastage', 'quantity' => 50.1234]);
        $this->assertStatus(200, $response);
        self::assertEquals(1200.377, $response->json()['quantity'], 'Quantities are rounded to 3 decimals');

        $logs = $this->env->db->query("SELECT action, quantity, note FROM inventory_logs WHERE action IN ('stock_in','wastage') ORDER BY id")->fetchAll();
        self::assertSame([
            ['action' => 'stock_in', 'quantity' => '250.500', 'note' => 'Delivery from supplier'],
            ['action' => 'wastage', 'quantity' => '50.123', 'note' => null],
        ], $logs);
        self::assertSame(1, $this->rowCount('activity_logs', "action='inventory_stock_in' AND entity_id=?", [$id]));
        self::assertSame(1, $this->rowCount('activity_logs', "action='inventory_wastage' AND entity_id=?", [$id]));
    }

    public function testRefusesImpossibleChanges(): void
    {
        $admin = $this->signedIn('admin');
        $this->setStock('Rice', 10);
        $id = $this->ingredientId('Rice');
        $cases = [
            'more wastage than stock' => [['action' => 'wastage', 'quantity' => 10.001], 'cannot exceed available stock'],
            'negative' => [['action' => 'stock_in', 'quantity' => -5], 'at least 0.001'],
            'too large' => [['action' => 'stock_in', 'quantity' => 1000000.5], 'too large'],
            'exponent' => [['action' => 'stock_in', 'quantity' => '1e9'], 'too large'],
            'not a number' => [['action' => 'stock_in', 'quantity' => 'lots'], 'Choose a valid ingredient'],
            'unknown action' => [['action' => 'steal', 'quantity' => 1], 'Choose a valid ingredient'],
            'unknown ingredient' => [['ingredient_id' => 999999, 'action' => 'stock_in', 'quantity' => 1], 'Ingredient not found'],
        ];
        foreach ($cases as $case => [$request, $message]) {
            $this->assertError(422, $message, $admin->postJson(self::API, $request + ['ingredient_id' => $id]), $case);
        }
        self::assertSame(10.0, $this->stock('Rice'));
        self::assertSame(0, $this->rowCount('inventory_logs', "action IN ('stock_in','wastage')"));

        // Stock can't go beyond what the column can hold.
        $this->setStock('Rice', 999999000);
        $this->assertError(422, 'more in stock than the system can record', $admin->postJson(self::API, ['ingredient_id' => $id, 'action' => 'stock_in', 'quantity' => 1000]));
    }

    private function ingredientId(string $name): int
    {
        return (int)$this->value('SELECT id FROM ingredients WHERE name=?', [$name]);
    }
}
