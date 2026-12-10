<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/app/bootstrap.php';

function assets_masterdata_delivery(array $payload): bool {
    $base = rtrim((string) assets_env('MASTERDATA_BASE_URL',''), '/'); $key=(string) assets_env('MASTERDATA_API_KEY','');
    if ($base==='' || $key==='') throw new RuntimeException('MasterData notification delivery is not configured.');
    $context=stream_context_create(['http'=>['method'=>'POST','header'=>"Content-Type: application/json\r\nX-Api-Key: $key\r\n",'content'=>json_encode($payload,JSON_THROW_ON_ERROR),'timeout'=>15,'ignore_errors'=>true]]);
    $body=@file_get_contents($base.'/assets-notification-delivery.php',false,$context); $response=json_decode((string)$body,true); return is_array($response) && ($response['ok']??false)===true;
}
$pdo=assets_db();
$pdo->prepare("INSERT IGNORE INTO notification_outbox (delivery_key,event_type,recipient_employee_id,payload,next_attempt_at) SELECT SHA2(CONCAT('inspection:',ir.id,':',CURDATE()),256),'inspection_due',a.responsible_employee_id,JSON_OBJECT('asset_id',BIN_TO_UUID(a.id),'asset_description',a.description,'inspection_type',ir.inspection_type,'next_due_on',ir.next_due_on),UTC_TIMESTAMP() FROM inspection_requirements ir JOIN assets a ON a.id=ir.asset_id WHERE a.lifecycle_status='active' AND ir.status_override='normal' AND ir.next_due_on <= DATE_ADD(CURDATE(),INTERVAL 30 DAY) AND ir.next_due_on IS NOT NULL")->execute();
$pending=$pdo->query("SELECT * FROM notification_outbox WHERE delivered_at IS NULL AND next_attempt_at<=UTC_TIMESTAMP() ORDER BY id LIMIT 100")->fetchAll();
foreach($pending as $row){ try { if (!assets_masterdata_delivery(['event_type'=>$row['event_type'],'recipient_employee_id'=>$row['recipient_employee_id'],'payload'=>json_decode($row['payload'],true,512,JSON_THROW_ON_ERROR),'delivery_key'=>$row['delivery_key']])) throw new RuntimeException('Delivery rejected.'); $pdo->prepare('UPDATE notification_outbox SET delivered_at=UTC_TIMESTAMP(),attempts=attempts+1,last_error=NULL WHERE id=?')->execute([$row['id']]); } catch(Throwable $e) { $pdo->prepare('UPDATE notification_outbox SET attempts=attempts+1,last_error=?,next_attempt_at=DATE_ADD(UTC_TIMESTAMP(),INTERVAL LEAST(3600,POWER(2,attempts+1)*60) SECOND) WHERE id=?')->execute([substr($e->getMessage(),0,500),$row['id']]); } }
echo "Processed ".count($pending)." notification(s).\n";
