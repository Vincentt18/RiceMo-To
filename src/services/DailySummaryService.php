<?php
declare(strict_types=1);

/**
 * "Today's summary" on the owner dashboard: sales, who's on shift, low stock and late orders.
 * Each part is loaded on its own, so one failing part (for example a table the installer
 * hasn't added yet) doesn't hide the rest.
 */
final class DailySummaryService
{
    /** Same rule as the kitchen board: red once an order is 20 minutes old and not yet sent out. */
    public const LATE_MINUTES = 20;
    public const LIST_LIMIT = 6;

    public function __construct(private PDO $pdo)
    {
    }

    public function today(DateTimeImmutable $today): array
    {
        return [
            'sales' => $this->part(fn(): array => $this->sales($today)),
            'on_shift' => $this->part(fn(): array => $this->onShift()),
            'low_stock' => $this->part(fn(): array => $this->lowStock()),
            'late' => $this->part(fn(): array => $this->lateOrders()),
        ];
    }

    private function sales(DateTimeImmutable $today): array
    {
        $reports = new ReportService($this->pdo);
        $period = ReportPeriod::preset('today', $today);
        $summary = $reports->summary($period);
        $top = $reports->items($period)[0] ?? null;
        $rating = null;
        try {
            $row = $this->pdo->query('SELECT COUNT(*) AS n, AVG(rating) AS average FROM order_ratings WHERE created_at >= CURDATE() AND created_at < CURDATE() + INTERVAL 1 DAY')->fetch();
            if ($row && (int)$row['n'] > 0) $rating = ['count' => (int)$row['n'], 'average' => round((float)$row['average'], 1)];
        } catch (PDOException $e) {
            if ($e->getCode() !== '42S02') throw $e; // only "table not added yet": leave ratings out
        }
        return ['summary' => $summary, 'top' => $top, 'rating' => $rating];
    }

    private function onShift(): array
    {
        $people = array_values(array_filter((new ShiftService($this->pdo))->team(), static fn(array $p): bool => $p['shift_id'] !== null));
        return ['count' => count($people), 'people' => array_slice($people, 0, self::LIST_LIMIT)];
    }

    private function lowStock(): array
    {
        $count = (int)$this->pdo->query('SELECT COUNT(*) FROM ingredients WHERE quantity <= low_stock_threshold')->fetchColumn();
        $items = $this->pdo->query('SELECT name, unit, quantity, low_stock_threshold FROM ingredients
            WHERE quantity <= low_stock_threshold
            ORDER BY quantity <= 0 DESC, quantity / NULLIF(low_stock_threshold, 0), name
            LIMIT ' . self::LIST_LIMIT)->fetchAll();
        return ['count' => $count, 'items' => $items];
    }

    private function lateOrders(): array
    {
        $where = "status IN ('pending','confirmed','preparing','ready') AND created_at <= NOW() - INTERVAL " . self::LATE_MINUTES . ' MINUTE';
        $count = (int)$this->pdo->query("SELECT COUNT(*) FROM orders WHERE $where")->fetchColumn();
        $orders = $this->pdo->query("SELECT order_number, order_type, status, TIMESTAMPDIFF(MINUTE, created_at, NOW()) AS minutes
            FROM orders WHERE $where ORDER BY created_at LIMIT " . self::LIST_LIMIT)->fetchAll();
        return ['count' => $count, 'orders' => $orders];
    }

    /** Runs one part; on failure logs it and returns ['error' => true]. */
    private function part(callable $load): array
    {
        try {
            return $load();
        } catch (Throwable $e) {
            report_error($e);
            return ['error' => true];
        }
    }

    /** "1,250 g left · alert at 2,000 g" (kilograms / litres above 1,000). */
    public static function stockText(float $quantity, float $threshold, string $unit): string
    {
        $format = static function (float $value) use ($unit): string {
            if ($unit === 'grams' && abs($value) >= 1000) return rtrim(rtrim(number_format($value / 1000, 2), '0'), '.') . ' kg';
            if ($unit === 'ml' && abs($value) >= 1000) return rtrim(rtrim(number_format($value / 1000, 2), '0'), '.') . ' L';
            $suffix = ['grams' => ' g', 'ml' => ' ml', 'pcs' => ' pcs'][$unit] ?? '';
            return rtrim(rtrim(number_format($value, 2), '0'), '.') . $suffix;
        };
        return ($quantity <= 0 ? 'Out of stock' : $format($quantity) . ' left') . ' · alert at ' . $format($threshold);
    }
}
