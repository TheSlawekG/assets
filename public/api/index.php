<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/app/AssetsRepository.php';

try {
    $pdo = assets_db(); $repo = new AssetsRepository($pdo); $path = trim((string) ($_GET['path'] ?? ''), '/'); $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if ($method === 'GET' && $path === 'assets') { assets_require_role('viewer','asset_editor','compliance_manager'); assets_json($repo->list($_GET)); }
    if ($method === 'GET' && preg_match('#^assets/([0-9a-f-]{36})$#i', $path, $m)) { assets_require_role('viewer','asset_editor','compliance_manager'); assets_json($repo->get($m[1])); }
    if ($method === 'GET' && $path === 'shopfloor/assets') { assets_require_role('viewer','asset_editor','compliance_manager'); assets_json(['items' => $repo->shopfloorAssets(trim((string) ($_GET['q'] ?? '')), (string) ($_GET['map_status'] ?? 'all'))]); }
    if ($method === 'POST' && $path === 'shopfloor/positions') { assets_require_csrf(); $user = assets_require_role('asset_editor','compliance_manager'); assets_json($repo->saveShopfloorPosition(assets_input(), $user['id'])); }
    if ($method === 'DELETE' && preg_match('#^shopfloor/positions/([0-9a-f-]{36})$#i', $path, $m)) { assets_require_csrf(); $user = assets_require_role('asset_editor','compliance_manager'); $repo->removeShopfloorPosition($m[1], $user['id']); assets_json([], 204); }
    if ($method === 'POST' && $path === 'assets') { assets_require_csrf(); $user=assets_require_role('asset_editor','compliance_manager'); assets_json(['id'=>$repo->save(assets_input(),$user['id'])],201); }
    if (in_array($method,['PATCH','PUT'],true) && preg_match('#^assets/([0-9a-f-]{36})$#i',$path,$m)) { assets_require_csrf(); $user=assets_require_role('asset_editor','compliance_manager'); assets_json(['id'=>$repo->save(assets_input(),$user['id'],$m[1])]); }
    if ($method === 'GET' && $path === 'dashboard') {
        assets_require_role('viewer','asset_editor','compliance_manager');
        $row=$pdo->query("SELECT COUNT(*) total_assets,SUM(lifecycle_status='active') active_assets FROM assets")->fetch();
        $row += $pdo->query("SELECT SUM(ir.next_due_on<CURDATE() AND ir.status_override='normal') overdue,SUM(ir.next_due_on BETWEEN CURDATE() AND DATE_ADD(CURDATE(),INTERVAL 30 DAY) AND ir.status_override='normal') due_30,SUM(ir.next_due_on IS NULL) no_date FROM inspection_requirements ir JOIN assets a ON a.id=ir.asset_id WHERE a.lifecycle_status='active'")->fetch();
        $row += $pdo->query("SELECT SUM(f.status='open') open_findings,SUM(f.status='open' AND f.target_completion_on<CURDATE()) overdue_actions FROM findings f JOIN assets a ON a.id=f.asset_id WHERE a.lifecycle_status='active'")->fetch(); assets_json($row);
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
        assets_require_csrf(); $user=assets_require_role('compliance_manager'); $data=assets_input(); $date=assets_string($data,'booked_for',10,true); $type=assets_string($data,'service_type',128,true); $status=assets_string($data,'booking_status',64,true);
        $stmt=$pdo->prepare('INSERT INTO inspection_bookings (inspection_requirement_id,booked_for,service_type,booking_status,notes) VALUES (?,?,?,?,?)'); $stmt->execute([(int)$m[1],$date,$type,$status,assets_string($data,'notes',10000)]); assets_audit($pdo,$user['id'],'create','inspection_booking',(string)$pdo->lastInsertId()); assets_json(['id'=>(int)$pdo->lastInsertId()],201);
    }
    if ($method === 'POST' && preg_match('#^assets/([0-9a-f-]{36})/findings$#i',$path,$m)) {
        assets_require_csrf(); $user=assets_require_role('compliance_manager'); $data=assets_input(); $text=assets_string($data,'finding_text',10000,true); $type=assets_string($data,'finding_type',64,true);
        $stmt=$pdo->prepare('INSERT INTO findings (asset_id,finding_type,hse_priority,finding_text,status,action_owner_name,target_completion_on,action_progress) VALUES (UUID_TO_BIN(?),?,?,?,?,?,?,?)'); $stmt->execute([$m[1],$type,assets_string($data,'hse_priority',64),$text,in_array($data['status']??'open',['open','closed'],true)?$data['status']:'open',assets_string($data,'action_owner_name',255),assets_string($data,'target_completion_on',10),assets_string($data,'action_progress',64)]); assets_audit($pdo,$user['id'],'create','finding',(string)$pdo->lastInsertId()); assets_json(['id'=>(int)$pdo->lastInsertId()],201);
    }
    if ($method === 'POST' && preg_match('#^assets/([0-9a-f-]{36})/documents$#i',$path,$m)) {
        assets_require_csrf(); $user=assets_require_role('asset_editor','compliance_manager'); $file=$_FILES['file']??null;
        if (!is_array($file) || ($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK || !is_uploaded_file((string)$file['tmp_name'])) throw new InvalidArgumentException('A valid upload is required.');
        $limit=(int)assets_env('MAX_UPLOAD_BYTES','10485760'); if ((int)$file['size']<1 || (int)$file['size']>$limit) throw new InvalidArgumentException('The file exceeds the permitted size.');
        $type=(new finfo(FILEINFO_MIME_TYPE))->file((string)$file['tmp_name']); $allowed=['application/pdf','image/jpeg','image/png']; if(!in_array($type,$allowed,true)) throw new InvalidArgumentException('Only PDF, JPEG and PNG documents are permitted.');
        $dir=(string)assets_env('UPLOAD_DIR',dirname(__DIR__,2).'/storage/uploads'); if(!is_dir($dir) && !mkdir($dir,0750,true)) throw new RuntimeException('Document storage is unavailable.'); $id=assets_uuid(); $target=$dir.'/'.$id; if(!move_uploaded_file((string)$file['tmp_name'],$target)) throw new RuntimeException('Document storage failed.'); chmod($target,0640);
        $name=basename((string)$file['name']); $stmt=$pdo->prepare('INSERT INTO documents(id,asset_id,original_filename,storage_filename,content_type,byte_size,uploaded_by) VALUES(UUID_TO_BIN(?),UUID_TO_BIN(?),?,?,?,?,?)'); $stmt->execute([$id,$m[1],$name,$id,$type,(int)$file['size'],$user['id']]); assets_audit($pdo,$user['id'],'upload','document',$id,['asset_id'=>$m[1],'filename'=>$name]); assets_json(['id'=>$id],201);
    }
    if ($method === 'GET' && preg_match('#^documents/([0-9a-f-]{36})/download$#i',$path,$m)) {
        assets_require_role('viewer','asset_editor','compliance_manager'); $stmt=$pdo->prepare('SELECT original_filename,storage_filename,content_type FROM documents WHERE id=UUID_TO_BIN(?)');$stmt->execute([$m[1]]);$doc=$stmt->fetch();if(!$doc)throw new RuntimeException('Document not found.');$file=rtrim((string)assets_env('UPLOAD_DIR',dirname(__DIR__,2).'/storage/uploads'),'/').'/'.$doc['storage_filename'];if(!is_file($file))throw new RuntimeException('Document storage is unavailable.');header('Content-Type: '.$doc['content_type']);header('Content-Disposition: attachment; filename="'.str_replace('"','',basename($doc['original_filename'])).'"');header('X-Content-Type-Options: nosniff');header('Content-Length: '.filesize($file));readfile($file);exit;
    }
    assets_json(['error'=>'Not found.'],404);
} catch (InvalidArgumentException $e) { assets_json(['error'=>$e->getMessage()],422); }
catch (RuntimeException $e) { assets_json(['error'=>$e->getMessage()],str_contains($e->getMessage(),'authorised')||str_contains($e->getMessage(),'Authentication')?403:404); }
catch (Throwable $e) { error_log('Assets API error: '.$e->getMessage()); assets_json(['error'=>'An unexpected server error occurred.'],500); }
