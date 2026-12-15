<?php
declare(strict_types=1);
require_once __DIR__ . '/../../src/includes/bootstrap.php';

// Printable kitchen ticket or customer order slip for one order, on 58 mm or 80 mm thermal paper.
//   ?order=RM…           the order number
//   &copy=kitchen|slip   kitchen ticket (default: items, no prices) or order slip (prices, totals)
//   &cash=500.00         slip only: cash handed over at the counter, to print the change
//   &paper=58|80         paper width; otherwise this device's saved choice (cookie), else 80
// The kitchen board and POS print it through a hidden frame (assets/js/print-order.js); opened on
// its own it shows a preview with Print and paper-size buttons.
$user = require_role(['staff', 'admin']);
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');

$orderNumber = strtoupper(trim((string)($_GET['order'] ?? '')));
$copy = ($_GET['copy'] ?? 'kitchen') === 'slip' ? 'slip' : 'kitchen';
if ($copy === 'slip') {
    require_staff_ability($user, StaffAccess::COUNTER); // the customer's copy, with prices: the counter's job
}
$paper = OrderPrintService::paperWidth($_GET['paper'] ?? null, $_COOKIE[OrderPrintService::PAPER_COOKIE] ?? null);
if (isset($_GET['paper']) && $paper === $_GET['paper']) {
    // Remember the paper width on this device (the kitchen board and POS also set it).
    setcookie(OrderPrintService::PAPER_COOKIE, $paper, ['expires' => time() + 365 * 86400, 'path' => '/', 'samesite' => 'Lax', 'secure' => request_is_https()]);
}
$data = preg_match('/^[A-Z0-9]{1,24}$/', $orderNumber) === 1 ? (new OrderPrintService(db()))->find($orderNumber) : null;
if ($data === null) {
    http_response_code(404);
}
$order = $data['order'] ?? null;
$store = $data['store'] ?? [];
$items = $data['items'] ?? [];
$cash = $order && $copy === 'slip' ? OrderPrintService::cashAndChange((string)$order['total'], $_GET['cash'] ?? null) : null;
$placedAt = $order ? new DateTimeImmutable((string)$order['created_at']) : null;
$link = static fn (array $changes): string => '/staff/print-order.php?' . http_build_query(array_merge(
    ['order' => $orderNumber, 'copy' => $copy, 'cash' => $_GET['cash'] ?? null], $changes
));
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= h(($copy === 'slip' ? 'Order slip' : 'Kitchen ticket') . ($order ? ' ' . $order['order_number'] : '')) ?> — Rice Mo’To</title>
<link rel="stylesheet" href="<?= h(asset_url('/assets/css/print-ticket.css')) ?>">
<script src="<?= h(asset_url('/assets/js/print-order.js')) ?>" defer></script>
</head>
<body class="print-page paper-<?= h($paper) ?>">
<nav class="print-toolbar" aria-label="Print options">
  <button type="button" class="print-toolbar-primary" data-print-now<?= $order ? '' : ' disabled' ?>>Print</button>
  <span class="print-toolbar-group" role="group" aria-label="Copy">
    <a href="<?= h($link(['copy' => 'kitchen'])) ?>"<?= $copy === 'kitchen' ? ' aria-current="page"' : '' ?>>Kitchen ticket</a>
    <a href="<?= h($link(['copy' => 'slip'])) ?>"<?= $copy === 'slip' ? ' aria-current="page"' : '' ?>>Order slip</a>
  </span>
  <span class="print-toolbar-group" role="group" aria-label="Paper width">
    <?php foreach (OrderPrintService::PAPER_SIZES as $size): ?>
      <a href="<?= h($link(['paper' => $size])) ?>" data-print-paper-choice="<?= h($size) ?>"<?= $paper === $size ? ' aria-current="true"' : '' ?>><?= h($size) ?> mm</a>
    <?php endforeach; ?>
  </span>
</nav>

<main class="ticket">
<?php if ($order === null): ?>
  <p class="ticket-missing">Order not found. Check the order number and try again.</p>
<?php else: ?>
  <?php if ($order['status'] === 'cancelled'): ?><p class="ticket-banner">*** CANCELLED ***</p><?php endif; ?>

  <?php if ($copy === 'kitchen'): ?>
    <header class="ticket-head">
      <p class="ticket-kind">Kitchen ticket</p>
      <p class="ticket-number"><?= h($order['order_number']) ?></p>
      <p class="ticket-type"><?= h(strtoupper(OrderPrintService::orderTypeLabel((string)$order['order_type'], true))) ?></p>
      <?php if (!empty($order['table_label'])): ?><p class="ticket-table">TABLE <?= h($order['table_label']) ?></p><?php endif; ?>
      <p><?= h($order['customer_name']) ?></p>
      <p>Placed <?= h($placedAt?->format('M j, g:i A')) ?></p>
    </header>
    <ul class="ticket-items is-kitchen">
      <?php foreach ($items as $item): ?>
        <li><b><?= (int)$item['quantity'] ?> ×</b> <span><?= h($item['item_name']) ?><?php foreach ($item['options'] as $option): ?><small>+ <?= h($option) ?></small><?php endforeach; ?></span></li>
      <?php endforeach; ?>
    </ul>
    <?php if (trim((string)$order['notes']) !== ''): ?><p class="ticket-notes"><b>NOTE:</b> <?= h($order['notes']) ?></p><?php endif; ?>
    <?php if ($order['order_type'] === 'delivery' && $order['delivery_address']): ?><p class="ticket-address">Deliver to: <?= h($order['delivery_address']) ?></p><?php endif; ?>
    <p class="ticket-foot"><?= h(OrderPrintService::paymentLabel($order)) ?></p>

  <?php else: ?>
    <header class="ticket-head is-store">
      <p class="ticket-store"><?= h($store['store_name'] ?? 'Rice Mo’To') ?></p>
      <?php if (!empty($store['address'])): ?><p><?= h($store['address']) ?></p><?php endif; ?>
      <?php if (!empty($store['contact_phone'])): ?><p><?= h($store['contact_phone']) ?></p><?php endif; ?>
    </header>
    <dl class="ticket-meta">
      <div><dt>Order</dt><dd><?= h($order['order_number']) ?></dd></div>
      <div><dt>Date</dt><dd><?= h($placedAt?->format('M j, Y g:i A')) ?></dd></div>
      <div><dt>Type</dt><dd><?= h(OrderPrintService::orderTypeLabel((string)$order['order_type'])) ?></dd></div>
      <?php if (!empty($order['table_label'])): ?><div><dt>Table</dt><dd><?= h($order['table_label']) ?></dd></div><?php endif; ?>
      <div><dt>Customer</dt><dd><?= h($order['customer_name']) ?></dd></div>
    </dl>
    <ul class="ticket-items">
      <?php foreach ($items as $item): ?>
        <li><span><?= (int)$item['quantity'] ?> × <?= h($item['item_name']) ?><?php foreach ($item['options'] as $option): ?><small>+ <?= h($option) ?></small><?php endforeach; ?></span><b>₱<?= h(Money::display((string)$item['line_total'])) ?></b></li>
      <?php endforeach; ?>
    </ul>
    <dl class="ticket-totals">
      <div><dt>Subtotal</dt><dd>₱<?= h(Money::display((string)$order['subtotal'])) ?></dd></div>
      <?php if (Money::toCents((string)$order['discount']) > 0): ?><div><dt>Discount<?= $order['promo_code'] ? ' (' . h($order['promo_code']) . ')' : '' ?></dt><dd>−₱<?= h(Money::display((string)$order['discount'])) ?></dd></div><?php endif; ?>
      <?php if (Money::toCents((string)$order['delivery_fee']) > 0): ?><div><dt>Delivery fee</dt><dd>₱<?= h(Money::display((string)$order['delivery_fee'])) ?></dd></div><?php endif; ?>
      <div class="is-total"><dt>TOTAL</dt><dd>₱<?= h(Money::display((string)$order['total'])) ?></dd></div>
      <?php if ($cash !== null): ?>
        <div><dt>Cash</dt><dd>₱<?= h(Money::display($cash['cash'])) ?></dd></div>
        <div><dt>Change</dt><dd>₱<?= h(Money::display($cash['change'])) ?></dd></div>
      <?php endif; ?>
    </dl>
    <p class="ticket-payment">Payment: <?= h(OrderPrintService::paymentLabel($order)) ?></p>
    <p class="ticket-disclaimer">ORDER SLIP – NOT AN OFFICIAL RECEIPT</p>
    <p class="ticket-thanks">Thank you! Salamat po!</p>
  <?php endif; ?>
  <p class="ticket-printed">Printed <?= h((new DateTimeImmutable())->format('M j, g:i A')) ?> · <?= h($user['name'] ?? '') ?></p>
<?php endif; ?>
</main>
</body>
</html>
