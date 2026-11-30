<?php
// Set default timezone to Philippine Standard Time (PST, UTC+8)
date_default_timezone_set('Asia/Manila');

// Production security: never expose raw stack traces or database errors to visitors
ini_set('display_errors', '0');
ini_set('log_errors', '1');

// Security headers against Clickjacking, MIME sniffing, and XSS
if (!headers_sent()) {
    header('X-Frame-Options: SAMEORIGIN');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('X-XSS-Protection: 1; mode=block');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header("Content-Security-Policy: frame-ancestors 'self'; object-src 'none'; base-uri 'self';");
}

// Auto-detect Localhost (XAMPP) vs Production (Hostinger - kmcastillo.com)
$serverHost = strtolower($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? 'localhost');
$isLocalhost = in_array($serverHost, ['localhost', '127.0.0.1', '::1']) || strpos($serverHost, 'localhost:') === 0 || strpos($serverHost, '127.0.0.1:') === 0;

if ($isLocalhost) {
    // Local XAMPP Dev/Staging Mirror Database Configuration
    define('DB_HOST', '127.0.0.1');
    define('DB_NAME', 'kmc_tire_dev');
    define('DB_USER', 'root');
    define('DB_PASS', '');
} else {
    // Hostinger (kmcastillo.com) Production Database Configuration
    define('DB_HOST', '127.0.0.1');
    define('DB_NAME', getenv('DB_NAME') ?: 'u893272946_KMC_DB_Tire');
    define('DB_USER', getenv('DB_USER') ?: 'u893272946_KMC_Tire');
    define('DB_PASS', getenv('DB_PASS') ?: 'Concrete.Pancake2026!');
}

if (session_status() === PHP_SESSION_NONE) {
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['SERVER_PORT'] ?? '') == 443) || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.cookie_httponly', '1');
    ini_set('session.cookie_lifetime', '0');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'domain'   => '',
        'secure'   => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax'
    ]);
    session_start();
}

// Restore Tire Inventory user session if Portal Hub (portal_select.php) overwrote $_SESSION['user'] with HRIS fields
if (!empty($_SESSION['tire_portal_user']) && is_array($_SESSION['tire_portal_user'])) {
    $tpu = $_SESSION['tire_portal_user'];
    if (empty($_SESSION['user']['access_type']) || empty($_SESSION['user']['username'])) {
        $_SESSION['user'] = array_merge($_SESSION['user'] ?? [], [
            'id'           => (int)($tpu['id'] ?? ($_SESSION['user']['id'] ?? 0)),
            'username'     => (string)($tpu['username'] ?? ''),
            'name'         => (string)($tpu['name'] ?? ($_SESSION['user']['name'] ?? '')),
            'role'         => (string)($tpu['role'] ?? 'Staff'),
            'access_type'  => (string)($tpu['access_type'] ?? 'Full_Access'),
            'company_id'   => $tpu['company_id'] ?? null,
            'branch_id'    => $tpu['branch_id'] ?? null,
            'company_name' => (string)($tpu['company_name'] ?? 'All Companies'),
            'branch_name'  => (string)($tpu['branch_name'] ?? ''),
        ]);
    }
}

// Inactivity auto-logout guard (2 hours)
if (!empty($_SESSION['user']['id'])) {
    $now = time();
    $maxIdle = 7200; // 2 hours idle timeout
    if (isset($_SESSION['last_activity_time']) && ($now - (int)$_SESSION['last_activity_time'] > $maxIdle)) {
        try {
            log_audit('Session timeout', $_SESSION['user']['branch_id'] ?? null, 'Auto logged out due to inactivity');
        } catch (Throwable $e) {}
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
        }
        session_destroy();
        header('Location: login.php?reason=timeout');
        exit;
    }
    $_SESSION['last_activity_time'] = $now;
}

function db(): PDO {
    static $pdo;
    if (!$pdo) {
        $pdo = new PDO(
            'mysql:host='.DB_HOST.';dbname='.DB_NAME.';charset=utf8mb4',
            DB_USER,
            DB_PASS,
            [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
                PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci"
            ]
        );
        try {
            $pdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci");
            $pdo->exec("SET time_zone = '+08:00'");
        } catch (Throwable $e) {}
        ensure_user_schema($pdo);
    }
    return $pdo;
}

function ensure_user_schema(PDO $pdo): void {
    if (!empty($_SESSION['schema_v12_checked'])) {
        return;
    }
    try {
        // Biometric login devices table (Mobile & Tablet Fingerprint / Face Unlock + APK BiometricPrompt)
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS user_biometric_devices (
                id INT AUTO_INCREMENT PRIMARY KEY,
                user_id INT NOT NULL,
                device_id VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
                token_hash VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
                cred_id VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL,
                device_name VARCHAR(120) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                last_used_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uq_user_device (user_id, device_id),
                INDEX idx_device_id (device_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        // Admin alert devices (For background lock-screen notifications when app is closed / logged out)
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS admin_alert_devices (
                id INT AUTO_INCREMENT PRIMARY KEY,
                user_id INT NULL,
                device_id VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
                device_type VARCHAR(40) NOT NULL DEFAULT 'android_apk',
                device_name VARCHAR(120) NULL,
                push_endpoint TEXT NULL,
                push_keys TEXT NULL,
                is_active TINYINT(1) NOT NULL DEFAULT 1,
                last_seen_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_alert_device (device_id),
                INDEX idx_user_id (user_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
        try {
            $pdo->exec("ALTER TABLE user_biometric_devices CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        } catch (Throwable $e) {}

        // Users columns
        $cols = $pdo->query("SHOW COLUMNS FROM users")->fetchAll(PDO::FETCH_COLUMN);
        if ($cols) {
            if (!in_array('email', $cols, true)) {
                $pdo->exec("ALTER TABLE users ADD COLUMN email VARCHAR(150) NULL AFTER username");
            }
            if (!in_array('access_type', $cols, true)) {
                $pdo->exec("ALTER TABLE users ADD COLUMN access_type VARCHAR(40) NOT NULL DEFAULT 'Full_Access' AFTER role");
            }
            if (!in_array('permissions', $cols, true)) {
                $pdo->exec("ALTER TABLE users ADD COLUMN permissions TEXT NULL AFTER access_type");
            }
            if (!in_array('status', $cols, true)) {
                $pdo->exec("ALTER TABLE users ADD COLUMN status ENUM('Active','Inactive') NOT NULL DEFAULT 'Active' AFTER branch_id");
            }
            if (!in_array('current_session_id', $cols, true)) {
                $pdo->exec("ALTER TABLE users ADD COLUMN current_session_id VARCHAR(128) NULL AFTER status");
            }
        }

        // Movements columns (Purchase Order Number & Photo Attachment Path)
        $movCols = $pdo->query("SHOW COLUMNS FROM movements")->fetchAll(PDO::FETCH_COLUMN);
        if ($movCols) {
            if (!in_array('po_number', $movCols, true)) {
                $pdo->exec("ALTER TABLE movements ADD COLUMN po_number VARCHAR(80) NULL AFTER reference_no");
            }
            if (!in_array('attachment_path', $movCols, true)) {
                $pdo->exec("ALTER TABLE movements ADD COLUMN attachment_path VARCHAR(255) NULL AFTER po_number");
            }
        }

        // Items Catalog columns & Pricing Synchronization
        $tireSyncFile = __DIR__ . '/includes/tire_pricing_sync.php';
        if (is_file($tireSyncFile)) {
            require_once $tireSyncFile;
            if (function_exists('sync_tire_catalog_pricing')) {
                sync_tire_catalog_pricing($pdo);
            }
        }

        // Companies columns
        $compCols = $pdo->query("SHOW COLUMNS FROM companies")->fetchAll(PDO::FETCH_COLUMN);
        if ($compCols) {
            if (!in_array('subscription_plan', $compCols, true)) {
                $pdo->exec("ALTER TABLE companies ADD COLUMN subscription_plan ENUM('Basic','Premium','Custom') NOT NULL DEFAULT 'Premium' AFTER logo");
            }
            if (!in_array('plan_status', $compCols, true)) {
                $pdo->exec("ALTER TABLE companies ADD COLUMN plan_status ENUM('Active','Suspended','Trial','Expired') NOT NULL DEFAULT 'Active' AFTER subscription_plan");
            }
            if (!in_array('max_branches', $compCols, true)) {
                $pdo->exec("ALTER TABLE companies ADD COLUMN max_branches INT NOT NULL DEFAULT 5 AFTER plan_status");
            }
            if (!in_array('max_users', $compCols, true)) {
                $pdo->exec("ALTER TABLE companies ADD COLUMN max_users INT NOT NULL DEFAULT 10 AFTER max_branches");
            }
            if (!in_array('ai_enabled', $compCols, true)) {
                $pdo->exec("ALTER TABLE companies ADD COLUMN ai_enabled TINYINT(1) NOT NULL DEFAULT 1 AFTER max_users");
            }
            if (!in_array('apk_enabled', $compCols, true)) {
                $pdo->exec("ALTER TABLE companies ADD COLUMN apk_enabled TINYINT(1) NOT NULL DEFAULT 1 AFTER ai_enabled");
            }
            if (!in_array('subscription_expires_at', $compCols, true)) {
                $pdo->exec("ALTER TABLE companies ADD COLUMN subscription_expires_at DATE NULL AFTER apk_enabled");
            }
            if (!in_array('license_notes', $compCols, true)) {
                $pdo->exec("ALTER TABLE companies ADD COLUMN license_notes VARCHAR(255) NULL AFTER subscription_expires_at");
            }
        }

        // 1. Seed Super Admin Owner: kmc_admin ONLY if not yet present (TIRE-G2: never overwrite existing password!)
        $stOwnerCheck = $pdo->prepare("SELECT id FROM users WHERE username IN ('kmc_admin', 'admin') ORDER BY (username = 'kmc_admin') DESC LIMIT 1");
        $stOwnerCheck->execute();
        $ownerId = $stOwnerCheck->fetchColumn();

        if (!$ownerId) {
            $ownerHash = password_hash('Tire.KMC026!', PASSWORD_DEFAULT);
            $pdo->prepare("INSERT INTO users (name, username, password, role, access_type, company_id, branch_id, status) VALUES ('KM Castillo Owner', 'kmc_admin', ?, 'Admin', 'Super_Admin', NULL, NULL, 'Active')")
                ->execute([$ownerHash]);
        }

        // 2. Clean up previous test admin accounts if present
        $pdo->exec("DELETE FROM users WHERE username IN ('admin_sunmaru', 'admin_marpe', 'admin_cmr8')");

        // 3. Seed Client Owner: admin_tire ONLY if not yet present (TIRE-G2: never overwrite existing password!)
        $stCheck = $pdo->prepare("SELECT id FROM users WHERE username = 'admin_tire'");
        $stCheck->execute();
        $tireAdminId = $stCheck->fetchColumn();

        if (!$tireAdminId) {
            $tireHash = password_hash('adminTire.kmc!', PASSWORD_DEFAULT);
            $pdo->prepare("INSERT INTO users (name, username, password, role, access_type, company_id, branch_id, status) VALUES ('Tire Business Owner', 'admin_tire', ?, 'Admin', 'Company_Admin', NULL, NULL, 'Active')")
                ->execute([$tireHash]);
        }

        // 4. Migrate & Synchronize Official Company Branches:
        //    MARPE: MARPE BLDG TMAPUA, MARPE BLDG YUSECO
        //    CMR8: CMR8 MAIN MORONG, CMR8 MAIN DINALUPIHAN
        //    SUN MARU: SUN MARU MAIN STA. CRUZ, SUN MARU N.E BRANCH, SUN MARU N.E WAREHOUSE
        $compMap = [];
        foreach ($pdo->query("SELECT id, UPPER(code) AS ucode FROM companies")->fetchAll() as $cr) {
            $compMap[$cr['ucode']] = (int)$cr['id'];
        }

        if (!empty($compMap)) {
            $legacyRenames = [
                ['old_code' => 'SM-MAIN',  'old_name' => 'Sun Maru - Main Store',        'new_code' => 'SM-STACRUZ',      'name' => 'SUN MARU MAIN STA. CRUZ', 'address' => 'Santa Cruz, Manila'],
                ['old_code' => 'SM-BR2',   'old_name' => 'Sun Maru - Valenzuela Branch', 'new_code' => 'SM-NE-BR',        'name' => 'SUN MARU N.E BRANCH',     'address' => 'Nueva Ecija'],
                ['old_code' => 'MP-MAIN',  'old_name' => 'Marpe - Central Hub',          'new_code' => 'MP-TMAPUA',       'name' => 'MARPE BLDG TMAPUA',       'address' => 'T. Mapua St., Santa Cruz, Manila'],
                ['old_code' => 'MP-BR2',   'old_name' => 'Marpe - Caloocan Store',       'new_code' => 'MP-YUSECO',       'name' => 'MARPE BLDG YUSECO',       'address' => 'Yuseco St., Santa Cruz, Manila'],
                ['old_code' => 'CMR-MAIN', 'old_name' => 'CMR8 - Main Warehouse',        'new_code' => 'CMR-MORONG',      'name' => 'CMR8 MAIN MORONG',        'address' => 'Morong, Bataan'],
                ['old_code' => 'CMR-BR2',  'old_name' => 'CMR8 - Manila Branch',         'new_code' => 'CMR-DINALUPIHAN', 'name' => 'CMR8 MAIN DINALUPIHAN',   'address' => 'Dinalupihan, Bataan']
            ];
            $stRename = $pdo->prepare("UPDATE branches SET code = ?, name = ?, address = ? WHERE code = ? OR name = ?");
            foreach ($legacyRenames as $lr) {
                $stRename->execute([$lr['new_code'], $lr['name'], $lr['address'], $lr['old_code'], $lr['old_name']]);
            }

            $officialBranches = [];
            if (!empty($compMap['SUNMARU'])) {
                $officialBranches[] = [$compMap['SUNMARU'], 'SM-STACRUZ', 'SUN MARU MAIN STA. CRUZ', 'Santa Cruz, Manila', '0917-100-0001'];
                $officialBranches[] = [$compMap['SUNMARU'], 'SM-NE-BR',   'SUN MARU N.E BRANCH',     'Nueva Ecija',        '0917-100-0002'];
                $officialBranches[] = [$compMap['SUNMARU'], 'SM-NE-WH',   'SUN MARU N.E WAREHOUSE',  'Nueva Ecija Warehouse', '0917-100-0003'];
            }
            if (!empty($compMap['MARPE'])) {
                $officialBranches[] = [$compMap['MARPE'], 'MP-TMAPUA', 'MARPE BLDG TMAPUA', 'T. Mapua St., Santa Cruz, Manila', '0918-200-0001'];
                $officialBranches[] = [$compMap['MARPE'], 'MP-YUSECO', 'MARPE BLDG YUSECO', 'Yuseco St., Santa Cruz, Manila',   '0918-200-0002'];
            }
            if (!empty($compMap['CMR8'])) {
                $officialBranches[] = [$compMap['CMR8'], 'CMR-MORONG',      'CMR8 MAIN MORONG',      'Morong, Bataan',      '0919-300-0001'];
                $officialBranches[] = [$compMap['CMR8'], 'CMR-DINALUPIHAN', 'CMR8 MAIN DINALUPIHAN', 'Dinalupihan, Bataan', '0919-300-0002'];
            }

            $stUpsertB = $pdo->prepare("INSERT INTO branches (company_id, code, name, address, phone) VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE name = VALUES(name), address = VALUES(address)");
            foreach ($officialBranches as $ob) {
                $stUpsertB->execute($ob);
            }

            // Ensure Sun Maru branches have initial sample TIRE-* inventory if not yet initialized
            $smBIds = $pdo->query("SELECT id FROM branches WHERE code IN ('SM-STACRUZ', 'SM-NE-BR', 'SM-NE-WH')")->fetchAll(PDO::FETCH_COLUMN);
            $smItems = $pdo->query("SELECT id, reorder_level FROM items WHERE sku LIKE 'TIRE-%'")->fetchAll();
            if ($smBIds && $smItems) {
                $stCheckInv = $pdo->prepare("SELECT COUNT(*) FROM branch_inventory WHERE branch_id = ? AND item_id = ?");
                $stInsInv = $pdo->prepare("INSERT INTO branch_inventory (branch_id, item_id, quantity, beginning_quantity, reorder_level) VALUES (?, ?, ?, ?, ?)");
                $stInsBegMov = $pdo->prepare("INSERT INTO movements (branch_id, item_id, movement_type, quantity, balance_before, balance_after, reference_no, party_name, remarks, transaction_date, created_by) VALUES (?, ?, 'IN', ?, 0, ?, 'BEG-INV', 'Initial Setup', 'Beginning Inventory Entry', NOW(), ?)");
                foreach ($smBIds as $bId) {
                    foreach ($smItems as $itm) {
                        $stCheckInv->execute([(int)$bId, (int)$itm['id']]);
                        if (!$stCheckInv->fetchColumn()) {
                            $initQ = 20;
                            $stInsInv->execute([(int)$bId, (int)$itm['id'], $initQ, $initQ, (int)($itm['reorder_level'] ?? 5)]);
                            $stInsBegMov->execute([(int)$bId, (int)$itm['id'], $initQ, $initQ, $ownerId ?: null]);
                        }
                    }
                }
            }

            // 5. Seed & synchronize all 1,861 official branch products (Tires + Batteries, Rims, Tubes, Flaps, Recaps, Motorcycle Tires, Valves/Weights/Patches)
            $seedFile = __DIR__ . '/includes/branch_inventory_seed_data.php';
            if (is_file($seedFile)) {
                require_once $seedFile;
                if (function_exists('sync_official_branch_inventory')) {
                    sync_official_branch_inventory($pdo, $ownerId ? (int)$ownerId : null);
                }
            }
        }

        // Update Marpe company logo to the new marpe.png asset and remove old marpe_* logo files
        $pdo->exec("UPDATE companies SET logo = 'assets/images/marpe.png' WHERE UPPER(code) = 'MARPE' OR UPPER(name) LIKE '%MARPE%' OR logo LIKE '%marpe_%'");
        foreach (['marpe_badge.png', 'marpe_cropped.png', 'marpe_logo.png', 'marpe_logo.svg', 'marpe_transparent.png'] as $oldMarpeLogo) {
            $oldLogoPath = __DIR__ . '/assets/images/' . $oldMarpeLogo;
            if (is_file($oldLogoPath)) {
                @unlink($oldLogoPath);
            }
        }

        // Sync APK launcher icons from assets/images/logo.png
        $apkSyncScript = __DIR__ . '/android_apk/sync_logo_icons.php';
        if (is_file($apkSyncScript)) {
            require_once $apkSyncScript;
            if (function_exists('sync_kmc_apk_logo_icons')) {
                sync_kmc_apk_logo_icons();
            }
        }

        $_SESSION['schema_v12_checked'] = true;
    } catch (Throwable $e) {
        // Ignore if tables not created yet
    }
}

function is_superadmin(): bool {
    $u = current_user();
    if (($u['role'] ?? '') !== 'Admin') {
        return false;
    }
    // Company admin 'admin_tire' or users marked as Company_Admin are strictly not superadmins
    if (($u['username'] ?? '') === 'admin_tire' || ($u['access_type'] ?? '') === 'Company_Admin') {
        return false;
    }
    // Master Provider / Overall Owner username 'kmc_admin' or explicitly flagged as Super_Admin
    if (($u['username'] ?? '') === 'kmc_admin' || ($u['username'] ?? '') === 'admin' || ($u['access_type'] ?? '') === 'Super_Admin' || !empty($u['is_superadmin'])) {
        return true;
    }
    // Company admins with an assigned company are not superadmins
    if (!empty($u['company_id'])) {
        return false;
    }
    return true;
}

function get_active_company_plan(?int $companyId = null): array {
    static $planCache = [];
    $pdo = db();

    if ($companyId === null) {
        $u = current_user();
        $scope = get_user_scope_filter();
        $companyId = $scope['company_id'] ?? $u['company_id'] ?? null;
    }

    if (!$companyId) {
        // Unscoped SuperAdmin view: All features unlocked for master platform administration
        return [
            'company_id'         => 0,
            'company_name'       => 'KM Castillo (System Owner)',
            'company_code'       => 'MASTER',
            'plan'               => 'Owner',
            'plan_title'         => '👑 System Owner / Master Provider',
            'status'             => 'Active',
            'max_branches'       => 9999,
            'max_users'          => 9999,
            'ai_enabled'         => 1,
            'apk_enabled'        => 1,
            'transfers_enabled'  => 1,
            'multi_company'      => 1,
            'is_master'          => true,
            'expires_at'         => null
        ];
    }

    if (isset($planCache[$companyId])) {
        return $planCache[$companyId];
    }

    try {
        $st = $pdo->prepare('SELECT id, name, code, subscription_plan, plan_status, max_branches, max_users, ai_enabled, apk_enabled, subscription_expires_at, license_notes FROM companies WHERE id = ?');
        $st->execute([$companyId]);
        $c = $st->fetch();
    } catch (Throwable $e) {
        $c = null;
    }

    if (!$c) {
        return [
            'company_id'         => $companyId,
            'company_name'       => 'Unknown Company',
            'company_code'       => 'UNK',
            'plan'               => 'Basic',
            'plan_title'         => 'Basic Plan',
            'status'             => 'Active',
            'max_branches'       => 1,
            'max_users'          => 2,
            'ai_enabled'         => 0,
            'apk_enabled'        => 0,
            'transfers_enabled'  => 0,
            'multi_company'      => 0,
            'is_master'          => false,
            'expires_at'         => null
        ];
    }

    $plan = $c['subscription_plan'] ?? 'Basic';
    $status = $c['plan_status'] ?? 'Active';

    // Tier defaults if not customized
    $maxBranches = (int)($c['max_branches'] ?? ($plan === 'Basic' ? 1 : ($plan === 'Premium' ? 5 : 999)));
    $maxUsers = (int)($c['max_users'] ?? ($plan === 'Basic' ? 2 : ($plan === 'Premium' ? 10 : 999)));

    // Capabilities based on tier:
    $ai = ($plan !== 'Basic') && !empty($c['ai_enabled']);
    $apk = ($plan !== 'Basic') && !empty($c['apk_enabled']);
    $transfers = ($plan !== 'Basic');
    $multiComp = ($plan === 'Custom');

    $res = [
        'company_id'         => (int)$c['id'],
        'company_name'       => $c['name'],
        'company_code'       => $c['code'],
        'plan'               => $plan,
        'plan_title'         => ($plan === 'Basic' ? 'Basic Plan' : ($plan === 'Premium' ? 'Premium Plan' : 'Custom Enterprise Plan')),
        'status'             => $status,
        'max_branches'       => $maxBranches,
        'max_users'          => $maxUsers,
        'ai_enabled'         => $ai ? 1 : 0,
        'apk_enabled'        => $apk ? 1 : 0,
        'transfers_enabled'  => $transfers ? 1 : 0,
        'multi_company'      => $multiComp ? 1 : 0,
        'is_master'          => false,
        'expires_at'         => $c['subscription_expires_at'] ?? null,
        'notes'              => $c['license_notes'] ?? null
    ];

    $planCache[$companyId] = $res;
    return $res;
}

function company_can(string $featureKey, ?int $companyId = null): bool {
    if (is_superadmin()) {
        return true;
    }
    $info = get_active_company_plan($companyId);
    if (($info['status'] ?? 'Active') !== 'Active') {
        return false;
    }
    switch ($featureKey) {
        case 'transfers':
            return !empty($info['transfers_enabled']);
        case 'ai_advisor':
            return !empty($info['ai_enabled']);
        case 'apk':
            return !empty($info['apk_enabled']);
        case 'multi_company':
            return !empty($info['multi_company']);
        default:
            return true;
    }
}

function default_user_permissions(string $role = 'Staff', string $accessType = 'Full_Access'): array {
    if ($role === 'Admin' || $accessType === 'Company_Admin') {
        return [
            'catalog'     => 1,
            'stock_in'    => 1,
            'stock_out'   => 1,
            'transfers'   => 1,
            'adjustments' => 1,
            'reports'     => 1
        ];
    }
    if ($accessType === 'Reports_Only') {
        return [
            'catalog'     => 0,
            'stock_in'    => 0,
            'stock_out'   => 0,
            'transfers'   => 0,
            'adjustments' => 0,
            'reports'     => 1
        ];
    }
    return [
        'catalog'     => 1,
        'stock_in'    => 1,
        'stock_out'   => 1,
        'transfers'   => 1,
        'adjustments' => 1,
        'reports'     => 1
    ];
}

function parse_user_permissions(?string $json, string $role = 'Staff', string $accessType = 'Full_Access'): array {
    $defaults = default_user_permissions($role, $accessType);
    if ($role === 'Admin') {
        return $defaults;
    }
    if ($accessType === 'Reports_Only') {
        return $defaults;
    }
    if (!$json) {
        return $defaults;
    }
    $decoded = json_decode($json, true);
    if (!is_array($decoded)) {
        return $defaults;
    }
    foreach ($defaults as $k => $v) {
        $defaults[$k] = !empty($decoded[$k]) ? 1 : 0;
    }
    return $defaults;
}

function user_can(string $permKey): bool {
    if (is_admin()) {
        return true;
    }
    $u = current_user();
    $perms = $u['permissions'] ?? default_user_permissions($u['role'] ?? 'Staff', $u['access_type'] ?? 'Full_Access');
    if (is_string($perms)) {
        $perms = parse_user_permissions($perms, $u['role'] ?? 'Staff', $u['access_type'] ?? 'Full_Access');
    }
    return !empty($perms[$permKey]);
}

function h($v): string {
    return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
}

function logged_in(): bool {
    return !empty($_SESSION['user']['id']);
}

function current_user(): array {
    return $_SESSION['user'] ?? [];
}

function is_admin(): bool {
    return (current_user()['role'] ?? '') === 'Admin';
}

function check_concurrent_session(): void {
    if (empty($_SESSION['user']['id'])) {
        return;
    }
    static $checkedOnce = false;
    if ($checkedOnce) return;
    $checkedOnce = true;

    try {
        $pdo = db();
        try {
            $st = $pdo->prepare("SELECT current_session_id FROM users WHERE id = ?");
            $st->execute([(int)$_SESSION['user']['id']]);
            $activeSid = $st->fetchColumn();
        } catch (Throwable $colErr) {
            // Self-heal: ensure column exists if migration didn't run yet
            try {
                $pdo->exec("ALTER TABLE users ADD COLUMN current_session_id VARCHAR(128) NULL AFTER status");
                $st = $pdo->prepare("SELECT current_session_id FROM users WHERE id = ?");
                $st->execute([(int)$_SESSION['user']['id']]);
                $activeSid = $st->fetchColumn();
            } catch (Throwable $e2) {
                return;
            }
        }

        $mySid = (string)($_SESSION['auth_session_id'] ?? '');

        // If the database has an active session ID for this user:
        if (!empty($activeSid)) {
            // If this device's auth_session_id is empty OR does not match the active session in DB:
            if ($mySid === '' || $mySid !== $activeSid) {
                // Another device logged in: terminate this previous session
                try {
                    log_audit('Concurrent logout', $_SESSION['user']['branch_id'] ?? null, 'Signed out automatically: account logged in from another device');
                } catch (Throwable $e) {}

                $_SESSION = [];
                if (ini_get('session.use_cookies')) {
                    $p = session_get_cookie_params();
                    setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
                }
                session_destroy();

                $isAjax = (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') 
                          || isset($_GET['ajax_notifications']) 
                          || isset($_GET['is_ajax']);

                if ($isAjax) {
                    header('Content-Type: application/json; charset=UTF-8');
                    http_response_code(401);
                    echo json_encode([
                        'success' => false,
                        'logged_out' => true,
                        'reason' => 'concurrent_login',
                        'message' => 'You were automatically logged out because your account was signed in on another device.'
                    ]);
                    exit;
                }

                $script = basename($_SERVER['SCRIPT_NAME'] ?? '');
                if ($script === 'login.php') {
                    return;
                }

                header('Location: login.php?reason=concurrent_login');
                exit;
            }
        } else {
            // Database has no current_session_id yet (e.g. legacy session or first visit).
            // Claim this session as active so subsequent logins elsewhere will kick this device.
            $newSid = $mySid !== '' ? $mySid : session_id();
            if (empty($newSid)) {
                $newSid = bin2hex(random_bytes(32));
            }
            $_SESSION['auth_session_id'] = $newSid;
            $pdo->prepare("UPDATE users SET current_session_id = ? WHERE id = ?")->execute([$newSid, (int)$_SESSION['user']['id']]);
        }
    } catch (Throwable $e) {}
}

function require_login(): void {
    if (!logged_in()) {
        header('Location: login.php');
        exit;
    }
    check_concurrent_session();
}

function require_admin(): void {
    require_login();
    if (!is_admin()) {
        http_response_code(403);
        flash('Access denied. Administrator privileges required.');
        header('Location: index.php');
        exit;
    }
}

function flash($msg = null) {
    if ($msg !== null) {
        $_SESSION['flash'] = $msg;
        return;
    }
    $m = $_SESSION['flash'] ?? '';
    unset($_SESSION['flash']);
    return $m;
}

function csrf_field(): string {
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return '<input type="hidden" name="csrf" value="'.h($_SESSION['csrf']).'">';
}

function verify_csrf(): void {
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        if (!hash_equals($_SESSION['csrf'] ?? '', $_POST['csrf'] ?? '')) {
            http_response_code(403);
            exit('Invalid security token. Please refresh the page and try again.');
        }
    }
}

function log_audit(string $action, ?int $branchId = null, ?string $details = null): void {
    try {
        $uId = $_SESSION['user']['id'] ?? null;
        $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
        $bId = $branchId ?? ($_SESSION['user']['branch_id'] ?? null);
        $stmt = db()->prepare('INSERT INTO audit_logs (user_id, branch_id, action, details, ip_address) VALUES (?, ?, ?, ?, ?)');
        $stmt->execute([$uId, $bId, $action, $details, $ip]);
    } catch (Throwable $e) {
        // Silently prevent logging failures from blocking critical flows
    }
}

// User active location helpers:
function get_user_scope_filter(): array {
    $u = current_user();
    if (!is_admin()) {
        $uCompId = !empty($u['company_id']) ? (int)$u['company_id'] : null;
        $uBranchId = !empty($u['branch_id']) ? (int)$u['branch_id'] : null;

        // If user is assigned to an entire company (branch_id is null), allow filtering within that company's branches
        if ($uCompId && !$uBranchId && !empty($_SESSION['staff_branch_filter'])) {
            $uBranchId = (int)$_SESSION['staff_branch_filter'];
        }

        return [
            'company_id' => $uCompId,
            'branch_id' => $uBranchId,
            'is_restricted' => true
        ];
    }

    // If Admin is a Company Admin (tied to a specific company):
    if (!is_superadmin() && !empty($u['company_id'])) {
        $compAdminBranch = isset($_SESSION['admin_branch_filter']) && $_SESSION['admin_branch_filter'] !== '' ? (int)$_SESSION['admin_branch_filter'] : null;
        return [
            'company_id' => (int)$u['company_id'],
            'branch_id' => $compAdminBranch,
            'is_restricted' => true
        ];
    }

    // For SuperAdmin / Master Provider: Can filter by company or branch, or view all consolidated
    $companyId = isset($_SESSION['admin_company_filter']) && $_SESSION['admin_company_filter'] !== '' ? (int)$_SESSION['admin_company_filter'] : null;
    $branchId = isset($_SESSION['admin_branch_filter']) && $_SESSION['admin_branch_filter'] !== '' ? (int)$_SESSION['admin_branch_filter'] : null;

    return [
        'company_id' => $companyId,
        'branch_id' => $branchId,
        'is_restricted' => false
    ];
}

function is_branch_allowed(PDO $pdo, int $branchId): bool {
    if ($branchId <= 0) return false;
    $u = current_user();
    // TIRE-G3: Only Super_Admin or Global Admin (company_id IS NULL) bypass branch company checks
    if (is_superadmin() || (is_admin() && empty($u['company_id']))) {
        return true;
    }
    if (!empty($u['branch_id'])) {
        return (int)$u['branch_id'] === $branchId;
    }
    if (!empty($u['company_id'])) {
        $st = $pdo->prepare('SELECT company_id FROM branches WHERE id = ?');
        $st->execute([$branchId]);
        return (int)$st->fetchColumn() === (int)$u['company_id'];
    }
    return false;
}

/**
 * TIRE-G5: Dynamic System Branding, Report Signatories & Default Reorder Settings
 * Respects Access Hierarchy:
 * - Super_Admin: can edit ALL global branding + report signatories + reorder level
 * - Company_Admin: can edit report signatories + default reorder level (global provider branding locked)
 * - Staff: read-only (no access to settings page or save endpoint)
 */
function get_tire_settings(?PDO $pdo = null): array {
    static $cached = null;
    if ($cached !== null) {
        return $cached;
    }
    $defaults = [
        'system_brand_name'     => 'KM Castillo',
        'system_subtitle'       => 'Tire Inventory System',
        'firm_name'             => 'KM CASTILLO & ASSOCIATES',
        'firm_tagline'          => 'Tax & Accounting Inventory System',
        'report_footer'         => 'KM Castillo & Associates • Tax, Accounting & Real-Time Inventory Control System',
        'signatory_1_title'     => '1. Prepared By (Inventory Officer)',
        'signatory_2_title'     => '2. Certified By (Store Branch Manager)',
        'signatory_2_name'      => '',
        'signatory_2_role'      => 'Branch Store Custodian / Operations Lead',
        'signatory_3_title'     => '3. Approved By (Tax & Accounting Advisor)',
        'signatory_3_name'      => 'KM Castillo & Associates',
        'signatory_3_role'      => 'Consultant',
        'default_reorder_level' => '5',
    ];
    try {
        $conn = $pdo ?? db();
        $conn->exec("
            CREATE TABLE IF NOT EXISTS tire_system_settings (
                setting_key VARCHAR(64) NOT NULL PRIMARY KEY,
                setting_value TEXT NOT NULL,
                updated_by INT NULL,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
        $rows = $conn->query("SELECT setting_key, setting_value FROM tire_system_settings")->fetchAll(PDO::FETCH_KEY_PAIR);
        if (is_array($rows)) {
            foreach ($defaults as $k => $v) {
                if (isset($rows[$k]) && ($k === 'signatory_2_name' || trim((string)$rows[$k]) !== '')) {
                    $defaults[$k] = (string)$rows[$k];
                }
            }
        }
    } catch (Throwable $e) {}
    $cached = $defaults;
    return $cached;
}

function save_tire_settings(PDO $pdo, array $input, bool $allowGlobalBranding, int $actorId): void {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS tire_system_settings (
            setting_key VARCHAR(64) NOT NULL PRIMARY KEY,
            setting_value TEXT NOT NULL,
            updated_by INT NULL,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
    $globalKeys = ['system_brand_name', 'system_subtitle', 'firm_name', 'firm_tagline', 'report_footer'];
    $adminKeys  = ['signatory_1_title', 'signatory_2_title', 'signatory_2_name', 'signatory_2_role', 'signatory_3_title', 'signatory_3_name', 'signatory_3_role', 'default_reorder_level'];
    $allowedKeys = $allowGlobalBranding ? array_merge($globalKeys, $adminKeys) : $adminKeys;

    $st = $pdo->prepare("
        INSERT INTO tire_system_settings (setting_key, setting_value, updated_by)
        VALUES (?, ?, ?)
        ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_by = VALUES(updated_by)
    ");
    foreach ($allowedKeys as $k) {
        if (!array_key_exists($k, $input)) continue;
        $val = trim((string)$input[$k]);
        if ($k === 'default_reorder_level') {
            $val = (string)max(0, min(9999, (int)$val));
        }
        $st->execute([$k, $val, $actorId > 0 ? $actorId : null]);
    }
}
