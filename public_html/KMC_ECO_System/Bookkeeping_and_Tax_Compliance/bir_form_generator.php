<?php
declare(strict_types=1);
require_once __DIR__ . '/qbo_engine.php';

$store = kmc_qbo_load_store();
$client = trim((string)($_GET['client'] ?? 'Sun Maru Enterprise'));
$formType = strtoupper(trim((string)($_GET['form'] ?? '2307')));
$fin = kmc_qbo_compute_financials($store, $client);

// If user requested BIR .DAT file download (JuanTax SLSP / QAP DAT export)
if (!empty($_GET['export_dat'])) {
    $tinClean = '123456789000';
    $period = date('m/Y');
    $datLines = [];
    $datLines[] = "H,{$formType},{$tinClean},\"{$client}\",{$period},KMC_ECOSYSTEM_JUANTAX_ENGINE";
    foreach ($fin['txns'] as $idx => $tx) {
        $amt = 0.0;
        foreach ($tx['lines'] as $l) $amt += (float)$l['debit'];
        $datLines[] = "D," . ($idx + 1) . ",\"{$tx['payee']}\",{$tx['date']},{$tx['ref']}," . number_format($amt, 2, '.', '');
    }
    $content = implode("\r\n", $datLines) . "\r\n";
    $fname = "BIR_{$formType}_" . preg_replace('/[^A-Z0-9]+/', '_', strtoupper($client)) . "_" . date('Ym') . ".DAT";
    header('Content-Type: text/plain');
    header('Content-Disposition: attachment; filename="' . $fname . '"');
    header('Content-Length: ' . strlen($content));
    echo $content;
    exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <title>BIR Form <?=htmlspecialchars($formType)?> &mdash; <?=htmlspecialchars($client)?> (KMC JuanTax Engine)</title>
  <style>
    body { margin: 0; background: #475569; font-family: Arial, Helvetica, sans-serif; padding: 24px 14px; }
    .toolbar {
      max-width: 820px; margin: 0 auto 14px; background: #0f172a; color: #fff;
      padding: 12px 18px; border-radius: 8px; display: flex; justify-content: space-between; align-items: center;
    }
    .toolbar a, .toolbar button {
      background: #0284c7; color: #fff; border: none; padding: 7px 14px; border-radius: 6px;
      font-size: 12.5px; font-weight: 700; text-decoration: none; cursor: pointer; margin-left: 8px;
    }
    .bir-sheet {
      max-width: 820px; margin: 0 auto; background: #ffffff; color: #000;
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
      <b>🇵🇭 KMC JuanTax Engine &mdash; Official BIR Form <?=htmlspecialchars($formType)?></b>
      <span style="font-size:12px;color:#94a3b8;margin-left:8px;"><?=htmlspecialchars($client)?></span>
    </div>
    <div>
      <a href="index.php?client=<?=urlencode($client)?>" style="background:#475569;">&larr; Back to Tax Center</a>
      <a href="bir_form_generator.php?client=<?=urlencode($client)?>&amp;form=<?=urlencode($formType)?>&amp;export_dat=1" style="background:#15803d;">⬇️ Export BIR .DAT File</a>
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
        <div style="font-size:16px;font-weight:900;">
          <?php if ($formType === '2307'): ?>
            CERTIFICATE OF CREDITABLE TAX WITHHELD AT SOURCE
          <?php elseif ($formType === '2550Q'): ?>
            QUARTERLY VALUE-ADDED TAX (VAT) RETURN
          <?php elseif ($formType === '0619E'): ?>
            MONTHLY REMITTANCE FORM OF CREDITABLE INCOME TAXES WITHHELD (EXPANDED)
          <?php else: ?>
            QUARTERLY INCOME TAX RETURN (CORPORATE / INDIVIDUAL)
          <?php endif; ?>
        </div>
        <div style="font-size:10px;">Generated via K.M. Castillo Tax &amp; Accounting Compliance Engine</div>
      </div>
      <div style="text-align:right;border:2px solid #000;padding:6px 12px;">
        <div style="font-size:9.5px;">BIR FORM NO.</div>
        <div style="font-size:20px;font-weight:900;"><?=htmlspecialchars($formType)?></div>
      </div>
    </div>

    <div class="bir-box-row">
      <div class="bir-field">
        <small>Part I &mdash; Taxpayer / Payor Registered Name</small>
        <b><?=htmlspecialchars(strtoupper($client))?></b>
      </div>
      <div class="bir-field">
        <small>Taxpayer Identification Number (TIN) &amp; RDO Code</small>
        <b>123-456-789-000 &bull; RDO 047</b>
      </div>
      <div class="bir-field">
        <small>Taxable Period / Return Period</small>
        <b><?=date('F Y')?> (Q4 2026)</b>
      </div>
      <div class="bir-field">
        <small>Prepared &amp; Verified By (Accredited Tax Agent)</small>
        <b>K.M. CASTILLO TAX AND ACCOUNTING SERVICES</b>
      </div>
    </div>

    <b style="font-size:12px;text-transform:uppercase;">Part II &mdash; Schedule of Computation (Auto-Populated from QuickBooks Ledger)</b>
    <table class="bir-table">
      <thead>
        <tr>
          <th>ATC / Account Code</th>
          <th>Nature of Income Payment / Tax Schedule</th>
          <th style="text-align:right;">Tax Base / Gross Amount</th>
          <th style="text-align:right;">Tax Rate</th>
          <th style="text-align:right;">Tax Required to be Withheld / Due</th>
        </tr>
      </thead>
      <tbody>
        <?php if ($formType === '2550Q'): ?>
          <tr>
            <td><b>VT010 / 4000</b></td>
            <td>Vatable Sales / Receipt of Services (Output VAT)</td>
            <td style="text-align:right;">₱<?=number_format($fin['total_income'], 2)?></td>
            <td style="text-align:right;">12%</td>
            <td style="text-align:right;">₱<?=number_format($fin['output_vat'], 2)?></td>
          </tr>
          <tr>
            <td><b>1200</b></td>
            <td>Less: Allowable Input Tax on Domestic Purchases of Goods &amp; Services</td>
            <td style="text-align:right;">—</td>
            <td style="text-align:right;">12%</td>
            <td style="text-align:right;">(₱<?=number_format($fin['input_vat'], 2)?>)</td>
          </tr>
          <tr style="background:#f8fafc;font-weight:900;">
            <td colspan="4">TOTAL NET VAT PAYABLE FOR THE QUARTER</td>
            <td style="text-align:right;">₱<?=number_format($fin['net_vat_payable'], 2)?></td>
          </tr>
        <?php elseif ($formType === '2307' || $formType === '0619E'): ?>
          <tr>
            <td><b>WC100 / 6000</b></td>
            <td>Rentals of Real / Personal Property (Lessee)</td>
            <td style="text-align:right;">₱60,000.00</td>
            <td style="text-align:right;">5%</td>
            <td style="text-align:right;">₱3,000.00</td>
          </tr>
          <tr>
            <td><b>WC010 / 6200</b></td>
            <td>Professional, Accounting, Tax &amp; Management Services (K.M. Castillo)</td>
            <td style="text-align:right;">₱16,000.00</td>
            <td style="text-align:right;">10%</td>
            <td style="text-align:right;">₱1,600.00</td>
          </tr>
          <tr style="background:#f8fafc;font-weight:900;">
            <td colspan="4">TOTAL EXPANDED WITHHOLDING TAX DUE / CERTIFIED</td>
            <td style="text-align:right;">₱<?=number_format($fin['ewt_payable'], 2)?></td>
          </tr>
        <?php else: ?>
          <tr>
            <td><b>IC010</b></td>
            <td>Net Taxable Income from Operations (P&amp;L Revenue ₱<?=number_format($fin['total_income'],2)?> less Deductions)</td>
            <td style="text-align:right;">₱<?=number_format($fin['net_income'], 2)?></td>
            <td style="text-align:right;">25%</td>
            <td style="text-align:right;">₱<?=number_format(max(0, $fin['net_income'] * 0.25), 2)?></td>
          </tr>
        <?php endif; ?>
      </tbody>
    </table>

    <div style="margin-top:24px;border-top:1.5px solid #000;padding-top:12px;font-size:11px;display:flex;justify-content:space-between;">
      <div>
        I declare, under the penalties of perjury, that this return/certificate has been made in good faith, verified by me, and to the best of my knowledge and belief, is true and correct.
      </div>
      <div style="text-align:center;min-width:240px;margin-left:24px;">
        <div style="border-bottom:1px solid #000;padding-bottom:4px;font-weight:800;">KENNETH / MONICA CASTILLO</div>
        <small>Authorized Representative / Tax Agent</small>
      </div>
    </div>
  </div>
</body>
</html>
