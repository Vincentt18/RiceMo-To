<?php
declare(strict_types=1);
require_once __DIR__ . '/../../src/includes/bootstrap.php';
$user = require_role(['customer']);
$paymentSandboxEnabled = payment_sandbox_enabled();
$onlinePaymentEnabled = PayMongoService::enabled();
$onlinePaymentNames = implode(', ', array_map([PayMongoService::class, 'methodLabel'], PayMongoService::methods()));
$store = db()->query('SELECT latitude,longitude,is_open,open_time,close_time,business_hours FROM store_settings WHERE id=1')->fetch();
$isStoreOpen = $store && store_is_effectively_open($store) === true;
$storeHours = $store ? store_hours_label($store) : '';
$addons = (new MenuRepository(db()))->availableAddons();
$popularItems = db()->query(
    'SELECT mi.id,mi.name,mi.price,mi.image_url
     FROM menu_items mi
     WHERE mi.is_available=1
       AND ' . MenuRepository::notSoldOutSql('mi') . '
       AND EXISTS (SELECT 1 FROM recipes r WHERE r.menu_item_id=mi.id)
       AND NOT EXISTS (
         SELECT 1 FROM recipes r JOIN ingredients i ON i.id=r.ingredient_id
         WHERE r.menu_item_id=mi.id
           AND (i.quantity<r.quantity OR (i.low_stock_threshold>0 AND i.quantity<=i.low_stock_threshold))
       )
     ORDER BY mi.is_featured DESC,mi.name LIMIT 4'
)->fetchAll();
$useMap = true;
$checkoutPage = true;
$pageTitle = 'Checkout — Rice Mo’To';
require __DIR__ . '/../../src/includes/head.php';
?>
<body class="checkout-page">
<?php require __DIR__ . '/../../src/includes/navbar.php'; ?>
<main class="checkout-main mx-auto max-w-7xl px-5 py-8 lg:px-8" data-store-open="<?= $isStoreOpen ? '1' : '0' ?>" data-store-hours="<?= h($storeHours) ?>">
  <header class="checkout-heading">
    <p class="text-sm font-bold uppercase tracking-widest text-amber-700">Almost time to eat</p>
    <h1 class="section-title mt-2">Your order, your way.</h1>
    <p class="checkout-store-notice" data-store-closed role="status" <?= $isStoreOpen ? 'hidden' : '' ?>>We’re closed right now<?= $storeHours !== '' ? ' · ' . h($storeHours) : '' ?>. You can prepare your order, but Place order will be available when we reopen.</p>
    <div class="checkout-empty-notice" data-empty-cart-notice role="status" hidden>
      <div><strong>Your cart is empty.</strong><span>Add a meal before placing an order.</span></div>
      <a class="checkout-secondary-button" href="/index.php#menu">Browse the menu</a>
    </div>
  </header>

  <div class="checkout-layout">
    <aside class="checkout-summary-card" aria-label="Order summary">
      <details class="checkout-summary-details" data-summary-details open>
        <summary class="checkout-summary-heading">
          <span><span class="checkout-step">Summary</span><strong>Order summary</strong></span>
          <span class="checkout-summary-header-total" data-summary-header-total>Verifying…</span>
        </summary>
        <div class="checkout-summary-content">
          <div class="checkout-items" data-checkout-items><p class="checkout-verifying" role="status">Verifying menu prices…</p></div>
          <div class="checkout-totals" aria-live="polite" aria-atomic="true">
            <div><span>Subtotal</span><b data-subtotal>Verifying…</b></div>
            <div class="checkout-delivery-total"><span>Delivery fee</span><b data-delivery-fee>Pin your address to see the delivery fee</b></div>
            <div data-discount-row hidden><span>Discount</span><b data-discount></b></div>
            <div class="checkout-grand-total"><span>Total</span><b data-total>—</b></div>
            <p class="checkout-route-summary" data-route-summary role="status" aria-live="polite">Pin your address to see the delivery fee.</p>
          </div>
          <section class="checkout-addons" data-checkout-addons hidden>
            <h3>Add-ons</h3>
            <div class="checkout-addon-list" data-addon-list></div>
          </section>
          <section class="checkout-popular" data-empty-popular hidden>
            <h3>Popular dishes</h3>
            <div class="checkout-popular-list">
              <?php foreach ($popularItems as $item): ?>
                <?php $popularItem = ['id' => (int)$item['id'], 'name' => (string)$item['name'], 'price' => (string)$item['price'], 'image' => (string)($item['image_url'] ?? '')]; ?>
                <article class="checkout-popular-card">
                  <img src="<?= h((string)($item['image_url'] ?? '/assets/images/rice-moto-seal.png')) ?>" alt="" loading="lazy">
                  <div><strong><?= h($item['name']) ?></strong><span>₱<?= Money::display((string)$item['price']) ?></span></div>
                  <button type="button" data-checkout-quick-add="<?= h(json_encode($popularItem, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT)) ?>" aria-label="Add <?= h($item['name']) ?>">+</button>
                </article>
              <?php endforeach; ?>
            </div>
          </section>
          <button class="checkout-edit-cart" type="button" data-edit-cart>Edit cart</button>
        </div>
      </details>
    </aside>

    <form class="checkout-form-card" id="checkout-form" novalidate>
      <section class="checkout-section" aria-labelledby="contact-heading">
        <div class="checkout-section-heading"><span class="checkout-step">1</span><div><h2 id="contact-heading">Contact</h2><p>Where can we send your order updates?</p></div></div>
        <div class="checkout-contact-grid">
          <div class="form-field">
            <label for="customer-name">Name</label>
            <input id="customer-name" name="customer_name" autocomplete="name" maxlength="120" value="<?= h($user['name']) ?>" required aria-describedby="customer-name-error">
            <p class="checkout-field-error" id="customer-name-error" data-field-error="customer-name" role="alert" hidden></p>
          </div>
          <div class="form-field">
            <label for="customer-phone">Phone</label>
            <input id="customer-phone" name="customer_phone" type="tel" inputmode="tel" autocomplete="tel" placeholder="09XX XXX XXXX" maxlength="20" value="<?= h($user['phone'] ?? '') ?>" required aria-describedby="phone-help customer-phone-error">
            <p class="checkout-field-help" id="phone-help">Philippine mobile number, e.g. 0917 123 4567 or +63 917 123 4567.</p>
            <p class="checkout-field-error" id="customer-phone-error" data-field-error="customer-phone" role="alert" hidden></p>
          </div>
        </div>
      </section>

      <section class="checkout-section" aria-labelledby="delivery-heading">
        <div class="checkout-section-heading"><span class="checkout-step">2</span><div><h2 id="delivery-heading">Delivery</h2><p>Choose how you’d like to receive your meal.</p></div></div>
        <fieldset class="checkout-choice-group">
          <legend class="checkout-legend">Order type</legend>
          <div class="checkout-segmented">
            <label class="checkout-segment"><input type="radio" name="order_type" value="delivery" data-order-type checked><span>Delivery</span></label>
            <label class="checkout-segment"><input type="radio" name="order_type" value="takeout" data-order-type><span>Pickup</span></label>
            <label class="checkout-segment"><input type="radio" name="order_type" value="dine_in" data-order-type><span>Dine-in</span></label>
          </div>
        </fieldset>
        <div class="checkout-delivery-fields" data-delivery-fields>
          <div class="form-field">
            <label for="delivery-address">Delivery address</label>
            <textarea id="delivery-address" name="delivery_address" rows="2" maxlength="500" autocomplete="street-address" placeholder="Street, building, barangay, city" aria-describedby="delivery-address-help delivery-address-error"></textarea>
            <p class="checkout-field-help" id="delivery-address-help">Type an address or pin your drop-off location on the map.</p>
            <div class="checkout-location-actions"><button class="checkout-secondary-button" type="button" data-use-location>Use my location</button><span data-location-status role="status" aria-live="polite" aria-atomic="true"></span></div>
            <p class="checkout-field-error" id="delivery-address-error" data-field-error="delivery-address" role="alert" hidden></p>
          </div>
          <div class="checkout-map-wrap">
            <div id="delivery-map" aria-label="Delivery location map"></div>
            <button class="checkout-map-overlay" type="button" data-map-overlay>Tap to use the map</button>
          </div>
          <p class="checkout-resolved-address" data-resolved-address role="status" aria-live="polite">Your resolved delivery address will appear here.</p>
          <p class="checkout-route-summary" data-route-summary role="status" aria-live="polite">Pin your address to see the delivery fee.</p>
          <p class="checkout-area-message" data-area-message role="alert" hidden></p>
          <div class="form-field checkout-landmark-field">
            <label for="landmark-instructions">Landmark / delivery instructions <span>(optional)</span></label>
            <textarea id="landmark-instructions" name="landmark_instructions" rows="2" maxlength="300" placeholder="Gate, building, or helpful directions"></textarea>
            <p class="checkout-field-help">Saved with your order instructions.</p>
          </div>
        </div>
      </section>

      <section class="checkout-section" aria-labelledby="payment-heading">
        <div class="checkout-section-heading"><span class="checkout-step">3</span><div><h2 id="payment-heading">Payment</h2><p>Choose a payment method for this order.</p></div></div>
        <fieldset class="checkout-choice-group">
          <legend class="checkout-legend">Payment method</legend>
          <div class="checkout-payment-options">
            <label class="checkout-radio-card"><input type="radio" name="payment_method" value="cod" checked><span><strong>Cash</strong><small>Pay the rider when your order arrives, or at the counter.</small></span></label>
            <?php if ($onlinePaymentEnabled): ?>
              <label class="checkout-radio-card"><input type="radio" name="payment_method" value="online"><span><strong>Pay online</strong><small><?= h($onlinePaymentNames) ?>. You’ll finish paying on PayMongo’s secure page.</small></span></label>
            <?php endif; ?>
            <?php if ($paymentSandboxEnabled): ?>
              <label class="checkout-radio-card"><input type="radio" name="payment_method" value="sandbox"><span><strong>Demo online payment</strong><small>No real payment is processed.</small></span></label>
            <?php endif; ?>
          </div>
        </fieldset>
        <?php if ($paymentSandboxEnabled): ?>
          <p class="checkout-demo-notice" role="note">Demo mode: no real payment is processed.</p>
        <?php endif; ?>
        <?php if ($onlinePaymentEnabled && PayMongoService::isTestMode()): ?>
          <p class="checkout-demo-notice" role="note">PayMongo test mode: online payments are simulated and no money moves.</p>
        <?php endif; ?>
        <details class="checkout-promo">
          <summary>Have a promo code?</summary>
          <div class="checkout-promo-controls">
            <label class="sr-only" for="promo-code">Promo code</label>
            <input id="promo-code" name="promo_code" maxlength="40" autocomplete="off" placeholder="Enter promo code" aria-describedby="promo-status">
            <button class="checkout-secondary-button" type="button" data-apply-promo>Apply</button>
          </div>
          <p class="checkout-promo-status" id="promo-status" data-promo-status role="status" aria-live="polite"></p>
        </details>
        <div class="form-field checkout-notes-field">
          <label for="order-notes">Notes for the kitchen <span>(optional)</span></label>
          <textarea id="order-notes" name="notes" rows="2" maxlength="500" placeholder="Anything we should know?"></textarea>
        </div>
      </section>

      <div class="legal-consent">
        <input id="legal-acceptance" type="checkbox" value="1" required aria-labelledby="legal-acceptance-copy" aria-describedby="legal-acceptance-error">
        <span id="legal-acceptance-copy">I have read and agree to the <a href="/privacy.php">Privacy Notice</a> and <a href="/terms.php">Terms</a>.</span>
      </div>
      <p class="checkout-field-error" id="legal-acceptance-error" data-field-error="legal-acceptance" role="alert" hidden></p>
      <p class="checkout-form-error" data-checkout-error role="alert" aria-live="assertive" hidden></p>
      <p class="checkout-submit-reason" data-submit-reason role="status" aria-live="polite"></p>
      <button class="primary-button checkout-place-order checkout-place-order-desktop" type="submit" data-place-order disabled>Place order - ₱0.00</button>
      <details class="checkout-privacy">
        <summary>We use your location only to estimate delivery.</summary>
        <p>Your address lookup is sent to OpenStreetMap Nominatim, and route distance is sent to OSRM to estimate delivery distance and fees. Choosing pickup or dine-in does not send delivery coordinates.</p>
      </details>
    </form>
  </div>
</main>
<div class="checkout-sticky-bar">
  <p class="checkout-sticky-total"><span>Total</span><strong data-sticky-total>Verifying…</strong></p>
  <button class="primary-button checkout-place-order checkout-place-order-mobile" type="submit" form="checkout-form" data-place-order disabled>Place order - ₱0.00</button>
</div>
<script nonce="<?= h(csp_nonce()) ?>">window.RiceMotoCheckout={csrf:<?= json_encode(csrf_token()) ?>,storeOpen:<?= $isStoreOpen ? 'true' : 'false' ?>,storeHours:<?= json_encode($storeHours, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>,store:{lat:<?= json_encode((float)$store['latitude']) ?>,lng:<?= json_encode((float)$store['longitude']) ?>},addons:<?= json_encode(array_map(static fn(array $addon): array => ['id'=>(int)$addon['id'],'name'=>(string)$addon['name'],'price'=>(string)$addon['price']], $addons), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>};</script>
<?= map_scripts() ?>
<?= js_module('checkout') ?>
<?php require __DIR__ . '/../../src/includes/footer.php'; ?>
