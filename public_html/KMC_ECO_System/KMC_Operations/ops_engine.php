<?php
declare(strict_types=1);

/**
 * K.M. CASTILLO TAX AND ACCOUNTING SERVICES — KMC OPERATIONS ENGINE
 * Consolidated Accounting Firm Workflow Engine (12-Step Process Flow)
 * Synced live with HRIS (`users`, `employees`, `enterprise_clients`) in `kmc_eco_dev` / `u893272946_kmc_eco_db`.
 */

date_default_timezone_set('Asia/Manila');

require_once __DIR__ . '/../shared/db_config.php';
if (file_exists(__DIR__ . '/../shared/central_auth.php')) {
    require_once __DIR__ . '/../shared/central_auth.php';
}
if (file_exists(__DIR__ . '/../shared/access_control_helper.php')) {
    require_once __DIR__ . '/../shared/access_control_helper.php';
}

if (session_status() === PHP_SESSION_NONE) {
    ini_set('session.use_strict_mode', '1');
    ini_set('session.cookie_httponly', '1');
    ini_set('session.cookie_samesite', 'Lax');
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
        ini_set('session.cookie_secure', '1');
    }
    session_start();
}

const OPS_STAGES = [
    1  => ['key' => 'inquiry',            'label' => 'Client Inquiry',            'dept' => 'Marketing',  'color' => '#db2777'],
    2  => ['key' => 'marketing',          'label' => 'Marketing Assessment',      'dept' => 'Marketing',  'color' => '#059669'],
    3  => ['key' => 'proposal_review',    'label' => 'Proposal Review',           'dept' => 'Marketing',  'color' => '#1d4ed8'],
    4  => ['key' => 'status_monitoring',  'label' => 'Client Follow-Up',          'dept' => 'Marketing',  'color' => '#ea580c'],
    5  => ['key' => 'engaged',            'label' => 'Engaged',                   'dept' => 'Marketing',  'color' => '#6d28d9'],
    6  => ['key' => 'billing',            'label' => 'Billing & SOA',             'dept' => 'Billing',    'color' => '#0284c7'],
    7  => ['key' => 'collection',         'label' => 'Payment Verification',      'dept' => 'Collection', 'color' => '#0d9488'],
    8  => ['key' => 'onboarding',         'label' => 'Client Onboarding',         'dept' => 'Operations', 'color' => '#1e3a8a'],
    9  => ['key' => 'execution',          'label' => 'Service Execution',         'dept' => 'Operations', 'color' => '#dc2626'],
    10 => ['key' => 'quality_review',     'label' => 'Quality Review',            'dept' => 'Operations', 'color' => '#7c3aed'],
    11 => ['key' => 'client_delivery',    'label' => 'Client Delivery & Filing',  'dept' => 'Operations', 'color' => '#0369a1'],
    12 => ['key' => 'archived',           'label' => 'Permanent Archive',         'dept' => 'Archiving',  'color' => '#92400e'],
];

const OPS_SERVICE_LINES = ['Audit', 'Tax Department', 'SEC', 'BIR LOA', 'Monthly'];
const OPS_DEPARTMENTS   = ['Executive', 'Marketing', 'Billing', 'Collection', 'Audit', 'Tax Department', 'SEC', 'BIR LOA', 'Monthly', 'Archiving'];
const OPS_PRIORITY_TAGS = ['NORMAL', 'URGENT', 'TO PASS', 'PARK'];
const OPS_BILLING_FREQUENCIES = ['One-Time', 'Monthly', 'Quarterly', 'Semi-Annual', 'Annual'];
const OPS_DOC_CATEGORIES = [
    'Signed Contract / Proposal',
    'SOA / Invoice / Official Receipt',
    'BIR / SEC / LGU Filings',
    'Bookkeeping / QBO Reports',
    'AFS / Audit Working Papers',
    'Client Requirements / Corporate Docs',
    'Permanent File Archive',
];

function ops_e(?string $s): string {
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

function ops_csrf_token(): string {
    if (empty($_SESSION['ops_csrf'])) {
        $_SESSION['ops_csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['ops_csrf'];
}

function ops_verify_csrf(): void {
    $hdr = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? '');
    if (empty($_SESSION['ops_csrf']) || !hash_equals($_SESSION['ops_csrf'], (string)$hdr)) {
        http_response_code(403);
        header('Content-Type: application/json');
        echo json_encode(['ok' => false, 'error' => 'Invalid or expired security token. Please refresh the page.']);
        exit;
    }
}

function ops_db(): PDO {
    $pdo = kmc_pdo(true);
    if (!$pdo) {
        throw new RuntimeException('Unable to connect to KMC Operations database.');
    }
    ops_ensure_schema($pdo);
    return $pdo;
}

function ops_require_user(): array {
    $u = $_SESSION['user'] ?? null;
    if (!$u && !empty($_SESSION['tire_portal_user']) && is_array($_SESSION['tire_portal_user'])) {
        $tu = $_SESSION['tire_portal_user'];
        if (($tu['access_type'] ?? '') === 'Super_Admin') {
            $u = [
                'id'          => (int)($tu['central_user_id'] ?? 0),
                'employee_id' => 0,
                'code'        => 'DEV-ADMIN',
                'name'        => (string)($tu['name'] ?? 'Level 1 Developer Admin'),
                'email'       => (string)($tu['email'] ?? ''),
                'role'        => 'admin',
                'department'  => 'System Administration',
                'position'    => 'Level 1 Developer Admin',
                'is_tire_dev' => true,
            ];
            $_SESSION['user'] = $u;
        }
    }

    $isValidSession = is_array($u) && (
        !empty($u['id']) ||
        !empty($u['is_tire_dev']) ||
        (strtolower((string)($u['role'] ?? '')) === 'admin' && (!empty($u['name']) || !empty($u['email'])))
    );

    if (!$isValidSession) {
        $loginUrl = '../Human%20Resources%20Information%20System/login.php';
        if (isset($_SERVER['HTTP_X_REQUESTED_WITH'])
            || strpos($_SERVER['SCRIPT_NAME'] ?? '', 'ops_api.php') !== false
            || strpos($_SERVER['SCRIPT_NAME'] ?? '', 'billing_api.php') !== false
            || strpos($_SERVER['SCRIPT_NAME'] ?? '', 'collection_api.php') !== false
        ) {
            http_response_code(401);
            header('Content-Type: application/json');
            echo json_encode(['ok' => false, 'error' => 'Session expired. Please sign in again.']);
            exit;
        }
        header('Location: ' . $loginUrl);
        exit;
    }

    $pdo = ops_db();
    $uid = (int)($u['id'] ?? 0);
    $email = trim((string)($u['email'] ?? ''));

    // Resolve live HRIS user + employee profile (clean query for MariaDB 11.8 native prepares)
    $row = false;
    try {
        if ($uid > 0) {
            $st = $pdo->prepare("
                SELECT usr.id, usr.email, usr.role,
                       COALESCE(emp.id, 0) AS employee_id,
                       COALESCE(emp.full_name, usr.email) AS full_name,
                       COALESCE(emp.department, '') AS department,
                       COALESCE(emp.position, '') AS position,
                       COALESCE(emp.employee_code, '') AS employee_code
                FROM users usr
                LEFT JOIN employees emp ON emp.user_id = usr.id
                WHERE usr.id = ?
                LIMIT 1
            ");
            $st->execute([$uid]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
        }
        if (!$row && $email !== '') {
            $st = $pdo->prepare("
                SELECT usr.id, usr.email, usr.role,
                       COALESCE(emp.id, 0) AS employee_id,
                       COALESCE(emp.full_name, usr.email) AS full_name,
                       COALESCE(emp.department, '') AS department,
                       COALESCE(emp.position, '') AS position,
                       COALESCE(emp.employee_code, '') AS employee_code
                FROM users usr
                LEFT JOIN employees emp ON emp.user_id = usr.id
                WHERE usr.email = ?
                LIMIT 1
            ");
            $st->execute([$email]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
        }
    } catch (Throwable $e) {
        $row = false;
    }

    if (!$row) {
        $row = [
            'id'            => $uid,
            'email'         => $email,
            'role'          => (string)($u['role'] ?? 'employee'),
            'employee_id'   => (int)($u['employee_id'] ?? 0),
            'full_name'     => (string)($u['name'] ?? ($email ?: 'Level 1 Admin')),
            'department'    => (string)($u['department'] ?? 'System Administration'),
            'position'      => (string)($u['position'] ?? 'Level 1 Developer Admin'),
            'employee_code' => (string)($u['code'] ?? 'DEV-ADMIN'),
        ];
    }

    // Load or infer department permissions (avoid writing user_id=0 into ops_user_permissions)
    $perm = ((int)$row['id'] > 0)
        ? ops_get_user_permissions($pdo, (int)$row['id'], $row)
        : ops_infer_default_permissions($row);
    $row['ops_role'] = $perm['ops_role'];
    $row['ops_depts'] = $perm['departments'];
    $row['can_approve'] = (bool)$perm['can_approve'];
    $row['can_manage_users'] = (bool)$perm['can_manage_users'];
    $row['can_waive_dp'] = (bool)$perm['can_waive_dp'];
    $row['is_exec'] = in_array($row['ops_role'], ['Owner / Manager', 'Operations Admin'], true) || strtolower((string)$row['role']) === 'admin';

    // Strictly align Marketing, Billing & Collection visibility with HRIS Access Control for non-Admins.
    // Regardless of HRIS department, any KMC Operations user always has full access to all Service Delivery Teams + Document Archiving + Client Portfolio.
    $row['can_billing'] = (bool)$row['is_exec'];
    $row['can_collection'] = (bool)$row['is_exec'];
    if (!$row['is_exec'] && (int)$row['id'] > 0) {
        $row['ops_depts'] = array_values(array_unique(array_merge(
            is_array($row['ops_depts']) ? $row['ops_depts'] : [],
            ['Audit', 'Tax Department', 'SEC', 'BIR LOA', 'Monthly', 'Archiving']
        )));
        $acFile = dirname(__DIR__) . '/shared/access_control_helper.php';
        if (is_file($acFile)) require_once $acFile;
        if (function_exists('kmc_ac_load_store') && function_exists('kmc_ac_effective_apps')) {
            $acStore = kmc_ac_load_store($pdo);
            $effApps = kmc_ac_effective_apps($row, $acStore);
            $row['can_billing'] = !empty($effApps['billing']);
            $row['can_collection'] = !empty($effApps['collection']);
            if (empty($effApps['crm'])) {
                $row['ops_depts'] = array_values(array_filter($row['ops_depts'], fn($d) => $d !== 'Marketing'));
            }
            if (empty($effApps['billing'])) {
                $row['ops_depts'] = array_values(array_filter($row['ops_depts'], fn($d) => $d !== 'Billing'));
            }
            if (empty($effApps['collection'])) {
                $row['ops_depts'] = array_values(array_filter($row['ops_depts'], fn($d) => $d !== 'Collection'));
            }
        }
    }

    return $row;
}

function ops_infer_default_permissions(array $hrisUser): array {
    $role = strtolower((string)($hrisUser['role'] ?? 'employee'));
    $dept = strtolower((string)($hrisUser['department'] ?? ''));
    $pos  = strtolower((string)($hrisUser['position'] ?? ''));
    $email = strtolower((string)($hrisUser['email'] ?? ''));

    if ($role === 'admin' || strpos($pos, 'owner') !== false || strpos($pos, 'manager') !== false) {
        return [
            'ops_role'         => 'Owner / Manager',
            'departments'      => OPS_DEPARTMENTS,
            'can_approve'      => 1,
            'can_manage_users' => 1,
            'can_waive_dp'     => 1,
        ];
    }

    if ($role === 'hr') {
        return [
            'ops_role'         => 'Operations Coordinator',
            'departments'      => ['Marketing', 'Audit', 'Tax Department', 'SEC', 'BIR LOA', 'Monthly', 'Archiving'],
            'can_approve'      => 1,
            'can_manage_users' => 0,
            'can_waive_dp'     => 0,
        ];
    }

    $depts = ['Audit', 'Tax Department', 'SEC', 'BIR LOA', 'Monthly', 'Archiving'];

    $isTL = strpos($pos, 'team leader') !== false;
    return [
        'ops_role'         => $isTL ? 'Team Leader (QA Reviewer)' : 'Associate / Specialist',
        'departments'      => array_values(array_unique($depts)),
        'can_approve'      => $isTL ? 1 : 0,
        'can_manage_users' => 0,
        'can_waive_dp'     => 0,
    ];
}

function ops_get_user_permissions(PDO $pdo, int $userId, array $hrisUser): array {
    $st = $pdo->prepare('SELECT * FROM ops_user_permissions WHERE user_id = ? LIMIT 1');
    $st->execute([$userId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if ($row) {
        $depts = json_decode((string)$row['departments_json'], true);
        if (!is_array($depts) || empty($depts)) {
            $depts = ['Monthly'];
        }
        return [
            'ops_role'         => (string)$row['ops_role'],
            'departments'      => $depts,
            'can_approve'      => (int)$row['can_approve'],
            'can_manage_users' => (int)$row['can_manage_users'],
            'can_waive_dp'     => (int)$row['can_waive_dp'],
        ];
    }

    $def = ops_infer_default_permissions($hrisUser);
    try {
        $ins = $pdo->prepare('INSERT IGNORE INTO ops_user_permissions (user_id, ops_role, departments_json, can_approve, can_manage_users, can_waive_dp) VALUES (?, ?, ?, ?, ?, ?)');
        $ins->execute([
            $userId,
            $def['ops_role'],
            json_encode($def['departments']),
            $def['can_approve'],
            $def['can_manage_users'],
            $def['can_waive_dp'],
        ]);
    } catch (Throwable $e) {}
    return $def;
}

function ops_user_has_dept(array $user, string $dept): bool {
    if (!empty($user['is_exec'])) return true;
    return in_array($dept, $user['ops_depts'] ?? [], true);
}

function ops_ensure_schema(PDO $pdo): void {
    static $done = false;
    if ($done) return;
    $done = true;

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS ops_user_permissions (
            user_id INT PRIMARY KEY,
            ops_role VARCHAR(80) NOT NULL DEFAULT 'Associate / Specialist',
            departments_json TEXT NOT NULL,
            can_approve TINYINT(1) NOT NULL DEFAULT 0,
            can_manage_users TINYINT(1) NOT NULL DEFAULT 0,
            can_waive_dp TINYINT(1) NOT NULL DEFAULT 0,
            updated_by INT NULL,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS ops_clients (
            id INT AUTO_INCREMENT PRIMARY KEY,
            client_code VARCHAR(40) NOT NULL UNIQUE,
            name VARCHAR(200) NOT NULL,
            tin VARCHAR(50) NULL,
            rdo_code VARCHAR(30) NULL,
            business_type VARCHAR(80) NOT NULL DEFAULT 'Corporation',
            sec_dti_no VARCHAR(80) NULL,
            contact_person VARCHAR(150) NULL,
            contact_email VARCHAR(150) NULL,
            contact_phone VARCHAR(60) NULL,
            address VARCHAR(300) NULL,
            google_drive_url VARCHAR(500) NULL,
            client_gc_link VARCHAR(300) NULL,
            billing_terms VARCHAR(80) NOT NULL DEFAULT 'Monthly Retainer',
            retainer_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            assigned_tl_user_id INT NULL,
            status VARCHAR(40) NOT NULL DEFAULT 'Active',
            notes TEXT NULL,
            created_by INT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS ops_engagements (
            id INT AUTO_INCREMENT PRIMARY KEY,
            ref_no VARCHAR(40) NOT NULL UNIQUE,
            client_id INT NOT NULL,
            title VARCHAR(220) NOT NULL,
            service_line VARCHAR(60) NOT NULL DEFAULT 'Monthly',
            engagement_type VARCHAR(60) NOT NULL DEFAULT 'Monthly Retainer',
            stage_no TINYINT NOT NULL DEFAULT 1,
            priority_tag VARCHAR(20) NOT NULL DEFAULT 'NORMAL',
            contract_fee DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            dp_required_pct DECIMAL(5,2) NOT NULL DEFAULT 50.00,
            dp_paid_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            dp_waived TINYINT(1) NOT NULL DEFAULT 0,
            dp_waived_by VARCHAR(150) NULL,
            billing_status VARCHAR(40) NOT NULL DEFAULT 'Unbilled',
            assigned_user_id INT NULL,
            qa_reviewer_user_id INT NULL,
            due_date DATE NULL,
            period_label VARCHAR(80) NULL,
            scope_notes TEXT NULL,
            status VARCHAR(40) NOT NULL DEFAULT 'Active',
            created_by INT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_ops_eng_client (client_id),
            INDEX idx_ops_eng_service (service_line),
            INDEX idx_ops_eng_stage (stage_no)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS ops_tasks (
            id INT AUTO_INCREMENT PRIMARY KEY,
            engagement_id INT NOT NULL,
            client_id INT NOT NULL,
            title VARCHAR(220) NOT NULL,
            department VARCHAR(60) NOT NULL DEFAULT 'Monthly',
            priority_tag VARCHAR(20) NOT NULL DEFAULT 'NORMAL',
            status VARCHAR(30) NOT NULL DEFAULT 'Pending',
            assigned_user_id INT NULL,
            due_date DATE NULL,
            remarks VARCHAR(500) NULL,
            completed_by INT NULL,
            completed_at DATETIME NULL,
            created_by INT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_ops_task_eng (engagement_id),
            INDEX idx_ops_task_dept (department)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS ops_approvals (
            id INT AUTO_INCREMENT PRIMARY KEY,
            engagement_id INT NULL,
            client_id INT NULL,
            approval_type VARCHAR(60) NOT NULL,
            department VARCHAR(60) NOT NULL DEFAULT 'Executive',
            title VARCHAR(220) NOT NULL,
            details TEXT NULL,
            amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            status VARCHAR(30) NOT NULL DEFAULT 'Pending',
            requested_by INT NOT NULL,
            requested_by_name VARCHAR(150) NOT NULL,
            decided_by INT NULL,
            decided_by_name VARCHAR(150) NULL,
            decision_remarks TEXT NULL,
            decided_at DATETIME NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_ops_app_status (status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS ops_billing_ledger (
            id INT AUTO_INCREMENT PRIMARY KEY,
            soa_no VARCHAR(40) NOT NULL UNIQUE,
            engagement_id INT NOT NULL,
            client_id INT NOT NULL,
            service_line VARCHAR(60) NOT NULL DEFAULT 'Monthly',
            description VARCHAR(240) NOT NULL,
            total_fee DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            dp_required DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            amount_paid DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            payment_status VARCHAR(40) NOT NULL DEFAULT 'SOA Sent',
            or_reference VARCHAR(100) NULL,
            due_date DATE NULL,
            paid_at DATETIME NULL,
            routed_to_ops TINYINT(1) NOT NULL DEFAULT 0,
            created_by INT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_ops_bill_client (client_id),
            INDEX idx_ops_bill_eng (engagement_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS ops_documents (
            id INT AUTO_INCREMENT PRIMARY KEY,
            client_id INT NOT NULL,
            engagement_id INT NULL,
            service_line VARCHAR(60) NOT NULL DEFAULT 'Monthly',
            category VARCHAR(100) NOT NULL DEFAULT 'Permanent File Archive',
            title VARCHAR(220) NOT NULL,
            file_path VARCHAR(500) NULL,
            external_url VARCHAR(500) NULL,
            file_size INT NOT NULL DEFAULT 0,
            tax_period VARCHAR(60) NULL,
            notes VARCHAR(400) NULL,
            uploaded_by INT NOT NULL,
            uploaded_by_name VARCHAR(150) NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_ops_doc_client (client_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS ops_notifications (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            title VARCHAR(200) NOT NULL,
            message TEXT NOT NULL,
            target_tab VARCHAR(80) NOT NULL DEFAULT 'view-dashboard',
            is_read TINYINT(1) NOT NULL DEFAULT 0,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_ops_notif_user (user_id, is_read)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS ops_audit_log (
            id INT AUTO_INCREMENT PRIMARY KEY,
            client_id INT NULL,
            engagement_id INT NULL,
            user_id INT NOT NULL,
            user_name VARCHAR(150) NOT NULL,
            user_dept VARCHAR(100) NULL,
            action VARCHAR(100) NOT NULL,
            summary TEXT NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_ops_audit_client (client_id),
            INDEX idx_ops_audit_eng (engagement_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS ops_engagement_comments (
            id INT AUTO_INCREMENT PRIMARY KEY,
            engagement_id INT NOT NULL,
            client_id INT NOT NULL,
            user_id INT NOT NULL,
            user_name VARCHAR(150) NOT NULL,
            user_role VARCHAR(100) NULL,
            comment TEXT NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_ops_cmt_eng (engagement_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // Safe auto-migration for Monthly Recurring Task Renewal columns
    try {
        $cols = $pdo->query("SHOW COLUMNS FROM ops_engagements")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('is_recurring', $cols, true)) {
            $pdo->exec("ALTER TABLE ops_engagements ADD COLUMN is_recurring TINYINT(1) NOT NULL DEFAULT 0 AFTER engagement_type");
            $pdo->exec("UPDATE ops_engagements SET is_recurring = 1 WHERE service_line = 'Monthly' OR engagement_type = 'Monthly Retainer'");
        }
        if (!in_array('last_renewed_period', $cols, true)) {
            $pdo->exec("ALTER TABLE ops_engagements ADD COLUMN last_renewed_period VARCHAR(20) NULL AFTER period_label");
        }
        if (!in_array('ops_ticket_no', $cols, true)) {
            $pdo->exec("ALTER TABLE ops_engagements ADD COLUMN ops_ticket_no VARCHAR(40) NULL AFTER ref_no");
            // Backfill separate Ops Ticket IDs for engagements already cleared/disbursed after Billing
            $clearedRows = $pdo->query("SELECT id, service_line FROM ops_engagements WHERE (stage_no >= 8 OR dp_waived = 1) AND (ops_ticket_no IS NULL OR ops_ticket_no = '') ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($clearedRows as $cr) {
                ops_assign_ticket_no($pdo, (int)$cr['id'], (string)$cr['service_line']);
            }
        }
    } catch (Throwable $e) {}

    // Safe auto-migration for Billing Portal & Special Case Owner Approval columns
    try {
        $bCols = $pdo->query("SHOW COLUMNS FROM ops_billing_ledger")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('payment_terms', $bCols, true)) {
            $pdo->exec("ALTER TABLE ops_billing_ledger ADD COLUMN payment_terms VARCHAR(100) NOT NULL DEFAULT '50% DP / 50% Upon Delivery' AFTER description");
        }
        if (!in_array('payment_mode', $bCols, true)) {
            $pdo->exec("ALTER TABLE ops_billing_ledger ADD COLUMN payment_mode VARCHAR(60) NULL AFTER or_reference");
        }
        if (!in_array('special_case_note', $bCols, true)) {
            $pdo->exec("ALTER TABLE ops_billing_ledger ADD COLUMN special_case_note TEXT NULL AFTER routed_to_ops");
        }
        if (!in_array('owner_approved_by', $bCols, true)) {
            $pdo->exec("ALTER TABLE ops_billing_ledger ADD COLUMN owner_approved_by VARCHAR(150) NULL AFTER special_case_note");
        }
        if (!in_array('soa_sent_at', $bCols, true)) {
            $pdo->exec("ALTER TABLE ops_billing_ledger ADD COLUMN soa_sent_at DATETIME NULL AFTER owner_approved_by");
        }
        if (!in_array('soa_sent_to', $bCols, true)) {
            $pdo->exec("ALTER TABLE ops_billing_ledger ADD COLUMN soa_sent_to VARCHAR(180) NULL AFTER soa_sent_at");
        }
    } catch (Throwable $e) {}

    // Safe auto-migration for Per-Service Recurring / Retainer Billing Schedule columns
    try {
        $eCols2 = $pdo->query("SHOW COLUMNS FROM ops_engagements")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('billing_frequency', $eCols2, true)) {
            $pdo->exec("ALTER TABLE ops_engagements ADD COLUMN billing_frequency VARCHAR(30) NOT NULL DEFAULT 'One-Time' AFTER is_recurring");
            $pdo->exec("UPDATE ops_engagements SET billing_frequency = 'Monthly' WHERE is_recurring = 1 OR service_line = 'Monthly' OR engagement_type = 'Monthly Retainer'");
        }
        if (!in_array('billing_day_of_month', $eCols2, true)) {
            $pdo->exec("ALTER TABLE ops_engagements ADD COLUMN billing_day_of_month TINYINT NOT NULL DEFAULT 20 AFTER billing_frequency");
        }
        if (!in_array('due_day_of_month', $eCols2, true)) {
            $pdo->exec("ALTER TABLE ops_engagements ADD COLUMN due_day_of_month TINYINT NOT NULL DEFAULT 5 AFTER billing_day_of_month");
        }
        if (!in_array('next_billing_date', $eCols2, true)) {
            $pdo->exec("ALTER TABLE ops_engagements ADD COLUMN next_billing_date DATE NULL AFTER due_day_of_month");
            $defaultNext = date('Y-m') . '-20';
            if (strtotime($defaultNext) < strtotime(date('Y-m-d'))) {
                $defaultNext = date('Y-m', strtotime('+1 month')) . '-20';
            }
            $pdo->prepare("UPDATE ops_engagements SET next_billing_date = ? WHERE billing_frequency <> 'One-Time' AND next_billing_date IS NULL")->execute([$defaultNext]);
        }
        if (!in_array('recurring_status', $eCols2, true)) {
            $pdo->exec("ALTER TABLE ops_engagements ADD COLUMN recurring_status VARCHAR(20) NOT NULL DEFAULT 'Active' AFTER next_billing_date");
        }
    } catch (Throwable $e) {}

    // Safe auto-migration for Billing Ledger recurring cycle key & approved adjustments
    try {
        $bCols2 = $pdo->query("SHOW COLUMNS FROM ops_billing_ledger")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('billing_period_key', $bCols2, true)) {
            $pdo->exec("ALTER TABLE ops_billing_ledger ADD COLUMN billing_period_key VARCHAR(60) NULL AFTER description");
            $pdo->exec("ALTER TABLE ops_billing_ledger ADD INDEX idx_ops_bill_period_key (billing_period_key)");
        }
        if (!in_array('billing_frequency', $bCols2, true)) {
            $pdo->exec("ALTER TABLE ops_billing_ledger ADD COLUMN billing_frequency VARCHAR(30) NOT NULL DEFAULT 'One-Time' AFTER billing_period_key");
        }
        if (!in_array('adjustment_amount', $bCols2, true)) {
            $pdo->exec("ALTER TABLE ops_billing_ledger ADD COLUMN adjustment_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER total_fee");
        }
        if (!in_array('advances_amount', $bCols2, true)) {
            $pdo->exec("ALTER TABLE ops_billing_ledger ADD COLUMN advances_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER adjustment_amount");
        }
        if (!in_array('advances_note', $bCols2, true)) {
            $pdo->exec("ALTER TABLE ops_billing_ledger ADD COLUMN advances_note TEXT NULL AFTER advances_amount");
        }
    } catch (Throwable $e) {}

    // Client Advances / Out-of-Pocket Reimbursements (Added by Billing, Validated by Collection)
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS billing_advances (
            id INT AUTO_INCREMENT PRIMARY KEY,
            billing_id INT NOT NULL,
            engagement_id INT NOT NULL,
            client_id INT NOT NULL,
            category VARCHAR(60) NOT NULL DEFAULT 'Government / BIR / SEC Fee',
            description VARCHAR(255) NOT NULL,
            amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            receipt_ref VARCHAR(120) NULL,
            status VARCHAR(30) NOT NULL DEFAULT 'Pending Validation',
            added_by INT NOT NULL,
            added_by_name VARCHAR(150) NOT NULL,
            validated_by INT NULL,
            validated_by_name VARCHAR(150) NULL,
            validation_notes TEXT NULL,
            validated_at DATETIME NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_badv_billing (billing_id),
            INDEX idx_badv_client (client_id),
            INDEX idx_badv_status (status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // Accounts Payable & Disbursement Management (Operating, Client Gov Contributions, Client Advances/Reimbursable)
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS ap_disbursements (
            id INT AUTO_INCREMENT PRIMARY KEY,
            voucher_no VARCHAR(40) NOT NULL UNIQUE,
            category VARCHAR(50) NOT NULL DEFAULT 'KMC Operating Expenses',
            classification VARCHAR(80) NOT NULL DEFAULT 'General Operating Expense',
            client_id INT NULL,
            engagement_id INT NULL,
            billing_id INT NULL,
            contribution_period VARCHAR(40) NULL,
            payee VARCHAR(180) NOT NULL,
            particulars TEXT NOT NULL,
            amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            due_date DATE NULL,
            payment_method VARCHAR(50) NOT NULL DEFAULT 'Bank Transfer',
            payment_reference VARCHAR(120) NULL,
            is_reimbursable TINYINT(1) NOT NULL DEFAULT 0,
            is_loan_principal TINYINT(1) NOT NULL DEFAULT 0,
            client_funds_confirmed TINYINT(1) NOT NULL DEFAULT 0,
            owner_advance_override TINYINT(1) NOT NULL DEFAULT 0,
            supporting_doc_path VARCHAR(300) NULL,
            proof_payment_path VARCHAR(300) NULL,
            status VARCHAR(40) NOT NULL DEFAULT 'For Approval',
            reimbursement_status VARCHAR(40) NOT NULL DEFAULT 'N/A',
            reimbursed_billing_advance_id INT NULL,
            requested_by INT NOT NULL,
            requested_by_name VARCHAR(150) NOT NULL,
            requested_dept VARCHAR(100) NULL,
            approved_by INT NULL,
            approved_by_name VARCHAR(150) NULL,
            approval_remarks TEXT NULL,
            approved_at DATETIME NULL,
            paid_by INT NULL,
            paid_by_name VARCHAR(150) NULL,
            paid_at DATETIME NULL,
            liquidated_at DATETIME NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_ap_cat (category),
            INDEX idx_ap_status (status),
            INDEX idx_ap_client (client_id),
            INDEX idx_ap_due (due_date)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // Recurring Internal Cash Obligations (7/15/30-Day Cash Requirement Forecasting)
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS ap_recurring_obligations (
            id INT AUTO_INCREMENT PRIMARY KEY,
            title VARCHAR(180) NOT NULL,
            classification VARCHAR(80) NOT NULL DEFAULT 'Utilities',
            payee VARCHAR(180) NOT NULL,
            amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            frequency VARCHAR(30) NOT NULL DEFAULT 'Monthly',
            due_day_of_month TINYINT NOT NULL DEFAULT 15,
            next_due_date DATE NULL,
            payment_method VARCHAR(50) NOT NULL DEFAULT 'Bank Transfer',
            is_loan_principal TINYINT(1) NOT NULL DEFAULT 0,
            is_payroll_linked TINYINT(1) NOT NULL DEFAULT 0,
            status VARCHAR(20) NOT NULL DEFAULT 'Active',
            notes TEXT NULL,
            created_by INT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_ap_rec_next (next_due_date, status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // Billing Adjustments (Credit Memo / Debit Memo requested by Billing, approved by Owners/Admin)
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS billing_adjustments (
            id INT AUTO_INCREMENT PRIMARY KEY,
            billing_id INT NOT NULL,
            engagement_id INT NOT NULL,
            client_id INT NOT NULL,
            adjustment_type VARCHAR(30) NOT NULL DEFAULT 'Credit Memo',
            amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            reason TEXT NOT NULL,
            status VARCHAR(30) NOT NULL DEFAULT 'Pending',
            requested_by INT NOT NULL,
            requested_by_name VARCHAR(150) NOT NULL,
            decided_by INT NULL,
            decided_by_name VARCHAR(150) NULL,
            decision_remarks TEXT NULL,
            decided_at DATETIME NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_ba_billing (billing_id),
            INDEX idx_ba_status (status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // Collection Follow-ups & Promise to Pay (PTP) Log
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS collection_followups (
            id INT AUTO_INCREMENT PRIMARY KEY,
            billing_id INT NOT NULL,
            engagement_id INT NOT NULL,
            client_id INT NOT NULL,
            followup_type VARCHAR(40) NOT NULL DEFAULT 'Promise to Pay',
            contact_person VARCHAR(150) NULL,
            ptp_date DATE NULL,
            ptp_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            status VARCHAR(30) NOT NULL DEFAULT 'Open',
            notes TEXT NULL,
            next_followup_date DATE NULL,
            created_by INT NOT NULL,
            created_by_name VARCHAR(150) NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_cf_billing (billing_id),
            INDEX idx_cf_client (client_id),
            INDEX idx_cf_status (status),
            INDEX idx_cf_ptp (ptp_date)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // Client System Subscriptions (Client Portfolio 360° Tab)
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS client_subscriptions (
            id INT AUTO_INCREMENT PRIMARY KEY,
            client_id INT NOT NULL,
            product_name VARCHAR(80) NOT NULL,
            plan_name VARCHAR(100) NULL,
            billing_frequency VARCHAR(30) NOT NULL DEFAULT 'Monthly',
            recurring_fee DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            status VARCHAR(30) NOT NULL DEFAULT 'Active',
            start_date DATE NULL,
            next_renewal_date DATE NULL,
            notes TEXT NULL,
            created_by INT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_cs_client (client_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // Safe auto-migration for Individual Client Dashboard Profile fields
    try {
        $cCols = $pdo->query("SHOW COLUMNS FROM ops_clients")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('trade_name', $cCols, true)) {
            $pdo->exec("ALTER TABLE ops_clients ADD COLUMN trade_name VARCHAR(200) NULL AFTER name");
        }
        if (!in_array('vat_status', $cCols, true)) {
            $pdo->exec("ALTER TABLE ops_clients ADD COLUMN vat_status VARCHAR(60) NOT NULL DEFAULT 'VAT Registered' AFTER business_type");
        }
        if (!in_array('date_acquired', $cCols, true)) {
            $pdo->exec("ALTER TABLE ops_clients ADD COLUMN date_acquired DATE NULL AFTER status");
        }
    } catch (Throwable $e) {}

    ops_seed_initial_data($pdo);
}

function ops_is_owner(array $user): bool {
    $email = strtolower(trim((string)($user['email'] ?? '')));
    $name  = strtolower(trim((string)($user['full_name'] ?? '')));
    if (strpos($email, 'kenneth') !== false || strpos($name, 'kenneth') !== false) return true;
    if (strpos($email, 'monica.castillo') !== false || strpos($email, 'mncandres') !== false || strpos($name, 'monica andres') !== false) return true;
    // Allow QA Test Admin on localhost/staging mirror for testing
    if ($email === 'test.admin@kmcastillo.com') return true;
    return false;
}

function ops_log(PDO $pdo, array $user, string $action, string $summary, ?int $clientId = null, ?int $engagementId = null): void {
    try {
        $st = $pdo->prepare('INSERT INTO ops_audit_log (client_id, engagement_id, user_id, user_name, user_dept, action, summary) VALUES (?, ?, ?, ?, ?, ?, ?)');
        $st->execute([
            $clientId,
            $engagementId,
            (int)$user['id'],
            (string)($user['full_name'] ?? $user['email'] ?? 'System'),
            (string)($user['department'] ?? ''),
            $action,
            $summary,
        ]);
    } catch (Throwable $e) {}
}

function ops_notify(PDO $pdo, array $userIds, string $title, string $message, string $targetTab = 'view-dashboard'): void {
    $ids = array_values(array_unique(array_filter(array_map('intval', $userIds), fn($id) => $id > 0)));
    if (empty($ids)) return;
    $st = $pdo->prepare('INSERT INTO ops_notifications (user_id, title, message, target_tab) VALUES (?, ?, ?, ?)');
    foreach ($ids as $uid) {
        try {
            $st->execute([$uid, $title, $message, $targetTab]);
        } catch (Throwable $e) {}
    }
}

function ops_get_approver_ids(PDO $pdo): array {
    $rows = $pdo->query("
        SELECT DISTINCT u.id
        FROM users u
        LEFT JOIN ops_user_permissions p ON p.user_id = u.id
        WHERE u.is_active = 1 AND (u.role IN ('admin','hr') OR p.can_approve = 1)
    ")->fetchAll(PDO::FETCH_COLUMN);
    return array_map('intval', $rows ?: []);
}

function ops_seed_initial_data(PDO $pdo): void {
    // Respect production fresh-start cleanup flag so dummy clients/engagements never re-seed
    try {
        $flagStmt = $pdo->prepare("SELECT payload FROM kmc_state_store WHERE store_key = 'ops_disable_auto_seed' LIMIT 1");
        $flagStmt->execute();
        $flagVal = $flagStmt->fetchColumn();
        if (is_string($flagVal) && $flagVal !== '') {
            return;
        }
    } catch (Throwable $e) {}

    // 1. Sync clients from existing HRIS `enterprise_clients` if ops_clients is empty
    $cnt = (int)$pdo->query('SELECT COUNT(*) FROM ops_clients')->fetchColumn();
    if ($cnt === 0) {
        try {
            $ecRows = $pdo->query('SELECT * FROM enterprise_clients ORDER BY id ASC')->fetchAll(PDO::FETCH_ASSOC);
            if (!empty($ecRows)) {
                $ins = $pdo->prepare("
                    INSERT IGNORE INTO ops_clients
                    (client_code, name, tin, rdo_code, business_type, contact_person, billing_terms, retainer_amount, status, notes)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ");
                foreach ($ecRows as $i => $ec) {
                    $code = (string)($ec['client_code'] ?: ('KMC-CL-' . str_pad((string)($i + 1), 3, '0', STR_PAD_LEFT)));
                    $tier = (string)($ec['tier'] ?? 'Enterprise');
                    $fee = $tier === 'Enterprise' ? 25000.00 : 12000.00;
                    $ins->execute([
                        $code,
                        (string)$ec['name'],
                        sprintf('00%d-412-%03d-000', ($i % 9) + 1, 100 + $i * 7),
                        'RDO ' . (38 + ($i % 15)),
                        $tier === 'Enterprise' ? 'Corporation' : 'Sole Proprietorship',
                        'Authorized Representative',
                        'Monthly Retainer',
                        $fee,
                        ($ec['status'] ?? 'Healthy') === 'Healthy' ? 'Active' : 'Needs Review',
                        (string)($ec['notes'] ?: ('Synced from KMC Enterprise Portfolio (' . ($ec['module'] ?? 'Full Accounting') . ')')),
                    ]);
                }
            }
        } catch (Throwable $e) {}
    }

    // 2. Seed realistic sample engagements across the 12-Step Process Flow if empty
    $engCnt = (int)$pdo->query('SELECT COUNT(*) FROM ops_engagements')->fetchColumn();
    if ($engCnt === 0) {
        $clients = $pdo->query('SELECT id, name FROM ops_clients ORDER BY id ASC LIMIT 8')->fetchAll(PDO::FETCH_ASSOC);
        $hrisUsers = $pdo->query("SELECT u.id, COALESCE(e.full_name, u.email) AS name, COALESCE(e.position, '') AS pos, u.role FROM users u LEFT JOIN employees e ON e.user_id = u.id WHERE u.is_active = 1 ORDER BY u.id ASC")->fetchAll(PDO::FETCH_ASSOC);
        $adminId = (int)($hrisUsers[0]['id'] ?? 1);
        $tlId = $adminId;
        $staffId = $adminId;
        foreach ($hrisUsers as $hu) {
            if (stripos((string)$hu['pos'], 'team leader') !== false) $tlId = (int)$hu['id'];
            if ((string)$hu['role'] === 'employee' && stripos((string)$hu['pos'], 'team leader') === false) $staffId = (int)$hu['id'];
        }

        if (!empty($clients)) {
            $samples = [
                ['KMC-OPS-2026-001', $clients[0]['id'], 'FY 2026 Annual Financial Statement (AFS) Audit', 'Audit', 'Special Project', 9, 'URGENT', 85000, 50, 42500, 0, '50% DP Paid', $staffId, $tlId, date('Y-m-d', strtotime('+5 days')), 'FY 2026'],
                ['KMC-OPS-2026-002', $clients[min(1, count($clients)-1)]['id'], 'BIR LOA eLA Handling & Tax Assessment Defense', 'Tax Department', 'Special Project', 6, 'URGENT', 120000, 50, 0, 0, 'SOA Sent', $staffId, $tlId, date('Y-m-d', strtotime('+10 days')), 'TY 2025 LOA'],
                ['KMC-OPS-2026-003', $clients[min(2, count($clients)-1)]['id'], 'Monthly Bookkeeping & BIR Compliance (QBO + 2550Q/1601C)', 'Monthly', 'Monthly Retainer', 10, 'TO PASS', 25000, 0, 25000, 0, 'Fully Paid', $staffId, $tlId, date('Y-m-d', strtotime('+3 days')), date('F Y')],
                ['KMC-OPS-2026-004', $clients[min(3, count($clients)-1)]['id'], 'SEC General Information Sheet (GIS) & Amendment Filing', 'Tax Department', 'Special Project', 8, 'NORMAL', 35000, 50, 17500, 0, '50% DP Paid', $staffId, $tlId, date('Y-m-d', strtotime('+12 days')), '2026 SEC'],
                ['KMC-OPS-2026-005', $clients[min(4, count($clients)-1)]['id'], 'Full-Scope Monthly Tax & Payroll Retainer', 'Monthly', 'Monthly Retainer', 11, 'NORMAL', 30000, 0, 30000, 0, 'Fully Paid', $staffId, $tlId, date('Y-m-d', strtotime('+2 days')), date('F Y')],
                ['KMC-OPS-2026-006', $clients[min(5, count($clients)-1)]['id'], 'Special Audit & Internal Control Review Proposal', 'Audit', 'Special Project', 3, 'PARK', 95000, 50, 0, 0, 'Unbilled', $staffId, $tlId, date('Y-m-d', strtotime('+18 days')), 'Q4 2026'],
            ];
            $insE = $pdo->prepare("
                INSERT IGNORE INTO ops_engagements
                (ref_no, client_id, title, service_line, engagement_type, stage_no, priority_tag, contract_fee, dp_required_pct, dp_paid_amount, dp_waived, billing_status, assigned_user_id, qa_reviewer_user_id, due_date, period_label, scope_notes, created_by)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Standard K.M. Castillo Tax & Accounting engagement scope.', ?)
            ");
            $insB = $pdo->prepare("
                INSERT IGNORE INTO ops_billing_ledger
                (soa_no, engagement_id, client_id, service_line, description, total_fee, dp_required, amount_paid, payment_status, due_date, routed_to_ops, created_by)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $insT = $pdo->prepare("
                INSERT INTO ops_tasks (engagement_id, client_id, title, department, priority_tag, status, assigned_user_id, due_date, created_by)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");

            foreach ($samples as $idx => $s) {
                $insE->execute([$s[0], $s[1], $s[2], $s[3], $s[4], $s[5], $s[6], $s[7], $s[8], $s[9], $s[10], $s[11], $s[12], $s[13], $s[14], $s[15], $adminId]);
                $eid = (int)$pdo->lastInsertId();
                if ($eid > 0 && $s[5] >= 6) {
                    $dpReq = $s[4] === 'Special Project' ? round($s[7] * ($s[8] / 100), 2) : 0.00;
                    $insB->execute([
                        'SOA-2026-' . str_pad((string)($idx + 1), 3, '0', STR_PAD_LEFT),
                        $eid,
                        $s[1],
                        $s[3],
                        $s[2],
                        $s[7],
                        $dpReq,
                        $s[9],
                        $s[11],
                        $s[14],
                        $s[5] >= 8 ? 1 : 0,
                        $adminId,
                    ]);
                }
                if ($eid > 0) {
                    $insT->execute([$eid, $s[1], 'Onboarding: Verify Google Drive Folder & Client GC Setup', $s[3], 'NORMAL', $s[5] >= 9 ? 'Completed' : 'Pending', $s[12], $s[14], $adminId]);
                    $insT->execute([$eid, $s[1], 'Operations Execution: Prepare Working Papers & Schedules', $s[3], $s[6], $s[5] >= 10 ? 'Completed' : 'In Progress', $s[12], $s[14], $adminId]);
                    $insT->execute([$eid, $s[1], 'Quality Review: Team Leader Accuracy & Compliance Sign-Off', $s[3], $s[5] === 10 ? 'TO PASS' : 'NORMAL', $s[5] >= 11 ? 'Completed' : 'Pending', $s[13], $s[14], $adminId]);
                }
            }

            // Seed 2 realistic pending approvals in One Approval Center
            $engs = $pdo->query('SELECT id, client_id, title, service_line, contract_fee FROM ops_engagements ORDER BY id ASC LIMIT 3')->fetchAll(PDO::FETCH_ASSOC);
            if (!empty($engs)) {
                $insA = $pdo->prepare("
                    INSERT INTO ops_approvals (engagement_id, client_id, approval_type, department, title, details, amount, status, requested_by, requested_by_name)
                    VALUES (?, ?, ?, ?, ?, ?, ?, 'Pending', ?, ?)
                ");
                if (isset($engs[1])) {
                    $insA->execute([
                        $engs[1]['id'], $engs[1]['client_id'], '50% DP Waiver', 'Billing',
                        'Request to Proceed Without 50% DP — ' . $engs[1]['title'],
                        'Urgent BIR LOA deadline within 10 days; client committed to wire 50% DP by Friday. Requesting Owner/Manager authorization per KMC Key Control #2.',
                        $engs[1]['contract_fee'], $staffId, 'Operations Team',
                    ]);
                }
                if (isset($engs[2])) {
                    $insA->execute([
                        $engs[2]['id'], $engs[2]['client_id'], 'Quality Review Sign-Off', 'Monthly',
                        'Step 10 Quality Review — ' . $engs[2]['title'],
                        'QBO books reconciled, BIR 2550Q & 1601C schedules attached for Team Leader final accuracy check prior to BIR eFPS filing.',
                        $engs[2]['contract_fee'], $staffId, 'Accounting Associate',
                    ]);
                }
            }

            // Seed initial audit log entries
            $pdo->prepare("INSERT INTO ops_audit_log (client_id, engagement_id, user_id, user_name, user_dept, action, summary) VALUES (?, ?, ?, 'KMC System', 'Executive', 'System Bootstrap', 'Initialized KMC Operations 12-Step Accounting Workflow synced with HRIS.')")
                ->execute([$clients[0]['id'], $engs[0]['id'] ?? null, $adminId]);
        }
    }
}


function ops_map_nature_to_service(string $nature): string {
    $n = strtolower(trim($nature));
    if (strpos($n, 'audit') !== false) return 'Audit';
    if (strpos($n, 'tax') !== false || strpos($n, 'loa') !== false || strpos($n, 'sec') !== false || strpos($n, 'registr') !== false) {
        return 'Tax Department';
    }
    return 'Monthly';
}

function ops_create_service_tasks(PDO $pdo, int $engId, int $clientId, string $serviceLine, ?int $assigneeId, ?int $qaId, ?string $dueDate, int $actorId): int {
    $chk = $pdo->prepare('SELECT COUNT(*) FROM ops_tasks WHERE engagement_id = ?');
    $chk->execute([$engId]);
    if ((int)$chk->fetchColumn() > 0) {
        return 0; // Already has workflow tasks
    }

    // Read Client Name & Availed Service Details so tasks are tailored to the exact client & service!
    $stInfo = $pdo->prepare('SELECT e.title, e.scope_notes, e.period_label, c.name AS client_name FROM ops_engagements e JOIN ops_clients c ON c.id = e.client_id WHERE e.id = ? LIMIT 1');
    $stInfo->execute([$engId]);
    $info = $stInfo->fetch(PDO::FETCH_ASSOC) ?: [];
    $cName = trim((string)($info['client_name'] ?? 'Client'));
    $hay   = strtolower(trim((string)($info['title'] ?? '') . ' ' . (string)($info['scope_notes'] ?? '')));
    $per   = trim((string)($info['period_label'] ?? ''));
    $perTag = $per !== '' ? " ({$per})" : '';

    if ($serviceLine === 'Audit') {
        $templates = [
            ["[{$cName}] Onboarding: Client Drive Folder, GC & Trial Balance Request{$perTag}", 'Audit', 'NORMAL', $assigneeId],
            ["[{$cName}] Audit Working Papers: Lead Schedules, Testing & Adjusting Entries", 'Audit', 'URGENT', $assigneeId],
            ["[{$cName}] Financial Statements: Draft Audited FS (AFS) & Notes to FS", 'Audit', 'NORMAL', $assigneeId],
            ["[{$cName}] Quality Review: Team Leader / Partner AFS Sign-Off", 'Audit', 'TO PASS', $qaId ?: $assigneeId],
            ["[{$cName}] Filing & Archive: Submit AFS to SEC/BIR & Store in Permanent Vault", 'Archiving', 'NORMAL', $assigneeId],
        ];
    } elseif ($serviceLine === 'Tax Department') {
        if (strpos($hay, 'loa') !== false || strpos($hay, 'assessment') !== false || strpos($hay, 'ela') !== false) {
            $templates = [
                ["[{$cName}] LOA Onboarding: Secure BIR eLA/LOA, COR, Books & Client GC", 'Tax Department', 'URGENT', $assigneeId],
                ["[{$cName}] LOA Reconciliation: Audit Findings Schedule & Supporting Vouchers", 'Tax Department', 'URGENT', $assigneeId],
                ["[{$cName}] Tax Protest / Reply: Draft Position Paper & BIR Reconciliation", 'Tax Department', 'TO PASS', $assigneeId],
                ["[{$cName}] Quality Review: Team Leader Tax Defense Sign-Off", 'Tax Department', 'TO PASS', $qaId ?: $assigneeId],
                ["[{$cName}] BIR Submission & Archive: File Response & Save Stamped Copy", 'Archiving', 'NORMAL', $assigneeId],
            ];
        } elseif (strpos($hay, 'sec') !== false || strpos($hay, 'gis') !== false || strpos($hay, 'amend') !== false) {
            $templates = [
                ["[{$cName}] SEC Onboarding: Collect Articles, Corporate Info & Signatories", 'Tax Department', 'NORMAL', $assigneeId],
                ["[{$cName}] SEC Drafting: Prepare GIS / Corporate Amendment Documents", 'Tax Department', 'NORMAL', $assigneeId],
                ["[{$cName}] Quality Review: Team Leader Corporate Compliance Check", 'Tax Department', 'TO PASS', $qaId ?: $assigneeId],
                ["[{$cName}] SEC Filing & Archive: Upload via eFAST & Save Stamped Copy", 'Archiving', 'NORMAL', $assigneeId],
            ];
        } elseif (strpos($hay, 'registr') !== false || strpos($hay, 'permit') !== false || strpos($hay, 'bir 2303') !== false) {
            $templates = [
                ["[{$cName}] Registration Onboarding: Secure IDs, Lease, DTI/SEC & Client GC", 'Tax Department', 'NORMAL', $assigneeId],
                ["[{$cName}] Agency Processing: Prepare BIR 2303 / Mayor's Permit / LGU Docs", 'Tax Department', 'URGENT', $assigneeId],
                ["[{$cName}] Quality Review: Verify Tax Types, Books & ATP Accuracy", 'Tax Department', 'TO PASS', $qaId ?: $assigneeId],
                ["[{$cName}] Release & Archive: Deliver COR/Permits to Client & Archive Copies", 'Archiving', 'NORMAL', $assigneeId],
            ];
        } else {
            $templates = [
                ["[{$cName}] Tax Onboarding: Secure COR, Prior Returns & Client GC{$perTag}", 'Tax Department', 'NORMAL', $assigneeId],
                ["[{$cName}] Tax Computation: Reconcile Schedules & Supporting Vouchers", 'Tax Department', 'URGENT', $assigneeId],
                ["[{$cName}] Quality Review: Team Leader Tax Compliance Sign-Off", 'Tax Department', 'TO PASS', $qaId ?: $assigneeId],
                ["[{$cName}] BIR/SEC Filing & Archive: Submit Returns & Save Client Copy", 'Archiving', 'NORMAL', $assigneeId],
            ];
        }
    } else {
        $templates = [
            ["[{$cName}] Monthly Onboarding: Connect QBO Books, Drive & Cutoff Schedule{$perTag}", 'Monthly', 'NORMAL', $assigneeId],
            ["[{$cName}] Bookkeeping: Record Receipts/Disbursements & Bank Recon (QBO)", 'Monthly', 'NORMAL', $assigneeId],
            ["[{$cName}] Monthly Tax Prep: Prepare BIR Returns (2550Q, 1601C, 0619E)", 'Monthly', 'TO PASS', $assigneeId],
            ["[{$cName}] Quality Review: Team Leader FS & Tax Working Paper Sign-Off", 'Monthly', 'TO PASS', $qaId ?: $assigneeId],
            ["[{$cName}] eFPS Filing & Archive: Submit Returns, Send Client Copy & Archive", 'Archiving', 'NORMAL', $assigneeId],
        ];
    }

    $ins = $pdo->prepare("
        INSERT INTO ops_tasks (engagement_id, client_id, title, department, priority_tag, status, assigned_user_id, due_date, created_by)
        VALUES (?, ?, ?, ?, ?, 'Pending', ?, ?, ?)
    ");
    foreach ($templates as $t) {
        $ins->execute([$engId, $clientId, $t[0], $t[1], $t[2], $t[3], $dueDate, $actorId]);
    }
    return count($templates);
}

function ops_ensure_billing_record(PDO $pdo, array $eng, int $actorId): ?int {
    $eid = (int)$eng['id'];
    $chk = $pdo->prepare('SELECT id FROM ops_billing_ledger WHERE engagement_id = ? LIMIT 1');
    $chk->execute([$eid]);
    $existingId = (int)$chk->fetchColumn();
    if ($existingId > 0) return $existingId;

    $soaNo = 'SOA-' . date('Y') . '-' . str_pad((string)$eid, 4, '0', STR_PAD_LEFT);
    $isSpecial = ($eng['engagement_type'] ?? '') === 'Special Project';
    $fee = (float)($eng['contract_fee'] ?? 0);
    $dpReq = $isSpecial ? round($fee * 0.5, 2) : 0.00;
    $paid = (float)($eng['dp_paid_amount'] ?? 0);
    $pStatus = ($paid >= $fee && $fee > 0) ? 'Fully Paid' : (($dpReq > 0 && $paid >= $dpReq) ? '50% DP Paid' : 'Queued for Billing');

    $pdo->prepare("
        INSERT IGNORE INTO ops_billing_ledger
        (soa_no, engagement_id, client_id, service_line, description, total_fee, dp_required, amount_paid, payment_status, due_date, routed_to_ops, created_by)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ")->execute([
        substr($soaNo, 0, 40),
        $eid,
        (int)$eng['client_id'],
        substr((string)($eng['service_line'] ?: 'Monthly'), 0, 60),
        substr((string)($eng['title'] ?? 'Accounting Service'), 0, 235),
        $fee,
        $dpReq,
        $paid,
        substr($pStatus, 0, 40),
        date('Y-m-d', strtotime('+7 days')),
        (int)($eng['stage_no'] ?? 6) >= 8 ? 1 : 0,
        $actorId,
    ]);
    $pdo->prepare('UPDATE ops_engagements SET billing_status = ?, stage_no = GREATEST(stage_no, 6) WHERE id = ?')->execute([$pStatus, $eid]);
    return (int)$pdo->lastInsertId();
}

function ops_get_hris_staff(PDO $pdo): array {
    try {
        return $pdo->query("
            SELECT u.id, u.email, u.role,
                   COALESCE(e.full_name, u.email) AS full_name,
                   COALESCE(e.department, 'Operations') AS department,
                   COALESCE(e.position, u.role) AS position
            FROM users u
            LEFT JOIN employees e ON e.user_id = u.id
            WHERE u.is_active = 1
            ORDER BY full_name ASC
        ")->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
        return [];
    }
}

function ops_assign_ticket_no(PDO $pdo, int $engId, string $serviceLine): string {
    $stEx = $pdo->prepare('SELECT ops_ticket_no FROM ops_engagements WHERE id = ? LIMIT 1');
    $stEx->execute([$engId]);
    $existing = trim((string)$stEx->fetchColumn());
    if ($existing !== '') {
        return $existing;
    }
    $prefix = $serviceLine === 'Audit' ? 'OPS-AUD' : ($serviceLine === 'Tax Department' ? 'OPS-TAX' : 'OPS-MON');
    $yr = date('Y');
    $like = "{$prefix}-{$yr}-%";
    $stCnt = $pdo->prepare('SELECT COUNT(*) FROM ops_engagements WHERE ops_ticket_no LIKE ?');
    $stCnt->execute([$like]);
    $seq = (int)$stCnt->fetchColumn() + 1;
    $ticketNo = sprintf('%s-%s-%03d', $prefix, $yr, $seq);
    // Guarantee uniqueness
    $stChk = $pdo->prepare('SELECT COUNT(*) FROM ops_engagements WHERE ops_ticket_no = ?');
    while (true) {
        $stChk->execute([$ticketNo]);
        if ((int)$stChk->fetchColumn() === 0) break;
        $seq++;
        $ticketNo = sprintf('%s-%s-%03d', $prefix, $yr, $seq);
    }
    $pdo->prepare('UPDATE ops_engagements SET ops_ticket_no = ? WHERE id = ?')->execute([$ticketNo, $engId]);
    return $ticketNo;
}

function ops_dispatch_to_service_delivery(PDO $pdo, int $engId, string $serviceLine, array $actor, ?int $assigneeId = null, ?int $qaId = null): int {
    $st = $pdo->prepare('SELECT * FROM ops_engagements WHERE id = ? LIMIT 1');
    $st->execute([$engId]);
    $eng = $st->fetch(PDO::FETCH_ASSOC);
    if (!$eng) return 0;

    $finalAssignee = $assigneeId ?: ($eng['assigned_user_id'] ? (int)$eng['assigned_user_id'] : null);
    $finalQa = $qaId ?: ($eng['qa_reviewer_user_id'] ? (int)$eng['qa_reviewer_user_id'] : null);

    $pdo->prepare('UPDATE ops_billing_ledger SET service_line = ?, routed_to_ops = 1 WHERE engagement_id = ?')
        ->execute([$serviceLine, $engId]);
    $pdo->prepare('UPDATE ops_engagements SET service_line = ?, stage_no = GREATEST(stage_no, 8), assigned_user_id = COALESCE(?, assigned_user_id), qa_reviewer_user_id = COALESCE(?, qa_reviewer_user_id) WHERE id = ?')
        ->execute([$serviceLine, $finalAssignee, $finalQa, $engId]);
    $syncTl = $finalQa ?: ($finalAssignee ?: ((int)($actor['id'] ?? 0) ?: null));
    if ($syncTl) {
        $pdo->prepare('UPDATE ops_clients SET assigned_tl_user_id = ? WHERE id = ?')
            ->execute([$syncTl, (int)$eng['client_id']]);
    }
    $ticketNo = ops_assign_ticket_no($pdo, $engId, $serviceLine);

    $createdTasks = ops_create_service_tasks(
        $pdo,
        $engId,
        (int)$eng['client_id'],
        $serviceLine,
        $finalAssignee,
        $finalQa,
        $eng['due_date'] ?: date('Y-m-d', strtotime('+14 days')),
        (int)$actor['id']
    );

    $tabKey = $serviceLine === 'Audit' ? 'view-audit' : ($serviceLine === 'Tax Department' ? 'view-tax' : 'view-monthly');
    $notifyIds = array_values(array_unique(array_filter([$finalAssignee, $finalQa])));
    if (!empty($notifyIds)) {
        ops_notify(
            $pdo,
            $notifyIds,
            "New Ops Ticket {$ticketNo} ({$serviceLine})",
            "Billing cleared '{$eng['title']}' (Ref: {$eng['ref_no']}). Issued Ops Ticket {$ticketNo} under {$serviceLine}" . ($createdTasks > 0 ? " with {$createdTasks} deliverables created." : '.'),
            $tabKey
        );
    }
    ops_log(
        $pdo,
        $actor,
        'Auto-Route to Delivery',
        "Issued Ops Ticket {$ticketNo} for {$eng['ref_no']} ({$eng['title']}) -> {$serviceLine} (Client Onboarding)" . ($createdTasks > 0 ? " & generated {$createdTasks} department tasks." : '.'),
        (int)$eng['client_id'],
        $engId
    );
    return $createdTasks;
}

/**
 * Live Sync from Marketing Portal (`shared/marketing_module_store.json`) and Billing/Ecosystem Store (`shared/ecosystem_state.json`).
 * - Syncs Marketing clients & latest Engaged/Active proposals into `ops_engagements` (keyed by ref_no)
 * - Automatically sends Engaged Marketing proposals into Billing & SOA
 * - Syncs Billing SOAs from `shared/ecosystem_state.json`
 */
function ops_sync_external_portals(PDO $pdo, array $actor): array {
    $stats = ['clients_synced' => 0, 'engagements_synced' => 0, 'billing_created' => 0];
    $mktFile = __DIR__ . '/../shared/marketing_module_store.json';
    if (!is_file($mktFile)) return $stats;

    $raw = @file_get_contents($mktFile);
    $mkt = json_decode((string)$raw, true);
    if (!is_array($mkt)) return $stats;

    // Cache existing clients by lowercase name
    $clientMap = [];
    foreach ($pdo->query('SELECT id, name FROM ops_clients')->fetchAll(PDO::FETCH_ASSOC) as $c) {
        $clientMap[strtolower(trim((string)$c['name']))] = (int)$c['id'];
    }

    // 1. Sync Marketing Clients
    $insClient = $pdo->prepare("
        INSERT IGNORE INTO ops_clients
        (client_code, name, tin, rdo_code, business_type, contact_person, contact_email, contact_phone, address, billing_terms, status, notes, created_by)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Active', 'Synced from Marketing Portal', ?)
    ");
    foreach (($mkt['clients'] ?? []) as $mc) {
        $cName = trim((string)($mc['company_name'] ?? ''));
        if ($cName === '') continue;
        $key = strtolower($cName);
        if (!isset($clientMap[$key])) {
            try {
                $cleanMktId = preg_replace('/[^A-Za-z0-9]/', '', (string)($mc['id'] ?? ''));
                $code = 'MKT-' . strtoupper(substr($cleanMktId ?: bin2hex(random_bytes(4)), 0, 32));
                $insClient->execute([
                    substr($code, 0, 40),
                    substr($cName, 0, 195),
                    substr((string)($mc['tin'] ?? ''), 0, 48),
                    substr((string)($mc['rdo'] ?? ''), 0, 28),
                    substr((string)(!empty($mc['business_type']) ? $mc['business_type'] : 'Domestic Corporation'), 0, 75),
                    substr((string)($mc['contact_person'] ?? ''), 0, 145),
                    substr((string)($mc['email'] ?? ''), 0, 145),
                    substr((string)($mc['phone'] ?? ''), 0, 58),
                    substr((string)($mc['address'] ?? ''), 0, 295),
                    substr((string)(!empty($mc['contract_type']) ? $mc['contract_type'] : 'Monthly Retainer'), 0, 75),
                    (int)$actor['id'],
                ]);
                $cid = (int)$pdo->lastInsertId();
                if ($cid > 0) {
                    $clientMap[$key] = $cid;
                    $stats['clients_synced']++;
                    if (!empty($mc['vat_status'])) {
                        $pdo->prepare("UPDATE ops_clients SET vat_status = ? WHERE id = ?")->execute([substr((string)$mc['vat_status'], 0, 58), $cid]);
                    }
                }
            } catch (Throwable $e) {}
        }
    }

    // 2. Sync Engaged + Active (Sent / Approved / For Follow-up) Marketing Proposals
    $proposals = is_array($mkt['proposals'] ?? null) ? array_reverse($mkt['proposals']) : [];
    $engagedBatch = [];
    $pipelineBatch = [];
    foreach ($proposals as $pr) {
        $st = strtolower(trim((string)($pr['status'] ?? '')));
        if ($st === 'engaged' && count($engagedBatch) < 150) {
            $engagedBatch[] = $pr;
        } elseif (in_array($st, ['approved', 'sent', 'for follow-up', 'for approval'], true) && count($pipelineBatch) < 20) {
            $pipelineBatch[] = $pr;
        }
        if (count($engagedBatch) >= 150 && count($pipelineBatch) >= 20) break;
    }

    $existingRefs = [];
    foreach ($pdo->query('SELECT id, ref_no, stage_no FROM ops_engagements')->fetchAll(PDO::FETCH_ASSOC) as $er) {
        $existingRefs[(string)$er['ref_no']] = $er;
    }

    $insEng = $pdo->prepare("
        INSERT IGNORE INTO ops_engagements
        (ref_no, client_id, title, service_line, engagement_type, is_recurring, billing_frequency, billing_day_of_month, due_day_of_month, next_billing_date, recurring_status, stage_no, priority_tag, contract_fee, dp_required_pct, billing_status, due_date, period_label, scope_notes, created_by)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Active', ?, 'NORMAL', ?, ?, ?, ?, ?, ?, ?)
    ");

    foreach (array_merge($engagedBatch, $pipelineBatch) as $pr) {
        $refNo = trim((string)($pr['ref_no'] ?? ''));
        $cName = trim((string)($pr['client_name'] ?? ''));
        if ($refNo === '' || $cName === '') continue;

        $key = strtolower($cName);
        if (!isset($clientMap[$key])) {
            $code = 'MKT-' . strtoupper(substr(md5($cName), 0, 6));
            $insClient->execute([$code, $cName, '', '', 'Corporation', '', (string)($pr['client_email'] ?? ''), '', '', 'Monthly Retainer', (int)$actor['id']]);
            $cid = (int)$pdo->lastInsertId();
            if ($cid > 0) {
                $clientMap[$key] = $cid;
                $stats['clients_synced']++;
            } else {
                $stFind = $pdo->prepare('SELECT id FROM ops_clients WHERE name = ? LIMIT 1');
                $stFind->execute([$cName]);
                $clientMap[$key] = (int)$stFind->fetchColumn();
            }
        }
        $cid = $clientMap[$key] ?? 0;
        if ($cid <= 0) continue;

        // Backfill missing client profile email from Marketing proposal if available
        $propEmail = trim((string)($pr['client_email'] ?? ''));
        if ($propEmail !== '' && filter_var($propEmail, FILTER_VALIDATE_EMAIL)) {
            $pdo->prepare("UPDATE ops_clients SET contact_email = ? WHERE id = ? AND (contact_email IS NULL OR contact_email = '')")->execute([$propEmail, $cid]);
        }

        $pStatus = strtolower(trim((string)($pr['status'] ?? '')));
        $serviceLine = ops_map_nature_to_service((string)($pr['nature'] ?? 'Monthly'));
        $isSpecial = ($serviceLine === 'Audit' || $serviceLine === 'Tax Department' || stripos((string)($pr['contract_type'] ?? ''), 'one') !== false);
        $engType = $isSpecial ? 'Special Project' : 'Monthly Retainer';
        $fee = (float)($pr['final_pf'] ?? $pr['standard_pf'] ?? 0);
        $title = trim((string)($pr['scope_summary'] ?? '')) ?: ($serviceLine . ' Engagement — ' . $cName);
        if (strlen($title) > 200) $title = substr($title, 0, 197) . '...';

        // Idempotent helper: sync Proposal Client Advances (100% Full Payment) into billing_advances & ops_billing_ledger
        $syncPropAdvs = static function (int $eid, int $cid, string $refNo, array $pr) use ($pdo, $actor): void {
            $propAdvs = is_array($pr['advances'] ?? null) ? $pr['advances'] : [];
            if (empty($propAdvs) || $eid <= 0) return;
            try {
                $stB = $pdo->prepare('SELECT id FROM ops_billing_ledger WHERE engagement_id = ? ORDER BY id ASC LIMIT 1');
                $stB->execute([$eid]);
                $bid = (int)($stB->fetchColumn() ?: 0);
                if ($bid <= 0) return;

                $stChk = $pdo->prepare('SELECT COUNT(*) FROM billing_advances WHERE billing_id = ? AND receipt_ref = ?');
                $stChk->execute([$bid, $refNo]);
                if ((int)$stChk->fetchColumn() > 0) return;

                $insAdv = $pdo->prepare("
                    INSERT INTO billing_advances (billing_id, engagement_id, client_id, category, description, amount, receipt_ref, status, added_by, added_by_name)
                    VALUES (?, ?, ?, ?, ?, ?, ?, 'Validated', ?, ?)
                ");
                $addedAny = false;
                foreach ($propAdvs as $pa) {
                    $paAmt = max(0, round((float)($pa['amount'] ?? 0), 2));
                    if ($paAmt <= 0) continue;
                    $paCat  = trim((string)($pa['category'] ?? 'Client Advance')) ?: 'Client Advance';
                    $paDesc = trim((string)($pa['description'] ?? $paCat)) ?: $paCat;
                    $insAdv->execute([$bid, $eid, $cid, $paCat, $paDesc, $paAmt, $refNo, (int)($actor['id'] ?? 0), (string)($actor['name'] ?? 'Marketing Proposal')]);
                    $addedAny = true;
                }
                if ($addedAny) {
                    $sumAdv = (float)$pdo->query("SELECT COALESCE(SUM(amount), 0) FROM billing_advances WHERE billing_id = {$bid} AND status <> 'Disputed'")->fetchColumn();
                    $advRows = $pdo->query("SELECT description, amount FROM billing_advances WHERE billing_id = {$bid} AND status <> 'Disputed' ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
                    $advNoteStr = implode(' | ', array_map(fn($x) => $x['description'] . ' (₱' . number_format((float)$x['amount'], 2) . ')', $advRows));
                    $pdo->prepare('UPDATE ops_billing_ledger SET advances_amount=?, advances_note=? WHERE id=?')->execute([$sumAdv, $advNoteStr, $bid]);
                }
            } catch (Throwable $e) {}
        };

        // If already in ops_engagements, check if Marketing newly marked it Engaged -> auto-advance to Billing & SOA!
        if (isset($existingRefs[$refNo])) {
            $ex = $existingRefs[$refNo];
            if ($pStatus === 'engaged' && (int)$ex['stage_no'] < 6) {
                $pdo->prepare('UPDATE ops_engagements SET stage_no = 6 WHERE id = ?')->execute([(int)$ex['id']]);
                $stRow = $pdo->prepare('SELECT * FROM ops_engagements WHERE id = ?');
                $stRow->execute([(int)$ex['id']]);
                $fullEng = $stRow->fetch(PDO::FETCH_ASSOC);
                if ($fullEng && ops_ensure_billing_record($pdo, $fullEng, (int)$actor['id'])) {
                    $stats['billing_created']++;
                }
            }
            if ($pStatus === 'engaged') {
                $syncPropAdvs((int)$ex['id'], (int)$cid, (string)$refNo, $pr);
            }
            continue;
        }

        // Map Marketing status -> Operations lifecycle stage (Engaged automatically enters Billing & SOA!)
        $stageNo = 3;
        if ($pStatus === 'engaged') $stageNo = 6;
        elseif ($pStatus === 'for follow-up' || $pStatus === 'sent') $stageNo = 4;
        elseif ($pStatus === 'approved') $stageNo = 3;

        $billFreq = trim((string)($pr['billing_frequency'] ?? ''));
        if (!in_array($billFreq, OPS_BILLING_FREQUENCIES, true)) {
            $billFreq = $isSpecial ? 'One-Time' : 'Monthly';
        }
        $isRec = ($billFreq !== 'One-Time') ? 1 : 0;
        $billDay = max(1, min(28, (int)($pr['billing_day_of_month'] ?? 20)));
        $dueDay  = max(1, min(28, (int)($pr['due_day_of_month'] ?? 5)));
        $nextBillDate = trim((string)($pr['next_billing_date'] ?? ''));
        if ($isRec && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $nextBillDate)) {
            $nextBillDate = date('Y-m-') . str_pad((string)$billDay, 2, '0', STR_PAD_LEFT);
        } elseif (!$isRec) {
            $nextBillDate = null;
        }

        $billStatus = $stageNo >= 6 ? 'Unbilled' : 'Unbilled';
        $insEng->execute([
            $refNo,
            $cid,
            $title,
            $serviceLine,
            $engType,
            $isRec,
            $billFreq,
            $billDay,
            $dueDay,
            $nextBillDate,
            $stageNo,
            $fee,
            $isSpecial ? 50.00 : 0.00,
            $billStatus,
            date('Y-m-d', strtotime('+14 days')),
            date('F Y'),
            (string)($pr['scope_details'] ?? ('Synced from Marketing Portal (' . ($pr['nature'] ?? $serviceLine) . ')')),
            (int)$actor['id'],
        ]);
        $newEid = (int)$pdo->lastInsertId();
        if ($newEid > 0) {
            $stats['engagements_synced']++;
            if ($stageNo === 6) {
                $stRow = $pdo->prepare('SELECT * FROM ops_engagements WHERE id = ?');
                $stRow->execute([$newEid]);
                $fullEng = $stRow->fetch(PDO::FETCH_ASSOC);
                if ($fullEng) {
                    ops_ensure_billing_record($pdo, $fullEng, (int)$actor['id']);
                    $stats['billing_created']++;
                    if (isset($syncPropAdvs)) {
                        $syncPropAdvs($newEid, (int)$cid, (string)$refNo, $pr);
                    }
                }
            }
        }
    }

    // Ensure EVERY client has an Account Manager / Assigned Team filled up based on KMC process:
    // 1) Active engagement QA Reviewer / Team Leader or Specialist
    // 2) Client creator (Marketing / Admin who added the client)
    // 3) Marketing specialist / encoded_by matched to HRIS staff
    // 4) Fallback to active actor / primary Admin so no client stays Unassigned
    try {
        $pdo->exec("
            UPDATE ops_clients c
            JOIN (
                SELECT client_id, COALESCE(MAX(qa_reviewer_user_id), MAX(assigned_user_id)) AS tl_uid
                FROM ops_engagements
                WHERE qa_reviewer_user_id IS NOT NULL OR assigned_user_id IS NOT NULL
                GROUP BY client_id
            ) e ON e.client_id = c.id
            SET c.assigned_tl_user_id = e.tl_uid
            WHERE (c.assigned_tl_user_id IS NULL OR c.assigned_tl_user_id = 0)
              AND e.tl_uid IS NOT NULL AND e.tl_uid > 0
        ");
        $pdo->exec("
            UPDATE ops_clients c
            JOIN users u ON u.id = c.created_by
            SET c.assigned_tl_user_id = u.id
            WHERE c.assigned_tl_user_id IS NULL OR c.assigned_tl_user_id = 0
        ");
        $fallbackUid = (int)($actor['id'] ?? 0);
        if ($fallbackUid <= 0) {
            $fallbackUid = (int)$pdo->query("SELECT id FROM users ORDER BY id ASC LIMIT 1")->fetchColumn();
        }
        if ($fallbackUid > 0) {
            // Try matching Marketing specialist / encoded_by name to HRIS staff first
            $staffByName = [];
            foreach (ops_get_hris_staff($pdo) as $sf) {
                $nm = strtolower(trim((string)($sf['full_name'] ?? '')));
                if ($nm !== '') $staffByName[$nm] = (int)$sf['id'];
            }
            $mktOwnerByClient = [];
            foreach (($mkt['proposals'] ?? []) as $mp) {
                $cn = strtolower(trim((string)($mp['client_name'] ?? '')));
                $sp = strtolower(trim((string)($mp['specialist'] ?? $mp['prepared_by'] ?? '')));
                if ($cn !== '' && $sp !== '' && isset($staffByName[$sp])) {
                    $mktOwnerByClient[$cn] = $staffByName[$sp];
                }
            }
            foreach (($mkt['clients'] ?? []) as $mc) {
                $cn = strtolower(trim((string)($mc['company_name'] ?? '')));
                $sp = strtolower(trim((string)($mc['encoded_by'] ?? '')));
                if ($cn !== '' && !isset($mktOwnerByClient[$cn]) && $sp !== '' && isset($staffByName[$sp])) {
                    $mktOwnerByClient[$cn] = $staffByName[$sp];
                }
            }
            $unassignedRows = $pdo->query("SELECT id, name FROM ops_clients WHERE assigned_tl_user_id IS NULL OR assigned_tl_user_id = 0")->fetchAll(PDO::FETCH_ASSOC);
            if (!empty($unassignedRows)) {
                $updTl = $pdo->prepare('UPDATE ops_clients SET assigned_tl_user_id = ? WHERE id = ?');
                foreach ($unassignedRows as $ur) {
                    $k = strtolower(trim((string)$ur['name']));
                    $uid = $mktOwnerByClient[$k] ?? $fallbackUid;
                    $updTl->execute([$uid, (int)$ur['id']]);
                }
            }
        }
    } catch (Throwable $e) {}

    return $stats;
}

/**
 * One Consolidated Client Documents Vault:
 * Aggregates documents from:
 *  1) Operations Vault (`ops_documents`)
 *  2) Marketing Portal (Engaged Contracts, Proposals & Turnover Supporting Docs)
 *  3) Billing & SOA Portal (SOA PDFs, Dispatched SOA Email Copies & Official Receipts)
 *  4) Other Services / HRIS Documents
 */
function ops_get_consolidated_documents(PDO $pdo, ?int $filterClientId = null, ?string $filterClientName = null): array {
    $all = [];

    // 1. Operations Vault (native uploads & Google Drive links)
    $sql = "SELECT d.*, c.name AS client_name, e.ref_no FROM ops_documents d JOIN ops_clients c ON c.id = d.client_id LEFT JOIN ops_engagements e ON e.id = d.engagement_id";
    $params = [];
    if ($filterClientId) {
        $sql .= " WHERE d.client_id = ?";
        $params[] = $filterClientId;
    }
    $sql .= " ORDER BY d.created_at DESC";
    $st = $pdo->prepare($sql);
    $st->execute($params);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $d) {
        $all[] = [
            'id'           => (int)$d['id'],
            'can_delete'   => true,
            'source'       => 'Operations Vault',
            'client_id'    => (int)$d['client_id'],
            'client_name'  => (string)$d['client_name'],
            'title'        => (string)$d['title'],
            'category'     => (string)$d['category'],
            'service_line' => (string)$d['service_line'],
            'tax_period'   => (string)($d['tax_period'] ?: '—'),
            'uploaded_by'  => (string)$d['uploaded_by_name'],
            'created_at'   => (string)$d['created_at'],
            'url'          => !empty($d['file_path']) ? (string)$d['file_path'] : (string)($d['external_url'] ?: '#'),
            'notes'        => (string)($d['notes'] ?? ''),
        ];
    }

    $matchName = $filterClientName ? strtolower(trim($filterClientName)) : null;

    // 2. Billing & SOA Portal — Active SOAs & Official Receipts
    $bSql = "SELECT b.*, c.name AS client_name FROM ops_billing_ledger b JOIN ops_clients c ON c.id = b.client_id";
    $bParams = [];
    if ($filterClientId) {
        $bSql .= " WHERE b.client_id = ?";
        $bParams[] = $filterClientId;
    }
    $bSql .= " ORDER BY b.created_at DESC LIMIT 60";
    $stB = $pdo->prepare($bSql);
    $stB->execute($bParams);
    foreach ($stB->fetchAll(PDO::FETCH_ASSOC) as $b) {
        $all[] = [
            'id'           => 0,
            'can_delete'   => false,
            'source'       => 'Billing & SOA',
            'client_id'    => (int)$b['client_id'],
            'client_name'  => (string)$b['client_name'],
            'title'        => $b['soa_no'] . ' — ' . $b['description'],
            'category'     => 'SOA / Invoice / Official Receipt',
            'service_line' => (string)$b['service_line'],
            'tax_period'   => date('Y', strtotime((string)$b['created_at'])),
            'uploaded_by'  => 'Billing Portal' . (!empty($b['or_reference']) ? ' (OR: ' . $b['or_reference'] . ')' : ''),
            'created_at'   => (string)$b['created_at'],
            'url'          => '../Billing_SOA_and_Collection/index.php',
            'notes'        => 'Status: ' . $b['payment_status'] . ' · Total: ₱' . number_format((float)$b['total_fee'], 2) . ' · Paid: ₱' . number_format((float)$b['amount_paid'], 2),
        ];
    }

    // 3. Billing & SOA Portal — Dispatched SOA HTML Email Archives (`sent_emails/*.html`)
    if (!$filterClientId) {
        $sentFiles = glob(__DIR__ . '/../Billing_SOA_and_Collection/sent_emails/*.html') ?: [];
        rsort($sentFiles);
        foreach (array_slice($sentFiles, 0, 20) as $sf) {
            $bn = basename($sf);
            $all[] = [
                'id'           => 0,
                'can_delete'   => false,
                'source'       => 'Billing & SOA',
                'client_id'    => 0,
                'client_name'  => 'Dispatched SOA Archive',
                'title'        => $bn,
                'category'     => 'SOA / Invoice / Official Receipt',
                'service_line' => 'Monthly',
                'tax_period'   => date('Y', filemtime($sf) ?: time()),
                'uploaded_by'  => 'Billing SMTP Archive',
                'created_at'   => date('Y-m-d H:i:s', filemtime($sf) ?: time()),
                'url'          => '../Billing_SOA_and_Collection/sent_emails/' . rawurlencode($bn),
                'notes'        => 'Dispatched Statement of Account email copy',
            ];
        }
    }

    // 4. Marketing Portal — Engaged Contracts & Turnover Supporting Documents
    $mktFile = __DIR__ . '/../shared/marketing_module_store.json';
    if (is_file($mktFile)) {
        $mkt = json_decode((string)@file_get_contents($mktFile), true);
        if (is_array($mkt)) {
            foreach (($mkt['turnovers'] ?? []) as $tv) {
                $cn = (string)($tv['client_name'] ?? 'Client');
                if ($matchName && strtolower(trim($cn)) !== $matchName) continue;
                $all[] = [
                    'id'           => 0,
                    'can_delete'   => false,
                    'source'       => 'Marketing Portal',
                    'client_id'    => 0,
                    'client_name'  => $cn,
                    'title'        => ($tv['ref_no'] ?? 'Turnover') . ' — Engaged Turnover & Supporting Docs',
                    'category'     => 'Signed Contract / Proposal',
                    'service_line' => ops_map_nature_to_service((string)($tv['nature'] ?? 'Monthly')),
                    'tax_period'   => date('Y'),
                    'uploaded_by'  => (string)($tv['endorsed_by'] ?? 'Marketing Team'),
                    'created_at'   => (string)($tv['endorsed_at'] ?? date('Y-m-d H:i:s')),
                    'url'          => '../CRM_and_Proposal_Pipeline/index.php',
                    'notes'        => trim('COR: ' . (!empty($tv['cor_attached']) ? 'Attached' : 'Pending') . ' · ' . (is_array($tv['supporting_docs'] ?? null) ? implode(', ', $tv['supporting_docs']) : (string)($tv['supporting_docs'] ?? ''))),
                ];
            }
            $engProps = array_values(array_filter(array_reverse($mkt['proposals'] ?? []), fn($p) => strtolower((string)($p['status'] ?? '')) === 'engaged'));
            foreach (array_slice($engProps, 0, $matchName ? 100 : 25) as $ep) {
                $cn = (string)($ep['client_name'] ?? '');
                if ($matchName && strtolower(trim($cn)) !== $matchName) continue;
                $all[] = [
                    'id'           => 0,
                    'can_delete'   => false,
                    'source'       => 'Marketing Portal',
                    'client_id'    => 0,
                    'client_name'  => $cn,
                    'title'        => ($ep['ref_no'] ?? 'Proposal') . ' — Signed Engagement Proposal',
                    'category'     => 'Signed Contract / Proposal',
                    'service_line' => ops_map_nature_to_service((string)($ep['nature'] ?? 'Monthly')),
                    'tax_period'   => date('Y', strtotime((string)($ep['created_at'] ?? 'now'))),
                    'uploaded_by'  => (string)($ep['prepared_by'] ?? 'Marketing Team'),
                    'created_at'   => (string)($ep['created_at'] ?? date('Y-m-d H:i:s')),
                    'url'          => '../CRM_and_Proposal_Pipeline/index.php',
                    'notes'        => (string)($ep['scope_summary'] ?? ('Agreed PF: ₱' . number_format((float)($ep['final_pf'] ?? 0), 2))),
                ];
            }
        }
    }

    // 5. Other Services / Ecosystem SOAs (`shared/ecosystem_state.json`)
    $ecoFile = __DIR__ . '/../shared/ecosystem_state.json';
    if (is_file($ecoFile)) {
        $eco = json_decode((string)@file_get_contents($ecoFile), true);
        if (is_array($eco) && !empty($eco['soas'])) {
            foreach ($eco['soas'] as $soa) {
                $cn = (string)($soa['client_name'] ?? '');
                if ($matchName && strtolower(trim($cn)) !== $matchName) continue;
                $sNo = (string)($soa['soa_no'] ?? 'SOA');
                $all[] = [
                    'id'           => 0,
                    'can_delete'   => false,
                    'source'       => 'Billing & SOA',
                    'client_id'    => 0,
                    'client_name'  => $cn ?: 'Client SOA',
                    'title'        => $sNo . ' — Printable Statement of Account (PDF)',
                    'category'     => 'SOA / Invoice / Official Receipt',
                    'service_line' => 'Monthly',
                    'tax_period'   => substr((string)($soa['date'] ?? date('Y')), 0, 4),
                    'uploaded_by'  => 'Billing Portal',
                    'created_at'   => (string)($soa['date'] ?? date('Y-m-d')),
                    'url'          => '../Billing_SOA_and_Collection/soa_pdf.php?soa=' . rawurlencode($sNo),
                    'notes'        => 'Terms: ' . ($soa['terms'] ?? 'Standard') . ' · Due: ' . ($soa['due_date'] ?? '—'),
                ];
            }
        }
    }

    return $all;
}


/**
 * Monthly Recurring Task Renewal Engine:
 * Renews Monthly Retainer / Recurring engagements for a given YYYY-MM period (e.g. 2026-12).
 * Idempotent: skips engagements already renewed for that period so no duplicate tasks are created.
 */
function ops_renew_monthly_tasks(PDO $pdo, array $actor, string $ym, ?int $onlyEngagementId = null): array {
    if (!preg_match('/^\d{4}-\d{2}$/', $ym)) {
        $ym = date('Y-m');
    }
    $periodLabel = date('F Y', strtotime($ym . '-01'));
    $shortTag    = date('M Y', strtotime($ym . '-01'));
    $dueDate     = $ym . '-20'; // Standard BIR monthly filing deadline (20th)

    $sql = "SELECT * FROM ops_engagements WHERE (is_recurring = 1 OR service_line = 'Monthly') AND status = 'Active'";
    $params = [];
    if ($onlyEngagementId) {
        $sql = "SELECT * FROM ops_engagements WHERE id = ?";
        $params[] = $onlyEngagementId;
    }
    $st = $pdo->prepare($sql);
    $st->execute($params);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);

    $insT = $pdo->prepare("
        INSERT INTO ops_tasks (engagement_id, client_id, title, department, priority_tag, status, assigned_user_id, due_date, created_by)
        VALUES (?, ?, ?, ?, ?, 'Pending', ?, ?, ?)
    ");
    $updE = $pdo->prepare("
        UPDATE ops_engagements
        SET is_recurring = 1, period_label = ?, last_renewed_period = ?, due_date = ?, stage_no = CASE WHEN stage_no >= 11 THEN 9 ELSE GREATEST(stage_no, 9) END
        WHERE id = ?
    ");

    $renewedCount = 0;
    $tasksCreated = 0;
    $skippedCount = 0;

    foreach ($rows as $eg) {
        $eid = (int)$eg['id'];
        if ((string)($eg['last_renewed_period'] ?? '') === $ym) {
            $skippedCount++;
            continue;
        }
        $assignee = $eg['assigned_user_id'] ? (int)$eg['assigned_user_id'] : null;
        $qa       = $eg['qa_reviewer_user_id'] ? (int)$eg['qa_reviewer_user_id'] : $assignee;
        $svc      = (string)($eg['service_line'] ?: 'Monthly');

        $monthlyTemplates = [
            ["[{$shortTag}] Bookkeeping: Record Transactions & QBO Bank Reconciliation", $svc, 'NORMAL', $assignee],
            ["[{$shortTag}] Tax Prep: Monthly/Quarterly BIR Returns (2550Q, 1601C, 0619E)", $svc, 'TO PASS', $assignee],
            ["[{$shortTag}] Quality Review: Team Leader Review of FS & Tax Working Papers", $svc, 'TO PASS', $qa],
            ["[{$shortTag}] Filing & Archive: File via eFPS/eBIRForms, Send Client Copy & Archive", 'Archiving', 'NORMAL', $assignee],
        ];
        foreach ($monthlyTemplates as $mt) {
            $insT->execute([$eid, (int)$eg['client_id'], $mt[0], $mt[1], $mt[2], $mt[3], $dueDate, (int)$actor['id']]);
            $tasksCreated++;
        }

        $updE->execute([$periodLabel, $ym, $dueDate, $eid]);
        $renewedCount++;

        if ($assignee) {
            ops_notify($pdo, [$assignee], "Monthly Cycle Renewed ({$periodLabel})", "{$eg['ref_no']} ({$eg['title']}) renewed for {$periodLabel} with 4 new monthly tasks (Due {$dueDate}).", 'view-monthly');
        }
        ops_log($pdo, $actor, 'Monthly Renewal', "Renewed {$eg['ref_no']} for {$periodLabel} (+4 monthly deliverables, due {$dueDate}).", (int)$eg['client_id'], $eid);
    }

    return [
        'period'        => $periodLabel,
        'renewed'       => $renewedCount,
        'tasks_created' => $tasksCreated,
        'skipped'       => $skippedCount,
    ];
}

/**
 * Enforce HRIS Access Control for KMC Operations portal.
 * Blocks Marketing-only and Billing-only users from opening KMC_Operations/index.php directly.
 */
function ops_require_operations_access(PDO $pdo, array $me): void {
    if (ops_is_owner($me) || !empty($me['is_exec']) || !empty($me['can_manage_users'])) {
        return;
    }
    $allowed = false;
    $acFile = dirname(__DIR__) . '/shared/access_control_helper.php';
    if (is_file($acFile)) require_once $acFile;
    if (function_exists('kmc_ac_load_store') && function_exists('kmc_ac_effective_apps')) {
        $acStore = kmc_ac_load_store($pdo);
        $eff = kmc_ac_effective_apps($me, $acStore);
        $allowed = !empty($eff['operations']);
    }
    if (!$allowed) {
        http_response_code(403);
        header('Content-Type: text/html; charset=UTF-8');
        echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><title>Access Restricted — KMC Operations</title></head>'
           . '<body style="margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;background:#f1f5f9;font-family:system-ui,-apple-system,sans-serif;padding:20px;">'
           . '<div style="max-width:460px;width:100%;background:#fff;border:1px solid #e2e8f0;border-top:4px solid #dc2626;border-radius:14px;padding:28px;box-shadow:0 12px 30px rgba(15,23,42,.08);text-align:center;">'
           . '<div style="font-size:34px;margin-bottom:8px;">🔒</div>'
           . '<h2 style="margin:0 0 8px;color:#0f172a;font-size:19px;">Operations Access Restricted</h2>'
           . '<p style="margin:0 0 18px;color:#475569;font-size:13.5px;line-height:1.5;">Your account does not have permission to access <b>KMC Operations</b>. Contact an Administrator in HRIS Access Control if you need access.</p>'
           . '<a href="../Human%20Resources%20Information%20System/portal_select.php" style="display:inline-block;background:#1d4ed8;color:#fff;text-decoration:none;padding:10px 18px;border-radius:8px;font-weight:700;font-size:13px;">← Return to Portal Hub</a>'
           . '</div></body></html>';
        exit;
    }
}

/**
 * Enforce HRIS Access Control for KMC Billing portal & API endpoints.
 * Allows Admins/Owners, users granted 'billing' in HRIS Access Control, or users assigned the Billing department.
 */
function ops_require_billing_access(PDO $pdo, array $me, bool $asJson = false): void {
    if (ops_is_owner($me) || !empty($me['is_exec']) || !empty($me['can_manage_users'])) {
        return;
    }
    $allowed = ops_user_has_dept($me, 'Billing');
    if (!$allowed) {
        $acFile = dirname(__DIR__) . '/shared/access_control_helper.php';
        if (is_file($acFile)) {
            require_once $acFile;
        }
        if (function_exists('kmc_ac_load_store') && function_exists('kmc_ac_effective_apps')) {
            $acStore = kmc_ac_load_store($pdo);
            $uRow = [
                'id'         => (int)($me['id'] ?? 0),
                'role'       => (string)($me['hris_role'] ?? $me['role'] ?? 'employee'),
                'full_name'  => (string)($me['full_name'] ?? ''),
                'email'      => (string)($me['email'] ?? ''),
                'department' => (string)($me['department'] ?? ''),
                'position'   => (string)($me['position'] ?? ''),
            ];
            $eff = kmc_ac_effective_apps($uRow, $acStore);
            $allowed = !empty($eff['billing']);
        }
    }
    if (!$allowed) {
        http_response_code(403);
        if ($asJson) {
            header('Content-Type: application/json; charset=UTF-8');
            echo json_encode(['ok' => false, 'error' => 'Access denied: Billing portal access is required.']);
            exit;
        }
        header('Content-Type: text/html; charset=UTF-8');
        echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><title>Access Restricted — KMC Billing</title></head>'
           . '<body style="margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;background:#f1f5f9;font-family:system-ui,-apple-system,sans-serif;padding:20px;">'
           . '<div style="max-width:460px;width:100%;background:#fff;border:1px solid #e2e8f0;border-top:4px solid #dc2626;border-radius:14px;padding:28px;box-shadow:0 12px 30px rgba(15,23,42,.08);text-align:center;">'
           . '<div style="font-size:34px;margin-bottom:8px;">🔒</div>'
           . '<h2 style="margin:0 0 8px;color:#0f172a;font-size:19px;">Billing Access Restricted</h2>'
           . '<p style="margin:0 0 18px;color:#475569;font-size:13.5px;line-height:1.5;">Your account does not have permission to access <b>KMC Billing &amp; SOA</b>. Contact an Administrator in HRIS Access Control if you need access.</p>'
           . '<a href="../Human%20Resources%20Information%20System/portal_select.php" style="display:inline-block;background:#1d4ed8;color:#fff;text-decoration:none;padding:10px 18px;border-radius:8px;font-weight:700;font-size:13px;">← Return to Portal Hub</a>'
           . '</div></body></html>';
        exit;
    }
}

/**
 * Enforce HRIS Access Control for KMC Collection portal & API endpoints.
 * Allows Admins/Owners, users granted 'collection' in HRIS Access Control, or users assigned the Collection department.
 */
function ops_require_collection_access(PDO $pdo, array $me, bool $asJson = false): void {
    if (ops_is_owner($me) || !empty($me['is_exec']) || !empty($me['can_manage_users'])) {
        return;
    }
    $allowed = ops_user_has_dept($me, 'Collection');
    if (!$allowed) {
        $acFile = dirname(__DIR__) . '/shared/access_control_helper.php';
        if (is_file($acFile)) {
            require_once $acFile;
        }
        if (function_exists('kmc_ac_load_store') && function_exists('kmc_ac_effective_apps')) {
            $acStore = kmc_ac_load_store($pdo);
            $uRow = [
                'id'         => (int)($me['id'] ?? 0),
                'role'       => (string)($me['hris_role'] ?? $me['role'] ?? 'employee'),
                'full_name'  => (string)($me['full_name'] ?? ''),
                'email'      => (string)($me['email'] ?? ''),
                'department' => (string)($me['department'] ?? ''),
                'position'   => (string)($me['position'] ?? ''),
            ];
            $eff = kmc_ac_effective_apps($uRow, $acStore);
            $allowed = !empty($eff['collection']);
        }
    }
    if (!$allowed) {
        http_response_code(403);
        if ($asJson) {
            header('Content-Type: application/json; charset=UTF-8');
            echo json_encode(['ok' => false, 'error' => 'Access denied: Collection portal access is required.']);
            exit;
        }
        header('Content-Type: text/html; charset=UTF-8');
        echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><title>Access Restricted — KMC Collection</title></head>'
           . '<body style="margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;background:#f1f5f9;font-family:system-ui,-apple-system,sans-serif;padding:20px;">'
           . '<div style="max-width:460px;width:100%;background:#fff;border:1px solid #e2e8f0;border-top:4px solid #dc2626;border-radius:14px;padding:28px;box-shadow:0 12px 30px rgba(15,23,42,.08);text-align:center;">'
           . '<div style="font-size:34px;margin-bottom:8px;">🔒</div>'
           . '<h2 style="margin:0 0 8px;color:#0f172a;font-size:19px;">Collection Access Restricted</h2>'
           . '<p style="margin:0 0 18px;color:#475569;font-size:13.5px;line-height:1.5;">Your account does not have permission to access <b>KMC Collection &amp; Accounts Receivable</b>. Contact an Administrator in HRIS Access Control if you need access.</p>'
           . '<a href="../Human%20Resources%20Information%20System/portal_select.php" style="display:inline-block;background:#0d9488;color:#fff;text-decoration:none;padding:10px 18px;border-radius:8px;font-weight:700;font-size:13px;">← Return to Portal Hub</a>'
           . '</div></body></html>';
        exit;
    }
}

/**
 * Strict Access Gate for Accounts Payable & Disbursement Management (`KMC_Payables/`).
 * Owners/Admins always have full approval & management access; authorized AP staff are granted access via HRIS Access Control (`payables`).
 */
function ops_require_payables_access(PDO $pdo, array $me, bool $asJson = false): void {
    if (ops_is_owner($me) || !empty($me['is_exec']) || !empty($me['can_manage_users'])) {
        return;
    }
    $allowed = false;
    $acFile = dirname(__DIR__) . '/shared/access_control_helper.php';
    if (is_file($acFile)) {
        require_once $acFile;
    }
    if (function_exists('kmc_ac_load_store') && function_exists('kmc_ac_effective_apps')) {
        $acStore = kmc_ac_load_store($pdo);
        $uRow = [
            'id'         => (int)($me['id'] ?? 0),
            'role'       => (string)($me['hris_role'] ?? $me['role'] ?? 'employee'),
            'full_name'  => (string)($me['full_name'] ?? ''),
            'email'      => (string)($me['email'] ?? ''),
            'department' => (string)($me['department'] ?? ''),
            'position'   => (string)($me['position'] ?? ''),
        ];
        $eff = kmc_ac_effective_apps($uRow, $acStore);
        $allowed = !empty($eff['payables']);
    }
    if (!$allowed) {
        http_response_code(403);
        if ($asJson) {
            header('Content-Type: application/json; charset=UTF-8');
            echo json_encode(['ok' => false, 'error' => 'Access denied: Accounts Payable & Disbursement access is required.']);
            exit;
        }
        header('Content-Type: text/html; charset=UTF-8');
        echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><title>Access Restricted — KMC Payables & Disbursement</title></head>'
           . '<body style="margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;background:#f1f5f9;font-family:system-ui,-apple-system,sans-serif;padding:20px;">'
           . '<div style="max-width:460px;width:100%;background:#fff;border:1px solid #e2e8f0;border-top:4px solid #dc2626;border-radius:14px;padding:28px;box-shadow:0 12px 30px rgba(15,23,42,.08);text-align:center;">'
           . '<div style="font-size:34px;margin-bottom:8px;">🔒</div>'
           . '<h2 style="margin:0 0 8px;color:#0f172a;font-size:19px;">Payables &amp; Disbursement Access Restricted</h2>'
           . '<p style="margin:0 0 18px;color:#475569;font-size:13.5px;line-height:1.5;">Your account does not have permission to access <b>KMC Accounts Payable &amp; Disbursement Management</b>. Contact an Administrator in HRIS Access Control if you need access.</p>'
           . '<a href="../Human%20Resources%20Information%20System/portal_select.php" style="display:inline-block;background:#4f46e5;color:#fff;text-decoration:none;padding:10px 18px;border-radius:8px;font-weight:700;font-size:13px;">← Return to Portal Hub</a>'
           . '</div></body></html>';
        exit;
    }
}

/**
 * Helper: Return number of months per recurring billing frequency.
 */
function ops_frequency_months(string $freq): int {
    return match ($freq) {
        'Monthly'     => 1,
        'Quarterly'   => 3,
        'Semi-Annual' => 6,
        'Annual'      => 12,
        default       => 0,
    };
}

/**
 * Helper: Advance a billing date by N months clamped to billing_day_of_month (1..28).
 */
function ops_advance_billing_date(string $baseDate, int $months, int $billDay): string {
    $billDay = max(1, min(28, $billDay));
    $dt = new DateTime(substr($baseDate, 0, 7) . '-01');
    if ($months > 0) {
        $dt->modify("+{$months} months");
    }
    return $dt->format('Y-m-') . str_pad((string)$billDay, 2, '0', STR_PAD_LEFT);
}

/**
 * Helper: Compute payment due date from a billing date + due_day_of_month (default 5th of following month).
 */
function ops_compute_due_date(string $billDate, int $dueDay): string {
    $dueDay = max(1, min(28, $dueDay));
    $dt = new DateTime(substr($billDate, 0, 7) . '-01');
    $dt->modify('+1 month');
    return $dt->format('Y-m-') . str_pad((string)$dueDay, 2, '0', STR_PAD_LEFT);
}

/**
 * Recurring / Retainer Billing Auto-Queue Engine:
 * Checks all active recurring engagements (Monthly, Quarterly, Semi-Annual, Annual) whose next_billing_date <= today
 * and automatically inserts an 'Unbilled' SOA row into ops_billing_ledger (idempotent via billing_period_key).
 */
function ops_is_client_billable(string $clientStatus): bool {
    $st = strtolower(trim($clientStatus));
    return !in_array($st, ['inactive', 'terminated', 'dormant', 'cancelled', 'declined', 'pending approval', 'rejected'], true);
}

function ops_sync_recurring_billings(PDO $pdo, array $actor = []): array {
    $today = date('Y-m-d');
    $actorId = (int)($actor['id'] ?? 1);
    // Auto-pause any active recurring retainer belonging to an Inactive / Terminated / Dormant / Cancelled / Declined client
    try {
        $pdo->exec("
            UPDATE ops_engagements e
            JOIN ops_clients c ON c.id = e.client_id
            SET e.recurring_status = 'Paused'
            WHERE COALESCE(e.recurring_status, 'Active') = 'Active'
              AND (
                  LOWER(COALESCE(c.status, 'Active')) IN ('inactive','terminated','dormant','cancelled','declined','pending approval','rejected')
                  OR COALESCE(e.billing_status, '') IN ('Service On Hold','Defaulted / Cancelled','Write-Off / Uncollectible')
              )
        ");
    } catch (Throwable $e) {}

    $st = $pdo->query("
        SELECT e.*, c.name AS client_name, c.status AS client_status
        FROM ops_engagements e
        JOIN ops_clients c ON c.id = e.client_id
        WHERE e.billing_frequency IN ('Monthly','Quarterly','Semi-Annual','Annual')
          AND COALESCE(e.recurring_status, 'Active') = 'Active'
          AND e.status NOT IN ('Archived','Cancelled')
          AND LOWER(COALESCE(c.status, 'Active')) NOT IN ('inactive','terminated','dormant','cancelled','declined','pending approval','rejected')
          AND COALESCE(e.billing_status, '') NOT IN ('Service On Hold','Defaulted / Cancelled','Write-Off / Uncollectible')
          AND e.stage_no >= 6
          AND e.contract_fee > 0
    ");
    $engs = $st->fetchAll(PDO::FETCH_ASSOC);

    $existingKeys = [];
    foreach ($pdo->query("SELECT billing_period_key FROM ops_billing_ledger WHERE billing_period_key IS NOT NULL AND billing_period_key <> ''")->fetchAll(PDO::FETCH_COLUMN) as $k) {
        $existingKeys[(string)$k] = true;
    }

    $insB = $pdo->prepare("
        INSERT INTO ops_billing_ledger
        (soa_no, engagement_id, client_id, service_line, description, billing_period_key, billing_frequency, payment_terms, total_fee, dp_required, amount_paid, payment_status, due_date, routed_to_ops, created_by)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0.00, 0.00, 'Unbilled', ?, 1, ?)
    ");
    $updNext = $pdo->prepare("UPDATE ops_engagements SET next_billing_date = ? WHERE id = ?");

    $created = 0;
    foreach ($engs as $eg) {
        $eid = (int)$eg['id'];
        $freq = (string)$eg['billing_frequency'];
        $stepMonths = ops_frequency_months($freq);
        if ($stepMonths <= 0) continue;

        $billDay = max(1, min(28, (int)($eg['billing_day_of_month'] ?? 20)));
        $dueDay  = max(1, min(28, (int)($eg['due_day_of_month'] ?? 5)));
        $nextDate = trim((string)($eg['next_billing_date'] ?? ''));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $nextDate)) {
            $nextDate = date('Y-m-') . str_pad((string)$billDay, 2, '0', STR_PAD_LEFT);
            $updNext->execute([$nextDate, $eid]);
        }

        // Generate up to 3 overdue/current cycles per call to avoid runaway loops on old dates
        $guard = 0;
        while ($nextDate <= $today && $guard < 3) {
            $guard++;
            $ym = substr($nextDate, 0, 7);
            $periodKey = "ENG-{$eid}|{$ym}";
            if (!isset($existingKeys[$periodKey])) {
                $periodLabel = date('M Y', strtotime($nextDate));
                $soaNo = 'SOA-' . date('Ym', strtotime($nextDate)) . '-' . str_pad((string)$eid, 4, '0', STR_PAD_LEFT) . '-' . substr((string)time(), -2);
                $desc = trim((string)$eg['title']) . " ({$freq} — {$periodLabel})";
                if (strlen($desc) > 235) $desc = substr($desc, 0, 232) . '...';
                $terms = "{$freq} Retainer — Billed every {$billDay}th, Due {$dueDay}th of next month";
                $dueDate = ops_compute_due_date($nextDate, $dueDay);
                try {
                    $insB->execute([
                        $soaNo,
                        $eid,
                        (int)$eg['client_id'],
                        (string)($eg['service_line'] ?: 'Monthly'),
                        $desc,
                        $periodKey,
                        $freq,
                        $terms,
                        (float)$eg['contract_fee'],
                        $dueDate,
                        $actorId,
                    ]);
                    $existingKeys[$periodKey] = true;
                    $created++;
                } catch (Throwable $e) {
                    // Ignore duplicate SOA edge case
                }
            }
            $nextDate = ops_advance_billing_date($nextDate, $stepMonths, $billDay);
            $updNext->execute([$nextDate, $eid]);
        }
    }

    return ['created' => $created];
}

/**
 * Future Billings & Collectibles Forecast Engine:
 * Projects upcoming scheduled retainer cycles over the next N months for both Billing and Collection dashboards.
 */
function ops_project_future_billings(PDO $pdo, int $monthsAhead = 6): array {
    $monthsAhead = max(1, min(12, $monthsAhead));
    $horizonDate = date('Y-m-t', strtotime("+{$monthsAhead} months"));
    $st = $pdo->query("
        SELECT e.id, e.ref_no, e.client_id, e.title, e.service_line, e.contract_fee,
               e.billing_frequency, e.billing_day_of_month, e.due_day_of_month,
               e.next_billing_date, e.recurring_status,
               c.name AS client_name, c.client_code
        FROM ops_engagements e
        JOIN ops_clients c ON c.id = e.client_id
        WHERE e.billing_frequency IN ('Monthly','Quarterly','Semi-Annual','Annual')
          AND COALESCE(e.recurring_status, 'Active') = 'Active'
          AND e.status NOT IN ('Archived','Cancelled')
          AND LOWER(COALESCE(c.status, 'Active')) NOT IN ('inactive','terminated','dormant','cancelled','declined','pending approval','rejected')
          AND COALESCE(e.billing_status, '') NOT IN ('Service On Hold','Defaulted / Cancelled','Write-Off / Uncollectible')
          AND e.stage_no >= 6
          AND e.contract_fee > 0
        ORDER BY c.name ASC, e.id ASC
    ");
    $engs = $st->fetchAll(PDO::FETCH_ASSOC);

    $existingKeys = [];
    foreach ($pdo->query("SELECT billing_period_key FROM ops_billing_ledger WHERE billing_period_key IS NOT NULL AND billing_period_key <> ''")->fetchAll(PDO::FETCH_COLUMN) as $k) {
        $existingKeys[(string)$k] = true;
    }

    $items = [];
    $byMonth = [];
    foreach ($engs as $eg) {
        $eid = (int)$eg['id'];
        $freq = (string)$eg['billing_frequency'];
        $stepMonths = ops_frequency_months($freq);
        if ($stepMonths <= 0) continue;

        $billDay = max(1, min(28, (int)($eg['billing_day_of_month'] ?? 20)));
        $dueDay  = max(1, min(28, (int)($eg['due_day_of_month'] ?? 5)));
        $cursor = trim((string)($eg['next_billing_date'] ?? ''));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $cursor)) {
            $cursor = date('Y-m-') . str_pad((string)$billDay, 2, '0', STR_PAD_LEFT);
            if ($cursor < date('Y-m-d')) {
                $cursor = ops_advance_billing_date($cursor, $stepMonths, $billDay);
            }
        }

        $guard = 0;
        while ($cursor <= $horizonDate && $guard < 12) {
            $guard++;
            $ym = substr($cursor, 0, 7);
            $periodKey = "ENG-{$eid}|{$ym}";
            if (!isset($existingKeys[$periodKey])) {
                $dueDate = ops_compute_due_date($cursor, $dueDay);
                $amt = (float)$eg['contract_fee'];
                $dueMonth = substr($dueDate, 0, 7);
                $items[] = [
                    'engagement_id'     => $eid,
                    'ref_no'            => (string)$eg['ref_no'],
                    'client_id'         => (int)$eg['client_id'],
                    'client_code'       => (string)$eg['client_code'],
                    'client_name'       => (string)$eg['client_name'],
                    'title'             => (string)$eg['title'],
                    'service_line'      => (string)$eg['service_line'],
                    'billing_frequency' => $freq,
                    'billing_day'       => $billDay,
                    'due_day'           => $dueDay,
                    'billing_date'      => $cursor,
                    'due_date'          => $dueDate,
                    'period_label'      => date('M Y', strtotime($cursor)),
                    'amount'            => $amt,
                ];
                if (!isset($byMonth[$dueMonth])) {
                    $byMonth[$dueMonth] = [
                        'month'       => $dueMonth,
                        'label'       => date('F Y', strtotime($dueMonth . '-01')),
                        'count'       => 0,
                        'amount'      => 0.0,
                    ];
                }
                $byMonth[$dueMonth]['count']++;
                $byMonth[$dueMonth]['amount'] += $amt;
            }
            $cursor = ops_advance_billing_date($cursor, $stepMonths, $billDay);
        }
    }

    usort($items, fn($a, $b) => strcmp($a['billing_date'], $b['billing_date']));
    ksort($byMonth);
    return [
        'items'    => $items,
        'by_month' => array_values($byMonth),
        'total'    => array_sum(array_column($items, 'amount')),
    ];
}
