<?php
declare(strict_types=1);
require_once __DIR__ . '/../../src/includes/bootstrap.php';
$adminUser = require_role(['admin']);
$catalog = new MenuCatalogService(db(), (int)$adminUser['id']);
$error = '';
$notice = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // The work is in MenuCatalogService; this page only picks the action and shows the result.
    try {
        // A request larger than post_max_size arrives with empty $_POST/$_FILES.
        if ($_POST === [] && $_FILES === [] && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
            throw new InvalidArgumentException('That photo is too large to upload. Choose an image under 5 MB.');
        }
        verify_csrf();
        $photo = $_FILES['image_file'] ?? null;
        $notice = match ((string)($_POST['action'] ?? 'save')) {
            'save' => $catalog->saveMenuItem($_POST, is_array($photo) ? $photo : null),
            'delete_menu_item' => $catalog->deleteMenuItem($_POST),
            'add_category' => $catalog->addCategory($_POST),
            'reorder_categories' => $catalog->reorderCategories($_POST),
            'delete_category' => $catalog->deleteCategory($_POST),
            'addon' => $catalog->addAddon($_POST),
            'delete_addon' => $catalog->deleteAddon($_POST),
            default => throw new InvalidArgumentException('Choose a valid menu action.'),
        };
    } catch (InvalidArgumentException|DomainException $e) {
        $error = $e->getMessage();
    } catch (Throwable $e) {
        report_error($e);
        $error = 'Unable to save that change. Check for duplicate names or try again.';
    }
}
['items' => $items, 'categories' => $categories, 'addons' => $addons, 'ingredients' => $ingredients] = $catalog->overview();
// "Suggest with AI" shows only when an AI service is set up in .env (AiClient).
try {
    $aiEnabled = AiClient::fromEnv() !== null;
} catch (InvalidArgumentException $e) {
    report_error($e);
    $aiEnabled = false;
}
$csrf=csrf_token();
$pageTitle='Menu management — Rice Mo’To';
$showAdminConfirm=true;
$adminActivePage = 'menu';
$adminPageEyebrow = 'Catalog';
$adminPageTitle = 'Menu management';
$adminPageDescription = 'Manage your menu items, categories, and add-ons.';
require __DIR__ . '/../../src/includes/admin-layout-start.php';
?>
<main class="mx-auto max-w-7xl">
<?php if ($error || $notice): ?><p class="admin-flash <?= $error ? 'is-error' : 'is-success' ?>" role="<?= $error ? 'alert' : 'status' ?>" data-menu-feedback data-feedback-type="<?= $error ? 'error' : 'success' ?>"><?= h($error ?: $notice) ?></p><?php endif; ?>
<section class="admin-card admin-menu-list" aria-labelledby="menu-items-heading">
  <header class="admin-section-heading">
    <div><h2 id="menu-items-heading">Menu items</h2><p>Update product details and availability for customers.</p></div>
    <button class="primary-button" type="button" data-menu-add-open>Add menu item</button>
  </header>
  <div class="admin-filter-bar">
    <label class="admin-search-field">Search menu<input type="search" data-menu-search placeholder="Search by item name" autocomplete="off"></label>
    <label class="admin-filter-field">Category<select data-menu-category-filter><option value="all">All categories</option><?php foreach ($categories as $category): ?><option value="<?= (int)$category['id'] ?>"><?= h($category['name']) ?></option><?php endforeach; ?><option value="uncategorized">Uncategorized</option></select></label>
  </div>
  <div class="admin-menu-grid" data-menu-grid>
    <?php foreach ($items as $item): ?>
      <article class="admin-menu-item" data-menu-item-card data-name="<?= h(mb_strtolower($item['name'])) ?>" data-category="<?= (int)($item['category_id'] ?? 0) ?>">
        <div class="admin-menu-item-photo">
          <img src="<?= h($item['image_url'] ?: '/assets/images/rice-moto-seal.png') ?>" alt="<?= h($item['name']) ?>" loading="lazy">
        </div>
        <div class="admin-menu-item-body">
          <div class="admin-menu-item-title">
            <div><h3><?= h($item['name']) ?></h3><p><?= h($item['category'] ?? 'Uncategorized') ?></p></div>
            <strong>₱<?= Money::display((string)$item['price']) ?></strong>
          </div>
          <?php $soldOutUntil = $item['sold_out_until'] !== null ? new DateTimeImmutable((string)$item['sold_out_until']) : null; ?>
          <?php if ($soldOutUntil !== null && $soldOutUntil > new DateTimeImmutable() && $item['is_available']): ?>
            <p class="admin-menu-sold-out">Sold out (kitchen) · <?= h(MenuSoldOutService::backLabel($soldOutUntil, new DateTimeImmutable())) ?></p>
          <?php endif; ?>
          <form method="post" class="admin-availability-form" data-menu-availability>
            <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="id" value="<?= (int)$item['id'] ?>">
            <input type="hidden" name="name" value="<?= h($item['name']) ?>">
            <input type="hidden" name="category_id" value="<?= h($item['category_id']) ?>">
            <input type="hidden" name="price" value="<?= h($item['price']) ?>">
            <input type="hidden" name="image_url" value="<?= h($item['image_url']) ?>">
            <input type="hidden" name="description" value="<?= h($item['description']) ?>">
            <label class="admin-switch-label">
              <span>Available</span>
              <input type="checkbox" name="is_available" role="switch" aria-label="<?= h('Availability for ' . $item['name']) ?>" data-menu-availability-toggle <?= $item['is_available'] ? 'checked' : '' ?>>
              <span class="admin-switch" aria-hidden="true"></span>
            </label>
            <span class="admin-availability-status" aria-live="polite"><?= $item['is_available'] ? 'Shown to customers' : 'Hidden from customers' ?></span>
            <button type="submit" class="sr-only">Save availability</button>
          </form>
          <button class="admin-outline-button w-full" type="button" data-menu-edit-open="menu-edit-<?= (int)$item['id'] ?>">Edit item</button>
        </div>
        <dialog class="admin-modal-dialog" id="menu-edit-<?= (int)$item['id'] ?>" aria-labelledby="menu-edit-title-<?= (int)$item['id'] ?>">
          <div class="admin-modal-panel">
            <header class="admin-modal-heading"><div><p>Edit item</p><h2 id="menu-edit-title-<?= (int)$item['id'] ?>"><?= h($item['name']) ?></h2></div><button class="admin-icon-button" type="button" aria-label="Close edit item dialog" data-menu-dialog-close>×</button></header>
            <form method="post" class="admin-menu-edit-form" enctype="multipart/form-data">
              <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
              <input type="hidden" name="id" value="<?= (int)$item['id'] ?>">
              <input type="hidden" name="action" value="save">
              <div class="admin-menu-edit-grid">
                <div class="admin-image-preview"><img src="<?= h($item['image_url'] ?: '/assets/images/rice-moto-seal.png') ?>" alt="" data-menu-image-preview><span data-image-preview-error hidden>Preview unavailable</span></div>
                <div class="admin-image-fields">
                  <div class="form-field"><label for="menu-image-file-<?= (int)$item['id'] ?>">Upload a new photo</label><input id="menu-image-file-<?= (int)$item['id'] ?>" name="image_file" type="file" accept="image/jpeg,image/png,image/webp" data-menu-image-file><small class="admin-field-hint">JPG, PNG or WebP, up to 5 MB. Replaces the current photo.</small></div>
                  <div class="form-field"><label for="menu-image-<?= (int)$item['id'] ?>">…or paste an image link (HTTPS)</label><input id="menu-image-<?= (int)$item['id'] ?>" name="image_url" type="text" inputmode="url" autocomplete="off" value="<?= h($item['image_url']) ?>" data-menu-image-url></div>
                </div>
              </div>
              <div class="admin-modal-form-grid">
                <div class="form-field"><label for="menu-name-<?= (int)$item['id'] ?>">Name</label><input id="menu-name-<?= (int)$item['id'] ?>" name="name" value="<?= h($item['name']) ?>" maxlength="120" required></div>
                <div class="form-field"><label for="menu-price-<?= (int)$item['id'] ?>">Price (₱)</label><input id="menu-price-<?= (int)$item['id'] ?>" name="price" type="number" min=".01" step=".01" value="<?= h($item['price']) ?>" required></div>
                <div class="form-field"><label for="menu-category-<?= (int)$item['id'] ?>">Category</label><select id="menu-category-<?= (int)$item['id'] ?>" name="category_id"><option value="">Uncategorized</option><?php foreach ($categories as $category): ?><option value="<?= (int)$category['id'] ?>" <?= (int)$item['category_id'] === (int)$category['id'] ? 'selected' : '' ?>><?= h($category['name']) ?></option><?php endforeach; ?></select></div>
                <div class="form-field"><label for="menu-description-<?= (int)$item['id'] ?>">Description</label><textarea id="menu-description-<?= (int)$item['id'] ?>" name="description" rows="3" maxlength="3000"><?= h($item['description']) ?></textarea></div>
              </div>
              <label class="admin-checkbox-label"><input type="checkbox" name="is_available" <?= $item['is_available'] ? 'checked' : '' ?>> Available to customers</label>
              <button class="primary-button mt-5">Save changes</button>
            </form>
            <form method="post" class="admin-modal-delete-form">
              <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
              <input type="hidden" name="id" value="<?= (int)$item['id'] ?>">
              <input type="hidden" name="action" value="delete_menu_item">
              <button type="button" class="admin-danger-button" data-delete-trigger data-delete-title="Delete menu item?" data-delete-message="This menu item will be permanently removed. This action cannot be undone.">Delete menu item</button>
            </form>
          </div>
        </dialog>
      </article>
    <?php endforeach; ?>
  </div>
  <p class="admin-filter-empty" data-menu-empty <?= $items ? 'hidden' : '' ?>><?= $items ? 'No menu items match these filters.' : 'No menu items have been added yet.' ?></p>
</section>

<div class="admin-menu-secondary-grid">
  <section class="admin-card admin-management-card" aria-labelledby="categories-heading">
    <header class="admin-section-heading"><div><h2 id="categories-heading">Categories</h2><p>Drag or use the arrow controls to set the order customers see on the menu.</p></div></header>
    <form method="post" class="admin-add-category-form">
      <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
      <input type="hidden" name="action" value="add_category">
      <div class="form-field"><label for="category-name">Category name</label><input id="category-name" name="category_name" maxlength="80" required></div>
      <button class="primary-button">Add category</button>
    </form>
    <p class="admin-category-order-note" role="status" data-category-order-note>Changes to the order are saved automatically and shown to customers in this order.</p>
    <ul class="admin-category-list" data-category-list data-csrf="<?= h($csrf) ?>">
      <?php foreach ($categories as $category): ?>
        <li class="admin-category-item" draggable="true" data-category-item data-category-id="<?= (int)$category['id'] ?>">
          <span class="admin-drag-grip" aria-hidden="true">⠿</span>
          <span class="admin-category-name"><?= h($category['name']) ?></span>
          <div class="admin-category-controls">
            <button type="button" data-category-move="up" aria-label="<?= h('Move ' . $category['name'] . ' up') ?>">↑</button>
            <button type="button" data-category-move="down" aria-label="<?= h('Move ' . $category['name'] . ' down') ?>">↓</button>
            <form method="post">
              <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
              <input type="hidden" name="action" value="delete_category">
              <input type="hidden" name="id" value="<?= (int)$category['id'] ?>">
              <button type="button" class="admin-danger-text-button" aria-label="<?= h('Delete category ' . $category['name']) ?>" data-delete-trigger data-delete-title="Delete category?" data-delete-message="Deleting this category will leave its menu items uncategorized. This action cannot be undone.">Delete</button>
            </form>
          </div>
        </li>
      <?php endforeach; ?>
    </ul>
  </section>
  <section class="admin-card admin-management-card" aria-labelledby="addons-heading">
    <header class="admin-section-heading"><div><h2 id="addons-heading">Add-ons</h2><p>Extras customers can add to a meal.</p></div></header>
    <form method="post" class="admin-addon-form">
      <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
      <input type="hidden" name="action" value="addon">
      <div class="form-field"><label for="addon-name">Name</label><input id="addon-name" name="addon_name" required maxlength="100"></div>
      <div class="form-field"><label for="addon-price">Price (₱)</label><input id="addon-price" name="addon_price" type="number" min="0" step=".01" required></div>
      <button class="primary-button">Add extra</button>
    </form>
    <ul class="admin-addon-list">
      <?php foreach ($addons as $addon): ?>
        <li><span><b><?= h($addon['name']) ?></b><small>₱<?= Money::display((string)$addon['price']) ?> · <?= (int)$addon['is_available'] ? 'Available' : 'Unavailable' ?><?php
          $addonSoldOutUntil = $addon['sold_out_until'] !== null ? new DateTimeImmutable((string)$addon['sold_out_until']) : null;
          if ($addonSoldOutUntil !== null && $addonSoldOutUntil > new DateTimeImmutable() && (int)$addon['is_available']): ?> · <span class="admin-menu-sold-out-inline">Sold out (kitchen) · <?= h(MenuSoldOutService::backLabel($addonSoldOutUntil, new DateTimeImmutable())) ?></span><?php endif; ?></small></span>
          <form method="post"><input type="hidden" name="csrf_token" value="<?= h($csrf) ?>"><input type="hidden" name="id" value="<?= (int)$addon['id'] ?>"><input type="hidden" name="action" value="delete_addon"><button type="button" class="admin-danger-text-button" data-delete-trigger data-delete-title="Delete add-on?" data-delete-message="This add-on will be permanently removed. This action cannot be undone.">Delete</button></form>
        </li>
      <?php endforeach; ?>
      <?php if (!$addons): ?><li class="admin-muted-row">No add-ons configured yet.</li><?php endif; ?>
    </ul>
  </section>
</div>

<dialog class="admin-modal-dialog" data-menu-add-dialog aria-labelledby="menu-add-title">
  <div class="admin-modal-panel">
    <header class="admin-modal-heading"><div><p>Menu catalog</p><h2 id="menu-add-title">Add menu item</h2></div><button class="admin-icon-button" type="button" aria-label="Close add item dialog" data-menu-dialog-close>×</button></header>
    <form method="post" class="admin-menu-edit-form" enctype="multipart/form-data">
      <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
      <input type="hidden" name="action" value="save">
      <div class="admin-menu-edit-grid">
        <div class="admin-image-preview"><img src="/assets/images/rice-moto-seal.png" alt="" data-menu-image-preview><span data-image-preview-error hidden>Preview unavailable</span></div>
        <div class="admin-image-fields">
          <div class="form-field"><label for="new-menu-image-file">Upload a photo</label><input id="new-menu-image-file" name="image_file" type="file" accept="image/jpeg,image/png,image/webp" data-menu-image-file><small class="admin-field-hint">JPG, PNG or WebP, up to 5 MB.</small></div>
          <div class="form-field"><label for="new-menu-image">…or paste an image link (HTTPS)</label><input id="new-menu-image" name="image_url" type="text" inputmode="url" autocomplete="off" data-menu-image-url></div>
        </div>
      </div>
      <div class="admin-modal-form-grid">
        <div class="form-field"><label for="new-menu-name">Name</label><input id="new-menu-name" name="name" maxlength="120" required></div>
        <div class="form-field"><label for="new-menu-price">Price (₱)</label><input id="new-menu-price" name="price" type="number" min=".01" step=".01" required></div>
        <div class="form-field"><label for="new-menu-category">Category</label><select id="new-menu-category" name="category_id"><option value="">Uncategorized</option><?php foreach ($categories as $category): ?><option value="<?= (int)$category['id'] ?>"><?= h($category['name']) ?></option><?php endforeach; ?></select></div>
        <div class="form-field"><label for="new-menu-description">Description</label><textarea id="new-menu-description" name="description" rows="3" maxlength="3000"></textarea></div>
      </div>
      <input type="hidden" name="ai_suggestion_id" value="" data-ai-suggestion-id>
      <?php if ($aiEnabled): ?>
      <section class="admin-ai-suggest" aria-labelledby="ai-suggest-heading">
        <h3 id="ai-suggest-heading">✨ Let AI fill this in</h3>
        <p>Type the name above, add what's in it if you like, and the AI suggests the description, category, price and recipe from your own ingredients. Nothing is saved until you click <b>Add item</b>.</p>
        <div class="admin-ai-suggest-row">
          <label class="sr-only" for="new-menu-notes">What's in it? (optional)</label>
          <input id="new-menu-notes" maxlength="300" autocomplete="off" placeholder="What's in it? e.g. crispy pork belly, liver sauce" data-ai-notes>
          <button class="admin-ai-button" type="button" data-ai-suggest>Suggest with AI</button>
        </div>
        <div class="admin-ai-result" data-ai-result role="status" aria-live="polite" hidden></div>
      </section>
      <?php endif; ?>
      <fieldset class="admin-new-recipe">
        <legend>Recipe for one serving</legend>
        <p class="admin-field-hint">Leave 0 for ingredients the dish doesn't use. A dish can't be ordered until it has a recipe. Weigh one real portion before selling it.</p>
        <?php if (!$ingredients): ?><p class="admin-field-hint">Add ingredients in <a href="/admin/inventory.php">Inventory</a> first.</p><?php endif; ?>
        <div class="admin-recipe-fields">
          <?php foreach ($ingredients as $ingredient): ?>
            <label data-recipe-row="<?= (int)$ingredient['id'] ?>"><?= h($ingredient['name']) ?> (<?= h($ingredient['unit']) ?>)
              <input name="recipe[<?= (int)$ingredient['id'] ?>]" type="number" min="0" step=".001" value="0" data-recipe-input="<?= (int)$ingredient['id'] ?>">
            </label>
          <?php endforeach; ?>
        </div>
      </fieldset>
      <label class="admin-checkbox-label"><input type="checkbox" name="is_available" checked> Available to customers</label>
      <button class="primary-button mt-5">Add item</button>
    </form>
  </div>
</dialog>
</main>
<dialog class="admin-delete-dialog" data-delete-dialog aria-labelledby="delete-dialog-title" aria-describedby="delete-dialog-message">
  <h2 id="delete-dialog-title">Delete item?</h2>
  <p id="delete-dialog-message">This action cannot be undone.</p>
  <div class="admin-delete-actions">
    <button class="admin-delete-cancel" type="button" data-delete-cancel autofocus>Cancel</button>
    <button class="admin-delete-continue" type="button" data-delete-confirm>Continue</button>
  </div>
</dialog>
<script src="<?= h(asset_url('/assets/js/admin-confirm.js')) ?>" defer></script>
<script src="/assets/js/admin-menu.js?v=<?= (int)@filemtime(__DIR__ . '/../assets/js/admin-menu.js') ?>"></script>
<?php require __DIR__ . '/../../src/includes/admin-layout-end.php'; ?>
