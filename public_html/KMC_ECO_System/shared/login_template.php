<?php
declare(strict_types=1);
require_once __DIR__ . '/ecosystem_core.php';

function kmc_render_system_login(string $sysKey, string $logoPath = 'assets/images/KenLogo_white.png', string $cssPath = 'assets/style.css'): void {
    $catalog = kmc_systems_catalog();
    $sysInfo = $catalog[$sysKey] ?? ['name' => 'KMC System', 'step' => 'Enterprise Module', 'color' => '#0b1a30'];

    if (!empty($_SESSION['kmc_auth_' . $sysKey])) {
        header('Location: index.php');
        exit;
    }

    $error = '';
    if (isset($_GET['revoked'])) {
        $error = 'Your access to this system was revoked by the Owner / Administrator.';
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $res = kmc_authenticate_system($_POST['email'] ?? '', $_POST['password'] ?? '', $sysKey);
        if (!empty($res['ok'])) {
            header('Location: index.php');
            exit;
        }
        $error = $res['error'] ?? 'Authentication failed.';
    }
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Sign In | <?=htmlspecialchars($sysInfo['name'])?></title>
  <link rel="stylesheet" href="<?=htmlspecialchars($cssPath)?>">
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
      <span class="tier-pill enterprise" style="background:<?=htmlspecialchars($sysInfo['color'])?>;color:#fff;padding:4px 12px;font-size:11px;"><?=htmlspecialchars($sysInfo['step'])?></span>
      <h1 style="font-size:21px;margin-top:10px;"><?=htmlspecialchars($sysInfo['name'])?></h1>
      <p style="font-size:12.5px;margin-top:4px;">Standalone System Authentication &mdash; Only personnel authorized by the Owner/Admin for this system may enter.</p>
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

    <button class="primary" style="background:<?=htmlspecialchars($sysInfo['color'])?>;">Sign In to <?=htmlspecialchars($sysInfo['name'])?></button>

    <div style="display:flex;justify-content:center;align-items:center;font-size:12px;padding-top:6px;border-top:1px solid var(--border-light);">
      <span style="color:var(--text-light);">Owner-Controlled Access</span>
    </div>
  </form>
</body>
</html>
<?php
}
