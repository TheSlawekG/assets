<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
assets_start_session(); $user=$_SESSION['assets_user']??null; if(is_array($user)&&isset($user['id']))assets_audit(assets_db(),(string)$user['id'],'sign_out','session',(string)$user['id']); $_SESSION=[]; session_regenerate_id(true); header('Location: /',true,302);
