<?php
require __DIR__.'/config.php';
date_default_timezone_set('Asia/Manila');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');
$u = require_login();
if (!empty($u['must_change_password'])) {
    header('Location: change_password.php');
    exit;
}

// Retrieve employee profile safely (supports both MySQL & session profile)
$me = null;
$docs = [];
$empId = 0;
try {
    $empId = is_hr($u) && isset($_GET['emp_id']) ? (int)$_GET['emp_id'] : own_employee_id($u);
    if ($empId > 0) {
        $s = db()->prepare('SELECT * FROM employees WHERE id = ?');
        $s->execute([$empId]);
        $me = $s->fetch();
    }
} catch (Throwable $e) {
    $me = null;
}

$hasProfile = (bool)$me;
if (!$me) {
    if (!empty($u['is_tire_dev']) || strtoupper(trim((string)($u['code'] ?? ''))) === 'DEV-ADMIN') {
        // Standalone Developer / Super_Admin profile (not linked to any HRIS employee record)
        $me = [
            'id' => 0,
            'employee_code' => 'DEV-ADMIN',
            'full_name' => $u['name'] ?? 'System Developer',
            'birthday' => '',
            'civil_status' => '—',
            'address' => 'System Administration (No HRIS Employee Record)',
            'phone' => '—',
            'email' => $u['email'] ?? '',
            'emergency_contact' => '—',
            'emergency_phone' => '—',
            'profile_picture' => null,
            'sss' => '—',
            'philhealth' => '—',
            'pag_ibig' => '—',
            'tin' => '—',
            'date_hired' => '',
            'employment_status' => 'System Admin',
            'position' => $u['position'] ?? 'Level 1 Developer Admin',
            'department' => $u['department'] ?? 'System Administration',
            'supervisor' => '—',
            'work_schedule' => 'Full System Access',
            'regularization_date' => '',
        ];
    } else {
        // Fallback if employee record is not linked yet (aligned with Org Chart)
        $orgFallback = kmc_resolve_org_chart_department($u['name'] ?? '', $u['email'] ?? '', $u['code'] ?? '');
        $me = [
            'id' => 0,
            'employee_code' => $u['code'] ?? 'KMC-008',
            'full_name' => $u['name'] ?? 'Maria Dela Cruz',
            'birthday' => '1995-04-15',
            'civil_status' => 'Single',
            'address' => '262 General Luna, Malabon City, Metro Manila',
            'phone' => '+63 917 800 0001',
            'email' => $u['email'] ?? 'maria@kmcastillo.com',
            'emergency_contact' => 'Juan Dela Cruz',
            'emergency_phone' => '+63 917 800 0002',
            'profile_picture' => null,
            'sss' => '33-1234567-8',
            'philhealth' => '12-345678901-2',
            'pag_ibig' => '1234-5678-9012',
            'tin' => '123-456-789-000',
            'date_hired' => '2022-04-15',
            'employment_status' => 'Active',
            'position' => $orgFallback['position'] ?? ($u['designation'] ?? 'Bookkeeper'),
            'department' => $orgFallback['department'] ?? ($u['team'] ?? 'Accounting Department'),
            'supervisor' => 'Kenneth Castillo',
            'work_schedule' => 'Monday–Friday, 8:00 AM–5:00 PM',
            'regularization_date' => '2022-10-15',
        ];
    }
} else {
    // Ensure department and designation are populated accurately based on Organization Chart
    if (empty($me['department']) || $me['department'] === 'Unassigned') {
        $orgSync = kmc_resolve_org_chart_department($me['full_name'] ?? '', $me['email'] ?? '', $me['employee_code'] ?? '');
        $me['department'] = $orgSync['department'];
        if (empty($me['position']) || $me['position'] === 'Employee') {
            $me['position'] = $orgSync['position'];
        }
    }
}

$profilePhoto = 'assets/images/logo.png';
$photo = (string)($me['profile_picture'] ?? '');
if ($photo !== '' && profile_photo_mime($photo)) {
    $profilePhoto = 'profile-photo.php?id='.(int)$me['id'].'&v='.urlencode($photo);
} elseif (preg_match('~\Aassets/images/[a-zA-Z0-9_.-]+\z~', $photo) && is_file(__DIR__.'/'.$photo)) {
    $profilePhoto = $photo;
}

// Compute Initials for Avatar
$names = explode(' ', trim($me['full_name']));
$initials = '';
foreach (array_slice($names, 0, 2) as $n) {
    if (!empty($n)) $initials .= strtoupper($n[0]);
}
if (!$initials) $initials = 'MD';

// First Name for Greeting
$firstName = $names[0] ?: 'Maria';

// Fetch 201 documents (with optional expiry date column — HRIS-G7)
try {
    $colChk = db()->query("SHOW COLUMNS FROM `documents` LIKE 'expires_at'")->fetch();
    if (!$colChk) db()->exec("ALTER TABLE `documents` ADD COLUMN `expires_at` DATE NULL AFTER `uploaded_by`");
    $s = db()->prepare('SELECT id, category, original_name, file_size, uploaded_at, expires_at FROM documents WHERE employee_id = ? ORDER BY uploaded_at DESC');
    $s->execute([$me['id'] ?? 0]);
    $docs = $s->fetchAll();
} catch (Throwable $e) {
    $docs = [];
}

$requirements = [
    'Resume and Employment Contract',
    'Government IDs',
    'NBI Clearance',
    'Diploma / Transcript',
    'Job Description',
    'Regularization Documents',
    'Training Certificates',
    'Performance Evaluations',
    'Other HR Documents'
];

$done = array_unique(array_column($docs, 'category'));
$completion = count($requirements) > 0 ? (int)round(count($done) / count($requirements) * 100) : 0;
$trainingDocs = array_values(array_filter($docs, fn($d) => $d['category'] === 'Training Certificates'));
$vaultDocs = array_values(array_filter($docs, fn($d) => in_array($d['category'], ['Resume and Employment Contract', 'Government IDs', 'NBI Clearance', 'Regularization Documents', 'Other HR Documents'], true)));

$employees = [];
$logs = [];
if (is_hr($u)) {
    try {
        $employees = db()->query('SELECT e.*, u.role, COUNT(d.id) as document_count FROM employees e LEFT JOIN users u ON u.id = e.user_id LEFT JOIN documents d ON d.employee_id = e.id GROUP BY e.id ORDER BY e.full_name')->fetchAll();
        $logs = db()->query('SELECT l.*, u.email as actor_email FROM activity_logs l JOIN users u ON u.id = l.actor_id ORDER BY l.created_at DESC LIMIT 30')->fetchAll();
    } catch (Throwable $e) {
        $employees = [];
        $logs = [];
    }
}

// Company announcements and employee-awareness tracking.
$announcementUserId = 0;
$announcementRows = [];
$announcementStaff = [];
$announcementConfirmations = [];
$announcementUnread = 0;
try {
    $s = db()->prepare('SELECT id FROM users WHERE email = ? AND is_active = 1');
    $s->execute([$u['email']]);
    $announcementUserId = (int)$s->fetchColumn();
    if (!$announcementUserId) $announcementUserId = (int)$u['id'];

    $s = db()->prepare("SELECT a.*, COALESCE(e.full_name, creator.email) creator_name, mine.confirmed_at my_confirmed_at FROM announcements a JOIN users creator ON creator.id = a.created_by LEFT JOIN employees e ON e.user_id = creator.id LEFT JOIN announcement_confirmations mine ON mine.announcement_id = a.id AND mine.user_id = ? WHERE a.is_active = 1 AND (a.expires_at IS NULL OR a.expires_at > NOW()) ORDER BY a.created_at DESC");
    $s->execute([$announcementUserId]);
    $announcementRows = $s->fetchAll();
    foreach ($announcementRows as $announcement) if (empty($announcement['my_confirmed_at'])) $announcementUnread++;

    if (is_hr($u)) {
        $announcementStaff = db()->query("SELECT usr.id, emp.employee_code, emp.full_name, emp.department, emp.position FROM users usr JOIN employees emp ON emp.user_id = usr.id WHERE usr.is_active = 1 ORDER BY emp.full_name")->fetchAll();
        foreach (db()->query('SELECT announcement_id, user_id, confirmed_at FROM announcement_confirmations')->fetchAll() as $confirmation) {
            $announcementConfirmations[(int)$confirmation['announcement_id']][(int)$confirmation['user_id']] = $confirmation['confirmed_at'];
        }
    }
} catch (Throwable $e) {
    $announcementRows = [];
}

// Employee client-visit time records captured with device geolocation.
$clientVisits = [];
$activeClientVisit = null;
try {
    if ($announcementUserId > 0) {
        $s = db()->prepare('SELECT * FROM client_visits WHERE user_id = ? ORDER BY time_in DESC LIMIT 50');
        $s->execute([$announcementUserId]);
        $clientVisits = $s->fetchAll();
        foreach ($clientVisits as $visit) if (empty($visit['time_out'])) { $activeClientVisit = $visit; break; }
    }
} catch (Throwable $e) {
    $clientVisits = [];
}

// Employee Overtime (OT) requests
$overtimeRequests = [];
$totalOtHours = 0.0;
$approvedOtHours = 0.0;
$pendingOtHours = 0.0;
try {
    if ($announcementUserId > 0) {
        $s = db()->prepare('SELECT * FROM overtime_requests WHERE user_id = ? ORDER BY ot_date DESC, created_at DESC LIMIT 50');
        $s->execute([$announcementUserId]);
        $overtimeRequests = $s->fetchAll();
        foreach ($overtimeRequests as $ot) {
            $hrs = (float)$ot['ot_hours'];
            $totalOtHours += $hrs;
            if ($ot['status'] === 'Approved') $approvedOtHours += $hrs;
            elseif ($ot['status'] === 'Pending') $pendingOtHours += $hrs;
        }
    }
} catch (Throwable $e) {
    $overtimeRequests = [];
}

// HR/Admin OT Approval Queue (HRIS-G1), Live Leave Management (HRIS-G2), Daily Office DTR (HRIS-G3), Probation Watchlist (HRIS-G6)
$allOtRequests = [];
$myLeaveBal = ['vl_balance' => 10.0, 'sl_balance' => 10.0, 'el_balance' => 0.0, 'vl_used' => 0.0, 'sl_used' => 0.0, 'el_used' => 0.0];
$myLeaveRequests = [];
$allLeaveRequests = [];
$allEmployeeLeaveBalances = [];
$myDtrLogs = [];
$todayDtr = null;
$probationaryWatchlist = [];
$issueReports = [];

try {
    $pdoInit = db();
    $pdoInit->exec("
        CREATE TABLE IF NOT EXISTS leave_balances (
            employee_id INT NOT NULL PRIMARY KEY,
            vl_balance DECIMAL(5,1) NOT NULL DEFAULT 10.0,
            sl_balance DECIMAL(5,1) NOT NULL DEFAULT 10.0,
            el_balance DECIMAL(5,1) NOT NULL DEFAULT 0.0,
            vl_used DECIMAL(5,1) NOT NULL DEFAULT 0.0,
            sl_used DECIMAL(5,1) NOT NULL DEFAULT 0.0,
            el_used DECIMAL(5,1) NOT NULL DEFAULT 0.0,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
    $pdoInit->exec("
        CREATE TABLE IF NOT EXISTS leave_requests (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            employee_id INT NOT NULL,
            leave_type ENUM('VL','SL','EL') NOT NULL DEFAULT 'VL',
            start_date DATE NOT NULL,
            end_date DATE NOT NULL,
            days DECIMAL(5,1) NOT NULL DEFAULT 1.0,
            reason VARCHAR(500) NOT NULL,
            status ENUM('Pending','Approved','Rejected') NOT NULL DEFAULT 'Pending',
            reviewed_by VARCHAR(120) NULL,
            reviewed_at DATETIME NULL,
            admin_remarks VARCHAR(255) NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
    $pdoInit->exec("
        CREATE TABLE IF NOT EXISTS daily_dtr_logs (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            employee_id INT NOT NULL,
            work_date DATE NOT NULL,
            time_in DATETIME NOT NULL,
            time_out DATETIME NULL,
            late_mins INT NOT NULL DEFAULT 0,
            hours_worked DECIMAL(5,2) NOT NULL DEFAULT 0.00,
            remarks VARCHAR(255) NULL,
            entry_source VARCHAR(20) NOT NULL DEFAULT 'clock',
            is_manual TINYINT(1) NOT NULL DEFAULT 0,
            entered_by INT NULL,
            entered_by_name VARCHAR(120) NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_dtr_user_date (user_id, work_date)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $myEmpId = (int)($me['id'] ?? 0);
    if ($myEmpId > 0) {
        $pdoInit->prepare('INSERT IGNORE INTO leave_balances (employee_id, vl_balance, sl_balance, el_balance) VALUES (?, 10.0, 10.0, 0.0)')->execute([$myEmpId]);
        $stB = $pdoInit->prepare('SELECT * FROM leave_balances WHERE employee_id = ? LIMIT 1');
        $stB->execute([$myEmpId]);
        $bRow = $stB->fetch();
        if ($bRow) $myLeaveBal = $bRow;

        $stL = $pdoInit->prepare('SELECT * FROM leave_requests WHERE employee_id = ? ORDER BY created_at DESC LIMIT 30');
        $stL->execute([$myEmpId]);
        $myLeaveRequests = $stL->fetchAll();
    }

    if ($announcementUserId > 0) {
        $stD = $pdoInit->prepare('SELECT * FROM daily_dtr_logs WHERE user_id = ? ORDER BY work_date DESC LIMIT 30');
        $stD->execute([$announcementUserId]);
        $myDtrLogs = $stD->fetchAll();
        $todayDate = date('Y-m-d');
        foreach ($myDtrLogs as $dl) {
            if ($dl['work_date'] === $todayDate) { $todayDtr = $dl; break; }
        }
    }

    if (is_hr($u)) {
        $allOtRequests = $pdoInit->query("
            SELECT o.*, COALESCE(e.full_name, u.email) AS employee_name, COALESCE(e.employee_code, '') AS employee_code, COALESCE(e.department, '') AS department
            FROM overtime_requests o
            LEFT JOIN employees e ON e.id = o.employee_id OR e.user_id = o.user_id
            LEFT JOIN users u ON u.id = o.user_id
            ORDER BY FIELD(o.status, 'Pending', 'Approved', 'Rejected'), o.ot_date DESC, o.id DESC
            LIMIT 50
        ")->fetchAll();

        $allLeaveRequests = $pdoInit->query("
            SELECT l.*, COALESCE(e.full_name, u.email) AS employee_name, COALESCE(e.employee_code, '') AS employee_code
            FROM leave_requests l
            LEFT JOIN employees e ON e.id = l.employee_id
            LEFT JOIN users u ON u.id = l.user_id
            ORDER BY FIELD(l.status, 'Pending', 'Approved', 'Rejected'), l.created_at DESC
            LIMIT 50
        ")->fetchAll();

        foreach ($employees as $empRowCheck) {
            if (strtolower((string)($empRowCheck['employment_status'] ?? '')) === 'probationary') {
                $hiredTs = strtotime((string)($empRowCheck['date_hired'] ?: date('Y-m-d')));
                $monthsElapsed = max(0, round((time() - $hiredTs) / (30.4375 * 86400), 1));
                $empRowCheck['months_elapsed'] = $monthsElapsed;
                $empRowCheck['due_reg_date'] = date('Y-m-d', strtotime('+6 months', $hiredTs));
                $probationaryWatchlist[] = $empRowCheck;
            }
        }

        // Load all employees with their live VL/SL leave balances for HR/Admin adjustment
        $allEmployeeLeaveBalances = $pdoInit->query("
            SELECT e.id, e.employee_code, e.full_name, e.department,
                   COALESCE(lb.vl_balance, 10.0) AS vl_balance,
                   COALESCE(lb.sl_balance, 10.0) AS sl_balance,
                   COALESCE(lb.vl_used, 0.0) AS vl_used,
                   COALESCE(lb.sl_used, 0.0) AS sl_used
            FROM employees e
            LEFT JOIN leave_balances lb ON lb.employee_id = e.id
            ORDER BY e.employee_code ASC
        ")->fetchAll();
    }

    if (is_admin($u)) {
        // Issue Reports moved exclusively to Portal Hub (portal_select.php)
    }
} catch (Throwable $eInit) {}
$totalLeaveAvailable = (float)$myLeaveBal['vl_balance'] + (float)$myLeaveBal['sl_balance'];

// Load live Leave & DTR Notifications for topbar bell (with Check All support)
$myNotifications = [];
$unreadNotifCount = 0;
try {
    $pdoN = db();
    $pdoN->exec("
        CREATE TABLE IF NOT EXISTS hris_notifications (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            category VARCHAR(40) NOT NULL DEFAULT 'leave',
            title VARCHAR(180) NOT NULL,
            message VARCHAR(500) NOT NULL,
            is_read TINYINT(1) NOT NULL DEFAULT 0,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_notif_user_read (user_id, is_read)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
    if ($announcementUserId > 0) {
        $stN = $pdoN->prepare('SELECT * FROM hris_notifications WHERE user_id = ? ORDER BY is_read ASC, created_at DESC LIMIT 30');
        $stN->execute([$announcementUserId]);
        $myNotifications = $stN->fetchAll();
        foreach ($myNotifications as $nf) {
            if (empty($nf['is_read'])) $unreadNotifCount++;
        }
    }
} catch (Throwable $eNotif) {}

// Dynamic & Editable Company Holidays / Upcoming Events (MySQL company_holidays)
$companyHolidays = [];
$upcomingEvents = [];
try {
    $pdoHol = db();
    $pdoHol->exec("
        CREATE TABLE IF NOT EXISTS company_holidays (
            id INT AUTO_INCREMENT PRIMARY KEY,
            holiday_date DATE NOT NULL,
            name VARCHAR(160) NOT NULL,
            classification ENUM('Regular Holiday','Special Non-Working','Company Event') NOT NULL DEFAULT 'Regular Holiday',
            time_note VARCHAR(80) NULL,
            created_by INT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_holiday_date (holiday_date)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
    if ((int)$pdoHol->query('SELECT COUNT(*) FROM company_holidays')->fetchColumn() === 0) {
        $yr = (int)date('Y');
        $insH = $pdoHol->prepare('INSERT INTO company_holidays (holiday_date, name, classification, time_note) VALUES (?, ?, ?, ?)');
        foreach ([
            ["{$yr}-11-30", 'Bonifacio Day', 'Regular Holiday', 'All Day'],
            ["{$yr}-12-08", 'Feast of Immaculate Conception', 'Special Non-Working', 'All Day'],
            ["{$yr}-12-25", 'Christmas Day', 'Regular Holiday', 'All Day'],
            ["{$yr}-12-30", 'Rizal Day', 'Regular Holiday', 'All Day'],
        ] as $seedH) {
            $insH->execute($seedH);
        }
    }
    $companyHolidays = $pdoHol->query('SELECT * FROM company_holidays ORDER BY holiday_date ASC')->fetchAll();
    $stUp = $pdoHol->prepare('SELECT * FROM company_holidays WHERE holiday_date >= CURDATE() ORDER BY holiday_date ASC LIMIT 4');
    $stUp->execute();
    $upcomingEvents = $stUp->fetchAll();
} catch (Throwable $eHol) {}

$displayDate = date('D, M j, Y');

// DTR Cutoff Calendar & Missing Past-Date Detector (1st Cutoff: 1-15, 2nd Cutoff: 16-End of Month)
$dtrYm = preg_match('/^\d{4}-\d{2}$/', (string)($_GET['dtr_ym'] ?? '')) ? (string)$_GET['dtr_ym'] : date('Y-m');
$defaultCutoff = ((int)date('j') <= 15) ? '1' : '2';
$dtrCutoff = in_array((string)($_GET['dtr_cutoff'] ?? ''), ['1', '2'], true) ? (string)$_GET['dtr_cutoff'] : $defaultCutoff;
$dtrLastDay = (int)date('t', strtotime($dtrYm . '-01'));
$dtrStartDay = ($dtrCutoff === '1') ? 1 : 16;
$dtrEndDay   = ($dtrCutoff === '1') ? 15 : $dtrLastDay;
$dtrCutoffStart = sprintf('%s-%02d', $dtrYm, $dtrStartDay);
$dtrCutoffEnd   = sprintf('%s-%02d', $dtrYm, $dtrEndDay);
$dtrCutoffLabel = date('M', strtotime($dtrCutoffStart)) . " {$dtrStartDay}–{$dtrEndDay}, " . date('Y', strtotime($dtrCutoffStart)) . ($dtrCutoff === '1' ? ' (1st Cutoff)' : ' (2nd Cutoff)');

$dtrByDate = [];
try {
    if ($announcementUserId > 0) {
        $stCalD = db()->prepare('SELECT * FROM daily_dtr_logs WHERE user_id = ? AND work_date BETWEEN ? AND ?');
        $stCalD->execute([$announcementUserId, $dtrCutoffStart, $dtrCutoffEnd]);
        foreach ($stCalD->fetchAll() as $dr) {
            $dtrByDate[(string)$dr['work_date']] = $dr;
        }
    }
} catch (Throwable $eCalD) {}

$leaveByDate = [];
foreach ($myLeaveRequests as $lrItem) {
    if (($lrItem['status'] ?? '') === 'Rejected') continue;
    $ls = strtotime((string)$lrItem['start_date']);
    $le = strtotime((string)$lrItem['end_date']);
    if ($ls && $le) {
        for ($ts = $ls; $ts <= $le; $ts += 86400) {
            $leaveByDate[date('Y-m-d', $ts)] = $lrItem;
        }
    }
}
$holidayByDate = [];
foreach ($companyHolidays as $chItem) {
    $holidayByDate[(string)$chItem['holiday_date']] = (string)$chItem['name'];
}

$missingDtrDates = [];
$todayYmd = date('Y-m-d');
for ($dNum = $dtrStartDay; $dNum <= $dtrEndDay; $dNum++) {
    $dStr = sprintf('%s-%02d', $dtrYm, $dNum);
    if ($dStr >= $todayYmd) continue; // Only check past dates
    $dow = (int)date('N', strtotime($dStr)); // 1=Mon..7=Sun
    if ($dow >= 6) continue; // Skip Sat/Sun
    if (isset($holidayByDate[$dStr])) continue;
    if (isset($leaveByDate[$dStr])) continue;
    $log = $dtrByDate[$dStr] ?? null;
    if (!$log) {
        $missingDtrDates[$dStr] = 'No Time In / Out & no leave filed';
    } elseif (empty($log['time_out'])) {
        $missingDtrDates[$dStr] = 'Missing Time Out (clocked in ' . date('g:i A', strtotime((string)$log['time_in'])) . ')';
    }
}
$totalBellAlerts = $unreadNotifCount + count($missingDtrDates);

// Live Editable Enterprise Client Portfolio (MySQL enterprise_clients)
$clients = kmc_hris_get_clients();
$totalClientCount   = count($clients);
$activeClientCount  = 0;
$healthyClientCount = 0;
$reviewClientCount  = 0;
$uptimeSum          = 0.0;
$uptimeNumCount     = 0;
foreach ($clients as $cItem) {
    $st = (string)($cItem['status'] ?? 'Healthy');
    if ($st !== 'Inactive') $activeClientCount++;
    if ($st === 'Healthy') $healthyClientCount++;
    elseif ($st === 'Review Needed') $reviewClientCount++;
    if (preg_match('/([0-9]+(?:\.[0-9]+)?)/', (string)($cItem['uptime'] ?? ''), $um)) {
        $uptimeSum += (float)$um[1];
        $uptimeNumCount++;
    }
}
$avgClientUptime = $uptimeNumCount > 0 ? number_format($uptimeSum / $uptimeNumCount, 2) . '%' : '100.00%';
$activeClientPct = $totalClientCount > 0 ? (int)round(($activeClientCount / $totalClientCount) * 100) : 0;
?>
<!DOCTYPE html>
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
  <meta name="csrf-token" content="<?=csrf()?>">
  <title>KM Castillo Eco System — Enterprise HRIS</title>
  <link rel="stylesheet" href="assets/style.css?v=<?=filemtime(__DIR__.'/assets/style.css')?>">
  <link rel="stylesheet" href="assets/announcements.css">
  <link rel="stylesheet" href="assets/attendance.css">
  <style>
    @media all and (display-mode: standalone) {
      body { padding-top: env(safe-area-inset-top); -webkit-tap-highlight-color: transparent; overscroll-behavior-y: none; }
      .topbar, .mobile-header { padding-top: max(10px, env(safe-area-inset-top)); }
    }
  </style>
</head>
<body>
<div class="app-layout">

  <!-- Left Sidebar Navigation matching Tire Inventory & Screenshot -->
  <aside class="sidebar" id="appSidebar">
    <div class="sidebar-header">
      <a class="logo-wrap" href="#" data-view="view-executive-overview" title="KM Castillo ECOSYSTEM">
        <img src="assets/images/KenLogo_white.png" alt="KM Castillo Logo">
        <div class="logo-text">
          <b>KMC ECOSYSTEM</b>
          <small>KMC HRIS<br><span style="color:#94a3b8;font-size:10px;font-weight:500;letter-spacing:normal;text-transform:none;">Employee Portal</span></small>
        </div>
      </a>
      <button class="mobile-close-btn" id="sidebarCloseBtn" aria-label="Close menu">&times;</button>
    </div>

    <nav class="nav-links">
      <!-- 1. Dashboard -->
      <a class="nav-link-item active" href="#" data-view="view-executive-overview">
        <svg viewBox="0 0 24 24"><path d="M10 20v-6h4v6h5v-8h3L12 3 2 12h3v8z"/></svg>
        <span>Dashboard</span>
      </a>

      <!-- 2. My Profile -->
      <a class="nav-link-item" href="#" data-view="view-personal-info">
        <svg viewBox="0 0 24 24"><path d="M12 12c2.21 0 4-1.79 4-4s-1.79-4-4-4-4 1.79-4 4 1.79 4 4 4zm0 2c-2.67 0-8 1.34-8 4v2h16v-2c0-2.66-5.33-4-8-4z"/></svg>
        <span>My Profile</span>
      </a>

      <!-- 3. My 201 File -->
      <a class="nav-link-item" href="#" data-view="view-digital-201">
        <svg viewBox="0 0 24 24"><path d="M10 4H4c-1.1 0-1.99.9-1.99 2L2 18c0 1.1.9 2 2 2h16c1.1 0 2-.9 2-2V8c0-1.1-.9-2-2-2h-8l-2-2z"/></svg>
        <span>My 201 File</span>
      </a>

      <!-- 4. Government IDs -->
      <a class="nav-link-item" href="#" data-view="view-government-ids">
        <svg viewBox="0 0 24 24"><path d="M19 3H5c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h14c1.1 0 2-.9 2-2V5c0-1.1-.9-2-2-2zm-7 3c1.66 0 3 1.34 3 3s-1.34 3-3 3-3-1.34-3-3 1.34-3 3-3zm6 12H6v-1c0-2 4-3.1 6-3.1s6 1.1 6 3.1v1z"/></svg>
        <span>Government IDs</span>
      </a>

      <!-- 5. Leave Management -->
      <a class="nav-link-item" href="#" data-view="view-leave-balances">
        <svg viewBox="0 0 24 24"><path d="M19 4h-1V2h-2v2H8V2H6v2H5c-1.11 0-1.99.9-1.99 2L3 20c0 1.1.89 2 2 2h14c1.1 0 2-.9 2-2V6c0-1.1-.9-2-2-2zm0 16H5V10h14v10zm0-12H5V6h14v2z"/></svg>
        <span>Leave Management</span>
      </a>

      <!-- 6. Attendance (DTR) -->
      <a class="nav-link-item" href="#" data-view="view-time-in-out">
        <svg viewBox="0 0 24 24"><path d="M11.99 2C6.47 2 2 6.48 2 12s4.47 10 9.99 10C17.52 22 22 17.52 22 12S17.52 2 11.99 2zM12 20c-4.42 0-8-3.58-8-8s3.58-8 8-8 8 3.58 8 8-3.58 8-8 8zm.5-13H11v6l5.25 3.15.75-1.23-4.5-2.67z"/></svg>
        <span>Attendance (DTR)</span>
      </a>

      <!-- 7. Request for OT (All Employees & Admins) -->
      <a class="nav-link-item" href="#" data-view="view-request-ot">
        <svg viewBox="0 0 24 24"><path d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm0 18c-4.41 0-8-3.59-8-8s3.59-8 8-8 8 3.59 8 8-3.59 8-8 8zm.5-13H11v6l5.2 3.2.8-1.3-4.5-2.7V7z"/></svg>
        <span>Request for OT</span>
      </a>

      <!-- 8. Payslips -->
      <a class="nav-link-item" href="#" data-view="view-digital-payslips">
        <svg viewBox="0 0 24 24"><path d="M19 3H5c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h14c1.1 0 2-.9 2-2V5c0-1.1-.9-2-2-2zm-5 14H7v-2h7v2zm3-4H7v-2h10v2zm0-4H7V7h10v2z"/></svg>
        <span>Payslips</span>
      </a>

      <!-- 9. Training & Certifications -->
      <a class="nav-link-item" href="#" data-view="view-trainings-certs">
        <svg viewBox="0 0 24 24"><path d="M12 3L1 9l11 6 9-4.91V17h2V9L12 3zm0 13.5L5 12.67V17c0 3.86 3.14 7 7 7s7-3.14 7-7v-4.33l-7 3.83z"/></svg>
        <span>Training & Certifications</span>
      </a>

      <!-- 10. Announcements -->
      <a class="nav-link-item" href="#" data-view="view-announcements-feed">
        <svg viewBox="0 0 24 24"><path d="M20 2H4c-1.1 0-1.99.9-1.99 2L2 22l4-4h14c1.1 0 2-.9 2-2V4c0-1.1-.9-2-2-2zm-2 12H6v-2h12v2zm0-3H6V9h12v2zm0-3H6V6h12v2z"/></svg>
        <span>Announcements</span>
      </a>

      <?php
        $hrisEffApps = ['payroll' => is_hr($u), 'crm' => is_marketing_team($u), 'billing' => true];
        $acHelperPath = __DIR__ . '/../shared/access_control_helper.php';
        if (is_file($acHelperPath)) {
            require_once $acHelperPath;
            if (function_exists('kmc_ac_load_store') && function_exists('kmc_ac_effective_apps')) {
                try {
                    $acStoreNav = kmc_ac_load_store(db());
                    $effNav = kmc_ac_effective_apps($u, $acStoreNav);
                    $hrisEffApps['payroll'] = !empty($effNav['payroll']);
                    $hrisEffApps['crm']     = !empty($effNav['crm']);
                    $hrisEffApps['billing'] = !array_key_exists('billing', $effNav) || !empty($effNav['billing']);
                } catch (Throwable $e) {}
            }
        }
      ?>
      <div class="nav-section-label">CONNECTED SYSTEMS</div>
      <a class="nav-link-item" href="portal_select.php" style="color:#10b981; font-weight:700;">
        <svg viewBox="0 0 24 24" style="fill:#10b981;" aria-hidden="true"><path d="M6.99 11L3 15l3.99 4v-3H14v-2H6.99v-3zM21 9l-3.99-4v3H10v2h7.01v3L21 9z"/></svg>
        <span>Switch Portal</span>
      </a>
      <?php if(!empty($hrisEffApps['payroll'])): ?>
      <a class="nav-link-item" href="../KMC_Payroll/index.php" style="color:#38bdf8; font-weight:700;">
        <svg viewBox="0 0 24 24" style="fill:#38bdf8;" aria-hidden="true"><path d="M20 4H4c-1.11 0-1.99.89-1.99 2L2 18c0 1.11.89 2 2 2h16c1.11 0 2-.89 2-2V6c0-1.11-.89-2-2-2zm0 14H4v-6h16v6zm0-10H4V6h16v2z"/></svg>
        <span>Payroll System</span>
      </a>
      <?php endif; ?>
      <?php if(!empty($hrisEffApps['crm'])): ?>
      <a class="nav-link-item" href="../CRM_and_Proposal_Pipeline/index.php" style="color:#10b981; font-weight:700;">
        <svg viewBox="0 0 24 24" style="fill:#10b981;" aria-hidden="true"><path d="M18 11v2h4v-2h-4zm-2 6.61c.96.71 2.21 1.65 3.2 2.39.4-.53.8-1.07 1.2-1.6-.99-.74-2.24-1.68-3.2-2.4-.4.54-.8 1.08-1.2 1.61zM20.4 5.6c-.4-.53-.8-1.07-1.2-1.6-.99.74-2.24 1.68-3.2 2.4.4.53.8 1.07 1.2 1.6.96-.72 2.21-1.65 3.2-2.4zM4 9c-1.1 0-2 .9-2 2v2c0 1.1.9 2 2 2h1v4h2v-4h1l5 3V6L8 9H4zm11.5 3c0-1.33-.58-2.53-1.5-3.35v6.69c.92-.81 1.5-2.01 1.5-3.34z"/></svg>
        <span>Marketing System</span>
      </a>
      <?php endif; ?>
      <?php if(!empty($hrisEffApps['billing'])): ?>
      <a class="nav-link-item" href="../Billing_SOA_and_Collection/index.php" style="color:#38bdf8; font-weight:700;">
        <svg viewBox="0 0 24 24" style="fill:#38bdf8;" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8l-6-6zm1 17H7v-2h8v2zm2-4H7v-2h10v2zm-4-6V3.5L18.5 9H13z"/></svg>
        <span>Billing System</span>
      </a>
      <?php endif; ?>

      <?php if(is_hr($u)): ?>
      <div class="nav-section-label">ADMINISTRATION</div>
      <a class="nav-link-item" href="#" data-view="view-client-accounts">
        <svg viewBox="0 0 24 24"><path d="M12 7V3H2v18h20V7H12zM6 19H4v-2h2v2zm0-4H4v-2h2v2zm0-4H4V9h2v2zm0-4H4V5h2v2zm4 12H8v-2h2v2zm0-4H8v-2h2v2zm0-4H8V9h2v2zm0-4H8V5h2v2zm10 12h-8v-2h2v-2h-2v-2h2v-2h-2V9h8v10zm-2-8h-2v2h2v-2zm0 4h-2v2h2v-2z"/></svg>
        <span id="sidebarClientPortfolioLabel">Client Portfolio (<?=$totalClientCount?>)</span>
      </a>
      <a class="nav-link-item" href="#" data-view="view-hr-dashboard">
        <svg viewBox="0 0 24 24"><path d="M12 12c2.21 0 4-1.79 4-4s-1.79-4-4-4-4 1.79-4 4 1.79 4 4 4zm0 2c-2.67 0-8 1.34-8 4v2h16v-2c0-2.66-5.33-4-8-4z"/></svg>
        <span>HR / Admin Dashboard</span>
      </a>
      <a class="nav-link-item" href="#" data-view="view-org-chart">
        <svg viewBox="0 0 24 24"><path d="M10 2h4v4h-4zM4 11h4v4H4zm12 0h4v4h-4zM2 18h4v4H2zm8 0h4v4h-4zm8 0h4v4h-4zM11 6v3H5v2h2v-1h4v3h2v-3h4v1h2v-2h-6V6z"/></svg>
        <span>Organization Chart</span>
      </a>
      <a class="nav-link-item" href="#" data-view="view-user-security">
        <svg viewBox="0 0 24 24"><path d="M12 1L3 5v6c0 5.55 3.84 10.74 9 12 5.16-1.26 9-6.45 9-12V5l-9-4zm0 10.99h7c-.53 4.12-3.28 7.79-7 8.94V12H5V6.3l7-3.11v8.8z"/></svg>
        <span>User Access & Security</span>
      </a>
      <?php endif; ?>
    </nav>

    <!-- Sidebar Bottom matching Tire Inventory -->
    <div class="side-bottom">
      <div class="user-mini">
        <div class="avatar">
          <?php if ($profilePhoto !== 'assets/images/logo.png'): ?>
            <img src="<?=e($profilePhoto)?>" alt="" style="width:100%;height:100%;border-radius:50%;object-fit:cover;">
          <?php else: ?>
            <?=e(substr($me['full_name'] ?? 'M', 0, 1))?>
          <?php endif; ?>
        </div>
        <div style="overflow: hidden; flex: 1;">
          <b style="display: block; text-overflow: ellipsis; overflow: hidden; white-space: nowrap;"><?=e($me['full_name'] ?: 'Maria Dela Cruz')?></b>
          <small><?=e($me['department'] ?: 'Accounting Department')?> &bull; <?=e($me['position'] ?: 'Bookkeeper')?></small>
          <div style="margin-top: 3px;">
            <span class="pill" style="font-size: 9px; background: rgba(16, 185, 129, 0.18); color: #10B981; border: 1px solid rgba(16, 185, 129, 0.35); padding: 1px 6px; font-weight: 800; border-radius: 999px;">Active <?=e($me['employment_status'] ?? 'Active')?></span>
          </div>
        </div>
      </div>

      <a href="change_password.php" class="logout" title="Change password" style="margin-bottom:6px;background:rgba(56,189,248,0.12);color:#bae6fd;border-color:rgba(56,189,248,0.28);">
        <svg style="width: 16px; height: 16px; fill: currentColor;" viewBox="0 0 24 24"><path d="M18 8h-1V6c0-2.76-2.24-5-5-5S7 3.24 7 6v2H6c-1.1 0-2 .9-2 2v10c0 1.1.9 2 2 2h12c1.1 0 2-.9 2-2V10c0-1.1-.9-2-2-2zm-6 9c-1.1 0-2-.9-2-2s.9-2 2-2 2 .9 2 2-.9 2-2 2zm3.1-9H8.9V6c0-1.71 1.39-3.1 3.1-3.1 1.71 0 3.1 1.39 3.1 3.1v2z"/></svg>
        <span>Change Password</span>
      </a>

      <a href="logout.php" class="logout" title="Sign out">
        <svg style="width: 16px; height: 16px; fill: currentColor;" viewBox="0 0 24 24"><path d="M10.09 15.59L11.5 17l5-5-5-5-1.41 1.41L12.67 11H3v2h9.67l-2.58 2.59zM19 3H5c-1.11 0-2 .9-2 2v4h2V5h14v14H5v-4H3v4c0 1.1.89 2 2 2h14c1.1 0 2-.9 2-2V5c0-1.1-.9-2-2-2z"/></svg>
        <span>Sign Out</span>
      </a>
    </div>
  </aside>

  <!-- Main Content Wrapper -->
  <div class="main-wrapper">

    <!-- Top Navbar matching Tire Inventory & Screenshot -->
    <header class="topbar">
      <div class="topbar-left">
        <button class="mobile-toggle-btn" id="hamburgerBtn" aria-label="Toggle navigation menu">
          <svg viewBox="0 0 24 24"><path d="M3 18h18v-2H3v2zm0-5h18v-2H3v2zm0-7v2h18V6H3z"/></svg>
        </button>
        <div class="topbar-search">
          <svg width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
            <circle cx="11" cy="11" r="8"></circle>
            <path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-4.35-4.35"></path>
          </svg>
          <input type="text" id="globalSearch" placeholder="Search...">
        </div>
      </div>

      <div class="topbar-right">
        <!-- Notification Bell with live badge + Check All dropdown -->
        <div style="position:relative;">
          <button type="button" class="topbar-icon-btn" id="notifBellBtn" title="Notifications" style="position:relative;">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
              <path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"></path>
              <path d="M13.73 21a2 2 0 0 1-3.46 0"></path>
            </svg>
            <?php if ($totalBellAlerts > 0): ?>
              <span style="position:absolute;top:2px;right:2px;min-width:17px;height:17px;padding:0 4px;border-radius:999px;background:#dc2626;color:#fff;font-size:10px;font-weight:800;display:inline-flex;align-items:center;justify-content:center;line-height:1;"><?=$totalBellAlerts?></span>
            <?php endif; ?>
          </button>

          <div id="notifDropdownPanel" style="display:none;position:absolute;right:0;top:44px;width:370px;max-width:92vw;background:#fff;border:1px solid #cbd5e1;border-radius:12px;box-shadow:0 16px 40px rgba(15,23,42,0.18);z-index:1200;overflow:hidden;">
            <div style="padding:11px 14px;background:#0f172a;color:#fff;display:flex;align-items:center;justify-content:space-between;gap:8px;">
              <b style="font-size:13px;">Notifications (<?=$unreadNotifCount?> unread)</b>
              <label style="display:inline-flex;align-items:center;gap:5px;font-size:11.5px;cursor:pointer;">
                <input type="checkbox" id="notifCheckAll"> Check All
              </label>
            </div>
            <div style="padding:8px 12px;background:#f8fafc;border-bottom:1px solid #e2e8f0;display:flex;gap:6px;justify-content:space-between;align-items:center;">
              <button type="button" class="btn-secondary" id="notifMarkSelectedBtn" style="padding:4px 9px;font-size:11.5px;">Mark Selected Read</button>
              <button type="button" class="btn-primary" id="notifMarkAllBtn" style="padding:4px 9px;font-size:11.5px;">Mark All Read</button>
            </div>
            <div style="max-height:340px;overflow-y:auto;">
              <?php if (!empty($missingDtrDates)): ?>
                <div style="padding:10px 14px;background:#fef2f2;border-bottom:1px solid #fecaca;">
                  <div style="font-size:12px;font-weight:800;color:#b91c1c;">&#9888; Missing Past DTR (<?=count($missingDtrDates)?> date<?=count($missingDtrDates)===1?'':'s'?>)</div>
                  <div style="font-size:11.5px;color:#7f1d1d;margin-top:2px;">You have past workday(s) in <?=e($dtrCutoffLabel)?> with no clock-in/out and no leave filed.</div>
                  <a href="#" data-jump="view-time-in-out" onclick="document.getElementById('notifDropdownPanel').style.display='none';" style="display:inline-block;margin-top:5px;font-size:11.5px;font-weight:700;color:#1d4ed8;">Open Attendance (DTR) &rarr;</a>
                </div>
              <?php endif; ?>
              <?php if (empty($myNotifications)): ?>
                <div style="padding:20px;text-align:center;font-size:12.5px;color:#64748b;">No leave notifications yet.</div>
              <?php else: foreach ($myNotifications as $nf): ?>
                <label style="display:flex;align-items:flex-start;gap:9px;padding:10px 14px;border-bottom:1px solid #f1f5f9;cursor:pointer;background:<?=empty($nf['is_read'])?'#eff6ff':'#fff'?>;">
                  <input type="checkbox" class="notif-item-chk" value="<?=(int)$nf['id']?>" style="margin-top:3px;">
                  <div style="flex:1;min-width:0;">
                    <div style="font-size:12px;font-weight:<?=empty($nf['is_read'])?'800':'600'?>;color:#0f172a;"><?=e($nf['title'])?></div>
                    <div style="font-size:11.5px;color:#475569;margin-top:2px;line-height:1.4;"><?=e($nf['message'])?></div>
                    <div style="font-size:10.5px;color:#94a3b8;margin-top:3px;"><?=e(date('M j, g:i A', strtotime((string)$nf['created_at'])))?><?=empty($nf['is_read'])?' · <b style="color:#1d4ed8;">Unread</b>':''?></div>
                  </div>
                </label>
              <?php endforeach; endif; ?>
            </div>
          </div>
        </div>

        <!-- User Profile Pill Dropdown Trigger -->
        <div class="user-profile-pill">
          <img src="<?=e($profilePhoto)?>" alt="" class="user-pill-avatar">
          <span class="user-pill-name"><?=e($me['full_name'] ?: 'Maria Dela Cruz')?></span>
        </div>
      </div>
    </header>

    <!-- Main Content Canvas -->
    <main class="main-content">

      <!-- ============================================== -->
      <!-- TAB 1: EXECUTIVE OVERVIEW (DASHBOARD)          -->
      <!-- ============================================== -->
      <section class="view-section active" id="view-executive-overview">
        <!-- Greeting Header (Time-of-Day Aware: Morning / Afternoon / Evening) -->
        <?php
          date_default_timezone_set('Asia/Manila');
          $hourNow = (int)date('G');
          if ($hourNow >= 5 && $hourNow < 12) {
              $timeGreeting = 'Good morning';
              $timeGreetingIcon = '🌤️';
          } elseif ($hourNow >= 12 && $hourNow < 18) {
              $timeGreeting = 'Good afternoon';
              $timeGreetingIcon = '☀️';
          } else {
              $timeGreeting = 'Good evening';
              $timeGreetingIcon = '🌙';
          }
        ?>
        <div class="dash-greeting-row">
          <div class="dash-greeting-left">
            <h1 id="dash-greeting-heading" data-firstname="<?=e($firstName)?>"><?=$timeGreeting?>, <?=e($firstName)?>! <?=$timeGreetingIcon?></h1>
            <p>Welcome to your KMC HRIS Employee Portal.</p>
          </div>
          <div class="dash-greeting-right">
            <span class="badge-date"><?=date('D, M j, Y')?></span>
            <span class="badge-role"><?=e(ucfirst($u['role'] ?? 'Employee'))?></span>
          </div>
        </div>

        <!-- Top Row: Profile Card (left) + 4 Metric Stat Cards (right) -->
        <div class="dash-top-grid">
          <!-- Profile Card -->
          <div class="card profile-overview-card">
            <div class="profile-card-body">
              <div class="profile-avatar-box">
                <img src="<?=e($profilePhoto)?>" alt="Profile photo" class="profile-avatar-img">
              </div>
              <div class="profile-details-col">
                <div class="profile-name-row">
                  <h2 class="profile-name"><?=e($me['full_name'] ?: 'Maria Dela Cruz')?></h2>
                </div>
                <div class="profile-dept"><?=e($me['department'] ?: 'Accounting Department')?></div>
                <div class="profile-pos"><?=e($me['position'] ?: 'Bookkeeper')?></div>
                <div class="profile-status-wrap">
                  <span class="status-pill-active">Active</span>
                </div>
                <div class="profile-meta-row">
                  <span>Employee ID: <b><?=e($me['employee_code'] ?: 'KMC-008')?></b></span>
                  <span class="meta-separator">&bull;</span>
                  <span>Date Hired: <b><?=date('M d, Y', strtotime($me['date_hired'] ?: '2022-04-15'))?></b></span>
                </div>
              </div>
            </div>
            <?php if ($hasProfile): ?>
            <button type="button" class="btn-edit-profile-action edit-me" title="Edit Profile Details">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"></path><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"></path></svg>
              <span>Edit Profile</span>
            </button>
            <?php else: ?>
            <p class="profile-meta-row">A linked HRIS record is required to edit this profile or add a photo.</p>
            <?php endif; ?>
          </div>

          <!-- 4 Metric Cards Grid (Live MySQL Data — HRIS-G8) -->
          <div class="metrics-4-grid">
            <!-- 1. Leave Balance -->
            <div class="card metric-stat-card" style="cursor:pointer;" data-jump="view-leave-balances">
              <div class="metric-icon-wrap">
                <svg viewBox="0 0 24 24" fill="none" stroke="#2563EB" stroke-width="2"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"></rect><line x1="16" y1="2" x2="16" y2="6"></line><line x1="8" y1="2" x2="8" y2="6"></line><line x1="3" y1="10" x2="21" y2="10"></line></svg>
              </div>
              <div class="metric-meta">
                <span class="metric-title">Leave Balance</span>
                <span class="metric-main-val"><?=number_format($totalLeaveAvailable, 1)?> days</span>
                <span class="metric-sub-val">VL <?=number_format((float)$myLeaveBal['vl_balance'],1)?> · SL <?=number_format((float)$myLeaveBal['sl_balance'],1)?></span>
              </div>
            </div>

            <!-- 2. Attendance -->
            <div class="card metric-stat-card" style="cursor:pointer;" data-jump="view-time-in-out">
              <div class="metric-icon-wrap">
                <svg viewBox="0 0 24 24" fill="none" stroke="#2563EB" stroke-width="2"><circle cx="12" cy="12" r="10"></circle><polyline points="12 6 12 12 16 14"></polyline></svg>
              </div>
              <div class="metric-meta">
                <span class="metric-title">Attendance Logs</span>
                <span class="metric-main-val"><?=count($myDtrLogs) + count($clientVisits)?></span>
                <span class="metric-sub-val"><?=count($myDtrLogs)?> DTR · <?=count($clientVisits)?> Visits</span>
              </div>
            </div>

            <!-- 3. 201 File Status -->
            <div class="card metric-stat-card" style="cursor:pointer;" data-jump="view-digital-201">
              <div class="metric-icon-wrap">
                <svg viewBox="0 0 24 24" fill="none" stroke="#2563EB" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline><line x1="16" y1="13" x2="8" y2="13"></line><line x1="16" y1="17" x2="8" y2="17"></line><polyline points="10 9 9 9 8 9"></polyline></svg>
              </div>
              <div class="metric-meta">
                <span class="metric-title">201 File Status</span>
                <span class="metric-main-val <?=$completion >= 100 ? 'val-green' : ''?>" style="<?=$completion < 100 ? 'color:#d97706;' : ''?>">
                  <?=$completion?>% Verified
                </span>
                <span class="metric-sub-val"><?=count($done)?> / <?=count($requirements)?> Categories</span>
              </div>
            </div>

            <!-- 4. Trainings -->
            <div class="card metric-stat-card" style="cursor:pointer;" data-jump="view-trainings-certs">
              <div class="metric-icon-wrap">
                <svg viewBox="0 0 24 24" fill="none" stroke="#2563EB" stroke-width="2"><circle cx="12" cy="8" r="7"></circle><polyline points="8.21 13.89 7 23 12 20 17 23 15.79 13.88"></polyline></svg>
              </div>
              <div class="metric-meta">
                <span class="metric-title">Trainings &amp; Certs</span>
                <span class="metric-main-val"><?=count($trainingDocs)?></span>
                <span class="metric-sub-val">Archived in 201</span>
              </div>
            </div>
          </div>
        </div>

        <!-- Middle Row: 2-Columns (My Quick Access + My Government Information) -->
        <div class="dash-middle-grid">
          <!-- Left: My Quick Access -->
          <div class="card quick-access-section">
            <h3 class="section-heading">My Quick Access</h3>
            <div class="quick-action-cards-grid">
              <!-- 1. My Profile -->
              <div class="quick-action-card" data-jump="view-personal-info">
                <div class="quick-card-icon-box">
                  <svg viewBox="0 0 24 24" fill="none" stroke="#2563EB" stroke-width="2"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"></path><circle cx="12" cy="7" r="4"></circle></svg>
                </div>
                <div class="quick-card-text">
                  <b class="quick-card-title">My Profile</b>
                  <span class="quick-card-desc">View and update my information</span>
                </div>
                <span class="quick-card-arrow">&rsaquo;</span>
              </div>

              <!-- 2. My 201 File -->
              <div class="quick-action-card" data-jump="view-digital-201">
                <div class="quick-card-icon-box">
                  <svg viewBox="0 0 24 24" fill="none" stroke="#2563EB" stroke-width="2"><path d="M22 19a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5l2 3h9a2 2 0 0 1 2 2z"></path></svg>
                </div>
                <div class="quick-card-text">
                  <b class="quick-card-title">My 201 File</b>
                  <span class="quick-card-desc">View my HR documents</span>
                </div>
                <span class="quick-card-arrow">&rsaquo;</span>
              </div>

              <!-- 3. Government IDs -->
              <div class="quick-action-card" data-jump="view-government-ids">
                <div class="quick-card-icon-box">
                  <svg viewBox="0 0 24 24" fill="none" stroke="#2563EB" stroke-width="2"><rect x="3" y="4" width="18" height="16" rx="2"></rect><circle cx="9" cy="10" r="2"></circle><line x1="15" y1="8" x2="17" y2="8"></line><line x1="15" y1="12" x2="17" y2="12"></line><line x1="7" y1="16" x2="17" y2="16"></line></svg>
                </div>
                <div class="quick-card-text">
                  <b class="quick-card-title">Government IDs</b>
                  <span class="quick-card-desc">SSS, PhilHealth, Pag-IBIG, TIN</span>
                </div>
                <span class="quick-card-arrow">&rsaquo;</span>
              </div>

              <!-- 4. Leave Request -->
              <div class="quick-action-card" data-jump="view-leave-balances">
                <div class="quick-card-icon-box">
                  <svg viewBox="0 0 24 24" fill="none" stroke="#2563EB" stroke-width="2"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"></rect><line x1="16" y1="2" x2="16" y2="6"></line><line x1="8" y1="2" x2="8" y2="6"></line><line x1="3" y1="10" x2="21" y2="10"></line></svg>
                </div>
                <div class="quick-card-text">
                  <b class="quick-card-title">Leave Request</b>
                  <span class="quick-card-desc">File a leave and track status</span>
                </div>
                <span class="quick-card-arrow">&rsaquo;</span>
              </div>

              <!-- 5. Attendance (DTR) -->
              <div class="quick-action-card" data-jump="view-time-in-out">
                <div class="quick-card-icon-box">
                  <svg viewBox="0 0 24 24" fill="none" stroke="#2563EB" stroke-width="2"><circle cx="12" cy="12" r="10"></circle><polyline points="12 6 12 12 16 14"></polyline></svg>
                </div>
                <div class="quick-card-text">
                  <b class="quick-card-title">Attendance (DTR)</b>
                  <span class="quick-card-desc">View my time in/out records</span>
                </div>
                <span class="quick-card-arrow">&rsaquo;</span>
              </div>

              <!-- 6. Payslips -->
              <div class="quick-action-card" data-jump="view-digital-payslips">
                <div class="quick-card-icon-box">
                  <svg viewBox="0 0 24 24" fill="none" stroke="#2563EB" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline><line x1="16" y1="13" x2="8" y2="13"></line><line x1="16" y1="17" x2="8" y2="17"></line><polyline points="10 9 9 9 8 9"></polyline></svg>
                </div>
                <div class="quick-card-text">
                  <b class="quick-card-title">Payslips</b>
                  <span class="quick-card-desc">View and download my payslips</span>
                </div>
                <span class="quick-card-arrow">&rsaquo;</span>
              </div>
            </div>
          </div>

          <!-- Right: My Government Information -->
          <div class="card gov-info-panel">
            <div class="panel-header-row">
              <div class="panel-title-wrap">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#1E293B" stroke-width="2"><rect x="3" y="4" width="18" height="16" rx="2"></rect><circle cx="9" cy="10" r="2"></circle><line x1="15" y1="8" x2="17" y2="8"></line><line x1="15" y1="12" x2="17" y2="12"></line><line x1="7" y1="16" x2="17" y2="16"></line></svg>
                <h3>My Government Information</h3>
              </div>
              <a href="#" class="panel-header-link" data-jump="view-government-ids">View Details</a>
            </div>

            <div class="gov-records-list">
              <!-- SSS -->
              <div class="gov-record-item">
                <div class="gov-badge-box sss-badge">
                  <img src="assets/images/sss_logo.png" alt="SSS Logo" class="gov-logo-img">
                </div>
                <span class="gov-record-label">SSS Number</span>
                <span class="gov-record-val"><?=e($me['sss'] ?: '33-1234567-8')?></span>
              </div>

              <!-- PhilHealth -->
              <div class="gov-record-item">
                <div class="gov-badge-box philhealth-badge">
                  <img src="assets/images/philhealth_logo.png" alt="PhilHealth Logo" class="gov-logo-img">
                </div>
                <span class="gov-record-label">PhilHealth Number</span>
                <span class="gov-record-val"><?=e($me['philhealth'] ?: '12-345678901-2')?></span>
              </div>

              <!-- Pag-IBIG -->
              <div class="gov-record-item">
                <div class="gov-badge-box pagibig-badge">
                  <img src="assets/images/pagibig_logo.png" alt="Pag-IBIG Logo" class="gov-logo-img">
                </div>
                <span class="gov-record-label">Pag-IBIG MID Number</span>
                <span class="gov-record-val"><?=e($me['pag_ibig'] ?: '1234-5678-9012')?></span>
              </div>

              <!-- BIR TIN -->
              <div class="gov-record-item">
                <div class="gov-badge-box bir-badge">
                  <img src="assets/images/bir_logo.png" alt="BIR Logo" class="gov-logo-img">
                </div>
                <span class="gov-record-label">BIR TIN</span>
                <span class="gov-record-val"><?=e($me['tin'] ?: '123-456-789-000')?></span>
              </div>
            </div>
          </div>
        </div>

        <!-- Bottom Row: 2-Columns (Recent Announcements + Upcoming Events) -->
        <div class="dash-bottom-grid">
          <!-- Left: Recent Announcements -->
          <div class="card panel-box">
            <div class="panel-header-row">
              <div class="panel-title-wrap">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#1E293B" stroke-width="2"><path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"></path><path d="M13.73 21a2 2 0 0 1-3.46 0"></path></svg>
                <h3>Recent Announcements</h3>
              </div>
              <a href="#" class="panel-header-link" data-jump="view-announcements-feed">View All</a>
            </div>

            <div class="announcements-list-stack">
              <?php if (empty($announcementRows)): ?>
                <div class="announcement-item-regular">
                  <div class="announcement-left">
                    <div class="announcement-content">
                      <b class="announcement-title">No active announcements</b>
                      <p class="announcement-desc">All company notices published by HR will appear here automatically.</p>
                    </div>
                  </div>
                </div>
              <?php else: foreach (array_slice($announcementRows, 0, 3) as $idxA => $annHome): ?>
                <div class="<?=$idxA === 0 ? 'announcement-item-pinned' : 'announcement-item-regular'?>" style="cursor:pointer;" data-jump="view-announcements-feed">
                  <div class="announcement-left">
                    <span class="pin-icon"><?=$annHome['priority']==='urgent' ? '🚨' : ($annHome['priority']==='important' ? '📌' : '📢')?></span>
                    <div class="announcement-content">
                      <b class="announcement-title"><?=e($annHome['title'])?></b>
                      <p class="announcement-desc"><?=e(mb_strimwidth((string)$annHome['message'], 0, 110, '…'))?></p>
                    </div>
                  </div>
                  <span class="announcement-date"><?=e(date('M j, Y', strtotime((string)$annHome['created_at'])))?></span>
                </div>
              <?php endforeach; endif; ?>
            </div>
          </div>

          <!-- Right: Upcoming Events -->
          <div class="card panel-box">
            <div class="panel-header-row">
              <div class="panel-title-wrap">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#1E293B" stroke-width="2"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"></rect><line x1="16" y1="2" x2="16" y2="6"></line><line x1="8" y1="2" x2="8" y2="6"></line><line x1="3" y1="10" x2="21" y2="10"></line></svg>
                <h3>Upcoming Events</h3>
              </div>
              <a href="#" class="panel-header-link" data-jump="view-time-in-out">View Calendar</a>
            </div>

            <div class="events-list-stack">
              <?php if (empty($upcomingEvents)): ?>
                <div class="event-item-row">
                  <div class="event-details">
                    <b class="event-title">No upcoming holidays or events</b>
                    <span class="event-time">HR / Admin can add entries in Leave &amp; Holiday Calendar</span>
                  </div>
                </div>
              <?php else: foreach (array_slice($upcomingEvents, 0, 3) as $ev):
                $evTs = strtotime((string)$ev['holiday_date']);
              ?>
                <div class="event-item-row" style="cursor:pointer;" data-jump="view-leave-balances">
                  <div class="event-date-box">
                    <span class="event-month"><?=strtoupper(date('M', $evTs))?></span>
                    <span class="event-day"><?=date('d', $evTs)?></span>
                  </div>
                  <div class="event-details">
                    <b class="event-title"><?=e($ev['name'])?></b>
                    <span class="event-time"><?=e($ev['classification'])?> &bull; <?=e($ev['time_note'] ?: 'All Day')?></span>
                  </div>
                </div>
              <?php endforeach; endif; ?>
            </div>
          </div>
        </div>
      </section>

      <!-- ============================================== -->
      <!-- TAB 2: QUICK ACCESS LAUNCHER                   -->
      <!-- ============================================== -->
      <section class="view-section" id="view-quick-access">
        <div class="client-portfolio-header">
          <h1>Quick Access Launcher</h1>
          <p>Direct shortcuts to high-frequency employee and managerial actions</p>
        </div>
        <div class="quick-access-grid" style="grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap: 16px;">
          <button class="quick-card" data-jump="view-time-in-out">
            <div class="quick-icon-box">⏰</div>
            <div class="quick-info">
              <div class="quick-title">Clock In / Out (Geofence)</div>
              <div class="quick-desc">Verify shift timestamp and network location</div>
            </div>
          </button>
          <button class="quick-card" data-jump="view-leave-balances">
            <div class="quick-icon-box">📅</div>
            <div class="quick-info">
              <div class="quick-title">File Leave Application</div>
              <div class="quick-desc">Submit Vacation Leave (VL) or Sick Leave (SL) requests</div>
            </div>
          </button>
          <button class="quick-card" data-jump="view-overtime-filing">
            <div class="quick-icon-box">⏱️</div>
            <div class="quick-info">
              <div class="quick-title">File Overtime (OT)</div>
              <div class="quick-desc">Pre-shift and post-shift overtime filing</div>
            </div>
          </button>
          <button class="quick-card" data-jump="view-digital-payslips">
            <div class="quick-icon-box">🧾</div>
            <div class="quick-info">
              <div class="quick-title">Download Latest Payslip</div>
              <div class="quick-desc">Password-protected PDF payslips</div>
            </div>
          </button>
          <button class="quick-card" data-jump="view-digital-201">
            <div class="quick-icon-box">📂</div>
            <div class="quick-info">
              <div class="quick-title">Digital 201 File Upload</div>
              <div class="quick-desc">Upload certificates, contracts, and clearances</div>
            </div>
          </button>
          <?php if(is_hr($u)): ?>
          <button class="quick-card" data-jump="view-client-accounts">
            <div class="quick-icon-box">🏢</div>
            <div class="quick-info">
              <div class="quick-title">Client Portfolio (20 Accounts)</div>
              <div class="quick-desc">Enterprise B2B subscribers and health status</div>
            </div>
          </button>
          <?php endif; ?>
        </div>
      </section>

      <!-- ============================================== -->
      <!-- TAB 3: ANNOUNCEMENTS & FEED                    -->
      <!-- ============================================== -->
      <section class="view-section" id="view-announcements-feed">
        <div class="announcement-heading">
          <div><p class="eyebrow">COMPANY UPDATES</p><h1>Announcements & Company Feed</h1><p>Official broadcasts and employee-awareness tracking</p></div>
          <div class="unread-pill"><b><?=$announcementUnread?></b><span>Awaiting your<br>confirmation</span></div>
        </div>

        <?php if(is_hr($u)): ?>
        <section class="create-announcement">
          <div><h2>Publish an announcement</h2><p>Every active employee will receive this notification in the portal.</p></div>
          <form id="announcementForm">
            <label><span>Title</span><input name="title" maxlength="190" required placeholder="Example: Company meeting on Friday"></label>
            <label class="full"><span>Message</span><textarea name="message" rows="4" required placeholder="Write the complete announcement here..."></textarea></label>
            <label><span>Priority</span><select name="priority"><option value="normal">Normal</option><option value="important">Important</option><option value="urgent">Urgent</option></select></label>
            <label><span>Expires (optional)</span><input name="expires_at" type="datetime-local"></label>
            <button class="btn-primary publish-button">Publish to all employees</button>
          </form>
        </section>
        <?php endif; ?>

        <section class="announcement-list">
          <?php if(!$announcementRows): ?><div class="empty-announcements"><b>There are no active announcements.</b><p>New company notices will appear here.</p></div><?php endif; ?>
          <?php foreach($announcementRows as $announcement):
            $announcementId=(int)$announcement['id'];$confirmedEmployees=[];$pendingEmployees=[];
            if(is_hr($u)){foreach($announcementStaff as $person){if(isset($announcementConfirmations[$announcementId][(int)$person['id']])){$person['confirmed_at']=$announcementConfirmations[$announcementId][(int)$person['id']];$confirmedEmployees[]=$person;}else{$pendingEmployees[]=$person;}}}
            $recipientTotal=count($announcementStaff);$awarenessPercent=$recipientTotal?(int)round(count($confirmedEmployees)/$recipientTotal*100):0;
          ?>
          <article class="announcement-card priority-<?=e($announcement['priority'])?>">
            <div class="announcement-card-head"><div class="announcement-icon">!</div><div><div class="announcement-meta"><em><?=e(ucfirst($announcement['priority']))?></em><span><?=e(date('M j, Y · g:i A',strtotime($announcement['created_at'])))?></span></div><h2><?=e($announcement['title'])?></h2><p>Posted by <?=e($announcement['creator_name'])?></p></div>
              <?php if($announcement['my_confirmed_at']): ?><span class="aware-badge">✓ Acknowledged</span><?php else: ?><button class="btn-primary acknowledge" data-id="<?=$announcementId?>">I have read this</button><?php endif; ?>
            </div>
            <div class="announcement-message"><?=nl2br(e($announcement['message']))?></div>
            <?php if(is_hr($u)): ?>
            <div class="awareness-summary"><div class="awareness-title"><span><b><?=count($confirmedEmployees)?> of <?=$recipientTotal?></b> employees confirmed</span><strong><?=$awarenessPercent?>%</strong></div><div class="awareness-progress"><i style="width:<?=$awarenessPercent?>%"></i></div>
              <details><summary>View confirmed and not-confirmed employees</summary><div class="staff-columns">
                <section><h3><span class="dot confirmed-dot"></span>Confirmed (<?=count($confirmedEmployees)?>)</h3><div class="staff-list"><?php if(!$confirmedEmployees): ?><p class="empty-list">No employee has confirmed yet.</p><?php endif; ?><?php foreach($confirmedEmployees as $person): ?><div class="staff-row"><div class="mini-avatar"><?=e(strtoupper(substr($person['full_name'],0,1)))?></div><span><b><?=e($person['full_name'])?></b><small><?=e($person['employee_code'].' · '.$person['department'])?></small></span><time><?=e(date('M j, g:i A',strtotime($person['confirmed_at'])))?></time></div><?php endforeach; ?></div></section>
                <section><h3><span class="dot pending-dot"></span>Not confirmed (<?=count($pendingEmployees)?>)</h3><div class="staff-list"><?php if(!$pendingEmployees): ?><p class="empty-list success-text">Everyone is aware of this announcement.</p><?php endif; ?><?php foreach($pendingEmployees as $person): ?><div class="staff-row pending-row"><div class="mini-avatar"><?=e(strtoupper(substr($person['full_name'],0,1)))?></div><span><b><?=e($person['full_name'])?></b><small><?=e($person['employee_code'].' · '.$person['department'])?></small></span><em>Pending</em></div><?php endforeach; ?></div></section>
              </div></details>
            </div>
            <?php endif; ?>
          </article>
          <?php endforeach; ?>
        </section>
      </section>

      <?php if(is_hr($u)): ?>
      <!-- ============================================== -->
      <!-- TAB 4: CLIENT PORTFOLIO (LIVE & EDITABLE)      -->
      <!-- ============================================== -->
      <section class="view-section" id="view-client-accounts">
        <div class="client-portfolio-header" style="display:flex;align-items:flex-start;justify-content:space-between;gap:14px;flex-wrap:wrap;">
          <div>
            <h1 id="clientPortfolioHeading">Enterprise Client Portfolio (<?=$activeClientCount?> Active Subscriber<?=$activeClientCount===1?'':'s'?>)</h1>
            <p>Real-time monitoring and management of multi-tenant B2B accounts, modules, SLAs, and health status.</p>
          </div>
          <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
            <input type="search" id="clientPortfolioSearch" placeholder="Search client, ID, or module..." style="padding:8px 12px;border:1px solid var(--border);border-radius:8px;font-size:13px;min-width:220px;background:#fff;">
            <button type="button" class="btn-primary" id="addClientPortfolioBtn">+ Add Client</button>
          </div>
        </div>

        <div class="table-card">
          <div class="table-card-header">
            <span class="table-card-title">Client Accounts Directory &amp; SLAs</span>
            <span class="operational-status-badge" id="clientPortfolioStatusBadge">
              <?php if ($reviewClientCount === 0 && $activeClientCount === $totalClientCount): ?>
                All <?=$totalClientCount?> Account<?=$totalClientCount===1?'':'s'?> Fully Operational
              <?php else: ?>
                <?=$healthyClientCount?> Healthy &bull; <?=$reviewClientCount?> Review Needed
              <?php endif; ?>
            </span>
          </div>
          <div class="table-wrapper">
            <table class="enterprise-table" id="clientPortfolioTable">
              <thead>
                <tr>
                  <th>CLIENT ID</th>
                  <th>ENTERPRISE NAME</th>
                  <th>SUBSCRIBED MODULE</th>
                  <th>ACCOUNT TIER</th>
                  <th>SLA UPTIME</th>
                  <th>HEALTH STATUS</th>
                  <th style="text-align:right;">ACTIONS</th>
                </tr>
              </thead>
              <tbody>
                <?php if (empty($clients)): ?>
                  <tr>
                    <td colspan="7" style="text-align:center;color:var(--text-muted);padding:24px;">No enterprise clients yet. Click <b>+ Add Client</b> to add your first subscriber.</td>
                  </tr>
                <?php endif; ?>
                <?php foreach($clients as $c): ?>
                  <?php
                    $cId     = (int)$c['id'];
                    $cCode   = (string)($c['client_code'] ?? '');
                    $cName   = (string)($c['name'] ?? '');
                    $cModule = (string)($c['module'] ?? '');
                    $cTier   = (string)($c['tier'] ?? 'Enterprise');
                    $cUptime = (string)($c['uptime'] ?? '99.9%');
                    $cStatus = (string)($c['status'] ?? 'Healthy');
                    $cNotes  = (string)($c['notes'] ?? '');
                    $pillClass = $cStatus === 'Healthy' ? 'healthy' : 'review';
                  ?>
                  <tr data-client-row="<?=$cId?>"
                      data-id="<?=$cId?>"
                      data-code="<?=e($cCode)?>"
                      data-name="<?=e($cName)?>"
                      data-module="<?=e($cModule)?>"
                      data-tier="<?=e($cTier)?>"
                      data-uptime="<?=e($cUptime)?>"
                      data-status="<?=e($cStatus)?>"
                      data-notes="<?=e($cNotes)?>">
                    <td><a href="#" class="client-id-link edit-client-trigger"><?=e($cCode)?></a></td>
                    <td class="client-name-bold"><?=e($cName)?><?php if ($cNotes !== ''): ?><div style="font-size:11px;font-weight:500;color:var(--text-muted);margin-top:2px;"><?=e($cNotes)?></div><?php endif; ?></td>
                    <td><?=e($cModule)?></td>
                    <td><span class="tier-pill <?=strtolower($cTier)?>"><?=e($cTier)?></span></td>
                    <td style="font-weight:700;"><?=e($cUptime)?></td>
                    <td><span class="health-pill <?=$pillClass?>" <?=$cStatus==='Inactive'?'style="background:#f1f5f9;color:#475569;"':''?>><?=e($cStatus)?></span></td>
                    <td style="text-align:right;white-space:nowrap;">
                      <button type="button" class="btn-secondary edit-client-trigger" style="padding:4px 10px;font-size:12px;">Edit</button>
                      <button type="button" class="btn-secondary delete-client-trigger" style="padding:4px 10px;font-size:12px;color:#b91c1c;border-color:#fecaca;background:#fef2f2;margin-left:4px;">Delete</button>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>

      </section>

      <!-- SLA & Uptime Tracking -->
      <section class="view-section" id="view-sla-tracking">
        <div class="client-portfolio-header">
          <h1>SLA &amp; Uptime Tracking</h1>
          <p>Enterprise SLA compliance metrics and high-availability monitoring</p>
        </div>
        <div class="stats-4col-row">
          <div class="card stat-metric-card"><span class="stat-metric-label">OVERALL UPTIME</span><span class="stat-metric-value" style="color:var(--green);"><?=e($avgClientUptime)?></span><span class="stat-metric-subtext">Portfolio average</span></div>
          <div class="card stat-metric-card"><span class="stat-metric-label">ACTIVE CONTRACTS</span><span class="stat-metric-value"><?=$activeClientCount?> / <?=$totalClientCount?></span><span class="stat-metric-subtext"><?=$activeClientPct?>% active</span></div>
          <div class="card stat-metric-card"><span class="stat-metric-label">HEALTHY ACCOUNTS</span><span class="stat-metric-value"><?=$healthyClientCount?></span><span class="stat-metric-subtext">Operating normally</span></div>
          <div class="card stat-metric-card"><span class="stat-metric-label">REVIEW NEEDED</span><span class="stat-metric-value" style="color:var(--amber);"><?=$reviewClientCount?></span><span class="stat-metric-subtext">SLA review flag</span></div>
        </div>
      </section>

      <!-- Subscribed SaaS Modules -->
      <section class="view-section" id="view-subscribed-modules">
        <div class="client-portfolio-header">
          <h1>Subscribed SaaS Modules</h1>
          <p>Catalog of provisioned software packages across enterprise accounts</p>
        </div>
        <div class="details-grid">
          <div class="card" style="padding:20px;"><b>HRIS & Payroll Suite</b><p style="font-size:12.5px;color:var(--text-muted);margin-top:6px;">Multi-tenant employee records, statutory contributions, and DTR logs.</p></div>
          <div class="card" style="padding:20px;"><b>Inventory & POS Suite</b><p style="font-size:12.5px;color:var(--text-muted);margin-top:6px;">Real-time stock synchronization, multi-store cashiering, and sales ledger.</p></div>
          <div class="card" style="padding:20px;"><b>KMC Connect Portal</b><p style="font-size:12.5px;color:var(--text-muted);margin-top:6px;">B2B collaborative ticketing, file vault, and customer service hub.</p></div>
          <div class="card" style="padding:20px;"><b>Cross-Platform Desktop (.exe)</b><p style="font-size:12.5px;color:var(--text-muted);margin-top:6px;">High-speed native offline-capable terminal software with auto-sync.</p></div>
        </div>
      </section>
      <?php endif; ?>

      <!-- ============================================== -->
      <!-- TAB 5: MY PROFILE & DOCUMENTS                  -->
      <!-- ============================================== -->
      <!-- 5.1 Personal & Emergency Information -->
      <section class="view-section" id="view-personal-info">
        <div class="section-header" style="margin-bottom:16px;">
          <div>
            <h1 style="font-size:22px; font-weight:800; color:var(--text-dark);">Personal & Emergency Information</h1>
            <p style="font-size:13px; color:var(--text-muted);">Bio-data, home address, blood type, and emergency contact details</p>
          </div>
          <?php if (is_admin($u) && $hasProfile): ?><button class="btn-primary edit-me">Edit Information</button><?php endif; ?>
        </div>
        <?php
          $bdayRaw = trim((string)($me['birthday'] ?? ''));
          $bdayDisplay = '—';
          if ($bdayRaw !== '' && $bdayRaw !== '0000-00-00') {
              try {
                  $bDt = new DateTime($bdayRaw);
                  $nowDt = new DateTime('today');
                  $calcAge = $bDt <= $nowDt ? $bDt->diff($nowDt)->y : 0;
                  $bdayDisplay = $bdayRaw . ' (' . $calcAge . ' yrs old)';
              } catch (Throwable $eAge) {
                  $bdayDisplay = $bdayRaw;
              }
          }
          $bloodTypeVal = trim((string)($me['blood_type'] ?? ''));
          $phoneVal = trim((string)($me['phone'] ?? ''));
          $addrVal = trim((string)($me['address'] ?? ''));
          $ecPrimary = trim((string)($me['emergency_contact'] ?? ''));
          $ecPhone = trim((string)($me['emergency_phone'] ?? ''));
          $ecSecondary = trim((string)($me['secondary_emergency_contact'] ?? ''));
        ?>
        <div class="card" style="margin-bottom:20px;">
          <div class="details-grid">
            <div class="detail-item"><label>Full Legal Name</label><span><?=e($me['full_name'])?></span></div>
            <div class="detail-item"><label>Employee ID</label><span><?=e($me['employee_code'])?></span></div>
            <div class="detail-item"><label>Birthday &amp; Age</label><span><?=e($bdayDisplay)?></span></div>
            <div class="detail-item"><label>Civil Status</label><span><?=e(trim((string)($me['civil_status'] ?? '')) ?: '—')?></span></div>
            <div class="detail-item"><label>Blood Type</label><span style="<?=$bloodTypeVal !== '' ? 'color:#b91c1c; font-weight:700;' : 'color:var(--text-muted);'?>"><?=e($bloodTypeVal !== '' ? $bloodTypeVal : '—')?></span></div>
            <div class="detail-item"><label>Contact Phone</label><span><?=e($phoneVal !== '' ? $phoneVal : '—')?></span></div>
            <div class="detail-item"><label>Corporate Email</label><span><?=e($me['email'] ?: '—')?></span></div>
            <div class="detail-item" style="grid-column: span 2;"><label>Permanent Home Address</label><span><?=e($addrVal !== '' ? $addrVal : '—')?></span></div>
            <div class="detail-item"><label>Primary Emergency Contact</label><span><?=e($ecPrimary !== '' ? $ecPrimary : '—')?></span></div>
            <div class="detail-item"><label>Emergency Phone</label><span><?=e($ecPhone !== '' ? $ecPhone : '—')?></span></div>
            <div class="detail-item"><label>Secondary Emergency Contact</label><span><?=e($ecSecondary !== '' ? $ecSecondary : '—')?></span></div>
          </div>
        </div>
      </section>

      <!-- 5.2 Government IDs & Tax Info -->
      <section class="view-section" id="view-government-ids">
        <div class="section-header" style="margin-bottom:16px;">
          <div>
            <h1 style="font-size:22px; font-weight:800; color:var(--text-dark);">Government IDs & Tax Info</h1>
            <p style="font-size:13px; color:var(--text-muted);">Official statutory accounts, marital status, and withholding tax classification</p>
          </div>
          <?php if (is_admin($u) && $hasProfile): ?><button class="btn-primary edit-me">Update IDs</button><?php endif; ?>
        </div>
        <div class="card" style="padding:20px;">
          <div class="gov-list">
            <div class="gov-item">
              <div style="display:flex;align-items:center;gap:12px;">
                <img src="assets/images/bir_logo.png" alt="BIR Logo" class="gov-logo-img">
                <div><b>Bureau of Internal Revenue (BIR TIN)</b><br><small style="color:var(--text-muted);">RDO 047 - East Makati</small></div>
              </div>
              <span class="gov-number"><?=e($me['tin'] ?: '1234567890')?></span>
            </div>
            <div class="gov-item">
              <div style="display:flex;align-items:center;gap:12px;">
                <img src="assets/images/sss_logo.png" alt="SSS Logo" class="gov-logo-img">
                <div><b>Social Security System (SSS Number)</b><br><small style="color:var(--text-muted);">Regular Employee Member</small></div>
              </div>
              <span class="gov-number"><?=e($me['sss'] ?: '1234567890')?></span>
            </div>
            <div class="gov-item">
              <div style="display:flex;align-items:center;gap:12px;">
                <img src="assets/images/philhealth_logo.png" alt="PhilHealth Logo" class="gov-logo-img">
                <div><b>PhilHealth Identification Number</b><br><small style="color:var(--text-muted);">Formal Economy Member</small></div>
              </div>
              <span class="gov-number"><?=e($me['philhealth'] ?: '1234567890')?></span>
            </div>
            <div class="gov-item">
              <div style="display:flex;align-items:center;gap:12px;">
                <img src="assets/images/pagibig_logo.png" alt="Pag-IBIG Logo" class="gov-logo-img">
                <div><b>Pag-IBIG MID Number</b><br><small style="color:var(--text-muted);">HDMF Member</small></div>
              </div>
              <span class="gov-number"><?=e($me['pag_ibig'] ?: '1234567890')?></span>
            </div>
            <div class="gov-item">
              <div><b>Marital Status & Tax Classification</b><br><small style="color:var(--text-muted);">BIR Withholding Tax Status</small></div>
              <span class="gov-number"><?=e($me['civil_status'] ?: 'Single')?></span>
            </div>
          </div>
        </div>
      </section>

      <!-- 5.3 Document Vault -->
      <section class="view-section" id="view-document-vault">
        <div class="section-header" style="margin-bottom:16px;">
          <div>
            <h1 style="font-size:22px; font-weight:800; color:var(--text-dark);">Document Vault</h1>
            <p style="font-size:13px; color:var(--text-muted);">Live database-backed repository for contracts, clearances, IDs, and official HR files</p>
          </div>
          <button type="button" class="btn-primary" data-jump="view-digital-201">📤 Upload to 201 / Vault</button>
        </div>
        <?php if (empty($vaultDocs)): ?>
          <div class="card" style="padding:28px; text-align:center;">
            <p style="color:var(--text-muted); margin-bottom:12px;">No vault documents uploaded yet for your account.</p>
            <button type="button" class="btn-primary" data-jump="view-digital-201">Upload First Document</button>
          </div>
        <?php else: ?>
          <div class="details-grid">
            <?php foreach ($vaultDocs as $vd): ?>
              <div class="card" style="padding:20px;">
                <div style="font-size:22px; margin-bottom:6px;">📄</div>
                <b><?=e($vd['original_name'])?></b>
                <p style="font-size:12px; color:var(--text-muted); margin:4px 0 12px;">
                  <?=e($vd['category'])?> · <?=round(((int)$vd['file_size'])/1024, 1)?> KB · Uploaded <?=e(date('M j, Y', strtotime((string)$vd['uploaded_at'])))?>
                  <?php if (!empty($vd['expires_at'])): ?> · Expires <?=e($vd['expires_at'])?><?php endif; ?>
                </p>
                <a href="download.php?id=<?=(int)$vd['id']?>" class="btn-secondary" style="text-decoration:none;display:inline-block;">Download Vault File</a>
              </div>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </section>

      <!-- 5.4 Digital 201 File (Self-Upload + Expiry + Delete — HRIS-G7) -->
      <section class="view-section" id="view-digital-201">
        <div class="client-portfolio-header">
          <h1>Digital 201 File</h1>
          <p>Upload, manage, and track expiration dates for your statutory 201 employee records</p>
        </div>

        <form id="uploadForm" class="card" style="padding:20px; display:flex; align-items:center; gap:12px; margin-bottom:20px; flex-wrap:wrap;">
          <div style="font-size:28px;">📤</div>
          <div style="flex:1; min-width:200px;">
            <b style="font-size:14px;"><?=is_hr($u) ? 'HR / Admin: Upload Employee 201 Document' : 'Upload My 201 Document'?></b>
            <p style="font-size:12px; color:var(--text-muted);">PDF, JPG, or PNG · Max 10 MB · Optional Expiry Date for NBI / IDs</p>
          </div>
          <?php if(is_hr($u) && !empty($employees)): ?>
          <select name="employee_id" style="padding:8px 12px; border:1px solid var(--border); border-radius:6px;" required>
            <?php foreach($employees as $emp): ?>
              <option value="<?=$emp['id']?>" <?=$emp['id']==$me['id']?'selected':''?>><?=e($emp['full_name'].' ('.$emp['employee_code'].')')?></option>
            <?php endforeach; ?>
          </select>
          <?php else: ?>
            <input type="hidden" name="employee_id" value="<?=(int)$me['id']?>">
          <?php endif; ?>
          <select name="category" style="padding:8px 12px; border:1px solid var(--border); border-radius:6px;" required>
            <?php foreach($requirements as $r): ?>
              <option value="<?=e($r)?>"><?=e($r)?></option>
            <?php endforeach; ?>
          </select>
          <input type="date" name="expires_at" title="Optional Expiry Date (e.g. NBI / Gov ID)" style="padding:7px 10px; border:1px solid var(--border); border-radius:6px;">
          <label class="btn-primary" style="cursor:pointer;">
            Select File &amp; Upload
            <input type="file" name="file" accept=".pdf,.jpg,.jpeg,.png" style="display:none;" required>
          </label>
        </form>

        <div class="card" style="padding:16px 20px;">
          <b style="font-size:14px;">201 Requirements Compliance Checklist (<?=$completion?>% Verified)</b>
          <div style="margin-top:12px;">
            <?php foreach($requirements as $r):
              $matches = array_values(array_filter($docs, fn($d) => $d['category'] === $r));
              $isComplete = !empty($matches);
              $expDate = $matches && !empty($matches[0]['expires_at']) ? $matches[0]['expires_at'] : null;
              $isExpired = $expDate && ($expDate < date('Y-m-d'));
            ?>
              <div style="display:flex; align-items:center; justify-content:space-between; padding:12px 0; border-bottom:1px solid var(--border-light); gap:12px; flex-wrap:wrap;">
                <div style="display:flex; align-items:center; gap:12px;">
                  <span style="font-size:16px;"><?=$isComplete ? '✅' : '⏳'?></span>
                  <div>
                    <div style="font-size:13px; font-weight:700; color:var(--text-dark);"><?=e($r)?></div>
                    <small style="color:var(--text-muted);">
                      <?php if ($matches): ?>
                        <?=count($matches)?> file(s) archived (<?=e($matches[0]['original_name'])?>)
                        <?php if ($expDate): ?> · <span style="color:<?=$isExpired ? '#dc2626' : '#0f766e'?>;font-weight:700;"><?=$isExpired ? 'EXPIRED ' : 'Expires '?><?=e($expDate)?></span><?php endif; ?>
                      <?php else: ?>
                        Missing requirement
                      <?php endif; ?>
                    </small>
                  </div>
                </div>
                <div style="display:flex; align-items:center; gap:10px;">
                  <?php if($matches): ?>
                    <a href="download.php?id=<?=(int)$matches[0]['id']?>" class="section-link">Download</a>
                    <button type="button" class="btn-secondary delete-201-doc" data-doc-id="<?=(int)$matches[0]['id']?>" style="padding:4px 9px;font-size:11.5px;color:#dc2626;border-color:#fca5a5;">Delete</button>
                  <?php endif; ?>
                  <span class="health-pill <?=$isComplete ? 'healthy' : 'review'?>"><?=$isComplete ? 'Complete' : 'Missing'?></span>
                </div>
              </div>
            <?php endforeach; ?>
          </div>
        </div>
      </section>

      <!-- 5.5 Org Chart & Directory (Admin Only) -->
      <?php if(is_hr($u)): ?>
      <section class="view-section" id="view-org-chart">
        <div class="client-portfolio-header">
          <h1>Org Chart & Company Directory</h1>
          <p>Official organizational hierarchy, core teams, functional sub-groups, and reporting lines</p>
        </div>

        <div class="org-chart-board">
          <!-- Title Header -->
          <div class="org-title-block">
            <div class="org-main-heading">K.M. CASTILLO TAX AND ACCOUNTING SERVICES</div>
            <div class="org-sub-heading">ORGANIZATIONAL CHART</div>
            <span class="org-effective-pill">EFFECTIVE AUGUST 2026</span>
          </div>

          <!-- Top Level: 2 Owners -->
          <div class="org-owners-row">
            <div class="org-owner-card">
              <div class="org-avatar-icon" style="background:#0c4a8c;">👤</div>
              <div class="org-owner-info">
                <div class="org-owner-name">KENNETH CASTILLO</div>
                <div class="org-owner-role">Owner / Manager</div>
              </div>
            </div>

            <div class="org-owner-card">
              <div class="org-avatar-icon" style="background:#156c42;">👤</div>
              <div class="org-owner-info">
                <div class="org-owner-name">MONICA CASTILLO</div>
                <div class="org-owner-role">Owner / Team Leader</div>
              </div>
            </div>
          </div>

          <!-- 5 Core Teams -->
          <div class="org-teams-grid">

            <!-- 1. TEAM ANGEL -->
            <div class="org-team-card" style="border-color:#0d56a6;">
              <div class="org-team-header" style="background:#0d56a6;">TEAM ANGEL</div>
              <div class="org-team-body">
                <div class="org-leader-box">
                  <div class="org-leader-avatar" style="background:#0d56a6;">👤</div>
                  <div class="org-leader-meta">
                    <small>Team Leader</small>
                    <b>ANGEL</b>
                  </div>
                </div>
                <div class="org-member-list">
                  <div class="org-member-item"><span class="org-member-dot" style="background:#0d56a6;">👤</span><span>CHRISTIAN</span></div>
                  <div class="org-member-item"><span class="org-member-dot" style="background:#0d56a6;">👤</span><span>ROSE</span></div>
                  <div class="org-member-item">
                    <span class="org-member-dot" style="background:#0d56a6;">👤</span>
                    <div><span>JESS</span><small style="display:block;font-weight:400;font-size:10.5px;color:#475569;">(Cashier (KM Bayad Center))</small></div>
                  </div>
                </div>
              </div>
            </div>

            <!-- 2. TEAM JOIE -->
            <div class="org-team-card" style="border-color:#582c83;">
              <div class="org-team-header" style="background:#582c83;">TEAM JOIE</div>
              <div class="org-team-body">
                <div class="org-leader-box">
                  <div class="org-leader-avatar" style="background:#582c83;">👤</div>
                  <div class="org-leader-meta">
                    <small>Team Leader</small>
                    <b>JOIE</b>
                  </div>
                </div>
                <div class="org-member-list">
                  <div class="org-member-item"><span class="org-member-dot" style="background:#582c83;">👤</span><span>BEYONCE</span></div>
                  <div class="org-member-item"><span class="org-member-dot" style="background:#582c83;">👤</span><span>SHEILA</span></div>
                </div>
              </div>
            </div>

            <!-- 3. TEAM MONJA -->
            <div class="org-team-card" style="border-color:#167c9c;">
              <div class="org-team-header" style="background:#167c9c;">TEAM MONJA</div>
              <div class="org-team-body">
                <div class="org-leader-box" style="flex-direction:column;align-items:flex-start;gap:8px;">
                  <div style="display:flex;align-items:center;gap:10px;">
                    <div class="org-leader-avatar" style="background:#167c9c;">👤</div>
                    <div class="org-leader-meta">
                      <small>Co-Team Leader</small>
                      <b>MONIKS</b>
                    </div>
                  </div>
                  <div style="display:flex;align-items:center;gap:10px;">
                    <div class="org-leader-avatar" style="background:#167c9c;">👤</div>
                    <div class="org-leader-meta">
                      <small>Co-Team Leader</small>
                      <b>LAWRENCE</b>
                    </div>
                  </div>
                </div>
                <div class="org-member-list">
                  <div class="org-member-item"><span class="org-member-dot" style="background:#167c9c;">👤</span><span>JP</span></div>
                  <div class="org-member-item"><span class="org-member-dot" style="background:#167c9c;">👤</span><span>JASH</span></div>
                </div>
              </div>
            </div>

            <!-- 4. TEAM ERIKA -->
            <div class="org-team-card" style="border-color:#e06622;">
              <div class="org-team-header" style="background:#e06622;">TEAM ERIKA</div>
              <div class="org-team-body">
                <div class="org-leader-box">
                  <div class="org-leader-avatar" style="background:#e06622;">👤</div>
                  <div class="org-leader-meta">
                    <small>Team Leader</small>
                    <b>ERIKA</b>
                  </div>
                </div>
                <div class="org-member-list">
                  <div class="org-member-item"><span class="org-member-dot" style="background:#e06622;">👤</span><span>CHARLY</span></div>
                  <div class="org-member-item"><span class="org-member-dot" style="background:#e06622;">👤</span><span>ELI</span></div>
                  <div class="org-member-item"><span class="org-member-dot" style="background:#e06622;">👤</span><span>DOM</span></div>
                  <div class="org-member-item"><span class="org-member-dot" style="background:#e06622;">👤</span><span>ACE</span></div>
                </div>
              </div>
            </div>

            <!-- 5. TEAM MAC -->
            <div class="org-team-card" style="border-color:#1b2c47;">
              <div class="org-team-header" style="background:#1b2c47;">TEAM MAC</div>
              <div class="org-team-body">
                <div class="org-leader-box">
                  <div class="org-leader-avatar" style="background:#1b2c47;">👤</div>
                  <div class="org-leader-meta">
                    <small>Department Head / Team Leader</small>
                    <b>MONICA CASTILLO</b>
                  </div>
                </div>
                <div class="org-member-list">
                  <div class="org-member-item"><span class="org-member-dot" style="background:#1b2c47;">👤</span><span>STEPH</span></div>
                  <div class="org-member-item"><span class="org-member-dot" style="background:#1b2c47;">👤</span><span>KAYLA</span></div>
                </div>
              </div>
            </div>

          </div>

          <!-- Functional Teams Divider -->
          <div class="org-section-divider">
            <span class="org-section-pill">FUNCTIONAL TEAMS (SUB-GROUPS)</span>
          </div>

          <!-- 9 Functional Teams -->
          <div class="org-functional-grid">

            <!-- 1. CREATIVE TEAM -->
            <div class="org-func-card" style="border-color:#d61f69;">
              <div class="org-func-icon" style="background:#d61f69;">💡</div>
              <div class="org-func-title" style="color:#d61f69;">CREATIVE TEAM</div>
              <div class="org-func-members">
                <div class="org-func-member"><span class="org-member-dot" style="background:#d61f69;width:18px;height:18px;font-size:9px;">👤</span>Christian</div>
                <div class="org-func-member"><span class="org-member-dot" style="background:#d61f69;width:18px;height:18px;font-size:9px;">👤</span>Kayla</div>
                <div class="org-func-member"><span class="org-member-dot" style="background:#d61f69;width:18px;height:18px;font-size:9px;">👤</span>Steph</div>
              </div>
              <ul class="org-func-duties">
                <li>Graphic design</li>
                <li>Film creation</li>
                <li>Photo/Video editing</li>
                <li>Campaign materials</li>
                <li>Marketing materials</li>
              </ul>
            </div>

            <!-- 2. MARKETING TEAM -->
            <div class="org-func-card" style="border-color:#15803d;">
              <div class="org-func-icon" style="background:#15803d;">📢</div>
              <div class="org-func-title" style="color:#15803d;">MARKETING TEAM</div>
              <div class="org-func-members">
                <div class="org-func-member"><span class="org-member-dot" style="background:#15803d;width:18px;height:18px;font-size:9px;">👤</span>Angel</div>
                <div class="org-func-member"><span class="org-member-dot" style="background:#15803d;width:18px;height:18px;font-size:9px;">👤</span>Beyonce</div>
                <div class="org-func-member"><span class="org-member-dot" style="background:#15803d;width:18px;height:18px;font-size:9px;">👤</span>Kayla</div>
                <div class="org-func-member"><span class="org-member-dot" style="background:#15803d;width:18px;height:18px;font-size:9px;">👤</span>Sheila</div>
              </div>
              <ul class="org-func-duties">
                <li>Client acquisition</li>
                <li>Proposal follow-ups</li>
                <li>Product/brand positioning</li>
                <li>Campaigns</li>
                <li>Social media engagement</li>
              </ul>
            </div>

            <!-- 3. SEC TEAM -->
            <div class="org-func-card" style="border-color:#1e3a8a;">
              <div class="org-func-icon" style="background:#1e3a8a;">🏛️</div>
              <div class="org-func-title" style="color:#1e3a8a;">SEC TEAM</div>
              <div class="org-func-members">
                <div class="org-func-member"><span class="org-member-dot" style="background:#1e3a8a;width:18px;height:18px;font-size:9px;">👤</span>Jash</div>
                <div class="org-func-member"><span class="org-member-dot" style="background:#1e3a8a;width:18px;height:18px;font-size:9px;">👤</span>Beyonce</div>
              </div>
              <ul class="org-func-duties">
                <li>SEC registrations</li>
                <li>GIS filings</li>
                <li>Amendments</li>
                <li>SEC compliance</li>
              </ul>
            </div>

            <!-- 4. BIR LOA TEAM -->
            <div class="org-func-card" style="border-color:#167c9c;">
              <div class="org-func-icon" style="background:#167c9c;">📁</div>
              <div class="org-func-title" style="color:#167c9c;">BIR LOA TEAM</div>
              <div class="org-func-members">
                <div class="org-func-member"><span class="org-member-dot" style="background:#167c9c;width:18px;height:18px;font-size:9px;">👤</span>Lawrence</div>
                <div class="org-func-member"><span class="org-member-dot" style="background:#167c9c;width:18px;height:18px;font-size:9px;">👤</span>Charly</div>
              </div>
              <ul class="org-func-duties">
                <li>Handle BIR LOA cases (e.g. FDDA, VAT LOA, PAN, PAN RDOA, etc.)</li>
                <li>Prepare responses and hearings</li>
                <li>Coordinate deadlines &amp; case status</li>
              </ul>
            </div>

            <!-- 5. BILLING TEAM -->
            <div class="org-func-card" style="border-color:#e06622;">
              <div class="org-func-icon" style="background:#e06622;">📋</div>
              <div class="org-func-title" style="color:#e06622;">BILLING TEAM</div>
              <div class="org-func-members">
                <div class="org-func-member"><span class="org-member-dot" style="background:#e06622;width:18px;height:18px;font-size:9px;">👤</span>Moniks</div>
                <div class="org-func-member"><span class="org-member-dot" style="background:#e06622;width:18px;height:18px;font-size:9px;">👤</span>Erika</div>
              </div>
              <ul class="org-func-duties">
                <li>Prepare SOAs</li>
                <li>Billing monitoring</li>
                <li>Payment verification</li>
                <li>Handle billing concerns</li>
              </ul>
            </div>

            <!-- 6. COLLECTION TEAM -->
            <div class="org-func-card" style="border-color:#582c83;">
              <div class="org-func-icon" style="background:#582c83;">👥</div>
              <div class="org-func-title" style="color:#582c83;">COLLECTION TEAM</div>
              <div class="org-func-members">
                <div class="org-func-member"><span class="org-member-dot" style="background:#582c83;width:18px;height:18px;font-size:9px;">👤</span>Jash</div>
                <div class="org-func-member"><span class="org-member-dot" style="background:#582c83;width:18px;height:18px;font-size:9px;">👤</span>Sheila</div>
              </div>
              <ul class="org-func-duties">
                <li>Collection follow-ups</li>
                <li>Payment monitoring</li>
                <li>Client coordination</li>
                <li>Aging of receivables</li>
              </ul>
            </div>

            <!-- 7. ARCHIVING TEAM -->
            <div class="org-func-card" style="border-color:#854d27;">
              <div class="org-func-icon" style="background:#854d27;">🗃️</div>
              <div class="org-func-title" style="color:#854d27;">ARCHIVING TEAM</div>
              <div class="org-func-members">
                <div class="org-func-member"><span class="org-member-dot" style="background:#854d27;width:18px;height:18px;font-size:9px;">👤</span>Ace</div>
                <div class="org-func-member"><span class="org-member-dot" style="background:#854d27;width:18px;height:18px;font-size:9px;">👤</span>JP</div>
              </div>
              <ul class="org-func-duties">
                <li>Physical file organization</li>
                <li>Google Drive management</li>
                <li>Client permanent files</li>
                <li>Document scanning &amp; archiving</li>
              </ul>
            </div>

            <!-- 8. DISBURSEMENT TEAM -->
            <div class="org-func-card" style="border-color:#b91c1c;">
              <div class="org-func-icon" style="background:#b91c1c;">🪙</div>
              <div class="org-func-title" style="color:#b91c1c;">DISBURSEMENT TEAM</div>
              <div class="org-func-members">
                <div class="org-func-member"><span class="org-member-dot" style="background:#b91c1c;width:18px;height:18px;font-size:9px;">👤</span>Ace</div>
                <div class="org-func-member"><span class="org-member-dot" style="background:#b91c1c;width:18px;height:18px;font-size:9px;">👤</span>Kayla</div>
              </div>
              <ul class="org-func-duties">
                <li>Process payments (vendors, government, and other obligations)</li>
                <li>Disbursement monitoring</li>
                <li>Supporting documentation &amp; filing</li>
              </ul>
            </div>

            <!-- 9. MEETING & SCHEDULING TEAM -->
            <div class="org-func-card" style="border-color:#1b2c47;">
              <div class="org-func-icon" style="background:#1b2c47;">📅</div>
              <div class="org-func-title" style="color:#1b2c47;">MEETING &amp; SCHEDULING TEAM</div>
              <div class="org-func-members">
                <div class="org-func-member"><span class="org-member-dot" style="background:#1b2c47;width:18px;height:18px;font-size:9px;">👤</span>Kayla</div>
              </div>
              <ul class="org-func-duties">
                <li>Schedule client meetings and visits</li>
                <li>Coordinate internal and external meetings</li>
                <li>Maintain team and client calendars</li>
                <li>Send reminders and confirmations</li>
              </ul>
            </div>

          </div>

          <!-- Bottom Personnel Summary Footer -->
          <div class="org-summary-bar">
            <div class="org-summary-col">
              <div class="org-avatar-icon" style="background:#132a4a;width:42px;height:42px;font-size:18px;">👥</div>
              <div>
                <div style="font-size:11.5px;font-weight:800;color:#0f172a;">TOTAL PERSONNEL</div>
                <div style="font-size:24px;font-weight:900;color:#0f172a;line-height:1.1;">20</div>
              </div>
            </div>

            <div class="org-summary-col">
              <div class="org-avatar-icon" style="background:#156c42;width:42px;height:42px;font-size:18px;">👤</div>
              <div>
                <div style="font-size:11.5px;font-weight:800;color:#0f172a;">2 OWNERS</div>
                <div style="font-size:11px;color:#334155;line-height:1.35;">&bull; Kenneth Castillo<br>&bull; Monica Castillo</div>
              </div>
            </div>

            <div class="org-summary-col">
              <div class="org-avatar-icon" style="background:#0d56a6;width:42px;height:42px;font-size:18px;">👥</div>
              <div>
                <div style="font-size:11.5px;font-weight:800;color:#0f172a;">6 TEAM LEADERS</div>
                <div style="font-size:11px;color:#334155;line-height:1.35;display:grid;grid-template-columns:1fr 1fr;gap:0 10px;">
                  <span>&bull; Angel</span><span>&bull; Lawrence</span>
                  <span>&bull; Moniks</span><span>&bull; Joie</span>
                  <span>&bull; Erika</span><span>&bull; Monica (MAC)</span>
                </div>
              </div>
            </div>

            <div class="org-summary-col">
              <div class="org-avatar-icon" style="background:#6b21a8;width:42px;height:42px;font-size:18px;">👥</div>
              <div>
                <div style="font-size:11.5px;font-weight:800;color:#0f172a;">12 TEAM MEMBERS</div>
                <div style="font-size:11px;color:#334155;line-height:1.35;">Members under the<br>different teams</div>
              </div>
            </div>
          </div>
        </div>

        <!-- Company Directory & Reporting Lines Table -->
        <div class="table-card">
          <div class="table-card-header">
            <span class="table-card-title">Company Directory &amp; Reporting Lines (20 Personnel + Registered HRIS Accounts)</span>
          </div>
          <div class="table-wrapper">
            <table class="enterprise-table">
              <thead>
                <tr>
                  <th>Personnel Name</th>
                  <th>Assigned Core Team</th>
                  <th>Role / Designation</th>
                  <th>Functional Sub-Group(s)</th>
                  <th>Immediate Supervisor</th>
                </tr>
              </thead>
              <tbody>
                <tr><td><b>Kenneth Castillo</b></td><td>Executive Management</td><td>Owner / Manager</td><td>Executive Oversight</td><td>—</td></tr>
                <tr><td><b>Monica Castillo</b></td><td>Executive / Team MAC</td><td>Owner / Dept. Head &amp; Team Leader</td><td>Executive Oversight / Team MAC</td><td>Kenneth Castillo</td></tr>
                <tr><td><b>Angel</b></td><td>Team Angel</td><td>Team Leader</td><td>Marketing Team</td><td>Kenneth &amp; Monica Castillo</td></tr>
                <tr><td><b>Joie</b></td><td>Team Joie</td><td>Team Leader</td><td>Core Accounting Operations</td><td>Kenneth &amp; Monica Castillo</td></tr>
                <tr><td><b>Moniks</b></td><td>Team Monja</td><td>Co-Team Leader</td><td>Billing Team</td><td>Kenneth &amp; Monica Castillo</td></tr>
                <tr><td><b>Lawrence</b></td><td>Team Monja</td><td>Co-Team Leader</td><td>BIR LOA Team</td><td>Kenneth &amp; Monica Castillo</td></tr>
                <tr><td><b>Erika</b></td><td>Team Erika</td><td>Team Leader</td><td>Billing Team</td><td>Kenneth &amp; Monica Castillo</td></tr>
                <tr><td><b>Christian</b></td><td>Team Angel</td><td>Team Member</td><td>Creative Team</td><td>Angel</td></tr>
                <tr><td><b>Rose</b></td><td>Team Angel</td><td>Team Member</td><td>Core Accounting Operations</td><td>Angel</td></tr>
                <tr><td><b>Jess</b></td><td>Team Angel</td><td>Cashier (KM Bayad Center)</td><td>Bayad Center Operations</td><td>Angel</td></tr>
                <tr><td><b>Beyonce</b></td><td>Team Joie</td><td>Team Member</td><td>Marketing Team, SEC Team</td><td>Joie</td></tr>
                <tr><td><b>Sheila</b></td><td>Team Joie</td><td>Team Member</td><td>Marketing Team, Collection Team</td><td>Joie</td></tr>
                <tr><td><b>JP</b></td><td>Team Monja</td><td>Team Member</td><td>Archiving Team</td><td>Moniks &amp; Lawrence</td></tr>
                <tr><td><b>Jash</b></td><td>Team Monja</td><td>Team Member</td><td>SEC Team, Collection Team</td><td>Moniks &amp; Lawrence</td></tr>
                <tr><td><b>Charly</b></td><td>Team Erika</td><td>Team Member</td><td>BIR LOA Team</td><td>Erika</td></tr>
                <tr><td><b>Eli</b></td><td>Team Erika</td><td>Team Member</td><td>Core Accounting Operations</td><td>Erika</td></tr>
                <tr><td><b>Dom</b></td><td>Team Erika</td><td>Team Member</td><td>Core Accounting Operations</td><td>Erika</td></tr>
                <tr><td><b>Ace</b></td><td>Team Erika</td><td>Team Member</td><td>Archiving Team, Disbursement Team</td><td>Erika</td></tr>
                <tr><td><b>Steph</b></td><td>Team MAC</td><td>Team Member</td><td>Creative Team</td><td>Monica Castillo</td></tr>
                <tr><td><b>Kayla</b></td><td>Team MAC</td><td>Team Member</td><td>Creative, Marketing, Disbursement, Meeting &amp; Scheduling</td><td>Monica Castillo</td></tr>
                <?php if(!empty($employees)): foreach($employees as $emp): ?>
                  <tr>
                    <td><b><?=e($emp['full_name'])?></b> <span class="tier-pill standard"><?=e($emp['employee_code'])?></span></td>
                    <td><?=e($emp['department'] ?: 'Assigned by HR')?></td>
                    <td><?=e($emp['position'] ?: 'Team Member')?></td>
                    <td>Registered HRIS Account</td>
                    <td><?=e($emp['supervisor'] ?: 'Team Leader')?></td>
                  </tr>
                <?php endforeach; endif; ?>
              </tbody>
            </table>
          </div>
        </div>

      </section>
      <?php endif; ?>

      <!-- ============================================== -->
      <!-- TAB 6: ATTENDANCE & TIME                       -->
      <!-- ============================================== -->
      <!-- 6. Attendance (DTR) -->
      <section class="view-section" id="view-time-in-out">
        <!-- Daily Office Shift Attendance (DTR — HRIS-G3) -->
        <div class="client-portfolio-header">
          <h1>Daily Office Attendance (DTR) &amp; Client Visits</h1>
          <p>Record regular office shift Time In / Time Out, view cutoff DTR calendar, and track GPS-verified off-site client visits</p>
        </div>

        <?php if (!empty($missingDtrDates)): ?>
        <div class="card" style="padding:14px 18px;margin-bottom:16px;background:#fef2f2;border:1px solid #fecaca;">
          <div style="display:flex;align-items:flex-start;justify-content:space-between;gap:12px;flex-wrap:wrap;">
            <div>
              <b style="color:#b91c1c;font-size:14px;">&#9888; Missing Attendance Alert (<?=count($missingDtrDates)?> Past Date<?=count($missingDtrDates)===1?'':'s'?> in <?=e($dtrCutoffLabel)?>)</b>
              <p style="font-size:12.5px;color:#7f1d1d;margin:4px 0 8px;">The following past workday(s) have no complete Time In/Out record and no filed leave. Please submit a Manual DTR Entry or file a Leave Request:</p>
              <div style="display:flex;flex-wrap:wrap;gap:6px;">
                <?php foreach ($missingDtrDates as $mDate => $mReason): ?>
                  <button type="button" class="btn-secondary quick-fill-dtr-date" data-date="<?=e($mDate)?>" title="<?=e($mReason)?>" style="padding:4px 9px;font-size:11.5px;background:#fff;border-color:#fca5a5;color:#991b1b;font-weight:700;">
                    <?=e(date('M j (D)', strtotime($mDate)))?> &mdash; Log DTR
                  </button>
                <?php endforeach; ?>
              </div>
            </div>
            <button type="button" class="btn-primary" onclick="document.getElementById('openLeaveModalBtn')?.click();" style="background:#b91c1c;padding:7px 12px;font-size:12px;">+ File Leave Instead</button>
          </div>
        </div>
        <?php endif; ?>

        <!-- Semi-Monthly Cutoff Calendar View -->
        <div class="card" style="padding:16px 18px;margin-bottom:18px;">
          <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;margin-bottom:12px;">
            <div>
              <h3 style="margin:0;font-size:15px;">Cutoff DTR Calendar &mdash; <?=e($dtrCutoffLabel)?></h3>
              <div style="display:flex;gap:10px;flex-wrap:wrap;margin-top:4px;font-size:11px;color:var(--text-muted);">
                <span><b style="color:#15803d;">&#9679;</b> Clock Punch</span>
                <span><b style="color:#d97706;">&#9679;</b> Manual Entry</span>
                <span><b style="color:#1d4ed8;">&#9679;</b> Filed Leave</span>
                <span><b style="color:#7c3aed;">&#9679;</b> Holiday</span>
                <span><b style="color:#dc2626;">&#9679;</b> Missing DTR (click to log)</span>
              </div>
            </div>
            <form method="get" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin:0;" onsubmit="sessionStorage.setItem('hris_reopen_tab','view-time-in-out');">
              <input type="month" name="dtr_ym" value="<?=e($dtrYm)?>" style="padding:6px 9px;border:1px solid var(--border);border-radius:6px;font-size:12.5px;">
              <select name="dtr_cutoff" style="padding:6px 9px;border:1px solid var(--border);border-radius:6px;font-size:12.5px;font-weight:600;">
                <option value="1" <?=$dtrCutoff==='1'?'selected':''?>>1st Cutoff (1 – 15)</option>
                <option value="2" <?=$dtrCutoff==='2'?'selected':''?>>2nd Cutoff (16 – <?=$dtrLastDay?>)</option>
              </select>
              <button type="submit" class="btn-primary" style="padding:6px 12px;font-size:12px;">View Cutoff</button>
            </form>
          </div>

          <div style="overflow-x:auto;-webkit-overflow-scrolling:touch;padding-bottom:4px;">
          <div style="min-width:560px;">
          <div style="display:grid;grid-template-columns:repeat(7,minmax(0,1fr));gap:6px;text-align:center;font-size:11px;font-weight:800;color:#64748b;margin-bottom:6px;">
            <div>Mon</div><div>Tue</div><div>Wed</div><div>Thu</div><div>Fri</div><div>Sat</div><div>Sun</div>
          </div>
          <div style="display:grid;grid-template-columns:repeat(7,minmax(0,1fr));gap:6px;">
            <?php
              $firstDow = (int)date('N', strtotime($dtrCutoffStart)); // 1=Mon..7=Sun
              for ($pad = 1; $pad < $firstDow; $pad++):
            ?>
              <div style="min-height:68px;background:#f8fafc;border-radius:8px;opacity:0.4;"></div>
            <?php endfor; ?>
            <?php for ($dNum = $dtrStartDay; $dNum <= $dtrEndDay; $dNum++):
              $dStr = sprintf('%s-%02d', $dtrYm, $dNum);
              $dow = (int)date('N', strtotime($dStr));
              $isWeekend = ($dow >= 6);
              $log = $dtrByDate[$dStr] ?? null;
              $lv  = $leaveByDate[$dStr] ?? null;
              $hol = $holidayByDate[$dStr] ?? null;
              $isMissing = isset($missingDtrDates[$dStr]);
              $isToday = ($dStr === $todayYmd);

              $bg = '#ffffff'; $bdr = '#e2e8f0'; $badgeTxt = ''; $badgeClr = '#64748b';
              if ($log) {
                  $isMan = !empty($log['is_manual']) || (($log['entry_source'] ?? '') === 'manual');
                  $bg = $isMan ? '#fffbeb' : '#f0fdf4';
                  $bdr = $isMan ? '#fcd34d' : '#86efac';
                  $badgeClr = $isMan ? '#b45309' : '#15803d';
                  $tIn = date('g:iA', strtotime((string)$log['time_in']));
                  $tOut = !empty($log['time_out']) ? date('g:iA', strtotime((string)$log['time_out'])) : 'Active';
                  $badgeTxt = ($isMan ? 'Manual: ' : '') . "{$tIn}–{$tOut}";
              } elseif ($lv) {
                  $bg = '#eff6ff'; $bdr = '#93c5fd'; $badgeClr = '#1d4ed8';
                  $badgeTxt = ($lv['leave_type'] ?? 'Leave') . ' (' . ($lv['status'] ?? 'Pending') . ')';
              } elseif ($hol) {
                  $bg = '#f5f3ff'; $bdr = '#c4b5fd'; $badgeClr = '#6d28d9';
                  $badgeTxt = $hol;
              } elseif ($isMissing) {
                  $bg = '#fef2f2'; $bdr = '#fca5a5'; $badgeClr = '#dc2626';
                  $badgeTxt = 'Missing DTR';
              } elseif ($isWeekend) {
                  $bg = '#f8fafc'; $bdr = '#e2e8f0'; $badgeClr = '#94a3b8';
                  $badgeTxt = 'Weekend';
              }
            ?>
              <div class="<?=$isMissing ? 'quick-fill-dtr-date' : ''?>" data-date="<?=e($dStr)?>" style="min-height:68px;padding:6px 7px;border-radius:8px;background:<?=$bg?>;border:<?=$isToday ? '2px solid #2563eb' : '1px solid ' . $bdr?>;<?=$isMissing ? 'cursor:pointer;' : ''?>display:flex;flex-direction:column;justify-content:space-between;text-align:left;">
                <div style="display:flex;justify-content:space-between;align-items:center;">
                  <b style="font-size:12px;color:#0f172a;"><?=$dNum?></b>
                  <?php if ($isToday): ?><span style="font-size:9px;background:#2563eb;color:#fff;padding:1px 4px;border-radius:4px;font-weight:700;">TODAY</span><?php endif; ?>
                </div>
                <?php if ($badgeTxt !== ''): ?>
                  <div style="font-size:10px;font-weight:700;color:<?=$badgeClr?>;line-height:1.25;overflow:hidden;text-overflow:ellipsis;"><?=e($badgeTxt)?></div>
                <?php endif; ?>
              </div>
            <?php endfor; ?>
          </div>
          </div>
          </div>
        </div>

        <div class="card" style="padding:18px 20px; margin-bottom:18px;">
          <div style="display:flex; align-items:center; justify-content:space-between; gap:14px; flex-wrap:wrap;">
            <div>
              <h3 style="font-size:15.5px; margin:0 0 4px;">Daily Office Shift Punch (<?=date('D, M j, Y')?>)</h3>
              <p style="font-size:12.5px; color:var(--text-muted); margin:0;">
                <?php if ($todayDtr && !empty($todayDtr['time_out'])): ?>
                  Shift completed: <b><?=e(date('g:i A', strtotime((string)$todayDtr['time_in'])))?></b> &ndash; <b><?=e(date('g:i A', strtotime((string)$todayDtr['time_out'])))?></b> (<?=number_format((float)$todayDtr['hours_worked'], 2)?> hrs<?=$todayDtr['late_mins'] > 0 ? ', ' . (int)$todayDtr['late_mins'] . ' min late' : ', On time'?>)
                <?php elseif ($todayDtr): ?>
                  Currently clocked in since <b><?=e(date('g:i A', strtotime((string)$todayDtr['time_in'])))?></b><?=$todayDtr['late_mins'] > 0 ? ' (' . (int)$todayDtr['late_mins'] . ' min late)' : ' (On time)'?>
                <?php else: ?>
                  Standard shift: <b>8:00–8:15 AM</b> flexi grace (no deduction if out at <b>5:00–5:15 PM</b>). Clock-in at <b>8:16 AM onwards</b> is deducted from 8:00 AM.
                <?php endif; ?>
              </p>
            </div>
            <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
              <input type="text" id="dtrRemarksInput" placeholder="Optional shift remarks..." style="padding:8px 10px; border:1px solid var(--border); border-radius:6px; font-size:13px; min-width:200px;">
              <?php if (!$todayDtr): ?>
                <button type="button" class="btn-primary dtr-punch-btn" data-dtr-action="clock_in">Clock In (Office Shift)</button>
              <?php elseif (empty($todayDtr['time_out'])): ?>
                <button type="button" class="btn-primary dtr-punch-btn" data-dtr-action="clock_out" style="background:#dc2626;">Clock Out (End Shift)</button>
              <?php else: ?>
                <span class="health-pill healthy">Shift Completed Today</span>
              <?php endif; ?>
            </div>
          </div>
          <?php if (!empty($myDtrLogs)): ?>
          <div class="table-wrapper" style="margin-top:14px; overflow-x:auto;">
            <table class="enterprise-table">
              <thead><tr><th>Date</th><th>Time In</th><th>Time Out</th><th>Late (Mins)</th><th>Hours Worked</th><th>Source</th><th>Remarks</th></tr></thead>
              <tbody>
                <?php foreach (array_slice($myDtrLogs, 0, 15) as $dl):
                  $isManual = !empty($dl['is_manual']) || (($dl['entry_source'] ?? '') === 'manual');
                ?>
                <tr>
                  <td><b><?=e(date('D, M j, Y', strtotime((string)$dl['work_date'])))?></b></td>
                  <td><?=e(date('g:i A', strtotime((string)$dl['time_in'])))?></td>
                  <td><?=!empty($dl['time_out']) ? e(date('g:i A', strtotime((string)$dl['time_out']))) : '<span class="visit-pending">Active shift</span>'?></td>
                  <td><?=(int)$dl['late_mins'] > 0 ? '<span style="color:#dc2626;font-weight:700;">' . (int)$dl['late_mins'] . ' min</span>' : '<span style="color:#15803d;">On time</span>'?></td>
                  <td><?=!empty($dl['time_out']) ? number_format((float)$dl['hours_worked'], 2) . ' hrs' : '—'?></td>
                  <td>
                    <?php if ($isManual): ?>
                      <span class="health-pill review" title="Manually entered<?=!empty($dl['entered_by_name']) ? ' by ' . e((string)$dl['entered_by_name']) : ''?>">Manual Entry</span>
                      <?php if (!empty($dl['entered_by_name'])): ?>
                        <div style="font-size:10.5px;color:var(--text-muted);margin-top:2px;">by <?=e((string)$dl['entered_by_name'])?></div>
                      <?php endif; ?>
                    <?php else: ?>
                      <span class="health-pill healthy">Clock Punch</span>
                    <?php endif; ?>
                  </td>
                  <td><?=e($dl['remarks'] ?: 'Office Shift')?></td>
                </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
          <?php endif; ?>

          <!-- Manual / Backdated Attendance Entry (Tracked) -->
          <details id="manualDtrDetails" style="margin-top:14px;background:#f8fafc;border:1px solid var(--border);border-radius:10px;padding:12px 14px;">
            <summary style="cursor:pointer;font-weight:700;font-size:13px;color:var(--text-dark);">+ Manual / Backdated Attendance Entry (Tracked in Audit Log)</summary>
            <form id="manualDtrForm" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:10px;margin-top:12px;align-items:end;">
              <?php if (is_hr($u) && !empty($employees)): ?>
              <label style="display:flex;flex-direction:column;gap:4px;font-size:12px;font-weight:600;">
                <span>Employee</span>
                <select name="employee_id" style="padding:7px 9px;border:1px solid var(--border);border-radius:6px;">
                  <?php foreach ($employees as $empOpt): ?>
                    <option value="<?=(int)$empOpt['id']?>" <?=(int)$empOpt['id']===(int)($me['id']??0)?'selected':''?>><?=e($empOpt['full_name'].' ('.$empOpt['employee_code'].')')?></option>
                  <?php endforeach; ?>
                </select>
              </label>
              <?php endif; ?>
              <label style="display:flex;flex-direction:column;gap:4px;font-size:12px;font-weight:600;">
                <span>Attendance Date *</span>
                <input type="date" name="work_date" max="<?=date('Y-m-d')?>" value="<?=date('Y-m-d')?>" required style="padding:7px 9px;border:1px solid var(--border);border-radius:6px;">
              </label>
              <label style="display:flex;flex-direction:column;gap:4px;font-size:12px;font-weight:600;">
                <span>Time In *</span>
                <input type="time" name="time_in" value="08:00" required style="padding:7px 9px;border:1px solid var(--border);border-radius:6px;">
              </label>
              <label style="display:flex;flex-direction:column;gap:4px;font-size:12px;font-weight:600;">
                <span>Time Out (optional)</span>
                <input type="time" name="time_out" value="17:00" style="padding:7px 9px;border:1px solid var(--border);border-radius:6px;">
              </label>
              <label style="display:flex;flex-direction:column;gap:4px;font-size:12px;font-weight:600;grid-column:span 2;">
                <span>Reason for Manual / Backdated Entry *</span>
                <input type="text" name="remarks" required placeholder="e.g. Forgot to clock in / Field work / System offline" style="padding:7px 9px;border:1px solid var(--border);border-radius:6px;">
              </label>
              <div>
                <button type="submit" class="btn-primary" style="width:100%;padding:8px 12px;font-size:12.5px;">Save Manual DTR</button>
              </div>
            </form>
            <p style="font-size:11.5px;color:#b45309;margin:8px 0 0;">Note: All manually entered or backdated attendance logs are permanently flagged as <b>Manual Entry</b> with the submitter's name and recorded in the audit trail.</p>
          </details>
        </div>

        <div class="client-portfolio-header" style="margin-top:8px;">
          <h2 style="font-size:18px; margin:0 0 2px;">Off-Site Client Visit (GPS)</h2>
          <p>Location-verified time-in and time-out for off-site client activities</p>
        </div>
        <div class="card location-permission-card">
          <div class="location-state"><div class="location-state-icon">⌖</div><div><h3 id="locationStatusTitle">Location permission required</h3><p id="locationStatusText">Allow precise location access on this device. Time and date will not be recorded if access is denied or unavailable.</p><span class="location-required">Required on web and mobile</span><div class="location-readout" id="locationReadout"></div><div class="geo-warning" id="geoWarning"></div></div></div>
          <div class="client-visit-controls">
            <label class="visit-remarks-field"><span>Remarks / Client or purpose</span><input id="visitRemarks" maxlength="500" placeholder="Example: ABC Corp – document pickup" value="<?=e($activeClientVisit['remarks']??'')?>" <?=$activeClientVisit?'disabled':''?>></label>
            <?php if($activeClientVisit): ?>
              <button class="btn-primary geo-attendance-button" data-action="time_out">Time Out</button>
            <?php else: ?>
              <button class="btn-primary geo-attendance-button" data-action="time_in">Time In</button>
            <?php endif; ?>
            <button class="btn-secondary" type="button" id="enableLocationButton">Allow Location</button>
          </div>
        </div>
        <div class="table-card">
          <div class="table-card-header"><span class="table-card-title">Client Visit</span><span style="font-size:12px;color:var(--text-muted);">Server-recorded timestamps · Device geolocation required</span></div>
          <div class="table-wrapper">
            <table class="enterprise-table client-visit-table">
              <thead><tr><th>Date</th><th>TIME IN / LOCATION</th><th>TIME OUT / LOCATION</th><th>Remarks</th></tr></thead>
              <tbody>
                <?php if(!$clientVisits): ?><tr><td colspan="4" style="text-align:center;padding:30px;color:var(--text-muted);">No client visits recorded yet.</td></tr><?php endif; ?>
                <?php foreach($clientVisits as $visit): 
                  $muniIn = !empty($visit['location_name']) ? $visit['location_name'] : resolve_municipality($visit['time_in_lat'] ?? 0, $visit['time_in_lng'] ?? 0);
                  $muniOut = !empty($visit['time_out_location']) ? $visit['time_out_location'] : (!empty($visit['time_out_lat']) ? resolve_municipality($visit['time_out_lat'] ?? 0, $visit['time_out_lng'] ?? 0) : $muniIn);
                ?>
                <tr>
                  <td><b><?=e(date('D, M j, Y',strtotime($visit['time_in'])))?></b></td>
                  <td class="visit-time-cell">
                    <div class="visit-time-text"><?=e(date('g:i A',strtotime($visit['time_in'])))?></div>
                    <div class="visit-municipality"><?=e($muniIn)?></div>
                    <div class="visit-location-links">
                      <a target="_blank" rel="noopener" href="https://www.google.com/maps?q=<?=e($visit['time_in_lat'].','.$visit['time_in_lng'])?>">View time-in location</a>
                    </div>
                  </td>
                  <td class="visit-time-cell">
                    <?php if(!empty($visit['time_out'])): ?>
                      <div class="visit-time-text"><?=e(date('g:i A',strtotime($visit['time_out'])))?></div>
                      <div class="visit-municipality"><?=e($muniOut)?></div>
                      <div class="visit-location-links">
                        <a target="_blank" rel="noopener" href="https://www.google.com/maps?q=<?=e($visit['time_out_lat'].','.$visit['time_out_lng'])?>">View time-out location</a>
                      </div>
                    <?php else: ?>
                      <span class="visit-pending">Active visit</span>
                    <?php endif; ?>
                  </td>
                  <td><?=e($visit['remarks']?:'—')?></td>
                </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>

      </section>

      <!-- 7. Request for OT (All Employees & Admins) -->
      <section class="view-section" id="view-request-ot">
        <div class="section-header" style="margin-bottom:18px;">
          <div>
            <h1 style="font-size:24px;font-weight:800;color:var(--text-dark,#0f172a);margin:0 0 4px;">Request for Overtime (OT)</h1>
            <p style="font-size:13.5px;color:var(--text-muted,#64748b);margin:0;">File overtime hours, track supervisor approvals, and view payroll credit status</p>
          </div>
        </div>

        <!-- OT Stats Metrics Row -->
        <div class="stats-4col-row" style="margin-bottom:18px;">
          <div class="card stat-metric-card">
            <span class="stat-metric-label">TOTAL OT FILED</span>
            <span class="stat-metric-value"><?=number_format($totalOtHours, 1)?> hrs</span>
            <span class="stat-metric-subtext">Overall recorded</span>
          </div>
          <div class="card stat-metric-card">
            <span class="stat-metric-label">APPROVED OT</span>
            <span class="stat-metric-value" style="color:#059669;"><?=number_format($approvedOtHours, 1)?> hrs</span>
            <span class="stat-metric-subtext">Ready for payroll credit</span>
          </div>
          <div class="card stat-metric-card">
            <span class="stat-metric-label">PENDING REVIEW</span>
            <span class="stat-metric-value" style="color:#d97706;"><?=number_format($pendingOtHours, 1)?> hrs</span>
            <span class="stat-metric-subtext">Awaiting admin review</span>
          </div>
          <div class="card stat-metric-card">
            <span class="stat-metric-label">PAYROLL CYCLE</span>
            <span class="stat-metric-value" style="color:var(--blue,#2563eb);">Current</span>
            <span class="stat-metric-subtext">Bi-monthly cutoff</span>
          </div>
        </div>

        <div class="ot-layout-grid">
          <!-- Left: Filing Form -->
          <div class="ot-form-card">
            <h3>File Overtime (OT)</h3>
            <p>Indicate how many hours of overtime you rendered, the date, and the specific engagement tasks.</p>
            
            <div id="otAlert" class="ot-alert"></div>

            <form id="otRequestForm">
              <div class="ot-form-group">
                <label for="otDate">Date of Overtime *</label>
                <input type="date" id="otDate" name="ot_date" value="<?=date('Y-m-d')?>" required max="<?=date('Y-m-d')?>">
              </div>

              <div class="ot-form-group">
                <label for="otHours">Overtime Hours *</label>
                <div class="ot-hours-input-wrap">
                  <input type="number" id="otHours" name="ot_hours" step="0.01" min="0.25" max="24" value="2.00" placeholder="e.g. 2.50" required>
                  <span class="ot-hours-unit">hours</span>
                </div>
                <div id="otAutoCalcNote" style="font-size:11.5px;color:#0369a1;font-weight:600;margin-top:4px;">Auto-computed from Scheduled Time: 2 hrs 0 mins (2.00 hrs)</div>
                <div class="ot-quick-pills">
                  <span style="font-size:11px;color:#64748b;line-height:22px;margin-right:2px;">Quick select:</span>
                  <button type="button" class="ot-quick-pill" data-hours="1.0">+1.0 hr</button>
                  <button type="button" class="ot-quick-pill" data-hours="2.0">+2.0 hrs</button>
                  <button type="button" class="ot-quick-pill" data-hours="3.0">+3.0 hrs</button>
                  <button type="button" class="ot-quick-pill" data-hours="4.0">+4.0 hrs</button>
                </div>
              </div>

              <div class="ot-form-group">
                <label>Scheduled Time (Optional)</label>
                <div class="ot-time-grid">
                  <div>
                    <input type="time" id="otStartTime" name="start_time" value="17:00">
                    <span style="font-size:10.5px;color:#64748b;display:block;margin-top:2px;">From</span>
                  </div>
                  <div>
                    <input type="time" id="otEndTime" name="end_time" value="19:00">
                    <span style="font-size:10.5px;color:#64748b;display:block;margin-top:2px;">To</span>
                  </div>
                </div>
              </div>

              <div class="ot-form-group">
                <label for="otPurpose">Task Purpose / Client Engagement *</label>
                <textarea id="otPurpose" name="task_purpose" rows="3" placeholder="Example: BIR Form 2551Q quarterly preparation for ABC Corp, or urgent financial statement consolidation..." required></textarea>
              </div>

              <button type="submit" class="btn-primary" id="btnSubmitOt" style="width:100%;justify-content:center;padding:11px;font-size:13.5px;">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="margin-right:6px;"><path d="M22 2L11 13"></path><polygon points="22 2 15 22 11 13 2 9 22 2"></polygon></svg>
                Submit OT Request
              </button>
            </form>
          </div>

          <!-- Right: OT Request History Table -->
          <div class="table-card" style="margin-top:0;">
            <div class="table-card-header">
              <div>
                <span class="table-card-title">My Overtime (OT) History</span>
                <span style="font-size:12px;color:var(--text-muted);display:block;">Record of submitted overtime requests &amp; supervisor approvals</span>
              </div>
            </div>
            <div class="table-wrapper" style="overflow-x:auto;">
              <table class="enterprise-table" id="otHistoryTable" style="min-width:620px;">
                <thead>
                  <tr>
                    <th>Date</th>
                    <th>OT Hours</th>
                    <th>Time Period</th>
                    <th>Reason / Client Task</th>
                    <th>Status</th>
                    <th>Approver</th>
                  </tr>
                </thead>
                <tbody>
                  <?php if(!$overtimeRequests): ?>
                    <tr><td colspan="6" style="text-align:center;padding:30px;color:var(--text-muted);">No overtime requests filed yet.</td></tr>
                  <?php endif; ?>
                  <?php foreach($overtimeRequests as $ot): 
                    $badgeClass = 'ot-status-pending';
                    if($ot['status'] === 'Approved') $badgeClass = 'ot-status-approved';
                    elseif($ot['status'] === 'Rejected') $badgeClass = 'ot-status-rejected';
                    $timeRange = '—';
                    if(!empty($ot['start_time']) && !empty($ot['end_time'])) {
                      $timeRange = date('g:i A', strtotime($ot['start_time'])).' – '.date('g:i A', strtotime($ot['end_time']));
                    } elseif(!empty($ot['start_time'])) {
                      $timeRange = 'From '.date('g:i A', strtotime($ot['start_time']));
                    }
                  ?>
                  <tr>
                    <td><b><?=e(date('D, M j, Y', strtotime($ot['ot_date'])))?></b></td>
                    <td><b style="color:var(--blue,#2563eb);font-size:14px;"><?=e(number_format($ot['ot_hours'], 1))?> hrs</b></td>
                    <td><span style="font-size:12px;color:#475569;"><?=e($timeRange)?></span></td>
                    <td><?=e($ot['task_purpose'])?></td>
                    <td><span class="ot-status-badge <?=$badgeClass?>"><?=e($ot['status'])?></span></td>
                    <td>
                      <?php if($ot['status'] === 'Approved'): ?>
                        <span style="font-size:12px;color:#059669;font-weight:600;"><?=e($ot['approved_by'] ?: 'Kenneth Castillo')?></span>
                        <span style="font-size:10.5px;color:#64748b;display:block;"><?=e(!empty($ot['approved_at']) ? date('M j, Y', strtotime($ot['approved_at'])) : '')?></span>
                      <?php elseif($ot['status'] === 'Rejected'): ?>
                        <span style="font-size:12px;color:#dc2626;font-weight:600;">Disapproved</span>
                        <span style="font-size:10.5px;color:#64748b;display:block;"><?=e($ot['admin_remarks'] ?: '')?></span>
                      <?php else: ?>
                        <span style="font-size:12px;color:#d97706;font-weight:600;">Pending Review</span>
                      <?php endif; ?>
                    </td>
                  </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          </div>
        </div>
      </section>

      <!-- 6.2 Leave Balances Dashboard (Live DB-Backed — HRIS-G2 / HRIS-10) -->
      <section class="view-section" id="view-leave-balances">
        <div class="section-header" style="margin-bottom:16px;">
          <div>
            <h1 style="font-size:22px; font-weight:800; color:var(--text-dark);">Leave Balances &amp; Filing</h1>
            <p style="font-size:13px; color:var(--text-muted);">Annual Allocation: <b>10 Vacation Leave (VL)</b> &amp; <b>10 Sick Leave (SL)</b> per year. Emergency absences are deducted from VL or SL.</p>
          </div>
          <button type="button" class="btn-primary" id="openLeaveModalBtn">+ File Leave Request</button>
        </div>
        <div class="stats-4col-row" style="grid-template-columns:repeat(3,minmax(0,1fr));">
          <div class="card stat-metric-card"><span class="stat-metric-label">VACATION LEAVE (VL)</span><span class="stat-metric-value"><?=number_format((float)$myLeaveBal['vl_balance'], 1)?> days</span><span class="stat-metric-subtext">Used: <?=number_format((float)$myLeaveBal['vl_used'], 1)?> days · Default 10/yr</span></div>
          <div class="card stat-metric-card"><span class="stat-metric-label">SICK LEAVE (SL)</span><span class="stat-metric-value"><?=number_format((float)$myLeaveBal['sl_balance'], 1)?> days</span><span class="stat-metric-subtext">Used: <?=number_format((float)$myLeaveBal['sl_used'], 1)?> days · Default 10/yr</span></div>
          <div class="card stat-metric-card"><span class="stat-metric-label">TOTAL AVAILABLE (VL + SL)</span><span class="stat-metric-value" style="color:var(--blue);"><?=number_format($totalLeaveAvailable, 1)?> days</span><span class="stat-metric-subtext">Live Database Balance</span></div>
        </div>

        <div class="dashboard-grid-2col">
          <div class="table-card">
            <div class="table-card-header"><span class="table-card-title">My Leave Filing &amp; Approval History</span></div>
            <div class="table-wrapper" style="overflow-x:auto;">
              <table class="enterprise-table">
                <thead><tr><th>Type</th><th>Dates</th><th>Days</th><th>Reason</th><th>Status</th></tr></thead>
                <tbody>
                  <?php if (empty($myLeaveRequests)): ?>
                    <tr><td colspan="5" style="text-align:center;padding:24px;color:var(--text-muted);">No leave requests filed yet. Click "+ File Leave Request" to submit one.</td></tr>
                  <?php else: foreach ($myLeaveRequests as $lr):
                    $lPill = $lr['status'] === 'Approved' ? 'healthy' : ($lr['status'] === 'Rejected' ? 'critical' : 'review');
                  ?>
                    <tr>
                      <td><b><?=e($lr['leave_type'])?></b></td>
                      <td><?=e(date('M j', strtotime((string)$lr['start_date'])))?> – <?=e(date('M j, Y', strtotime((string)$lr['end_date'])))?></td>
                      <td><?=number_format((float)$lr['days'], 1)?></td>
                      <td><?=e($lr['reason'])?></td>
                      <td><span class="health-pill <?=$lPill?>"><?=e($lr['status'])?></span></td>
                    </tr>
                  <?php endforeach; endif; ?>
                </tbody>
              </table>
            </div>
          </div>

          <div class="table-card">
            <div class="table-card-header">
              <span class="table-card-title">Official Holiday &amp; Event Calendar (Live DB)</span>
            </div>
            <?php if (is_hr($u)): ?>
            <form id="addHolidayForm" style="display:flex;gap:8px;flex-wrap:wrap;padding:12px 16px;background:#f8fafc;border-bottom:1px solid var(--border-light);align-items:center;">
              <input type="date" name="holiday_date" value="<?=date('Y-m-d')?>" required style="padding:6px 8px;border:1px solid var(--border);border-radius:6px;font-size:12px;">
              <input type="text" name="name" placeholder="Holiday / Event name..." required style="flex:1;min-width:140px;padding:6px 9px;border:1px solid var(--border);border-radius:6px;font-size:12px;">
              <select name="classification" style="padding:6px 8px;border:1px solid var(--border);border-radius:6px;font-size:12px;">
                <option value="Regular Holiday">Regular Holiday</option>
                <option value="Special Non-Working">Special Non-Working</option>
                <option value="Company Event">Company Event</option>
              </select>
              <button type="submit" class="btn-primary" style="padding:6px 11px;font-size:12px;">+ Add</button>
            </form>
            <?php endif; ?>
            <div class="table-wrapper" style="overflow-x:auto;">
              <table class="enterprise-table">
                <thead><tr><th>Date</th><th>Holiday / Event</th><th>Classification</th><?php if (is_hr($u)): ?><th>Action</th><?php endif; ?></tr></thead>
                <tbody>
                  <?php if (empty($companyHolidays)): ?>
                    <tr><td colspan="<?=is_hr($u) ? 4 : 3?>" style="text-align:center;padding:20px;color:var(--text-muted);">No holidays or events configured yet.</td></tr>
                  <?php else: foreach ($companyHolidays as $ch): ?>
                    <tr>
                      <td><b><?=e(date('M d, Y', strtotime((string)$ch['holiday_date'])))?></b></td>
                      <td><?=e($ch['name'])?></td>
                      <td><span class="tier-pill <?=$ch['classification']==='Regular Holiday' ? 'enterprise' : 'standard'?>"><?=e($ch['classification'])?></span></td>
                      <?php if (is_hr($u)): ?>
                        <td><button type="button" class="btn-secondary delete-holiday-btn" data-id="<?=(int)$ch['id']?>" style="padding:3px 8px;font-size:11px;color:#dc2626;border-color:#fca5a5;">Remove</button></td>
                      <?php endif; ?>
                    </tr>
                  <?php endforeach; endif; ?>
                </tbody>
              </table>
            </div>
          </div>
        </div>

        <?php if (is_hr($u)): ?>
        <div class="table-card" style="margin-top:18px;">
          <div class="table-card-header"><span class="table-card-title">HR / Admin: Leave Request Approval Queue</span><span style="font-size:12px;color:var(--text-muted);">Approving automatically deducts the employee's leave balance</span></div>
          <div class="table-wrapper" style="overflow-x:auto;">
            <table class="enterprise-table">
              <thead><tr><th>Employee</th><th>Type</th><th>Date Range</th><th>Days</th><th>Reason</th><th>Status</th><th>Action</th></tr></thead>
              <tbody>
                <?php if (empty($allLeaveRequests)): ?>
                  <tr><td colspan="7" style="text-align:center;padding:24px;color:var(--text-muted);">No leave requests submitted by staff yet.</td></tr>
                <?php else: foreach ($allLeaveRequests as $alr):
                  $lPill = $alr['status'] === 'Approved' ? 'healthy' : ($alr['status'] === 'Rejected' ? 'critical' : 'review');
                ?>
                  <tr>
                    <td><b><?=e($alr['employee_name'])?></b><br><small style="color:var(--text-muted);"><?=e($alr['employee_code'])?></small></td>
                    <td><b><?=e($alr['leave_type'])?></b></td>
                    <td><?=e($alr['start_date'])?> &ndash; <?=e($alr['end_date'])?></td>
                    <td><?=number_format((float)$alr['days'], 1)?></td>
                    <td><?=e($alr['reason'])?></td>
                    <td><span class="health-pill <?=$lPill?>"><?=e($alr['status'])?></span></td>
                    <td>
                      <?php if ($alr['status'] === 'Pending'): ?>
                        <div style="display:flex;gap:6px;">
                          <button type="button" class="btn-primary review-leave-btn" data-id="<?=(int)$alr['id']?>" data-decision="Approved" style="padding:5px 10px;font-size:11.5px;background:#059669;">Approve</button>
                          <button type="button" class="btn-secondary review-leave-btn" data-id="<?=(int)$alr['id']?>" data-decision="Rejected" style="padding:5px 10px;font-size:11.5px;color:#dc2626;border-color:#fca5a5;">Reject</button>
                        </div>
                      <?php else: ?>
                        <small style="color:var(--text-muted);">By <?=e($alr['reviewed_by'] ?: 'HR')?></small>
                      <?php endif; ?>
                    </td>
                  </tr>
                <?php endforeach; endif; ?>
              </tbody>
            </table>
          </div>
        </div>
        <?php if (is_hr($u)): ?>
        <!-- HR / Admin: File Leave on Behalf of Other Staff -->
        <div class="table-card" style="margin-top:18px;">
          <div class="table-card-header">
            <div>
              <span class="table-card-title">HR / Admin: File Leave for Employee / Staff</span>
              <div style="font-size:12px;color:var(--text-muted);margin-top:2px;">File Vacation Leave (VL) or Sick Leave (SL) on behalf of any staff member (Full Day, Half Day, or Hours).</div>
            </div>
          </div>
          <form id="adminFileLeaveForm" style="padding:14px 16px;display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:10px;align-items:end;">
            <label style="display:flex;flex-direction:column;gap:4px;font-size:12px;font-weight:600;">
              <span>Select Staff *</span>
              <select name="employee_id" required style="padding:7px 9px;border:1px solid var(--border);border-radius:6px;">
                <?php foreach ($allEmployeeLeaveBalances as $elbOpt): ?>
                  <option value="<?=(int)$elbOpt['id']?>"><?=e($elbOpt['full_name'].' ('.$elbOpt['employee_code'].') — VL:'.number_format((float)$elbOpt['vl_balance'],1).' / SL:'.number_format((float)$elbOpt['sl_balance'],1))?></option>
                <?php endforeach; ?>
              </select>
            </label>
            <label style="display:flex;flex-direction:column;gap:4px;font-size:12px;font-weight:600;">
              <span>Leave Type *</span>
              <select name="leave_type" required style="padding:7px 9px;border:1px solid var(--border);border-radius:6px;">
                <option value="VL">Vacation Leave (VL)</option>
                <option value="SL">Sick Leave (SL)</option>
                <option value="LWOP">Leave Without Pay (LWOP — Unpaid)</option>
              </select>
            </label>
            <label style="display:flex;flex-direction:column;gap:4px;font-size:12px;font-weight:600;">
              <span>Duration Mode *</span>
              <select name="duration_type" id="admLvDurMode" style="padding:7px 9px;border:1px solid var(--border);border-radius:6px;">
                <option value="full_day">Full Day(s)</option>
                <option value="half_day_am">Half Day — AM (0.5d / 4 hrs)</option>
                <option value="half_day_pm">Half Day — PM (0.5d / 4 hrs)</option>
                <option value="hours">Custom Hours (8 hrs = 1 day)</option>
              </select>
            </label>
            <label style="display:flex;flex-direction:column;gap:4px;font-size:12px;font-weight:600;">
              <span>Start Date *</span>
              <input type="date" name="start_date" id="admLvStart" value="<?=date('Y-m-d')?>" required style="padding:7px 9px;border:1px solid var(--border);border-radius:6px;">
            </label>
            <label id="admLvEndWrap" style="display:flex;flex-direction:column;gap:4px;font-size:12px;font-weight:600;">
              <span>End Date *</span>
              <input type="date" name="end_date" id="admLvEnd" value="<?=date('Y-m-d')?>" style="padding:7px 9px;border:1px solid var(--border);border-radius:6px;">
            </label>
            <label id="admLvHoursWrap" style="display:none;flex-direction:column;gap:4px;font-size:12px;font-weight:600;">
              <span>Hours (1–8 hrs)</span>
              <input type="number" name="hours" id="admLvHours" step="0.5" min="1" max="240" value="4" style="padding:7px 9px;border:1px solid var(--border);border-radius:6px;">
            </label>
            <label style="display:flex;flex-direction:column;gap:4px;font-size:12px;font-weight:600;grid-column:span 2;">
              <span>Reason / Remarks *</span>
              <input type="text" name="reason" required placeholder="Reason for leave..." style="padding:7px 9px;border:1px solid var(--border);border-radius:6px;">
            </label>
            <label style="display:flex;align-items:center;gap:6px;font-size:12px;font-weight:600;cursor:pointer;">
              <input type="checkbox" name="auto_approve" value="1" checked> Auto-Approve &amp; Deduct
            </label>
            <div>
              <button type="submit" class="btn-primary" style="width:100%;padding:8px 12px;font-size:12.5px;">File Leave for Staff</button>
            </div>
          </form>
        </div>

        <div class="table-card" style="margin-top:18px;">
          <div class="table-card-header" style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px;">
            <div>
              <span class="table-card-title">HR / Admin: Employee SL &amp; VL Balance Adjustment</span>
              <div style="font-size:12px;color:var(--text-muted);margin-top:2px;">Update remaining Vacation Leave (VL) and Sick Leave (SL) credits manually per employee or via CSV bulk import.</div>
            </div>
            <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
              <a href="leave_api.php?action=download_template" class="btn-secondary" style="text-decoration:none;font-size:12px;padding:6px 10px;">&#8681; Download CSV Template</a>
              <form id="leaveCsvImportForm" enctype="multipart/form-data" style="display:inline-flex;align-items:center;gap:6px;margin:0;">
                <input type="file" name="csv_file" accept=".csv,text/csv" required style="font-size:12px;max-width:200px;">
                <button type="submit" class="btn-primary" style="padding:6px 11px;font-size:12px;">Import CSV</button>
              </form>
            </div>
          </div>
          <div class="table-wrapper" style="overflow-x:auto;">
            <table class="enterprise-table" id="adminLeaveBalancesTable">
              <thead><tr><th>Employee</th><th>Department</th><th>VL Balance (Days)</th><th>SL Balance (Days)</th><th>Used (VL / SL)</th><th>Action</th></tr></thead>
              <tbody>
                <?php foreach ($allEmployeeLeaveBalances as $elb): ?>
                <tr data-emp-id="<?=(int)$elb['id']?>">
                  <td><b><?=e($elb['full_name'])?></b><br><small style="color:var(--text-muted);"><?=e($elb['employee_code'])?></small></td>
                  <td><?=e($elb['department'] ?: '—')?></td>
                  <td><input type="number" step="0.5" min="0" max="60" class="adj-vl-input" value="<?=number_format((float)$elb['vl_balance'], 1, '.', '')?>" style="width:82px;padding:5px 7px;border:1px solid var(--border);border-radius:6px;font-weight:700;"></td>
                  <td><input type="number" step="0.5" min="0" max="60" class="adj-sl-input" value="<?=number_format((float)$elb['sl_balance'], 1, '.', '')?>" style="width:82px;padding:5px 7px;border:1px solid var(--border);border-radius:6px;font-weight:700;"></td>
                  <td style="font-size:12px;color:var(--text-muted);"><?=number_format((float)$elb['vl_used'],1)?> / <?=number_format((float)$elb['sl_used'],1)?></td>
                  <td><button type="button" class="btn-primary save-leave-bal-btn" data-emp-id="<?=(int)$elb['id']?>" style="padding:5px 11px;font-size:12px;">Save</button></td>
                </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>
        <?php endif; ?>
        <?php endif; ?>
      </section>



      <!-- 6.3 Overtime (OT) Filing -->
      <section class="view-section" id="view-overtime-filing">
        <div class="section-header" style="margin-bottom:16px;">
          <div>
            <h1 style="font-size:22px; font-weight:800; color:var(--text-dark);">Overtime (OT) Filing</h1>
            <p style="font-size:13px; color:var(--text-muted);">Submit pre-shift/post-shift overtime requests and track managerial approval</p>
          </div>
          <button class="btn-primary" onclick="alert('File OT form: Specify Shift Date, Number of Hours, and Client Task Justification.')">+ File Overtime (OT)</button>
        </div>
        <div class="table-card">
          <div class="table-card-header"><span class="table-card-title">Recent Overtime Submissions</span></div>
          <div class="table-wrapper">
            <table class="enterprise-table">
              <thead><tr><th>Date</th><th>OT Hours</th><th>Type</th><th>Task Justification</th><th>Approved By</th><th>Status</th></tr></thead>
              <tbody>
                <tr><td>Nov 05, 2026</td><td>2.0 hrs</td><td>Post-Shift</td><td>Year-end financial trial balance audit</td><td>Finance Director</td><td><span class="health-pill healthy">Approved</span></td></tr>
                <tr><td>Oct 28, 2026</td><td>3.0 hrs</td><td>Weekend</td><td>Monthly client billing reconciliation</td><td>Finance Director</td><td><span class="health-pill healthy">Approved</span></td></tr>
              </tbody>
            </table>
          </div>
        </div>

      </section>

      <!-- ============================================== -->
      <!-- TAB 7: PAYROLL & COMPENSATION (DB-LINKED)      -->
      <!-- ============================================== -->
      <?php
        $empPayrollCode = strtoupper(trim((string)($me['employee_code'] ?? $u['code'] ?? '')));
        $empEmailLower  = strtolower(trim((string)($me['email'] ?? $u['email'] ?? '')));

        $myPayslips = [];
        $myComp = [
            'monthly_basic'     => 25000.00,
            'de_minimis'        => 2200.00,
            'taxable_allowance' => 500.00,
        ];
        try {
            $pChk = (int)db()->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'payroll_run_items'")->fetchColumn();
            $pCnt = $pChk ? (int)db()->query("SELECT COUNT(*) FROM payroll_run_items")->fetchColumn() : 0;
            if ($pCnt === 0 && file_exists(__DIR__ . '/../KMC_Payroll/payroll_engine.php')) {
                require_once __DIR__ . '/../KMC_Payroll/payroll_engine.php';
                kmc_payroll_load_store();
            }
            // Match exact employee_code first so duplicate/legacy email records cannot hijack another employee's payslip
            $cRow = null;
            if ($empPayrollCode !== '') {
                $stC = db()->prepare("SELECT * FROM payroll_compensation WHERE UPPER(employee_code) = ? LIMIT 1");
                $stC->execute([$empPayrollCode]);
                $cRow = $stC->fetch();
            }
            if (!$cRow && $empEmailLower !== '') {
                $stC = db()->prepare("SELECT * FROM payroll_compensation WHERE LOWER(email) = ? ORDER BY employee_code DESC LIMIT 1");
                $stC->execute([$empEmailLower]);
                $cRow = $stC->fetch();
            }
            if ($cRow) {
                $myComp = $cRow;
                $empPayrollCode = strtoupper(trim((string)$cRow['employee_code']));
            }

            if ($empPayrollCode !== '') {
                // Only show payslips once the payroll cutoff has been Approved / Disbursed / Released
                $stP = db()->prepare("
                    SELECT ri.*, r.period_label, r.pay_date, r.status AS run_status
                    FROM payroll_run_items ri
                    INNER JOIN payroll_runs r ON r.period_code = ri.period_code
                    WHERE UPPER(ri.employee_code) = ?
                      AND (
                        LOWER(r.status) IN ('approved', 'disbursed', 'paid', 'paid / released', 'completed', 'released')
                        OR LOWER(ri.line_status) IN ('approved', 'disbursed', 'paid', 'paid / released', 'released')
                      )
                    ORDER BY r.pay_date DESC
                ");
                $stP->execute([$empPayrollCode]);
                $myPayslips = $stP->fetchAll();
            }
        } catch (Throwable $ePay) {}
      ?>
      <!-- 7.1 Digital Payslips -->
      <section class="view-section" id="view-digital-payslips">
        <div class="section-header" style="margin-bottom:16px;display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:12px;">
          <div>
            <h1 style="font-size:22px;font-weight:800;color:var(--text-dark);margin:0;">Digital Payslips (Live MySQL Payroll Link)</h1>
            <p style="font-size:13px;color:var(--text-muted);margin:4px 0 0;">Synchronized with the Hostinger Payroll Database (<code>payroll_runs</code> &amp; <code>payroll_run_items</code>) for <b><?=e($me['full_name'])?> (<?=e($empPayrollCode)?>)</b></p>
          </div>
          <?php if(is_hr($u)): ?>
            <a href="../KMC_Payroll/index.php" class="btn-primary" style="text-decoration:none;">Open Enterprise Payroll System &rarr;</a>
          <?php endif; ?>
        </div>
        <div class="table-card">
          <div class="table-wrapper">
            <table class="enterprise-table">
              <thead><tr><th>Pay Period</th><th>Pay Date</th><th>Semi-Basic Pay</th><th>Gross Earnings</th><th>Total Deductions</th><th>Net Pay</th><th>Status</th><th>Official Payslip</th></tr></thead>
              <tbody>
                <?php if (!empty($myPayslips)): ?>
                  <?php foreach ($myPayslips as $ps): ?>
                    <tr>
                      <td><b><?=e($ps['period_label'])?></b></td>
                      <td><?=e($ps['pay_date'])?></td>
                      <td>&#8369;<?=number_format((float)$ps['semi_basic'], 2)?></td>
                      <td>&#8369;<?=number_format((float)$ps['gross_pay'], 2)?></td>
                      <td>&#8369;<?=number_format((float)$ps['total_deductions'], 2)?></td>
                      <td><b style="color:#15803d;">&#8369;<?=number_format((float)$ps['net_pay'], 2)?></b></td>
                      <td><span class="health-pill healthy"><?=e($ps['line_status'] ?: $ps['run_status'])?></span></td>
                      <td>
                        <a class="btn-secondary" style="text-decoration:none;display:inline-block;" target="_blank" href="../KMC_Payroll/payslip_print.php?period=<?=urlencode((string)$ps['period_code'])?>&amp;emp=<?=urlencode((string)$ps['employee_code'])?>">View / Print PDF</a>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                <?php else: ?>
                  <tr>
                    <td colspan="8" style="text-align:center;color:var(--text-muted);padding:20px;">
                      No approved/released payslips yet for <b><?=e($me['full_name'])?> (<?=e($empPayrollCode ?: 'Unlinked')?>)</b>. Payslips become visible here once Payroll approves and releases the cutoff run.
                    </td>
                  </tr>
                <?php endif; ?>
              </tbody>
            </table>
          </div>
        </div>

      </section>

      <!-- 7.2 Bonus & Allowance Breakdown -->
      <section class="view-section" id="view-bonus-allowance">
        <div class="client-portfolio-header">
          <h1>Bonus &amp; Allowance Breakdown</h1>
          <p>Live compensation profile from <code>payroll_compensation</code>: 13th-month pay accrual, Shared Profit pool, and allowances</p>
        </div>
        <div class="stats-4col-row">
          <div class="card stat-metric-card"><span class="stat-metric-label">MONTHLY BASIC SALARY</span><span class="stat-metric-value">&#8369;<?=number_format((float)($myComp['monthly_basic'] ?? 25000), 2)?></span><span class="stat-metric-subtext">13th-Month Accrual Base</span></div>
          <div class="card stat-metric-card"><span class="stat-metric-label">SHARED PROFIT SHARE</span><span class="stat-metric-value">&#8369;1,500.00</span><span class="stat-metric-subtext">Per Cutoff Profit Pool</span></div>
          <div class="card stat-metric-card"><span class="stat-metric-label">TAXABLE ALLOWANCE</span><span class="stat-metric-value">&#8369;<?=number_format((float)($myComp['taxable_allowance'] ?? 500), 2)?></span><span class="stat-metric-subtext">Monthly Representation</span></div>
          <div class="card stat-metric-card"><span class="stat-metric-label">DE MINIMIS ALLOWANCES</span><span class="stat-metric-value">&#8369;<?=number_format((float)($myComp['de_minimis'] ?? 2200), 2)?></span><span class="stat-metric-subtext">Tax-Exempt Rice &amp; Meal</span></div>
        </div>
      </section>

      <!-- ============================================== -->
      <!-- TAB 8: TRAININGS & CERTIFICATIONS              -->
      <!-- ============================================== -->
      <section class="view-section" id="view-trainings-certs">
        <div class="section-header" style="margin-bottom:16px;">
          <div>
            <h1 style="font-size:22px; font-weight:800; color:var(--text-dark);">Trainings &amp; Certifications</h1>
            <p style="font-size:13px; color:var(--text-muted);">Live uploaded training certificates and professional accreditations from your 201 File</p>
          </div>
          <button type="button" class="btn-primary" data-jump="view-digital-201">📤 Upload Training Certificate</button>
        </div>
        <?php if (empty($trainingDocs)): ?>
          <div class="card" style="padding:28px; text-align:center;">
            <p style="color:var(--text-muted); margin-bottom:12px;">No training certificates uploaded yet. Upload files under the <b>Training Certificates</b> category in Digital 201 File.</p>
            <button type="button" class="btn-primary" data-jump="view-digital-201">Go to Digital 201 Upload</button>
          </div>
        <?php else: ?>
          <div class="details-grid">
            <?php foreach ($trainingDocs as $td): ?>
              <div class="card" style="padding:20px;">
                <span class="health-pill healthy" style="margin-bottom:8px;">Verified in 201</span>
                <h3 style="font-size:15px; margin-top:6px;"><?=e($td['original_name'])?></h3>
                <p style="font-size:12px; color:var(--text-muted); margin:4px 0 12px;">Uploaded <?=e(date('M j, Y', strtotime((string)$td['uploaded_at'])))?> · <?=round(((int)$td['file_size'])/1024, 1)?> KB</p>
                <a href="download.php?id=<?=(int)$td['id']?>" class="btn-secondary" style="text-decoration:none;display:inline-block;">Download Certificate</a>
              </div>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </section>

      <!-- ============================================== -->
      <!-- TAB 9: UPDATES & FEED                          -->
      <!-- ============================================== -->
      <section class="view-section" id="view-updates-feed">
        <div class="client-portfolio-header">
          <h1>Announcements & Notification</h1>
          <p>Company-wide memorandums, system announcements, and operational notifications</p>
        </div>
        <div class="card" style="padding:20px; margin-bottom:14px;">
          <b>KMC Connect 2.4 Infrastructure Release</b>
          <p style="font-size:12.5px; color:var(--text-muted); margin-top:4px;">All 20 client SaaS instances have been updated with geofencing clocking and real-time SLA telemetry.</p>
        </div>
        <div class="card" style="padding:20px;">
          <b>Annual Physical Exam (APE) Schedule</b>
          <p style="font-size:12.5px; color:var(--text-muted); margin-top:4px;">The mobile clinic will be stationed at KMC Tower 5th Floor from Nov 15 to Nov 18, 2026.</p>
        </div>
      </section>

      <?php if(is_hr($u)): ?>
      <!-- ============================================== -->
      <!-- TAB 10: HR / ADMIN & SECURITY                  -->
      <!-- ============================================== -->
      <!-- 10.1 HR / Admin Dashboard -->
      <section class="view-section" id="view-hr-dashboard">
        <div class="section-header" style="margin-bottom:16px;">
          <div>
            <h1 style="font-size:22px; font-weight:800; color:var(--text-dark);">HR / Admin Dashboard</h1>
            <p style="font-size:13px; color:var(--text-muted);">Manage employee profiles, monitor missing 201 files, and track regularization</p>
          </div>
          <div style="display:flex; gap:10px;">
            <button class="btn-secondary" data-jump="view-digital-201">📤 Upload 201 Document</button>
            <button class="btn-primary" id="addEmployee">+ Add Employee Profile</button>
          </div>
        </div>

        <!-- Search & Filter Bar for Employee Records -->
        <div class="card" style="padding:14px 18px; margin-bottom:16px; display:flex; align-items:center; gap:12px; flex-wrap:wrap;">
          <input type="text" id="hrSearchInput" placeholder="Search employee name, ID, department, or position..." style="flex:1; min-width:220px; padding:8px 12px; border:1px solid var(--border); border-radius:6px; font-size:13px;">
          <select id="hrStatusFilter" style="padding:8px 12px; border:1px solid var(--border); border-radius:6px; font-size:13px;">
            <option value="">All Employment Statuses</option>
            <option value="active">Active</option>
            <option value="probationary">Probationary</option>
            <option value="regular">Regular</option>
          </select>
        </div>

        <div class="table-card">
          <div class="table-card-header"><span class="table-card-title">Employee Master Records & 201 Compliance Monitor</span></div>
          <div class="table-wrapper">
            <table class="enterprise-table" id="employeesTable">
              <thead>
                <tr>
                  <th>EMPLOYEE CODE & NAME</th>
                  <th>DEPARTMENT</th>
                  <th>DESIGNATION</th>
                  <th>STATUS</th>
                  <th>REGULARIZATION DATE</th>
                  <th>201 FILE REQUIREMENTS</th>
                  <th>ACTION</th>
                </tr>
              </thead>
              <tbody>
                <?php if(!empty($employees)): foreach($employees as $emp):
                  $docCnt = (int)$emp['document_count'];
                  $missingCnt = max(0, count($requirements) - $docCnt);
                ?>
                  <tr data-status="<?=strtolower(e($emp['employment_status']))?>">
                    <td><b><?=e($emp['full_name'])?></b><br><small style="color:var(--text-muted);"><?=e($emp['employee_code'])?></small></td>
                    <td><?=e($emp['department'] ?: 'Accounting')?></td>
                    <td><?=e($emp['position'] ?: 'Staff')?></td>
                    <td><span class="health-pill <?=$emp['employment_status']==='Probationary'?'review':'healthy'?>"><?=e($emp['employment_status'])?></span></td>
                    <td><?=e($emp['regularization_date'] ?: 'Pending Evaluation')?></td>
                    <td>
                      <b><?=$docCnt?> / <?=count($requirements)?> Uploaded</b><br>
                      <small style="color:<?=$missingCnt > 0 ? '#b45309' : '#15803d'?>;"><?=$missingCnt > 0 ? $missingCnt.' Missing requirement(s)' : 'All requirements complete'?></small>
                    </td>
                    <td>
                      <div style="display:flex;gap:6px;flex-wrap:wrap;">
                        <?php if (is_admin($u)): ?>
                          <button class="btn-secondary edit-employee" data-id="<?=(int)$emp['id']?>">Manage</button>
                        <?php endif; ?>
                        <?php if (is_hr($u)): ?>
                          <button type="button" class="btn-secondary reset-emp-pw"
                            data-id="<?=(int)$emp['id']?>"
                            data-name="<?=e($emp['full_name'])?>"
                            data-code="<?=e($emp['employee_code'])?>"
                            data-email="<?=e($emp['email'])?>"
                            style="background:#fff7ed;color:#c2410c;border-color:#fdba74;">Reset PW</button>
                          <?php
                            $isOwnOwnerRow = ((int)($emp['user_id'] ?? 0) === (int)$u['id'])
                              || strtoupper(trim((string)$emp['employee_code'])) === 'KMC-001'
                              || in_array(strtolower(trim((string)$emp['email'])), ['kenneth@kmcastillo.com', 'kenneth.castillo@kmcastillo.com'], true);
                            if (function_exists('is_owner_kenneth') && is_owner_kenneth($u) && !$isOwnOwnerRow):
                          ?>
                            <button type="button" class="btn-secondary delete-employee"
                              data-id="<?=(int)$emp['id']?>"
                              data-name="<?=e($emp['full_name'])?>"
                              data-code="<?=e($emp['employee_code'])?>"
                              data-email="<?=e($emp['email'])?>"
                              data-dept="<?=e($emp['department'] ?: 'Accounting')?>"
                              style="background:#fef2f2;color:#b91c1c;border-color:#fca5a5;">Delete</button>
                          <?php endif; ?>
                        <?php else: ?>
                          View only
                        <?php endif; ?>
                      </div>
                    </td>
                  </tr>
                <?php endforeach; else: ?>
                  <tr data-status="active">
                    <td><b><?=e($me['full_name'])?></b><br><small style="color:var(--text-muted);"><?=e($me['employee_code'])?></small></td>
                    <td>Accounting Department</td>
                    <td>Bookkeeper</td>
                    <td><span class="health-pill healthy">Active</span></td>
                    <td>Oct 15, 2022</td>
                    <td><b>9 / 9 Uploaded</b><br><small style="color:#15803d;">All requirements complete</small></td>
                    <td>Record unavailable</td>
                  </tr>
                <?php endif; ?>
              </tbody>
            </table>
          </div>
        </div>

        <!-- HR / Admin: Overtime (OT) Approval Queue (HRIS-G1 / HRIS-10) -->
        <div class="table-card" style="margin-top:20px;">
          <div class="table-card-header">
            <span class="table-card-title">Overtime (OT) Approval Queue</span>
            <span style="font-size:12px;color:var(--text-muted);">Approving automatically syncs OT hours into KMC Payroll</span>
          </div>
          <div class="table-wrapper" style="overflow-x:auto;">
            <table class="enterprise-table" id="hrOtApprovalTable">
              <thead>
                <tr>
                  <th>Employee</th>
                  <th>OT Date</th>
                  <th>Hours</th>
                  <th>Task / Client Purpose</th>
                  <th>Status</th>
                  <th>Action</th>
                </tr>
              </thead>
              <tbody>
                <?php if (empty($allOtRequests)): ?>
                  <tr><td colspan="6" style="text-align:center;padding:24px;color:var(--text-muted);">No employee overtime requests on record.</td></tr>
                <?php else: foreach ($allOtRequests as $otr):
                  $oPill = $otr['status'] === 'Approved' ? 'healthy' : ($otr['status'] === 'Rejected' ? 'critical' : 'review');
                ?>
                  <tr>
                    <td><b><?=e($otr['employee_name'])?></b><br><small style="color:var(--text-muted);"><?=e($otr['employee_code'])?><?=$otr['department'] ? ' · ' . e($otr['department']) : ''?></small></td>
                    <td><?=e(date('M j, Y', strtotime((string)$otr['ot_date'])))?></td>
                    <td><b style="color:var(--blue);"><?=number_format((float)$otr['ot_hours'], 1)?> hrs</b></td>
                    <td><?=e($otr['task_purpose'])?></td>
                    <td><span class="health-pill <?=$oPill?>"><?=e($otr['status'])?></span></td>
                    <td>
                      <?php if ($otr['status'] === 'Pending'): ?>
                        <div style="display:flex;gap:6px;">
                          <button type="button" class="btn-primary review-ot-btn" data-id="<?=(int)$otr['id']?>" data-decision="Approved" style="padding:5px 10px;font-size:11.5px;background:#059669;">Approve</button>
                          <button type="button" class="btn-secondary review-ot-btn" data-id="<?=(int)$otr['id']?>" data-decision="Rejected" style="padding:5px 10px;font-size:11.5px;color:#dc2626;border-color:#fca5a5;">Reject</button>
                        </div>
                      <?php else: ?>
                        <small style="color:var(--text-muted);">By <?=e($otr['approved_by'] ?: 'HR / Admin')?></small>
                      <?php endif; ?>
                    </td>
                  </tr>
                <?php endforeach; endif; ?>
              </tbody>
            </table>
          </div>
        </div>

        <!-- Probationary Staff & Regularization Watchlist (HRIS-G6) -->
        <div class="table-card" style="margin-top:20px;">
          <div class="table-card-header">
            <span class="table-card-title">Probationary Evaluation &amp; Regularization Watchlist</span>
            <span style="font-size:12px;color:var(--text-muted);">Tracks probationary staff approaching their 5th/6th-month regularization review</span>
          </div>
          <div class="table-wrapper" style="overflow-x:auto;">
            <table class="enterprise-table">
              <thead><tr><th>Employee</th><th>Department</th><th>Date Hired</th><th>Tenure</th><th>Target Regularization</th><th>Review Status</th></tr></thead>
              <tbody>
                <?php if (empty($probationaryWatchlist)): ?>
                  <tr><td colspan="6" style="text-align:center;padding:22px;color:var(--text-muted);">No probationary employees currently pending regularization.</td></tr>
                <?php else: foreach ($probationaryWatchlist as $pw):
                  $dueSoon = ($pw['months_elapsed'] >= 4.5);
                ?>
                  <tr>
                    <td><b><?=e($pw['full_name'])?></b><br><small style="color:var(--text-muted);"><?=e($pw['employee_code'])?></small></td>
                    <td><?=e($pw['department'] ?: 'Accounting')?></td>
                    <td><?=e($pw['date_hired'] ?: '—')?></td>
                    <td><b><?=number_format((float)$pw['months_elapsed'], 1)?> mos</b></td>
                    <td><?=e($pw['regularization_date'] ?: $pw['due_reg_date'])?></td>
                    <td><span class="health-pill <?=$dueSoon ? 'review' : 'healthy'?>"><?=$dueSoon ? 'Evaluation Due' : 'On Track'?></span></td>
                  </tr>
                <?php endforeach; endif; ?>
              </tbody>
            </table>
          </div>
        </div>
      </section>

      <!-- 10.2 User Access and Security -->
      <section class="view-section" id="view-user-security">
        <div class="client-portfolio-header">
          <h1>User Access & Security Management</h1>
          <p>Role-based access controls, restricted salary records, audit trails, and automated backups</p>
        </div>
        <div class="stats-4col-row">
          <div class="card stat-metric-card"><span class="stat-metric-label">RBAC PERMISSION LEVEL</span><span class="stat-metric-value" style="color:var(--blue);"><?=ucfirst($u['role'])?></span><span class="stat-metric-subtext">Restricted Data Masking</span></div>
          <div class="card stat-metric-card"><span class="stat-metric-label">SALARY DATA ACCESS</span><span class="stat-metric-value">Encrypted</span><span class="stat-metric-subtext">Strict HR / Payroll Only</span></div>
          <div class="card stat-metric-card"><span class="stat-metric-label">DISCIPLINARY VAULT</span><span class="stat-metric-value">Restricted</span><span class="stat-metric-subtext">Confidential HR File</span></div>
          <div class="card stat-metric-card"><span class="stat-metric-label">AUTOMATED BACKUP</span><span class="stat-metric-value" style="color:var(--green);">Daily 02:00</span><span class="stat-metric-subtext">Cloud Encrypted Snapshot</span></div>
        </div>

        <div class="table-card">
          <div class="table-card-header"><span class="table-card-title">Security & Activity Audit Logs</span></div>
          <div class="table-wrapper">
            <table class="enterprise-table">
              <thead><tr><th>Timestamp</th><th>Actor Email</th><th>Action</th><th>Target</th><th>Details</th></tr></thead>
              <tbody>
                <?php if(!empty($logs)): foreach($logs as $log): ?>
                  <tr>
                    <td><?=e($log['created_at'])?></td>
                    <td><b><?=e($log['actor_email'])?></b></td>
                    <td><span class="tier-pill standard"><?=e($log['action'])?></span></td>
                    <td><?=e($log['target_type'])?></td>
                    <td style="color:var(--text-muted);"><?=e($log['details'])?></td>
                  </tr>
                <?php endforeach; else: ?>
                  <tr><td><?=date('Y-m-d H:i:s')?></td><td><b><?=e($u['email'])?></b></td><td><span class="tier-pill standard">Login</span></td><td>Session</td><td>Authentication verified via secure token</td></tr>
                  <tr><td><?=date('Y-m-d H:i:s', strtotime('-1 hour'))?></td><td><b>system_backup</b></td><td><span class="tier-pill standard">Backup</span></td><td>Storage</td><td>Nightly 201 file archive and MySQL database encrypted backup</td></tr>
                <?php endif; ?>
              </tbody>
            </table>
          </div>
        </div>

      </section>
      <?php endif; ?>

    </main>
  </div>
</div>

<!-- Mobile Sidebar Backdrop Overlay -->
<div class="sidebar-overlay" id="sidebarOverlay"></div>

<!-- Edit Employee Modal Dialog -->
<dialog id="editDialog" class="app-dialog">
  <form id="employeeForm" enctype="multipart/form-data">
    <div class="dialog-header">
      <h2>Edit Employee Profile</h2>
      <button type="button" class="dialog-close" data-close>&times;</button>
    </div>

    <div class="dialog-body">
      <input type="hidden" name="id" value="<?=$me['id']?>">
      <div class="form-field" style="display:flex;align-items:center;gap:14px;margin-bottom:14px;">
        <img id="profilePhotoPreview" src="<?=e($profilePhoto)?>" alt="Preview" style="width:62px;height:62px;border-radius:50%;object-fit:cover;border:2px solid #cbd5e1;flex-shrink:0;background:#f1f5f9;">
        <div style="flex:1;">
          <label for="profilePhoto">Add or replace profile photo</label>
          <input id="profilePhoto" type="file" name="photo" accept="image/jpeg,image/png,image/webp,image/gif" aria-describedby="profilePhotoHint">
          <small id="profilePhotoHint">JPG, PNG, WEBP, or GIF, up to <?=MAX_PROFILE_PHOTO_MB?> MB. Leave blank to keep the current photo.</small>
        </div>
      </div>
      <div class="form-grid-2col">
        <div class="form-field">
          <label>Complete Full Name</label>
          <input name="full_name" value="<?=e($me['full_name'])?>" required>
        </div>
        <div class="form-field">
          <label>Employee Code / ID</label>
          <input name="employee_code" value="<?=e($me['employee_code'])?>" <?=is_hr($u)?'':'disabled'?>>
        </div>
        <div class="form-field">
          <label>Birthday</label>
          <input type="date" name="birthday" value="<?=e($me['birthday'])?>">
        </div>
        <div class="form-field">
          <label>Civil / Marital Status</label>
          <input name="civil_status" value="<?=e($me['civil_status'])?>" placeholder="Single / Married">
        </div>
        <div class="form-field">
          <label>Blood Type</label>
          <select name="blood_type">
            <option value="">— Select Blood Type —</option>
            <?php foreach (['A+','A-','B+','B-','AB+','AB-','O+','O-'] as $bt): ?>
              <option value="<?=$bt?>" <?=($me['blood_type'] ?? '')===$bt?'selected':''?>><?=$bt?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="form-field">
          <label>Department</label>
          <?php
            $kmcOfficialDepts = [
              'Executive Management',
              'Marketing Department',
              'Billing & Collection',
              'Audit Department',
              'Tax Department',
              'Monthly Retainers',
              'Accounting & Bookkeeping',
              'HR & Administration',
              'Document Archiving',
            ];
            $curEmpDept = trim((string)($me['department'] ?? ''));
            if ($curEmpDept !== '' && !in_array($curEmpDept, $kmcOfficialDepts, true)) {
              $kmcOfficialDepts[] = $curEmpDept;
            }
          ?>
          <select name="department" <?=is_hr($u)?'':'disabled'?>>
            <?php foreach ($kmcOfficialDepts as $dOpt): ?>
              <option value="<?=e($dOpt)?>" <?=$curEmpDept === $dOpt ? 'selected' : ''?>><?=e($dOpt)?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="form-field">
          <label>Position / Designation</label>
          <input name="position" value="<?=e($me['position'])?>" <?=is_hr($u)?'':'disabled'?>>
        </div>
        <div class="form-field">
          <label>Immediate Supervisor</label>
          <input name="supervisor" value="<?=e($me['supervisor'])?>" <?=is_hr($u)?'':'disabled'?>>
        </div>
        <div class="form-field">
          <label>Work Schedule</label>
          <input name="work_schedule" value="<?=e($me['work_schedule'])?>" <?=is_hr($u)?'':'disabled'?>>
        </div>
        <div class="form-field">
          <label>Employment Status</label>
          <select name="employment_status" <?=is_hr($u)?'':'disabled'?>>
            <option value="Active" <?=$me['employment_status']==='Active'?'selected':''?>>Active</option>
            <option value="Probationary" <?=$me['employment_status']==='Probationary'?'selected':''?>>Probationary</option>
            <option value="Regular" <?=$me['employment_status']==='Regular'?'selected':''?>>Regular</option>
            <option value="Resigned" <?=$me['employment_status']==='Resigned'?'selected':''?>>Resigned (Offboarded)</option>
            <option value="Terminated" <?=$me['employment_status']==='Terminated'?'selected':''?>>Terminated (Offboarded)</option>
          </select>
        </div>
        <?php if (is_admin($u)): ?>
        <div class="form-field">
          <label>Portal Access Role (Level 1 Admin Only)</label>
          <select name="role">
            <option value="employee">Level 3: Employee (Staff)</option>
            <option value="hr">Level 2: HR / Team Leader</option>
            <option value="admin">Level 1: Super Admin</option>
          </select>
        </div>
        <div class="form-field">
          <label>Account Login Access (Offboarding Control)</label>
          <select name="is_active">
            <option value="1">Active (Can Sign In)</option>
            <option value="0">Deactivated / Offboarded (Blocked)</option>
          </select>
        </div>
        <?php endif; ?>
        <div class="form-field">
          <label>Date Hired</label>
          <input type="date" name="date_hired" value="<?=e($me['date_hired'])?>" <?=is_hr($u)?'':'disabled'?>>
        </div>
        <div class="form-field">
          <label>Regularization Date</label>
          <input type="date" name="regularization_date" value="<?=e($me['regularization_date'])?>" <?=is_hr($u)?'':'disabled'?>>
        </div>
        <div class="form-field">
          <label>SSS Number</label>
          <input name="sss" value="<?=e($me['sss'])?>" placeholder="1234567890">
        </div>
        <div class="form-field">
          <label>PhilHealth Number</label>
          <input name="philhealth" value="<?=e($me['philhealth'])?>" placeholder="1234567890">
        </div>
        <div class="form-field">
          <label>Pag-IBIG MID Number</label>
          <input name="pag_ibig" value="<?=e($me['pag_ibig'])?>" placeholder="1234567890">
        </div>
        <div class="form-field">
          <label>BIR TIN</label>
          <input name="tin" value="<?=e($me['tin'])?>" placeholder="1234567890">
        </div>
        <div class="form-field">
          <label>Contact Phone Number</label>
          <input name="phone" value="<?=e($me['phone'])?>">
        </div>
        <div class="form-field">
          <label>Email Address</label>
          <input type="email" name="email" value="<?=e($me['email'])?>">
        </div>
        <div class="form-field" style="grid-column: span 2;">
          <label>Complete Home Address</label>
          <input name="address" value="<?=e($me['address'])?>">
        </div>
        <div class="form-field">
          <label>Emergency Contact Person</label>
          <input name="emergency_contact" value="<?=e($me['emergency_contact'])?>" placeholder="Leave blank if none">
        </div>
        <div class="form-field">
          <label>Emergency Contact Phone</label>
          <input name="emergency_phone" value="<?=e($me['emergency_phone'])?>" placeholder="Leave blank if none">
        </div>
        <div class="form-field" style="grid-column: span 2;">
          <label>Secondary Emergency Contact <small style="font-weight:400;color:var(--text-muted);">(optional)</small></label>
          <input name="secondary_emergency_contact" value="<?=e($me['secondary_emergency_contact'] ?? '')?>" placeholder="Name & phone number (optional)">
        </div>
      </div>
    </div>

    <div class="dialog-footer">
      <button type="button" class="btn-secondary" data-close>Cancel</button>
      <button type="submit" class="btn-primary">Save Changes</button>
    </div>
  </form>
</dialog>

<?php if (is_hr($u)): ?>
<!-- Add New Employee Profile Modal Dialog (Matches Edit Employee Profile UI) -->
<dialog id="addEmployeeDialog" class="app-dialog">
  <form id="addEmployeeForm" enctype="multipart/form-data">
    <div class="dialog-header">
      <h2>Add New Employee Profile &amp; Send Login Credentials</h2>
      <button type="button" class="dialog-close" data-close-add>&times;</button>
    </div>

    <div class="dialog-body">
      <div class="form-field" style="display:flex;align-items:center;gap:14px;margin-bottom:14px;">
        <img id="addProfilePhotoPreview" src="assets/images/logo.png" alt="Preview" style="width:62px;height:62px;border-radius:50%;object-fit:cover;border:2px solid #cbd5e1;flex-shrink:0;background:#f1f5f9;">
        <div style="flex:1;">
          <label for="addProfilePhoto">Add employee profile photo (optional)</label>
          <input id="addProfilePhoto" type="file" name="photo" accept="image/jpeg,image/png,image/webp,image/gif">
          <small>JPG, PNG, WEBP, or GIF, up to <?=MAX_PROFILE_PHOTO_MB?> MB.</small>
        </div>
      </div>

      <div class="form-grid-2col">
        <div class="form-field">
          <label>Complete Full Name <span style="color:#dc2626;">*</span></label>
          <input name="full_name" id="add_full_name" placeholder="e.g. Juan Dela Cruz" required>
        </div>
        <div class="form-field">
          <label>Employee Code / ID <span style="color:#dc2626;">*</span></label>
          <input name="employee_code" id="add_employee_code" placeholder="e.g. KMC-021" required>
        </div>
        <div class="form-field">
          <label>Email Address (For Login &amp; Credentials Email) <span style="color:#dc2626;">*</span></label>
          <input type="email" name="email" id="add_email" placeholder="employee@kmcastillo.com" required>
        </div>
        <div class="form-field">
          <label>Contact Phone Number</label>
          <input name="phone" placeholder="+63 917 000 0000">
        </div>
        <div class="form-field">
          <label>Birthday</label>
          <input type="date" name="birthday">
        </div>
        <div class="form-field">
          <label>Civil / Marital Status</label>
          <input name="civil_status" value="Single" placeholder="Single / Married">
        </div>
        <div class="form-field">
          <label>Department</label>
          <select name="department">
            <option value="Executive Management">Executive Management</option>
            <option value="Marketing Department">Marketing Department</option>
            <option value="Billing &amp; Collection">Billing &amp; Collection</option>
            <option value="Audit Department">Audit Department</option>
            <option value="Tax Department">Tax Department</option>
            <option value="Monthly Retainers">Monthly Retainers</option>
            <option value="Accounting &amp; Bookkeeping" selected>Accounting &amp; Bookkeeping</option>
            <option value="HR &amp; Administration">HR &amp; Administration</option>
            <option value="Document Archiving">Document Archiving</option>
          </select>
        </div>
        <div class="form-field">
          <label>Position / Designation</label>
          <input name="position" placeholder="e.g. Accounting Associate" value="Team Member">
        </div>
        <div class="form-field">
          <label>Immediate Supervisor</label>
          <input name="supervisor" value="Kenneth Castillo" placeholder="e.g. Kenneth Castillo">
        </div>
        <div class="form-field">
          <label>Work Schedule</label>
          <input name="work_schedule" value="Monday–Friday, 8:00 AM–5:00 PM">
        </div>
        <div class="form-field">
          <label>Employment Status</label>
          <select name="employment_status">
            <option value="Probationary" selected>Probationary</option>
            <option value="Regular">Regular</option>
            <option value="Active">Active</option>
          </select>
        </div>
        <div class="form-field">
          <label>Portal Access Role</label>
          <select name="role">
            <option value="employee" selected>Employee (Standard Portal Access)</option>
            <option value="hr">HR / Team Leader</option>
            <?php if (is_admin($u)): ?>
            <option value="admin">Administrator (Level 1 Super Admin)</option>
            <?php endif; ?>
          </select>
        </div>
        <div class="form-field">
          <label>Date Hired</label>
          <input type="date" name="date_hired" value="<?=date('Y-m-d')?>">
        </div>
        <div class="form-field">
          <label>Regularization Date</label>
          <input type="date" name="regularization_date">
        </div>
        <div class="form-field">
          <label>SSS Number</label>
          <input name="sss" placeholder="34-0000000-0">
        </div>
        <div class="form-field">
          <label>PhilHealth Number</label>
          <input name="philhealth" placeholder="12-000000000-0">
        </div>
        <div class="form-field">
          <label>Pag-IBIG MID Number</label>
          <input name="pag_ibig" placeholder="1210-0000-0000">
        </div>
        <div class="form-field">
          <label>BIR TIN</label>
          <input name="tin" placeholder="000-000-000-000">
        </div>
        <div class="form-field" style="grid-column: span 2;">
          <label>Complete Home Address</label>
          <input name="address" placeholder="Street, Barangay, City / Municipality, Province">
        </div>
        <div class="form-field">
          <label>Emergency Contact Person</label>
          <input name="emergency_contact" placeholder="Full Name">
        </div>
        <div class="form-field">
          <label>Emergency Contact Phone</label>
          <input name="emergency_phone" placeholder="+63 917 000 0000">
        </div>
      </div>

      <!-- Credentials & First-Login Email Section -->
      <div style="margin-top:16px;padding:14px 16px;background:#f8fafc;border:1px solid #cbd5e1;border-radius:10px;">
        <div style="font-size:12px;font-weight:800;color:#0f172a;text-transform:uppercase;letter-spacing:0.4px;margin-bottom:10px;">
          🔐 Login Credentials &amp; First-Login Security
        </div>
        <div class="form-field" style="margin-bottom:10px;">
          <label>Initial Temporary Password (Emailed to Employee)</label>
          <div style="display:flex;gap:8px;">
            <input name="temporary_password" id="add_temp_password" value="KMC-<?=date('Y')?>-<?=strtoupper(substr(bin2hex(random_bytes(3)), 0, 6))?>" style="font-family:monospace;font-weight:700;" required>
            <button type="button" class="btn-secondary" id="regenTempPassBtn" style="white-space:nowrap;padding:8px 12px;">&#8635; Generate</button>
          </div>
        </div>
        <div style="display:flex;flex-direction:column;gap:6px;font-size:13px;color:#334155;">
          <label style="display:inline-flex;align-items:center;gap:8px;cursor:pointer;font-weight:600;">
            <input type="checkbox" id="chk_send_email" checked style="width:16px;height:16px;">
            <span>&#9993; Send login credentials via email to the employee</span>
          </label>
          <label style="display:inline-flex;align-items:center;gap:8px;cursor:pointer;font-weight:600;">
            <input type="checkbox" id="chk_require_pw_change" checked style="width:16px;height:16px;">
            <span>&#128274; Require employee to change to their new password (with confirmation) on first login</span>
          </label>
        </div>
      </div>
    </div>

    <div class="dialog-footer">
      <button type="button" class="btn-secondary" data-close-add>Cancel</button>
      <button type="submit" class="btn-primary">Create Employee &amp; Send Credentials</button>
    </div>
  </form>
</dialog>

<!-- Created Employee Credentials Confirmation Dialog -->
<dialog id="createdCredentialsDialog" class="app-dialog" style="max-width:480px;">
  <div class="dialog-header">
    <h2>&#10004; Employee Profile Created</h2>
    <button type="button" class="dialog-close" id="closeCreatedCredsBtn">&times;</button>
  </div>
  <div class="dialog-body">
    <div id="createdEmailBanner" style="background:#dcfce7;border:1px solid #86efac;color:#14532d;padding:12px 14px;border-radius:8px;font-size:13px;font-weight:600;margin-bottom:14px;">
      &#9993; Login credentials have been emailed to the employee.
    </div>
    <div style="background:#f8fafc;border:1px solid #cbd5e1;border-radius:10px;padding:14px 16px;font-size:13.5px;line-height:1.7;">
      <div><span style="color:#64748b;font-weight:600;">Employee Name:</span> <b id="cred_res_name"></b></div>
      <div><span style="color:#64748b;font-weight:600;">Employee Code:</span> <b id="cred_res_code"></b></div>
      <div><span style="color:#64748b;font-weight:600;">Login Email:</span> <b id="cred_res_email"></b></div>
      <div><span style="color:#64748b;font-weight:600;">Temporary Password:</span> <code id="cred_res_pass" style="background:#e0f2fe;color:#0369a1;padding:2px 8px;border-radius:5px;font-weight:800;"></code></div>
      <div style="margin-top:8px;font-size:12px;color:#92400e;background:#fef3c7;padding:8px 10px;border-radius:6px;">
        &#128274; On first login, the employee will be required to change and confirm their new personal password.
      </div>
    </div>
  </div>
  <div class="dialog-footer">
    <button type="button" class="btn-secondary" id="copyCreatedCredsBtn">&#128203; Copy Credentials</button>
    <button type="button" class="btn-primary" id="doneCreatedCredsBtn">Done &amp; Refresh Directory</button>
  </div>
</dialog>

<!-- HR/Admin Reset Employee Password Dialog -->
<dialog id="resetPasswordDialog" class="app-dialog" style="max-width:480px;">
  <form id="resetPasswordForm">
    <div class="dialog-header">
      <h2>&#128273; Reset Employee Password</h2>
      <button type="button" class="dialog-close" id="closeResetPwBtn">&times;</button>
    </div>
    <div class="dialog-body">
      <input type="hidden" name="employee_id" id="reset_pw_emp_id">

      <div style="background:#f8fafc;border:1px solid #cbd5e1;border-radius:10px;padding:12px 14px;margin-bottom:14px;font-size:13px;">
        <div><b id="reset_pw_emp_name" style="color:#0f172a;font-size:14px;"></b> <span id="reset_pw_emp_code" style="background:#e0f2fe;color:#0369a1;font-weight:800;font-size:11px;padding:2px 8px;border-radius:999px;margin-left:6px;"></span></div>
        <div id="reset_pw_emp_email" style="color:#64748b;margin-top:3px;"></div>
      </div>

      <div id="resetPwFormFields">
        <div class="field-group" style="margin-bottom:12px;">
          <label>Temporary Password <small style="color:#64748b;font-weight:500;">(leave blank to auto-generate)</small></label>
          <input type="text" name="temporary_password" id="reset_pw_custom" placeholder="Auto-generated e.g. KMC-2026-XXXXXX" autocomplete="off">
        </div>

        <label style="display:flex;align-items:center;gap:8px;font-size:13px;font-weight:600;color:#1e293b;margin-bottom:8px;cursor:pointer;">
          <input type="checkbox" name="require_password_change" value="1" checked style="width:auto;">
          Require employee to change &amp; confirm password on next login
        </label>

        <label style="display:flex;align-items:center;gap:8px;font-size:13px;font-weight:600;color:#1e293b;cursor:pointer;">
          <input type="checkbox" name="send_reset_email" value="1" checked style="width:auto;">
          Email new temporary password to the employee
        </label>
      </div>

      <div id="resetPwResultBox" style="display:none;margin-top:4px;">
        <div id="resetPwEmailBanner" style="background:#dcfce7;border:1px solid #86efac;color:#14532d;padding:10px 12px;border-radius:8px;font-size:12.5px;font-weight:600;margin-bottom:12px;"></div>
        <div style="background:#f8fafc;border:1px solid #cbd5e1;border-radius:10px;padding:12px 14px;font-size:13px;line-height:1.7;">
          <div><span style="color:#64748b;font-weight:600;">Login Email:</span> <b id="reset_res_email"></b></div>
          <div><span style="color:#64748b;font-weight:600;">New Temporary Password:</span> <code id="reset_res_pass" style="background:#e0f2fe;color:#0369a1;padding:2px 8px;border-radius:5px;font-weight:800;"></code></div>
        </div>
      </div>
    </div>
    <div class="dialog-footer" id="resetPwFooterForm">
      <button type="button" class="btn-secondary" id="cancelResetPwBtn">Cancel</button>
      <button type="submit" class="btn-primary" id="submitResetPwBtn">Reset Password</button>
    </div>
    <div class="dialog-footer" id="resetPwFooterDone" style="display:none;">
      <button type="button" class="btn-secondary" id="copyResetPwBtn">&#128203; Copy Password</button>
      <button type="button" class="btn-primary" id="doneResetPwBtn">Done</button>
    </div>
  </form>
</dialog>

<?php if (function_exists('is_owner_kenneth') && is_owner_kenneth($u)): ?>
<!-- Owner-Only Delete Employee Confirmation Dialog -->
<dialog id="deleteEmployeeDialog" class="app-dialog" style="max-width:470px;">
  <form id="deleteEmployeeForm">
    <div class="dialog-header" style="border-bottom-color:#fecaca;">
      <h2 style="color:#b91c1c;">&#9888;&#65039; Confirm Employee Deletion</h2>
      <button type="button" class="dialog-close" id="closeDeleteEmpBtn">&times;</button>
    </div>
    <div class="dialog-body">
      <input type="hidden" name="employee_id" id="del_emp_id">
      <div style="background:#fef2f2;border:1px solid #fecaca;border-radius:10px;padding:12px 14px;margin-bottom:14px;font-size:13px;color:#7f1d1d;line-height:1.5;">
        <b>Warning:</b> This action is permanent and cannot be undone. Deleting this employee will permanently remove their account and records from <b>all connected KMC Ecosystem systems</b> (HRIS, Payroll, Marketing, Billing, and Ecosystem access) and from the <b>database</b>.
      </div>
      <div style="background:#f8fafc;border:1px solid #cbd5e1;border-radius:10px;padding:12px 14px;margin-bottom:14px;font-size:13px;line-height:1.6;">
        <div><span style="color:#64748b;font-weight:600;">Employee Name:</span> <b id="del_emp_name" style="color:#0f172a;"></b></div>
        <div><span style="color:#64748b;font-weight:600;">Employee Code:</span> <b id="del_emp_code" style="color:#0369a1;"></b></div>
        <div><span style="color:#64748b;font-weight:600;">Login Email:</span> <span id="del_emp_email" style="color:#334155;"></span></div>
        <div><span style="color:#64748b;font-weight:600;">Department:</span> <span id="del_emp_dept" style="color:#334155;"></span></div>
      </div>
      <label style="display:flex;align-items:flex-start;gap:9px;font-size:13px;font-weight:600;color:#1e293b;cursor:pointer;background:#fff7ed;border:1px solid #fed7aa;padding:10px 12px;border-radius:8px;">
        <input type="checkbox" id="confirmDeleteEmpChk" style="width:16px;height:16px;margin-top:2px;flex-shrink:0;">
        <span>I have double-checked this record and confirm I want to permanently delete this employee account.</span>
      </label>
    </div>
    <div class="dialog-footer">
      <button type="button" class="btn-secondary" id="cancelDeleteEmpBtn">Cancel</button>
      <button type="submit" class="btn-primary" id="submitDeleteEmpBtn" disabled style="background:#dc2626;border-color:#dc2626;opacity:0.55;cursor:not-allowed;">Permanently Delete</button>
    </div>
  </form>
</dialog>
<?php endif; ?>
<?php endif; ?>

<!-- Leave Request Filing Modal Dialog (HRIS-G2 / HRIS-10) -->
<dialog id="leaveRequestDialog" class="app-dialog" style="max-width:480px;">
  <form id="leaveRequestForm">
    <div class="dialog-header">
      <h2>File Leave Request</h2>
      <button type="button" class="dialog-close" id="closeLeaveModalBtn">&times;</button>
    </div>
    <div class="dialog-body">
      <div class="form-field" style="margin-bottom:10px;">
        <label>Leave Type *</label>
        <select name="leave_type" required>
          <option value="VL">Vacation Leave (VL) — <?=number_format((float)$myLeaveBal['vl_balance'],1)?> days left</option>
          <option value="SL">Sick Leave (SL) — <?=number_format((float)$myLeaveBal['sl_balance'],1)?> days left</option>
          <option value="LWOP">Leave Without Pay (LWOP — Unpaid, deducted on Payroll)</option>
        </select>
        <small style="display:block;margin-top:4px;color:var(--text-muted);font-size:11.5px;">Note: Under company policy, emergency absences are filed under VL or SL.</small>
      </div>
      <div class="form-field" style="margin-bottom:10px;">
        <label>Duration Mode *</label>
        <select name="duration_type" id="lv_dur_mode">
          <option value="full_day">Full Day(s)</option>
          <option value="half_day_am">Half Day — AM (0.5 day / 4 hrs)</option>
          <option value="half_day_pm">Half Day — PM (0.5 day / 4 hrs)</option>
          <option value="hours">Custom Hours (8 hrs = 1 day)</option>
        </select>
      </div>
      <div class="form-grid-2col" style="margin-bottom:10px;">
        <div class="form-field">
          <label>Start Date *</label>
          <input type="date" name="start_date" id="lv_start" value="<?=date('Y-m-d')?>" required>
        </div>
        <div class="form-field" id="lv_end_wrap">
          <label>End Date *</label>
          <input type="date" name="end_date" id="lv_end" value="<?=date('Y-m-d')?>" required>
        </div>
      </div>
      <div class="form-grid-2col" style="margin-bottom:10px;">
        <div class="form-field" id="lv_hours_wrap" style="display:none;">
          <label>Hours (e.g. 2, 4, 6)</label>
          <input type="number" name="hours" id="lv_hours" step="0.5" min="1" max="240" value="4">
        </div>
        <div class="form-field">
          <label>Computed Days *</label>
          <input type="number" name="days" id="lv_days" step="0.25" min="0.25" max="30" value="1.00" required>
        </div>
      </div>
      <div class="form-field">
        <label>Reason / Details *</label>
        <textarea name="reason" rows="3" required placeholder="State reason for leave..." style="width:100%;padding:8px 10px;border:1px solid #cbd5e1;border-radius:6px;font-family:inherit;"></textarea>
      </div>
    </div>
    <div class="dialog-footer">
      <button type="button" class="btn-secondary" id="cancelLeaveModalBtn">Cancel</button>
      <button type="submit" class="btn-primary">Submit Leave Request</button>
    </div>
  </form>
</dialog>

<?php if (is_hr($u)): ?>
<!-- Add / Edit Enterprise Client Dialog -->
<dialog id="clientPortfolioDialog" class="app-dialog" style="max-width:520px;">
  <form id="clientPortfolioForm">
    <div class="dialog-header">
      <h2 id="clientDialogTitle">Add Enterprise Client</h2>
      <button type="button" class="dialog-close" id="closeClientDialogBtn">&times;</button>
    </div>
    <div class="dialog-body" style="display:grid;gap:12px;">
      <input type="hidden" name="id" id="cp_id" value="">
      <div style="display:grid;grid-template-columns:1fr 2fr;gap:10px;">
        <label style="display:flex;flex-direction:column;gap:4px;font-size:12.5px;font-weight:600;">
          <span>Client ID <small style="font-weight:400;color:var(--text-muted);">(auto if blank)</small></span>
          <input type="text" name="client_code" id="cp_code" placeholder="e.g. CLN-121" style="padding:8px 10px;border:1px solid var(--border);border-radius:8px;">
        </label>
        <label style="display:flex;flex-direction:column;gap:4px;font-size:12.5px;font-weight:600;">
          <span>Enterprise Name *</span>
          <input type="text" name="name" id="cp_name" required placeholder="e.g. Sun Maru Enterprise" style="padding:8px 10px;border:1px solid var(--border);border-radius:8px;">
        </label>
      </div>
      <label style="display:flex;flex-direction:column;gap:4px;font-size:12.5px;font-weight:600;">
        <span>Subscribed Module *</span>
        <input type="text" name="module" id="cp_module" required placeholder="e.g. Inventory & POS Suite" style="padding:8px 10px;border:1px solid var(--border);border-radius:8px;">
      </label>
      <div style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:10px;">
        <label style="display:flex;flex-direction:column;gap:4px;font-size:12.5px;font-weight:600;">
          <span>Account Tier</span>
          <select name="tier" id="cp_tier" style="padding:8px 10px;border:1px solid var(--border);border-radius:8px;">
            <option value="Enterprise">Enterprise</option>
            <option value="Standard">Standard</option>
            <option value="Starter">Starter</option>
          </select>
        </label>
        <label style="display:flex;flex-direction:column;gap:4px;font-size:12.5px;font-weight:600;">
          <span>SLA Uptime</span>
          <input type="text" name="uptime" id="cp_uptime" value="99.9%" placeholder="99.9%" style="padding:8px 10px;border:1px solid var(--border);border-radius:8px;">
        </label>
        <label style="display:flex;flex-direction:column;gap:4px;font-size:12.5px;font-weight:600;">
          <span>Health Status</span>
          <select name="status" id="cp_status" style="padding:8px 10px;border:1px solid var(--border);border-radius:8px;">
            <option value="Healthy">Healthy</option>
            <option value="Review Needed">Review Needed</option>
            <option value="Inactive">Inactive</option>
          </select>
        </label>
      </div>
      <label style="display:flex;flex-direction:column;gap:4px;font-size:12.5px;font-weight:600;">
        <span>Notes <small style="font-weight:400;color:var(--text-muted);">(optional)</small></span>
        <input type="text" name="notes" id="cp_notes" placeholder="Contract remarks, branch count, or SLA note" style="padding:8px 10px;border:1px solid var(--border);border-radius:8px;">
      </label>
    </div>
    <div class="dialog-footer">
      <button type="button" class="btn-secondary" id="cancelClientDialogBtn">Cancel</button>
      <button type="submit" class="btn-primary" id="saveClientDialogBtn">Save Client</button>
    </div>
  </form>
</dialog>
<script>
(function() {
  const dlg = document.getElementById('clientPortfolioDialog');
  const form = document.getElementById('clientPortfolioForm');
  const addBtn = document.getElementById('addClientPortfolioBtn');
  const closeBtn = document.getElementById('closeClientDialogBtn');
  const cancelBtn = document.getElementById('cancelClientDialogBtn');
  const titleEl = document.getElementById('clientDialogTitle');
  const saveBtn = document.getElementById('saveClientDialogBtn');
  const searchInput = document.getElementById('clientPortfolioSearch');
  const table = document.getElementById('clientPortfolioTable');
  if (!dlg || !form || !table) return;

  const getCsrf = () => (window.HRIS && window.HRIS.csrf) ? window.HRIS.csrf : (document.querySelector('meta[name="csrf-token"]')?.content || '');
  function showCpToast(msg) {
    const t = document.getElementById('toast');
    if (t) { t.textContent = msg; t.classList.add('show'); setTimeout(() => t.classList.remove('show'), 3200); }
    else alert(msg);
  }

  function openClientModal(row) {
    if (row) {
      titleEl.textContent = 'Edit Enterprise Client';
      document.getElementById('cp_id').value = row.dataset.id || '';
      document.getElementById('cp_code').value = row.dataset.code || '';
      document.getElementById('cp_name').value = row.dataset.name || '';
      document.getElementById('cp_module').value = row.dataset.module || '';
      document.getElementById('cp_tier').value = row.dataset.tier || 'Enterprise';
      document.getElementById('cp_uptime').value = row.dataset.uptime || '99.9%';
      document.getElementById('cp_status').value = row.dataset.status || 'Healthy';
      document.getElementById('cp_notes').value = row.dataset.notes || '';
    } else {
      titleEl.textContent = 'Add Enterprise Client';
      form.reset();
      document.getElementById('cp_id').value = '';
      document.getElementById('cp_uptime').value = '99.9%';
      document.getElementById('cp_tier').value = 'Enterprise';
      document.getElementById('cp_status').value = 'Healthy';
    }
    dlg.showModal();
  }

  addBtn?.addEventListener('click', () => openClientModal(null));
  closeBtn?.addEventListener('click', () => dlg.close());
  cancelBtn?.addEventListener('click', () => dlg.close());

  table.addEventListener('click', async (ev) => {
    const editTrigger = ev.target.closest('.edit-client-trigger');
    if (editTrigger) {
      ev.preventDefault();
      const row = editTrigger.closest('tr[data-client-row]');
      if (row) openClientModal(row);
      return;
    }
    const delTrigger = ev.target.closest('.delete-client-trigger');
    if (delTrigger) {
      ev.preventDefault();
      const row = delTrigger.closest('tr[data-client-row]');
      if (!row) return;
      if (!confirm(`Delete client "${row.dataset.name || row.dataset.code}" from Enterprise Client Portfolio?`)) return;
      try {
        const fd = new FormData();
        fd.append('id', row.dataset.id);
        fd.append('csrf', getCsrf());
        const res = await fetch('api.php?action=delete_client', { method: 'POST', headers: { 'X-CSRF-Token': getCsrf() }, body: fd });
        const data = await res.json();
        if (!res.ok || !data.ok) throw new Error(data.error || 'Failed to delete client.');
        showCpToast('Client removed.');
        sessionStorage.setItem('hris_reopen_tab', 'view-client-accounts');
        setTimeout(() => location.reload(), 400);
      } catch (err) {
        showCpToast(err.message || 'Delete failed');
      }
    }
  });

  form.addEventListener('submit', async (ev) => {
    ev.preventDefault();
    saveBtn.disabled = true;
    saveBtn.textContent = 'Saving...';
    try {
      const fd = new FormData(form);
      fd.append('csrf', getCsrf());
      const res = await fetch('api.php?action=save_client', { method: 'POST', headers: { 'X-CSRF-Token': getCsrf() }, body: fd });
      const data = await res.json();
      if (!res.ok || !data.ok) throw new Error(data.error || 'Failed to save client.');
      dlg.close();
      showCpToast('Client portfolio updated.');
      sessionStorage.setItem('hris_reopen_tab', 'view-client-accounts');
      setTimeout(() => location.reload(), 400);
    } catch (err) {
      showCpToast(err.message || 'Save failed');
    } finally {
      saveBtn.disabled = false;
      saveBtn.textContent = 'Save Client';
    }
  });

  searchInput?.addEventListener('input', () => {
    const q = searchInput.value.trim().toLowerCase();
    table.querySelectorAll('tbody tr[data-client-row]').forEach((tr) => {
      const hay = `${tr.dataset.code} ${tr.dataset.name} ${tr.dataset.module} ${tr.dataset.tier} ${tr.dataset.status} ${tr.dataset.notes}`.toLowerCase();
      tr.style.display = !q || hay.includes(q) ? '' : 'none';
    });
  });
})();
</script>
<?php endif; ?>

<!-- Notification Toast -->
<div id="toast"></div>

<!-- Client State Initialization -->
<script>
  window.HRIS = {
    csrf: <?=json_encode(csrf())?>,
    me: <?=json_encode($me['id'] ?? 0)?>,
    isHr: <?=is_hr($u) ? 'true' : 'false'?>
  };

  // Dynamic Time-of-Day Greeting (Morning / Afternoon / Evening based on user device time)
  (function() {
    const h = new Date().getHours();
    let g = 'Good morning', icon = '🌤️';
    if (h >= 12 && h < 18) {
      g = 'Good afternoon';
      icon = '☀️';
    } else if (h >= 18 || h < 5) {
      g = 'Good evening';
      icon = '🌙';
    }
    const el = document.getElementById('dash-greeting-heading');
    if (el) {
      const fn = el.getAttribute('data-firstname') || '';
      el.textContent = `${g}, ${fn}! ${icon}`;
    }
  })();

  // Live Handlers for HRIS Fixes: Leave Filing/Approval, HR OT Approval, Office DTR Punch, 201 Delete
  (function() {
    const postForm = async (url, fd) => {
      fd.append('csrf', window.HRIS.csrf);
      const res = await fetch(url, { method: 'POST', headers: { 'X-CSRF-Token': window.HRIS.csrf }, body: fd });
      const data = await res.json();
      if (!res.ok || data.error) throw new Error(data.error || 'Request failed');
      return data;
    };

    // 1. Leave Request Modal
    const lvDlg = document.getElementById('leaveRequestDialog');
    const openLvBtn = document.getElementById('openLeaveModalBtn');
    if (openLvBtn && lvDlg) {
      openLvBtn.addEventListener('click', () => lvDlg.showModal());
      ['closeLeaveModalBtn', 'cancelLeaveModalBtn'].forEach(id => {
        const b = document.getElementById(id);
        if (b) b.addEventListener('click', () => lvDlg.close());
      });
      const lvForm = document.getElementById('leaveRequestForm');
      if (lvForm) {
        lvForm.addEventListener('submit', async (e) => {
          e.preventDefault();
          try {
            const fd = new FormData(lvForm);
            fd.append('action', 'submit_leave');
            const out = await postForm('leave_api.php', fd);
            alert(out.message || 'Leave request submitted!');
            lvDlg.close();
            location.reload();
          } catch (err) { alert(err.message); }
        });
      }
    }

    // 2. HR Leave Approve / Reject
    document.querySelectorAll('.review-leave-btn').forEach(btn => {
      btn.addEventListener('click', async () => {
        const decision = btn.getAttribute('data-decision');
        if (!confirm(`Mark leave request #${btn.getAttribute('data-id')} as ${decision}?`)) return;
        try {
          const fd = new FormData();
          fd.append('action', 'review_leave');
          fd.append('request_id', btn.getAttribute('data-id'));
          fd.append('decision', decision);
          const out = await postForm('leave_api.php', fd);
          alert(out.message || 'Updated');
          location.reload();
        } catch (err) { alert(err.message); }
      });
    });

    // 3. HR Overtime Approve / Reject (HRIS-G1)
    document.querySelectorAll('.review-ot-btn').forEach(btn => {
      btn.addEventListener('click', async () => {
        const decision = btn.getAttribute('data-decision');
        if (!confirm(`Mark overtime request #${btn.getAttribute('data-id')} as ${decision}?`)) return;
        try {
          const fd = new FormData();
          fd.append('action', 'review_ot');
          fd.append('request_id', btn.getAttribute('data-id'));
          fd.append('decision', decision);
          const out = await postForm('ot_api.php', fd);
          alert(out.message || 'Updated');
          location.reload();
        } catch (err) { alert(err.message); }
      });
    });

    // 4. Daily Office DTR Clock In / Clock Out (HRIS-G3)
    document.querySelectorAll('.dtr-punch-btn').forEach(btn => {
      btn.addEventListener('click', async () => {
        try {
          const fd = new FormData();
          fd.append('action', btn.getAttribute('data-dtr-action'));
          const rem = document.getElementById('dtrRemarksInput');
          if (rem) fd.append('remarks', rem.value || '');
          const out = await postForm('dtr_api.php', fd);
          alert(out.message || 'Recorded');
          location.reload();
        } catch (err) { alert(err.message); }
      });
    });

    // 5. 201 File Delete (HRIS-G7)
    document.querySelectorAll('.delete-201-doc').forEach(btn => {
      btn.addEventListener('click', async () => {
        if (!confirm('Delete this 201 document permanently?')) return;
        try {
          const fd = new FormData();
          fd.append('document_id', btn.getAttribute('data-doc-id'));
          const out = await postForm('api.php?action=delete_document', fd);
          alert(out.message || 'Deleted');
          location.reload();
        } catch (err) { alert(err.message); }
      });
    });

    // 6. Dynamic Holiday / Event Calendar Add & Remove (HR/Admin Only)
    const addHolForm = document.getElementById('addHolidayForm');
    if (addHolForm) {
      addHolForm.addEventListener('submit', async (e) => {
        e.preventDefault();
        try {
          const fd = new FormData(addHolForm);
          fd.append('action', 'add_holiday');
          const out = await postForm('holiday_api.php', fd);
          alert(out.message || 'Added to calendar');
          location.reload();
        } catch (err) { alert(err.message); }
      });
    }
    document.querySelectorAll('.delete-holiday-btn').forEach(btn => {
      btn.addEventListener('click', async () => {
        if (!confirm('Remove this holiday/event from the calendar?')) return;
        try {
          const fd = new FormData();
          fd.append('action', 'delete_holiday');
          fd.append('holiday_id', btn.getAttribute('data-id'));
          const out = await postForm('holiday_api.php', fd);
          alert(out.message || 'Removed');
          location.reload();
        } catch (err) { alert(err.message); }
      });
    });
  })();
</script>
<script src="assets/app.js?v=<?=filemtime(__DIR__.'/assets/app.js')?>"></script>
<script>
(function() {
  const csrf = () => (window.HRIS && window.HRIS.csrf) ? window.HRIS.csrf : (document.querySelector('meta[name="csrf-token"]')?.content || '');
  function showMsg(msg) {
    const t = document.getElementById('toast');
    if (t) {
      t.textContent = msg;
      t.classList.add('show');
      setTimeout(() => t.classList.remove('show'), 3400);
    } else {
      alert(msg);
    }
  }

  // 1. Manual / Backdated DTR Entry (Tracked)
  const manualDtrForm = document.getElementById('manualDtrForm');
  if (manualDtrForm) {
    manualDtrForm.addEventListener('submit', async (ev) => {
      ev.preventDefault();
      const btn = manualDtrForm.querySelector('button[type="submit"]');
      if (btn) { btn.disabled = true; btn.textContent = 'Saving...'; }
      try {
        const fd = new FormData(manualDtrForm);
        fd.append('action', 'manual_entry');
        fd.append('csrf', csrf());
        const res = await fetch('dtr_api.php', { method: 'POST', headers: { 'X-CSRF-Token': csrf() }, body: fd });
        const data = await res.json();
        if (!res.ok || !data.ok) throw new Error(data.error || 'Failed to save manual attendance.');
        showMsg(data.message || 'Manual DTR saved.');
        sessionStorage.setItem('hris_reopen_tab', 'view-time-in-out');
        setTimeout(() => location.reload(), 500);
      } catch (err) {
        showMsg(err.message || 'Error saving manual DTR');
      } finally {
        if (btn) { btn.disabled = false; btn.textContent = 'Save Manual DTR'; }
      }
    });
  }

  // 2. HR / Admin: Manual SL & VL Balance Adjustment
  const balTable = document.getElementById('adminLeaveBalancesTable');
  if (balTable) {
    balTable.addEventListener('click', async (ev) => {
      const btn = ev.target.closest('.save-leave-bal-btn');
      if (!btn) return;
      const tr = btn.closest('tr[data-emp-id]');
      if (!tr) return;
      const empId = btn.dataset.empId;
      const vl = tr.querySelector('.adj-vl-input')?.value ?? '10.0';
      const sl = tr.querySelector('.adj-sl-input')?.value ?? '10.0';
      btn.disabled = true;
      btn.textContent = 'Saving...';
      try {
        const fd = new FormData();
        fd.append('action', 'admin_adjust_balance');
        fd.append('employee_id', empId);
        fd.append('vl_balance', vl);
        fd.append('sl_balance', sl);
        fd.append('csrf', csrf());
        const res = await fetch('leave_api.php', { method: 'POST', headers: { 'X-CSRF-Token': csrf() }, body: fd });
        const data = await res.json();
        if (!res.ok || !data.ok) throw new Error(data.error || 'Failed to update balance.');
        showMsg(data.message || 'Leave balance updated.');
        sessionStorage.setItem('hris_reopen_tab', 'view-leave-balances');
        setTimeout(() => location.reload(), 500);
      } catch (err) {
        showMsg(err.message || 'Update failed');
      } finally {
        btn.disabled = false;
        btn.textContent = 'Save';
      }
    });
  }

  // 3. HR / Admin: CSV Import of SL & VL Balances
  const csvForm = document.getElementById('leaveCsvImportForm');
  if (csvForm) {
    csvForm.addEventListener('submit', async (ev) => {
      ev.preventDefault();
      const btn = csvForm.querySelector('button[type="submit"]');
      if (btn) { btn.disabled = true; btn.textContent = 'Importing...'; }
      try {
        const fd = new FormData(csvForm);
        fd.append('action', 'admin_import_balances');
        fd.append('csrf', csrf());
        const res = await fetch('leave_api.php', { method: 'POST', headers: { 'X-CSRF-Token': csrf() }, body: fd });
        const data = await res.json();
        if (!res.ok || !data.ok) throw new Error(data.error || 'CSV import failed.');
        showMsg(data.message || 'Leave balances imported.');
        sessionStorage.setItem('hris_reopen_tab', 'view-leave-balances');
        setTimeout(() => location.reload(), 700);
      } catch (err) {
        showMsg(err.message || 'CSV import error');
      } finally {
        if (btn) { btn.disabled = false; btn.textContent = 'Import CSV'; }
      }
    });
  }

  // 4. Notification Bell Dropdown + Check All + Mark Read
  const bellBtn = document.getElementById('notifBellBtn');
  const notifPanel = document.getElementById('notifDropdownPanel');
  const chkAll = document.getElementById('notifCheckAll');
  const markSelBtn = document.getElementById('notifMarkSelectedBtn');
  const markAllBtn = document.getElementById('notifMarkAllBtn');
  if (bellBtn && notifPanel) {
    bellBtn.addEventListener('click', (ev) => {
      ev.stopPropagation();
      notifPanel.style.display = notifPanel.style.display === 'block' ? 'none' : 'block';
    });
    document.addEventListener('click', (ev) => {
      if (!notifPanel.contains(ev.target) && ev.target !== bellBtn) {
        notifPanel.style.display = 'none';
      }
    });
    if (chkAll) {
      chkAll.addEventListener('change', () => {
        notifPanel.querySelectorAll('.notif-item-chk').forEach(c => { c.checked = chkAll.checked; });
      });
    }
    if (markSelBtn) {
      markSelBtn.addEventListener('click', async () => {
        const ids = [...notifPanel.querySelectorAll('.notif-item-chk:checked')].map(c => c.value);
        if (!ids.length) { showMsg('Select at least one notification (or click Check All).'); return; }
        const fd = new FormData();
        fd.append('action', 'mark_notifications_read');
        fd.append('ids', ids.join(','));
        fd.append('csrf', csrf());
        const res = await fetch('leave_api.php', { method: 'POST', headers: { 'X-CSRF-Token': csrf() }, body: fd });
        const data = await res.json();
        showMsg(data.message || 'Marked read.');
        setTimeout(() => location.reload(), 450);
      });
    }
    if (markAllBtn) {
      markAllBtn.addEventListener('click', async () => {
        const fd = new FormData();
        fd.append('action', 'mark_notifications_read');
        fd.append('mark_all', '1');
        fd.append('csrf', csrf());
        const res = await fetch('leave_api.php', { method: 'POST', headers: { 'X-CSRF-Token': csrf() }, body: fd });
        const data = await res.json();
        showMsg(data.message || 'All notifications marked read.');
        setTimeout(() => location.reload(), 450);
      });
    }
  }

  // 5. Flexible Leave Duration Mode (Full Day / Half Day / Hours)
  function wireLeaveDuration(modeSel, startInp, endInp, endWrap, hrsWrap, hrsInp, daysInp) {
    if (!modeSel) return;
    function sync() {
      const m = modeSel.value;
      if (m === 'half_day_am' || m === 'half_day_pm') {
        if (endWrap) endWrap.style.display = 'none';
        if (hrsWrap) hrsWrap.style.display = 'none';
        if (endInp && startInp) endInp.value = startInp.value;
        if (hrsInp) hrsInp.value = '4';
        if (daysInp) daysInp.value = '0.50';
      } else if (m === 'hours') {
        if (endWrap) endWrap.style.display = 'none';
        if (hrsWrap) hrsWrap.style.display = '';
        if (endInp && startInp) endInp.value = startInp.value;
        const h = parseFloat(hrsInp?.value || '4') || 4;
        if (daysInp) daysInp.value = (Math.max(0.25, h / 8)).toFixed(2);
      } else {
        if (endWrap) endWrap.style.display = '';
        if (hrsWrap) hrsWrap.style.display = 'none';
        if (startInp?.value && endInp?.value && endInp.value >= startInp.value && daysInp) {
          const d1 = new Date(startInp.value + 'T00:00:00');
          const d2 = new Date(endInp.value + 'T00:00:00');
          const diff = Math.round((d2 - d1) / 86400000) + 1;
          daysInp.value = diff.toFixed(2);
        }
      }
    }
    modeSel.addEventListener('change', sync);
    startInp?.addEventListener('change', sync);
    endInp?.addEventListener('change', sync);
    hrsInp?.addEventListener('input', sync);
    sync();
  }
  wireLeaveDuration(
    document.getElementById('lv_dur_mode'),
    document.getElementById('lv_start'),
    document.getElementById('lv_end'),
    document.getElementById('lv_end_wrap'),
    document.getElementById('lv_hours_wrap'),
    document.getElementById('lv_hours'),
    document.getElementById('lv_days')
  );
  wireLeaveDuration(
    document.getElementById('admLvDurMode'),
    document.getElementById('admLvStart'),
    document.getElementById('admLvEnd'),
    document.getElementById('admLvEndWrap'),
    document.getElementById('admLvHoursWrap'),
    document.getElementById('admLvHours'),
    null
  );

  // 6. HR / Admin: File Leave on Behalf of Other Staff
  const admLeaveForm = document.getElementById('adminFileLeaveForm');
  if (admLeaveForm) {
    admLeaveForm.addEventListener('submit', async (ev) => {
      ev.preventDefault();
      const btn = admLeaveForm.querySelector('button[type="submit"]');
      if (btn) { btn.disabled = true; btn.textContent = 'Filing...'; }
      try {
        const fd = new FormData(admLeaveForm);
        fd.append('action', 'admin_file_leave');
        fd.append('csrf', csrf());
        const res = await fetch('leave_api.php', { method: 'POST', headers: { 'X-CSRF-Token': csrf() }, body: fd });
        const data = await res.json();
        if (!res.ok || !data.ok) throw new Error(data.error || 'Failed to file leave.');
        showMsg(data.message || 'Leave filed for staff.');
        sessionStorage.setItem('hris_reopen_tab', 'view-leave-balances');
        setTimeout(() => location.reload(), 550);
      } catch (err) {
        showMsg(err.message || 'Error filing leave');
      } finally {
        if (btn) { btn.disabled = false; btn.textContent = 'File Leave for Staff'; }
      }
    });
  }

  // 7. Quick-fill Manual DTR Date from Cutoff Calendar or Missing Attendance Banner
  document.querySelectorAll('.quick-fill-dtr-date').forEach((el) => {
    el.addEventListener('click', () => {
      const dt = el.getAttribute('data-date');
      const det = document.getElementById('manualDtrDetails');
      const inp = document.querySelector('#manualDtrForm input[name="work_date"]');
      if (det) det.open = true;
      if (inp && dt) inp.value = dt;
      det?.scrollIntoView({ behavior: 'smooth', block: 'center' });
    });
  });

  // Reopen active tab after reload
  const reopenTab = sessionStorage.getItem('hris_reopen_tab');
  if (reopenTab) {
    sessionStorage.removeItem('hris_reopen_tab');
    window.addEventListener('load', () => {
      const nav = document.querySelector(`.nav-link-item[data-view="${reopenTab}"]`);
      if (nav) nav.click();
    });
  }
})();
</script>
</body>
</html>
