<?php
declare(strict_types=1);

final class InventoryException extends RuntimeException {}

final class InventoryService
{
    public function __construct(private PDO $pdo) {}

    public function hasDeductionsForOrder(int $orderId): bool
    {
        $stmt = $this->pdo->prepare("SELECT 1 FROM inventory_logs WHERE order_id=? AND action='deduction' LIMIT 1");
        $stmt->execute([$orderId]);
        return $stmt->fetchColumn() !== false;
    }

    public function assertOrderIngredientsAboveThreshold(int $orderId): void
    {
        $items = $this->pdo->prepare('SELECT menu_item_id, options_json FROM order_items WHERE order_id=?');
        $items->execute([$orderId]);
        $menuItemIds = [];
        $addonIds = [];
        foreach ($items->fetchAll() as $item) {
            if ($item['menu_item_id'] !== null) {
                $menuItemIds[] = (int)$item['menu_item_id'];
            }
            $addonIds = array_merge($addonIds, $this->addonIds($item['options_json']));
        }

        $ingredientIds = [];
        if ($menuItemIds) {
            $placeholders = implode(',', array_fill(0, count($menuItemIds), '?'));
            $stmt = $this->pdo->prepare("SELECT ingredient_id FROM recipes WHERE menu_item_id IN ($placeholders)");
            $stmt->execute($menuItemIds);
            $ingredientIds = array_merge($ingredientIds, $stmt->fetchAll(PDO::FETCH_COLUMN));
        }
        if ($addonIds) {
            $placeholders = implode(',', array_fill(0, count($addonIds), '?'));
            $stmt = $this->pdo->prepare("SELECT ingredient_id FROM addon_recipes WHERE addon_id IN ($placeholders)");
            $stmt->execute($addonIds);
            $ingredientIds = array_merge($ingredientIds, $stmt->fetchAll(PDO::FETCH_COLUMN));
        }
        $ingredientIds = array_values(array_unique(array_map('intval', $ingredientIds)));
        sort($ingredientIds, SORT_NUMERIC);
        if (!$ingredientIds) {
            return;
        }

        $placeholders = implode(',', array_fill(0, count($ingredientIds), '?'));
        $stock = $this->pdo->prepare(
            "SELECT name,quantity,low_stock_threshold
             FROM ingredients WHERE id IN ($placeholders) ORDER BY id FOR UPDATE"
        );
        $stock->execute($ingredientIds);
        $this->assertIngredientsAboveThreshold($stock->fetchAll());
    }

    public function deductForOrder(int $orderId, int $userId = 0, string $note = 'Order confirmed'): void
    {
        $items = $this->pdo->prepare('SELECT menu_item_id, quantity, options_json FROM order_items WHERE order_id = ?');
        $items->execute([$orderId]);
        foreach ($items->fetchAll() as $item) {
            if ($item['menu_item_id'] !== null) {
                $recipe = $this->pdo->prepare('SELECT r.ingredient_id, r.quantity * ? AS needed, i.name, i.quantity AS stock FROM recipes r JOIN ingredients i ON i.id=r.ingredient_id WHERE r.menu_item_id=? FOR UPDATE');
                $recipe->execute([(int)$item['quantity'], (int)$item['menu_item_id']]);
                $recipeLines=$recipe->fetchAll();
                if(!$recipeLines) throw new InventoryException('Menu item is missing its inventory recipe');
                foreach ($recipeLines as $line) {
                    $this->deductIngredient($line, $orderId, $userId, $note);
                }
            }
            foreach ($this->addonIds($item['options_json']) as $addonId) {
                $recipe = $this->pdo->prepare('SELECT r.ingredient_id,r.quantity * ? AS needed,i.name,i.quantity AS stock FROM addon_recipes r JOIN ingredients i ON i.id=r.ingredient_id WHERE r.addon_id=? FOR UPDATE');
                $recipe->execute([(int)$item['quantity'],$addonId]);
                foreach ($recipe->fetchAll() as $line) {
                    $this->deductIngredient($line, $orderId, $userId, $note);
                }
            }
        }
    }

    public function restoreForOrder(int $orderId, int $userId = 0): void
    {
        // Row lock on MySQL; SQLite (used by the tests) has no FOR UPDATE and locks the whole database instead.
        $lock = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? '' : ' FOR UPDATE';
        $deductions = $this->pdo->prepare("SELECT ingredient_id,quantity FROM inventory_logs WHERE order_id=? AND action='deduction' ORDER BY id" . $lock);
        $deductions->execute([$orderId]);
        foreach ($deductions->fetchAll() as $line) {
            $this->restoreIngredient($line, $orderId, $userId);
        }
    }

    private function addonIds(?string $optionsJson): array
    {
        $options = json_decode($optionsJson ?? '[]', true);
        if (!is_array($options)) return [];
        return array_values(array_filter(array_map(
            static fn($option): int => is_array($option) ? (int)($option['addon_id'] ?? 0) : 0,
            $options
        )));
    }

    private function deductIngredient(array $line, int $orderId, int $userId, string $note): void
    {
        if ((float)$line['stock'] < (float)$line['needed']) {
            throw new InventoryException('Not enough stock for ' . $line['name']);
        }
        $this->pdo->prepare('UPDATE ingredients SET quantity=quantity-? WHERE id=?')->execute([$line['needed'], $line['ingredient_id']]);
        $this->log((int)$line['ingredient_id'], $orderId, $userId, 'deduction', (float)$line['needed'], $note);
    }

    private function assertIngredientsAboveThreshold(array $ingredients): void
    {
        foreach ($ingredients as $ingredient) {
            $threshold = (float)$ingredient['low_stock_threshold'];
            if ($threshold > 0 && (float)$ingredient['quantity'] <= $threshold) {
                throw new InventoryException('Low stock for ' . $ingredient['name'] . '; this item is temporarily unavailable');
            }
        }
    }

    private function restoreIngredient(array $line, int $orderId, int $userId): void
    {
        $this->pdo->prepare('UPDATE ingredients SET quantity=quantity+? WHERE id=?')->execute([$line['quantity'], $line['ingredient_id']]);
        $this->log((int)$line['ingredient_id'], $orderId, $userId, 'restock', (float)$line['quantity'], 'Cancelled order');
    }

    private function log(int $ingredientId, int $orderId, int $userId, string $action, float $quantity, string $note): void
    {
        $stmt = $this->pdo->prepare('INSERT INTO inventory_logs (ingredient_id,order_id,user_id,action,quantity,note) VALUES (?,?,?,?,?,?)');
        $stmt->execute([$ingredientId, $orderId, $userId ?: null, $action, $quantity, $note]);
    }
}
