<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/app/Auth.php';
try { assets_oidc_callback((string)($_GET['code']??''),(string)($_GET['state']??'')); header('Location: /',true,302); } catch(Throwable $e) { http_response_code(403); header('Content-Type: text/plain; charset=utf-8'); echo 'Sign-in failed: '.$e->getMessage(); }
