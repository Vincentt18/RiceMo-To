<?php
declare(strict_types=1);
require_once __DIR__ . '/../../src/includes/bootstrap.php';
$user = require_role(['staff','admin']);
require_staff_ability($user, StaffAccess::COUNTER); // cashiers (and kitchen-and-counter staff), not cooks
$menu = new MenuRepository(db());
// Each dish with the choices it takes (add-ons, spice), as on the customer menu.
$items = array_map(static fn (array $item): array => [
    'id' => (int)$item['id'], 'name' => (string)$item['name'], 'price' => (string)$item['price'],
] + MenuRepository::customization((string)$item['slug']), $menu->availableForSale());
$addons = $menu->availableAddons();
$store = db()->query('SELECT latitude,longitude,base_delivery_fee,per_km_rate,max_delivery_km FROM store_settings WHERE id=1')->fetch();
$useMap = true;
$pageTitle = 'Point of sale — Rice Mo’To';
$adminUser = $user;
$adminActivePage = '';
$adminPageEyebrow = 'Counter service';
$adminPageTitle = 'Quick POS';
$adminPageDescription = 'Create a walk-in order and settle it at the counter.';
require __DIR__ . '/../../src/includes/admin-layout-start.php';
?>
<main class="mx-auto max-w-7xl">
  <div class="mb-5 flex justify-end gap-2"><button class="rounded-full border border-zinc-300 px-4 py-2.5 text-sm font-bold" type="button" data-print-paper>Paper: 80 mm</button><a class="rounded-full border border-zinc-300 px-4 py-2.5 text-sm font-bold" href="/staff/kitchen-board.php">Kitchen board</a></div>
  <section class="pos-tables" aria-labelledby="pos-tables-heading" data-pos-tables hidden>
    <h2 id="pos-tables-heading" class="mb-3 font-display text-xl font-bold">Open tables</h2>
    <p class="mb-3 text-sm text-zinc-500">QR table orders are paid here when the table leaves. Settle takes the cash or GCash payment and closes the table’s bill.</p>
    <div class="grid gap-3 md:grid-cols-2 xl:grid-cols-3" data-pos-tables-list></div>
  </section>
  <div class="grid gap-7 lg:grid-cols-[1fr_.75fr]"><section><div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3"><?php foreach ($items as $item): ?><div class="pos-item"><button class="rounded-xl border border-zinc-200 bg-white p-4 text-left hover:border-amber-400" type="button" data-pos-item="<?= h(json_encode($item)) ?>"><b><?= h($item['name']) ?></b><span class="mt-2 block text-sm text-zinc-500">₱<?= Money::display($item['price']) ?></span></button><?php if ($item['extras'] || $item['spice']): ?><button class="pos-item-extras" type="button" data-pos-extras="<?= $item['id'] ?>" aria-label="Add <?= h($item['name']) ?> with extras">+ Extras</button><?php endif; ?></div><?php endforeach; ?></div></section>
  <section class="h-fit rounded-2xl border border-zinc-200 bg-white p-5"><h2 class="font-display text-xl font-bold">Current sale</h2><div class="mt-4 space-y-3" data-pos-cart></div><div class="my-4 border-t"></div><div class="form-field"><label for="pos-name">Customer name</label><input id="pos-name" value="Walk-in customer"></div><div class="form-field"><label for="pos-phone">Phone</label><input id="pos-phone" placeholder="Optional for walk-in"></div><div class="form-field"><label for="pos-type">Fulfillment</label><select id="pos-type"><option value="dine_in">Dine-in</option><option value="takeout">Takeout</option><option value="delivery">Delivery</option></select></div>
  <div class="hidden" data-pos-delivery><div class="form-field"><label for="pos-address">Delivery address</label><input id="pos-address" placeholder="Street, building, barangay, city"></div><p class="mb-2 text-xs text-zinc-500" data-pos-route>Pin the delivery location.</p><div id="pos-map" class="h-56 overflow-hidden rounded-xl"></div></div>
  <fieldset class="pos-pay mt-3"><legend>Payment</legend><label><input type="radio" name="pos-pay" value="cash" checked data-pos-pay> Cash</label><label><input type="radio" name="pos-pay" value="gcash" data-pos-pay> GCash</label></fieldset>
  <div class="form-field" data-pos-pay-cash><label for="cash-received">Cash received (₱)</label><input id="cash-received" type="number" step=".01" min="0"></div>
  <div class="form-field" data-pos-pay-gcash hidden><label for="pos-reference">GCash reference no. <span class="font-normal text-zinc-500">(optional)</span></label><input id="pos-reference" maxlength="40" autocomplete="off" placeholder="From the customer’s GCash receipt"><p class="mt-1 text-xs text-zinc-500">Check that the payment arrived in the store’s GCash before submitting.</p></div>
  <p class="mb-4 text-sm">Total <b data-pos-total>₱0.00</b><span data-pos-change-wrap> · Change <b data-pos-change>₱0.00</b></span></p><button class="primary-button w-full" type="button" data-pos-submit>Submit cash order</button><p class="mt-3 text-sm" role="status" data-pos-message></p><div class="mt-3 hidden grid-cols-2 gap-2" data-pos-print><button class="rounded-full border border-zinc-300 px-3 py-2.5 text-sm font-bold" type="button" data-pos-print-copy="slip">Print slip</button><button class="rounded-full border border-zinc-300 px-3 py-2.5 text-sm font-bold" type="button" data-pos-print-copy="kitchen">Print kitchen ticket</button></div></section></div>
</main>
<dialog class="admin-modal-dialog pos-extras-dialog" data-pos-extras-dialog aria-labelledby="pos-extras-title">
  <form class="admin-modal-panel" method="dialog" data-pos-extras-form>
    <div class="admin-modal-heading"><div><p>Add with extras</p><h2 id="pos-extras-title" data-pos-extras-name>Dish</h2></div><button class="pos-extras-close" type="button" data-pos-extras-close aria-label="Close">×</button></div>
    <fieldset class="pos-extras-group" data-pos-extras-addons><legend>Add-ons</legend>
      <?php if (!$addons): ?><p class="text-sm text-zinc-500">No add-ons are available right now.</p><?php endif; ?>
      <?php foreach ($addons as $addon): ?><label><input type="checkbox" value="<?= (int)$addon['id'] ?>" data-addon-name="<?= h((string)$addon['name']) ?>" data-addon-price="<?= h((string)$addon['price']) ?>"> <span><?= h((string)$addon['name']) ?></span> <b>+₱<?= Money::display((string)$addon['price']) ?></b></label><?php endforeach; ?>
    </fieldset>
    <div class="form-field" data-pos-extras-spice><label for="pos-extras-spice">Spice level</label><select id="pos-extras-spice"><option value="regular">Regular</option><option value="mild">Mild</option><option value="extra-hot">Extra hot</option></select></div>
    <div class="form-field"><label for="pos-extras-qty">Quantity</label><input id="pos-extras-qty" type="number" min="1" max="50" step="1" value="1"></div>
    <p class="text-sm">Each <b data-pos-extras-each>₱0.00</b> · Line <b data-pos-extras-line>₱0.00</b></p>
    <div class="pos-extras-actions"><button class="rounded-full border border-zinc-300 px-4 py-2.5 text-sm font-bold" type="button" data-pos-extras-close>Cancel</button><button class="primary-button" type="submit" data-pos-extras-add>Add to sale</button></div>
  </form>
</dialog>
<script nonce="<?= h(csp_nonce()) ?>">window.RiceMotoPOS={csrf:<?= json_encode(csrf_token()) ?>,store:{lat:<?= json_encode((float)$store['latitude']) ?>,lng:<?= json_encode((float)$store['longitude']) ?>,baseFee:<?= json_encode((string)$store['base_delivery_fee']) ?>,perKm:<?= json_encode((string)$store['per_km_rate']) ?>,maxKm:<?= json_encode((float)$store['max_delivery_km']) ?>}};</script>
<?= map_scripts() ?>
<script src="<?= h(asset_url('/assets/js/print-order.js')) ?>"></script>
<script src="/assets/js/pos.js?v=<?= (int)@filemtime(__DIR__ . '/../assets/js/pos.js') ?>"></script>
<?php require __DIR__ . '/../../src/includes/admin-layout-end.php'; ?>
