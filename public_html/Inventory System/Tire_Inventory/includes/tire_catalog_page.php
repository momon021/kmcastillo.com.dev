<?php
/**
 * Tire Catalog & Customer Showroom Page
 * Displays official retail prices (SRP), dealer prices (Admin), tire photos,
 * specifications, and live branch stock. Provides Customer Presentation Mode
 * and instant Admin price & photo editing.
 */

// Ensure pricing synchronization is loaded
if (function_exists('sync_tire_catalog_pricing')) {
    sync_tire_catalog_pricing($pdo);
}

// Filters & Query Parameters
$q            = trim($_GET['q'] ?? '');
$brandSel     = trim($_GET['brand'] ?? '');
$sizeSel      = trim($_GET['tire_size'] ?? '');
$patternSel   = trim($_GET['pattern'] ?? '');
$priceTierSel = trim($_GET['price_tier'] ?? '');
$stockSel     = trim($_GET['stock'] ?? '');
$viewMode     = in_array($_GET['view'] ?? '', ['list', 'showroom']) ? $_GET['view'] : 'showroom';
$sortBy       = $_GET['sort'] ?? 'brand_asc';
$pageNumber   = max(1, (int)($_GET['p'] ?? 1));
$perPage      = 36;
$offset       = ($pageNumber - 1) * $perPage;

// Base Where Clauses for Tires
$whereClauses = ["(i.category = 'tires' OR i.category IS NULL OR i.category = '')"];
$params = [];

// Real-time branch inventory join respecting current viewing scope
$invJoin = "LEFT JOIN branch_inventory bi ON bi.item_id = i.id";
if ($branchFilter) {
    $invJoin .= " AND bi.branch_id = " . (int)$branchFilter;
} elseif ($companyFilter) {
    $invJoin .= " AND bi.branch_id IN (SELECT id FROM branches WHERE company_id = " . (int)$companyFilter . ")";
}

if ($q !== '') {
    $whereClauses[] = "(i.brand LIKE ? OR i.tire_size LIKE ? OR i.model_pattern LIKE ? OR i.sku LIKE ? OR i.specification LIKE ?)";
    $term = "%$q%";
    $params = array_merge($params, [$term, $term, $term, $term, $term]);
}

if ($brandSel !== '') {
    $whereClauses[] = "i.brand = ?";
    $params[] = $brandSel;
}

if ($sizeSel !== '') {
    $whereClauses[] = "i.tire_size = ?";
    $params[] = $sizeSel;
}

if ($patternSel !== '') {
    $whereClauses[] = "(i.model_pattern LIKE ? OR i.specification LIKE ?)";
    $params[] = "%$patternSel%";
    $params[] = "%$patternSel%";
}

if ($priceTierSel === 'under5k') {
    $whereClauses[] = "i.srp_price < 5000";
} elseif ($priceTierSel === '5k_10k') {
    $whereClauses[] = "i.srp_price >= 5000 AND i.srp_price < 10000";
} elseif ($priceTierSel === '10k_15k') {
    $whereClauses[] = "i.srp_price >= 10000 AND i.srp_price < 15000";
} elseif ($priceTierSel === 'above15k') {
    $whereClauses[] = "i.srp_price >= 15000";
}

// Sorting logic
$orderBy = "i.brand ASC, i.tire_size ASC, i.model_pattern ASC";
if ($sortBy === 'price_asc') {
    $orderBy = "i.srp_price ASC, i.brand ASC";
} elseif ($sortBy === 'price_desc') {
    $orderBy = "i.srp_price DESC, i.brand ASC";
} elseif ($sortBy === 'stock_desc') {
    $orderBy = "total_stock DESC, i.srp_price DESC";
} elseif ($sortBy === 'size_asc') {
    $orderBy = "i.tire_size ASC, i.brand ASC";
}

$whereSql = "WHERE " . implode(" AND ", $whereClauses);

// Count Total Matching Items
$stCount = $pdo->prepare("SELECT COUNT(DISTINCT i.id) FROM items i $whereSql");
$stCount->execute($params);
$totalMatching = (int)$stCount->fetchColumn();
$totalPages = max(1, (int)ceil($totalMatching / $perPage));

// Stock Having Clause
$havingSql = "";
if ($stockSel === 'in_stock') {
    $havingSql = "HAVING total_stock > 0";
} elseif ($stockSel === 'out_of_stock') {
    $havingSql = "HAVING total_stock = 0";
}

// Fetch Paginated Tires
$sqlItems = "SELECT i.*, COALESCE(SUM(bi.quantity), 0) AS total_stock
             FROM items i
             $invJoin
             $whereSql
             GROUP BY i.id
             $havingSql
             ORDER BY $orderBy
             LIMIT $perPage OFFSET $offset";
$stItems = $pdo->prepare($sqlItems);
$stItems->execute($params);
$tires = $stItems->fetchAll();

// Filter Dropdown Options
$filterBrands = $pdo->query("SELECT DISTINCT brand, COUNT(*) as cnt FROM items WHERE (category = 'tires' OR category IS NULL OR category = '') GROUP BY brand ORDER BY brand ASC")->fetchAll();
$filterSizes  = $pdo->query("SELECT DISTINCT tire_size, COUNT(*) as cnt FROM items WHERE (category = 'tires' OR category IS NULL OR category = '') GROUP BY tire_size ORDER BY cnt DESC, tire_size ASC LIMIT 25")->fetchAll();

// Quick Overview Stats
$stStats = $pdo->query("
    SELECT 
        COUNT(*) AS total_tires,
        COUNT(CASE WHEN srp_price > 0 THEN 1 END) AS priced_tires,
        MIN(CASE WHEN srp_price > 0 THEN srp_price END) AS min_srp,
        MAX(CASE WHEN srp_price > 0 THEN srp_price END) AS max_srp
    FROM items 
    WHERE (category = 'tires' OR category IS NULL OR category = '')
")->fetch();

// Helper to build URL with query params
function tire_catalog_url(array $overrides = []): string {
    $current = $_GET;
    $current['page'] = 'tire_catalog';
    foreach ($overrides as $k => $v) {
        if ($v === null || $v === '') {
            unset($current[$k]);
        } else {
            $current[$k] = $v;
        }
    }
    return 'index.php?' . http_build_query($current);
}
?>

<div class="welcome" style="margin-bottom: 20px;">
  <div>
    <span class="eyebrow" style="letter-spacing: 1.5px; color: #B8860B; font-weight: 700; font-size: 11px;">
      KM CASTILLO &bull; TIRE CATALOG &amp; PRICE LIST
    </span>
    <h1 style="font-size: 26px; font-weight: 800; color: #0B132B; margin: 4px 0 2px;">Tire Catalog</h1>
    <p style="color: #64748B; font-size: 13.5px; margin: 0;">
      Official customer-facing pricing (SRP), tire tread photos, technical specifications, and real-time stock across <?= h($activeScopeText) ?>
      <?php if ($isAdmin): ?>
        &bull; <span style="color: #0284C7; font-weight: 700;">Admin Mode: You can edit prices, specs &amp; photos.</span>
      <?php endif; ?>
    </p>
  </div>

  <div style="display: flex; align-items: center; gap: 10px; flex-wrap: wrap;">
    <!-- View Mode Switcher -->
    <div style="display: inline-flex; background: #FFFFFF; border: 1px solid #CBD5E1; border-radius: 8px; padding: 2px;">
      <a href="<?= tire_catalog_url(['view' => 'showroom']) ?>" 
         style="padding: 7px 14px; font-size: 12.5px; font-weight: 700; text-decoration: none; border-radius: 6px; <?= $viewMode === 'showroom' ? 'background: #0B132B; color: #FFFFFF;' : 'color: #64748B;' ?>">
        ▦ Showroom Cards
      </a>
      <a href="<?= tire_catalog_url(['view' => 'list']) ?>" 
         style="padding: 7px 14px; font-size: 12.5px; font-weight: 700; text-decoration: none; border-radius: 6px; <?= $viewMode === 'list' ? 'background: #0B132B; color: #FFFFFF;' : 'color: #64748B;' ?>">
        ▤ Price List
      </a>
    </div>
  </div>
</div>

<?php if ($isAdmin): ?>
<!-- Quick Stat Counters (Admin Only) -->
<div class="stats" style="grid-template-columns: repeat(auto-fit, minmax(210px, 1fr)); gap: 14px; margin-bottom: 22px;">
  <div class="stat-card" style="padding: 16px 18px;">
    <span class="stat-icon blue">
      <svg viewBox="0 0 24 24"><path d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm0 18c-4.41 0-8-3.59-8-8s3.59-8 8-8 8 3.59 8 8-3.59 8-8 8z"/></svg>
    </span>
    <small>Registered Tire Models</small>
    <strong style="font-size: 24px;"><?= number_format((int)$stStats['total_tires']) ?></strong>
    <em>Spreadsheet Tire Series</em>
  </div>

  <div class="stat-card" style="padding: 16px 18px;">
    <span class="stat-icon green">
      <svg viewBox="0 0 24 24"><path d="M11.8 10.9c-2.27-.59-3-1.2-3-2.15 0-1.09 1.01-1.85 2.7-1.85 1.78 0 2.44.85 2.5 2.1h2.21c-.07-1.72-1.12-3.3-3.21-3.81V3h-3v2.16c-1.94.42-3.5 1.68-3.5 3.61 0 2.31 1.91 3.46 4.7 4.13 2.5.6 3 1.48 3 2.41 0 .69-.49 1.79-2.7 1.79-2.06 0-2.87-.92-2.98-2.1h-2.2c.12 2.19 1.76 3.42 3.68 3.83V21h3v-2.15c1.95-.37 3.5-1.5 3.5-3.55 0-2.84-2.43-3.81-4.7-4.4z"/></svg>
    </span>
    <small>Priced with SRP</small>
    <strong style="font-size: 24px; color: #10B981;"><?= number_format((int)$stStats['priced_tires']) ?></strong>
    <em>Official Retail Prices Loaded</em>
  </div>

  <div class="stat-card" style="padding: 16px 18px;">
    <span class="stat-icon amber">
      <svg viewBox="0 0 24 24"><path d="M19 3H5c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h14c1.1 0 2-.9 2-2V5c0-1.1-.9-2-2-2zm-5 14H7v-2h7v2zm3-4H7v-2h10v2zm0-4H7V7h10v2z"/></svg>
    </span>
    <small>SRP Retail Range</small>
    <strong style="font-size: 21px; color: #0B132B;">₱<?= number_format((float)$stStats['min_srp']) ?> &ndash; ₱<?= number_format((float)$stStats['max_srp']) ?></strong>
    <em>Philippine Pesos</em>
  </div>

  <div class="stat-card" style="padding: 16px 18px;">
    <span class="stat-icon purple">
      <svg viewBox="0 0 24 24"><path d="M12 7V3H2v18h20V7H12zM6 19H4v-2h2v2zm0-4H4v-2h2v2zm0-4H4V9h2v2zm0-4H4V5h2v2zm4 12H8v-2h2v2zm0-4H8v-2h2v2zm0-4H8V9h2v2zm0-4H8V5h2v2zm10 12h-8v-2h2v-2h-2v-2h2v-2h-2V9h8v10zm-2-8h-2v2h2v-2zm0 4h-2v2h2v-2z"/></svg>
    </span>
    <small>Active Store Scope</small>
    <strong style="font-size: 17px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; display: block;" title="<?= strip_tags($activeScopeText) ?>"><?= $activeScopeText ?></strong>
    <em>Real-time Store Availability</em>
  </div>
</div>
<?php endif; ?>

<!-- Search & Multi-Filter Bar -->
<div class="panel" style="padding: 18px 20px; margin-bottom: 24px; border: 1px solid #E2E8F0; border-radius: 12px; background: #FFFFFF; box-shadow: var(--shadow-sm);">
  <form method="get" id="tireCatalogFilterForm" style="display: flex; flex-direction: column; gap: 14px;">
    <input type="hidden" name="page" value="tire_catalog">
    <input type="hidden" name="view" value="<?= h($viewMode) ?>">

    <!-- Search Input Row -->
    <div style="display: flex; gap: 10px; align-items: center; flex-wrap: wrap;">
      <div style="flex: 1; min-width: 260px; position: relative;">
        <input type="search" name="q" value="<?= h($q) ?>" 
               placeholder="🔍 Search Brand (e.g. Bridgestone, MRF, Westlake), Size (11R22.5, 315/80R22.5), Pattern (Rib, Lug, Mix)..." 
               style="width: 100%; height: 44px; padding: 10px 14px; border: 1.5px solid #CBD5E1; border-radius: 8px; font-size: 14px; box-sizing: border-box;">
      </div>

      <button type="submit" class="btn primary" style="height: 44px; padding: 0 22px; font-size: 14px; font-weight: 700;">
        Filter Catalog
      </button>

      <?php if ($q !== '' || $brandSel !== '' || $sizeSel !== '' || $patternSel !== '' || $priceTierSel !== '' || $stockSel !== '' || $sortBy !== 'brand_asc'): ?>
        <a href="index.php?page=tire_catalog&view=<?= h($viewMode) ?>" class="btn light" style="height: 44px; display: inline-flex; align-items: center; padding: 0 16px; font-size: 13px;">
          Reset Filters
        </a>
      <?php endif; ?>
    </div>

    <!-- Dropdown Filters Row -->
    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 10px;">
      <!-- Brand Dropdown -->
      <div>
        <label style="font-size: 11px; font-weight: 700; color: #64748B; text-transform: uppercase; margin-bottom: 4px; display: block;">Brand / Manufacturer</label>
        <select name="brand" onchange="this.form.submit()" style="width: 100%; height: 38px; border: 1px solid #CBD5E1; border-radius: 6px; padding: 0 10px; font-size: 13px; background: #FFFFFF;">
          <option value="">All Brands (<?= count($filterBrands) ?> Brands)</option>
          <?php foreach ($filterBrands as $fb): ?>
            <option value="<?= h($fb['brand']) ?>" <?= $brandSel === $fb['brand'] ? 'selected' : '' ?>>
              <?= h($fb['brand']) ?> (<?= (int)$fb['cnt'] ?>)
            </option>
          <?php endforeach; ?>
        </select>
      </div>

      <!-- Size Dropdown -->
      <div>
        <label style="font-size: 11px; font-weight: 700; color: #64748B; text-transform: uppercase; margin-bottom: 4px; display: block;">Tire Size / Dimension</label>
        <select name="tire_size" onchange="this.form.submit()" style="width: 100%; height: 38px; border: 1px solid #CBD5E1; border-radius: 6px; padding: 0 10px; font-size: 13px; background: #FFFFFF;">
          <option value="">All Tire Sizes</option>
          <?php foreach ($filterSizes as $fs): ?>
            <option value="<?= h($fs['tire_size']) ?>" <?= $sizeSel === $fs['tire_size'] ? 'selected' : '' ?>>
              <?= h($fs['tire_size']) ?> (<?= (int)$fs['cnt'] ?> models)
            </option>
          <?php endforeach; ?>
        </select>
      </div>

      <!-- Pattern / Service Dropdown -->
      <div>
        <label style="font-size: 11px; font-weight: 700; color: #64748B; text-transform: uppercase; margin-bottom: 4px; display: block;">Tread Pattern</label>
        <select name="pattern" onchange="this.form.submit()" style="width: 100%; height: 38px; border: 1px solid #CBD5E1; border-radius: 6px; padding: 0 10px; font-size: 13px; background: #FFFFFF;">
          <option value="">All Patterns</option>
          <option value="RIB" <?= $patternSel === 'RIB' ? 'selected' : '' ?>>Rib (Highway &amp; Steer)</option>
          <option value="LUG" <?= $patternSel === 'LUG' ? 'selected' : '' ?>>Lug (Traction &amp; Drive)</option>
          <option value="MINING" <?= $patternSel === 'MINING' ? 'selected' : '' ?>>Mining Lug (Extra Deep)</option>
          <option value="MIX" <?= $patternSel === 'MIX' ? 'selected' : '' ?>>Mix (All-Position Service)</option>
          <option value="A/T" <?= $patternSel === 'A/T' ? 'selected' : '' ?>>All-Terrain (A/T)</option>
          <option value="H/T" <?= $patternSel === 'H/T' ? 'selected' : '' ?>>Highway Terrain (H/T)</option>
        </select>
      </div>

      <!-- Price Tier Filter -->
      <div>
        <label style="font-size: 11px; font-weight: 700; color: #64748B; text-transform: uppercase; margin-bottom: 4px; display: block;">Price Range (SRP)</label>
        <select name="price_tier" onchange="this.form.submit()" style="width: 100%; height: 38px; border: 1px solid #CBD5E1; border-radius: 6px; padding: 0 10px; font-size: 13px; background: #FFFFFF;">
          <option value="">All Prices</option>
          <option value="under5k" <?= $priceTierSel === 'under5k' ? 'selected' : '' ?>>Under ₱5,000</option>
          <option value="5k_10k" <?= $priceTierSel === '5k_10k' ? 'selected' : '' ?>>₱5,000 &ndash; ₱10,000</option>
          <option value="10k_15k" <?= $priceTierSel === '10k_15k' ? 'selected' : '' ?>>₱10,000 &ndash; ₱15,000</option>
          <option value="above15k" <?= $priceTierSel === 'above15k' ? 'selected' : '' ?>>₱15,000 and Above</option>
        </select>
      </div>

      <!-- Stock Availability Filter -->
      <div>
        <label style="font-size: 11px; font-weight: 700; color: #64748B; text-transform: uppercase; margin-bottom: 4px; display: block;">Stock Status</label>
        <select name="stock" onchange="this.form.submit()" style="width: 100%; height: 38px; border: 1px solid #CBD5E1; border-radius: 6px; padding: 0 10px; font-size: 13px; background: #FFFFFF;">
          <option value="">All Availability</option>
          <option value="in_stock" <?= $stockSel === 'in_stock' ? 'selected' : '' ?>>✅ In Stock (Physical Available)</option>
          <option value="out_of_stock" <?= $stockSel === 'out_of_stock' ? 'selected' : '' ?>>Out of Stock Only</option>
        </select>
      </div>

      <!-- Sorting Dropdown -->
      <div>
        <label style="font-size: 11px; font-weight: 700; color: #64748B; text-transform: uppercase; margin-bottom: 4px; display: block;">Sort Order</label>
        <select name="sort" onchange="this.form.submit()" style="width: 100%; height: 38px; border: 1px solid #CBD5E1; border-radius: 6px; padding: 0 10px; font-size: 13px; background: #FFFFFF;">
          <option value="brand_asc" <?= $sortBy === 'brand_asc' ? 'selected' : '' ?>>Brand &bull; A &rarr; Z</option>
          <option value="price_asc" <?= $sortBy === 'price_asc' ? 'selected' : '' ?>>Price &bull; Lowest First</option>
          <option value="price_desc" <?= $sortBy === 'price_desc' ? 'selected' : '' ?>>Price &bull; Highest First</option>
          <option value="stock_desc" <?= $sortBy === 'stock_desc' ? 'selected' : '' ?>>Stock &bull; Most Available First</option>
          <option value="size_asc" <?= $sortBy === 'size_asc' ? 'selected' : '' ?>>Tire Size &bull; Ascending</option>
        </select>
      </div>
    </div>
  </form>
</div>

<!-- Results Header & Pagination Summary -->
<div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 16px; flex-wrap: wrap; gap: 10px;">
  <span style="font-size: 14px; font-weight: 700; color: #334155;">
    Showing <b><?= count($tires) ?></b> of <b><?= number_format($totalMatching) ?></b> tire models 
    <?= $q !== '' ? 'matching "<span style="color: #0284C7;">'.h($q).'</span>"' : '' ?>
  </span>

  <?php if ($totalPages > 1): ?>
    <div style="display: flex; align-items: center; gap: 6px;">
      <span style="font-size: 12.5px; color: #64748B; margin-right: 6px;">Page <?= $pageNumber ?> of <?= $totalPages ?></span>
      <?php if ($pageNumber > 1): ?>
        <a href="<?= tire_catalog_url(['p' => $pageNumber - 1]) ?>" class="btn light" style="padding: 5px 12px; font-size: 12px;">&laquo; Prev</a>
      <?php endif; ?>
      <?php if ($pageNumber < $totalPages): ?>
        <a href="<?= tire_catalog_url(['p' => $pageNumber + 1]) ?>" class="btn light" style="padding: 5px 12px; font-size: 12px;">Next &raquo;</a>
      <?php endif; ?>
    </div>
  <?php endif; ?>
</div>

<?php if (empty($tires)): ?>
  <div class="panel" style="text-align: center; padding: 48px 20px; background: #FFFFFF; border-radius: 12px; border: 1px dashed #CBD5E1;">
    <div style="font-size: 42px; margin-bottom: 12px;">🛞</div>
    <h3 style="color: #0B132B; margin-bottom: 6px;">No tire models found matching your criteria</h3>
    <p style="color: #64748B; font-size: 13.5px; max-width: 500px; margin: 0 auto 16px;">
      Try clearing some filters or searching for common tire sizes like 11R22.5, 315/80R22.5, 750X16, or brands like Bridgestone, MRF, Westlake.
    </p>
    <a href="index.php?page=tire_catalog" class="btn primary">Clear All Filters</a>
  </div>
<?php elseif ($viewMode === 'list'): ?>
  <!-- ======================================================================
       VIEW MODE: TABLE / PRICE LIST
       ====================================================================== -->
  <div class="panel" style="padding: 0; overflow: hidden; border-radius: 12px; border: 1px solid #E2E8F0; background: #FFFFFF; box-shadow: var(--shadow-sm); margin-bottom: 24px;">
    <div class="table-wrap" style="overflow-x: auto;">
      <table>
        <thead>
          <tr>
            <th style="width: 60px;">Photo</th>
            <th>Brand</th>
            <th>Size / Dimension</th>
            <th>Model &amp; Tread Pattern</th>
            <th>Specification</th>
            <th style="text-align: right;">Retail SRP</th>
            <?php if ($isAdmin): ?>
              <th style="text-align: right; color: #64748B;">Dealer Net</th>
            <?php endif; ?>
            <th style="text-align: center;">Availability</th>
            <th style="text-align: center; width: 140px;">Actions</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($tires as $t): 
            $srp = (float)($t['srp_price'] ?? 0);
            $dealer = (float)($t['dealer_price'] ?? 0);
            $qty = (int)($t['total_stock'] ?? 0);
            $img = !empty($t['image_url']) ? $t['image_url'] : '';
          ?>
            <tr id="row-tire-<?= (int)$t['id'] ?>">
              <td>
                <div style="width: 44px; height: 44px; background: #F8FAFC; border: 1px solid #E2E8F0; border-radius: 8px; display: flex; align-items: center; justify-content: center; overflow: hidden;">
                  <?php if ($img): ?>
                    <img src="<?= h($img) ?>" alt="<?= h($t['brand']) ?>" style="max-width: 100%; max-height: 100%; object-fit: contain;">
                  <?php else: ?>
                    <svg viewBox="0 0 24 24" style="width: 26px; height: 26px; fill: #64748B;"><path d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm0 18c-4.41 0-8-3.59-8-8s3.59-8 8-8 8 3.59 8 8-3.59 8-8 8zm0-13c-2.76 0-5 2.24-5 5s2.24 5 5 5 5-2.24 5-5-2.24-5-5-5zm0 7c-1.1 0-2-.9-2-2s.9-2 2-2 2 .9 2 2-.9 2-2 2z"/></svg>
                  <?php endif; ?>
                </div>
              </td>
              <td>
                <span class="pill" style="font-size: 11px; font-weight: 800; background: #0B132B; color: #FFFFFF; padding: 2px 7px;">
                  <?= h($t['brand']) ?>
                </span>
              </td>
              <td>
                <strong style="font-size: 14.5px; color: #0B132B; font-family: var(--font-heading);"><?= h($t['tire_size']) ?></strong>
              </td>
              <td>
                <span style="font-size: 13.5px; font-weight: 700; color: #1E293B; display: block;"><?= h($t['model_pattern']) ?></span>
                <small style="color: #64748B; font-size: 11px; font-family: monospace;"><?= h($t['sku']) ?></small>
              </td>
              <td>
                <span style="font-size: 12px; color: #475569;"><?= h($t['specification'] ?: 'Commercial Highway & All-Position') ?></span>
              </td>
              <td style="text-align: right;">
                <?php if ($srp > 0): ?>
                  <strong style="font-size: 16px; color: #059669; font-weight: 800;">₱<?= number_format($srp, 2) ?></strong>
                <?php else: ?>
                  <span style="color: #94A3B8; font-size: 12px; font-style: italic;">Call for Quote</span>
                <?php endif; ?>
              </td>
              <?php if ($isAdmin): ?>
                <td style="text-align: right;">
                  <?php if ($dealer > 0): ?>
                    <span style="font-size: 13px; color: #64748B; font-weight: 600;">₱<?= number_format($dealer, 2) ?></span>
                  <?php else: ?>
                    <span style="color: #CBD5E1;">&mdash;</span>
                  <?php endif; ?>
                </td>
              <?php endif; ?>
              <td style="text-align: center;">
                <?php if ($qty > 0): ?>
                  <span class="pill green" style="font-size: 11.5px; font-weight: 700; padding: 3px 8px;">
                    ● <?= number_format($qty) ?> pcs in stock
                  </span>
                <?php else: ?>
                  <span class="pill gray" style="font-size: 11px; color: #94A3B8; padding: 2px 6px;">
                    ○ Out of stock
                  </span>
                <?php endif; ?>
              </td>
              <td style="text-align: center;">
                <div style="display: flex; align-items: center; justify-content: center; gap: 6px;">
                  <button type="button" class="btn light" onclick='openCustomerModal(<?= json_encode($t) ?>, <?= $qty ?>)' style="padding: 5px 9px; font-size: 11.5px; font-weight: 700;" title="View tire details">
                    👀 View
                  </button>
                  <?php if ($isAdmin): ?>
                    <button type="button" class="btn light" onclick='openEditModal(<?= json_encode($t) ?>)' style="padding: 5px 8px; font-size: 11.5px; color: #0284C7;" title="Edit price & photo">
                      ✏️
                    </button>
                  <?php endif; ?>
                </div>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
<?php else: ?>
  <!-- ======================================================================
       VIEW MODE: SHOWROOM CARDS (GRID VIEW - CUSTOMER PRESENTATION)
       ====================================================================== -->
  <div style="display: grid; grid-template-columns: repeat(auto-fill, minmax(285px, 1fr)); gap: 20px; margin-bottom: 28px;">
    <?php foreach ($tires as $t): 
      $srp = (float)($t['srp_price'] ?? 0);
      $dealer = (float)($t['dealer_price'] ?? 0);
      $qty = (int)($t['total_stock'] ?? 0);
      $img = !empty($t['image_url']) ? $t['image_url'] : '';
      $spec = $t['specification'] ?: 'Commercial Heavy-Duty All-Position Service';
    ?>
      <div class="panel tire-card" id="card-tire-<?= (int)$t['id'] ?>" style="padding: 0; overflow: hidden; border-radius: 14px; border: 1px solid #E2E8F0; background: #FFFFFF; display: flex; flex-direction: column; box-shadow: 0 2px 5px rgba(0,0,0,0.04); transition: transform 0.2s ease, box-shadow 0.2s ease;">
        
        <!-- Photo Container -->
        <div style="height: 180px; width: 100%; background: radial-gradient(circle, #F8FAFC 0%, #EDF2F7 100%); display: flex; align-items: center; justify-content: center; position: relative; border-bottom: 1px solid #F1F5F9; padding: 12px; box-sizing: border-box; cursor: pointer;"
             onclick='openCustomerModal(<?= json_encode($t) ?>, <?= $qty ?>)'
             title="Click to view customer presentation">
          
          <?php if ($img): ?>
            <img src="<?= h($img) ?>" alt="<?= h($t['brand'].' '.$t['tire_size']) ?>" style="max-height: 100%; max-width: 100%; object-fit: contain; filter: drop-shadow(0 4px 6px rgba(0,0,0,0.12)); transition: transform 0.25s ease;">
          <?php else: ?>
            <!-- Vector Realistic Tire Graphic Placeholder -->
            <div style="display: flex; flex-direction: column; align-items: center; justify-content: center; text-align: center;">
              <svg viewBox="0 0 100 100" style="width: 90px; height: 90px;">
                <!-- Outer Tire Tread Ring -->
                <circle cx="50" cy="50" r="46" fill="#1E293B" stroke="#0F172A" stroke-width="4"/>
                <circle cx="50" cy="50" r="38" fill="#334155"/>
                <!-- Tread Notches -->
                <?php for ($deg = 0; $deg < 360; $deg += 24): ?>
                  <line x1="50" y1="5" x2="50" y2="12" stroke="#0B132B" stroke-width="2.5" transform="rotate(<?= $deg ?>, 50, 50)"/>
                  <line x1="50" y1="88" x2="50" y2="95" stroke="#0B132B" stroke-width="2.5" transform="rotate(<?= $deg ?>, 50, 50)"/>
                <?php endfor; ?>
                <!-- Rim Inner Wall -->
                <circle cx="50" cy="50" r="28" fill="#E2E8F0" stroke="#94A3B8" stroke-width="2"/>
                <circle cx="50" cy="50" r="18" fill="#0B132B"/>
                <circle cx="50" cy="50" r="7" fill="#C5A059"/>
              </svg>
              <span style="font-size: 11px; font-weight: 800; color: #64748B; letter-spacing: 0.5px; margin-top: 4px;">
                <?= h($t['brand']) ?> &bull; <?= h($t['tire_size']) ?>
              </span>
            </div>
          <?php endif; ?>

          <!-- Brand Watermark Badge -->
          <div style="position: absolute; top: 10px; left: 10px; background: rgba(11, 19, 43, 0.9); backdrop-filter: blur(4px); color: #FFFFFF; font-size: 10.5px; font-weight: 800; padding: 3px 8px; border-radius: 6px; letter-spacing: 0.5px; box-shadow: 0 1px 3px rgba(0,0,0,0.15);">
            <?= h($t['brand']) ?>
          </div>

          <!-- Stock Pill Badge -->
          <div style="position: absolute; bottom: 10px; right: 10px;">
            <?php if ($qty > 0): ?>
              <span style="background: #10B981; color: #FFFFFF; font-size: 10.5px; font-weight: 800; padding: 3px 8px; border-radius: 6px; box-shadow: 0 1px 3px rgba(0,0,0,0.15);">
                ● <?= number_format($qty) ?> in stock
              </span>
            <?php else: ?>
              <span style="background: rgba(148, 163, 184, 0.85); color: #FFFFFF; font-size: 10px; font-weight: 700; padding: 2px 6px; border-radius: 5px;">
                ○ Out of stock
              </span>
            <?php endif; ?>
          </div>
        </div>

        <!-- Card Body Content -->
        <div style="padding: 16px 18px; flex: 1; display: flex; flex-direction: column; justify-content: space-between;">
          <div>
            <div style="display: flex; justify-content: space-between; align-items: baseline; margin-bottom: 4px;">
              <h3 style="font-size: 19px; font-weight: 800; color: #0B132B; margin: 0; font-family: var(--font-heading);"><?= h($t['tire_size']) ?></h3>
              <span style="font-size: 11px; color: #64748B; font-weight: 600; text-transform: uppercase;">
                <?= h($t['unit'] ?: 'pcs') ?>
              </span>
            </div>

            <h4 style="font-size: 14.5px; font-weight: 700; color: #1E293B; margin: 0 0 6px; line-height: 1.35; min-height: 38px;">
              <?= h($t['model_pattern']) ?>
            </h4>

            <p style="font-size: 12px; color: #64748B; margin: 0 0 12px; line-height: 1.4; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden;" title="<?= h($spec) ?>">
              <?= h($spec) ?>
            </p>
          </div>

          <!-- Price & Action Section -->
          <div style="border-top: 1px dashed #E2E8F0; padding-top: 12px; margin-top: 4px;">
            <div style="display: flex; justify-content: space-between; align-items: flex-end; margin-bottom: 12px;">
              <div>
                <small style="display: block; font-size: 10px; font-weight: 800; color: #64748B; text-transform: uppercase; letter-spacing: 0.5px;">Customer Price (SRP)</small>
                <?php if ($srp > 0): ?>
                  <span style="font-size: 21px; font-weight: 800; color: #059669; font-family: var(--font-heading); line-height: 1;">
                    ₱<?= number_format($srp, 2) ?>
                  </span>
                <?php else: ?>
                  <span style="font-size: 15px; font-weight: 700; color: #94A3B8; font-style: italic;">Inquire for Price</span>
                <?php endif; ?>
              </div>

              <?php if ($isAdmin && $dealer > 0): ?>
                <div style="text-align: right;">
                  <small style="display: block; font-size: 9.5px; color: #94A3B8; text-transform: uppercase;">Dealer Net</small>
                  <span style="font-size: 12.5px; font-weight: 700; color: #475569;">₱<?= number_format($dealer, 2) ?></span>
                </div>
              <?php endif; ?>
            </div>

            <!-- Card Buttons -->
            <div style="display: flex; gap: 8px;">
              <button type="button" 
                      class="btn primary" 
                      onclick='openCustomerModal(<?= json_encode($t) ?>, <?= $qty ?>)'
                      style="flex: 1; padding: 8px 10px; font-size: 12.5px; font-weight: 700; justify-content: center; display: inline-flex; align-items: center; gap: 6px;">
                <span>👀 View Details</span>
              </button>

              <?php if ($isAdmin): ?>
                <button type="button" 
                        class="btn light" 
                        onclick='openEditModal(<?= json_encode($t) ?>)'
                        style="padding: 8px 12px; font-size: 12.5px; font-weight: 700;"
                        title="Edit Retail Price & Photo">
                  ✏️ Edit
                </button>
              <?php endif; ?>
            </div>
          </div>
        </div>
      </div>
    <?php endforeach; ?>
  </div>
<?php endif; ?>

<!-- Bottom Pagination Bar -->
<?php if ($totalPages > 1): ?>
  <div style="display: flex; justify-content: center; align-items: center; gap: 8px; margin: 30px 0 20px; flex-wrap: wrap;">
    <?php if ($pageNumber > 1): ?>
      <a href="<?= tire_catalog_url(['p' => 1]) ?>" class="btn light" style="padding: 8px 14px; font-size: 13px;">&laquo; First</a>
      <a href="<?= tire_catalog_url(['p' => $pageNumber - 1]) ?>" class="btn light" style="padding: 8px 14px; font-size: 13px;">Prev</a>
    <?php endif; ?>

    <span style="padding: 8px 16px; background: #0B132B; color: #FFFFFF; border-radius: 8px; font-size: 13px; font-weight: 700;">
      Page <?= $pageNumber ?> of <?= $totalPages ?>
    </span>

    <?php if ($pageNumber < $totalPages): ?>
      <a href="<?= tire_catalog_url(['p' => $pageNumber + 1]) ?>" class="btn light" style="padding: 8px 14px; font-size: 13px;">Next</a>
      <a href="<?= tire_catalog_url(['p' => $totalPages]) ?>" class="btn light" style="padding: 8px 14px; font-size: 13px;">Last &raquo;</a>
    <?php endif; ?>
  </div>
<?php endif; ?>

<!-- ======================================================================
     MODAL 1: CUSTOMER PRESENTATION SHOWROOM MODAL
     ====================================================================== -->
<div id="customerShowModal" style="display: none; position: fixed; inset: 0; z-index: 99999; background: rgba(11, 19, 43, 0.85); backdrop-filter: blur(6px); align-items: center; justify-content: center; padding: 16px;">
  <div style="background: #FFFFFF; width: 100%; max-width: 680px; border-radius: 16px; overflow: hidden; box-shadow: 0 20px 40px rgba(0,0,0,0.3); max-height: 90vh; display: flex; flex-direction: column; animation: modalFadeIn 0.2s ease;">
    
    <!-- Modal Top Bar -->
    <div style="background: #0B132B; padding: 16px 22px; display: flex; justify-content: space-between; align-items: center; color: #FFFFFF;">
      <div style="display: flex; align-items: center; gap: 10px;">
        <span class="pill" id="custBrandBadge" style="background: #C5A059; color: #0B132B; font-weight: 800; font-size: 12px; padding: 3px 9px;">
          BRAND
        </span>
        <span style="font-size: 13px; color: #CBD5E1; font-weight: 600;">Official Product Specification &amp; Pricing</span>
      </div>
      <button type="button" onclick="closeCustomerModal()" style="background: transparent; border: none; color: #CBD5E1; font-size: 22px; cursor: pointer; line-height: 1; padding: 0 6px;">
        &times;
      </button>
    </div>

    <!-- Modal Content -->
    <div style="padding: 24px; overflow-y: auto; flex: 1;">
      <!-- Big Image Display -->
      <div style="height: 240px; background: radial-gradient(circle, #F8FAFC 0%, #E2E8F0 100%); border-radius: 12px; display: flex; align-items: center; justify-content: center; padding: 16px; margin-bottom: 20px; border: 1px solid #E2E8F0;" id="custImageContainer">
        <!-- Injected dynamically via JS -->
      </div>

      <!-- Headline Info -->
      <div style="display: flex; justify-content: space-between; align-items: flex-start; gap: 14px; margin-bottom: 14px; flex-wrap: wrap;">
        <div>
          <h2 id="custSize" style="font-size: 28px; font-weight: 800; color: #0B132B; margin: 0; font-family: var(--font-heading);">
            11R22.5
          </h2>
          <h3 id="custPattern" style="font-size: 17px; font-weight: 700; color: #334155; margin: 4px 0 0;">
            Model Pattern
          </h3>
        </div>

        <div style="text-align: right;">
          <small style="font-size: 11px; font-weight: 800; color: #64748B; text-transform: uppercase; letter-spacing: 0.5px; display: block;">Suggested Retail Price (SRP)</small>
          <span id="custSrp" style="font-size: 30px; font-weight: 800; color: #059669; font-family: var(--font-heading); line-height: 1.1;">
            ₱0.00
          </span>
        </div>
      </div>

      <!-- Technical Specifications List -->
      <div style="background: #F8FAFC; border: 1px solid #E2E8F0; border-radius: 10px; padding: 16px; margin-bottom: 20px;">
        <h4 style="margin: 0 0 10px; font-size: 13.5px; color: #0B132B; font-weight: 800; text-transform: uppercase; letter-spacing: 0.5px;">Technical Details</h4>
        <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 10px; font-size: 13.5px;">
          <div><span style="color: #64748B;">Category:</span> <b id="custCategory">Commercial Tire</b></div>
          <div><span style="color: #64748B;">Unit:</span> <b id="custUnit">Piece (pcs)</b></div>
          <div style="grid-column: 1 / -1;"><span style="color: #64748B;">Application / Specs:</span> <b id="custSpec">All-Position Heavy Service</b></div>
        </div>
      </div>

      <!-- Store Availability Badge -->
      <div id="custStockBox" style="background: #ECFDF5; border: 1px solid #A7F3D0; border-radius: 10px; padding: 14px 18px; display: flex; align-items: center; justify-content: space-between; gap: 12px;">
        <div style="display: flex; align-items: center; gap: 10px;">
          <span style="font-size: 20px;">🏬</span>
          <div>
            <b id="custStockText" style="color: #065F46; font-size: 14.5px; display: block;">In Stock Available</b>
            <small style="color: #047857; font-size: 12px;">Physical inventory at <?= h($activeScopeText) ?></small>
          </div>
        </div>
        <strong id="custStockQty" style="font-size: 20px; color: #065F46; font-family: var(--font-heading);">24 pcs</strong>
      </div>
    </div>

    <!-- Modal Footer Actions -->
    <div style="background: #F8FAFC; border-top: 1px solid #E2E8F0; padding: 14px 22px; display: flex; justify-content: flex-end; align-items: center;">
      <button type="button" onclick="closeCustomerModal()" class="btn primary" style="padding: 10px 24px; font-size: 13.5px; font-weight: 700;">
        Close Showroom
      </button>
    </div>
  </div>
</div>

<!-- ======================================================================
     MODAL 2: ADMIN EDIT PRICE & PHOTO MODAL
     ====================================================================== -->
<?php if ($isAdmin): ?>
<div id="adminEditTireModal" style="display: none; position: fixed; inset: 0; z-index: 99999; background: rgba(11, 19, 43, 0.8); backdrop-filter: blur(5px); align-items: center; justify-content: center; padding: 16px;">
  <div style="background: #FFFFFF; width: 100%; max-width: 580px; border-radius: 14px; overflow: hidden; box-shadow: 0 20px 40px rgba(0,0,0,0.35); max-height: 92vh; display: flex; flex-direction: column;">
    
    <div style="background: #0B132B; padding: 16px 20px; display: flex; justify-content: space-between; align-items: center; color: #FFFFFF;">
      <div>
        <h3 style="margin: 0; font-size: 16.5px; color: #FFFFFF; font-weight: 800;">Edit Tire Price &amp; Showroom Photo</h3>
        <small id="editModalSub" style="color: #C5A059; font-size: 12px; font-weight: 600;">Update product details</small>
      </div>
      <button type="button" onclick="closeEditModal()" style="background: transparent; border: none; color: #CBD5E1; font-size: 22px; cursor: pointer;">&times;</button>
    </div>

    <form method="post" action="index.php" enctype="multipart/form-data" id="editTireForm" style="display: flex; flex-direction: column; flex: 1; overflow: hidden;">
      <input type="hidden" name="action" value="save_tire_catalog">
      <input type="hidden" name="item_id" id="edit_item_id" value="">
      <input type="hidden" name="return_query" value="<?= h($_SERVER['QUERY_STRING'] ?? '') ?>">
      <input type="hidden" name="is_ajax" value="1">

      <div style="padding: 20px; overflow-y: auto; flex: 1; display: flex; flex-direction: column; gap: 14px;">
        
        <!-- Pricing Inputs -->
        <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 12px;">
          <div>
            <label style="font-size: 12px; font-weight: 700; color: #0B132B; display: block; margin-bottom: 5px;">
              Retail SRP Price (₱) <span style="color: #E11D48;">*</span>
            </label>
            <div style="position: relative;">
              <span style="position: absolute; left: 12px; top: 10px; font-weight: 800; color: #059669; font-size: 15px;">₱</span>
              <input type="number" step="0.01" min="0" name="srp_price" id="edit_srp_price" required 
                     style="width: 100%; height: 42px; padding: 8px 12px 8px 28px; border: 1.5px solid #CBD5E1; border-radius: 8px; font-size: 15px; font-weight: 700; color: #059669; box-sizing: border-box;">
            </div>
            <small style="color: #64748B; font-size: 11px;">Official price shown to customers</small>
          </div>

          <div>
            <label style="font-size: 12px; font-weight: 700; color: #0B132B; display: block; margin-bottom: 5px;">
              Dealer / Wholesale Net (₱)
            </label>
            <div style="position: relative;">
              <span style="position: absolute; left: 12px; top: 10px; font-weight: 800; color: #64748B; font-size: 15px;">₱</span>
              <input type="number" step="0.01" min="0" name="dealer_price" id="edit_dealer_price" 
                     style="width: 100%; height: 42px; padding: 8px 12px 8px 28px; border: 1px solid #CBD5E1; border-radius: 8px; font-size: 14.5px; font-weight: 600; color: #334155; box-sizing: border-box;">
            </div>
            <small style="color: #64748B; font-size: 11px;">Wholesale / dealer cost (internal)</small>
          </div>
        </div>

        <!-- Tire Image Upload -->
        <div>
          <label style="font-size: 12px; font-weight: 700; color: #0B132B; display: block; margin-bottom: 5px;">
            Upload Tire Photo (For Staff Showroom Presentation)
          </label>
          <div style="border: 2px dashed #CBD5E1; border-radius: 10px; padding: 14px; text-align: center; background: #F8FAFC;">
            <input type="file" name="image_file" id="edit_image_file" accept="image/png, image/jpeg, image/webp" onchange="previewUploadImage(event)" style="font-size: 13px;">
            <div id="imageUploadPreview" style="margin-top: 10px; display: none;">
              <img id="previewImgTag" src="" alt="Preview" style="max-height: 100px; border-radius: 6px; border: 1px solid #E2E8F0;">
            </div>
            <small style="display: block; color: #64748B; font-size: 11px; margin-top: 6px;">Supported: JPG, PNG, WEBP (Max 10MB)</small>
          </div>
        </div>

        <!-- Optional Image URL -->
        <div>
          <label style="font-size: 12px; font-weight: 700; color: #0B132B; display: block; margin-bottom: 5px;">
            Or Direct Image URL / Web Link
          </label>
          <input type="text" name="image_url" id="edit_image_url" placeholder="https://example.com/tire.jpg or uploads/products/..." 
                 style="width: 100%; height: 38px; padding: 6px 12px; border: 1px solid #CBD5E1; border-radius: 8px; font-size: 13px; box-sizing: border-box;">
        </div>

        <!-- Technical Specification / Description -->
        <div>
          <label style="font-size: 12px; font-weight: 700; color: #0B132B; display: block; margin-bottom: 5px;">
            Tire Specifications, Ply Rating &amp; Pattern Details
          </label>
          <textarea name="specification" id="edit_specification" rows="3" 
                    placeholder="e.g. 18PR Ply Rating, All-Position Mixed Service, Heavy duty steer and drive axle for regional delivery trucks." 
                    style="width: 100%; padding: 10px 12px; border: 1px solid #CBD5E1; border-radius: 8px; font-size: 13px; box-sizing: border-box; resize: vertical;"></textarea>
        </div>
      </div>

      <div style="background: #F8FAFC; border-top: 1px solid #E2E8F0; padding: 14px 20px; display: flex; justify-content: flex-end; gap: 10px;">
        <button type="button" onclick="closeEditModal()" class="btn light" style="padding: 10px 18px; font-size: 13px;">Cancel</button>
        <button type="submit" id="btnSaveTireModal" class="btn primary" style="padding: 10px 24px; font-size: 13px; font-weight: 700;">
          Save Price &amp; Photo
        </button>
      </div>
    </form>
  </div>
</div>
<?php endif; ?>

<style>
@keyframes modalFadeIn {
  from { opacity: 0; transform: scale(0.96); }
  to { opacity: 1; transform: scale(1); }
}
.tire-card:hover {
  transform: translateY(-4px);
  box-shadow: 0 10px 25px rgba(0,0,0,0.08) !important;
  border-color: #CBD5E1 !important;
}
@media print {
  .sidebar, .topbar, .welcome button, .welcome a, #tireCatalogFilterForm, .stat-card, footer {
    display: none !important;
  }
  .main { margin: 0 !important; width: 100% !important; }
  .content { padding: 0 !important; }
}
</style>

<script>
// Customer Showroom Modal Logic
function openCustomerModal(tire, stockQty) {
  var srp = parseFloat(tire.srp_price || 0);
  var srpFmt = srp > 0 ? '₱' + srp.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) : 'Inquire for Quote';

  document.getElementById('custBrandBadge').textContent = tire.brand || 'TIRE';
  document.getElementById('custSize').textContent = tire.tire_size || '';
  document.getElementById('custPattern').textContent = tire.model_pattern || '';
  document.getElementById('custSrp').textContent = srpFmt;
  document.getElementById('custCategory').textContent = (tire.category || 'Tires').toUpperCase();
  document.getElementById('custUnit').textContent = tire.unit || 'pcs';
  document.getElementById('custSpec').textContent = tire.specification || 'Commercial Heavy-Duty Service Tire';

  var imgContainer = document.getElementById('custImageContainer');
  if (tire.image_url) {
    imgContainer.innerHTML = '<img src="' + escapeHtml(tire.image_url) + '" alt="' + escapeHtml(tire.brand) + '" style="max-height: 100%; max-width: 100%; object-fit: contain; filter: drop-shadow(0 8px 16px rgba(0,0,0,0.15));">';
  } else {
    imgContainer.innerHTML = '<div style="text-align: center;"><svg viewBox="0 0 100 100" style="width: 110px; height: 110px;"><circle cx="50" cy="50" r="46" fill="#1E293B" stroke="#0F172A" stroke-width="4"/><circle cx="50" cy="50" r="38" fill="#334155"/><circle cx="50" cy="50" r="28" fill="#E2E8F0" stroke="#94A3B8" stroke-width="2"/><circle cx="50" cy="50" r="18" fill="#0B132B"/><circle cx="50" cy="50" r="7" fill="#C5A059"/></svg><span style="font-size: 13px; font-weight: 800; color: #475569; display: block; margin-top: 6px;">' + escapeHtml(tire.brand) + ' &bull; ' + escapeHtml(tire.tire_size) + '</span></div>';
  }

  var stockBox = document.getElementById('custStockBox');
  var stockText = document.getElementById('custStockText');
  var stockQtyEl = document.getElementById('custStockQty');

  if (stockQty > 0) {
    stockBox.style.background = '#ECFDF5';
    stockBox.style.borderColor = '#A7F3D0';
    stockText.style.color = '#065F46';
    stockText.textContent = '✅ Available in Stock';
    stockQtyEl.style.color = '#065F46';
    stockQtyEl.textContent = stockQty.toLocaleString() + ' pcs';
  } else {
    stockBox.style.background = '#F8FAFC';
    stockBox.style.borderColor = '#E2E8F0';
    stockText.style.color = '#64748B';
    stockText.textContent = '○ Currently Out of Physical Stock';
    stockQtyEl.style.color = '#94A3B8';
    stockQtyEl.textContent = '0 pcs';
  }

  var modal = document.getElementById('customerShowModal');
  modal.style.display = 'flex';
}

function closeCustomerModal() {
  document.getElementById('customerShowModal').style.display = 'none';
}

// Admin Edit Modal Logic
function openEditModal(tire) {
  document.getElementById('edit_item_id').value = tire.id;
  document.getElementById('editModalSub').textContent = tire.brand + ' • ' + tire.tire_size + ' (' + tire.model_pattern + ')';
  document.getElementById('edit_srp_price').value = tire.srp_price ? parseFloat(tire.srp_price) : '';
  document.getElementById('edit_dealer_price').value = tire.dealer_price ? parseFloat(tire.dealer_price) : '';
  document.getElementById('edit_image_url').value = tire.image_url || '';
  document.getElementById('edit_specification').value = tire.specification || '';

  // Reset file input & preview
  document.getElementById('edit_image_file').value = '';
  var prevTag = document.getElementById('previewImgTag');
  var prevWrap = document.getElementById('imageUploadPreview');
  if (tire.image_url) {
    prevTag.src = tire.image_url;
    prevWrap.style.display = 'block';
  } else {
    prevTag.src = '';
    prevWrap.style.display = 'none';
  }

  document.getElementById('adminEditTireModal').style.display = 'flex';
}

function closeEditModal() {
  document.getElementById('adminEditTireModal').style.display = 'none';
}

function previewUploadImage(e) {
  var file = e.target.files[0];
  if (file) {
    var reader = new FileReader();
    reader.onload = function(evt) {
      document.getElementById('previewImgTag').src = evt.target.result;
      document.getElementById('imageUploadPreview').style.display = 'block';
    };
    reader.readAsDataURL(file);
  }
}

// Handle AJAX submission of Price & Photo
document.addEventListener('DOMContentLoaded', function() {
  var form = document.getElementById('editTireForm');
  if (form) {
    form.addEventListener('submit', function(e) {
      e.preventDefault();
      var btn = document.getElementById('btnSaveTireModal');
      var originalBtnText = btn.textContent;
      btn.disabled = true;
      btn.textContent = 'Saving Changes...';

      var fd = new FormData(form);

      fetch('index.php', {
        method: 'POST',
        headers: {
          'X-Requested-With': 'XMLHttpRequest'
        },
        body: fd
      })
      .then(function(res) {
        return res.json();
      })
      .then(function(json) {
        btn.disabled = false;
        btn.textContent = originalBtnText;

        if (json.success) {
          closeEditModal();
          alert('✅ ' + json.message);
          window.location.reload();
        } else {
          alert('Error: ' + (json.message || 'Failed to update tire product.'));
        }
      })
      .catch(function(err) {
        // Fallback to normal form submit if fetch fails
        form.submit();
      });
    });
  }

  // Close modals on Escape key
  document.addEventListener('keydown', function(evt) {
    if (evt.key === 'Escape') {
      closeCustomerModal();
      closeEditModal();
    }
  });
});

function escapeHtml(text) {
  var div = document.createElement('div');
  div.appendChild(document.createTextNode(text || ''));
  return div.innerHTML;
}
</script>
