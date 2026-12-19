<?php
declare(strict_types=1);

/**
 * Admin → Reports: the charts' data, "When are you busy?" (ReportService::peakHours) and
 * "Estimated profit per dish" (ReportService::dishProfit).
 */
final class ReportChartsTest extends ApiTestCase
{
    private const PAGE = '/admin/reports.php?range=today';

    public function testBusyHoursCountPaidOrdersByWeekdayAndHour(): void
    {
        $staff = $this->signedIn('staff');
        $cash = ['pos_cash' => true, 'cash_received' => '1000'];
        $noon = $this->placedOrder($staff, [['tapsilog-supreme', 1]], $cash);
        $alsoNoon = $this->placedOrder($staff, [['iced-tea', 1]], $cash);
        $one = $this->placedOrder($staff, [['iced-tea', 1]], $cash);
        $cancelled = $this->placedOrder($staff, [['iced-tea', 1]], $cash);
        $unpaid = $this->placedOrder($this->signedIn('customer'), [['iced-tea', 1]]);
        foreach ([[$noon, '12:05'], [$alsoNoon, '12:50'], [$one, '13:30'], [$cancelled, '12:10'], [$unpaid, '12:20']] as [$order, $time]) {
            $this->env->db->prepare("UPDATE orders SET created_at=CONCAT(CURDATE(), ' ', ?) WHERE id=?")->execute([$time, $order['id']]);
        }
        $this->env->db->prepare("UPDATE orders SET status='cancelled' WHERE id=?")->execute([$cancelled['id']]);

        $peak = (new ReportService($this->env->db))->peakHours(ReportPeriod::fromRequest(['range' => 'today'], new DateTimeImmutable('today')));
        self::assertSame(['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'], $peak['days']);
        self::assertSame([12, 13], $peak['hours'], 'From the first to the last busy hour');
        $today = (int)(new DateTimeImmutable('today'))->format('N') - 1;
        self::assertSame([2, 1], $peak['orders'][$today], 'Cancelled and unpaid orders are not counted');
        self::assertSame(2, $peak['max']);
        self::assertSame(0, array_sum(array_merge(...array_values(array_diff_key($peak['orders'], [$today => true])))));

        $page = $this->signedIn('admin')->get(self::PAGE)->body;
        self::assertStringContainsString('When are you busy?', $page);
        self::assertMatchesRegularExpression('/Busiest: <strong>\w{3} 12 PM–1 PM<\/strong> \(2 orders\)/', $page);
        self::assertStringContainsString('class="is-hot"', $page);
    }

    public function testProfitPerDishFromIngredientCosts(): void
    {
        $staff = $this->signedIn('staff');
        $this->placedOrder($staff, [['tapsilog-supreme', 2], ['chicken-inasal', 1]], ['pos_cash' => true, 'cash_received' => '1000']);
        $admin = $this->signedIn('admin');
        self::assertStringContainsString('No food costs yet', $admin->get(self::PAGE)->body);

        // Tapsilog: 250 g rice × 0.055 + 130 g beef × 0.45 + 1 egg × 8 + 1 pack × 6 = ₱86.25 of ₱189.
        foreach (['Rice' => 0.055, 'Beef' => 0.45, 'Egg' => 8, 'Packaging' => 6] as $name => $cost) {
            $this->env->db->prepare('UPDATE ingredients SET cost_per_unit=? WHERE name=?')->execute([$cost, $name]);
        }
        $reports = new ReportService($this->env->db);
        $profit = $reports->dishProfit($reports->items(ReportPeriod::fromRequest(['range' => 'today'], new DateTimeImmutable('today'))));
        self::assertCount(1, $profit['dishes']);
        $dish = $profit['dishes'][0];
        self::assertSame(['Tapsilog Supreme', 2, 18900, 8625, 20550], [$dish['name'], $dish['quantity'], $dish['price'], $dish['food_cost'], $dish['profit']]);
        self::assertEqualsWithDelta(0.5437, $dish['margin'], 0.0001);
        self::assertSame(['Chicken Inasal Bowl'], $profit['missing'], 'Chicken has no cost yet');

        $page = $admin->get(self::PAGE)->body;
        self::assertStringContainsString('Estimated profit per dish', $page);
        self::assertStringContainsString('₱205.50', $page);
        self::assertStringContainsString('54% margin', $page);
        self::assertStringContainsString('Not shown (an ingredient has no cost yet): Chicken Inasal Bowl.', $page);
    }

    public function testChartDataMatchesTheReport(): void
    {
        $staff = $this->signedIn('staff');
        $this->placedOrder($staff, [['tapsilog-supreme', 1]], ['pos_cash' => true, 'cash_received' => '1000', 'order_type' => 'dine_in']);
        $this->placedOrder($staff, [['iced-tea', 2]], ['pos_cash' => true, 'pos_payment' => 'gcash']);

        $page = $this->signedIn('admin')->get(self::PAGE)->body;
        self::assertSame(1, preg_match('/window\.RiceMotoReportCharts=(\{.*?\});<\/script>/', $page, $match));
        $charts = json_decode($match[1], true);
        self::assertSame([287], array_map('intval', $charts['trend']['net']), '189 + 2 × 49');
        self::assertSame([2], $charts['trend']['orders']);
        self::assertSame(['Iced Tea', 'Tapsilog Supreme'], array_column($charts['items'], 'label'), 'By quantity sold');
        self::assertSame(['Pickup', 'Dine-in'], array_column($charts['type'], 'label'), 'Only order types with sales, in the report order');
        self::assertSame(['Cash', 'GCash at the counter'], array_column($charts['payment'], 'label'));
        self::assertStringContainsString('data-report-chart="trend"', $page);
        self::assertStringContainsString('Show figures by day', $page);
        self::assertStringContainsString('/assets/vendor/chartjs/chart.umd.js', $page);
    }
}
