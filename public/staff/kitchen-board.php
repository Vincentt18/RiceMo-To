<?php
declare(strict_types=1);
require_once __DIR__ . '/../../src/includes/bootstrap.php';
$user = require_role(['staff','admin']);
require_once __DIR__ . '/../../src/includes/rider_availability.php';
$riders = rider_assignment_list(db());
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
<script nonce="<?= h(csp_nonce()) ?>">window.RiceMotoKitchen={csrf:<?= json_encode(csrf_token()) ?>,riders:<?= json_encode($riders, JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>};</script>
<?= js_module('kitchen') ?>
<?php require __DIR__ . '/../../src/includes/admin-layout-end.php'; ?>
