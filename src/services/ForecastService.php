<?php
declare(strict_types=1);

final class ForecastService
{
    public function __construct(private PDO $pdo) {}

    public function forecast(int $window = 7): array
    {
        if (!in_array($window, [7, 14], true)) {
            throw new InvalidArgumentException('Forecast window must be 7 or 14 days');
        }

        $today = new DateTimeImmutable('today', new DateTimeZone('Asia/Manila'));
        $start = $today->modify('-' . ($window - 1) . ' days');
        $end = $today->modify('+1 day');
        $weekdayCounts = array_fill(1, 7, 0);
        for ($offset = 0; $offset < $window; $offset++) {
            $weekday = (int)$today->modify('-' . $offset . ' days')->format('w') + 1;
            $weekdayCounts[$weekday]++;
        }

        $ingredients = $this->pdo->query('SELECT id,name,unit FROM ingredients ORDER BY name')->fetchAll();
        $menuRecipes = [];
        foreach ($this->pdo->query('SELECT menu_item_id,ingredient_id,quantity FROM recipes')->fetchAll() as $row) {
            $menuRecipes[(int)$row['menu_item_id']][(int)$row['ingredient_id']] = (float)$row['quantity'];
        }
        $addonRecipes = [];
        foreach ($this->pdo->query('SELECT addon_id,ingredient_id,quantity FROM addon_recipes')->fetchAll() as $row) {
            $addonRecipes[(int)$row['addon_id']][(int)$row['ingredient_id']] = (float)$row['quantity'];
        }

        $stmt = $this->pdo->prepare(
            "SELECT o.created_at,oi.menu_item_id,oi.quantity,oi.options_json
             FROM orders o
             JOIN order_items oi ON oi.order_id=o.id
             WHERE o.status='completed' AND o.created_at>=? AND o.created_at<?"
        );
        $stmt->execute([$start->format('Y-m-d'), $end->format('Y-m-d')]);
        $sales = [];
        foreach ($stmt->fetchAll() as $row) {
            $weekday = (int)(new DateTimeImmutable($row['created_at'], new DateTimeZone('Asia/Manila')))->format('w') + 1;
            $quantity = (int)$row['quantity'];
            $menuItemId = (int)$row['menu_item_id'];

            foreach ($menuRecipes[$menuItemId] ?? [] as $ingredientId => $recipeQuantity) {
                $sales[$ingredientId][$weekday] = ($sales[$ingredientId][$weekday] ?? 0) + ($recipeQuantity * $quantity);
            }

            $options = json_decode($row['options_json'] ?? '[]', true);
            if (is_array($options)) {
                foreach ($options as $option) {
                    if (!is_array($option)) continue;
                    $addonId = (int)($option['addon_id'] ?? 0);
                    foreach ($addonRecipes[$addonId] ?? [] as $ingredientId => $recipeQuantity) {
                        $sales[$ingredientId][$weekday] = ($sales[$ingredientId][$weekday] ?? 0) + ($recipeQuantity * $quantity);
                    }
                }
            }
        }

        $days = [1=>'Sunday',2=>'Monday',3=>'Tuesday',4=>'Wednesday',5=>'Thursday',6=>'Friday',7=>'Saturday'];
        $forecast = [];
        foreach ($ingredients as $ingredient) {
            $id = (int)$ingredient['id'];
            foreach ($days as $weekday => $dayName) {
                $count = $weekdayCounts[$weekday];
                $average = $count ? ($sales[$id][$weekday] ?? 0) / $count : 0;
                $forecast[] = [
                    'name' => $ingredient['name'],
                    'unit' => $ingredient['unit'],
                    'day_of_week' => $dayName,
                    'average_per_day' => round($average, 2),
                ];
            }
        }
        return $forecast;
    }
}
