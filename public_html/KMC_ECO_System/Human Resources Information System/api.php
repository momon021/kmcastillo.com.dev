<?php
require __DIR__.'/config.php';
$u = require_login();
header('Content-Type: application/json');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
$action = $_GET['action'] ?? '';

try {
    if ($action === 'session_check' && $_SERVER['REQUEST_METHOD'] === 'GET') {
        echo json_encode(['ok' => true, 'active' => true]);
        exit;
    }

    if ($action === 'employee' && $_SERVER['REQUEST_METHOD'] === 'GET') {
        $ownId = own_employee_id($u);
        $id = (int)($_GET['id'] ?? $ownId);
        if (!is_hr($u) && ($id < 1 || $id !== $ownId)) {
            json_error('Not authorized', 403);
        }
        $s = db()->prepare('SELECT e.*, u.role FROM employees e LEFT JOIN users u ON u.id = e.user_id WHERE e.id = ?');
        $s->execute([$id]);
        $row = $s->fetch();
        if (!$row) {
            json_error('Employee not found', 404);
        }
        echo json_encode($row);
        exit;
    }

    verify_csrf();

    if ($action === 'employee' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $input = $_POST ?: (json_decode((string)file_get_contents('php://input'), true) ?: []);
        $ownId = own_employee_id($u);
        $id = (int)($input['id'] ?? $ownId);
        if ($id < 1) {
            $id = $ownId;
        }
        if (!is_hr($u) && ($id < 1 || $id !== $ownId)) {
            json_error('Not authorized to update this profile', 403);
        }

        // Ensure blood_type and secondary_emergency_contact columns exist on employees
        try {
            $pdoCols = db();
            if (!$pdoCols->query("SHOW COLUMNS FROM `employees` LIKE 'blood_type'")->fetch()) {
                $pdoCols->exec("ALTER TABLE `employees` ADD COLUMN `blood_type` VARCHAR(30) NULL AFTER `civil_status`");
            }
            if (!$pdoCols->query("SHOW COLUMNS FROM `employees` LIKE 'secondary_emergency_contact'")->fetch()) {
                $pdoCols->exec("ALTER TABLE `employees` ADD COLUMN `secondary_emergency_contact` VARCHAR(180) NULL AFTER `emergency_phone`");
            }
        } catch (Throwable $eCol) {}

        $self = ['full_name','birthday','civil_status','blood_type','address','phone','email','emergency_contact','emergency_phone','secondary_emergency_contact','sss','philhealth','pag_ibig','tin'];
        $hr   = ['employee_code','date_hired','employment_status','position','department','supervisor','work_schedule','regularization_date'];
        $allowed = is_hr($u) ? array_merge($self, $hr) : $self;

        $set = [];
        $values = [];
        foreach ($allowed as $key) {
            if (array_key_exists($key, $input)) {
                $set[] = "`$key` = ?";
                $val = trim((string)$input[$key]);
                $values[] = $val !== '' ? $val : null;
            }
        }

        $photo = $_FILES['photo'] ?? null;
        $stored = null;
        $photoBytes = null;
        $photoMime = null;

        if ($photo && isset($photo['error']) && $photo['error'] !== UPLOAD_ERR_NO_FILE) {
            if ($photo['error'] === UPLOAD_ERR_INI_SIZE || $photo['error'] === UPLOAD_ERR_FORM_SIZE) {
                json_error('The server upload limit blocked this photo. Try a smaller image.', 413);
            }
            if ($photo['error'] !== UPLOAD_ERR_OK) {
                json_error('The photo did not upload properly. Please try again.');
            }
            if ($photo['size'] > MAX_PROFILE_PHOTO_BYTES) {
                json_error('Profile photos must be ' . MAX_PROFILE_PHOTO_MB . ' MB or smaller.', 413);
            }

            $image = @getimagesize($photo['tmp_name']);
            $photoMime = $image['mime'] ?? '';
            if (class_exists('finfo')) {
                $finfoMime = (new finfo(FILEINFO_MIME_TYPE))->file($photo['tmp_name']);
                if ($finfoMime) {
                    $photoMime = $finfoMime;
                }
            }

            $extensions = [
                'image/jpeg' => 'jpg',
                'image/jpg'  => 'jpg',
                'image/png'  => 'png',
                'image/webp' => 'webp',
                'image/gif'  => 'gif',
            ];
            if (!$image || !isset($extensions[$photoMime])) {
                json_error('Only JPG, PNG, WEBP, and GIF photos are allowed.');
            }

            $stored = 'profile-' . bin2hex(random_bytes(20)) . '.' . $extensions[$photoMime];
            $photoBytes = @file_get_contents($photo['tmp_name']);
            $set[] = '`profile_picture` = ?';
            $values[] = $stored;
        }

        if (!$set) {
            json_error('No valid changes submitted.');
        }

        $pdo = db();
        $pdo->beginTransaction();

        $s = $pdo->prepare('SELECT user_id, employee_code, email, full_name, department, position, employment_status, profile_picture FROM employees WHERE id = ? FOR UPDATE');
        $s->execute([$id]);
        $previous = $s->fetch();
        if (!$previous) {
            $pdo->rollBack();
            json_error('Employee record not found', 404);
        }

        if ($stored) {
            if (!is_dir(STORAGE_PATH)) {
                @mkdir(STORAGE_PATH, 0755, true);
            }
            // Save to disk (and also persist in MySQL kmc_state_store so Hostinger DB always has the image)
            $moved = @move_uploaded_file($photo['tmp_name'], STORAGE_PATH . '/' . $stored);
            if (!$moved && $photoBytes !== false && $photoBytes !== null) {
                @file_put_contents(STORAGE_PATH . '/' . $stored, $photoBytes);
            }
        }

        try {
            $values[] = $id;
            $pdo->prepare('UPDATE employees SET ' . implode(', ', $set) . ' WHERE id = ?')->execute($values);

            // Keep linked login account email in sync if email was edited
            if (array_key_exists('email', $input) && !empty($previous['user_id'])) {
                $newEmailSync = strtolower(trim((string)$input['email']));
                if (filter_var($newEmailSync, FILTER_VALIDATE_EMAIL)) {
                    $chkDup = $pdo->prepare('SELECT id FROM users WHERE LOWER(email) = ? AND id != ? LIMIT 1');
                    $chkDup->execute([$newEmailSync, (int)$previous['user_id']]);
                    if (!$chkDup->fetch()) {
                        $pdo->prepare('UPDATE users SET email = ? WHERE id = ?')->execute([$newEmailSync, (int)$previous['user_id']]);
                    }
                }
            }

            if ($stored && $photoBytes) {
                try {
                    $pdo->exec("
                        CREATE TABLE IF NOT EXISTS kmc_state_store (
                            store_key VARCHAR(64) NOT NULL PRIMARY KEY,
                            payload LONGTEXT NOT NULL,
                            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                    ");
                    $photoPayload = json_encode([
                        'name' => $stored,
                        'mime' => $photoMime,
                        'b64'  => base64_encode($photoBytes),
                    ]);
                    $stStore = $pdo->prepare("
                        INSERT INTO kmc_state_store (store_key, payload)
                        VALUES (?, ?)
                        ON DUPLICATE KEY UPDATE payload = VALUES(payload)
                    ");
                    $stStore->execute(['profile_photo_' . $id, $photoPayload]);
                } catch (Throwable $eStore) {}
            }

            audit((int)($u['id'] ?? 1), 'updated', 'employee', (string)$id, implode(', ', $set));
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($stored && is_file(STORAGE_PATH . '/' . $stored)) {
                @unlink(STORAGE_PATH . '/' . $stored);
            }
            throw $error;
        }

        if ($stored && !empty($previous['profile_picture']) && $previous['profile_picture'] !== $stored && profile_photo_mime((string)$previous['profile_picture'])) {
            @unlink(STORAGE_PATH . '/' . $previous['profile_picture']);
        }

        // Sync updated HRIS employee code / profile directly into Payroll tables & store
        // (WITHOUT calling kmc_payroll_load_store(), which would re-insert the old employee_code as a duplicate!)
        try {
            $oldCode  = strtoupper(trim((string)($previous['employee_code'] ?? '')));
            $oldEmail = strtolower(trim((string)($previous['email'] ?? '')));
            $stFresh  = $pdo->prepare('SELECT employee_code, full_name, email, department, position, employment_status, sss, philhealth, pag_ibig, tin FROM employees WHERE id = ? LIMIT 1');
            $stFresh->execute([$id]);
            $fresh = $stFresh->fetch();
            if ($fresh) {
                $newCode  = strtoupper(trim((string)($fresh['employee_code'] ?? $oldCode)));
                $newEmail = strtolower(trim((string)($fresh['email'] ?? $oldEmail)));
                $newName  = (string)($fresh['full_name'] ?? '');
                $newDept  = (string)($fresh['department'] ?? '');
                $newPos   = (string)($fresh['position'] ?? '');
                $newStat  = (string)($fresh['employment_status'] ?? 'Regular');

                try {
                    $pdo->prepare('
                        UPDATE payroll_compensation
                        SET employee_code = ?, full_name = ?, email = ?, department = ?, position = ?, employment_status = ?
                        WHERE hris_employee_id = ? OR (UPPER(employee_code) = ? AND ? != "")
                    ')->execute([$newCode, $newName, $newEmail, $newDept, $newPos, $newStat, $id, $oldCode, $oldCode]);
                } catch (Throwable $ePc) {}

                if ($oldCode !== '' && $newCode !== '' && $oldCode !== $newCode) {
                    foreach ([
                        'UPDATE payroll_run_items SET employee_code = ? WHERE UPPER(employee_code) = ?',
                        'UPDATE payroll_loans SET employee_code = ? WHERE UPPER(employee_code) = ?',
                        'UPDATE payroll_disbursements SET employee_code = ? WHERE UPPER(employee_code) = ?',
                        'UPDATE kmc_staff_access SET employee_code = ?, full_name = ?, email = ? WHERE UPPER(employee_code) = ?',
                    ] as $idxSql => $uSql) {
                        try {
                            if ($idxSql === 3) {
                                $pdo->prepare($uSql)->execute([$newCode, $newName, $newEmail, $oldCode]);
                            } else {
                                $pdo->prepare($uSql)->execute([$newCode, $oldCode]);
                            }
                        } catch (Throwable $eRel) {}
                    }
                }

                // Update cached payroll_store_v4 in kmc_state_store & JSON directly
                $patchPayStore = function (array $pStore) use ($id, $oldCode, $oldEmail, $newCode, $newName, $newEmail, $newDept, $newPos, $newStat): array {
                    if (!empty($pStore['employees']) && is_array($pStore['employees'])) {
                        foreach ($pStore['employees'] as &$pe) {
                            $peCode  = strtoupper(trim((string)($pe['code'] ?? '')));
                            $peEmail = strtolower(trim((string)($pe['email'] ?? '')));
                            if ((int)($pe['hris_employee_id'] ?? 0) === $id || ($oldCode !== '' && $peCode === $oldCode) || ($oldEmail !== '' && $peEmail === $oldEmail)) {
                                $pe['hris_employee_id'] = $id;
                                $pe['code']             = $newCode;
                                $pe['name']             = $newName;
                                $pe['email']            = $newEmail;
                                $pe['team']             = $newDept;
                                $pe['designation']      = $newPos;
                                $pe['status']           = $newStat;
                            }
                        }
                        unset($pe);
                    }
                    return $pStore;
                };

                $stPayState = $pdo->prepare("SELECT payload FROM kmc_state_store WHERE store_key = 'payroll_store_v4' LIMIT 1");
                $stPayState->execute();
                $payRow = $stPayState->fetch();
                if ($payRow && !empty($payRow['payload'])) {
                    $pStore = json_decode((string)$payRow['payload'], true);
                    if (is_array($pStore)) {
                        $pStore = $patchPayStore($pStore);
                        $pdo->prepare("UPDATE kmc_state_store SET payload = ? WHERE store_key = 'payroll_store_v4'")
                            ->execute([json_encode($pStore, JSON_PRETTY_PRINT)]);
                    }
                }
                $payJsonFile = __DIR__ . '/../KMC_Payroll/data/payroll_store.json';
                if (is_file($payJsonFile)) {
                    $pFileData = json_decode((string)@file_get_contents($payJsonFile), true);
                    if (is_array($pFileData)) {
                        $pFileData = $patchPayStore($pFileData);
                        @file_put_contents($payJsonFile, json_encode($pFileData, JSON_PRETTY_PRINT));
                    }
                }
            }
        } catch (Throwable $ePay) {}

        echo json_encode([
            'ok'        => true,
            'photo_url' => $stored ? ('profile-photo.php?id=' . $id . '&v=' . urlencode($stored)) : null,
        ]);
        exit;
    }

    if ($action === 'create_employee' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!is_hr($u)) json_error('Not authorized', 403);
        $in = $_POST ?: (json_decode((string)file_get_contents('php://input'), true) ?: []);

        $fullName     = trim((string)($in['full_name'] ?? ''));
        $employeeCode = trim((string)($in['employee_code'] ?? ''));
        $email        = strtolower(trim((string)($in['email'] ?? '')));

        if ($fullName === '' || $employeeCode === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            json_error('Complete Full Name, Employee Code / ID, and a valid Email Address are required.');
        }

        $role = in_array($in['role'] ?? 'employee', ['employee', 'hr', 'admin'], true) ? $in['role'] : 'employee';
        $customPass = trim((string)($in['temporary_password'] ?? ''));
        $password = $customPass !== '' ? $customPass : ('KMC-' . date('Y') . '-' . strtoupper(bin2hex(random_bytes(3))));
        $mustChange = isset($in['require_password_change']) ? ((int)$in['require_password_change'] ? 1 : 0) : 1;
        $sendEmail  = isset($in['send_credentials_email']) ? ((int)$in['send_credentials_email'] ? true : false) : true;

        $birthday           = trim((string)($in['birthday'] ?? '')) ?: null;
        $civilStatus        = trim((string)($in['civil_status'] ?? 'Single')) ?: 'Single';
        $department         = trim((string)($in['department'] ?? '')) ?: 'Accounting Department';
        $position           = trim((string)($in['position'] ?? '')) ?: 'Team Member';
        $supervisor         = trim((string)($in['supervisor'] ?? '')) ?: 'Kenneth Castillo';
        $workSchedule       = trim((string)($in['work_schedule'] ?? '')) ?: 'Monday–Friday, 8:00 AM–5:00 PM';
        $employmentStatus   = trim((string)($in['employment_status'] ?? 'Probationary')) ?: 'Probationary';
        $dateHired          = trim((string)($in['date_hired'] ?? '')) ?: date('Y-m-d');
        $regularizationDate = trim((string)($in['regularization_date'] ?? '')) ?: null;
        $sss                = trim((string)($in['sss'] ?? '')) ?: null;
        $philhealth         = trim((string)($in['philhealth'] ?? '')) ?: null;
        $pagIbig            = trim((string)($in['pag_ibig'] ?? '')) ?: null;
        $tin                = trim((string)($in['tin'] ?? '')) ?: null;
        $phone              = trim((string)($in['phone'] ?? '')) ?: null;
        $address            = trim((string)($in['address'] ?? '')) ?: null;
        $emergencyContact   = trim((string)($in['emergency_contact'] ?? '')) ?: null;
        $emergencyPhone     = trim((string)($in['emergency_phone'] ?? '')) ?: null;

        // Handle optional profile photo upload
        $photo = $_FILES['photo'] ?? null;
        $storedPhoto = null;
        $photoBytes = null;
        $photoMime = null;

        if ($photo && isset($photo['error']) && $photo['error'] !== UPLOAD_ERR_NO_FILE) {
            if ($photo['error'] === UPLOAD_ERR_INI_SIZE || $photo['error'] === UPLOAD_ERR_FORM_SIZE) {
                json_error('The server upload limit blocked this photo. Try a smaller image.', 413);
            }
            if ($photo['error'] !== UPLOAD_ERR_OK) {
                json_error('The photo did not upload properly. Please try again.');
            }
            if ($photo['size'] > MAX_PROFILE_PHOTO_BYTES) {
                json_error('Profile photos must be ' . MAX_PROFILE_PHOTO_MB . ' MB or smaller.', 413);
            }
            $image = @getimagesize($photo['tmp_name']);
            $photoMime = $image['mime'] ?? '';
            if (class_exists('finfo')) {
                $finfoMime = (new finfo(FILEINFO_MIME_TYPE))->file($photo['tmp_name']);
                if ($finfoMime) $photoMime = $finfoMime;
            }
            $extensions = [
                'image/jpeg' => 'jpg',
                'image/jpg'  => 'jpg',
                'image/png'  => 'png',
                'image/webp' => 'webp',
                'image/gif'  => 'gif',
            ];
            if (!$image || !isset($extensions[$photoMime])) {
                json_error('Only JPG, PNG, WEBP, and GIF photos are allowed.');
            }
            $storedPhoto = 'profile-' . bin2hex(random_bytes(20)) . '.' . $extensions[$photoMime];
            $photoBytes = @file_get_contents($photo['tmp_name']);
        }

        $pdo = db();
        $pdo->beginTransaction();

        if ($storedPhoto) {
            if (!is_dir(STORAGE_PATH)) {
                @mkdir(STORAGE_PATH, 0755, true);
            }
            $moved = @move_uploaded_file($photo['tmp_name'], STORAGE_PATH . '/' . $storedPhoto);
            if (!$moved && $photoBytes !== false && $photoBytes !== null) {
                @file_put_contents(STORAGE_PATH . '/' . $storedPhoto, $photoBytes);
            }
        }

        try {
            $s = $pdo->prepare("INSERT INTO users (email, password_hash, role, is_active, must_change_password) VALUES (?, ?, ?, 1, ?)");
            $s->execute([$email, password_hash($password, PASSWORD_DEFAULT), $role, $mustChange]);
            $uid = (int)$pdo->lastInsertId();

            $s = $pdo->prepare("
                INSERT INTO employees (
                    user_id, employee_code, full_name, birthday, civil_status, address, phone, email,
                    emergency_contact, emergency_phone, profile_picture, sss, philhealth, pag_ibig, tin,
                    date_hired, employment_status, position, department, supervisor, work_schedule, regularization_date
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $s->execute([
                $uid, $employeeCode, $fullName, $birthday, $civilStatus, $address, $phone, $email,
                $emergencyContact, $emergencyPhone, $storedPhoto, $sss, $philhealth, $pagIbig, $tin,
                $dateHired, $employmentStatus, $position, $department, $supervisor, $workSchedule, $regularizationDate,
            ]);
            $eid = (int)$pdo->lastInsertId();

            if ($storedPhoto && $photoBytes) {
                try {
                    $photoPayload = json_encode([
                        'name' => $storedPhoto,
                        'mime' => $photoMime,
                        'b64'  => base64_encode($photoBytes),
                    ]);
                    $pdo->prepare("INSERT INTO kmc_state_store (store_key, payload) VALUES (?, ?) ON DUPLICATE KEY UPDATE payload = VALUES(payload)")
                        ->execute(['profile_photo_' . $eid, $photoPayload]);
                } catch (Throwable $eStore) {}
            }

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ($storedPhoto && is_file(STORAGE_PATH . '/' . $storedPhoto)) {
                @unlink(STORAGE_PATH . '/' . $storedPhoto);
            }
            throw $e;
        }

        audit((int)$u['id'], 'created', 'employee', (string)$eid, $employeeCode . ' (' . $fullName . ')');

        // Auto-sync new hire with Enterprise Payroll if present
        if (file_exists(__DIR__ . '/../KMC_Payroll/payroll_engine.php')) {
            try {
                require_once __DIR__ . '/../KMC_Payroll/payroll_engine.php';
                $pStore = kmc_payroll_load_store();
                kmc_payroll_save_store($pStore);
            } catch (Throwable $ePay) {}
        }

        // Dispatch Welcome & Login Credentials Email
        $emailResult = ['ok' => false, 'message' => 'Email dispatch skipped.'];
        if ($sendEmail) {
            $emailResult = kmc_send_employee_credentials_email([
                'email'              => $email,
                'full_name'          => $fullName,
                'employee_code'      => $employeeCode,
                'temporary_password' => $password,
                'department'         => $department,
                'position'           => $position,
            ]);
        }

        echo json_encode([
            'ok'                 => true,
            'employee_id'        => $eid,
            'full_name'          => $fullName,
            'employee_code'      => $employeeCode,
            'email'              => $email,
            'temporary_password' => $password,
            'email_sent'         => !empty($emailResult['ok']),
            'email_message'      => $emailResult['message'] ?? '',
        ]);
        exit;
    }

    if ($action === 'reset_employee_password' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!is_hr($u)) json_error('Not authorized', 403);
        $in = $_POST ?: (json_decode((string)file_get_contents('php://input'), true) ?: []);
        $empId = (int)($in['employee_id'] ?? 0);
        if ($empId < 1) json_error('Valid employee ID is required.');

        $pdo = db();
        $st = $pdo->prepare('
            SELECT e.id AS employee_id, e.user_id, e.employee_code, e.full_name, e.email AS emp_email, u.email AS user_email
            FROM employees e
            LEFT JOIN users u ON u.id = e.user_id
            WHERE e.id = ?
            LIMIT 1
        ');
        $st->execute([$empId]);
        $emp = $st->fetch();
        if (!$emp) json_error('Employee record not found.', 404);

        $customPass = trim((string)($in['temporary_password'] ?? ''));
        if ($customPass !== '' && strlen($customPass) < 8) {
            json_error('Custom temporary password must be at least 8 characters long.');
        }
        $tempPassword = $customPass !== '' ? $customPass : ('KMC-' . date('Y') . '-' . strtoupper(bin2hex(random_bytes(3))));
        $mustChange = isset($in['require_password_change']) ? ((int)$in['require_password_change'] ? 1 : 0) : 1;
        $sendEmail  = isset($in['send_reset_email']) ? ((int)$in['send_reset_email'] ? true : false) : true;
        $targetEmail = strtolower(trim((string)($emp['user_email'] ?: $emp['emp_email'])));

        $userIdTarget = (int)($emp['user_id'] ?? 0);
        $newHash = password_hash($tempPassword, PASSWORD_DEFAULT);

        if ($userIdTarget > 0) {
            $pdo->prepare('
                UPDATE users
                SET password_hash = ?,
                    must_change_password = ?,
                    reset_token_hash = NULL,
                    reset_expires_at = NULL,
                    is_active = 1
                WHERE id = ?
            ')->execute([$newHash, $mustChange, $userIdTarget]);
        } else {
            if (!filter_var($targetEmail, FILTER_VALIDATE_EMAIL)) {
                json_error('This employee does not have a valid email address for a login account.');
            }
            $pdo->prepare('INSERT INTO users (email, password_hash, role, is_active, must_change_password) VALUES (?, ?, ?, 1, ?)')
                ->execute([$targetEmail, $newHash, 'employee', $mustChange]);
            $userIdTarget = (int)$pdo->lastInsertId();
            $pdo->prepare('UPDATE employees SET user_id = ? WHERE id = ?')->execute([$userIdTarget, $empId]);
        }

        audit((int)$u['id'], 'admin_password_reset', 'user', (string)$userIdTarget, 'Reset password for ' . ($emp['employee_code'] ?: ('EMP#' . $empId)) . ' (' . $emp['full_name'] . ')');

        $emailResult = ['ok' => false, 'message' => 'Email dispatch skipped.'];
        if ($sendEmail && filter_var($targetEmail, FILTER_VALIDATE_EMAIL)) {
            $emailResult = kmc_send_password_reset_email([
                'email'              => $targetEmail,
                'full_name'          => $emp['full_name'] ?: $targetEmail,
                'employee_code'      => $emp['employee_code'] ?: '',
                'temporary_password' => $tempPassword,
                'reset_by'           => $u['name'] ?? 'HR / Admin',
            ]);
        }

        echo json_encode([
            'ok'                 => true,
            'employee_id'        => $empId,
            'full_name'          => $emp['full_name'],
            'employee_code'      => $emp['employee_code'],
            'email'              => $targetEmail,
            'temporary_password' => $tempPassword,
            'must_change'        => (bool)$mustChange,
            'email_sent'         => !empty($emailResult['ok']),
            'email_message'      => $emailResult['message'] ?? '',
        ]);
        exit;
    }

    if ($action === 'delete_employee' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!is_owner_kenneth($u)) {
            json_error('Only the Owner (Kenneth Castillo) is authorized to delete employee accounts.', 403);
        }
        $in = $_POST ?: (json_decode((string)file_get_contents('php://input'), true) ?: []);
        $empId = (int)($in['employee_id'] ?? 0);
        if ($empId < 1) json_error('Valid employee ID is required.');

        $pdo = db();
        $st = $pdo->prepare('
            SELECT e.id, e.user_id, e.employee_code, e.full_name, e.email, e.profile_picture, u.email AS user_email
            FROM employees e
            LEFT JOIN users u ON u.id = e.user_id
            WHERE e.id = ?
            LIMIT 1
        ');
        $st->execute([$empId]);
        $emp = $st->fetch();
        if (!$emp) json_error('Employee record not found.', 404);

        $targetUid = (int)($emp['user_id'] ?? 0);
        $targetCode = strtoupper(trim((string)($emp['employee_code'] ?? '')));
        $targetEmail = strtolower(trim((string)($emp['user_email'] ?: $emp['email'])));
        if (
            ($targetUid > 0 && $targetUid === (int)$u['id']) ||
            $targetCode === 'KMC-001' ||
            in_array($targetEmail, ['kenneth@kmcastillo.com', 'kenneth.castillo@kmcastillo.com'], true)
        ) {
            json_error('You cannot delete the Owner account (Kenneth Castillo).', 400);
        }

        // Collect 201 document files to remove from disk after commit
        $docFiles = [];
        try {
            $stDocs = $pdo->prepare('SELECT stored_name FROM documents WHERE employee_id = ?');
            $stDocs->execute([$empId]);
            foreach ($stDocs->fetchAll() as $d) {
                if (!empty($d['stored_name'])) $docFiles[] = (string)$d['stored_name'];
            }
        } catch (Throwable $eDocs) {}

        $pdo->beginTransaction();
        try {
            // Delete child records referencing employee_id (ignore missing optional tables)
            foreach ([
                'DELETE FROM documents WHERE employee_id = ?',
                'DELETE FROM overtime_requests WHERE employee_id = ?',
                'DELETE FROM client_visits WHERE employee_id = ?',
                'DELETE FROM attendance_logs WHERE employee_id = ?',
                'DELETE FROM dtr_logs WHERE employee_id = ?',
                'DELETE FROM payroll_run_items WHERE employee_id = ?',
                'DELETE FROM payroll_loans WHERE employee_id = ?',
                'DELETE FROM payroll_disbursements WHERE employee_id = ?',
                'DELETE FROM payroll_compensation WHERE hris_employee_id = ?',
                'DELETE FROM payroll_compensation WHERE employee_id = ?',
            ] as $sql) {
                try {
                    $pdo->prepare($sql)->execute([$empId]);
                } catch (Throwable $eChild) {}
            }

            // Also clean payroll tables by employee_code / email so no stale rows survive
            if ($targetCode !== '' || $targetEmail !== '') {
                foreach ([
                    ['DELETE FROM payroll_compensation WHERE UPPER(employee_code) = ? OR LOWER(email) = ?', [$targetCode, $targetEmail]],
                    ['DELETE FROM payroll_run_items WHERE UPPER(employee_code) = ?', [$targetCode]],
                    ['DELETE FROM payroll_loans WHERE UPPER(employee_code) = ?', [$targetCode]],
                    ['DELETE FROM payroll_disbursements WHERE UPPER(employee_code) = ?', [$targetCode]],
                ] as $pair) {
                    try {
                        $pdo->prepare($pair[0])->execute($pair[1]);
                    } catch (Throwable $ePayTbl) {}
                }
            }

            // Delete cached profile photo from kmc_state_store
            try {
                $pdo->prepare('DELETE FROM kmc_state_store WHERE store_key = ?')->execute(['profile_photo_' . $empId]);
            } catch (Throwable $eStore) {}

            // Delete or reassign child records referencing user_id so FK constraints never block user deletion
            if ($targetUid > 0) {
                foreach ([
                    ['DELETE FROM announcement_confirmations WHERE user_id = ?', [$targetUid]],
                    ['DELETE FROM overtime_requests WHERE user_id = ?', [$targetUid]],
                    ['DELETE FROM client_visits WHERE user_id = ?', [$targetUid]],
                    ['DELETE FROM activity_logs WHERE actor_id = ?', [$targetUid]],
                    ['UPDATE documents SET uploaded_by = ? WHERE uploaded_by = ?', [(int)$u['id'], $targetUid]],
                    ['UPDATE announcements SET created_by = ? WHERE created_by = ?', [(int)$u['id'], $targetUid]],
                ] as $pairU) {
                    try {
                        $pdo->prepare($pairU[0])->execute($pairU[1]);
                    } catch (Throwable $eUChild) {}
                }
            }

            // Delete ONLY the exact selected employee row (never delete other rows sharing the same email!)
            $pdo->prepare('DELETE FROM employees WHERE id = ?')->execute([$empId]);

            // Check if any OTHER employee row still exists with the same user_id or email (e.g. cleaning up a duplicate)
            $otherCount = 0;
            try {
                $stOther = $pdo->prepare('SELECT COUNT(*) FROM employees WHERE (user_id = ? AND ? > 0) OR (LOWER(email) = ? AND ? != "")');
                $stOther->execute([$targetUid, $targetUid, $targetEmail, $targetEmail]);
                $otherCount = (int)$stOther->fetchColumn();
            } catch (Throwable $eChk) {}

            // Only remove login user & ecosystem access if NO other employee record still belongs to this account
            if ($otherCount === 0) {
                try {
                    if ($targetEmail !== '' && $targetCode !== '') {
                        $pdo->prepare('DELETE FROM kmc_staff_access WHERE LOWER(email) = ? OR UPPER(employee_code) = ?')
                            ->execute([$targetEmail, $targetCode]);
                    } elseif ($targetEmail !== '') {
                        $pdo->prepare('DELETE FROM kmc_staff_access WHERE LOWER(email) = ?')->execute([$targetEmail]);
                    } elseif ($targetCode !== '') {
                        $pdo->prepare('DELETE FROM kmc_staff_access WHERE UPPER(employee_code) = ?')->execute([$targetCode]);
                    }
                } catch (Throwable $eStaff) {}

                if ($targetUid > 0) {
                    try {
                        $pdo->prepare('DELETE FROM hris_biometric_devices WHERE user_id = ?')->execute([$targetUid]);
                    } catch (Throwable $eBioDel) {}
                    $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$targetUid]);
                }
                if ($targetEmail !== '') {
                    $pdo->prepare('DELETE FROM users WHERE LOWER(email) = ?')->execute([$targetEmail]);
                }
            }

            $pdo->commit();
        } catch (Throwable $eDel) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $eDel;
        }

        // Remove stored files from disk after DB commit succeeds
        if (!empty($emp['profile_picture']) && profile_photo_mime((string)$emp['profile_picture'])) {
            $pFile = STORAGE_PATH . '/' . $emp['profile_picture'];
            if (is_file($pFile)) @unlink($pFile);
        }
        foreach ($docFiles as $df) {
            $dPath = STORAGE_PATH . '/' . basename($df);
            if (is_file($dPath)) @unlink($dPath);
        }

        audit((int)$u['id'], 'deleted', 'employee', (string)$empId, ($emp['employee_code'] ?: ('EMP#' . $empId)) . ' (' . $emp['full_name'] . ')');

        // Auto-sync removal directly in Enterprise Payroll store (WITHOUT calling kmc_payroll_load_store(),
        // which auto-saves and would re-insert the deleted employee back into HRIS `users` & `employees`!)
        try {
            $filterPayEmps = function (array $pStore) use ($empId, $targetCode, $targetEmail, $otherCount): array {
                if (!empty($pStore['employees']) && is_array($pStore['employees'])) {
                    $pStore['employees'] = array_values(array_filter($pStore['employees'], function ($pe) use ($empId, $targetCode, $targetEmail, $otherCount) {
                        $peCode  = strtoupper(trim((string)($pe['code'] ?? '')));
                        $peEmail = strtolower(trim((string)($pe['email'] ?? '')));
                        if ((int)($pe['hris_employee_id'] ?? 0) === $empId) return false;
                        if ($targetCode !== '' && $peCode === $targetCode) return false;
                        if ($otherCount === 0 && $targetEmail !== '' && $peEmail === $targetEmail) return false;
                        return true;
                    }));
                }
                return $pStore;
            };

            $stPayState = $pdo->prepare("SELECT payload FROM kmc_state_store WHERE store_key = 'payroll_store_v4' LIMIT 1");
            $stPayState->execute();
            $payRow = $stPayState->fetch();
            if ($payRow && !empty($payRow['payload'])) {
                $pStore = json_decode((string)$payRow['payload'], true);
                if (is_array($pStore)) {
                    $pStore = $filterPayEmps($pStore);
                    $pdo->prepare("UPDATE kmc_state_store SET payload = ? WHERE store_key = 'payroll_store_v4'")
                        ->execute([json_encode($pStore, JSON_PRETTY_PRINT)]);
                }
            }

            $payJsonFile = __DIR__ . '/../KMC_Payroll/data/payroll_store.json';
            if (is_file($payJsonFile)) {
                $pFileData = json_decode((string)@file_get_contents($payJsonFile), true);
                if (is_array($pFileData)) {
                    $pFileData = $filterPayEmps($pFileData);
                    @file_put_contents($payJsonFile, json_encode($pFileData, JSON_PRETTY_PRINT));
                }
            }
        } catch (Throwable $ePay) {}

        // Auto-sync removal across Ecosystem Core (Marketing, Billing, Onboarding, Tax, Archiving, Scheduling)
        if (file_exists(__DIR__ . '/../shared/ecosystem_core.php')) {
            try {
                require_once __DIR__ . '/../shared/ecosystem_core.php';
                if (function_exists('kmc_get_state') && function_exists('kmc_save_state')) {
                    $ecoState = kmc_get_state();
                    if (!empty($ecoState['staff']) && is_array($ecoState['staff'])) {
                        $ecoState['staff'] = array_values(array_filter($ecoState['staff'], function ($m) use ($targetCode, $targetEmail) {
                            $mCode  = strtoupper(trim((string)($m['code'] ?? '')));
                            $mEmail = strtolower(trim((string)($m['email'] ?? '')));
                            if ($targetCode !== '' && $mCode === $targetCode) return false;
                            if ($targetEmail !== '' && $mEmail === $targetEmail) return false;
                            return true;
                        }));
                        kmc_save_state($ecoState);
                    }
                }
            } catch (Throwable $eEco) {}
        }

        echo json_encode([
            'ok'            => true,
            'employee_id'   => $empId,
            'employee_code' => $emp['employee_code'],
            'full_name'     => $emp['full_name'],
        ]);
        exit;
    }

    if ($action === 'save_client' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!is_hr($u)) json_error('Only HR or Admin can manage Client Portfolio.', 403);
        $input = $_POST ?: (json_decode((string)file_get_contents('php://input'), true) ?: []);
        $id     = (int)($input['id'] ?? 0);
        $code   = strtoupper(trim((string)($input['client_code'] ?? '')));
        $name   = trim((string)($input['name'] ?? ''));
        $module = trim((string)($input['module'] ?? ''));
        $tier   = trim((string)($input['tier'] ?? 'Enterprise'));
        $uptime = trim((string)($input['uptime'] ?? '99.9%'));
        $status = trim((string)($input['status'] ?? 'Healthy'));
        $notes  = trim((string)($input['notes'] ?? ''));

        if ($name === '' || $module === '') {
            json_error('Enterprise Name and Subscribed Module are required.');
        }
        if (!in_array($tier, ['Enterprise', 'Standard', 'Starter'], true)) {
            $tier = 'Enterprise';
        }
        if (!in_array($status, ['Healthy', 'Review Needed', 'Inactive'], true)) {
            $status = 'Healthy';
        }
        if ($uptime === '') $uptime = '99.9%';
        if (strpos($uptime, '%') === false && is_numeric($uptime)) {
            $uptime .= '%';
        }

        $pdo = db();
        kmc_hris_ensure_clients_table($pdo);

        if ($id > 0) {
            if ($code === '') {
                $stCur = $pdo->prepare('SELECT client_code FROM enterprise_clients WHERE id = ?');
                $stCur->execute([$id]);
                $code = (string)$stCur->fetchColumn();
            }
            $st = $pdo->prepare('UPDATE enterprise_clients SET client_code = ?, name = ?, module = ?, tier = ?, uptime = ?, status = ?, notes = ? WHERE id = ?');
            $st->execute([$code, $name, $module, $tier, $uptime, $status, $notes !== '' ? $notes : null, $id]);
            audit((int)$u['id'], 'updated_client', 'enterprise_client', (string)$id, "{$code} - {$name}");
        } else {
            if ($code === '') {
                $maxNum = 100;
                foreach ($pdo->query('SELECT client_code FROM enterprise_clients')->fetchAll(PDO::FETCH_COLUMN) as $cc) {
                    if (preg_match('/(\d+)/', (string)$cc, $m)) {
                        $maxNum = max($maxNum, (int)$m[1]);
                    }
                }
                $code = 'CLN-' . ($maxNum + 1);
            }
            $st = $pdo->prepare('INSERT INTO enterprise_clients (client_code, name, module, tier, uptime, status, notes) VALUES (?, ?, ?, ?, ?, ?, ?)');
            $st->execute([$code, $name, $module, $tier, $uptime, $status, $notes !== '' ? $notes : null]);
            $id = (int)$pdo->lastInsertId();
            audit((int)$u['id'], 'created_client', 'enterprise_client', (string)$id, "{$code} - {$name}");
        }

        $stRow = $pdo->prepare('SELECT * FROM enterprise_clients WHERE id = ?');
        $stRow->execute([$id]);
        echo json_encode(['ok' => true, 'client' => $stRow->fetch(PDO::FETCH_ASSOC)]);
        exit;
    }

    if ($action === 'delete_client' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!is_hr($u)) json_error('Only HR or Admin can delete Client Portfolio entries.', 403);
        $input = $_POST ?: (json_decode((string)file_get_contents('php://input'), true) ?: []);
        $id = (int)($input['id'] ?? 0);
        if ($id < 1) json_error('Invalid client ID.');

        $pdo = db();
        kmc_hris_ensure_clients_table($pdo);
        $stCur = $pdo->prepare('SELECT client_code, name FROM enterprise_clients WHERE id = ?');
        $stCur->execute([$id]);
        $row = $stCur->fetch(PDO::FETCH_ASSOC);
        if (!$row) json_error('Client account not found.', 404);

        $pdo->prepare('DELETE FROM enterprise_clients WHERE id = ?')->execute([$id]);
        audit((int)$u['id'], 'deleted_client', 'enterprise_client', (string)$id, $row['client_code'] . ' - ' . $row['name']);
        echo json_encode(['ok' => true, 'deleted_id' => $id]);
        exit;
    }

    if ($action === 'submit_issue_report' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!is_admin($u)) json_error('Restricted: Level 1 Admin access required.', 403);
        $pdo = db();
        $pdo->exec("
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
                resolution_notes VARCHAR(500) NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX idx_issue_app (app_name),
                INDEX idx_issue_status (status)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $appName  = trim((string)($_POST['app_name'] ?? ''));
        $severity = trim((string)($_POST['severity'] ?? 'Medium'));
        $title    = trim((string)($_POST['title'] ?? ''));
        $desc     = trim((string)($_POST['description'] ?? ''));

        if ($appName === '' || $title === '' || $desc === '') {
            json_error('Application, Issue Title, and Description are required.', 422);
        }
        if (!in_array($severity, ['Low', 'Medium', 'High', 'Critical'], true)) {
            $severity = 'Medium';
        }
        $nextSeq = (int)$pdo->query('SELECT COALESCE(MAX(id), 0) + 1 FROM system_issue_reports')->fetchColumn();
        $repCode = 'ISS-' . date('Ym') . '-' . str_pad((string)$nextSeq, 3, '0', STR_PAD_LEFT);

        $ins = $pdo->prepare('INSERT INTO system_issue_reports (report_code, app_name, severity, title, description, status, reported_by_id, reported_by_name, reported_by_email) VALUES (?, ?, ?, ?, ?, "Open", ?, ?, ?)');
        $ins->execute([
            $repCode,
            substr($appName, 0, 120),
            $severity,
            substr($title, 0, 200),
            $desc,
            (int)($u['id'] ?? 0),
            (string)($u['name'] ?? ($u['username'] ?? 'Level 1 Admin')),
            (string)($u['email'] ?? ($u['username'] ?? '')),
        ]);
        $newId = (int)$pdo->lastInsertId();
        audit((int)$u['id'], 'submitted_issue_report', 'system_issue_reports', (string)$newId, "{$repCode} [{$appName}] {$title}");
        echo json_encode(['ok' => true, 'id' => $newId, 'report_code' => $repCode, 'message' => "Issue Report {$repCode} submitted for {$appName}."]);
        exit;
    }

    if ($action === 'update_issue_report' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!is_admin($u)) json_error('Restricted: Level 1 Admin access required.', 403);
        $id     = (int)($_POST['id'] ?? 0);
        $status = trim((string)($_POST['status'] ?? 'Open'));
        $notes  = trim((string)($_POST['resolution_notes'] ?? ''));
        if ($id < 1) json_error('Invalid report ID.');
        if (!in_array($status, ['Open', 'In Progress', 'Resolved', 'Closed'], true)) {
            json_error('Invalid status value.', 422);
        }
        $pdo = db();
        if ($notes !== '') {
            $pdo->prepare('UPDATE system_issue_reports SET status = ?, resolution_notes = ? WHERE id = ?')
                ->execute([$status, substr($notes, 0, 500), $id]);
        } else {
            $pdo->prepare('UPDATE system_issue_reports SET status = ? WHERE id = ?')
                ->execute([$status, $id]);
        }
        audit((int)$u['id'], 'updated_issue_report', 'system_issue_reports', (string)$id, "Status -> {$status}");
        echo json_encode(['ok' => true, 'message' => "Issue report status updated to {$status}."]);
        exit;
    }

    if ($action === 'delete_issue_report' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!is_admin($u)) json_error('Restricted: Level 1 Admin access required.', 403);
        $id = (int)($_POST['id'] ?? 0);
        if ($id < 1) json_error('Invalid report ID.');
        $pdo = db();
        $pdo->prepare('DELETE FROM system_issue_reports WHERE id = ?')->execute([$id]);
        audit((int)$u['id'], 'deleted_issue_report', 'system_issue_reports', (string)$id, "Deleted issue report #{$id}");
        echo json_encode(['ok' => true, 'message' => 'Issue report deleted.']);
        exit;
    }

    if ($action === 'upload' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $ownId = own_employee_id($u);
        $eid = (int)($_POST['employee_id'] ?? $ownId);
        if ($eid !== $ownId && !is_hr($u)) json_error('Not authorized', 403);
        if (empty($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) json_error('Select a valid file');
        $f = $_FILES['file'];
        if ($f['size'] > MAX_UPLOAD_BYTES) json_error('Maximum file size is 10 MB');
        $mime = class_exists('finfo') ? (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']) : ($f['type'] ?? '');
        $allowed = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png'];
        if (!isset($allowed[$mime])) json_error('Only PDF, JPG and PNG files are allowed');
        if (!is_dir(STORAGE_PATH)) @mkdir(STORAGE_PATH, 0755, true);
        $stored = bin2hex(random_bytes(20)) . '.' . $allowed[$mime];
        if (!move_uploaded_file($f['tmp_name'], STORAGE_PATH . '/' . $stored)) json_error('Unable to store file', 500);
        $s = db()->prepare('INSERT INTO documents(employee_id,category,original_name,stored_name,mime_type,file_size,uploaded_by) VALUES(?,?,?,?,?,?,?)');
        $s->execute([$eid, $_POST['category'] ?? 'Other HR Documents', basename($f['name']), $stored, $mime, $f['size'], $u['id']]);
        audit((int)$u['id'], 'uploaded', 'document', (string)db()->lastInsertId(), $f['name']);
        echo json_encode(['ok' => true]);
        exit;
    }

    if ($action === 'delete_document' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $docId = (int)($_POST['document_id'] ?? 0);
        if ($docId < 1) json_error('Valid document ID is required.');
        $st = db()->prepare('SELECT * FROM documents WHERE id = ? LIMIT 1');
        $st->execute([$docId]);
        $docRow = $st->fetch();
        if (!$docRow) json_error('Document not found.', 404);
        $ownId = own_employee_id($u);
        if (!is_hr($u) && (int)$docRow['employee_id'] !== $ownId) {
            json_error('Not authorized to delete this document.', 403);
        }
        db()->prepare('DELETE FROM documents WHERE id = ?')->execute([$docId]);
        $filePath = STORAGE_PATH . '/' . basename((string)$docRow['stored_name']);
        if (is_file($filePath)) @unlink($filePath);
        audit((int)$u['id'], 'deleted', 'document', (string)$docId, (string)$docRow['original_name']);
        echo json_encode(['ok' => true, 'message' => 'Document deleted successfully.']);
        exit;
    }

    json_error('Unknown action', 404);
} catch (PDOException $e) {
    if (db()->inTransaction()) db()->rollBack();
    json_error($e->getCode() === '23000' ? 'That email or employee ID already exists.' : 'Database operation failed: ' . $e->getMessage(), 500);
} catch (Throwable $e) {
    if (db()->inTransaction()) db()->rollBack();
    json_error('Request failed: ' . $e->getMessage(), 500);
}
