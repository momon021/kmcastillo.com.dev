<?php
declare(strict_types=1);
require __DIR__ . '/config.php';

$token = trim((string)($_GET['token'] ?? $_POST['token'] ?? ''));
$error = '';
$success = false;
$acct = null;

if ($token !== '') {
    try {
        $st = db()->prepare('
            SELECT u.id, u.email, e.full_name, e.employee_code
            FROM users u
            LEFT JOIN employees e ON e.user_id = u.id
            WHERE u.reset_token_hash = ?
              AND u.reset_expires_at > NOW()
              AND u.is_active = 1
            LIMIT 1
        ');
        $st->execute([hash('sha256', $token)]);
        $acct = $st->fetch() ?: null;
    } catch (Throwable $e) {
        $acct = null;
    }
}

$valid = (bool)$acct;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals(csrf(), $_POST['csrf'] ?? '')) {
        $error = 'Security token expired. Please refresh the page and try again.';
    } elseif (!$valid) {
        $error = 'This password reset link is invalid or has expired. Please request a new link.';
    } else {
        $newPass     = (string)($_POST['password'] ?? '');
        $confirmPass = (string)($_POST['confirm'] ?? '');

        if (strlen($newPass) < 8) {
            $error = 'Your new password must be at least 8 characters long.';
        } elseif ($newPass !== $confirmPass) {
            $error = 'Password confirmation does not match. Please re-enter both fields carefully.';
        } else {
            try {
                $newHash = password_hash($newPass, PASSWORD_DEFAULT);
                db()->prepare('
                    UPDATE users
                    SET password_hash = ?,
                        reset_token_hash = NULL,
                        reset_expires_at = NULL,
                        must_change_password = 0
                    WHERE id = ?
                ')->execute([$newHash, (int)$acct['id']]);

                audit((int)$acct['id'], 'password_reset_completed', 'user', (string)$acct['id'], 'Password reset via recovery link');
                $success = true;
            } catch (Throwable $e) {
                $error = 'Unable to update your password right now. Please try again.';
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
  <title>Choose New Password | KM Castillo ECOSYSTEM HRIS</title>
  <link rel="stylesheet" href="assets/style.css">
  <style>
    .pw-card { max-width: 470px; width: 100%; }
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
    .emp-badge-box b { color: #0f172a; display: block; font-size: 14px; }
    .emp-code-pill {
      background: #e0f2fe;
      color: #0369a1;
      font-weight: 800;
      font-size: 11.5px;
      padding: 4px 10px;
      border-radius: 999px;
      white-space: nowrap;
    }
    .pw-input-wrap { position: relative; display: flex; align-items: center; margin-top: 6px; }
    .pw-input-wrap input { width: 100%; padding-right: 70px; margin-top: 0; }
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
    .pw-toggle-btn:hover { background: #e2e8f0; }
    .assurance-box {
      background: #f8fafc;
      border: 1.5px solid #e2e8f0;
      border-radius: 10px;
      padding: 12px 14px;
      margin: 8px 0 4px;
      font-size: 12.5px;
      transition: all 0.2s ease;
    }
    .assurance-box.matched { background: #f0fdf4; border-color: #86efac; }
    .assurance-box.mismatch { background: #fef2f2; border-color: #fca5a5; }
    .chk-row { display: flex; align-items: center; gap: 8px; margin: 4px 0; color: #64748b; font-weight: 600; }
    .chk-row.valid { color: #15803d; }
    .chk-row.invalid { color: #dc2626; }
    .success-assurance-card { text-align: center; padding: 12px 4px; }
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
        <p class="eyebrow" style="color:#15803d;">PASSWORD RESET COMPLETE</p>
        <h1 style="margin:6px 0 10px;font-size:24px;">Your Password Has Been Updated</h1>
        <p style="color:#475569;font-size:14px;line-height:1.55;margin-bottom:20px;">
          Your new password has been confirmed and saved securely. You may now sign in to the KM Castillo HRIS portal with your new password.
        </p>
        <a href="login.php?reset=1" class="primary" style="display:block;text-align:center;text-decoration:none;padding:13px 18px;border-radius:8px;background:#0284c7;color:#fff;font-weight:800;">
          Sign In Now &rarr;
        </a>
      </div>
    <?php elseif ($valid): ?>
      <p class="eyebrow">SECURE PASSWORD RESET</p>
      <h1 style="font-size:24px;">Choose a new password</h1>
      <p style="font-size:13.5px;color:#475569;line-height:1.5;">
        Enter and confirm your new personal password below.
      </p>

      <div class="emp-badge-box">
        <div>
          <b><?=e($acct['full_name'] ?: $acct['email'])?></b>
          <span><?=e($acct['email'])?></span>
        </div>
        <?php if (!empty($acct['employee_code'])): ?>
          <span class="emp-code-pill"><?=e($acct['employee_code'])?></span>
        <?php endif; ?>
      </div>

      <?php if ($error): ?>
        <div class="alert"><?=e($error)?></div>
      <?php endif; ?>

      <form method="post" id="resetPwForm" style="display:grid;gap:12px;">
        <input type="hidden" name="csrf" value="<?=csrf()?>">
        <input type="hidden" name="token" value="<?=e($token)?>">

        <label>
          New Password
          <div class="pw-input-wrap">
            <input required type="password" id="new_password" name="password" minlength="8" placeholder="Enter your new password (min. 8 characters)" autocomplete="new-password" autofocus>
            <button type="button" class="pw-toggle-btn" data-toggle-pw="new_password">Show</button>
          </div>
        </label>

        <label>
          Confirm New Password
          <div class="pw-input-wrap">
            <input required type="password" id="confirm_password" name="confirm" minlength="8" placeholder="Re-enter your new password to confirm" autocomplete="new-password">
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

        <button type="submit" class="primary" id="savePwBtn">Confirm &amp; Update Password</button>
      </form>
    <?php else: ?>
      <p class="eyebrow" style="color:#dc2626;">LINK EXPIRED OR INVALID</p>
      <h1 style="font-size:22px;">Recovery link unavailable</h1>
      <div class="alert">This password reset link is invalid or has already expired (links expire after 30 minutes).</div>
      <a href="forgot.php" class="primary" style="display:block;text-align:center;text-decoration:none;padding:12px 18px;border-radius:8px;background:#0284c7;color:#fff;font-weight:800;">
        Request a New Reset Link
      </a>
      <a href="login.php" style="text-align:center;color:#0c5d91;font-weight:700;text-decoration:none;margin-top:6px;">&larr; Back to Sign In</a>
    <?php endif; ?>
  </div>

  <script>
    (function () {
      document.querySelectorAll('[data-toggle-pw]').forEach(function (btn) {
        btn.addEventListener('click', function () {
          var inp = document.getElementById(btn.getAttribute('data-toggle-pw'));
          if (!inp) return;
          var isPw = inp.type === 'password';
          inp.type = isPw ? 'text' : 'password';
          btn.textContent = isPw ? 'Hide' : 'Show';
        });
      });

      var p1 = document.getElementById('new_password');
      var p2 = document.getElementById('confirm_password');
      var box = document.getElementById('assuranceBox');
      var chkLen = document.getElementById('chkLength');
      var chkComp = document.getElementById('chkComplexity');
      var chkMatch = document.getElementById('chkMatch');
      var chkMatchText = document.getElementById('chkMatchText');
      var form = document.getElementById('resetPwForm');

      function setRow(el, ok, bad) {
        if (!el) return;
        el.classList.remove('valid', 'invalid');
        var icon = el.querySelector('.chk-icon');
        if (ok) {
          el.classList.add('valid');
          if (icon) icon.innerHTML = '&#10003;';
        } else if (bad) {
          el.classList.add('invalid');
          if (icon) icon.innerHTML = '&#10007;';
        } else {
          if (icon) icon.innerHTML = '&#9675;';
        }
      }

      function validateLive() {
        if (!p1 || !p2) return;
        var v1 = p1.value || '';
        var v2 = p2.value || '';
        var hasLen = v1.length >= 8;
        var hasComp = /[A-Za-z]/.test(v1) && /[0-9]/.test(v1);
        var hasConfirm = v2.length > 0;
        var matches = hasConfirm && v1 === v2;

        setRow(chkLen, hasLen, v1.length > 0 && !hasLen);
        setRow(chkComp, hasComp, v1.length >= 8 && !hasComp);

        if (box) box.classList.remove('matched', 'mismatch');
        if (!hasConfirm) {
          setRow(chkMatch, false, false);
          if (chkMatchText) chkMatchText.textContent = 'Re-enter password above to confirm match';
        } else if (matches) {
          setRow(chkMatch, true, false);
          if (chkMatchText) chkMatchText.textContent = 'Passwords match — confirmed!';
          if (box) box.classList.add('matched');
        } else {
          setRow(chkMatch, false, true);
          if (chkMatchText) chkMatchText.textContent = 'Passwords do not match yet';
          if (box) box.classList.add('mismatch');
        }
      }

      if (p1 && p2) {
        p1.addEventListener('input', validateLive);
        p2.addEventListener('input', validateLive);
      }
      if (form) {
        form.addEventListener('submit', function (e) {
          if (p1.value.length < 8) {
            e.preventDefault();
            alert('Please enter a password with at least 8 characters.');
            p1.focus();
            return;
          }
          if (p1.value !== p2.value) {
            e.preventDefault();
            alert('Password confirmation does not match. Please make sure both password fields are identical.');
            p2.focus();
          }
        });
      }
    })();
  </script>
</body>
</html>
