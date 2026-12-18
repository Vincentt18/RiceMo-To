<?php
declare(strict_types=1);
require_once __DIR__ . '/../../src/includes/bootstrap.php';

// Printable bill for a QR table (TableService::bill): every order on the table's bill, its total
// and, once settled, the cash and change. Same paper sizes as staff/print-order.php.
//   ?bill=ID        the table bill (table_sessions.id)
//   &cash=500.00    cash handed over, to print the change
//   &paper=58|80    paper width; otherwise this device's saved choice (cookie), else 80
// The POS prints it through a hidden frame (assets/js/print-order.js, printBill()).
$user = require_role(['staff', 'admin']);
require_staff_ability($user, StaffAccess::COUNTER);
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');

$billId = filter_var($_GET['bill'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$paper = OrderPrintService::paperWidth($_GET['paper'] ?? null, $_COOKIE[OrderPrintService::PAPER_COOKIE] ?? null);
$bill = $billId ? (new TableService(db()))->bill($billId) : null;
if ($bill === null) {
    http_response_code(404);
}
$cash = $bill ? OrderPrintService::cashAndChange((string)$bill['total'], $_GET['cash'] ?? null) : null;
$link = static fn (array $changes): string => '/staff/print-bill.php?' . http_build_query(array_merge(
    ['bill' => $billId ?: null, 'cash' => $_GET['cash'] ?? null], $changes
));
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= h('Table bill' . ($bill ? ' ' . $bill['session']['table_label'] : '')) ?> — Rice Mo’To</title>
<link rel="stylesheet" href="<?= h(asset_url('/assets/css/print-ticket.css')) ?>">
<script src="<?= h(asset_url('/assets/js/print-order.js')) ?>" defer></script>
</head>
<body class="print-page paper-<?= h($paper) ?>">
<nav class="print-toolbar" aria-label="Print options">
  <button type="button" class="print-toolbar-primary" data-print-now<?= $bill ? '' : ' disabled' ?>>Print</button>
  <span class="print-toolbar-group" role="group" aria-label="Paper width">
    <?php foreach (OrderPrintService::PAPER_SIZES as $size): ?>
      <a href="<?= h($link(['paper' => $size])) ?>"<?= $paper === $size ? ' aria-current="true"' : '' ?>><?= h($size) ?> mm</a>
    <?php endforeach; ?>
  </span>
</nav>

<main class="ticket">
<?php if ($bill === null): ?>
  <p class="ticket-missing">Table bill not found.</p>
<?php else: $store = $bill['store']; ?>
  <header class="ticket-head is-store">
    <p class="ticket-store"><?= h($store['store_name'] ?? 'Rice Mo’To') ?></p>
    <?php if (!empty($store['address'])): ?><p><?= h($store['address']) ?></p><?php endif; ?>
    <?php if (!empty($store['contact_phone'])): ?><p><?= h($store['contact_phone']) ?></p><?php endif; ?>
  </header>
  <p class="ticket-table">TABLE <?= h($bill['session']['table_label']) ?></p>
  <dl class="ticket-meta">
    <div><dt>Seated</dt><dd><?= h((new DateTimeImmutable((string)$bill['session']['opened_at']))->format('M j, Y g:i A')) ?></dd></div>
    <div><dt>Orders</dt><dd><?= count($bill['orders']) ?></dd></div>
  </dl>
  <ul class="ticket-items">
    <?php foreach ($bill['orders'] as $order): ?>
      <li class="ticket-bill-order"><?= h($order['order_number']) ?> · <?= h($order['customer_name']) ?></li>
      <?php foreach ($order['items'] as $item): ?>
        <li><span><?= (int)$item['quantity'] ?> × <?= h($item['item_name']) ?><?php foreach ($item['options'] as $option): ?><small>+ <?= h($option) ?></small><?php endforeach; ?></span><b>₱<?= h(Money::display((string)$item['line_total'])) ?></b></li>
      <?php endforeach; ?>
    <?php endforeach; ?>
  </ul>
  <dl class="ticket-totals">
    <div class="is-total"><dt>TOTAL</dt><dd>₱<?= h(Money::display((string)$bill['total'])) ?></dd></div>
    <?php if ($cash !== null): ?>
      <div><dt>Cash</dt><dd>₱<?= h(Money::display($cash['cash'])) ?></dd></div>
      <div><dt>Change</dt><dd>₱<?= h(Money::display($cash['change'])) ?></dd></div>
    <?php endif; ?>
  </dl>
  <p class="ticket-payment"><?= $bill['settled'] ? h('PAID · ' . $bill['payment_label']) : 'NOT YET PAID · Please pay at the counter' ?></p>
  <p class="ticket-disclaimer">BILL – NOT AN OFFICIAL RECEIPT</p>
  <p class="ticket-thanks">Thank you! Salamat po!</p>
  <p class="ticket-printed">Printed <?= h((new DateTimeImmutable())->format('M j, g:i A')) ?> · <?= h($user['name'] ?? '') ?></p>
<?php endif; ?>
</main>
</body>
</html>
