<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/app/bootstrap.php';
assets_start_session();
header('X-Content-Type-Options: nosniff'); header('X-Frame-Options: DENY'); header('Referrer-Policy: same-origin'); header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; style-src 'self'; script-src 'self'");
$authenticated = assets_env('APP_ENV', 'production') === 'development' || isset($_SESSION['assets_user']);
if (!$authenticated) { header('Location: /auth/login.php', true, 302); exit; }
$css = is_file(__DIR__.'/assets/app.css') ? '?v='.filemtime(__DIR__.'/assets/app.css') : ''; $js = is_file(__DIR__.'/assets/app.js') ? '?v='.filemtime(__DIR__.'/assets/app.js') : '';
$userName = (string) ($_SESSION['assets_user']['name'] ?? (assets_env('APP_ENV', 'production') === 'development' ? 'Development User' : 'Employee'));
$userRole = (string) ($_SESSION['assets_user']['role'] ?? (assets_env('APP_ENV', 'production') === 'development' ? 'compliance_manager' : 'viewer'));
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="csrf-token" content="<?= htmlspecialchars(assets_csrf_token(),ENT_QUOTES) ?>"><meta name="assets-user-name" content="<?= htmlspecialchars($userName,ENT_QUOTES) ?>"><meta name="assets-user-role" content="<?= htmlspecialchars($userRole,ENT_QUOTES) ?>"><title>Assets | Guala Closures</title><link rel="icon" href="/favicon.png"><link rel="stylesheet" href="/assets/app.css<?= htmlspecialchars($css,ENT_QUOTES) ?>"></head><body><div id="root"></div><script type="module" src="/assets/app.js<?= htmlspecialchars($js,ENT_QUOTES) ?>"></script></body></html>
