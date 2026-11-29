<?php
declare(strict_types=1);
require __DIR__ . '/config.php';

$isTireBridge = !empty($_SESSION['tire_portal_user']) && is_array($_SESSION['tire_portal_user']);
if ($isTireBridge) {
    $tu = $_SESSION['tire_portal_user'];
    $u = [
        'id'         => (int)($tu['id'] ?? 0),
        'name'       => (string)($tu['name'] ?? 'Inventory User'),
        'email'      => (string)($tu['username'] ?? ($tu['email'] ?? '')),
        'code'       => (string)($tu['username'] ?? 'TIRE'),
        'role'       => (string)($tu['role'] ?? 'Staff'),
        'department' => (string)($tu['company_name'] ?? 'Tire Inventory'),
        'position'   => (string)($tu['branch_name'] ?? 'Staff'),
        'must_change_password' => false,
    ];
    $isForced = false;
    $destination = 'portal_select.php';
} else {
    $u = require_login();
    $isForced = !empty($u['must_change_password']);
    $destination = 'portal_select.php';
}
$error = '';
$success = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals(csrf(), $_POST['csrf'] ?? '')) {
        $error = 'Security token expired. Please refresh the page and try again.';
    } else {
        $currentPass = (string)($_POST['current_password'] ?? '');
        $newPass = (string)($_POST['new_password'] ?? '');
        $confirmPass = (string)($_POST['confirm_password'] ?? '');

        if (strlen($newPass) < 8) {
            $error = 'Your new password must be at least 8 characters long.';
        } elseif ($newPass !== $confirmPass) {
            $error = 'Password confirmation does not match. Please re-enter both fields carefully.';
        } else {
            try {
                if ($isTireBridge) {
                    $hostLow = strtolower($_SERVER['HTTP_HOST'] ?? 'localhost');
                    $isLoc = in_array($hostLow, ['localhost', '127.0.0.1', '::1'], true) || strpos($hostLow, 'localhost:') === 0;
                    $tDb   = $isLoc ? 'tax_accounting_inventory' : (getenv('DB_NAME') ?: 'u893272946_KMC_DB_Tire');
                    $tUser = $isLoc ? 'root' : (getenv('DB_USER') ?: 'u893272946_KMC_Tire');
                    $tPass = $isLoc ? '' : (getenv('DB_PASS') ?: 'Concrete.Pancake2026!');
                    $tPdo  = new PDO("mysql:host=127.0.0.1;dbname={$tDb};charset=utf8mb4", $tUser, $tPass, [
                        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    ]);
                    $st = $tPdo->prepare('SELECT id, password FROM users WHERE id = ? LIMIT 1');
                    $st->execute([(int)$u['id']]);
                    $dbUser = $st->fetch();

                    if (!$dbUser || !password_verify($currentPass, (string)$dbUser['password'])) {
                        $error = 'Your current password is incorrect. Please try again.';
                    } elseif (password_verify($newPass, (string)$dbUser['password'])) {
                        $error = 'Please choose a new password that is different from your current password.';
                    } else {
                        $newHash = password_hash($newPass, PASSWORD_DEFAULT);
                        $tPdo->prepare('UPDATE users SET password = ? WHERE id = ?')->execute([$newHash, (int)$u['id']]);
                        try {
                            $tPdo->prepare('INSERT INTO audit_logs (user_id, branch_id, action, details, ip_address) VALUES (?, ?, ?, ?, ?)')
                                ->execute([(int)$u['id'], $_SESSION['user']['branch_id'] ?? null, 'Changed own password', 'Self-service password update via Portal Hub', $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1']);
                        } catch (Throwable $eLog) {}
                        $success = true;
                    }
                } else {
                    $pdo = db();
                    $st = $pdo->prepare('SELECT id, password_hash FROM users WHERE id = ? LIMIT 1');
                    $st->execute([(int)$u['id']]);
                    $dbUser = $st->fetch();

                    if (!$isForced && (!$dbUser || !password_verify($currentPass, (string)$dbUser['password_hash']))) {
                        $error = 'Your current password is incorrect. Please try again.';
                    } elseif ($dbUser && password_verify($newPass, (string)$dbUser['password_hash'])) {
                        $error = 'Please choose a new password that is different from your current password.';
                    } else {
                        $newHash = password_hash($newPass, PASSWORD_DEFAULT);
                        $pdo->prepare('UPDATE users SET password_hash = ?, must_change_password = 0, last_login_at = NOW() WHERE id = ?')
                            ->execute([$newHash, (int)$u['id']]);

                        $_SESSION['user']['must_change_password'] = false;
                        audit((int)$u['id'], 'password_changed', 'user', (string)$u['id'], $isForced ? 'First-login password change completed' : 'Self-service password change completed');
                        $success = true;
                    }
                }
            } catch (Throwable $e) {
                $error = 'Unable to update password right now. Please try again.';
            }
        }
    }
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>Set Your New Password | KM Castillo HRIS</title>
  <link rel="stylesheet" href="assets/style.css">
  <style>
    .pw-card {
      max-width: 470px;
      width: 100%;
    }
    .emp-badge-box {
      background: #f8fafc;
      border: 1px solid #e2e8f0;
      border-radius: 10px;
      padding: 12px 14px;
      margin: 6px 0 12px;
      font-size: 13px;
      color: #334155;
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 10px;
    }
    .emp-badge-box b {
      color: #0f172a;
      display: block;
      font-size: 14px;
    }
    .emp-code-pill {
      background: #e0f2fe;
      color: #0369a1;
      font-weight: 800;
      font-size: 11.5px;
      padding: 4px 10px;
      border-radius: 999px;
      white-space: nowrap;
    }
    .pw-input-wrap {
      position: relative;
      display: flex;
      align-items: center;
      margin-top: 6px;
    }
    .pw-input-wrap input {
      width: 100%;
      padding-right: 70px;
      margin-top: 0;
    }
    .pw-toggle-btn {
      position: absolute;
      right: 8px;
      background: #f1f5f9;
      border: 1px solid #cbd5e1;
      color: #334155;
      font-size: 11.5px;
      font-weight: 700;
      padding: 5px 10px;
      border-radius: 6px;
      cursor: pointer;
    }
    .pw-toggle-btn:hover {
      background: #e2e8f0;
    }
    .assurance-box {
      background: #f8fafc;
      border: 1.5px solid #e2e8f0;
      border-radius: 10px;
      padding: 12px 14px;
      margin: 10px 0 6px;
      font-size: 12.5px;
      transition: all 0.2s ease;
    }
    .assurance-box.matched {
      background: #f0fdf4;
      border-color: #86efac;
    }
    .assurance-box.mismatch {
      background: #fef2f2;
      border-color: #fca5a5;
    }
    .chk-row {
      display: flex;
      align-items: center;
      gap: 8px;
      margin: 4px 0;
      color: #64748b;
      font-weight: 600;
    }
    .chk-row.valid {
      color: #15803d;
    }
    .chk-row.invalid {
      color: #dc2626;
    }
    .success-assurance-card {
      text-align: center;
      padding: 12px 4px;
    }
    .success-icon-circle {
      width: 58px;
      height: 58px;
      border-radius: 50%;
      background: #dcfce7;
      color: #15803d;
      font-size: 28px;
      font-weight: 800;
      display: inline-flex;
      align-items: center;
      justify-content: center;
      margin-bottom: 12px;
      box-shadow: 0 6px 16px rgba(21, 128, 61, 0.15);
    }
  </style>
</head>
<body class="auth-bg">
  <div class="auth-card pw-card">
    <div class="auth-brand-badge">
      <img src="assets/images/KenLogo_white.png" alt="KM Castillo Logo">
      <div class="auth-brand-text">
        <b>KM Castillo</b>
        <small>ECOSYSTEM HRIS</small>
      </div>
    </div>

    <?php if ($success): ?>
      <div class="success-assurance-card">
        <div class="success-icon-circle">&#10003;</div>
        <p class="eyebrow" style="color:#15803d;">PASSWORD CONFIRMED &amp; UPDATED</p>
        <h1 style="margin:6px 0 10px;font-size:24px;">Your New Password is Active</h1>
        <p style="color:#475569;font-size:14px;line-height:1.55;margin-bottom:20px;">
          Thank you, <b><?=e($u['name'])?></b>! Your personal password has been verified, confirmed, and saved securely. You will use your new password on all future logins.
        </p>
        <a href="<?=e($destination)?>" class="primary" style="display:block;text-align:center;text-decoration:none;padding:13px 18px;border-radius:8px;background:#0284c7;color:#fff;font-weight:800;">
          Proceed to My Portal &rarr;
        </a>
      </div>
    <?php else: ?>
      <p class="eyebrow"><?=$isForced ? 'FIRST-TIME LOGIN SECURITY' : 'ACCOUNT SECURITY'?></p>
      <h1 style="font-size:24px;"><?=$isForced ? 'Set your new password' : 'Change your password'?></h1>
      <p style="font-size:13.5px;color:#475569;line-height:1.5;">
        <?php if ($isForced): ?>
          Welcome to KM Castillo HRIS! Because you signed in using a temporary password, please create and confirm your own personal password to secure your account.
        <?php else: ?>
          Enter your current password, then choose and confirm a new personal password for your HRIS account.
        <?php endif; ?>
      </p>

      <div class="emp-badge-box">
        <div>
          <b><?=e($u['name'])?></b>
          <span><?=e($u['email'])?></span>
        </div>
        <?php if (!empty($u['code'])): ?>
          <span class="emp-code-pill"><?=e($u['code'])?></span>
        <?php endif; ?>
      </div>

      <?php if ($error): ?>
        <div class="alert"><?=e($error)?></div>
      <?php endif; ?>

      <form method="post" id="changePwForm" style="display:grid;gap:12px;">
        <input type="hidden" name="csrf" value="<?=csrf()?>">

        <?php if (!$isForced): ?>
          <label>
            Current Password
            <div class="pw-input-wrap">
              <input required type="password" id="current_password" name="current_password" placeholder="Enter your current password" autocomplete="current-password" autofocus>
              <button type="button" class="pw-toggle-btn" data-toggle-pw="current_password">Show</button>
            </div>
          </label>
        <?php endif; ?>

        <label>
          New Password
          <div class="pw-input-wrap">
            <input required type="password" id="new_password" name="new_password" minlength="8" placeholder="Enter your new password (min. 8 characters)" autocomplete="new-password" <?=$isForced ? 'autofocus' : ''?>>
            <button type="button" class="pw-toggle-btn" data-toggle-pw="new_password">Show</button>
          </div>
        </label>

        <label>
          Confirm New Password
          <div class="pw-input-wrap">
            <input required type="password" id="confirm_password" name="confirm_password" minlength="8" placeholder="Re-enter your new password to confirm" autocomplete="new-password">
            <button type="button" class="pw-toggle-btn" data-toggle-pw="confirm_password">Show</button>
          </div>
        </label>

        <div class="assurance-box" id="assuranceBox">
          <div style="font-weight:800;color:#0f172a;margin-bottom:6px;font-size:12px;text-transform:uppercase;letter-spacing:0.4px;">
            Password Assurance Checklist
          </div>
          <div class="chk-row" id="chkLength">
            <span class="chk-icon">&#9675;</span>
            <span>At least 8 characters long</span>
          </div>
          <div class="chk-row" id="chkComplexity">
            <span class="chk-icon">&#9675;</span>
            <span>Contains both letters and numbers</span>
          </div>
          <div class="chk-row" id="chkMatch">
            <span class="chk-icon">&#9675;</span>
            <span id="chkMatchText">Re-enter password above to confirm match</span>
          </div>
        </div>

        <button type="submit" class="primary" id="savePwBtn">Confirm &amp; Save New Password</button>
      </form>

      <div style="display:flex;justify-content:space-between;align-items:center;font-size:12.5px;margin-top:6px;">
        <?php if ($isForced): ?>
          <span style="color:#64748b;">Need to switch account?</span>
          <a href="logout.php" style="color:#0284c7;font-weight:700;text-decoration:none;">Sign out</a>
        <?php else: ?>
          <a href="<?=e($destination)?>" style="color:#0284c7;font-weight:700;text-decoration:none;">&larr; Back to Portal</a>
          <a href="logout.php" style="color:#64748b;font-weight:700;text-decoration:none;">Sign out</a>
        <?php endif; ?>
      </div>
    <?php endif; ?>
  </div>

  <script>
    document.querySelectorAll('[data-toggle-pw]').forEach(btn => {
      btn.addEventListener('click', () => {
        const input = document.getElementById(btn.getAttribute('data-toggle-pw'));
        if (!input) return;
        const isPw = input.type === 'password';
        input.type = isPw ? 'text' : 'password';
        btn.textContent = isPw ? 'Hide' : 'Show';
      });
    });

    const newPw = document.getElementById('new_password');
    const confPw = document.getElementById('confirm_password');
    const box = document.getElementById('assuranceBox');
    const chkLen = document.getElementById('chkLength');
    const chkComp = document.getElementById('chkComplexity');
    const chkMatch = document.getElementById('chkMatch');
    const chkMatchText = document.getElementById('chkMatchText');
    const saveBtn = document.getElementById('savePwBtn');

    function setRowState(el, state) {
      if (!el) return;
      el.classList.remove('valid', 'invalid');
      const icon = el.querySelector('.chk-icon');
      if (state === 'valid') {
        el.classList.add('valid');
        if (icon) icon.innerHTML = '&#10003;';
      } else if (state === 'invalid') {
        el.classList.add('invalid');
        if (icon) icon.innerHTML = '&#10007;';
      } else {
        if (icon) icon.innerHTML = '&#9675;';
      }
    }

    function updateAssurance() {
      if (!newPw || !confPw) return;
      const v1 = newPw.value;
      const v2 = confPw.value;

      const lenOk = v1.length >= 8;
      const compOk = /[a-zA-Z]/.test(v1) && /[0-9]/.test(v1);

      setRowState(chkLen, v1.length === 0 ? 'neutral' : (lenOk ? 'valid' : 'invalid'));
      setRowState(chkComp, v1.length === 0 ? 'neutral' : (compOk ? 'valid' : 'invalid'));

      box.classList.remove('matched', 'mismatch');
      if (v2.length === 0 && v1.length === 0) {
        setRowState(chkMatch, 'neutral');
        chkMatchText.textContent = 'Re-enter password above to confirm match';
      } else if (v2.length > 0 && v1 === v2 && lenOk) {
        setRowState(chkMatch, 'valid');
        chkMatchText.textContent = 'Passwords match — Your new password is confirmed!';
        box.classList.add('matched');
      } else if (v2.length > 0 && v1 !== v2) {
        setRowState(chkMatch, 'invalid');
        chkMatchText.textContent = 'Passwords do not match yet';
        box.classList.add('mismatch');
      } else {
        setRowState(chkMatch, 'neutral');
        chkMatchText.textContent = 'Confirm your new password in the second box';
      }
    }

    newPw?.addEventListener('input', updateAssurance);
    confPw?.addEventListener('input', updateAssurance);
  </script>
</body>
</html>
