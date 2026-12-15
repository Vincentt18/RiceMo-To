<?php
declare(strict_types=1);
require_once __DIR__ . '/../../src/includes/bootstrap.php';

// Printable QR codes for the tables (Admin → Tables): one card per table, sized to cut out and
// stick on the table. ?table=ID prints one table; otherwise every table taking orders.
$adminUser = require_role(['admin']);
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');

$only = filter_var($_GET['table'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$rows = array_values(array_filter(
    (new TableService(db()))->all(),
    static fn (array $row): bool => $only ? (int)$row['id'] === $only : (int)$row['is_active'] === 1
));
if (!$rows) {
    http_response_code(404);
}
$storeName = (string)(db()->query('SELECT store_name FROM store_settings WHERE id=1')->fetchColumn() ?: '') ?: 'Rice Mo’To';
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Table QR codes — <?= h($storeName) ?></title>
<link rel="stylesheet" href="<?= h(asset_url('/assets/css/table-qr.css')) ?>">
<script src="<?= h(asset_url('/assets/js/print-order.js')) ?>" defer></script>
</head>
<body>
<nav class="table-qr-toolbar">
  <button type="button" data-print-now<?= $rows ? '' : ' disabled' ?>>Print</button>
  <span>Print on A4 at 100% scale, then cut along the dashed lines.</span>
</nav>
<main class="table-qr-sheet">
  <?php if (!$rows): ?>
    <p>No tables to print. Add tables, or switch a table back on, in Admin → Tables.</p>
  <?php endif; ?>
  <?php foreach ($rows as $row): ?>
    <article class="table-qr-card">
      <p class="table-qr-store"><?= h($storeName) ?></p>
      <p class="table-qr-label">Table <?= h($row['label']) ?></p>
      <?= TableService::qrSvg(TableService::orderUrl((string)$row['code'])) ?>
      <p class="table-qr-call">Scan to order from your table</p>
      <p class="table-qr-small">Pay at the counter when you’re done.</p>
    </article>
  <?php endforeach; ?>
</main>
</body>
</html>
