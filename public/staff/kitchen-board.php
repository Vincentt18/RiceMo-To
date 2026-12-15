<?php
declare(strict_types=1);
require_once __DIR__ . '/../../src/includes/bootstrap.php';
$user = require_role(['staff','admin']);
require_once __DIR__ . '/../../src/includes/rider_availability.php';
$riders = rider_assignment_list(db());
// What this person's position may do here (StaffAccess): the board hides the rest.
$can = StaffAccess::abilities($user);
$pageTitle = 'Kitchen board — Rice Mo’To';
$adminUser = $user;
$adminActivePage = 'kitchen';
$adminPageEyebrow = 'Kitchen operations';
$adminPageTitle = 'Order board';
$adminPageDescription = 'Track incoming orders and move each one through preparation and dispatch.';
require __DIR__ . '/../../src/includes/admin-layout-start.php';
?>
<main class="mx-auto max-w-7xl">
  <div class="kitchen-toolbar">
    <div class="kitchen-live-status"><i aria-hidden="true"></i><span>Live</span><small data-kitchen-updated>Connecting…</small></div>
    <div class="kitchen-view-controls">
      <?php if ($can['kitchen']): ?><button class="admin-secondary-button kitchen-sold-out-button" type="button" aria-haspopup="dialog" data-sold-out-open>Sold out <span class="kitchen-sold-out-count" data-sold-out-count hidden>0</span></button><?php endif; ?>
      <button class="admin-secondary-button" type="button" aria-pressed="false" data-kitchen-autoprint>Auto-print: off</button>
      <button class="admin-secondary-button" type="button" data-print-paper>Paper: 80 mm</button>
      <button class="admin-secondary-button" type="button" aria-pressed="false" data-kitchen-mute>Mute sound</button>
      <button class="admin-secondary-button" type="button" aria-pressed="false" data-kitchen-large>Large text</button>
    </div>
  </div>
  <div class="kitchen-board-grid">
    <?php foreach (['pending'=>'New','preparing'=>'Preparing','ready'=>'Ready / dispatch'] as $status=>$label): ?>
    <section class="kitchen-column kitchen-column-<?= h($status) ?>" aria-labelledby="kitchen-heading-<?= h($status) ?>">
      <header class="kitchen-column-heading">
        <h2 id="kitchen-heading-<?= h($status) ?>"><?= h($label) ?></h2>
        <span data-count="<?= h($status) ?>" aria-label="<?= h($label) ?> order count">0</span>
      </header>
      <div class="kitchen-column-orders" data-order-column="<?= h($status) ?>" aria-live="polite">
        <div class="kitchen-loading" role="status"><span class="admin-spinner" aria-hidden="true"></span>Loading orders…</div>
      </div>
    </section>
    <?php endforeach; ?>
  </div>
</main>
<?php if ($can['kitchen']): ?>
<dialog class="admin-drawer-dialog" data-sold-out-drawer aria-labelledby="sold-out-title">
  <div class="admin-drawer-panel">
    <header class="admin-drawer-heading"><div><p>Kitchen</p><h2 id="sold-out-title">Sold-out dishes and add-ons</h2></div><button type="button" class="admin-icon-button" aria-label="Close sold-out dishes and add-ons" data-sold-out-close>×</button></header>
    <p class="kitchen-sold-out-intro">Ran out of a dish or an add-on (like an extra egg)? Mark it sold out and it can’t be ordered online or at the counter. It comes back on the menu by itself when the store next opens.</p>
    <label class="admin-search-field kitchen-sold-out-search">Find a dish or add-on<input type="search" data-sold-out-search placeholder="Search by name" autocomplete="off"></label>
    <div class="kitchen-sold-out-list" data-sold-out-list aria-live="polite">
      <div class="kitchen-loading" role="status"><span class="admin-spinner" aria-hidden="true"></span>Loading dishes…</div>
    </div>
  </div>
</dialog>
<?php endif; ?>
<script nonce="<?= h(csp_nonce()) ?>">window.RiceMotoKitchen={csrf:<?= json_encode(csrf_token()) ?>,can:<?= json_encode($can) ?>,riders:<?= json_encode($riders, JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>};</script>
<script src="<?= h(asset_url('/assets/js/print-order.js')) ?>"></script>
<?= js_module('kitchen') ?>
<?php require __DIR__ . '/../../src/includes/admin-layout-end.php'; ?>
