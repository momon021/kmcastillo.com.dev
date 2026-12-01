<?php
declare(strict_types=1);

/**
 * KMC Ecosystem — Level 1 System Monitoring, Per-App Audit Logs & OpenPanel Product Analytics Console
 * STRICTLY RESTRICTED TO LEVEL 1 SUPER ADMIN (kmc_main) ONLY.
 */

require __DIR__ . '/config.php';
if (file_exists(__DIR__ . '/../shared/ecosystem_core.php')) {
    require_once __DIR__ . '/../shared/ecosystem_core.php';
}
require_once __DIR__ . '/../shared/access_control_helper.php';

date_default_timezone_set('Asia/Manila');

$pdo = db();
$store = kmc_ac_load_store($pdo);

// Strict Level 1 Super Admin resolution (matches portal_select.php & access_control.php)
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
      <title>403 Access Denied — Level 1 System Monitor</title>
      <style>
        body { font-family: "Segoe UI", Arial, sans-serif; background: #0B132B; color: #F8FAFC; display: flex; align-items: center; justify-content: center; min-height: 100vh; margin: 0; padding: 20px; }
        .box { background: #111C38; border: 1px solid rgba(248,113,113,0.35); border-radius: 16px; max-width: 460px; padding: 32px; text-align: center; box-shadow: 0 20px 50px rgba(0,0,0,0.45); }
        h1 { font-size: 20px; color: #FCA5A5; margin: 0 0 10px; }
        p { font-size: 14px; color: #CBD5E1; line-height: 1.6; margin: 0 0 22px; }
        a { display: inline-block; background: #D4AF37; color: #0B132B; text-decoration: none; font-weight: 800; padding: 10px 22px; border-radius: 10px; font-size: 14px; }
      </style>
    </head>
    <body>
      <div class="box">
        <h1>403 — Level 1 Super Admin Only</h1>
        <p>Your account (<b><?= e($u['email'] ?? 'Unknown') ?></b>) does not have Level 1 Super Admin privileges required to access the System Monitoring &amp; Audit Console.</p>
        <a href="portal_select.php">&larr; Return to Portal Hub</a>
      </div>
    </body>
    </html><?php
    exit;
}

// CSRF token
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

// Helpers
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
            return ['label' => $label, 'ok' => false, 'ms' => 0, 'tables' => 0, 'rows' => 0, 'mb' => 0.0, 'db_name' => '-', 'error' => 'Not configured / unreachable', 'pdo' => null];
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
            'label'   => $label,
            'ok'      => true,
            'ms'      => $ms,
            'tables'  => (int)($stats['tbl_cnt'] ?? 0),
            'rows'    => (int)($stats['row_cnt'] ?? 0),
            'mb'      => (float)($stats['size_mb'] ?? 0),
            'db_name' => $dbName,
            'error'   => '',
            'pdo'     => $conn,
        ];
    } catch (Throwable $e) {
        return [
            'label'   => $label,
            'ok'      => false,
            'ms'      => round((microtime(true) - $t0) * 1000, 1),
            'tables'  => 0,
            'rows'    => 0,
            'mb'      => 0.0,
            'db_name' => '-',
            'error'   => mb_substr($e->getMessage(), 0, 120),
            'pdo'     => null,
        ];
    }
}

// Load OpenPanel config from kmc_state_store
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

$flashMsg = '';
$flashType = 'ok';
$rlDir = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'kmc_login_rl';

// Handle Level 1 Maintenance & Settings POST actions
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
                $stSave = $pdo->prepare("
                    INSERT INTO kmc_state_store (state_key, state_json, updated_at)
                    VALUES ('kmc_openpanel_config_v1', ?, NOW())
                    ON DUPLICATE KEY UPDATE state_json = VALUES(state_json), updated_at = NOW()
                ");
                $stSave->execute([$json]);
                $flashMsg = 'OpenPanel integration settings saved successfully.';
            } catch (Throwable $e) {
                $flashMsg = 'Failed to save OpenPanel settings: ' . $e->getMessage();
                $flashType = 'err';
            }
        } elseif ($act === 'unlock_rl_file') {
            $fname = basename((string)($_POST['rl_file'] ?? ''));
            if ($fname !== '' && preg_match('/^[a-f0-9]{64}\.json$/', $fname)) {
                $full = $rlDir . DIRECTORY_SEPARATOR . $fname;
                if (is_file($full) && @unlink($full)) {
                    $flashMsg = 'Rate-limit lockout cleared successfully.';
                }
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
                $deleted = $stP->rowCount();
                $flashMsg = "Pruned {$deleted} analytics event(s) older than {$days} days.";
            } catch (Throwable $e) {
                $flashMsg = 'Failed to prune analytics: ' . $e->getMessage();
                $flashType = 'err';
            }
        }
    }
}

$openPanelCfg = mon_load_openpanel($pdo);

// 1. Probe all 3 Databases
$dbEco = mon_probe_db('KMC Ecosystem & HRIS DB', fn() => $pdo);

$dbTire = mon_probe_db('Tire Inventory DB', function () use ($publicHtmlRoot, $isLocalhost) {
    $prodCfg = $publicHtmlRoot . '/Inventory System/Tire_Inventory/config.production.php';
    $cfg = (!$isLocalhost && is_file($prodCfg)) ? require $prodCfg : [];
    $host = $cfg['host'] ?? '127.0.0.1';
    $name = $isLocalhost ? 'kmc_tire_dev' : ($cfg['name'] ?? (getenv('DB_NAME') ?: 'u893272946_KMC_DB_Tire'));
    $user = $isLocalhost ? 'root' : ($cfg['user'] ?? (getenv('DB_USER') ?: 'u893272946_KMC_Tire'));
    $pass = $isLocalhost ? '' : ($cfg['pass'] ?? (getenv('DB_PASS') ?: 'Concrete.Pancake2026!'));
    return new PDO("mysql:host={$host};dbname={$name};charset=utf8mb4", $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_TIMEOUT => 3,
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
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_TIMEOUT => 3,
    ]);
});

$dbProbes = [$dbEco, $dbTire, $dbMs];

// 2. Collect Unified Per-Application Action Logs
$filterApp = trim((string)($_GET['app'] ?? 'all'));
$filterQ   = trim((string)($_GET['q'] ?? ''));
$logLimit  = max(50, min(500, (int)($_GET['limit'] ?? 150)));
$activeTab = (string)($_GET['tab'] ?? 'overview');
$validTabs = ['overview', 'logs', 'analytics', 'security', 'maintenance', 'openpanel'];
if (!in_array($activeTab, $validTabs, true)) {
    $activeTab = 'overview';
}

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

$appMeta = [
    'hris'           => ['label' => 'HRIS', 'color' => '#38BDF8'],
    'payroll'        => ['label' => 'Payroll', 'color' => '#A78BFA'],
    'operations'     => ['label' => 'KMC Operations', 'color' => '#FBBF24'],
    'billing'        => ['label' => 'KMC Billing', 'color' => '#34D399'],
    'crm'            => ['label' => 'CRM & Proposals', 'color' => '#FB7185'],
    'tire_inventory' => ['label' => 'Tire Inventory', 'color' => '#2DD4BF'],
    'mainsource_inventory' => ['label' => 'MainSource Inv', 'color' => '#60A5FA'],
    'website'        => ['label' => 'KMC Website', 'color' => '#F59E0B'],
    'portal_auth'    => ['label' => 'Portal Auth', 'color' => '#C084FC'],
    'portal_hub'     => ['label' => 'Portal Hub', 'color' => '#818CF8'],
    'access_control' => ['label' => 'Access Control', 'color' => '#F472B6'],
];

$unifiedLogs = [];

// A. Ecosystem activity_logs
try {
    $stEcoLogs = $pdo->query("
        SELECT a.action, a.target_type, a.target_id, a.details, a.ip_address, a.created_at,
               COALESCE(e.full_name, u.email, CONCAT('User #', a.actor_id)) AS actor_name
        FROM activity_logs a
        LEFT JOIN users u ON u.id = a.actor_id
        LEFT JOIN employees e ON e.user_id = u.id
        ORDER BY a.created_at DESC
        LIMIT 250
    ");
    foreach ($stEcoLogs ? $stEcoLogs->fetchAll(PDO::FETCH_ASSOC) : [] as $r) {
        $appKey = mon_classify_eco_app((string)($r['action'] ?? ''), (string)($r['target_type'] ?? ''));
        $unifiedLogs[] = [
            'ts'      => (string)($r['created_at'] ?? ''),
            'app'     => $appKey,
            'actor'   => (string)($r['actor_name'] ?? 'System'),
            'action'  => (string)($r['action'] ?? ''),
            'details' => trim(((string)($r['target_type'] ?? '') !== '' ? '[' . $r['target_type'] . ($r['target_id'] ? ' #' . $r['target_id'] : '') . '] ' : '') . (string)($r['details'] ?? '')),
            'ip'      => (string)($r['ip_address'] ?? '-'),
            'source'  => 'Ecosystem DB',
        ];
    }
} catch (Throwable $e) {}

// B. Tire Inventory audit_logs
if ($dbTire['ok'] && $dbTire['pdo'] instanceof PDO) {
    try {
        $stTLogs = $dbTire['pdo']->query("
            SELECT a.action, a.details, a.ip_address, a.created_at,
                   COALESCE(u.name, u.username, 'System') AS actor_name,
                   b.name AS branch_name
            FROM audit_logs a
            LEFT JOIN users u ON u.id = a.user_id
            LEFT JOIN branches b ON b.id = a.branch_id
            ORDER BY a.created_at DESC
            LIMIT 250
        ");
        foreach ($stTLogs ? $stTLogs->fetchAll(PDO::FETCH_ASSOC) : [] as $r) {
            $det = (string)($r['details'] ?? '');
            if (!empty($r['branch_name'])) {
                $det = '[' . $r['branch_name'] . '] ' . $det;
            }
            $unifiedLogs[] = [
                'ts'      => (string)($r['created_at'] ?? ''),
                'app'     => 'tire_inventory',
                'actor'   => (string)($r['actor_name'] ?? 'System'),
                'action'  => (string)($r['action'] ?? ''),
                'details' => trim($det),
                'ip'      => (string)($r['ip_address'] ?? '-'),
                'source'  => 'Tire Inventory DB',
            ];
        }
    } catch (Throwable $e) {}
}

// C. KMC Website inquiries_log.json
$inqFile = $publicHtmlRoot . '/KMC Website/inquiries_log.json';
if (is_file($inqFile)) {
    $inqRaw = @file_get_contents($inqFile);
    $inqArr = json_decode((string)$inqRaw, true);
    if (is_array($inqArr)) {
        foreach (array_slice(array_reverse($inqArr), 0, 80) as $inq) {
            if (!is_array($inq)) continue;
            $unifiedLogs[] = [
                'ts'      => (string)($inq['timestamp'] ?? $inq['created_at'] ?? $inq['date'] ?? ''),
                'app'     => 'website',
                'actor'   => (string)($inq['name'] ?? $inq['email'] ?? 'Website Visitor'),
                'action'  => 'Website Inquiry: ' . (string)($inq['service'] ?? 'General Consultation'),
                'details' => mb_substr((string)($inq['message'] ?? $inq['email'] ?? ''), 0, 140),
                'ip'      => (string)($inq['ip'] ?? '-'),
                'source'  => 'KMC Website',
            ];
        }
    }
}

// D. Non-pageview Telemetry feature/form actions
try {
    $stTelAct = $pdo->query("
        SELECT event_name, app_key, page_path, element_label, user_name, ip_address, created_at
        FROM kmc_analytics_events
        WHERE event_name <> 'page_view'
        ORDER BY created_at DESC
        LIMIT 120
    ");
    foreach ($stTelAct ? $stTelAct->fetchAll(PDO::FETCH_ASSOC) : [] as $r) {
        $unifiedLogs[] = [
            'ts'      => (string)($r['created_at'] ?? ''),
            'app'     => (string)($r['app_key'] ?? 'website'),
            'actor'   => (string)($r['user_name'] ?: 'Visitor'),
            'action'  => (string)($r['event_name'] ?? 'event'),
            'details' => trim((string)($r['element_label'] ?? '') . ' (' . (string)($r['page_path'] ?? '/') . ')'),
            'ip'      => (string)($r['ip_address'] ?? '-'),
            'source'  => 'Telemetry',
        ];
    }
} catch (Throwable $e) {}

// Sort newest first
usort($unifiedLogs, fn($a, $b) => strcmp($b['ts'], $a['ts']));

// Per-app counts (before filter)
$appLogCounts = [];
$actions24h = 0;
$cut24h = date('Y-m-d H:i:s', time() - 86400);
foreach ($unifiedLogs as $lg) {
    $k = $lg['app'];
    $appLogCounts[$k] = ($appLogCounts[$k] ?? 0) + 1;
    if ($lg['ts'] >= $cut24h) {
        $actions24h++;
    }
}

// Filter logs
$filteredLogs = array_values(array_filter($unifiedLogs, function ($lg) use ($filterApp, $filterQ) {
    if ($filterApp !== 'all' && $lg['app'] !== $filterApp) return false;
    if ($filterQ !== '') {
        $hay = strtolower($lg['actor'] . ' ' . $lg['action'] . ' ' . $lg['details'] . ' ' . $lg['ip'] . ' ' . $lg['app']);
        if (strpos($hay, strtolower($filterQ)) === false) return false;
    }
    return true;
}));

// CSV Export for Unified Logs
if (!empty($_GET['export']) && $_GET['export'] === 'logs_csv') {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="kmc_unified_logs_' . date('Ymd_His') . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Timestamp', 'Application', 'Actor', 'Action', 'Details', 'IP Address', 'Source']);
    foreach ($filteredLogs as $lg) {
        fputcsv($out, [
            $lg['ts'],
            $appMeta[$lg['app']]['label'] ?? $lg['app'],
            $lg['actor'],
            $lg['action'],
            $lg['details'],
            $lg['ip'],
            $lg['source'],
        ]);
    }
    fclose($out);
    exit;
}

// 3. Product Analytics (OpenPanel-style metrics)
$anStats = [
    'total_7d' => 0, 'sessions_7d' => 0, 'pageviews_7d' => 0, 'clicks_7d' => 0, 'forms_7d' => 0,
    'mobile_pct' => 0, 'daily' => [], 'top_pages' => [], 'top_features' => [],
    'by_app' => [], 'devices' => [], 'browsers' => [], 'recent_events' => [],
    'funnel' => ['visits' => 0, 'cta_clicks' => 0, 'inquiries' => 0],
];
try {
    $rowSum = $pdo->query("
        SELECT COUNT(*) AS total_cnt,
               COUNT(DISTINCT session_hash) AS sess_cnt,
               SUM(CASE WHEN event_name = 'page_view' THEN 1 ELSE 0 END) AS pv_cnt,
               SUM(CASE WHEN event_name IN ('feature_click','cta_consultation_click') THEN 1 ELSE 0 END) AS clk_cnt,
               SUM(CASE WHEN event_name = 'form_submit' THEN 1 ELSE 0 END) AS frm_cnt,
               SUM(CASE WHEN device_type IN ('Mobile','Tablet') THEN 1 ELSE 0 END) AS mob_cnt
        FROM kmc_analytics_events
        WHERE created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)
    ")->fetch(PDO::FETCH_ASSOC) ?: [];

    $anStats['total_7d']     = (int)($rowSum['total_cnt'] ?? 0);
    $anStats['sessions_7d']  = (int)($rowSum['sess_cnt'] ?? 0);
    $anStats['pageviews_7d'] = (int)($rowSum['pv_cnt'] ?? 0);
    $anStats['clicks_7d']    = (int)($rowSum['clk_cnt'] ?? 0);
    $anStats['forms_7d']     = (int)($rowSum['frm_cnt'] ?? 0);
    $anStats['mobile_pct']   = $anStats['total_7d'] > 0 ? (int)round(((int)($rowSum['mob_cnt'] ?? 0) / $anStats['total_7d']) * 100) : 0;

    // 14-day daily chart
    $dailyMap = [];
    for ($i = 13; $i >= 0; $i--) {
        $d = date('Y-m-d', strtotime("-{$i} days"));
        $dailyMap[$d] = ['date' => $d, 'label' => date('M j', strtotime($d)), 'events' => 0, 'sessions' => 0];
    }
    $stDaily = $pdo->query("
        SELECT DATE(created_at) AS d, COUNT(*) AS ev, COUNT(DISTINCT session_hash) AS se
        FROM kmc_analytics_events
        WHERE created_at >= DATE_SUB(CURDATE(), INTERVAL 13 DAY)
        GROUP BY DATE(created_at)
    ");
    foreach ($stDaily ? $stDaily->fetchAll(PDO::FETCH_ASSOC) : [] as $r) {
        if (isset($dailyMap[$r['d']])) {
            $dailyMap[$r['d']]['events']   = (int)$r['ev'];
            $dailyMap[$r['d']]['sessions'] = (int)$r['se'];
        }
    }
    $anStats['daily'] = array_values($dailyMap);

    $anStats['top_pages'] = $pdo->query("
        SELECT page_path, app_key, COUNT(*) AS hits, COUNT(DISTINCT session_hash) AS uniq
        FROM kmc_analytics_events
        WHERE event_name = 'page_view' AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
        GROUP BY page_path, app_key
        ORDER BY hits DESC
        LIMIT 10
    ")->fetchAll(PDO::FETCH_ASSOC);

    $anStats['top_features'] = $pdo->query("
        SELECT element_label, event_name, app_key, COUNT(*) AS hits
        FROM kmc_analytics_events
        WHERE event_name <> 'page_view' AND element_label IS NOT NULL AND element_label <> ''
          AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
        GROUP BY element_label, event_name, app_key
        ORDER BY hits DESC
        LIMIT 10
    ")->fetchAll(PDO::FETCH_ASSOC);

    $anStats['by_app'] = $pdo->query("
        SELECT app_key, COUNT(*) AS hits, COUNT(DISTINCT session_hash) AS uniq
        FROM kmc_analytics_events
        WHERE created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
        GROUP BY app_key
        ORDER BY hits DESC
    ")->fetchAll(PDO::FETCH_ASSOC);

    $anStats['devices'] = $pdo->query("
        SELECT device_type, COUNT(*) AS hits
        FROM kmc_analytics_events
        WHERE created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
        GROUP BY device_type
        ORDER BY hits DESC
    ")->fetchAll(PDO::FETCH_ASSOC);

    $anStats['recent_events'] = $pdo->query("
        SELECT event_name, app_key, page_path, element_label, user_name, device_type, browser, created_at
        FROM kmc_analytics_events
        ORDER BY created_at DESC
        LIMIT 25
    ")->fetchAll(PDO::FETCH_ASSOC);

    // Website conversion funnel (30d)
    $fRow = $pdo->query("
        SELECT
            COUNT(DISTINCT CASE WHEN app_key = 'website' AND event_name = 'page_view' THEN session_hash END) AS visits,
            COUNT(DISTINCT CASE WHEN app_key = 'website' AND event_name IN ('cta_consultation_click','feature_click') THEN session_hash END) AS cta_clicks,
            COUNT(DISTINCT CASE WHEN app_key = 'website' AND event_name = 'form_submit' THEN session_hash END) AS inquiries
        FROM kmc_analytics_events
        WHERE created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
    ")->fetch(PDO::FETCH_ASSOC) ?: [];
    $anStats['funnel'] = [
        'visits'     => (int)($fRow['visits'] ?? 0),
        'cta_clicks' => (int)($fRow['cta_clicks'] ?? 0),
        'inquiries'  => (int)($fRow['inquiries'] ?? 0),
    ];
} catch (Throwable $e) {}

// 4. Rate-Limit Lockouts & Recent Logins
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
            'file'          => basename($f),
            'attempts'      => count($attempts),
            'locked'        => $isLocked,
            'remaining_min' => $isLocked ? max(1, (int)ceil(($until - $now) / 60)) : 0,
            'updated_at'    => date('Y-m-d H:i:s', @filemtime($f) ?: $now),
        ];
    }
}

$recentLogins = [];
try {
    $recentLogins = $pdo->query("
        SELECT u.email, u.role, u.last_login_at, u.is_active, COALESCE(e.full_name, u.email) AS full_name
        FROM users u
        LEFT JOIN employees e ON e.user_id = u.id
        WHERE u.last_login_at IS NOT NULL
        ORDER BY u.last_login_at DESC
        LIMIT 15
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {}

// 5. Server & Security Health Checks
$diskTotal = @disk_total_space($publicHtmlRoot) ?: 0;
$diskFree  = @disk_free_space($publicHtmlRoot) ?: 0;
$diskUsedPct = $diskTotal > 0 ? round((($diskTotal - $diskFree) / $diskTotal) * 100, 1) : 0;
$memUsedMb = round(memory_get_usage(true) / 1048576, 1);
$memLimit  = (string)ini_get('memory_limit');

$securityChecks = [
    ['label' => 'Root .htaccess Security & Routing', 'ok' => is_file($publicHtmlRoot . '/.htaccess'), 'detail' => 'public_html/.htaccess'],
    ['label' => 'Shared Folder HTTP Protection', 'ok' => is_file($publicHtmlRoot . '/KMC_ECO_System/shared/.htaccess'), 'detail' => 'KMC_ECO_System/shared/.htaccess'],
    ['label' => 'HTTPS / TLS Transport', 'ok' => $isHttps, 'detail' => $isHttps ? 'HTTPS Active' : ($isLocalhost ? 'HTTP (Local XAMPP Dev)' : 'HTTP (Enable SSL on Hostinger)')],
    ['label' => 'Session HttpOnly Cookies', 'ok' => (bool)ini_get('session.cookie_httponly'), 'detail' => 'session.cookie_httponly=' . (ini_get('session.cookie_httponly') ?: '0')],
    ['label' => 'PHP display_errors Disabled (Prod)', 'ok' => $isLocalhost || !filter_var(ini_get('display_errors'), FILTER_VALIDATE_BOOLEAN), 'detail' => 'display_errors=' . (ini_get('display_errors') ?: '0')],
    ['label' => 'OpenPanel / Telemetry Tracker Active', 'ok' => is_file($publicHtmlRoot . '/KMC_ECO_System/shared/kmc_telemetry.js'), 'detail' => $openPanelCfg['enabled'] ? 'Self-Hosted + OpenPanel Cloud/Self-Host Connected' : 'Self-Hosted Telemetry Active'],
];

$healthyDbs = count(array_filter($dbProbes, fn($d) => $d['ok']));
$passedSec  = count(array_filter($securityChecks, fn($c) => $c['ok']));
$healthScore = (int)round((($healthyDbs / max(1, count($dbProbes))) * 50) + (($passedSec / max(1, count($securityChecks))) * 50));

// 6. Database Table Sizes (Ecosystem DB)
$ecoTables = [];
try {
    $dbCur = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
    $stT = $pdo->prepare("
        SELECT TABLE_NAME, TABLE_ROWS,
               ROUND((DATA_LENGTH + INDEX_LENGTH) / 1048576, 2) AS size_mb,
               UPDATE_TIME
        FROM information_schema.TABLES
        WHERE TABLE_SCHEMA = ?
        ORDER BY (DATA_LENGTH + INDEX_LENGTH) DESC
        LIMIT 15
    ");
    $stT->execute([$dbCur]);
    $ecoTables = $stT->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {}

// 7. PHP Error Log Tail
$errorLogPath = (string)ini_get('error_log');
if ($errorLogPath === '' || !is_file($errorLogPath)) {
    foreach (['C:/xampp/php/logs/php_error_log', 'C:/xampp/apache/logs/error.log', '/tmp/php_errors.log'] as $cand) {
        if (is_file($cand)) { $errorLogPath = $cand; break; }
    }
}
$errorLogLines = [];
if ($errorLogPath !== '' && is_file($errorLogPath) && is_readable($errorLogPath)) {
    $rawLines = @file($errorLogPath, FILE_IGNORE_NEW_LINES) ?: [];
    $errorLogLines = array_slice($rawLines, -100);
}

// Diagnostic JSON Export
if (!empty($_GET['export']) && $_GET['export'] === 'diagnostics_json') {
    header('Content-Type: application/json; charset=UTF-8');
    header('Content-Disposition: attachment; filename="kmc_diagnostics_' . date('Ymd_His') . '.json"');
    echo json_encode([
        'generated_at' => date('c'),
        'environment'  => $isLocalhost ? 'Local XAMPP' : 'Hostinger Production',
        'php_version'  => PHP_VERSION,
        'health_score' => $healthScore,
        'disk_used_pct'=> $diskUsedPct,
        'databases'    => array_map(fn($d) => array_diff_key($d, ['pdo' => true]), $dbProbes),
        'security'     => $securityChecks,
        'active_lockouts' => $activeLockouts,
        'analytics_7d' => array_intersect_key($anStats, array_flip(['total_7d','sessions_7d','pageviews_7d','clicks_7d','forms_7d','mobile_pct'])),
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    exit;
}

$maxDailyEvents = 1;
foreach ($anStats['daily'] as $d) {
    if ($d['events'] > $maxDailyEvents) $maxDailyEvents = $d['events'];
}
?><!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>System Monitoring &amp; Analytics Console (Level 1) — KMC Ecosystem</title>
  <style>
    :root {
      --bg: #0B132B;
      --surface: #111C38;
      --surface-2: #162447;
      --border: rgba(148, 163, 184, 0.16);
      --text: #F8FAFC;
      --muted: #94A3B8;
      --gold: #D4AF37;
      --green: #10B981;
      --red: #F87171;
      --blue: #38BDF8;
      --amber: #F59E0B;
    }
    * { box-sizing: border-box; }
    body {
      margin: 0;
      font-family: "Segoe UI", system-ui, -apple-system, sans-serif;
      background: var(--bg);
      color: var(--text);
      line-height: 1.5;
    }
    .topbar {
      background: rgba(11, 19, 43, 0.92);
      border-bottom: 1px solid var(--border);
      padding: 14px 24px;
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 16px;
      flex-wrap: wrap;
      position: sticky;
      top: 0;
      z-index: 40;
      backdrop-filter: blur(10px);
    }
    .brand { display: flex; align-items: center; gap: 12px; }
    .brand-badge {
      background: linear-gradient(135deg, #D4AF37, #F59E0B);
      color: #0B132B;
      font-weight: 900;
      font-size: 11px;
      padding: 4px 10px;
      border-radius: 999px;
      letter-spacing: 0.6px;
    }
    .brand h1 { margin: 0; font-size: 18px; font-weight: 800; }
    .brand small { display: block; color: var(--muted); font-size: 12px; }
    .top-actions { display: flex; gap: 10px; align-items: center; flex-wrap: wrap; }
    .btn {
      display: inline-flex; align-items: center; gap: 6px;
      padding: 8px 14px; border-radius: 9px; font-size: 13px; font-weight: 700;
      text-decoration: none; border: 1px solid var(--border); cursor: pointer;
      background: var(--surface-2); color: var(--text); transition: 0.15s ease;
    }
    .btn:hover { border-color: rgba(212,175,55,0.5); background: #1d2f5c; }
    .btn-gold { background: var(--gold); color: #0B132B; border-color: var(--gold); }
    .btn-gold:hover { background: #e5c158; }
    .btn-danger { background: rgba(248,113,113,0.14); color: #FCA5A5; border-color: rgba(248,113,113,0.35); }
    .btn-danger:hover { background: rgba(248,113,113,0.25); }
    .btn-sm { padding: 5px 10px; font-size: 12px; }

    .wrap { max-width: 1380px; margin: 0 auto; padding: 22px 24px 48px; }
    .tabs {
      display: flex; gap: 8px; flex-wrap: wrap;
      border-bottom: 1px solid var(--border); padding-bottom: 12px; margin-bottom: 22px;
    }
    .tab {
      padding: 9px 15px; border-radius: 10px; font-size: 13px; font-weight: 700;
      text-decoration: none; color: var(--muted); background: transparent;
      border: 1px solid transparent; transition: 0.15s ease;
    }
    .tab:hover { color: var(--text); background: rgba(255,255,255,0.04); }
    .tab.active {
      color: #0B132B; background: var(--gold); border-color: var(--gold);
    }

    .flash {
      padding: 12px 16px; border-radius: 10px; margin-bottom: 18px; font-size: 13px; font-weight: 600;
      background: rgba(16,185,129,0.14); border: 1px solid rgba(16,185,129,0.35); color: #6EE7B7;
    }
    .flash.err { background: rgba(248,113,113,0.14); border-color: rgba(248,113,113,0.35); color: #FCA5A5; }

    .kpi-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 14px; margin-bottom: 22px; }
    .kpi {
      background: var(--surface); border: 1px solid var(--border); border-radius: 14px; padding: 16px 18px;
    }
    .kpi label { display: block; font-size: 11px; text-transform: uppercase; letter-spacing: 0.7px; color: var(--muted); font-weight: 700; }
    .kpi .val { font-size: 26px; font-weight: 900; margin-top: 6px; color: var(--text); }
    .kpi .sub { font-size: 12px; color: var(--muted); margin-top: 4px; }

    .grid-2 { display: grid; grid-template-columns: repeat(auto-fit, minmax(420px, 1fr)); gap: 18px; margin-bottom: 20px; }
    .card {
      background: var(--surface); border: 1px solid var(--border); border-radius: 14px; padding: 18px 20px; margin-bottom: 18px;
    }
    .card-head {
      display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap;
      margin-bottom: 14px; padding-bottom: 10px; border-bottom: 1px solid var(--border);
    }
    .card-head h2 { margin: 0; font-size: 15px; font-weight: 800; }
    .pill {
      display: inline-flex; align-items: center; gap: 5px;
      font-size: 11px; font-weight: 800; padding: 3px 9px; border-radius: 999px;
      background: rgba(56,189,248,0.14); color: #7DD3FC; border: 1px solid rgba(56,189,248,0.28);
    }
    .pill.ok { background: rgba(16,185,129,0.15); color: #6EE7B7; border-color: rgba(16,185,129,0.35); }
    .pill.err { background: rgba(248,113,113,0.15); color: #FCA5A5; border-color: rgba(248,113,113,0.35); }
    .pill.warn { background: rgba(245,158,11,0.15); color: #FCD34D; border-color: rgba(245,158,11,0.35); }

    table { width: 100%; border-collapse: collapse; font-size: 13px; }
    th, td { padding: 10px 10px; text-align: left; border-bottom: 1px solid rgba(148,163,184,0.12); vertical-align: top; }
    th { font-size: 11px; text-transform: uppercase; letter-spacing: 0.6px; color: var(--muted); font-weight: 700; }
    tr:hover td { background: rgba(255,255,255,0.02); }
    .table-scroll { overflow-x: auto; }

    .filter-bar { display: flex; gap: 10px; flex-wrap: wrap; align-items: center; margin-bottom: 14px; }
    .input, select {
      background: #0B132B; color: var(--text); border: 1px solid var(--border);
      border-radius: 9px; padding: 8px 12px; font-size: 13px; outline: none;
    }
    .input:focus, select:focus { border-color: var(--gold); }

    .bar-chart { display: flex; align-items: flex-end; gap: 8px; height: 180px; padding: 14px 6px 4px; }
    .bar-col { flex: 1; display: flex; flex-direction: column; align-items: center; gap: 6px; min-width: 28px; }
    .bar-fill {
      width: 100%; max-width: 34px; border-radius: 6px 6px 2px 2px;
      background: linear-gradient(180deg, #D4AF37, #38BDF8); min-height: 4px; transition: 0.2s;
    }
    .bar-val { font-size: 10px; color: var(--muted); font-weight: 700; }
    .bar-lbl { font-size: 10px; color: var(--muted); white-space: nowrap; }

    .progress-track { height: 8px; background: rgba(148,163,184,0.16); border-radius: 999px; overflow: hidden; margin-top: 6px; }
    .progress-bar { height: 100%; background: linear-gradient(90deg, #10B981, #38BDF8); border-radius: 999px; }
    .log-pre {
      background: #070D1D; border: 1px solid var(--border); border-radius: 10px;
      padding: 14px; font-family: Consolas, monospace; font-size: 12px; color: #CBD5E1;
      max-height: 380px; overflow: auto; white-space: pre-wrap; word-break: break-word;
    }
    @media (max-width: 720px) {
      .grid-2 { grid-template-columns: 1fr; }
      .wrap { padding: 14px; }
    }
  </style>
</head>
<body>
  <header class="topbar">
    <div class="brand">
      <div>
        <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
          <h1>KMC System Monitor &amp; Analytics</h1>
          <span class="brand-badge">LEVEL 1 ONLY</span>
          <span class="pill <?= $isLocalhost ? 'warn' : 'ok' ?>"><?= $isLocalhost ? 'Local XAMPP Dev' : 'Hostinger Live' ?></span>
        </div>
        <small>Signed in as <?= e($u['name'] ?? $u['email']) ?> &bull; <?= date('M j, Y g:i A') ?> (Asia/Manila)</small>
      </div>
    </div>
    <div class="top-actions">
      <a class="btn" href="?export=diagnostics_json">Download Diagnostics JSON</a>
      <a class="btn" href="?tab=<?= e($activeTab) ?>">Refresh</a>
      <a class="btn btn-gold" href="portal_select.php">&larr; Back to Portal Hub</a>
    </div>
  </header>

  <main class="wrap">
    <?php if ($flashMsg !== ''): ?>
      <div class="flash <?= $flashType === 'err' ? 'err' : '' ?>"><?= e($flashMsg) ?></div>
    <?php endif; ?>

    <nav class="tabs">
      <a class="tab <?= $activeTab === 'overview' ? 'active' : '' ?>" href="?tab=overview">Overview &amp; Health</a>
      <a class="tab <?= $activeTab === 'logs' ? 'active' : '' ?>" href="?tab=logs">Per-App Action Logs (<?= count($unifiedLogs) ?>)</a>
      <a class="tab <?= $activeTab === 'analytics' ? 'active' : '' ?>" href="?tab=analytics">Product Analytics (OpenPanel)</a>
      <a class="tab <?= $activeTab === 'security' ? 'active' : '' ?>" href="?tab=security">Security &amp; Rate Limits<?= $activeLockouts > 0 ? " ({$activeLockouts})" : '' ?></a>
      <a class="tab <?= $activeTab === 'maintenance' ? 'active' : '' ?>" href="?tab=maintenance">Maintenance &amp; Error Logs</a>
      <a class="tab <?= $activeTab === 'openpanel' ? 'active' : '' ?>" href="?tab=openpanel">OpenPanel Setup</a>
    </nav>

    <?php if ($activeTab === 'overview'): ?>
      <section class="kpi-grid">
        <div class="kpi">
          <label>System Health Score</label>
          <div class="val" style="color: <?= $healthScore >= 80 ? '#10B981' : ($healthScore >= 60 ? '#F59E0B' : '#F87171') ?>;"><?= $healthScore ?>%</div>
          <div class="sub"><?= $healthyDbs ?>/<?= count($dbProbes) ?> DBs online &bull; <?= $passedSec ?>/<?= count($securityChecks) ?> security checks</div>
        </div>
        <div class="kpi">
          <label>Actions Logged (24h)</label>
          <div class="val"><?= number_format($actions24h) ?></div>
          <div class="sub"><?= number_format(count($unifiedLogs)) ?> total recent events across all apps</div>
        </div>
        <div class="kpi">
          <label>Analytics Events (7d)</label>
          <div class="val"><?= number_format($anStats['total_7d']) ?></div>
          <div class="sub"><?= number_format($anStats['sessions_7d']) ?> unique sessions &bull; <?= $anStats['mobile_pct'] ?>% mobile</div>
        </div>
        <div class="kpi">
          <label>Active Brute-Force Lockouts</label>
          <div class="val" style="color: <?= $activeLockouts > 0 ? '#F87171' : '#10B981' ?>;"><?= $activeLockouts ?></div>
          <div class="sub">5 failed logins / 15 min throttle</div>
        </div>
        <div class="kpi">
          <label>Server Disk Used</label>
          <div class="val"><?= $diskUsedPct ?>%</div>
          <div class="sub"><?= round($diskFree / 1073741824, 1) ?> GB free of <?= round($diskTotal / 1073741824, 1) ?> GB</div>
        </div>
      </section>

      <div class="grid-2">
        <div class="card">
          <div class="card-head">
            <h2>Live Database Health Monitor</h2>
            <span class="pill <?= $healthyDbs === count($dbProbes) ? 'ok' : 'warn' ?>"><?= $healthyDbs ?>/<?= count($dbProbes) ?> Healthy</span>
          </div>
          <div class="table-scroll">
            <table>
              <thead><tr><th>Database</th><th>Status</th><th>Latency</th><th>Tables</th><th>Size</th></tr></thead>
              <tbody>
                <?php foreach ($dbProbes as $db): ?>
                  <tr>
                    <td>
                      <b><?= e($db['label']) ?></b><br>
                      <small style="color:var(--muted);"><?= e($db['db_name']) ?></small>
                      <?php if (!$db['ok'] && $db['error'] !== ''): ?>
                        <div style="color:#FCA5A5;font-size:11px;margin-top:2px;"><?= e($db['error']) ?></div>
                      <?php endif; ?>
                    </td>
                    <td><span class="pill <?= $db['ok'] ? 'ok' : 'err' ?>"><?= $db['ok'] ? 'Online' : 'Offline' ?></span></td>
                    <td><?= $db['ms'] ?> ms</td>
                    <td><?= number_format($db['tables']) ?> <small style="color:var(--muted);">(<?= number_format($db['rows']) ?> rows)</small></td>
                    <td><?= $db['mb'] ?> MB</td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>

        <div class="card">
          <div class="card-head">
            <h2>Security &amp; Runtime Posture</h2>
            <span class="pill">PHP <?= e(PHP_VERSION) ?></span>
          </div>
          <div class="table-scroll">
            <table>
              <thead><tr><th>Check</th><th>Status</th><th>Details</th></tr></thead>
              <tbody>
                <?php foreach ($securityChecks as $sc): ?>
                  <tr>
                    <td><b><?= e($sc['label']) ?></b></td>
                    <td><span class="pill <?= $sc['ok'] ? 'ok' : 'warn' ?>"><?= $sc['ok'] ? 'PASS' : 'REVIEW' ?></span></td>
                    <td style="color:var(--muted);font-size:12px;"><?= e($sc['detail']) ?></td>
                  </tr>
                <?php endforeach; ?>
                <tr>
                  <td><b>PHP Memory Usage</b></td>
                  <td><span class="pill ok">OK</span></td>
                  <td style="color:var(--muted);font-size:12px;"><?= $memUsedMb ?> MB used / <?= e($memLimit) ?> limit</td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>
      </div>

      <div class="card">
        <div class="card-head">
          <h2>Activity Volume by Application</h2>
          <a class="btn btn-sm" href="?tab=logs">Open Full Per-App Logs &rarr;</a>
        </div>
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(175px,1fr));gap:10px;">
          <?php foreach ($appMeta as $k => $m): $cnt = $appLogCounts[$k] ?? 0; ?>
            <a href="?tab=logs&amp;app=<?= e($k) ?>" style="text-decoration:none;color:inherit;background:#0B132B;border:1px solid var(--border);border-radius:10px;padding:12px 14px;display:block;">
              <div style="display:flex;align-items:center;justify-content:space-between;">
                <span style="font-size:12px;font-weight:700;color:<?= e($m['color']) ?>;"><?= e($m['label']) ?></span>
                <span style="font-size:16px;font-weight:900;"><?= $cnt ?></span>
              </div>
              <div style="font-size:11px;color:var(--muted);margin-top:4px;">View application logs &rarr;</div>
            </a>
          <?php endforeach; ?>
        </div>
      </div>

    <?php elseif ($activeTab === 'logs'): ?>
      <div class="card">
        <div class="card-head">
          <h2>Unified Per-Application Action &amp; Audit Logs</h2>
          <div style="display:flex;gap:8px;flex-wrap:wrap;">
            <a class="btn btn-sm btn-gold" href="?export=logs_csv&amp;app=<?= urlencode($filterApp) ?>&amp;q=<?= urlencode($filterQ) ?>">Export CSV</a>
          </div>
        </div>

        <form method="get" class="filter-bar">
          <input type="hidden" name="tab" value="logs">
          <select name="app">
            <option value="all" <?= $filterApp === 'all' ? 'selected' : '' ?>>All Applications (<?= count($unifiedLogs) ?>)</option>
            <?php foreach ($appMeta as $k => $m): ?>
              <option value="<?= e($k) ?>" <?= $filterApp === $k ? 'selected' : '' ?>><?= e($m['label']) ?> (<?= $appLogCounts[$k] ?? 0 ?>)</option>
            <?php endforeach; ?>
          </select>
          <input class="input" type="text" name="q" value="<?= e($filterQ) ?>" placeholder="Search actor, action, IP, details..." style="min-width:250px;flex:1;">
          <select name="limit">
            <?php foreach ([50, 150, 300, 500] as $lim): ?>
              <option value="<?= $lim ?>" <?= $logLimit === $lim ? 'selected' : '' ?>>Show <?= $lim ?></option>
            <?php endforeach; ?>
          </select>
          <button class="btn btn-gold" type="submit">Filter</button>
          <?php if ($filterApp !== 'all' || $filterQ !== ''): ?>
            <a class="btn" href="?tab=logs">Reset</a>
          <?php endif; ?>
        </form>

        <div class="table-scroll">
          <table>
            <thead>
              <tr><th>Timestamp</th><th>Application</th><th>User / Actor</th><th>Action</th><th>Details</th><th>IP</th></tr>
            </thead>
            <tbody>
              <?php $shown = array_slice($filteredLogs, 0, $logLimit); ?>
              <?php if (empty($shown)): ?>
                <tr><td colspan="6" style="text-align:center;color:var(--muted);padding:26px;">No matching log records found.</td></tr>
              <?php else: ?>
                <?php foreach ($shown as $lg): $am = $appMeta[$lg['app']] ?? ['label' => $lg['app'], 'color' => '#94A3B8']; ?>
                  <tr>
                    <td style="white-space:nowrap;color:var(--muted);font-size:12px;"><?= e($lg['ts']) ?></td>
                    <td><span class="pill" style="color:<?= e($am['color']) ?>;border-color:<?= e($am['color']) ?>44;background:<?= e($am['color']) ?>18;"><?= e($am['label']) ?></span></td>
                    <td><b><?= e($lg['actor']) ?></b></td>
                    <td><?= e($lg['action']) ?></td>
                    <td style="color:var(--muted);max-width:360px;word-break:break-word;"><?= e($lg['details']) ?></td>
                    <td style="font-family:Consolas,monospace;font-size:12px;color:var(--muted);"><?= e($lg['ip']) ?></td>
                  </tr>
                <?php endforeach; ?>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </div>

    <?php elseif ($activeTab === 'analytics'): ?>
      <section class="kpi-grid">
        <div class="kpi"><label>Page Views (7d)</label><div class="val"><?= number_format($anStats['pageviews_7d']) ?></div><div class="sub">Across Website &amp; Ecosystem</div></div>
        <div class="kpi"><label>Unique Sessions (7d)</label><div class="val"><?= number_format($anStats['sessions_7d']) ?></div><div class="sub">Anonymous session tracking</div></div>
        <div class="kpi"><label>Feature / CTA Clicks (7d)</label><div class="val"><?= number_format($anStats['clicks_7d']) ?></div><div class="sub">Buttons, menus, modals</div></div>
        <div class="kpi"><label>Form Submissions (7d)</label><div class="val"><?= number_format($anStats['forms_7d']) ?></div><div class="sub">Inquiries, quotes, logins</div></div>
        <div class="kpi"><label>OpenPanel Bridge</label><div class="val" style="font-size:18px;color:<?= $openPanelCfg['enabled'] ? '#10B981' : '#F59E0B' ?>;"><?= $openPanelCfg['enabled'] ? 'Connected' : 'Self-Hosted Only' ?></div><div class="sub"><a href="?tab=openpanel" style="color:#38BDF8;">Configure OpenPanel &rarr;</a></div></div>
      </section>

      <div class="card">
        <div class="card-head">
          <h2>14-Day Traffic &amp; Feature Activity Trend</h2>
          <span class="pill">Live Telemetry</span>
        </div>
        <div class="bar-chart">
          <?php foreach ($anStats['daily'] as $d):
            $hPct = $maxDailyEvents > 0 ? max(4, (int)round(($d['events'] / $maxDailyEvents) * 130)) : 4;
          ?>
            <div class="bar-col" title="<?= e($d['date']) ?>: <?= $d['events'] ?> events, <?= $d['sessions'] ?> sessions">
              <div class="bar-val"><?= $d['events'] ?></div>
              <div class="bar-fill" style="height:<?= $hPct ?>px;"></div>
              <div class="bar-lbl"><?= e($d['label']) ?></div>
            </div>
          <?php endforeach; ?>
        </div>
      </div>

      <div class="grid-2">
        <div class="card">
          <div class="card-head"><h2>Website Conversion &amp; Drop-Off Funnel (30d)</h2><span class="pill">OpenPanel-Style</span></div>
          <?php
            $fv = max(1, $anStats['funnel']['visits']);
            $fcPct = (int)round(($anStats['funnel']['cta_clicks'] / $fv) * 100);
            $fiPct = (int)round(($anStats['funnel']['inquiries'] / $fv) * 100);
          ?>
          <div style="margin-bottom:14px;">
            <div style="display:flex;justify-content:space-between;font-size:13px;"><b>1. Website Visitors</b><span><?= number_format($anStats['funnel']['visits']) ?> sessions (100%)</span></div>
            <div class="progress-track"><div class="progress-bar" style="width:100%;"></div></div>
          </div>
          <div style="margin-bottom:14px;">
            <div style="display:flex;justify-content:space-between;font-size:13px;"><b>2. Engaged / CTA Clicks</b><span><?= number_format($anStats['funnel']['cta_clicks']) ?> sessions (<?= $fcPct ?>%)</span></div>
            <div class="progress-track"><div class="progress-bar" style="width:<?= min(100, $fcPct) ?>%;"></div></div>
          </div>
          <div>
            <div style="display:flex;justify-content:space-between;font-size:13px;"><b>3. Form / Inquiry Submitted</b><span><?= number_format($anStats['funnel']['inquiries']) ?> sessions (<?= $fiPct ?>%)</span></div>
            <div class="progress-track"><div class="progress-bar" style="width:<?= min(100, $fiPct) ?>%;"></div></div>
          </div>
        </div>

        <div class="card">
          <div class="card-head"><h2>Usage by Application (30d)</h2><span class="pill">Multi-App</span></div>
          <div class="table-scroll">
            <table>
              <thead><tr><th>Application</th><th>Events</th><th>Unique Sessions</th></tr></thead>
              <tbody>
                <?php if (empty($anStats['by_app'])): ?>
                  <tr><td colspan="3" style="color:var(--muted);text-align:center;">No telemetry recorded yet. Visit KMC Website or Portal Hub to populate live data.</td></tr>
                <?php else: foreach ($anStats['by_app'] as $row): $am = $appMeta[$row['app_key']] ?? ['label' => $row['app_key'], 'color' => '#94A3B8']; ?>
                  <tr>
                    <td><span class="pill" style="color:<?= e($am['color']) ?>;border-color:<?= e($am['color']) ?>44;background:<?= e($am['color']) ?>18;"><?= e($am['label']) ?></span></td>
                    <td><b><?= number_format((int)$row['hits']) ?></b></td>
                    <td><?= number_format((int)$row['uniq']) ?></td>
                  </tr>
                <?php endforeach; endif; ?>
              </tbody>
            </table>
          </div>
        </div>
      </div>

      <div class="grid-2">
        <div class="card">
          <div class="card-head"><h2>Top Pages (30d)</h2></div>
          <div class="table-scroll">
            <table>
              <thead><tr><th>Path</th><th>App</th><th>Views</th><th>Unique</th></tr></thead>
              <tbody>
                <?php if (empty($anStats['top_pages'])): ?>
                  <tr><td colspan="4" style="color:var(--muted);text-align:center;">No page views yet.</td></tr>
                <?php else: foreach ($anStats['top_pages'] as $tp): ?>
                  <tr>
                    <td style="font-family:Consolas,monospace;font-size:12px;"><?= e($tp['page_path']) ?></td>
                    <td><?= e($appMeta[$tp['app_key']]['label'] ?? $tp['app_key']) ?></td>
                    <td><b><?= number_format((int)$tp['hits']) ?></b></td>
                    <td><?= number_format((int)$tp['uniq']) ?></td>
                  </tr>
                <?php endforeach; endif; ?>
              </tbody>
            </table>
          </div>
        </div>

        <div class="card">
          <div class="card-head"><h2>Top Clicked Features &amp; Buttons (30d)</h2></div>
          <div class="table-scroll">
            <table>
              <thead><tr><th>Feature / Button</th><th>Event</th><th>Clicks</th></tr></thead>
              <tbody>
                <?php if (empty($anStats['top_features'])): ?>
                  <tr><td colspan="3" style="color:var(--muted);text-align:center;">No feature click events yet.</td></tr>
                <?php else: foreach ($anStats['top_features'] as $tf): ?>
                  <tr>
                    <td><b><?= e($tf['element_label']) ?></b></td>
                    <td style="color:var(--muted);font-size:12px;"><?= e($tf['event_name']) ?></td>
                    <td><b><?= number_format((int)$tf['hits']) ?></b></td>
                  </tr>
                <?php endforeach; endif; ?>
              </tbody>
            </table>
          </div>
        </div>
      </div>

      <div class="card">
        <div class="card-head"><h2>Live Event Stream (Latest 25)</h2></div>
        <div class="table-scroll">
          <table>
            <thead><tr><th>Time</th><th>Event</th><th>App</th><th>Path / Feature</th><th>User</th><th>Device</th></tr></thead>
            <tbody>
              <?php if (empty($anStats['recent_events'])): ?>
                <tr><td colspan="6" style="color:var(--muted);text-align:center;">Waiting for live events...</td></tr>
              <?php else: foreach ($anStats['recent_events'] as $ev): ?>
                <tr>
                  <td style="white-space:nowrap;color:var(--muted);font-size:12px;"><?= e($ev['created_at']) ?></td>
                  <td><span class="pill"><?= e($ev['event_name']) ?></span></td>
                  <td><?= e($appMeta[$ev['app_key']]['label'] ?? $ev['app_key']) ?></td>
                  <td style="font-size:12px;"><?= e(($ev['element_label'] ? $ev['element_label'] . ' — ' : '') . $ev['page_path']) ?></td>
                  <td><?= e($ev['user_name'] ?: 'Visitor') ?></td>
                  <td style="color:var(--muted);font-size:12px;"><?= e($ev['device_type'] . ' / ' . $ev['browser']) ?></td>
                </tr>
              <?php endforeach; endif; ?>
            </tbody>
          </table>
        </div>
      </div>

    <?php elseif ($activeTab === 'security'): ?>
      <div class="grid-2">
        <div class="card">
          <div class="card-head">
            <h2>Brute-Force Rate-Limit Lockouts</h2>
            <form method="post" onsubmit="return confirm('Clear all active login rate-limit trackers?');">
              <input type="hidden" name="csrf" value="<?= e($csrfToken) ?>">
              <input type="hidden" name="mon_action" value="clear_all_rl">
              <button class="btn btn-sm btn-danger" type="submit">Clear All Lockouts</button>
            </form>
          </div>
          <div class="table-scroll">
            <table>
              <thead><tr><th>Bucket Hash</th><th>Attempts</th><th>Status</th><th>Updated</th><th>Action</th></tr></thead>
              <tbody>
                <?php if (empty($rlEntries)): ?>
                  <tr><td colspan="5" style="color:var(--muted);text-align:center;padding:20px;">No active brute-force lockouts or recent failed login bursts.</td></tr>
                <?php else: foreach ($rlEntries as $rl): ?>
                  <tr>
                    <td style="font-family:Consolas,monospace;font-size:11px;"><?= e(substr($rl['file'], 0, 14)) ?>...</td>
                    <td><b><?= $rl['attempts'] ?></b> / 5</td>
                    <td>
                      <?php if ($rl['locked']): ?>
                        <span class="pill err">LOCKED (<?= $rl['remaining_min'] ?>m left)</span>
                      <?php else: ?>
                        <span class="pill warn">Tracking</span>
                      <?php endif; ?>
                    </td>
                    <td style="font-size:12px;color:var(--muted);"><?= e($rl['updated_at']) ?></td>
                    <td>
                      <form method="post">
                        <input type="hidden" name="csrf" value="<?= e($csrfToken) ?>">
                        <input type="hidden" name="mon_action" value="unlock_rl_file">
                        <input type="hidden" name="rl_file" value="<?= e($rl['file']) ?>">
                        <button class="btn btn-sm" type="submit">Unlock</button>
                      </form>
                    </td>
                  </tr>
                <?php endforeach; endif; ?>
              </tbody>
            </table>
          </div>
        </div>

        <div class="card">
          <div class="card-head"><h2>Recent Authenticated Logins (Ecosystem)</h2></div>
          <div class="table-scroll">
            <table>
              <thead><tr><th>User</th><th>Role</th><th>Status</th><th>Last Login</th></tr></thead>
              <tbody>
                <?php if (empty($recentLogins)): ?>
                  <tr><td colspan="4" style="color:var(--muted);text-align:center;">No login timestamps recorded.</td></tr>
                <?php else: foreach ($recentLogins as $rl): ?>
                  <tr>
                    <td><b><?= e($rl['full_name']) ?></b><br><small style="color:var(--muted);"><?= e($rl['email']) ?></small></td>
                    <td><span class="pill"><?= e(strtoupper((string)$rl['role'])) ?></span></td>
                    <td><span class="pill <?= !empty($rl['is_active']) ? 'ok' : 'err' ?>"><?= !empty($rl['is_active']) ? 'Active' : 'Disabled' ?></span></td>
                    <td style="font-size:12px;color:var(--muted);"><?= e($rl['last_login_at']) ?></td>
                  </tr>
                <?php endforeach; endif; ?>
              </tbody>
            </table>
          </div>
        </div>
      </div>

    <?php elseif ($activeTab === 'maintenance'): ?>
      <div class="grid-2">
        <div class="card">
          <div class="card-head"><h2>Database Storage Breakdown (Top 15 Tables)</h2></div>
          <div class="table-scroll">
            <table>
              <thead><tr><th>Table Name</th><th>Approx Rows</th><th>Size (MB)</th></tr></thead>
              <tbody>
                <?php foreach ($ecoTables as $tb): ?>
                  <tr>
                    <td style="font-family:Consolas,monospace;font-size:12px;"><?= e($tb['TABLE_NAME']) ?></td>
                    <td><?= number_format((int)$tb['TABLE_ROWS']) ?></td>
                    <td><b><?= e((string)$tb['size_mb']) ?> MB</b></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>

        <div class="card">
          <div class="card-head"><h2>One-Click Maintenance Tools</h2></div>
          <div style="display:flex;flex-direction:column;gap:14px;">
            <form method="post" style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;background:#0B132B;padding:14px;border-radius:10px;border:1px solid var(--border);">
              <input type="hidden" name="csrf" value="<?= e($csrfToken) ?>">
              <input type="hidden" name="mon_action" value="prune_analytics">
              <div style="flex:1;min-width:200px;">
                <b>Prune Old Analytics Events</b><br>
                <small style="color:var(--muted);">Keep `kmc_analytics_events` fast and lean on Hostinger.</small>
              </div>
              <select name="prune_days">
                <option value="30">Older than 30 days</option>
                <option value="90" selected>Older than 90 days</option>
                <option value="180">Older than 180 days</option>
              </select>
              <button class="btn btn-danger btn-sm" type="submit">Prune</button>
            </form>

            <div style="display:flex;gap:10px;align-items:center;justify-content:space-between;flex-wrap:wrap;background:#0B132B;padding:14px;border-radius:10px;border:1px solid var(--border);">
              <div>
                <b>Export Full Diagnostics Snapshot (JSON)</b><br>
                <small style="color:var(--muted);">Server health, DB latency, security checks, and 7-day metrics.</small>
              </div>
              <a class="btn btn-gold btn-sm" href="?export=diagnostics_json">Download JSON</a>
            </div>
          </div>
        </div>
      </div>

      <div class="card">
        <div class="card-head">
          <h2>PHP Error Log Viewer (Last 100 Lines)</h2>
          <span class="pill"><?= e($errorLogPath ?: 'Not configured') ?></span>
        </div>
        <?php if (empty($errorLogLines)): ?>
          <div style="color:var(--muted);font-size:13px;">No PHP error log entries found (or log file is empty/unreadable).</div>
        <?php else: ?>
          <pre class="log-pre"><?= e(implode("\n", $errorLogLines)) ?></pre>
        <?php endif; ?>
      </div>

    <?php elseif ($activeTab === 'openpanel'): ?>
      <div class="grid-2">
        <div class="card">
          <div class="card-head">
            <h2>OpenPanel Integration Settings</h2>
            <span class="pill <?= $openPanelCfg['enabled'] ? 'ok' : 'warn' ?>"><?= $openPanelCfg['enabled'] ? 'Enabled' : 'Not Connected' ?></span>
          </div>
          <p style="font-size:13px;color:var(--muted);margin-top:0;">
            KMC already records first-party analytics locally in MySQL (100% free on Hostinger). You can <b>optionally</b> also connect
            <a href="https://github.com/Openpanel-dev/openpanel" target="_blank" rel="noopener" style="color:#38BDF8;">OpenPanel (github.com/Openpanel-dev/openpanel)</a>
            to stream the exact same visitor, CTA, and feature events to your OpenPanel Cloud or self-hosted OpenPanel dashboard.
          </p>
          <form method="post" style="display:flex;flex-direction:column;gap:12px;">
            <input type="hidden" name="csrf" value="<?= e($csrfToken) ?>">
            <input type="hidden" name="mon_action" value="save_openpanel">

            <label style="display:flex;align-items:center;gap:8px;font-size:13px;font-weight:700;cursor:pointer;">
              <input type="checkbox" name="openpanel_enabled" value="1" <?= $openPanelCfg['enabled'] ? 'checked' : '' ?> style="width:16px;height:16px;">
              Enable OpenPanel Event Forwarding
            </label>

            <div>
              <label style="display:block;font-size:12px;color:var(--muted);margin-bottom:4px;">OpenPanel Client ID</label>
              <input class="input" type="text" name="openpanel_client_id" value="<?= e($openPanelCfg['client_id']) ?>" placeholder="e.g. op_client_xxxxxxxxx" style="width:100%;">
            </div>

            <div>
              <label style="display:block;font-size:12px;color:var(--muted);margin-bottom:4px;">OpenPanel API Endpoint URL</label>
              <input class="input" type="url" name="openpanel_api_url" value="<?= e($openPanelCfg['api_url']) ?>" placeholder="https://api.openpanel.dev" style="width:100%;">
            </div>

            <div>
              <button class="btn btn-gold" type="submit">Save OpenPanel Settings</button>
            </div>
          </form>
        </div>

        <div class="card">
          <div class="card-head"><h2>How to Connect OpenPanel</h2></div>
          <ol style="font-size:13px;color:#CBD5E1;padding-left:18px;line-height:1.75;margin-top:0;">
            <li>Create a free project at <b>openpanel.dev</b> (or self-host from <code>github.com/Openpanel-dev/openpanel</code> on a Docker VPS).</li>
            <li>Copy your project's <b>Client ID</b> from OpenPanel Settings &rarr; Clients.</li>
            <li>Paste the Client ID on the left, check <b>Enable OpenPanel Event Forwarding</b>, and click <b>Save</b>.</li>
            <li>Every page that includes <code>/KMC_ECO_System/shared/kmc_telemetry.js</code> will automatically stream <code>page_view</code>, <code>cta_consultation_click</code>, <code>feature_click</code>, and <code>form_submit</code> events to both KMC's built-in dashboard and OpenPanel!</li>
          </ol>
          <div style="margin-top:12px;">
            <div style="font-size:12px;color:var(--muted);margin-bottom:6px;"><b>Custom Event Helper (usable in any KMC page JS):</b></div>
            <pre class="log-pre" style="max-height:120px;">window.kmcTrack('proposal_exported', 'PDF Download', { ref: 'KMC-2026' });</pre>
          </div>
        </div>
      </div>
    <?php endif; ?>
  </main>

  <script defer src="../shared/kmc_telemetry.js"></script>
</body>
</html>
