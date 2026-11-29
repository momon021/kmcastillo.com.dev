<?php
declare(strict_types=1);
require __DIR__ . '/config.php';

$error = '';
$message = '';
$localLink = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals(csrf(), $_POST['csrf'] ?? '')) {
        $error = 'Security token expired. Please refresh the page and try again.';
    } else {
        $identifier = strtolower(trim((string)($_POST['email'] ?? '')));
        if ($identifier === '') {
            $error = 'Please enter your registered email address or Employee ID.';
        } else {
            try {
                $pdo = db();
                $st = $pdo->prepare('
                    SELECT u.id, u.email, e.full_name, e.employee_code
                    FROM users u
                    LEFT JOIN employees e ON e.user_id = u.id
                    WHERE (LOWER(u.email) = ? OR LOWER(e.email) = ? OR LOWER(e.employee_code) = ?)
                      AND u.is_active = 1
                    LIMIT 1
                ');
                $st->execute([$identifier, $identifier, $identifier]);
                $acct = $st->fetch();

                if ($acct) {
                    $token = bin2hex(random_bytes(32));
                    $tokenHash = hash('sha256', $token);
                    $pdo->prepare('UPDATE users SET reset_token_hash = ?, reset_expires_at = DATE_ADD(NOW(), INTERVAL 30 MINUTE) WHERE id = ?')
                        ->execute([$tokenHash, (int)$acct['id']]);

                    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
                    $host   = $_SERVER['HTTP_HOST'] ?? 'kmcastillo.com';
                    $dirUrl = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '')), '/');
                    $link   = "{$scheme}://{$host}{$dirUrl}/reset.php?token=" . urlencode($token);

                    kmc_send_password_reset_email([
                        'email'         => $acct['email'],
                        'full_name'     => $acct['full_name'] ?: $acct['email'],
                        'employee_code' => $acct['employee_code'] ?: '',
                        'reset_link'    => $link,
                    ]);

                    audit((int)$acct['id'], 'password_reset_requested', 'user', (string)$acct['id'], 'Self-service password reset link issued');

                    $isLocal = in_array($_SERVER['SERVER_NAME'] ?? '', ['localhost', '127.0.0.1'], true);
                    if ($isLocal) {
                        $localLink = $link;
                    }
                }

                $message = 'If your account is registered and active, a password reset link has been sent to your email address. The link expires in 30 minutes.';
            } catch (Throwable $e) {
                $error = 'Unable to process your request right now. Please try again shortly.';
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
  <title>Reset Password | KM Castillo ECOSYSTEM HRIS</title>
  <link rel="stylesheet" href="assets/style.css">
  <style>
    .reset-card { max-width: 450px; width: 100%; }
    .local-test-box {
      background: #eff6ff;
      border: 1px solid #bfdbfe;
      border-radius: 10px;
      padding: 12px 14px;
      font-size: 12.5px;
      color: #1e3a8a;
      word-break: break-all;
    }
    .local-test-box a {
      color: #0284c7;
      font-weight: 700;
    }
  </style>
</head>
<body class="auth-bg">
  <form class="auth-card reset-card" method="post">
    <div class="auth-brand-badge">
      <img src="assets/images/KenLogo_white.png" alt="KM Castillo Logo">
      <div class="auth-brand-text">
        <b>KM Castillo</b>
        <small>ECOSYSTEM HRIS</small>
      </div>
    </div>

    <p class="eyebrow">ACCOUNT RECOVERY</p>
    <h1 style="font-size:24px;">Reset your password</h1>
    <p style="font-size:13.5px;color:#475569;line-height:1.5;">
      Enter your registered company email address or Employee ID (e.g. <b>KMC-001</b>). We will email you a secure password reset link valid for 30 minutes.
    </p>

    <?php if ($error): ?>
      <div class="alert"><?=e($error)?></div>
    <?php endif; ?>

    <?php if ($message): ?>
      <div class="success"><?=e($message)?></div>
    <?php endif; ?>

    <?php if ($localLink): ?>
      <div class="local-test-box">
        <b>Local XAMPP Testing Link:</b><br>
        <a href="<?=e($localLink)?>">Open Password Reset Page &rarr;</a>
      </div>
    <?php endif; ?>

    <input type="hidden" name="csrf" value="<?=csrf()?>">
    <label>
      Email address or Employee ID
      <input required type="text" name="email" placeholder="name@kmcastillo.com or KMC-001" autocomplete="username" autofocus>
    </label>

    <button type="submit" class="primary">Send Password Reset Link</button>
    <a href="login.php" style="text-align:center;color:#0c5d91;font-weight:700;text-decoration:none;">&larr; Back to Sign In</a>
  </form>
</body>
</html>
