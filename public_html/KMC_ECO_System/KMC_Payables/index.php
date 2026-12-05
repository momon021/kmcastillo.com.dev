<?php
declare(strict_types=1);

/**
 * K.M. CASTILLO TAX AND ACCOUNTING SERVICES — ACCOUNTS PAYABLE & DISBURSEMENT MANAGEMENT
 * Integrated with Client Portfolio, Billing, Collection, Payroll & Operations.
 */

require_once __DIR__ . '/../KMC_Operations/ops_engine.php';

$me   = ops_require_user();
$pdo  = ops_db();
ops_require_payables_access($pdo, $me, false);
$csrf = ops_csrf_token();

$isAdm = ops_is_owner($me) || !empty($me['is_exec']) || !empty($me['can_approve']) || !empty($me['can_manage_users']);

// Load Clients & Engagements for linking client contributions and reimbursable advances
$clients = $pdo->query("SELECT id, client_code, name FROM ops_clients ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);
$engagements = $pdo->query("SELECT e.id, e.ref_no, e.title, e.client_id, c.name AS client_name FROM ops_engagements e JOIN ops_clients c ON c.id = e.client_id ORDER BY e.created_at DESC")->fetchAll(PDO::FETCH_ASSOC);

// Load all Disbursements
$disbursements = $pdo->query("
    SELECT d.*, c.name AS client_name, c.client_code,
           e.ref_no AS eng_ref, b.soa_no, b.amount_paid AS soa_paid,
           (COALESCE(b.total_fee,0) + COALESCE(b.adjustment_amount,0) + COALESCE(b.advances_amount,0)) AS soa_total
    FROM ap_disbursements d
    LEFT JOIN ops_clients c ON c.id = d.client_id
    LEFT JOIN ops_engagements e ON e.id = d.engagement_id
    LEFT JOIN ops_billing_ledger b ON b.id = d.billing_id
    ORDER BY d.created_at DESC
")->fetchAll(PDO::FETCH_ASSOC);

// Load Recurring Obligations
$recurrings = $pdo->query("SELECT * FROM ap_recurring_obligations WHERE status='Active' ORDER BY next_due_date ASC, id ASC")->fetchAll(PDO::FETCH_ASSOC);

// Compute Live KPIs, CEO Cash Flow, Government Contributions, Reimbursements & AP Aging
$paidTotal          = 0.0;
$pendingPaymentAmt  = 0.0;
$pendingApprovalAmt = 0.0;
$outstandingReimAmt = 0.0;
$pendingApprovalCnt = 0;
$forPaymentCnt      = 0;
$reimCount          = 0;

$paidOperating      = 0.0;
$paidContrib        = 0.0;
$paidAdvances       = 0.0;
$loanPrincipalPaid  = 0.0;

$todayStr = date('Y-m-d');
$todayTs  = strtotime($todayStr);

$apAging = [
    'current' => ['label' => 'Current (Not Yet Due)', 'amt' => 0.0, 'cnt' => 0],
    'd1_30'   => ['label' => '1–30 Days Overdue',     'amt' => 0.0, 'cnt' => 0],
    'd31_60'  => ['label' => '31–60 Days Overdue',    'amt' => 0.0, 'cnt' => 0],
    'd61_90'  => ['label' => '61–90 Days Overdue',    'amt' => 0.0, 'cnt' => 0],
    'over90'  => ['label' => 'Over 90 Days Overdue',  'amt' => 0.0, 'cnt' => 0],
];

$govByClient = [];
$reimItems   = [];

foreach ($disbursements as $d) {
    $amt = (float)$d['amount'];
    $st  = (string)$d['status'];
    $cat = (string)$d['category'];

    if ($st === 'Paid' || $st === 'For Reimbursement' || $st === 'Closed') {
        $paidTotal += $amt;
        if ($cat === 'KMC Operating Expenses') {
            $paidOperating += $amt;
            if (!empty($d['is_loan_principal'])) $loanPrincipalPaid += $amt;
        } elseif ($cat === 'Client Government Contributions') {
            $paidContrib += $amt;
        } elseif ($cat === 'Client Advances / Reimbursable') {
            $paidAdvances += $amt;
        }
    } elseif ($st === 'For Payment') {
        $pendingPaymentAmt += $amt;
        $forPaymentCnt++;
    } elseif ($st === 'For Approval') {
        $pendingApprovalAmt += $amt;
        $pendingApprovalCnt++;
    }

    if ($cat === 'Client Advances / Reimbursable' && $st !== 'Rejected') {
        $reimItems[] = $d;
        if ($st === 'For Reimbursement' || $st === 'Paid') {
            $reimCount++;
            if ((string)$d['reimbursement_status'] !== 'Closed') {
                $outstandingReimAmt += $amt;
            }
        }
    }

    if ($cat === 'Client Government Contributions' && !empty($d['client_id']) && $st !== 'Rejected') {
        $ck = (int)$d['client_id'];
        if (!isset($govByClient[$ck])) {
            $govByClient[$ck] = [
                'client_name' => (string)($d['client_name'] ?: 'Client #' . $ck),
                'client_code' => (string)($d['client_code'] ?: ''),
                'billed'      => 0.0,
                'remitted'    => 0.0,
                'pending'     => 0.0,
                'rows'        => [],
            ];
        }
        $govByClient[$ck]['billed'] += $amt;
        if ($st === 'Paid' || $st === 'Closed') {
            $govByClient[$ck]['remitted'] += $amt;
        } else {
            $govByClient[$ck]['pending'] += $amt;
        }
        $govByClient[$ck]['rows'][] = $d;
    }

    // AP Aging for open obligations (For Approval / For Payment)
    if ($st === 'For Approval' || $st === 'For Payment') {
        $dueTs = !empty($d['due_date']) ? strtotime((string)$d['due_date']) : $todayTs;
        $over = max(0, (int)floor(($todayTs - $dueTs) / 86400));
        if ($over === 0)       { $apAging['current']['amt'] += $amt; $apAging['current']['cnt']++; }
        elseif ($over <= 30)   { $apAging['d1_30']['amt']   += $amt; $apAging['d1_30']['cnt']++; }
        elseif ($over <= 60)   { $apAging['d31_60']['amt']  += $amt; $apAging['d31_60']['cnt']++; }
        elseif ($over <= 90)   { $apAging['d61_90']['amt']  += $amt; $apAging['d61_90']['cnt']++; }
        else                   { $apAging['over90']['amt']  += $amt; $apAging['over90']['cnt']++; }
    }
}

// Live CEO Cash Flow (Cash Inflows from Collection vs Cash Outflows from Payables)
$cashInflows = (float)$pdo->query("SELECT COALESCE(SUM(amount_paid), 0) FROM ops_billing_ledger")->fetchColumn();
$netCashFlow = $cashInflows - $paidTotal;
$unremittedClientFunds = array_sum(array_map(fn($g) => $g['pending'], $govByClient));

// 7, 15, 30-day Recurring Cash Requirements Forecast
$req7 = 0.0; $req15 = 0.0; $req30 = 0.0; $monthlyRecTotal = 0.0;
foreach ($recurrings as $rc) {
    $a = (float)$rc['amount'];
    $monthlyRecTotal += $a;
    $dTs = !empty($rc['next_due_date']) ? strtotime((string)$rc['next_due_date']) : $todayTs;
    $diff = (int)floor(($dTs - $todayTs) / 86400);
    if ($diff <= 7)  $req7  += $a;
    if ($diff <= 15) $req15 += $a;
    if ($diff <= 30) $req30 += $a;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>KMC Accounts Payable &amp; Disbursement Management</title>
<style>
  :root {
    --navy:#0f172a; --navy2:#1e293b; --accent:#4f46e5; --accent2:#4338ca;
    --teal:#0d9488; --green:#15803d; --amber:#d97706; --red:#dc2626;
    --bg:#f1f5f9; --card:#ffffff; --border:#e2e8f0; --text:#0f172a; --muted:#64748b;
  }
  * { box-sizing:border-box; }
  body { margin:0; font-family:system-ui,-apple-system,'Segoe UI',Roboto,sans-serif; background:var(--bg); color:var(--text); }
  .layout { display:flex; min-height:100vh; }
  .sidebar { width:260px; background:var(--navy); color:#e2e8f0; display:flex; flex-direction:column; flex-shrink:0; }
  .sb-brand { padding:20px 18px 16px; border-bottom:1px solid rgba(255,255,255,.08); }
  .sb-brand h1 { margin:0; font-size:15.5px; font-weight:800; color:#fff; }
  .sb-brand .sub { font-size:11px; color:#a5b4fc; margin-top:3px; font-weight:600; }
  .sb-sec { padding:14px 16px 6px; font-size:10px; font-weight:800; letter-spacing:.8px; color:#64748b; text-transform:uppercase; }
  .nav-btn { display:flex; align-items:center; justify-content:space-between; width:100%; border:0; background:transparent; color:#cbd5e1; padding:9.5px 16px; font-size:13px; font-weight:600; cursor:pointer; text-align:left; text-decoration:none; border-left:3px solid transparent; transition:.15s; }
  .nav-btn:hover { background:rgba(255,255,255,.06); color:#fff; }
  .nav-btn.active { background:rgba(79,70,229,.22); color:#fff; border-left-color:#818cf8; }
  .nav-badge { background:rgba(255,255,255,.14); color:#fff; font-size:11px; font-weight:700; padding:1px 7px; border-radius:999px; }
  .nav-badge.warn { background:#f59e0b; color:#0f172a; }
  .sb-foot { margin-top:auto; padding:14px 16px; border-top:1px solid rgba(255,255,255,.08); font-size:12px; }
  .sb-foot .u-name { font-weight:700; color:#fff; }
  .sb-foot .u-role { font-size:11px; color:#a5b4fc; margin-top:2px; }

  .main { flex:1; display:flex; flex-direction:column; min-width:0; }
  .topbar { background:#fff; border-bottom:1px solid var(--border); padding:14px 24px; display:flex; align-items:center; justify-content:space-between; gap:12px; flex-wrap:wrap; }
  .topbar h2 { margin:0; font-size:18px; font-weight:800; }
  .topbar .tb-sub { font-size:12px; color:var(--muted); margin-top:2px; }
  .control-pill { display:inline-flex; align-items:center; gap:6px; background:#eef2ff; border:1px solid #c7d2fe; color:#3730a3; padding:5px 11px; border-radius:999px; font-size:11.5px; font-weight:700; }
  .content { padding:22px 24px 40px; max-width:1460px; width:100%; }

  .view-pane { display:none; }
  .view-pane.active { display:block; }
  .kpi-grid { display:grid; grid-template-columns:repeat(auto-fit,minmax(210px,1fr)); gap:14px; margin-bottom:20px; }
  .kpi { background:var(--card); border:1px solid var(--border); border-radius:12px; padding:16px 18px; border-top:3px solid var(--accent); }
  .kpi.teal { border-top-color:var(--teal); } .kpi.green { border-top-color:var(--green); }
  .kpi.amber { border-top-color:var(--amber); } .kpi.red { border-top-color:var(--red); }
  .kpi .k-lbl { font-size:11px; font-weight:700; color:var(--muted); text-transform:uppercase; letter-spacing:.4px; }
  .kpi .k-val { font-size:23px; font-weight:800; margin-top:6px; }
  .kpi .k-sub { font-size:11.5px; color:var(--muted); margin-top:4px; }

  .card { background:var(--card); border:1px solid var(--border); border-radius:12px; padding:18px; margin-bottom:18px; }
  .card-hd { display:flex; align-items:center; justify-content:space-between; gap:12px; flex-wrap:wrap; margin-bottom:14px; }
  .card-hd h3 { margin:0; font-size:15px; font-weight:800; }
  .grid-2 { display:grid; grid-template-columns:repeat(auto-fit,minmax(360px,1fr)); gap:16px; }

  .toolbar { display:flex; gap:8px; flex-wrap:wrap; align-items:center; margin-bottom:14px; }
  .inp, .sel { padding:8px 11px; border:1.5px solid #cbd5e1; border-radius:8px; font-size:12.5px; background:#fff; color:#0f172a; }
  .btn { display:inline-flex; align-items:center; gap:6px; padding:8px 13px; border:0; border-radius:8px; font-size:12.5px; font-weight:700; cursor:pointer; text-decoration:none; }
  .btn-primary { background:var(--accent); color:#fff; } .btn-primary:hover { background:var(--accent2); }
  .btn-teal { background:var(--teal); color:#fff; }
  .btn-green { background:var(--green); color:#fff; }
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
  .p-pay { background:#dbeafe; color:#1e40af; }
  .p-warn { background:#fef3c7; color:#92400e; }
  .p-reim { background:#e0e7ff; color:#3730a3; }
  .p-red { background:#fee2e2; color:#991b1b; }
  .p-muted { background:#f1f5f9; color:#475569; }

  .modal-bg { position:fixed; inset:0; background:rgba(15,23,42,.55); display:none; align-items:center; justify-content:center; z-index:999; padding:16px; }
  .modal-bg.open { display:flex; }
  .modal { background:#fff; border-radius:14px; width:100%; max-width:640px; max-height:92vh; overflow-y:auto; box-shadow:0 24px 60px rgba(15,23,42,.25); }
  .modal-hd { padding:16px 20px; border-bottom:1px solid var(--border); display:flex; justify-content:space-between; align-items:center; }
  .modal-hd h3 { margin:0; font-size:16px; font-weight:800; }
  .modal-bd { padding:18px 20px; }
  .modal-ft { padding:14px 20px; border-top:1px solid var(--border); display:flex; justify-content:flex-end; gap:8px; background:#f8fafc; }
  .fg { margin-bottom:12px; }
  .fg label { display:block; font-size:11.5px; font-weight:700; color:#334155; margin-bottom:4px; }
  .fg input, .fg select, .fg textarea { width:100%; padding:8px 10px; border:1.5px solid #cbd5e1; border-radius:8px; font-size:13px; }
  .fg-row { display:grid; grid-template-columns:1fr 1fr; gap:10px; }
  .toast { position:fixed; right:20px; bottom:20px; background:#0f172a; color:#fff; padding:12px 16px; border-radius:10px; font-size:13px; font-weight:600; box-shadow:0 12px 30px rgba(0,0,0,.25); z-index:1200; display:none; max-width:460px; }
  .toast.ok { background:#4338ca; } .toast.err { background:#991b1b; }
</style>
</head>
<body>
<div class="layout">
  <aside class="sidebar">
    <div class="sb-brand">
      <h1>KMC Payables &amp; Disbursement</h1>
      <div class="sub">Cash Outflow, Contributions &amp; Advances</div>
    </div>

    <div class="sb-sec">Disbursement Control</div>
    <button type="button" class="nav-btn active" data-view="view-dashboard" data-title="Payables &amp; Cash Flow Dashboard" data-sub="CEO Cash Flow Overview, Paid Disbursements, Pending Obligations &amp; Reimbursements">
      <span>📊 Dashboard &amp; Cash Flow</span>
    </button>
    <button type="button" class="nav-btn" data-view="view-register" data-title="Disbursement Requests &amp; Register" data-sub="Operating Expenses, Client Contributions &amp; Client Advances">
      <span>📋 Disbursement Register</span>
      <span class="nav-badge"><?= count($disbursements) ?></span>
    </button>
    <button type="button" class="nav-btn" data-view="view-approvals" data-title="Approval Monitoring" data-sub="Admin / Owner Review Queue &amp; Exception Overrides">
      <span>🛡️ Approval Monitoring</span>
      <?php if ($pendingApprovalCnt > 0): ?><span class="nav-badge warn"><?= $pendingApprovalCnt ?></span><?php endif; ?>
    </button>
    <button type="button" class="nav-btn" data-view="view-payment" data-title="Process Payment" data-sub="Release Authorized Disbursements &amp; Upload Proof of Payment">
      <span>💳 Process Payment</span>
      <?php if ($forPaymentCnt > 0): ?><span class="nav-badge warn"><?= $forPaymentCnt ?></span><?php endif; ?>
    </button>
    <button type="button" class="nav-btn" data-view="view-recurring" data-title="Recurring Internal Expenses" data-sub="Scheduled Rent, Payroll, Loans, Utilities &amp; 7/15/30-Day Cash Requirements">
      <span>🔁 Recurring Expenses</span>
      <span class="nav-badge"><?= count($recurrings) ?></span>
    </button>
    <button type="button" class="nav-btn" data-view="view-contributions" data-title="Client Government Contributions" data-sub="SSS, PhilHealth &amp; Pag-IBIG Remittance Control vs Confirmed Client Funds">
      <span>🏛️ Gov Contributions</span>
    </button>
    <button type="button" class="nav-btn" data-view="view-reimbursements" data-title="Client Advances &amp; Reimbursement Tracker" data-sub="Paid Out-of-Pocket Advances Synced to Billing, Collection &amp; Client Portfolio">
      <span>🧾 Reimbursement Tracker</span>
      <?php if ($reimCount > 0): ?><span class="nav-badge"><?= $reimCount ?></span><?php endif; ?>
    </button>
    <button type="button" class="nav-btn" data-view="view-aging" data-title="AP Aging &amp; Reports" data-sub="Open Payables Aging Buckets &amp; Daily / Weekly / Monthly CSV Exports">
      <span>📈 AP Aging &amp; Reports</span>
    </button>

    <?php
      $apEff = function_exists('kmc_ac_load_store') && function_exists('kmc_ac_effective_apps')
          ? kmc_ac_effective_apps($me, kmc_ac_load_store($pdo))
          : ['operations' => true, 'crm' => $isAdm, 'billing' => $isAdm, 'collection' => $isAdm, 'hris' => true, 'payroll' => $isAdm];
    ?>
    <div class="sb-sec">Connected Systems</div>
    <a class="nav-btn" href="../Human%20Resources%20Information%20System/portal_select.php" style="color:#34d399;"><span>⇄ Switch Portal</span></a>
    <?php if ($isAdm || !empty($apEff['billing'])): ?>
      <a class="nav-btn" href="../KMC_Billing/index.php"><span>🧾 Billing Portal</span></a>
    <?php endif; ?>
    <?php if ($isAdm || !empty($apEff['collection'])): ?>
      <a class="nav-btn" href="../KMC_Collection/index.php"><span>💰 Collection Portal</span></a>
    <?php endif; ?>
    <?php if ($isAdm || !empty($apEff['operations'])): ?>
      <a class="nav-btn" href="../KMC_Operations/index.php"><span>🏢 KMC Operations</span></a>
    <?php endif; ?>
    <?php if ($isAdm || !empty($apEff['crm'])): ?>
      <a class="nav-btn" href="../CRM_and_Proposal_Pipeline/index.php"><span>📣 Marketing Portal</span></a>
    <?php endif; ?>
    <?php if ($isAdm || !empty($apEff['payroll'])): ?>
      <a class="nav-btn" href="../KMC_Payroll/index.php"><span>💳 Payroll System</span></a>
    <?php endif; ?>
    <?php if ($isAdm || !empty($apEff['hris'])): ?>
      <a class="nav-btn" href="../Human%20Resources%20Information%20System/index.php"><span>👥 HRIS System</span></a>
    <?php endif; ?>

    <div class="sb-foot">
      <div class="u-name"><?= ops_e($me['full_name']) ?></div>
      <div class="u-role"><?= ops_e($isAdm ? 'AP Administrator / Approver' : 'Disbursement Officer') ?></div>
      <a href="logout.php" title="Sign out" style="display:flex;align-items:center;justify-content:center;gap:8px;margin-top:10px;padding:9px 12px;border-radius:8px;background:rgba(239,68,68,.14);border:1px solid rgba(239,68,68,.3);color:#fca5a5;font-size:12.5px;font-weight:700;text-decoration:none;transition:background .15s ease;" onmouseover="this.style.background='rgba(239,68,68,.24)';this.style.color='#fff'" onmouseout="this.style.background='rgba(239,68,68,.14)';this.style.color='#fca5a5'">
        <svg style="width:16px;height:16px;fill:currentColor;" viewBox="0 0 24 24"><path d="M10.09 15.59L11.5 17l5-5-5-5-1.41 1.41L12.67 11H3v2h9.67l-2.58 2.59zM19 3H5c-1.11 0-2 .9-2 2v4h2V5h14v14H5v-4H3v4c0 1.1.89 2 2 2h14c1.1 0 2-.9 2-2V5c0-1.1-.9-2-2-2z"/></svg>
        <span>Sign Out</span>
      </a>
    </div>
  </aside>

  <main class="main">
    <header class="topbar">
      <div>
        <h2 id="pageTitle">Payables &amp; Cash Flow Dashboard</h2>
        <div class="tb-sub" id="pageSub">CEO Cash Flow Overview, Paid Disbursements, Pending Obligations &amp; Reimbursements</div>
      </div>
      <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
        <span class="control-pill">🔒 Admin Approval · Segregation of Duties Active</span>
        <button type="button" class="btn btn-primary" onclick="openModal('newDisbModal')">+ New Disbursement Request</button>
      </div>
    </header>

    <div class="content">
      <?php
        if (is_file(__DIR__ . '/../shared/pending_client_approvals_banner.php')) {
            require_once __DIR__ . '/../shared/pending_client_approvals_banner.php';
            kmc_render_pending_client_approvals_banner($pdo, $isAdm, 'KMC Payables');
        }
      ?>

      <!-- VIEW 1: DASHBOARD & CEO CASH FLOW -->
      <section class="view-pane active" id="view-dashboard">
        <div class="kpi-grid">
          <div class="kpi green">
            <div class="k-lbl">Paid Disbursements</div>
            <div class="k-val">₱<?= number_format($paidTotal, 2) ?></div>
            <div class="k-sub">Op: ₱<?= number_format($paidOperating, 0) ?> · Gov: ₱<?= number_format($paidContrib, 0) ?> · Adv: ₱<?= number_format($paidAdvances, 0) ?></div>
          </div>
          <div class="kpi">
            <div class="k-lbl">Pending Payment (Approved)</div>
            <div class="k-val">₱<?= number_format($pendingPaymentAmt, 2) ?></div>
            <div class="k-sub"><?= $forPaymentCnt ?> approved voucher(s) ready for release</div>
          </div>
          <div class="kpi teal">
            <div class="k-lbl">Outstanding Reimbursements</div>
            <div class="k-val">₱<?= number_format($outstandingReimAmt, 2) ?></div>
            <div class="k-sub">Paid client advances awaiting collection</div>
          </div>
          <div class="kpi amber">
            <div class="k-lbl">Pending Admin Approval</div>
            <div class="k-val">₱<?= number_format($pendingApprovalAmt, 2) ?></div>
            <div class="k-sub"><?= $pendingApprovalCnt ?> request(s) awaiting review</div>
          </div>
        </div>

        <div class="grid-2">
          <div class="card">
            <div class="card-hd">
              <h3>🏛️ CEO Live Cash Flow Overview (AR Inflows vs AP Outflows)</h3>
              <span class="pill p-reim">Live Synced</span>
            </div>
            <table>
              <tbody>
                <tr><td><b>Cash Inflows (Confirmed Collections)</b></td><td class="num" style="color:var(--green);">₱<?= number_format($cashInflows, 2) ?></td></tr>
                <tr><td><b>Cash Outflows (Paid Disbursements)</b></td><td class="num" style="color:var(--red);">(₱<?= number_format($paidTotal, 2) ?>)</td></tr>
                <tr><td><b>Net Cash Flow</b> <span style="font-size:11px;color:var(--muted);">(Cash basis ≠ Net Income)</span></td><td class="num" style="font-size:15px;color:<?= $netCashFlow >= 0 ? 'var(--green)' : 'var(--red)' ?>;">₱<?= number_format($netCashFlow, 2) ?></td></tr>
                <tr><td>Client Funds Held for Remittance (Unremitted SSS/PHIC/HDMF)</td><td class="num" style="color:var(--amber);">₱<?= number_format($unremittedClientFunds, 2) ?></td></tr>
                <tr><td>Bank Loan Principal Paid (Separated from Operating Expenses)</td><td class="num">₱<?= number_format($loanPrincipalPaid, 2) ?></td></tr>
              </tbody>
            </table>
          </div>

          <div class="card">
            <div class="card-hd">
              <h3>📅 Recurring Cash Requirements Forecast</h3>
              <button type="button" class="btn btn-ghost btn-sm" onclick="switchView('view-recurring')">Manage Schedule →</button>
            </div>
            <div class="kpi-grid" style="margin-bottom:0;">
              <div class="kpi amber" style="padding:12px;">
                <div class="k-lbl">Next 7 Days</div>
                <div class="k-val" style="font-size:19px;">₱<?= number_format($req7, 2) ?></div>
              </div>
              <div class="kpi" style="padding:12px;">
                <div class="k-lbl">Next 15 Days</div>
                <div class="k-val" style="font-size:19px;">₱<?= number_format($req15, 2) ?></div>
              </div>
              <div class="kpi teal" style="padding:12px;">
                <div class="k-lbl">Next 30 Days</div>
                <div class="k-val" style="font-size:19px;">₱<?= number_format($req30, 2) ?></div>
              </div>
            </div>
          </div>
        </div>
      </section>

      <!-- VIEW 2: DISBURSEMENT REGISTER -->
      <section class="view-pane" id="view-register">
        <div class="card">
          <div class="card-hd">
            <h3>📋 Master Disbursement Register</h3>
            <div style="display:flex;gap:8px;flex-wrap:wrap;">
              <button type="button" class="btn btn-primary btn-sm" onclick="openModal('newDisbModal')">+ New Request</button>
              <a class="btn btn-ghost btn-sm" href="payables_api.php?action=export_ap_csv&range=all">⬇ Export CSV</a>
            </div>
          </div>
          <div class="toolbar">
            <input type="text" class="inp" id="apSearch" placeholder="Search voucher, payee, client, particulars..." oninput="filterApTable()" style="min-width:250px;">
            <select class="sel" id="apCatFilter" onchange="filterApTable()">
              <option value="">All 3 Classifications</option>
              <option value="KMC Operating Expenses">KMC Operating Expenses</option>
              <option value="Client Government Contributions">Client Government Contributions</option>
              <option value="Client Advances / Reimbursable">Client Advances / Reimbursable</option>
            </select>
            <select class="sel" id="apStFilter" onchange="filterApTable()">
              <option value="">All Statuses</option>
              <option value="For Approval">For Approval</option>
              <option value="For Payment">For Payment</option>
              <option value="Paid">Paid</option>
              <option value="For Reimbursement">For Reimbursement</option>
              <option value="Rejected">Rejected</option>
            </select>
          </div>
          <div class="tbl-wrap">
            <table id="apTable">
              <thead>
                <tr><th>Voucher No</th><th>Classification &amp; Category</th><th>Payee &amp; Particulars</th><th>Client</th><th class="num">Amount</th><th>Due Date</th><th>Status</th><th>Docs</th></tr>
              </thead>
              <tbody>
                <?php if (empty($disbursements)): ?>
                  <tr><td colspan="8" style="text-align:center;color:var(--muted);padding:26px;">No disbursement requests yet. Click <b>+ New Disbursement Request</b> to add your first obligation or client advance.</td></tr>
                <?php else: foreach ($disbursements as $d):
                  $st = (string)$d['status'];
                  $pCls = $st === 'Paid' ? 'p-paid' : ($st === 'For Payment' ? 'p-pay' : ($st === 'For Reimbursement' ? 'p-reim' : ($st === 'Rejected' ? 'p-red' : 'p-warn')));
                ?>
                  <tr data-search="<?= ops_e(strtolower($d['voucher_no'].' '.$d['payee'].' '.$d['particulars'].' '.($d['client_name']??''))) ?>"
                      data-cat="<?= ops_e($d['category']) ?>" data-st="<?= ops_e($st) ?>">
                    <td><b><?= ops_e($d['voucher_no']) ?></b><div style="font-size:10.5px;color:var(--muted);"><?= ops_e($d['requested_by_name']) ?></div></td>
                    <td>
                      <div style="font-weight:700;"><?= ops_e($d['classification']) ?></div>
                      <div style="font-size:11px;color:var(--muted);"><?= ops_e($d['category']) ?></div>
                    </td>
                    <td>
                      <b><?= ops_e($d['payee']) ?></b>
                      <div style="font-size:11.5px;color:#475569;"><?= ops_e($d['particulars']) ?></div>
                    </td>
                    <td><?= $d['client_name'] ? ('<b>'.ops_e($d['client_name']).'</b>') : '<span style="color:var(--muted);">Internal KMC</span>' ?></td>
                    <td class="num">₱<?= number_format((float)$d['amount'], 2) ?></td>
                    <td><?= ops_e($d['due_date'] ?: '—') ?></td>
                    <td>
                      <span class="pill <?= $pCls ?>"><?= ops_e($st) ?></span>
                      <?php if (!empty($d['reimbursement_status']) && $d['reimbursement_status'] !== 'N/A'): ?>
                        <div style="font-size:10.5px;color:#4338ca;margin-top:2px;"><?= ops_e($d['reimbursement_status']) ?></div>
                      <?php endif; ?>
                    </td>
                    <td style="white-space:nowrap;">
                      <?php if (!empty($d['supporting_doc_path'])): ?><a class="btn btn-ghost btn-sm" target="_blank" href="<?= ops_e($d['supporting_doc_path']) ?>">📎 Doc</a><?php endif; ?>
                      <?php if (!empty($d['proof_payment_path'])): ?><a class="btn btn-teal btn-sm" target="_blank" href="<?= ops_e($d['proof_payment_path']) ?>">🧾 Proof</a><?php endif; ?>
                    </td>
                  </tr>
                <?php endforeach; endif; ?>
              </tbody>
            </table>
          </div>
        </div>
      </section>

      <!-- VIEW 3: APPROVAL MONITORING (ADMIN ONLY) -->
      <section class="view-pane" id="view-approvals">
        <div class="card">
          <div class="card-hd">
            <h3>🛡️ Admin Approval Monitoring Queue</h3>
            <span class="pill <?= $pendingApprovalCnt > 0 ? 'p-warn' : 'p-paid' ?>"><?= $pendingApprovalCnt ?> Pending Approval</span>
          </div>
          <div class="tbl-wrap">
            <table>
              <thead><tr><th>Voucher</th><th>Category &amp; Payee</th><th>Client / Particulars</th><th class="num">Amount</th><th>Due Date</th><th>Funding Check</th><th>Decision</th></tr></thead>
              <tbody>
                <?php $appRows = array_filter($disbursements, fn($x) => (string)$x['status'] === 'For Approval'); ?>
                <?php if (empty($appRows)): ?>
                  <tr><td colspan="7" style="text-align:center;color:var(--muted);padding:24px;">All disbursement requests have been reviewed.</td></tr>
                <?php else: foreach ($appRows as $d): ?>
                  <tr>
                    <td><b><?= ops_e($d['voucher_no']) ?></b><div style="font-size:10.5px;color:var(--muted);">By <?= ops_e($d['requested_by_name']) ?></div></td>
                    <td><b><?= ops_e($d['payee']) ?></b><div style="font-size:11px;color:var(--muted);"><?= ops_e($d['category']) ?> · <?= ops_e($d['classification']) ?></div></td>
                    <td><?= $d['client_name'] ? '<b>'.ops_e($d['client_name']).'</b> — ' : '' ?><?= ops_e($d['particulars']) ?></td>
                    <td class="num">₱<?= number_format((float)$d['amount'], 2) ?></td>
                    <td><?= ops_e($d['due_date'] ?: '—') ?></td>
                    <td>
                      <?php if ($d['category'] === 'Client Government Contributions'): ?>
                        <span class="pill <?= !empty($d['client_funds_confirmed']) ? 'p-paid' : 'p-warn' ?>"><?= !empty($d['client_funds_confirmed']) ? '✓ Client Funds Confirmed' : '⚠ Awaiting Client Funds' ?></span>
                      <?php else: ?>
                        <span class="pill p-muted">Standard</span>
                      <?php endif; ?>
                    </td>
                    <td>
                      <?php if ($isAdm): ?>
                        <div style="display:flex;gap:5px;flex-wrap:wrap;">
                          <button type="button" class="btn btn-green btn-sm" onclick="decideAp(<?= (int)$d['id'] ?>, 'Approved', 0)">✓ Approve</button>
                          <?php if ($d['category'] === 'Client Government Contributions' && empty($d['client_funds_confirmed'])): ?>
                            <button type="button" class="btn btn-amber btn-sm" onclick="decideAp(<?= (int)$d['id'] ?>, 'Approved', 1)">⚡ Owner Advance Override</button>
                          <?php endif; ?>
                          <button type="button" class="btn btn-red btn-sm" onclick="decideAp(<?= (int)$d['id'] ?>, 'Rejected', 0)">✕ Reject</button>
                        </div>
                      <?php else: ?>
                        <span style="font-size:11.5px;color:var(--muted);">Awaiting Admin</span>
                      <?php endif; ?>
                    </td>
                  </tr>
                <?php endforeach; endif; ?>
              </tbody>
            </table>
          </div>
        </div>
      </section>

      <!-- VIEW 4: PROCESS PAYMENT -->
      <section class="view-pane" id="view-payment">
        <div class="card">
          <div class="card-hd">
            <h3>💳 Process Payment Release Queue (Admin-Approved Vouchers)</h3>
            <span class="pill p-pay"><?= $forPaymentCnt ?> Ready for Release</span>
          </div>
          <div class="tbl-wrap">
            <table>
              <thead><tr><th>Voucher</th><th>Payee &amp; Particulars</th><th>Category / Client</th><th class="num">Amount</th><th>Approved By</th><th>Control Status</th><th>Action</th></tr></thead>
              <tbody>
                <?php $payRows = array_filter($disbursements, fn($x) => (string)$x['status'] === 'For Payment'); ?>
                <?php if (empty($payRows)): ?>
                  <tr><td colspan="7" style="text-align:center;color:var(--muted);padding:24px;">No approved vouchers pending payment release.</td></tr>
                <?php else: foreach ($payRows as $d): ?>
                  <tr>
                    <td><b><?= ops_e($d['voucher_no']) ?></b></td>
                    <td><b><?= ops_e($d['payee']) ?></b><div style="font-size:11px;color:#475569;"><?= ops_e($d['particulars']) ?></div></td>
                    <td><?= ops_e($d['category']) ?><?= $d['client_name'] ? '<div style="font-size:11px;font-weight:700;">'.ops_e($d['client_name']).'</div>' : '' ?></td>
                    <td class="num">₱<?= number_format((float)$d['amount'], 2) ?></td>
                    <td><?= ops_e($d['approved_by_name'] ?: 'Admin') ?></td>
                    <td>
                      <?php if ($d['category'] === 'Client Government Contributions'): ?>
                        <?php if (!empty($d['client_funds_confirmed'])): ?><span class="pill p-paid">✓ Funded</span>
                        <?php elseif (!empty($d['owner_advance_override'])): ?><span class="pill p-warn">⚡ Owner Override</span>
                        <?php else: ?><span class="pill p-red">🔒 Blocked: Unfunded</span><?php endif; ?>
                      <?php else: ?>
                        <span class="pill p-paid">✓ Cleared</span>
                      <?php endif; ?>
                    </td>
                    <td><button type="button" class="btn btn-teal btn-sm" onclick='openPayModal(<?= json_encode($d, JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>💸 Release Payment</button></td>
                  </tr>
                <?php endforeach; endif; ?>
              </tbody>
            </table>
          </div>
        </div>
      </section>

      <!-- VIEW 5: RECURRING INTERNAL EXPENSES -->
      <section class="view-pane" id="view-recurring">
        <div class="card">
          <div class="card-hd">
            <div>
              <h3>🔁 Recurring Internal Cash Obligations</h3>
              <div style="font-size:12px;color:var(--muted);margin-top:2px;">Total Monthly Scheduled Obligations: <b>₱<?= number_format($monthlyRecTotal, 2) ?></b> (7d: ₱<?= number_format($req7, 2) ?> · 15d: ₱<?= number_format($req15, 2) ?> · 30d: ₱<?= number_format($req30, 2) ?>)</div>
            </div>
            <button type="button" class="btn btn-primary btn-sm" onclick="openModal('recModal')">+ Schedule Recurring Expense</button>
          </div>
          <div class="tbl-wrap">
            <table>
              <thead><tr><th>Obligation</th><th>Classification</th><th>Payee</th><th>Frequency</th><th>Next Due Date</th><th class="num">Amount</th><th>Action</th></tr></thead>
              <tbody>
                <?php if (empty($recurrings)): ?>
                  <tr><td colspan="7" style="text-align:center;color:var(--muted);padding:24px;">No recurring obligations scheduled yet (e.g., Office Rent, Payroll, Bank Loans, Meralco, PLDT, Subscriptions).</td></tr>
                <?php else: foreach ($recurrings as $rc): ?>
                  <tr>
                    <td><b><?= ops_e($rc['title']) ?></b><?= !empty($rc['is_loan_principal']) ? ' <span class="pill p-warn">Loan Principal</span>' : '' ?></td>
                    <td><?= ops_e($rc['classification']) ?></td>
                    <td><?= ops_e($rc['payee']) ?></td>
                    <td><?= ops_e($rc['frequency']) ?> (Day <?= (int)$rc['due_day_of_month'] ?>)</td>
                    <td><b><?= ops_e($rc['next_due_date'] ?: '—') ?></b></td>
                    <td class="num">₱<?= number_format((float)$rc['amount'], 2) ?></td>
                    <td><button type="button" class="btn btn-primary btn-sm" onclick="genFromRecurring(<?= (int)$rc['id'] ?>)">⚡ Generate AP Request</button></td>
                  </tr>
                <?php endforeach; endif; ?>
              </tbody>
            </table>
          </div>
        </div>
      </section>

      <!-- VIEW 6: CLIENT GOVERNMENT CONTRIBUTIONS -->
      <section class="view-pane" id="view-contributions">
        <div class="card">
          <div class="card-hd">
            <h3>🏛️ Client Government Contributions (SSS / PhilHealth / Pag-IBIG)</h3>
            <span class="pill p-warn">Unremitted Client Funds: ₱<?= number_format($unremittedClientFunds, 2) ?></span>
          </div>
          <div class="tbl-wrap">
            <table>
              <thead><tr><th>Client</th><th class="num">Total Scheduled / Billed</th><th class="num">Remitted</th><th class="num">Unremitted / Pending</th><th>Breakdown</th></tr></thead>
              <tbody>
                <?php if (empty($govByClient)): ?>
                  <tr><td colspan="5" style="text-align:center;color:var(--muted);padding:24px;">No client government contributions logged yet.</td></tr>
                <?php else: foreach ($govByClient as $gc): ?>
                  <tr>
                    <td><b><?= ops_e($gc['client_name']) ?></b><div style="font-size:11px;color:var(--muted);"><?= ops_e($gc['client_code']) ?></div></td>
                    <td class="num">₱<?= number_format($gc['billed'], 2) ?></td>
                    <td class="num" style="color:var(--green);">₱<?= number_format($gc['remitted'], 2) ?></td>
                    <td class="num" style="color:<?= $gc['pending'] > 0 ? 'var(--amber)' : 'var(--muted)' ?>;">₱<?= number_format($gc['pending'], 2) ?></td>
                    <td style="font-size:11.5px;">
                      <?php foreach ($gc['rows'] as $gr): ?>
                        <div><b><?= ops_e($gr['classification']) ?></b> (<?= ops_e($gr['contribution_period']) ?>): ₱<?= number_format((float)$gr['amount'], 2) ?> · <span class="pill <?= $gr['status']==='Paid'?'p-paid':'p-warn' ?>"><?= ops_e($gr['status']) ?></span></div>
                      <?php endforeach; ?>
                    </td>
                  </tr>
                <?php endforeach; endif; ?>
              </tbody>
            </table>
          </div>
        </div>
      </section>

      <!-- VIEW 7: CLIENT ADVANCES & REIMBURSEMENT TRACKER -->
      <section class="view-pane" id="view-reimbursements">
        <div class="card">
          <div class="card-hd">
            <div>
              <h3>🧾 Client Advances &amp; Reimbursement Tracker</h3>
              <div style="font-size:12px;color:var(--muted);margin-top:2px;">Paid out-of-pocket client advances -> 1-click Sync to Billing &amp; Collection -> Linked in Client Portfolio 360°.</div>
            </div>
            <span class="pill p-reim">Outstanding Reimbursements: ₱<?= number_format($outstandingReimAmt, 2) ?></span>
          </div>
          <div class="tbl-wrap">
            <table>
              <thead><tr><th>Voucher</th><th>Client</th><th>Advance Particulars</th><th class="num">Amount</th><th>Payment Status</th><th>Reimbursement Sync</th><th>Action</th></tr></thead>
              <tbody>
                <?php if (empty($reimItems)): ?>
                  <tr><td colspan="7" style="text-align:center;color:var(--muted);padding:24px;">No client reimbursable advances recorded yet.</td></tr>
                <?php else: foreach ($reimItems as $ri): ?>
                  <tr>
                    <td><b><?= ops_e($ri['voucher_no']) ?></b></td>
                    <td><b><?= ops_e($ri['client_name'] ?: '—') ?></b></td>
                    <td><b><?= ops_e($ri['classification']) ?></b><div style="font-size:11.5px;color:#475569;"><?= ops_e($ri['particulars']) ?></div></td>
                    <td class="num">₱<?= number_format((float)$ri['amount'], 2) ?></td>
                    <td><span class="pill <?= in_array($ri['status'], ['Paid','For Reimbursement'], true) ? 'p-paid' : 'p-warn' ?>"><?= ops_e($ri['status']) ?></span></td>
                    <td>
                      <span class="pill <?= !empty($ri['reimbursed_billing_advance_id']) ? 'p-reim' : 'p-muted' ?>"><?= ops_e($ri['reimbursement_status']) ?></span>
                      <?php if (!empty($ri['soa_no'])): ?><div style="font-size:10.5px;color:var(--muted);">SOA: <?= ops_e($ri['soa_no']) ?></div><?php endif; ?>
                    </td>
                    <td>
                      <?php if (in_array($ri['status'], ['Paid','For Reimbursement'], true) && empty($ri['reimbursed_billing_advance_id'])): ?>
                        <button type="button" class="btn btn-primary btn-sm" onclick="syncToBilling(<?= (int)$ri['id'] ?>)">🔗 Send to Billing &amp; Collection</button>
                      <?php elseif (!empty($ri['reimbursed_billing_advance_id'])): ?>
                        <span style="font-size:11.5px;color:var(--green);font-weight:700;">✓ Synced to SOA</span>
                      <?php else: ?>
                        <span style="font-size:11.5px;color:var(--muted);">Pay first</span>
                      <?php endif; ?>
                    </td>
                  </tr>
                <?php endforeach; endif; ?>
              </tbody>
            </table>
          </div>
        </div>
      </section>

      <!-- VIEW 8: AP AGING & REPORTS -->
      <section class="view-pane" id="view-aging">
        <div class="card">
          <div class="card-hd">
            <h3>📈 Accounts Payable Aging &amp; Cash Outflow Reports</h3>
            <div style="display:flex;gap:8px;flex-wrap:wrap;">
              <a class="btn btn-ghost btn-sm" href="payables_api.php?action=export_ap_csv&range=daily">⬇ Daily CSV</a>
              <a class="btn btn-ghost btn-sm" href="payables_api.php?action=export_ap_csv&range=weekly">⬇ Weekly CSV</a>
              <a class="btn btn-ghost btn-sm" href="payables_api.php?action=export_ap_csv&range=monthly">⬇ Monthly CSV</a>
              <a class="btn btn-primary btn-sm" href="payables_api.php?action=export_ap_csv&range=all">⬇ Full Register CSV</a>
            </div>
          </div>
          <table>
            <thead><tr><th>Aging Bucket</th><th class="num">Open Vouchers</th><th class="num">Total Amount Due</th></tr></thead>
            <tbody>
              <?php foreach ($apAging as $ag): ?>
                <tr><td><b><?= ops_e($ag['label']) ?></b></td><td class="num"><?= (int)$ag['cnt'] ?></td><td class="num">₱<?= number_format((float)$ag['amt'], 2) ?></td></tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </section>
    </div>
  </main>
</div>

<!-- MODAL: NEW DISBURSEMENT REQUEST -->
<div class="modal-bg" id="newDisbModal">
  <div class="modal">
    <div class="modal-hd"><h3>+ New Disbursement / Payable Request</h3><button type="button" class="btn btn-ghost btn-sm" onclick="closeModal('newDisbModal')">✕</button></div>
    <form onsubmit="submitApForm(event, 'create_disbursement', 'newDisbModal')" enctype="multipart/form-data">
      <div class="modal-bd">
        <div class="fg-row">
          <div class="fg">
            <label>Major Classification *</label>
            <select name="category" id="reqCat" onchange="onApCatChange()" required>
              <option value="KMC Operating Expenses">KMC Operating Expenses</option>
              <option value="Client Government Contributions">Client Government Contributions (SSS/PHIC/HDMF)</option>
              <option value="Client Advances / Reimbursable">Client Advances / Reimbursable</option>
            </select>
          </div>
          <div class="fg">
            <label>Expense Type / Agency *</label>
            <select name="classification" id="reqClass" required>
              <option value="Office Rent">Office Rent</option>
              <option value="Payroll / Employee Salaries">Payroll / Employee Salaries</option>
              <option value="Utilities (Meralco / PLDT / Maynilad)">Utilities (Meralco / PLDT / Maynilad)</option>
              <option value="Bank Loan Payment">Bank Loan Payment</option>
              <option value="Outsourced Services">Outsourced Services</option>
              <option value="Software &amp; Subscriptions">Software &amp; Subscriptions</option>
              <option value="Repairs &amp; Maintenance">Repairs &amp; Maintenance</option>
              <option value="SSS Contribution">SSS Contribution</option>
              <option value="PhilHealth Contribution">PhilHealth Contribution</option>
              <option value="Pag-IBIG Contribution">Pag-IBIG Contribution</option>
              <option value="SEC Filing Fee">SEC Filing Fee</option>
              <option value="BIR Tax / Documentary Stamp Tax">BIR Tax / Documentary Stamp Tax</option>
              <option value="LGU / Mayor's Permit Fee">LGU / Mayor's Permit Fee</option>
              <option value="Notarial / Legal Fee">Notarial / Legal Fee</option>
              <option value="Transportation / Messenger">Transportation / Messenger</option>
              <option value="Other Operating Expense">Other Operating Expense</option>
            </select>
          </div>
        </div>
        <div class="fg-row" id="reqClientRow" style="display:none;">
          <div class="fg">
            <label>Linked Client (Client Portfolio) *</label>
            <select name="client_id" id="reqClientId">
              <option value="">-- Select Client --</option>
              <?php foreach ($clients as $cl): ?>
                <option value="<?= (int)$cl['id'] ?>"><?= ops_e($cl['name']) ?> (<?= ops_e($cl['client_code']) ?>)</option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="fg">
            <label>Linked Engagement / Project (Optional)</label>
            <select name="engagement_id">
              <option value="">-- Optional Project Link --</option>
              <?php foreach ($engagements as $eg): ?>
                <option value="<?= (int)$eg['id'] ?>"><?= ops_e($eg['client_name']) ?> · <?= ops_e($eg['ref_no']) ?> (<?= ops_e($eg['title']) ?>)</option>
              <?php endforeach; ?>
            </select>
          </div>
        </div>
        <div class="fg-row">
          <div class="fg"><label>Payee / Supplier / Agency *</label><input type="text" name="payee" required placeholder="e.g. Meralco / SEC / SSS / Landlord"></div>
          <div class="fg"><label>Period Covered</label><input type="text" name="contribution_period" value="<?= ops_e(date('F Y')) ?>"></div>
        </div>
        <div class="fg"><label>Particulars / Purpose *</label><textarea name="particulars" rows="2" required placeholder="Exact description, invoice no., or purpose of payment..."></textarea></div>
        <div class="fg-row">
          <div class="fg"><label>Amount (PHP) *</label><input type="number" step="0.01" min="0.01" name="amount" required></div>
          <div class="fg"><label>Due Date *</label><input type="date" name="due_date" value="<?= date('Y-m-d', strtotime('+3 days')) ?>" required></div>
        </div>
        <div class="fg-row">
          <div class="fg">
            <label>Payment Method *</label>
            <select name="payment_method">
              <option value="Bank Transfer">Bank Transfer</option>
              <option value="Cash">Cash</option>
              <option value="Check">Check</option>
              <option value="GCash">GCash</option>
              <option value="Online Payment">Online Payment</option>
            </select>
          </div>
          <div class="fg"><label>Supporting Document (Invoice / Assessment)</label><input type="file" name="supporting_doc" accept=".pdf,.png,.jpg,.jpeg,.webp,.xlsx,.csv"></div>
        </div>
      </div>
      <div class="modal-ft">
        <button type="button" class="btn btn-ghost" onclick="closeModal('newDisbModal')">Cancel</button>
        <button type="submit" class="btn btn-primary">Submit for Admin Approval</button>
      </div>
    </form>
  </div>
</div>

<!-- MODAL: PROCESS PAYMENT -->
<div class="modal-bg" id="payModal">
  <div class="modal">
    <div class="modal-hd"><h3>💸 Release Authorized Payment</h3><button type="button" class="btn btn-ghost btn-sm" onclick="closeModal('payModal')">✕</button></div>
    <form onsubmit="submitApForm(event, 'process_payment', 'payModal')" enctype="multipart/form-data">
      <div class="modal-bd">
        <input type="hidden" name="id" id="payApId">
        <div class="fg"><label>Voucher / Payee / Amount</label><input type="text" id="payApLabel" readonly style="background:#f8fafc;"></div>
        <div class="fg-row">
          <div class="fg">
            <label>Payment Method *</label>
            <select name="payment_method" id="payApMethod">
              <option value="Bank Transfer">Bank Transfer</option>
              <option value="Cash">Cash</option>
              <option value="Check">Check</option>
              <option value="GCash">GCash</option>
              <option value="Online Payment">Online Payment</option>
            </select>
          </div>
          <div class="fg"><label>Bank / Check / Reference No. *</label><input type="text" name="payment_reference" required placeholder="e.g. BDO-REF-88412"></div>
        </div>
        <div class="fg"><label>Upload Proof of Payment (Receipt / Transfer Slip)</label><input type="file" name="proof_payment" accept=".pdf,.png,.jpg,.jpeg,.webp"></div>
      </div>
      <div class="modal-ft">
        <button type="button" class="btn btn-ghost" onclick="closeModal('payModal')">Cancel</button>
        <button type="submit" class="btn btn-teal">Confirm Payment Release</button>
      </div>
    </form>
  </div>
</div>

<!-- MODAL: SCHEDULE RECURRING OBLIGATION -->
<div class="modal-bg" id="recModal">
  <div class="modal">
    <div class="modal-hd"><h3>🔁 Schedule Recurring Internal Expense</h3><button type="button" class="btn btn-ghost btn-sm" onclick="closeModal('recModal')">✕</button></div>
    <form onsubmit="submitApForm(event, 'save_recurring_obligation', 'recModal')">
      <div class="modal-bd">
        <div class="fg-row">
          <div class="fg"><label>Obligation Title *</label><input type="text" name="title" required placeholder="e.g. Office Rent / Meralco / Payroll"></div>
          <div class="fg"><label>Classification *</label><input type="text" name="classification" required value="Utilities" placeholder="Rent, Payroll, Utilities, Subscriptions, Bank Loan"></div>
        </div>
        <div class="fg-row">
          <div class="fg"><label>Payee *</label><input type="text" name="payee" required></div>
          <div class="fg"><label>Scheduled Amount (PHP) *</label><input type="number" step="0.01" min="0.01" name="amount" required></div>
        </div>
        <div class="fg-row">
          <div class="fg">
            <label>Frequency</label>
            <select name="frequency"><option value="Monthly">Monthly</option><option value="Quarterly">Quarterly</option><option value="Semi-Annual">Semi-Annual</option><option value="Annual">Annual</option></select>
          </div>
          <div class="fg"><label>Next Due Date *</label><input type="date" name="next_due_date" value="<?= date('Y-m-d', strtotime('+7 days')) ?>" required></div>
        </div>
        <div class="fg">
          <label style="display:flex;align-items:center;gap:8px;cursor:pointer;"><input type="checkbox" name="is_loan_principal" value="1" style="width:auto;"> Separate as Bank Loan Principal (not Operating Expense)</label>
        </div>
      </div>
      <div class="modal-ft">
        <button type="button" class="btn btn-ghost" onclick="closeModal('recModal')">Cancel</button>
        <button type="submit" class="btn btn-primary">Save Schedule</button>
      </div>
    </form>
  </div>
</div>

<div class="toast" id="toast"></div>
<script>
const CSRF = <?= json_encode($csrf) ?>;
function showToast(msg, err=false){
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
  const isErr = !!err;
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
function openModal(id){ document.getElementById(id).classList.add('open'); }
function closeModal(id){ document.getElementById(id).classList.remove('open'); }
function switchView(viewId){
  document.querySelectorAll('.view-pane').forEach(p=>p.classList.remove('active'));
  document.getElementById(viewId)?.classList.add('active');
  document.querySelectorAll('.nav-btn[data-view]').forEach(b=>{
    const on = b.dataset.view === viewId;
    b.classList.toggle('active', on);
    if (on) {
      document.getElementById('pageTitle').textContent = b.dataset.title || '';
      document.getElementById('pageSub').textContent = b.dataset.sub || '';
    }
  });
}
document.querySelectorAll('.nav-btn[data-view]').forEach(b=>b.addEventListener('click',()=>switchView(b.dataset.view)));

function onApCatChange(){
  const cat = document.getElementById('reqCat').value;
  const isClient = (cat !== 'KMC Operating Expenses');
  document.getElementById('reqClientRow').style.display = isClient ? 'grid' : 'none';
  document.getElementById('reqClientId').required = isClient;
}
function filterApTable(){
  const q = (document.getElementById('apSearch').value||'').toLowerCase();
  const c = document.getElementById('apCatFilter').value;
  const s = document.getElementById('apStFilter').value;
  document.querySelectorAll('#apTable tbody tr[data-search]').forEach(tr=>{
    const ok = (!q || tr.dataset.search.includes(q)) && (!c || tr.dataset.cat === c) && (!s || tr.dataset.st === s);
    tr.style.display = ok ? '' : 'none';
  });
}
function openPayModal(d){
  document.getElementById('payApId').value = d.id;
  document.getElementById('payApLabel').value = d.voucher_no + ' — ' + d.payee + ' (₱' + Number(d.amount||0).toLocaleString('en-PH',{minimumFractionDigits:2}) + ')';
  document.getElementById('payApMethod').value = d.payment_method || 'Bank Transfer';
  openModal('payModal');
}
async function submitApForm(e, action, modalId){
  e.preventDefault();
  const fd = new FormData(e.target);
  fd.append('csrf', CSRF);
  try {
    const res = await fetch('payables_api.php?action='+encodeURIComponent(action), { method:'POST', body:fd, credentials:'same-origin' });
    const data = await res.json();
    if (!res.ok || !data.ok) throw new Error(data.error || 'Action failed');
    closeModal(modalId);
    showToast(data.message || 'Saved');
    setTimeout(()=>location.reload(), 650);
  } catch (err) { showToast(err.message, true); }
}
async function decideAp(id, decision, overrideFlag){
  const remarks = prompt(decision === 'Rejected' ? 'Reason for rejection:' : 'Optional approval remarks:') || '';
  if (decision === 'Rejected' && !remarks.trim()) return;
  const fd = new FormData();
  fd.append('csrf', CSRF); fd.append('id', id); fd.append('decision', decision); fd.append('remarks', remarks);
  if (overrideFlag) fd.append('owner_override', '1');
  try {
    const res = await fetch('payables_api.php?action=decide_approval', { method:'POST', body:fd, credentials:'same-origin' });
    const data = await res.json();
    if (!res.ok || !data.ok) throw new Error(data.error || 'Failed');
    showToast(data.message); setTimeout(()=>location.reload(), 600);
  } catch (err) { showToast(err.message, true); }
}
async function syncToBilling(id){
  if (!confirm('Generate Reimbursable Billing Instruction and sync this paid advance to KMC Billing, Collection & Client Portfolio?')) return;
  const fd = new FormData(); fd.append('csrf', CSRF); fd.append('id', id);
  try {
    const res = await fetch('payables_api.php?action=generate_reimbursement_billing', { method:'POST', body:fd, credentials:'same-origin' });
    const data = await res.json();
    if (!res.ok || !data.ok) throw new Error(data.error || 'Sync failed');
    showToast(data.message); setTimeout(()=>location.reload(), 700);
  } catch (err) { showToast(err.message, true); }
}
async function genFromRecurring(rid){
  const fd = new FormData(); fd.append('csrf', CSRF); fd.append('recurring_id', rid);
  try {
    const res = await fetch('payables_api.php?action=generate_from_recurring', { method:'POST', body:fd, credentials:'same-origin' });
    const data = await res.json();
    if (!res.ok || !data.ok) throw new Error(data.error || 'Failed');
    showToast(data.message); setTimeout(()=>location.reload(), 650);
  } catch (err) { showToast(err.message, true); }
}
// 12-second live auto-sync heartbeat
let _apHash = null;
setInterval(async () => {
  if (document.hidden || document.querySelector('.modal-bg.open')) return;
  try {
    const r = await fetch('payables_api.php?action=live_heartbeat', { credentials:'same-origin', cache:'no-store' });
    const d = await r.json();
    if (d && d.ok && d.hash) {
      if (_apHash && _apHash !== d.hash) location.reload();
      _apHash = d.hash;
    }
  } catch (e) {}
}, 12000);
</script>
</body>
</html>
