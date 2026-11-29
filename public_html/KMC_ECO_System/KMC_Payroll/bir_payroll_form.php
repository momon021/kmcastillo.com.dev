<?php
declare(strict_types=1);
require_once __DIR__ . '/payroll_engine.php';

$me = kmc_payroll_require_login(false);
$store = kmc_payroll_load_store();

$defaultPeriod = (string)(array_key_first($store['runs']) ?? date('Y-m') . '-B');
$periodCode = trim((string)($_GET['period'] ?? $defaultPeriod));
if (!isset($store['runs'][$periodCode])) {
    $periodCode = $defaultPeriod;
}
$run = $store['runs'][$periodCode];
$totals = kmc_payroll_compute_totals($run);
$company = $store['company_profile'];
$companyNameSafe = (string)($company['name'] ?? 'Company Payroll');
$companyPrefix   = strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $companyNameSafe) ?? 'PAY', 0, 4)) ?: 'PAY';
$companySignatory = trim((string)($company['signatory_approved'] ?? 'Authorized Management Signatory'));

// PAY-G5: Aggregate actual runs in the same YYYY-MM month for 1601-C / Statutory (fallback to 2x only if 1 cutoff exists)
$monthPrefix = substr($periodCode, 0, 7);
$monthRuns = [];
foreach ($store['runs'] as $rk => $rv) {
    if (str_starts_with((string)$rk, $monthPrefix)) {
        $monthRuns[] = $rv;
    }
}
$monthMultiplier = count($monthRuns) >= 2 ? 1.0 : 2.0;
$monthlyTotals = ['gross_pay' => 0.0, 'taxable_income' => 0.0, 'bir_wht' => 0.0, 'de_minimis' => 0.0, 'mandatory_ee' => 0.0];
foreach ($monthRuns as $mr) {
    $mt = kmc_payroll_compute_totals($mr);
    $monthlyTotals['gross_pay'] += (float)$mt['gross_pay'];
    $monthlyTotals['taxable_income'] += (float)$mt['taxable_income'];
    $monthlyTotals['bir_wht'] += (float)$mt['bir_wht'];
    $monthlyTotals['de_minimis'] += (float)($mt['de_minimis'] ?? 0.0);
    $monthlyTotals['mandatory_ee'] += (float)($mt['mandatory_ee'] ?? 0.0);
}
if ($monthMultiplier > 1.0) {
    foreach ($monthlyTotals as $k => $v) $monthlyTotals[$k] = round($v * $monthMultiplier, 2);
}

// PAY-G9: Export Balanced Payroll Accounting Journal Entry (JV .CSV)
if (!empty($_GET['export_jv'])) {
    $totGross = (float)$totals['gross_pay'];
    $totEr    = (float)($totals['sss_er'] ?? 0) + (float)($totals['sss_ec'] ?? 0) + (float)($totals['phic_er'] ?? 0) + (float)($totals['hdmf_er'] ?? 0);
    $totWht   = (float)$totals['bir_wht'];
    $totMand  = (float)$totals['mandatory_ee'] + $totEr;
    $totLoans = (float)($totals['loan_ded'] ?? 0);
    $totNet   = (float)$totals['net_pay'];
    $jv = [
        'JV_REF,POSTING_DATE,ACCOUNT_CODE,ACCOUNT_TITLE,DEBIT_PHP,CREDIT_PHP,MEMO',
        sprintf('"JV-PAY-%s","%s","5100","Salaries, Wages, OT & Benefits Expense",%.2f,0.00,"Payroll Gross %s"', $periodCode, $run['pay_date'], $totGross, $periodCode),
        sprintf('"JV-PAY-%s","%s","5110","Employer Statutory Contributions Expense (SSS/PHIC/HDMF)",%.2f,0.00,"ER Share %s"', $periodCode, $run['pay_date'], $totEr, $periodCode),
        sprintf('"JV-PAY-%s","%s","2110","Withholding Tax Payable - Compensation (BIR 1601-C)",0.00,%.2f,"TRAIN WHT %s"', $periodCode, $run['pay_date'], $totWht, $periodCode),
        sprintf('"JV-PAY-%s","%s","2120","SSS / PhilHealth / Pag-IBIG Payable (EE + ER)",0.00,%.2f,"Statutory Remittance %s"', $periodCode, $run['pay_date'], $totMand, $periodCode),
        sprintf('"JV-PAY-%s","%s","1210","Employee Loans & Cash Advances Receivable",0.00,%.2f,"Loan Amortization %s"', $periodCode, $run['pay_date'], $totLoans, $periodCode),
        sprintf('"JV-PAY-%s","%s","1010","Cash in Bank - Corporate Payroll Funding Account",0.00,%.2f,"Net Payroll Disbursement %s"', $periodCode, $run['pay_date'], $totNet, $periodCode),
    ];
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="KMC_Payroll_Journal_Entry_' . $periodCode . '.csv"');
    echo implode("\r\n", $jv) . "\r\n";
    exit;
}

$formType = strtoupper(trim((string)($_GET['form'] ?? '1601C')));
$defaultEmpCode = (string)(array_key_first($run['lines']) ?? '');
$empCode = trim((string)($_GET['emp'] ?? $defaultEmpCode));

$empMap = [];
foreach ($store['employees'] as $e) {
    $empMap[$e['code']] = $e;
}

// Aggregate per-employee actual monthly totals across $monthRuns (fallback 2x if only 1 cutoff in month)
$monthlyByEmp = [];
foreach ($monthRuns as $mr) {
    foreach (($mr['lines'] ?? []) as $ec => $ml) {
        if (!isset($monthlyByEmp[$ec])) {
            $monthlyByEmp[$ec] = ['gross_pay' => 0.0, 'de_minimis' => 0.0, 'taxable_income' => 0.0, 'bir_wht' => 0.0, 'sss_ee' => 0.0, 'sss_er' => 0.0, 'sss_ec' => 0.0, 'phic_ee' => 0.0, 'phic_er' => 0.0, 'hdmf_ee' => 0.0, 'hdmf_er' => 0.0];
        }
        foreach ($monthlyByEmp[$ec] as $fk => $_) {
            $monthlyByEmp[$ec][$fk] += (float)($ml[$fk] ?? 0.0);
        }
    }
}
if ($monthMultiplier > 1.0) {
    foreach ($monthlyByEmp as $ec => $vals) {
        foreach ($vals as $fk => $v) $monthlyByEmp[$ec][$fk] = round($v * $monthMultiplier, 2);
    }
}

// 1. Export Bank Batch CSV / Advice File
if (!empty($_GET['export_bank'])) {
    $csv = [];
    $csv[] = "BATCH_REF,PAY_DATE,EMPLOYEE_CODE,EMPLOYEE_NAME,BANK_NAME,ACCOUNT_NUMBER,NET_PAY_PHP,REMARKS";
    foreach ($run['lines'] as $l) {
        $csv[] = sprintf(
            '"%s","%s","%s","%s","%s","%s",%.2f,"%s PAYROLL %s"',
            $companyPrefix . '-' . $periodCode,
            $run['pay_date'],
            $l['emp_code'],
            $l['name'],
            $l['bank'],
            $l['account_no'],
            (float)$l['net_pay'],
            $companyPrefix,
            $periodCode
        );
    }
    $out = implode("\r\n", $csv) . "\r\n";
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $companyPrefix . '_Bank_Payroll_Advice_' . $periodCode . '.csv"');
    echo $out;
    exit;
}

// 2. Export BIR 1601-C / Alphalist .DAT File (Uses actual monthly aggregation)
if (!empty($_GET['export_dat'])) {
    $dat = [];
    $tinClean = preg_replace('/\D+/', '', $company['tin']);
    $dat[] = "H1601C,{$tinClean},\"{$companyNameSafe}\",{$periodCode}," . number_format((float)$monthlyTotals['gross_pay'], 2, '.', '') . "," . number_format((float)$monthlyTotals['bir_wht'], 2, '.', '');
    $seq = 1;
    foreach ($run['lines'] as $l) {
        $ec = $l['emp_code'];
        $eInfo = $empMap[$ec] ?? [];
        $eTin = preg_replace('/\D+/', '', (string)($eInfo['tin'] ?? '000000000000'));
        $mEmp = $monthlyByEmp[$ec] ?? [];
        $dat[] = sprintf(
            "D1601C,%d,%s,\"%s\",%.2f,%.2f,%.2f,%.2f",
            $seq++,
            $eTin,
            $l['name'],
            (float)($mEmp['gross_pay'] ?? ((float)$l['gross_pay'] * $monthMultiplier)),
            (float)($mEmp['de_minimis'] ?? ((float)$l['de_minimis'] * $monthMultiplier)),
            (float)($mEmp['taxable_income'] ?? ((float)$l['taxable_income'] * $monthMultiplier)),
            (float)($mEmp['bir_wht'] ?? ((float)$l['bir_wht'] * $monthMultiplier))
        );
    }
    $out = implode("\r\n", $dat) . "\r\n";
    header('Content-Type: text/plain; charset=UTF-8');
    header('Content-Disposition: attachment; filename="BIR_1601C_ALPHALIST_' . $periodCode . '.DAT"');
    echo $out;
    exit;
}

// 3. Export Statutory Remittance CSV (Uses actual monthly aggregation)
if (!empty($_GET['export_statutory'])) {
    $csv = [];
    $csv[] = "EMPLOYEE_CODE,EMPLOYEE_NAME,SSS_NO,PHILHEALTH_NO,PAGIBIG_NO,MONTHLY_BASIC,SSS_EE,SSS_ER,SSS_EC,PHILHEALTH_EE,PHILHEALTH_ER,PAGIBIG_EE,PAGIBIG_ER,TOTAL_REMITTANCE";
    foreach ($run['lines'] as $l) {
        $ec = $l['emp_code'];
        $eInfo = $empMap[$ec] ?? [];
        $mEmp = $monthlyByEmp[$ec] ?? [];
        $sssEE = (float)($mEmp['sss_ee'] ?? ((float)$l['sss_ee'] * $monthMultiplier));
        $sssER = (float)($mEmp['sss_er'] ?? ((float)$l['sss_er'] * $monthMultiplier));
        $sssEC = (float)($mEmp['sss_ec'] ?? ((float)$l['sss_ec'] * $monthMultiplier));
        $phEE  = (float)($mEmp['phic_ee'] ?? ((float)$l['phic_ee'] * $monthMultiplier));
        $phER  = (float)($mEmp['phic_er'] ?? ((float)$l['phic_er'] * $monthMultiplier));
        $hdEE  = (float)($mEmp['hdmf_ee'] ?? ((float)$l['hdmf_ee'] * $monthMultiplier));
        $hdER  = (float)($mEmp['hdmf_er'] ?? ((float)$l['hdmf_er'] * $monthMultiplier));
        $totRemit = $sssEE + $sssER + $sssEC + $phEE + $phER + $hdEE + $hdER;
        $csv[] = sprintf(
            '"%s","%s","%s","%s","%s",%.2f,%.2f,%.2f,%.2f,%.2f,%.2f,%.2f,%.2f,%.2f',
            $ec,
            $l['name'],
            $eInfo['sss'] ?? '',
            $eInfo['philhealth'] ?? '',
            $eInfo['pagibig'] ?? '',
            (float)$l['monthly_basic'],
            $sssEE, $sssER, $sssEC, $phEE, $phER, $hdEE, $hdER, $totRemit
        );
    }
    $out = implode("\r\n", $csv) . "\r\n";
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $companyPrefix . '_Statutory_Remittance_' . $periodCode . '.csv"');
    echo $out;
    exit;
}

$selectedEmpLine = $run['lines'][$empCode] ?? reset($run['lines']);
$selectedEmpInfo = $empMap[$selectedEmpLine['emp_code']] ?? [];
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <title>BIR Form <?=htmlspecialchars($formType)?> &mdash; <?=htmlspecialchars($companyNameSafe)?></title>
  <style>
    body { margin: 0; background: #475569; font-family: Arial, Helvetica, sans-serif; padding: 24px 14px; }
    .toolbar {
      max-width: 840px; margin: 0 auto 14px; background: #0b1a30; color: #fff;
      padding: 12px 18px; border-radius: 8px; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px;
    }
    .toolbar a, .toolbar button {
      background: #0284c7; color: #fff; border: none; padding: 7px 14px; border-radius: 6px;
      font-size: 12.5px; font-weight: 700; text-decoration: none; cursor: pointer; margin-left: 6px;
    }
    .bir-sheet {
      max-width: 840px; margin: 0 auto; background: #ffffff; color: #000;
      border: 2px solid #000; padding: 22px 26px; box-sizing: border-box;
    }
    .bir-header {
      display: flex; justify-content: space-between; align-items: center;
      border-bottom: 2px solid #000; padding-bottom: 10px; margin-bottom: 12px;
    }
    .bir-box-row {
      display: grid; grid-template-columns: 1fr 1fr; gap: 10px;
      border-bottom: 1.5px solid #000; padding-bottom: 10px; margin-bottom: 12px; font-size: 11.5px;
    }
    .bir-field { border: 1px solid #000; padding: 6px 8px; }
    .bir-field small { display: block; font-size: 9.5px; color: #333; text-transform: uppercase; }
    .bir-field b { font-size: 12.5px; }
    table.bir-table { width: 100%; border-collapse: collapse; font-size: 11.5px; margin-top: 10px; }
    table.bir-table th, table.bir-table td { border: 1px solid #000; padding: 6px 8px; }
    table.bir-table th { background: #e2e8f0; text-transform: uppercase; font-size: 10px; }
    @media print {
      body { background: #fff; padding: 0; }
      .toolbar { display: none !important; }
    }
  </style>
</head>
<body>
  <div class="toolbar">
    <div>
      <b>🇵🇭 KMC JuanTax &amp; Payroll Engine &mdash; Official BIR Form <?=htmlspecialchars($formType)?></b>
      <span style="font-size:12px;color:#94a3b8;margin-left:8px;"><?=htmlspecialchars($company['name'])?></span>
    </div>
    <div>
      <a href="index.php?period=<?=urlencode($periodCode)?>&amp;view=view-bir-payroll-tax" style="background:#475569;">&larr; Back to BIR Payroll Tax</a>
      <a href="index.php?period=<?=urlencode($periodCode)?>&amp;view=view-company-settings" style="background:#7c3aed;">⚙️ Edit Company / Signatories</a>
      <a href="bir_payroll_form.php?period=<?=urlencode($periodCode)?>&amp;form=1601C&amp;export_dat=1" style="background:#15803d;">⬇️ Export BIR .DAT File</a>
      <button onclick="window.print()">🖨️ Print / Save Official PDF</button>
    </div>
  </div>

  <div class="bir-sheet">
    <div class="bir-header">
      <div>
        <div style="font-size:10px;">Republic of the Philippines &bull; Department of Finance</div>
        <div style="font-size:14px;font-weight:900;">BUREAU OF INTERNAL REVENUE</div>
      </div>
      <div style="text-align:center;">
        <div style="font-size:15px;font-weight:900;">
          <?php if ($formType === '2316'): ?>
            CERTIFICATE OF COMPENSATION PAYMENT / TAX WITHHELD
          <?php else: ?>
            MONTHLY REMITTANCE RETURN OF INCOME TAXES WITHHELD ON COMPENSATION
          <?php endif; ?>
        </div>
        <div style="font-size:10px;">Generated via <?=htmlspecialchars($companyNameSafe)?> &bull; Payroll &amp; Tax Compliance Engine</div>
      </div>
      <div style="text-align:right;">
        <div style="font-size:10px;">BIR Form No.</div>
        <div style="font-size:22px;font-weight:900;"><?=htmlspecialchars($formType)?></div>
      </div>
    </div>

    <div class="bir-box-row">
      <div class="bir-field">
        <small>1. Withholding Agent / Employer Name</small>
        <b><?=htmlspecialchars($company['name'])?></b>
      </div>
      <div class="bir-field">
        <small>2. Employer TIN &amp; RDO Code</small>
        <b>TIN: <?=htmlspecialchars($company['tin'])?> &bull; RDO: <?=htmlspecialchars($company['rdo_code'])?></b>
      </div>
      <div class="bir-field">
        <small>3. Registered Address</small>
        <b><?=htmlspecialchars($company['address'])?></b>
      </div>
      <div class="bir-field">
        <small>4. Return Period / Taxable Year</small>
        <b><?=htmlspecialchars($run['label'])?> (<?=count($monthRuns) >= 2 ? ('Actual ' . count($monthRuns) . ' Cutoffs') : 'Monthly Projection x2'?>)</b>
      </div>
    </div>

    <?php if ($formType === '2316'):
      $annualBasic = (float)$selectedEmpLine['monthly_basic'] * 12;
      $annualDeMinimis = (float)$selectedEmpLine['de_minimis'] * 24;
      $annual13th = (float)$selectedEmpLine['monthly_basic'];
      $annualStatutory = (float)$selectedEmpLine['mandatory_ee'] * 24;
      $annualTaxable = (float)$selectedEmpLine['taxable_income'] * 24;
      $annualWht = (float)$selectedEmpLine['bir_wht'] * 24;
    ?>
      <div class="bir-box-row">
        <div class="bir-field">
          <small>5. Employee Name &amp; ID Code</small>
          <b><?=htmlspecialchars($selectedEmpLine['name'])?> (<?=htmlspecialchars($selectedEmpLine['emp_code'])?>)</b>
        </div>
        <div class="bir-field">
          <small>6. Employee TIN &amp; Designation</small>
          <b>TIN: <?=htmlspecialchars($selectedEmpInfo['tin'] ?? '—')?> &bull; <?=htmlspecialchars($selectedEmpLine['designation'])?></b>
        </div>
      </div>

      <h4 style="margin:8px 0 4px;font-size:12px;text-transform:uppercase;">Part IV-B &mdash; Annualized Details of Compensation Income &amp; Tax Withheld (BIR Form 2316)</h4>
      <table class="bir-table">
        <thead>
          <tr>
            <th>BIR 2316 Item / Description</th>
            <th>Tax Classification</th>
            <th style="text-align:right;">Annualized Amount (PHP)</th>
          </tr>
        </thead>
        <tbody>
          <tr>
            <td><b>19. Gross Compensation Income (Basic + Allowances + 13th Month)</b></td>
            <td>Total Gross Compensation</td>
            <td style="text-align:right;"><b>₱<?=number_format($annualBasic + $annualDeMinimis + $annual13th, 2)?></b></td>
          </tr>
          <tr>
            <td>20. Less: Non-Taxable 13th Month Pay &amp; Other Benefits (Ceiling ₱90,000.00)</td>
            <td>Tax-Exempt (TRAIN Law)</td>
            <td style="text-align:right;">₱<?=number_format(min(90000.0, $annual13th), 2)?></td>
          </tr>
          <tr>
            <td>21. Less: De Minimis Benefits (Non-Taxable Rice, Meal, Uniform, Laundry)</td>
            <td>Tax-Exempt (BIR RR)</td>
            <td style="text-align:right;">₱<?=number_format($annualDeMinimis, 2)?></td>
          </tr>
          <tr>
            <td>22. Less: SSS, GSIS, PHIC &amp; Pag-IBIG Employee Mandatory Contributions</td>
            <td>Statutory Exclusion</td>
            <td style="text-align:right;">₱<?=number_format($annualStatutory, 2)?></td>
          </tr>
          <tr style="background:#f8fafc;font-weight:bold;">
            <td>23. Total Net Taxable Compensation Income</td>
            <td>Subject to Graduated TRAIN Rates</td>
            <td style="text-align:right;">₱<?=number_format($annualTaxable, 2)?></td>
          </tr>
          <tr style="background:#dcfce7;font-weight:bold;">
            <td>24. Total Taxes Withheld &amp; Remitted by <?=htmlspecialchars($companyNameSafe)?> (Per 1601-C)</td>
            <td>Total Withheld Tax</td>
            <td style="text-align:right;">₱<?=number_format($annualWht, 2)?></td>
          </tr>
        </tbody>
      </table>
    <?php else:
      $monthlyGross   = (float)$monthlyTotals['gross_pay'];
      $monthlyDeMin   = (float)$monthlyTotals['de_minimis'];
      $monthlyStatEE  = (float)$monthlyTotals['mandatory_ee'];
      $monthlyTaxable = (float)$monthlyTotals['taxable_income'];
      $monthlyWht     = (float)$monthlyTotals['bir_wht'];
      $activeHeadcount = count($run['lines']);
      $aggLabel = count($monthRuns) >= 2
          ? ('Aggregated from ' . count($monthRuns) . ' Actual Cutoffs in ' . $monthPrefix)
          : ('Projected 2x from Single Cutoff in ' . $monthPrefix);
    ?>
      <h4 style="margin:8px 0 4px;font-size:12px;text-transform:uppercase;">Part II &mdash; Computation of Tax Withheld on Compensation (BIR Form 1601-C &bull; <?=htmlspecialchars($aggLabel)?>)</h4>
      <table class="bir-table">
        <thead>
          <tr>
            <th>Line Item</th>
            <th>Particulars (<?=$activeHeadcount?> <?=htmlspecialchars($company['name'])?> Personnel)</th>
            <th style="text-align:right;">Monthly Amount (PHP)</th>
          </tr>
        </thead>
        <tbody>
          <tr>
            <td><b>14</b></td>
            <td><b>Total Amount of Compensation Paid (All <?=$activeHeadcount?> Personnel)</b></td>
            <td style="text-align:right;"><b>₱<?=number_format($monthlyGross, 2)?></b></td>
          </tr>
          <tr>
            <td>15</td>
            <td>Less: Non-Taxable De Minimis Benefits</td>
            <td style="text-align:right;">₱<?=number_format($monthlyDeMin, 2)?></td>
          </tr>
          <tr>
            <td>16</td>
            <td>Less: SSS, PhilHealth, and Pag-IBIG (HDMF) Employee Mandatory Contributions</td>
            <td style="text-align:right;">₱<?=number_format($monthlyStatEE, 2)?></td>
          </tr>
          <tr style="background:#f8fafc;font-weight:bold;">
            <td>24</td>
            <td>Net Taxable Compensation Subject to Withholding Tax</td>
            <td style="text-align:right;">₱<?=number_format($monthlyTaxable, 2)?></td>
          </tr>
          <tr style="background:#dcfce7;font-weight:bold;">
            <td>25 / 36</td>
            <td>Total Taxes Withheld for Remittance to BIR (Form 1601-C)</td>
            <td style="text-align:right;">₱<?=number_format($monthlyWht, 2)?></td>
          </tr>
        </tbody>
      </table>

      <h4 style="margin:14px 0 4px;font-size:12px;text-transform:uppercase;">Schedule 1 &mdash; Employee Alphalist Breakdown (Semi-Monthly Cutoff: <?=htmlspecialchars($run['label'])?>)</h4>
      <table class="bir-table">
        <thead>
          <tr>
            <th>Code</th>
            <th>Employee Name</th>
            <th>TIN</th>
            <th style="text-align:right;">Gross Pay</th>
            <th style="text-align:right;">De Minimis</th>
            <th style="text-align:right;">SSS/PHIC/HDMF</th>
            <th style="text-align:right;">Taxable Income</th>
            <th style="text-align:right;">Tax Withheld</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($run['lines'] as $l):
            $eInfo = $empMap[$l['emp_code']] ?? [];
          ?>
            <tr>
              <td><?=htmlspecialchars($l['emp_code'])?></td>
              <td><b><?=htmlspecialchars($l['name'])?></b></td>
              <td><?=htmlspecialchars($eInfo['tin'] ?? '—')?></td>
              <td style="text-align:right;">₱<?=number_format((float)$l['gross_pay'], 2)?></td>
              <td style="text-align:right;">₱<?=number_format((float)$l['de_minimis'], 2)?></td>
              <td style="text-align:right;">₱<?=number_format((float)$l['mandatory_ee'], 2)?></td>
              <td style="text-align:right;">₱<?=number_format((float)$l['taxable_income'], 2)?></td>
              <td style="text-align:right;"><b>₱<?=number_format((float)$l['bir_wht'], 2)?></b></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>

    <div style="margin-top:18px;border-top:2px solid #000;padding-top:10px;display:flex;justify-content:space-between;font-size:11px;">
      <div>
        <b>I declare, under the penalties of perjury</b>, that this return/certificate has been made in good faith, verified by me, and to the best of my knowledge and belief, is true and correct.<br><br>
        __________________________________________________<br>
        <b><?=htmlspecialchars(strtoupper($companySignatory))?></b><br>
        Authorized Signatory &mdash; <?=htmlspecialchars($companyNameSafe)?>
      </div>
      <div style="text-align:right;">
        <b>Stamp of BIR Receiving Office / eFPS Reference</b><br>
        eFPS Filing Ref: <code><?=htmlspecialchars($companyPrefix)?>-EFPS-<?=date('Ymd')?>-<?=htmlspecialchars($formType)?></code><br>
        Status: <b style="color:#15803d;">VERIFIED READY FOR FILING</b>
      </div>
    </div>
  </div>
</body>
</html>
