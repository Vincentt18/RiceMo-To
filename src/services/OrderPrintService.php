<?php
declare(strict_types=1);

/**
 * What the printed kitchen ticket and customer order slip show (staff/print-order.php), sized for
 * 58 mm or 80 mm thermal paper. The slip is not an official (BIR) receipt and says so.
 */
final class OrderPrintService
{
    public const PAPER_COOKIE = 'rm_print_paper';
    public const PAPER_SIZES = ['58', '80'];

    public function __construct(private PDO $pdo) {}

    /**
     * The order with its items (each with readable option labels) and the store's details, or null.
     *
     * @return array{order: array<string, mixed>, items: list<array<string, mixed>>, store: array<string, mixed>}|null
     */
    public function find(string $orderNumber): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM orders WHERE order_number=?');
        $stmt->execute([$orderNumber]);
        $order = $stmt->fetch();
        if (!$order) {
            return null;
        }
        $items = $this->pdo->prepare('SELECT item_name,quantity,unit_price,line_total,options_json FROM order_items WHERE order_id=? ORDER BY id');
        $items->execute([(int)$order['id']]);
        $rows = array_map(static function (array $item): array {
            $item['options'] = self::optionLabels($item['options_json'] ?? null);
            return $item;
        }, $items->fetchAll());
        $store = $this->pdo->query('SELECT store_name,address,contact_phone FROM store_settings WHERE id=1')->fetch() ?: [];
        return ['order' => $order, 'items' => $rows, 'store' => $store];
    }

    /**
     * "Extra egg", "Extra hot" … from an order item's saved options.
     *
     * @return list<string>
     */
    public static function optionLabels(?string $json): array
    {
        $options = json_decode((string)$json, true);
        $labels = [];
        foreach (is_array($options) ? $options : [] as $option) {
            if (!is_array($option)) {
                continue;
            }
            if (isset($option['name']) && is_string($option['name']) && $option['name'] !== '') {
                $labels[] = $option['name'];
            } elseif (isset($option['spice']) && is_string($option['spice'])) {
                $labels[] = ucfirst(str_replace('-', ' ', $option['spice']));
            }
        }
        return $labels;
    }

    /** The kitchen ticket uses the kitchen board's words ("Walk-in"); the slip the customer's ("Dine-in"). */
    public static function orderTypeLabel(string $type, bool $forKitchen = false): string
    {
        return ['delivery' => 'Delivery', 'takeout' => 'Pickup', 'dine_in' => $forKitchen ? 'Walk-in' : 'Dine-in'][$type] ?? ucfirst($type);
    }

    /**
     * "Cash · paid", "Online (GCash) · paid", "Cash on delivery · unpaid" …
     *
     * @param array<string, mixed> $order an orders row
     */
    public static function paymentLabel(array $order): string
    {
        $method = match ((string)$order['payment_method']) {
            'cod' => $order['order_type'] === 'delivery' ? 'Cash on delivery' : 'Cash',
            'online' => 'Online' . (!empty($order['paid_via']) ? ' (' . (PayMongoService::methodLabel((string)$order['paid_via'])) . ')' : ''),
            default => ucfirst((string)$order['payment_method']),
        };
        return $method . ' · ' . (string)$order['payment_status'];
    }

    /**
     * Cash handed over at the counter and the change, for the slip; null when $cash is missing,
     * not an amount, or less than the total (the POS refuses that sale anyway).
     *
     * @return array{cash:string, change:string}|null
     */
    public static function cashAndChange(string $total, mixed $cash): ?array
    {
        if (!is_string($cash) || $cash === '' || strlen($cash) > 12) {
            return null;
        }
        try {
            $cashCents = Money::toCents($cash);
        } catch (InvalidArgumentException) {
            return null;
        }
        $totalCents = Money::toCents($total);
        if ($cashCents < $totalCents) {
            return null;
        }
        return ['cash' => Money::fromCents($cashCents), 'change' => Money::fromCents($cashCents - $totalCents)];
    }

    /** 58 or 80 (mm), from the ?paper= choice, then this device's saved choice, then 80. */
    public static function paperWidth(mixed $requested, mixed $saved): string
    {
        foreach ([$requested, $saved] as $value) {
            if (is_string($value) && in_array($value, self::PAPER_SIZES, true)) {
                return $value;
            }
        }
        return '80';
    }
}
