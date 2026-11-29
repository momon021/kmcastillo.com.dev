<?php
declare(strict_types=1);
date_default_timezone_set('Asia/Manila');

// Check if user is already logged into either system
if (session_status() !== PHP_SESSION_ACTIVE) {
    if (!headers_sent()) {
        session_name('PHPSESSID');
        session_start();
    }
}

if (!empty($_SESSION['user']['id'])) {
    header('Location: KMC_ECO_System/Human%20Resources%20Information%20System/portal_select.php');
    exit;
}
if (!empty($_SESSION['gm_user']['id'])) {
    header('Location: Inventory System/MainSource_Inventory/index.php');
    exit;
}

// Check GMFOTBS session
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}
session_name('GMFOTBS_SESS');
session_start();
if (!empty($_SESSION['gm_user']['id'])) {
    header('Location: Inventory System/MainSource_Inventory/index.php');
    exit;
}
session_write_close();

$savedUsername = $_COOKIE['kmc_remember_username'] ?? '';
$error = $_GET['login_error'] ?? '';
$isLoggedOut = isset($_GET['logged_out']) || isset($_GET['reason']);

$_devHost = strtolower($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? '');
$isDevStaging = in_array($_devHost, ['localhost', '127.0.0.1', '::1', 'robust-aliceblue-snail-11.hostingersite.com'], true)
    || strpos($_devHost, 'localhost:') === 0
    || strpos($_devHost, '127.0.0.1:') === 0
    || strpos($_devHost, 'hostingersite.com') !== false;

$devEcoUsers = [];
$devTireUsers = [];
if ($isDevStaging) {
    try {
        $ecoCfgFile = __DIR__ . '/KMC_ECO_System/shared/db_config.php';
        if (is_file($ecoCfgFile)) {
            require_once $ecoCfgFile;
            if (function_exists('kmc_pdo')) {
                $ep = kmc_pdo(false);
                if ($ep instanceof PDO) {
                    $devEcoUsers = $ep->query("
                        SELECT u.email, u.role, COALESCE(e.full_name, u.email) AS full_name, COALESCE(e.position, '') AS position
                        FROM users u
                        LEFT JOIN employees e ON e.user_id = u.id
                        WHERE u.is_active = 1
                        ORDER BY FIELD(u.role, 'admin', 'hr', 'employee'), full_name ASC
                    ")->fetchAll(PDO::FETCH_ASSOC) ?: [];
                }
            }
        }
    } catch (Throwable $e) {}
    try {
        $isLoc = in_array($_devHost, ['localhost', '127.0.0.1', '::1'], true) || strpos($_devHost, 'localhost:') === 0 || strpos($_devHost, '127.0.0.1:') === 0;
        $tDb = $isLoc ? 'kmc_tire_dev' : (getenv('DB_NAME') ?: 'u893272946_KMC_DB_Tire');
        $tUsr = $isLoc ? 'root' : (getenv('DB_USER') ?: 'u893272946_KMC_Tire');
        $tPwd = $isLoc ? '' : (getenv('DB_PASS') ?: 'Concrete.Pancake2026!');
        $tp = new PDO("mysql:host=127.0.0.1;dbname={$tDb};charset=utf8mb4", $tUsr, $tPwd, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 2]);
        $devTireUsers = $tp->query("SELECT username, name, role FROM users WHERE status = 'Active' ORDER BY role ASC, name ASC")->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {}
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>KM Castillo | Single Sign-On (SSO) Portal</title>
  <link rel="icon" type="image/png" href="KMC Website/assets/images/KenLogo_white.png">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Outfit:wght@500;600;700;800&family=Plus+Jakarta+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
  <style>
    :root {
      --navy: #0B132B;
      --navy-light: #152238;
      --gold: #D4AF37;
      --gold-hover: #E5C158;
      --bg: #070B19;
      --card-bg: #FFFFFF;
      --text: #0F172A;
      --muted: #64748B;
      --line: #E2E8F0;
      --danger: #EF4444;
      --success: #10B981;
    }
    * { box-sizing: border-box; margin: 0; padding: 0; }
    body {
      font-family: 'Plus Jakarta Sans', sans-serif;
      background: var(--bg);
      background-image: 
        radial-gradient(circle at 20% 20%, rgba(212, 175, 55, 0.12) 0%, transparent 40%),
        radial-gradient(circle at 80% 80%, rgba(14, 165, 233, 0.1) 0%, transparent 45%);
      min-height: 100vh;
      display: flex;
      flex-direction: column;
      align-items: center;
      justify-content: center;
      padding: 24px 16px;
      color: var(--text);
    }
    .sso-card {
      width: 100%;
      max-width: 440px;
      background: var(--card-bg);
      border-radius: 20px;
      box-shadow: 0 25px 60px rgba(0, 0, 0, 0.45);
      padding: 36px 32px;
      text-align: center;
      position: relative;
      border: 1px solid rgba(255, 255, 255, 0.1);
    }
    .logo-badge {
      background: var(--navy);
      padding: 12px 24px;
      border-radius: 12px;
      display: inline-block;
      margin-bottom: 20px;
      box-shadow: 0 8px 24px rgba(11, 19, 43, 0.25);
    }
    .logo-badge img {
      max-height: 48px;
      width: auto;
      display: block;
    }
    h1 {
      font-family: 'Outfit', sans-serif;
      font-size: 24px;
      font-weight: 700;
      color: var(--navy);
      margin-bottom: 6px;
    }
    .sso-badge {
      display: inline-flex;
      align-items: center;
      gap: 6px;
      padding: 4px 12px;
      background: rgba(212, 175, 55, 0.15);
      color: #92400E;
      border: 1px solid rgba(212, 175, 55, 0.35);
      border-radius: 99px;
      font-size: 11px;
      font-weight: 700;
      text-transform: uppercase;
      letter-spacing: 0.05em;
      margin-bottom: 16px;
    }
    .subtitle {
      font-size: 13px;
      color: var(--muted);
      line-height: 1.5;
      margin-bottom: 24px;
    }
    .form-group {
      text-align: left;
      margin-bottom: 16px;
    }
    label {
      display: block;
      font-size: 12px;
      font-weight: 700;
      color: #334155;
      margin-bottom: 6px;
    }
    input[type="text"], input[type="password"] {
      width: 100%;
      padding: 12px 14px;
      border: 1.5px solid var(--line);
      border-radius: 10px;
      font: inherit;
      font-size: 14px;
      color: var(--text);
      transition: all 0.2s;
      outline: none;
    }
    input[type="text"]:focus, input[type="password"]:focus {
      border-color: var(--gold);
      box-shadow: 0 0 0 3px rgba(212, 175, 55, 0.2);
    }
    .options-row {
      display: flex;
      align-items: center;
      justify-content: space-between;
      margin: 16px 0 20px;
      font-size: 13px;
    }
    .remember-label {
      display: inline-flex;
      align-items: center;
      gap: 8px;
      color: #475569;
      cursor: pointer;
      user-select: none;
      font-weight: 500;
    }
    .remember-label input {
      accent-color: var(--navy);
      width: 16px;
      height: 16px;
    }
    .btn-submit {
      width: 100%;
      padding: 13px 18px;
      background: var(--navy);
      color: #FFFFFF;
      border: none;
      border-radius: 10px;
      font-family: 'Outfit', sans-serif;
      font-size: 15px;
      font-weight: 700;
      cursor: pointer;
      transition: all 0.2s;
      display: flex;
      align-items: center;
      justify-content: center;
      gap: 8px;
    }
    .btn-submit:hover {
      background: var(--navy-light);
      box-shadow: 0 6px 20px rgba(11, 19, 43, 0.3);
      transform: translateY(-1px);
    }
    .alert-box {
      padding: 12px 14px;
      border-radius: 10px;
      font-size: 13px;
      font-weight: 600;
      margin-bottom: 18px;
      text-align: left;
    }
    .alert-danger {
      background: #FEE2E2;
      color: #991B1B;
      border: 1px solid #FCA5A5;
    }
    .alert-success {
      background: #D1FAE5;
      color: #065F46;
      border: 1px solid #6EE7B7;
    }
    .systems-hint {
      margin-top: 24px;
      padding-top: 20px;
      border-top: 1px solid var(--line);
      font-size: 12px;
      color: var(--muted);
      line-height: 1.6;
    }
    .systems-hint b {
      color: var(--navy);
    }
    .footer-link {
      margin-top: 20px;
      display: inline-block;
      color: rgba(255, 255, 255, 0.6);
      text-decoration: none;
      font-size: 13px;
      transition: color 0.2s;
    }
    .footer-link:hover {
      color: #FFFFFF;
    }
  </style>
</head>
<body>

  <main class="sso-card">
    <div class="logo-badge">
      <img src="KMC Website/assets/images/KenLogo_white.png" alt="KM Castillo Tax & Accounting Services">
    </div>

    <h1>KM Castillo Portal</h1>
    <div class="sso-badge">Single Sign-On (SSO) Gateway</div>
    <p class="subtitle">Enter your username and password. You will be automatically routed to your assigned inventory system.</p>

    <?php if ($error): ?>
      <div class="alert-box alert-danger"><?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?></div>
    <?php elseif ($isLoggedOut): ?>
      <div class="alert-box alert-success">You have been signed out successfully.</div>
    <?php endif; ?>

    <div id="ajaxAlert" class="alert-box alert-danger" style="display:none;"></div>

    <form action="login_dispatch.php" method="POST" id="ssoLoginForm">
      <div class="form-group">
        <label for="username">Username</label>
        <input type="text" id="username" name="username" placeholder="e.g. admin_mc or admin_tire" value="<?php echo htmlspecialchars($savedUsername, ENT_QUOTES, 'UTF-8'); ?>" required autofocus autocomplete="username">
      </div>

      <div class="form-group">
        <label for="password">Password</label>
        <input type="password" id="password" name="password" placeholder="Enter your password" required autocomplete="current-password">
      </div>

      <div class="options-row">
        <label class="remember-label">
          <input type="checkbox" name="remember_username" value="1" <?php echo $savedUsername !== '' ? 'checked' : ''; ?>>
          <span>Remember Username</span>
        </label>
      </div>

      <button type="submit" id="submitBtn" class="btn-submit">
        <span>Sign In to System</span>
      </button>
    </form>

    <?php if ($isDevStaging): ?>
      <div style="margin-top:20px;padding:14px;border-radius:12px;background:#f8fafc;border:1.5px dashed #0ea5e9;text-align:left;">
        <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;margin-bottom:10px;">
          <span style="font-size:11px;font-weight:800;letter-spacing:0.06em;text-transform:uppercase;color:#0369a1;">⚡ DEV / STAGING — 1-Click Login</span>
          <span style="font-size:10px;font-weight:700;padding:2px 7px;border-radius:999px;background:#e0f2fe;color:#0369a1;">No Password Needed</span>
        </div>
        <div style="display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:6px;margin-bottom:10px;">
          <button type="button" class="dev-qbtn" onclick="devQuickLogin('kenneth.castillo@kmcastillo.com')" style="padding:7px 8px;border-radius:8px;border:1px solid #cbd5e1;background:#fff;font-size:11.5px;font-weight:700;color:#0f172a;cursor:pointer;text-align:left;">👑 Admin (Kenneth)</button>
          <button type="button" class="dev-qbtn" onclick="devQuickLogin('test.admin@kmcastillo.com')" style="padding:7px 8px;border-radius:8px;border:1px solid #cbd5e1;background:#fff;font-size:11.5px;font-weight:700;color:#0f172a;cursor:pointer;text-align:left;">🛡️ QA Admin (L1)</button>
          <button type="button" class="dev-qbtn" onclick="devQuickLogin('angelicaf.kmcastillo@gmail.com')" style="padding:7px 8px;border-radius:8px;border:1px solid #cbd5e1;background:#fff;font-size:11.5px;font-weight:700;color:#0f172a;cursor:pointer;text-align:left;">🧾 HR (Angelica)</button>
          <button type="button" class="dev-qbtn" onclick="devQuickLogin('monicag.kmcastillo@gmail.com')" style="padding:7px 8px;border-radius:8px;border:1px solid #cbd5e1;background:#fff;font-size:11.5px;font-weight:700;color:#0f172a;cursor:pointer;text-align:left;">📊 Team Leader</button>
          <button type="button" class="dev-qbtn" onclick="devQuickLogin('test.staff@kmcastillo.com')" style="padding:7px 8px;border-radius:8px;border:1px solid #cbd5e1;background:#fff;font-size:11.5px;font-weight:700;color:#0f172a;cursor:pointer;text-align:left;">👤 Staff (QA Test)</button>
          <button type="button" class="dev-qbtn" onclick="devQuickLogin('admin_tire')" style="padding:7px 8px;border-radius:8px;border:1px solid #cbd5e1;background:#fff;font-size:11.5px;font-weight:700;color:#0f172a;cursor:pointer;text-align:left;">🛞 Tire Inv. Admin</button>
        </div>
        <div style="display:flex;gap:6px;align-items:center;">
          <select id="devAnyUserSelect" style="flex:1;min-width:0;padding:8px 10px;border-radius:8px;border:1px solid #cbd5e1;background:#fff;font-size:12px;font-weight:600;color:#0f172a;">
            <option value="">-- Or pick any user (<?=count($devEcoUsers) + count($devTireUsers)?>) --</option>
            <?php if (!empty($devEcoUsers)): ?>
              <optgroup label="KMC Ecosystem (HRIS / Payroll / Marketing)">
                <?php foreach ($devEcoUsers as $du): ?>
                  <option value="<?=htmlspecialchars((string)$du['email'], ENT_QUOTES, 'UTF-8')?>">[<?=strtoupper(htmlspecialchars((string)$du['role'], ENT_QUOTES, 'UTF-8'))?>] <?=htmlspecialchars((string)$du['full_name'], ENT_QUOTES, 'UTF-8')?><?=!empty($du['position']) ? ' — ' . htmlspecialchars((string)$du['position'], ENT_QUOTES, 'UTF-8') : ''?></option>
                <?php endforeach; ?>
              </optgroup>
            <?php endif; ?>
            <?php if (!empty($devTireUsers)): ?>
              <optgroup label="Tire Inventory System">
                <?php foreach ($devTireUsers as $tu): ?>
                  <option value="<?=htmlspecialchars((string)$tu['username'], ENT_QUOTES, 'UTF-8')?>">[TIRE <?=strtoupper(htmlspecialchars((string)$tu['role'], ENT_QUOTES, 'UTF-8'))?>] <?=htmlspecialchars((string)$tu['name'], ENT_QUOTES, 'UTF-8')?> (<?=htmlspecialchars((string)$tu['username'], ENT_QUOTES, 'UTF-8')?>)</option>
                <?php endforeach; ?>
              </optgroup>
            <?php endif; ?>
          </select>
          <button type="button" onclick="const s=document.getElementById('devAnyUserSelect'); if(s.value) devQuickLogin(s.value);" style="padding:8px 12px;border-radius:8px;border:none;background:#0284c7;color:#fff;font-size:12px;font-weight:700;cursor:pointer;white-space:nowrap;">Go →</button>
        </div>
      </div>
    <?php endif; ?>
  </main>

  <a href="index.php" class="footer-link">← Return to kmcastillo.com Homepage</a>

  <script>
    const form = document.getElementById('ssoLoginForm');
    const alertBox = document.getElementById('ajaxAlert');
    const submitBtn = document.getElementById('submitBtn');

    form.addEventListener('submit', async (e) => {
      e.preventDefault();
      alertBox.style.display = 'none';
      submitBtn.disabled = true;
      submitBtn.innerHTML = '<span>Verifying & Routing...</span>';

      try {
        const formData = new FormData(form);
        const res = await fetch(form.action, {
          method: 'POST',
          body: formData,
          headers: { 'X-Requested-With': 'XMLHttpRequest' }
        });
        const data = await res.json();
        if (data.success && data.redirect) {
          window.location.href = data.redirect;
          return;
        } else {
          alertBox.textContent = data.message || 'Invalid username or password.';
          alertBox.style.display = 'block';
        }
      } catch (err) {
        // Fallback to standard HTTP form submit
        form.submit();
        return;
      }
      submitBtn.disabled = false;
      submitBtn.innerHTML = '<span>Sign In to System</span>';
    });

    async function devQuickLogin(username) {
      if (!username) return;
      alertBox.style.display = 'none';
      submitBtn.disabled = true;
      submitBtn.innerHTML = '<span>Switching to ' + username + '...</span>';
      try {
        const fd = new FormData();
        fd.append('username', username);
        fd.append('dev_quick_login', '1');
        const res = await fetch(form.action, {
          method: 'POST',
          body: fd,
          headers: { 'X-Requested-With': 'XMLHttpRequest' }
        });
        const data = await res.json();
        if (data.success && data.redirect) {
          window.location.href = data.redirect;
          return;
        }
        alertBox.textContent = data.message || 'Quick login failed.';
        alertBox.style.display = 'block';
      } catch (err) {
        alertBox.textContent = 'Quick login error: ' + err.message;
        alertBox.style.display = 'block';
      }
      submitBtn.disabled = false;
      submitBtn.innerHTML = '<span>Sign In to System</span>';
    }
  </script>
</body>
</html>
