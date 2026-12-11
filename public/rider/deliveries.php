<?php
declare(strict_types=1);
require_once __DIR__ . '/../../src/includes/bootstrap.php';
$user = require_role(['rider']);
$riderUser = $user;
$riderActivePage = 'deliveries';
$riderUseMap = true;
$riderPageTitle = 'Your deliveries';
$riderPageDescription = 'Your active drop-offs, customer details, and cash collection at a glance.';
require __DIR__ . '/../../src/includes/rider-layout-start.php';
?>
<section id="deliveries" data-rider-view="deliveries" aria-label="Active deliveries">
  <div class="rider-toolbar">
    <div class="rider-live-status" data-rider-live role="status" aria-live="off">
      <span class="rider-live-dot" aria-hidden="true"></span>
      <span data-rider-live-label>Live · Loading</span>
    </div>
    <div class="rider-toolbar-actions">
      <button class="rider-mute-button" type="button" aria-label="Mute new delivery alerts" aria-pressed="false" data-rider-mute>
        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 10v4h4l5 4V6l-5 4H4ZM17 9a5 5 0 0 1 0 6M19.5 6.5a9 9 0 0 1 0 11"/></svg>
        <span data-rider-mute-label>Sound on</span>
      </button>
      <button class="rider-button" type="button" data-rider-refresh>
        <svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true"><path d="M20 7v5h-5M4 17v-5h5M5.5 9A7 7 0 0 1 18 6l2 2M4 16l2 2a7 7 0 0 0 12.5-3"/></svg>
        <span>Refresh</span>
      </button>
    </div>
  </div>
  <div class="rider-delivery-list" data-rider-orders aria-live="off" aria-busy="true">
    <div class="rider-skeleton-card" role="status" aria-label="Loading active deliveries">
      <span class="rider-skeleton-line is-short"></span><span class="rider-skeleton-line is-medium"></span><span class="rider-skeleton-line is-large"></span>
    </div>
  </div>
</section>

<section id="history" data-rider-view="history" aria-label="Delivery history" hidden>
  <div class="rider-history-heading">
    <div>
      <h2>Delivery history</h2>
      <p>Your completed deliveries, how long they took, and cash still to hand over.</p>
    </div>
    <button class="rider-button" type="button" data-rider-history-refresh>Refresh history</button>
  </div>
  <div class="rider-history-periods" role="group" aria-label="Show deliveries from">
    <button type="button" data-history-period="today" aria-pressed="false">Today</button>
    <button type="button" data-history-period="week" aria-pressed="true">Last 7 days</button>
    <button type="button" data-history-period="month" aria-pressed="false">Last 30 days</button>
    <button type="button" data-history-period="all" aria-pressed="false">All time</button>
  </div>
  <div class="rider-history-summary" data-rider-history-summary aria-live="polite">
    <article class="rider-history-stat"><span>Deliveries</span><strong>—</strong></article>
    <article class="rider-history-stat"><span>Average time</span><strong>—</strong></article>
    <article class="rider-history-stat"><span>Cash collected</span><strong>—</strong></article>
    <article class="rider-history-stat"><span>Cash to remit</span><strong>—</strong></article>
  </div>
  <div class="rider-history-list" data-rider-history-list aria-live="polite" aria-busy="true">
    <p class="rider-history-loading" role="status">Loading delivery history…</p>
  </div>
  <button class="rider-button rider-history-more" type="button" data-rider-history-more hidden>Show older deliveries</button>
</section>

<dialog class="rider-modal" data-delivery-confirm-dialog aria-labelledby="delivery-confirm-title" aria-describedby="delivery-confirm-message">
  <div class="rider-modal-content">
    <h2 id="delivery-confirm-title">Confirm delivery</h2>
    <p id="delivery-confirm-message" data-delivery-confirm-message></p>
    <form method="post" enctype="multipart/form-data" data-delivery-complete-form>
      <fieldset class="rider-proof-picker">
        <legend>Proof of delivery photo <span>(JPG, PNG, or WebP; up to 5 MB)</span></legend>
        <input id="delivery-proof-camera" class="rider-proof-input" type="file" accept="image/jpeg,image/png,image/webp" capture="environment">
        <input id="delivery-proof-photo" class="rider-proof-input" type="file" name="proof" accept="image/jpeg,image/png,image/webp" required>
        <div class="rider-proof-options">
          <label class="rider-proof-option" for="delivery-proof-camera">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7h3l2-2h6l2 2h3v12H4V7Z"/><circle cx="12" cy="13" r="4"/></svg>
            <span>Use camera</span>
          </label>
          <label class="rider-proof-option" for="delivery-proof-photo">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 5h16v14H4V5Z"/><path d="m6 17 4-5 3 3 2-2 3 4"/><circle cx="9" cy="9" r="1.5"/></svg>
            <span>Choose photo</span>
          </label>
        </div>
        <p class="rider-proof-selection" data-proof-selection>No photo selected.</p>
      </fieldset>
      <label class="rider-cod-confirm rider-hidden" data-cod-confirm-wrap>
        <input type="checkbox" data-cod-confirm>
        <span>I confirm I collected <strong data-cod-confirm-amount></strong> cash from the customer.</span>
      </label>
      <div class="rider-modal-actions">
        <button class="rider-button" type="button" data-delivery-cancel>Not yet</button>
        <button class="rider-button-primary" type="submit" data-delivery-confirm>Confirm delivery</button>
      </div>
    </form>
  </div>
</dialog>

<script nonce="<?= h(csp_nonce()) ?>">window.RiceMotoRider = { csrf: <?= json_encode(csrf_token(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?> };</script>
<?= map_scripts(true, true) ?>
<?= js_module('rider') ?>
<?php require __DIR__ . '/../../src/includes/rider-layout-end.php'; ?>
