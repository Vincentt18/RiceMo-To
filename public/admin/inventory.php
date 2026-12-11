<?php
declare(strict_types=1);
require_once __DIR__ . '/../../src/includes/bootstrap.php';
$user = require_role(['admin']);
$pdo = db();
$error = '';
$notice = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        verify_csrf();
        $action = (string)($_POST['action'] ?? 'save_recipe');
        if ($action === 'delete_ingredient') {
            $ingredientId = filter_var($_POST['ingredient_id'] ?? null, FILTER_VALIDATE_INT);
            if (!$ingredientId) throw new InvalidArgumentException('Choose a valid ingredient to delete.');
            $pdo->beginTransaction();
            $ingredientCheck = $pdo->prepare('SELECT id FROM ingredients WHERE id=? FOR UPDATE');
            $ingredientCheck->execute([$ingredientId]);
            if (!$ingredientCheck->fetch()) throw new DomainException('Ingredient not found.');

            $referenceCheck = $pdo->prepare(
                'SELECT
                    (SELECT COUNT(*) FROM recipes WHERE ingredient_id=?) AS menu_recipes,
                    (SELECT COUNT(*) FROM addon_recipes WHERE ingredient_id=?) AS addon_recipes,
                    (SELECT COUNT(*) FROM inventory_logs WHERE ingredient_id=?) AS stock_history'
            );
            $referenceCheck->execute([$ingredientId, $ingredientId, $ingredientId]);
            $references = $referenceCheck->fetch();
            if ((int)$references['stock_history'] > 0) {
                throw new DomainException('This ingredient has stock history and cannot be deleted.');
            }
            if ((int)$references['menu_recipes'] > 0 || (int)$references['addon_recipes'] > 0) {
                throw new DomainException('Remove this ingredient from all menu and add-on recipes before deleting it.');
            }

            $pdo->prepare('DELETE FROM ingredients WHERE id=?')->execute([$ingredientId]);
            $pdo->prepare("INSERT INTO activity_logs (user_id,action,entity_type,entity_id) VALUES (?,'ingredient_deleted','ingredient',?)")->execute([$user['id'], $ingredientId]);
            $pdo->commit();
            $notice = 'Ingredient deleted.';
        } elseif ($action === 'save_recipe') {
            $kind = (string)($_POST['recipe_kind'] ?? 'menu');
            if(!in_array($kind,['menu','addon'],true)) throw new InvalidArgumentException('Choose a valid recipe type.');
            $ownerField = $kind === 'addon' ? 'addon_id' : 'menu_item_id';
            $ownerTable = $kind === 'addon' ? 'addons' : 'menu_items';
            $recipeTable = $kind === 'addon' ? 'addon_recipes' : 'recipes';
            $entityType = $kind === 'addon' ? 'addon' : 'menu_item';
            $menuId = filter_var($_POST[$ownerField] ?? null,FILTER_VALIDATE_INT);
            $recipeInput = $_POST['recipe'] ?? [];
            if (!$menuId || !is_array($recipeInput)) throw new InvalidArgumentException('Choose a valid menu item and recipe quantities.');
            $pdo->beginTransaction();
            $menuCheck=$pdo->prepare("SELECT id FROM $ownerTable WHERE id=? FOR UPDATE");
            $menuCheck->execute([$menuId]);
            if (!$menuCheck->fetch()) throw new DomainException('Recipe owner not found.');
            $pdo->prepare("DELETE FROM $recipeTable WHERE $ownerField=?")->execute([$menuId]);
            $insert=$pdo->prepare("INSERT INTO $recipeTable ($ownerField,ingredient_id,quantity) VALUES (?,?,?)");
            foreach($recipeInput as $ingredientId=>$rawQuantity){
                $ingredientId=filter_var($ingredientId,FILTER_VALIDATE_INT);
                $quantity=filter_var($rawQuantity,FILTER_VALIDATE_FLOAT);
                if(!$ingredientId||$quantity===false||!is_finite($quantity)||$quantity<0) throw new InvalidArgumentException('Recipe amounts must be zero or a positive quantity.');
                if($quantity>1000000) throw new InvalidArgumentException('Recipe amounts can be at most 1,000,000. Check for an extra zero.');
                $quantity=round($quantity,3);
                if($quantity>0) $insert->execute([$menuId,$ingredientId,$quantity]);
            }
            $pdo->prepare('INSERT INTO activity_logs (user_id,action,entity_type,entity_id) VALUES (?,?,?,?)')->execute([$user['id'],'recipe_updated',$entityType,$menuId]);
            $pdo->commit();
            $notice='Recipe saved.';
        } else {
            throw new InvalidArgumentException('Choose a valid inventory action.');
        }
    } catch (InvalidArgumentException|DomainException $e) {
        if($pdo->inTransaction())$pdo->rollBack();
        $error=$e->getMessage();
    } catch(Throwable $e) {
        if($pdo->inTransaction())$pdo->rollBack();
        report_error($e);
        $error='Unable to save recipe quantities.';
    }
}
$ingredients = $pdo->query('SELECT id,name,unit,quantity,low_stock_threshold FROM ingredients ORDER BY name')->fetchAll();
$stockStatus = static function (array $ingredient): string {
    $quantity = (float)$ingredient['quantity'];
    $threshold = (float)$ingredient['low_stock_threshold'];
    if ($quantity <= 0 || ($threshold > 0 && $quantity <= $threshold * 0.5)) return 'critical';
    if ($quantity <= $threshold) return 'low';
    return 'healthy';
};
$stockPriority = ['critical' => 0, 'low' => 1, 'healthy' => 2];
usort($ingredients, static fn(array $a, array $b): int => ($stockPriority[$stockStatus($a)] <=> $stockPriority[$stockStatus($b)]) ?: strcasecmp($a['name'], $b['name']));
$menuItems = $pdo->query('SELECT id,name FROM menu_items ORDER BY name')->fetchAll();
$addons = $pdo->query('SELECT id,name FROM addons ORDER BY name')->fetchAll();
$recipeRows = $pdo->query('SELECT menu_item_id,ingredient_id,quantity FROM recipes')->fetchAll();
$recipes = [];
foreach($recipeRows as $recipeRow) $recipes[(int)$recipeRow['menu_item_id']][(int)$recipeRow['ingredient_id']] = (float)$recipeRow['quantity'];
$addonRecipeRows=$pdo->query('SELECT addon_id,ingredient_id,quantity FROM addon_recipes')->fetchAll();
$addonRecipes=[];
foreach($addonRecipeRows as $recipeRow)$addonRecipes[(int)$recipeRow['addon_id']][(int)$recipeRow['ingredient_id']]=(float)$recipeRow['quantity'];
$logs = $pdo->query('SELECT l.action,l.quantity,l.note,l.created_at,i.name,u.name AS user_name FROM inventory_logs l JOIN ingredients i ON i.id=l.ingredient_id LEFT JOIN users u ON u.id=l.user_id ORDER BY l.created_at DESC LIMIT 20')->fetchAll();
$pageTitle = 'Inventory — Rice Mo’To';
$showAdminConfirm = true;
$adminUser = $user;
$adminActivePage = 'inventory';
$adminPageEyebrow = 'Kitchen supply';
$adminPageTitle = 'Inventory';
$adminPageDescription = 'Track ingredient levels, stock movements, and recipe quantities.';
require __DIR__ . '/../../src/includes/admin-layout-start.php';
?>
<main class="mx-auto max-w-7xl">
  <?php if ($error || $notice): ?><p role="<?= $error ? 'alert' : 'status' ?>" class="admin-flash <?= $error ? 'is-error' : 'is-success' ?>"><?= h($error ?: $notice) ?></p><?php endif; ?>
  <section class="admin-card inventory-card" aria-labelledby="inventory-heading">
    <header class="admin-section-heading">
      <div><h2 id="inventory-heading">Raw ingredients</h2><p>Ingredients are reserved when an order is placed and restored if it is cancelled.</p></div>
      <span class="admin-count-badge"><?= count($ingredients) ?> <?= count($ingredients) === 1 ? 'ingredient' : 'ingredients' ?></span>
    </header>
    <div class="admin-filter-bar">
      <label class="admin-search-field">Search ingredients<input type="search" data-inventory-search placeholder="Search by ingredient name" autocomplete="off"></label>
      <label class="admin-filter-field">Stock status<select data-inventory-status><option value="all">All statuses</option><option value="critical">Critical</option><option value="low">Low</option><option value="healthy">Healthy</option></select></label>
    </div>
    <div class="admin-table-scroll">
      <table class="admin-table inventory-table">
        <thead><tr><th scope="col">Ingredient</th><th scope="col">Stock level</th><th scope="col">Alert below</th><th scope="col">Status</th><th scope="col"><span class="sr-only">Actions</span></th></tr></thead>
        <tbody data-inventory-rows>
          <?php foreach ($ingredients as $ingredient):
              $quantity = (float)$ingredient['quantity'];
              $threshold = (float)$ingredient['low_stock_threshold'];
              $status = $stockStatus($ingredient);
              $statusLabel = ['critical' => 'Critical', 'low' => 'Low', 'healthy' => 'Healthy'][$status];
              $level = $threshold > 0 ? (int)min(100, max(0, round(($quantity / $threshold) * 100))) : ($quantity > 0 ? 100 : 0);
          ?>
            <tr data-inventory-row data-name="<?= h(mb_strtolower($ingredient['name'])) ?>" data-status="<?= h($status) ?>">
              <td data-label="Ingredient"><strong><?= h($ingredient['name']) ?></strong></td>
              <td data-label="Stock level">
                <div class="inventory-stock-value"><?= number_format($quantity,3) ?> <span><?= h($ingredient['unit']) ?></span></div>
                <div class="inventory-stock-track" role="meter" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?= $level ?>" aria-valuetext="<?= h($statusLabel . ', ' . number_format($quantity,3) . ' ' . $ingredient['unit']) ?>">
                  <span class="inventory-stock-fill is-<?= h($status) ?>" style="--stock-level: <?= $level ?>%"></span>
                </div>
              </td>
              <td data-label="Alert below"><?= number_format($threshold,3) ?> <?= h($ingredient['unit']) ?></td>
              <td data-label="Status"><span class="admin-badge is-<?= h($status) ?>"><?= h($statusLabel) ?></span></td>
              <td class="admin-table-actions" data-label="Actions">
                <details class="admin-row-menu">
                  <summary aria-label="<?= h('Actions for ' . $ingredient['name']) ?>">…</summary>
                  <div class="admin-row-menu-popover">
                    <button type="button" data-stock-open data-ingredient-id="<?= (int)$ingredient['id'] ?>">Stock received / movement</button>
                    <form method="post">
                      <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                      <input type="hidden" name="action" value="delete_ingredient">
                      <input type="hidden" name="ingredient_id" value="<?= (int)$ingredient['id'] ?>">
                      <button type="button" class="is-danger" data-delete-trigger data-delete-title="Delete ingredient?" data-delete-message="This ingredient can only be deleted if it has no recipe uses or stock history. This action cannot be undone.">Delete ingredient</button>
                    </form>
                  </div>
                </details>
              </td>
            </tr>
          <?php endforeach; ?>
          <?php if (!$ingredients): ?><tr><td colspan="5"><div class="admin-empty-state"><div><strong>No ingredients yet</strong>Add ingredients to begin tracking stock.</div></div></td></tr><?php endif; ?>
        </tbody>
      </table>
      <p class="admin-filter-empty" data-inventory-empty hidden>No ingredients match these filters.</p>
    </div>
  </section>

  <details class="admin-collapsible">
    <summary><span>Recipe quantities</span><small>Ingredient amounts per menu item and add-on</small></summary>
    <div class="admin-collapsible-content">
      <p class="admin-supporting-copy">Zero means the ingredient is not used. Ingredients linked to recipes or stock history cannot be deleted.</p>
      <h3 class="admin-subheading">Menu item recipes</h3>
      <div class="admin-recipe-grid">
        <?php foreach ($menuItems as $menuItem): ?>
          <form method="post" class="admin-recipe-card">
            <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
            <input type="hidden" name="action" value="save_recipe">
            <input type="hidden" name="recipe_kind" value="menu">
            <input type="hidden" name="menu_item_id" value="<?= (int)$menuItem['id'] ?>">
            <h4><?= h($menuItem['name']) ?></h4>
            <div class="admin-recipe-fields">
              <?php foreach ($ingredients as $ingredient): ?>
                <label><?= h($ingredient['name']) ?> (<?= h($ingredient['unit']) ?>)
                  <input name="recipe[<?= (int)$ingredient['id'] ?>]" type="number" min="0" step=".001" value="<?= h($recipes[(int)$menuItem['id']][(int)$ingredient['id']] ?? 0) ?>">
                </label>
              <?php endforeach; ?>
            </div>
            <button class="primary-button mt-4 w-full !py-2">Save recipe</button>
          </form>
        <?php endforeach; ?>
      </div>
      <h3 class="admin-subheading">Add-on recipes</h3>
      <div class="admin-recipe-grid">
        <?php foreach ($addons as $addon): ?>
          <form method="post" class="admin-recipe-card">
            <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
            <input type="hidden" name="action" value="save_recipe">
            <input type="hidden" name="recipe_kind" value="addon">
            <input type="hidden" name="addon_id" value="<?= (int)$addon['id'] ?>">
            <h4><?= h($addon['name']) ?></h4>
            <div class="admin-recipe-fields">
              <?php foreach ($ingredients as $ingredient): ?>
                <label><?= h($ingredient['name']) ?> (<?= h($ingredient['unit']) ?>)
                  <input name="recipe[<?= (int)$ingredient['id'] ?>]" type="number" min="0" step=".001" value="<?= h($addonRecipes[(int)$addon['id']][(int)$ingredient['id']] ?? 0) ?>">
                </label>
              <?php endforeach; ?>
            </div>
            <button class="primary-button mt-4 w-full !py-2">Save add-on recipe</button>
          </form>
        <?php endforeach; ?>
      </div>
    </div>
  </details>

  <details class="admin-collapsible">
    <summary><span>Recent inventory activity</span><small>Latest stock movements</small></summary>
    <div class="admin-collapsible-content admin-table-scroll">
      <table class="admin-table">
        <thead><tr><th scope="col">When</th><th scope="col">Ingredient</th><th scope="col">Action</th><th scope="col">Quantity</th><th scope="col">Note</th><th scope="col">By</th></tr></thead>
        <tbody>
          <?php foreach ($logs as $log): ?>
            <tr>
              <td><?= h(date('M j, Y g:i A', strtotime($log['created_at']))) ?></td>
              <td><?= h($log['name']) ?></td>
              <td><?= h(['stock_in' => 'Stock received', 'wastage' => 'Wastage', 'deduction' => 'Order deduction', 'restoration' => 'Stock restored'][$log['action']] ?? ucfirst(str_replace('_', ' ', $log['action']))) ?></td>
              <td><?= number_format((float)$log['quantity'],3) ?></td>
              <td><?= h($log['note'] ?? '—') ?></td>
              <td><?= h($log['user_name'] ?? 'System') ?></td>
            </tr>
          <?php endforeach; ?>
          <?php if (!$logs): ?><tr><td colspan="6">No inventory activity recorded yet.</td></tr><?php endif; ?>
        </tbody>
      </table>
    </div>
  </details>
</main>
<dialog class="admin-drawer-dialog" data-stock-drawer aria-labelledby="stock-drawer-title">
  <div class="admin-drawer-panel">
    <header class="admin-drawer-heading"><div><p>Inventory</p><h2 id="stock-drawer-title">Record stock movement</h2></div><button type="button" class="admin-icon-button" aria-label="Close stock movement panel" data-stock-close>×</button></header>
    <form class="admin-drawer-form" data-inventory-form>
      <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
      <div class="form-field"><label for="stock-ingredient">Ingredient</label><select id="stock-ingredient" name="ingredient_id" required><?php foreach ($ingredients as $ingredient): ?><option value="<?= (int)$ingredient['id'] ?>"><?= h($ingredient['name']) ?> (<?= h($ingredient['unit']) ?>)</option><?php endforeach; ?></select></div>
      <div class="form-field"><label for="stock-action">Movement</label><select id="stock-action" name="action"><option value="stock_in">Stock received</option><option value="wastage">Spoilage / wastage</option></select></div>
      <div class="form-field"><label for="stock-quantity">Quantity</label><input id="stock-quantity" name="quantity" type="number" min=".001" max="1000000" step=".001" required></div>
      <div class="form-field"><label for="stock-note">Note</label><input id="stock-note" name="note" maxlength="255" placeholder="Supplier, reason, reference"></div>
      <button class="primary-button w-full">Save movement</button>
      <p class="admin-form-message" role="status" aria-live="polite" data-inventory-message></p>
    </form>
  </div>
</dialog>
<dialog class="admin-delete-dialog" data-delete-dialog aria-labelledby="delete-dialog-title" aria-describedby="delete-dialog-message">
  <h2 id="delete-dialog-title">Delete item?</h2>
  <p id="delete-dialog-message">This action cannot be undone.</p>
  <div class="admin-delete-actions">
    <button class="admin-delete-cancel" type="button" data-delete-cancel autofocus>Cancel</button>
    <button class="admin-delete-continue" type="button" data-delete-confirm>Continue</button>
  </div>
</dialog>
<script src="<?= h(asset_url('/assets/js/admin-confirm.js')) ?>" defer></script>
<script nonce="<?= h(csp_nonce()) ?>">window.RiceMotoInventory={csrf:<?= json_encode(csrf_token()) ?>};</script><script src="<?= h(asset_url('/assets/js/inventory.js')) ?>"></script>
<?php require __DIR__ . '/../../src/includes/admin-layout-end.php'; ?>
