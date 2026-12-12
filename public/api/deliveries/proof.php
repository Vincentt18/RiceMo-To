<?php
declare(strict_types=1);
require_once __DIR__ . '/../../../src/includes/bootstrap.php';
$viewer=require_role(['admin','rider']);
$orderId=filter_var($_GET['order_id']??null,FILTER_VALIDATE_INT);
if(!$orderId){http_response_code(400);exit('Invalid order');}
$stmt=db()->prepare('SELECT image_path,rider_id FROM delivery_proofs WHERE order_id=?');
$stmt->execute([$orderId]);
$proof=$stmt->fetch();
// Riders may only open the proof photos of their own deliveries.
if($proof&&$viewer['role']==='rider'&&(int)$proof['rider_id']!==(int)$viewer['id']) $proof=false;
// Photos are deleted after DeliveryProofRetention::KEEP_DAYS days; the delivery record stays.
if($proof&&$proof['image_path']===''){
    http_response_code(410);
    header('Content-Type: text/plain; charset=utf-8');
    exit('This delivery photo was deleted after '.DeliveryProofRetention::KEEP_DAYS.' days, as the Privacy Notice says.');
}
if(!$proof||!preg_match('/^delivery-proofs\/[a-f0-9]{48}\.(?:jpg|png|webp)$/',$proof['image_path'])){
    http_response_code(404);exit('Proof not found');
}
$storage=realpath(__DIR__.'/../../../src/storage/delivery-proofs');
$file=$storage?realpath($storage.DIRECTORY_SEPARATOR.basename($proof['image_path'])):false;
if(!$storage||!$file||!str_starts_with($file,$storage.DIRECTORY_SEPARATOR)||!is_file($file)){
    http_response_code(404);exit('Proof not found');
}
$mime=(new finfo(FILEINFO_MIME_TYPE))->file($file);
if(!in_array($mime,['image/jpeg','image/png','image/webp'],true)){http_response_code(415);exit('Unsupported proof format');}
header('Content-Type: '.$mime);
header('Content-Length: '.filesize($file));
header('Content-Disposition: inline; filename="delivery-proof-'.$orderId.'"');
header('X-Content-Type-Options: nosniff');
readfile($file);
