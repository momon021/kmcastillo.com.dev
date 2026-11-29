<?php
declare(strict_types=1);

require_once __DIR__ . '/payroll_engine.php';
$me = kmc_payroll_require_login(false);

if (empty($_SESSION['kmc_payroll_setup_csrf'])) {
    $_SESSION['kmc_payroll_setup_csrf'] = bin2hex(random_bytes(32));
}

function ps_h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

function ps_table_exists(PDO $pdo, string $table): bool
{
    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?'
    );
    $stmt->execute([$table]);
    return (int) $stmt->fetchColumn() === 1;
}

$message = '';
$error = '';
$counts = [];
$cfg = kmc_db_credentials();

$tablesToInspect = [
    'users', 'employees', 'overtime_requests',
    'payroll_company_settings', 'payroll_compensation', 'payroll_custom_items',
    'payroll_runs', 'payroll_run_items', 'payroll_loans', 'payroll_disbursements',
    'payroll_notifications', 'kmc_state_store',
];

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    try {
        $submitted = [
            'db_host' => trim((string) ($_POST['db_host'] ?? $cfg['db_host'] ?? 'localhost')),
            'db_port' => trim((string) ($_POST['db_port'] ?? $cfg['db_port'] ?? '3306')),
            'db_name' => trim((string) ($_POST['db_name'] ?? $cfg['db_name'] ?? '')),
            'db_user' => trim((string) ($_POST['db_user'] ?? $cfg['db_user'] ?? '')),
            'db_pass' => (string) ($_POST['db_pass'] ?? $cfg['db_pass'] ?? ''),
        ];
        foreach (['db_host', 'db_port', 'db_name', 'db_user'] as $field) {
            if ($submitted[$field] === '') {
                throw new RuntimeException('Complete all Hostinger database fields.');
            }
        }

        // Save credentials first so kmc_pdo() uses them
        $savedConfig = array_merge($cfg, $submitted);
        $encodedConfig = json_encode(
            $savedConfig,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
        );
        @file_put_contents(KMC_ENV_FILE, $encodedConfig, LOCK_EX);
        $cfg = $savedConfig;

        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
            $submitted['db_host'],
            $submitted['db_port'],
            $submitted['db_name']
        );
        $pdo = new PDO($dsn, $submitted['db_user'], $submitted['db_pass'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_TIMEOUT => 15,
            PDO::MYSQL_ATTR_MULTI_STATEMENTS => true,
        ]);

        // 1. If HRIS / Ecosystem SQL exists, run it to ensure users, employees, overtime_requests exist
        $hrisSql = dirname(__DIR__) . '/Human Resources Information System/database.sql';
        if (!is_file($hrisSql)) {
            $hrisSql = dirname(__DIR__) . '/kmc_ecosystem_hostinger.sql';
        }
        if (is_file($hrisSql)) {
            $rawHris = trim((string) file_get_contents($hrisSql));
            if ($rawHris !== '') {
                $pdo->exec($rawHris);
            }
        }
        $pdo = null;

        // 2. Run kmc_payroll_hostinger.sql or load+save store to create and seed all 8 relational Payroll tables
        $store = kmc_payroll_load_store();
        kmc_payroll_save_store($store);

        $message = sprintf(
            'Connected to Hostinger MySQL (%s)! Installed and synchronized %d HRIS-linked employees, %d payroll cutoff runs, %d loans, and %d notifications across all relational tables.',
            $submitted['db_name'],
            count($store['employees'] ?? []),
            count($store['runs'] ?? []),
            count($store['loans'] ?? []),
            count($store['notifications'] ?? [])
        );
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}

// Live Table Inspection on Page Load
try {
    $livePdo = kmc_payroll_ensure_tables();
    if ($livePdo instanceof PDO) {
        foreach ($tablesToInspect as $table) {
            if (ps_table_exists($livePdo, $table)) {
                $counts[$table] = (int) $livePdo->query("SELECT COUNT(*) FROM `{$table}`")->fetchColumn();
            }
        }
    }
} catch (Throwable $e) {}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Payroll &amp; HRIS Database Setup | KMC Ecosystem</title>
<style>
:root{--navy:#0b1a30;--blue:#0284c7;--green:#15803d;--muted:#64748b}*{box-sizing:border-box}
body{margin:0;background:#f1f5f9;color:#0f172a;font:14px/1.55 system-ui,-apple-system,"Segoe UI",sans-serif}
.wrap{max-width:960px;margin:34px auto;padding:0 16px}.head,.card{border-radius:16px;box-shadow:0 8px 24px #0f172a0d}
.head{padding:24px 28px;background:var(--navy);color:#fff;margin-bottom:20px;display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:12px}.head h1{margin:0 0 4px;font-size:22px}.head p{margin:0;color:#cbd5e1}
.grid{display:grid;grid-template-columns:1.1fr .9fr;gap:20px}.card{background:#fff;border:1px solid #e2e8f0;padding:24px}.card h2{margin:0 0 7px;font-size:18px}.sub{margin:0 0 16px;color:var(--muted)}
label{display:block;margin:11px 0 5px;font-size:12px;font-weight:750}input{width:100%;padding:10px 11px;border:1px solid #cbd5e1;border-radius:8px;font:inherit}.row{display:grid;grid-template-columns:2fr 1fr;gap:10px}
button,.link{display:inline-block;border:0;border-radius:9px;padding:12px 16px;font-weight:800;text-decoration:none;cursor:pointer;text-align:center}button{width:100%;background:var(--green);color:#fff;margin-top:14px}.link{background:#0284c7;color:#fff}
.ok,.err{padding:14px 16px;border-radius:10px;margin-bottom:18px;font-weight:650}.ok{background:#dcfce7;color:#14532d;border:1px solid #86efac}.err{background:#fee2e2;color:#7f1d1d;border:1px solid #fca5a5}
ol{padding-left:20px;color:#334155}li{margin-bottom:9px}code{background:#e2e8f0;border-radius:5px;padding:2px 5px}table{width:100%;border-collapse:collapse;margin-top:8px}th,td{padding:7px 8px;border-bottom:1px solid #e2e8f0;text-align:left}th{font-size:11px;text-transform:uppercase;color:var(--muted)}
.badge-ok{background:#dcfce7;color:#15803d;padding:3px 9px;border-radius:999px;font-size:11px;font-weight:800}
@media(max-width:720px){.grid{grid-template-columns:1fr}}
</style>
</head>
<body><main class="wrap">
<header class="head">
  <div>
    <h1>Payroll &amp; HRIS Database Setup</h1>
    <p>One-Click Hostinger MySQL Installer &amp; Live Relational Table Synchronizer</p>
  </div>
  <div style="display:flex;gap:8px;">
    <a class="link" href="index.php">Open Payroll System &rarr;</a>
    <a class="link" style="background:rgba(255,255,255,0.15);" href="../Human%20Resources%20Information%20System/index.php">Open HRIS &rarr;</a>
  </div>
</header>
<?php if ($message !== ''): ?><div class="ok">&#10004; <?= ps_h($message) ?></div><?php endif; ?>
<?php if ($error !== ''): ?><div class="err"><strong>Installation failed:</strong> <?= ps_h($error) ?></div><?php endif; ?>
<div class="grid"><section class="card">
<h2>Hostinger MySQL Database Credentials</h2>
<p class="sub">Pre-configured with your Hostinger database (<code><?= ps_h((string)($cfg['db_name'] ?? 'u893272946_kmc_eco_db')) ?></code>). Click the green button below to create and populate all HRIS &amp; Payroll tables.</p>
<form method="post" autocomplete="off">
<input type="hidden" name="csrf" value="<?= ps_h($_SESSION['kmc_payroll_setup_csrf']) ?>">
<div class="row"><div><label for="db_host">MySQL host</label><input id="db_host" name="db_host" value="<?= ps_h((string)($cfg['db_host'] ?? 'localhost')) ?>" required></div><div><label for="db_port">Port</label><input id="db_port" name="db_port" value="<?= ps_h((string)($cfg['db_port'] ?? '3306')) ?>" required></div></div>
<label for="db_name">Hostinger Database Name</label><input id="db_name" name="db_name" value="<?= ps_h((string)($cfg['db_name'] ?? 'u893272946_kmc_eco_db')) ?>" required>
<label for="db_user">Database Username</label><input id="db_user" name="db_user" value="<?= ps_h((string)($cfg['db_user'] ?? 'u893272946_kmc_eco')) ?>" required>
<label for="db_pass">Database Password</label><input id="db_pass" type="password" name="db_pass" value="<?= ps_h((string)($cfg['db_pass'] ?? 'Concrete.EcoSystem026!')) ?>" required>
<button type="submit">&#9889; Connect &amp; Sync All Payroll + HRIS Tables Now</button>
</form>
</section><aside>
<section class="card">
  <h2>Live MySQL Tables Status</h2>
  <?php if ($counts): ?>
    <table>
      <thead><tr><th>Table Name</th><th>Rows</th><th>Status</th></tr></thead>
      <tbody>
        <?php foreach ($counts as $table => $count): ?>
          <tr>
            <td><code><?= ps_h($table) ?></code></td>
            <td><b><?= (int)$count ?></b></td>
            <td><span class="badge-ok">Active</span></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  <?php else: ?>
    <p class="sub">Click the green sync button on the left to initialize all tables.</p>
  <?php endif; ?>
</section>
</aside></div></main></body></html>
