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
    $net = max(0, (float)$b['total_fee'] + $adj);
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
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>KMC Billing &amp; Statement of Account Portal</title>
<style>
  :root {
    --navy:#0B132B; --navy2:#132042; --blue:#1D4ED8; --sky:#0284c7; --teal:#0d9488;
    --green:#16a34a; --amber:#F59E0B; --red:#dc2626; --slate:#475569; --muted:#64748b;
    --bg:#f4f6fa; --card:#ffffff; --border:#e2e8f0;
  }
  * { box-sizing:border-box; font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,"Helvetica Neue",Arial,sans-serif; }
  body { margin:0; background:var(--bg); color:#1e293b; -webkit-font-smoothing:antialiased; overflow-x:hidden; }
  .layout { display:flex; min-height:100vh; }
  .sidebar { width:255px; background:var(--navy); color:#E2E8F0; display:flex; flex-direction:column; flex-shrink:0; position:sticky; top:0; height:100vh; overflow-y:auto; padding:18px 14px 14px; border-right:1px solid rgba(255,255,255,.08); box-shadow:2px 0 16px rgba(0,0,0,.18); scrollbar-width:thin; scrollbar-color:rgba(148,163,184,.28) transparent; }
  .sidebar::-webkit-scrollbar { width:5px; }
  .sidebar::-webkit-scrollbar-track { background:transparent; }
  .sidebar::-webkit-scrollbar-thumb { background:rgba(148,163,184,.28); border-radius:999px; }
  .sb-brand { display:flex; align-items:center; gap:11px; padding:6px 6px 16px; border-bottom:1px solid rgba(255,255,255,.08); margin-bottom:14px; text-decoration:none; }
  .sb-brand img { height:42px; width:auto; object-fit:contain; flex-shrink:0; }
  .sb-brand .u-title { font-size:14px; font-weight:800; letter-spacing:.4px; color:#fff; line-height:1.15; }
  .sb-brand .u-mod { font-size:11px; font-weight:800; letter-spacing:.6px; color:#F59E0B; text-transform:uppercase; margin-top:2px; display:block; }
  .sb-brand .u-sub { font-size:10px; font-weight:500; color:#94a3b8; display:block; margin-top:1px; }
  .sb-sec { padding:14px 10px 6px; font-size:10.5px; font-weight:800; letter-spacing:.8px; text-transform:uppercase; color:#94a3b8; }
  .nav-btn { display:flex; align-items:center; justify-content:space-between; width:100%; margin:2px 0; padding:10px 12px; border:0; border-radius:9px; background:transparent; color:#cbd5e1; font-size:13px; font-weight:500; cursor:pointer; text-align:left; text-decoration:none; transition:.15s; }
  .nav-btn:hover { background:rgba(255,255,255,.06); color:#fff; }
  .nav-btn.active { background:var(--blue); color:#fff; font-weight:600; box-shadow:0 4px 14px rgba(29,78,216,.38); }
  .nav-left { display:flex; align-items:center; gap:11px; min-width:0; }
  .nav-ico { width:18px; height:18px; flex-shrink:0; display:inline-flex; align-items:center; justify-content:center; opacity:.92; }
  .nav-ico svg { width:18px; height:18px; fill:currentColor; display:block; }
  .nav-badge { background:rgba(255,255,255,.16); color:#fff; font-size:11px; font-weight:700; padding:2px 7px; border-radius:999px; }
  .nav-badge.warn { background:#f59e0b; color:#111827; }
  .sb-foot { margin-top:auto; padding-top:14px; border-top:1px solid rgba(255,255,255,.1); display:flex; flex-direction:column; gap:10px; }
  .user-mini { display:flex; align-items:center; gap:10px; padding:10px; background:rgba(255,255,255,.04); border:1px solid rgba(255,255,255,.08); border-radius:10px; }
  .user-mini .avatar { width:34px; height:34px; border-radius:50%; background:linear-gradient(135deg,#1d4ed8,#3b82f6); color:#fff; font-size:12px; font-weight:800; display:flex; align-items:center; justify-content:center; flex-shrink:0; }
  .user-mini .u-name { font-size:12.5px; font-weight:700; color:#fff; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
  .user-mini .u-role { font-size:10.5px; color:#94a3b8; }
  .sb-logout { display:flex; align-items:center; justify-content:center; gap:6px; padding:8px 10px; border-radius:8px; background:rgba(239,68,68,.12); border:1px solid rgba(239,68,68,.28); color:#fca5a5; font-size:12px; font-weight:700; text-decoration:none; transition:.15s; }
  .sb-logout:hover { background:rgba(239,68,68,.22); color:#fff; }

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
    <a href="#" class="sb-brand" onclick="event.preventDefault();switchView('view-overview');">
      <img src="../CRM_and_Proposal_Pipeline/assets/images/KenLogo_white.png" alt="KM Castillo">
      <div>
        <div class="u-title">KMC ECOSYSTEM</div>
        <span class="u-mod">KMC BILLING</span>
        <span class="u-sub">Billing &amp; Statement of Account</span>
      </div>
    </a>

    <div class="sb-sec">Billing Operations</div>
    <button type="button" class="nav-btn active" data-view="view-overview" data-title="Billing Dashboard" data-sub="Expected Billings, Generated SOAs, Unbilled Queue &amp; Completion Rate">
      <span class="nav-left"><span class="nav-ico"><svg viewBox="0 0 24 24"><path d="M10 20v-6h4v6h5v-8h3L12 3 2 12h3v8z"/></svg></span><span>Billing Dashboard</span></span>
    </button>
    <button type="button" class="nav-btn" data-view="view-queue" data-title="Unbilled &amp; Billing Queue" data-sub="Issue SOAs, Email Clients &amp; Monitor Issued Billing Register">
      <span class="nav-left"><span class="nav-ico"><svg viewBox="0 0 24 24"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8l-6-6zm1 17H7v-2h8v2zm2-4H7v-2h10v2zm-4-6V3.5L18.5 9H13z"/></svg></span><span>Billing Queue</span></span>
      <?php if ($unbilledCount > 0): ?><span class="nav-badge warn"><?= $unbilledCount ?></span><?php endif; ?>
    </button>
    <button type="button" class="nav-btn" data-view="view-recurring" data-title="Recurring &amp; Retainer Schedules" data-sub="Per-Service Frequency, Billing Day of Month &amp; Future Scheduled Billings">
      <span class="nav-left"><span class="nav-ico"><svg viewBox="0 0 24 24"><path d="M7 7h10v3l4-4-4-4v3H5v6h2V7zm10 10H7v-3l-4 4 4 4v-3h12v-6h-2v4z"/></svg></span><span>Recurring Schedules</span></span>
      <span class="nav-badge"><?= $activeRetainers ?></span>
    </button>
    <button type="button" class="nav-btn" data-view="view-adjustments" data-title="Billing Adjustments" data-sub="Credit Memos, Debit Memos &amp; Owner / Admin Approvals">
      <span class="nav-left"><span class="nav-ico"><svg viewBox="0 0 24 24"><path d="M19 3H5c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h14c1.1 0 2-.9 2-2V5c0-1.1-.9-2-2-2zm-7 14h-2v-2h2v2zm0-4h-2V7h2v6z"/></svg></span><span>Adjustments</span></span>
      <?php if ($pendingAdjCount > 0): ?><span class="nav-badge warn"><?= $pendingAdjCount ?></span><?php endif; ?>
    </button>
    <button type="button" class="nav-btn" data-view="view-reports" data-title="Billing Reports" data-sub="Billing Volume by Service Line, Monthly Summary &amp; CSV Exports">
      <span class="nav-left"><span class="nav-ico"><svg viewBox="0 0 24 24"><path d="M5 9.2h3V19H5zM10.6 5h2.8v14h-2.8zm5.6 8H19v6h-2.8z"/></svg></span><span>Billing Reports</span></span>
    </button>

    <?php
      $billEff = function_exists('kmc_ac_load_store') && function_exists('kmc_ac_effective_apps')
          ? kmc_ac_effective_apps($me, kmc_ac_load_store($pdo))
          : ['operations' => true, 'crm' => $isAdm, 'collection' => $canCollection, 'hris' => true, 'payroll' => $isAdm];
    ?>
    <div class="sb-sec">Connected Systems</div>
    <a class="nav-btn" href="../Human%20Resources%20Information%20System/portal_select.php" style="color:#10b981;font-weight:700;">
      <span class="nav-left"><span class="nav-ico"><svg viewBox="0 0 24 24"><path d="M6.99 11L3 15l3.99 4v-3H14v-2H6.99v-3zM21 9l-3.99-4v3H10v2h7.01v3L21 9z"/></svg></span><span>Switch Portal</span></span>
    </a>
    <?php if ($canCollection || !empty($billEff['collection'])): ?>
      <a class="nav-btn" href="../KMC_Collection/index.php" style="color:#5eead4;font-weight:700;">
        <span class="nav-left"><span class="nav-ico"><svg viewBox="0 0 24 24"><path d="M11.8 10.9c-2.27-.59-3-1.2-3-2.15 0-1.09 1.01-1.85 2.7-1.85 1.78 0 2.44.85 2.5 2.1h2.21c-.07-1.72-1.12-3.3-3.21-3.81V3h-3v2.16c-1.94.42-3.5 1.68-3.5 3.61 0 2.31 1.91 3.46 4.7 4.13 2.5.6 3 1.48 3 2.41 0 .69-.49 1.79-2.7 1.79-2.06 0-2.87-.92-2.98-2.1h-2.2c.12 2.19 1.76 3.42 3.68 3.83V21h3v-2.15c1.95-.37 3.5-1.5 3.5-3.55 0-2.84-2.43-3.81-4.7-4.4z"/></svg></span><span>Collection Portal</span></span>
      </a>
    <?php endif; ?>
    <?php if ($isAdm || !empty($billEff['operations'])): ?>
      <a class="nav-btn" href="../KMC_Operations/index.php" style="color:#38bdf8;font-weight:700;">
        <span class="nav-left"><span class="nav-ico"><svg viewBox="0 0 24 24"><path d="M12 7V3H2v18h20V7H12zM6 19H4v-2h2v2zm0-4H4v-2h2v2zm0-4H4V9h2v2zm0-4H4V5h2v2zm4 12H8v-2h2v2zm0-4H8v-2h2v2zm0-4H8V9h2v2zm0-4H8V5h2v2zm10 12h-8v-2h2v-2h-2v-2h2v-2h-2V9h8v10z"/></svg></span><span>KMC Operations</span></span>
      </a>
    <?php endif; ?>
    <?php if ($isAdm || !empty($billEff['crm'])): ?>
      <a class="nav-btn" href="../CRM_and_Proposal_Pipeline/index.php" style="color:#38bdf8;font-weight:700;">
        <span class="nav-left"><span class="nav-ico"><svg viewBox="0 0 24 24"><path d="M18 11v2h4v-2h-4zm-2 6.61c.96.71 2.21 1.65 3.2 2.39.4-.53.8-1.07 1.2-1.6-.99-.74-2.24-1.68-3.2-2.4-.4.54-.8 1.08-1.2 1.61zM20.4 5.6c-.4-.53-.8-1.07-1.2-1.6-.99.74-2.24 1.68-3.2 2.4.4.53.8 1.07 1.2 1.6.96-.72 2.21-1.65 3.2-2.4zM4 9c-1.1 0-2 .9-2 2v2c0 1.1.9 2 2 2h1v4h2v-4h1l5 3V6L8 9H4zm11.5 3c0-1.33-.58-2.53-1.5-3.35v6.69c.92-.81 1.5-2.01 1.5-3.34z"/></svg></span><span>Marketing Portal</span></span>
      </a>
    <?php endif; ?>
    <?php if ($isAdm || !empty($billEff['hris'])): ?>
      <a class="nav-btn" href="../Human%20Resources%20Information%20System/index.php" style="color:#38bdf8;font-weight:700;">
        <span class="nav-left"><span class="nav-ico"><svg viewBox="0 0 24 24"><path d="M16 11c1.66 0 2.99-1.34 2.99-3S17.66 5 16 5c-1.66 0-3 1.34-3 3s1.34 3 3 3zm-8 0c1.66 0 2.99-1.34 2.99-3S9.66 5 8 5C6.34 5 5 6.34 5 8s1.34 3 3 3zm0 2c-2.33 0-7 1.17-7 3.5V19h14v-2.5c0-2.33-4.67-3.5-7-3.5zm8 0c-.29 0-.62.02-.97.05 1.16.84 1.97 1.97 1.97 3.45V19h6v-2.5c0-2.33-4.67-3.5-7-3.5z"/></svg></span><span>HRIS System</span></span>
      </a>
    <?php endif; ?>
    <?php if ($isAdm || !empty($billEff['payroll'])): ?>
      <a class="nav-btn" href="../KMC_Payroll/index.php" style="color:#38bdf8;font-weight:700;">
        <span class="nav-left"><span class="nav-ico"><svg viewBox="0 0 24 24"><path d="M20 4H4c-1.11 0-1.99.89-1.99 2L2 18c0 1.11.89 2 2 2h16c1.11 0 2-.89 2-2V6c0-1.11-.89-2-2-2zm0 14H4v-6h16v6zm0-10H4V6h16v2z"/></svg></span><span>Payroll System</span></span>
      </a>
    <?php endif; ?>

    <div class="sb-foot">
      <?php
        $bParts = preg_split('/\s+/', trim((string)($me['full_name'] ?? 'U')));
        $bInit  = strtoupper(substr($bParts[0] ?? 'U', 0, 1) . substr($bParts[count($bParts)-1] ?? '', 0, 1));
      ?>
      <div class="user-mini">
        <div class="avatar"><?= ops_e($bInit) ?></div>
        <div style="overflow:hidden;flex:1;">
          <div class="u-name"><?= ops_e($me['full_name']) ?></div>
          <div class="u-role"><?= ops_e($isAdm ? 'Owner / Administrator' : 'Billing Department') ?></div>
        </div>
      </div>
      <a href="../Human%20Resources%20Information%20System/logout.php" class="sb-logout">Sign Out</a>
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
        <button type="button" class="btn btn-teal btn-sm" onclick="runRecurringNow()">🔁 Run Due Retainers</button>
        <button type="button" class="btn btn-primary btn-sm" onclick="openManualSoaModal()">+ Create Billing / SOA</button>
      </div>
    </header>

    <div class="content">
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
                    $net = max(0, (float)$u['total_fee'] + (float)($u['adjustment_amount'] ?? 0));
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
                  $net = max(0, (float)$b['total_fee'] + $adj);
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
                        <?php if ((float)$b['amount_paid'] <= 0): ?>
                          <button type="button" class="btn btn-primary btn-sm" onclick='openIssueSoaModal(<?= json_encode($b, JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'><?= $isUnb ? 'Issue SOA' : 'Edit SOA' ?></button>
                        <?php endif; ?>
                        <button type="button" class="btn btn-sky btn-sm" onclick='openEmailSoaModal(<?= json_encode($b, JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>✉ Email</button>
                        <a class="btn btn-ghost btn-sm" target="_blank" href="../KMC_Operations/soa_print.php?id=<?= (int)$b['id'] ?>">🖨 Print</a>
                        <?php if (!$isUnb): ?>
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
  <div class="modal">
    <div class="modal-hd"><h3>Issue / Update Statement of Account</h3><button type="button" class="btn btn-ghost btn-sm" onclick="closeModal('issueSoaModal')">✕</button></div>
    <form onsubmit="submitForm(event, 'issue_soa', 'issueSoaModal')">
      <div class="modal-bd">
        <input type="hidden" name="billing_id" id="issBillId">
        <div class="fg"><label>SOA No / Client</label><input type="text" id="issLabel" readonly style="background:#f8fafc;"></div>
        <div class="fg-row">
          <div class="fg"><label>Professional Fee (PHP) *</label><input type="number" step="0.01" min="0" name="total_fee" id="issFee" required></div>
          <div class="fg"><label>Due Date *</label><input type="date" name="due_date" id="issDue" required></div>
        </div>
        <div class="fg"><label>Payment Terms *</label><input type="text" name="payment_terms" id="issTerms" required></div>
      </div>
      <div class="modal-ft">
        <button type="button" class="btn btn-ghost" onclick="closeModal('issueSoaModal')">Cancel</button>
        <button type="submit" class="btn btn-primary">Save &amp; Issue SOA</button>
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
        <div class="fg"><label>Client Email *</label><input type="email" name="to_email" id="emTo" required></div>
        <div class="fg"><label>Email Subject</label><input type="text" name="subject" id="emSubj"></div>
        <div class="fg-row">
          <div class="fg"><label>Payment Terms</label><input type="text" name="payment_terms" id="emTerms"></div>
          <div class="fg"><label>Due Date</label><input type="date" name="due_date" id="emDue"></div>
        </div>
        <div class="fg"><label>Custom Note (Optional)</label><textarea name="custom_note" rows="3" placeholder="Additional billing instructions..."></textarea></div>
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
          <div class="fg"><label>Amount (PHP) *</label><input type="number" step="0.01" min="1" name="total_fee" id="manFee" required></div>
          <div class="fg"><label>Due Date *</label><input type="date" name="due_date" value="<?= date('Y-m-d', strtotime('+15 days')) ?>" required></div>
        </div>
        <div class="fg-row">
          <div class="fg"><label>Payment Terms</label><input type="text" name="payment_terms" value="50% DP / 50% Upon Delivery"></div>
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

<script>
const CSRF = <?= json_encode($csrf) ?>;

function showToast(msg, ok = true) {
  const el = document.getElementById('toastBox');
  el.textContent = msg;
  el.className = 'toast ' + (ok ? 'ok' : 'err');
  el.style.display = 'block';
  setTimeout(() => { el.style.display = 'none'; }, 4000);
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

function openIssueSoaModal(b) {
  document.getElementById('issBillId').value = b.id;
  document.getElementById('issLabel').value = b.soa_no + ' — ' + b.client_name;
  document.getElementById('issFee').value = Number(b.total_fee || 0).toFixed(2);
  document.getElementById('issDue').value = b.due_date || new Date(Date.now() + 7*86400000).toISOString().slice(0,10);
  document.getElementById('issTerms').value = b.payment_terms || '50% DP / 50% Upon Delivery';
  openModal('issueSoaModal');
}

function openEmailSoaModal(b) {
  document.getElementById('emBillId').value = b.id;
  document.getElementById('emTo').value = b.soa_sent_to || b.contact_email || '';
  document.getElementById('emSubj').value = 'Statement of Account (' + b.soa_no + ') — ' + b.client_name;
  document.getElementById('emTerms').value = b.payment_terms || '50% DP / 50% Upon Delivery';
  document.getElementById('emDue').value = b.due_date || new Date(Date.now() + 7*86400000).toISOString().slice(0,10);
  openModal('emailSoaModal');
}

function openManualSoaModal() { openModal('manualSoaModal'); }
function prefillManualSoa() {
  const sel = document.getElementById('manEngSel');
  const opt = sel.options[sel.selectedIndex];
  if (!opt || !opt.value) return;
  document.getElementById('manDesc').value = opt.getAttribute('data-title') || '';
  document.getElementById('manFee').value = opt.getAttribute('data-fee') || '';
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
    tr.style.display = (okQ && okS && okF && okV) ? '' : 'none';
  });
}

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
</script>
</body>
</html>
