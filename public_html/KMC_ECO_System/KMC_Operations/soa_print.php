<?php
declare(strict_types=1);

require_once __DIR__ . '/ops_engine.php';

$me  = ops_require_user();
$pdo = ops_db();

$billId = (int)($_GET['id'] ?? 0);
if ($billId <= 0) {
    http_response_code(400);
    exit('Invalid Billing / SOA ID.');
}

$st = $pdo->prepare("
    SELECT b.*,
           c.name AS client_name, c.client_code, c.tin, c.rdo_code, c.address, c.contact_person, c.contact_email, c.contact_phone,
           e.ref_no, e.title AS eng_title, e.engagement_type, e.scope_notes, e.period_label, e.dp_waived, e.dp_waived_by
    FROM ops_billing_ledger b
    JOIN ops_clients c ON c.id = b.client_id
    JOIN ops_engagements e ON e.id = b.engagement_id
    WHERE b.id = ?
    LIMIT 1
");
$st->execute([$billId]);
$soa = $st->fetch(PDO::FETCH_ASSOC);
if (!$soa) {
    http_response_code(404);
    exit('Statement of Account not found.');
}

$baseFee  = (float)$soa['total_fee'];
$adjAmt   = (float)($soa['adjustment_amount'] ?? 0);
$advAmt   = (float)($soa['advances_amount'] ?? 0);
$advNote  = trim((string)($soa['advances_note'] ?? ''));
$total    = max(0, $baseFee + $adjAmt + $advAmt);
$dpReq    = (float)$soa['dp_required'];
$paid     = (float)$soa['amount_paid'];
$balance  = max(0, $total - $paid);
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>SOA <?=ops_e($soa['soa_no'])?> — K.M. Castillo Tax &amp; Accounting Services</title>
  <style>
    * { box-sizing: border-box; }
    body { margin: 0; padding: 24px; background: #f1f5f9; font-family: 'Segoe UI', -apple-system, sans-serif; color: #0f172a; }
    .toolbar { max-width: 820px; margin: 0 auto 14px; display: flex; justify-content: space-between; align-items: center; gap: 10px; }
    .btn { padding: 8px 14px; border-radius: 8px; border: 1px solid #cbd5e1; background: #fff; color: #0f172a; font-size: 13px; font-weight: 700; cursor: pointer; text-decoration: none; }
    .btn-pri { background: #1d4ed8; border-color: #1d4ed8; color: #fff; }
    .sheet { max-width: 820px; margin: 0 auto; background: #fff; border: 1px solid #cbd5e1; border-radius: 12px; padding: 34px 38px; box-shadow: 0 10px 30px rgba(15,23,42,0.08); }
    .head { display: flex; justify-content: space-between; align-items: flex-start; gap: 20px; border-bottom: 2px solid #0b132b; padding-bottom: 18px; margin-bottom: 22px; }
    .firm h1 { margin: 0; font-size: 19px; font-weight: 800; color: #0b132b; }
    .firm p { margin: 3px 0 0; font-size: 12px; color: #475569; }
    .soa-tag { text-align: right; }
    .soa-tag h2 { margin: 0; font-size: 20px; font-weight: 900; color: #1d4ed8; letter-spacing: 0.04em; }
    .soa-tag div { font-size: 12.5px; color: #334155; margin-top: 3px; }
    .grid2 { display: grid; grid-template-columns: 1.2fr 1fr; gap: 20px; margin-bottom: 22px; }
    .box { background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 9px; padding: 13px 15px; font-size: 12.5px; }
    .box h3 { margin: 0 0 6px; font-size: 11px; text-transform: uppercase; letter-spacing: 0.06em; color: #64748b; }
    table { width: 100%; border-collapse: collapse; margin-bottom: 20px; }
    th { text-align: left; background: #0b132b; color: #fff; font-size: 11.5px; text-transform: uppercase; padding: 10px 12px; }
    td { padding: 12px; border-bottom: 1px solid #e2e8f0; font-size: 13px; vertical-align: top; }
    .num { text-align: right; white-space: nowrap; }
    .totals { width: 320px; margin-left: auto; }
    .totals tr td { padding: 7px 10px; border-bottom: 1px solid #e2e8f0; font-size: 13px; }
    .totals tr.grand td { font-size: 15px; font-weight: 800; background: #eff6ff; color: #1e3a8a; border-top: 2px solid #1d4ed8; }
    .note { background: #fefce8; border: 1px solid #fde68a; border-radius: 8px; padding: 11px 14px; font-size: 12px; color: #713f12; margin-top: 14px; }
    .foot { margin-top: 34px; display: grid; grid-template-columns: 1fr 1fr; gap: 30px; font-size: 12px; color: #475569; }
    .sig { border-top: 1px solid #94a3b8; padding-top: 6px; margin-top: 36px; font-weight: 700; color: #0f172a; }
    @media print {
      body { background: #fff; padding: 0; }
      .toolbar { display: none; }
      .sheet { border: none; box-shadow: none; padding: 10px; }
    }
  </style>
</head>
<body>
  <div class="toolbar">
    <a class="btn" href="index.php#view-billing">← Back to KMC Operations</a>
    <button type="button" class="btn btn-pri" onclick="window.print()">🖨️ Print / Save as PDF</button>
  </div>

  <div class="sheet">
    <div class="head">
      <div class="firm">
        <h1>K.M. CASTILLO TAX AND ACCOUNTING SERVICES</h1>
        <p>Tax Compliance · Bookkeeping · Financial Audit · Business Advisory</p>
        <p>Billing &amp; Collection Department · admin@kmcastillo.com</p>
      </div>
      <div class="soa-tag">
        <h2>STATEMENT OF ACCOUNT</h2>
        <div><b>SOA No:</b> <?=ops_e($soa['soa_no'])?></div>
        <div><b>Proposal Ref:</b> <?=ops_e($soa['ref_no'])?></div>
        <div><b>Date Issued:</b> <?=ops_e(date('M j, Y', strtotime((string)$soa['created_at'])))?></div>
        <div><b>Due Date:</b> <?=ops_e($soa['due_date'] ? date('M j, Y', strtotime((string)$soa['due_date'])) : 'Upon Receipt')?></div>
      </div>
    </div>

    <div class="grid2">
      <div class="box">
        <h3>Bill To</h3>
        <div style="font-size:14.5px;font-weight:800;color:#0f172a;"><?=ops_e($soa['client_name'])?></div>
        <div>Client Code: <b><?=ops_e($soa['client_code'])?></b></div>
        <?php if (!empty($soa['tin'])): ?><div>TIN: <?=ops_e($soa['tin'])?> <?=ops_e($soa['rdo_code'] ? '· ' . $soa['rdo_code'] : '')?></div><?php endif; ?>
        <?php if (!empty($soa['address'])): ?><div><?=ops_e($soa['address'])?></div><?php endif; ?>
        <?php if (!empty($soa['contact_person'])): ?><div>Attn: <?=ops_e($soa['contact_person'])?> <?=ops_e($soa['contact_email'] ? '(' . $soa['contact_email'] . ')' : '')?></div><?php endif; ?>
      </div>
      <div class="box">
        <h3>Engagement &amp; Payment Summary</h3>
        <div><b>Service Line:</b> <?=ops_e($soa['service_line'])?></div>
        <div><b>Engagement Type:</b> <?=ops_e($soa['engagement_type'])?></div>
        <div><b>Payment Terms:</b> <?=ops_e($soa['payment_terms'] ?: '50% Down Payment / 50% Upon Delivery')?></div>
        <div><b>Status:</b> <b style="color:<?=$soa['payment_status']==='Fully Paid'?'#15803d':'#1d4ed8'?>;"><?=ops_e($soa['payment_status'])?></b></div>
        <?php if (!empty($soa['or_reference'])): ?><div><b>OR / Payment Ref:</b> <?=ops_e($soa['or_reference'])?></div><?php endif; ?>
      </div>
    </div>

    <table>
      <thead>
        <tr><th>Description of Professional Services</th><th>Period</th><th class="num">Professional Fee</th></tr>
      </thead>
      <tbody>
        <tr>
          <td>
            <b><?=ops_e($soa['description'])?></b>
            <?php if (!empty($soa['scope_notes'])): ?>
              <div style="font-size:12px;color:#475569;margin-top:4px;white-space:pre-line;"><?=ops_e($soa['scope_notes'])?></div>
            <?php endif; ?>
          </td>
          <td style="white-space:nowrap;"><?=ops_e($soa['period_label'] ?: date('F Y'))?></td>
          <td class="num"><b>₱<?=number_format($baseFee, 2)?></b></td>
        </tr>
        <?php if ($advAmt > 0.005): ?>
        <tr>
          <td>
            <b>Client Advances / Out-of-Pocket Reimbursements</b>
            <?php if ($advNote !== ''): ?>
              <div style="font-size:12px;color:#475569;margin-top:4px;"><?=ops_e($advNote)?></div>
            <?php endif; ?>
          </td>
          <td style="white-space:nowrap;">Reimbursable</td>
          <td class="num"><b>₱<?=number_format($advAmt, 2)?></b></td>
        </tr>
        <?php endif; ?>
        <?php if (abs($adjAmt) > 0.005): ?>
        <tr>
          <td><b>Approved Billing Adjustment (<?= $adjAmt < 0 ? 'Credit Memo' : 'Debit Memo' ?>)</b></td>
          <td style="white-space:nowrap;">Adjustment</td>
          <td class="num"><b><?= ($adjAmt < 0 ? '-₱' : '₱') . number_format(abs($adjAmt), 2) ?></b></td>
        </tr>
        <?php endif; ?>
      </tbody>
    </table>

    <table class="totals">
      <tr><td>Total Professional Fee</td><td class="num">₱<?=number_format($baseFee, 2)?></td></tr>
      <?php if ($advAmt > 0.005): ?>
        <tr><td>Plus: Client Advances / Reimbursements</td><td class="num">₱<?=number_format($advAmt, 2)?></td></tr>
      <?php endif; ?>
      <?php if (abs($adjAmt) > 0.005): ?>
        <tr><td>Approved Adjustments</td><td class="num"><?= ($adjAmt < 0 ? '(₱' . number_format(abs($adjAmt), 2) . ')' : '₱' . number_format($adjAmt, 2)) ?></td></tr>
      <?php endif; ?>
      <tr><td><b>Total Amount Billed</b></td><td class="num"><b>₱<?=number_format($total, 2)?></b></td></tr>
      <tr><td>50% Down Payment Option</td><td class="num">₱<?=number_format($dpReq > 0 ? $dpReq : round($total * 0.5, 2), 2)?></td></tr>
      <tr><td>Less: Confirmed Payments</td><td class="num" style="color:#15803d;">(₱<?=number_format($paid, 2)?>)</td></tr>
      <tr class="grand"><td>Balance Due</td><td class="num">₱<?=number_format($balance, 2)?></td></tr>
    </table>

    <?php if (!empty($soa['dp_waived']) || !empty($soa['owner_approved_by'])): ?>
      <div class="note">
        <b>Owner Special Clearance:</b> Authorized to proceed by <b><?=ops_e($soa['owner_approved_by'] ?: $soa['dp_waived_by'])?></b>.
        <?php if (!empty($soa['special_case_note'])): ?> — <?=ops_e($soa['special_case_note'])?><?php endif; ?>
      </div>
    <?php endif; ?>

    <div class="foot">
      <div>
        <div class="sig">Prepared by: <?=ops_e($me['full_name'])?></div>
        <div>Billing &amp; Collection · K.M. Castillo Tax and Accounting Services</div>
      </div>
      <div>
        <div class="sig">Approved by: Kenneth Castillo / Monica Castillo</div>
        <div>Managing Partners · K.M. Castillo Tax and Accounting Services</div>
      </div>
    </div>
  </div>
</body>
</html>
