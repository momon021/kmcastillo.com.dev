<?php
declare(strict_types=1);

/**
 * KM Castillo - Centralized Multi-System Login Dispatcher
 * Authenticates users from the main kmcastillo.com portal and routes them
 * to their respective company inventory system based on where their account lives.
 *
 * Supports:
 *   1. 🛞 Tire Inventory (tax_accounting_inventory) - Admins, Staff, Managers
 *   2. 🏭 Main Source Inventory (u893272946_MS_DB)   - Admins, Staff, Viewers
 *   3. ➕ Easily extensible for future company inventory systems
 */

date_default_timezone_set('Asia/Manila');
ini_set('display_errors', '0');
ini_set('log_errors', '1');
if (ob_get_level() === 0) {
    ob_start();
}

$isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (($_SERVER['SERVER_PORT'] ?? '') == 443)
    || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');

function start_tire_session(bool $isHttps): void {
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    if (!headers_sent()) {
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.cookie_httponly', '1');
        ini_set('session.cookie_lifetime', '0');
        session_name('PHPSESSID');
        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => '/',
            'domain'   => '',
            'secure'   => $isHttps,
            'httponly' => true,
            'samesite' => 'Lax'
        ]);
    }
    session_start();
}

function start_gmfo_session(bool $isHttps): void {
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    if (!headers_sent()) {
        session_name('GMFOTBS_SESS');
        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => '/',
            'domain'   => '',
            'secure'   => $isHttps,
            'httponly' => true,
            'samesite' => 'Lax'
        ]);
    }
    session_start();
}

$isAjax = (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest')
    || (isset($_SERVER['CONTENT_TYPE']) && strpos($_SERVER['CONTENT_TYPE'], 'application/json') !== false);

function get_system_redirect(string $relativePath): string {
    $scriptDir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '')), '/');
    if ($scriptDir === '' || $scriptDir === '.') {
        return '/' . ltrim($relativePath, '/');
    }
    return $scriptDir . '/' . ltrim($relativePath, '/');
}

function send_response(bool $success, string $message, ?string $redirect = null, ?array $biometric = null, bool $isAjax = true): void {
    if ($redirect !== null && strpos($redirect, 'http://') !== 0 && strpos($redirect, 'https://') !== 0) {
        $redirect = get_system_redirect($redirect);
    }
    if ($isAjax) {
        while (ob_get_level() > 0) {
            @ob_end_clean();
        }
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode([
            'success'   => $success,
            'message'   => $message,
            'redirect'  => $redirect,
            'biometric' => $biometric
        ]);
        exit;
    }
    if ($success && $redirect) {
        header('Location: ' . $redirect);
        exit;
    }
    $back = (isset($_SERVER['HTTP_REFERER']) && strpos($_SERVER['HTTP_REFERER'], 'login.php') !== false) ? 'login.php' : 'login.php';
    header('Location: ' . $back . '?login_error=' . urlencode($message));
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    send_response(false, 'Invalid request method.', null, null, $isAjax);
}

$username = trim($_POST['username'] ?? '');
$password = (string)($_POST['password'] ?? '');
$isBiometricLogin = !empty($_POST['biometric_login']);
$deviceId = preg_replace('/[^a-zA-Z0-9_\-]/', '', trim($_POST['device_id'] ?? ($_COOKIE['kmc_bio_device'] ?? '')));
$bioTokenInput = trim($_POST['biometric_token'] ?? '');

if (!$isBiometricLogin && ($username === '' || $password === '')) {
    send_response(false, 'Please enter both username and password.', null, null, $isAjax);
}

// =========================================================================
// BRUTE-FORCE RATE LIMITER (5 failed attempts / 15 min per IP + username)
// =========================================================================
function kmc_rl_file(string $userKey): string {
    $ip  = (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
    $dir = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'kmc_login_rl';
    if (!is_dir($dir)) { @mkdir($dir, 0700, true); }
    return $dir . DIRECTORY_SEPARATOR . hash('sha256', $ip . '|' . strtolower(trim($userKey))) . '.json';
}
function kmc_rl_check(string $userKey): int {
    $f = kmc_rl_file($userKey);
    if (!is_file($f)) return 0;
    $d = json_decode((string)@file_get_contents($f), true);
    if (!is_array($d)) return 0;
    $now = time();
    $until = (int)($d['locked_until'] ?? 0);
    return ($until > $now) ? ($until - $now) : 0;
}
function kmc_rl_record_fail(string $userKey): void {
    $f = kmc_rl_file($userKey);
    $now = time();
    $window = 900; // 15 minutes
    $maxTries = 5;
    $d = is_file($f) ? (json_decode((string)@file_get_contents($f), true) ?: []) : [];
    $attempts = array_values(array_filter((array)($d['attempts'] ?? []), fn($ts) => ($now - (int)$ts) < $window));
    $attempts[] = $now;
    $lockedUntil = (count($attempts) >= $maxTries) ? ($now + $window) : 0;
    @file_put_contents($f, json_encode(['attempts' => $attempts, 'locked_until' => $lockedUntil]), LOCK_EX);
}
function kmc_rl_clear(string $userKey): void {
    $f = kmc_rl_file($userKey);
    if (is_file($f)) { @unlink($f); }
}

$rlKey = $isBiometricLogin ? ('bio:' . $deviceId) : $username;
$rlWaitSec = kmc_rl_check($rlKey);
if ($rlWaitSec > 0) {
    $mins = max(1, (int)ceil($rlWaitSec / 60));
    if ($isAjax) { http_response_code(429); }
    send_response(false, "Too many failed login attempts. Please wait {$mins} minute(s) before trying again.", null, null, $isAjax);
}

// =========================================================================
// REGISTERED COMPANY INVENTORY SYSTEMS
// Add future company systems to this list to automatically include them.
// =========================================================================

// 1. Database connection helper for Tire Inventory
function connect_tire_db(): ?PDO {
    static $pdo = null;
    if ($pdo !== null) return $pdo;
    try {
        $serverHost = strtolower($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? 'localhost');
        $isLocal = in_array($serverHost, ['localhost', '127.0.0.1', '::1']) || strpos($serverHost, 'localhost:') === 0 || strpos($serverHost, '127.0.0.1:') === 0;

        $prodConfigFile = __DIR__ . '/Inventory System/Tire_Inventory/config.production.php';
        $cfg = (!$isLocal && is_file($prodConfigFile)) ? require $prodConfigFile : [];

        $host = $cfg['host'] ?? '127.0.0.1';
        $name = $isLocal ? 'kmc_tire_dev' : ($cfg['name'] ?? (getenv('DB_NAME') ?: 'u893272946_KMC_DB_Tire'));
        $user = $isLocal ? 'root' : ($cfg['user'] ?? (getenv('DB_USER') ?: 'u893272946_KMC_Tire'));
        $pass = $isLocal ? '' : ($cfg['pass'] ?? (getenv('DB_PASS') ?: 'Concrete.Pancake2026!'));

        $pdo = new PDO("mysql:host={$host};dbname={$name};charset=utf8mb4", $user, $pass, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false
        ]);
        return $pdo;
    } catch (Throwable $e) {
        return null;
    }
}

// 2. Database connection helper for GMFO TBS Inventory
function connect_gmfo_db(): ?PDO {
    static $pdo = null;
    if ($pdo !== null) return $pdo;
    try {
        $serverHost = strtolower($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? 'localhost');
        $isLocal = in_array($serverHost, ['localhost', '127.0.0.1', '::1']) || strpos($serverHost, 'localhost:') === 0 || strpos($serverHost, '127.0.0.1:') === 0;

        $prodConfigFile = __DIR__ . '/Inventory System/MainSource_Inventory/config.production.php';
        $cfg = (!$isLocal && is_file($prodConfigFile)) ? require $prodConfigFile : [];

        $host = $cfg['host'] ?? '127.0.0.1';
        $name = $isLocal ? 'gmfotbs_inventory' : ($cfg['name'] ?? (getenv('GMFO_DB_NAME') ?: 'u893272946_MS_DB'));
        $user = $isLocal ? 'root' : ($cfg['user'] ?? (getenv('GMFO_DB_USER') ?: 'u893272946_MS_user'));
        $pass = $isLocal ? '' : ($cfg['pass'] ?? (getenv('GMFO_DB_PASS') ?: 'Concete.ms2026!'));

        $pdo = new PDO("mysql:host={$host};dbname={$name};charset=utf8mb4", $user, $pass, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false
        ]);

        // Do NOT require MainSource_Inventory/config.php here: it starts GMFOTBS_SESS
        // and runs DDL on every non-Tire login attempt, hijacking KMC Ecosystem sessions.
        return $pdo;
    } catch (Throwable $e) {
        if (!$isLocal) {
            try {
                $tCfgFile = __DIR__ . '/Inventory System/Tire_Inventory/config.production.php';
                $tCfg = is_file($tCfgFile) ? require $tCfgFile : [];
                $tHost = $tCfg['host'] ?? '127.0.0.1';
                $tName = $tCfg['name'] ?? (getenv('DB_NAME') ?: 'u893272946_KMC_DB_Tire');
                $tUser = $tCfg['user'] ?? (getenv('DB_USER') ?: 'u893272946_KMC_Tire');
                $tPass = $tCfg['pass'] ?? (getenv('DB_PASS') ?: 'Concrete.Pancake2026!');
                $pdo = new PDO("mysql:host={$tHost};dbname={$tName};charset=utf8mb4", $tUser, $tPass, [
                    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES   => false
                ]);
                return $pdo;
            } catch (Throwable $e2) {}
        }
        return null;
    }
}

// =========================================================================
// ATTEMPT 1: AUTHENTICATE IN TIRE INVENTORY (Admins, Staff, Managers)
// =========================================================================
$tirePdo = connect_tire_db();
if ($tirePdo) {
    $tireUser = null;

    if ($isBiometricLogin && $deviceId !== '' && $bioTokenInput !== '') {
        try {
            $stBio = $tirePdo->prepare("
                SELECT d.*, u.id AS uid, u.username, u.name, u.role, u.access_type, u.permissions, u.status,
                       u.company_id, u.branch_id,
                       b.name AS branch_name, b.code AS branch_code,
                       c.name AS company_name, c.code AS company_code, c.logo AS company_logo
                FROM user_biometric_devices d
                JOIN users u ON u.id = d.user_id
                LEFT JOIN branches b ON b.id = u.branch_id
                LEFT JOIN companies c ON c.id = u.company_id
                WHERE d.device_id = ?
                LIMIT 1
            ");
            $stBio->execute([$deviceId]);
            $deviceRow = $stBio->fetch();
            if ($deviceRow && password_verify($bioTokenInput, $deviceRow['token_hash'])) {
                $tireUser = $deviceRow;
            }
        } catch (Throwable $e) {}
    } else {
        $stTire = $tirePdo->prepare("
            SELECT u.*, 
                   b.name AS branch_name, b.code AS branch_code,
                   c.name AS company_name, c.code AS company_code, c.logo AS company_logo
            FROM users u
            LEFT JOIN branches b ON b.id = u.branch_id
            LEFT JOIN companies c ON c.id = u.company_id
            WHERE u.username = ?
            LIMIT 1
        ");
        $stTire->execute([$username]);
        $candidate = $stTire->fetch();
        if ($candidate && password_verify($password, $candidate['password'])) {
            $tireUser = $candidate;
        }
    }

    if ($tireUser) {
        if (($tireUser['status'] ?? 'Active') === 'Inactive') {
            send_response(false, 'This user account has been deactivated. Please contact your Company Administrator.', null, null, $isAjax);
        }

        start_tire_session($isHttps);
        session_regenerate_id(true);
        // Clear any stale session timeout BEFORE requiring Tire_Inventory/config.php
        // (otherwise its 2-hour inactivity guard destroys the brand-new login session!)
        unset($_SESSION['user']);
        $_SESSION['last_activity_time'] = time();
        $currentSessionId = session_id() ?: bin2hex(random_bytes(32));
        $_SESSION['auth_session_id'] = $currentSessionId;

        try {
            $tirePdo->prepare("UPDATE users SET current_session_id = ? WHERE id = ?")->execute([$currentSessionId, (int)$tireUser['id']]);
        } catch (Throwable $e) {}

        ob_start();
        require_once __DIR__ . '/Inventory System/Tire_Inventory/config.php';
        ob_end_clean();
        $accessType = $tireUser['access_type'] ?? ($tireUser['role'] === 'Admin' ? 'Company_Admin' : 'Full_Access');
        $parsedPerms = function_exists('parse_user_permissions') ? parse_user_permissions($tireUser['permissions'] ?? null, $tireUser['role'], $accessType) : [];
        $branchDisplayName = $tireUser['branch_name'] ?: (!empty($tireUser['company_id']) ? 'All Company Branches' : 'Consolidated Head Office');

        $_SESSION['user'] = [
            'id'           => (int)$tireUser['id'],
            'username'     => $tireUser['username'],
            'name'         => $tireUser['name'],
            'role'         => $tireUser['role'],
            'access_type'  => $accessType,
            'permissions'  => $parsedPerms,
            'branch_id'    => $tireUser['branch_id'] ? (int)$tireUser['branch_id'] : null,
            'company_id'   => $tireUser['company_id'] ? (int)$tireUser['company_id'] : null,
            'company_name' => $tireUser['company_name'] ?? 'All Companies',
            'branch_name'  => $tireUser['branch_name'] ?? null,
            'company_logo' => $tireUser['company_logo'] ?? null
        ];

        unset($_SESSION['admin_company_filter']);
        unset($_SESSION['admin_branch_filter']);
        unset($_SESSION['staff_branch_filter']);
        $_SESSION['fresh_login'] = true;
        $_SESSION['last_activity_time'] = time();

        if (function_exists('log_audit')) {
            log_audit(
                $isBiometricLogin ? 'User logged in (Biometrics)' : 'User logged in',
                $tireUser['branch_id'] ? (int)$tireUser['branch_id'] : null,
                'Centralized login from kmcastillo.com'
            );
        }

        if (!empty($_POST['remember_username']) || $isBiometricLogin || !empty($_POST['enable_biometric'])) {
            setcookie('kmc_remember_username', $tireUser['username'], time() + (86400 * 30), '/', '', false, false);
        } else {
            setcookie('kmc_remember_username', '', time() - 3600, '/', '', false, false);
        }

        // Biometric Enrollment
        $enrolledBioPayload = null;
        if (!empty($_POST['enable_biometric'])) {
            if ($deviceId === '') {
                $deviceId = 'dev_' . bin2hex(random_bytes(16));
            }
            $newBioToken = bin2hex(random_bytes(32));
            $tokenHash = password_hash($newBioToken, PASSWORD_DEFAULT);
            $uaLabel = mb_substr($_SERVER['HTTP_USER_AGENT'] ?? 'Mobile/Tablet Device', 0, 115);
            $credId = trim($_POST['cred_id'] ?? '');

            try {
                $stEnroll = $tirePdo->prepare("
                    INSERT INTO user_biometric_devices (user_id, device_id, token_hash, cred_id, device_name)
                    VALUES (?, ?, ?, ?, ?)
                    ON DUPLICATE KEY UPDATE
                        token_hash = VALUES(token_hash),
                        cred_id = COALESCE(NULLIF(VALUES(cred_id), ''), cred_id),
                        device_name = VALUES(device_name),
                        last_used_at = NOW()
                ");
                $stEnroll->execute([(int)$tireUser['id'], $deviceId, $tokenHash, $credId ?: null, $uaLabel]);
                setcookie('kmc_bio_device', $deviceId, time() + (86400 * 90), '/', '', false, false);
                $enrolledBioPayload = [
                    'username'        => $tireUser['username'],
                    'display_name'    => $tireUser['name'],
                    'device_id'       => $deviceId,
                    'biometric_token' => $newBioToken
                ];
            } catch (Throwable $e) {}
        }

        // Bridge Tire Inventory user into KMC Ecosystem Portal Hub (portal_select.php)
        $cCodeUpper = strtoupper((string)($tireUser['company_code'] ?? ''));
        $portalCompKey = 'sun_maru';
        $portalCompName = (string)($tireUser['company_name'] ?? 'Tire Inventory');
        if ($cCodeUpper === 'MARPE') {
            $portalCompKey = 'marpe_logistics';
            $portalCompName = 'Marpe Logistics Corp';
        } elseif ($cCodeUpper === 'SUNMARU') {
            $portalCompKey = 'sun_maru';
            $portalCompName = 'Sun Maru Enterprise';
        } elseif ($cCodeUpper === 'CMR8') {
            $portalCompKey = 'cmr8';
            $portalCompName = 'CMR8';
        } elseif (empty($tireUser['company_id'])) {
            $portalCompKey = 'all_tire';
            $portalCompName = 'Sun Maru, Marpe & CMR8 (All Tire Branches)';
        }

        $_SESSION['tire_portal_user'] = [
            'id'           => (int)$tireUser['id'],
            'name'         => (string)$tireUser['name'],
            'username'     => (string)$tireUser['username'],
            'email'        => (string)($tireUser['email'] ?: ($tireUser['username'] . '@tire.kmc')),
            'role'         => (string)$tireUser['role'],
            'access_type'  => (string)$accessType,
            'company_id'   => $tireUser['company_id'] ? (int)$tireUser['company_id'] : null,
            'branch_id'    => $tireUser['branch_id'] ? (int)$tireUser['branch_id'] : null,
            'company_key'  => $portalCompKey,
            'company_name' => $portalCompName,
            'branch_name'  => (string)$branchDisplayName,
            'login_at'     => date('Y-m-d H:i:s'),
        ];

        // Route Inventory users to the KMC Ecosystem Landing Page (Portal Hub) first so they choose Tire Inventory
        $redirect = 'KMC_ECO_System/Human Resources Information System/portal_select.php';
        kmc_rl_clear($rlKey);

        send_response(true, 'Login successful.', $redirect, $enrolledBioPayload, $isAjax);
    }
}

// =========================================================================
// ATTEMPT 2: AUTHENTICATE IN MAIN SOURCE INVENTORY (Admins, Staff, Viewers)
// =========================================================================
$gmPdo = connect_gmfo_db();
if ($gmPdo) {
    $gmUser = null;
    try {
        $cleanUser = strtolower(trim($username));
        $stGm = $gmPdo->prepare("SELECT * FROM users WHERE LOWER(TRIM(username)) = ? LIMIT 1");
        $stGm->execute([$cleanUser]);
        $gmUser = $stGm->fetch();
    } catch (Throwable $eGm) {
        $gmUser = null;
    }

    $isGmValid = false;
    if ($gmUser && password_verify($password, (string)$gmUser['password'])) {
        $isGmValid = true;
    }

    if ($isGmValid && $gmUser) {
        $gmUserData = [
            'id'       => (int)$gmUser['id'],
            'name'     => $gmUser['name'],
            'username' => $gmUser['username'],
            'role'     => $gmUser['role']
        ];

        // 1. Set GMFO TBS Isolated Session (GMFOTBS_SESS with path '/')
        start_gmfo_session($isHttps);
        session_regenerate_id(true);
        $_SESSION['gm_user'] = $gmUserData;
        session_write_close();

        // 2. Dual-backup: also save to root session (PHPSESSID with path '/')
        try {
            start_tire_session($isHttps);
            $_SESSION['gm_user'] = $gmUserData;
            session_write_close();
        } catch (Throwable $e) {}

        try {
            $gmPdo->prepare("INSERT INTO audit_log (user_id, action, details) VALUES (?, ?, ?)")
                ->execute([(int)$gmUser['id'], 'Login', 'Centralized login routed from kmcastillo.com']);
        } catch (Throwable $e) {}

        if (!empty($_POST['remember_username'])) {
            setcookie('kmc_remember_username', $gmUser['username'], time() + (86400 * 30), '/', '', false, false);
        }

        kmc_rl_clear($rlKey);
        send_response(true, 'Login successful.', 'Inventory System/MainSource_Inventory/index.php', null, $isAjax);
    }
}

// =========================================================================
// ATTEMPT 3: AUTHENTICATE IN KMC ECOSYSTEM (HRIS, PAYROLL & MARKETING CRM)
// =========================================================================
function connect_kmc_eco_db(): ?PDO {
    static $pdo = null;
    if ($pdo !== null) return $pdo;

    $ecoDbConfig = __DIR__ . '/KMC_ECO_System/shared/db_config.php';
    if (is_file($ecoDbConfig)) {
        require_once $ecoDbConfig;
        if (function_exists('kmc_pdo')) {
            $p = kmc_pdo();
            if ($p instanceof PDO) {
                $pdo = $p;
                return $pdo;
            }
        }
    }

    $candidates = [
        ['host' => 'localhost', 'name' => 'u893272946_kmc_eco_db', 'user' => 'u893272946_kmc_eco', 'pass' => 'Concrete.EcoSystem026!'],
        ['host' => 'localhost', 'name' => 'kmc_hris',              'user' => 'root',               'pass' => ''],
    ];
    foreach ($candidates as $c) {
        try {
            $pdo = new PDO("mysql:host={$c['host']};dbname={$c['name']};charset=utf8mb4", $c['user'], $c['pass'], [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
                PDO::ATTR_TIMEOUT            => 4,
            ]);
            return $pdo;
        } catch (Throwable $e) {}
    }
    return null;
}

$ecoPdo = connect_kmc_eco_db();
if ($ecoPdo) {
    $bioHelper = __DIR__ . '/KMC_ECO_System/shared/hris_biometric_helper.php';
    if (is_file($bioHelper)) {
        require_once $bioHelper;
    }
    $loginInput = strtolower(trim($username));
    $ecoUser = null;

    if ($isBiometricLogin && $deviceId !== '' && $bioTokenInput !== '' && function_exists('kmc_hris_bio_verify')) {
        try {
            $ecoUser = kmc_hris_bio_verify($ecoPdo, $deviceId, $bioTokenInput);
        } catch (Throwable $e) {}
    } else {
        try {
            $stEco = $ecoPdo->prepare("
                SELECT u.*, e.id AS employee_id, e.employee_code, e.full_name, e.department, e.position
                FROM users u
                LEFT JOIN employees e ON e.user_id = u.id
                WHERE (
                    LOWER(u.email) = ?
                    OR LOWER(e.email) = ?
                    OR LOWER(e.employee_code) = ?
                    OR LOWER(SUBSTRING_INDEX(u.email, '@', 1)) = ?
                )
                  AND u.is_active = 1
                LIMIT 1
            ");
            $stEco->execute([$loginInput, $loginInput, $loginInput, $loginInput]);
            $candidateEco = $stEco->fetch();
            $passTrimEco = trim($password);
            if ($candidateEco && (
                password_verify($password, (string)$candidateEco['password_hash']) ||
                ($passTrimEco !== $password && $passTrimEco !== '' && password_verify($passTrimEco, (string)$candidateEco['password_hash']))
            )) {
                $ecoUser = $candidateEco;
            }
        } catch (Throwable $e) {}
    }

    if ($ecoUser) {
        start_tire_session($isHttps);
        session_regenerate_id(true);

        $empName = $ecoUser['full_name'] ?: $ecoUser['email'];
        $empCode = $ecoUser['employee_code'] ?? '';
        $empDept = $ecoUser['department'] ?? '';
        $empPos  = $ecoUser['position'] ?? '';

        $_SESSION['user'] = [
            'id'          => (int)$ecoUser['id'],
            'employee_id' => (int)($ecoUser['employee_id'] ?? $ecoUser['id']),
            'email'       => $ecoUser['email'],
            'name'        => $empName,
            'role'        => $ecoUser['role'],
            'code'        => $empCode,
            'department'  => $empDept,
            'position'    => $empPos,
            'team'        => $empDept,
            'designation' => $empPos,
            'must_change_password' => !empty($ecoUser['must_change_password']),
        ];

        $crmCode = $empCode ?: 'KMC-020';
        $crmId = (int)($ecoUser['employee_id'] ?? $ecoUser['id']);
        $nLower = strtolower($empName);
        $eLower = strtolower($ecoUser['email']);
        if (strpos($nLower, 'kenneth') !== false || strpos($eLower, 'kenneth') !== false || $ecoUser['role'] === 'admin') {
            $crmCode = 'KMC-001'; $crmId = 1;
        } elseif (strpos($nLower, 'monica') !== false || strpos($eLower, 'monica') !== false) {
            $crmCode = 'KMC-002'; $crmId = 2;
        } elseif (strpos($nLower, 'angel') !== false || strpos($eLower, 'angel') !== false) {
            $crmCode = 'KMC-003'; $crmId = 3;
        } elseif (strpos($nLower, 'beyonce') !== false || strpos($eLower, 'beyonce') !== false) {
            $crmCode = 'KMC-011'; $crmId = 11;
        } elseif (strpos($nLower, 'sheila') !== false || strpos($eLower, 'sheila') !== false) {
            $crmCode = 'KMC-012'; $crmId = 12;
        } elseif (strpos($nLower, 'kayla') !== false || strpos($eLower, 'kayla') !== false) {
            $crmCode = 'KMC-020'; $crmId = 20;
        }

        $sharedAuth = [
            'id'          => $crmId,
            'code'        => $crmCode,
            'name'        => $empName,
            'email'       => $ecoUser['email'],
            'role'        => $ecoUser['role'] === 'admin' ? 'owner' : ($ecoUser['role'] === 'hr' ? 'leader' : 'member'),
            'team'        => $empDept ?: 'Operations',
            'designation' => $empPos ?: 'Team Member',
            'system'      => 'hris',
            'login_at'    => date('Y-m-d H:i:s'),
        ];
        $_SESSION['kmc_auth_hris']    = $sharedAuth;
        $_SESSION['kmc_auth_payroll'] = array_merge($sharedAuth, ['system' => 'payroll']);
        $_SESSION['kmc_auth_crm']     = array_merge($sharedAuth, ['system' => 'crm', 'team' => 'Marketing Team']);
        $_SESSION['kmc_auth_billing'] = array_merge($sharedAuth, ['system' => 'billing']);
        if ($ecoUser['role'] === 'admin') {
            $_SESSION['kmc_auth_hub'] = array_merge($sharedAuth, ['system' => 'hub']);
        }

        try {
            $ecoPdo->prepare('UPDATE users SET last_login_at = NOW() WHERE id = ?')->execute([$ecoUser['id']]);
        } catch (Throwable $e) {}

        if (!empty($_POST['remember_username'])) {
            setcookie('kmc_remember_username', $username, time() + (86400 * 30), '/', '', false, false);
        }

        $isMarketing = (
            strpos($nLower, 'kayla') !== false || strpos($eLower, 'kayla') !== false || $empCode === '009' || $empCode === 'KMC-020' ||
            strpos($nLower, 'angel') !== false || strpos($eLower, 'angel') !== false || $empCode === 'KMC-003' ||
            strpos($nLower, 'beyonce') !== false || strpos($eLower, 'beyonce') !== false || $empCode === 'KMC-011' ||
            strpos($nLower, 'sheila') !== false || strpos($eLower, 'sheila') !== false || $empCode === 'KMC-012' ||
            strpos($nLower, 'kenneth') !== false || strpos($eLower, 'kenneth') !== false || $ecoUser['role'] === 'admin' || $empCode === 'KMC-001' ||
            strpos($nLower, 'monica') !== false || strpos($eLower, 'monica') !== false ||
            stripos($empDept, 'marketing') !== false || stripos($empPos, 'marketing') !== false
        );

        // Permanent (non-expiring) per-user biometric enrollment for HRIS / Ecosystem
        $enrolledEcoBio = null;
        if (!empty($_POST['enable_biometric']) && function_exists('kmc_hris_bio_enroll')) {
            $eDevId = $deviceId !== '' ? $deviceId : ('kmcdev_' . bin2hex(random_bytes(10)));
            try {
                $resEcoBio = kmc_hris_bio_enroll($ecoPdo, (int)$ecoUser['id'], $eDevId, trim((string)($_POST['device_name'] ?? '')), trim((string)($_POST['cred_id'] ?? '')));
                if (!empty($resEcoBio['ok'])) {
                    $enrolledEcoBio = [
                        'device_id' => $resEcoBio['device_id'],
                        'token'     => $resEcoBio['token'],
                        'user_id'   => (int)$ecoUser['id'],
                        'username'  => $ecoUser['email'],
                        'name'      => $empName,
                        'expires'   => 'never',
                    ];
                }
            } catch (Throwable $eBio) {}
        }

        if (!empty($_SESSION['user']['must_change_password'])) {
            $targetUrl = 'KMC_ECO_System/Human Resources Information System/change_password.php';
        } else {
            $targetUrl = 'KMC_ECO_System/Human Resources Information System/portal_select.php';
        }

        kmc_rl_clear($rlKey);
        send_response(true, 'Login successful.', $targetUrl, $enrolledEcoBio, $isAjax);
    }
}

// =========================================================================
// NOT FOUND IN ANY REGISTERED SYSTEM
// =========================================================================
kmc_rl_record_fail($rlKey);
send_response(false, 'Invalid username or password.', null, null, $isAjax);
