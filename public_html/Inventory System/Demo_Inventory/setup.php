<?php
/**
 * Demo Company Inventory System — Database Setup & Reset Utility
 */
require_once __DIR__ . '/config.php';

$pdo = db();
unset($_SESSION['demo_schema_v2_checked']);
ensure_user_schema($pdo);

$compCount = (int)$pdo->query("SELECT COUNT(*) FROM companies")->fetchColumn();
$brCount   = (int)$pdo->query("SELECT COUNT(*) FROM branches")->fetchColumn();
$userCount = (int)$pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();
$itemCount = (int)$pdo->query("SELECT COUNT(*) FROM items")->fetchColumn();
$invCount  = (int)$pdo->query("SELECT COUNT(*) FROM branch_inventory")->fetchColumn();
$movCount  = (int)$pdo->query("SELECT COUNT(*) FROM movements")->fetchColumn();
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>Demo Company Inventory Setup | KM Castillo</title>
  <link rel="stylesheet" href="assets/style.css">
</head>
<body style="background:#0B132B; color:#1E293B; min-height:100vh; display:flex; align-items:center; justify-content:center; padding:24px;">
  <div class="panel" style="max-width:740px; width:100%; background:#FFFFFF; border-radius:16px; padding:28px 32px; box-shadow:0 20px 50px rgba(0,0,0,0.4);">
    <div style="display:flex; align-items:center; justify-content:space-between; gap:14px; border-bottom:1px solid #E2E8F0; padding-bottom:16px; margin-bottom:20px;">
      <div style="display:flex; align-items:center; gap:12px;">
        <img src="assets/images/logo.png" alt="KM Castillo" style="height:44px; background:#0B132B; padding:6px; border-radius:10px;">
        <div>
          <span style="font-size:11px; font-weight:800; color:#C5A059; text-transform:uppercase; letter-spacing:1px;">KM Castillo Enterprise Demo</span>
          <h2 style="margin:2px 0 0; color:#0B132B; font-size:21px;">Demo Company Inventory Database Ready</h2>
        </div>
      </div>
      <span class="pill pill-green" style="font-size:12px; font-weight:800; padding:5px 12px;">● DB Initialized</span>
    </div>

    <p style="font-size:13.5px; color:#475569; margin:0 0 18px; line-height:1.5;">
      Database <code><?= h(DB_NAME) ?></code> is configured and populated for <b>Demo Company</b> with <b><?= $brCount ?> branches</b>, <b><?= $itemCount ?> generic multi-industry SKUs</b>, <b><?= $invCount ?> branch inventory records</b>, and <b><?= $movCount ?> sample stock transactions</b>.
    </p>

    <div class="table-wrap" style="margin-bottom:22px;">
      <table>
        <thead>
          <tr>
            <th>Role / Persona</th>
            <th>Username</th>
            <th>Password</th>
            <th>Assigned Scope</th>
          </tr>
        </thead>
        <tbody>
          <tr>
            <td><b>System Owner / Developer</b></td>
            <td><code>kmc_demo</code> <em>(or <code>kmc_admin</code>)</em></td>
            <td><code>Demo.KMC026!</code></td>
            <td>Super Admin (All Companies, AI Stock Advisor &amp; License Console)</td>
          </tr>
          <tr>
            <td><b>Demo Company Owner</b></td>
            <td><code>admin_demo</code></td>
            <td><code>adminDemo.kmc!</code></td>
            <td>Company Admin — <b>Demo Company</b> (All 3 Branches)</td>
          </tr>
          <tr>
            <td><b>Main HQ Staff</b></td>
            <td><code>staff_demo</code></td>
            <td><code>staff123</code></td>
            <td><b>Demo Company</b> — DEMO COMPANY - MAIN HEADQUARTERS</td>
          </tr>
          <tr>
            <td><b>North Hub Staff</b></td>
            <td><code>staff_demo_north</code></td>
            <td><code>staff123</code></td>
            <td><b>Demo Company</b> — DEMO COMPANY - NORTH DISTRIBUTION HUB</td>
          </tr>
          <tr>
            <td><b>South Branch Staff</b></td>
            <td><code>staff_demo_south</code></td>
            <td><code>staff123</code></td>
            <td><b>Demo Company</b> — DEMO COMPANY - SOUTH RETAIL &amp; WAREHOUSE</td>
          </tr>
        </tbody>
      </table>
    </div>

    <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px;">
      <a href="kmc_demo_inventory_hostinger.sql" download class="btn light" style="font-weight:700;">
        ⬇ Download Hostinger SQL Dump (.SQL)
      </a>
      <a href="login.php" class="btn primary" style="padding:10px 24px; font-weight:800;">
        Go to Demo Inventory Login &rarr;
      </a>
    </div>
  </div>
</body>
</html>
