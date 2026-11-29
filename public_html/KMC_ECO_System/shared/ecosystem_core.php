<?php
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/db_config.php';

const KMC_STATE_FILE = __DIR__ . '/ecosystem_state.json';

function kmc_systems_catalog(): array {
    return [
        'hub'        => ['name' => 'Owner / Admin Access Control Hub', 'step' => 'Executive Control', 'path' => '../index.php', 'color' => '#0b1a30'],
        'hris'       => ['name' => 'Human Resources Information System (HRIS)', 'step' => 'People Ops & 201 Files', 'path' => '../Human Resources Information System/index.php', 'color' => '#0284c7'],
        'crm'        => ['name' => 'CRM, Marketing & Proposal Pipeline', 'step' => 'Steps 1–5: Inquiry to Engaged', 'path' => '../CRM_and_Proposal_Pipeline/index.php', 'color' => '#15803d'],
        'billing'    => ['name' => 'Billing, SOA & Collection System', 'step' => 'Steps 6–7: Billing, 50% DP Gate & Collection', 'path' => '../Billing_SOA_and_Collection/index.php', 'color' => '#e06622'],
        'onboarding' => ['name' => 'Client Onboarding & Operations Workflow', 'step' => 'Steps 8–10: Onboarding, Execution & Quality Review', 'path' => '../Client_Onboarding_and_Operations/index.php', 'color' => '#0d56a6'],
        'tax'        => ['name' => 'Bookkeeping & Tax Compliance Engine', 'step' => 'Step 11: Client Delivery & BIR/SEC/LGU Filing', 'path' => '../Bookkeeping_and_Tax_Compliance/index.php', 'color' => '#167c9c'],
        'archiving'  => ['name' => 'Permanent Archiving & Client Portal', 'step' => 'Step 12: Permanent File Management', 'path' => '../Permanent_Archiving_and_Client_Portal/index.php', 'color' => '#854d27'],
        'scheduling' => ['name' => 'Meeting & Scheduling System', 'step' => 'Client Visits, Hearings & Calendars', 'path' => '../Meeting_and_Scheduling_System/index.php', 'color' => '#582c83'],
    ];
}

function kmc_default_state(): array {
    $defaultPass = 'password123';
    $hash = password_hash($defaultPass, PASSWORD_DEFAULT);
    $allSys = ['hub', 'hris', 'crm', 'billing', 'onboarding', 'tax', 'archiving', 'scheduling'];

    return [
        'staff' => [
            ['id'=>1,  'code'=>'KMC-001', 'name'=>'Kenneth Castillo', 'email'=>'kenneth@kmcastillo.com', 'password_Plain'=>'password123', 'password_hash'=>$hash, 'role'=>'owner',  'team'=>'Executive Management', 'designation'=>'Owner / Manager', 'allowed_systems'=>$allSys],
            ['id'=>2,  'code'=>'KMC-002', 'name'=>'Monica Castillo',  'email'=>'monica@kmcastillo.com',  'password_Plain'=>'password123', 'password_hash'=>$hash, 'role'=>'owner',  'team'=>'Executive / Team MAC', 'designation'=>'Owner / Team Leader', 'allowed_systems'=>$allSys],
            ['id'=>3,  'code'=>'KMC-003', 'name'=>'Angel',            'email'=>'angel@kmcastillo.com',   'password_Plain'=>'password123', 'password_hash'=>$hash, 'role'=>'leader', 'team'=>'Team Angel / Marketing', 'designation'=>'Team Leader', 'allowed_systems'=>['hris','crm','onboarding','tax']],
            ['id'=>4,  'code'=>'KMC-004', 'name'=>'Joie',             'email'=>'joie@kmcastillo.com',    'password_Plain'=>'password123', 'password_hash'=>$hash, 'role'=>'leader', 'team'=>'Team Joie', 'designation'=>'Team Leader', 'allowed_systems'=>['hris','onboarding','tax']],
            ['id'=>5,  'code'=>'KMC-005', 'name'=>'Moniks',           'email'=>'moniks@kmcastillo.com',  'password_Plain'=>'password123', 'password_hash'=>$hash, 'role'=>'leader', 'team'=>'Team Monja / Billing', 'designation'=>'Co-Team Leader', 'allowed_systems'=>['hris','billing','onboarding','tax']],
            ['id'=>6,  'code'=>'KMC-006', 'name'=>'Lawrence',         'email'=>'lawrence@kmcastillo.com','password_Plain'=>'password123', 'password_hash'=>$hash, 'role'=>'leader', 'team'=>'Team Monja / BIR LOA', 'designation'=>'Co-Team Leader', 'allowed_systems'=>['hris','onboarding','tax']],
            ['id'=>7,  'code'=>'KMC-007', 'name'=>'Erika',            'email'=>'erika@kmcastillo.com',   'password_Plain'=>'password123', 'password_hash'=>$hash, 'role'=>'leader', 'team'=>'Team Erika / Billing', 'designation'=>'Team Leader', 'allowed_systems'=>['hris','billing','onboarding','tax']],
            ['id'=>8,  'code'=>'KMC-008', 'name'=>'Christian',        'email'=>'christian@kmcastillo.com','password_Plain'=>'password123','password_hash'=>$hash, 'role'=>'member', 'team'=>'Team Angel / Creative', 'designation'=>'Team Member', 'allowed_systems'=>['hris','crm','onboarding']],
            ['id'=>9,  'code'=>'KMC-009', 'name'=>'Rose',             'email'=>'rose@kmcastillo.com',    'password_Plain'=>'password123', 'password_hash'=>$hash, 'role'=>'member', 'team'=>'Team Angel', 'designation'=>'Team Member', 'allowed_systems'=>['hris','onboarding','tax']],
            ['id'=>10, 'code'=>'KMC-010', 'name'=>'Jess',             'email'=>'jess@kmcastillo.com',    'password_Plain'=>'password123', 'password_hash'=>$hash, 'role'=>'member', 'team'=>'Team Angel', 'designation'=>'Cashier (KM Bayad Center)', 'allowed_systems'=>['hris','billing']],
            ['id'=>11, 'code'=>'KMC-011', 'name'=>'Beyonce',          'email'=>'beyonce@kmcastillo.com', 'password_Plain'=>'password123', 'password_hash'=>$hash, 'role'=>'member', 'team'=>'Team Joie / Marketing & SEC', 'designation'=>'Team Member', 'allowed_systems'=>['hris','crm','onboarding','tax']],
            ['id'=>12, 'code'=>'KMC-012', 'name'=>'Sheila',           'email'=>'sheila@kmcastillo.com',  'password_Plain'=>'password123', 'password_hash'=>$hash, 'role'=>'member', 'team'=>'Team Joie / Marketing & Collection', 'designation'=>'Team Member', 'allowed_systems'=>['hris','crm','billing']],
            ['id'=>13, 'code'=>'KMC-013', 'name'=>'JP',               'email'=>'jp@kmcastillo.com',      'password_Plain'=>'password123', 'password_hash'=>$hash, 'role'=>'member', 'team'=>'Team Monja / Archiving', 'designation'=>'Team Member', 'allowed_systems'=>['hris','onboarding','archiving']],
            ['id'=>14, 'code'=>'KMC-014', 'name'=>'Jash',             'email'=>'jash@kmcastillo.com',    'password_Plain'=>'password123', 'password_hash'=>$hash, 'role'=>'member', 'team'=>'Team Monja / SEC & Collection', 'designation'=>'Team Member', 'allowed_systems'=>['hris','billing','onboarding','tax']],
            ['id'=>15, 'code'=>'KMC-015', 'name'=>'Charly',           'email'=>'charly@kmcastillo.com',  'password_Plain'=>'password123', 'password_hash'=>$hash, 'role'=>'member', 'team'=>'Team Erika / BIR LOA', 'designation'=>'Team Member', 'allowed_systems'=>['hris','onboarding','tax']],
            ['id'=>16, 'code'=>'KMC-016', 'name'=>'Eli',              'email'=>'eli@kmcastillo.com',     'password_Plain'=>'password123', 'password_hash'=>$hash, 'role'=>'member', 'team'=>'Team Erika', 'designation'=>'Team Member', 'allowed_systems'=>['hris','onboarding','tax']],
            ['id'=>17, 'code'=>'KMC-017', 'name'=>'Dom',              'email'=>'dom@kmcastillo.com',     'password_Plain'=>'password123', 'password_hash'=>$hash, 'role'=>'member', 'team'=>'Team Erika', 'designation'=>'Team Member', 'allowed_systems'=>['hris','onboarding','tax']],
            ['id'=>18, 'code'=>'KMC-018', 'name'=>'Ace',              'email'=>'ace@kmcastillo.com',     'password_Plain'=>'password123', 'password_hash'=>$hash, 'role'=>'member', 'team'=>'Team Erika / Archiving & Disbursement', 'designation'=>'Team Member', 'allowed_systems'=>['hris','billing','archiving']],
            ['id'=>19, 'code'=>'KMC-019', 'name'=>'Steph',            'email'=>'steph@kmcastillo.com',   'password_Plain'=>'password123', 'password_hash'=>$hash, 'role'=>'member', 'team'=>'Team MAC / Creative', 'designation'=>'Team Member', 'allowed_systems'=>['hris','crm','onboarding']],
            ['id'=>20, 'code'=>'KMC-020', 'name'=>'Kayla',            'email'=>'kayla@kmcastillo.com',   'password_Plain'=>'password123', 'password_hash'=>$hash, 'role'=>'member', 'team'=>'Team MAC / Creative, Marketing, Disbursement & Scheduling', 'designation'=>'Team Member', 'allowed_systems'=>['hris','crm','billing','scheduling']],
        ],
        'pipeline' => [
            [
                'id' => 'ENG-2026-001',
                'client' => 'Golden Horizon Retail Corp.',
                'channel' => 'Facebook Page',
                'service' => 'Monthly Bookkeeping & Tax Compliance',
                'is_special_project' => false,
                'fee' => 18000,
                'paid' => 18000,
                'owner_override' => false,
                'assigned_team' => 'Team Angel',
                'assignee' => 'Christian & Rose',
                'priority_tag' => 'TO PASS',
                'current_step' => 5, // 1..12
                'status_label' => 'Step 5: Engaged (Waiting for Step 6 SOA)',
                'updated_at' => date('Y-m-d H:i:s', strtotime('-2 hours'))
            ],
            [
                'id' => 'ENG-2026-002',
                'client' => 'MetroBuild Construction Inc.',
                'channel' => 'Referral',
                'service' => 'Special Project: BIR 2024 VAT LOA Defense',
                'is_special_project' => true,
                'fee' => 85000,
                'paid' => 0,
                'owner_override' => false,
                'assigned_team' => 'Team Monja / BIR LOA Team',
                'assignee' => 'Lawrence & Charly',
                'priority_tag' => 'URGENT',
                'current_step' => 6,
                'status_label' => 'Step 6: SOA Issued (Blocked: Requires 50% DP ₱42,500)',
                'updated_at' => date('Y-m-d H:i:s', strtotime('-1 hour'))
            ],
            [
                'id' => 'ENG-2026-003',
                'client' => 'Prime Cargo Logistics Phils.',
                'channel' => 'Inbound Call',
                'service' => 'Full Accounting, Payroll & Quarterly Tax',
                'is_special_project' => false,
                'fee' => 28500,
                'paid' => 28500,
                'owner_override' => false,
                'assigned_team' => 'Team Erika',
                'assignee' => 'Eli, Dom & Ace',
                'priority_tag' => 'TO PASS',
                'current_step' => 8,
                'status_label' => 'Step 8: Payment Confirmed — Ready for Onboarding & Execution',
                'updated_at' => date('Y-m-d H:i:s', strtotime('-45 minutes'))
            ],
            [
                'id' => 'ENG-2026-004',
                'client' => 'CMR8 Trading Inc.',
                'channel' => 'Viber Inquiry',
                'service' => 'Special Project: SEC GIS & Amendment',
                'is_special_project' => true,
                'fee' => 25000,
                'paid' => 15000,
                'owner_override' => false,
                'assigned_team' => 'Team Joie / SEC Team',
                'assignee' => 'Jash & Beyonce',
                'priority_tag' => 'URGENT',
                'current_step' => 10,
                'status_label' => 'Step 10: Team Leader Quality Review Pending',
                'updated_at' => date('Y-m-d H:i:s', strtotime('-30 minutes'))
            ],
            [
                'id' => 'ENG-2026-005',
                'client' => 'Sun Maru Enterprise',
                'channel' => 'Existing Retainer',
                'service' => 'BIR Form 2550Q & QBO Bookkeeping Report',
                'is_special_project' => false,
                'fee' => 22000,
                'paid' => 22000,
                'owner_override' => false,
                'assigned_team' => 'Team Angel',
                'assignee' => 'Rose & Angel',
                'priority_tag' => 'TO PASS',
                'current_step' => 11,
                'status_label' => 'Step 11: Quality Approved — Ready for BIR Filing & Client Delivery',
                'updated_at' => date('Y-m-d H:i:s', strtotime('-15 minutes'))
            ],
            [
                'id' => 'ENG-2026-006',
                'client' => 'Apex Global Holdings',
                'channel' => 'Executive Referral',
                'service' => 'FY 2026 Audited Financial Statements (AFS)',
                'is_special_project' => true,
                'fee' => 60000,
                'paid' => 60000,
                'owner_override' => true,
                'assigned_team' => 'Team MAC',
                'assignee' => 'Steph & Kayla',
                'priority_tag' => 'TO PASS',
                'current_step' => 12,
                'status_label' => 'Step 12: Filed with BIR/SEC — Ready for Permanent Archiving',
                'updated_at' => date('Y-m-d H:i:s', strtotime('-5 minutes'))
            ],
        ],
        'notifications' => [
            [
                'id' => 'NTF-101',
                'target_system' => 'billing',
                'from_system' => 'CRM & Proposal Pipeline',
                'client' => 'Golden Horizon Retail Corp.',
                'message' => 'Step 5 Engaged: Signed contract confirmed by Marketing. Please prepare SOA/Invoice (Step 6).',
                'created_at' => date('M j, g:i A', strtotime('-2 hours')),
                'is_read' => false
            ],
            [
                'id' => 'NTF-102',
                'target_system' => 'onboarding',
                'from_system' => 'Billing, SOA & Collection',
                'client' => 'Prime Cargo Logistics Phils.',
                'message' => 'Step 7 Payment Confirmed by Collection Team. Cleared to start Step 8 Client Onboarding & Step 9 Service Execution.',
                'created_at' => date('M j, g:i A', strtotime('-45 minutes')),
                'is_read' => false
            ],
            [
                'id' => 'NTF-103',
                'target_system' => 'tax',
                'from_system' => 'Client Onboarding & Operations',
                'client' => 'Sun Maru Enterprise',
                'message' => 'Step 10 Quality Review Approved by Team Leader Angel. Ready for Step 11 BIR/SEC Filing & Client Delivery.',
                'created_at' => date('M j, g:i A', strtotime('-15 minutes')),
                'is_read' => false
            ],
            [
                'id' => 'NTF-104',
                'target_system' => 'archiving',
                'from_system' => 'Bookkeeping & Tax Compliance',
                'client' => 'Apex Global Holdings',
                'message' => 'Step 11 Completed: BIR & SEC AFS filings submitted and sent to client. Ready for Step 12 Permanent File Archiving.',
                'created_at' => date('M j, g:i A', strtotime('-5 minutes')),
                'is_read' => false
            ],
            [
                'id' => 'NTF-105',
                'target_system' => 'scheduling',
                'from_system' => 'Client Onboarding & Operations',
                'client' => 'Prime Cargo Logistics Phils.',
                'message' => 'Step 8 Onboarding initiated: Please schedule client kickoff meeting and align timeline.',
                'created_at' => date('M j, g:i A', strtotime('-40 minutes')),
                'is_read' => false
            ],
        ]
    ];
}

function kmc_get_state(): array {
    // 1. Try reading from MySQL database first (Hostinger / XAMPP MySQL)
    $pdo = kmc_pdo();
    if ($pdo instanceof PDO) {
        try {
            $stmt = $pdo->prepare("SELECT payload FROM kmc_state_store WHERE store_key = 'ecosystem_state' LIMIT 1");
            $stmt->execute();
            $row = $stmt->fetch();
            if ($row && !empty($row['payload'])) {
                $dbData = json_decode((string)$row['payload'], true);
                if (is_array($dbData) && !empty($dbData['staff'])) {
                    return $dbData;
                }
            }
        } catch (Throwable $e) {
            // Fall through to JSON seed and then sync back to DB
        }
    }

    // 2. Fallback / initial seed from JSON file or defaults
    if (file_exists(KMC_STATE_FILE)) {
        $raw = @file_get_contents(KMC_STATE_FILE);
        $data = json_decode((string)$raw, true);
        if (is_array($data) && !empty($data['staff'])) {
            if ($pdo instanceof PDO) {
                kmc_save_state($data);
            }
            return $data;
        }
    }

    $initial = kmc_default_state();
    kmc_save_state($initial);
    return $initial;
}

function kmc_save_state(array $state): void {
    $json = json_encode($state, JSON_PRETTY_PRINT);
    @file_put_contents(KMC_STATE_FILE, $json);

    $pdo = kmc_pdo();
    if ($pdo instanceof PDO) {
        try {
            $stmt = $pdo->prepare("
                INSERT INTO kmc_state_store (store_key, payload)
                VALUES ('ecosystem_state', ?)
                ON DUPLICATE KEY UPDATE payload = VALUES(payload)
            ");
            $stmt->execute([$json]);

            // Sync relational tables if present in schema
            if (!empty($state['staff'])) {
                $stStaff = $pdo->prepare("
                    INSERT INTO kmc_staff_access (id, employee_code, full_name, email, role, team, designation, allowed_systems_json)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                    ON DUPLICATE KEY UPDATE
                        full_name = VALUES(full_name),
                        role = VALUES(role),
                        team = VALUES(team),
                        designation = VALUES(designation),
                        allowed_systems_json = VALUES(allowed_systems_json)
                ");
                foreach ($state['staff'] as $m) {
                    $stStaff->execute([
                        (int)$m['id'],
                        (string)$m['code'],
                        (string)$m['name'],
                        (string)$m['email'],
                        (string)$m['role'],
                        (string)$m['team'],
                        (string)$m['designation'],
                        json_encode($m['allowed_systems'] ?? [])
                    ]);
                }
            }

            if (!empty($state['pipeline'])) {
                $stPipe = $pdo->prepare("
                    INSERT INTO kmc_pipeline (engagement_id, client_name, channel, service_scope, is_special_project, fee, paid, owner_override, assigned_team, assignee, priority_tag, current_step, status_label, updated_at)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                    ON DUPLICATE KEY UPDATE
                        paid = VALUES(paid),
                        owner_override = VALUES(owner_override),
                        assigned_team = VALUES(assigned_team),
                        assignee = VALUES(assignee),
                        priority_tag = VALUES(priority_tag),
                        current_step = VALUES(current_step),
                        status_label = VALUES(status_label),
                        updated_at = VALUES(updated_at)
                ");
                foreach ($state['pipeline'] as $p) {
                    $stPipe->execute([
                        (string)$p['id'],
                        (string)$p['client'],
                        (string)($p['channel'] ?? 'Direct'),
                        (string)$p['service'],
                        !empty($p['is_special_project']) ? 1 : 0,
                        (float)$p['fee'],
                        (float)$p['paid'],
                        !empty($p['owner_override']) ? 1 : 0,
                        (string)$p['assigned_team'],
                        (string)$p['assignee'],
                        (string)($p['priority_tag'] ?? 'TO PASS'),
                        (int)$p['current_step'],
                        (string)$p['status_label'],
                        (string)($p['updated_at'] ?? date('Y-m-d H:i:s'))
                    ]);
                }
            }
        } catch (Throwable $e) {
            // Graceful fallback if relational tables aren't imported yet
        }
    }
}

function kmc_add_notification(array &$state, string $targetSys, string $fromSys, string $client, string $message): void {
    array_unshift($state['notifications'], [
        'id' => 'NTF-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 5)),
        'target_system' => $targetSys,
        'from_system' => $fromSys,
        'client' => $client,
        'message' => $message,
        'created_at' => date('M j, g:i A'),
        'is_read' => false
    ]);
}

function kmc_get_unread_notifications(string $sysKey): array {
    $state = kmc_get_state();
    return array_values(array_filter($state['notifications'] ?? [], fn($n) => $n['target_system'] === $sysKey && empty($n['is_read'])));
}

function kmc_get_all_notifications(string $sysKey): array {
    $state = kmc_get_state();
    return array_values(array_filter($state['notifications'] ?? [], fn($n) => $n['target_system'] === $sysKey || $sysKey === 'hub'));
}

function kmc_authenticate_system(string $email, string $password, string $sysKey): array {
    $emailClean = strtolower(trim($email));

    // 1. PRIMARY AUTHENTICATION: Live MySQL `users` & `employees` tables (Hostinger / HRIS)
    if (function_exists('kmc_pdo')) {
        $pdo = kmc_pdo();
        if ($pdo instanceof PDO) {
            try {
                $st = $pdo->prepare('
                    SELECT u.*, e.id AS employee_id, e.employee_code, e.full_name, e.department, e.position
                    FROM users u
                    LEFT JOIN employees e ON e.user_id = u.id
                    WHERE (LOWER(u.email) = ? OR LOWER(e.email) = ? OR LOWER(e.employee_code) = ?)
                      AND u.is_active = 1
                    LIMIT 1
                ');
                $st->execute([$emailClean, $emailClean, $emailClean]);
                $dbUser = $st->fetch();
                if ($dbUser) {
                    if (password_verify($password, (string)$dbUser['password_hash'])) {
                        $role = (string)$dbUser['role'];
                        $ecoRole = $role === 'admin' ? 'owner' : ($role === 'hr' ? 'leader' : 'member');
                        $name = $dbUser['full_name'] ?: $dbUser['email'];
                        $code = $dbUser['employee_code'] ?: ('KMC-' . str_pad((string)$dbUser['id'], 3, '0', STR_PAD_LEFT));
                        $team = $dbUser['department'] ?: 'Executive Management';
                        $desig = $dbUser['position'] ?: 'Staff';

                        // MKT-G10: Enforce CRM/Marketing module authorization on direct login
                        if ($sysKey === 'crm' && $role !== 'admin' && $role !== 'owner') {
                            $nameLow = strtolower((string)$name);
                            $deptLow = strtolower((string)$team);
                            $posLow  = strtolower((string)$desig);
                            $isMktStaff = (
                                strpos($deptLow, 'marketing') !== false || strpos($posLow, 'marketing') !== false ||
                                strpos($deptLow, 'proposal') !== false  || strpos($posLow, 'proposal') !== false ||
                                strpos($deptLow, 'crm') !== false       || strpos($posLow, 'crm') !== false ||
                                strpos($nameLow, 'kayla') !== false     || strpos($nameLow, 'angel') !== false ||
                                strpos($nameLow, 'beyonce') !== false   || strpos($nameLow, 'sheila') !== false ||
                                strpos($nameLow, 'monica') !== false    || strpos($nameLow, 'kenneth') !== false
                            );
                            $aclHelper = __DIR__ . '/access_control_helper.php';
                            if (file_exists($aclHelper)) {
                                require_once $aclHelper;
                                if (function_exists('kmc_acl_can_access')) {
                                    $aclAllowed = kmc_acl_can_access($pdo, (int)$dbUser['id'], 'marketing', $role, (string)$team, (string)$desig);
                                    if (!$aclAllowed && !$isMktStaff) {
                                        return ['ok' => false, 'error' => "Access Denied: Your account ({$name}) is not authorized for the Marketing & Proposal Pipeline. Contact a Level 1 Admin."];
                                    }
                                    $isMktStaff = $aclAllowed || $isMktStaff;
                                }
                            }
                            if (!$isMktStaff) {
                                return ['ok' => false, 'error' => "Access Denied: Your account ({$name}) is not assigned to the Marketing & Proposal Pipeline. Contact a Level 1 Admin."];
                            }
                        }

                        $_SESSION['kmc_auth_' . $sysKey] = [
                            'id'          => (int)$dbUser['id'],
                            'code'        => $code,
                            'name'        => $name,
                            'email'       => $dbUser['email'],
                            'role'        => $ecoRole,
                            'team'        => $team,
                            'designation' => $desig,
                            'system'      => $sysKey,
                            'login_at'    => date('Y-m-d H:i:s'),
                        ];
                        $_SESSION['user'] = [
                            'id'          => (int)$dbUser['id'],
                            'employee_id' => (int)($dbUser['employee_id'] ?? $dbUser['id']),
                            'email'       => $dbUser['email'],
                            'name'        => $name,
                            'role'        => $role,
                            'code'        => $code,
                            'department'  => $team,
                            'position'    => $desig,
                            'team'        => $team,
                            'designation' => $desig,
                            'must_change_password' => !empty($dbUser['must_change_password']),
                        ];
                        return ['ok' => true, 'user' => $_SESSION['kmc_auth_' . $sysKey]];
                    }
                    return ['ok' => false, 'error' => 'Invalid password.'];
                }
            } catch (Throwable $e) {}
        }
    }

    // 2. FALLBACK AUTHENTICATION: Ecosystem Core state roster
    $state = kmc_get_state();
    foreach ($state['staff'] as $member) {
        if (strtolower($member['email']) === $emailClean || strtolower($member['code']) === $emailClean) {
            if (password_verify($password, $member['password_hash']) || $password === ($member['password_Plain'] ?? '')) {
                if (!in_array($sysKey, $member['allowed_systems'] ?? [], true) && $member['role'] !== 'owner') {
                    $cat = kmc_systems_catalog();
                    $sysName = $cat[$sysKey]['name'] ?? strtoupper($sysKey);
                    return ['ok' => false, 'error' => "Access Denied: Your account ({$member['name']}) has not been granted access to [{$sysName}] by the Owner/Admin."];
                }
                $_SESSION['kmc_auth_' . $sysKey] = [
                    'id' => $member['id'],
                    'code' => $member['code'],
                    'name' => $member['name'],
                    'email' => $member['email'],
                    'role' => $member['role'],
                    'team' => $member['team'],
                    'designation' => $member['designation'],
                    'system' => $sysKey,
                    'login_at' => date('Y-m-d H:i:s')
                ];
                return ['ok' => true, 'user' => $_SESSION['kmc_auth_' . $sysKey]];
            }
            return ['ok' => false, 'error' => 'Invalid password.'];
        }
    }
    return ['ok' => false, 'error' => 'Account not found. Use your KMC email or Employee ID (e.g. KMC-001).'];
}

function kmc_is_db_user_active(array $authUser): bool {
    if (!empty($_SESSION['tire_portal_user']) && ($_SESSION['tire_portal_user']['access_type'] ?? '') === 'Super_Admin') {
        return true;
    }
    if (!function_exists('kmc_pdo')) return true;
    $pdo = kmc_pdo();
    if (!($pdo instanceof PDO)) return true;
    try {
        $total = (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
        if ($total === 0) return true;
        $email = strtolower(trim((string)($authUser['email'] ?? '')));
        $uid   = (int)($authUser['id'] ?? 0);
        if ($email !== '') {
            $st = $pdo->prepare('SELECT is_active FROM users WHERE LOWER(email) = ? LIMIT 1');
            $st->execute([$email]);
            $row = $st->fetch();
            return (bool)($row && (int)$row['is_active'] === 1);
        }
        if ($uid > 0) {
            $st = $pdo->prepare('SELECT is_active FROM users WHERE id = ? LIMIT 1');
            $st->execute([$uid]);
            $row = $st->fetch();
            return (bool)($row && (int)$row['is_active'] === 1);
        }
    } catch (Throwable $e) {
        return true;
    }
    return true;
}

function kmc_force_logout_redirect(string $loginUrl = 'login.php?revoked=1'): void {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        @setcookie(session_name(), '', time() - 42000, $p['path'] ?? '/', $p['domain'] ?? '', !empty($p['secure']), !empty($p['httponly']));
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        @session_destroy();
    }
    header('Location: ' . $loginUrl);
    exit;
}

function kmc_require_system_login(string $sysKey): array {
    $sessKey = 'kmc_auth_' . $sysKey;

    // 1. Primary source of truth: active HRIS database user session ($_SESSION['user'])
    // Always sync $_SESSION[$sessKey] directly from $_SESSION['user'] so switching systems
    // NEVER displays a different or stale user, and strictly honors Admin Access Control.
    if (!empty($_SESSION['user']) && is_array($_SESSION['user'])) {
        if (!kmc_is_db_user_active($_SESSION['user'])) {
            kmc_force_logout_redirect();
        }
        $u = $_SESSION['user'];
        $email = strtolower(trim((string)($u['email'] ?? '')));
        $name  = strtolower(trim((string)($u['name'] ?? '')));
        $role  = strtolower(trim((string)($u['role'] ?? 'employee')));
        $dept  = strtolower(trim((string)($u['department'] ?? ($u['team'] ?? ''))));
        $pos   = strtolower(trim((string)($u['position'] ?? ($u['designation'] ?? ''))));

        $isHrisAdmin = ($role === 'admin' || $role === 'owner') || !empty($u['is_tire_dev']);
        $isHrisHr    = ($isHrisAdmin || $role === 'hr');

        // Check centralized Level 1 Access Control permissions (if available)
        $acAllowed = null;
        $acFile = __DIR__ . '/access_control_helper.php';
        if (is_file($acFile)) {
            require_once $acFile;
            if (function_exists('kmc_ac_load_store') && function_exists('kmc_ac_effective_apps')) {
                try {
                    $acPdo = kmc_pdo();
                    $acStore = kmc_ac_load_store($acPdo);
                    $eff = kmc_ac_effective_apps($u, $acStore);
                    if (array_key_exists($sysKey, $eff)) {
                        $acAllowed = !empty($eff[$sysKey]);
                    }
                } catch (Throwable $e) {
                    $acAllowed = null;
                }
            }
        }

        if ($isHrisAdmin || $sysKey === 'hris') {
            $allowed = true;
        } elseif ($acAllowed !== null) {
            $allowed = $acAllowed;
        } else {
            $isHrisMkt = ($sysKey === 'crm') && (
                strpos($dept, 'marketing') !== false || strpos($pos, 'marketing') !== false ||
                strpos($dept, 'proposal') !== false  || strpos($pos, 'proposal') !== false ||
                strpos($dept, 'crm') !== false       || strpos($pos, 'crm') !== false ||
                strpos($name, 'kayla') !== false     || strpos($name, 'angel') !== false ||
                strpos($name, 'beyonce') !== false   || strpos($name, 'sheila') !== false ||
                strpos($name, 'monica') !== false    || strpos($name, 'kenneth') !== false
            );
            $isHrisBilling = ($sysKey === 'billing');
            $isHrisPayroll = ($sysKey === 'payroll' && $isHrisHr);
            $allowed = ($isHrisMkt || $isHrisBilling || $isHrisPayroll);
        }

        if ($allowed) {
            $_SESSION[$sessKey] = [
                'id'          => (int)($u['id'] ?? 0),
                'employee_id' => (int)($u['employee_id'] ?? 0),
                'code'        => (string)($u['code'] ?? ''),
                'name'        => (string)($u['name'] ?? $email),
                'email'       => (string)($u['email'] ?? ''),
                'role'        => $isHrisAdmin ? 'owner' : ($role === 'hr' ? 'leader' : 'member'),
                'team'        => (string)($u['department'] ?? ($u['team'] ?? ($sysKey === 'crm' ? 'Marketing Team' : 'Operations'))),
                'designation' => (string)($u['position'] ?? ($u['designation'] ?? 'Staff')),
                'is_tire_dev' => !empty($u['is_tire_dev']),
                'system'      => $sysKey,
                'login_at'    => $_SESSION[$sessKey]['login_at'] ?? date('Y-m-d H:i:s'),
            ];
            return $_SESSION[$sessKey];
        }

        // User is logged into HRIS but NOT permitted to access this system -> revoke stale session & redirect to Portal Hub
        unset($_SESSION[$sessKey]);
        $portalUrl = '../Human%20Resources%20Information%20System/portal_select.php?denied=' . urlencode($sysKey);
        header('Location: ' . $portalUrl);
        exit;
    }

    // 2. Standalone system session (when logged in directly without HRIS $_SESSION['user'])
    if (!empty($_SESSION[$sessKey])) {
        if (!kmc_is_db_user_active($_SESSION[$sessKey])) {
            kmc_force_logout_redirect();
        }
        return $_SESSION[$sessKey];
    }

    unset($_SESSION[$sessKey]);
    header('Location: login.php');
    exit;
}

function kmc_initials(string $name): string {
    $parts = explode(' ', trim($name));
    $init = '';
    foreach (array_slice($parts, 0, 2) as $p) {
        if ($p !== '') $init .= strtoupper($p[0]);
    }
    return $init ?: 'KM';
}
