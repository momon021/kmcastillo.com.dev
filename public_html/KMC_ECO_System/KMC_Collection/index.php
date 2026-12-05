<?php
declare(strict_types=1);

require_once __DIR__ . '/../KMC_Operations/ops_engine.php';

$me  = ops_require_user();
$pdo = ops_db();
ops_require_collection_access($pdo, $me, false);

// Keep Marketing & recurring schedules synced so future collectibles are always live
ops_sync_external_portals($pdo, $me);
ops_sync_recurring_billings($pdo, $me);

$csrf  = ops_csrf_token();
$isAdm = ops_is_owner($me) || !empty($me['is_exec']);
$canBilling = $isAdm || !empty($me['can_billing']);

// Load ALL billing ledger rows (for Admin Overview expected/unbilled totals)
$allBillings = $pdo->query("
    SELECT b.*,
           c.name AS client_name, c.client_code, c.contact_email, c.contact_person, c.contact_phone,
           e.ref_no, e.ops_ticket_no, e.title AS eng_title, e.engagement_type, e.stage_no, e.dp_waived,
           COALESCE(e.billing_frequency, b.billing_frequency, 'One-Time') AS eng_freq
    FROM ops_billing_ledger b
    JOIN ops_clients c ON c.id = b.client_id
    JOIN ops_engagements e ON e.id = b.engagement_id
    ORDER BY
        CASE WHEN b.payment_status = 'Pending Owner Approval' THEN 0
             WHEN b.payment_status IN ('SOA Sent','SOA Issued','Partial') THEN 1
             WHEN b.payment_status IN ('50% DP Paid','Owner Approved (Special Case)') THEN 2
             ELSE 3 END ASC,
        b.due_date ASC, b.created_at DESC
")->fetchAll(PDO::FETCH_ASSOC);

// Collection Register = ONLY Issued / Sent SOAs from Billing
$issuedBillings = array_values(array_filter(
    $allBillings,
    fn($r) => !in_array((string)$r['payment_status'], ['Unbilled', 'Queued for Billing', ''], true)
));

// Verified Payments & Official Receipts
$payments = [];
try {
    $payments = $pdo->query("
        SELECT bp.*, c.name AS client_name, c.client_code
        FROM billing_payments bp
        JOIN ops_clients c ON c.id = bp.client_id
        ORDER BY bp.payment_date DESC, bp.id DESC
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $payments = [];
}

// Promise to Pay & Client Follow-ups
$followups = $pdo->query("
    SELECT cf.*, b.soa_no, b.total_fee, b.adjustment_amount, b.amount_paid, c.name AS client_name
    FROM collection_followups cf
    JOIN ops_billing_ledger b ON b.id = cf.billing_id
    JOIN ops_clients c ON c.id = cf.client_id
    ORDER BY CASE WHEN cf.status = 'Open' THEN 0 ELSE 1 END ASC, cf.ptp_date ASC, cf.created_at DESC
")->fetchAll(PDO::FETCH_ASSOC);

// Future Retainer Collectibles Projection (next 6 months)
$futureProj = ops_project_future_billings($pdo, 6);

// Client Advances added by Billing for Collection validation
$advancesList = [];
$pendingAdvCount = 0;
try {
    $advancesList = $pdo->query("
        SELECT a.*, b.soa_no, b.description AS soa_desc, c.name AS client_name, c.client_code
        FROM billing_advances a
        JOIN ops_billing_ledger b ON b.id = a.billing_id
        JOIN ops_clients c ON c.id = a.client_id
        ORDER BY CASE WHEN a.status = 'Pending Validation' THEN 0 ELSE 1 END ASC, a.created_at DESC
    ")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($advancesList as $av) {
        if ((string)$av['status'] === 'Pending Validation') $pendingAdvCount++;
    }
} catch (Throwable $e) {}

// Compute Collection KPIs, AR Aging (5 buckets), Monthly Collectibles & Admin Overview KPIs
$expectedAll    = 0.0;
$unbilledAll    = 0.0;
$totalBilled    = 0.0;
$totalCollected = 0.0;
$outstandingAR  = 0.0;

$aging = [
    'current' => ['label' => 'Current',      'amt' => 0.0, 'cnt' => 0],
    'd1_30'   => ['label' => '1–30 Days',    'amt' => 0.0, 'cnt' => 0],
    'd31_60'  => ['label' => '31–60 Days',   'amt' => 0.0, 'cnt' => 0],
    'd61_90'  => ['label' => '61–90 Days',   'amt' => 0.0, 'cnt' => 0],
    'over90'  => ['label' => 'Over 90 Days', 'amt' => 0.0, 'cnt' => 0],
];

$monthlyReport = [];
$specialCases  = [];
$todayStr = date('Y-m-d');
$todayTs  = strtotime($todayStr);

foreach ($allBillings as $r) {
    $net = max(0, (float)$r['total_fee'] + (float)($r['adjustment_amount'] ?? 0) + (float)($r['advances_amount'] ?? 0));
    $st  = (string)$r['payment_status'];
    $expectedAll += $net;
    if (in_array($st, ['Unbilled', 'Queued for Billing', ''], true)) {
        $unbilledAll += $net;
    }
}

foreach ($issuedBillings as &$b) {
    $net = max(0, (float)$b['total_fee'] + (float)($b['adjustment_amount'] ?? 0) + (float)($b['advances_amount'] ?? 0));
    $pd  = (float)$b['amount_paid'];
    $bal = max(0, $net - $pd);
    $b['_net'] = $net;
    $b['_bal'] = $bal;

    $totalBilled    += $net;
    $totalCollected += $pd;
    $outstandingAR  += $bal;

    $dueTs = !empty($b['due_date']) ? strtotime((string)$b['due_date']) : $todayTs;
    $daysOver = $bal > 0.005 ? max(0, (int)floor(($todayTs - $dueTs) / 86400)) : 0;
    $b['_days_over'] = $daysOver;
    if ($bal <= 0.005) {
        $b['_bucket'] = 'paid';
        $b['_bucket_label'] = 'Paid';
    } elseif ($daysOver === 0) {
        $b['_bucket'] = 'current';
        $b['_bucket_label'] = 'Current';
        $aging['current']['amt'] += $bal;
        $aging['current']['cnt']++;
    } elseif ($daysOver <= 30) {
        $b['_bucket'] = 'd1_30';
        $b['_bucket_label'] = '1–30 Days';
        $aging['d1_30']['amt'] += $bal;
        $aging['d1_30']['cnt']++;
    } elseif ($daysOver <= 60) {
        $b['_bucket'] = 'd31_60';
        $b['_bucket_label'] = '31–60 Days';
        $aging['d31_60']['amt'] += $bal;
        $aging['d31_60']['cnt']++;
    } elseif ($daysOver <= 90) {
        $b['_bucket'] = 'd61_90';
        $b['_bucket_label'] = '61–90 Days';
        $aging['d61_90']['amt'] += $bal;
        $aging['d61_90']['cnt']++;
    } else {
        $b['_bucket'] = 'over90';
        $b['_bucket_label'] = 'Over 90 Days';
        $aging['over90']['amt'] += $bal;
        $aging['over90']['cnt']++;
    }

    // Monthly Collectible Report grouping (by Due Month or Created Month)
    $ym = !empty($b['due_date']) ? substr((string)$b['due_date'], 0, 7) : substr((string)$b['created_at'], 0, 7);
    if (!isset($monthlyReport[$ym])) {
        $monthlyReport[$ym] = [
            'month'  => $ym,
            'label'  => date('F Y', strtotime($ym . '-01')),
            'count'  => 0,
            'billed' => 0.0,
            'paid'   => 0.0,
            'bal'    => 0.0,
        ];
    }
    $monthlyReport[$ym]['count']++;
    $monthlyReport[$ym]['billed'] += $net;
    $monthlyReport[$ym]['paid']   += $pd;
    $monthlyReport[$ym]['bal']    += $bal;

    if ((string)$b['payment_status'] === 'Pending Owner Approval' || !empty($b['special_case_note']) || !empty($b['owner_approved_by'])) {
        $specialCases[] = $b;
    }
}
unset($b);
krsort($monthlyReport);

$collectionRate = $totalBilled > 0 ? round(($totalCollected / $totalBilled) * 100, 1) : 0.0;
$billingCompPct = $expectedAll > 0 ? round(($totalBilled / $expectedAll) * 100, 1) : 0.0;
$openPtpCount   = count(array_filter($followups, fn($f) => (string)$f['status'] === 'Open'));
$pendingSpCount = count(array_filter($specialCases, fn($s) => (string)$s['payment_status'] === 'Pending Owner Approval'));
$pendingAdjCnt  = (int)$pdo->query("SELECT COUNT(*) FROM billing_adjustments WHERE status = 'Pending'")->fetchColumn();
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>KMC Collection &amp; Accounts Receivable Portal</title>
<meta name="description" content="KMC Ecosystem Collection Portal for payment verification, Official Receipts, Promises to Pay, AR aging, and monthly collectible reports.">
<link rel="icon" type="image/png" href="../../KMC%20Website/assets/images/cropped-km-castillo-logo.png">
<style>
  :root {
    --navy:#0B132B; --teal:#0d9488; --teal2:#0f766e; --blue:#1d4ed8; --sky:#0284c7;
    --green:#16a34a; --amber:#d97706; --red:#dc2626; --slate:#475569; --muted:#64748b;
    --bg:#f1f5f9; --card:#ffffff; --border:#e2e8f0;
  }
  * { box-sizing:border-box; }
  body { margin:0; font-family:'Segoe UI',system-ui,-apple-system,sans-serif; background:var(--bg); color:#0f172a; }
  .layout { display:flex; min-height:100vh; }
  .sidebar { width:264px; background:var(--navy); color:#e2e8f0; display:flex; flex-direction:column; flex-shrink:0; position:sticky; top:0; height:100vh; overflow-y:auto; scrollbar-width:thin; scrollbar-color:rgba(148,163,184,.28) transparent; }
  .sidebar::-webkit-scrollbar { width:5px; }
  .sidebar::-webkit-scrollbar-track { background:transparent; }
  .sidebar::-webkit-scrollbar-thumb { background:rgba(148,163,184,.28); border-radius:999px; }
  .sb-brand { padding:18px 18px 14px; border-bottom:1px solid rgba(255,255,255,.08); }
  .sb-brand h1 { margin:0; font-size:16px; font-weight:800; color:#fff; }
  .sb-brand .sub { font-size:11px; color:#5eead4; margin-top:3px; font-weight:600; }
  .sb-sec { padding:14px 16px 6px; font-size:10px; font-weight:800; letter-spacing:.9px; text-transform:uppercase; color:#64748b; }
  .nav-btn { display:flex; align-items:center; justify-content:space-between; width:calc(100% - 20px); margin:2px 10px; padding:10px 12px; border:0; border-radius:9px; background:transparent; color:#cbd5e1; font-size:13px; font-weight:600; cursor:pointer; text-align:left; text-decoration:none; transition:.15s; }
  .nav-btn:hover { background:rgba(255,255,255,.08); color:#fff; }
  .nav-btn.active { background:var(--teal); color:#fff; box-shadow:0 6px 16px rgba(13,148,136,.35); }
  .nav-badge { background:rgba(255,255,255,.16); color:#fff; font-size:11px; font-weight:700; padding:2px 7px; border-radius:999px; }
  .nav-badge.warn { background:#f59e0b; color:#111827; }
  .sb-foot { margin-top:auto; padding:14px 16px; border-top:1px solid rgba(255,255,255,.08); font-size:12px; }
  .sb-foot .u-name { font-weight:700; color:#fff; }
  .sb-foot .u-role { font-size:11px; color:#94a3b8; }

  .main { flex:1; min-width:0; display:flex; flex-direction:column; }
  .topbar { background:#fff; border-bottom:1px solid var(--border); padding:14px 24px; display:flex; align-items:center; justify-content:space-between; gap:12px; flex-wrap:wrap; position:sticky; top:0; z-index:20; }
  .topbar h2 { margin:0; font-size:18px; font-weight:800; color:#0f172a; }
  .topbar .tb-sub { font-size:12px; color:var(--muted); margin-top:2px; }
  .control-pill { display:inline-flex; align-items:center; gap:6px; background:#f0fdfa; border:1px solid #99f6e4; color:#0f766e; padding:5px 11px; border-radius:999px; font-size:11.5px; font-weight:700; }

  .content { padding:20px 24px 40px; }
  .view-pane { display:none; }
  .view-pane.active { display:block; }

  .kpi-grid { display:grid; grid-template-columns:repeat(auto-fit,minmax(200px,1fr)); gap:14px; margin-bottom:18px; }
  .kpi { background:#fff; border:1px solid var(--border); border-top:4px solid var(--teal); border-radius:12px; padding:16px 18px; box-shadow:0 2px 8px rgba(15,23,42,.04); }
  .kpi.blue { border-top-color:var(--blue); }
  .kpi.red { border-top-color:var(--red); }
  .kpi.green { border-top-color:var(--green); }
  .kpi.amber { border-top-color:var(--amber); }
  .kpi .k-lbl { font-size:11px; font-weight:800; text-transform:uppercase; color:var(--muted); letter-spacing:.5px; }
  .kpi .k-val { font-size:23px; font-weight:900; color:#0f172a; margin:6px 0 3px; }
  .kpi .k-sub { font-size:11.5px; color:var(--slate); }

  .aging-grid { display:grid; grid-template-columns:repeat(5,1fr); gap:10px; margin-bottom:18px; }
  .ag-box { background:#fff; border:1px solid var(--border); border-radius:10px; padding:12px 14px; text-align:center; }
  .ag-box .ag-l { font-size:11px; font-weight:800; text-transform:uppercase; color:var(--muted); }
  .ag-box .ag-v { font-size:18px; font-weight:900; color:#0f172a; margin:5px 0 2px; }
  .ag-box .ag-c { font-size:11px; color:var(--slate); }
  .ag-box.danger { border-color:#fecaca; background:#fef2f2; }
  .ag-box.danger .ag-v { color:#b91c1c; }

  .card { background:#fff; border:1px solid var(--border); border-radius:12px; padding:18px; margin-bottom:18px; box-shadow:0 2px 8px rgba(15,23,42,.03); }
  .card-hd { display:flex; align-items:center; justify-content:space-between; gap:12px; flex-wrap:wrap; margin-bottom:14px; }
  .card-hd h3 { margin:0; font-size:15px; font-weight:800; color:#0f172a; }
  .card-hd .sub { font-size:12px; color:var(--muted); }

  .toolbar { display:flex; gap:8px; flex-wrap:wrap; align-items:center; margin-bottom:14px; }
  .inp, .sel { padding:8px 11px; border:1.5px solid #cbd5e1; border-radius:8px; font-size:12.5px; background:#fff; color:#0f172a; }
  .btn { display:inline-flex; align-items:center; gap:6px; padding:8px 13px; border:0; border-radius:8px; font-size:12.5px; font-weight:700; cursor:pointer; text-decoration:none; }
  .btn-teal { background:var(--teal); color:#fff; }
  .btn-teal:hover { background:var(--teal2); }
  .btn-primary { background:var(--blue); color:#fff; }
  .btn-amber { background:var(--amber); color:#fff; }
  .btn-red { background:var(--red); color:#fff; }
  .btn-ghost { background:#f1f5f9; color:#0f172a; border:1px solid #cbd5e1; }
  .btn-sm { padding:5px 9px; font-size:11.5px; border-radius:6px; }

  .tbl-wrap { overflow-x:auto; }
  table { width:100%; border-collapse:collapse; font-size:12.5px; }
  th { text-align:left; padding:10px; background:#f8fafc; color:#475569; font-size:11px; font-weight:800; text-transform:uppercase; letter-spacing:.4px; border-bottom:1.5px solid var(--border); white-space:nowrap; }
  td { padding:10px; border-bottom:1px solid #f1f5f9; vertical-align:middle; }
  tr:hover td { background:#f8fafc; }
  .num { text-align:right; font-variant-numeric:tabular-nums; font-weight:700; }

  .pill { display:inline-block; padding:3px 9px; border-radius:999px; font-size:11px; font-weight:700; white-space:nowrap; }
  .p-paid { background:#dcfce7; color:#166534; }
  .p-dp { background:#ccfbf1; color:#115e59; }
  .p-open { background:#dbeafe; color:#1e40af; }
  .p-warn { background:#fef3c7; color:#92400e; }
  .p-red { background:#fee2e2; color:#991b1b; }
  .p-muted { background:#f1f5f9; color:#475569; }

  .info-banner { background:#f0fdfa; border:1px solid #99f6e4; border-left:4px solid #0d9488; border-radius:10px; padding:11px 14px; font-size:12.5px; color:#134e4a; margin-bottom:16px; }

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
  .toast { position:fixed; right:20px; bottom:20px; background:#0f172a; color:#fff; padding:12px 16px; border-radius:10px; font-size:13px; font-weight:600; box-shadow:0 12px 30px rgba(0,0,0,.25); z-index:1200; display:none; max-width:440px; }
  .toast.ok { background:#0f766e; }
  .toast.err { background:#991b1b; }
  @media print { .sidebar, .topbar, .toolbar, .btn, .info-banner { display:none !important; } .content { padding:0; } }
</style>
</head>
<body>
<div class="layout">
  <aside class="sidebar">
    <div class="sb-brand">
      <h1>KMC Collection Portal</h1>
      <div class="sub">Accounts Receivable &amp; Payments</div>
    </div>

    <div class="sb-sec">Collection Operations</div>
    <button type="button" class="nav-btn active" data-view="view-overview" data-title="Collection Dashboard" data-sub="Total Billings, Collections, Service Fees vs Client Advances &amp; AR Aging">
      <span>💰 Collection Dashboard</span>
    </button>
    <button type="button" class="nav-btn" data-view="view-register" data-title="Collection Register (Receivables)" data-sub="Consolidated Service Fees + Client Advances · Receive &amp; Verify Payments">
      <span>📋 Collection Register</span>
      <span class="nav-badge"><?= count($issuedBillings) ?></span>
    </button>
    <button type="button" class="nav-btn" data-view="view-receipts" data-title="Collection Receipts &amp; Proof of Payment" data-sub="Verified Bank Receipts, Uploaded Proofs &amp; Printable Collection Receipts">
      <span>🧾 Collection Receipts &amp; Proof</span>
      <span class="nav-badge"><?= count($payments) ?></span>
    </button>
    <button type="button" class="nav-btn" data-view="view-monthly-report" data-title="Monthly Collectible Report" data-sub="Monthly Management Report: Collected vs. Remaining Collectible">
      <span>📊 Monthly Collectibles</span>
    </button>
    <?php if ($isAdm): ?>
      <button type="button" class="nav-btn" data-view="view-admin" data-title="AR Admin Overview" data-sub="Consolidated Billing vs. Collection Performance &amp; Management Controls">
        <span>🏛️ Admin AR Overview</span>
      </button>
    <?php endif; ?>

    <?php
      $colEff = function_exists('kmc_ac_load_store') && function_exists('kmc_ac_effective_apps')
          ? kmc_ac_effective_apps($me, kmc_ac_load_store($pdo))
          : ['operations' => true, 'crm' => $isAdm, 'billing' => $canBilling, 'hris' => true, 'payroll' => $isAdm];
    ?>
    <div class="sb-sec">Connected Systems</div>
    <a class="nav-btn" href="../Human%20Resources%20Information%20System/portal_select.php" style="color:#34d399;"><span>⇄ Switch Portal</span></a>
    <?php if ($canBilling || !empty($colEff['billing'])): ?>
      <a class="nav-btn" href="../KMC_Billing/index.php"><span>🧾 Billing Portal</span></a>
    <?php endif; ?>
    <?php if ($isAdm || !empty($colEff['payables'])): ?>
      <a class="nav-btn" href="../KMC_Payables/index.php"><span>💸 Payables &amp; Disbursement</span></a>
    <?php endif; ?>
    <?php if ($isAdm || !empty($colEff['operations'])): ?>
      <a class="nav-btn" href="../KMC_Operations/index.php"><span>🏢 KMC Operations</span></a>
    <?php endif; ?>
    <?php if ($isAdm || !empty($colEff['crm'])): ?>
      <a class="nav-btn" href="../CRM_and_Proposal_Pipeline/index.php"><span>📣 Marketing Portal</span></a>
    <?php endif; ?>
    <?php if ($isAdm || !empty($colEff['hris'])): ?>
      <a class="nav-btn" href="../Human%20Resources%20Information%20System/index.php"><span>👥 HRIS System</span></a>
    <?php endif; ?>
    <?php if ($isAdm || !empty($colEff['payroll'])): ?>
      <a class="nav-btn" href="../KMC_Payroll/index.php"><span>💳 Payroll System</span></a>
    <?php endif; ?>

    <div class="sb-foot">
      <div class="u-name"><?= ops_e($me['full_name']) ?></div>
      <div class="u-role"><?= ops_e($isAdm ? 'Owner / Administrator' : 'Collection Department') ?></div>
      <a href="logout.php" title="Sign out" style="display:flex;align-items:center;justify-content:center;gap:8px;margin-top:10px;padding:9px 12px;border-radius:8px;background:rgba(239,68,68,.14);border:1px solid rgba(239,68,68,.3);color:#fca5a5;font-size:12.5px;font-weight:700;text-decoration:none;transition:background .15s ease;" onmouseover="this.style.background='rgba(239,68,68,.24)';this.style.color='#fff'" onmouseout="this.style.background='rgba(239,68,68,.14)';this.style.color='#fca5a5'">
        <svg style="width:16px;height:16px;fill:currentColor;" viewBox="0 0 24 24"><path d="M10.09 15.59L11.5 17l5-5-5-5-1.41 1.41L12.67 11H3v2h9.67l-2.58 2.59zM19 3H5c-1.11 0-2 .9-2 2v4h2V5h14v14H5v-4H3v4c0 1.1.89 2 2 2h14c1.1 0 2-.9 2-2V5c0-1.1-.9-2-2-2z"/></svg>
        <span>Sign Out</span>
      </a>
    </div>
  </aside>

  <main class="main">
    <header class="topbar">
      <div>
        <h2 id="pageTitle">Collection Dashboard</h2>
        <div class="tb-sub" id="pageSub">Total Billings, Collections, Outstanding AR, Aging &amp; Future Collectibles</div>
      </div>
      <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
        <span class="control-pill">🏦 Authorized Payment Verification Only</span>
        <?php
          $colNotifs = [];
          $crit60Cnt = $aging['d61_90']['cnt'] + $aging['over90']['cnt'];
          $crit60Amt = $aging['d61_90']['amt'] + $aging['over90']['amt'];
          if ($crit60Cnt > 0) {
              $colNotifs[] = ['lvl' => 'danger', 'title' => "{$crit60Cnt} Critical Overdue Invoice(s) (60+ Days)", 'msg' => '₱' . number_format($crit60Amt, 2) . ' past 60 days — prioritize collection follow-up.', 'view' => 'view-register'];
          }
          $over1_60Cnt = $aging['d1_30']['cnt'] + $aging['d31_60']['cnt'];
          $over1_60Amt = $aging['d1_30']['amt'] + $aging['d31_60']['amt'];
          if ($over1_60Cnt > 0) {
              $colNotifs[] = ['lvl' => 'warn', 'title' => "{$over1_60Cnt} Overdue Receivable(s) (1–60 Days)", 'msg' => '₱' . number_format($over1_60Amt, 2) . ' awaiting payment verification.', 'view' => 'view-register'];
          }
          $duePtpCnt = count(array_filter($followups, fn($f) => (string)$f['status'] === 'Open' && !empty($f['ptp_date']) && (string)$f['ptp_date'] <= $todayStr));
          if ($duePtpCnt > 0) {
              $colNotifs[] = ['lvl' => 'danger', 'title' => "{$duePtpCnt} Promise(s) to Pay Due / Overdue", 'msg' => 'Follow up with client or verify if deposit arrived.', 'view' => 'view-followups'];
          }
          $readyDispatchCnt = count(array_filter($issuedBillings, fn($x) => (int)$x['stage_no'] < 8 && ((float)$x['amount_paid'] > 0 || !empty($x['dp_waived']))));
          if ($readyDispatchCnt > 0) {
              $colNotifs[] = ['lvl' => 'info', 'title' => "{$readyDispatchCnt} Paid Engagement(s) Ready for Ops Dispatch", 'msg' => 'Click Dispatch Ops in Collection Register to hand off.', 'view' => 'view-register'];
          }
          if ($pendingSpCount > 0) {
              $colNotifs[] = ['lvl' => 'warn', 'title' => "{$pendingSpCount} Pending Special Case Clearance(s)", 'msg' => 'Proceed-without-DP request(s) awaiting Owner / Admin.', 'view' => 'view-special'];
          }
        ?>
        <div style="position:relative;">
          <button type="button" class="btn btn-ghost btn-sm" onclick="var p=document.getElementById('colNotifPanel');p.style.display=(p.style.display==='block'?'none':'block');" style="position:relative;padding:7px 11px;" title="Intelligent Collection Alerts">
            🔔 Alerts <?php if (count($colNotifs) > 0): ?><span style="background:#dc2626;color:#fff;font-size:10px;font-weight:800;padding:1px 6px;border-radius:999px;margin-left:4px;"><?= count($colNotifs) ?></span><?php endif; ?>
          </button>
          <div id="colNotifPanel" style="display:none;position:absolute;right:0;top:calc(100% + 6px);width:350px;background:#fff;border:1px solid #cbd5e1;border-radius:12px;box-shadow:0 16px 40px rgba(15,23,42,.18);z-index:300;overflow:hidden;">
            <div style="background:#0B132B;color:#fff;padding:11px 14px;font-size:12.5px;font-weight:800;display:flex;justify-content:space-between;align-items:center;">
              <span>🔔 Intelligent Collection Alerts</span>
              <button type="button" onclick="document.getElementById('colNotifPanel').style.display='none'" style="background:none;border:none;color:#94a3b8;cursor:pointer;font-size:16px;">&times;</button>
            </div>
            <div style="max-height:320px;overflow-y:auto;">
              <?php if (empty($colNotifs)): ?>
                <div style="padding:18px;text-align:center;font-size:12.5px;color:#64748b;">All caught up! No overdue AR or PTP alerts.</div>
              <?php else: foreach ($colNotifs as $cn):
                $bc = $cn['lvl'] === 'danger' ? '#dc2626' : ($cn['lvl'] === 'warn' ? '#d97706' : '#0d9488');
              ?>
                <div onclick="document.getElementById('colNotifPanel').style.display='none';switchView('<?= $cn['view'] ?>');" style="padding:11px 14px;border-bottom:1px solid #f1f5f9;border-left:4px solid <?= $bc ?>;cursor:pointer;" onmouseover="this.style.background='#f8fafc'" onmouseout="this.style.background='#fff'">
                  <div style="font-size:12.5px;font-weight:800;color:#0f172a;"><?= ops_e($cn['title']) ?></div>
                  <div style="font-size:11.5px;color:#475569;margin-top:2px;"><?= ops_e($cn['msg']) ?></div>
                </div>
              <?php endforeach; endif; ?>
            </div>
          </div>
        </div>
        <a class="btn btn-ghost btn-sm" href="collection_api.php?action=export_monthly_collectibles_csv">⬇ Monthly Report CSV</a>
        <a class="btn btn-ghost btn-sm" href="collection_api.php?action=export_aging_csv">⬇ AR Aging CSV</a>
      </div>
    </header>

    <div class="content">
      <?php
        if (is_file(__DIR__ . '/../shared/pending_client_approvals_banner.php')) {
            require_once __DIR__ . '/../shared/pending_client_approvals_banner.php';
            kmc_render_pending_client_approvals_banner($pdo, !empty($isAdm), 'KMC Collection');
        }
      ?>
      <div class="info-banner">
        <b>Internal Control Policy:</b> All SOAs issued by the Billing Portal automatically appear here (read-only on invoice amounts). Only authorized <b>Collection personnel</b> can verify bank payments, upload payment proofs, issue Official Receipts, log Promises to Pay, and generate the Monthly Collectible Report.
      </div>

      <!-- VIEW 1: COLLECTION DASHBOARD -->
      <section class="view-pane active" id="view-overview">
        <div class="kpi-grid">
          <div class="kpi blue">
            <div class="k-lbl">Total Billings (Issued)</div>
            <div class="k-val">₱<?= number_format($totalBilled, 2) ?></div>
            <div class="k-sub"><?= count($issuedBillings) ?> issued invoices</div>
          </div>
          <div class="kpi green">
            <div class="k-lbl">Total Collections</div>
            <div class="k-val">₱<?= number_format($totalCollected, 2) ?></div>
            <div class="k-sub"><?= count($payments) ?> verified receipts</div>
          </div>
          <div class="kpi red">
            <div class="k-lbl">Outstanding AR</div>
            <div class="k-val">₱<?= number_format($outstandingAR, 2) ?></div>
            <div class="k-sub">Remaining to be collected</div>
          </div>
          <div class="kpi">
            <div class="k-lbl">Collection Rate</div>
            <div class="k-val"><?= number_format($collectionRate, 1) ?>%</div>
            <div class="k-sub">Applied collections / issued billings</div>
          </div>
          <?php
$advancesByBilling = [];
foreach ($advancesList as $av) {
    $bidK = (int)$av['billing_id'];
    $advancesByBilling[$bidK][] = $av;
}
$over30Amt = (float)($aging['d31_60']['amt'] + $aging['d61_90']['amt'] + $aging['over90']['amt']);
$over30Cnt = (int)($aging['d31_60']['cnt'] + $aging['d61_90']['cnt'] + $aging['over90']['cnt']);
          ?>
          <div class="kpi amber">
            <div class="k-lbl">Overdue Receivables (30+ Days)</div>
            <div class="k-val">₱<?= number_format($over30Amt, 2) ?></div>
            <div class="k-sub"><?= $over30Cnt ?> past-due invoice(s) needing priority follow-up</div>
          </div>
        </div>

        <div class="card">
          <div class="card-hd">
            <div><h3>Accounts Receivable Aging</h3><div class="sub">Outstanding balances by days past due</div></div>
            <a class="btn btn-ghost btn-sm" href="collection_api.php?action=export_aging_csv">⬇ Export Aging CSV</a>
          </div>
          <div class="aging-grid">
            <?php foreach ($aging as $ak => $av): ?>
              <div class="ag-box <?= in_array($ak, ['d61_90','over90'], true) && $av['amt'] > 0 ? 'danger' : '' ?>">
                <div class="ag-l"><?= ops_e($av['label']) ?></div>
                <div class="ag-v">₱<?= number_format((float)$av['amt'], 2) ?></div>
                <div class="ag-c"><?= (int)$av['cnt'] ?> invoice(s)</div>
              </div>
            <?php endforeach; ?>
          </div>
        </div>

        <div style="display:grid;grid-template-columns:1.2fr 1fr;gap:16px;">
          <div class="card">
            <div class="card-hd">
              <div><h3>Top Open Receivables</h3><div class="sub">Oldest / highest open balances awaiting payment verification</div></div>
              <button type="button" class="btn btn-ghost btn-sm" onclick="switchView('view-register')">Open Full Register →</button>
            </div>
            <div class="tbl-wrap">
              <table>
                <thead><tr><th>Client &amp; SOA</th><th class="num">Billed</th><th class="num">Paid</th><th class="num">Balance</th><th>Action</th></tr></thead>
                <tbody>
                  <?php
                    $openSlice = array_slice(array_filter($issuedBillings, fn($x) => $x['_bal'] > 0.005), 0, 8);
                    if (empty($openSlice)):
                  ?>
                    <tr><td colspan="5" style="text-align:center;color:var(--muted);padding:20px;">No open receivables.</td></tr>
                  <?php else: foreach ($openSlice as $o):
                    $oSent = !empty($o['soa_sent_at']) || (string)$o['payment_status'] === 'SOA Sent' || (float)$o['amount_paid'] > 0;
                  ?>
                    <tr>
                      <td>
                        <div style="font-size:13px;font-weight:800;color:#0f172a;"><?= ops_e($o['client_name']) ?></div>
                        <div style="font-size:11px;color:var(--muted);"><b><?= ops_e($o['soa_no']) ?></b></div>
                      </td>
                      <td class="num">₱<?= number_format($o['_net'], 2) ?></td>
                      <td class="num" style="color:var(--teal);">₱<?= number_format((float)$o['amount_paid'], 2) ?></td>
                      <td class="num" style="color:var(--red);">₱<?= number_format($o['_bal'], 2) ?></td>
                      <td>
                        <?php if ($oSent): ?>
                          <button type="button" class="btn btn-teal btn-sm" onclick='openPayModal(<?= json_encode($o, JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>Receive Payment</button>
                        <?php else: ?>
                          <span class="pill p-warn">⏳ Awaiting Billing Send</span>
                        <?php endif; ?>
                      </td>
                    </tr>
                  <?php endforeach; endif; ?>
                </tbody>
              </table>
            </div>
          </div>

          <div class="card">
            <div class="card-hd">
              <div><h3>Future Retainer Collectibles</h3><div class="sub">Upcoming recurring amounts scheduled to be collected</div></div>
              <button type="button" class="btn btn-ghost btn-sm" onclick="switchView('view-monthly-report')">Full Monthly Report →</button>
            </div>
            <div class="tbl-wrap">
              <table>
                <thead><tr><th>Due Month</th><th class="num">Retainers</th><th class="num">Projected Collectible</th></tr></thead>
                <tbody>
                  <?php if (empty($futureProj['by_month'])): ?>
                    <tr><td colspan="3" style="text-align:center;color:var(--muted);padding:20px;">No active recurring retainers scheduled.</td></tr>
                  <?php else: foreach ($futureProj['by_month'] as $fm): ?>
                    <tr>
                      <td><b><?= ops_e($fm['label']) ?></b></td>
                      <td class="num"><?= (int)$fm['count'] ?></td>
                      <td class="num">₱<?= number_format((float)$fm['amount'], 2) ?></td>
                    </tr>
                  <?php endforeach; endif; ?>
                </tbody>
              </table>
            </div>
          </div>
        </div>
      </section>

      <!-- VIEW 2: COLLECTION REGISTER -->
      <section class="view-pane" id="view-register">
        <div class="card">
          <div class="card-hd">
            <div><h3>Collection Register (Same Issued Billing Transactions)</h3><div class="sub">Verify bank payments, upload proofs, log Promises to Pay, or dispatch cleared engagements to Operations</div></div>
          </div>
          <div class="toolbar">
            <input type="text" class="inp" id="cSearch" placeholder="Search SOA #, client, or ref..." oninput="filterColTable()" style="min-width:220px;">
            <select class="sel" id="cBucket" onchange="filterColTable()">
              <option value="">All Aging / Status</option>
              <option value="OPEN">All Open AR (Balance &gt; 0)</option>
              <option value="NONPAY">⚠ All Non-Payment / Unpaid Flags</option>
              <option value="ST:Reminder Sent">Status: Reminder Sent</option>
              <option value="ST:Overdue / Follow-up">Status: Overdue / Follow-up</option>
              <option value="ST:Client Disputed">Status: Client Disputed</option>
              <option value="ST:Service On Hold">Status: Service On Hold</option>
              <option value="ST:Defaulted / Cancelled">Status: Defaulted / Cancelled</option>
              <option value="ST:Write-Off / Uncollectible">Status: Write-Off / Uncollectible</option>
              <option value="current">Aging: Current</option>
              <option value="d1_30">Aging: 1–30 Days Overdue</option>
              <option value="d31_60">Aging: 31–60 Days Overdue</option>
              <option value="d61_90">Aging: 61–90 Days Overdue</option>
              <option value="over90">Aging: Over 90 Days Overdue</option>
              <option value="paid">Fully Paid</option>
            </select>
            <select class="sel" id="cSvc" onchange="filterColTable()">
              <option value="">All Service Lines</option>
              <?php foreach (OPS_SERVICE_LINES as $sl): ?>
                <option value="<?= ops_e($sl) ?>"><?= ops_e($sl) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="tbl-wrap">
            <table id="colTable">
              <thead>
                <tr>
                  <th>Client &amp; SOA Ref</th>
                  <th>Service</th>
                  <th class="num">Billed (Fee + Advances)</th>
                  <th class="num">Paid</th>
                  <th class="num">Balance</th>
                  <th>Due / Aging</th>
                  <th>Status</th>
                  <th>Actions</th>
                </tr>
              </thead>
              <tbody>
                <?php
                  $nonPayStatuses = ['Reminder Sent', 'Overdue / Follow-up', 'Client Disputed', 'Service On Hold', 'Defaulted / Cancelled', 'Write-Off / Uncollectible'];
                  foreach ($issuedBillings as $b):
                  $st = (string)$b['payment_status'];
                  $isNonPay = in_array($st, $nonPayStatuses, true);
                  $isClosedNonPay = in_array($st, ['Defaulted / Cancelled', 'Write-Off / Uncollectible'], true);
                  $pc = $st === 'Fully Paid' ? 'p-paid'
                      : ($st === '50% DP Paid' ? 'p-dp'
                      : (in_array($st, ['Pending Owner Approval', 'Reminder Sent'], true) ? 'p-warn'
                      : (in_array($st, ['Overdue / Follow-up', 'Service On Hold', 'Defaulted / Cancelled', 'Write-Off / Uncollectible'], true) ? 'p-red' : 'p-open')));
                  $pillStyle = '';
                  if ($st === 'Client Disputed') $pillStyle = 'background:#f3e8ff;color:#6b21a8;';
                  elseif ($st === 'Defaulted / Cancelled') $pillStyle = 'background:#7f1d1d;color:#ffffff;';
                  elseif ($st === 'Write-Off / Uncollectible') $pillStyle = 'background:#334155;color:#ffffff;';
                  $soaSent = !empty($b['soa_sent_at']) || $st === 'SOA Sent' || $isNonPay || (float)$b['amount_paid'] > 0;
                  $colRem = trim((string)($b['collection_remarks'] ?? ''));
                ?>
                  <tr data-search="<?= ops_e(strtolower($b['client_name'] . ' ' . $b['soa_no'] . ' ' . $b['ref_no'])) ?>"
                      data-bucket="<?= ops_e($b['_bucket']) ?>"
                      data-status="<?= ops_e($st) ?>"
                      data-nonpay="<?= $isNonPay ? '1' : '0' ?>"
                      data-open="<?= $b['_bal'] > 0.005 ? '1' : '0' ?>"
                      data-svc="<?= ops_e($b['service_line']) ?>">
                    <td>
                      <div style="font-size:13.5px;font-weight:800;color:#0f172a;"><?= ops_e($b['client_name']) ?></div>
                      <div style="font-size:11px;color:var(--muted);margin-top:2px;"><b><?= ops_e($b['soa_no']) ?></b> · <?= ops_e($b['ref_no']) ?></div>
                    </td>
                    <td>
                      <div><?= ops_e($b['description']) ?></div>
                      <div style="font-size:11px;color:var(--muted);"><?= ops_e($b['service_line']) ?> · <?= ops_e($b['eng_freq']) ?></div>
                    </td>
                    <td class="num">
                      <div style="font-size:13px;"><b>₱<?= number_format($b['_net'], 2) ?></b></div>
                      <div style="font-size:10.5px;color:var(--muted);font-weight:600;">Fee: ₱<?= number_format((float)$b['total_fee'], 2) ?></div>
                      <?php
                        $rowAdvs = $advancesByBilling[(int)$b['id']] ?? [];
                        $rowAdvAmt = (float)($b['advances_amount'] ?? 0);
                        if ($rowAdvAmt > 0.005 || !empty($rowAdvs)):
                      ?>
                        <div style="font-size:10.5px;color:#0f766e;font-weight:700;" title="<?= ops_e((string)($b['advances_note'] ?? '')) ?>">+ Advances: ₱<?= number_format($rowAdvAmt, 2) ?></div>
                        <?php foreach ($rowAdvs as $ra): ?>
                          <div style="font-size:10px;color:#475569;margin-top:1px;text-align:right;">
                            <?= ops_e($ra['category']) ?>: ₱<?= number_format((float)$ra['amount'], 2) ?>
                          </div>
                        <?php endforeach; ?>
                      <?php endif; ?>
                    </td>
                    <td class="num" style="color:var(--teal);">₱<?= number_format((float)$b['amount_paid'], 2) ?></td>
                    <td class="num" style="color:<?= $b['_bal'] > 0.005 ? 'var(--red)' : 'var(--green)' ?>;">₱<?= number_format($b['_bal'], 2) ?></td>
                    <td>
                      <div><?= ops_e($b['due_date'] ?: '—') ?></div>
                      <span class="pill <?= in_array($b['_bucket'], ['d61_90','over90'], true) ? 'p-red' : ($b['_bucket'] === 'paid' ? 'p-paid' : 'p-muted') ?>">
                        <?= ops_e($b['_bucket_label']) ?><?= $b['_days_over'] > 0 ? " ({$b['_days_over']}d)" : '' ?>
                      </span>
                    </td>
                    <td>
                      <span class="pill <?= $pc ?>"<?= $pillStyle ? ' style="' . $pillStyle . '"' : '' ?>><?= ops_e($st) ?></span>
                      <?php if ($colRem !== ''): ?>
                        <div style="font-size:10.5px;color:#64748b;margin-top:3px;max-width:170px;line-height:1.3;" title="<?= ops_e($colRem) ?>"><?= ops_e(mb_strimwidth($colRem, 0, 68, '…')) ?></div>
                      <?php endif; ?>
                    </td>
                    <td>
                      <div style="display:flex;gap:5px;flex-wrap:wrap;align-items:center;">
                        <?php if ($b['_bal'] > 0.005): ?>
                          <?php if ($soaSent): ?>
                            <?php if (!$isClosedNonPay): ?>
                              <button type="button" class="btn btn-teal btn-sm" onclick='openPayModal(<?= json_encode($b, JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>💵 Receive Payment</button>
                            <?php endif; ?>
                            <button type="button" class="btn btn-sm" style="background:<?= $isNonPay ? '#fef2f2' : '#fff7ed' ?>;color:<?= $isNonPay ? '#991b1b' : '#9a3412' ?>;border:1px solid <?= $isNonPay ? '#fca5a5' : '#fdba74' ?>;" onclick='openNonPayModal(<?= json_encode($b, JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'><?= $isNonPay ? '↺ Update Status' : '⚠ Non-Payment' ?></button>
                          <?php else: ?>
                            <span class="pill p-warn" title="Billing must email/send this SOA to the client before Collection can receive payment">⏳ Awaiting Billing Send</span>
                          <?php endif; ?>
                        <?php endif; ?>
                        <?php if ((int)$b['stage_no'] < 8 && ((float)$b['amount_paid'] > 0 || !empty($b['dp_waived']))): ?>
                          <button type="button" class="btn btn-primary btn-sm" onclick="dispatchToOps(<?= (int)$b['id'] ?>)">🚀 Dispatch Ops</button>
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

      <!-- VIEW 3: COLLECTION RECEIPTS & PROOF OF PAYMENT -->
      <section class="view-pane" id="view-receipts">
        <div class="card">
          <div class="card-hd">
            <div><h3>Collection Receipts &amp; Proof of Payment</h3><div class="sub">Complete ledger of bank-verified payments &amp; itemized receipts (Service Fee + Client Advances)</div></div>
            <a class="btn btn-ghost btn-sm" href="collection_api.php?action=export_collections_csv">⬇ Export Collections CSV</a>
          </div>
          <div class="tbl-wrap">
            <table>
              <thead><tr><th>Date</th><th>OR / Bank Ref</th><th>SOA No</th><th>Client</th><th>Type / Mode</th><th class="num">Amount</th><th>Verified By</th><th>Proof / OR</th></tr></thead>
              <tbody>
                <?php if (empty($payments)): ?>
                  <tr><td colspan="8" style="text-align:center;color:var(--muted);padding:20px;">No verified payments recorded yet.</td></tr>
                <?php else: foreach ($payments as $p): ?>
                  <tr>
                    <td><?= ops_e($p['payment_date']) ?></td>
                    <td><b><?= ops_e($p['or_reference']) ?></b></td>
                    <td><?= ops_e($p['soa_no']) ?></td>
                    <td><?= ops_e($p['client_name']) ?></td>
                    <td><?= ops_e($p['payment_type']) ?><div style="font-size:11px;color:var(--muted);"><?= ops_e($p['payment_mode']) ?></div></td>
                    <td class="num" style="color:var(--teal);">₱<?= number_format((float)$p['amount'], 2) ?></td>
                    <td><?= ops_e($p['received_by_name']) ?></td>
                    <td>
                      <div style="display:flex;gap:5px;">
                        <a class="btn btn-ghost btn-sm" target="_blank" href="or_print.php?id=<?= (int)$p['id'] ?>">🖨 Print OR</a>
                        <?php if (!empty($p['proof_file'])): ?>
                          <a class="btn btn-teal btn-sm" target="_blank" href="<?= ops_e($p['proof_file']) ?>">📎 Proof</a>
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

      <!-- VIEW 4: PROMISE TO PAY & CLIENT FOLLOW-UPS -->
      <section class="view-pane" id="view-followups">
        <div class="card">
          <div class="card-hd">
            <div><h3>Promise to Pay (PTP) &amp; Client Follow-ups</h3><div class="sub">Track payment commitments, call/email logs, and overdue promises</div></div>
          </div>
          <div class="tbl-wrap">
            <table>
              <thead><tr><th>Logged</th><th>SOA / Client</th><th>Type</th><th>PTP Date</th><th class="num">Promised Amt</th><th>Notes &amp; Next Follow-up</th><th>Status</th><th>Update</th></tr></thead>
              <tbody>
                <?php if (empty($followups)): ?>
                  <tr><td colspan="8" style="text-align:center;color:var(--muted);padding:20px;">No Promises to Pay or follow-ups logged yet. Use "PTP / Log" on any open invoice in the Collection Register.</td></tr>
                <?php else: foreach ($followups as $f):
                  $fst = (string)$f['status'];
                  $isOverPtp = ($fst === 'Open' && !empty($f['ptp_date']) && $f['ptp_date'] < $todayStr);
                  $fpc = $fst === 'Fulfilled' ? 'p-paid' : ($fst === 'Broken' || $isOverPtp ? 'p-red' : ($fst === 'Open' ? 'p-warn' : 'p-muted'));
                ?>
                  <tr>
                    <td><?= ops_e(substr((string)$f['created_at'], 0, 10)) ?></td>
                    <td><b><?= ops_e($f['soa_no']) ?></b><div style="font-size:11px;color:var(--muted);"><?= ops_e($f['client_name']) ?></div></td>
                    <td><?= ops_e($f['followup_type']) ?></td>
                    <td><?= ops_e($f['ptp_date'] ?: '—') ?><?= $isOverPtp ? ' <span class="pill p-red">Overdue</span>' : '' ?></td>
                    <td class="num"><?= (float)$f['ptp_amount'] > 0 ? '₱' . number_format((float)$f['ptp_amount'], 2) : '—' ?></td>
                    <td>
                      <div><?= ops_e($f['notes'] ?: '—') ?></div>
                      <?php if (!empty($f['next_followup_date'])): ?><div style="font-size:11px;color:var(--muted);">Next Follow-up: <?= ops_e($f['next_followup_date']) ?></div><?php endif; ?>
                    </td>
                    <td><span class="pill <?= $fpc ?>"><?= ops_e($fst) ?></span></td>
                    <td>
                      <?php if ($fst === 'Open'): ?>
                        <button type="button" class="btn btn-teal btn-sm" onclick="updateFollowup(<?= (int)$f['id'] ?>, 'Fulfilled')">Fulfilled</button>
                        <button type="button" class="btn btn-red btn-sm" onclick="updateFollowup(<?= (int)$f['id'] ?>, 'Broken')">Broken</button>
                      <?php else: ?>
                        <span style="font-size:11px;color:var(--muted);"><?= ops_e($f['created_by_name']) ?></span>
                      <?php endif; ?>
                    </td>
                  </tr>
                <?php endforeach; endif; ?>
              </tbody>
            </table>
          </div>
        </div>
      </section>

      <!-- VIEW 5: MONTHLY COLLECTIBLE REPORT -->
      <section class="view-pane" id="view-monthly-report">
        <div class="card">
          <div class="card-hd">
            <div>
              <h3>Monthly Collectible Report (Management Summary)</h3>
              <div class="sub">Issued Billings vs. Actual Collections vs. Remaining Amount to Collect per Month</div>
            </div>
            <div style="display:flex;gap:8px;">
              <button type="button" class="btn btn-ghost btn-sm" onclick="window.print()">🖨 Print Report</button>
              <a class="btn btn-teal btn-sm" href="collection_api.php?action=export_monthly_collectibles_csv">⬇ Export CSV</a>
            </div>
          </div>
          <div class="tbl-wrap">
            <table>
              <thead><tr><th>Month</th><th class="num">Invoices</th><th class="num">Issued Billed</th><th class="num">Collected</th><th class="num">Remaining Collectible</th><th class="num">Collection Rate</th></tr></thead>
              <tbody>
                <?php foreach ($monthlyReport as $mr):
                  $rate = $mr['billed'] > 0 ? round(($mr['paid'] / $mr['billed']) * 100, 1) : 0.0;
                ?>
                  <tr>
                    <td><b><?= ops_e($mr['label']) ?></b></td>
                    <td class="num"><?= (int)$mr['count'] ?></td>
                    <td class="num">₱<?= number_format((float)$mr['billed'], 2) ?></td>
                    <td class="num" style="color:var(--teal);">₱<?= number_format((float)$mr['paid'], 2) ?></td>
                    <td class="num" style="color:<?= $mr['bal'] > 0.005 ? 'var(--red)' : 'var(--green)' ?>;">₱<?= number_format((float)$mr['bal'], 2) ?></td>
                    <td class="num"><?= number_format($rate, 1) ?>%</td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>

        <div class="card">
          <div class="card-hd">
            <div>
              <h3>Future Retainer Collectibles Forecast (Next 6 Months)</h3>
              <div class="sub">Upcoming recurring retainer fees expected to be collected by due date</div>
            </div>
          </div>
          <div class="tbl-wrap">
            <table>
              <thead><tr><th>Due Date</th><th>Billing Date</th><th>Client</th><th>Service</th><th>Frequency</th><th class="num">Expected Collectible</th></tr></thead>
              <tbody>
                <?php if (empty($futureProj['items'])): ?>
                  <tr><td colspan="6" style="text-align:center;color:var(--muted);padding:20px;">No future recurring retainers scheduled.</td></tr>
                <?php else: foreach (array_slice($futureProj['items'], 0, 80) as $fi): ?>
                  <tr>
                    <td><b><?= ops_e($fi['due_date']) ?></b></td>
                    <td><?= ops_e($fi['billing_date']) ?></td>
                    <td><b><?= ops_e($fi['client_name']) ?></b></td>
                    <td><?= ops_e($fi['title']) ?></td>
                    <td><span class="pill p-open"><?= ops_e($fi['billing_frequency']) ?></span></td>
                    <td class="num">₱<?= number_format((float)$fi['amount'], 2) ?></td>
                  </tr>
                <?php endforeach; endif; ?>
              </tbody>
            </table>
          </div>
        </div>
      </section>

      <!-- VIEW 6: SPECIAL CASES -->
      <section class="view-pane" id="view-special">
        <div class="card">
          <div class="card-hd">
            <div><h3>Special Cases (Owner / Admin Clearance)</h3><div class="sub">Engagements requesting clearance to proceed to Operations without 50% Down Payment</div></div>
          </div>
          <div class="tbl-wrap">
            <table>
              <thead><tr><th>SOA / Ref</th><th>Client</th><th class="num">Fee</th><th>Reason / Justification</th><th>Status</th><th>Decision</th></tr></thead>
              <tbody>
                <?php if (empty($specialCases)): ?>
                  <tr><td colspan="6" style="text-align:center;color:var(--muted);padding:20px;">No Special Case clearance requests.</td></tr>
                <?php else: foreach ($specialCases as $sp):
                  $spSt = (string)$sp['payment_status'];
                ?>
                  <tr>
                    <td><b><?= ops_e($sp['soa_no']) ?></b><div style="font-size:11px;color:var(--muted);"><?= ops_e($sp['ref_no']) ?></div></td>
                    <td><?= ops_e($sp['client_name']) ?></td>
                    <td class="num">₱<?= number_format($sp['_net'], 2) ?></td>
                    <td><?= ops_e($sp['special_case_note'] ?: '—') ?></td>
                    <td><span class="pill <?= $spSt === 'Pending Owner Approval' ? 'p-warn' : 'p-paid' ?>"><?= ops_e($spSt) ?></span></td>
                    <td>
                      <?php if ($spSt === 'Pending Owner Approval' && $isAdm): ?>
                        <button type="button" class="btn btn-teal btn-sm" onclick="decideSpecial(<?= (int)$sp['id'] ?>, 'Approved')">Approve &amp; Dispatch</button>
                        <button type="button" class="btn btn-red btn-sm" onclick="decideSpecial(<?= (int)$sp['id'] ?>, 'Rejected')">Reject</button>
                      <?php elseif ($spSt === 'Pending Owner Approval'): ?>
                        <span style="font-size:11px;color:var(--muted);">Awaiting Owner / Admin</span>
                      <?php else: ?>
                        <span style="font-size:11px;color:var(--muted);"><?= ops_e($sp['owner_approved_by'] ?: '—') ?></span>
                      <?php endif; ?>
                    </td>
                  </tr>
                <?php endforeach; endif; ?>
              </tbody>
            </table>
          </div>
        </div>
      </section>

      <!-- VIEW 7: ADMIN AR OVERVIEW (OWNERS / ADMIN ONLY) -->
      <?php if ($isAdm): ?>
      <section class="view-pane" id="view-admin">
        <div class="kpi-grid">
          <div class="kpi blue"><div class="k-lbl">Expected Billings</div><div class="k-val">₱<?= number_format($expectedAll, 2) ?></div><div class="k-sub">Unbilled + Issued</div></div>
          <div class="kpi"><div class="k-lbl">Actual Billings</div><div class="k-val">₱<?= number_format($totalBilled, 2) ?></div><div class="k-sub">Billing Completion: <b><?= number_format($billingCompPct, 1) ?>%</b></div></div>
          <div class="kpi amber"><div class="k-lbl">Unbilled Amount</div><div class="k-val">₱<?= number_format($unbilledAll, 2) ?></div><div class="k-sub">Pending in Billing Portal</div></div>
          <div class="kpi green"><div class="k-lbl">Actual Collections</div><div class="k-val">₱<?= number_format($totalCollected, 2) ?></div><div class="k-sub">Collection Rate: <b><?= number_format($collectionRate, 1) ?>%</b></div></div>
          <div class="kpi red"><div class="k-lbl">Outstanding AR</div><div class="k-val">₱<?= number_format($outstandingAR, 2) ?></div><div class="k-sub">Remaining Collectible</div></div>
        </div>
        <div class="card">
          <div class="card-hd"><div><h3>Department Performance &amp; Governance Controls</h3><div class="sub">Consolidated Billing &amp; Collection KPIs</div></div></div>
          <div class="tbl-wrap">
            <table>
              <thead><tr><th>Metric</th><th class="num">Result</th><th>Pending Approvals</th></tr></thead>
              <tbody>
                <tr><td><b>Billing Completion Rate</b> (Generated / Expected)</td><td class="num"><?= number_format($billingCompPct, 1) ?>%</td><td><?= $pendingAdjCnt ?> Pending Billing Adjustment(s)</td></tr>
                <tr><td><b>Collection Rate</b> (Applied Collections / Issued Billings)</td><td class="num"><?= number_format($collectionRate, 1) ?>%</td><td><?= $pendingSpCount ?> Pending Special Case(s)</td></tr>
                <tr><td><b>Future 6-Month Projected Retainers</b></td><td class="num">₱<?= number_format((float)$futureProj['total'], 2) ?></td><td><?= count($futureProj['items']) ?> Scheduled Cycles</td></tr>
              </tbody>
            </table>
          </div>
        </div>
      </section>
      <?php endif; ?>
      <!-- VIEW: CLIENT ADVANCES VALIDATION -->
      <section class="view-pane" id="view-advances">
        <div class="card">
          <div class="card-hd">
            <div>
              <h3>💳 Client Advances &amp; Out-of-Pocket Reimbursements Validation</h3>
              <div style="font-size:12px;color:var(--muted);margin-top:2px;">Billing adds advances on top of service fees; Collection validates receipts &amp; amounts before/during collection.</div>
            </div>
            <span class="pill <?= $pendingAdvCount > 0 ? 'p-warn' : 'p-paid' ?>"><?= $pendingAdvCount ?> Pending Validation</span>
          </div>
          <div class="tbl-wrap">
            <table>
              <thead>
                <tr>
                  <th>SOA No</th>
                  <th>Client</th>
                  <th>Category &amp; Particulars</th>
                  <th>Receipt / Ref</th>
                  <th class="num">Advance Amount</th>
                  <th>Added By</th>
                  <th>Status</th>
                  <th>Validation</th>
                </tr>
              </thead>
              <tbody>
                <?php if (empty($advancesList)): ?>
                  <tr><td colspan="8" style="text-align:center;color:var(--muted);padding:24px;">No client advances recorded yet.</td></tr>
                <?php else: foreach ($advancesList as $av):
                  $avSt = (string)$av['status'];
                  $avCls = $avSt === 'Validated' ? 'p-paid' : ($avSt === 'Disputed' ? 'p-red' : 'p-warn');
                ?>
                  <tr>
                    <td><b><?= ops_e($av['soa_no']) ?></b></td>
                    <td><b><?= ops_e($av['client_name']) ?></b><div style="font-size:11px;color:var(--muted);"><?= ops_e($av['client_code']) ?></div></td>
                    <td>
                      <div style="font-weight:700;"><?= ops_e($av['description']) ?></div>
                      <div style="font-size:11px;color:var(--muted);"><?= ops_e($av['category']) ?></div>
                    </td>
                    <td><?= ops_e($av['receipt_ref'] ?: '—') ?></td>
                    <td class="num">₱<?= number_format((float)$av['amount'], 2) ?></td>
                    <td><?= ops_e($av['added_by_name']) ?><div style="font-size:10.5px;color:var(--muted);"><?= ops_e($av['created_at']) ?></div></td>
                    <td>
                      <span class="pill <?= $avCls ?>"><?= ops_e($avSt) ?></span>
                      <?php if (!empty($av['validated_by_name'])): ?>
                        <div style="font-size:10.5px;color:var(--muted);">By <?= ops_e($av['validated_by_name']) ?></div>
                      <?php endif; ?>
                      <?php if (!empty($av['validation_notes'])): ?>
                        <div style="font-size:10.5px;color:#475569;"><?= ops_e($av['validation_notes']) ?></div>
                      <?php endif; ?>
                    </td>
                    <td>
                      <?php if ($avSt === 'Pending Validation'): ?>
                        <div style="display:flex;gap:5px;flex-wrap:wrap;">
                          <button type="button" class="btn btn-teal btn-sm" onclick="validateAdvance(<?= (int)$av['id'] ?>, 'Validated')">✓ Validate</button>
                          <button type="button" class="btn btn-red btn-sm" onclick="validateAdvance(<?= (int)$av['id'] ?>, 'Disputed')">⚠ Dispute</button>
                        </div>
                      <?php else: ?>
                        <span style="font-size:11px;color:var(--muted);">Reviewed</span>
                      <?php endif; ?>
                    </td>
                  </tr>
                <?php endforeach; endif; ?>
              </tbody>
            </table>
          </div>
        </div>
      </section>
      <script>
      async function validateAdvance(advId, decision) {
        const notes = decision === 'Disputed'
          ? (prompt('Enter reason for disputing this advance (returns to Billing):') || '')
          : (prompt('Optional validation note / receipt check remarks:') || '');
        if (decision === 'Disputed' && !notes.trim()) {
          alert('Please provide a reason when disputing an advance.');
          return;
        }
        try {
          const fd = new FormData();
          fd.append('csrf', CSRF);
          fd.append('advance_id', String(advId));
          fd.append('decision', decision);
          fd.append('validation_notes', notes);
          const res = await fetch('collection_api.php?action=validate_advance', { method: 'POST', body: fd, credentials: 'same-origin' });
          const data = await res.json();
          if (!res.ok || !data.ok) throw new Error(data.error || 'Validation failed');
          showToast(data.message || ('Advance ' + decision));
          setTimeout(() => location.reload(), 650);
        } catch (err) {
          showToast(err.message, true);
        }
      }
      </script>
    </div>
  </main>
</div>

<!-- MODAL: RECEIVE & VERIFY PAYMENT -->
<div class="modal-bg" id="payModal">
  <div class="modal">
    <div class="modal-hd"><h3>Receive &amp; Verify Client Payment</h3><button type="button" class="btn btn-ghost btn-sm" onclick="closeModal('payModal')">✕</button></div>
    <form id="payForm" onsubmit="submitPayment(event)" enctype="multipart/form-data">
      <div class="modal-bd">
        <input type="hidden" name="billing_id" id="payBillId">
        <div class="fg"><label>Invoice / Client</label><input type="text" id="payLabel" readonly style="background:#f8fafc;"></div>
        <div style="display:flex;gap:8px;margin-bottom:12px;">
          <button type="button" class="btn btn-ghost btn-sm" id="btnFill50" onclick="fillPayPct(0.5)">Fill 50% DP</button>
          <button type="button" class="btn btn-ghost btn-sm" id="btnFillFull" onclick="fillPayPct(1.0)">Fill Remaining Balance</button>
        </div>
        <div class="fg-row">
          <div class="fg"><label>Amount Received (PHP) *</label><input type="number" step="0.01" min="0.01" name="amount_paid" id="payAmt" required></div>
          <div class="fg"><label>Payment Date *</label><input type="date" name="payment_date" value="<?= date('Y-m-d') ?>" required></div>
        </div>
        <div class="fg-row">
          <div class="fg"><label>OR / Bank Reference No. *</label><input type="text" name="or_reference" id="payOr" required placeholder="e.g. OR-2026-0145"></div>
          <div class="fg">
            <label>Payment Mode *</label>
            <select name="payment_mode">
              <option value="Bank Transfer">Bank Transfer</option>
              <option value="Check Deposit">Check Deposit</option>
              <option value="GCash / Online">GCash / Online</option>
              <option value="Cash">Cash</option>
            </select>
          </div>
        </div>
        <div class="fg"><label>Payment Proof (Deposit Slip / Bank Screenshot — PDF/JPG/PNG)</label><input type="file" name="payment_proof" accept=".pdf,.png,.jpg,.jpeg,.webp"></div>
        <div class="fg"><label>Verification Remarks</label><textarea name="remarks" rows="2" placeholder="Bank account verified, deposit date, etc."></textarea></div>
      </div>
      <div class="modal-ft">
        <button type="button" class="btn btn-ghost" onclick="closeModal('payModal')">Cancel</button>
        <button type="submit" class="btn btn-teal">Verify Payment &amp; Issue OR</button>
      </div>
    </form>
  </div>
</div>

<!-- MODAL: LOG PROMISE TO PAY / FOLLOW-UP -->
<div class="modal-bg" id="ptpModal">
  <div class="modal">
    <div class="modal-hd"><h3>Log Promise to Pay / Client Follow-up</h3><button type="button" class="btn btn-ghost btn-sm" onclick="closeModal('ptpModal')">✕</button></div>
    <form onsubmit="submitColForm(event, 'log_followup', 'ptpModal')">
      <div class="modal-bd">
        <input type="hidden" name="billing_id" id="ptpBillId">
        <div class="fg"><label>Invoice / Client</label><input type="text" id="ptpLabel" readonly style="background:#f8fafc;"></div>
        <div class="fg-row">
          <div class="fg">
            <label>Follow-up Type *</label>
            <select name="followup_type">
              <option value="Promise to Pay">Promise to Pay (PTP)</option>
              <option value="Call">Phone Call</option>
              <option value="Email">Email Reminder</option>
              <option value="SMS / Chat">SMS / Chat</option>
            </select>
          </div>
          <div class="fg"><label>Client Contact Person</label><input type="text" name="contact_person" id="ptpContact"></div>
        </div>
        <div class="fg-row">
          <div class="fg"><label>Promised Payment Date</label><input type="date" name="ptp_date" value="<?= date('Y-m-d', strtotime('+3 days')) ?>"></div>
          <div class="fg"><label>Promised Amount (PHP)</label><input type="number" step="0.01" min="0" name="ptp_amount" id="ptpAmt"></div>
        </div>
        <div class="fg"><label>Next Follow-up Date</label><input type="date" name="next_followup_date" value="<?= date('Y-m-d', strtotime('+4 days')) ?>"></div>
        <div class="fg"><label>Notes / Client Feedback *</label><textarea name="notes" rows="3" required placeholder="Summary of conversation or payment commitment..."></textarea></div>
      </div>
      <div class="modal-ft">
        <button type="button" class="btn btn-ghost" onclick="closeModal('ptpModal')">Cancel</button>
        <button type="submit" class="btn btn-primary">Save Log</button>
      </div>
    </form>
  </div>
</div>

<!-- MODAL: SPECIAL CASE REQUEST -->
<div class="modal-bg" id="specialModal">
  <div class="modal">
    <div class="modal-hd"><h3>Request Owner / Admin Clearance (Special Case)</h3><button type="button" class="btn btn-ghost btn-sm" onclick="closeModal('specialModal')">✕</button></div>
    <form onsubmit="submitColForm(event, 'request_owner_clearance', 'specialModal')">
      <div class="modal-bd">
        <input type="hidden" name="billing_id" id="spBillId">
        <div class="fg"><label>Invoice / Client</label><input type="text" id="spLabel" readonly style="background:#f8fafc;"></div>
        <div class="fg"><label>Justification to Proceed Without 50% DP *</label><textarea name="reason" rows="3" required placeholder="Explain why Operations should start before payment verification..."></textarea></div>
      </div>
      <div class="modal-ft">
        <button type="button" class="btn btn-ghost" onclick="closeModal('specialModal')">Cancel</button>
        <button type="submit" class="btn btn-amber">Submit for Owner / Admin Approval</button>
      </div>
    </form>
  </div>
</div>

<!-- MODAL: NON-PAYMENT / UNPAID CLIENT ACTION -->
<div class="modal-bg" id="nonPayModal">
  <div class="modal" style="max-width:520px;">
    <div class="modal-hd" style="background:#7f1d1d;color:#fff;border-radius:14px 14px 0 0;">
      <div>
        <h3 style="margin:0;color:#fff;">⚠ Non-Payment / Collection Action</h3>
        <div id="npSub" style="font-size:11.5px;color:#fecaca;margin-top:2px;">Update status when a client has not paid</div>
      </div>
      <button type="button" class="btn btn-ghost btn-sm" style="background:rgba(255,255,255,0.14);color:#fff;border:none;" onclick="closeModal('nonPayModal')">✕</button>
    </div>
    <form onsubmit="submitColForm(event,'update_nonpayment_status','nonPayModal')">
      <div class="modal-bd">
        <input type="hidden" name="billing_id" id="npBillId">
        <div class="fg">
          <label>Client &amp; SOA</label>
          <input type="text" id="npLabel" readonly style="background:#f8fafc;font-weight:700;">
        </div>
        <div class="fg">
          <label>Non-Payment Scenario / New Status *</label>
          <select name="nonpay_status" id="npStatus" required>
            <option value="Reminder Sent">📧 Reminder Sent — Payment follow-up / demand notice sent</option>
            <option value="Overdue / Follow-up">🔴 Overdue / Follow-up — Past due, actively chasing client</option>
            <option value="Client Disputed">🟣 Client Disputed — Client contesting fee, scope, or billing</option>
            <option value="Service On Hold">⏸ Service On Hold — Pause Operations work until client pays</option>
            <option value="Defaulted / Cancelled">⛔ Defaulted / Cancelled — Client did not pay; engagement cancelled</option>
            <option value="Write-Off / Uncollectible">📉 Write-Off / Uncollectible — Bad debt / closed uncollectible</option>
            <option value="SOA Sent">↺ Reactivate (SOA Sent) — Restore to active open receivable</option>
          </select>
        </div>
        <div class="fg">
          <label>Next Follow-up Date (optional)</label>
          <input type="date" name="next_followup_date" id="npNextDate">
        </div>
        <div class="fg">
          <label>Reason / Collection Remarks *</label>
          <textarea name="remarks" id="npRemarks" rows="3" required placeholder="e.g., Client unresponsive after 3 reminders; service placed on hold until 50% DP is settled."></textarea>
        </div>
      </div>
      <div class="modal-ft">
        <button type="button" class="btn btn-ghost" onclick="closeModal('nonPayModal')">Cancel</button>
        <button type="submit" class="btn" style="background:#b91c1c;color:#fff;">Save Collection Status</button>
      </div>
    </form>
  </div>
</div>

<div class="toast" id="toastBox"></div>

<script>
const CSRF = <?= json_encode($csrf) ?>;
let currentPayRow = null;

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

function openPayModal(b) {
  currentPayRow = b;
  document.getElementById('payBillId').value = b.id;
  document.getElementById('payLabel').value = b.soa_no + ' — ' + b.client_name + ' (Bal: ₱' + Number(b._bal || 0).toLocaleString('en-PH', {minimumFractionDigits:2}) + ')';
  document.getElementById('payAmt').value = Number(b._bal || 0).toFixed(2);
  document.getElementById('payOr').value = '';
  openModal('payModal');
}

function fillPayPct(pct) {
  if (!currentPayRow) return;
  const val = pct === 0.5 ? Math.min(Number(currentPayRow._bal || 0), Number(currentPayRow._net || 0) * 0.5) : Number(currentPayRow._bal || 0);
  document.getElementById('payAmt').value = val.toFixed(2);
}

function openPtpModal(b) {
  document.getElementById('ptpBillId').value = b.id;
  document.getElementById('ptpLabel').value = b.soa_no + ' — ' + b.client_name;
  document.getElementById('ptpContact').value = b.contact_person || '';
  document.getElementById('ptpAmt').value = Number(b._bal || 0).toFixed(2);
  openModal('ptpModal');
}

function openSpecialModal(b) {
  document.getElementById('spBillId').value = b.id;
  document.getElementById('spLabel').value = b.soa_no + ' — ' + b.client_name;
  openModal('specialModal');
}

function openNonPayModal(b) {
  document.getElementById('npBillId').value = b.id;
  document.getElementById('npLabel').value = b.client_name + ' · ' + b.soa_no + ' (Balance: ₱' + Number(b._bal || 0).toLocaleString('en-PH', {minimumFractionDigits:2}) + ')';
  const curSt = b.payment_status || '';
  const sel = document.getElementById('npStatus');
  if (sel) {
    const valid = Array.from(sel.options).some(o => o.value === curSt);
    sel.value = valid && curSt !== 'SOA Sent' ? curSt : 'Reminder Sent';
  }
  const rem = document.getElementById('npRemarks');
  if (rem) rem.value = b.collection_remarks || '';
  const dt = document.getElementById('npNextDate');
  if (dt) dt.value = '';
  openModal('nonPayModal');
}

async function submitPayment(e) {
  e.preventDefault();
  const fd = new FormData(e.target);
  fd.append('action', 'record_payment');
  fd.append('csrf_token', CSRF);
  const res = await fetch('collection_api.php', { method: 'POST', body: fd, headers: { 'X-CSRF-Token': CSRF, 'X-Requested-With': 'XMLHttpRequest' } });
  const data = await res.json();
  if (!res.ok || !data.ok) { showToast(data.error || 'Payment verification failed.', false); return; }
  closeModal('payModal');
  showToast(data.message || 'Payment verified!', true);
  setTimeout(() => location.reload(), 800);
}

async function submitColForm(e, action, modalId) {
  e.preventDefault();
  const fd = new FormData(e.target);
  fd.append('action', action);
  fd.append('csrf_token', CSRF);
  const res = await fetch('collection_api.php', { method: 'POST', body: fd, headers: { 'X-CSRF-Token': CSRF, 'X-Requested-With': 'XMLHttpRequest' } });
  const data = await res.json();
  if (!res.ok || !data.ok) { showToast(data.error || 'Action failed.', false); return; }
  closeModal(modalId);
  showToast(data.message || 'Saved!', true);
  setTimeout(() => location.reload(), 700);
}

async function updateFollowup(id, status) {
  const fd = new FormData();
  fd.append('action', 'update_followup_status');
  fd.append('followup_id', id);
  fd.append('status', status);
  fd.append('csrf_token', CSRF);
  const res = await fetch('collection_api.php', { method: 'POST', body: fd, headers: { 'X-CSRF-Token': CSRF, 'X-Requested-With': 'XMLHttpRequest' } });
  const data = await res.json();
  if (!res.ok || !data.ok) { showToast(data.error || 'Failed.', false); return; }
  showToast(data.message, true);
  setTimeout(() => location.reload(), 600);
}

async function dispatchToOps(billId) {
  const fd = new FormData();
  fd.append('action', 'dispatch_to_delivery');
  fd.append('billing_id', billId);
  fd.append('csrf_token', CSRF);
  const res = await fetch('collection_api.php', { method: 'POST', body: fd, headers: { 'X-CSRF-Token': CSRF, 'X-Requested-With': 'XMLHttpRequest' } });
  const data = await res.json();
  if (!res.ok || !data.ok) { showToast(data.error || 'Dispatch failed.', false); return; }
  showToast(data.message, true);
  setTimeout(() => location.reload(), 700);
}

async function decideSpecial(billId, decision) {
  const remarks = prompt('Optional remarks for ' + decision + ':') || '';
  const fd = new FormData();
  fd.append('action', 'decide_special_case');
  fd.append('billing_id', billId);
  fd.append('decision', decision);
  fd.append('remarks', remarks);
  fd.append('csrf_token', CSRF);
  const res = await fetch('collection_api.php', { method: 'POST', body: fd, headers: { 'X-CSRF-Token': CSRF, 'X-Requested-With': 'XMLHttpRequest' } });
  const data = await res.json();
  if (!res.ok || !data.ok) { showToast(data.error || 'Failed.', false); return; }
  showToast(data.message, true);
  setTimeout(() => location.reload(), 700);
}

function filterColTable() {
  const q = (document.getElementById('cSearch').value || '').toLowerCase().trim();
  const bk = document.getElementById('cBucket').value;
  const sv = document.getElementById('cSvc').value;
  document.querySelectorAll('#colTable tbody tr').forEach(tr => {
    const okQ = !q || (tr.dataset.search || '').includes(q);
    let okB = true;
    if (bk) {
      if (bk === 'OPEN') okB = tr.dataset.open === '1';
      else if (bk === 'NONPAY') okB = tr.dataset.nonpay === '1';
      else if (bk.startsWith('ST:')) okB = tr.dataset.status === bk.slice(3);
      else okB = tr.dataset.bucket === bk;
    }
    const okS = !sv || tr.dataset.svc === sv;
    tr.style.display = (okQ && okB && okS) ? '' : 'none';
  });
}

// Preserve active tab across live auto-sync reloads
const _origColSwitch = switchView;
switchView = function(id) {
  _origColSwitch(id);
  try { history.replaceState(null, '', '#' + id); } catch (e) {}
};
if (location.hash && document.getElementById(location.hash.slice(1))) {
  _origColSwitch(location.hash.slice(1));
}

// On-The-Fly Live Auto-Sync (no manual refresh required)
let _colLiveHash = null;
async function checkLiveCollectionUpdates() {
  if (document.hidden) return;
  try {
    const res = await fetch('collection_api.php?action=live_heartbeat', { cache: 'no-store', headers: { 'X-Requested-With': 'XMLHttpRequest' } });
    if (!res.ok) return;
    const data = await res.json();
    if (!data || !data.ok || !data.hash) return;
    if (_colLiveHash === null) { _colLiveHash = data.hash; return; }
    if (data.hash !== _colLiveHash) {
      _colLiveHash = data.hash;
      const hasOpenModal = !!document.querySelector('.modal-bg.open');
      const activeTag = (document.activeElement && document.activeElement.tagName || '').toLowerCase();
      const isTyping = (activeTag === 'input' || activeTag === 'textarea' || activeTag === 'select');
      if (!hasOpenModal && !isTyping) {
        showToast('🔄 New issued SOA / payment update detected — syncing...', true);
        setTimeout(() => location.reload(), 450);
      } else {
        showToast('🔄 New collection queue update arrived — close modal to refresh.', true);
      }
    }
  } catch (e) {}
}
checkLiveCollectionUpdates();
setInterval(checkLiveCollectionUpdates, 12000);
document.addEventListener('visibilitychange', () => { if (!document.hidden) checkLiveCollectionUpdates(); });
</script>
</body>
</html>
