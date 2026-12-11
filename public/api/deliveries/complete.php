<?php
declare(strict_types=1);
require_once __DIR__ . '/../../../src/includes/bootstrap.php';
require_once __DIR__ . '/../../../src/includes/image_upload.php';
$rider = require_api_role(['rider']);
if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_response(['error'=>'Method not allowed'],405);
verify_csrf();
$orderId = filter_var($_POST['order_id'] ?? null,FILTER_VALIDATE_INT);
$upload = $_FILES['proof'] ?? null;
if (!$orderId || !is_array($upload) || ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) json_response(['error'=>'Order and proof photo are required'],422);
$directory = __DIR__ . '/../../../src/storage/delivery-proofs';
try {
    $filename = store_uploaded_image($upload, $directory, 5 * 1024 * 1024, 'Proof photo', 0700);
} catch (ImageUploadException $e) {
    json_response(['error'=>$e->getMessage()],422);
} catch (Throwable $e) {
    report_error($e);
    json_response(['error'=>'Could not store proof photo'],500);
}
$path = $directory . DIRECTORY_SEPARATOR . $filename;

$pdo = db();
try {
    $pdo->beginTransaction();
    $stmt = $pdo->prepare("SELECT id,status,payment_method FROM orders WHERE id=? AND rider_id=? FOR UPDATE");
    $stmt->execute([$orderId,$rider['id']]);
    $order = $stmt->fetch();
    if (!$order || $order['status'] !== 'out_for_delivery') throw new DomainException('This delivery is not assigned to you or is no longer active');
    $relative = 'delivery-proofs/' . $filename;
    $pdo->prepare('INSERT INTO delivery_proofs (order_id,rider_id,image_path,cod_remitted_at) VALUES (?,?,?,NULL)')
        ->execute([$orderId,$rider['id'],$relative]);
    $pdo->prepare("UPDATE orders SET status='completed',completed_at=NOW(),payment_status=IF(payment_method='cod','paid',payment_status) WHERE id=?")->execute([$orderId]);
    $pdo->prepare("INSERT INTO order_status_history (order_id,status,changed_by) VALUES (?,'completed',?)")->execute([$orderId,$rider['id']]);
    $pdo->prepare("INSERT INTO activity_logs (user_id,action,entity_type,entity_id) VALUES (?,'delivery_completed','order',?)")->execute([$rider['id'],$orderId]);
    $pdo->commit();
    OrderNotificationService::queue((int)$orderId, 'completed');
    json_response(['ok'=>true]);
} catch (DomainException $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    if (is_file($path)) unlink($path);
    json_response(['error'=>$e->getMessage()],422);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    if (is_file($path)) unlink($path);
    report_error($e);
    json_response(['error'=>'Unable to complete delivery'],500);
}
