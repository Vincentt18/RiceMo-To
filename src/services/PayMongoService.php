<?php
declare(strict_types=1);

/**
 * Online payments through PayMongo Checkout (GCash, Maya, cards; https://developers.paymongo.com).
 *
 * How an online order is paid:
 *  1. api/orders/create.php saves the order (pending, unpaid, stock reserved), then createCheckout()
 *     makes a PayMongo checkout page for the exact total and the customer is sent there.
 *  2. The order is marked paid by whichever comes first:
 *     - PayMongo's webhook (api/payments/webhook.php, signature checked), or
 *     - the customer returning to Track Order (api/payments/status.php asks PayMongo), or
 *     - the kitchen confirming it (api/orders/update-status.php asks PayMongo first).
 *     Shared hosts such as InfinityFree may block webhooks, so the last two make it work without them.
 *  3. The kitchen can't confirm an online order until it is paid. Orders left unpaid for
 *     ABANDON_MINUTES are cancelled and their stock returned (expireAbandonedIds()).
 *  4. A paid online order that is cancelled is refunded through PayMongo (refund()). If that fails
 *     the admin dashboard lists it under "Online refunds to finish".
 *
 * Money is always compared in centavos, and an order is only marked paid when PayMongo reports a
 * paid payment for exactly its total.
 */
final class PayMongoService
{
    public const API = 'https://api.paymongo.com/v1';
    public const ABANDON_MINUTES = 30;
    /** Payment methods offered on the PayMongo page (PAYMONGO_METHODS can narrow or extend this). */
    public const DEFAULT_METHODS = ['gcash', 'paymaya', 'card'];
    public const METHOD_LABELS = ['gcash' => 'GCash', 'paymaya' => 'Maya', 'card' => 'Card', 'grab_pay' => 'GrabPay', 'qrph' => 'QR Ph', 'dob' => 'Online banking', 'billease' => 'BillEase'];

    public function __construct(private PDO $pdo) {}

    // ---- Configuration ---------------------------------------------------------------------

    public static function secretKey(): string
    {
        load_project_env();
        $key = trim((string)env_value('PAYMONGO_SECRET_KEY'));
        return preg_match('/^sk_(test|live)_[A-Za-z0-9]+$/', $key) === 1 ? $key : '';
    }

    public static function enabled(): bool
    {
        return self::secretKey() !== '';
    }

    public static function isTestMode(): bool
    {
        return str_starts_with(self::secretKey(), 'sk_test_');
    }

    /** @return list<string> */
    public static function methods(): array
    {
        load_project_env();
        $configured = array_values(array_filter(array_map('trim', explode(',', strtolower((string)env_value('PAYMONGO_METHODS'))))));
        $known = array_values(array_intersect($configured, array_keys(self::METHOD_LABELS)));
        return $known ?: self::DEFAULT_METHODS;
    }

    // ---- Pure helpers (tested in tests/paymongo_test.php) -----------------------------------

    /**
     * The JSON body for POST /checkout_sessions. One line for the whole order, so the amount the
     * customer pays is exactly the order total (discounts and delivery fee included).
     *
     * @param list<string> $methods
     */
    public static function checkoutPayload(array $order, string $baseUrl, array $methods): array
    {
        $number = (string)$order['order_number'];
        $amount = Money::toCents((string)$order['total']);
        if ($amount < 2000) {
            // PayMongo's minimum is ₱20.00.
            throw new DomainException('Online payment needs an order of at least ₱20.00. Please pay with cash instead.');
        }
        $tracking = rtrim($baseUrl, '/') . '/customer/orders.php?number=' . rawurlencode($number);
        $attributes = [
            'line_items' => [[
                'name' => 'Rice Mo’To order ' . $number,
                'quantity' => 1,
                'amount' => $amount,
                'currency' => 'PHP',
            ]],
            'payment_method_types' => array_values($methods),
            'description' => 'Rice Mo’To order ' . $number,
            'reference_number' => $number,
            'send_email_receipt' => true,
            'show_description' => true,
            'show_line_items' => true,
            'success_url' => $tracking . '&paid=1',
            'cancel_url' => $tracking . '&payment=cancelled',
            'metadata' => ['order_number' => $number],
        ];
        $billing = array_filter([
            'name' => trim((string)($order['customer_name'] ?? '')),
            'email' => trim((string)($order['email'] ?? '')),
            'phone' => trim((string)($order['customer_phone'] ?? '')),
        ], static fn(string $value): bool => $value !== '');
        if (isset($billing['name'], $billing['email'])) {
            $attributes['billing'] = $billing;
        }
        return ['data' => ['attributes' => $attributes]];
    }

    /**
     * Reads a checkout session (from the API or a webhook) into what matters to us.
     *
     * @return array{id:string, paid:bool, amount:int, payment_id:?string, method:?string, reference:?string}
     */
    public static function readSession(array $session): array
    {
        $attributes = is_array($session['attributes'] ?? null) ? $session['attributes'] : [];
        $paid = false;
        $amount = 0;
        $paymentId = null;
        $method = null;
        foreach (is_array($attributes['payments'] ?? null) ? $attributes['payments'] : [] as $payment) {
            $paymentAttributes = is_array($payment['attributes'] ?? null) ? $payment['attributes'] : [];
            if (($paymentAttributes['status'] ?? '') === 'paid') {
                $paid = true;
                $amount = (int)($paymentAttributes['amount'] ?? 0);
                $paymentId = is_string($payment['id'] ?? null) ? $payment['id'] : null;
                $source = is_array($paymentAttributes['source'] ?? null) ? $paymentAttributes['source'] : [];
                $method = is_string($source['type'] ?? null) ? $source['type'] : null;
                break;
            }
        }
        return [
            'id' => (string)($session['id'] ?? ''),
            'paid' => $paid,
            'amount' => $amount,
            'payment_id' => $paymentId,
            'method' => $method,
            'reference' => is_string($attributes['reference_number'] ?? null) ? $attributes['reference_number'] : null,
        ];
    }

    /**
     * Checks the Paymongo-Signature header ("t=…,te=…,li=…"): HMAC-SHA256 of "t.body" with the
     * webhook secret, in te (test mode) or li (live mode). Events older than $toleranceSeconds are refused.
     */
    public static function verifySignature(string $header, string $body, string $secret, bool $liveMode, int $now, int $toleranceSeconds = 600): bool
    {
        if ($secret === '' || $header === '') {
            return false;
        }
        $parts = [];
        foreach (explode(',', $header) as $piece) {
            [$key, $value] = array_pad(explode('=', trim($piece), 2), 2, '');
            $parts[$key] = $value;
        }
        $timestamp = filter_var($parts['t'] ?? null, FILTER_VALIDATE_INT);
        $given = $parts[$liveMode ? 'li' : 'te'] ?? '';
        if ($timestamp === false || $given === '' || abs($now - $timestamp) > $toleranceSeconds) {
            return false;
        }
        return hash_equals(hash_hmac('sha256', $timestamp . '.' . $body, $secret), $given);
    }

    public static function methodLabel(?string $method): string
    {
        return self::METHOD_LABELS[(string)$method] ?? 'Online';
    }

    // ---- PayMongo API ------------------------------------------------------------------------

    /**
     * Creates a checkout page for an order and saves its id on the order.
     * @return string The PayMongo page to send the customer to.
     */
    public function createCheckout(int $orderId): string
    {
        $stmt = $this->pdo->prepare("SELECT o.id,o.order_number,o.total,o.customer_name,o.customer_phone,o.status,o.payment_method,o.payment_status,u.email
            FROM orders o LEFT JOIN users u ON u.id=o.user_id WHERE o.id=?");
        $stmt->execute([$orderId]);
        $order = $stmt->fetch();
        if (!$order || $order['payment_method'] !== 'online' || $order['payment_status'] !== 'unpaid' || $order['status'] !== 'pending') {
            throw new DomainException('This order can no longer be paid online.');
        }
        load_project_env();
        $payload = self::checkoutPayload($order, site_root_url(), self::methods());
        $response = $this->request('POST', '/checkout_sessions', $payload);
        $id = (string)($response['data']['id'] ?? '');
        $url = (string)($response['data']['attributes']['checkout_url'] ?? '');
        if (!str_starts_with($id, 'cs_') || !str_starts_with($url, 'https://')) {
            throw new RuntimeException('PayMongo did not return a checkout page.');
        }
        $this->pdo->prepare("UPDATE orders SET payment_reference=? WHERE id=? AND payment_status='unpaid'")->execute([$id, $orderId]);
        return $url;
    }

    /** @return array{id:string, paid:bool, amount:int, payment_id:?string, method:?string, reference:?string} */
    public function fetchSession(string $sessionId): array
    {
        if (preg_match('/^cs_[A-Za-z0-9]+$/', $sessionId) !== 1) {
            throw new InvalidArgumentException('Invalid checkout session id.');
        }
        $response = $this->request('GET', '/checkout_sessions/' . $sessionId);
        return self::readSession(is_array($response['data'] ?? null) ? $response['data'] : []);
    }

    /**
     * Asks PayMongo whether an online order has been paid, and records it if so.
     * @return bool True when the order is (now) paid.
     */
    public function syncOrder(int $orderId): bool
    {
        $stmt = $this->pdo->prepare('SELECT payment_method,payment_status,payment_reference FROM orders WHERE id=?');
        $stmt->execute([$orderId]);
        $order = $stmt->fetch();
        if (!$order || $order['payment_method'] !== 'online') return false;
        if ($order['payment_status'] !== 'unpaid') return $order['payment_status'] === 'paid';
        if (empty($order['payment_reference'])) return false;
        return $this->recordPayment($this->fetchSession((string)$order['payment_reference']));
    }

    /**
     * Marks the order of a paid checkout session as paid (safe to call more than once).
     * The amount must equal the order total. If the order was already cancelled (for example
     * abandoned, then paid late), the payment is refunded at once.
     *
     * @param array{id:string, paid:bool, amount:int, payment_id:?string, method:?string, reference:?string} $session
     */
    public function recordPayment(array $session): bool
    {
        if (!$session['paid'] || $session['id'] === '') return false;
        $startedTransaction = !$this->pdo->inTransaction();
        if ($startedTransaction) $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare("SELECT id,order_number,total,status,payment_status FROM orders WHERE payment_reference=? AND payment_method='online'" . $this->forUpdate());
            $stmt->execute([$session['id']]);
            $order = $stmt->fetch();
            if (!$order) {
                if ($startedTransaction) $this->pdo->rollBack();
                return false;
            }
            if ($order['payment_status'] !== 'unpaid') {
                if ($startedTransaction) $this->pdo->commit();
                return $order['payment_status'] === 'paid';
            }
            if ($session['amount'] !== Money::toCents((string)$order['total'])) {
                throw new RuntimeException('PayMongo amount ' . $session['amount'] . ' does not match order ' . $order['order_number']);
            }
            $this->pdo->prepare("UPDATE orders SET payment_status='paid', paid_via=?, paid_at=NOW() WHERE id=?")
                ->execute([substr((string)$session['method'], 0, 20) ?: null, $order['id']]);
            $this->pdo->prepare("INSERT INTO activity_logs (user_id,action,entity_type,entity_id,details_json) VALUES (NULL,'online_payment_received','order',?,JSON_OBJECT('session',?,'method',?))")
                ->execute([$order['id'], $session['id'], (string)$session['method']]);
            if ($startedTransaction) $this->pdo->commit();
        } catch (Throwable $e) {
            if ($startedTransaction && $this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
        if ($order['status'] === 'cancelled') {
            // Paid after the order was cancelled: give the money back.
            $this->refund((int)$order['id'], null, 'Paid after the order was cancelled');
            return false;
        }
        return true;
    }

    /**
     * Refunds a paid online order in full. On success the order becomes "refunded".
     * @return bool False when PayMongo refused or could not be reached (the dashboard then lists it).
     */
    public function refund(int $orderId, ?int $userId, string $reason): bool
    {
        $stmt = $this->pdo->prepare('SELECT id,total,payment_method,payment_status,payment_reference FROM orders WHERE id=?');
        $stmt->execute([$orderId]);
        $order = $stmt->fetch();
        if (!$order || $order['payment_method'] !== 'online' || $order['payment_status'] !== 'paid' || empty($order['payment_reference'])) {
            return false;
        }
        try {
            $session = $this->fetchSession((string)$order['payment_reference']);
            if (!$session['payment_id']) {
                throw new RuntimeException('No paid PayMongo payment found for this order.');
            }
            $this->request('POST', '/refunds', ['data' => ['attributes' => [
                'amount' => Money::toCents((string)$order['total']),
                'payment_id' => $session['payment_id'],
                'reason' => 'requested_by_customer',
                'notes' => substr($reason, 0, 255),
            ]]]);
        } catch (Throwable $e) {
            error_log('PayMongo refund failed for order ' . $orderId . ': ' . $e->getMessage());
            $this->pdo->prepare("INSERT INTO activity_logs (user_id,action,entity_type,entity_id,details_json) VALUES (?,'online_refund_failed','order',?,JSON_OBJECT('reason',?))")
                ->execute([$userId, $orderId, substr($e->getMessage(), 0, 250)]);
            return false;
        }
        $this->markRefunded($orderId, $userId, 'online_refund_sent');
        return true;
    }

    /** Records a refund (made through the API, or by the admin in the PayMongo dashboard). */
    public function markRefunded(int $orderId, ?int $userId, string $action = 'online_refund_marked'): void
    {
        $this->pdo->prepare("UPDATE orders SET payment_status='refunded' WHERE id=? AND payment_method='online' AND payment_status='paid'")->execute([$orderId]);
        $this->pdo->prepare('INSERT INTO activity_logs (user_id,action,entity_type,entity_id) VALUES (?,?,?,?)')->execute([$userId, $action, 'order', $orderId]);
    }

    /**
     * Cancels online orders left unpaid for ABANDON_MINUTES and returns their stock. Each one is
     * checked with PayMongo first, in case it was paid but the webhook never arrived.
     * @return list<int> The orders that were cancelled.
     */
    public function expireAbandonedIds(int $limit = 5, ?int $now = null): array
    {
        // Cutoff worked out in PHP (Asia/Manila; db() sets the MySQL session to +08:00 to match), so
        // the same query runs on SQLite in the tests.
        $cutoff = date('Y-m-d H:i:s', ($now ?? time()) - self::ABANDON_MINUTES * 60);
        $stmt = $this->pdo->prepare("SELECT id FROM orders WHERE payment_method='online' AND payment_status='unpaid' AND status='pending'
            AND created_at < ? ORDER BY id LIMIT " . max(1, $limit));
        $stmt->execute([$cutoff]);
        $cancelled = [];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $orderId) {
            $orderId = (int)$orderId;
            try {
                if ($this->syncOrder($orderId)) continue;
            } catch (Throwable $e) {
                // PayMongo unreachable: try again on a later run rather than cancel a possibly paid order.
                error_log('PayMongo check failed for abandoned order ' . $orderId . ': ' . $e->getMessage());
                continue;
            }
            $this->pdo->beginTransaction();
            try {
                $lock = $this->pdo->prepare("SELECT id FROM orders WHERE id=? AND payment_status='unpaid' AND status='pending'" . $this->forUpdate());
                $lock->execute([$orderId]);
                if ($lock->fetch()) {
                    (new InventoryService($this->pdo))->restoreForOrder($orderId);
                    $this->pdo->prepare("UPDATE orders SET status='cancelled', cancelled_at=NOW() WHERE id=?")->execute([$orderId]);
                    $this->pdo->prepare("INSERT INTO order_status_history (order_id,status,changed_by) VALUES (?,'cancelled',NULL)")->execute([$orderId]);
                    $this->pdo->prepare("INSERT INTO activity_logs (user_id,action,entity_type,entity_id) VALUES (NULL,'online_payment_abandoned','order',?)")->execute([$orderId]);
                    $cancelled[] = $orderId;
                }
                $this->pdo->commit();
            } catch (Throwable $e) {
                if ($this->pdo->inTransaction()) $this->pdo->rollBack();
                throw $e;
            }
        }
        return $cancelled;
    }

    /** Row lock for MySQL; SQLite (used by the tests) has none and locks the whole database instead. */
    private function forUpdate(): string
    {
        return $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? '' : ' FOR UPDATE';
    }

    /** PayMongo's API, or PAYMONGO_API_URL while the automated tests run (a local fake PayMongo). */
    private static function apiBase(): string
    {
        $testUrl = rtrim(trim((string)env_value('PAYMONGO_API_URL')), '/');
        return app_is_testing() && $testUrl !== '' ? $testUrl : self::API;
    }

    /** Calls the PayMongo API with the secret key (HTTP Basic). Throws on any failure. */
    private function request(string $method, string $path, ?array $body = null): array
    {
        $key = self::secretKey();
        if ($key === '') throw new RuntimeException('PayMongo is not set up (PAYMONGO_SECRET_KEY).');
        if (!function_exists('curl_init')) throw new RuntimeException('Online payments need the PHP cURL extension.');
        $handle = curl_init(self::apiBase() . $path);
        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_USERAGENT => outbound_user_agent('payments'),
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'Content-Type: application/json', 'Authorization: Basic ' . base64_encode($key . ':')],
            CURLOPT_POSTFIELDS => $body !== null ? json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
        ]);
        $result = curl_exec($handle);
        $status = (int)curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        if ($result === false) {
            throw new RuntimeException('Could not reach PayMongo: ' . curl_error($handle));
        }
        $decoded = json_decode((string)$result, true);
        if ($status < 200 || $status >= 300 || !is_array($decoded)) {
            $detail = is_array($decoded) ? (string)($decoded['errors'][0]['detail'] ?? '') : '';
            throw new RuntimeException('PayMongo answered HTTP ' . $status . ($detail !== '' ? ': ' . $detail : ''));
        }
        return $decoded;
    }
}
