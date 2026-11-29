<?php
declare(strict_types=1);

require __DIR__ . '/config.php';
$u = require_login();
header('Content-Type: application/json');

function kmc_ensure_leave_tables(PDO $pdo): void {
    $pdo->exec("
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
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS leave_requests (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            employee_id INT NOT NULL,
            leave_type ENUM('VL','SL','EL') NOT NULL DEFAULT 'VL',
            duration_type VARCHAR(24) NOT NULL DEFAULT 'full_day',
            hours DECIMAL(5,2) NULL,
            start_date DATE NOT NULL,
            end_date DATE NOT NULL,
            days DECIMAL(5,2) NOT NULL DEFAULT 1.00,
            reason VARCHAR(500) NOT NULL,
            status ENUM('Pending','Approved','Rejected') NOT NULL DEFAULT 'Pending',
            reviewed_by VARCHAR(120) NULL,
            reviewed_at DATETIME NULL,
            admin_remarks VARCHAR(255) NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_leave_emp (employee_id),
            INDEX idx_leave_status (status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
    $pdo->exec("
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
    try {
        if (!$pdo->query("SHOW COLUMNS FROM `leave_requests` LIKE 'duration_type'")->fetch()) {
            $pdo->exec("ALTER TABLE `leave_requests` ADD COLUMN `duration_type` VARCHAR(24) NOT NULL DEFAULT 'full_day' AFTER `leave_type`");
        }
        if (!$pdo->query("SHOW COLUMNS FROM `leave_requests` LIKE 'hours'")->fetch()) {
            $pdo->exec("ALTER TABLE `leave_requests` ADD COLUMN `hours` DECIMAL(5,2) NULL AFTER `duration_type`");
        }
        $pdo->exec("ALTER TABLE `leave_requests` MODIFY COLUMN `leave_type` VARCHAR(16) NOT NULL DEFAULT 'VL'");
        $pdo->exec("ALTER TABLE `leave_requests` MODIFY COLUMN `days` DECIMAL(5,2) NOT NULL DEFAULT 1.00");
        $pdo->exec("ALTER TABLE `leave_balances` MODIFY COLUMN `vl_balance` DECIMAL(5,2) NOT NULL DEFAULT 10.00, MODIFY COLUMN `sl_balance` DECIMAL(5,2) NOT NULL DEFAULT 10.00, MODIFY COLUMN `vl_used` DECIMAL(5,2) NOT NULL DEFAULT 0.00, MODIFY COLUMN `sl_used` DECIMAL(5,2) NOT NULL DEFAULT 0.00");
    } catch (Throwable $eAlt) {}
}

function kmc_hris_notify(PDO $pdo, int $targetUserId, string $category, string $title, string $message): void {
    if ($targetUserId < 1) return;
    try {
        $pdo->prepare('INSERT INTO hris_notifications (user_id, category, title, message) VALUES (?, ?, ?, ?)')
            ->execute([$targetUserId, substr($category, 0, 40), substr($title, 0, 180), substr($message, 0, 500)]);
    } catch (Throwable $e) {}
}

function kmc_hris_notify_admins(PDO $pdo, string $category, string $title, string $message, int $excludeUserId = 0): void {
    try {
        $rows = $pdo->query("SELECT id FROM users WHERE LOWER(role) IN ('admin','hr') AND is_active = 1")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($rows as $admId) {
            $aid = (int)$admId;
            if ($aid > 0 && $aid !== $excludeUserId) {
                kmc_hris_notify($pdo, $aid, $category, $title, $message);
            }
        }
    } catch (Throwable $e) {}
}

function kmc_compute_leave_days_hours(string $durationType, string $start, string $end, float $rawDays, float $rawHours): array {
    if ($durationType === 'half_day_am' || $durationType === 'half_day_pm') {
        return ['days' => 0.50, 'hours' => 4.00, 'label' => ($durationType === 'half_day_am' ? 'Half Day (AM - 4 hrs)' : 'Half Day (PM - 4 hrs)')];
    }
    if ($durationType === 'hours') {
        $hrs = round(max(1.0, min(240.0, $rawHours > 0 ? $rawHours : 4.0)), 2);
        $days = round($hrs / 8.0, 2);
        return ['days' => $days, 'hours' => $hrs, 'label' => "{$hrs} hr(s) (" . number_format($days, 2) . " day)"];
    }
    $days = $rawDays;
    if ($days <= 0) {
        $d1 = new DateTime($start);
        $d2 = new DateTime($end);
        $days = (float)($d1->diff($d2)->days + 1);
    }
    $days = round(max(0.25, min(30.0, $days)), 2);
    return ['days' => $days, 'hours' => round($days * 8.0, 2), 'label' => number_format($days, 2) . ' day(s)'];
}

function kmc_get_or_seed_leave_balance(PDO $pdo, int $employeeId): array {
    $st = $pdo->prepare('SELECT * FROM leave_balances WHERE employee_id = ? LIMIT 1');
    $st->execute([$employeeId]);
    $row = $st->fetch();
    if (!$row && $employeeId > 0) {
        $pdo->prepare('INSERT IGNORE INTO leave_balances (employee_id, vl_balance, sl_balance, el_balance) VALUES (?, 10.0, 10.0, 0.0)')
            ->execute([$employeeId]);
        $st->execute([$employeeId]);
        $row = $st->fetch();
    }
    return $row ?: [
        'employee_id' => $employeeId,
        'vl_balance'  => 10.0, 'sl_balance' => 10.0, 'el_balance' => 0.0,
        'vl_used'     => 0.0,  'sl_used'    => 0.0,  'el_used'    => 0.0,
    ];
}

try {
    if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['action'] ?? '') === 'download_template') {
        if (!is_hr($u)) json_error('Not authorized.', 403);
        $pdo = db();
        kmc_ensure_leave_tables($pdo);
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="kmc_leave_balances_template.csv"');
        $out = fopen('php://output', 'w');
        fputcsv($out, ['employee_code', 'full_name', 'vl_balance', 'sl_balance']);
        $rows = $pdo->query("SELECT e.employee_code, e.full_name, COALESCE(lb.vl_balance, 10.0) AS vl_balance, COALESCE(lb.sl_balance, 10.0) AS sl_balance FROM employees e LEFT JOIN leave_balances lb ON lb.employee_id = e.id ORDER BY e.employee_code")->fetchAll();
        foreach ($rows as $r) {
            fputcsv($out, [$r['employee_code'], $r['full_name'], $r['vl_balance'], $r['sl_balance']]);
        }
        fclose($out);
        exit;
    }

    verify_csrf();
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        json_error('Method not allowed', 405);
    }

    $pdo = db();
    kmc_ensure_leave_tables($pdo);

    $userId = (int)($u['id'] ?? 0);
    $empId  = own_employee_id($u);
    $action = (string)($_POST['action'] ?? 'submit_leave');

    if ($action === 'submit_leave') {
        if ($empId < 1) {
            json_error('Employee record not found for your account.', 403);
        }
        $type         = strtoupper(trim((string)($_POST['leave_type'] ?? 'VL')));
        $durationType = trim((string)($_POST['duration_type'] ?? 'full_day'));
        $start        = trim((string)($_POST['start_date'] ?? ''));
        $end          = trim((string)($_POST['end_date'] ?? $start));
        $rawDays      = (float)($_POST['days'] ?? 0);
        $rawHours     = (float)($_POST['hours'] ?? 0);
        $reason       = trim((string)($_POST['reason'] ?? ''));

        if (!in_array($type, ['VL', 'SL', 'LWOP'], true)) {
            json_error('Only Vacation Leave (VL), Sick Leave (SL), and Leave Without Pay (LWOP) are allowed.', 422);
        }
        if (!in_array($durationType, ['full_day', 'half_day_am', 'half_day_pm', 'hours'], true)) {
            $durationType = 'full_day';
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $start) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $end) || $end < $start) {
            json_error('Please enter a valid start and end date.', 422);
        }
        if ($durationType !== 'full_day') {
            $end = $start;
        }
        $calc  = kmc_compute_leave_days_hours($durationType, $start, $end, $rawDays, $rawHours);
        $days  = $calc['days'];
        $hours = $calc['hours'];
        if ($days > 30) {
            json_error('Leave request cannot exceed 30 days at once.', 422);
        }
        if ($reason === '') {
            json_error('Please enter a reason for your leave request.', 422);
        }

        if ($type !== 'LWOP') {
            $bal = kmc_get_or_seed_leave_balance($pdo, $empId);
            $col = strtolower($type) . '_balance';
            if ((float)$bal[$col] < $days) {
                json_error("Insufficient {$type} balance. Available: " . number_format((float)$bal[$col], 2) . ' day(s). You may file Leave Without Pay (LWOP) instead.', 422);
            }
        }

        $ins = $pdo->prepare('INSERT INTO leave_requests (user_id, employee_id, leave_type, duration_type, hours, start_date, end_date, days, reason, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, "Pending")');
        $ins->execute([$userId, $empId, $type, $durationType, $hours, $start, $end, $days, substr($reason, 0, 500)]);
        $reqId = (int)$pdo->lastInsertId();

        $actorName = (string)($u['name'] ?? ($u['email'] ?? 'Staff'));
        kmc_hris_notify_admins(
            $pdo,
            'leave_filed',
            "New {$type} Leave Filed: {$actorName}",
            "{$actorName} filed {$calc['label']} {$type} ({$start}" . ($end !== $start ? " to {$end}" : '') . ") — {$reason}",
            $userId
        );
        // Also confirm to the filer
        kmc_hris_notify(
            $pdo,
            $userId,
            'leave_filed',
            "Leave Request #{$reqId} Submitted",
            "Your {$type} request ({$calc['label']}, {$start}" . ($end !== $start ? " to {$end}" : '') . ") is pending HR/Admin approval."
        );

        audit($userId, 'submit_leave', 'leave_requests', (string)$reqId, "Filed {$calc['label']} {$type} ({$start} to {$end})");
        echo json_encode(['ok' => true, 'id' => $reqId, 'message' => "Leave request #{$reqId} ({$type}, {$calc['label']}) submitted for approval."]);
        exit;
    }

    if ($action === 'admin_file_leave') {
        if (!is_hr($u)) {
            json_error('Only HR or Admin can file leave on behalf of other staff.', 403);
        }
        $targetEmpId  = (int)($_POST['employee_id'] ?? 0);
        $type         = strtoupper(trim((string)($_POST['leave_type'] ?? 'VL')));
        $durationType = trim((string)($_POST['duration_type'] ?? 'full_day'));
        $start        = trim((string)($_POST['start_date'] ?? ''));
        $end          = trim((string)($_POST['end_date'] ?? $start));
        $rawDays      = (float)($_POST['days'] ?? 0);
        $rawHours     = (float)($_POST['hours'] ?? 0);
        $reason       = trim((string)($_POST['reason'] ?? 'Filed by HR / Admin'));
        $autoApprove  = !empty($_POST['auto_approve']);

        if ($targetEmpId < 1) json_error('Please select an employee.', 422);
        if (!in_array($type, ['VL', 'SL', 'LWOP'], true)) json_error('Only VL, SL, and LWOP are allowed.', 422);
        if (!in_array($durationType, ['full_day', 'half_day_am', 'half_day_pm', 'hours'], true)) $durationType = 'full_day';
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $start) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $end) || $end < $start) {
            json_error('Please enter a valid start and end date.', 422);
        }
        if ($durationType !== 'full_day') $end = $start;
        $calc  = kmc_compute_leave_days_hours($durationType, $start, $end, $rawDays, $rawHours);
        $days  = $calc['days'];
        $hours = $calc['hours'];

        $stEmp = $pdo->prepare('SELECT id, user_id, full_name, employee_code FROM employees WHERE id = ? LIMIT 1');
        $stEmp->execute([$targetEmpId]);
        $empRow = $stEmp->fetch();
        if (!$empRow) json_error('Employee not found.', 404);
        $targetUserId = (int)($empRow['user_id'] ?? 0);
        $adminName    = (string)($u['name'] ?? ($u['email'] ?? 'HR / Admin'));

        $pdo->beginTransaction();
        if ($type !== 'LWOP') {
            $bal = kmc_get_or_seed_leave_balance($pdo, $targetEmpId);
            $balCol  = strtolower($type) . '_balance';
            $usedCol = strtolower($type) . '_used';
            if ($autoApprove && (float)$bal[$balCol] < $days) {
                $pdo->rollBack();
                json_error("Insufficient {$type} balance for {$empRow['full_name']}. Available: " . number_format((float)$bal[$balCol], 2) . ' day(s). Use LWOP for unpaid leave.', 422);
            }
        }

        $statusVal = $autoApprove ? 'Approved' : 'Pending';
        $ins = $pdo->prepare('INSERT INTO leave_requests (user_id, employee_id, leave_type, duration_type, hours, start_date, end_date, days, reason, status, reviewed_by, reviewed_at, admin_remarks) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $ins->execute([
            $targetUserId ?: $userId,
            $targetEmpId,
            $type,
            $durationType,
            $hours,
            $start,
            $end,
            $days,
            substr($reason, 0, 500),
            $statusVal,
            $autoApprove ? $adminName : null,
            $autoApprove ? date('Y-m-d H:i:s') : null,
            "Filed on behalf by {$adminName}"
        ]);
        $reqId = (int)$pdo->lastInsertId();

        if ($autoApprove && $type !== 'LWOP') {
            $newBal  = max(0.0, round((float)$bal[$balCol] - $days, 2));
            $newUsed = round((float)$bal[$usedCol] + $days, 2);
            $pdo->prepare("UPDATE leave_balances SET `{$balCol}` = ?, `{$usedCol}` = ? WHERE employee_id = ?")
                ->execute([$newBal, $newUsed, $targetEmpId]);
        }
        $pdo->commit();

        if ($targetUserId > 0) {
            kmc_hris_notify(
                $pdo,
                $targetUserId,
                $autoApprove ? 'leave_approved' : 'leave_filed',
                "Leave Filed by {$adminName} ({$statusVal})",
                "{$adminName} filed {$calc['label']} {$type} for you ({$start}" . ($end !== $start ? " to {$end}" : '') . ") — Status: {$statusVal}."
            );
        }
        audit($userId, 'admin_file_leave', 'leave_requests', (string)$reqId, "Filed {$calc['label']} {$type} for {$empRow['full_name']} ({$statusVal})");
        echo json_encode(['ok' => true, 'id' => $reqId, 'message' => "Filed {$calc['label']} {$type} for {$empRow['full_name']} ({$statusVal})."]);
        exit;
    }

    if ($action === 'mark_notifications_read') {
        $markAll = !empty($_POST['mark_all']);
        if ($markAll) {
            $pdo->prepare('UPDATE hris_notifications SET is_read = 1 WHERE user_id = ?')->execute([$userId]);
            echo json_encode(['ok' => true, 'message' => 'All notifications marked as read.']);
            exit;
        }
        $idsRaw = $_POST['ids'] ?? [];
        if (is_string($idsRaw)) {
            $idsRaw = array_filter(explode(',', $idsRaw));
        }
        $ids = array_values(array_filter(array_map('intval', (array)$idsRaw), fn($v) => $v > 0));
        if (empty($ids)) json_error('No notifications selected.', 422);
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $params = array_merge([$userId], $ids);
        $pdo->prepare("UPDATE hris_notifications SET is_read = 1 WHERE user_id = ? AND id IN ({$ph})")->execute($params);
        echo json_encode(['ok' => true, 'message' => count($ids) . ' notification(s) marked as read.']);
        exit;
    }

    if ($action === 'review_leave') {
        if (!is_hr($u)) {
            json_error('Not authorized to review leave requests.', 403);
        }
        $reqId    = (int)($_POST['request_id'] ?? 0);
        $decision = ($_POST['decision'] ?? '') === 'Approved' ? 'Approved' : 'Rejected';
        $remarks  = trim((string)($_POST['admin_remarks'] ?? ''));

        $pdo->beginTransaction();
        $st = $pdo->prepare('SELECT * FROM leave_requests WHERE id = ? FOR UPDATE');
        $st->execute([$reqId]);
        $req = $st->fetch();
        if (!$req) {
            $pdo->rollBack();
            json_error('Leave request not found.', 404);
        }
        if ($req['status'] !== 'Pending') {
            $pdo->rollBack();
            json_error('This leave request has already been reviewed (' . $req['status'] . ').', 409);
        }

        if ($decision === 'Approved' && strtoupper((string)$req['leave_type']) !== 'LWOP') {
            $bal = kmc_get_or_seed_leave_balance($pdo, (int)$req['employee_id']);
            $balCol  = strtolower($req['leave_type']) . '_balance';
            $usedCol = strtolower($req['leave_type']) . '_used';
            $newBal  = max(0.0, (float)$bal[$balCol] - (float)$req['days']);
            $newUsed = (float)$bal[$usedCol] + (float)$req['days'];
            $pdo->prepare("UPDATE leave_balances SET `{$balCol}` = ?, `{$usedCol}` = ? WHERE employee_id = ?")
                ->execute([$newBal, $newUsed, (int)$req['employee_id']]);
        }

        $pdo->prepare('UPDATE leave_requests SET status = ?, reviewed_by = ?, reviewed_at = ?, admin_remarks = ? WHERE id = ?')
            ->execute([$decision, (string)($u['name'] ?? 'HR / Admin'), date('Y-m-d H:i:s'), $remarks, $reqId]);
        $pdo->commit();

        // Notify the employee about approval/rejection
        $reviewerName = (string)($u['name'] ?? 'HR / Admin');
        kmc_hris_notify(
            $pdo,
            (int)$req['user_id'],
            $decision === 'Approved' ? 'leave_approved' : 'leave_rejected',
            "Leave Request #{$reqId} {$decision}",
            "Your {$req['leave_type']} ({$req['days']} day/s, {$req['start_date']}" . ($req['end_date'] !== $req['start_date'] ? " to {$req['end_date']}" : '') . ") was {$decision} by {$reviewerName}." . ($remarks !== '' ? " Note: {$remarks}" : '')
        );

        audit($userId, 'review_leave', 'leave_requests', (string)$reqId, "Marked leave #{$reqId} as {$decision}");
        echo json_encode(['ok' => true, 'message' => "Leave request #{$reqId} marked as {$decision}."]);
        exit;
    }

    if ($action === 'admin_adjust_balance') {
        if (!is_hr($u)) {
            json_error('Not authorized to adjust employee leave balances.', 403);
        }
        $targetEmpId = (int)($_POST['employee_id'] ?? 0);
        $vlBal       = round(max(0.0, (float)($_POST['vl_balance'] ?? 0)), 1);
        $slBal       = round(max(0.0, (float)($_POST['sl_balance'] ?? 0)), 1);
        $remark      = trim((string)($_POST['remark'] ?? 'Manual admin adjustment'));
        if ($targetEmpId < 1) {
            json_error('Please select a valid employee.', 422);
        }
        if ($vlBal > 60 || $slBal > 60) {
            json_error('Leave credits cannot exceed 60 days per leave type.', 422);
        }

        $pdo->prepare("
            INSERT INTO leave_balances (employee_id, vl_balance, sl_balance, el_balance)
            VALUES (?, ?, ?, 0.0)
            ON DUPLICATE KEY UPDATE vl_balance = VALUES(vl_balance), sl_balance = VALUES(sl_balance), el_balance = 0.0
        ")->execute([$targetEmpId, $vlBal, $slBal]);

        audit($userId, 'admin_adjust_leave_balance', 'leave_balances', (string)$targetEmpId, "Set VL={$vlBal}, SL={$slBal} ({$remark})");
        echo json_encode(['ok' => true, 'message' => "Updated leave balance (VL: {$vlBal}d, SL: {$slBal}d)."]);
        exit;
    }

    if ($action === 'admin_import_balances') {
        if (!is_hr($u)) {
            json_error('Not authorized to import leave balances.', 403);
        }
        if (empty($_FILES['csv_file']) || $_FILES['csv_file']['error'] !== UPLOAD_ERR_OK) {
            json_error('Please select a valid CSV file to import.', 422);
        }
        $fh = fopen($_FILES['csv_file']['tmp_name'], 'r');
        if (!$fh) json_error('Unable to read uploaded CSV file.', 500);

        $empRows = $pdo->query('SELECT id, UPPER(employee_code) AS code FROM employees')->fetchAll();
        $codeToId = [];
        foreach ($empRows as $er) {
            $codeToId[$er['code']] = (int)$er['id'];
        }

        $header = fgetcsv($fh);
        if (!$header) { fclose($fh); json_error('CSV file is empty.', 422); }
        $hMap = [];
        foreach ($header as $idx => $colName) {
            $norm = strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '', (string)$colName)));
            $hMap[$norm] = $idx;
        }
        $colCode = $hMap['employee_code'] ?? ($hMap['code'] ?? 0);
        $colVl   = $hMap['vl_balance'] ?? ($hMap['vl'] ?? 2);
        $colSl   = $hMap['sl_balance'] ?? ($hMap['sl'] ?? 3);

        $updStmt = $pdo->prepare("
            INSERT INTO leave_balances (employee_id, vl_balance, sl_balance, el_balance)
            VALUES (?, ?, ?, 0.0)
            ON DUPLICATE KEY UPDATE vl_balance = VALUES(vl_balance), sl_balance = VALUES(sl_balance), el_balance = 0.0
        ");

        $updated = 0;
        $skipped = [];
        while (($row = fgetcsv($fh)) !== false) {
            $code = strtoupper(trim((string)($row[$colCode] ?? '')));
            if ($code === '') continue;
            if (!isset($codeToId[$code])) {
                $skipped[] = $code;
                continue;
            }
            $vl = round(max(0.0, min(60.0, (float)($row[$colVl] ?? 10.0))), 1);
            $sl = round(max(0.0, min(60.0, (float)($row[$colSl] ?? 10.0))), 1);
            $updStmt->execute([$codeToId[$code], $vl, $sl]);
            $updated++;
        }
        fclose($fh);

        audit($userId, 'admin_import_leave_balances', 'leave_balances', 'bulk_csv', "Imported {$updated} employee leave balance(s)" . ($skipped ? '; skipped: ' . implode(',', $skipped) : ''));
        $msg = "Imported leave balances for {$updated} employee(s).";
        if ($skipped) $msg .= ' Skipped unknown code(s): ' . implode(', ', array_slice($skipped, 0, 5));
        echo json_encode(['ok' => true, 'updated' => $updated, 'skipped' => $skipped, 'message' => $msg]);
        exit;
    }

    json_error('Invalid leave action.', 400);
} catch (Throwable $e) {
    if (db()->inTransaction()) db()->rollBack();
    json_error('Leave request failed: ' . $e->getMessage(), 500);
}
