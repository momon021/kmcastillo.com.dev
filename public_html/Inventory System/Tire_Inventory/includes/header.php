<?php 
if (!function_exists('user_can')) {
    function user_can(string $permKey): bool { return true; }
}
if (!function_exists('is_branch_allowed')) {
    function is_branch_allowed(PDO $pdo, int $branchId): bool {
        if ($branchId <= 0) return false;
        if (is_admin()) return true;
        $u = current_user();
        if (!empty($u['branch_id'])) return (int)$u['branch_id'] === $branchId;
        if (!empty($u['company_id'])) {
            $st = $pdo->prepare('SELECT company_id FROM branches WHERE id = ?');
            $st->execute([$branchId]);
            return (int)$st->fetchColumn() === (int)$u['company_id'];
        }
        return false;
    }
}
$page = $_GET['page'] ?? 'dashboard'; 
$u = current_user();
$isAdmin = is_admin();
$pdo = db();
$tireSettings = function_exists('get_tire_settings') ? get_tire_settings($pdo) : [
    'system_brand_name' => 'KM Castillo',
    'system_subtitle'   => 'Tire Inventory System',
];

// Detect Standalone Android APK or PWA install mode
if (isset($_GET['app']) || (isset($_SERVER['HTTP_USER_AGENT']) && (strpos($_SERVER['HTTP_USER_AGENT'], 'KMCInventoryApp') !== false || strpos($_SERVER['HTTP_USER_AGENT'], 'KMTireApp') !== false))) {
    $_SESSION['is_standalone_app'] = true;
}
$isStandaloneApp = !empty($_SESSION['is_standalone_app']);

// Fetch Pending Transfers count (Incoming transfers for Staff's company/branch, or all in-transit for Admin)
$pendingTransfersCount = 0;
try {
    if ($isAdmin && empty($u['company_id'])) {
        $pendingTransfersCount = (int)$pdo->query("SELECT COUNT(*) FROM transfers WHERE status = 'In Transit'")->fetchColumn();
    } elseif (!empty($u['branch_id'])) {
        $st = $pdo->prepare("SELECT COUNT(*) FROM transfers WHERE to_branch_id = ? AND status = 'In Transit'");
        $st->execute([(int)$u['branch_id']]);
        $pendingTransfersCount = (int)$st->fetchColumn();
    } elseif (!empty($u['company_id'])) {
        $st = $pdo->prepare("SELECT COUNT(*) FROM transfers t JOIN branches b ON b.id = t.to_branch_id WHERE b.company_id = ? AND t.status = 'In Transit'");
        $st->execute([(int)$u['company_id']]);
        $pendingTransfersCount = (int)$st->fetchColumn();
    }
} catch (Throwable $e) {}

// Fetch Pending Adjustments count (Scoped per company for Staff/Company Admin, or all for Global Admin)
$pendingAdjustmentsCount = 0;
try {
    if ($isAdmin && empty($u['company_id'])) {
        $pendingAdjustmentsCount = (int)$pdo->query("SELECT COUNT(*) FROM stock_adjustments WHERE status = 'Pending'")->fetchColumn();
    } elseif (!empty($u['branch_id'])) {
        $stA = $pdo->prepare("SELECT COUNT(*) FROM stock_adjustments WHERE branch_id = ? AND status = 'Pending'");
        $stA->execute([(int)$u['branch_id']]);
        $pendingAdjustmentsCount = (int)$stA->fetchColumn();
    } elseif (!empty($u['company_id'])) {
        $stA = $pdo->prepare("SELECT COUNT(*) FROM stock_adjustments sa JOIN branches b ON b.id = sa.branch_id WHERE b.company_id = ? AND sa.status = 'Pending'");
        $stA->execute([(int)$u['company_id']]);
        $pendingAdjustmentsCount = (int)$stA->fetchColumn();
    }
} catch (Throwable $e) {}

// Fetch Companies & Branches for Admin or Company-Wide Staff Filter Selector
$allCompanies = [];
$allBranches = [];
$staffCompanyBranches = [];
$isCompanyWideStaff = (!$isAdmin && !empty($u['company_id']) && empty($u['branch_id']));

if ($isAdmin) {
    try {
        $allCompanies = $pdo->query("SELECT id, code, name, logo FROM companies ORDER BY name")->fetchAll();
        $allBranches = $pdo->query("SELECT b.id, b.code, b.name, b.company_id, c.name AS company_name, c.code AS company_code, c.logo AS company_logo FROM branches b JOIN companies c ON c.id = b.company_id ORDER BY c.name, b.name")->fetchAll();
    } catch (Throwable $e) {}
} elseif ($isCompanyWideStaff) {
    try {
        $stCB = $pdo->prepare("SELECT b.id, b.code, b.name, b.company_id, c.name AS company_name, c.logo AS company_logo FROM branches b JOIN companies c ON c.id = b.company_id WHERE b.company_id = ? ORDER BY b.name");
        $stCB->execute([(int)$u['company_id']]);
        $staffCompanyBranches = $stCB->fetchAll();
    } catch (Throwable $e) {}
}

// Handle Staff Company-Wide Branch Switcher
if ($isCompanyWideStaff && isset($_GET['switch_staff_branch'])) {
    $sb = (int)($_GET['staff_branch_id'] ?? 0);
    if ($sb > 0 && is_branch_allowed($pdo, $sb)) {
        $_SESSION['staff_branch_filter'] = $sb;
    } else {
        unset($_SESSION['staff_branch_filter']);
    }
    $cleanUrl = 'index.php?page=' . urlencode($page);
    header('Location: ' . $cleanUrl);
    exit;
}

// Handle Admin Branch/Company Filter Switcher
if ($isAdmin && isset($_GET['switch_filter'])) {
    if (isset($_GET['scope_val'])) {
        $sv = (string)$_GET['scope_val'];
        if ($sv === '') {
            $_SESSION['admin_company_filter'] = '';
            $_SESSION['admin_branch_filter'] = '';
        } elseif (strpos($sv, 'company_') === 0) {
            $_SESSION['admin_company_filter'] = (int)substr($sv, 8);
            $_SESSION['admin_branch_filter'] = '';
        } elseif (strpos($sv, 'branch_') === 0) {
            $_SESSION['admin_branch_filter'] = (int)substr($sv, 7);
            $_SESSION['admin_company_filter'] = '';
        }
    } else {
        if (isset($_GET['filter_company'])) {
            $_SESSION['admin_company_filter'] = $_GET['filter_company'] !== '' ? (int)$_GET['filter_company'] : '';
            if ($_SESSION['admin_company_filter'] !== '') {
                $_SESSION['admin_branch_filter'] = '';
            }
        }
        if (isset($_GET['filter_branch'])) {
            $_SESSION['admin_branch_filter'] = $_GET['filter_branch'] !== '' ? (int)$_GET['filter_branch'] : '';
            if ($_SESSION['admin_branch_filter'] !== '') {
                $_SESSION['admin_company_filter'] = '';
            }
        }
    }
    // Remove query params and reload page cleanly
    $cleanUrl = 'index.php?page=' . urlencode($page);
    header('Location: ' . $cleanUrl);
    exit;
}

$adminCompFilter = $_SESSION['admin_company_filter'] ?? '';
$adminBranchFilter = $_SESSION['admin_branch_filter'] ?? '';

// Get active scope text and logo for display
$activeScopeText = 'Consolidated (All Branches)';
$activeScopeLogo = null;

if (!$isAdmin) {
    $activeScopeText = ($u['company_name'] ?? 'Company') . ' — ' . ($u['branch_name'] ?? 'Branch');
    $cCode = strtoupper($u['company_name'] ?? '');
    if (strpos($cCode, 'SUN MARU') !== false) {
        $activeScopeLogo = 'assets/images/sun_maru_cropped.png';
    } elseif (strpos($cCode, 'CMR8') !== false) {
        $activeScopeLogo = 'assets/images/cmr8_cropped.png';
    } elseif (strpos($cCode, 'MARPE') !== false) {
        $activeScopeLogo = 'assets/images/marpe.png';
    }
} else {
    if ($adminBranchFilter !== '') {
        foreach ($allBranches as $b) {
            if ($b['id'] == $adminBranchFilter) {
                $activeScopeText = $b['company_name'] . ' — ' . $b['name'];
                $activeScopeLogo = $b['company_logo'] ?? null;
                break;
            }
        }
    } elseif ($adminCompFilter !== '') {
        foreach ($allCompanies as $c) {
            if ($c['id'] == $adminCompFilter) {
                $activeScopeText = $c['name'] . ' (All Branches)';
                $activeScopeLogo = $c['logo'] ?? null;
                break;
            }
        }
    }
}
if ($activeScopeLogo && strpos($activeScopeLogo, 'marpe_') !== false) {
    $activeScopeLogo = 'assets/images/marpe.png';
}

// Check and consume fresh login flag
$isFreshLogin = !empty($_SESSION['fresh_login']);
if ($isFreshLogin) {
    unset($_SESSION['fresh_login']);
}
$newlyEnrolledBiometric = $_SESSION['newly_enrolled_biometric'] ?? null;
if ($newlyEnrolledBiometric) {
    unset($_SESSION['newly_enrolled_biometric']);
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <title><?= $page === 'items' ? 'Products (SKUs)' : h(ucfirst(str_replace('_', ' ', $page))) ?> | <?= h($tireSettings['system_brand_name']) ?> <?= h($tireSettings['system_subtitle']) ?></title>
  <link rel="icon" type="image/png" href="assets/images/logo.png">
  <link rel="apple-touch-icon" href="assets/images/apple-touch-icon.png">
  <meta name="apple-mobile-web-app-capable" content="yes">
  <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
  <meta name="apple-mobile-web-app-title" content="KM Castillo">
  <link rel="manifest" href="manifest.json">
  <meta name="theme-color" content="#0B132B">
  <link rel="stylesheet" href="assets/style.css?v=<?= filemtime(__DIR__ . '/../assets/style.css') ?>">

  <?php if ($newlyEnrolledBiometric): ?>
  <script>
    try {
      const bioData = <?= json_encode($newlyEnrolledBiometric) ?>;
      if (bioData && bioData.biometric_token) {
        localStorage.setItem('kmc_bio_username', bioData.username || '');
        localStorage.setItem('kmc_bio_device_id', bioData.device_id || '');
        localStorage.setItem('kmc_bio_token', bioData.biometric_token || '');
        localStorage.setItem('kmc_saved_username', bioData.username || '');
        if (window.KMCAndroid && typeof window.KMCAndroid.saveBiometricCredentials === 'function') {
          window.KMCAndroid.saveBiometricCredentials(
            bioData.username || '',
            bioData.device_id || '',
            bioData.biometric_token || ''
          );
        }
      }
    } catch (e) {}
  </script>
  <?php endif; ?>

  <!-- Auto-Logout on Browser Close Guard -->
  <script>
  (function() {
    var isFresh = <?= $isFreshLogin ? 'true' : 'false' ?>;
    var channel = ('BroadcastChannel' in window) ? new BroadcastChannel('kmc_vault_sync') : null;

    if (isFresh) {
      sessionStorage.setItem('kmc_session_active', '1');
      localStorage.setItem('kmc_tab_heartbeat', Date.now().toString());
    } else if (sessionStorage.getItem('kmc_session_active') === '1') {
      localStorage.setItem('kmc_tab_heartbeat', Date.now().toString());
    } else {
      // sessionStorage was wiped because browser was closed or fresh tab opened
      // Temporarily hide page content while we check if another tab is currently active
      var shield = document.createElement('style');
      shield.id = 'kmc-auth-shield';
      shield.textContent = 'body { display: none !important; }';
      document.head.appendChild(shield);

      var verifiedActive = false;

      function confirmActive() {
        if (!verifiedActive) {
          verifiedActive = true;
          sessionStorage.setItem('kmc_session_active', '1');
          localStorage.setItem('kmc_tab_heartbeat', Date.now().toString());
          var s = document.getElementById('kmc-auth-shield');
          if (s) s.remove();
        }
      }

      if (channel) {
        channel.onmessage = function(e) {
          if (e.data && e.data.type === 'PONG_ACTIVE') {
            confirmActive();
          }
        };
        channel.postMessage({ type: 'PING_ACTIVE' });
      }

      // Storage event fallback for older browsers
      window.addEventListener('storage', function(e) {
        if (e.key === 'kmc_pong_pulse') {
          confirmActive();
        }
      });
      localStorage.setItem('kmc_ping_pulse', Date.now().toString());

      // If no active tab answers within 220ms, all tabs/browser were closed!
      setTimeout(function() {
        if (!verifiedActive && sessionStorage.getItem('kmc_session_active') !== '1') {
          window.location.replace('logout.php?reason=browser_close');
        } else {
          var s = document.getElementById('kmc-auth-shield');
          if (s) s.remove();
        }
      }, 220);
    }

    // Active tabs answer other tabs in the same browser session
    if (channel) {
      channel.addEventListener('message', function(e) {
        if (e.data && e.data.type === 'PING_ACTIVE') {
          if (sessionStorage.getItem('kmc_session_active') === '1') {
            channel.postMessage({ type: 'PONG_ACTIVE' });
          }
        }
      });
    }

    window.addEventListener('storage', function(e) {
      if (e.key === 'kmc_ping_pulse' && sessionStorage.getItem('kmc_session_active') === '1') {
        localStorage.setItem('kmc_pong_pulse', Date.now().toString());
      }
    });

    // Keep heartbeat updated
    setInterval(function() {
      if (sessionStorage.getItem('kmc_session_active') === '1') {
        localStorage.setItem('kmc_tab_heartbeat', Date.now().toString());
      }
    }, 4000);
  })();
  </script>
</head>
<body>
  <!-- Mobile Drawer Backdrop -->
  <div class="mobile-backdrop" id="mobileBackdrop" onclick="toggleMobileMenu()"></div>

  <!-- Sidebar Navigation -->
  <aside class="sidebar" id="appSidebar">
    <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 16px;">
      <a class="logo-wrap" href="index.php" style="margin-bottom: 0; padding-bottom: 0; border-bottom: none;">
        <img src="assets/images/logo.png" alt="KM Castillo Logo" style="max-height: 40px; width: auto;">
        <div class="logo-text">
          <b><?= h($tireSettings['system_brand_name']) ?></b>
          <small><?= h($tireSettings['system_subtitle']) ?></small>
        </div>
      </a>
      <button class="mobile-close-btn" onclick="toggleMobileMenu()" aria-label="Close menu">&times;</button>
    </div>

    <!-- Active Location Pill in Sidebar -->
    <div class="location-badge-box">
      <small style="text-transform: uppercase; letter-spacing: 0.05em; font-size: 10px; color: var(--gold); font-weight: 700; display: block; margin-bottom: 4px;">
        <?= $isAdmin ? 'Viewing Scope' : 'Assigned Store' ?>
      </small>
      <div style="display: flex; align-items: center; gap: 8px;">
        <?php if ($activeScopeLogo): ?>
          <div style="background: #FFFFFF; padding: 3px 5px; border-radius: 5px; flex-shrink: 0; display: flex; align-items: center; justify-content: center; height: 26px; min-width: 26px;">
            <img src="<?= h($activeScopeLogo) ?>" alt="Logo" style="max-height: 20px; max-width: 44px; object-fit: contain;">
          </div>
        <?php endif; ?>
        <div style="font-size: 12.5px; font-weight: 600; color: #FFFFFF; white-space: nowrap; overflow: hidden; text-overflow: ellipsis;" title="<?= strip_tags($activeScopeText) ?>">
          <?= $activeScopeText ?>
        </div>
      </div>
      <?php if (!$isAdmin): ?>
        <small style="color: #94A3B8; font-size: 10.5px; display: block; margin-top: 4px;">Strict Location Restricted</small>
      <?php endif; ?>
    </div>

    <nav>
      <!-- Dashboard -->
      <a class="<?= $page === 'dashboard' ? 'active' : '' ?>" href="index.php">
        <svg viewBox="0 0 24 24"><path d="M3 13h8V3H3v10zm0 8h8v-6H3v6zm10 0h8V11h-8v10zm0-18v6h8V3h-8z"/></svg>
        <span>Dashboard</span>
      </a>

      <!-- Tire Catalog (Customer Showroom & Price List) -->
      <a class="<?= $page === 'tire_catalog' ? 'active' : '' ?>" href="index.php?page=tire_catalog">
        <svg viewBox="0 0 24 24"><path d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm0 18c-4.41 0-8-3.59-8-8s3.59-8 8-8 8 3.59 8 8-3.59 8-8 8zm0-13c-2.76 0-5 2.24-5 5s2.24 5 5 5 5-2.24 5-5-2.24-5-5-5zm0 7c-1.1 0-2-.9-2-2s.9-2 2-2 2 .9 2 2-.9 2-2 2z"/></svg>
        <span>Tire Catalog</span>
        <span class="nav-badge" style="background: #10B981; color: #FFFFFF; font-size: 9px; font-weight: 800; padding: 2px 6px;">PRICES</span>
      </a>

      <!-- Products (SKUs) -->
      <?php if (user_can('catalog') || user_can('reports')): ?>
      <a class="<?= $page === 'items' ? 'active' : '' ?>" href="index.php?page=items">
        <svg viewBox="0 0 24 24"><path d="M4 6H2v14c0 1.1.9 2 2 2h14v-2H4V6zm16-4H8c-1.1 0-2 .9-2 2v12c0 1.1.9 2 2 2h12c1.1 0 2-.9 2-2V4c0-1.1-.9-2-2-2zm0 14H8V4h12v12zm-7-2h2v-4h4V8h-4V4h-2v4H9v2h4z"/></svg>
        <span>Products (SKUs)</span>
      </a>
      <?php endif; ?>

      <!-- Stock In / Out -->
      <?php if (user_can('stock_in') || user_can('stock_out')): ?>
      <a class="<?= $page === 'movements' ? 'active' : '' ?>" href="index.php?page=movements">
        <svg viewBox="0 0 24 24"><path d="M6.99 11L3 15l3.99 4v-3H14v-2H6.99v-3zM21 9l-3.99-4v3H10v2h7.01v3L21 9z"/></svg>
        <span>Stock In / Out</span>
      </a>
      <?php endif; ?>

      <!-- Inventory Transfers -->
      <?php if (user_can('transfers')): ?>
      <a class="<?= $page === 'transfers' ? 'active' : '' ?>" href="index.php?page=transfers">
        <svg viewBox="0 0 24 24"><path d="M19 7v4H5.83l3.58-3.59L8 6l-6 6 6 6 1.41-1.41L5.83 13H21V7h-2z"/></svg>
        <span>Inventory Transfers</span>
        <?php if (!company_can('transfers')): ?>
          <span class="nav-badge" style="background:#475569; color:#FFFFFF; font-size:9px; font-weight:800; padding:2px 6px;">LOCK</span>
        <?php elseif ($pendingTransfersCount > 0): ?>
          <span class="nav-badge amber" title="<?= $pendingTransfersCount ?> Transfer(s) In Transit"><?= $pendingTransfersCount ?></span>
        <?php endif; ?>
      </a>
      <?php endif; ?>

      <!-- Stock Adjustments -->
      <?php if (user_can('adjustments')): ?>
      <a class="<?= $page === 'adjustments' ? 'active' : '' ?>" href="index.php?page=adjustments">
        <svg viewBox="0 0 24 24"><path d="M3 17.25V21h3.75L17.81 9.94l-3.75-3.75L3 17.25zM20.71 7.04c.39-.39.39-1.02 0-1.41l-2.34-2.34c-.39-.39-1.02-.39-1.41 0l-1.83 1.83 3.75 3.75 1.83-1.83z"/></svg>
        <span>Stock Adjustments</span>
        <?php if ($pendingAdjustmentsCount > 0): ?>
          <span class="nav-badge red" title="<?= $pendingAdjustmentsCount ?> Pending Approval"><?= $pendingAdjustmentsCount ?></span>
        <?php endif; ?>
      </a>
      <?php endif; ?>

      <!-- Balances & Reports -->
      <?php if (user_can('reports')): ?>
      <a class="<?= $page === 'reports' ? 'active' : '' ?>" href="index.php?page=reports">
        <svg viewBox="0 0 24 24"><path d="M19 3H5c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h14c1.1 0 2-.9 2-2V5c0-1.1-.9-2-2-2zm-5 14H7v-2h7v2zm3-4H7v-2h10v2zm0-4H7V7h10v2z"/></svg>
        <span>Balances &amp; Reports</span>
      </a>
      <?php endif; ?>

      <?php if ($isAdmin): ?>
        <div class="nav-section-label">ADMINISTRATION</div>

        <!-- Companies & Branches -->
        <a class="<?= $page === 'branches' ? 'active' : '' ?>" href="index.php?page=branches">
          <svg viewBox="0 0 24 24"><path d="M12 7V3H2v18h20V7H12zM6 19H4v-2h2v2zm0-4H4v-2h2v2zm0-4H4V9h2v2zm0-4H4V5h2v2zm4 12H8v-2h2v2zm0-4H8v-2h2v2zm0-4H8V9h2v2zm0-4H8V5h2v2zm10 12h-8v-2h2v-2h-2v-2h2v-2h-2V9h8v10zm-2-8h-2v2h2v-2zm0 4h-2v2h2v-2z"/></svg>
          <span>Companies &amp; Branches</span>
        </a>

        <!-- User Accounts -->
        <a class="<?= $page === 'users' ? 'active' : '' ?>" href="index.php?page=users">
          <svg viewBox="0 0 24 24"><path d="M12 12c2.21 0 4-1.79 4-4s-1.79-4-4-4-4 1.79-4 4 1.79 4 4 4zm0 2c-2.67 0-8 1.34-8 4v2h16v-2c0-2.66-5.33-4-8-4z"/></svg>
          <span>User Accounts</span>
        </a>

        <!-- Audit Trail -->
        <a class="<?= $page === 'audit' ? 'active' : '' ?>" href="index.php?page=audit">
          <svg viewBox="0 0 24 24"><path d="M13 3c-4.97 0-9 4.03-9 9H1l3.89 3.89.07.14L9 12H6c0-3.87 3.13-7 7-7s7 3.13 7 7-3.13 7-7 7c-1.93 0-3.68-.79-4.94-2.06l-1.42 1.42C8.27 19.99 10.51 21 13 21c4.97 0 9-4.03 9-9s-4.03-9-9-9zm-1 5v5l4.28 2.54.72-1.21-3.5-2.08V8H12z"/></svg>
          <span>Audit Trail</span>
        </a>

        <!-- Branding & Report Settings (Admin / Owner Hierarchy) -->
        <a class="<?= $page === 'settings' ? 'active' : '' ?>" href="index.php?page=settings">
          <svg viewBox="0 0 24 24"><path d="M19.14 12.94c.04-.31.06-.63.06-.94 0-.31-.02-.63-.06-.94l2.03-1.58a.49.49 0 0 0 .12-.61l-1.92-3.32a.49.49 0 0 0-.59-.22l-2.39.96a7.02 7.02 0 0 0-1.62-.94l-.36-2.54a.484.484 0 0 0-.48-.41h-3.84c-.24 0-.43.17-.47.41l-.36 2.54c-.59.24-1.13.57-1.62.94l-2.39-.96a.49.49 0 0 0-.59.22L2.74 8.87a.48.48 0 0 0 .12.61l2.03 1.58c-.04.31-.06.63-.06.94s.02.63.06.94l-2.03 1.58a.49.49 0 0 0-.12.61l1.92 3.32c.12.22.37.29.59.22l2.39-.96c.5.37 1.03.7 1.62.94l.36 2.54c.05.24.24.41.48.41h3.84c.24 0 .44-.17.47-.41l.36-2.54c.59-.24 1.13-.57 1.62-.94l2.39.96c.22.08.47 0 .59-.22l1.92-3.32c.12-.22.07-.47-.12-.61l-2.01-1.58zM12 15.6c-1.98 0-3.6-1.62-3.6-3.6s1.62-3.6 3.6-3.6 3.6 1.62 3.6 3.6-1.62 3.6-3.6 3.6z"/></svg>
          <span>Branding &amp; Settings</span>
        </a>

      <?php endif; ?>

      <?php if (is_superadmin()): ?>
        <div class="nav-section-label" style="color: #C5A059; font-weight: 800; letter-spacing: 0.8px; margin-top: 18px;">SYSTEM OWNER / DEVELOPER</div>
        
        <!-- AI Demand & Stock Forecast (Super Admin Only) -->
        <a class="<?= $page === 'ai_advisor' ? 'active' : '' ?>" href="index.php?page=ai_advisor" style="<?= $page === 'ai_advisor' ? 'background: rgba(197, 160, 89, 0.15); border-left: 3px solid #C5A059;' : '' ?>">
          <svg viewBox="0 0 24 24"><path d="M19 9l1.25-2.75L23 5l-2.75-1.25L19 1l-1.25 2.75L15 5l2.75 1.25L19 9zm-7.5.5L9 4 6.5 9.5 1 12l5.5 2.5L9 20l2.5-5.5L17 12l-5.5-2.5zM19 15l-1.25 2.75L15 19l2.75 1.25L19 23l1.25-2.75L23 19l-2.75-1.25L19 15z"/></svg>
          <span>AI Stock Advisor</span>
          <span class="nav-badge amber" style="background:#C5A059; color:#0B132B; font-weight:800;">AI</span>
        </a>

        <a class="<?= $page === 'developer' ? 'active' : '' ?>" href="index.php?page=developer" style="<?= $page === 'developer' ? 'background: rgba(197, 160, 89, 0.15); border-left: 3px solid #C5A059;' : '' ?>">
          <svg viewBox="0 0 24 24"><path d="M12 1L3 5v6c0 5.55 3.84 10.74 9 12 5.16-1.26 9-6.45 9-12V5l-9-4zm0 10.99h7c-.53 4.12-3.28 7.79-7 8.94V12H5V6.3l7-3.11v8.8z"/></svg>
          <span>Owner / License Console</span>
          <span class="nav-badge" style="background:#C5A059; color:#0B132B; font-weight:800; font-size:9px; padding:2px 6px;">OWNER</span>
        </a>
      <?php endif; ?>
      <a class="<?= $page === 'change_password' ? 'active' : '' ?>" href="index.php?page=change_password">
        <svg viewBox="0 0 24 24"><path d="M18 8h-1V6c0-2.76-2.24-5-5-5S7 3.24 7 6v2H6c-1.1 0-2 .9-2 2v10c0 1.1.9 2 2 2h12c1.1 0 2-.9 2-2V10c0-1.1-.9-2-2-2zm-6 9c-1.1 0-2-.9-2-2s.9-2 2-2 2 .9 2 2-.9 2-2 2zm3.1-9H8.9V6c0-1.71 1.39-3.1 3.1-3.1 1.71 0 3.1 1.39 3.1 3.1v2z"/></svg>
        <span>Change Password</span>
      </a>
    </nav>

    <div class="side-bottom">
      <?php if (!$isStandaloneApp): ?>
      <a href="../../KMC_ECO_System/Human%20Resources%20Information%20System/portal_select.php" class="back-to-site" title="Return to KMC Ecosystem Portal Hub">
        <svg style="width: 14px; height: 14px; fill: currentColor;" viewBox="0 0 24 24"><path d="M10 20v-6h4v6h5v-8h3L12 3 2 12h3v8z"/></svg>
        <span>Back to Portal Hub</span>
      </a>
      <?php endif; ?>

      <div class="user-mini">
        <div class="avatar"><?= h(strtoupper(substr($u['name'] ?? 'U', 0, 1))) ?></div>
        <div style="overflow: hidden;">
          <b style="display: block; text-overflow: ellipsis; overflow: hidden; white-space: nowrap;"><?= h($u['name'] ?? 'User') ?></b>
          <small><?= h($u['role'] ?? 'Staff') ?> &bull; <?= h($u['username'] ?? '') ?></small>
          <?php $curPlan = get_active_company_plan(); ?>
          <?php if (is_superadmin()): ?>
            <div style="margin-top: 3px;"><span class="pill" style="font-size: 9px; background: rgba(197,160,89,0.18); color: #C5A059; border: 1px solid rgba(197,160,89,0.35); padding: 1px 6px; font-weight: 800;">👑 Master Provider</span></div>
          <?php else: ?>
            <div style="margin-top: 3px;"><span class="pill" style="font-size: 9px; background: #F1F5F9; color: #334155; border: 1px solid #CBD5E1; padding: 1px 6px; font-weight: 700;"><?= h($curPlan['plan_title'] ?? 'Basic') ?></span></div>
          <?php endif; ?>
        </div>
      </div>

      <a href="logout.php" class="logout">
        <svg style="width: 16px; height: 16px; fill: currentColor;" viewBox="0 0 24 24"><path d="M10.09 15.59L11.5 17l5-5-5-5-1.41 1.41L12.67 11H3v2h9.67l-2.58 2.59zM19 3H5c-1.11 0-2 .9-2 2v4h2V5h14v14H5v-4H3v4c0 1.1.89 2 2 2h14c1.1 0 2-.9 2-2V5c0-1.1-.9-2-2-2z"/></svg>
        <span>Sign Out</span>
      </a>
    </div>
  </aside>

  <!-- Main Application Body -->
  <main class="main">
    <header class="topbar">
      <div class="topbar-left" style="display: flex; align-items: center; gap: 12px;">
        <button class="mobile-toggle-btn" onclick="toggleMobileMenu()" aria-label="Toggle navigation menu">
          <svg viewBox="0 0 24 24"><path d="M3 18h18v-2H3v2zm0-5h18v-2H3v2zm0-7v2h18V6H3z"/></svg>
        </button>
        <div>
          <span class="eyebrow">KM Castillo &bull; Inventory Management</span>
          <h2><?= $page === 'items' ? 'Products (SKUs)' : ($page === 'tire_catalog' ? 'Tire Catalog &amp; Price Showroom' : ($page === 'developer' ? 'Owner / License Console' : h(ucfirst(str_replace('_', ' ', $page))))) ?></h2>
        </div>
      </div>

      <div class="topbar-right">
        <?php if ($isAdmin): ?>
          <!-- Admin Scope Switcher -->
          <form method="get" class="admin-scope-form" onchange="this.submit()">
            <input type="hidden" name="page" value="<?= h($page) ?>">
            <input type="hidden" name="switch_filter" value="1">
            <span style="font-size: 11.5px; font-weight: 700; color: #64748B; text-transform: uppercase;">Scope:</span>
            <select name="scope_val" class="scope-select">
              <?php if (is_superadmin() || empty($u['company_id'])): ?>
                <option value="">Consolidated (All Companies &amp; Branches)</option>
              <?php endif; ?>
              <?php foreach ($allCompanies as $c): 
                if (!empty($u['company_id']) && (int)$u['company_id'] !== (int)$c['id']) continue;
              ?>
                <optgroup label="<?= h($c['name']) ?>">
                  <option value="company_<?= $c['id'] ?>" <?= ($adminCompFilter == $c['id'] && $adminBranchFilter === '') ? 'selected' : '' ?>>
                    ★ All <?= h($c['name']) ?> Branches
                  </option>
                  <?php foreach ($allBranches as $b): ?>
                    <?php if ($b['company_id'] == $c['id']): ?>
                      <option value="branch_<?= $b['id'] ?>" <?= ($adminBranchFilter == $b['id']) ? 'selected' : '' ?>>
                        &nbsp;&nbsp;&vdash; <?= h($c['name']) ?> &mdash; <?= h($b['name']) ?>
                      </option>
                    <?php endif; ?>
                  <?php endforeach; ?>
                </optgroup>
              <?php endforeach; ?>
            </select>
          </form>
        <?php elseif ($isCompanyWideStaff && !empty($staffCompanyBranches)): ?>
          <!-- Company-Wide Staff Branch Switcher -->
          <form method="get" class="admin-scope-form" onchange="this.submit()">
            <input type="hidden" name="page" value="<?= h($page) ?>">
            <input type="hidden" name="switch_staff_branch" value="1">
            <?php if ($activeScopeLogo): ?>
              <span style="background: #FFFFFF; padding: 2px 5px; border-radius: 4px; display: inline-flex; align-items: center; justify-content: center; border: 1px solid #E2E8F0;">
                <img src="<?= h($activeScopeLogo) ?>" alt="Store Logo" style="height: 18px; max-width: 40px; object-fit: contain;">
              </span>
            <?php endif; ?>
            <select name="staff_branch_id" class="scope-select">
              <option value="0">★ All <?= h($u['company_name'] ?? 'Company') ?> Branches</option>
              <?php foreach ($staffCompanyBranches as $sb): ?>
                <option value="<?= $sb['id'] ?>" <?= (($_SESSION['staff_branch_filter'] ?? 0) == $sb['id']) ? 'selected' : '' ?>>
                  &nbsp;&nbsp;&vdash; <?= h($sb['name']) ?> (<?= h($sb['code']) ?>)
                </option>
              <?php endforeach; ?>
            </select>
          </form>
        <?php else: ?>
          <div class="store-tag" style="display: flex; align-items: center; gap: 8px;">
            <?php if ($activeScopeLogo): ?>
              <span style="background: #FFFFFF; padding: 2px 5px; border-radius: 4px; display: inline-flex; align-items: center; justify-content: center;">
                <img src="<?= h($activeScopeLogo) ?>" alt="Store Logo" style="height: 18px; max-width: 40px; object-fit: contain;">
              </span>
            <?php else: ?>
              <svg style="width: 14px; height: 14px; fill: currentColor;" viewBox="0 0 24 24"><path d="M12 2C8.13 2 5 5.13 5 9c0 5.25 7 13 7 13s7-7.75 7-13c0-3.87-3.13-7-7-7zm0 9.5c-1.38 0-2.5-1.12-2.5-2.5s1.12-2.5 2.5-2.5 2.5 1.12 2.5 2.5-1.12 2.5-2.5 2.5z"/></svg>
            <?php endif; ?>
            <span><?= h($u['company_name'] ?? 'Company') ?> &bull; <?= h($u['branch_name'] ?? 'Branch') ?></span>
          </div>
        <?php endif; ?>

        <!-- Per-Company Real-Time Notification Bell (Windows & Mobile + Sound) -->
        <?php $initialActionBadge = (int)$pendingTransfersCount + (int)$pendingAdjustmentsCount; ?>
        <div class="notif-bell-wrap" id="notifBellWrap" style="position: relative;">
          <button type="button" id="notifBellBtn" onclick="toggleNotifDropdown(event)" title="Company Notifications (Stock Movements, Transfers &amp; Adjustments)" style="position: relative; background: #FFFFFF; border: 1.5px solid #E2E8F0; border-radius: 10px; width: 40px; height: 40px; display: inline-flex; align-items: center; justify-content: center; cursor: pointer; color: #0B132B; transition: all 0.18s ease;">
            <svg style="width: 20px; height: 20px; fill: currentColor;" viewBox="0 0 24 24">
              <path d="M12 22c1.1 0 2-.9 2-2h-4c0 1.1.89 2 2 2zm6-6v-5c0-3.07-1.64-5.64-4.5-6.32V4c0-.83-.67-1.5-1.5-1.5s-1.5.67-1.5 1.5v.68C7.63 5.36 6 7.92 6 11v5l-2 2v1h16v-1l-2-2z"/>
            </svg>
            <span id="notifBellBadge" style="display: <?= $initialActionBadge > 0 ? 'inline-flex' : 'none' ?>; position: absolute; top: -5px; right: -5px; min-width: 19px; height: 19px; padding: 0 5px; border-radius: 999px; background: #EF4444; color: #FFFFFF; font-size: 11px; font-weight: 800; align-items: center; justify-content: center; border: 2px solid #FFFFFF; box-shadow: 0 2px 6px rgba(239,68,68,0.4);">
              <?= $initialActionBadge ?>
            </span>
          </button>

          <!-- Notification Center Dropdown -->
          <div id="notifDropdown" style="display: none; position: absolute; right: 0; top: 48px; width: 370px; max-width: calc(100vw - 24px); background: #FFFFFF; border: 1px solid #E2E8F0; border-radius: 14px; box-shadow: 0 18px 40px rgba(11, 19, 43, 0.18); z-index: 9999; overflow: hidden;">
            <div style="background: #0B132B; color: #FFFFFF; padding: 12px 15px; display: flex; align-items: center; justify-content: space-between; gap: 8px;">
              <div>
                <b style="font-size: 13.5px; display: block; color: #FFFFFF;">Notifications &amp; Approvals</b>
                <small style="font-size: 11px; color: #C5A059; font-weight: 600;">
                  Scope: <?= htmlspecialchars(strip_tags($activeScopeText)) ?>
                </small>
              </div>
              <div style="display: flex; align-items: center; gap: 6px;">
                <button type="button" id="notifSoundToggleBtn" onclick="toggleNotifSound(event)" title="Toggle Notification Sound" style="background: rgba(255,255,255,0.12); border: 1px solid rgba(255,255,255,0.2); color: #FFFFFF; border-radius: 7px; padding: 5px 8px; font-size: 11.5px; cursor: pointer;">
                  🔊 Sound On
                </button>
                <button type="button" onclick="testCompanyNotification(event)" title="Test Sound & Windows/Mobile Popup" style="background: #C5A059; border: none; color: #0B132B; font-weight: 700; border-radius: 7px; padding: 5px 8px; font-size: 11.5px; cursor: pointer;">
                  🔔 Test
                </button>
              </div>
            </div>

            <!-- OS Notification Permission Banner -->
            <div id="notifPermBanner" style="display: none; background: #FFFBEB; border-bottom: 1px solid #FDE68A; padding: 9px 14px; font-size: 12px; color: #92400E; align-items: center; justify-content: space-between; gap: 8px;">
              <span>Enable Windows &amp; Mobile popup alerts:</span>
              <button type="button" onclick="requestOsNotifPermission(event)" style="background: #0B132B; color: #FFFFFF; border: none; border-radius: 6px; padding: 4px 10px; font-size: 11.5px; font-weight: 600; cursor: pointer; white-space: nowrap;">
                Allow Alerts
              </button>
            </div>

            <!-- Native Android APK Background Alert Status -->
            <div id="androidApkAlertSection" style="display: none; background: #F0FDF4; border-bottom: 1px solid #BBF7D0; padding: 10px 14px;">
              <div style="display: flex; align-items: center; justify-content: space-between; gap: 8px;">
                <div>
                  <b style="font-size: 12px; color: #166534; display: flex; align-items: center; gap: 5px;">
                    <span>🤖 Android Lock-Screen Alerts</span>
                    <span style="background: #22C55E; color: #fff; font-size: 9.5px; padding: 1px 6px; border-radius: 10px; font-weight: 800;">ACTIVE</span>
                  </b>
                  <small style="font-size: 11px; color: #15803D;">Background service is active on this device</small>
                </div>
                <button type="button" onclick="testAndroidApkNotif(event)" style="background: #166534; color: #FFFFFF; border: none; border-radius: 6px; padding: 5px 10px; font-size: 11.5px; font-weight: 700; cursor: pointer; white-space: nowrap;">
                  🔔 Test Alert
                </button>
              </div>
            </div>

            <!-- Apple iOS Lock-Screen Push Alerts Control (iPhone / iPad Only) -->
            <div id="iosPushControlSection" style="display: none; background: #F8FAFC; border-bottom: 1px solid #E2E8F0; padding: 10px 14px;">
              <div style="display: flex; align-items: center; justify-content: space-between; gap: 8px;">
                <div>
                  <b style="font-size: 12px; color: #0B132B; display: block;">🍏 iPhone Lock-Screen Alerts</b>
                  <small id="iosPushStatusText" style="font-size: 11px; color: #64748B;">Receive alerts when app is closed</small>
                </div>
                <div style="display: flex; gap: 5px;">
                  <button type="button" id="iosPushSubscribeBtn" onclick="subscribeToAppleWebPush(event)" style="background: #0B132B; color: #FFFFFF; border: none; border-radius: 6px; padding: 5px 10px; font-size: 11.5px; font-weight: 700; cursor: pointer; white-space: nowrap;">
                    🔔 Enable
                  </button>
                  <button type="button" id="iosPushTestBtn" onclick="sendTestPushToApple(event)" style="display: none; background: #C5A059; color: #0B132B; border: none; border-radius: 6px; padding: 5px 8px; font-size: 11.5px; font-weight: 700; cursor: pointer; white-space: nowrap;">
                    🧪 Test
                  </button>
                </div>
              </div>
            </div>

            <!-- Live Notification Items Container -->
            <div id="notifItemsList" style="max-height: 360px; overflow-y: auto; divide-y: 1px solid #F1F5F9;">
              <div style="padding: 22px 16px; text-align: center; color: #64748B; font-size: 12.5px;">
                Checking company notifications...
              </div>
            </div>

            <div style="background: #F8FAFC; border-top: 1px solid #E2E8F0; padding: 9px 14px; display: flex; justify-content: space-between; gap: 8px; font-size: 11.5px; flex-wrap: wrap;">
              <a href="index.php?page=movements" style="color: #2563EB; font-weight: 700; text-decoration: none;">Movements History &rarr;</a>
              <a href="index.php?page=transfers" style="color: #0284C7; font-weight: 600; text-decoration: none;">Transfers &rarr;</a>
              <a href="index.php?page=adjustments" style="color: #0284C7; font-weight: 600; text-decoration: none;">Adjustments &rarr;</a>
            </div>
          </div>
        </div>
      </div>
    </header>

    <!-- Floating Toast Container for Windows & Mobile Real-Time Popups -->
    <div id="liveNotifToastContainer" style="position: fixed; top: 18px; right: 18px; z-index: 10000; display: flex; flex-direction: column; gap: 10px; max-width: 360px; width: calc(100vw - 36px); pointer-events: none;"></div>

    <script>
      (function() {
        const USER_STORAGE_PREFIX = 'kmc_notif_u<?= (int)($u['id'] ?? 0) ?>_c<?= (int)($u['company_id'] ?? 0) ?>_';
        let notifSoundEnabled = localStorage.getItem(USER_STORAGE_PREFIX + 'sound') !== '0';
        let audioCtx = null;

        function getSeenMap() {
          try {
            return JSON.parse(localStorage.getItem(USER_STORAGE_PREFIX + 'seen_uids') || '{}');
          } catch (e) {
            return {};
          }
        }

        function saveSeenMap(map) {
          try {
            localStorage.setItem(USER_STORAGE_PREFIX + 'seen_uids', JSON.stringify(map));
          } catch (e) {}
        }

        // Unlock Web Audio API on first user tap/click (required by mobile & desktop browsers)
        function unlockAudioContext() {
          try {
            const AudioContextClass = window.AudioContext || window.webkitAudioContext;
            if (!AudioContextClass) return;
            if (!audioCtx) {
              audioCtx = new AudioContextClass();
            }
            if (audioCtx.state === 'suspended') {
              audioCtx.resume();
            }
          } catch (e) {}
        }
        document.addEventListener('click', unlockAudioContext, { once: false, passive: true });
        document.addEventListener('touchstart', unlockAudioContext, { once: false, passive: true });

        // Multi-tone Notification Sound Synthesizer (works on Windows & Mobile without external MP3s)
        window.playInventoryNotifSound = function(forcePlay) {
          if (!notifSoundEnabled && !forcePlay) return;
          try {
            const AudioContextClass = window.AudioContext || window.webkitAudioContext;
            if (!AudioContextClass) return;
            if (!audioCtx) {
              audioCtx = new AudioContextClass();
            }
            if (audioCtx.state === 'suspended') {
              audioCtx.resume();
            }

            const now = audioCtx.currentTime;
            // Play a crisp 3-note chime (C5 -> E5 -> G5 -> C6)
            const notes = [523.25, 659.25, 783.99, 1046.50];
            notes.forEach((freq, idx) => {
              const osc = audioCtx.createOscillator();
              const gain = audioCtx.createGain();
              osc.type = 'triangle';
              osc.frequency.setValueAtTime(freq, now + idx * 0.11);

              gain.gain.setValueAtTime(0.001, now + idx * 0.11);
              gain.gain.exponentialRampToValueAtTime(0.28, now + idx * 0.11 + 0.02);
              gain.gain.exponentialRampToValueAtTime(0.0001, now + idx * 0.11 + 0.32);

              osc.connect(gain);
              gain.connect(audioCtx.destination);
              osc.start(now + idx * 0.11);
              osc.stop(now + idx * 0.11 + 0.34);
            });

            // Mobile vibration support
            if (navigator.vibrate) {
              navigator.vibrate([180, 90, 220]);
            }
          } catch (e) {}
        };

        window.updateSoundBtnUI = function() {
          const btn = document.getElementById('notifSoundToggleBtn');
          if (!btn) return;
          btn.textContent = notifSoundEnabled ? '🔊 Sound On' : '🔇 Muted';
          btn.style.opacity = notifSoundEnabled ? '1' : '0.7';
        };

        window.toggleNotifSound = function(e) {
          if (e) e.stopPropagation();
          notifSoundEnabled = !notifSoundEnabled;
          localStorage.setItem(USER_STORAGE_PREFIX + 'sound', notifSoundEnabled ? '1' : '0');
          updateSoundBtnUI();
          if (notifSoundEnabled) {
            window.playInventoryNotifSound(true);
          }
        };

        window.checkPermBanner = function() {
          const banner = document.getElementById('notifPermBanner');
          if (!banner) return;
          if ('Notification' in window && Notification.permission === 'default') {
            banner.style.display = 'flex';
          } else {
            banner.style.display = 'none';
          }
        };

        window.requestOsNotifPermission = function(e) {
          if (e) e.stopPropagation();
          if (window.KMCAndroid && typeof window.KMCAndroid.requestNotificationPermission === 'function') {
            window.KMCAndroid.requestNotificationPermission();
            window.testCompanyNotification();
            return;
          }
          if (!('Notification' in window)) {
            alert('Your browser uses on-screen toast banners and sound alerts.');
            return;
          }
          Notification.requestPermission().then(function(perm) {
            checkPermBanner();
            if (perm === 'granted') {
              window.testCompanyNotification();
            }
          });
        };

        // Trigger Native Android APK / Mobile ServiceWorker / Windows Notification + On-Screen Toast Banner
        window.triggerCompanyAlert = function(item) {
          window.playInventoryNotifSound(false);

          // 1A. Native Android APK Notification Bridge (Mobile & Tablet APK status bar)
          if (window.KMCAndroid && typeof window.KMCAndroid.showNotification === 'function') {
            try {
              window.KMCAndroid.showNotification(
                item.title || 'KM Castillo Inventory',
                item.message || '',
                item.url || 'index.php?page=movements'
              );
            } catch (apkErr) {}
          }

          // 1B. Native Mobile/Tablet ServiceWorker Notification & Desktop OS Notification
          if ('Notification' in window && Notification.permission === 'granted') {
            const notifOpts = {
              body: item.message,
              icon: item.company_logo || 'assets/images/logo.png',
              badge: 'assets/images/logo.png',
              tag: item.uid || ('kmc_' + Date.now()),
              renotify: true,
              vibrate: [200, 100, 200],
              data: { url: item.url || 'index.php?page=movements' }
            };
            if ('serviceWorker' in navigator && navigator.serviceWorker.controller) {
              navigator.serviceWorker.ready.then(function(reg) {
                reg.showNotification(item.title, notifOpts).catch(function() {});
              }).catch(function() {});
            } else {
              try {
                const n = new Notification(item.title, notifOpts);
                n.onclick = function() {
                  window.focus();
                  if (item.url) window.location.href = item.url;
                  n.close();
                };
              } catch (err) {
                if ('serviceWorker' in navigator) {
                  navigator.serviceWorker.ready.then(function(reg) {
                    reg.showNotification(item.title, notifOpts).catch(function() {});
                  }).catch(function() {});
                }
              }
            }
          }

          // 2. Floating On-Screen Toast Popup (Works on all Windows & Mobile screens)
          const container = document.getElementById('liveNotifToastContainer');
          if (!container) return;

          let borderColor = item.needs_action ? '#F59E0B' : '#10B981';
          let actionBtnText = item.needs_action ? 'Review &amp; Action &rarr;' : 'Open &amp; Review &rarr;';
          if (item.category === 'movement') {
            borderColor = (item.movement_type === 'OUT') ? '#2563EB' : '#10B981';
            actionBtnText = 'View Movement &rarr;';
          }

          const toast = document.createElement('div');
          toast.style.cssText = 'pointer-events: auto; background: #FFFFFF; border-left: 5px solid ' + borderColor + '; border-radius: 12px; box-shadow: 0 14px 32px rgba(11,19,43,0.22); padding: 12px 14px; display: flex; gap: 11px; align-items: flex-start; border-top: 1px solid #E2E8F0; border-right: 1px solid #E2E8F0; border-bottom: 1px solid #E2E8F0; animation: fadeIn 0.25s ease;';

          const logoHtml = item.company_logo
            ? '<div style="width: 36px; height: 34px; background: #FFFFFF; border: 1px solid #E2E8F0; border-radius: 7px; padding: 3px; display: flex; align-items: center; justify-content: center; flex-shrink: 0;"><img src="' + item.company_logo + '" style="max-width:100%; max-height:100%; object-fit:contain;" alt="Logo"></div>'
            : '';

          toast.innerHTML = logoHtml +
            '<div style="flex: 1; min-width: 0;">' +
              '<div style="display: flex; justify-content: space-between; align-items: flex-start; gap: 6px;">' +
                '<b style="font-size: 12.5px; color: #0B132B; display: block;">' + escapeHtml(item.title) + '</b>' +
                '<button type="button" style="background:none; border:none; color:#94A3B8; font-size:16px; line-height:1; cursor:pointer; padding:0 2px;" onclick="this.closest(\'div[style*=pointer-events]\').remove()">&times;</button>' +
              '</div>' +
              '<p style="margin: 4px 0 8px; font-size: 12px; color: #334155; line-height: 1.35;">' + escapeHtml(item.message) + '</p>' +
              '<a href="' + (item.url || '#') + '" style="display: inline-block; font-size: 11.5px; font-weight: 700; color: #FFFFFF; background: #0B132B; padding: 4px 10px; border-radius: 6px; text-decoration: none;">' + actionBtnText + '</a>' +
            '</div>';

          container.appendChild(toast);
          setTimeout(function() {
            if (toast && toast.parentNode) {
              toast.remove();
            }
          }, 9000);
        };

        window.testCompanyNotification = function(e) {
          if (e) e.stopPropagation();
          if ('Notification' in window && Notification.permission === 'default') {
            Notification.requestPermission().then(function() { checkPermBanner(); });
          }
          window.playInventoryNotifSound(true);
          window.triggerCompanyAlert({
            uid: 'test_' + Date.now(),
            category: 'movement',
            movement_type: 'IN',
            needs_action: false,
            company_logo: <?= json_encode($activeScopeLogo ?: 'assets/images/logo.png') ?>,
            title: <?= json_encode(strip_tags($activeScopeText) . ' • Stock Movement Alert') ?>,
            message: 'Stock IN (Delivery) & Stock OUT (Sale) live notifications with sound & Windows/Mobile alerts are active for Admin!',
            url: 'index.php?page=movements'
          });
        };

        window.toggleNotifDropdown = function(e) {
          if (e) e.stopPropagation();
          const dd = document.getElementById('notifDropdown');
          if (!dd) return;
          const isHidden = (dd.style.display === 'none' || dd.style.display === '');
          dd.style.display = isHidden ? 'block' : 'none';
          if (isHidden) {
            checkPermBanner();
            try {
              localStorage.setItem(USER_STORAGE_PREFIX + 'last_open_time', Date.now().toString());
            } catch (e) {}
            pollCompanyNotifications(false);
          }
        };

        document.addEventListener('click', function(e) {
          const wrap = document.getElementById('notifBellWrap');
          const dd = document.getElementById('notifDropdown');
          if (wrap && dd && !wrap.contains(e.target)) {
            dd.style.display = 'none';
          }
        });

        function escapeHtml(str) {
          const d = document.createElement('div');
          d.textContent = str || '';
          return d.innerHTML;
        }

        function renderNotificationsList(items) {
          const listEl = document.getElementById('notifItemsList');
          if (!listEl) return;

          if (!items || items.length === 0) {
            listEl.innerHTML = '<div style="padding: 26px 16px; text-align: center; color: #64748B; font-size: 12.5px;">No recent movements, transfers, or adjustment approvals for your company right now.</div>';
            return;
          }

          listEl.innerHTML = items.map(function(item) {
            let bg = item.needs_action ? '#FFFBEB' : '#FFFFFF';
            let badgeColor = 'background:#DCFCE7; color:#15803D;';
            let badgeText = item.status || 'Active';

            if (item.needs_action) {
              badgeColor = 'background:#FEF3C7; color:#B45309;';
              badgeText = item.category === 'transfer' ? 'In Transit • Confirm Receipt' : 'Pending Approval';
            } else if (item.category === 'movement') {
              if (item.movement_type === 'OUT') {
                bg = '#F8FAFC';
                badgeColor = 'background:#EFF6FF; color:#1D4ED8; border: 1px solid #BFDBFE;';
                badgeText = 'Stock OUT';
              } else {
                bg = '#F0FDF4';
                badgeColor = 'background:#DCFCE7; color:#15803D; border: 1px solid #BBF7D0;';
                badgeText = 'Stock IN';
              }
            }

            return '<a href="' + item.url + '" style="display: flex; gap: 10px; padding: 11px 14px; text-decoration: none; color: inherit; background: ' + bg + '; border-bottom: 1px solid #F1F5F9; align-items: flex-start;">' +
              '<div style="width: 34px; height: 32px; background: #FFFFFF; border: 1px solid #E2E8F0; border-radius: 6px; padding: 2px; display: flex; align-items: center; justify-content: center; flex-shrink: 0; margin-top: 2px;">' +
                '<img src="' + escapeHtml(item.company_logo) + '" alt="" style="max-width: 100%; max-height: 100%; object-fit: contain;">' +
              '</div>' +
              '<div style="flex: 1; min-width: 0;">' +
                '<div style="display: flex; justify-content: space-between; align-items: center; gap: 6px; margin-bottom: 2px;">' +
                  '<b style="font-size: 12px; color: #0B132B;">' + escapeHtml(item.company_name) + '</b>' +
                  '<span style="font-size: 10px; font-weight: 700; padding: 2px 7px; border-radius: 999px; ' + badgeColor + '">' + escapeHtml(badgeText) + '</span>' +
                '</div>' +
                '<div style="font-size: 12px; color: #334155; line-height: 1.35;">' + escapeHtml(item.message) + '</div>' +
                '<small style="font-size: 10.5px; color: #94A3B8; display: block; margin-top: 3px;">' + escapeHtml(item.timestamp) + '</small>' +
              '</div>' +
            '</a>';
          }).join('');
        }

        function pollCompanyNotifications(triggerAlertsOnNew) {
          fetch('index.php?ajax_notifications=1', { headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .then(function(r) {
              if (r.status === 401) {
                window.location.replace('login.php?reason=concurrent_login');
                return null;
              }
              return r.json().catch(function() { return null; });
            })
            .then(function(data) {
              if (!data) return;
              if (data.logged_out || data.reason === 'concurrent_login') {
                window.location.replace('login.php?reason=concurrent_login');
                return;
              }
              if (!data.success) return;

              const items = data.notifications || [];
              const actionNeeded = parseInt(data.total_action_needed || 0, 10);
              let lastOpenTime = 0;
              try {
                lastOpenTime = parseInt(localStorage.getItem(USER_STORAGE_PREFIX + 'last_open_time') || '0', 10);
              } catch (e) {}

              // Calculate unread movements that arrived after admin last opened the dropdown
              const unreadMovements = items.filter(function(it) {
                return it.category === 'movement' && ((it.sort_ts * 1000) > lastOpenTime);
              }).length;

              const totalBadge = actionNeeded + unreadMovements;
              const badge = document.getElementById('notifBellBadge');
              if (badge) {
                badge.textContent = totalBadge;
                badge.style.display = totalBadge > 0 ? 'inline-flex' : 'none';
              }

              renderNotificationsList(items);

              const seenMap = getSeenMap();
              const isFirstLoadThisSession = !sessionStorage.getItem(USER_STORAGE_PREFIX + 'session_init');
              sessionStorage.setItem(USER_STORAGE_PREFIX + 'session_init', '1');

              let newAlertsTriggered = 0;
              items.forEach(function(item) {
                if (!seenMap[item.uid]) {
                  seenMap[item.uid] = Date.now();
                  // Alert immediately if a new notification arrived OR if it needs action on session start
                  if (triggerAlertsOnNew && (newAlertsTriggered < 2) && (!isFirstLoadThisSession || item.needs_action)) {
                    newAlertsTriggered++;
                    setTimeout(function() {
                      window.triggerCompanyAlert(item);
                    }, newAlertsTriggered * 350);
                  }
                }
              });
              saveSeenMap(seenMap);
            })
            .catch(function() {});
        }

        const KMC_VAPID_PUBLIC = 'BG6hVxVRfcnX1kC3VEPZKl2h6C0eoNkeNYpDdeaXbOoq_g2FRY8oTMH-SPja-yj5UcxETnMbqicLkG_1-yUPHHU';

        function urlB64ToUint8Array(base64String) {
          const padding = '='.repeat((4 - base64String.length % 4) % 4);
          const base64 = (base64String + padding).replace(/\-/g, '+').replace(/_/g, '/');
          const rawData = window.atob(base64);
          const outputArray = new Uint8Array(rawData.length);
          for (let i = 0; i < rawData.length; ++i) {
            outputArray[i] = rawData.charCodeAt(i);
          }
          return outputArray;
        }

        window.testAndroidApkNotif = function(e) {
          if (e) e.stopPropagation();
          if (window.KMCAndroid && typeof window.KMCAndroid.showNotification === 'function') {
            try {
              window.KMCAndroid.showNotification(
                'KM Castillo Inventory',
                '🔔 Android Background Alerts are active and working!',
                'index.php?page=movements'
              );
            } catch (err) {}
          }
          if (typeof window.playInventoryNotifSound === 'function') {
            window.playInventoryNotifSound(false);
          }
        };

        window.checkIosPushStatus = async function() {
          const iosSection = document.getElementById('iosPushControlSection');
          const androidSection = document.getElementById('androidApkAlertSection');
          const homeBanner = document.getElementById('iosHomePushBanner');
          const isApple = /iPhone|iPad|iPod/i.test(navigator.userAgent);
          const isAndroidApp = !!window.KMCAndroid || /KMCInventoryApp/i.test(navigator.userAgent);
          const isStandalone = window.matchMedia('(display-mode: standalone)').matches || !!navigator.standalone;

          // 1. If running inside the Android APK:
          if (isAndroidApp) {
            if (iosSection) iosSection.style.setProperty('display', 'none', 'important');
            if (homeBanner) homeBanner.style.setProperty('display', 'none', 'important');
            if (androidSection) androidSection.style.display = 'block';
            return;
          }

          if (androidSection) androidSection.style.display = 'none';

          // 2. If NOT on Apple iOS device (e.g. Android phone, PC, Mac, Linux):
          if (!isApple) {
            if (iosSection) iosSection.style.setProperty('display', 'none', 'important');
            if (homeBanner) homeBanner.style.setProperty('display', 'none', 'important');
            return;
          }

          // 3. Apple iOS device handling (iPhone / iPad only):
          if (iosSection) iosSection.style.display = 'block';

          if (!('serviceWorker' in navigator) || !('PushManager' in window)) {
            if (document.getElementById('iosPushStatusText')) {
              document.getElementById('iosPushStatusText').textContent = !isStandalone 
                ? 'Open from Home Screen icon to enable' 
                : 'Web Push not supported in this browser';
            }
            if (document.getElementById('iosPushSubscribeBtn')) {
              document.getElementById('iosPushSubscribeBtn').style.display = !isStandalone ? 'inline-flex' : 'none';
            }
            if (homeBanner && !isStandalone) {
              homeBanner.style.display = 'flex';
            }
            return;
          }

          try {
            const reg = await navigator.serviceWorker.ready;
            const sub = await reg.pushManager.getSubscription();
            const isSubscribed = !!sub;

            const subBtn = document.getElementById('iosPushSubscribeBtn');
            const testBtn = document.getElementById('iosPushTestBtn');
            const statusText = document.getElementById('iosPushStatusText');

            if (isSubscribed) {
              if (statusText) statusText.innerHTML = '<span style="color:#10B981; font-weight:700;">● Active on this device</span>';
              if (subBtn) subBtn.style.display = 'none';
              if (testBtn) testBtn.style.display = 'inline-flex';
              if (homeBanner) homeBanner.style.display = 'none';
            } else {
              if (statusText) statusText.textContent = isStandalone ? 'Ready to enable' : 'Add to Home Screen first';
              if (subBtn) {
                subBtn.style.display = 'inline-flex';
                subBtn.textContent = '🔔 Enable';
              }
              if (testBtn) testBtn.style.display = 'none';
              if (homeBanner && !isStandalone) homeBanner.style.display = 'flex';
            }
          } catch (e) {}
        };

        window.subscribeToAppleWebPush = async function(e) {
          if (e) e.stopPropagation();
          const isApple = /iPhone|iPad|iPod/i.test(navigator.userAgent);
          const isAndroidApp = !!window.KMCAndroid || /KMCInventoryApp/i.test(navigator.userAgent);
          const isStandalone = window.matchMedia('(display-mode: standalone)').matches || !!navigator.standalone;

          if (isAndroidApp) {
            alert('Your Android device uses native Android Background Alerts.\n\nTap "Test Alert" in the notification menu to test notifications!');
            return;
          }

          if (!isApple) {
            alert('Apple Web Push is designed specifically for iPhone / iPad.');
            return;
          }

          if (isApple && !isStandalone) {
            alert('On iPhone / iPad, Apple requires the app to be added to your Home Screen first.\n\n1. In Safari, tap the Share icon (📤)\n2. Tap "Add to Home Screen"\n3. Open the app from your Home Screen icon and tap Enable Alerts!');
            return;
          }

          if (!('serviceWorker' in navigator) || !('PushManager' in window)) {
            alert('Web Push is not available in this browser. Please use Safari on iOS 16.4+ or Chrome on Android.');
            return;
          }

          try {
            const reg = await navigator.serviceWorker.ready;
            const perm = await Notification.requestPermission();
            if (perm !== 'granted') {
              alert('Notification permission was ' + perm + '. Please go to your device Settings > Notifications to allow alerts.');
              return;
            }

            const sub = await reg.pushManager.subscribe({
              userVisibleOnly: true,
              applicationServerKey: urlB64ToUint8Array(KMC_VAPID_PUBLIC)
            });

            const subJson = sub.toJSON();
            const res = await fetch('index.php?register_web_push=1', {
              method: 'POST',
              headers: { 'Content-Type': 'application/json' },
              body: JSON.stringify({
                endpoint: subJson.endpoint,
                keys: subJson.keys,
                device_type: isApple ? 'ios_pwa' : 'web_push',
                device_name: isApple ? 'Apple iPhone' : 'Web Browser'
              })
            });

            const data = await res.json();
            if (data && data.success) {
              alert('✅ iPhone Push Connected!\nA test notification has been dispatched to your device.');
              checkIosPushStatus();
            } else {
              alert('Subscription error: ' + (data.message || 'Unknown error'));
            }
          } catch (err) {
            alert('Failed to subscribe: ' + (err.message || err));
          }
        };

        window.sendTestPushToApple = async function(e) {
          if (e) e.stopPropagation();
          try {
            const res = await fetch('index.php?send_test_push=1');
            const data = await res.json();
            if (data && data.success) {
              alert('🚀 Test Push Sent!\nCheck your iPhone lock screen or notification center.');
            } else {
              alert(data.message || 'Could not send test push.');
            }
          } catch (err) {
            alert('Error sending test push: ' + err.message);
          }
        };

        // Initialize UI & start 10-second live polling
        document.addEventListener('DOMContentLoaded', function() {
          if ('serviceWorker' in navigator) {
            navigator.serviceWorker.register('sw.js').then(function() {
              checkIosPushStatus();
            }).catch(function() {});
          }

          // Register Device for Background Lock-Screen Alerts
          try {
            if (window.KMCAndroid && typeof window.KMCAndroid.getDeviceId === 'function') {
              var devId = window.KMCAndroid.getDeviceId();
              if (typeof window.KMCAndroid.registerAdminAlerts === 'function') {
                window.KMCAndroid.registerAdminAlerts(true);
              }
              fetch('index.php?register_admin_device=1&device_id=' + encodeURIComponent(devId) + '&device_type=android_apk');
            } else {
              var webDevId = localStorage.getItem('kmc_device_id');
              if (!webDevId) {
                webDevId = 'web_' + Math.random().toString(36).substring(2, 12);
                localStorage.setItem('kmc_device_id', webDevId);
              }
              var isApple = /iPhone|iPad|iPod/.test(navigator.userAgent);
              fetch('index.php?register_admin_device=1&device_id=' + encodeURIComponent(webDevId) + '&device_type=' + (isApple ? 'ios_pwa' : 'web_push'));
            }
          } catch(e) {}

          updateSoundBtnUI();
          checkPermBanner();
          checkIosPushStatus();
          pollCompanyNotifications(true);
          setInterval(function() {
            pollCompanyNotifications(true);
          }, 10000);
        });
      })();
    </script>

    <section class="content">
      <!-- Apple iOS Home Screen PWA Push Prompt Banner -->
      <div id="iosHomePushBanner" style="display: none; background: linear-gradient(135deg, #0B132B 0%, #1C2541 100%); color: #FFFFFF; border-radius: 12px; padding: 12px 16px; margin-bottom: 18px; box-shadow: 0 4px 15px rgba(11,19,43,0.15); align-items: center; justify-content: space-between; gap: 12px; border-left: 5px solid #C5A059;">
        <div style="display: flex; align-items: center; gap: 10px;">
          <span style="font-size: 24px;">🍏</span>
          <div>
            <b style="font-size: 13.5px; color: #FFFFFF; display: block;">Enable iPhone Lock-Screen Alerts</b>
            <span style="font-size: 11.5px; color: #CBD5E1;">Receive Stock In/Out, Transfer, and Adjustment alerts directly on your iPhone lock screen even when closed.</span>
          </div>
        </div>
        <button type="button" onclick="subscribeToAppleWebPush(event)" style="background: #C5A059; color: #0B132B; border: none; font-weight: 800; font-size: 12px; padding: 8px 14px; border-radius: 8px; cursor: pointer; white-space: nowrap; box-shadow: 0 2px 6px rgba(197,160,89,0.4);">
          🔔 Enable Push
        </button>
      </div>
      <?php if ($flashMsg = flash()): ?>
        <div class="alert <?= strpos(strtolower($flashMsg), 'error') !== false || strpos(strtolower($flashMsg), 'insufficient') !== false || strpos(strtolower($flashMsg), 'failed') !== false || strpos(strtolower($flashMsg), 'denied') !== false ? 'error' : 'success' ?>">
          <?= h($flashMsg) ?>
        </div>
      <?php endif; ?>
