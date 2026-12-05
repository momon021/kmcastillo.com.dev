<?php
declare(strict_types=1);

/**
 * KMC ACCOUNTS PAYABLE & DISBURSEMENT MANAGEMENT — API
 * Connected to Client Portfolio, Billing, Collection, Payroll & Operations.
 */

require_once __DIR__ . '/../KMC_Operations/ops_engine.php';

$me  = ops_require_user();
$pdo = ops_db();
ops_require_payables_access($pdo, $me, true);

$action = trim((string)($_GET['action'] ?? $_POST['action'] ?? ''));

function ap_ok(array $data = []): void {
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode(array_merge(['ok' => true], $data), JSON_UNESCAPED_UNICODE);
    exit;
}
function ap_err(string $msg, int $code = 400): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode(['ok' => false, 'error' => $msg], JSON_UNESCAPED_UNICODE);
    exit;
}

// 12-second live auto-sync heartbeat
if ($action === 'live_heartbeat') {
    $st = $pdo->query("SELECT COUNT(*) AS cnt, COALESCE(SUM(amount),0) AS tot, COALESCE(MAX(updated_at),'') AS mx FROM ap_disbursements")->fetch(PDO::FETCH_ASSOC);
    $rec = (int)$pdo->query("SELECT COUNT(*) FROM ap_recurring_obligations WHERE status='Active'")->fetchColumn();
    $sig = md5(($st['cnt'] ?? 0) . '|' . ($st['tot'] ?? 0) . '|' . ($st['mx'] ?? '') . '|' . $rec);
    ap_ok(['hash' => $sig]);
}

// CSV Export (Daily / Weekly / Monthly / All)
if ($action === 'export_ap_csv') {
    $range = trim((string)($_GET['range'] ?? 'all'));
    $where = '1=1';
    if ($range === 'daily') $where = 'DATE(d.created_at) = CURDATE()';
    elseif ($range === 'weekly') $where = 'd.created_at >= DATE_SUB(CURDATE(), INTERVAL 7 DAY)';
    elseif ($range === 'monthly') $where = "DATE_FORMAT(d.created_at, '%Y-%m') = DATE_FORMAT(CURDATE(), '%Y-%m')";

    $rows = $pdo->query("
        SELECT d.*, c.name AS client_name, c.client_code
        FROM ap_disbursements d
        LEFT JOIN ops_clients c ON c.id = d.client_id
        WHERE {$where}
        ORDER BY d.created_at DESC
    ")->fetchAll(PDO::FETCH_ASSOC);

    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="KMC_Payables_' . $range . '_' . date('Ymd_His') . '.csv"');
    echo "\xEF\xBB\xBF";
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Voucher No', 'Category', 'Classification', 'Client', 'Payee', 'Particulars', 'Amount (PHP)', 'Due Date', 'Payment Method', 'Reference', 'Status', 'Reimbursement Status', 'Requested By', 'Approved By', 'Paid By', 'Paid At']);
    foreach ($rows as $r) {
        fputcsv($out, [
            $r['voucher_no'], $r['category'], $r['classification'],
            $r['client_name'] ? ($r['client_name'] . ' (' . $r['client_code'] . ')') : 'Internal KMC',
            $r['payee'], $r['particulars'], number_format((float)$r['amount'], 2, '.', ''),
            $r['due_date'] ?: '', $r['payment_method'], $r['payment_reference'] ?: '',
            $r['status'], $r['reimbursement_status'], $r['requested_by_name'],
            $r['approved_by_name'] ?: '', $r['paid_by_name'] ?: '', $r['paid_at'] ?: ''
        ]);
    }
    fclose($out);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    ap_err('POST method required.', 405);
}

$csrf = (string)($_POST['csrf'] ?? '');
if (!hash_equals(ops_csrf_token(), $csrf)) {
    ap_err('Invalid security token. Please refresh the page.', 403);
}

$isAdmin = ops_is_owner($me) || !empty($me['is_exec']) || !empty($me['can_approve']) || !empty($me['can_manage_users']);

function ap_save_upload(string $field, string $prefix): ?string {
    if (empty($_FILES[$field]['tmp_name']) || ($_FILES[$field]['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        return null;
    }
    $orig = basename((string)$_FILES[$field]['name']);
    $ext = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
    $allowed = ['pdf', 'png', 'jpg', 'jpeg', 'webp', 'xlsx', 'xls', 'csv', 'doc', 'docx'];
    if (!in_array($ext, $allowed, true)) {
        ap_err('Unsupported attachment type. Allowed: PDF, Images, Excel, Word, CSV.');
    }
    if ((int)$_FILES[$field]['size'] > 15 * 1024 * 1024) {
        ap_err('Attachment exceeds 15MB limit.');
    }
    $upDir = __DIR__ . '/uploads';
    if (!is_dir($upDir)) @mkdir($upDir, 0755, true);
    $safe = $prefix . '_' . date('Ymd_His') . '_' . bin2hex(random_bytes(3)) . '.' . $ext;
    if (!move_uploaded_file($_FILES[$field]['tmp_name'], $upDir . '/' . $safe)) {
        ap_err('Failed to store uploaded attachment.');
    }
    return 'uploads/' . $safe;
}

try {
    // 1. Create Disbursement Request (with cross-system validation)
    if ($action === 'create_disbursement') {
        $cat    = trim((string)($_POST['category'] ?? 'KMC Operating Expenses'));
        $validCats = ['KMC Operating Expenses', 'Client Government Contributions', 'Client Advances / Reimbursable'];
        if (!in_array($cat, $validCats, true)) $cat = 'KMC Operating Expenses';

        $class  = trim((string)($_POST['classification'] ?? 'General Operating Expense')) ?: 'General Operating Expense';
        $payee  = trim((string)($_POST['payee'] ?? ''));
        $part   = trim((string)($_POST['particulars'] ?? ''));
        $amt    = round((float)($_POST['amount'] ?? 0), 2);
        $due    = trim((string)($_POST['due_date'] ?? '')) ?: date('Y-m-d', strtotime('+3 days'));
        $method = trim((string)($_POST['payment_method'] ?? 'Bank Transfer')) ?: 'Bank Transfer';
        $cid    = (int)($_POST['client_id'] ?? 0) ?: null;
        $eid    = (int)($_POST['engagement_id'] ?? 0) ?: null;
        $bid    = (int)($_POST['billing_id'] ?? 0) ?: null;
        $period = trim((string)($_POST['contribution_period'] ?? date('F Y')));
        $isReim = ($cat === 'Client Advances / Reimbursable') ? 1 : (!empty($_POST['is_reimbursable']) ? 1 : 0);
        $isLoan = (stripos($class, 'loan') !== false || !empty($_POST['is_loan_principal'])) ? 1 : 0;

        if ($payee === '' || $part === '' || $amt <= 0) {
            ap_err('Payee, Particulars, and Amount (> ₱0.00) are required.');
        }

        // Cross-check 1: Client transactions MUST be linked to a valid client in Client Portfolio
        if (($cat === 'Client Government Contributions' || $cat === 'Client Advances / Reimbursable') && !$cid) {
            ap_err('Client Government Contributions and Client Advances must be linked to a Client in the Client Portfolio.');
        }

        // Cross-check 2: Payroll duplicate guard for same period
        if ($cat === 'KMC Operating Expenses' && stripos($class, 'payroll') !== false) {
            $dupPay = $pdo->prepare("SELECT voucher_no FROM ap_disbursements WHERE category='KMC Operating Expenses' AND classification LIKE '%Payroll%' AND contribution_period=? AND status <> 'Rejected' LIMIT 1");
            $dupPay->execute([$period]);
            if ($dp = $dupPay->fetchColumn()) {
                ap_err("Duplicate Payroll Guard: A payroll disbursement ({$dp}) already exists for period '{$period}'.");
            }
        }

        // Cross-check 3: Client Government Contributions — verify Collection funding status & prevent duplicate agency/period
        $fundsConfirmed = 0;
        if ($cat === 'Client Government Contributions' && $cid) {
            $dupGov = $pdo->prepare("SELECT voucher_no FROM ap_disbursements WHERE category='Client Government Contributions' AND client_id=? AND classification=? AND contribution_period=? AND status <> 'Rejected' LIMIT 1");
            $dupGov->execute([$cid, $class, $period]);
            if ($dg = $dupGov->fetchColumn()) {
                ap_err("Duplicate Contribution Guard: {$class} for period '{$period}' is already queued under {$dg}.");
            }
            // Check if client has confirmed paid funds in Collection (ops_billing_ledger)
            $stFund = $pdo->prepare("SELECT COALESCE(SUM(amount_paid), 0) FROM ops_billing_ledger WHERE client_id = ?");
            $stFund->execute([$cid]);
            $paidTotal = (float)$stFund->fetchColumn();
            if ($paidTotal >= $amt) {
                $fundsConfirmed = 1;
            }
        }

        $docPath = ap_save_upload('supporting_doc', 'ap_doc');
        $voucherNo = 'KMC-AP-' . date('Ym') . '-' . str_pad((string)random_int(100, 9999), 4, '0', STR_PAD_LEFT);
        $reimStatus = $isReim ? 'Pending Disbursement' : 'N/A';

        $ins = $pdo->prepare("
            INSERT INTO ap_disbursements
            (voucher_no, category, classification, client_id, engagement_id, billing_id, contribution_period, payee, particulars, amount, due_date, payment_method, is_reimbursable, is_loan_principal, client_funds_confirmed, supporting_doc_path, status, reimbursement_status, requested_by, requested_by_name, requested_dept)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'For Approval', ?, ?, ?, ?)
        ");
        $ins->execute([
            $voucherNo, $cat, $class, $cid, $eid, $bid, $period, $payee, $part, $amt, $due,
            $method, $isReim, $isLoan, $fundsConfirmed, $docPath, $reimStatus,
            (int)$me['id'], (string)$me['full_name'], (string)($me['department'] ?? 'Operations')
        ]);

        $approvers = ops_get_approver_ids($pdo);
        if (!empty($approvers)) {
            ops_notify($pdo, $approvers, "AP Approval Needed: {$voucherNo}", "{$me['full_name']} requested ₱" . number_format($amt, 2) . " ({$cat} · {$payee}).", 'view-dashboard');
        }
        ops_log($pdo, $me, 'AP Request Created', "Created {$voucherNo}: {$cat} — {$payee} (PHP " . number_format($amt, 2) . ").", $cid, $eid);
        ap_ok(['voucher_no' => $voucherNo, 'message' => "Disbursement Request {$voucherNo} submitted for Admin approval."]);
    }

    // 2. Admin Approval / Rejection (with optional Owner Override for Client Contributions)
    if ($action === 'decide_approval') {
        if (!$isAdmin) ap_err('Only Administrators / Owners can approve or reject disbursement requests.', 403);
        $id       = (int)($_POST['id'] ?? 0);
        $decision = trim((string)($_POST['decision'] ?? ''));
        $remarks  = trim((string)($_POST['remarks'] ?? ''));
        $override = !empty($_POST['owner_override']) ? 1 : 0;
        if ($id <= 0 || !in_array($decision, ['Approved', 'Rejected'], true)) {
            ap_err('Valid Disbursement ID and decision are required.');
        }

        $st = $pdo->prepare('SELECT * FROM ap_disbursements WHERE id = ? LIMIT 1');
        $st->execute([$id]);
        $d = $st->fetch(PDO::FETCH_ASSOC);
        if (!$d) ap_err('Disbursement record not found.', 404);

        $newStatus = ($decision === 'Approved') ? 'For Payment' : 'Rejected';
        $pdo->prepare('UPDATE ap_disbursements SET status=?, owner_advance_override=?, approved_by=?, approved_by_name=?, approval_remarks=?, approved_at=NOW() WHERE id=?')
            ->execute([$newStatus, $override, (int)$me['id'], (string)$me['full_name'], $remarks, $id]);

        ops_notify($pdo, [(int)$d['requested_by']], "AP {$decision}: {$d['voucher_no']}", "{$me['full_name']} marked {$d['voucher_no']} (₱" . number_format((float)$d['amount'], 2) . ") as {$newStatus}.", 'view-dashboard');
        ops_log($pdo, $me, "AP {$decision}", "{$decision} {$d['voucher_no']} ({$d['payee']}, PHP " . number_format((float)$d['amount'], 2) . "). {$remarks}", $d['client_id'] ? (int)$d['client_id'] : null, $d['engagement_id'] ? (int)$d['engagement_id'] : null);
        ap_ok(['message' => "{$d['voucher_no']} marked as {$newStatus}."]);
    }

    // 3. Process Payment Release (Disbursement Team)
    if ($action === 'process_payment') {
        $id      = (int)($_POST['id'] ?? 0);
        $method  = trim((string)($_POST['payment_method'] ?? 'Bank Transfer')) ?: 'Bank Transfer';
        $refNo   = trim((string)($_POST['payment_reference'] ?? ''));
        if ($id <= 0 || $refNo === '') {
            ap_err('Disbursement ID and Payment / Bank Reference No. are required.');
        }

        $st = $pdo->prepare('SELECT * FROM ap_disbursements WHERE id = ? LIMIT 1');
        $st->execute([$id]);
        $d = $st->fetch(PDO::FETCH_ASSOC);
        if (!$d) ap_err('Disbursement record not found.', 404);
        if ((string)$d['status'] !== 'For Payment') {
            ap_err('Only Admin-approved disbursements (Status: For Payment) can be released.');
        }

        // Strict Control (Spec Section 04): Client Gov Contributions require confirmed client funding OR Owner Override
        if ((string)$d['category'] === 'Client Government Contributions' && empty($d['client_funds_confirmed']) && empty($d['owner_advance_override'])) {
            // Re-check live Collection confirmed funds before blocking
            $livePaid = 0.0;
            if (!empty($d['client_id'])) {
                $stF = $pdo->prepare('SELECT COALESCE(SUM(amount_paid), 0) FROM ops_billing_ledger WHERE client_id = ?');
                $stF->execute([(int)$d['client_id']]);
                $livePaid = (float)$stF->fetchColumn();
            }
            if ($livePaid < (float)$d['amount']) {
                ap_err('Payment Control Blocked: Client funds for this government contribution have NOT been confirmed in Collection yet. Confirm client funding or obtain an Owner Advance Override first.', 422);
            }
            $pdo->prepare('UPDATE ap_disbursements SET client_funds_confirmed = 1 WHERE id = ?')->execute([$id]);
        }

        $proofPath = ap_save_upload('proof_payment', 'ap_proof');
        $isReim = !empty($d['is_reimbursable']);
        $newStatus = $isReim ? 'For Reimbursement' : 'Paid';
        $newReimSt = $isReim ? 'For Reimbursement Billing' : 'N/A';

        $pdo->prepare('UPDATE ap_disbursements SET status=?, reimbursement_status=?, payment_method=?, payment_reference=?, proof_payment_path=COALESCE(?, proof_payment_path), paid_by=?, paid_by_name=?, paid_at=NOW() WHERE id=?')
            ->execute([$newStatus, $newReimSt, $method, $refNo, $proofPath, (int)$me['id'], (string)$me['full_name'], $id]);

        ops_log($pdo, $me, 'AP Payment Released', "Released payment for {$d['voucher_no']} ({$d['payee']}, PHP " . number_format((float)$d['amount'], 2) . ") via {$method} · Ref: {$refNo}.", $d['client_id'] ? (int)$d['client_id'] : null, $d['engagement_id'] ? (int)$d['engagement_id'] : null);
        ap_ok(['message' => "Payment released for {$d['voucher_no']} ({$method} · {$refNo})." . ($isReim ? ' Ready to generate Reimbursable Billing Instruction.' : '')]);
    }

    // 4. Generate Reimbursable Billing Instruction -> Syncs directly to Billing, Collection & Client Portfolio 360°!
    if ($action === 'generate_reimbursement_billing') {
        $id = (int)($_POST['id'] ?? 0);
        if ($id <= 0) ap_err('Invalid Disbursement ID.');

        $st = $pdo->prepare('SELECT * FROM ap_disbursements WHERE id = ? LIMIT 1');
        $st->execute([$id]);
        $d = $st->fetch(PDO::FETCH_ASSOC);
        if (!$d) ap_err('Disbursement record not found.', 404);
        if (empty($d['is_reimbursable']) || empty($d['client_id'])) {
            ap_err('This disbursement is not marked as a client-reimbursable advance.');
        }
        if (!empty($d['reimbursed_billing_advance_id'])) {
            ap_err('Duplicate Billing Blocked: A reimbursable billing instruction has already been generated for this advance.');
        }

        $cid = (int)$d['client_id'];
        $eid = (int)($d['engagement_id'] ?? 0);
        $bid = (int)($d['billing_id'] ?? 0);

        // Find target SOA in ops_billing_ledger (or create a dedicated Reimbursable Advances SOA)
        if ($bid <= 0) {
            $stB = $pdo->prepare("SELECT id, engagement_id FROM ops_billing_ledger WHERE client_id = ? AND payment_status <> 'Fully Paid' ORDER BY id DESC LIMIT 1");
            $stB->execute([$cid]);
            $bRow = $stB->fetch(PDO::FETCH_ASSOC);
            if ($bRow) {
                $bid = (int)$bRow['id'];
                if ($eid <= 0) $eid = (int)$bRow['engagement_id'];
            }
        }
        if ($bid <= 0) {
            // Ensure an engagement exists or create a clean reimbursable engagement + SOA
            if ($eid <= 0) {
                $stE = $pdo->prepare("SELECT id FROM ops_engagements WHERE client_id = ? ORDER BY id DESC LIMIT 1");
                $stE->execute([$cid]);
                $eid = (int)($stE->fetchColumn() ?: 0);
            }
            if ($eid <= 0) {
                $refNo = 'KMC-ADV-' . date('Y') . '-' . str_pad((string)random_int(100, 9999), 4, '0', STR_PAD_LEFT);
                $pdo->prepare("INSERT INTO ops_engagements (ref_no, client_id, title, service_line, engagement_type, stage_no, contract_fee, billing_status, status, created_by) VALUES (?, ?, 'Client Reimbursable Advances', 'Tax Department', 'Special Project', 6, 0.00, 'SOA Issued', 'Active', ?)")
                    ->execute([$refNo, $cid, (int)$me['id']]);
                $eid = (int)$pdo->lastInsertId();
            }
            $soaNo = 'SOA-ADV-' . date('Ym') . '-' . str_pad((string)random_int(100, 9999), 4, '0', STR_PAD_LEFT);
            $pdo->prepare("INSERT INTO ops_billing_ledger (soa_no, engagement_id, client_id, service_line, description, billing_frequency, payment_terms, total_fee, dp_required, payment_status, due_date, created_by) VALUES (?, ?, ?, 'Tax Department', 'Client Out-of-Pocket Advances Reimbursement', 'One-Time', '100% Full Payment (Client Advances)', 0.00, 0.00, 'SOA Issued', ?, ?)")
                ->execute([$soaNo, $eid, $cid, date('Y-m-d', strtotime('+7 days')), (int)$me['id']]);
            $bid = (int)$pdo->lastInsertId();
        }

        $pdo->prepare("
            INSERT INTO billing_advances (billing_id, engagement_id, client_id, category, description, amount, receipt_ref, status, added_by, added_by_name)
            VALUES (?, ?, ?, ?, ?, ?, ?, 'Validated', ?, ?)
        ")->execute([$bid, $eid, $cid, (string)$d['classification'], (string)$d['particulars'] . ' [' . $d['voucher_no'] . ']', (float)$d['amount'], (string)($d['payment_reference'] ?: $d['voucher_no']), (int)$me['id'], (string)$me['full_name']]);
        $advId = (int)$pdo->lastInsertId();

        $sumAdv = (float)$pdo->query("SELECT COALESCE(SUM(amount), 0) FROM billing_advances WHERE billing_id = {$bid} AND status <> 'Disputed'")->fetchColumn();
        $advRows = $pdo->query("SELECT description, amount FROM billing_advances WHERE billing_id = {$bid} AND status <> 'Disputed' ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
        $advNoteStr = implode(' | ', array_map(fn($x) => $x['description'] . ' (₱' . number_format((float)$x['amount'], 2) . ')', $advRows));
        $pdo->prepare('UPDATE ops_billing_ledger SET advances_amount=?, advances_note=? WHERE id=?')
            ->execute([$sumAdv, $advNoteStr, $bid]);

        $pdo->prepare("UPDATE ap_disbursements SET billing_id=?, engagement_id=?, reimbursement_status='Billed to Client (For Collection)', reimbursed_billing_advance_id=? WHERE id=?")
            ->execute([$bid, $eid, $advId, $id]);

        ops_log($pdo, $me, 'AP Reimbursable Billing Generated', "Synced {$d['voucher_no']} (PHP " . number_format((float)$d['amount'], 2) . ") to Billing & Collection SOA #{$bid} + Client Portfolio.", $cid, $eid);
        ap_ok(['message' => "Reimbursable Billing Instruction synced to Billing, Collection & Client Portfolio!"]);
    }

    // 5. Save Recurring Internal Cash Obligation
    if ($action === 'save_recurring_obligation') {
        $title  = trim((string)($_POST['title'] ?? ''));
        $class  = trim((string)($_POST['classification'] ?? 'Utilities')) ?: 'Utilities';
        $payee  = trim((string)($_POST['payee'] ?? ''));
        $amt    = round((float)($_POST['amount'] ?? 0), 2);
        $freq   = trim((string)($_POST['frequency'] ?? 'Monthly')) ?: 'Monthly';
        $dueDay = max(1, min(28, (int)($_POST['due_day_of_month'] ?? 15)));
        $nextD  = trim((string)($_POST['next_due_date'] ?? '')) ?: (date('Y-m-') . str_pad((string)$dueDay, 2, '0', STR_PAD_LEFT));
        $method = trim((string)($_POST['payment_method'] ?? 'Bank Transfer')) ?: 'Bank Transfer';
        $isLoan = !empty($_POST['is_loan_principal']) ? 1 : 0;
        $isPay  = !empty($_POST['is_payroll_linked']) ? 1 : 0;
        $notes  = trim((string)($_POST['notes'] ?? ''));

        if ($title === '' || $payee === '' || $amt <= 0) {
            ap_err('Title, Payee, and Monthly Amount (> ₱0.00) are required.');
        }
        $pdo->prepare("
            INSERT INTO ap_recurring_obligations (title, classification, payee, amount, frequency, due_day_of_month, next_due_date, payment_method, is_loan_principal, is_payroll_linked, status, notes, created_by)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Active', ?, ?)
        ")->execute([$title, $class, $payee, $amt, $freq, $dueDay, $nextD, $method, $isLoan, $isPay, $notes, (int)$me['id']]);

        ops_log($pdo, $me, 'AP Recurring Added', "Scheduled recurring obligation '{$title}' ({$payee}, PHP " . number_format($amt, 2) . " / {$freq}).");
        ap_ok(['message' => "Recurring obligation '{$title}' scheduled."]);
    }

    // 6. Generate Disbursement Request from Recurring Obligation
    if ($action === 'generate_from_recurring') {
        $rid = (int)($_POST['recurring_id'] ?? 0);
        if ($rid <= 0) ap_err('Invalid Recurring Obligation ID.');
        $st = $pdo->prepare('SELECT * FROM ap_recurring_obligations WHERE id = ? LIMIT 1');
        $st->execute([$rid]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) ap_err('Recurring obligation not found.', 404);

        $period = date('F Y', strtotime((string)($r['next_due_date'] ?: date('Y-m-d'))));
        $dup = $pdo->prepare("SELECT voucher_no FROM ap_disbursements WHERE payee=? AND contribution_period=? AND amount=? AND status <> 'Rejected' LIMIT 1");
        $dup->execute([$r['payee'], $period, $r['amount']]);
        if ($dv = $dup->fetchColumn()) {
            ap_err("Already generated for {$period} ({$dv}).");
        }

        $voucherNo = 'KMC-AP-' . date('Ym') . '-' . str_pad((string)random_int(100, 9999), 4, '0', STR_PAD_LEFT);
        $pdo->prepare("
            INSERT INTO ap_disbursements
            (voucher_no, category, classification, contribution_period, payee, particulars, amount, due_date, payment_method, is_reimbursable, is_loan_principal, status, reimbursement_status, requested_by, requested_by_name, requested_dept)
            VALUES (?, 'KMC Operating Expenses', ?, ?, ?, ?, ?, ?, ?, 0, ?, 'For Approval', 'N/A', ?, ?, 'Finance / AP')
        ")->execute([
            $voucherNo, $r['classification'], $period, $r['payee'],
            $r['title'] . ' — ' . $period, (float)$r['amount'], $r['next_due_date'] ?: date('Y-m-d'),
            $r['payment_method'], (int)$r['is_loan_principal'], (int)$me['id'], (string)$me['full_name']
        ]);

        // Advance next_due_date by 1 month (or frequency)
        $monthsAdd = $r['frequency'] === 'Quarterly' ? 3 : ($r['frequency'] === 'Semi-Annual' ? 6 : ($r['frequency'] === 'Annual' ? 12 : 1));
        $nextDue = date('Y-m-d', strtotime("+{$monthsAdd} months", strtotime((string)($r['next_due_date'] ?: date('Y-m-d')))));
        $pdo->prepare('UPDATE ap_recurring_obligations SET next_due_date = ? WHERE id = ?')->execute([$nextDue, $rid]);

        ap_ok(['message' => "Generated {$voucherNo} for {$period} and advanced next schedule to {$nextDue}."]);
    }

    ap_err('Unknown Payables action: ' . $action, 404);
} catch (Throwable $e) {
    ap_err($e->getMessage(), 500);
}
