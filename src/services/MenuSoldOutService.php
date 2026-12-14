<?php
declare(strict_types=1);

/**
 * "Sold out" from the kitchen board: staff mark a dish they have run out of, and it can't be
 * ordered (website, checkout, POS, reorder, chat assistant) until the store next opens, when it
 * is back on the menu by itself (menu_items.sold_out_until, see sold_out_clears_at()).
 *
 * This is separate from the admin's Available switch (is_available), which hides a dish until an
 * admin turns it back on, and from the automatic stock check (ingredients running low).
 */
final class MenuSoldOutService
{
    public function __construct(private PDO $pdo) {}

    /**
     * Every dish on the menu (hidden ones left out), grouped by category order then name.
     *
     * @return list<array{id:int, name:string, category:string, sold_out:bool, back_label:?string}>
     */
    public function items(?DateTimeImmutable $now = null): array
    {
        $now = $now ?? new DateTimeImmutable('now');
        $rows = $this->pdo->query(
            'SELECT m.id,m.name,m.sold_out_until,c.name AS category
             FROM menu_items m LEFT JOIN categories c ON c.id=m.category_id
             WHERE m.is_available=1
             ORDER BY c.sort_order IS NULL, c.sort_order, m.name'
        )->fetchAll();
        return array_map(fn (array $row): array => $this->present($row, $now), $rows);
    }

    /**
     * Marks dish $itemId sold out (until the store next opens) or back on sale, and logs who did it.
     *
     * @return array{id:int, name:string, category:string, sold_out:bool, back_label:?string}
     */
    public function set(int $actorId, int $itemId, bool $soldOut, ?DateTimeImmutable $now = null): array
    {
        $now = $now ?? new DateTimeImmutable('now');
        return Transaction::run($this->pdo, function () use ($actorId, $itemId, $soldOut, $now): array {
            $stmt = $this->pdo->prepare('SELECT m.id,m.name,m.is_available,m.sold_out_until,c.name AS category FROM menu_items m LEFT JOIN categories c ON c.id=m.category_id WHERE m.id=? FOR UPDATE');
            $stmt->execute([$itemId]);
            $item = $stmt->fetch();
            if (!$item) {
                throw new NotFoundException('That dish is no longer on the menu. Refresh the list.');
            }
            if (!(int)$item['is_available']) {
                throw new DomainException($item['name'] . ' is hidden from the menu. An admin can turn it back on in Menu.');
            }

            $until = null;
            if ($soldOut) {
                $store = $this->pdo->query('SELECT open_time,close_time FROM store_settings WHERE id=1')->fetch() ?: [];
                $until = sold_out_clears_at($store['open_time'] ?? null, $store['close_time'] ?? null, $now)->format('Y-m-d H:i:s');
            }
            $this->pdo->prepare('UPDATE menu_items SET sold_out_until=? WHERE id=?')->execute([$until, $itemId]);
            AuditLog::record($this->pdo, $actorId, $soldOut ? 'menu_sold_out' : 'menu_back_on_sale', 'menu_item', $itemId, $soldOut ? ['until' => $until] : null);

            $item['sold_out_until'] = $until;
            return $this->present($item, $now);
        });
    }

    /**
     * "Back at 10:00 AM tomorrow" for a dish sold out until $until.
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
     * @return array{id:int, name:string, category:string, sold_out:bool, back_label:?string}
     */
    private function present(array $row, DateTimeImmutable $now): array
    {
        $until = $row['sold_out_until'] !== null ? new DateTimeImmutable((string)$row['sold_out_until']) : null;
        $soldOut = $until !== null && $until > $now;
        return [
            'id' => (int)$row['id'],
            'name' => (string)$row['name'],
            'category' => (string)($row['category'] ?? '') ?: 'Other',
            'sold_out' => $soldOut,
            'back_label' => $soldOut ? self::backLabel($until, $now) : null,
        ];
    }
}
