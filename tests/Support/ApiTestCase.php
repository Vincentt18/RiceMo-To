<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Base for tests that use the real site over HTTP (see TestEnvironment). Each test starts from an
 * empty database with only the seed menu and stock, and with the store open.
 */
abstract class ApiTestCase extends TestCase
{
    protected const PASSWORD = 'Correct-Horse-42';
    protected const PHONE = '09171234567';

    protected TestEnvironment $env;
    protected FakePayMongo $payMongo;
    protected FakeAi $ai;
    private int $userCount = 0;

    protected function setUp(): void
    {
        try {
            $this->env = TestEnvironment::get();
        } catch (TestEnvironmentUnavailable $e) {
            if (getenv('REQUIRE_DB_TESTS') === '1') {
                self::fail('API tests need a test database: ' . $e->getMessage());
            }
            self::markTestSkipped('API tests skipped: ' . $e->getMessage());
        }
        $this->env->reset();
        $this->payMongo = new FakePayMongo($this->env->payMongoStateFile);
        $this->ai = new FakeAi($this->env->aiStateFile);
        $this->setStoreOpen(true);
    }

    // ---- People ----------------------------------------------------------------------------

    /**
     * @param array<string, mixed> $columns users columns to set
     * @return array{id:int, email:string, name:string} A verified, active account.
     */
    protected function createUser(string $role, array $columns = []): array
    {
        $this->userCount++;
        $row = array_merge([
            'name' => ucfirst($role) . ' ' . $this->userCount,
            'email' => "{$role}{$this->userCount}@example.test",
            'phone' => self::PHONE,
            'password_hash' => password_hash(self::PASSWORD, PASSWORD_DEFAULT),
            'role' => $role,
            'is_active' => 1,
            'email_verified_at' => date('Y-m-d H:i:s'),
        ], $columns);
        $this->env->db->prepare('INSERT INTO users (' . implode(',', array_keys($row)) . ') VALUES (' . implode(',', array_fill(0, count($row), '?')) . ')')
            ->execute(array_values($row));
        return ['id' => (int)$this->env->db->lastInsertId(), 'email' => $row['email'], 'name' => $row['name']];
    }

    /**
     * A browser signed in as a new account with this role.
     * @param array<string, mixed> $columns users columns to set
     */
    protected function signedIn(string $role, array $columns = []): Browser
    {
        $user = $this->createUser($role, $columns);
        $browser = $this->anonymous();
        $browser->signIn($user['email'], self::PASSWORD);
        return $browser;
    }

    protected function anonymous(): Browser
    {
        return new Browser($this->env->baseUrl);
    }

    protected function userId(string $email): int
    {
        return (int)$this->value('SELECT id FROM users WHERE email=?', [$email]);
    }

    // ---- Store, menu and stock -------------------------------------------------------------

    protected function setStoreOpen(bool $open): void
    {
        // Equal opening and closing times mean "open all day", so tests never depend on the clock.
        $this->env->db->prepare("UPDATE store_settings SET is_open=?, open_time='00:00:00', close_time='00:00:00' WHERE id=1")->execute([$open ? 1 : 0]);
    }

    protected function itemId(string $slug): int
    {
        return (int)$this->value('SELECT id FROM menu_items WHERE slug=?', [$slug]);
    }

    protected function addonId(string $name): int
    {
        return (int)$this->value('SELECT id FROM addons WHERE name=?', [$name]);
    }

    protected function stock(string $ingredient): float
    {
        return (float)$this->value('SELECT quantity FROM ingredients WHERE name=?', [$ingredient]);
    }

    /** @return array<string, float> Every ingredient's stock, by name. */
    protected function allStock(): array
    {
        $rows = $this->env->db->query('SELECT name, quantity FROM ingredients ORDER BY name')->fetchAll(PDO::FETCH_KEY_PAIR);
        return array_map('floatval', $rows);
    }

    protected function setStock(string $ingredient, float $quantity, ?float $lowStockThreshold = null): void
    {
        $this->env->db->prepare('UPDATE ingredients SET quantity=?, low_stock_threshold=COALESCE(?, low_stock_threshold) WHERE name=?')
            ->execute([$quantity, $lowStockThreshold, $ingredient]);
    }

    // ---- Orders ----------------------------------------------------------------------------

    /**
     * Places an order through the real API (POST /api/orders/create.php). Defaults: takeout, cash.
     * @param list<array{0:string, 1:int, 2?:list<string>}> $items [menu slug, quantity, add-on names]
     * @param array<string, mixed> $extra other request fields
     */
    protected function placeOrder(Browser $browser, array $items, array $extra = []): HttpResponse
    {
        $lines = array_map(fn (array $item): array => [
            'id' => $this->itemId($item[0]),
            'quantity' => $item[1],
            'addons' => array_map(fn (string $addon): int => $this->addonId($addon), $item[2] ?? []),
        ], $items);
        return $browser->postJson('/api/orders/create.php', array_merge([
            'items' => $lines,
            'order_type' => 'takeout',
            'payment_method' => 'cod',
            'customer_name' => 'Juan Dela Cruz',
            'customer_phone' => self::PHONE,
            'accept_legal' => true,
        ], $extra));
    }

    /**
     * Places an order that must succeed, and returns its database row.
     * @param list<array{0:string, 1:int, 2?:list<string>}> $items
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    protected function placedOrder(Browser $browser, array $items, array $extra = []): array
    {
        $response = $this->placeOrder($browser, $items, $extra);
        $this->assertStatus(201, $response);
        return $this->order((string)$response->json()['order_number']);
    }

    /** @return array<string, mixed> */
    protected function order(string $orderNumber): array
    {
        $stmt = $this->env->db->prepare('SELECT * FROM orders WHERE order_number=?');
        $stmt->execute([$orderNumber]);
        $order = $stmt->fetch();
        self::assertIsArray($order, "Order {$orderNumber} is not in the database");
        return $order;
    }

    /**
     * @param array<string, mixed> $order
     * @return array<string, mixed>
     */
    protected function refreshOrder(array $order): array
    {
        return $this->order((string)$order['order_number']);
    }

    /**
     * @param array<string, mixed> $order
     * @param array<string, mixed> $extra
     */
    protected function changeStatus(Browser $kitchen, array $order, string $status, array $extra = []): HttpResponse
    {
        return $kitchen->postJson('/api/orders/update-status.php', array_merge(['order_id' => (int)$order['id'], 'status' => $status], $extra));
    }

    // ---- PayMongo --------------------------------------------------------------------------

    /**
     * Sends a PayMongo "checkout_session.payment.paid" webhook for a session, signed like PayMongo
     * signs it (unless another secret or time is given).
     */
    protected function sendPaidWebhook(string $sessionId, bool $liveMode = false, ?string $secret = null, ?int $timestamp = null, string $type = 'checkout_session.payment.paid'): HttpResponse
    {
        $body = (string)json_encode(['data' => ['id' => 'evt_' . bin2hex(random_bytes(6)), 'type' => 'event', 'attributes' => [
            'type' => $type,
            'livemode' => $liveMode,
            // What the event body claims does not matter: the site asks PayMongo's API instead.
            'data' => ['id' => $sessionId, 'type' => 'checkout_session', 'attributes' => ['payments' => [['attributes' => ['status' => 'paid', 'amount' => 1]]]]],
        ]]]);
        $timestamp ??= time();
        $signature = hash_hmac('sha256', $timestamp . '.' . $body, $secret ?? TestEnvironment::PAYMONGO_WEBHOOK_SECRET);
        $header = "t={$timestamp}," . ($liveMode ? "te=,li={$signature}" : "te={$signature},li=");
        return $this->anonymous()->request('POST', '/api/payments/webhook.php', $body, ['Content-Type: application/json', 'Paymongo-Signature: ' . $header]);
    }

    // ---- Assertions and queries ------------------------------------------------------------

    protected function assertStatus(int $expected, HttpResponse $response, string $message = ''): void
    {
        $errors = $this->env->errors();
        self::assertSame($expected, $response->status, trim($message . "\n" . $response->describe() . ($errors !== '' ? "\n--- site error log ---\n" . $errors : '')));
    }

    protected function assertError(int $status, string $messagePart, HttpResponse $response, string $message = ''): void
    {
        $this->assertStatus($status, $response, $message);
        self::assertStringContainsString($messagePart, (string)($response->json()['error'] ?? ''), $response->describe());
    }

    /** An admin form was accepted and the page shows this success message. */
    protected function assertSaved(string $notice, HttpResponse $response): void
    {
        $this->assertStatus(200, $response);
        self::assertFalse($response->isErrorFlash(), 'Expected success, got: ' . $response->flash());
        self::assertSame($notice, $response->flash());
    }

    /** An admin form was refused with a message containing this text. */
    protected function assertRejected(string $messagePart, HttpResponse $response): void
    {
        $this->assertStatus(200, $response);
        self::assertTrue($response->isErrorFlash(), 'Expected an error, got: ' . ($response->flash() ?: substr($response->body, 0, 300)));
        self::assertStringContainsString($messagePart, $response->flash());
    }

    /** @param list<mixed> $params */
    protected function value(string $sql, array $params = []): mixed
    {
        $stmt = $this->env->db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchColumn();
    }

    /** @param list<mixed> $params */
    protected function rowCount(string $table, string $where = '1=1', array $params = []): int
    {
        return (int)$this->value("SELECT COUNT(*) FROM {$table} WHERE {$where}", $params);
    }
}
