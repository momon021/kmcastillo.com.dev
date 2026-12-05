<?php
declare(strict_types=1);

require_once __DIR__ . '/../KMC_Operations/ops_engine.php';

$me  = ops_require_user();
$pdo = ops_db();
ops_require_billing_access($pdo, $me, true);

$action = (string)($_REQUEST['action'] ?? '');

// Strict Segregation of Duties: Block Collection-only actions inside Billing API
$collectionOnlyActions = ['record_payment', 'export_collections_csv', 'dispatch_to_delivery', 'request_owner_clearance', 'decide_special_case'];
if (in_array($action, $collectionOnlyActions, true)) {
    http_response_code(403);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode([
        'ok'    => false,
        'error' => 'Segregation of Duties: Payment confirmation, bank proof verification, and collection actions are restricted to the Collection Portal.',
    ]);
    exit;
}

// Live Heartbeat for On-The-Fly Queue Updates (no manual refresh needed)
if ($action === 'live_heartbeat') {
    ops_sync_external_portals($pdo, $me);
    ops_sync_recurring_billings($pdo, $me);
    $st = $pdo->query("SELECT COUNT(*) AS cnt, COALESCE(SUM(total_fee + COALESCE(adjustment_amount,0)),0) AS tot, COALESCE(MAX(updated_at),'') AS mx, SUM(CASE WHEN payment_status IN ('Unbilled','Queued for Billing','') THEN 1 ELSE 0 END) AS unb FROM ops_billing_ledger")->fetch(PDO::FETCH_ASSOC);
    $adjCnt = (int)$pdo->query("SELECT COUNT(*) FROM billing_adjustments WHERE status='Pending'")->fetchColumn();
    $sig = md5(($st['cnt'] ?? 0) . '|' . ($st['tot'] ?? 0) . '|' . ($st['mx'] ?? '') . '|' . ($st['unb'] ?? 0) . '|' . $adjCnt);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode(['ok' => true, 'hash' => $sig, 'unbilled' => (int)($st['unb'] ?? 0), 'total' => (int)($st['cnt'] ?? 0)]);
    exit;
}

// CSV Export: Billing / SOA Register
if ($action === 'export_soa_register_csv') {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="KMC_Billing_Register_' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Date Created', 'SOA No', 'Engagement Ref', 'Client', 'Service Line', 'Frequency', 'Base Fee', 'Adjustments', 'Net Billed', 'Due Date', 'Status', 'SOA Emailed To']);
    $rows = $pdo->query("
        SELECT b.*, c.name AS client_name, e.ref_no, COALESCE(e.billing_frequency, b.billing_frequency, 'One-Time') AS eng_freq
        FROM ops_billing_ledger b
        JOIN ops_clients c ON c.id = b.client_id
        JOIN ops_engagements e ON e.id = b.engagement_id
        ORDER BY b.created_at DESC
    ")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $r) {
        $adj = (float)($r['adjustment_amount'] ?? 0);
        $net = max(0, (float)$r['total_fee'] + $adj);
        fputcsv($out, [
            substr((string)$r['created_at'], 0, 10),
            $r['soa_no'],
            $r['ref_no'],
            $r['client_name'],
            $r['service_line'],
            $r['eng_freq'],
            number_format((float)$r['total_fee'], 2, '.', ''),
            number_format($adj, 2, '.', ''),
            number_format($net, 2, '.', ''),
            $r['due_date'],
            $r['payment_status'],
            $r['soa_sent_to'],
        ]);
    }
    fclose($out);
    exit;
}

// CSV Export: Upcoming / Future Scheduled Billings
if ($action === 'export_future_billings_csv') {
    $months = max(1, min(12, (int)($_GET['months'] ?? 6)));
    $proj = ops_project_future_billings($pdo, $months);
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="KMC_Future_Scheduled_Billings_' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Billing Date', 'Payment Due Date', 'Period', 'Client Code', 'Client', 'Engagement Ref', 'Service', 'Service Line', 'Frequency', 'Scheduled Amount (PHP)']);
    foreach ($proj['items'] as $it) {
        fputcsv($out, [
            $it['billing_date'],
            $it['due_date'],
            $it['period_label'],
            $it['client_code'],
            $it['client_name'],
            $it['ref_no'],
            $it['title'],
            $it['service_line'],
            $it['billing_frequency'],
            number_format((float)$it['amount'], 2, '.', ''),
        ]);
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

    // Load saved Billing Email Default Settings from kmc_state_store
    $loadBillingEmailDefaults = function() use ($pdo): array {
        $def = [
            'from_name'       => 'K.M. CASTILLO TAX AND ACCOUNTING SERVICES',
            'default_cc'      => '',
            'default_subject' => 'Statement of Account ({soa_no}) — {client_name}',
            'default_message' => "Please find below your Statement of Account ({soa_no}) for {client_name} in the amount of PHP {amount} (Payment Terms: {terms}, Due: {due_date}).\n\nKindly settle on or before the due date and send your proof of payment to our Collection Team so we can verify your payment, issue your Official Receipt, and proceed with service delivery.",
        ];
        try {
            $st = $pdo->prepare('SELECT payload FROM kmc_state_store WHERE store_key = ? LIMIT 1');
            $st->execute(['kmc_billing_email_defaults_v1']);
            $raw = $st->fetchColumn();
            if (is_string($raw) && $raw !== '') {
                $dec = json_decode($raw, true);
                if (is_array($dec)) $def = array_merge($def, $dec);
            }
        } catch (Throwable $e) {}
        return $def;
    };

    if ($action === 'save_billing_email_settings') {
        $payload = [
            'from_name'       => trim((string)($_POST['default_from_name'] ?? '')) ?: 'K.M. CASTILLO TAX AND ACCOUNTING SERVICES',
            'default_cc'      => trim((string)($_POST['default_cc'] ?? '')),
            'default_subject' => trim((string)($_POST['default_subject'] ?? '')) ?: 'Statement of Account ({soa_no}) — {client_name}',
            'default_message' => trim((string)($_POST['default_message'] ?? '')),
        ];
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS kmc_state_store (
                store_key VARCHAR(64) NOT NULL PRIMARY KEY,
                payload LONGTEXT NOT NULL,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
        $pdo->prepare('INSERT INTO kmc_state_store (store_key, payload) VALUES (?, ?) ON DUPLICATE KEY UPDATE payload = VALUES(payload)')
            ->execute(['kmc_billing_email_defaults_v1', json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
        bill_ok(['message' => 'Billing Email Default Settings saved!']);
    }

    $dispatchSoaEmail = function(int $billId, string $toEmail, string $ccEmails, string $subject, string $terms, string $due, string $note) use ($pdo, $me, $loadBillingEmailDefaults): string {
        $emailDefs = $loadBillingEmailDefaults();
        $st = $pdo->prepare('SELECT b.*, c.name AS client_name, c.contact_email, e.ref_no, e.scope_notes FROM ops_billing_ledger b JOIN ops_clients c ON c.id = b.client_id JOIN ops_engagements e ON e.id = b.engagement_id WHERE b.id = ? LIMIT 1');
        $st->execute([$billId]);
        $b = $st->fetch(PDO::FETCH_ASSOC);
        if (!$b) bill_err('SOA record not found.', 404);

        $adj   = (float)($b['adjustment_amount'] ?? 0);
        $adv   = (float)($b['advances_amount'] ?? 0);
        $total = max(0, (float)$b['total_fee'] + $adj + $adv);
        if ($total <= 0) {
            bill_err('Cannot email a ₱0.00 Statement of Account. Please set the Professional Fee and issue the SOA first.', 422);
        }

        if (trim((string)($b['contact_email'] ?? '')) === '') {
            $pdo->prepare('UPDATE ops_clients SET contact_email = ? WHERE id = ?')->execute([$toEmail, (int)$b['client_id']]);
        }

        $paid   = (float)$b['amount_paid'];
        $bal    = max(0, $total - $paid);
        $dpHalf = (float)$b['dp_required'] > 0 ? (float)$b['dp_required'] : round($total * 0.5, 2);
        $subj   = $subject !== '' ? $subject : "Statement of Account ({$b['soa_no']}) — {$b['client_name']} | K.M. Castillo Tax & Accounting";

        $htmlBody = '<div style="font-family:Segoe UI,Arial,sans-serif;max-width:640px;margin:0 auto;border:1px solid #cbd5e1;border-radius:10px;overflow:hidden;">'
            . '<div style="background:#0B132B;color:#fff;padding:18px 24px;"><h2 style="margin:0;font-size:18px;">K.M. CASTILLO TAX AND ACCOUNTING SERVICES</h2><div style="font-size:12px;color:#93c5fd;margin-top:3px;">Statement of Account · ' . ops_e($b['soa_no']) . '</div></div>'
            . '<div style="padding:20px 24px;color:#0f172a;font-size:13.5px;line-height:1.55;">'
            . '<p>Dear <b>' . ops_e($b['client_name']) . '</b>,</p>'
            . ($note !== '' ? '<p style="background:#eff6ff;border-left:3px solid #1d4ed8;padding:10px 12px;border-radius:8px;color:#1e3a8a;">' . nl2br(ops_e($note)) . '</p>' : '<p>Please find below your Statement of Account for your engaged service (<b>' . ops_e($b['service_line']) . '</b> — Ref: ' . ops_e($b['ref_no']) . '):</p>')
            . ($adv > 0.005 ? '<div style="background:#f0fdfa;border:1px solid #99f6e4;border-radius:8px;padding:10px 12px;margin:10px 0;font-size:12.5px;color:#0f766e;"><b>Client Advances (100% Full Payment):</b> PHP ' . number_format($adv, 2) . (!empty($b['advances_note']) ? '<br><span style="color:#334155;">' . ops_e((string)$b['advances_note']) . '</span>' : '') . '</div>' : '')
            . (!empty($_POST['attach_proposal']) && !empty($b['ref_no']) ? '<p style="font-size:12px;color:#1d4ed8;"><b>Attached / Linked Proposal Reference:</b> ' . ops_e((string)$b['ref_no']) . ' — ' . ops_e((string)$b['description']) . '</p>' : '')
            . '<table style="width:100%;border-collapse:collapse;margin:14px 0;font-size:13px;">'
            . '<tr><td style="padding:8px;border:1px solid #e2e8f0;background:#f8fafc;"><b>Description</b></td><td style="padding:8px;border:1px solid #e2e8f0;">' . ops_e($b['description']) . '</td></tr>'
            . '<tr><td style="padding:8px;border:1px solid #e2e8f0;background:#f8fafc;"><b>Total Professional Fee</b></td><td style="padding:8px;border:1px solid #e2e8f0;"><b>₱' . number_format($total, 2) . '</b></td></tr>'
            . '<tr><td style="padding:8px;border:1px solid #e2e8f0;background:#f8fafc;"><b>50% Down Payment Option</b></td><td style="padding:8px;border:1px solid #e2e8f0;">₱' . number_format($dpHalf, 2) . '</td></tr>'
            . '<tr><td style="padding:8px;border:1px solid #e2e8f0;background:#f8fafc;"><b>Amount Paid / Remaining Balance</b></td><td style="padding:8px;border:1px solid #e2e8f0;">Paid: ₱' . number_format($paid, 2) . ' · <b>Balance Due: ₱' . number_format($bal, 2) . '</b></td></tr>'
            . '<tr><td style="padding:8px;border:1px solid #e2e8f0;background:#f8fafc;"><b>Payment Terms / Due Date</b></td><td style="padding:8px;border:1px solid #e2e8f0;">' . ops_e($terms) . ' · Due ' . ops_e($due) . '</td></tr>'
            . '</table>'
            . '<p style="font-size:12px;color:#64748b;margin-top:14px;">Prepared by: <b>' . ops_e($me['full_name']) . '</b> · Billing Department</p>'
            . '</div></div>';
        $plainBody = "K.M. Castillo Tax and Accounting Services\nSOA: {$b['soa_no']}\nClient: {$b['client_name']}\nService: {$b['description']}\nTotal Fee: PHP " . number_format($total, 2) . "\nBalance Due: PHP " . number_format($bal, 2) . "\nDue Date: {$due}\n" . ($note !== '' ? "\n{$note}\n" : '');

        $sentViaSmtp = false;
        $smtpErrMsg  = '';
        $mailerFile = __DIR__ . '/../Billing_SOA_and_Collection/smtp_mailer.php';
        if (is_file($mailerFile)) {
            require_once $mailerFile;
            if (function_exists('kmc_send_smtp_email')) {
                $smtpCfg = ['from_name' => (string)($emailDefs['from_name'] ?? 'K.M. CASTILLO TAX AND ACCOUNTING SERVICES')];
                if ($ccEmails !== '') $smtpCfg['cc'] = $ccEmails;
                $resMail = @kmc_send_smtp_email($smtpCfg, $toEmail, $subj, $htmlBody, $plainBody);
                $sentViaSmtp = !empty($resMail['ok']) && (($resMail['mode'] ?? '') === 'smtp_live');
                if (!$sentViaSmtp) {
                    $smtpErrMsg = trim((string)($resMail['error'] ?? $resMail['message'] ?? 'SMTP delivery deferred / unavailable'));
                }
            }
        }
        // Ensure billing_email_failures retry queue table exists
        try {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS billing_email_failures (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    billing_id INT NOT NULL,
                    soa_no VARCHAR(40) NOT NULL,
                    client_name VARCHAR(200) NOT NULL DEFAULT '',
                    to_email VARCHAR(180) NOT NULL,
                    cc_emails VARCHAR(255) NULL,
                    subject VARCHAR(255) NOT NULL,
                    payment_terms VARCHAR(120) NULL,
                    due_date DATE NULL,
                    custom_note TEXT NULL,
                    error_message VARCHAR(255) NULL,
                    retry_count INT NOT NULL DEFAULT 0,
                    status VARCHAR(20) NOT NULL DEFAULT 'Failed',
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    INDEX idx_bef_status (status),
                    INDEX idx_bef_bill (billing_id)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");
            if ($sentViaSmtp) {
                $pdo->prepare("UPDATE billing_email_failures SET status = 'Resolved' WHERE billing_id = ? AND status = 'Failed'")->execute([$billId]);
            } else {
                $exFailId = (int)$pdo->query("SELECT id FROM billing_email_failures WHERE billing_id = {$billId} AND status = 'Failed' LIMIT 1")->fetchColumn();
                if ($exFailId > 0) {
                    $pdo->prepare("UPDATE billing_email_failures SET to_email=?, cc_emails=?, subject=?, payment_terms=?, due_date=?, custom_note=?, error_message=?, retry_count=retry_count+1 WHERE id=?")
                        ->execute([$toEmail, $ccEmails, $subj, $terms, $due, $note, mb_substr($smtpErrMsg, 0, 250), $exFailId]);
                } else {
                    $pdo->prepare("INSERT INTO billing_email_failures (billing_id, soa_no, client_name, to_email, cc_emails, subject, payment_terms, due_date, custom_note, error_message, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Failed')")
                        ->execute([$billId, (string)$b['soa_no'], (string)$b['client_name'], $toEmail, $ccEmails, $subj, $terms, $due, $note, mb_substr($smtpErrMsg, 0, 250)]);
                }
            }
        } catch (Throwable $e) {}
        if (!$sentViaSmtp) {
            $logDir = __DIR__ . '/../Billing_SOA_and_Collection/sent_emails';
            if (!is_dir($logDir)) @mkdir($logDir, 0775, true);
            @file_put_contents($logDir . '/SOA_Email_' . date('Ymd_His') . '_' . preg_replace('/[^a-zA-Z0-9]/', '_', $toEmail) . '.html', $htmlBody);
        }

        $curStat  = (string)$b['payment_status'];
        $nextStat = in_array($curStat, ['Queued for Billing', 'SOA Issued', 'Unbilled', ''], true) ? 'SOA Sent' : $curStat;

        $pdo->prepare('UPDATE ops_billing_ledger SET payment_terms=?, due_date=?, payment_status=?, soa_sent_at=NOW(), soa_sent_to=? WHERE id=?')
            ->execute([$terms, $due, $nextStat, $toEmail, $billId]);
        $pdo->prepare('UPDATE ops_engagements SET billing_status=? WHERE id=?')
            ->execute([$nextStat, (int)$b['engagement_id']]);

        $ccNote = $ccEmails !== '' ? " (CC: {$ccEmails})" : '';
        $deliveryNote = $sentViaSmtp ? "Sent via SMTP to {$toEmail}{$ccNote}" : "Dispatched & archived for {$toEmail}{$ccNote}";
        ops_log($pdo, $me, 'SOA Emailed', "{$b['soa_no']} {$deliveryNote} (Bal: PHP " . number_format($bal, 2) . ", Due: {$due}).", (int)$b['client_id'], (int)$b['engagement_id']);
        return "{$b['soa_no']} {$deliveryNote}!";
    };

    // 1. Issue / Update SOA (with optional 1-step Email to Client!)
    if ($action === 'issue_soa') {
        $billId    = (int)($_POST['billing_id'] ?? 0);
        $terms     = trim((string)($_POST['payment_terms'] ?? '50% DP / 50% Upon Delivery'));
        $due       = trim((string)($_POST['due_date'] ?? '')) ?: date('Y-m-d', strtotime('+7 days'));
        $fee       = round((float)($_POST['total_fee'] ?? 0), 2);
        $alsoEmail = !empty($_POST['also_email']);
        $toEmail   = trim((string)($_POST['to_email'] ?? ''));
        $ccEmails  = trim((string)($_POST['cc_emails'] ?? ''));
        $emailSubj = trim((string)($_POST['email_subject'] ?? ''));
        $emailNote = trim((string)($_POST['custom_note'] ?? ''));
        if ($billId <= 0) bill_err('Invalid Billing ID.');

        $st = $pdo->prepare('SELECT b.*, c.name AS client_name, c.status AS client_status FROM ops_billing_ledger b JOIN ops_clients c ON c.id = b.client_id WHERE b.id = ? LIMIT 1');
        $st->execute([$billId]);
        $b = $st->fetch(PDO::FETCH_ASSOC);
        if (!$b) bill_err('SOA record not found.', 404);
        if (function_exists('ops_is_client_billable') && !ops_is_client_billable((string)($b['client_status'] ?? 'Active'))) {
            bill_err("Blocked: Client [{$b['client_name']}] is currently [{$b['client_status']}] and cannot be billed. Reactivate the client profile first if billing should resume.", 422);
        }

        if ((float)$b['amount_paid'] > 0) {
            bill_err('Cannot modify base fee after Collection has already recorded payment. Use Billing Adjustments (Credit/Debit Memo) instead.', 422);
        }

        $newFee = $fee > 0 ? $fee : (float)$b['total_fee'];
        if ($newFee <= 0) {
            bill_err('Professional Fee must be greater than ₱0.00 before issuing SOA.');
        }
        if ($alsoEmail && ($toEmail === '' || !filter_var($toEmail, FILTER_VALIDATE_EMAIL))) {
            bill_err('Please enter a valid client email address to email the SOA immediately.');
        }

        $newDp  = ((string)($b['billing_frequency'] ?? 'One-Time') !== 'One-Time') ? 0.00 : round($newFee * 0.5, 2);
        $newStatus = in_array((string)$b['payment_status'], ['Unbilled', 'Queued for Billing', ''], true) ? 'SOA Issued' : (string)$b['payment_status'];

        $pdo->prepare('UPDATE ops_billing_ledger SET total_fee=?, dp_required=?, payment_terms=?, due_date=?, payment_status=? WHERE id=?')
            ->execute([$newFee, $newDp, $terms, $due, $newStatus, $billId]);
        $pdo->prepare('UPDATE ops_engagements SET contract_fee=?, billing_status=? WHERE id=?')
            ->execute([$newFee, $newStatus, (int)$b['engagement_id']]);

        // Optional Multiple Client Advances / Reimbursements added on top of Service Fee during SOA issuance
        $advListIn = [];
        $rawAdvJson = trim((string)($_POST['advances_json'] ?? ''));
        if ($rawAdvJson !== '') {
            $decAdv = json_decode($rawAdvJson, true);
            if (is_array($decAdv)) $advListIn = $decAdv;
        }
        $singleAdvAmt = max(0, round((float)($_POST['advances_amount'] ?? 0), 2));
        if (empty($advListIn) && $singleAdvAmt > 0) {
            $advListIn[] = [
                'category'    => trim((string)($_POST['advances_category'] ?? 'Government / BIR / SEC Fee')) ?: 'Government / BIR / SEC Fee',
                'description' => trim((string)($_POST['advances_note'] ?? '')) ?: 'Client Out-of-Pocket Advances / Reimbursements',
                'amount'      => $singleAdvAmt,
                'receipt_ref' => trim((string)($_POST['advances_receipt_ref'] ?? '')),
            ];
        }
        $addedAdvSum = 0.0;
        if (!empty($advListIn)) {
            $insAdv = $pdo->prepare("
                INSERT INTO billing_advances (billing_id, engagement_id, client_id, category, description, amount, receipt_ref, status, added_by, added_by_name)
                VALUES (?, ?, ?, ?, ?, ?, ?, 'Validated', ?, ?)
            ");
            foreach ($advListIn as $av) {
                $aAmt = max(0, round((float)($av['amount'] ?? 0), 2));
                if ($aAmt <= 0) continue;
                $aCat  = trim((string)($av['category'] ?? 'Government / BIR / SEC Fee')) ?: 'Government / BIR / SEC Fee';
                $aDesc = trim((string)($av['description'] ?? '')) ?: $aCat;
                $aRef  = trim((string)($av['receipt_ref'] ?? ''));
                $insAdv->execute([$billId, (int)$b['engagement_id'], (int)$b['client_id'], $aCat, $aDesc, $aAmt, $aRef, (int)$me['id'], (string)$me['full_name']]);
                $addedAdvSum += $aAmt;
            }
            if ($addedAdvSum > 0) {
                $sumAdv = (float)$pdo->query("SELECT COALESCE(SUM(amount), 0) FROM billing_advances WHERE billing_id = {$billId} AND status <> 'Disputed'")->fetchColumn();
                $advRows = $pdo->query("SELECT category, description, amount FROM billing_advances WHERE billing_id = {$billId} AND status <> 'Disputed' ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
                $advNoteStr = implode(' | ', array_map(fn($x) => $x['description'] . ' (₱' . number_format((float)$x['amount'], 2) . ')', $advRows));
                $pdo->prepare('UPDATE ops_billing_ledger SET advances_amount=?, advances_note=? WHERE id=?')
                    ->execute([$sumAdv, $advNoteStr, $billId]);
            }
        }

        ops_log($pdo, $me, 'SOA Issued', "Issued/Updated {$b['soa_no']} (Fee: PHP " . number_format($newFee, 2) . ($addedAdvSum > 0 ? ", Advances: PHP " . number_format($addedAdvSum, 2) : '') . ", Terms: {$terms}, Due: {$due}).", (int)$b['client_id'], (int)$b['engagement_id']);

        if ($alsoEmail) {
            $emailMsg = $dispatchSoaEmail($billId, $toEmail, $ccEmails, $emailSubj, $terms, $due, $emailNote);
            bill_ok(['message' => "SOA issued & {$emailMsg} Synced to Collection Portal."]);
        }
        bill_ok(['message' => "{$b['soa_no']} issued and synced to Collection Portal."]);
    }

    // 2. Email SOA to Client (only after SOA is issued)
    if ($action === 'send_soa_email') {
        $billId   = (int)($_POST['billing_id'] ?? 0);
        $toEmail  = trim((string)($_POST['to_email'] ?? ''));
        $ccEmails = trim((string)($_POST['cc_emails'] ?? ''));
        $subject  = trim((string)($_POST['subject'] ?? ''));
        $terms    = trim((string)($_POST['payment_terms'] ?? '50% DP / 50% Upon Delivery'));
        $due      = trim((string)($_POST['due_date'] ?? '')) ?: date('Y-m-d', strtotime('+7 days'));
        $note     = trim((string)($_POST['custom_note'] ?? ''));

        if ($billId <= 0) bill_err('Invalid Billing ID.');
        if ($toEmail === '' || !filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
            bill_err('Please enter a valid client email address.');
        }

        $stChk = $pdo->prepare('SELECT payment_status FROM ops_billing_ledger WHERE id = ? LIMIT 1');
        $stChk->execute([$billId]);
        $curSt = (string)$stChk->fetchColumn();
        if (in_array($curSt, ['Unbilled', 'Queued for Billing', ''], true)) {
            bill_err('Please Issue the SOA first before emailing it to the client.', 422);
        }

        $msg = $dispatchSoaEmail($billId, $toEmail, $ccEmails, $subject, $terms, $due, $note);
        bill_ok(['message' => "{$msg} Now visible in Collection Portal for payment verification."]);
    }

    // 3. Create New Manual Billing / SOA for an Engagement
    if ($action === 'create_manual_soa') {
        $engId = (int)($_POST['engagement_id'] ?? 0);
        $desc  = trim((string)($_POST['description'] ?? ''));
        $fee   = round((float)($_POST['total_fee'] ?? 0), 2);
        $terms = trim((string)($_POST['payment_terms'] ?? '50% DP / 50% Upon Delivery'));
        $due   = trim((string)($_POST['due_date'] ?? '')) ?: date('Y-m-d', strtotime('+7 days'));
        $status = trim((string)($_POST['initial_status'] ?? 'SOA Issued'));
        if (!in_array($status, ['Unbilled', 'SOA Issued'], true)) $status = 'SOA Issued';

        if ($engId <= 0 || $fee <= 0) {
            bill_err('Please select an engagement and enter a valid billing amount.');
        }

        $st = $pdo->prepare('SELECT e.*, c.name AS client_name, c.status AS client_status FROM ops_engagements e JOIN ops_clients c ON c.id = e.client_id WHERE e.id = ? LIMIT 1');
        $st->execute([$engId]);
        $eg = $st->fetch(PDO::FETCH_ASSOC);
        if (!$eg) bill_err('Engagement not found.', 404);
        if (function_exists('ops_is_client_billable') && !ops_is_client_billable((string)($eg['client_status'] ?? 'Active'))) {
            bill_err("Blocked: Client [{$eg['client_name']}] is currently [{$eg['client_status']}] and cannot be billed.", 422);
        }

        $soaNo = 'SOA-' . date('Ym') . '-' . str_pad((string)$engId, 4, '0', STR_PAD_LEFT) . '-' . substr((string)time(), -3);
        $finalDesc = $desc !== '' ? $desc : (string)$eg['title'];
        $freq = (string)($eg['billing_frequency'] ?? 'One-Time');
        $dpReq = ($freq === 'One-Time') ? round($fee * 0.5, 2) : 0.00;

        $pdo->prepare("
            INSERT INTO ops_billing_ledger
            (soa_no, engagement_id, client_id, service_line, description, billing_frequency, payment_terms, total_fee, dp_required, amount_paid, payment_status, due_date, routed_to_ops, created_by)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0.00, ?, ?, ?, ?)
        ")->execute([
            $soaNo,
            $engId,
            (int)$eg['client_id'],
            (string)($eg['service_line'] ?: 'Monthly'),
            $finalDesc,
            $freq,
            $terms,
            $fee,
            $dpReq,
            $status,
            $due,
            (int)$eg['stage_no'] >= 8 ? 1 : 0,
            (int)$me['id'],
        ]);

        ops_log($pdo, $me, 'SOA Created', "Created {$soaNo} for {$eg['ref_no']} (PHP " . number_format($fee, 2) . ", Status: {$status}).", (int)$eg['client_id'], $engId);
        bill_ok(['message' => "{$soaNo} created ({$status})."]);
    }

    // 4. Update Per-Service Recurring / Retainer Billing Schedule
    if ($action === 'update_recurring_schedule') {
        $engId   = (int)($_POST['engagement_id'] ?? 0);
        $freq    = trim((string)($_POST['billing_frequency'] ?? 'One-Time'));
        $billDay = max(1, min(28, (int)($_POST['billing_day_of_month'] ?? 20)));
        $dueDay  = max(1, min(28, (int)($_POST['due_day_of_month'] ?? 5)));
        $nextDt  = trim((string)($_POST['next_billing_date'] ?? ''));
        $recStat = trim((string)($_POST['recurring_status'] ?? 'Active'));
        $fee     = round((float)($_POST['contract_fee'] ?? 0), 2);

        if ($engId <= 0) bill_err('Invalid engagement ID.');
        if (!in_array($freq, OPS_BILLING_FREQUENCIES, true)) bill_err('Invalid billing frequency.');
        if (!in_array($recStat, ['Active', 'Paused', 'Completed'], true)) $recStat = 'Active';

        $st = $pdo->prepare('SELECT e.*, c.name AS client_name, c.status AS client_status FROM ops_engagements e JOIN ops_clients c ON c.id = e.client_id WHERE e.id = ? LIMIT 1');
        $st->execute([$engId]);
        $eg = $st->fetch(PDO::FETCH_ASSOC);
        if (!$eg) bill_err('Engagement not found.', 404);
        if ($recStat === 'Active' && function_exists('ops_is_client_billable') && !ops_is_client_billable((string)($eg['client_status'] ?? 'Active'))) {
            bill_err("Blocked: Cannot activate recurring billing for [{$eg['client_name']}] while client status is [{$eg['client_status']}].", 422);
        }

        $isRec = ($freq !== 'One-Time') ? 1 : 0;
        if ($isRec && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $nextDt)) {
            $nextDt = date('Y-m-') . str_pad((string)$billDay, 2, '0', STR_PAD_LEFT);
        } elseif (!$isRec) {
            $nextDt = null;
        }
        $finalFee = $fee > 0 ? $fee : (float)$eg['contract_fee'];

        $pdo->prepare("
            UPDATE ops_engagements
            SET is_recurring = ?, billing_frequency = ?, billing_day_of_month = ?, due_day_of_month = ?, next_billing_date = ?, recurring_status = ?, contract_fee = ?
            WHERE id = ?
        ")->execute([$isRec, $freq, $billDay, $dueDay, $nextDt, $recStat, $finalFee, $engId]);

        ops_log($pdo, $me, 'Recurring Schedule Updated', "Updated {$eg['ref_no']} schedule: {$freq} (Day {$billDay}, Due {$dueDay}, Status: {$recStat}, Fee: PHP " . number_format($finalFee, 2) . ").", (int)$eg['client_id'], $engId);
        bill_ok(['message' => "Billing schedule updated for {$eg['ref_no']} ({$freq} · {$recStat})."]);
    }

    // 5. Run Recurring Billing Auto-Queue Now
    if ($action === 'run_recurring_billing') {
        $res = ops_sync_recurring_billings($pdo, $me);
        $cnt = (int)($res['created'] ?? 0);
        bill_ok(['created' => $cnt, 'message' => $cnt > 0 ? "Generated {$cnt} due recurring billing cycle(s) into the Unbilled Queue!" : 'All due recurring billing cycles are already up to date.']);
    }

    // 6. Request Billing Adjustment (Credit Memo / Debit Memo — requires Owner/Admin approval)
    if ($action === 'request_adjustment') {
        $billId  = (int)($_POST['billing_id'] ?? 0);
        $adjType = trim((string)($_POST['adjustment_type'] ?? 'Credit Memo'));
        $amount  = round(abs((float)($_POST['amount'] ?? 0)), 2);
        $reason  = trim((string)($_POST['reason'] ?? ''));

        if ($billId <= 0 || $amount <= 0 || $reason === '') {
            bill_err('Invoice, adjustment amount, and reason are required.');
        }
        if (!in_array($adjType, ['Credit Memo', 'Debit Memo'], true)) {
            bill_err('Invalid adjustment type.');
        }

        $st = $pdo->prepare('SELECT b.*, c.name AS client_name, c.status AS client_status FROM ops_billing_ledger b JOIN ops_clients c ON c.id = b.client_id WHERE b.id = ? LIMIT 1');
        $st->execute([$billId]);
        $b = $st->fetch(PDO::FETCH_ASSOC);
        if (!$b) bill_err('SOA record not found.', 404);
        if (function_exists('ops_is_client_billable') && !ops_is_client_billable((string)($b['client_status'] ?? 'Active'))) {
            bill_err("Blocked: Client [{$b['client_name']}] is currently [{$b['client_status']}] and cannot be billed. Reactivate the client profile first if billing should resume.", 422);
        }

        $pdo->prepare("
            INSERT INTO billing_adjustments
            (billing_id, engagement_id, client_id, adjustment_type, amount, reason, status, requested_by, requested_by_name)
            VALUES (?, ?, ?, ?, ?, ?, 'Pending', ?, ?)
        ")->execute([
            $billId,
            (int)$b['engagement_id'],
            (int)$b['client_id'],
            $adjType,
            $amount,
            $reason,
            (int)$me['id'],
            (string)$me['full_name'],
        ]);

        ops_log($pdo, $me, 'Billing Adjustment Requested', "Requested {$adjType} of PHP " . number_format($amount, 2) . " on {$b['soa_no']}. Reason: {$reason}", (int)$b['client_id'], (int)$b['engagement_id']);
        bill_ok(['message' => "{$adjType} request submitted for Owner / Admin approval."]);
    }

    // 7. Approve or Reject Billing Adjustment (Owners / Admin only)
    if ($action === 'decide_adjustment') {
        if (!ops_is_owner($me) && empty($me['is_exec'])) {
            bill_err('Only Owners / Administrators can approve or reject Billing Adjustments.', 403);
        }
        $adjId   = (int)($_POST['adjustment_id'] ?? 0);
        $decision = trim((string)($_POST['decision'] ?? ''));
        $remarks = trim((string)($_POST['remarks'] ?? ''));
        if ($adjId <= 0 || !in_array($decision, ['Approved', 'Rejected'], true)) {
            bill_err('Invalid adjustment decision.');
        }

        $st = $pdo->prepare('SELECT * FROM billing_adjustments WHERE id = ? LIMIT 1');
        $st->execute([$adjId]);
        $adj = $st->fetch(PDO::FETCH_ASSOC);
        if (!$adj) bill_err('Adjustment record not found.', 404);
        if ((string)$adj['status'] !== 'Pending') bill_err('This adjustment has already been decided.');

        $pdo->prepare("UPDATE billing_adjustments SET status=?, decided_by=?, decided_by_name=?, decision_remarks=?, decided_at=NOW() WHERE id=?")
            ->execute([$decision, (int)$me['id'], (string)$me['full_name'], $remarks, $adjId]);

        if ($decision === 'Approved') {
            $signed = ((string)$adj['adjustment_type'] === 'Credit Memo') ? -abs((float)$adj['amount']) : abs((float)$adj['amount']);
            $pdo->prepare("UPDATE ops_billing_ledger SET adjustment_amount = COALESCE(adjustment_amount, 0) + ? WHERE id = ?")
                ->execute([$signed, (int)$adj['billing_id']]);
        }

        ops_log($pdo, $me, "Billing Adjustment {$decision}", "{$adj['adjustment_type']} (PHP " . number_format((float)$adj['amount'], 2) . ") {$decision}. {$remarks}", (int)$adj['client_id'], (int)$adj['engagement_id']);
        bill_ok(['message' => "Billing Adjustment marked as {$decision}."]);
    }

    // 7. Add Client Advances / Out-of-Pocket Reimbursements ON TOP OF any Billing / SOA
    if ($action === 'add_advance') {
        $billId  = (int)($_POST['billing_id'] ?? 0);
        $cat     = trim((string)($_POST['category'] ?? 'Government / BIR / SEC Fee')) ?: 'Government / BIR / SEC Fee';
        $desc    = trim((string)($_POST['description'] ?? ''));
        $amt     = round((float)($_POST['amount'] ?? 0), 2);
        $recRef  = trim((string)($_POST['receipt_ref'] ?? ''));
        if ($billId <= 0 || $desc === '' || $amt <= 0) {
            bill_err('Please select an SOA, enter an Advance Description, and specify an amount greater than ₱0.00.');
        }

        $st = $pdo->prepare('SELECT b.*, c.name AS client_name, c.status AS client_status FROM ops_billing_ledger b JOIN ops_clients c ON c.id = b.client_id WHERE b.id = ? LIMIT 1');
        $st->execute([$billId]);
        $b = $st->fetch(PDO::FETCH_ASSOC);
        if (!$b) bill_err('SOA record not found.', 404);
        if (function_exists('ops_is_client_billable') && !ops_is_client_billable((string)($b['client_status'] ?? 'Active'))) {
            bill_err("Blocked: Client [{$b['client_name']}] is currently [{$b['client_status']}] and cannot be billed. Reactivate the client profile first if billing should resume.", 422);
        }

        $pdo->prepare("
            INSERT INTO billing_advances (billing_id, engagement_id, client_id, category, description, amount, receipt_ref, status, added_by, added_by_name)
            VALUES (?, ?, ?, ?, ?, ?, ?, 'Pending Validation', ?, ?)
        ")->execute([$billId, (int)$b['engagement_id'], (int)$b['client_id'], $cat, $desc, $amt, $recRef, (int)$me['id'], (string)$me['full_name']]);

        $sumAdv = (float)$pdo->query("SELECT COALESCE(SUM(amount), 0) FROM billing_advances WHERE billing_id = {$billId} AND status <> 'Disputed'")->fetchColumn();
        $advRows = $pdo->query("SELECT description, amount FROM billing_advances WHERE billing_id = {$billId} AND status <> 'Disputed' ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
        $advNoteStr = implode(' | ', array_map(fn($x) => $x['description'] . ' (₱' . number_format((float)$x['amount'], 2) . ')', $advRows));
        $pdo->prepare('UPDATE ops_billing_ledger SET advances_amount=?, advances_note=? WHERE id=?')
            ->execute([$sumAdv, $advNoteStr, $billId]);

        ops_log($pdo, $me, 'Add Client Advance', "Added advance on {$b['soa_no']}: {$cat} — {$desc} (PHP " . number_format($amt, 2) . "). Pending Collection validation.", (int)$b['client_id'], (int)$b['engagement_id']);
        bill_ok(['message' => "Added ₱" . number_format($amt, 2) . " advance to {$b['soa_no']}. Synced to Collection Portal for validation."]);
    }

    // 8. Retry Failed SMTP Email from Retry Queue
    if ($action === 'retry_failed_email') {
        $failId = (int)($_POST['failure_id'] ?? 0);
        if ($failId <= 0) bill_err('Invalid failure queue ID.');
        $st = $pdo->prepare("SELECT * FROM billing_email_failures WHERE id = ? AND status = 'Failed' LIMIT 1");
        $st->execute([$failId]);
        $f = $st->fetch(PDO::FETCH_ASSOC);
        if (!$f) bill_err('Failed email entry not found or already resolved.', 404);
        $msg = $dispatchSoaEmail(
            (int)$f['billing_id'],
            (string)$f['to_email'],
            (string)($f['cc_emails'] ?? ''),
            (string)$f['subject'],
            (string)($f['payment_terms'] ?: '50% DP / 50% Upon Delivery'),
            (string)($f['due_date'] ?: date('Y-m-d', strtotime('+7 days'))),
            (string)($f['custom_note'] ?? '')
        );
        bill_ok(['message' => "Retry processed: {$msg}"]);
    }

    // 9. Dismiss Failed SMTP Email Entry
    if ($action === 'dismiss_failed_email') {
        $failId = (int)($_POST['failure_id'] ?? 0);
        if ($failId <= 0) bill_err('Invalid failure queue ID.');
        $pdo->prepare("UPDATE billing_email_failures SET status = 'Dismissed' WHERE id = ?")->execute([$failId]);
        bill_ok(['message' => 'Failed email alert dismissed.']);
    }

    bill_err('Unknown Billing action: ' . $action, 404);
} catch (Throwable $e) {
    bill_err($e->getMessage(), 500);
}
