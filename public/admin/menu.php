<?php
declare(strict_types=1);
require_once __DIR__ . '/../../src/includes/bootstrap.php';
require_once __DIR__ . '/../../src/includes/image_upload.php';
require_role(['admin']);
$pdo = db();
$error = '';
$notice = '';
/** "Chicken & Pork Bowls" -> "chicken-pork-bowls". Lowercase first, so capital letters are kept. */
$makeSlug = static function (string $text, string $fallbackPrefix): string {
    $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text);
    // Some systems spell accents out ("ñ" -> "~n", "é" -> "'e"); drop the marks so "Bañera" -> "banera".
    $ascii = is_string($ascii) ? preg_replace('/[\'"`^~]/', '', $ascii) : $text;
    $slug = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($ascii)), '-');
    return $slug !== '' ? $slug : $fallbackPrefix . '-' . bin2hex(random_bytes(4));
};
/** Adds -2, -3 ... until no other row in $table uses the slug. */
$uniqueSlug = static function (PDO $pdo, string $table, string $base, int $maxLength): string {
    $base = substr($base, 0, $maxLength);
    $slug = $base;
    $check = $pdo->prepare("SELECT id FROM $table WHERE slug=?");
    for ($suffix = 2; ; $suffix++) {
        $check->execute([$slug]);
        if (!$check->fetch()) return $slug;
        $suffixText = '-' . $suffix;
        $slug = substr($base, 0, $maxLength - strlen($suffixText)) . $suffixText;
    }
};
$newUploadedImage = null;   // photo stored during this request (removed again if saving fails)
$obsoleteImage = null;      // photo to delete once the change is committed
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        // A request larger than post_max_size arrives with empty $_POST/$_FILES.
        if ($_POST === [] && $_FILES === [] && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
            throw new InvalidArgumentException('That photo is too large to upload. Choose an image under 5 MB.');
        }
        verify_csrf();
        $pdo->beginTransaction();
        $action = (string)($_POST['action'] ?? 'save');
        if ($action === 'reorder_categories') {
            $order = $_POST['category_order'] ?? null;
            if (!is_array($order) || $order === []) throw new InvalidArgumentException('Send the full category order.');
            $ids = [];
            foreach ($order as $value) {
                $id = filter_var($value, FILTER_VALIDATE_INT);
                if (!$id || $id < 1 || isset($ids[$id])) throw new InvalidArgumentException('The category order contains an invalid entry.');
                $ids[$id] = true;
            }
            $existing = array_map('intval', $pdo->query('SELECT id FROM categories FOR UPDATE')->fetchAll(PDO::FETCH_COLUMN));
            sort($existing);
            $sent = array_keys($ids);
            sort($sent);
            if ($existing !== $sent) throw new DomainException('Categories changed in another window. Reload the page and try again.');
            $update = $pdo->prepare('UPDATE categories SET sort_order=? WHERE id=?');
            $position = 1;
            foreach (array_keys($ids) as $id) $update->execute([$position++, $id]);
            $pdo->prepare("INSERT INTO activity_logs (user_id,action,entity_type,entity_id) VALUES (?,'categories_reordered','category',NULL)")->execute([current_user()['id']]);
            $pdo->commit();
            $notice = 'Category order saved.';
        } elseif ($action === 'add_category') {
            $categoryName = trim((string)($_POST['category_name'] ?? ''));
            if ($categoryName === '' || strlen($categoryName) > 80) {
                throw new InvalidArgumentException('Enter a category name up to 80 characters.');
            }
            $nameCheck = $pdo->prepare('SELECT id FROM categories WHERE name=?');
            $nameCheck->execute([$categoryName]);
            if ($nameCheck->fetch()) {
                throw new DomainException('A category with that name already exists.');
            }

            $slug = $uniqueSlug($pdo, 'categories', $makeSlug($categoryName, 'category'), 90);

            $sortOrder = (int)$pdo->query('SELECT COALESCE(MAX(sort_order),0)+1 FROM categories')->fetchColumn();
            $pdo->prepare('INSERT INTO categories (name,slug,sort_order) VALUES (?,?,?)')->execute([$categoryName,$slug,$sortOrder]);
            $entityId = (int)$pdo->lastInsertId();
            $pdo->prepare("INSERT INTO activity_logs (user_id,action,entity_type,entity_id) VALUES (?,'category_created','category',?)")->execute([current_user()['id'],$entityId]);
            $pdo->commit();
            $notice = 'Category added.';
        } elseif ($action === 'delete_category') {
            $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT);
            if (!$id || $id < 1) throw new InvalidArgumentException('Choose a valid category to delete.');
            $categoryCheck = $pdo->prepare('SELECT id FROM categories WHERE id=? FOR UPDATE');
            $categoryCheck->execute([$id]);
            if (!$categoryCheck->fetch()) throw new DomainException('Category not found.');
            $pdo->prepare('DELETE FROM categories WHERE id=?')->execute([$id]);
            $pdo->prepare("INSERT INTO activity_logs (user_id,action,entity_type,entity_id) VALUES (?,'category_deleted','category',?)")->execute([current_user()['id'],$id]);
            $pdo->commit();
            $notice = 'Category deleted. Menu items in it are now uncategorized.';
        } elseif ($action === 'delete_menu_item') {
            $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT);
            if (!$id) throw new InvalidArgumentException('Choose a valid menu item to delete.');
            $itemCheck = $pdo->prepare('SELECT id,image_url FROM menu_items WHERE id=? FOR UPDATE');
            $itemCheck->execute([$id]);
            $deletedItem = $itemCheck->fetch();
            if (!$deletedItem) throw new DomainException('Menu item not found.');
            $obsoleteImage = $deletedItem['image_url'];
            $pdo->prepare('DELETE FROM menu_items WHERE id=?')->execute([$id]);
            $pdo->prepare("INSERT INTO activity_logs (user_id,action,entity_type,entity_id) VALUES (?,'menu_deleted','menu_item',?)")->execute([current_user()['id'],$id]);
            $pdo->commit();
            $notice = 'Menu item deleted.';
        } elseif ($action === 'delete_addon') {
            $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT);
            if (!$id) throw new InvalidArgumentException('Choose a valid add-on to delete.');
            $addonCheck = $pdo->prepare('SELECT id FROM addons WHERE id=? FOR UPDATE');
            $addonCheck->execute([$id]);
            if (!$addonCheck->fetch()) throw new DomainException('Add-on not found.');
            $pdo->prepare('DELETE FROM addons WHERE id=?')->execute([$id]);
            $pdo->prepare("INSERT INTO activity_logs (user_id,action,entity_type,entity_id) VALUES (?,'addon_deleted','addon',?)")->execute([current_user()['id'],$id]);
            $pdo->commit();
            $notice = 'Add-on deleted.';
        } elseif ($action === 'addon') {
            $addonName = trim((string)($_POST['addon_name'] ?? ''));
            $addonPriceCents = Money::toCents((string)($_POST['addon_price'] ?? ''));
            if ($addonName === '' || strlen($addonName)>100 || $addonPriceCents<0) throw new InvalidArgumentException('Enter a valid add-on name and price.');
            if ($addonPriceCents > 10000000) throw new InvalidArgumentException('Add-on prices can be at most ₱100,000.');
            $addonPrice = Money::fromCents($addonPriceCents);
            $pdo->prepare('INSERT INTO addons (name,price) VALUES (?,?)')->execute([$addonName,$addonPrice]);
            $entityId=(int)$pdo->lastInsertId();
            $pdo->prepare("INSERT INTO activity_logs (user_id,action,entity_type,entity_id) VALUES (?,'addon_created','addon',?)")->execute([current_user()['id'],$entityId]);
            $pdo->commit();
            $notice='Add-on added.';
        } elseif ($action === 'save') {
            $id=filter_var($_POST['id']??null,FILTER_VALIDATE_INT);
            $name=trim((string)($_POST['name']??''));
            $description=trim((string)($_POST['description']??''));
            $categoryId=filter_var($_POST['category_id']??null,FILTER_VALIDATE_INT);
            $priceCents=Money::toCents((string)($_POST['price']??''));
            $price=Money::fromCents($priceCents);
            $image=trim((string)($_POST['image_url']??''));
            if($name===''||strlen($name)>120||$priceCents<=0||strlen($description)>3000) throw new InvalidArgumentException('Enter a name, description under 3,000 characters, and positive price.');
            if($priceCents>10000000) throw new InvalidArgumentException('Menu prices can be at most ₱100,000.');
            $previousImage=null;
            if($id){
                $previousStmt=$pdo->prepare('SELECT image_url FROM menu_items WHERE id=? FOR UPDATE');
                $previousStmt->execute([$id]);
                $previousRow=$previousStmt->fetch();
                if(!$previousRow) throw new DomainException('Menu item not found.');
                $previousImage=$previousRow['image_url'];
            }
            $imageFile=$_FILES['image_file']??null;
            if(is_array($imageFile)&&(int)($imageFile['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_NO_FILE){
                try{
                    $newUploadedImage=MENU_IMAGE_URL_PREFIX.store_uploaded_image($imageFile,menu_image_directory(),5*1024*1024,'Menu photo');
                }catch(ImageUploadException $e){
                    throw new InvalidArgumentException($e->getMessage(),0,$e);
                }
                $image=$newUploadedImage;
            }elseif($image!==''&&!is_uploaded_menu_image($image)&&(!filter_var($image,FILTER_VALIDATE_URL)||parse_url($image,PHP_URL_SCHEME)!=='https')){
                throw new InvalidArgumentException('Upload a photo or paste an image link that starts with https://.');
            }
            if($previousImage!==null&&$previousImage!==($image?:null)) $obsoleteImage=$previousImage;
            if(strlen($image)>500) throw new InvalidArgumentException('That image link is too long (500 characters at most). Upload the photo instead.');
            if($id){
                $pdo->prepare('UPDATE menu_items SET category_id=?,name=?,description=?,image_url=?,price=?,is_available=? WHERE id=?')->execute([$categoryId?:null,$name,$description?:null,$image?:null,$price,isset($_POST['is_available'])?1:0,$id]);
                $entityId=$id;$actionName='menu_updated';
            }else{
                $slug=$uniqueSlug($pdo,'menu_items',$makeSlug($name,'menu'),140);
                $pdo->prepare('INSERT INTO menu_items (category_id,name,slug,description,image_url,price,is_available) VALUES (?,?,?,?,?,?,?)')->execute([$categoryId?:null,$name,$slug,$description?:null,$image?:null,$price,isset($_POST['is_available'])?1:0]);
                $entityId=(int)$pdo->lastInsertId();$actionName='menu_created';
            }
            $pdo->prepare('INSERT INTO activity_logs (user_id,action,entity_type,entity_id) VALUES (?,?,?,?)')->execute([current_user()['id'],$actionName,'menu_item',$entityId]);
            $pdo->commit();
            $notice='Menu item saved.';
        } else {
            throw new InvalidArgumentException('Choose a valid menu action.');
        }
    } catch (InvalidArgumentException|DomainException $e) {if($pdo->inTransaction())$pdo->rollBack();$error=$e->getMessage();}
    catch (Throwable $e) {if($pdo->inTransaction())$pdo->rollBack();report_error($e);$error='Unable to save that change. Check for duplicate names or try again.';}
    if ($error !== '') {
        // Nothing was saved: drop the photo uploaded in this request.
        delete_uploaded_menu_image($newUploadedImage);
    } elseif ($obsoleteImage !== null) {
        // The change is committed: the replaced or deleted item's photo is no longer used.
        $stillUsed = $pdo->prepare('SELECT COUNT(*) FROM menu_items WHERE image_url=?');
        $stillUsed->execute([$obsoleteImage]);
        if ((int)$stillUsed->fetchColumn() === 0) delete_uploaded_menu_image($obsoleteImage);
    }
}
$items=$pdo->query('SELECT m.*,c.name AS category FROM menu_items m LEFT JOIN categories c ON c.id=m.category_id ORDER BY m.name')->fetchAll();
$categories=$pdo->query('SELECT id,name FROM categories ORDER BY sort_order')->fetchAll();
$addons=$pdo->query('SELECT id,name,price,is_available FROM addons ORDER BY name')->fetchAll();
$csrf=csrf_token();
$pageTitle='Menu management — Rice Mo’To';
$showAdminConfirm=true;
$adminUser = current_user();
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
        <li><span><b><?= h($addon['name']) ?></b><small>₱<?= Money::display((string)$addon['price']) ?> · <?= (int)$addon['is_available'] ? 'Available' : 'Unavailable' ?></small></span>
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
