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
$isLocalhost = in_array($serverHost, ['localhost', '127.0.0.1', '::1'])
    || strpos($serverHost, 'localhost:') === 0
    || strpos($serverHost, '127.0.0.1:') === 0
    || (php_sapi_name() === 'cli' && (stripos(PHP_OS, 'WIN') !== false || is_dir('C:\\xampp')));

if ($isLocalhost) {
    // Local XAMPP Database Configuration for Generic Demo Company Inventory
    define('DB_HOST', '127.0.0.1');
    define('DB_NAME', 'kmc_demo_inventory');
    define('DB_USER', 'root');
    define('DB_PASS', '');
} else {
    // Hostinger (kmcastillo.com) Production Database Configuration for Demo Company Inventory
    define('DB_HOST', '127.0.0.1');
    define('DB_NAME', getenv('DEMO_DB_NAME') ?: 'u893272946_KMC_DB_Demo');
    define('DB_USER', getenv('DEMO_DB_USER') ?: 'u893272946_KMC_Demo');
    define('DB_PASS', getenv('DEMO_DB_PASS') ?: 'Concrete.Demo2026!');
}

if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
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
        try {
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
        } catch (Throwable $connErr) {
            // Auto-create database on Localhost XAMPP if it does not exist yet
            $rootPdo = new PDO('mysql:host='.DB_HOST.';charset=utf8mb4', DB_USER, DB_PASS, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION
            ]);
            $rootPdo->exec('CREATE DATABASE IF NOT EXISTS `'.DB_NAME.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
            $rootPdo = null;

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
        }
        try {
            $pdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci");
            $pdo->exec("SET time_zone = '+08:00'");
        } catch (Throwable $e) {}
        ensure_user_schema($pdo);
    }
    return $pdo;
}

function ensure_user_schema(PDO $pdo): void {
    if (!empty($_SESSION['demo_schema_v2_checked'])) {
        return;
    }
    try {
        // 1. Ensure all core tables exist automatically
        $coreTables = [
            "CREATE TABLE IF NOT EXISTS companies (
                id INT AUTO_INCREMENT PRIMARY KEY,
                code VARCHAR(30) NOT NULL UNIQUE,
                name VARCHAR(120) NOT NULL,
                description VARCHAR(255) NULL,
                logo VARCHAR(255) NULL,
                subscription_plan ENUM('Basic','Premium','Custom') NOT NULL DEFAULT 'Custom',
                plan_status ENUM('Active','Suspended','Trial','Expired') NOT NULL DEFAULT 'Active',
                max_branches INT NOT NULL DEFAULT 25,
                max_users INT NOT NULL DEFAULT 50,
                ai_enabled TINYINT(1) NOT NULL DEFAULT 1,
                apk_enabled TINYINT(1) NOT NULL DEFAULT 1,
                subscription_expires_at DATE NULL,
                license_notes VARCHAR(255) NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            "CREATE TABLE IF NOT EXISTS branches (
                id INT AUTO_INCREMENT PRIMARY KEY,
                company_id INT NOT NULL,
                code VARCHAR(30) NOT NULL UNIQUE,
                name VARCHAR(120) NOT NULL,
                address TEXT NULL,
                phone VARCHAR(50) NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY (company_id) REFERENCES companies(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            "CREATE TABLE IF NOT EXISTS users (
                id INT AUTO_INCREMENT PRIMARY KEY,
                name VARCHAR(120) NOT NULL,
                username VARCHAR(60) NOT NULL UNIQUE,
                email VARCHAR(150) NULL,
                password VARCHAR(255) NOT NULL,
                role ENUM('Admin','Staff') NOT NULL DEFAULT 'Staff',
                access_type VARCHAR(40) NOT NULL DEFAULT 'Full_Access',
                permissions TEXT NULL,
                company_id INT NULL,
                branch_id INT NULL,
                status ENUM('Active','Inactive') NOT NULL DEFAULT 'Active',
                current_session_id VARCHAR(128) NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY (company_id) REFERENCES companies(id) ON DELETE SET NULL,
                FOREIGN KEY (branch_id) REFERENCES branches(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            "CREATE TABLE IF NOT EXISTS items (
                id INT AUTO_INCREMENT PRIMARY KEY,
                sku VARCHAR(60) NOT NULL UNIQUE,
                category VARCHAR(60) NOT NULL DEFAULT 'general',
                brand VARCHAR(80) NOT NULL,
                tire_size VARCHAR(60) NOT NULL,
                model_pattern VARCHAR(120) NOT NULL,
                unit VARCHAR(20) NOT NULL DEFAULT 'pcs',
                srp_price DECIMAL(12,2) NULL DEFAULT NULL,
                dealer_price DECIMAL(12,2) NULL DEFAULT NULL,
                reorder_level INT NOT NULL DEFAULT 5,
                image_url VARCHAR(255) NULL,
                specification TEXT NULL,
                description TEXT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            "CREATE TABLE IF NOT EXISTS branch_inventory (
                id INT AUTO_INCREMENT PRIMARY KEY,
                branch_id INT NOT NULL,
                item_id INT NOT NULL,
                quantity INT NOT NULL DEFAULT 0,
                beginning_quantity INT NOT NULL DEFAULT 0,
                reorder_level INT NOT NULL DEFAULT 5,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uq_branch_item (branch_id, item_id),
                FOREIGN KEY (branch_id) REFERENCES branches(id) ON DELETE CASCADE,
                FOREIGN KEY (item_id) REFERENCES items(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            "CREATE TABLE IF NOT EXISTS movements (
                id INT AUTO_INCREMENT PRIMARY KEY,
                branch_id INT NOT NULL,
                item_id INT NOT NULL,
                movement_type ENUM('IN','OUT','TRANSFER_DISPATCH','TRANSFER_RECEIVE','ADJUSTMENT') NOT NULL,
                quantity INT NOT NULL,
                balance_before INT NOT NULL DEFAULT 0,
                balance_after INT NOT NULL DEFAULT 0,
                reference_no VARCHAR(80) NULL,
                po_number VARCHAR(80) NULL,
                attachment_path VARCHAR(255) NULL,
                party_name VARCHAR(150) NULL,
                remarks TEXT NULL,
                transaction_date DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                created_by INT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY (branch_id) REFERENCES branches(id) ON DELETE CASCADE,
                FOREIGN KEY (item_id) REFERENCES items(id) ON DELETE CASCADE,
                FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            "CREATE TABLE IF NOT EXISTS transfers (
                id INT AUTO_INCREMENT PRIMARY KEY,
                transfer_ref VARCHAR(60) NOT NULL UNIQUE,
                from_branch_id INT NOT NULL,
                to_branch_id INT NOT NULL,
                status ENUM('In Transit','Received','Cancelled') NOT NULL DEFAULT 'In Transit',
                notes TEXT NULL,
                dispatched_by INT NULL,
                dispatched_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                received_by INT NULL,
                received_at DATETIME NULL,
                cancelled_by INT NULL,
                cancelled_at DATETIME NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY (from_branch_id) REFERENCES branches(id) ON DELETE CASCADE,
                FOREIGN KEY (to_branch_id) REFERENCES branches(id) ON DELETE CASCADE,
                FOREIGN KEY (dispatched_by) REFERENCES users(id) ON DELETE SET NULL,
                FOREIGN KEY (received_by) REFERENCES users(id) ON DELETE SET NULL,
                FOREIGN KEY (cancelled_by) REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            "CREATE TABLE IF NOT EXISTS transfer_items (
                id INT AUTO_INCREMENT PRIMARY KEY,
                transfer_id INT NOT NULL,
                item_id INT NOT NULL,
                quantity INT NOT NULL,
                FOREIGN KEY (transfer_id) REFERENCES transfers(id) ON DELETE CASCADE,
                FOREIGN KEY (item_id) REFERENCES items(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            "CREATE TABLE IF NOT EXISTS stock_adjustments (
                id INT AUTO_INCREMENT PRIMARY KEY,
                adjustment_no VARCHAR(60) NOT NULL UNIQUE,
                branch_id INT NOT NULL,
                item_id INT NOT NULL,
                adjustment_type ENUM('ADD','DEDUCT','SET') NOT NULL,
                quantity INT NOT NULL,
                reason TEXT NOT NULL,
                status ENUM('Pending','Approved','Rejected') NOT NULL DEFAULT 'Pending',
                requested_by INT NOT NULL,
                requested_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                approved_by INT NULL,
                admin_notes TEXT NULL,
                reviewed_at DATETIME NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY (branch_id) REFERENCES branches(id) ON DELETE CASCADE,
                FOREIGN KEY (item_id) REFERENCES items(id) ON DELETE CASCADE,
                FOREIGN KEY (requested_by) REFERENCES users(id) ON DELETE CASCADE,
                FOREIGN KEY (approved_by) REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            "CREATE TABLE IF NOT EXISTS audit_logs (
                id INT AUTO_INCREMENT PRIMARY KEY,
                user_id INT NULL,
                branch_id INT NULL,
                action VARCHAR(120) NOT NULL,
                details TEXT NULL,
                ip_address VARCHAR(45) NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL,
                FOREIGN KEY (branch_id) REFERENCES branches(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            "CREATE TABLE IF NOT EXISTS user_biometric_devices (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            "CREATE TABLE IF NOT EXISTS admin_alert_devices (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        ];

        foreach ($coreTables as $sql) {
            $pdo->exec($sql);
        }

        // 2. Seed / Update Super Admin Owner accounts: kmc_demo & kmc_admin (password: Demo.KMC026!)
        $ownerHash = password_hash('Demo.KMC026!', PASSWORD_DEFAULT);
        $stUpsertOwner = $pdo->prepare("
            INSERT INTO users (name, username, password, role, access_type, company_id, branch_id, status)
            VALUES (?, ?, ?, 'Admin', 'Super_Admin', NULL, NULL, 'Active')
            ON DUPLICATE KEY UPDATE
                name = VALUES(name),
                password = VALUES(password),
                role = 'Admin',
                access_type = 'Super_Admin',
                company_id = NULL,
                branch_id = NULL,
                status = 'Active'
        ");
        $stUpsertOwner->execute(['KM Castillo Owner', 'kmc_demo', $ownerHash]);
        $stUpsertOwner->execute(['KM Castillo Owner', 'kmc_admin', $ownerHash]);

        $ownerId = (int)$pdo->query("SELECT id FROM users WHERE username = 'kmc_demo' LIMIT 1")->fetchColumn();

        // 3. Seed Demo Company, its 3 Branches, and 38 Multi-Industry Products
        $seedFile = __DIR__ . '/includes/branch_inventory_seed_data.php';
        if (is_file($seedFile)) {
            require_once $seedFile;
            if (function_exists('sync_official_branch_inventory')) {
                sync_official_branch_inventory($pdo, $ownerId ?: null);
            }
        }

        $demoCompId = (int)$pdo->query("SELECT id FROM companies WHERE code = 'DEMO' LIMIT 1")->fetchColumn();

        // 4. Seed / Update Client Owner: admin_demo (password: adminDemo.kmc!)
        $demoAdminHash = password_hash('adminDemo.kmc!', PASSWORD_DEFAULT);
        $pdo->prepare("
            INSERT INTO users (name, username, password, role, access_type, company_id, branch_id, status)
            VALUES ('Demo Company Owner', 'admin_demo', ?, 'Admin', 'Company_Admin', NULL, NULL, 'Active')
            ON DUPLICATE KEY UPDATE
                name = 'Demo Company Owner',
                password = VALUES(password),
                role = 'Admin',
                access_type = 'Company_Admin',
                company_id = NULL,
                status = 'Active'
        ")->execute([$demoAdminHash]);

        // 5. Seed Branch Staff Accounts for Demo Company (password: staff123)
        if ($demoCompId > 0) {
            $branchMap = [];
            foreach ($pdo->query("SELECT id, code FROM branches WHERE company_id = {$demoCompId}")->fetchAll() as $br) {
                $branchMap[$br['code']] = (int)$br['id'];
            }
            $staffHash = password_hash('staff123', PASSWORD_DEFAULT);
            $demoStaff = [
                ['Demo Main HQ Staff',      'staff_demo',       $demoCompId, $branchMap['DEMO-MAIN']  ?? null],
                ['Demo North Hub Staff',    'staff_demo_north', $demoCompId, $branchMap['DEMO-NORTH'] ?? null],
                ['Demo South Branch Staff', 'staff_demo_south', $demoCompId, $branchMap['DEMO-SOUTH'] ?? null],
            ];
            $stStaff = $pdo->prepare("
                INSERT INTO users (name, username, password, role, access_type, company_id, branch_id, status)
                VALUES (?, ?, ?, 'Staff', 'Full_Access', ?, ?, 'Active')
                ON DUPLICATE KEY UPDATE
                    name = VALUES(name),
                    company_id = VALUES(company_id),
                    branch_id = VALUES(branch_id),
                    status = 'Active'
            ");
            foreach ($demoStaff as $ds) {
                $stStaff->execute([$ds[0], $ds[1], $staffHash, $ds[2], $ds[3]]);
            }
        }

        $_SESSION['demo_schema_v2_checked'] = true;
    } catch (Throwable $e) {
        // Ignore if tables not created yet
    }
}

function is_superadmin(): bool {
    $u = current_user();
    if (strtolower($u['role'] ?? '') !== 'admin') {
        return false;
    }
    if (in_array($u['username'] ?? '', ['admin_demo', 'admin_tire'], true) || ($u['access_type'] ?? '') === 'Company_Admin') {
        return false;
    }
    if (in_array($u['username'] ?? '', ['kmc_demo', 'kmc_admin', 'admin'], true) || !empty($u['is_superadmin'])) {
        return true;
    }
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
            'company_name'       => 'Demo Company',
            'company_code'       => 'DEMO',
            'plan'               => 'Custom',
            'plan_title'         => 'Custom Enterprise Plan',
            'status'             => 'Active',
            'max_branches'       => 25,
            'max_users'          => 50,
            'ai_enabled'         => 1,
            'apk_enabled'        => 1,
            'transfers_enabled'  => 1,
            'multi_company'      => 1,
            'is_master'          => false,
            'expires_at'         => null
        ];
    }

    $plan = $c['subscription_plan'] ?? 'Custom';
    $status = $c['plan_status'] ?? 'Active';

    $maxBranches = (int)($c['max_branches'] ?? ($plan === 'Basic' ? 1 : ($plan === 'Premium' ? 5 : 999)));
    $maxUsers = (int)($c['max_users'] ?? ($plan === 'Basic' ? 2 : ($plan === 'Premium' ? 10 : 999)));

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
    if ($role === 'Admin' || $accessType === 'Reports_Only' || !$json) {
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

function ensure_demo_sso_bridge(): void {
    // Auto-bridge when launched from KMC HRIS portal_select.php
    if (!empty($_SESSION['user']) && empty($_SESSION['user']['username']) && !empty($_SESSION['user']['email'])) {
        try {
            $pdo = db();
            $hrisRole = strtolower((string)($_SESSION['user']['role'] ?? 'employee'));
            $targetUsername = ($hrisRole === 'admin') ? 'kmc_demo' : 'admin_demo';
            $st = $pdo->prepare("SELECT * FROM users WHERE username = ? LIMIT 1");
            $st->execute([$targetUsername]);
            $demoAcc = $st->fetch();
            if ($demoAcc) {
                $sid = session_id() ?: bin2hex(random_bytes(16));
                $_SESSION['auth_session_id'] = $sid;
                $pdo->prepare("UPDATE users SET current_session_id = ? WHERE id = ?")->execute([$sid, (int)$demoAcc['id']]);
                $_SESSION['user']['demo_uid']     = (int)$demoAcc['id'];
                $_SESSION['user']['username']     = $demoAcc['username'];
                $_SESSION['user']['access_type']  = $demoAcc['access_type'];
                $_SESSION['user']['permissions']  = default_user_permissions('Admin', $demoAcc['access_type']);
                $_SESSION['user']['company_id']   = null;
                $_SESSION['user']['branch_id']    = null;
                $_SESSION['user']['company_name'] = 'Demo Company';
                $_SESSION['user']['branch_name']  = 'All Company Branches';
                $_SESSION['fresh_login']          = true;
                $_SESSION['last_activity_time']   = time();
            }
        } catch (Throwable $e) {}
    }
}

function logged_in(): bool {
    ensure_demo_sso_bridge();
    return !empty($_SESSION['user']['id']);
}

function current_user(): array {
    ensure_demo_sso_bridge();
    return $_SESSION['user'] ?? [];
}

function is_admin(): bool {
    return strtolower((string)(current_user()['role'] ?? '')) === 'admin';
}

function check_concurrent_session(): void {
    if (empty($_SESSION['user']['id'])) {
        return;
    }
    // Skip concurrent kick if bridged from HRIS SSO session
    if (!empty($_SESSION['kmc_auth_hris']) || !empty($_SESSION['user']['demo_uid'])) {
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
            return;
        }

        $mySid = (string)($_SESSION['auth_session_id'] ?? '');
        if (!empty($activeSid)) {
            if ($mySid === '' || $mySid !== $activeSid) {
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
    } catch (Throwable $e) {}
}

function get_user_scope_filter(): array {
    $u = current_user();
    if (!is_admin()) {
        $uCompId = !empty($u['company_id']) ? (int)$u['company_id'] : null;
        $uBranchId = !empty($u['branch_id']) ? (int)$u['branch_id'] : null;

        if ($uCompId && !$uBranchId && !empty($_SESSION['staff_branch_filter'])) {
            $uBranchId = (int)$_SESSION['staff_branch_filter'];
        }

        return [
            'company_id' => $uCompId,
            'branch_id' => $uBranchId,
            'is_restricted' => true
        ];
    }

    if (!is_superadmin() && !empty($u['company_id'])) {
        $compAdminBranch = isset($_SESSION['admin_branch_filter']) && $_SESSION['admin_branch_filter'] !== '' ? (int)$_SESSION['admin_branch_filter'] : null;
        return [
            'company_id' => (int)$u['company_id'],
            'branch_id' => $compAdminBranch,
            'is_restricted' => true
        ];
    }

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
    if (is_admin()) return true;
    $u = current_user();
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
