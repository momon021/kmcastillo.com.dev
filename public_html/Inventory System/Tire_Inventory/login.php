<?php
require_once 'config.php';

if (!function_exists('default_user_permissions')) {
    function default_user_permissions(string $role = 'Staff', string $accessType = 'Full_Access'): array {
        if ($role === 'Admin' || $accessType === 'Company_Admin') {
            return ['catalog' => 1, 'stock_in' => 1, 'stock_out' => 1, 'transfers' => 1, 'adjustments' => 1, 'reports' => 1];
        }
        if ($accessType === 'Reports_Only') {
            return ['catalog' => 0, 'stock_in' => 0, 'stock_out' => 0, 'transfers' => 0, 'adjustments' => 0, 'reports' => 1];
        }
        return ['catalog' => 1, 'stock_in' => 1, 'stock_out' => 1, 'transfers' => 1, 'adjustments' => 1, 'reports' => 1];
    }
}
if (!function_exists('parse_user_permissions')) {
    function parse_user_permissions(?string $json, string $role = 'Staff', string $accessType = 'Full_Access'): array {
        $defaults = default_user_permissions($role, $accessType);
        if ($role === 'Admin' || $accessType === 'Reports_Only' || !$json) return $defaults;
        $decoded = json_decode($json, true);
        if (!is_array($decoded)) return $defaults;
        foreach ($defaults as $k => $v) {
            $defaults[$k] = !empty($decoded[$k]) ? 1 : 0;
        }
        return $defaults;
    }
}

// Detect environment: Android APK, iOS, or Desktop EXE App
$ua = $_SERVER['HTTP_USER_AGENT'] ?? '';

$isAppRequest = (!empty($_GET['app']) && in_array($_GET['app'], ['1', 'apk', 'android']))
    || (strpos($ua, 'KMCInventoryApp') !== false)
    || (strpos($ua, 'KMTireApp') !== false)
    || !empty($_SESSION['is_apk_session']);

if (!empty($_GET['app']) && in_array($_GET['app'], ['1', 'apk', 'android'])) {
    $_SESSION['is_apk_session'] = true;
}

$isIos = (bool)preg_match('/(iPhone|iPad|iPod)/i', $ua);

$isExe = (!empty($_GET['app']) && in_array($_GET['app'], ['exe', 'desktop']))
    || (!empty($_GET['desktop']) && $_GET['desktop'] === '1')
    || !empty($_SESSION['is_desktop_session']);

if ($isExe) {
    $_SESSION['is_desktop_session'] = true;
}

// When logging in on APK, iOS, or Desktop EXE, hide "Back to kmcastillo.com"
$hideBackLink = $isAppRequest || $isIos || $isExe;

if (logged_in()) {
    check_concurrent_session();
    if (logged_in()) {
        if (!$isAppRequest && !$isExe && !empty($_SESSION['tire_portal_user'])) {
            header('Location: ../../KMC_ECO_System/Human%20Resources%20Information%20System/portal_select.php');
        } elseif (is_superadmin()) {
            header('Location: index.php?page=developer');
        } elseif ((current_user()['access_type'] ?? '') === 'Reports_Only') {
            header('Location: index.php?page=reports');
        } else {
            header('Location: index.php?page=dashboard');
        }
        exit;
    }
}

$error = '';
$bioRejected = false; // True when the server did not accept the token saved on this device
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    try {
        $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';

        // Brute-Force Protection: Check failed login attempts in the last 15 minutes from this IP
        $stRate = db()->prepare("
            SELECT COUNT(*) FROM audit_logs
            WHERE ip_address = ?
              AND action = 'Failed login attempt'
              AND created_at >= (NOW() - INTERVAL 15 MINUTE)
        ");
        $stRate->execute([$ip]);
        $recentFailures = (int)$stRate->fetchColumn();

        if ($recentFailures >= 5) {
            throw new Exception('Too many failed login attempts. For security, please wait 15 minutes before trying again.');
        }

        $isBiometricLogin = !empty($_POST['biometric_login']);
        $username = trim($_POST['username'] ?? '');
        $password = $_POST['password'] ?? '';
        $deviceId = preg_replace('/[^a-zA-Z0-9_\-]/', '', trim($_POST['device_id'] ?? ($_COOKIE['kmc_bio_device'] ?? '')));
        $bioToken = trim($_POST['biometric_token'] ?? '');
        $credId   = trim($_POST['cred_id'] ?? '');

        $u = null;
        if ($isBiometricLogin) {
            if ($deviceId === '' || $bioToken === '') {
                throw new Exception('Biometric login is not yet enabled on this device. Please sign in with your password and check "Enable Biometric Login".');
            }
            $sqlBio = "
                SELECT d.token_hash, d.cred_id,
                       u.*,
                       b.name AS branch_name, b.code AS branch_code,
                       c.name AS company_name, c.code AS company_code, c.logo AS company_logo
                FROM user_biometric_devices d
                JOIN users u ON u.id = d.user_id
                LEFT JOIN branches b ON b.id = u.branch_id
                LEFT JOIN companies c ON c.id = u.company_id
                WHERE d.device_id = ?
            ";
            $bioParams = [$deviceId];
            if ($username !== '') {
                $sqlBio .= " AND u.username = ?";
                $bioParams[] = $username;
            }
            $sqlBio .= " ORDER BY d.last_used_at DESC LIMIT 1";

            $stBio = db()->prepare($sqlBio);
            $stBio->execute($bioParams);
            $bioRow = $stBio->fetch();
            if ($bioRow && password_verify($bioToken, $bioRow['token_hash'])) {
                $u = $bioRow;
                $username = $u['username'];
                db()->prepare("UPDATE user_biometric_devices SET last_used_at = NOW() WHERE device_id = ? AND user_id = ?")
                    ->execute([$deviceId, (int)$u['id']]);
            } else {
                // Diagnose WHY the device was rejected so it can be fixed quickly
                if (!$bioRow) {
                    $stDiag = db()->prepare("SELECT COUNT(*) FROM user_biometric_devices WHERE device_id = ?");
                    $stDiag->execute([$deviceId]);
                    $diagCode = ((int)$stDiag->fetchColumn() > 0) ? 'B2-wrong-account' : 'B1-device-not-registered';
                } else {
                    $diagCode = 'B3-token-mismatch';
                }
                log_audit('Failed login attempt', null, 'Biometric rejected [' . $diagCode . '] device: ' . mb_substr($deviceId, 0, 40) . ' user: ' . mb_substr($username, 0, 40));
                $bioRejected = true;
                throw new Exception('Biometric session expired or not recognized (' . $diagCode . '). Please sign in once with your password and check "Enable Biometric Login".');
            }
        } else {
            if ($username === '' || $password === '') {
                throw new Exception('Please enter both username and password.');
            }

            // Option B: Primary Authentication via Unified Central Auth DB (u893272946_kmc_eco_db.users)
            $centralAuthFile = __DIR__ . '/../../KMC_ECO_System/shared/central_auth.php';
            if (is_file($centralAuthFile)) {
                require_once $centralAuthFile;
                $cAuth = kmc_central_authenticate($username, $password);
                if (!empty($cAuth['inactive'])) {
                    log_audit('Blocked inactive login', null, 'Inactive central account: ' . mb_substr($username, 0, 60));
                    throw new Exception('This user account has been deactivated. Please contact your Company Administrator.');
                }
                if (!empty($cAuth['ok']) && !empty($cAuth['user'])) {
                    $resolved = kmc_central_resolve_tire_profile(db(), $cAuth['user']);
                    if ($resolved) {
                        $u = $resolved;
                    } else {
                        log_audit('Blocked unauthorized Tire login', null, 'No Tire Inventory access in Access Control: ' . mb_substr($username, 0, 60));
                        throw new Exception('Access Denied: Your account does not have Tire Inventory access enabled. Contact your Administrator.');
                    }
                }
            }

            // Fallback: Direct local tax_accounting_inventory.users check (standalone deployments)
            if (!$u) {
                $s = db()->prepare('
                    SELECT u.*, 
                           b.name AS branch_name, b.code AS branch_code,
                           c.name AS company_name, c.code AS company_code, c.logo AS company_logo
                    FROM users u
                    LEFT JOIN branches b ON b.id = u.branch_id
                    LEFT JOIN companies c ON c.id = u.company_id
                    WHERE (u.username = ? OR LOWER(u.email) = LOWER(?))
                    LIMIT 1
                ');
                $s->execute([$username, $username]);
                $candidate = $s->fetch();
                if ($candidate && password_verify($password, $candidate['password'])) {
                    $u = $candidate;
                }
            }
        }

        if ($u) {
            if (($u['status'] ?? 'Active') === 'Inactive') {
                log_audit('Blocked inactive login', null, 'Inactive username: ' . mb_substr($username, 0, 60));
                throw new Exception('This user account has been deactivated. Please contact your Company Administrator.');
            }

            session_regenerate_id(true);
            $currentSessionId = session_id();
            if (empty($currentSessionId)) {
                $currentSessionId = bin2hex(random_bytes(32));
            }
            $_SESSION['auth_session_id'] = $currentSessionId;

            try {
                $db = db();
                try {
                    $db->prepare("UPDATE users SET current_session_id = ? WHERE id = ?")->execute([$currentSessionId, (int)$u['id']]);
                } catch (Throwable $colErr) {
                    // Self-heal: Ensure current_session_id column exists if table wasn't migrated
                    $db->exec("ALTER TABLE users ADD COLUMN current_session_id VARCHAR(128) NULL AFTER status");
                    $db->prepare("UPDATE users SET current_session_id = ? WHERE id = ?")->execute([$currentSessionId, (int)$u['id']]);
                }
            } catch (Throwable $e) {}

            $accessType = $u['access_type'] ?? ($u['role'] === 'Admin' ? 'Company_Admin' : 'Full_Access');
            $parsedPerms = parse_user_permissions($u['permissions'] ?? null, $u['role'], $accessType);

            $branchDisplayName = $u['branch_name'] ?? null;
            if (!$branchDisplayName) {
                $branchDisplayName = !empty($u['company_id']) ? 'All Company Branches' : 'Consolidated Head Office';
            }

            $_SESSION['user'] = [
                'id'           => (int)$u['id'],
                'name'         => $u['name'],
                'username'     => $u['username'],
                'email'        => $u['email'] ?? '',
                'role'         => $u['role'],
                'access_type'  => $accessType,
                'permissions'  => $parsedPerms,
                'company_id'   => $u['company_id'] ? (int)$u['company_id'] : null,
                'branch_id'    => $u['branch_id'] ? (int)$u['branch_id'] : null,
                'company_name' => $u['company_name'] ?? 'All Companies',
                'branch_name'  => $branchDisplayName,
                'company_logo' => $u['company_logo'] ?? null
            ];

            // Reset scope filter session
            unset($_SESSION['admin_company_filter']);
            unset($_SESSION['admin_branch_filter']);
            unset($_SESSION['staff_branch_filter']);
            $_SESSION['fresh_login'] = true;
            $_SESSION['last_activity_time'] = time();

            log_audit(
                $isBiometricLogin ? 'User logged in (Biometrics)' : 'User logged in',
                $u['branch_id'] ? (int)$u['branch_id'] : null,
                $isBiometricLogin ? 'Biometric authentication verified' : 'Session started'
            );

            // Remember Username cookie (30 days)
            if (!empty($_POST['remember_username']) || $isBiometricLogin || !empty($_POST['enable_biometric'])) {
                setcookie('kmc_remember_username', $u['username'], time() + (86400 * 30), '/', '', false, false);
            } else {
                setcookie('kmc_remember_username', '', time() - 3600, '/', '', false, false);
            }

            // Enroll Biometric Login on this device if requested
            $enrolledBioPayload = null;
            if (!empty($_POST['enable_biometric'])) {
                if ($deviceId === '') {
                    $deviceId = 'dev_' . bin2hex(random_bytes(16));
                }
                $newBioToken = bin2hex(random_bytes(32));
                $tokenHash = password_hash($newBioToken, PASSWORD_DEFAULT);
                $uaLabel = mb_substr($_SERVER['HTTP_USER_AGENT'] ?? 'Mobile/Tablet Device', 0, 115);

                $stEnroll = db()->prepare("
                    INSERT INTO user_biometric_devices (user_id, device_id, token_hash, cred_id, device_name)
                    VALUES (?, ?, ?, ?, ?)
                    ON DUPLICATE KEY UPDATE
                        token_hash = VALUES(token_hash),
                        cred_id = COALESCE(NULLIF(VALUES(cred_id), ''), cred_id),
                        device_name = VALUES(device_name),
                        last_used_at = NOW()
                ");
                $stEnroll->execute([(int)$u['id'], $deviceId, $tokenHash, $credId ?: null, $uaLabel]);

                setcookie('kmc_bio_device', $deviceId, time() + (86400 * 90), '/', '', false, false);
                $enrolledBioPayload = [
                    'username'        => $u['username'],
                    'display_name'    => $u['name'],
                    'device_id'       => $deviceId,
                    'biometric_token' => $newBioToken
                ];
                $_SESSION['newly_enrolled_biometric'] = $enrolledBioPayload;
            }

            // Bridge Tire Inventory user into KMC Ecosystem Portal Hub (portal_select.php)
            $cCodeUpper = strtoupper((string)($u['company_code'] ?? ''));
            $portalCompKey = 'sun_maru';
            $portalCompName = (string)($u['company_name'] ?? 'Tire Inventory');
            if ($cCodeUpper === 'MARPE') {
                $portalCompKey = 'marpe_logistics';
                $portalCompName = 'Marpe Logistics Corp';
            } elseif ($cCodeUpper === 'SUNMARU') {
                $portalCompKey = 'sun_maru';
                $portalCompName = 'Sun Maru Enterprise';
            } elseif ($cCodeUpper === 'CMR8') {
                $portalCompKey = 'cmr8';
                $portalCompName = 'CMR8';
            } elseif (empty($u['company_id'])) {
                $portalCompKey = 'all_tire';
                $portalCompName = 'Sun Maru, Marpe & CMR8 (All Tire Branches)';
            }

            $_SESSION['tire_portal_user'] = [
                'id'           => (int)$u['id'],
                'name'         => (string)$u['name'],
                'username'     => (string)$u['username'],
                'email'        => (string)($u['email'] ?: ($u['username'] . '@tire.kmc')),
                'role'         => (string)$u['role'],
                'access_type'  => (string)$accessType,
                'company_id'   => $u['company_id'] ? (int)$u['company_id'] : null,
                'company_key'  => $portalCompKey,
                'company_name' => $portalCompName,
                'branch_name'  => (string)$branchDisplayName,
                'login_at'     => date('Y-m-d H:i:s'),
            ];

            // Post-login redirect: Web browser Inventory users land on the KMC Ecosystem Landing Page (portal_select.php)
            if (!$isAppRequest && !$isExe) {
                $targetRedirect = '../../KMC_ECO_System/Human%20Resources%20Information%20System/portal_select.php';
            } elseif (is_superadmin()) {
                $targetRedirect = 'index.php?page=developer';
            } elseif ($accessType === 'Reports_Only') {
                $targetRedirect = 'index.php?page=reports';
            } else {
                $targetRedirect = 'index.php?page=dashboard';
            }

            if (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest') {
                header('Content-Type: application/json; charset=UTF-8');
                $ajaxRedirect = $targetRedirect;
                $referer = $_SERVER['HTTP_REFERER'] ?? '';
                if ($referer && strpos($referer, 'Tire_Inventory') === false) {
                    if (strpos($targetRedirect, '../../KMC_ECO_System/') === 0) {
                        $ajaxRedirect = substr($targetRedirect, 6);
                    } else {
                        $ajaxRedirect = 'Inventory System/Tire_Inventory/' . $targetRedirect;
                    }
                }
                echo json_encode([
                    'success'    => true,
                    'redirect'   => $ajaxRedirect,
                    'biometric'  => $enrolledBioPayload
                ]);
                exit;
            }

            header('Location: ' . $targetRedirect);
            exit;
        }

        log_audit('Failed login attempt', null, 'Username attempted: ' . mb_substr($username, 0, 60));
        $error = 'Incorrect username or password. Please try again.';
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }

    if (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest') {
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode([
            'success' => false,
            'message' => $error
        ]);
        exit;
    }
}

$savedUsername = $_POST['username'] ?? ($_COOKIE['kmc_remember_username'] ?? '');
$rememberChecked = isset($_POST['username']) ? !empty($_POST['remember_username']) : isset($_COOKIE['kmc_remember_username']);
?>
<!doctype html>
<html lang="en">
<head>
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <meta charset="utf-8">
  <title>Sign In | KM Castillo Inventory System</title>
  <link rel="icon" type="image/png" href="assets/images/logo.png">
  <link rel="apple-touch-icon" href="assets/images/apple-touch-icon.png">
  <meta name="apple-mobile-web-app-capable" content="yes">
  <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
  <meta name="apple-mobile-web-app-title" content="KM Castillo">
  <link rel="manifest" href="manifest.json">
  <meta name="theme-color" content="#0B132B">
  <link rel="stylesheet" href="assets/style.css">
  <style>
    .bio-mobile-only {
      display: none !important;
    }
    @media (max-width: 1024px), (hover: none) and (pointer: coarse) {
      .bio-mobile-only {
        display: flex !important;
      }
    }
    body.is-kmc-apk .bio-mobile-only {
      display: flex !important;
    }

    /* Hide 'Back to kmcastillo.com' on APK, iOS, or EXE standalone desktop app */
    body.is-kmc-apk #backToWebsiteWrapper,
    body.is-kmc-ios #backToWebsiteWrapper,
    body.is-kmc-exe #backToWebsiteWrapper,
    body.is-standalone-app #backToWebsiteWrapper {
      display: none !important;
    }
    @media all and (display-mode: standalone) {
      #backToWebsiteWrapper {
        display: none !important;
      }
    }
    @media all and (display-mode: window-controls-overlay) {
      #backToWebsiteWrapper {
        display: none !important;
      }
    }
    @media all and (display-mode: minimal-ui) {
      #backToWebsiteWrapper {
        display: none !important;
      }
    }
    .login-pw-wrap {
      position: relative;
      width: 100%;
    }
    .login-pw-wrap input {
      width: 100%;
      padding-right: 44px !important;
      box-sizing: border-box;
    }
    .login-pw-toggle {
      position: absolute;
      right: 8px;
      top: 50%;
      transform: translateY(-50%);
      background: transparent;
      border: none;
      color: #64748B;
      cursor: pointer;
      width: 34px;
      height: 34px;
      display: inline-flex;
      align-items: center;
      justify-content: center;
      border-radius: 8px;
      padding: 0;
      -webkit-tap-highlight-color: transparent;
      transition: color 0.15s ease, background 0.15s ease;
    }
    .login-pw-toggle:hover,
    .login-pw-toggle:focus {
      color: #0B132B;
      background: #F1F5F9;
      outline: none;
    }
    @media (max-width: 768px) {
      #login_username,
      #login_password {
        font-size: 16px !important; /* Prevents iOS Safari auto-zoom on focus */
      }
    }
  </style>
</head>
<body class="login-bg <?= $isAppRequest ? 'is-kmc-apk' : '' ?> <?= $isIos ? 'is-kmc-ios' : '' ?> <?= $isExe ? 'is-kmc-exe' : '' ?>">
  <main class="login-card" style="max-width: 400px;">
    <div style="background: #0B132B; padding: 12px 18px; border-radius: 12px; margin-bottom: 22px; display: inline-block;">
      <img src="assets/images/logo.png" alt="KM Castillo Tax & Accounting Services" class="login-brand-logo" style="margin: 0; max-height: 48px;">
    </div>

    <?php if (isset($_GET['reason']) && $_GET['reason'] === 'browser_close'): ?>
      <div class="alert" style="margin-bottom: 16px; background: #EFF6FF; border-left: 4px solid #3B82F6; color: #1E40AF; padding: 10px 14px; font-size: 12.5px; border-radius: 6px; text-align: left; line-height: 1.45;">
        🔒 <b>Session Closed:</b> You were automatically signed out because the browser was closed. Please log in again.
      </div>
    <?php elseif (isset($_GET['reason']) && $_GET['reason'] === 'timeout'): ?>
      <div class="alert" style="margin-bottom: 16px; background: #FFFBEB; border-left: 4px solid #F59E0B; color: #92400E; padding: 10px 14px; font-size: 12.5px; border-radius: 6px; text-align: left; line-height: 1.45;">
        ⏱️ <b>Session Timed Out:</b> You were signed out due to inactivity. Please log in again.
      </div>
    <?php elseif (isset($_GET['reason']) && $_GET['reason'] === 'logged_out'): ?>
      <div class="alert" style="margin-bottom: 16px; background: #F0FDF4; border-left: 4px solid #22C55E; color: #166534; padding: 10px 14px; font-size: 12.5px; border-radius: 6px; text-align: left; line-height: 1.45;">
        ✓ You have been signed out successfully.
      </div>
    <?php elseif (isset($_GET['reason']) && $_GET['reason'] === 'concurrent_login'): ?>
      <div class="alert" style="margin-bottom: 16px; background: #FEF2F2; border-left: 4px solid #EF4444; color: #991B1B; padding: 12px 14px; font-size: 12.5px; border-radius: 6px; text-align: left; line-height: 1.45;">
        📱 <b>Signed Out on This Device:</b> Your account was signed in on another device. For security, only one active device is permitted at a time.
      </div>
    <?php endif; ?>

    <?php if ($error): ?>
      <div class="alert error" style="margin-bottom: 16px;"><?= h($error) ?></div>
    <?php endif; ?>
    <div id="bioClientAlert" class="alert error" style="display: none; margin-bottom: 16px;"></div>

    <!-- Alert for iOS In-App Browser (Messenger / Instagram / WhatsApp) -->
    <div id="iosInAppNotice" style="display: none; margin-bottom: 16px; background: #FFFBEB; border: 1.5px solid #F59E0B; border-radius: 10px; padding: 10px 12px; font-size: 12px; text-align: left; color: #78350F; line-height: 1.45;">
      <b>🧭 In-App Browser Detected:</b> To install to your iPhone Home Screen and use Face ID, tap the <b>three dots (...)</b> or <b>Share icon (📤)</b> in the corner and select <b>"Open in Safari"</b>.
    </div>

    <form method="post" id="standaloneLoginForm">
      <input type="hidden" name="biometric_login" id="biometric_login_flag" value="0">
      <input type="hidden" name="device_id" id="bio_device_id" value="">
      <input type="hidden" name="biometric_token" id="bio_token_input" value="">
      <input type="hidden" name="cred_id" id="bio_cred_id" value="">

      <label>
        Username
        <input id="login_username" name="username" required placeholder="Enter your username" value="<?= h($savedUsername) ?>" autocomplete="username" autocapitalize="off" autocorrect="off" spellcheck="false">
      </label>

      <label>
        Password
        <div class="login-pw-wrap">
          <input type="password" id="login_password" name="password" required placeholder="Enter your password" autocomplete="current-password" autocapitalize="off" autocorrect="off" spellcheck="false">
          <button type="button" id="toggleLoginPwBtn" class="login-pw-toggle" onclick="toggleLoginPasswordVisibility()" aria-label="Show password" title="Show/Hide Password">
            <svg id="loginPwEyeShow" style="width: 20px; height: 20px; fill: currentColor;" viewBox="0 0 24 24"><path d="M12 4.5C7 4.5 2.73 7.61 1 12c1.73 4.39 6 7.5 11 7.5s9.27-3.11 11-7.5c-1.73-4.39-6-7.5-11-7.5zM12 17c-2.76 0-5-2.24-5-5s2.24-5 5-5 5 2.24 5 5-2.24 5-5 5zm0-8c-1.66 0-3 1.34-3 3s1.34 3 3 3 3-1.34 3-3-1.34-3-3-3z"/></svg>
            <svg id="loginPwEyeHide" style="width: 20px; height: 20px; fill: currentColor; display: none;" viewBox="0 0 24 24"><path d="M12 7c2.76 0 5 2.24 5 5 0 .65-.13 1.26-.36 1.83l2.92 2.92c1.51-1.26 2.7-2.89 3.43-4.75-1.73-4.39-6-7.5-11-7.5-1.4 0-2.74.25-3.98.7l2.16 2.16C10.74 7.13 11.35 7 12 7zM2 4.27l2.28 2.28.46.46C3.08 8.3 1.78 10.02 1 12c1.73 4.39 6 7.5 11 7.5 1.55 0 3.03-.3 4.38-.84l.42.42L19.73 22 21 20.73 3.27 3 2 4.27zM7.53 9.8l1.55 1.55c-.05.21-.08.43-.08.65 0 1.66 1.34 3 3 3 .22 0 .44-.03.65-.08l1.55 1.55c-.67.33-1.41.53-2.2.53-2.76 0-5-2.24-5-5 0-.79.2-1.53.53-2.2zm4.31-.78l3.15 3.15.02-.16c0-1.66-1.34-3-3-3l-.17.01z"/></svg>
          </button>
        </div>
      </label>

      <div style="display: flex; flex-direction: column; gap: 6px; margin: 2px 0 8px;">
        <label style="display: flex; align-items: center; gap: 8px; flex-direction: row; font-weight: 500; font-size: 13px; color: #334155; cursor: pointer; margin: 0; user-select: none;">
          <input type="checkbox" id="remember_username" name="remember_username" value="1" <?= $rememberChecked ? 'checked' : '' ?> style="width: 16px; height: 16px; margin: 0; accent-color: #0B132B; cursor: pointer;">
          <span>Remember Username</span>
        </label>

        <div id="enable_biometric_wrapper" style="display: flex; flex-direction: column; gap: 4px;">
          <label style="display: flex; align-items: center; gap: 8px; flex-direction: row; font-weight: 500; font-size: 13px; color: #0B132B; cursor: pointer; margin: 0; user-select: none;">
            <input type="checkbox" id="enable_biometric" name="enable_biometric" value="1" style="width: 16px; height: 16px; margin: 0; accent-color: #0B132B; cursor: pointer;">
            <span>Enable Biometric Login (1-Time Setup)</span>
          </label>
          <small style="font-size: 11px; color: #64748B; margin-left: 24px; display: block; line-height: 1.35;">
            Confirm with your password once. From then on, sign in with 1 touch of your Fingerprint or Face.
          </small>
        </div>
      </div>

      <button type="submit" class="btn primary" style="width: 100%; margin-top: 4px;">Sign In</button>

      <button type="button" id="biometricSignInBtn" onclick="triggerBiometricLogin()" style="width: 100%; margin-top: 10px; padding: 12px 14px; border-radius: 10px; border: 1.5px solid #0B132B; background: #F8FAFC; color: #0B132B; font-size: 13.5px; font-weight: 700; display: none; align-items: center; justify-content: center; gap: 8px; cursor: pointer; transition: all 0.15s ease;">
        <svg style="width: 20px; height: 20px; fill: #C5A059; flex-shrink: 0;" viewBox="0 0 24 24">
          <path d="M17.81 4.47c-.08 0-.16-.02-.23-.06C15.66 3.42 14 3 12.01 3c-1.98 0-3.86.47-5.57 1.41-.24.13-.54.04-.68-.2-.13-.24-.04-.55.2-.68C7.82 2.52 9.86 2 12.01 2c2.13 0 3.99.47 6.03 1.52.25.13.34.43.21.67-.09.18-.26.28-.44.28zM3.5 9.72c-.1 0-.2-.03-.29-.09-.23-.16-.28-.47-.12-.7.99-1.4 2.25-2.5 3.75-3.27C9.98 4.04 14 4.03 17.15 5.65c1.5.77 2.76 1.86 3.75 3.25.16.22.11.54-.12.7-.23.16-.54.11-.7-.12-.9-1.26-2.04-2.25-3.39-2.94-2.87-1.47-6.54-1.47-9.4.01-1.36.7-2.5 1.7-3.4 2.96-.08.14-.23.21-.39.21zm6.25 12.07c-.13 0-.26-.05-.35-.15-.87-.87-1.34-1.43-2.01-2.64-.69-1.23-1.05-2.73-1.05-4.34 0-2.97 2.54-5.39 5.66-5.39s5.66 2.42 5.66 5.39c0 .28-.22.5-.5.5s-.5-.22-.5-.5c0-2.42-2.09-4.39-4.66-4.39-2.57 0-4.66 1.97-4.66 4.39 0 1.44.32 2.77.93 3.85.64 1.15 1.08 1.64 1.85 2.42.19.2.19.51 0 .71-.11.1-.24.15-.37.15zm7.17-1.85c-1.19 0-2.24-.3-3.1-.89-1.49-1.01-2.38-2.65-2.38-4.39 0-.28.22-.5.5-.5s.5.22.5.5c0 1.41.72 2.74 1.94 3.56.71.48 1.54.71 2.54.71.26 0 .64-.03 1.04-.1.27-.05.53.13.58.41.05.27-.13.53-.41.58-.57.11-1.07.12-1.21.12zM14.91 22c-.04 0-.09-.01-.13-.02-1.59-.44-2.63-1.03-3.72-2.1-1.4-1.39-2.17-3.24-2.17-5.22 0-1.62 1.38-2.94 3.08-2.94 1.7 0 3.08 1.32 3.08 2.94 0 1.07.93 1.94 2.08 1.94s2.08-.87 2.08-1.94c0-3.77-3.25-6.83-7.25-6.83-2.84 0-5.44 1.58-6.61 4.03-.39.81-.59 1.76-.59 2.8 0 .78.07 2.01.67 3.61.1.26-.03.55-.29.64-.26.1-.55-.04-.64-.29-.49-1.31-.73-2.61-.73-3.96 0-1.2.23-2.29.68-3.24 1.33-2.79 4.28-4.6 7.51-4.6 4.55 0 8.25 3.51 8.25 7.83 0 1.62-1.38 2.94-3.08 2.94s-3.08-1.32-3.08-2.94c0-1.07-.93-1.94-2.08-1.94s-2.08.87-2.08 1.94c0 1.71.66 3.31 1.87 4.51.95.94 1.86 1.46 3.27 1.85.27.07.42.35.35.61-.05.23-.26.38-.48.38z"/>
        </svg>
        <span id="biometricSignInBtnText">Sign In with Biometrics</span>
      </button>
    </form>

    <?php
      $host = strtolower($_SERVER['HTTP_HOST'] ?? '');
      $isLocalSite = in_array($host, ['localhost', '127.0.0.1', '::1']) || strpos($host, 'localhost:') === 0 || strpos($host, '127.0.0.1:') === 0;
      $homeLink = $isLocalSite ? '../../index.php' : 'https://kmcastillo.com/';
    ?>
    <?php if (!$hideBackLink): ?>
    <div id="backToWebsiteWrapper" style="text-align: center; margin-top: 18px; padding-top: 14px; border-top: 1px solid #E2E8F0;">
      <a href="<?= h($homeLink) ?>" style="font-size: 12.5px; font-weight: 600; color: #64748B; text-decoration: none; display: inline-flex; align-items: center; gap: 6px; transition: color 0.15s ease;" onmouseover="this.style.color='#0B132B'" onmouseout="this.style.color='#64748B'">
        <svg style="width: 14px; height: 14px; fill: currentColor;" viewBox="0 0 24 24"><path d="M20 11H7.83l5.59-5.59L12 4l-8 8 8 8 1.41-1.41L7.83 13H20v-2z"/></svg>
        <span>Back to kmcastillo.com</span>
      </a>
    </div>
    <?php endif; ?>
  </main>
  <script>
    function getOrCreateBioDeviceId() {
      try {
        let devId = localStorage.getItem('kmc_bio_device_id');
        if (!devId) {
          const arr = new Uint8Array(16);
          if (window.crypto && window.crypto.getRandomValues) {
            window.crypto.getRandomValues(arr);
            devId = 'dev_' + Array.from(arr).map(b => b.toString(16).padStart(2, '0')).join('');
          } else {
            devId = 'dev_' + Math.random().toString(36).substring(2) + Date.now().toString(36);
          }
          localStorage.setItem('kmc_bio_device_id', devId);
        }
        return devId;
      } catch (e) {
        return 'dev_default';
      }
    }

    function bufToBase64Url(buf) {
      const bytes = new Uint8Array(buf);
      let bin = '';
      for (let i = 0; i < bytes.byteLength; i++) bin += String.fromCharCode(bytes[i]);
      return btoa(bin).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
    }

    function base64UrlToBuf(str) {
      let b64 = str.replace(/-/g, '+').replace(/_/g, '/');
      while (b64.length % 4) b64 += '=';
      const bin = atob(b64);
      const bytes = new Uint8Array(bin.length);
      for (let i = 0; i < bin.length; i++) bytes[i] = bin.charCodeAt(i);
      return bytes.buffer;
    }

    // Callback invoked by the Native Android APK BiometricPrompt upon successful fingerprint/face scan
    window.onKMCBiometricSuccess = function(username, deviceId, bioToken) {
      const uField = document.getElementById('login_username');
      const pField = document.getElementById('login_password');
      const bFlag = document.getElementById('biometric_login_flag');
      const dField = document.getElementById('bio_device_id');
      const tField = document.getElementById('bio_token_input');
      const lForm = document.getElementById('standaloneLoginForm');

      if (uField && username) uField.value = username;
      if (pField) pField.removeAttribute('required');
      if (bFlag) bFlag.value = '1';
      if (dField) dField.value = deviceId || getOrCreateBioDeviceId();
      if (tField) tField.value = bioToken || '';
      if (lForm) lForm.submit();
    };

    window.onKMCBiometricError = function(msg) {
      const alertEl = document.getElementById('bioClientAlert');
      if (alertEl && msg) {
        alertEl.textContent = msg;
        alertEl.style.display = 'block';
      }
    };

    async function createWebAuthnPasskeyIfAvailable(username) {
      if (!window.PublicKeyCredential || !navigator.credentials || !navigator.credentials.create) {
        return '';
      }
      try {
        const challenge = new Uint8Array(32);
        window.crypto.getRandomValues(challenge);
        const userIdBytes = new TextEncoder().encode(username || 'kmc_user');
        const host = window.location.hostname;
        const rpObj = { name: 'KM Castillo Inventory' };
        if (host && host !== 'localhost' && !/^(\d{1,3}\.){3}\d{1,3}$/.test(host)) {
          rpObj.id = host;
        }

        const cred = await navigator.credentials.create({
          publicKey: {
            challenge: challenge,
            rp: rpObj,
            user: {
              id: userIdBytes,
              name: username || 'kmc_user',
              displayName: username || 'KM Castillo User'
            },
            pubKeyCredParams: [
              { type: 'public-key', alg: -7 },   // ES256 (Apple Face ID standard)
              { type: 'public-key', alg: -257 }  // RS256
            ],
            authenticatorSelection: {
              authenticatorAttachment: 'platform',
              residentKey: 'preferred',
              userVerification: 'required'
            },
            timeout: 60000
          }
        });
        if (cred && cred.rawId) {
          const cid = bufToBase64Url(cred.rawId);
          localStorage.setItem('kmc_bio_cred_id', cid);
          return cid;
        }
      } catch (e) {}
      return '';
    }

    async function triggerBiometricLogin() {
      const alertEl = document.getElementById('bioClientAlert');
      if (alertEl) alertEl.style.display = 'none';

      // 1. Native Android APK BiometricPrompt Bridge
      if (window.KMCAndroid && typeof window.KMCAndroid.promptBiometricLogin === 'function') {
        window.KMCAndroid.promptBiometricLogin();
        return;
      }

      // 2. Mobile / Tablet Browser Biometric (WebAuthn Platform Fingerprint / Face ID)
      const savedToken = localStorage.getItem('kmc_bio_token') || '';
      const savedDevice = localStorage.getItem('kmc_bio_device_id') || '';
      const savedUser = localStorage.getItem('kmc_bio_username') || localStorage.getItem('kmc_saved_username') || '';
      const savedCredId = localStorage.getItem('kmc_bio_cred_id') || '';

      // On iOS / Safari: if a Passkey was never created on this device, do NOT call get() or iOS shows the QR Code sheet
      if (!savedToken || !savedDevice || (!window.KMCAndroid && !savedCredId)) {
        const enableBox = document.getElementById('enable_biometric');
        if (enableBox) enableBox.checked = true;
        window.onKMCBiometricError('To set up Face ID / Biometrics on this iPhone: Enter your Username & Password below with "Enable Biometric Login" checked, then tap Sign In once to register your Face ID.');
        const pField = document.getElementById('login_password');
        const uField = document.getElementById('login_username');
        if (uField && !uField.value) uField.focus();
        else if (pField) pField.focus();
        return;
      }

      if (window.PublicKeyCredential && navigator.credentials && navigator.credentials.get) {
        try {
          const challenge = new Uint8Array(32);
          window.crypto.getRandomValues(challenge);
          const getOpts = {
            publicKey: {
              challenge: challenge,
              userVerification: 'required',
              timeout: 45000
            }
          };
          if (savedCredId) {
            getOpts.publicKey.allowCredentials = [{
              type: 'public-key',
              id: base64UrlToBuf(savedCredId),
              transports: ['internal']
            }];
          }
          await navigator.credentials.get(getOpts);
          window.onKMCBiometricSuccess(savedUser, savedDevice, savedToken);
          return;
        } catch (err) {
          window.onKMCBiometricError('Biometric scan was cancelled or not verified. Please try again or sign in with your password.');
          return;
        }
      }

      window.onKMCBiometricError('Biometric sensor requires HTTPS or the KM Castillo Android APK.');
    }

    try {
      sessionStorage.removeItem('kmc_session_active');
      if (window.KMCAndroid || navigator.userAgent.indexOf('KMCInventoryApp') !== -1) {
        document.body.classList.add('is-kmc-apk');
      }

      // Detect iOS Device (iPhone, iPad, iPod)
      const uaStr = navigator.userAgent || '';
      const isIosDevice = /iPad|iPhone|iPod/.test(uaStr) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
      if (isIosDevice) {
        document.body.classList.add('is-kmc-ios');
      }

      // Detect Standalone Application Window (Desktop EXE or Installed PWA)
      const isStandaloneWindow = window.matchMedia('(display-mode: standalone)').matches
        || window.matchMedia('(display-mode: window-controls-overlay)').matches
        || window.matchMedia('(display-mode: minimal-ui)').matches
        || (window.navigator && window.navigator.standalone === true)
        || window.location.search.indexOf('app=') !== -1
        || window.location.search.indexOf('desktop=') !== -1;

      if (isStandaloneWindow) {
        document.body.classList.add('is-standalone-app');
      }

      // Hide 'Back to kmcastillo.com' immediately on APK, iOS, or EXE Desktop App
      if (isIosDevice || window.KMCAndroid || isStandaloneWindow || navigator.userAgent.indexOf('KMCInventoryApp') !== -1) {
        const backLink = document.getElementById('backToWebsiteWrapper');
        if (backLink) backLink.style.display = 'none';
      }

      // Detect iOS In-App Browser (Messenger / Instagram / WhatsApp)
      const isFbOrInsta = uaStr.indexOf('FBAN') > -1 || uaStr.indexOf('FBAV') > -1 || uaStr.indexOf('FB_IAB') > -1 || uaStr.indexOf('Instagram') > -1;
      const isGenericIosWebview = !('standalone' in window.navigator && window.navigator.standalone) && !window.safari;
      if (isIosDevice && (isFbOrInsta || (isGenericIosWebview && !window.safari))) {
        const iabNotice = document.getElementById('iosInAppNotice');
        if (iabNotice) iabNotice.style.display = 'block';
      }

      if ('serviceWorker' in navigator) {
        navigator.serviceWorker.register('sw.js').catch(function() {});
      }

      const devInput = document.getElementById('bio_device_id');
      if (devInput) devInput.value = getOrCreateBioDeviceId();

      const uField = document.getElementById('login_username');
      const pField = document.getElementById('login_password');
      const rCheck = document.getElementById('remember_username');
      const enCheck = document.getElementById('enable_biometric');
      const enWrapper = document.getElementById('enable_biometric_wrapper');
      const bioBtn = document.getElementById('biometricSignInBtn');
      const bioBtnText = document.getElementById('biometricSignInBtnText');
      const storedUser = localStorage.getItem('kmc_saved_username') || localStorage.getItem('kmc_bio_username');
      const bioSavedUser = localStorage.getItem('kmc_bio_username') || localStorage.getItem('kmc_saved_username') || '';
      const isMobile = window.matchMedia('(max-width: 1024px)').matches || ('ontouchstart' in window) || !!(window.KMCAndroid);
      // If the server just rejected this device's saved token, purge stale tokens from both localStorage and native APK vault
      const bioRejected = <?= $bioRejected ? 'true' : 'false' ?>;
      if (bioRejected) {
        try {
          ['kmc_bio_token', 'kmc_bio_cred_id', 'kmc_bio_username', 'kmc_bio_device_id'].forEach(function(k) { localStorage.removeItem(k); });
          if (window.KMCAndroid && typeof window.KMCAndroid.saveBiometricCredentials === 'function') {
            window.KMCAndroid.saveBiometricCredentials('', '', '');
          }
        } catch (err) {}
      }
      const hasBio = bioRejected ? false : (window.KMCAndroid
        ? !!(window.KMCAndroid.hasBiometricToken && window.KMCAndroid.hasBiometricToken())
        : !!(localStorage.getItem('kmc_bio_token') && localStorage.getItem('kmc_bio_cred_id')));

      if (uField && !uField.value && storedUser) {
        uField.value = storedUser;
        if (rCheck) rCheck.checked = true;
      }

      // Only autofocus password on Desktop PC (not mobile/tablet, to avoid soft keyboard jumping up)
      if (!isMobile && !hasBio && uField && uField.value && pField) {
        pField.focus();
      }

      if (hasBio) {
        // Display the biometric sign in button cleanly
        if (bioBtn) {
          bioBtn.style.display = 'inline-flex';
        }
        if (bioBtnText && bioSavedUser) {
          bioBtnText.textContent = 'Sign In as ' + bioSavedUser + ' (Biometrics)';
        }

        // Keep the 1-time setup checkbox visible and pre-checked so signing in with password always refreshes the token
        if (enWrapper) {
          enWrapper.style.display = 'flex';
          const enLabel = enWrapper.querySelector('span');
          if (enLabel) enLabel.textContent = 'Keep Biometric Login Synced (Fingerprint / Face)';
        }
        if (enCheck) enCheck.checked = true;

        // Auto-prompt biometrics on mobile/APK launch only if not kicked and not rejected
        var isConcurrentKick = window.location.search.indexOf('reason=concurrent_login') !== -1;
        if (!isConcurrentKick && !bioRejected) {
          setTimeout(function() {
            if (typeof triggerBiometricLogin === 'function' && !sessionStorage.getItem('kmc_bio_prompted')) {
              sessionStorage.setItem('kmc_bio_prompted', '1');
              triggerBiometricLogin();
            }
          }, 400);
        }
      } else {
        // Not yet enabled on this device: show the 1-time setup checkbox and pre-check on mobile
        if (enWrapper) {
          enWrapper.style.display = 'flex';
          const enLabel = enWrapper.querySelector('span');
          if (enLabel) enLabel.textContent = 'Enable Biometric Login (Fingerprint / Face ID)';
        }
        if (enCheck && isMobile) {
          enCheck.checked = true; // Pre-select for convenience on mobile/tablet/APK
        }
        if (bioBtn && !window.KMCAndroid && !localStorage.getItem('kmc_bio_cred_id')) {
          bioBtn.style.display = 'none'; // Don't show biometrics button on iPhone until enrolled with Face ID once!
        }
      }

      // Show / Hide Password toggle (works on APK, iOS, EXE, and Desktop browsers)
      window.toggleLoginPasswordVisibility = function() {
        const pw = document.getElementById('login_password');
        const eyeShow = document.getElementById('loginPwEyeShow');
        const eyeHide = document.getElementById('loginPwEyeHide');
        const btn = document.getElementById('toggleLoginPwBtn');
        if (!pw) return;
        const isHidden = pw.type === 'password';
        pw.type = isHidden ? 'text' : 'password';
        if (eyeShow) eyeShow.style.display = isHidden ? 'none' : 'block';
        if (eyeHide) eyeHide.style.display = isHidden ? 'block' : 'none';
        if (btn) {
          btn.setAttribute('aria-label', isHidden ? 'Hide password' : 'Show password');
          btn.style.color = isHidden ? '#0B132B' : '#64748B';
        }
      };

      // Always reset biometric_login_flag to '0' so typing a password never triggers biometric mode
      const bFlagInit = document.getElementById('biometric_login_flag');
      if (bFlagInit) bFlagInit.value = '0';
      window.addEventListener('pageshow', function() {
        const bf = document.getElementById('biometric_login_flag');
        if (bf) bf.value = '0';
      });
      if (pField) {
        pField.addEventListener('input', function() {
          const bf = document.getElementById('biometric_login_flag');
          if (bf) bf.value = '0';
        });
      }

      // Pre-fill existing passkey cred_id so password login doesn't re-trigger WebAuthn create()
      const credFieldInit = document.getElementById('bio_cred_id');
      const existingCredId = localStorage.getItem('kmc_bio_cred_id') || '';
      if (credFieldInit && existingCredId) {
        credFieldInit.value = existingCredId;
      }

      const lForm = document.getElementById('standaloneLoginForm');
      if (lForm) {
        lForm.addEventListener('submit', async function(e) {
          const bFlag = document.getElementById('biometric_login_flag');
          if (bFlag && bFlag.value === '1') return;

          // Ensure password submission explicitly uses password mode
          if (bFlag) bFlag.value = '0';

          try {
            if (rCheck && rCheck.checked && uField && uField.value.trim() !== '') {
              localStorage.setItem('kmc_saved_username', uField.value.trim());
            } else {
              localStorage.removeItem('kmc_saved_username');
            }
          } catch (err) {}

          const enableBio = document.getElementById('enable_biometric');
          const credField = document.getElementById('bio_cred_id');
          const isBioCheckboxVisible = !!(enWrapper && enWrapper.offsetParent !== null);

          // Only prompt WebAuthn passkey creation on mobile/tablet when checkbox is visible AND not yet enrolled
          if (isBioCheckboxVisible && enableBio && enableBio.checked && credField && !credField.value && !(window.KMCAndroid)) {
            e.preventDefault();
            try {
              const cid = await Promise.race([
                createWebAuthnPasskeyIfAvailable(uField ? uField.value.trim() : ''),
                new Promise(function(resolve) { setTimeout(function() { resolve(''); }, 12000); })
              ]);
              credField.value = cid || 'enrolled';
            } catch (err) {
              credField.value = 'enrolled';
            }
            lForm.submit();
          }
        });
      }
    } catch (e) {}
  </script>
</body>
</html>
