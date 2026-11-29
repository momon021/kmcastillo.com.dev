<?php
declare(strict_types=1);

if (file_exists(__DIR__ . '/../shared/db_config.php')) {
    require_once __DIR__ . '/../shared/db_config.php';
}
if (!defined('KMC_ENV_FILE')) {
    define('KMC_ENV_FILE', __DIR__ . '/../shared/hostinger_env.json');
}
if (!function_exists('kmc_db_credentials')) {
    function kmc_db_credentials(): array {
        $defaults = [
            'db_host'   => 'localhost',
            'db_port'   => '3306',
            'db_name'   => 'u893272946_kmc_eco_db',
            'db_user'   => 'u893272946_kmc_eco',
            'db_pass'   => 'Concrete.EcoSystem026!',
            'smtp_host' => 'smtp.hostinger.com',
            'smtp_port' => 465,
            'smtp_user' => 'admin@kmcastillo.com',
            'smtp_pass' => '',
        ];
        if (file_exists(KMC_ENV_FILE)) {
            $saved = json_decode((string)@file_get_contents(KMC_ENV_FILE), true);
            if (is_array($saved)) {
                $defaults = array_merge($defaults, array_filter($saved, fn($v) => $v !== null && $v !== ''));
            }
        }
        return $defaults;
    }
}

$_kmcCreds = kmc_db_credentials();
define('DB_HOST', $_kmcCreds['db_host']);
define('DB_PORT', $_kmcCreds['db_port'] ?? '3306');
define('DB_NAME', $_kmcCreds['db_name']);
define('DB_USER', $_kmcCreds['db_user']);
define('DB_PASS', $_kmcCreds['db_pass']);
const APP_NAME = 'KMC HRIS';
const MAX_UPLOAD_BYTES = 10485760;
const MAX_PROFILE_PHOTO_MB = 5;
const MAX_PROFILE_PHOTO_BYTES = MAX_PROFILE_PHOTO_MB * 1024 * 1024;
const STORAGE_PATH = __DIR__ . '/storage';

if (session_status() === PHP_SESSION_NONE) {
    ini_set('session.use_strict_mode', '1');
    ini_set('session.cookie_httponly', '1');
    ini_set('session.cookie_samesite', 'Lax');
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ini_set('session.cookie_secure', '1');
    session_start();
}

function kmc_hris_auto_bootstrap(PDO $pdo, string $dsn, string $user, string $pass): void {
    static $bootstrapped = false;
    if ($bootstrapped) return;
    $bootstrapped = true;

    try {
        $chk = $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('users','employees','overtime_requests','payroll_compensation')");
        $found = (int)$chk->fetchColumn();
        $userCount = 0;
        if ($found >= 2) {
            $userCount = (int)$pdo->query("SELECT COUNT(*) FROM `users`")->fetchColumn();
        }
        if ($found < 4 || $userCount === 0) {
            $sqlFile = __DIR__ . '/database.sql';
            if (file_exists($sqlFile)) {
                $raw = trim((string)file_get_contents($sqlFile));
                if ($raw !== '') {
                    $bootPdo = new PDO($dsn, $user, $pass, [
                        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                        PDO::MYSQL_ATTR_MULTI_STATEMENTS => true,
                    ]);
                    $bootPdo->exec($raw);
                    $bootPdo = null;
                }
            }
        }
        // Ensure `must_change_password` column exists on `users` table for first-login password change enforcement
        $colChk = $pdo->query("SHOW COLUMNS FROM `users` LIKE 'must_change_password'")->fetch();
        if (!$colChk) {
            $pdo->exec("ALTER TABLE `users` ADD COLUMN `must_change_password` TINYINT(1) NOT NULL DEFAULT 0 AFTER `is_active`");
        }
    } catch (Throwable $e) {
        // Ignore bootstrap errors if DDL restricted
    }
}

function db(): PDO {
    static $pdo;
    if (!$pdo) {
        try {
            $dsn = 'mysql:host='.DB_HOST.';port='.DB_PORT.';dbname='.DB_NAME.';charset=utf8mb4';
            $pdo = new PDO($dsn, DB_USER, DB_PASS, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);
            kmc_hris_auto_bootstrap($pdo, $dsn, DB_USER, DB_PASS);
        } catch (Throwable $e) {
            // Local fallback when running on local XAMPP
            $isLocal = in_array($_SERVER['SERVER_NAME'] ?? '', ['localhost', '127.0.0.1'], true)
                    || (php_sapi_name() === 'cli' && (stripos(PHP_OS, 'WIN') !== false || is_dir('C:\\xampp')));
            if ($isLocal) {
                try {
                    $localDsn = 'mysql:host=localhost;dbname=kmc_hris;charset=utf8mb4';
                    $pdo = new PDO($localDsn, 'root', '', [
                        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                        PDO::ATTR_EMULATE_PREPARES => false,
                    ]);
                    kmc_hris_auto_bootstrap($pdo, $localDsn, 'root', '');
                    return $pdo;
                } catch (Throwable $e2) {}
            }
            throw $e;
        }
    }
    return $pdo;
}
function e($value): string { return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8'); }
function user(): ?array { return $_SESSION['user'] ?? null; }
function kmc_force_destroy_session(): void {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        @setcookie(session_name(), '', time() - 42000, $p['path'] ?? '/', $p['domain'] ?? '', !empty($p['secure']), !empty($p['httponly']));
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        @session_destroy();
    }
}
function require_login(): array {
    $u = user();
    if (!$u) {
        // Allow bridged Tire Inventory Super_Admin (Developer) into HRIS without an HRIS employee record
        if (!empty($_SESSION['tire_portal_user']) && ($_SESSION['tire_portal_user']['access_type'] ?? '') === 'Super_Admin') {
            $tu = $_SESSION['tire_portal_user'];
            $_SESSION['user'] = [
                'id'          => (int)($tu['central_user_id'] ?? 0),
                'employee_id' => 0,
                'code'        => 'DEV-ADMIN',
                'name'        => (string)($tu['name'] ?? 'System Developer'),
                'email'       => (string)($tu['email'] ?? ''),
                'role'        => 'admin',
                'department'  => 'System Administration',
                'position'    => 'Level 1 Developer Admin',
                'team'        => 'System Administration',
                'designation' => 'Level 1 Developer Admin',
                'is_tire_dev' => true,
            ];
            return $_SESSION['user'];
        }
        header('Location: login.php');
        exit;
    }

    // Bridged Tire Inventory Super_Admin (Developer) has no HRIS users/employees row — allow directly
    if (!empty($u['is_tire_dev']) && !empty($_SESSION['tire_portal_user']) && ($_SESSION['tire_portal_user']['access_type'] ?? '') === 'Super_Admin') {
        return $u;
    }

    // Verify account still exists and is active in MySQL (instantly logs out deleted/deactivated accounts on all devices)
    try {
        $pdo = db();
        $uid = (int)($u['id'] ?? 0);
        $email = strtolower(trim((string)($u['email'] ?? '')));
        $activeRow = null;
        if ($uid > 0 && $email !== '') {
            $st = $pdo->prepare('SELECT id, is_active FROM users WHERE id = ? OR LOWER(email) = ? LIMIT 1');
            $st->execute([$uid, $email]);
            $activeRow = $st->fetch();
        } elseif ($uid > 0) {
            $st = $pdo->prepare('SELECT id, is_active FROM users WHERE id = ? LIMIT 1');
            $st->execute([$uid]);
            $activeRow = $st->fetch();
        } elseif ($email !== '') {
            $st = $pdo->prepare('SELECT id, is_active FROM users WHERE LOWER(email) = ? LIMIT 1');
            $st->execute([$email]);
            $activeRow = $st->fetch();
        }

        if (!$activeRow || (int)$activeRow['is_active'] !== 1) {
            kmc_force_destroy_session();
            $script = basename($_SERVER['SCRIPT_NAME'] ?? '');
            $isApi = (stripos($script, 'api.php') !== false)
                || (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest')
                || (isset($_SERVER['HTTP_ACCEPT']) && stripos($_SERVER['HTTP_ACCEPT'], 'application/json') !== false);
            if ($isApi) {
                http_response_code(401);
                header('Content-Type: application/json');
                echo json_encode(['ok' => false, 'force_logout' => true, 'error' => 'Your account has been removed or deactivated.']);
                exit;
            }
            header('Location: login.php?revoked=1');
            exit;
        }
    } catch (Throwable $e) {
        // Do not force logout on transient DB connectivity errors
    }

    return $u;
}
function is_hr(array $u): bool { return in_array($u['role'], ['hr','admin'], true); }
function is_admin(array $u): bool { return $u['role'] === 'admin'; }
function is_owner_kenneth(?array $u): bool {
    if (!$u || ($u['role'] ?? '') !== 'admin') return false;
    $email = strtolower(trim((string)($u['email'] ?? '')));
    $name  = strtolower(trim((string)($u['name'] ?? $u['full_name'] ?? '')));
    $code  = strtoupper(trim((string)($u['code'] ?? $u['employee_code'] ?? '')));
    return in_array($email, ['kenneth@kmcastillo.com', 'kenneth.castillo@kmcastillo.com'], true)
        || $code === 'KMC-001'
        || strpos($name, 'kenneth castillo') !== false;
}
function is_marketing_team(?array $u): bool {
    if (!$u) return false;
    $email = strtolower(trim($u['email'] ?? ''));
    $name  = strtolower(trim($u['name'] ?? $u['full_name'] ?? ''));
    $code  = strtoupper(trim($u['code'] ?? $u['employee_code'] ?? ''));
    $role  = strtolower(trim($u['role'] ?? ''));
    $dept  = strtolower(trim($u['department'] ?? $u['team'] ?? ''));
    $pos   = strtolower(trim($u['position'] ?? $u['designation'] ?? ''));

    // 1. Marketing Team members from the Organization Chart:
    // Kayla (Team MAC / Creative, Marketing, Disbursement & Scheduling - Code 009 / KMC-020)
    if (strpos($name, 'kayla') !== false || strpos($email, 'kayla') !== false || $code === '009' || $code === 'KMC-020') {
        return true;
    }
    // Angel (Team Leader / Marketing - Audit Contract)
    if (strpos($name, 'angel') !== false || strpos($email, 'angel') !== false || $code === 'KMC-003') {
        return true;
    }
    // Beyonce (Team Joie / Marketing - SEC Proposal)
    if (strpos($name, 'beyonce') !== false || strpos($email, 'beyonce') !== false || $code === 'KMC-011') {
        return true;
    }
    // Sheila (Team Joie / Marketing - Monthly Retainers)
    if (strpos($name, 'sheila') !== false || strpos($email, 'sheila') !== false || $code === 'KMC-012') {
        return true;
    }
    // Kenneth Castillo (Owner / Manager / Admin)
    if (strpos($name, 'kenneth') !== false || strpos($email, 'kenneth') !== false || $role === 'admin' || $code === 'KMC-001') {
        return true;
    }
    // Monica Castillo (Owner / Team Leader)
    if (strpos($name, 'monica') !== false || strpos($email, 'monica') !== false) {
        return true;
    }

    // 2. Department or Position mentions Marketing
    if (strpos($dept, 'marketing') !== false || strpos($pos, 'marketing') !== false) {
        return true;
    }

    return false;
}

function kmc_resolve_org_chart_department(string $name, string $email = '', string $code = ''): array {
    $n = strtolower($name);
    $e = strtolower($email);
    $c = strtoupper($code);

    if (strpos($n, 'kenneth') !== false || strpos($e, 'kenneth') !== false || $c === 'KMC-001') {
        return ['department' => 'Executive Management', 'position' => 'Owner / Manager', 'team' => 'Executive Management'];
    }
    if (strpos($n, 'monica') !== false || strpos($e, 'monica') !== false) {
        return ['department' => 'Executive / Team MAC', 'position' => 'Owner / Dept. Head & Team Leader', 'team' => 'Executive / Team MAC'];
    }
    if (strpos($n, 'charlie') !== false || strpos($n, 'charly') !== false || strpos($e, 'charlie') !== false || $c === 'KMC-015' || ($c === 'KMC-002' && strpos($n, 'pascua') !== false)) {
        return ['department' => 'Team Erika', 'position' => 'BIR LOA Team Member', 'team' => 'Team Erika'];
    }
    if (strpos($n, 'kayla') !== false || strpos($e, 'kayla') !== false || $c === '009' || $c === 'KMC-020') {
        return ['department' => 'Team MAC', 'position' => 'Creative & Marketing Specialist', 'team' => 'Team MAC'];
    }
    if (strpos($n, 'steph') !== false || strpos($e, 'steph') !== false || $c === 'KMC-019') {
        return ['department' => 'Team MAC', 'position' => 'Creative Team Member', 'team' => 'Team MAC'];
    }
    if (strpos($n, 'erika') !== false || strpos($e, 'erika') !== false || $c === '003' || $c === 'KMC-007') {
        return ['department' => 'Team Erika', 'position' => 'Team Leader', 'team' => 'Team Erika'];
    }
    if (strpos($n, 'charlie') !== false || strpos($n, 'charly') !== false || strpos($e, 'charlie') !== false || $c === 'KMC-015') {
        return ['department' => 'Team Erika', 'position' => 'BIR LOA Team Member', 'team' => 'Team Erika'];
    }
    if (strpos($n, 'eli') !== false || strpos($e, 'eli') !== false || $c === 'KMC-016') {
        return ['department' => 'Team Erika', 'position' => 'Accounting Team Member', 'team' => 'Team Erika'];
    }
    if (strpos($n, 'dom') !== false || strpos($e, 'dom') !== false || $c === 'KMC-017') {
        return ['department' => 'Team Erika', 'position' => 'Accounting Team Member', 'team' => 'Team Erika'];
    }
    if (strpos($n, 'ace') !== false || strpos($e, 'ace') !== false || $c === 'KMC-018') {
        return ['department' => 'Team Erika', 'position' => 'Archiving & Disbursement Member', 'team' => 'Team Erika'];
    }
    if (strpos($n, 'angel') !== false || strpos($e, 'angel') !== false || $c === 'KMC-003') {
        return ['department' => 'Team Angel', 'position' => 'Team Leader', 'team' => 'Team Angel'];
    }
    if (strpos($n, 'christian') !== false || strpos($e, 'christian') !== false || $c === 'KMC-008' && strpos($n, 'christian') !== false) {
        return ['department' => 'Team Angel', 'position' => 'Creative Team Member', 'team' => 'Team Angel'];
    }
    if (strpos($n, 'rose') !== false || strpos($e, 'rose') !== false || $c === 'KMC-009') {
        return ['department' => 'Team Angel', 'position' => 'Accounting Team Member', 'team' => 'Team Angel'];
    }
    if (strpos($n, 'jess') !== false || strpos($e, 'jess') !== false || $c === 'KMC-010') {
        return ['department' => 'Team Angel', 'position' => 'Cashier (KM Bayad Center)', 'team' => 'Team Angel'];
    }
    if (strpos($n, 'joie') !== false || strpos($e, 'joie') !== false || $c === 'KMC-004') {
        return ['department' => 'Team Joie', 'position' => 'Team Leader', 'team' => 'Team Joie'];
    }
    if (strpos($n, 'beyonce') !== false || strpos($e, 'beyonce') !== false || $c === 'KMC-011') {
        return ['department' => 'Team Joie', 'position' => 'Marketing & SEC Team Member', 'team' => 'Team Joie'];
    }
    if (strpos($n, 'sheila') !== false || strpos($e, 'sheila') !== false || $c === 'KMC-012') {
        return ['department' => 'Team Joie', 'position' => 'Marketing & Collection Member', 'team' => 'Team Joie'];
    }
    if (strpos($n, 'moniks') !== false || strpos($e, 'moniks') !== false || $c === 'KMC-005') {
        return ['department' => 'Team Monja', 'position' => 'Co-Team Leader', 'team' => 'Team Monja'];
    }
    if (strpos($n, 'lawrence') !== false || strpos($e, 'lawrence') !== false || $c === 'KMC-006') {
        return ['department' => 'Team Monja', 'position' => 'Co-Team Leader', 'team' => 'Team Monja'];
    }
    if (strpos($n, 'jp') !== false || strpos($e, 'jp') !== false || $c === 'KMC-013') {
        return ['department' => 'Team Monja', 'position' => 'Archiving Team Member', 'team' => 'Team Monja'];
    }
    if (strpos($n, 'jash') !== false || strpos($e, 'jash') !== false || $c === 'KMC-014') {
        return ['department' => 'Team Monja', 'position' => 'SEC & Collection Team Member', 'team' => 'Team Monja'];
    }
    if (strpos($n, 'maria') !== false) {
        return ['department' => 'Accounting Department', 'position' => 'Bookkeeper', 'team' => 'Accounting Department'];
    }

    return ['department' => 'Accounting Department', 'position' => 'Team Member', 'team' => 'Operations'];
}
function own_employee_id(array $u): int {
    // Bridged Tire Inventory Super_Admin (Developer) has no HRIS employee profile — never link to another employee
    if (!empty($u['is_tire_dev']) || strtoupper(trim((string)($u['code'] ?? ''))) === 'DEV-ADMIN') {
        return 0;
    }
    try {
        $pdo = db();
        // 1. Direct user_id link
        $uid = (int)($u['id'] ?? 0);
        if ($uid > 0) {
            $s = $pdo->prepare('SELECT id FROM employees WHERE user_id = ? LIMIT 1');
            $s->execute([$uid]);
            $found = (int)$s->fetchColumn();
            if ($found > 0) return $found;
        }
        // 2. Match by email or employee_code
        $email = strtolower(trim((string)($u['email'] ?? '')));
        $code  = strtoupper(trim((string)($u['code'] ?? '')));
        if ($email !== '' || $code !== '') {
            $s = $pdo->prepare('SELECT id FROM employees WHERE LOWER(email) = ? OR (employee_code != "" AND UPPER(employee_code) = ?) LIMIT 1');
            $s->execute([$email, $code]);
            $found = (int)$s->fetchColumn();
            if ($found > 0) return $found;
        }
        // 3. Alias mapping for known KMC accounts (e.g. kenneth@kmcastillo.com -> KMC-001, erika@ -> 003, kayla@ -> 009, charly@ -> KMC-002)
        $name = strtolower(trim((string)($u['name'] ?? '')));
        $aliasCode = '';
        if (strpos($email, 'kenneth') !== false || strpos($name, 'kenneth') !== false) $aliasCode = 'KMC-001';
        elseif (strpos($email, 'monica') !== false || strpos($name, 'monica') !== false) $aliasCode = 'KMC-MAC';
        elseif (strpos($email, 'erika') !== false || strpos($name, 'erika') !== false) $aliasCode = '003';
        elseif (strpos($email, 'kayla') !== false || strpos($name, 'kayla') !== false) $aliasCode = '009';
        elseif (strpos($email, 'charl') !== false || strpos($name, 'charl') !== false) $aliasCode = 'KMC-002';
        if ($aliasCode !== '') {
            $s = $pdo->prepare('SELECT id FROM employees WHERE UPPER(employee_code) = ? LIMIT 1');
            $s->execute([$aliasCode]);
            $found = (int)$s->fetchColumn();
            if ($found > 0) return $found;
        }
        // 4. Fallback to explicit employee_id in session if verified in table
        $eid = (int)($u['employee_id'] ?? 0);
        if ($eid > 0) {
            $s = $pdo->prepare('SELECT id FROM employees WHERE id = ? LIMIT 1');
            $s->execute([$eid]);
            $found = (int)$s->fetchColumn();
            if ($found > 0) return $found;
        }
    } catch (Throwable $e) {}
    return (int)($u['employee_id'] ?? 0);
}
function profile_photo_mime(string $name): ?string {
    if (!preg_match('/\Aprofile-[a-f0-9]{40}\.(jpg|jpeg|png|webp|gif)\z/i', $name, $match)) return null;
    $ext = strtolower($match[1]);
    $map = [
        'jpg'  => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png'  => 'image/png',
        'webp' => 'image/webp',
        'gif'  => 'image/gif',
    ];
    return $map[$ext] ?? null;
}
function csrf(): string { if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32)); return $_SESSION['csrf']; }
function verify_csrf(): void { if (!hash_equals($_SESSION['csrf'] ?? '', $_SERVER['HTTP_X_CSRF_TOKEN'] ?? $_POST['csrf'] ?? '')) json_error('Invalid security token', 419); }
function json_error(string $message, int $status=400) { http_response_code($status); header('Content-Type: application/json'); echo json_encode(['error'=>$message]); exit; }
if (!function_exists('str_contains')) { function str_contains(string $haystack, string $needle): bool { return $needle === '' || strpos($haystack, $needle) !== false; } }
function audit(int $actor, string $action, string $targetType, string $targetId, string $details=''): void {
    try {
        $s=db()->prepare('INSERT INTO activity_logs(actor_id,action,target_type,target_id,details,ip_address) VALUES(?,?,?,?,?,?)');
        $s->execute([$actor,$action,$targetType,$targetId,$details,$_SERVER['REMOTE_ADDR']??'']);
    } catch (Throwable $e) {}
}

function resolve_municipality($lat, $lng, string $fallback = ''): string {
    if (!empty($fallback)) return $fallback;
    if (!is_numeric($lat) || !is_numeric($lng)) return 'Office / On-Site';
    $lat = (float)$lat;
    $lng = (float)$lng;
    if ($lat == 0.0 && $lng == 0.0) return 'Office / On-Site';

    static $places = [
        // Bulacan
        ['name' => 'Plaridel, Bulacan', 'lat' => 14.8872, 'lng' => 120.8572],
        ['name' => 'Pulilan, Bulacan', 'lat' => 14.9014, 'lng' => 120.8494],
        ['name' => 'Guiguinto, Bulacan', 'lat' => 14.8306, 'lng' => 120.8781],
        ['name' => 'Malolos City, Bulacan', 'lat' => 14.8433, 'lng' => 120.8114],
        ['name' => 'Balagtas, Bulacan', 'lat' => 14.8142, 'lng' => 120.9089],
        ['name' => 'Bocaue, Bulacan', 'lat' => 14.7983, 'lng' => 120.9328],
        ['name' => 'Baliuag, Bulacan', 'lat' => 14.9536, 'lng' => 120.9011],
        ['name' => 'Bustos, Bulacan', 'lat' => 14.9567, 'lng' => 120.9167],
        ['name' => 'Calumpit, Bulacan', 'lat' => 14.9167, 'lng' => 120.7667],
        ['name' => 'Pandi, Bulacan', 'lat' => 14.8697, 'lng' => 120.9567],
        ['name' => 'Marilao, Bulacan', 'lat' => 14.7578, 'lng' => 120.9497],
        ['name' => 'Meycauayan City, Bulacan', 'lat' => 14.7358, 'lng' => 120.9592],
        ['name' => 'Santa Maria, Bulacan', 'lat' => 14.8211, 'lng' => 120.9606],
        ['name' => 'San Jose del Monte, Bulacan', 'lat' => 14.8139, 'lng' => 121.0453],
        ['name' => 'Hagonoy, Bulacan', 'lat' => 14.8333, 'lng' => 120.7333],
        ['name' => 'Paombong, Bulacan', 'lat' => 14.8333, 'lng' => 120.7833],
        ['name' => 'San Rafael, Bulacan', 'lat' => 15.0200, 'lng' => 120.9600],
        ['name' => 'San Ildefonso, Bulacan', 'lat' => 15.0789, 'lng' => 120.9417],
        ['name' => 'San Miguel, Bulacan', 'lat' => 15.1444, 'lng' => 120.9750],
        ['name' => 'Angat, Bulacan', 'lat' => 14.9317, 'lng' => 121.0317],
        ['name' => 'Norzagaray, Bulacan', 'lat' => 14.9150, 'lng' => 121.0450],
        ['name' => 'Obando, Bulacan', 'lat' => 14.7139, 'lng' => 120.9389],
        ['name' => 'Doña Remedios Trinidad, Bulacan', 'lat' => 14.9750, 'lng' => 121.1000],

        // Metro Manila (NCR)
        ['name' => 'Malabon City, Metro Manila', 'lat' => 14.6571, 'lng' => 120.9561],
        ['name' => 'Navotas City, Metro Manila', 'lat' => 14.6667, 'lng' => 120.9417],
        ['name' => 'Caloocan City, Metro Manila', 'lat' => 14.6416, 'lng' => 120.9762],
        ['name' => 'Valenzuela City, Metro Manila', 'lat' => 14.7011, 'lng' => 120.9830],
        ['name' => 'Quezon City, Metro Manila', 'lat' => 14.6760, 'lng' => 121.0437],
        ['name' => 'City of Manila, Metro Manila', 'lat' => 14.5995, 'lng' => 120.9842],
        ['name' => 'Makati City, Metro Manila', 'lat' => 14.5547, 'lng' => 121.0244],
        ['name' => 'Pasig City, Metro Manila', 'lat' => 14.5764, 'lng' => 121.0851],
        ['name' => 'Taguig City, Metro Manila', 'lat' => 14.5176, 'lng' => 121.0509],
        ['name' => 'Mandaluyong City, Metro Manila', 'lat' => 14.5794, 'lng' => 121.0359],
        ['name' => 'San Juan City, Metro Manila', 'lat' => 14.6019, 'lng' => 121.0355],
        ['name' => 'Pasay City, Metro Manila', 'lat' => 14.5378, 'lng' => 121.0014],
        ['name' => 'Parañaque City, Metro Manila', 'lat' => 14.4793, 'lng' => 121.0198],
        ['name' => 'Las Piñas City, Metro Manila', 'lat' => 14.4445, 'lng' => 120.9939],
        ['name' => 'Muntinlupa City, Metro Manila', 'lat' => 14.4081, 'lng' => 121.0415],
        ['name' => 'Marikina City, Metro Manila', 'lat' => 14.6507, 'lng' => 121.1029],
        ['name' => 'Pateros, Metro Manila', 'lat' => 14.5454, 'lng' => 121.0686],

        // Rizal
        ['name' => 'Antipolo City, Rizal', 'lat' => 14.5842, 'lng' => 121.1763],
        ['name' => 'Cainta, Rizal', 'lat' => 14.5772, 'lng' => 121.1214],
        ['name' => 'Taytay, Rizal', 'lat' => 14.5574, 'lng' => 121.1328],
        ['name' => 'San Mateo, Rizal', 'lat' => 14.6961, 'lng' => 121.1219],
        ['name' => 'Rodriguez (Montalban), Rizal', 'lat' => 14.7300, 'lng' => 121.1442],
        ['name' => 'Angono, Rizal', 'lat' => 14.5256, 'lng' => 121.1528],
        ['name' => 'Binangonan, Rizal', 'lat' => 14.4644, 'lng' => 121.1925],

        // Cavite
        ['name' => 'Bacoor City, Cavite', 'lat' => 14.4606, 'lng' => 120.9639],
        ['name' => 'Imus City, Cavite', 'lat' => 14.4296, 'lng' => 120.9367],
        ['name' => 'Dasmariñas City, Cavite', 'lat' => 14.3294, 'lng' => 120.9367],
        ['name' => 'General Trias City, Cavite', 'lat' => 14.3867, 'lng' => 120.8811],
        ['name' => 'Cavite City, Cavite', 'lat' => 14.4791, 'lng' => 120.8967],
        ['name' => 'Kawit, Cavite', 'lat' => 14.4447, 'lng' => 120.9028],
        ['name' => 'Noveleta, Cavite', 'lat' => 14.4278, 'lng' => 120.8789],
        ['name' => 'Rosario, Cavite', 'lat' => 14.4150, 'lng' => 120.8589],
        ['name' => 'Silang, Cavite', 'lat' => 14.2300, 'lng' => 120.9744],
        ['name' => 'Tagaytay City, Cavite', 'lat' => 14.1153, 'lng' => 120.9622],

        // Laguna
        ['name' => 'San Pedro City, Laguna', 'lat' => 14.3583, 'lng' => 121.0167],
        ['name' => 'Biñan City, Laguna', 'lat' => 14.3333, 'lng' => 121.0833],
        ['name' => 'Santa Rosa City, Laguna', 'lat' => 14.3122, 'lng' => 121.1114],
        ['name' => 'Cabuyao City, Laguna', 'lat' => 14.2742, 'lng' => 121.1242],
        ['name' => 'Calamba City, Laguna', 'lat' => 14.2117, 'lng' => 121.1656],
        ['name' => 'Los Baños, Laguna', 'lat' => 14.1706, 'lng' => 121.2222],

        // Pampanga
        ['name' => 'San Fernando City, Pampanga', 'lat' => 15.0343, 'lng' => 120.6847],
        ['name' => 'Angeles City, Pampanga', 'lat' => 15.1450, 'lng' => 120.5887],
        ['name' => 'Mabalacat City, Pampanga', 'lat' => 15.2217, 'lng' => 120.5739],
        ['name' => 'Apalit, Pampanga', 'lat' => 14.9500, 'lng' => 120.7600],
        ['name' => 'Guagua, Pampanga', 'lat' => 14.9667, 'lng' => 120.6333],
        ['name' => 'Lubao, Pampanga', 'lat' => 14.9392, 'lng' => 120.5989],
        ['name' => 'Mexico, Pampanga', 'lat' => 15.0667, 'lng' => 120.7167],

        // Bataan
        ['name' => 'Balanga City, Bataan', 'lat' => 14.6800, 'lng' => 120.5400],
        ['name' => 'Dinalupihan, Bataan', 'lat' => 14.8667, 'lng' => 120.4667],

        // Nueva Ecija & Tarlac
        ['name' => 'Cabanatuan City, Nueva Ecija', 'lat' => 15.4858, 'lng' => 120.9672],
        ['name' => 'Gapan City, Nueva Ecija', 'lat' => 15.3083, 'lng' => 120.9472],
        ['name' => 'Tarlac City, Tarlac', 'lat' => 15.4802, 'lng' => 120.5979],

        // Major Regional Hubs
        ['name' => 'Baguio City, Benguet', 'lat' => 16.4023, 'lng' => 120.5960],
        ['name' => 'Cebu City, Cebu', 'lat' => 10.3157, 'lng' => 123.8854],
        ['name' => 'Davao City, Davao del Sur', 'lat' => 7.1907, 'lng' => 125.4553],
        ['name' => 'Iloilo City, Iloilo', 'lat' => 10.7202, 'lng' => 122.5621],
        ['name' => 'Bacolod City, Negros Occidental', 'lat' => 10.6766, 'lng' => 122.9509],
        ['name' => 'Cagayan de Oro City, Misamis Oriental', 'lat' => 8.4822, 'lng' => 124.6472],
        ['name' => 'Zamboanga City, Zamboanga del Sur', 'lat' => 6.9214, 'lng' => 122.0790],
    ];

    $minDist = INF;
    $closest = '';

    foreach ($places as $p) {
        $dlat = deg2rad($p['lat'] - $lat);
        $dlng = deg2rad($p['lng'] - $lng);
        $a = sin($dlat/2) * sin($dlat/2) + cos(deg2rad($lat)) * cos(deg2rad($p['lat'])) * sin($dlng/2) * sin($dlng/2);
        $d = 2 * 6371 * asin(sqrt($a));
        if ($d < $minDist) {
            $minDist = $d;
            $closest = $p['name'];
        }
    }

    if ($minDist <= 35) {
        return $closest;
    }

    return sprintf('Coordinates: %.4f, %.4f', $lat, $lng);
}

/**
 * Sends official welcome & login credentials email to a newly created employee.
 */
function kmc_send_employee_credentials_email(array $emp): array {
    $toEmail      = trim((string)($emp['email'] ?? ''));
    $fullName     = trim((string)($emp['full_name'] ?? 'Employee'));
    $employeeCode = trim((string)($emp['employee_code'] ?? 'KMC-000'));
    $tempPassword = (string)($emp['temporary_password'] ?? '');
    $department   = trim((string)($emp['department'] ?? 'Operations'));
    $position     = trim((string)($emp['position'] ?? 'Team Member'));

    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host   = $_SERVER['HTTP_HOST'] ?? 'kmcastillo.com';
    $dirUrl = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '')), '/');
    $loginUrl = "{$scheme}://{$host}{$dirUrl}/login.php";

    $subject = "Welcome to KM Castillo — Your HRIS Employee Portal Login Credentials ({$employeeCode})";

    $safeName  = htmlspecialchars($fullName, ENT_QUOTES, 'UTF-8');
    $safeEmail = htmlspecialchars($toEmail, ENT_QUOTES, 'UTF-8');
    $safeCode  = htmlspecialchars($employeeCode, ENT_QUOTES, 'UTF-8');
    $safePass  = htmlspecialchars($tempPassword, ENT_QUOTES, 'UTF-8');
    $safeDept  = htmlspecialchars($department, ENT_QUOTES, 'UTF-8');
    $safePos   = htmlspecialchars($position, ENT_QUOTES, 'UTF-8');
    $safeUrl   = htmlspecialchars($loginUrl, ENT_QUOTES, 'UTF-8');

    $htmlBody = <<<HTML
<!DOCTYPE html>
<html>
<head><meta charset="UTF-8"></head>
<body style="margin:0;padding:24px;background:#f1f5f9;font-family:'Segoe UI',Arial,sans-serif;color:#0f172a;">
  <div style="max-width:600px;margin:0 auto;background:#ffffff;border-radius:14px;overflow:hidden;border:1px solid #e2e8f0;box-shadow:0 8px 24px rgba(15,23,42,0.06);">
    <div style="background:#09172a;color:#ffffff;padding:24px 28px;">
      <div style="font-size:11px;letter-spacing:1.2px;text-transform:uppercase;color:#38bdf8;font-weight:700;margin-bottom:4px;">K.M. CASTILLO TAX AND ACCOUNTING SERVICES</div>
      <h1 style="margin:0;font-size:20px;font-weight:800;">Welcome to KM Castillo HRIS Portal</h1>
    </div>
    <div style="padding:26px 28px;">
      <p style="margin:0 0 14px;font-size:14.5px;line-height:1.6;">Hello <b>{$safeName}</b>,</p>
      <p style="margin:0 0 18px;font-size:14px;color:#334155;line-height:1.6;">
        Your employee profile and 201 record have been created in the <b>KM Castillo Human Resources Information System (HRIS)</b> under <b>{$safeDept}</b> (<i>{$safePos}</i>). Below are your official sign-in credentials:
      </p>

      <div style="background:#f8fafc;border:1px solid #cbd5e1;border-radius:10px;padding:18px 20px;margin-bottom:18px;">
        <table style="width:100%;border-collapse:collapse;font-size:13.5px;">
          <tr>
            <td style="padding:6px 0;color:#64748b;width:155px;font-weight:600;">Portal Login URL:</td>
            <td style="padding:6px 0;"><a href="{$safeUrl}" style="color:#0284c7;font-weight:700;text-decoration:none;">{$safeUrl}</a></td>
          </tr>
          <tr>
            <td style="padding:6px 0;color:#64748b;font-weight:600;">Employee ID / Code:</td>
            <td style="padding:6px 0;font-weight:800;color:#0f172a;">{$safeCode}</td>
          </tr>
          <tr>
            <td style="padding:6px 0;color:#64748b;font-weight:600;">Login Email Address:</td>
            <td style="padding:6px 0;font-weight:700;color:#0f172a;">{$safeEmail}</td>
          </tr>
          <tr>
            <td style="padding:6px 0;color:#64748b;font-weight:600;">Temporary Password:</td>
            <td style="padding:6px 0;"><code style="background:#e0f2fe;color:#0369a1;padding:4px 10px;border-radius:6px;font-size:14px;font-weight:800;">{$safePass}</code></td>
          </tr>
        </table>
      </div>

      <div style="background:#fef3c7;border:1px solid #fcd34d;color:#92400e;border-radius:8px;padding:12px 15px;font-size:12.5px;line-height:1.5;margin-bottom:20px;">
        <b>🔒 First-Login Password Change Required:</b><br>
        For your account security, upon signing in for the first time with this temporary password, you will be prompted to set and confirm your own personal password.
      </div>

      <div style="text-align:center;margin:22px 0 8px;">
        <a href="{$safeUrl}" style="display:inline-block;background:#0284c7;color:#ffffff;text-decoration:none;font-weight:700;font-size:14px;padding:12px 26px;border-radius:8px;">Sign In to HRIS Employee Portal &rarr;</a>
      </div>
    </div>
    <div style="background:#f8fafc;border-top:1px solid #e2e8f0;padding:14px 28px;font-size:11.5px;color:#64748b;text-align:center;">
      &copy; K.M. Castillo Tax and Accounting Services &bull; 262 General Luna, Malabon City, Metro Manila
    </div>
  </div>
</body>
</html>
HTML;

    $plainBody = "Welcome to KM Castillo HRIS, {$fullName}!\n\n"
        . "Department: {$department} ({$position})\n"
        . "Portal Login URL: {$loginUrl}\n"
        . "Employee ID: {$employeeCode}\n"
        . "Login Email: {$toEmail}\n"
        . "Temporary Password: {$tempPassword}\n\n"
        . "IMPORTANT: On your first login, you will be required to change this temporary password to your own personal password.";

    // Save local archive copy in storage/sent_emails
    $sentDir = STORAGE_PATH . '/sent_emails';
    if (!is_dir($sentDir)) {
        @mkdir($sentDir, 0755, true);
    }
    $archiveFile = $sentDir . '/Credentials_' . date('Ymd_His') . '_' . preg_replace('/[^a-zA-Z0-9_-]/', '_', $employeeCode) . '.html';
    @file_put_contents($archiveFile, $htmlBody);

    // 1. Try SMTP mailer if configured
    $smtpMailerFile = __DIR__ . '/../Billing_SOA_and_Collection/smtp_mailer.php';
    if (is_file($smtpMailerFile)) {
        require_once $smtpMailerFile;
        if (function_exists('kmc_send_smtp_email')) {
            $creds = kmc_db_credentials();
            if (!empty($creds['smtp_pass'])) {
                $smtpRes = kmc_send_smtp_email([], $toEmail, $subject, $htmlBody, $plainBody);
                if (!empty($smtpRes['ok'])) {
                    return ['ok' => true, 'mode' => 'smtp', 'message' => "Credentials email sent via SMTP to {$toEmail}."];
                }
            }
        }
    }

    // 2. Hostinger / Standard PHP mail() dispatch with HTML MIME headers
    $fromEmail = 'no-reply@kmcastillo.com';
    $headers  = "MIME-Version: 1.0\r\n";
    $headers .= "Content-Type: text/html; charset=UTF-8\r\n";
    $headers .= "From: \"KM Castillo HRIS\" <{$fromEmail}>\r\n";
    $headers .= "Reply-To: admin@kmcastillo.com\r\n";
    $headers .= "X-Mailer: PHP/" . phpversion();

    $sent = @mail($toEmail, $subject, $htmlBody, $headers);
    return [
        'ok'      => true,
        'sent'    => (bool)$sent,
        'mode'    => $sent ? 'mail' : 'archived',
        'message' => $sent
            ? "Login credentials email sent to {$toEmail}!"
            : "Login credentials generated and archived for {$toEmail} (ready for Hostinger mail delivery)."
    ];
}

/**
 * Sends a branded HTML password reset link email (self-service forgot password)
 * or temporary password reset email (HR/Admin reset).
 */
function kmc_send_password_reset_email(array $info): array {
    $toEmail      = trim((string)($info['email'] ?? ''));
    $fullName     = trim((string)($info['full_name'] ?? 'Employee'));
    $employeeCode = trim((string)($info['employee_code'] ?? ''));
    $resetLink    = trim((string)($info['reset_link'] ?? ''));
    $tempPassword = (string)($info['temporary_password'] ?? '');
    $resetBy      = trim((string)($info['reset_by'] ?? ''));
    $isAdminReset = ($tempPassword !== '');

    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host   = $_SERVER['HTTP_HOST'] ?? 'kmcastillo.com';
    $dirUrl = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '')), '/');
    $loginUrl = "{$scheme}://{$host}{$dirUrl}/login.php";

    $safeName  = htmlspecialchars($fullName, ENT_QUOTES, 'UTF-8');
    $safeEmail = htmlspecialchars($toEmail, ENT_QUOTES, 'UTF-8');
    $safeCode  = htmlspecialchars($employeeCode, ENT_QUOTES, 'UTF-8');
    $safeLink  = htmlspecialchars($resetLink, ENT_QUOTES, 'UTF-8');
    $safePass  = htmlspecialchars($tempPassword, ENT_QUOTES, 'UTF-8');
    $safeBy    = htmlspecialchars($resetBy ?: 'HR / Admin', ENT_QUOTES, 'UTF-8');
    $safeLogin = htmlspecialchars($loginUrl, ENT_QUOTES, 'UTF-8');

    if ($isAdminReset) {
        $subject = "KM Castillo HRIS — Your Password Has Been Reset" . ($employeeCode ? " ({$employeeCode})" : "");
        $bodyBlock = <<<HTML
      <p style="margin:0 0 18px;font-size:14px;color:#334155;line-height:1.6;">
        Your <b>KM Castillo HRIS</b> account password has been reset by <b>{$safeBy}</b>. Use the temporary password below to sign in:
      </p>
      <div style="background:#f8fafc;border:1px solid #cbd5e1;border-radius:10px;padding:18px 20px;margin-bottom:18px;">
        <table style="width:100%;border-collapse:collapse;font-size:13.5px;">
          <tr>
            <td style="padding:6px 0;color:#64748b;width:155px;font-weight:600;">Portal Login URL:</td>
            <td style="padding:6px 0;"><a href="{$safeLogin}" style="color:#0284c7;font-weight:700;text-decoration:none;">{$safeLogin}</a></td>
          </tr>
          <tr>
            <td style="padding:6px 0;color:#64748b;font-weight:600;">Login Email:</td>
            <td style="padding:6px 0;font-weight:700;color:#0f172a;">{$safeEmail}</td>
          </tr>
          <tr>
            <td style="padding:6px 0;color:#64748b;font-weight:600;">Temporary Password:</td>
            <td style="padding:6px 0;"><code style="background:#e0f2fe;color:#0369a1;padding:4px 10px;border-radius:6px;font-size:14px;font-weight:800;">{$safePass}</code></td>
          </tr>
        </table>
      </div>
      <div style="background:#fef3c7;border:1px solid #fcd34d;color:#92400e;border-radius:8px;padding:12px 15px;font-size:12.5px;line-height:1.5;margin-bottom:20px;">
        <b>Password Change Required:</b><br>
        Upon signing in with this temporary password, you will be asked to create and confirm your own personal password.
      </div>
      <div style="text-align:center;margin:22px 0 8px;">
        <a href="{$safeLogin}" style="display:inline-block;background:#0284c7;color:#ffffff;text-decoration:none;font-weight:700;font-size:14px;padding:12px 26px;border-radius:8px;">Sign In to HRIS Portal &rarr;</a>
      </div>
HTML;
        $plainBody = "Hello {$fullName},\n\n"
            . "Your KM Castillo HRIS password has been reset by {$resetBy}.\n"
            . "Portal Login URL: {$loginUrl}\n"
            . "Login Email: {$toEmail}\n"
            . "Temporary Password: {$tempPassword}\n\n"
            . "Please sign in and set your new personal password immediately.";
    } else {
        $subject = "KM Castillo HRIS — Password Reset Request";
        $bodyBlock = <<<HTML
      <p style="margin:0 0 18px;font-size:14px;color:#334155;line-height:1.6;">
        We received a request to reset the password for your <b>KM Castillo HRIS</b> account (<b>{$safeEmail}</b>). Click the button below to choose a new password:
      </p>
      <div style="text-align:center;margin:24px 0;">
        <a href="{$safeLink}" style="display:inline-block;background:#0284c7;color:#ffffff;text-decoration:none;font-weight:700;font-size:14px;padding:13px 28px;border-radius:8px;">Reset My Password &rarr;</a>
      </div>
      <div style="background:#f8fafc;border:1px solid #cbd5e1;border-radius:10px;padding:14px 16px;margin-bottom:18px;font-size:12.5px;color:#475569;word-break:break-all;">
        If the button does not work, copy and paste this link into your browser:<br>
        <a href="{$safeLink}" style="color:#0284c7;">{$safeLink}</a>
      </div>
      <div style="background:#fef3c7;border:1px solid #fcd34d;color:#92400e;border-radius:8px;padding:12px 15px;font-size:12.5px;line-height:1.5;">
        <b>Security Notice:</b> This password reset link will expire in <b>30 minutes</b>. If you did not request a password reset, you can safely ignore this email.
      </div>
HTML;
        $plainBody = "Hello {$fullName},\n\n"
            . "We received a request to reset your KM Castillo HRIS password.\n"
            . "Reset your password within 30 minutes using this link:\n{$resetLink}\n\n"
            . "If you did not request this, you can safely ignore this email.";
    }

    $htmlBody = <<<HTML
<!DOCTYPE html>
<html>
<head><meta charset="UTF-8"></head>
<body style="margin:0;padding:24px;background:#f1f5f9;font-family:'Segoe UI',Arial,sans-serif;color:#0f172a;">
  <div style="max-width:600px;margin:0 auto;background:#ffffff;border-radius:14px;overflow:hidden;border:1px solid #e2e8f0;box-shadow:0 8px 24px rgba(15,23,42,0.06);">
    <div style="background:#09172a;color:#ffffff;padding:24px 28px;">
      <div style="font-size:11px;letter-spacing:1.2px;text-transform:uppercase;color:#38bdf8;font-weight:700;margin-bottom:4px;">K.M. CASTILLO TAX AND ACCOUNTING SERVICES</div>
      <h1 style="margin:0;font-size:20px;font-weight:800;">HRIS Password Reset</h1>
    </div>
    <div style="padding:26px 28px;">
      <p style="margin:0 0 14px;font-size:14.5px;line-height:1.6;">Hello <b>{$safeName}</b>,</p>
      {$bodyBlock}
    </div>
    <div style="background:#f8fafc;border-top:1px solid #e2e8f0;padding:14px 28px;font-size:11.5px;color:#64748b;text-align:center;">
      &copy; K.M. Castillo Tax and Accounting Services &bull; 262 General Luna, Malabon City, Metro Manila
    </div>
  </div>
</body>
</html>
HTML;

    $sentDir = STORAGE_PATH . '/sent_emails';
    if (!is_dir($sentDir)) {
        @mkdir($sentDir, 0755, true);
    }
    $tag = preg_replace('/[^a-zA-Z0-9_-]/', '_', $employeeCode ?: $toEmail);
    @file_put_contents($sentDir . '/PasswordReset_' . date('Ymd_His') . '_' . $tag . '.html', $htmlBody);

    $smtpMailerFile = __DIR__ . '/../Billing_SOA_and_Collection/smtp_mailer.php';
    if (is_file($smtpMailerFile)) {
        require_once $smtpMailerFile;
        if (function_exists('kmc_send_smtp_email')) {
            $creds = kmc_db_credentials();
            if (!empty($creds['smtp_pass'])) {
                $smtpRes = kmc_send_smtp_email([], $toEmail, $subject, $htmlBody, $plainBody);
                if (!empty($smtpRes['ok'])) {
                    return ['ok' => true, 'sent' => true, 'mode' => 'smtp', 'message' => "Password reset email sent via SMTP to {$toEmail}."];
                }
            }
        }
    }

    $fromEmail = 'no-reply@kmcastillo.com';
    $headers  = "MIME-Version: 1.0\r\n";
    $headers .= "Content-Type: text/html; charset=UTF-8\r\n";
    $headers .= "From: \"KM Castillo HRIS\" <{$fromEmail}>\r\n";
    $headers .= "Reply-To: admin@kmcastillo.com\r\n";
    $headers .= "X-Mailer: PHP/" . phpversion();

    $sent = @mail($toEmail, $subject, $htmlBody, $headers);
    return [
        'ok'      => true,
        'sent'    => (bool)$sent,
        'mode'    => $sent ? 'mail' : 'archived',
        'message' => $sent
            ? "Password reset email sent to {$toEmail}!"
            : "Password reset email generated and archived for {$toEmail}."
    ];
}

function kmc_hris_ensure_clients_table(PDO $pdo): void {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS enterprise_clients (
            id INT AUTO_INCREMENT PRIMARY KEY,
            client_code VARCHAR(32) NOT NULL UNIQUE,
            name VARCHAR(180) NOT NULL,
            module VARCHAR(180) NOT NULL,
            tier VARCHAR(40) NOT NULL DEFAULT 'Enterprise',
            uptime VARCHAR(20) NOT NULL DEFAULT '99.9%',
            status VARCHAR(40) NOT NULL DEFAULT 'Healthy',
            notes VARCHAR(500) NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    if ((int)$pdo->query('SELECT COUNT(*) FROM enterprise_clients')->fetchColumn() === 0) {
        $defaults = [
            ['CLN-101', 'Sun Maru Enterprise', 'Inventory & POS Suite', 'Enterprise', '99.9%', 'Healthy'],
            ['CLN-102', 'Marpe Logistics Corp', 'Cross-Platform Desktop (.exe)', 'Enterprise', '100%', 'Healthy'],
            ['CLN-103', 'CMR8 Trading Inc', 'KMC Connect Portal', 'Standard', '98.5%', 'Review Needed'],
            ['CLN-104', 'Apex Global Holdings', 'HRIS & Payroll Suite', 'Enterprise', '99.8%', 'Healthy'],
            ['CLN-105', 'Zenith Vanguard Solutions', 'Multi-Tenant SaaS Framework', 'Enterprise', '99.9%', 'Healthy'],
            ['CLN-106', 'Blue Ocean Technologies', 'Inventory Sync Engine', 'Standard', '99.1%', 'Healthy'],
            ['CLN-107', 'Vertex Prime Retail', 'Customer Showroom & POS', 'Enterprise', '99.5%', 'Healthy'],
            ['CLN-108', 'Golden Summit Distribution', 'Logistics Tracking API', 'Enterprise', '99.9%', 'Healthy'],
            ['CLN-109', 'Primecore Financial Group', 'Fintech Gateway & Ledger', 'Enterprise', '100%', 'Healthy'],
            ['CLN-110', 'Pacific Crest Logistics', 'Fleet Management App', 'Standard', '99.2%', 'Healthy'],
            ['CLN-111', 'OmniSource Supply Corp', 'B2B Procurement Hub', 'Enterprise', '99.7%', 'Healthy'],
            ['CLN-112', 'NovaTech Digital Systems', 'Cloud Payroll Engine', 'Enterprise', '99.9%', 'Healthy'],
            ['CLN-113', 'Atlas Freight International', 'Shipping Documentation', 'Standard', '98.8%', 'Review Needed'],
            ['CLN-114', 'Horizon Medical Supplies', 'Healthcare Inventory Suite', 'Enterprise', '99.9%', 'Healthy'],
            ['CLN-115', 'MetroLink Communications', 'Network Monitoring Tools', 'Enterprise', '100%', 'Healthy'],
            ['CLN-116', 'SilverLine Food Services', 'Franchise POS & Kitchen', 'Standard', '99.4%', 'Healthy'],
            ['CLN-117', 'Vanguard Security Services', 'Guard DTR & Dispatch', 'Enterprise', '99.8%', 'Healthy'],
            ['CLN-118', 'Crestview Property Group', 'Tenant Billing & Leasing', 'Enterprise', '99.9%', 'Healthy'],
            ['CLN-119', 'Beacon Energy Solutions', 'Smart Meter Analytics', 'Enterprise', '100%', 'Healthy'],
            ['CLN-120', 'Equinox Media Holdings', 'Advertising Campaign Ledger', 'Standard', '99.3%', 'Healthy'],
        ];
        $ins = $pdo->prepare('INSERT IGNORE INTO enterprise_clients (client_code, name, module, tier, uptime, status) VALUES (?, ?, ?, ?, ?, ?)');
        foreach ($defaults as $row) {
            $ins->execute($row);
        }
    }
}

function kmc_hris_get_clients(): array {
    try {
        $pdo = db();
        kmc_hris_ensure_clients_table($pdo);
        return $pdo->query('SELECT * FROM enterprise_clients ORDER BY id ASC')->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return [];
    }
}
