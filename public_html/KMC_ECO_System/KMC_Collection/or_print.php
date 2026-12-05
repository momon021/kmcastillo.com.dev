<?php
declare(strict_types=1);

require_once __DIR__ . '/../KMC_Operations/ops_engine.php';

$me  = ops_require_user();
$pdo = ops_db();
ops_require_collection_access($pdo, $me, false);

$payId = (int)($_GET['id'] ?? 0);
if ($payId <= 0) {
    http_response_code(400);
    exit('Invalid Payment Receipt ID.');
}

$st = $pdo->prepare("
    SELECT bp.*, c.name AS client_name, c.client_code, c.tin, c.address,
           b.description, b.total_fee, b.adjustment_amount, b.advances_amount, b.advances_note, b.amount_paid, b.service_line
    FROM billing_payments bp
    JOIN ops_clients c ON c.id = bp.client_id
    JOIN ops_billing_ledger b ON b.id = bp.billing_id
    WHERE bp.id = ?
    LIMIT 1
");
$st->execute([$payId]);
$rec = $st->fetch(PDO::FETCH_ASSOC);
if (!$rec) {
    http_response_code(404);
    exit('Payment receipt not found.');
}
$advItems = [];
try {
    $stAdv = $pdo->prepare("SELECT category, description, amount FROM billing_advances WHERE billing_id = ? AND status <> 'Disputed' ORDER BY id ASC");
    $stAdv->execute([(int)$rec['billing_id']]);
    $advItems = $stAdv->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {}
$baseFee  = (float)$rec['total_fee'];
$adjAmt   = (float)($rec['adjustment_amount'] ?? 0);
$advAmt   = (float)($rec['advances_amount'] ?? 0);
$netTotal = max(0, $baseFee + $adjAmt + $advAmt);
$remBal   = max(0, $netTotal - (float)$rec['amount_paid']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Official Receipt <?= ops_e($rec['or_reference']) ?> — K.M. Castillo Tax &amp; Accounting Services</title>
  <style>
    * { box-sizing: border-box; }
    body { margin: 0; padding: 24px; background: #f1f5f9; font-family: 'Segoe UI', -apple-system, sans-serif; color: #0f172a; }
    .bar { max-width: 720px; margin: 0 auto 14px; display: flex; justify-content: space-between; }
    .btn { padding: 8px 14px; border-radius: 8px; border: 1px solid #cbd5e1; background: #fff; color: #0f172a; font-size: 13px; font-weight: 700; cursor: pointer; text-decoration: none; }
    .btn-pri { background: #0d9488; border-color: #0d9488; color: #fff; }
    .card { max-width: 720px; margin: 0 auto; background: #fff; border: 1px solid #cbd5e1; border-radius: 12px; padding: 30px 34px; box-shadow: 0 10px 30px rgba(15,23,42,0.08); }
    .head { display: flex; justify-content: space-between; border-bottom: 2px solid #0b132b; padding-bottom: 14px; margin-bottom: 18px; }
    .head h1 { margin: 0; font-size: 17px; color: #0b132b; }
    .head p { margin: 3px 0 0; font-size: 12px; color: #475569; }
    .tag { text-align: right; }
    .tag h2 { margin: 0; font-size: 18px; color: #0d9488; letter-spacing: 0.04em; }
    .row { display: flex; justify-content: space-between; padding: 9px 0; border-bottom: 1px solid #f1f5f9; font-size: 13.5px; }
    .amt-box { margin: 18px 0; padding: 14px 18px; background: #f0fdfa; border: 1px solid #99f6e4; border-radius: 10px; display: flex; justify-content: space-between; align-items: center; }
    .amt-box b { font-size: 22px; color: #0f766e; }
    @media print { body { background: #fff; padding: 0; } .bar { display: none; } .card { border: none; box-shadow: none; } }
  </style>
</head>
<body>
  <div class="bar">
    <a class="btn" href="index.php">← Back to KMC Collection</a>
    <button type="button" class="btn btn-pri" onclick="window.print()">🖨️ Print Receipt</button>
  </div>
  <div class="card">
    <div class="head">
      <div>
        <h1>K.M. CASTILLO TAX AND ACCOUNTING SERVICES</h1>
        <p>Collection Department · Official Payment Acknowledgement</p>
      </div>
      <div class="tag">
        <h2>COLLECTION RECEIPT</h2>
        <div style="font-size:12.5px;margin-top:3px;"><b>CR / Ref:</b> <?= ops_e($rec['or_reference']) ?></div>
        <div style="font-size:12px;color:#475569;"><b>Date:</b> <?= ops_e(date('M j, Y', strtotime((string)$rec['payment_date']))) ?></div>
      </div>
    </div>

    <div class="row"><span>Received From</span><b><?= ops_e($rec['client_name']) ?> (<?= ops_e($rec['client_code']) ?>)</b></div>
    <?php if (!empty($rec['tin'])): ?><div class="row"><span>TIN</span><span><?= ops_e($rec['tin']) ?></span></div><?php endif; ?>
    <div class="row"><span>SOA Reference</span><b><?= ops_e($rec['soa_no']) ?></b></div>
    <div class="row"><span>Service Line &amp; Description</span><span><?= ops_e($rec['service_line']) ?> — <?= ops_e($rec['description']) ?></span></div>
    <div class="row"><span>Payment Type &amp; Mode</span><b><?= ops_e($rec['payment_type']) ?> · <?= ops_e($rec['payment_mode']) ?></b></div>
    <?php if (!empty($rec['remarks'])): ?><div class="row"><span>Remarks</span><span><?= ops_e($rec['remarks']) ?></span></div><?php endif; ?>

    <div class="amt-box">
      <span style="font-weight:700;color:#0f766e;">Amount Verified &amp; Received</span>
      <b>₱<?= number_format((float)$rec['amount'], 2) ?></b>
    </div>

    <div class="row"><span>Professional / Service Fee</span><span>₱<?= number_format($baseFee, 2) ?></span></div>
    <?php if ($advAmt > 0.005): ?>
      <div class="row">
        <span>
          <b>Client Advances / Reimbursements (100% Full Payment)</b>
          <?php if (!empty($advItems)): ?>
            <div style="font-size:11.5px;color:#475569;margin-top:3px;">
              <?php foreach ($advItems as $ai): ?>
                <div>• <?= ops_e($ai['category']) ?>: <?= ops_e($ai['description']) ?> (₱<?= number_format((float)$ai['amount'], 2) ?>)</div>
              <?php endforeach; ?>
            </div>
          <?php elseif (!empty($rec['advances_note'])): ?>
            <div style="font-size:11.5px;color:#475569;margin-top:3px;"><?= ops_e($rec['advances_note']) ?></div>
          <?php endif; ?>
        </span>
        <span style="font-weight:700;color:#0f766e;">₱<?= number_format($advAmt, 2) ?></span>
      </div>
    <?php endif; ?>
    <?php if (abs($adjAmt) > 0.005): ?>
      <div class="row"><span>Approved Billing Adjustments</span><span><?= ($adjAmt < 0 ? '-₱' : '+₱') . number_format(abs($adjAmt), 2) ?></span></div>
    <?php endif; ?>
    <div class="row"><span><b>Total Billed (Service Fee + Advances)</b></span><b>₱<?= number_format($netTotal, 2) ?></b></div>
    <div class="row"><span>Total Cumulative Paid</span><span style="color:#0f766e;font-weight:700;">₱<?= number_format((float)$rec['amount_paid'], 2) ?></span></div>
    <div class="row"><span>Remaining Balance</span><b style="color:<?= $remBal > 0 ? '#b91c1c' : '#0f766e' ?>;">₱<?= number_format($remBal, 2) ?></b></div>
    <div style="margin-top:26px;font-size:12px;color:#64748b;display:flex;justify-content:space-between;">
      <span>Verified By: <b><?= ops_e($rec['received_by_name']) ?></b></span>
      <span>Printed: <?= date('M j, Y g:i A') ?></span>
    </div>
  </div>
</body>
</html>
