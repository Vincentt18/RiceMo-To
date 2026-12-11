<?php
declare(strict_types=1);
require_once __DIR__ . '/../../../src/includes/bootstrap.php';
$user = require_api_role(['admin']);
if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_response(['error' => 'Method not allowed'], 405);
verify_csrf();
$data = read_json();
$ingredientId = filter_var($data['ingredient_id'] ?? null, FILTER_VALIDATE_INT);
$quantity = filter_var($data['quantity'] ?? null, FILTER_VALIDATE_FLOAT);
$action = (string)($data['action'] ?? '');
$note = substr(trim((string)($data['note'] ?? '')), 0, 255);
if (!$ingredientId || $quantity === false || !is_finite($quantity) || !in_array($action, ['stock_in','wastage'], true)) {
    json_response(['error' => 'Choose a valid ingredient, positive quantity, and stock-in or wastage action'], 422);
}
// Stock is kept to 3 decimals (DECIMAL(12,3)). One change is capped so a typo (an extra zero, "1e9") can't wreck the count.
const MAX_ADJUSTMENT = 1000000;
const MAX_STOCK = 999999999.999;
$quantity = round($quantity, 3);
if ($quantity <= 0) {
    json_response(['error' => 'Enter a quantity of at least 0.001.'], 422);
}
if ($quantity > MAX_ADJUSTMENT) {
    json_response(['error' => 'That quantity is too large. One change can be at most 1,000,000. Check for an extra zero.'], 422);
}
$pdo = db();
try {
    $pdo->beginTransaction();
    $stmt = $pdo->prepare('SELECT id,quantity FROM ingredients WHERE id=? FOR UPDATE');
    $stmt->execute([$ingredientId]);
    $ingredient = $stmt->fetch();
    if (!$ingredient) throw new DomainException('Ingredient not found');
    if ($action === 'wastage' && (float)$ingredient['quantity'] < $quantity) throw new DomainException('Wastage cannot exceed available stock');
    $delta = $action === 'stock_in' ? $quantity : -$quantity;
    if ((float)$ingredient['quantity'] + $delta > MAX_STOCK) throw new DomainException('That would put more in stock than the system can record. Check the quantity.');
    $pdo->prepare('UPDATE ingredients SET quantity=quantity+? WHERE id=?')->execute([$delta,$ingredientId]);
    $pdo->prepare('INSERT INTO inventory_logs (ingredient_id,user_id,action,quantity,note) VALUES (?,?,?,?,?)')->execute([$ingredientId,$user['id'],$action,$quantity,$note ?: null]);
    $pdo->prepare("INSERT INTO activity_logs (user_id,action,entity_type,entity_id,details_json) VALUES (?,?,?,?,JSON_OBJECT('quantity',?,'note',?))")->execute([$user['id'],'inventory_'.$action,'ingredient',$ingredientId,$quantity,$note]);
    $pdo->commit();
    json_response(['ok'=>true,'quantity'=>round((float)$ingredient['quantity'] + $delta, 3)]);
} catch (DomainException $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    json_response(['error'=>$e->getMessage()],422);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    report_error($e);
    json_response(['error'=>'Inventory update failed'],500);
}
