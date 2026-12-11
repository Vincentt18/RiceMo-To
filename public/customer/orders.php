<?php
declare(strict_types=1);
require_once __DIR__ . '/../../src/includes/bootstrap.php';
$user = authenticated_user();
if (!$user) {
    $_SESSION['auth_return_to'] = '/customer/orders.php';
    header('Location: /login.php');
    exit;
}
$user = require_role(['customer']);
$pageTitle = 'My orders — Rice Mo’To';
$accountPageStyles = true;
$useMap = true; // route map for orders out for delivery
load_project_env();
$ordersPreviewEnabled = strtolower(trim((string)env_value('APP_ENV'))) === 'development';
$popularDishes = [];
try {
    $popularDishes = db()->query(
        'SELECT mi.id,mi.name,mi.price,mi.image_url
         FROM menu_items mi
         WHERE mi.is_available=1
           AND EXISTS (SELECT 1 FROM recipes r WHERE r.menu_item_id=mi.id)
           AND NOT EXISTS (
             SELECT 1 FROM recipes r JOIN ingredients i ON i.id=r.ingredient_id
             WHERE r.menu_item_id=mi.id
               AND (i.quantity<r.quantity OR (i.low_stock_threshold>0 AND i.quantity<=i.low_stock_threshold))
           )
         ORDER BY mi.is_featured DESC,mi.name LIMIT 3'
    )->fetchAll();
} catch (Throwable $e) {
    report_error($e);
}
require __DIR__ . '/../../src/includes/head.php';
?>
<body class="account-layout"><?php require __DIR__ . '/../../src/includes/navbar.php'; ?>
<main class="account-page account-page-container orders-page mx-auto w-full px-5 py-8 sm:py-10">
  <a class="account-back-link" href="/index.php">← Back to Rice Mo’To</a>
  <header class="account-page-heading">
    <p class="account-eyebrow">Made fresh, on its way</p>
    <h1 class="account-title">Your orders</h1>
    <p>We’ll keep your order status up to date here.</p>
    <span class="orders-updated" data-orders-updated role="status" aria-live="polite">Updating orders…</span>
    <p class="orders-payment-notice" data-orders-payment-notice role="status" aria-live="polite" hidden></p>
    <button class="orders-notify-button" type="button" data-orders-notify hidden>🔔 Notify me when my order moves</button>
  </header>
  <div class="order-filters" role="tablist" aria-label="Filter orders" data-orders-filters hidden>
    <button type="button" role="tab" id="orders-tab-active" aria-controls="orders-panel" aria-selected="true" tabindex="0" data-order-filter="active">Active</button>
    <button type="button" role="tab" id="orders-tab-past" aria-controls="orders-panel" aria-selected="false" tabindex="-1" data-order-filter="past">Past</button>
    <button type="button" role="tab" id="orders-tab-cancelled" aria-controls="orders-panel" aria-selected="false" tabindex="-1" data-order-filter="cancelled">Cancelled</button>
  </div>
  <section id="orders-panel" class="orders-list" role="tabpanel" aria-labelledby="orders-tab-active" data-orders-list data-csrf="<?= h(csrf_token()) ?>" data-popular="<?= h(json_encode($popularDishes, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT)) ?>" data-highlight="<?= h((string)($_GET['number'] ?? '')) ?>" data-preview-enabled="<?= $ordersPreviewEnabled ? '1' : '0' ?>">
    <p class="account-card">Loading your orders…</p>
  </section>
</main>
<dialog class="order-cancel-dialog" data-order-cancel-dialog aria-labelledby="order-cancel-title" aria-describedby="order-cancel-description order-cancel-refund-note">
  <div class="order-cancel-dialog-content">
    <span class="order-cancel-dialog-icon" aria-hidden="true">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
        <path d="M12 3 2.8 19a1.4 1.4 0 0 0 1.2 2.1h16a1.4 1.4 0 0 0 1.2-2.1L12 3Z"></path>
        <path d="M12 9v4m0 3h.01"></path>
      </svg>
    </span>
    <p class="order-cancel-dialog-eyebrow">Order cancellation</p>
    <h2 id="order-cancel-title">Cancel this order?</h2>
    <p class="order-cancel-dialog-description" id="order-cancel-description">Your order <strong data-order-cancel-number></strong> will be marked as cancelled and will no longer be prepared.</p>
    <div class="order-cancel-dialog-note" id="order-cancel-refund-note">
      <span aria-hidden="true">i</span>
      <p>Cancellation does not automatically issue a refund. Contact the store if you have a payment question.</p>
    </div>
    <div class="order-cancel-dialog-actions">
      <button class="order-cancel-dialog-keep" type="button" data-order-cancel-close autofocus>Keep order</button>
      <button class="order-cancel-dialog-confirm" type="button" data-order-cancel-confirm>Yes, cancel order</button>
    </div>
  </div>
</dialog>
<dialog class="order-cancel-dialog order-rating-dialog" data-order-rating-dialog aria-labelledby="order-rating-title">
  <form class="order-cancel-dialog-content" data-order-rating-form novalidate>
    <p class="order-cancel-dialog-eyebrow">Your feedback</p>
    <h2 id="order-rating-title">Rate order <span data-order-rating-number></span></h2>
    <fieldset class="order-rating-input">
      <legend>How was it?</legend>
      <div class="order-rating-options">
        <?php for ($star = 1; $star <= 5; $star++): ?>
          <input type="radio" id="order-rating-<?= $star ?>" name="rating" value="<?= $star ?>">
          <label for="order-rating-<?= $star ?>" data-star="<?= $star ?>"><span aria-hidden="true">★</span><span class="sr-only"><?= $star ?> <?= $star === 1 ? 'star' : 'stars' ?></span></label>
        <?php endfor; ?>
      </div>
      <p class="order-rating-hint" data-order-rating-hint aria-live="polite">Tap a star to rate.</p>
    </fieldset>
    <div class="form-field">
      <label for="order-rating-comment">Comment <span>(optional)</span></label>
      <textarea id="order-rating-comment" rows="3" maxlength="500" placeholder="What did you like? What could be better?" data-order-rating-comment></textarea>
    </div>
    <p class="order-rating-error" role="alert" data-order-rating-error hidden></p>
    <div class="order-cancel-dialog-actions">
      <button class="order-cancel-dialog-keep" type="button" data-order-rating-close>Cancel</button>
      <button class="primary-button" type="submit" data-order-rating-submit>Send rating</button>
    </div>
  </form>
</dialog>
<?= map_scripts(false, true) ?>
<?= js_module('orders') ?>
<?php require __DIR__ . '/../../src/includes/footer.php'; ?>
