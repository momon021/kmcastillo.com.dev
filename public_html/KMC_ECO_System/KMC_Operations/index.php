<?php
declare(strict_types=1);

$opsHost = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
if (strpos($opsHost, 'localhost') !== false || strpos($opsHost, '127.0.0.1') !== false || strpos($opsHost, '.hostingersite.com') !== false) {
    set_exception_handler(static function (Throwable $e): void {
        http_response_code(500);
        header('Content-Type: text/html; charset=UTF-8');
        echo '<div style="font-family:system-ui,sans-serif;max-width:760px;margin:40px auto;padding:20px;border:2px solid #dc2626;border-radius:12px;background:#fef2f2;color:#7f1d1d;">';
        echo '<h2 style="margin:0 0 8px;">KMC Operations — Staging Diagnostic Error</h2>';
        echo '<p><b>Message:</b> ' . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8') . '</p>';
        echo '<p><b>File:</b> ' . htmlspecialchars($e->getFile() . ':' . $e->getLine(), ENT_QUOTES, 'UTF-8') . '</p>';
        echo '<pre style="white-space:pre-wrap;font-size:11.5px;background:#fff;padding:10px;border-radius:8px;border:1px solid #fecaca;">' . htmlspecialchars($e->getTraceAsString(), ENT_QUOTES, 'UTF-8') . '</pre>';
        echo '</div>';
    });
}

require_once __DIR__ . '/ops_engine.php';

$me   = ops_require_user();
$pdo  = ops_db();
ops_require_operations_access($pdo, $me);
$csrf = ops_csrf_token();

// Live sync with Marketing & Billing portals (idempotent & fault-tolerant)
try {
    ops_sync_external_portals($pdo, $me);
} catch (Throwable $eSync) {}

// Load live HRIS users (for assignees, QA reviewers, and User Management)
$hrisUsers = $pdo->query("
    SELECT u.id, u.email, u.role,
           COALESCE(e.full_name, u.email) AS full_name,
           COALESCE(e.department, 'Accounting Department') AS department,
           COALESCE(e.position, 'Staff') AS position,
           p.ops_role, p.departments_json, p.can_approve, p.can_manage_users, p.can_waive_dp
    FROM users u
    LEFT JOIN employees e ON e.user_id = u.id
    LEFT JOIN ops_user_permissions p ON p.user_id = u.id
    WHERE u.is_active = 1
    ORDER BY full_name ASC
")->fetchAll(PDO::FETCH_ASSOC);

foreach ($hrisUsers as &$hu) {
    if (empty($hu['ops_role'])) {
        $def = ops_infer_default_permissions($hu);
        $hu['ops_role'] = $def['ops_role'];
        $hu['ops_depts'] = $def['departments'];
        $hu['can_approve'] = $def['can_approve'];
        $hu['can_manage_users'] = $def['can_manage_users'];
        $hu['can_waive_dp'] = $def['can_waive_dp'];
    } else {
        $dArr = json_decode((string)$hu['departments_json'], true);
        $hu['ops_depts'] = is_array($dArr) ? $dArr : ['Monthly'];
    }
}
unset($hu);

// Load Master Price List (master_pf) from Marketing for searchable service picker & fee auto-population
$masterPfCatalog = [];
try {
    $mktStoreRaw = null;
    try {
        $stMp = $pdo->prepare("SELECT payload FROM kmc_state_store WHERE store_key = 'marketing_module_v2' LIMIT 1");
        $stMp->execute();
        $mktStoreRaw = $stMp->fetchColumn();
    } catch (Throwable $e) {}
    if (!is_string($mktStoreRaw) || $mktStoreRaw === '') {
        $mktFileLocal = dirname(__DIR__) . '/shared/marketing_module_store.json';
        if (is_file($mktFileLocal)) $mktStoreRaw = (string)@file_get_contents($mktFileLocal);
    }
    if (is_string($mktStoreRaw) && $mktStoreRaw !== '') {
        if (strncmp($mktStoreRaw, "\xEF\xBB\xBF", 3) === 0) $mktStoreRaw = substr($mktStoreRaw, 3);
        $mktDec = json_decode($mktStoreRaw, true);
        if (is_array($mktDec) && !empty($mktDec['master_pf']) && is_array($mktDec['master_pf'])) {
            foreach ($mktDec['master_pf'] as $pf) {
                $cat = strtolower(trim((string)($pf['category'] ?? '')));
                $sub = strtolower(trim((string)($pf['sub_type'] ?? '')));
                $nm  = trim((string)($pf['service_name'] ?? ''));
                if ($nm === '') continue;
                $svcLine = 'Monthly';
                if (strpos($cat, 'audit') !== false || strpos($sub, 'audit') !== false) $svcLine = 'Audit';
                elseif (strpos($sub, 'sec') !== false || stripos($nm, 'SEC') !== false) $svcLine = 'SEC';
                elseif (stripos($nm, 'LOA') !== false || strpos($sub, 'loa') !== false) $svcLine = 'BIR LOA';
                elseif (strpos($cat, 'tax') !== false || strpos($sub, 'tax') !== false) $svcLine = 'Tax Department';
                $rawFreq = trim((string)($pf['billing_frequency'] ?? ''));
                $freq = 'One-Time';
                if (stripos($rawFreq, 'month') !== false) $freq = 'Monthly';
                elseif (stripos($rawFreq, 'quarter') !== false) $freq = 'Quarterly';
                elseif (stripos($rawFreq, 'semi') !== false) $freq = 'Semi-Annual';
                elseif (stripos($rawFreq, 'annual') !== false || stripos($rawFreq, 'year') !== false) $freq = 'Annual';
                $isSpec = !empty($pf['is_special_project']) || $freq === 'One-Time';
                $masterPfCatalog[] = [
                    'code'            => trim((string)($pf['code'] ?? '')),
                    'name'            => $nm,
                    'service_line'    => $svcLine,
                    'engagement_type' => $isSpec ? 'Special Project' : 'Monthly Retainer',
                    'fee'             => round((float)($pf['standard_pf'] ?? 0), 2),
                    'freq'            => $freq,
                    'bill_day'        => max(1, min(28, (int)($pf['billing_day'] ?? $pf['billing_day_of_month'] ?? 20))),
                    'due_day'         => max(1, min(28, (int)($pf['due_day'] ?? $pf['due_day_of_month'] ?? 5))),
                ];
            }
        }
    }
} catch (Throwable $e) {}

// Load Clients
$clients = $pdo->query("
    SELECT c.*,
           (SELECT COUNT(*) FROM ops_engagements e WHERE e.client_id = c.id) AS eng_count,
           (SELECT COUNT(*) FROM ops_documents d WHERE d.client_id = c.id) AS doc_count,
           COALESCE(et.full_name, ut.email, 'Unassigned') AS tl_name
    FROM ops_clients c
    LEFT JOIN users ut ON ut.id = c.assigned_tl_user_id
    LEFT JOIN employees et ON et.user_id = ut.id
    ORDER BY c.name ASC
")->fetchAll(PDO::FETCH_ASSOC);

// Load Engagements
$engagements = $pdo->query("
    SELECT e.*, c.name AS client_name, c.client_code,
           COALESCE(ea.full_name, ua.email, 'Unassigned') AS assignee_name,
           COALESCE(eq.full_name, uq.email, 'Unassigned') AS qa_name
    FROM ops_engagements e
    JOIN ops_clients c ON c.id = e.client_id
    LEFT JOIN users ua ON ua.id = e.assigned_user_id
    LEFT JOIN employees ea ON ea.user_id = ua.id
    LEFT JOIN users uq ON uq.id = e.qa_reviewer_user_id
    LEFT JOIN employees eq ON eq.user_id = uq.id
    ORDER BY FIELD(e.priority_tag, 'URGENT', 'TO PASS', 'NORMAL', 'PARK'), e.due_date ASC, e.id DESC
")->fetchAll(PDO::FETCH_ASSOC);

// Load comment counts & latest HRIS note per engagement
$commentStats = [];
try {
    foreach ($pdo->query('SELECT engagement_id, user_name, comment, created_at FROM ops_engagement_comments ORDER BY id DESC')->fetchAll(PDO::FETCH_ASSOC) as $cm) {
        $eid = (int)$cm['engagement_id'];
        if (!isset($commentStats[$eid])) {
            $commentStats[$eid] = ['cnt' => 0, 'latest_by' => (string)$cm['user_name'], 'latest_text' => (string)$cm['comment']];
        }
        $commentStats[$eid]['cnt']++;
    }
} catch (Throwable $e) {}
foreach ($engagements as &$egItem) {
    $cs = $commentStats[(int)$egItem['id']] ?? ['cnt' => 0, 'latest_by' => '', 'latest_text' => ''];
    $egItem['comment_count'] = $cs['cnt'];
    $egItem['latest_comment_by'] = $cs['latest_by'];
    $egItem['latest_comment_text'] = $cs['latest_text'];
}
unset($egItem);

// Load Tasks
$tasks = $pdo->query("
    SELECT t.*, e.ref_no, e.title AS eng_title, c.name AS client_name,
           COALESCE(ea.full_name, ua.email, 'Unassigned') AS assignee_name
    FROM ops_tasks t
    JOIN ops_engagements e ON e.id = t.engagement_id
    JOIN ops_clients c ON c.id = t.client_id
    LEFT JOIN users ua ON ua.id = t.assigned_user_id
    LEFT JOIN employees ea ON ea.user_id = ua.id
    ORDER BY FIELD(t.status, 'In Progress', 'Pending', 'Completed'), FIELD(t.priority_tag, 'URGENT', 'TO PASS', 'NORMAL', 'PARK'), t.due_date ASC
")->fetchAll(PDO::FETCH_ASSOC);

// Strictly scope engagements & tasks to user's permitted Service Delivery departments for non-Admins
if (empty($me['is_exec'])) {
    $engagements = array_values(array_filter($engagements, fn($eg) => ops_user_has_dept($me, (string)($eg['service_line'] ?? ''))));
    $tasks = array_values(array_filter($tasks, fn($tk) => ops_user_has_dept($me, (string)($tk['department'] ?? '')) || (int)($tk['assigned_user_id'] ?? 0) === (int)$me['id']));
}

// Load Billing Ledger
$billingRows = $pdo->query("
    SELECT b.*, c.name AS client_name, e.ref_no, e.engagement_type, e.stage_no, e.dp_waived
    FROM ops_billing_ledger b
    JOIN ops_clients c ON c.id = b.client_id
    JOIN ops_engagements e ON e.id = b.engagement_id
    ORDER BY b.created_at DESC
")->fetchAll(PDO::FETCH_ASSOC);

// Load Approvals
$approvals = $pdo->query("
    SELECT a.*, c.name AS client_name, e.ref_no
    FROM ops_approvals a
    LEFT JOIN ops_clients c ON c.id = a.client_id
    LEFT JOIN ops_engagements e ON e.id = a.engagement_id
    ORDER BY FIELD(a.status, 'Pending', 'Revision Requested', 'Approved', 'Rejected'), a.created_at DESC
")->fetchAll(PDO::FETCH_ASSOC);
$pendingApprovalsCount = count(array_filter($approvals, fn($a) => $a['status'] === 'Pending'));

// Load Consolidated Client Documents from ALL Portals (Operations Vault, Marketing, Billing & SOA)
$documents = ops_get_consolidated_documents($pdo);

// Load Audit Log
$auditLogs = $pdo->query("
    SELECT a.*, c.name AS client_name
    FROM ops_audit_log a
    LEFT JOIN ops_clients c ON c.id = a.client_id
    ORDER BY a.id DESC LIMIT 120
")->fetchAll(PDO::FETCH_ASSOC);

// Load Notifications for current HRIS user
$stN = $pdo->prepare('SELECT * FROM ops_notifications WHERE user_id = ? ORDER BY created_at DESC LIMIT 30');
$stN->execute([(int)$me['id']]);
$myNotifs = $stN->fetchAll(PDO::FETCH_ASSOC);
$unreadNotifCnt = count(array_filter($myNotifs, fn($n) => empty($n['is_read'])));

// Stage counts & KPIs
$stageCounts = array_fill(1, 12, 0);
$urgentCount = 0;
$totalContractValue = 0.0;
$totalCollected = 0.0;
$totalBilled = 0.0;
$deptCounts = ['Audit' => 0, 'Tax Department' => 0, 'Monthly' => 0];
$deptStageBreakdown = [
    'Audit'          => ['onboard' => 0, 'exec' => 0, 'qa' => 0, 'delivery' => 0],
    'Tax Department' => ['onboard' => 0, 'exec' => 0, 'qa' => 0, 'delivery' => 0],
    'Monthly'        => ['onboard' => 0, 'exec' => 0, 'qa' => 0, 'delivery' => 0],
];
$clearedDeliveryCnt = 0;
$preparingDeliveryCnt = 0;
$dueSoonCnt = 0;
$todayTs = strtotime(date('Y-m-d'));
$next7Ts = strtotime('+7 days', $todayTs);
foreach ($engagements as $eg) {
    $sn = (int)$eg['stage_no'];
    $sl = (string)$eg['service_line'];
    if (isset($stageCounts[$sn])) $stageCounts[$sn]++;
    if ($eg['priority_tag'] === 'URGENT' && $sn < 12) $urgentCount++;
    $totalContractValue += (float)$eg['contract_fee'];
    if ($sn >= 6 && $sn < 12) {
        if ($sn >= 8 || !empty($eg['dp_waived'])) $clearedDeliveryCnt++;
        else $preparingDeliveryCnt++;
    }
    if (!empty($eg['due_date']) && $sn < 12) {
        $dTs = strtotime((string)$eg['due_date']);
        if ($dTs !== false && $dTs >= $todayTs && $dTs <= $next7Ts) $dueSoonCnt++;
    }
    if (isset($deptCounts[$sl])) {
        $deptCounts[$sl]++;
        if ($sn === 8) $deptStageBreakdown[$sl]['onboard']++;
        elseif ($sn === 9) $deptStageBreakdown[$sl]['exec']++;
        elseif ($sn === 10) $deptStageBreakdown[$sl]['qa']++;
        elseif ($sn >= 11) $deptStageBreakdown[$sl]['delivery']++;
    }
}
$unroutedBillingCnt = 0;
foreach ($billingRows as $br) {
    $totalBilled += (float)$br['total_fee'];
    $totalCollected += (float)$br['amount_paid'];
    if (empty($br['routed_to_ops'])) $unroutedBillingCnt++;
}
$totalReceivable = max(0, $totalBilled - $totalCollected);

// Per-Department & Per-Resource (HRIS Employee) Accomplishment Monitoring
$deptAcc = [];
foreach (['Audit', 'Tax Department', 'Monthly', 'Archiving'] as $dn) {
    $deptAcc[$dn] = ['total' => 0, 'completed' => 0, 'for_review' => 0, 'in_progress' => 0, 'pending' => 0, 'pct' => 0];
}
$resourceAcc = [];
foreach ($hrisUsers as $hu) {
    $uid = (int)$hu['id'];
    $resourceAcc[$uid] = [
        'id'          => $uid,
        'name'        => (string)$hu['full_name'],
        'position'    => (string)$hu['position'],
        'ops_role'    => (string)$hu['ops_role'],
        'eng_count'   => 0,
        'total'       => 0,
        'completed'   => 0,
        'for_review'  => 0,
        'in_progress' => 0,
        'pending'     => 0,
        'pct'         => 0,
        'depts'       => [],
    ];
}
foreach ($engagements as $eg) {
    $auid = (int)($eg['assigned_user_id'] ?? 0);
    if ($auid && isset($resourceAcc[$auid])) {
        $resourceAcc[$auid]['eng_count']++;
        $resourceAcc[$auid]['depts'][(string)$eg['service_line']] = true;
    }
}
foreach ($tasks as $tk) {
    $td = (string)$tk['department'];
    if (!isset($deptAcc[$td])) $td = 'Monthly';
    $deptAcc[$td]['total']++;
    $ts = (string)$tk['status'];
    if ($ts === 'Completed') $deptAcc[$td]['completed']++;
    elseif ($ts === 'For Review') $deptAcc[$td]['for_review']++;
    elseif ($ts === 'In Progress') $deptAcc[$td]['in_progress']++;
    else $deptAcc[$td]['pending']++;

    $auid = (int)($tk['assigned_user_id'] ?? 0);
    if ($auid && isset($resourceAcc[$auid])) {
        $resourceAcc[$auid]['total']++;
        $resourceAcc[$auid]['depts'][$td] = true;
        if ($ts === 'Completed') $resourceAcc[$auid]['completed']++;
        elseif ($ts === 'For Review') $resourceAcc[$auid]['for_review']++;
        elseif ($ts === 'In Progress') $resourceAcc[$auid]['in_progress']++;
        else $resourceAcc[$auid]['pending']++;
    }
}
$totalTasksAll = 0;
$totalTasksDone = 0;
foreach ($deptAcc as &$da) {
    $da['pct'] = $da['total'] > 0 ? (int)round(($da['completed'] / $da['total']) * 100) : 0;
    $totalTasksAll += $da['total'];
    $totalTasksDone += $da['completed'];
}
unset($da);
$overallCompletionPct = $totalTasksAll > 0 ? (int)round(($totalTasksDone / $totalTasksAll) * 100) : 0;

$clientServicesMap = [];
foreach ($engagements as $eg) {
    $cid = (int)$eg['client_id'];
    $clientServicesMap[$cid][] = $eg;
}
foreach ($resourceAcc as &$ra) {
    $ra['pct'] = $ra['total'] > 0 ? (int)round(($ra['completed'] / $ra['total']) * 100) : 0;
    $ra['depts_list'] = array_keys($ra['depts']);
}
unset($ra);
usort($resourceAcc, fn($a, $b) => ($b['total'] <=> $a['total']) ?: ($b['completed'] <=> $a['completed']) ?: strcmp($a['name'], $b['name']));

$initials = '';
foreach (preg_split('/\s+/', trim((string)$me['full_name'])) as $part) {
    if ($part !== '') $initials .= strtoupper($part[0]);
    if (strlen($initials) >= 2) break;
}
if ($initials === '') $initials = 'KM';

function ops_tag_pill(string $tag): string {
    $cls = $tag === 'URGENT' ? 'pill-urgent' : ($tag === 'TO PASS' ? 'pill-topass' : ($tag === 'PARK' ? 'pill-park' : 'pill-normal'));
    return '<span class="pill ' . $cls . '">' . ops_e($tag) . '</span>';
}
function ops_svc_pill(string $svc): string {
    $cls = $svc === 'Audit' ? 'pill-audit' : ($svc === 'Tax Department' ? 'pill-tax' : 'pill-monthly');
    return '<span class="pill ' . $cls . '">' . ops_e($svc) . '</span>';
}

// Helper to render a department workspace (Audit / Tax Department / Monthly)
function render_dept_workspace(string $deptName, string $viewId, string $subtitle, array $engagements, array $tasks, int $myUserId = 0, array $hrisUsers = []): void {
    // Include ALL Engaged clients (stage >= 6) so the delivery team can already prepare even before payment clears!
    $dEngs = array_values(array_filter($engagements, fn($e) => $e['service_line'] === $deptName && (int)$e['stage_no'] >= 6));
    $dTasks = array_values(array_filter($tasks, fn($t) => $t['department'] === $deptName));
    $engTaskProg = [];
    foreach ($tasks as $tk) {
        $eid = (int)($tk['engagement_id'] ?? 0);
        if ($eid <= 0) continue;
        if (!isset($engTaskProg[$eid])) $engTaskProg[$eid] = ['done' => 0, 'total' => 0];
        $engTaskProg[$eid]['total']++;
        if (($tk['status'] ?? '') === 'Completed') $engTaskProg[$eid]['done']++;
    }
    $prepCnt = count(array_filter($dEngs, fn($e) => (int)$e['stage_no'] < 8 && empty($e['dp_waived'])));
    $clearedCnt = count($dEngs) - $prepCnt;
    $qa  = count(array_filter($dEngs, fn($e) => (int)$e['stage_no'] === 10));
    $done = count(array_filter($dEngs, fn($e) => (int)$e['stage_no'] >= 11));
    $mineCnt = count(array_filter($dEngs, fn($e) => $myUserId > 0 && ((int)($e['assigned_user_id'] ?? 0) === $myUserId || (int)($e['qa_reviewer_user_id'] ?? 0) === $myUserId)));
    $unassignedCnt = count(array_filter($dEngs, fn($e) => empty($e['assigned_user_id'])));
    $todayYmd = date('Y-m-d');
    $overdueCnt = count(array_filter($dEngs, fn($e) => (int)$e['stage_no'] < 12 && !empty($e['due_date']) && (string)$e['due_date'] < $todayYmd));

    // Correct Ticket Queue Order: 1) Active Ops (Cleared, Stage 8-11) -> 2) Pre-Ops (Awaiting Billing) -> 3) Archived (Stage 12)
    // Within each bucket: URGENT -> TO PASS -> NORMAL -> PARK, then soonest Due Date first
    $prioRank = ['URGENT' => 1, 'TO PASS' => 2, 'NORMAL' => 3, 'PARK' => 4];
    usort($dEngs, function ($a, $b) use ($prioRank) {
        $sa = (int)$a['stage_no']; $sb = (int)$b['stage_no'];
        $ca = ($sa >= 8 || !empty($a['dp_waived']));
        $cb = ($sb >= 8 || !empty($b['dp_waived']));
        $bucketA = ($sa >= 12) ? 3 : ($ca ? 1 : 2);
        $bucketB = ($sb >= 12) ? 3 : ($cb ? 1 : 2);
        if ($bucketA !== $bucketB) return $bucketA <=> $bucketB;
        $pa = $prioRank[$a['priority_tag'] ?? 'NORMAL'] ?? 3;
        $pb = $prioRank[$b['priority_tag'] ?? 'NORMAL'] ?? 3;
        if ($pa !== $pb) return $pa <=> $pb;
        return strcmp((string)($a['due_date'] ?: '9999-12-31'), (string)($b['due_date'] ?: '9999-12-31'));
    });

    // Unique assignees in this queue for quick filter dropdown
    $deptAssignees = [];
    foreach ($dEngs as $eItem) {
        $aid = (int)($eItem['assigned_user_id'] ?? 0);
        if ($aid > 0 && !isset($deptAssignees[$aid])) {
            $deptAssignees[$aid] = (string)$eItem['assignee_name'];
        }
    }
    asort($deptAssignees);
    ?>
    <section class="ops-view" id="<?=ops_e($viewId)?>">
      <div class="ops-kpi-grid">
        <div class="ops-kpi"><div class="ops-kpi-label">Active <?=ops_e($deptName)?> Tickets</div><div class="ops-kpi-val" style="color:#1d4ed8;"><?=$clearedCnt?></div><div class="ops-kpi-sub"><?=count($dEngs)?> total · <?=$prepCnt?> pre-ops awaiting billing</div></div>
        <div class="ops-kpi"><div class="ops-kpi-label">Unassigned / Needs Claim</div><div class="ops-kpi-val" style="color:<?=$unassignedCnt>0?'#d97706':'#15803d'?>;"><?=$unassignedCnt?></div><div class="ops-kpi-sub"><?=$overdueCnt?> overdue · <?=$mineCnt?> assigned to you</div></div>
        <div class="ops-kpi"><div class="ops-kpi-label">In Quality Review</div><div class="ops-kpi-val" style="color:#7c3aed;"><?=$qa?></div><div class="ops-kpi-sub">Awaiting Team Leader QA sign-off</div></div>
        <div class="ops-kpi"><div class="ops-kpi-label">Delivered / Archived</div><div class="ops-kpi-val" style="color:#15803d;"><?=$done?></div><div class="ops-kpi-sub">Filed &amp; permanently archived</div></div>
      </div>

      <div class="ops-card">
        <div class="ops-card-head">
          <div>
            <h2 class="ops-card-title"><?=ops_e($deptName)?> Ticket Queue (<span id="cnt-<?=ops_e($viewId)?>"><?=count($dEngs)?></span>)</h2>
            <p class="ops-card-sub"><?=ops_e($subtitle)?></p>
          </div>
          <div style="display:flex;gap:6px;flex-wrap:wrap;align-items:center;" class="dq-pills" data-view-id="<?=ops_e($viewId)?>">
            <button type="button" class="ops-btn ops-btn-primary ops-btn-sm dq-pill" data-filter="" onclick="setDeptFilter('<?=ops_e($viewId)?>', this, '')">All (<?=count($dEngs)?>)</button>
            <button type="button" class="ops-btn ops-btn-sec ops-btn-sm dq-pill" data-filter="CLEARED" onclick="setDeptFilter('<?=ops_e($viewId)?>', this, 'CLEARED')">✓ Active Ops (<?=$clearedCnt?>)</button>
            <button type="button" class="ops-btn ops-btn-sec ops-btn-sm dq-pill" data-filter="MINE" onclick="setDeptFilter('<?=ops_e($viewId)?>', this, 'MINE')">👤 My Tickets (<?=$mineCnt?>)</button>
            <button type="button" class="ops-btn ops-btn-sec ops-btn-sm dq-pill" data-filter="UNASSIGNED" onclick="setDeptFilter('<?=ops_e($viewId)?>', this, 'UNASSIGNED')">📥 Unassigned (<?=$unassignedCnt?>)</button>
            <?php if ($overdueCnt > 0): ?>
            <button type="button" class="ops-btn ops-btn-sec ops-btn-sm dq-pill" data-filter="OVERDUE" onclick="setDeptFilter('<?=ops_e($viewId)?>', this, 'OVERDUE')" style="color:#DC2626;border-color:#FECACA;">🔴 Overdue (<?=$overdueCnt?>)</button>
            <?php endif; ?>
            <button type="button" class="ops-btn ops-btn-sec ops-btn-sm dq-pill" data-filter="QA" onclick="setDeptFilter('<?=ops_e($viewId)?>', this, 'QA')">QA Review (<?=$qa?>)</button>
            <button type="button" class="ops-btn ops-btn-sec ops-btn-sm dq-pill" data-filter="PREPARING" onclick="setDeptFilter('<?=ops_e($viewId)?>', this, 'PREPARING')">🕒 Pre-Ops (<?=$prepCnt?>)</button>
          </div>
        </div>
        <div style="padding:9px 18px;background:#f8fafc;border-bottom:1px solid #e2e8f0;display:flex;gap:10px;flex-wrap:wrap;align-items:center;font-size:12px;color:#475569;">
          <b style="color:#334155;">Priority:</b>
          <select id="prio-<?=ops_e($viewId)?>" onchange="applyDeptFilters('<?=ops_e($viewId)?>')" style="padding:5px 8px;border-radius:7px;border:1px solid #cbd5e1;font-size:12px;font-weight:700;">
            <option value="">All Priorities</option>
            <option value="URGENT">URGENT</option>
            <option value="TO PASS">TO PASS</option>
            <option value="NORMAL">NORMAL</option>
            <option value="PARK">PARK</option>
          </select>
          <b style="color:#334155;">Assignee:</b>
          <select id="ass-<?=ops_e($viewId)?>" onchange="applyDeptFilters('<?=ops_e($viewId)?>')" style="padding:5px 8px;border-radius:7px;border:1px solid #cbd5e1;font-size:12px;font-weight:700;">
            <option value="">All Staff</option>
            <option value="0">Unassigned</option>
            <?php foreach ($deptAssignees as $aUid => $aName): ?>
              <option value="<?=$aUid?>"><?=ops_e($aName)?></option>
            <?php endforeach; ?>
          </select>
          <b style="color:#334155;">Received:</b>
          <input type="date" id="from-<?=ops_e($viewId)?>" onchange="applyDeptFilters('<?=ops_e($viewId)?>')" style="padding:5px 7px;border-radius:7px;border:1px solid #cbd5e1;font-size:12px;">
          <span>to</span>
          <input type="date" id="to-<?=ops_e($viewId)?>" onchange="applyDeptFilters('<?=ops_e($viewId)?>')" style="padding:5px 7px;border-radius:7px;border:1px solid #cbd5e1;font-size:12px;">
          <button type="button" class="ops-btn ops-btn-sec ops-btn-sm" onclick="resetDeptFilters('<?=ops_e($viewId)?>')">Reset</button>
        </div>
        <div id="bulkBar-<?=ops_e($viewId)?>" style="display:none;align-items:center;gap:8px;flex-wrap:wrap;padding:9px 12px;margin-bottom:10px;border-radius:9px;background:#EFF6FF;border:1.5px solid #93C5FD;font-size:12px;">
          <b style="color:#1E40AF;">☑ <span id="bulkCnt-<?=ops_e($viewId)?>">0</span> ticket(s) selected</b>
          <select id="bulkSpec-<?=ops_e($viewId)?>" style="padding:5px 8px;border-radius:7px;border:1px solid #93C5FD;font-size:12px;background:#fff;">
            <option value="">-- Keep / Pick Specialist --</option>
            <?php foreach ($hrisUsers as $hu): ?>
              <option value="<?=(int)$hu['id']?>"><?=ops_e($hu['full_name'])?></option>
            <?php endforeach; ?>
          </select>
          <select id="bulkQa-<?=ops_e($viewId)?>" style="padding:5px 8px;border-radius:7px;border:1px solid #93C5FD;font-size:12px;background:#fff;">
            <option value="">-- Keep / Pick QA Reviewer / TL --</option>
            <?php foreach ($hrisUsers as $hu): ?>
              <option value="<?=(int)$hu['id']?>"><?=ops_e($hu['full_name'])?></option>
            <?php endforeach; ?>
          </select>
          <button type="button" class="ops-btn ops-btn-primary ops-btn-sm" onclick="submitBulkReassign('<?=ops_e($viewId)?>')">✓ Bulk Assign Selected</button>
          <button type="button" class="ops-btn ops-btn-sec ops-btn-sm" onclick="toggleAllDeptChks('<?=ops_e($viewId)?>', false)">Clear</button>
        </div>
        <div class="ops-table-wrap">
          <table class="ops-table" id="tbl-<?=ops_e($viewId)?>">
            <thead>
              <tr><th style="width:28px;text-align:center;"><input type="checkbox" title="Select all visible tickets" onchange="toggleAllDeptChks('<?=ops_e($viewId)?>', this.checked)" style="cursor:pointer;"></th><th>Ticket ID</th><th>Date &amp; SLA</th><th>Client &amp; Service Request</th><th>Current Status</th><th>Assigned Team</th><th>Actions</th></tr>
            </thead>
            <tbody>
              <?php if (empty($dEngs)): ?>
                <tr><td colspan="7" style="text-align:center;padding:24px;color:#64748b;">No tickets routed to <?=ops_e($deptName)?> yet.</td></tr>
              <?php else: foreach ($dEngs as $eg):
                $sn = (int)$eg['stage_no'];
                $isCleared = ($sn >= 8 || !empty($eg['dp_waived']));
                $stInfo = OPS_STAGES[$sn] ?? ['label' => 'Active', 'color' => '#1d4ed8'];
                $nextSn = min(12, $sn + 1);
                $nextLbl = OPS_STAGES[$nextSn]['label'] ?? 'Next Stage';
                $scopePreview = trim((string)($eg['scope_notes'] ?? ''));
                if (strlen($scopePreview) > 120) $scopePreview = substr($scopePreview, 0, 117) . '...';
                $rcvdYmd = substr((string)$eg['created_at'], 0, 10);
                $cmtCnt = (int)($eg['comment_count'] ?? 0);
                $latestBy = (string)($eg['latest_comment_by'] ?? '');
                $latestTxt = trim((string)($eg['latest_comment_text'] ?? ''));
                if (strlen($latestTxt) > 90) $latestTxt = substr($latestTxt, 0, 87) . '...';
                $tp = $engTaskProg[(int)$eg['id']] ?? ['done' => 0, 'total' => 0];
                $tpPct = $tp['total'] > 0 ? (int)round(($tp['done'] / $tp['total']) * 100) : 0;

                // PDSM SLA Calculation
                $dueYmd = (string)($eg['due_date'] ?? '');
                $isOverdue = ($sn < 12 && $dueYmd !== '' && $dueYmd < $todayYmd);
                $slaHtml = '<span style="font-size:10.5px;color:#94a3b8;">No SLA</span>';
                if ($sn >= 12) {
                    $slaHtml = '<span class="pill pill-green" style="font-size:10px;padding:1px 6px;">✓ Closed</span>';
                } elseif ($dueYmd !== '') {
                    $diffDays = (int)floor((strtotime($dueYmd) - strtotime($todayYmd)) / 86400);
                    if ($diffDays < 0) {
                        $slaHtml = '<span class="pill pill-urgent" style="font-size:10px;padding:1px 6px;">🔴 Overdue ' . abs($diffDays) . 'd</span>';
                    } elseif ($diffDays === 0) {
                        $slaHtml = '<span class="pill pill-topass" style="font-size:10px;padding:1px 6px;">🟡 Due Today</span>';
                    } elseif ($diffDays <= 3) {
                        $slaHtml = '<span class="pill pill-topass" style="font-size:10px;padding:1px 6px;">🟡 ' . $diffDays . 'd left</span>';
                    } else {
                        $slaHtml = '<span class="pill pill-green" style="font-size:10px;padding:1px 6px;">🟢 ' . $diffDays . 'd left</span>';
                    }
                }
                $pTag = (string)($eg['priority_tag'] ?? 'NORMAL');
                $pCls = $pTag==='URGENT' ? 'pill-urgent' : ($pTag==='TO PASS' ? 'pill-topass' : ($pTag==='PARK' ? 'pill-park' : 'pill-normal'));
              ?>
                <tr data-cleared="<?=$isCleared?'1':'0'?>"
                    data-stage="<?=$sn?>"
                    data-priority="<?=ops_e($pTag)?>"
                    data-overdue="<?=$isOverdue?'1':'0'?>"
                    data-assignee-id="<?=(int)($eg['assigned_user_id'] ?? 0)?>"
                    data-qa-id="<?=(int)($eg['qa_reviewer_user_id'] ?? 0)?>"
                    data-received="<?=ops_e($rcvdYmd)?>"
                    data-search="<?=ops_e(($eg['ops_ticket_no'] ?? '').' '.$eg['ref_no'].' '.$eg['client_name'].' '.$eg['title'].' '.$eg['assignee_name'].' '.$pTag.' '.$scopePreview.' '.$latestTxt)?>">
                  <td style="text-align:center;vertical-align:middle;">
                    <input type="checkbox" class="dept-bulk-chk" value="<?=(int)$eg['id']?>" onchange="refreshDeptBulkBar('<?=ops_e($viewId)?>')" style="cursor:pointer;width:15px;height:15px;">
                  </td>
                  <td style="white-space:nowrap;">
                    <?php if (!empty($eg['ops_ticket_no'])): ?>
                      <a href="#" onclick="event.preventDefault();openTicket360(<?=(int)$eg['id']?>)" style="display:inline-block;background:#EFF6FF;color:#1D4ED8;border:1px solid #BFDBFE;font-size:11.5px;font-weight:800;padding:3px 8px;border-radius:6px;text-decoration:none;margin-bottom:4px;">🎫 <?=ops_e($eg['ops_ticket_no'])?></a>
                    <?php else: ?>
                      <a href="#" onclick="event.preventDefault();openTicket360(<?=(int)$eg['id']?>)" style="display:inline-block;background:#F1F5F9;color:#475569;border:1px solid #CBD5E1;font-size:11px;font-weight:700;padding:2px 8px;border-radius:6px;text-decoration:none;margin-bottom:4px;">Pre-Ops</a>
                    <?php endif; ?>
                    <div style="margin-bottom:3px;"><span class="pill <?=$pCls?>" style="font-size:10px;padding:1px 6px;"><?=ops_e($pTag)?></span></div>
                    <small style="color:#94a3b8;font-size:10.5px;">Ref: <?=ops_e($eg['ref_no'])?></small>
                  </td>
                  <td style="white-space:nowrap;">
                    <div style="font-weight:800;color:#0f172a;font-size:12px;"><?=ops_e(date('M j, Y', strtotime((string)$eg['created_at'])))?></div>
                    <div style="font-size:11px;color:#64748b;margin:2px 0;">Due: <?=ops_e($dueYmd ? date('M j, Y', strtotime($dueYmd)) : '—')?></div>
                    <div><?=$slaHtml?></div>
                  </td>
                  <td style="max-width:340px;">
                    <?php
                      $isNewTkt = !empty($eg['created_at']) && (time() - strtotime((string)$eg['created_at'])) <= 172800;
                      $isMine   = ($myUserId > 0 && (int)($eg['assigned_user_id'] ?? 0) === $myUserId);
                      $isUnass  = empty($eg['assigned_user_id']) && $sn >= 8 && $sn < 12;
                      $isXfer   = !empty($eg['updated_at']) && !empty($eg['created_at']) && $eg['updated_at'] !== $eg['created_at'] && (time() - strtotime((string)$eg['updated_at'])) <= 172800;
                    ?>
                    <?php if ($isUnass || $isNewTkt || $isMine || $isXfer): ?>
                      <div style="display:flex;gap:4px;flex-wrap:wrap;margin-bottom:3px;">
                        <?php if ($isUnass): ?><span style="font-size:9.5px;font-weight:800;background:#fee2e2;color:#b91c1c;border:1px solid #fca5a5;padding:1px 7px;border-radius:999px;">⚠ UNASSIGNED — NEEDS ASSIGNEE</span><?php endif; ?>
                        <?php if ($isNewTkt): ?><span style="font-size:9.5px;font-weight:800;background:#dbeafe;color:#1d4ed8;padding:1px 6px;border-radius:999px;">🆕 NEW</span><?php endif; ?>
                        <?php if ($isMine): ?><span style="font-size:9.5px;font-weight:800;background:#dcfce7;color:#15803d;padding:1px 6px;border-radius:999px;">👤 ASSIGNED TO YOU</span><?php endif; ?>
                        <?php if ($isXfer && !$isNewTkt): ?><span style="font-size:9.5px;font-weight:800;background:#fef3c7;color:#b45309;padding:1px 6px;border-radius:999px;">🔀 TRANSFERRED / UPDATED</span><?php endif; ?>
                      </div>
                    <?php endif; ?>
                    <a href="#" onclick="event.preventDefault();openClient360(<?=(int)$eg['client_id']?>)" style="font-weight:800;color:#1d4ed8;text-decoration:none;"><?=ops_e($eg['client_name'])?></a>
                    <div style="font-size:12.5px;font-weight:700;color:#0f172a;margin-top:1px;"><?=ops_e($eg['title'])?></div>
                    <?php if ($scopePreview !== ''): ?><div style="font-size:11.5px;color:#64748b;margin-top:2px;"><?=ops_e($scopePreview)?></div><?php endif; ?>
                    <?php if ($latestTxt !== ''): ?>
                      <div style="font-size:11px;color:#0369a1;background:#eff6ff;padding:3px 7px;border-radius:6px;margin-top:4px;display:inline-block;">
                        💬 <b><?=ops_e($latestBy)?>:</b> <?=ops_e($latestTxt)?>
                      </div>
                    <?php endif; ?>
                  </td>
                  <td>
                    <?php if (!$isCleared): ?>
                      <span class="pill pill-topass">🕒 Preparing (Awaiting Payment)</span>
                      <div style="font-size:10.5px;color:#64748b;margin-top:3px;">Billing: <?=ops_e($eg['billing_status'])?></div>
                    <?php else: ?>
                      <span class="pill" style="background:<?=ops_e($stInfo['color'])?>18;color:<?=ops_e($stInfo['color'])?>;"><?=ops_e($stInfo['label'])?></span>
                      <div style="font-size:10.5px;color:#15803d;font-weight:700;margin-top:3px;">
                        ✓ <?=!empty($eg['dp_waived']) ? 'Owner Approved (' . ops_e($eg['dp_waived_by']) . ')' : ops_e($eg['billing_status'])?>
                      </div>
                    <?php endif; ?>
                  </td>
                  <td style="white-space:nowrap;">
                    <b><?=ops_e($eg['assignee_name'])?></b><br>
                    <small style="color:#64748b;">QA: <?=ops_e($eg['qa_name'])?></small>
                    <?php if ($myUserId > 0 && (int)($eg['assigned_user_id'] ?? 0) !== $myUserId): ?>
                      <div style="margin-top:4px;">
                        <button type="button" class="ops-btn ops-btn-sec ops-btn-sm" style="padding:2px 7px;font-size:10.5px;" onclick="claimTicket(<?=(int)$eg['id']?>)">🙋 Assign to Me</button>
                      </div>
                    <?php endif; ?>
                  </td>
                  <td style="white-space:nowrap;">
                    <div style="display:flex;gap:6px;flex-wrap:wrap;align-items:center;">
                      <button type="button" class="ops-btn ops-btn-primary ops-btn-sm" onclick="openTicket360(<?=(int)$eg['id']?>)">🎫 Ticket 360°</button>
                      <button type="button" class="ops-btn ops-btn-sec ops-btn-sm" onclick="openCommentsModal(<?=(int)$eg['id']?>)">💬<?=$cmtCnt>0?' ('.$cmtCnt.')':''?></button>
                      <?php if ($sn >= 12): ?>
                        <span class="pill pill-green">✓ Archived</span>
                      <?php endif; ?>
                    </div>
                  </td>
                </tr>
              <?php endforeach; endif; ?>
            </tbody>
          </table>
        </div>
      </div>
    </section>
    <?php
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>KMC Operations — K.M. Castillo Tax &amp; Accounting Services</title>
  <link rel="icon" type="image/png" href="../../KMC%20Website/assets/images/KenLogo_white.png">
  <link rel="stylesheet" href="assets/style.css?v=<?=time()?>">
</head>
<body>
<div class="ops-backdrop" id="opsBackdrop" onclick="closeOpsSidebar()"></div>
<div class="ops-layout">

  <!-- LEFT SIDEBAR -->
  <aside class="ops-sidebar" id="opsSidebar">
    <a href="#" class="ops-brand" onclick="event.preventDefault();switchOpsTab('view-dashboard');">
      <img src="../../KMC%20Website/assets/images/KenLogo_white.png" alt="KMC">
      <div>
        <div class="ops-brand-title">KMC OPERATIONS</div>
        <div class="ops-brand-sub">Enterprise Operations Suite</div>
      </div>
      <button type="button" class="ops-sidebar-close" onclick="event.stopPropagation();closeOpsSidebar()">&times;</button>
    </a>

    <nav class="ops-nav">
      <div class="ops-nav-group">Executive Overview</div>
      <button type="button" class="ops-nav-item active" data-view="view-dashboard" data-title="Operations Dashboard" data-sub="Customizable Department View · Client Lifecycle Pipeline">
        <span class="ops-nav-left"><span>📊</span><span>Dashboard</span></span>
      </button>
      <?php if (!empty($me['can_approve']) || !empty($me['is_exec'])): ?>
        <button type="button" class="ops-nav-item" data-view="view-approvals" data-title="Approval Center" data-sub="Down Payment Waivers, Quality Review Sign-Offs, Proposals &amp; Escalations">
          <span class="ops-nav-left"><span>✅</span><span>Approval Center</span></span>
          <?php if ($pendingApprovalsCount > 0): ?><span class="ops-nav-badge"><?=$pendingApprovalsCount?></span><?php endif; ?>
        </button>
      <?php endif; ?>
      <button type="button" class="ops-nav-item" data-view="view-clients" data-title="Client Portfolio (360°)" data-sub="Master Client Registry, Availed Services, Billing &amp; Transaction History">
        <span class="ops-nav-left"><span>🏢</span><span>Client Portfolio</span></span>
      </button>

      <?php if (ops_user_has_dept($me, 'Marketing') || ops_user_has_dept($me, 'Billing') || !empty($me['can_collection'])): ?>
        <div class="ops-nav-group">Acquisition &amp; Revenue</div>
        <?php if (ops_user_has_dept($me, 'Marketing')): ?>
          <button type="button" class="ops-nav-item" data-view="view-marketing" data-title="Marketing &amp; Proposal Pipeline" data-sub="Client Inquiry, Proposal Review &amp; Automatic Billing Handoff Upon Engagement">
            <span class="ops-nav-left"><span>📣</span><span>Marketing</span></span>
          </button>
          <a class="ops-nav-sub" href="../CRM_and_Proposal_Pipeline/index.php" target="_blank"><span>📣 Open Marketing Portal</span><span>↗</span></a>
        <?php endif; ?>

        <?php if (ops_user_has_dept($me, 'Billing')): ?>
          <button type="button" class="ops-nav-item" data-view="view-billing" data-title="Billing &amp; Statement of Account" data-sub="SOA Issuance, Recurring Schedules &amp; Billing Control">
            <span class="ops-nav-left"><span>🧾</span><span>Billing &amp; SOA</span></span>
          </button>
          <a class="ops-nav-sub" href="../KMC_Billing/index.php" target="_blank"><span>🧾 Open Billing Portal</span><span>↗</span></a>
        <?php endif; ?>

        <?php if (!empty($me['can_collection'])): ?>
          <a class="ops-nav-sub" href="../KMC_Collection/index.php" target="_blank"><span>💰 Open Collection Portal</span><span>↗</span></a>
        <?php endif; ?>
        <?php if (!empty($me['is_exec']) || !empty($me['can_approve']) || !empty($me['can_manage_users'])): ?>
          <a class="ops-nav-sub" href="../KMC_Payables/index.php" target="_blank"><span>💸 Open Payables &amp; Disbursement</span><span>↗</span></a>
        <?php endif; ?>
      <?php endif; ?>

      <div class="ops-nav-group">Service Delivery Teams</div>
      <?php if (ops_user_has_dept($me, 'Audit')): ?>
        <button type="button" class="ops-nav-item" data-view="view-audit" data-title="Audit Department" data-sub="AFS Audit, Working Papers, Team Leader QA &amp; Statutory Filings">
          <span class="ops-nav-left"><span>🔍</span><span>Audit</span></span>
          <span class="ops-nav-badge" style="background:#334155;"><?=$deptCounts['Audit']?></span>
        </button>
      <?php endif; ?>
      <?php if (ops_user_has_dept($me, 'Tax Department')): ?>
        <button type="button" class="ops-nav-item" data-view="view-tax" data-title="Tax Department" data-sub="BIR LOA Handling, SEC, Business Registration &amp; Tax Compliance">
          <span class="ops-nav-left"><span>⚖️</span><span>Tax Department</span></span>
          <span class="ops-nav-badge" style="background:#334155;"><?=$deptCounts['Tax Department']?></span>
        </button>
      <?php endif; ?>
      <?php if (ops_user_has_dept($me, 'Monthly')): ?>
        <button type="button" class="ops-nav-item" data-view="view-monthly" data-title="Monthly / Bookkeeping" data-sub="Monthly Retainers, QBO Reconciliation, BIR 2550Q / 1601C / 0619E">
          <span class="ops-nav-left"><span>📅</span><span>Monthly</span></span>
          <span class="ops-nav-badge" style="background:#334155;"><?=$deptCounts['Monthly']?></span>
        </button>
      <?php endif; ?>
      <button type="button" class="ops-nav-item" data-view="view-documents" data-title="Document Archiving" data-sub="Consolidated Files from Operations, Marketing, Billing &amp; Permanent Archive">
        <span class="ops-nav-left"><span>🗃️</span><span>Document Archiving</span></span>
      </button>

      <div class="ops-nav-group">Governance &amp; Admin</div>
      <button type="button" class="ops-nav-item" data-view="view-reports" data-title="Reports &amp; Audit Trail" data-sub="Department KPIs, Collection Aging, HRIS Activity Log &amp; CSV Exports">
        <span class="ops-nav-left"><span>📈</span><span>Reports</span></span>
      </button>
      <?php if ($me['can_manage_users'] || $me['is_exec']): ?>
        <button type="button" class="ops-nav-item" data-view="view-users" data-title="User Management (HRIS Synced)" data-sub="Configure Department Access, QA Approvers &amp; 50% DP Waiver Authority">
          <span class="ops-nav-left"><span>👥</span><span>User Management</span></span>
        </button>
      <?php endif; ?>
    </nav>

    <div class="ops-sidebar-footer">
      <div class="ops-user-mini">
        <div class="ops-avatar"><?=ops_e($initials)?></div>
        <div style="min-width:0;">
          <b><?=ops_e($me['full_name'])?></b>
          <small><?=ops_e($me['ops_role'])?> · HRIS Synced</small>
        </div>
      </div>
      <div class="ops-footer-links">
        <a href="../Human%20Resources%20Information%20System/portal_select.php">← Portal Hub</a>
        <a href="../Human%20Resources%20Information%20System/logout.php" class="danger">Sign Out</a>
      </div>
    </div>
  </aside>

  <!-- MAIN AREA -->
  <div class="ops-main">
    <header class="ops-topbar">
      <div class="ops-topbar-left">
        <button type="button" class="ops-mobile-btn" onclick="openOpsSidebar()" aria-label="Menu">&#9776;</button>
        <div class="ops-page-title">
          <h1 id="opsTopbarTitle">Operations Dashboard</h1>
          <p id="opsTopbarSub">Customizable Department View · Client Lifecycle Pipeline</p>
        </div>
      </div>

      <div class="ops-topbar-right">
        <div class="ops-search" title="Intelligent Search — type multiple keywords (e.g. client + service + status)">
          <span>🔍</span>
          <input type="text" id="opsGlobalSearch" placeholder="Smart search current tab..." autocomplete="off">
          <span class="ops-search-cnt" id="opsSearchCount"></span>
          <button type="button" class="ops-search-clear" id="opsSearchClear" title="Clear search">&times;</button>
        </div>

        <!-- Powerful Live Notification Center -->
        <div class="ops-notif-wrap" id="opsNotifWrap">
          <button type="button" class="ops-bell-btn" id="opsNotifBellBtn" title="Live Operations Notifications">
            <svg viewBox="0 0 24 24" width="19" height="19" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
              <path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"></path>
              <path d="M13.73 21a2 2 0 0 1-3.46 0"></path>
            </svg>
            <span class="ops-bell-badge" id="opsBellBadge" style="<?=$unreadNotifCnt > 0 ? '' : 'display:none;'?>"><?=$unreadNotifCnt?></span>
          </button>

          <div class="ops-notif-panel" id="opsNotifPanel">
            <div class="ops-notif-head">
              <b style="font-size:13px;" id="opsNotifHeadTitle">Notifications (<?=$unreadNotifCnt?> unread)</b>
              <label style="display:inline-flex;align-items:center;gap:5px;font-size:11.5px;cursor:pointer;">
                <input type="checkbox" id="opsNotifCheckAll"> Check All
              </label>
            </div>
            <div class="ops-notif-tabs">
              <button type="button" class="ops-notif-tab active" data-ntab="ALL" onclick="setOpsNotifTab(this, 'ALL')">All</button>
              <button type="button" class="ops-notif-tab" data-ntab="UNREAD" onclick="setOpsNotifTab(this, 'UNREAD')">Unread (<span id="opsNotifUnreadTabCnt"><?=$unreadNotifCnt?></span>)</button>
            </div>
            <?php
              $sdToday = date('Y-m-d');
              $sdSoon  = date('Y-m-d', strtotime('+3 days'));
              $sdUnassigned = 0; $sdDueSoon = 0; $sdQaWait = 0; $sdArchiveReady = 0;
              foreach ($engagements as $egAlert) {
                  $stNo = (int)($egAlert['stage_no'] ?? 0);
                  if ($stNo >= 8 && $stNo <= 11) {
                      if (empty($egAlert['assigned_user_id'])) $sdUnassigned++;
                      $egDue = (string)($egAlert['due_date'] ?? '');
                      if ($egDue !== '' && $egDue <= $sdSoon) $sdDueSoon++;
                      if ($stNo === 10) $sdQaWait++;
                      if ($stNo === 11) $sdArchiveReady++;
                  }
              }
              $sdSmartAlerts = [];
              if ($sdUnassigned > 0) $sdSmartAlerts[] = ['color' => '#d97706', 'txt' => "{$sdUnassigned} unassigned service ticket(s) waiting for team pickup", 'tab' => 'view-dashboard'];
              if ($sdDueSoon > 0)    $sdSmartAlerts[] = ['color' => '#dc2626', 'txt' => "{$sdDueSoon} active engagement(s) overdue or due within 3 days", 'tab' => 'view-dashboard'];
              if ($sdQaWait > 0)     $sdSmartAlerts[] = ['color' => '#7c3aed', 'txt' => "{$sdQaWait} ticket(s) waiting in Quality Review", 'tab' => 'view-dashboard'];
              if ($sdArchiveReady > 0) $sdSmartAlerts[] = ['color' => '#0284c7', 'txt' => "{$sdArchiveReady} delivered engagement(s) ready for Permanent Archive", 'tab' => 'view-documents'];
            ?>
            <div class="ops-notif-pinned" id="opsNotifPinned" style="<?= ($pendingApprovalsCount > 0 || !empty($sdSmartAlerts)) ? '' : 'display:none;' ?>">
              <?php if ($pendingApprovalsCount > 0): ?>
                <div style="margin-bottom:4px;">⚡ <b><?=$pendingApprovalsCount?> pending approval<?=$pendingApprovalsCount>1?'s':''?></b> awaiting review — <a href="#view-approvals" onclick="event.preventDefault();switchOpsTab('view-approvals');document.getElementById('opsNotifPanel').classList.remove('open');">Review Now →</a></div>
              <?php endif; ?>
              <?php foreach ($sdSmartAlerts as $sa): ?>
                <div style="margin-top:4px;padding-left:8px;border-left:3px solid <?=$sa['color']?>;font-size:11.5px;">
                  <a href="#<?=$sa['tab']?>" onclick="event.preventDefault();switchOpsTab('<?=$sa['tab']?>');document.getElementById('opsNotifPanel').classList.remove('open');" style="color:#0f172a;text-decoration:none;font-weight:700;"><?=ops_e($sa['txt'])?> →</a>
                </div>
              <?php endforeach; ?>
            </div>
            <div class="ops-notif-bar">
              <button type="button" class="ops-btn ops-btn-sec ops-btn-sm" id="opsNotifMarkSelected">Mark Selected Read</button>
              <button type="button" class="ops-btn ops-btn-sky ops-btn-sm" id="opsNotifMarkAll">Mark All Read</button>
            </div>
            <div class="ops-notif-list" id="opsNotifList">
              <?php if (empty($myNotifs)): ?>
                <div style="padding:20px;text-align:center;font-size:12.5px;color:#64748b;">No operations notifications yet.</div>
              <?php else: foreach ($myNotifs as $nf): ?>
                <div class="ops-notif-row <?=empty($nf['is_read'])?'unread':''?>" data-notif-id="<?=(int)$nf['id']?>" data-read="<?=empty($nf['is_read'])?'0':'1'?>" onclick="handleOpsNotifClick(<?=(int)$nf['id']?>, '<?=ops_e($nf['target_tab'] ?: 'view-dashboard')?>', <?=empty($nf['is_read'])?'0':'1'?>)">
                  <input type="checkbox" class="ops-notif-chk" value="<?=(int)$nf['id']?>" onclick="event.stopPropagation();" style="margin-top:3px;">
                  <div style="flex:1;min-width:0;">
                    <div style="font-size:12px;font-weight:<?=empty($nf['is_read'])?'800':'600'?>;color:#0f172a;"><?=ops_e($nf['title'])?></div>
                    <div style="font-size:11.5px;color:#475569;margin-top:2px;"><?=ops_e($nf['message'])?></div>
                    <div style="font-size:10.5px;color:#94a3b8;margin-top:3px;"><?=ops_e(date('M j, g:i A', strtotime((string)$nf['created_at'])))?><?=empty($nf['is_read'])?' · <b style="color:#1d4ed8;">Unread</b>':''?></div>
                  </div>
                </div>
              <?php endforeach; endif; ?>
            </div>
          </div>
        </div>
      </div>
    </header>

    <main class="ops-content">

      <!-- ============================================================ -->
      <!-- 1. EXECUTIVE DASHBOARD (MODERN INFORMATIVE DESIGN)           -->
      <!-- ============================================================ -->
      <section class="ops-view active" id="view-dashboard">
        <?php
          $firstName = explode(' ', trim((string)$me['full_name']))[0] ?: 'Team';
          $dashToday = date('Y-m-d');
          $dashOverdueCnt = 0;
          $dashDeptStats = [
            'Audit'          => ['active' => 0, 'preops' => 0, 'unassigned' => 0, 'qa' => 0, 'archived' => 0, 'onboard' => 0, 'exec' => 0, 'delivery' => 0],
            'Tax Department' => ['active' => 0, 'preops' => 0, 'unassigned' => 0, 'qa' => 0, 'archived' => 0, 'onboard' => 0, 'exec' => 0, 'delivery' => 0],
            'Monthly'        => ['active' => 0, 'preops' => 0, 'unassigned' => 0, 'qa' => 0, 'archived' => 0, 'onboard' => 0, 'exec' => 0, 'delivery' => 0],
          ];
          $dashStaffLoad = [];
          foreach ($hrisUsers as $hu) {
            $uid = (int)$hu['id'];
            $rawDepts = $hu['ops_depts'] ?? [];
            $deptArr = is_array($rawDepts)
              ? array_values(array_filter(array_map('trim', $rawDepts)))
              : array_values(array_filter(array_map('trim', explode(',', (string)$rawDepts))));
            $dashStaffLoad[$uid] = [
              'name'     => (string)$hu['full_name'],
              'role'     => (string)($hu['ops_role'] ?: $hu['position'] ?: 'Team Member'),
              'depts'    => $deptArr,
              'active'   => 0,
              'qa'       => 0,
              'archived' => 0,
            ];
          }
          foreach ($engagements as $eg) {
            $sn = (int)$eg['stage_no'];
            $sl = (string)$eg['service_line'];
            $isClr = ($sn >= 8 || !empty($eg['dp_waived']));
            if ($sn < 12 && !empty($eg['due_date']) && (string)$eg['due_date'] < $dashToday) {
              $dashOverdueCnt++;
            }
            if (isset($dashDeptStats[$sl])) {
              if ($sn >= 12) {
                $dashDeptStats[$sl]['archived']++;
              } elseif ($isClr) {
                $dashDeptStats[$sl]['active']++;
                if ((int)($eg['assigned_user_id'] ?? 0) === 0) $dashDeptStats[$sl]['unassigned']++;
                if ($sn <= 8) $dashDeptStats[$sl]['onboard']++;
                elseif ($sn === 9) $dashDeptStats[$sl]['exec']++;
                elseif ($sn === 10) $dashDeptStats[$sl]['qa']++;
                elseif ($sn === 11) $dashDeptStats[$sl]['delivery']++;
              } else {
                $dashDeptStats[$sl]['preops']++;
              }
            }
            $auid = (int)($eg['assigned_user_id'] ?? 0);
            if ($auid > 0 && isset($dashStaffLoad[$auid])) {
              if ($sn >= 12) $dashStaffLoad[$auid]['archived']++;
              elseif ($sn === 10) $dashStaffLoad[$auid]['qa']++;
              else $dashStaffLoad[$auid]['active']++;
            }
          }
          uasort($dashStaffLoad, fn($a, $b) => (($b['active'] + $b['qa']) <=> ($a['active'] + $a['qa'])) ?: ($b['archived'] <=> $a['archived']));
          $collectionPct = $totalBilled > 0 ? min(100, round(($totalCollected / $totalBilled) * 100, 1)) : 0.0;
          $mktActiveCnt  = $stageCounts[1] + $stageCounts[2] + $stageCounts[3] + $stageCounts[4] + $stageCounts[5];
          $billStageCnt  = $stageCounts[6] + $stageCounts[7];
          $execStageCnt  = $stageCounts[8] + $stageCounts[9];
          $qaStageCnt    = $stageCounts[10];
          $delArchCnt    = $stageCounts[11] + $stageCounts[12];
        ?>

        <!-- EXECUTIVE HERO COMMAND HEADER -->
        <div class="ops-hero-bar" style="flex-direction:column;align-items:stretch;gap:14px;padding:20px 24px;">
          <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:14px;flex-wrap:wrap;">
            <div>
              <div style="font-size:11px;font-weight:800;letter-spacing:0.8px;text-transform:uppercase;color:#93c5fd;margin-bottom:3px;">KMC Operations Command Center</div>
              <h2 style="margin:0;font-size:22px;">Welcome back, <?=ops_e($firstName)?></h2>
              <p style="margin:4px 0 0;"><?=date('l, F j, Y')?> &bull; Live unified view across Marketing, Billing &amp; Service Delivery</p>
            </div>
            <div class="ops-hero-pills">
              <span class="ops-hero-pill">✅ <?=$clearedDeliveryCnt?> Active in Delivery</span>
              <span class="ops-hero-pill">🕒 <?=$preparingDeliveryCnt?> Awaiting Billing</span>
              <span class="ops-hero-pill">📅 <?=$dueSoonCnt?> Due in 7d</span>
              <?php if ($dashOverdueCnt > 0): ?>
                <span class="ops-hero-pill" style="background:rgba(220,38,38,0.28);border-color:rgba(248,113,113,0.6);color:#fecaca;">🔴 <?=$dashOverdueCnt?> Overdue</span>
              <?php endif; ?>
            </div>
          </div>
          <!-- Quick Jump Action Strip -->
          <div style="display:flex;gap:8px;flex-wrap:wrap;padding-top:10px;border-top:1px solid rgba(255,255,255,0.12);">
            <button type="button" onclick="switchOpsTab('view-clients')" style="background:rgba(255,255,255,0.12);border:1px solid rgba(255,255,255,0.18);color:#fff;padding:6px 12px;border-radius:8px;font-size:12px;font-weight:700;cursor:pointer;">🏢 Client Portfolio (<?=count($clients)?>)</button>
            <?php if (ops_user_has_dept($me, 'Billing')): ?>
              <button type="button" onclick="switchOpsTab('view-billing')" style="background:rgba(255,255,255,0.12);border:1px solid rgba(255,255,255,0.18);color:#fff;padding:6px 12px;border-radius:8px;font-size:12px;font-weight:700;cursor:pointer;">🧾 Billing &amp; SOA (<?=$unroutedBillingCnt?>)</button>
            <?php endif; ?>
            <?php if (ops_user_has_dept($me, 'Audit')): ?>
              <button type="button" onclick="switchOpsTab('view-audit')" style="background:rgba(255,255,255,0.12);border:1px solid rgba(255,255,255,0.18);color:#fff;padding:6px 12px;border-radius:8px;font-size:12px;font-weight:700;cursor:pointer;">🔍 Audit (<?=$dashDeptStats['Audit']['active']?>)</button>
            <?php endif; ?>
            <?php if (ops_user_has_dept($me, 'Tax Department')): ?>
              <button type="button" onclick="switchOpsTab('view-tax')" style="background:rgba(255,255,255,0.12);border:1px solid rgba(255,255,255,0.18);color:#fff;padding:6px 12px;border-radius:8px;font-size:12px;font-weight:700;cursor:pointer;">⚖️ Tax Dept (<?=$dashDeptStats['Tax Department']['active']?>)</button>
            <?php endif; ?>
            <?php if (ops_user_has_dept($me, 'Monthly')): ?>
              <button type="button" onclick="switchOpsTab('view-monthly')" style="background:rgba(255,255,255,0.12);border:1px solid rgba(255,255,255,0.18);color:#fff;padding:6px 12px;border-radius:8px;font-size:12px;font-weight:700;cursor:pointer;">📅 Monthly (<?=$dashDeptStats['Monthly']['active']?>)</button>
            <?php endif; ?>
            <button type="button" onclick="switchOpsTab('view-documents')" style="background:rgba(255,255,255,0.12);border:1px solid rgba(255,255,255,0.18);color:#fff;padding:6px 12px;border-radius:8px;font-size:12px;font-weight:700;cursor:pointer;">📁 Document Archiving (<?=count($documents)?>)</button>
            <?php if (ops_user_has_dept($me, 'Marketing')): ?>
              <a href="../CRM_and_Proposal_Pipeline/index.php" target="_blank" style="margin-left:auto;background:#2563eb;border:1px solid #3b82f6;color:#fff;padding:6px 13px;border-radius:8px;font-size:12px;font-weight:700;text-decoration:none;">📣 Marketing Portal ↗</a>
            <?php endif; ?>
          </div>
        </div>

        <!-- 4 OPERATIONS-LEVEL KPI CARDS (NO FINANCIAL / MONEY FIGURES) -->
        <?php
          $dashTotalUnassigned = $dashDeptStats['Audit']['unassigned'] + $dashDeptStats['Tax Department']['unassigned'] + $dashDeptStats['Monthly']['unassigned'];
          $dashArchivedCnt     = (int)($stageCounts[12] ?? 0);
          $dashTotalOpsScope   = max(1, $clearedDeliveryCnt + $dashArchivedCnt);
          $dashArchivePct      = round(($dashArchivedCnt / $dashTotalOpsScope) * 100, 1);
        ?>
        <div id="w-kpis" class="ops-kpi-grid">
          <div class="ops-kpi-modern" style="border-top:3px solid #1d4ed8;" onclick="switchOpsTab('view-clients')">
            <div class="ops-kpi-top">
              <div class="ops-kpi-label">Client Portfolio</div>
              <span class="ops-kpi-icon" style="background:#eff6ff;color:#1d4ed8;">🏢</span>
            </div>
            <div class="ops-kpi-val"><?=number_format(count($clients))?></div>
            <div class="ops-kpi-sub"><?=count($engagements)?> total engagements · View 360° →</div>
          </div>

          <div class="ops-kpi-modern" style="border-top:3px solid #0284c7;" onclick="switchOpsTab('view-tax')">
            <div class="ops-kpi-top">
              <div class="ops-kpi-label">Active Delivery Tickets</div>
              <span class="ops-kpi-icon" style="background:#e0f2fe;color:#0284c7;">🎫</span>
            </div>
            <div class="ops-kpi-val" style="color:#0284c7;"><?=number_format($clearedDeliveryCnt)?> <span style="font-size:13px;color:#64748b;">active</span></div>
            <div class="ops-kpi-sub"><?=$dashTotalUnassigned?> unassigned · <?=$preparingDeliveryCnt?> pre-ops</div>
          </div>

          <div class="ops-kpi-modern" style="border-top:3px solid #059669;" onclick="switchOpsTab('view-documents')">
            <div class="ops-kpi-top">
              <div class="ops-kpi-label">Delivered &amp; Archived</div>
              <span class="ops-kpi-icon" style="background:#ecfdf5;color:#059669;">📦</span>
            </div>
            <div class="ops-kpi-val" style="color:#059669;"><?=number_format($dashArchivedCnt)?> <span style="font-size:13px;color:#64748b;">(<?=$dashArchivePct?>%)</span></div>
            <div class="ops-prog-track" style="margin:6px 0 5px;height:6px;"><div class="ops-prog-fill" style="width:<?=$dashArchivePct?>%;background:#059669;"></div></div>
            <div class="ops-kpi-sub"><?=count($documents)?> files in Document Archiving →</div>
          </div>

          <div class="ops-kpi-modern" style="border-top:3px solid #dc2626;" onclick="document.getElementById('w-bottom')?.scrollIntoView({behavior:'smooth'})">
            <div class="ops-kpi-top">
              <div class="ops-kpi-label">SLA &amp; Priority Watch</div>
              <span class="ops-kpi-icon" style="background:#fef2f2;color:#dc2626;">⚡</span>
            </div>
            <div class="ops-kpi-val" style="color:#dc2626;"><?=$dashOverdueCnt?> <span style="font-size:13px;color:#64748b;">overdue</span></div>
            <div class="ops-kpi-sub"><?=$dueSoonCnt?> due in 7d · <?=$urgentCount?> urgent · <?=$qaStageCnt?> in QA</div>
          </div>
        </div>

        <!-- END-TO-END CLIENT LIFECYCLE FUNNEL -->
        <div id="w-flow" class="ops-card">
          <div class="ops-card-head">
            <div>
              <h2 class="ops-card-title">End-to-End Client Lifecycle Flow</h2>
              <p class="ops-card-sub">Live engagement handoff from Marketing → Billing → Service Delivery → Permanent Archive</p>
            </div>
            <button type="button" class="ops-btn ops-btn-sec ops-btn-sm" onclick="switchOpsTab('view-reports')">Full Analytics →</button>
          </div>
          <div class="ops-card-body">
            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(165px,1fr));gap:10px;margin-bottom:16px;">
              <div onclick="switchOpsTab('view-marketing')" style="cursor:pointer;padding:13px 14px;border-radius:10px;background:#f0fdf4;border:1.5px solid #bbf7d0;">
                <div style="font-size:10.5px;font-weight:800;color:#15803d;text-transform:uppercase;">Marketing</div>
                <div style="font-size:24px;font-weight:900;color:#0f172a;margin:4px 0 2px;"><?=$mktActiveCnt?></div>
                <div style="font-size:11px;color:#475569;">Inquiries &amp; proposals</div>
              </div>
              <div onclick="switchOpsTab('view-billing')" style="cursor:pointer;padding:13px 14px;border-radius:10px;background:#f0f9ff;border:1.5px solid #bae6fd;">
                <div style="font-size:10.5px;font-weight:800;color:#0369a1;text-transform:uppercase;">Billing &amp; SOA</div>
                <div style="font-size:24px;font-weight:900;color:#0f172a;margin:4px 0 2px;"><?=$billStageCnt?></div>
                <div style="font-size:11px;color:#475569;"><?=$unroutedBillingCnt?> pending clearance</div>
              </div>
              <div onclick="switchOpsTab('view-tax')" style="cursor:pointer;padding:13px 14px;border-radius:10px;background:#eff6ff;border:1.5px solid #bfdbfe;">
                <div style="font-size:10.5px;font-weight:800;color:#1d4ed8;text-transform:uppercase;">Active Execution</div>
                <div style="font-size:24px;font-weight:900;color:#0f172a;margin:4px 0 2px;"><?=$execStageCnt?></div>
                <div style="font-size:11px;color:#475569;">Onboarding &amp; service work</div>
              </div>
              <div onclick="switchOpsTab('view-approvals')" style="cursor:pointer;padding:13px 14px;border-radius:10px;background:#f5f3ff;border:1.5px solid #ddd6fe;">
                <div style="font-size:10.5px;font-weight:800;color:#6d28d9;text-transform:uppercase;">Quality Review</div>
                <div style="font-size:24px;font-weight:900;color:#0f172a;margin:4px 0 2px;"><?=$qaStageCnt?></div>
                <div style="font-size:11px;color:#475569;">Awaiting Team Leader QA</div>
              </div>
              <div onclick="switchOpsTab('view-documents')" style="cursor:pointer;padding:13px 14px;border-radius:10px;background:#fffbeb;border:1.5px solid #fde68a;">
                <div style="font-size:10.5px;font-weight:800;color:#b45309;text-transform:uppercase;">Delivered &amp; Archived</div>
                <div style="font-size:24px;font-weight:900;color:#0f172a;margin:4px 0 2px;"><?=$delArchCnt?></div>
                <div style="font-size:11px;color:#475569;"><?=count($documents)?> archived files</div>
              </div>
            </div>

            <!-- 3 DEDICATED SERVICE DELIVERY DEPARTMENT CARDS -->
            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:12px;">
              <?php
                $deliveryCards = [
                  ['key' => 'Audit',          'label' => 'Audit Department',  'tab' => 'view-audit',   'icon' => '🔍', 'color' => '#dc2626', 'bg' => '#fef2f2'],
                  ['key' => 'Tax Department', 'label' => 'Tax Department',    'tab' => 'view-tax',     'icon' => '⚖️', 'color' => '#ea580c', 'bg' => '#fff7ed'],
                  ['key' => 'Monthly',        'label' => 'Monthly Retainers', 'tab' => 'view-monthly', 'icon' => '📅', 'color' => '#1d4ed8', 'bg' => '#eff6ff'],
                ];
                foreach ($deliveryCards as $dc):
                  if (!ops_user_has_dept($me, $dc['key'])) continue;
                  $ds = $dashDeptStats[$dc['key']];
              ?>
                <div style="border:1px solid #e2e8f0;border-top:3px solid <?=$dc['color']?>;border-radius:12px;padding:14px 16px;background:#fff;display:flex;flex-direction:column;gap:10px;">
                  <div style="display:flex;justify-content:space-between;align-items:center;">
                    <div style="font-size:14px;font-weight:800;color:#0f172a;"><?=$dc['icon']?> <?=ops_e($dc['label'])?></div>
                    <span class="pill" style="background:<?=$dc['bg']?>;color:<?=$dc['color']?>;font-weight:800;"><?=$ds['active']?> Active Ops</span>
                  </div>
                  <div style="display:grid;grid-template-columns:repeat(4,1fr);gap:6px;text-align:center;">
                    <div style="background:#f8fafc;border-radius:8px;padding:6px 4px;"><div style="font-size:10px;color:#64748b;font-weight:700;">Onboard</div><b style="font-size:14px;color:#0f172a;"><?=$ds['onboard']?></b></div>
                    <div style="background:#f8fafc;border-radius:8px;padding:6px 4px;"><div style="font-size:10px;color:#64748b;font-weight:700;">Exec</div><b style="font-size:14px;color:#1d4ed8;"><?=$ds['exec']?></b></div>
                    <div style="background:#f8fafc;border-radius:8px;padding:6px 4px;"><div style="font-size:10px;color:#64748b;font-weight:700;">QA</div><b style="font-size:14px;color:#7c3aed;"><?=$ds['qa']?></b></div>
                    <div style="background:#f8fafc;border-radius:8px;padding:6px 4px;"><div style="font-size:10px;color:#64748b;font-weight:700;">Archived</div><b style="font-size:14px;color:#15803d;"><?=$ds['archived']?></b></div>
                  </div>
                  <div style="display:flex;justify-content:space-between;align-items:center;font-size:11.5px;color:#64748b;padding-top:6px;border-top:1px solid #f1f5f9;">
                    <span>
                      Pre-Ops: <b><?=$ds['preops']?></b> &bull;
                      Unassigned: <b style="color:<?=$ds['unassigned']>0?'#d97706':'#15803d'?>;"><?=$ds['unassigned']?></b>
                    </span>
                    <button type="button" class="ops-btn ops-btn-sky ops-btn-sm" onclick="switchOpsTab('<?=ops_e($dc['tab'])?>')">Open Queue →</button>
                  </div>
                </div>
              <?php endforeach; ?>
            </div>
          </div>
        </div>

        <!-- BOTTOM 2-COLUMN COMMAND SPLIT: PRIORITY TICKETS + TEAM WORKLOAD -->
        <div id="w-bottom" class="ops-dash-split">
          <div class="ops-card" style="margin-bottom:0;">
            <div class="ops-card-head">
              <div>
                <h2 class="ops-card-title">Priority Ticket Queue (Top 8)</h2>
                <p class="ops-card-sub">Overdue, urgent &amp; active service delivery tickets needing attention</p>
              </div>
              <button type="button" class="ops-btn ops-btn-sec ops-btn-sm" onclick="openOpsModal('approvalModal')">+ Request Approval</button>
            </div>
            <div class="ops-table-wrap">
              <table class="ops-table" style="min-width:520px;">
                <thead><tr><th>Ticket &amp; Client</th><th>Service &amp; Stage</th><th>SLA / Priority</th><th>Action</th></tr></thead>
                <tbody>
                  <?php
                    $prioQueue = array_values(array_filter($engagements, function($eg) use ($me) {
                      if (!ops_user_has_dept($me, $eg['service_line']) && !ops_user_has_dept($me, 'Marketing') && !ops_user_has_dept($me, 'Billing')) return false;
                      return (int)$eg['stage_no'] < 12;
                    }));
                    usort($prioQueue, function($a, $b) use ($dashToday) {
                      $aClr = ((int)$a['stage_no'] >= 8 || !empty($a['dp_waived'])) ? 0 : 1;
                      $bClr = ((int)$b['stage_no'] >= 8 || !empty($b['dp_waived'])) ? 0 : 1;
                      if ($aClr !== $bClr) return $aClr <=> $bClr;
                      $aOv = (!empty($a['due_date']) && (string)$a['due_date'] < $dashToday) ? 0 : 1;
                      $bOv = (!empty($b['due_date']) && (string)$b['due_date'] < $dashToday) ? 0 : 1;
                      if ($aOv !== $bOv) return $aOv <=> $bOv;
                      $aUrg = (strtoupper((string)$a['priority_tag']) === 'URGENT') ? 0 : 1;
                      $bUrg = (strtoupper((string)$b['priority_tag']) === 'URGENT') ? 0 : 1;
                      if ($aUrg !== $bUrg) return $aUrg <=> $bUrg;
                      return strcmp((string)($a['due_date'] ?: '9999-12-31'), (string)($b['due_date'] ?: '9999-12-31'));
                    });
                    $prioQueue = array_slice($prioQueue, 0, 8);
                    if (empty($prioQueue)):
                  ?>
                    <tr><td colspan="4" style="text-align:center;padding:24px;color:#64748b;">All engagements are completed and archived.</td></tr>
                  <?php else: foreach ($prioQueue as $eg):
                    $sn = (int)$eg['stage_no'];
                    $stInfo = OPS_STAGES[$sn] ?? ['label' => 'Active', 'color' => '#1d4ed8'];
                    $tktBadge = !empty($eg['ops_ticket_no']) ? $eg['ops_ticket_no'] : $eg['ref_no'];
                    $dueY = trim((string)($eg['due_date'] ?? ''));
                    $isOv = ($dueY !== '' && $dueY < $dashToday);
                  ?>
                    <tr data-search="<?=ops_e($tktBadge.' '.$eg['client_name'].' '.$eg['title'].' '.$eg['service_line'].' '.$eg['priority_tag'])?>">
                      <td>
                        <div style="font-size:11px;font-weight:800;color:#1d4ed8;"><?=ops_e($tktBadge)?></div>
                        <a href="#" onclick="event.preventDefault();openClient360(<?=(int)$eg['client_id']?>)" style="font-weight:800;color:#0f172a;text-decoration:none;"><?=ops_e($eg['client_name'])?></a>
                        <div style="font-size:11.5px;color:#64748b;"><?=ops_e($eg['title'])?></div>
                      </td>
                      <td>
                        <?=ops_svc_pill($eg['service_line'])?>
                        <div style="font-size:11px;font-weight:700;color:<?=ops_e($stInfo['color'])?>;margin-top:2px;"><?=ops_e($stInfo['label'])?></div>
                      </td>
                      <td style="white-space:nowrap;">
                        <?=ops_tag_pill($eg['priority_tag'])?>
                        <?php if ($isOv): ?>
                          <div style="font-size:10.5px;color:#dc2626;font-weight:800;margin-top:3px;">🔴 Overdue</div>
                        <?php elseif ($dueY !== ''): ?>
                          <div style="font-size:10.5px;color:#64748b;margin-top:3px;">Due <?=ops_e(date('M j', strtotime($dueY)))?></div>
                        <?php endif; ?>
                      </td>
                      <td style="white-space:nowrap;">
                        <button type="button" class="ops-btn ops-btn-primary ops-btn-sm" onclick="openTicket360(<?=(int)$eg['id']?>)">🎫 Ticket 360°</button>
                      </td>
                    </tr>
                  <?php endforeach; endif; ?>
                </tbody>
              </table>
            </div>
          </div>

          <div class="ops-card" style="margin-bottom:0;">
            <div class="ops-card-head">
              <div>
                <h2 class="ops-card-title">Team Workload &amp; Ownership</h2>
                <p class="ops-card-sub">Live ticket distribution across active HRIS staff</p>
              </div>
              <div style="display:flex;gap:6px;align-items:center;">
                <select id="accDeptFilter" onchange="filterResourceAccomplishments()" style="padding:5px 8px;border-radius:7px;border:1px solid #cbd5e1;font-size:11.5px;font-weight:700;">
                  <option value="">All Depts</option>
                  <option value="Audit">Audit</option>
                  <option value="Tax Department">Tax Dept</option>
                  <option value="Monthly">Monthly</option>
                </select>
                <button type="button" class="ops-btn ops-btn-sec ops-btn-sm" id="toggleAllStaffBtn" onclick="toggleShowAllResources()">Show All</button>
              </div>
            </div>
            <div class="ops-table-wrap">
              <table class="ops-table" id="opsResourceAccTable" style="min-width:400px;">
                <thead><tr><th>Team Member</th><th style="text-align:center;">Active</th><th style="text-align:center;">In QA</th><th style="text-align:center;">Archived</th></tr></thead>
                <tbody>
                  <?php foreach ($dashStaffLoad as $slRow):
                    $hasLoad = ($slRow['active'] + $slRow['qa'] + $slRow['archived']) > 0;
                  ?>
                    <tr data-hasload="<?=$hasLoad?'1':'0'?>" data-depts="<?=ops_e(implode('|', $slRow['depts']))?>" data-search="<?=ops_e($slRow['name'].' '.$slRow['role'])?>" style="<?=$hasLoad?'':'display:none;'?>">
                      <td><b><?=ops_e($slRow['name'])?></b><br><small style="color:#64748b;"><?=ops_e($slRow['role'])?></small></td>
                      <td style="text-align:center;"><span class="pill pill-normal" style="font-weight:800;"><?=$slRow['active']?></span></td>
                      <td style="text-align:center;"><span class="pill pill-purple" style="font-weight:800;"><?=$slRow['qa']?></span></td>
                      <td style="text-align:center;"><span class="pill pill-green" style="font-weight:800;"><?=$slRow['archived']?></span></td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          </div>
        </div>
      </section>

      <!-- ============================================================ -->
      <!-- 2. APPROVAL CENTER                                           -->
      <!-- ============================================================ -->
      <section class="ops-view" id="view-approvals">
        <div class="ops-card">
          <div class="ops-card-head">
            <div>
              <h2 class="ops-card-title">Approval Center (Consolidated Firm Approvals)</h2>
              <p class="ops-card-sub">Down Payment Waivers, Team Leader Quality Review Sign-Offs, Proposal &amp; Scope Approvals</p>
            </div>
            <button type="button" class="ops-btn ops-btn-primary" onclick="openOpsModal('approvalModal')">+ Submit Approval Request</button>
          </div>
          <div class="ops-table-wrap">
            <table class="ops-table">
              <thead><tr><th>Type / Dept</th><th>Title &amp; Details</th><th>Client / Ref</th><th>Amount</th><th>Requested By</th><th>Status</th><th>Decision</th></tr></thead>
              <tbody>
                <?php if (empty($approvals)): ?>
                  <tr><td colspan="7" style="text-align:center;padding:24px;color:#64748b;">No approval requests yet.</td></tr>
                <?php else: foreach ($approvals as $ap):
                  $stCls = $ap['status']==='Approved'?'pill-green':($ap['status']==='Rejected'?'pill-urgent':($ap['status']==='Revision Requested'?'pill-topass':'pill-purple'));
                ?>
                  <tr data-search="<?=ops_e($ap['approval_type'].' '.$ap['title'].' '.$ap['client_name'].' '.$ap['requested_by_name'].' '.$ap['status'])?>">
                    <td><b><?=ops_e($ap['approval_type'])?></b><br><small style="color:#64748b;"><?=ops_e($ap['department'])?></small></td>
                    <td style="max-width:340px;"><b><?=ops_e($ap['title'])?></b><div style="font-size:11.5px;color:#475569;margin-top:2px;"><?=ops_e($ap['details'])?></div><?php if (!empty($ap['decision_remarks'])): ?><div style="font-size:11px;color:#0369a1;margin-top:3px;"><b>Remarks:</b> <?=ops_e($ap['decision_remarks'])?></div><?php endif; ?></td>
                    <td><?=ops_e($ap['client_name'] ?: '—')?><br><small style="color:#64748b;"><?=ops_e($ap['ref_no'] ?: '')?></small></td>
                    <td style="font-weight:700;"><?=(float)$ap['amount']>0?'₱'.number_format((float)$ap['amount'],2):'—'?></td>
                    <td><?=ops_e($ap['requested_by_name'])?><br><small style="color:#64748b;"><?=ops_e(date('M j, g:i A', strtotime((string)$ap['created_at'])))?></small></td>
                    <td><span class="pill <?=$stCls?>"><?=ops_e($ap['status'])?></span><?php if (!empty($ap['decided_by_name'])): ?><div style="font-size:10.5px;color:#64748b;margin-top:2px;">by <?=ops_e($ap['decided_by_name'])?></div><?php endif; ?></td>
                    <td style="white-space:nowrap;">
                      <?php if ($ap['status'] === 'Pending' && ($me['can_approve'] || $me['is_exec'])): ?>
                        <button type="button" class="ops-btn ops-btn-green ops-btn-sm" onclick="decideApproval(<?=(int)$ap['id']?>, 'Approved')">✓ Approve</button>
                        <button type="button" class="ops-btn ops-btn-amber ops-btn-sm" onclick="decideApproval(<?=(int)$ap['id']?>, 'Revision Requested')">Revise</button>
                        <button type="button" class="ops-btn ops-btn-red ops-btn-sm" onclick="decideApproval(<?=(int)$ap['id']?>, 'Rejected')">Reject</button>
                      <?php else: ?>
                        <span style="font-size:11.5px;color:#94a3b8;"><?=$ap['status']==='Pending'?'Awaiting Approver':'Closed'?></span>
                      <?php endif; ?>
                    </td>
                  </tr>
                <?php endforeach; endif; ?>
              </tbody>
            </table>
          </div>
        </div>
      </section>

      <!-- ============================================================ -->
      <!-- 3. CLIENT PORTFOLIO (SERVICES & STATUS FOCUSED + 360° VIEW)  -->
      <!-- ============================================================ -->
      <section class="ops-view" id="view-clients">
        <div class="ops-card">
          <div class="ops-card-head">
            <div>
              <h2 class="ops-card-title">Client Portfolio — Availed Services &amp; Live Status (<?=count($clients)?> Clients)</h2>
              <p class="ops-card-sub">View every client's active accounting services, current workflow stage, billing status, and full 360° transaction history</p>
            </div>
            <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
              <input type="text" id="clientPortfolioSearch" oninput="filterClientPortfolio()" placeholder="🔍 Intelligent Search: client, code, TIN, RDO, contact, service..." style="min-width:260px;padding:7px 11px;border-radius:8px;border:1.5px solid #93c5fd;font-size:12px;font-weight:600;">
              <select id="clientFilterSvc" onchange="filterClientPortfolio()" style="padding:7px 10px;border-radius:8px;border:1px solid #cbd5e1;font-size:12px;font-weight:700;">
                <option value="">All Service Lines</option>
                <option value="Audit">Audit</option>
                <option value="Tax Department">Tax Department</option>
                <option value="SEC">SEC</option>
                <option value="BIR LOA">BIR LOA</option>
                <option value="Monthly">Monthly</option>
                <option value="NONE">No Active Service</option>
              </select>
              <select id="clientFilterStatus" onchange="filterClientPortfolio()" style="padding:7px 10px;border-radius:8px;border:1px solid #cbd5e1;font-size:12px;font-weight:700;">
                <option value="">All Statuses</option>
                <option value="Active">Active</option>
                <option value="New Inquiry">New Inquiry</option>
                <option value="Onboarding">Onboarding</option>
                <option value="Pending Approval">Pending Approval</option>
                <option value="Needs Review">Needs Review</option>
                <option value="Declined">Declined</option>
              </select>
              <button type="button" class="ops-btn ops-btn-primary" onclick="openClientModal()">+ Add Client</button>
              <button type="button" class="ops-btn ops-btn-sec" onclick="openOpsModal('importClientsModal')">📥 Import CSV</button>
            </div>
          </div>
          <div class="ops-table-wrap">
            <table class="ops-table" id="opsClientsTable">
              <thead><tr><th>Action</th><th>Client / Entity</th><th>Availed Services &amp; Live Status</th><th>TIN / RDO &amp; Contact</th><th>Retainer / Terms</th><th>Account Status</th></tr></thead>
              <tbody>
                <?php if (empty($clients)): ?>
                  <tr>
                    <td colspan="6" style="text-align:center;padding:36px 20px;color:#64748b;">
                      <div style="font-size:15px;font-weight:800;color:#0f172a;margin-bottom:6px;">No clients in portfolio yet</div>
                      <div style="font-size:12.5px;margin-bottom:14px;">Add your first client manually or import an existing client list via CSV.</div>
                      <div style="display:inline-flex;gap:8px;flex-wrap:wrap;justify-content:center;">
                        <button type="button" class="ops-btn ops-btn-primary" onclick="openClientModal()">+ Add Client</button>
                        <button type="button" class="ops-btn ops-btn-sec" onclick="openOpsModal('importClientsModal')">📥 Import CSV</button>
                      </div>
                    </td>
                  </tr>
                <?php endif; ?>
                <?php foreach ($clients as $cl):
                  $cSvcs = $clientServicesMap[(int)$cl['id']] ?? [];
                  $svcKeys = array_values(array_unique(array_map(fn($x) => (string)$x['service_line'], $cSvcs)));
                ?>
                  <tr data-services="<?=ops_e(empty($svcKeys) ? 'NONE' : implode('|', $svcKeys))?>" data-status="<?=ops_e($cl['status'])?>" data-search="<?=ops_e($cl['client_code'].' '.$cl['name'].' '.$cl['tin'].' '.$cl['rdo_code'].' '.$cl['contact_person'].' '.implode(' ', $svcKeys))?>">
                    <td style="white-space:nowrap;">
                      <button type="button" class="ops-btn ops-btn-sky ops-btn-sm" onclick="openClient360(<?=(int)$cl['id']?>)">360° View</button>
                    </td>
                    <td>
                      <a href="#" onclick="event.preventDefault();openClient360(<?=(int)$cl['id']?>)" style="font-weight:800;color:#0f172a;text-decoration:none;"><?=ops_e($cl['name'])?></a>
                      <div style="font-size:11px;color:#64748b;"><b><?=ops_e($cl['client_code'])?></b> · <?=ops_e($cl['business_type'])?> · TL: <?=ops_e($cl['tl_name'])?></div>
                    </td>
                    <td style="min-width:250px;">
                      <?php if (empty($cSvcs)): ?>
                        <span style="font-size:11.5px;color:#94a3b8;">No active services yet</span>
                      <?php else: ?>
                        <div style="display:flex;flex-direction:column;gap:5px;align-items:flex-start;">
                        <?php foreach ($cSvcs as $cs):
                          $stInfo = OPS_STAGES[(int)$cs['stage_no']] ?? ['label' => 'Active', 'color' => '#1d4ed8'];
                        ?>
                          <div class="ops-svc-chip" style="margin:0;" title="<?=ops_e($cs['title'])?>">
                            <span class="dot" style="background:<?=ops_e($stInfo['color'])?>;"></span>
                            <span><?=ops_e($cs['service_line'])?></span>
                            <span style="color:#64748b;font-weight:600;">· <?=ops_e($stInfo['label'])?></span>
                            <span style="color:<?=$cs['billing_status']==='Fully Paid'?'#15803d':'#d97706'?>;">(<?=ops_e($cs['billing_status'])?>)</span>
                            <?php if (!empty($cs['is_recurring'])): ?><span title="Monthly Recurring">🔁</span><?php endif; ?>
                          </div>
                        <?php endforeach; ?>
                        </div>
                      <?php endif; ?>
                    </td>
                    <td>
                      <div style="font-size:12px;font-weight:600;"><?=ops_e($cl['tin'] ?: '—')?> <?=ops_e($cl['rdo_code'] ? '· ' . $cl['rdo_code'] : '')?></div>
                      <small style="color:#64748b;"><?=ops_e($cl['contact_person'] ?: '—')?></small>
                    </td>
                    <td><b>₱<?=number_format((float)$cl['retainer_amount'], 2)?></b><br><small style="color:#64748b;"><?=ops_e($cl['billing_terms'])?></small></td>
                    <td><span class="pill <?=$cl['status']==='Active'?'pill-green':'pill-topass'?>"><?=ops_e($cl['status'])?></span></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>
      </section>

      <!-- ============================================================ -->
      <!-- 4. DOCUMENT ARCHIVING — PER-CLIENT 360° & ALL FILES VAULT    -->
      <!-- ============================================================ -->
      <?php
        $docsByClientId = [];
        foreach ($documents as $dRow) {
            $cid = (int)($dRow['client_id'] ?? 0);
            $docsByClientId[$cid][] = $dRow;
        }
        $engsByClientId = [];
        foreach ($engagements as $egRow) {
            $engsByClientId[(int)$egRow['client_id']][] = $egRow;
        }
        $billByClientId = [];
        foreach ($billingRows as $bRow) {
            $cid = (int)$bRow['client_id'];
            if (!isset($billByClientId[$cid])) $billByClientId[$cid] = ['billed' => 0.0, 'paid' => 0.0];
            $billByClientId[$cid]['billed'] += (float)($bRow['total_fee'] ?? 0);
            $billByClientId[$cid]['paid']   += (float)($bRow['amount_paid'] ?? 0);
        }
      ?>
      <section class="ops-view" id="view-documents">
        <div class="ops-card">
          <div class="ops-card-head">
            <div>
              <h2 class="ops-card-title">Document Archiving — Per-Client 360° Vault (<?=count($documents)?> Files · <?=count($clients)?> Clients)</h2>
              <p class="ops-card-sub">Organized per client with Availed Services, Live Ticket Status, Account Status, and consolidated archive across all portals</p>
            </div>
            <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
              <div style="display:inline-flex;background:#F1F5F9;border:1px solid #CBD5E1;border-radius:8px;padding:2px;">
                <button type="button" id="docModeClientBtn" class="ops-btn ops-btn-primary ops-btn-sm" onclick="toggleDocViewMode('client')" style="border:none;">Per-Client 360°</button>
                <button type="button" id="docModeFlatBtn" class="ops-btn ops-btn-sec ops-btn-sm" onclick="toggleDocViewMode('flat')" style="border:none;background:transparent;">All Files Table</button>
              </div>
              <button type="button" class="ops-btn ops-btn-primary" onclick="openOpsModal('docModal')">+ Upload / Link Document</button>
            </div>
          </div>

          <!-- Per-Client 360° Archive Cards (Default View — Optimized Compact Vault) -->
          <?php
            $vaultClients = $clients;
            usort($vaultClients, function ($a, $b) use ($docsByClientId) {
                $ca = count($docsByClientId[(int)$a['id']] ?? []);
                $cb = count($docsByClientId[(int)$b['id']] ?? []);
                if ($cb !== $ca) return $cb <=> $ca;
                return strcasecmp((string)$a['name'], (string)$b['name']);
            });
            $clientsWithFilesCount = 0;
            foreach ($vaultClients as $vc) {
                if (!empty($docsByClientId[(int)$vc['id']])) $clientsWithFilesCount++;
            }
            $clientsNoFilesCount = count($vaultClients) - $clientsWithFilesCount;
          ?>
          <div id="docPerClientWrap">
            <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-bottom:12px;padding:10px 12px;background:#F8FAFC;border:1px solid #E2E8F0;border-radius:10px;">
              <input type="text" id="docClientSearch" oninput="filterClientArchiveCards()" placeholder="🔍 Search client, code, TIN, service, ticket, or document title..." style="flex:1;min-width:220px;padding:7px 11px;border-radius:8px;border:1px solid #CBD5E1;font-size:12.5px;background:#FFFFFF;">
              <select id="docClientFilesFilter" onchange="filterClientArchiveCards()" style="padding:7px 10px;border-radius:8px;border:1px solid #CBD5E1;font-size:12px;font-weight:700;background:#FFFFFF;">
                <option value="all">All Clients (<?=count($vaultClients)?>)</option>
                <option value="with_files">📁 With Files Only (<?=$clientsWithFilesCount?>)</option>
                <option value="no_files">Empty Vaults (<?=$clientsNoFilesCount?>)</option>
              </select>
              <select id="docClientStatusFilter" onchange="filterClientArchiveCards()" style="padding:7px 10px;border-radius:8px;border:1px solid #CBD5E1;font-size:12px;font-weight:700;background:#FFFFFF;">
                <option value="">All Account Statuses</option>
                <option value="paid">Fully Paid</option>
                <option value="balance">Balance Due</option>
                <option value="pending">Pending Billing</option>
              </select>
              <button type="button" id="docToggleAllBtn" class="ops-btn ops-btn-sec ops-btn-sm" onclick="toggleAllDocDrawers()">Expand All ▾</button>
              <span id="docVaultCountBadge" style="font-size:11.5px;font-weight:700;color:#475569;white-space:nowrap;">Showing <?=count($vaultClients)?> of <?=count($vaultClients)?></span>
            </div>

            <div style="display:flex;flex-direction:column;gap:8px;" id="docClientCardsList">
              <?php if (empty($vaultClients)): ?>
                <div style="text-align:center;padding:26px;color:#64748b;">No clients registered yet.</div>
              <?php else: foreach ($vaultClients as $cl):
                $cid = (int)$cl['id'];
                $cDocs = $docsByClientId[$cid] ?? [];
                $docCnt = count($cDocs);
                $cEngs = $engsByClientId[$cid] ?? [];
                $cBill = $billByClientId[$cid] ?? ['billed' => 0.0, 'paid' => 0.0];
                $cBal  = max(0.0, $cBill['billed'] - $cBill['paid']);
                if ($cBill['billed'] <= 0) {
                    $acctKey = 'pending'; $acctLbl = 'Pending Billing'; $acctPill = 'pill-park';
                } elseif ($cBal <= 0.01) {
                    $acctKey = 'paid'; $acctLbl = 'Paid / Settled'; $acctPill = 'pill-green';
                } else {
                    $acctKey = 'balance'; $acctLbl = 'Balance: ₱' . number_format($cBal, 2); $acctPill = 'pill-urgent';
                }
                $clStatus = (string)($cl['status'] ?? 'Active');
                $docTitlesBlob = implode(' ', array_map(fn($d) => ($d['title'] ?? '').' '.($d['category'] ?? '').' '.($d['source'] ?? ''), $cDocs));
                $searchBlob = $cl['name'].' '.$cl['client_code'].' '.($cl['tin'] ?? '').' '.$acctLbl.' '.implode(' ', array_map(fn($e) => ($e['ops_ticket_no'] ?? '').' '.$e['title'].' '.$e['service_line'], $cEngs)).' '.$docTitlesBlob;
              ?>
                <div class="doc-client-card" data-acct="<?=$acctKey?>" data-has-files="<?=$docCnt > 0 ? '1' : '0'?>" data-search="<?=ops_e(strtolower($searchBlob))?>" style="border:1px solid #E2E8F0;border-left:3.5px solid <?=$docCnt > 0 ? '#2563EB' : '#CBD5E1'?>;border-radius:10px;background:#FFFFFF;overflow:hidden;">
                  <div style="padding:10px 14px;background:<?=$docCnt > 0 ? '#FFFFFF' : '#F8FAFC'?>;display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;">
                    <div style="min-width:220px;flex:1;">
                      <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
                        <a href="#" onclick="event.preventDefault();openClient360(<?=$cid?>)" style="font-size:14px;font-weight:800;color:#0F172A;text-decoration:none;"><?=ops_e($cl['name'])?></a>
                        <span class="pill pill-normal" style="font-size:10.5px;"><?=ops_e($cl['client_code'])?></span>
                        <span class="pill <?=$clStatus==='Active'?'pill-green':'pill-topass'?>" style="font-size:10.5px;"><?=ops_e($clStatus)?></span>
                        <span class="pill <?=$acctPill?>" style="font-size:10.5px;"><?=ops_e($acctLbl)?></span>
                      </div>
                      <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-top:4px;font-size:11px;color:#64748B;">
                        <span>TIN: <b><?=ops_e($cl['tin'] ?: '—')?></b></span>
                        <span>&bull;</span>
                        <span>TL: <b><?=ops_e($cl['tl_name'] ?: 'Unassigned')?></b></span>
                        <?php if (!empty($cEngs)): ?>
                          <span>&bull;</span>
                          <?php foreach (array_slice($cEngs, 0, 2) as $ce):
                            $ceSt = OPS_STAGES[(int)$ce['stage_no']] ?? ['label' => 'Active', 'color' => '#334155'];
                            $ceTkt = !empty($ce['ops_ticket_no']) ? $ce['ops_ticket_no'] : $ce['ref_no'];
                          ?>
                            <button type="button" onclick="openTicket360(<?=(int)$ce['id']?>)" style="display:inline-flex;align-items:center;gap:4px;background:#F8FAFC;border:1px solid #CBD5E1;border-radius:6px;padding:2px 7px;font-size:11px;cursor:pointer;color:#0F172A;" title="Open 360° Ticket View">
                              <span style="font-weight:800;color:#1D4ED8;"><?=ops_e($ceTkt)?></span>
                              <span style="max-width:200px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;"><?=ops_e($ce['title'])?></span>
                              <span style="background:<?=ops_e($ceSt['color'])?>18;color:<?=ops_e($ceSt['color'])?>;font-size:9.5px;font-weight:700;padding:1px 5px;border-radius:999px;"><?=ops_e($ceSt['label'])?></span>
                            </button>
                          <?php endforeach; ?>
                          <?php if (count($cEngs) > 2): ?>
                            <button type="button" onclick="openClient360(<?=$cid?>)" style="background:#EFF6FF;border:1px solid #BFDBFE;color:#1D4ED8;border-radius:6px;padding:2px 7px;font-size:10.5px;font-weight:700;cursor:pointer;">+<?=count($cEngs)-2?> more</button>
                          <?php endif; ?>
                        <?php endif; ?>
                      </div>
                    </div>
                    <div style="display:flex;gap:5px;flex-wrap:wrap;align-items:center;flex-shrink:0;">
                      <button type="button" class="ops-btn ops-btn-sec ops-btn-sm" onclick="openClient360(<?=$cid?>)" title="Open Client 360° Profile">360°</button>
                      <button type="button" class="ops-btn ops-btn-primary ops-btn-sm" onclick="openDocModalForClient(<?=$cid?>)">+ Upload</button>
                      <button type="button" class="ops-btn <?=$docCnt > 0 ? 'ops-btn-sky' : 'ops-btn-sec'?> ops-btn-sm doc-drawer-btn" onclick="toggleClientDocDrawer(<?=$cid?>, this)">📁 Files (<?=$docCnt?>) ▾</button>
                    </div>
                  </div>

                  <div id="clDocsBody_<?=$cid?>" class="doc-drawer-body" style="display:none;border-top:1px solid #E2E8F0;background:#F8FAFC;">
                    <?php if (empty($cDocs)): ?>
                      <div style="padding:12px 16px;font-size:12px;color:#64748B;">No files archived for this client yet. Click <b>+ Upload</b> to add contracts, BIR filings, SOAs, or Drive links.</div>
                    <?php else: ?>
                      <div class="ops-table-wrap">
                        <table class="ops-table" style="margin:0;font-size:12px;">
                          <thead><tr><th style="padding:7px 12px;">Document Title</th><th style="padding:7px 10px;">Source</th><th style="padding:7px 10px;">Category</th><th style="padding:7px 10px;">Service</th><th style="padding:7px 10px;">Period</th><th style="padding:7px 10px;">Uploaded</th><th style="padding:7px 12px;">Action</th></tr></thead>
                          <tbody>
                            <?php foreach ($cDocs as $cd):
                              $sCls = $cd['source']==='Billing & SOA' ? 'pill-green' : ($cd['source']==='Marketing Portal' ? 'pill-purple' : 'pill-normal');
                              $dTs = !empty($cd['created_at']) ? strtotime((string)$cd['created_at']) : false;
                            ?>
                              <tr style="background:#FFFFFF;">
                                <td style="padding:7px 12px;"><b><?=ops_e($cd['title'])?></b><?php if (!empty($cd['notes'])): ?><div style="font-size:10.5px;color:#64748b;"><?=ops_e($cd['notes'])?></div><?php endif; ?></td>
                                <td style="padding:7px 10px;"><span class="pill <?=$sCls?>" style="font-size:10.5px;"><?=ops_e($cd['source'])?></span></td>
                                <td style="padding:7px 10px;"><span class="pill pill-park" style="font-size:10.5px;"><?=ops_e($cd['category'])?></span></td>
                                <td style="padding:7px 10px;"><?=ops_svc_pill($cd['service_line'])?></td>
                                <td style="padding:7px 10px;"><?=ops_e($cd['tax_period'] ?: '—')?></td>
                                <td style="padding:7px 10px;white-space:nowrap;font-size:11px;"><?= $dTs ? date('M j, Y', $dTs) : '—' ?> <small style="color:#64748B;">· <?=ops_e($cd['uploaded_by'])?></small></td>
                                <td style="padding:7px 12px;white-space:nowrap;">
                                  <a class="ops-btn ops-btn-sky ops-btn-sm" href="<?=ops_e($cd['url'])?>" target="_blank">Open ↗</a>
                                  <?php if (!empty($cd['can_delete']) && !empty($cd['id'])): ?>
                                    <button type="button" class="ops-btn ops-btn-red ops-btn-sm" onclick="deleteOpsDoc(<?=(int)$cd['id']?>)">Delete</button>
                                  <?php endif; ?>
                                </td>
                              </tr>
                            <?php endforeach; ?>
                          </tbody>
                        </table>
                      </div>
                    <?php endif; ?>
                  </div>
                </div>
              <?php endforeach; endif; ?>
            </div>
          </div>

          <!-- All Files Flat Table View (Toggleable) -->
          <div id="docFlatTableWrap" style="display:none;">
            <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-bottom:12px;">
              <select id="docFilterSource" onchange="filterConsolidatedDocs()" style="padding:7px 10px;border-radius:8px;border:1px solid #cbd5e1;font-size:12px;font-weight:700;">
                <option value="">All Portals</option>
                <option value="Operations Vault">Operations Vault</option>
                <option value="Marketing Portal">Marketing Portal</option>
                <option value="Billing & SOA">Billing &amp; SOA</option>
              </select>
              <select id="docFilterService" onchange="filterConsolidatedDocs()" style="padding:7px 10px;border-radius:8px;border:1px solid #cbd5e1;font-size:12px;font-weight:700;">
                <option value="">All Services</option>
                <option value="Audit">Audit</option>
                <option value="Tax Department">Tax Department</option>
                <option value="Monthly">Monthly</option>
              </select>
            </div>
            <div class="ops-table-wrap">
              <table class="ops-table" id="opsDocsTable">
                <thead><tr><th>Client</th><th>Document Title</th><th>Source Portal</th><th>Category</th><th>Service Line</th><th>Period</th><th>Uploaded (Date &amp; Time)</th><th>Actions</th></tr></thead>
                <tbody>
                  <?php if (empty($documents)): ?>
                    <tr><td colspan="8" style="text-align:center;padding:24px;color:#64748b;">No documents archived yet.</td></tr>
                  <?php else: foreach ($documents as $doc):
                    $srcCls = $doc['source']==='Billing & SOA' ? 'pill-green' : ($doc['source']==='Marketing Portal' ? 'pill-purple' : 'pill-normal');
                    $docTs = !empty($doc['created_at']) ? strtotime((string)$doc['created_at']) : false;
                    $docDateLbl = $docTs ? date('M j, Y', $docTs) : '—';
                    $docTimeLbl = $docTs ? date('g:i A', $docTs) : '';
                  ?>
                    <tr data-source="<?=ops_e($doc['source'])?>" data-service="<?=ops_e($doc['service_line'])?>" data-search="<?=ops_e($doc['client_name'].' '.$doc['title'].' '.$doc['source'].' '.$doc['category'].' '.$doc['service_line'].' '.$doc['tax_period'].' '.$doc['uploaded_by'].' '.$docDateLbl)?>">
                      <td>
                        <?php if (!empty($doc['client_id'])): ?>
                          <a href="#" onclick="event.preventDefault();openClient360(<?=(int)$doc['client_id']?>)" style="font-weight:800;color:#1d4ed8;text-decoration:none;"><?=ops_e($doc['client_name'])?></a>
                        <?php else: ?>
                          <b style="color:#0f172a;"><?=ops_e($doc['client_name'])?></b>
                        <?php endif; ?>
                      </td>
                      <td><b><?=ops_e($doc['title'])?></b><?php if (!empty($doc['notes'])): ?><div style="font-size:11px;color:#64748b;"><?=ops_e($doc['notes'])?></div><?php endif; ?></td>
                      <td><span class="pill <?=$srcCls?>"><?=ops_e($doc['source'])?></span></td>
                      <td><span class="pill pill-park"><?=ops_e($doc['category'])?></span></td>
                      <td><?=ops_svc_pill($doc['service_line'])?></td>
                      <td><?=ops_e($doc['tax_period'] ?: '—')?></td>
                      <td style="white-space:nowrap;">
                        <div style="font-weight:700;color:#0f172a;"><?=$docDateLbl?><?=$docTimeLbl ? ' · <span style="color:#1d4ed8;">'.$docTimeLbl.'</span>' : ''?></div>
                        <small style="color:#64748b;"><?=ops_e($doc['uploaded_by'])?></small>
                      </td>
                      <td style="white-space:nowrap;">
                        <a class="ops-btn ops-btn-sky ops-btn-sm" href="<?=ops_e($doc['url'])?>" target="_blank">Open ↗</a>
                        <?php if (!empty($doc['can_delete']) && !empty($doc['id'])): ?>
                          <button type="button" class="ops-btn ops-btn-red ops-btn-sm" onclick="deleteOpsDoc(<?=(int)$doc['id']?>)">Delete</button>
                        <?php endif; ?>
                      </td>
                    </tr>
                  <?php endforeach; endif; ?>
                </tbody>
              </table>
            </div>
          </div>
        </div>
      </section>

      <!-- ============================================================ -->
      <!-- 5. MARKETING & PIPELINE (SYNCED + SECONDARY PORTAL LINK)     -->
      <!-- ============================================================ -->
      <?php if (ops_user_has_dept($me, 'Marketing')): ?>
      <section class="ops-view" id="view-marketing">
        <div class="ops-card">
          <div class="ops-card-head">
            <div>
              <h2 class="ops-card-title">Marketing &amp; Proposal Pipeline (Live-Synced)</h2>
              <p class="ops-card-sub">Identify Nature of Business (<b>Audit</b>, <b>Tax Department</b>, or <b>Monthly</b>). Marking a proposal <b>Engaged</b> automatically forwards it to <b>Billing &amp; SOA</b>.</p>
            </div>
            <div style="display:flex;gap:8px;flex-wrap:wrap;">
              <a class="ops-btn ops-btn-primary" href="../CRM_and_Proposal_Pipeline/index.php" target="_blank">+ Create Proposal in Marketing Portal ↗</a>
            </div>
          </div>
          <div class="ops-table-wrap">
            <table class="ops-table">
              <thead><tr><th>Ref</th><th>Client &amp; Proposal</th><th>Nature / Service Line</th><th>Type</th><th>Workflow Stage</th><th>Proposed Fee</th><th>Action</th></tr></thead>
              <tbody>
                <?php $mktEngs = array_values(array_filter($engagements, fn($e) => (int)$e['stage_no'] <= 5));
                if (empty($mktEngs)): ?>
                  <tr><td colspan="7" style="text-align:center;padding:24px;color:#64748b;">All proposals have already been endorsed to Billing &amp; Operations.</td></tr>
                <?php else: foreach ($mktEngs as $eg):
                  $sn = (int)$eg['stage_no'];
                  $nextSn = $sn >= 4 ? 5 : ($sn + 1);
                  $btnLbl = $sn >= 4 ? 'Mark Engaged → Billing' : ('Advance to ' . (OPS_STAGES[$nextSn]['label'] ?? 'Next') . ' →');
                ?>
                  <tr data-search="<?=ops_e($eg['ref_no'].' '.$eg['client_name'].' '.$eg['title'].' '.$eg['service_line'])?>">
                    <td><b><?=ops_e($eg['ref_no'])?></b></td>
                    <td><b><?=ops_e($eg['client_name'])?></b><br><small><?=ops_e($eg['title'])?></small></td>
                    <td><?=ops_svc_pill($eg['service_line'])?></td>
                    <td><?=ops_e($eg['engagement_type'])?></td>
                    <td><span class="pill pill-normal"><?=ops_e(OPS_STAGES[$sn]['label'])?></span></td>
                    <td style="font-weight:800;">₱<?=number_format((float)$eg['contract_fee'], 2)?></td>
                    <td style="white-space:nowrap;">
                      <button type="button" class="ops-btn ops-btn-sky ops-btn-sm" onclick="advanceStage(<?=(int)$eg['id']?>, <?=$nextSn?>)"><?=ops_e($btnLbl)?></button>
                      <button type="button" class="ops-btn ops-btn-sec ops-btn-sm" onclick='openEngagementModal(<?=json_encode($eg, JSON_HEX_APOS|JSON_HEX_QUOT)?>)'>Edit</button>
                    </td>
                  </tr>
                <?php endforeach; endif; ?>
              </tbody>
            </table>
          </div>
        </div>
      </section>
      <?php endif; ?>

      <!-- ============================================================ -->
      <!-- 6. BILLING, SOA & COLLECTION PORTAL                          -->
      <!-- ============================================================ -->
      <?php if (ops_user_has_dept($me, 'Billing')):
        $ownerClearedCnt = count(array_filter($billingRows, fn($b) => !empty($b['dp_waived']) || !empty($b['owner_approved_by']) || $b['payment_status'] === 'Owner Approved — Proceed'));
        $awaitingPayCnt  = count(array_filter($billingRows, fn($b) => empty($b['routed_to_ops']) && $b['payment_status'] !== 'Fully Paid'));
      ?>
      <section class="ops-view" id="view-billing">
        <div class="ops-kpi-grid">
          <div class="ops-kpi"><div class="ops-kpi-label">Billing Queue (Awaiting Pay)</div><div class="ops-kpi-val" style="color:#0284c7;"><?=$awaitingPayCnt?></div><div class="ops-kpi-sub">Auto-queued from Engaged Marketing</div></div>
          <div class="ops-kpi"><div class="ops-kpi-label">Total Billed (SOA)</div><div class="ops-kpi-val">₱<?=number_format($totalBilled, 2)?></div><div class="ops-kpi-sub"><?=count($billingRows)?> SOA records issued</div></div>
          <div class="ops-kpi"><div class="ops-kpi-label">Total Collected</div><div class="ops-kpi-val" style="color:#15803d;">₱<?=number_format($totalCollected, 2)?></div><div class="ops-kpi-sub">AR Balance: ₱<?=number_format($totalReceivable, 2)?></div></div>
          <div class="ops-kpi"><div class="ops-kpi-label">Owner Special Clearances</div><div class="ops-kpi-val" style="color:#7c3aed;"><?=$ownerClearedCnt?></div><div class="ops-kpi-sub">Kenneth / Monica approved to proceed</div></div>
        </div>

        <div class="ops-card">
          <div class="ops-card-head">
            <div>
              <h2 class="ops-card-title">Billing Queue, SOA &amp; Collection Management</h2>
              <p class="ops-card-sub">Issue printable SOAs, record <b>50% Down Payment</b> or <b>100% Full Payment</b> to auto-dispatch to Service Delivery, or request <b>Owner Special Case Clearance (Kenneth / Monica)</b></p>
            </div>
            <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
              <select id="billFilterStatus" onchange="filterBillingQueue()" style="padding:7px 10px;border-radius:8px;border:1px solid #cbd5e1;font-size:12px;font-weight:700;">
                <option value="">All Billing Records</option>
                <option value="UNPAID">Unpaid / Awaiting 50% DP</option>
                <option value="PAID">50% DP / Fully Paid</option>
                <option value="SPECIAL">Special Case / Owner Approval</option>
              </select>
              <a class="ops-btn ops-btn-sky" href="../KMC_Billing/index.php" target="_blank">Open Full Billing System ↗</a>
            </div>
          </div>
          <div class="ops-table-wrap">
            <table class="ops-table" id="opsBillingTable">
              <thead><tr><th>SOA / Proposal Ref</th><th>Client &amp; Availed Service</th><th>Service Team</th><th>Total / 50% DP</th><th>Paid / Balance</th><th>Status &amp; Notes</th><th>Billing Actions</th></tr></thead>
              <tbody>
                <?php if (empty($billingRows)): ?>
                  <tr><td colspan="7" style="text-align:center;padding:24px;color:#64748b;">No billing requests in queue yet. Engaged clients from Marketing automatically appear here.</td></tr>
                <?php else: foreach ($billingRows as $br):
                  $totalFee = (float)$br['total_fee'];
                  $paidAmt  = (float)$br['amount_paid'];
                  $dpHalf   = (float)$br['dp_required'] > 0 ? (float)$br['dp_required'] : round($totalFee * 0.5, 2);
                  $bal      = max(0, $totalFee - $paidAmt);
                  $pStat    = (string)$br['payment_status'];
                  $isSpecial = !empty($br['dp_waived']) || !empty($br['owner_approved_by']) || $pStat === 'For Owner Approval' || $pStat === 'Owner Approved — Proceed';
                  $filterBucket = $isSpecial ? 'SPECIAL' : (($pStat === 'Fully Paid' || $pStat === '50% DP Paid') ? 'PAID' : 'UNPAID');
                  $pCls = ($pStat==='Fully Paid' || $pStat==='Owner Approved — Proceed') ? 'pill-green' : ($pStat==='50% DP Paid' ? 'pill-normal' : ($pStat==='For Owner Approval' ? 'pill-purple' : 'pill-topass'));
                ?>
                  <tr data-bucket="<?=$filterBucket?>" data-search="<?=ops_e($br['soa_no'].' '.$br['ref_no'].' '.$br['client_name'].' '.$br['service_line'].' '.$pStat.' '.($br['or_reference']??''))?>">
                    <td>
                      <b><?=ops_e($br['soa_no'])?></b>
                      <div style="font-size:11px;color:#64748b;"><?=ops_e($br['ref_no'])?></div>
                      <div style="font-size:10.5px;color:#94a3b8;">Due: <?=ops_e($br['due_date'] ?: '—')?></div>
                    </td>
                    <td style="max-width:260px;">
                      <a href="#" onclick="event.preventDefault();openClient360(<?=(int)$br['client_id']?>)" style="font-weight:800;color:#1d4ed8;text-decoration:none;"><?=ops_e($br['client_name'])?></a>
                      <div style="font-size:12px;color:#334155;"><?=ops_e($br['description'])?></div>
                      <?php if (!empty($br['special_case_note'])): ?><div style="font-size:11px;color:#6d28d9;margin-top:2px;">⚡ <?=ops_e($br['special_case_note'])?></div><?php endif; ?>
                    </td>
                    <td><?=ops_svc_pill($br['service_line'])?></td>
                    <td><b>₱<?=number_format($totalFee, 2)?></b><br><small style="color:#64748b;">50% DP: ₱<?=number_format($dpHalf, 2)?></small></td>
                    <td><b style="color:#15803d;">₱<?=number_format($paidAmt, 2)?></b><br><small style="color:<?=$bal>0?'#b91c1c':'#15803d'?>;">Bal: ₱<?=number_format($bal, 2)?></small></td>
                    <td>
                      <span class="pill <?=$pCls?>"><?=ops_e($pStat)?></span>
                      <?php if (!empty($br['or_reference'])): ?><div style="font-size:10.5px;color:#64748b;margin-top:2px;">OR: <?=ops_e($br['or_reference'])?><?=!empty($br['payment_mode'])?' ('.ops_e($br['payment_mode']).')':''?></div><?php endif; ?>
                      <?php if (!empty($br['owner_approved_by'])): ?><div style="font-size:10.5px;color:#15803d;font-weight:700;margin-top:2px;">✓ Owner: <?=ops_e($br['owner_approved_by'])?></div><?php endif; ?>
                    </td>
                    <td style="white-space:nowrap;">
                      <div style="display:flex;gap:5px;flex-wrap:wrap;">
                        <button type="button" class="ops-btn ops-btn-sec ops-btn-sm" onclick='openIssueSoaModal(<?=json_encode($br, JSON_HEX_APOS|JSON_HEX_QUOT)?>)' title="Edit SOA terms & due date">Edit SOA</button>
                        <a class="ops-btn ops-btn-sec ops-btn-sm" href="soa_print.php?id=<?=(int)$br['id']?>" target="_blank" title="Print / Save PDF SOA">🖨️ SOA</a>
                        <?php if ($bal > 0): ?>
                          <button type="button" class="ops-btn ops-btn-green ops-btn-sm" onclick="openPaymentModal(<?=(int)$br['id']?>, '<?=ops_e($br['soa_no'])?>', <?=$totalFee?>, <?=$dpHalf?>, <?=$bal?>)">₱ Pay (50%/100%)</button>
                        <?php endif; ?>
                        <?php if (empty($br['routed_to_ops']) && $bal > 0 && $pStat !== 'For Owner Approval'): ?>
                          <button type="button" class="ops-btn ops-btn-amber ops-btn-sm" onclick="openSpecialCaseModal(<?=(int)$br['id']?>, '<?=ops_e($br['soa_no'])?>', '<?=ops_e($br['client_name'])?>')" title="Request Kenneth or Monica approval to proceed without payment">⚡ Special Case</button>
                        <?php elseif (!empty($br['routed_to_ops'])): ?>
                          <span class="pill pill-green">✓ Dispatched</span>
                        <?php endif; ?>
                      </div>
                    </td>
                  </tr>
                <?php endforeach; endif; ?>
              </tbody>
            </table>
          </div>
        </div>
      </section>
      <?php endif; ?>

      <!-- ============================================================ -->
      <!-- 7, 8, 9. SERVICE DELIVERY DEPARTMENTS (AUDIT / TAX / MONTHLY)-->
      <!-- ============================================================ -->
      <?php if (ops_user_has_dept($me, 'Audit'))          render_dept_workspace('Audit', 'view-audit', 'AFS Audit, Working Papers, Team Leader Quality Review & SEC/BIR Submission', $engagements, $tasks, (int)$me['id'], $hrisUsers); ?>
      <?php if (ops_user_has_dept($me, 'Tax Department')) render_dept_workspace('Tax Department', 'view-tax', 'BIR LOA Handling, SEC Filings, Business Registrations & Tax Compliance', $engagements, $tasks, (int)$me['id'], $hrisUsers); ?>
      <?php if (ops_user_has_dept($me, 'Monthly'))        render_dept_workspace('Monthly', 'view-monthly', 'Monthly Bookkeeping Retainers, QBO Reports & Recurring BIR Filings (2550Q, 1601C, 0619E)', $engagements, $tasks, (int)$me['id'], $hrisUsers); ?>

      <!-- ============================================================ -->
      <!-- 10. REPORTS & AUDIT TRAIL                                    -->
      <!-- ============================================================ -->
      <section class="ops-view" id="view-reports">
        <div class="ops-card">
          <div class="ops-card-head">
            <div>
              <h2 class="ops-card-title">Management Reports &amp; CSV Exports</h2>
              <p class="ops-card-sub">Download live accounting operations, billing/collection aging, and immutable HRIS audit trail</p>
            </div>
            <div style="display:flex;gap:8px;flex-wrap:wrap;">
              <a class="ops-btn ops-btn-primary" href="ops_api.php?action=export_report_csv&type=engagements">⬇ Export Engagements CSV</a>
              <a class="ops-btn ops-btn-sky" href="ops_api.php?action=export_report_csv&type=billing">⬇ Export Billing &amp; AR CSV</a>
              <a class="ops-btn ops-btn-sec" href="ops_api.php?action=export_report_csv&type=audit_log">⬇ Export Audit Trail CSV</a>
            </div>
          </div>
          <div class="ops-card-body">
            <div class="ops-kpi-grid" style="margin-bottom:0;">
              <div class="ops-kpi"><div class="ops-kpi-label">Audit Dept Load</div><div class="ops-kpi-val"><?=$deptCounts['Audit']?></div><div class="ops-kpi-sub">Active engagements</div></div>
              <div class="ops-kpi"><div class="ops-kpi-label">Tax Dept Load</div><div class="ops-kpi-val"><?=$deptCounts['Tax Department']?></div><div class="ops-kpi-sub">Active engagements</div></div>
              <div class="ops-kpi"><div class="ops-kpi-label">Monthly Dept Load</div><div class="ops-kpi-val"><?=$deptCounts['Monthly']?></div><div class="ops-kpi-sub">Active retainers</div></div>
              <div class="ops-kpi"><div class="ops-kpi-label">Total Engagement Value</div><div class="ops-kpi-val">₱<?=number_format($totalContractValue, 0)?></div><div class="ops-kpi-sub">Across all active stages</div></div>
            </div>
          </div>
        </div>

        <div class="ops-card">
          <div class="ops-card-head">
            <div>
              <h2 class="ops-card-title">Immutable HRIS-Attributed Audit Trail (Latest 120 Actions)</h2>
              <p class="ops-card-sub">Every user action across clients, engagements, approvals, billing &amp; documents</p>
            </div>
          </div>
          <div class="ops-table-wrap">
            <table class="ops-table">
              <thead><tr><th>Timestamp</th><th>HRIS User</th><th>Department</th><th>Action</th><th>Client</th><th>Summary</th></tr></thead>
              <tbody>
                <?php foreach ($auditLogs as $al): ?>
                  <tr data-search="<?=ops_e($al['user_name'].' '.$al['action'].' '.$al['client_name'].' '.$al['summary'])?>">
                    <td style="white-space:nowrap;"><?=ops_e($al['created_at'])?></td>
                    <td><b><?=ops_e($al['user_name'])?></b></td>
                    <td><?=ops_e($al['user_dept'] ?: '—')?></td>
                    <td><span class="pill pill-normal"><?=ops_e($al['action'])?></span></td>
                    <td><?=ops_e($al['client_name'] ?: '—')?></td>
                    <td><?=ops_e($al['summary'])?></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>
      </section>

      <!-- ============================================================ -->
      <!-- 11. USER MANAGEMENT (HRIS-SYNCED DEPARTMENT ACCESS MATRIX)   -->
      <!-- ============================================================ -->
      <?php if ($me['can_manage_users'] || $me['is_exec']): ?>
      <section class="ops-view" id="view-users">
        <div class="ops-card">
          <div class="ops-card-head">
            <div>
              <h2 class="ops-card-title">User Management — HRIS-Synced Department Access Matrix (<?=count($hrisUsers)?> Users)</h2>
              <p class="ops-card-sub">Users are synced live from HRIS. Configure each employee's Operations Role, accessible Departments, Approval &amp; 50% DP Waiver authority.</p>
            </div>
          </div>
          <div class="ops-table-wrap">
            <table class="ops-table">
              <thead><tr><th>HRIS User &amp; Position</th><th>Operations Role</th><th>Accessible Departments</th><th>Authority Flags</th><th>Save</th></tr></thead>
              <tbody>
                <?php foreach ($hrisUsers as $hu): ?>
                  <tr data-uid="<?=(int)$hu['id']?>" data-search="<?=ops_e($hu['full_name'].' '.$hu['email'].' '.$hu['department'].' '.$hu['ops_role'])?>">
                    <td><b><?=ops_e($hu['full_name'])?></b><br><small style="color:#64748b;"><?=ops_e($hu['email'])?> · <?=ops_e($hu['position'])?></small></td>
                    <td>
                      <select class="um-role" style="padding:5px 8px;border-radius:7px;border:1px solid #cbd5e1;font-size:12px;font-weight:700;">
                        <?php foreach (['Owner / Manager','Operations Admin','Operations Coordinator','Team Leader (QA Reviewer)','Associate / Specialist'] as $rOpt): ?>
                          <option value="<?=ops_e($rOpt)?>" <?=$hu['ops_role']===$rOpt?'selected':''?>><?=ops_e($rOpt)?></option>
                        <?php endforeach; ?>
                      </select>
                    </td>
                    <td>
                      <div style="display:flex;flex-wrap:wrap;gap:6px;max-width:340px;">
                        <?php foreach (OPS_DEPARTMENTS as $dOpt): ?>
                          <label style="font-size:11px;display:inline-flex;align-items:center;gap:3px;background:#f8fafc;padding:2px 6px;border-radius:6px;border:1px solid #e2e8f0;cursor:pointer;">
                            <input type="checkbox" class="um-dept" value="<?=ops_e($dOpt)?>" <?=in_array($dOpt, $hu['ops_depts'], true)?'checked':''?>> <?=ops_e($dOpt)?>
                          </label>
                        <?php endforeach; ?>
                      </div>
                    </td>
                    <td style="font-size:11.5px;">
                      <label style="display:block;cursor:pointer;"><input type="checkbox" class="um-approve" <?=!empty($hu['can_approve'])?'checked':''?>> Approver / QA</label>
                      <label style="display:block;cursor:pointer;"><input type="checkbox" class="um-waive" <?=!empty($hu['can_waive_dp'])?'checked':''?>> Waive 50% DP</label>
                      <label style="display:block;cursor:pointer;"><input type="checkbox" class="um-manage" <?=!empty($hu['can_manage_users'])?'checked':''?>> Manage Users</label>
                    </td>
                    <td><button type="button" class="ops-btn ops-btn-primary ops-btn-sm" onclick="saveUserPerms(<?=(int)$hu['id']?>)">Save</button></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>
      </section>
      <?php endif; ?>

    </main>
  </div>
</div>

<!-- ===================================================================== -->
<!-- MODALS                                                                -->
<!-- ===================================================================== -->

<!-- Client Add/Edit Modal -->
<div class="ops-modal-bg" id="clientModal">
  <div class="ops-modal wide" style="max-width:900px;">
    <div class="ops-modal-head"><h3 id="clientModalTitle">Add New Client</h3><button type="button" class="ops-modal-close" onclick="closeOpsModal('clientModal')">&times;</button></div>
    <form id="clientForm">
      <input type="hidden" name="id" value="">
      <input type="hidden" name="init_services_json" id="initServicesJson" value="[]">
      <datalist id="opsMasterPfList">
        <?php foreach ($masterPfCatalog as $mp): ?>
          <option value="<?=ops_e($mp['name'])?>" label="<?=ops_e(($mp['code'] ? '['.$mp['code'].'] ' : '') . $mp['service_line'] . ' · ₱' . number_format((float)$mp['fee'], 2) . ' (' . $mp['freq'] . ')')?>"></option>
        <?php endforeach; ?>
      </datalist>
      <div class="ops-modal-body ops-form-grid">
        <div class="ops-field"><label>Client Code</label><input type="text" name="client_code" placeholder="Auto-generated if blank"></div>
        <div class="ops-field"><label>Registered Business Name *</label><input type="text" name="name" required></div>
        <div class="ops-field"><label>Trade Name</label><input type="text" name="trade_name" placeholder="Optional DBA / Trade Name"></div>
        <div class="ops-field"><label>VAT Registered Status</label><select name="vat_status"><option value="VAT">VAT</option><option value="Non VAT">Non VAT</option><option value="Not Yet Registered">Not Yet Registered</option><option value="To Be Verified">To Be Verified</option></select></div>
        <div class="ops-field"><label>TIN</label><input type="text" name="tin" placeholder="000-000-000-000"></div>
        <div class="ops-field"><label>BIR RDO Code</label><input type="text" name="rdo_code" placeholder="e.g. RDO 43"></div>
        <div class="ops-field"><label>Business Classification</label><select name="business_type"><option value="Individual/Professional">Individual/Professional</option><option value="Sole Proprietorship">Sole Proprietorship</option><option value="Domestic Corporation">Domestic Corporation</option><option value="One Person Corporation">One Person Corporation</option><option value="Partnership">Partnership</option><option value="Representative Office">Representative Office</option><option value="Branch Office of Foreign Corporation">Branch Office of Foreign Corporation</option><option value="Non Stock / Non Profit Corporation">Non Stock / Non Profit Corporation</option></select></div>
        <div class="ops-field"><label>SEC / DTI Reg. No.</label><input type="text" name="sec_dti_no"></div>
        <div class="ops-field"><label>Date Acquired</label><input type="date" name="date_acquired"></div>
        <div class="ops-field"><label>Contact Person</label><input type="text" name="contact_person"></div>
        <div class="ops-field"><label>Contact Email</label><input type="email" name="contact_email"></div>
        <div class="ops-field"><label>Contact Phone / Viber</label><input type="text" name="contact_phone"></div>
        <div class="ops-field"><label>Assigned Team Leader</label><select name="assigned_tl_user_id"><option value="">-- Unassigned --</option><?php foreach($hrisUsers as $hu): ?><option value="<?=(int)$hu['id']?>"><?=ops_e($hu['full_name'])?></option><?php endforeach; ?></select></div>
        <div class="ops-field"><label>Billing Terms</label><select name="billing_terms"><option>Monthly Retainer</option><option>50% DP / 50% Upon Delivery</option><option>Quarterly Retainer</option><option>One-Time Engagement</option></select></div>
        <div class="ops-field"><label>Standard Retainer / Fee (₱)</label><input type="number" step="0.01" name="retainer_amount" value="0"></div>
        <div class="ops-field"><label>Google Drive Client Folder URL</label><input type="url" name="google_drive_url" placeholder="https://drive.google.com/..."></div>
        <div class="ops-field"><label>Client GC Link (Viber/FB/Slack)</label><input type="text" name="client_gc_link" placeholder="Group chat link or name"></div>
        <div class="ops-field"><label>Status</label><select name="status"><option>Active</option><option>Onboarding</option><option>Needs Review</option><option>Inactive</option></select></div>
        <div class="ops-field"><label>Registered Address</label><input type="text" name="address"></div>
        <div class="ops-field full"><label>Notes / Special Instructions</label><textarea name="notes" rows="2"></textarea></div>

        <!-- Cross-App Auto-Link & Intelligent Multi-Service Builder (Shown on Add New Client) -->
        <div class="ops-field full" id="clientInitServiceWrap" style="margin-top:8px;padding:14px;background:#f8fafc;border:1.5px solid #cbd5e1;border-radius:12px;">
          <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:10px;">
            <div>
              <div style="font-size:13px;font-weight:800;color:#0f172a;">🔗 Cross-App Routing &amp; Services (Auto-Syncs to Marketing, Billing, Collection &amp; Ops)</div>
              <div style="font-size:11px;color:#475569;margin-top:2px;">Fields adapt intelligently based on the selected starting stage so Billing, Collection &amp; Operations stay 100% consistent.</div>
            </div>
            <div style="min-width:290px;">
              <select name="init_route_mode" id="initRouteMode" onchange="onClientRouteModeChange()" style="width:100%;padding:8px 10px;border-radius:8px;border:1.5px solid #0284c7;background:#fff;font-weight:700;font-size:12px;color:#0f172a;">
                <option value="billing">Stage 6 — Billing &amp; SOA Queue (Standard New Engagement)</option>
                <option value="ops">Stage 8 — Direct to Operations Onboarding (Existing Active Client)</option>
                <option value="marketing_only">Profile Only — New Client (Marketing &amp; Client Portfolio Only)</option>
              </select>
            </div>
          </div>

          <div id="clientStageHint" style="padding:8px 11px;border-radius:8px;font-size:11.5px;margin-bottom:10px;background:#eff6ff;border:1px solid #bfdbfe;color:#1e3a8a;"></div>

          <!-- Stage-Specific Intelligent Fields -->
          <div id="clientStageFieldsWrap">
            <!-- Billing Stage Fields (Required for BOTH Billing & Ops so Billing Schedule stays synced) -->
            <div id="clientBillingStageFields" class="ops-form-grid" style="margin-bottom:10px;padding:10px 12px;background:#fff;border:1px solid #e2e8f0;border-radius:10px;">
              <div class="ops-field">
                <label>Payment Terms *</label>
                <select name="init_payment_terms" id="initPaymentTerms">
                  <option value="50% DP / 50% Upon Delivery">50% DP / 50% Upon Delivery</option>
                  <option value="100% Upon Billing">100% Upon Billing</option>
                  <option value="Monthly Retainer (Net 15)">Monthly Retainer (Net 15)</option>
                  <option value="Quarterly Retainer (Net 15)">Quarterly Retainer (Net 15)</option>
                  <option value="Special Case / Custom Terms">Special Case / Custom Terms</option>
                </select>
              </div>
              <div class="ops-field">
                <label>Default Billing Day of Month (1–28) *</label>
                <input type="number" name="init_billing_day" id="initBillingDay" min="1" max="28" value="20">
              </div>
              <div class="ops-field">
                <label>Default Due Day of Month (1–28) *</label>
                <input type="number" name="init_due_day" id="initDueDay" min="1" max="28" value="5">
              </div>
              <div class="ops-field">
                <label>Tax / Billing Period Label *</label>
                <input type="text" name="init_period_label" id="initPeriodLabel" value="<?=ops_e(date('F Y'))?>" placeholder="e.g. December 2026 / FY 2026">
              </div>
            </div>

            <!-- Ops Stage Fields (Shown & Required when Stage 8 — Direct to Operations Onboarding is chosen) -->
            <div id="clientOpsStageFields" class="ops-form-grid" style="display:none;margin-bottom:10px;padding:10px 12px;background:#f0fdf4;border:1px solid #bbf7d0;border-radius:10px;">
              <div class="ops-field">
                <label>Assigned Ops Staff / Specialist *</label>
                <select name="init_assigned_user_id" id="initAssignedUser">
                  <option value="">-- Select Assigned Staff --</option>
                  <?php foreach($hrisUsers as $hu): ?><option value="<?=(int)$hu['id']?>"><?=ops_e($hu['full_name'])?> (<?=ops_e($hu['department'])?>)</option><?php endforeach; ?>
                </select>
              </div>
              <div class="ops-field">
                <label>QA Reviewer / Team Leader *</label>
                <select name="init_qa_reviewer_user_id" id="initQaReviewer">
                  <option value="">-- Select QA Reviewer --</option>
                  <?php foreach($hrisUsers as $hu): ?><option value="<?=(int)$hu['id']?>"><?=ops_e($hu['full_name'])?></option><?php endforeach; ?>
                </select>
              </div>
              <div class="ops-field">
                <label>Operations Priority Tag *</label>
                <select name="init_priority_tag" id="initPriorityTag">
                  <option value="NORMAL">NORMAL</option>
                  <option value="URGENT">URGENT</option>
                  <option value="TO PASS">TO PASS</option>
                  <option value="PARK">PARK</option>
                </select>
              </div>
              <div class="ops-field">
                <label>Target Delivery Due Date *</label>
                <input type="date" name="init_due_date" id="initDueDate" value="<?=ops_e(date('Y-m-d', strtotime('+15 days')))?>">
              </div>
            </div>

            <!-- Multi-Service Picker (Searchable from Master Price List with Editable Auto-Populated Fee) -->
            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;">
              <div style="font-size:12px;font-weight:800;color:#0f172a;">📋 Services / Engagements to Create <span style="font-weight:500;color:#64748b;">(Search Master Price List — Fee auto-populates &amp; is editable)</span></div>
              <button type="button" class="ops-btn ops-btn-sky ops-btn-sm" onclick="addClientServiceRow()">+ Add Another Service</button>
            </div>
            <div id="clientServicesList" style="display:flex;flex-direction:column;gap:8px;"></div>
            <div style="display:flex;justify-content:space-between;align-items:center;margin-top:8px;padding:8px 12px;background:#0f172a;color:#fff;border-radius:8px;font-size:12px;font-weight:700;">
              <span id="clientSvcCountLabel">1 Service Selected</span>
              <span id="clientSvcTotalLabel">Combined Fee: ₱0.00</span>
            </div>
          </div>
        </div>
      </div>
      <div class="ops-modal-foot"><button type="button" class="ops-btn ops-btn-sec" onclick="closeOpsModal('clientModal')">Cancel</button><button type="submit" class="ops-btn ops-btn-primary">Save Client</button></div>
    </form>
  </div>
</div>

<!-- Client CSV / Excel Import Modal (Intelligent New vs Existing + Duplicate Detection) -->
<div class="ops-modal-bg" id="importClientsModal">
  <div class="ops-modal" style="max-width:680px;">
    <div class="ops-modal-head"><h3>📥 Intelligent Client Import (Excel / CSV)</h3><button type="button" class="ops-modal-close" onclick="closeOpsModal('importClientsModal')">&times;</button></div>
    <form id="importClientsForm" enctype="multipart/form-data">
      <div class="ops-modal-body">
        <div style="background:#EFF6FF;border:1px solid #BFDBFE;border-radius:9px;padding:11px 13px;font-size:12px;color:#1E3A8A;margin-bottom:14px;line-height:1.55;">
          <b>Intelligent Cross-App CSV Import:</b> Automatically distinguishes <b>New Clients</b> (syncs to Marketing &amp; Client Portfolio only) vs <b>Existing Active Clients</b> (full sync across Portfolio, Marketing, HRIS, Billing Queue &amp; Operations Service Delivery, including multiple pipe-separated services <code>Service A | Service B</code> with Master Price List fee lookup).
          <div style="margin-top:8px;">
            <button type="button" class="ops-btn ops-btn-sky ops-btn-sm" onclick="downloadClientImportTemplate()">⬇ Download Intelligent CSV Template (With Examples)</button>
          </div>
        </div>
        <div class="ops-field full" style="margin-bottom:12px;">
          <label>Import Behavior Mode *</label>
          <select name="import_mode" id="importModeSel" style="width:100%;padding:8px 10px;border-radius:8px;border:1.5px solid #cbd5e1;font-weight:700;font-size:12.5px;">
            <option value="auto">🤖 Auto-Detect per Row (Uses 'Client Type' column: New vs Existing)</option>
            <option value="new_marketing">📣 All Rows are NEW Clients (Marketing &amp; Client Portfolio Only — No Billing/Ops yet)</option>
            <option value="existing_full">🏢 All Rows are EXISTING Clients (Full Sync: Portfolio + Marketing + HRIS + Services/Billing/Ops)</option>
          </select>
        </div>
        <div class="ops-field full">
          <label>Select CSV File (UTF-8) *</label>
          <input type="file" name="csv_file" accept=".csv,text/csv" required>
        </div>
      </div>
      <div class="ops-modal-foot">
        <button type="button" class="ops-btn ops-btn-sec" onclick="closeOpsModal('importClientsModal')">Cancel</button>
        <button type="submit" class="ops-btn ops-btn-primary">Upload &amp; Intelligent Import</button>
      </div>
    </form>
  </div>
</div>

<!-- Client 360° Portfolio Modal -->
<div class="ops-modal-bg" id="client360Modal">
  <div class="ops-modal wide">
    <div class="ops-modal-head"><h3 id="client360Title">Client 360° Portfolio</h3><button type="button" class="ops-modal-close" onclick="closeOpsModal('client360Modal')">&times;</button></div>
    <div class="ops-modal-body" id="client360Body"></div>
  </div>
</div>

<!-- Engagement Add/Edit Modal -->
<div class="ops-modal-bg" id="engagementModal">
  <div class="ops-modal">
    <div class="ops-modal-head"><h3 id="engModalTitle">New Client Engagement</h3><button type="button" class="ops-modal-close" onclick="closeOpsModal('engagementModal')">&times;</button></div>
    <form id="engagementForm">
      <input type="hidden" name="id" value="">
      <div class="ops-modal-body ops-form-grid">
        <div class="ops-field full"><label>Client *</label><select name="client_id" required><option value="">-- Select Client --</option><?php foreach($clients as $cl): ?><option value="<?=(int)$cl['id']?>"><?=ops_e($cl['name'])?> (<?=ops_e($cl['client_code'])?>)</option><?php endforeach; ?></select></div>
        <div class="ops-field full"><label>Engagement Title *</label><input type="text" name="title" placeholder="e.g. FY 2026 AFS Audit / BIR LOA Handling / Monthly Retainer" required></div>
        <div class="ops-field"><label>Service Line (Delivery Team) *</label><select name="service_line"><?php foreach(OPS_SERVICE_LINES as $sl): ?><option value="<?=ops_e($sl)?>"><?=ops_e($sl)?></option><?php endforeach; ?></select></div>
        <div class="ops-field"><label>Engagement Type *</label><select name="engagement_type"><option>Monthly Retainer</option><option>Special Project</option></select></div>
        <div class="ops-field"><label>Workflow Stage</label><select name="stage_no"><?php foreach(OPS_STAGES as $sNo=>$st): ?><option value="<?=$sNo?>"><?=ops_e($st['label'])?></option><?php endforeach; ?></select></div>
        <div class="ops-field"><label>Priority Tag</label><select name="priority_tag"><?php foreach(OPS_PRIORITY_TAGS as $pt): ?><option value="<?=ops_e($pt)?>"><?=ops_e($pt)?></option><?php endforeach; ?></select></div>
        <div class="ops-field"><label>Contract Fee (₱)</label><input type="number" step="0.01" name="contract_fee" value="0"></div>
        <div class="ops-field"><label>Tax Period / Coverage</label><input type="text" name="period_label" value="<?=ops_e(date('F Y'))?>"></div>
        <div class="ops-field"><label>Assigned Specialist (HRIS)</label><select name="assigned_user_id"><option value="">-- Select --</option><?php foreach($hrisUsers as $hu): ?><option value="<?=(int)$hu['id']?>"><?=ops_e($hu['full_name'])?></option><?php endforeach; ?></select></div>
        <div class="ops-field"><label>Quality Reviewer / TL (HRIS)</label><select name="qa_reviewer_user_id"><option value="">-- Select --</option><?php foreach($hrisUsers as $hu): ?><option value="<?=(int)$hu['id']?>"><?=ops_e($hu['full_name'])?></option><?php endforeach; ?></select></div>
        <div class="ops-field"><label>Target Due Date</label><input type="date" name="due_date" value="<?=date('Y-m-d', strtotime('+14 days'))?>"></div>
        <div class="ops-field" style="justify-content:center;">
          <label style="display:inline-flex;align-items:center;gap:7px;cursor:pointer;margin-top:16px;">
            <input type="checkbox" name="is_recurring" value="1"> <span>🔁 Recurring Monthly Task Renewal</span>
          </label>
        </div>
        <div class="ops-field full"><label>Scope &amp; Deliverables Notes</label><textarea name="scope_notes" rows="2"></textarea></div>
      </div>
      <div class="ops-modal-foot"><button type="button" class="ops-btn ops-btn-sec" onclick="closeOpsModal('engagementModal')">Cancel</button><button type="submit" class="ops-btn ops-btn-primary">Save Engagement</button></div>
    </form>
  </div>
</div>

<!-- Billing Payment Modal (50% DP / 100% Full Payment) -->
<div class="ops-modal-bg" id="paymentModal">
  <div class="ops-modal">
    <div class="ops-modal-head"><h3 id="payModalTitle">Record Client Payment</h3><button type="button" class="ops-modal-close" onclick="closeOpsModal('paymentModal')">&times;</button></div>
    <form id="paymentForm">
      <input type="hidden" name="billing_id" value="">
      <div class="ops-modal-body ops-form-grid">
        <div class="ops-field full">
          <label>Quick Select Payment Option</label>
          <div style="display:flex;gap:8px;flex-wrap:wrap;">
            <button type="button" class="ops-btn ops-btn-sky ops-btn-sm" id="btnPay50Pct">50% Down Payment</button>
            <button type="button" class="ops-btn ops-btn-green ops-btn-sm" id="btnPay100Pct">100% Full Balance</button>
          </div>
          <small style="color:#64748b;margin-top:4px;">Recording 50% DP or 100% Full Payment automatically clears &amp; dispatches the engagement to its Service Delivery Team.</small>
        </div>
        <div class="ops-field"><label>Amount Received (₱) *</label><input type="number" step="0.01" min="1" name="amount_paid" required></div>
        <div class="ops-field"><label>Payment Mode *</label><select name="payment_mode"><option>Bank Transfer</option><option>GCash / Maya</option><option>Check</option><option>Cash</option></select></div>
        <div class="ops-field full"><label>Official Receipt / Bank Reference No. *</label><input type="text" name="or_reference" placeholder="e.g. OR-2026-0812 / BDO Ref #..." required></div>
      </div>
      <div class="ops-modal-foot"><button type="button" class="ops-btn ops-btn-sec" onclick="closeOpsModal('paymentModal')">Cancel</button><button type="submit" class="ops-btn ops-btn-green">Confirm Payment &amp; Clear for Delivery</button></div>
    </form>
  </div>
</div>

<!-- Issue / Edit SOA Modal -->
<div class="ops-modal-bg" id="issueSoaModal">
  <div class="ops-modal">
    <div class="ops-modal-head"><h3 id="issueSoaTitle">Edit / Issue Statement of Account</h3><button type="button" class="ops-modal-close" onclick="closeOpsModal('issueSoaModal')">&times;</button></div>
    <form id="issueSoaForm">
      <input type="hidden" name="billing_id" value="">
      <div class="ops-modal-body ops-form-grid">
        <div class="ops-field"><label>Total Professional Fee (₱) *</label><input type="number" step="0.01" min="0" name="total_fee" required></div>
        <div class="ops-field"><label>Due Date *</label><input type="date" name="due_date" required></div>
        <div class="ops-field full"><label>Payment Terms *</label>
          <select name="payment_terms">
            <option>50% DP / 50% Upon Delivery</option>
            <option>100% Full Payment Upon Engagement</option>
            <option>Monthly Retainer (Due every 15th)</option>
            <option>Net 15 Days</option>
            <option>Net 30 Days</option>
          </select>
        </div>
      </div>
      <div class="ops-modal-foot"><button type="button" class="ops-btn ops-btn-sec" onclick="closeOpsModal('issueSoaModal')">Cancel</button><button type="submit" class="ops-btn ops-btn-primary">Save &amp; Issue SOA</button></div>
    </form>
  </div>
</div>

<!-- Special Case: Request Owner Approval (Kenneth / Monica) to Proceed Without Payment -->
<div class="ops-modal-bg" id="specialCaseModal">
  <div class="ops-modal">
    <div class="ops-modal-head"><h3 id="specialCaseTitle">Special Case — Owner Clearance (Kenneth / Monica)</h3><button type="button" class="ops-modal-close" onclick="closeOpsModal('specialCaseModal')">&times;</button></div>
    <form id="specialCaseForm">
      <input type="hidden" name="billing_id" value="">
      <div class="ops-modal-body ops-form-grid">
        <div class="ops-field full">
          <div style="background:#fef3c7;border:1px solid #fde68a;border-radius:8px;padding:10px 12px;font-size:12px;color:#92400e;">
            <b>Owner Approval Required:</b> Use this when a client cannot pay 50%/100% yet but service delivery must proceed urgently. This request goes directly to <b>Kenneth Castillo</b> &amp; <b>Monica Castillo</b> in Approval Center.
          </div>
        </div>
        <div class="ops-field full">
          <label>Special Case Reason &amp; Client Payment Commitment Note *</label>
          <textarea name="special_case_note" rows="3" required placeholder="e.g. Urgent BIR LOA deadline this week; client signed commitment to settle 50% DP on Friday..."></textarea>
        </div>
      </div>
      <div class="ops-modal-foot"><button type="button" class="ops-btn ops-btn-sec" onclick="closeOpsModal('specialCaseModal')">Cancel</button><button type="submit" class="ops-btn ops-btn-amber">Submit for Owner Approval →</button></div>
    </form>
  </div>
</div>

<!-- Post-Billing Service Routing Modal -->
<div class="ops-modal-bg" id="routeModal">
  <div class="ops-modal">
    <div class="ops-modal-head"><h3 id="routeModalTitle">Route to Service Delivery Team</h3><button type="button" class="ops-modal-close" onclick="closeOpsModal('routeModal')">&times;</button></div>
    <form id="routeForm">
      <input type="hidden" name="billing_id" value="">
      <div class="ops-modal-body ops-form-grid">
        <div class="ops-field full"><label>Destination Department (Based on Marketing Scope) *</label><select name="service_line" required><?php foreach(OPS_SERVICE_LINES as $sl): ?><option value="<?=ops_e($sl)?>"><?=ops_e($sl)?></option><?php endforeach; ?></select></div>
        <div class="ops-field"><label>Assign Specialist (HRIS)</label><select name="assigned_user_id"><option value="">-- Keep Existing --</option><?php foreach($hrisUsers as $hu): ?><option value="<?=(int)$hu['id']?>"><?=ops_e($hu['full_name'])?></option><?php endforeach; ?></select></div>
        <div class="ops-field"><label>Assign QA Team Leader (HRIS)</label><select name="qa_reviewer_user_id"><option value="">-- Keep Existing --</option><?php foreach($hrisUsers as $hu): ?><option value="<?=(int)$hu['id']?>"><?=ops_e($hu['full_name'])?></option><?php endforeach; ?></select></div>
      </div>
      <div class="ops-modal-foot"><button type="button" class="ops-btn ops-btn-sec" onclick="closeOpsModal('routeModal')">Cancel</button><button type="submit" class="ops-btn ops-btn-primary">Dispatch to Service Delivery →</button></div>
    </form>
  </div>
</div>

<!-- Add Task Modal -->
<div class="ops-modal-bg" id="taskModal">
  <div class="ops-modal">
    <div class="ops-modal-head"><h3>Add SOP Deliverable / Task</h3><button type="button" class="ops-modal-close" onclick="closeOpsModal('taskModal')">&times;</button></div>
    <form id="taskForm">
      <div class="ops-modal-body ops-form-grid">
        <div class="ops-field full"><label>Engagement *</label><select name="engagement_id" required><option value="">-- Select Engagement --</option><?php foreach($engagements as $eg): ?><option value="<?=(int)$eg['id']?>"><?=ops_e($eg['ref_no'])?> — <?=ops_e($eg['client_name'])?> (<?=ops_e($eg['service_line'])?>)</option><?php endforeach; ?></select></div>
        <div class="ops-field full"><label>Deliverable / Task Title *</label><input type="text" name="title" placeholder="e.g. File BIR Form 2550Q via eFPS & send client copy" required></div>
        <div class="ops-field"><label>Department</label><select name="department"><?php foreach(OPS_SERVICE_LINES as $sl): ?><option value="<?=ops_e($sl)?>"><?=ops_e($sl)?></option><?php endforeach; ?><option value="Archiving">Archiving</option></select></div>
        <div class="ops-field"><label>Priority Tag</label><select name="priority_tag"><?php foreach(OPS_PRIORITY_TAGS as $pt): ?><option value="<?=ops_e($pt)?>"><?=ops_e($pt)?></option><?php endforeach; ?></select></div>
        <div class="ops-field"><label>Assignee (HRIS)</label><select name="assigned_user_id"><option value="">-- Select --</option><?php foreach($hrisUsers as $hu): ?><option value="<?=(int)$hu['id']?>"><?=ops_e($hu['full_name'])?></option><?php endforeach; ?></select></div>
        <div class="ops-field"><label>Due Date</label><input type="date" name="due_date" value="<?=date('Y-m-d', strtotime('+5 days'))?>"></div>
      </div>
      <div class="ops-modal-foot"><button type="button" class="ops-btn ops-btn-sec" onclick="closeOpsModal('taskModal')">Cancel</button><button type="submit" class="ops-btn ops-btn-primary">Add Task</button></div>
    </form>
  </div>
</div>

<!-- Pass / Handoff Task Modal -->
<div class="ops-modal-bg" id="passTaskModal">
  <div class="ops-modal">
    <div class="ops-modal-head"><h3 id="passTaskTitle">Pass / Handoff Deliverable Task</h3><button type="button" class="ops-modal-close" onclick="closeOpsModal('passTaskModal')">&times;</button></div>
    <form id="passTaskForm">
      <input type="hidden" name="task_id" value="">
      <div class="ops-modal-body ops-form-grid">
        <div class="ops-field full">
          <label>Deliverable</label>
          <input type="text" id="passTaskNameDisplay" readonly style="background:#f8fafc;font-weight:700;color:#0f172a;">
        </div>
        <div class="ops-field">
          <label>Pass / Assign To (HRIS Resource) *</label>
          <select name="assigned_user_id" required>
            <option value="">-- Select Next Owner / Reviewer --</option>
            <?php foreach($hrisUsers as $hu): ?>
              <option value="<?=(int)$hu['id']?>"><?=ops_e($hu['full_name'])?> (<?=ops_e($hu['ops_role'])?>)</option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="ops-field">
          <label>Next Task Status *</label>
          <select name="status" required>
            <option value="In Progress">In Progress (Hand Off to Colleague)</option>
            <option value="For Review">For Review (Pass to Team Leader QA)</option>
            <option value="Completed">Completed (Final Sign-Off &amp; Done)</option>
            <option value="Pending">Pending (Return to Queue)</option>
          </select>
        </div>
        <div class="ops-field">
          <label>Priority Tag</label>
          <select name="priority_tag"><?php foreach(OPS_PRIORITY_TAGS as $pt): ?><option value="<?=ops_e($pt)?>"><?=ops_e($pt)?></option><?php endforeach; ?></select>
        </div>
        <div class="ops-field full">
          <label>Handoff Remarks / Working Paper Notes</label>
          <textarea name="remarks" rows="3" placeholder="e.g. Working papers & BIR 2550Q schedule ready in Google Drive for TL Quality Review..."></textarea>
        </div>
      </div>
      <div class="ops-modal-foot"><button type="button" class="ops-btn ops-btn-sec" onclick="closeOpsModal('passTaskModal')">Cancel</button><button type="submit" class="ops-btn ops-btn-primary">Confirm Handoff →</button></div>
    </form>
  </div>
</div>

<!-- Submit Approval Modal -->
<div class="ops-modal-bg" id="approvalModal">
  <div class="ops-modal">
    <div class="ops-modal-head"><h3>Submit Request to One Approval Center</h3><button type="button" class="ops-modal-close" onclick="closeOpsModal('approvalModal')">&times;</button></div>
    <form id="approvalForm">
      <div class="ops-modal-body ops-form-grid">
        <div class="ops-field"><label>Approval Type *</label><select name="approval_type"><option>50% DP Waiver</option><option>Quality Review Sign-Off</option><option>Proposal Approval</option><option>Fee / Scope Revision</option><option>Urgent Escalation</option></select></div>
        <div class="ops-field"><label>Department</label><select name="department"><?php foreach(OPS_DEPARTMENTS as $dp): ?><option value="<?=ops_e($dp)?>"><?=ops_e($dp)?></option><?php endforeach; ?></select></div>
        <div class="ops-field full"><label>Linked Engagement (Optional)</label><select name="engagement_id"><option value="">-- None --</option><?php foreach($engagements as $eg): ?><option value="<?=(int)$eg['id']?>"><?=ops_e($eg['ref_no'])?> — <?=ops_e($eg['client_name'])?>: <?=ops_e($eg['title'])?></option><?php endforeach; ?></select></div>
        <div class="ops-field full"><label>Request Title *</label><input type="text" name="title" required placeholder="e.g. Waiver of 50% DP for Urgent BIR LOA Filing"></div>
        <div class="ops-field"><label>Amount Involved (₱)</label><input type="number" step="0.01" name="amount" value="0"></div>
        <div class="ops-field full"><label>Justification / Details *</label><textarea name="details" rows="3" required></textarea></div>
      </div>
      <div class="ops-modal-foot"><button type="button" class="ops-btn ops-btn-sec" onclick="closeOpsModal('approvalModal')">Cancel</button><button type="submit" class="ops-btn ops-btn-primary">Submit for Approval</button></div>
    </form>
  </div>
</div>

<!-- Document Upload Modal -->
<div class="ops-modal-bg" id="docModal">
  <div class="ops-modal">
    <div class="ops-modal-head"><h3>Upload / Link Client Permanent Document</h3><button type="button" class="ops-modal-close" onclick="closeOpsModal('docModal')">&times;</button></div>
    <form id="docUploadForm" enctype="multipart/form-data">
      <div class="ops-modal-body ops-form-grid">
        <div class="ops-field full"><label>Client *</label><select name="client_id" required><option value="">-- Select Client --</option><?php foreach($clients as $cl): ?><option value="<?=(int)$cl['id']?>"><?=ops_e($cl['name'])?></option><?php endforeach; ?></select></div>
        <div class="ops-field full"><label>Document Title *</label><input type="text" name="title" placeholder="e.g. BIR Form 2550Q Q3 2026 Filed Copy" required></div>
        <div class="ops-field"><label>Category</label><select name="category"><?php foreach(OPS_DOC_CATEGORIES as $cat): ?><option value="<?=ops_e($cat)?>"><?=ops_e($cat)?></option><?php endforeach; ?></select></div>
        <div class="ops-field"><label>Service Line</label><select name="service_line"><?php foreach(OPS_SERVICE_LINES as $sl): ?><option value="<?=ops_e($sl)?>"><?=ops_e($sl)?></option><?php endforeach; ?></select></div>
        <div class="ops-field"><label>Tax Year / Period</label><input type="text" name="tax_period" value="<?=ops_e(date('Y'))?>"></div>
        <div class="ops-field"><label>Attach File (PDF/Excel/Word/Img, max 15MB)</label><input type="file" name="doc_file"></div>
        <div class="ops-field full"><label>Or Google Drive / Cloud URL</label><input type="url" name="external_url" placeholder="https://drive.google.com/..."></div>
        <div class="ops-field full"><label>Filing / Archive Notes</label><input type="text" name="notes" placeholder="Optional reference / eFPS confirmation no."></div>
      </div>
      <div class="ops-modal-foot"><button type="button" class="ops-btn ops-btn-sec" onclick="closeOpsModal('docModal')">Cancel</button><button type="submit" class="ops-btn ops-btn-primary">Save to Vault</button></div>
    </form>
  </div>
</div>

<!-- Engagement Notes & Comments Modal (HRIS-Attributed) -->
<div class="ops-modal-bg" id="engCommentsModal">
  <div class="ops-modal">
    <div class="ops-modal-head"><h3 id="engCommentsTitle">Engagement Notes &amp; Comments</h3><button type="button" class="ops-modal-close" onclick="closeOpsModal('engCommentsModal')">&times;</button></div>
    <div class="ops-modal-body">
      <div id="engCommentsMeta" style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;padding:10px 12px;font-size:12px;color:#334155;margin-bottom:12px;"></div>
      <form id="engCommentForm" style="margin-bottom:14px;">
        <input type="hidden" name="engagement_id" value="">
        <div class="ops-field full">
          <label>Add Note / Comment (Posted as <b><?=ops_e($me['full_name'])?></b>)</label>
          <textarea name="comment" rows="2" required placeholder="Type status update, client follow-up note, or working paper remark..."></textarea>
        </div>
        <div style="margin-top:8px;display:flex;justify-content:flex-end;">
          <button type="submit" class="ops-btn ops-btn-primary ops-btn-sm">💬 Post Note</button>
        </div>
      </form>
      <div id="engCommentsList" style="max-height:300px;overflow-y:auto;display:flex;flex-direction:column;gap:8px;"></div>
    </div>
  </div>
</div>

<!-- Service Delivery 360° Ticket View & Queue Reassignment Modal -->
<div class="ops-modal-bg" id="ticket360Modal">
  <div class="ops-modal" style="max-width:860px;width:96%;">
    <div class="ops-modal-head">
      <div>
        <h3 id="tkt360Title" style="margin:0;">🎫 Service Delivery Ticket 360°</h3>
        <div id="tkt360Sub" style="font-size:11.5px;color:#64748B;margin-top:2px;">Loading ticket details...</div>
      </div>
      <button type="button" class="ops-modal-close" onclick="closeOpsModal('ticket360Modal')">&times;</button>
    </div>
    <div class="ops-modal-body" id="tkt360Body" style="max-height:78vh;overflow-y:auto;">
      <div style="padding:28px;text-align:center;color:#64748B;">Loading 360° ticket view...</div>
    </div>
  </div>
</div>

<div id="opsToast"></div>

<script>
  window.KMC_OPS = {
    csrf: <?=json_encode($csrf)?>,
    userId: <?=(int)$me['id']?>,
    stages: <?=json_encode(array_map(fn($s) => $s['label'], OPS_STAGES))?>,
    masterPf: <?=json_encode($masterPfCatalog, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)?>
  };
</script>
<script src="assets/app.js?v=<?=time()?>"></script>
</body>
</html>
