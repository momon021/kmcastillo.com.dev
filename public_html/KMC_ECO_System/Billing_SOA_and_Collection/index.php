<?php
declare(strict_types=1);
require_once __DIR__ . '/../shared/workflow_actions.php';
require_once __DIR__ . '/soa_pdf.php';
require_once __DIR__ . '/smtp_mailer.php';

$me = kmc_require_system_login('billing');
$flash = kmc_handle_workflow_post('billing', $me);
$state = kmc_get_state();

// Ensure default SOA list includes the exact 243013 HAZEL DAYAO CONEJOS record from the attached PDF
if (empty($state['soas'])) {
    $state['soas'] = [
        kmc_get_soa_record('243013')
    ];
    kmc_save_state($state);
}

// Handle creating/saving a custom Statement of Account (SOA)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['billing_action'] ?? '') === 'create_soa') {
    $soaNo = trim((string)($_POST['soa_no'] ?? '')) ?: (string)rand(243014, 243999);
    $clientName = strtoupper(trim((string)($_POST['client_name'] ?? 'HAZEL DAYAO CONEJOS')));
    $clientEmail = trim((string)($_POST['client_email'] ?? ''));
    $dateRaw = (string)($_POST['soa_date'] ?? date('Y-m-d'));
    $dueRaw = (string)($_POST['due_date'] ?? $dateRaw);
    $dateFmt = date('m/d/Y', strtotime($dateRaw));
    $dueFmt = date('m/d/Y', strtotime($dueRaw));
    $terms = trim((string)($_POST['terms'] ?? 'Due on receipt'));

    $types = $_POST['item_type'] ?? [];
    $descs = $_POST['item_desc'] ?? [];
    $rates = $_POST['item_rate'] ?? [];
    $items = [];
    foreach ($descs as $idx => $d) {
        $dClean = trim((string)$d);
        if ($dClean === '') continue;
        $r = (float)($rates[$idx] ?? 0);
        $items[] = [
            'type' => trim((string)($types[$idx] ?? 'Professional fee-Special')),
            'description' => $dClean,
            'rate' => $r,
            'amount' => $r,
        ];
    }
    if (empty($items)) {
        $items[] = [
            'type' => 'Professional fee-Special',
            'description' => 'Professional fee for Accounting & Tax Services',
            'rate' => 10000.00,
            'amount' => 10000.00,
        ];
    }

    $newSoa = [
        'soa_no' => $soaNo,
        'eng_id' => trim((string)($_POST['eng_id'] ?? '')),
        'client_name' => $clientName,
        'client_email' => $clientEmail,
        'date' => $dateFmt,
        'terms' => $terms,
        'due_date' => $dueFmt,
        'items' => $items,
    ];

    // Replace if same soa_no exists, otherwise unshift
    $replaced = false;
    foreach ($state['soas'] as &$existing) {
        if ((string)$existing['soa_no'] === $soaNo) {
            $existing = $newSoa;
            $replaced = true;
            break;
        }
    }
    unset($existing);
    if (!$replaced) {
        array_unshift($state['soas'], $newSoa);
    }
    kmc_save_state($state);
    $flash = "Statement of Account #{$soaNo} for {$clientName} saved and PDF generated!";
}

// Handle sending SOA email via SMTP
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['billing_action'] ?? '') === 'send_soa_email') {
    $soaNo = trim((string)($_POST['soa_no'] ?? '243013'));
    $toEmail = trim((string)($_POST['to_email'] ?? ''));
    $subject = trim((string)($_POST['subject'] ?? 'Your Latest Invoice - KM Castillo Tax and Accounting Services'));
    $bodyText = trim((string)($_POST['body_text'] ?? ''));

    // Save SMTP config if updated
    $smtpCfg = [
        'host' => trim((string)($_POST['smtp_host'] ?? ($state['smtp']['host'] ?? 'smtp.gmail.com'))),
        'port' => (int)($_POST['smtp_port'] ?? ($state['smtp']['port'] ?? 587)),
        'username' => trim((string)($_POST['smtp_user'] ?? ($state['smtp']['username'] ?? 'admin@kmcastillo.com'))),
        'password' => trim((string)($_POST['smtp_pass'] ?? ($state['smtp']['password'] ?? ''))),
        'from_name' => 'KM CASTILLO TAX AND ACCOUNTING SERVICES',
    ];
    $state['smtp'] = $smtpCfg;
    kmc_save_state($state);

    $soa = kmc_get_soa_record($soaNo);
    $soaHtml = kmc_render_soa_document_html($soa, true);
    $htmlEmail = '<div style="font-family:Arial,sans-serif;max-width:800px;margin:0 auto;color:#111;">'
        . '<div style="padding:18px 0;white-space:pre-line;font-size:14px;line-height:1.5;">' . nl2br(htmlspecialchars($bodyText)) . '</div>'
        . '<hr style="border:none;border-top:1px solid #e2e8f0;margin:16px 0;">'
        . $soaHtml
        . '</div>';

    $pdfBin = kmc_generate_soa_pdf_binary($soa);
    $safeClient = preg_replace('/[^A-Z0-9]+/', '_', strtoupper((string)$soa['client_name']));
    $pdfName = "SOA_{$soa['soa_no']}_{$safeClient}.pdf";

    $res = kmc_send_smtp_email($smtpCfg, $toEmail, $subject, $htmlEmail, $bodyText, $pdfName, $pdfBin);
    if (!empty($res['ok'])) {
        $flash = $res['message'];
    } else {
        $flash = 'SMTP Warning: ' . ($res['error'] ?? 'Unable to send email.');
    }
}

$activeSoaId = (string)($_GET['soa'] ?? ($state['soas'][0]['soa_no'] ?? '243013'));
$activeSoa = kmc_get_soa_record($activeSoaId);
$smtpSaved = $state['smtp'] ?? ['host' => 'smtp.gmail.com', 'port' => 587, 'username' => 'admin@kmcastillo.com', 'password' => ''];

// Fetch live HRIS profile photo for unified sidebar/topbar avatar
$billingHrisPhoto = '';
try {
    if (function_exists('kmc_pdo')) {
        $bPdo = kmc_pdo();
        if ($bPdo instanceof PDO) {
            $bEmail = strtolower(trim((string)($me['email'] ?? '')));
            $bCode  = strtoupper(trim((string)($me['code'] ?? '')));
            $stBp = $bPdo->prepare('SELECT id, profile_picture FROM employees WHERE (LOWER(email) = ? AND ? != "") OR (UPPER(employee_code) = ? AND ? != "") LIMIT 1');
            $stBp->execute([$bEmail, $bEmail, $bCode, $bCode]);
            $bpRow = $stBp->fetch();
            if ($bpRow && !empty($bpRow['profile_picture'])) {
                $billingHrisPhoto = '../Human%20Resources%20Information%20System/profile-photo.php?id=' . (int)$bpRow['id'] . '&v=' . urlencode((string)$bpRow['profile_picture']);
            }
        }
    }
} catch (Throwable $eBp) {}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <title>Billing, SOA &amp; Collection | KM Castillo ECOSYSTEM</title>
  <link rel="stylesheet" href="assets/style.css">
  <link rel="stylesheet" href="assets/billing-shell.css?v=3">
  <link rel="stylesheet" href="ledgerline/kmc-theme.css">
</head>
<body>
<div class="app-layout">

  <aside class="sidebar" id="appSidebar">
    <div class="sidebar-header">
      <a class="logo-wrap" href="index.php" title="KM Castillo ECOSYSTEM">
        <img src="assets/images/KenLogo_white.png" alt="KM Castillo Logo">
        <div class="logo-text"><b>KMC ECOSYSTEM</b><small>KMC BILLING</small></div>
      </a>
      <button type="button" class="mobile-close-btn" id="sidebarCloseBtn" aria-label="Close menu">&times;</button>
    </div>

    <nav class="nav-links" aria-label="Billing navigation">
      <button type="button" class="nav-link-item active" data-view="view-soa-builder" aria-current="page">
        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8l-6-6zm1 17H7v-2h8v2zm2-4H7v-2h10v2zm-4-6V3.5L18.5 9H13z"/></svg>
        <span>Create SOA PDF &amp; Send Email</span>
      </button>
      <button type="button" class="nav-link-item" data-view="view-soa">
        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20zm-2 15-5-5 1.41-1.41L10 14.17l7.59-7.58L19 8l-9 9z"/></svg>
        <span>Payment Clearance</span>
      </button>
      <button type="button" class="nav-link-item" data-view="view-collection">
        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 13h4v8H3zm7-5h4v13h-4zm7-5h4v18h-4z"/></svg>
        <span>Aging of Receivables (Jash &amp; Sheila)</span>
      </button>
      <button type="button" class="nav-link-item" data-view="view-ledgerline">
        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M19 3H5a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V5a2 2 0 0 0-2-2zM7 7h10v2H7zm0 4h10v2H7zm0 4h7v2H7z"/></svg>
        <span>Customer Invoices &amp; Supplier Bills</span>
      </button>
      <button type="button" class="nav-link-item" data-view="view-disbursement">
        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 10v7h3v-7H4zm6 0v7h3v-7h-3zM2 22h19v-3H2v3zm14-12v7h3v-7h-3zm-4.5-9L2 6v2h19V6l-9.5-5z"/></svg>
        <span>Disbursement Team (Ace &amp; Kayla)</span>
      </button>
      <div class="nav-section-label">Connected Systems</div>
      <a class="nav-link-item" href="../Human%20Resources%20Information%20System/portal_select.php" style="color:#10b981;font-weight:700;">
        <svg viewBox="0 0 24 24" style="fill:#10b981;" aria-hidden="true"><path d="M6.99 11 3 15l3.99 4v-3H14v-2H6.99zm14.01-2-3.99-4v3H10v2h7.01v3z"/></svg>
        <span>Switch Portal</span>
      </a>
      <a class="nav-link-item" href="../Human%20Resources%20Information%20System/index.php" style="color:#38bdf8;font-weight:700;">
        <svg viewBox="0 0 24 24" style="fill:#38bdf8;" aria-hidden="true"><path d="M12 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8zm0 2c-3 0-8 1.5-8 4v2h16v-2c0-2.5-5-4-8-4z"/></svg>
        <span>HRIS System</span>
      </a>
      <a class="nav-link-item" href="../KMC_Payroll/index.php" style="color:#38bdf8;font-weight:700;">
        <svg viewBox="0 0 24 24" style="fill:#38bdf8;" aria-hidden="true"><path d="M20 4H4a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2V6a2 2 0 0 0-2-2zm0 14H4v-6h16zm0-10H4V6h16z"/></svg>
        <span>Payroll System</span>
      </a>
      <a class="nav-link-item" href="../CRM_and_Proposal_Pipeline/index.php" style="color:#10b981;font-weight:700;">
        <svg viewBox="0 0 24 24" style="fill:#10b981;" aria-hidden="true"><path d="M3 9h5l6-4v14l-6-4H3a1 1 0 0 1-1-1v-4a1 1 0 0 1 1-1zm14 2h5v2h-5z"/></svg>
        <span>Marketing System</span>
      </a>
    </nav>

    <div class="side-bottom">
      <div class="user-mini">
        <span class="avatar<?= $billingHrisPhoto === '' ? ' billing-hris-avatar' : '' ?>" style="overflow:hidden;" aria-hidden="true">
          <?php if ($billingHrisPhoto !== ''): ?>
            <img src="<?=htmlspecialchars($billingHrisPhoto)?>" alt="" style="width:100%;height:100%;border-radius:50%;object-fit:cover;">
          <?php else: ?>
            <?=htmlspecialchars(kmc_initials($me['name']))?>
          <?php endif; ?>
        </span>
        <div><b><?=htmlspecialchars($me['name'])?></b><small><?=htmlspecialchars($me['team'])?> &bull; <?=htmlspecialchars($me['code'])?></small></div>
      </div>
      <a href="logout.php" class="logout">
        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M10.09 15.59 11.5 17l5-5-5-5-1.41 1.41L12.67 11H3v2h9.67zM19 3H5a2 2 0 0 0-2 2v4h2V5h14v14H5v-4H3v4a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V5a2 2 0 0 0-2-2z"/></svg>
        <span>Sign Out</span>
      </a>
    </div>
  </aside>

  <div class="main-wrapper">
    <header class="topbar">
      <div class="topbar-left">
        <button type="button" class="mobile-toggle-btn" id="hamburgerBtn" aria-label="Toggle navigation menu" aria-controls="appSidebar" aria-expanded="false">
          <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 18h18v-2H3v2zm0-5h18v-2H3v2zm0-7v2h18V6H3z"/></svg>
        </button>
        <div class="topbar-search">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="11" cy="11" r="8"/><path stroke-linecap="round" d="m21 21-4.35-4.35"/></svg>
          <input type="search" id="globalSearch" aria-label="Search billing records" placeholder="Search billing records...">
        </div>
      </div>
      <div class="topbar-right">
        <div class="user-profile-pill">
          <span class="user-pill-avatar-text billing-hris-avatar" aria-hidden="true"><?=htmlspecialchars(kmc_initials($me['name']))?></span>
          <span class="user-pill-name"><?=htmlspecialchars($me['name'])?></span>
        </div>
      </div>
    </header>

    <main class="main-content">

      <?php if ($flash): ?>
        <div class="card" style="padding:14px 18px; margin-bottom:18px; background:#f0fdf4; border:1px solid #bbf7d0; color:#15803d; font-weight:600; font-size:13.5px;">
          ✅ <?=htmlspecialchars($flash)?>
        </div>
      <?php endif; ?>

      <?php kmc_render_notification_banner('billing'); ?>

      <!-- ======================================================== -->
      <!-- TAB 1: STEP 6 STATEMENT OF ACCOUNT (SOA) PDF & SMTP      -->
      <!-- ======================================================== -->
      <section class="view-section active" id="view-soa-builder">
        <div class="greeting-bar">
          <div class="greeting-text">
            <h1>Statement of Account (SOA) PDF Generator &amp; SMTP Emailer</h1>
            <p>Generate the exact K.M. Castillo Statement of Account PDF for any client and send it online via SMTP.</p>
          </div>
          <div style="display:flex; gap:10px; flex-wrap:wrap;">
            <a href="soa_pdf.php?id=<?=urlencode((string)$activeSoa['soa_no'])?>" target="_blank" class="btn-secondary" style="text-decoration:none;">🖨️ Full Screen Print / Save PDF</a>
            <a href="soa_pdf.php?id=<?=urlencode((string)$activeSoa['soa_no'])?>&amp;download=1" class="btn-secondary" style="text-decoration:none;">⬇️ Download .PDF File</a>
            <button type="button" class="btn-primary" style="background:#16a34a;" onclick="document.getElementById('sendEmailModal').showModal()">✉️ Send Invoice via Email (SMTP)</button>
          </div>
        </div>

        <div class="dashboard-grid-2col" style="grid-template-columns: 1fr 1.35fr; align-items:flex-start;">

          <!-- Left Column: SOA Builder Form & Saved SOAs -->
          <div style="display:flex; flex-direction:column; gap:18px;">
            <form method="post" class="card" style="padding:20px;">
              <input type="hidden" name="billing_action" value="create_soa">
              <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:14px;">
                <b style="font-size:15px;color:var(--text-dark);">Create / Update Client Statement of Account</b>
                <select onchange="if(this.value){const p=JSON.parse(this.value);document.getElementById('f_client').value=p.client;document.getElementById('f_email').value=p.email;document.getElementById('f_desc1').value='Professional fee for '+p.service;document.getElementById('f_rate1').value=p.fee;}" style="padding:5px 8px;border:1px solid var(--border);border-radius:6px;font-size:12px;">
                  <option value="">-- Quick-Fill from Engaged CRM Client --</option>
                  <?php foreach ($state['pipeline'] as $p):
                    $fillJson = json_encode([
                        'client' => strtoupper($p['client']),
                        'email' => strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $p['client'])) . '@gmail.com',
                        'service' => $p['service'],
                        'fee' => $p['fee']
                    ]);
                  ?>
                    <option value="<?=htmlspecialchars((string)$fillJson)?>"><?=htmlspecialchars($p['client'])?> (₱<?=number_format((float)$p['fee'],2)?>)</option>
                  <?php endforeach; ?>
                </select>
              </div>

              <div class="form-grid-2col" style="gap:12px;">
                <div class="form-field">
                  <label>BILL TO (Client Name)</label>
                  <input required name="client_name" id="f_client" value="<?=htmlspecialchars((string)$activeSoa['client_name'])?>">
                </div>
                <div class="form-field">
                  <label>Client Email (for SMTP Send)</label>
                  <input required type="email" name="client_email" id="f_email" value="<?=htmlspecialchars((string)($activeSoa['client_email'] ?? 'hazeldayaoconejos@gmail.com'))?>">
                </div>
                <div class="form-field">
                  <label>Statement of Account No.</label>
                  <input required name="soa_no" value="<?=htmlspecialchars((string)$activeSoa['soa_no'])?>">
                </div>
                <div class="form-field">
                  <label>Terms</label>
                  <input required name="terms" value="<?=htmlspecialchars((string)$activeSoa['terms'])?>">
                </div>
                <div class="form-field">
                  <label>Date</label>
                  <input required type="date" name="soa_date" value="<?=date('Y-m-d', strtotime((string)$activeSoa['date']))?>">
                </div>
                <div class="form-field">
                  <label>Due Date</label>
                  <input required type="date" name="due_date" value="<?=date('Y-m-d', strtotime((string)$activeSoa['due_date']))?>">
                </div>
              </div>

              <div style="margin-top:14px;border-top:1px solid var(--border-light);padding-top:12px;">
                <b style="font-size:12.5px;color:var(--text-dark);display:block;margin-bottom:8px;">Line Items (Category, Description &amp; Rate/Amount)</b>
                <div id="soaItemsContainer" style="display:flex;flex-direction:column;gap:10px;">
                  <?php foreach ($activeSoa['items'] as $idx => $it): ?>
                    <div style="display:grid;grid-template-columns:1fr 1.8fr 110px;gap:8px;align-items:start;">
                      <input name="item_type[]" value="<?=htmlspecialchars((string)$it['type'])?>" placeholder="Professional fee-Special" style="padding:7px 9px;border:1px solid var(--border);border-radius:6px;font-size:12px;">
                      <input name="item_desc[]" id="f_desc<?=$idx+1?>" value="<?=htmlspecialchars((string)$it['description'])?>" placeholder="Description..." style="padding:7px 9px;border:1px solid var(--border);border-radius:6px;font-size:12px;">
                      <input type="number" step="0.01" name="item_rate[]" id="f_rate<?=$idx+1?>" value="<?=htmlspecialchars((string)$it['rate'])?>" placeholder="0.00" style="padding:7px 9px;border:1px solid var(--border);border-radius:6px;font-size:12px;text-align:right;">
                    </div>
                  <?php endforeach; ?>
                </div>
                <button type="button" class="btn-secondary" style="margin-top:8px;padding:5px 10px;font-size:11.5px;" onclick="const c=document.getElementById('soaItemsContainer');const d=document.createElement('div');d.style='display:grid;grid-template-columns:1fr 1.8fr 110px;gap:8px;align-items:start;';d.innerHTML='<input name=\'item_type[]\' value=\'Professional fee-Special\' style=\'padding:7px 9px;border:1px solid var(--border);border-radius:6px;font-size:12px;\'><input name=\'item_desc[]\' placeholder=\'Additional service description...\' style=\'padding:7px 9px;border:1px solid var(--border);border-radius:6px;font-size:12px;\'><input type=\'number\' step=\'0.01\' name=\'item_rate[]\' value=\'0.00\' style=\'padding:7px 9px;border:1px solid var(--border);border-radius:6px;font-size:12px;text-align:right;\'>';c.appendChild(d);">+ Add Line Item</button>
              </div>

              <div style="margin-top:16px;display:flex;gap:10px;">
                <button type="submit" class="btn-primary">💾 Update SOA Preview &amp; PDF</button>
              </div>
            </form>

            <!-- Saved SOAs List -->
            <div class="table-card">
              <div class="table-card-header"><span class="table-card-title">Issued Statements of Account</span></div>
              <div class="table-wrapper">
                <table class="enterprise-table">
                  <thead><tr><th>SOA #</th><th>Client</th><th>Balance Due</th><th>Actions</th></tr></thead>
                  <tbody>
                    <?php foreach ($state['soas'] as $sItem):
                      $sTot = 0;
                      foreach ($sItem['items'] as $i) $sTot += (float)$i['amount'];
                    ?>
                      <tr>
                        <td><b><?=htmlspecialchars((string)$sItem['soa_no'])?></b></td>
                        <td><?=htmlspecialchars((string)$sItem['client_name'])?></td>
                        <td><b>PHP<?=number_format($sTot, 2)?></b></td>
                        <td>
                          <a href="index.php?soa=<?=urlencode((string)$sItem['soa_no'])?>" class="section-link" style="margin-right:8px;">Load</a>
                          <a href="soa_pdf.php?id=<?=urlencode((string)$sItem['soa_no'])?>&amp;download=1" class="section-link">PDF</a>
                        </td>
                      </tr>
                    <?php endforeach; ?>
                  </tbody>
                </table>
              </div>
            </div>
          </div>

          <!-- Right Column: Live 100% Carbon-Copy Statement of Account Preview -->
          <div style="border:1px solid #cbd5e1;border-radius:10px;overflow:hidden;background:#ffffff;">
            <?=kmc_render_soa_document_html($activeSoa, true)?>
          </div>

        </div>
      </section>

      <!-- ======================================================== -->
      <!-- TAB 2: STEP 7 PAYMENT CLEARANCE & 50% DP GATEKEEPER      -->
      <!-- ======================================================== -->
      <section class="view-section" id="view-soa">
        <div class="greeting-bar">
          <div class="greeting-text">
            <h1>Payment Confirmation &amp; 50% DP Gatekeeper</h1>
            <p>Confirming payment (or Owner Override) automatically notifies <b>Client Onboarding &amp; Operations</b> and <b>Scheduling</b>.</p>
          </div>
        </div>

        <div class="table-card">
          <div class="table-card-header">
            <span class="table-card-title">Active Engagement Payment Clearance Queue</span>
            <span class="operational-status-badge">Key Control #2: 50% DP Required on Special Projects</span>
          </div>
          <div class="table-wrapper">
            <table class="enterprise-table">
              <thead>
                <tr>
                  <th>ID</th>
                  <th>CLIENT NAME</th>
                  <th>SERVICE &amp; TERMS</th>
                  <th>FEE &amp; PAID</th>
                  <th>STATUS</th>
                  <th>ONBOARDING NOTIFICATION</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($state['pipeline'] as $p):
                  $minDp = $p['is_special_project'] ? ($p['fee'] * 0.5) : $p['fee'];
                ?>
                  <tr>
                    <td><b class="client-id-link"><?=htmlspecialchars($p['id'])?></b></td>
                    <td class="client-name-bold"><?=htmlspecialchars($p['client'])?></td>
                    <td><?=htmlspecialchars($p['service'])?></td>
                    <td><b>₱<?=number_format((float)$p['fee'], 2)?></b><br><small style="color:var(--green);">Paid: ₱<?=number_format((float)$p['paid'], 2)?></small></td>
                    <td><span class="health-pill <?=$p['current_step']>=8?'healthy':'review'?>"><?=htmlspecialchars($p['status_label'])?></span></td>
                    <td>
                      <?php if ((int)$p['current_step'] < 8): ?>
                        <div style="display:flex; gap:6px; align-items:center; flex-wrap:wrap;">
                          <form method="post" style="margin:0; display:flex; gap:6px; align-items:center;">
                            <input type="hidden" name="wf_action" value="confirm_payment">
                            <input type="hidden" name="eng_id" value="<?=htmlspecialchars($p['id'])?>">
                            <input type="number" step="0.01" name="pay_amount" value="<?=$minDp?>" style="width:100px;padding:5px 8px;border:1px solid var(--border);border-radius:6px;font-size:12px;">
                            <button type="submit" class="btn-primary" style="padding:6px 10px;font-size:11.5px;">🔔 Confirm Payment &amp; Notify Onboarding</button>
                          </form>
                          <?php if ($me['role'] === 'owner'): ?>
                            <form method="post" style="margin:0;">
                              <input type="hidden" name="wf_action" value="owner_override">
                              <input type="hidden" name="eng_id" value="<?=htmlspecialchars($p['id'])?>">
                              <button type="submit" class="btn-secondary" style="padding:6px 10px;font-size:11.5px;">👑 Owner Override</button>
                            </form>
                          <?php endif; ?>
                        </div>
                      <?php else: ?>
                        <span style="font-size:12px;color:var(--green);font-weight:700;">&#10003; Cleared &amp; Notified Onboarding</span>
                      <?php endif; ?>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>
      </section>

      <!-- TAB 3: AGING OF RECEIVABLES -->
      <section class="view-section" id="view-collection">
        <div class="client-portfolio-header">
          <h1>Collection Follow-Ups &amp; Aging of Receivables (Jash &amp; Sheila)</h1>
          <p>Monitor client payments based on terms, confirm receipts, and track receivable aging.</p>
        </div>
        <div class="table-card" data-ledgerline-type="invoice"><div class="table-card-header" style="flex-wrap:wrap;gap:12px;"><div><h2 class="table-card-title">Outstanding customer invoices</h2><p data-ledgerline-summary role="status">Loading balances…</p></div><a class="btn-secondary" href="index.php?view=ledgerline&amp;section=invoice">Open customer invoices</a></div><div class="table-wrapper" data-ledgerline-results></div></div>
      </section>

      <!-- TAB 4: DISBURSEMENT TEAM -->
      <section class="view-section" id="view-disbursement">
        <div class="client-portfolio-header">
          <h1>Disbursement Team (Ace &amp; Kayla)</h1>
          <p>Process payments for vendors, government agencies (BIR, SEC, LGU), and other obligations.</p>
        </div>
        <div class="table-card" data-ledgerline-type="bill"><div class="table-card-header" style="flex-wrap:wrap;gap:12px;"><div><h2 class="table-card-title">Outstanding supplier bills</h2><p data-ledgerline-summary role="status">Loading balances…</p></div><a class="btn-secondary" href="index.php?view=ledgerline&amp;section=bill">Open supplier bills</a></div><div class="table-wrapper" data-ledgerline-results></div></div>
        <div class="table-card">
          <div class="table-wrapper">
            <table class="enterprise-table">
              <thead><tr><th>Voucher No.</th><th>Payee / Agency</th><th>Obligation / Particulars</th><th>Amount</th><th>Processed By</th><th>Status</th></tr></thead>
              <tbody>
                <tr><td><b>DV-2026-301</b></td><td>Bureau of Internal Revenue (BIR)</td><td>Client Tax Remittances Batch #11</td><td>₱142,800.00</td><td>Ace</td><td><span class="health-pill healthy">eFPS Receipt Attached &amp; Filed</span></td></tr>
                <tr><td><b>DV-2026-302</b></td><td>Securities and Exchange Commission (SEC)</td><td>SEC Registration &amp; Name Reservation</td><td>₱12,450.00</td><td>Kayla</td><td><span class="health-pill healthy">OR Attached &amp; Filed</span></td></tr>
              </tbody>
            </table>
          </div>
        </div>
      </section>

      <?php require __DIR__ . '/ledgerline/view.php'; ?>

    </main>
  </div>
</div>

<!-- ========================================================================= -->
<!-- SPLIT-PANE "SEND EMAIL" MODAL (MATCHING SCREENSHOT 100%)                  -->
<!-- ========================================================================= -->
<?php
$defaultBody = "Dear {$activeSoa['client_name']},\n\nWe appreciate your business. Please find your invoice details here. Feel free to contact us if you have any questions.\n\nHave a great day!\nKM CASTILLO TAX AND ACCOUNTING SERVICES";
?>
<dialog id="sendEmailModal" class="app-dialog" style="width:min(1140px, calc(100% - 24px));max-height:92vh;">
  <form method="post">
    <input type="hidden" name="billing_action" value="send_soa_email">
    <input type="hidden" name="soa_no" value="<?=htmlspecialchars((string)$activeSoa['soa_no'])?>">

    <div class="dialog-header" style="padding:16px 24px;">
      <h2>Send email &mdash; Invoice no.<?=htmlspecialchars((string)$activeSoa['soa_no'])?></h2>
      <button type="button" class="dialog-close" onclick="document.getElementById('sendEmailModal').close()">&times;</button>
    </div>

    <div class="dialog-body" style="padding:20px 24px;display:grid;grid-template-columns:1fr 1.15fr;gap:24px;align-items:start;">

      <!-- Left Pane: From, To, Subject, Body & SMTP Config -->
      <div style="display:flex;flex-direction:column;gap:14px;">
        <div class="form-field">
          <label>From</label>
          <input value="KM CASTILLO TAX AND ACCOUNTING SERVICES <admin@kmcastillo.com>" readonly style="background:#f8fafc;">
        </div>

        <div class="form-field">
          <label>To</label>
          <input required type="email" name="to_email" id="modalToEmail" value="<?=htmlspecialchars((string)($activeSoa['client_email'] ?? 'hazeldayaoconejos@gmail.com'))?>" oninput="document.getElementById('previewToEmail').textContent=this.value">
        </div>

        <div class="form-field">
          <label>Subject</label>
          <input required name="subject" id="modalSubject" value="Your Latest Invoice - KM Castillo Tax and Accounting Services" oninput="document.getElementById('previewSubject').textContent=this.value">
        </div>

        <div class="form-field">
          <label>Body</label>
          <textarea required name="body_text" rows="6" oninput="document.getElementById('previewBodyText').textContent=this.value" style="font-family:inherit;line-height:1.45;"><?=htmlspecialchars($defaultBody)?></textarea>
        </div>

        <!-- Collapsible SMTP Server Settings -->
        <details style="background:#f8fafc;border:1px solid var(--border);border-radius:8px;padding:10px 14px;font-size:12px;">
          <summary style="cursor:pointer;font-weight:700;color:var(--text-dark);">⚙️ SMTP Server Configuration (Gmail / Hostinger / Custom SMTP)</summary>
          <div class="form-grid-2col" style="margin-top:10px;gap:10px;">
            <div class="form-field"><label>SMTP Host</label><input name="smtp_host" value="<?=htmlspecialchars((string)$smtpSaved['host'])?>" placeholder="smtp.gmail.com"></div>
            <div class="form-field"><label>SMTP Port (587 TLS / 465 SSL)</label><input type="number" name="smtp_port" value="<?=(int)$smtpSaved['port']?>"></div>
            <div class="form-field"><label>SMTP Username / Email</label><input name="smtp_user" value="<?=htmlspecialchars((string)$smtpSaved['username'])?>" placeholder="admin@kmcastillo.com"></div>
            <div class="form-field"><label>SMTP Password / App Password</label><input type="password" name="smtp_pass" value="<?=htmlspecialchars((string)$smtpSaved['password'])?>" placeholder="App Password"></div>
          </div>
        </details>
      </div>

      <!-- Right Pane: Live Email & SOA PDF Preview -->
      <div style="border:1px solid #cbd5e1;border-radius:8px;background:#ffffff;max-height:64vh;overflow-y:auto;padding:18px;">
        <div style="font-size:12px;color:#334155;border-bottom:1px solid #e2e8f0;padding-bottom:10px;margin-bottom:12px;">
          <div>From: KM CASTILLO TAX AND ACCOUNTING SERVICES &lt;admin@kmcastillo.com&gt;</div>
          <div>To: <span id="previewToEmail"><?=htmlspecialchars((string)($activeSoa['client_email'] ?? 'hazeldayaoconejos@gmail.com'))?></span></div>
        </div>

        <div id="previewSubject" style="font-size:14px;font-weight:700;color:#0f172a;margin-bottom:10px;">
          Your Latest Invoice - KM Castillo Tax and Accounting Services
        </div>

        <div id="previewBodyText" style="white-space:pre-line;font-size:13px;color:#1e293b;line-height:1.5;margin-bottom:16px;"><?=htmlspecialchars($defaultBody)?></div>

        <div style="border-top:1px dashed #cbd5e1;padding-top:14px;">
          <?=kmc_render_soa_document_html($activeSoa, true)?>
        </div>
      </div>

    </div>

    <div class="dialog-footer" style="justify-content:space-between;">
      <button type="button" class="btn-secondary" style="border-radius:999px;padding:8px 20px;" onclick="document.getElementById('sendEmailModal').close()">Cancel</button>
      <div style="display:flex;gap:10px;">
        <a href="soa_pdf.php?id=<?=urlencode((string)$activeSoa['soa_no'])?>&amp;autoprint=1" target="_blank" class="btn-secondary" style="border-radius:999px;padding:8px 20px;text-decoration:none;">Print</a>
        <button type="submit" class="btn-primary" style="background:#16a34a;border-radius:999px;padding:8px 22px;">Send and close</button>
      </div>
    </div>
  </form>
</dialog>

<div class="sidebar-overlay" id="sidebarOverlay"></div>
<script src="assets/app.js?v=billing-shell"></script>
<script src="assets/ledgerline-balances.js?v=2"></script>
<script src="ledgerline/app.js?v=kmc"></script>
</body>
</html>


