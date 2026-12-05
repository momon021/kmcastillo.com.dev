<?php
declare(strict_types=1);

require_once __DIR__ . '/../KMC_Operations/ops_engine.php';

$me  = ops_require_user();
$pdo = ops_db();
ops_require_collection_access($pdo, $me, true);

// Ensure billing_payments table exists
$pdo->exec("
    CREATE TABLE IF NOT EXISTS billing_payments (
        id INT AUTO_INCREMENT PRIMARY KEY,
        billing_id INT NOT NULL,
        engagement_id INT NOT NULL,
        client_id INT NOT NULL,
        soa_no VARCHAR(40) NOT NULL,
        or_reference VARCHAR(100) NOT NULL,
        payment_mode VARCHAR(60) NOT NULL DEFAULT 'Bank Transfer',
        payment_type VARCHAR(40) NOT NULL DEFAULT '50% Down Payment',
        amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
        payment_date DATE NOT NULL,
        remarks VARCHAR(300) NULL,
        proof_file VARCHAR(400) NULL,
        received_by INT NOT NULL,
        received_by_name VARCHAR(150) NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_bp_bill (billing_id),
        INDEX idx_bp_client (client_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");

$action = (string)($_REQUEST['action'] ?? '');

// Strict Segregation of Duties: Block Billing-only actions inside Collection API
$billingOnlyActions = ['issue_soa', 'create_manual_soa', 'send_soa_email', 'update_recurring_schedule', 'request_adjustment'];
if (in_array($action, $billingOnlyActions, true)) {
    http_response_code(403);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode([
        'ok'    => false,
        'error' => 'Segregation of Duties: Creating or editing SOAs/invoices and billing schedules is restricted to the Billing Portal.',
    ]);
    exit;
}

// Live Heartbeat for On-The-Fly Queue Updates (no manual refresh needed)
if ($action === 'live_heartbeat') {
    $st = $pdo->query("SELECT COUNT(*) AS cnt, COALESCE(SUM(amount_paid),0) AS pd, COALESCE(MAX(updated_at),'') AS mx FROM ops_billing_ledger WHERE payment_status NOT IN ('Unbilled','Queued for Billing','')")->fetch(PDO::FETCH_ASSOC);
    $ptpCnt = (int)$pdo->query("SELECT COUNT(*) FROM collection_followups")->fetchColumn();
    $sig = md5(($st['cnt'] ?? 0) . '|' . ($st['pd'] ?? 0) . '|' . ($st['mx'] ?? '') . '|' . $ptpCnt);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode(['ok' => true, 'hash' => $sig, 'issued' => (int)($st['cnt'] ?? 0)]);
    exit;
}

// CSV Export 1: Verified Payments & Official Receipts
if ($action === 'export_collections_csv') {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="KMC_Collections_OR_' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Payment Date', 'OR / Ref No', 'SOA No', 'Client', 'Payment Type', 'Mode', 'Amount (PHP)', 'Verified By', 'Remarks', 'Proof File']);
    $rows = $pdo->query("
        SELECT bp.*, c.name AS client_name
        FROM billing_payments bp
        JOIN ops_clients c ON c.id = bp.client_id
        ORDER BY bp.payment_date DESC, bp.id DESC
    ")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $r) {
        fputcsv($out, [$r['payment_date'], $r['or_reference'], $r['soa_no'], $r['client_name'], $r['payment_type'], $r['payment_mode'], $r['amount'], $r['received_by_name'], $r['remarks'], $r['proof_file']]);
    }
    fclose($out);
    exit;
}

// CSV Export 2: AR Aging Report (Current, 1-30, 31-60, 61-90, Over 90 Days)
if ($action === 'export_aging_csv') {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="KMC_AR_Aging_' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['SOA No', 'Engagement Ref', 'Client', 'Service Line', 'Net Billed', 'Amount Paid', 'Outstanding AR', 'Due Date', 'Days Overdue', 'Aging Bucket', 'Status']);
    $rows = $pdo->query("
        SELECT b.*, c.name AS client_name, e.ref_no
        FROM ops_billing_ledger b
        JOIN ops_clients c ON c.id = b.client_id
        JOIN ops_engagements e ON e.id = b.engagement_id
        WHERE b.payment_status NOT IN ('Unbilled','Queued for Billing','')
        ORDER BY b.due_date ASC, b.created_at DESC
    ")->fetchAll(PDO::FETCH_ASSOC);
    $todayTs = strtotime(date('Y-m-d'));
    foreach ($rows as $r) {
        $net = max(0, (float)$r['total_fee'] + (float)($r['adjustment_amount'] ?? 0) + (float)($r['advances_amount'] ?? 0));
        $bal = max(0, $net - (float)$r['amount_paid']);
        if ($bal <= 0.005) continue;
        $dueTs = !empty($r['due_date']) ? strtotime((string)$r['due_date']) : $todayTs;
        $daysOver = max(0, (int)floor(($todayTs - $dueTs) / 86400));
        $bucket = $daysOver === 0 ? 'Current' : ($daysOver <= 30 ? '1-30 Days' : ($daysOver <= 60 ? '31-60 Days' : ($daysOver <= 90 ? '61-90 Days' : 'Over 90 Days')));
        fputcsv($out, [$r['soa_no'], $r['ref_no'], $r['client_name'], $r['service_line'], number_format($net, 2, '.', ''), number_format((float)$r['amount_paid'], 2, '.', ''), number_format($bal, 2, '.', ''), $r['due_date'], $daysOver, $bucket, $r['payment_status']]);
    }
    fclose($out);
    exit;
}

// CSV Export 3: Monthly Collectible Report (Actual + Future Projected)
if ($action === 'export_monthly_collectibles_csv') {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="KMC_Monthly_Collectible_Report_' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Type', 'Month', 'Issued Billed (PHP)', 'Collected (PHP)', 'Remaining Collectible (PHP)', 'Collection Rate (%)']);

    $rows = $pdo->query("
        SELECT b.due_date, b.created_at, b.total_fee, b.adjustment_amount, b.advances_amount, b.amount_paid
        FROM ops_billing_ledger b
        WHERE b.payment_status NOT IN ('Unbilled','Queued for Billing','')
    ")->fetchAll(PDO::FETCH_ASSOC);
    $byMonth = [];
    foreach ($rows as $r) {
        $ym = !empty($r['due_date']) ? substr((string)$r['due_date'], 0, 7) : substr((string)$r['created_at'], 0, 7);
        $net = max(0, (float)$r['total_fee'] + (float)($r['adjustment_amount'] ?? 0) + (float)($r['advances_amount'] ?? 0));
        $pd  = (float)$r['amount_paid'];
        $bal = max(0, $net - $pd);
        if (!isset($byMonth[$ym])) $byMonth[$ym] = ['billed' => 0.0, 'paid' => 0.0, 'bal' => 0.0];
        $byMonth[$ym]['billed'] += $net;
        $byMonth[$ym]['paid']   += $pd;
        $byMonth[$ym]['bal']    += $bal;
    }
    ksort($byMonth);
    foreach ($byMonth as $ym => $m) {
        $rate = $m['billed'] > 0 ? round(($m['paid'] / $m['billed']) * 100, 1) : 0.0;
        fputcsv($out, ['Issued AR', date('F Y', strtotime($ym . '-01')), number_format($m['billed'], 2, '.', ''), number_format($m['paid'], 2, '.', ''), number_format($m['bal'], 2, '.', ''), $rate . '%']);
    }

    $proj = ops_project_future_billings($pdo, 6);
    foreach ($proj['by_month'] as $fm) {
        fputcsv($out, ['Future Retainer Forecast', $fm['label'], number_format((float)$fm['amount'], 2, '.', ''), '0.00', number_format((float)$fm['amount'], 2, '.', ''), '0.0%']);
    }
    fclose($out);
    exit;
}

header('Content-Type: application/json; charset=UTF-8');

function col_ok(array $data = []): void {
    echo json_encode(array_merge(['ok' => true], $data));
    exit;
}
function col_err(string $msg, int $code = 400): void {
    http_response_code($code);
    echo json_encode(['ok' => false, 'error' => $msg]);
    exit;
}

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        col_err('Method not allowed', 405);
    }
    ops_verify_csrf();

    // 1. Record & Verify Payment (with Proof Upload, Duplicate OR Guard, Overpayment Guard & Auto-Update across modules)
    if ($action === 'record_payment') {
        $billId  = (int)($_POST['billing_id'] ?? 0);
        $amt     = round((float)($_POST['amount_paid'] ?? 0), 2);
        $orRef   = trim((string)($_POST['or_reference'] ?? ''));
        $payMode = trim((string)($_POST['payment_mode'] ?? 'Bank Transfer'));
        $payDate = trim((string)($_POST['payment_date'] ?? date('Y-m-d'))) ?: date('Y-m-d');
        $remarks = trim((string)($_POST['remarks'] ?? ''));
        if ($billId <= 0 || $amt <= 0 || $orRef === '') {
            col_err('Invoice, Payment Amount, and OR / Bank Reference No. are required.');
        }

        $st = $pdo->prepare('SELECT b.*, e.engagement_type, e.dp_waived FROM ops_billing_ledger b JOIN ops_engagements e ON e.id = b.engagement_id WHERE b.id = ? LIMIT 1');
        $st->execute([$billId]);
        $b = $st->fetch(PDO::FETCH_ASSOC);
        if (!$b) col_err('Invoice / SOA record not found.', 404);

        if (in_array((string)$b['payment_status'], ['Unbilled', 'Queued for Billing', ''], true)) {
            col_err('This engagement has not been issued by the Billing Department yet. Billing must issue the SOA first.', 422);
        }
        $isSoaSent = !empty($b['soa_sent_at']) || in_array((string)$b['payment_status'], ['SOA Sent', '50% DP Paid', 'Partial', 'Fully Paid', 'Reminder Sent', 'Overdue / Follow-up', 'Client Disputed', 'Service On Hold'], true) || (float)$b['amount_paid'] > 0;
        if (!$isSoaSent) {
            col_err('Blocked: Billing must send/email this issued SOA to the client first before Collection can receive payment.', 422);
        }

        $netTotal  = max(0, (float)$b['total_fee'] + (float)($b['adjustment_amount'] ?? 0) + (float)($b['advances_amount'] ?? 0));
        $alreadyPd = (float)$b['amount_paid'];
        $remaining = round(max(0, $netTotal - $alreadyPd), 2);
        if ($netTotal > 0 && $remaining <= 0.01) {
            col_err("Blocked: SOA {$b['soa_no']} is already Fully Paid. Duplicate payments are not allowed.");
        }
        if ($netTotal > 0 && $amt > $remaining + 0.01) {
            col_err("Blocked: Payment amount (₱" . number_format($amt, 2) . ") exceeds the remaining open balance of ₱" . number_format($remaining, 2) . ".");
        }

        $dupOr = $pdo->prepare('SELECT id FROM billing_payments WHERE billing_id = ? AND LOWER(TRIM(or_reference)) = LOWER(TRIM(?)) LIMIT 1');
        $dupOr->execute([$billId, $orRef]);
        if ($dupOr->fetchColumn()) {
            col_err("Duplicate OR Blocked: Reference '{$orRef}' has already been recorded for SOA {$b['soa_no']}.");
        }

        // Optional Payment Proof Upload
        $proofPath = null;
        if (!empty($_FILES['payment_proof']['name']) && (int)($_FILES['payment_proof']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
            $ext = strtolower(pathinfo((string)$_FILES['payment_proof']['name'], PATHINFO_EXTENSION));
            if (!in_array($ext, ['pdf', 'png', 'jpg', 'jpeg', 'webp'], true)) {
                col_err('Payment proof must be PDF, PNG, JPG, or WEBP.');
            }
            $upDir = __DIR__ . '/uploads/proofs';
            if (!is_dir($upDir)) @mkdir($upDir, 0775, true);
            $safeName = 'PROOF_' . preg_replace('/[^a-zA-Z0-9_-]/', '', (string)$b['soa_no']) . '_' . date('Ymd_His') . '_' . bin2hex(random_bytes(3)) . '.' . $ext;
            if (move_uploaded_file((string)$_FILES['payment_proof']['tmp_name'], $upDir . '/' . $safeName)) {
                $proofPath = 'uploads/proofs/' . $safeName;
            }
        }

        $newPaid = round($alreadyPd + $amt, 2);
        $dpReq   = (float)$b['dp_required'] > 0 ? (float)$b['dp_required'] : round($netTotal * 0.5, 2);
        $pStatus = 'Partial';
        $pType   = 'Partial Payment';
        if ($newPaid >= $netTotal - 0.01 && $netTotal > 0) {
            $pStatus = 'Fully Paid';
            $pType   = ($alreadyPd > 0) ? 'Final Balance Payment' : '100% Full Payment';
        } elseif ($dpReq > 0 && $newPaid >= $dpReq - 0.01) {
            $pStatus = '50% DP Paid';
            $pType   = '50% Down Payment';
        }

        $pdo->prepare("
            INSERT INTO billing_payments
            (billing_id, engagement_id, client_id, soa_no, or_reference, payment_mode, payment_type, amount, payment_date, remarks, proof_file, received_by, received_by_name)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ")->execute([
            $billId,
            (int)$b['engagement_id'],
            (int)$b['client_id'],
            (string)$b['soa_no'],
            $orRef,
            $payMode,
            $pType,
            $amt,
            $payDate,
            $remarks,
            $proofPath,
            (int)$me['id'],
            (string)$me['full_name'],
        ]);
        $payId = (int)$pdo->lastInsertId();

        $pdo->prepare("UPDATE ops_billing_ledger SET amount_paid=?, payment_status=?, or_reference=?, payment_mode=?, paid_at=NOW() WHERE id=?")
            ->execute([$newPaid, $pStatus, $orRef, $payMode, $billId]);
        $pdo->prepare("UPDATE ops_engagements SET dp_paid_amount=?, billing_status=? WHERE id=?")
            ->execute([$newPaid, $pStatus, (int)$b['engagement_id']]);

        // Automatically mark any Open Promise to Pay on this SOA as Fulfilled
        $pdo->prepare("UPDATE collection_followups SET status='Fulfilled' WHERE billing_id=? AND status='Open' AND followup_type='Promise to Pay'")
            ->execute([$billId]);

        $dispatchedMsg = '';
        if ($pStatus === 'Fully Paid' || $pStatus === '50% DP Paid') {
            $svc = (string)($b['service_line'] ?: 'Monthly');
            $tCount = ops_dispatch_to_service_delivery($pdo, (int)$b['engagement_id'], $svc, $me);
            $dispatchedMsg = $tCount > 0 ? " Auto-dispatched to {$svc} Operations ({$tCount} deliverables created)." : " Cleared for {$svc} Operations.";
        }

        ops_log($pdo, $me, 'Payment Verified', "Verified {$pType} of PHP " . number_format($amt, 2) . " on {$b['soa_no']} (OR: {$orRef}, Mode: {$payMode}). Status: {$pStatus}.{$dispatchedMsg}", (int)$b['client_id'], (int)$b['engagement_id']);
        col_ok([
            'payment_id' => $payId,
            'message'    => "Payment of ₱" . number_format($amt, 2) . " verified (OR: {$orRef}).{$dispatchedMsg}",
        ]);
    }

    // 2. Log Promise to Pay (PTP) or Client Follow-up
    if ($action === 'log_followup') {
        $billId   = (int)($_POST['billing_id'] ?? 0);
        $fType    = trim((string)($_POST['followup_type'] ?? 'Promise to Pay'));
        $contact  = trim((string)($_POST['contact_person'] ?? ''));
        $ptpDate  = trim((string)($_POST['ptp_date'] ?? '')) ?: null;
        $ptpAmt   = round(max(0, (float)($_POST['ptp_amount'] ?? 0)), 2);
        $nextDate = trim((string)($_POST['next_followup_date'] ?? '')) ?: null;
        $notes    = trim((string)($_POST['notes'] ?? ''));

        if ($billId <= 0) col_err('Invalid Invoice / SOA.');
        $st = $pdo->prepare('SELECT * FROM ops_billing_ledger WHERE id = ? LIMIT 1');
        $st->execute([$billId]);
        $b = $st->fetch(PDO::FETCH_ASSOC);
        if (!$b) col_err('SOA not found.', 404);

        $pdo->prepare("
            INSERT INTO collection_followups
            (billing_id, engagement_id, client_id, followup_type, contact_person, ptp_date, ptp_amount, status, notes, next_followup_date, created_by, created_by_name)
            VALUES (?, ?, ?, ?, ?, ?, ?, 'Open', ?, ?, ?, ?)
        ")->execute([
            $billId,
            (int)$b['engagement_id'],
            (int)$b['client_id'],
            $fType,
            $contact,
            $ptpDate,
            $ptpAmt,
            $notes,
            $nextDate,
            (int)$me['id'],
            (string)$me['full_name'],
        ]);

        ops_log($pdo, $me, 'Collection Follow-up', "Logged {$fType} on {$b['soa_no']}" . ($ptpDate ? " (PTP: {$ptpDate}, ₱" . number_format($ptpAmt, 2) . ")" : '') . ". {$notes}", (int)$b['client_id'], (int)$b['engagement_id']);
        col_ok(['message' => "{$fType} logged for {$b['soa_no']}."]);
    }

    // 3. Update Follow-up / PTP Status
    if ($action === 'update_followup_status') {
        $fid    = (int)($_POST['followup_id'] ?? 0);
        $status = trim((string)($_POST['status'] ?? 'Closed'));
        if ($fid <= 0 || !in_array($status, ['Open', 'Fulfilled', 'Broken', 'Closed'], true)) {
            col_err('Invalid follow-up status update.');
        }
        $pdo->prepare('UPDATE collection_followups SET status=? WHERE id=?')->execute([$status, $fid]);
        col_ok(['message' => "Follow-up status updated to {$status}."]);
    }

    // 4. Dispatch Paid/Cleared Engagement to Operations
    if ($action === 'dispatch_to_delivery') {
        $billId = (int)($_POST['billing_id'] ?? 0);
        if ($billId <= 0) col_err('Invalid Billing ID.');
        $st = $pdo->prepare('SELECT b.*, e.engagement_type, e.dp_waived FROM ops_billing_ledger b JOIN ops_engagements e ON e.id = b.engagement_id WHERE b.id = ? LIMIT 1');
        $st->execute([$billId]);
        $b = $st->fetch(PDO::FETCH_ASSOC);
        if (!$b) col_err('Invoice record not found.', 404);

        $netTotal = max(0, (float)$b['total_fee'] + (float)($b['adjustment_amount'] ?? 0) + (float)($b['advances_amount'] ?? 0));
        $dpReq = (float)$b['dp_required'] > 0 ? (float)$b['dp_required'] : round($netTotal * 0.5, 2);
        if ((float)$b['amount_paid'] < $dpReq && empty($b['dp_waived']) && empty($b['owner_approved_by'])) {
            col_err('Cannot dispatch to Service Delivery before 50% Down Payment / Full Payment is verified or Owner / Admin approves a Special Case.', 422);
        }
        $svc = (string)($b['service_line'] ?: 'Monthly');
        $tCount = ops_dispatch_to_service_delivery($pdo, (int)$b['engagement_id'], $svc, $me);
        col_ok(['message' => "Dispatched to {$svc} Operations" . ($tCount > 0 ? " ({$tCount} deliverables created)." : '.')]);
    }

    // 5. Request Owner Clearance (Proceed Without Payment — Special Case)
    if ($action === 'request_owner_clearance') {
        $billId = (int)($_POST['billing_id'] ?? 0);
        $reason = trim((string)($_POST['reason'] ?? ''));
        if ($billId <= 0 || $reason === '') {
            col_err('Invoice and justification reason are required.');
        }
        $st = $pdo->prepare('SELECT b.*, c.name AS client_name FROM ops_billing_ledger b JOIN ops_clients c ON c.id = b.client_id WHERE b.id = ? LIMIT 1');
        $st->execute([$billId]);
        $b = $st->fetch(PDO::FETCH_ASSOC);
        if (!$b) col_err('Invoice not found.', 404);

        $pdo->prepare('UPDATE ops_billing_ledger SET payment_status=?, special_case_note=? WHERE id=?')
            ->execute(['Pending Owner Approval', $reason, $billId]);
        $pdo->prepare("
            INSERT INTO ops_approvals (engagement_id, client_id, approval_type, department, title, details, amount, status, requested_by, requested_by_name)
            VALUES (?, ?, 'Special Case (No DP)', 'Collection', ?, ?, ?, 'Pending', ?, ?)
        ")->execute([
            (int)$b['engagement_id'],
            (int)$b['client_id'],
            "Special Case Clearance: {$b['soa_no']} — {$b['client_name']}",
            $reason,
            (float)$b['total_fee'],
            (int)$me['id'],
            (string)$me['full_name'],
        ]);
        ops_log($pdo, $me, 'Special Case Requested', "Requested Owner / Admin clearance to proceed without 50% DP on {$b['soa_no']}. Reason: {$reason}", (int)$b['client_id'], (int)$b['engagement_id']);
        col_ok(['message' => "Special Case clearance submitted for Owner / Admin approval."]);
    }

    // 6. Decide Special Case (Owners / Admin only)
    if ($action === 'decide_special_case') {
        if (!ops_is_owner($me) && empty($me['is_exec'])) {
            col_err('Only Owners / Administrators can approve or reject Special Case clearances.', 403);
        }
        $billId   = (int)($_POST['billing_id'] ?? 0);
        $decision = trim((string)($_POST['decision'] ?? ''));
        $remarks  = trim((string)($_POST['remarks'] ?? ''));
        if ($billId <= 0 || !in_array($decision, ['Approved', 'Rejected'], true)) {
            col_err('Invalid Special Case decision.');
        }
        $st = $pdo->prepare('SELECT * FROM ops_billing_ledger WHERE id = ? LIMIT 1');
        $st->execute([$billId]);
        $b = $st->fetch(PDO::FETCH_ASSOC);
        if (!$b) col_err('Invoice not found.', 404);

        if ($decision === 'Approved') {
            $pdo->prepare("UPDATE ops_billing_ledger SET payment_status='Owner Approved (Special Case)', owner_approved_by=? WHERE id=?")
                ->execute([(string)$me['full_name'], $billId]);
            $pdo->prepare("UPDATE ops_engagements SET dp_waived=1, dp_waived_by=?, billing_status='Owner Approved (Special Case)' WHERE id=?")
                ->execute([(string)$me['full_name'], (int)$b['engagement_id']]);
            $svc = (string)($b['service_line'] ?: 'Monthly');
            ops_dispatch_to_service_delivery($pdo, (int)$b['engagement_id'], $svc, $me);
        } else {
            $pdo->prepare("UPDATE ops_billing_ledger SET payment_status='SOA Sent' WHERE id=?")->execute([$billId]);
        }

        $pdo->prepare("UPDATE ops_approvals SET status=?, decided_by=?, decided_by_name=?, decision_remarks=?, decided_at=NOW() WHERE engagement_id=? AND status='Pending'")
            ->execute([$decision, (int)$me['id'], (string)$me['full_name'], $remarks, (int)$b['engagement_id']]);

        ops_log($pdo, $me, "Special Case {$decision}", "Special Case on {$b['soa_no']} {$decision}. {$remarks}", (int)$b['client_id'], (int)$b['engagement_id']);
        col_ok(['message' => "Special Case {$decision}."]);
    }

    // 7. Validate or Dispute Client Advances added by Billing
    if ($action === 'validate_advance') {
        $advId    = (int)($_POST['advance_id'] ?? 0);
        $decision = in_array($_POST['decision'] ?? '', ['Validated', 'Disputed'], true) ? (string)$_POST['decision'] : '';
        $notes    = trim((string)($_POST['validation_notes'] ?? ''));
        if ($advId <= 0 || $decision === '') {
            col_err('Valid Advance ID and decision (Validated or Disputed) are required.');
        }

        $st = $pdo->prepare('SELECT a.*, b.soa_no FROM billing_advances a JOIN ops_billing_ledger b ON b.id = a.billing_id WHERE a.id = ? LIMIT 1');
        $st->execute([$advId]);
        $adv = $st->fetch(PDO::FETCH_ASSOC);
        if (!$adv) col_err('Advance record not found.', 404);

        $pdo->prepare('UPDATE billing_advances SET status=?, validated_by=?, validated_by_name=?, validation_notes=?, validated_at=NOW() WHERE id=?')
            ->execute([$decision, (int)$me['id'], (string)$me['full_name'], $notes, $advId]);

        $billId = (int)$adv['billing_id'];
        $sumAdv = (float)$pdo->query("SELECT COALESCE(SUM(amount), 0) FROM billing_advances WHERE billing_id = {$billId} AND status <> 'Disputed'")->fetchColumn();
        $advRows = $pdo->query("SELECT description, amount FROM billing_advances WHERE billing_id = {$billId} AND status <> 'Disputed' ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
        $advNoteStr = implode(' | ', array_map(fn($x) => $x['description'] . ' (₱' . number_format((float)$x['amount'], 2) . ')', $advRows));
        $pdo->prepare('UPDATE ops_billing_ledger SET advances_amount=?, advances_note=? WHERE id=?')
            ->execute([$sumAdv, $advNoteStr, $billId]);

        ops_log($pdo, $me, "Advance {$decision}", "{$decision} advance '{$adv['description']}' (PHP " . number_format((float)$adv['amount'], 2) . ") on {$adv['soa_no']}." . ($notes ? " Notes: {$notes}" : ''), (int)$adv['client_id'], (int)$adv['engagement_id']);
        col_ok(['message' => "Advance on {$adv['soa_no']} marked as {$decision}."]);
    }

    // 8. Update Non-Payment / Unpaid Collection Status
    if ($action === 'update_nonpayment_status') {
        $billId   = (int)($_POST['billing_id'] ?? 0);
        $newSt    = trim((string)($_POST['nonpay_status'] ?? ''));
        $remarks  = trim((string)($_POST['remarks'] ?? ''));
        $nextDate = trim((string)($_POST['next_followup_date'] ?? ''));
        $allowed  = [
            'Reminder Sent',
            'Overdue / Follow-up',
            'Client Disputed',
            'Service On Hold',
            'Defaulted / Cancelled',
            'Write-Off / Uncollectible',
            'SOA Sent',
        ];
        if ($billId <= 0 || !in_array($newSt, $allowed, true)) {
            col_err('Please select a valid non-payment / collection status.');
        }
        if ($remarks === '' && $newSt !== 'SOA Sent') {
            col_err('Please enter a brief reason or follow-up remark.');
        }

        $st = $pdo->prepare('SELECT b.*, c.name AS company_name FROM ops_billing_ledger b JOIN ops_clients c ON c.id = b.client_id WHERE b.id = ? LIMIT 1');
        $st->execute([$billId]);
        $b = $st->fetch(PDO::FETCH_ASSOC);
        if (!$b) col_err('SOA record not found.', 404);
        if ((string)$b['payment_status'] === 'Fully Paid') {
            col_err('This SOA is already Fully Paid.');
        }

        try {
            $pdo->exec('ALTER TABLE ops_billing_ledger ADD COLUMN collection_remarks VARCHAR(255) NULL');
        } catch (Throwable $e) {}

        $remarkSave = $remarks !== '' ? mb_substr($remarks . ($nextDate !== '' ? " (Next follow-up: {$nextDate})" : ''), 0, 250) : null;
        $pdo->prepare('UPDATE ops_billing_ledger SET payment_status = ?, collection_remarks = ? WHERE id = ?')
            ->execute([$newSt, $remarkSave, $billId]);

        // Sync status to Operations Engagement
        $engId = (int)($b['engagement_id'] ?? 0);
        if ($engId > 0) {
            if ($newSt === 'Service On Hold') {
                $pdo->prepare("UPDATE ops_engagements SET billing_status = ?, priority_tag = 'ON HOLD' WHERE id = ?")
                    ->execute([$newSt, $engId]);
            } elseif (in_array($newSt, ['Defaulted / Cancelled', 'Write-Off / Uncollectible'], true)) {
                $pdo->prepare("UPDATE ops_engagements SET billing_status = ?, priority_tag = 'CANCELLED' WHERE id = ?")
                    ->execute([$newSt, $engId]);
            } else {
                $pdo->prepare('UPDATE ops_engagements SET billing_status = ? WHERE id = ?')
                    ->execute([$newSt, $engId]);
            }
        }

        if ($nextDate !== '' || $remarks !== '') {
            try {
                $pdo->prepare("INSERT INTO collection_followups (billing_id, client_id, contact_person, ptp_date, promised_amount, notes, status, logged_by, logged_by_name) VALUES (?, ?, ?, ?, ?, ?, 'Open', ?, ?)")
                    ->execute([
                        $billId,
                        (int)$b['client_id'],
                        (string)($b['company_name'] ?? ''),
                        $nextDate !== '' ? $nextDate : date('Y-m-d', strtotime('+3 days')),
                        max(0, (float)$b['total_fee'] + (float)($b['adjustment_amount'] ?? 0) + (float)($b['advances_amount'] ?? 0) - (float)$b['amount_paid']),
                        "[{$newSt}] {$remarks}",
                        (int)$me['id'],
                        (string)$me['full_name'],
                    ]);
            } catch (Throwable $e) {}
        }

        ops_log(
            $pdo,
            $me,
            "Collection Status: {$newSt}",
            "{$b['soa_no']} ({$b['company_name']}) marked as [{$newSt}]." . ($remarks !== '' ? " Remarks: {$remarks}" : '') . ($nextDate !== '' ? " Next follow-up: {$nextDate}" : ''),
            (int)$b['client_id'],
            $engId ?: null
        );
        col_ok(['message' => "{$b['soa_no']} updated to [{$newSt}]."]);
    }

    col_err('Unknown Collection action: ' . $action, 404);
} catch (Throwable $e) {
    col_err($e->getMessage(), 500);
}
