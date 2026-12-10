<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
assets_start_session(); $_SESSION=[]; session_regenerate_id(true); header('Location: /',true,302);
