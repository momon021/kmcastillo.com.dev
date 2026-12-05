<?php
declare(strict_types=1);
require_once __DIR__ . '/marketing_engine.php';

$me = kmc_require_system_login('crm');
$isAdmin = kmc_mkt_is_admin($me);
$store = kmc_mkt_load();
$branding = kmc_mkt_branding($store);
$refNo = trim($_GET['ref'] ?? 'KMC-TD-2026117');

$proposal = null;
foreach ($store['proposals'] as $p) {
    if ($p['ref_no'] === $refNo) {
        $proposal = $p;
        break;
    }
}
if (!$proposal) {
    $proposal = $store['proposals'][0];
}

// Find client record
$client = null;
foreach ($store['clients'] as $c) {
    if ($c['id'] === ($proposal['client_id'] ?? '') || $c['company_name'] === $proposal['client_name']) {
        $client = $c;
        break;
    }
}

// Gather selected Master PF service items
$pfMap = [];
foreach ($store['master_pf'] as $pf) {
    $pfMap[$pf['code']] = $pf;
}
$selectedItems = [];
foreach ($proposal['service_codes'] ?? [] as $code) {
    if (isset($pfMap[$code])) {
        $selectedItems[] = $pfMap[$code];
    }
}
if (empty($selectedItems)) {
    $selectedItems[] = [
        'code' => 'CUSTOM',
        'service_name' => $proposal['scope_summary'],
        'scope_of_work' => $proposal['scope_details'],
        'standard_pf' => $proposal['standard_pf'],
        'billing_frequency' => 'As Agreed',
    ];
}

$isApproved = in_array($proposal['status'], ['Approved', 'Sent', 'For Follow-up', 'Engaged'], true);
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>Official Engagement Proposal <?= htmlspecialchars($proposal['ref_no']) ?> | <?= htmlspecialchars($branding['brand_title']) ?></title>
  <style>
    * { box-sizing:border-box; font-family:'Segoe UI',Arial,sans-serif; }
    body { margin:0; background:#334155; padding:28px 16px; color:#0f172a; }
    .toolbar { max-width:850px; margin:0 auto 16px; background:#0d1e3a; color:#fff; padding:12px 20px; border-radius:10px; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px; }
    .toolbar button, .toolbar a { background:#2563eb; color:#fff; border:none; padding:9px 16px; border-radius:7px; font-weight:700; font-size:13px; cursor:pointer; text-decoration:none; }
    .toolbar a.secondary { background:rgba(255,255,255,0.14); }
    .sheet { max-width:850px; margin:0 auto; background:#fff; padding:48px 54px; border-radius:4px; box-shadow:0 16px 40px rgba(0,0,0,0.35); position:relative; }
    .header { display:flex; justify-content:space-between; align-items:center; border-bottom:3px solid #0d1e3a; padding-bottom:18px; margin-bottom:24px; gap:16px; }
    .header-logo img { max-height:68px; max-width:290px; width:auto; height:auto; object-fit:contain; display:block; }
    .logo-title { font-size:26px; font-weight:900; letter-spacing:0.5px; color:#0d1e3a; }
    .logo-sub { font-size:12px; font-weight:700; color:#475569; letter-spacing:1.2px; margin-top:2px; }
    .firm-info { text-align:right; font-size:12px; color:#334155; line-height:1.5; }
    .doc-banner { background:#f8fafc; border-left:5px solid #1e3a8a; padding:12px 18px; margin-bottom:22px; display:flex; justify-content:space-between; align-items:center; }
    .doc-banner h1 { margin:0; font-size:18px; color:#0d1e3a; text-transform:uppercase; letter-spacing:0.5px; }
    .meta-grid { display:grid; grid-template-columns: 1.3fr 1fr; gap:18px; margin-bottom:22px; font-size:13px; }
    .meta-box { background:#f8fafc; border:1px solid #e2e8f0; border-radius:8px; padding:14px 16px; line-height:1.6; }
    .meta-box b { color:#0d1e3a; }
    table.pf-table { width:100%; border-collapse:collapse; margin:16px 0 20px; font-size:13px; }
    table.pf-table th { background:#0d1e3a; color:#fff; text-align:left; padding:10px 12px; font-size:11.5px; text-transform:uppercase; letter-spacing:0.5px; }
    table.pf-table td { padding:12px; border-bottom:1px solid #cbd5e1; vertical-align:top; line-height:1.5; }
    .total-row td { background:#f1f5f9; font-weight:800; font-size:14.5px; color:#0d1e3a; border-top:2px solid #0d1e3a; }
    .terms { font-size:12px; color:#334155; line-height:1.6; background:#f8fafc; border:1px solid #e2e8f0; border-radius:8px; padding:14px 18px; margin-bottom:20px; }
    .terms h3 { margin:0 0 6px; font-size:12.5px; color:#0d1e3a; text-transform:uppercase; }
    .terms ul { margin:0; padding-left:18px; }
    .terms p { margin:0 0 8px; text-align:justify; }
    .terms p.indent { text-indent:24px; }
    .terms p.closing { margin-top:10px; margin-bottom:0; font-weight:700; color:#0d1e3a; }
    .sig-grid { display:grid; grid-template-columns:1fr 1fr 1fr; gap:22px; margin-top:34px; font-size:12.5px; }
    .sig-box { border-top:1.5px solid #0f172a; padding-top:8px; margin-top:42px; }
    .stamp { display:inline-block; border:2px solid #16a34a; color:#15803d; padding:4px 10px; font-weight:900; font-size:11px; border-radius:5px; text-transform:uppercase; letter-spacing:0.6px; margin-bottom:6px; }
    .stamp-pending { border-color:#d97706; color:#b45309; }
    @media print {
      body { background:#fff; padding:0; }
      .toolbar { display:none !important; }
      .sheet { box-shadow:none; padding:20px; max-width:100%; }
    }
  </style>
</head>
<body>
  <div class="toolbar">
    <div>
      <b>Official KMC Engagement Proposal &amp; Final Contract</b> &mdash; Ref: <code><?= htmlspecialchars($proposal['ref_no']) ?></code>
    </div>
    <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;">
      <button onclick="window.print()">&#128424; Print / Save as Official PDF</button>
      <?php if ($isAdmin): ?>
        <a class="secondary" href="index.php?tab=view-master-pf#mkt-branding-settings" style="background:#0f766e;">&#9881; Edit Branding / Signatories</a>
      <?php endif; ?>
      <a class="secondary" href="index.php">&larr; Back to Marketing Dashboard</a>
    </div>
  </div>

  <div class="sheet">
    <div class="header">
      <div class="header-logo">
        <img src="assets/images/kmc_complete_logo.png" alt="<?= htmlspecialchars($branding['company_name']) ?>">
      </div>
      <div class="firm-info">
        <b><?= htmlspecialchars($branding['company_name']) ?></b><br>
        <?= nl2br(htmlspecialchars($branding['address'])) ?><br>
        Email: <?= htmlspecialchars($branding['email']) ?>
      </div>
    </div>

    <div class="doc-banner">
      <div>
        <h1>Engagement Proposal &amp; Service Agreement</h1>
        <div style="font-size:12px;color:#475569;margin-top:2px;">This approved proposal serves as the official engagement contract upon Client Conforme.</div>
      </div>
      <div style="text-align:right;">
        <div style="font-size:13px;font-weight:800;color:#1e3a8a;">REF NO: <?= htmlspecialchars($proposal['ref_no']) ?></div>
        <div style="font-size:11.5px;color:#64748b;">Date: <?= htmlspecialchars($proposal['created_at']) ?></div>
      </div>
    </div>

    <div class="meta-grid">
      <div class="meta-box">
        <b>PROPOSED TO (CLIENT DETAILS):</b><br>
        <b>Company / Client Name:</b> <?= htmlspecialchars($proposal['client_name']) ?><br>
        <b>TIN / RDO:</b> <?= htmlspecialchars($client['tin'] ?? 'On File') ?> (<?= htmlspecialchars($client['rdo'] ?? 'On File') ?>)<br>
        <b>Registered Address:</b> <?= htmlspecialchars($client['address'] ?? 'Metro Manila, Philippines') ?><br>
        <b>Contact Person / Email:</b> <?= htmlspecialchars($client['contact_person'] ?? $proposal['client_name']) ?> (<?= htmlspecialchars($proposal['client_email']) ?>)
      </div>
      <div class="meta-box">
        <b>ENGAGEMENT METADATA:</b><br>
        <b>Nature of Engagement:</b> <?= htmlspecialchars($proposal['nature']) ?><br>
        <b>Prepared By (Marketing):</b> <?= htmlspecialchars($proposal['prepared_by']) ?><br>
        <b>Proposal Status:</b> <b><?= htmlspecialchars($proposal['status']) ?></b><br>
        <b>Rate Classification:</b> <?= !empty($proposal['is_negotiated']) ? 'Special / Negotiated PF (Admin Approved)' : 'Standard Master Price List Rate' ?>
      </div>
    </div>

    <p style="font-size:13px;line-height:1.6;">
      Dear <b><?= htmlspecialchars($client['contact_person'] ?? $proposal['client_name']) ?></b>,<br>
      We are pleased to submit our formal Engagement Proposal for professional tax, accounting, and compliance services. Below is the detailed <b>Scope of Work</b> and corresponding <b>Professional Fee (PF)</b> schedule:
    </p>

    <table class="pf-table">
      <thead>
        <tr>
          <th style="width:14%;">Service Code</th>
          <th style="width:52%;">Scope of Work &amp; Deliverables</th>
          <th style="width:18%;">Billing Terms</th>
          <th style="width:16%;text-align:right;">Standard PF</th>
        </tr>
      </thead>
      <tbody>
        <?php
          $sumStd = 0.0;
          foreach ($selectedItems as $si) $sumStd += (float)($si['standard_pf'] ?? 0);
          $finalPfVal = (float)($proposal['final_pf'] ?? $sumStd);
          $pfScale = ($sumStd > 0 && abs($finalPfVal - $sumStd) > 0.01) ? ($finalPfVal / $sumStd) : 1.0;
          $runningPf = 0.0;
          $itemCount = count($selectedItems);
          foreach ($selectedItems as $idx => $item):
            $dispPf = ($idx === $itemCount - 1 && $pfScale !== 1.0)
              ? max(0, round($finalPfVal - $runningPf, 2))
              : round((float)$item['standard_pf'] * $pfScale, 2);
            $runningPf += $dispPf;
        ?>
          <tr>
            <td><b><?= htmlspecialchars($item['code']) ?></b></td>
            <td>
              <b><?= htmlspecialchars($item['service_name']) ?></b><br>
              <span style="color:#475569;font-size:12px;"><?= htmlspecialchars($item['scope_of_work']) ?></span>
            </td>
            <td><?= htmlspecialchars($item['billing_frequency']) ?></td>
            <td style="text-align:right;font-weight:700;">&#8369;<?= number_format($dispPf, 2) ?></td>
          </tr>
        <?php endforeach; ?>
        <tr class="total-row">
          <td colspan="3" style="text-align:right;">TOTAL PROFESSIONAL FEE (PF):</td>
          <td style="text-align:right;">&#8369;<?= number_format($finalPfVal, 2) ?></td>
        </tr>
      </tbody>
    </table>

    <?php
      $propAdvances = is_array($proposal['advances'] ?? null) ? $proposal['advances'] : [];
      $propAdvTotal = 0.0;
      foreach ($propAdvances as $pa) $propAdvTotal += max(0, (float)($pa['amount'] ?? 0));
      if (!empty($propAdvances) && $propAdvTotal > 0):
    ?>
    <table class="pf-table" style="margin-top:-10px;">
      <thead>
        <tr>
          <th style="width:24%;background:#0f766e;">Advance Category</th>
          <th style="width:42%;background:#0f766e;">Client Advances / Out-of-Pocket Particulars</th>
          <th style="width:18%;background:#0f766e;">Payment Terms</th>
          <th style="width:16%;background:#0f766e;text-align:right;">Amount (PHP)</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($propAdvances as $pa): ?>
          <tr>
            <td><b><?= htmlspecialchars((string)($pa['category'] ?? 'Client Advance')) ?></b></td>
            <td><?= htmlspecialchars((string)($pa['description'] ?? 'Out-of-pocket reimbursement')) ?></td>
            <td><b style="color:#0f766e;">100% Full Payment</b></td>
            <td style="text-align:right;font-weight:700;">&#8369;<?= number_format((float)($pa['amount'] ?? 0), 2) ?></td>
          </tr>
        <?php endforeach; ?>
        <tr class="total-row">
          <td colspan="3" style="text-align:right;color:#0f766e;">TOTAL CLIENT ADVANCES (ALWAYS 100% FULL PAYMENT):</td>
          <td style="text-align:right;color:#0f766e;">&#8369;<?= number_format($propAdvTotal, 2) ?></td>
        </tr>
        <tr class="total-row">
          <td colspan="3" style="text-align:right;">GRAND TOTAL (PROFESSIONAL FEE + CLIENT ADVANCES):</td>
          <td style="text-align:right;">&#8369;<?= number_format($finalPfVal + $propAdvTotal, 2) ?></td>
        </tr>
      </tbody>
    </table>
    <?php endif; ?>

    <div class="terms">
      <h3>Standard Terms, Conditions &amp; Engagement Controls</h3>
      <ul>
        <?php
          $termLines = array_filter(array_map('trim', preg_split('/\r?\n/', (string)$branding['payment_terms'])));
          foreach ($termLines as $tl):
            $parts = explode(':', $tl, 2);
            if (count($parts) === 2):
        ?>
          <li><b><?= htmlspecialchars(trim($parts[0])) ?>:</b> <?= htmlspecialchars(trim($parts[1])) ?></li>
        <?php else: ?>
          <li><?= htmlspecialchars($tl) ?></li>
        <?php endif; endforeach; ?>
        <li><b>Bank Details for Settlement:</b> <?= nl2br(htmlspecialchars($branding['bank_details'])) ?></li>
      </ul>
    </div>

    <div class="terms" style="margin-bottom:26px;">
      <h3>Confidentiality</h3>
      <p>As a basic component of the practice, any information that will be gathered in the course of the performance of work will be treated with utmost confidentiality.</p>
      <p class="indent">I look forward to your full cooperation or of your assigned staff and I trust that you will make available to me the necessary information and documents requested in connection with my service.</p>
      <p class="indent">I highly appreciate this opportunity to offer services and should you find the foregoing proposal entirely to your satisfaction, kindly indicate your conformity by signing the original and duplicate hereof, and returning the signed duplicate to me.</p>
      <p class="closing">Thank you for this opportunity to serve you.</p>
    </div>

    <div class="sig-grid">
      <div>
        <div style="font-size:11px;color:#64748b;margin-bottom:4px;">PREPARED BY (MARKETING TEAM):</div>
        <div class="sig-box">
          <b><?= htmlspecialchars(strtoupper($proposal['prepared_by'])) ?></b><br>
          <span style="color:#475569;font-size:11.5px;">Marketing Specialist<br><?= htmlspecialchars($branding['company_name']) ?></span>
        </div>
      </div>

      <div>
        <div style="font-size:11px;color:#64748b;margin-bottom:4px;">APPROVED BY (FINAL AUTHORITY):</div>
        <?php if ($isApproved): ?>
          <div class="stamp">&#10004; APPROVED BY <?= htmlspecialchars(strtoupper($branding['approver_name'])) ?></div>
        <?php else: ?>
          <div class="stamp stamp-pending">&#9203; PENDING <?= htmlspecialchars(strtoupper($branding['approver_name'])) ?> APPROVAL</div>
        <?php endif; ?>
        <div class="sig-box" style="margin-top:14px;">
          <b><?= htmlspecialchars(strtoupper($branding['approver_name'])) ?></b><br>
          <span style="color:#475569;font-size:11.5px;"><?= htmlspecialchars($branding['approver_title']) ?><br><?= $isApproved ? 'Approved: ' . htmlspecialchars($proposal['approval_date'] ?: $proposal['created_at']) : 'Awaiting Final Approval' ?></span>
        </div>
      </div>

      <div>
        <div style="font-size:11px;color:#64748b;margin-bottom:4px;">CLIENT ACCEPTANCE (CONFORME):</div>
        <div class="sig-box">
          <b><?= htmlspecialchars(strtoupper($client['contact_person'] ?? $proposal['client_name'])) ?></b><br>
          <span style="color:#475569;font-size:11.5px;"><?= htmlspecialchars($proposal['client_name']) ?><br>Date Signed: ___________________</span>
        </div>
      </div>
    </div>
  </div>
</body>
</html>
