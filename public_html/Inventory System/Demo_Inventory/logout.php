<?php
require_once 'config.php';

$ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
$isApp = (!empty($_GET['app']) && in_array($_GET['app'], ['1', 'apk', 'android', 'exe', 'desktop']))
    || (strpos($ua, 'KMCInventoryApp') !== false)
    || (strpos($ua, 'KMTireApp') !== false)
    || !empty($_SESSION['is_apk_session'])
    || !empty($_SESSION['is_desktop_session'])
    || !empty($_SESSION['is_standalone_app'])
    || (bool)preg_match('/(iPhone|iPad|iPod)/i', $ua);

if (!empty($_SESSION['user']['id'])) {
    try {
        log_audit('User logged out', $_SESSION['user']['branch_id'] ?? null, 'Session ended');
        db()->prepare("UPDATE users SET current_session_id = NULL WHERE id = ?")->execute([(int)$_SESSION['user']['id']]);
    } catch (Throwable $e) {}
}

$_SESSION = [];
if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();
    setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
}
session_destroy();

$reason = $_GET['reason'] ?? '';
$host = strtolower($_SERVER['HTTP_HOST'] ?? '');
$isLocal = in_array($host, ['localhost', '127.0.0.1', '::1']) || strpos($host, 'localhost:') === 0 || strpos($host, '127.0.0.1:') === 0;
$websiteUrl = $isLocal ? '../../index.php' : 'https://kmcastillo.com/';

if ($isApp) {
    header('Location: login.php?app=1&reason=' . ($reason ?: 'logged_out'));
    exit;
}

if ($reason === 'timeout') {
    header('Location: login.php?reason=timeout');
} elseif ($reason === 'browser_close') {
    header('Location: login.php?reason=browser_close');
} else {
    header('Location: ' . $websiteUrl);
}
exit;
