<?php
declare(strict_types=1);
require_once __DIR__ . '/payroll_engine.php';

if (!empty($_SESSION['kmc_auth_payroll'])) {
    header('Location: index.php');
    exit;
}

$error = '';
if (isset($_GET['revoked'])) {
    $error = 'Your access to this system was revoked by the Owner / Administrator.';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $res = kmc_payroll_authenticate($_POST['email'] ?? '', $_POST['password'] ?? '');
    if (!empty($res['ok'])) {
        header('Location: index.php');
        exit;
    }
    $error = $res['error'] ?? 'Authentication failed.';
}

$logoPath = kmc_payroll_logo_src();
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Sign In | Enterprise Payroll &amp; Statutory Compliance System</title>
  <link rel="stylesheet" href="assets/style.css">
</head>
<body class="auth-bg">
  <form class="auth-card" method="post" style="max-width:460px;">
    <div class="auth-brand-badge">
      <img src="<?=htmlspecialchars($logoPath)?>" alt="KM Castillo Logo">
      <div class="auth-brand-text">
        <b>KM Castillo</b>
        <small>ECOSYSTEM</small>
      </div>
    </div>

    <div style="text-align:center;">
      <span class="tier-pill enterprise" style="background:#0f766e;color:#fff;padding:4px 12px;font-size:11px;">Payroll, Statutory Remittance &amp; BIR 1601-C / 2316</span>
      <h1 style="font-size:21px;margin-top:10px;">Enterprise Payroll &amp; Compensation System</h1>
      <p style="font-size:12.5px;margin-top:4px;">Standalone System Authentication &mdash; Semi-Monthly Payroll Register, SSS/PhilHealth/Pag-IBIG, BIR TRAIN WHT, Digital Payslips &amp; Bank Advice.</p>
    </div>

    <?php if ($error): ?>
      <div class="alert"><?=htmlspecialchars($error)?></div>
    <?php endif; ?>

    <label>Email or Employee ID (e.g. KMC-001)
      <input required type="text" name="email" id="loginEmail" placeholder="name@kmcastillo.com or KMC-001" autocomplete="username">
    </label>

    <label>Password
      <input required type="password" name="password" id="loginPass" placeholder="••••••••" autocomplete="current-password">
    </label>

    <button class="primary" style="background:#0f766e;">Sign In to KMC Payroll System</button>

    <div style="display:flex;justify-content:center;align-items:center;font-size:12px;padding-top:6px;border-top:1px solid var(--border-light);">
      <span style="color:var(--text-light);">Owner-Controlled Access</span>
    </div>
  </form>
</body>
</html>
