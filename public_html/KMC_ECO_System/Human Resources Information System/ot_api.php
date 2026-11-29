<?php
require __DIR__ . '/config.php';
$u = require_login();
header('Content-Type: application/json');

try {
    verify_csrf();
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        json_error('Method not allowed', 405);
    }

    $email = $u['email'] ?? '';
    $s = db()->prepare('SELECT usr.id, emp.id AS employee_id FROM users usr LEFT JOIN employees emp ON emp.user_id = usr.id WHERE usr.email = ? AND usr.is_active = 1');
    $s->execute([$email]);
    $local = $s->fetch();
    if (!$local) {
        $s = db()->prepare('SELECT usr.id, emp.id AS employee_id FROM users usr LEFT JOIN employees emp ON emp.user_id = usr.id WHERE usr.id = ? AND usr.is_active = 1');
        $s->execute([(int)$u['id']]);
        $local = $s->fetch();
    }
    if (!$local) {
        json_error('Account not linked to active employee record', 403);
    }

    $userId = (int)$local['id'];
    $employeeId = $local['employee_id'] ? (int)$local['employee_id'] : null;
    $action = $_POST['action'] ?? 'submit_ot';

    if ($action === 'submit_ot') {
        $otDate = trim($_POST['ot_date'] ?? date('Y-m-d'));
        $otHours = round((float)($_POST['ot_hours'] ?? 0), 2);
        $startTime = !empty($_POST['start_time']) ? trim($_POST['start_time']) : null;
        $endTime = !empty($_POST['end_time']) ? trim($_POST['end_time']) : null;
        $purpose = trim($_POST['task_purpose'] ?? '');

        if ($otHours <= 0 && $startTime && $endTime && preg_match('/^\d{2}:\d{2}/', $startTime) && preg_match('/^\d{2}:\d{2}/', $endTime)) {
            $sParts = explode(':', $startTime);
            $eParts = explode(':', $endTime);
            $diffM = ((int)$eParts[0] * 60 + (int)$eParts[1]) - ((int)$sParts[0] * 60 + (int)$sParts[1]);
            if ($diffM <= 0) $diffM += 1440;
            $otHours = round(min(24, $diffM / 60), 2);
        }

        if (empty($otDate) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $otDate)) {
            json_error('Please select a valid overtime date.', 422);
        }
        if ($otHours < 0.25 || $otHours > 24) {
            json_error('Please enter valid overtime hours (between 0.25 and 24 hours).', 422);
        }
        if (empty($purpose)) {
            json_error('Please describe the purpose, tasks, or client engagement for this overtime.', 422);
        }
        if (strlen($purpose) > 500) {
            $purpose = substr($purpose, 0, 500);
        }

        $ins = db()->prepare('INSERT INTO overtime_requests (user_id, employee_id, ot_date, ot_hours, start_time, end_time, task_purpose, status) VALUES (?, ?, ?, ?, ?, ?, ?, "Pending")');
        $ins->execute([$userId, $employeeId, $otDate, $otHours, $startTime, $endTime, $purpose]);
        $reqId = (int)db()->lastInsertId();

        audit($userId, 'request_ot', 'overtime_requests', (string)$reqId, sprintf('Requested %.2f hrs OT on %s', $otHours, $otDate));

        echo json_encode([
            'ok' => true,
            'message' => sprintf('Overtime request for %.2f hours submitted successfully for approval!', $otHours),
            'request' => [
                'id' => $reqId,
                'ot_date' => $otDate,
                'formatted_date' => date('D, M j, Y', strtotime($otDate)),
                'ot_hours' => number_format($otHours, 2),
                'start_time' => $startTime ? date('g:i A', strtotime($startTime)) : '—',
                'end_time' => $endTime ? date('g:i A', strtotime($endTime)) : '—',
                'task_purpose' => htmlspecialchars($purpose, ENT_QUOTES, 'UTF-8'),
                'status' => 'Pending',
                'created_at' => date('M j, Y g:i A')
            ]
        ]);
        exit;
    }

    if ($action === 'review_ot' && is_hr($u)) {
        $reqId = (int)($_POST['request_id'] ?? 0);
        $decision = $_POST['decision'] === 'Approved' ? 'Approved' : 'Rejected';
        $adminRemarks = trim($_POST['admin_remarks'] ?? '');

        $upd = db()->prepare('UPDATE overtime_requests SET status = ?, approved_by = ?, approved_at = NOW(), admin_remarks = ? WHERE id = ?');
        $upd->execute([$decision, $u['name'] ?? 'Admin', $adminRemarks, $reqId]);

        audit($userId, 'review_ot', 'overtime_requests', (string)$reqId, "Marked as $decision by " . ($u['name'] ?? 'Admin'));

        // Auto-sync approved/updated OT hours with Enterprise Payroll
        if (file_exists(__DIR__ . '/../KMC_Payroll/payroll_engine.php')) {
            try {
                require_once __DIR__ . '/../KMC_Payroll/payroll_engine.php';
                $pStore = kmc_payroll_load_store();
                kmc_payroll_save_store($pStore);
            } catch (Throwable $ePay) {}
        }

        echo json_encode(['ok' => true, 'message' => "Overtime request #$reqId marked as $decision."]);
        exit;
    }

    json_error('Invalid action', 400);
} catch (Throwable $e) {
    json_error('Failed to process overtime request: ' . $e->getMessage(), 500);
}
