<?php
declare(strict_types=1);

/**
 * KMC Ecosystem — Level 1 System Monitor, Per-App Logs & OpenPanel-Style Product Analytics
 * Inspired by OpenPanel (github.com/openpanel-dev/openpanel) — strictly Level 1 Super Admin ONLY.
 */

require __DIR__ . '/config.php';
if (file_exists(__DIR__ . '/../shared/ecosystem_core.php')) {
    require_once __DIR__ . '/../shared/ecosystem_core.php';
}
require_once __DIR__ . '/../shared/access_control_helper.php';

date_default_timezone_set('Asia/Manila');

$pdo = db();
$store = kmc_ac_load_store($pdo);

// Strict Level 1 Super Admin resolution
$isTireBridge = !empty($_SESSION['tire_portal_user']) && is_array($_SESSION['tire_portal_user']);
if ($isTireBridge) {
    $tu = $_SESSION['tire_portal_user'];
    $isSuperAdmin = (($tu['access_type'] ?? '') === 'Super_Admin');
    $u = [
        'id'         => (int)($tu['central_user_id'] ?? 0),
        'name'       => (string)($tu['name'] ?? 'Super Admin'),
        'email'      => (string)($tu['email'] ?? ($tu['username'] ?? '')),
        'role'       => $isSuperAdmin ? 'admin' : 'user',
        'department' => (string)($tu['company_name'] ?? 'KMC Main'),
        'position'   => $isSuperAdmin ? 'Level 1 Super Admin' : 'Restricted',
    ];
} else {
    $u = require_login();
    if (!empty($u['must_change_password'])) {
        header('Location: change_password.php');
        exit;
    }
    $myCompanyKey = kmc_ac_user_company_key((int)($u['id'] ?? 0), $store);
    $isSuperAdmin = is_admin($u) && ($myCompanyKey === 'kmc_main');
}

// STRICT LEVEL 1 ONLY GUARD
if (!$isSuperAdmin) {
    http_response_code(403);
    ?><!doctype html>
    <html lang="en">
    <head>
      <meta charset="utf-8">
      <meta name="viewport" content="width=device-width, initial-scale=1">
      <title>403 Access Denied — KMC System Monitoring</title>
      <style>
        body { font-family: Inter, "Segoe UI", system-ui, sans-serif; background: #09090B; color: #FAFAFA; display: flex; align-items: center; justify-content: center; min-height: 100vh; margin: 0; padding: 20px; }
        .box { background: #111114; border: 1px solid rgba(255,255,255,0.09); border-radius: 14px; max-width: 440px; padding: 30px; text-align: center; }
        h1 { font-size: 18px; color: #F87171; margin: 0 0 8px; }
        p { font-size: 13.5px; color: #A1A1AA; line-height: 1.6; margin: 0 0 20px; }
        a { display: inline-block; background: #FAFAFA; color: #09090B; text-decoration: none; font-weight: 700; padding: 9px 18px; border-radius: 8px; font-size: 13px; }
      </style>
    </head>
    <body>
      <div class="box">
        <h1>403 — Level 1 Super Admin Only</h1>
        <p>Your account (<b><?= e($u['email'] ?? 'Unknown') ?></b>) does not have Level 1 privileges to access System Monitor &amp; Analytics.</p>
        <a href="portal_select.php">&larr; Return to Portal Hub</a>
      </div>
    </body>
    </html><?php
    exit;
}

if (empty($_SESSION['kmc_monitor_csrf'])) {
    $_SESSION['kmc_monitor_csrf'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['kmc_monitor_csrf'];

// Ensure analytics table exists
try {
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
} catch (Throwable $e) {}

// Global view / range / app filters
$activeTab = (string)($_GET['tab'] ?? 'analytics');
$validTabs = ['analytics', 'live', 'funnels', 'profiles', 'apm', 'logs', 'health', 'security', 'maintenance', 'openpanel'];
if (!in_array($activeTab, $validTabs, true)) {
    $activeTab = 'analytics';
}

$range = (string)($_GET['range'] ?? '7d');
$rangeDaysMap = ['24h' => 1, '7d' => 7, '14d' => 14, '30d' => 30, '90d' => 90];
if (!isset($rangeDaysMap[$range])) {
    $range = '7d';
}
$rangeDays = $rangeDaysMap[$range];

$scopeApp = trim((string)($_GET['app'] ?? 'all'));
$filterQ  = trim((string)($_GET['q'] ?? ''));
$logLimit = max(50, min(500, (int)($_GET['limit'] ?? 150)));

$appMeta = [
    'website'              => ['label' => 'KMC Website',     'color' => '#F59E0B'],
    'portal_hub'           => ['label' => 'Portal Hub',      'color' => '#818CF8'],
    'portal_auth'          => ['label' => 'Portal Auth',     'color' => '#C084FC'],
    'hris'                 => ['label' => 'HRIS',            'color' => '#38BDF8'],
    'payroll'              => ['label' => 'Payroll',         'color' => '#A78BFA'],
    'operations'           => ['label' => 'KMC Operations',  'color' => '#FBBF24'],
    'billing'              => ['label' => 'KMC Billing',     'color' => '#34D399'],
    'crm'                  => ['label' => 'CRM & Proposals', 'color' => '#FB7185'],
    'tire_inventory'       => ['label' => 'Tire Inventory',  'color' => '#2DD4BF'],
    'mainsource_inventory' => ['label' => 'MainSource Inv',  'color' => '#60A5FA'],
    'access_control'       => ['label' => 'Access Control',  'color' => '#F472B6'],
];

// Lightweight AJAX endpoint for OpenPanel Live Feed & Online Now auto-refresh
if (!empty($_GET['ajax']) && $_GET['ajax'] === 'live') {
    header('Content-Type: application/json; charset=UTF-8');
    $onlineNow = 0;
    $events = [];
    try {
        $onlineNow = (int)$pdo->query("SELECT COUNT(DISTINCT session_hash) FROM kmc_analytics_events WHERE created_at >= DATE_SUB(NOW(), INTERVAL 5 MINUTE)")->fetchColumn();
        $whereApp = ($scopeApp !== 'all') ? "WHERE app_key = " . $pdo->quote($scopeApp) : "";
        $events = $pdo->query("
            SELECT id, event_name, app_key, page_path, element_label, session_hash, user_name, device_type, browser, referrer, ip_address, created_at
            FROM kmc_analytics_events
            {$whereApp}
            ORDER BY id DESC
            LIMIT 40
        ")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {}
    echo json_encode(['ok' => true, 'online' => $onlineNow, 'events' => $events, 'server_time' => date('g:i:s A')]);
    exit;
}

// Live UptimeRobot-style Endpoint Probe (AJAX)
if (!empty($_GET['ajax']) && $_GET['ajax'] === 'probe_endpoints') {
    header('Content-Type: application/json; charset=UTF-8');
    $scheme = ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['SERVER_PORT'] ?? '') == 443)) ? 'https' : 'http';
    $host   = $_SERVER['HTTP_HOST'] ?? 'localhost';
    // Resolve base path up to public_html root
    $scriptPath = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '');
    $basePrefix = preg_replace('#/KMC_ECO_System/.*$#', '', $scriptPath);
    $origin = $scheme . '://' . $host . rtrim((string)$basePrefix, '/');

    $targets = [
        ['name' => 'KMC Public Website',      'path' => '/'],
        ['name' => 'Unified Portal Login',    'path' => '/login.php'],
        ['name' => 'Download Apps Page',      'path' => '/KMC%20Website/download_page/index.php'],
        ['name' => 'HRIS Portal',             'path' => '/KMC_ECO_System/Human%20Resources%20Information%20System/login.php'],
        ['name' => 'KMC Payroll',             'path' => '/KMC_ECO_System/KMC_Payroll/index.php'],
        ['name' => 'KMC Operations',          'path' => '/KMC_ECO_System/KMC_Operations/index.php'],
        ['name' => 'KMC Billing',             'path' => '/KMC_ECO_System/KMC_Billing/index.php'],
        ['name' => 'CRM & Proposals',         'path' => '/KMC_ECO_System/CRM_and_Proposal_Pipeline/index.php'],
        ['name' => 'Tire Inventory',          'path' => '/Inventory%20System/Tire_Inventory/login.php'],
        ['name' => 'MainSource Inventory',    'path' => '/Inventory%20System/MainSource_Inventory/index.php'],
    ];

    $ctx = stream_context_create([
        'http' => ['method' => 'GET', 'timeout' => 4, 'follow_location' => 0, 'ignore_errors' => true, 'header' => "User-Agent: KMC-UptimeProbe/1.0\r\n"],
        'ssl'  => ['verify_peer' => false, 'verify_peer_name' => false],
    ]);

    $results = [];
    foreach ($targets as $t) {
        $url = $origin . $t['path'];
        $t0 = microtime(true);
        $raw = @file_get_contents($url, false, $ctx);
        $ms = round((microtime(true) - $t0) * 1000, 1);
        $code = 0;
        if (!empty($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) {
            $code = (int)$m[1];
        }
        $up = ($code >= 200 && $code < 400);
        $results[] = ['name' => $t['name'], 'path' => $t['path'], 'status' => $code, 'ms' => $ms, 'up' => $up];
    }
    echo json_encode(['ok' => true, 'checked_at' => date('g:i:s A'), 'results' => $results]);
    exit;
}

$publicHtmlRoot = realpath(__DIR__ . '/../../..') ?: dirname(__DIR__, 3);
$serverHost = strtolower($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? 'localhost');
$isLocalhost = in_array($serverHost, ['localhost', '127.0.0.1', '::1'], true)
    || strpos($serverHost, 'localhost:') === 0
    || strpos($serverHost, '127.0.0.1:') === 0;
$isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (($_SERVER['SERVER_PORT'] ?? '') == 443)
    || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');

function mon_probe_db(string $label, callable $connector): array {
    $t0 = microtime(true);
    try {
        $conn = $connector();
        if (!$conn instanceof PDO) {
            return ['label' => $label, 'ok' => false, 'ms' => 0, 'tables' => 0, 'rows' => 0, 'mb' => 0.0, 'db_name' => '-', 'error' => 'Not configured', 'pdo' => null];
        }
        $dbName = (string)$conn->query('SELECT DATABASE()')->fetchColumn();
        $ms = round((microtime(true) - $t0) * 1000, 1);
        $st = $conn->prepare("
            SELECT COUNT(*) AS tbl_cnt,
                   COALESCE(SUM(TABLE_ROWS), 0) AS row_cnt,
                   ROUND(COALESCE(SUM(DATA_LENGTH + INDEX_LENGTH), 0) / 1048576, 2) AS size_mb
            FROM information_schema.TABLES
            WHERE TABLE_SCHEMA = ?
        ");
        $st->execute([$dbName]);
        $stats = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        return [
            'label' => $label, 'ok' => true, 'ms' => $ms,
            'tables' => (int)($stats['tbl_cnt'] ?? 0),
            'rows' => (int)($stats['row_cnt'] ?? 0),
            'mb' => (float)($stats['size_mb'] ?? 0),
            'db_name' => $dbName, 'error' => '', 'pdo' => $conn,
        ];
    } catch (Throwable $e) {
        return [
            'label' => $label, 'ok' => false, 'ms' => round((microtime(true) - $t0) * 1000, 1),
            'tables' => 0, 'rows' => 0, 'mb' => 0.0, 'db_name' => '-',
            'error' => mb_substr($e->getMessage(), 0, 110), 'pdo' => null,
        ];
    }
}

function mon_load_openpanel(PDO $pdo): array {
    $def = ['enabled' => false, 'client_id' => '', 'api_url' => 'https://api.openpanel.dev'];
    try {
        $st = $pdo->prepare("SELECT state_json FROM kmc_state_store WHERE state_key = 'kmc_openpanel_config_v1' LIMIT 1");
        $st->execute();
        $raw = $st->fetchColumn();
        if (is_string($raw) && $raw !== '') {
            $d = json_decode($raw, true);
            if (is_array($d)) {
                return [
                    'enabled'   => !empty($d['enabled']),
                    'client_id' => trim((string)($d['client_id'] ?? '')),
                    'api_url'   => rtrim(trim((string)($d['api_url'] ?? 'https://api.openpanel.dev')), '/') ?: 'https://api.openpanel.dev',
                ];
            }
        }
    } catch (Throwable $e) {}
    return $def;
}

function mon_pct_delta(float $cur, float $prev): array {
    if ($prev <= 0 && $cur <= 0) return ['text' => '0%', 'cls' => 'flat'];
    if ($prev <= 0) return ['text' => '+100%', 'cls' => 'up'];
    $pct = (int)round((($cur - $prev) / $prev) * 100);
    return ['text' => ($pct > 0 ? '+' : '') . $pct . '%', 'cls' => $pct > 0 ? 'up' : ($pct < 0 ? 'down' : 'flat')];
}

$flashMsg = '';
$flashType = 'ok';
$rlDir = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'kmc_login_rl';

// POST actions (CSRF protected)
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!hash_equals($csrfToken, (string)($_POST['csrf'] ?? ''))) {
        $flashMsg = 'Invalid security token. Please refresh and try again.';
        $flashType = 'err';
    } else {
        $act = (string)($_POST['mon_action'] ?? '');
        if ($act === 'save_openpanel') {
            $opEnabled = !empty($_POST['openpanel_enabled']);
            $opClientId = trim((string)($_POST['openpanel_client_id'] ?? ''));
            $opApiUrl = rtrim(trim((string)($_POST['openpanel_api_url'] ?? 'https://api.openpanel.dev')), '/');
            if ($opApiUrl === '' || !preg_match('#^https?://#i', $opApiUrl)) {
                $opApiUrl = 'https://api.openpanel.dev';
            }
            $json = json_encode([
                'enabled'    => $opEnabled,
                'client_id'  => $opClientId,
                'api_url'    => $opApiUrl,
                'updated_by' => $u['email'] ?? 'Level 1 Admin',
                'updated_at' => date('Y-m-d H:i:s'),
            ], JSON_UNESCAPED_UNICODE);
            try {
                $pdo->prepare("
                    INSERT INTO kmc_state_store (state_key, state_json, updated_at)
                    VALUES ('kmc_openpanel_config_v1', ?, NOW())
                    ON DUPLICATE KEY UPDATE state_json = VALUES(state_json), updated_at = NOW()
                ")->execute([$json]);
                $flashMsg = 'OpenPanel connector settings saved.';
            } catch (Throwable $e) {
                $flashMsg = 'Failed to save OpenPanel settings: ' . $e->getMessage();
                $flashType = 'err';
            }
        } elseif ($act === 'unlock_rl_file') {
            $fname = basename((string)($_POST['rl_file'] ?? ''));
            if ($fname !== '' && preg_match('/^[a-f0-9]{64}\.json$/', $fname)) {
                $full = $rlDir . DIRECTORY_SEPARATOR . $fname;
                if (is_file($full) && @unlink($full)) $flashMsg = 'Rate-limit lockout unlocked.';
            }
        } elseif ($act === 'clear_all_rl') {
            $cleared = 0;
            if (is_dir($rlDir)) {
                foreach (glob($rlDir . DIRECTORY_SEPARATOR . '*.json') ?: [] as $f) {
                    if (@unlink($f)) $cleared++;
                }
            }
            $flashMsg = "Cleared {$cleared} rate-limit tracker file(s).";
        } elseif ($act === 'prune_analytics') {
            try {
                $days = max(7, min(365, (int)($_POST['prune_days'] ?? 90)));
                $stP = $pdo->prepare("DELETE FROM kmc_analytics_events WHERE created_at < DATE_SUB(NOW(), INTERVAL ? DAY)");
                $stP->execute([$days]);
                $flashMsg = "Pruned {$stP->rowCount()} analytics event(s) older than {$days} days.";
            } catch (Throwable $e) {
                $flashMsg = 'Failed to prune analytics: ' . $e->getMessage();
                $flashType = 'err';
            }
        }
    }
}

$openPanelCfg = mon_load_openpanel($pdo);

// 1. DB Probes
$dbEco = mon_probe_db('KMC Ecosystem & HRIS DB', fn() => $pdo);
$dbTire = mon_probe_db('Tire Inventory DB', function () use ($publicHtmlRoot, $isLocalhost) {
    $prodCfg = $publicHtmlRoot . '/Inventory System/Tire_Inventory/config.production.php';
    $cfg = (!$isLocalhost && is_file($prodCfg)) ? require $prodCfg : [];
    $host = $cfg['host'] ?? '127.0.0.1';
    $name = $isLocalhost ? 'kmc_tire_dev' : ($cfg['name'] ?? (getenv('DB_NAME') ?: 'u893272946_KMC_DB_Tire'));
    $user = $isLocalhost ? 'root' : ($cfg['user'] ?? (getenv('DB_USER') ?: 'u893272946_KMC_Tire'));
    $pass = $isLocalhost ? '' : ($cfg['pass'] ?? (getenv('DB_PASS') ?: 'Concrete.Pancake2026!'));
    return new PDO("mysql:host={$host};dbname={$name};charset=utf8mb4", $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_TIMEOUT => 3,
    ]);
});
$dbMs = mon_probe_db('MainSource Inventory DB', function () use ($publicHtmlRoot, $isLocalhost) {
    $prodCfg = $publicHtmlRoot . '/Inventory System/MainSource_Inventory/config.production.php';
    $cfg = (!$isLocalhost && is_file($prodCfg)) ? require $prodCfg : [];
    $host = $cfg['host'] ?? '127.0.0.1';
    $name = $isLocalhost ? 'gmfotbs_inventory' : ($cfg['name'] ?? (getenv('GMFO_DB_NAME') ?: 'u893272946_MS_DB'));
    $user = $isLocalhost ? 'root' : ($cfg['user'] ?? (getenv('GMFO_DB_USER') ?: 'u893272946_MS_user'));
    $pass = $isLocalhost ? '' : ($cfg['pass'] ?? (getenv('GMFO_DB_PASS') ?: 'Concete.ms2026!'));
    return new PDO("mysql:host={$host};dbname={$name};charset=utf8mb4", $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_TIMEOUT => 3,
    ]);
});
$dbProbes = [$dbEco, $dbTire, $dbMs];

// 2. OpenPanel Product Analytics Queries (Current + Previous Period for % Deltas)
$appSql = ($scopeApp !== 'all') ? " AND app_key = :app_key" : "";
$bindApp = ($scopeApp !== 'all') ? [':app_key' => $scopeApp] : [];

$onlineNow = 0;
$curKpi = ['visitors' => 0, 'pageviews' => 0, 'clicks' => 0, 'conversions' => 0, 'total' => 0, 'bounce_pct' => 0, 'views_per_session' => 0.0];
$prevKpi = ['visitors' => 0, 'pageviews' => 0, 'clicks' => 0, 'conversions' => 0];
$series = [];
$topPages = [];
$topReferrers = [];
$topEvents = [];
$byDevice = [];
$byBrowser = [];
$byApp = [];
$liveEvents = [];
$profiles = [];
$webFunnel = ['visits' => 0, 'engaged' => 0, 'submitted' => 0];
$portalFunnel = ['hub_visits' => 0, 'app_clicks' => 0, 'actions' => 0];

try {
    $onlineNow = (int)$pdo->query("SELECT COUNT(DISTINCT session_hash) FROM kmc_analytics_events WHERE created_at >= DATE_SUB(NOW(), INTERVAL 5 MINUTE)")->fetchColumn();

    $stCur = $pdo->prepare("
        SELECT COUNT(*) AS total,
               COUNT(DISTINCT session_hash) AS visitors,
               SUM(CASE WHEN event_name = 'page_view' THEN 1 ELSE 0 END) AS pageviews,
               SUM(CASE WHEN event_name IN ('feature_click','cta_consultation_click') THEN 1 ELSE 0 END) AS clicks,
               SUM(CASE WHEN event_name = 'form_submit' THEN 1 ELSE 0 END) AS conversions
        FROM kmc_analytics_events
        WHERE created_at >= DATE_SUB(NOW(), INTERVAL {$rangeDays} DAY) {$appSql}
    ");
    $stCur->execute($bindApp);
    $rC = $stCur->fetch(PDO::FETCH_ASSOC) ?: [];
    $curKpi['total']       = (int)($rC['total'] ?? 0);
    $curKpi['visitors']    = (int)($rC['visitors'] ?? 0);
    $curKpi['pageviews']   = (int)($rC['pageviews'] ?? 0);
    $curKpi['clicks']      = (int)($rC['clicks'] ?? 0);
    $curKpi['conversions'] = (int)($rC['conversions'] ?? 0);
    $curKpi['views_per_session'] = $curKpi['visitors'] > 0 ? round($curKpi['pageviews'] / $curKpi['visitors'], 2) : 0.0;

    // Bounce rate (sessions with only 1 event in range)
    $stB = $pdo->prepare("
        SELECT COUNT(*) FROM (
            SELECT session_hash FROM kmc_analytics_events
            WHERE created_at >= DATE_SUB(NOW(), INTERVAL {$rangeDays} DAY) {$appSql}
            GROUP BY session_hash HAVING COUNT(*) = 1
        ) t
    ");
    $stB->execute($bindApp);
    $singleSess = (int)$stB->fetchColumn();
    $curKpi['bounce_pct'] = $curKpi['visitors'] > 0 ? (int)round(($singleSess / $curKpi['visitors']) * 100) : 0;

    // Previous period for delta %
    $prevSpan = $rangeDays * 2;
    $stPrev = $pdo->prepare("
        SELECT COUNT(DISTINCT session_hash) AS visitors,
               SUM(CASE WHEN event_name = 'page_view' THEN 1 ELSE 0 END) AS pageviews,
               SUM(CASE WHEN event_name IN ('feature_click','cta_consultation_click') THEN 1 ELSE 0 END) AS clicks,
               SUM(CASE WHEN event_name = 'form_submit' THEN 1 ELSE 0 END) AS conversions
        FROM kmc_analytics_events
        WHERE created_at >= DATE_SUB(NOW(), INTERVAL {$prevSpan} DAY)
          AND created_at < DATE_SUB(NOW(), INTERVAL {$rangeDays} DAY) {$appSql}
    ");
    $stPrev->execute($bindApp);
    $rP = $stPrev->fetch(PDO::FETCH_ASSOC) ?: [];
    $prevKpi['visitors']    = (int)($rP['visitors'] ?? 0);
    $prevKpi['pageviews']   = (int)($rP['pageviews'] ?? 0);
    $prevKpi['clicks']      = (int)($rP['clicks'] ?? 0);
    $prevKpi['conversions'] = (int)($rP['conversions'] ?? 0);

    // Time series (hourly for 24h, daily for 7d/14d/30d/90d)
    if ($range === '24h') {
        $bucketMap = [];
        for ($i = 23; $i >= 0; $i--) {
            $k = date('Y-m-d H:00', strtotime("-{$i} hours"));
            $bucketMap[$k] = ['key' => $k, 'label' => date('ga', strtotime($k)), 'visitors' => 0, 'pageviews' => 0, 'clicks' => 0];
        }
        $stS = $pdo->prepare("
            SELECT DATE_FORMAT(created_at, '%Y-%m-%d %H:00') AS b,
                   COUNT(DISTINCT session_hash) AS v,
                   SUM(CASE WHEN event_name = 'page_view' THEN 1 ELSE 0 END) AS pv,
                   SUM(CASE WHEN event_name <> 'page_view' THEN 1 ELSE 0 END) AS ck
            FROM kmc_analytics_events
            WHERE created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR) {$appSql}
            GROUP BY b
        ");
        $stS->execute($bindApp);
        foreach ($stS->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (isset($bucketMap[$row['b']])) {
                $bucketMap[$row['b']]['visitors']  = (int)$row['v'];
                $bucketMap[$row['b']]['pageviews'] = (int)$row['pv'];
                $bucketMap[$row['b']]['clicks']    = (int)$row['ck'];
            }
        }
        $series = array_values($bucketMap);
    } else {
        $bucketMap = [];
        for ($i = $rangeDays - 1; $i >= 0; $i--) {
            $k = date('Y-m-d', strtotime("-{$i} days"));
            $bucketMap[$k] = ['key' => $k, 'label' => date('M j', strtotime($k)), 'visitors' => 0, 'pageviews' => 0, 'clicks' => 0];
        }
        $stS = $pdo->prepare("
            SELECT DATE(created_at) AS b,
                   COUNT(DISTINCT session_hash) AS v,
                   SUM(CASE WHEN event_name = 'page_view' THEN 1 ELSE 0 END) AS pv,
                   SUM(CASE WHEN event_name <> 'page_view' THEN 1 ELSE 0 END) AS ck
            FROM kmc_analytics_events
            WHERE created_at >= DATE_SUB(CURDATE(), INTERVAL " . ($rangeDays - 1) . " DAY) {$appSql}
            GROUP BY b
        ");
        $stS->execute($bindApp);
        foreach ($stS->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (isset($bucketMap[$row['b']])) {
                $bucketMap[$row['b']]['visitors']  = (int)$row['v'];
                $bucketMap[$row['b']]['pageviews'] = (int)$row['pv'];
                $bucketMap[$row['b']]['clicks']    = (int)$row['ck'];
            }
        }
        $series = array_values($bucketMap);
    }

    // Breakdowns
    $stPages = $pdo->prepare("
        SELECT page_path, app_key, COUNT(*) AS hits, COUNT(DISTINCT session_hash) AS uniq
        FROM kmc_analytics_events
        WHERE event_name = 'page_view' AND created_at >= DATE_SUB(NOW(), INTERVAL {$rangeDays} DAY) {$appSql}
        GROUP BY page_path, app_key ORDER BY hits DESC LIMIT 10
    ");
    $stPages->execute($bindApp);
    $topPages = $stPages->fetchAll(PDO::FETCH_ASSOC);

    $stRef = $pdo->prepare("
        SELECT COALESCE(NULLIF(SUBSTRING_INDEX(SUBSTRING_INDEX(REPLACE(REPLACE(referrer,'https://',''),'http://',''), '/', 1), '?', 1), ''), 'Direct / None') AS ref_host,
               COUNT(DISTINCT session_hash) AS uniq, COUNT(*) AS hits
        FROM kmc_analytics_events
        WHERE event_name = 'page_view' AND created_at >= DATE_SUB(NOW(), INTERVAL {$rangeDays} DAY) {$appSql}
        GROUP BY ref_host ORDER BY uniq DESC LIMIT 10
    ");
    $stRef->execute($bindApp);
    $topReferrers = $stRef->fetchAll(PDO::FETCH_ASSOC);

    $stEv = $pdo->prepare("
        SELECT event_name, COALESCE(NULLIF(element_label,''), page_path) AS lbl, app_key, COUNT(*) AS hits
        FROM kmc_analytics_events
        WHERE event_name <> 'page_view' AND created_at >= DATE_SUB(NOW(), INTERVAL {$rangeDays} DAY) {$appSql}
        GROUP BY event_name, lbl, app_key ORDER BY hits DESC LIMIT 12
    ");
    $stEv->execute($bindApp);
    $topEvents = $stEv->fetchAll(PDO::FETCH_ASSOC);

    $stDev = $pdo->prepare("SELECT device_type AS name, COUNT(DISTINCT session_hash) AS hits FROM kmc_analytics_events WHERE created_at >= DATE_SUB(NOW(), INTERVAL {$rangeDays} DAY) {$appSql} GROUP BY device_type ORDER BY hits DESC");
    $stDev->execute($bindApp);
    $byDevice = $stDev->fetchAll(PDO::FETCH_ASSOC);

    $stBr = $pdo->prepare("SELECT browser AS name, COUNT(DISTINCT session_hash) AS hits FROM kmc_analytics_events WHERE created_at >= DATE_SUB(NOW(), INTERVAL {$rangeDays} DAY) {$appSql} GROUP BY browser ORDER BY hits DESC");
    $stBr->execute($bindApp);
    $byBrowser = $stBr->fetchAll(PDO::FETCH_ASSOC);

    $stByApp = $pdo->prepare("SELECT app_key AS name, COUNT(*) AS hits, COUNT(DISTINCT session_hash) AS uniq FROM kmc_analytics_events WHERE created_at >= DATE_SUB(NOW(), INTERVAL {$rangeDays} DAY) GROUP BY app_key ORDER BY hits DESC");
    $stByApp->execute();
    $byApp = $stByApp->fetchAll(PDO::FETCH_ASSOC);

    $stLive = $pdo->prepare("
        SELECT id, event_name, app_key, page_path, element_label, session_hash, user_name, device_type, browser, referrer, ip_address, created_at
        FROM kmc_analytics_events
        WHERE 1=1 {$appSql}
        ORDER BY id DESC LIMIT 40
    ");
    $stLive->execute($bindApp);
    $liveEvents = $stLive->fetchAll(PDO::FETCH_ASSOC);

    // User Profiles (OpenPanel Profiles)
    $stProf = $pdo->prepare("
        SELECT COALESCE(NULLIF(user_name,''), CONCAT('Visitor #', LEFT(session_hash, 8))) AS profile_name,
               MAX(user_id) AS uid,
               MAX(device_type) AS device_type,
               MAX(browser) AS browser,
               COUNT(*) AS total_events,
               COUNT(DISTINCT app_key) AS apps_used,
               GROUP_CONCAT(DISTINCT app_key ORDER BY app_key SEPARATOR ',') AS app_list,
               MAX(created_at) AS last_seen
        FROM kmc_analytics_events
        WHERE created_at >= DATE_SUB(NOW(), INTERVAL {$rangeDays} DAY) {$appSql}
        GROUP BY profile_name
        ORDER BY last_seen DESC
        LIMIT 40
    ");
    $stProf->execute($bindApp);
    $profiles = $stProf->fetchAll(PDO::FETCH_ASSOC);

    // Funnels
    $fW = $pdo->query("
        SELECT COUNT(DISTINCT CASE WHEN app_key='website' AND event_name='page_view' THEN session_hash END) AS visits,
               COUNT(DISTINCT CASE WHEN app_key='website' AND event_name IN ('cta_consultation_click','feature_click') THEN session_hash END) AS engaged,
               COUNT(DISTINCT CASE WHEN app_key='website' AND event_name='form_submit' THEN session_hash END) AS submitted
        FROM kmc_analytics_events WHERE created_at >= DATE_SUB(NOW(), INTERVAL {$rangeDays} DAY)
    ")->fetch(PDO::FETCH_ASSOC) ?: [];
    $webFunnel = ['visits' => (int)($fW['visits'] ?? 0), 'engaged' => (int)($fW['engaged'] ?? 0), 'submitted' => (int)($fW['submitted'] ?? 0)];

    $fP = $pdo->query("
        SELECT COUNT(DISTINCT CASE WHEN app_key='portal_hub' AND event_name='page_view' THEN session_hash END) AS hub_visits,
               COUNT(DISTINCT CASE WHEN app_key='portal_hub' AND event_name='feature_click' THEN session_hash END) AS app_clicks,
               COUNT(DISTINCT CASE WHEN app_key NOT IN ('website','portal_hub') THEN session_hash END) AS actions
        FROM kmc_analytics_events WHERE created_at >= DATE_SUB(NOW(), INTERVAL {$rangeDays} DAY)
    ")->fetch(PDO::FETCH_ASSOC) ?: [];
    $portalFunnel = ['hub_visits' => (int)($fP['hub_visits'] ?? 0), 'app_clicks' => (int)($fP['app_clicks'] ?? 0), 'actions' => (int)($fP['actions'] ?? 0)];
} catch (Throwable $e) {}

// 3. Unified Per-App Audit Logs
function mon_classify_eco_app(string $action, string $targetType): string {
    $s = strtolower($action . ' ' . $targetType);
    if (strpos($s, 'payroll') !== false || strpos($s, 'payslip') !== false || strpos($s, 'salary') !== false) return 'payroll';
    if (strpos($s, 'billing') !== false || strpos($s, 'soa') !== false || strpos($s, 'invoice') !== false || strpos($s, 'receipt') !== false) return 'billing';
    if (strpos($s, 'operation') !== false || strpos($s, 'engagement') !== false || strpos($s, 'tax') !== false) return 'operations';
    if (strpos($s, 'proposal') !== false || strpos($s, 'crm') !== false || strpos($s, 'marketing') !== false || strpos($s, 'lead') !== false) return 'crm';
    if (strpos($s, 'access') !== false || strpos($s, 'permission') !== false || strpos($s, 'company') !== false) return 'access_control';
    if (strpos($s, 'login') !== false || strpos($s, 'logout') !== false || strpos($s, 'password') !== false || strpos($s, 'auth') !== false) return 'portal_auth';
    return 'hris';
}

$unifiedLogs = [];
try {
    $stEcoLogs = $pdo->query("
        SELECT a.action, a.target_type, a.target_id, a.details, a.ip_address, a.created_at,
               COALESCE(e.full_name, u.email, CONCAT('User #', a.actor_id)) AS actor_name
        FROM activity_logs a
        LEFT JOIN users u ON u.id = a.actor_id
        LEFT JOIN employees e ON e.user_id = u.id
        ORDER BY a.created_at DESC LIMIT 250
    ");
    foreach ($stEcoLogs ? $stEcoLogs->fetchAll(PDO::FETCH_ASSOC) : [] as $r) {
        $unifiedLogs[] = [
            'ts' => (string)($r['created_at'] ?? ''),
            'app' => mon_classify_eco_app((string)($r['action'] ?? ''), (string)($r['target_type'] ?? '')),
            'actor' => (string)($r['actor_name'] ?? 'System'),
            'action' => (string)($r['action'] ?? ''),
            'details' => trim(((string)($r['target_type'] ?? '') !== '' ? '[' . $r['target_type'] . ($r['target_id'] ? ' #' . $r['target_id'] : '') . '] ' : '') . (string)($r['details'] ?? '')),
            'ip' => (string)($r['ip_address'] ?? '-'),
            'source' => 'Ecosystem DB',
        ];
    }
} catch (Throwable $e) {}

if ($dbTire['ok'] && $dbTire['pdo'] instanceof PDO) {
    try {
        $stTLogs = $dbTire['pdo']->query("
            SELECT a.action, a.details, a.ip_address, a.created_at,
                   COALESCE(u.name, u.username, 'System') AS actor_name, b.name AS branch_name
            FROM audit_logs a
            LEFT JOIN users u ON u.id = a.user_id
            LEFT JOIN branches b ON b.id = a.branch_id
            ORDER BY a.created_at DESC LIMIT 250
        ");
        foreach ($stTLogs ? $stTLogs->fetchAll(PDO::FETCH_ASSOC) : [] as $r) {
            $det = (!empty($r['branch_name']) ? '[' . $r['branch_name'] . '] ' : '') . (string)($r['details'] ?? '');
            $unifiedLogs[] = [
                'ts' => (string)($r['created_at'] ?? ''), 'app' => 'tire_inventory',
                'actor' => (string)($r['actor_name'] ?? 'System'), 'action' => (string)($r['action'] ?? ''),
                'details' => trim($det), 'ip' => (string)($r['ip_address'] ?? '-'), 'source' => 'Tire DB',
            ];
        }
    } catch (Throwable $e) {}
}

$inqFile = $publicHtmlRoot . '/KMC Website/inquiries_log.json';
if (is_file($inqFile)) {
    $inqArr = json_decode((string)@file_get_contents($inqFile), true);
    if (is_array($inqArr)) {
        foreach (array_slice(array_reverse($inqArr), 0, 80) as $inq) {
            if (!is_array($inq)) continue;
            $unifiedLogs[] = [
                'ts' => (string)($inq['timestamp'] ?? $inq['created_at'] ?? $inq['date'] ?? ''),
                'app' => 'website', 'actor' => (string)($inq['name'] ?? $inq['email'] ?? 'Visitor'),
                'action' => 'Inquiry: ' . (string)($inq['service'] ?? 'Consultation'),
                'details' => mb_substr((string)($inq['message'] ?? $inq['email'] ?? ''), 0, 140),
                'ip' => (string)($inq['ip'] ?? '-'), 'source' => 'Website',
            ];
        }
    }
}

usort($unifiedLogs, fn($a, $b) => strcmp($b['ts'], $a['ts']));

$appLogCounts = [];
foreach ($unifiedLogs as $lg) {
    $appLogCounts[$lg['app']] = ($appLogCounts[$lg['app']] ?? 0) + 1;
}

$filteredLogs = array_values(array_filter($unifiedLogs, function ($lg) use ($scopeApp, $filterQ) {
    if ($scopeApp !== 'all' && $lg['app'] !== $scopeApp) return false;
    if ($filterQ !== '') {
        $hay = strtolower($lg['actor'] . ' ' . $lg['action'] . ' ' . $lg['details'] . ' ' . $lg['ip'] . ' ' . $lg['app']);
        if (strpos($hay, strtolower($filterQ)) === false) return false;
    }
    return true;
}));

if (!empty($_GET['export']) && $_GET['export'] === 'logs_csv') {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="kmc_logs_' . date('Ymd_His') . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Timestamp', 'Application', 'Actor', 'Action', 'Details', 'IP Address', 'Source']);
    foreach ($filteredLogs as $lg) {
        fputcsv($out, [$lg['ts'], $appMeta[$lg['app']]['label'] ?? $lg['app'], $lg['actor'], $lg['action'], $lg['details'], $lg['ip'], $lg['source']]);
    }
    fclose($out);
    exit;
}

// 4. Security, Rate Limits, Server Diagnostics, Tables, Error Logs
$rlEntries = [];
$activeLockouts = 0;
if (is_dir($rlDir)) {
    $now = time();
    foreach (glob($rlDir . DIRECTORY_SEPARATOR . '*.json') ?: [] as $f) {
        $d = json_decode((string)@file_get_contents($f), true);
        if (!is_array($d)) continue;
        $until = (int)($d['locked_until'] ?? 0);
        $isLocked = $until > $now;
        if ($isLocked) $activeLockouts++;
        $attempts = array_filter((array)($d['attempts'] ?? []), fn($ts) => ($now - (int)$ts) < 900);
        if (!$isLocked && empty($attempts)) continue;
        $rlEntries[] = [
            'file' => basename($f), 'attempts' => count($attempts), 'locked' => $isLocked,
            'remaining_min' => $isLocked ? max(1, (int)ceil(($until - $now) / 60)) : 0,
            'updated_at' => date('Y-m-d H:i:s', @filemtime($f) ?: $now),
        ];
    }
}

$recentLogins = [];
try {
    $recentLogins = $pdo->query("
        SELECT u.email, u.role, u.last_login_at, u.is_active, COALESCE(e.full_name, u.email) AS full_name
        FROM users u LEFT JOIN employees e ON e.user_id = u.id
        WHERE u.last_login_at IS NOT NULL ORDER BY u.last_login_at DESC LIMIT 15
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {}

$diskTotal = @disk_total_space($publicHtmlRoot) ?: 0;
$diskFree  = @disk_free_space($publicHtmlRoot) ?: 0;
$diskUsedPct = $diskTotal > 0 ? round((($diskTotal - $diskFree) / $diskTotal) * 100, 1) : 0;
$memUsedMb = round(memory_get_usage(true) / 1048576, 1);
$memLimit  = (string)ini_get('memory_limit');

$securityChecks = [
    ['label' => 'Root .htaccess Protection', 'ok' => is_file($publicHtmlRoot . '/.htaccess'), 'detail' => 'public_html/.htaccess'],
    ['label' => 'Shared Folder HTTP Deny', 'ok' => is_file($publicHtmlRoot . '/KMC_ECO_System/shared/.htaccess'), 'detail' => 'KMC_ECO_System/shared/.htaccess'],
    ['label' => 'HTTPS / TLS Active', 'ok' => $isHttps, 'detail' => $isHttps ? 'TLS Enabled' : ($isLocalhost ? 'HTTP (XAMPP Local)' : 'Enable SSL')],
    ['label' => 'HttpOnly Session Cookies', 'ok' => (bool)ini_get('session.cookie_httponly'), 'detail' => 'cookie_httponly=' . (ini_get('session.cookie_httponly') ?: '0')],
    ['label' => 'Production Error Hiding', 'ok' => $isLocalhost || !filter_var(ini_get('display_errors'), FILTER_VALIDATE_BOOLEAN), 'detail' => 'display_errors=' . (ini_get('display_errors') ?: '0')],
    ['label' => 'OpenPanel / Telemetry Script', 'ok' => is_file($publicHtmlRoot . '/KMC_ECO_System/shared/kmc_telemetry.js'), 'detail' => $openPanelCfg['enabled'] ? 'Self-Hosted + OpenPanel Connected' : 'Self-Hosted Active'],
];

$healthyDbs = count(array_filter($dbProbes, fn($d) => $d['ok']));
$passedSec  = count(array_filter($securityChecks, fn($c) => $c['ok']));
$healthScore = (int)round((($healthyDbs / max(1, count($dbProbes))) * 50) + (($passedSec / max(1, count($securityChecks))) * 50));

// 5. APM: Sentry-style JS Errors & Real-User Page Load Performance (RUM)
$jsErrors24h = 0;
$jsErrorsList = [];
$perfSummary = ['samples' => 0, 'avg_load' => 0, 'avg_ttfb' => 0, 'slow_count' => 0];
$perfByPage = [];
try {
    $jsErrors24h = (int)$pdo->query("SELECT COUNT(*) FROM kmc_analytics_events WHERE event_name = 'js_error' AND created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)")->fetchColumn();
    $stJs = $pdo->prepare("
        SELECT element_label AS message, app_key, page_path, user_name, device_type, browser, meta_json, created_at
        FROM kmc_analytics_events
        WHERE event_name = 'js_error' AND created_at >= DATE_SUB(NOW(), INTERVAL {$rangeDays} DAY) {$appSql}
        ORDER BY id DESC LIMIT 40
    ");
    $stJs->execute($bindApp);
    $jsErrorsList = $stJs->fetchAll(PDO::FETCH_ASSOC);

    $stPerf = $pdo->prepare("
        SELECT page_path, app_key, meta_json
        FROM kmc_analytics_events
        WHERE event_name = 'page_perf' AND created_at >= DATE_SUB(NOW(), INTERVAL {$rangeDays} DAY) {$appSql}
        ORDER BY id DESC LIMIT 400
    ");
    $stPerf->execute($bindApp);
    $pageBuckets = [];
    $sumLoad = 0; $sumTtfb = 0; $cntPerf = 0; $slowCnt = 0;
    foreach ($stPerf->fetchAll(PDO::FETCH_ASSOC) as $pr) {
        $m = json_decode((string)$pr['meta_json'], true);
        if (!is_array($m)) continue;
        $l = (int)($m['load_ms'] ?? 0);
        $t = (int)($m['ttfb_ms'] ?? 0);
        if ($l <= 0) continue;
        $cntPerf++;
        $sumLoad += $l;
        $sumTtfb += $t;
        if ($l >= 2500) $slowCnt++;
        $pk = (string)$pr['page_path'];
        if (!isset($pageBuckets[$pk])) {
            $pageBuckets[$pk] = ['path' => $pk, 'app' => (string)$pr['app_key'], 'sum_load' => 0, 'sum_ttfb' => 0, 'max_load' => 0, 'cnt' => 0];
        }
        $pageBuckets[$pk]['sum_load'] += $l;
        $pageBuckets[$pk]['sum_ttfb'] += $t;
        $pageBuckets[$pk]['max_load'] = max($pageBuckets[$pk]['max_load'], $l);
        $pageBuckets[$pk]['cnt']++;
    }
    if ($cntPerf > 0) {
        $perfSummary = [
            'samples'    => $cntPerf,
            'avg_load'   => (int)round($sumLoad / $cntPerf),
            'avg_ttfb'   => (int)round($sumTtfb / $cntPerf),
            'slow_count' => $slowCnt,
        ];
        foreach ($pageBuckets as $b) {
            $perfByPage[] = [
                'path'     => $b['path'],
                'app'      => $b['app'],
                'samples'  => $b['cnt'],
                'avg_load' => (int)round($b['sum_load'] / $b['cnt']),
                'avg_ttfb' => (int)round($b['sum_ttfb'] / $b['cnt']),
                'max_load' => $b['max_load'],
            ];
        }
        usort($perfByPage, fn($a, $b) => $b['avg_load'] <=> $a['avg_load']);
        $perfByPage = array_slice($perfByPage, 0, 12);
    }
} catch (Throwable $e) {}

// Active Tire Inventory Sessions (from Tire DB current_session_id)
$activeTireSessions = [];
if ($dbTire['ok'] && $dbTire['pdo'] instanceof PDO) {
    try {
        $activeTireSessions = $dbTire['pdo']->query("
            SELECT u.id, u.username, u.name, u.role, u.access_type, c.name AS company_name, b.name AS branch_name
            FROM users u
            LEFT JOIN companies c ON c.id = u.company_id
            LEFT JOIN branches b ON b.id = u.branch_id
            WHERE u.current_session_id IS NOT NULL AND u.current_session_id <> ''
            ORDER BY u.id ASC LIMIT 20
        ")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {}
}

// Proactive System Alerts
$systemAlerts = [];
foreach ($dbProbes as $dbP) {
    if (!$dbP['ok']) {
        $systemAlerts[] = ['level' => 'err', 'msg' => "Database Offline: {$dbP['label']} ({$dbP['error']})", 'tab' => 'health'];
    }
}
if ($activeLockouts > 0) {
    $systemAlerts[] = ['level' => 'warn', 'msg' => "{$activeLockouts} active brute-force login lockout(s) detected.", 'tab' => 'security'];
}
if ($jsErrors24h > 0) {
    $systemAlerts[] = ['level' => 'warn', 'msg' => "{$jsErrors24h} client-side JavaScript error(s) captured in the last 24 hours.", 'tab' => 'apm'];
}
if ($diskUsedPct >= 85) {
    $systemAlerts[] = ['level' => 'err', 'msg' => "High disk usage: {$diskUsedPct}% used on server volume.", 'tab' => 'health'];
}

// 6. Per-User Support & Incident Investigation Directory + Timeline
$selectedUser = trim((string)($_GET['user'] ?? ''));
$userSearchQ  = trim((string)($_GET['uq'] ?? ''));
$userTypeFlt  = (string)($_GET['utype'] ?? 'all');
if (!in_array($userTypeFlt, ['all', 'audit', 'errors', 'telemetry'], true)) {
    $userTypeFlt = 'all';
}

$userDirectory = [];
$addDirUser = function (string $key, array $info) use (&$userDirectory): void {
    $norm = strtolower(trim($key));
    if ($norm === '' || $norm === 'system' || $norm === 'visitor') return;
    if (!isset($userDirectory[$norm])) {
        $userDirectory[$norm] = [
            'name'        => $info['name'] ?? $key,
            'identifier'  => $info['identifier'] ?? $key,
            'role'        => $info['role'] ?? 'User',
            'source'      => $info['source'] ?? 'Portal',
            'audit_cnt'   => 0,
            'event_cnt'   => 0,
            'error_cnt'   => 0,
            'apps'        => [],
            'last_seen'   => $info['last_seen'] ?? '',
            'device'      => $info['device'] ?? '-',
        ];
    } else {
        if (!empty($info['role']) && $userDirectory[$norm]['role'] === 'User') $userDirectory[$norm]['role'] = $info['role'];
        if (!empty($info['last_seen']) && $info['last_seen'] > $userDirectory[$norm]['last_seen']) $userDirectory[$norm]['last_seen'] = $info['last_seen'];
        if (!empty($info['device']) && $userDirectory[$norm]['device'] === '-') $userDirectory[$norm]['device'] = $info['device'];
    }
};

// Seed directory from Ecosystem users
try {
    foreach ($pdo->query("SELECT u.email, u.role, u.last_login_at, COALESCE(e.full_name, u.email) AS full_name FROM users u LEFT JOIN employees e ON e.user_id = u.id ORDER BY u.last_login_at DESC LIMIT 120")->fetchAll(PDO::FETCH_ASSOC) as $eu) {
        $addDirUser((string)$eu['full_name'], [
            'name' => (string)$eu['full_name'], 'identifier' => (string)$eu['email'],
            'role' => strtoupper((string)$eu['role']), 'source' => 'Ecosystem', 'last_seen' => (string)($eu['last_login_at'] ?? ''),
        ]);
    }
} catch (Throwable $e) {}

// Seed directory from Tire Inventory users
if ($dbTire['ok'] && $dbTire['pdo'] instanceof PDO) {
    try {
        foreach ($dbTire['pdo']->query("SELECT username, name, role, access_type FROM users ORDER BY id ASC LIMIT 120")->fetchAll(PDO::FETCH_ASSOC) as $tuRow) {
            $nm = trim((string)($tuRow['name'] ?: $tuRow['username']));
            $addDirUser($nm, [
                'name' => $nm, 'identifier' => (string)$tuRow['username'],
                'role' => (string)($tuRow['access_type'] ?: $tuRow['role']), 'source' => 'Tire Inventory',
            ]);
        }
    } catch (Throwable $e) {}
}

// Aggregate audit counts & apps from unifiedLogs
foreach ($unifiedLogs as $lg) {
    $actor = trim((string)$lg['actor']);
    if ($actor === '' || $actor === 'System' || $actor === 'Visitor') continue;
    $addDirUser($actor, ['name' => $actor, 'identifier' => $actor, 'last_seen' => $lg['ts']]);
    $nk = strtolower($actor);
    if (isset($userDirectory[$nk])) {
        $userDirectory[$nk]['audit_cnt']++;
        $userDirectory[$nk]['apps'][$lg['app']] = true;
        if ($lg['ts'] > $userDirectory[$nk]['last_seen']) $userDirectory[$nk]['last_seen'] = $lg['ts'];
    }
}

// Aggregate telemetry counts & JS error counts per user
try {
    $stUserTel = $pdo->query("
        SELECT user_name,
               COUNT(*) AS ev_cnt,
               SUM(CASE WHEN event_name = 'js_error' THEN 1 ELSE 0 END) AS err_cnt,
               GROUP_CONCAT(DISTINCT app_key SEPARATOR ',') AS apps,
               MAX(CONCAT(device_type, ' · ', browser)) AS dev,
               MAX(created_at) AS last_ts
        FROM kmc_analytics_events
        WHERE user_name IS NOT NULL AND user_name <> ''
        GROUP BY user_name
        ORDER BY last_ts DESC LIMIT 120
    ");
    foreach ($stUserTel ? $stUserTel->fetchAll(PDO::FETCH_ASSOC) : [] as $ut) {
        $un = trim((string)$ut['user_name']);
        $addDirUser($un, ['name' => $un, 'identifier' => $un, 'last_seen' => (string)$ut['last_ts'], 'device' => (string)$ut['dev']]);
        $nk = strtolower($un);
        if (isset($userDirectory[$nk])) {
            $userDirectory[$nk]['event_cnt'] += (int)$ut['ev_cnt'];
            $userDirectory[$nk]['error_cnt'] += (int)$ut['err_cnt'];
            foreach (explode(',', (string)$ut['apps']) as $ak) {
                if ($ak !== '') $userDirectory[$nk]['apps'][$ak] = true;
            }
            if ((string)$ut['last_ts'] > $userDirectory[$nk]['last_seen']) $userDirectory[$nk]['last_seen'] = (string)$ut['last_ts'];
            if (!empty($ut['dev'])) $userDirectory[$nk]['device'] = (string)$ut['dev'];
        }
    }
} catch (Throwable $e) {}

$userDirList = array_values($userDirectory);
usort($userDirList, fn($a, $b) => strcmp($b['last_seen'], $a['last_seen']));

if ($userSearchQ !== '') {
    $uqLow = strtolower($userSearchQ);
    $userDirList = array_values(array_filter($userDirList, function ($row) use ($uqLow) {
        return strpos(strtolower($row['name'] . ' ' . $row['identifier'] . ' ' . $row['role'] . ' ' . $row['source']), $uqLow) !== false;
    }));
}

// Build selected user's full chronological investigation timeline
$userTimeline = [];
$userStats = ['total' => 0, 'audit' => 0, 'errors' => 0, 'telemetry' => 0, 'last_ip' => '-', 'last_device' => '-', 'last_seen' => '-'];
if ($selectedUser !== '') {
    $selLow = strtolower($selectedUser);
    foreach ($unifiedLogs as $lg) {
        if (strpos(strtolower($lg['actor']), $selLow) !== false || strpos(strtolower($lg['details']), $selLow) !== false) {
            $userTimeline[] = [
                'ts' => $lg['ts'], 'kind' => 'audit', 'app' => $lg['app'],
                'event' => $lg['action'], 'details' => $lg['details'],
                'ip' => $lg['ip'], 'device' => $lg['source'],
            ];
            $userStats['audit']++;
            if ($userStats['last_ip'] === '-' && $lg['ip'] !== '' && $lg['ip'] !== '-') $userStats['last_ip'] = $lg['ip'];
        }
    }
    try {
        $stUT = $pdo->prepare("
            SELECT event_name, app_key, page_path, element_label, device_type, browser, ip_address, meta_json, created_at
            FROM kmc_analytics_events
            WHERE LOWER(COALESCE(user_name, '')) LIKE ?
            ORDER BY id DESC LIMIT 200
        ");
        $stUT->execute(['%' . $selLow . '%']);
        foreach ($stUT->fetchAll(PDO::FETCH_ASSOC) as $ev) {
            $isErr = ($ev['event_name'] === 'js_error');
            $kind = $isErr ? 'errors' : 'telemetry';
            $det = trim(($ev['element_label'] ? $ev['element_label'] . ' — ' : '') . (string)$ev['page_path']);
            if ($ev['event_name'] === 'page_perf' && !empty($ev['meta_json'])) {
                $pm = json_decode((string)$ev['meta_json'], true);
                if (is_array($pm) && !empty($pm['load_ms'])) $det .= ' (Load: ' . (int)$pm['load_ms'] . 'ms)';
            }
            $devStr = trim((string)$ev['device_type'] . ' · ' . (string)$ev['browser']);
            $userTimeline[] = [
                'ts' => (string)$ev['created_at'], 'kind' => $kind, 'app' => (string)$ev['app_key'],
                'event' => (string)$ev['event_name'], 'details' => $det,
                'ip' => (string)($ev['ip_address'] ?: '-'), 'device' => $devStr,
            ];
            if ($isErr) $userStats['errors']++; else $userStats['telemetry']++;
            if ($userStats['last_device'] === '-' && $devStr !== '') $userStats['last_device'] = $devStr;
            if ($userStats['last_ip'] === '-' && !empty($ev['ip_address'])) $userStats['last_ip'] = (string)$ev['ip_address'];
        }
    } catch (Throwable $e) {}

    usort($userTimeline, fn($a, $b) => strcmp($b['ts'], $a['ts']));
    $userStats['total'] = count($userTimeline);
    if (!empty($userTimeline)) $userStats['last_seen'] = $userTimeline[0]['ts'];

    // Export User Timeline CSV
    if (!empty($_GET['export']) && $_GET['export'] === 'user_csv') {
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="kmc_user_timeline_' . preg_replace('/[^a-zA-Z0-9_-]/', '_', $selectedUser) . '_' . date('Ymd_His') . '.csv"');
        $out = fopen('php://output', 'w');
        fputcsv($out, ['Timestamp', 'Category', 'Application', 'Event / Action', 'Details', 'IP Address', 'Device / Source']);
        foreach ($userTimeline as $tl) {
            fputcsv($out, [$tl['ts'], strtoupper($tl['kind']), $appMeta[$tl['app']]['label'] ?? $tl['app'], $tl['event'], $tl['details'], $tl['ip'], $tl['device']]);
        }
        fclose($out);
        exit;
    }
}

$ecoTables = [];
try {
    $dbCur = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
    $stT = $pdo->prepare("
        SELECT TABLE_NAME, TABLE_ROWS, ROUND((DATA_LENGTH + INDEX_LENGTH) / 1048576, 2) AS size_mb
        FROM information_schema.TABLES WHERE TABLE_SCHEMA = ?
        ORDER BY (DATA_LENGTH + INDEX_LENGTH) DESC LIMIT 15
    ");
    $stT->execute([$dbCur]);
    $ecoTables = $stT->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {}

$errorLogPath = (string)ini_get('error_log');
if ($errorLogPath === '' || !is_file($errorLogPath)) {
    foreach (['C:/xampp/php/logs/php_error_log', 'C:/xampp/apache/logs/error.log', '/tmp/php_errors.log'] as $cand) {
        if (is_file($cand)) { $errorLogPath = $cand; break; }
    }
}
$errorLogLines = [];
if ($errorLogPath !== '' && is_file($errorLogPath) && is_readable($errorLogPath)) {
    $errorLogLines = array_slice(@file($errorLogPath, FILE_IGNORE_NEW_LINES) ?: [], -100);
}

if (!empty($_GET['export']) && $_GET['export'] === 'diagnostics_json') {
    header('Content-Type: application/json; charset=UTF-8');
    header('Content-Disposition: attachment; filename="kmc_diagnostics_' . date('Ymd_His') . '.json"');
    echo json_encode([
        'generated_at' => date('c'), 'environment' => $isLocalhost ? 'Local XAMPP' : 'Hostinger Live',
        'php_version' => PHP_VERSION, 'health_score' => $healthScore, 'disk_used_pct' => $diskUsedPct,
        'databases' => array_map(fn($d) => array_diff_key($d, ['pdo' => true]), $dbProbes),
        'security' => $securityChecks, 'active_lockouts' => $activeLockouts, 'kpi' => $curKpi,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    exit;
}

$dVis = mon_pct_delta($curKpi['visitors'], $prevKpi['visitors']);
$dPv  = mon_pct_delta($curKpi['pageviews'], $prevKpi['pageviews']);
$dClk = mon_pct_delta($curKpi['clicks'], $prevKpi['clicks']);
$dCnv = mon_pct_delta($curKpi['conversions'], $prevKpi['conversions']);

function mon_url(array $override = []): string {
    global $activeTab, $range, $scopeApp;
    $params = array_merge(['tab' => $activeTab, 'range' => $range, 'app' => $scopeApp], $override);
    return '?' . http_build_query($params);
}
?><!doctype html>
<html lang="en" class="dark">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>KMC System Monitoring (L1)</title>
  <style>
    :root {
      --bg: #09090B;
      --sidebar: #0C0C0F;
      --card: #111114;
      --card-hover: #16161A;
      --border: rgba(255, 255, 255, 0.08);
      --border-strong: rgba(255, 255, 255, 0.14);
      --text: #FAFAFA;
      --muted: #A1A1AA;
      --subtle: #71717A;
      --accent: #3B82F6;
      --accent-soft: rgba(59, 130, 246, 0.14);
      --emerald: #10B981;
      --emerald-soft: rgba(16, 185, 129, 0.14);
      --red: #EF4444;
      --red-soft: rgba(239, 68, 68, 0.14);
      --amber: #F59E0B;
      --amber-soft: rgba(245, 158, 11, 0.14);
    }
    * { box-sizing: border-box; }
    body {
      margin: 0;
      font-family: Inter, -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
      background: var(--bg);
      color: var(--text);
      font-size: 13.5px;
      line-height: 1.5;
      -webkit-font-smoothing: antialiased;
    }
    .app-shell { display: flex; min-height: 100vh; }

    /* OpenPanel-style Minimal Left Rail */
    .rail {
      width: 244px; flex-shrink: 0;
      background: var(--sidebar);
      border-right: 1px solid var(--border);
      display: flex; flex-direction: column;
      position: sticky; top: 0; height: 100vh;
      padding: 14px 12px;
    }
    .rail-brand {
      display: flex; align-items: center; gap: 10px;
      padding: 6px 8px 14px; border-bottom: 1px solid var(--border); margin-bottom: 12px;
    }
    .op-logo {
      width: 28px; height: 28px; border-radius: 7px;
      background: linear-gradient(135deg, #FFFFFF 0%, #A1A1AA 100%);
      color: #09090B; display: grid; place-items: center;
      font-weight: 900; font-size: 13px; letter-spacing: -0.5px; flex-shrink: 0;
    }
    .rail-brand b { font-size: 14px; font-weight: 700; letter-spacing: -0.2px; display: block; }
    .rail-brand small { font-size: 11px; color: var(--subtle); display: block; }

    .rail-group { font-size: 10.5px; font-weight: 600; letter-spacing: 0.08em; color: var(--subtle); padding: 10px 10px 6px; text-transform: uppercase; }
    .rail-nav { display: flex; flex-direction: column; gap: 2px; flex: 1; overflow-y: auto; }
    .rail-link {
      display: flex; align-items: center; gap: 9px;
      padding: 8px 10px; border-radius: 8px; color: var(--muted);
      text-decoration: none; font-weight: 500; font-size: 13px;
      transition: background 0.12s, color 0.12s;
    }
    .rail-link svg { width: 16px; height: 16px; stroke: currentColor; fill: none; stroke-width: 1.8; flex-shrink: 0; opacity: 0.8; }
    .rail-link:hover { background: rgba(255,255,255,0.04); color: var(--text); }
    .rail-link.active { background: rgba(255,255,255,0.08); color: var(--text); font-weight: 600; }
    .rail-link.active svg { opacity: 1; color: #FFFFFF; }
    .rail-count {
      margin-left: auto; font-size: 11px; font-variant-numeric: tabular-nums;
      color: var(--subtle); background: rgba(255,255,255,0.05); padding: 1px 7px; border-radius: 999px;
    }
    .rail-count.alert { background: var(--red-soft); color: #FCA5A5; }

    .rail-foot {
      border-top: 1px solid var(--border); padding-top: 12px; margin-top: 10px;
      display: flex; flex-direction: column; gap: 8px;
    }
    .back-btn {
      display: flex; align-items: center; justify-content: center; gap: 6px;
      padding: 8px 12px; border-radius: 8px; background: #FAFAFA; color: #09090B;
      text-decoration: none; font-weight: 700; font-size: 12.5px;
    }
    .back-btn:hover { background: #E4E4E7; }

    /* Main Content Area */
    .main { flex: 1; min-width: 0; display: flex; flex-direction: column; }
    .header {
      height: 58px; border-bottom: 1px solid var(--border);
      padding: 0 24px; display: flex; align-items: center; justify-content: space-between;
      gap: 12px; background: rgba(9,9,11,0.85); backdrop-filter: blur(10px);
      position: sticky; top: 0; z-index: 30; flex-wrap: wrap;
    }
    .header-left { display: flex; align-items: center; gap: 12px; }
    .header-left h1 { margin: 0; font-size: 15px; font-weight: 700; letter-spacing: -0.2px; }
    .live-pill {
      display: inline-flex; align-items: center; gap: 6px;
      padding: 3px 10px; border-radius: 999px; font-size: 11.5px; font-weight: 600;
      background: var(--emerald-soft); color: #6EE7B7; border: 1px solid rgba(16,185,129,0.25);
      font-variant-numeric: tabular-nums;
    }
    .live-dot {
      width: 7px; height: 7px; border-radius: 50%; background: var(--emerald);
      box-shadow: 0 0 0 0 rgba(16,185,129,0.7); animation: pulse 1.8s infinite;
    }
    @keyframes pulse {
      0% { box-shadow: 0 0 0 0 rgba(16,185,129,0.7); }
      70% { box-shadow: 0 0 0 6px rgba(16,185,129,0); }
      100% { box-shadow: 0 0 0 0 rgba(16,185,129,0); }
    }

    .controls { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
    .seg {
      display: inline-flex; background: var(--card); border: 1px solid var(--border);
      border-radius: 8px; padding: 2px;
    }
    .seg a {
      padding: 4px 9px; border-radius: 6px; font-size: 12px; font-weight: 600;
      color: var(--muted); text-decoration: none;
    }
    .seg a.active { background: #27272A; color: var(--text); }
    .seg a:hover:not(.active) { color: var(--text); }

    select, .input {
      background: var(--card); color: var(--text); border: 1px solid var(--border);
      border-radius: 8px; padding: 6px 10px; font-size: 12.5px; outline: none;
    }
    select:focus, .input:focus { border-color: rgba(255,255,255,0.3); }

    .btn {
      display: inline-flex; align-items: center; gap: 6px;
      padding: 6px 12px; border-radius: 8px; font-size: 12.5px; font-weight: 600;
      background: var(--card); color: var(--text); border: 1px solid var(--border);
      text-decoration: none; cursor: pointer;
    }
    .btn:hover { background: var(--card-hover); border-color: var(--border-strong); }
    .btn-primary { background: #FAFAFA; color: #09090B; border-color: #FAFAFA; }
    .btn-primary:hover { background: #E4E4E7; }
    .btn-danger { background: var(--red-soft); color: #FCA5A5; border-color: rgba(239,68,68,0.3); }

    .content { padding: 22px 24px 48px; max-width: 1360px; width: 100%; margin: 0 auto; }

    .flash {
      padding: 10px 14px; border-radius: 9px; margin-bottom: 16px; font-size: 13px; font-weight: 500;
      background: var(--emerald-soft); border: 1px solid rgba(16,185,129,0.28); color: #6EE7B7;
    }
    .flash.err { background: var(--red-soft); border-color: rgba(239,68,68,0.28); color: #FCA5A5; }

    /* OpenPanel Metric Strip (Unified bordered card with dividers) */
    .op-metrics {
      display: grid; grid-template-columns: repeat(6, 1fr);
      background: var(--card); border: 1px solid var(--border); border-radius: 12px;
      overflow: hidden; margin-bottom: 18px;
    }
    .op-metric {
      padding: 16px 18px; border-right: 1px solid var(--border);
      transition: background 0.12s;
    }
    .op-metric:last-child { border-right: none; }
    .op-metric:hover { background: var(--card-hover); }
    .op-metric label { font-size: 11.5px; color: var(--muted); font-weight: 500; display: block; }
    .op-metric .num-row { display: flex; align-items: baseline; gap: 8px; margin-top: 6px; }
    .op-metric .num { font-size: 24px; font-weight: 700; letter-spacing: -0.5px; font-variant-numeric: tabular-nums; }
    .delta { font-size: 11px; font-weight: 600; padding: 1px 6px; border-radius: 999px; font-variant-numeric: tabular-nums; }
    .delta.up { background: var(--emerald-soft); color: #6EE7B7; }
    .delta.down { background: var(--red-soft); color: #FCA5A5; }
    .delta.flat { background: rgba(255,255,255,0.06); color: var(--muted); }

    /* Cards & OpenPanel Horizontal Bar Rows */
    .card {
      background: var(--card); border: 1px solid var(--border); border-radius: 12px;
      padding: 16px 18px; margin-bottom: 18px;
    }
    .card-head {
      display: flex; align-items: center; justify-content: space-between; gap: 10px;
      margin-bottom: 14px; flex-wrap: wrap;
    }
    .card-head h2 { margin: 0; font-size: 13.5px; font-weight: 600; color: var(--text); }
    .grid-2 { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 18px; }

    .bar-list { display: flex; flex-direction: column; gap: 6px; }
    .bar-row {
      position: relative; display: flex; align-items: center; justify-content: space-between;
      padding: 7px 10px; border-radius: 7px; overflow: hidden;
      background: rgba(255,255,255,0.02); font-size: 12.5px;
    }
    .bar-row .bg-fill {
      position: absolute; inset: 0 auto 0 0;
      background: rgba(59, 130, 246, 0.14); border-radius: 7px; pointer-events: none;
    }
    .bar-row .lbl { position: relative; z-index: 1; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; max-width: 74%; }
    .bar-row .val { position: relative; z-index: 1; font-weight: 600; font-variant-numeric: tabular-nums; color: var(--text); }

    /* SVG Area Chart */
    .chart-wrap { position: relative; width: 100%; height: 240px; }
    .chart-svg { width: 100%; height: 100%; display: block; overflow: visible; }
    .chart-tooltip {
      position: absolute; display: none; pointer-events: none; z-index: 20;
      background: #18181B; border: 1px solid var(--border-strong); border-radius: 8px;
      padding: 8px 11px; font-size: 12px; box-shadow: 0 10px 25px rgba(0,0,0,0.5);
      min-width: 145px;
    }

    /* Tables & Pills */
    .table-scroll { overflow-x: auto; }
    table { width: 100%; border-collapse: collapse; font-size: 12.5px; }
    th, td { padding: 9px 10px; text-align: left; border-bottom: 1px solid var(--border); vertical-align: middle; }
    th { font-size: 11px; text-transform: uppercase; letter-spacing: 0.05em; color: var(--subtle); font-weight: 600; }
    tr:hover td { background: rgba(255,255,255,0.02); }
    .pill {
      display: inline-flex; align-items: center; gap: 5px; font-size: 11px; font-weight: 600;
      padding: 2px 8px; border-radius: 999px; background: rgba(255,255,255,0.06); color: var(--muted);
      border: 1px solid var(--border);
    }
    .pill.ok { background: var(--emerald-soft); color: #6EE7B7; border-color: rgba(16,185,129,0.28); }
    .pill.err { background: var(--red-soft); color: #FCA5A5; border-color: rgba(239,68,68,0.28); }
    .pill.warn { background: var(--amber-soft); color: #FCD34D; border-color: rgba(245,158,11,0.28); }
    .mono { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: 11.5px; }
    .log-pre {
      background: #070709; border: 1px solid var(--border); border-radius: 9px;
      padding: 12px 14px; font-family: ui-monospace, Consolas, monospace; font-size: 11.5px;
      color: #D4D4D8; max-height: 380px; overflow: auto; white-space: pre-wrap; word-break: break-word;
    }

    /* Funnel Steps */
    .funnel-step {
      display: grid; grid-template-columns: 180px 1fr 120px; align-items: center; gap: 14px;
      padding: 12px 0; border-bottom: 1px solid var(--border);
    }
    .funnel-step:last-child { border-bottom: none; }
    .funnel-track { height: 28px; background: rgba(255,255,255,0.04); border-radius: 7px; overflow: hidden; }
    .funnel-bar {
      height: 100%; background: linear-gradient(90deg, #3B82F6, #60A5FA); border-radius: 7px;
      display: flex; align-items: center; padding-left: 10px; font-size: 11.5px; font-weight: 700; color: #fff;
      min-width: 36px;
    }

    @media (max-width: 1120px) {
      .op-metrics { grid-template-columns: repeat(3, 1fr); }
      .op-metric { border-bottom: 1px solid var(--border); }
    }
    @media (max-width: 860px) {
      .app-shell { flex-direction: column; }
      .rail { width: 100%; height: auto; position: static; border-right: none; border-bottom: 1px solid var(--border); }
      .rail-nav { flex-direction: row; flex-wrap: wrap; }
      .rail-group { display: none; }
      .grid-2 { grid-template-columns: 1fr; }
      .op-metrics { grid-template-columns: repeat(2, 1fr); }
      .funnel-step { grid-template-columns: 1fr; gap: 6px; }
    }
  </style>
</head>
<body>
<div class="app-shell">
  <!-- OpenPanel-Style Sidebar Rail -->
  <aside class="rail">
    <div class="rail-brand">
      <div class="op-logo">SM</div>
      <div>
        <b>KMC System Monitoring</b>
        <small>Level 1 &bull; <?= $isLocalhost ? 'XAMPP Dev' : 'Hostinger Live' ?></small>
      </div>
    </div>

    <nav class="rail-nav">
      <div class="rail-group">Product Analytics</div>
      <a class="rail-link <?= $activeTab === 'analytics' ? 'active' : '' ?>" href="<?= e(mon_url(['tab' => 'analytics'])) ?>">
        <svg viewBox="0 0 24 24"><path d="M3 3v18h18"/><path d="m19 9-5 5-4-4-3 3"/></svg>
        <span>Overview</span>
      </a>
      <a class="rail-link <?= $activeTab === 'live' ? 'active' : '' ?>" href="<?= e(mon_url(['tab' => 'live'])) ?>">
        <svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="3"/><path d="M16.2 7.8a6 6 0 0 1 0 8.4M7.8 16.2a6 6 0 0 1 0-8.4"/></svg>
        <span>Live Events</span>
        <span class="rail-count" id="railOnlineBadge"><?= $onlineNow ?></span>
      </a>
      <a class="rail-link <?= $activeTab === 'funnels' ? 'active' : '' ?>" href="<?= e(mon_url(['tab' => 'funnels'])) ?>">
        <svg viewBox="0 0 24 24"><path d="M3 4h18l-7 8v6l-4 2v-8L3 4z"/></svg>
        <span>Funnels</span>
      </a>
      <a class="rail-link <?= $activeTab === 'profiles' ? 'active' : '' ?>" href="<?= e(mon_url(['tab' => 'profiles'])) ?>">
        <svg viewBox="0 0 24 24"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
        <span>Per-User Lookup</span>
        <span class="rail-count"><?= count($userDirList) ?></span>
      </a>

      <div class="rail-group">System Monitoring</div>
      <a class="rail-link <?= $activeTab === 'apm' ? 'active' : '' ?>" href="<?= e(mon_url(['tab' => 'apm'])) ?>">
        <svg viewBox="0 0 24 24"><path d="M13 2L3 14h9l-1 8 10-12h-9l1-8z"/></svg>
        <span>Errors &amp; Speed</span>
        <?php if ($jsErrors24h > 0): ?><span class="rail-count alert"><?= $jsErrors24h ?></span><?php endif; ?>
      </a>
      <a class="rail-link <?= $activeTab === 'logs' ? 'active' : '' ?>" href="<?= e(mon_url(['tab' => 'logs'])) ?>">
        <svg viewBox="0 0 24 24"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6M16 13H8M16 17H8M10 9H8"/></svg>
        <span>Per-App Logs</span>
        <span class="rail-count"><?= count($unifiedLogs) ?></span>
      </a>
      <a class="rail-link <?= $activeTab === 'health' ? 'active' : '' ?>" href="<?= e(mon_url(['tab' => 'health'])) ?>">
        <svg viewBox="0 0 24 24"><path d="M22 12h-4l-3 9L9 3l-3 9H2"/></svg>
        <span>System Health</span>
        <span class="rail-count"><?= $healthScore ?>%</span>
      </a>
      <a class="rail-link <?= $activeTab === 'security' ? 'active' : '' ?>" href="<?= e(mon_url(['tab' => 'security'])) ?>">
        <svg viewBox="0 0 24 24"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
        <span>Security &amp; Locks</span>
        <?php if ($activeLockouts > 0): ?><span class="rail-count alert"><?= $activeLockouts ?></span><?php endif; ?>
      </a>
      <a class="rail-link <?= $activeTab === 'maintenance' ? 'active' : '' ?>" href="<?= e(mon_url(['tab' => 'maintenance'])) ?>">
        <svg viewBox="0 0 24 24"><path d="M14.7 6.3a1 1 0 0 0 0 1.4l1.6 1.6a1 1 0 0 0 1.4 0l3.77-3.77a6 6 0 0 1-7.94 7.94l-6.91 6.91a2.12 2.12 0 0 1-3-3l6.91-6.91a6 6 0 0 1 7.94-7.94l-3.76 3.76z"/></svg>
        <span>Maintenance</span>
      </a>

      <div class="rail-group">Integrations</div>
      <a class="rail-link <?= $activeTab === 'openpanel' ? 'active' : '' ?>" href="<?= e(mon_url(['tab' => 'openpanel'])) ?>">
        <svg viewBox="0 0 24 24"><path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"/></svg>
        <span>OpenPanel Bridge</span>
        <span class="rail-count"><?= $openPanelCfg['enabled'] ? 'ON' : 'LOCAL' ?></span>
      </a>
    </nav>

    <div class="rail-foot">
      <div style="font-size:11.5px;color:var(--subtle);padding:0 4px;">
        Signed in as <b style="color:var(--text);"><?= e($u['name'] ?? $u['email']) ?></b>
      </div>
      <a class="back-btn" href="portal_select.php">&larr; Portal Hub</a>
    </div>
  </aside>

  <!-- Main Workspace -->
  <div class="main">
    <header class="header">
      <div class="header-left">
        <h1><?= [
          'analytics' => 'Analytics Overview', 'live' => 'Live Event Stream', 'funnels' => 'Conversion Funnels',
          'profiles' => 'User Profiles', 'apm' => 'Errors & Speed (APM)', 'logs' => 'Per-App Action Logs',
          'health' => 'System Health & Uptime', 'security' => 'Security & Rate Limits',
          'maintenance' => 'Maintenance & Error Logs', 'openpanel' => 'OpenPanel Integration',
        ][$activeTab] ?></h1>
        <span class="live-pill" id="headerOnlinePill"><span class="live-dot"></span> <span id="headerOnlineNum"><?= $onlineNow ?></span> online</span>
      </div>

      <div class="controls">
        <form method="get" style="display:flex;gap:8px;align-items:center;">
          <input type="hidden" name="tab" value="<?= e($activeTab) ?>">
          <input type="hidden" name="range" value="<?= e($range) ?>">
          <select name="app" onchange="this.form.submit()">
            <option value="all" <?= $scopeApp === 'all' ? 'selected' : '' ?>>All Applications</option>
            <?php foreach ($appMeta as $k => $m): ?>
              <option value="<?= e($k) ?>" <?= $scopeApp === $k ? 'selected' : '' ?>><?= e($m['label']) ?></option>
            <?php endforeach; ?>
          </select>
        </form>

        <div class="seg">
          <?php foreach (['24h', '7d', '14d', '30d', '90d'] as $r): ?>
            <a class="<?= $range === $r ? 'active' : '' ?>" href="<?= e(mon_url(['range' => $r])) ?>"><?= $r ?></a>
          <?php endforeach; ?>
        </div>

        <a class="btn" href="?export=diagnostics_json">Diagnostics JSON</a>
      </div>
    </header>

    <div class="content">
      <?php if ($flashMsg !== ''): ?>
        <div class="flash <?= $flashType === 'err' ? 'err' : '' ?>"><?= e($flashMsg) ?></div>
      <?php endif; ?>

      <?php if (!empty($systemAlerts)): ?>
        <div style="display:flex;flex-direction:column;gap:8px;margin-bottom:16px;">
          <?php foreach ($systemAlerts as $al): ?>
            <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;padding:9px 14px;border-radius:9px;font-size:12.5px;font-weight:500;background:<?= $al['level']==='err'?'var(--red-soft)':'var(--amber-soft)' ?>;border:1px solid <?= $al['level']==='err'?'rgba(239,68,68,0.3)':'rgba(245,158,11,0.3)' ?>;color:<?= $al['level']==='err'?'#FCA5A5':'#FCD34D' ?>;">
              <span><?= $al['level']==='err'?'CRITICAL':'ALERT' ?> &mdash; <?= e($al['msg']) ?></span>
              <a class="btn" style="padding:3px 9px;font-size:11.5px;" href="<?= e(mon_url(['tab' => $al['tab']])) ?>">Inspect &rarr;</a>
            </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>

      <?php if ($activeTab === 'analytics'): ?>
        <!-- OpenPanel Metric Strip -->
        <section class="op-metrics">
          <div class="op-metric">
            <label>Unique Visitors</label>
            <div class="num-row"><span class="num"><?= number_format($curKpi['visitors']) ?></span><span class="delta <?= $dVis['cls'] ?>"><?= $dVis['text'] ?></span></div>
          </div>
          <div class="op-metric">
            <label>Total Page Views</label>
            <div class="num-row"><span class="num"><?= number_format($curKpi['pageviews']) ?></span><span class="delta <?= $dPv['cls'] ?>"><?= $dPv['text'] ?></span></div>
          </div>
          <div class="op-metric">
            <label>Views / Session</label>
            <div class="num-row"><span class="num"><?= $curKpi['views_per_session'] ?></span></div>
          </div>
          <div class="op-metric">
            <label>Feature / CTA Clicks</label>
            <div class="num-row"><span class="num"><?= number_format($curKpi['clicks']) ?></span><span class="delta <?= $dClk['cls'] ?>"><?= $dClk['text'] ?></span></div>
          </div>
          <div class="op-metric">
            <label>Form Conversions</label>
            <div class="num-row"><span class="num"><?= number_format($curKpi['conversions']) ?></span><span class="delta <?= $dCnv['cls'] ?>"><?= $dCnv['text'] ?></span></div>
          </div>
          <div class="op-metric">
            <label>Bounce Rate</label>
            <div class="num-row"><span class="num"><?= $curKpi['bounce_pct'] ?>%</span></div>
          </div>
        </section>

        <!-- OpenPanel Smooth SVG Area Chart -->
        <div class="card">
          <div class="card-head">
            <h2>Visitors &amp; Page Views (<?= e(strtoupper($range)) ?>)</h2>
            <div style="display:flex;gap:12px;font-size:12px;color:var(--muted);">
              <span><span style="display:inline-block;width:8px;height:8px;border-radius:50%;background:#3B82F6;margin-right:5px;"></span>Page Views</span>
              <span><span style="display:inline-block;width:8px;height:8px;border-radius:50%;background:#10B981;margin-right:5px;"></span>Unique Visitors</span>
            </div>
          </div>
          <div class="chart-wrap" id="opChartWrap">
            <svg class="chart-svg" id="opAreaChart"></svg>
            <div class="chart-tooltip" id="opTooltip"></div>
          </div>
        </div>

        <!-- OpenPanel 2x2 Breakdown Grid -->
        <div class="grid-2">
          <div class="card">
            <div class="card-head"><h2>Top Pages</h2><span class="pill">Views</span></div>
            <div class="bar-list">
              <?php if (empty($topPages)): ?>
                <div style="color:var(--subtle);padding:16px 0;text-align:center;">No page views recorded in this range yet.</div>
              <?php else: $maxP = max(1, (int)$topPages[0]['hits']); foreach ($topPages as $p): $pct = (int)round(((int)$p['hits'] / $maxP) * 100); ?>
                <div class="bar-row">
                  <div class="bg-fill" style="width:<?= $pct ?>%;"></div>
                  <span class="lbl mono" title="<?= e($p['page_path']) ?>"><?= e($p['page_path']) ?></span>
                  <span class="val"><?= number_format((int)$p['hits']) ?></span>
                </div>
              <?php endforeach; endif; ?>
            </div>
          </div>

          <div class="card">
            <div class="card-head"><h2>Referrers &amp; Sources</h2><span class="pill">Visitors</span></div>
            <div class="bar-list">
              <?php if (empty($topReferrers)): ?>
                <div style="color:var(--subtle);padding:16px 0;text-align:center;">No referrer data yet.</div>
              <?php else: $maxR = max(1, (int)$topReferrers[0]['uniq']); foreach ($topReferrers as $r): $pct = (int)round(((int)$r['uniq'] / $maxR) * 100); ?>
                <div class="bar-row">
                  <div class="bg-fill" style="width:<?= $pct ?>%;background:rgba(16,185,129,0.14);"></div>
                  <span class="lbl"><?= e($r['ref_host']) ?></span>
                  <span class="val"><?= number_format((int)$r['uniq']) ?></span>
                </div>
              <?php endforeach; endif; ?>
            </div>
          </div>

          <div class="card">
            <div class="card-head"><h2>Top Events &amp; Feature Clicks</h2><span class="pill">Count</span></div>
            <div class="bar-list">
              <?php if (empty($topEvents)): ?>
                <div style="color:var(--subtle);padding:16px 0;text-align:center;">No button or feature events recorded yet.</div>
              <?php else: $maxE = max(1, (int)$topEvents[0]['hits']); foreach ($topEvents as $ev): $pct = (int)round(((int)$ev['hits'] / $maxE) * 100); ?>
                <div class="bar-row">
                  <div class="bg-fill" style="width:<?= $pct ?>%;background:rgba(168,85,247,0.16);"></div>
                  <span class="lbl"><span class="pill" style="margin-right:6px;"><?= e($ev['event_name']) ?></span><?= e($ev['lbl']) ?></span>
                  <span class="val"><?= number_format((int)$ev['hits']) ?></span>
                </div>
              <?php endforeach; endif; ?>
            </div>
          </div>

          <div class="card">
            <div class="card-head">
              <h2>Devices, Browsers &amp; Apps</h2>
              <div class="seg" id="bdSwitch">
                <a href="#" class="active" onclick="event.preventDefault();switchBd('dev',this);">Devices</a>
                <a href="#" onclick="event.preventDefault();switchBd('br',this);">Browsers</a>
                <a href="#" onclick="event.preventDefault();switchBd('apps',this);">Apps</a>
              </div>
            </div>
            <div id="bd-dev" class="bar-list">
              <?php if (empty($byDevice)): ?><div style="color:var(--subtle);padding:16px 0;text-align:center;">No device data yet.</div><?php else: $mD = max(1,(int)$byDevice[0]['hits']); foreach ($byDevice as $d): ?>
                <div class="bar-row"><div class="bg-fill" style="width:<?= (int)round(((int)$d['hits']/$mD)*100) ?>%;"></div><span class="lbl"><?= e($d['name']) ?></span><span class="val"><?= number_format((int)$d['hits']) ?></span></div>
              <?php endforeach; endif; ?>
            </div>
            <div id="bd-br" class="bar-list" style="display:none;">
              <?php if (empty($byBrowser)): ?><div style="color:var(--subtle);padding:16px 0;text-align:center;">No browser data yet.</div><?php else: $mB = max(1,(int)$byBrowser[0]['hits']); foreach ($byBrowser as $b): ?>
                <div class="bar-row"><div class="bg-fill" style="width:<?= (int)round(((int)$b['hits']/$mB)*100) ?>%;"></div><span class="lbl"><?= e($b['name']) ?></span><span class="val"><?= number_format((int)$b['hits']) ?></span></div>
              <?php endforeach; endif; ?>
            </div>
            <div id="bd-apps" class="bar-list" style="display:none;">
              <?php if (empty($byApp)): ?><div style="color:var(--subtle);padding:16px 0;text-align:center;">No app data yet.</div><?php else: $mA = max(1,(int)$byApp[0]['hits']); foreach ($byApp as $a): ?>
                <div class="bar-row"><div class="bg-fill" style="width:<?= (int)round(((int)$a['hits']/$mA)*100) ?>%;"></div><span class="lbl"><?= e($appMeta[$a['name']]['label'] ?? $a['name']) ?></span><span class="val"><?= number_format((int)$a['hits']) ?></span></div>
              <?php endforeach; endif; ?>
            </div>
          </div>
        </div>

      <?php elseif ($activeTab === 'live'): ?>
        <div class="card">
          <div class="card-head">
            <h2>Real-Time Event Stream <span style="color:var(--subtle);font-weight:400;margin-left:6px;" id="liveUpdatedAt">Auto-refreshes every 15s</span></h2>
            <button class="btn" type="button" onclick="refreshLiveEvents()">Refresh Now</button>
          </div>
          <div class="table-scroll">
            <table>
              <thead><tr><th>Time</th><th>Event</th><th>App</th><th>Path / Feature</th><th>Profile</th><th>Device / Browser</th><th>IP</th></tr></thead>
              <tbody id="liveEventsBody">
                <?php if (empty($liveEvents)): ?>
                  <tr><td colspan="7" style="text-align:center;color:var(--subtle);padding:26px;">Waiting for live events...</td></tr>
                <?php else: foreach ($liveEvents as $ev): $am = $appMeta[$ev['app_key']] ?? ['label' => $ev['app_key'], 'color' => '#A1A1AA']; ?>
                  <tr>
                    <td class="mono" style="color:var(--muted);white-space:nowrap;"><?= e($ev['created_at']) ?></td>
                    <td><span class="pill"><?= e($ev['event_name']) ?></span></td>
                    <td><span class="pill" style="color:<?= e($am['color']) ?>;border-color:<?= e($am['color']) ?>44;"><?= e($am['label']) ?></span></td>
                    <td class="mono" style="max-width:320px;overflow:hidden;text-overflow:ellipsis;"><?= e(($ev['element_label'] ? $ev['element_label'] . ' — ' : '') . $ev['page_path']) ?></td>
                    <td><b><?= e($ev['user_name'] ?: ('Visitor #' . substr((string)$ev['session_hash'], 0, 6))) ?></b></td>
                    <td style="color:var(--muted);"><?= e($ev['device_type'] . ' · ' . $ev['browser']) ?></td>
                    <td class="mono" style="color:var(--subtle);"><?= e($ev['ip_address'] ?: '-') ?></td>
                  </tr>
                <?php endforeach; endif; ?>
              </tbody>
            </table>
          </div>
        </div>

      <?php elseif ($activeTab === 'funnels'): ?>
        <div class="card">
          <div class="card-head"><h2>Website Lead Conversion Funnel (<?= e(strtoupper($range)) ?>)</h2><span class="pill">Drop-off Analysis</span></div>
          <?php
            $w1 = max(0, $webFunnel['visits']); $wBase = max(1, $w1);
            $w2 = $webFunnel['engaged']; $w3 = $webFunnel['submitted'];
            $p2 = (int)round(($w2 / $wBase) * 100); $p3 = (int)round(($w3 / $wBase) * 100);
          ?>
          <div class="funnel-step">
            <div><b>1. Website Visit</b><br><small style="color:var(--subtle);">Landing / Homepage</small></div>
            <div class="funnel-track"><div class="funnel-bar" style="width:100%;">100%</div></div>
            <div style="text-align:right;"><b><?= number_format($w1) ?></b> <small style="color:var(--subtle);">sessions</small></div>
          </div>
          <div class="funnel-step">
            <div><b>2. CTA / Feature Click</b><br><small style="color:var(--subtle);">Drop-off: <?= max(0, 100 - $p2) ?>%</small></div>
            <div class="funnel-track"><div class="funnel-bar" style="width:<?= max(6, min(100, $p2)) ?>%;background:linear-gradient(90deg,#6366F1,#818CF8);"><?= $p2 ?>%</div></div>
            <div style="text-align:right;"><b><?= number_format($w2) ?></b> <small style="color:var(--subtle);">sessions</small></div>
          </div>
          <div class="funnel-step">
            <div><b>3. Form / Inquiry Submit</b><br><small style="color:var(--subtle);">Overall Conv: <?= $p3 ?>%</small></div>
            <div class="funnel-track"><div class="funnel-bar" style="width:<?= max(6, min(100, $p3)) ?>%;background:linear-gradient(90deg,#10B981,#34D399);"><?= $p3 ?>%</div></div>
            <div style="text-align:right;"><b><?= number_format($w3) ?></b> <small style="color:var(--subtle);">sessions</small></div>
          </div>
        </div>

        <div class="card">
          <div class="card-head"><h2>Portal Hub Adoption Funnel (<?= e(strtoupper($range)) ?>)</h2><span class="pill">Internal Apps</span></div>
          <?php
            $h1 = max(0, $portalFunnel['hub_visits']); $hBase = max(1, $h1);
            $h2 = $portalFunnel['app_clicks']; $h3 = $portalFunnel['actions'];
            $hp2 = (int)round(($h2 / $hBase) * 100); $hp3 = (int)round(($h3 / $hBase) * 100);
          ?>
          <div class="funnel-step">
            <div><b>1. Portal Hub Visit</b><br><small style="color:var(--subtle);">Signed-in session</small></div>
            <div class="funnel-track"><div class="funnel-bar" style="width:100%;">100%</div></div>
            <div style="text-align:right;"><b><?= number_format($h1) ?></b> <small style="color:var(--subtle);">sessions</small></div>
          </div>
          <div class="funnel-step">
            <div><b>2. Module Navigation Click</b><br><small style="color:var(--subtle);">Drop-off: <?= max(0, 100 - $hp2) ?>%</small></div>
            <div class="funnel-track"><div class="funnel-bar" style="width:<?= max(6, min(100, $hp2)) ?>%;background:linear-gradient(90deg,#F59E0B,#FBBF24);"><?= $hp2 ?>%</div></div>
            <div style="text-align:right;"><b><?= number_format($h2) ?></b> <small style="color:var(--subtle);">sessions</small></div>
          </div>
          <div class="funnel-step">
            <div><b>3. Active App Usage</b><br><small style="color:var(--subtle);">HRIS / Ops / Inv</small></div>
            <div class="funnel-track"><div class="funnel-bar" style="width:<?= max(6, min(100, $hp3)) ?>%;background:linear-gradient(90deg,#10B981,#34D399);"><?= $hp3 ?>%</div></div>
            <div style="text-align:right;"><b><?= number_format($h3) ?></b> <small style="color:var(--subtle);">sessions</small></div>
          </div>
        </div>

      <?php elseif ($activeTab === 'profiles'): ?>
        <?php if ($selectedUser !== ''): ?>
          <!-- Per-User Incident & Support Investigation View -->
          <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;margin-bottom:16px;">
            <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
              <a class="btn" href="<?= e(mon_url(['tab' => 'profiles'])) ?>">&larr; All Users</a>
              <h2 style="margin:0;font-size:17px;">User Timeline: <span style="color:#60A5FA;"><?= e($selectedUser) ?></span></h2>
            </div>
            <a class="btn btn-primary" href="?tab=profiles&amp;user=<?= urlencode($selectedUser) ?>&amp;export=user_csv">Export User Timeline CSV</a>
          </div>

          <section class="op-metrics" style="grid-template-columns:repeat(5,1fr);">
            <div class="op-metric"><label>Total Recorded Events</label><div class="num-row"><span class="num"><?= number_format($userStats['total']) ?></span></div></div>
            <div class="op-metric"><label>Audit Actions</label><div class="num-row"><span class="num"><?= number_format($userStats['audit']) ?></span></div></div>
            <div class="op-metric"><label>JS Errors Hit</label><div class="num-row"><span class="num" style="color:<?= $userStats['errors'] > 0 ? '#F87171' : '#10B981' ?>;"><?= number_format($userStats['errors']) ?></span></div></div>
            <div class="op-metric"><label>Last Seen</label><div class="num-row"><span class="num mono" style="font-size:13px;"><?= e($userStats['last_seen']) ?></span></div></div>
            <div class="op-metric"><label>Last IP / Device</label><div class="num-row"><span class="num mono" style="font-size:12px;"><?= e($userStats['last_ip']) ?></span></div><div style="font-size:11px;color:var(--subtle);margin-top:2px;"><?= e($userStats['last_device']) ?></div></div>
          </section>

          <div class="card">
            <div class="card-head">
              <h2>Full Activity &amp; Error Timeline</h2>
              <div class="seg">
                <?php foreach (['all' => 'All (' . $userStats['total'] . ')', 'audit' => 'Audit (' . $userStats['audit'] . ')', 'errors' => 'Errors (' . $userStats['errors'] . ')', 'telemetry' => 'Pages & Clicks (' . $userStats['telemetry'] . ')'] as $fk => $fl): ?>
                  <a class="<?= $userTypeFlt === $fk ? 'active' : '' ?>" href="?tab=profiles&amp;range=<?= e($range) ?>&amp;app=<?= e($scopeApp) ?>&amp;user=<?= urlencode($selectedUser) ?>&amp;utype=<?= e($fk) ?>"><?= e($fl) ?></a>
                <?php endforeach; ?>
              </div>
            </div>
            <div class="table-scroll">
              <table>
                <thead><tr><th>Timestamp</th><th>Type</th><th>App</th><th>Action / Event</th><th>Details</th><th>IP / Device</th></tr></thead>
                <tbody>
                  <?php
                    $shownTl = array_values(array_filter($userTimeline, fn($r) => $userTypeFlt === 'all' || $r['kind'] === $userTypeFlt));
                    if (empty($shownTl)):
                  ?>
                    <tr><td colspan="6" style="text-align:center;color:var(--subtle);padding:26px;">No matching events recorded for this user yet.</td></tr>
                  <?php else: foreach (array_slice($shownTl, 0, 200) as $tl):
                    $am = $appMeta[$tl['app']] ?? ['label' => $tl['app'], 'color' => '#A1A1AA'];
                    $kCls = $tl['kind'] === 'errors' ? 'err' : ($tl['kind'] === 'audit' ? 'ok' : '');
                  ?>
                    <tr>
                      <td class="mono" style="color:var(--muted);white-space:nowrap;"><?= e($tl['ts']) ?></td>
                      <td><span class="pill <?= $kCls ?>"><?= e(strtoupper($tl['kind'])) ?></span></td>
                      <td><span class="pill" style="color:<?= e($am['color']) ?>;border-color:<?= e($am['color']) ?>44;"><?= e($am['label']) ?></span></td>
                      <td style="font-weight:600;<?= $tl['kind']==='errors'?'color:#FCA5A5;':'' ?>"><?= e($tl['event']) ?></td>
                      <td style="color:var(--muted);max-width:340px;word-break:break-word;"><?= e($tl['details']) ?></td>
                      <td class="mono" style="color:var(--subtle);font-size:11px;"><?= e($tl['ip']) ?><br><?= e($tl['device']) ?></td>
                    </tr>
                  <?php endforeach; endif; ?>
                </tbody>
              </table>
            </div>
          </div>

        <?php else: ?>
          <!-- Searchable Per-User Directory -->
          <div class="card">
            <div class="card-head">
              <h2>Per-User Activity &amp; Incident Lookup</h2>
              <span class="pill"><?= count($userDirList) ?> users across all apps</span>
            </div>
            <form method="get" style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:14px;">
              <input type="hidden" name="tab" value="profiles">
              <input type="hidden" name="range" value="<?= e($range) ?>">
              <input type="hidden" name="app" value="<?= e($scopeApp) ?>">
              <input class="input" type="text" name="uq" value="<?= e($userSearchQ) ?>" placeholder="Search user by name, email, username, or role (e.g. when someone reports an issue)..." style="flex:1;min-width:260px;">
              <button class="btn btn-primary" type="submit">Search User</button>
              <?php if ($userSearchQ !== ''): ?><a class="btn" href="<?= e(mon_url(['tab' => 'profiles'])) ?>">Reset</a><?php endif; ?>
            </form>
            <div class="table-scroll">
              <table>
                <thead><tr><th>User</th><th>Role / System</th><th>Apps Used</th><th>Audit Actions</th><th>Page/Click Events</th><th>JS Errors</th><th>Last Seen</th><th>Action</th></tr></thead>
                <tbody>
                  <?php if (empty($userDirList)): ?>
                    <tr><td colspan="8" style="text-align:center;color:var(--subtle);padding:26px;">No matching users found.</td></tr>
                  <?php else: foreach (array_slice($userDirList, 0, 80) as $ur): ?>
                    <tr>
                      <td>
                        <b><?= e($ur['name']) ?></b>
                        <?php if ($ur['identifier'] !== $ur['name']): ?><br><small class="mono" style="color:var(--subtle);"><?= e($ur['identifier']) ?></small><?php endif; ?>
                      </td>
                      <td><span class="pill"><?= e($ur['role']) ?></span> <small style="color:var(--subtle);"><?= e($ur['source']) ?></small></td>
                      <td>
                        <?php foreach (array_keys($ur['apps']) as $ak): $am = $appMeta[$ak] ?? ['label' => $ak, 'color' => '#A1A1AA']; ?>
                          <span class="pill" style="color:<?= e($am['color']) ?>;margin-right:3px;"><?= e($am['label']) ?></span>
                        <?php endforeach; if (empty($ur['apps'])) echo '<span style="color:var(--subtle);">—</span>'; ?>
                      </td>
                      <td><b><?= number_format($ur['audit_cnt']) ?></b></td>
                      <td><?= number_format($ur['event_cnt']) ?></td>
                      <td><?php if ($ur['error_cnt'] > 0): ?><span class="pill err"><?= $ur['error_cnt'] ?> err</span><?php else: ?><span style="color:var(--subtle);">0</span><?php endif; ?></td>
                      <td class="mono" style="color:var(--muted);"><?= e($ur['last_seen'] ?: '—') ?></td>
                      <td><a class="btn" href="?tab=profiles&amp;range=<?= e($range) ?>&amp;app=<?= e($scopeApp) ?>&amp;user=<?= urlencode($ur['name']) ?>">Inspect &rarr;</a></td>
                    </tr>
                  <?php endforeach; endif; ?>
                </tbody>
              </table>
            </div>
          </div>
        <?php endif; ?>

      <?php elseif ($activeTab === 'apm'): ?>
        <section class="op-metrics" style="grid-template-columns:repeat(4,1fr);">
          <div class="op-metric">
            <label>Avg Page Load</label>
            <div class="num-row"><span class="num" style="color:<?= $perfSummary['avg_load'] > 2500 ? '#F87171' : ($perfSummary['avg_load'] > 1200 ? '#F59E0B' : '#10B981') ?>;"><?= $perfSummary['avg_load'] > 0 ? number_format($perfSummary['avg_load']) . ' ms' : '—' ?></span></div>
          </div>
          <div class="op-metric">
            <label>Avg Server TTFB</label>
            <div class="num-row"><span class="num"><?= $perfSummary['avg_ttfb'] > 0 ? number_format($perfSummary['avg_ttfb']) . ' ms' : '—' ?></span></div>
          </div>
          <div class="op-metric">
            <label>Slow Loads (&ge;2.5s)</label>
            <div class="num-row"><span class="num" style="color:<?= $perfSummary['slow_count'] > 0 ? '#F59E0B' : '#10B981' ?>;"><?= number_format($perfSummary['slow_count']) ?></span></div>
          </div>
          <div class="op-metric">
            <label>JS Errors (24h)</label>
            <div class="num-row"><span class="num" style="color:<?= $jsErrors24h > 0 ? '#F87171' : '#10B981' ?>;"><?= number_format($jsErrors24h) ?></span></div>
          </div>
        </section>

        <div class="card">
          <div class="card-head">
            <h2>Real-User Page Load Performance (Slowest First)</h2>
            <span class="pill"><?= number_format($perfSummary['samples']) ?> samples</span>
          </div>
          <div class="table-scroll">
            <table>
              <thead><tr><th>Page Path</th><th>App</th><th>Avg Load</th><th>Avg TTFB</th><th>Peak Load</th><th>Samples</th><th>Rating</th></tr></thead>
              <tbody>
                <?php if (empty($perfByPage)): ?>
                  <tr><td colspan="7" style="text-align:center;color:var(--subtle);padding:24px;">No performance samples yet. Browse KMC Website or Portal Hub to record real load times.</td></tr>
                <?php else: foreach ($perfByPage as $pp):
                  $rateCls = $pp['avg_load'] < 1000 ? 'ok' : ($pp['avg_load'] < 2500 ? 'warn' : 'err');
                  $rateLbl = $pp['avg_load'] < 1000 ? 'Fast' : ($pp['avg_load'] < 2500 ? 'Moderate' : 'Slow');
                ?>
                  <tr>
                    <td class="mono"><?= e($pp['path']) ?></td>
                    <td><?= e($appMeta[$pp['app']]['label'] ?? $pp['app']) ?></td>
                    <td class="mono"><b><?= number_format($pp['avg_load']) ?> ms</b></td>
                    <td class="mono" style="color:var(--muted);"><?= number_format($pp['avg_ttfb']) ?> ms</td>
                    <td class="mono" style="color:var(--muted);"><?= number_format($pp['max_load']) ?> ms</td>
                    <td><?= number_format($pp['samples']) ?></td>
                    <td><span class="pill <?= $rateCls ?>"><?= $rateLbl ?></span></td>
                  </tr>
                <?php endforeach; endif; ?>
              </tbody>
            </table>
          </div>
        </div>

        <div class="card">
          <div class="card-head">
            <h2>Client-Side JavaScript Error Tracker (Sentry-Style)</h2>
            <span class="pill <?= count($jsErrorsList) > 0 ? 'err' : 'ok' ?>"><?= count($jsErrorsList) ?> error(s) in <?= e($range) ?></span>
          </div>
          <div class="table-scroll">
            <table>
              <thead><tr><th>Time</th><th>Error Message</th><th>App / Page</th><th>User</th><th>Device / Browser</th></tr></thead>
              <tbody>
                <?php if (empty($jsErrorsList)): ?>
                  <tr><td colspan="5" style="text-align:center;color:var(--subtle);padding:24px;">Zero uncaught JavaScript crashes recorded in this period.</td></tr>
                <?php else: foreach ($jsErrorsList as $je): ?>
                  <tr>
                    <td class="mono" style="color:var(--muted);white-space:nowrap;"><?= e($je['created_at']) ?></td>
                    <td style="color:#FCA5A5;font-weight:600;max-width:340px;word-break:break-word;"><?= e($je['message']) ?></td>
                    <td class="mono" style="font-size:11.5px;"><?= e(($appMeta[$je['app_key']]['label'] ?? $je['app_key']) . ' · ' . $je['page_path']) ?></td>
                    <td><?= e($je['user_name'] ?: 'Visitor') ?></td>
                    <td style="color:var(--muted);"><?= e($je['device_type'] . ' · ' . $je['browser']) ?></td>
                  </tr>
                <?php endforeach; endif; ?>
              </tbody>
            </table>
          </div>
        </div>

      <?php elseif ($activeTab === 'logs'): ?>
        <div class="card">
          <div class="card-head">
            <h2>Unified Per-Application Action &amp; Audit Logs</h2>
            <a class="btn btn-primary" href="?export=logs_csv&amp;app=<?= urlencode($scopeApp) ?>&amp;q=<?= urlencode($filterQ) ?>">Export CSV</a>
          </div>
          <form method="get" style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:14px;">
            <input type="hidden" name="tab" value="logs">
            <input type="hidden" name="range" value="<?= e($range) ?>">
            <select name="app">
              <option value="all" <?= $scopeApp === 'all' ? 'selected' : '' ?>>All Applications (<?= count($unifiedLogs) ?>)</option>
              <?php foreach ($appMeta as $k => $m): ?>
                <option value="<?= e($k) ?>" <?= $scopeApp === $k ? 'selected' : '' ?>><?= e($m['label']) ?> (<?= $appLogCounts[$k] ?? 0 ?>)</option>
              <?php endforeach; ?>
            </select>
            <input class="input" type="text" name="q" value="<?= e($filterQ) ?>" placeholder="Search actor, action, IP, details..." style="flex:1;min-width:220px;">
            <select name="limit">
              <?php foreach ([50, 150, 300, 500] as $lim): ?><option value="<?= $lim ?>" <?= $logLimit === $lim ? 'selected' : '' ?>>Show <?= $lim ?></option><?php endforeach; ?>
            </select>
            <button class="btn btn-primary" type="submit">Filter</button>
          </form>
          <div class="table-scroll">
            <table>
              <thead><tr><th>Timestamp</th><th>App</th><th>User / Actor</th><th>Action</th><th>Details</th><th>IP</th></tr></thead>
              <tbody>
                <?php $shown = array_slice($filteredLogs, 0, $logLimit); if (empty($shown)): ?>
                  <tr><td colspan="6" style="text-align:center;color:var(--subtle);padding:26px;">No matching audit logs found.</td></tr>
                <?php else: foreach ($shown as $lg): $am = $appMeta[$lg['app']] ?? ['label' => $lg['app'], 'color' => '#A1A1AA']; ?>
                  <tr>
                    <td class="mono" style="color:var(--muted);white-space:nowrap;"><?= e($lg['ts']) ?></td>
                    <td><span class="pill" style="color:<?= e($am['color']) ?>;border-color:<?= e($am['color']) ?>44;"><?= e($am['label']) ?></span></td>
                    <td><a href="?tab=profiles&amp;range=<?= e($range) ?>&amp;app=<?= e($scopeApp) ?>&amp;user=<?= urlencode($lg['actor']) ?>" style="color:#93C5FD;text-decoration:none;font-weight:700;" title="Inspect this user's full timeline"><?= e($lg['actor']) ?></a></td>
                    <td><?= e($lg['action']) ?></td>
                    <td style="color:var(--muted);max-width:340px;word-break:break-word;"><?= e($lg['details']) ?></td>
                    <td class="mono" style="color:var(--subtle);"><?= e($lg['ip']) ?></td>
                  </tr>
                <?php endforeach; endif; ?>
              </tbody>
            </table>
          </div>
        </div>

      <?php elseif ($activeTab === 'health'): ?>
        <section class="op-metrics" style="grid-template-columns:repeat(4,1fr);">
          <div class="op-metric"><label>System Health Score</label><div class="num-row"><span class="num" style="color:<?= $healthScore>=80?'#10B981':'#F59E0B' ?>;"><?= $healthScore ?>%</span></div></div>
          <div class="op-metric"><label>Databases Online</label><div class="num-row"><span class="num"><?= $healthyDbs ?>/<?= count($dbProbes) ?></span></div></div>
          <div class="op-metric"><label>Disk Used</label><div class="num-row"><span class="num"><?= $diskUsedPct ?>%</span></div></div>
          <div class="op-metric"><label>PHP Runtime</label><div class="num-row"><span class="num" style="font-size:20px;"><?= e(PHP_VERSION) ?></span></div></div>
        </section>

        <div class="grid-2">
          <div class="card">
            <div class="card-head"><h2>Database Connections &amp; Latency</h2><span class="pill ok"><?= $healthyDbs ?>/<?= count($dbProbes) ?> Online</span></div>
            <div class="table-scroll">
              <table>
                <thead><tr><th>Database</th><th>Status</th><th>Latency</th><th>Tables / Rows</th><th>Size</th></tr></thead>
                <tbody>
                  <?php foreach ($dbProbes as $db): ?>
                    <tr>
                      <td><b><?= e($db['label']) ?></b><br><small class="mono" style="color:var(--subtle);"><?= e($db['db_name']) ?></small></td>
                      <td><span class="pill <?= $db['ok'] ? 'ok' : 'err' ?>"><?= $db['ok'] ? 'Online' : 'Offline' ?></span></td>
                      <td class="mono"><?= $db['ms'] ?> ms</td>
                      <td><?= number_format($db['tables']) ?> <small style="color:var(--subtle);">(<?= number_format($db['rows']) ?>)</small></td>
                      <td class="mono"><?= $db['mb'] ?> MB</td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          </div>

          <div class="card">
            <div class="card-head"><h2>Runtime &amp; Security Checks</h2><span class="pill"><?= $memUsedMb ?> MB / <?= e($memLimit) ?></span></div>
            <div class="table-scroll">
              <table>
                <thead><tr><th>Check</th><th>Status</th><th>Details</th></tr></thead>
                <tbody>
                  <?php foreach ($securityChecks as $sc): ?>
                    <tr>
                      <td><b><?= e($sc['label']) ?></b></td>
                      <td><span class="pill <?= $sc['ok'] ? 'ok' : 'warn' ?>"><?= $sc['ok'] ? 'PASS' : 'REVIEW' ?></span></td>
                      <td class="mono" style="color:var(--muted);"><?= e($sc['detail']) ?></td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          </div>
        </div>

        <div class="card">
          <div class="card-head">
            <h2>Live Application Endpoint Uptime Probe (10 Apps)</h2>
            <div style="display:flex;align-items:center;gap:10px;">
              <span class="pill" id="probeCheckedAt">Click to run live HTTP check</span>
              <button class="btn btn-primary" type="button" id="runProbeBtn" onclick="runEndpointProbe()">Run Live Check</button>
            </div>
          </div>
          <div class="table-scroll">
            <table>
              <thead><tr><th>Application</th><th>Endpoint Path</th><th>HTTP Status</th><th>Response Time</th><th>Uptime</th></tr></thead>
              <tbody id="probeTableBody">
                <tr><td colspan="5" style="text-align:center;color:var(--subtle);padding:20px;">Click <b>Run Live Check</b> to actively probe all 10 KMC endpoints and measure response latency.</td></tr>
              </tbody>
            </table>
          </div>
        </div>

      <?php elseif ($activeTab === 'security'): ?>
        <div class="grid-2">
          <div class="card">
            <div class="card-head">
              <h2>Brute-Force Rate-Limit Lockouts</h2>
              <form method="post" onsubmit="return confirm('Clear all rate-limit lockouts?');">
                <input type="hidden" name="csrf" value="<?= e($csrfToken) ?>">
                <input type="hidden" name="mon_action" value="clear_all_rl">
                <button class="btn btn-danger" type="submit">Clear All</button>
              </form>
            </div>
            <div class="table-scroll">
              <table>
                <thead><tr><th>Bucket</th><th>Attempts</th><th>Status</th><th>Updated</th><th>Action</th></tr></thead>
                <tbody>
                  <?php if (empty($rlEntries)): ?>
                    <tr><td colspan="5" style="text-align:center;color:var(--subtle);padding:20px;">No active brute-force lockouts.</td></tr>
                  <?php else: foreach ($rlEntries as $rl): ?>
                    <tr>
                      <td class="mono"><?= e(substr($rl['file'], 0, 12)) ?>...</td>
                      <td><b><?= $rl['attempts'] ?></b> / 5</td>
                      <td><span class="pill <?= $rl['locked'] ? 'err' : 'warn' ?>"><?= $rl['locked'] ? "LOCKED ({$rl['remaining_min']}m)" : 'Tracking' ?></span></td>
                      <td class="mono" style="color:var(--muted);"><?= e($rl['updated_at']) ?></td>
                      <td>
                        <form method="post">
                          <input type="hidden" name="csrf" value="<?= e($csrfToken) ?>">
                          <input type="hidden" name="mon_action" value="unlock_rl_file">
                          <input type="hidden" name="rl_file" value="<?= e($rl['file']) ?>">
                          <button class="btn" type="submit">Unlock</button>
                        </form>
                      </td>
                    </tr>
                  <?php endforeach; endif; ?>
                </tbody>
              </table>
            </div>
          </div>

          <div class="card">
            <div class="card-head"><h2>Recent Authenticated Logins</h2></div>
            <div class="table-scroll">
              <table>
                <thead><tr><th>User</th><th>Role</th><th>Status</th><th>Last Login</th></tr></thead>
                <tbody>
                  <?php foreach ($recentLogins as $rl): ?>
                    <tr>
                      <td><b><?= e($rl['full_name']) ?></b><br><small style="color:var(--subtle);"><?= e($rl['email']) ?></small></td>
                      <td><span class="pill"><?= e(strtoupper((string)$rl['role'])) ?></span></td>
                      <td><span class="pill <?= !empty($rl['is_active']) ? 'ok' : 'err' ?>"><?= !empty($rl['is_active']) ? 'Active' : 'Disabled' ?></span></td>
                      <td class="mono" style="color:var(--muted);"><?= e($rl['last_login_at']) ?></td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          </div>
        </div>

        <div class="card">
          <div class="card-head">
            <h2>Active Tire Inventory Authenticated Sessions</h2>
            <span class="pill"><?= count($activeTireSessions) ?> active token(s)</span>
          </div>
          <div class="table-scroll">
            <table>
              <thead><tr><th>User</th><th>Role / Access</th><th>Company</th><th>Branch</th><th>Status</th></tr></thead>
              <tbody>
                <?php if (empty($activeTireSessions)): ?>
                  <tr><td colspan="5" style="text-align:center;color:var(--subtle);padding:20px;">No active Tire Inventory session tokens found.</td></tr>
                <?php else: foreach ($activeTireSessions as $ts): ?>
                  <tr>
                    <td><b><?= e($ts['name'] ?: $ts['username']) ?></b> <small class="mono" style="color:var(--subtle);">(<?= e($ts['username']) ?>)</small></td>
                    <td><span class="pill"><?= e(($ts['role'] ?? 'User') . ' · ' . ($ts['access_type'] ?? '')) ?></span></td>
                    <td><?= e($ts['company_name'] ?: 'All Companies') ?></td>
                    <td><?= e($ts['branch_name'] ?: 'All Branches') ?></td>
                    <td><span class="pill ok">Active Session</span></td>
                  </tr>
                <?php endforeach; endif; ?>
              </tbody>
            </table>
          </div>
        </div>

      <?php elseif ($activeTab === 'maintenance'): ?>
        <div class="grid-2">
          <div class="card">
            <div class="card-head"><h2>Top 15 Largest Database Tables</h2></div>
            <div class="table-scroll">
              <table>
                <thead><tr><th>Table</th><th>Rows</th><th>Size</th></tr></thead>
                <tbody>
                  <?php foreach ($ecoTables as $tb): ?>
                    <tr><td class="mono"><?= e($tb['TABLE_NAME']) ?></td><td><?= number_format((int)$tb['TABLE_ROWS']) ?></td><td class="mono"><b><?= e((string)$tb['size_mb']) ?> MB</b></td></tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          </div>
          <div class="card">
            <div class="card-head"><h2>Maintenance Operations</h2></div>
            <form method="post" style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;padding:12px;border:1px solid var(--border);border-radius:9px;margin-bottom:12px;">
              <input type="hidden" name="csrf" value="<?= e($csrfToken) ?>">
              <input type="hidden" name="mon_action" value="prune_analytics">
              <div style="flex:1;min-width:180px;"><b>Prune Old Telemetry</b><br><small style="color:var(--subtle);">Keep analytics fast on Hostinger MySQL.</small></div>
              <select name="prune_days"><option value="30">30+ days</option><option value="90" selected>90+ days</option><option value="180">180+ days</option></select>
              <button class="btn btn-danger" type="submit">Prune</button>
            </form>
            <div style="display:flex;justify-content:space-between;align-items:center;padding:12px;border:1px solid var(--border);border-radius:9px;">
              <div><b>Diagnostics Snapshot</b><br><small style="color:var(--subtle);">Export full server, DB &amp; KPI report as JSON.</small></div>
              <a class="btn btn-primary" href="?export=diagnostics_json">Download JSON</a>
            </div>
          </div>
        </div>
        <div class="card">
          <div class="card-head"><h2>PHP Error Log (Last 100 Lines)</h2><span class="pill mono"><?= e($errorLogPath ?: 'Not configured') ?></span></div>
          <?php if (empty($errorLogLines)): ?>
            <div style="color:var(--subtle);">No PHP error log entries found.</div>
          <?php else: ?>
            <pre class="log-pre"><?= e(implode("\n", $errorLogLines)) ?></pre>
          <?php endif; ?>
        </div>

      <?php elseif ($activeTab === 'openpanel'): ?>
        <div class="grid-2">
          <div class="card">
            <div class="card-head">
              <h2>OpenPanel Cloud / Self-Host Connector</h2>
              <span class="pill <?= $openPanelCfg['enabled'] ? 'ok' : 'warn' ?>"><?= $openPanelCfg['enabled'] ? 'Connected' : 'Self-Hosted Only' ?></span>
            </div>
            <p style="color:var(--muted);margin-top:0;">
              This console already gives you an OpenPanel-style dashboard stored locally in your MySQL database (100% free on Hostinger).
              To also mirror events to <a href="https://github.com/openpanel-dev/openpanel" target="_blank" rel="noopener" style="color:#60A5FA;">OpenPanel</a>, enter your Client ID below:
            </p>
            <form method="post" style="display:flex;flex-direction:column;gap:12px;">
              <input type="hidden" name="csrf" value="<?= e($csrfToken) ?>">
              <input type="hidden" name="mon_action" value="save_openpanel">
              <label style="display:flex;align-items:center;gap:8px;cursor:pointer;font-weight:600;">
                <input type="checkbox" name="openpanel_enabled" value="1" <?= $openPanelCfg['enabled'] ? 'checked' : '' ?>>
                Forward events to OpenPanel API
              </label>
              <div>
                <label style="display:block;font-size:12px;color:var(--muted);margin-bottom:4px;">OpenPanel Client ID</label>
                <input class="input" type="text" name="openpanel_client_id" value="<?= e($openPanelCfg['client_id']) ?>" placeholder="op_client_..." style="width:100%;">
              </div>
              <div>
                <label style="display:block;font-size:12px;color:var(--muted);margin-bottom:4px;">OpenPanel API Endpoint</label>
                <input class="input" type="url" name="openpanel_api_url" value="<?= e($openPanelCfg['api_url']) ?>" placeholder="https://api.openpanel.dev" style="width:100%;">
              </div>
              <div><button class="btn btn-primary" type="submit">Save Settings</button></div>
            </form>
          </div>
          <div class="card">
            <div class="card-head"><h2>Custom Event Tracking API</h2></div>
            <p style="color:var(--muted);margin-top:0;">Trigger custom product events from any KMC page with one line of JS:</p>
            <pre class="log-pre">window.kmcTrack('proposal_pdf_exported', 'Client Proposal', { ref: 'KMC-2026' });</pre>
            <p style="color:var(--muted);font-size:12px;margin-top:12px;">Events are saved immediately to `kmc_analytics_events` and forwarded to OpenPanel if enabled.</p>
          </div>
        </div>
      <?php endif; ?>
    </div>
  </div>
</div>

<script>
  // Breakdown card switcher (Devices / Browsers / Apps)
  function switchBd(key, el) {
    ['dev', 'br', 'apps'].forEach(function (k) {
      var box = document.getElementById('bd-' + k);
      if (box) box.style.display = (k === key) ? 'flex' : 'none';
    });
    if (el && el.parentElement) {
      el.parentElement.querySelectorAll('a').forEach(function (a) { a.classList.remove('active'); });
      el.classList.add('active');
    }
  }

  // OpenPanel-style Smooth SVG Area Chart with Hover Tooltip
  (function renderOpChart() {
    var svg = document.getElementById('opAreaChart');
    var wrap = document.getElementById('opChartWrap');
    var tip = document.getElementById('opTooltip');
    if (!svg || !wrap) return;

    var data = <?= json_encode($series, JSON_UNESCAPED_UNICODE) ?>;
    if (!data || !data.length) return;

    var W = wrap.clientWidth || 900;
    var H = 220;
    var padL = 36, padR = 14, padT = 16, padB = 28;
    var plotW = Math.max(100, W - padL - padR);
    var plotH = H - padT - padB;

    var maxY = 1;
    data.forEach(function (d) {
      if (d.pageviews > maxY) maxY = d.pageviews;
      if (d.visitors > maxY) maxY = d.visitors;
    });
    maxY = Math.ceil(maxY * 1.15);

    function xPos(i) { return padL + (data.length === 1 ? plotW / 2 : (i / (data.length - 1)) * plotW); }
    function yPos(v) { return padT + plotH - (v / maxY) * plotH; }

    var pvPts = data.map(function (d, i) { return [xPos(i), yPos(d.pageviews)]; });
    var viPts = data.map(function (d, i) { return [xPos(i), yPos(d.visitors)]; });

    function pathFrom(pts) {
      return pts.map(function (p, i) { return (i === 0 ? 'M' : 'L') + p[0].toFixed(1) + ',' + p[1].toFixed(1); }).join(' ');
    }
    function areaFrom(pts) {
      if (!pts.length) return '';
      var base = padT + plotH;
      return pathFrom(pts) + ' L' + pts[pts.length - 1][0].toFixed(1) + ',' + base + ' L' + pts[0][0].toFixed(1) + ',' + base + ' Z';
    }

    var gridHtml = '';
    for (var g = 0; g <= 4; g++) {
      var gy = padT + (plotH / 4) * g;
      var gv = Math.round(maxY - (maxY / 4) * g);
      gridHtml += '<line x1="' + padL + '" y1="' + gy + '" x2="' + (W - padR) + '" y2="' + gy + '" stroke="rgba(255,255,255,0.06)" stroke-dasharray="3,3"/>';
      gridHtml += '<text x="' + (padL - 8) + '" y="' + (gy + 4) + '" fill="#71717A" font-size="10.5" text-anchor="end">' + gv + '</text>';
    }

    var stepLbl = Math.max(1, Math.ceil(data.length / 8));
    var xLblHtml = '';
    data.forEach(function (d, i) {
      if (i % stepLbl === 0 || i === data.length - 1) {
        xLblHtml += '<text x="' + xPos(i) + '" y="' + (H - 6) + '" fill="#71717A" font-size="10.5" text-anchor="middle">' + d.label + '</text>';
      }
    });

    svg.setAttribute('viewBox', '0 0 ' + W + ' ' + H);
    svg.innerHTML =
      '<defs>' +
        '<linearGradient id="pvGrad" x1="0" y1="0" x2="0" y2="1"><stop offset="0%" stop-color="#3B82F6" stop-opacity="0.32"/><stop offset="100%" stop-color="#3B82F6" stop-opacity="0.01"/></linearGradient>' +
        '<linearGradient id="viGrad" x1="0" y1="0" x2="0" y2="1"><stop offset="0%" stop-color="#10B981" stop-opacity="0.26"/><stop offset="100%" stop-color="#10B981" stop-opacity="0.01"/></linearGradient>' +
      '</defs>' +
      gridHtml + xLblHtml +
      '<path d="' + areaFrom(pvPts) + '" fill="url(#pvGrad)"/>' +
      '<path d="' + pathFrom(pvPts) + '" fill="none" stroke="#3B82F6" stroke-width="2"/>' +
      '<path d="' + areaFrom(viPts) + '" fill="url(#viGrad)"/>' +
      '<path d="' + pathFrom(viPts) + '" fill="none" stroke="#10B981" stroke-width="2"/>' +
      '<line id="opHoverLine" x1="0" y1="' + padT + '" x2="0" y2="' + (padT + plotH) + '" stroke="rgba(255,255,255,0.2)" style="display:none;"/>' +
      '<circle id="opDotPv" r="4" fill="#3B82F6" stroke="#09090B" stroke-width="2" style="display:none;"/>' +
      '<circle id="opDotVi" r="4" fill="#10B981" stroke="#09090B" stroke-width="2" style="display:none;"/>';

    wrap.addEventListener('mousemove', function (e) {
      var rect = wrap.getBoundingClientRect();
      var mx = e.clientX - rect.left;
      var idx = Math.round(((mx - padL) / plotW) * (data.length - 1));
      idx = Math.max(0, Math.min(data.length - 1, idx));
      var d = data[idx];
      var px = xPos(idx);

      var hl = document.getElementById('opHoverLine');
      var dp = document.getElementById('opDotPv');
      var dv = document.getElementById('opDotVi');
      if (hl) { hl.setAttribute('x1', px); hl.setAttribute('x2', px); hl.style.display = 'block'; }
      if (dp) { dp.setAttribute('cx', px); dp.setAttribute('cy', yPos(d.pageviews)); dp.style.display = 'block'; }
      if (dv) { dv.setAttribute('cx', px); dv.setAttribute('cy', yPos(d.visitors)); dv.style.display = 'block'; }

      tip.innerHTML =
        '<div style="font-weight:700;margin-bottom:4px;color:#FAFAFA;">' + d.label + '</div>' +
        '<div style="color:#93C5FD;">Page Views: <b>' + d.pageviews + '</b></div>' +
        '<div style="color:#6EE7B7;">Visitors: <b>' + d.visitors + '</b></div>' +
        '<div style="color:#D8B4FE;">Feature Clicks: <b>' + d.clicks + '</b></div>';
      tip.style.display = 'block';
      tip.style.left = Math.min(rect.width - 165, Math.max(8, px + 12)) + 'px';
      tip.style.top = '14px';
    });
    wrap.addEventListener('mouseleave', function () {
      tip.style.display = 'none';
      ['opHoverLine', 'opDotPv', 'opDotVi'].forEach(function (id) {
        var el = document.getElementById(id); if (el) el.style.display = 'none';
      });
    });
  })();

  // Live Events Auto-Refresh (every 15 seconds)
  function escHtml(s) {
    return String(s || '').replace(/[&<>"']/g, function (c) {
      return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c];
    });
  }
  function refreshLiveEvents() {
    var url = '?ajax=live&app=' + encodeURIComponent(<?= json_encode($scopeApp) ?>);
    fetch(url, { credentials: 'same-origin' })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (d) {
        if (!d || !d.ok) return;
        var n1 = document.getElementById('headerOnlineNum');
        var n2 = document.getElementById('railOnlineBadge');
        if (n1) n1.textContent = d.online;
        if (n2) n2.textContent = d.online;
        var upd = document.getElementById('liveUpdatedAt');
        if (upd) upd.textContent = 'Updated ' + d.server_time;

        var tbody = document.getElementById('liveEventsBody');
        if (!tbody || !Array.isArray(d.events)) return;
        if (!d.events.length) {
          tbody.innerHTML = '<tr><td colspan="7" style="text-align:center;color:#71717A;padding:26px;">Waiting for live events...</td></tr>';
          return;
        }
        tbody.innerHTML = d.events.map(function (ev) {
          var prof = ev.user_name || ('Visitor #' + String(ev.session_hash || '').slice(0, 6));
          var desc = (ev.element_label ? ev.element_label + ' — ' : '') + (ev.page_path || '/');
          return '<tr>' +
            '<td class="mono" style="color:#A1A1AA;white-space:nowrap;">' + escHtml(ev.created_at) + '</td>' +
            '<td><span class="pill">' + escHtml(ev.event_name) + '</span></td>' +
            '<td><span class="pill">' + escHtml(ev.app_key) + '</span></td>' +
            '<td class="mono" style="max-width:320px;overflow:hidden;text-overflow:ellipsis;">' + escHtml(desc) + '</td>' +
            '<td><b>' + escHtml(prof) + '</b></td>' +
            '<td style="color:#A1A1AA;">' + escHtml((ev.device_type || '') + ' · ' + (ev.browser || '')) + '</td>' +
            '<td class="mono" style="color:#71717A;">' + escHtml(ev.ip_address || '-') + '</td>' +
          '</tr>';
        }).join('');
      })
      .catch(function () {});
  }
  setInterval(refreshLiveEvents, 15000);

  // Live Application Endpoint Uptime Probe
  function runEndpointProbe() {
    var btn = document.getElementById('runProbeBtn');
    var tbody = document.getElementById('probeTableBody');
    var badge = document.getElementById('probeCheckedAt');
    if (btn) { btn.disabled = true; btn.textContent = 'Probing 10 apps...'; }
    if (tbody) tbody.innerHTML = '<tr><td colspan="5" style="text-align:center;color:#A1A1AA;padding:20px;">Checking endpoints...</td></tr>';

    fetch('?ajax=probe_endpoints', { credentials: 'same-origin' })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (d) {
        if (!d || !d.ok || !Array.isArray(d.results)) throw new Error('Probe failed');
        if (badge) badge.textContent = 'Checked at ' + d.checked_at;
        tbody.innerHTML = d.results.map(function (row) {
          var statusCls = row.up ? 'ok' : 'err';
          var latColor = row.ms < 400 ? '#6EE7B7' : (row.ms < 1200 ? '#FCD34D' : '#FCA5A5');
          return '<tr>' +
            '<td><b>' + escHtml(row.name) + '</b></td>' +
            '<td class="mono" style="color:#A1A1AA;">' + escHtml(row.path) + '</td>' +
            '<td class="mono">' + (row.status || 'ERR') + '</td>' +
            '<td class="mono" style="color:' + latColor + ';"><b>' + row.ms + ' ms</b></td>' +
            '<td><span class="pill ' + statusCls + '">' + (row.up ? 'UP' : 'DOWN') + '</span></td>' +
          '</tr>';
        }).join('');
      })
      .catch(function () {
        if (tbody) tbody.innerHTML = '<tr><td colspan="5" style="text-align:center;color:#FCA5A5;padding:20px;">Failed to run endpoint probe.</td></tr>';
      })
      .finally(function () {
        if (btn) { btn.disabled = false; btn.textContent = 'Run Live Check'; }
      });
  }
</script>
<script defer src="../shared/kmc_telemetry.js"></script>
</body>
</html>
