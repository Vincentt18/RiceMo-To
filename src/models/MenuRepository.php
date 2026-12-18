<?php
declare(strict_types=1);

final class MenuRepository
{
    /** Dishes (by slug) that take no add-ons and no spice choice, such as drinks. */
    private const NO_CUSTOMIZATION = ['iced-tea', 'calamansi-juice', 'berry-shake'];

    public function __construct(private PDO $pdo) {}

    /**
     * Which choices the menu offers for a dish: extras (add-ons) and a spice level.
     * @return array{extras: bool, spice: bool}
     */
    public static function customization(string $slug): array
    {
        $plain = in_array($slug, self::NO_CUSTOMIZATION, true);
        return ['extras' => !$plain, 'spice' => !$plain];
    }

    /**
     * SQL that is true while the dish with table alias $alias is not marked sold out by the kitchen
     * (menu_items.sold_out_until is empty or already passed). Every query that decides whether a
     * dish can be ordered uses it, next to is_available and the stock check.
     */
    public static function notSoldOutSql(string $alias = 'm'): string
    {
        if (preg_match('/^[a-z_]+$/', $alias) !== 1) {
            throw new InvalidArgumentException('Invalid table alias');
        }
        return "({$alias}.sold_out_until IS NULL OR {$alias}.sold_out_until <= NOW())";
    }

    public function all(): array
    {
        return $this->pdo->query(
            'SELECT m.id,m.name,m.slug,m.description,m.image_url,m.price,m.is_featured,
                    CASE WHEN m.is_available=1
                      AND ' . self::notSoldOutSql('m') . '
                      AND EXISTS (SELECT 1 FROM recipes r WHERE r.menu_item_id=m.id)
                      AND NOT EXISTS (
                        SELECT 1 FROM recipes r JOIN ingredients i ON i.id=r.ingredient_id
                        WHERE r.menu_item_id=m.id
                          AND (i.quantity<r.quantity OR (i.low_stock_threshold>0 AND i.quantity<=i.low_stock_threshold))
                      )
                    THEN 1 ELSE 0 END AS is_available,c.name AS category
             FROM menu_items m LEFT JOIN categories c ON c.id=m.category_id
             WHERE m.is_available=0
                OR NOT EXISTS (
                  SELECT 1 FROM recipes r JOIN ingredients i ON i.id=r.ingredient_id
                  WHERE r.menu_item_id=m.id
                    AND (i.quantity<r.quantity OR (i.low_stock_threshold>0 AND i.quantity<=i.low_stock_threshold))
                )
             ORDER BY m.is_featured DESC,m.id'
        )->fetchAll();
    }

    public function availableForSale(): array
    {
        return $this->pdo->query(
            'SELECT m.id,m.slug,m.name,m.price
             FROM menu_items m
             WHERE m.is_available=1
               AND ' . self::notSoldOutSql('m') . '
               AND EXISTS (SELECT 1 FROM recipes r WHERE r.menu_item_id=m.id)
               AND NOT EXISTS (
                 SELECT 1 FROM recipes r JOIN ingredients i ON i.id=r.ingredient_id
                 WHERE r.menu_item_id=m.id
                   AND (i.quantity<r.quantity OR (i.low_stock_threshold>0 AND i.quantity<=i.low_stock_threshold))
               )
             ORDER BY m.name'
        )->fetchAll();
    }

    public function categories(): array
    {
        return $this->pdo->query('SELECT name FROM categories ORDER BY sort_order')->fetchAll(PDO::FETCH_COLUMN);
    }

    public function availableAddons(): array
    {
        return $this->pdo->query(
            'SELECT a.id,a.name,a.price
             FROM addons a
             WHERE a.is_available=1
               AND ' . self::notSoldOutSql('a') . '
               AND NOT EXISTS (
                 SELECT 1 FROM addon_recipes r JOIN ingredients i ON i.id=r.ingredient_id
                 WHERE r.addon_id=a.id
                   AND (i.quantity<r.quantity OR (i.low_stock_threshold>0 AND i.quantity<=i.low_stock_threshold))
               )
             ORDER BY a.name'
        )->fetchAll();
    }
}
