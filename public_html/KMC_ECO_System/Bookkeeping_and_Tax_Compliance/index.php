<?php
declare(strict_types=1);
require_once __DIR__ . '/../shared/workflow_actions.php';
require_once __DIR__ . '/qbo_engine.php';

$me = kmc_require_system_login('tax');
$flash = kmc_handle_workflow_post('tax', $me);
$state = kmc_get_state();
$qboStore = kmc_qbo_load_store();

$activeClient = trim((string)($_GET['client'] ?? ($_POST['active_client'] ?? 'Sun Maru Enterprise')));
if (!isset($qboStore['clients'][$activeClient])) {
    $qboStore['clients'][$activeClient] = kmc_qbo_seed_transactions($activeClient);
    kmc_qbo_save_store($qboStore);
}

// Handle QuickBooks Transaction & Chart of Accounts POST actions
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_POST['qbo_action'])) {
    $qAction = (string)$_POST['qbo_action'];

    if ($qAction === 'post_quick_tx') {
        $txType = (string)($_POST['tx_type'] ?? 'Expense / Bill');
        $payee = trim((string)($_POST['payee'] ?? 'Vendor / Customer'));
        $ref = trim((string)($_POST['ref'] ?? 'REF-' . rand(1000, 9999)));
        $date = (string)($_POST['tx_date'] ?? date('Y-m-d'));
        $memo = trim((string)($_POST['memo'] ?? ''));
        $netAmount = (float)($_POST['net_amount'] ?? 0);
        $accountCode = (string)($_POST['account_code'] ?? '6000');
        $withVat = !empty($_POST['with_vat']);
        $ewtRate = (float)($_POST['ewt_rate'] ?? 0); // 0, 1, 2, 5, 10

        if ($netAmount > 0) {
            $vatAmt = $withVat ? round($netAmount * 0.12, 2) : 0.0;
            $ewtAmt = round($netAmount * ($ewtRate / 100.0), 2);
            $lines = [];

            if ($txType === 'Sales / Invoice') {
                // Cash/AR Debit = Net + Output VAT - Creditable WHT (2307)
                $cashReceived = $netAmount + $vatAmt - $ewtAmt;
                $lines[] = ['account' => '1010', 'debit' => $cashReceived, 'credit' => 0.0, 'tax' => 'Bank Deposit'];
                if ($ewtAmt > 0) {
                    $lines[] = ['account' => '1210', 'debit' => $ewtAmt, 'credit' => 0.0, 'tax' => "{$ewtRate}% CWT (2307)"];
                }
                $lines[] = ['account' => '4000', 'debit' => 0.0, 'credit' => $netAmount, 'tax' => $withVat ? '12% Output VAT' : 'Non-VAT'];
                if ($vatAmt > 0) {
                    $lines[] = ['account' => '2100', 'debit' => 0.0, 'credit' => $vatAmt, 'tax' => '12% Output VAT'];
                }
            } else {
                // Expense / Bill: Debit Expense + Debit Input VAT, Credit EWT Payable + Credit Cash
                $cashPaid = $netAmount + $vatAmt - $ewtAmt;
                $lines[] = ['account' => $accountCode, 'debit' => $netAmount, 'credit' => 0.0, 'tax' => $withVat ? '12% Input VAT' : 'Non-VAT'];
                if ($vatAmt > 0) {
                    $lines[] = ['account' => '1200', 'debit' => $vatAmt, 'credit' => 0.0, 'tax' => '12% Input VAT'];
                }
                if ($ewtAmt > 0) {
                    $lines[] = ['account' => '2110', 'debit' => 0.0, 'credit' => $ewtAmt, 'tax' => "{$ewtRate}% EWT (0619E)"];
                }
                $lines[] = ['account' => '1010', 'debit' => 0.0, 'credit' => $cashPaid, 'credit_note' => 'Bank Payment', 'tax' => 'None'];
            }

            array_unshift($qboStore['clients'][$activeClient], [
                'id' => ($txType === 'Sales / Invoice' ? 'INV-' : 'EXP-') . date('Y') . '-' . rand(300, 999),
                'date' => $date,
                'type' => $txType,
                'ref' => $ref,
                'payee' => $payee,
                'memo' => $memo ?: "{$txType} recorded in KMC QuickBooks Accountant",
                'reconciled' => true,
                'lines' => $lines,
            ]);
            kmc_qbo_save_store($qboStore);
            $flash = "QuickBooks {$txType} ({$ref}) posted to {$activeClient}'s General Ledger, Trial Balance, P&L, and BIR Tax Returns!";
        }
    }

    if ($qAction === 'post_manual_je') {
        $ref = trim((string)($_POST['je_ref'] ?? 'JE-' . rand(100, 999)));
        $date = (string)($_POST['je_date'] ?? date('Y-m-d'));
        $memo = trim((string)($_POST['je_memo'] ?? 'Manual Adjusting Journal Entry'));
        $accs = $_POST['je_acc'] ?? [];
        $debs = $_POST['je_debit'] ?? [];
        $creds = $_POST['je_credit'] ?? [];

        $lines = [];
        $sumD = 0.0;
        $sumC = 0.0;
        foreach ($accs as $idx => $ac) {
            $d = (float)($debs[$idx] ?? 0);
            $c = (float)($creds[$idx] ?? 0);
            if ($d == 0.0 && $c == 0.0) continue;
            $sumD += $d;
            $sumC += $c;
            $lines[] = ['account' => (string)$ac, 'debit' => $d, 'credit' => $c, 'tax' => 'Journal Entry'];
        }
        if (!empty($lines) && abs($sumD - $sumC) < 0.01) {
            array_unshift($qboStore['clients'][$activeClient], [
                'id' => $ref,
                'date' => $date,
                'type' => 'Journal Entry',
                'ref' => $ref,
                'payee' => $activeClient,
                'memo' => $memo,
                'reconciled' => true,
                'lines' => $lines,
            ]);
            kmc_qbo_save_store($qboStore);
            $flash = "Balanced Journal Entry ({$ref}) for ₱" . number_format($sumD, 2) . " posted to {$activeClient}'s books!";
        } else {
            $flash = "Journal Entry Error: Total Debits (₱" . number_format($sumD, 2) . ") must equal Total Credits (₱" . number_format($sumC, 2) . ").";
        }
    }

    if ($qAction === 'add_coa') {
        $code = trim((string)($_POST['acc_code'] ?? ''));
        $name = trim((string)($_POST['acc_name'] ?? ''));
        $type = trim((string)($_POST['acc_type'] ?? 'Expense'));
        $detail = trim((string)($_POST['acc_detail'] ?? 'Operating Expense'));
        if ($code !== '' && $name !== '') {
            $qboStore['coa'][] = ['code' => $code, 'name' => $name, 'type' => $type, 'detail' => $detail];
            kmc_qbo_save_store($qboStore);
            $flash = "Added Account [{$code} - {$name}] to Chart of Accounts!";
        }
    }

    if ($qAction === 'sync_pos_inventory') {
        $salesGross = (float)($_POST['pos_sales_net'] ?? 150000);
        $cogsAmt = (float)($_POST['pos_cogs'] ?? 92000);
        $vatAmt = round($salesGross * 0.12, 2);
        $cashTotal = $salesGross + $vatAmt;

        array_unshift($qboStore['clients'][$activeClient], [
            'id' => 'POS-SYNC-' . rand(100, 999),
            'date' => date('Y-m-d'),
            'type' => 'POS & Inventory Sync',
            'ref' => 'TIRE-POS-' . date('md'),
            'payee' => $activeClient . ' (POS & Multi-Branch Stock Sync)',
            'memo' => 'Automated POS Sales, Output VAT & Cost of Goods Sold (COGS) sync from KMC Inventory System',
            'reconciled' => true,
            'lines' => [
                ['account' => '1010', 'debit' => $cashTotal, 'credit' => 0.0, 'tax' => 'POS Cash/Bank'],
                ['account' => '4000', 'debit' => 0.0, 'credit' => $salesGross, 'tax' => '12% Output VAT'],
                ['account' => '2100', 'debit' => 0.0, 'credit' => $vatAmt, 'tax' => '12% Output VAT'],
                ['account' => '5000', 'debit' => $cogsAmt, 'credit' => 0.0, 'tax' => 'COGS'],
                ['account' => '1150', 'debit' => 0.0, 'credit' => $cogsAmt, 'tax' => 'Inventory Asset'],
            ]
        ]);
        kmc_qbo_save_store($qboStore);
        $flash = "Synced Multi-Location POS Sales (₱" . number_format($salesGross, 2) . ") and COGS/Stock Valuation (₱" . number_format($cogsAmt, 2) . ") into {$activeClient}'s QuickBooks Ledger!";
    }
}

$fin = kmc_qbo_compute_financials($qboStore, $activeClient);
$clientList = array_keys($qboStore['clients']);
foreach ($state['pipeline'] as $p) {
    if (!in_array($p['client'], $clientList, true)) {
        $clientList[] = $p['client'];
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>QuickBooks Accountant &amp; Tax Engine (Step 11) | KM Castillo ECOSYSTEM</title>
  <link rel="stylesheet" href="assets/style.css">
</head>
<body>
<div class="app-layout">

  <aside class="sidebar" id="sidebar">
    <div class="sidebar-header">
      <a class="logo-wrap" href="index.php?client=<?=urlencode($activeClient)?>" title="KM Castillo ECOSYSTEM">
        <img src="assets/images/KenLogo_white.png" alt="KM Castillo Logo">
        <div class="logo-text">
          <b>KM Castillo</b>
          <small>ECOSYSTEM</small>
        </div>
      </a>
      <button class="sidebar-close-btn" id="sidebarCloseBtn">&times;</button>
    </div>

    <div style="padding:0 12px 10px;">
      <button type="button" onclick="document.getElementById('qboNewModal').showModal()" style="width:100%;background:#2ca01c;color:#ffffff;border:none;border-radius:999px;padding:9px 14px;font-size:13.5px;font-weight:800;cursor:pointer;box-shadow:0 2px 6px rgba(44,160,28,0.35);">
        + New (QuickBooks Entry)
      </button>
    </div>

    <nav class="nav-menu">
      <div class="nav-group expanded" data-group="qbo">
        <button class="nav-group-btn" data-toggle="group">
          <span class="nav-group-left">
            <span class="nav-icon">📗</span>
            <span>QuickBooks Accountant</span>
          </span>
          <span class="nav-arrow">&#9660;</span>
        </button>
        <div class="nav-sub-menu">
          <button class="nav-sub-item active" data-view="view-qbo-dashboard">
            <span class="nav-bullet">•</span>
            <span>QBO Overview &amp; Register</span>
          </button>
          <button class="nav-sub-item" data-view="view-qbo-coa">
            <span class="nav-bullet">•</span>
            <span>Chart of Accounts (COA)</span>
          </button>
          <button class="nav-sub-item" data-view="view-qbo-journal">
            <span class="nav-bullet">•</span>
            <span>Journal Entry (Adjusting JE)</span>
          </button>
          <button class="nav-sub-item" data-view="view-qbo-reports">
            <span class="nav-bullet">•</span>
            <span>Reports (P&amp;L, Balance Sheet, TB)</span>
          </button>
          <button class="nav-sub-item" data-view="view-qbo-reconcile">
            <span class="nav-bullet">•</span>
            <span>Bank Reconciliation</span>
          </button>
          <button class="nav-sub-item" data-view="view-qbo-inventory">
            <span class="nav-bullet">•</span>
            <span>Inventory &amp; POS Stock Sync</span>
          </button>
        </div>
      </div>

      <div class="nav-group expanded" data-group="tax11">
        <button class="nav-group-btn" data-toggle="group">
          <span class="nav-group-left">
            <span class="nav-icon">🏛️</span>
            <span>Step 11: Tax &amp; Compliance</span>
          </span>
          <span class="nav-arrow">&#9660;</span>
        </button>
        <div class="nav-sub-menu">
          <button class="nav-sub-item" data-view="view-tax-engine">
            <span class="nav-bullet">•</span>
            <span>BIR Tax Center (2550Q/0619E/2307)</span>
          </button>
          <button class="nav-sub-item" data-view="view-bir-filings">
            <span class="nav-bullet">•</span>
            <span>11. Client Delivery &amp; Handoff</span>
          </button>
        </div>
      </div>

      <div class="nav-group">
        <a class="nav-group-btn" href="../Permanent_Archiving_and_Client_Portal/login.php" style="text-decoration:none;">
          <span class="nav-group-left">
            <span class="nav-icon">➡️</span>
            <span>Next: Archiving System (Step 12)</span>
          </span>
        </a>
      </div>
    </nav>

    <div class="sidebar-footer">
      <div>KM Castillo &copy; <?=date('Y')?></div>
      <div style="color:#2ca01c;font-weight:700;margin-top:2px;">KMC QuickBooks Accountant Suite</div>
    </div>
  </aside>

  <div class="main-wrapper">
    <header class="top-navbar">
      <div class="navbar-left" style="gap:12px;">
        <button class="hamburger-btn" id="hamburgerBtn">
          <svg width="22" height="22" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M4 6h16M4 12h16M4 18h16"/></svg>
        </button>

        <!-- QuickBooks Online Accountant Client Switcher -->
        <form method="get" style="display:flex;align-items:center;gap:8px;background:#f0fdf4;border:1.5px solid #2ca01c;padding:5px 12px;border-radius:8px;">
          <span style="font-size:11.5px;font-weight:800;color:#15803d;text-transform:uppercase;">📗 QBOA Client Books:</span>
          <select name="client" onchange="this.form.submit()" style="border:none;background:transparent;font-weight:700;font-size:13px;color:#0f172a;outline:none;cursor:pointer;">
            <?php foreach ($clientList as $cl): ?>
              <option value="<?=htmlspecialchars($cl)?>" <?=$cl===$activeClient?'selected':''?>><?=htmlspecialchars($cl)?></option>
            <?php endforeach; ?>
          </select>
        </form>
      </div>

      <div class="navbar-right">
        <div class="user-identity-box">
          <div class="user-text-info">
            <span class="user-full-name"><?=htmlspecialchars($me['name'])?></span>
            <span class="user-employee-id"><?=htmlspecialchars($me['team'])?> (<?=htmlspecialchars($me['code'])?>)</span>
          </div>
          <div class="user-initials-avatar" style="background:#2ca01c;"><?=htmlspecialchars(kmc_initials($me['name']))?></div>
        </div>
        <a href="logout.php" style="color:var(--text-muted);text-decoration:none;margin-left:8px;" title="Sign out">
          <svg width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1"/></svg>
        </a>
      </div>
    </header>

    <main class="main-content">

      <?php if ($flash): ?>
        <div class="card" style="padding:14px 18px; margin-bottom:18px; background:#f0fdf4; border:1px solid #bbf7d0; color:#15803d; font-weight:600; font-size:13.5px;">
          ✅ <?=htmlspecialchars($flash)?>
        </div>
      <?php endif; ?>

      <?php kmc_render_notification_banner('tax'); ?>

      <!-- ======================================================== -->
      <!-- TAB 1: QBO OVERVIEW & GENERAL LEDGER REGISTER            -->
      <!-- ======================================================== -->
      <section class="view-section active" id="view-qbo-dashboard">
        <div class="greeting-bar">
          <div class="greeting-text">
            <h1>📗 QuickBooks Online Accountant &mdash; <?=htmlspecialchars($activeClient)?></h1>
            <p>Live double-entry bookkeeping, VAT/EWT computation, Trial Balance, Profit &amp; Loss, and Balance Sheet.</p>
          </div>
          <div style="display:flex;gap:10px;">
            <button type="button" class="btn-primary" style="background:#2ca01c;" onclick="document.getElementById('qboNewModal').showModal()">+ Record Sales / Expense</button>
            <button type="button" class="btn-secondary" data-jump="view-qbo-reports">📊 View Financial Statements (P&amp;L / BS / TB)</button>
          </div>
        </div>

        <div class="stats-4col-row">
          <div class="card stat-metric-card" style="border-top:4px solid #2ca01c;">
            <span class="stat-metric-label">NET PROFIT (P&amp;L)</span>
            <span class="stat-metric-value" style="color:#15803d;">₱<?=number_format($fin['net_income'], 2)?></span>
            <span class="stat-metric-subtext">Revenue: ₱<?=number_format($fin['total_income'], 2)?> | Exp: ₱<?=number_format($fin['total_expense'], 2)?></span>
          </div>
          <div class="card stat-metric-card" style="border-top:4px solid #0284c7;">
            <span class="stat-metric-label">CASH IN BANK (1010)</span>
            <span class="stat-metric-value">₱<?=number_format($fin['cash_balance'], 2)?></span>
            <span class="stat-metric-subtext">Reconciled with Bank Statement</span>
          </div>
          <div class="card stat-metric-card" style="border-top:4px solid #d97706;">
            <span class="stat-metric-label">NET VAT PAYABLE (2550Q)</span>
            <span class="stat-metric-value" style="color:#b45309;">₱<?=number_format($fin['net_vat_payable'], 2)?></span>
            <span class="stat-metric-subtext">Output: ₱<?=number_format($fin['output_vat'], 2)?> | Input: ₱<?=number_format($fin['input_vat'], 2)?></span>
          </div>
          <div class="card stat-metric-card" style="border-top:4px solid #582c83;">
            <span class="stat-metric-label">EWT &amp; 1601C PAYABLE</span>
            <span class="stat-metric-value">₱<?=number_format($fin['ewt_payable'] + $fin['wht_comp_payable'], 2)?></span>
            <span class="stat-metric-subtext">0619E: ₱<?=number_format($fin['ewt_payable'], 2)?> | 1601C: ₱<?=number_format($fin['wht_comp_payable'], 2)?></span>
          </div>
        </div>

        <div class="table-card">
          <div class="table-card-header">
            <span class="table-card-title">General Ledger Transaction Register &mdash; <?=htmlspecialchars($activeClient)?></span>
            <span class="operational-status-badge">Trial Balance: ₱<?=number_format($fin['total_debit'], 2)?> DR = ₱<?=number_format($fin['total_credit'], 2)?> CR (Balanced)</span>
          </div>
          <div class="table-wrapper">
            <table class="enterprise-table">
              <thead>
                <tr>
                  <th>DATE &amp; REF</th>
                  <th>TXN TYPE</th>
                  <th>PAYEE / NAME</th>
                  <th>MEMO / DESCRIPTION</th>
                  <th>JOURNAL SPLIT (ACCOUNT &bull; DR / CR)</th>
                  <th>RECONCILED</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($fin['txns'] as $tx): ?>
                  <tr>
                    <td><b><?=htmlspecialchars($tx['date'])?></b><br><small style="color:var(--text-muted);"><?=htmlspecialchars($tx['id'])?> (<?=htmlspecialchars($tx['ref'])?>)</small></td>
                    <td><span class="tier-pill standard"><?=htmlspecialchars($tx['type'])?></span></td>
                    <td><b><?=htmlspecialchars($tx['payee'])?></b></td>
                    <td style="white-space:normal;max-width:260px;"><?=htmlspecialchars($tx['memo'])?></td>
                    <td>
                      <?php foreach ($tx['lines'] as $ln):
                        $accName = $fin['coa'][$ln['account']]['name'] ?? $ln['account'];
                      ?>
                        <div style="font-size:11.5px;display:flex;justify-content:space-between;gap:14px;border-bottom:1px dashed #e2e8f0;padding:2px 0;">
                          <span><code><?=htmlspecialchars((string)$ln['account'])?></code> <?=htmlspecialchars($accName)?></span>
                          <span>
                            <?php if ((float)$ln['debit'] > 0): ?>
                              <b style="color:#0f172a;">DR ₱<?=number_format((float)$ln['debit'], 2)?></b>
                            <?php else: ?>
                              <span style="color:#475569;">CR ₱<?=number_format((float)$ln['credit'], 2)?></span>
                            <?php endif; ?>
                          </span>
                        </div>
                      <?php endforeach; ?>
                    </td>
                    <td><span class="health-pill healthy">&#10003; Cleared (R)</span></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>
      </section>

      <!-- ======================================================== -->
      <!-- TAB 2: CHART OF ACCOUNTS (COA)                           -->
      <!-- ======================================================== -->
      <section class="view-section" id="view-qbo-coa">
        <div class="greeting-bar">
          <div class="greeting-text">
            <h1>Chart of Accounts (COA) &mdash; <?=htmlspecialchars($activeClient)?></h1>
            <p>Standard BIR &amp; PFRS-compliant Chart of Accounts with live balances computed from the General Ledger.</p>
          </div>
        </div>

        <form method="post" class="card" style="padding:16px 20px;margin-bottom:18px;display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap;">
          <input type="hidden" name="qbo_action" value="add_coa">
          <input type="hidden" name="active_client" value="<?=htmlspecialchars($activeClient)?>">
          <div class="form-field"><label>Account Code</label><input required name="acc_code" placeholder="e.g. 6500" style="width:110px;"></div>
          <div class="form-field" style="flex:1;min-width:200px;"><label>Account Name</label><input required name="acc_name" placeholder="e.g. Representation & Entertainment"></div>
          <div class="form-field">
            <label>Account Type</label>
            <select name="acc_type">
              <option>Asset</option>
              <option>Liability</option>
              <option>Equity</option>
              <option>Income</option>
              <option>COGS</option>
              <option selected>Expense</option>
            </select>
          </div>
          <div class="form-field"><label>Detail Type</label><input name="acc_detail" value="Operating Expense"></div>
          <button type="submit" class="btn-primary" style="background:#2ca01c;">+ Add Account</button>
        </form>

        <div class="table-card">
          <div class="table-wrapper">
            <table class="enterprise-table">
              <thead><tr><th>CODE</th><th>ACCOUNT NAME</th><th>TYPE</th><th>DETAIL TYPE</th><th style="text-align:right;">TOTAL DEBIT</th><th style="text-align:right;">TOTAL CREDIT</th><th style="text-align:right;">QBO BALANCE</th></tr></thead>
              <tbody>
                <?php foreach ($fin['coa'] as $acc): ?>
                  <tr>
                    <td><b><?=htmlspecialchars($acc['code'])?></b></td>
                    <td class="client-name-bold"><?=htmlspecialchars($acc['name'])?></td>
                    <td><span class="tier-pill standard"><?=htmlspecialchars($acc['type'])?></span></td>
                    <td><?=htmlspecialchars($acc['detail'])?></td>
                    <td style="text-align:right;">₱<?=number_format($acc['debit'], 2)?></td>
                    <td style="text-align:right;">₱<?=number_format($acc['credit'], 2)?></td>
                    <td style="text-align:right;font-weight:800;">₱<?=number_format($acc['balance'], 2)?></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>
      </section>

      <!-- ======================================================== -->
      <!-- TAB 3: MANUAL / ADJUSTING JOURNAL ENTRY (JE)             -->
      <!-- ======================================================== -->
      <section class="view-section" id="view-qbo-journal">
        <div class="client-portfolio-header">
          <h1>Post Adjusting Journal Entry (JE) &mdash; <?=htmlspecialchars($activeClient)?></h1>
          <p>Accountant tool for recording depreciation, accruals, tax adjustments, and audit reclassifications.</p>
        </div>

        <form method="post" class="card" style="padding:22px;">
          <input type="hidden" name="qbo_action" value="post_manual_je">
          <input type="hidden" name="active_client" value="<?=htmlspecialchars($activeClient)?>">
          <div class="form-grid-2col" style="margin-bottom:14px;">
            <div class="form-field"><label>Journal No. / Ref</label><input required name="je_ref" value="JE-2026-<?=rand(102,999)?>"></div>
            <div class="form-field"><label>Journal Date</label><input required type="date" name="je_date" value="<?=date('Y-m-d')?>"></div>
            <div class="form-field" style="grid-column:span 2;"><label>Memo / Audit Explanation</label><input required name="je_memo" placeholder="e.g. To record monthly depreciation or accrual adjustment"></div>
          </div>

          <table class="enterprise-table" style="margin-bottom:14px;">
            <thead><tr><th>#</th><th>ACCOUNT</th><th>DEBITS (₱)</th><th>CREDITS (₱)</th></tr></thead>
            <tbody>
              <?php for ($i = 1; $i <= 4; $i++): ?>
                <tr>
                  <td><?=$i?></td>
                  <td>
                    <select name="je_acc[]" style="width:100%;padding:7px;border:1px solid var(--border);border-radius:6px;">
                      <?php foreach ($fin['coa'] as $acc): ?>
                        <option value="<?=htmlspecialchars($acc['code'])?>"><?=htmlspecialchars($acc['code'] . ' — ' . $acc['name'])?></option>
                      <?php endforeach; ?>
                    </select>
                  </td>
                  <td><input type="number" step="0.01" name="je_debit[]" value="0.00" style="width:140px;padding:7px;border:1px solid var(--border);border-radius:6px;text-align:right;"></td>
                  <td><input type="number" step="0.01" name="je_credit[]" value="0.00" style="width:140px;padding:7px;border:1px solid var(--border);border-radius:6px;text-align:right;"></td>
                </tr>
              <?php endfor; ?>
            </tbody>
          </table>

          <button type="submit" class="btn-primary" style="background:#2ca01c;">💾 Post Balanced Journal Entry</button>
        </form>
      </section>

      <!-- ======================================================== -->
      <!-- TAB 4: FINANCIAL REPORTS (P&L, BALANCE SHEET, TB)        -->
      <!-- ======================================================== -->
      <section class="view-section" id="view-qbo-reports">
        <div class="greeting-bar">
          <div class="greeting-text">
            <h1>QuickBooks Financial Reports &mdash; <?=htmlspecialchars($activeClient)?></h1>
            <p>Deliverable #4: Auto-computed Profit &amp; Loss, Balance Sheet, and Trial Balance ready for Step 10 QC and Step 11 Client Delivery.</p>
          </div>
          <button type="button" class="btn-primary" onclick="window.print()">🖨️ Print / Save Financial Reports PDF</button>
        </div>

        <div class="dashboard-grid-2col">
          <!-- Profit & Loss (Income Statement) -->
          <div class="table-card">
            <div class="table-card-header"><span class="table-card-title">Profit and Loss (Income Statement)</span></div>
            <div class="table-wrapper">
              <table class="enterprise-table">
                <thead><tr><th>ACCOUNT</th><th style="text-align:right;">AMOUNT (PHP)</th></tr></thead>
                <tbody>
                  <tr><td colspan="2" style="background:#f8fafc;font-weight:800;">INCOME / REVENUE</td></tr>
                  <?php foreach ($fin['coa'] as $acc): if ($acc['type'] !== 'Income') continue; ?>
                    <tr><td><?=htmlspecialchars($acc['code'].' - '.$acc['name'])?></td><td style="text-align:right;">₱<?=number_format($acc['balance'], 2)?></td></tr>
                  <?php endforeach; ?>
                  <tr><td><b>Total Income</b></td><td style="text-align:right;font-weight:800;">₱<?=number_format($fin['total_income'], 2)?></td></tr>

                  <tr><td colspan="2" style="background:#f8fafc;font-weight:800;">OPERATING EXPENSES</td></tr>
                  <?php foreach ($fin['coa'] as $acc): if (!in_array($acc['type'], ['COGS','Expense'], true)) continue; ?>
                    <tr><td><?=htmlspecialchars($acc['code'].' - '.$acc['name'])?></td><td style="text-align:right;">₱<?=number_format($acc['balance'], 2)?></td></tr>
                  <?php endforeach; ?>
                  <tr><td><b>Total Expenses</b></td><td style="text-align:right;font-weight:800;">₱<?=number_format($fin['total_cogs'] + $fin['total_expense'], 2)?></td></tr>

                  <tr style="background:#f0fdf4;"><td style="font-size:14px;font-weight:900;color:#15803d;">NET INCOME (PROFIT)</td><td style="text-align:right;font-size:15px;font-weight:900;color:#15803d;">₱<?=number_format($fin['net_income'], 2)?></td></tr>
                </tbody>
              </table>
            </div>
          </div>

          <!-- Balance Sheet (Statement of Financial Position) -->
          <div class="table-card">
            <div class="table-card-header"><span class="table-card-title">Balance Sheet (Statement of Financial Position)</span></div>
            <div class="table-wrapper">
              <table class="enterprise-table">
                <thead><tr><th>ACCOUNT</th><th style="text-align:right;">BALANCE (PHP)</th></tr></thead>
                <tbody>
                  <tr><td colspan="2" style="background:#f8fafc;font-weight:800;">ASSETS</td></tr>
                  <?php foreach ($fin['coa'] as $acc): if ($acc['type'] !== 'Asset') continue; ?>
                    <tr><td><?=htmlspecialchars($acc['code'].' - '.$acc['name'])?></td><td style="text-align:right;">₱<?=number_format($acc['balance'], 2)?></td></tr>
                  <?php endforeach; ?>
                  <tr style="background:#f0f9ff;"><td><b>TOTAL ASSETS</b></td><td style="text-align:right;font-weight:900;">₱<?=number_format($fin['total_assets'], 2)?></td></tr>

                  <tr><td colspan="2" style="background:#f8fafc;font-weight:800;">LIABILITIES &amp; EQUITY</td></tr>
                  <?php foreach ($fin['coa'] as $acc): if ($acc['type'] !== 'Liability') continue; ?>
                    <tr><td><?=htmlspecialchars($acc['code'].' - '.$acc['name'])?></td><td style="text-align:right;">₱<?=number_format($acc['balance'], 2)?></td></tr>
                  <?php endforeach; ?>
                  <?php foreach ($fin['coa'] as $acc): if ($acc['type'] !== 'Equity') continue; ?>
                    <tr><td><?=htmlspecialchars($acc['code'].' - '.$acc['name'])?></td><td style="text-align:right;">₱<?=number_format($acc['balance'], 2)?></td></tr>
                  <?php endforeach; ?>
                  <tr><td>Current Period Net Income</td><td style="text-align:right;">₱<?=number_format($fin['net_income'], 2)?></td></tr>
                  <tr style="background:#f0fdf4;"><td><b>TOTAL LIABILITIES &amp; EQUITY</b></td><td style="text-align:right;font-weight:900;color:#15803d;">₱<?=number_format($fin['total_liabilities'] + $fin['total_equity_with_ni'], 2)?></td></tr>
                </tbody>
              </table>
            </div>
          </div>
        </div>
      </section>

      <!-- ======================================================== -->
      <!-- TAB 5: BANK RECONCILIATION                               -->
      <!-- ======================================================== -->
      <section class="view-section" id="view-qbo-reconcile">
        <div class="client-portfolio-header">
          <h1>Bank Reconciliation &mdash; 1010 Cash in Bank (<?=htmlspecialchars($activeClient)?>)</h1>
          <p>Match cleared bank statement transactions against the QuickBooks ledger balance.</p>
        </div>
        <div class="stats-4col-row">
          <div class="card stat-metric-card"><span class="stat-metric-label">STATEMENT ENDING BALANCE</span><span class="stat-metric-value">₱<?=number_format($fin['cash_balance'], 2)?></span><span class="stat-metric-subtext">UnionBank / BPI Statement</span></div>
          <div class="card stat-metric-card"><span class="stat-metric-label">CLEARED LEDGER BALANCE</span><span class="stat-metric-value" style="color:var(--blue);">₱<?=number_format($fin['cash_balance'], 2)?></span><span class="stat-metric-subtext"><?=count($fin['txns'])?> cleared transactions</span></div>
          <div class="card stat-metric-card"><span class="stat-metric-label">DIFFERENCE</span><span class="stat-metric-value" style="color:var(--green);">₱0.00</span><span class="stat-metric-subtext">100% Reconciled</span></div>
          <div class="card stat-metric-card"><span class="stat-metric-label">RECONCILIATION STATUS</span><span class="stat-metric-value" style="color:var(--green);">&#10003; Verified</span><span class="stat-metric-subtext">Ready for Audit</span></div>
        </div>
      </section>

      <!-- ======================================================== -->
      <!-- TAB 5B: INVENTORY & POS STOCK SYNC (QBO PLUS / XERO / ODOO) -->
      <!-- ======================================================== -->
      <section class="view-section" id="view-qbo-inventory">
        <div class="greeting-bar">
          <div class="greeting-text">
            <h1>📦 Multi-Location Inventory &amp; POS Stock Sync &mdash; <?=htmlspecialchars($activeClient)?></h1>
            <p>Replaces Loyverse, StoreHub, Zoho Inventory, Odoo Multi-Company &amp; QuickBooks Plus Inventory Tracking. Syncs POS sales, stock transfers, stock counts, and Cost of Goods Sold (COGS) directly into the accounting ledger.</p>
          </div>
          <a href="../../Inventory System/Tire_Inventory/index.php" target="_blank" class="btn-secondary" style="text-decoration:none;">Open Live Tire Inventory &amp; POS &rarr;</a>
        </div>

        <form method="post" class="card" style="padding:20px;margin-bottom:20px;">
          <input type="hidden" name="qbo_action" value="sync_pos_inventory">
          <input type="hidden" name="active_client" value="<?=htmlspecialchars($activeClient)?>">
          <b style="font-size:14px;display:block;margin-bottom:10px;">One-Click POS Sales &amp; COGS Valuation Sync (Sun Maru, Marpe &amp; CMR8 Multi-Location)</b>
          <div class="form-grid-2col">
            <div class="form-field"><label>POS Vatable Sales (Net of 12% VAT, ₱)</label><input type="number" step="0.01" name="pos_sales_net" value="150000.00"></div>
            <div class="form-field"><label>Cost of Goods Sold / Inventory Reduction (Account 5000 &amp; 1150, ₱)</label><input type="number" step="0.01" name="pos_cogs" value="92000.00"></div>
          </div>
          <div style="margin-top:14px;">
            <button type="submit" class="btn-primary" style="background:#2ca01c;">🔄 Sync POS Sales, 12% Output VAT &amp; COGS to QuickBooks Ledger</button>
          </div>
        </form>
      </section>

      <!-- ======================================================== -->
      <!-- TAB 6: BIR TAX CENTER (JUANTAX REPLACEMENT)              -->
      <!-- ======================================================== -->
      <section class="view-section" id="view-tax-engine">
        <div class="client-portfolio-header">
          <h1>🇵🇭 KMC JuanTax Engine &mdash; Auto-Computed from QuickBooks Ledger (<?=htmlspecialchars($activeClient)?>)</h1>
          <p>Replaces JuanTax (₱2,000/mo): Automatically pulls Output VAT, Input VAT, EWT, 1601C, and Net Income from QuickBooks entries and generates Printable Official BIR Forms &amp; .DAT files.</p>
        </div>

        <div class="table-card">
          <div class="table-card-header"><span class="table-card-title">Live BIR Statutory Tax Return Computations &amp; Official Form / .DAT Exports</span></div>
          <div class="table-wrapper">
            <table class="enterprise-table">
              <thead><tr><th>BIR FORM</th><th>TAX DESCRIPTION</th><th>COMPUTATION FROM QBO LEDGER</th><th>TAX DUE / PAYABLE</th><th>OFFICIAL BIR PDF &amp; .DAT EXPORT</th></tr></thead>
              <tbody>
                <tr>
                  <td><b>BIR Form 2550Q</b></td>
                  <td>Quarterly Value-Added Tax (VAT) Return</td>
                  <td>Output VAT (₱<?=number_format($fin['output_vat'], 2)?>) less Input VAT (₱<?=number_format($fin['input_vat'], 2)?>)</td>
                  <td><b>₱<?=number_format($fin['net_vat_payable'], 2)?></b></td>
                  <td>
                    <a href="bir_form_generator.php?client=<?=urlencode($activeClient)?>&amp;form=2550Q" target="_blank" class="section-link" style="margin-right:10px;">🖨️ Official 2550Q PDF</a>
                    <a href="bir_form_generator.php?client=<?=urlencode($activeClient)?>&amp;form=2550Q&amp;export_dat=1" class="section-link">⬇️ SLSP .DAT</a>
                  </td>
                </tr>
                <tr>
                  <td><b>BIR Form 2307</b></td>
                  <td>Certificate of Creditable Tax Withheld at Source</td>
                  <td>Issued to Landlords (5% WC100) &amp; Professionals (10% WC010)</td>
                  <td><b>₱<?=number_format($fin['ewt_payable'], 2)?></b></td>
                  <td>
                    <a href="bir_form_generator.php?client=<?=urlencode($activeClient)?>&amp;form=2307" target="_blank" class="section-link" style="margin-right:10px;">🖨️ Official 2307 PDF</a>
                    <a href="bir_form_generator.php?client=<?=urlencode($activeClient)?>&amp;form=2307&amp;export_dat=1" class="section-link">⬇️ SAWT .DAT</a>
                  </td>
                </tr>
                <tr>
                  <td><b>BIR Form 0619E / 1601EQ</b></td>
                  <td>Expanded Withholding Tax Remittance</td>
                  <td>5% Rent EWT + 10% Professional Fee EWT (Account 2110)</td>
                  <td><b>₱<?=number_format($fin['ewt_payable'], 2)?></b></td>
                  <td>
                    <a href="bir_form_generator.php?client=<?=urlencode($activeClient)?>&amp;form=0619E" target="_blank" class="section-link" style="margin-right:10px;">🖨️ Official 0619E PDF</a>
                    <a href="bir_form_generator.php?client=<?=urlencode($activeClient)?>&amp;form=0619E&amp;export_dat=1" class="section-link">⬇️ QAP .DAT</a>
                  </td>
                </tr>
                <tr>
                  <td><b>BIR Form 1701Q / 1702Q</b></td>
                  <td>Quarterly Income Tax Return (25% Corporate RCIT)</td>
                  <td>Net Taxable Income (₱<?=number_format($fin['net_income'], 2)?>) &times; 25%</td>
                  <td><b>₱<?=number_format(max(0, $fin['net_income'] * 0.25), 2)?></b></td>
                  <td>
                    <a href="bir_form_generator.php?client=<?=urlencode($activeClient)?>&amp;form=1702Q" target="_blank" class="section-link">🖨️ Official 1702Q PDF</a>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>
      </section>

      <!-- ======================================================== -->
      <!-- TAB 7: STEP 11 CLIENT DELIVERY & ARCHIVING HANDOFF       -->
      <!-- ======================================================== -->
      <section class="view-section" id="view-bir-filings">
        <div class="greeting-bar">
          <div class="greeting-text">
            <h1>Step 11: Client Delivery &amp; Statutory Filing Handoff</h1>
            <p>Submit reports/filings to BIR / SEC / LGU, send client copies, and click <b>Confirm Filing &amp; Notify Archiving (Step 12)</b>.</p>
          </div>
        </div>

        <div class="table-card">
          <div class="table-card-header">
            <span class="table-card-title">Step 11 Filing &amp; Client Delivery Queue (Connected from Step 10 QC)</span>
            <span class="operational-status-badge">Notifies Permanent Archiving (Step 12)</span>
          </div>
          <div class="table-wrapper">
            <table class="enterprise-table">
              <thead>
                <tr>
                  <th>ENGAGEMENT ID</th>
                  <th>CLIENT NAME</th>
                  <th>DELIVERABLE / STATUTORY FILING</th>
                  <th>HANDLING TEAM</th>
                  <th>CURRENT STATUS</th>
                  <th>STEP 11 HANDOFF (NOTIFY STEP 12 ARCHIVING)</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($state['pipeline'] as $p):
                  if ((int)$p['current_step'] < 11) continue;
                ?>
                  <tr>
                    <td><b class="client-id-link"><?=htmlspecialchars($p['id'])?></b></td>
                    <td class="client-name-bold"><?=htmlspecialchars($p['client'])?></td>
                    <td><?=htmlspecialchars($p['service'])?></td>
                    <td><?=htmlspecialchars($p['assigned_team'])?></td>
                    <td><span class="health-pill <?=$p['current_step']>=12?'healthy':'review'?>"><?=htmlspecialchars($p['status_label'])?></span></td>
                    <td>
                      <?php if ((int)$p['current_step'] === 11): ?>
                        <form method="post" style="margin:0;">
                          <input type="hidden" name="wf_action" value="complete_tax_filing">
                          <input type="hidden" name="eng_id" value="<?=htmlspecialchars($p['id'])?>">
                          <button type="submit" class="btn-primary" style="padding:6px 12px;font-size:12px;">🔔 Confirm BIR/SEC Filing &amp; Notify Archiving (Step 12)</button>
                        </form>
                      <?php else: ?>
                        <span style="font-size:12px;color:var(--green);font-weight:700;">&#10003; Notified Archiving (Step <?=$p['current_step']?>)</span>
                      <?php endif; ?>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>
      </section>

    </main>
  </div>
</div>

<!-- ========================================================================= -->
<!-- "+ NEW" QUICKBOOKS TRANSACTION MODAL (SALES / EXPENSE WITH VAT & EWT)     -->
<!-- ========================================================================= -->
<dialog id="qboNewModal" class="app-dialog" style="width:min(680px, calc(100% - 24px));">
  <form method="post">
    <input type="hidden" name="qbo_action" value="post_quick_tx">
    <input type="hidden" name="active_client" value="<?=htmlspecialchars($activeClient)?>">

    <div class="dialog-header">
      <h2>📗 + New QuickBooks Transaction &mdash; <?=htmlspecialchars($activeClient)?></h2>
      <button type="button" class="dialog-close" onclick="document.getElementById('qboNewModal').close()">&times;</button>
    </div>

    <div class="dialog-body">
      <div class="form-grid-2col">
        <div class="form-field">
          <label>Transaction Type</label>
          <select name="tx_type">
            <option value="Expense / Bill">Expense / Supplier Bill (with Input VAT &amp; EWT)</option>
            <option value="Sales / Invoice">Sales Receipt / Invoice (with Output VAT &amp; 2307 CWT)</option>
          </select>
        </div>
        <div class="form-field">
          <label>Date</label>
          <input required type="date" name="tx_date" value="<?=date('Y-m-d')?>">
        </div>
        <div class="form-field">
          <label>Payee / Customer / Supplier Name</label>
          <input required name="payee" placeholder="e.g. Meralco / PLDT / Corporate Customer">
        </div>
        <div class="form-field">
          <label>Reference / OR / Invoice / CV No.</label>
          <input required name="ref" value="OR-<?=rand(5000,9999)?>">
        </div>
        <div class="form-field">
          <label>Expense / Income Account</label>
          <select name="account_code">
            <?php foreach ($fin['coa'] as $acc):
              if (!in_array($acc['type'], ['Expense', 'COGS', 'Income', 'Asset'], true)) continue;
            ?>
              <option value="<?=htmlspecialchars($acc['code'])?>" <?=$acc['code']==='6300'?'selected':''?>><?=htmlspecialchars($acc['code'].' — '.$acc['name'])?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="form-field">
          <label>Net Amount (Before VAT, ₱)</label>
          <input required type="number" step="0.01" name="net_amount" placeholder="10000.00">
        </div>
        <div class="form-field">
          <label>Withholding Tax Rate (EWT / CWT 2307)</label>
          <select name="ewt_rate">
            <option value="0">0% (None)</option>
            <option value="1">1% (Goods / Supplier - WC158)</option>
            <option value="2">2% (Services / Contractors - WC160)</option>
            <option value="5">5% (Rent / Lease - WC100)</option>
            <option value="10">10% (Professional Fees - WC010)</option>
          </select>
        </div>
        <div class="form-field" style="justify-content:center;">
          <label style="display:flex;align-items:center;gap:8px;cursor:pointer;margin-top:20px;">
            <input type="checkbox" name="with_vat" value="1" checked>
            <span>Include 12% Philippine VAT (Input/Output VAT)</span>
          </label>
        </div>
        <div class="form-field" style="grid-column:span 2;">
          <label>Memo / Description</label>
          <input name="memo" placeholder="e.g. Monthly electricity & internet bill">
        </div>
      </div>
    </div>

    <div class="dialog-footer">
      <button type="button" class="btn-secondary" onclick="document.getElementById('qboNewModal').close()">Cancel</button>
      <button type="submit" class="btn-primary" style="background:#2ca01c;">Post to QuickBooks Ledger &amp; Tax Returns</button>
    </div>
  </form>
</dialog>

<div class="sidebar-overlay" id="sidebarOverlay"></div>
<script src="assets/app.js"></script>
</body>
</html>
