<?php
require __DIR__.'/config.php';
if (!empty($_SESSION['gm_user'])) {
    try { audit(db(), 'Logout'); } catch (Throwable $e) {}
}
$_SESSION = [];
if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();
    setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
    setcookie('PHPSESSID', '', time() - 42000, '/', '', $params['secure'], $params['httponly']);
    setcookie('GMFOTBS_SESS', '', time() - 42000, '/', '', $params['secure'], $params['httponly']);
}
@session_destroy();
$host = strtolower($_SERVER['HTTP_HOST'] ?? '');
$isLocal = in_array($host, ['localhost', '127.0.0.1', '::1']) || strpos($host, 'localhost:') === 0 || strpos($host, '127.0.0.1:') === 0;
$redirect = $isLocal ? '../../index.php' : 'https://kmcastillo.com/';

header('Location: ' . $redirect);
exit;
