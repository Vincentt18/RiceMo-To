<?php
declare(strict_types=1);

/**
 * Admin → Menu → Add menu item → "Suggest with AI" (api/admin/menu-suggest.php, RecipeSuggester,
 * AiClient), against the fake AI service (tests/Support/fake-ai.php): what is sent, how the reply is
 * checked, failures, the log in ai_suggestions, and saving the reviewed dish with its recipe.
 * Also Admin → Inventory → Add / edit ingredient (cost per unit).
 */
final class AiRecipeSuggestionTest extends ApiTestCase
{
    private const ENDPOINT = '/api/admin/menu-suggest.php';

    public function testSuggestsADishFromTheInventoryForTheAdminToReview(): void
    {
        $this->setCost('Rice', 0.06);
        $this->setCost('Pork', 0.35);
        $this->setCost('Packaging', 5);
        $admin = $this->signedIn('admin');
        $this->ai->reply([
            'description' => 'Crispy pork belly over garlic rice with classic liver sauce.',
            'category' => 'chicken & pork bowls',
            'price' => 199,
            'recipe' => [
                ['ingredient' => 'Rice', 'quantity' => 250],
                ['ingredient' => 'Pork (grams)', 'quantity' => 180],
                ['ingredient' => 'packaging', 'quantity' => 1],
                ['ingredient' => 'Liver Sauce', 'quantity' => 30],
            ],
            'missing_ingredients' => ['Liver Sauce'],
        ]);

        $response = $admin->postJson(self::ENDPOINT, ['name' => 'Lechon Kawali Bowl', 'notes' => 'crispy pork belly, liver sauce']);
        $this->assertStatus(200, $response);
        $suggestion = $response->json();
        self::assertSame('Crispy pork belly over garlic rice with classic liver sauce.', $suggestion['description']);
        self::assertSame((int)$this->value("SELECT id FROM categories WHERE slug='chicken-pork'"), $suggestion['category_id']);
        self::assertSame('199.00', $suggestion['price']);
        self::assertSame(['Rice' => 250, 'Pork' => 180, 'Packaging' => 1], array_column($suggestion['recipe'], 'quantity', 'name'));
        self::assertSame(['Liver Sauce'], $suggestion['missing'], 'Unknown ingredients are listed, never added to the recipe');
        self::assertSame('83.00', $suggestion['food_cost'], '250 × 0.06 + 180 × 0.35 + 1 × 5');
        self::assertSame(58, $suggestion['margin_percent']);
        self::assertSame([], $suggestion['warnings']);
        self::assertSame('127.0.0.1 · fake-chef', $suggestion['source']);

        // What was sent: the key, the model, a JSON schema, our ingredients and recipes; no customer data.
        $request = $this->ai->requests()[0];
        self::assertSame('Bearer ' . TestEnvironment::AI_API_KEY, $request['authorization']);
        self::assertSame(TestEnvironment::AI_MODEL, $request['body']['model']);
        self::assertSame('json_schema', $request['body']['response_format']['type']);
        $prompt = $request['body']['messages'][1]['content'];
        self::assertStringContainsString('Dish to add: Lechon Kawali Bowl', $prompt);
        self::assertStringContainsString('- Rice: grams', $prompt);
        self::assertStringContainsString('Tapsilog Supreme (Sizzling & Silog, PHP 189.00): 130 grams Beef', $prompt);
        self::assertStringNotContainsString('@example.test', json_encode($request['body']));

        $log = $this->env->db->query('SELECT * FROM ai_suggestions')->fetch();
        self::assertSame(['recipe', 'ok', 'fake-chef', 'Lechon Kawali Bowl — crispy pork belly, liver sauce'], [$log['feature'], $log['status'], $log['model'], $log['input_text']]);
        self::assertSame((int)$log['id'], $suggestion['suggestion_id']);
        self::assertNull($log['outcome']);
        self::assertSame(0, $this->rowCount('menu_items', "name='Lechon Kawali Bowl'"), 'A suggestion saves nothing');
    }

    public function testOddAmountsAreFlaggedOrDroppedAndUnknownCategoriesRefused(): void
    {
        $admin = $this->signedIn('admin');
        $this->ai->reply("Here you go:\n```json\n" . json_encode([
            'description' => '<b>Big</b> beef plate',
            'category' => 'Desserts',
            'price' => 2,
            'recipe' => [
                ['ingredient' => 'Rice', 'quantity' => 900],
                ['ingredient' => 'Beef', 'quantity' => 5000],
                ['ingredient' => 'Egg', 'quantity' => 0],
                ['ingredient' => 'Chicken', 'quantity' => 600],
            ],
            'missing_ingredients' => ['Rice'],
        ]) . "\n```");

        $suggestion = $admin->postJson(self::ENDPOINT, ['name' => 'Mega Plate'])->json();
        self::assertSame('Big beef plate', $suggestion['description']);
        self::assertNull($suggestion['category_id']);
        self::assertNull($suggestion['price']);
        $recipe = array_column($suggestion['recipe'], null, 'name');
        self::assertSame(['Rice', 'Chicken'], array_keys($recipe), 'Impossible and zero amounts are left out');
        self::assertStringContainsString('More than usual', (string)$recipe['Rice']['unusual']);
        self::assertStringContainsString('Much more than your other dishes use (at most 220 grams)', (string)$recipe['Chicken']['unusual']);
        self::assertSame([], $suggestion['missing'], 'An ingredient you have is never reported missing');
        $warnings = implode(' | ', $suggestion['warnings']);
        self::assertStringContainsString('category you don\'t have (“Desserts”)', $warnings);
        self::assertStringContainsString('price looked wrong', $warnings);
        self::assertStringContainsString('Beef amount (5000 grams) was impossible', $warnings);
        self::assertStringContainsString('No usable amount was suggested for Egg', $warnings);
        self::assertStringContainsString('Food cost needs a cost per unit for: Rice, Chicken', $suggestion['food_cost_note']);
    }

    public function testFailuresAreReportedPolitelyAndLogged(): void
    {
        $admin = $this->signedIn('admin');
        $this->ai->fail(503, 'model overloaded');
        $this->assertError(502, 'Try again, or fill in the dish by hand', $admin->postJson(self::ENDPOINT, ['name' => 'Sisig Bowl']));
        $this->ai->reply('Sorry, I cannot help with that.');
        $this->assertError(502, 'fill in the dish by hand', $admin->postJson(self::ENDPOINT, ['name' => 'Sisig Bowl']));
        $this->ai->reply(['description' => 'No recipe here']);
        $this->assertError(502, 'fill in the dish by hand', $admin->postJson(self::ENDPOINT, ['name' => 'Sisig Bowl']));

        $rows = $this->env->db->query('SELECT status,error FROM ai_suggestions ORDER BY id')->fetchAll();
        self::assertSame(['failed', 'failed', 'invalid'], array_column($rows, 'status'));
        self::assertStringContainsString('HTTP 503: model overloaded', (string)$rows[0]['error']);
        self::assertStringContainsString('not JSON', (string)$rows[1]['error']);

        $bad = $admin->postJson(self::ENDPOINT, ['name' => ' ']);
        $this->assertError(422, 'dish name', $bad);
        self::assertSame('name', $bad->json()['field']);
        $this->assertError(422, 'under 300', $admin->postJson(self::ENDPOINT, ['name' => 'Sisig', 'notes' => str_repeat('a', 301)]));
        self::assertCount(3, $this->ai->requests(), 'Invalid input never reaches the AI');
    }

    public function testSavingTheDishRecordsWhetherTheSuggestionWasKept(): void
    {
        $admin = $this->signedIn('admin');
        $rice = $this->ingredientId('Rice');
        $pork = $this->ingredientId('Pork');
        $category = (int)$this->value("SELECT id FROM categories WHERE slug='chicken-pork'");
        $reply = [
            'description' => 'Crispy pork belly over rice.', 'category' => 'Chicken & Pork Bowls', 'price' => 199,
            'recipe' => [['ingredient' => 'Rice', 'quantity' => 250], ['ingredient' => 'Pork', 'quantity' => 180]], 'missing_ingredients' => [],
        ];

        // Saved exactly as suggested.
        $this->ai->reply($reply);
        $first = $admin->postJson(self::ENDPOINT, ['name' => 'Lechon Kawali Bowl'])->json();
        $form = [
            'action' => 'save', 'name' => 'Lechon Kawali Bowl', 'price' => '199.00', 'category_id' => (string)$category,
            'description' => 'Crispy pork belly over rice.', 'image_url' => '', 'is_available' => 'on',
            'recipe' => [$rice => '250', $pork => '180', $this->ingredientId('Egg') => '0'], 'ai_suggestion_id' => (string)$first['suggestion_id'],
        ];
        $this->assertSaved('Menu item saved.', $admin->postForm('/admin/menu.php', $form));
        $dish = (int)$this->value("SELECT id FROM menu_items WHERE name='Lechon Kawali Bowl'");
        self::assertSame(['250.000', '180.000'], $this->env->db->query("SELECT quantity FROM recipes WHERE menu_item_id={$dish} ORDER BY quantity DESC")->fetchAll(PDO::FETCH_COLUMN));
        self::assertSame(['accepted', $dish], $this->outcome($first['suggestion_id']));
        $this->assertStatus(200, $this->anonymous()->get('/index.php'));
        self::assertContains('Lechon Kawali Bowl', array_column((new MenuRepository($this->env->db))->availableForSale(), 'name'), 'With its recipe, the new dish can be ordered at once');

        // Edited before saving; and a suggestion counts once only.
        $this->ai->reply($reply);
        $second = $admin->postJson(self::ENDPOINT, ['name' => 'Lechon Kawali Rice'])->json();
        $form = ['name' => 'Lechon Kawali Rice', 'recipe' => [$rice => '300', $pork => '180'], 'ai_suggestion_id' => (string)$second['suggestion_id']] + $form;
        $this->assertSaved('Menu item saved.', $admin->postForm('/admin/menu.php', $form));
        self::assertSame('edited', $this->outcome($second['suggestion_id'])[0]);
        $this->assertSaved('Menu item saved.', $admin->postForm('/admin/menu.php', ['name' => 'Lechon Kawali Plate'] + $form));
        self::assertSame((int)$this->value("SELECT id FROM menu_items WHERE name='Lechon Kawali Rice'"), $this->outcome($second['suggestion_id'])[1]);

        // Another admin's suggestion is not theirs to use; a bad recipe amount saves nothing.
        $other = $this->signedIn('admin');
        $this->assertSaved('Menu item saved.', $other->postForm('/admin/menu.php', ['name' => 'Borrowed Bowl', 'ai_suggestion_id' => (string)$first['suggestion_id']] + $form));
        self::assertSame($dish, $this->outcome($first['suggestion_id'])[1]);
        $this->assertRejected('positive quantity', $admin->postForm('/admin/menu.php', ['name' => 'Broken Bowl', 'recipe' => [$rice => '-5']] + $form));
        self::assertSame(0, $this->rowCount('menu_items', "name='Broken Bowl'"));
    }

    public function testAdminsAddIngredientsAndSetTheirCost(): void
    {
        $admin = $this->signedIn('admin');
        $page = '/admin/inventory.php';
        $this->assertSaved('Ingredient added. Record its stock with “Stock received”.', $admin->postForm($page, ['action' => 'save_ingredient', 'name' => '  Liver   Sauce ', 'unit' => 'ml', 'low_stock_threshold' => '200', 'cost_per_unit' => '0.12']));
        $sauce = $this->env->db->query("SELECT * FROM ingredients WHERE name='Liver Sauce'")->fetch();
        self::assertSame(['ml', '0.000', '200.000', '0.1200'], [$sauce['unit'], $sauce['quantity'], $sauce['low_stock_threshold'], $sauce['cost_per_unit']]);

        $this->assertRejected('already an ingredient called', $admin->postForm($page, ['action' => 'save_ingredient', 'name' => 'liver sauce', 'unit' => 'ml']));
        $this->assertRejected('Choose the unit', $admin->postForm($page, ['action' => 'save_ingredient', 'name' => 'Vinegar', 'unit' => 'cups']));
        $this->assertRejected('cost per unit', $admin->postForm($page, ['action' => 'save_ingredient', 'name' => 'Vinegar', 'unit' => 'ml', 'cost_per_unit' => '-1']));

        // Editing keeps the unit (recipes and stock are counted in it); an empty cost clears it.
        $this->assertSaved('Ingredient saved.', $admin->postForm($page, ['action' => 'save_ingredient', 'ingredient_id' => (string)$sauce['id'], 'name' => 'Liver Sauce', 'unit' => 'grams', 'low_stock_threshold' => '150', 'cost_per_unit' => '']));
        $sauce = $this->env->db->query("SELECT * FROM ingredients WHERE id={$sauce['id']}")->fetch();
        self::assertSame(['ml', '150.000', null], [$sauce['unit'], $sauce['low_stock_threshold'], $sauce['cost_per_unit']]);
        self::assertSame(2, $this->rowCount('activity_logs', "action IN ('ingredient_created','ingredient_updated')"));
        self::assertStringContainsString('Liver Sauce', $admin->get($page)->body);
    }

    private function setCost(string $ingredient, float $cost): void
    {
        $this->env->db->prepare('UPDATE ingredients SET cost_per_unit=? WHERE name=?')->execute([$cost, $ingredient]);
    }

    private function ingredientId(string $name): int
    {
        return (int)$this->value('SELECT id FROM ingredients WHERE name=?', [$name]);
    }

    /** @return array{0: ?string, 1: ?int} outcome and menu item of a logged suggestion */
    private function outcome(int $suggestionId): array
    {
        $row = $this->env->db->query("SELECT outcome,menu_item_id FROM ai_suggestions WHERE id={$suggestionId}")->fetch();
        return [$row['outcome'], $row['menu_item_id'] !== null ? (int)$row['menu_item_id'] : null];
    }
}
