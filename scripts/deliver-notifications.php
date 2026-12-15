<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/app/bootstrap.php';

function assets_masterdata_delivery(array $payload): ?string {
    $base=rtrim((string)assets_env('MASTERDATA_BASE_URL',''),'/'); $key=(string)assets_env('MASTERDATA_API_KEY','');
    if($base===''||$key==='')throw new RuntimeException('MasterData notification delivery is not configured.');
    $context=stream_context_create(['http'=>['method'=>'POST','header'=>"Content-Type: application/json\r\nX-Api-Key: $key\r\n",'content'=>json_encode($payload,JSON_THROW_ON_ERROR),'timeout'=>15,'ignore_errors'=>true,'follow_location'=>0]]);
    $response=json_decode((string)@file_get_contents($base.'/assets-notification-delivery.php',false,$context),true);
    return is_array($response)&&($response['ok']??false)===true ? ($response['status'] ?? null) : null;
}
function assets_queue(PDO $pdo,string $event,?int $employee,array $payload,string $cycle): void {
    $key=hash('sha256',$event.'|'.($payload['asset_id']??'').'|'.($payload['item_id']??'').'|'.$cycle);
    if (in_array('--dry-run', $_SERVER['argv'], true)) {
        $existing = $pdo->prepare('SELECT 1 FROM notification_outbox WHERE delivery_key=?');
        $existing->execute([$key]);
        if (!$existing->fetchColumn()) echo json_encode(['event'=>$event,'item_id'=>$payload['item_id'],'due_date'=>$payload['due_date'],'employee_id'=>$employee], JSON_THROW_ON_ERROR)."\n";
        return;
    }
    $pdo->prepare('INSERT IGNORE INTO notification_outbox(delivery_key,event_type,recipient_employee_id,payload,next_attempt_at) VALUES(?,?,?,?,UTC_TIMESTAMP())')->execute([$key,$event,$employee,json_encode($payload,JSON_THROW_ON_ERROR)]);
}
$mode = $_SERVER['argv'][1] ?? '';
if (count($_SERVER['argv']) > 2 || ($mode !== '' && $mode !== '--dry-run' && !preg_match('/^--probe-employee=[1-9][0-9]*$/D',$mode))) {
    fwrite(STDERR,"Usage: php scripts/deliver-notifications.php [--dry-run | --probe-employee=ID]\n");
    exit(2);
}
if (str_starts_with($mode,'--probe-employee=')) {
    $employee = (int)substr($mode, strlen('--probe-employee='));
    $status = assets_masterdata_delivery([
        'event_type'=>'asset_assigned','recipient_employee_id'=>$employee,
        'payload'=>['asset_description'=>'Notification delivery test — no action required'],
        'delivery_key'=>bin2hex(random_bytes(32)),
    ]);
    echo 'Test delivery: '.($status ?? 'rejected')."\n";
    exit($status === 'delivered' ? 0 : 1);
}
if ($mode === '' && is_file(dirname(__DIR__).'/storage/notifications.paused')) {
    echo "Assets notification processing is paused.\n";
    exit;
}
$today=new DateTimeImmutable('today',new DateTimeZone('Europe/London'));$date=$today->format('Y-m-d');$week=$today->format('o-W');$pdo=assets_db();
if ($mode === '' && (int)$pdo->query("SELECT GET_LOCK(CONCAT(DATABASE(),':notifications'),0)")->fetchColumn() !== 1) {
    echo "Assets notification worker is already running.\n";
    exit;
}
$items=$pdo->prepare("SELECT ir.id,BIN_TO_UUID(a.id) asset_id,a.description,ir.inspection_type,ir.next_due_on,a.responsible_employee_id,DATEDIFF(ir.next_due_on,:today) days_to_due FROM inspection_requirements ir JOIN assets a ON a.id=ir.asset_id WHERE a.lifecycle_status='active' AND ir.status_override='normal' AND ir.next_due_on<=:cutoff");$items->execute(['today'=>$date,'cutoff'=>$today->modify('+30 days')->format('Y-m-d')]);
foreach($items as $row){$days=(int)$row['days_to_due'];$event=$days===30?'inspection_reminder_30':($days===7?'inspection_reminder_7':($days===0?'inspection_due':($days<0&&$today->format('N')==='1'?'inspection_overdue_weekly':null)));if($event===null)continue;$payload=['asset_id'=>$row['asset_id'],'asset_description'=>$row['description'],'item_id'=>(int)$row['id'],'inspection_type'=>$row['inspection_type'],'due_date'=>$row['next_due_on']];assets_queue($pdo,$event,$row['responsible_employee_id']?(int)$row['responsible_employee_id']:null,$payload,$days<0?$week:$date);if($days<=-7&&$today->format('N')==='1')assets_queue($pdo,'inspection_overdue_escalation',null,$payload,$week);}
$items=$pdo->prepare("SELECT f.id,BIN_TO_UUID(a.id) asset_id,a.description,f.finding_text,f.target_completion_on,f.action_owner_employee_id,DATEDIFF(f.target_completion_on,:today) days_to_due FROM findings f JOIN assets a ON a.id=f.asset_id WHERE a.lifecycle_status='active' AND f.status='open' AND f.target_completion_on<=:cutoff");$items->execute(['today'=>$date,'cutoff'=>$today->modify('+7 days')->format('Y-m-d')]);
foreach($items as $row){$days=(int)$row['days_to_due'];$event=$days===7?'action_reminder_7':($days===0?'action_due':($days<0&&$today->format('N')==='1'?'action_overdue_weekly':null));if($event===null)continue;$payload=['asset_id'=>$row['asset_id'],'asset_description'=>$row['description'],'item_id'=>(int)$row['id'],'action_text'=>$row['finding_text'],'due_date'=>$row['target_completion_on']];assets_queue($pdo,$event,$row['action_owner_employee_id']?(int)$row['action_owner_employee_id']:null,$payload,$days<0?$week:$date);if($days<=-7&&$today->format('N')==='1')assets_queue($pdo,'action_overdue_escalation',null,$payload,$week);}
if (in_array('--dry-run', $_SERVER['argv'], true)) {
    echo 'Pending deliveries: '.$pdo->query('SELECT COUNT(*) FROM notification_outbox WHERE delivered_at IS NULL AND next_attempt_at<=UTC_TIMESTAMP()')->fetchColumn()."\n";
    exit;
}
$pending = $pdo->query('SELECT * FROM notification_outbox WHERE delivered_at IS NULL AND next_attempt_at<=UTC_TIMESTAMP() ORDER BY id LIMIT 100')->fetchAll();
$failed = 0;
foreach ($pending as $row) {
    try {
        $status = assets_masterdata_delivery([
            'event_type'=>$row['event_type'],'recipient_employee_id'=>$row['recipient_employee_id'],
            'payload'=>json_decode($row['payload'],true,512,JSON_THROW_ON_ERROR),'delivery_key'=>$row['delivery_key'],
        ]);
        if (!in_array($status,['delivered','suppressed'],true)) throw new RuntimeException('Delivery rejected.');
        $pdo->prepare('UPDATE notification_outbox SET delivered_at=UTC_TIMESTAMP(),attempts=attempts+1,last_error=NULL WHERE id=?')
            ->execute([$row['id']]);
    } catch (Throwable $error) {
        $failed++;
        $pdo->prepare('UPDATE notification_outbox SET next_attempt_at=DATE_ADD(UTC_TIMESTAMP(), INTERVAL LEAST(3600,POWER(2,LEAST(attempts,6)+1)*60) SECOND),
            attempts=attempts+1,last_error=? WHERE id=?')->execute([substr($error->getMessage(),0,500),$row['id']]);
    }
}
echo 'Processed '.count($pending)." notification(s), $failed queued for retry.\n";
exit($failed === 0 ? 0 : 1);
