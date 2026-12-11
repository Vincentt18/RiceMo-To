<?php
declare(strict_types=1);

/**
 * Admin → Inventory (/admin/inventory.php): deleting ingredients, saving recipes and the page itself.
 * Stock received and wastage are in InventoryAdjustTest.
 */
final class AdminInventoryTest extends ApiTestCase
{
    private const PAGE = '/admin/inventory.php';

    public function testDeletesAnUnusedIngredient(): void
    {
        $admin = $this->signedIn('admin');
        $id = $this->newIngredient('Saffron');

        $this->assertSaved('Ingredient deleted.', $admin->postForm(self::PAGE, ['action' => 'delete_ingredient', 'ingredient_id' => (string)$id]));
        self::assertSame(0, $this->rowCount('ingredients', 'id=?', [$id]));
        self::assertSame(1, $this->rowCount('activity_logs', "action='ingredient_deleted' AND entity_type='ingredient' AND entity_id=?", [$id]));
    }

    public function testKeepsIngredientsThatAreInUse(): void
    {
        $admin = $this->signedIn('admin');

        $inRecipe = $this->newIngredient('Calamansi');
        $this->env->db->prepare('INSERT INTO recipes (menu_item_id,ingredient_id,quantity) VALUES (?,?,1)')->execute([$this->itemId('tapsilog-supreme'), $inRecipe]);
        $this->assertRejected('Remove this ingredient from all menu and add-on recipes', $admin->postForm(self::PAGE, ['action' => 'delete_ingredient', 'ingredient_id' => (string)$inRecipe]));

        $inAddon = $this->newIngredient('Chili');
        $this->env->db->prepare('INSERT INTO addon_recipes (addon_id,ingredient_id,quantity) VALUES (?,?,1)')->execute([$this->addonId('Extra Chili Oil'), $inAddon]);
        $this->assertRejected('Remove this ingredient from all menu and add-on recipes', $admin->postForm(self::PAGE, ['action' => 'delete_ingredient', 'ingredient_id' => (string)$inAddon]));

        $withHistory = $this->newIngredient('Vinegar');
        $this->env->db->prepare("INSERT INTO inventory_logs (ingredient_id,action,quantity) VALUES (?,'stock_in',5)")->execute([$withHistory]);
        $this->assertRejected('has stock history', $admin->postForm(self::PAGE, ['action' => 'delete_ingredient', 'ingredient_id' => (string)$withHistory]));

        $this->assertRejected('Ingredient not found', $admin->postForm(self::PAGE, ['action' => 'delete_ingredient', 'ingredient_id' => '999999']));
        $this->assertRejected('Choose a valid ingredient', $admin->postForm(self::PAGE, ['action' => 'delete_ingredient', 'ingredient_id' => 'x']));
        $this->assertRejected('Choose a valid inventory action', $admin->postForm(self::PAGE, ['action' => 'burn']));

        self::assertSame(3, $this->rowCount('ingredients', 'id IN (?,?,?)', [$inRecipe, $inAddon, $withHistory]));
        self::assertSame(0, $this->rowCount('activity_logs', "action='ingredient_deleted'"));
    }

    public function testSavesMenuAndAddonRecipes(): void
    {
        $admin = $this->signedIn('admin');
        $item = $this->itemId('tapsilog-supreme');
        $rice = $this->ingredientId('Rice');
        $egg = $this->ingredientId('Egg');
        $beef = $this->ingredientId('Beef');

        $this->assertSaved('Recipe saved.', $admin->postForm(self::PAGE, [
            'action' => 'save_recipe', 'recipe_kind' => 'menu', 'menu_item_id' => (string)$item,
            "recipe[{$rice}]" => '180.12345', "recipe[{$egg}]" => '1', "recipe[{$beef}]" => '0',
        ]));
        self::assertSame([[$rice, '180.123'], [$egg, '1.000']], $this->recipe('recipes', 'menu_item_id', $item), 'Replaces the recipe; zero leaves the ingredient out');
        self::assertSame(1, $this->rowCount('activity_logs', "action='recipe_updated' AND entity_type='menu_item' AND entity_id=?", [$item]));

        $addon = $this->addonId('Fried Egg');
        $this->assertSaved('Recipe saved.', $admin->postForm(self::PAGE, [
            'action' => 'save_recipe', 'recipe_kind' => 'addon', 'addon_id' => (string)$addon, "recipe[{$egg}]" => '2',
        ]));
        self::assertSame([[$egg, '2.000']], $this->recipe('addon_recipes', 'addon_id', $addon));
        self::assertSame(1, $this->rowCount('activity_logs', "action='recipe_updated' AND entity_type='addon' AND entity_id=?", [$addon]));
    }

    public function testRefusesInvalidRecipes(): void
    {
        $admin = $this->signedIn('admin');
        $item = $this->itemId('tapsilog-supreme');
        $rice = $this->ingredientId('Rice');
        $before = $this->recipe('recipes', 'menu_item_id', $item);
        $form = ['action' => 'save_recipe', 'recipe_kind' => 'menu', 'menu_item_id' => (string)$item];

        $this->assertRejected('Recipe amounts must be zero or a positive quantity', $admin->postForm(self::PAGE, $form + ["recipe[{$rice}]" => '-1']));
        $this->assertRejected('Recipe amounts must be zero or a positive quantity', $admin->postForm(self::PAGE, $form + ["recipe[{$rice}]" => 'lots']));
        $this->assertRejected('at most 1,000,000', $admin->postForm(self::PAGE, $form + ["recipe[{$rice}]" => '1000001']));
        $this->assertRejected('Choose a valid recipe type', $admin->postForm(self::PAGE, ['recipe_kind' => 'drink'] + $form));
        $this->assertRejected('Choose a valid menu item', $admin->postForm(self::PAGE, ['action' => 'save_recipe', 'recipe_kind' => 'menu']));
        $this->assertRejected('Recipe owner not found', $admin->postForm(self::PAGE, ['menu_item_id' => '999999'] + $form + ["recipe[{$rice}]" => '1']));
        $this->assertRejected('Unable to save recipe quantities', $admin->postForm(self::PAGE, $form + ['recipe[999999]' => '1']));

        self::assertSame($before, $this->recipe('recipes', 'menu_item_id', $item), 'A refused recipe changes nothing');
        self::assertSame(0, $this->rowCount('activity_logs', "action='recipe_updated'"));
    }

    public function testListsIngredientsMostUrgentFirst(): void
    {
        $admin = $this->signedIn('admin');
        $this->setStock('Rice', 30000, 5000);
        $this->setStock('Egg', 15, 20);
        $this->setStock('Packaging', 0, 20);
        $this->env->db->prepare("INSERT INTO inventory_logs (ingredient_id,action,quantity,note) VALUES (?,'stock_in',12,'Morning delivery')")->execute([$this->ingredientId('Egg')]);

        $response = $admin->get(self::PAGE);
        $this->assertStatus(200, $response);
        preg_match_all('/<tr[^>]*data-status="(critical|low|healthy)"/', $response->body, $statuses);
        self::assertNotEmpty($statuses[1], 'The page lists ingredients with their stock status');
        self::assertSame($statuses[1], array_merge(
            array_filter($statuses[1], static fn (string $s): bool => $s === 'critical'),
            array_filter($statuses[1], static fn (string $s): bool => $s === 'low'),
            array_filter($statuses[1], static fn (string $s): bool => $s === 'healthy'),
        ), 'Critical first, then low, then healthy');
        self::assertLessThan(strpos($response->body, '>Rice<'), strpos($response->body, '>Packaging<'));
        self::assertStringContainsString('Morning delivery', $response->body);
        self::assertStringContainsString('Tapsilog Supreme', $response->body);
        self::assertStringContainsString('Fried Egg', $response->body);
    }

    public function testOnlyAdminsCanUseThePage(): void
    {
        $id = $this->newIngredient('Basil');
        foreach (['staff', 'rider', 'customer'] as $role) {
            $this->signedIn($role)->postForm(self::PAGE, ['action' => 'delete_ingredient', 'ingredient_id' => (string)$id]);
        }
        self::assertSame(1, $this->rowCount('ingredients', 'id=?', [$id]));
    }

    private function newIngredient(string $name): int
    {
        $this->env->db->prepare("INSERT INTO ingredients (name,unit,quantity,low_stock_threshold) VALUES (?,'grams',100,10)")->execute([$name]);
        return (int)$this->env->db->lastInsertId();
    }

    private function ingredientId(string $name): int
    {
        return (int)$this->value('SELECT id FROM ingredients WHERE name=?', [$name]);
    }

    /** @return list<array{0:int, 1:string}> [ingredient id, quantity], by ingredient id */
    private function recipe(string $table, string $ownerField, int $ownerId): array
    {
        $stmt = $this->env->db->prepare("SELECT ingredient_id, quantity FROM {$table} WHERE {$ownerField}=? ORDER BY ingredient_id");
        $stmt->execute([$ownerId]);
        return array_map(static fn (array $row): array => [(int)$row['ingredient_id'], (string)$row['quantity']], $stmt->fetchAll());
    }
}
