<?php
declare(strict_types=1);

/**
 * Admin → Inventory: the ingredient list, deleting unused ingredients and the recipes that say how
 * much of each ingredient a menu item or add-on uses. Stock received and wastage are
 * InventoryService::adjust().
 *
 * Each change takes the submitted form fields, saves the change and an activity log row in one
 * transaction, and returns the message to show. A refused change throws InvalidArgumentException
 * or DomainException with a message safe to show; nothing is saved.
 */
final class IngredientCatalogService
{
    /** Largest amount of one ingredient a recipe may use, so a typo (an extra zero) is caught. */
    private const MAX_RECIPE_QUANTITY = 1000000;

    /** Per recipe kind: [owner table, owner column, recipe table, activity log entity type]. */
    private const RECIPE_KINDS = [
        'menu' => ['menu_items', 'menu_item_id', 'recipes', 'menu_item'],
        'addon' => ['addons', 'addon_id', 'addon_recipes', 'addon'],
    ];

    private const STATUS_ORDER = ['critical' => 0, 'low' => 1, 'healthy' => 2];

    public function __construct(private PDO $pdo, private int $adminId)
    {
    }

    /**
     * critical: out of stock or at most half the alert level; low: at or below the alert level.
     *
     * @param array<string, mixed> $ingredient with quantity and low_stock_threshold
     * @return 'critical'|'low'|'healthy'
     */
    public static function stockStatus(array $ingredient): string
    {
        $quantity = (float)$ingredient['quantity'];
        $threshold = (float)$ingredient['low_stock_threshold'];
        if ($quantity <= 0 || ($threshold > 0 && $quantity <= $threshold * 0.5)) {
            return 'critical';
        }
        return $quantity <= $threshold ? 'low' : 'healthy';
    }

    /**
     * Everything the inventory page shows.
     *
     * @return array{
     *   ingredients: list<array<string, mixed>>,
     *   menuItems: list<array<string, mixed>>,
     *   addons: list<array<string, mixed>>,
     *   recipes: array<int, array<int, float>>,
     *   addonRecipes: array<int, array<int, float>>,
     *   logs: list<array<string, mixed>>
     * }
     *   ingredients: most urgent first, then by name; recipes: [owner id][ingredient id] => quantity;
     *   logs: the 20 latest stock movements.
     */
    public function overview(): array
    {
        $ingredients = $this->pdo->query('SELECT id,name,unit,quantity,low_stock_threshold FROM ingredients ORDER BY name')->fetchAll();
        usort($ingredients, static fn (array $a, array $b): int =>
            (self::STATUS_ORDER[self::stockStatus($a)] <=> self::STATUS_ORDER[self::stockStatus($b)]) ?: strcasecmp($a['name'], $b['name']));

        return [
            'ingredients' => $ingredients,
            'menuItems' => $this->pdo->query('SELECT id,name FROM menu_items ORDER BY name')->fetchAll(),
            'addons' => $this->pdo->query('SELECT id,name FROM addons ORDER BY name')->fetchAll(),
            'recipes' => $this->recipeQuantities('recipes', 'menu_item_id'),
            'addonRecipes' => $this->recipeQuantities('addon_recipes', 'addon_id'),
            'logs' => $this->pdo->query('SELECT l.action,l.quantity,l.note,l.created_at,i.name,u.name AS user_name
                FROM inventory_logs l JOIN ingredients i ON i.id=l.ingredient_id LEFT JOIN users u ON u.id=l.user_id
                ORDER BY l.created_at DESC LIMIT 20')->fetchAll(),
        ];
    }

    /**
     * Deletes an ingredient no recipe uses and that has no stock history.
     *
     * @param array<string, mixed> $form ingredient_id
     */
    public function deleteIngredient(array $form): string
    {
        $id = filter_var($form['ingredient_id'] ?? null, FILTER_VALIDATE_INT);
        if (!$id) {
            throw new InvalidArgumentException('Choose a valid ingredient to delete.');
        }
        Transaction::run($this->pdo, function () use ($id): void {
            $check = $this->pdo->prepare('SELECT id FROM ingredients WHERE id=? FOR UPDATE');
            $check->execute([$id]);
            if (!$check->fetch()) {
                throw new DomainException('Ingredient not found.');
            }
            $uses = $this->pdo->prepare(
                'SELECT
                    (SELECT COUNT(*) FROM recipes WHERE ingredient_id=?) AS menu_recipes,
                    (SELECT COUNT(*) FROM addon_recipes WHERE ingredient_id=?) AS addon_recipes,
                    (SELECT COUNT(*) FROM inventory_logs WHERE ingredient_id=?) AS stock_history'
            );
            $uses->execute([$id, $id, $id]);
            $references = $uses->fetch();
            if ((int)$references['stock_history'] > 0) {
                throw new DomainException('This ingredient has stock history and cannot be deleted.');
            }
            if ((int)$references['menu_recipes'] > 0 || (int)$references['addon_recipes'] > 0) {
                throw new DomainException('Remove this ingredient from all menu and add-on recipes before deleting it.');
            }
            $this->pdo->prepare('DELETE FROM ingredients WHERE id=?')->execute([$id]);
            $this->log('ingredient_deleted', 'ingredient', $id);
        });
        return 'Ingredient deleted.';
    }

    /**
     * Replaces the recipe of a menu item or add-on. Amounts are kept to 3 decimals; zero leaves the
     * ingredient out.
     *
     * @param array<string, mixed> $form recipe_kind (menu|addon), menu_item_id or addon_id,
     *   recipe: [ingredient id => amount]
     */
    public function saveRecipe(array $form): string
    {
        $kind = (string)($form['recipe_kind'] ?? 'menu');
        if (!isset(self::RECIPE_KINDS[$kind])) {
            throw new InvalidArgumentException('Choose a valid recipe type.');
        }
        [$ownerTable, $ownerField, $recipeTable, $entityType] = self::RECIPE_KINDS[$kind];
        $ownerId = filter_var($form[$ownerField] ?? null, FILTER_VALIDATE_INT);
        $input = $form['recipe'] ?? [];
        if (!$ownerId || !is_array($input)) {
            throw new InvalidArgumentException('Choose a valid menu item and recipe quantities.');
        }

        Transaction::run($this->pdo, function () use ($ownerTable, $ownerField, $recipeTable, $entityType, $ownerId, $input): void {
            $check = $this->pdo->prepare("SELECT id FROM $ownerTable WHERE id=? FOR UPDATE");
            $check->execute([$ownerId]);
            if (!$check->fetch()) {
                throw new DomainException('Recipe owner not found.');
            }
            $this->pdo->prepare("DELETE FROM $recipeTable WHERE $ownerField=?")->execute([$ownerId]);
            $insert = $this->pdo->prepare("INSERT INTO $recipeTable ($ownerField,ingredient_id,quantity) VALUES (?,?,?)");
            foreach ($input as $ingredientId => $rawQuantity) {
                $ingredientId = filter_var($ingredientId, FILTER_VALIDATE_INT);
                $quantity = filter_var($rawQuantity, FILTER_VALIDATE_FLOAT);
                if (!$ingredientId || $quantity === false || !is_finite($quantity) || $quantity < 0) {
                    throw new InvalidArgumentException('Recipe amounts must be zero or a positive quantity.');
                }
                if ($quantity > self::MAX_RECIPE_QUANTITY) {
                    throw new InvalidArgumentException('Recipe amounts can be at most 1,000,000. Check for an extra zero.');
                }
                $quantity = round($quantity, 3);
                if ($quantity > 0) {
                    $insert->execute([$ownerId, $ingredientId, $quantity]);
                }
            }
            $this->log('recipe_updated', $entityType, $ownerId);
        });
        return 'Recipe saved.';
    }

    /** @return array<int, array<int, float>> [owner id][ingredient id] => quantity */
    private function recipeQuantities(string $table, string $ownerField): array
    {
        $quantities = [];
        foreach ($this->pdo->query("SELECT $ownerField AS owner_id,ingredient_id,quantity FROM $table")->fetchAll() as $row) {
            $quantities[(int)$row['owner_id']][(int)$row['ingredient_id']] = (float)$row['quantity'];
        }
        return $quantities;
    }

    private function log(string $action, string $entityType, int $entityId): void
    {
        $this->pdo->prepare('INSERT INTO activity_logs (user_id,action,entity_type,entity_id) VALUES (?,?,?,?)')
            ->execute([$this->adminId, $action, $entityType, $entityId]);
    }
}
