<?php
declare(strict_types=1);
require_once __DIR__ . '/../../src/includes/bootstrap.php';

$user = require_role(['admin']);
$pdo = db();
$reports = new ReportService($pdo);
$period = ReportPeriod::fromRequest($_GET, new DateTimeImmutable('today'));
$previous = $period->previous();
$loadRatings = static function (ReportPeriod $p) use ($pdo): ?array {
    try {
        return (new OrderRatingService($pdo))->report($p);
    } catch (PDOException $e) {
        if ($e->getCode() === '42S02') return null; // ratings table not added yet (run the installer)
        throw $e;
    }
};

// ---------- CSV exports (Excel opens these directly) ----------
$export = is_string($_GET['export'] ?? null) ? $_GET['export'] : '';
if (in_array($export, ['summary', 'items', 'orders'], true)) {
    try {
        $rows = [];
        if ($export === 'items') {
            $items = $reports->items($period);
            $itemTotal = array_sum(array_column($items, 'revenue'));
            $rows[] = ['Rank', 'Item', 'Category', 'Quantity sold', 'Orders', 'Revenue (PHP)', 'Share of item sales (%)'];
            foreach ($items as $index => $item) {
                $rows[] = [$index + 1, $item['name'], $item['category'], $item['quantity'], $item['orders'], Money::fromCents($item['revenue']),
                    $itemTotal > 0 ? number_format($item['revenue'] / $itemTotal * 100, 1, '.', '') : '0.0'];
            }
            $rows[] = [];
            $rows[] = ['Add-on', '', '', 'Quantity sold', '', 'Revenue (PHP)'];
            foreach ($reports->addons($period) as $addon) {
                $rows[] = [$addon['name'], '', '', $addon['quantity'], '', Money::fromCents($addon['revenue'])];
            }
        } elseif ($export === 'orders') {
            $rows[] = ['Order number', 'Date', 'Time', 'Order type', 'Payment', 'Status', 'Item sales (PHP)', 'Discount (PHP)', 'Delivery fee (PHP)', 'Total (PHP)', 'Promo code'];
            foreach ($reports->salesOrders($period) as $order) {
                $placed = new DateTimeImmutable((string)$order['created_at']);
                $rows[] = [$order['order_number'], $placed->format('Y-m-d'), $placed->format('H:i'),
                    ReportService::ORDER_TYPES[$order['order_type']] ?? $order['order_type'],
                    ReportService::PAYMENT_METHODS[$order['payment_method']] ?? $order['payment_method'],
                    ucwords(str_replace('_', ' ', (string)$order['status'])),
                    $order['subtotal'], $order['discount'], $order['delivery_fee'], $order['total'], $order['promo_code'] ?? ''];
            }
        } else {
            $summary = $reports->summary($period);
            $before = $reports->summary($previous);
            $outcome = $reports->cancellations($period);
            $rows[] = ["Rice Mo'To sales report"];
            $rows[] = ['Period', $period->label(), $period->from->format('Y-m-d'), $period->to->format('Y-m-d')];
            $rows[] = ['Compared with', $previous->label()];
            $rows[] = ['Generated', (new DateTimeImmutable())->format('Y-m-d H:i')];
            $rows[] = ['Sales rule', 'Paid orders that were not cancelled, by the day they were placed'];
            $rows[] = [];
            $rows[] = ['Measure', 'This period', 'Previous period'];
            foreach (['net' => 'Net sales (PHP)', 'items' => 'Item sales (PHP)', 'discounts' => 'Discounts (PHP)', 'delivery_fees' => 'Delivery fees (PHP)', 'average' => 'Average order (PHP)'] as $key => $label) {
                $rows[] = [$label, Money::fromCents($summary[$key]), Money::fromCents($before[$key])];
            }
            $rows[] = ['Orders', $summary['orders'], $before['orders']];
            foreach (['order_type' => 'Order type', 'payment_method' => 'Payment'] as $column => $heading) {
                $rows[] = [];
                $rows[] = [$heading, 'Orders', 'Net sales (PHP)'];
                foreach ($reports->breakdown($period, $column) as $line) {
                    $rows[] = [$line['label'], $line['orders'], Money::fromCents($line['net'])];
                }
            }
            $rows[] = [];
            $rows[] = ['Category', 'Quantity sold', 'Revenue (PHP)'];
            foreach (ReportService::categories($reports->items($period)) as $category) {
                $rows[] = [$category['name'], $category['quantity'], Money::fromCents($category['revenue'])];
            }
            $rows[] = [];
            $rows[] = ['Orders placed', $outcome['placed']];
            $rows[] = ['Cancelled', $outcome['cancelled']];
            $rows[] = ['Cancellation rate (%)', number_format($outcome['rate'] * 100, 1, '.', '')];
            $rows[] = ['Value of cancelled orders (PHP)', Money::fromCents($outcome['cancelled_value'])];
            $rows[] = ['Still open', $outcome['open']];
            $ratingReport = $loadRatings($period);
            if ($ratingReport !== null) {
                $rows[] = [];
                $rows[] = ['Customer ratings', $ratingReport['count']];
                $rows[] = ['Average rating (1-5)', $ratingReport['count'] ? number_format($ratingReport['average'], 2, '.', '') : ''];
                foreach ($ratingReport['distribution'] as $stars => $count) {
                    $rows[] = [$stars . ' ' . ($stars === 1 ? 'star' : 'stars'), $count];
                }
            }
        }
        AuditLog::record($pdo, (int)$user['id'], 'report_exported', 'report', null,
            ['type' => $export, 'from' => $period->from->format('Y-m-d'), 'to' => $period->to->format('Y-m-d')]);
    } catch (Throwable $e) {
        report_error($e);
        http_response_code(500);
        exit('The export could not be created. Please try again.');
    }
    $filename = sprintf('rice-moto-%s-%s-to-%s.csv', $export, $period->from->format('Y-m-d'), $period->to->format('Y-m-d'));
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Cache-Control: no-store');
    $out = fopen('php://output', 'wb');
    fwrite($out, "\xEF\xBB\xBF"); // lets Excel read ₱, ñ and other characters correctly
    foreach ($rows as $row) {
        fputcsv($out, array_map([ReportService::class, 'csvCell'], $row), ',', '"', '');
    }
    fclose($out);
    exit;
}

// ---------- Page data ----------
// Each part loads on its own, so one failing query doesn't blank the whole report,
// and the admin sees which part failed and why (this page is admin-only).
$loadError = '';
$loadFailures = [];
$section = static function (string $name, callable $load, mixed $fallback) use (&$loadFailures): mixed {
    try {
        return $load();
    } catch (Throwable $e) {
        report_error($e);
        $loadFailures[$name] = $e;
        return $fallback;
    }
};
$emptySummary = ['orders' => 0, 'items' => 0, 'discounts' => 0, 'delivery_fees' => 0, 'net' => 0, 'average' => 0];
$summary = $section('Sales totals', fn () => $reports->summary($period), $emptySummary);
$before = $section('Previous period', fn () => $reports->summary($previous), $emptySummary);
$daily = $section('Sales by day', fn () => $reports->daily($period), []);
$items = $section('Best sellers', fn () => $reports->items($period), []);
$categories = ReportService::categories($items);
$addons = $section('Add-ons', fn () => $reports->addons($period), []);
$unsold = $section('Items not sold', fn () => $reports->unsoldItems($period), []);
$byType = $section('Order types', fn () => $reports->breakdown($period, 'order_type'), []);
$byPayment = $section('Payment types', fn () => $reports->breakdown($period, 'payment_method'), []);
$outcome = $section('Cancellations', fn () => $reports->cancellations($period),
    ['placed' => 0, 'cancelled' => 0, 'cancelled_value' => 0, 'rate' => 0.0, 'open' => 0, 'completed_unpaid' => 0]);
$ratings = $section('Customer ratings', fn () => $loadRatings($period), null);
$ratingsBefore = $ratings !== null ? $section('Customer ratings', fn () => $loadRatings($previous), null) : null;
$peak = $section('Busy hours', fn () => $reports->peakHours($period), ['days' => [], 'hours' => [], 'orders' => [], 'max' => 0]);
$profit = $section('Profit per dish', fn () => $reports->dishProfit($items), ['dishes' => [], 'missing' => []]);
if ($loadFailures) {
    $needsUpgrade = false;
    foreach ($loadFailures as $failure) {
        if ($failure instanceof PDOException && in_array((string)$failure->getCode(), ['42S02', '42S22'], true)) $needsUpgrade = true;
    }
    $loadError = 'Some of this report could not be loaded: ' . implode(', ', array_keys($loadFailures)) . '. '
        . ($needsUpgrade
            ? 'The database is missing recent changes: open your installer and run it again (your data is kept).'
            : 'Please refresh the page. If it keeps happening, send the details below to your developer.');
}

// Long periods are shown by month instead of by day.
$trendByMonth = count($daily) > 62;
$trend = [];
foreach ($daily as $day) {
    $key = $trendByMonth ? $day['date']->format('Y-m') : $day['date']->format('Y-m-d');
    $trend[$key] ??= ['label' => $trendByMonth ? $day['date']->format('M Y') : $day['date']->format('D, M j'), 'orders' => 0, 'net' => 0];
    $trend[$key]['orders'] += $day['orders'];
    $trend[$key]['net'] += $day['net'];
}
$trendMax = max([1, ...array_column($trend, 'net')]);
$itemTotal = array_sum(array_column($items, 'revenue'));
$categoryTotal = array_sum(array_column($categories, 'revenue'));
$slowSellers = count($items) > 5 ? array_reverse(array_slice($items, -5)) : [];

$peso = static fn(int $cents): string => '₱' . Money::displayCents($cents);
$percent = static fn(float $value): string => number_format($value, $value > 0 && $value < 10 ? 1 : 0) . '%';
$share = static fn(int $part, int $whole): float => $whole > 0 ? $part / $whole * 100 : 0.0;
$delta = static function (int $current, int $previousValue, bool $money) use ($peso): array {
    if ($current === $previousValue) return ['is-flat', '→ Same as the previous period'];
    $change = ReportService::change($current, $previousValue);
    $difference = $money ? $peso(abs($current - $previousValue)) : (string)abs($current - $previousValue);
    if ($change === null) return ['is-up', '↑ ' . $difference . ' (none in the previous period)'];
    $arrow = $current > $previousValue ? '↑' : '↓';
    return [$current > $previousValue ? 'is-up' : 'is-down', sprintf('%s %s%% (%s) vs previous period', $arrow, number_format(abs($change), abs($change) < 10 ? 1 : 0), $difference)];
};
$exportUrl = static fn(string $type): string => '/admin/reports.php?' . http_build_query($period->query() + ['export' => $type]);

// Charts (assets/js/reports.js, Chart.js): the tables below each chart keep the exact numbers.
$pesos = static fn (int $cents): float => round($cents / 100, 2);
$chartRows = static fn (array $rows): array => array_values(array_map(static fn (array $row): array => ['label' => $row['label'], 'orders' => (int)$row['orders'], 'net' => $pesos($row['net'])], array_filter($rows, static fn (array $row): bool => $row['orders'] > 0)));
$charts = [
    'trend' => ['labels' => array_column(array_values($trend), 'label'), 'net' => array_map($pesos, array_column(array_values($trend), 'net')), 'orders' => array_column(array_values($trend), 'orders')],
    'items' => array_map(static fn (array $item): array => ['label' => $item['name'], 'quantity' => $item['quantity'], 'revenue' => $pesos($item['revenue'])], array_slice($items, 0, 10)),
    'categories' => array_map(static fn (array $category): array => ['label' => $category['name'], 'net' => $pesos($category['revenue'])], $categories),
    'type' => $chartRows($byType),
    'payment' => $chartRows($byPayment),
];
$bestDay = $trend ? array_reduce(array_values($trend), static fn (?array $best, array $row): array => $best === null || $row['net'] > $best['net'] ? $row : $best) : null;
$hourLabel = static fn (int $hour): string => ($hour % 12 ?: 12) . ($hour < 12 ? ' AM' : ' PM');
$busiest = null;
foreach ($peak['orders'] as $dayIndex => $hourCounts) {
    foreach ($hourCounts as $hourIndex => $count) {
        if ($count > 0 && ($busiest === null || $count > $busiest['orders'])) {
            $busiest = ['day' => $peak['days'][$dayIndex], 'hour' => $peak['hours'][$hourIndex], 'orders' => $count];
        }
    }
}
$profitMax = max([1, ...array_column($profit['dishes'], 'profit')]);

$pageTitle = 'Reports — Rice Mo’To';
$adminUser = $user;
$adminActivePage = 'reports';
$adminPageEyebrow = 'Reports';
$adminPageTitle = 'Sales reports';
$adminPageDescription = 'Sales, best sellers, and order breakdowns for any period. Export to Excel or print.';
require __DIR__ . '/../../src/includes/admin-layout-start.php';
?>
<main class="reports-page">
  <p class="reports-print-heading">Rice Mo’To sales report · <?= h($period->label()) ?> · printed <?= h((new DateTimeImmutable())->format('M j, Y g:i A')) ?></p>

  <form class="admin-panel reports-toolbar" method="get" action="/admin/reports.php" data-report-form>
    <label class="admin-filter-field">Period
      <select name="range" data-report-range>
        <?php foreach (ReportPeriod::PRESETS as $key => $label): ?>
          <option value="<?= h($key) ?>" <?= $period->preset === $key ? 'selected' : '' ?>><?= h($label) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <div class="reports-custom-dates" data-report-custom>
      <label class="admin-filter-field">From<input type="date" name="from" value="<?= h($period->from->format('Y-m-d')) ?>" max="<?= h((new DateTimeImmutable('today'))->format('Y-m-d')) ?>"></label>
      <label class="admin-filter-field">To<input type="date" name="to" value="<?= h($period->to->format('Y-m-d')) ?>" max="<?= h((new DateTimeImmutable('today'))->format('Y-m-d')) ?>"></label>
    </div>
    <button class="admin-outline-button" type="submit">Show report</button>
    <div class="reports-actions">
      <details class="reports-export">
        <summary class="admin-outline-button">Export to Excel (CSV)</summary>
        <div class="reports-export-menu">
          <a href="<?= h($exportUrl('summary')) ?>">Summary <small>totals, breakdowns, categories</small></a>
          <a href="<?= h($exportUrl('items')) ?>">Items sold <small>every menu item and add-on</small></a>
          <a href="<?= h($exportUrl('orders')) ?>">Orders <small>one row per sale</small></a>
        </div>
      </details>
      <button class="admin-outline-button" type="button" data-report-print>Print</button>
    </div>
  </form>

  <?php if ($period->error !== ''): ?><p class="admin-flash is-error" role="alert"><?= h($period->error) ?> Showing the last 7 days instead.</p><?php endif; ?>
  <?php if ($loadError !== ''): ?>
    <div class="admin-flash is-error" role="alert">
      <p><?= h($loadError) ?></p>
      <details>
        <summary>Technical details</summary>
        <ul>
          <?php foreach ($loadFailures as $name => $failure): ?>
            <li><strong><?= h($name) ?>:</strong> <?= h(get_class($failure) . ($failure->getCode() ? ' [' . $failure->getCode() . ']' : '') . ': ' . mb_substr($failure->getMessage(), 0, 300)) ?></li>
          <?php endforeach; ?>
        </ul>
      </details>
    </div>
  <?php endif; ?>

  <p class="reports-period"><strong><?= h($period->label()) ?></strong> · <?= $period->days() ?> <?= $period->days() === 1 ? 'day' : 'days' ?> · compared with <?= h($previous->label()) ?></p>

  <!-- 1. Sales summary -->
  <section class="admin-kpi-grid reports-kpis" aria-label="Sales summary">
    <?php foreach ([
        ['Net sales', $peso($summary['net']), $delta($summary['net'], $before['net'], true)],
        ['Orders', (string)$summary['orders'], $delta($summary['orders'], $before['orders'], false)],
        ['Average order', $peso($summary['average']), $delta($summary['average'], $before['average'], true)],
        ['Item sales', $peso($summary['items']), $delta($summary['items'], $before['items'], true)],
        ['Discounts given', $peso($summary['discounts']), $delta($summary['discounts'], $before['discounts'], true)],
        ['Delivery fees', $peso($summary['delivery_fees']), $delta($summary['delivery_fees'], $before['delivery_fees'], true)],
    ] as [$label, $value, [$class, $text]]): ?>
      <article class="kpi-card"><span><?= h($label) ?></span><strong><?= h($value) ?></strong><small class="admin-kpi-delta <?= h($class) ?>"><?= h($text) ?></small></article>
    <?php endforeach; ?>
  </section>
  <p class="reports-note">Net sales = item sales − discounts + delivery fees. Sales are paid orders that weren’t cancelled, counted on the day they were placed (the same rule as the dashboard). Cash orders count once they’re paid: delivered, or paid at the counter.</p>

  <section class="admin-panel reports-panel" aria-labelledby="trend-heading">
    <div class="admin-panel-heading"><div><h2 id="trend-heading">Sales by <?= $trendByMonth ? 'month' : 'day' ?></h2><p>Net sales and paid orders</p></div></div>
    <?php if ($summary['orders'] === 0): ?>
      <div class="admin-empty-state"><div><strong>No sales in this period</strong>Try a longer period, or check back after orders are paid.</div></div>
    <?php else: ?>
      <div class="reports-chart is-tall"><canvas data-report-chart="trend" role="img" aria-label="<?= h('Net sales (bars) and paid orders (line) by ' . ($trendByMonth ? 'month' : 'day') . ($bestDay ? '. Best: ' . $bestDay['label'] . ', ' . $peso($bestDay['net']) . ' from ' . $bestDay['orders'] . ' orders.' : '')) ?>"></canvas></div>
      <h3 class="reports-subheading">Average order value</h3>
      <div class="reports-chart is-short"><canvas data-report-chart="average" role="img" aria-label="<?= h('Average order value by ' . ($trendByMonth ? 'month' : 'day') . '. Overall ' . $peso((int)$summary['average']) . '.') ?>"></canvas></div>
      <details class="reports-figures" data-report-figures>
        <summary>Show figures by <?= $trendByMonth ? 'month' : 'day' ?></summary>
      <div class="admin-table-scroll"><table class="admin-table reports-table">
        <thead><tr><th scope="col"><?= $trendByMonth ? 'Month' : 'Day' ?></th><th scope="col" class="is-number">Orders</th><th scope="col" class="is-number">Net sales</th><th scope="col" class="reports-bar-col"><span class="sr-only">Share of the best <?= $trendByMonth ? 'month' : 'day' ?></span></th></tr></thead>
        <tbody>
          <?php foreach ($trend as $row): ?>
            <tr><td class="reports-nowrap"><?= h($row['label']) ?></td><td class="is-number"><?= (int)$row['orders'] ?></td><td class="is-number"><?= h($peso($row['net'])) ?></td><td class="reports-bar-col"><span class="reports-bar" style="width: <?= number_format($row['net'] / $trendMax * 100, 1, '.', '') ?>%"></span></td></tr>
          <?php endforeach; ?>
        </tbody>
      </table></div>
      </details>
    <?php endif; ?>
  </section>

  <!-- 2. Best and slow sellers -->
  <section class="admin-panel reports-panel" aria-labelledby="items-heading">
    <div class="admin-panel-heading"><div><h2 id="items-heading">Best sellers</h2><p>Menu items by quantity sold. Revenue includes the item’s add-ons.</p></div></div>
    <?php if (!$items): ?>
      <div class="admin-empty-state"><div><strong>No items sold in this period</strong>Best sellers will appear once orders are paid.</div></div>
    <?php else: ?>
      <div class="reports-chart is-bars" style="--bars: <?= min(10, count($items)) ?>"><canvas data-report-chart="items" role="img" aria-label="<?= h('Top ' . min(10, count($items)) . ' menu items by quantity sold. Best seller: ' . $items[0]['name'] . ', ' . $items[0]['quantity'] . ' sold.') ?>"></canvas></div>
      <div class="admin-table-scroll"><table class="admin-table reports-table">
        <thead><tr><th scope="col" class="is-number">#</th><th scope="col">Item</th><th scope="col">Category</th><th scope="col" class="is-number">Sold</th><th scope="col" class="is-number">Revenue</th><th scope="col" class="is-number">Share</th></tr></thead>
        <tbody>
          <?php foreach ($items as $index => $item): ?>
            <tr<?= $index >= 10 ? ' class="reports-extra-row" data-report-extra' : '' ?>><td class="is-number"><?= $index + 1 ?></td><td><strong><?= h($item['name']) ?></strong><?= $item['menu_item_id'] === null ? ' <small class="reports-muted">(no longer on the menu)</small>' : '' ?></td><td><?= h($item['category']) ?></td><td class="is-number"><?= (int)$item['quantity'] ?></td><td class="is-number"><?= h($peso($item['revenue'])) ?></td><td class="is-number"><?= h($percent($share($item['revenue'], $itemTotal))) ?></td></tr>
          <?php endforeach; ?>
        </tbody>
      </table></div>
      <?php if (count($items) > 10): ?><button class="admin-outline-button reports-show-all" type="button" data-report-show-all aria-expanded="true" hidden>Show all <?= count($items) ?> items</button><?php endif; ?>
    <?php endif; ?>
  </section>

  <div class="reports-grid">
    <section class="admin-panel reports-panel" aria-labelledby="slow-heading">
      <div class="admin-panel-heading"><div><h2 id="slow-heading">Slow sellers</h2><p>Consider promoting, changing, or removing these.</p></div></div>
      <?php if ($slowSellers): ?>
        <h3 class="reports-subheading">Lowest sales</h3>
        <ul class="reports-list">
          <?php foreach ($slowSellers as $item): ?><li><span><?= h($item['name']) ?></span><b><?= (int)$item['quantity'] ?> sold · <?= h($peso($item['revenue'])) ?></b></li><?php endforeach; ?>
        </ul>
      <?php endif; ?>
      <h3 class="reports-subheading">Not ordered in this period <span class="reports-muted">(<?= count($unsold) ?>)</span></h3>
      <?php if ($unsold): ?>
        <ul class="reports-list">
          <?php foreach ($unsold as $item): ?><li><span><?= h($item['name']) ?></span><b><?= h($item['category']) ?></b></li><?php endforeach; ?>
        </ul>
      <?php else: ?><p class="reports-muted">Every available menu item sold at least once.</p><?php endif; ?>
    </section>

    <section class="admin-panel reports-panel" aria-labelledby="categories-heading">
      <div class="admin-panel-heading"><div><h2 id="categories-heading">Categories</h2><p>Revenue by menu category</p></div></div>
      <?php if (!$categories): ?><p class="reports-muted">No sales in this period.</p><?php else: ?>
        <div class="reports-chart is-donut"><canvas data-report-chart="categories" role="img" aria-label="<?= h('Revenue by category. Top: ' . $categories[0]['name'] . ', ' . $peso($categories[0]['revenue']) . '.') ?>"></canvas></div>
        <div class="admin-table-scroll"><table class="admin-table reports-table">
          <thead><tr><th scope="col">Category</th><th scope="col" class="is-number">Sold</th><th scope="col" class="is-number">Revenue</th><th scope="col" class="is-number">Share</th></tr></thead>
          <tbody><?php foreach ($categories as $category): ?><tr><td><?= h($category['name']) ?></td><td class="is-number"><?= (int)$category['quantity'] ?></td><td class="is-number"><?= h($peso($category['revenue'])) ?></td><td class="is-number"><?= h($percent($share($category['revenue'], $categoryTotal))) ?></td></tr><?php endforeach; ?></tbody>
        </table></div>
      <?php endif; ?>
      <h3 class="reports-subheading">Add-ons</h3>
      <?php if (!$addons): ?><p class="reports-muted">No add-ons sold in this period.</p><?php else: ?>
        <div class="admin-table-scroll"><table class="admin-table reports-table">
          <thead><tr><th scope="col">Add-on</th><th scope="col" class="is-number">Sold</th><th scope="col" class="is-number">Revenue</th></tr></thead>
          <tbody><?php foreach ($addons as $addon): ?><tr><td><?= h($addon['name']) ?></td><td class="is-number"><?= (int)$addon['quantity'] ?></td><td class="is-number"><?= h($peso($addon['revenue'])) ?></td></tr><?php endforeach; ?></tbody>
        </table></div>
      <?php endif; ?>
    </section>
  </div>

  <!-- Busy hours and profit per dish -->
  <div class="reports-grid">
    <section class="admin-panel reports-panel" aria-labelledby="peak-heading">
      <div class="admin-panel-heading"><div><h2 id="peak-heading">When are you busy?</h2><p>Paid orders by weekday and hour, for planning staff</p></div></div>
      <?php if ($busiest === null): ?><p class="reports-muted">No sales in this period.</p><?php else: ?>
        <p class="reports-callout">Busiest: <strong><?= h($busiest['day'] . ' ' . $hourLabel($busiest['hour']) . '–' . $hourLabel(($busiest['hour'] + 1) % 24)) ?></strong> (<?= (int)$busiest['orders'] ?> orders)</p>
        <div class="admin-table-scroll"><table class="reports-heatmap">
          <caption class="sr-only">Paid orders by weekday (rows) and hour (columns)</caption>
          <thead><tr><th scope="col"><span class="sr-only">Day</span></th><?php foreach ($peak['hours'] as $hour): ?><th scope="col"><?= h(rtrim($hourLabel($hour), 'M')) ?></th><?php endforeach; ?></tr></thead>
          <tbody>
            <?php foreach ($peak['days'] as $dayIndex => $day): ?>
              <tr><th scope="row"><?= h($day) ?></th><?php foreach ($peak['orders'][$dayIndex] as $hourIndex => $count): $heat = $peak['max'] > 0 ? $count / $peak['max'] : 0; ?><td<?= $heat >= 0.6 ? ' class="is-hot"' : '' ?> style="--heat: <?= number_format($heat, 2, '.', '') ?>" title="<?= h($day . ' ' . $hourLabel($peak['hours'][$hourIndex]) . ': ' . $count . ' ' . ($count === 1 ? 'order' : 'orders')) ?>"><?= $count > 0 ? (int)$count : '' ?></td><?php endforeach; ?></tr>
            <?php endforeach; ?>
          </tbody>
        </table></div>
        <p class="reports-heat-legend" aria-hidden="true">Fewer <span></span><span></span><span></span><span></span> More</p>
      <?php endif; ?>
    </section>

    <section class="admin-panel reports-panel" aria-labelledby="profit-heading">
      <div class="admin-panel-heading"><div><h2 id="profit-heading">Estimated profit per dish</h2><p>Units sold × (menu price − food cost). Add-ons not included.</p></div></div>
      <?php if (!$profit['dishes']): ?>
        <div class="admin-empty-state"><div><strong>No food costs yet</strong>Add a cost per unit to your ingredients in <a href="/admin/inventory.php">Inventory</a> to see each dish’s profit and margin.</div></div>
      <?php else: ?>
        <ul class="reports-profit">
          <?php foreach (array_slice($profit['dishes'], 0, 10) as $dish): ?>
            <li>
              <span class="reports-profit-name"><strong><?= h($dish['name']) ?></strong> <small><?= (int)$dish['quantity'] ?> sold · food cost <?= h($peso($dish['food_cost'])) ?> of <?= h($peso($dish['price'])) ?></small></span>
              <span class="reports-profit-track" aria-hidden="true"><span class="<?= $dish['margin'] < 0.5 ? 'is-low' : '' ?>" style="width: <?= number_format(max(0, $dish['profit']) / $profitMax * 100, 1, '.', '') ?>%"></span></span>
              <span class="reports-profit-value"><b><?= h($peso($dish['profit'])) ?></b> <small class="<?= $dish['margin'] < 0.5 ? 'is-low' : '' ?>"><?= h($percent($dish['margin'] * 100)) ?> margin</small></span>
            </li>
          <?php endforeach; ?>
        </ul>
        <?php if ($profit['missing']): ?><p class="reports-muted">Not shown (an ingredient has no cost yet): <?= h(implode(', ', $profit['missing'])) ?>.</p><?php endif; ?>
      <?php endif; ?>
    </section>
  </div>

  <!-- 3. Breakdowns -->
  <div class="reports-grid">
    <?php foreach ([['type-heading', 'By order type', 'Delivery, pickup, and dine-in', $byType], ['payment-heading', 'By payment', 'How customers paid', $byPayment]] as [$id, $title, $subtitle, $rows]): ?>
      <section class="admin-panel reports-panel" aria-labelledby="<?= h($id) ?>">
        <div class="admin-panel-heading"><div><h2 id="<?= h($id) ?>"><?= h($title) ?></h2><p><?= h($subtitle) ?></p></div></div>
        <?php $top = array_reduce($rows, static fn (?array $best, array $row): ?array => $row['net'] > ($best['net'] ?? 0) ? $row : $best); ?>
        <?php if ($top !== null): ?><div class="reports-chart is-donut"><canvas data-report-chart="<?= $id === 'type-heading' ? 'type' : 'payment' ?>" role="img" aria-label="<?= h($title . '. Largest: ' . $top['label'] . ', ' . $percent($share($top['net'], (int)$summary['net'])) . ' of net sales.') ?>"></canvas></div><?php endif; ?>
        <div class="admin-table-scroll"><table class="admin-table reports-table">
          <thead><tr><th scope="col"><?= $id === 'type-heading' ? 'Order type' : 'Payment' ?></th><th scope="col" class="is-number">Orders</th><th scope="col" class="is-number">Net sales</th><th scope="col" class="is-number">Share</th></tr></thead>
          <tbody><?php foreach ($rows as $row): ?><tr><td><?= h($row['label']) ?></td><td class="is-number"><?= (int)$row['orders'] ?></td><td class="is-number"><?= h($peso($row['net'])) ?></td><td class="is-number"><?= h($percent($share($row['net'], $summary['net']))) ?></td></tr><?php endforeach; ?></tbody>
        </table></div>
      </section>
    <?php endforeach; ?>
  </div>

  <section class="admin-panel reports-panel" aria-labelledby="outcome-heading">
    <div class="admin-panel-heading"><div><h2 id="outcome-heading">Cancellations and open orders</h2><p>All orders placed in this period, paid or not</p></div></div>
    <dl class="reports-outcomes">
      <div><dt>Orders placed</dt><dd><?= (int)$outcome['placed'] ?></dd></div>
      <div><dt>Cancelled</dt><dd><?= (int)$outcome['cancelled'] ?> <small>(<?= h($percent($outcome['rate'] * 100)) ?>)</small></dd></div>
      <div><dt>Value of cancelled orders</dt><dd><?= h($peso($outcome['cancelled_value'])) ?></dd></div>
      <div><dt>Still open</dt><dd><?= (int)$outcome['open'] ?></dd></div>
    </dl>
    <?php if ($outcome['completed_unpaid'] > 0): ?><p class="admin-flash is-error"><?= (int)$outcome['completed_unpaid'] ?> completed <?= $outcome['completed_unpaid'] === 1 ? 'order is' : 'orders are' ?> still marked unpaid, so <?= $outcome['completed_unpaid'] === 1 ? 'it isn’t' : 'they aren’t' ?> counted as sales. Check the orders export or the kitchen history.</p><?php endif; ?>
  </section>

  <!-- 4. Customer ratings -->
  <section class="admin-panel reports-panel" aria-labelledby="ratings-heading">
    <div class="admin-panel-heading"><div><h2 id="ratings-heading">Customer ratings</h2><p>Stars customers gave orders placed in this period</p></div></div>
    <?php if ($ratings === null): ?>
      <div class="admin-empty-state"><div><strong>Ratings aren’t set up yet</strong>Run the installer once to add customer ratings to the database.</div></div>
    <?php elseif ($ratings['count'] === 0): ?>
      <div class="admin-empty-state"><div><strong>No ratings in this period</strong>Customers can rate an order on “Your orders” after it is completed.</div></div>
    <?php else: ?>
      <div class="reports-ratings">
        <div class="reports-rating-score">
          <strong><?= h(number_format($ratings['average'], 1)) ?> <span aria-hidden="true">★</span></strong>
          <span>from <?= (int)$ratings['count'] ?> <?= $ratings['count'] === 1 ? 'rating' : 'ratings' ?></span>
          <?php if ($ratingsBefore && $ratingsBefore['count'] > 0): $ratingChange = round($ratings['average'] - $ratingsBefore['average'], 1); ?>
            <small class="admin-kpi-delta <?= $ratingChange > 0 ? 'is-up' : ($ratingChange < 0 ? 'is-down' : 'is-flat') ?>"><?= $ratingChange > 0 ? '↑ ' . number_format($ratingChange, 1) : ($ratingChange < 0 ? '↓ ' . number_format(abs($ratingChange), 1) : '→ Same') ?> vs previous period (<?= h(number_format($ratingsBefore['average'], 1)) ?>)</small>
          <?php endif; ?>
        </div>
        <ul class="reports-rating-bars" aria-label="Ratings by number of stars">
          <?php foreach ($ratings['distribution'] as $stars => $count): ?>
            <li><span><?= (int)$stars ?> ★</span><span class="reports-rating-track" aria-hidden="true"><span style="width: <?= number_format($count / $ratings['count'] * 100, 1, '.', '') ?>%"></span></span><span><?= (int)$count ?></span></li>
          <?php endforeach; ?>
        </ul>
      </div>
      <?php if ($ratings['recent']): ?>
        <h3 class="reports-subheading">Latest comments</h3>
        <ul class="reports-comments">
          <?php foreach ($ratings['recent'] as $comment): $stars = (int)$comment['rating']; ?>
            <li class="<?= $stars <= 2 ? 'is-low' : '' ?>">
              <span class="reports-comment-stars" role="img" aria-label="<?= $stars ?> out of 5 stars"><?= str_repeat('★', $stars) . str_repeat('☆', 5 - $stars) ?></span>
              <q><?= h((string)$comment['comment']) ?></q>
              <small>Order <?= h((string)$comment['order_number']) ?> · <?= h((new DateTimeImmutable((string)$comment['updated_at']))->format('M j, g:i A')) ?></small>
            </li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
    <?php endif; ?>
  </section>
</main>
<script nonce="<?= h(csp_nonce()) ?>">window.RiceMotoReportCharts=<?= json_encode($charts, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
<script src="<?= h(asset_url('/assets/vendor/chartjs/chart.umd.js')) ?>" defer></script>
<script src="/assets/js/reports.js?v=<?= (int)@filemtime(__DIR__ . '/../assets/js/reports.js') ?>" defer></script>
<?php require __DIR__ . '/../../src/includes/admin-layout-end.php'; ?>
