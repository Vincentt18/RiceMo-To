<?php
declare(strict_types=1);
require_once __DIR__ . '/../../src/includes/bootstrap.php';
$user = require_role(['admin']);
$pdo = db();
$today = $pdo->query("SELECT COALESCE(SUM(total),0) FROM orders WHERE DATE(created_at)=CURDATE() AND payment_status='paid' AND status<>'cancelled'")->fetchColumn();
$active = $pdo->query("SELECT COUNT(*) FROM orders WHERE status IN ('pending','confirmed','preparing','ready','out_for_delivery')")->fetchColumn();
$completedToday = $pdo->query("SELECT COUNT(*) FROM orders WHERE status='completed' AND DATE(completed_at)=CURDATE()")->fetchColumn();
$yesterdayRevenue = $pdo->query("SELECT COALESCE(SUM(total),0) FROM orders WHERE DATE(created_at)=DATE_SUB(CURDATE(),INTERVAL 1 DAY) AND payment_status='paid' AND status<>'cancelled'")->fetchColumn();
$completedYesterday = $pdo->query("SELECT COUNT(*) FROM orders WHERE status='completed' AND DATE(completed_at)=DATE_SUB(CURDATE(),INTERVAL 1 DAY)")->fetchColumn();
$cod = $pdo->query("SELECT COALESCE(SUM(o.total),0) FROM orders o JOIN delivery_proofs p ON p.order_id=o.id WHERE o.payment_method='cod' AND o.status='completed' AND p.cod_remitted_at IS NULL")->fetchColumn();
$revenue = $pdo->query("SELECT DATE(created_at) day,COALESCE(SUM(total),0) revenue FROM orders WHERE created_at>=DATE_SUB(CURDATE(),INTERVAL 6 DAY) AND payment_status='paid' AND status<>'cancelled' GROUP BY DATE(created_at) ORDER BY day")->fetchAll();
// Paid online, then cancelled, and the automatic PayMongo refund didn't go through.
$pendingRefunds = $pdo->query("SELECT id,order_number,total,customer_name,cancelled_at FROM orders WHERE payment_method='online' AND payment_status='paid' AND status='cancelled' ORDER BY cancelled_at")->fetchAll();
$pendingRemittances = $pdo->query("SELECT o.id,o.order_number,o.total,o.completed_at,r.name AS rider_name FROM orders o JOIN delivery_proofs p ON p.order_id=o.id JOIN users r ON r.id=p.rider_id WHERE o.payment_method='cod' AND o.status='completed' AND p.cod_remitted_at IS NULL ORDER BY o.completed_at")->fetchAll();
$forecastWindow = filter_var($_GET['window'] ?? 7,FILTER_VALIDATE_INT);
if(!in_array($forecastWindow,[7,14],true))$forecastWindow=7;
$forecast = (new ForecastService($pdo))->forecast($forecastWindow);
$forecastByIngredient = [];
$forecastMax = 0.0;
foreach ($forecast as $line) {
    $forecastByIngredient[$line['name']][$line['day_of_week']] = $line;
    $forecastMax = max($forecastMax, (float)$line['average_per_day']);
}
$forecastDays = ['Mon'=>'Monday','Tue'=>'Tuesday','Wed'=>'Wednesday','Thu'=>'Thursday','Fri'=>'Friday','Sat'=>'Saturday','Sun'=>'Sunday'];
$todayCents = Money::toCents((string)$today);
$revenueDeltaCents = $todayCents - Money::toCents((string)$yesterdayRevenue);
$completedDelta = (int)$completedToday - (int)$completedYesterday;
$hour = (int)date('G');
$greeting = $hour >= 5 && $hour < 12 ? 'Good morning' : ($hour >= 12 && $hour < 18 ? 'Good afternoon' : 'Good evening');
// Today's summary: sales, who's on shift, low stock and late orders.
$daily = (new DailySummaryService($pdo))->today(new DateTimeImmutable('today'));
$statusNames = ['pending' => 'New', 'confirmed' => 'Confirmed', 'preparing' => 'Preparing', 'ready' => 'Ready'];
$typeNames = ['delivery' => 'Delivery', 'takeout' => 'Pickup', 'dine_in' => 'Dine-in'];
$pageTitle = 'Owner dashboard — Rice Mo’To';
$adminUser = $user;
$adminActivePage = 'dashboard';
$adminPageEyebrow = 'Owner dashboard';
$adminPageTitle = $greeting . ', ' . $user['name'] . '.';
$adminPageDescription = 'A clear view of today’s orders, stock, and store performance.';
require __DIR__ . '/../../src/includes/admin-layout-start.php';
?>
<main>
  <section class="admin-kpi-grid dashboard-kpis" aria-label="Today at a glance">
    <article class="kpi-card"><span>Revenue today</span><strong>₱<?= Money::display((string)$today) ?></strong><small class="admin-kpi-delta <?= $revenueDeltaCents > 0 ? 'is-up' : ($revenueDeltaCents < 0 ? 'is-down' : 'is-flat') ?>"><?= $revenueDeltaCents > 0 ? '↑' : ($revenueDeltaCents < 0 ? '↓' : '→') ?> ₱<?= Money::displayCents(abs($revenueDeltaCents)) ?> vs yesterday</small></article>
    <article class="kpi-card"><span>Active orders</span><strong><?= (int)$active ?></strong><small class="admin-kpi-delta is-flat">— vs yesterday · no historical snapshot</small></article>
    <article class="kpi-card"><span>Completed today</span><strong><?= (int)$completedToday ?></strong><small class="admin-kpi-delta <?= $completedDelta > 0 ? 'is-up' : ($completedDelta < 0 ? 'is-down' : 'is-flat') ?>"><?= $completedDelta > 0 ? '↑' : ($completedDelta < 0 ? '↓' : '→') ?> <?= abs($completedDelta) ?> vs yesterday</small></article>
  </section>

  <section class="admin-panel daily-summary" aria-labelledby="daily-summary-title">
    <div class="admin-panel-heading">
      <div><h2 id="daily-summary-title">Today’s summary</h2><p><?= h(date('l, M j')) ?> · as of <?= h(date('g:i A')) ?></p></div>
      <a class="admin-panel-link" href="/admin/reports.php?range=today">Today’s full report <span aria-hidden="true">→</span></a>
    </div>
    <div class="daily-summary-grid">
      <?php $sales = $daily['sales']; ?>
      <article class="daily-card" aria-labelledby="daily-sales-title">
        <h3 id="daily-sales-title">Sales</h3>
        <?php if (!empty($sales['error'])): ?>
          <p class="daily-muted">Couldn’t load sales. Refresh to try again.</p>
        <?php else: ?>
          <p class="daily-big">₱<?= h(Money::displayCents($sales['summary']['net'])) ?></p>
          <p><?= (int)$sales['summary']['orders'] ?> paid <?= (int)$sales['summary']['orders'] === 1 ? 'order' : 'orders' ?><?php if ($sales['summary']['orders'] > 0): ?> · average ₱<?= h(Money::displayCents($sales['summary']['average'])) ?><?php endif; ?></p>
          <?php if ($sales['top']): ?><p>Best seller: <b><?= h($sales['top']['name']) ?></b> (<?= (int)$sales['top']['quantity'] ?> sold)</p><?php endif; ?>
          <?php if ($sales['rating']): ?><p>Customer rating: <b><span aria-hidden="true">★</span> <?= h(number_format($sales['rating']['average'], 1)) ?></b> from <?= (int)$sales['rating']['count'] ?> <?= $sales['rating']['count'] === 1 ? 'rating' : 'ratings' ?></p><?php endif; ?>
          <?php if ($sales['summary']['orders'] === 0): ?><p class="daily-muted">No paid orders yet today.</p><?php endif; ?>
        <?php endif; ?>
      </article>

      <?php $shift = $daily['on_shift']; ?>
      <article class="daily-card" aria-labelledby="daily-shift-title">
        <h3 id="daily-shift-title">On shift now <?php if (empty($shift['error'])): ?><span class="daily-count"><?= (int)$shift['count'] ?></span><?php endif; ?></h3>
        <?php if (!empty($shift['error'])): ?>
          <p class="daily-muted">Couldn’t load shifts. If you just updated the site, run the installer.</p>
        <?php elseif (!$shift['people']): ?>
          <p class="daily-muted">Nobody is timed in.</p>
        <?php else: ?>
          <ul class="daily-list">
            <?php foreach ($shift['people'] as $person): ?>
              <li><b><?= h($person['name']) ?></b> <span><?= h(ucfirst($person['role'])) ?> · since <?= h((new DateTimeImmutable((string)$person['since']))->format('g:i A')) ?><?= ShiftService::isLong($person['open_seconds']) ? ' · forgot to time out?' : '' ?></span></li>
            <?php endforeach; ?>
          </ul>
          <?php if ($shift['count'] > count($shift['people'])): ?><p class="daily-muted">and <?= $shift['count'] - count($shift['people']) ?> more</p><?php endif; ?>
        <?php endif; ?>
        <a class="daily-link" href="/admin/staff.php">Staff page →</a>
      </article>

      <?php $stock = $daily['low_stock']; ?>
      <article class="daily-card<?= empty($stock['error']) && $stock['count'] > 0 ? ' is-attention' : '' ?>" aria-labelledby="daily-stock-title">
        <h3 id="daily-stock-title">Low stock <?php if (empty($stock['error'])): ?><span class="daily-count"><?= (int)$stock['count'] ?></span><?php endif; ?></h3>
        <?php if (!empty($stock['error'])): ?>
          <p class="daily-muted">Couldn’t load stock. Refresh to try again.</p>
        <?php elseif (!$stock['items']): ?>
          <p class="daily-muted">Everything is above its alert level.</p>
        <?php else: ?>
          <ul class="daily-list">
            <?php foreach ($stock['items'] as $item): ?>
              <li><b><?= h($item['name']) ?></b> <span><?= h(DailySummaryService::stockText((float)$item['quantity'], (float)$item['low_stock_threshold'], (string)$item['unit'])) ?></span></li>
            <?php endforeach; ?>
          </ul>
          <?php if ($stock['count'] > count($stock['items'])): ?><p class="daily-muted">and <?= $stock['count'] - count($stock['items']) ?> more</p><?php endif; ?>
        <?php endif; ?>
        <a class="daily-link" href="/admin/inventory.php">Inventory →</a>
      </article>

      <?php $late = $daily['late']; ?>
      <article class="daily-card<?= empty($late['error']) && $late['count'] > 0 ? ' is-urgent' : '' ?>" aria-labelledby="daily-late-title">
        <h3 id="daily-late-title">Late orders <?php if (empty($late['error'])): ?><span class="daily-count"><?= (int)$late['count'] ?></span><?php endif; ?></h3>
        <?php if (!empty($late['error'])): ?>
          <p class="daily-muted">Couldn’t load orders. Refresh to try again.</p>
        <?php elseif (!$late['orders']): ?>
          <p class="daily-muted">No order is <?= DailySummaryService::LATE_MINUTES ?>+ minutes old without being sent out.</p>
        <?php else: ?>
          <ul class="daily-list">
            <?php foreach ($late['orders'] as $order): ?>
              <li><b><?= h($order['order_number']) ?></b> <span><?= h(($statusNames[$order['status']] ?? ucfirst((string)$order['status'])) . ' · ' . ($typeNames[$order['order_type']] ?? '') . ' · ' . ShiftService::formatDuration((int)$order['minutes'] * 60) . ' since ordered') ?></span></li>
            <?php endforeach; ?>
          </ul>
          <?php if ($late['count'] > count($late['orders'])): ?><p class="daily-muted">and <?= $late['count'] - count($late['orders']) ?> more</p><?php endif; ?>
        <?php endif; ?>
        <a class="daily-link" href="/staff/kitchen-board.php">Kitchen board →</a>
      </article>
    </div>
  </section>

  <section class="admin-dashboard-grid">
    <article class="admin-panel">
      <div class="admin-panel-heading">
        <div><h2>Revenue pulse</h2><p>Paid orders · last 7 days</p></div>
        <a class="admin-panel-link" href="/staff/kitchen-board.php">View orders <span aria-hidden="true">→</span></a>
      </div>
      <div class="admin-chart-wrap">
        <?php if (!$revenue): ?>
          <div class="admin-empty-state"><div><strong>No orders yet today</strong>Revenue will appear here once orders are placed.</div></div>
        <?php else: ?>
          <canvas id="revenue-chart" aria-label="Revenue chart for the last seven days" role="img"></canvas>
        <?php endif; ?>
      </div>
    </article>
    <article class="admin-panel">
      <div class="admin-panel-heading">
        <div><h2>Ingredient demand</h2><p><?= (int)$forecastWindow ?>-day weekday averages</p></div>
      </div>
      <?php if (!$forecastByIngredient): ?>
        <div class="admin-empty-state"><div><strong>No forecast available</strong>Add ingredients and recipe quantities to build a demand forecast.</div></div>
      <?php else: ?>
        <div class="admin-heatmap">
          <table class="admin-heatmap-table" aria-label="Ingredient demand by weekday">
            <thead><tr><th scope="col">Ingredient</th><?php foreach ($forecastDays as $shortDay => $day): ?><th scope="col"><?= h($shortDay) ?></th><?php endforeach; ?></tr></thead>
            <tbody>
              <?php foreach (array_slice($forecastByIngredient, 0, 5, true) as $ingredientName => $days): ?>
                <tr><td><?= h($ingredientName) ?></td>
                  <?php foreach ($forecastDays as $day): $amount = (float)($days[$day]['average_per_day'] ?? 0); $intensity = $forecastMax > 0 ? (int)round(8 + ($amount / $forecastMax) * 28) : 6; ?>
                    <td><span class="admin-heat-cell" style="--heat-intensity: <?= $intensity ?>%" title="<?= h(number_format($amount, 2) . ' ' . ($days[$day]['unit'] ?? '')) ?>"><?= number_format($amount, 1) ?></span></td>
                  <?php endforeach; ?>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
        <details class="admin-details">
          <summary>View details</summary>
          <form class="mt-3" aria-label="Forecast range">
            <label for="forecast-window" class="mr-2 text-sm font-semibold">Forecast window</label>
            <select id="forecast-window" name="window">
              <option value="7" <?= $forecastWindow===7?'selected':'' ?>>7 days</option>
              <option value="14" <?= $forecastWindow===14?'selected':'' ?>>14 days</option>
            </select>
          </form>
          <div class="mt-3 max-h-72 overflow-auto">
            <table class="admin-forecast-table"><thead><tr><th scope="col">Ingredient</th><th scope="col">Weekday</th><th scope="col">Forecast / day</th></tr></thead><tbody>
              <?php foreach ($forecast as $line): ?><tr><td><?= h($line['name']) ?></td><td><?= h($line['day_of_week']) ?></td><td><?= number_format((float)$line['average_per_day'],2) ?> <?= h($line['unit']) ?></td></tr><?php endforeach; ?>
            </tbody></table>
          </div>
        </details>
      <?php endif; ?>
    </article>
  </section>

  <section class="admin-panel admin-cod-panel" id="cod-remittance">
    <div class="admin-panel-heading">
      <div><h2>COD awaiting remittance</h2><p>Cash collected by riders, pending handoff to the store.</p></div>
      <strong>₱<?= Money::display((string)$cod) ?></strong>
    </div>
    <?php if (!$pendingRemittances): ?>
      <div class="admin-empty-state mt-4"><div><strong>All caught up</strong>No COD remittances are waiting for confirmation.</div></div>
    <?php else: ?>
      <div class="mt-4 divide-y">
        <?php foreach($pendingRemittances as $remittance): ?>
          <div class="flex flex-wrap items-center justify-between gap-3 py-3">
            <span class="text-sm"><b><?= h($remittance['order_number']) ?></b> · Rider <?= h($remittance['rider_name']) ?> · ₱<?= Money::display((string)$remittance['total']) ?> · <a class="font-bold text-amber-800 underline" href="/admin/delivery-proof.php?order_id=<?= (int)$remittance['id'] ?>" target="_blank" rel="noopener">View proof</a></span>
            <button class="primary-button !py-2 text-sm" data-remit="<?= (int)$remittance['id'] ?>">Confirm remittance</button>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
    <p class="mt-2 text-sm" role="status" data-remit-message></p>
  </section>

  <?php if ($pendingRefunds): ?>
  <section class="admin-panel admin-cod-panel" id="online-refunds">
    <div class="admin-panel-heading">
      <div><h2>Online refunds to finish</h2><p>These orders were paid online and then cancelled, but the automatic refund didn’t go through.</p></div>
    </div>
    <div class="mt-4 divide-y">
      <?php foreach ($pendingRefunds as $refund): ?>
        <div class="flex flex-wrap items-center justify-between gap-3 py-3">
          <span class="text-sm"><b><?= h($refund['order_number']) ?></b> · <?= h($refund['customer_name']) ?> · ₱<?= Money::display((string)$refund['total']) ?></span>
          <span class="flex flex-wrap gap-2">
            <button class="primary-button !py-2 text-sm" data-refund="<?= (int)$refund['id'] ?>" data-refund-action="retry">Try refund again</button>
            <button class="secondary-button !py-2 text-sm" data-refund="<?= (int)$refund['id'] ?>" data-refund-action="mark">I refunded it in PayMongo</button>
          </span>
        </div>
      <?php endforeach; ?>
    </div>
    <p class="mt-2 text-sm" role="status" data-refund-message></p>
  </section>
  <?php endif; ?>
</main>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
<script nonce="<?= h(csp_nonce()) ?>">window.RiceMotoRevenue=<?= json_encode($revenue, JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>;</script>
<script nonce="<?= h(csp_nonce()) ?>">window.RiceMotoDashboard={csrf:<?= json_encode(csrf_token()) ?>};</script><script src="<?= h(asset_url('/assets/js/dashboard.js')) ?>"></script>
<?php require __DIR__ . '/../../src/includes/admin-layout-end.php'; ?>
