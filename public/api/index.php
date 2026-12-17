<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/app/AssetsRepository.php';
require_once dirname(__DIR__, 2) . '/app/WorkRepository.php';
require_once dirname(__DIR__, 2) . '/app/ImportReview.php';
require_once dirname(__DIR__, 2) . '/app/Spreadsheet.php';
require_once dirname(__DIR__, 2) . '/app/DocumentUpload.php';

function assets_employee(array $data, AssetsRepository $repo, string $idKey = 'employee_id', string $nameKey = 'employee_name'): array
{
    $id = isset($data[$idKey]) && $data[$idKey] !== '' ? filter_var($data[$idKey], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : null;
    if ($id === false) throw new InvalidArgumentException("$idKey is invalid.");
    if ($id === null) return [null, null];
    foreach ($repo->employees() as $employee) if ($employee['employee_id'] === $id) return [$id, $employee['display_name']];
    throw new InvalidArgumentException('Select an active MasterData employee.');
}

try {
    $pdo = assets_db(); $repo = new AssetsRepository($pdo); $path = trim((string) ($_GET['path'] ?? ''), '/'); $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $work = new WorkRepository($pdo);
    if ($method === 'POST' && preg_match('#^assets/([0-9a-f-]{36})/service-status$#i',$path,$m)) {
        assets_require_csrf();
        $user = assets_require_role('compliance_manager');
        $data = assets_input();
        $status = $data['in_service'] ?? null;
        if (!is_bool($status)) throw new InvalidArgumentException('Select Active or Inactive.');
        $work->setInService($m[1],$status,assets_string($data,'reason',1000,true),$user['id']);
        assets_json([],204);
    }
    if ($method === 'GET' && $path === 'overview') {
        $user = assets_require_role('viewer','asset_editor','compliance_manager');
        assets_json($work->overview($user['id'],$user['role'] === 'compliance_manager',$_GET));
    }
    if ($method === 'POST' && preg_match('#^assets/([0-9a-f-]{36})/responsibility$#i', $path, $m)) {
        assets_require_csrf();
        $user = assets_require_role('compliance_manager');
        $data = assets_input();
        if (!array_key_exists('employee_id', $data)) throw new InvalidArgumentException('Select a responsible employee or Unassigned.');
        [$ownerId,$ownerName] = assets_employee($data,$repo);
        $work->assignAsset($m[1],$ownerId,$ownerName,$user['id']);
        assets_json([],204);
    }
    if ($method === 'POST' && preg_match('#^findings/(\d+)/(planning|progress)$#', $path, $m)) {
        assets_require_csrf();
        $planning = $m[2] === 'planning';
        $user = $planning ? assets_require_role('compliance_manager') : assets_require_role('asset_editor','compliance_manager');
        $data = assets_input();
        $owner = $planning && array_key_exists('action_owner_employee_id',$data) ? assets_employee($data,$repo,'action_owner_employee_id') : null;
        $work->updateFinding((int)$m[1],$data,$user['id'],$planning,$owner);
        assets_json([],204);
    }
    if ($method === 'GET' && $path === 'work') {
        $user = assets_require_role('viewer','asset_editor','compliance_manager');
        assets_json($work->list($_GET, $user['id']));
    }
    if ($method === 'GET' && in_array($path, ['exports/assets','exports/work'], true)) {
        $user = assets_require_role('viewer','asset_editor','compliance_manager');
        if ($path === 'exports/assets') {
            assets_spreadsheet('asset-register', [
                'plant_number'=>'Plant number','old_plant_number'=>'Old plant number','serial_number'=>'Serial number',
                'description'=>'Description','asset_group'=>'Group','manufacturer'=>'Manufacturer','location_name'=>'Location',
                'sub_location'=>'Sub-location','grid_position'=>'Grid position','in_service'=>'In service',
                'lifecycle_status'=>'Lifecycle','next_due_on'=>'Next due','responsible_employee_id'=>'Responsible employee ID',
                'owner_name'=>'Owner','responsible_person_name'=>'Responsible person',
                'source_sheet'=>'Source sheet','source_row_number'=>'Source row',
            ], $repo->list($_GET, true)['items']);
        }
        assets_spreadsheet('assets-work', [
            'kind'=>'Work type','plant_number'=>'Plant number','asset'=>'Asset','area'=>'Location','sub_location'=>'Sub-location',
            'title'=>'Inspection or action','due'=>'Due date','booked_for'=>'Booked dates','owner_id'=>'Owner ID',
            'owner'=>'Owner','priority'=>'Priority','review_requested_at'=>'Review requested',
            'source_sheet'=>'Source sheet','source_row_number'=>'Source row',
        ], array_map(static function (array $item): array {
            $item['booked_for'] = implode(', ', array_column($item['bookings'], 'booked_for'));
            return $item;
        }, $work->list($_GET, $user['id'])['items']));
    }
    if ($method === 'GET' && $path === 'import-review') {
        assets_require_role('compliance_manager');
        assets_json(['items'=>(new ImportReview($pdo))->pending()]);
    }
    if (preg_match('#^import-review/(\d+)$#', $path, $m)) {
        $user = assets_require_role('compliance_manager');
        $review = new ImportReview($pdo);
        if ($method === 'GET') assets_json(['items'=>$review->candidates((int)$m[1], assets_string($_GET,'q',200) ?? '')]);
        if ($method === 'POST') {
            assets_require_csrf();
            $data = assets_input();
            $review->resolve((int)$m[1],assets_string($data,'asset_id',36,true),assets_string($data,'reason',1000,true),$user['id']);
            assets_json([],204);
        }
    }
    if ($method === 'POST' && preg_match('#^findings/(\d+)/review$#', $path, $m)) {
        assets_require_csrf();
        $user = assets_require_role('asset_editor','compliance_manager');
        $data = assets_input();
        $decision = assets_string($data,'decision',20,true);
        if ($decision !== 'submit') assets_require_role('compliance_manager');
        if (!in_array($decision,['submit','return','close'],true)) throw new InvalidArgumentException('Invalid review decision.');
        $reason = assets_string($data,'reason',1000,$decision === 'return');
        assets_transaction($pdo, static function () use ($pdo,$m,$user,$decision,$reason): void {
            $get = $pdo->prepare('SELECT BIN_TO_UUID(asset_id) asset_id,status,review_requested_at FROM findings WHERE id=? FOR UPDATE');
            $get->execute([(int)$m[1]]);
            $before = $get->fetch();
            if (!$before || !$before['asset_id']) throw new RuntimeException('Linked action not found.');
            if ($before['status'] === 'closed' || ($decision === 'submit' && $before['review_requested_at'] !== null)) return;
            if ($decision === 'return' && $before['review_requested_at'] === null) throw new InvalidArgumentException('This action is not awaiting review.');
            $closed = $decision === 'close';
            $requested = $decision === 'submit' ? gmdate('Y-m-d H:i:s') : null;
            $status = $closed ? 'closed' : 'open';
            $pdo->prepare('UPDATE findings SET review_requested_at=?,status=?,actual_completion_on=? WHERE id=?')
                ->execute([$requested,$status,$closed ? WorkRepository::today()->format('Y-m-d') : null,(int)$m[1]]);
            assets_audit_change($pdo,$user['id'],$decision.'_review','finding',$m[1],$before,[
                'asset_id'=>$before['asset_id'],'status'=>$status,'review_requested_at'=>$requested,'reason'=>$reason,
            ]);
        });
        assets_json([],204);
    }
    if ($method === 'GET' && $path === 'assets') { assets_require_role('viewer','asset_editor','compliance_manager'); assets_json($repo->list($_GET)); }
    if ($method === 'GET' && $path === 'assets/groups') { assets_require_role('viewer','asset_editor','compliance_manager'); assets_json(['groups'=>$repo->groups()]); }
    if ($method === 'GET' && preg_match('#^assets/([0-9a-f-]{36})$#i', $path, $m)) { assets_require_role('viewer','asset_editor','compliance_manager'); assets_json($repo->get($m[1])); }
    if ($method === 'GET' && $path === 'employees') { assets_require_role('asset_editor','compliance_manager'); assets_json(['employees' => $repo->employees()]); }
    if ($method === 'GET' && preg_match('#^assets/([0-9a-f-]{36})/audit$#i', $path, $m)) { assets_require_role('compliance_manager'); assets_json(['items' => $repo->audit($m[1], $_GET)]); }
    if ($method === 'GET' && $path === 'shopfloor/assets') { assets_require_role('viewer','asset_editor','compliance_manager'); assets_json(['items' => $repo->shopfloorAssets(trim((string) ($_GET['q'] ?? '')), (string) ($_GET['map_status'] ?? 'all'), $_GET)]); }
    if ($method === 'POST' && $path === 'shopfloor/positions') { assets_require_csrf(); $user = assets_require_role('asset_editor','compliance_manager'); assets_json($repo->saveShopfloorPosition(assets_input(), $user['id'])); }
    if ($method === 'DELETE' && preg_match('#^shopfloor/positions/([0-9a-f-]{36})$#i', $path, $m)) { assets_require_csrf(); $user = assets_require_role('asset_editor','compliance_manager'); $repo->removeShopfloorPosition($m[1], $user['id']); assets_json([], 204); }
    if ($method === 'POST' && $path === 'assets') { assets_require_csrf(); $user=assets_require_role('asset_editor','compliance_manager'); assets_json(['id'=>$repo->save(assets_input(),$user['id'])],201); }
    if (in_array($method,['PATCH','PUT'],true) && preg_match('#^assets/([0-9a-f-]{36})$#i',$path,$m)) { assets_require_csrf(); $user=assets_require_role('asset_editor','compliance_manager'); assets_json(['id'=>$repo->save(assets_input(),$user['id'],$m[1])]); }
    if ($method === 'POST' && preg_match('#^assets/([0-9a-f-]{36})/requirements$#i',$path,$m)) {
        assets_require_csrf(); $user=assets_require_role('compliance_manager'); $data=assets_input(); $type=assets_string($data,'inspection_type',128,true); $interval=isset($data['interval_months'])&&$data['interval_months']!==''?filter_var($data['interval_months'],FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>600]]):null; if($interval===false)throw new InvalidArgumentException('interval_months is invalid.');
        $status = $data['status_override'] ?? 'normal';
        if (!in_array($status,['normal','out_of_service'],true)) throw new InvalidArgumentException('Invalid inspection status.');
        $values = [$m[1],$type,$interval,assets_string($data,'provider_name',255),assets_date($data,'last_completed_on'),assets_date($data,'next_due_on'),$status];
        $id = assets_transaction($pdo, static function () use ($pdo,$user,$values): int {
            $pdo->prepare('INSERT INTO inspection_requirements(asset_id,inspection_type,interval_months,provider_name,last_completed_on,next_due_on,status_override) VALUES(UUID_TO_BIN(?),?,?,?,?,?,?)')->execute($values);
            $id = (int)$pdo->lastInsertId();
            assets_audit_change($pdo,$user['id'],'create','inspection_requirement',(string)$id,null,
                array_combine(['asset_id','inspection_type','interval_months','provider_name','last_completed_on','next_due_on','status_override'],$values));
            return $id;
        });
        assets_json(['id'=>$id],201);
    }
    if (in_array($method,['PATCH','PUT'],true) && preg_match('#^requirements/(\d+)$#',$path,$m)) {
        assets_require_csrf();
        $user = assets_require_role('compliance_manager');
        $data = assets_input();
        $id = (int)$m[1];
        assets_transaction($pdo, static function () use ($pdo,$user,$data,$id): void {
            $get = $pdo->prepare('SELECT BIN_TO_UUID(asset_id) asset_id,inspection_type,interval_months,provider_name,last_completed_on,next_due_on,status_override FROM inspection_requirements WHERE id=? FOR UPDATE');
            $get->execute([$id]);
            $before = $get->fetch();
            if (!$before) throw new RuntimeException('Inspection requirement not found.');
            $rawInterval = $data['interval_months'] ?? '';
            $interval = filter_var($rawInterval, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1,'max_range'=>600]]);
            if ($interval === false && $rawInterval !== '') throw new InvalidArgumentException('Enter an interval between 1 and 600 months.');
            $next = assets_date($data,'next_due_on');
            $reason = assets_string($data,'override_reason',1000,$before['next_due_on'] !== $next);
            $status = $data['status_override'] ?? 'normal';
            if (!in_array($status,['normal','out_of_service'],true)) throw new InvalidArgumentException('Invalid inspection status.');
            $after = ['inspection_type'=>assets_string($data,'inspection_type',128,true),'interval_months'=>$interval ?: null,
                'provider_name'=>assets_string($data,'provider_name',255),'next_due_on'=>$next,'status_override'=>$status];
            $pdo->prepare('UPDATE inspection_requirements SET inspection_type=?,interval_months=?,provider_name=?,next_due_on=?,status_override=? WHERE id=?')
                ->execute([...array_values($after),$id]);
            assets_audit_change($pdo,$user['id'],'update','inspection_requirement',(string)$id,$before,$after+[
                'asset_id'=>$before['asset_id'],'override_reason'=>$reason,
            ]);
        });
        assets_json(['id'=>$id]);
    }
    if ($method === 'POST' && preg_match('#^requirements/(\d+)/events$#',$path,$m)) {
        assets_require_csrf();
        $user = assets_require_role('asset_editor','compliance_manager');
        $multipart = str_starts_with(strtolower($_SERVER['CONTENT_TYPE'] ?? ''),'multipart/form-data');
        if ($multipart && $_POST === [] && $_FILES === []) throw new InvalidArgumentException('The upload request is empty or exceeds the permitted size.');
        $file = $multipart ? ($_FILES['file'] ?? null) : null;
        $upload = $file !== null && ($file['error'] ?? null) !== UPLOAD_ERR_NO_FILE ? new DocumentUpload($file) : null;
        try {
            $result = $work->complete((int)$m[1], $multipart ? $_POST : assets_input(), $user, $upload);
        } catch (Throwable $error) {
            $upload?->discard();
            throw $error;
        }
        assets_json($result,201);
    }
    if ($method === 'GET' && $path === 'dashboard') {
        assets_require_role('viewer','asset_editor','compliance_manager');
        assets_json($work->counts());
    }
    if ($method === 'GET' && $path === 'import-status') {
        assets_require_role('viewer','asset_editor','compliance_manager');
        $batch = $pdo->query('SELECT id,source_filename,source_sha256,importer_version,manifest,applied_at FROM workbook_import_batches ORDER BY applied_at DESC LIMIT 1')->fetch();
        if (!$batch) assets_json(['imported'=>false]);
        $exceptions = $pdo->prepare('SELECT COUNT(*) FROM workbook_import_exceptions WHERE batch_id=? AND resolved_at IS NULL'); $exceptions->execute([$batch['id']]);
        $batch['manifest'] = json_decode((string) $batch['manifest'], true, 512, JSON_THROW_ON_ERROR);
        $batch['unresolved_exceptions'] = (int) $exceptions->fetchColumn(); $batch['imported'] = true;
        assets_json($batch);
    }
    if ($method === 'POST' && preg_match('#^requirements/(\d+)/bookings$#',$path,$m)) {
        assets_require_csrf();
        $user = assets_require_role('compliance_manager');
        assets_json(['id'=>$work->saveBooking((int)$m[1],null,assets_input(),$user['id'])],201);
    }
    if (in_array($method,['PATCH','PUT'],true) && preg_match('#^bookings/(\d+)$#',$path,$m)) {
        assets_require_csrf();
        $user = assets_require_role('compliance_manager');
        assets_json(['id'=>$work->saveBooking(null,(int)$m[1],assets_input(),$user['id'])]);
    }
    if ($method === 'POST' && preg_match('#^assets/([0-9a-f-]{36})/findings$#i',$path,$m)) {
        assets_require_csrf(); $user=assets_require_role('asset_editor','compliance_manager'); $data=assets_input(); $text=assets_string($data,'finding_text',10000,true); $type=assets_string($data,'finding_type',64,true); [$ownerId,$ownerName]=assets_employee($data,$repo,'action_owner_employee_id','action_owner_name');
        if ($user['role'] !== 'compliance_manager' && $ownerId !== null) throw new RuntimeException('You are not authorised to assign an action owner.');
        $status = $data['status'] ?? 'open';
        if (!in_array($status,['open','closed'],true)) throw new InvalidArgumentException('Invalid action status.');
        if ($user['role'] !== 'compliance_manager' && $status === 'closed') throw new RuntimeException('You are not authorised to close an action.');
        $assetId = $m[1];
        $target = assets_date($data,'target_completion_on');
        $eventId = assets_string($data,'inspection_event_id',20);
        if ($eventId !== null && !ctype_digit($eventId)) throw new InvalidArgumentException('Invalid inspection event.');
        $id = assets_transaction($pdo, static function () use ($pdo,$user,$data,$assetId,$target,$eventId,$ownerId,$ownerName,$text,$type,$status): int {
            $get = $pdo->prepare('SELECT description FROM assets WHERE id=UUID_TO_BIN(?)');
            $get->execute([$assetId]);
            $description = $get->fetchColumn();
            if ($description === false) throw new RuntimeException('Asset not found.');
            if ($eventId !== null) {
                $check = $pdo->prepare('SELECT 1 FROM inspection_events e JOIN inspection_requirements r ON r.id=e.inspection_requirement_id WHERE e.id=? AND r.asset_id=UUID_TO_BIN(?)');
                $check->execute([$eventId,$assetId]);
                if (!$check->fetchColumn()) throw new InvalidArgumentException('Inspection event does not belong to this asset.');
            }
            $pdo->prepare('INSERT INTO findings(asset_id,inspection_event_id,finding_type,hse_priority,finding_text,status,action_owner_name,action_owner_employee_id,target_completion_on,actual_completion_on,action_progress) VALUES(UUID_TO_BIN(?),?,?,?,?,?,?,?,?,?,?)')
                ->execute([$assetId,$eventId,$type,assets_string($data,'hse_priority',64),$text,$status,$ownerName,$ownerId,$target,
                    $status === 'closed' ? assets_date($data,'actual_completion_on') : null,assets_string($data,'action_progress',64)]);
            $id = (int)$pdo->lastInsertId();
            assets_audit_change($pdo,$user['id'],'create','finding',(string)$id,null,['asset_id'=>$assetId,'finding_text'=>$text,
                'status'=>$status,'action_owner_employee_id'=>$ownerId,'target_completion_on'=>$target,'inspection_event_id'=>$eventId]);
            if ($ownerId !== null && $status === 'open') assets_enqueue_notification($pdo,'action_assigned',$ownerId,[
                'asset_id'=>$assetId,'asset_description'=>$description,'item_id'=>$id,'action_text'=>$text,'due_date'=>$target,
            ]);
            return $id;
        });
        assets_json(['id'=>$id],201);
    }
    if (in_array($method,['PATCH','PUT'],true) && preg_match('#^findings/(\d+)$#',$path,$m)) {
        assets_require_csrf();$user=assets_require_role('asset_editor','compliance_manager');$data=assets_input();$statement=$pdo->prepare('SELECT id,BIN_TO_UUID(asset_id) asset_id,finding_type,hse_priority,finding_text,status,action_owner_name,action_owner_employee_id,target_completion_on,actual_completion_on,action_progress,engineer_notes,she_notes FROM findings WHERE id=?');$statement->execute([(int)$m[1]]);$before=$statement->fetch();if(!$before)throw new RuntimeException('Corrective action not found.');
        if($user['role']!=='compliance_manager'){ $progress=assets_string($data,'action_progress',64);$notes=assets_string($data,'engineer_notes',10000);$pdo->prepare('UPDATE findings SET action_progress=?,engineer_notes=? WHERE id=?')->execute([$progress,$notes,(int)$m[1]]);assets_audit_change($pdo,$user['id'],'update_progress','finding',$m[1],['action_progress'=>$before['action_progress'],'engineer_notes'=>$before['engineer_notes']],['asset_id'=>$before['asset_id'],'action_progress'=>$progress,'engineer_notes'=>$notes]);assets_json(['id'=>(int)$m[1]]); }
        [$ownerId,$ownerName]=assets_employee($data,$repo,'action_owner_employee_id','action_owner_name');$status=in_array($data['status']??'open',['open','closed'],true)?$data['status']:'open';$after=['asset_id'=>$before['asset_id'],'finding_type'=>assets_string($data,'finding_type',64,true),'hse_priority'=>assets_string($data,'hse_priority',64),'finding_text'=>assets_string($data,'finding_text',10000,true),'status'=>$status,'action_owner_name'=>$ownerName,'action_owner_employee_id'=>$ownerId,'target_completion_on'=>assets_date($data,'target_completion_on'),'actual_completion_on'=>$status==='closed'?(assets_date($data,'actual_completion_on')??(new DateTimeImmutable('today',new DateTimeZone('Europe/London')))->format('Y-m-d')):null,'action_progress'=>assets_string($data,'action_progress',64),'engineer_notes'=>assets_string($data,'engineer_notes',10000),'she_notes'=>assets_string($data,'she_notes',10000)];$pdo->prepare('UPDATE findings SET finding_type=?,hse_priority=?,finding_text=?,status=?,action_owner_name=?,action_owner_employee_id=?,target_completion_on=?,actual_completion_on=?,action_progress=?,engineer_notes=?,she_notes=? WHERE id=?')->execute([$after['finding_type'],$after['hse_priority'],$after['finding_text'],$after['status'],$after['action_owner_name'],$after['action_owner_employee_id'],$after['target_completion_on'],$after['actual_completion_on'],$after['action_progress'],$after['engineer_notes'],$after['she_notes'],(int)$m[1]]);assets_audit_change($pdo,$user['id'],$status==='closed'?'close':'update','finding',$m[1],$before,$after);if($ownerId!==null&&(int)$before['action_owner_employee_id']!==$ownerId)assets_enqueue_notification($pdo,'action_assigned',$ownerId,['asset_id'=>$before['asset_id'],'asset_description'=>$repo->get($before['asset_id'])['description'],'item_id'=>(int)$m[1],'action_text'=>$after['finding_text'],'due_date'=>$after['target_completion_on']]);assets_json(['id'=>(int)$m[1]]);
    }
    if ($method === 'POST' && preg_match('#^assets/([0-9a-f-]{36})/documents$#i',$path,$m)) {
        assets_require_csrf();
        $user = assets_require_role('asset_editor','compliance_manager');
        $upload = new DocumentUpload($_FILES['file'] ?? null);
        $assetId = $m[1];
        $eventId = ($_POST['inspection_event_id'] ?? '') === '' ? null : filter_var($_POST['inspection_event_id'],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $findingId = ($_POST['finding_id'] ?? '') === '' ? null : filter_var($_POST['finding_id'],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if ($eventId === false || $findingId === false) throw new InvalidArgumentException('Invalid evidence relation.');
        if ($eventId !== null) {
            $check = $pdo->prepare('SELECT 1 FROM inspection_events ie JOIN inspection_requirements ir ON ir.id=ie.inspection_requirement_id
                WHERE ie.id=? AND ir.asset_id=UUID_TO_BIN(?)');
            $check->execute([$eventId,$assetId]);
            if (!$check->fetchColumn()) throw new InvalidArgumentException('Inspection event does not belong to this asset.');
        }
        if ($findingId !== null) {
            $check = $pdo->prepare('SELECT 1 FROM findings WHERE id=? AND asset_id=UUID_TO_BIN(?)');
            $check->execute([$findingId,$assetId]);
            if (!$check->fetchColumn()) throw new InvalidArgumentException('Corrective action does not belong to this asset.');
        }
        try {
            $id = assets_transaction($pdo, static fn(): string => $upload->save($pdo,$assetId,$user['id'],$eventId,$findingId));
        } catch (Throwable $error) {
            $upload->discard();
            throw $error;
        }
        assets_json(['id'=>$id],201);
    }
    if ($method === 'GET' && preg_match('#^documents/([0-9a-f-]{36})/download$#i',$path,$m)) {
        $user=assets_require_role('viewer','asset_editor','compliance_manager'); $stmt=$pdo->prepare('SELECT BIN_TO_UUID(asset_id) asset_id,original_filename,storage_filename,content_type FROM documents WHERE id=UUID_TO_BIN(?)');$stmt->execute([$m[1]]);$doc=$stmt->fetch();if(!$doc)throw new RuntimeException('Document not found.');assets_audit($pdo,$user['id'],'download','document',$m[1],['asset_id'=>$doc['asset_id']]);$file=rtrim((string)assets_env('UPLOAD_DIR',dirname(__DIR__,2).'/storage/uploads'),'/').'/'.$doc['storage_filename'];if(!is_file($file))throw new RuntimeException('Document storage is unavailable.');header('Content-Type: '.$doc['content_type']);header('Content-Disposition: attachment; filename="'.str_replace('"','',basename($doc['original_filename'])).'"');header('X-Content-Type-Options: nosniff');header('Content-Length: '.filesize($file));readfile($file);exit;
    }
    assets_json(['error'=>'Not found.'],404);
} catch (InvalidArgumentException $e) { assets_json(['error'=>$e->getMessage()],422); }
catch (PDOException $e) {
    error_log('Assets database error: '.$e->getMessage());
    if (($e->errorInfo[1] ?? null) === 1062) assets_json(['error'=>'A record with those details already exists.'],409);
    assets_json(['error'=>'The database could not complete the request.'],500);
}
catch (RuntimeException $e) { assets_json(['error'=>$e->getMessage()],str_contains($e->getMessage(),'authorised')||str_contains($e->getMessage(),'Authentication')?403:404); }
catch (Throwable $e) { error_log('Assets API error: '.$e->getMessage()); assets_json(['error'=>'An unexpected server error occurred.'],500); }
