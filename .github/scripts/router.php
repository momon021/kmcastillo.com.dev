<?php
declare(strict_types=1);

/**
 * Lightweight PHP built-in server router for GitHub Actions CI.
 * Mirrors the stealth rewrite rules in public_html/.htaccess.
 */
$docRoot = realpath(__DIR__ . '/../../public_html');
$uri = rawurldecode(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/');

if ($uri === '/login' || $uri === '/login/') {
    require $docRoot . '/login.php';
    return true;
}

if ($uri === '/download_page' || $uri === '/download_page/') {
    require $docRoot . '/KMC Website/download_page/index.php';
    return true;
}

// Serve real files in public_html directly
$directPath = $docRoot . $uri;
if ($uri !== '/' && is_file($directPath)) {
    return false;
}

// Stealth fallback to public_html/KMC Website/
$websitePath = $docRoot . '/KMC Website' . $uri;
if (is_file($websitePath)) {
    $ext = strtolower(pathinfo($websitePath, PATHINFO_EXTENSION));
    if ($ext === 'php') {
        require $websitePath;
        return true;
    }
    $mimeMap = [
        'css'   => 'text/css; charset=utf-8',
        'js'    => 'application/javascript; charset=utf-8',
        'json'  => 'application/json; charset=utf-8',
        'svg'   => 'image/svg+xml',
        'png'   => 'image/png',
        'jpg'   => 'image/jpeg',
        'jpeg'  => 'image/jpeg',
        'webp'  => 'image/webp',
        'gif'   => 'image/gif',
        'ico'   => 'image/x-icon',
        'woff'  => 'font/woff',
        'woff2' => 'font/woff2',
        'ttf'   => 'font/ttf',
    ];
    header('Content-Type: ' . ($mimeMap[$ext] ?? 'application/octet-stream'));
    readfile($websitePath);
    return true;
}

// Root homepage
require $docRoot . '/index.php';
return true;
