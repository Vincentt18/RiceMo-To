<?php
declare(strict_types=1);

/**
 * Admin → Owner dashboard: today's figures against yesterday, the 7-day revenue chart, cash riders
 * still hold and refunds to make by hand. The forecast and today's summary are ForecastService and
 * DailySummaryService.
 *
 * Revenue counts orders that are paid and not cancelled, by the day they were placed. Money comes
 * back as the database's decimal strings ("250.25"), for Money::display() and Money::toCents().
 */
final class DashboardService
{
    private const ACTIVE_STATUSES = "'pending','confirmed','preparing','ready','out_for_delivery'";
    private const REVENUE = "payment_status='paid' AND status<>'cancelled'";
    /** Completed cash-on-delivery orders whose rider has not handed the cash over yet (not ones paid at the counter). */
    private const UNREMITTED_COD = "FROM orders o JOIN delivery_proofs p ON p.order_id=o.id
        WHERE o.payment_method='cod' AND o.paid_via IS NULL AND o.status='completed' AND p.cod_remitted_at IS NULL";

    public function __construct(private PDO $pdo)
    {
    }

    /**
     * @return array{
     *   revenueToday: string, revenueYesterday: string,
     *   completedToday: int, completedYesterday: int,
     *   activeOrders: int,
     *   unremittedCod: string,
     *   revenueByDay: list<array{day: string, revenue: string}>,
     *   pendingRefunds: list<array<string, mixed>>,
     *   pendingRemittances: list<array<string, mixed>>
     * }
     *   revenueByDay: the last 7 days that had revenue, oldest first.
     *   pendingRefunds: paid online, then cancelled, and the automatic PayMongo refund didn't go through.
     *   pendingRemittances: the orders behind unremittedCod, with the rider's name, oldest first.
     */
    public function summary(): array
    {
        return [
            'revenueToday' => (string)$this->value('SELECT COALESCE(SUM(total),0) FROM orders WHERE DATE(created_at)=CURDATE() AND ' . self::REVENUE),
            'revenueYesterday' => (string)$this->value('SELECT COALESCE(SUM(total),0) FROM orders WHERE DATE(created_at)=DATE_SUB(CURDATE(),INTERVAL 1 DAY) AND ' . self::REVENUE),
            'completedToday' => (int)$this->value("SELECT COUNT(*) FROM orders WHERE status='completed' AND DATE(completed_at)=CURDATE()"),
            'completedYesterday' => (int)$this->value("SELECT COUNT(*) FROM orders WHERE status='completed' AND DATE(completed_at)=DATE_SUB(CURDATE(),INTERVAL 1 DAY)"),
            'activeOrders' => (int)$this->value('SELECT COUNT(*) FROM orders WHERE status IN (' . self::ACTIVE_STATUSES . ')'),
            'unremittedCod' => (string)$this->value('SELECT COALESCE(SUM(o.total),0) ' . self::UNREMITTED_COD),
            'revenueByDay' => $this->pdo->query('SELECT DATE(created_at) day,COALESCE(SUM(total),0) revenue FROM orders
                WHERE created_at>=DATE_SUB(CURDATE(),INTERVAL 6 DAY) AND ' . self::REVENUE . '
                GROUP BY DATE(created_at) ORDER BY day')->fetchAll(),
            'pendingRefunds' => $this->pdo->query("SELECT id,order_number,total,customer_name,cancelled_at FROM orders
                WHERE payment_method='online' AND payment_status='paid' AND status='cancelled' ORDER BY cancelled_at")->fetchAll(),
            'pendingRemittances' => $this->pdo->query("SELECT o.id,o.order_number,o.total,o.completed_at,r.name AS rider_name
                FROM orders o JOIN delivery_proofs p ON p.order_id=o.id JOIN users r ON r.id=p.rider_id
                WHERE o.payment_method='cod' AND o.paid_via IS NULL AND o.status='completed' AND p.cod_remitted_at IS NULL
                ORDER BY o.completed_at")->fetchAll(),
        ];
    }

    private function value(string $sql): mixed
    {
        return $this->pdo->query($sql)->fetchColumn();
    }
}
