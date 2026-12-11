<?php
declare(strict_types=1);
require_once __DIR__ . '/../../../src/includes/bootstrap.php';
$admin=require_api_role(['admin']);
if($_SERVER['REQUEST_METHOD']!=='POST')json_response(['error'=>'Method not allowed'],405);
verify_csrf();
$data=read_json();$orderId=filter_var($data['order_id']??null,FILTER_VALIDATE_INT);
if(!$orderId)json_response(['error'=>'A valid order is required'],422);
$pdo=db();
try{
    $pdo->beginTransaction();
    $stmt=$pdo->prepare("SELECT o.id,o.payment_method,o.status,p.cod_remitted_at FROM orders o JOIN delivery_proofs p ON p.order_id=o.id WHERE o.id=? FOR UPDATE");
    $stmt->execute([$orderId]);$order=$stmt->fetch();
    if(!$order||$order['payment_method']!=='cod'||$order['status']!=='completed')throw new DomainException('This order is not awaiting COD remittance');
    if($order['cod_remitted_at']!==null)throw new DomainException('Remittance has already been confirmed');
    $pdo->prepare('UPDATE delivery_proofs SET cod_remitted_at=NOW() WHERE order_id=?')->execute([$orderId]);
    $pdo->prepare("INSERT INTO activity_logs (user_id,action,entity_type,entity_id) VALUES (?,'cod_remittance_confirmed','order',?)")->execute([$admin['id'],$orderId]);
    $pdo->commit();
    json_response(['ok'=>true]);
}catch(DomainException $e){
    if($pdo->inTransaction())$pdo->rollBack();
    json_response(['error'=>$e->getMessage()],422);
}catch(Throwable $e){
    if($pdo->inTransaction())$pdo->rollBack();
    report_error($e);
    json_response(['error'=>'Unable to confirm remittance'],500);
}
