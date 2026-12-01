<?php
declare(strict_types=1);

/**
 * KMC Ecosystem — First-Party Product Analytics & Telemetry API (OpenPanel-Compatible)
 * Captures page views, feature usage, button clicks, and conversion funnel events across
 * KMC Website, Portal Hub, HRIS, Payroll, Operations, Billing, CRM, and Inventory Systems.
 */
date_default_timezone_set('Asia/Manila');
ini_set('display_errors', '0');

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

require_once __DIR__ . '/db_config.php';

function kmc_ensure_analytics_table(PDO $pdo): void {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS kmc_analytics_events (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            event_name VARCHAR(64) NOT NULL,
            app_key VARCHAR(48) NOT NULL DEFAULT 'website',
            page_path VARCHAR(255) NOT NULL DEFAULT '/',
            element_label VARCHAR(160) NULL,
            session_hash VARCHAR(64) NOT NULL DEFAULT '',
            user_id INT NULL,
            user_name VARCHAR(120) NULL,
            device_type VARCHAR(24) NOT NULL DEFAULT 'Desktop',
            browser VARCHAR(40) NOT NULL DEFAULT 'Unknown',
            referrer VARCHAR(255) NULL,
            ip_address VARCHAR(64) NULL,
            meta_json TEXT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_created_at (created_at),
            INDEX idx_app_event (app_key, event_name, created_at),
            INDEX idx_session (session_hash, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
}

function kmc_load_openpanel_config(?PDO $pdo): array {
    $defaults = [
        'enabled'   => false,
        'client_id' => '',
        'api_url'   => 'https://api.openpanel.dev',
    ];
    if (!$pdo) {
        return $defaults;
    }
    try {
        $st = $pdo->prepare("SELECT state_json FROM kmc_state_store WHERE state_key = 'kmc_openpanel_config_v1' LIMIT 1");
        $st->execute();
        $raw = $st->fetchColumn();
        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                return [
                    'enabled'   => !empty($decoded['enabled']) && trim((string)($decoded['client_id'] ?? '')) !== '',
                    'client_id' => trim((string)($decoded['client_id'] ?? '')),
                    'api_url'   => rtrim(trim((string)($decoded['api_url'] ?? 'https://api.openpanel.dev')), '/'),
                ];
            }
        }
    } catch (Throwable $e) {}
    return $defaults;
}

$pdo = kmc_pdo();

// GET ?config=1 -> return public OpenPanel bridge settings (client_id is public by design, like GA/OpenPanel)
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && !empty($_GET['config'])) {
    echo json_encode(['ok' => true, 'openpanel' => kmc_load_openpanel_config($pdo)]);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Method not allowed']);
    exit;
}

$rawBody = (string)file_get_contents('php://input');
if (strlen($rawBody) > 16384) {
    http_response_code(413);
    echo json_encode(['ok' => false, 'error' => 'Payload too large']);
    exit;
}

$payload = json_decode($rawBody, true);
if (!is_array($payload)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Invalid JSON']);
    exit;
}

if (!$pdo) {
    // Graceful no-op when DB is temporarily unavailable
    echo json_encode(['ok' => true, 'stored' => false]);
    exit;
}

try {
    kmc_ensure_analytics_table($pdo);

    // Optional read-only session peek (do not block public visitors)
    $uid = null;
    $uname = null;
    if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
        @session_start(['read_and_close' => true]);
    }
    if (!empty($_SESSION['user']['id'])) {
        $uid = (int)$_SESSION['user']['id'];
        $uname = mb_substr((string)($_SESSION['user']['full_name'] ?? $_SESSION['user']['name'] ?? $_SESSION['user']['email'] ?? ''), 0, 120);
    } elseif (!empty($_SESSION['tire_portal_user']['id'])) {
        $uid = (int)$_SESSION['tire_portal_user']['id'];
        $uname = mb_substr((string)($_SESSION['tire_portal_user']['name'] ?? $_SESSION['tire_portal_user']['username'] ?? ''), 0, 120);
    }

    $eventName = preg_replace('/[^a-zA-Z0-9_\-\.]/', '', substr((string)($payload['event'] ?? 'page_view'), 0, 64)) ?: 'page_view';
    $appKey    = preg_replace('/[^a-zA-Z0-9_\-]/', '', substr((string)($payload['app'] ?? 'website'), 0, 48)) ?: 'website';
    $pagePath  = mb_substr(trim((string)($payload['path'] ?? '/')), 0, 255);
    $label     = mb_substr(trim((string)($payload['label'] ?? '')), 0, 160);
    $sessHash  = preg_replace('/[^a-zA-Z0-9_\-]/', '', substr((string)($payload['sid'] ?? ''), 0, 64));
    $referrer  = mb_substr(trim((string)($payload['referrer'] ?? '')), 0, 255);
    $meta      = is_array($payload['meta'] ?? null) ? json_encode($payload['meta'], JSON_UNESCAPED_UNICODE) : null;
    if ($meta !== null && strlen($meta) > 2000) {
        $meta = substr($meta, 0, 2000);
    }

    $ua = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
    $device = 'Desktop';
    if (preg_match('/ipad|tablet/i', $ua)) {
        $device = 'Tablet';
    } elseif (preg_match('/mobile|android|iphone|ipod/i', $ua)) {
        $device = 'Mobile';
    }

    $browser = 'Other';
    if (stripos($ua, 'Edg/') !== false) {
        $browser = 'Edge';
    } elseif (stripos($ua, 'Chrome/') !== false && stripos($ua, 'Chromium') === false) {
        $browser = 'Chrome';
    } elseif (stripos($ua, 'Firefox/') !== false) {
        $browser = 'Firefox';
    } elseif (stripos($ua, 'Safari/') !== false) {
        $browser = 'Safari';
    }

    $ip = substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 64);

    $st = $pdo->prepare("
        INSERT INTO kmc_analytics_events
            (event_name, app_key, page_path, element_label, session_hash, user_id, user_name, device_type, browser, referrer, ip_address, meta_json, created_at)
        VALUES
            (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
    ");
    $st->execute([
        $eventName,
        $appKey,
        $pagePath,
        $label !== '' ? $label : null,
        $sessHash !== '' ? $sessHash : hash('sha256', $ip . '|' . date('Y-m-d')),
        $uid,
        $uname !== '' ? $uname : null,
        $device,
        $browser,
        $referrer !== '' ? $referrer : null,
        $ip !== '' ? $ip : null,
        $meta,
    ]);

    echo json_encode(['ok' => true, 'stored' => true]);
} catch (Throwable $e) {
    echo json_encode(['ok' => false]);
}
