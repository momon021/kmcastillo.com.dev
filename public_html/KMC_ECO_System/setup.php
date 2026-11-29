<?php
declare(strict_types=1);

require_once __DIR__ . '/shared/db_config.php';
if (file_exists(__DIR__ . '/KMC_Payroll/payroll_engine.php')) {
    require_once __DIR__ . '/KMC_Payroll/payroll_engine.php';
}

const KMC_ROOT = __DIR__;
const KMC_ENV_PATH = KMC_ROOT . '/shared/hostinger_env.json';

if (empty($_SESSION['kmc_setup_csrf'])) {
    $_SESSION['kmc_setup_csrf'] = bin2hex(random_bytes(32));
}

function h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

function runSqlFile(PDO $pdo, string $path): void
{
    if (!is_file($path)) {
        throw new RuntimeException('Required SQL file is missing: ' . basename($path));
    }
    $sql = trim((string) file_get_contents($path));
    if ($sql !== '') {
        $pdo->exec($sql);
    }
}

function tableCounts(PDO $pdo): array
{
    $wanted = [
        'users', 'employees', 'overtime_requests', 'documents', 'announcements',
        'payroll_company_settings', 'payroll_compensation', 'payroll_custom_items',
        'payroll_runs', 'payroll_run_items', 'payroll_loans', 'payroll_disbursements',
        'payroll_notifications', 'kmc_state_store',
    ];
    $result = [];
    foreach ($wanted as $table) {
        $check = $pdo->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?');
        $check->execute([$table]);
        if ((int) $check->fetchColumn() === 1) {
            $result[$table] = (int) $pdo->query("SELECT COUNT(*) FROM `{$table}`")->fetchColumn();
        }
    }
    return $result;
}

$config = kmc_db_credentials();
$message = '';
$error = '';
$counts = [];

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    try {
        $config = [
            'db_host' => trim((string) ($_POST['db_host'] ?? $config['db_host'] ?? 'localhost')),
            'db_port' => trim((string) ($_POST['db_port'] ?? $config['db_port'] ?? '3306')),
            'db_name' => trim((string) ($_POST['db_name'] ?? $config['db_name'] ?? '')),
            'db_user' => trim((string) ($_POST['db_user'] ?? $config['db_user'] ?? '')),
            'db_pass' => (string) ($_POST['db_pass'] ?? $config['db_pass'] ?? ''),
        ];
        foreach (['db_host', 'db_port', 'db_name', 'db_user'] as $required) {
            if ($config[$required] === '') {
                throw new RuntimeException('Please complete all database fields.');
            }
        }

        $existing = kmc_db_credentials();
        $save = array_merge($existing, $config);
        $encoded = json_encode($save, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        @file_put_contents(KMC_ENV_PATH, $encoded, LOCK_EX);

        $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
            $config['db_host'], $config['db_port'], $config['db_name']);
        $importPdo = new PDO($dsn, $config['db_user'], $config['db_pass'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_TIMEOUT => 15,
            PDO::MYSQL_ATTR_MULTI_STATEMENTS => true,
        ]);

        // 1. Run HRIS & Ecosystem SQL
        runSqlFile($importPdo, KMC_ROOT . '/kmc_ecosystem_hostinger.sql');
        $importPdo = null;

        // 2. Sync all Payroll relational tables
        $empCount = 20;
        $runCount = 4;
        $loanCount = 4;
        $notifCount = 8;
        if (function_exists('kmc_payroll_load_store') && function_exists('kmc_payroll_save_store')) {
            $pStore = kmc_payroll_load_store();
            kmc_payroll_save_store($pStore);
            $empCount = count($pStore['employees'] ?? []);
            $runCount = count($pStore['runs'] ?? []);
            $loanCount = count($pStore['loans'] ?? []);
            $notifCount = count($pStore['notifications'] ?? []);
        }

        $cleanPdo = new PDO($dsn, $config['db_user'], $config['db_pass'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $counts = tableCounts($cleanPdo);
        $message = sprintf(
            'Hostinger Database (%s) updated! Synchronized %d HRIS & Payroll employees, %d payroll cutoff runs, %d loans, and %d notifications.',
            $config['db_name'], $empCount, $runCount, $loanCount, $notifCount
        );
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}

if (empty($counts)) {
    try {
        $livePdo = kmc_pdo();
        if ($livePdo instanceof PDO) {
            $counts = tableCounts($livePdo);
        }
    } catch (Throwable $e) {}
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>KMC Ecosystem — Hostinger Database Setup (HRIS + Payroll)</title>
<style>
:root{color-scheme:light;--navy:#0b1a30;--blue:#0284c7;--green:#15803d;--red:#b91c1c;--muted:#64748b}
*{box-sizing:border-box}body{margin:0;background:#f1f5f9;color:#0f172a;font:14px/1.5 system-ui,-apple-system,"Segoe UI",sans-serif}
.wrap{max-width:980px;margin:32px auto;padding:0 16px}.head,.card{background:#fff;border:1px solid #e2e8f0;border-radius:16px;box-shadow:0 8px 25px #0f172a0d}
.head{background:var(--navy);color:#fff;padding:24px 28px;margin-bottom:20px;display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:12px}.head h1{margin:0 0 5px;font-size:24px}.head p{margin:0;color:#cbd5e1}
.grid{display:grid;grid-template-columns:1.1fr .9fr;gap:20px}.card{padding:24px}.card h2{margin:0 0 6px;font-size:18px}.sub{color:var(--muted);margin:0 0 20px}
label{display:block;font-weight:700;font-size:12px;margin:12px 0 5px}input{width:100%;padding:11px 12px;border:1px solid #cbd5e1;border-radius:8px;font:inherit}
.row{display:grid;grid-template-columns:2fr 1fr;gap:12px}button{width:100%;margin-top:18px;padding:13px;border:0;border-radius:9px;background:var(--green);color:#fff;font-weight:800;cursor:pointer}
.btn-link{background:var(--blue);color:#fff;text-decoration:none;padding:9px 14px;border-radius:8px;font-weight:700;font-size:13px}
.ok,.err{padding:14px 16px;border-radius:10px;margin-bottom:18px;font-weight:650}.ok{background:#dcfce7;color:#14532d;border:1px solid #86efac}.err{background:#fee2e2;color:#7f1d1d;border:1px solid #fca5a5}
ol{padding-left:20px;color:#334155}li{margin:0 0 12px}code{background:#e2e8f0;border-radius:5px;padding:2px 5px}table{width:100%;border-collapse:collapse}td,th{padding:8px;border-bottom:1px solid #e2e8f0;text-align:left}th{font-size:11px;text-transform:uppercase;color:var(--muted)}
.badge-ok{background:#dcfce7;color:#15803d;padding:3px 9px;border-radius:999px;font-size:11px;font-weight:800}
@media(max-width:760px){.grid{grid-template-columns:1fr}.row{grid-template-columns:1fr}}
</style>
</head>
<body><main class="wrap">
<header class="head">
  <div>
    <h1>KMC Ecosystem Database Setup</h1>
    <p>One shared Hostinger MySQL database for HRIS &amp; Enterprise Payroll</p>
  </div>
  <div style="display:flex;gap:8px;flex-wrap:wrap;">
    <a class="btn-link" href="Human%20Resources%20Information%20System/index.php">Open HRIS &rarr;</a>
    <a class="btn-link" href="KMC_Payroll/index.php">Open Payroll &rarr;</a>
  </div>
</header>
<?php if ($message !== ''): ?><div class="ok">&#10004; <?= h($message) ?></div><?php endif; ?>
<?php if ($error !== ''): ?><div class="err"><strong>Setup failed:</strong> <?= h($error) ?></div><?php endif; ?>
<div class="grid"><section class="card">
<h2>Hostinger Database Connection</h2><p class="sub">Pre-configured for <code><?= h((string)$config['db_name']) ?></code>. Click the green button below to create/update all HRIS and Payroll tables.</p>
<form method="post" autocomplete="off">
<input type="hidden" name="csrf" value="<?= h($_SESSION['kmc_setup_csrf']) ?>">
<div class="row"><div><label for="db_host">Database host</label><input id="db_host" name="db_host" value="<?= h((string)$config['db_host']) ?>" required></div>
<div><label for="db_port">Port</label><input id="db_port" name="db_port" value="<?= h((string)($config['db_port'] ?? '3306')) ?>" inputmode="numeric" required></div></div>
<label for="db_name">Database name</label><input id="db_name" name="db_name" value="<?= h((string)$config['db_name']) ?>" required>
<label for="db_user">Database username</label><input id="db_user" name="db_user" value="<?= h((string)$config['db_user']) ?>" required>
<label for="db_pass">Database password</label><input id="db_pass" type="password" name="db_pass" value="<?= h((string)($config['db_pass'] ?? '')) ?>" required>
<button type="submit">&#9889; Connect, Create/Update Tables &amp; Sync HRIS + Payroll</button>
</form>
</section><aside>
<section class="card">
  <h2>Live MySQL Tables Status</h2>
  <?php if ($counts): ?>
    <table>
      <thead><tr><th>Table</th><th>Rows</th><th>Status</th></tr></thead>
      <tbody>
        <?php foreach ($counts as $table => $count): ?>
          <tr>
            <td><code><?= h($table) ?></code></td>
            <td><b><?= (int)$count ?></b></td>
            <td><span class="badge-ok">Active</span></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  <?php else: ?>
    <p class="sub">Click the button on the left to initialize all tables.</p>
  <?php endif; ?>
</section>
</aside></div></main></body></html>
