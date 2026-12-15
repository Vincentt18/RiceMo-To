<?php
declare(strict_types=1);
require_once __DIR__ . '/../src/includes/bootstrap.php';

// QR table ordering: the page a table's QR code opens (/table.php?t=CODE). Diners order with a
// name only and pay at the counter when they leave (TableService). The script is
// assets/js/table/main.js; orders go to /api/table/order.php and their progress comes from
// /api/table/status.php.
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');

$pdo = db();
$tables = new TableService($pdo);
$code = strtolower(trim((string)($_GET['t'] ?? '')));
$table = $tables->byCode($code);
$settings = $pdo->query('SELECT store_name,is_open,open_time,close_time,business_hours FROM store_settings WHERE id=1')->fetch() ?: [];
$storeName = (string)($settings['store_name'] ?? '') ?: 'Rice Mo’To';

$problem = null;
if ($table === null) {
    http_response_code(404);
    $problem = ['This QR code doesn’t work any more', 'Please ask a staff member, or order at the counter. Thank you!'];
} elseif (!$tables->qrEnabled()) {
    $problem = ['Ordering from the table is off right now', 'Please order at the counter. Thank you!'];
} elseif ($settings && store_is_effectively_open($settings) === false) {
    $hours = store_hours_label($settings);
    $problem = ['We’re closed right now', $hours !== '' ? 'Our hours: ' . $hours . '.' : 'Please come back during our opening hours.'];
}

$menu = [];
$addons = [];
if ($problem === null) {
    // This phone's guest cookie: it lets the page show the orders sent from this phone.
    TableService::guestTokenHash();
    $repository = new MenuRepository($pdo);
    foreach ($repository->all() as $item) {
        $menu[(string)($item['category'] ?? '') ?: 'Menu'][] = $item + ['choices' => MenuRepository::customization((string)$item['slug'])];
    }
    $addons = $repository->availableAddons();
}

$pageTitle = ($table ? 'Table ' . $table['label'] . ' — ' : '') . $storeName;
$pageDescription = 'Order from your table at ' . $storeName . '.';
$tableOrderPage = true;
require __DIR__ . '/../src/includes/head.php';
?>
<body class="table-order-body">
<header class="table-order-head">
  <span class="table-order-brand"><img src="/assets/images/rice-moto-seal.png" alt="" aria-hidden="true"><?= h($storeName) ?></span>
  <?php if ($table): ?><span class="table-order-table">Table <?= h($table['label']) ?></span><?php endif; ?>
</header>

<?php if ($problem !== null): ?>
<main class="table-order-main">
  <section class="table-order-problem" role="status">
    <h1><?= h($problem[0]) ?></h1>
    <p><?= h($problem[1]) ?></p>
  </section>
</main>
<?php else: ?>
<main class="table-order-main" data-table-page>
  <section class="table-order-intro">
    <h1>Order from your table</h1>
    <p>Choose your meals and send them to the kitchen. We bring the food to Table <?= h($table['label']) ?>. <b>Pay at the counter when you’re done.</b></p>
  </section>

  <section class="table-order-yours" aria-labelledby="table-yours-heading" data-table-yours hidden>
    <h2 id="table-yours-heading">Your orders</h2>
    <ul data-table-yours-list></ul>
    <p class="table-order-bill">Table bill so far: <b data-table-bill>₱0.00</b> · pay at the counter</p>
  </section>

  <?php foreach ($menu as $category => $items): ?>
    <section class="table-order-category" aria-label="<?= h($category) ?>">
      <h2><?= h($category) ?></h2>
      <ul class="table-order-items">
        <?php foreach ($items as $item): $available = (int)$item['is_available'] === 1; ?>
          <li class="table-order-item<?= $available ? '' : ' is-unavailable' ?>">
            <?php if (!empty($item['image_url'])): ?><img src="<?= h($item['image_url']) ?>" alt="" loading="lazy"><?php endif; ?>
            <div>
              <h3><?= h($item['name']) ?></h3>
              <?php if (trim((string)$item['description']) !== ''): ?><p><?= h($item['description']) ?></p><?php endif; ?>
              <b>₱<?= h(Money::display((string)$item['price'])) ?></b>
            </div>
            <?php if ($available): ?>
              <button type="button" class="table-order-add" data-table-add="<?= h(json_encode(['id' => (int)$item['id'], 'name' => $item['name'], 'price' => (string)$item['price'], 'extras' => $item['choices']['extras'], 'spice' => $item['choices']['spice']])) ?>" aria-label="Add <?= h($item['name']) ?>">Add</button>
            <?php else: ?>
              <span class="table-order-soldout">Sold out</span>
            <?php endif; ?>
          </li>
        <?php endforeach; ?>
      </ul>
    </section>
  <?php endforeach; ?>
</main>

<div class="table-order-bar" data-table-bar hidden>
  <button type="button" class="primary-button" data-table-cart-open>Your order · <span data-table-bar-count>0</span> · <span data-table-bar-total>₱0.00</span></button>
</div>

<dialog class="table-order-dialog" data-table-customize aria-labelledby="table-customize-title">
  <form method="dialog" data-table-customize-form>
    <h2 id="table-customize-title" data-table-customize-title>Add to your order</h2>
    <fieldset class="table-order-extras" data-table-extras>
      <legend>Extras</legend>
      <?php foreach ($addons as $addon): ?>
        <label><input type="checkbox" value="<?= (int)$addon['id'] ?>" data-addon-name="<?= h($addon['name']) ?>" data-addon-price="<?= h((string)$addon['price']) ?>"> <?= h($addon['name']) ?> <small>+₱<?= h(Money::display((string)$addon['price'])) ?></small></label>
      <?php endforeach; ?>
      <?php if (!$addons): ?><p>No extras available right now.</p><?php endif; ?>
    </fieldset>
    <div class="form-field" data-table-spice-field><label for="table-spice">Spice level</label><select id="table-spice"><option value="regular">Regular</option><option value="mild">Mild</option><option value="extra-hot">Extra hot</option></select></div>
    <div class="form-field"><label for="table-quantity">How many</label><input id="table-quantity" type="number" min="1" max="20" value="1" inputmode="numeric"></div>
    <div class="table-order-dialog-actions">
      <button type="button" class="table-order-secondary" data-table-dialog-close>Cancel</button>
      <button type="submit" class="primary-button" value="add">Add · <span data-table-customize-price>₱0.00</span></button>
    </div>
  </form>
</dialog>

<dialog class="table-order-dialog" data-table-cart aria-labelledby="table-cart-title">
  <form data-table-send-form novalidate>
    <h2 id="table-cart-title">Your order for Table <?= h($table['label']) ?></h2>
    <ul class="table-order-lines" data-table-lines></ul>
    <p class="table-order-total">Total <b data-table-cart-total>₱0.00</b></p>
    <div class="form-field"><label for="table-name">Your name</label><input id="table-name" maxlength="60" autocomplete="given-name" required placeholder="So we know whose food it is"></div>
    <div class="form-field"><label for="table-notes">Notes for the kitchen (optional)</label><textarea id="table-notes" maxlength="300" rows="2" placeholder="No onions, extra sauce…"></textarea></div>
    <label class="table-order-legal"><input type="checkbox" id="table-legal" required> <span>I have read and agree to the <a href="/privacy.php">Privacy Notice</a> and <a href="/terms.php">Terms</a>.</span></label>
    <p class="table-order-message" role="alert" data-table-message></p>
    <div class="table-order-dialog-actions">
      <button type="button" class="table-order-secondary" data-table-dialog-close>Keep browsing</button>
      <button type="submit" class="primary-button" data-table-send>Send to the kitchen</button>
    </div>
    <p class="table-order-small">Your first order is checked by our staff before it goes to the kitchen. You pay at the counter when you leave.</p>
  </form>
</dialog>

<script type="application/json" id="table-order-config" nonce="<?= h(csp_nonce()) ?>"><?= json_encode(['code' => $code, 'csrf' => csrf_token(), 'table' => $table['label']], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
<script src="<?= h(asset_url('/assets/js/legal-dialog.js')) ?>" defer></script>
<?= js_module('table') ?>
<?php endif; ?>
</body>
</html>
