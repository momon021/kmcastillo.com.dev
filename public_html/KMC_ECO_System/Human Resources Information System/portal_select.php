<?php
declare(strict_types=1);
require __DIR__ . '/config.php';
if (file_exists(__DIR__ . '/../shared/ecosystem_core.php')) {
    require_once __DIR__ . '/../shared/ecosystem_core.php';
}
if (file_exists(__DIR__ . '/../shared/access_control_helper.php')) {
    require_once __DIR__ . '/../shared/access_control_helper.php';
}

$isTireBridge = !empty($_SESSION['tire_portal_user']) && is_array($_SESSION['tire_portal_user']);
if ($isTireBridge) {
    $tu = $_SESSION['tire_portal_user'];
    $isTireSuperAdmin = (($tu['access_type'] ?? '') === 'Super_Admin');
    $tuUser  = strtolower(trim((string)($tu['username'] ?? '')));
    $tuEmail = strtolower(trim((string)($tu['email'] ?? '')));
    $tuName  = trim((string)($tu['name'] ?? 'System Developer'));

    // Try matching this Tire Super_Admin to their OWN real HRIS employee record (never by Tire id!)
    $empRow = null;
    if ($isTireSuperAdmin) {
        try {
            if ($tuUser === 'kmc_admin' || stripos($tuName, 'kenneth castillo') !== false || stripos($tuName, 'km castillo owner') !== false) {
                $st = db()->prepare("SELECT id, user_id, employee_code, full_name, email, department, position, profile_picture FROM employees WHERE UPPER(employee_code) = 'KMC-001' OR LOWER(email) IN ('kenneth@kmcastillo.com', 'kenneth.castillo@kmcastillo.com') LIMIT 1");
                $st->execute();
                $empRow = $st->fetch() ?: null;
            } elseif ($tuEmail !== '') {
                $st = db()->prepare('SELECT id, user_id, employee_code, full_name, email, department, position, profile_picture FROM employees WHERE LOWER(email) = ? LIMIT 1');
                $st->execute([$tuEmail]);
                $empRow = $st->fetch() ?: null;
            }
        } catch (Throwable $e) {
            $empRow = null;
        }
    }

    if ($empRow) {
        // Matched their own real HRIS employee record (e.g. kmc_admin -> Kenneth Castillo, or matching email)
        $u = [
            'id'          => (int)($empRow['user_id'] ?? ($tu['central_user_id'] ?? 0)),
            'employee_id' => (int)$empRow['id'],
            'code'        => (string)$empRow['employee_code'],
            'name'        => (string)$empRow['full_name'],
            'email'       => (string)($empRow['email'] ?: $tuEmail),
            'role'        => 'admin',
            'department'  => (string)($empRow['department'] ?: 'Executive Management'),
            'position'    => (string)($empRow['position'] ?: 'Owner / Manager'),
            'team'        => (string)($empRow['department'] ?: 'Executive Management'),
            'designation' => (string)($empRow['position'] ?: 'Owner / Manager'),
            'is_tire_dev' => false,
        ];
        $_SESSION['user'] = $u;
    } else {
        // No HRIS employee record (e.g. Dev Super_Admin) -> standalone DEV-ADMIN, never link to another employee
        $devCode = $isTireSuperAdmin ? 'DEV-ADMIN' : ('TIRE-' . str_pad((string)($tu['id'] ?? 0), 3, '0', STR_PAD_LEFT));
        $u = [
            'id'          => (int)($tu['central_user_id'] ?? 0),
            'employee_id' => 0,
            'code'        => $devCode,
            'name'        => $tuName,
            'email'       => $tuEmail,
            'role'        => $isTireSuperAdmin ? 'admin' : 'employee',
            'department'  => $isTireSuperAdmin ? 'System Administration' : (string)($tu['company_name'] ?? 'Inventory Operations'),
            'position'    => $isTireSuperAdmin ? 'Level 1 Developer Admin' : (string)($tu['branch_name'] ?? ($tu['role'] ?? 'Staff')),
            'team'        => $isTireSuperAdmin ? 'System Administration' : (string)($tu['company_name'] ?? 'Inventory Operations'),
            'designation' => $isTireSuperAdmin ? 'Level 1 Developer Admin' : (string)($tu['branch_name'] ?? ($tu['role'] ?? 'Staff')),
            'is_tire_dev' => $isTireSuperAdmin,
        ];
        if ($isTireSuperAdmin) {
            $_SESSION['user'] = $u;
        }
    }
    $isAdmin     = $isTireSuperAdmin;
    $isHr        = $isTireSuperAdmin;
    $isMarketing = $isTireSuperAdmin;
} else {
    $u = require_login();
    if (!empty($u['must_change_password'])) {
        header('Location: change_password.php');
        exit;
    }

    $isAdmin     = is_admin($u);
    $isHr        = is_hr($u);
    $isMarketing = is_marketing_team($u);

    // Fetch employee record for profile photo & details (match by own_employee_id, user_id, email, or code)
    $empRow = null;
    try {
        $resolvedEmpId = function_exists('own_employee_id') ? own_employee_id($u) : 0;
        if ($resolvedEmpId > 0) {
            $st = db()->prepare('SELECT id, employee_code, full_name, department, position, profile_picture FROM employees WHERE id = ? LIMIT 1');
            $st->execute([$resolvedEmpId]);
            $empRow = $st->fetch() ?: null;
        }
        if (!$empRow) {
            $uEmail = strtolower(trim((string)($u['email'] ?? '')));
            $uCode  = strtoupper(trim((string)($u['code'] ?? '')));
            $st = db()->prepare('SELECT id, employee_code, full_name, department, position, profile_picture FROM employees WHERE user_id = ? OR (LOWER(email) = ? AND ? != "") OR (UPPER(employee_code) = ? AND ? != "") LIMIT 1');
            $st->execute([(int)$u['id'], $uEmail, $uEmail, $uCode, $uCode]);
            $empRow = $st->fetch() ?: null;
        }
    } catch (Throwable $e) {}
}

$displayName  = $empRow['full_name'] ?? ($u['name'] ?? $u['email']);
$empId        = (int)($empRow['id'] ?? ($u['employee_id'] ?? 0));
$hasPhoto     = !empty($empRow['profile_picture']);
$avatarUrl    = $hasPhoto && $empId > 0 ? ('profile-photo.php?id=' . $empId . '&v=' . urlencode((string)$empRow['profile_picture'])) : '';
$userInitials = strtoupper(substr(trim((string)$displayName), 0, 1) ?: 'U');

// Ensure shared SSO sessions are active for connected portals
$sharedAuth = [
    'id'          => (int)($u['id'] ?? 0),
    'code'        => (string)($empRow['employee_code'] ?? ($u['code'] ?? ($isTireBridge ? 'DEV-ADMIN' : 'KMC-001'))),
    'name'        => (string)$displayName,
    'email'       => (string)($u['email'] ?? ''),
    'role'        => $isAdmin ? 'owner' : ($isHr ? 'leader' : 'member'),
    'team'        => (string)($empRow['department'] ?? ($u['department'] ?? 'Operations')),
    'designation' => (string)($empRow['position'] ?? ($u['position'] ?? 'Team Member')),
    'login_at'    => date('Y-m-d H:i:s'),
];

// Load centralized Level 1 Access Control permissions (per-company & per-user)
$acStore = function_exists('kmc_ac_load_store') ? kmc_ac_load_store(db()) : null;
if ($isTireBridge) {
    $tu = $_SESSION['tire_portal_user'];
    $isTireSuperAdmin = (($tu['access_type'] ?? '') === 'Super_Admin');
    if ($isTireSuperAdmin) {
        $effectiveApps = ['operations' => true, 'hris' => true, 'payroll' => true, 'crm' => true, 'billing' => true, 'inventory' => true, 'demo_inventory' => true];
        $userCompanyKey = 'kmc_main';
        $userCompanyName = 'K.M. Castillo Tax and Accounting Services';
    } else {
        $effectiveApps = ['hris' => false, 'payroll' => false, 'crm' => false, 'inventory' => true, 'demo_inventory' => false];
        $userCompanyKey = (string)($tu['company_key'] ?? 'sun_maru');
        $userCompanyName = (string)($tu['company_name'] ?? 'Sun Maru Enterprise');
    }
} else {
    $effectiveApps = ($acStore !== null && function_exists('kmc_ac_effective_apps'))
        ? kmc_ac_effective_apps($u, $acStore)
        : ['hris' => true, 'payroll' => ($isAdmin || $isHr), 'crm' => ($isAdmin || $isMarketing), 'inventory' => $isAdmin, 'demo_inventory' => $isAdmin];
    $userCompanyKey = ($acStore !== null && function_exists('kmc_ac_user_company_key'))
        ? kmc_ac_user_company_key((int)($u['id'] ?? 0), $acStore)
        : 'kmc_main';
    $userCompanyName = ($acStore !== null && isset($acStore['companies'][$userCompanyKey]['name']))
        ? (string)$acStore['companies'][$userCompanyKey]['name']
        : 'K.M. Castillo Tax and Accounting Services';
}

// Always sync connected SSO sessions with the currently logged-in user (never keep a stale user!)
if (!empty($effectiveApps['hris'])) {
    $_SESSION['kmc_auth_hris'] = array_merge($sharedAuth, ['system' => 'hris']);
} else {
    unset($_SESSION['kmc_auth_hris']);
}
if (!empty($effectiveApps['payroll'])) {
    $_SESSION['kmc_auth_payroll'] = array_merge($sharedAuth, ['system' => 'payroll']);
} else {
    unset($_SESSION['kmc_auth_payroll']);
}
if (!empty($effectiveApps['crm'])) {
    $_SESSION['kmc_auth_crm'] = array_merge($sharedAuth, ['system' => 'crm', 'team' => 'Marketing Team']);
} else {
    unset($_SESSION['kmc_auth_crm']);
}
if (!empty($effectiveApps['billing']) || !empty($effectiveApps['hris'])) {
    $_SESSION['kmc_auth_billing'] = array_merge($sharedAuth, ['system' => 'billing']);
} else {
    unset($_SESSION['kmc_auth_billing']);
}

// Helper to resolve portal logo path in /KMC_ECO_System/assets/images/
function kmc_portal_logo_src(string $baseName): string {
    $imgDir = dirname(__DIR__) . '/assets/images/';
    foreach (['jfif', 'png', 'webp', 'jpg', 'jpeg', 'svg'] as $ext) {
        if (is_file($imgDir . $baseName . '.' . $ext)) {
            return '../assets/images/' . $baseName . '.' . $ext;
        }
    }
    return '../assets/images/' . $baseName . '.jfif';
}

// Build per-company separated portal sections dynamically from Level 1 Access Control & Role Hierarchy
$portals = [];
$companySections = [];
$appsCatalog = function_exists('kmc_ac_apps_catalog') ? kmc_ac_apps_catalog() : [];
$allCompanies = ($acStore !== null && is_array($acStore['companies'] ?? null)) ? $acStore['companies'] : [];

// Determine which companies this user can see on the landing page:
// - Level 1 Admin sees all active companies separated cleanly by company
// - Global Tire Admin (all_tire) sees Sun Maru & Marpe separated
// - Non-admin users see only their assigned company
$visibleCompanies = [];
if ($isAdmin && !empty($allCompanies)) {
    foreach ($allCompanies as $cKey => $cDef) {
        if (!empty($cDef['is_active'])) {
            $visibleCompanies[$cKey] = $cDef;
        }
    }
} elseif ($isTireBridge && $userCompanyKey === 'all_tire' && !empty($allCompanies)) {
    foreach (['sun_maru', 'marpe_logistics', 'cmr8'] as $tk) {
        if (isset($allCompanies[$tk]) && !empty($allCompanies[$tk]['is_active'])) {
            $visibleCompanies[$tk] = $allCompanies[$tk];
        }
    }
}
if (empty($visibleCompanies)) {
    $assignedComp = $allCompanies[$userCompanyKey] ?? [
        'key'       => $userCompanyKey,
        'name'      => $userCompanyName,
        'code'      => strtoupper($userCompanyKey),
        'is_active' => true,
        'apps'      => $effectiveApps,
    ];
    $visibleCompanies[$userCompanyKey] = $assignedComp;
}

// Determine user's base allowed apps (for per-company intersection)
$uidInt = (int)($u['id'] ?? 0);
if ($isTireBridge) {
    $userBaseApps = $effectiveApps;
} else {
    $userOverride = ($acStore !== null && is_array($acStore['user_access'][(string)$uidInt] ?? null))
        ? $acStore['user_access'][(string)$uidInt]
        : null;
    $useCustomMode = is_array($userOverride) && (($userOverride['mode'] ?? 'role_default') === 'custom') && is_array($userOverride['apps'] ?? null);
    $userBaseApps = $useCustomMode
        ? $userOverride['apps']
        : (function_exists('kmc_ac_role_default_apps') ? kmc_ac_role_default_apps($u) : $effectiveApps);
}

$accentPalette = ['#1D4ED8', '#0F766E', '#D97706', '#7C3AED', '#DC2626', '#0284C7'];
$cIdx = 0;
foreach ($visibleCompanies as $cKey => $cDef) {
    $cAppsMap = is_array($cDef['apps'] ?? null) ? $cDef['apps'] : [];
    $cPortals = [];
    foreach ($appsCatalog as $appKey => $appDef) {
        $companyAllows = array_key_exists($appKey, $cAppsMap) ? !empty($cAppsMap[$appKey]) : false;
        $userAllows    = $isAdmin ? true : !empty($userBaseApps[$appKey]);
        if (!$companyAllows || !$userAllows) {
            continue;
        }
        $cardItem = [
            'key'   => $appDef['key'],
            'title' => $appDef['title'],
            'line1' => $appDef['line1'],
            'line2' => $appDef['line2'],
            'btn'   => $appDef['btn'],
            'url'   => 'portal_select.php?launch=' . urlencode($appDef['key']) . '&company=' . urlencode((string)$cKey),
            'raw_url' => $appDef['url'],
            'theme' => $appDef['theme'],
            'logo'  => kmc_portal_logo_src($appDef['logo']),
        ];
        $cPortals[] = $cardItem;
        $portals[$appDef['key']] = $cardItem;
    }

    $companySections[] = [
        'key'        => (string)$cKey,
        'name'       => (string)($cDef['name'] ?? $cKey),
        'code'       => (string)($cDef['code'] ?? strtoupper((string)$cKey)),
        'is_primary' => ((string)$cKey === $userCompanyKey),
        'accent'     => $accentPalette[$cIdx % count($accentPalette)],
        'portals'    => $cPortals,
    ];
    $cIdx++;
}

// Strict Level 1 Developer Admin flag (only master-provider Level 1 Admins see global traffic & activity)
$isLevel1DevAdmin = ($isAdmin && $userCompanyKey === 'kmc_main');

// Optional quick launcher support (records active company in session then redirects cleanly)
if (!empty($_GET['launch'])) {
    $reqLaunch = (string)$_GET['launch'];
    $reqComp   = (string)($_GET['company'] ?? $userCompanyKey);
    if (isset($visibleCompanies[$reqComp])) {
        $_SESSION['kmc_active_company_key']  = $reqComp;
        $_SESSION['kmc_active_company_name'] = (string)($visibleCompanies[$reqComp]['name'] ?? $userCompanyName);
    }
    if (isset($portals[$reqLaunch])) {
        $_SESSION['fresh_login'] = true;
        header('Location: ' . $portals[$reqLaunch]['raw_url']);
        exit;
    }
}

// Determine active sidebar view: 'dashboard' | 'applications' | 'docs' | 'downloads' | 'reports' (L1 only)
$allowedViews = $isLevel1DevAdmin ? ['dashboard', 'applications', 'docs', 'downloads', 'reports'] : ['dashboard', 'applications', 'docs', 'downloads'];
$activeView = (string)($_GET['view'] ?? 'dashboard');
if (!in_array($activeView, $allowedViews, true)) {
    $activeView = 'dashboard';
}

// Level 1 Only: Portal Issue Reports (POST actions + list)
$portalIssueFlash = '';
$portalIssueReports = [];
if ($isLevel1DevAdmin) {
    try {
        $pdoIss = db();
        $pdoIss->exec("
            CREATE TABLE IF NOT EXISTS system_issue_reports (
                id INT AUTO_INCREMENT PRIMARY KEY,
                report_code VARCHAR(32) NOT NULL UNIQUE,
                app_name VARCHAR(120) NOT NULL,
                severity ENUM('Low','Medium','High','Critical') NOT NULL DEFAULT 'Medium',
                title VARCHAR(200) NOT NULL,
                description TEXT NOT NULL,
                status ENUM('Open','In Progress','Resolved','Closed') NOT NULL DEFAULT 'Open',
                reported_by_id INT NOT NULL,
                reported_by_name VARCHAR(140) NOT NULL,
                reported_by_email VARCHAR(160) NULL,
                attachment_path VARCHAR(255) NULL,
                resolution_notes VARCHAR(500) NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX idx_issue_app (app_name),
                INDEX idx_issue_status (status)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
        try {
            if (!$pdoIss->query("SHOW COLUMNS FROM `system_issue_reports` LIKE 'attachment_path'")->fetch()) {
                $pdoIss->exec("ALTER TABLE `system_issue_reports` ADD COLUMN `attachment_path` VARCHAR(255) NULL AFTER `reported_by_email`");
            }
        } catch (Throwable $eAltIss) {}

        if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_POST['portal_issue_action'])) {
            $iAct = (string)$_POST['portal_issue_action'];
            $activeView = 'reports';
            if ($iAct === 'submit_issue') {
                $appName  = trim((string)($_POST['app_name'] ?? ''));
                $severity = trim((string)($_POST['severity'] ?? 'Medium'));
                $title    = trim((string)($_POST['title'] ?? ''));
                $desc     = trim((string)($_POST['description'] ?? ''));
                $attRelPath = null;

                if (!empty($_FILES['screenshot']) && ($_FILES['screenshot']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
                    $tmpFile = $_FILES['screenshot']['tmp_name'];
                    $fSize   = (int)($_FILES['screenshot']['size'] ?? 0);
                    $imgInfo = @getimagesize($tmpFile);
                    $mime    = $imgInfo['mime'] ?? '';
                    if (class_exists('finfo')) {
                        $fm = (new finfo(FILEINFO_MIME_TYPE))->file($tmpFile);
                        if ($fm) $mime = $fm;
                    }
                    $extMap = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/jpg' => 'jpg', 'image/webp' => 'webp', 'image/gif' => 'gif'];
                    if ($imgInfo && isset($extMap[$mime]) && $fSize > 0 && $fSize <= 5 * 1024 * 1024) {
                        $upDir = __DIR__ . '/assets/issue_uploads';
                        if (!is_dir($upDir)) @mkdir($upDir, 0755, true);
                        $fname = 'issue-' . bin2hex(random_bytes(12)) . '.' . $extMap[$mime];
                        if (@move_uploaded_file($tmpFile, $upDir . '/' . $fname)) {
                            $attRelPath = 'assets/issue_uploads/' . $fname;
                        }
                    }
                }

                if ($appName !== '' && $title !== '' && $desc !== '') {
                    if (!in_array($severity, ['Low', 'Medium', 'High', 'Critical'], true)) $severity = 'Medium';
                    $nextSeq = (int)$pdoIss->query('SELECT COALESCE(MAX(id), 0) + 1 FROM system_issue_reports')->fetchColumn();
                    $repCode = 'ISS-' . date('Ym') . '-' . str_pad((string)$nextSeq, 3, '0', STR_PAD_LEFT);
                    $pdoIss->prepare('INSERT INTO system_issue_reports (report_code, app_name, severity, title, description, status, reported_by_id, reported_by_name, reported_by_email, attachment_path) VALUES (?, ?, ?, ?, ?, "Open", ?, ?, ?, ?)')
                        ->execute([$repCode, substr($appName, 0, 120), $severity, substr($title, 0, 200), $desc, (int)($u['id'] ?? 0), $displayName, (string)($u['email'] ?? ''), $attRelPath]);
                    $portalIssueFlash = "Issue Report {$repCode} submitted for {$appName}" . ($attRelPath ? ' (with screenshot attached).' : '.');
                }
            } elseif ($iAct === 'update_status') {
                $id = (int)($_POST['issue_id'] ?? 0);
                $st = trim((string)($_POST['status'] ?? 'Open'));
                if ($id > 0 && in_array($st, ['Open', 'In Progress', 'Resolved', 'Closed'], true)) {
                    $pdoIss->prepare('UPDATE system_issue_reports SET status = ? WHERE id = ?')->execute([$st, $id]);
                    $portalIssueFlash = "Issue status updated to {$st}.";
                }
            } elseif ($iAct === 'delete_issue') {
                $id = (int)($_POST['issue_id'] ?? 0);
                if ($id > 0) {
                    $pdoIss->prepare('DELETE FROM system_issue_reports WHERE id = ?')->execute([$id]);
                    $portalIssueFlash = 'Issue report deleted.';
                }
            }
        }
        $portalIssueReports = $pdoIss->query('SELECT * FROM system_issue_reports ORDER BY created_at DESC LIMIT 100')->fetchAll();
    } catch (Throwable $eIss) {}
}

// =========================================================================
// LIVE DASHBOARD METRICS, UPCOMING EVENTS & LEVEL 1 RECENT ACTIVITY / LOGINS
// =========================================================================
$myLastLogin         = '';
$activeUsersCount    = 0;
$activeEmployeesCount = 0;
$pendingLeaves       = 0;
$pendingOts          = 0;
$pendingProposals    = 0;
$upcomingEvents      = [];
$recentLogins        = [];
$recentActivities    = [];
$trafficDays         = [];
$trafficTotalLogins  = 0;
$trafficTotalActions = 0;
$trafficTodayLogins  = 0;
$trafficMaxBar       = 1;

try {
    $pdoDash = db();
    // Current user's last_login_at
    try {
        $stMe = $pdoDash->prepare('SELECT last_login_at FROM users WHERE id = ? LIMIT 1');
        $stMe->execute([$uidInt]);
        $myLastLogin = (string)($stMe->fetchColumn() ?: '');
    } catch (Throwable $e) {}

    try {
        $activeUsersCount = (int)$pdoDash->query('SELECT COUNT(*) FROM users WHERE is_active = 1')->fetchColumn();
    } catch (Throwable $e) {}

    try {
        $activeEmployeesCount = (int)$pdoDash->query("SELECT COUNT(*) FROM employees WHERE COALESCE(employment_status, 'Regular') NOT IN ('Resigned','Terminated','Inactive')")->fetchColumn();
    } catch (Throwable $e) {}

    try {
        if ($isAdmin || $isHr) {
            $pendingLeaves = (int)$pdoDash->query("SELECT COUNT(*) FROM leave_requests WHERE status = 'Pending'")->fetchColumn();
            $pendingOts    = (int)$pdoDash->query("SELECT COUNT(*) FROM overtime_requests WHERE status = 'Pending'")->fetchColumn();
        } else {
            $stPL = $pdoDash->prepare("SELECT COUNT(*) FROM leave_requests WHERE employee_id = ? AND status = 'Pending'");
            $stPL->execute([$empId]);
            $pendingLeaves = (int)$stPL->fetchColumn();
            $stPO = $pdoDash->prepare("SELECT COUNT(*) FROM overtime_requests WHERE employee_id = ? AND status = 'Pending'");
            $stPO->execute([$empId]);
            $pendingOts = (int)$stPO->fetchColumn();
        }
    } catch (Throwable $e) {}

    // Upcoming Holidays & Company Events (next 5)
    try {
        $stEv = $pdoDash->query("SELECT holiday_date, name, classification, time_note FROM company_holidays WHERE holiday_date >= CURDATE() ORDER BY holiday_date ASC LIMIT 5");
        $upcomingEvents = $stEv ? $stEv->fetchAll(PDO::FETCH_ASSOC) : [];
    } catch (Throwable $e) {}

    // Level 1 Developer Admin Only: Recent User Logins, Recent System Activity & 30-Day User Traffic Trend
    if ($isLevel1DevAdmin) {
        try {
            $stLogins = $pdoDash->query("
                SELECT u.id, u.email, u.role, u.last_login_at, COALESCE(e.full_name, u.email) AS full_name, COALESCE(e.department, 'Administration') AS department
                FROM users u
                LEFT JOIN employees e ON e.user_id = u.id
                WHERE u.last_login_at IS NOT NULL
                ORDER BY u.last_login_at DESC
                LIMIT 5
            ");
            $recentLogins = $stLogins ? $stLogins->fetchAll(PDO::FETCH_ASSOC) : [];
        } catch (Throwable $e) {}

        try {
            $stAct = $pdoDash->query("
                SELECT a.action, a.target_type, a.target_id, a.details, a.ip_address, a.created_at,
                       COALESCE(e.full_name, u.email, CONCAT('User #', a.actor_id)) AS actor_name
                FROM activity_logs a
                LEFT JOIN users u ON u.id = a.actor_id
                LEFT JOIN employees e ON e.user_id = u.id
                ORDER BY a.created_at DESC
                LIMIT 6
            ");
            $recentActivities = $stAct ? $stAct->fetchAll(PDO::FETCH_ASSOC) : [];
        } catch (Throwable $e) {}

        // 30-Day Live User Traffic Dataset (supports instant client-side Range / System / Metric filters)
        $dayMap = [];
        for ($i = 29; $i >= 0; $i--) {
            $dKey = date('Y-m-d', strtotime("-{$i} days"));
            $dayMap[$dKey] = [
                'date'         => $dKey,
                'label'        => date('M d', strtotime($dKey)),
                'weekday'      => date('D', strtotime($dKey)),
                'eco_logins'   => 0,
                'eco_actions'  => 0,
                'tire_logins'  => 0,
                'tire_actions' => 0,
                'logins'       => 0,
                'actions'      => 0,
            ];
        }
        try {
            $stTr = $pdoDash->query("
                SELECT DATE(created_at) AS d,
                       SUM(CASE WHEN LOWER(action) LIKE '%login%' THEN 1 ELSE 0 END) AS logins,
                       COUNT(*) AS actions
                FROM activity_logs
                WHERE created_at >= DATE_SUB(CURDATE(), INTERVAL 29 DAY)
                GROUP BY DATE(created_at)
            ");
            if ($stTr) {
                foreach ($stTr->fetchAll(PDO::FETCH_ASSOC) as $tr) {
                    $dk = (string)($tr['d'] ?? '');
                    if (isset($dayMap[$dk])) {
                        $dayMap[$dk]['eco_logins']  += (int)$tr['logins'];
                        $dayMap[$dk]['eco_actions'] += (int)$tr['actions'];
                        $dayMap[$dk]['logins']      += (int)$tr['logins'];
                        $dayMap[$dk]['actions']     += (int)$tr['actions'];
                    }
                }
            }
        } catch (Throwable $e) {}

        // Merge Tire Inventory audit_logs traffic if reachable
        try {
            $hostLow = strtolower($_SERVER['HTTP_HOST'] ?? 'localhost');
            $isLoc = in_array($hostLow, ['localhost', '127.0.0.1', '::1'], true) || strpos($hostLow, 'localhost:') === 0;
            $tDb   = $isLoc ? 'tax_accounting_inventory' : (getenv('DB_NAME') ?: 'u893272946_KMC_DB_Tire');
            $tUser = $isLoc ? 'root' : (getenv('DB_USER') ?: 'u893272946_KMC_Tire');
            $tPass = $isLoc ? '' : (getenv('DB_PASS') ?: 'Concrete.Pancake2026!');
            $tPdo  = new PDO("mysql:host=127.0.0.1;dbname={$tDb};charset=utf8mb4", $tUser, $tPass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $stTTr = $tPdo->query("
                SELECT DATE(created_at) AS d,
                       SUM(CASE WHEN LOWER(action) LIKE '%logged in%' THEN 1 ELSE 0 END) AS logins,
                       COUNT(*) AS actions
                FROM audit_logs
                WHERE created_at >= DATE_SUB(CURDATE(), INTERVAL 29 DAY)
                GROUP BY DATE(created_at)
            ");
            if ($stTTr) {
                foreach ($stTTr->fetchAll(PDO::FETCH_ASSOC) as $tr) {
                    $dk = (string)($tr['d'] ?? '');
                    if (isset($dayMap[$dk])) {
                        $dayMap[$dk]['tire_logins']  += (int)$tr['logins'];
                        $dayMap[$dk]['tire_actions'] += (int)$tr['actions'];
                        $dayMap[$dk]['logins']       += (int)$tr['logins'];
                        $dayMap[$dk]['actions']      += (int)$tr['actions'];
                    }
                }
            }
        } catch (Throwable $e) {}

        $trafficDays = array_values($dayMap);
        $todayKey = date('Y-m-d');
        foreach (array_slice($trafficDays, -7) as $td) {
            $trafficTotalLogins  += (int)$td['logins'];
            $trafficTotalActions += (int)$td['actions'];
            if ($td['date'] === $todayKey) {
                $trafficTodayLogins = (int)$td['logins'];
            }
            if ((int)$td['actions'] > $trafficMaxBar) {
                $trafficMaxBar = (int)$td['actions'];
            }
        }
    }
} catch (Throwable $e) {}

// Marketing Proposals Pending Approval (from shared JSON store)
try {
    $mktFile = dirname(__DIR__) . '/shared/marketing_module_store.json';
    if (is_file($mktFile)) {
        $mktJson = json_decode((string)file_get_contents($mktFile), true);
        if (is_array($mktJson['proposals'] ?? null)) {
            foreach ($mktJson['proposals'] as $pr) {
                if (($pr['status'] ?? '') === 'For Approval') {
                    $pendingProposals++;
                }
            }
        }
    }
} catch (Throwable $e) {}

// Per-App Documentation & How-To Guides Catalog
$appGuides = [
    'hris' => [
        'key'      => 'hris',
        'title'    => 'HRIS — Human Resource Information System',
        'audience' => 'All Employees, HR (Level 2), Admin (Level 1)',
        'summary'  => 'Centralized 201 employee profiles, Daily Time Record (DTR) clock-in/out, leave & overtime filing, client visits, and company holiday calendar.',
        'steps'    => [
            'Log in via the KMC Portal and open HRIS to view your personal dashboard, DTR status, and upcoming holidays.',
            'Use My DTR / Attendance to Time In & Time Out (Manila time), or file Leave / Overtime requests under My Requests.',
            'HR & Level 1 Admins approve pending Leave/OT requests, manage 201 employee records, and add/edit Upcoming Holidays & Events directly on the Calendar.',
            'Use Access Control (L1) to create accounts, reset passwords, or toggle per-company app permissions.',
        ],
        'doc_file' => '../docs/KMC_HRIS_User_Guide_and_QA_Report_v2_Updated.docx',
        'doc_label'=> 'Download HRIS User Guide (v2 .docx)',
        'open_url' => 'portal_select.php?launch=hris&company=' . urlencode($userCompanyKey),
    ],
    'payroll' => [
        'key'      => 'payroll',
        'title'    => 'Enterprise Payroll System',
        'audience' => 'HR / Payroll Officer (Level 2) & Level 1 Admin',
        'summary'  => 'Semi-monthly payroll computation, HRIS DTR sync, statutory deductions (SSS, PhilHealth, Pag-IBIG, BIR TRAIN), printable payslips, and BIR 1601-C / eFPS / .DAT exports.',
        'steps'    => [
            'Configure Employee Compensation (Monthly Basic, Allowances, Bank Details) and Statutory Company/Signatory Settings.',
            'Create or select a semi-monthly Payroll Run and click Sync from HRIS DTR to pull actual worked days, tardiness, and approved overtime.',
            'Review computed Gross Pay, SSS/PhilHealth/Pag-IBIG/Withholding Tax, and Net Pay, then Finalize/Approve the run.',
            'Print individual Employee Payslips, export Bank Disbursement CSV, or generate BIR Form 1601-C & Alphalist .DAT files (actual monthly totals).',
        ],
        'doc_file' => '../docs/KMC_Payroll_User_Guide_and_QA_Report_v2_Updated.docx',
        'doc_label'=> 'Download Payroll User Guide (v2 .docx)',
        'open_url' => 'portal_select.php?launch=payroll&company=' . urlencode($userCompanyKey),
    ],
    'crm' => [
        'key'      => 'crm',
        'title'    => 'Marketing & Proposal Pipeline',
        'audience' => 'Marketing Specialists (Level 3A) & Level 1 Admin',
        'summary'  => 'Client inquiry intake, automated specialist routing, Master PF proposal generator, Owner approval gate, SMTP dispatch, and Operations Turnover.',
        'steps'    => [
            'Encode new prospects in Client Inquiries (with duplicate TIN/company check, lead qualification, and COR upload).',
            'Generate a proposal in Create Proposal using the Master PF Price List (or pick an existing ref to auto-prefill & revise).',
            'Level 1 Admin reviews proposals in Approval Center with optional remarks and clicks Approve, Revise, or Reject.',
            'Once approved, Email Client (with direct contract PDF link), log Follow-ups, and Endorse Engaged clients to Operations Turnover with signed Conforme.',
            'Level 1 Admin can edit Firm Name, Address, Bank Details, Terms, and Signatories anytime under Master PF -> Company Branding Settings.',
        ],
        'doc_file' => '../docs/KMC_Marketing_User_Guide_and_QA_Report_v2_Updated.docx',
        'doc_label'=> 'Download Marketing User Guide (v2 .docx)',
        'open_url' => 'portal_select.php?launch=crm&company=' . urlencode($userCompanyKey),
    ],
    'inventory' => [
        'key'      => 'inventory',
        'title'    => 'Tire Inventory Management System',
        'audience' => 'Branch Staff (Sun Maru / Marpe / CMR8), Company_Admin & Super_Admin',
        'summary'  => 'Multi-company, multi-branch tire stock ledger (Sun Maru, Marpe, CMR8), stock-in/out movements, inter-branch transfers, stock adjustments, audit-verified PDF reports, and role-based Branding & Settings.',
        'steps'    => [
            'Open Tire Inventory under your assigned company workspace (Sun Maru Enterprise or Marpe Logistics Corp) and sign in with your branch or admin account.',
            'Monitor real-time stock balances on the Dashboard (strictly scoped to your assigned company/branch for Staff, or filterable across all 7 branches for Admins).',
            'Record incoming deliveries (Stock In with PO & photo) and sales/issuances (Stock Out), dispatch/receive Inter-Branch Transfers, and submit Stock Adjustments for Admin approval.',
            'Generate CSV or Audit-Verified PDF balance reports under Balances & Reports; Admins can configure firm headers, report signatories, and reorder thresholds under Branding & Settings.',
        ],
        'doc_file' => '../docs/KMC_Tire_Inventory_User_Guide_and_QA_Report.docx',
        'doc_label'=> 'Download Tire Inventory User Guide (.docx)',
        'open_url' => 'portal_select.php?launch=inventory&company=marpe_logistics',
    ],
    'demo_inventory' => [
        'key'      => 'demo_inventory',
        'title'    => 'Demo Inventory (Client Presentation)',
        'audience' => 'Sales / Demo Presenters & Level 1 Admin',
        'summary'  => 'Standalone generic multi-branch inventory sandbox designed for live client demonstrations without affecting production company data.',
        'steps'    => [
            'Launch Demo Inventory from the Demo Company (Client Presentation) section on the Applications tab.',
            'Walk prospective clients through product catalog management, stock-in/out workflows, branch transfers, and dashboard KPIs.',
            'All demo transactions are isolated in the separate kmc_demo_inventory database so production records stay untouched.',
        ],
        'doc_file' => '../docs/KMC_Ecosystem_Overall_User_Guide_and_QA_Report.docx',
        'doc_label'=> 'Download Ecosystem User Guide (.docx)',
        'open_url' => 'portal_select.php?launch=demo_inventory&company=demo_company',
    ],
];

$appSvgIcons = [
    'operations'     => '<svg viewBox="0 0 24 24"><path d="M19 3H5c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h14c1.1 0 2-.9 2-2V5c0-1.1-.9-2-2-2zm-8 14H7v-2h4v2zm0-4H7v-2h4v2zm0-4H7V7h4v2zm6 8h-4v-6h4v6zm0-8h-4V7h4v2z"/></svg>',
    'billing'        => '<svg viewBox="0 0 24 24"><path d="M19.5 3.5L18 2l-1.5 1.5L15 2l-1.5 1.5L12 2l-1.5 1.5L9 2 7.5 3.5 6 2v14H3v3c0 1.66 1.34 3 3 3h12c1.66 0 3-1.34 3-3V2l-1.5 1.5zM15 20H6c-.55 0-1-.45-1-1v-1h10v2zm4-1c0 .55-.45 1-1 1s-1-.45-1-1v-3H8V5h11v14z"/><path d="M9 7h6v2H9zm0 3h6v2H9z"/></svg>',
    'hris'           => '<svg viewBox="0 0 24 24"><path d="M16 11c1.66 0 2.99-1.34 2.99-3S17.66 5 16 5c-1.66 0-3 1.34-3 3s1.34 3 3 3zm-8 0c1.66 0 2.99-1.34 2.99-3S9.66 5 8 5C6.34 5 5 6.34 5 8s1.34 3 3 3zm0 2c-2.33 0-7 1.17-7 3.5V19h14v-2.5c0-2.33-4.67-3.5-7-3.5zm8 0c-.29 0-.62.02-.97.05 1.16.84 1.97 1.97 1.97 3.45V19h6v-2.5c0-2.33-4.67-3.5-7-3.5z"/></svg>',
    'payroll'        => '<svg viewBox="0 0 24 24"><path d="M21 7H3c-1.1 0-2 .9-2 2v8c0 1.1.9 2 2 2h18c1.1 0 2-.9 2-2V9c0-1.1-.9-2-2-2zm-9 8c-1.66 0-3-1.34-3-3s1.34-3 3-3 3 1.34 3 3-1.34 3-3 3zM5 4h14v2H5V4z"/></svg>',
    'crm'            => '<svg viewBox="0 0 24 24"><path d="M3.5 18.49l6-6.01 4 4L22 6.92l-1.41-1.41-7.09 7.97-4-4L2 16.99z"/><path d="M19 3H5c-1.1 0-2 .9-2 2v2h2V5h14v14H5v-2H3v2c0 1.1.9 2 2 2h14c1.1 0 2-.9 2-2V5c0-1.1-.9-2-2-2z" opacity="0.35"/></svg>',
    'inventory'      => '<svg viewBox="0 0 24 24"><path d="M20 8h-3V4H3c-1.1 0-2 .9-2 2v11h2c0 1.66 1.34 3 3 3s3-1.34 3-3h6c0 1.66 1.34 3 3 3s3-1.34 3-3h2v-5l-3-4zM6 18.5c-.83 0-1.5-.67-1.5-1.5s.67-1.5 1.5-1.5 1.5.67 1.5 1.5-.67 1.5-1.5 1.5zm13.5-9l1.96 2.5H17V9.5h2.5zm-1.5 9c-.83 0-1.5-.67-1.5-1.5s.67-1.5 1.5-1.5 1.5.67 1.5 1.5-.67 1.5-1.5 1.5z"/></svg>',
    'demo_inventory' => '<svg viewBox="0 0 24 24"><path d="M21 16.5c0 .38-.21.71-.53.88l-7.9 4.44c-.16.12-.36.18-.57.18s-.41-.06-.57-.18l-7.9-4.44A.991.991 0 013 16.5v-9c0-.38.21-.71.53-.88l7.9-4.44c.16-.12.36-.18.57-.18s.41.06.57.18l7.9 4.44c.32.17.53.5.53.88v9zM12 4.15L6.04 7.5 12 10.85l5.96-3.35L12 4.15z"/></svg>',
];

// Filter How-To Guides strictly to apps this user has access to
$visibleGuides = [];
foreach ($appGuides as $gKey => $gDef) {
    if ($isAdmin || isset($portals[$gKey])) {
        $visibleGuides[$gKey] = $gDef;
    }
}

// Per-App Download & Install Catalog (Android APK, Windows Desktop EXE, iOS) — strictly filtered by user access!
$appDownloadsCatalog = [
    'inventory' => [
        'key'       => 'inventory',
        'title'     => 'Tire Inventory App',
        'subtitle'  => 'Sun Maru • Marpe • CMR8 Multi-Branch Inventory',
        'android'   => [
            'label' => 'Download Android (.apk)',
            'url'   => '../../Inventory%20System/Tire_Inventory/KMC_Inventory_System.apk',
            'is_dl' => true,
            'steps' => [
                'Tap "Download Android (.apk)" to save KMC_Inventory_System.apk on your Android phone or tablet.',
                'Open the downloaded APK file. If prompted, allow "Install unknown apps" for your browser.',
                'Open the installed app and sign in with your Tire Inventory account (supports Fingerprint / Face Unlock).',
            ],
        ],
        'desktop'   => [
            'label' => 'Download Desktop (.exe)',
            'url'   => '../../KMC%20Website/downloads/desktop_app/KM_Castillo_Tire_Inventory.exe',
            'is_dl' => true,
            'steps' => [
                'Click "Download Desktop (.exe)" to save KM_Castillo_Tire_Inventory.exe on your Windows PC.',
                'Double-click the file to launch the standalone Desktop App (if Windows SmartScreen prompts, click More info -> Run anyway).',
                'Pin the app to your Windows Taskbar or Desktop for 1-click access.',
            ],
        ],
        'ios'       => [
            'label' => 'Install on iPhone / iPad (iOS)',
            'url'   => '../../Inventory%20System/Tire_Inventory/apple_installer.php',
            'is_dl' => false,
            'steps' => [
                'Open the iOS Installer link in Safari on your iPhone or iPad.',
                'Tap the Share icon (square with upward arrow) at the bottom of Safari, then tap "Add to Home Screen".',
                'Tap "Add" — the Tire Inventory icon now appears like a native app on your iOS Home Screen.',
            ],
        ],
    ],
    'demo_inventory' => [
        'key'       => 'demo_inventory',
        'title'     => 'Demo Inventory App',
        'subtitle'  => 'Client Presentation Sandbox',
        'android'   => [
            'label' => 'Download Demo Android (.apk)',
            'url'   => '../../Inventory%20System/Demo_Inventory/KMC_Inventory_System.apk',
            'is_dl' => true,
            'steps' => [
                'Download KMC_Inventory_System.apk and allow installation from your browser if prompted.',
                'Launch the app and sign in using your Demo Inventory credentials.',
            ],
        ],
        'desktop'   => [
            'label' => 'Open Web App (Install via Chrome / Edge)',
            'url'   => 'portal_select.php?launch=demo_inventory&company=demo_company',
            'is_dl' => false,
            'steps' => [
                'Open Demo Inventory in Google Chrome or Microsoft Edge on Windows/Mac.',
                'Click the Install / App icon in the address bar (or Menu -> Save and share -> Install page as app).',
            ],
        ],
        'ios'       => [
            'label' => 'Install on iPhone / iPad (iOS)',
            'url'   => '../../Inventory%20System/Demo_Inventory/apple_installer.php',
            'is_dl' => false,
            'steps' => [
                'Open the iOS Installer link in Safari on iPhone or iPad.',
                'Tap Share -> "Add to Home Screen" -> "Add" to install the Demo Inventory icon.',
            ],
        ],
    ],
    'hris' => [
        'key'       => 'hris',
        'title'     => 'KM Castillo Eco System',
        'subtitle'  => 'HRIS Portal, DTR, Leave/OT & Permanent Biometric Login',
        'android'   => [
            'label' => 'Download Android (.apk)',
            'url'   => 'KMC_HRIS_Portal.apk',
            'is_dl' => true,
            'steps' => [
                'Tap "Download Android (.apk)" to save KMC_HRIS_Portal.apk on your Android phone or tablet.',
                'Open the downloaded APK file. If prompted, allow "Install unknown apps" for your browser.',
                'Open "KM Castillo Eco System", check "Enable Permanent Biometric Login", and sign in once — your Fingerprint / Face Unlock never expires.',
            ],
        ],
        'desktop'   => [
            'label' => 'Open HRIS (Install Desktop Shortcut)',
            'url'   => 'index.php',
            'is_dl' => false,
            'steps' => [
                'Open HRIS in Google Chrome or Microsoft Edge on Windows/Mac.',
                'Open browser Menu -> "Cast, save, and share" -> "Create shortcut..." (check "Open as window") -> Create.',
            ],
        ],
        'ios'       => [
            'label' => 'Install on iPhone / iPad (iOS)',
            'url'   => 'apple_installer.php',
            'is_dl' => false,
            'steps' => [
                'Open the iOS Installer link in Safari on your iPhone or iPad.',
                'Tap the Share icon (square with upward arrow) at the bottom of Safari, then tap "Add to Home Screen".',
                'Tap "Add" — the KM Castillo Eco System icon now opens full-screen like a native iOS app with permanent Face ID / Touch ID login.',
            ],
        ],
    ],
    'payroll' => [
        'key'       => 'payroll',
        'title'     => 'Enterprise Payroll App',
        'subtitle'  => 'Payroll Runs, Payslips & BIR 1601-C',
        'android'   => [
            'label' => 'Open Payroll (Android Web App)',
            'url'   => '../KMC_Payroll/index.php',
            'is_dl' => false,
            'steps' => [
                'Open Payroll in Chrome on Android -> tap 3-dot menu -> "Add to Home screen".',
            ],
        ],
        'desktop'   => [
            'label' => 'Open Payroll (Desktop App Shortcut)',
            'url'   => '../KMC_Payroll/index.php',
            'is_dl' => false,
            'steps' => [
                'Open Payroll in Chrome or Edge -> Menu -> Save and share -> Create shortcut (Open as window).',
            ],
        ],
        'ios'       => [
            'label' => 'Open Payroll in Safari (iOS)',
            'url'   => '../KMC_Payroll/index.php',
            'is_dl' => false,
            'steps' => [
                'Open Payroll in Safari on iPhone/iPad -> tap Share -> "Add to Home Screen".',
            ],
        ],
    ],
    'crm' => [
        'key'       => 'crm',
        'title'     => 'Marketing & Proposal Pipeline App',
        'subtitle'  => 'Inquiries, Proposals & Operations Turnover',
        'android'   => [
            'label' => 'Open Marketing (Android Web App)',
            'url'   => '../CRM_and_Proposal_Pipeline/index.php',
            'is_dl' => false,
            'steps' => [
                'Open Marketing in Chrome on Android -> tap 3-dot menu -> "Add to Home screen".',
            ],
        ],
        'desktop'   => [
            'label' => 'Open Marketing (Desktop App Shortcut)',
            'url'   => '../CRM_and_Proposal_Pipeline/index.php',
            'is_dl' => false,
            'steps' => [
                'Open Marketing in Chrome or Edge -> Menu -> Save and share -> Create shortcut (Open as window).',
            ],
        ],
        'ios'       => [
            'label' => 'Open Marketing in Safari (iOS)',
            'url'   => '../CRM_and_Proposal_Pipeline/index.php',
            'is_dl' => false,
            'steps' => [
                'Open Marketing in Safari on iPhone/iPad -> tap Share -> "Add to Home Screen".',
            ],
        ],
    ],
];

$visibleDownloads = [];
foreach ($appDownloadsCatalog as $dKey => $dDef) {
    if ($isAdmin || isset($portals[$dKey])) {
        $visibleDownloads[$dKey] = $dDef;
    }
}

// Assigned company's apps for Dashboard Quick Launch strip
$primarySection = $companySections[0] ?? null;
foreach ($companySections as $csRow) {
    if (!empty($csRow['is_primary'])) {
        $primarySection = $csRow;
        break;
    }
}
?><!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1, user-scalable=no, viewport-fit=cover">
  <meta name="apple-mobile-web-app-capable" content="yes">
  <meta name="mobile-web-app-capable" content="yes">
  <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
  <meta name="apple-mobile-web-app-title" content="KM Castillo Eco System">
  <meta name="theme-color" content="#0B132B">
  <link rel="manifest" href="manifest.json">
  <link rel="apple-touch-icon" sizes="192x192" href="assets/images/hris_app_icon.png">
  <link rel="icon" type="image/png" href="assets/images/hris_app_icon.png">
  <title>KM Castillo Eco System — Portal Selector</title>
  <script>
    if (window.KmcAndroidBio || window.navigator.standalone === true || (window.matchMedia && window.matchMedia('(display-mode: standalone)').matches)) {
      document.cookie = 'kmc_eco_app_mode=1; path=/; max-age=31536000; SameSite=Lax';
    }
  </script>
  <style>
    @media all and (display-mode: standalone) {
      body { padding-top: env(safe-area-inset-top); -webkit-tap-highlight-color: transparent; overscroll-behavior-y: none; }
    }
    *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
    body {
      font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
      background: #f4f6fa;
      color: #1e293b;
      -webkit-font-smoothing: antialiased;
      min-height: 100vh;
      display: flex;
      overflow-x: clip;
    }

    /* Unified KMC Ecosystem Sidebar (Sticky full-viewport so Sign Out is always visible) */
    .eco-sidebar {
      width: 255px;
      height: 100vh;
      position: sticky;
      top: 0;
      align-self: flex-start;
      overflow-y: auto;
      background: #0B132B;
      color: #E2E8F0;
      display: flex;
      flex-direction: column;
      flex-shrink: 0;
      padding: 18px 14px 14px;
      border-right: 1px solid rgba(255, 255, 255, 0.08);
      box-shadow: 2px 0 16px rgba(0, 0, 0, 0.18);
      z-index: 999;
      transition: transform 0.25s ease;
    }
    .eco-brand {
      display: flex;
      align-items: center;
      gap: 11px;
      padding: 6px 6px 16px;
      border-bottom: 1px solid rgba(255, 255, 255, 0.08);
      margin-bottom: 14px;
      text-decoration: none;
    }
    .eco-brand img {
      height: 42px;
      width: auto;
      object-fit: contain;
      flex-shrink: 0;
    }
    .eco-brand-title {
      font-size: 14px;
      font-weight: 800;
      color: #ffffff;
      letter-spacing: 0.4px;
      line-height: 1.15;
    }
    .eco-brand-mod {
      display: block;
      font-size: 11px;
      font-weight: 800;
      letter-spacing: 0.6px;
      color: #F59E0B;
      text-transform: uppercase;
      margin-top: 2px;
    }
    .eco-brand-sub {
      display: block;
      font-size: 10px;
      font-weight: 500;
      color: #94a3b8;
      margin-top: 1px;
    }
    .eco-nav {
      display: flex;
      flex-direction: column;
      gap: 4px;
      flex: 1;
    }
    .eco-nav a {
      display: flex;
      align-items: center;
      gap: 12px;
      padding: 11px 14px;
      color: #cbd5e1;
      text-decoration: none;
      font-size: 13.5px;
      font-weight: 600;
      border-radius: 10px;
      transition: background 0.15s ease, color 0.15s ease;
    }
    .eco-nav a:hover {
      background: rgba(255, 255, 255, 0.06);
      color: #ffffff;
    }
    .eco-nav a.active {
      background: #1D4ED8;
      color: #ffffff;
      font-weight: 700;
      box-shadow: 0 4px 14px rgba(29, 78, 216, 0.4);
    }
    .eco-nav svg {
      width: 18px;
      height: 18px;
      fill: none;
      stroke: currentColor;
      stroke-width: 1.85;
      stroke-linecap: round;
      stroke-linejoin: round;
      flex-shrink: 0;
    }
    .eco-nav-chev {
      margin-left: auto;
      width: 15px !important;
      height: 15px !important;
      opacity: 0.55;
      transition: transform 0.2s ease, opacity 0.2s ease;
    }
    .eco-nav a.active .eco-nav-chev {
      opacity: 1;
    }
    .eco-settings-toggle.open .eco-nav-chev {
      transform: rotate(90deg);
      opacity: 1;
    }
    .eco-settings-sub {
      display: none;
      flex-direction: column;
      gap: 2px;
      margin: 2px 0 6px 14px;
      padding-left: 12px;
      border-left: 1px solid rgba(255, 255, 255, 0.12);
    }
    .eco-settings-sub.open {
      display: flex;
    }
    .eco-settings-sub a {
      padding: 8px 10px;
      font-size: 12.5px;
      font-weight: 500;
      color: #94a3b8;
    }
    .eco-settings-sub a:hover,
    .eco-settings-sub a.active {
      color: #ffffff;
    }
    .side-bottom {
      margin-top: auto;
      padding-top: 14px;
      border-top: 1px solid rgba(255, 255, 255, 0.08);
      display: flex;
      flex-direction: column;
      gap: 10px;
    }
    .user-mini {
      display: flex;
      align-items: center;
      gap: 10px;
      background: rgba(255, 255, 255, 0.05);
      border: 1px solid rgba(255, 255, 255, 0.09);
      border-radius: 10px;
      padding: 10px;
    }
    .user-mini .avatar {
      width: 38px;
      height: 38px;
      border-radius: 50%;
      background: #1D4ED8;
      color: #fff;
      font-weight: 800;
      font-size: 14px;
      display: grid;
      place-items: center;
      flex-shrink: 0;
      overflow: hidden;
    }
    .user-mini b {
      font-size: 12.5px;
      color: #fff;
      display: block;
      white-space: nowrap;
      overflow: hidden;
      text-overflow: ellipsis;
    }
    .user-mini small {
      display: block;
      font-size: 10.5px;
      color: #94a3b8;
      white-space: nowrap;
      overflow: hidden;
      text-overflow: ellipsis;
    }
    .side-bottom .logout {
      display: flex;
      align-items: center;
      justify-content: center;
      gap: 8px;
      padding: 9px 12px;
      border-radius: 8px;
      background: rgba(239, 68, 68, 0.14);
      border: 1px solid rgba(239, 68, 68, 0.3);
      color: #fca5a5;
      font-size: 12.5px;
      font-weight: 700;
      text-decoration: none;
      transition: background 0.15s ease;
    }
    .side-bottom .logout:hover {
      background: rgba(239, 68, 68, 0.24);
      color: #fff;
    }
    .eco-mobile-btn {
      display: none;
      align-items: center;
      justify-content: center;
      width: 38px;
      height: 38px;
      border-radius: 8px;
      border: 1px solid #cbd5e1;
      background: #fff;
      color: #0f172a;
      font-size: 19px;
      font-weight: 800;
      cursor: pointer;
    }
    .eco-backdrop {
      display: none;
      position: fixed;
      inset: 0;
      background: rgba(15, 23, 42, 0.55);
      z-index: 998;
    }
    .eco-backdrop.open { display: block; }

    /* Main Column */
    .eco-main {
      flex: 1;
      display: flex;
      flex-direction: column;
      min-width: 0;
    }

    /* Top White Header */
    .eco-topbar {
      height: 64px;
      background: #ffffff;
      border-bottom: 1px solid #e2e8f0;
      padding: 0 32px;
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 16px;
    }
    .eco-topbar-title {
      font-size: 18px;
      font-weight: 600;
      color: #1e293b;
    }
    .eco-user-box {
      display: flex;
      align-items: center;
      gap: 10px;
      font-size: 14px;
      color: #1e293b;
      font-weight: 500;
    }
    .eco-user-avatar {
      width: 34px;
      height: 34px;
      border-radius: 50%;
      background: #dbeafe;
      color: #1d4ed8;
      font-weight: 800;
      font-size: 14px;
      display: grid;
      place-items: center;
      overflow: hidden;
      border: 2px solid #e2e8f0;
      flex-shrink: 0;
    }
    .eco-user-avatar img {
      width: 100%;
      height: 100%;
      object-fit: cover;
    }

    /* Hero Workspace Canvas */
    .eco-canvas {
      flex: 1;
      padding: 22px 26px 34px;
      background: #f4f6fa;
      display: flex;
      flex-direction: column;
    }
    .eco-welcome {
      margin-bottom: 14px;
      display: flex;
      justify-content: space-between;
      align-items: center;
      flex-wrap: wrap;
      gap: 12px;
    }
    .eco-welcome h1 {
      font-size: 21px;
      font-weight: 800;
      color: #0f172a;
      letter-spacing: -0.02em;
      margin-bottom: 2px;
    }
    .eco-welcome p {
      font-size: 13px;
      color: #64748b;
      font-weight: 500;
    }

    /* Company Filter Pill Bar (Shown when multiple companies are available) */
    .company-filter-bar {
      display: flex;
      flex-wrap: wrap;
      gap: 7px;
      margin-bottom: 16px;
    }
    .company-pill {
      display: inline-flex;
      align-items: center;
      gap: 6px;
      padding: 6px 12px;
      border-radius: 999px;
      border: 1px solid #cbd5e1;
      background: #ffffff;
      color: #334155;
      font-size: 12px;
      font-weight: 700;
      cursor: pointer;
      transition: all 0.15s ease;
    }
    .company-pill:hover {
      border-color: #2563eb;
      color: #1d4ed8;
    }
    .company-pill.active {
      background: #0B132B;
      border-color: #0B132B;
      color: #ffffff;
      box-shadow: 0 3px 10px rgba(11, 19, 43, 0.18);
    }
    .company-pill .pill-cnt {
      font-size: 10px;
      font-weight: 800;
      padding: 1px 6px;
      border-radius: 999px;
      background: rgba(148, 163, 184, 0.2);
    }
    .company-pill.active .pill-cnt {
      background: rgba(255, 255, 255, 0.18);
      color: #fde047;
    }

    /* Per-Company Separated Workspace Container (Compact SaaS Launcher Style) */
    .company-sections-wrap {
      display: flex;
      flex-direction: column;
      gap: 16px;
    }
    .company-section {
      background: #ffffff;
      border: 1px solid #e2e8f0;
      border-left: 4px solid var(--co-accent, #1D4ED8);
      border-radius: 12px;
      padding: 15px 18px 18px;
      box-shadow: 0 2px 10px rgba(15, 23, 42, 0.04);
    }
    .company-section-head {
      display: flex;
      justify-content: space-between;
      align-items: center;
      flex-wrap: wrap;
      gap: 10px;
      padding-bottom: 11px;
      margin-bottom: 14px;
      border-bottom: 1px solid #f1f5f9;
    }
    .company-head-left {
      display: flex;
      align-items: center;
      gap: 10px;
    }
    .company-badge-icon {
      width: 34px;
      height: 34px;
      border-radius: 9px;
      background: var(--co-accent, #1D4ED8);
      color: #ffffff;
      font-weight: 800;
      font-size: 12.5px;
      display: grid;
      place-items: center;
      flex-shrink: 0;
      letter-spacing: 0.4px;
    }
    .company-section-title {
      font-size: 15px;
      font-weight: 800;
      color: #0f172a;
      line-height: 1.2;
    }
    .company-section-meta {
      display: flex;
      align-items: center;
      gap: 6px;
      margin-top: 3px;
      flex-wrap: wrap;
    }
    .co-code-chip {
      font-size: 10px;
      font-weight: 800;
      padding: 1px 7px;
      border-radius: 5px;
      background: #f1f5f9;
      color: #475569;
      border: 1px solid #e2e8f0;
      letter-spacing: 0.3px;
    }
    .co-app-count {
      font-size: 10.5px;
      font-weight: 700;
      color: #0f766e;
      background: #f0fdfa;
      border: 1px solid #99f6e4;
      padding: 1px 8px;
      border-radius: 999px;
    }
    .co-primary-chip {
      font-size: 10px;
      font-weight: 800;
      color: #1d4ed8;
      background: #eff6ff;
      border: 1px solid #bfdbfe;
      padding: 1px 7px;
      border-radius: 999px;
    }
    .co-manage-link {
      display: inline-flex;
      align-items: center;
      gap: 5px;
      padding: 6px 11px;
      border-radius: 7px;
      border: 1px solid #cbd5e1;
      background: #f8fafc;
      color: #334155;
      font-size: 11.5px;
      font-weight: 700;
      text-decoration: none;
      transition: all 0.15s ease;
    }
    .co-manage-link:hover {
      background: #0B132B;
      color: #ffffff;
      border-color: #0B132B;
    }
    .company-empty-apps {
      padding: 14px;
      border-radius: 9px;
      background: #f8fafc;
      border: 1px dashed #cbd5e1;
      color: #64748b;
      font-size: 12.5px;
      font-weight: 600;
    }

    /* Compact Enterprise App Launcher Grid */
    .portal-grid {
      display: grid;
      grid-template-columns: repeat(auto-fill, minmax(235px, 270px));
      gap: 14px;
      align-items: stretch;
      max-width: 100%;
    }
    .portal-card {
      background: #ffffff;
      border: 1px solid #e2e8f0;
      border-radius: 12px;
      padding: 14px 16px;
      display: flex;
      flex-direction: column;
      justify-content: space-between;
      gap: 12px;
      text-decoration: none;
      color: #0f172a;
      box-shadow: 0 2px 6px rgba(15, 23, 42, 0.04);
      transition: transform 0.16s ease, box-shadow 0.16s ease, border-color 0.16s ease;
    }
    .portal-card:hover {
      transform: translateY(-2px);
      border-color: #93c5fd;
      box-shadow: 0 10px 22px rgba(15, 23, 42, 0.09);
    }
    .portal-card-top {
      display: flex;
      align-items: center;
      gap: 13px;
    }
    .app-icon-tile {
      width: 48px;
      height: 48px;
      border-radius: 12px;
      display: grid;
      place-items: center;
      flex-shrink: 0;
      color: #ffffff;
      box-shadow: 0 6px 14px rgba(15, 23, 42, 0.16), inset 0 1px 0 rgba(255, 255, 255, 0.28);
    }
    .app-icon-tile svg {
      width: 24px;
      height: 24px;
      fill: currentColor;
    }
    .tile-operations { background: linear-gradient(135deg, #1e3a8a 0%, #4f46e5 100%); }
    .tile-billing { background: linear-gradient(135deg, #0369a1 0%, #0ea5e9 100%); }
    .tile-hris { background: linear-gradient(135deg, #1d4ed8 0%, #3b82f6 100%); }
    .tile-payroll { background: linear-gradient(135deg, #047857 0%, #10b981 100%); }
    .tile-crm { background: linear-gradient(135deg, #e11d48 0%, #f97316 100%); }
    .tile-inventory { background: linear-gradient(135deg, #0f172a 0%, #334155 100%); }
    .tile-demo_inventory { background: linear-gradient(135deg, #6d28d9 0%, #0ea5e9 100%); }

    .portal-card-info {
      min-width: 0;
      flex: 1;
    }
    .portal-card h2 {
      font-size: 14.5px;
      font-weight: 800;
      color: #0f172a;
      margin: 0 0 2px;
      line-height: 1.25;
      white-space: nowrap;
      overflow: hidden;
      text-overflow: ellipsis;
    }
    .portal-card .p-sub1 {
      font-size: 11.5px;
      font-weight: 600;
      color: #475569;
      line-height: 1.3;
      white-space: nowrap;
      overflow: hidden;
      text-overflow: ellipsis;
    }
    .portal-card .p-sub2 {
      font-size: 11px;
      color: #94a3b8;
      margin-top: 1px;
      line-height: 1.3;
      white-space: nowrap;
      overflow: hidden;
      text-overflow: ellipsis;
    }
    .portal-card-foot {
      display: flex;
      align-items: center;
      justify-content: space-between;
      padding-top: 10px;
      border-top: 1px solid #f1f5f9;
      font-size: 12px;
      font-weight: 700;
      color: #2563eb;
    }
    .portal-card:hover .portal-card-foot {
      color: #1d4ed8;
    }
    .portal-open-arrow {
      display: inline-flex;
      align-items: center;
      justify-content: center;
      width: 24px;
      height: 24px;
      border-radius: 6px;
      background: #eff6ff;
      color: #2563eb;
      font-size: 13px;
      transition: background 0.15s ease, color 0.15s ease, transform 0.15s ease;
    }
    .portal-card:hover .portal-open-arrow {
      background: #2563eb;
      color: #ffffff;
      transform: translateX(2px);
    }
    .portal-guide-btn {
      font-size: 11px;
      font-weight: 700;
      color: #475569;
      background: #f1f5f9;
      border: 1px solid #e2e8f0;
      border-radius: 6px;
      padding: 3px 8px;
      cursor: pointer;
      transition: all 0.15s ease;
    }
    .portal-guide-btn:hover {
      background: #0B132B;
      color: #fff;
      border-color: #0B132B;
    }

    /* Multi-View Switching (Dashboard / Applications / Documentation) */
    .portal-view { display: none; }
    .portal-view.active { display: block; }

    /* Executive Dashboard KPIs & Panels */
    .kpi-grid {
      display: grid;
      grid-template-columns: repeat(auto-fit, minmax(210px, 1fr));
      gap: 14px;
      margin-bottom: 18px;
    }
    .kpi-card {
      background: #ffffff;
      border: 1px solid #e2e8f0;
      border-radius: 12px;
      padding: 15px 16px;
      box-shadow: 0 2px 8px rgba(15, 23, 42, 0.04);
      display: flex;
      flex-direction: column;
      gap: 6px;
    }
    .kpi-label { font-size: 11.5px; font-weight: 700; color: #64748b; text-transform: uppercase; letter-spacing: 0.4px; }
    .kpi-value { font-size: 24px; font-weight: 900; color: #0f172a; line-height: 1.1; }
    .kpi-sub { font-size: 11.5px; color: #475569; display: flex; justify-content: space-between; align-items: center; gap: 6px; }
    .kpi-link { color: #2563eb; font-weight: 700; text-decoration: none; font-size: 11.5px; }
    .kpi-link:hover { text-decoration: underline; }

    .dash-two-col {
      display: grid;
      grid-template-columns: repeat(auto-fit, minmax(340px, 1fr));
      gap: 16px;
      margin-top: 16px;
    }
    .dash-panel {
      background: #ffffff;
      border: 1px solid #e2e8f0;
      border-radius: 12px;
      padding: 16px 18px;
      box-shadow: 0 2px 8px rgba(15, 23, 42, 0.04);
    }
    .dash-panel-head {
      display: flex;
      justify-content: space-between;
      align-items: center;
      gap: 10px;
      padding-bottom: 10px;
      margin-bottom: 12px;
      border-bottom: 1px solid #f1f5f9;
    }
    .dash-panel-head h2 { font-size: 14.5px; font-weight: 800; color: #0f172a; }
    .dash-panel-head small { font-size: 11px; color: #64748b; font-weight: 600; }

    .event-row {
      display: flex;
      align-items: center;
      gap: 11px;
      padding: 9px 0;
      border-bottom: 1px solid #f1f5f9;
    }
    .event-row:last-child { border-bottom: none; padding-bottom: 0; }
    .event-date-box {
      width: 44px;
      height: 44px;
      border-radius: 9px;
      background: #eff6ff;
      border: 1px solid #bfdbfe;
      color: #1d4ed8;
      display: flex;
      flex-direction: column;
      align-items: center;
      justify-content: center;
      flex-shrink: 0;
      line-height: 1.05;
    }
    .event-date-box .m { font-size: 9.5px; font-weight: 800; text-transform: uppercase; }
    .event-date-box .d { font-size: 16px; font-weight: 900; }
    .event-info { min-width: 0; flex: 1; }
    .event-info b { display: block; font-size: 13px; color: #0f172a; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .event-info small { font-size: 11px; color: #64748b; }

    .mini-table { width: 100%; border-collapse: collapse; font-size: 12px; }
    .mini-table th { text-align: left; font-size: 10.5px; text-transform: uppercase; letter-spacing: 0.4px; color: #64748b; padding: 6px 8px; border-bottom: 1px solid #e2e8f0; }
    .mini-table td { padding: 7px 8px; border-bottom: 1px solid #f1f5f9; color: #334155; vertical-align: middle; }
    .mini-table tr:last-child td { border-bottom: none; }
    .act-pill {
      display: inline-block;
      font-size: 10px;
      font-weight: 800;
      padding: 2px 7px;
      border-radius: 999px;
      background: #f1f5f9;
      color: #334155;
      text-transform: uppercase;
    }
    .last-login-banner {
      display: flex;
      justify-content: space-between;
      align-items: center;
      flex-wrap: wrap;
      gap: 10px;
      background: #f8fafc;
      border: 1px solid #e2e8f0;
      border-radius: 9px;
      padding: 10px 12px;
      margin-bottom: 12px;
      font-size: 12px;
      color: #334155;
    }

    /* 7-Day User Traffic Trend Chart (Level 1 Developer Admin) */
    .traffic-panel {
      background: #ffffff;
      border: 1px solid #e2e8f0;
      border-radius: 12px;
      padding: 16px 18px 18px;
      margin-top: 16px;
      box-shadow: 0 2px 8px rgba(15, 23, 42, 0.04);
    }
    .traffic-stats-row {
      display: flex;
      gap: 10px;
      flex-wrap: wrap;
      margin-bottom: 14px;
    }
    .traffic-stat-chip {
      background: #f8fafc;
      border: 1px solid #e2e8f0;
      border-radius: 9px;
      padding: 7px 12px;
      font-size: 12px;
      color: #475569;
      display: inline-flex;
      align-items: center;
      gap: 6px;
    }
    .traffic-stat-chip b { color: #0f172a; font-size: 13.5px; }
    .traffic-bars-grid {
      display: grid;
      grid-template-columns: repeat(7, 1fr);
      gap: 10px;
      align-items: end;
      height: 155px;
      padding: 14px 10px 6px;
      background: #f8fafc;
      border: 1px solid #f1f5f9;
      border-radius: 10px;
    }
    .traffic-col {
      display: flex;
      flex-direction: column;
      align-items: center;
      justify-content: flex-end;
      height: 100%;
      gap: 6px;
    }
    .traffic-bar-pair {
      display: flex;
      align-items: flex-end;
      justify-content: center;
      gap: 4px;
      width: 100%;
      height: 105px;
    }
    .t-bar {
      width: 16px;
      min-height: 4px;
      border-radius: 5px 5px 2px 2px;
      position: relative;
      transition: opacity 0.15s ease, transform 0.15s ease;
    }
    .t-bar:hover { opacity: 0.85; transform: translateY(-2px); }
    .t-bar-actions { background: linear-gradient(180deg, #60a5fa 0%, #2563eb 100%); }
    .t-bar-logins  { background: linear-gradient(180deg, #34d399 0%, #059669 100%); }
    .t-bar-val {
      position: absolute;
      top: -16px;
      left: 50%;
      transform: translateX(-50%);
      font-size: 9.5px;
      font-weight: 800;
      color: #334155;
      white-space: nowrap;
    }
    .traffic-day-lbl {
      text-align: center;
      line-height: 1.15;
    }
    .traffic-day-lbl b { display: block; font-size: 11px; color: #0f172a; }
    .traffic-day-lbl small { font-size: 10px; color: #64748b; }
    .traffic-legend {
      display: flex;
      gap: 14px;
      align-items: center;
      font-size: 11.5px;
      color: #475569;
      font-weight: 600;
    }
    .traffic-dot {
      display: inline-block;
      width: 10px;
      height: 10px;
      border-radius: 3px;
      margin-right: 5px;
      vertical-align: middle;
    }

    /* Per-App Documentation Cards */
    .docs-grid {
      display: grid;
      grid-template-columns: repeat(auto-fill, minmax(420px, 1fr));
      gap: 16px;
    }
    .doc-card {
      background: #ffffff;
      border: 1px solid #e2e8f0;
      border-radius: 12px;
      padding: 18px 20px;
      box-shadow: 0 2px 10px rgba(15, 23, 42, 0.04);
      display: flex;
      flex-direction: column;
      gap: 12px;
    }
    .doc-card-head { display: flex; align-items: center; gap: 12px; }
    .doc-card-head h3 { font-size: 15px; font-weight: 800; color: #0f172a; margin-bottom: 2px; }
    .doc-card-head small { font-size: 11.5px; font-weight: 700; color: #0f766e; }
    .doc-card p { font-size: 12.5px; color: #475569; line-height: 1.5; }
    .doc-steps { margin: 0; padding-left: 18px; display: flex; flex-direction: column; gap: 6px; font-size: 12.5px; color: #1e293b; line-height: 1.45; }
    .doc-actions { display: flex; gap: 8px; flex-wrap: wrap; margin-top: auto; padding-top: 10px; border-top: 1px solid #f1f5f9; }
    .doc-btn-primary {
      display: inline-flex; align-items: center; gap: 6px; padding: 7px 13px; border-radius: 8px;
      background: #2563eb; color: #fff; text-decoration: none; font-size: 12px; font-weight: 700;
    }
    .doc-btn-primary:hover { background: #1d4ed8; }
    .doc-btn-outline {
      display: inline-flex; align-items: center; gap: 6px; padding: 7px 13px; border-radius: 8px;
      background: #f8fafc; color: #0f172a; border: 1px solid #cbd5e1; text-decoration: none; font-size: 12px; font-weight: 700;
    }
    .doc-btn-outline:hover { background: #0B132B; color: #fff; border-color: #0B132B; }

    @media (max-width: 1080px) {
      .kpi-grid { grid-template-columns: repeat(2, 1fr); }
      .dash-two-col { grid-template-columns: 1fr; }
      .docs-grid { grid-template-columns: 1fr; }
    }

    /* Support Modal */
    .support-modal-bg {
      display: none;
      position: fixed;
      inset: 0;
      background: rgba(15, 23, 42, 0.5);
      z-index: 99;
      align-items: center;
      justify-content: center;
      padding: 16px;
    }
    .support-modal {
      background: #ffffff;
      border-radius: 14px;
      max-width: 420px;
      width: 100%;
      padding: 24px;
      box-shadow: 0 20px 50px rgba(15, 23, 42, 0.25);
    }
    .support-modal h3 { font-size: 18px; margin-bottom: 8px; color: #0f172a; }
    .support-modal p { font-size: 13.5px; color: #475569; line-height: 1.55; margin-bottom: 16px; }
    .support-close {
      background: #2563eb;
      color: #fff;
      border: none;
      padding: 9px 18px;
      border-radius: 8px;
      font-weight: 700;
      cursor: pointer;
    }

    @media (max-width: 820px) {
      .eco-sidebar {
        position: fixed;
        left: 0;
        top: 0;
        bottom: 0;
        transform: translateX(-100%);
      }
      .eco-sidebar.open {
        transform: translateX(0);
      }
      .eco-mobile-btn {
        display: inline-flex;
      }
      .eco-canvas { padding: 24px 16px 36px; }
      .eco-topbar { padding: 0 14px; }
      .eco-topbar-title { font-size: 15.5px; }
      .eco-user-box span { display: none; }
      .portal-grid { grid-template-columns: 1fr; }
      .portal-card.card-below-row { grid-column: auto; }
    }
    /* Cross-Platform Responsive Safeguards (Mobile 390px / Tablet 768px / Desktop) */
    .eco-main { overflow-x: clip; }
    .eco-topbar { position: sticky !important; top: 0 !important; z-index: 900 !important; width: 100%; box-sizing: border-box; }
    .dash-panel { min-width: 0; overflow-x: auto; -webkit-overflow-scrolling: touch; }
    .dash-grid > *, .dash-split > *, .kpi-grid > * { min-width: 0; }
    @media (max-width: 640px) {
      #view-reports form { grid-template-columns: 1fr !important; }
      #view-reports form label { grid-column: 1 / -1 !important; }
      .mini-table { min-width: 420px; }
    }
  </style>
</head>
<body>
  <div class="eco-backdrop" id="ecoBackdrop" onclick="document.getElementById('ecoSidebar').classList.remove('open');this.classList.remove('open');"></div>

  <!-- Unified KMC Ecosystem Sidebar -->
  <aside class="eco-sidebar" id="ecoSidebar">
    <a href="portal_select.php" class="eco-brand">
      <img src="assets/images/KenLogo_white.png" alt="KMC Logo">
      <div>
        <div class="eco-brand-title">KMC ECOSYSTEM</div>
        <span class="eco-brand-mod"><?= $isAdmin ? 'Admin Portal' : 'Portal Hub' ?></span>
        <span class="eco-brand-sub">Centralized Access</span>
      </div>
    </a>

    <?php
      $hasAppNav = static function (string $k) use ($isAdmin, $userBaseApps): bool {
          return $isAdmin || !empty($userBaseApps[$k]);
      };
      $settingsSubOpen = in_array($activeView, ['docs', 'downloads', 'reports'], true);
      $canOpenAccessControl = $isAdmin || $isHr || ($isTireBridge && (($_SESSION['tire_portal_user']['role'] ?? '') === 'Admin'));
      $acBadgeText = $isAdmin ? 'L1' : 'CO-ADMIN';
    ?>
    <nav class="eco-nav">
      <a href="?view=dashboard" id="navDashboard" class="<?= $activeView === 'dashboard' ? 'active' : '' ?>" onclick="event.preventDefault();switchPortalView('dashboard');">
        <svg viewBox="0 0 24 24"><rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/></svg>
        <span>Executive Dashboard</span>
        <svg class="eco-nav-chev" viewBox="0 0 24 24"><path d="M9 18l6-6-6-6"/></svg>
      </a>

      <a href="?view=applications" id="navApplications" class="<?= $activeView === 'applications' ? 'active' : '' ?>" onclick="event.preventDefault();switchPortalView('applications');">
        <svg viewBox="0 0 24 24"><path d="M3 21h18"/><path d="M5 21V7l8-4v18"/><path d="M19 21V11l-6-4"/><path d="M9 9v.01M9 12v.01M9 15v.01M9 18v.01"/></svg>
        <span>Client Portfolio</span>
        <svg class="eco-nav-chev" viewBox="0 0 24 24"><path d="M9 18l6-6-6-6"/></svg>
      </a>

      <?php if ($hasAppNav('crm')): ?>
      <a href="../CRM_and_Proposal_Pipeline/index.php">
        <svg viewBox="0 0 24 24"><path d="M3 11l18-5v12L3 13v-2z"/><path d="M11.6 16.8a3 3 0 1 1-5.8-1.6"/></svg>
        <span>Marketing System</span>
      </a>
      <?php endif; ?>

      <?php if ($hasAppNav('billing')): ?>
      <a href="../KMC_Billing/index.php">
        <svg viewBox="0 0 24 24"><path d="M4 2v20l2-1 2 1 2-1 2 1 2-1 2 1 2-1 2 1V2l-2 1-2-1-2 1-2-1-2 1-2-1-2 1-2-1z"/><path d="M8 7h8M8 11h8M8 15h5"/></svg>
        <span>Billing System</span>
      </a>

      <a href="../Billing_SOA_and_Collection/index.php">
        <svg viewBox="0 0 24 24"><path d="M21 12V7H5a2 2 0 0 1 0-4h14v4"/><path d="M3 5v14a2 2 0 0 0 2 2h16v-5"/><path d="M18 12a2 2 0 0 0 0 4h4v-4h-4z"/></svg>
        <span>Collection System</span>
      </a>
      <?php endif; ?>

      <?php if ($hasAppNav('operations')): ?>
      <a href="../KMC_Operations/index.php">
        <svg viewBox="0 0 24 24"><rect x="2" y="7" width="20" height="14" rx="2"/><path d="M16 21V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v16"/></svg>
        <span>Operations System</span>
      </a>

      <a href="../Permanent_Archiving_and_Client_Portal/index.php">
        <svg viewBox="0 0 24 24"><rect x="2" y="4" width="20" height="5" rx="1"/><path d="M4 9v9a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V9"/><path d="M10 13h4"/></svg>
        <span>Document Archiving</span>
      </a>
      <?php endif; ?>

      <?php if ($hasAppNav('hris')): ?>
      <a href="index.php">
        <svg viewBox="0 0 24 24"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
        <span>Employee Management</span>
      </a>
      <?php endif; ?>

      <?php if ($hasAppNav('payroll')): ?>
      <a href="../KMC_Payroll/index.php">
        <svg viewBox="0 0 24 24"><rect x="4" y="2" width="16" height="20" rx="2"/><path d="M8 6h8M8 10h8M8 14h2M14 14h2M8 18h2M14 18h2"/></svg>
        <span>Payroll System</span>
      </a>
      <?php endif; ?>

      <a href="#" id="navSystemSettings" class="eco-settings-toggle <?= $settingsSubOpen ? 'open' : '' ?>" onclick="event.preventDefault();this.classList.toggle('open');document.getElementById('ecoSettingsSub').classList.toggle('open');">
        <svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 1 1-4 0v-.09a1.65 1.65 0 0 0-1-1.51 1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 1 1 0-4h.09a1.65 1.65 0 0 0 1.51-1 1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33h.08a1.65 1.65 0 0 0 1-1.51V3a2 2 0 1 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82v.08a1.65 1.65 0 0 0 1.51 1H21a2 2 0 1 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"/></svg>
        <span>System Settings</span>
        <svg class="eco-nav-chev" viewBox="0 0 24 24"><path d="M9 18l6-6-6-6"/></svg>
      </a>

      <div class="eco-settings-sub <?= $settingsSubOpen ? 'open' : '' ?>" id="ecoSettingsSub">
        <?php if ($canOpenAccessControl): ?>
        <a href="access_control.php">
          <span>Access Control</span>
          <span style="margin-left:auto;font-size:9px;font-weight:800;background:rgba(250,204,21,0.18);color:#FDE047;border:1px solid rgba(250,204,21,0.35);padding:1px 6px;border-radius:999px;"><?= e($acBadgeText) ?></span>
        </a>
        <?php endif; ?>
        <?php if ($isLevel1DevAdmin): ?>
        <a href="system_monitor.php">
          <span>KMC System Monitoring</span>
          <span style="margin-left:auto;font-size:9px;font-weight:800;background:rgba(56,189,248,0.18);color:#7DD3FC;border:1px solid rgba(56,189,248,0.35);padding:1px 6px;border-radius:999px;">L1</span>
        </a>
        <a href="?view=reports" id="navReports" class="<?= $activeView === 'reports' ? 'active' : '' ?>" onclick="event.preventDefault();switchPortalView('reports');">
          <span>Issue Reports</span>
          <span style="margin-left:auto;font-size:9px;font-weight:800;background:rgba(248,113,113,0.18);color:#FCA5A5;border:1px solid rgba(248,113,113,0.35);padding:1px 6px;border-radius:999px;">L1</span>
        </a>
        <?php endif; ?>
        <a href="?view=docs" id="navDocs" class="<?= $activeView === 'docs' ? 'active' : '' ?>" onclick="event.preventDefault();switchPortalView('docs');">
          <span>How-To Guides</span>
        </a>
        <a href="?view=downloads" id="navDownloads" class="<?= $activeView === 'downloads' ? 'active' : '' ?>" onclick="event.preventDefault();switchPortalView('downloads');">
          <span>Download Apps</span>
        </a>
        <a href="change_password.php">
          <span>Change Password</span>
        </a>
        <a href="#" onclick="event.preventDefault();document.getElementById('supportModalBg').style.display='flex';document.getElementById('ecoSidebar').classList.remove('open');document.getElementById('ecoBackdrop').classList.remove('open');">
          <span>Support</span>
        </a>
      </div>
    </nav>

    <div class="side-bottom">
      <div class="user-mini">
        <div class="avatar">
          <?php if ($avatarUrl !== ''): ?>
            <img src="<?=e($avatarUrl)?>" alt="<?=e($displayName)?>" style="width:100%;height:100%;object-fit:cover;">
          <?php else: ?>
            <?=e($userInitials)?>
          <?php endif; ?>
        </div>
        <div style="overflow:hidden;flex:1;">
          <b><?=e($displayName)?></b>
          <small><?=e($sharedAuth['team'])?> &bull; <?=e($sharedAuth['designation'])?></small>
          <div style="margin-top:3px;">
            <span style="font-size:9px;background:rgba(16,185,129,0.18);color:#10B981;border:1px solid rgba(16,185,129,0.35);padding:1px 6px;font-weight:800;border-radius:999px;"><?=e($isAdmin ? 'Admin' : 'Active')?></span>
          </div>
        </div>
      </div>

      <a href="<?= $isTireBridge ? '../../Inventory%20System/Tire_Inventory/logout.php' : 'logout.php' ?>" class="logout" title="Sign out">
        <svg style="width:16px;height:16px;fill:currentColor;" viewBox="0 0 24 24"><path d="M10.09 15.59L11.5 17l5-5-5-5-1.41 1.41L12.67 11H3v2h9.67l-2.58 2.59zM19 3H5c-1.11 0-2 .9-2 2v4h2V5h14v14H5v-4H3v4c0 1.1.89 2 2 2h14c1.1 0 2-.9 2-2V5c0-1.1-.9-2-2-2z"/></svg>
        <span>Sign Out</span>
      </a>
    </div>
  </aside>

  <!-- Main Column -->
  <div class="eco-main">
    <header class="eco-topbar">
      <div style="display:flex;align-items:center;gap:12px;">
        <button type="button" class="eco-mobile-btn" onclick="document.getElementById('ecoSidebar').classList.add('open');document.getElementById('ecoBackdrop').classList.add('open');" aria-label="Open menu">&#9776;</button>
        <div class="eco-topbar-title">Welcome to KMC Ecosystem</div>
      </div>
      <div class="eco-user-box">
        <div class="eco-user-avatar">
          <?php if ($avatarUrl !== ''): ?>
            <img src="<?=e($avatarUrl)?>" alt="<?=e($displayName)?>">
          <?php else: ?>
            <?=e($userInitials)?>
          <?php endif; ?>
        </div>
        <span>User: <?=e($displayName)?></span>
      </div>
    </header>

    <main class="eco-canvas">

      <!-- =================================================================
           VIEW 1: EXECUTIVE DASHBOARD (KPIs, QUICK LAUNCH, HOLIDAYS, ACTIVITY)
           ================================================================= -->
      <div class="portal-view <?= $activeView === 'dashboard' ? 'active' : '' ?>" id="view-dashboard">
        <div class="eco-welcome">
          <div>
            <h1>Welcome back, <?= e(explode(' ', trim((string)$displayName))[0] ?: $displayName) ?></h1>
            <p><?= e($userCompanyName) ?> &bull; <?= e($isAdmin ? 'Level 1 Super Admin Overview' : ($isHr ? 'HR & Payroll Overview' : 'Employee Workspace Overview')) ?></p>
          </div>
          <div style="display:flex;gap:8px;flex-wrap:wrap;">
            <button type="button" class="co-manage-link" style="cursor:pointer;" onclick="switchPortalView('applications')">All Companies &amp; Apps &rarr;</button>
            <button type="button" class="co-manage-link" style="cursor:pointer;" onclick="switchPortalView('docs')">&#128214; How-To Guides</button>
            <?php if ($isAdmin): ?>
              <a href="access_control.php" class="co-manage-link">&#9881; Access Control (L1)</a>
            <?php endif; ?>
          </div>
        </div>

        <!-- KPI Summary Strip -->
        <div class="kpi-grid">
          <div class="kpi-card">
            <span class="kpi-label"><?= $isAdmin ? 'Active Companies' : 'Assigned Company' ?></span>
            <span class="kpi-value"><?= $isAdmin ? count($companySections) : count($primarySection['portals'] ?? []) ?></span>
            <div class="kpi-sub">
              <span><?= $isAdmin ? count($portals) . ' distinct apps enabled' : e($userCompanyName) ?></span>
              <a href="?view=applications" class="kpi-link" onclick="event.preventDefault();switchPortalView('applications');">Open &rarr;</a>
            </div>
          </div>

          <?php /* Pending HRIS Approvals & Proposals For Approval removed from landing page for all users */ ?>

          <div class="kpi-card">
            <span class="kpi-label"><?= ($isAdmin || $isHr) ? 'Active Workforce' : 'Account Security' ?></span>
            <span class="kpi-value"><?= ($isAdmin || $isHr) ? $activeEmployeesCount : 'Active' ?></span>
            <div class="kpi-sub">
              <span><?= ($isAdmin || $isHr) ? ($activeUsersCount . ' active portal logins') : ('Role: ' . e(ucfirst((string)($u['role'] ?? 'employee')))) ?></span>
              <a href="<?= $isAdmin ? 'access_control.php' : 'change_password.php' ?>" class="kpi-link"><?= $isAdmin ? 'Manage &rarr;' : 'Password &rarr;' ?></a>
            </div>
          </div>
        </div>

        <!-- Quick Launch Strip for Assigned Company -->
        <?php if ($primarySection && !empty($primarySection['portals'])): ?>
          <section class="company-section" style="--co-accent: <?= e($primarySection['accent']) ?>;">
            <div class="company-section-head">
              <div class="company-head-left">
                <div class="company-badge-icon">QL</div>
                <div>
                  <div class="company-section-title">Quick Launch &mdash; <?= e($primarySection['name']) ?></div>
                  <div class="company-section-meta">
                    <span class="co-code-chip"><?= e($primarySection['code']) ?></span>
                    <span class="co-app-count"><?= count($primarySection['portals']) ?> Core Apps</span>
                  </div>
                </div>
              </div>
              <button type="button" class="co-manage-link" style="cursor:pointer;" onclick="switchPortalView('applications')">View All <?= count($companySections) ?> Companies &rarr;</button>
            </div>
            <div class="portal-grid">
              <?php foreach ($primarySection['portals'] as $p):
                $iconSvg = $appSvgIcons[$p['key']] ?? $appSvgIcons['demo_inventory'];
              ?>
                <div class="portal-card" style="cursor:pointer;" onclick="window.location.href='<?= e($p['url']) ?>';">
                  <div class="portal-card-top">
                    <div class="app-icon-tile tile-<?= e($p['key']) ?>"><?= $iconSvg ?></div>
                    <div class="portal-card-info">
                      <h2><?= e($p['title']) ?></h2>
                      <div class="p-sub1"><?= e($p['line1']) ?></div>
                      <div class="p-sub2"><?= e($p['line2']) ?></div>
                    </div>
                  </div>
                  <div class="portal-card-foot">
                    <span><?= e($p['btn']) ?></span>
                    <div style="display:flex;align-items:center;gap:6px;">
                      <button type="button" class="portal-guide-btn" onclick="event.stopPropagation();openAppGuide('<?= e($p['key']) ?>');">? Guide</button>
                      <span class="portal-open-arrow">&rarr;</span>
                    </div>
                  </div>
                </div>
              <?php endforeach; ?>
            </div>
          </section>
        <?php endif; ?>

        <!-- Interactive User Traffic Trend (Strict Level 1 Developer Admin Only) -->
        <?php if ($isLevel1DevAdmin && !empty($trafficDays)): ?>
        <section class="traffic-panel" id="userTrafficTrend">
          <div class="dash-panel-head" style="flex-wrap:wrap;">
            <div>
              <h2>User Traffic Trend <span class="co-primary-chip" style="margin-left:6px;">Level 1 Developer Admin</span></h2>
              <small id="trafficSubtitle">Live combined sign-ins &amp; user activity across Portal Hub, HRIS, Payroll, Marketing &amp; Tire Inventory</small>
            </div>
            <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
              <select id="trRangeFilter" onchange="renderTrafficTrend()" style="font-size:12px;font-weight:700;padding:5px 10px;border:1px solid #cbd5e1;border-radius:8px;background:#fff;color:#0f172a;">
                <option value="7" selected>Last 7 Days</option>
                <option value="14">Last 14 Days</option>
                <option value="30">Last 30 Days</option>
              </select>
              <select id="trSourceFilter" onchange="renderTrafficTrend()" style="font-size:12px;font-weight:700;padding:5px 10px;border:1px solid #cbd5e1;border-radius:8px;background:#fff;color:#0f172a;">
                <option value="all" selected>All Systems</option>
                <option value="eco">Portal / HRIS / Eco Only</option>
                <option value="tire">Tire Inventory Only</option>
              </select>
              <select id="trMetricFilter" onchange="renderTrafficTrend()" style="font-size:12px;font-weight:700;padding:5px 10px;border:1px solid #cbd5e1;border-radius:8px;background:#fff;color:#0f172a;">
                <option value="both" selected>Logins &amp; Actions</option>
                <option value="logins">Logins Only</option>
                <option value="actions">Actions Only</option>
              </select>
            </div>
          </div>

          <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:12px;">
            <div class="traffic-stats-row" style="margin-bottom:0;">
              <div class="traffic-stat-chip">Today's Logins: <b id="trStatToday"><?= $trafficTodayLogins ?></b></div>
              <div class="traffic-stat-chip"><span id="trStatRangeLbl">7-Day</span> Logins: <b id="trStatLogins"><?= $trafficTotalLogins ?></b></div>
              <div class="traffic-stat-chip"><span id="trStatActLbl">7-Day</span> Actions: <b id="trStatActions"><?= $trafficTotalActions ?></b></div>
              <div class="traffic-stat-chip">Active Portal Accounts: <b><?= $activeUsersCount ?></b></div>
            </div>
            <div class="traffic-legend">
              <span id="trLegLogins"><i class="traffic-dot" style="background:#059669;"></i>User Logins</span>
              <span id="trLegActions"><i class="traffic-dot" style="background:#2563eb;"></i>Total Actions</span>
            </div>
          </div>

          <div class="traffic-bars-grid" id="trafficBarsGrid" style="overflow-x:auto;"></div>
        </section>
        <script>
          const KMC_TRAFFIC_DATA = <?= json_encode($trafficDays, JSON_UNESCAPED_SLASHES) ?: '[]' ?>;
          function renderTrafficTrend() {
            const grid = document.getElementById('trafficBarsGrid');
            if (!grid || !Array.isArray(KMC_TRAFFIC_DATA)) return;
            const daysCnt = parseInt((document.getElementById('trRangeFilter') || {}).value || '7', 10);
            const src     = (document.getElementById('trSourceFilter') || {}).value || 'all';
            const metric  = (document.getElementById('trMetricFilter') || {}).value || 'both';

            const slice = KMC_TRAFFIC_DATA.slice(-daysCnt);
            let maxVal = 1, totLog = 0, totAct = 0, todayLog = 0;
            const todayIso = slice.length ? slice[slice.length - 1].date : '';

            const computed = slice.map(function(d) {
              const l = src === 'eco' ? d.eco_logins : (src === 'tire' ? d.tire_logins : d.logins);
              const a = src === 'eco' ? d.eco_actions : (src === 'tire' ? d.tire_actions : d.actions);
              totLog += l; totAct += a;
              if (d.date === todayIso) todayLog = l;
              const hi = metric === 'logins' ? l : (metric === 'actions' ? a : Math.max(l, a));
              if (hi > maxVal) maxVal = hi;
              return { date: d.date, label: d.label, weekday: d.weekday, l: l, a: a };
            });

            document.getElementById('trStatToday').textContent = todayLog;
            document.getElementById('trStatLogins').textContent = totLog;
            document.getElementById('trStatActions').textContent = totAct;
            document.getElementById('trStatRangeLbl').textContent = daysCnt + '-Day';
            document.getElementById('trStatActLbl').textContent = daysCnt + '-Day';
            document.getElementById('trLegLogins').style.display = (metric === 'actions') ? 'none' : '';
            document.getElementById('trLegActions').style.display = (metric === 'logins') ? 'none' : '';

            const barW = daysCnt >= 30 ? 8 : (daysCnt >= 14 ? 12 : 16);
            grid.style.gridTemplateColumns = 'repeat(' + computed.length + ', minmax(' + (daysCnt >= 30 ? '26px' : '44px') + ', 1fr))';
            grid.innerHTML = computed.map(function(d, idx) {
              const lH = d.l > 0 ? Math.max(6, Math.round((d.l / maxVal) * 96)) : 4;
              const aH = d.a > 0 ? Math.max(6, Math.round((d.a / maxVal) * 96)) : 4;
              const showLbl = (daysCnt <= 14) || (idx % 3 === 0) || (idx === computed.length - 1);
              let barsHtml = '';
              if (metric !== 'actions') {
                barsHtml += '<div class="t-bar t-bar-logins" style="width:' + barW + 'px;height:' + lH + 'px;">'
                  + (d.l > 0 && daysCnt <= 14 ? '<span class="t-bar-val">' + d.l + '</span>' : '') + '</div>';
              }
              if (metric !== 'logins') {
                barsHtml += '<div class="t-bar t-bar-actions" style="width:' + barW + 'px;height:' + aH + 'px;">'
                  + (d.a > 0 && daysCnt <= 14 ? '<span class="t-bar-val">' + d.a + '</span>' : '') + '</div>';
              }
              return '<div class="traffic-col" title="' + d.label + ' (' + d.weekday + '): ' + d.l + ' logins, ' + d.a + ' actions">'
                + '<div class="traffic-bar-pair">' + barsHtml + '</div>'
                + '<div class="traffic-day-lbl">'
                + (showLbl ? ('<b>' + (daysCnt <= 14 ? d.weekday : d.label) + '</b>' + (daysCnt <= 14 ? '<small>' + d.label + '</small>' : '')) : '<small>&nbsp;</small>')
                + '</div></div>';
            }).join('');
          }
          document.addEventListener('DOMContentLoaded', renderTrafficTrend);
        </script>
        <?php endif; ?>

        <!-- Lower Dashboard Panels: Upcoming Holidays (HRIS-enabled only) + Recent Activity / Account Summary -->
        <div class="dash-two-col">
          <?php if (!empty($effectiveApps['hris'])): ?>
          <!-- Left: Upcoming Holidays & Company Events -->
          <div class="dash-panel">
            <div class="dash-panel-head">
              <div>
                <h2>Upcoming Holidays &amp; Events</h2>
                <small>Synced live from HRIS Calendar</small>
              </div>
              <a href="index.php" class="kpi-link">Open Calendar &rarr;</a>
            </div>
            <?php if (empty($upcomingEvents)): ?>
              <p style="font-size:12.5px;color:#64748b;">No upcoming holidays or company events scheduled yet.</p>
            <?php else: ?>
              <?php foreach ($upcomingEvents as $ev):
                $tsEv = strtotime((string)$ev['holiday_date']);
              ?>
                <div class="event-row">
                  <div class="event-date-box">
                    <span class="m"><?= $tsEv ? date('M', $tsEv) : 'EVT' ?></span>
                    <span class="d"><?= $tsEv ? date('d', $tsEv) : '--' ?></span>
                  </div>
                  <div class="event-info">
                    <b><?= e((string)$ev['name']) ?></b>
                    <small><?= e((string)$ev['classification']) ?><?= !empty($ev['time_note']) ? ' &bull; ' . e((string)$ev['time_note']) : '' ?></small>
                  </div>
                </div>
              <?php endforeach; ?>
            <?php endif; ?>
          </div>
          <?php endif; ?>

          <!-- Right: Recent Activity & Last Login Info (Strict Level 1 Developer Admin) OR Account Summary -->
          <div class="dash-panel">
            <?php if ($isLevel1DevAdmin): ?>
              <div class="dash-panel-head">
                <div>
                  <h2>Recent Activity &amp; Last Login Info <span class="co-primary-chip" style="margin-left:6px;">Level 1 Admin</span></h2>
                  <small>Security visibility across active accounts &amp; admin actions</small>
                </div>
                <a href="access_control.php" class="kpi-link">Access Control &rarr;</a>
              </div>

              <div class="last-login-banner">
                <div>
                  <b>Your Last Login:</b> <?= $myLastLogin !== '' ? e(date('M d, Y g:i A', strtotime($myLastLogin))) : 'Current Session (' . e($sharedAuth['login_at']) . ')' ?>
                </div>
                <div>
                  <b>IP:</b> <code><?= e((string)($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1')) ?></code> &bull; <b>Active Users:</b> <?= $activeUsersCount ?>
                </div>
              </div>

              <?php if (!empty($recentLogins)): ?>
                <div style="font-size:11px;font-weight:800;color:#475569;text-transform:uppercase;letter-spacing:0.4px;margin-bottom:6px;">Recent User Logins</div>
                <table class="mini-table" style="margin-bottom:14px;">
                  <thead>
                    <tr><th>User</th><th>Department</th><th>Last Login</th></tr>
                  </thead>
                  <tbody>
                    <?php foreach ($recentLogins as $rl): ?>
                      <tr>
                        <td><b><?= e((string)$rl['full_name']) ?></b><br><small style="color:#64748b;"><?= e((string)$rl['email']) ?></small></td>
                        <td><?= e((string)$rl['department']) ?></td>
                        <td style="white-space:nowrap;font-weight:600;"><?= e(date('M d, g:i A', strtotime((string)$rl['last_login_at']))) ?></td>
                      </tr>
                    <?php endforeach; ?>
                  </tbody>
                </table>
              <?php endif; ?>

              <div style="font-size:11px;font-weight:800;color:#475569;text-transform:uppercase;letter-spacing:0.4px;margin-bottom:6px;">Recent System Activity</div>
              <?php if (empty($recentActivities)): ?>
                <p style="font-size:12px;color:#64748b;">No recent audit log entries recorded yet.</p>
              <?php else: ?>
                <table class="mini-table">
                  <thead>
                    <tr><th>Actor</th><th>Action</th><th>Details</th><th>When</th></tr>
                  </thead>
                  <tbody>
                    <?php foreach ($recentActivities as $actRow): ?>
                      <tr>
                        <td><b><?= e((string)$actRow['actor_name']) ?></b></td>
                        <td><span class="act-pill"><?= e(str_replace('_', ' ', (string)$actRow['action'])) ?></span></td>
                        <td style="max-width:210px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;" title="<?= e((string)($actRow['details'] ?? '')) ?>"><?= e((string)($actRow['details'] ?: ($actRow['target_type'] . ' #' . $actRow['target_id']))) ?></td>
                        <td style="white-space:nowrap;color:#64748b;"><?= e(date('M d, g:i A', strtotime((string)$actRow['created_at']))) ?></td>
                      </tr>
                    <?php endforeach; ?>
                  </tbody>
                </table>
              <?php endif; ?>
            <?php else: ?>
              <div class="dash-panel-head">
                <div>
                  <h2>My Account &amp; Session Summary</h2>
                  <small>Your assigned company &amp; security details</small>
                </div>
                <a href="change_password.php" class="kpi-link">Change Password &rarr;</a>
              </div>
              <div class="last-login-banner">
                <div><b>Last Sign-In:</b> <?= $myLastLogin !== '' ? e(date('M d, Y g:i A', strtotime($myLastLogin))) : e($sharedAuth['login_at']) ?></div>
                <div><b>Company:</b> <?= e($userCompanyName) ?></div>
              </div>
              <p style="font-size:12.5px;color:#475569;line-height:1.55;">
                Signed in as <b><?= e($displayName) ?></b> (<?= e((string)($u['email'] ?? '')) ?>).<br>
                Department: <b><?= e($sharedAuth['team']) ?></b> &bull; Position: <b><?= e($sharedAuth['designation']) ?></b>.<br>
                Need help using any module? Open the <a href="?view=docs" class="kpi-link" onclick="event.preventDefault();switchPortalView('docs');">How-To Guides</a> tab anytime.
              </p>
            <?php endif; ?>
          </div>
        </div>
      </div>

      <!-- =================================================================
           VIEW 2: APPLICATIONS BY COMPANY (PER-COMPANY SEPARATED LAUNCHER)
           ================================================================= -->
      <div class="portal-view <?= $activeView === 'applications' ? 'active' : '' ?>" id="view-applications">
        <div class="eco-welcome">
          <div>
            <h1>Applications by Company</h1>
            <p><?= $isAdmin ? 'Multi-Company Centralized Access Portal (' . count($companySections) . ' Active Companies)' : 'Centralized Access Portal for ' . e($userCompanyName) ?></p>
          </div>
          <?php if ($isAdmin): ?>
            <a href="access_control.php" class="co-manage-link">&#9881; Manage Companies &amp; Access (L1)</a>
          <?php endif; ?>
        </div>

        <?php if (count($companySections) > 1): ?>
          <div class="company-filter-bar" id="companyFilterBar">
            <button type="button" class="company-pill active" data-co-filter="ALL" onclick="filterCompanySection('ALL', this)">
              <span>All Companies</span>
              <span class="pill-cnt"><?= count($companySections) ?></span>
            </button>
            <?php foreach ($companySections as $cs): ?>
              <button type="button" class="company-pill" data-co-filter="<?= e($cs['key']) ?>" onclick="filterCompanySection('<?= e($cs['key']) ?>', this)">
                <span><?= e($cs['name']) ?></span>
                <span class="pill-cnt"><?= count($cs['portals']) ?></span>
              </button>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>

        <div class="company-sections-wrap" id="portalCardsGrid">
          <?php foreach ($companySections as $cs):
            $words = preg_split('/\s+/', trim($cs['name'])) ?: [];
            $coInit = '';
            foreach (array_slice($words, 0, 2) as $wPart) {
                if ($wPart !== '') $coInit .= strtoupper($wPart[0]);
            }
            if ($coInit === '') $coInit = 'CO';
          ?>
            <section class="company-section" data-company-key="<?= e($cs['key']) ?>" style="--co-accent: <?= e($cs['accent']) ?>;">
              <div class="company-section-head">
                <div class="company-head-left">
                  <div class="company-badge-icon"><?= e($coInit) ?></div>
                  <div>
                    <div class="company-section-title"><?= e($cs['name']) ?></div>
                    <div class="company-section-meta">
                      <span class="co-code-chip"><?= e($cs['code']) ?></span>
                      <span class="co-app-count"><?= count($cs['portals']) ?> Application<?= count($cs['portals']) === 1 ? '' : 's' ?> Enabled</span>
                      <?php if ($cs['is_primary']): ?>
                        <span class="co-primary-chip">Assigned Company</span>
                      <?php endif; ?>
                    </div>
                  </div>
                </div>
                <?php if ($isAdmin): ?>
                  <a href="access_control.php" class="co-manage-link">Configure Apps &rarr;</a>
                <?php endif; ?>
              </div>

              <?php if (empty($cs['portals'])): ?>
                <div class="company-empty-apps">
                  No applications are currently enabled for <?= e($cs['name']) ?>.<?php if ($isAdmin): ?> Use <b>Configure Apps</b> to enable modules for this company.<?php endif; ?>
                </div>
              <?php else: ?>
                <div class="portal-grid">
                  <?php foreach ($cs['portals'] as $p):
                    $iconSvg = $appSvgIcons[$p['key']] ?? $appSvgIcons['demo_inventory'];
                  ?>
                    <div class="portal-card" style="cursor:pointer;" onclick="window.location.href='<?= e($p['url']) ?>';">
                      <div class="portal-card-top">
                        <div class="app-icon-tile tile-<?= e($p['key']) ?>">
                          <?= $iconSvg ?>
                        </div>
                        <div class="portal-card-info">
                          <h2><?= e($p['title']) ?></h2>
                          <div class="p-sub1"><?= e($p['line1']) ?></div>
                          <div class="p-sub2"><?= e($p['line2']) ?></div>
                        </div>
                      </div>
                      <div class="portal-card-foot">
                        <span><?= e($p['btn']) ?></span>
                        <div style="display:flex;align-items:center;gap:6px;">
                          <button type="button" class="portal-guide-btn" onclick="event.stopPropagation();openAppGuide('<?= e($p['key']) ?>');">? Guide</button>
                          <span class="portal-open-arrow">&rarr;</span>
                        </div>
                      </div>
                    </div>
                  <?php endforeach; ?>
                </div>
              <?php endif; ?>
            </section>
          <?php endforeach; ?>
        </div>
      </div>

      <!-- =================================================================
           VIEW 3: PER-APP DOCUMENTATION & HOW-TO GUIDES
           ================================================================= -->
      <div class="portal-view <?= $activeView === 'docs' ? 'active' : '' ?>" id="view-docs">
        <div class="eco-welcome">
          <div>
            <h1>Documentation &amp; How-To Guides</h1>
            <p>Step-by-step operational guides and downloadable official User Manuals per application</p>
          </div>
          <button type="button" class="co-manage-link" style="cursor:pointer;" onclick="switchPortalView('applications')">&larr; Back to Applications</button>
        </div>

        <?php if (count($visibleGuides) > 1): ?>
        <div class="company-filter-bar" id="docFilterBar">
          <button type="button" class="company-pill active" data-doc-filter="ALL" onclick="filterDocCards('ALL', this)">
            <span>All App Guides</span>
            <span class="pill-cnt"><?= count($visibleGuides) ?></span>
          </button>
          <?php foreach ($visibleGuides as $gKey => $gDef): ?>
            <button type="button" class="company-pill" data-doc-filter="<?= e($gKey) ?>" onclick="filterDocCards('<?= e($gKey) ?>', this)">
              <span><?= e($appsCatalog[$gKey]['title'] ?? strtoupper($gKey)) ?></span>
            </button>
          <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <div class="docs-grid">
          <?php foreach ($visibleGuides as $gKey => $g):
            $iconSvg = $appSvgIcons[$gKey] ?? $appSvgIcons['demo_inventory'];
            $docFullPath = dirname(__DIR__) . '/' . ltrim(str_replace('../', '', $g['doc_file']), '/');
            $docExists = is_file($docFullPath);
          ?>
            <article class="doc-card" data-doc-key="<?= e($gKey) ?>">
              <div class="doc-card-head">
                <div class="app-icon-tile tile-<?= e($gKey) ?>"><?= $iconSvg ?></div>
                <div>
                  <h3><?= e($g['title']) ?></h3>
                  <small>Access: <?= e($g['audience']) ?></small>
                </div>
              </div>
              <p><?= e($g['summary']) ?></p>
              <ol class="doc-steps">
                <?php foreach ($g['steps'] as $stepText): ?>
                  <li><?= e($stepText) ?></li>
                <?php endforeach; ?>
              </ol>
              <div class="doc-actions">
                <?php if (isset($portals[$gKey])): ?>
                  <a href="<?= e($g['open_url']) ?>" class="doc-btn-primary">Open Application &rarr;</a>
                <?php endif; ?>
                <?php if ($docExists): ?>
                  <a href="<?= e($g['doc_file']) ?>" download class="doc-btn-outline">&#128196; <?= e($g['doc_label']) ?></a>
                <?php endif; ?>
              </div>
            </article>
          <?php endforeach; ?>
        </div>
      </div>

      <!-- =================================================================
           VIEW 4: DOWNLOAD APPS (ANDROID APK, DESKTOP EXE & iOS — ACCESS-SCOPED)
           ================================================================= -->
      <div class="portal-view <?= $activeView === 'downloads' ? 'active' : '' ?>" id="view-downloads">
        <div class="eco-welcome">
          <div>
            <h1>Download Apps (Android, Desktop &amp; iOS)</h1>
            <p>Install guides and official downloads strictly for the applications assigned to your account</p>
          </div>
          <button type="button" class="co-manage-link" style="cursor:pointer;" onclick="switchPortalView('applications')">&larr; Back to Applications</button>
        </div>

        <?php if (count($visibleDownloads) > 1): ?>
        <div class="company-filter-bar" id="dlFilterBar">
          <button type="button" class="company-pill active" data-dl-filter="ALL" onclick="filterDownloadCards('ALL', this)">
            <span>All Available Apps</span>
            <span class="pill-cnt"><?= count($visibleDownloads) ?></span>
          </button>
          <?php foreach ($visibleDownloads as $dKey => $dDef): ?>
            <button type="button" class="company-pill" data-dl-filter="<?= e($dKey) ?>" onclick="filterDownloadCards('<?= e($dKey) ?>', this)">
              <span><?= e($appsCatalog[$dKey]['title'] ?? strtoupper($dKey)) ?></span>
            </button>
          <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <div class="company-sections-wrap">
          <?php foreach ($visibleDownloads as $dKey => $dl):
            $iconSvg = $appSvgIcons[$dKey] ?? $appSvgIcons['demo_inventory'];
          ?>
            <section class="company-section dl-app-card" data-dl-key="<?= e($dKey) ?>" style="--co-accent:#1D4ED8;">
              <div class="company-section-head">
                <div class="company-head-left">
                  <div class="app-icon-tile tile-<?= e($dKey) ?>" style="width:40px;height:40px;border-radius:10px;"><?= $iconSvg ?></div>
                  <div>
                    <div class="company-section-title"><?= e($dl['title']) ?></div>
                    <div class="company-section-meta">
                      <span class="co-app-count"><?= e($dl['subtitle']) ?></span>
                    </div>
                  </div>
                </div>
              </div>

              <div style="display:grid;grid-template-columns:repeat(auto-fit, minmax(260px, 1fr));gap:14px;">
                <!-- Android -->
                <div style="background:#F8FAFC;border:1px solid #E2E8F0;border-radius:10px;padding:14px 16px;display:flex;flex-direction:column;gap:10px;">
                  <div style="display:flex;align-items:center;justify-content:space-between;">
                    <b style="font-size:13.5px;color:#0F172A;">&#129302; Android Phone / Tablet</b>
                    <span class="co-app-count" style="background:#DCFCE7;color:#166534;border-color:#86EFAC;"><?= !empty($dl['android']['is_dl']) ? 'APK File' : 'Web App' ?></span>
                  </div>
                  <ol class="doc-steps" style="font-size:12px;">
                    <?php foreach ($dl['android']['steps'] as $st): ?>
                      <li><?= e($st) ?></li>
                    <?php endforeach; ?>
                  </ol>
                  <div style="margin-top:auto;padding-top:6px;">
                    <a href="<?= e($dl['android']['url']) ?>" <?= !empty($dl['android']['is_dl']) ? 'download' : 'target="_blank"' ?> class="doc-btn-primary" style="width:100%;justify-content:center;background:#15803D;">&#8681; <?= e($dl['android']['label']) ?></a>
                  </div>
                </div>

                <!-- Windows Desktop -->
                <div style="background:#F8FAFC;border:1px solid #E2E8F0;border-radius:10px;padding:14px 16px;display:flex;flex-direction:column;gap:10px;">
                  <div style="display:flex;align-items:center;justify-content:space-between;">
                    <b style="font-size:13.5px;color:#0F172A;">&#128187; Windows Desktop</b>
                    <span class="co-code-chip" style="background:#DBEAFE;color:#1E40AF;border-color:#93C5FD;"><?= !empty($dl['desktop']['is_dl']) ? 'EXE App' : 'Desktop PWA' ?></span>
                  </div>
                  <ol class="doc-steps" style="font-size:12px;">
                    <?php foreach ($dl['desktop']['steps'] as $st): ?>
                      <li><?= e($st) ?></li>
                    <?php endforeach; ?>
                  </ol>
                  <div style="margin-top:auto;padding-top:6px;">
                    <a href="<?= e($dl['desktop']['url']) ?>" <?= !empty($dl['desktop']['is_dl']) ? 'download' : 'target="_blank"' ?> class="doc-btn-primary" style="width:100%;justify-content:center;">&#8681; <?= e($dl['desktop']['label']) ?></a>
                  </div>
                </div>

                <!-- iOS (iPhone / iPad) -->
                <div style="background:#F8FAFC;border:1px solid #E2E8F0;border-radius:10px;padding:14px 16px;display:flex;flex-direction:column;gap:10px;">
                  <div style="display:flex;align-items:center;justify-content:space-between;">
                    <b style="font-size:13.5px;color:#0F172A;">&#127822; iOS (iPhone / iPad)</b>
                    <span class="co-code-chip">Safari Home App</span>
                  </div>
                  <ol class="doc-steps" style="font-size:12px;">
                    <?php foreach ($dl['ios']['steps'] as $st): ?>
                      <li><?= e($st) ?></li>
                    <?php endforeach; ?>
                  </ol>
                  <div style="margin-top:auto;padding-top:6px;">
                    <a href="<?= e($dl['ios']['url']) ?>" target="_blank" class="doc-btn-outline" style="width:100%;justify-content:center;background:#0F172A;color:#fff;border-color:#0F172A;">&#128241; <?= e($dl['ios']['label']) ?></a>
                  </div>
                </div>
              </div>
            </section>
          <?php endforeach; ?>
        </div>
      </div>

      <?php if ($isLevel1DevAdmin): ?>
      <!-- ================================================================ -->
      <!-- VIEW 5: ISSUE REPORTS (LEVEL 1 ADMIN ONLY — PORTAL PAGE ONLY)    -->
      <!-- ================================================================ -->
      <div class="portal-view <?= $activeView === 'reports' ? 'active' : '' ?>" id="view-reports">
        <div class="section-header" style="margin-bottom:16px;">
          <div>
            <h1 style="font-size:21px;font-weight:900;color:#0F172A;margin:0 0 4px;">System Issue Reports (Level 1 Admin Only)</h1>
            <p style="font-size:13px;color:#64748B;margin:0;">Submit, track, and manage bug or QA reports across all KMC Ecosystem applications.</p>
          </div>
        </div>

        <?php if ($portalIssueFlash !== ''): ?>
          <div style="margin-bottom:14px;padding:11px 14px;border-radius:10px;background:#ECFDF5;border:1px solid #A7F3D0;color:#065F46;font-size:13px;font-weight:700;">
            &#10003; <?= e($portalIssueFlash) ?>
          </div>
        <?php endif; ?>

        <div class="dash-panel" style="margin-bottom:18px;">
          <div class="dash-panel-head">
            <h2>Submit New Issue Report</h2>
            <small>Select the application where the issue occurred</small>
          </div>
          <form method="post" action="?view=reports" enctype="multipart/form-data" style="padding:16px;display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:12px;">
            <input type="hidden" name="portal_issue_action" value="submit_issue">
            <label style="display:flex;flex-direction:column;gap:4px;font-size:12px;font-weight:700;color:#334155;">
              <span>Application *</span>
              <select name="app_name" required style="padding:8px 10px;border:1px solid #CBD5E1;border-radius:8px;font-size:13px;">
                <option value="KMC HRIS">KMC HRIS</option>
                <option value="KMC Payroll">KMC Payroll</option>
                <option value="KMC Marketing / CRM">KMC Marketing / CRM</option>
                <option value="Tire Inventory">Tire Inventory</option>
                <option value="Demo Inventory">Demo Inventory</option>
                <option value="Billing & SOA">Billing &amp; SOA</option>
                <option value="Portal Hub / Access Control">Portal Hub / Access Control</option>
                <option value="Desktop App (.exe)">Desktop App (.exe)</option>
                <option value="Android APK">Android APK</option>
                <option value="Other">Other</option>
              </select>
            </label>
            <label style="display:flex;flex-direction:column;gap:4px;font-size:12px;font-weight:700;color:#334155;">
              <span>Severity *</span>
              <select name="severity" required style="padding:8px 10px;border:1px solid #CBD5E1;border-radius:8px;font-size:13px;">
                <option value="Low">Low</option>
                <option value="Medium" selected>Medium</option>
                <option value="High">High</option>
                <option value="Critical">Critical</option>
              </select>
            </label>
            <label style="display:flex;flex-direction:column;gap:4px;font-size:12px;font-weight:700;color:#334155;grid-column:span 2;">
              <span>Issue Summary / Title *</span>
              <input type="text" name="title" required placeholder="Brief summary of the issue..." style="padding:8px 10px;border:1px solid #CBD5E1;border-radius:8px;font-size:13px;">
            </label>
            <label style="display:flex;flex-direction:column;gap:4px;font-size:12px;font-weight:700;color:#334155;grid-column:1 / -1;">
              <span>Detailed Description &amp; Steps to Reproduce *</span>
              <textarea name="description" rows="3" required placeholder="Describe what happened, expected result, and affected screen/account..." style="padding:8px 10px;border:1px solid #CBD5E1;border-radius:8px;font-size:13px;font-family:inherit;"></textarea>
            </label>
            <label style="display:flex;flex-direction:column;gap:4px;font-size:12px;font-weight:700;color:#334155;grid-column:1 / -1;">
              <span>Attach Screenshot / Image <small style="font-weight:500;color:#64748B;">(optional — PNG, JPG, WEBP, GIF, max 5 MB)</small></span>
              <input type="file" name="screenshot" accept="image/png,image/jpeg,image/webp,image/gif" style="padding:7px 10px;border:1px dashed #94A3B8;border-radius:8px;background:#F8FAFC;font-size:12.5px;">
            </label>
            <div style="grid-column:1 / -1;display:flex;justify-content:flex-end;">
              <button type="submit" class="doc-btn-primary" style="border:none;cursor:pointer;padding:9px 18px;">Submit Issue Report</button>
            </div>
          </form>
        </div>

        <div class="dash-panel">
          <div class="dash-panel-head" style="flex-wrap:wrap;gap:8px;">
            <h2>Submitted Issue Reports (<?= count($portalIssueReports) ?>)</h2>
            <div style="display:flex;gap:8px;flex-wrap:wrap;">
              <select id="portalIssueFilterApp" onchange="filterPortalIssues()" style="padding:5px 9px;border:1px solid #CBD5E1;border-radius:6px;font-size:12px;">
                <option value="">All Applications</option>
                <option value="KMC HRIS">KMC HRIS</option>
                <option value="KMC Payroll">KMC Payroll</option>
                <option value="KMC Marketing / CRM">KMC Marketing / CRM</option>
                <option value="Tire Inventory">Tire Inventory</option>
                <option value="Demo Inventory">Demo Inventory</option>
                <option value="Billing & SOA">Billing &amp; SOA</option>
                <option value="Portal Hub / Access Control">Portal Hub / Access Control</option>
                <option value="Desktop App (.exe)">Desktop App (.exe)</option>
                <option value="Android APK">Android APK</option>
                <option value="Other">Other</option>
              </select>
              <select id="portalIssueFilterStatus" onchange="filterPortalIssues()" style="padding:5px 9px;border:1px solid #CBD5E1;border-radius:6px;font-size:12px;">
                <option value="">All Statuses</option>
                <option value="Open">Open</option>
                <option value="In Progress">In Progress</option>
                <option value="Resolved">Resolved</option>
                <option value="Closed">Closed</option>
              </select>
            </div>
          </div>
          <div style="overflow-x:auto;">
            <table id="portalIssueTable" style="width:100%;border-collapse:collapse;font-size:12.5px;">
              <thead>
                <tr style="background:#F8FAFC;border-bottom:1px solid #E2E8F0;text-align:left;color:#64748B;font-size:11px;text-transform:uppercase;">
                  <th style="padding:10px 14px;">Report ID</th>
                  <th style="padding:10px 14px;">Application</th>
                  <th style="padding:10px 14px;">Severity</th>
                  <th style="padding:10px 14px;">Issue Details</th>
                  <th style="padding:10px 14px;">Reported By</th>
                  <th style="padding:10px 14px;">Status</th>
                  <th style="padding:10px 14px;text-align:right;">Action</th>
                </tr>
              </thead>
              <tbody>
                <?php if (empty($portalIssueReports)): ?>
                  <tr><td colspan="7" style="padding:24px;text-align:center;color:#64748B;">No issue reports submitted yet.</td></tr>
                <?php else: foreach ($portalIssueReports as $ir): ?>
                  <tr data-iapp="<?= e($ir['app_name']) ?>" data-istatus="<?= e($ir['status']) ?>" style="border-bottom:1px solid #F1F5F9;">
                    <td style="padding:10px 14px;white-space:nowrap;"><b><?= e($ir['report_code']) ?></b><br><small style="color:#64748B;"><?= e(date('M j, Y', strtotime((string)$ir['created_at']))) ?></small></td>
                    <td style="padding:10px 14px;"><span class="co-code-chip"><?= e($ir['app_name']) ?></span></td>
                    <td style="padding:10px 14px;">
                      <span style="padding:2px 8px;border-radius:999px;font-size:11px;font-weight:800;background:<?= ($ir['severity']==='Critical'||$ir['severity']==='High') ? '#FEE2E2;color:#B91C1C;' : '#FEF3C7;color:#B45309;' ?>"><?= e($ir['severity']) ?></span>
                    </td>
                    <td style="padding:10px 14px;">
                      <b><?= e($ir['title']) ?></b>
                      <div style="color:#475569;font-size:12px;margin-top:2px;white-space:pre-line;"><?= e($ir['description']) ?></div>
                      <?php if (!empty($ir['attachment_path'])): ?>
                        <div style="margin-top:6px;">
                          <a href="<?= e($ir['attachment_path']) ?>" target="_blank" style="display:inline-flex;align-items:center;gap:6px;text-decoration:none;color:#1D4ED8;font-size:11.5px;font-weight:700;">
                            <img src="<?= e($ir['attachment_path']) ?>" alt="Screenshot" style="width:44px;height:32px;object-fit:cover;border-radius:5px;border:1px solid #CBD5E1;">
                            <span>View Screenshot</span>
                          </a>
                        </div>
                      <?php endif; ?>
                    </td>
                    <td style="padding:10px 14px;"><?= e($ir['reported_by_name']) ?></td>
                    <td style="padding:10px 14px;">
                      <form method="post" action="?view=reports" style="margin:0;">
                        <input type="hidden" name="portal_issue_action" value="update_status">
                        <input type="hidden" name="issue_id" value="<?= (int)$ir['id'] ?>">
                        <select name="status" onchange="this.form.submit()" style="padding:4px 8px;border:1px solid #CBD5E1;border-radius:6px;font-size:12px;font-weight:700;">
                          <?php foreach (['Open','In Progress','Resolved','Closed'] as $stOpt): ?>
                            <option value="<?= $stOpt ?>" <?= $ir['status']===$stOpt?'selected':'' ?>><?= $stOpt ?></option>
                          <?php endforeach; ?>
                        </select>
                      </form>
                    </td>
                    <td style="padding:10px 14px;text-align:right;">
                      <form method="post" action="?view=reports" style="margin:0;" onsubmit="return confirm('Delete issue report <?= e($ir['report_code']) ?>?');">
                        <input type="hidden" name="portal_issue_action" value="delete_issue">
                        <input type="hidden" name="issue_id" value="<?= (int)$ir['id'] ?>">
                        <button type="submit" style="padding:4px 9px;border-radius:6px;border:1px solid #FECACA;background:#FEF2F2;color:#B91C1C;font-size:11.5px;font-weight:700;cursor:pointer;">Delete</button>
                      </form>
                    </td>
                  </tr>
                <?php endforeach; endif; ?>
              </tbody>
            </table>
          </div>
        </div>
      </div>
      <?php endif; ?>

    </main>
  </div>

  <script>
    function switchPortalView(viewName) {
      ['dashboard', 'applications', 'docs', 'downloads', 'reports'].forEach(function(v) {
        var el = document.getElementById('view-' + v);
        if (el) el.classList.toggle('active', v === viewName);
      });
      var navMap = { dashboard: 'navDashboard', applications: 'navApplications', docs: 'navDocs', downloads: 'navDownloads', reports: 'navReports' };
      Object.keys(navMap).forEach(function(k) {
        var a = document.getElementById(navMap[k]);
        if (a) a.classList.toggle('active', k === viewName);
      });
      document.getElementById('ecoSidebar').classList.remove('open');
      document.getElementById('ecoBackdrop').classList.remove('open');
      if (window.history && window.history.replaceState) {
        var url = new URL(window.location.href);
        url.searchParams.set('view', viewName);
        window.history.replaceState({}, '', url.toString());
      }
      window.scrollTo({ top: 0, behavior: 'smooth' });
    }

    function filterPortalIssues() {
      var app = document.getElementById('portalIssueFilterApp')?.value || '';
      var st  = document.getElementById('portalIssueFilterStatus')?.value || '';
      document.querySelectorAll('#portalIssueTable tbody tr[data-iapp]').forEach(function(tr) {
        var okA = !app || tr.getAttribute('data-iapp') === app;
        var okS = !st  || tr.getAttribute('data-istatus') === st;
        tr.style.display = (okA && okS) ? '' : 'none';
      });
    }

    function filterDownloadCards(appKey, btn) {
      document.querySelectorAll('#dlFilterBar .company-pill').forEach(function(p) {
        p.classList.remove('active');
      });
      if (btn) btn.classList.add('active');
      document.querySelectorAll('.dl-app-card').forEach(function(card) {
        if (appKey === 'ALL' || card.getAttribute('data-dl-key') === appKey) {
          card.style.display = '';
        } else {
          card.style.display = 'none';
        }
      });
    }

    function openAppGuide(appKey) {
      switchPortalView('docs');
      var targetBtn = document.querySelector('#docFilterBar .company-pill[data-doc-filter="' + appKey + '"]');
      filterDocCards(appKey, targetBtn);
    }

    function filterCompanySection(companyKey, btn) {
      document.querySelectorAll('#companyFilterBar .company-pill').forEach(function(p) {
        p.classList.remove('active');
      });
      if (btn) btn.classList.add('active');
      document.querySelectorAll('#view-applications .company-section').forEach(function(sec) {
        if (companyKey === 'ALL' || sec.getAttribute('data-company-key') === companyKey) {
          sec.style.display = '';
        } else {
          sec.style.display = 'none';
        }
      });
    }

    function filterDocCards(appKey, btn) {
      document.querySelectorAll('#docFilterBar .company-pill').forEach(function(p) {
        p.classList.remove('active');
      });
      if (btn) btn.classList.add('active');
      document.querySelectorAll('.doc-card').forEach(function(card) {
        if (appKey === 'ALL' || card.getAttribute('data-doc-key') === appKey) {
          card.style.display = '';
        } else {
          card.style.display = 'none';
        }
      });
    }
  </script>

  <!-- Support Modal -->
  <div class="support-modal-bg" id="supportModalBg" onclick="if(event.target===this)this.style.display='none';">
    <div class="support-modal">
      <h3>KMC Ecosystem Support</h3>
      <p>
        Need access to another KMC portal or assistance with your account?<br><br>
        Contact HR / System Administrator at <b>admin@kmcastillo.com</b>.<br>
        Signed in as: <b><?=e($u['email'] ?? '')?></b>
      </p>
      <button type="button" class="support-close" onclick="document.getElementById('supportModalBg').style.display='none';">Close</button>
    </div>
  </div>
  <script defer src="../shared/kmc_telemetry.js"></script>
</body>
</html>
