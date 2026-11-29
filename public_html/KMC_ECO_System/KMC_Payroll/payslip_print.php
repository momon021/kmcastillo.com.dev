<?php
declare(strict_types=1);
require_once __DIR__ . '/payroll_engine.php';

$me = kmc_payroll_require_login(true);
$store = kmc_payroll_load_store();

$defaultPeriod = (string)(array_key_first($store['runs']) ?? date('Y-m') . '-B');
$periodCode = trim((string)($_GET['period'] ?? $defaultPeriod));
if (!isset($store['runs'][$periodCode])) {
    $periodCode = $defaultPeriod;
}
$run = $store['runs'][$periodCode];
$empCode = trim((string)($_GET['emp'] ?? ''));
$batchAll = !empty($_GET['batch']);

// PAY-G1b: Enforce payslip ownership for Level 3 Staff
$isPayrollAdmin = kmc_payroll_is_admin_or_hr($me);
if (!$isPayrollAdmin) {
    $ownNormCode = kmc_payroll_normalize_emp_code(
        (string)($me['code'] ?? ''),
        (string)($me['name'] ?? ''),
        (string)($me['email'] ?? '')
    );
    if ($batchAll || ($empCode !== '' && strtoupper($empCode) !== strtoupper($ownNormCode))) {
        http_response_code(403);
        echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>403 Payslip Access Denied</title></head>'
            . '<body style="font-family:Segoe UI,Arial,sans-serif;padding:40px;text-align:center;">'
            . '<h2 style="color:#b91c1c;">403 Access Restricted — Own Payslip Only</h2>'
            . '<p>You are only authorized to view your own digital payslip (' . htmlspecialchars($ownNormCode, ENT_QUOTES, 'UTF-8') . ').</p>'
            . '<p><a href="../Human%20Resources%20Information%20System/index.php">Return to HRIS</a></p></body></html>';
        exit;
    }
    $empCode = $ownNormCode;
    $runStLow = strtolower(trim((string)($run['status'] ?? '')));
    $lineStLow = strtolower(trim((string)($run['lines'][$empCode]['line_status'] ?? '')));
    $approvedStatuses = ['approved', 'disbursed', 'paid', 'paid / released', 'completed', 'released'];
    if (!in_array($runStLow, $approvedStatuses, true) && !in_array($lineStLow, $approvedStatuses, true)) {
        http_response_code(403);
        echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Payslip Pending Approval</title></head>'
            . '<body style="font-family:Segoe UI,Arial,sans-serif;padding:40px;text-align:center;">'
            . '<h2 style="color:#b45309;">Payslip Not Yet Released</h2>'
            . '<p>This payroll cutoff (' . htmlspecialchars((string)($run['label'] ?? $periodCode), ENT_QUOTES, 'UTF-8') . ') is currently <b>' . htmlspecialchars((string)($run['status'] ?? 'Draft'), ENT_QUOTES, 'UTF-8') . '</b> and has not yet been approved by Payroll.</p>'
            . '<p><a href="../Human%20Resources%20Information%20System/index.php">Return to HRIS</a></p></body></html>';
        exit;
    }
}

$empMap = [];
foreach ($store['employees'] as $e) {
    $empMap[$e['code']] = $e;
}

$customItems = $store['custom_items'] ?? [];
$customMap = [];
foreach ($customItems as $ci) {
    $customMap[$ci['code']] = $ci;
}

$targetLines = [];
if ($batchAll) {
    $targetLines = array_values($run['lines']);
} elseif (isset($run['lines'][$empCode])) {
    $targetLines = [$run['lines'][$empCode]];
} else {
    $firstLine = reset($run['lines']);
    if ($firstLine) $targetLines = [$firstLine];
}

$company = $store['company_profile'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <title>Official Payslip &mdash; <?=htmlspecialchars($run['label'])?> | <?=htmlspecialchars($company['name'])?></title>
  <style>
    body {
      margin: 0;
      background: #334155;
      font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Arial, sans-serif;
      padding: 24px 14px;
      color: #0f172a;
    }
    .toolbar {
      max-width: 860px;
      margin: 0 auto 16px;
      background: #0B132B;
      color: #fff;
      padding: 12px 20px;
      border-radius: 10px;
      display: flex;
      justify-content: space-between;
      align-items: center;
      flex-wrap: wrap;
      gap: 10px;
    }
    .toolbar a, .toolbar button {
      background: #1D4ED8;
      color: #fff;
      border: none;
      padding: 8px 14px;
      border-radius: 6px;
      font-size: 12.5px;
      font-weight: 700;
      text-decoration: none;
      cursor: pointer;
      margin-left: 6px;
    }
    .slip-sheet {
      max-width: 860px;
      margin: 0 auto 24px;
      background: #fff;
      border: 2px solid #0B132B;
      border-radius: 10px;
      padding: 26px 30px;
      box-sizing: border-box;
      page-break-after: always;
    }
    .slip-head {
      display: flex;
      justify-content: space-between;
      align-items: flex-start;
      border-bottom: 2px solid #0B132B;
      padding-bottom: 14px;
      margin-bottom: 14px;
    }
    .meta-grid {
      display: grid;
      grid-template-columns: repeat(4, 1fr);
      gap: 10px;
      background: #f8fafc;
      border: 1px solid #cbd5e1;
      border-radius: 8px;
      padding: 12px 16px;
      margin-bottom: 16px;
      font-size: 12px;
    }
    .meta-grid small {
      display: block;
      color: #64748b;
      font-size: 10px;
      text-transform: uppercase;
      font-weight: 700;
    }
    .meta-grid b {
      color: #0f172a;
      font-size: 12.5px;
    }
    .cols-2 {
      display: grid;
      grid-template-columns: 1fr 1fr;
      gap: 16px;
      margin-bottom: 16px;
    }
    .box {
      border: 1px solid #cbd5e1;
      border-radius: 8px;
      overflow: hidden;
    }
    .box-head {
      background: #0B132B;
      color: #fff;
      padding: 8px 12px;
      font-size: 11px;
      font-weight: 800;
      text-transform: uppercase;
      letter-spacing: 0.05em;
    }
    .row-line {
      display: flex;
      justify-content: space-between;
      padding: 7px 12px;
      font-size: 12px;
      border-bottom: 1px solid #f1f5f9;
    }
    .row-line.total {
      background: #f8fafc;
      font-weight: 800;
      border-top: 1.5px solid #cbd5e1;
    }
    .net-bar {
      background: #0B132B;
      color: #fff;
      padding: 14px 20px;
      border-radius: 8px;
      display: flex;
      justify-content: space-between;
      align-items: center;
      margin-bottom: 16px;
    }
    .sig-row {
      display: grid;
      grid-template-columns: 1fr 1fr 1fr;
      gap: 24px;
      margin-top: 26px;
      font-size: 11.5px;
      text-align: center;
    }
    .sig-line {
      border-top: 1px solid #334155;
      padding-top: 5px;
      margin-top: 28px;
    }
    @media print {
      body { background: #fff; padding: 0; }
      .toolbar { display: none !important; }
      .slip-sheet { border: 1.5px solid #000; margin: 0 auto 18px; }
    }
  </style>
</head>
<body>
  <div class="toolbar">
    <div>
      <b>🧾 Official Payslip Generator</b>
      <span style="font-size:12px;color:#94a3b8;margin-left:8px;"><?=htmlspecialchars($run['label'])?> (<?=count($targetLines)?> Payslip<?=count($targetLines)>1?'s':''?>)</span>
    </div>
    <div>
      <a href="index.php?period=<?=urlencode($periodCode)?>&amp;view=view-digital-payslips" style="background:#475569;">&larr; Back to Payroll System</a>
      <?php if (!$batchAll): ?>
        <a href="payslip_print.php?period=<?=urlencode($periodCode)?>&amp;batch=1" style="background:#0f766e;">📚 View All Payslips</a>
      <?php endif; ?>
      <button onclick="window.print()">🖨️ Print / Save Official PDF</button>
    </div>
  </div>

  <?php foreach ($targetLines as $line):
    $emp = $empMap[$line['emp_code']] ?? [];
    $dynVals = $line['dynamic_items'] ?? [];
  ?>
  <div class="slip-sheet">
    <div class="slip-head">
      <div>
        <div style="font-size:16px;font-weight:900;color:#0B132B;"><?=htmlspecialchars($company['name'])?></div>
        <div style="font-size:11.5px;color:#475569;margin-top:2px;">TIN: <?=htmlspecialchars($company['tin'])?> &bull; RDO: <?=htmlspecialchars($company['rdo_code'])?> &bull; <?=htmlspecialchars($company['address'])?></div>
        <div style="font-size:11px;color:#1D4ED8;font-weight:700;margin-top:3px;">CONFIDENTIAL DIGITAL PAYSLIP &mdash; <?=htmlspecialchars(strtoupper($company['pay_frequency'] ?? 'SEMI-MONTHLY'))?> COMPENSATION ADVICE</div>
      </div>
      <div style="text-align:right;">
        <div style="font-size:12px;font-weight:800;color:#1D4ED8;"><?=htmlspecialchars($run['label'])?></div>
        <div style="font-size:11px;color:#64748b;">Pay Date: <b><?=htmlspecialchars($run['pay_date'])?></b></div>
        <div style="font-size:11px;color:#15803d;font-weight:700;margin-top:2px;">Status: <?=htmlspecialchars($line['line_status'])?></div>
      </div>
    </div>

    <div class="meta-grid">
      <div><small>Employee Name &amp; ID</small><b><?=htmlspecialchars($line['name'])?> (<?=htmlspecialchars($line['emp_code'])?>)</b></div>
      <div><small>Department / Team</small><b><?=htmlspecialchars($line['team'])?></b></div>
      <div><small>Designation</small><b><?=htmlspecialchars($line['designation'])?></b></div>
      <div><small>Bank &amp; Account No.</small><b><?=htmlspecialchars($line['bank'])?> &bull; <?=htmlspecialchars($line['account_no'])?></b></div>
      <div><small>Monthly Basic Rate</small><b>₱<?=number_format((float)$line['monthly_basic'], 2)?></b></div>
      <div><small>TIN / SSS No.</small><b><?=htmlspecialchars($emp['tin'] ?? '—')?> / <?=htmlspecialchars($emp['sss'] ?? '—')?></b></div>
      <div><small>PhilHealth / Pag-IBIG</small><b><?=htmlspecialchars($emp['philhealth'] ?? '—')?> / <?=htmlspecialchars($emp['pagibig'] ?? '—')?></b></div>
      <div><small>Days Worked / OT Hrs</small><b><?=number_format((float)$line['days_worked'], 1)?> days / <?=number_format((float)$line['ot_hours'], 1)?> hrs OT</b></div>
    </div>

    <div class="cols-2">
      <div class="box">
        <div class="box-head">Gross Earnings, Dynamic Pay &amp; Allowances</div>
        <?php
          $fullSemiBasicSlip = round(((float)($line['monthly_basic'] ?? 0)) / 2.0, 2);
          $actualSemiBasicSlip = (float)($line['semi_basic'] ?? 0);
          $absentLwopDedSlip = max(0.0, round($fullSemiBasicSlip - $actualSemiBasicSlip, 2));
          $displayBasicSlip = $absentLwopDedSlip > 0.01 ? $fullSemiBasicSlip : $actualSemiBasicSlip;
          $absentNoteSlip = !empty($line['remarks']) ? (string)$line['remarks'] : (number_format((float)$line['days_worked'], 2) . ' days rendered');
        ?>
        <div class="row-line"><span>Basic Pay (<?=htmlspecialchars($company['pay_frequency'] ?? 'Semi-Monthly')?>)</span><b>₱<?=number_format($displayBasicSlip, 2)?></b></div>
        <?php if ($absentLwopDedSlip > 0.01): ?>
          <div class="row-line"><span>Less: Absent / Missing DTR / LWOP <small style="color:#64748b;">(<?=htmlspecialchars($absentNoteSlip)?>)</small></span><b style="color:#b91c1c;">(₱<?=number_format($absentLwopDedSlip, 2)?>)</b></div>
        <?php endif; ?>
        <div class="row-line"><span>Overtime Pay (<?=number_format((float)$line['ot_hours'], 1)?> hrs)</span><b>₱<?=number_format((float)$line['overtime_pay'], 2)?></b></div>
        <?php if (!empty($line['holiday_pay']) && (float)$line['holiday_pay'] > 0): ?>
          <div class="row-line"><span>Holiday / Rest Day Pay (<?=number_format((float)$line['holiday_hours'], 1)?> hrs)</span><b>₱<?=number_format((float)$line['holiday_pay'], 2)?></b></div>
        <?php endif; ?>
        <?php if (!empty($line['night_diff_pay']) && (float)$line['night_diff_pay'] > 0): ?>
          <div class="row-line"><span>Night Differential Pay (<?=number_format((float)$line['night_diff_hours'], 1)?> hrs)</span><b>₱<?=number_format((float)$line['night_diff_pay'], 2)?></b></div>
        <?php endif; ?>
        <div class="row-line"><span>Taxable Role Allowance</span><b>₱<?=number_format((float)$line['taxable_allowance'], 2)?></b></div>
        <div class="row-line"><span>De Minimis Benefits (Non-Taxable)</span><b>₱<?=number_format((float)$line['de_minimis'], 2)?></b></div>
        <?php foreach ($customMap as $cCode => $cInfo):
          if ($cInfo['category'] === 'deduction') continue;
          $val = (float)($dynVals[$cCode] ?? 0.0);
          if ($val <= 0) continue;
        ?>
          <div class="row-line">
            <span><?=htmlspecialchars($cInfo['name'])?> <?=$cInfo['category']==='earning_nontaxable' ? '(Exempt)' : ''?></span>
            <b style="color:#15803d;">+₱<?=number_format($val, 2)?></b>
          </div>
        <?php endforeach; ?>
        <div class="row-line"><span>Less: Tardiness / Undertime (<?=(int)$line['late_mins']?> mins)</span><b style="color:#b91c1c;">(₱<?=number_format((float)$line['tardiness_ded'], 2)?>)</b></div>
        <div class="row-line total"><span>TOTAL GROSS EARNINGS</span><span>₱<?=number_format((float)$line['gross_pay'], 2)?></span></div>
      </div>

      <div class="box">
        <div class="box-head" style="background:#7f1d1d;">Statutory, Tax &amp; Loan Deductions</div>
        <div class="row-line"><span>SSS Employee Share</span><b>₱<?=number_format((float)$line['sss_ee'], 2)?></b></div>
        <div class="row-line"><span>PhilHealth Employee Share</span><b>₱<?=number_format((float)$line['phic_ee'], 2)?></b></div>
        <div class="row-line"><span>Pag-IBIG (HDMF) Employee Fund</span><b>₱<?=number_format((float)$line['hdmf_ee'], 2)?></b></div>
        <div class="row-line"><span>BIR Withholding Tax (TRAIN Law)</span><b>₱<?=number_format((float)$line['bir_wht'], 2)?></b></div>
        <div class="row-line"><span>SSS / Pag-IBIG Loan &amp; Cash Advance</span><b>₱<?=number_format((float)$line['loan_ded'], 2)?></b></div>
        <?php foreach ($customMap as $cCode => $cInfo):
          if ($cInfo['category'] !== 'deduction') continue;
          $val = (float)($dynVals[$cCode] ?? 0.0);
          if ($val <= 0) continue;
        ?>
          <div class="row-line">
            <span><?=htmlspecialchars($cInfo['name'])?></span>
            <b style="color:#b91c1c;">-₱<?=number_format($val, 2)?></b>
          </div>
        <?php endforeach; ?>
        <div class="row-line"><span>Net Taxable Income Basis</span><span style="color:#64748b;">₱<?=number_format((float)$line['taxable_income'], 2)?></span></div>
        <div class="row-line total"><span>TOTAL DEDUCTIONS</span><span style="color:#b91c1c;">-₱<?=number_format((float)$line['total_deductions'], 2)?></span></div>
      </div>
    </div>

    <div class="net-bar">
      <div>
        <div style="font-size:11px;color:#94a3b8;text-transform:uppercase;font-weight:700;">Net Take-Home Pay Credited to <?=htmlspecialchars($line['bank'])?> (<?=htmlspecialchars($line['account_no'])?>)</div>
        <div style="font-size:12px;color:#fbbf24;margin-top:2px;">Employer Statutory Counterpart: SSS ER ₱<?=number_format((float)$line['sss_er'] + (float)$line['sss_ec'], 2)?> &bull; PhilHealth ER ₱<?=number_format((float)$line['phic_er'], 2)?> &bull; Pag-IBIG ER ₱<?=number_format((float)$line['hdmf_er'], 2)?></div>
      </div>
      <div style="font-size:24px;font-weight:900;color:#4ade80;">₱<?=number_format((float)$line['net_pay'], 2)?></div>
    </div>

    <div class="sig-row">
      <div>
        <div class="sig-line"><b><?=htmlspecialchars($company['signatory_prepared'] ?? 'Payroll & Disbursement Team')?></b><br><small style="color:#64748b;">Prepared by</small></div>
      </div>
      <div>
        <div class="sig-line"><b><?=htmlspecialchars($company['signatory_approved'] ?? 'Executive Management')?></b><br><small style="color:#64748b;">Approved by</small></div>
      </div>
      <div>
        <div class="sig-line"><b><?=htmlspecialchars($line['name'])?></b><br><small style="color:#64748b;">Employee Digital Acknowledgment</small></div>
      </div>
    </div>
  </div>
  <?php endforeach; ?>
</body>
</html>
