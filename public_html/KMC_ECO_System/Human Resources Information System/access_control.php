<?php
declare(strict_types=1);

require __DIR__ . '/config.php';
if (file_exists(__DIR__ . '/../shared/ecosystem_core.php')) {
    require_once __DIR__ . '/../shared/ecosystem_core.php';
}
require_once __DIR__ . '/../shared/access_control_helper.php';

$pdo = db();
$appsCatalog = kmc_ac_apps_catalog();
$store = kmc_ac_load_store($pdo);

$isTireBridge = !empty($_SESSION['tire_portal_user']) && is_array($_SESSION['tire_portal_user']);
if ($isTireBridge) {
    $tu = $_SESSION['tire_portal_user'];
    $isTireSuper = (($tu['access_type'] ?? '') === 'Super_Admin');
    $u = [
        'id'         => (int)($tu['central_user_id'] ?? 0),
        'name'       => (string)($tu['name'] ?? 'Company Admin'),
        'email'      => (string)($tu['email'] ?? ''),
        'role'       => $isTireSuper ? 'admin' : ((strtolower((string)($tu['role'] ?? '')) === 'admin') ? 'hr' : 'employee'),
        'department' => (string)($tu['company_name'] ?? 'Inventory'),
        'position'   => (string)($tu['branch_name'] ?? 'Admin'),
    ];
    $isSuperAdmin   = $isTireSuper;
    $isCompanyAdmin = !$isSuperAdmin && (strtolower((string)($tu['role'] ?? '')) === 'admin');
    $myCompanyKey   = $isSuperAdmin ? 'kmc_main' : (string)($tu['company_key'] ?? 'sun_maru');
} else {
    $u = require_login();
    if (!empty($u['must_change_password'])) {
        header('Location: change_password.php');
        exit;
    }
    $myCompanyKey   = kmc_ac_user_company_key((int)($u['id'] ?? 0), $store);
    $isSuperAdmin   = is_admin($u) && ($myCompanyKey === 'kmc_main');
    $isCompanyAdmin = !$isSuperAdmin && (is_admin($u) || is_hr($u));
}

// STRICT ACCESS GUARD: Allow Level 1 Super Admin (Full) OR Company Admin (Scoped to own company Staff only)
if (!$isSuperAdmin && !$isCompanyAdmin) {
    http_response_code(403);
    ?><!doctype html>
    <html lang="en">
    <head>
      <meta charset="utf-8">
      <meta name="viewport" content="width=device-width, initial-scale=1">
      <title>403 Access Denied — KMC Ecosystem</title>
      <style>
        body { font-family: "Segoe UI", Arial, sans-serif; background: #f4f6fa; color: #0f172a; display: flex; align-items: center; justify-content: center; min-height: 100vh; margin: 0; }
        .box { background: #fff; border: 1px solid #e2e8f0; border-radius: 16px; max-width: 460px; padding: 32px; text-align: center; box-shadow: 0 12px 32px rgba(15,23,42,0.08); }
        h1 { font-size: 20px; color: #b91c1c; margin: 0 0 10px; }
        p { font-size: 14px; color: #475569; line-height: 1.6; margin: 0 0 22px; }
        a { display: inline-block; background: #0B132B; color: #fff; text-decoration: none; font-weight: 700; padding: 10px 20px; border-radius: 10px; font-size: 14px; }
      </style>
    </head>
    <body>
      <div class="box">
        <h1>Access Restricted — Administrator Only</h1>
        <p>Your account (<b><?=e($u['email'] ?? '')?></b>) does not have Administrator privileges required to manage Access Control.</p>
        <a href="portal_select.php">&larr; Return to Portal Hub</a>
      </div>
    </body>
    </html><?php
    exit;
}

// Determine allowed company keys for this administrator
if ($isSuperAdmin) {
    $allowedCompanyKeys = array_keys($store['companies']);
} elseif ($isTireBridge && $myCompanyKey === 'all_tire') {
    $allowedCompanyKeys = array_values(array_filter(['sun_maru', 'marpe_logistics', 'cmr8'], fn($k) => isset($store['companies'][$k])));
} else {
    $allowedCompanyKeys = isset($store['companies'][$myCompanyKey]) ? [$myCompanyKey] : [];
}
$allowedCompaniesMap = [];
foreach ($allowedCompanyKeys as $akComp) {
    if (isset($store['companies'][$akComp])) {
        $allowedCompaniesMap[$akComp] = $store['companies'][$akComp];
    }
}

// Allowed apps catalog strictly scoped to the admin's managed companies
$allowedAppsCatalog = [];
if ($isSuperAdmin) {
    $allowedAppsCatalog = $appsCatalog;
} else {
    foreach ($appsCatalog as $ak => $appDef) {
        foreach ($allowedCompaniesMap as $cDef) {
            if (!empty($cDef['apps'][$ak])) {
                $allowedAppsCatalog[$ak] = $appDef;
                break;
            }
        }
    }
}

// Helper: verify if current admin is permitted to manage target user ID
$canManageTargetUser = function(int $targetUid) use ($isSuperAdmin, $allowedCompanyKeys, $pdo, $store): bool {
    if ($isSuperAdmin) return true;
    if ($targetUid <= 0) return false;
    $tComp = kmc_ac_user_company_key($targetUid, $store);
    if (!in_array($tComp, $allowedCompanyKeys, true)) return false;
    $stRole = $pdo->prepare('SELECT role FROM users WHERE id = ? LIMIT 1');
    $stRole->execute([$targetUid]);
    $tRole = (string)($stRole->fetchColumn() ?: '');
    // Company Admins can only manage Staff ('employee') accounts under their company
    return ($tRole === 'employee');
};

$flash = null;
$flashType = 'success';

// Handle POST Actions (CSRF-Protected)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = (string)($_POST['csrf'] ?? '');
    if (!hash_equals(csrf(), $token)) {
        $flash = 'Invalid security token. Please refresh and try again.';
        $flashType = 'error';
    } else {
        $action = (string)($_POST['ac_action'] ?? '');

        try {
            if ($action === 'add_company') {
                if (!$isSuperAdmin) {
                    throw new RuntimeException('Access Denied: Only Level 1 Super Admin can add new companies.');
                }
                $compName = trim((string)($_POST['company_name'] ?? ''));
                $compCode = strtoupper(trim((string)($_POST['company_code'] ?? '')));
                if ($compName === '') {
                    $flash = 'Company Name is required.';
                    $flashType = 'error';
                } else {
                    $slug = strtolower(preg_replace('/[^a-zA-Z0-9]+/', '_', $compName) ?? '');
                    $slug = trim($slug, '_');
                    if ($slug === '') $slug = 'company_' . time();
                    if (isset($store['companies'][$slug])) {
                        $slug .= '_' . substr((string)time(), -4);
                    }
                    if ($compCode === '') {
                        $compCode = strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $compName) ?? 'CO', 0, 8));
                    }
                    $newApps = [];
                    foreach (array_keys($appsCatalog) as $ak) {
                        $newApps[$ak] = !empty($_POST['apps'][$ak]);
                    }
                    $store['companies'][$slug] = [
                        'key'        => $slug,
                        'name'       => $compName,
                        'code'       => $compCode,
                        'is_active'  => true,
                        'apps'       => $newApps,
                        'updated_at' => date('Y-m-d H:i:s'),
                    ];
                    kmc_ac_save_store($pdo, $store);
                    audit((int)$u['id'], 'created_company_access', 'company', $slug, "Added company {$compName} ({$compCode})");
                    $flash = "Company \"{$compName}\" added successfully.";
                }
            } elseif ($action === 'save_company') {
                if (!$isSuperAdmin) {
                    throw new RuntimeException('Access Denied: Only Level 1 Super Admin can modify company application settings.');
                }
                $cKey = (string)($_POST['company_key'] ?? '');
                if (isset($store['companies'][$cKey])) {
                    $compName = trim((string)($_POST['company_name'] ?? $store['companies'][$cKey]['name']));
                    $compCode = strtoupper(trim((string)($_POST['company_code'] ?? $store['companies'][$cKey]['code'])));
                    $isActive = !empty($_POST['is_active']);
                    $compApps = [];
                    foreach (array_keys($appsCatalog) as $ak) {
                        $compApps[$ak] = !empty($_POST['apps'][$ak]);
                    }
                    $store['companies'][$cKey]['name'] = $compName !== '' ? $compName : $store['companies'][$cKey]['name'];
                    $store['companies'][$cKey]['code'] = $compCode !== '' ? $compCode : $store['companies'][$cKey]['code'];
                    $store['companies'][$cKey]['is_active'] = $isActive;
                    $store['companies'][$cKey]['apps'] = $compApps;
                    $store['companies'][$cKey]['updated_at'] = date('Y-m-d H:i:s');
                    kmc_ac_save_store($pdo, $store);
                    audit((int)$u['id'], 'updated_company_access', 'company', $cKey, "Updated app access for {$store['companies'][$cKey]['name']} (active=" . ($isActive ? '1' : '0') . ')');
                    $flash = "Saved app permissions for \"{$store['companies'][$cKey]['name']}\".";
                }
            } elseif ($action === 'create_account') {
                $fullName = trim((string)($_POST['full_name'] ?? ''));
                $empCode  = strtoupper(trim((string)($_POST['employee_code'] ?? '')));
                $email    = strtolower(trim((string)($_POST['email'] ?? '')));
                $dept     = trim((string)($_POST['department'] ?? 'Accounting Department')) ?: 'Accounting Department';
                $position = trim((string)($_POST['position'] ?? 'Team Member')) ?: 'Team Member';
                $role     = (string)($_POST['role'] ?? 'employee');
                $cKey     = (string)($_POST['company_key'] ?? 'kmc_main');
                $newPass  = trim((string)($_POST['new_password'] ?? ''));
                $mustChg  = !empty($_POST['must_change_password']) ? 1 : 0;

                if (!in_array($role, ['admin', 'hr', 'employee'], true)) $role = 'employee';
                if (!isset($store['companies'][$cKey])) $cKey = $allowedCompanyKeys[0] ?? 'kmc_main';

                // Company Admin restriction: can ONLY create Staff ('employee') accounts under their own company
                if (!$isSuperAdmin) {
                    $role = 'employee';
                    if (!in_array($cKey, $allowedCompanyKeys, true)) {
                        throw new RuntimeException('Access Denied: You can only create staff accounts under your assigned company.');
                    }
                }

                if ($fullName === '' || $empCode === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    $flash = 'Full Name, Employee Code, and a valid Email Address are required.';
                    $flashType = 'error';
                } else {
                    if ($newPass === '') {
                        $newPass = 'KMC-' . date('Y') . '-' . strtoupper(bin2hex(random_bytes(3)));
                    }
                    $pdo->beginTransaction();
                    $pdo->prepare('INSERT INTO users (email, password_hash, role, is_active, must_change_password) VALUES (?, ?, ?, 1, ?)')
                        ->execute([$email, password_hash($newPass, PASSWORD_DEFAULT), $role, $mustChg]);
                    $newUid = (int)$pdo->lastInsertId();

                    $pdo->prepare('
                        INSERT INTO employees (
                            user_id, employee_code, full_name, civil_status, email,
                            date_hired, employment_status, position, department, supervisor, work_schedule
                        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                    ')->execute([
                        $newUid, $empCode, $fullName, 'Single', $email,
                        date('Y-m-d'), 'Regular', $position, $dept, 'Kenneth Castillo', 'Monday–Friday, 8:00 AM–5:00 PM',
                    ]);
                    $pdo->commit();

                    $customApps = [];
                    foreach (array_keys($appsCatalog) as $ak) {
                        $customApps[$ak] = isset($allowedAppsCatalog[$ak]) && !empty($_POST['create_apps'][$ak]);
                    }
                    $mode = (($_POST['access_mode'] ?? 'role_default') === 'custom') ? 'custom' : 'role_default';
                    if (!$isSuperAdmin) {
                        // Auto-assign the company's enabled apps for Company Admin created staff
                        $mode = 'custom';
                        $compEnabled = $store['companies'][$cKey]['apps'] ?? [];
                        foreach (array_keys($appsCatalog) as $ak) {
                            $customApps[$ak] = !empty($compEnabled[$ak]);
                        }
                    }
                    $store['user_access'][(string)$newUid] = [
                        'company_key' => $cKey,
                        'mode'        => $mode,
                        'apps'        => $customApps,
                        'updated_by'  => (string)($u['email'] ?? 'admin'),
                        'updated_at'  => date('Y-m-d H:i:s'),
                    ];
                    kmc_ac_save_store($pdo, $store);

                    // Auto-sync into Tire Inventory DB if created under Sun Maru / Marpe / CMR8
                    if (in_array($cKey, ['sun_maru', 'marpe_logistics', 'cmr8'], true)) {
                        try {
                            $hostLow = strtolower($_SERVER['HTTP_HOST'] ?? 'localhost');
                            $isLoc = in_array($hostLow, ['localhost', '127.0.0.1', '::1'], true) || strpos($hostLow, 'localhost:') === 0;
                            $tDb   = $isLoc ? 'tax_accounting_inventory' : (getenv('DB_NAME') ?: 'u893272946_KMC_DB_Tire');
                            $tUser = $isLoc ? 'root' : (getenv('DB_USER') ?: 'u893272946_KMC_Tire');
                            $tPass = $isLoc ? '' : (getenv('DB_PASS') ?: 'Concrete.Pancake2026!');
                            $tPdo  = new PDO("mysql:host=127.0.0.1;dbname={$tDb};charset=utf8mb4", $tUser, $tPass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
                            $codeMap = ['sun_maru' => 'SUNMARU', 'marpe_logistics' => 'MARPE', 'cmr8' => 'CMR8'];
                            $stCid = $tPdo->prepare('SELECT id FROM companies WHERE UPPER(code) = ? LIMIT 1');
                            $stCid->execute([$codeMap[$cKey]]);
                            $tireCompId = (int)($stCid->fetchColumn() ?: 0);
                            if ($tireCompId > 0) {
                                $tRole = in_array($role, ['admin', 'hr'], true) ? 'Admin' : 'Staff';
                                $tAcc  = in_array($role, ['admin', 'hr'], true) ? 'Company_Admin' : 'Full_Access';
                                $stExists = $tPdo->prepare('SELECT id FROM users WHERE LOWER(username) = LOWER(?) OR LOWER(email) = LOWER(?) LIMIT 1');
                                $stExists->execute([$email, $email]);
                                $existTid = (int)($stExists->fetchColumn() ?: 0);
                                if ($existTid > 0) {
                                    $tPdo->prepare("UPDATE users SET name = ?, email = ?, password = ?, role = ?, access_type = ?, company_id = ?, status = 'Active' WHERE id = ?")
                                        ->execute([$fullName, $email, password_hash($newPass, PASSWORD_DEFAULT), $tRole, $tAcc, $tireCompId, $existTid]);
                                } else {
                                    $tPdo->prepare("INSERT INTO users (name, username, email, password, role, access_type, company_id, branch_id, status) VALUES (?, ?, ?, ?, ?, ?, ?, NULL, 'Active')")
                                        ->execute([$fullName, $email, $email, password_hash($newPass, PASSWORD_DEFAULT), $tRole, $tAcc, $tireCompId]);
                                }
                            }
                        } catch (Throwable $eTire) {}
                    }

                    // Auto-sync into Payroll if present
                    if (file_exists(__DIR__ . '/../KMC_Payroll/payroll_engine.php')) {
                        try {
                            require_once __DIR__ . '/../KMC_Payroll/payroll_engine.php';
                            $pStore = kmc_payroll_load_store();
                            kmc_payroll_save_store($pStore);
                        } catch (Throwable $ePay) {}
                    }

                    audit((int)$u['id'], 'created', 'user', (string)$newUid, "Created account {$empCode} ({$fullName}, {$email}, role={$role}, company={$cKey})");
                    $flash = "Account created for {$fullName} ({$email}) — Initial Password: {$newPass}";
                }
            } elseif ($action === 'save_user_access') {
                $targetUid = (int)($_POST['user_id'] ?? 0);
                $newRole   = (string)($_POST['role'] ?? 'employee');
                $newActive = !empty($_POST['is_active']) ? 1 : 0;
                $cKey      = (string)($_POST['company_key'] ?? 'kmc_main');
                $mode      = (($_POST['access_mode'] ?? 'custom') === 'role_default') ? 'role_default' : 'custom';

                if (!in_array($newRole, ['admin', 'hr', 'employee'], true)) $newRole = 'employee';
                if (!isset($store['companies'][$cKey])) $cKey = $allowedCompanyKeys[0] ?? 'kmc_main';

                if (!$isSuperAdmin) {
                    if (!$canManageTargetUser($targetUid) || !in_array($cKey, $allowedCompanyKeys, true)) {
                        throw new RuntimeException('Access Denied: You can only manage staff accounts under your assigned company.');
                    }
                    $newRole = 'employee'; // Company Admin cannot elevate staff to Admin/HR
                }

                if ($targetUid === (int)$u['id'] && ($newRole !== 'admin' || $newActive !== 1)) {
                    $flash = 'Self-lockout protection: You cannot demote or deactivate your own currently signed-in Level 1 Admin account.';
                    $flashType = 'error';
                } elseif ($targetUid > 0) {
                    $pdo->prepare('UPDATE users SET role = ?, is_active = ? WHERE id = ?')
                        ->execute([$newRole, $newActive, $targetUid]);

                    $userApps = [];
                    foreach (array_keys($appsCatalog) as $ak) {
                        $userApps[$ak] = !empty($_POST['user_apps'][$ak]);
                    }

                    $store['user_access'][(string)$targetUid] = [
                        'company_key' => $cKey,
                        'mode'        => $mode,
                        'apps'        => $userApps,
                        'updated_by'  => (string)($u['email'] ?? 'admin'),
                        'updated_at'  => date('Y-m-d H:i:s'),
                    ];
                    kmc_ac_save_store($pdo, $store);
                    audit((int)$u['id'], 'updated_user_access', 'user', (string)$targetUid, "role={$newRole}, active={$newActive}, company={$cKey}, mode={$mode}");
                    $flash = "Updated access permissions for User #{$targetUid} ({$store['companies'][$cKey]['name']}).";
                }
            } elseif ($action === 'save_user_profile') {
                $targetUid = (int)($_POST['user_id'] ?? 0);
                if (!$canManageTargetUser($targetUid)) {
                    throw new RuntimeException('Access Denied: You can only update staff profiles under your assigned company.');
                }
                $fullName  = trim((string)($_POST['full_name'] ?? ''));
                $email     = strtolower(trim((string)($_POST['email'] ?? '')));
                $empCode   = trim((string)($_POST['employee_code'] ?? ''));
                $dept      = trim((string)($_POST['department'] ?? ''));
                $position  = trim((string)($_POST['position'] ?? ''));
                $empStatus = trim((string)($_POST['employment_status'] ?? 'Regular'));

                if ($targetUid < 1 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    $flash = 'A valid Email Address is required to update account info.';
                    $flashType = 'error';
                } else {
                    $pdo->beginTransaction();
                    $pdo->prepare('UPDATE users SET email = ? WHERE id = ?')->execute([$email, $targetUid]);
                    $empExists = $pdo->prepare('SELECT id FROM employees WHERE user_id = ? LIMIT 1');
                    $empExists->execute([$targetUid]);
                    $eid = (int)$empExists->fetchColumn();
                    if ($eid > 0) {
                        $pdo->prepare('UPDATE employees SET full_name = ?, email = ?, employee_code = ?, department = ?, position = ?, employment_status = ? WHERE id = ?')
                            ->execute([$fullName !== '' ? $fullName : $email, $email, $empCode !== '' ? $empCode : null, $dept !== '' ? $dept : null, $position !== '' ? $position : null, $empStatus !== '' ? $empStatus : 'Regular', $eid]);
                    } else {
                        $pdo->prepare('INSERT INTO employees (user_id, employee_code, full_name, email, department, position, employment_status, date_hired) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
                            ->execute([$targetUid, $empCode !== '' ? $empCode : ('KMC-U' . $targetUid), $fullName !== '' ? $fullName : $email, $email, $dept ?: 'Operations', $position ?: 'Staff', $empStatus ?: 'Regular', date('Y-m-d')]);
                    }
                    $pdo->commit();
                    if ($targetUid === (int)$u['id']) {
                        $_SESSION['user']['email'] = $email;
                        if ($fullName !== '') $_SESSION['user']['name'] = $fullName;
                    }
                    audit((int)$u['id'], 'updated_account_profile', 'user', (string)$targetUid, "Updated profile/email={$email}, code={$empCode}, dept={$dept}");
                    $flash = "Saved account & profile details for {$fullName} ({$email}).";
                }
            } elseif ($action === 'reset_user_password') {
                $targetUid = (int)($_POST['user_id'] ?? 0);
                if (!$canManageTargetUser($targetUid)) {
                    throw new RuntimeException('Access Denied: You can only reset passwords for staff under your assigned company.');
                }
                $newPass   = trim((string)($_POST['new_password'] ?? ''));
                $mustChg   = !empty($_POST['must_change_password']) ? 1 : 0;

                if ($targetUid < 1) {
                    $flash = 'Invalid user selected.';
                    $flashType = 'error';
                } else {
                    if ($newPass === '') {
                        $newPass = 'KMC-' . date('Y') . '-' . strtoupper(bin2hex(random_bytes(3)));
                    }
                    $pdo->prepare('UPDATE users SET password_hash = ?, must_change_password = ?, reset_token_hash = NULL, reset_expires_at = NULL WHERE id = ?')
                        ->execute([password_hash($newPass, PASSWORD_DEFAULT), $mustChg, $targetUid]);
                    audit((int)$u['id'], 'admin_password_reset', 'user', (string)$targetUid, 'Password updated via Access Control (must_change=' . $mustChg . ')');
                    $flash = "Password updated for User #{$targetUid}. New Password: {$newPass}" . ($mustChg ? ' (Will be required to change on next login)' : '');
                }
            } elseif ($action === 'security_quick_action') {
                $targetUid = (int)($_POST['user_id'] ?? 0);
                if (!$canManageTargetUser($targetUid)) {
                    throw new RuntimeException('Access Denied: You can only perform security actions for staff under your assigned company.');
                }
                $subAction = (string)($_POST['sub_action'] ?? '');

                if ($targetUid > 0) {
                    if ($subAction === 'force_pw_change') {
                        $pdo->prepare('UPDATE users SET must_change_password = 1 WHERE id = ?')->execute([$targetUid]);
                        audit((int)$u['id'], 'force_password_change', 'user', (string)$targetUid, 'Flagged must_change_password=1');
                        $flash = "User #{$targetUid} will now be required to change their password on next login.";
                    } elseif ($subAction === 'clear_pw_flag') {
                        $pdo->prepare('UPDATE users SET must_change_password = 0 WHERE id = ?')->execute([$targetUid]);
                        audit((int)$u['id'], 'clear_password_change_flag', 'user', (string)$targetUid, 'Cleared must_change_password=0');
                        $flash = "Cleared forced password change flag for User #{$targetUid}.";
                    } elseif ($subAction === 'unlock_account') {
                        $pdo->prepare('UPDATE users SET is_active = 1, reset_token_hash = NULL, reset_expires_at = NULL WHERE id = ?')->execute([$targetUid]);
                        audit((int)$u['id'], 'unlock_account', 'user', (string)$targetUid, 'Activated account & cleared reset tokens');
                        $flash = "Account #{$targetUid} unlocked and set to Active.";
                    } elseif ($subAction === 'deactivate_account') {
                        if ($targetUid === (int)$u['id']) {
                            $flash = 'Self-lockout protection: You cannot deactivate your own active Level 1 Admin account.';
                            $flashType = 'error';
                        } else {
                            $pdo->prepare('UPDATE users SET is_active = 0 WHERE id = ?')->execute([$targetUid]);
                            audit((int)$u['id'], 'deactivate_account', 'user', (string)$targetUid, 'Deactivated user login (is_active=0)');
                            $flash = "Account #{$targetUid} has been deactivated and blocked from signing in.";
                        }
                    }
                }
            }
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $flash = ($e->getCode() === '23000')
                ? 'That email address or employee code already exists in the database.'
                : ('Database error: ' . $e->getMessage());
            $flashType = 'error';
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $flash = 'Action failed: ' . $e->getMessage();
            $flashType = 'error';
        }
    }
    $store = kmc_ac_load_store($pdo);
}

// Fetch logged-in admin display info
$empRow = null;
try {
    $st = $pdo->prepare('SELECT id, employee_code, full_name, department, position, profile_picture FROM employees WHERE user_id = ? LIMIT 1');
    $st->execute([(int)$u['id']]);
    $empRow = $st->fetch() ?: null;
} catch (Throwable $e) {}
$displayName  = $empRow['full_name'] ?? ($u['name'] ?? $u['email']);
$empId        = (int)($empRow['id'] ?? ($u['employee_id'] ?? 0));
$hasPhoto     = !empty($empRow['profile_picture']);
$avatarUrl    = $hasPhoto && $empId > 0 ? ('profile-photo.php?id=' . $empId . '&v=' . urlencode((string)$empRow['profile_picture'])) : '';
$userInitials = strtoupper(substr(trim((string)$displayName), 0, 1) ?: 'A');

// Fetch users joined with employees (Company Admin sees ONLY Staff under their allowed companies)
$rawUsers = $pdo->query("
    SELECT u.id, u.email, u.role, u.is_active, u.must_change_password, u.last_login_at,
           e.employee_code, e.full_name, e.department, e.position, e.employment_status
    FROM users u
    LEFT JOIN employees e ON e.user_id = u.id
    ORDER BY FIELD(u.role, 'admin', 'hr', 'employee'), u.id ASC
")->fetchAll();
$allUsers = [];
foreach ($rawUsers as $ru) {
    if ($isSuperAdmin) {
        $allUsers[] = $ru;
    } else {
        $ruComp = kmc_ac_user_company_key((int)$ru['id'], $store);
        if (($ru['role'] ?? '') === 'employee' && in_array($ruComp, $allowedCompanyKeys, true)) {
            $allUsers[] = $ru;
        }
    }
}

$cntL1 = 0; $cntL2 = 0; $cntL3 = 0; $cntActive = 0;
foreach ($allUsers as $row) {
    if (!empty($row['is_active'])) $cntActive++;
    if ($row['role'] === 'admin') $cntL1++;
    elseif ($row['role'] === 'hr') $cntL2++;
    else $cntL3++;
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
  <title>Access Control &amp; Account Maintenance (Level 1 Admin) — KMC Ecosystem</title>
  <style>
    *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
    body {
      font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
      background: #f4f6fa;
      color: #1e293b;
      min-height: 100vh;
      display: flex;
      overflow-x: clip;
    }
    .eco-sidebar {
      width: 255px; height: 100vh; position: sticky; top: 0; align-self: flex-start; overflow-y: auto;
      background: #0B132B; color: #E2E8F0;
      display: flex; flex-direction: column; flex-shrink: 0; padding: 18px 14px 14px;
      border-right: 1px solid rgba(255,255,255,0.08); box-shadow: 2px 0 16px rgba(0,0,0,0.18);
    }
    .eco-brand {
      display: flex; align-items: center; gap: 11px; padding: 6px 6px 16px;
      border-bottom: 1px solid rgba(255,255,255,0.08); margin-bottom: 14px; text-decoration: none;
    }
    .eco-brand img { height: 42px; width: auto; object-fit: contain; flex-shrink: 0; }
    .eco-brand-title { font-size: 14px; font-weight: 800; color: #fff; letter-spacing: 0.4px; line-height: 1.15; }
    .eco-brand-mod { font-size: 11px; font-weight: 800; letter-spacing: 0.6px; color: #F59E0B; text-transform: uppercase; display: block; margin-top: 2px; }
    .eco-brand-sub { font-size: 10px; font-weight: 500; color: #94A3B8; display: block; margin-top: 1px; }
    .eco-nav { display: flex; flex-direction: column; gap: 4px; flex: 1; }
    .eco-nav a {
      display: flex; align-items: center; gap: 12px; padding: 11px 14px; border-radius: 10px;
      color: #cbd5e1; text-decoration: none; font-size: 13.5px; font-weight: 600; transition: background 0.15s ease, color 0.15s ease;
    }
    .eco-nav a svg { width: 18px; height: 18px; fill: currentColor; flex-shrink: 0; }
    .eco-nav a:hover { background: rgba(255,255,255,0.06); color: #fff; }
    .eco-nav a.active { background: #1D4ED8; color: #fff; font-weight: 700; box-shadow: 0 4px 14px rgba(29,78,216,0.4); }
    .nav-pill-l1 {
      margin-left: auto; font-size: 9px; font-weight: 800; text-transform: uppercase;
      background: rgba(250,204,21,0.18); color: #FDE047; border: 1px solid rgba(250,204,21,0.35);
      padding: 1px 6px; border-radius: 999px;
    }
    .side-bottom { margin-top: auto; padding-top: 14px; border-top: 1px solid rgba(255,255,255,0.08); display: flex; flex-direction: column; gap: 10px; }
    .user-mini { display: flex; align-items: center; gap: 10px; padding: 10px; background: rgba(255,255,255,0.05); border: 1px solid rgba(255,255,255,0.09); border-radius: 10px; }
    .user-mini .avatar { width: 38px; height: 38px; border-radius: 50%; background: #1D4ED8; color: #fff; font-weight: 800; font-size: 14px; display: grid; place-items: center; overflow: hidden; flex-shrink: 0; }
    .user-mini b { font-size: 12.5px; color: #fff; display: block; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .user-mini small { font-size: 10.5px; color: #94a3b8; display: block; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .logout {
      display: flex; align-items: center; justify-content: center; gap: 8px; width: 100%; padding: 9px 12px;
      border-radius: 8px; background: rgba(239,68,68,0.14); color: #fca5a5; text-decoration: none;
      font-size: 12.5px; font-weight: 700; border: 1px solid rgba(239,68,68,0.3); transition: background 0.15s ease;
    }
    .logout:hover { background: rgba(239,68,68,0.24); color: #fff; }

    .eco-main { flex: 1; min-width: 0; display: flex; flex-direction: column; }
    .eco-topbar {
      height: 64px; background: #fff; border-bottom: 1px solid #e2e8f0; padding: 0 32px;
      display: flex; align-items: center; justify-content: space-between; gap: 16px;
    }
    .eco-topbar-title { font-size: 18px; font-weight: 800; color: #0B132B; display: flex; align-items: center; gap: 10px; }
    .l1-badge { font-size: 11px; font-weight: 800; background: #DBEAFE; color: #1E3A8A; padding: 3px 10px; border-radius: 999px; }
    .eco-canvas { padding: 24px 28px 48px; max-width: 1380px; width: 100%; }

    .flash { padding: 12px 16px; border-radius: 10px; font-size: 13.5px; font-weight: 600; margin-bottom: 18px; }
    .flash.success { background: #ECFDF5; border: 1px solid #86EFAC; color: #065F46; }
    .flash.error { background: #FEF2F2; border: 1px solid #FCA5A5; color: #991B1B; }

    .kpi-grid { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 14px; margin-bottom: 22px; }
    .kpi { background: #fff; border: 1px solid #e2e8f0; border-radius: 12px; padding: 16px 18px; box-shadow: 0 2px 6px rgba(15,23,42,0.03); }
    .kpi small { font-size: 11px; font-weight: 700; color: #64748B; text-transform: uppercase; letter-spacing: 0.4px; }
    .kpi strong { display: block; font-size: 24px; font-weight: 800; color: #0B132B; margin-top: 4px; }
    .kpi span { font-size: 11.5px; color: #475569; }

    .card { background: #fff; border: 1px solid #e2e8f0; border-radius: 14px; padding: 20px 22px; margin-bottom: 22px; box-shadow: 0 3px 12px rgba(15,23,42,0.04); }
    .card-head { display: flex; align-items: center; justify-content: space-between; gap: 14px; margin-bottom: 16px; flex-wrap: wrap; }
    .card-head h2 { font-size: 16px; font-weight: 800; color: #0B132B; }
    .card-head p { font-size: 12.5px; color: #64748B; margin-top: 2px; }

    .table-wrap { overflow-x: auto; }
    table { width: 100%; border-collapse: collapse; font-size: 13px; }
    th { background: #0B132B; color: #fff; text-align: left; padding: 11px 12px; font-size: 11.5px; font-weight: 700; white-space: nowrap; }
    th.c, td.c { text-align: center; }
    th.r, td.r { text-align: right; }
    td { padding: 11px 12px; border-bottom: 1px solid #e2e8f0; vertical-align: middle; }
    tr:hover td { background: #F8FAFC; }

    input[type="text"], input[type="email"], input[type="password"], select {
      border: 1px solid #cbd5e1; border-radius: 8px; padding: 7px 10px; font-size: 13px; color: #0f172a; background: #fff;
    }
    input[type="checkbox"] { width: 16px; height: 16px; accent-color: #2563EB; cursor: pointer; }

    .btn {
      display: inline-flex; align-items: center; justify-content: center; gap: 6px; padding: 7px 14px; border-radius: 8px;
      border: none; cursor: pointer; font-size: 12.5px; font-weight: 700; text-decoration: none; transition: 0.15s ease;
    }
    .btn-primary { background: #2563EB; color: #fff; }
    .btn-primary:hover { background: #1D4ED8; }
    .btn-dark { background: #0B132B; color: #fff; }
    .btn-dark:hover { background: #1E293B; }
    .btn-danger { background: #DC2626; color: #fff; }
    .btn-danger:hover { background: #B91C1C; }
    .btn-amber { background: #D97706; color: #fff; }
    .btn-amber:hover { background: #B45309; }
    .btn-emerald { background: #059669; color: #fff; }
    .btn-emerald:hover { background: #047857; }
    .btn-ghost { background: #F1F5F9; color: #334155; border: 1px solid #CBD5E1; }
    .btn-ghost:hover { background: #E2E8F0; }
    .btn-sm { padding: 5px 10px; font-size: 11.5px; }

    .pill { display: inline-flex; align-items: center; padding: 2px 9px; border-radius: 999px; font-size: 11px; font-weight: 700; white-space: nowrap; }
    .pill-l1 { background: #DBEAFE; color: #1E3A8A; }
    .pill-l2 { background: #FEF3C7; color: #92400E; }
    .pill-l3 { background: #F1F5F9; color: #475569; }
    .pill-on { background: #DCFCE7; color: #166534; }
    .pill-off { background: #FEE2E2; color: #991B1B; }
    .pill-custom { background: #EDE9FE; color: #5B21B6; }

    .app-chips { display: flex; flex-wrap: wrap; gap: 5px; align-items: center; }
    .app-chip {
      display: inline-flex; align-items: center; padding: 2px 8px; border-radius: 6px;
      font-size: 11px; font-weight: 700; background: #EFF6FF; color: #1E40AF; border: 1px solid #BFDBFE;
    }
    .app-chip.muted { background: #F8FAFC; color: #64748B; border-color: #E2E8F0; }

    .filter-bar { display: flex; gap: 8px; align-items: center; flex-wrap: wrap; }
    .pager { display: flex; align-items: center; justify-content: space-between; margin-top: 14px; font-size: 12.5px; color: #64748B; flex-wrap: wrap; gap: 10px; }
    .pager-btns { display: flex; gap: 6px; align-items: center; }

    /* Modal Dialog */
    .modal-bg {
      display: none; position: fixed; inset: 0; background: rgba(11,19,43,0.55); z-index: 2000;
      align-items: center; justify-content: center; padding: 20px; backdrop-filter: blur(2px);
    }
    .modal-bg.open { display: flex; }
    .modal-box {
      background: #fff; border-radius: 16px; width: 100%; max-width: 680px; max-height: 92vh;
      overflow-y: auto; box-shadow: 0 24px 60px rgba(11,19,43,0.28); border: 1px solid #e2e8f0;
    }
    .modal-head {
      padding: 18px 22px; background: #0B132B; color: #fff; display: flex; align-items: center; justify-content: space-between;
      border-bottom: 3px solid #2563EB;
    }
    .modal-head h3 { font-size: 16px; font-weight: 800; }
    .modal-head small { display: block; font-size: 12px; color: #CBD5E1; margin-top: 2px; }
    .modal-close {
      background: rgba(255,255,255,0.12); border: none; color: #fff; width: 32px; height: 32px;
      border-radius: 8px; font-size: 18px; cursor: pointer; font-weight: 700;
    }
    .modal-close:hover { background: rgba(255,255,255,0.24); }
    .modal-tabs {
      display: flex; background: #F8FAFC; border-bottom: 1px solid #E2E8F0; padding: 0 22px; gap: 4px;
    }
    .modal-tab {
      background: transparent; border: none; border-bottom: 3px solid transparent; padding: 12px 14px;
      font-size: 12.5px; font-weight: 700; color: #64748B; cursor: pointer; transition: 0.15s ease;
    }
    .modal-tab:hover { color: #0B132B; }
    .modal-tab.active { color: #2563EB; border-bottom-color: #2563EB; }
    .tab-pane { display: none; }
    .tab-pane.active { display: block; }

    .modal-body { padding: 20px 22px; }
    .modal-foot {
      padding: 14px 22px; background: #F8FAFC; border-top: 1px solid #e2e8f0;
      display: flex; align-items: center; justify-content: flex-end; gap: 10px;
    }
    .form-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 14px; margin-bottom: 16px; }
    .field label { display: block; font-size: 12px; font-weight: 700; color: #334155; margin-bottom: 5px; }
    .field input[type="text"], .field input[type="email"], .field input[type="password"], .field select { width: 100%; }

    .apps-card-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; margin-top: 8px; }
    .app-toggle-card {
      display: flex; align-items: flex-start; gap: 10px; padding: 11px 12px; border-radius: 10px;
      border: 1px solid #CBD5E1; background: #F8FAFC; cursor: pointer; transition: all 0.15s ease;
    }
    .app-toggle-card:hover { border-color: #2563EB; background: #EFF6FF; }
    .app-toggle-card b { display: block; font-size: 13px; color: #0B132B; }
    .app-toggle-card small { display: block; font-size: 11px; color: #64748B; margin-top: 1px; }
    .app-quick-bar { display: flex; align-items: center; justify-content: space-between; margin-bottom: 6px; }

    .sec-box { background: #F8FAFC; border: 1px solid #E2E8F0; border-radius: 12px; padding: 14px 16px; margin-bottom: 14px; }
    .sec-box h4 { font-size: 13px; font-weight: 800; color: #0B132B; margin-bottom: 8px; }
    .sec-meta { display: flex; gap: 16px; flex-wrap: wrap; font-size: 12px; color: #475569; margin-bottom: 12px; }
    .quick-actions { display: flex; gap: 8px; flex-wrap: wrap; }

    .mobile-menu-btn {
      display: none; align-items: center; justify-content: center;
      width: 38px; height: 38px; border-radius: 9px; border: 1px solid #cbd5e1;
      background: #fff; color: #0B132B; font-size: 20px; cursor: pointer; flex-shrink: 0;
    }
    .mobile-menu-btn:hover { background: #f1f5f9; }
    .sidebar-close-btn {
      display: none; position: absolute; top: 14px; right: 12px;
      width: 32px; height: 32px; border-radius: 8px; border: 1px solid rgba(255,255,255,0.18);
      background: rgba(255,255,255,0.08); color: #fff; font-size: 20px; line-height: 1; cursor: pointer;
    }
    .sidebar-backdrop {
      display: none; position: fixed; inset: 0; background: rgba(11,19,43,0.55);
      z-index: 1090; backdrop-filter: blur(2px);
    }
    .sidebar-backdrop.open { display: block; }

    .table-wrap { overflow-x: auto; -webkit-overflow-scrolling: touch; width: 100%; }
    table { width: 100%; border-collapse: collapse; font-size: 13px; min-width: 680px; }

    @media all and (display-mode: standalone) {
      body { padding-top: env(safe-area-inset-top); -webkit-tap-highlight-color: transparent; overscroll-behavior-y: none; }
    }

    /* Tablet & Small Laptop (<= 1024px): Slide-out Sidebar Drawer */
    @media (max-width: 1024px) {
      .eco-sidebar {
        position: fixed; left: 0; top: 0; bottom: 0; z-index: 1100;
        transform: translateX(-100%); transition: transform 0.22s ease;
        width: 270px; max-width: 85vw;
      }
      .eco-sidebar.open { transform: translateX(0); }
      .mobile-menu-btn { display: inline-flex; }
      .sidebar-close-btn { display: inline-flex; align-items: center; justify-content: center; }
      .eco-topbar { height: auto; min-height: 60px; padding: 12px 18px; flex-wrap: wrap; gap: 10px; }
      .eco-canvas { padding: 18px 16px 40px; }
      .kpi-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    }

    /* Mobile Landscape & Portrait (<= 768px) */
    @media (max-width: 768px) {
      .eco-topbar { padding: 10px 14px; }
      .eco-topbar-title { font-size: 15.5px; flex-wrap: wrap; gap: 6px; flex: 1; min-width: 0; }
      .l1-badge { font-size: 10px; padding: 2px 8px; }
      .topbar-back-btn { padding: 6px 10px; font-size: 11.5px; white-space: nowrap; }
      .eco-canvas { padding: 14px 12px 36px; }
      .card { padding: 14px 14px; border-radius: 12px; margin-bottom: 16px; }
      .card-head { flex-direction: column; align-items: stretch; gap: 12px; }
      .card-head > .btn { width: 100%; }
      .filter-bar { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 8px; width: 100%; }
      .filter-bar #userSearchInput { grid-column: 1 / -1; width: 100% !important; min-height: 38px; }
      .filter-bar select { width: 100%; min-height: 38px; }
      .filter-bar .btn { grid-column: 1 / -1; width: 100%; min-height: 38px; }
      .form-grid, .apps-card-grid { grid-template-columns: 1fr; }
      .pager { flex-direction: column; align-items: stretch; text-align: center; }
      .pager-btns { justify-content: center; }
      .app-quick-bar { flex-wrap: wrap; gap: 8px; }
      th, td { padding: 9px 10px; font-size: 12.5px; }
      .modal-bg { padding: 10px; }
      .modal-box { max-height: 94vh; border-radius: 14px; }
      .modal-head { padding: 14px 16px; }
      .modal-head h3 { font-size: 15px; }
      .modal-tabs { padding: 0 12px; overflow-x: auto; -webkit-overflow-scrolling: touch; flex-wrap: nowrap; }
      .modal-tab { white-space: nowrap; flex-shrink: 0; padding: 11px 12px; font-size: 12px; }
      .modal-body { padding: 16px; }
      .modal-foot { padding: 12px 16px; flex-wrap: wrap; }
      .modal-foot .btn { flex: 1 1 auto; }
      .quick-actions .btn { flex: 1 1 calc(50% - 4px); }
    }

    /* Compact Mobile Phones (<= 460px) */
    @media (max-width: 460px) {
      .kpi-grid { grid-template-columns: 1fr; gap: 10px; }
      .kpi { padding: 13px 15px; }
      .kpi strong { font-size: 21px; }
      .filter-bar { grid-template-columns: 1fr; }
      .topbar-back-btn { width: 100%; }
      .quick-actions .btn { flex: 1 1 100%; }
    }
  </style>
</head>
<body>
  <div class="sidebar-backdrop" id="acSidebarBackdrop" onclick="closeAcSidebar()"></div>
  <aside class="eco-sidebar" id="acSidebar">
    <button type="button" class="sidebar-close-btn" id="acSidebarCloseBtn" onclick="closeAcSidebar()" aria-label="Close navigation">&times;</button>
    <a href="portal_select.php" class="eco-brand">
      <img src="assets/images/KenLogo_white.png" alt="KMC Logo">
      <div>
        <div class="eco-brand-title">KMC ECOSYSTEM</div>
        <span class="eco-brand-mod">PORTAL HUB</span>
        <span class="eco-brand-sub">Centralized Access</span>
      </div>
    </a>

    <nav class="eco-nav">
      <a href="portal_select.php?view=dashboard">
        <svg viewBox="0 0 24 24"><path d="M10 20v-6h4v6h5v-8h3L12 3 2 12h3v8z"/></svg>
        <span>Dashboard</span>
      </a>
      <a href="portal_select.php?view=applications">
        <svg viewBox="0 0 24 24"><path d="M4 8h4V4H4v4zm6 12h4v-4h-4v4zm-6 0h4v-4H4v4zm0-6h4v-4H4v4zm6 0h4v-4h-4v4zm6-10v4h4V4h-4zm-6 4h4V4h-4v4zm6 6h4v-4h-4v4zm0 6h4v-4h-4v4z"/></svg>
        <span>Applications</span>
      </a>
      <a href="portal_select.php?view=docs">
        <svg viewBox="0 0 24 24"><path d="M14 2H6c-1.1 0-1.99.9-1.99 2L4 20c0 1.1.89 2 1.99 2H18c1.1 0 2-.9 2-2V8l-6-6zm2 16H8v-2h8v2zm0-4H8v-2h8v2zm-3-5V3.5L18.5 9H13z"/></svg>
        <span>How-To Guides</span>
      </a>
      <a href="portal_select.php?view=downloads">
        <svg viewBox="0 0 24 24"><path d="M19 9h-4V3H9v6H5l7 7 7-7zM5 18v2h14v-2H5z"/></svg>
        <span>Download Apps</span>
      </a>
      <?php if ($isSuperAdmin): ?>
      <a href="portal_select.php?view=reports">
        <svg viewBox="0 0 24 24"><path d="M14.4 6L14 4H5v17h2v-7h5.6l.4 2h7V6h-5.6z"/></svg>
        <span>Issue Reports</span>
        <span style="margin-left:auto;font-size:9px;font-weight:800;background:rgba(248,113,113,0.18);color:#FCA5A5;border:1px solid rgba(248,113,113,0.35);padding:1px 6px;border-radius:999px;">L1</span>
      </a>
      <?php endif; ?>
      <a href="access_control.php" class="active">
        <svg viewBox="0 0 24 24"><path d="M12 1L3 5v6c0 5.55 3.84 10.74 9 12 5.16-1.26 9-6.45 9-12V5l-9-4zm0 10.99h7c-.53 4.12-3.28 7.79-7 8.94V12H5V6.3l7-3.11v8.8z"/></svg>
        <span>Access Control</span>
        <span class="nav-pill-l1">L1</span>
      </a>
      <a href="change_password.php">
        <svg viewBox="0 0 24 24"><path d="M18 8h-1V6c0-2.76-2.24-5-5-5S7 3.24 7 6v2H6c-1.1 0-2 .9-2 2v10c0 1.1.9 2 2 2h12c1.1 0 2-.9 2-2V10c0-1.1-.9-2-2-2zm-6 9c-1.1 0-2-.9-2-2s.9-2 2-2 2 .9 2 2-.9 2-2 2zm3.1-9H8.9V6c0-1.71 1.39-3.1 3.1-3.1 1.71 0 3.1 1.39 3.1 3.1v2z"/></svg>
        <span>Change Password</span>
      </a>
      <a href="portal_select.php?view=dashboard" onclick="event.preventDefault();alert('Need assistance? Contact System Administrator at admin@kmcastillo.com.');">
        <svg viewBox="0 0 24 24"><path d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm1 17h-2v-2h2v2zm2.07-7.75l-.9.92C13.45 12.9 13 13.5 13 15h-2v-.5c0-1.1.45-2.1 1.17-2.83l1.24-1.26c.37-.36.59-.86.59-1.41 0-1.1-.9-2-2-2s-2 .9-2 2H8c0-2.21 1.79-4 4-4s4 1.79 4 4c0 .88-.36 1.68-.93 2.25z"/></svg>
        <span>Support</span>
      </a>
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
          <small><?=e($u['email'] ?? '')?></small>
          <div style="margin-top:3px;">
            <span style="font-size:9px;background:rgba(16,185,129,0.18);color:#10B981;border:1px solid rgba(16,185,129,0.35);padding:1px 6px;font-weight:800;border-radius:999px;">Level 1 Admin</span>
          </div>
        </div>
      </div>
      <a href="logout.php" class="logout">Sign Out</a>
    </div>
  </aside>

  <div class="eco-main">
    <header class="eco-topbar">
      <div class="eco-topbar-title">
        <button type="button" class="mobile-menu-btn" id="acMobileMenuBtn" onclick="openAcSidebar()" aria-label="Open navigation menu">&#9776;</button>
        <span>Access Control &amp; Account Maintenance</span>
        <span class="l1-badge"><?= $isSuperAdmin ? 'Level 1 Developer Admin' : 'Company Admin — Staff Under Your Company Only' ?></span>
      </div>
      <a href="portal_select.php" class="btn btn-ghost topbar-back-btn">&larr; Back to Portal Hub</a>
    </header>

    <main class="eco-canvas">
      <?php if ($flash !== null): ?>
        <div class="flash <?=e($flashType)?>"><?=e($flash)?></div>
      <?php endif; ?>

      <div class="kpi-grid">
        <div class="kpi">
          <small><?= $isSuperAdmin ? 'Configured Companies' : 'Managed Company Scope' ?></small>
          <strong><?=count($allowedCompaniesMap)?></strong>
          <span><?= $isSuperAdmin ? 'Per-company app toggles active' : 'Staff creation scoped to your company' ?></span>
        </div>
        <div class="kpi">
          <small>Level 1 Developer Admins</small>
          <strong><?=$cntL1?></strong>
          <span>Full governance across all apps</span>
        </div>
        <div class="kpi">
          <small>Level 2 Client Admins</small>
          <strong><?=$cntL2?></strong>
          <span>Department &amp; client leaders</span>
        </div>
        <div class="kpi">
          <small>Level 3 Staff Accounts</small>
          <strong><?=$cntL3?></strong>
          <span><?=$cntActive?> total active users</span>
        </div>
      </div>

      <?php if ($isSuperAdmin): ?>
      <!-- SECTION 1: COMPACT COMPANY & APP ACCESS TABLE (SUPER ADMIN ONLY) -->
      <section class="card">
        <div class="card-head">
          <div>
            <h2>1. Companies &amp; Enabled Applications</h2>
            <p>Manage which applications are enabled per company. Click <b>Configure Apps</b> on any company to toggle apps.</p>
          </div>
          <button type="button" class="btn btn-primary" onclick="openAddCompanyModal()">+ Add Company</button>
        </div>

        <div class="table-wrap">
          <table>
            <thead>
              <tr>
                <th>Company</th>
                <th>Code</th>
                <th class="c">Status</th>
                <th>Enabled Applications</th>
                <th class="r">Action</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($store['companies'] as $cKey => $comp):
                $enabledList = [];
                foreach ($appsCatalog as $ak => $app) {
                    if (!empty($comp['apps'][$ak])) $enabledList[] = $app['short'];
                }
                $compPayload = htmlspecialchars(json_encode([
                    'key'       => $cKey,
                    'name'      => (string)$comp['name'],
                    'code'      => (string)($comp['code'] ?? ''),
                    'is_active' => !empty($comp['is_active']),
                    'apps'      => $comp['apps'] ?? [],
                ], JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8');
              ?>
                <tr>
                  <td style="font-weight:700;color:#0B132B;"><?=e((string)$comp['name'])?></td>
                  <td style="font-family:monospace;color:#475569;"><?=e((string)($comp['code'] ?? ''))?></td>
                  <td class="c">
                    <span class="pill <?=!empty($comp['is_active']) ? 'pill-on' : 'pill-off'?>">
                      <?=!empty($comp['is_active']) ? 'Active' : 'Suspended'?>
                    </span>
                  </td>
                  <td>
                    <div class="app-chips">
                      <?php if (count($enabledList) === 0): ?>
                        <span class="app-chip muted">No Apps Enabled</span>
                      <?php else: ?>
                        <?php foreach ($enabledList as $lbl): ?>
                          <span class="app-chip"><?=e($lbl)?></span>
                        <?php endforeach; ?>
                      <?php endif; ?>
                    </div>
                  </td>
                  <td class="r">
                    <button type="button" class="btn btn-dark btn-sm" onclick="openEditCompanyModal(this)" data-company="<?=$compPayload?>">Configure Apps</button>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </section>
      <?php endif; ?>

      <!-- SECTION 2: CLEAN SCALABLE USER ACCESS & ACCOUNT MAINTENANCE DIRECTORY -->
      <section class="card">
        <div class="card-head">
          <div>
            <h2><?= $isSuperAdmin ? '2. User Access &amp; Account Maintenance Directory' : 'Staff Accounts Under Your Company' ?></h2>
            <p><?= $isSuperAdmin ? 'Manage per-app permissions, edit account profiles, reset passwords, or lock/unlock accounts from one place.' : 'Create and maintain Staff accounts strictly under your assigned company.' ?></p>
          </div>
          <div class="filter-bar">
            <input type="text" id="userSearchInput" placeholder="Search name, email, or code..." style="width:205px;">
            <select id="companyFilter">
              <option value=""><?= $isSuperAdmin ? 'All Companies' : 'All My Companies' ?></option>
              <?php foreach ($allowedCompaniesMap as $cKey => $comp): ?>
                <option value="<?=e($cKey)?>"><?=e((string)$comp['name'])?></option>
              <?php endforeach; ?>
            </select>
            <select id="roleFilter">
              <option value="">All Levels</option>
              <option value="admin">L1: Developer Admin</option>
              <option value="hr">L2: Client Admin</option>
              <option value="employee">L3: Staff</option>
            </select>
            <select id="pageSizeSelect" title="Rows per page">
              <option value="10" selected>10 / page</option>
              <option value="25">25 / page</option>
              <option value="50">50 / page</option>
              <option value="9999">Show All</option>
            </select>
            <button type="button" class="btn btn-primary" onclick="openCreateAccountModal()">+ Create Account</button>
          </div>
        </div>

        <div class="table-wrap">
          <table id="userAccessTable">
            <thead>
              <tr>
                <th>User / Employee</th>
                <th>Assigned Company</th>
                <th>Access Level</th>
                <th class="c">Status</th>
                <th>Enabled Apps</th>
                <th class="r">Maintenance</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($allUsers as $row):
                $uid = (int)$row['id'];
                $uCompKey = kmc_ac_user_company_key($uid, $store);
                $uCompName = (string)($store['companies'][$uCompKey]['name'] ?? 'K.M. Castillo');
                $override = $store['user_access'][(string)$uid] ?? null;
                $mode = (is_array($override) && ($override['mode'] ?? '') === 'custom') ? 'custom' : 'role_default';
                $rowUserObj = [
                    'id'         => $uid,
                    'email'      => (string)$row['email'],
                    'name'       => (string)($row['full_name'] ?: $row['email']),
                    'code'       => (string)($row['employee_code'] ?? ''),
                    'role'       => (string)$row['role'],
                    'department' => (string)($row['department'] ?? ''),
                    'position'   => (string)($row['position'] ?? ''),
                ];
                $effective = kmc_ac_effective_apps($rowUserObj, $store);
                $isSelf = ($uid === (int)$u['id']);
                $searchHaystack = strtolower(($row['full_name'] ?? '') . ' ' . $row['email'] . ' ' . ($row['employee_code'] ?? '') . ' ' . ($row['department'] ?? ''));

                $enabledApps = [];
                foreach ($appsCatalog as $ak => $app) {
                    if (!empty($effective[$ak])) $enabledApps[] = $app['short'];
                }
                $roleLabel = $row['role'] === 'admin' ? 'L1: Developer Admin' : ($row['role'] === 'hr' ? 'L2: Client Admin' : 'L3: Staff');
                $rolePill  = $row['role'] === 'admin' ? 'pill-l1' : ($row['role'] === 'hr' ? 'pill-l2' : 'pill-l3');

                $userPayload = htmlspecialchars(json_encode([
                    'id'                => $uid,
                    'name'              => (string)($row['full_name'] ?: $row['email']),
                    'email'             => (string)$row['email'],
                    'code'              => (string)($row['employee_code'] ?? ''),
                    'department'        => (string)($row['department'] ?? ''),
                    'position'          => (string)($row['position'] ?? ''),
                    'employment_status' => (string)($row['employment_status'] ?? 'Regular'),
                    'company_key'       => $uCompKey,
                    'role'              => (string)$row['role'],
                    'is_active'         => !empty($row['is_active']),
                    'must_change_pw'    => !empty($row['must_change_password']),
                    'last_login_at'     => (string)($row['last_login_at'] ?? 'Never'),
                    'mode'              => $mode,
                    'apps'              => $effective,
                    'is_self'           => $isSelf,
                ], JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8');
              ?>
                <tr data-search="<?=e($searchHaystack)?>" data-company="<?=e($uCompKey)?>" data-role="<?=e((string)$row['role'])?>">
                  <td>
                    <div style="font-weight:700;color:#0B132B;">
                      <?=e((string)($row['full_name'] ?: $row['email']))?>
                      <?php if ($isSelf): ?><span class="pill pill-l1" style="margin-left:4px;">You</span><?php endif; ?>
                    </div>
                    <div style="font-size:11.5px;color:#64748B;">
                      <?=e((string)$row['email'])?><?= !empty($row['employee_code']) ? ' &bull; ' . e((string)$row['employee_code']) : '' ?>
                    </div>
                  </td>
                  <td>
                    <div style="font-weight:600;color:#334155;font-size:12.5px;"><?=e($uCompName)?></div>
                    <?php if (!empty($row['department'])): ?>
                      <div style="font-size:11px;color:#64748B;"><?=e((string)$row['department'])?></div>
                    <?php endif; ?>
                  </td>
                  <td>
                    <span class="pill <?=$rolePill?>"><?=$roleLabel?></span>
                    <?php if ($mode === 'custom'): ?>
                      <span class="pill pill-custom" style="margin-left:4px;">Custom</span>
                    <?php endif; ?>
                  </td>
                  <td class="c">
                    <span class="pill <?=!empty($row['is_active']) ? 'pill-on' : 'pill-off'?>">
                      <?=!empty($row['is_active']) ? 'Active' : 'Disabled'?>
                    </span>
                  </td>
                  <td>
                    <div class="app-chips">
                      <?php if (count($enabledApps) === 0): ?>
                        <span class="app-chip muted">None</span>
                      <?php elseif (count($enabledApps) <= 3): ?>
                        <?php foreach ($enabledApps as $lbl): ?>
                          <span class="app-chip"><?=e($lbl)?></span>
                        <?php endforeach; ?>
                      <?php else: ?>
                        <?php foreach (array_slice($enabledApps, 0, 2) as $lbl): ?>
                          <span class="app-chip"><?=e($lbl)?></span>
                        <?php endforeach; ?>
                        <span class="app-chip muted">+<?=count($enabledApps) - 2?> more</span>
                      <?php endif; ?>
                    </div>
                  </td>
                  <td class="r" style="white-space:nowrap;">
                    <button type="button" class="btn btn-primary btn-sm" onclick="openUserModal(this, 'access')" data-user="<?=$userPayload?>">Manage</button>
                    <button type="button" class="btn btn-ghost btn-sm" onclick="openUserModal(this, 'security')" data-user="<?=$userPayload?>" title="Reset Password &amp; Security">Password</button>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>

        <div class="pager">
          <div id="pagerInfo">Showing 1–10</div>
          <div class="pager-btns">
            <button type="button" class="btn btn-ghost btn-sm" id="prevPageBtn">&larr; Prev</button>
            <span id="pageNumLabel" style="font-weight:700;color:#0B132B;padding:0 6px;">Page 1</span>
            <button type="button" class="btn btn-ghost btn-sm" id="nextPageBtn">Next &rarr;</button>
          </div>
        </div>
      </section>
    </main>
  </div>

  <!-- MODAL 1: MANAGE USER (3 TABS: ACCESS & APPS | ACCOUNT PROFILE | PASSWORD & SECURITY) -->
  <div class="modal-bg" id="userAccessModal" onclick="if(event.target===this)closeModal('userAccessModal');">
    <div class="modal-box">
      <div class="modal-head">
        <div>
          <h3 id="m_user_name">Manage User Account</h3>
          <small id="m_user_meta">email &bull; code</small>
        </div>
        <button type="button" class="modal-close" onclick="closeModal('userAccessModal')">&times;</button>
      </div>

      <div class="modal-tabs">
        <button type="button" class="modal-tab active" data-tab="access" onclick="switchUserTab('access')">Access &amp; Apps</button>
        <button type="button" class="modal-tab" data-tab="profile" onclick="switchUserTab('profile')">Account Info</button>
        <button type="button" class="modal-tab" data-tab="security" onclick="switchUserTab('security')">Password &amp; Security</button>
      </div>

      <!-- TAB 1: ACCESS & APPS -->
      <div class="tab-pane active" id="tab_access">
        <form method="post">
          <input type="hidden" name="csrf" value="<?=e(csrf())?>">
          <input type="hidden" name="ac_action" value="save_user_access">
          <input type="hidden" name="user_id" id="m_user_id">

          <div class="modal-body">
            <div class="form-grid">
              <div class="field">
                <label for="m_company_key">Assigned Company</label>
                <select name="company_key" id="m_company_key">
                  <?php foreach ($allowedCompaniesMap as $cKey => $comp): ?>
                    <option value="<?=e($cKey)?>"><?=e((string)$comp['name'])?></option>
                  <?php endforeach; ?>
                </select>
              </div>
              <div class="field">
                <label for="m_role">Access Hierarchy Level</label>
                <select name="role" id="m_role">
                  <?php if ($isSuperAdmin): ?>
                    <option value="admin">Level 1: Developer Admin</option>
                    <option value="hr">Level 2: Client Admin</option>
                  <?php endif; ?>
                  <option value="employee">Level 3: Staff</option>
                </select>
              </div>
              <div class="field">
                <label for="m_access_mode">App Permission Mode</label>
                <select name="access_mode" id="m_access_mode">
                  <option value="role_default">Role Default (Follows Tier Rules)</option>
                  <option value="custom">Custom Per-App Overrides</option>
                </select>
              </div>
              <div class="field">
                <label>Account Login Status</label>
                <label style="display:flex;align-items:center;gap:8px;padding:7px 10px;border:1px solid #cbd5e1;border-radius:8px;background:#F8FAFC;cursor:pointer;">
                  <input type="checkbox" name="is_active" id="m_is_active" value="1">
                  <span style="font-size:13px;font-weight:700;color:#0B132B;">Account Active (Can Sign In)</span>
                </label>
              </div>
            </div>

            <div class="app-quick-bar">
              <span style="font-size:12.5px;font-weight:800;color:#0B132B;">Allowed Applications for This User</span>
              <div style="display:flex;gap:6px;">
                <button type="button" class="btn btn-ghost btn-sm" onclick="toggleAllModalApps('tab_access', true)">Select All</button>
                <button type="button" class="btn btn-ghost btn-sm" onclick="toggleAllModalApps('tab_access', false)">Clear All</button>
              </div>
            </div>
            <div class="apps-card-grid">
              <?php foreach ($appsCatalog as $ak => $app): ?>
                <label class="app-toggle-card">
                  <input type="checkbox" name="user_apps[<?=e($ak)?>]" id="m_app_<?=e($ak)?>" value="1" onchange="document.getElementById('m_access_mode').value='custom';">
                  <div>
                    <b><?=e($app['title'])?></b>
                    <small><?=e($app['line1'])?></small>
                  </div>
                </label>
              <?php endforeach; ?>
            </div>
          </div>

          <div class="modal-foot">
            <button type="button" class="btn btn-ghost" onclick="closeModal('userAccessModal')">Cancel</button>
            <button type="submit" class="btn btn-primary">Save Access &amp; Apps</button>
          </div>
        </form>
      </div>

      <!-- TAB 2: ACCOUNT & PROFILE MAINTENANCE -->
      <div class="tab-pane" id="tab_profile">
        <form method="post">
          <input type="hidden" name="csrf" value="<?=e(csrf())?>">
          <input type="hidden" name="ac_action" value="save_user_profile">
          <input type="hidden" name="user_id" id="p_user_id">

          <div class="modal-body">
            <div class="form-grid">
              <div class="field">
                <label for="p_full_name">Complete Full Name</label>
                <input type="text" name="full_name" id="p_full_name" required>
              </div>
              <div class="field">
                <label for="p_email">Login Email Address</label>
                <input type="email" name="email" id="p_email" required>
              </div>
              <div class="field">
                <label for="p_employee_code">Employee Code / ID</label>
                <input type="text" name="employee_code" id="p_employee_code">
              </div>
              <div class="field">
                <label for="p_employment_status">Employment Status</label>
                <select name="employment_status" id="p_employment_status">
                  <option value="Regular">Regular</option>
                  <option value="Probationary">Probationary</option>
                  <option value="Active">Active</option>
                  <option value="Resigned">Resigned</option>
                  <option value="Terminated">Terminated</option>
                </select>
              </div>
              <div class="field">
                <label for="p_department">Department</label>
                <select name="department" id="p_department">
                  <option value="Executive Management">Executive Management</option>
                  <option value="Marketing Department">Marketing Department</option>
                  <option value="Billing &amp; Collection">Billing &amp; Collection</option>
                  <option value="Audit Department">Audit Department</option>
                  <option value="Tax Department">Tax Department</option>
                  <option value="Monthly Retainers">Monthly Retainers</option>
                  <option value="Accounting &amp; Bookkeeping">Accounting &amp; Bookkeeping</option>
                  <option value="HR &amp; Administration">HR &amp; Administration</option>
                  <option value="Document Archiving">Document Archiving</option>
                </select>
              </div>
              <div class="field">
                <label for="p_position">Position / Designation</label>
                <input type="text" name="position" id="p_position" placeholder="e.g. Admin / System Developer">
              </div>
            </div>
          </div>

          <div class="modal-foot">
            <button type="button" class="btn btn-ghost" onclick="closeModal('userAccessModal')">Cancel</button>
            <button type="submit" class="btn btn-primary">Save Account Info</button>
          </div>
        </form>
      </div>

      <!-- TAB 3: PASSWORD & SECURITY MAINTENANCE -->
      <div class="tab-pane" id="tab_security">
        <div class="modal-body">
          <div class="sec-meta">
            <span><b>Last Login:</b> <span id="s_last_login">Never</span></span>
            <span><b>Password Reset Flag:</b> <span id="s_must_change_lbl">No</span></span>
          </div>

          <!-- Change / Reset Password Form -->
          <div class="sec-box">
            <h4>Change / Reset User Password</h4>
            <form method="post">
              <input type="hidden" name="csrf" value="<?=e(csrf())?>">
              <input type="hidden" name="ac_action" value="reset_user_password">
              <input type="hidden" name="user_id" id="s_user_id">

              <div class="field" style="margin-bottom:10px;">
                <label for="s_new_password">New Password <small style="color:#64748B;font-weight:500;">(leave blank or click Generate for automatic temporary password)</small></label>
                <div style="display:flex;gap:8px;">
                  <input type="text" name="new_password" id="s_new_password" placeholder="Enter new password..." style="flex:1;font-family:monospace;font-weight:700;">
                  <button type="button" class="btn btn-ghost" onclick="genRandomPass('s_new_password')">&#8635; Generate</button>
                </div>
              </div>
              <label style="display:flex;align-items:center;gap:8px;font-size:12.5px;font-weight:600;color:#334155;margin-bottom:12px;cursor:pointer;">
                <input type="checkbox" name="must_change_password" id="s_must_change" value="1">
                <span>Require user to change password on next login</span>
              </label>
              <button type="submit" class="btn btn-primary">Update Password</button>
            </form>
          </div>

          <!-- Quick Account Maintenance Controls -->
          <div class="sec-box" style="margin-bottom:0;">
            <h4>Quick Account Security Actions</h4>
            <div class="quick-actions">
              <form method="post" style="display:inline;">
                <input type="hidden" name="csrf" value="<?=e(csrf())?>">
                <input type="hidden" name="ac_action" value="security_quick_action">
                <input type="hidden" name="user_id" class="sq_uid">
                <input type="hidden" name="sub_action" value="force_pw_change">
                <button type="submit" class="btn btn-amber btn-sm">Force Password Change</button>
              </form>

              <form method="post" style="display:inline;">
                <input type="hidden" name="csrf" value="<?=e(csrf())?>">
                <input type="hidden" name="ac_action" value="security_quick_action">
                <input type="hidden" name="user_id" class="sq_uid">
                <input type="hidden" name="sub_action" value="clear_pw_flag">
                <button type="submit" class="btn btn-ghost btn-sm">Clear Force-Change Flag</button>
              </form>

              <form method="post" style="display:inline;">
                <input type="hidden" name="csrf" value="<?=e(csrf())?>">
                <input type="hidden" name="ac_action" value="security_quick_action">
                <input type="hidden" name="user_id" class="sq_uid">
                <input type="hidden" name="sub_action" value="unlock_account">
                <button type="submit" class="btn btn-emerald btn-sm">Activate &amp; Unlock</button>
              </form>

              <form method="post" style="display:inline;" id="sq_deactivate_form">
                <input type="hidden" name="csrf" value="<?=e(csrf())?>">
                <input type="hidden" name="ac_action" value="security_quick_action">
                <input type="hidden" name="user_id" class="sq_uid">
                <input type="hidden" name="sub_action" value="deactivate_account">
                <button type="submit" class="btn btn-danger btn-sm">Deactivate Account</button>
              </form>
            </div>
          </div>
        </div>

        <div class="modal-foot">
          <button type="button" class="btn btn-ghost" onclick="closeModal('userAccessModal')">Close</button>
        </div>
      </div>
    </div>
  </div>

  <!-- MODAL 2: CREATE NEW ACCOUNT -->
  <div class="modal-bg" id="createAccountModal" onclick="if(event.target===this)closeModal('createAccountModal');">
    <div class="modal-box">
      <form method="post">
        <input type="hidden" name="csrf" value="<?=e(csrf())?>">
        <input type="hidden" name="ac_action" value="create_account">

        <div class="modal-head">
          <div>
            <h3>+ Create New User Account</h3>
            <small>Provisions login credentials, employee profile, company assignment, and per-app access</small>
          </div>
          <button type="button" class="modal-close" onclick="closeModal('createAccountModal')">&times;</button>
        </div>

        <div class="modal-body">
          <div class="form-grid">
            <div class="field">
              <label for="ca_name">Complete Full Name *</label>
              <input type="text" name="full_name" id="ca_name" required placeholder="e.g. Juan Dela Cruz">
            </div>
            <div class="field">
              <label for="ca_code">Employee Code / ID *</label>
              <input type="text" name="employee_code" id="ca_code" required placeholder="e.g. KMC-022">
            </div>
            <div class="field">
              <label for="ca_email">Login Email Address *</label>
              <input type="email" name="email" id="ca_email" required placeholder="user@kmcastillo.com">
            </div>
            <div class="field">
              <label for="ca_company">Assigned Company</label>
              <select name="company_key" id="ca_company">
                <?php foreach ($allowedCompaniesMap as $cKey => $comp): ?>
                  <option value="<?=e($cKey)?>"><?=e((string)$comp['name'])?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="field">
              <label for="ca_role">Access Hierarchy Level</label>
              <select name="role" id="ca_role">
                <option value="employee" selected>Level 3: Staff</option>
                <?php if ($isSuperAdmin): ?>
                  <option value="hr">Level 2: Client Admin</option>
                  <option value="admin">Level 1: Developer Admin</option>
                <?php endif; ?>
              </select>
            </div>
            <div class="field">
              <label for="ca_mode">App Permission Mode</label>
              <select name="access_mode" id="ca_mode">
                <option value="role_default" selected>Role Default</option>
                <option value="custom">Custom Per-App</option>
              </select>
            </div>
            <div class="field">
              <label for="ca_dept">Department</label>
              <select name="department" id="ca_dept">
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
            <div class="field">
              <label for="ca_pos">Position / Designation</label>
              <input type="text" name="position" id="ca_pos" value="Team Member">
            </div>
          </div>

          <div class="sec-box">
            <div class="field" style="margin-bottom:8px;">
              <label for="ca_password">Initial Password</label>
              <div style="display:flex;gap:8px;">
                <input type="text" name="new_password" id="ca_password" style="flex:1;font-family:monospace;font-weight:700;" placeholder="Leave blank to auto-generate">
                <button type="button" class="btn btn-ghost" onclick="genRandomPass('ca_password')">&#8635; Generate</button>
              </div>
            </div>
            <label style="display:flex;align-items:center;gap:8px;font-size:12.5px;font-weight:600;color:#334155;cursor:pointer;">
              <input type="checkbox" name="must_change_password" value="1" checked>
              <span>Require user to change password on first login</span>
            </label>
          </div>

          <div class="app-quick-bar">
            <span style="font-size:12.5px;font-weight:800;color:#0B132B;">Custom App Overrides <small style="font-weight:500;color:#64748B;">(if Custom Per-App mode selected)</small></span>
          </div>
          <div class="apps-card-grid">
            <?php foreach ($allowedAppsCatalog as $ak => $app): ?>
              <label class="app-toggle-card">
                <input type="checkbox" name="create_apps[<?=e($ak)?>]" value="1" <?= (!$isSuperAdmin || $ak === 'hris') ? 'checked' : '' ?> onchange="document.getElementById('ca_mode').value='custom';">
                <div>
                  <b><?=e($app['title'])?></b>
                  <small><?=e($app['line1'])?></small>
                </div>
              </label>
            <?php endforeach; ?>
          </div>
        </div>

        <div class="modal-foot">
          <button type="button" class="btn btn-ghost" onclick="closeModal('createAccountModal')">Cancel</button>
          <button type="submit" class="btn btn-primary">Create Account</button>
        </div>
      </form>
    </div>
  </div>

  <!-- MODAL 3: ADD / CONFIGURE COMPANY APPS -->
  <div class="modal-bg" id="companyAccessModal" onclick="if(event.target===this)closeModal('companyAccessModal');">
    <div class="modal-box">
      <form method="post" id="companyAccessForm">
        <input type="hidden" name="csrf" value="<?=e(csrf())?>">
        <input type="hidden" name="ac_action" id="c_action" value="save_company">
        <input type="hidden" name="company_key" id="c_key">

        <div class="modal-head">
          <div>
            <h3 id="c_modal_title">Configure Company Apps</h3>
            <small>Control which applications are available to users in this company</small>
          </div>
          <button type="button" class="modal-close" onclick="closeModal('companyAccessModal')">&times;</button>
        </div>

        <div class="modal-body">
          <div class="form-grid">
            <div class="field">
              <label for="c_name">Company Name</label>
              <input type="text" name="company_name" id="c_name" required placeholder="e.g. Acme Corp">
            </div>
            <div class="field">
              <label for="c_code">Company Code</label>
              <input type="text" name="company_code" id="c_code" placeholder="e.g. ACME-01">
            </div>
          </div>

          <div id="c_status_wrap" style="margin-bottom:16px;">
            <label style="display:flex;align-items:center;gap:8px;padding:8px 12px;border:1px solid #cbd5e1;border-radius:8px;background:#F8FAFC;cursor:pointer;">
              <input type="checkbox" name="is_active" id="c_is_active" value="1" checked>
              <span style="font-size:13px;font-weight:700;color:#0B132B;">Company Active (Unchecking suspends non-L1 access for this company)</span>
            </label>
          </div>

          <div class="app-quick-bar">
            <span style="font-size:12.5px;font-weight:800;color:#0B132B;">Enabled Applications</span>
            <div style="display:flex;gap:6px;">
              <button type="button" class="btn btn-ghost btn-sm" onclick="toggleAllModalApps('companyAccessModal', true)">Enable All</button>
              <button type="button" class="btn btn-ghost btn-sm" onclick="toggleAllModalApps('companyAccessModal', false)">Disable All</button>
            </div>
          </div>
          <div class="apps-card-grid">
            <?php foreach ($appsCatalog as $ak => $app): ?>
              <label class="app-toggle-card">
                <input type="checkbox" name="apps[<?=e($ak)?>]" id="c_app_<?=e($ak)?>" value="1">
                <div>
                  <b><?=e($app['title'])?></b>
                  <small><?=e($app['line1'])?></small>
                </div>
              </label>
            <?php endforeach; ?>
          </div>
        </div>

        <div class="modal-foot">
          <button type="button" class="btn btn-ghost" onclick="closeModal('companyAccessModal')">Cancel</button>
          <button type="submit" class="btn btn-primary" id="c_submit_btn">Save Company</button>
        </div>
      </form>
    </div>
  </div>

  <script>
    var APP_KEYS = <?=json_encode(array_keys($appsCatalog))?>;

    function openModal(id) { document.getElementById(id).classList.add('open'); }
    function closeModal(id) { document.getElementById(id).classList.remove('open'); }

    function genRandomPass(inputId) {
      var chars = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
      var s = '';
      for (var i = 0; i < 6; i++) s += chars.charAt(Math.floor(Math.random() * chars.length));
      document.getElementById(inputId).value = 'KMC-' + new Date().getFullYear() + '-' + s;
    }

    function switchUserTab(tabName) {
      document.querySelectorAll('#userAccessModal .modal-tab').forEach(function(b){
        b.classList.toggle('active', b.getAttribute('data-tab') === tabName);
      });
      document.querySelectorAll('#userAccessModal .tab-pane').forEach(function(p){
        p.classList.toggle('active', p.id === 'tab_' + tabName);
      });
    }

    function toggleAllModalApps(containerId, checked) {
      var box = document.getElementById(containerId);
      box.querySelectorAll('.apps-card-grid input[type="checkbox"]').forEach(function(cb){
        cb.checked = checked;
      });
      if (containerId === 'tab_access') {
        document.getElementById('m_access_mode').value = 'custom';
      }
    }

    function openUserModal(btn, initialTab) {
      var u = JSON.parse(btn.getAttribute('data-user'));
      document.getElementById('m_user_name').textContent = 'Manage Account — ' + u.name;
      document.getElementById('m_user_meta').textContent = u.email + (u.code ? ' • ' + u.code : '') + (u.department ? ' • ' + u.department : '');

      // Tab 1: Access & Apps
      document.getElementById('m_user_id').value = u.id;
      document.getElementById('m_company_key').value = u.company_key;
      document.getElementById('m_role').value = u.role;
      document.getElementById('m_access_mode').value = u.mode;
      document.getElementById('m_is_active').checked = !!u.is_active;
      APP_KEYS.forEach(function(ak){
        var el = document.getElementById('m_app_' + ak);
        if (el) el.checked = !!(u.apps && u.apps[ak]);
      });

      // Tab 2: Account Info
      document.getElementById('p_user_id').value = u.id;
      document.getElementById('p_full_name').value = u.name || '';
      document.getElementById('p_email').value = u.email || '';
      document.getElementById('p_employee_code').value = u.code || '';
      const deptSel = document.getElementById('p_department');
      if (deptSel) {
        const dVal = (u.department || '').trim();
        if (dVal && !Array.from(deptSel.options).some(o => o.value === dVal)) {
          const opt = document.createElement('option');
          opt.value = dVal;
          opt.textContent = dVal;
          deptSel.appendChild(opt);
        }
        deptSel.value = dVal || 'Accounting & Bookkeeping';
      }
      document.getElementById('p_position').value = u.position || '';
      document.getElementById('p_employment_status').value = u.employment_status || 'Regular';

      // Tab 3: Password & Security
      document.getElementById('s_user_id').value = u.id;
      document.getElementById('s_new_password').value = '';
      document.getElementById('s_must_change').checked = false;
      document.getElementById('s_last_login').textContent = u.last_login_at || 'Never';
      document.getElementById('s_must_change_lbl').textContent = u.must_change_pw ? 'Yes (Required on next login)' : 'No';
      document.querySelectorAll('.sq_uid').forEach(function(inp){ inp.value = u.id; });
      var deactForm = document.getElementById('sq_deactivate_form');
      if (deactForm) deactForm.style.display = u.is_self ? 'none' : 'inline';

      switchUserTab(initialTab || 'access');
      openModal('userAccessModal');
    }

    function openCreateAccountModal() {
      genRandomPass('ca_password');
      openModal('createAccountModal');
    }

    function openAddCompanyModal() {
      document.getElementById('c_action').value = 'add_company';
      document.getElementById('c_key').value = '';
      document.getElementById('c_modal_title').textContent = 'Add New Client / Company';
      document.getElementById('c_submit_btn').textContent = '+ Add Company';
      document.getElementById('c_name').value = '';
      document.getElementById('c_code').value = '';
      document.getElementById('c_status_wrap').style.display = 'none';
      APP_KEYS.forEach(function(ak){
        var el = document.getElementById('c_app_' + ak);
        if (el) el.checked = (ak === 'hris');
      });
      openModal('companyAccessModal');
    }

    function openEditCompanyModal(btn) {
      var c = JSON.parse(btn.getAttribute('data-company'));
      document.getElementById('c_action').value = 'save_company';
      document.getElementById('c_key').value = c.key;
      document.getElementById('c_modal_title').textContent = 'Configure Company — ' + c.name;
      document.getElementById('c_submit_btn').textContent = 'Save Company';
      document.getElementById('c_name').value = c.name;
      document.getElementById('c_code').value = c.code || '';
      document.getElementById('c_is_active').checked = !!c.is_active;
      document.getElementById('c_status_wrap').style.display = 'block';
      APP_KEYS.forEach(function(ak){
        var el = document.getElementById('c_app_' + ak);
        if (el) el.checked = !!(c.apps && c.apps[ak]);
      });
      openModal('companyAccessModal');
    }

    // Filter + Pagination for User Directory
    (function(){
      var search = document.getElementById('userSearchInput');
      var compF  = document.getElementById('companyFilter');
      var roleF  = document.getElementById('roleFilter');
      var sizeF  = document.getElementById('pageSizeSelect');
      var prevB  = document.getElementById('prevPageBtn');
      var nextB  = document.getElementById('nextPageBtn');
      var info   = document.getElementById('pagerInfo');
      var pLbl   = document.getElementById('pageNumLabel');
      var allRows = Array.prototype.slice.call(document.querySelectorAll('#userAccessTable tbody tr'));
      var currentPage = 1;

      function render() {
        var q = (search.value || '').toLowerCase().trim();
        var c = compF.value;
        var r = roleF.value;
        var pageSize = parseInt(sizeF.value, 10) || 10;

        var matched = allRows.filter(function(tr){
          var okQ = !q || (tr.dataset.search || '').indexOf(q) !== -1;
          var okC = !c || tr.dataset.company === c;
          var okR = !r || tr.dataset.role === r;
          return okQ && okC && okR;
        });

        var total = matched.length;
        var totalPages = Math.max(1, Math.ceil(total / pageSize));
        if (currentPage > totalPages) currentPage = totalPages;
        var start = (currentPage - 1) * pageSize;
        var end = Math.min(total, start + pageSize);

        allRows.forEach(function(tr){ tr.style.display = 'none'; });
        for (var i = start; i < end; i++) {
          matched[i].style.display = '';
        }

        info.textContent = total === 0 ? 'No matching users' : ('Showing ' + (start + 1) + '–' + end + ' of ' + total + ' users');
        pLbl.textContent = 'Page ' + currentPage + ' of ' + totalPages;
        prevB.disabled = currentPage <= 1;
        nextB.disabled = currentPage >= totalPages;
      }

      search.addEventListener('input', function(){ currentPage = 1; render(); });
      compF.addEventListener('change', function(){ currentPage = 1; render(); });
      roleF.addEventListener('change', function(){ currentPage = 1; render(); });
      sizeF.addEventListener('change', function(){ currentPage = 1; render(); });
      prevB.addEventListener('click', function(){ if (currentPage > 1) { currentPage--; render(); } });
      nextB.addEventListener('click', function(){ currentPage++; render(); });

      render();
    })();

    function openAcSidebar() {
      var sb = document.getElementById('acSidebar');
      var bd = document.getElementById('acSidebarBackdrop');
      if (sb) sb.classList.add('open');
      if (bd) bd.classList.add('open');
      document.body.style.overflow = 'hidden';
    }
    function closeAcSidebar() {
      var sb = document.getElementById('acSidebar');
      var bd = document.getElementById('acSidebarBackdrop');
      if (sb) sb.classList.remove('open');
      if (bd) bd.classList.remove('open');
      document.body.style.overflow = '';
    }
    document.addEventListener('keydown', function(e) {
      if (e.key === 'Escape') closeAcSidebar();
    });
  </script>
</body>
</html>
