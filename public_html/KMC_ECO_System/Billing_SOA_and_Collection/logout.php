<?php
require_once __DIR__ . '/../shared/ecosystem_core.php';
$_SESSION = [];
if (ini_get('session.use_cookies')) {
    $p = session_get_cookie_params();
    @setcookie(session_name(), '', time() - 42000, $p['path'] ?? '/', $p['domain'] ?? '', !empty($p['secure']), !empty($p['httponly']));
}
if (session_status() === PHP_SESSION_ACTIVE) {
    @session_destroy();
}
$ua = strtolower($_SERVER['HTTP_USER_AGENT'] ?? '');
$isAppMode = !empty($_COOKIE['kmc_eco_app_mode'])
    || !empty($_GET['app'])
    || strpos($ua, '; wv)') !== false
    || strpos($ua, 'kmc_eco_app') !== false;
if ($isAppMode) {
    header('Location: ../Human%20Resources%20Information%20System/login.php?app=1');
    exit;
}

$host = strtolower($_SERVER['HTTP_HOST'] ?? '');
$isLocal = in_array($host, ['localhost', '127.0.0.1', '::1'], true) || strpos($host, 'localhost:') === 0 || strpos($host, '127.0.0.1:') === 0;
header('Location: ' . ($isLocal ? '../../' : 'https://kmcastillo.com/'));
exit;
