<?php
declare(strict_types=1);

/**
 * A reporting period: whole days, from and to inclusive, in Manila time.
 */
final class ReportPeriod
{
    public const PRESETS = [
        'today' => 'Today',
        'yesterday' => 'Yesterday',
        '7d' => 'Last 7 days',
        '30d' => 'Last 30 days',
        'this_month' => 'This month',
        'last_month' => 'Last month',
        'custom' => 'Custom dates',
    ];
    public const DEFAULT_PRESET = '7d';
    public const MAX_DAYS = 366;

    private function __construct(
        public readonly string $preset,
        public readonly DateTimeImmutable $from,
        public readonly DateTimeImmutable $to,
        public readonly string $error = '',
    ) {}

    /**
     * Reads ?range=&from=&to= (from and to as YYYY-MM-DD). Bad input falls back to the
     * default period, with a message in $error.
     */
    public static function fromRequest(array $query, DateTimeImmutable $today): self
    {
        $today = $today->setTime(0, 0);
        $preset = is_string($query['range'] ?? null) && isset(self::PRESETS[$query['range']]) ? $query['range'] : self::DEFAULT_PRESET;
        if ($preset !== 'custom') {
            return self::preset($preset, $today);
        }
        $from = self::parseDate($query['from'] ?? null);
        $to = self::parseDate($query['to'] ?? null);
        if ($from === null || $to === null) {
            $blank = static fn(mixed $v): bool => !is_string($v) || trim($v) === '';
            $message = $blank($query['from'] ?? null) || $blank($query['to'] ?? null)
                ? 'Choose both a start and an end date.'
                : 'One of the dates is not a real date. Check the day and month.';
            return self::preset(self::DEFAULT_PRESET, $today, $message);
        }
        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }
        if ($to > $today) {
            $to = $today;
        }
        if ($from > $to) {
            return self::preset(self::DEFAULT_PRESET, $today, 'The dates are in the future. Choose dates up to today.');
        }
        if (self::daysBetween($from, $to) > self::MAX_DAYS) {
            return self::preset(self::DEFAULT_PRESET, $today, 'Choose a period of at most ' . self::MAX_DAYS . ' days.');
        }
        return new self('custom', $from, $to);
    }

    public static function preset(string $preset, DateTimeImmutable $today, string $error = ''): self
    {
        $today = $today->setTime(0, 0);
        return match ($preset) {
            'today' => new self($preset, $today, $today, $error),
            'yesterday' => new self($preset, $today->modify('-1 day'), $today->modify('-1 day'), $error),
            '30d' => new self($preset, $today->modify('-29 days'), $today, $error),
            'this_month' => new self($preset, $today->modify('first day of this month'), $today, $error),
            'last_month' => new self($preset, $today->modify('first day of last month'), $today->modify('last day of last month'), $error),
            default => new self('7d', $today->modify('-6 days'), $today, $error),
        };
    }

    private static function parseDate(mixed $value): ?DateTimeImmutable
    {
        if (!is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        // Rejects impossible dates such as 2026-02-31 (PHP would roll them over).
        return $date !== false && $date->format('Y-m-d') === $value ? $date : null;
    }

    private static function daysBetween(DateTimeImmutable $from, DateTimeImmutable $to): int
    {
        return (int)$from->diff($to)->days + 1;
    }

    public function days(): int
    {
        return self::daysBetween($this->from, $this->to);
    }

    /** The period of the same length just before this one, for comparison. */
    public function previous(): self
    {
        $days = $this->days();
        if ($this->preset === 'this_month' || $this->preset === 'last_month') {
            // Compare a month with the month before (whole month, or the same number of days so far).
            $from = $this->from->modify('first day of last month');
            $lastDay = $from->modify('last day of this month');
            $to = $from->modify('+' . ($days - 1) . ' days');
            return new self('custom', $from, $to > $lastDay ? $lastDay : $to);
        }
        return new self('custom', $this->from->modify("-{$days} days"), $this->from->modify('-1 day'));
    }

    /** SQL range: created_at >= start AND created_at < end (Manila time, the database session time zone). */
    public function sqlStart(): string
    {
        return $this->from->format('Y-m-d 00:00:00');
    }

    public function sqlEnd(): string
    {
        return $this->to->modify('+1 day')->format('Y-m-d 00:00:00');
    }

    public function label(): string
    {
        if ($this->from == $this->to) {
            return $this->from->format('M j, Y');
        }
        if ($this->from->format('Y') === $this->to->format('Y')) {
            return $this->from->format('M j') . ' – ' . $this->to->format('M j, Y');
        }
        return $this->from->format('M j, Y') . ' – ' . $this->to->format('M j, Y');
    }

    /** Query string that reproduces this period (used by links and exports). */
    public function query(): array
    {
        return $this->preset === 'custom'
            ? ['range' => 'custom', 'from' => $this->from->format('Y-m-d'), 'to' => $this->to->format('Y-m-d')]
            : ['range' => $this->preset];
    }
}

/**
 * Sales reports for the admin Reports page. Money is handled in whole centavos.
 *
 * A "sale" uses the same rule as the dashboard: the order is paid and not cancelled, and it is
 * counted on the day it was placed. Cash orders count once they are paid (delivered, or paid at
 * the counter). Refunded orders are not sales.
 */
final class ReportService
{
    public const SALE = "o.payment_status='paid' AND o.status<>'cancelled'";
    public const RANGE = 'o.created_at>=? AND o.created_at<?';
    public const ORDER_TYPES = ['delivery' => 'Delivery', 'takeout' => 'Pickup', 'dine_in' => 'Dine-in'];
    public const PAYMENT_METHODS = ['cod' => 'Cash', 'gcash_counter' => 'GCash at the counter', 'online' => 'Online (GCash, Maya, card)', 'sandbox' => 'Online (demo)'];
    /** The payment type of an order for reports: a counter GCash payment (CounterPayment) is kept apart from cash. */
    private const PAYMENT_KEY = "CASE WHEN o.payment_method='cod' AND o.paid_via='gcash' THEN 'gcash_counter' ELSE o.payment_method END";

    public function __construct(private PDO $pdo) {}

    private function range(ReportPeriod $period): array
    {
        return [$period->sqlStart(), $period->sqlEnd()];
    }

    private static function cents(mixed $value): int
    {
        return Money::toCents((string)($value ?? '0'));
    }

    /** Totals for the period: order count and money in centavos. */
    public function summary(ReportPeriod $period): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) AS orders, COALESCE(SUM(o.subtotal),0) AS items, COALESCE(SUM(o.discount),0) AS discounts,
                    COALESCE(SUM(o.delivery_fee),0) AS delivery_fees, COALESCE(SUM(o.total),0) AS net
             FROM orders o WHERE ' . self::SALE . ' AND ' . self::RANGE
        );
        $stmt->execute($this->range($period));
        $row = $stmt->fetch() ?: [];
        $orders = (int)($row['orders'] ?? 0);
        $net = self::cents($row['net'] ?? 0);
        return [
            'orders' => $orders,
            'items' => self::cents($row['items'] ?? 0),
            'discounts' => self::cents($row['discounts'] ?? 0),
            'delivery_fees' => self::cents($row['delivery_fees'] ?? 0),
            'net' => $net,
            'average' => $orders > 0 ? intdiv($net + intdiv($orders, 2), $orders) : 0,
        ];
    }

    /** Net sales and orders for every day of the period (days without sales included). */
    public function daily(ReportPeriod $period): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT DATE(o.created_at) AS day, COUNT(*) AS orders, COALESCE(SUM(o.total),0) AS net
             FROM orders o WHERE ' . self::SALE . ' AND ' . self::RANGE . ' GROUP BY DATE(o.created_at)'
        );
        $stmt->execute($this->range($period));
        $byDay = [];
        foreach ($stmt->fetchAll() as $row) {
            $byDay[(string)$row['day']] = ['orders' => (int)$row['orders'], 'net' => self::cents($row['net'])];
        }
        $days = [];
        for ($day = $period->from; $day <= $period->to; $day = $day->modify('+1 day')) {
            $key = $day->format('Y-m-d');
            $days[] = ['date' => $day, 'orders' => $byDay[$key]['orders'] ?? 0, 'net' => $byDay[$key]['net'] ?? 0];
        }
        return $days;
    }

    /**
     * Paid orders by weekday and hour, for the "When are we busy?" heatmap.
     *
     * @return array{days: list<string>, hours: list<int>, orders: list<list<int>>, max: int}
     *   days Monday first; hours from the earliest to the latest hour with an order (11 AM to 9 PM when
     *   there is none); orders[day][hour index]
     */
    public function peakHours(ReportPeriod $period): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT WEEKDAY(o.created_at) AS day, HOUR(o.created_at) AS hour, COUNT(*) AS orders
             FROM orders o WHERE ' . self::SALE . ' AND ' . self::RANGE . ' GROUP BY day, hour'
        );
        $stmt->execute($this->range($period));
        $counts = [];
        foreach ($stmt->fetchAll() as $row) {
            $counts[(int)$row['day']][(int)$row['hour']] = (int)$row['orders'];
        }
        $usedHours = array_merge(...array_map('array_keys', array_values($counts ?: [[]])));
        $hours = $usedHours === [] ? range(11, 21) : range(min($usedHours), max($usedHours));
        $grid = [];
        $max = 0;
        foreach (range(0, 6) as $day) {
            $row = [];
            foreach ($hours as $hour) {
                $row[] = $value = $counts[$day][$hour] ?? 0;
                $max = max($max, $value);
            }
            $grid[] = $row;
        }
        return ['days' => ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'], 'hours' => $hours, 'orders' => $grid, 'max' => $max];
    }

    /**
     * Estimated profit per dish sold in the period: units sold × (current price − food cost), where
     * the food cost is the recipe priced with each ingredient's cost per unit. Only dishes whose every
     * recipe ingredient has a cost; add-ons are not included. Best profit first.
     *
     * @param list<array{menu_item_id: ?int, name: string, quantity: int}> $items from items()
     * @return array{dishes: list<array{name: string, quantity: int, price: int, food_cost: int, margin: float, profit: int}>, missing: list<string>}
     *   money in centavos; margin is a share of the price (0.62 = 62 %); missing: dishes sold without a full cost
     */
    public function dishProfit(array $items): array
    {
        $costs = [];
        foreach ($this->pdo->query(
            'SELECT m.id, m.price, SUM(r.quantity * COALESCE(i.cost_per_unit, 0)) AS cost, SUM(i.cost_per_unit IS NULL) AS without_cost
             FROM menu_items m JOIN recipes r ON r.menu_item_id=m.id JOIN ingredients i ON i.id=r.ingredient_id GROUP BY m.id, m.price'
        )->fetchAll() as $row) {
            $costs[(int)$row['id']] = ['price' => self::cents($row['price']), 'cost' => (int)round((float)$row['cost'] * 100), 'complete' => (int)$row['without_cost'] === 0];
        }
        $dishes = [];
        $missing = [];
        foreach ($items as $item) {
            $cost = $item['menu_item_id'] !== null ? ($costs[$item['menu_item_id']] ?? null) : null;
            if ($cost === null || !$cost['complete'] || $cost['price'] <= 0) {
                if ($item['menu_item_id'] !== null) {
                    $missing[] = $item['name'];
                }
                continue;
            }
            $dishes[] = [
                'name' => $item['name'],
                'quantity' => $item['quantity'],
                'price' => $cost['price'],
                'food_cost' => $cost['cost'],
                'margin' => ($cost['price'] - $cost['cost']) / (float)$cost['price'],
                'profit' => $item['quantity'] * ($cost['price'] - $cost['cost']),
            ];
        }
        usort($dishes, static fn (array $a, array $b): int => [$b['profit'], $a['name']] <=> [$a['profit'], $b['name']]);
        return ['dishes' => $dishes, 'missing' => $missing];
    }

    /**
     * Menu items sold, best first. Revenue is the line total, which includes the item's add-ons.
     * Items deleted from the menu still appear under their saved name.
     */
    public function items(ReportPeriod $period): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT MAX(oi.menu_item_id) AS menu_item_id, MAX(oi.item_name) AS saved_name, MAX(mi.name) AS menu_name, MAX(c.name) AS category,
                    SUM(oi.quantity) AS quantity, COALESCE(SUM(oi.line_total),0) AS revenue, COUNT(DISTINCT oi.order_id) AS orders
             FROM order_items oi
             JOIN orders o ON o.id=oi.order_id
             LEFT JOIN menu_items mi ON mi.id=oi.menu_item_id
             LEFT JOIN categories c ON c.id=mi.category_id
             WHERE ' . self::SALE . ' AND ' . self::RANGE . '
             GROUP BY oi.menu_item_id, CASE WHEN oi.menu_item_id IS NULL THEN oi.item_name END'
        );
        $stmt->execute($this->range($period));
        $items = [];
        foreach ($stmt->fetchAll() as $row) {
            $items[] = [
                'menu_item_id' => $row['menu_item_id'] !== null ? (int)$row['menu_item_id'] : null,
                'name' => (string)($row['menu_name'] ?? $row['saved_name']),
                'category' => $row['category'] !== null ? (string)$row['category'] : 'Uncategorized',
                'quantity' => (int)$row['quantity'],
                'orders' => (int)$row['orders'],
                'revenue' => self::cents($row['revenue']),
            ];
        }
        return self::rankItems($items);
    }

    /** Sorts by quantity, then revenue, then name. */
    public static function rankItems(array $items): array
    {
        usort($items, static fn(array $a, array $b): int => [$b['quantity'], $b['revenue'], $a['name']] <=> [$a['quantity'], $a['revenue'], $b['name']]);
        return $items;
    }

    /** Groups ranked items by category, best category first. */
    public static function categories(array $items): array
    {
        $categories = [];
        foreach ($items as $item) {
            $name = $item['category'];
            $categories[$name] ??= ['name' => $name, 'quantity' => 0, 'revenue' => 0, 'items' => 0];
            $categories[$name]['quantity'] += $item['quantity'];
            $categories[$name]['revenue'] += $item['revenue'];
            $categories[$name]['items']++;
        }
        $categories = array_values($categories);
        usort($categories, static fn(array $a, array $b): int => [$b['revenue'], $b['quantity'], $a['name']] <=> [$a['revenue'], $a['quantity'], $b['name']]);
        return $categories;
    }

    /** Available menu items that were not sold at all in the period. */
    public function unsoldItems(ReportPeriod $period): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT mi.name, c.name AS category FROM menu_items mi LEFT JOIN categories c ON c.id=mi.category_id
             WHERE mi.is_available=1 AND NOT EXISTS (
               SELECT 1 FROM order_items oi JOIN orders o ON o.id=oi.order_id
               WHERE oi.menu_item_id=mi.id AND ' . self::SALE . ' AND ' . self::RANGE . '
             ) ORDER BY c.sort_order, c.name, mi.name'
        );
        $stmt->execute($this->range($period));
        return array_map(static fn(array $row): array => [
            'name' => (string)$row['name'],
            'category' => $row['category'] !== null ? (string)$row['category'] : 'Uncategorized',
        ], $stmt->fetchAll());
    }

    /** Add-ons sold: read from each order line's saved options (one add-on per unit of the item). */
    public function addons(ReportPeriod $period): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT oi.quantity, oi.options_json FROM order_items oi JOIN orders o ON o.id=oi.order_id
             WHERE ' . self::SALE . ' AND ' . self::RANGE . " AND oi.options_json LIKE '%addon_id%'"
        );
        $stmt->execute($this->range($period));
        return self::aggregateAddons($stmt->fetchAll());
    }

    /**
     * @param iterable<array{quantity: mixed, options_json: mixed}> $lines
     * @return list<array{name: string, quantity: int, revenue: int}>
     */
    public static function aggregateAddons(iterable $lines): array
    {
        $addons = [];
        foreach ($lines as $line) {
            $quantity = (int)($line['quantity'] ?? 0);
            $options = is_string($line['options_json'] ?? null) ? json_decode($line['options_json'], true) : null;
            if ($quantity < 1 || !is_array($options)) continue;
            foreach ($options as $option) {
                if (!is_array($option) || !isset($option['addon_id'])) continue;
                $id = (int)$option['addon_id'];
                try {
                    $price = Money::toCents((string)($option['price'] ?? '0'));
                } catch (InvalidArgumentException) {
                    $price = 0;
                }
                $addons[$id] ??= ['name' => trim((string)($option['name'] ?? '')) ?: 'Add-on #' . $id, 'quantity' => 0, 'revenue' => 0];
                $addons[$id]['quantity'] += $quantity;
                $addons[$id]['revenue'] += $price * $quantity;
            }
        }
        $addons = array_values($addons);
        usort($addons, static fn(array $a, array $b): int => [$b['quantity'], $b['revenue'], $a['name']] <=> [$a['quantity'], $a['revenue'], $b['name']]);
        return $addons;
    }

    /** Sales split by a column (order_type or payment_method), in the order of $labels. */
    public function breakdown(ReportPeriod $period, string $column): array
    {
        $labels = match ($column) {
            'order_type' => self::ORDER_TYPES,
            'payment_method' => self::PAYMENT_METHODS,
            default => throw new InvalidArgumentException('Unknown breakdown'),
        };
        $group = $column === 'payment_method' ? self::PAYMENT_KEY : "o.$column";
        $stmt = $this->pdo->prepare(
            "SELECT $group AS k, COUNT(*) AS orders, COALESCE(SUM(o.total),0) AS net
             FROM orders o WHERE " . self::SALE . ' AND ' . self::RANGE . ' GROUP BY k'
        );
        $stmt->execute($this->range($period));
        $found = [];
        foreach ($stmt->fetchAll() as $row) {
            $found[(string)$row['k']] = ['orders' => (int)$row['orders'], 'net' => self::cents($row['net'])];
        }
        $rows = [];
        foreach ($labels as $key => $label) {
            $rows[] = ['key' => $key, 'label' => $label, 'orders' => $found[$key]['orders'] ?? 0, 'net' => $found[$key]['net'] ?? 0];
        }
        return $rows;
    }

    /** Orders placed in the period by outcome, including cancellations and the value they lost. */
    public function cancellations(ReportPeriod $period): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*) AS placed,
                    COALESCE(SUM(o.status='cancelled'),0) AS cancelled,
                    COALESCE(SUM(CASE WHEN o.status='cancelled' THEN o.total ELSE 0 END),0) AS cancelled_value,
                    COALESCE(SUM(o.status NOT IN ('completed','cancelled')),0) AS open_orders,
                    COALESCE(SUM(o.status='completed' AND o.payment_status<>'paid'),0) AS completed_unpaid
             FROM orders o WHERE " . self::RANGE
        );
        $stmt->execute($this->range($period));
        $row = $stmt->fetch() ?: [];
        $placed = (int)($row['placed'] ?? 0);
        $cancelled = (int)($row['cancelled'] ?? 0);
        return [
            'placed' => $placed,
            'cancelled' => $cancelled,
            'cancelled_value' => self::cents($row['cancelled_value'] ?? 0),
            'rate' => $placed > 0 ? $cancelled / $placed : 0.0,
            'open' => (int)($row['open_orders'] ?? 0),
            'completed_unpaid' => (int)($row['completed_unpaid'] ?? 0),
        ];
    }

    /** Sales orders for the CSV export, oldest first (limited to keep exports fast). */
    public function salesOrders(ReportPeriod $period, int $limit = 20000): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT o.order_number, o.created_at, o.order_type, ' . self::PAYMENT_KEY . ' AS payment_method, o.status, o.subtotal, o.discount,
                    o.delivery_fee, o.total, o.promo_code
             FROM orders o WHERE ' . self::SALE . ' AND ' . self::RANGE . ' ORDER BY o.created_at, o.id LIMIT ' . max(1, $limit)
        );
        $stmt->execute($this->range($period));
        return $stmt->fetchAll();
    }

    /** Percent change from $previous to $current, or null when there is nothing to compare with. */
    public static function change(int $current, int $previous): ?float
    {
        if ($previous === 0) return null;
        return ($current - $previous) / abs($previous) * 100;
    }

    /** Stops spreadsheet apps from running a cell as a formula (CSV injection). */
    public static function csvCell(mixed $value): string
    {
        $text = (string)($value ?? '');
        return $text !== '' && in_array($text[0], ['=', '+', '-', '@', "\t", "\r"], true) && !is_numeric($text)
            ? "'" . $text
            : $text;
    }
}
