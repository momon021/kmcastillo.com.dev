<?php
declare(strict_types=1);

$billHost = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
if (strpos($billHost, 'localhost') !== false || strpos($billHost, '127.0.0.1') !== false || strpos($billHost, '.hostingersite.com') !== false) {
    set_exception_handler(static function (Throwable $e): void {
        http_response_code(500);
        header('Content-Type: text/html; charset=UTF-8');
        echo '<div style="font-family:system-ui,sans-serif;max-width:760px;margin:40px auto;padding:20px;border:2px solid #dc2626;border-radius:12px;background:#fef2f2;color:#7f1d1d;">';
        echo '<h2 style="margin:0 0 8px;">KMC Billing — Staging Diagnostic Error</h2>';
        echo '<p><b>Message:</b> ' . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8') . '</p>';
        echo '<p><b>File:</b> ' . htmlspecialchars($e->getFile() . ':' . $e->getLine(), ENT_QUOTES, 'UTF-8') . '</p>';
        echo '<pre style="white-space:pre-wrap;font-size:11.5px;background:#fff;padding:10px;border-radius:8px;border:1px solid #fecaca;">' . htmlspecialchars($e->getTraceAsString(), ENT_QUOTES, 'UTF-8') . '</pre>';
        echo '</div>';
    });
}

require_once __DIR__ . '/../KMC_Operations/ops_engine.php';

$me   = ops_require_user();
$pdo  = ops_db();
$csrf = ops_csrf_token();

// On-the-fly sync from Marketing Engaged proposals (fault-tolerant)
try {
    ops_sync_external_portals($pdo, $me);
} catch (Throwable $eSync) {}

// Ensure itemized payments table & proof_file column exist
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
try {
    $bpCols = $pdo->query("SHOW COLUMNS FROM billing_payments")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('proof_file', $bpCols, true)) {
        $pdo->exec("ALTER TABLE billing_payments ADD COLUMN proof_file VARCHAR(400) NULL AFTER remarks");
    }
} catch (Throwable $e) {}

$isOwner = ops_is_owner($me);

// Load all Billing / SOA records
$soas = $pdo->query("
    SELECT b.*,
           c.name AS client_name, c.client_code, c.tin, c.contact_person, c.contact_email,
           e.ref_no, e.engagement_type, e.stage_no, e.dp_waived, e.dp_waived_by, e.scope_notes
    FROM ops_billing_ledger b
    JOIN ops_clients c ON c.id = b.client_id
    JOIN ops_engagements e ON e.id = b.engagement_id
    ORDER BY b.created_at DESC, b.id DESC
")->fetchAll(PDO::FETCH_ASSOC);

// Load itemized Official Receipts / Payments
$payments = $pdo->query("
    SELECT bp.*, c.name AS client_name
    FROM billing_payments bp
    JOIN ops_clients c ON c.id = bp.client_id
    ORDER BY bp.payment_date DESC, bp.id DESC
")->fetchAll(PDO::FETCH_ASSOC);

// Load Notifications
$stN = $pdo->prepare('SELECT * FROM ops_notifications WHERE user_id = ? ORDER BY created_at DESC LIMIT 25');
$stN->execute([(int)$me['id']]);
$myNotifs = $stN->fetchAll(PDO::FETCH_ASSOC);
$unreadNotifCnt = count(array_filter($myNotifs, fn($n) => empty($n['is_read'])));

// Compute unified Queue Buckets, AR Aging, Service Revenue, and Payment Modes
$totalBilled = 0.0;
$totalCollected = 0.0;
$activeQueueCount = 0;
$specialRows = [];
$aging = ['current' => 0.0, 'd1_30' => 0.0, 'd31_60' => 0.0, 'd60_plus' => 0.0];
$agingCnt = ['current' => 0, 'd1_30' => 0, 'd31_60' => 0, 'd60_plus' => 0];
$buckets = [
    'SEND_SOA'   => ['cnt' => 0, 'amt' => 0.0],
    'AWAIT_PAY'  => ['cnt' => 0, 'amt' => 0.0],
    'COLLECT_50' => ['cnt' => 0, 'amt' => 0.0],
    'SPECIAL'    => ['cnt' => 0, 'amt' => 0.0],
    'PAID'       => ['cnt' => 0, 'amt' => 0.0],
];
$svcReport = [
    'Audit'          => ['cnt' => 0, 'billed' => 0.0, 'collected' => 0.0],
    'Tax Department' => ['cnt' => 0, 'billed' => 0.0, 'collected' => 0.0],
    'Monthly'        => ['cnt' => 0, 'billed' => 0.0, 'collected' => 0.0],
];
$modeReport = [];
foreach ($payments as $pm) {
    $m = (string)($pm['payment_mode'] ?: 'Bank Transfer');
    if (!isset($modeReport[$m])) $modeReport[$m] = ['cnt' => 0, 'amt' => 0.0];
    $modeReport[$m]['cnt']++;
    $modeReport[$m]['amt'] += (float)$pm['amount'];
}

$todayTs = strtotime(date('Y-m-d'));
$enrichedSoas = [];
$dueSoonRows = [];

foreach ($soas as $s) {
    $fee  = (float)$s['total_fee'];
    $paid = (float)$s['amount_paid'];
    $bal  = max(0, $fee - $paid);
    $totalBilled += $fee;
    $totalCollected += $paid;

    $sl = (string)($s['service_line'] ?: 'Monthly');
    if (isset($svcReport[$sl])) {
        $svcReport[$sl]['cnt']++;
        $svcReport[$sl]['billed'] += $fee;
        $svcReport[$sl]['collected'] += $paid;
    }

    $isSp = !empty($s['dp_waived']) || !empty($s['owner_approved_by']) || $s['payment_status'] === 'For Owner Approval' || $s['payment_status'] === 'Owner Approved — Proceed';
    if ($isSp) $specialRows[] = $s;

    if ($bal <= 0 && !empty($s['routed_to_ops'])) {
        $qBucket = 'PAID';
    } elseif ($isSp) {
        $qBucket = 'SPECIAL';
    } elseif ($paid > 0 && $bal > 0) {
        $qBucket = 'COLLECT_50';
    } elseif (!empty($s['soa_sent_at'])) {
        $qBucket = 'AWAIT_PAY';
    } else {
        $qBucket = 'SEND_SOA';
    }

    if ($qBucket !== 'PAID') $activeQueueCount++;
    $buckets[$qBucket]['cnt']++;
    $buckets[$qBucket]['amt'] += ($qBucket === 'PAID' ? $paid : $bal);

    $dueTs = !empty($s['due_date']) ? strtotime((string)$s['due_date']) : $todayTs;
    $daysDiff = (int)floor(($todayTs - $dueTs) / 86400); // >0 overdue, <=0 days left
    if ($bal <= 0) {
        $agKey = 'PAID';
        $daysOver = 0;
    } elseif ($daysDiff <= 0) {
        $agKey = 'CURRENT';
        $daysOver = 0;
        $aging['current'] += $bal;
        $agingCnt['current']++;
    } elseif ($daysDiff <= 30) {
        $agKey = 'D1_30';
        $daysOver = $daysDiff;
        $aging['d1_30'] += $bal;
        $agingCnt['d1_30']++;
    } elseif ($daysDiff <= 60) {
        $agKey = 'D31_60';
        $daysOver = $daysDiff;
        $aging['d31_60'] += $bal;
        $agingCnt['d31_60']++;
    } else {
        $agKey = 'D60_PLUS';
        $daysOver = $daysDiff;
        $aging['d60_plus'] += $bal;
        $agingCnt['d60_plus']++;
    }

    $s['balance']      = $bal;
    $s['q_bucket']     = $qBucket;
    $s['aging_key']    = $agKey;
    $s['days_overdue'] = $daysOver;
    $s['days_left']    = $daysDiff <= 0 ? abs($daysDiff) : 0;
    $s['received_ymd'] = substr((string)$s['created_at'], 0, 10);
    $enrichedSoas[]    = $s;

    if ($bal > 0) $dueSoonRows[] = $s;
}
usort($dueSoonRows, fn($a, $b) => ($b['days_overdue'] <=> $a['days_overdue']) ?: strcmp((string)$a['due_date'], (string)$b['due_date']));

$totalAR = max(0, $totalBilled - $totalCollected);
$pendingOwnerCnt = count(array_filter($specialRows, fn($r) => $r['payment_status'] === 'For Owner Approval'));

$initials = '';
foreach (preg_split('/\s+/', trim((string)$me['full_name'])) as $pt) {
    if ($pt !== '') $initials .= strtoupper($pt[0]);
    if (strlen($initials) >= 2) break;
}
if ($initials === '') $initials = 'KM';

function bill_svc_pill(string $svc): string {
    $cls = $svc === 'Audit' ? 'pill-audit' : ($svc === 'Tax Department' ? 'pill-tax' : 'pill-monthly');
    return '<span class="pill ' . $cls . '">' . ops_e($svc) . '</span>';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>KMC Billing &amp; Collection — K.M. Castillo Tax &amp; Accounting Services</title>
  <link rel="icon" type="image/png" href="../../KMC%20Website/assets/images/KenLogo_white.png">
  <link rel="stylesheet" href="../KMC_Operations/assets/style.css?v=<?=time()?>">
</head>
<body>
<div class="ops-backdrop" id="billBackdrop" onclick="closeBillSidebar()"></div>
<div class="ops-layout">

  <!-- SIDEBAR -->
  <aside class="ops-sidebar" id="billSidebar">
    <a href="#" class="ops-brand" onclick="event.preventDefault();switchBillTab('view-overview');">
      <img src="../../KMC%20Website/assets/images/KenLogo_white.png" alt="KMC">
      <div>
        <div class="ops-brand-title">KMC BILLING</div>
        <div class="ops-brand-sub">SOA, Payments &amp; AR Suite</div>
      </div>
      <button type="button" class="ops-sidebar-close" onclick="event.stopPropagation();closeBillSidebar()">&times;</button>
    </a>

    <nav class="ops-nav">
      <div class="ops-nav-group">Billing Workspace</div>
      <button type="button" class="ops-nav-item active" data-view="view-overview" data-title="Billing Dashboard" data-sub="Current Queue Status, Collections &amp; AR Overview">
        <span class="ops-nav-left"><span>📊</span><span>Overview</span></span>
      </button>
      <button type="button" class="ops-nav-item" data-view="view-queue" data-title="Billing &amp; Invoices Queue" data-sub="Unified SOA, 50%/100% Payment Confirmation, AR Aging &amp; Service Delivery Dispatch">
        <span class="ops-nav-left"><span>🧾</span><span>Billing &amp; Invoices Queue</span></span>
        <?php if ($activeQueueCount > 0): ?><span class="ops-nav-badge" style="background:#0284c7;"><?=$activeQueueCount?></span><?php endif; ?>
      </button>
      <button type="button" class="ops-nav-item" data-view="view-collections" data-title="Collections &amp; Official Receipts" data-sub="Itemized Payments, Uploaded Payment Proofs &amp; Printable Receipts">
        <span class="ops-nav-left"><span>💵</span><span>Collections &amp; ORs</span></span>
      </button>
      <button type="button" class="ops-nav-item" data-view="view-special" data-title="Special Cases (Owner Clearance)" data-sub="Proceed-Without-Payment Requests Requiring Kenneth or Monica Approval">
        <span class="ops-nav-left"><span>⚡</span><span>Special Cases</span></span>
        <?php if ($pendingOwnerCnt > 0): ?><span class="ops-nav-badge"><?=$pendingOwnerCnt?></span><?php endif; ?>
      </button>

      <div class="ops-nav-group">Billing Reports</div>
      <button type="button" class="ops-nav-item" id="billReportsNavBtn" data-view="view-reports" data-title="Billing &amp; Collection Reports" data-sub="Revenue by Service Line, AR Aging Breakdown, Payment Modes &amp; CSV Exports" onclick="toggleReportsSubmenu()">
        <span class="ops-nav-left"><span>📈</span><span>Reports</span></span>
        <span id="billReportsCaret" style="font-size:11px;color:#94a3b8;transition:transform 0.15s;">▸</span>
      </button>
      <div id="billReportsSubmenu" style="display:none;">
        <a class="ops-nav-sub" href="#view-reports" onclick="event.preventDefault();openBillingReport('rep-service');"><span>↳ Revenue by Service Line</span><span>→</span></a>
        <a class="ops-nav-sub" href="#view-reports" onclick="event.preventDefault();openBillingReport('rep-aging');"><span>↳ AR Aging &amp; Overdue</span><span>→</span></a>
        <a class="ops-nav-sub" href="#view-reports" onclick="event.preventDefault();openBillingReport('rep-modes');"><span>↳ Collections by Mode</span><span>→</span></a>
        <a class="ops-nav-sub" href="billing_api.php?action=export_soa_register_csv"><span>↳ Export SOA Register CSV</span><span>⬇</span></a>
      </div>

      <div class="ops-nav-group">Connected Portals</div>
      <a class="ops-nav-item" href="../KMC_Operations/index.php">
        <span class="ops-nav-left"><span>⚙️</span><span>KMC Operations</span></span><span style="font-size:11px;color:#38bdf8;">↗</span>
      </a>
      <a class="ops-nav-item" href="../CRM_and_Proposal_Pipeline/index.php" target="_blank">
        <span class="ops-nav-left"><span>📣</span><span>Marketing Portal</span></span><span style="font-size:11px;color:#94a3b8;">↗</span>
      </a>
    </nav>

    <div class="ops-sidebar-footer">
      <div class="ops-user-mini">
        <div class="ops-avatar"><?=ops_e($initials)?></div>
        <div style="min-width:0;">
          <b><?=ops_e($me['full_name'])?></b>
          <small><?=ops_e($me['ops_role'])?><?=$isOwner?' · Owner':''?></small>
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
        <button type="button" class="ops-mobile-btn" onclick="openBillSidebar()" aria-label="Menu">&#9776;</button>
        <div class="ops-page-title">
          <h1 id="billTopTitle">Billing Dashboard</h1>
          <p id="billTopSub">Current Queue Status, Collections &amp; AR Overview</p>
        </div>
      </div>

      <div class="ops-topbar-right">
        <div class="ops-search" title="Intelligent Search — type multiple keywords (e.g. client + service + SOA/OR)">
          <span>🔍</span>
          <input type="text" id="billGlobalSearch" placeholder="Smart search billing overview..." autocomplete="off">
          <span class="ops-search-cnt" id="billSearchCount"></span>
          <button type="button" class="ops-search-clear" id="billSearchClear" title="Clear search">&times;</button>
        </div>

        <!-- Powerful Live Notification Center -->
        <div class="ops-notif-wrap" id="billNotifWrap">
          <button type="button" class="ops-bell-btn" id="billNotifBtn" title="Live Billing &amp; Operations Notifications">
            <svg viewBox="0 0 24 24" width="19" height="19" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
              <path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"></path>
              <path d="M13.73 21a2 2 0 0 1-3.46 0"></path>
            </svg>
            <span class="ops-bell-badge" id="billBellBadge" style="<?=$unreadNotifCnt > 0 ? '' : 'display:none;'?>"><?=$unreadNotifCnt?></span>
          </button>
          <div class="ops-notif-panel" id="billNotifPanel">
            <div class="ops-notif-head">
              <b style="font-size:13px;" id="billNotifHeadTitle">Notifications (<?=$unreadNotifCnt?> unread)</b>
              <label style="display:inline-flex;align-items:center;gap:5px;font-size:11.5px;cursor:pointer;">
                <input type="checkbox" id="billNotifCheckAll"> Check All
              </label>
            </div>
            <div class="ops-notif-tabs">
              <button type="button" class="ops-notif-tab active" data-ntab="ALL" onclick="setBillNotifTab(this, 'ALL')">All</button>
              <button type="button" class="ops-notif-tab" data-ntab="UNREAD" onclick="setBillNotifTab(this, 'UNREAD')">Unread (<span id="billNotifUnreadTabCnt"><?=$unreadNotifCnt?></span>)</button>
            </div>
            <div class="ops-notif-pinned" id="billNotifPinned" style="<?=($pendingOwnerCnt > 0) ? '' : 'display:none;'?>">
              <?php if ($pendingOwnerCnt > 0): ?>
                ⚡ <b><?=$pendingOwnerCnt?> special case<?=$pendingOwnerCnt>1?'s':''?></b> awaiting Owner approval — <a href="#view-special" onclick="event.preventDefault();switchBillTab('view-special');document.getElementById('billNotifPanel').classList.remove('open');">Review →</a>
              <?php endif; ?>
            </div>
            <div class="ops-notif-bar">
              <button type="button" class="ops-btn ops-btn-sec ops-btn-sm" id="billNotifMarkSelected">Mark Selected Read</button>
              <button type="button" class="ops-btn ops-btn-sky ops-btn-sm" id="billNotifMarkAll">Mark All Read</button>
            </div>
            <div class="ops-notif-list" id="billNotifList">
              <?php if (empty($myNotifs)): ?>
                <div style="padding:18px;text-align:center;font-size:12.5px;color:#64748b;">No notifications yet.</div>
              <?php else: foreach ($myNotifs as $nf): ?>
                <div class="ops-notif-row <?=empty($nf['is_read'])?'unread':''?>" data-notif-id="<?=(int)$nf['id']?>" data-read="<?=empty($nf['is_read'])?'0':'1'?>" onclick="handleBillNotifClick(<?=(int)$nf['id']?>, '<?=ops_e($nf['target_tab'] ?: '')?>', <?=empty($nf['is_read'])?'0':'1'?>)">
                  <input type="checkbox" class="bill-notif-chk" value="<?=(int)$nf['id']?>" onclick="event.stopPropagation();" style="margin-top:3px;">
                  <div style="flex:1;min-width:0;">
                    <div style="font-size:12px;font-weight:<?=empty($nf['is_read'])?'800':'600'?>;color:#0f172a;"><?=ops_e($nf['title'])?></div>
                    <div style="font-size:11.5px;color:#475569;margin-top:2px;"><?=ops_e($nf['message'])?></div>
                    <div style="font-size:10.5px;color:#94a3b8;margin-top:2px;"><?=ops_e(date('M j, g:i A', strtotime((string)$nf['created_at'])))?><?=empty($nf['is_read'])?' · <b style="color:#1d4ed8;">Unread</b>':''?></div>
                  </div>
                </div>
              <?php endforeach; endif; ?>
            </div>
          </div>
        </div>
      </div>
    </header>

    <main class="ops-content">

      <!-- 1. OPTIMIZED BILLING DASHBOARD (CURRENT QUEUE STATUS FOCUSED) -->
      <section class="ops-view active" id="view-overview">
        <div class="ops-kpi-grid">
          <div class="ops-kpi" style="cursor:pointer;" onclick="jumpToQueue('', '')">
            <div class="ops-kpi-label">Active Billing Queue</div>
            <div class="ops-kpi-val" style="color:#0284c7;"><?=$activeQueueCount?></div>
            <div class="ops-kpi-sub"><?=count($enrichedSoas)?> total SOAs · <?=$buckets['PAID']['cnt']?> fully paid</div>
          </div>
          <div class="ops-kpi" style="cursor:pointer;" onclick="jumpToQueue('', '')">
            <div class="ops-kpi-label">Total Billed</div>
            <div class="ops-kpi-val">₱<?=number_format($totalBilled, 2)?></div>
            <div class="ops-kpi-sub">Across Audit, Tax &amp; Monthly</div>
          </div>
          <div class="ops-kpi" style="cursor:pointer;" onclick="switchBillTab('view-collections')">
            <div class="ops-kpi-label">Total Collected</div>
            <div class="ops-kpi-val" style="color:#15803d;">₱<?=number_format($totalCollected, 2)?></div>
            <div class="ops-kpi-sub"><?=count($payments)?> official receipts logged →</div>
          </div>
          <div class="ops-kpi" style="cursor:pointer;" onclick="jumpToQueue('', 'CURRENT')">
            <div class="ops-kpi-label">Open AR Balance</div>
            <div class="ops-kpi-val" style="color:#d97706;">₱<?=number_format($totalAR, 2)?></div>
            <div class="ops-kpi-sub"><?=$agingCnt['d1_30']+$agingCnt['d31_60']+$agingCnt['d60_plus']?> overdue · <?=$pendingOwnerCnt?> owner review</div>
          </div>
        </div>

        <!-- CURRENT QUEUE STATUS BREAKDOWN (CLICKABLE) -->
        <div class="ops-card">
          <div class="ops-card-head">
            <div>
              <h2 class="ops-card-title">Current Billing Queue Status</h2>
              <p class="ops-card-sub">Click any status stage to open the Billing &amp; Invoices Queue filtered directly to those accounts</p>
            </div>
            <button type="button" class="ops-btn ops-btn-sky ops-btn-sm" onclick="jumpToQueue('', '')">Open Full Queue →</button>
          </div>
          <div class="ops-card-body">
            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:10px;margin-bottom:14px;">
              <div class="ops-acc-card" style="border-left:4px solid #1d4ed8;" onclick="jumpToQueue('SEND_SOA', '')">
                <div class="ops-kpi-label">1. Ready to Send SOA</div>
                <div style="font-size:22px;font-weight:800;color:#1d4ed8;margin:3px 0;"><?=$buckets['SEND_SOA']['cnt']?></div>
                <div style="font-size:11.5px;color:#64748b;">₱<?=number_format($buckets['SEND_SOA']['amt'], 2)?> to bill</div>
              </div>
              <div class="ops-acc-card" style="border-left:4px solid #0284c7;" onclick="jumpToQueue('AWAIT_PAY', '')">
                <div class="ops-kpi-label">2. Awaiting Payment</div>
                <div style="font-size:22px;font-weight:800;color:#0284c7;margin:3px 0;"><?=$buckets['AWAIT_PAY']['cnt']?></div>
                <div style="font-size:11.5px;color:#64748b;">₱<?=number_format($buckets['AWAIT_PAY']['amt'], 2)?> SOA emailed</div>
              </div>
              <div class="ops-acc-card" style="border-left:4px solid #0d9488;" onclick="jumpToQueue('COLLECT_50', '')">
                <div class="ops-kpi-label">3. 50% DP — Collect Bal</div>
                <div style="font-size:22px;font-weight:800;color:#0d9488;margin:3px 0;"><?=$buckets['COLLECT_50']['cnt']?></div>
                <div style="font-size:11.5px;color:#64748b;">₱<?=number_format($buckets['COLLECT_50']['amt'], 2)?> remaining</div>
              </div>
              <div class="ops-acc-card" style="border-left:4px solid #7c3aed;" onclick="jumpToQueue('SPECIAL', '')">
                <div class="ops-kpi-label">4. Special Case (Owner)</div>
                <div style="font-size:22px;font-weight:800;color:#7c3aed;margin:3px 0;"><?=$buckets['SPECIAL']['cnt']?></div>
                <div style="font-size:11.5px;color:#64748b;">₱<?=number_format($buckets['SPECIAL']['amt'], 2)?> balance</div>
              </div>
              <div class="ops-acc-card" style="border-left:4px solid #15803d;" onclick="jumpToQueue('PAID', '')">
                <div class="ops-kpi-label">✓ Fully Paid &amp; Closed</div>
                <div style="font-size:22px;font-weight:800;color:#15803d;margin:3px 0;"><?=$buckets['PAID']['cnt']?></div>
                <div style="font-size:11.5px;color:#64748b;">₱<?=number_format($buckets['PAID']['amt'], 2)?> settled</div>
              </div>
            </div>

            <!-- Compact Clickable AR Aging Strip -->
            <div style="display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:10px;padding-top:12px;border-top:1px dashed #e2e8f0;">
              <div class="ops-stage-pill" onclick="jumpToQueue('', 'CURRENT')"><small>AR Current (<?=$agingCnt['current']?>)</small><b style="font-size:15px;color:#0284c7;">₱<?=number_format($aging['current'], 2)?></b></div>
              <div class="ops-stage-pill" onclick="jumpToQueue('', 'D1_30')"><small>1–30d Overdue (<?=$agingCnt['d1_30']?>)</small><b style="font-size:15px;color:#d97706;">₱<?=number_format($aging['d1_30'], 2)?></b></div>
              <div class="ops-stage-pill" onclick="jumpToQueue('', 'D31_60')"><small>31–60d Overdue (<?=$agingCnt['d31_60']?>)</small><b style="font-size:15px;color:#ea580c;">₱<?=number_format($aging['d31_60'], 2)?></b></div>
              <div class="ops-stage-pill" onclick="jumpToQueue('', 'D60_PLUS')"><small>60+d Overdue (<?=$agingCnt['d60_plus']?>)</small><b style="font-size:15px;color:#dc2626;">₱<?=number_format($aging['d60_plus'], 2)?></b></div>
            </div>
          </div>
        </div>

        <div class="ops-dash-split">
          <div class="ops-card" style="margin-bottom:0;">
            <div class="ops-card-head">
              <div><h2 class="ops-card-title">Due Soon / Priority Follow-Up (Top 6)</h2><p class="ops-card-sub">Sorted by nearest Target / Due Date</p></div>
              <button type="button" class="ops-btn ops-btn-sec ops-btn-sm" onclick="jumpToQueue('', '')">All Queue →</button>
            </div>
            <div class="ops-table-wrap">
              <table class="ops-table" style="min-width:460px;">
                <thead><tr><th>Client &amp; SOA</th><th>Target / Due Date</th><th>Balance</th><th>Action</th></tr></thead>
                <tbody>
                  <?php foreach (array_slice($dueSoonRows, 0, 6) as $qr):
                    $fee = (float)$qr['total_fee']; $dp = (float)$qr['dp_required'] > 0 ? (float)$qr['dp_required'] : round($fee * 0.5, 2); $bal = (float)$qr['balance'];
                  ?>
                    <tr>
                      <td><b><?=ops_e($qr['client_name'])?></b><br><small style="color:#64748b;"><?=ops_e($qr['soa_no'])?> · <?=ops_e($qr['service_line'])?></small></td>
                      <td style="white-space:nowrap;">
                        <b><?=ops_e($qr['due_date'] ? date('M j, Y', strtotime((string)$qr['due_date'])) : '—')?></b>
                        <?php if ($qr['days_overdue'] > 0): ?><div style="font-size:10.5px;color:#dc2626;font-weight:800;">Overdue <?=$qr['days_overdue']?>d</div><?php else: ?><div style="font-size:10.5px;color:#64748b;">Due in <?=$qr['days_left']?>d</div><?php endif; ?>
                      </td>
                      <td style="font-weight:800;color:#b91c1c;">₱<?=number_format($bal, 2)?></td>
                      <td style="white-space:nowrap;">
                        <?php if ($qr['q_bucket'] === 'SEND_SOA'): ?>
                          <button type="button" class="ops-btn ops-btn-primary ops-btn-sm" onclick='openSendSoaModal(<?=json_encode($qr, JSON_HEX_APOS|JSON_HEX_QUOT)?>)'>✉ Send SOA</button>
                        <?php else: ?>
                          <button type="button" class="ops-btn ops-btn-green ops-btn-sm" onclick="openPayModal(<?=(int)$qr['id']?>, '<?=ops_e($qr['soa_no'])?>', <?=$fee?>, <?=$dp?>, <?=$bal?>, '<?=ops_e($qr['due_date'] ?: '')?>')">₱ Pay</button>
                        <?php endif; ?>
                      </td>
                    </tr>
                  <?php endforeach; if (empty($dueSoonRows)): ?>
                    <tr><td colspan="4" style="text-align:center;padding:20px;color:#64748b;">No open balances!</td></tr>
                  <?php endif; ?>
                </tbody>
              </table>
            </div>
          </div>

          <div class="ops-card" style="margin-bottom:0;">
            <div class="ops-card-head">
              <div><h2 class="ops-card-title">Recent Collections</h2><p class="ops-card-sub">Latest Official Receipts &amp; Payment Proofs</p></div>
              <button type="button" class="ops-btn ops-btn-sec ops-btn-sm" onclick="switchBillTab('view-collections')">All ORs →</button>
            </div>
            <div class="ops-table-wrap">
              <table class="ops-table" style="min-width:380px;">
                <thead><tr><th>OR / Date</th><th>Client</th><th>Amount</th><th>Docs</th></tr></thead>
                <tbody>
                  <?php foreach (array_slice($payments, 0, 6) as $pm): ?>
                    <tr>
                      <td><b><?=ops_e($pm['or_reference'])?></b><br><small style="color:#64748b;"><?=ops_e($pm['payment_date'])?></small></td>
                      <td><b><?=ops_e($pm['client_name'])?></b><br><small style="color:#64748b;"><?=ops_e($pm['payment_type'])?></small></td>
                      <td style="font-weight:800;color:#15803d;">₱<?=number_format((float)$pm['amount'], 2)?></td>
                      <td style="white-space:nowrap;">
                        <a class="ops-btn ops-btn-sec ops-btn-sm" href="or_print.php?id=<?=(int)$pm['id']?>" target="_blank">🖨️</a>
                        <?php if (!empty($pm['proof_file'])): ?><a class="ops-btn ops-btn-sky ops-btn-sm" href="<?=ops_e($pm['proof_file'])?>" target="_blank" title="View Proof of Payment">📎</a><?php endif; ?>
                      </td>
                    </tr>
                  <?php endforeach; if (empty($payments)): ?>
                    <tr><td colspan="4" style="text-align:center;padding:20px;color:#64748b;">No receipts recorded yet.</td></tr>
                  <?php endif; ?>
                </tbody>
              </table>
            </div>
          </div>
        </div>
      </section>

      <!-- 2. UNIFIED BILLING & INVOICES QUEUE (WITH ALL FILTERS: STATUS, AGING, SERVICE, DATE RECEIVED) -->
      <section class="ops-view" id="view-queue">
        <div class="ops-card">
          <div class="ops-card-head">
            <div>
              <h2 class="ops-card-title">Billing &amp; Invoices Queue (<span id="queueVisibleCount"><?=count($enrichedSoas)?></span> of <?=count($enrichedSoas)?> Records)</h2>
              <p class="ops-card-sub">Filter by Stage, AR Aging, Service Line, or Date Received in Queue · Clients on <b>50% DP</b> stay active until final balance is collected</p>
            </div>
            <div style="display:flex;gap:6px;flex-wrap:wrap;" id="queueFilterPills">
              <button type="button" class="ops-btn ops-btn-primary ops-btn-sm qf-btn" data-bucket="" onclick="setQueueBucket(this, '')">All (<?=count($enrichedSoas)?>)</button>
              <button type="button" class="ops-btn ops-btn-sec ops-btn-sm qf-btn" data-bucket="SEND_SOA" onclick="setQueueBucket(this, 'SEND_SOA')">1. Send SOA (<?=$buckets['SEND_SOA']['cnt']?>)</button>
              <button type="button" class="ops-btn ops-btn-sec ops-btn-sm qf-btn" data-bucket="AWAIT_PAY" onclick="setQueueBucket(this, 'AWAIT_PAY')">2. Awaiting Pay (<?=$buckets['AWAIT_PAY']['cnt']?>)</button>
              <button type="button" class="ops-btn ops-btn-sec ops-btn-sm qf-btn" data-bucket="COLLECT_50" onclick="setQueueBucket(this, 'COLLECT_50')">3. 50% DP — Collect Bal (<?=$buckets['COLLECT_50']['cnt']?>)</button>
              <button type="button" class="ops-btn ops-btn-sec ops-btn-sm qf-btn" data-bucket="SPECIAL" onclick="setQueueBucket(this, 'SPECIAL')">4. Special Case (<?=$buckets['SPECIAL']['cnt']?>)</button>
              <button type="button" class="ops-btn ops-btn-sec ops-btn-sm qf-btn" data-bucket="PAID" onclick="setQueueBucket(this, 'PAID')">✓ Fully Paid (<?=$buckets['PAID']['cnt']?>)</button>
            </div>
          </div>

          <!-- Advanced Multi-Scenario Filter Bar -->
          <div style="padding:10px 18px;background:#f8fafc;border-bottom:1px solid #e2e8f0;display:flex;gap:10px;flex-wrap:wrap;align-items:center;">
            <select id="qFilterAging" onchange="applyQueueFilters()" style="padding:6px 9px;border-radius:7px;border:1px solid #cbd5e1;font-size:12px;font-weight:700;">
              <option value="">All AR Aging</option>
              <option value="CURRENT">Current (Not Yet Due)</option>
              <option value="D1_30">1–30 Days Overdue</option>
              <option value="D31_60">31–60 Days Overdue</option>
              <option value="D60_PLUS">60+ Days Overdue</option>
              <option value="PAID">Paid (₱0 Balance)</option>
            </select>
            <select id="qFilterService" onchange="applyQueueFilters()" style="padding:6px 9px;border-radius:7px;border:1px solid #cbd5e1;font-size:12px;font-weight:700;">
              <option value="">All Service Lines</option>
              <option value="Audit">Audit</option>
              <option value="Tax Department">Tax Department</option>
              <option value="Monthly">Monthly</option>
            </select>
            <div style="display:inline-flex;align-items:center;gap:5px;font-size:11.5px;font-weight:700;color:#475569;">
              <span>Date Received:</span>
              <input type="date" id="qFilterFrom" onchange="applyQueueFilters()" style="padding:5px 7px;border-radius:7px;border:1px solid #cbd5e1;font-size:12px;">
              <span>to</span>
              <input type="date" id="qFilterTo" onchange="applyQueueFilters()" style="padding:5px 7px;border-radius:7px;border:1px solid #cbd5e1;font-size:12px;">
            </div>
            <button type="button" class="ops-btn ops-btn-sec ops-btn-sm" onclick="resetQueueFilters()">Reset Filters</button>
          </div>

          <div class="ops-table-wrap">
            <table class="ops-table" id="billQueueTable">
              <thead><tr><th>Date Received</th><th>Client &amp; SOA</th><th>Service</th><th>3-Step Billing Progress</th><th>Due / Target Date</th><th>Paid / Balance</th><th>Next Action</th></tr></thead>
              <tbody>
                <?php foreach ($enrichedSoas as $qr):
                  $fee  = (float)$qr['total_fee'];
                  $paid = (float)$qr['amount_paid'];
                  $dp   = (float)$qr['dp_required'] > 0 ? (float)$qr['dp_required'] : round($fee * 0.5, 2);
                  $bal  = (float)$qr['balance'];
                  $qb   = (string)$qr['q_bucket'];
                  $soaSent = !empty($qr['soa_sent_at']);
                  $isDispatched = !empty($qr['routed_to_ops']);
                  $pStat = (string)$qr['payment_status'];
                ?>
                  <tr data-qbucket="<?=$qb?>"
                      data-aging="<?=ops_e($qr['aging_key'])?>"
                      data-service="<?=ops_e($qr['service_line'])?>"
                      data-received="<?=ops_e($qr['received_ymd'])?>"
                      data-search="<?=ops_e($qr['soa_no'].' '.$qr['ref_no'].' '.$qr['client_name'].' '.$qr['service_line'].' '.$qr['description'].' '.$pStat.' '.($qr['contact_email']??''))?>">
                    <td style="white-space:nowrap;">
                      <b style="color:#0f172a;"><?=ops_e(date('M j, Y', strtotime((string)$qr['created_at'])))?></b>
                      <div style="font-size:10.5px;color:#64748b;"><?=ops_e(date('g:i A', strtotime((string)$qr['created_at'])))?></div>
                    </td>
                    <td style="max-width:240px;">
                      <b><?=ops_e($qr['client_name'])?></b>
                      <div style="font-size:11.5px;color:#334155;"><?=ops_e($qr['description'])?></div>
                      <div style="font-size:10.5px;color:#64748b;margin-top:2px;">
                        <b><?=ops_e($qr['soa_no'])?></b> · <?=ops_e($qr['ref_no'])?>
                      </div>
                    </td>
                    <td><?=bill_svc_pill($qr['service_line'])?></td>
                    <td>
                      <div style="display:flex;align-items:center;gap:4px;flex-wrap:wrap;font-size:11px;font-weight:700;">
                        <span class="pill <?=$soaSent?'pill-green':'pill-park'?>"><?=$soaSent?'✓ SOA':'○ SOA'?></span>
                        <span style="color:#94a3b8;">→</span>
                        <?php if ($paid >= $fee && $fee > 0): ?>
                          <span class="pill pill-green">✓ 100%</span>
                        <?php elseif ($paid > 0): ?>
                          <span class="pill pill-normal">◐ 50% DP</span>
                        <?php elseif ($pStat === 'Owner Approved — Proceed'): ?>
                          <span class="pill pill-purple">⚡ Owner</span>
                        <?php elseif ($pStat === 'For Owner Approval'): ?>
                          <span class="pill pill-purple">⏳ Review</span>
                        <?php else: ?>
                          <span class="pill pill-topass">○ Unpaid</span>
                        <?php endif; ?>
                        <span style="color:#94a3b8;">→</span>
                        <span class="pill <?=$isDispatched?'pill-green':'pill-park'?>"><?=$isDispatched?'✓ Sent':'○ Team'?></span>
                      </div>
                      <?php if ($soaSent): ?><div style="font-size:10.5px;color:#64748b;margin-top:2px;">Emailed: <?=ops_e($qr['soa_sent_to'])?></div><?php endif; ?>
                    </td>
                    <td style="white-space:nowrap;">
                      <b><?=ops_e($qr['due_date'] ? date('M j, Y', strtotime((string)$qr['due_date'])) : '—')?></b>
                      <?php if ($bal <= 0): ?>
                        <div style="font-size:10.5px;color:#15803d;font-weight:700;">✓ Settled</div>
                      <?php elseif ($qr['days_overdue'] > 0): ?>
                        <div style="font-size:10.5px;color:#dc2626;font-weight:800;">Overdue <?=$qr['days_overdue']?>d</div>
                      <?php else: ?>
                        <div style="font-size:10.5px;color:#0284c7;font-weight:600;">Target: <?=$qr['days_left']?>d left</div>
                      <?php endif; ?>
                    </td>
                    <td style="white-space:nowrap;">
                      <b style="color:#15803d;">₱<?=number_format($paid, 2)?></b> <small style="color:#64748b;">/ ₱<?=number_format($fee, 2)?></small>
                      <div style="font-size:11.5px;font-weight:800;color:<?=$bal>0?'#b91c1c':'#15803d'?>;">Bal: ₱<?=number_format($bal, 2)?></div>
                    </td>
                    <td style="white-space:nowrap;">
                      <div style="display:flex;align-items:center;gap:5px;flex-wrap:wrap;">
                        <?php if ($qb === 'SEND_SOA'): ?>
                          <button type="button" class="ops-btn ops-btn-primary ops-btn-sm" onclick='openSendSoaModal(<?=json_encode($qr, JSON_HEX_APOS|JSON_HEX_QUOT)?>)'>✉ Send SOA</button>
                          <button type="button" class="ops-btn ops-btn-green ops-btn-sm" onclick="openPayModal(<?=(int)$qr['id']?>, '<?=ops_e($qr['soa_no'])?>', <?=$fee?>, <?=$dp?>, <?=$bal?>, '<?=ops_e($qr['due_date'] ?: '')?>')">₱ Pay</button>
                        <?php elseif ($qb === 'AWAIT_PAY'): ?>
                          <button type="button" class="ops-btn ops-btn-green ops-btn-sm" onclick="openPayModal(<?=(int)$qr['id']?>, '<?=ops_e($qr['soa_no'])?>', <?=$fee?>, <?=$dp?>, <?=$bal?>, '<?=ops_e($qr['due_date'] ?: '')?>')">₱ Confirm Pay</button>
                          <button type="button" class="ops-btn ops-btn-sec ops-btn-sm" onclick='openSendSoaModal(<?=json_encode($qr, JSON_HEX_APOS|JSON_HEX_QUOT)?>)' title="Resend SOA">✉</button>
                        <?php elseif ($qb === 'COLLECT_50'): ?>
                          <button type="button" class="ops-btn ops-btn-green ops-btn-sm" onclick="openPayModal(<?=(int)$qr['id']?>, '<?=ops_e($qr['soa_no'])?>', <?=$fee?>, <?=$dp?>, <?=$bal?>, '<?=ops_e($qr['due_date'] ?: '')?>')">₱ Collect 50% Bal</button>
                          <button type="button" class="ops-btn ops-btn-sec ops-btn-sm" onclick='openSendSoaModal(<?=json_encode($qr, JSON_HEX_APOS|JSON_HEX_QUOT)?>)' title="Send 50% balance reminder">🔔</button>
                        <?php elseif ($qb === 'SPECIAL'): ?>
                          <?php if ($pStat === 'For Owner Approval' && $isOwner): ?>
                            <button type="button" class="ops-btn ops-btn-green ops-btn-sm" onclick="decideSpecial(<?=(int)$qr['id']?>, 'Approved')">✓ Owner Approve</button>
                          <?php else: ?>
                            <button type="button" class="ops-btn ops-btn-green ops-btn-sm" onclick="openPayModal(<?=(int)$qr['id']?>, '<?=ops_e($qr['soa_no'])?>', <?=$fee?>, <?=$dp?>, <?=$bal?>, '<?=ops_e($qr['due_date'] ?: '')?>')">₱ Collect Bal</button>
                          <?php endif; ?>
                        <?php else: ?>
                          <span class="pill pill-green">✓ Paid &amp; Closed</span>
                        <?php endif; ?>

                        <a class="ops-btn ops-btn-sec ops-btn-sm" href="../KMC_Operations/soa_print.php?id=<?=(int)$qr['id']?>" target="_blank" title="Print / PDF SOA">🖨️</a>
                        <button type="button" class="ops-btn ops-btn-sec ops-btn-sm" onclick='openSoaModal(<?=json_encode($qr, JSON_HEX_APOS|JSON_HEX_QUOT)?>)' title="Edit SOA fee, terms & due date">✎</button>
                        <?php if ($qb !== 'SPECIAL' && $qb !== 'PAID' && $paid == 0): ?>
                          <button type="button" class="ops-btn ops-btn-amber ops-btn-sm" onclick="openSpModal(<?=(int)$qr['id']?>, '<?=ops_e($qr['soa_no'])?>', '<?=ops_e($qr['client_name'])?>')" title="Special Case: Request Kenneth or Monica Approval">⚡</button>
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

      <!-- 3. COLLECTIONS & OFFICIAL RECEIPTS (WITH PROOF OF PAYMENT LINK) -->
      <section class="ops-view" id="view-collections">
        <div class="ops-card">
          <div class="ops-card-head">
            <div><h2 class="ops-card-title">Collections &amp; Official Receipts Ledger (<?=count($payments)?>)</h2><p class="ops-card-sub">Confirmed payments, uploaded proofs (auto-synced to Client Documents Vault), and printable ORs</p></div>
            <a class="ops-btn ops-btn-primary" href="billing_api.php?action=export_collections_csv">⬇ Export Collections CSV</a>
          </div>
          <div class="ops-table-wrap">
            <table class="ops-table">
              <thead><tr><th>Date</th><th>OR / Ref No.</th><th>SOA No.</th><th>Client</th><th>Type &amp; Mode</th><th>Amount</th><th>Received By</th><th>Receipt &amp; Proof</th></tr></thead>
              <tbody>
                <?php if (empty($payments)): ?>
                  <tr><td colspan="8" style="text-align:center;padding:24px;color:#64748b;">No itemized receipts recorded yet.</td></tr>
                <?php else: foreach ($payments as $pm): ?>
                  <tr data-search="<?=ops_e($pm['or_reference'].' '.$pm['soa_no'].' '.$pm['client_name'].' '.$pm['payment_mode'].' '.$pm['received_by_name'])?>">
                    <td style="white-space:nowrap;"><?=ops_e($pm['payment_date'])?></td>
                    <td><b><?=ops_e($pm['or_reference'])?></b></td>
                    <td><?=ops_e($pm['soa_no'])?></td>
                    <td><b><?=ops_e($pm['client_name'])?></b></td>
                    <td><span class="pill pill-normal"><?=ops_e($pm['payment_type'])?></span> <small style="color:#64748b;"><?=ops_e($pm['payment_mode'])?></small></td>
                    <td style="font-weight:800;color:#15803d;">₱<?=number_format((float)$pm['amount'], 2)?></td>
                    <td><?=ops_e($pm['received_by_name'])?></td>
                    <td style="white-space:nowrap;">
                      <a class="ops-btn ops-btn-sky ops-btn-sm" href="or_print.php?id=<?=(int)$pm['id']?>" target="_blank">🖨️ Receipt</a>
                      <?php if (!empty($pm['proof_file'])): ?>
                        <a class="ops-btn ops-btn-sec ops-btn-sm" href="<?=ops_e($pm['proof_file'])?>" target="_blank">📎 Proof</a>
                      <?php endif; ?>
                    </td>
                  </tr>
                <?php endforeach; endif; ?>
              </tbody>
            </table>
          </div>
        </div>
      </section>

      <!-- 4. SPECIAL CASES (OWNER CLEARANCE — KENNETH / MONICA) -->
      <section class="ops-view" id="view-special">
        <div class="ops-card">
          <div class="ops-card-head">
            <div><h2 class="ops-card-title">Special Cases — Proceed Without Payment (Owner Clearance)</h2><p class="ops-card-sub">Only Managing Partners (<b>Kenneth Castillo</b> or <b>Monica Castillo</b>) can approve proceeding without initial payment</p></div>
          </div>
          <div class="ops-table-wrap">
            <table class="ops-table">
              <thead><tr><th>SOA / Client</th><th>Service</th><th>Fee</th><th>Special Case Note</th><th>Status / Approved By</th><th>Owner Decision</th></tr></thead>
              <tbody>
                <?php if (empty($specialRows)): ?>
                  <tr><td colspan="6" style="text-align:center;padding:24px;color:#64748b;">No special case clearance requests yet.</td></tr>
                <?php else: foreach ($specialRows as $sp): ?>
                  <tr data-search="<?=ops_e($sp['soa_no'].' '.$sp['client_name'].' '.$sp['special_case_note'])?>">
                    <td><b><?=ops_e($sp['client_name'])?></b><br><small style="color:#64748b;"><?=ops_e($sp['soa_no'])?></small></td>
                    <td><?=bill_svc_pill($sp['service_line'])?></td>
                    <td><b>₱<?=number_format((float)$sp['total_fee'], 2)?></b></td>
                    <td style="max-width:300px;font-size:12px;color:#334155;"><?=ops_e($sp['special_case_note'] ?: 'Owner DP Waiver')?></td>
                    <td>
                      <span class="pill <?=$sp['payment_status']==='For Owner Approval'?'pill-purple':'pill-green'?>"><?=ops_e($sp['payment_status'])?></span>
                      <?php if (!empty($sp['owner_approved_by'])): ?><div style="font-size:11px;color:#15803d;font-weight:700;margin-top:2px;">✓ <?=ops_e($sp['owner_approved_by'])?></div><?php endif; ?>
                    </td>
                    <td style="white-space:nowrap;">
                      <?php if ($sp['payment_status'] === 'For Owner Approval' && $isOwner): ?>
                        <button type="button" class="ops-btn ops-btn-green ops-btn-sm" onclick="decideSpecial(<?=(int)$sp['id']?>, 'Approved')">✓ Approve &amp; Dispatch</button>
                        <button type="button" class="ops-btn ops-btn-red ops-btn-sm" onclick="decideSpecial(<?=(int)$sp['id']?>, 'Rejected')">Reject</button>
                      <?php elseif ($sp['payment_status'] === 'For Owner Approval'): ?>
                        <span style="font-size:11.5px;color:#6d28d9;font-weight:700;">Awaiting Kenneth / Monica</span>
                      <?php else: ?>
                        <span class="pill pill-green">✓ Cleared</span>
                      <?php endif; ?>
                    </td>
                  </tr>
                <?php endforeach; endif; ?>
              </tbody>
            </table>
          </div>
        </div>
      </section>

      <!-- 5. BILLING REPORTS (WITH SECONDARY MENU TARGETS & CSV EXPORTS) -->
      <section class="ops-view" id="view-reports">
        <div class="ops-card">
          <div class="ops-card-head">
            <div><h2 class="ops-card-title">Billing &amp; Collection Reports Center</h2><p class="ops-card-sub">Export clean CSV reports for accounting reconciliation &amp; management review</p></div>
            <div style="display:flex;gap:8px;flex-wrap:wrap;">
              <a class="ops-btn ops-btn-primary" href="billing_api.php?action=export_collections_csv">⬇ Collections &amp; OR CSV</a>
              <a class="ops-btn ops-btn-sky" href="billing_api.php?action=export_aging_csv">⬇ AR Aging CSV</a>
              <a class="ops-btn ops-btn-sec" href="billing_api.php?action=export_soa_register_csv">⬇ Full SOA Register CSV</a>
            </div>
          </div>
        </div>

        <div id="rep-service" class="ops-card">
          <div class="ops-card-head"><div><h2 class="ops-card-title">Revenue &amp; Collection by Service Line</h2><p class="ops-card-sub">Breakdown across Audit, Tax Department, and Monthly retainers</p></div></div>
          <div class="ops-table-wrap">
            <table class="ops-table">
              <thead><tr><th>Service Line</th><th>Total SOAs</th><th>Total Billed</th><th>Total Collected</th><th>Open Balance</th><th>Collection Rate</th></tr></thead>
              <tbody>
                <?php foreach ($svcReport as $sn => $sr):
                  $sBal = max(0, $sr['billed'] - $sr['collected']);
                  $sRate = $sr['billed'] > 0 ? round(($sr['collected'] / $sr['billed']) * 100, 1) : 0;
                ?>
                  <tr>
                    <td><?=bill_svc_pill($sn)?></td>
                    <td><b><?=$sr['cnt']?></b></td>
                    <td>₱<?=number_format($sr['billed'], 2)?></td>
                    <td style="color:#15803d;font-weight:700;">₱<?=number_format($sr['collected'], 2)?></td>
                    <td style="color:#b91c1c;font-weight:700;">₱<?=number_format($sBal, 2)?></td>
                    <td><b><?=$sRate?>%</b></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>

        <div id="rep-aging" class="ops-card">
          <div class="ops-card-head"><div><h2 class="ops-card-title">AR Aging Summary Report</h2><p class="ops-card-sub">Open receivables grouped by days past due date</p></div></div>
          <div class="ops-table-wrap">
            <table class="ops-table">
              <thead><tr><th>Aging Bucket</th><th>Accounts</th><th>Receivable Amount</th><th>Action</th></tr></thead>
              <tbody>
                <tr><td><span class="pill pill-normal">Current (Not Yet Due)</span></td><td><b><?=$agingCnt['current']?></b></td><td><b>₱<?=number_format($aging['current'], 2)?></b></td><td><button type="button" class="ops-btn ops-btn-sec ops-btn-sm" onclick="jumpToQueue('', 'CURRENT')">View Accounts →</button></td></tr>
                <tr><td><span class="pill pill-topass">1–30 Days Overdue</span></td><td><b><?=$agingCnt['d1_30']?></b></td><td><b>₱<?=number_format($aging['d1_30'], 2)?></b></td><td><button type="button" class="ops-btn ops-btn-sec ops-btn-sm" onclick="jumpToQueue('', 'D1_30')">View Accounts →</button></td></tr>
                <tr><td><span class="pill pill-tax">31–60 Days Overdue</span></td><td><b><?=$agingCnt['d31_60']?></b></td><td><b>₱<?=number_format($aging['d31_60'], 2)?></b></td><td><button type="button" class="ops-btn ops-btn-sec ops-btn-sm" onclick="jumpToQueue('', 'D31_60')">View Accounts →</button></td></tr>
                <tr><td><span class="pill pill-urgent">60+ Days Overdue</span></td><td><b><?=$agingCnt['d60_plus']?></b></td><td><b>₱<?=number_format($aging['d60_plus'], 2)?></b></td><td><button type="button" class="ops-btn ops-btn-sec ops-btn-sm" onclick="jumpToQueue('', 'D60_PLUS')">View Accounts →</button></td></tr>
              </tbody>
            </table>
          </div>
        </div>

        <div id="rep-modes" class="ops-card">
          <div class="ops-card-head"><div><h2 class="ops-card-title">Collections by Payment Mode</h2><p class="ops-card-sub">Reconciliation summary for Bank Transfer, GCash/Maya, Check &amp; Cash</p></div></div>
          <div class="ops-table-wrap">
            <table class="ops-table">
              <thead><tr><th>Payment Mode</th><th>Transactions</th><th>Total Collected</th></tr></thead>
              <tbody>
                <?php if (empty($modeReport)): ?>
                  <tr><td colspan="3" style="text-align:center;padding:18px;color:#64748b;">No collections recorded yet.</td></tr>
                <?php else: foreach ($modeReport as $mName => $mr): ?>
                  <tr><td><b><?=ops_e($mName)?></b></td><td><?=$mr['cnt']?></td><td style="font-weight:800;color:#15803d;">₱<?=number_format($mr['amt'], 2)?></td></tr>
                <?php endforeach; endif; ?>
              </tbody>
            </table>
          </div>
        </div>
      </section>

    </main>
  </div>
</div>

<!-- MODALS -->
<div class="ops-modal-bg" id="payModal">
  <div class="ops-modal">
    <div class="ops-modal-head"><h3 id="payTitle">Record Payment</h3><button type="button" class="ops-modal-close" onclick="closeModal('payModal')">&times;</button></div>
    <form id="payForm" enctype="multipart/form-data">
      <input type="hidden" name="billing_id" value="">
      <div class="ops-modal-body ops-form-grid">
        <div class="ops-field full">
          <div id="payDueBanner" style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;padding:8px 12px;font-size:12px;color:#334155;margin-bottom:4px;"></div>
          <label>Quick Select Payment Option</label>
          <div style="display:flex;gap:8px;flex-wrap:wrap;">
            <button type="button" class="ops-btn ops-btn-sky ops-btn-sm" id="bPay50">50% Down Payment</button>
            <button type="button" class="ops-btn ops-btn-green ops-btn-sm" id="bPay100">100% Full Balance</button>
          </div>
        </div>
        <div class="ops-field"><label>Amount Received (₱) *</label><input type="number" step="0.01" min="1" name="amount_paid" required></div>
        <div class="ops-field"><label>Payment Date *</label><input type="date" name="payment_date" value="<?=date('Y-m-d')?>" required></div>
        <div class="ops-field"><label>Payment Mode *</label><select name="payment_mode"><option>Bank Transfer</option><option>GCash / Maya</option><option>Check</option><option>Cash</option></select></div>
        <div class="ops-field"><label>Official Receipt / Ref No. *</label><input type="text" name="or_reference" placeholder="e.g. OR-2026-0901" required></div>
        <div class="ops-field full">
          <label>📎 Attach Proof of Payment (Deposit Slip / Bank Screenshot / PDF — auto-saved to Client Documents)</label>
          <input type="file" name="proof_file" accept=".pdf,.png,.jpg,.jpeg,.webp">
        </div>
        <div class="ops-field full"><label>Remarks (Optional)</label><input type="text" name="remarks" placeholder="Bank name / deposit notes"></div>
      </div>
      <div class="ops-modal-foot"><button type="button" class="ops-btn ops-btn-sec" onclick="closeModal('payModal')">Cancel</button><button type="submit" class="ops-btn ops-btn-green">Confirm Payment &amp; Generate OR</button></div>
    </form>
  </div>
</div>

<div class="ops-modal-bg" id="soaModal">
  <div class="ops-modal">
    <div class="ops-modal-head"><h3 id="soaTitle">Edit / Issue SOA</h3><button type="button" class="ops-modal-close" onclick="closeModal('soaModal')">&times;</button></div>
    <form id="soaForm">
      <input type="hidden" name="billing_id" value="">
      <div class="ops-modal-body ops-form-grid">
        <div class="ops-field"><label>Total Fee (₱) *</label><input type="number" step="0.01" min="0" name="total_fee" required></div>
        <div class="ops-field"><label>Due / Target Payment Date *</label><input type="date" name="due_date" required></div>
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
      <div class="ops-modal-foot"><button type="button" class="ops-btn ops-btn-sec" onclick="closeModal('soaModal')">Cancel</button><button type="submit" class="ops-btn ops-btn-primary">Save SOA</button></div>
    </form>
  </div>
</div>

<div class="ops-modal-bg" id="spModal">
  <div class="ops-modal">
    <div class="ops-modal-head"><h3 id="spTitle">Special Case — Owner Approval</h3><button type="button" class="ops-modal-close" onclick="closeModal('spModal')">&times;</button></div>
    <form id="spForm">
      <input type="hidden" name="billing_id" value="">
      <div class="ops-modal-body ops-form-grid">
        <div class="ops-field full"><label>Reason &amp; Client Payment Commitment Note (For Kenneth / Monica) *</label><textarea name="special_case_note" rows="3" required placeholder="Explain why service must proceed before payment &amp; when client will settle..."></textarea></div>
      </div>
      <div class="ops-modal-foot"><button type="button" class="ops-btn ops-btn-sec" onclick="closeModal('spModal')">Cancel</button><button type="submit" class="ops-btn ops-btn-amber">Submit for Owner Approval →</button></div>
    </form>
  </div>
</div>

<div class="ops-modal-bg" id="sendSoaModal">
  <div class="ops-modal">
    <div class="ops-modal-head"><h3 id="sendSoaTitle">Send SOA via Email</h3><button type="button" class="ops-modal-close" onclick="closeModal('sendSoaModal')">&times;</button></div>
    <form id="sendSoaForm">
      <input type="hidden" name="billing_id" value="">
      <div class="ops-modal-body ops-form-grid">
        <div class="ops-field full"><div id="sendSoaSummary" style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;padding:10px 12px;font-size:12px;color:#334155;"></div></div>
        <div class="ops-field full"><label>Recipient Email (From Client Profile — auto-saved if updated) *</label><input type="email" name="to_email" required placeholder="client@company.com"></div>
        <div class="ops-field full"><label>Email Subject *</label><input type="text" name="subject" required></div>
        <div class="ops-field"><label>Payment Terms</label>
          <select name="payment_terms">
            <option>50% DP / 50% Upon Delivery</option>
            <option>100% Full Payment Upon Engagement</option>
            <option>Monthly Retainer (Due every 15th)</option>
            <option>Net 15 Days</option>
            <option>Net 30 Days</option>
          </select>
        </div>
        <div class="ops-field"><label>Due / Target Date</label><input type="date" name="due_date" required></div>
        <div class="ops-field full"><label>Optional Message / Payment Instructions</label><textarea name="custom_note" rows="2" placeholder="e.g. Kindly settle 50% Down Payment to proceed with onboarding..."></textarea></div>
      </div>
      <div class="ops-modal-foot"><button type="button" class="ops-btn ops-btn-sec" onclick="closeModal('sendSoaModal')">Cancel</button><button type="submit" class="ops-btn ops-btn-primary">✉ Send SOA Email Now</button></div>
    </form>
  </div>
</div>

<div id="opsToast"></div>

<script>
const BILL_CSRF = <?=json_encode($csrf)?>;
let activeQueueBucket = '';

function toast(msg, err = false) {
  const el = document.getElementById('opsToast');
  el.textContent = msg;
  el.style.background = err ? '#991B1B' : '#0F172A';
  el.style.display = 'block';
  clearTimeout(el._t);
  el._t = setTimeout(() => { el.style.display = 'none'; }, 3800);
}
async function billPost(action, fdOrObj) {
  const fd = fdOrObj instanceof FormData ? fdOrObj : new FormData();
  if (!(fdOrObj instanceof FormData)) Object.entries(fdOrObj || {}).forEach(([k, v]) => fd.append(k, String(v)));
  fd.set('action', action);
  const res = await fetch('billing_api.php', { method: 'POST', headers: { 'X-CSRF-Token': BILL_CSRF, 'X-Requested-With': 'XMLHttpRequest' }, body: fd, credentials: 'same-origin' });
  const d = await res.json();
  if (!res.ok || !d.ok) throw new Error(d.error || 'Request failed');
  return d;
}
function openBillSidebar() { document.getElementById('billSidebar').classList.add('open'); document.getElementById('billBackdrop').classList.add('open'); }
function closeBillSidebar() { document.getElementById('billSidebar').classList.remove('open'); document.getElementById('billBackdrop').classList.remove('open'); }
function openModal(id) { document.getElementById(id)?.classList.add('open'); }
function closeModal(id) { document.getElementById(id)?.classList.remove('open'); }

const BILL_SEARCH_HINTS = {
  'view-overview':    'Search billing overview, clients, statuses...',
  'view-queue':       'Search SOA, client, service, status, OR...',
  'view-collections': 'Search OR ref, client, payment mode, date...',
  'view-special':     'Search special cases, client, owner note...',
  'view-reports':     'Search service lines, aging buckets, modes...'
};

function getBillSearchTokens() {
  const raw = (document.getElementById('billGlobalSearch')?.value || '').trim().toLowerCase();
  return raw ? raw.split(/\s+/).filter(Boolean) : [];
}
function billRowMatchesTokens(tr, tokens) {
  if (!tokens.length) return true;
  const hay = ((tr.getAttribute('data-search') || '') + ' ' + (tr.textContent || '')).toLowerCase();
  return tokens.every(t => hay.includes(t));
}

function runBillIntelligentSearch() {
  const inp = document.getElementById('billGlobalSearch');
  const cntEl = document.getElementById('billSearchCount');
  const clrEl = document.getElementById('billSearchClear');
  const activeView = document.querySelector('.ops-view.active');
  if (!inp || !activeView) return;
  const tokens = getBillSearchTokens();
  if (clrEl) clrEl.style.display = tokens.length ? 'inline-flex' : 'none';

  let matched = 0;
  if (activeView.id === 'view-queue') {
    applyQueueFilters();
    document.querySelectorAll('#billQueueTable tbody tr[data-qbucket]').forEach(tr => {
      if (tr.style.display !== 'none') matched++;
    });
  } else {
    activeView.querySelectorAll('tbody tr').forEach(tr => {
      if (tr.querySelector('td[colspan]')) return;
      const ok = billRowMatchesTokens(tr, tokens);
      tr.style.display = ok ? '' : 'none';
      if (ok) matched++;
    });
  }

  if (cntEl) {
    if (tokens.length) {
      cntEl.textContent = `${matched} match${matched === 1 ? '' : 'es'}`;
      cntEl.style.display = 'inline-block';
    } else {
      cntEl.style.display = 'none';
    }
  }
}

function switchBillTab(id) {
  const sec = document.getElementById(id);
  if (!sec) return;
  document.querySelectorAll('.ops-view').forEach(v => v.classList.remove('active'));
  sec.classList.add('active');
  document.querySelectorAll('.ops-nav-item[data-view]').forEach(b => b.classList.toggle('active', b.getAttribute('data-view') === id));
  const btn = document.querySelector(`.ops-nav-item[data-view="${id}"]`);
  if (btn) {
    document.getElementById('billTopTitle').textContent = btn.getAttribute('data-title') || 'KMC Billing';
    document.getElementById('billTopSub').textContent = btn.getAttribute('data-sub') || '';
  }
  const sInp = document.getElementById('billGlobalSearch');
  if (sInp) {
    sInp.value = '';
    sInp.placeholder = BILL_SEARCH_HINTS[id] || 'Smart search billing...';
    runBillIntelligentSearch();
  }
  try { history.replaceState(null, '', '#' + id); } catch (e) {}
  closeBillSidebar();
}
document.querySelectorAll('.ops-nav-item[data-view]').forEach(b => b.addEventListener('click', () => switchBillTab(b.getAttribute('data-view'))));
const h = (location.hash || '').replace('#', '');
if (h && document.getElementById(h)) switchBillTab(h);

function toggleReportsSubmenu(forceOpen = null) {
  const sub = document.getElementById('billReportsSubmenu');
  const caret = document.getElementById('billReportsCaret');
  if (!sub) return;
  const isOpen = sub.style.display !== 'none';
  const nextOpen = (forceOpen !== null) ? !!forceOpen : !isOpen;
  sub.style.display = nextOpen ? 'block' : 'none';
  if (caret) caret.textContent = nextOpen ? '▾' : '▸';
}

function openBillingReport(sectionId) {
  toggleReportsSubmenu(true);
  switchBillTab('view-reports');
  setTimeout(() => document.getElementById(sectionId)?.scrollIntoView({ behavior: 'smooth', block: 'start' }), 60);
}

function jumpToQueue(bucket, aging) {
  switchBillTab('view-queue');
  activeQueueBucket = bucket || '';
  document.querySelectorAll('#queueFilterPills .qf-btn').forEach(b => {
    const match = (b.getAttribute('data-bucket') || '') === activeQueueBucket;
    b.classList.toggle('ops-btn-primary', match);
    b.classList.toggle('ops-btn-sec', !match);
  });
  const agEl = document.getElementById('qFilterAging');
  if (agEl) agEl.value = aging || '';
  applyQueueFilters();
}

function setQueueBucket(btn, bucket) {
  activeQueueBucket = bucket || '';
  document.querySelectorAll('#queueFilterPills .qf-btn').forEach(b => {
    b.classList.remove('ops-btn-primary');
    b.classList.add('ops-btn-sec');
  });
  if (btn) { btn.classList.remove('ops-btn-sec'); btn.classList.add('ops-btn-primary'); }
  applyQueueFilters();
}

function resetQueueFilters() {
  activeQueueBucket = '';
  document.querySelectorAll('#queueFilterPills .qf-btn').forEach((b, i) => {
    b.classList.toggle('ops-btn-primary', i === 0);
    b.classList.toggle('ops-btn-sec', i !== 0);
  });
  ['qFilterAging', 'qFilterService', 'qFilterFrom', 'qFilterTo', 'billGlobalSearch'].forEach(id => {
    const el = document.getElementById(id);
    if (el) el.value = '';
  });
  applyQueueFilters();
}

function applyQueueFilters() {
  const aging = (document.getElementById('qFilterAging')?.value || '').trim();
  const svc   = (document.getElementById('qFilterService')?.value || '').trim();
  const fromD = (document.getElementById('qFilterFrom')?.value || '').trim();
  const toD   = (document.getElementById('qFilterTo')?.value || '').trim();
  const tokens = getBillSearchTokens();

  let shown = 0;
  document.querySelectorAll('#billQueueTable tbody tr[data-qbucket]').forEach(tr => {
    const okB = !activeQueueBucket || tr.getAttribute('data-qbucket') === activeQueueBucket;
    const okA = !aging || tr.getAttribute('data-aging') === aging;
    const okS = !svc || tr.getAttribute('data-service') === svc;
    const rcv = tr.getAttribute('data-received') || '';
    const okF = !fromD || (rcv && rcv >= fromD);
    const okT = !toD || (rcv && rcv <= toD);
    const okQ = billRowMatchesTokens(tr, tokens);
    const vis = okB && okA && okS && okF && okT && okQ;
    tr.style.display = vis ? '' : 'none';
    if (vis) shown++;
  });
  const cntEl = document.getElementById('queueVisibleCount');
  if (cntEl) cntEl.textContent = String(shown);
}

const billSearchEl = document.getElementById('billGlobalSearch');
if (billSearchEl) {
  billSearchEl.addEventListener('input', runBillIntelligentSearch);
  billSearchEl.addEventListener('keydown', (e) => {
    if (e.key === 'Escape' && billSearchEl.value) {
      billSearchEl.value = '';
      runBillIntelligentSearch();
    }
  });
}
document.getElementById('billSearchClear')?.addEventListener('click', () => {
  if (billSearchEl) {
    billSearchEl.value = '';
    runBillIntelligentSearch();
    billSearchEl.focus();
  }
});

// Powerful Live-Polling Notification Center (Synced with KMC Operations)
let billNotifTab = 'ALL';
let billMaxNotifId = 0;
let billNotifInitialized = false;
document.querySelectorAll('#billNotifList .ops-notif-row[data-notif-id]').forEach(r => {
  const id = Number(r.getAttribute('data-notif-id') || 0);
  if (id > billMaxNotifId) billMaxNotifId = id;
});

function billEsc(s) {
  return String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
}

async function opsNotifPost(action, obj) {
  const fd = new FormData();
  fd.set('action', action);
  Object.entries(obj || {}).forEach(([k, v]) => {
    if (Array.isArray(v)) v.forEach(item => fd.append(k + '[]', item));
    else if (v !== undefined && v !== null) fd.append(k, String(v));
  });
  const res = await fetch('../KMC_Operations/ops_api.php', {
    method: 'POST',
    headers: { 'X-CSRF-Token': BILL_CSRF, 'X-Requested-With': 'XMLHttpRequest' },
    body: fd,
    credentials: 'same-origin'
  });
  const d = await res.json();
  if (!res.ok || !d.ok) throw new Error(d.error || 'Request failed');
  return d;
}

function applyBillNotifTabFilter() {
  document.querySelectorAll('#billNotifList .ops-notif-row').forEach(r => {
    const isRead = r.getAttribute('data-read') === '1';
    r.style.display = (billNotifTab === 'UNREAD' && isRead) ? 'none' : '';
  });
}

function setBillNotifTab(btn, mode) {
  billNotifTab = mode || 'ALL';
  document.querySelectorAll('#billNotifPanel .ops-notif-tab').forEach(t => t.classList.remove('active'));
  if (btn) btn.classList.add('active');
  applyBillNotifTabFilter();
}

async function handleBillNotifClick(id, targetTab, isRead) {
  if (!isRead && id > 0) {
    try {
      await opsNotifPost('mark_notif_read', { ids: [id] });
      pollBillNotifs();
    } catch (e) {}
  }
  const map = { 'view-billing': 'view-queue', 'view-approvals': 'view-special' };
  const dest = map[targetTab] || 'view-queue';
  switchBillTab(dest);
  document.getElementById('billNotifPanel')?.classList.remove('open');
}

function renderBillNotifs(data) {
  const unread = Number(data.unread_count || 0);
  const badge = document.getElementById('billBellBadge');
  if (badge) { badge.textContent = String(unread); badge.style.display = unread > 0 ? '' : 'none'; }
  const ht = document.getElementById('billNotifHeadTitle');
  if (ht) ht.textContent = `Notifications (${unread} unread)`;
  const tc = document.getElementById('billNotifUnreadTabCnt');
  if (tc) tc.textContent = String(unread);

  const pinned = document.getElementById('billNotifPinned');
  if (pinned) {
    const parts = [];
    const pApp = Number(data.pending_approvals || 0);
    const ov = Number(data.overdue_billing || 0);
    if (pApp > 0) parts.push(`⚡ <b>${pApp} pending approval${pApp>1?'s':''}</b> — <a href="#view-special" onclick="event.preventDefault();switchBillTab('view-special');document.getElementById('billNotifPanel').classList.remove('open');">Review →</a>`);
    if (ov > 0) parts.push(`⏰ <b>${ov} overdue SOA${ov>1?'s':''}</b> — <a href="#view-queue" onclick="event.preventDefault();jumpToQueue('','OVERDUE');document.getElementById('billNotifPanel').classList.remove('open');">View →</a>`);
    pinned.innerHTML = parts.join(' &nbsp;|&nbsp; ');
    pinned.style.display = parts.length ? '' : 'none';
  }

  const list = document.getElementById('billNotifList');
  if (!list) return;
  const checkedIds = new Set(Array.from(document.querySelectorAll('.bill-notif-chk:checked')).map(c => Number(c.value)));
  const items = data.items || [];
  if (!items.length) {
    list.innerHTML = '<div style="padding:18px;text-align:center;font-size:12.5px;color:#64748b;">No notifications yet.</div>';
    return;
  }

  let newestUnread = null;
  items.forEach(it => {
    const id = Number(it.id || 0);
    if (billNotifInitialized && id > billMaxNotifId && !it.is_read && !newestUnread) newestUnread = it;
    if (id > billMaxNotifId) billMaxNotifId = id;
  });
  billNotifInitialized = true;
  if (newestUnread) toast(`🔔 ${newestUnread.title}: ${newestUnread.message}`);

  list.innerHTML = items.map(nf => {
    const isR = Number(nf.is_read || 0) === 1;
    const chk = checkedIds.has(Number(nf.id)) ? 'checked' : '';
    return `<div class="ops-notif-row ${isR ? '' : 'unread'}" data-notif-id="${nf.id}" data-read="${isR ? '1' : '0'}" onclick="handleBillNotifClick(${nf.id}, '${billEsc(nf.target_tab || '')}', ${isR ? 1 : 0})">
      <input type="checkbox" class="bill-notif-chk" value="${nf.id}" ${chk} onclick="event.stopPropagation();" style="margin-top:3px;">
      <div style="flex:1;min-width:0;">
        <div style="font-size:12px;font-weight:${isR ? '600' : '800'};color:#0f172a;">${billEsc(nf.title)}</div>
        <div style="font-size:11.5px;color:#475569;margin-top:2px;">${billEsc(nf.message)}</div>
        <div style="font-size:10.5px;color:#94a3b8;margin-top:2px;">${billEsc(nf.time_label || '')}${isR ? '' : ' · <b style="color:#1d4ed8;">Unread</b>'}</div>
      </div>
    </div>`;
  }).join('');
  applyBillNotifTabFilter();
}

async function pollBillNotifs() {
  try {
    const res = await fetch('../KMC_Operations/ops_api.php?action=poll_notifications', { credentials: 'same-origin' });
    if (!res.ok) return;
    const d = await res.json();
    if (d.ok) renderBillNotifs(d);
  } catch (e) {}
}

document.getElementById('billNotifBtn')?.addEventListener('click', (e) => {
  e.stopPropagation();
  const panel = document.getElementById('billNotifPanel');
  const willOpen = !panel?.classList.contains('open');
  panel?.classList.toggle('open');
  if (willOpen) pollBillNotifs();
});
document.addEventListener('click', (e) => {
  if (!document.getElementById('billNotifWrap')?.contains(e.target)) document.getElementById('billNotifPanel')?.classList.remove('open');
});
document.getElementById('billNotifCheckAll')?.addEventListener('change', function () {
  document.querySelectorAll('#billNotifList .ops-notif-row').forEach(r => {
    if (r.style.display !== 'none') {
      const c = r.querySelector('.bill-notif-chk');
      if (c) c.checked = this.checked;
    }
  });
});
document.getElementById('billNotifMarkSelected')?.addEventListener('click', async () => {
  const ids = Array.from(document.querySelectorAll('.bill-notif-chk:checked')).map(c => c.value);
  if (!ids.length) { toast('Select at least one notification first.', true); return; }
  try {
    await opsNotifPost('mark_notif_read', { ids });
    const ca = document.getElementById('billNotifCheckAll'); if (ca) ca.checked = false;
    toast('Selected notifications marked as read.');
    await pollBillNotifs();
  } catch (e) { toast(e.message, true); }
});
document.getElementById('billNotifMarkAll')?.addEventListener('click', async () => {
  try {
    await opsNotifPost('mark_all_notifs_read', {});
    const ca = document.getElementById('billNotifCheckAll'); if (ca) ca.checked = false;
    toast('All notifications marked as read.');
    await pollBillNotifs();
  } catch (e) { toast(e.message, true); }
});
setTimeout(pollBillNotifs, 3500);
setInterval(() => { if (!document.hidden) pollBillNotifs(); }, 25000);

function openPayModal(id, soaNo, total, dpHalf, bal, dueDate) {
  const f = document.getElementById('payForm');
  f.reset();
  f.querySelector('[name="billing_id"]').value = id;
  const inp = f.querySelector('[name="amount_paid"]');
  inp.value = Number(bal || total || 0).toFixed(2);
  document.getElementById('payTitle').textContent = `Record Payment — ${soaNo}`;
  document.getElementById('payDueBanner').innerHTML =
    `<b>Target / Due Date:</b> ${dueDate || 'Not set'} · <b>Total Fee:</b> ₱${Number(total||0).toLocaleString('en-PH',{minimumFractionDigits:2})} · <b>Open Balance:</b> <b style="color:#b91c1c;">₱${Number(bal||0).toLocaleString('en-PH',{minimumFractionDigits:2})}</b>`;
  const b50 = document.getElementById('bPay50');
  const b100 = document.getElementById('bPay100');
  b50.textContent = `50% Down Payment (₱${Number(dpHalf).toLocaleString('en-PH',{minimumFractionDigits:2})})`;
  b50.onclick = () => { inp.value = Number(dpHalf).toFixed(2); };
  b100.textContent = `100% Full Balance (₱${Number(bal).toLocaleString('en-PH',{minimumFractionDigits:2})})`;
  b100.onclick = () => { inp.value = Number(bal).toFixed(2); };
  openModal('payModal');
}
document.getElementById('payForm').addEventListener('submit', async (e) => {
  e.preventDefault();
  try { const d = await billPost('record_payment', new FormData(e.target)); toast(d.message); setTimeout(() => location.reload(), 650); } catch (err) { toast(err.message, true); }
});

function openSoaModal(s) {
  const f = document.getElementById('soaForm');
  f.reset();
  f.querySelector('[name="billing_id"]').value = s.id;
  f.querySelector('[name="total_fee"]').value = Number(s.total_fee || 0).toFixed(2);
  f.querySelector('[name="due_date"]').value = s.due_date || new Date(Date.now() + 7*86400000).toISOString().slice(0,10);
  if (s.payment_terms) f.querySelector('[name="payment_terms"]').value = s.payment_terms;
  document.getElementById('soaTitle').textContent = `Edit / Issue SOA — ${s.soa_no}`;
  openModal('soaModal');
}
document.getElementById('soaForm').addEventListener('submit', async (e) => {
  e.preventDefault();
  try { const d = await billPost('issue_soa', new FormData(e.target)); toast(d.message); setTimeout(() => location.reload(), 600); } catch (err) { toast(err.message, true); }
});

function openSpModal(id, soaNo, clientName) {
  const f = document.getElementById('spForm');
  f.reset();
  f.querySelector('[name="billing_id"]').value = id;
  document.getElementById('spTitle').textContent = `Special Case — ${clientName} (${soaNo})`;
  openModal('spModal');
}
document.getElementById('spForm').addEventListener('submit', async (e) => {
  e.preventDefault();
  try { const d = await billPost('request_owner_clearance', new FormData(e.target)); toast(d.message); setTimeout(() => location.reload(), 650); } catch (err) { toast(err.message, true); }
});

function openSendSoaModal(s) {
  const f = document.getElementById('sendSoaForm');
  f.reset();
  f.querySelector('[name="billing_id"]').value = s.id;
  f.querySelector('[name="to_email"]').value = s.soa_sent_to || s.contact_email || '';
  const isBalRem = Number(s.amount_paid || 0) > 0 && Number(s.balance || 0) > 0;
  f.querySelector('[name="subject"]').value = isBalRem
    ? `Balance Payment Reminder (${s.soa_no}) — ${s.client_name} | K.M. Castillo`
    : `Statement of Account (${s.soa_no}) — ${s.client_name} | K.M. Castillo`;
  f.querySelector('[name="due_date"]').value = s.due_date || new Date(Date.now() + 7*86400000).toISOString().slice(0,10);
  if (s.payment_terms) f.querySelector('[name="payment_terms"]').value = s.payment_terms;
  document.getElementById('sendSoaTitle').textContent = (isBalRem ? 'Send Balance Reminder — ' : 'Send SOA via Email — ') + s.soa_no;
  document.getElementById('sendSoaSummary').innerHTML =
    `<b>${s.client_name}</b> · ${s.service_line}<br>` +
    `Total Fee: <b>₱${Number(s.total_fee||0).toLocaleString('en-PH',{minimumFractionDigits:2})}</b> · ` +
    `Paid: <b style="color:#15803d;">₱${Number(s.amount_paid||0).toLocaleString('en-PH',{minimumFractionDigits:2})}</b> · ` +
    `Balance Due: <b style="color:#b91c1c;">₱${Number(s.balance||0).toLocaleString('en-PH',{minimumFractionDigits:2})}</b>`;
  openModal('sendSoaModal');
}
document.getElementById('sendSoaForm').addEventListener('submit', async (e) => {
  e.preventDefault();
  try { const d = await billPost('send_soa_email', new FormData(e.target)); toast(d.message); setTimeout(() => location.reload(), 650); } catch (err) { toast(err.message, true); }
});

async function decideSpecial(billId, decision) {
  const remarks = prompt(`Remarks for marking Special Case as "${decision}" (optional):`, '');
  if (remarks === null) return;
  try { const d = await billPost('decide_special_case', { billing_id: billId, decision, remarks }); toast(d.message); setTimeout(() => location.reload(), 650); } catch (err) { toast(err.message, true); }
}
</script>
</body>
</html>
