<?php
declare(strict_types=1);
require_once __DIR__ . '/../../src/includes/bootstrap.php';
$adminUser = require_role(['admin']);
$pdo = db();
$error = '';
$notice = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // The work is in SettingsService; this page only picks the action and shows the result.
    try {
        verify_csrf();
        $settingsService = new SettingsService($pdo, (int)$adminUser['id']);
        $notice = match ((string)($_POST['action'] ?? 'save_store_settings')) {
            'save_store_settings' => $settingsService->saveStoreSettings($_POST),
            'save_fan_favorites' => $settingsService->saveFanFavorites($_POST),
            'save_promo' => $settingsService->createPromo($_POST),
            'toggle_promo' => $settingsService->setPromoActive($_POST),
            'delete_promo' => $settingsService->deletePromo($_POST),
            default => throw new InvalidArgumentException('Choose a valid settings action.'),
        };
    } catch (InvalidArgumentException $e) {
        $error = $e->getMessage();
    } catch (Throwable $e) {
        report_error($e);
        $error = 'Unable to update settings.';
    }
}
$settings = $pdo->query('SELECT * FROM store_settings WHERE id=1')->fetch();
$promos = $pdo->query("SELECT promos.*,(SELECT COUNT(*) FROM orders WHERE orders.promo_code=promos.code AND orders.status<>'cancelled') AS uses FROM promos ORDER BY active DESC,code")->fetchAll();
$menuItems = $pdo->query('SELECT id,name,price,is_featured,is_available FROM menu_items ORDER BY name')->fetchAll();
$fanFavoriteCount = count(array_filter($menuItems, static fn (array $item): bool => (int)$item['is_featured'] === 1));
$logs = AuditLog::recent($pdo);
$pageTitle='Store settings — Rice Mo’To';
$showAdminConfirm=true;
$adminActivePage = 'settings';
$adminPageEyebrow = 'Store operations';
$adminPageTitle = 'Store settings & audit log';
$adminPageDescription = 'Manage store details, promotions, opening hours, and homepage favorites.';
require __DIR__ . '/../../src/includes/admin-layout-start.php';
?>
<main class="mx-auto max-w-5xl">
<?php if($error||$notice): ?><p role="<?= $error ? 'alert' : 'status' ?>" class="admin-flash <?= $error ? 'is-error' : 'is-success' ?>"><?= h($error?:$notice) ?></p><?php endif; ?>
<section class="admin-settings-card" aria-label="Settings">
  <div class="admin-settings-tabs" role="tablist" aria-label="Store settings sections">
    <button id="settings-tab-store" type="button" role="tab" aria-selected="true" aria-controls="settings-panel-store" tabindex="0" data-settings-tab="store">Store info</button>
    <button id="settings-tab-contact" type="button" role="tab" aria-selected="false" aria-controls="settings-panel-contact" tabindex="-1" data-settings-tab="contact">Contact &amp; footer</button>
    <button id="settings-tab-hours" type="button" role="tab" aria-selected="false" aria-controls="settings-panel-hours" tabindex="-1" data-settings-tab="hours">Opening hours</button>
    <button id="settings-tab-favorites" type="button" role="tab" aria-selected="false" aria-controls="settings-panel-favorites" tabindex="-1" data-settings-tab="favorites">Homepage favorites</button>
    <button id="settings-tab-audit" type="button" role="tab" aria-selected="false" aria-controls="settings-panel-audit" tabindex="-1" data-settings-tab="audit">Audit log</button>
  </div>
  <form method="post" id="store-settings-form">
    <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
    <input type="hidden" name="action" value="save_store_settings">
  </form>
  <section id="settings-panel-store" class="admin-settings-panel" role="tabpanel" aria-labelledby="settings-tab-store" tabindex="0" data-settings-panel="store">
    <div class="admin-settings-panel-heading"><h2>Store information</h2><p>Set the public location and delivery coverage.</p></div>
    <div class="admin-settings-field-grid">
      <div class="form-field admin-field-full"><label for="store-address">Store address</label><input id="store-address" form="store-settings-form" name="address" value="<?= h($settings['address']) ?>" required></div>
      <div class="admin-field-full admin-location-help">
        <button class="admin-outline-button" type="button" data-store-use-location>Use my current location</button>
        <p data-store-location-status role="status" aria-live="polite">Use this only while at the kitchen. Your browser will ask permission; review the address and coordinates before saving.</p>
      </div>
      <div class="form-field"><label for="kitchen-latitude">Kitchen latitude</label><input id="kitchen-latitude" form="store-settings-form" name="latitude" type="number" step=".0000001" value="<?= h($settings['latitude']) ?>" required></div>
      <div class="form-field"><label for="kitchen-longitude">Kitchen longitude</label><input id="kitchen-longitude" form="store-settings-form" name="longitude" type="number" step=".0000001" value="<?= h($settings['longitude']) ?>" required></div>
      <div class="form-field"><label for="base-delivery-fee">Base delivery fee (₱)</label><input id="base-delivery-fee" form="store-settings-form" name="base_delivery_fee" type="number" min="0" step=".01" value="<?= h($settings['base_delivery_fee']) ?>" required></div>
      <div class="form-field"><label for="per-km-rate">Per road-km rate (₱)</label><input id="per-km-rate" form="store-settings-form" name="per_km_rate" type="number" min="0" step=".01" value="<?= h($settings['per_km_rate']) ?>" required></div>
      <div class="form-field"><label for="max-delivery-km">Maximum delivery radius (km)</label><input id="max-delivery-km" form="store-settings-form" name="max_delivery_km" type="number" min=".1" step=".1" value="<?= h($settings['max_delivery_km']) ?>" required></div>
    </div>
  </section>
  <section id="settings-panel-contact" class="admin-settings-panel" role="tabpanel" aria-labelledby="settings-tab-contact" tabindex="0" data-settings-panel="contact" hidden>
    <div class="admin-settings-panel-heading"><h2>Contact &amp; footer</h2><p>These details appear in the public Store Info footer.</p></div>
    <div class="admin-settings-field-grid">
      <div class="form-field"><label for="contact-phone">Contact phone</label><input id="contact-phone" form="store-settings-form" name="contact_phone" type="tel" maxlength="32" value="<?= h($settings['contact_phone']) ?>" autocomplete="tel"></div>
      <div class="form-field"><label for="contact-email">Contact email</label><input id="contact-email" form="store-settings-form" name="contact_email" type="email" maxlength="190" value="<?= h($settings['contact_email']) ?>" autocomplete="email"></div>
    </div>
  </section>
  <section id="settings-panel-hours" class="admin-settings-panel" role="tabpanel" aria-labelledby="settings-tab-hours" tabindex="0" data-settings-panel="hours" hidden>
    <div class="admin-settings-panel-heading"><h2>Opening hours</h2><p>Choose when customers can place orders.</p></div>
    <label class="admin-store-open-toggle">
      <span><b>Store is open for orders</b><small>Customers can place orders while the store is open.</small></span>
      <input type="checkbox" form="store-settings-form" name="is_open" role="switch" aria-label="Store is open for orders" <?= $settings['is_open'] ? 'checked' : '' ?>>
      <span class="admin-switch" aria-hidden="true"></span>
    </label>
    <div class="admin-settings-field-grid mt-5">
      <div class="form-field"><label for="open-time">Opens at</label><input id="open-time" form="store-settings-form" name="open_time" type="time" value="<?= h(store_time_for_input($settings['open_time'] ?? '10:00:00')) ?>" required></div>
      <div class="form-field"><label for="close-time">Closes at</label><input id="close-time" form="store-settings-form" name="close_time" type="time" value="<?= h(store_time_for_input($settings['close_time'] ?? '22:00:00')) ?>" required></div>
    </div>
    <p class="admin-business-hours">Business hours: <strong data-business-hours-preview><?= h(store_hours_label($settings)) ?></strong><span>Current time: <b data-current-time><?= h((new DateTimeImmutable('now'))->format('g:i A')) ?></b></span></p>
  </section>
  <section id="settings-panel-favorites" class="admin-settings-panel" role="tabpanel" aria-labelledby="settings-tab-favorites" tabindex="0" data-settings-panel="favorites" hidden>
    <div class="admin-settings-panel-heading"><h2>Homepage favorites</h2><p>Choose up to three items for the homepage Fan Favorites section.</p></div>
    <?php if($fanFavoriteCount>3): ?><p class="admin-flash is-warning">More than three items are currently featured. Select no more than three to update the homepage.</p><?php endif; ?>
    <?php if(!$menuItems): ?><div class="admin-empty-state"><div><strong>No menu items yet</strong>Add menu items before selecting homepage favorites.</div></div><?php else: ?>
      <form method="post" class="admin-favorites-form">
        <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
        <input type="hidden" name="action" value="save_fan_favorites">
        <div class="admin-favorite-grid">
          <?php foreach($menuItems as $item): ?>
            <label class="admin-favorite-item">
              <span><input type="checkbox" name="fan_favorites[]" value="<?= (int)$item['id'] ?>" <?= (int)$item['is_featured']===1?'checked':'' ?>><span><b><?= h($item['name']) ?></b><small><?= (int)$item['is_available'] ? 'Available' : 'Unavailable' ?></small></span></span>
              <strong>₱<?= Money::display((string)$item['price']) ?></strong>
            </label>
          <?php endforeach; ?>
        </div>
        <button class="primary-button mt-5">Save homepage favorites</button>
      </form>
    <?php endif; ?>
  </section>
  <section id="settings-panel-audit" class="admin-settings-panel" role="tabpanel" aria-labelledby="settings-tab-audit" tabindex="0" data-settings-panel="audit" hidden>
    <div class="admin-settings-panel-heading"><h2>Audit log</h2><p>Recent account and store activity, with human-readable actions.</p></div>
    <div class="admin-audit-filters">
      <label>User<select data-audit-user><option value="all">All users</option><?php foreach(array_unique(array_filter(array_column($logs, 'name'))) as $logUser): ?><option value="<?= h(mb_strtolower($logUser)) ?>"><?= h($logUser) ?></option><?php endforeach; ?></select></label>
      <label>Action<select data-audit-action><option value="all">All actions</option><?php foreach(array_unique(array_column($logs, 'action')) as $actionCode): ?><option value="<?= h($actionCode) ?>"><?= h(AuditLog::label((string)$actionCode)) ?></option><?php endforeach; ?></select></label>
      <label>Date<input type="date" data-audit-date></label>
    </div>
    <div class="admin-table-scroll">
      <table class="admin-table audit-table">
        <thead><tr><th scope="col">When</th><th scope="col">User</th><th scope="col">Activity</th></tr></thead>
        <tbody>
          <?php foreach($logs as $log): $actor = AuditLog::actor($log); ?>
            <tr data-audit-row data-user="<?= h(mb_strtolower($actor)) ?>" data-action="<?= h($log['action']) ?>" data-date="<?= h(substr($log['created_at'], 0, 10)) ?>">
              <td data-label="When"><?= h(date('M j, Y · g:i A', strtotime($log['created_at']))) ?></td>
              <td data-label="User"><?= h($actor) ?></td>
              <td data-label="Activity"><?= h(AuditLog::describe($log)) ?></td>
            </tr>
          <?php endforeach; ?>
          <?php if (!$logs): ?><tr><td colspan="3">No audit activity yet.</td></tr><?php endif; ?>
        </tbody>
      </table>
      <p class="admin-filter-empty" data-audit-empty hidden>No audit events match these filters.</p>
    </div>
  </section>
  <div class="admin-settings-savebar">
    <p>Changes in Store info, Contact, and Opening hours are saved together.</p>
    <button class="primary-button" type="submit" form="store-settings-form" formnovalidate>Save store settings</button>
  </div>
</section>

<details class="admin-collapsible admin-promos-collapsible">
  <summary><span>Promotions</span><small>Create and manage checkout discount codes</small></summary>
  <section class="admin-collapsible-content" aria-labelledby="promos-heading">
    <h2 id="promos-heading" class="admin-subheading">Promos</h2>
    <p class="admin-supporting-copy">Create discount codes customers can enter at checkout. Set a total usage cap and a per-customer cap. Percentage discounts are capped at 100%.</p>
    <form method="post" class="admin-promo-form">
      <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>"><input type="hidden" name="action" value="save_promo">
      <div class="form-field"><label for="promo-code">Promo code</label><input id="promo-code" name="code" maxlength="40" pattern="[A-Za-z0-9_-]+" placeholder="RICE10" required></div>
      <div class="form-field"><label for="promo-discount-type">Discount type</label><select id="promo-discount-type" name="discount_type" required><option value="percent">Percentage</option><option value="fixed">Fixed amount</option></select></div>
      <div class="form-field"><label for="promo-discount-value">Discount value</label><input id="promo-discount-value" name="discount_value" type="number" min=".01" step=".01" required></div>
      <div class="form-field"><label for="promo-minimum-order">Minimum order (₱)</label><input id="promo-minimum-order" name="minimum_order" type="number" min="0" step=".01" value="0" required></div>
      <div class="form-field"><label for="promo-max-uses">Maximum total uses</label><input id="promo-max-uses" name="max_uses" type="number" min="1" max="4294967295" step="1" value="100" required></div>
      <div class="form-field"><label for="promo-max-uses-per-user">Maximum uses per customer</label><input id="promo-max-uses-per-user" name="max_uses_per_user" type="number" min="1" max="4294967295" step="1" value="1" required></div>
      <div class="form-field"><label for="promo-starts-at">Starts at (optional)</label><input id="promo-starts-at" name="starts_at" type="datetime-local"></div>
      <div class="form-field"><label for="promo-ends-at">Ends at (optional)</label><input id="promo-ends-at" name="ends_at" type="datetime-local"></div>
      <label class="admin-checkbox-label"><input type="checkbox" name="promo_active" checked> Active immediately</label>
      <button class="primary-button">Create promo</button>
    </form>
    <?php if(!$promos): ?><p class="admin-muted-row">No promos have been created yet.</p><?php else: ?>
      <div class="admin-table-scroll mt-5">
        <table class="admin-table">
          <thead><tr><th scope="col">Code</th><th scope="col">Discount</th><th scope="col">Minimum</th><th scope="col">Usage</th><th scope="col">Validity</th><th scope="col">Status</th><th scope="col">Actions</th></tr></thead>
          <tbody>
            <?php foreach($promos as $promo): ?>
              <tr>
                <td data-label="Code"><b><?= h($promo['code']) ?></b></td>
                <td data-label="Discount"><?= $promo['discount_type']==='percent'?h(Money::display((string)$promo['discount_value']).'%'):'₱'.Money::display((string)$promo['discount_value']) ?></td>
                <td data-label="Minimum">₱<?= Money::display((string)$promo['minimum_order']) ?></td>
                <td data-label="Usage"><?= number_format((int)$promo['uses']) ?> / <?= number_format((int)$promo['max_uses']) ?> total; <?= number_format((int)$promo['max_uses_per_user']) ?> per customer</td>
                <td data-label="Validity"><?= $promo['starts_at']?h(date('M j, Y g:i A',strtotime($promo['starts_at']))):'Any time' ?> – <?= $promo['ends_at']?h(date('M j, Y g:i A',strtotime($promo['ends_at']))):'No end date' ?></td>
                <td data-label="Status"><span class="admin-badge <?= (int)$promo['active']===1?'is-active':'is-inactive' ?>"><?= (int)$promo['active']===1?'Active':'Inactive' ?></span></td>
                <td data-label="Actions"><div class="admin-inline-actions">
                  <form method="post"><input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>"><input type="hidden" name="action" value="toggle_promo"><input type="hidden" name="promo_id" value="<?= (int)$promo['id'] ?>"><input type="hidden" name="active" value="<?= (int)$promo['active']===1?0:1 ?>"><button class="admin-outline-button"><?= (int)$promo['active']===1?'Deactivate':'Activate' ?></button></form>
                  <form method="post"><input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>"><input type="hidden" name="action" value="delete_promo"><input type="hidden" name="promo_id" value="<?= (int)$promo['id'] ?>"><button type="button" class="admin-danger-text-button" data-delete-trigger data-delete-title="Delete promo?" data-delete-message="<?= h('The ' . $promo['code'] . ' promo will be permanently deleted. Existing orders will not be changed.') ?>">Delete</button></form>
                </div></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </section>
</details>
</main>
<dialog class="admin-delete-dialog" data-delete-dialog aria-labelledby="delete-dialog-title" aria-describedby="delete-dialog-message">
  <h2 id="delete-dialog-title">Delete promo?</h2>
  <p id="delete-dialog-message">This action cannot be undone.</p>
  <div class="admin-delete-actions">
    <button class="admin-delete-cancel" type="button" data-delete-cancel autofocus>Cancel</button>
    <button class="admin-delete-continue" type="button" data-delete-confirm>Continue</button>
  </div>
</dialog>
<script src="<?= h(asset_url('/assets/js/admin-confirm.js')) ?>" defer></script>
<script src="<?= h(asset_url('/assets/js/admin-settings.js')) ?>" defer></script><?php require __DIR__ . '/../../src/includes/admin-layout-end.php'; ?>
