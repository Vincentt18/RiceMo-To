<?php
declare(strict_types=1);

/**
 * Admin → Owner dashboard (/admin/dashboard.php): the figures at the top, cash riders still hold,
 * refunds to make by hand and the 7-day revenue chart.
 */
final class AdminDashboardTest extends ApiTestCase
{
    private const PAGE = '/admin/dashboard.php';

    public function testShowsTodaysFigures(): void
    {
        $admin = $this->signedIn('admin');
        $rider = $this->createUser('rider', ['name' => 'Rico Rider']);
        // Paid and counted today.
        $this->insertOrder('RM-PAID-1', ['payment_status' => 'paid', 'total' => '150.25']);
        $this->insertOrder('RM-PAID-2', ['payment_status' => 'paid', 'total' => '100.00', 'status' => 'completed', 'completed_at' => $this->sql('NOW()')]);
        // Not counted as revenue: unpaid, or paid then cancelled (a refund the owner still has to make).
        $this->insertOrder('RM-UNPAID', ['total' => '999.00']);
        $this->insertOrder('RM-REFUND', ['payment_method' => 'online', 'payment_status' => 'paid', 'status' => 'cancelled', 'total' => '320.00', 'customer_name' => 'Refund Rhea', 'cancelled_at' => $this->sql('NOW()')]);
        // Yesterday.
        $this->insertOrder('RM-YDAY', ['payment_status' => 'paid', 'total' => '50.00', 'status' => 'completed', 'created_at' => $this->sql('NOW() - INTERVAL 1 DAY'), 'completed_at' => $this->sql('NOW() - INTERVAL 1 DAY')]);
        $this->insertOrder('RM-YDAY-2', ['status' => 'completed', 'total' => '10.00', 'created_at' => $this->sql('NOW() - INTERVAL 1 DAY'), 'completed_at' => $this->sql('NOW() - INTERVAL 1 DAY')]);
        // Cash on delivery a rider has not handed over yet, and one already handed over.
        $cod = $this->insertOrder('RM-COD', ['status' => 'completed', 'total' => '210.50', 'completed_at' => $this->sql('NOW()')]);
        $this->env->db->prepare("INSERT INTO delivery_proofs (order_id,rider_id,image_path) VALUES (?,?,'proof.jpg')")->execute([$cod, $rider['id']]);
        $remitted = $this->insertOrder('RM-COD-DONE', ['status' => 'completed', 'total' => '80.00', 'completed_at' => $this->sql('NOW()')]);
        $this->env->db->prepare("INSERT INTO delivery_proofs (order_id,rider_id,image_path,cod_remitted_at) VALUES (?,?,'proof2.jpg',NOW())")->execute([$remitted, $rider['id']]);

        $response = $admin->get(self::PAGE);
        $this->assertStatus(200, $response);
        $body = $response->body;

        self::assertSame('₱250.25', $this->kpi($body, 'Revenue today'));
        self::assertStringContainsString('↑ ₱200.25 vs yesterday', $body);
        self::assertSame('2', $this->kpi($body, 'Active orders'), 'RM-PAID-1 and RM-UNPAID are still open');
        self::assertSame('3', $this->kpi($body, 'Completed today'));
        self::assertStringContainsString('↑ 1 vs yesterday', $body);
        self::assertStringContainsString('₱210.50', $body, 'Cash a rider still holds');
        self::assertStringContainsString('RM-COD', $body);
        self::assertStringContainsString('Rico Rider', $body);
        self::assertStringNotContainsString('RM-COD-DONE', $body);
        self::assertStringContainsString('RM-REFUND', $body);
        self::assertStringContainsString('Refund Rhea', $body);

        self::assertMatchesRegularExpression('/window\.RiceMotoRevenue=(\[.*?\]);/', $body);
        preg_match('/window\.RiceMotoRevenue=(\[.*?\]);/', $body, $match);
        $revenue = json_decode(html_entity_decode($match[1]), true);
        self::assertSame(['50.00', '250.25'], array_column($revenue, 'revenue'), 'Paid, not cancelled, per day');
    }

    public function testShowsAnEmptyStore(): void
    {
        $response = $this->signedIn('admin')->get(self::PAGE);
        $this->assertStatus(200, $response);
        self::assertSame('₱0.00', $this->kpi($response->body, 'Revenue today'));
        self::assertSame('0', $this->kpi($response->body, 'Active orders'));
        self::assertSame('0', $this->kpi($response->body, 'Completed today'));
    }

    public function testOnlyAdminsCanSeeIt(): void
    {
        foreach (['staff', 'rider', 'customer'] as $role) {
            self::assertStringNotContainsString('Revenue today', $this->signedIn($role)->get(self::PAGE)->body, $role);
        }
    }

    /** @var array<string, string> SQL expressions to use as-is, by placeholder */
    private array $sqlValues = [];

    private function sql(string $expression): string
    {
        $key = '__sql_' . count($this->sqlValues);
        $this->sqlValues[$key] = $expression;
        return $key;
    }

    /** @param array<string, string> $columns */
    private function insertOrder(string $number, array $columns = []): int
    {
        $columns += ['order_type' => 'takeout', 'status' => 'pending', 'payment_method' => 'cod', 'payment_status' => 'unpaid', 'total' => '100.00', 'customer_name' => 'Juan Dela Cruz'];
        $columns += ['order_number' => $number, 'subtotal' => $columns['total'], 'customer_phone' => self::PHONE];
        $names = [];
        $values = [];
        $params = [];
        foreach ($columns as $name => $value) {
            $names[] = $name;
            if (isset($this->sqlValues[$value])) {
                $values[] = $this->sqlValues[$value];
            } else {
                $values[] = '?';
                $params[] = $value;
            }
        }
        $this->env->db->prepare('INSERT INTO orders (' . implode(',', $names) . ') VALUES (' . implode(',', $values) . ')')->execute($params);
        return (int)$this->env->db->lastInsertId();
    }

    /** The big number on the dashboard card with this label. */
    private function kpi(string $body, string $label): string
    {
        self::assertMatchesRegularExpression('/<span>' . preg_quote($label, '/') . '<\/span><strong>(.*?)<\/strong>/', $body);
        preg_match('/<span>' . preg_quote($label, '/') . '<\/span><strong>(.*?)<\/strong>/', $body, $match);
        return html_entity_decode($match[1]);
    }
}
