<?php
declare(strict_types=1);

require_once __DIR__ . '/ops_engine.php';

$me  = ops_require_user();
$pdo = ops_db();

$action = (string)($_REQUEST['action'] ?? '');

// Live Heartbeat for On-The-Fly Queue Updates (no manual refresh needed)
if ($action === 'live_heartbeat') {
    $st = $pdo->query("SELECT COUNT(*) AS cnt, COALESCE(SUM(stage_no),0) AS stsum, COALESCE(MAX(updated_at),'') AS mx FROM ops_engagements")->fetch(PDO::FETCH_ASSOC);
    $ap = (int)$pdo->query("SELECT COUNT(*) FROM ops_approvals WHERE status='Pending'")->fetchColumn();
    $sig = md5(($st['cnt'] ?? 0) . '|' . ($st['stsum'] ?? 0) . '|' . ($st['mx'] ?? '') . '|' . $ap);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode(['ok' => true, 'hash' => $sig, 'engagements' => (int)($st['cnt'] ?? 0), 'pending_approvals' => $ap]);
    exit;
}

// CSV Report Export (GET)
if ($action === 'export_report_csv') {
    $type = (string)($_GET['type'] ?? 'engagements');
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="KMC_Operations_' . preg_replace('/[^a-z0-9_]/i', '', $type) . '_' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    if ($type === 'billing') {
        fputcsv($out, ['SOA No', 'Client', 'Service Line', 'Description', 'Total Fee', '50% DP Required', 'Amount Paid', 'Balance', 'Payment Status', 'OR Reference', 'Due Date']);
        $rows = $pdo->query("
            SELECT b.*, c.name AS client_name
            FROM ops_billing_ledger b
            LEFT JOIN ops_clients c ON c.id = b.client_id
            ORDER BY b.created_at DESC
        ")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $bal = max(0, (float)$r['total_fee'] - (float)$r['amount_paid']);
            fputcsv($out, [$r['soa_no'], $r['client_name'], $r['service_line'], $r['description'], $r['total_fee'], $r['dp_required'], $r['amount_paid'], number_format($bal, 2, '.', ''), $r['payment_status'], $r['or_reference'], $r['due_date']]);
        }
    } elseif ($type === 'audit_log') {
        fputcsv($out, ['Timestamp', 'HRIS User', 'Department', 'Action', 'Client', 'Summary']);
        $rows = $pdo->query("
            SELECT a.*, c.name AS client_name
            FROM ops_audit_log a
            LEFT JOIN ops_clients c ON c.id = a.client_id
            ORDER BY a.id DESC LIMIT 500
        ")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            fputcsv($out, [$r['created_at'], $r['user_name'], $r['user_dept'], $r['action'], $r['client_name'] ?? '—', $r['summary']]);
        }
    } else {
        fputcsv($out, ['Ref No', 'Client', 'Engagement Title', 'Service Line', 'Type', 'Stage', 'Priority', 'Fee', 'DP Paid', 'DP Waived', 'Billing Status', 'Assignee', 'QA Reviewer', 'Due Date']);
        $rows = $pdo->query("
            SELECT e.*, c.name AS client_name,
                   COALESCE(ea.full_name, ua.email, 'Unassigned') AS assignee_name,
                   COALESCE(eq.full_name, uq.email, 'Unassigned') AS qa_name
            FROM ops_engagements e
            LEFT JOIN ops_clients c ON c.id = e.client_id
            LEFT JOIN users ua ON ua.id = e.assigned_user_id
            LEFT JOIN employees ea ON ea.user_id = ua.id
            LEFT JOIN users uq ON uq.id = e.qa_reviewer_user_id
            LEFT JOIN employees eq ON eq.user_id = uq.id
            ORDER BY e.updated_at DESC
        ")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $stLabel = OPS_STAGES[(int)$r['stage_no']]['label'] ?? ('Stage ' . $r['stage_no']);
            fputcsv($out, [$r['ref_no'], $r['client_name'], $r['title'], $r['service_line'], $r['engagement_type'], $stLabel, $r['priority_tag'], $r['contract_fee'], $r['dp_paid_amount'], $r['dp_waived'] ? 'Yes' : 'No', $r['billing_status'], $r['assignee_name'], $r['qa_name'], $r['due_date']]);
        }
    }
    fclose($out);
    exit;
}

header('Content-Type: application/json; charset=UTF-8');

function ops_json_ok(array $data = []): void {
    echo json_encode(array_merge(['ok' => true], $data));
    exit;
}

function ops_json_err(string $msg, int $code = 400): void {
    http_response_code($code);
    echo json_encode(['ok' => false, 'error' => $msg]);
    exit;
}

try {
    // Read-only GET endpoints
    if ($action === 'get_ticket_360') {
        $eid = (int)($_REQUEST['engagement_id'] ?? 0);
        if ($eid <= 0) ops_json_err('Invalid Ticket / Engagement ID.');

        $st = $pdo->prepare("
            SELECT e.*,
                   c.name AS client_name, c.client_code, c.tin, c.rdo_code, c.business_type,
                   c.sec_dti_no, c.contact_person, c.contact_email, c.contact_phone, c.address AS client_address, c.status AS client_status,
                   COALESCE(ea.full_name, ua.email, 'Unassigned') AS assignee_name,
                   COALESCE(eq.full_name, uq.email, 'Unassigned') AS qa_name,
                   b.soa_no, b.total_fee, b.amount_paid, b.payment_status, b.or_reference
            FROM ops_engagements e
            JOIN ops_clients c ON c.id = e.client_id
            LEFT JOIN users ua ON ua.id = e.assigned_user_id
            LEFT JOIN employees ea ON ea.user_id = ua.id
            LEFT JOIN users uq ON uq.id = e.qa_reviewer_user_id
            LEFT JOIN employees eq ON eq.user_id = uq.id
            LEFT JOIN ops_billing_ledger b ON b.engagement_id = e.id
            WHERE e.id = ?
            LIMIT 1
        ");
        $st->execute([$eid]);
        $ticket = $st->fetch(PDO::FETCH_ASSOC);
        if (!$ticket) ops_json_err('Ticket not found.', 404);

        // Auto-issue Ops Ticket ID if already cleared for Ops
        if (empty($ticket['ops_ticket_no']) && ((int)$ticket['stage_no'] >= 8 || !empty($ticket['dp_waived']))) {
            $ticket['ops_ticket_no'] = ops_assign_ticket_no($pdo, $eid, (string)$ticket['service_line']);
        }

        // Tasks for this ticket
        $stT = $pdo->prepare("
            SELECT t.*, COALESCE(e.full_name, u.email, 'Unassigned') AS assignee_name
            FROM ops_tasks t
            LEFT JOIN users u ON u.id = t.assigned_user_id
            LEFT JOIN employees e ON e.user_id = u.id
            WHERE t.engagement_id = ?
            ORDER BY FIELD(t.status, 'In Progress', 'For Review', 'Pending', 'Completed'), t.due_date ASC, t.id ASC
        ");
        $stT->execute([$eid]);
        $tasks = $stT->fetchAll(PDO::FETCH_ASSOC);

        // Unified chronological history (Audit Log + Comments)
        $timeline = [];
        $stA = $pdo->prepare('SELECT action, summary, user_name, user_dept, created_at FROM ops_audit_log WHERE engagement_id = ? ORDER BY id DESC LIMIT 80');
        $stA->execute([$eid]);
        foreach ($stA->fetchAll(PDO::FETCH_ASSOC) as $al) {
            if ((string)$al['action'] === 'Added Note') continue; // Already shown from ops_engagement_comments (prevent duplicate timeline entry)
            $timeline[] = [
                'type' => 'audit',
                'title' => (string)$al['action'],
                'body' => (string)$al['summary'],
                'actor' => (string)$al['user_name'],
                'role' => (string)($al['user_dept'] ?? 'Operations'),
                'created_at' => (string)$al['created_at'],
            ];
        }
        $stC = $pdo->prepare('SELECT user_name, user_role, comment, created_at FROM ops_engagement_comments WHERE engagement_id = ? ORDER BY id DESC LIMIT 80');
        $stC->execute([$eid]);
        foreach ($stC->fetchAll(PDO::FETCH_ASSOC) as $cm) {
            $cmBody = (string)$cm['comment'];
            if (strpos($cmBody, '🎫 ') === 0) continue; // Skip legacy duplicate reassignment comments (already logged in ops_audit_logs)
            $timeline[] = [
                'type' => 'note',
                'title' => 'Ticket Note',
                'body' => $cmBody,
                'actor' => (string)$cm['user_name'],
                'role' => (string)($cm['user_role'] ?? 'Staff'),
                'created_at' => (string)$cm['created_at'],
            ];
        }
        usort($timeline, fn($a, $b) => strcmp($b['created_at'], $a['created_at']));

        // Linked client documents
        $allDocs = ops_get_consolidated_documents($pdo);
        $clientDocs = array_values(array_filter($allDocs, fn($d) => (int)($d['client_id'] ?? 0) === (int)$ticket['client_id']));

        // Staff directory for reassignment dropdowns
        $staff = ops_get_hris_staff($pdo);

        ops_json_ok([
            'ticket'    => $ticket,
            'tasks'     => $tasks,
            'timeline'  => $timeline,
            'documents' => array_slice($clientDocs, 0, 30),
            'staff'     => $staff,
            'stages'    => OPS_STAGES,
        ]);
    }

    if ($action === 'reassign_ticket') {
        ops_verify_csrf();
        $eid         = (int)($_POST['engagement_id'] ?? 0);
        $newQueue    = in_array($_POST['service_line'] ?? '', OPS_SERVICE_LINES, true) ? (string)$_POST['service_line'] : '';
        $newStage    = (int)($_POST['stage_no'] ?? 0);
        $newPriority = in_array($_POST['priority_tag'] ?? '', OPS_PRIORITY_TAGS, true) ? (string)$_POST['priority_tag'] : '';
        $reason      = trim((string)($_POST['reason'] ?? ''));

        if ($eid <= 0) ops_json_err('Invalid Ticket ID.');
        $st = $pdo->prepare('SELECT * FROM ops_engagements WHERE id = ? LIMIT 1');
        $st->execute([$eid]);
        $eng = $st->fetch(PDO::FETCH_ASSOC);
        if (!$eng) ops_json_err('Ticket not found.', 404);

        // Preserve untouched fields on partial quick-actions (Claim, Escalate, Hold, Send to QA)
        if (!empty($_POST['claim_self'])) {
            $claimId = (int)($me['id'] ?? 0);
            if ($claimId <= 0 && !empty($me['email'])) {
                $stMe = $pdo->prepare('SELECT id FROM users WHERE LOWER(email) = LOWER(?) LIMIT 1');
                $stMe->execute([(string)$me['email']]);
                $claimId = (int)$stMe->fetchColumn();
            }
            if ($claimId <= 0 && !empty($me['full_name'])) {
                $stMe2 = $pdo->prepare('SELECT u.id FROM users u LEFT JOIN employees e ON e.user_id = u.id WHERE LOWER(e.full_name) = LOWER(?) LIMIT 1');
                $stMe2->execute([(string)$me['full_name']]);
                $claimId = (int)$stMe2->fetchColumn();
            }
            if ($claimId <= 0) {
                ops_json_err('Unable to resolve your HRIS user ID for self-assignment. Please use Reassign / Update to select your name.', 422);
            }
            $newAssignee = $claimId;
        } elseif (array_key_exists('assigned_user_id', $_POST)) {
            $newAssignee = (int)$_POST['assigned_user_id'] ?: null;
        } else {
            $newAssignee = !empty($eng['assigned_user_id']) ? (int)$eng['assigned_user_id'] : null;
        }

        if (array_key_exists('qa_reviewer_user_id', $_POST)) {
            $newQa = (int)$_POST['qa_reviewer_user_id'] ?: null;
        } else {
            $newQa = !empty($eng['qa_reviewer_user_id']) ? (int)$eng['qa_reviewer_user_id'] : null;
        }

        $finalQueue    = $newQueue !== '' ? $newQueue : (string)$eng['service_line'];
        $finalStage    = ($newStage >= 1 && $newStage <= 12) ? $newStage : (int)$eng['stage_no'];
        $finalPriority = $newPriority !== '' ? $newPriority : (string)$eng['priority_tag'];

        // Respect 50% DP control if advancing from pre-cleared to Stage >= 8
        if ($finalStage >= 8 && (int)$eng['stage_no'] < 8 && $eng['engagement_type'] === 'Special Project') {
            $dpReq = round(((float)$eng['contract_fee'] * (float)$eng['dp_required_pct']) / 100, 2);
            if ($dpReq > 0 && (float)$eng['dp_paid_amount'] < $dpReq && empty($eng['dp_waived'])) {
                ops_json_err('Cannot move Special Project to Service Delivery (Stage 8+) before 50% Down Payment or Owner Waiver.', 422);
            }
        }

        // KEY CONTROL: Completing / advancing a Service Delivery step requires the CURRENT step to have BOTH
        // an Assigned Specialist and a QA Reviewer / Team Leader. Moving into the next step MAY either hand off
        // to another person OR leave the next step Unassigned (emphasized in queue until someone is assigned).
        $oldStageNo = (int)$eng['stage_no'];
        $allowUnassignedNext = !empty($_POST['allow_unassigned_handoff']);
        if ($finalStage >= 8 && $finalStage !== $oldStageNo) {
            $hadCurrentAssignee = !empty($eng['assigned_user_id']);
            $hadCurrentQa       = !empty($eng['qa_reviewer_user_id']);
            if ($oldStageNo >= 8 && (!$hadCurrentAssignee || !$hadCurrentQa)) {
                if (empty($newAssignee) || empty($newQa)) {
                    ops_json_err('Assignment Required: This step is currently unassigned. Please assign BOTH an Assigned Specialist and a QA Reviewer / Team Leader before completing and moving to the next step.', 422);
                }
            }
            if (!$allowUnassignedNext && (empty($newAssignee) || empty($newQa))) {
                ops_json_err('Assignment Required: Please assign BOTH an Assigned Specialist and a QA Reviewer / Team Leader (or use the Step Handoff prompt to move as Unassigned).', 422);
            }
        }

        $pdo->prepare("
            UPDATE ops_engagements
            SET service_line = ?, assigned_user_id = ?, qa_reviewer_user_id = ?, stage_no = ?, priority_tag = ?
            WHERE id = ?
        ")->execute([$finalQueue, $newAssignee, $newQa, $finalStage, $finalPriority, $eid]);

        // Keep Client Profile Account Manager / Assigned Team synced with active QA/TL or Specialist
        $clientTlSync = $newQa ?: $newAssignee;
        if ($clientTlSync) {
            $pdo->prepare('UPDATE ops_clients SET assigned_tl_user_id = ? WHERE id = ?')
                ->execute([$clientTlSync, (int)$eng['client_id']]);
        }

        $ticketNo = (string)($eng['ops_ticket_no'] ?? '');
        if ($ticketNo === '' && ($finalStage >= 8 || !empty($eng['dp_waived']))) {
            $ticketNo = ops_assign_ticket_no($pdo, $eid, $finalQueue);
        }

        // Sync open tasks when queue or assignee changes
        if ($finalQueue !== (string)$eng['service_line']) {
            $pdo->prepare("UPDATE ops_billing_ledger SET service_line = ? WHERE engagement_id = ?")->execute([$finalQueue, $eid]);
            $pdo->prepare("UPDATE ops_tasks SET department = ?, assigned_user_id = COALESCE(?, assigned_user_id) WHERE engagement_id = ? AND status <> 'Completed'")
                ->execute([$finalQueue, $newAssignee, $eid]);
        } elseif ($newAssignee && $newAssignee !== (int)($eng['assigned_user_id'] ?? 0)) {
            $pdo->prepare("UPDATE ops_tasks SET assigned_user_id = ? WHERE engagement_id = ? AND status <> 'Completed'")
                ->execute([$newAssignee, $eid]);
        }

        // Resolve staff names for audit trail
        $staffMap = [];
        foreach (ops_get_hris_staff($pdo) as $sf) {
            $staffMap[(int)$sf['id']] = (string)$sf['full_name'];
        }
        $changes = [];
        if ($finalQueue !== (string)$eng['service_line']) $changes[] = "Queue: {$eng['service_line']} -> {$finalQueue}";
        if ($newAssignee !== (int)($eng['assigned_user_id'] ?? 0)) $changes[] = 'Assignee: ' . ($staffMap[(int)($eng['assigned_user_id'] ?? 0)] ?? 'Unassigned') . ' -> ' . ($staffMap[(int)$newAssignee] ?? 'Unassigned');
        if ($newQa !== (int)($eng['qa_reviewer_user_id'] ?? 0)) $changes[] = 'QA: ' . ($staffMap[(int)($eng['qa_reviewer_user_id'] ?? 0)] ?? 'Unassigned') . ' -> ' . ($staffMap[(int)$newQa] ?? 'Unassigned');
        if ($finalStage !== (int)$eng['stage_no']) $changes[] = 'Stage: ' . (OPS_STAGES[(int)$eng['stage_no']]['label'] ?? $eng['stage_no']) . ' -> ' . (OPS_STAGES[$finalStage]['label'] ?? $finalStage);
        if ($finalPriority !== (string)$eng['priority_tag']) $changes[] = "Priority: {$eng['priority_tag']} -> {$finalPriority}";

        $summary = ($ticketNo !== '' ? "[{$ticketNo}] " : "[{$eng['ref_no']}] ") . (empty($changes) ? 'Ticket updated' : implode(' · ', $changes)) . ($reason !== '' ? " | Note: {$reason}" : '');
        ops_log($pdo, $me, 'Ticket Reassigned / Updated', $summary, (int)$eng['client_id'], $eid);

        $deptTab = $finalQueue === 'Audit' ? 'view-audit' : ($finalQueue === 'Tax Department' ? 'view-tax' : 'view-monthly');
        $notifyIds = array_values(array_unique(array_filter([$newAssignee, $newQa])));
        $notifyIds = array_values(array_filter($notifyIds, fn($id) => (int)$id !== (int)$me['id']));
        if (!empty($notifyIds)) {
            ops_notify($pdo, $notifyIds, "Ticket Updated: " . ($ticketNo ?: $eng['ref_no']), "{$me['full_name']} updated ticket: {$summary}", $deptTab);
        }

        ops_json_ok(['message' => 'Ticket updated & logged successfully!', 'ops_ticket_no' => $ticketNo]);
    }

    // Bulk Ticket Reassignment (Team Leaders / Admins)
    if ($action === 'bulk_reassign_tickets') {
        ops_verify_csrf();
        $rawIds = trim((string)($_POST['engagement_ids'] ?? ''));
        $ids = array_values(array_unique(array_filter(array_map('intval', explode(',', $rawIds)), fn($v) => $v > 0)));
        $specId = (int)($_POST['assigned_user_id'] ?? 0) ?: null;
        $qaId   = (int)($_POST['qa_reviewer_user_id'] ?? 0) ?: null;
        if (empty($ids)) ops_json_err('Please select at least one ticket.');
        if (!$specId && !$qaId) ops_json_err('Please select an Assigned Specialist and/or QA Reviewer / TL.');

        $updated = 0;
        $updEng = $pdo->prepare('UPDATE ops_engagements SET assigned_user_id = COALESCE(?, assigned_user_id), qa_reviewer_user_id = COALESCE(?, qa_reviewer_user_id) WHERE id = ?');
        $updTsk = $pdo->prepare("UPDATE ops_tasks SET assigned_user_id = ? WHERE engagement_id = ? AND status <> 'Completed'");
        $updCli = $pdo->prepare('UPDATE ops_clients SET assigned_tl_user_id = ? WHERE id = ?');
        $getEng = $pdo->prepare('SELECT id, client_id, ops_ticket_no, ref_no FROM ops_engagements WHERE id = ? LIMIT 1');

        foreach ($ids as $eid) {
            $getEng->execute([$eid]);
            $eg = $getEng->fetch(PDO::FETCH_ASSOC);
            if (!$eg) continue;
            $updEng->execute([$specId, $qaId, $eid]);
            if ($specId) $updTsk->execute([$specId, $eid]);
            $tlSync = $qaId ?: $specId;
            if ($tlSync) $updCli->execute([$tlSync, (int)$eg['client_id']]);
            $tLbl = $eg['ops_ticket_no'] ?: $eg['ref_no'];
            ops_log($pdo, $me, 'Bulk Ticket Reassigned', "[{$tLbl}] Bulk reassigned by {$me['full_name']}.", (int)$eg['client_id'], $eid);
            $updated++;
        }
        ops_json_ok(['message' => "Bulk assigned {$updated} ticket(s) successfully.", 'updated' => $updated]);
    }

    // Quick Client Status Toggle (Mark Inactive / Reactivate with Retainer Auto-Pause)
    if ($action === 'toggle_client_status') {
        ops_verify_csrf();
        $cid = (int)($_POST['client_id'] ?? 0);
        $newStatus = trim((string)($_POST['status'] ?? ''));
        if ($cid <= 0 || !in_array($newStatus, ['Active', 'Inactive'], true)) {
            ops_json_err('Invalid client ID or target status.');
        }
        $st = $pdo->prepare('SELECT id, name, status FROM ops_clients WHERE id = ? LIMIT 1');
        $st->execute([$cid]);
        $cl = $st->fetch(PDO::FETCH_ASSOC);
        if (!$cl) ops_json_err('Client not found.', 404);

        $pdo->prepare('UPDATE ops_clients SET status = ? WHERE id = ?')->execute([$newStatus, $cid]);
        $pausedCount = 0;
        if ($newStatus === 'Inactive') {
            $pSt = $pdo->prepare("UPDATE ops_engagements SET recurring_status = 'Paused' WHERE client_id = ? AND billing_frequency IN ('Monthly','Quarterly','Semi-Annual','Annual') AND COALESCE(recurring_status, 'Active') = 'Active'");
            $pSt->execute([$cid]);
            $pausedCount = $pSt->rowCount();
        }
        ops_log(
            $pdo,
            $me,
            "Client Marked {$newStatus}",
            "Client [{$cl['name']}] status changed {$cl['status']} -> {$newStatus}." . ($pausedCount > 0 ? " Auto-paused {$pausedCount} recurring retainer(s)." : ''),
            $cid
        );
        ops_json_ok([
            'message' => $newStatus === 'Inactive'
                ? "Client [{$cl['name']}] marked Inactive" . ($pausedCount > 0 ? " ({$pausedCount} retainer(s) auto-paused — will not be billed)." : ' (will not be billed).')
                : "Client [{$cl['name']}] reactivated to Active.",
            'status' => $newStatus,
            'paused_retainers' => $pausedCount,
        ]);
    }

    if ($action === 'get_client_360') {
        $cid = (int)($_GET['client_id'] ?? 0);
        $qCode = trim((string)($_GET['client_code'] ?? ''));
        $qName = trim((string)($_GET['company_name'] ?? ''));
        $client = null;
        if ($cid > 0) {
            $st = $pdo->prepare("
                SELECT c.*, COALESCE(et.full_name, ut.email, 'Unassigned') AS tl_name
                FROM ops_clients c
                LEFT JOIN users ut ON ut.id = c.assigned_tl_user_id
                LEFT JOIN employees et ON et.user_id = ut.id
                WHERE c.id = ? LIMIT 1
            ");
            $st->execute([$cid]);
            $client = $st->fetch(PDO::FETCH_ASSOC);
        } elseif ($qCode !== '' || $qName !== '') {
            $st = $pdo->prepare("
                SELECT c.*, COALESCE(et.full_name, ut.email, 'Unassigned') AS tl_name
                FROM ops_clients c
                LEFT JOIN users ut ON ut.id = c.assigned_tl_user_id
                LEFT JOIN employees et ON et.user_id = ut.id
                WHERE (? <> '' AND LOWER(c.client_code) = LOWER(?))
                   OR (? <> '' AND LOWER(c.name) = LOWER(?))
                LIMIT 1
            ");
            $st->execute([$qCode, $qCode, $qName, $qName]);
            $client = $st->fetch(PDO::FETCH_ASSOC);
            if ($client) $cid = (int)$client['id'];
        }
        if (!$client) ops_json_err('Client not found.', 404);

        $stE = $pdo->prepare("
            SELECT e.*,
                   COALESCE(ea.full_name, ua.email, 'Unassigned') AS assignee_name,
                   COALESCE(eq.full_name, uq.email, 'Unassigned') AS qa_name,
                   (SELECT t.title FROM ops_tasks t WHERE t.engagement_id = e.id AND t.status <> 'Completed' ORDER BY t.due_date ASC, t.id ASC LIMIT 1) AS next_task_title,
                   (SELECT COUNT(*) FROM ops_tasks t WHERE t.engagement_id = e.id) AS task_total,
                   (SELECT COUNT(*) FROM ops_tasks t WHERE t.engagement_id = e.id AND t.status = 'Completed') AS task_done
            FROM ops_engagements e
            LEFT JOIN users ua ON ua.id = e.assigned_user_id
            LEFT JOIN employees ea ON ea.user_id = ua.id
            LEFT JOIN users uq ON uq.id = e.qa_reviewer_user_id
            LEFT JOIN employees eq ON eq.user_id = uq.id
            WHERE e.client_id = ?
            ORDER BY e.updated_at DESC
        ");
        $stE->execute([$cid]);
        $engagements = $stE->fetchAll(PDO::FETCH_ASSOC);

        $stB = $pdo->prepare('SELECT * FROM ops_billing_ledger WHERE client_id = ? ORDER BY created_at DESC');
        $stB->execute([$cid]);
        $billing = $stB->fetchAll(PDO::FETCH_ASSOC);

        $totalBilled = 0.0;
        $totalAdvances = 0.0;
        $totalCollected = 0.0;
        foreach ($billing as $br) {
            $advAmt = (float)($br['advances_amount'] ?? 0);
            $adjAmt = (float)($br['adjustment_amount'] ?? 0);
            $totalBilled += max(0, (float)($br['total_fee'] ?? 0) + $adjAmt + $advAmt);
            $totalAdvances += $advAmt;
            $totalCollected += (float)($br['amount_paid'] ?? 0);
        }

        // Load itemized Client Advances (from Billing/Collection/Proposals) & Payables Disbursements
        $clientAdvances = [];
        try {
            $stAdv = $pdo->prepare("SELECT a.*, b.soa_no FROM billing_advances a LEFT JOIN ops_billing_ledger b ON b.id = a.billing_id WHERE a.client_id = ? ORDER BY a.created_at DESC");
            $stAdv->execute([$cid]);
            $clientAdvances = $stAdv->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {}

        $clientDisbursements = [];
        try {
            $stAp = $pdo->prepare("SELECT id, voucher_no, category, classification, payee, particulars, amount, status, reimbursement_status, due_date, paid_at FROM ap_disbursements WHERE client_id = ? ORDER BY created_at DESC");
            $stAp->execute([$cid]);
            $clientDisbursements = $stAp->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {}

        $docs = ops_get_consolidated_documents($pdo, $cid, (string)$client['name']);

        $stA = $pdo->prepare('SELECT * FROM ops_audit_log WHERE client_id = ? ORDER BY id DESC LIMIT 60');
        $stA->execute([$cid]);
        $history = $stA->fetchAll(PDO::FETCH_ASSOC);

        $canViewBilling = !empty($me['is_exec']) || ops_user_has_dept($me, 'Billing') || !empty($me['can_approve']);
        $canViewTin     = !empty($me['is_exec']) || ops_user_has_dept($me, 'Tax Department') || ops_user_has_dept($me, 'Audit') || ops_user_has_dept($me, 'Billing') || ops_user_has_dept($me, 'Monthly');
        if (!$canViewTin && !empty($client['tin'])) {
            $client['tin'] = 'Restricted (Authorized Users Only)';
        }

        ops_json_ok([
            'client'        => $client,
            'engagements'   => $engagements,
            'billing'       => $canViewBilling ? $billing : [],
            'advances'      => $clientAdvances,
            'disbursements' => $clientDisbursements,
            'totals'        => [
                'billed'      => round($totalBilled, 2),
                'advances'    => round($totalAdvances, 2),
                'collected'   => round($totalCollected, 2),
                'outstanding' => round(max(0.0, $totalBilled - $totalCollected), 2),
            ],
            'documents'   => $docs,
            'history'     => $history,
            'permissions' => [
                'can_view_billing' => $canViewBilling,
                'can_view_tin'     => $canViewTin,
                'can_edit_client'  => true,
            ],
        ]);
    }

    if ($action === 'poll_notifications') {
        $stN = $pdo->prepare('SELECT id, title, message, target_tab, is_read, created_at FROM ops_notifications WHERE user_id = ? ORDER BY id DESC LIMIT 30');
        $stN->execute([(int)$me['id']]);
        $items = $stN->fetchAll(PDO::FETCH_ASSOC);
        $unread = 0;
        foreach ($items as &$it) {
            $it['id'] = (int)$it['id'];
            $it['is_read'] = (int)$it['is_read'];
            $it['time_label'] = date('M j, g:i A', strtotime((string)$it['created_at']));
            if (!$it['is_read']) $unread++;
        }
        unset($it);

        $pendingApp = 0;
        if ($me['can_approve'] || $me['is_exec']) {
            $pendingApp = (int)$pdo->query("SELECT COUNT(*) FROM ops_approvals WHERE status = 'Pending'")->fetchColumn();
        }
        $overdueBilling = (int)$pdo->query("SELECT COUNT(*) FROM ops_billing_ledger WHERE (total_fee - amount_paid) > 0 AND due_date IS NOT NULL AND due_date < CURDATE()")->fetchColumn();

        ops_json_ok([
            'unread_count'    => $unread,
            'pending_approvals' => $pendingApp,
            'overdue_billing' => $overdueBilling,
            'items'           => $items,
        ]);
    }

    if ($action === 'get_engagement_comments') {
        $eid = (int)($_GET['engagement_id'] ?? 0);
        if ($eid <= 0) ops_json_err('Invalid engagement ID.');
        $stE = $pdo->prepare('SELECT e.id, e.ref_no, e.title, e.service_line, e.scope_notes, e.created_at, c.name AS client_name FROM ops_engagements e JOIN ops_clients c ON c.id = e.client_id WHERE e.id = ? LIMIT 1');
        $stE->execute([$eid]);
        $eng = $stE->fetch(PDO::FETCH_ASSOC);
        if (!$eng) ops_json_err('Engagement not found.', 404);

        $stC = $pdo->prepare('SELECT * FROM ops_engagement_comments WHERE engagement_id = ? ORDER BY id DESC LIMIT 100');
        $stC->execute([$eid]);
        ops_json_ok([
            'engagement' => $eng,
            'comments'   => $stC->fetchAll(PDO::FETCH_ASSOC),
        ]);
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        ops_json_err('Method not allowed', 405);
    }

    ops_verify_csrf();

    if ($action === 'add_engagement_comment') {
        $eid = (int)($_POST['engagement_id'] ?? 0);
        $comment = trim((string)($_POST['comment'] ?? ''));
        if ($eid <= 0 || $comment === '') ops_json_err('Please enter a note or comment.');

        $stE = $pdo->prepare('SELECT id, client_id, ref_no, title, service_line, assigned_user_id, qa_reviewer_user_id FROM ops_engagements WHERE id = ? LIMIT 1');
        $stE->execute([$eid]);
        $eng = $stE->fetch(PDO::FETCH_ASSOC);
        if (!$eng) ops_json_err('Engagement not found.', 404);

        $roleLabel = trim((string)($me['position'] ?: $me['ops_role'] ?: 'Team Member'));
        $pdo->prepare('INSERT INTO ops_engagement_comments (engagement_id, client_id, user_id, user_name, user_role, comment) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$eid, (int)$eng['client_id'], (int)$me['id'], (string)$me['full_name'], $roleLabel, $comment]);

        $deptTab = $eng['service_line'] === 'Audit' ? 'view-audit' : ($eng['service_line'] === 'Tax Department' ? 'view-tax' : 'view-monthly');
        $notifyIds = array_values(array_filter(array_unique([(int)$eng['assigned_user_id'], (int)$eng['qa_reviewer_user_id']]), fn($uid) => $uid > 0 && $uid !== (int)$me['id']));
        if (!empty($notifyIds)) {
            ops_notify($pdo, $notifyIds, "New Note on {$eng['ref_no']}", "{$me['full_name']}: {$comment}", $deptTab);
        }
        ops_log($pdo, $me, 'Added Note', "Commented on {$eng['ref_no']} ({$eng['title']}): {$comment}", (int)$eng['client_id'], $eid);
        ops_json_ok([
            'message' => 'Note added with your HRIS name.',
            'comment' => [
                'user_name'  => (string)$me['full_name'],
                'user_role'  => $roleLabel,
                'comment'    => $comment,
                'created_at' => date('Y-m-d H:i:s'),
            ],
        ]);
    }

    if ($action === 'sync_portals') {
        $stats = ops_sync_external_portals($pdo, $me);
        ops_log($pdo, $me, 'Portal Sync', "Synced Marketing & Billing portals (Clients: +{$stats['clients_synced']}, Engagements: +{$stats['engagements_synced']}, Auto-Billing: +{$stats['billing_created']}).");
        ops_json_ok([
            'stats'   => $stats,
            'message' => "Synced portals: +{$stats['clients_synced']} clients, +{$stats['engagements_synced']} engagements, +{$stats['billing_created']} Billing SOAs.",
        ]);
    }

    if ($action === 'renew_monthly_cycle') {
        $ym = trim((string)($_POST['period_ym'] ?? date('Y-m')));
        $engId = (int)($_POST['engagement_id'] ?? 0) ?: null;
        $res = ops_renew_monthly_tasks($pdo, $me, $ym, $engId);
        if ($res['renewed'] === 0 && $res['skipped'] > 0) {
            ops_json_ok(['stats' => $res, 'message' => "All recurring engagements were already renewed for {$res['period']} (no duplicates created)."]);
        }
        ops_json_ok([
            'stats'   => $res,
            'message' => "Renewed {$res['renewed']} engagement(s) for {$res['period']} (+{$res['tasks_created']} monthly tasks created).",
        ]);
    }

    // 1. CLIENT PORTFOLIO CRUD
    if ($action === 'save_client') {
        $id = (int)($_POST['id'] ?? 0);
        $name = trim((string)($_POST['name'] ?? ''));
        if ($name === '') ops_json_err('Client / Company name is required.');

        $code = trim((string)($_POST['client_code'] ?? ''));
        if ($code === '') {
            $code = 'KMC-CL-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 5));
        }
        $tradeName = trim((string)($_POST['trade_name'] ?? ''));
        $tin = trim((string)($_POST['tin'] ?? ''));
        $rdo = trim((string)($_POST['rdo_code'] ?? ''));
        $bType = trim((string)($_POST['business_type'] ?? 'Domestic Corporation'));
        $vatStatus = trim((string)($_POST['vat_status'] ?? 'VAT'));
        $secNo = trim((string)($_POST['sec_dti_no'] ?? ''));
        $cPerson = trim((string)($_POST['contact_person'] ?? ''));
        $cEmail = trim((string)($_POST['contact_email'] ?? ''));
        $cPhone = trim((string)($_POST['contact_phone'] ?? ''));
        $addr = trim((string)($_POST['address'] ?? ''));
        $drive = trim((string)($_POST['google_drive_url'] ?? ''));
        $gc = trim((string)($_POST['client_gc_link'] ?? ''));
        $terms = trim((string)($_POST['billing_terms'] ?? 'Monthly Retainer'));
        $retainer = max(0, round((float)($_POST['retainer_amount'] ?? 0), 2));
        $tlId = (int)($_POST['assigned_tl_user_id'] ?? 0) ?: ((int)($me['id'] ?? 0) ?: null);
        $status = trim((string)($_POST['status'] ?? 'Active'));
        $dateAcq = trim((string)($_POST['date_acquired'] ?? '')) ?: null;
        $notes = trim((string)($_POST['notes'] ?? ''));

        if ($id > 0) {
            $oldNameSt = $pdo->prepare("SELECT name, client_code FROM ops_clients WHERE id = ? LIMIT 1");
            $oldNameSt->execute([$id]);
            $oldRow = $oldNameSt->fetch(PDO::FETCH_ASSOC) ?: [];

            $upd = $pdo->prepare("
                UPDATE ops_clients
                SET client_code=?, name=?, trade_name=?, tin=?, rdo_code=?, business_type=?, vat_status=?, sec_dti_no=?,
                    contact_person=?, contact_email=?, contact_phone=?, address=?,
                    google_drive_url=?, client_gc_link=?, billing_terms=?, retainer_amount=?,
                    assigned_tl_user_id=?, status=?, date_acquired=?, notes=?
                WHERE id=?
            ");
            $upd->execute([$code, $name, $tradeName, $tin, $rdo, $bType, $vatStatus, $secNo, $cPerson, $cEmail, $cPhone, $addr, $drive, $gc, $terms, $retainer, $tlId, $status, $dateAcq, $notes, $id]);

            // Auto-pause active recurring retainer schedules if client is marked Inactive / Terminated / Dormant / Cancelled
            if (!ops_is_client_billable($status)) {
                $pSt = $pdo->prepare("UPDATE ops_engagements SET recurring_status = 'Paused' WHERE client_id = ? AND billing_frequency IN ('Monthly','Quarterly','Semi-Annual','Annual') AND COALESCE(recurring_status, 'Active') = 'Active'");
                $pSt->execute([$id]);
                if ($pSt->rowCount() > 0) {
                    ops_log($pdo, $me, 'Retainers Auto-Paused', "Client [{$name}] marked as [{$status}] — auto-paused {$pSt->rowCount()} recurring retainer schedule(s) so client will not be billed.", $id);
                }
            }

            // Bidirectional One Client Database sync helper -> Marketing (MySQL kmc_state_store + JSON) & HRIS
            $syncClientEverywhere = function (array $cli, string $oldN = '', string $oldC = '') use ($pdo, $me): void {
                // 1. Sync to Marketing (kmc_state_store['marketing_module_v2'] + shared/marketing_module_store.json)
                try {
                    $mktFile = dirname(__DIR__) . '/shared/marketing_module_store.json';
                    $mktStore = null;
                    try {
                        $stM = $pdo->prepare("SELECT payload FROM kmc_state_store WHERE store_key = 'marketing_module_v2' LIMIT 1");
                        $stM->execute();
                        $rawDb = $stM->fetchColumn();
                        if (is_string($rawDb) && $rawDb !== '') {
                            $dec = json_decode($rawDb, true);
                            if (is_array($dec) && isset($dec['clients']) && is_array($dec['clients'])) {
                                $mktStore = $dec;
                            }
                        }
                    } catch (Throwable $e) {}
                    if (!$mktStore && is_file($mktFile)) {
                        $dec = json_decode((string)@file_get_contents($mktFile), true);
                        if (is_array($dec) && isset($dec['clients']) && is_array($dec['clients'])) {
                            $mktStore = $dec;
                        }
                    }
                    if (is_array($mktStore)) {
                        $newN = strtolower(trim((string)$cli['name']));
                        $newC = strtolower(trim((string)$cli['client_code']));
                        $oldNLow = strtolower(trim($oldN));
                        $oldCLow = strtolower(trim($oldC));
                        $matched = false;
                        foreach ($mktStore['clients'] as &$mc) {
                            $mcId = strtolower(trim((string)($mc['id'] ?? '')));
                            $mcNm = strtolower(trim((string)($mc['company_name'] ?? '')));
                            if (($mcId !== '' && ($mcId === $oldCLow || $mcId === $newC)) || ($mcNm !== '' && ($mcNm === $oldNLow || $mcNm === $newN))) {
                                $mc['company_name']   = $cli['name'];
                                $mc['trade_name']     = $cli['trade_name'];
                                $mc['tin']            = $cli['tin'] ?: '000-000-000-000';
                                $mc['rdo']            = $cli['rdo_code'];
                                $mc['business_type']  = $cli['business_type'];
                                $mc['vat_status']     = $cli['vat_status'];
                                $mc['contact_person'] = $cli['contact_person'] ?: $cli['name'];
                                $mc['email']          = $cli['contact_email'];
                                $mc['phone']          = $cli['contact_phone'];
                                $mc['address']        = $cli['address'];
                                $matched = true;
                                break;
                            }
                        }
                        unset($mc);
                        if (!$matched) {
                            $cTypeMap = [
                                'Audit'          => 'Audit Contract',
                                'Tax Department' => 'Tax Department Proposal',
                                'SEC'            => 'SEC Proposal',
                                'BIR LOA'        => 'Tax Department Proposal',
                                'Monthly'        => 'Monthly Retainers Contract',
                            ];
                            $svcLineKey = (string)($cli['init_service_line'] ?? 'Monthly');
                            array_unshift($mktStore['clients'], [
                                'id'                  => (string)$cli['client_code'],
                                'company_name'        => (string)$cli['name'],
                                'trade_name'          => (string)$cli['trade_name'],
                                'tin'                 => (string)($cli['tin'] ?: '000-000-000-000'),
                                'rdo'                 => (string)$cli['rdo_code'],
                                'business_type'       => (string)$cli['business_type'],
                                'vat_status'          => (string)$cli['vat_status'],
                                'source'              => 'Client Portfolio (Direct)',
                                'contract_type'       => $cTypeMap[$svcLineKey] ?? 'Monthly Retainers Contract',
                                'assigned_specialist' => (string)($me['full_name'] ?? 'Operations'),
                                'contact_person'      => (string)($cli['contact_person'] ?: $cli['name']),
                                'email'               => (string)$cli['contact_email'],
                                'phone'               => (string)$cli['contact_phone'],
                                'address'             => (string)$cli['address'],
                                'cor_file'            => '',
                                'other_docs'          => '',
                                'inquiry_status'      => 'Qualified',
                                'encoded_by'          => (string)($me['full_name'] ?? 'Operations'),
                                'created_at'          => date('Y-m-d'),
                            ]);
                        }
                        $jsonOut = json_encode($mktStore, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                        if (is_string($jsonOut)) {
                            @file_put_contents($mktFile, $jsonOut, LOCK_EX);
                            try {
                                $stUp = $pdo->prepare("INSERT INTO kmc_state_store (store_key, payload) VALUES ('marketing_module_v2', ?) ON DUPLICATE KEY UPDATE payload = VALUES(payload)");
                                $stUp->execute([$jsonOut]);
                            } catch (Throwable $e) {}
                        }
                    }
                } catch (Throwable $e) {}

                // 2. Sync to HRIS enterprise_clients if table exists
                try {
                    $stEc = $pdo->prepare('SELECT id FROM enterprise_clients WHERE client_code = ? OR LOWER(TRIM(name)) = LOWER(TRIM(?)) LIMIT 1');
                    $stEc->execute([$cli['client_code'], $cli['name']]);
                    $ecId = $stEc->fetchColumn();
                    $ecStatus = ($cli['status'] === 'Active') ? 'Healthy' : 'Review';
                    if ($ecId) {
                        $pdo->prepare('UPDATE enterprise_clients SET client_code=?, name=?, status=?, notes=? WHERE id=?')
                            ->execute([$cli['client_code'], $cli['name'], $ecStatus, $cli['notes'], (int)$ecId]);
                    } else {
                        $pdo->prepare('INSERT INTO enterprise_clients (client_code, name, module, tier, status, notes) VALUES (?, ?, ?, ?, ?, ?)')
                            ->execute([$cli['client_code'], $cli['name'], (string)($cli['init_service_line'] ?? 'Full Accounting'), 'Enterprise', $ecStatus, $cli['notes']]);
                    }
                } catch (Throwable $e) {}
            };

            $syncClientEverywhere([
                'client_code' => $code, 'name' => $name, 'trade_name' => $tradeName, 'tin' => $tin,
                'rdo_code' => $rdo, 'business_type' => $bType, 'vat_status' => $vatStatus,
                'contact_person' => $cPerson, 'contact_email' => $cEmail, 'contact_phone' => $cPhone,
                'address' => $addr, 'status' => $status, 'notes' => $notes,
            ], (string)($oldRow['name'] ?? ''), (string)($oldRow['client_code'] ?? ''));

            ops_log($pdo, $me, 'Update Client', "Updated client portfolio profile for {$name} ({$code}) and synced across Marketing & HRIS.", $id);
            ops_json_ok(['id' => $id, 'message' => "Client '{$name}' updated and synced across Operations, Marketing & HRIS."]);
        } else {
            $dupChk = $pdo->prepare('SELECT id, name FROM ops_clients WHERE client_code = ? OR LOWER(TRIM(name)) = LOWER(TRIM(?)) LIMIT 1');
            $dupChk->execute([$code, $name]);
            if ($dupRow = $dupChk->fetch(PDO::FETCH_ASSOC)) {
                ops_json_err("A client with the same Client Code or Registered Business Name already exists ({$dupRow['name']}).");
            }
            $ins = $pdo->prepare("
                INSERT INTO ops_clients
                (client_code, name, trade_name, tin, rdo_code, business_type, vat_status, sec_dti_no, contact_person, contact_email, contact_phone, address, google_drive_url, client_gc_link, billing_terms, retainer_amount, assigned_tl_user_id, status, date_acquired, notes, created_by)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $ins->execute([$code, $name, $tradeName, $tin, $rdo, $bType, $vatStatus, $secNo, $cPerson, $cEmail, $cPhone, $addr, $drive, $gc, $terms, $retainer, $tlId, $status, $dateAcq, $notes, (int)$me['id']]);
            $newId = (int)$pdo->lastInsertId();

            $initSvcLine = in_array($_POST['init_service_line'] ?? '', OPS_SERVICE_LINES, true) ? (string)$_POST['init_service_line'] : 'Monthly';

            // 1. Always sync new client to Marketing (kmc_state_store + JSON) & HRIS enterprise_clients
            try {
                $mktFile = dirname(__DIR__) . '/shared/marketing_module_store.json';
                $mktStore = null;
                try {
                    $stM = $pdo->prepare("SELECT payload FROM kmc_state_store WHERE store_key = 'marketing_module_v2' LIMIT 1");
                    $stM->execute();
                    $rawDb = $stM->fetchColumn();
                    if (is_string($rawDb) && $rawDb !== '') {
                        $dec = json_decode($rawDb, true);
                        if (is_array($dec) && isset($dec['clients']) && is_array($dec['clients'])) $mktStore = $dec;
                    }
                } catch (Throwable $e) {}
                if (!$mktStore && is_file($mktFile)) {
                    $dec = json_decode((string)@file_get_contents($mktFile), true);
                    if (is_array($dec) && isset($dec['clients']) && is_array($dec['clients'])) $mktStore = $dec;
                }
                if (is_array($mktStore)) {
                    $existsInMkt = false;
                    foreach ($mktStore['clients'] as $mc) {
                        if (strcasecmp(trim((string)($mc['company_name'] ?? '')), $name) === 0 || strcasecmp(trim((string)($mc['id'] ?? '')), $code) === 0) {
                            $existsInMkt = true;
                            break;
                        }
                    }
                    if (!$existsInMkt) {
                        $cTypeMap = [
                            'Audit' => 'Audit Contract',
                            'Tax Department' => 'Tax Department Proposal',
                            'SEC' => 'SEC Proposal',
                            'BIR LOA' => 'Tax Department Proposal',
                            'Monthly' => 'Monthly Retainers Contract',
                        ];
                        array_unshift($mktStore['clients'], [
                            'id'                  => $code,
                            'company_name'        => $name,
                            'trade_name'          => $tradeName,
                            'tin'                 => $tin ?: '000-000-000-000',
                            'rdo'                 => $rdo,
                            'business_type'       => $bType,
                            'vat_status'          => $vatStatus,
                            'source'              => 'Client Portfolio (Direct)',
                            'contract_type'       => $cTypeMap[$initSvcLine] ?? 'Monthly Retainers Contract',
                            'assigned_specialist' => (string)($me['full_name'] ?? 'Operations'),
                            'contact_person'      => $cPerson ?: $name,
                            'email'               => $cEmail,
                            'phone'               => $cPhone,
                            'address'             => $addr,
                            'cor_file'            => '',
                            'other_docs'          => '',
                            'inquiry_status'      => 'Qualified',
                            'encoded_by'          => (string)($me['full_name'] ?? 'Operations'),
                            'created_at'          => date('Y-m-d'),
                        ]);
                        $jsonOut = json_encode($mktStore, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                        if (is_string($jsonOut)) {
                            @file_put_contents($mktFile, $jsonOut, LOCK_EX);
                            try {
                                $pdo->prepare("INSERT INTO kmc_state_store (store_key, payload) VALUES ('marketing_module_v2', ?) ON DUPLICATE KEY UPDATE payload = VALUES(payload)")
                                    ->execute([$jsonOut]);
                            } catch (Throwable $e) {}
                        }
                    }
                }
            } catch (Throwable $e) {}

            try {
                $stEc = $pdo->prepare('SELECT id FROM enterprise_clients WHERE client_code = ? OR LOWER(TRIM(name)) = LOWER(TRIM(?)) LIMIT 1');
                $stEc->execute([$code, $name]);
                if (!$stEc->fetchColumn()) {
                    $pdo->prepare('INSERT INTO enterprise_clients (client_code, name, module, tier, status, notes) VALUES (?, ?, ?, ?, ?, ?)')
                        ->execute([$code, $name, $initSvcLine, 'Enterprise', $status === 'Active' ? 'Healthy' : 'Review', $notes]);
                }
            } catch (Throwable $e) {}

            // 2. Stage-aware multi-service creation & routing (Billing -> Collection -> Operations)
            $linkedSummary = ['Client Portfolio', 'Marketing', 'HRIS'];
            $routeMode = trim((string)($_POST['init_route_mode'] ?? ''));
            if ($routeMode === '') {
                $routeMode = !empty($_POST['create_initial_engagement']) ? (((int)($_POST['init_stage_no'] ?? 6) === 8) ? 'ops' : 'billing') : 'marketing_only';
            }

            // Update Marketing inquiry_status to 'New' if marketing_only
            if ($routeMode === 'marketing_only') {
                try {
                    $mktFile = dirname(__DIR__) . '/shared/marketing_module_store.json';
                    $stM = $pdo->prepare("SELECT payload FROM kmc_state_store WHERE store_key = 'marketing_module_v2' LIMIT 1");
                    $stM->execute();
                    $rawDb = $stM->fetchColumn();
                    $ms = is_string($rawDb) && $rawDb !== '' ? json_decode($rawDb, true) : (is_file($mktFile) ? json_decode((string)@file_get_contents($mktFile), true) : null);
                    if (is_array($ms) && !empty($ms['clients'])) {
                        foreach ($ms['clients'] as &$mc) {
                            if (strcasecmp(trim((string)($mc['id'] ?? '')), $code) === 0 || strcasecmp(trim((string)($mc['company_name'] ?? '')), $name) === 0) {
                                $mc['inquiry_status'] = 'New';
                                break;
                            }
                        }
                        unset($mc);
                        $jOut = json_encode($ms, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                        if (is_string($jOut)) {
                            @file_put_contents($mktFile, $jOut, LOCK_EX);
                            $pdo->prepare("INSERT INTO kmc_state_store (store_key, payload) VALUES ('marketing_module_v2', ?) ON DUPLICATE KEY UPDATE payload = VALUES(payload)")->execute([$jOut]);
                        }
                    }
                } catch (Throwable $e) {}
            }

            $createdRefs = [];
            if ($routeMode === 'billing' || $routeMode === 'ops') {
                $servicesInput = [];
                $rawJson = trim((string)($_POST['init_services_json'] ?? ''));
                if ($rawJson !== '') {
                    $decSvcs = json_decode($rawJson, true);
                    if (is_array($decSvcs)) $servicesInput = $decSvcs;
                }
                if (empty($servicesInput)) {
                    $fallbackTitle = trim((string)($_POST['init_service_title'] ?? '')) ?: ($initSvcLine . ' Service Engagement');
                    $fallbackFee = round((float)($_POST['init_contract_fee'] ?? 0), 2);
                    $servicesInput[] = [
                        'title'             => $fallbackTitle,
                        'service_line'      => $initSvcLine,
                        'engagement_type'   => trim((string)($_POST['init_engagement_type'] ?? 'Monthly Retainer')),
                        'billing_frequency' => trim((string)($_POST['init_billing_frequency'] ?? 'Monthly')),
                        'fee'               => $fallbackFee > 0 ? $fallbackFee : $retainer,
                    ];
                }

                $initStage = ($routeMode === 'ops') ? 8 : 6;
                $needsAdminApproval = (!$me['is_exec'] && !$me['can_approve']);
                $billDay   = max(1, min(28, (int)($_POST['init_billing_day'] ?? 20)));
                $dueDay    = max(1, min(28, (int)($_POST['init_due_day'] ?? 5)));
                $payTerms  = trim((string)($_POST['init_payment_terms'] ?? '')) ?: '50% DP / 50% Upon Delivery';
                $periodLbl = trim((string)($_POST['init_period_label'] ?? '')) ?: date('F Y');
                $opsStaff  = (int)($_POST['init_assigned_user_id'] ?? 0) ?: $tlId;
                $opsQa     = (int)($_POST['init_qa_reviewer_user_id'] ?? 0) ?: null;
                $opsPrio   = in_array($_POST['init_priority_tag'] ?? '', OPS_PRIORITY_TAGS, true) ? (string)$_POST['init_priority_tag'] : 'NORMAL';
                $opsDue    = trim((string)($_POST['init_due_date'] ?? '')) ?: null;

                $insEng = $pdo->prepare("
                    INSERT INTO ops_engagements
                    (ref_no, client_id, title, service_line, engagement_type, is_recurring, billing_frequency, billing_day_of_month, due_day_of_month, next_billing_date, recurring_status, stage_no, priority_tag, contract_fee, dp_required_pct, assigned_user_id, qa_reviewer_user_id, due_date, period_label, scope_notes, status, created_by)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Active', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ");
                $stNewE = $pdo->prepare('SELECT * FROM ops_engagements WHERE id = ? LIMIT 1');
                $updTerms = $pdo->prepare('UPDATE ops_billing_ledger SET payment_terms = ? WHERE engagement_id = ?');

                $totalCreatedFee = 0.0;
                $createdEngIds = [];
                $serviceNames = [];
                foreach ($servicesInput as $svc) {
                    $sTitle = trim((string)($svc['title'] ?? ''));
                    if ($sTitle === '') continue;
                    $sLine = in_array($svc['service_line'] ?? '', OPS_SERVICE_LINES, true) ? (string)$svc['service_line'] : 'Monthly';
                    $sType = trim((string)($svc['engagement_type'] ?? 'Monthly Retainer')) ?: 'Monthly Retainer';
                    $sFreq = in_array($svc['billing_frequency'] ?? '', OPS_BILLING_FREQUENCIES, true) ? (string)$svc['billing_frequency'] : 'Monthly';
                    $isRec = ($sFreq !== 'One-Time') ? 1 : 0;
                    $sFee  = max(0, round((float)($svc['fee'] ?? 0), 2));
                    if ($sFee <= 0 && $retainer > 0 && count($servicesInput) === 1) $sFee = $retainer;
                    $dpPct = $sType === 'Special Project' ? 50.00 : 0.00;
                    $refNo = 'KMC-OPS-' . date('Y') . '-' . str_pad((string)random_int(100, 9999), 4, '0', STR_PAD_LEFT);
                    $nextBillDate = null;
                    if ($isRec) {
                        $dayPad = str_pad((string)$billDay, 2, '0', STR_PAD_LEFT);
                        $cand = date('Y-m') . '-' . $dayPad;
                        $nextBillDate = (strtotime($cand) < strtotime(date('Y-m-d'))) ? date('Y-m', strtotime('+1 month')) . '-' . $dayPad : $cand;
                    }

                    $storedStage  = $needsAdminApproval ? 3 : $initStage;
                    $storedStatus = $needsAdminApproval ? 'Pending Approval' : 'Active';

                    $insEng->execute([
                        $refNo, $newId, $sTitle, $sLine, $sType, $isRec, $sFreq, $billDay, $dueDay,
                        $nextBillDate, $storedStage, $opsPrio, $sFee, $dpPct, $opsStaff, $opsQa, $opsDue, $periodLbl, $notes, $storedStatus, (int)$me['id']
                    ]);
                    $newEngId = (int)$pdo->lastInsertId();
                    $createdRefs[] = $refNo;
                    $createdEngIds[] = $newEngId;
                    $serviceNames[] = "{$sTitle} ({$sLine} · ₱" . number_format($sFee, 2) . ")";
                    $totalCreatedFee += $sFee;

                    if (!$needsAdminApproval) {
                        $stNewE->execute([$newEngId]);
                        $newEngRow = $stNewE->fetch(PDO::FETCH_ASSOC);
                        if ($newEngRow) {
                            ops_ensure_billing_record($pdo, $newEngRow, (int)$me['id']);
                            $updTerms->execute([$payTerms, $newEngId]);
                        }
                        if ($initStage >= 8) {
                            ops_assign_ticket_no($pdo, $newEngId, $sLine);
                            ops_create_service_tasks($pdo, $newEngId, $newId, $sLine, $opsStaff, $opsQa, $opsDue, (int)$me['id']);
                        }
                    }
                    ops_log($pdo, $me, 'Create Engagement', ($needsAdminApproval ? '[Pending Admin Approval] ' : '') . "Auto-created engagement {$refNo}: '{$sTitle}' ({$sLine}, {$sFreq}, PHP " . number_format($sFee, 2) . ") from Client Portfolio.", $newId, $newEngId);
                }

                if (!empty($createdRefs)) {
                    if ($retainer <= 0 && $totalCreatedFee > 0) {
                        $pdo->prepare('UPDATE ops_clients SET retainer_amount = ? WHERE id = ?')->execute([$totalCreatedFee, $newId]);
                    }
                    if ($needsAdminApproval) {
                        $pdo->prepare("UPDATE ops_clients SET status = 'Pending Approval' WHERE id = ?")->execute([$newId]);
                        // Update Marketing inquiry_status to Pending Admin Approval
                        try {
                            $mktFile = dirname(__DIR__) . '/shared/marketing_module_store.json';
                            $stM = $pdo->prepare("SELECT payload FROM kmc_state_store WHERE store_key = 'marketing_module_v2' LIMIT 1");
                            $stM->execute();
                            $rawDb = $stM->fetchColumn();
                            $ms = is_string($rawDb) && $rawDb !== '' ? json_decode($rawDb, true) : (is_file($mktFile) ? json_decode((string)@file_get_contents($mktFile), true) : null);
                            if (is_array($ms) && !empty($ms['clients'])) {
                                foreach ($ms['clients'] as &$mc) {
                                    if (strcasecmp(trim((string)($mc['id'] ?? '')), $code) === 0 || strcasecmp(trim((string)($mc['company_name'] ?? '')), $name) === 0) {
                                        $mc['inquiry_status'] = 'Pending Admin Approval';
                                        break;
                                    }
                                }
                                unset($mc);
                                $jOut = json_encode($ms, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                                if (is_string($jOut)) {
                                    @file_put_contents($mktFile, $jOut, LOCK_EX);
                                    $pdo->prepare("INSERT INTO kmc_state_store (store_key, payload) VALUES ('marketing_module_v2', ?) ON DUPLICATE KEY UPDATE payload = VALUES(payload)")->execute([$jOut]);
                                }
                            }
                        } catch (Throwable $e) {}

                        $metaJson = json_encode([
                            'client_id'      => $newId,
                            'client_code'    => $code,
                            'client_name'    => $name,
                            'target_stage'   => $initStage,
                            'route_mode'     => $routeMode,
                            'payment_terms'  => $payTerms,
                            'engagement_ids' => $createdEngIds,
                        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                        $targetLabel = $initStage >= 8 ? 'Operations Onboarding + Billing & Collection' : 'Billing & SOA Queue + Collection';
                        $detailsText = "Client: {$name} ({$code})\nTarget Activation: {$targetLabel}\nPayment Terms: {$payTerms}\nServices: " . implode('; ', $serviceNames) . "\n<!--META:{$metaJson}-->";
                        $pdo->prepare("
                            INSERT INTO ops_approvals (engagement_id, client_id, approval_type, department, title, details, amount, status, requested_by, requested_by_name)
                            VALUES (?, ?, 'Client Activation — Marketing, Billing & Collection', 'Executive', ?, ?, ?, 'Pending', ?, ?)
                        ")->execute([
                            $createdEngIds[0] ?? null,
                            $newId,
                            "Approve New Client Activation: {$name} (" . count($createdRefs) . " service" . (count($createdRefs) === 1 ? '' : 's') . ")",
                            $detailsText,
                            $totalCreatedFee,
                            (int)$me['id'],
                            (string)$me['full_name'],
                        ]);
                        $approverIds = ops_get_approver_ids($pdo);
                        if (!empty($approverIds)) {
                            ops_notify($pdo, $approverIds, "Admin Approval Needed: {$name}", "{$me['full_name']} added '{$name}' with " . count($createdRefs) . " service(s) totaling ₱" . number_format($totalCreatedFee, 2) . " for {$targetLabel}.", 'view-approvals');
                        }
                        $linkedSummary = ['Client Portfolio (Pending Admin Approval)', 'Marketing (Pending Approval)', 'Admin Approvals Queue (Marketing, Billing & Collection)'];
                    } else {
                        $linkedSummary[] = 'KMC Billing Queue (' . count($createdRefs) . ' service' . (count($createdRefs) === 1 ? '' : 's') . ')';
                        if ($initStage >= 8) $linkedSummary[] = 'Operations Service Delivery';
                    }
                }
            }

            ops_log($pdo, $me, 'Create Client', "Added new client '{$name}' ({$code}) and synced across: " . implode(', ', $linkedSummary) . '.', $newId);
            $refNote = !empty($createdRefs) ? (' (Refs: ' . implode(', ', $createdRefs) . ')') : '';
            $msg = "Client '{$name}' created & synced to " . implode(', ', $linkedSummary) . $refNote . '.';
            ops_json_ok(['id' => $newId, 'refs' => $createdRefs, 'message' => $msg]);
        }
    }

    if ($action === 'import_clients_csv') {
        if (empty($_FILES['csv_file']['tmp_name']) || !is_uploaded_file($_FILES['csv_file']['tmp_name'])) {
            ops_json_err('Please upload a CSV file (save Excel as .csv UTF-8).');
        }
        $importMode = trim((string)($_POST['import_mode'] ?? 'auto'));
        if (!in_array($importMode, ['auto', 'new_marketing', 'existing_full'], true)) $importMode = 'auto';

        $fh = fopen($_FILES['csv_file']['tmp_name'], 'r');
        if (!$fh) ops_json_err('Unable to read uploaded CSV file.');
        $header = fgetcsv($fh);
        if (!is_array($header) || empty($header)) {
            fclose($fh);
            ops_json_err('CSV file appears empty.');
        }
        $normHeader = array_map(fn($h) => strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '', (string)$h))), $header);
        $colIdx = array_flip($normHeader);
        $getCol = function (array $row, array $aliases) use ($colIdx): string {
            foreach ($aliases as $al) {
                if (isset($colIdx[$al]) && isset($row[$colIdx[$al]])) {
                    return trim((string)$row[$colIdx[$al]]);
                }
            }
            return '';
        };

        // Load Marketing store & Master PF catalog once for batch sync + service fee auto-lookup
        $mktFile = dirname(__DIR__) . '/shared/marketing_module_store.json';
        $mktStore = null;
        try {
            $stM = $pdo->prepare("SELECT payload FROM kmc_state_store WHERE store_key = 'marketing_module_v2' LIMIT 1");
            $stM->execute();
            $rawDb = $stM->fetchColumn();
            if (is_string($rawDb) && $rawDb !== '') {
                $dec = json_decode($rawDb, true);
                if (is_array($dec) && isset($dec['clients']) && is_array($dec['clients'])) $mktStore = $dec;
            }
        } catch (Throwable $e) {}
        if (!$mktStore && is_file($mktFile)) {
            $dec = json_decode((string)@file_get_contents($mktFile), true);
            if (is_array($dec) && isset($dec['clients']) && is_array($dec['clients'])) $mktStore = $dec;
        }
        $pfLookup = [];
        if (is_array($mktStore) && !empty($mktStore['master_pf'])) {
            foreach ($mktStore['master_pf'] as $pf) {
                $nm = strtolower(trim((string)($pf['service_name'] ?? '')));
                $cd = strtolower(trim((string)($pf['code'] ?? '')));
                if ($nm !== '') $pfLookup[$nm] = $pf;
                if ($cd !== '') $pfLookup[$cd] = $pf;
            }
        }

        // Map HRIS staff emails -> user_id for optional Assigned Staff Email column
        $staffEmailMap = [];
        foreach ($pdo->query('SELECT id, LOWER(TRIM(email)) AS em FROM users WHERE is_active = 1')->fetchAll(PDO::FETCH_ASSOC) as $uRow) {
            if (!empty($uRow['em'])) $staffEmailMap[(string)$uRow['em']] = (int)$uRow['id'];
        }

        // Load existing names, codes, TINs for duplicate detection
        $exNames = []; $exCodes = []; $exTins = [];
        foreach ($pdo->query('SELECT client_code, name, tin FROM ops_clients')->fetchAll(PDO::FETCH_ASSOC) as $ex) {
            $exNames[strtolower(trim((string)$ex['name']))] = true;
            $exCodes[strtolower(trim((string)$ex['client_code']))] = true;
            $tClean = preg_replace('/[^0-9]/', '', (string)($ex['tin'] ?? ''));
            if ($tClean !== '') $exTins[$tClean] = true;
        }
        $seq = (int)$pdo->query('SELECT COUNT(*) FROM ops_clients')->fetchColumn() + 1;

        $imported = 0; $newCount = 0; $existingCount = 0; $engCreated = 0; $skipped = 0; $dups = []; $mktDirty = false;
        $ins = $pdo->prepare("
            INSERT INTO ops_clients
            (client_code, name, trade_name, tin, rdo_code, business_type, vat_status, sec_dti_no, contact_person, contact_email, contact_phone, address, google_drive_url, client_gc_link, billing_terms, retainer_amount, assigned_tl_user_id, status, date_acquired, notes, created_by)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $insEng = $pdo->prepare("
            INSERT INTO ops_engagements
            (ref_no, client_id, title, service_line, engagement_type, is_recurring, billing_frequency, billing_day_of_month, due_day_of_month, next_billing_date, recurring_status, stage_no, priority_tag, contract_fee, dp_required_pct, assigned_user_id, period_label, scope_notes, created_by)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Active', ?, 'NORMAL', ?, ?, ?, ?, ?, ?)
        ");
        $stNewE = $pdo->prepare('SELECT * FROM ops_engagements WHERE id = ? LIMIT 1');
        $updTerms = $pdo->prepare('UPDATE ops_billing_ledger SET payment_terms = ? WHERE engagement_id = ?');

        while (($row = fgetcsv($fh)) !== false) {
            $name = $getCol($row, ['registered business name', 'company name', 'client name', 'name']);
            if ($name === '') continue;
            $tin = $getCol($row, ['tin', 'tax id']);
            $tinClean = preg_replace('/[^0-9]/', '', $tin);
            $code = $getCol($row, ['client id', 'client code', 'client_code']);

            if (isset($exNames[strtolower($name)]) || ($tinClean !== '' && isset($exTins[$tinClean])) || ($code !== '' && isset($exCodes[strtolower($code)]))) {
                $skipped++;
                if (count($dups) < 8) $dups[] = $name;
                continue;
            }
            if ($code === '') {
                do {
                    $code = sprintf('KMC-CL-%04d', $seq++);
                } while (isset($exCodes[strtolower($code)]));
            }

            $trade    = $getCol($row, ['trade name', 'trade_name']);
            $rdo      = $getCol($row, ['rdo', 'rdo code', 'rdo_code']);
            $bType    = $getCol($row, ['business classification', 'business type', 'classification', 'business_type']) ?: 'Domestic Corporation';
            $vat      = $getCol($row, ['vat registered status', 'vat status', 'vat_status', 'vat']) ?: 'VAT';
            $sec      = $getCol($row, ['sec / dti', 'sec_dti_no', 'sec', 'dti']);
            $cp       = $getCol($row, ['primary contact', 'contact person', 'contact_person']);
            $ce       = $getCol($row, ['email', 'contact email', 'contact_email']);
            $cph      = $getCol($row, ['mobile', 'phone', 'contact phone', 'contact_phone']);
            $addr     = $getCol($row, ['business address', 'address']);
            $terms    = $getCol($row, ['payment terms', 'billing terms', 'billing_terms']) ?: 'Monthly Retainer';
            $driveUrl = $getCol($row, ['google drive url', 'google_drive_url', 'drive url']);
            $gcLink   = $getCol($row, ['client gc link', 'client_gc_link', 'gc link']);
            $notesCol = $getCol($row, ['notes', 'special instructions', 'remarks']);
            $dateA    = $getCol($row, ['date acquired', 'date_acquired']);
            $dateA    = ($dateA !== '' && strtotime($dateA)) ? date('Y-m-d', strtotime($dateA)) : date('Y-m-d');
            $staffEm  = strtolower($getCol($row, ['assigned staff email', 'assigned_staff_email', 'staff email', 'tl email']));
            $staffId  = ($staffEm !== '' && isset($staffEmailMap[$staffEm])) ? $staffEmailMap[$staffEm] : null;

            $rawClientType = strtolower($getCol($row, ['client type', 'client_type', 'type', 'import mode']));
            $rawSvcTitles  = $getCol($row, ['service titles (pipe-separated)', 'service titles', 'service title', 'engagement title', 'services']);
            $rawSvcLine    = $getCol($row, ['service line', 'service_line']);
            $rawFreq       = $getCol($row, ['billing frequency', 'billing_frequency', 'frequency']);
            $rawFees       = $getCol($row, ['contract fees (pipe-separated)', 'contract fees', 'retainer', 'retainer_amount', 'fee', 'contract fee']);
            $rawStage      = (int)preg_replace('/[^0-9]/', '', $getCol($row, ['target stage', 'stage', 'stage_no']));
            $billDay       = max(1, min(28, (int)($getCol($row, ['billing day', 'billing_day']) ?: 20)));
            $dueDay        = max(1, min(28, (int)($getCol($row, ['due day', 'due_day']) ?: 5)));

            // Intelligent classification: New (Marketing & Portfolio only) vs Existing (Full Sync)
            $isExisting = false;
            if ($importMode === 'existing_full') {
                $isExisting = true;
            } elseif ($importMode === 'new_marketing') {
                $isExisting = false;
            } else {
                if (strpos($rawClientType, 'exist') !== false || strpos($rawClientType, 'active') !== false || strpos($rawClientType, 'retainer') !== false) {
                    $isExisting = true;
                } elseif (strpos($rawClientType, 'new') !== false || strpos($rawClientType, 'prospect') !== false || strpos($rawClientType, 'lead') !== false || strpos($rawClientType, 'marketing') !== false) {
                    $isExisting = false;
                } else {
                    $isExisting = ($rawSvcTitles !== '' || $rawSvcLine !== '' || $rawStage >= 6);
                }
            }

            $feeParts = array_values(array_filter(array_map('trim', explode('|', $rawFees)), fn($x) => $x !== ''));
            $firstFee = !empty($feeParts) ? max(0, round((float)preg_replace('/[^0-9.]/', '', $feeParts[0]), 2)) : 0.0;
            $clientStatus = $isExisting ? 'Active' : 'Onboarding';

            $ins->execute([$code, $name, $trade, $tin, $rdo, $bType, $vat, $sec, $cp, $ce, $cph, $addr, $driveUrl, $gcLink, $terms, $firstFee, $staffId, $clientStatus, $dateA, $notesCol, (int)$me['id']]);
            $newCid = (int)$pdo->lastInsertId();

            // Sync to HRIS enterprise_clients
            try {
                $pdo->prepare('INSERT INTO enterprise_clients (client_code, name, module, tier, status, notes) VALUES (?, ?, ?, ?, ?, ?)')
                    ->execute([$code, $name, $rawSvcLine ?: 'Full Accounting', 'Enterprise', $isExisting ? 'Healthy' : 'Review', $notesCol]);
            } catch (Throwable $e) {}

            // Sync to Marketing store batch
            if (is_array($mktStore)) {
                $inMkt = false;
                foreach ($mktStore['clients'] as $mc) {
                    if (strcasecmp(trim((string)($mc['company_name'] ?? '')), $name) === 0 || strcasecmp(trim((string)($mc['id'] ?? '')), $code) === 0) {
                        $inMkt = true; break;
                    }
                }
                if (!$inMkt) {
                    array_unshift($mktStore['clients'], [
                        'id'                  => $code,
                        'company_name'        => $name,
                        'trade_name'          => $trade,
                        'tin'                 => $tin ?: '000-000-000-000',
                        'rdo'                 => $rdo,
                        'business_type'       => $bType,
                        'vat_status'          => $vat,
                        'source'              => $isExisting ? 'CSV Import (Existing Client)' : 'CSV Import (New Inquiry)',
                        'contract_type'       => 'Monthly Retainers Contract',
                        'assigned_specialist' => (string)($me['full_name'] ?? 'Operations'),
                        'contact_person'      => $cp ?: $name,
                        'email'               => $ce,
                        'phone'               => $cph,
                        'address'             => $addr,
                        'cor_file'            => '',
                        'other_docs'          => '',
                        'inquiry_status'      => $isExisting ? 'Qualified' : 'New',
                        'encoded_by'          => (string)($me['full_name'] ?? 'Operations'),
                        'created_at'          => date('Y-m-d'),
                    ]);
                    $mktDirty = true;
                }
            }

            if ($isExisting) {
                $existingCount++;
                $svcTitles = array_values(array_filter(array_map('trim', explode('|', $rawSvcTitles)), fn($x) => $x !== ''));
                if (empty($svcTitles)) {
                    $svcTitles = [($rawSvcLine ?: 'Monthly') . ' Retainer / Service Engagement'];
                }
                $targetStage = ($rawStage >= 6 && $rawStage <= 12) ? $rawStage : 8;
                $rowTotalFee = 0.0;
                foreach ($svcTitles as $idx => $sTitle) {
                    $pfMatch = $pfLookup[strtolower($sTitle)] ?? null;
                    $sLine = in_array($rawSvcLine, OPS_SERVICE_LINES, true) ? $rawSvcLine : 'Monthly';
                    $sFreq = in_array($rawFreq, OPS_BILLING_FREQUENCIES, true) ? $rawFreq : 'Monthly';
                    $sFee  = isset($feeParts[$idx]) ? max(0, round((float)preg_replace('/[^0-9.]/', '', $feeParts[$idx]), 2)) : 0.0;

                    if (is_array($pfMatch)) {
                        $catL = strtolower((string)($pfMatch['category'] ?? ''));
                        $subL = strtolower((string)($pfMatch['sub_type'] ?? ''));
                        if ($rawSvcLine === '') {
                            if (strpos($catL, 'audit') !== false) $sLine = 'Audit';
                            elseif (strpos($subL, 'sec') !== false) $sLine = 'SEC';
                            elseif (stripos($sTitle, 'LOA') !== false) $sLine = 'BIR LOA';
                            elseif (strpos($catL, 'tax') !== false) $sLine = 'Tax Department';
                            else $sLine = 'Monthly';
                        }
                        if ($sFee <= 0 && !empty($pfMatch['standard_pf'])) {
                            $sFee = round((float)$pfMatch['standard_pf'], 2);
                        }
                        if ($rawFreq === '') {
                            $pfF = (string)($pfMatch['billing_frequency'] ?? '');
                            if (stripos($pfF, 'month') !== false) $sFreq = 'Monthly';
                            elseif (stripos($pfF, 'quarter') !== false) $sFreq = 'Quarterly';
                            elseif (stripos($pfF, 'semi') !== false) $sFreq = 'Semi-Annual';
                            elseif (stripos($pfF, 'annual') !== false || stripos($pfF, 'year') !== false) $sFreq = 'Annual';
                            else $sFreq = 'One-Time';
                        }
                    }

                    $isRec = ($sFreq !== 'One-Time') ? 1 : 0;
                    $sType = $isRec ? 'Monthly Retainer' : 'Special Project';
                    $dpPct = $sType === 'Special Project' ? 50.00 : 0.00;
                    $refNo = 'KMC-OPS-' . date('Y') . '-' . str_pad((string)random_int(100, 9999), 4, '0', STR_PAD_LEFT);
                    $nextBillDate = null;
                    if ($isRec) {
                        $dayPad = str_pad((string)$billDay, 2, '0', STR_PAD_LEFT);
                        $cand = date('Y-m') . '-' . $dayPad;
                        $nextBillDate = (strtotime($cand) < strtotime(date('Y-m-d'))) ? date('Y-m', strtotime('+1 month')) . '-' . $dayPad : $cand;
                    }

                    $insEng->execute([$refNo, $newCid, $sTitle, $sLine, $sType, $isRec, $sFreq, $billDay, $dueDay, $nextBillDate, $targetStage, $sFee, $dpPct, $staffId, date('F Y'), $notesCol, (int)$me['id']]);
                    $newEngId = (int)$pdo->lastInsertId();
                    $engCreated++;
                    $rowTotalFee += $sFee;

                    $stNewE->execute([$newEngId]);
                    $newEngRow = $stNewE->fetch(PDO::FETCH_ASSOC);
                    if ($newEngRow) {
                        ops_ensure_billing_record($pdo, $newEngRow, (int)$me['id']);
                        $updTerms->execute([$terms, $newEngId]);
                    }
                    if ($targetStage >= 8) {
                        ops_assign_ticket_no($pdo, $newEngId, $sLine);
                        ops_create_service_tasks($pdo, $newEngId, $newCid, $sLine, $staffId, null, null, (int)$me['id']);
                    }
                }
                if ($rowTotalFee > 0 && $firstFee <= 0) {
                    $pdo->prepare('UPDATE ops_clients SET retainer_amount = ? WHERE id = ?')->execute([$rowTotalFee, $newCid]);
                }
            } else {
                $newCount++;
            }

            $exNames[strtolower($name)] = true;
            $exCodes[strtolower($code)] = true;
            if ($tinClean !== '') $exTins[$tinClean] = true;
            $imported++;
        }
        fclose($fh);

        if ($mktDirty && is_array($mktStore)) {
            $jsonOut = json_encode($mktStore, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if (is_string($jsonOut)) {
                @file_put_contents($mktFile, $jsonOut, LOCK_EX);
                try {
                    $pdo->prepare("INSERT INTO kmc_state_store (store_key, payload) VALUES ('marketing_module_v2', ?) ON DUPLICATE KEY UPDATE payload = VALUES(payload)")
                        ->execute([$jsonOut]);
                } catch (Throwable $e) {}
            }
        }

        ops_log($pdo, $me, 'Import Clients CSV', "Intelligent CSV Import: {$imported} client(s) ({$newCount} New -> Marketing/Portfolio, {$existingCount} Existing -> Full Sync with {$engCreated} service engagement(s)), skipped {$skipped} duplicate(s).");
        $msg = "Imported {$imported} client(s) ({$newCount} New -> Marketing & Portfolio only, {$existingCount} Existing -> Full Sync with {$engCreated} service engagement(s))." . ($skipped > 0 ? " Skipped {$skipped} duplicate(s): " . implode(', ', $dups) : '');
        ops_json_ok(['imported' => $imported, 'new_clients' => $newCount, 'existing_clients' => $existingCount, 'engagements_created' => $engCreated, 'skipped' => $skipped, 'message' => $msg]);
    }

    if ($action === 'delete_client') {
        if (!$me['is_exec']) ops_json_err('Only Owner / Manager can delete a client record.', 403);
        $id = (int)($_POST['id'] ?? 0);
        if ($id <= 0) ops_json_err('Invalid client ID.');
        $st = $pdo->prepare('SELECT name FROM ops_clients WHERE id = ?');
        $st->execute([$id]);
        $cName = (string)($st->fetchColumn() ?: ('#' . $id));
        $pdo->prepare('DELETE FROM ops_clients WHERE id = ?')->execute([$id]);
        ops_log($pdo, $me, 'Delete Client', "Removed client '{$cName}' from portfolio.", null);
        ops_json_ok(['message' => "Client '{$cName}' removed."]);
    }

    // 2. ENGAGEMENTS & 12-STEP WORKFLOW
    if ($action === 'save_engagement') {
        $id = (int)($_POST['id'] ?? 0);
        $clientId = (int)($_POST['client_id'] ?? 0);
        $title = trim((string)($_POST['title'] ?? ''));
        $serviceLine = in_array($_POST['service_line'] ?? '', OPS_SERVICE_LINES, true) ? (string)$_POST['service_line'] : 'Monthly';
        $engType = trim((string)($_POST['engagement_type'] ?? 'Monthly Retainer'));
        $isRecurring = !empty($_POST['is_recurring']) ? 1 : (($serviceLine === 'Monthly' && $engType === 'Monthly Retainer') ? 1 : 0);
        $stageNo = max(1, min(12, (int)($_POST['stage_no'] ?? 1)));
        $priority = in_array($_POST['priority_tag'] ?? '', OPS_PRIORITY_TAGS, true) ? (string)$_POST['priority_tag'] : 'NORMAL';
        $fee = max(0, round((float)($_POST['contract_fee'] ?? 0), 2));
        $dpPct = $engType === 'Special Project' ? 50.00 : 0.00;
        $assignedId = (int)($_POST['assigned_user_id'] ?? 0) ?: null;
        $qaId = (int)($_POST['qa_reviewer_user_id'] ?? 0) ?: null;
        $dueDate = trim((string)($_POST['due_date'] ?? '')) ?: null;
        $period = trim((string)($_POST['period_label'] ?? date('F Y')));
        $scope = trim((string)($_POST['scope_notes'] ?? ''));

        if ($clientId <= 0 || $title === '') {
            ops_json_err('Client and Engagement Title are required.');
        }

        if ($id > 0) {
            $oldEngSt = $pdo->prepare('SELECT service_line, assigned_user_id FROM ops_engagements WHERE id = ? LIMIT 1');
            $oldEngSt->execute([$id]);
            $oldEngRow = $oldEngSt->fetch(PDO::FETCH_ASSOC) ?: [];

            $upd = $pdo->prepare("
                UPDATE ops_engagements
                SET client_id=?, title=?, service_line=?, engagement_type=?, is_recurring=?, stage_no=?, priority_tag=?,
                    contract_fee=?, dp_required_pct=?, assigned_user_id=?, qa_reviewer_user_id=?,
                    due_date=?, period_label=?, scope_notes=?
                WHERE id=?
            ");
            $upd->execute([$clientId, $title, $serviceLine, $engType, $isRecurring, $stageNo, $priority, $fee, $dpPct, $assignedId, $qaId, $dueDate, $period, $scope, $id]);
            ops_log($pdo, $me, 'Update Engagement', "Updated engagement '{$title}' ({$serviceLine}, Stage {$stageNo}, Tag: {$priority}).", $clientId, $id);
            if ($assignedId && $assignedId !== (int)$me['id']) {
                ops_notify($pdo, [$assignedId], 'Engagement Assigned / Updated: ' . $title, "{$me['full_name']} assigned/updated '{$title}' ({$serviceLine} · {$priority}).", 'view-dept-' . strtolower(explode(' ', $serviceLine)[0]));
            }
            // If transferred to another service delivery department, notify all members of the receiving team!
            if (!empty($oldEngRow['service_line']) && (string)$oldEngRow['service_line'] !== $serviceLine) {
                $deptUsers = $pdo->query("SELECT user_id, departments_json FROM ops_user_permissions")->fetchAll(PDO::FETCH_ASSOC);
                $targetIds = [];
                foreach ($deptUsers as $du) {
                    $dList = json_decode((string)$du['departments_json'], true);
                    if (is_array($dList) && in_array($serviceLine, $dList, true)) {
                        $targetIds[] = (int)$du['user_id'];
                    }
                }
                if (!empty($targetIds)) {
                    ops_notify($pdo, $targetIds, "🔀 Transferred to {$serviceLine}: {$title}", "{$me['full_name']} transferred '{$title}' from {$oldEngRow['service_line']} to {$serviceLine}.", 'view-dept-' . strtolower(explode(' ', $serviceLine)[0]));
                }
            }
            ops_json_ok(['id' => $id, 'message' => 'Engagement updated successfully.']);
        } else {
            // Engaged engagements automatically proceed to Billing & SOA
            if ($stageNo === 5) {
                $stageNo = 6;
            }
            $refNo = 'KMC-OPS-' . date('Y') . '-' . str_pad((string)random_int(100, 9999), 4, '0', STR_PAD_LEFT);
            $ins = $pdo->prepare("
                INSERT INTO ops_engagements
                (ref_no, client_id, title, service_line, engagement_type, is_recurring, stage_no, priority_tag, contract_fee, dp_required_pct, assigned_user_id, qa_reviewer_user_id, due_date, period_label, scope_notes, created_by)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $ins->execute([$refNo, $clientId, $title, $serviceLine, $engType, $isRecurring, $stageNo, $priority, $fee, $dpPct, $assignedId, $qaId, $dueDate, $period, $scope, (int)$me['id']]);
            $newId = (int)$pdo->lastInsertId();

            if ($stageNo >= 6) {
                $stE = $pdo->prepare('SELECT * FROM ops_engagements WHERE id = ?');
                $stE->execute([$newId]);
                $newEng = $stE->fetch(PDO::FETCH_ASSOC);
                if ($newEng) ops_ensure_billing_record($pdo, $newEng, (int)$me['id']);
            }
            if ($stageNo >= 8) {
                ops_create_service_tasks($pdo, $newId, $clientId, $serviceLine, $assignedId, $qaId, $dueDate, (int)$me['id']);
            }

            ops_log($pdo, $me, 'Create Engagement', "Created engagement {$refNo}: '{$title}' ({$serviceLine}, {$engType}, PHP " . number_format($fee, 2) . ").", $clientId, $newId);
            if ($assignedId) {
                ops_notify($pdo, [$assignedId], 'New Engagement Assigned: ' . $refNo, "{$me['full_name']} assigned '{$title}' ({$serviceLine}) to you.", 'view-dashboard');
            }
            ops_json_ok(['id' => $newId, 'ref_no' => $refNo, 'message' => "Engagement {$refNo} created" . ($stageNo === 6 ? ' and routed to Billing & SOA.' : '.')]);
        }
    }

    if ($action === 'advance_stage') {
        $id = (int)($_POST['id'] ?? 0);
        $targetStage = max(1, min(12, (int)($_POST['stage_no'] ?? 0)));
        if ($id <= 0) ops_json_err('Invalid engagement ID.');

        $st = $pdo->prepare('SELECT * FROM ops_engagements WHERE id = ? LIMIT 1');
        $st->execute([$id]);
        $eng = $st->fetch(PDO::FETCH_ASSOC);
        if (!$eng) ops_json_err('Engagement not found.', 404);

        // Automatic handoff: moving from Marketing to Engaged (5) proceeds directly to Billing & SOA (6)
        $autoBilled = false;
        if ($targetStage === 5) {
            $targetStage = 6;
            $autoBilled = true;
        }

        // KEY CONTROL #2: Special Projects require 50% DP Paid before Client Onboarding unless Owner/Manager waived it
        if ($targetStage >= 8 && $eng['engagement_type'] === 'Special Project') {
            $dpReq = round((float)$eng['contract_fee'] * ((float)$eng['dp_required_pct'] / 100), 2);
            $dpPaid = (float)$eng['dp_paid_amount'];
            if ($dpReq > 0 && $dpPaid < $dpReq && empty($eng['dp_waived'])) {
                ops_json_err(
                    sprintf('Down Payment Control: Special Project requires 50%% Down Payment (PHP %s; Paid: PHP %s) before Client Onboarding. Confirm payment in Billing & Collection or request a Down Payment Waiver in Approval Center.', number_format($dpReq, 2), number_format($dpPaid, 2)),
                    422
                );
            }
        }

        // Strict Department Access Check: Non-Admin/Exec users can only advance engagements in their assigned service line
        if (empty($me['is_exec']) && empty($me['can_approve']) && !ops_user_has_dept($me, (string)$eng['service_line'])) {
            ops_json_err("Access Restricted: You only have access to your assigned Service Delivery department, not {$eng['service_line']}.", 403);
        }

        // KEY CONTROL: Mandatory Person Assignment before moving to the next Service Delivery step
        $nextAssignedId = (int)($_POST['assigned_user_id'] ?? 0);
        if ($nextAssignedId > 0) {
            $pdo->prepare('UPDATE ops_engagements SET assigned_user_id = ? WHERE id = ?')->execute([$nextAssignedId, $id]);
            $eng['assigned_user_id'] = $nextAssignedId;
            if ($nextAssignedId !== (int)$me['id']) {
                ops_notify($pdo, [$nextAssignedId], "👤 Assigned for Next Step: {$eng['ref_no']}", "{$me['full_name']} assigned '{$eng['title']}' ({$eng['service_line']}) to you for Stage {$targetStage}.", 'view-dept-' . strtolower(explode(' ', (string)$eng['service_line'])[0]));
            }
        }
        if ($targetStage >= 8 && $targetStage <= 11) {
            if (empty($eng['assigned_user_id']) || empty($eng['qa_reviewer_user_id'])) {
                ops_json_err('Assignment Required: Please assign BOTH an Assigned Specialist and a QA Reviewer / Team Leader first before moving to the next Service Delivery step.', 422);
            }
            if ((int)$eng['stage_no'] >= 8 && $targetStage > (int)$eng['stage_no']) {
                if ($targetStage === 10 && (int)$eng['qa_reviewer_user_id'] === (int)$eng['assigned_user_id']) {
                    ops_json_err('Quality Review Handoff Required: QA Reviewer / Team Leader must be a different person from the Assigned Specialist.', 422);
                } elseif ($targetStage !== 10 && $nextAssignedId <= 0) {
                    ops_json_err('Step Handoff Required: Open Ticket 360° and assign this ticket to the next responsible person before moving to the next step.', 422);
                }
            }
        }

        $pdo->prepare('UPDATE ops_engagements SET stage_no = ? WHERE id = ?')->execute([$targetStage, $id]);

        // Auto-create Billing & SOA record when entering Billing & SOA
        if ($targetStage === 6) {
            $eng['stage_no'] = 6;
            ops_ensure_billing_record($pdo, $eng, (int)$me['id']);
            ops_notify($pdo, ops_get_approver_ids($pdo), 'Engaged Client Ready for Billing: ' . $eng['ref_no'], "{$me['full_name']} endorsed '{$eng['title']}' ({$eng['service_line']}) to Billing & SOA.", 'view-billing');
        }

        // Auto-create department deliverables when entering Client Onboarding
        if ($targetStage === 8) {
            ops_create_service_tasks($pdo, $id, (int)$eng['client_id'], (string)$eng['service_line'], $eng['assigned_user_id'] ? (int)$eng['assigned_user_id'] : null, $eng['qa_reviewer_user_id'] ? (int)$eng['qa_reviewer_user_id'] : null, $eng['due_date'] ?: null, (int)$me['id']);
        }

        // Auto-create Quality Review Approval when entering Quality Review
        if ($targetStage === 10) {
            $pdo->prepare("
                INSERT INTO ops_approvals (engagement_id, client_id, approval_type, department, title, details, amount, status, requested_by, requested_by_name)
                VALUES (?, ?, 'Quality Review Sign-Off', ?, ?, ?, ?, 'Pending', ?, ?)
            ")->execute([
                $id, $eng['client_id'], $eng['service_line'],
                'Quality Review Sign-Off — ' . $eng['title'],
                'Submitted for Team Leader accuracy, compliance & supporting document verification prior to Client Delivery & Regulatory Filing.',
                $eng['contract_fee'], (int)$me['id'], (string)$me['full_name'],
            ]);
            $notifyIds = ops_get_approver_ids($pdo);
            if (!empty($eng['qa_reviewer_user_id'])) $notifyIds[] = (int)$eng['qa_reviewer_user_id'];
            ops_notify($pdo, $notifyIds, 'Quality Review Requested: ' . $eng['ref_no'], "{$me['full_name']} submitted '{$eng['title']}' for Quality Review.", 'view-approvals');
        }

        $oldLbl = OPS_STAGES[(int)$eng['stage_no']]['label'] ?? 'Previous Stage';
        $newLbl = OPS_STAGES[$targetStage]['label'] ?? 'Updated Stage';
        ops_log($pdo, $me, 'Workflow Update', "Moved {$eng['ref_no']} from '{$oldLbl}' to '{$newLbl}'.", (int)$eng['client_id'], $id);
        ops_json_ok([
            'stage_no'    => $targetStage,
            'stage_label' => $newLbl,
            'message'     => $autoBilled
                ? "Marked Engaged and automatically forwarded to Billing & SOA!"
                : "Advanced to {$newLbl}.",
        ]);
    }

    if ($action === 'update_engagement_tag') {
        $id = (int)($_POST['id'] ?? 0);
        $tag = in_array($_POST['priority_tag'] ?? '', OPS_PRIORITY_TAGS, true) ? (string)$_POST['priority_tag'] : 'NORMAL';
        if ($id <= 0) ops_json_err('Invalid engagement ID.');
        $st = $pdo->prepare('SELECT client_id, ref_no, title FROM ops_engagements WHERE id = ?');
        $st->execute([$id]);
        $e = $st->fetch(PDO::FETCH_ASSOC);
        if (!$e) ops_json_err('Engagement not found.', 404);
        $pdo->prepare('UPDATE ops_engagements SET priority_tag = ? WHERE id = ?')->execute([$tag, $id]);
        ops_log($pdo, $me, 'Tag Priority', "Tagged {$e['ref_no']} ({$e['title']}) as {$tag}.", (int)$e['client_id'], $id);
        ops_json_ok(['message' => "Tagged as {$tag}."]);
    }

    // 3. BILLING, SOA, COLLECTION & AUTOMATIC SERVICE DELIVERY ROUTING
    if ($action === 'issue_soa') {
        $billId = (int)($_POST['billing_id'] ?? 0);
        $terms  = trim((string)($_POST['payment_terms'] ?? '50% DP / 50% Upon Delivery'));
        $due    = trim((string)($_POST['due_date'] ?? '')) ?: date('Y-m-d', strtotime('+7 days'));
        $fee    = round((float)($_POST['total_fee'] ?? 0), 2);
        if ($billId <= 0) ops_json_err('Invalid Billing ID.');

        $st = $pdo->prepare('SELECT * FROM ops_billing_ledger WHERE id = ? LIMIT 1');
        $st->execute([$billId]);
        $b = $st->fetch(PDO::FETCH_ASSOC);
        if (!$b) ops_json_err('Billing record not found.', 404);

        $newFee = $fee > 0 ? $fee : (float)$b['total_fee'];
        $newDp  = round($newFee * 0.5, 2);
        $newStatus = ((float)$b['amount_paid'] <= 0 && empty($b['owner_approved_by'])) ? 'SOA Issued' : (string)$b['payment_status'];

        $pdo->prepare('UPDATE ops_billing_ledger SET total_fee = ?, dp_required = ?, payment_terms = ?, due_date = ?, payment_status = ? WHERE id = ?')
            ->execute([$newFee, $newDp, $terms, $due, $newStatus, $billId]);
        $pdo->prepare('UPDATE ops_engagements SET contract_fee = ?, billing_status = ? WHERE id = ?')
            ->execute([$newFee, $newStatus, (int)$b['engagement_id']]);

        ops_log($pdo, $me, 'SOA Issued', "Issued/Updated {$b['soa_no']} (Fee: PHP " . number_format($newFee, 2) . ", Terms: {$terms}, Due: {$due}).", (int)$b['client_id'], (int)$b['engagement_id']);
        ops_json_ok(['message' => "{$b['soa_no']} updated & ready to print/send to client."]);
    }

    if ($action === 'request_owner_clearance') {
        $billId = (int)($_POST['billing_id'] ?? 0);
        $note   = trim((string)($_POST['special_case_note'] ?? ''));
        if ($billId <= 0 || $note === '') ops_json_err('Please provide a clear reason / client payment commitment note for Owner approval.');

        $st = $pdo->prepare('SELECT b.*, c.name AS client_name, e.ref_no, e.title FROM ops_billing_ledger b JOIN ops_clients c ON c.id = b.client_id JOIN ops_engagements e ON e.id = b.engagement_id WHERE b.id = ? LIMIT 1');
        $st->execute([$billId]);
        $b = $st->fetch(PDO::FETCH_ASSOC);
        if (!$b) ops_json_err('Billing record not found.', 404);

        $pdo->prepare('UPDATE ops_billing_ledger SET special_case_note = ?, payment_status = ? WHERE id = ?')
            ->execute([$note, 'For Owner Approval', $billId]);
        $pdo->prepare('UPDATE ops_engagements SET billing_status = ? WHERE id = ?')
            ->execute(['For Owner Approval', (int)$b['engagement_id']]);

        $pdo->prepare("
            INSERT INTO ops_approvals (engagement_id, client_id, approval_type, department, title, details, amount, status, requested_by, requested_by_name)
            VALUES (?, ?, 'Special Case — Proceed Without Payment', 'Billing', ?, ?, ?, 'Pending', ?, ?)
        ")->execute([
            (int)$b['engagement_id'],
            (int)$b['client_id'],
            "Owner Clearance (Kenneth / Monica) — {$b['client_name']} ({$b['soa_no']})",
            "Service: {$b['title']} ({$b['service_line']}). Special Case Note: {$note}",
            (float)$b['total_fee'],
            (int)$me['id'],
            (string)$me['full_name'],
        ]);

        // Notify Owners / Admins
        $ownerRows = $pdo->query("SELECT id FROM users WHERE is_active = 1 AND role = 'admin'")->fetchAll(PDO::FETCH_COLUMN);
        ops_notify($pdo, array_map('intval', $ownerRows ?: []), "Owner Approval Needed: {$b['client_name']}", "{$me['full_name']} requested Special Case clearance on {$b['soa_no']} to proceed without payment. Note: {$note}", 'view-approvals');
        ops_log($pdo, $me, 'Special Case Requested', "Requested Owner / Admin clearance on {$b['soa_no']} to proceed without payment. Note: {$note}", (int)$b['client_id'], (int)$b['engagement_id']);
        ops_json_ok(['message' => 'Special Case clearance sent to Owners / Administrators in Approval Center!']);
    }

    if ($action === 'record_payment') {
        ops_require_collection_access($pdo, $me, true);
        $billId = (int)($_POST['billing_id'] ?? 0);
        $amt = round((float)($_POST['amount_paid'] ?? 0), 2);
        $orRef = trim((string)($_POST['or_reference'] ?? ''));
        $payMode = trim((string)($_POST['payment_mode'] ?? 'Bank Transfer'));
        if ($billId <= 0 || $amt <= 0) ops_json_err('Valid Billing ID and payment amount are required.');

        $st = $pdo->prepare('SELECT b.*, e.engagement_type, e.dp_waived FROM ops_billing_ledger b JOIN ops_engagements e ON e.id = b.engagement_id WHERE b.id = ? LIMIT 1');
        $st->execute([$billId]);
        $b = $st->fetch(PDO::FETCH_ASSOC);
        if (!$b) ops_json_err('Billing record not found.', 404);

        $newPaid = round((float)$b['amount_paid'] + $amt, 2);
        $total = (float)$b['total_fee'];
        $dpReq = (float)$b['dp_required'] > 0 ? (float)$b['dp_required'] : round($total * 0.5, 2);
        $pStatus = 'Partial';
        if ($newPaid >= $total && $total > 0) $pStatus = 'Fully Paid';
        elseif ($dpReq > 0 && $newPaid >= $dpReq) $pStatus = '50% DP Paid';

        $pdo->prepare("UPDATE ops_billing_ledger SET amount_paid = ?, payment_status = ?, or_reference = ?, payment_mode = ?, paid_at = NOW() WHERE id = ?")
            ->execute([$newPaid, $pStatus, $orRef !== '' ? $orRef : (string)$b['or_reference'], $payMode, $billId]);
        $pdo->prepare("UPDATE ops_engagements SET dp_paid_amount = ?, billing_status = ?, stage_no = GREATEST(stage_no, 7) WHERE id = ?")
            ->execute([$newPaid, $pStatus, (int)$b['engagement_id']]);

        ops_log($pdo, $me, 'Payment Confirmed', "Recorded {$payMode} payment PHP " . number_format($amt, 2) . " (OR: {$orRef}) on {$b['soa_no']}. Status: {$pStatus}.", (int)$b['client_id'], (int)$b['engagement_id']);

        // AUTOMATIC SERVICE DELIVERY DISPATCH + CLIENT-TAILORED TASK CREATION once 50% DP or 100% Paid!
        $clearedForOps = ($pStatus === 'Fully Paid')
            || ($pStatus === '50% DP Paid')
            || !empty($b['dp_waived']);

        if ($clearedForOps && empty($b['routed_to_ops'])) {
            $svc = (string)($b['service_line'] ?: 'Monthly');
            $tCount = ops_dispatch_to_service_delivery($pdo, (int)$b['engagement_id'], $svc, $me);
            ops_json_ok([
                'message' => "Payment confirmed ({$pStatus})! Automatically cleared & dispatched to {$svc}" . ($tCount > 0 ? " with {$tCount} tailored deliverables created." : '.'),
            ]);
        }

        ops_json_ok(['message' => "Payment of PHP " . number_format($amt, 2) . " confirmed ({$pStatus})."]);
    }

    if ($action === 'route_after_billing') {
        $billId = (int)($_POST['billing_id'] ?? 0);
        $serviceLine = in_array($_POST['service_line'] ?? '', OPS_SERVICE_LINES, true) ? (string)$_POST['service_line'] : 'Monthly';
        $assigneeId = (int)($_POST['assigned_user_id'] ?? 0) ?: null;
        $qaId = (int)($_POST['qa_reviewer_user_id'] ?? 0) ?: null;
        if ($billId <= 0) ops_json_err('Invalid Billing ID.');

        $st = $pdo->prepare('SELECT b.*, e.engagement_type, e.contract_fee, e.dp_required_pct, e.dp_waived, e.ref_no, e.title FROM ops_billing_ledger b JOIN ops_engagements e ON e.id = b.engagement_id WHERE b.id = ? LIMIT 1');
        $st->execute([$billId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) ops_json_err('Billing record not found.', 404);

        // Enforce 50% DP Control before routing Special Project to Client Onboarding
        $dpReq = (float)$row['dp_required'];
        if ($row['engagement_type'] === 'Special Project' && $dpReq > 0 && (float)$row['amount_paid'] < $dpReq && empty($row['dp_waived'])) {
            ops_json_err('Down Payment Control: Cannot dispatch Special Project before 50% Down Payment is confirmed (or Owner/Manager approves a Down Payment Waiver).', 422);
        }

        $tCount = ops_dispatch_to_service_delivery($pdo, (int)$row['engagement_id'], $serviceLine, $me, $assigneeId, $qaId);
        ops_json_ok(['message' => "Dispatched to {$serviceLine} under Client Onboarding" . ($tCount > 0 ? " with {$tCount} deliverables created!" : '!')]);
    }

    // 4. TASKS / DELIVERABLES
    if ($action === 'save_task') {
        $engId = (int)($_POST['engagement_id'] ?? 0);
        $title = trim((string)($_POST['title'] ?? ''));
        $dept = trim((string)($_POST['department'] ?? 'Monthly'));
        $tag = in_array($_POST['priority_tag'] ?? '', OPS_PRIORITY_TAGS, true) ? (string)$_POST['priority_tag'] : 'NORMAL';
        $assignee = (int)($_POST['assigned_user_id'] ?? 0) ?: null;
        $due = trim((string)($_POST['due_date'] ?? '')) ?: null;
        if ($engId <= 0 || $title === '') ops_json_err('Engagement and Task Title are required.');

        $st = $pdo->prepare('SELECT client_id, ref_no FROM ops_engagements WHERE id = ?');
        $st->execute([$engId]);
        $e = $st->fetch(PDO::FETCH_ASSOC);
        if (!$e) ops_json_err('Engagement not found.', 404);

        $pdo->prepare('INSERT INTO ops_tasks (engagement_id, client_id, title, department, priority_tag, status, assigned_user_id, due_date, created_by) VALUES (?, ?, ?, ?, ?, "Pending", ?, ?, ?)')
            ->execute([$engId, (int)$e['client_id'], $title, $dept, $tag, $assignee, $due, (int)$me['id']]);
        ops_log($pdo, $me, 'Add Task', "Added task '{$title}' ({$tag}) to {$e['ref_no']}.", (int)$e['client_id'], $engId);
        if ($assignee && $assignee !== (int)$me['id']) {
            ops_notify($pdo, [$assignee], 'New Task Assigned (' . $tag . ')', "{$me['full_name']} assigned '{$title}' on {$e['ref_no']}.", 'view-dashboard');
        }
        ops_json_ok(['message' => 'Task added to engagement checklist.']);
    }

    if ($action === 'toggle_task') {
        $tid = (int)($_POST['task_id'] ?? $_POST['id'] ?? 0);
        if ($tid <= 0) ops_json_err('Invalid task ID.');
        $st = $pdo->prepare('SELECT * FROM ops_tasks WHERE id = ?');
        $st->execute([$tid]);
        $t = $st->fetch(PDO::FETCH_ASSOC);
        if (!$t) ops_json_err('Task not found.', 404);
        $newStatus = $t['status'] === 'Completed' ? 'In Progress' : 'Completed';
        $pdo->prepare('UPDATE ops_tasks SET status = ?, completed_by = ?, completed_at = ? WHERE id = ?')
            ->execute([$newStatus, $newStatus === 'Completed' ? (int)$me['id'] : null, $newStatus === 'Completed' ? date('Y-m-d H:i:s') : null, $tid]);
        ops_log($pdo, $me, 'Task ' . $newStatus, "Marked task '{$t['title']}' as {$newStatus}.", (int)$t['client_id'], (int)$t['engagement_id']);
        ops_json_ok(['status' => $newStatus, 'message' => "Task marked as {$newStatus}."]);
    }

    if ($action === 'handoff_task') {
        $tid = (int)($_POST['task_id'] ?? 0);
        $status = in_array($_POST['status'] ?? '', ['Pending', 'In Progress', 'For Review', 'Completed'], true) ? (string)$_POST['status'] : 'In Progress';
        $nextUserId = (int)($_POST['assigned_user_id'] ?? 0) ?: null;
        $priority = in_array($_POST['priority_tag'] ?? '', OPS_PRIORITY_TAGS, true) ? (string)$_POST['priority_tag'] : null;
        $remarks = trim((string)($_POST['remarks'] ?? ''));

        if ($tid <= 0) ops_json_err('Invalid task ID.');
        $st = $pdo->prepare('SELECT t.*, e.ref_no, e.title AS eng_title, e.service_line, e.qa_reviewer_user_id FROM ops_tasks t JOIN ops_engagements e ON e.id = t.engagement_id WHERE t.id = ? LIMIT 1');
        $st->execute([$tid]);
        $t = $st->fetch(PDO::FETCH_ASSOC);
        if (!$t) ops_json_err('Task not found.', 404);

        $finalAssignee = $nextUserId ?: ($t['assigned_user_id'] ? (int)$t['assigned_user_id'] : null);
        $finalPriority = $priority ?: (string)$t['priority_tag'];
        $finalRemarks = $remarks !== '' ? $remarks : (string)($t['remarks'] ?? '');

        $pdo->prepare("
            UPDATE ops_tasks
            SET status = ?,
                assigned_user_id = ?,
                priority_tag = ?,
                remarks = ?,
                completed_by = ?,
                completed_at = ?
            WHERE id = ?
        ")->execute([
            $status,
            $finalAssignee,
            $finalPriority,
            $finalRemarks !== '' ? $finalRemarks : null,
            $status === 'Completed' ? (int)$me['id'] : null,
            $status === 'Completed' ? date('Y-m-d H:i:s') : null,
            $tid,
        ]);

        // Resolve assignee name for audit trail
        $assigneeLabel = 'Unassigned';
        if ($finalAssignee) {
            $stU = $pdo->prepare('SELECT COALESCE(e.full_name, u.email) FROM users u LEFT JOIN employees e ON e.user_id = u.id WHERE u.id = ? LIMIT 1');
            $stU->execute([$finalAssignee]);
            $assigneeLabel = (string)($stU->fetchColumn() ?: ('User #' . $finalAssignee));
        }

        $deptTab = $t['department'] === 'Audit' ? 'view-audit' : ($t['department'] === 'Tax Department' ? 'view-tax' : 'view-monthly');
        if ($finalAssignee && $finalAssignee !== (int)$me['id'] && $status !== 'Completed') {
            ops_notify(
                $pdo,
                [$finalAssignee],
                "Task Passed ({$status}): " . $t['ref_no'],
                "{$me['full_name']} passed '{$t['title']}' to you ({$status} · {$finalPriority})." . ($remarks !== '' ? " Note: {$remarks}" : ''),
                $deptTab
            );
        }

        // If task is Completed, check if ALL tasks on this engagement are now 100% completed!
        $allDoneMsg = '';
        if ($status === 'Completed') {
            $stRem = $pdo->prepare("SELECT COUNT(*) FROM ops_tasks WHERE engagement_id = ? AND status <> 'Completed'");
            $stRem->execute([(int)$t['engagement_id']]);
            if ((int)$stRem->fetchColumn() === 0) {
                $allDoneMsg = ' All deliverables for ' . $t['ref_no'] . ' are now 100% completed!';
                if (!empty($t['qa_reviewer_user_id'])) {
                    ops_notify($pdo, [(int)$t['qa_reviewer_user_id']], 'All Deliverables Completed: ' . $t['ref_no'], "All tasks on '{$t['eng_title']}' are 100% completed and ready for final delivery/archiving.", $deptTab);
                }
            }
        }

        ops_log(
            $pdo,
            $me,
            'Task Handoff',
            "Updated '{$t['title']}' ({$t['ref_no']}) -> Status: {$status}, Owner: {$assigneeLabel}, Tag: {$finalPriority}." . ($remarks !== '' ? " Notes: {$remarks}" : ''),
            (int)$t['client_id'],
            (int)$t['engagement_id']
        );

        ops_json_ok([
            'status'  => $status,
            'message' => "Task updated to {$status} (Owner: {$assigneeLabel}).{$allDoneMsg}",
        ]);
    }

    // 5. ONE APPROVAL CENTER
    if ($action === 'create_approval') {
        $engId = (int)($_POST['engagement_id'] ?? 0) ?: null;
        $clientId = (int)($_POST['client_id'] ?? 0) ?: null;
        $aType = trim((string)($_POST['approval_type'] ?? 'General Approval'));
        $dept = trim((string)($_POST['department'] ?? 'Executive'));
        $title = trim((string)($_POST['title'] ?? ''));
        $details = trim((string)($_POST['details'] ?? ''));
        $amount = max(0, round((float)($_POST['amount'] ?? 0), 2));
        if ($title === '') ops_json_err('Approval title is required.');

        if ($engId && !$clientId) {
            $st = $pdo->prepare('SELECT client_id FROM ops_engagements WHERE id = ?');
            $st->execute([$engId]);
            $clientId = (int)$st->fetchColumn() ?: null;
        }

        $pdo->prepare("
            INSERT INTO ops_approvals (engagement_id, client_id, approval_type, department, title, details, amount, status, requested_by, requested_by_name)
            VALUES (?, ?, ?, ?, ?, ?, ?, 'Pending', ?, ?)
        ")->execute([$engId, $clientId, $aType, $dept, $title, $details, $amount, (int)$me['id'], (string)$me['full_name']]);

        ops_notify($pdo, ops_get_approver_ids($pdo), 'Approval Needed: ' . $aType, "{$me['full_name']} submitted '{$title}' for approval.", 'view-approvals');
        ops_log($pdo, $me, 'Submit Approval', "Submitted {$aType}: '{$title}'.", $clientId, $engId);
        ops_json_ok(['message' => 'Approval request submitted to Approval Center.']);
    }

    if ($action === 'decide_approval') {
        if (!$me['can_approve'] && !$me['is_exec']) {
            ops_json_err('You do not have approval authority. Ask an Owner/Manager to update your permissions in User Management.', 403);
        }
        $aid = (int)($_POST['approval_id'] ?? 0);
        $decision = in_array($_POST['decision'] ?? '', ['Approved', 'Revision Requested', 'Rejected'], true) ? (string)$_POST['decision'] : '';
        $remarks = trim((string)($_POST['remarks'] ?? ''));
        if ($aid <= 0 || $decision === '') ops_json_err('Valid Approval ID and decision are required.');

        $st = $pdo->prepare('SELECT * FROM ops_approvals WHERE id = ? LIMIT 1');
        $st->execute([$aid]);
        $app = $st->fetch(PDO::FETCH_ASSOC);
        if (!$app) ops_json_err('Approval request not found.', 404);

        $isOwnerApprovalType = in_array($app['approval_type'], ['50% DP Waiver', 'Special Case — Proceed Without Payment'], true);
        if ($isOwnerApprovalType && $decision === 'Approved' && !ops_is_owner($me)) {
            ops_json_err('Owner Control: Only Managing Partners (Kenneth Castillo or Monica Castillo) can approve proceeding without payment.', 403);
        }

        $pdo->prepare('UPDATE ops_approvals SET status=?, decided_by=?, decided_by_name=?, decision_remarks=?, decided_at=NOW() WHERE id=?')
            ->execute([$decision, (int)$me['id'], (string)$me['full_name'], $remarks, $aid]);

        // Automatic workflow side-effects on approval!
        if ($app['approval_type'] === 'Client Activation — Marketing, Billing & Collection') {
            $meta = [];
            if (preg_match('/<!--META:(\{.*?\})-->/s', (string)($app['details'] ?? ''), $mm)) {
                $decMeta = json_decode($mm[1], true);
                if (is_array($decMeta)) $meta = $decMeta;
            }
            $cid = (int)($meta['client_id'] ?? $app['client_id'] ?? 0);
            $engIds = array_values(array_filter(array_map('intval', (array)($meta['engagement_ids'] ?? []))));
            if (empty($engIds) && !empty($app['engagement_id'])) $engIds = [(int)$app['engagement_id']];
            $targetStage = ((int)($meta['target_stage'] ?? 6) >= 8) ? 8 : 6;
            $payTerms = trim((string)($meta['payment_terms'] ?? '')) ?: '50% DP / 50% Upon Delivery';
            $cCode = (string)($meta['client_code'] ?? '');
            $cName = (string)($meta['client_name'] ?? '');

            if ($decision === 'Approved') {
                if ($cid > 0) {
                    $pdo->prepare("UPDATE ops_clients SET status = 'Active' WHERE id = ?")->execute([$cid]);
                }
                try {
                    if ($cCode !== '' || $cName !== '') {
                        $pdo->prepare("UPDATE enterprise_clients SET status = 'Healthy' WHERE client_code = ? OR LOWER(TRIM(name)) = LOWER(TRIM(?))")->execute([$cCode, $cName]);
                    }
                } catch (Throwable $e) {}
                // Flip Marketing inquiry_status -> Qualified
                try {
                    $mktFile = dirname(__DIR__) . '/shared/marketing_module_store.json';
                    $stM = $pdo->prepare("SELECT payload FROM kmc_state_store WHERE store_key = 'marketing_module_v2' LIMIT 1");
                    $stM->execute();
                    $rawDb = $stM->fetchColumn();
                    $ms = is_string($rawDb) && $rawDb !== '' ? json_decode($rawDb, true) : (is_file($mktFile) ? json_decode((string)@file_get_contents($mktFile), true) : null);
                    if (is_array($ms) && !empty($ms['clients'])) {
                        foreach ($ms['clients'] as &$mc) {
                            if (($cCode !== '' && strcasecmp(trim((string)($mc['id'] ?? '')), $cCode) === 0) || ($cName !== '' && strcasecmp(trim((string)($mc['company_name'] ?? '')), $cName) === 0)) {
                                $mc['inquiry_status'] = 'Qualified';
                                break;
                            }
                        }
                        unset($mc);
                        $jOut = json_encode($ms, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                        if (is_string($jOut)) {
                            @file_put_contents($mktFile, $jOut, LOCK_EX);
                            $pdo->prepare("INSERT INTO kmc_state_store (store_key, payload) VALUES ('marketing_module_v2', ?) ON DUPLICATE KEY UPDATE payload = VALUES(payload)")->execute([$jOut]);
                        }
                    }
                } catch (Throwable $e) {}

                // Activate every engagement -> route to Billing Queue (+ Ops tasks if Stage 8)
                $stE = $pdo->prepare('SELECT * FROM ops_engagements WHERE id = ? LIMIT 1');
                $updTerms = $pdo->prepare('UPDATE ops_billing_ledger SET payment_terms = ? WHERE engagement_id = ?');
                foreach ($engIds as $eid) {
                    $pdo->prepare("UPDATE ops_engagements SET status = 'Active', stage_no = ? WHERE id = ?")->execute([$targetStage, $eid]);
                    $stE->execute([$eid]);
                    $engRow = $stE->fetch(PDO::FETCH_ASSOC);
                    if ($engRow) {
                        ops_ensure_billing_record($pdo, $engRow, (int)$me['id']);
                        $updTerms->execute([$payTerms, $eid]);
                        if ($targetStage >= 8) {
                            ops_assign_ticket_no($pdo, $eid, (string)$engRow['service_line']);
                            ops_create_service_tasks(
                                $pdo, $eid, (int)$engRow['client_id'], (string)$engRow['service_line'],
                                !empty($engRow['assigned_user_id']) ? (int)$engRow['assigned_user_id'] : null,
                                !empty($engRow['qa_reviewer_user_id']) ? (int)$engRow['qa_reviewer_user_id'] : null,
                                $engRow['due_date'] ?: null,
                                (int)$me['id']
                            );
                        }
                    }
                }
            } elseif ($decision === 'Rejected') {
                if ($cid > 0) {
                    $pdo->prepare("UPDATE ops_clients SET status = 'Rejected' WHERE id = ?")->execute([$cid]);
                }
                foreach ($engIds as $eid) {
                    $pdo->prepare("UPDATE ops_engagements SET status = 'Rejected' WHERE id = ?")->execute([$eid]);
                }
                try {
                    $mktFile = dirname(__DIR__) . '/shared/marketing_module_store.json';
                    $stM = $pdo->prepare("SELECT payload FROM kmc_state_store WHERE store_key = 'marketing_module_v2' LIMIT 1");
                    $stM->execute();
                    $rawDb = $stM->fetchColumn();
                    $ms = is_string($rawDb) && $rawDb !== '' ? json_decode($rawDb, true) : (is_file($mktFile) ? json_decode((string)@file_get_contents($mktFile), true) : null);
                    if (is_array($ms) && !empty($ms['clients'])) {
                        foreach ($ms['clients'] as &$mc) {
                            if (($cCode !== '' && strcasecmp(trim((string)($mc['id'] ?? '')), $cCode) === 0) || ($cName !== '' && strcasecmp(trim((string)($mc['company_name'] ?? '')), $cName) === 0)) {
                                $mc['inquiry_status'] = 'Rejected';
                                break;
                            }
                        }
                        unset($mc);
                        $jOut = json_encode($ms, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                        if (is_string($jOut)) {
                            @file_put_contents($mktFile, $jOut, LOCK_EX);
                            $pdo->prepare("INSERT INTO kmc_state_store (store_key, payload) VALUES ('marketing_module_v2', ?) ON DUPLICATE KEY UPDATE payload = VALUES(payload)")->execute([$jOut]);
                        }
                    }
                } catch (Throwable $e) {}
            }
        } elseif ($decision === 'Approved' && !empty($app['engagement_id'])) {
            $eid = (int)$app['engagement_id'];
            if ($isOwnerApprovalType) {
                $pdo->prepare("UPDATE ops_engagements SET dp_waived = 1, dp_waived_by = ?, billing_status = 'Owner Approved — Proceed' WHERE id = ?")
                    ->execute([(string)$me['full_name'], $eid]);
                $pdo->prepare("UPDATE ops_billing_ledger SET owner_approved_by = ?, payment_status = 'Owner Approved — Proceed' WHERE engagement_id = ?")
                    ->execute([(string)$me['full_name'], $eid]);
                $stSvc = $pdo->prepare('SELECT service_line FROM ops_engagements WHERE id = ?');
                $stSvc->execute([$eid]);
                $svc = (string)($stSvc->fetchColumn() ?: 'Monthly');
                ops_dispatch_to_service_delivery($pdo, $eid, $svc, $me);
            } elseif ($app['approval_type'] === 'Quality Review Sign-Off') {
                $pdo->prepare('UPDATE ops_engagements SET stage_no = GREATEST(stage_no, 11) WHERE id = ?')->execute([$eid]);
            }
        }

        ops_notify($pdo, [(int)$app['requested_by']], "Approval {$decision}: " . $app['approval_type'], "{$me['full_name']} marked '{$app['title']}' as {$decision}." . ($remarks ? " Remarks: {$remarks}" : ''), 'view-approvals');
        ops_log($pdo, $me, "Approval {$decision}", "{$decision} '{$app['title']}' ({$app['approval_type']})." . ($remarks ? " Remarks: {$remarks}" : ''), $app['client_id'] ? (int)$app['client_id'] : null, $app['engagement_id'] ? (int)$app['engagement_id'] : null);
        ops_json_ok(['message' => "Approval #{$aid} marked as {$decision}."]);
    }

    // 6. ONE CLIENT DOCUMENTS & PERMANENT VAULT
    if ($action === 'upload_document') {
        $clientId = (int)($_POST['client_id'] ?? 0);
        $engId = (int)($_POST['engagement_id'] ?? 0) ?: null;
        $serviceLine = in_array($_POST['service_line'] ?? '', OPS_SERVICE_LINES, true) ? (string)$_POST['service_line'] : 'Monthly';
        $category = trim((string)($_POST['category'] ?? 'Permanent File Archive'));
        $title = trim((string)($_POST['title'] ?? ''));
        $extUrl = trim((string)($_POST['external_url'] ?? ''));
        $taxPeriod = trim((string)($_POST['tax_period'] ?? date('Y')));
        $notes = trim((string)($_POST['notes'] ?? ''));

        if ($clientId <= 0 || $title === '') ops_json_err('Client and Document Title are required.');

        $savedRelPath = null;
        $fileSize = 0;
        if (!empty($_FILES['doc_file']) && ($_FILES['doc_file']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
            $tmp = $_FILES['doc_file']['tmp_name'];
            $orig = basename((string)$_FILES['doc_file']['name']);
            $ext = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
            $allowed = ['pdf', 'xlsx', 'xls', 'csv', 'doc', 'docx', 'png', 'jpg', 'jpeg', 'webp', 'zip', 'txt'];
            if (!in_array($ext, $allowed, true)) {
                ops_json_err('Unsupported file type. Allowed: PDF, Excel, Word, CSV, Images, ZIP.');
            }
            $fileSize = (int)$_FILES['doc_file']['size'];
            if ($fileSize > 15 * 1024 * 1024) {
                ops_json_err('File exceeds 15MB limit.');
            }
            $upDir = __DIR__ . '/uploads';
            if (!is_dir($upDir)) @mkdir($upDir, 0755, true);
            $safeName = 'doc_' . $clientId . '_' . date('Ymd_His') . '_' . bin2hex(random_bytes(3)) . '.' . $ext;
            if (!move_uploaded_file($tmp, $upDir . '/' . $safeName)) {
                ops_json_err('Failed to save uploaded file.');
            }
            $savedRelPath = 'uploads/' . $safeName;
        }

        if (!$savedRelPath && $extUrl === '') {
            ops_json_err('Please attach a file OR provide a Google Drive / cloud document link.');
        }

        $pdo->prepare("
            INSERT INTO ops_documents (client_id, engagement_id, service_line, category, title, file_path, external_url, file_size, tax_period, notes, uploaded_by, uploaded_by_name)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ")->execute([$clientId, $engId, $serviceLine, $category, $title, $savedRelPath, $extUrl ?: null, $fileSize, $taxPeriod, $notes, (int)$me['id'], (string)$me['full_name']]);

        ops_log($pdo, $me, 'Upload Document', "Saved '{$title}' ({$category}, {$taxPeriod}) to Client Documents vault.", $clientId, $engId);
        ops_json_ok(['message' => "Document '{$title}' archived in Document Archiving."]);
    }

    if ($action === 'delete_document') {
        $docId = (int)($_POST['doc_id'] ?? 0);
        if ($docId <= 0) ops_json_err('Invalid document ID.');
        $st = $pdo->prepare('SELECT * FROM ops_documents WHERE id = ?');
        $st->execute([$docId]);
        $d = $st->fetch(PDO::FETCH_ASSOC);
        if (!$d) ops_json_err('Document not found.', 404);
        if (!$me['is_exec'] && (int)$d['uploaded_by'] !== (int)$me['id']) {
            ops_json_err('Only Owner/Manager or the uploader can delete this document.', 403);
        }
        if (!empty($d['file_path']) && is_file(__DIR__ . '/' . $d['file_path'])) {
            @unlink(__DIR__ . '/' . $d['file_path']);
        }
        $pdo->prepare('DELETE FROM ops_documents WHERE id = ?')->execute([$docId]);
        ops_log($pdo, $me, 'Delete Document', "Deleted document '{$d['title']}'.", (int)$d['client_id'], $d['engagement_id'] ? (int)$d['engagement_id'] : null);
        ops_json_ok(['message' => 'Document removed.']);
    }

    // 7. USER MANAGEMENT (HRIS-Synced Department Access Control)
    if ($action === 'save_user_permissions') {
        if (!$me['can_manage_users'] && !$me['is_exec']) {
            ops_json_err('Only Owner / Manager can update User Management permissions.', 403);
        }
        $targetUid = (int)($_POST['user_id'] ?? 0);
        $opsRole = trim((string)($_POST['ops_role'] ?? 'Associate / Specialist'));
        $depts = $_POST['departments'] ?? [];
        if (!is_array($depts)) $depts = [];
        $depts = array_values(array_intersect($depts, OPS_DEPARTMENTS));
        if (empty($depts)) $depts = ['Monthly'];
        $canApprove = !empty($_POST['can_approve']) ? 1 : 0;
        $canManage  = !empty($_POST['can_manage_users']) ? 1 : 0;
        $canWaive   = !empty($_POST['can_waive_dp']) ? 1 : 0;
        if ($targetUid <= 0) ops_json_err('Invalid user ID.');

        $pdo->prepare("
            INSERT INTO ops_user_permissions (user_id, ops_role, departments_json, can_approve, can_manage_users, can_waive_dp, updated_by)
            VALUES (?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                ops_role = VALUES(ops_role),
                departments_json = VALUES(departments_json),
                can_approve = VALUES(can_approve),
                can_manage_users = VALUES(can_manage_users),
                can_waive_dp = VALUES(can_waive_dp),
                updated_by = VALUES(updated_by)
        ")->execute([$targetUid, $opsRole, json_encode($depts), $canApprove, $canManage, $canWaive, (int)$me['id']]);

        ops_log($pdo, $me, 'Update User Access', "Updated KMC Operations access for HRIS User #{$targetUid}: Role={$opsRole}, Depts=" . implode(', ', $depts) . ".");
        ops_json_ok(['message' => 'User department access updated and synced!']);
    }

    // 8. NOTIFICATIONS (HRIS-Unified Bell Controls)
    if ($action === 'mark_notif_read') {
        $ids = $_POST['ids'] ?? [];
        if (!is_array($ids)) $ids = [(int)$ids];
        $ids = array_values(array_filter(array_map('intval', $ids), fn($x) => $x > 0));
        if (!empty($ids)) {
            $ph = implode(',', array_fill(0, count($ids), '?'));
            $st = $pdo->prepare("UPDATE ops_notifications SET is_read = 1 WHERE user_id = ? AND id IN ($ph)");
            $st->execute(array_merge([(int)$me['id']], $ids));
        }
        ops_json_ok(['message' => 'Marked selected notifications as read.']);
    }

    if ($action === 'mark_all_notifs_read') {
        $pdo->prepare('UPDATE ops_notifications SET is_read = 1 WHERE user_id = ?')->execute([(int)$me['id']]);
        ops_json_ok(['message' => 'All notifications marked as read.']);
    }

    ops_json_err('Unknown action: ' . $action, 400);
} catch (Throwable $e) {
    ops_json_err($e->getMessage(), 500);
}
