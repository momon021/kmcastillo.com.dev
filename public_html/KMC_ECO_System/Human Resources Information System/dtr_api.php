<?php
declare(strict_types=1);

require __DIR__ . '/config.php';
$u = require_login();
header('Content-Type: application/json');
date_default_timezone_set('Asia/Manila');

function kmc_ensure_dtr_table(PDO $pdo): void {
    $pdo->exec("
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
            UNIQUE KEY uq_dtr_user_date (user_id, work_date),
            INDEX idx_dtr_emp (employee_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
    // Ensure manual-tracking columns exist on older tables
    try {
        if (!$pdo->query("SHOW COLUMNS FROM `daily_dtr_logs` LIKE 'entry_source'")->fetch()) {
            $pdo->exec("ALTER TABLE `daily_dtr_logs` ADD COLUMN `entry_source` VARCHAR(20) NOT NULL DEFAULT 'clock' AFTER `remarks`");
        }
        if (!$pdo->query("SHOW COLUMNS FROM `daily_dtr_logs` LIKE 'is_manual'")->fetch()) {
            $pdo->exec("ALTER TABLE `daily_dtr_logs` ADD COLUMN `is_manual` TINYINT(1) NOT NULL DEFAULT 0 AFTER `entry_source`");
        }
        if (!$pdo->query("SHOW COLUMNS FROM `daily_dtr_logs` LIKE 'entered_by'")->fetch()) {
            $pdo->exec("ALTER TABLE `daily_dtr_logs` ADD COLUMN `entered_by` INT NULL AFTER `is_manual`");
        }
        if (!$pdo->query("SHOW COLUMNS FROM `daily_dtr_logs` LIKE 'entered_by_name'")->fetch()) {
            $pdo->exec("ALTER TABLE `daily_dtr_logs` ADD COLUMN `entered_by_name` VARCHAR(120) NULL AFTER `entered_by`");
        }
    } catch (Throwable $eAlter) {}
}

function kmc_compute_dtr_tardiness(string $workDate, int $inTs, ?int $outTs = null): array {
    $shiftStart = strtotime($workDate . ' 08:00:00');
    $graceEnd   = strtotime($workDate . ' 08:15:59');
    $baseEnd    = strtotime($workDate . ' 17:00:00');

    $inLateMins = 0;
    if ($inTs > $graceEnd) {
        // 8:16 AM onwards -> deducted from 8:00 AM (e.g. 8:16 AM = 16 mins late)
        $inLateMins = (int)floor(($inTs - $shiftStart) / 60);
        $requiredOutTs = $baseEnd;
    } elseif ($inTs > $shiftStart) {
        // 8:01 AM to 8:15 AM flexi grace -> 0 late mins, but required out shifts 1:1 (e.g. 8:15 in -> 5:15 out)
        $inLateMins = 0;
        $requiredOutTs = $inTs + (9 * 3600);
    } else {
        $inLateMins = 0;
        $requiredOutTs = $baseEnd;
    }

    $undertimeMins = 0;
    if ($outTs !== null && $outTs < $requiredOutTs) {
        $undertimeMins = (int)ceil(($requiredOutTs - $outTs) / 60);
    }

    return [
        'in_late_mins'    => $inLateMins,
        'undertime_mins'  => $undertimeMins,
        'total_late_mins' => $inLateMins + $undertimeMins,
        'required_out_ts' => $requiredOutTs,
    ];
}

/**
 * Compute actual hours worked excluding the 1-hour lunch break (12:00 PM - 1:00 PM).
 * Example: 8:00 AM - 5:00 PM = 9h elapsed - 1h lunch = 8.00 hrs worked.
 */
function kmc_compute_dtr_hours(int $inTs, int $outTs, string $workDate): float {
    $elapsedSec = max(0, $outTs - $inTs);
    $lunchStart = strtotime($workDate . ' 12:00:00');
    $lunchEnd   = strtotime($workDate . ' 13:00:00');
    $overlapStart = max($inTs, $lunchStart);
    $overlapEnd   = min($outTs, $lunchEnd);
    $lunchDedSec  = ($overlapEnd > $overlapStart) ? ($overlapEnd - $overlapStart) : 0;
    return round(max(0, ($elapsedSec - $lunchDedSec) / 3600.0), 2);
}

try {
    verify_csrf();
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        json_error('Method not allowed', 405);
    }

    $pdo = db();
    kmc_ensure_dtr_table($pdo);

    $userId  = (int)($u['id'] ?? 0);
    $empId   = own_employee_id($u);
    $action  = (string)($_POST['action'] ?? '');
    $remarks = trim((string)($_POST['remarks'] ?? ''));
    $today   = date('Y-m-d');
    $nowStr  = date('Y-m-d H:i:s');

    if ($action === 'clock_in') {
        $chk = $pdo->prepare('SELECT id, time_in FROM daily_dtr_logs WHERE user_id = ? AND work_date = ? LIMIT 1');
        $chk->execute([$userId, $today]);
        if ($chk->fetch()) {
            json_error('You have already clocked in for today\'s office shift.', 409);
        }

        // Flexi Grace Policy: 8:00–8:15 AM = 0 late (required out 5:00–5:15 PM); 8:16 AM+ = deducted from 8:00 AM
        $nowTs = strtotime($nowStr);
        $tCalc = kmc_compute_dtr_tardiness($today, $nowTs, null);
        $lateMins = $tCalc['total_late_mins'];
        $reqOutLabel = date('g:i A', $tCalc['required_out_ts']);

        $ins = $pdo->prepare('INSERT INTO daily_dtr_logs (user_id, employee_id, work_date, time_in, late_mins, remarks) VALUES (?, ?, ?, ?, ?, ?)');
        $ins->execute([$userId, $empId, $today, $nowStr, $lateMins, substr($remarks, 0, 255) ?: 'Office Shift']);
        $id = (int)$pdo->lastInsertId();

        audit($userId, 'dtr_clock_in', 'daily_dtr_logs', (string)$id, "Clocked in at {$nowStr} (late={$lateMins}m, req_out={$reqOutLabel})");
        $statusTxt = $lateMins > 0
            ? " ({$lateMins} min late — past 8:15 AM grace)"
            : " (On time — required out: {$reqOutLabel})";
        echo json_encode(['ok' => true, 'message' => 'Office shift Time In recorded at ' . date('g:i A', $nowTs) . $statusTxt]);
        exit;
    }

    if ($action === 'clock_out') {
        $chk = $pdo->prepare('SELECT * FROM daily_dtr_logs WHERE user_id = ? AND work_date = ? LIMIT 1');
        $chk->execute([$userId, $today]);
        $row = $chk->fetch();
        if (!$row) {
            json_error('No active Time In record found for today.', 404);
        }
        if (!empty($row['time_out'])) {
            json_error('You have already clocked out for today\'s shift.', 409);
        }

        $inTs  = strtotime((string)$row['time_in']);
        $outTs = strtotime($nowStr);
        $hours = kmc_compute_dtr_hours($inTs, $outTs, $today);
        $tCalc = kmc_compute_dtr_tardiness($today, $inTs, $outTs);
        $totalLateMins = $tCalc['total_late_mins'];

        $finalRemarks = $remarks !== '' ? substr($remarks, 0, 255) : (string)($row['remarks'] ?? 'Office Shift');
        $upd = $pdo->prepare('UPDATE daily_dtr_logs SET time_out = ?, late_mins = ?, hours_worked = ?, remarks = ? WHERE id = ?');
        $upd->execute([$nowStr, $totalLateMins, $hours, $finalRemarks, (int)$row['id']]);

        audit($userId, 'dtr_clock_out', 'daily_dtr_logs', (string)$row['id'], "Clocked out at {$nowStr} ({$hours} hrs, late+ut={$totalLateMins}m)");
        $utNote = $tCalc['undertime_mins'] > 0
            ? " ({$tCalc['undertime_mins']} min undertime — required out " . date('g:i A', $tCalc['required_out_ts']) . ')'
            : '';
        echo json_encode(['ok' => true, 'message' => 'Office shift Time Out recorded at ' . date('g:i A', $outTs) . " ({$hours} hrs worked){$utNote}."]);
        exit;
    }

    if ($action === 'manual_entry') {
        $workDate  = trim((string)($_POST['work_date'] ?? ''));
        $timeInRaw = trim((string)($_POST['time_in'] ?? ''));
        $timeOutRaw = trim((string)($_POST['time_out'] ?? ''));
        $manualReason = trim((string)($_POST['remarks'] ?? ''));

        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $workDate)) {
            json_error('Please select a valid attendance date (YYYY-MM-DD).', 422);
        }
        if ($workDate > $today) {
            json_error('Manual attendance cannot be logged for a future date.', 422);
        }
        if (!preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $timeInRaw)) {
            json_error('Please enter a valid Time In (HH:MM).', 422);
        }
        if ($timeOutRaw !== '' && !preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $timeOutRaw)) {
            json_error('Please enter a valid Time Out (HH:MM).', 422);
        }
        if ($manualReason === '') {
            json_error('Please provide a reason for this manual / backdated attendance entry.', 422);
        }

        // Allow HR/Admin to file manual DTR on behalf of another employee
        $targetUserId = $userId;
        $targetEmpId  = $empId;
        $reqEmpId     = (int)($_POST['employee_id'] ?? 0);
        if (is_hr($u) && $reqEmpId > 0 && $reqEmpId !== $empId) {
            $stE = $pdo->prepare('SELECT id, user_id FROM employees WHERE id = ? LIMIT 1');
            $stE->execute([$reqEmpId]);
            $er = $stE->fetch();
            if ($er) {
                $targetEmpId  = (int)$er['id'];
                $targetUserId = (int)($er['user_id'] ?: $userId);
            }
        }

        $timeInFull  = $workDate . ' ' . (strlen($timeInRaw) === 5 ? $timeInRaw . ':00' : $timeInRaw);
        $timeOutFull = $timeOutRaw !== '' ? ($workDate . ' ' . (strlen($timeOutRaw) === 5 ? $timeOutRaw . ':00' : $timeOutRaw)) : null;

        $inTs = strtotime($timeInFull);
        $outTs = $timeOutFull ? strtotime($timeOutFull) : null;
        if ($outTs !== null && $outTs < $inTs) {
            json_error('Time Out cannot be earlier than Time In.', 422);
        }

        $tCalc    = kmc_compute_dtr_tardiness($workDate, $inTs, $outTs);
        $lateMins = $tCalc['total_late_mins'];
        $hours    = ($outTs !== null) ? kmc_compute_dtr_hours($inTs, $outTs, $workDate) : 0.00;
        $actorName  = (string)($u['name'] ?? ($u['email'] ?? 'User'));
        $cleanNote  = substr($manualReason, 0, 255);

        $chk = $pdo->prepare('SELECT id FROM daily_dtr_logs WHERE user_id = ? AND work_date = ? LIMIT 1');
        $chk->execute([$targetUserId, $workDate]);
        $existingId = (int)$chk->fetchColumn();

        if ($existingId > 0) {
            $upd = $pdo->prepare('UPDATE daily_dtr_logs SET time_in = ?, time_out = ?, late_mins = ?, hours_worked = ?, remarks = ?, entry_source = "manual", is_manual = 1, entered_by = ?, entered_by_name = ? WHERE id = ?');
            $upd->execute([$timeInFull, $timeOutFull, $lateMins, $hours, $cleanNote, $userId, $actorName, $existingId]);
            $logId = $existingId;
        } else {
            $ins = $pdo->prepare('INSERT INTO daily_dtr_logs (user_id, employee_id, work_date, time_in, time_out, late_mins, hours_worked, remarks, entry_source, is_manual, entered_by, entered_by_name) VALUES (?, ?, ?, ?, ?, ?, ?, ?, "manual", 1, ?, ?)');
            $ins->execute([$targetUserId, $targetEmpId, $workDate, $timeInFull, $timeOutFull, $lateMins, $hours, $cleanNote, $userId, $actorName]);
            $logId = (int)$pdo->lastInsertId();
        }

        audit($userId, 'dtr_manual_entry', 'daily_dtr_logs', (string)$logId, "Manual DTR for {$workDate} ({$timeInRaw}" . ($timeOutRaw ? "–{$timeOutRaw}" : '') . ") by {$actorName}: {$cleanNote}");
        echo json_encode(['ok' => true, 'message' => "Manual attendance for {$workDate} saved and flagged as Manual Entry."]);
        exit;
    }

    json_error('Unknown DTR action.', 400);
} catch (Throwable $e) {
    json_error('DTR request failed: ' . $e->getMessage(), 500);
}
