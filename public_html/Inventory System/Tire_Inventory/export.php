<?php
require_once 'config.php';
require_login();

$pdo = db();
$u = current_user();
$isAdmin = is_admin();
$tireSettings = function_exists('get_tire_settings') ? get_tire_settings($pdo) : [];

// TIRE-G4: Enforce reports permission on all export endpoints
if (!$isAdmin && !user_can('reports')) {
    http_response_code(403);
    exit('Access Denied: Reports export permission is required.');
}

$allowedTypes = ['balances', 'movements', 'as_of_date', 'transfers', 'company_summary', 'audit', 'balances_pdf'];
$rawType = $_GET['type'] ?? 'balances';
$type = in_array($rawType, $allowedTypes, true) ? $rawType : 'balances';

// Determine scope filter
$filter = get_user_scope_filter();
$branchFilter = $filter['branch_id'];
$companyFilter = $filter['company_id'];

/* ==========================================================================
   EXPORT: DETAILED SKU BALANCES & AS-OF-DATE PDF REPORT
   ========================================================================== */
if ($type === 'balances_pdf') {
    $rDate = trim($_GET['date'] ?? $_GET['as_of_date'] ?? date('Y-m-d'));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $rDate)) {
        $rDate = date('Y-m-d');
    }
    $asOfDateTime = $rDate . ' 23:59:59';
    $rSearch = trim($_GET['q'] ?? '');
    $rBrand = trim($_GET['brand'] ?? '');
    $rSize = trim($_GET['tire_size'] ?? '');
    $rStatus = trim($_GET['status'] ?? '');
    $reqBranch = (int)($_GET['branch_id'] ?? 0);
    $reqCompany = (int)($_GET['company_id'] ?? 0);

    $sql = "
        SELECT bi.*, 
               b.name AS branch_name, b.code AS branch_code, b.id AS branch_id,
               c.id AS company_id, c.name AS company_name, c.logo AS company_logo,
               i.sku, i.brand, i.tire_size, i.model_pattern, i.unit, i.reorder_level
        FROM branch_inventory bi
        JOIN branches b ON b.id = bi.branch_id
        JOIN companies c ON c.id = b.company_id
        JOIN items i ON i.id = bi.item_id
        WHERE 1=1
    ";
    $params = [];
    if ($branchFilter) {
        $sql .= " AND b.id = ?";
        $params[] = $branchFilter;
    } elseif ($companyFilter) {
        $sql .= " AND b.company_id = ?";
        $params[] = $companyFilter;
    } elseif ($reqBranch > 0) {
        $sql .= " AND b.id = ?";
        $params[] = $reqBranch;
    } elseif ($reqCompany > 0) {
        $sql .= " AND b.company_id = ?";
        $params[] = $reqCompany;
    }

    if ($rSearch !== '') {
        $sql .= " AND (i.sku LIKE ? OR i.brand LIKE ? OR i.tire_size LIKE ? OR i.model_pattern LIKE ?)";
        $params[] = "%$rSearch%";
        $params[] = "%$rSearch%";
        $params[] = "%$rSearch%";
        $params[] = "%$rSearch%";
    }
    if ($rBrand !== '') {
        $sql .= " AND i.brand = ?";
        $params[] = $rBrand;
    }
    if ($rSize !== '') {
        $sql .= " AND i.tire_size = ?";
        $params[] = $rSize;
    }
    if ($rStatus === 'out') {
        $sql .= " AND bi.quantity = 0";
    } elseif ($rStatus === 'low') {
        $sql .= " AND bi.quantity > 0 AND bi.quantity <= bi.reorder_level";
    } elseif ($rStatus === 'in') {
        $sql .= " AND bi.quantity > bi.reorder_level";
    }

    $sql .= " ORDER BY c.name, b.name, i.brand, i.tire_size";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    // Prepare As-Of statement
    $afterStmt = $pdo->prepare("
        SELECT movement_type, quantity, balance_before, balance_after
        FROM movements
        WHERE branch_id = ? AND item_id = ? AND transaction_date > ?
        ORDER BY transaction_date DESC
    ");

    $companiesInReport = [];
    $totalCurrentPcs = 0;
    $totalAsOfPcs = 0;
    $totalBegPcs = 0;
    $outOfStockCount = 0;
    $lowStockCount = 0;
    $inStockCount = 0;

    foreach ($rows as &$r) {
        if (!empty($r['company_logo']) && strpos($r['company_logo'], 'marpe_') !== false) {
            $r['company_logo'] = 'assets/images/marpe.png';
        }
        $cId = (int)$r['company_id'];
        if (!isset($companiesInReport[$cId])) {
            $companiesInReport[$cId] = [
                'id'       => $cId,
                'name'     => $r['company_name'],
                'logo'     => $r['company_logo'],
                'branches' => []
            ];
        }
        $companiesInReport[$cId]['branches'][$r['branch_id']] = $r['branch_name'];

        $afterStmt->execute([$r['branch_id'], $r['item_id'], $asOfDateTime]);
        $postMoves = $afterStmt->fetchAll();
        $asOf = (int)$r['quantity'];
        foreach ($postMoves as $pm) {
            $mt = $pm['movement_type'];
            $q = (int)$pm['quantity'];
            if ($mt === 'IN' || $mt === 'TRANSFER_RECEIVE') {
                $asOf -= $q;
            } elseif ($mt === 'OUT' || $mt === 'TRANSFER_DISPATCH') {
                $asOf += $q;
            } elseif ($mt === 'ADJUSTMENT') {
                $asOf = (int)$pm['balance_before'];
            }
        }
        $r['as_of_quantity'] = max(0, $asOf);

        $totalCurrentPcs += (int)$r['quantity'];
        $totalAsOfPcs += $r['as_of_quantity'];
        $totalBegPcs += (int)$r['beginning_quantity'];

        if ((int)$r['quantity'] === 0) {
            $outOfStockCount++;
        } elseif ((int)$r['quantity'] <= (int)$r['reorder_level']) {
            $lowStockCount++;
        } else {
            $inStockCount++;
        }
    }
    unset($r);

    $isSingleCompany = (count($companiesInReport) === 1);
    $singleComp = $isSingleCompany ? reset($companiesInReport) : null;
    $docHash = strtoupper(substr(hash('sha256', $rDate . count($rows) . $totalCurrentPcs . $totalAsOfPcs . session_id()), 0, 12));
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <title>Detailed_SKU_Inventory_<?= h($isSingleCompany ? preg_replace('/[^a-zA-Z0-9_-]/', '_', $singleComp['name']) : 'Consolidated') ?>_<?= h($rDate) ?>.pdf</title>
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <style>
    * { box-sizing: border-box; -webkit-print-color-adjust: exact !important; print-color-adjust: exact !important; }
    body {
      margin: 0;
      padding: 0;
      font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
      color: #0F172A;
      background: #F1F5F9;
      font-size: 11px;
      line-height: 1.4;
    }

    /* Fixed Floating Toolbar (Screen only) */
    .no-print-toolbar {
      position: sticky;
      top: 0;
      left: 0;
      right: 0;
      background: #0F172A;
      color: #FFFFFF;
      padding: 10px 24px;
      display: flex;
      align-items: center;
      justify-content: space-between;
      box-shadow: 0 4px 15px rgba(0,0,0,0.25);
      z-index: 9999;
    }
    .toolbar-title {
      display: flex;
      align-items: center;
      gap: 10px;
      font-size: 13px;
      font-weight: 700;
    }
    .toolbar-actions {
      display: flex;
      align-items: center;
      gap: 10px;
    }
    .btn-action {
      background: #D4AF37;
      color: #0B132B;
      border: none;
      padding: 7px 16px;
      border-radius: 6px;
      font-size: 12px;
      font-weight: 700;
      cursor: pointer;
      display: inline-flex;
      align-items: center;
      gap: 6px;
      transition: all 0.15s ease;
      text-decoration: none;
    }
    .btn-action:hover {
      background: #F59E0B;
      transform: translateY(-1px);
    }
    .btn-close {
      background: rgba(255,255,255,0.15);
      color: #FFFFFF;
      border: 1px solid rgba(255,255,255,0.25);
      padding: 7px 14px;
      border-radius: 6px;
      font-size: 12px;
      font-weight: 600;
      cursor: pointer;
      text-decoration: none;
    }
    .btn-close:hover {
      background: rgba(255,255,255,0.25);
    }

    /* Printable Paper Sheet */
    .sheet-wrapper {
      max-width: 1320px;
      margin: 20px auto;
      background: #FFFFFF;
      padding: 28px 34px 34px;
      border-radius: 10px;
      box-shadow: 0 5px 25px rgba(0,0,0,0.08);
    }

    /* Header Styling */
    .report-header {
      border-bottom: 2px solid #0F172A;
      padding-bottom: 16px;
      margin-bottom: 16px;
    }
    
    /* Single Company Header Layout */
    .single-company-layout {
      display: grid;
      grid-template-columns: auto 1fr auto;
      align-items: center;
      gap: 20px;
    }
    .single-comp-logo {
      max-height: 64px;
      max-width: 160px;
      object-fit: contain;
      background: #FFFFFF;
      border: 1px solid #E2E8F0;
      border-radius: 8px;
      padding: 6px;
      box-shadow: 0 2px 6px rgba(0,0,0,0.04);
    }
    .comp-logo-fallback {
      width: 60px;
      height: 60px;
      background: #0F172A;
      color: #D4AF37;
      display: flex;
      align-items: center;
      justify-content: center;
      font-size: 20px;
      font-weight: 800;
      border-radius: 8px;
    }

    /* Multi-Company Header Layout */
    .multi-company-top {
      display: flex;
      justify-content: space-between;
      align-items: center;
      margin-bottom: 14px;
    }
    .firm-brand {
      display: flex;
      align-items: center;
      gap: 14px;
    }
    .firm-logo {
      height: 48px;
      width: auto;
      object-fit: contain;
    }

    .report-badge {
      display: inline-block;
      font-size: 9px;
      font-weight: 800;
      letter-spacing: 0.08em;
      text-transform: uppercase;
      padding: 3px 8px;
      border-radius: 4px;
      margin-bottom: 4px;
      background: #EFF6FF;
      color: #1D4ED8;
      border: 1px solid #BFDBFE;
    }
    .company-heading {
      margin: 0;
      font-size: 20px;
      font-weight: 800;
      color: #0F172A;
      letter-spacing: -0.01em;
    }
    .report-subheading {
      margin: 2px 0 0;
      font-size: 13px;
      font-weight: 600;
      color: #475569;
    }
    .report-meta {
      font-size: 10.5px;
      color: #64748B;
      margin-top: 5px;
    }

    .header-audit-stamp {
      text-align: right;
    }
    .stamp-seal {
      display: inline-flex;
      align-items: center;
      gap: 5px;
      background: #0F172A;
      color: #D4AF37;
      padding: 4px 10px;
      border-radius: 20px;
      font-size: 9.5px;
      font-weight: 800;
      letter-spacing: 0.04em;
    }
    .header-audit-stamp small {
      display: block;
      color: #64748B;
      font-size: 9.5px;
      margin-top: 4px;
      line-height: 1.3;
    }

    /* Multi-Company Logos Grid Showcase */
    .company-logos-showcase {
      background: #F8FAFC;
      border: 1px solid #E2E8F0;
      border-radius: 8px;
      padding: 10px 14px;
      margin-top: 12px;
    }
    .showcase-caption {
      font-size: 9.5px;
      font-weight: 800;
      color: #64748B;
      letter-spacing: 0.05em;
      margin-bottom: 8px;
      text-transform: uppercase;
    }
    .showcase-grid {
      display: flex;
      align-items: center;
      gap: 12px;
      flex-wrap: wrap;
    }
    .showcase-card {
      background: #FFFFFF;
      border: 1px solid #CBD5E1;
      border-radius: 6px;
      padding: 6px 10px;
      display: flex;
      align-items: center;
      gap: 8px;
      box-shadow: 0 1px 3px rgba(0,0,0,0.03);
    }
    .showcase-logo-box {
      width: 28px;
      height: 28px;
      display: flex;
      align-items: center;
      justify-content: center;
    }
    .showcase-img {
      max-width: 100%;
      max-height: 100%;
      object-fit: contain;
    }
    .showcase-fallback {
      font-weight: 800;
      font-size: 11px;
      color: #0F172A;
    }
    .showcase-name {
      font-size: 11px;
      font-weight: 700;
      color: #0F172A;
    }
    .showcase-stores {
      font-size: 9.5px;
      color: #64748B;
      display: block;
    }

    /* KPI Summary Cards */
    .kpi-row {
      display: grid;
      grid-template-columns: repeat(5, 1fr);
      gap: 10px;
      margin-bottom: 16px;
    }
    .kpi-card {
      background: #F8FAFC;
      border: 1px solid #E2E8F0;
      border-radius: 6px;
      padding: 8px 12px;
    }
    .kpi-label {
      font-size: 9.5px;
      font-weight: 700;
      color: #64748B;
      text-transform: uppercase;
      letter-spacing: 0.03em;
    }
    .kpi-val {
      font-size: 16px;
      font-weight: 800;
      color: #0F172A;
      margin-top: 2px;
    }

    /* Main Table */
    table.pdf-table {
      width: 100%;
      border-collapse: collapse;
      font-size: 10.5px;
    }
    table.pdf-table th {
      background: #0F172A;
      color: #FFFFFF;
      font-size: 9.5px;
      font-weight: 700;
      text-transform: uppercase;
      letter-spacing: 0.03em;
      padding: 8px 8px;
      text-align: left;
      border-top: 1px solid #0F172A;
      border-bottom: 1px solid #0F172A;
    }
    table.pdf-table td {
      padding: 7px 8px;
      border-bottom: 1px solid #E2E8F0;
      vertical-align: middle;
      color: #1E293B;
    }
    table.pdf-table tbody tr:nth-child(even) td {
      background: #F8FAFC;
    }
    table.pdf-table tfoot td {
      background: #F1F5F9;
      font-weight: 800;
      border-top: 2px solid #0F172A;
      border-bottom: 2px solid #0F172A;
      padding: 8px 8px;
    }

    /* Status Pills */
    .pill {
      display: inline-block;
      font-size: 9px;
      font-weight: 700;
      padding: 2px 6px;
      border-radius: 4px;
      text-transform: uppercase;
    }
    .pill-green { background: #DCFCE7; color: #15803D; }
    .pill-amber { background: #FEF3C7; color: #B45309; }
    .pill-red { background: #FEE2E2; color: #B91C1C; }

    /* Sign-off section */
    .signoff-section {
      display: grid;
      grid-template-columns: repeat(3, 1fr);
      gap: 20px;
      margin-top: 24px;
      padding-top: 16px;
      border-top: 1px dashed #CBD5E1;
      page-break-inside: avoid;
    }
    .sign-block {
      background: #FAFAFA;
      border: 1px solid #E2E8F0;
      border-radius: 6px;
      padding: 10px 14px;
    }
    .sign-title {
      font-size: 9.5px;
      font-weight: 800;
      color: #475569;
      text-transform: uppercase;
      letter-spacing: 0.04em;
      margin-bottom: 25px;
    }
    .sign-line {
      border-bottom: 1px solid #94A3B8;
      margin-bottom: 4px;
    }
    .sign-name {
      font-size: 11px;
      font-weight: 700;
      color: #0F172A;
    }
    .sign-sub {
      font-size: 9px;
      color: #64748B;
    }

    .report-footer {
      margin-top: 16px;
      display: flex;
      justify-content: space-between;
      align-items: center;
      font-size: 9.5px;
      color: #94A3B8;
      border-top: 1px solid #E2E8F0;
      padding-top: 8px;
    }

    /* Print media query */
    @media print {
      body { background: #FFFFFF !important; font-size: 9pt; }
      .no-print, .no-print-toolbar { display: none !important; }
      .sheet-wrapper {
        max-width: 100% !important;
        margin: 0 !important;
        padding: 0 !important;
        box-shadow: none !important;
        border-radius: 0 !important;
      }
      @page {
        size: A4 landscape;
        margin: 8mm 10mm 10mm 10mm;
      }
      table.pdf-table { font-size: 8.5pt; }
      table.pdf-table th { background: #0F172A !important; color: #FFFFFF !important; }
      tr { page-break-inside: avoid; }
      thead { display: table-header-group; }
      tfoot { display: table-footer-group; }
    }
  </style>
</head>
<body>

  <!-- Floating Screen Action Toolbar (Hidden during Print / PDF generation) -->
  <div class="no-print-toolbar">
    <div class="toolbar-title">
      <svg style="width: 18px; height: 18px; fill: #D4AF37;" viewBox="0 0 24 24"><path d="M19 3H5c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h14c1.1 0 2-.9 2-2V5c0-1.1-.9-2-2-2zm-9.5 8.5h-1V8h1c.55 0 1 .45 1 1s-.45 1-1 1zm4 3.5h-2.5V8H13c.83 0 1.5.67 1.5 1.5v3c0 .83-.67 1.5-1.5 1.5zm4.5-3.5h-1.5v1.5h1.5v1.5H18V8h3v1.5h-1.5v2zm-7.5-2V9.5h1v1.5h-1zm-4-2H7v4.5h-.5V7h1c.83 0 1.5.67 1.5 1.5v1c0 .83-.67 1.5-1.5 1.5z"/></svg>
      <span>PDF Inventory Report Preview (<?= count($rows) ?> SKUs &bull; As-Of <?= h($rDate) ?>)</span>
    </div>
    <div class="toolbar-actions">
      <button onclick="window.print()" class="btn-action">
        <svg style="width: 15px; height: 15px; fill: currentColor;" viewBox="0 0 24 24"><path d="M19 8H5c-1.66 0-3 1.34-3 3v6h4v4h12v-4h4v-6c0-1.66-1.34-3-3-3zm-3 11H8v-5h8v5zm3-7c-.55 0-1-.45-1-1s.45-1 1-1 1 .45 1 1-.45 1-1 1zm-1-9H6v4h12V3z"/></svg>
        <span>Save as PDF / Print</span>
      </button>
      <button onclick="window.close()" class="btn-close">Close</button>
    </div>
  </div>

  <div class="sheet-wrapper">
    <!-- Header: Single Company vs Multi-Company Showcase -->
    <div class="report-header">
      <?php if ($isSingleCompany && $singleComp): ?>
        <!-- UNIQUE DESIGN: SINGLE COMPANY (Only display its logo) -->
        <div class="single-company-layout">
          <div class="header-logo-container">
            <?php if (!empty($singleComp['logo']) && file_exists(__DIR__ . '/' . $singleComp['logo'])): ?>
              <img src="<?= h($singleComp['logo']) ?>" alt="<?= h($singleComp['name']) ?>" class="single-comp-logo">
            <?php else: ?>
              <div class="comp-logo-fallback"><?= strtoupper(substr($singleComp['name'], 0, 2)) ?></div>
            <?php endif; ?>
          </div>
          <div>
            <div class="report-badge">COMPANY INVENTORY AUDIT</div>
            <h1 class="company-heading"><?= h($singleComp['name']) ?></h1>
            <h2 class="report-subheading">Detailed SKU Inventory Balances &amp; As-Of-Date Valuation Report</h2>
            <div class="report-meta">
              <span><b>As-Of Valuation Date:</b> <?= date('F d, Y', strtotime($rDate)) ?></span> &bull;
              <span><b>Participating Store:</b> <?= h(implode(', ', $singleComp['branches'])) ?></span> &bull;
              <span><b>Generated:</b> <?= date('M d, Y h:i A') ?> by <?= h($u['name']) ?></span>
            </div>
          </div>
          <div class="header-audit-stamp">
            <div class="stamp-seal">
              <svg viewBox="0 0 24 24" width="16" height="16" fill="#D4AF37"><path d="M12 1L3 5v6c0 5.55 3.84 10.74 9 12 5.16-1.26 9-6.45 9-12V5l-9-4zm-2 16l-4-4 1.41-1.41L10 14.17l6.59-6.59L18 9l-8 8z"/></svg>
              <span>AUDIT VERIFIED</span>
            </div>
            <small><?= h($tireSettings['signatory_3_name'] ?? 'KM Castillo & Associates') ?><br><?= h($tireSettings['firm_tagline'] ?? 'Tax & Accounting Inventory System') ?></small>
          </div>
        </div>

      <?php else: ?>
        <!-- UNIQUE DESIGN: MULTI-COMPANY (Showcases logos of each participating company) -->
        <div class="multi-company-top">
          <div class="firm-brand">
            <div style="width: 44px; height: 44px; background: #0B132B; border-radius: 8px; display: flex; align-items: center; justify-content: center; padding: 4px;">
              <img src="assets/images/logo.png" alt="<?= h($tireSettings['system_brand_name'] ?? 'KM Castillo') ?>" style="max-height: 100%; max-width: 100%; object-fit: contain;">
            </div>
            <div>
              <div class="report-badge" style="background: #1E1B4B; color: #A5B4FC; border-color: #6366F1;">CONSOLIDATED AUDIT</div>
              <h1 class="company-heading"><?= h($tireSettings['firm_name'] ?? 'KM CASTILLO & ASSOCIATES') ?></h1>
              <h2 class="report-subheading">Consolidated Detailed SKU Inventory Balances &amp; As-Of Valuation Report</h2>
            </div>
          </div>
          <div class="header-audit-stamp">
            <div class="stamp-seal">
              <svg viewBox="0 0 24 24" width="16" height="16" fill="#D4AF37"><path d="M12 1L3 5v6c0 5.55 3.84 10.74 9 12 5.16-1.26 9-6.45 9-12V5l-9-4zm-2 16l-4-4 1.41-1.41L10 14.17l6.59-6.59L18 9l-8 8z"/></svg>
              <span>CONSOLIDATED GROUP</span>
            </div>
            <small>As-Of Date: <b><?= date('M d, Y', strtotime($rDate)) ?></b><br>Generated: <?= date('M d, Y h:i A') ?></small>
          </div>
        </div>

        <!-- Showcase grid showing logos of each company -->
        <div class="company-logos-showcase">
          <div class="showcase-caption">PARTICIPATING CLIENT FIRMS REPRESENTED IN THIS AUDIT:</div>
          <div class="showcase-grid">
            <?php foreach ($companiesInReport as $c): ?>
              <div class="showcase-card">
                <div class="showcase-logo-box">
                  <?php if (!empty($c['logo']) && file_exists(__DIR__ . '/' . $c['logo'])): ?>
                    <img src="<?= h($c['logo']) ?>" alt="<?= h($c['name']) ?>" class="showcase-img">
                  <?php else: ?>
                    <span class="showcase-fallback"><?= strtoupper(substr($c['name'], 0, 2)) ?></span>
                  <?php endif; ?>
                </div>
                <div>
                  <span class="showcase-name"><?= h($c['name']) ?></span>
                  <span class="showcase-stores"><?= count($c['branches']) ?> Store Branch<?= count($c['branches']) > 1 ? 'es' : '' ?></span>
                </div>
              </div>
            <?php endforeach; ?>
          </div>
        </div>
      <?php endif; ?>
    </div>

    <!-- KPI Summary Row -->
    <div class="kpi-row">
      <div class="kpi-card">
        <div class="kpi-label">Active SKUs Listed</div>
        <div class="kpi-val"><?= number_format(count($rows)) ?></div>
      </div>
      <div class="kpi-card">
        <div class="kpi-label">Beginning Total</div>
        <div class="kpi-val"><?= number_format($totalBegPcs) ?> <span style="font-size: 11px; font-weight: 500; color: #64748B;">pcs</span></div>
      </div>
      <div class="kpi-card" style="border-left: 3px solid #0284C7;">
        <div class="kpi-label">Current Stock Balance</div>
        <div class="kpi-val" style="color: #0284C7;"><?= number_format($totalCurrentPcs) ?> <span style="font-size: 11px; font-weight: 500; color: #64748B;">pcs</span></div>
      </div>
      <div class="kpi-card" style="border-left: 3px solid #D4AF37;">
        <div class="kpi-label">Balance As Of <?= date('M d, Y', strtotime($rDate)) ?></div>
        <div class="kpi-val" style="color: #B45309;"><?= number_format($totalAsOfPcs) ?> <span style="font-size: 11px; font-weight: 500; color: #64748B;">pcs</span></div>
      </div>
      <div class="kpi-card">
        <div class="kpi-label">Inventory Health</div>
        <div class="kpi-val" style="font-size: 11px; margin-top: 4px; display: flex; flex-wrap: wrap; gap: 4px; align-items: center;">
          <span class="pill pill-green"><?= $inStockCount ?>/<?= count($rows) ?> SKUs Healthy</span>
          <?php if ($lowStockCount > 0): ?>
            <span class="pill pill-amber"><?= $lowStockCount ?> Low</span>
          <?php endif; ?>
          <?php if ($outOfStockCount > 0): ?>
            <span class="pill pill-red"><?= $outOfStockCount ?> Out</span>
          <?php endif; ?>
        </div>
      </div>
    </div>

    <!-- Data Table -->
    <table class="pdf-table">
      <thead>
        <tr>
          <th style="width: 32px; text-align: center;">#</th>
          <th>Company &amp; Branch</th>
          <th>SKU / Item Code</th>
          <th>Brand &amp; Tire Size</th>
          <th>Model / Pattern</th>
          <th style="text-align: right;">Beginning Inv</th>
          <th style="text-align: right;">Current Stock</th>
          <th style="text-align: right;">Balance As Of <?= h($rDate) ?></th>
          <th style="text-align: center;">Status</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($rows)): ?>
          <tr>
            <td colspan="9" style="text-align: center; padding: 24px; color: #94A3B8;">No inventory records match the specified filters.</td>
          </tr>
        <?php endif; ?>
        <?php foreach ($rows as $idx => $r): 
          $qty = (int)$r['quantity'];
          $beg = (int)$r['beginning_quantity'];
          $asOf = (int)$r['as_of_quantity'];
          $reorder = (int)$r['reorder_level'];
        ?>
          <tr>
            <td style="text-align: center; color: #64748B; font-size: 9.5px;"><?= $idx + 1 ?></td>
            <td>
              <div style="display: flex; align-items: center; gap: 6px;">
                <?php if (!empty($r['company_logo']) && file_exists(__DIR__ . '/' . $r['company_logo'])): ?>
                  <img src="<?= h($r['company_logo']) ?>" alt="Logo" style="width: 16px; height: 16px; object-fit: contain;">
                <?php endif; ?>
                <div>
                  <b><?= h($r['branch_name']) ?></b>
                  <span style="color: #64748B; font-size: 9.5px;">&bull; <?= h($r['company_name']) ?></span>
                </div>
              </div>
            </td>
            <td><code><?= h($r['sku']) ?></code></td>
            <td><b><?= h($r['brand']) ?></b> <?= h($r['tire_size']) ?></td>
            <td style="color: #475569;"><?= h($r['model_pattern'] ?: 'Standard') ?></td>
            <td style="text-align: right;"><?= number_format($beg) ?></td>
            <td style="text-align: right; font-weight: 700; color: #0F172A;"><?= number_format($qty) ?></td>
            <td style="text-align: right; font-weight: 800; color: #0284C7;"><?= number_format($asOf) ?></td>
            <td style="text-align: center;">
              <?php if ($qty == 0): ?>
                <span class="pill pill-red">Out of stock</span>
              <?php elseif ($qty <= $reorder): ?>
                <span class="pill pill-amber">Low stock</span>
              <?php else: ?>
                <span class="pill pill-green">In stock</span>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
      <tfoot>
        <tr>
          <td colspan="5" style="text-align: right; font-weight: 800; text-transform: uppercase;">Consolidated Totals (<?= count($rows) ?> SKUs):</td>
          <td style="text-align: right;"><?= number_format($totalBegPcs) ?> pcs</td>
          <td style="text-align: right; color: #0F172A;"><?= number_format($totalCurrentPcs) ?> pcs</td>
          <td style="text-align: right; color: #0284C7;"><?= number_format($totalAsOfPcs) ?> pcs</td>
          <td style="text-align: center; color: #16A34A;">VERIFIED</td>
        </tr>
      </tfoot>
    </table>

    <!-- Formal Signatures & Sign-off Block (Dynamic via Branding & Settings) -->
    <div class="signoff-section">
      <div class="sign-block">
        <div class="sign-title"><?= h($tireSettings['signatory_1_title'] ?? '1. Prepared By (Inventory Officer)') ?></div>
        <div class="sign-line"></div>
        <div class="sign-name"><?= h($u['name']) ?></div>
        <div class="sign-sub">Role: <?= h($u['role']) ?> &bull; Date: <?= date('M d, Y') ?></div>
      </div>
      <div class="sign-block">
        <div class="sign-title"><?= h($tireSettings['signatory_2_title'] ?? '2. Certified By (Store Branch Manager)') ?></div>
        <div class="sign-line"></div>
        <div class="sign-name"><?= trim((string)($tireSettings['signatory_2_name'] ?? '')) !== '' ? h($tireSettings['signatory_2_name']) : '___________________________________' ?></div>
        <div class="sign-sub"><?= h($tireSettings['signatory_2_role'] ?? 'Branch Store Custodian / Operations Lead') ?></div>
      </div>
      <div class="sign-block">
        <div class="sign-title"><?= h($tireSettings['signatory_3_title'] ?? '3. Approved By (Tax & Accounting Advisor)') ?></div>
        <div class="sign-line"></div>
        <div class="sign-name"><?= h($tireSettings['signatory_3_name'] ?? 'KM Castillo & Associates') ?></div>
        <div class="sign-sub"><?= h($tireSettings['signatory_3_role'] ?? 'Consultant') ?> &bull; Seal ID: <code><?= $docHash ?></code></div>
      </div>
    </div>

    <!-- Footer -->
    <div class="report-footer">
      <div><?= h($tireSettings['report_footer'] ?? 'KM Castillo & Associates • Tax, Accounting & Real-Time Inventory Control System') ?></div>
      <div>Confidential Audit Document &bull; Verification Hash: <code><?= $docHash ?></code> &bull; Page 1 of 1</div>
    </div>
  </div>

  <script>
    // Automatically open print dialog on page load (convenient for Save as PDF)
    window.addEventListener('DOMContentLoaded', function() {
      // Small timeout to allow images and styles to paint
      setTimeout(function() {
        if (!window.location.search.includes('noprint=1')) {
          window.print();
        }
      }, 500);
    });
  </script>
</body>
</html>
<?php
    exit;
}

// Helper to prevent Excel / CSV Formula Injection (=, +, -, @)
function safe_fputcsv($handle, array $fields): void {
    $sanitized = [];
    foreach ($fields as $val) {
        if (is_string($val) && $val !== '' && in_array($val[0], ['=', '+', '-', '@', "\t", "\r"], true) && !is_numeric($val)) {
            $val = "'" . $val;
        }
        $sanitized[] = $val;
    }
    fputcsv($handle, $sanitized);
}

// Prepare CSV response headers
$filename = "tire_inventory_" . $type . "_" . date('Y-m-d_His') . ".csv";
header('Content-Type: text/csv; charset=UTF-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Pragma: no-cache');
header('Expires: 0');

// Output UTF-8 BOM so Excel opens characters and symbols cleanly
echo "\xEF\xBB\xBF";

$output = fopen('php://output', 'w');

/* ==========================================================================
   EXPORT: CURRENT INVENTORY BALANCES
   ========================================================================== */
if ($type === 'balances') {
    safe_fputcsv($output, [
        'Company',
        'Branch Code',
        'Branch Name',
        'SKU / Item Code',
        'Brand',
        'Tire Size',
        'Model / Pattern',
        'Quantity (pcs)',
        'Beginning Inventory',
        'Reorder Level',
        'Stock Status'
    ]);

    $sql = "
        SELECT c.name AS company_name, b.code AS branch_code, b.name AS branch_name,
               i.sku, i.brand, i.tire_size, i.model_pattern, i.unit,
               bi.quantity, bi.beginning_quantity, bi.reorder_level
        FROM branch_inventory bi
        JOIN branches b ON b.id = bi.branch_id
        JOIN companies c ON c.id = b.company_id
        JOIN items i ON i.id = bi.item_id
        WHERE 1=1
    ";
    $params = [];

    if ($branchFilter) {
        $sql .= " AND bi.branch_id = ?";
        $params[] = $branchFilter;
    } elseif ($companyFilter) {
        $sql .= " AND b.company_id = ?";
        $params[] = $companyFilter;
    }

    if (!empty($_GET['q'])) {
        $q = trim($_GET['q']);
        $sql .= " AND (i.sku LIKE ? OR i.brand LIKE ? OR i.tire_size LIKE ? OR i.model_pattern LIKE ?)";
        $params[] = "%$q%";
        $params[] = "%$q%";
        $params[] = "%$q%";
        $params[] = "%$q%";
    }
    if (!empty($_GET['brand'])) {
        $sql .= " AND i.brand = ?";
        $params[] = $_GET['brand'];
    }
    if (!empty($_GET['tire_size'])) {
        $sql .= " AND i.tire_size = ?";
        $params[] = $_GET['tire_size'];
    }

    $sql .= " ORDER BY c.name, b.name, i.brand, i.tire_size, i.sku";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    while ($r = $stmt->fetch()) {
        $status = 'In Stock';
        if ($r['quantity'] == 0) {
            $status = 'Out of Stock';
        } elseif ($r['quantity'] <= $r['reorder_level']) {
            $status = 'Low Stock';
        }

        safe_fputcsv($output, [
            $r['company_name'],
            $r['branch_code'],
            $r['branch_name'],
            $r['sku'],
            $r['brand'],
            $r['tire_size'],
            $r['model_pattern'],
            $r['quantity'],
            $r['beginning_quantity'],
            $r['reorder_level'],
            $status
        ]);
    }
}

/* ==========================================================================
   EXPORT: MOVEMENT HISTORY
   ========================================================================== */
elseif ($type === 'movements') {
    safe_fputcsv($output, [
        'Date & Time',
        'Reference No',
        'Purchase Order No',
        'Type',
        'Company',
        'Branch',
        'SKU',
        'Brand',
        'Tire Size',
        'Model / Pattern',
        'Quantity (pcs)',
        'Balance Before',
        'Balance After',
        'Party / Vehicle / Supplier',
        'Processed By',
        'Remarks'
    ]);

    $sql = "
        SELECT m.*, 
               c.name AS company_name, b.name AS branch_name,
               i.sku, i.brand, i.tire_size, i.model_pattern,
               u.name AS user_name
        FROM movements m
        JOIN branches b ON b.id = m.branch_id
        JOIN companies c ON c.id = b.company_id
        JOIN items i ON i.id = m.item_id
        LEFT JOIN users u ON u.id = m.created_by
        WHERE 1=1
    ";
    $params = [];

    if ($branchFilter) {
        $sql .= " AND m.branch_id = ?";
        $params[] = $branchFilter;
    } elseif ($companyFilter) {
        $sql .= " AND b.company_id = ?";
        $params[] = $companyFilter;
    }

    if (!empty($_GET['m_branch_id'])) {
        $sql .= " AND m.branch_id = ?";
        $params[] = (int)$_GET['m_branch_id'];
    }
    if (!empty($_GET['brand'])) {
        $sql .= " AND i.brand = ?";
        $params[] = $_GET['brand'];
    }

    $dp = $_GET['date_period'] ?? '';
    if ($dp === 'today') {
        $sql .= " AND DATE(m.transaction_date) = CURDATE()";
    } elseif ($dp === 'yesterday') {
        $sql .= " AND DATE(m.transaction_date) = CURDATE() - INTERVAL 1 DAY";
    } elseif ($dp === 'last_7') {
        $sql .= " AND m.transaction_date >= CURDATE() - INTERVAL 7 DAY";
    } elseif ($dp === 'last_30') {
        $sql .= " AND m.transaction_date >= CURDATE() - INTERVAL 30 DAY";
    } elseif ($dp === 'this_month') {
        $sql .= " AND YEAR(m.transaction_date) = YEAR(CURDATE()) AND MONTH(m.transaction_date) = MONTH(CURDATE())";
    } elseif ($dp === 'last_month') {
        $sql .= " AND m.transaction_date >= DATE_SUB(DATE_SUB(CURDATE(), INTERVAL DAY(CURDATE())-1 DAY), INTERVAL 1 MONTH) AND m.transaction_date < DATE_SUB(CURDATE(), INTERVAL DAY(CURDATE())-1 DAY)";
    } elseif (!empty($_GET['from_date']) || !empty($_GET['to_date'])) {
        if (!empty($_GET['from_date'])) {
            $sql .= " AND DATE(m.transaction_date) >= ?";
            $params[] = $_GET['from_date'];
        }
        if (!empty($_GET['to_date'])) {
            $sql .= " AND DATE(m.transaction_date) <= ?";
            $params[] = $_GET['to_date'];
        }
    }
    if (!empty($_GET['movement_type'])) {
        $sql .= " AND m.movement_type = ?";
        $params[] = $_GET['movement_type'];
    }
    if (!empty($_GET['q'])) {
        $q = trim($_GET['q']);
        $sql .= " AND (m.reference_no LIKE ? OR m.po_number LIKE ? OR m.party_name LIKE ? OR i.sku LIKE ? OR i.brand LIKE ? OR i.tire_size LIKE ?)";
        $params[] = "%$q%";
        $params[] = "%$q%";
        $params[] = "%$q%";
        $params[] = "%$q%";
        $params[] = "%$q%";
        $params[] = "%$q%";
    }

    $mOrder = ($dp === 'oldest') ? "ASC" : "DESC";
    $sql .= " ORDER BY m.transaction_date {$mOrder}, m.id {$mOrder}";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    while ($r = $stmt->fetch()) {
        safe_fputcsv($output, [
            $r['transaction_date'],
            $r['reference_no'],
            $r['po_number'] ?? '',
            $r['movement_type'],
            $r['company_name'],
            $r['branch_name'],
            $r['sku'],
            $r['brand'],
            $r['tire_size'],
            $r['model_pattern'],
            $r['quantity'],
            $r['balance_before'],
            $r['balance_after'],
            $r['party_name'],
            $r['user_name'] ?? 'System',
            $r['remarks']
        ]);
    }
}

/* ==========================================================================
   EXPORT: INVENTORY BALANCE AS OF SELECTED DATE
   ========================================================================== */
elseif ($type === 'as_of_date') {
    $asOfDate = $_GET['date'] ?? date('Y-m-d');
    $asOfDateTime = $asOfDate . ' 23:59:59';

    safe_fputcsv($output, [
        'As Of Date: ' . $asOfDate,
        '', '', '', '', '', '', ''
    ]);
    safe_fputcsv($output, [
        'Company',
        'Branch',
        'SKU / Item Code',
        'Brand',
        'Tire Size',
        'Model / Pattern',
        'Unit',
        'Balance As Of ' . $asOfDate
    ]);

    // Fetch all current inventory records
    $sql = "
        SELECT bi.branch_id, bi.item_id, bi.quantity AS current_qty,
               c.name AS company_name, b.name AS branch_name,
               i.sku, i.brand, i.tire_size, i.model_pattern, i.unit
        FROM branch_inventory bi
        JOIN branches b ON b.id = bi.branch_id
        JOIN companies c ON c.id = b.company_id
        JOIN items i ON i.id = bi.item_id
        WHERE 1=1
    ";
    $params = [];
    if ($branchFilter) {
        $sql .= " AND bi.branch_id = ?";
        $params[] = $branchFilter;
    } elseif ($companyFilter) {
        $sql .= " AND b.company_id = ?";
        $params[] = $companyFilter;
    }
    if (!empty($_GET['q'])) {
        $q = trim($_GET['q']);
        $sql .= " AND (i.sku LIKE ? OR i.brand LIKE ? OR i.tire_size LIKE ? OR i.model_pattern LIKE ?)";
        $params[] = "%$q%";
        $params[] = "%$q%";
        $params[] = "%$q%";
        $params[] = "%$q%";
    }
    if (!empty($_GET['brand'])) {
        $sql .= " AND i.brand = ?";
        $params[] = $_GET['brand'];
    }
    if (!empty($_GET['tire_size'])) {
        $sql .= " AND i.tire_size = ?";
        $params[] = $_GET['tire_size'];
    }
    $sql .= " ORDER BY c.name, b.name, i.brand, i.tire_size";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $records = $stmt->fetchAll();

    // Query movements after the selected date to reverse them back to as-of date
    $afterStmt = $pdo->prepare("
        SELECT movement_type, quantity, balance_before, balance_after
        FROM movements
        WHERE branch_id = ? AND item_id = ? AND transaction_date > ?
        ORDER BY transaction_date DESC
    ");

    foreach ($records as $r) {
        $afterStmt->execute([$r['branch_id'], $r['item_id'], $asOfDateTime]);
        $postMovements = $afterStmt->fetchAll();

        // Calculate historical balance
        $histQty = (int)$r['current_qty'];
        foreach ($postMovements as $pm) {
            $mType = $pm['movement_type'];
            $q = (int)$pm['quantity'];
            if ($mType === 'IN' || $mType === 'TRANSFER_RECEIVE') {
                $histQty -= $q;
            } elseif ($mType === 'OUT' || $mType === 'TRANSFER_DISPATCH') {
                $histQty += $q;
            } elseif ($mType === 'ADJUSTMENT') {
                // If adjustment happened after date, restore previous balance before adjustment
                $histQty = (int)$pm['balance_before'];
            }
        }
        $histQty = max(0, $histQty);

        safe_fputcsv($output, [
            $r['company_name'],
            $r['branch_name'],
            $r['sku'],
            $r['brand'],
            $r['tire_size'],
            $r['model_pattern'],
            $r['unit'],
            $histQty
        ]);
    }
}

/* ==========================================================================
   EXPORT: INVENTORY TRANSFERS (Pending In-Transit & Historical)
   ========================================================================== */
elseif ($type === 'transfers') {
    safe_fputcsv($output, [
        'Transfer Ref No',
        'Transfer Type',
        'Status',
        'Origin Company',
        'Origin Branch',
        'Destination Company',
        'Destination Branch',
        'SKU',
        'Brand',
        'Tire Size',
        'Model / Pattern',
        'Quantity (pcs)',
        'Dispatched At',
        'Dispatched By',
        'Received At',
        'Received By',
        'Notes'
    ]);

    $sql = "
        SELECT t.*,
               fb.name AS from_branch_name, fc.name AS from_company_name, fc.id AS from_company_id,
               tb.name AS to_branch_name, tc.name AS to_company_name, tc.id AS to_company_id,
               du.name AS dispatched_user,
               ru.name AS received_user,
               ti.quantity AS item_qty,
               i.sku, i.brand, i.tire_size, i.model_pattern
        FROM transfers t
        JOIN branches fb ON fb.id = t.from_branch_id
        JOIN companies fc ON fc.id = fb.company_id
        JOIN branches tb ON tb.id = t.to_branch_id
        JOIN companies tc ON tc.id = tb.company_id
        LEFT JOIN users du ON du.id = t.dispatched_by
        LEFT JOIN users ru ON ru.id = t.received_by
        LEFT JOIN transfer_items ti ON ti.transfer_id = t.id
        LEFT JOIN items i ON i.id = ti.item_id
        WHERE 1=1
    ";
    $params = [];
    if ($branchFilter) {
        $sql .= " AND (t.from_branch_id = ? OR t.to_branch_id = ?)";
        $params[] = $branchFilter;
        $params[] = $branchFilter;
    } elseif ($companyFilter) {
        $sql .= " AND (fb.company_id = ? OR tb.company_id = ?)";
        $params[] = $companyFilter;
        $params[] = $companyFilter;
    }
    if (!empty($_GET['status'])) {
        $sql .= " AND t.status = ?";
        $params[] = $_GET['status'];
    }
    $sql .= " ORDER BY FIELD(t.status, 'In Transit', 'Received', 'Cancelled'), t.dispatched_at DESC";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    while ($r = $stmt->fetch()) {
        $trfType = ($r['from_company_id'] == $r['to_company_id']) ? 'Branch-to-Branch' : 'Intercompany';
        safe_fputcsv($output, [
            $r['transfer_ref'],
            $trfType,
            $r['status'],
            $r['from_company_name'],
            $r['from_branch_name'],
            $r['to_company_name'],
            $r['to_branch_name'],
            $r['sku'],
            $r['brand'],
            $r['tire_size'],
            $r['model_pattern'],
            $r['item_qty'],
            $r['dispatched_at'],
            $r['dispatched_user'] ?? 'System',
            $r['received_at'] ?? '',
            $r['received_user'] ?? '',
            $r['notes']
        ]);
    }
}

/* ==========================================================================
   EXPORT: INVENTORY SUMMARY PER COMPANY & BRANCH
   ========================================================================== */
elseif ($type === 'company_summary') {
    safe_fputcsv($output, [
        'Company',
        'Branch Code',
        'Branch Store Name',
        'Active SKUs in Stock',
        'Beginning Inventory (pcs)',
        'Total Stock IN (pcs)',
        'Total Stock OUT (pcs)',
        'Pending Outgoing In-Transit (pcs)',
        'Pending Incoming In-Transit (pcs)',
        'Total Inventory Transfers (pcs)',
        'Total Adjustments Made (pcs)',
        'Current Stock Balance (pcs)'
    ]);

    $sql = "
        SELECT b.id AS branch_id, b.code AS branch_code, b.name AS branch_name,
               c.name AS company_name,
               (SELECT COUNT(*) FROM branch_inventory bi WHERE bi.branch_id = b.id AND bi.quantity > 0) AS active_skus,
               (SELECT COALESCE(SUM(bi.beginning_quantity), 0) FROM branch_inventory bi WHERE bi.branch_id = b.id) AS beg_qty,
               (SELECT COALESCE(SUM(m.quantity), 0) FROM movements m WHERE m.branch_id = b.id AND m.movement_type = 'IN' AND m.reference_no != 'BEG-INV') AS total_in,
               (SELECT COALESCE(SUM(m.quantity), 0) FROM movements m WHERE m.branch_id = b.id AND m.movement_type = 'OUT') AS total_out,
               (SELECT COALESCE(SUM(ti.quantity), 0) FROM transfers t JOIN transfer_items ti ON ti.transfer_id = t.id WHERE t.from_branch_id = b.id AND t.status = 'In Transit') AS transit_out,
               (SELECT COALESCE(SUM(ti.quantity), 0) FROM transfers t JOIN transfer_items ti ON ti.transfer_id = t.id WHERE t.to_branch_id = b.id AND t.status = 'In Transit') AS transit_in,
               (SELECT COALESCE(SUM(ti.quantity), 0) FROM transfers t JOIN transfer_items ti ON ti.transfer_id = t.id WHERE (t.from_branch_id = b.id OR t.to_branch_id = b.id) AND t.status != 'Cancelled') AS total_transfers_qty,
               (SELECT COALESCE(SUM(m.quantity), 0) FROM movements m WHERE m.branch_id = b.id AND m.movement_type = 'ADJUSTMENT') AS total_adj_qty,
               (SELECT COALESCE(SUM(bi.quantity), 0) FROM branch_inventory bi WHERE bi.branch_id = b.id) AS current_stock
        FROM branches b
        JOIN companies c ON c.id = b.company_id
        WHERE 1=1
    ";
    $params = [];
    if ($branchFilter) {
        $sql .= " AND b.id = ?";
        $params[] = $branchFilter;
    } elseif ($companyFilter) {
        $sql .= " AND b.company_id = ?";
        $params[] = $companyFilter;
    }
    $sql .= " ORDER BY c.name, b.name";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    while ($r = $stmt->fetch()) {
        safe_fputcsv($output, [
            $r['company_name'],
            $r['branch_code'],
            $r['branch_name'],
            $r['active_skus'],
            $r['beg_qty'],
            $r['total_in'],
            $r['total_out'],
            $r['transit_out'],
            $r['transit_in'],
            $r['total_transfers_qty'],
            $r['total_adj_qty'],
            $r['current_stock']
        ]);
    }
}

/* ==========================================================================
   EXPORT: AUDIT TRAIL LOGS (Admin Only)
   ========================================================================== */
elseif ($type === 'audit') {
    if (!$isAdmin) {
        http_response_code(403);
        exit('Access Denied: Administrator privileges required.');
    }

    safe_fputcsv($output, [
        'Log ID',
        'Timestamp',
        'Staff / User',
        'Username',
        'User Role',
        'Company',
        'Branch',
        'Action Recorded',
        'Details / Reference',
        'IP Address'
    ]);

    $auditSearch = trim($_GET['aq'] ?? '');
    $auditAction = trim($_GET['action'] ?? '');
    $sqlAudit = "
        SELECT al.*, 
               u.name AS user_name, u.username, u.role AS user_role,
               b.name AS branch_name,
               c.name AS company_name
        FROM audit_logs al
        LEFT JOIN users u ON u.id = al.user_id
        LEFT JOIN branches b ON b.id = al.branch_id
        LEFT JOIN companies c ON c.id = COALESCE(b.company_id, u.company_id)
        WHERE 1=1
    ";
    $auditParams = [];
    if ($branchFilter) {
        $sqlAudit .= " AND al.branch_id = ?";
        $auditParams[] = $branchFilter;
    } elseif ($companyFilter) {
        $sqlAudit .= " AND COALESCE(b.company_id, u.company_id) = ?";
        $auditParams[] = $companyFilter;
    }
    if ($auditSearch !== '') {
        $sqlAudit .= " AND (al.action LIKE ? OR al.details LIKE ? OR u.name LIKE ? OR u.username LIKE ? OR b.name LIKE ? OR c.name LIKE ?)";
        for ($i = 0; $i < 6; $i++) {
            $auditParams[] = "%$auditSearch%";
        }
    }
    if ($auditAction !== '') {
        $sqlAudit .= " AND al.action = ?";
        $auditParams[] = $auditAction;
    }
    $sqlAudit .= " ORDER BY al.created_at DESC, al.id DESC LIMIT 5000";
    $stAudit = $pdo->prepare($sqlAudit);
    $stAudit->execute($auditParams);

    while ($l = $stAudit->fetch()) {
        safe_fputcsv($output, [
            $l['id'],
            date('Y-m-d H:i:s', strtotime($l['created_at'])),
            $l['user_name'] ?? 'System',
            $l['username'] ?? '',
            $l['user_role'] ?? '',
            $l['company_name'] ?? 'Global / Head Office',
            $l['branch_name'] ?? 'All Branches',
            $l['action'],
            $l['details'] ?: '',
            $l['ip_address'] ?? '127.0.0.1'
        ]);
    }
}

fclose($output);
exit;
