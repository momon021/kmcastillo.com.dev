<?php
declare(strict_types=1);

require_once __DIR__ . '/../KMC_Operations/ops_engine.php';

$me  = ops_require_user();
$pdo = ops_db();
ops_require_billing_access($pdo, $me, false);

// Auto-sync Marketing proposals & due recurring retainer cycles into Billing Queue
ops_sync_external_portals($pdo, $me);
ops_sync_recurring_billings($pdo, $me);

$csrf  = ops_csrf_token();
$isAdm = ops_is_owner($me) || !empty($me['is_exec']);
$canCollection = $isAdm || !empty($me['can_collection']);

// Load all Billing Ledger rows
$billings = $pdo->query("
    SELECT b.*,
           c.name AS client_name, c.client_code, c.contact_email, c.contact_person, c.contact_phone,
           e.ref_no, e.ops_ticket_no, e.title AS eng_title, e.engagement_type, e.stage_no,
           COALESCE(e.billing_frequency, b.billing_frequency, 'One-Time') AS eng_freq,
           COALESCE(e.billing_day_of_month, 20) AS billing_day_of_month,
           COALESCE(e.due_day_of_month, 5) AS due_day_of_month
    FROM ops_billing_ledger b
    JOIN ops_clients c ON c.id = b.client_id
    JOIN ops_engagements e ON e.id = b.engagement_id
    ORDER BY
        CASE WHEN b.payment_status IN ('Unbilled','Queued for Billing','') THEN 0
             WHEN b.payment_status IN ('SOA Issued','SOA Sent') THEN 1
             ELSE 2 END ASC,
        b.created_at DESC
")->fetchAll(PDO::FETCH_ASSOC);

// Load all Engagements for Recurring Control & Manual SOA creation
$engagements = $pdo->query("
    SELECT e.*, c.name AS client_name, c.client_code
    FROM ops_engagements e
    JOIN ops_clients c ON c.id = e.client_id
    WHERE e.status NOT IN ('Archived','Cancelled')
    ORDER BY
        CASE WHEN COALESCE(e.billing_frequency,'One-Time') <> 'One-Time' THEN 0 ELSE 1 END ASC,
        c.name ASC, e.id DESC
")->fetchAll(PDO::FETCH_ASSOC);

// Load Billing Adjustments
$adjustments = $pdo->query("
    SELECT ba.*, b.soa_no, c.name AS client_name, e.ref_no
    FROM billing_adjustments ba
    JOIN ops_billing_ledger b ON b.id = ba.billing_id
    JOIN ops_clients c ON c.id = ba.client_id
    JOIN ops_engagements e ON e.id = ba.engagement_id
    ORDER BY CASE WHEN ba.status = 'Pending' THEN 0 ELSE 1 END ASC, ba.created_at DESC
")->fetchAll(PDO::FETCH_ASSOC);

// Future Scheduled Billings Projection (next 6 months)
$futureProj = ops_project_future_billings($pdo, 6);

// Load itemized Client Advances grouped by billing_id so Issue SOA displays proposal/existing advances cleanly
$billAdvancesMap = [];
try {
    foreach ($pdo->query("SELECT billing_id, category, description, amount, receipt_ref, status FROM billing_advances WHERE status <> 'Disputed' ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC) as $avR) {
        $billAdvancesMap[(int)$avR['billing_id']][] = $avR;
    }
} catch (Throwable $e) {}

// Compute Billing-Only KPIs (Expected, Generated, Unbilled, Completion %)
$expectedTotal  = 0.0;
$generatedTotal = 0.0;
$unbilledTotal  = 0.0;
$unbilledCount  = 0;
$issuedCount    = 0;
$sentCount      = 0;
$byServiceLine  = [];
$byMonthBilled  = [];

foreach ($billings as $b) {
    $adj = (float)($b['adjustment_amount'] ?? 0);
    $adv = (float)($b['advances_amount'] ?? 0);
    $net = max(0, (float)$b['total_fee'] + $adj + $adv);
    $st  = (string)$b['payment_status'];
    $isUnbilled = in_array($st, ['Unbilled', 'Queued for Billing', ''], true);

    $expectedTotal += $net;
    if ($isUnbilled) {
        $unbilledTotal += $net;
        $unbilledCount++;
    } else {
        $generatedTotal += $net;
        $issuedCount++;
        if (!empty($b['soa_sent_at']) || $st === 'SOA Sent') {
            $sentCount++;
        }
    }

    $svc = (string)($b['service_line'] ?: 'Monthly');
    if (!isset($byServiceLine[$svc])) {
        $byServiceLine[$svc] = ['count' => 0, 'expected' => 0.0, 'generated' => 0.0, 'unbilled' => 0.0];
    }
    $byServiceLine[$svc]['count']++;
    $byServiceLine[$svc]['expected'] += $net;
    if ($isUnbilled) $byServiceLine[$svc]['unbilled'] += $net;
    else $byServiceLine[$svc]['generated'] += $net;

    $ym = substr((string)$b['created_at'], 0, 7);
    if (!isset($byMonthBilled[$ym])) {
        $byMonthBilled[$ym] = ['month' => $ym, 'label' => date('F Y', strtotime($ym . '-01')), 'count' => 0, 'generated' => 0.0, 'unbilled' => 0.0];
    }
    $byMonthBilled[$ym]['count']++;
    if ($isUnbilled) $byMonthBilled[$ym]['unbilled'] += $net;
    else $byMonthBilled[$ym]['generated'] += $net;
}
krsort($byMonthBilled);

$completionPct = $expectedTotal > 0 ? round(($generatedTotal / $expectedTotal) * 100, 1) : 0.0;
$activeRetainers = count(array_filter($engagements, fn($e) => (string)($e['billing_frequency'] ?? 'One-Time') !== 'One-Time' && (string)($e['recurring_status'] ?? 'Active') === 'Active'));
$pendingAdjCount = count(array_filter($adjustments, fn($a) => (string)$a['status'] === 'Pending'));

// Load SMTP Failed Email Retry Queue
$failedEmails = [];
try {
    $failedEmails = $pdo->query("SELECT * FROM billing_email_failures WHERE status = 'Failed' ORDER BY updated_at DESC LIMIT 30")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $failedEmails = [];
}

// Load saved Billing Email Defaults
$billEmailDefs = [
    'from_name'       => 'K.M. CASTILLO TAX AND ACCOUNTING SERVICES',
    'default_cc'      => '',
    'default_subject' => 'Statement of Account ({soa_no}) — {client_name}',
    'default_message' => "Please find below your Statement of Account ({soa_no}) for {client_name} in the amount of PHP {amount} (Payment Terms: {terms}, Due: {due_date}).\n\nKindly settle on or before the due date and send your proof of payment to our Collection Team so we can verify your payment, issue your Official Receipt, and proceed with service delivery.",
];
try {
    $stEd = $pdo->prepare('SELECT payload FROM kmc_state_store WHERE store_key = ? LIMIT 1');
    $stEd->execute(['kmc_billing_email_defaults_v1']);
    $rawEd = $stEd->fetchColumn();
    if (is_string($rawEd) && $rawEd !== '') {
        $decEd = json_decode($rawEd, true);
        if (is_array($decEd)) $billEmailDefs = array_merge($billEmailDefs, $decEd);
    }
} catch (Throwable $e) {}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>KMC Billing &amp; Statement of Account Portal</title>
<meta name="description" content="KMC Ecosystem Billing Portal for Statements of Account, recurring retainer schedules, and billing reports.">
<link rel="icon" type="image/png" href="../../KMC%20Website/assets/images/cropped-km-castillo-logo.png">
<style>
  :root {
    --navy:#0B132B; --navy2:#132042; --blue:#1d4ed8; --sky:#0284c7; --teal:#0d9488;
    --green:#16a34a; --amber:#d97706; --red:#dc2626; --slate:#475569; --muted:#64748b;
    --bg:#f1f5f9; --card:#ffffff; --border:#e2e8f0;
  }
  * { box-sizing:border-box; }
  body { margin:0; font-family:'Segoe UI',system-ui,-apple-system,sans-serif; background:var(--bg); color:#0f172a; }
  .layout { display:flex; min-height:100vh; }
  .sidebar { width:260px; background:var(--navy); color:#e2e8f0; display:flex; flex-direction:column; flex-shrink:0; position:sticky; top:0; height:100vh; overflow-y:auto; scrollbar-width:thin; scrollbar-color:rgba(148,163,184,.28) transparent; }
  .sidebar::-webkit-scrollbar { width:5px; }
  .sidebar::-webkit-scrollbar-track { background:transparent; }
  .sidebar::-webkit-scrollbar-thumb { background:rgba(148,163,184,.28); border-radius:999px; }
  .sb-brand { padding:18px 18px 14px; border-bottom:1px solid rgba(255,255,255,.08); }
  .sb-brand h1 { margin:0; font-size:16px; font-weight:800; color:#fff; letter-spacing:.2px; }
  .sb-brand .sub { font-size:11px; color:#93c5fd; margin-top:3px; font-weight:600; }
  .sb-sec { padding:14px 16px 6px; font-size:10px; font-weight:800; letter-spacing:.9px; text-transform:uppercase; color:#64748b; }
  .nav-btn { display:flex; align-items:center; justify-content:space-between; width:calc(100% - 20px); margin:2px 10px; padding:10px 12px; border:0; border-radius:9px; background:transparent; color:#cbd5e1; font-size:13px; font-weight:600; cursor:pointer; text-align:left; text-decoration:none; transition:.15s; }
  .nav-btn:hover { background:rgba(255,255,255,.08); color:#fff; }
  .nav-btn.active { background:var(--blue); color:#fff; box-shadow:0 6px 16px rgba(29,78,216,.35); }
  .nav-badge { background:rgba(255,255,255,.16); color:#fff; font-size:11px; font-weight:700; padding:2px 7px; border-radius:999px; }
  .nav-badge.warn { background:#f59e0b; color:#111827; }
  .sb-foot { margin-top:auto; padding:14px 16px; border-top:1px solid rgba(255,255,255,.08); font-size:12px; }
  .sb-foot .u-name { font-weight:700; color:#fff; }
  .sb-foot .u-role { font-size:11px; color:#94a3b8; }

  .main { flex:1; min-width:0; display:flex; flex-direction:column; }
  .topbar { background:#fff; border-bottom:1px solid var(--border); padding:14px 24px; display:flex; align-items:center; justify-content:space-between; gap:12px; flex-wrap:wrap; position:sticky; top:0; z-index:20; }
  .topbar h2 { margin:0; font-size:18px; font-weight:800; color:#0f172a; }
  .topbar .tb-sub { font-size:12px; color:var(--muted); margin-top:2px; }
  .control-pill { display:inline-flex; align-items:center; gap:6px; background:#eff6ff; border:1px solid #bfdbfe; color:#1e40af; padding:5px 11px; border-radius:999px; font-size:11.5px; font-weight:700; }

  .content { padding:20px 24px 40px; }
  .view-pane { display:none; }
  .view-pane.active { display:block; }

  .kpi-grid { display:grid; grid-template-columns:repeat(auto-fit,minmax(210px,1fr)); gap:14px; margin-bottom:20px; }
  .kpi { background:#fff; border:1px solid var(--border); border-top:4px solid var(--blue); border-radius:12px; padding:16px 18px; box-shadow:0 2px 8px rgba(15,23,42,.04); }
  .kpi.sky { border-top-color:var(--sky); }
  .kpi.amber { border-top-color:var(--amber); }
  .kpi.green { border-top-color:var(--green); }
  .kpi.teal { border-top-color:var(--teal); }
  .kpi .k-lbl { font-size:11px; font-weight:800; text-transform:uppercase; color:var(--muted); letter-spacing:.5px; }
  .kpi .k-val { font-size:24px; font-weight:900; color:#0f172a; margin:6px 0 3px; }
  .kpi .k-sub { font-size:11.5px; color:var(--slate); }

  .card { background:#fff; border:1px solid var(--border); border-radius:12px; padding:18px; margin-bottom:18px; box-shadow:0 2px 8px rgba(15,23,42,.03); }
  .card-hd { display:flex; align-items:center; justify-content:space-between; gap:12px; flex-wrap:wrap; margin-bottom:14px; }
  .card-hd h3 { margin:0; font-size:15px; font-weight:800; color:#0f172a; }
  .card-hd .sub { font-size:12px; color:var(--muted); }

  .toolbar { display:flex; gap:8px; flex-wrap:wrap; align-items:center; margin-bottom:14px; }
  .inp, .sel { padding:8px 11px; border:1.5px solid #cbd5e1; border-radius:8px; font-size:12.5px; background:#fff; color:#0f172a; }
  .inp:focus, .sel:focus { outline:none; border-color:var(--blue); }

  .btn { display:inline-flex; align-items:center; gap:6px; padding:8px 13px; border:0; border-radius:8px; font-size:12.5px; font-weight:700; cursor:pointer; text-decoration:none; transition:.15s; }
  .btn-primary { background:var(--blue); color:#fff; }
  .btn-primary:hover { background:#1e40af; }
  .btn-sky { background:var(--sky); color:#fff; }
  .btn-teal { background:var(--teal); color:#fff; }
  .btn-amber { background:var(--amber); color:#fff; }
  .btn-red { background:var(--red); color:#fff; }
  .btn-ghost { background:#f1f5f9; color:#0f172a; border:1px solid #cbd5e1; }
  .btn-ghost:hover { background:#e2e8f0; }
  .btn-sm { padding:5px 9px; font-size:11.5px; border-radius:6px; }

  .tbl-wrap { overflow-x:auto; }
  table { width:100%; border-collapse:collapse; font-size:12.5px; }
  th { text-align:left; padding:10px 10px; background:#f8fafc; color:#475569; font-size:11px; font-weight:800; text-transform:uppercase; letter-spacing:.4px; border-bottom:1.5px solid var(--border); white-space:nowrap; }
  td { padding:10px 10px; border-bottom:1px solid #f1f5f9; vertical-align:middle; }
  tr:hover td { background:#f8fafc; }
  .num { text-align:right; font-variant-numeric:tabular-nums; font-weight:700; }

  .pill { display:inline-block; padding:3px 9px; border-radius:999px; font-size:11px; font-weight:700; white-space:nowrap; }
  .p-unbilled { background:#fef3c7; color:#92400e; }
  .p-issued { background:#dbeafe; color:#1e40af; }
  .p-sent { background:#e0f2fe; color:#0369a1; }
  .p-paid { background:#dcfce7; color:#166534; }
  .p-partial { background:#f3e8ff; color:#6b21a8; }
  .p-paused { background:#f1f5f9; color:#475569; }
  .p-red { background:#fee2e2; color:#991b1b; }

  .modal-bg { position:fixed; inset:0; background:rgba(15,23,42,.55); display:none; align-items:center; justify-content:center; z-index:999; padding:16px; }
  .modal-bg.open { display:flex; }
  .modal { background:#fff; border-radius:14px; width:100%; max-width:560px; max-height:92vh; overflow-y:auto; box-shadow:0 24px 60px rgba(15,23,42,.25); }
  .modal-hd { padding:16px 20px; border-bottom:1px solid var(--border); display:flex; justify-content:space-between; align-items:center; }
  .modal-hd h3 { margin:0; font-size:16px; font-weight:800; }
  .modal-bd { padding:18px 20px; }
  .modal-ft { padding:14px 20px; border-top:1px solid var(--border); display:flex; justify-content:flex-end; gap:8px; background:#f8fafc; }
  .fg { margin-bottom:12px; }
  .fg label { display:block; font-size:11.5px; font-weight:700; color:#334155; margin-bottom:4px; }
  .fg input, .fg select, .fg textarea { width:100%; padding:8px 10px; border:1.5px solid #cbd5e1; border-radius:8px; font-size:13px; }
  .fg-row { display:grid; grid-template-columns:1fr 1fr; gap:10px; }
  .toast { position:fixed; right:20px; bottom:20px; background:#0f172a; color:#fff; padding:12px 16px; border-radius:10px; font-size:13px; font-weight:600; box-shadow:0 12px 30px rgba(0,0,0,.25); z-index:1200; display:none; max-width:420px; }
  .toast.ok { background:#166534; }
  .toast.err { background:#991b1b; }
  .info-banner { background:#f0f9ff; border:1px solid #bae6fd; border-left:4px solid #0284c7; border-radius:10px; padding:11px 14px; font-size:12.5px; color:#0c4a6e; margin-bottom:16px; }
</style>
</head>
<body>
<div class="layout">
  <aside class="sidebar">
    <div class="sb-brand">
      <h1>KMC Billing Portal</h1>
      <div class="sub">Billing &amp; Statement of Account</div>
    </div>

    <div class="sb-sec">Billing Operations</div>
    <button type="button" class="nav-btn active" data-view="view-overview" data-title="Billing Dashboard" data-sub="Expected Billings, Generated SOAs, Unbilled Queue &amp; Completion Rate">
      <span>📊 Billing Dashboard</span>
    </button>
    <button type="button" class="nav-btn" data-view="view-queue" data-title="Unbilled &amp; Billing Queue" data-sub="Issue SOAs, Email Clients &amp; Monitor Issued Billing Register">
      <span>🧾 Billing Queue</span>
      <?php if ($unbilledCount > 0): ?><span class="nav-badge warn"><?= $unbilledCount ?></span><?php endif; ?>
    </button>
    <button type="button" class="nav-btn" data-view="view-recurring" data-title="Recurring &amp; Retainer Schedules" data-sub="Per-Service Frequency, Billing Day of Month &amp; Future Scheduled Billings">
      <span>🔁 Recurring Schedules</span>
      <span class="nav-badge"><?= $activeRetainers ?></span>
    </button>
    <button type="button" class="nav-btn" data-view="view-adjustments" data-title="Billing Adjustments" data-sub="Credit Memos, Debit Memos &amp; Owner / Admin Approvals">
      <span>⚖️ Adjustments</span>
      <?php if ($pendingAdjCount > 0): ?><span class="nav-badge warn"><?= $pendingAdjCount ?></span><?php endif; ?>
    </button>
    <button type="button" class="nav-btn" data-view="view-reports" data-title="Billing Reports" data-sub="Billing Volume by Service Line, Monthly Summary &amp; CSV Exports">
      <span>📈 Billing Reports</span>
    </button>

    <?php
      $billEff = function_exists('kmc_ac_load_store') && function_exists('kmc_ac_effective_apps')
          ? kmc_ac_effective_apps($me, kmc_ac_load_store($pdo))
          : ['operations' => true, 'crm' => $isAdm, 'collection' => $canCollection, 'hris' => true, 'payroll' => $isAdm];
    ?>
    <div class="sb-sec">Connected Systems</div>
    <a class="nav-btn" href="../Human%20Resources%20Information%20System/portal_select.php" style="color:#34d399;"><span>⇄ Switch Portal</span></a>
    <?php if ($canCollection || !empty($billEff['collection'])): ?>
      <a class="nav-btn" href="../KMC_Collection/index.php"><span>💰 Collection Portal</span></a>
    <?php endif; ?>
    <?php if ($isAdm || !empty($billEff['payables'])): ?>
      <a class="nav-btn" href="../KMC_Payables/index.php"><span>💸 Payables &amp; Disbursement</span></a>
    <?php endif; ?>
    <?php if ($isAdm || !empty($billEff['operations'])): ?>
      <a class="nav-btn" href="../KMC_Operations/index.php"><span>🏢 KMC Operations</span></a>
    <?php endif; ?>
    <?php if ($isAdm || !empty($billEff['crm'])): ?>
      <a class="nav-btn" href="../CRM_and_Proposal_Pipeline/index.php"><span>📣 Marketing Portal</span></a>
    <?php endif; ?>
    <?php if ($isAdm || !empty($billEff['hris'])): ?>
      <a class="nav-btn" href="../Human%20Resources%20Information%20System/index.php"><span>👥 HRIS System</span></a>
    <?php endif; ?>
    <?php if ($isAdm || !empty($billEff['payroll'])): ?>
      <a class="nav-btn" href="../KMC_Payroll/index.php"><span>💳 Payroll System</span></a>
    <?php endif; ?>

    <div class="sb-foot">
      <div class="u-name"><?= ops_e($me['full_name']) ?></div>
      <div class="u-role"><?= ops_e($isAdm ? 'Owner / Administrator' : 'Billing Department') ?></div>
      <a href="logout.php" title="Sign out" style="display:flex;align-items:center;justify-content:center;gap:8px;margin-top:10px;padding:9px 12px;border-radius:8px;background:rgba(239,68,68,.14);border:1px solid rgba(239,68,68,.3);color:#fca5a5;font-size:12.5px;font-weight:700;text-decoration:none;transition:background .15s ease;" onmouseover="this.style.background='rgba(239,68,68,.24)';this.style.color='#fff'" onmouseout="this.style.background='rgba(239,68,68,.14)';this.style.color='#fca5a5'">
        <svg style="width:16px;height:16px;fill:currentColor;" viewBox="0 0 24 24"><path d="M10.09 15.59L11.5 17l5-5-5-5-1.41 1.41L12.67 11H3v2h9.67l-2.58 2.59zM19 3H5c-1.11 0-2 .9-2 2v4h2V5h14v14H5v-4H3v4c0 1.1.89 2 2 2h14c1.1 0 2-.9 2-2V5c0-1.1-.9-2-2-2z"/></svg>
        <span>Sign Out</span>
      </a>
    </div>
  </aside>

  <main class="main">
    <header class="topbar">
      <div>
        <h2 id="pageTitle">Billing Dashboard</h2>
        <div class="tb-sub" id="pageSub">Expected Billings, Generated SOAs, Unbilled Queue &amp; Completion Rate</div>
      </div>
      <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
        <span class="control-pill">🔒 Billing-Only Control · Stops at SOA Issuance</span>
        <?php
          $billNotifs = [];
          if ($unbilledCount > 0) {
              $billNotifs[] = ['lvl' => 'warn', 'title' => "{$unbilledCount} Unbilled Engagement(s) Waiting", 'msg' => 'Total ₱' . number_format($unbilledTotal, 2) . ' queued for SOA issuance.', 'view' => 'view-queue'];
          }
          $unsentIssued = count(array_filter($billings, fn($x) => (string)$x['payment_status'] === 'SOA Issued' && empty($x['soa_sent_at'])));
          if ($unsentIssued > 0) {
              $billNotifs[] = ['lvl' => 'info', 'title' => "{$unsentIssued} Issued SOA(s) Not Yet Emailed", 'msg' => 'Send statements to clients so Collection can follow up.', 'view' => 'view-queue'];
          }
          $next7Str = date('Y-m-d', strtotime('+7 days'));
          $dueSoonRet = array_filter($futureProj['items'], fn($fi) => (string)$fi['billing_date'] <= $next7Str);
          if (count($dueSoonRet) > 0) {
              $billNotifs[] = ['lvl' => 'info', 'title' => count($dueSoonRet) . ' Retainer(s) Due Within 7 Days', 'msg' => 'Upcoming scheduled billing cycles — ₱' . number_format(array_sum(array_column($dueSoonRet, 'amount')), 2) . '.', 'view' => 'view-recurring'];
          }
          if ($pendingAdjCount > 0) {
              $billNotifs[] = ['lvl' => 'danger', 'title' => "{$pendingAdjCount} Pending Billing Adjustment(s)", 'msg' => 'Credit/Debit memo request(s) awaiting Owner / Admin approval.', 'view' => 'view-adjustments'];
          }
        ?>
        <div style="position:relative;">
          <button type="button" class="btn btn-ghost btn-sm" onclick="var p=document.getElementById('billNotifPanel');p.style.display=(p.style.display==='block'?'none':'block');" style="position:relative;padding:7px 11px;" title="Intelligent Billing Alerts">
            🔔 Alerts <?php if (count($billNotifs) > 0): ?><span style="background:#dc2626;color:#fff;font-size:10px;font-weight:800;padding:1px 6px;border-radius:999px;margin-left:4px;"><?= count($billNotifs) ?></span><?php endif; ?>
          </button>
          <div id="billNotifPanel" style="display:none;position:absolute;right:0;top:calc(100% + 6px);width:340px;background:#fff;border:1px solid #cbd5e1;border-radius:12px;box-shadow:0 16px 40px rgba(15,23,42,.18);z-index:300;overflow:hidden;">
            <div style="background:#0B132B;color:#fff;padding:11px 14px;font-size:12.5px;font-weight:800;display:flex;justify-content:space-between;align-items:center;">
              <span>🔔 Intelligent Billing Alerts</span>
              <button type="button" onclick="document.getElementById('billNotifPanel').style.display='none'" style="background:none;border:none;color:#94a3b8;cursor:pointer;font-size:16px;">&times;</button>
            </div>
            <div style="max-height:320px;overflow-y:auto;">
              <?php if (empty($billNotifs)): ?>
                <div style="padding:18px;text-align:center;font-size:12.5px;color:#64748b;">All caught up! No urgent billing alerts.</div>
              <?php else: foreach ($billNotifs as $bn):
                $bc = $bn['lvl'] === 'danger' ? '#dc2626' : ($bn['lvl'] === 'warn' ? '#d97706' : '#0284c7');
              ?>
                <div onclick="document.getElementById('billNotifPanel').style.display='none';switchView('<?= $bn['view'] ?>');" style="padding:11px 14px;border-bottom:1px solid #f1f5f9;border-left:4px solid <?= $bc ?>;cursor:pointer;" onmouseover="this.style.background='#f8fafc'" onmouseout="this.style.background='#fff'">
                  <div style="font-size:12.5px;font-weight:800;color:#0f172a;"><?= ops_e($bn['title']) ?></div>
                  <div style="font-size:11.5px;color:#475569;margin-top:2px;"><?= ops_e($bn['msg']) ?></div>
                </div>
              <?php endforeach; endif; ?>
            </div>
          </div>
        </div>
        <?php if (!empty($failedEmails)): ?>
          <button type="button" class="btn btn-sm" style="background:#fef2f2;color:#b91c1c;border:1px solid #fca5a5;" onclick="openModal('smtpRetryModal')" title="View and 1-click retry failed SOA emails">⚠ SMTP Retry (<?= count($failedEmails) ?>)</button>
        <?php endif; ?>
        <button type="button" class="btn btn-ghost btn-sm" onclick="openModal('billEmailSettingsModal')" title="Configure default SOA email CC, subject &amp; body">⚙ Email Defaults</button>
        <button type="button" class="btn btn-teal btn-sm" onclick="runRecurringNow()">🔁 Run Due Retainers</button>
        <button type="button" class="btn btn-primary btn-sm" onclick="openManualSoaModal()">+ Create Billing / SOA</button>
      </div>
    </header>

    <div class="content">
      <?php
        if (is_file(__DIR__ . '/../shared/pending_client_approvals_banner.php')) {
            require_once __DIR__ . '/../shared/pending_client_approvals_banner.php';
            kmc_render_pending_client_approvals_banner($pdo, !empty($isAdm), 'KMC Billing');
        }
      ?>
      <div class="info-banner">
        <b>Internal Control Policy:</b> The Billing Portal handles <b>SOA / Invoice generation, recurring retainer schedules, email delivery, and billing adjustments</b> only. Once an SOA is issued or sent, it automatically flows to the <b>Collection Portal</b> where authorized Collection personnel verify bank payments and issue Official Receipts.
      </div>

      <!-- VIEW 1: BILLING DASHBOARD -->
      <section class="view-pane active" id="view-overview">
        <div class="kpi-grid">
          <div class="kpi">
            <div class="k-lbl">Expected Billings</div>
            <div class="k-val">₱<?= number_format($expectedTotal, 2) ?></div>
            <div class="k-sub"><?= count($billings) ?> total billing records</div>
          </div>
          <div class="kpi sky">
            <div class="k-lbl">Generated Billings</div>
            <div class="k-val">₱<?= number_format($generatedTotal, 2) ?></div>
            <div class="k-sub"><?= $issuedCount ?> issued · <?= $sentCount ?> emailed</div>
          </div>
          <div class="kpi amber">
            <div class="k-lbl">Unbilled Amount</div>
            <div class="k-val">₱<?= number_format($unbilledTotal, 2) ?></div>
            <div class="k-sub"><?= $unbilledCount ?> awaiting SOA issuance</div>
          </div>
          <div class="kpi green">
            <div class="k-lbl">Billing Completion</div>
            <div class="k-val"><?= number_format($completionPct, 1) ?>%</div>
            <div class="k-sub">Generated / Expected billings</div>
          </div>
          <div class="kpi teal">
            <div class="k-lbl">Next 6 Mos Scheduled</div>
            <div class="k-val">₱<?= number_format((float)$futureProj['total'], 2) ?></div>
            <div class="k-sub"><?= count($futureProj['items']) ?> upcoming retainer cycles (<?= $activeRetainers ?> active)</div>
          </div>
        </div>

        <div style="display:grid;grid-template-columns:1.25fr 1fr;gap:16px;">
          <div class="card">
            <div class="card-hd">
              <div>
                <h3>Unbilled Engagements (Action Required)</h3>
                <div class="sub">Engagements &amp; auto-queued retainers waiting for SOA issuance</div>
              </div>
              <button type="button" class="btn btn-ghost btn-sm" onclick="switchView('view-queue')">Open Full Queue →</button>
            </div>
            <div class="tbl-wrap">
              <table>
                <thead><tr><th>SOA / Ref</th><th>Client</th><th>Frequency</th><th class="num">Amount</th><th>Action</th></tr></thead>
                <tbody>
                  <?php
                    $unbilledSlice = array_slice(array_filter($billings, fn($x) => in_array((string)$x['payment_status'], ['Unbilled','Queued for Billing',''], true)), 0, 8);
                    if (empty($unbilledSlice)):
                  ?>
                    <tr><td colspan="5" style="text-align:center;color:var(--muted);padding:20px;">All queued engagements have been billed.</td></tr>
                  <?php else: foreach ($unbilledSlice as $u):
                    $net = max(0, (float)$u['total_fee'] + (float)($u['adjustment_amount'] ?? 0) + (float)($u['advances_amount'] ?? 0));
                  ?>
                    <tr>
                      <td><b><?= ops_e($u['soa_no']) ?></b><div style="font-size:11px;color:var(--muted);"><?= ops_e($u['ref_no']) ?></div></td>
                      <td><?= ops_e($u['client_name']) ?></td>
                      <td><span class="pill p-issued"><?= ops_e($u['eng_freq']) ?></span></td>
                      <td class="num">₱<?= number_format($net, 2) ?></td>
                      <td><button type="button" class="btn btn-primary btn-sm" onclick='openIssueSoaModal(<?= json_encode($u, JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>Issue SOA</button></td>
                    </tr>
                  <?php endforeach; endif; ?>
                </tbody>
              </table>
            </div>
          </div>

          <div class="card">
            <div class="card-hd">
              <div>
                <h3>Upcoming Monthly Billing Forecast</h3>
                <div class="sub">Projected retainer billings by due month</div>
              </div>
              <button type="button" class="btn btn-ghost btn-sm" onclick="switchView('view-recurring')">Manage Retainers →</button>
            </div>
            <div class="tbl-wrap">
              <table>
                <thead><tr><th>Month</th><th class="num">Cycles</th><th class="num">Expected Amount</th></tr></thead>
                <tbody>
                  <?php if (empty($futureProj['by_month'])): ?>
                    <tr><td colspan="3" style="text-align:center;color:var(--muted);padding:20px;">No active recurring schedules yet.</td></tr>
                  <?php else: foreach ($futureProj['by_month'] as $m): ?>
                    <tr>
                      <td><b><?= ops_e($m['label']) ?></b></td>
                      <td class="num"><?= (int)$m['count'] ?></td>
                      <td class="num">₱<?= number_format((float)$m['amount'], 2) ?></td>
                    </tr>
                  <?php endforeach; endif; ?>
                </tbody>
              </table>
            </div>
          </div>
        </div>
      </section>

      <!-- VIEW 2: UNBILLED & BILLING QUEUE -->
      <section class="view-pane" id="view-queue">
        <div class="card">
          <div class="card-hd">
            <div>
              <h3>Billing &amp; SOA Register</h3>
              <div class="sub">Issue SOAs, send via email, print statements, or request adjustments</div>
            </div>
            <div style="display:flex;gap:8px;flex-wrap:wrap;">
              <a class="btn btn-ghost btn-sm" href="billing_api.php?action=export_soa_register_csv">⬇ Export Register CSV</a>
              <button type="button" class="btn btn-primary btn-sm" onclick="openManualSoaModal()">+ Create Billing / SOA</button>
            </div>
          </div>
          <div class="toolbar">
            <input type="text" class="inp" id="qSearch" placeholder="Search SOA #, client, or ref..." oninput="filterBillingTable()" style="min-width:220px;">
            <select class="sel" id="qStatus" onchange="filterBillingTable()">
              <option value="">All Statuses</option>
              <option value="unbilled">Unbilled / Queued</option>
              <option value="issued">SOA Issued / Sent</option>
              <option value="paid">Partially / Fully Paid (Collection)</option>
            </select>
            <select class="sel" id="qFreq" onchange="filterBillingTable()">
              <option value="">All Frequencies</option>
              <?php foreach (OPS_BILLING_FREQUENCIES as $fq): ?>
                <option value="<?= ops_e($fq) ?>"><?= ops_e($fq) ?></option>
              <?php endforeach; ?>
            </select>
            <select class="sel" id="qSvc" onchange="filterBillingTable()">
              <option value="">All Service Lines</option>
              <?php foreach (OPS_SERVICE_LINES as $sl): ?>
                <option value="<?= ops_e($sl) ?>"><?= ops_e($sl) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="tbl-wrap">
            <table id="billingTable">
              <thead>
                <tr>
                  <th>SOA No / Ref</th>
                  <th>Client</th>
                  <th>Service &amp; Frequency</th>
                  <th class="num">Net Billed</th>
                  <th>Due Date</th>
                  <th>Status</th>
                  <th>Actions</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($billings as $b):
                  $adj = (float)($b['adjustment_amount'] ?? 0);
                  $adv = (float)($b['advances_amount'] ?? 0);
                  $net = max(0, (float)$b['total_fee'] + $adj + $adv);
                  $st  = (string)$b['payment_status'];
                  $isUnb = in_array($st, ['Unbilled', 'Queued for Billing', ''], true);
                  $isPd  = in_array($st, ['Fully Paid', '50% DP Paid', 'Partial'], true);
                  $stGroup = $isUnb ? 'unbilled' : ($isPd ? 'paid' : 'issued');
                  $pillCls = $isUnb ? 'p-unbilled' : ($st === 'Fully Paid' ? 'p-paid' : ($isPd ? 'p-partial' : ($st === 'SOA Sent' ? 'p-sent' : 'p-issued')));
                ?>
                  <tr data-search="<?= ops_e(strtolower($b['soa_no'] . ' ' . $b['client_name'] . ' ' . $b['ref_no'] . ' ' . $b['description'])) ?>"
                      data-status="<?= $stGroup ?>"
                      data-freq="<?= ops_e($b['eng_freq']) ?>"
                      data-svc="<?= ops_e($b['service_line']) ?>">
                    <td>
                      <b><?= ops_e($b['soa_no']) ?></b>
                      <div style="font-size:11px;color:var(--muted);"><?= ops_e($b['ref_no']) ?></div>
                    </td>
                    <td>
                      <b><?= ops_e($b['client_name']) ?></b>
                      <div style="font-size:11px;color:var(--muted);"><?= ops_e($b['client_code']) ?></div>
                    </td>
                    <td>
                      <div><?= ops_e($b['description']) ?></div>
                      <div style="font-size:11px;color:var(--muted);"><?= ops_e($b['service_line']) ?> · <b><?= ops_e($b['eng_freq']) ?></b></div>
                    </td>
                    <td class="num">
                      ₱<?= number_format($net, 2) ?>
                      <?php if ($adv > 0.005): ?>
                        <div style="font-size:10.5px;color:#0f766e;" title="<?= ops_e((string)($b['advances_note'] ?? '')) ?>">+ Adv: ₱<?= number_format($adv, 2) ?></div>
                      <?php endif; ?>
                      <?php if (abs($adj) > 0.005): ?>
                        <div style="font-size:10.5px;color:<?= $adj < 0 ? '#dc2626' : '#0284c7' ?>;">Adj: <?= ($adj > 0 ? '+' : '') . number_format($adj, 2) ?></div>
                      <?php endif; ?>
                    </td>
                    <td><?= ops_e($b['due_date'] ?: '—') ?></td>
                    <td>
                      <span class="pill <?= $pillCls ?>"><?= ops_e($st ?: 'Unbilled') ?></span>
                      <?php if (!empty($b['soa_sent_to'])): ?>
                        <div style="font-size:10.5px;color:var(--muted);">Sent: <?= ops_e($b['soa_sent_to']) ?></div>
                      <?php endif; ?>
                    </td>
                    <td>
                      <div style="display:flex;gap:5px;flex-wrap:wrap;">
                        <?php if ($isUnb): ?>
                          <button type="button" class="btn btn-primary btn-sm" onclick='openIssueSoaModal(<?= json_encode($b, JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>🧾 Issue SOA</button>
                        <?php else: ?>
                          <?php if ((float)$b['amount_paid'] <= 0): ?>
                            <button type="button" class="btn btn-ghost btn-sm" onclick='openIssueSoaModal(<?= json_encode($b, JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>Edit SOA</button>
                          <?php endif; ?>
                          <button type="button" class="btn btn-sky btn-sm" onclick='openEmailSoaModal(<?= json_encode($b, JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'><?= !empty($b['soa_sent_at']) ? '✉ Resend' : '✉ Email' ?></button>
                          <a class="btn btn-ghost btn-sm" target="_blank" href="../KMC_Operations/soa_print.php?id=<?= (int)$b['id'] ?>">🖨 Print</a>
                          <button type="button" class="btn btn-ghost btn-sm" onclick='openAdjustModal(<?= json_encode($b, JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>⚖ Adjust</button>
                        <?php endif; ?>
                      </div>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>
      </section>

      <!-- VIEW 3: RECURRING & RETAINER SCHEDULES -->
      <section class="view-pane" id="view-recurring">
        <div class="card">
          <div class="card-hd">
            <div>
              <h3>Per-Service Billing &amp; Retainer Schedules</h3>
              <div class="sub">Control One-Time, Monthly, Quarterly, Semi-Annual, or Annual billing rules per engagement (default: billed every 20th, due every 5th of next month)</div>
            </div>
            <button type="button" class="btn btn-teal btn-sm" onclick="runRecurringNow()">🔁 Auto-Generate Due Cycles Now</button>
          </div>
          <div class="toolbar">
            <input type="text" class="inp" id="recSearch" placeholder="Search client, ref, or service..." oninput="filterRecTable()" style="min-width:220px;">
            <select class="sel" id="recFreqFilter" onchange="filterRecTable()">
              <option value="">All Frequencies</option>
              <option value="RECURRING">Recurring Only (Monthly/Quarterly/Annual)</option>
              <?php foreach (OPS_BILLING_FREQUENCIES as $fq): ?>
                <option value="<?= ops_e($fq) ?>"><?= ops_e($fq) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="tbl-wrap">
            <table id="recTable">
              <thead>
                <tr>
                  <th>Client</th>
                  <th>Engagement / Service</th>
                  <th>Frequency</th>
                  <th>Billing / Due Day</th>
                  <th>Next Billing Date</th>
                  <th class="num">Fee / Cycle</th>
                  <th>Status</th>
                  <th>Control</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($engagements as $eg):
                  $fq = (string)($eg['billing_frequency'] ?? 'One-Time');
                  $rs = (string)($eg['recurring_status'] ?? 'Active');
                  $bd = (int)($eg['billing_day_of_month'] ?? 20);
                  $dd = (int)($eg['due_day_of_month'] ?? 5);
                ?>
                  <tr data-search="<?= ops_e(strtolower($eg['client_name'] . ' ' . $eg['ref_no'] . ' ' . $eg['title'])) ?>"
                      data-freq="<?= ops_e($fq) ?>">
                    <td><b><?= ops_e($eg['client_name']) ?></b><div style="font-size:11px;color:var(--muted);"><?= ops_e($eg['client_code']) ?></div></td>
                    <td><b><?= ops_e($eg['title']) ?></b><div style="font-size:11px;color:var(--muted);"><?= ops_e($eg['ref_no']) ?> · <?= ops_e($eg['service_line']) ?></div></td>
                    <td><span class="pill <?= $fq === 'One-Time' ? 'p-paused' : 'p-issued' ?>"><?= ops_e($fq) ?></span></td>
                    <td><?= $fq === 'One-Time' ? '—' : "Day {$bd} → Due {$dd}th next mo" ?></td>
                    <td><?= $fq === 'One-Time' ? '—' : ops_e($eg['next_billing_date'] ?: 'Not Set') ?></td>
                    <td class="num">₱<?= number_format((float)$eg['contract_fee'], 2) ?></td>
                    <td><span class="pill <?= $rs === 'Active' ? 'p-paid' : 'p-paused' ?>"><?= ops_e($rs) ?></span></td>
                    <td><button type="button" class="btn btn-ghost btn-sm" onclick='openScheduleModal(<?= json_encode($eg, JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>⚙ Configure</button></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>

        <div class="card">
          <div class="card-hd">
            <div>
              <h3>Future Scheduled Billings (Next 6 Months)</h3>
              <div class="sub">Upcoming retainer cycles that will automatically enter the Billing Queue and Collection Forecast</div>
            </div>
            <a class="btn btn-ghost btn-sm" href="billing_api.php?action=export_future_billings_csv&months=6">⬇ Export Forecast CSV</a>
          </div>
          <div class="tbl-wrap">
            <table>
              <thead><tr><th>Billing Date</th><th>Payment Due Date</th><th>Client</th><th>Service</th><th>Frequency</th><th class="num">Scheduled Fee</th></tr></thead>
              <tbody>
                <?php if (empty($futureProj['items'])): ?>
                  <tr><td colspan="6" style="text-align:center;color:var(--muted);padding:20px;">No upcoming recurring billings scheduled.</td></tr>
                <?php else: foreach (array_slice($futureProj['items'], 0, 60) as $fi): ?>
                  <tr>
                    <td><b><?= ops_e($fi['billing_date']) ?></b></td>
                    <td><?= ops_e($fi['due_date']) ?></td>
                    <td><b><?= ops_e($fi['client_name']) ?></b></td>
                    <td><?= ops_e($fi['title']) ?></td>
                    <td><span class="pill p-issued"><?= ops_e($fi['billing_frequency']) ?></span></td>
                    <td class="num">₱<?= number_format((float)$fi['amount'], 2) ?></td>
                  </tr>
                <?php endforeach; endif; ?>
              </tbody>
            </table>
          </div>
        </div>
      </section>

      <!-- VIEW 4: BILLING ADJUSTMENTS -->
      <section class="view-pane" id="view-adjustments">
        <div class="card">
          <div class="card-hd">
            <div>
              <h3>Billing Adjustments (Credit / Debit Memos)</h3>
              <div class="sub">Submitted by Billing Department · Requires Owner / Administrator approval before applying to AR balances</div>
            </div>
          </div>
          <div class="tbl-wrap">
            <table>
              <thead>
                <tr><th>Date</th><th>SOA No</th><th>Client</th><th>Type</th><th class="num">Amount</th><th>Reason</th><th>Requested By</th><th>Status</th><th>Decision</th></tr>
              </thead>
              <tbody>
                <?php if (empty($adjustments)): ?>
                  <tr><td colspan="9" style="text-align:center;color:var(--muted);padding:20px;">No billing adjustments recorded yet.</td></tr>
                <?php else: foreach ($adjustments as $ad):
                  $st = (string)$ad['status'];
                  $pc = $st === 'Approved' ? 'p-paid' : ($st === 'Rejected' ? 'p-red' : 'p-unbilled');
                ?>
                  <tr>
                    <td><?= ops_e(substr((string)$ad['created_at'], 0, 10)) ?></td>
                    <td><b><?= ops_e($ad['soa_no']) ?></b></td>
                    <td><?= ops_e($ad['client_name']) ?></td>
                    <td><span class="pill <?= $ad['adjustment_type'] === 'Credit Memo' ? 'p-red' : 'p-issued' ?>"><?= ops_e($ad['adjustment_type']) ?></span></td>
                    <td class="num">₱<?= number_format((float)$ad['amount'], 2) ?></td>
                    <td><?= ops_e($ad['reason']) ?></td>
                    <td><?= ops_e($ad['requested_by_name']) ?></td>
                    <td><span class="pill <?= $pc ?>"><?= ops_e($st) ?></span></td>
                    <td>
                      <?php if ($st === 'Pending' && $isAdm): ?>
                        <button type="button" class="btn btn-teal btn-sm" onclick="decideAdjustment(<?= (int)$ad['id'] ?>, 'Approved')">Approve</button>
                        <button type="button" class="btn btn-red btn-sm" onclick="decideAdjustment(<?= (int)$ad['id'] ?>, 'Rejected')">Reject</button>
                      <?php elseif ($st === 'Pending'): ?>
                        <span style="font-size:11px;color:var(--muted);">Awaiting Owner / Admin</span>
                      <?php else: ?>
                        <span style="font-size:11px;color:var(--muted);"><?= ops_e($ad['decided_by_name'] ?: '—') ?></span>
                      <?php endif; ?>
                    </td>
                  </tr>
                <?php endforeach; endif; ?>
              </tbody>
            </table>
          </div>
        </div>
      </section>

      <!-- VIEW 5: BILLING REPORTS -->
      <section class="view-pane" id="view-reports">
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:16px;">
          <div class="card">
            <div class="card-hd">
              <div><h3>Billing Summary by Service Line</h3><div class="sub">Expected vs. Generated vs. Unbilled</div></div>
              <a class="btn btn-ghost btn-sm" href="billing_api.php?action=export_soa_register_csv">⬇ Register CSV</a>
            </div>
            <div class="tbl-wrap">
              <table>
                <thead><tr><th>Service Line</th><th class="num">Count</th><th class="num">Generated</th><th class="num">Unbilled</th></tr></thead>
                <tbody>
                  <?php foreach ($byServiceLine as $svc => $sv): ?>
                    <tr>
                      <td><b><?= ops_e($svc) ?></b></td>
                      <td class="num"><?= (int)$sv['count'] ?></td>
                      <td class="num">₱<?= number_format((float)$sv['generated'], 2) ?></td>
                      <td class="num">₱<?= number_format((float)$sv['unbilled'], 2) ?></td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          </div>

          <div class="card">
            <div class="card-hd">
              <div><h3>Monthly Billing Volume</h3><div class="sub">SOAs created by month</div></div>
              <a class="btn btn-ghost btn-sm" href="billing_api.php?action=export_future_billings_csv&months=12">⬇ 12-Mo Forecast CSV</a>
            </div>
            <div class="tbl-wrap">
              <table>
                <thead><tr><th>Month</th><th class="num">SOAs</th><th class="num">Generated</th><th class="num">Unbilled</th></tr></thead>
                <tbody>
                  <?php foreach ($byMonthBilled as $mb): ?>
                    <tr>
                      <td><b><?= ops_e($mb['label']) ?></b></td>
                      <td class="num"><?= (int)$mb['count'] ?></td>
                      <td class="num">₱<?= number_format((float)$mb['generated'], 2) ?></td>
                      <td class="num">₱<?= number_format((float)$mb['unbilled'], 2) ?></td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          </div>
        </div>
      </section>
    </div>
  </main>
</div>

<!-- MODAL: ISSUE / EDIT SOA -->
<div class="modal-bg" id="issueSoaModal">
  <div class="modal" style="max-width:640px;width:95vw;overflow-x:hidden;">
<?php
  $stdPayTerms = [
    '50% DP / 50% Upon Delivery',
    '100% Full Payment Upon Engagement',
    'Monthly Retainer — Due 5th of Following Month',
    'Quarterly Retainer — Due 5th of Following Month',
    'Semi-Annual Retainer — Due 5th of Following Month',
    'Annual Retainer — Due 5th of Following Month',
    'Net 15 Days',
    'Net 30 Days',
  ];
?>
    <div class="modal-hd" style="background:#0f172a;color:#fff;border-radius:14px 14px 0 0;">
      <div>
        <h3 style="margin:0;font-size:15.5px;">🧾 Issue / Update Statement of Account</h3>
        <div id="issSubClient" style="font-size:11.5px;color:#93c5fd;margin-top:2px;">Set professional fee, optional client advances, payment terms &amp; email dispatch</div>
      </div>
      <button type="button" class="btn btn-sm" style="background:rgba(255,255,255,.15);color:#fff;" onclick="closeModal('issueSoaModal')">✕</button>
    </div>
    <form onsubmit="submitForm(event, 'issue_soa', 'issueSoaModal')">
      <div class="modal-bd">
        <input type="hidden" name="billing_id" id="issBillId">
        <input type="hidden" id="issLabel">
        <input type="hidden" name="advances_json" id="issAdvancesJson" value="[]">

        <!-- Live SOA Summary Strip -->
        <div style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:8px;margin-bottom:14px;padding:10px 12px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;">
          <div>
            <div style="font-size:10px;font-weight:800;color:#64748b;text-transform:uppercase;">Professional Fee</div>
            <div id="issSumFee" style="font-size:15px;font-weight:800;color:#0f172a;margin-top:2px;">₱0.00</div>
          </div>
          <div>
            <div style="font-size:10px;font-weight:800;color:#0f766e;text-transform:uppercase;">+ Client Advances</div>
            <div id="issSumAdv" style="font-size:15px;font-weight:800;color:#0f766e;margin-top:2px;">₱0.00</div>
          </div>
          <div style="text-align:right;">
            <div style="font-size:10px;font-weight:800;color:#1d4ed8;text-transform:uppercase;">Total SOA Payable</div>
            <div id="issSumTotal" style="font-size:16px;font-weight:900;color:#1d4ed8;margin-top:2px;">₱0.00</div>
          </div>
        </div>

        <div class="fg-row">
          <div class="fg"><label>Professional Fee (PHP) *</label><input type="number" step="0.01" min="0.01" name="total_fee" id="issFee" oninput="updateIssLiveSummary()" required></div>
          <div class="fg"><label>Due Date *</label><input type="date" name="due_date" id="issDue" required></div>
        </div>
        <div class="fg">
          <label>Payment Terms *</label>
          <select id="issTermsSel" onchange="syncTermsSelect('issTermsSel','issTerms','issTermsCustom')" required>
            <?php foreach ($stdPayTerms as $pt): ?>
              <option value="<?= ops_e($pt) ?>"><?= ops_e($pt) ?></option>
            <?php endforeach; ?>
            <option value="__CUSTOM__">Custom Payment Terms...</option>
          </select>
          <input type="text" id="issTermsCustom" placeholder="Enter custom payment terms..." oninput="document.getElementById('issTerms').value=this.value" style="display:none;margin-top:6px;">
          <input type="hidden" name="payment_terms" id="issTerms" value="50% DP / 50% Upon Delivery">
        </div>
        <!-- Multiple Client Advances Block (100% Full Payment) -->
        <div style="background:#f0fdfa;border:1px solid #99f6e4;border-radius:10px;padding:10px 12px;margin-top:10px;">
          <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;">
            <span style="font-size:12.5px;font-weight:800;color:#0f766e;">💳 Client Advances / Reimbursements (Optional — Multiple, 100% Full Payment)</span>
            <button type="button" class="btn btn-sm" style="background:#0d9488;color:#fff;" onclick="addIssAdvanceRow()">+ Add Advance</button>
          </div>
          <div id="issExistingAdvBox" style="display:none;margin-top:8px;padding:8px 10px;background:#fff;border:1px solid #5eead4;border-radius:8px;font-size:11.5px;color:#0f172a;"></div>
          <div id="issAdvList" style="display:flex;flex-direction:column;gap:7px;margin-top:8px;"></div>
        </div>

        <div style="background:#f0f9ff;border:1px solid #bae6fd;border-radius:10px;padding:10px 12px;margin-top:10px;">
          <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;">
            <label style="display:flex;align-items:center;gap:8px;font-size:12.5px;font-weight:700;color:#0369a1;cursor:pointer;margin:0;">
              <input type="checkbox" name="also_email" id="issAlsoEmail" value="1" checked onchange="toggleIssEmailFields()" style="width:auto;">
              <span>✉️ Email SOA to client immediately upon issuing (Default Enabled)</span>
            </label>
            <button type="button" onclick="closeModal('issueSoaModal');openModal('billEmailSettingsModal');" style="background:none;border:none;color:#1d4ed8;font-size:11px;font-weight:700;cursor:pointer;padding:0;">⚙ Edit Defaults</button>
          </div>
          <div id="issEmailFields" style="display:block;margin-top:10px;">
            <div style="margin-bottom:8px;">
              <label style="display:flex;align-items:center;gap:7px;font-size:12px;font-weight:700;color:#1e3a8a;cursor:pointer;margin:0;">
                <input type="checkbox" name="attach_proposal" id="issAttachProposal" value="1" checked style="width:auto;">
                <span>📎 Include Official Proposal &amp; Advances Breakdown in Email (Default)</span>
              </label>
            </div>
            <div class="fg" style="margin-bottom:8px;"><label>Client Email (To) *</label><input type="email" name="to_email" id="issToEmail" placeholder="client@company.com"></div>
            <div class="fg" style="margin-bottom:8px;"><label>CC Email(s) <span style="font-weight:500;color:#64748b;">(optional, comma-separated)</span></label><input type="text" name="cc_emails" id="issCcEmails" placeholder="e.g. billing@company.com"></div>
            <div class="fg" style="margin-bottom:8px;"><label>Email Subject</label><input type="text" name="email_subject" id="issEmailSubj"></div>
            <div class="fg" style="margin-bottom:0;"><label>Generated Email Body (Editable)</label><textarea name="custom_note" id="issEmailBody" rows="4" style="line-height:1.45;"></textarea></div>
          </div>
        </div>
      </div>
      <div class="modal-ft">
        <button type="button" class="btn btn-ghost" onclick="closeModal('issueSoaModal')">Cancel</button>
        <button type="submit" class="btn btn-primary" id="issSubmitBtn">Save &amp; Issue SOA</button>
      </div>
    </form>
  </div>
</div>

<!-- MODAL: ADD CLIENT ADVANCE ON TOP OF BILLING -->
<div class="modal-bg" id="advanceModal">
  <div class="modal">
    <div class="modal-hd"><h3>💳 Add Client Advance / Reimbursement</h3><button type="button" class="btn btn-ghost btn-sm" onclick="closeModal('advanceModal')">✕</button></div>
    <form onsubmit="submitForm(event, 'add_advance', 'advanceModal')">
      <div class="modal-bd">
        <input type="hidden" name="billing_id" id="advBillId">
        <div class="fg"><label>SOA / Client</label><input type="text" id="advLabel" readonly style="background:#f8fafc;"></div>
        <div class="fg-row">
          <div class="fg">
            <label>Advance Category *</label>
            <select name="category" required>
              <option value="Government / BIR / SEC Fee">Government / BIR / SEC Fee</option>
              <option value="LGU / Mayor's Permit Fee">LGU / Mayor's Permit Fee</option>
              <option value="Notarial / Legal Fee">Notarial / Legal Fee</option>
              <option value="Courier / Printing / Supplies">Courier / Printing / Supplies</option>
              <option value="Other Reimbursable Advance">Other Reimbursable Advance</option>
            </select>
          </div>
          <div class="fg"><label>Advance Amount (PHP) *</label><input type="number" step="0.01" min="0.01" name="amount" required placeholder="0.00"></div>
        </div>
        <div class="fg"><label>Description / Particulars *</label><input type="text" name="description" required placeholder="e.g. BIR Filing Penalty / SEC Registration Fee / Notarization"></div>
        <div class="fg"><label>Receipt / Voucher Reference (Optional)</label><input type="text" name="receipt_ref" placeholder="e.g. OR #99214 / PCV-018"></div>
        <div style="font-size:11.5px;color:#0f766e;background:#f0fdfa;border:1px solid #99f6e4;padding:8px 10px;border-radius:8px;">
          Added ON TOP of the service fee and automatically queued in <b>KMC Collection</b> for validation &amp; collection.
        </div>
      </div>
      <div class="modal-ft">
        <button type="button" class="btn btn-ghost" onclick="closeModal('advanceModal')">Cancel</button>
        <button type="submit" class="btn btn-primary">+ Add Advance to SOA</button>
      </div>
    </form>
  </div>
</div>

<!-- MODAL: BILLING EMAIL DEFAULT SETTINGS -->
<div class="modal-bg" id="billEmailSettingsModal">
  <div class="modal">
    <div class="modal-hd"><h3>⚙ Billing Email Default Settings</h3><button type="button" class="btn btn-ghost btn-sm" onclick="closeModal('billEmailSettingsModal')">✕</button></div>
    <form onsubmit="submitForm(event, 'save_billing_email_settings', 'billEmailSettingsModal')">
      <div class="modal-bd">
        <div class="fg"><label>Default Sender Display Name *</label><input type="text" name="default_from_name" required value="<?= ops_e($billEmailDefs['from_name']) ?>"></div>
        <div class="fg"><label>Default CC Email(s) <span style="font-weight:500;color:#64748b;">(comma-separated, optional)</span></label><input type="text" name="default_cc" value="<?= ops_e($billEmailDefs['default_cc']) ?>" placeholder="e.g. management@kmcastillo.com, billing@kmcastillo.com"></div>
        <div class="fg"><label>Default Email Subject Template *</label><input type="text" name="default_subject" required value="<?= ops_e($billEmailDefs['default_subject']) ?>"></div>
        <div class="fg">
          <label>Default Email Body Template</label>
          <textarea name="default_message" rows="5" style="line-height:1.45;"><?= ops_e($billEmailDefs['default_message']) ?></textarea>
          <div style="font-size:11px;color:#64748b;margin-top:4px;">Placeholders: <code>{soa_no}</code>, <code>{client_name}</code>, <code>{amount}</code>, <code>{due_date}</code>, <code>{terms}</code></div>
        </div>
      </div>
      <div class="modal-ft">
        <button type="button" class="btn btn-ghost" onclick="closeModal('billEmailSettingsModal')">Cancel</button>
        <button type="submit" class="btn btn-primary">💾 Save Email Defaults</button>
      </div>
    </form>
  </div>
</div>

<!-- MODAL: EMAIL SOA -->
<div class="modal-bg" id="emailSoaModal">
  <div class="modal">
    <div class="modal-hd"><h3>Email Statement of Account to Client</h3><button type="button" class="btn btn-ghost btn-sm" onclick="closeModal('emailSoaModal')">✕</button></div>
    <form onsubmit="submitForm(event, 'send_soa_email', 'emailSoaModal')">
      <div class="modal-bd">
        <input type="hidden" name="billing_id" id="emBillId">
        <div class="fg"><label>Client Email (To) *</label><input type="email" name="to_email" id="emTo" required></div>
        <div class="fg"><label>CC Email(s) <span style="font-weight:500;color:#64748b;">(optional, comma-separated)</span></label><input type="text" name="cc_emails" id="emCc" placeholder="e.g. accounting@company.com"></div>
        <div class="fg"><label>Email Subject</label><input type="text" name="subject" id="emSubj"></div>
        <div class="fg-row">
          <div class="fg">
            <label>Payment Terms</label>
            <select id="emTermsSel" onchange="syncTermsSelect('emTermsSel','emTerms','emTermsCustom')">
              <?php foreach ($stdPayTerms as $pt): ?>
                <option value="<?= ops_e($pt) ?>"><?= ops_e($pt) ?></option>
              <?php endforeach; ?>
              <option value="__CUSTOM__">Custom Payment Terms...</option>
            </select>
            <input type="text" id="emTermsCustom" placeholder="Enter custom payment terms..." oninput="document.getElementById('emTerms').value=this.value" style="display:none;margin-top:6px;">
            <input type="hidden" name="payment_terms" id="emTerms" value="50% DP / 50% Upon Delivery">
          </div>
          <div class="fg"><label>Due Date</label><input type="date" name="due_date" id="emDue"></div>
        </div>
        <div class="fg"><label>Cover Message (Editable)</label><textarea name="custom_note" id="emNote" rows="3" placeholder="Additional billing instructions..."></textarea></div>
      </div>
      <div class="modal-ft">
        <button type="button" class="btn btn-ghost" onclick="closeModal('emailSoaModal')">Cancel</button>
        <button type="submit" class="btn btn-sky">Send SOA Email</button>
      </div>
    </form>
  </div>
</div>

<!-- MODAL: CREATE MANUAL SOA -->
<div class="modal-bg" id="manualSoaModal">
  <div class="modal">
    <div class="modal-hd"><h3>Create Billing / Statement of Account</h3><button type="button" class="btn btn-ghost btn-sm" onclick="closeModal('manualSoaModal')">✕</button></div>
    <form onsubmit="submitForm(event, 'create_manual_soa', 'manualSoaModal')">
      <div class="modal-bd">
        <div class="fg">
          <label>Select Engagement *</label>
          <select name="engagement_id" id="manEngSel" onchange="prefillManualSoa()" required>
            <option value="">-- Choose Client &amp; Engagement --</option>
            <?php foreach ($engagements as $eg): ?>
              <option value="<?= (int)$eg['id'] ?>" data-fee="<?= (float)$eg['contract_fee'] ?>" data-title="<?= ops_e($eg['title']) ?>" data-freq="<?= ops_e($eg['billing_frequency'] ?? 'One-Time') ?>">
                <?= ops_e($eg['client_name']) ?> — <?= ops_e($eg['ref_no']) ?> (<?= ops_e($eg['title']) ?>)
              </option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="fg"><label>Billing Description *</label><input type="text" name="description" id="manDesc" required></div>
        <div class="fg-row">
          <div class="fg"><label>Amount (PHP) *</label><input type="number" step="0.01" min="0.01" name="total_fee" id="manFee" required></div>
          <div class="fg"><label>Due Date *</label><input type="date" name="due_date" value="<?= date('Y-m-d', strtotime('+15 days')) ?>" required></div>
        </div>
        <div class="fg-row">
          <div class="fg">
            <label>Payment Terms *</label>
            <select id="manTermsSel" onchange="syncTermsSelect('manTermsSel','manTerms','manTermsCustom')">
              <?php foreach ($stdPayTerms as $pt): ?>
                <option value="<?= ops_e($pt) ?>"><?= ops_e($pt) ?></option>
              <?php endforeach; ?>
              <option value="__CUSTOM__">Custom Payment Terms...</option>
            </select>
            <input type="text" id="manTermsCustom" placeholder="Enter custom payment terms..." oninput="document.getElementById('manTerms').value=this.value" style="display:none;margin-top:6px;">
            <input type="hidden" name="payment_terms" id="manTerms" value="50% DP / 50% Upon Delivery">
          </div>
          <div class="fg">
            <label>Initial Status</label>
            <select name="initial_status">
              <option value="SOA Issued">SOA Issued (Send to Collection)</option>
              <option value="Unbilled">Save as Unbilled Draft</option>
            </select>
          </div>
        </div>
      </div>
      <div class="modal-ft">
        <button type="button" class="btn btn-ghost" onclick="closeModal('manualSoaModal')">Cancel</button>
        <button type="submit" class="btn btn-primary">Create SOA</button>
      </div>
    </form>
  </div>
</div>

<!-- MODAL: CONFIGURE RECURRING SCHEDULE -->
<div class="modal-bg" id="scheduleModal">
  <div class="modal">
    <div class="modal-hd"><h3>Configure Per-Service Billing Schedule</h3><button type="button" class="btn btn-ghost btn-sm" onclick="closeModal('scheduleModal')">✕</button></div>
    <form onsubmit="submitForm(event, 'update_recurring_schedule', 'scheduleModal')">
      <div class="modal-bd">
        <input type="hidden" name="engagement_id" id="schEngId">
        <div class="fg"><label>Client / Service</label><input type="text" id="schLabel" readonly style="background:#f8fafc;"></div>
        <div class="fg-row">
          <div class="fg">
            <label>Billing Frequency *</label>
            <select name="billing_frequency" id="schFreq">
              <?php foreach (OPS_BILLING_FREQUENCIES as $fq): ?>
                <option value="<?= ops_e($fq) ?>"><?= ops_e($fq) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="fg">
            <label>Schedule Status</label>
            <select name="recurring_status" id="schStatus">
              <option value="Active">Active</option>
              <option value="Paused">Paused</option>
              <option value="Completed">Completed</option>
            </select>
          </div>
        </div>
        <div class="fg-row">
          <div class="fg">
            <label>Billing Day of Month (1–28)</label>
            <input type="number" name="billing_day_of_month" id="schBillDay" min="1" max="28" value="20">
          </div>
          <div class="fg">
            <label>Due Day (Next Month, 1–28)</label>
            <input type="number" name="due_day_of_month" id="schDueDay" min="1" max="28" value="5">
          </div>
        </div>
        <div class="fg-row">
          <div class="fg"><label>Next Billing Date</label><input type="date" name="next_billing_date" id="schNextDate"></div>
          <div class="fg"><label>Fee per Cycle (PHP)</label><input type="number" step="0.01" min="0" name="contract_fee" id="schFee"></div>
        </div>
      </div>
      <div class="modal-ft">
        <button type="button" class="btn btn-ghost" onclick="closeModal('scheduleModal')">Cancel</button>
        <button type="submit" class="btn btn-primary">Save Schedule</button>
      </div>
    </form>
  </div>
</div>

<!-- MODAL: REQUEST BILLING ADJUSTMENT -->
<div class="modal-bg" id="adjustModal">
  <div class="modal">
    <div class="modal-hd"><h3>Request Billing Adjustment</h3><button type="button" class="btn btn-ghost btn-sm" onclick="closeModal('adjustModal')">✕</button></div>
    <form onsubmit="submitForm(event, 'request_adjustment', 'adjustModal')">
      <div class="modal-bd">
        <input type="hidden" name="billing_id" id="adjBillId">
        <div class="fg"><label>SOA / Client</label><input type="text" id="adjLabel" readonly style="background:#f8fafc;"></div>
        <div class="fg-row">
          <div class="fg">
            <label>Adjustment Type *</label>
            <select name="adjustment_type">
              <option value="Credit Memo">Credit Memo (Reduce Billed Amount)</option>
              <option value="Debit Memo">Debit Memo (Increase Billed Amount)</option>
            </select>
          </div>
          <div class="fg"><label>Amount (PHP) *</label><input type="number" step="0.01" min="0.01" name="amount" required></div>
        </div>
        <div class="fg"><label>Reason / Justification *</label><textarea name="reason" rows="3" required placeholder="Explain reason for credit/debit adjustment..."></textarea></div>
      </div>
      <div class="modal-ft">
        <button type="button" class="btn btn-ghost" onclick="closeModal('adjustModal')">Cancel</button>
        <button type="submit" class="btn btn-amber">Submit for Owner / Admin Approval</button>
      </div>
    </form>
  </div>
</div>

<div class="toast" id="toastBox"></div>

<!-- MODAL: SMTP FAILED EMAIL RETRY QUEUE -->
<div class="modal-bg" id="smtpRetryModal">
  <div class="modal" style="max-width:680px;width:95vw;">
    <div class="modal-hd" style="background:#7f1d1d;color:#fff;border-radius:14px 14px 0 0;">
      <div>
        <h3 style="margin:0;color:#fff;">⚠ SMTP Failed Email Retry Queue (<?= count($failedEmails) ?>)</h3>
        <div style="font-size:11.5px;color:#fecaca;margin-top:2px;">1-click resend any SOA emails that failed or timed out during SMTP dispatch</div>
      </div>
      <button type="button" class="btn btn-ghost btn-sm" style="background:rgba(255,255,255,0.14);color:#fff;border:none;" onclick="closeModal('smtpRetryModal')">✕</button>
    </div>
    <div class="modal-bd" style="max-height:65vh;overflow-y:auto;">
      <?php if (empty($failedEmails)): ?>
        <div style="text-align:center;color:var(--muted);padding:24px;">All SOA emails delivered cleanly — no failed emails in queue.</div>
      <?php else: foreach ($failedEmails as $fe): ?>
        <div style="border:1px solid #fecaca;background:#fff;border-radius:10px;padding:12px 14px;margin-bottom:10px;display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;">
          <div style="flex:1;min-width:240px;">
            <div style="font-size:13px;font-weight:800;color:#0f172a;"><?= ops_e($fe['soa_no']) ?> — <?= ops_e($fe['client_name']) ?></div>
            <div style="font-size:11.5px;color:#475569;margin-top:2px;">To: <b><?= ops_e($fe['to_email']) ?></b><?= !empty($fe['cc_emails']) ? ' · CC: ' . ops_e($fe['cc_emails']) : '' ?> · Retries: <?= (int)$fe['retry_count'] ?></div>
            <div style="font-size:11px;color:#b91c1c;margin-top:3px;">Reason: <?= ops_e($fe['error_message'] ?: 'SMTP connection timeout') ?></div>
          </div>
          <div style="display:flex;gap:6px;flex-shrink:0;">
            <button type="button" class="btn btn-primary btn-sm" onclick="retryFailedEmail(<?= (int)$fe['id'] ?>, this)">↻ Retry Send</button>
            <button type="button" class="btn btn-ghost btn-sm" onclick="dismissFailedEmail(<?= (int)$fe['id'] ?>)">Dismiss</button>
          </div>
        </div>
      <?php endforeach; endif; ?>
    </div>
  </div>
</div>

<script>
const CSRF = <?= json_encode($csrf) ?>;

function showToast(msg, ok = true) {
  if (!msg) return;
  if (!document.getElementById('kmcToastStyle')) {
    const st = document.createElement('style');
    st.id = 'kmcToastStyle';
    st.textContent = '.kmc-toast-stack{position:fixed;bottom:22px;right:22px;z-index:99999;display:flex;flex-direction:column;gap:10px;max-width:440px;pointer-events:none;}.kmc-toast{pointer-events:auto;display:flex;align-items:flex-start;gap:10px;padding:13px 16px;border-radius:12px;font-size:13px;font-weight:700;line-height:1.4;background:#0f172a;color:#f8fafc;border-left:4px solid #22c55e;box-shadow:0 14px 36px rgba(15,23,42,.28);animation:kmcToastIn .24s cubic-bezier(.16,1,.3,1);transition:opacity .25s ease,transform .25s ease;}.kmc-toast.err{background:#7f1d1d;color:#fef2f2;border-left-color:#f87171;}.kmc-toast-icon{font-size:15px;line-height:1.2;flex-shrink:0;color:#4ade80;}.kmc-toast.err .kmc-toast-icon{color:#fca5a5;}.kmc-toast-msg{flex:1;word-break:break-word;}.kmc-toast-close{background:transparent;border:none;color:rgba(255,255,255,.65);font-size:16px;line-height:1;cursor:pointer;padding:0 2px;flex-shrink:0;}.kmc-toast-close:hover{color:#fff;}@keyframes kmcToastIn{from{opacity:0;transform:translateY(14px) scale(.97);}to{opacity:1;transform:translateY(0) scale(1);}}';
    document.head.appendChild(st);
  }
  let stack = document.getElementById('kmcToastStack');
  if (!stack) {
    stack = document.createElement('div');
    stack.id = 'kmcToastStack';
    stack.className = 'kmc-toast-stack';
    stack.setAttribute('aria-live', 'polite');
    document.body.appendChild(stack);
  }
  const isErr = !ok;
  const el = document.createElement('div');
  el.className = 'kmc-toast' + (isErr ? ' err' : '');
  const icon = document.createElement('span');
  icon.className = 'kmc-toast-icon';
  icon.textContent = isErr ? '⚠' : '✓';
  const body = document.createElement('span');
  body.className = 'kmc-toast-msg';
  body.textContent = msg;
  const closeBtn = document.createElement('button');
  closeBtn.type = 'button';
  closeBtn.className = 'kmc-toast-close';
  closeBtn.setAttribute('aria-label', 'Dismiss notification');
  closeBtn.textContent = '×';
  const dismiss = () => { el.style.opacity = '0'; el.style.transform = 'translateY(8px)'; setTimeout(() => el.remove(), 260); };
  closeBtn.addEventListener('click', dismiss);
  el.appendChild(icon); el.appendChild(body); el.appendChild(closeBtn);
  stack.appendChild(el);
  let timer = setTimeout(dismiss, isErr ? 9000 : 5500);
  el.addEventListener('mouseenter', () => clearTimeout(timer));
  el.addEventListener('mouseleave', () => { timer = setTimeout(dismiss, 2500); });
}

function switchView(id) {
  document.querySelectorAll('.view-pane').forEach(p => p.classList.toggle('active', p.id === id));
  document.querySelectorAll('.nav-btn[data-view]').forEach(b => {
    const active = b.getAttribute('data-view') === id;
    b.classList.toggle('active', active);
    if (active) {
      document.getElementById('pageTitle').textContent = b.getAttribute('data-title') || '';
      document.getElementById('pageSub').textContent = b.getAttribute('data-sub') || '';
    }
  });
}
document.querySelectorAll('.nav-btn[data-view]').forEach(b => b.addEventListener('click', () => switchView(b.getAttribute('data-view'))));

function openModal(id) { document.getElementById(id).classList.add('open'); }
function closeModal(id) { document.getElementById(id).classList.remove('open'); }

function syncTermsSelect(selId, hiddenId, customId) {
  const sel = document.getElementById(selId);
  const hid = document.getElementById(hiddenId);
  const cus = document.getElementById(customId);
  if (!sel || !hid || !cus) return;
  if (sel.value === '__CUSTOM__') {
    cus.style.display = 'block';
    cus.required = true;
    hid.value = cus.value;
    cus.focus();
  } else {
    cus.style.display = 'none';
    cus.required = false;
    hid.value = sel.value;
  }
}

function setTermsValue(selId, hiddenId, customId, val) {
  const sel = document.getElementById(selId);
  const hid = document.getElementById(hiddenId);
  const cus = document.getElementById(customId);
  if (!sel || !hid || !cus) return;
  const v = (val || '').trim() || '50% DP / 50% Upon Delivery';
  const hasOpt = Array.from(sel.options).some(o => o.value === v);
  if (hasOpt) {
    sel.value = v;
    cus.style.display = 'none';
    cus.required = false;
    cus.value = '';
    hid.value = v;
  } else {
    sel.value = '__CUSTOM__';
    cus.style.display = 'block';
    cus.required = true;
    cus.value = v;
    hid.value = v;
  }
}

function defaultTermsForFreq(freq) {
  if (freq === 'Monthly') return 'Monthly Retainer — Due 5th of Following Month';
  if (freq === 'Quarterly') return 'Quarterly Retainer — Due 5th of Following Month';
  if (freq === 'Semi-Annual') return 'Semi-Annual Retainer — Due 5th of Following Month';
  if (freq === 'Annual') return 'Annual Retainer — Due 5th of Following Month';
  return '50% DP / 50% Upon Delivery';
}

const BILL_EMAIL_DEFAULTS = <?= json_encode($billEmailDefs, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
let activeIssRow = null;

function applyBillEmailTpl(tpl, vars) {
  return String(tpl || '')
    .replace(/\{soa_no\}/gi, vars.soa_no || '')
    .replace(/\{client_name\}/gi, vars.client_name || '')
    .replace(/\{amount\}/gi, vars.amount || '0.00')
    .replace(/\{due_date\}/gi, vars.due_date || '')
    .replace(/\{terms\}/gi, vars.terms || '');
}

function refreshIssGeneratedEmail() {
  if (!activeIssRow) return;
  const feeNum = Number(document.getElementById('issFee').value || activeIssRow.total_fee || 0);
  const exItems = BILL_ADVANCES_MAP[String(activeIssRow.id)] || [];
  let newAdvs = [];
  try { newAdvs = JSON.parse(document.getElementById('issAdvancesJson')?.value || '[]') || []; } catch (e) {}
  const allAdvs = [...exItems, ...newAdvs];
  let advTot = allAdvs.reduce((s, a) => s + (Number(a.amount || 0)), 0);
  if (advTot <= 0 && Number(activeIssRow.advances_amount || 0) > 0) advTot = Number(activeIssRow.advances_amount || 0);
  const adjNum = Number(activeIssRow.adjustment_amount || 0);
  const grandTot = Math.max(0, feeNum + adjNum + advTot);
  const fmtPhp = v => 'PHP ' + Number(v || 0).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

  const vars = {
    soa_no: activeIssRow.soa_no || '',
    client_name: activeIssRow.client_name || '',
    amount: grandTot.toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 }),
    due_date: document.getElementById('issDue').value || activeIssRow.due_date || '',
    terms: document.getElementById('issTerms').value || activeIssRow.payment_terms || '50% DP / 50% Upon Delivery',
  };
  let bodyTxt = applyBillEmailTpl(BILL_EMAIL_DEFAULTS.default_message, vars);
  let breakdown = `\n\nBILLING BREAKDOWN (${vars.soa_no}):\n- Professional / Service Fee: ${fmtPhp(feeNum)}`;
  if (advTot > 0.005) {
    breakdown += `\n- Client Advances / Reimbursements (100% Full Payment): ${fmtPhp(advTot)}`;
    allAdvs.forEach(a => {
      if (Number(a.amount || 0) > 0) {
        breakdown += `\n   • ${a.category || 'Advance'} — ${a.description || a.category || 'Reimbursable'}: ${fmtPhp(a.amount)}`;
      }
    });
  }
  if (Math.abs(adjNum) > 0.005) {
    breakdown += `\n- Approved Adjustment: ${adjNum < 0 ? '-' : '+'}${fmtPhp(Math.abs(adjNum))}`;
  }
  breakdown += `\nTOTAL AMOUNT DUE: ${fmtPhp(grandTot)}`;

  document.getElementById('issEmailSubj').value = applyBillEmailTpl(BILL_EMAIL_DEFAULTS.default_subject, vars);
  document.getElementById('issEmailBody').value = bodyTxt + breakdown;
}

function toggleIssEmailFields() {
  const chk = document.getElementById('issAlsoEmail');
  const box = document.getElementById('issEmailFields');
  const to  = document.getElementById('issToEmail');
  const btn = document.getElementById('issSubmitBtn');
  const on  = !!(chk && chk.checked);
  if (box) box.style.display = on ? 'block' : 'none';
  if (to) to.required = on;
  if (btn) btn.textContent = on ? 'Save, Issue & Email SOA' : 'Save & Issue SOA';
  if (on) refreshIssGeneratedEmail();
}

function addIssAdvanceRow() {
  const list = document.getElementById('issAdvList');
  if (!list) return;
  const div = document.createElement('div');
  div.className = 'iss-adv-row';
  div.style.cssText = 'display:flex;flex-direction:column;gap:6px;background:#fff;border:1px solid #99f6e4;border-radius:8px;padding:8px 10px;box-sizing:border-box;max-width:100%;';
  div.innerHTML = `
    <div style="display:grid;grid-template-columns:minmax(0,1.4fr) minmax(0,1fr) auto;gap:6px;align-items:center;">
      <select class="ia-cat" onchange="updateIssLiveSummary()" style="width:100%;min-width:0;box-sizing:border-box;padding:6px 8px;border:1px solid #cbd5e1;border-radius:6px;font-size:12px;">
        <option value="Government / BIR / SEC Fee">Gov / BIR / SEC Fee</option>
        <option value="LGU / Mayor's Permit Fee">LGU / Permit Fee</option>
        <option value="Notarial / Legal Fee">Notarial / Legal Fee</option>
        <option value="Transportation / Messenger">Transportation / Messenger</option>
        <option value="Courier / Printing / Supplies">Courier / Print / Supplies</option>
        <option value="Other Reimbursable Advance">Other Reimbursable Advance</option>
      </select>
      <input type="number" step="0.01" min="0" class="ia-amt" placeholder="Amount (PHP)" oninput="updateIssLiveSummary()" style="width:100%;min-width:0;box-sizing:border-box;padding:6px 8px;border:1px solid #cbd5e1;border-radius:6px;font-size:12px;font-weight:700;text-align:right;">
      <button type="button" title="Remove advance" onclick="this.closest('.iss-adv-row').remove();updateIssLiveSummary();" style="border:1px solid #fecaca;background:#fef2f2;color:#b91c1c;border-radius:6px;padding:5px 9px;font-weight:800;cursor:pointer;flex-shrink:0;">✕</button>
    </div>
    <div style="display:grid;grid-template-columns:minmax(0,1.4fr) minmax(0,1fr);gap:6px;align-items:center;">
      <input type="text" class="ia-desc" placeholder="Particulars / Description..." oninput="updateIssLiveSummary()" style="width:100%;min-width:0;box-sizing:border-box;padding:6px 8px;border:1px solid #cbd5e1;border-radius:6px;font-size:12px;">
      <input type="text" class="ia-ref" placeholder="Ref / OR No. (optional)" oninput="updateIssLiveSummary()" style="width:100%;min-width:0;box-sizing:border-box;padding:6px 8px;border:1px solid #cbd5e1;border-radius:6px;font-size:12px;">
    </div>
  `;
  list.appendChild(div);
  updateIssLiveSummary();
}
function updateIssLiveSummary() {
  const fee = parseFloat(document.getElementById('issFee')?.value || '0') || 0;
  const existingAdv = Number(activeIssRow?.advances_amount || 0);
  const arr = [];
  let newAdv = 0;
  document.querySelectorAll('#issAdvList .iss-adv-row').forEach(r => {
    const a = parseFloat(r.querySelector('.ia-amt')?.value || '0') || 0;
    if (a > 0) {
      arr.push({
        category: r.querySelector('.ia-cat')?.value || 'Client Advance',
        description: (r.querySelector('.ia-desc')?.value || '').trim() || (r.querySelector('.ia-cat')?.value || 'Client Advance'),
        receipt_ref: (r.querySelector('.ia-ref')?.value || '').trim(),
        amount: a
      });
      newAdv += a;
    }
  });
  const hid = document.getElementById('issAdvancesJson');
  if (hid) hid.value = JSON.stringify(arr);
  const totAdv = existingAdv + newAdv;
  const fmt = v => '₱' + Number(v || 0).toLocaleString('en-PH', {minimumFractionDigits:2, maximumFractionDigits:2});
  const elF = document.getElementById('issSumFee');
  const elA = document.getElementById('issSumAdv');
  const elT = document.getElementById('issSumTotal');
  if (elF) elF.textContent = fmt(fee);
  if (elA) elA.textContent = fmt(totAdv);
  if (elT) elT.textContent = fmt(fee + totAdv);
  if (activeIssRow && document.getElementById('issAlsoEmail')?.checked) {
    refreshIssGeneratedEmail();
  }
}
const BILL_ADVANCES_MAP = <?= json_encode($billAdvancesMap, JSON_UNESCAPED_UNICODE) ?>;
function openIssueSoaModal(b) {
  activeIssRow = b;
  document.getElementById('issBillId').value = b.id;
  document.getElementById('issLabel').value = b.soa_no + ' — ' + b.client_name;
  const subEl = document.getElementById('issSubClient');
  if (subEl) subEl.textContent = b.client_name + ' · ' + b.soa_no + ' (' + (b.service_line || '') + ')';
  document.getElementById('issFee').value = Number(b.total_fee || 0) > 0 ? Number(b.total_fee).toFixed(2) : '';
  const advList = document.getElementById('issAdvList');
  if (advList) advList.innerHTML = '';
  const hidAdv = document.getElementById('issAdvancesJson');
  if (hidAdv) hidAdv.value = '[]';
  const exBox = document.getElementById('issExistingAdvBox');
  const exItems = BILL_ADVANCES_MAP[String(b.id)] || [];
  if (exBox) {
    if (exItems.length > 0) {
      exBox.style.display = 'block';
      exBox.innerHTML = '<div style="font-weight:800;color:#0f766e;margin-bottom:4px;">Already Attached Advances (From Proposal / Billing):</div>' +
        exItems.map(it => `<div style="display:flex;justify-content:space-between;gap:8px;padding:2px 0;border-bottom:1px dashed #e2e8f0;"><span><b>${it.category}</b> — ${it.description}</span><b style="color:#0f766e;">₱${Number(it.amount||0).toLocaleString('en-PH',{minimumFractionDigits:2})}</b></div>`).join('');
    } else if (Number(b.advances_amount || 0) > 0) {
      exBox.style.display = 'block';
      exBox.innerHTML = `<div style="font-weight:800;color:#0f766e;">Attached Advances: ₱${Number(b.advances_amount).toLocaleString('en-PH',{minimumFractionDigits:2})}</div><div style="color:#475569;">${b.advances_note || ''}</div>`;
    } else {
      exBox.style.display = 'none';
      exBox.innerHTML = '';
    }
  }
  updateIssLiveSummary();
  document.getElementById('issDue').value = b.due_date || new Date(Date.now() + 7*86400000).toISOString().slice(0,10);
  setTermsValue('issTermsSel', 'issTerms', 'issTermsCustom', b.payment_terms || defaultTermsForFreq(b.eng_freq));
  const chk = document.getElementById('issAlsoEmail');
  if (chk) chk.checked = true;
  const attChk = document.getElementById('issAttachProposal');
  if (attChk) attChk.checked = true;
  document.getElementById('issToEmail').value = b.soa_sent_to || b.contact_email || '';
  document.getElementById('issCcEmails').value = BILL_EMAIL_DEFAULTS.default_cc || '';
  refreshIssGeneratedEmail();
  toggleIssEmailFields();
  openModal('issueSoaModal');
}

function openEmailSoaModal(b) {
  document.getElementById('emBillId').value = b.id;
  document.getElementById('emTo').value = b.soa_sent_to || b.contact_email || '';
  document.getElementById('emCc').value = BILL_EMAIL_DEFAULTS.default_cc || '';
  const dueVal = b.due_date || new Date(Date.now() + 7*86400000).toISOString().slice(0,10);
  const termsVal = b.payment_terms || defaultTermsForFreq(b.eng_freq);
  const feeVal = Number(b.total_fee || 0);
  const adjVal = Number(b.adjustment_amount || 0);
  const advVal = Number(b.advances_amount || 0);
  const netAmt = Math.max(0, feeVal + adjVal + advVal);
  const fmtPhp = v => 'PHP ' + Number(v || 0).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  const vars = {
    soa_no: b.soa_no || '',
    client_name: b.client_name || '',
    amount: netAmt.toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 }),
    due_date: dueVal,
    terms: termsVal,
  };
  let emBd = applyBillEmailTpl(BILL_EMAIL_DEFAULTS.default_message, vars);
  emBd += `\n\nBILLING BREAKDOWN (${vars.soa_no}):\n- Professional / Service Fee: ${fmtPhp(feeVal)}`;
  if (advVal > 0.005) {
    emBd += `\n- Client Advances / Reimbursements (100% Full Payment): ${fmtPhp(advVal)}`;
    (BILL_ADVANCES_MAP[String(b.id)] || []).forEach(a => {
      if (Number(a.amount || 0) > 0) emBd += `\n   • ${a.category || 'Advance'} — ${a.description || a.category || 'Reimbursable'}: ${fmtPhp(a.amount)}`;
    });
  }
  if (Math.abs(adjVal) > 0.005) emBd += `\n- Approved Adjustment: ${adjVal < 0 ? '-' : '+'}${fmtPhp(Math.abs(adjVal))}`;
  emBd += `\nTOTAL AMOUNT DUE: ${fmtPhp(netAmt)}`;
  document.getElementById('emSubj').value = applyBillEmailTpl(BILL_EMAIL_DEFAULTS.default_subject, vars);
  setTermsValue('emTermsSel', 'emTerms', 'emTermsCustom', termsVal);
  document.getElementById('emDue').value = dueVal;
  document.getElementById('emNote').value = emBd;
  openModal('emailSoaModal');
}

function openManualSoaModal() { openModal('manualSoaModal'); }
function prefillManualSoa() {
  const sel = document.getElementById('manEngSel');
  const opt = sel.options[sel.selectedIndex];
  if (!opt || !opt.value) return;
  document.getElementById('manDesc').value = opt.getAttribute('data-title') || '';
  document.getElementById('manFee').value = opt.getAttribute('data-fee') || '';
  setTermsValue('manTermsSel', 'manTerms', 'manTermsCustom', defaultTermsForFreq(opt.getAttribute('data-freq') || 'One-Time'));
}

function openScheduleModal(eg) {
  document.getElementById('schEngId').value = eg.id;
  document.getElementById('schLabel').value = eg.client_name + ' — ' + eg.title + ' (' + eg.ref_no + ')';
  document.getElementById('schFreq').value = eg.billing_frequency || 'One-Time';
  document.getElementById('schStatus').value = eg.recurring_status || 'Active';
  document.getElementById('schBillDay').value = eg.billing_day_of_month || 20;
  document.getElementById('schDueDay').value = eg.due_day_of_month || 5;
  document.getElementById('schNextDate').value = eg.next_billing_date || '';
  document.getElementById('schFee').value = Number(eg.contract_fee || 0).toFixed(2);
  openModal('scheduleModal');
}

function openAdjustModal(b) {
  document.getElementById('adjBillId').value = b.id;
  document.getElementById('adjLabel').value = b.soa_no + ' — ' + b.client_name;
  openModal('adjustModal');
}
function openAdvanceModal(b) {
  document.getElementById('advBillId').value = b.id;
  document.getElementById('advLabel').value = b.soa_no + ' — ' + b.client_name + ' (Current Advances: ₱' + Number(b.advances_amount || 0).toLocaleString('en-PH', {minimumFractionDigits:2, maximumFractionDigits:2}) + ')';
  openModal('advanceModal');
}

async function submitForm(e, action, modalId) {
  e.preventDefault();
  const fd = new FormData(e.target);
  fd.append('action', action);
  fd.append('csrf_token', CSRF);
  try {
    const res = await fetch('billing_api.php', { method: 'POST', body: fd, headers: { 'X-CSRF-Token': CSRF, 'X-Requested-With': 'XMLHttpRequest' } });
    const data = await res.json();
    if (!res.ok || !data.ok) { showToast(data.error || 'Action failed.', false); return; }
    closeModal(modalId);
    showToast(data.message || 'Saved successfully!', true);
    setTimeout(() => location.reload(), 700);
  } catch (err) {
    showToast('Network error: ' + err.message, false);
  }
}

async function runRecurringNow() {
  const fd = new FormData();
  fd.append('action', 'run_recurring_billing');
  fd.append('csrf_token', CSRF);
  const res = await fetch('billing_api.php', { method: 'POST', body: fd, headers: { 'X-CSRF-Token': CSRF, 'X-Requested-With': 'XMLHttpRequest' } });
  const data = await res.json();
  if (!res.ok || !data.ok) { showToast(data.error || 'Failed.', false); return; }
  showToast(data.message, true);
  if (data.created > 0) setTimeout(() => location.reload(), 800);
}

async function retryFailedEmail(failId, btn) {
  if (btn) { btn.disabled = true; btn.textContent = 'Sending...'; }
  const fd = new FormData();
  fd.append('action', 'retry_failed_email');
  fd.append('failure_id', failId);
  fd.append('csrf_token', CSRF);
  const res = await fetch('billing_api.php', { method: 'POST', body: fd, headers: { 'X-CSRF-Token': CSRF, 'X-Requested-With': 'XMLHttpRequest' } });
  const data = await res.json();
  if (!res.ok || !data.ok) {
    if (btn) { btn.disabled = false; btn.textContent = '↻ Retry Send'; }
    showToast(data.error || 'Retry failed.', false);
    return;
  }
  showToast(data.message || 'Email retried!', true);
  setTimeout(() => location.reload(), 800);
}

async function dismissFailedEmail(failId) {
  const fd = new FormData();
  fd.append('action', 'dismiss_failed_email');
  fd.append('failure_id', failId);
  fd.append('csrf_token', CSRF);
  const res = await fetch('billing_api.php', { method: 'POST', body: fd, headers: { 'X-CSRF-Token': CSRF, 'X-Requested-With': 'XMLHttpRequest' } });
  const data = await res.json();
  if (!res.ok || !data.ok) { showToast(data.error || 'Dismiss failed.', false); return; }
  showToast(data.message || 'Dismissed.', true);
  setTimeout(() => location.reload(), 600);
}

async function decideAdjustment(id, decision) {
  const remarks = prompt('Optional remarks for ' + decision + ':') || '';
  const fd = new FormData();
  fd.append('action', 'decide_adjustment');
  fd.append('adjustment_id', id);
  fd.append('decision', decision);
  fd.append('remarks', remarks);
  fd.append('csrf_token', CSRF);
  const res = await fetch('billing_api.php', { method: 'POST', body: fd, headers: { 'X-CSRF-Token': CSRF, 'X-Requested-With': 'XMLHttpRequest' } });
  const data = await res.json();
  if (!res.ok || !data.ok) { showToast(data.error || 'Failed.', false); return; }
  showToast(data.message, true);
  setTimeout(() => location.reload(), 700);
}

let _billPage = 1;
const _billPageSize = 50;
function paginateBillingTable(resetPage = false) {
  if (resetPage) _billPage = 1;
  const tbl = document.getElementById('billingTable');
  if (!tbl) return;
  const matched = Array.from(tbl.querySelectorAll('tbody tr')).filter(tr => tr.dataset.filterOk !== '0');
  const total = matched.length;
  const pages = Math.max(1, Math.ceil(total / _billPageSize));
  if (_billPage > pages) _billPage = pages;
  const start = (_billPage - 1) * _billPageSize;
  const end = start + _billPageSize;
  matched.forEach((tr, idx) => { tr.style.display = (idx >= start && idx < end) ? '' : 'none'; });
  let bar = document.getElementById('billPagerBar');
  if (!bar) {
    bar = document.createElement('div');
    bar.id = 'billPagerBar';
    bar.style.cssText = 'display:flex;justify-content:space-between;align-items:center;padding:10px 14px;border-top:1px solid #e2e8f0;font-size:12px;color:#475569;background:#f8fafc;';
    tbl.parentElement.after(bar);
  }
  if (total <= _billPageSize) { bar.style.display = 'none'; return; }
  bar.style.display = 'flex';
  bar.innerHTML = `<span>Showing <b>${start + 1}–${Math.min(end, total)}</b> of <b>${total}</b> SOAs</span><div style="display:flex;gap:6px;align-items:center;"><button type="button" class="btn btn-ghost btn-sm" ${_billPage <= 1 ? 'disabled' : ''} onclick="_billPage--;paginateBillingTable()">← Prev</button><span>Page <b>${_billPage}</b> / ${pages}</span><button type="button" class="btn btn-ghost btn-sm" ${_billPage >= pages ? 'disabled' : ''} onclick="_billPage++;paginateBillingTable()">Next →</button></div>`;
}
function filterBillingTable() {
  const q = (document.getElementById('qSearch').value || '').toLowerCase().trim();
  const st = document.getElementById('qStatus').value;
  const fq = document.getElementById('qFreq').value;
  const sv = document.getElementById('qSvc').value;
  document.querySelectorAll('#billingTable tbody tr').forEach(tr => {
    const okQ = !q || (tr.dataset.search || '').includes(q);
    const okS = !st || tr.dataset.status === st;
    const okF = !fq || tr.dataset.freq === fq;
    const okV = !sv || tr.dataset.svc === sv;
    const ok = (okQ && okS && okF && okV);
    tr.dataset.filterOk = ok ? '1' : '0';
    tr.style.display = ok ? '' : 'none';
  });
  paginateBillingTable(true);
}
paginateBillingTable(true);

function filterRecTable() {
  const q = (document.getElementById('recSearch').value || '').toLowerCase().trim();
  const fq = document.getElementById('recFreqFilter').value;
  document.querySelectorAll('#recTable tbody tr').forEach(tr => {
    const okQ = !q || (tr.dataset.search || '').includes(q);
    const rowF = tr.dataset.freq || 'One-Time';
    const okF = !fq || (fq === 'RECURRING' ? rowF !== 'One-Time' : rowF === fq);
    tr.style.display = (okQ && okF) ? '' : 'none';
  });
}

// Preserve active tab across live auto-sync reloads
const _origSwitchView = switchView;
switchView = function(id) {
  _origSwitchView(id);
  try { history.replaceState(null, '', '#' + id); } catch (e) {}
};
if (location.hash && document.getElementById(location.hash.slice(1))) {
  _origSwitchView(location.hash.slice(1));
}

// On-The-Fly Live Auto-Sync (no manual refresh required)
let _liveHash = null;
async function checkLiveBillingUpdates() {
  if (document.hidden) return;
  try {
    const res = await fetch('billing_api.php?action=live_heartbeat', { cache: 'no-store', headers: { 'X-Requested-With': 'XMLHttpRequest' } });
    if (!res.ok) return;
    const data = await res.json();
    if (!data || !data.ok || !data.hash) return;
    if (_liveHash === null) { _liveHash = data.hash; return; }
    if (data.hash !== _liveHash) {
      _liveHash = data.hash;
      const hasOpenModal = !!document.querySelector('.modal-bg.open');
      const activeTag = (document.activeElement && document.activeElement.tagName || '').toLowerCase();
      const isTyping = (activeTag === 'input' || activeTag === 'textarea' || activeTag === 'select');
      if (!hasOpenModal && !isTyping) {
        showToast('🔄 New billing queue update detected — syncing...', true);
        setTimeout(() => location.reload(), 450);
      } else {
        showToast('🔄 New billing queue item arrived — close modal to refresh.', true);
      }
    }
  } catch (e) {}
}
checkLiveBillingUpdates();
setInterval(checkLiveBillingUpdates, 12000);
document.addEventListener('visibilitychange', () => { if (!document.hidden) checkLiveBillingUpdates(); });
</script>
</body>
</html>
