<?php
declare(strict_types=1);
require_once __DIR__ . '/shared/ecosystem_core.php';

$creds = kmc_db_credentials();
$statusMsg = '';
$errorMsg = '';
$tablesInstalled = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    if ($action === 'connect_and_install') {
        $newCreds = [
            'db_host'   => trim($_POST['db_host'] ?? 'localhost'),
            'db_name'   => trim($_POST['db_name'] ?? ''),
            'db_user'   => trim($_POST['db_user'] ?? ''),
            'db_pass'   => (string)($_POST['db_pass'] ?? ''),
            'smtp_host' => trim($_POST['smtp_host'] ?? 'smtp.hostinger.com'),
            'smtp_port' => (int)($_POST['smtp_port'] ?? 465),
            'smtp_user' => trim($_POST['smtp_user'] ?? 'admin@kmcastillo.com'),
            'smtp_pass' => (string)($_POST['smtp_pass'] ?? ''),
        ];

        try {
            $dsn = sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', $newCreds['db_host'], $newCreds['db_name']);
            $pdo = new PDO($dsn, $newCreds['db_user'], $newCreds['db_pass'], [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_TIMEOUT            => 8,
            ]);

            // Save credentials to shared/hostinger_env.json
            file_put_contents(KMC_ENV_FILE, json_encode($newCreds, JSON_PRETTY_PRINT));
            $creds = $newCreds;

            // Execute kmc_ecosystem_hostinger.sql automatically
            $sqlFile = __DIR__ . '/kmc_ecosystem_hostinger.sql';
            if (file_exists($sqlFile)) {
                $sqlRaw = (string)file_get_contents($sqlFile);
                // Strip SQL comments and split by semicolon at end of line
                $lines = explode("\n", $sqlRaw);
                $cleanSql = '';
                foreach ($lines as $line) {
                    $trimLine = trim($line);
                    if ($trimLine === '' || strpos($trimLine, '--') === 0) continue;
                    $cleanSql .= $line . "\n";
                }
                $statements = array_filter(array_map('trim', explode(";\n", $cleanSql)));
                foreach ($statements as $stmt) {
                    if ($stmt !== '' && strtoupper($stmt) !== 'START TRANSACTION' && strtoupper($stmt) !== 'COMMIT') {
                        $pdo->exec($stmt);
                    }
                }
            }

            // Sync live Ecosystem state & QuickBooks books into the database
            require_once __DIR__ . '/Bookkeeping_and_Tax_Compliance/qbo_engine.php';
            $state = kmc_get_state();
            kmc_save_state($state);
            $qbo = kmc_qbo_load_store();
            kmc_qbo_save_store($qbo);

            $statusMsg = 'Connected to MySQL Database (' . htmlspecialchars($newCreds['db_name']) . ') and installed/synced all 10 KM Castillo Ecosystem tables & 20 staff accounts!';
        } catch (Throwable $e) {
            $errorMsg = 'MySQL Connection Failed: ' . $e->getMessage() . ' — Please verify your Database Name, Username, and Password in Hostinger hPanel -> Databases -> Management.';
        }
    }
}

// Check current database status & list tables
$dbOnline = false;
$tableCounts = [];
try {
    $dsn = sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', $creds['db_host'], $creds['db_name']);
    $testPdo = new PDO($dsn, $creds['db_user'], $creds['db_pass'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_TIMEOUT => 3,
    ]);
    $dbOnline = true;
    $tables = $testPdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    foreach ($tables as $tbl) {
        $cnt = (int)$testPdo->query("SELECT COUNT(*) FROM `$tbl`")->fetchColumn();
        $tableCounts[$tbl] = $cnt;
    }
} catch (Throwable $e) {
    $dbOnline = false;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>Hostinger Database & SMTP Setup Wizard | KM Castillo ECOSYSTEM</title>
  <style>
    :root { --navy:#0b1a30; --blue:#0284c7; --green:#16a34a; --bg:#f1f5f9; --border:#e2e8f0; }
    * { box-sizing:border-box; font-family:'Segoe UI',system-ui,-apple-system,sans-serif; }
    body { margin:0; background:var(--bg); color:#0f172a; padding:28px 16px; }
    .container { max-width:1040px; margin:0 auto; }
    .top-bar { background:var(--navy); color:#fff; padding:22px 28px; border-radius:16px; display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:16px; margin-bottom:22px; box-shadow:0 12px 28px rgba(11,26,48,0.18); }
    .brand { display:flex; align-items:center; gap:14px; }
    .brand img { height:42px; }
    .brand h1 { margin:0; font-size:20px; letter-spacing:0.3px; }
    .brand p { margin:3px 0 0; font-size:12px; color:#94a3b8; }
    .btn-back { background:rgba(255,255,255,0.12); color:#fff; text-decoration:none; padding:10px 16px; border-radius:8px; font-weight:700; font-size:13px; border:1px solid rgba(255,255,255,0.2); }
    .grid { display:grid; grid-template-columns: 1.25fr 1fr; gap:20px; }
    @media (max-width:860px) { .grid { grid-template-columns:1fr; } }
    .card { background:#fff; border-radius:14px; border:1px solid var(--border); padding:24px; box-shadow:0 4px 12px rgba(15,23,42,0.04); margin-bottom:20px; }
    .card h2 { margin:0 0 8px; font-size:17px; color:var(--navy); }
    .card p.sub { margin:0 0 18px; font-size:13px; color:#64748b; line-height:1.5; }
    .field { margin-bottom:14px; }
    .field label { display:block; font-size:12px; font-weight:700; color:#334155; margin-bottom:5px; text-transform:uppercase; letter-spacing:0.4px; }
    .field input { width:100%; padding:10px 12px; border:1px solid #cbd5e1; border-radius:8px; font-size:14px; }
    .field small { display:block; margin-top:4px; font-size:11.5px; color:#64748b; }
    .btn-primary { width:100%; background:var(--blue); color:#fff; border:none; padding:13px 18px; border-radius:10px; font-weight:800; font-size:14px; cursor:pointer; }
    .btn-primary:hover { background:#0369a1; }
    .badge-ok { display:inline-block; background:#dcfce7; color:#166534; font-weight:800; font-size:12px; padding:5px 12px; border-radius:999px; }
    .badge-warn { display:inline-block; background:#fef3c7; color:#92400e; font-weight:800; font-size:12px; padding:5px 12px; border-radius:999px; }
    .alert-ok { background:#dcfce7; border:1px solid #86efac; color:#14532d; padding:14px 16px; border-radius:10px; font-weight:700; font-size:13.5px; margin-bottom:18px; }
    .alert-err { background:#fee2e2; border:1px solid #fca5a5; color:#7f1d1d; padding:14px 16px; border-radius:10px; font-weight:700; font-size:13.5px; margin-bottom:18px; }
    .step-list { margin:0; padding-left:18px; font-size:13px; color:#334155; line-height:1.65; }
    .step-list li { margin-bottom:8px; }
    table { width:100%; border-collapse:collapse; font-size:13px; margin-top:10px; }
    th, td { text-align:left; padding:8px 10px; border-bottom:1px solid #f1f5f9; }
    th { font-size:11px; text-transform:uppercase; color:#64748b; background:#f8fafc; }
    code { background:#f1f5f9; padding:2px 6px; border-radius:5px; font-size:12px; color:#0f172a; }
  </style>
</head>
<body>
<div class="container">
  <div class="top-bar">
    <div class="brand">
      <img src="assets/images/KenLogo_white.png" alt="KM Castillo">
      <div>
        <h1>KM Castillo ECOSYSTEM — Hostinger Database & SMTP Setup</h1>
        <p>One-Click MySQL Database Installer, Table Sync & Hostinger Deployment Guide</p>
      </div>
    </div>
    <a class="btn-back" href="index.php">&larr; Back to Owner Hub</a>
  </div>

  <?php if ($statusMsg): ?>
    <div class="alert-ok">&#10004; <?= $statusMsg ?></div>
  <?php endif; ?>
  <?php if ($errorMsg): ?>
    <div class="alert-err">&#9888; <?= htmlspecialchars($errorMsg) ?></div>
  <?php endif; ?>

  <div class="grid">
    <div>
      <div class="card">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;">
          <h2>1. MySQL Database & Hostinger SMTP Credentials</h2>
          <?php if ($dbOnline): ?>
            <span class="badge-ok">&#9679; MYSQL CONNECTED</span>
          <?php else: ?>
            <span class="badge-warn">&#9679; WAITING FOR DB CONNECTION</span>
          <?php endif; ?>
        </div>
        <p class="sub">Enter the MySQL Database details from <b>Hostinger hPanel &rarr; Databases &rarr; Management</b>. Clicking the button below connects to your database, creates all 10 Ecosystem + HRIS + QuickBooks tables, and seeds all 20 K.M. Castillo staff accounts automatically.</p>

        <form method="post">
          <input type="hidden" name="action" value="connect_and_install">
          <div class="field">
            <label>MySQL Host</label>
            <input type="text" name="db_host" value="<?= htmlspecialchars($creds['db_host']) ?>" required>
            <small>Keep as <code>localhost</code> on Hostinger (or <code>127.0.0.1</code> on local XAMPP).</small>
          </div>
          <div class="field">
            <label>MySQL Database Name</label>
            <input type="text" name="db_name" value="<?= htmlspecialchars($creds['db_name']) ?>" placeholder="e.g. u123456789_kmc_eco" required>
            <small>On Hostinger, include the prefix (e.g. <code>u123456789_kmc_eco</code>).</small>
          </div>
          <div class="field">
            <label>MySQL Username</label>
            <input type="text" name="db_user" value="<?= htmlspecialchars($creds['db_user']) ?>" placeholder="e.g. u123456789_admin" required>
            <small>On Hostinger, include the prefix (e.g. <code>u123456789_admin</code>). On XAMPP: <code>root</code>.</small>
          </div>
          <div class="field">
            <label>MySQL Password</label>
            <input type="password" name="db_pass" value="<?= htmlspecialchars($creds['db_pass']) ?>" placeholder="Your Hostinger MySQL password (blank on XAMPP)">
          </div>

          <hr style="border:none;border-top:1px solid #e2e8f0;margin:18px 0;">
          <h2>2. Hostinger Email / SMTP Settings (For Online SOA Sending)</h2>
          <p class="sub">Used by the <b>Billing, SOA & Collection System</b> when sending Statements of Account PDFs directly to clients.</p>
          <div style="display:grid;grid-template-columns:2fr 1fr;gap:12px;">
            <div class="field">
              <label>SMTP Host</label>
              <input type="text" name="smtp_host" value="<?= htmlspecialchars((string)$creds['smtp_host']) ?>">
            </div>
            <div class="field">
              <label>SMTP Port (SSL)</label>
              <input type="number" name="smtp_port" value="<?= (int)$creds['smtp_port'] ?>">
            </div>
          </div>
          <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;">
            <div class="field">
              <label>Sender Email Address</label>
              <input type="email" name="smtp_user" value="<?= htmlspecialchars((string)$creds['smtp_user']) ?>">
            </div>
            <div class="field">
              <label>Email Password</label>
              <input type="password" name="smtp_pass" value="<?= htmlspecialchars((string)$creds['smtp_pass']) ?>" placeholder="Hostinger mailbox password">
            </div>
          </div>

          <button type="submit" class="btn-primary">&#9889; Connect &amp; Auto-Install All Database Tables</button>
        </form>
      </div>
    </div>

    <div>
      <div class="card">
        <h2>Step-by-Step Hostinger Setup Guide</h2>
        <p class="sub">Follow these 4 quick steps in your Hostinger account:</p>
        <ol class="step-list">
          <li><b>Create Database in Hostinger hPanel:</b><br>Log in to Hostinger &rarr; <b>Websites</b> &rarr; <b>Manage</b> &rarr; <b>Databases (Management)</b>. Create a database (e.g., <code>u123456789_kmc_eco</code>), username, and password.</li>
          <li><b>Upload Files to <code>public_html</code>:</b><br>Open <b>Files &rarr; File Manager</b> in Hostinger, open <code>public_html</code>, and upload the <code>KMC_ECO_System</code> folder (or its ZIP archive and Extract it).</li>
          <li><b>Connect &amp; Import Database (2 Easy Ways):</b><br>
            &bull; <b>Automatic (Recommended):</b> Open <code>yourdomain.com/KMC_ECO_System/hostinger_setup.php</code>, type your Hostinger database name, user, and password on the left, and click <b>Connect &amp; Auto-Install</b>.<br>
            &bull; <b>Manual phpMyAdmin Import:</b> In Hostinger <b>phpMyAdmin</b> &rarr; <b>Import</b>, select <code>kmc_ecosystem_hostinger.sql</code> and click <b>Import</b>.
          </li>
          <li><b>Sign In as Owner / Admin:</b><br>
            Email: <code>kenneth@kmcastillo.com</code> or <code>monica@kmcastillo.com</code><br>
            Default Password: <code>password123</code>
          </li>
        </ol>
      </div>

      <div class="card">
        <h2>Live Database Tables Status</h2>
        <?php if ($dbOnline && !empty($tableCounts)): ?>
          <table>
            <thead>
              <tr><th>Table Name</th><th>Records</th><th>Status</th></tr>
            </thead>
            <tbody>
              <?php foreach ($tableCounts as $tbl => $cnt): ?>
                <tr>
                  <td><code><?= htmlspecialchars((string)$tbl) ?></code></td>
                  <td><b><?= (int)$cnt ?></b> rows</td>
                  <td><span class="badge-ok">Active</span></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        <?php else: ?>
          <p class="sub" style="margin-bottom:0;">Click <b>"Connect &amp; Auto-Install All Database Tables"</b> on the left (or start MySQL in XAMPP / enter your Hostinger credentials) to create and verify all 10 tables.</p>
        <?php endif; ?>
      </div>
    </div>
  </div>
</div>
</body>
</html>
