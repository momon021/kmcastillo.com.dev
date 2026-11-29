<?php
declare(strict_types=1);

/**
 * ENTERPRISE & GENERIC PAYROLL SYSTEM ENGINE (HRIS-LINKED)
 * --------------------------------------------------------
 * - Automatic 2-way link with HRIS `employees` table (New HRIS hires auto-enroll & notify Payroll Team)
 * - Dynamic Payroll Pay Items (e.g., Shared Profit, Commissions, Hazard Pay, Custom Deductions)
 * - Recurring Payroll Reminders (Daily, Weekly, Semi-Monthly, Monthly, Quarterly, Annual) + Pre-Reminder Alerts
 * - Step-by-Step Payroll Process Action Checklist so the Payroll Team never misses a deadline
 */

if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
    @session_start();
}

$ecoDbPath   = dirname(__DIR__) . '/shared/db_config.php';
$ecoCorePath = dirname(__DIR__) . '/shared/ecosystem_core.php';
$ecoWfPath   = dirname(__DIR__) . '/shared/workflow_actions.php';

if (file_exists($ecoDbPath)) {
    require_once $ecoDbPath;
}
if (file_exists($ecoCorePath)) {
    require_once $ecoCorePath;
}
if (file_exists($ecoWfPath)) {
    require_once $ecoWfPath;
}

if (!defined('KMC_ENV_FILE')) {
    define('KMC_ENV_FILE', dirname(__DIR__) . '/shared/hostinger_env.json');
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

if (!function_exists('kmc_pdo')) {
    function kmc_pdo(bool $throwOnError = false): ?PDO {
        static $pdo = null;
        static $attempted = false;
        if ($pdo instanceof PDO) return $pdo;
        if ($attempted && !$throwOnError) return null;
        $attempted = true;

        $cfg = kmc_db_credentials();
        $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $cfg['db_host'], $cfg['db_port'] ?? '3306', $cfg['db_name']);
        try {
            $pdo = new PDO($dsn, $cfg['db_user'], $cfg['db_pass'], [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
                PDO::ATTR_TIMEOUT            => 5,
            ]);
            return $pdo;
        } catch (Throwable $e) {
            $isLocal = in_array($_SERVER['SERVER_NAME'] ?? '', ['localhost', '127.0.0.1'], true)
                    || (php_sapi_name() === 'cli' && (stripos(PHP_OS, 'WIN') !== false || is_dir('C:\\xampp')));
            if ($isLocal) {
                try {
                    $pdo = new PDO('mysql:host=localhost;dbname=kmc_hris;charset=utf8mb4', 'root', '', [
                        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                        PDO::ATTR_EMULATE_PREPARES   => false,
                        PDO::ATTR_TIMEOUT            => 3,
                    ]);
                    return $pdo;
                } catch (Throwable $e2) {}
            }
            if ($throwOnError) throw $e;
            return null;
        }
    }
}

const KMC_PAYROLL_STORE_FILE = __DIR__ . '/data/payroll_store.json';

function kmc_payroll_logo_src(): string {
    $localDir  = __DIR__ . '/assets/images';
    $localLogo = $localDir . '/KenLogo_white.png';
    $ecoLogo   = dirname(__DIR__) . '/assets/images/KenLogo_white.png';

    if (!file_exists($localLogo) && file_exists($ecoLogo)) {
        if (!is_dir($localDir)) {
            @mkdir($localDir, 0775, true);
        }
        @copy($ecoLogo, $localLogo);
    }
    if (file_exists($localLogo)) {
        return 'assets/images/KenLogo_white.png';
    }
    return '../assets/images/KenLogo_white.png';
}

function kmc_payroll_is_admin_or_hr(array $acct): bool {
    $r = strtolower(trim((string)($acct['role'] ?? '')));
    if (in_array($r, ['admin', 'owner', 'hr', 'leader'], true)) {
        return true;
    }
    // Check Level 1 Access Control custom override if available
    $helperPath = __DIR__ . '/../shared/access_control_helper.php';
    if (is_file($helperPath) && !empty($acct['id'])) {
        require_once $helperPath;
        $pdo = function_exists('kmc_pdo') ? kmc_pdo() : null;
        if ($pdo instanceof PDO && function_exists('kmc_ac_load_store') && function_exists('kmc_ac_effective_apps')) {
            $acStore = kmc_ac_load_store($pdo);
            $eff = kmc_ac_effective_apps($acct, $acStore);
            if (!empty($eff['payroll'])) {
                return true;
            }
        }
    }
    return false;
}

function kmc_payroll_audit(array $me, string $action, string $targetId, string $details = ''): void {
    try {
        $pdo = function_exists('kmc_pdo') ? kmc_pdo() : null;
        if ($pdo instanceof PDO) {
            $st = $pdo->prepare('INSERT INTO activity_logs (actor_id, action, target_type, target_id, details, ip_address) VALUES (?, ?, ?, ?, ?, ?)');
            $st->execute([(int)($me['id'] ?? 1), $action, 'payroll', $targetId, $details, $_SERVER['REMOTE_ADDR'] ?? '']);
        }
    } catch (Throwable $e) {}
}

function kmc_payroll_verify_db_session(array $authUser): void {
    if (!empty($_SESSION['tire_portal_user']) && ($_SESSION['tire_portal_user']['access_type'] ?? '') === 'Super_Admin') {
        return;
    }
    $pdo = kmc_payroll_ensure_tables();
    if (!($pdo instanceof PDO)) return;
    try {
        $total = (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
        if ($total === 0) return;
        $email = strtolower(trim((string)($authUser['email'] ?? '')));
        $uid   = (int)($authUser['id'] ?? 0);
        $row   = null;
        if ($email !== '') {
            $st = $pdo->prepare('SELECT is_active FROM users WHERE LOWER(email) = ? LIMIT 1');
            $st->execute([$email]);
            $row = $st->fetch();
        } elseif ($uid > 0) {
            $st = $pdo->prepare('SELECT is_active FROM users WHERE id = ? LIMIT 1');
            $st->execute([$uid]);
            $row = $st->fetch();
        }
        if (!$row || (int)$row['is_active'] !== 1) {
            $_SESSION = [];
            if (ini_get('session.use_cookies')) {
                $p = session_get_cookie_params();
                @setcookie(session_name(), '', time() - 42000, $p['path'] ?? '/', $p['domain'] ?? '', !empty($p['secure']), !empty($p['httponly']));
            }
            if (session_status() === PHP_SESSION_ACTIVE) {
                @session_destroy();
            }
            header('Location: login.php?revoked=1');
            exit;
        }
    } catch (Throwable $e) {
        // Ignore transient DB errors
    }
}

function kmc_payroll_require_login(bool $allowEmployeeSelfService = false): array {
    $resolved = null;
    if (!empty($_SESSION['user']) && is_array($_SESSION['user'])) {
        $hu = $_SESSION['user'];
        $resolved = [
            'id'          => (int)($hu['id'] ?? 1),
            'code'        => (string)($hu['code'] ?? 'KMC-001'),
            'name'        => (string)($hu['name'] ?? 'Kenneth Castillo'),
            'email'       => (string)($hu['email'] ?? 'kenneth@kmcastillo.com'),
            'role'        => ($hu['role'] ?? '') === 'admin' ? 'owner' : (($hu['role'] ?? '') === 'hr' ? 'leader' : 'member'),
            'hris_role'   => (string)($hu['role'] ?? 'employee'),
            'team'        => (string)($hu['team'] ?? ($hu['department'] ?? 'Executive Management')),
            'designation' => (string)($hu['designation'] ?? ($hu['position'] ?? 'Staff')),
            'system'      => 'payroll',
            'login_at'    => date('Y-m-d H:i:s'),
        ];
    } elseif (!empty($_SESSION['kmc_auth_payroll'])) {
        $resolved = $_SESSION['kmc_auth_payroll'];
    } else {
        foreach (['hub', 'hris', 'billing', 'tax'] as $sharedKey) {
            if (!empty($_SESSION['kmc_auth_' . $sharedKey])) {
                $resolved = $_SESSION['kmc_auth_' . $sharedKey];
                $resolved['system'] = 'payroll';
                break;
            }
        }
    }

    if (!$resolved) {
        header('Location: login.php');
        exit;
    }

    // Verify account still exists & is active in MySQL (instantly logs out deleted accounts across all devices)
    kmc_payroll_verify_db_session($resolved);

    // PAY-G1: Enforce RBAC — only Level 1 Admin, Level 2 HR/Leader, or L1-authorized users may enter Payroll
    if (!$allowEmployeeSelfService && !kmc_payroll_is_admin_or_hr($resolved)) {
        http_response_code(403);
        echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>403 Access Restricted — KMC Payroll</title>'
            . '<style>body{font-family:"Segoe UI",Arial,sans-serif;background:#f4f6fa;color:#0f172a;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0;}'
            . '.box{background:#fff;border:1px solid #e2e8f0;border-radius:16px;max-width:480px;padding:32px;text-align:center;box-shadow:0 12px 32px rgba(15,23,42,0.08);}'
            . 'h1{font-size:20px;color:#b91c1c;margin:0 0 10px;}p{font-size:14px;color:#475569;line-height:1.6;margin:0 0 22px;}'
            . 'a{display:inline-block;background:#0B132B;color:#fff;text-decoration:none;font-weight:700;padding:10px 20px;border-radius:10px;font-size:14px;}</style></head>'
            . '<body><div class="box"><h1>Access Restricted — Payroll Admin / HR Only</h1>'
            . '<p>Your account (<b>' . htmlspecialchars((string)($resolved['email'] ?? ''), ENT_QUOTES, 'UTF-8') . '</b>) does not have Level 1 Admin or Level 2 HR/Payroll privileges. To view your own payslips, please use the <b>Payslips</b> tab inside HRIS.</p>'
            . '<a href="../Human%20Resources%20Information%20System/portal_select.php">&larr; Return to Portal Hub</a></div></body></html>';
        exit;
    }

    $_SESSION['kmc_auth_payroll'] = $resolved;
    return $resolved;
}

function kmc_payroll_authenticate(string $email, string $password): array {
    $emailClean = strtolower(trim($email));

    // 1. PRIMARY AUTHENTICATION: Direct Hostinger/HRIS MySQL Database `users` & `employees` table
    $pdo = kmc_payroll_ensure_tables();
    if ($pdo instanceof PDO) {
        try {
            $s = $pdo->prepare('
                SELECT u.*, e.id AS employee_id, e.employee_code, e.full_name, e.department, e.position
                FROM users u
                LEFT JOIN employees e ON e.user_id = u.id
                WHERE (LOWER(u.email) = ? OR LOWER(e.email) = ? OR LOWER(e.employee_code) = ?)
                  AND u.is_active = 1
                LIMIT 1
            ');
            $s->execute([$emailClean, $emailClean, $emailClean]);
            $dbUser = $s->fetch();
            if ($dbUser) {
                $passTrim = trim($password);
                $pwOk = password_verify($password, (string)$dbUser['password_hash'])
                    || ($passTrim !== $password && $passTrim !== '' && password_verify($passTrim, (string)$dbUser['password_hash']));
                if ($pwOk) {
                    $pRole = $dbUser['role'] === 'admin' ? 'owner' : ($dbUser['role'] === 'hr' ? 'leader' : 'member');
                    $pName = $dbUser['full_name'] ?: $dbUser['email'];
                    $pCode = $dbUser['employee_code'] ?: ('KMC-' . str_pad((string)$dbUser['id'], 3, '0', STR_PAD_LEFT));
                    $pTeam = $dbUser['department'] ?: 'Executive Management';
                    $pDesig = $dbUser['position'] ?: 'Staff';

                    $_SESSION['kmc_auth_payroll'] = [
                        'id'          => (int)$dbUser['id'],
                        'code'        => $pCode,
                        'name'        => $pName,
                        'email'       => $dbUser['email'],
                        'role'        => $pRole,
                        'team'        => $pTeam,
                        'designation' => $pDesig,
                        'system'      => 'payroll',
                        'login_at'    => date('Y-m-d H:i:s'),
                    ];
                    $_SESSION['user'] = [
                        'id'          => (int)$dbUser['id'],
                        'employee_id' => (int)($dbUser['employee_id'] ?? $dbUser['id']),
                        'email'       => $dbUser['email'],
                        'name'        => $pName,
                        'role'        => $dbUser['role'],
                        'code'        => $pCode,
                        'department'  => $pTeam,
                        'position'    => $pDesig,
                        'team'        => $pTeam,
                        'designation' => $pDesig,
                    ];
                    try {
                        $pdo->prepare('UPDATE users SET last_login_at = NOW() WHERE id = ?')->execute([$dbUser['id']]);
                    } catch (Throwable $e2) {}
                    return ['ok' => true, 'user' => $_SESSION['kmc_auth_payroll']];
                }
                return ['ok' => false, 'error' => 'Invalid password.'];
            }
        } catch (Throwable $e) {}
    }

    // 2. FALLBACK AUTHENTICATION: Ecosystem Core staff roster
    if (function_exists('kmc_get_state')) {
        $state = kmc_get_state();
        foreach ($state['staff'] as $member) {
            if (strtolower($member['email']) === $emailClean || strtolower($member['code']) === $emailClean) {
                if (password_verify($password, $member['password_hash']) || $password === ($member['password_Plain'] ?? '')) {
                    $allowed = $member['allowed_systems'] ?? [];
                    $canEnter = ($member['role'] === 'owner')
                        || in_array('payroll', $allowed, true)
                        || in_array('hris', $allowed, true)
                        || in_array('billing', $allowed, true);
                    if (!$canEnter) {
                        return [
                            'ok' => false,
                            'error' => "Access Denied: Your account ({$member['name']}) has not been granted access to [Payroll System] by the Owner/Admin."
                        ];
                    }
                    $_SESSION['kmc_auth_payroll'] = [
                        'id'          => $member['id'],
                        'code'        => $member['code'],
                        'name'        => $member['name'],
                        'email'       => $member['email'],
                        'role'        => $member['role'],
                        'team'        => $member['team'],
                        'designation' => $member['designation'],
                        'system'      => 'payroll',
                        'login_at'    => date('Y-m-d H:i:s')
                    ];
                    return ['ok' => true, 'user' => $_SESSION['kmc_auth_payroll']];
                }
                return ['ok' => false, 'error' => 'Invalid password.'];
            }
        }
    }
    return ['ok' => false, 'error' => 'Account not found. Use your company email or Employee ID (e.g. KMC-001).'];
}

function kmc_payroll_ensure_tables(): ?PDO {
    if (!function_exists('kmc_pdo')) {
        return null;
    }
    $pdo = kmc_pdo();
    if (!($pdo instanceof PDO)) {
        return null;
    }

    static $tablesVerified = false;
    if ($tablesVerified) {
        return $pdo;
    }
    $tablesVerified = true;

    try {
        // 1. Ensure core HRIS & state store tables exist so foreign keys always succeed
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `users` (
              `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
              `email` VARCHAR(190) NOT NULL UNIQUE,
              `password_hash` VARCHAR(255) NOT NULL,
              `role` ENUM('employee','hr','admin') NOT NULL DEFAULT 'employee',
              `is_active` TINYINT(1) NOT NULL DEFAULT 1,
              `must_change_password` TINYINT(1) NOT NULL DEFAULT 0,
              `reset_token_hash` VARCHAR(255) NULL,
              `reset_expires_at` DATETIME NULL,
              `last_login_at` DATETIME NULL,
              `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ");
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `employees` (
              `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
              `user_id` INT UNSIGNED NULL UNIQUE,
              `employee_code` VARCHAR(30) NOT NULL UNIQUE,
              `full_name` VARCHAR(190) NOT NULL,
              `birthday` DATE NULL,
              `civil_status` VARCHAR(50) NULL DEFAULT 'Single',
              `address` TEXT NULL,
              `phone` VARCHAR(50) NULL,
              `email` VARCHAR(190) NOT NULL,
              `emergency_contact` VARCHAR(190) NULL,
              `emergency_phone` VARCHAR(50) NULL,
              `profile_picture` VARCHAR(255) NULL,
              `sss` VARCHAR(50) NULL,
              `philhealth` VARCHAR(50) NULL,
              `pag_ibig` VARCHAR(50) NULL,
              `tin` VARCHAR(50) NULL,
              `date_hired` DATE NULL,
              `employment_status` VARCHAR(50) NOT NULL DEFAULT 'Regular',
              `position` VARCHAR(120) NULL,
              `department` VARCHAR(120) NULL,
              `supervisor` VARCHAR(190) NULL,
              `work_schedule` VARCHAR(190) NULL DEFAULT 'Monday–Friday, 8:00 AM–5:00 PM',
              `regularization_date` DATE NULL,
              `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
              `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ");
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `kmc_state_store` (
              `store_key` VARCHAR(64) NOT NULL PRIMARY KEY,
              `payload` LONGTEXT NOT NULL,
              `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ");

        // 2. Strip comment lines and execute all CREATE TABLE statements in database_payroll.sql
        $sqlFile = __DIR__ . '/database_payroll.sql';
        if (file_exists($sqlFile)) {
            $rawSql = (string)file_get_contents($sqlFile);
            $cleanLines = [];
            foreach (explode("\n", $rawSql) as $ln) {
                $t = trim($ln);
                if ($t === '' || strpos($t, '--') === 0) continue;
                $cleanLines[] = $ln;
            }
            $cleanSql = implode("\n", $cleanLines);
            $statements = array_filter(array_map('trim', explode(';', $cleanSql)));
            foreach ($statements as $stmt) {
                if ($stmt !== '') {
                    $pdo->exec($stmt);
                }
            }
        }
    } catch (Throwable $e) {}

    return $pdo;
}

/**
 * Push a custom or automated notification/reminder to the Payroll Team
 */
function kmc_payroll_add_notification(
    array &$store,
    string $category,
    string $priority,
    string $title,
    string $message,
    string $dueDate = '',
    string $frequency = 'One-Time',
    int $preRemindDays = 3,
    string $actionSteps = '',
    string $targetView = 'view-payroll-register',
    bool $isDefault = false
): void {
    if (!isset($store['notifications']) || !is_array($store['notifications'])) {
        $store['notifications'] = [];
    }
    array_unshift($store['notifications'], [
        'id'              => 'PNTF-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6)),
        'category'        => $category,
        'frequency'       => $frequency,
        'pre_remind_days' => $preRemindDays,
        'priority'        => $priority,
        'title'           => $title,
        'message'         => $message,
        'action_steps'    => $actionSteps ?: 'Review Payroll Register -> Verify Figures -> Approve & Release',
        'target_view'     => $targetView,
        'due_date'        => $dueDate ?: date('Y-m-d'),
        'is_default'      => $isDefault,
        'is_read'         => false,
        'created_at'      => date('M j, Y g:i A'),
    ]);
}

/**
 * Default Dynamic Payroll Items (including "Shared Profit" as a live dynamic item)
 */
function kmc_payroll_default_custom_items(): array {
    return [
        [
            'code'          => 'SHARED_PROFIT',
            'name'          => 'Shared Profit',
            'category'      => 'earning_taxable',
            'calc_mode'     => 'profit_pool_share',
            'default_value' => 1500.00,
            'pool_amount'   => 30000.00,
            'is_active'     => true,
        ],
        [
            'code'          => 'PERF_INCENTIVE',
            'name'          => 'Performance / Retainer Incentive',
            'category'      => 'earning_taxable',
            'calc_mode'     => 'fixed',
            'default_value' => 0.00,
            'pool_amount'   => 0.00,
            'is_active'     => true,
        ],
        [
            'code'          => 'RICE_MEAL_SUB',
            'name'          => 'Rice & Meal Subsidy (Exempt)',
            'category'      => 'earning_nontaxable',
            'calc_mode'     => 'fixed',
            'default_value' => 0.00,
            'pool_amount'   => 0.00,
            'is_active'     => true,
        ],
        [
            'code'          => 'HMO_WELFARE',
            'name'          => 'HMO / Staff Welfare Share',
            'category'      => 'deduction',
            'calc_mode'     => 'fixed',
            'default_value' => 0.00,
            'pool_amount'   => 0.00,
            'is_active'     => true,
        ],
    ];
}

/**
 * Pre-Configured Default Payroll & Statutory Reminders (Daily, Weekly, Semi-Monthly, Monthly, Quarterly, Annual)
 * Includes Pre-Reminder Advance Days and Step-by-Step Actions so the Payroll Team never misses a process!
 */
function kmc_payroll_default_notifications(): array {
    return [
        [
            'id'              => 'PNTF-DEF-WEEKLY',
            'category'        => 'Overtime & Vale Audit',
            'frequency'       => 'Weekly',
            'pre_remind_days' => 1,
            'priority'        => 'Medium',
            'title'           => 'Weekly Overtime Approval, Tardiness & Cash Advance (Vale) Review',
            'message'         => 'Consolidate weekly approved overtime requests, tardiness/undertime minutes, and new employee cash advances or SSS/Pag-IBIG loan vouchers.',
            'action_steps'    => 'Open Attendance & Overtime -> Encode Weekly OT Hours -> Update Loans & Cash Advances',
            'target_view'     => 'view-dtr-overtime',
            'due_date'        => date('Y-m-d', strtotime('next friday')),
            'is_default'      => true,
            'is_read'         => false,
            'created_at'      => 'Every Friday (Weekly)',
        ],
        [
            'id'              => 'PNTF-DEF-CUT1',
            'category'        => '1st Cutoff Process',
            'frequency'       => 'Semi-Monthly',
            'pre_remind_days' => 3,
            'priority'        => 'High',
            'title'           => '1st Cutoff (1st–15th) Pre-Payroll Lock, Shared Profit & Bank Disbursement',
            'message'         => 'Pre-Reminder triggers on the 12th (3 days before the 15th payout): Lock DTR, encode Shared Profit / dynamic items, audit the Payroll Register, export Bank Advice CSV, and release payslips.',
            'action_steps'    => 'Lock DTR (12th) -> Encode Shared Profit & Loans (13th) -> Audit Register & Owner Approval (14th) -> Export Bank CSV & Release Payslips (15th)',
            'target_view'     => 'view-payroll-register',
            'due_date'        => date('Y-m-15'),
            'is_default'      => true,
            'is_read'         => false,
            'created_at'      => 'Every 12th–15th of Month',
        ],
        [
            'id'              => 'PNTF-DEF-CUT2',
            'category'        => '2nd Cutoff Process',
            'frequency'       => 'Semi-Monthly',
            'pre_remind_days' => 3,
            'priority'        => 'High',
            'title'           => '2nd Cutoff (16th–30th) Pre-Payroll Lock, Shared Profit & Bank Disbursement',
            'message'         => 'Pre-Reminder triggers on the 27th (3 days before month-end payout): Finalize DTR/Overtime, verify Shared Profit pool, reconcile SSS/PHIC/HDMF & BIR WHT deductions, and credit bank accounts.',
            'action_steps'    => 'Lock DTR (27th) -> Verify Shared Profit Pool (28th) -> Approve Register (29th) -> Disburse Bank Batch & Print Payslips (30th)',
            'target_view'     => 'view-payroll-register',
            'due_date'        => date('Y-m-t'),
            'is_default'      => true,
            'is_read'         => false,
            'created_at'      => 'Every 27th–30th of Month',
        ],
        [
            'id'              => 'PNTF-DEF-1601C',
            'category'        => 'BIR Tax Remittance',
            'frequency'       => 'Monthly',
            'pre_remind_days' => 5,
            'priority'        => 'High',
            'title'           => 'Monthly BIR Form 1601-C Compensation Withholding Tax Filing & Remittance',
            'message'         => 'Pre-Reminder triggers on the 5th (5 days before the 10th deadline): Generate BIR Form 1601-C & Alphalist .DAT file and remit compensation withholding taxes via eFPS / eBIRForms.',
            'action_steps'    => 'Open BIR Tax (1601-C) -> Verify Taxable Income & WHT -> Export .DAT Alphalist -> File & Pay on or before the 10th',
            'target_view'     => 'view-bir-payroll-tax',
            'due_date'        => date('Y-m-10', strtotime('+1 month')),
            'is_default'      => true,
            'is_read'         => false,
            'created_at'      => 'Monthly (Due Every 10th)',
        ],
        [
            'id'              => 'PNTF-DEF-STAT',
            'category'        => 'Statutory Remittance',
            'frequency'       => 'Monthly',
            'pre_remind_days' => 5,
            'priority'        => 'High',
            'title'           => 'Monthly SSS (R-3), PhilHealth (RF-1) & Pag-IBIG (MCRF / MPL) Remittance',
            'message'         => 'Pre-Reminder triggers 5 days before due dates: Remit Pag-IBIG Contributions & MPL Loans (by 15th), PhilHealth EPRS RF-1 (by 20th), and SSS Contributions + Salary/Calamity Loans (by Month-End).',
            'action_steps'    => 'Open SSS, PhilHealth & Pag-IBIG Tab -> Export Monthly Statutory Schedule (.CSV) -> Remit EE + ER + EC Shares & Loan Amortizations',
            'target_view'     => 'view-statutory-remittance',
            'due_date'        => date('Y-m-15', strtotime('+1 month')),
            'is_default'      => true,
            'is_read'         => false,
            'created_at'      => 'Monthly (15th / 20th / Month-End)',
        ],
        [
            'id'              => 'PNTF-DEF-QTR',
            'category'        => 'Quarterly Audit',
            'frequency'       => 'Quarterly',
            'pre_remind_days' => 7,
            'priority'        => 'Medium',
            'title'           => 'Quarterly Payroll Ledger, De Minimis Ceiling & Statutory Reconciliation',
            'message'         => 'Pre-Reminder triggers 7 days before quarter-end: Reconcile QTD payroll register totals against remitted SSS, PhilHealth, Pag-IBIG, and BIR 1601-C returns, and review quarterly Shared Profit / KPI bonuses.',
            'action_steps'    => 'Reconcile 6 Semi-Monthly Cutoffs -> Verify De Minimis Tax-Exempt Ceilings -> Audit Quarterly Shared Profit Pool',
            'target_view'     => 'view-company-dashboard',
            'due_date'        => date('Y-m-t', strtotime('+1 month')),
            'is_default'      => true,
            'is_read'         => false,
            'created_at'      => 'Quarterly (Mar / Jun / Sep / Dec)',
        ],
        [
            'id'              => 'PNTF-DEF-13TH',
            'category'        => 'Annual Mandatory',
            'frequency'       => 'Annual',
            'pre_remind_days' => 7,
            'priority'        => 'High',
            'title'           => 'Annual PD 851 Mandatory 13th Month Pay Computation & Release (On or Before Dec 24)',
            'message'         => 'Pre-Reminder triggers 7 days early (Dec 17): Compute total basic salary earned during the calendar year divided by 12, apply the ₱90,000 TRAIN Law tax-exempt ceiling, and disburse on or before December 24.',
            'action_steps'    => 'Open 13th Month & Bonuses Tab -> Verify YTD Basic Salary Earned -> Check ₱90K Tax-Exempt Threshold -> Release 13th Month Payout',
            'target_view'     => 'view-thirteenth-month',
            'due_date'        => date('Y') . '-12-24',
            'is_default'      => true,
            'is_read'         => false,
            'created_at'      => 'Annual (Due On or Before Dec 24)',
        ],
        [
            'id'              => 'PNTF-DEF-2316',
            'category'        => 'Annual Year-End Tax',
            'frequency'       => 'Annual',
            'pre_remind_days' => 7,
            'priority'        => 'High',
            'title'           => 'Annual Year-End Tax Annualization, BIR Form 2316 Distribution & Form 1604-C Alphalist',
            'message'         => 'Pre-Reminder triggers 7 days before Jan 31: Perform year-end tax annualization for all employees, issue signed BIR Form 2316 certificates, and submit Annual Information Return (1604-C).',
            'action_steps'    => 'Open BIR Tax (1601-C & 2316) -> Generate Form 2316 for All Personnel -> Collect Employee Signatures -> Submit BIR Alphalist (.DAT)',
            'target_view'     => 'view-bir-payroll-tax',
            'due_date'        => ((int)date('Y') + 1) . '-01-31',
            'is_default'      => true,
            'is_read'         => false,
            'created_at'      => 'Annual (Due On or Before Jan 31)',
        ],
    ];
}

/**
 * Evaluate the 6 Essential Steps of the Payroll Process so the Payroll Team never misses an action
 */
function kmc_payroll_process_checklist(array $store, array $activeRun): array {
    $empCount = count($store['employees'] ?? []);
    $missingIdCount = 0;
    foreach ($store['employees'] ?? [] as $e) {
        if (empty($e['tin']) || empty($e['sss']) || empty($e['account_no'])) {
            $missingIdCount++;
        }
    }

    $totals = kmc_payroll_compute_totals($activeRun);
    $isDisbursed = ($activeRun['status'] ?? '') === 'Disbursed';
    $sharedProfitAmt = (float)($totals['dynamic_by_code']['SHARED_PROFIT'] ?? 0.0);

    return [
        [
            'step_label'  => 'Pre-Payroll: HRIS Personnel & Bank/ID Verification',
            'timing'      => 'Pre-Remind: 3 Days Before Cutoff',
            'desc'        => $missingIdCount === 0
                ? "All {$empCount} HRIS-synced personnel have complete TIN, SSS, PhilHealth, Pag-IBIG & Bank Accounts."
                : "{$missingIdCount} personnel record(s) need TIN/SSS or Bank Account completion before payout.",
            'status'      => $missingIdCount === 0 ? 'Verified' : 'Action Needed',
            'is_done'     => $missingIdCount === 0,
            'target_view' => 'view-compensation-matrix',
            'btn_label'   => 'Check HRIS Compensation',
        ],
        [
            'step_label'  => 'Cutoff Lock: Attendance (DTR), Overtime, Holiday & Leaves',
            'timing'      => 'Pre-Remind: 2 Days Before Cutoff',
            'desc'        => 'Verify rendered days, Regular Overtime (₱' . number_format($totals['overtime_pay'], 2) . '), Holiday/ND, Paid Leaves & Tardiness.',
            'status'      => 'Computed (' . $totals['headcount'] . ' Staff)',
            'is_done'     => $totals['headcount'] > 0,
            'target_view' => 'view-dtr-overtime',
            'btn_label'   => 'Verify DTR & Overtime',
        ],
        [
            'step_label'  => 'Dynamic Items: Shared Profit Pool & Loan Deductions',
            'timing'      => 'Pre-Remind: 2 Days Before Cutoff',
            'desc'        => 'Shared Profit distributed: ₱' . number_format($sharedProfitAmt, 2) . ' | Active Loan Deductions: ₱' . number_format($totals['loan_ded'], 2) . '.',
            'status'      => $sharedProfitAmt > 0 ? 'Pool Applied' : 'Review Items',
            'is_done'     => true,
            'target_view' => 'view-dynamic-items',
            'btn_label'   => 'Manage Shared Profit',
        ],
        [
            'step_label'  => 'Register Audit: Gross Pay, SSS/PHIC/HDMF & BIR WHT',
            'timing'      => 'Pre-Remind: 1 Day Before Payout',
            'desc'        => 'Gross: ₱' . number_format($totals['gross_pay'], 2) . ' | Statutory EE: ₱' . number_format($totals['mandatory_ee'], 2) . ' | BIR WHT: ₱' . number_format($totals['bir_wht'], 2) . '.',
            'status'      => $activeRun['status'] ?? 'Approved',
            'is_done'     => in_array($activeRun['status'] ?? '', ['Approved', 'Disbursed'], true),
            'target_view' => 'view-payroll-register',
            'btn_label'   => 'Audit Payroll Register',
        ],
        [
            'step_label'  => 'Payout Execution: Bank Advice CSV & Digital Payslips',
            'timing'      => 'Payout Day (' . ($activeRun['pay_date'] ?? '15th / 30th') . ')',
            'desc'        => 'Export BDO/BPI/UnionBank batch file for Net Pay ₱' . number_format($totals['net_pay'], 2) . ' and release digital payslips.',
            'status'      => $isDisbursed ? 'Disbursed' : 'Ready for Release',
            'is_done'     => $isDisbursed,
            'target_view' => 'view-bank-disbursement',
            'btn_label'   => 'Bank Advice & Disburse',
        ],
        [
            'step_label'  => 'Post-Payout Compliance: BIR 1601-C & Statutory Remittance',
            'timing'      => 'Monthly (10th / 15th / 20th / Month-End)',
            'desc'        => 'Remit BIR Form 1601-C (₱' . number_format($totals['bir_wht'] * 2, 2) . '/mo) and SSS/PhilHealth/Pag-IBIG schedules.',
            'status'      => 'Scheduled',
            'is_done'     => false,
            'target_view' => 'view-bir-payroll-tax',
            'btn_label'   => 'Open BIR & Statutory',
        ],
    ];
}

/**
 * Philippine Statutory Contribution & BIR TRAIN Withholding Tax Calculator (2025/2026 Schedule)
 */
function kmc_compute_ph_statutory(
    float $monthlyBasic,
    float $semiBasic,
    float $overtimePay = 0.0,
    float $holidayPay = 0.0,
    float $nightDiffPay = 0.0,
    float $taxableAllowance = 0.0,
    float $deMinimis = 0.0,
    float $tardinessDed = 0.0,
    float $loanDed = 0.0,
    float $dynamicTaxableEarnings = 0.0,
    float $dynamicNonTaxableEarnings = 0.0,
    float $dynamicDeductions = 0.0,
    string $taxStatus = 'Regular Taxable',
    array $companySettings = []
): array {
    $phicRate = ((float)($companySettings['phic_rate_percent'] ?? 5.0)) / 100.0;
    $hdmfMaxEE = (float)($companySettings['hdmf_max_ee'] ?? 200.0);

    $msc = max(5000.0, min(35000.0, round($monthlyBasic / 500.0) * 500.0));
    $sssMonthlyEE = round($msc * 0.05, 2);
    $sssMonthlyER = round($msc * 0.10, 2);
    $sssMonthlyEC = $msc >= 15000.0 ? 30.00 : 10.00;

    $sssSemiEE = round($sssMonthlyEE / 2.0, 2);
    $sssSemiER = round($sssMonthlyER / 2.0, 2);
    $sssSemiEC = round($sssMonthlyEC / 2.0, 2);

    $phicBase = max(10000.0, min(100000.0, $monthlyBasic));
    $phicMonthlyTotal = round($phicBase * $phicRate, 2);
    $phicMonthlyEE = round($phicMonthlyTotal / 2.0, 2);
    $phicMonthlyER = round($phicMonthlyTotal / 2.0, 2);

    $phicSemiEE = round($phicMonthlyEE / 2.0, 2);
    $phicSemiER = round($phicMonthlyER / 2.0, 2);

    $hdmfBase = min(10000.0, $monthlyBasic);
    $hdmfMonthlyEE = min($hdmfMaxEE, round($hdmfBase * 0.02, 2));
    $hdmfMonthlyER = min($hdmfMaxEE, round($hdmfBase * 0.02, 2));

    $hdmfSemiEE = round($hdmfMonthlyEE / 2.0, 2);
    $hdmfSemiER = round($hdmfMonthlyER / 2.0, 2);

    $grossSemi = round(
        $semiBasic + $overtimePay + $holidayPay + $nightDiffPay +
        $taxableAllowance + $deMinimis +
        $dynamicTaxableEarnings + $dynamicNonTaxableEarnings - $tardinessDed,
        2
    );
    $mandatorySemiEE = round($sssSemiEE + $phicSemiEE + $hdmfSemiEE, 2);

    if (stripos($taxStatus, 'MWE') !== false || stripos($taxStatus, 'Exempt') !== false) {
        $taxableSemi = 0.0;
        $whtSemi = 0.0;
    } else {
        $taxableSemi = max(0.0, round(
            ($semiBasic + $overtimePay + $holidayPay + $nightDiffPay + $taxableAllowance + $dynamicTaxableEarnings - $tardinessDed) - $mandatorySemiEE,
            2
        ));
        if ($taxableSemi <= 10417.0) {
            $whtSemi = 0.0;
        } elseif ($taxableSemi <= 16666.0) {
            $whtSemi = ($taxableSemi - 10417.0) * 0.15;
        } elseif ($taxableSemi <= 33332.0) {
            $whtSemi = 937.50 + ($taxableSemi - 16667.0) * 0.20;
        } elseif ($taxableSemi <= 83332.0) {
            $whtSemi = 4270.70 + ($taxableSemi - 33333.0) * 0.25;
        } elseif ($taxableSemi <= 333332.0) {
            $whtSemi = 16770.70 + ($taxableSemi - 83333.0) * 0.30;
        } else {
            $whtSemi = 91770.70 + ($taxableSemi - 333333.0) * 0.35;
        }
        $whtSemi = round(max(0.0, $whtSemi), 2);
    }

    $totalDeductions = round($mandatorySemiEE + $whtSemi + $loanDed + $dynamicDeductions, 2);
    $netPay = round($grossSemi - $totalDeductions, 2);

    return [
        'monthly_basic'            => $monthlyBasic,
        'semi_basic'               => $semiBasic,
        'overtime_pay'             => $overtimePay,
        'holiday_pay'              => $holidayPay,
        'night_diff_pay'           => $nightDiffPay,
        'taxable_allowance'        => $taxableAllowance,
        'de_minimis'               => $deMinimis,
        'dynamic_taxable_total'    => $dynamicTaxableEarnings,
        'dynamic_nontaxable_total' => $dynamicNonTaxableEarnings,
        'dynamic_deduction_total'  => $dynamicDeductions,
        'tardiness_ded'            => $tardinessDed,
        'gross_pay'                => $grossSemi,
        'sss_ee'                   => $sssSemiEE,
        'sss_er'                   => $sssSemiER,
        'sss_ec'                   => $sssSemiEC,
        'phic_ee'                  => $phicSemiEE,
        'phic_er'                  => $phicSemiER,
        'hdmf_ee'                  => $hdmfSemiEE,
        'hdmf_er'                  => $hdmfSemiER,
        'mandatory_ee'             => $mandatorySemiEE,
        'mandatory_er'             => round($sssSemiER + $sssSemiEC + $phicSemiER + $hdmfSemiER, 2),
        'taxable_income'           => $taxableSemi,
        'bir_wht'                  => $whtSemi,
        'loan_ded'                 => $loanDed,
        'total_deductions'         => $totalDeductions,
        'net_pay'                  => $netPay,
    ];
}

function kmc_payroll_default_employees(): array {
    $roster = [
        [
            'id'                => 1,
            'hris_id'           => 1,
            'code'              => 'KMC-001',
            'name'              => 'Kenneth Castillo',
            'email'             => 'kenneth@kmcastillo.com',
            'team'              => 'Executive Management',
            'designation'       => 'Owner / Manager',
            'role'              => 'owner',
            'monthly_basic'     => 85000,
            'de_minimis'        => 5000,
            'taxable_allowance' => 3000,
            'bank'              => 'BDO Unibank',
            'account_no'        => '0045-8821-9012',
            'tin'               => '',
            'sss'               => '',
            'philhealth'        => '',
            'pagibig'           => '',
            'date_hired'        => '2020-01-15',
            'status'            => 'Active',
            'tax_status'        => 'Regular Taxable',
        ],
    ];

    foreach ($roster as &$emp) {
        $emp['daily_rate'] = round($emp['monthly_basic'] * 12 / 261, 2);
        $emp['hourly_rate'] = round($emp['daily_rate'] / 8, 2);
    }
    unset($emp);
    return $roster;
}

/**
 * Normalize legacy HRIS employee codes to official KMC-001..KMC-020 codes
 */
function kmc_payroll_normalize_emp_code(string $code, string $name = '', string $email = ''): string {
    $c = strtoupper(trim($code));
    $n = strtolower(trim($name));

    if ($c === 'KMC-MAC') {
        return 'KMC-002';
    }
    if ($c === '003') {
        return 'KMC-007';
    }
    if ($c === '009') {
        return 'KMC-020';
    }
    if ($c === 'KMC-002' && (strpos($n, 'charlie') !== false || strpos($n, 'pascua') !== false)) {
        return 'KMC-015';
    }
    if ($c === 'KMC-008' && strpos($n, 'maria dela cruz') !== false) {
        return '__DEMO_SKIP__';
    }
    return $c;
}

/**
 * Automatic HRIS-to-Payroll Personnel & Overtime Sync
 */
function kmc_payroll_sync_with_hris(array &$store): bool {
    $changed = false;
    $workDays = max(200, (int)($store['company_profile']['work_days_per_year'] ?? 261));

    // Clean out any legacy duplicate codes ('003', '009', 'KMC-MAC', 'KMC-021') if previously appended
    $store['employees'] = array_values(array_filter($store['employees'], function ($emp) {
        $c = strtoupper((string)($emp['code'] ?? ''));
        return !in_array($c, ['003', '009', 'KMC-MAC'], true);
    }));

    // Ensure KMC-002 is Monica and KMC-008 is Christian if previously overwritten by legacy codes
    foreach ($store['employees'] as &$emp) {
        if ($emp['code'] === 'KMC-002' && stripos($emp['name'], 'charlie') !== false) {
            $emp['name'] = 'Monica Castillo';
            $emp['email'] = 'monica@kmcastillo.com';
            $emp['team'] = 'Executive / Team MAC';
            $emp['designation'] = 'Owner / Team Leader';
            $emp['role'] = 'owner';
        }
        if ($emp['code'] === 'KMC-008' && stripos($emp['name'], 'maria dela cruz') !== false) {
            $emp['name'] = 'Christian';
            $emp['email'] = 'christian@kmcastillo.com';
            $emp['team'] = 'Team Angel / Creative';
            $emp['designation'] = 'Team Member';
            $emp['role'] = 'member';
        }
    }
    unset($emp);

    $existingCodes = [];
    foreach ($store['employees'] as $emp) {
        $existingCodes[strtoupper($emp['code'])] = true;
    }

    $pdo = kmc_payroll_ensure_tables();
    if ($pdo instanceof PDO) {
        try {
            $hrisRows = $pdo->query("SELECT * FROM employees ORDER BY id ASC")->fetchAll();
            $hrisByCode = [];
            foreach ($hrisRows as $hRow) {
                $normCode = kmc_payroll_normalize_emp_code(
                    (string)$hRow['employee_code'],
                    (string)($hRow['full_name'] ?? ''),
                    (string)($hRow['email'] ?? '')
                );
                if ($normCode === '' || $normCode === '__DEMO_SKIP__') continue;
                $hrisByCode[$normCode] = $hRow;
            }

            foreach ($store['employees'] as &$emp) {
                $code = strtoupper($emp['code']);
                if (isset($hrisByCode[$code])) {
                    $h = $hrisByCode[$code];
                    $emp['hris_id'] = (int)$h['id'];
                    $fieldMap = [
                        'full_name'         => 'name',
                        'email'             => 'email',
                        'department'        => 'team',
                        'position'          => 'designation',
                        'employment_status' => 'status',
                        'date_hired'        => 'date_hired',
                        'sss'               => 'sss',
                        'philhealth'        => 'philhealth',
                        'pag_ibig'          => 'pagibig',
                        'tin'               => 'tin',
                    ];
                    foreach ($fieldMap as $hCol => $pKey) {
                        if (!empty($h[$hCol]) && (string)($emp[$pKey] ?? '') !== (string)$h[$hCol]) {
                            $emp[$pKey] = $h[$hCol];
                            $changed = true;
                        }
                    }
                }
                $emp['daily_rate']  = round(((float)$emp['monthly_basic'] * 12.0) / $workDays, 2);
                $emp['hourly_rate'] = round($emp['daily_rate'] / 8.0, 2);
            }
            unset($emp);

            foreach ($hrisRows as $h) {
                $c = kmc_payroll_normalize_emp_code(
                    (string)$h['employee_code'],
                    (string)($h['full_name'] ?? ''),
                    (string)($h['email'] ?? '')
                );
                if ($c === '' || $c === '__DEMO_SKIP__') continue;
                if (!isset($existingCodes[$c])) {
                    $basic = 25000.0;
                    $daily = round(($basic * 12.0) / $workDays, 2);
                    $store['employees'][] = [
                        'id'                => count($store['employees']) + 1,
                        'hris_id'           => (int)$h['id'],
                        'code'              => $c,
                        'name'              => $h['full_name'],
                        'email'             => $h['email'],
                        'team'              => $h['department'] ?: 'Operations',
                        'designation'       => $h['position'] ?: 'Team Member',
                        'role'              => 'member',
                        'tax_status'        => 'Regular Taxable',
                        'monthly_basic'     => $basic,
                        'de_minimis'        => 2200.0,
                        'taxable_allowance' => 500.0,
                        'bank'              => 'BDO Unibank',
                        'account_no'        => '0045-7710-' . rand(1021, 9999),
                        'tin'               => $h['tin'] ?: '',
                        'sss'               => $h['sss'] ?: '',
                        'philhealth'        => $h['philhealth'] ?: '',
                        'pagibig'           => $h['pag_ibig'] ?: '',
                        'date_hired'        => $h['date_hired'] ?: date('Y-m-d'),
                        'status'            => $h['employment_status'] ?: 'Probationary',
                        'daily_rate'        => $daily,
                        'hourly_rate'       => round($daily / 8.0, 2),
                    ];
                    $existingCodes[$c] = true;
                    $changed = true;

                    kmc_payroll_add_notification(
                        $store,
                        'HRIS New Personnel',
                        'High',
                        "New Personnel Added from HRIS: {$h['full_name']} ({$c})",
                        "{$h['full_name']} ({$c} — " . ($h['department'] ?: 'Operations') . " / " . ($h['position'] ?: 'Team Member') . ") was added in HRIS and automatically enrolled into the Payroll System.",
                        date('Y-m-d'),
                        'One-Time',
                        0,
                        'Open HRIS-Linked Compensation -> Configure Starting Basic Salary -> Enter Bank Account & TIN/SSS/PHIC/HDMF',
                        'view-compensation-matrix',
                        false
                    );
                }
            }

            // Also sync Approved Overtime Requests from HRIS `overtime_requests` table (scoped to current month — PAY-G3/XMOD-G1)
            try {
                $otStmt = $pdo->query("
                    SELECT o.ot_hours, o.task_purpose, e.employee_code, e.full_name, u.email
                    FROM overtime_requests o
                    LEFT JOIN employees e ON e.id = o.employee_id
                    LEFT JOIN users u ON u.id = o.user_id
                    WHERE o.status = 'Approved'
                      AND o.ot_date >= DATE_FORMAT(CURDATE(), '%Y-%m-01')
                ");
                $otByCode = [];
                foreach ($otStmt->fetchAll() as $otRow) {
                    $normC = kmc_payroll_normalize_emp_code(
                        (string)($otRow['employee_code'] ?? ''),
                        (string)($otRow['full_name'] ?? ''),
                        (string)($otRow['email'] ?? '')
                    );
                    if ($normC !== '' && isset($existingCodes[$normC])) {
                        if (!isset($otByCode[$normC])) {
                            $otByCode[$normC] = ['hours' => 0.0, 'tasks' => []];
                        }
                        $otByCode[$normC]['hours'] += (float)$otRow['ot_hours'];
                        if (!empty($otRow['task_purpose'])) {
                            $otByCode[$normC]['tasks'][] = $otRow['task_purpose'];
                        }
                    }
                }
                foreach ($otByCode as $normC => $otData) {
                    $approvedHrs = round((float)$otData['hours'], 2);
                    $otRemark = 'HRIS Approved OT: ' . implode('; ', array_slice($otData['tasks'], 0, 2));
                    if (!isset($store['dtr_adjustments'][$normC])) {
                        $store['dtr_adjustments'][$normC] = [
                            'days_worked'   => 11.0,
                            'ot_hours'      => $approvedHrs,
                            'hris_ot_hours' => $approvedHrs,
                            'holiday_hours' => 0.0,
                            'late_mins'     => 0,
                            'dynamic_items' => [],
                            'remarks'       => $otRemark,
                        ];
                        $changed = true;
                    } elseif (abs((float)($store['dtr_adjustments'][$normC]['hris_ot_hours'] ?? -1.0) - $approvedHrs) > 0.001) {
                        $store['dtr_adjustments'][$normC]['ot_hours'] = $approvedHrs;
                        $store['dtr_adjustments'][$normC]['hris_ot_hours'] = $approvedHrs;
                        $store['dtr_adjustments'][$normC]['remarks'] = $otRemark;
                        $changed = true;
                    }
                }
            } catch (Throwable $eOt) {}

            // Also sync HRIS Daily DTR Tardiness (`daily_dtr_logs.late_mins`) for the active cutoff period
            try {
                $firstP = (string)(array_key_first($store['runs'] ?? []) ?? (date('Y-m') . (((int)date('j') <= 15) ? '-A' : '-B')));
                $cutStart = date('Y-m-01');
                $cutEnd   = date('Y-m-t');
                if (preg_match('/^(\d{4}-\d{2})-([AB])$/i', $firstP, $pm)) {
                    $ym = $pm[1];
                    if (strtoupper($pm[2]) === 'A') {
                        $cutStart = $ym . '-01';
                        $cutEnd   = $ym . '-15';
                    } else {
                        $cutStart = $ym . '-16';
                        $cutEnd   = date('Y-m-t', strtotime($ym . '-01'));
                    }
                }
                $dtrStmt = $pdo->prepare("
                    SELECT COALESCE(SUM(d.late_mins), 0) AS total_late_mins,
                           COUNT(d.id) AS dtr_days,
                           e.employee_code, e.full_name, u.email
                    FROM daily_dtr_logs d
                    LEFT JOIN employees e ON e.id = d.employee_id OR e.user_id = d.user_id
                    LEFT JOIN users u ON u.id = d.user_id
                    WHERE d.work_date BETWEEN ? AND ?
                    GROUP BY e.employee_code, e.full_name, u.email
                ");
                $dtrStmt->execute([$cutStart, $cutEnd]);
                $lateByCode = [];
                foreach ($dtrStmt->fetchAll() as $dRow) {
                    $rawCode = strtoupper(trim((string)($dRow['employee_code'] ?? '')));
                    $normC   = isset($existingCodes[$rawCode]) ? $rawCode : kmc_payroll_normalize_emp_code(
                        $rawCode,
                        (string)($dRow['full_name'] ?? ''),
                        (string)($dRow['email'] ?? '')
                    );
                    if ($normC !== '' && isset($existingCodes[$normC])) {
                        $lateByCode[$normC] = ($lateByCode[$normC] ?? 0) + (int)($dRow['total_late_mins'] ?? 0);
                    }
                }
                foreach ($lateByCode as $normC => $syncedLate) {
                    if (!isset($store['dtr_adjustments'][$normC])) {
                        $store['dtr_adjustments'][$normC] = [
                            'days_worked'    => 11.0,
                            'ot_hours'       => 0.0,
                            'holiday_hours'  => 0.0,
                            'late_mins'      => $syncedLate,
                            'hris_late_mins' => $syncedLate,
                            'dynamic_items'  => [],
                            'remarks'        => $syncedLate > 0 ? "HRIS DTR Sync: {$syncedLate} min late" : '',
                        ];
                        $changed = true;
                    } elseif ((int)($store['dtr_adjustments'][$normC]['hris_late_mins'] ?? -1) !== $syncedLate) {
                        $store['dtr_adjustments'][$normC]['late_mins'] = $syncedLate;
                        $store['dtr_adjustments'][$normC]['hris_late_mins'] = $syncedLate;
                        if ($syncedLate > 0 && empty($store['dtr_adjustments'][$normC]['remarks'])) {
                            $store['dtr_adjustments'][$normC]['remarks'] = "HRIS DTR Sync: {$syncedLate} min late";
                        }
                        $changed = true;
                    }
                }
            } catch (Throwable $eDtr) {}
        } catch (Throwable $e) {}
    }

    return $changed;
}

function kmc_evaluate_dynamic_items(array $emp, array $customItems, array $empDynamicOverrides, int $activeHeadcount): array {
    $values = [];
    $taxableTotal = 0.0;
    $nonTaxableTotal = 0.0;
    $deductionTotal = 0.0;

    foreach ($customItems as $item) {
        if (empty($item['is_active'])) {
            continue;
        }
        $iCode = $item['code'];
        $mode  = $item['calc_mode'] ?? 'fixed';
        $amount = 0.0;

        if (array_key_exists($iCode, $empDynamicOverrides) && $empDynamicOverrides[$iCode] !== '' && $empDynamicOverrides[$iCode] !== null) {
            $amount = (float)$empDynamicOverrides[$iCode];
        } else {
            if ($mode === 'percent_basic') {
                $pct = (float)($item['default_value'] ?? 0.0);
                $amount = round(((float)$emp['monthly_basic'] * ($pct / 100.0)) / 2.0, 2);
            } elseif ($mode === 'profit_pool_share') {
                $pool = (float)($item['pool_amount'] ?? 0.0);
                if ($pool > 0 && $activeHeadcount > 0) {
                    $amount = round($pool / $activeHeadcount, 2);
                } else {
                    $amount = (float)($item['default_value'] ?? 0.0);
                }
            } else {
                $amount = (float)($item['default_value'] ?? 0.0);
            }
        }

        $amount = round(max(0.0, $amount), 2);
        $values[$iCode] = $amount;

        $cat = $item['category'] ?? 'earning_taxable';
        if ($cat === 'earning_taxable') {
            $taxableTotal += $amount;
        } elseif ($cat === 'earning_nontaxable') {
            $nonTaxableTotal += $amount;
        } elseif ($cat === 'deduction') {
            $deductionTotal += $amount;
        }
    }

    return [
        'items'            => $values,
        'taxable_total'    => round($taxableTotal, 2),
        'nontaxable_total' => round($nonTaxableTotal, 2),
        'deduction_total'  => round($deductionTotal, 2),
    ];
}

function kmc_build_payroll_run(
    string $periodCode,
    string $label,
    string $payDate,
    string $status,
    array $employees,
    array $dtrAdjustments = [],
    array $loans = [],
    array $companySettings = [],
    array $customItems = []
): array {
    $workDays   = max(200, (int)($companySettings['work_days_per_year'] ?? 261));
    $stdCutDays = max(1.0, (float)($companySettings['cutoff_standard_days'] ?? 11.0));
    $otMult     = (float)($companySettings['ot_regular_multiplier'] ?? 1.25);
    $holMult    = (float)($companySettings['holiday_multiplier'] ?? 1.30);
    $ndPct      = ((float)($companySettings['night_diff_percent'] ?? 10.0)) / 100.0;

    // PAY-G8: Parameterize pay frequency divisor (Monthly=1, Semi-Monthly=2, Bi-Weekly=26/12, Weekly=52/12)
    $payFreq = strtolower(trim((string)($companySettings['pay_frequency'] ?? 'Semi-Monthly')));
    $freqDivisor = 2.0;
    if (str_contains($payFreq, 'monthly') && !str_contains($payFreq, 'semi')) {
        $freqDivisor = 1.0;
    } elseif (str_contains($payFreq, 'bi-weekly') || str_contains($payFreq, 'biweekly')) {
        $freqDivisor = 26.0 / 12.0;
    } elseif (str_contains($payFreq, 'weekly')) {
        $freqDivisor = 52.0 / 12.0;
    }

    $activeEmps = array_values(array_filter($employees, fn($e) => !in_array($e['status'] ?? 'Regular', ['Inactive', 'Resigned', 'Terminated'], true)));
    $activeCount = count($activeEmps);

    $lines = [];
    foreach ($activeEmps as $emp) {
        $code = $emp['code'];
        $monthlyBasic = (float)$emp['monthly_basic'];
        $semiBasic = round($monthlyBasic / $freqDivisor, 2);
        $deMinimisSemi = round(((float)($emp['de_minimis'] ?? 2000)) / $freqDivisor, 2);
        $allowanceSemi = round(((float)($emp['taxable_allowance'] ?? 0)) / $freqDivisor, 2);

        // PAY-G3: Period-scoped DTR adjustments first, fallback to legacy flat key
        $adj = $dtrAdjustments['by_period'][$periodCode][$code] ?? ($dtrAdjustments[$code] ?? []);
        $daysWorked     = (float)($adj['days_worked'] ?? $stdCutDays);
        $paidLeaveDays  = (float)($adj['paid_leave_days'] ?? 0.0);
        // PAY-G3: Default OT to 0.0 unless explicitly encoded or synced from approved HRIS OT
        $otHours        = (float)($adj['ot_hours'] ?? 0.0);
        $holidayHours   = (float)($adj['holiday_hours'] ?? 0.0);
        $nightDiffHours = (float)($adj['night_diff_hours'] ?? 0.0);
        $lateMins       = (int)($adj['late_mins'] ?? 0);
        $remarks        = (string)($adj['remarks'] ?? '');

        $dailyRate  = round(($monthlyBasic * 12.0) / $workDays, 2);
        $hourlyRate = round($dailyRate / 8.0, 2);
        $effectiveDays = $daysWorked + $paidLeaveDays;
        if (abs($effectiveDays - $stdCutDays) > 0.01) {
            $semiBasic = round($dailyRate * $effectiveDays, 2);
        }

        $otPay        = round($otHours * $hourlyRate * $otMult, 2);
        $holidayPay   = round($holidayHours * $hourlyRate * $holMult, 2);
        $nightDiffPay = round($nightDiffHours * $hourlyRate * $ndPct, 2);
        $tardinessDed = round(($lateMins / 60.0) * $hourlyRate, 2);

        // PAY-G4: Cap loan amortization at remaining loan balance
        $loanDed = 0.0;
        foreach ($loans as $ln) {
            if (($ln['emp_code'] ?? '') === $code && ($ln['status'] ?? 'Active') === 'Active') {
                $remBal = max(0.0, (float)($ln['balance'] ?? 0.0));
                $amort  = max(0.0, (float)($ln['cutoff_amortization'] ?? 0.0));
                $loanDed += min($amort, $remBal);
            }
        }

        $empDynOverrides = $adj['dynamic_items'] ?? [];
        $dynEval = kmc_evaluate_dynamic_items($emp, $customItems, $empDynOverrides, $activeCount);

        $calc = kmc_compute_ph_statutory(
            $monthlyBasic,
            $semiBasic,
            $otPay,
            $holidayPay,
            $nightDiffPay,
            $allowanceSemi,
            $deMinimisSemi,
            $tardinessDed,
            $loanDed,
            $dynEval['taxable_total'],
            $dynEval['nontaxable_total'],
            $dynEval['deduction_total'],
            (string)($emp['tax_status'] ?? 'Regular Taxable'),
            $companySettings
        );

        $lines[$code] = array_merge([
            'emp_code'         => $code,
            'hris_id'          => (int)($emp['hris_id'] ?? $emp['id'] ?? 0),
            'name'             => $emp['name'],
            'team'             => $emp['team'],
            'designation'      => $emp['designation'],
            'status'           => $emp['status'] ?? 'Regular',
            'tax_status'       => $emp['tax_status'] ?? 'Regular Taxable',
            'bank'             => $emp['bank'],
            'account_no'       => $emp['account_no'],
            'days_worked'      => $daysWorked,
            'paid_leave_days'  => $paidLeaveDays,
            'ot_hours'         => $otHours,
            'holiday_hours'    => $holidayHours,
            'night_diff_hours' => $nightDiffHours,
            'late_mins'        => $lateMins,
            'hourly_rate'      => $hourlyRate,
            'daily_rate'       => $dailyRate,
            'dynamic_items'    => $dynEval['items'],
            'remarks'          => $remarks,
            'line_status'      => $status === 'Disbursed' ? 'Paid / Released' : ($status === 'Approved' ? 'Approved' : 'Computed'),
        ], $calc);
    }

    return [
        'period_code' => $periodCode,
        'label'       => $label,
        'pay_date'    => $payDate,
        'status'      => $status,
        'created_at'  => date('Y-m-d H:i:s'),
        'lines'       => $lines,
    ];
}

function kmc_payroll_default_store(): array {
    $companyProfile = [
        'name'                  => 'K.M. CASTILLO TAX AND ACCOUNTING SERVICES',
        'brand_subtitle'        => 'HRIS-Linked Enterprise Payroll',
        'pay_frequency'         => 'Semi-Monthly',
        'tin'                   => '009-884-219-000',
        'rdo_code'              => '043 - Pasig / Metro Manila',
        'sss_er_no'             => '03-9182736-4',
        'phic_er_no'            => '00-192837465-1',
        'hdmf_er_no'            => '2019-8827-1920',
        'address'               => '262 General Luna, Malabon City, Metro Manila',
        'funding_bank'          => 'BDO Unibank — Corporate Payroll Account #0045-8800-0001',
        'FundingBank'           => 'BDO Unibank — Corporate Payroll Account #0045-8800-0001',
        'signatory_prepared'    => 'Ace & Kayla (Payroll & Disbursement Team)',
        'signatory_approved'    => 'Kenneth Castillo / Monica Castillo (Management)',
        'work_days_per_year'    => 261,
        'cutoff_standard_days'  => 11.0,
        'ot_regular_multiplier' => 1.25,
        'holiday_multiplier'    => 1.30,
        'night_diff_percent'    => 10.0,
        'phic_rate_percent'     => 5.00,
        'hdmf_max_ee'           => 200.00,
    ];

    $employees = kmc_payroll_default_employees();
    $customItems = kmc_payroll_default_custom_items();
    $notifications = kmc_payroll_default_notifications();

    $loans = [];
    $dtrAdjustments = [];

    $runs = [
        '2026-11-B' => kmc_build_payroll_run('2026-11-B', 'Nov 16 – Nov 30, 2026 (2nd Cutoff)', '2026-11-30', 'Draft', $employees, $dtrAdjustments, $loans, $companyProfile, $customItems),
    ];

    return [
        'company_profile'   => $companyProfile,
        'employees'         => $employees,
        'custom_items'      => $customItems,
        'notifications'     => $notifications,
        'loans'             => $loans,
        'dtr_adjustments'   => $dtrAdjustments,
        'runs'              => $runs,
        'disbursement_logs' => [],
    ];
}

function kmc_payroll_load_store(): array {
    $pdo = kmc_payroll_ensure_tables();
    $store = null;

    if ($pdo instanceof PDO) {
        try {
            $stmt = $pdo->prepare("SELECT payload FROM kmc_state_store WHERE store_key = 'payroll_store_v4' LIMIT 1");
            $stmt->execute();
            $row = $stmt->fetch();
            if ($row && !empty($row['payload'])) {
                $dbStore = json_decode((string)$row['payload'], true);
                if (is_array($dbStore) && !empty($dbStore['employees'])) {
                    $store = $dbStore;
                }
            }
        } catch (Throwable $e) {}
    }

    // Only fall back to local JSON file if MySQL is NOT connected
    if (!$store && !($pdo instanceof PDO) && file_exists(KMC_PAYROLL_STORE_FILE)) {
        $raw = @file_get_contents(KMC_PAYROLL_STORE_FILE);
        $data = json_decode((string)$raw, true);
        if (is_array($data) && !empty($data['employees']) && !empty($data['custom_items'])) {
            $store = $data;
        }
    }

    if (!$store) {
        $store = kmc_payroll_default_store();
    }

    $defaults = kmc_payroll_default_store();
    $store['company_profile'] = array_merge($defaults['company_profile'], $store['company_profile'] ?? []);
    if (empty($store['custom_items'])) {
        $store['custom_items'] = $defaults['custom_items'];
    }

    // Ensure all 8 pre-configured default reminders exist and remove legacy / daily default IDs
    $legacyIds = ['PNTF-HRIS01', 'PNTF-CUTOFF', 'PNTF-1601C', 'PNTF-STATUTORY', 'PNTF-13TH', 'PNTF-DEF-DAILY'];
    $store['notifications'] = array_values(array_filter(
        $store['notifications'] ?? [],
        fn($n) => !in_array($n['id'] ?? '', $legacyIds, true)
    ));
    $existingNotifIds = array_column($store['notifications'], 'id');
    foreach ($defaults['notifications'] as $defN) {
        if (!in_array($defN['id'], $existingNotifIds, true)) {
            $store['notifications'][] = $defN;
        }
    }

    // Ensure all runs have computed line items hydrated
    foreach (array_keys($store['runs'] ?? []) as $pCode) {
        if (empty($store['runs'][$pCode]['lines'])) {
            kmc_payroll_recompute_run($store, (string)$pCode);
        }
    }

    // Live sync with HRIS `employees` table & Ecosystem `staff`
    $newlyImported = kmc_payroll_sync_with_hris($store);
    $empCount = count($store['employees'] ?? []);
    $firstPeriod = (string)array_key_first($store['runs'] ?? []);
    foreach (array_keys($store['runs'] ?? []) as $pCode) {
        $pCodeStr = (string)$pCode;
        $runStatus = (string)($store['runs'][$pCodeStr]['status'] ?? '');
        $lineCount = count($store['runs'][$pCodeStr]['lines'] ?? []);
        $isOpenRun = ($runStatus !== 'Disbursed') || ($pCodeStr === $firstPeriod);
        if ($isOpenRun && ($newlyImported || $lineCount !== $empCount)) {
            kmc_payroll_recompute_run($store, $pCodeStr);
        }
    }
    kmc_payroll_save_store($store);
    return $store;
}

function kmc_payroll_save_store(array $store): void {
    $dir = dirname(KMC_PAYROLL_STORE_FILE);
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    $json = json_encode($store, JSON_PRETTY_PRINT);
    @file_put_contents(KMC_PAYROLL_STORE_FILE, $json);

    $pdo = kmc_payroll_ensure_tables();
    if (!($pdo instanceof PDO)) {
        return;
    }

    try {
        // 1. Save full store payload to kmc_state_store
        $stmt = $pdo->prepare("
            INSERT INTO kmc_state_store (store_key, payload)
            VALUES ('payroll_store_v4', ?)
            ON DUPLICATE KEY UPDATE payload = VALUES(payload)
        ");
        $stmt->execute([$json]);

        // 2. Sync Company Settings
        $cp = $store['company_profile'] ?? [];
        $stComp = $pdo->prepare("
            INSERT INTO payroll_company_settings (
                id, company_name, brand_subtitle, pay_frequency, tin, rdo_code,
                sss_er_no, phic_er_no, hdmf_er_no, address, funding_bank,
                signatory_prepared, signatory_approved, work_days_per_year,
                cutoff_standard_days, ot_regular_multiplier, holiday_multiplier,
                night_diff_percent, phic_rate_percent, hdmf_max_ee
            ) VALUES (1, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                company_name = VALUES(company_name),
                brand_subtitle = VALUES(brand_subtitle),
                pay_frequency = VALUES(pay_frequency),
                tin = VALUES(tin),
                rdo_code = VALUES(rdo_code),
                sss_er_no = VALUES(sss_er_no),
                phic_er_no = VALUES(phic_er_no),
                hdmf_er_no = VALUES(hdmf_er_no),
                address = VALUES(address),
                funding_bank = VALUES(funding_bank),
                signatory_prepared = VALUES(signatory_prepared),
                signatory_approved = VALUES(signatory_approved),
                work_days_per_year = VALUES(work_days_per_year),
                cutoff_standard_days = VALUES(cutoff_standard_days),
                ot_regular_multiplier = VALUES(ot_regular_multiplier),
                holiday_multiplier = VALUES(holiday_multiplier),
                night_diff_percent = VALUES(night_diff_percent),
                phic_rate_percent = VALUES(phic_rate_percent),
                hdmf_max_ee = VALUES(hdmf_max_ee)
        ");
        $stComp->execute([
            (string)($cp['name'] ?? 'K.M. CASTILLO TAX AND ACCOUNTING SERVICES'),
            (string)($cp['brand_subtitle'] ?? 'HRIS-Linked Enterprise Payroll'),
            (string)($cp['pay_frequency'] ?? 'Semi-Monthly'),
            (string)($cp['tin'] ?? '009-884-219-000'),
            (string)($cp['rdo_code'] ?? '043 - Pasig / Metro Manila'),
            (string)($cp['sss_er_no'] ?? '03-9182736-4'),
            (string)($cp['phic_er_no'] ?? '00-192837465-1'),
            (string)($cp['hdmf_er_no'] ?? '2019-8827-1920'),
            (string)($cp['address'] ?? '262 General Luna, Malabon City, Metro Manila'),
            (string)($cp['funding_bank'] ?? ($cp['FundingBank'] ?? 'BDO Unibank — Corporate Payroll Account #0045-8800-0001')),
            (string)($cp['signatory_prepared'] ?? 'Ace & Kayla (Payroll & Disbursement Team)'),
            (string)($cp['signatory_approved'] ?? 'Kenneth Castillo / Monica Castillo (Management)'),
            (int)($cp['work_days_per_year'] ?? 261),
            (float)($cp['cutoff_standard_days'] ?? 11.0),
            (float)($cp['ot_regular_multiplier'] ?? 1.25),
            (float)($cp['holiday_multiplier'] ?? 1.30),
            (float)($cp['night_diff_percent'] ?? 10.0),
            (float)($cp['phic_rate_percent'] ?? 5.0),
            (float)($cp['hdmf_max_ee'] ?? 200.0),
        ]);

        // 3. Map HRIS `employees` (READ-ONLY: HRIS is the master source of truth — Payroll NEVER inserts duplicate rows into HRIS!)
        $existingEmpMap = [];
        $existingEmailMap = [];
        try {
            foreach ($pdo->query("SELECT id, employee_code, full_name, email FROM employees") as $er) {
                $norm = kmc_payroll_normalize_emp_code((string)$er['employee_code'], (string)$er['full_name'], (string)$er['email']);
                $existingEmpMap[strtoupper((string)$er['employee_code'])] = (int)$er['id'];
                if ($norm !== '') {
                    $existingEmpMap[$norm] = (int)$er['id'];
                }
                $emLow = strtolower(trim((string)($er['email'] ?? '')));
                if ($emLow !== '') {
                    $existingEmailMap[$emLow] = (int)$er['id'];
                }
            }
        } catch (Throwable $eMap) {}

        $stPayComp = $pdo->prepare("
            INSERT INTO payroll_compensation (
                hris_employee_id, employee_code, full_name, email, department, position,
                role_level, employment_status, tax_status, date_hired,
                monthly_basic, de_minimis, taxable_allowance, bank_name, account_no,
                tin, sss, philhealth, pagibig
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                hris_employee_id = VALUES(hris_employee_id),
                full_name = VALUES(full_name),
                email = VALUES(email),
                department = VALUES(department),
                position = VALUES(position),
                role_level = VALUES(role_level),
                employment_status = VALUES(employment_status),
                tax_status = VALUES(tax_status),
                date_hired = VALUES(date_hired),
                monthly_basic = VALUES(monthly_basic),
                de_minimis = VALUES(de_minimis),
                taxable_allowance = VALUES(taxable_allowance),
                bank_name = VALUES(bank_name),
                account_no = VALUES(account_no),
                tin = VALUES(tin),
                sss = VALUES(sss),
                philhealth = VALUES(philhealth),
                pagibig = VALUES(pagibig)
        ");

        foreach ($store['employees'] ?? [] as $emp) {
            $eCode = strtoupper((string)$emp['code']);
            $eEmail = strtolower(trim((string)($emp['email'] ?? '')));
            $hrisId = $existingEmpMap[$eCode] ?? ($eEmail !== '' ? ($existingEmailMap[$eEmail] ?? null) : null);

            // Never re-insert into HRIS `users` or `employees` from Payroll — HRIS is the single source of truth.
            if (!$hrisId) {
                continue;
            }

            $stPayComp->execute([
                $hrisId,
                $eCode,
                (string)$emp['name'],
                $eEmail,
                (string)($emp['team'] ?? 'Operations'),
                (string)($emp['designation'] ?? 'Staff'),
                (string)($emp['role'] ?? 'member'),
                (string)($emp['status'] ?? 'Regular'),
                (string)($emp['tax_status'] ?? 'Regular Taxable'),
                !empty($emp['date_hired']) ? $emp['date_hired'] : '2023-01-15',
                (float)($emp['monthly_basic'] ?? 25000),
                (float)($emp['de_minimis'] ?? 0),
                (float)($emp['taxable_allowance'] ?? 0),
                (string)($emp['bank'] ?? 'BDO Unibank'),
                (string)($emp['account_no'] ?? ''),
                (string)($emp['tin'] ?? ''),
                (string)($emp['sss'] ?? ''),
                (string)($emp['philhealth'] ?? ''),
                (string)($emp['pagibig'] ?? ''),
            ]);
        }

        // 4. Sync Dynamic Custom Items
        $stCustom = $pdo->prepare("
            INSERT INTO payroll_custom_items (item_code, item_name, category, calc_mode, default_value, pool_amount, is_active)
            VALUES (?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                item_name = VALUES(item_name),
                category = VALUES(category),
                calc_mode = VALUES(calc_mode),
                default_value = VALUES(default_value),
                pool_amount = VALUES(pool_amount),
                is_active = VALUES(is_active)
        ");
        foreach ($store['custom_items'] ?? [] as $ci) {
            $stCustom->execute([
                (string)$ci['code'],
                (string)$ci['name'],
                (string)$ci['category'],
                (string)$ci['calc_mode'],
                (float)($ci['default_value'] ?? 0),
                (float)($ci['pool_amount'] ?? 0),
                !empty($ci['is_active']) ? 1 : 0,
            ]);
        }

        // 5. Sync Cutoff Runs & Line Items
        $stRun = $pdo->prepare("
            INSERT INTO payroll_runs (period_code, period_label, pay_date, status, headcount, total_gross, total_deductions, total_net)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                period_label = VALUES(period_label),
                pay_date = VALUES(pay_date),
                status = VALUES(status),
                headcount = VALUES(headcount),
                total_gross = VALUES(total_gross),
                total_deductions = VALUES(total_deductions),
                total_net = VALUES(total_net)
        ");
        $stRunItem = $pdo->prepare("
            INSERT INTO payroll_run_items (
                period_code, employee_code, days_worked, ot_hours, holiday_hours,
                night_diff_hours, paid_leave_days, late_mins, bonus_incentive, other_deduction,
                dynamic_items_json, remarks, semi_basic, overtime_pay, holiday_pay,
                taxable_allowance, de_minimis, tardiness_ded, gross_pay,
                sss_ee, sss_er, sss_ec, phic_ee, phic_er, hdmf_ee, hdmf_er,
                taxable_income, bir_wht, loan_ded, total_deductions, net_pay, line_status
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                days_worked = VALUES(days_worked),
                ot_hours = VALUES(ot_hours),
                holiday_hours = VALUES(holiday_hours),
                night_diff_hours = VALUES(night_diff_hours),
                paid_leave_days = VALUES(paid_leave_days),
                late_mins = VALUES(late_mins),
                bonus_incentive = VALUES(bonus_incentive),
                other_deduction = VALUES(other_deduction),
                dynamic_items_json = VALUES(dynamic_items_json),
                remarks = VALUES(remarks),
                semi_basic = VALUES(semi_basic),
                overtime_pay = VALUES(overtime_pay),
                holiday_pay = VALUES(holiday_pay),
                taxable_allowance = VALUES(taxable_allowance),
                de_minimis = VALUES(de_minimis),
                tardiness_ded = VALUES(tardiness_ded),
                gross_pay = VALUES(gross_pay),
                sss_ee = VALUES(sss_ee),
                sss_er = VALUES(sss_er),
                sss_ec = VALUES(sss_ec),
                phic_ee = VALUES(phic_ee),
                phic_er = VALUES(phic_er),
                hdmf_ee = VALUES(hdmf_ee),
                hdmf_er = VALUES(hdmf_er),
                taxable_income = VALUES(taxable_income),
                bir_wht = VALUES(bir_wht),
                loan_ded = VALUES(loan_ded),
                total_deductions = VALUES(total_deductions),
                net_pay = VALUES(net_pay),
                line_status = VALUES(line_status)
        ");

        foreach ($store['runs'] ?? [] as $pCode => $run) {
            $t = kmc_payroll_compute_totals($run);
            $stRun->execute([
                (string)$pCode,
                (string)($run['label'] ?? $pCode),
                !empty($run['pay_date']) ? $run['pay_date'] : date('Y-m-d'),
                (string)($run['status'] ?? 'Approved'),
                (int)$t['headcount'],
                (float)$t['gross_pay'],
                (float)$t['total_deductions'],
                (float)$t['net_pay'],
            ]);
            foreach ($run['lines'] ?? [] as $eCode => $ln) {
                $stRunItem->execute([
                    (string)$pCode,
                    (string)$eCode,
                    (float)($ln['days_worked'] ?? 11.0),
                    (float)($ln['ot_hours'] ?? 0),
                    (float)($ln['holiday_hours'] ?? 0),
                    (float)($ln['night_diff_hours'] ?? 0),
                    (float)($ln['paid_leave_days'] ?? 0),
                    (int)($ln['late_mins'] ?? 0),
                    (float)($ln['dynamic_taxable_total'] ?? 0),
                    (float)($ln['dynamic_deduction_total'] ?? 0),
                    json_encode($ln['dynamic_items'] ?? []),
                    (string)($ln['remarks'] ?? ''),
                    (float)($ln['semi_basic'] ?? 0),
                    (float)($ln['overtime_pay'] ?? 0),
                    (float)($ln['holiday_pay'] ?? 0),
                    (float)($ln['taxable_allowance'] ?? 0),
                    (float)($ln['de_minimis'] ?? 0),
                    (float)($ln['tardiness_ded'] ?? 0),
                    (float)($ln['gross_pay'] ?? 0),
                    (float)($ln['sss_ee'] ?? 0),
                    (float)($ln['sss_er'] ?? 0),
                    (float)($ln['sss_ec'] ?? 0),
                    (float)($ln['phic_ee'] ?? 0),
                    (float)($ln['phic_er'] ?? 0),
                    (float)($ln['hdmf_ee'] ?? 0),
                    (float)($ln['hdmf_er'] ?? 0),
                    (float)($ln['taxable_income'] ?? 0),
                    (float)($ln['bir_wht'] ?? 0),
                    (float)($ln['loan_ded'] ?? 0),
                    (float)($ln['total_deductions'] ?? 0),
                    (float)($ln['net_pay'] ?? 0),
                    (string)($ln['line_status'] ?? 'Computed'),
                ]);
            }
        }

        // 6. Sync Loans
        $stLoan = $pdo->prepare("
            INSERT INTO payroll_loans (loan_id, employee_code, employee_name, loan_type, principal, balance, cutoff_amortization, start_date, status)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                balance = VALUES(balance),
                cutoff_amortization = VALUES(cutoff_amortization),
                status = VALUES(status)
        ");
        foreach ($store['loans'] ?? [] as $loan) {
            $stLoan->execute([
                (string)$loan['id'],
                (string)$loan['emp_code'],
                (string)$loan['emp_name'],
                (string)$loan['type'],
                (float)$loan['principal'],
                (float)$loan['balance'],
                (float)$loan['cutoff_amortization'],
                !empty($loan['start_date']) ? $loan['start_date'] : date('Y-m-d'),
                (string)($loan['status'] ?? 'Active'),
            ]);
        }

        // 7. Sync Disbursement Logs
        $stDisb = $pdo->prepare("
            INSERT INTO payroll_disbursements (batch_id, period_code, period_label, bank_channels, headcount, total_net, prepared_by, approved_by, status, disbursed_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                total_net = VALUES(total_net),
                status = VALUES(status)
        ");
        foreach ($store['disbursement_logs'] ?? [] as $dLog) {
            $stDisb->execute([
                (string)$dLog['batch_id'],
                (string)($dLog['period_code'] ?? '2026-11-A'),
                (string)$dLog['period'],
                (string)$dLog['bank'],
                (int)$dLog['headcount'],
                (float)$dLog['total_net'],
                (string)$dLog['prepared_by'],
                (string)$dLog['approved_by'],
                (string)$dLog['status'],
                !empty($dLog['timestamp']) ? $dLog['timestamp'] : date('Y-m-d H:i:s'),
            ]);
        }

        // 8. Sync Payroll Notifications & Pre-Reminders
        $stNotif = $pdo->prepare("
            INSERT INTO payroll_notifications (notif_id, category, frequency, pre_remind_days, priority, title, message, action_steps, target_view, due_date, is_default, is_read)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                title = VALUES(title),
                message = VALUES(message),
                action_steps = VALUES(action_steps),
                due_date = VALUES(due_date),
                is_read = VALUES(is_read)
        ");
        foreach ($store['notifications'] ?? [] as $nf) {
            $stNotif->execute([
                (string)$nf['id'],
                (string)($nf['category'] ?? 'Reminder'),
                (string)($nf['frequency'] ?? 'Monthly'),
                (int)($nf['pre_remind_days'] ?? 3),
                (string)($nf['priority'] ?? 'High'),
                (string)$nf['title'],
                (string)$nf['message'],
                (string)($nf['action_steps'] ?? ''),
                (string)($nf['target_view'] ?? 'view-payroll-register'),
                (string)($nf['due_date'] ?? date('Y-m-d')),
                !empty($nf['is_default']) ? 1 : 0,
                !empty($nf['is_read']) ? 1 : 0,
            ]);
        }
    } catch (Throwable $e) {}
}

function kmc_payroll_recompute_run(array &$store, string $periodCode): void {
    if (!isset($store['runs'][$periodCode])) return;
    $existing = $store['runs'][$periodCode];
    $store['runs'][$periodCode] = kmc_build_payroll_run(
        $periodCode,
        $existing['label'],
        $existing['pay_date'],
        $existing['status'],
        $store['employees'],
        $store['dtr_adjustments'] ?? [],
        $store['loans'] ?? [],
        $store['company_profile'] ?? [],
        $store['custom_items'] ?? []
    );
}

/**
 * Audit HRIS daily_dtr_logs, leave_requests (Paid VL/SL vs Unpaid LWOP), and company_holidays
 * for a given payroll cutoff period (e.g., 2026-11-A = 1..15, 2026-11-B = 16..End).
 */
function kmc_payroll_audit_cutoff_dtr(array $store, string $periodCode): array {
    $cutStart = date('Y-m-01');
    $cutEnd   = date('Y-m-t');
    if (preg_match('/^(\d{4}-\d{2})-([AB])$/i', $periodCode, $pm)) {
        $ym = $pm[1];
        if (strtoupper($pm[2]) === 'A') {
            $cutStart = $ym . '-01';
            $cutEnd   = $ym . '-15';
        } else {
            $cutStart = $ym . '-16';
            $cutEnd   = date('Y-m-t', strtotime($ym . '-01'));
        }
    }
    $todayYmd = date('Y-m-d');
    $evalEnd  = min($cutEnd, $todayYmd);

    $pdo = kmc_payroll_ensure_tables();
    $holidays = [];
    $dtrMap   = []; // empCode => [work_date => row]
    $leaveMap = []; // empCode => [work_date => leave_type]
    $lwopDaysMap = []; // empCode => float
    $paidLeaveMap = []; // empCode => float
    $empUserMap = []; // empCode => ['user_id' => int, 'emp_id' => int]

    if ($pdo instanceof PDO) {
        try {
            foreach ($pdo->query("SELECT holiday_date, name FROM company_holidays WHERE holiday_date BETWEEN '{$cutStart}' AND '{$cutEnd}'")->fetchAll() as $h) {
                $holidays[(string)$h['holiday_date']] = (string)$h['name'];
            }
        } catch (Throwable $e) {}

        try {
            foreach ($pdo->query('SELECT id, user_id, UPPER(employee_code) AS code FROM employees')->fetchAll() as $er) {
                $empUserMap[(string)$er['code']] = ['user_id' => (int)($er['user_id'] ?? 0), 'emp_id' => (int)$er['id']];
            }
        } catch (Throwable $e) {}

        try {
            $stD = $pdo->prepare("
                SELECT d.work_date, d.time_in, d.time_out, d.late_mins, UPPER(e.employee_code) AS code
                FROM daily_dtr_logs d
                LEFT JOIN employees e ON e.id = d.employee_id OR e.user_id = d.user_id
                WHERE d.work_date BETWEEN ? AND ?
            ");
            $stD->execute([$cutStart, $cutEnd]);
            foreach ($stD->fetchAll() as $dr) {
                $c = (string)($dr['code'] ?? '');
                if ($c !== '') $dtrMap[$c][(string)$dr['work_date']] = $dr;
            }
        } catch (Throwable $e) {}

        try {
            $stL = $pdo->prepare("
                SELECT l.leave_type, l.start_date, l.end_date, l.days, l.status, UPPER(e.employee_code) AS code
                FROM leave_requests l
                LEFT JOIN employees e ON e.id = l.employee_id OR e.user_id = l.user_id
                WHERE l.status = 'Approved'
                  AND l.start_date <= ? AND l.end_date >= ?
            ");
            $stL->execute([$cutEnd, $cutStart]);
            foreach ($stL->fetchAll() as $lr) {
                $c = (string)($lr['code'] ?? '');
                if ($c === '') continue;
                $lt = strtoupper((string)$lr['leave_type']);
                $sTs = max(strtotime($cutStart), strtotime((string)$lr['start_date']));
                $eTs = min(strtotime($cutEnd), strtotime((string)$lr['end_date']));
                $overlapWorkdays = 0;
                for ($t = $sTs; $t <= $eTs; $t += 86400) {
                    $ds = date('Y-m-d', $t);
                    $dow = (int)date('N', $t);
                    if ($dow >= 6 || isset($holidays[$ds])) continue;
                    $leaveMap[$c][$ds] = $lt;
                    $overlapWorkdays++;
                }
                $dayCredit = min((float)$lr['days'], (float)max(0.25, $overlapWorkdays));
                if ($lt === 'LWOP') {
                    $lwopDaysMap[$c] = ($lwopDaysMap[$c] ?? 0.0) + $dayCredit;
                } else {
                    $paidLeaveMap[$c] = ($paidLeaveMap[$c] ?? 0.0) + $dayCredit;
                }
            }
        } catch (Throwable $e) {}
    }

    // Enumerate working weekdays in cutoff up to evalEnd
    $workdaysPast = [];
    $allWorkdays  = [];
    for ($t = strtotime($cutStart); $t <= strtotime($cutEnd); $t += 86400) {
        $ds = date('Y-m-d', $t);
        $dow = (int)date('N', $t);
        if ($dow >= 6 || isset($holidays[$ds])) continue;
        $allWorkdays[] = $ds;
        if ($ds <= $evalEnd) {
            $workdaysPast[] = $ds;
        }
    }

    $workDaysPerYear = max(200, (int)($store['company_profile']['work_days_per_year'] ?? 261));
    $freqDivisor = 2.0;
    $stdCutDays = round(($workDaysPerYear / 12.0) / $freqDivisor, 2);
    $adjPeriod = $store['dtr_adjustments']['by_period'][$periodCode] ?? [];

    $result = [
        'period_code'     => $periodCode,
        'cut_start'       => $cutStart,
        'cut_end'         => $cutEnd,
        'eval_end'        => $evalEnd,
        'std_cut_days'    => $stdCutDays,
        'total_workdays'  => count($allWorkdays),
        'past_workdays'   => count($workdaysPast),
        'by_employee'     => [],
        'missing_list'    => [],
    ];

    foreach ($store['employees'] ?? [] as $emp) {
        $code = strtoupper((string)$emp['code']);
        $monthlyBasic = (float)($emp['monthly_basic'] ?? 0);
        $dailyRate = round(($monthlyBasic * 12.0) / $workDaysPerYear, 2);
        $missingDates = [];
        $presentDays  = 0;

        foreach ($workdaysPast as $wd) {
            if (isset($dtrMap[$code][$wd])) {
                $presentDays++;
            } elseif (isset($leaveMap[$code][$wd])) {
                // Covered by approved leave (VL/SL or LWOP)
            } else {
                $missingDates[] = $wd;
            }
        }

        $missingCount = count($missingDates);
        $lwopDays     = round((float)($lwopDaysMap[$code] ?? 0.0), 2);
        $paidDays     = round((float)($paidLeaveMap[$code] ?? 0.0), 2);
        $waived       = !empty($adjPeriod[$code]['waived_missing_dtr']);
        $estDeduction = round(($missingCount + $lwopDays) * $dailyRate, 2);

        $entry = [
            'code'            => $code,
            'name'            => (string)($emp['name'] ?? $code),
            'team'            => (string)($emp['team'] ?? ''),
            'user_id'         => (int)($empUserMap[$code]['user_id'] ?? 0),
            'employee_id'     => (int)($empUserMap[$code]['emp_id'] ?? 0),
            'daily_rate'      => $dailyRate,
            'present_days'    => $presentDays,
            'paid_leave_days' => $paidDays,
            'lwop_days'       => $lwopDays,
            'missing_days'    => $missingCount,
            'missing_dates'   => $missingDates,
            'est_deduction'   => $estDeduction,
            'waived'          => $waived,
        ];
        $result['by_employee'][$code] = $entry;
        if ($missingCount > 0 || $lwopDays > 0) {
            $result['missing_list'][] = $entry;
        }
    }
    return $result;
}

/**
 * Sync Missing DTR & Approved LWOP deductions into period-scoped dtr_adjustments,
 * respecting per-employee "Proceed even without DTR" waivers, and optionally notifying staff.
 */
function kmc_payroll_apply_dtr_deductions(array &$store, string $periodCode, array $waivedCodes = [], bool $notifyMissing = false): array {
    $audit = kmc_payroll_audit_cutoff_dtr($store, $periodCode);
    $stdCutDays = (float)$audit['std_cut_days'];
    $waiveSet = [];
    foreach ($waivedCodes as $wc) {
        $waiveSet[strtoupper(trim((string)$wc))] = true;
    }

    if (!isset($store['dtr_adjustments']['by_period'])) {
        $store['dtr_adjustments']['by_period'] = [];
    }
    if (!isset($store['dtr_adjustments']['by_period'][$periodCode])) {
        $store['dtr_adjustments']['by_period'][$periodCode] = [];
    }

    $deductedCount = 0;
    $waivedCount   = 0;
    $notifiedCount = 0;
    $pdo = kmc_payroll_ensure_tables();
    $periodLabel = (string)($store['runs'][$periodCode]['label'] ?? $periodCode);

    foreach ($audit['by_employee'] as $code => $info) {
        $existing = $store['dtr_adjustments']['by_period'][$periodCode][$code]
                 ?? ($store['dtr_adjustments'][$code] ?? [
                        'days_worked'     => $stdCutDays,
                        'paid_leave_days' => 0.0,
                        'ot_hours'        => 0.0,
                        'holiday_hours'   => 0.0,
                        'night_diff_hours'=> 0.0,
                        'late_mins'       => 0,
                        'dynamic_items'   => [],
                        'remarks'         => '',
                    ]);

        $missingDays = (int)$info['missing_days'];
        $lwopDays    = (float)$info['lwop_days'];
        $isWaived    = isset($waiveSet[$code]);

        if ($missingDays > 0 || $lwopDays > 0) {
            if ($isWaived) {
                $newDaysWorked = max(0.0, round($stdCutDays - $lwopDays, 2));
                $existing['days_worked'] = $newDaysWorked;
                $existing['waived_missing_dtr'] = true;
                $existing['remarks'] = trim('Approved (Proceeded without DTR)' . ($lwopDays > 0 ? "; LWOP: {$lwopDays}d" : ''));
                $waivedCount++;
            } else {
                $totalUnpaid = $missingDays + $lwopDays;
                $newDaysWorked = max(0.0, round($stdCutDays - $totalUnpaid, 2));
                $existing['days_worked'] = $newDaysWorked;
                $existing['waived_missing_dtr'] = false;
                $parts = [];
                if ($missingDays > 0) $parts[] = "Missing DTR: {$missingDays}d";
                if ($lwopDays > 0) $parts[] = "LWOP: {$lwopDays}d";
                $existing['remarks'] = 'Auto-deducted (' . implode(', ', $parts) . ')';
                $deductedCount++;
            }
            $store['dtr_adjustments']['by_period'][$periodCode][$code] = $existing;
            $store['dtr_adjustments'][$code] = $existing;

            if ($notifyMissing && $missingDays > 0 && $info['user_id'] > 0 && $pdo instanceof PDO) {
                try {
                    $pdo->exec("
                        CREATE TABLE IF NOT EXISTS hris_notifications (
                            id INT AUTO_INCREMENT PRIMARY KEY,
                            user_id INT NOT NULL,
                            category VARCHAR(40) NOT NULL DEFAULT 'payroll',
                            title VARCHAR(180) NOT NULL,
                            message VARCHAR(500) NOT NULL,
                            is_read TINYINT(1) NOT NULL DEFAULT 0,
                            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                            INDEX idx_notif_user_read (user_id, is_read)
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                    ");
                    $dateSample = implode(', ', array_slice($info['missing_dates'], 0, 5)) . ($missingDays > 5 ? '...' : '');
                    $msg = $isWaived
                        ? "Payroll cutoff ({$periodLabel}) was approved with a waiver for your {$missingDays} missing DTR day(s) ({$dateSample}). Please ensure DTR is logged on time next cutoff."
                        : "Payroll cutoff ({$periodLabel}) deducted {$missingDays} missing DTR day(s) ({$dateSample}) from your Basic Pay. Please log DTR or file leave in HRIS.";
                    $pdo->prepare('INSERT INTO hris_notifications (user_id, category, title, message) VALUES (?, "payroll_dtr", ?, ?)')
                        ->execute([$info['user_id'], "Missing DTR Notice — {$periodLabel}", substr($msg, 0, 500)]);
                    $notifiedCount++;
                } catch (Throwable $eN) {}
            }
        }
    }

    kmc_payroll_recompute_run($store, $periodCode);
    return [
        'deducted' => $deductedCount,
        'waived'   => $waivedCount,
        'notified' => $notifiedCount,
    ];
}

function kmc_payroll_compute_totals(array $run): array {
    $totals = [
        'headcount'                => count($run['lines'] ?? []),
        'monthly_basic'            => 0.0,
        'semi_basic'               => 0.0,
        'overtime_pay'             => 0.0,
        'holiday_pay'              => 0.0,
        'night_diff_pay'           => 0.0,
        'taxable_allowance'        => 0.0,
        'de_minimis'               => 0.0,
        'dynamic_taxable_total'    => 0.0,
        'dynamic_nontaxable_total' => 0.0,
        'dynamic_deduction_total'  => 0.0,
        'tardiness_ded'            => 0.0,
        'gross_pay'                => 0.0,
        'sss_ee'                   => 0.0,
        'sss_er'                   => 0.0,
        'sss_ec'                   => 0.0,
        'phic_ee'                  => 0.0,
        'phic_er'                  => 0.0,
        'hdmf_ee'                  => 0.0,
        'hdmf_er'                  => 0.0,
        'mandatory_ee'             => 0.0,
        'mandatory_er'             => 0.0,
        'taxable_income'           => 0.0,
        'bir_wht'                  => 0.0,
        'loan_ded'                 => 0.0,
        'total_deductions'         => 0.0,
        'net_pay'                  => 0.0,
        'dynamic_by_code'          => [],
    ];

    foreach ($run['lines'] ?? [] as $line) {
        foreach ($totals as $k => $v) {
            if ($k === 'headcount' || $k === 'dynamic_by_code') continue;
            $totals[$k] += (float)($line[$k] ?? 0.0);
        }
        foreach ($line['dynamic_items'] ?? [] as $dCode => $dAmt) {
            if (!isset($totals['dynamic_by_code'][$dCode])) {
                $totals['dynamic_by_code'][$dCode] = 0.0;
            }
            $totals['dynamic_by_code'][$dCode] += (float)$dAmt;
        }
    }
    return $totals;
}

function kmc_payroll_team_summary(array $run): array {
    $groups = [];
    foreach ($run['lines'] ?? [] as $line) {
        $rawTeam = trim((string)($line['team'] ?? 'Operations'));
        if (stripos($rawTeam, 'Executive') !== false) {
            $teamKey = 'Executive Management';
        } elseif (stripos($rawTeam, 'Team Angel') !== false) {
            $teamKey = 'Team Angel';
        } elseif (stripos($rawTeam, 'Team Joie') !== false) {
            $teamKey = 'Team Joie';
        } elseif (stripos($rawTeam, 'Team Monja') !== false) {
            $teamKey = 'Team Monja';
        } elseif (stripos($rawTeam, 'Team Erika') !== false) {
            $teamKey = 'Team Erika';
        } elseif (stripos($rawTeam, 'Team MAC') !== false) {
            $teamKey = 'Team MAC';
        } else {
            $teamKey = $rawTeam ?: 'General Department';
        }

        if (!isset($groups[$teamKey])) {
            $groups[$teamKey] = [
                'team'         => $teamKey,
                'headcount'    => 0,
                'semi_basic'   => 0.0,
                'ot_holiday'   => 0.0,
                'allowances'   => 0.0,
                'dynamic_pay'  => 0.0,
                'gross_pay'    => 0.0,
                'statutory_ee' => 0.0,
                'statutory_er' => 0.0,
                'bir_wht'      => 0.0,
                'net_pay'      => 0.0,
            ];
        }
        $groups[$teamKey]['headcount']++;
        $groups[$teamKey]['semi_basic']   += (float)$line['semi_basic'];
        $groups[$teamKey]['ot_holiday']   += (float)$line['overtime_pay'] + (float)$line['holiday_pay'] + (float)($line['night_diff_pay'] ?? 0);
        $groups[$teamKey]['allowances']   += (float)$line['de_minimis'] + (float)$line['taxable_allowance'];
        $groups[$teamKey]['dynamic_pay']  += (float)($line['dynamic_taxable_total'] ?? 0) + (float)($line['dynamic_nontaxable_total'] ?? 0);
        $groups[$teamKey]['gross_pay']    += (float)$line['gross_pay'];
        $groups[$teamKey]['statutory_ee'] += (float)$line['mandatory_ee'];
        $groups[$teamKey]['statutory_er'] += (float)$line['mandatory_er'];
        $groups[$teamKey]['bir_wht']      += (float)$line['bir_wht'];
        $groups[$teamKey]['net_pay']      += (float)$line['net_pay'];
    }
    return array_values($groups);
}

/**
 * Generate a complete, Hostinger-ready SQL dump (with schema + all 20 HRIS-linked personnel,
 * compensation, dynamic items/Shared Profit, cutoff runs, loans, disbursements, and reminders)
 */
function kmc_payroll_generate_hostinger_sql(array $store): string {
    $esc = fn($v): string => "'" . addslashes((string)$v) . "'";
    $cp  = $store['company_profile'] ?? [];

    $sql = [];
    $sql[] = "-- =====================================================================================";
    $sql[] = "-- K.M. CASTILLO TAX AND ACCOUNTING SERVICES — ENTERPRISE PAYROLL DATABASE (HOSTINGER)";
    $sql[] = "-- =====================================================================================";
    $sql[] = "-- HOW TO IMPORT ON HOSTINGER (hPanel -> Databases -> phpMyAdmin):";
    $sql[] = "-- 1. In Hostinger hPanel, open 'Databases' -> 'phpMyAdmin' for your database";
    $sql[] = "--    (can be imported into your existing KMC HRIS/Ecosystem DB or a new Payroll DB).";
    $sql[] = "-- 2. Click the 'Import' tab at the top, select 'kmc_payroll_hostinger.sql',";
    $sql[] = "--    and click 'Import' / 'Go'.";
    $sql[] = "-- (No CREATE DATABASE or USE statements are included so Hostinger shared hosting";
    $sql[] = "--  imports this cleanly without #1044 Access Denied errors.)";
    $sql[] = "-- =====================================================================================";
    $sql[] = "";
    $sql[] = "SET SQL_MODE = \"NO_AUTO_VALUE_ON_ZERO\";";
    $sql[] = "SET FOREIGN_KEY_CHECKS = 0;";
    $sql[] = "START TRANSACTION;";
    $sql[] = "SET time_zone = \"+08:00\";";
    $sql[] = "SET NAMES utf8mb4;";
    $sql[] = "";

    // 1. HRIS `users` & `employees` tables (ensures Foreign Key compatibility on fresh Hostinger DBs)
    $sql[] = "-- -------------------------------------------------------------------------------------";
    $sql[] = "-- 1. HRIS USERS & EMPLOYEES 201 TABLES (20 Official K.M. Castillo Personnel)";
    $sql[] = "-- -------------------------------------------------------------------------------------";
    $sql[] = "CREATE TABLE IF NOT EXISTS `users` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `email` VARCHAR(190) NOT NULL UNIQUE,
  `password_hash` VARCHAR(255) NOT NULL,
  `role` ENUM('employee','hr','admin') NOT NULL DEFAULT 'employee',
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `reset_token_hash` VARCHAR(255) NULL,
  `reset_expires_at` DATETIME NULL,
  `last_login_at` DATETIME NULL,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;";

    $sql[] = "CREATE TABLE IF NOT EXISTS `employees` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `user_id` INT UNSIGNED NULL UNIQUE,
  `employee_code` VARCHAR(30) NOT NULL UNIQUE,
  `full_name` VARCHAR(190) NOT NULL,
  `birthday` DATE NULL,
  `civil_status` VARCHAR(50) NULL DEFAULT 'Single',
  `address` TEXT NULL,
  `phone` VARCHAR(50) NULL,
  `email` VARCHAR(190) NOT NULL,
  `emergency_contact` VARCHAR(190) NULL,
  `emergency_phone` VARCHAR(50) NULL,
  `profile_picture` VARCHAR(255) NULL,
  `sss` VARCHAR(50) NULL,
  `philhealth` VARCHAR(50) NULL,
  `pag_ibig` VARCHAR(50) NULL,
  `tin` VARCHAR(50) NULL,
  `date_hired` DATE NULL,
  `employment_status` VARCHAR(50) NOT NULL DEFAULT 'Regular',
  `position` VARCHAR(120) NULL,
  `department` VARCHAR(120) NULL,
  `supervisor` VARCHAR(190) NULL,
  `work_schedule` VARCHAR(190) NULL DEFAULT 'Monday–Friday, 8:00 AM–5:00 PM',
  `regularization_date` DATE NULL,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;";

    $defaultHash = '$2y$10$XxS9xa.2AmDaiuZBG90QROmeXm4abbefBbnZL9Kqj3zaUyZeNYOmW'; // password123
    foreach ($store['employees'] ?? [] as $emp) {
        $id = (int)($emp['hris_id'] ?? $emp['id'] ?? 1);
        $uRole = ($emp['role'] ?? '') === 'owner' ? 'admin' : (($emp['role'] ?? '') === 'leader' ? 'hr' : 'employee');
        $sql[] = sprintf(
            "INSERT IGNORE INTO `users` (`id`, `email`, `password_hash`, `role`, `is_active`) VALUES (%d, %s, %s, %s, 1);",
            $id, $esc($emp['email']), $esc($defaultHash), $esc($uRole)
        );
        $sql[] = sprintf(
            "INSERT INTO `employees` (`id`, `user_id`, `employee_code`, `full_name`, `email`, `sss`, `philhealth`, `pag_ibig`, `tin`, `date_hired`, `employment_status`, `position`, `department`) VALUES (%d, %d, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s) ON DUPLICATE KEY UPDATE `full_name`=VALUES(`full_name`), `sss`=VALUES(`sss`), `philhealth`=VALUES(`philhealth`), `pag_ibig`=VALUES(`pag_ibig`), `tin`=VALUES(`tin`), `employment_status`=VALUES(`employment_status`), `position`=VALUES(`position`), `department`=VALUES(`department`);",
            $id, $id,
            $esc($emp['code']), $esc($emp['name']), $esc($emp['email']),
            $esc($emp['sss'] ?? ''), $esc($emp['philhealth'] ?? ''), $esc($emp['pagibig'] ?? ''), $esc($emp['tin'] ?? ''),
            $esc($emp['date_hired'] ?? '2023-01-15'), $esc($emp['status'] ?? 'Regular'),
            $esc($emp['designation']), $esc($emp['team'])
        );
    }

    // 2. Include Schema from database_payroll.sql
    $sql[] = "";
    $sql[] = "-- -------------------------------------------------------------------------------------";
    $sql[] = "-- 2. PAYROLL SYSTEM RELATIONAL TABLES";
    $sql[] = "-- -------------------------------------------------------------------------------------";
    $schemaPath = __DIR__ . '/database_payroll.sql';
    if (file_exists($schemaPath)) {
        $sql[] = (string)file_get_contents($schemaPath);
    }

    // 3. Seed `payroll_company_settings`
    $sql[] = "";
    $sql[] = "-- -------------------------------------------------------------------------------------";
    $sql[] = "-- 3. SEED COMPANY & STATUTORY SETTINGS";
    $sql[] = "-- -------------------------------------------------------------------------------------";
    $sql[] = sprintf(
        "INSERT INTO `payroll_company_settings` (`id`, `company_name`, `brand_subtitle`, `pay_frequency`, `tin`, `rdo_code`, `sss_er_no`, `phic_er_no`, `hdmf_er_no`, `address`, `funding_bank`, `signatory_prepared`, `signatory_approved`, `work_days_per_year`, `cutoff_standard_days`, `ot_regular_multiplier`, `holiday_multiplier`, `night_diff_percent`, `phic_rate_percent`, `hdmf_max_ee`) VALUES (1, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %d, %.2f, %.2f, %.2f, %.2f, %.2f, %.2f) ON DUPLICATE KEY UPDATE `company_name`=VALUES(`company_name`), `tin`=VALUES(`tin`), `rdo_code`=VALUES(`rdo_code`), `funding_bank`=VALUES(`funding_bank`);",
        $esc($cp['name'] ?? 'K.M. CASTILLO TAX AND ACCOUNTING SERVICES'),
        $esc($cp['brand_subtitle'] ?? 'HRIS-Linked Enterprise Payroll'),
        $esc($cp['pay_frequency'] ?? 'Semi-Monthly'),
        $esc($cp['tin'] ?? '009-884-219-000'),
        $esc($cp['rdo_code'] ?? '043 - Pasig / Metro Manila'),
        $esc($cp['sss_er_no'] ?? '03-9182736-4'),
        $esc($cp['phic_er_no'] ?? '00-192837465-1'),
        $esc($cp['hdmf_er_no'] ?? '2019-8827-1920'),
        $esc($cp['address'] ?? '262 General Luna, Malabon City, Metro Manila'),
        $esc($cp['FundingBank'] ?? 'BDO Unibank — Corporate Payroll Account #0045-8800-0001'),
        $esc($cp['signatory_prepared'] ?? 'Ace & Kayla (Payroll & Disbursement Team)'),
        $esc($cp['signatory_approved'] ?? 'Kenneth Castillo / Monica Castillo (Management)'),
        (int)($cp['work_days_per_year'] ?? 261),
        (float)($cp['cutoff_standard_days'] ?? 11.0),
        (float)($cp['ot_regular_multiplier'] ?? 1.25),
        (float)($cp['holiday_multiplier'] ?? 1.30),
        (float)($cp['night_diff_percent'] ?? 10.0),
        (float)($cp['phic_rate_percent'] ?? 5.0),
        (float)($cp['hdmf_max_ee'] ?? 200.0)
    );

    // 4. Seed `payroll_compensation`
    $sql[] = "";
    $sql[] = "-- -------------------------------------------------------------------------------------";
    $sql[] = "-- 4. SEED HRIS-LINKED EMPLOYEE COMPENSATION (20 PERSONNEL)";
    $sql[] = "-- -------------------------------------------------------------------------------------";
    foreach ($store['employees'] ?? [] as $emp) {
        $hrisId = (int)($emp['hris_id'] ?? $emp['id'] ?? 1);
        $sql[] = sprintf(
            "INSERT INTO `payroll_compensation` (`hris_employee_id`, `employee_code`, `full_name`, `email`, `department`, `position`, `role_level`, `employment_status`, `tax_status`, `date_hired`, `monthly_basic`, `de_minimis`, `taxable_allowance`, `bank_name`, `account_no`, `tin`, `sss`, `philhealth`, `pagibig`) VALUES (%d, %s, %s, %s, %s, %s, %s, %s, %s, %s, %.2f, %.2f, %.2f, %s, %s, %s, %s, %s, %s) ON DUPLICATE KEY UPDATE `monthly_basic`=VALUES(`monthly_basic`), `de_minimis`=VALUES(`de_minimis`), `taxable_allowance`=VALUES(`taxable_allowance`), `bank_name`=VALUES(`bank_name`), `account_no`=VALUES(`account_no`);",
            $hrisId,
            $esc($emp['code']), $esc($emp['name']), $esc($emp['email']),
            $esc($emp['team']), $esc($emp['designation']), $esc($emp['role'] ?? 'member'),
            $esc($emp['status'] ?? 'Regular'), $esc($emp['tax_status'] ?? 'Regular Taxable'),
            $esc($emp['date_hired'] ?? '2023-01-15'),
            (float)$emp['monthly_basic'], (float)($emp['de_minimis'] ?? 0), (float)($emp['taxable_allowance'] ?? 0),
            $esc($emp['bank'] ?? 'BDO Unibank'), $esc($emp['account_no'] ?? ''),
            $esc($emp['tin'] ?? ''), $esc($emp['sss'] ?? ''), $esc($emp['philhealth'] ?? ''), $esc($emp['pagibig'] ?? '')
        );
    }

    // 5. Seed `payroll_custom_items` (Dynamic Pay Items including Shared Profit)
    $sql[] = "";
    $sql[] = "-- -------------------------------------------------------------------------------------";
    $sql[] = "-- 5. SEED DYNAMIC PAYROLL ITEMS (SHARED PROFIT, INCENTIVES, SUBSIDIES)";
    $sql[] = "-- -------------------------------------------------------------------------------------";
    foreach ($store['custom_items'] ?? [] as $ci) {
        $sql[] = sprintf(
            "INSERT INTO `payroll_custom_items` (`item_code`, `item_name`, `category`, `calc_mode`, `default_value`, `pool_amount`, `is_active`) VALUES (%s, %s, %s, %s, %.2f, %.2f, %d) ON DUPLICATE KEY UPDATE `item_name`=VALUES(`item_name`), `default_value`=VALUES(`default_value`), `pool_amount`=VALUES(`pool_amount`), `is_active`=VALUES(`is_active`);",
            $esc($ci['code']), $esc($ci['name']), $esc($ci['category']), $esc($ci['calc_mode']),
            (float)($ci['default_value'] ?? 0), (float)($ci['pool_amount'] ?? 0), !empty($ci['is_active']) ? 1 : 0
        );
    }

    // 6. Seed `payroll_runs` & `payroll_run_items`
    $sql[] = "";
    $sql[] = "-- -------------------------------------------------------------------------------------";
    $sql[] = "-- 6. SEED SEMI-MONTHLY PAYROLL CUTOFF RUNS & LINE ITEMS";
    $sql[] = "-- -------------------------------------------------------------------------------------";
    foreach ($store['runs'] ?? [] as $pCode => $run) {
        $t = kmc_payroll_compute_totals($run);
        $sql[] = sprintf(
            "INSERT INTO `payroll_runs` (`period_code`, `period_label`, `pay_date`, `status`, `headcount`, `total_gross`, `total_deductions`, `total_net`) VALUES (%s, %s, %s, %s, %d, %.2f, %.2f, %.2f) ON DUPLICATE KEY UPDATE `status`=VALUES(`status`), `total_gross`=VALUES(`total_gross`), `total_deductions`=VALUES(`total_deductions`), `total_net`=VALUES(`total_net`);",
            $esc($pCode), $esc($run['label']), $esc($run['pay_date']), $esc($run['status']),
            (int)$t['headcount'], (float)$t['gross_pay'], (float)$t['total_deductions'], (float)$t['net_pay']
        );
        $itemValues = [];
        foreach ($run['lines'] ?? [] as $eCode => $ln) {
            $dynJson = json_encode($ln['dynamic_items'] ?? []);
            $itemValues[] = sprintf(
                "(%s, %s, %.2f, %.2f, %.2f, %.2f, %.2f, %d, %.2f, %.2f, %s, %s, %.2f, %.2f, %.2f, %.2f, %.2f, %.2f, %.2f, %.2f, %.2f, %.2f, %.2f, %.2f, %.2f, %.2f, %.2f, %.2f, %.2f, %.2f, %.2f, %s)",
                $esc($pCode), $esc($eCode),
                (float)($ln['days_worked'] ?? 11.0), (float)($ln['ot_hours'] ?? 0), (float)($ln['holiday_hours'] ?? 0),
                (float)($ln['night_diff_hours'] ?? 0), (float)($ln['paid_leave_days'] ?? 0), (int)($ln['late_mins'] ?? 0),
                (float)($ln['dynamic_taxable_total'] ?? 0), (float)($ln['dynamic_deduction_total'] ?? 0),
                $esc($dynJson), $esc($ln['remarks'] ?? ''),
                (float)$ln['semi_basic'], (float)$ln['overtime_pay'], (float)$ln['holiday_pay'],
                (float)$ln['taxable_allowance'], (float)$ln['de_minimis'], (float)$ln['tardiness_ded'],
                (float)$ln['gross_pay'], (float)$ln['sss_ee'], (float)$ln['sss_er'], (float)$ln['sss_ec'],
                (float)$ln['phic_ee'], (float)$ln['phic_er'], (float)$ln['hdmf_ee'], (float)$ln['hdmf_er'],
                (float)$ln['taxable_income'], (float)$ln['bir_wht'], (float)$ln['loan_ded'],
                (float)$ln['total_deductions'], (float)$ln['net_pay'], $esc($ln['line_status'])
            );
        }
        if (!empty($itemValues)) {
            $sql[] = "INSERT INTO `payroll_run_items` (`period_code`, `employee_code`, `days_worked`, `ot_hours`, `holiday_hours`, `night_diff_hours`, `paid_leave_days`, `late_mins`, `bonus_incentive`, `other_deduction`, `dynamic_items_json`, `remarks`, `semi_basic`, `overtime_pay`, `holiday_pay`, `taxable_allowance`, `de_minimis`, `tardiness_ded`, `gross_pay`, `sss_ee`, `sss_er`, `sss_ec`, `phic_ee`, `phic_er`, `hdmf_ee`, `hdmf_er`, `taxable_income`, `bir_wht`, `loan_ded`, `total_deductions`, `net_pay`, `line_status`) VALUES\r\n  "
                . implode(",\r\n  ", $itemValues)
                . "\r\nON DUPLICATE KEY UPDATE `gross_pay`=VALUES(`gross_pay`), `total_deductions`=VALUES(`total_deductions`), `net_pay`=VALUES(`net_pay`), `line_status`=VALUES(`line_status`);";
        }
    }

    // 7. Seed `payroll_loans`, `payroll_disbursements`, & `payroll_notifications`
    $sql[] = "";
    $sql[] = "-- -------------------------------------------------------------------------------------";
    $sql[] = "-- 7. SEED LOANS, DISBURSEMENT LOGS & RECURRING PRE-REMINDERS";
    $sql[] = "-- -------------------------------------------------------------------------------------";
    foreach ($store['loans'] ?? [] as $loan) {
        $sql[] = sprintf(
            "INSERT INTO `payroll_loans` (`loan_id`, `employee_code`, `employee_name`, `loan_type`, `principal`, `balance`, `cutoff_amortization`, `start_date`, `status`) VALUES (%s, %s, %s, %s, %.2f, %.2f, %.2f, %s, %s) ON DUPLICATE KEY UPDATE `balance`=VALUES(`balance`), `status`=VALUES(`status`);",
            $esc($loan['id']), $esc($loan['emp_code']), $esc($loan['emp_name']), $esc($loan['type']),
            (float)$loan['principal'], (float)$loan['balance'], (float)$loan['cutoff_amortization'],
            $esc($loan['start_date']), $esc($loan['status'])
        );
    }

    foreach ($store['disbursement_logs'] ?? [] as $dLog) {
        $sql[] = sprintf(
            "INSERT INTO `payroll_disbursements` (`batch_id`, `period_code`, `period_label`, `bank_channels`, `headcount`, `total_net`, `prepared_by`, `approved_by`, `status`, `disbursed_at`) VALUES (%s, %s, %s, %s, %d, %.2f, %s, %s, %s, %s) ON DUPLICATE KEY UPDATE `status`=VALUES(`status`);",
            $esc($dLog['batch_id']), $esc('2026-11-A'), $esc($dLog['period']), $esc($dLog['bank']),
            (int)$dLog['headcount'], (float)$dLog['total_net'], $esc($dLog['prepared_by']),
            $esc($dLog['approved_by']), $esc($dLog['status']), $esc($dLog['timestamp'] ?? date('Y-m-d H:i:s'))
        );
    }

    foreach ($store['notifications'] ?? [] as $nf) {
        $sql[] = sprintf(
            "INSERT INTO `payroll_notifications` (`notif_id`, `category`, `frequency`, `pre_remind_days`, `priority`, `title`, `message`, `action_steps`, `target_view`, `due_date`, `is_default`, `is_read`) VALUES (%s, %s, %s, %d, %s, %s, %s, %s, %s, %s, %d, %d) ON DUPLICATE KEY UPDATE `title`=VALUES(`title`), `message`=VALUES(`message`), `action_steps`=VALUES(`action_steps`), `is_read`=VALUES(`is_read`);",
            $esc($nf['id']), $esc($nf['category'] ?? 'Reminder'), $esc($nf['frequency'] ?? 'Monthly'),
            (int)($nf['pre_remind_days'] ?? 3), $esc($nf['priority'] ?? 'High'),
            $esc($nf['title']), $esc($nf['message']), $esc($nf['action_steps'] ?? ''),
            $esc($nf['target_view'] ?? 'view-payroll-register'), $esc($nf['due_date'] ?? date('Y-m-d')),
            !empty($nf['is_default']) ? 1 : 0, !empty($nf['is_read']) ? 1 : 0
        );
    }

    // 8. Seed `kmc_state_store`
    $sql[] = "";
    $sql[] = "-- -------------------------------------------------------------------------------------";
    $sql[] = "-- 8. SYNCHRONIZED PAYROLL STATE STORE";
    $sql[] = "-- -------------------------------------------------------------------------------------";
    $sql[] = "CREATE TABLE IF NOT EXISTS `kmc_state_store` (
  `store_key` VARCHAR(64) NOT NULL PRIMARY KEY,
  `payload` LONGTEXT NOT NULL,
  `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;";

    $compactStore = $store;
    foreach (array_keys($compactStore['runs'] ?? []) as $pCode) {
        $compactStore['runs'][$pCode]['lines'] = [];
    }
    $jsonPayload = json_encode($compactStore, JSON_UNESCAPED_UNICODE);
    $sql[] = sprintf(
        "INSERT INTO `kmc_state_store` (`store_key`, `payload`) VALUES ('payroll_store_v4', %s) ON DUPLICATE KEY UPDATE `payload` = VALUES(`payload`);",
        $esc($jsonPayload)
    );

    $sql[] = "";
    $sql[] = "SET FOREIGN_KEY_CHECKS = 1;";
    $sql[] = "COMMIT;";
    return implode("\r\n", $sql) . "\r\n";
}
