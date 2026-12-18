<?php
declare(strict_types=1);

/**
 * QR table ordering: the restaurant's dining tables, each with a QR code that opens
 * /table.php?t=CODE, and the running bill ("table session") a table's orders are added to until
 * the counter settles it.
 *
 * - Diners order with a name only (OrderService::placeTableOrder). Each phone gets a random guest
 *   cookie; only its SHA-256 is saved on the order, to recognise that phone's later orders.
 * - A phone's first order waits in New until staff accept it; after that its orders in the same
 *   sitting go straight to the kitchen.
 * - Table orders are paid together when staff settle the bill at the counter (settle()).
 * - The whole feature is off until an admin turns it on (store_settings.qr_ordering_enabled).
 *
 * Errors: InvalidArgumentException/DomainException with messages safe to show, NotFoundException.
 */
final class TableService
{
    public const MAX_ORDERS_PER_BILL = 30;
    public const MAX_TABLES = 200;
    public const GUEST_COOKIE = 'rm_table_guest';
    private const GUEST_COOKIE_SECONDS = 12 * 3600;
    private const LABEL_MAX = 40;

    /** What a diner sees for each order status on the table page. */
    public const GUEST_STATUS_TEXT = [
        'pending' => 'Waiting for staff to accept',
        'confirmed' => 'Sent to the kitchen',
        'preparing' => 'Being prepared',
        'ready' => 'Ready, on its way to your table',
        'out_for_delivery' => 'On its way',
        'completed' => 'Served',
        'cancelled' => 'Cancelled. Please ask a staff member.',
    ];

    public function __construct(private PDO $pdo) {}

    /**
     * The hash of this browser's guest cookie, making the cookie first when $create is true and
     * there is none. Null when there is no cookie and $create is false. Must run before output.
     */
    public static function guestTokenHash(bool $create = true): ?string
    {
        $token = (string)($_COOKIE[self::GUEST_COOKIE] ?? '');
        if (preg_match('/^[a-f0-9]{64}$/', $token) !== 1) {
            if (!$create) {
                return null;
            }
            $token = bin2hex(random_bytes(32));
            $_COOKIE[self::GUEST_COOKIE] = $token;
        }
        if (!headers_sent()) {
            // Renewed on each visit, so it lasts a whole sitting but not for days.
            setcookie(self::GUEST_COOKIE, $token, [
                'expires' => time() + self::GUEST_COOKIE_SECONDS, 'path' => '/',
                'httponly' => true, 'secure' => request_is_https(), 'samesite' => 'Lax',
            ]);
        }
        return hash('sha256', $token);
    }

    public function qrEnabled(): bool
    {
        return (bool)(int)$this->pdo->query('SELECT qr_ordering_enabled FROM store_settings WHERE id=1')->fetchColumn();
    }

    /**
     * The active table a QR code belongs to, or null (unknown code, or the table was switched off).
     * @return array{id:int, label:string}|null
     */
    public function byCode(string $code): ?array
    {
        $code = strtolower(trim($code));
        if (preg_match('/^[a-f0-9]{32}$/', $code) !== 1) {
            return null;
        }
        $stmt = $this->pdo->prepare('SELECT id,label FROM dining_tables WHERE code=? AND is_active=1');
        $stmt->execute([$code]);
        $row = $stmt->fetch();
        return $row ? ['id' => (int)$row['id'], 'label' => (string)$row['label']] : null;
    }

    /**
     * Admin list: every table with its code and whether it has an open bill.
     * @return list<array<string, mixed>>
     */
    public function all(): array
    {
        return $this->pdo->query(
            'SELECT t.id,t.label,t.code,t.is_active,
                    (SELECT s.id FROM table_sessions s WHERE s.table_id=t.id AND s.closed_at IS NULL ORDER BY s.id DESC LIMIT 1) AS open_session_id
             FROM dining_tables t ORDER BY t.label'
        )->fetchAll();
    }

    public function setQrEnabled(int $actorId, bool $enabled): string
    {
        Transaction::run($this->pdo, function () use ($actorId, $enabled): void {
            $this->pdo->prepare('UPDATE store_settings SET qr_ordering_enabled=? WHERE id=1')->execute([$enabled ? 1 : 0]);
            AuditLog::record($this->pdo, $actorId, $enabled ? 'qr_ordering_enabled' : 'qr_ordering_disabled', 'store_settings');
        });
        return $enabled
            ? 'Table QR ordering is on. Diners can order by scanning a table’s QR code.'
            : 'Table QR ordering is off. Table QR codes now ask diners to order at the counter.';
    }

    public function create(int $actorId, string $label): string
    {
        $label = $this->cleanLabel($label);
        Transaction::run($this->pdo, function () use ($actorId, $label): void {
            if ((int)$this->pdo->query('SELECT COUNT(*) FROM dining_tables')->fetchColumn() >= self::MAX_TABLES) {
                throw new DomainException('You can have up to ' . self::MAX_TABLES . ' tables.');
            }
            $this->assertLabelFree($label, null);
            $this->pdo->prepare('INSERT INTO dining_tables (label,code) VALUES (?,?)')->execute([$label, self::newCode()]);
            AuditLog::record($this->pdo, $actorId, 'table_created', 'dining_table', (int)$this->pdo->lastInsertId(), ['label' => $label]);
        });
        return "Table {$label} added. Print its QR code below.";
    }

    public function rename(int $actorId, int $tableId, string $label): string
    {
        $label = $this->cleanLabel($label);
        Transaction::run($this->pdo, function () use ($actorId, $tableId, $label): void {
            $this->table($tableId);
            $this->assertLabelFree($label, $tableId);
            $this->pdo->prepare('UPDATE dining_tables SET label=? WHERE id=?')->execute([$label, $tableId]);
            AuditLog::record($this->pdo, $actorId, 'table_renamed', 'dining_table', $tableId, ['label' => $label]);
        });
        return "Table renamed to {$label}. Its QR code still works.";
    }

    public function setActive(int $actorId, int $tableId, bool $active): string
    {
        $label = Transaction::run($this->pdo, function () use ($actorId, $tableId, $active): string {
            $table = $this->table($tableId);
            $this->pdo->prepare('UPDATE dining_tables SET is_active=? WHERE id=?')->execute([$active ? 1 : 0, $tableId]);
            AuditLog::record($this->pdo, $actorId, $active ? 'table_activated' : 'table_deactivated', 'dining_table', $tableId);
            return (string)$table['label'];
        });
        return $active ? "Table {$label} takes QR orders again." : "Table {$label} no longer takes QR orders. Its open bill can still be settled.";
    }

    /** A new secret code: the old printed QR code stops working (for a code that was copied or misused). */
    public function regenerateCode(int $actorId, int $tableId): string
    {
        $label = Transaction::run($this->pdo, function () use ($actorId, $tableId): string {
            $table = $this->table($tableId);
            $this->pdo->prepare('UPDATE dining_tables SET code=? WHERE id=?')->execute([self::newCode(), $tableId]);
            AuditLog::record($this->pdo, $actorId, 'table_code_changed', 'dining_table', $tableId);
            return (string)$table['label'];
        });
        return "Table {$label} has a new QR code. Print it and replace the old one: the old code no longer works.";
    }

    /** The URL a table's QR code opens. */
    public static function orderUrl(string $code): string
    {
        return rtrim(site_root_url(), '/') . '/table.php?t=' . rawurlencode($code);
    }

    /** The QR code for $url as inline SVG markup (dark squares only; print it on white). */
    public static function qrSvg(string $url): string
    {
        $options = new \chillerlan\QRCode\QROptions([
            'outputType' => \chillerlan\QRCode\Output\QROutputInterface::MARKUP_SVG,
            'outputBase64' => false,
            'svgAddXmlHeader' => false,
            'drawLightModules' => false,
            'connectPaths' => true,
            'eccLevel' => \chillerlan\QRCode\Common\EccLevel::M,
            'quietzoneSize' => 2,
            'cssClass' => 'table-qr-svg',
        ]);
        return (new \chillerlan\QRCode\QRCode($options))->render($url);
    }

    /**
     * What the diner's page shows:this phone's orders on the table's open bill and the bill so far.
     * @return array{orders: list<array<string, mixed>>, bill_total: string}
     */
    public function guestStatus(int $tableId, string $guestTokenHash): array
    {
        $session = $this->pdo->prepare('SELECT id FROM table_sessions WHERE table_id=? AND closed_at IS NULL ORDER BY id DESC LIMIT 1');
        $session->execute([$tableId]);
        $sessionId = (int)$session->fetchColumn();
        if ($sessionId === 0) {
            return ['orders' => [], 'bill_total' => '0.00'];
        }
        $stmt = $this->pdo->prepare(
            'SELECT o.id,o.order_number,o.status,o.total,o.created_at,
                    (SELECT GROUP_CONCAT(CONCAT(i.quantity, \' × \', i.item_name) ORDER BY i.id SEPARATOR \', \') FROM order_items i WHERE i.order_id=o.id) AS summary
             FROM orders o WHERE o.table_session_id=? AND o.guest_token_hash=? ORDER BY o.id DESC'
        );
        $stmt->execute([$sessionId, $guestTokenHash]);
        $orders = array_map(static fn (array $row): array => [
            'order_number' => (string)$row['order_number'],
            'status' => (string)$row['status'],
            'status_text' => self::GUEST_STATUS_TEXT[$row['status']] ?? ucfirst((string)$row['status']),
            'total' => (string)$row['total'],
            'summary' => (string)($row['summary'] ?? ''),
            'placed_at' => (new DateTimeImmutable((string)$row['created_at']))->format('g:i A'),
        ], $stmt->fetchAll());
        return ['orders' => $orders, 'bill_total' => $this->sessionDue($sessionId)];
    }

    /**
     * Open bills for the POS, oldest first, each with its orders and the amount still to pay.
     * @return list<array<string, mixed>>
     */
    public function openBills(): array
    {
        $sessions = $this->pdo->query(
            'SELECT s.id,s.opened_at,t.label AS table_label FROM table_sessions s JOIN dining_tables t ON t.id=s.table_id
             WHERE s.closed_at IS NULL ORDER BY s.opened_at,s.id'
        )->fetchAll();
        if (!$sessions) {
            return [];
        }
        $orders = $this->pdo->prepare('SELECT order_number,customer_name,status,payment_status,total FROM orders WHERE table_session_id=? ORDER BY id');
        $bills = [];
        foreach ($sessions as $session) {
            $orders->execute([(int)$session['id']]);
            $rows = $orders->fetchAll();
            $bills[] = [
                'session_id' => (int)$session['id'],
                'table_label' => (string)$session['table_label'],
                'opened_at' => (new DateTimeImmutable((string)$session['opened_at']))->format('g:i A'),
                'orders' => array_map(static fn (array $row): array => [
                    'order_number' => (string)$row['order_number'], 'customer_name' => (string)$row['customer_name'],
                    'status' => (string)$row['status'], 'total' => (string)$row['total'],
                ], $rows),
                'waiting' => count(array_filter($rows, static fn (array $row): bool => $row['status'] === 'pending')),
                'total_due' => Money::fromCents(self::dueCents($rows)),
            ];
        }
        return $bills;
    }

    /**
     * The counter takes the table's payment, in cash or by GCash (CounterPayment): every unpaid
     * order on the bill is marked paid and the bill is closed, so the next diners at the table start
     * a new one. Cash must cover the bill; GCash may carry the reference number. Orders still
     * waiting in New must be accepted or cancelled first.
     *
     * @return array{table_label:string, method:string, total:string, cash:string, change:string, order_numbers:list<string>}
     */
    public function settle(int $actorId, int $sessionId, mixed $cashReceived, mixed $method = null, mixed $reference = null): array
    {
        $method = CounterPayment::method($method);
        $reference = $method === CounterPayment::GCASH ? CounterPayment::reference($reference) : null;
        return Transaction::run($this->pdo, function () use ($actorId, $sessionId, $cashReceived, $method, $reference): array {
            $stmt = $this->pdo->prepare('SELECT s.id,s.closed_at,t.label FROM table_sessions s JOIN dining_tables t ON t.id=s.table_id WHERE s.id=? FOR UPDATE');
            $stmt->execute([$sessionId]);
            $session = $stmt->fetch();
            if (!$session) {
                throw new NotFoundException('Table bill not found');
            }
            if ($session['closed_at'] !== null) {
                throw new DomainException('This table’s bill was already settled.');
            }
            $orders = $this->pdo->prepare('SELECT id,order_number,status,payment_status,total FROM orders WHERE table_session_id=? ORDER BY id FOR UPDATE');
            $orders->execute([$sessionId]);
            $rows = $orders->fetchAll();
            if (array_filter($rows, static fn (array $row): bool => $row['status'] === 'pending')) {
                throw new DomainException('Accept or cancel the orders still waiting in New before settling this bill.');
            }
            $dueCents = self::dueCents($rows);
            $cashCents = $dueCents;
            if ($dueCents > 0 && $method === CounterPayment::CASH) {
                if (!is_string($cashReceived) && !is_int($cashReceived) && !is_float($cashReceived)) {
                    throw new InvalidFieldException('cash_received', 'Enter the cash received.');
                }
                try {
                    $cashCents = Money::toCents((string)$cashReceived);
                } catch (InvalidArgumentException $e) {
                    throw new InvalidFieldException('cash_received', $e->getMessage(), $e);
                }
                if ($cashCents < $dueCents) {
                    throw new InvalidFieldException('cash_received', 'Cash received must cover the bill of ₱' . Money::displayCents($dueCents) . '.');
                }
            }
            $this->pdo->prepare(
                "UPDATE orders SET payment_status='paid',paid_at=NOW(),paid_via=?,counter_reference=? WHERE table_session_id=? AND status<>'cancelled' AND payment_status='unpaid'"
            )->execute([$method, $reference, $sessionId]);
            $this->pdo->prepare('UPDATE table_sessions SET closed_at=NOW(),closed_by=? WHERE id=?')->execute([$actorId, $sessionId]);
            $numbers = array_values(array_map(static fn (array $row): string => (string)$row['order_number'], array_filter($rows, static fn (array $row): bool => $row['status'] !== 'cancelled')));
            AuditLog::record($this->pdo, $actorId, 'table_bill_settled', 'table_session', $sessionId, [
                'table' => (string)$session['label'], 'total' => Money::fromCents($dueCents), 'orders' => $numbers, 'method' => $method,
            ]);
            return [
                'table_label' => (string)$session['label'], 'method' => $method, 'reference' => $reference, 'total' => Money::fromCents($dueCents),
                'cash' => Money::fromCents($cashCents), 'change' => Money::fromCents($cashCents - $dueCents),
                'order_numbers' => $numbers,
            ];
        });
    }

    /**
     * A table bill for printing (staff/print-bill.php): the table, every non-cancelled order with
     * its items, the total and whether it was settled. Null if there is no such bill.
     *
     * @return array<string, mixed>|null
     */
    public function bill(int $sessionId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT s.id,s.opened_at,s.closed_at,t.label AS table_label FROM table_sessions s JOIN dining_tables t ON t.id=s.table_id WHERE s.id=?');
        $stmt->execute([$sessionId]);
        $session = $stmt->fetch();
        if (!$session) {
            return null;
        }
        $orders = $this->pdo->prepare("SELECT id,order_number,customer_name,status,payment_status,paid_via,counter_reference,total FROM orders WHERE table_session_id=? AND status<>'cancelled' ORDER BY id");
        $orders->execute([$sessionId]);
        $rows = $orders->fetchAll();
        $items = $this->pdo->prepare('SELECT item_name,quantity,line_total,options_json FROM order_items WHERE order_id=? ORDER BY id');
        $totalCents = 0;
        foreach ($rows as &$row) {
            $items->execute([(int)$row['id']]);
            $row['items'] = array_map(static function (array $item): array {
                $item['options'] = OrderPrintService::optionLabels($item['options_json'] ?? null);
                return $item;
            }, $items->fetchAll());
            $totalCents += Money::toCents((string)$row['total']);
        }
        unset($row);
        $store = $this->pdo->query('SELECT store_name,address,contact_phone FROM store_settings WHERE id=1')->fetch() ?: [];
        return [
            'session' => $session, 'orders' => $rows, 'store' => $store,
            'total' => Money::fromCents($totalCents), 'settled' => $session['closed_at'] !== null,
            // How it was paid ("Cash", "GCash · Ref …"), from the orders settled with the bill.
            'payment_label' => $session['closed_at'] !== null && $rows ? CounterPayment::label($rows[count($rows) - 1]) : null,
        ];
    }

    /**
     * Unpaid, non-cancelled orders' totals in cents.
     * @param list<array<string, mixed>> $rows
     */
    private static function dueCents(array $rows): int
    {
        $cents = 0;
        foreach ($rows as $row) {
            if ($row['status'] !== 'cancelled' && ($row['payment_status'] ?? 'unpaid') === 'unpaid') {
                $cents += Money::toCents((string)$row['total']);
            }
        }
        return $cents;
    }

    private function sessionDue(int $sessionId): string
    {
        $stmt = $this->pdo->prepare('SELECT status,payment_status,total FROM orders WHERE table_session_id=?');
        $stmt->execute([$sessionId]);
        return Money::fromCents(self::dueCents($stmt->fetchAll()));
    }

    /** @return array<string, mixed> */
    private function table(int $tableId): array
    {
        $stmt = $this->pdo->prepare('SELECT id,label,is_active FROM dining_tables WHERE id=? FOR UPDATE');
        $stmt->execute([$tableId]);
        $row = $stmt->fetch();
        if (!$row) {
            throw new NotFoundException('Table not found');
        }
        return $row;
    }

    private function cleanLabel(string $label): string
    {
        $label = trim((string)preg_replace('/\s+/u', ' ', $label));
        if ($label === '' || mb_strlen($label) > self::LABEL_MAX) {
            throw new InvalidArgumentException('Enter a table name of up to ' . self::LABEL_MAX . ' characters, such as 4 or Patio 2.');
        }
        return $label;
    }

    private function assertLabelFree(string $label, ?int $exceptId): void
    {
        $stmt = $this->pdo->prepare('SELECT id FROM dining_tables WHERE label=? AND id<>?');
        $stmt->execute([$label, $exceptId ?? 0]);
        if ($stmt->fetchColumn()) {
            throw new InvalidArgumentException("There is already a table called {$label}.");
        }
    }

    private static function newCode(): string
    {
        return bin2hex(random_bytes(16));
    }
}
