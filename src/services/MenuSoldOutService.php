<?php
declare(strict_types=1);

/**
 * "Sold out" from the kitchen board: staff mark a dish or an add-on (an extra egg, iced tea …)
 * they have run out of, and it can't be ordered (website, checkout, POS, reorder, chat assistant)
 * until the store next opens, when it is back by itself (sold_out_until on menu_items and addons,
 * see sold_out_clears_at()).
 *
 * This is separate from the admin's Available switch (is_available), which hides a dish or
 * add-on until an admin turns it back on, and from the automatic stock check.
 *
 * @phpstan-type SoldOutEntry array{kind:string, id:int, name:string, category:string, sold_out:bool, back_label:?string}
 */
final class MenuSoldOutService
{
    /** kind => [table, audit entity type, audit action prefix, what to call it in messages] */
    private const KINDS = [
        'dish' => ['menu_items', 'menu_item', 'menu', 'dish'],
        'addon' => ['addons', 'addon', 'addon', 'add-on'],
    ];

    public function __construct(private PDO $pdo) {}

    /**
     * Every dish on the menu by category order then name, then every add-on by name (items an
     * admin hid are left out).
     *
     * @return list<SoldOutEntry>
     */
    public function items(?DateTimeImmutable $now = null): array
    {
        $now = $now ?? new DateTimeImmutable('now');
        $dishes = $this->pdo->query(
            "SELECT 'dish' AS kind,m.id,m.name,m.sold_out_until,c.name AS category
             FROM menu_items m LEFT JOIN categories c ON c.id=m.category_id
             WHERE m.is_available=1
             ORDER BY c.sort_order IS NULL, c.sort_order, m.name"
        )->fetchAll();
        $addons = $this->pdo->query(
            "SELECT 'addon' AS kind,id,name,sold_out_until,'Add-ons' AS category FROM addons WHERE is_available=1 ORDER BY name"
        )->fetchAll();
        return array_map(fn (array $row): array => $this->present($row, $now), [...$dishes, ...$addons]);
    }

    /**
     * Marks a dish or add-on sold out (until the store next opens) or back on sale, and logs who did it.
     *
     * @return SoldOutEntry
     */
    public function set(int $actorId, string $kind, int $id, bool $soldOut, ?DateTimeImmutable $now = null): array
    {
        if (!isset(self::KINDS[$kind])) {
            throw new InvalidArgumentException('Choose a dish or add-on');
        }
        [$table, $entityType, $actionPrefix, $noun] = self::KINDS[$kind];
        $now = $now ?? new DateTimeImmutable('now');
        return Transaction::run($this->pdo, function () use ($actorId, $kind, $id, $soldOut, $now, $table, $entityType, $actionPrefix, $noun): array {
            $category = $kind === 'dish' ? '(SELECT name FROM categories WHERE id=t.category_id)' : "'Add-ons'";
            $stmt = $this->pdo->prepare("SELECT t.id,t.name,t.is_available,t.sold_out_until,{$category} AS category FROM {$table} t WHERE t.id=? FOR UPDATE");
            $stmt->execute([$id]);
            $item = $stmt->fetch();
            if (!$item) {
                throw new NotFoundException("That {$noun} is no longer on the menu. Refresh the list.");
            }
            if (!(int)$item['is_available']) {
                throw new DomainException($item['name'] . ' is hidden from the menu. An admin can turn it back on in Menu.');
            }

            $until = null;
            if ($soldOut) {
                $store = $this->pdo->query('SELECT open_time,close_time FROM store_settings WHERE id=1')->fetch() ?: [];
                $until = sold_out_clears_at($store['open_time'] ?? null, $store['close_time'] ?? null, $now)->format('Y-m-d H:i:s');
            }
            $this->pdo->prepare("UPDATE {$table} SET sold_out_until=? WHERE id=?")->execute([$until, $id]);
            AuditLog::record($this->pdo, $actorId, $actionPrefix . ($soldOut ? '_sold_out' : '_back_on_sale'), $entityType, $id, $soldOut ? ['until' => $until] : null);

            $item['kind'] = $kind;
            $item['sold_out_until'] = $until;
            return $this->present($item, $now);
        });
    }

    /**
     * "Back at 10:00 AM tomorrow" for something sold out until $until.
     */
    public static function backLabel(DateTimeImmutable $until, DateTimeImmutable $now): string
    {
        $days = (int)$now->setTime(0, 0)->diff($until->setTime(0, 0))->format('%r%a');
        $day = match ($days) {
            0 => 'today',
            1 => 'tomorrow',
            default => $until->format('D, M j'),
        };
        return 'Back at ' . $until->format('g:i A') . ' ' . $day;
    }

    /**
     * @param array<string, mixed> $row
     * @return SoldOutEntry
     */
    private function present(array $row, DateTimeImmutable $now): array
    {
        $until = $row['sold_out_until'] !== null ? new DateTimeImmutable((string)$row['sold_out_until']) : null;
        $soldOut = $until !== null && $until > $now;
        return [
            'kind' => (string)$row['kind'],
            'id' => (int)$row['id'],
            'name' => (string)$row['name'],
            'category' => (string)($row['category'] ?? '') ?: 'Other',
            'sold_out' => $soldOut,
            'back_label' => $soldOut ? self::backLabel($until, $now) : null,
        ];
    }
}
