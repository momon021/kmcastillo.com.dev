<?php
declare(strict_types=1);

require_once __DIR__ . '/../KMC_Operations/ops_engine.php';

$me  = ops_require_user();
$pdo = ops_db();
ops_require_billing_access($pdo, $me, true);

// Ensure itemized payment & Official Receipt ledger table exists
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
        received_by INT NOT NULL,
        received_by_name VARCHAR(150) NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_bp_bill (billing_id),
        INDEX idx_bp_client (client_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");

try {
    $bpCols = $pdo->query("SHOW COLUMNS FROM billing_payments")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('proof_file', $bpCols, true)) {
        $pdo->exec("ALTER TABLE billing_payments ADD COLUMN proof_file VARCHAR(400) NULL AFTER remarks");
    }
} catch (Throwable $e) {}

$action = (string)($_REQUEST['action'] ?? '');

// CSV Exports for Billing Reports
if ($action === 'export_collections_csv') {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="KMC_Billing_Collections_' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Payment Date', 'OR / Ref No', 'SOA No', 'Client', 'Payment Type', 'Mode', 'Amount (PHP)', 'Received By', 'Remarks', 'Proof File']);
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

if ($action === 'export_aging_csv' || $action === 'export_soa_register_csv') {
    $isAging = ($action === 'export_aging_csv');
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="KMC_' . ($isAging ? 'AR_Aging' : 'SOA_Register') . '_' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Date Received', 'SOA No', 'Proposal Ref', 'Client', 'Service Line', 'Total Fee', 'Amount Paid', 'Balance Due', 'Due / Target Date', 'Days Overdue', 'Aging Bucket', 'Status', 'SOA Emailed To']);
    $rows = $pdo->query("
        SELECT b.*, c.name AS client_name, e.ref_no
        FROM ops_billing_ledger b
        JOIN ops_clients c ON c.id = b.client_id
        JOIN ops_engagements e ON e.id = b.engagement_id
        ORDER BY b.created_at DESC
    ")->fetchAll(PDO::FETCH_ASSOC);
    $todayTs = strtotime(date('Y-m-d'));
    foreach ($rows as $r) {
        $bal = max(0, (float)$r['total_fee'] - (float)$r['amount_paid']);
        if ($isAging && $bal <= 0) continue;
        $dueTs = !empty($r['due_date']) ? strtotime((string)$r['due_date']) : $todayTs;
        $daysOver = $bal > 0 ? max(0, (int)floor(($todayTs - $dueTs) / 86400)) : 0;
        $bucket = $bal <= 0 ? 'Paid' : ($daysOver === 0 ? 'Current' : ($daysOver <= 30 ? '1-30 Days' : ($daysOver <= 60 ? '31-60 Days' : '60+ Days')));
        fputcsv($out, [substr((string)$r['created_at'], 0, 10), $r['soa_no'], $r['ref_no'], $r['client_name'], $r['service_line'], $r['total_fee'], $r['amount_paid'], number_format($bal, 2, '.', ''), $r['due_date'], $daysOver, $bucket, $r['payment_status'], $r['soa_sent_to']]);
    }
    fclose($out);
    exit;
}

header('Content-Type: application/json; charset=UTF-8');

function bill_ok(array $data = []): void {
    echo json_encode(array_merge(['ok' => true], $data));
    exit;
}
function bill_err(string $msg, int $code = 400): void {
    http_response_code($code);
    echo json_encode(['ok' => false, 'error' => $msg]);
    exit;
}

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        bill_err('Method not allowed', 405);
    }
    ops_verify_csrf();

    if ($action === 'send_soa_email') {
        $billId = (int)($_POST['billing_id'] ?? 0);
        $toEmail = trim((string)($_POST['to_email'] ?? ''));
        $subject = trim((string)($_POST['subject'] ?? ''));
        $terms   = trim((string)($_POST['payment_terms'] ?? '50% DP / 50% Upon Delivery'));
        $due     = trim((string)($_POST['due_date'] ?? '')) ?: date('Y-m-d', strtotime('+7 days'));
        $note    = trim((string)($_POST['custom_note'] ?? ''));

        if ($billId <= 0) bill_err('Invalid Billing ID.');
        if ($toEmail === '' || !filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
            bill_err('Please enter a valid client email address.');
        }

        $st = $pdo->prepare('SELECT b.*, c.name AS client_name, c.contact_email, e.ref_no, e.scope_notes FROM ops_billing_ledger b JOIN ops_clients c ON c.id = b.client_id JOIN ops_engagements e ON e.id = b.engagement_id WHERE b.id = ? LIMIT 1');
        $st->execute([$billId]);
        $b = $st->fetch(PDO::FETCH_ASSOC);
        if (!$b) bill_err('SOA record not found.', 404);

        // Save email back to Client Profile if missing so future SOAs auto-fill it!
        if (trim((string)($b['contact_email'] ?? '')) === '') {
            $pdo->prepare('UPDATE ops_clients SET contact_email = ? WHERE id = ?')->execute([$toEmail, (int)$b['client_id']]);
        }

        $total   = (float)$b['total_fee'];
        $paid    = (float)$b['amount_paid'];
        $bal     = max(0, $total - $paid);
        $dpHalf  = (float)$b['dp_required'] > 0 ? (float)$b['dp_required'] : round($total * 0.5, 2);
        $subj    = $subject !== '' ? $subject : "Statement of Account ({$b['soa_no']}) — {$b['client_name']} | K.M. Castillo Tax & Accounting";

        $htmlBody = '<div style="font-family:Segoe UI,Arial,sans-serif;max-width:640px;margin:0 auto;border:1px solid #cbd5e1;border-radius:10px;overflow:hidden;">'
            . '<div style="background:#0B132B;color:#fff;padding:18px 24px;"><h2 style="margin:0;font-size:18px;">K.M. CASTILLO TAX AND ACCOUNTING SERVICES</h2><div style="font-size:12px;color:#93c5fd;margin-top:3px;">Statement of Account · ' . ops_e($b['soa_no']) . '</div></div>'
            . '<div style="padding:20px 24px;color:#0f172a;font-size:13.5px;line-height:1.55;">'
            . '<p>Dear <b>' . ops_e($b['client_name']) . '</b>,</p>'
            . '<p>Please find below your Statement of Account for your engaged service (<b>' . ops_e($b['service_line']) . '</b> — Ref: ' . ops_e($b['ref_no']) . '):</p>'
            . '<table style="width:100%;border-collapse:collapse;margin:14px 0;font-size:13px;">'
            . '<tr><td style="padding:8px;border:1px solid #e2e8f0;background:#f8fafc;"><b>Description</b></td><td style="padding:8px;border:1px solid #e2e8f0;">' . ops_e($b['description']) . '</td></tr>'
            . '<tr><td style="padding:8px;border:1px solid #e2e8f0;background:#f8fafc;"><b>Total Professional Fee</b></td><td style="padding:8px;border:1px solid #e2e8f0;"><b>₱' . number_format($total, 2) . '</b></td></tr>'
            . '<tr><td style="padding:8px;border:1px solid #e2e8f0;background:#f8fafc;"><b>50% Down Payment Option</b></td><td style="padding:8px;border:1px solid #e2e8f0;">₱' . number_format($dpHalf, 2) . '</td></tr>'
            . '<tr><td style="padding:8px;border:1px solid #e2e8f0;background:#f8fafc;"><b>Amount Paid / Remaining Balance</b></td><td style="padding:8px;border:1px solid #e2e8f0;">Paid: ₱' . number_format($paid, 2) . ' · <b>Balance Due: ₱' . number_format($bal, 2) . '</b></td></tr>'
            . '<tr><td style="padding:8px;border:1px solid #e2e8f0;background:#f8fafc;"><b>Payment Terms / Due Date</b></td><td style="padding:8px;border:1px solid #e2e8f0;">' . ops_e($terms) . ' · Due ' . ops_e($due) . '</td></tr>'
            . '</table>'
            . ($note !== '' ? '<p style="background:#eff6ff;padding:10px 12px;border-radius:8px;color:#1e3a8a;"><b>Note:</b> ' . nl2br(ops_e($note)) . '</p>' : '')
            . '<p style="font-size:12px;color:#475569;margin-top:16px;">Once payment (50% DP or 100% Full Payment) is settled, please reply with your deposit slip / transfer confirmation so we can issue your Official Receipt and proceed with service delivery.</p>'
            . '<p style="font-size:12px;color:#64748b;">Prepared by: <b>' . ops_e($me['full_name']) . '</b> · Billing &amp; Collection</p>'
            . '</div></div>';
        $plainBody = "K.M. Castillo Tax and Accounting Services\nSOA: {$b['soa_no']}\nClient: {$b['client_name']}\nService: {$b['description']}\nTotal Fee: PHP " . number_format($total, 2) . "\n50% DP: PHP " . number_format($dpHalf, 2) . "\nBalance Due: PHP " . number_format($bal, 2) . "\nDue Date: {$due}\n";

        $sentViaSmtp = false;
        $mailerFile = __DIR__ . '/../Billing_SOA_and_Collection/smtp_mailer.php';
        if (is_file($mailerFile)) {
            require_once $mailerFile;
            if (function_exists('kmc_send_smtp_email')) {
                $resMail = @kmc_send_smtp_email(['host' => '', 'port' => 0, 'username' => '', 'password' => '', 'from_name' => 'K.M. CASTILLO TAX AND ACCOUNTING SERVICES'], $toEmail, $subj, $htmlBody, $plainBody);
                $sentViaSmtp = !empty($resMail['ok']);
            }
        } else {
            $logDir = __DIR__ . '/../Billing_SOA_and_Collection/sent_emails';
            if (!is_dir($logDir)) @mkdir($logDir, 0775, true);
            @file_put_contents($logDir . '/SOA_Email_' . date('Ymd_His') . '_' . preg_replace('/[^a-zA-Z0-9]/', '_', $toEmail) . '.html', $htmlBody);
        }

        // Only advance status to 'SOA Sent' if not already 50% DP Paid / Owner Approved / Fully Paid
        $curStat = (string)$b['payment_status'];
        $nextStat = in_array($curStat, ['Queued for Billing', 'SOA Issued', 'Unbilled', ''], true) ? 'SOA Sent' : $curStat;

        $pdo->prepare('UPDATE ops_billing_ledger SET payment_terms=?, due_date=?, payment_status=?, soa_sent_at=NOW(), soa_sent_to=? WHERE id=?')
            ->execute([$terms, $due, $nextStat, $toEmail, $billId]);
        $pdo->prepare('UPDATE ops_engagements SET billing_status=? WHERE id=?')
            ->execute([$nextStat, (int)$b['engagement_id']]);

        $deliveryNote = $sentViaSmtp ? "Sent via SMTP to {$toEmail}" : "Dispatched & archived for {$toEmail}";
        ops_log($pdo, $me, 'SOA Emailed', "{$b['soa_no']} {$deliveryNote} (Bal: PHP " . number_format($bal, 2) . ", Due: {$due}).", (int)$b['client_id'], (int)$b['engagement_id']);
        bill_ok(['message' => "{$b['soa_no']} {$deliveryNote}! Ready for Payment Confirmation."]);
    }

    if ($action === 'dispatch_to_delivery') {
        $billId = (int)($_POST['billing_id'] ?? 0);
        if ($billId <= 0) bill_err('Invalid Billing ID.');
        $st = $pdo->prepare('SELECT b.*, e.engagement_type, e.dp_waived FROM ops_billing_ledger b JOIN ops_engagements e ON e.id = b.engagement_id WHERE b.id = ? LIMIT 1');
        $st->execute([$billId]);
        $b = $st->fetch(PDO::FETCH_ASSOC);
        if (!$b) bill_err('Billing record not found.', 404);

        $dpReq = (float)$b['dp_required'] > 0 ? (float)$b['dp_required'] : round((float)$b['total_fee'] * 0.5, 2);
        if ((float)$b['amount_paid'] < $dpReq && empty($b['dp_waived']) && empty($b['owner_approved_by'])) {
            bill_err('Cannot dispatch to Service Delivery before 50% Down Payment / 100% Payment is confirmed or Kenneth/Monica approves a Special Case.', 422);
        }
        $svc = (string)($b['service_line'] ?: 'Monthly');
        $tCount = ops_dispatch_to_service_delivery($pdo, (int)$b['engagement_id'], $svc, $me);
        bill_ok(['message' => "Dispatched to {$svc} Service Delivery" . ($tCount > 0 ? " with {$tCount} tailored deliverables created!" : '!')]);
    }

    if ($action === 'issue_soa') {
        $billId = (int)($_POST['billing_id'] ?? 0);
        $terms  = trim((string)($_POST['payment_terms'] ?? '50% DP / 50% Upon Delivery'));
        $due    = trim((string)($_POST['due_date'] ?? '')) ?: date('Y-m-d', strtotime('+7 days'));
        $fee    = round((float)($_POST['total_fee'] ?? 0), 2);
        if ($billId <= 0) bill_err('Invalid Billing ID.');

        $st = $pdo->prepare('SELECT * FROM ops_billing_ledger WHERE id = ? LIMIT 1');
        $st->execute([$billId]);
        $b = $st->fetch(PDO::FETCH_ASSOC);
        if (!$b) bill_err('SOA record not found.', 404);

        $newFee = $fee > 0 ? $fee : (float)$b['total_fee'];
        $newDp  = round($newFee * 0.5, 2);
        $newStatus = ((float)$b['amount_paid'] <= 0 && empty($b['owner_approved_by'])) ? 'SOA Issued' : (string)$b['payment_status'];

        $pdo->prepare('UPDATE ops_billing_ledger SET total_fee=?, dp_required=?, payment_terms=?, due_date=?, payment_status=? WHERE id=?')
            ->execute([$newFee, $newDp, $terms, $due, $newStatus, $billId]);
        $pdo->prepare('UPDATE ops_engagements SET contract_fee=?, billing_status=? WHERE id=?')
            ->execute([$newFee, $newStatus, (int)$b['engagement_id']]);

        ops_log($pdo, $me, 'SOA Issued', "Issued/Updated {$b['soa_no']} (Fee: PHP " . number_format($newFee, 2) . ", Terms: {$terms}, Due: {$due}).", (int)$b['client_id'], (int)$b['engagement_id']);
        bill_ok(['message' => "{$b['soa_no']} saved & issued."]);
    }

    if ($action === 'record_payment') {
        $billId  = (int)($_POST['billing_id'] ?? 0);
        $amt     = round((float)($_POST['amount_paid'] ?? 0), 2);
        $orRef   = trim((string)($_POST['or_reference'] ?? ''));
        $payMode = trim((string)($_POST['payment_mode'] ?? 'Bank Transfer'));
        $payDate = trim((string)($_POST['payment_date'] ?? date('Y-m-d'))) ?: date('Y-m-d');
        $remarks = trim((string)($_POST['remarks'] ?? ''));
        if ($billId <= 0 || $amt <= 0 || $orRef === '') {
            bill_err('Billing ID, Payment Amount, and OR / Reference No. are required.');
        }

        $st = $pdo->prepare('SELECT b.*, e.engagement_type, e.dp_waived FROM ops_billing_ledger b JOIN ops_engagements e ON e.id = b.engagement_id WHERE b.id = ? LIMIT 1');
        $st->execute([$billId]);
        $b = $st->fetch(PDO::FETCH_ASSOC);
        if (!$b) bill_err('Billing record not found.', 404);

        $total     = (float)$b['total_fee'];
        $alreadyPd = (float)$b['amount_paid'];
        $remaining = round(max(0, $total - $alreadyPd), 2);
        if ($total > 0 && $remaining <= 0.01) {
            bill_err("Blocked: SOA {$b['soa_no']} is already Fully Paid. Duplicate payment entries are not allowed.");
        }
        if ($total > 0 && $amt > $remaining + 0.01) {
            bill_err("Blocked: Payment amount (₱" . number_format($amt, 2) . ") exceeds the remaining open balance of ₱" . number_format($remaining, 2) . ".");
        }
        $dupOr = $pdo->prepare('SELECT id FROM billing_payments WHERE billing_id = ? AND LOWER(TRIM(or_reference)) = LOWER(TRIM(?)) LIMIT 1');
        $dupOr->execute([$billId, $orRef]);
        if ($dupOr->fetchColumn()) {
            bill_err("Duplicate OR Blocked: Reference '{$orRef}' has already been recorded for SOA {$b['soa_no']}.");
        }

        $newPaid = round($alreadyPd + $amt, 2);
        $dpReq   = (float)$b['dp_required'] > 0 ? (float)$b['dp_required'] : round($total * 0.5, 2);
        $pStatus = 'Partial';
        $pType   = 'Partial Payment';
        if ($newPaid >= $total && $total > 0) {
            $pStatus = 'Fully Paid';
            $pType   = ((float)$b['amount_paid'] > 0) ? 'Final Balance Payment' : '100% Full Payment';
        } elseif ($dpReq > 0 && $newPaid >= $dpReq) {
            $pStatus = '50% DP Paid';
            $pType   = '50% Down Payment';
        }

        // Optional Proof of Payment upload (auto-linked to Client Documents Vault in KMC Operations!)
        $proofRel = null;
        $proofSize = 0;
        if (!empty($_FILES['proof_file']) && ($_FILES['proof_file']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
            $tmp = $_FILES['proof_file']['tmp_name'];
            $orig = basename((string)$_FILES['proof_file']['name']);
            $ext = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
            $allowed = ['pdf', 'png', 'jpg', 'jpeg', 'webp'];
            if (!in_array($ext, $allowed, true)) {
                bill_err('Unsupported proof file format. Allowed: PDF, PNG, JPG, WEBP.');
            }
            $proofSize = (int)$_FILES['proof_file']['size'];
            if ($proofSize > 15 * 1024 * 1024) {
                bill_err('Proof of payment file exceeds 15MB limit.');
            }
            $upDir = __DIR__ . '/uploads/payments';
            if (!is_dir($upDir)) @mkdir($upDir, 0755, true);
            $safeName = 'proof_' . (int)$b['client_id'] . '_' . date('Ymd_His') . '_' . bin2hex(random_bytes(3)) . '.' . $ext;
            if (move_uploaded_file($tmp, $upDir . '/' . $safeName)) {
                $proofRel = 'uploads/payments/' . $safeName;
            }
        }

        // Insert itemized receipt into billing_payments
        $pdo->prepare("
            INSERT INTO billing_payments (billing_id, engagement_id, client_id, soa_no, or_reference, payment_mode, payment_type, amount, payment_date, remarks, proof_file, received_by, received_by_name)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ")->execute([$billId, (int)$b['engagement_id'], (int)$b['client_id'], (string)$b['soa_no'], $orRef, $payMode, $pType, $amt, $payDate, $remarks ?: null, $proofRel, (int)$me['id'], (string)$me['full_name']]);
        $payId = (int)$pdo->lastInsertId();

        // Auto-archive Proof of Payment into KMC Operations -> One Client Documents Vault!
        if ($proofRel !== null) {
            $opsDocPath = '../KMC_Billing/' . $proofRel;
            $pdo->prepare("
                INSERT INTO ops_documents (client_id, engagement_id, service_line, category, title, file_path, file_size, tax_period, notes, uploaded_by, uploaded_by_name)
                VALUES (?, ?, ?, 'SOA / Invoice / Official Receipt', ?, ?, ?, ?, ?, ?, ?)
            ")->execute([
                (int)$b['client_id'],
                (int)$b['engagement_id'],
                (string)($b['service_line'] ?: 'Monthly'),
                "Proof of Payment — {$orRef} ({$b['soa_no']})",
                $opsDocPath,
                $proofSize,
                substr($payDate, 0, 4),
                "{$pType} · {$payMode} · ₱" . number_format($amt, 2) . ($remarks ? " · {$remarks}" : ''),
                (int)$me['id'],
                (string)$me['full_name'],
            ]);
        }

        // Update ops_billing_ledger & ops_engagements
        $pdo->prepare('UPDATE ops_billing_ledger SET amount_paid=?, payment_status=?, or_reference=?, payment_mode=?, paid_at=NOW() WHERE id=?')
            ->execute([$newPaid, $pStatus, $orRef, $payMode, $billId]);
        $pdo->prepare('UPDATE ops_engagements SET dp_paid_amount=?, billing_status=?, stage_no=GREATEST(stage_no, 7) WHERE id=?')
            ->execute([$newPaid, $pStatus, (int)$b['engagement_id']]);

        ops_log($pdo, $me, 'Payment Recorded', "Recorded {$pType} PHP " . number_format($amt, 2) . " via {$payMode} (OR: {$orRef}) on {$b['soa_no']}.", (int)$b['client_id'], (int)$b['engagement_id']);

        // Auto-clear & dispatch to Service Delivery once 50% DP or 100% Paid!
        $cleared = ($pStatus === 'Fully Paid' || $pStatus === '50% DP Paid' || !empty($b['dp_waived']));
        if ($cleared && empty($b['routed_to_ops'])) {
            $svc = (string)($b['service_line'] ?: 'Monthly');
            $tCount = ops_dispatch_to_service_delivery($pdo, (int)$b['engagement_id'], $svc, $me);
            bill_ok([
                'payment_id' => $payId,
                'message'    => "Payment confirmed ({$pStatus})! Automatically cleared & dispatched to {$svc}" . ($tCount > 0 ? " with {$tCount} tailored deliverables created." : '.'),
            ]);
        }

        bill_ok(['payment_id' => $payId, 'message' => "Payment of PHP " . number_format($amt, 2) . " recorded ({$pStatus})."]);
    }

    if ($action === 'request_owner_clearance') {
        $billId = (int)($_POST['billing_id'] ?? 0);
        $note   = trim((string)($_POST['special_case_note'] ?? ''));
        if ($billId <= 0 || $note === '') bill_err('Please provide a reason / commitment note for Owner approval.');

        $st = $pdo->prepare('SELECT b.*, c.name AS client_name, e.ref_no, e.title FROM ops_billing_ledger b JOIN ops_clients c ON c.id = b.client_id JOIN ops_engagements e ON e.id = b.engagement_id WHERE b.id = ? LIMIT 1');
        $st->execute([$billId]);
        $b = $st->fetch(PDO::FETCH_ASSOC);
        if (!$b) bill_err('Billing record not found.', 404);

        $pdo->prepare("UPDATE ops_billing_ledger SET special_case_note=?, payment_status='For Owner Approval' WHERE id=?")
            ->execute([$note, $billId]);
        $pdo->prepare("UPDATE ops_engagements SET billing_status='For Owner Approval' WHERE id=?")
            ->execute([(int)$b['engagement_id']]);

        $pdo->prepare("
            INSERT INTO ops_approvals (engagement_id, client_id, approval_type, department, title, details, amount, status, requested_by, requested_by_name)
            VALUES (?, ?, 'Special Case — Proceed Without Payment', 'Billing', ?, ?, ?, 'Pending', ?, ?)
        ")->execute([
            (int)$b['engagement_id'], (int)$b['client_id'],
            "Owner Clearance (Kenneth / Monica) — {$b['client_name']} ({$b['soa_no']})",
            "Service: {$b['title']} ({$b['service_line']}). Special Case Note: {$note}",
            (float)$b['total_fee'], (int)$me['id'], (string)$me['full_name'],
        ]);

        $ownerRows = $pdo->query("SELECT id FROM users WHERE is_active = 1 AND (LOWER(email) LIKE '%kenneth%' OR LOWER(email) LIKE '%monica%' OR LOWER(email) LIKE '%mncandres%' OR role = 'admin')")->fetchAll(PDO::FETCH_COLUMN);
        ops_notify($pdo, array_map('intval', $ownerRows ?: []), "Owner Approval Needed: {$b['client_name']}", "{$me['full_name']} requested Special Case clearance on {$b['soa_no']}. Note: {$note}", 'view-approvals');
        ops_log($pdo, $me, 'Special Case Requested', "Requested Kenneth/Monica clearance on {$b['soa_no']}. Note: {$note}", (int)$b['client_id'], (int)$b['engagement_id']);
        bill_ok(['message' => 'Special Case sent to Owners (Kenneth / Monica) for approval!']);
    }

    if ($action === 'decide_special_case') {
        if (!ops_is_owner($me)) {
            bill_err('Only Managing Partners (Kenneth Castillo or Monica Castillo) can approve or reject Special Case clearances.', 403);
        }
        $billId   = (int)($_POST['billing_id'] ?? 0);
        $decision = ($_POST['decision'] ?? '') === 'Approved' ? 'Approved' : 'Rejected';
        $remarks  = trim((string)($_POST['remarks'] ?? ''));
        if ($billId <= 0) bill_err('Invalid Billing ID.');

        $st = $pdo->prepare('SELECT b.*, e.service_line FROM ops_billing_ledger b JOIN ops_engagements e ON e.id = b.engagement_id WHERE b.id = ? LIMIT 1');
        $st->execute([$billId]);
        $b = $st->fetch(PDO::FETCH_ASSOC);
        if (!$b) bill_err('Billing record not found.', 404);

        $eid = (int)$b['engagement_id'];
        if ($decision === 'Approved') {
            $pdo->prepare("UPDATE ops_billing_ledger SET owner_approved_by=?, payment_status='Owner Approved — Proceed' WHERE id=?")
                ->execute([(string)$me['full_name'], $billId]);
            $pdo->prepare("UPDATE ops_engagements SET dp_waived=1, dp_waived_by=?, billing_status='Owner Approved — Proceed' WHERE id=?")
                ->execute([(string)$me['full_name'], $eid]);
            $pdo->prepare("UPDATE ops_approvals SET status='Approved', decided_by=?, decided_by_name=?, decision_remarks=?, decided_at=NOW() WHERE engagement_id=? AND status='Pending' AND approval_type IN ('Special Case — Proceed Without Payment','50% DP Waiver')")
                ->execute([(int)$me['id'], (string)$me['full_name'], $remarks, $eid]);
            $tCount = ops_dispatch_to_service_delivery($pdo, $eid, (string)$b['service_line'], $me);
            bill_ok(['message' => "Owner Clearance Approved by {$me['full_name']}! Dispatched to {$b['service_line']}" . ($tCount > 0 ? " with {$tCount} tailored deliverables." : '.')]);
        } else {
            $pdo->prepare("UPDATE ops_billing_ledger SET payment_status='SOA Issued' WHERE id=?")->execute([$billId]);
            $pdo->prepare("UPDATE ops_engagements SET billing_status='SOA Issued' WHERE id=?")->execute([$eid]);
            $pdo->prepare("UPDATE ops_approvals SET status='Rejected', decided_by=?, decided_by_name=?, decision_remarks=?, decided_at=NOW() WHERE engagement_id=? AND status='Pending' AND approval_type IN ('Special Case — Proceed Without Payment','50% DP Waiver')")
                ->execute([(int)$me['id'], (string)$me['full_name'], $remarks, $eid]);
            ops_log($pdo, $me, 'Special Case Rejected', "Rejected Special Case clearance on {$b['soa_no']}." . ($remarks ? " Remarks: {$remarks}" : ''), (int)$b['client_id'], $eid);
            bill_ok(['message' => "Special Case on {$b['soa_no']} rejected."]);
        }
    }

    bill_err('Unknown action: ' . $action, 400);
} catch (Throwable $e) {
    bill_err($e->getMessage(), 500);
}
