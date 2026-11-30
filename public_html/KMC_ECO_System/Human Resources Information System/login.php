<?php
require __DIR__.'/config.php';
if (file_exists(__DIR__.'/../shared/ecosystem_core.php')) {
 require_once __DIR__.'/../shared/ecosystem_core.php';
}
if (file_exists(__DIR__.'/../shared/hris_biometric_helper.php')) {
 require_once __DIR__.'/../shared/hris_biometric_helper.php';
}
if (!empty($_GET['app'])) {
 @setcookie('kmc_eco_app_mode', '1', time() + (86400 * 365), '/', '', !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off', false);
}
if(user()){
 if(!empty(user()['must_change_password'])){header('Location: change_password.php');exit;}
 header('Location: portal_select.php');exit;
}
$isAjaxReq = (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest');
$sendLoginJson = function(bool $ok, string $msg, string $redirect = '', ?array $bio = null) use ($isAjaxReq): void {
 if ($isAjaxReq) {
  header('Content-Type: application/json; charset=UTF-8');
  echo json_encode(['ok' => $ok, 'message' => $msg, 'redirect' => $redirect, 'biometric' => $bio]);
  exit;
 }
 if ($ok && $redirect !== '') {
  header('Location: ' . $redirect);
  exit;
 }
};
$error='';
if (isset($_GET['revoked'])) {
 $error = 'Your session was signed out because your account was removed or deactivated by the Administrator.';
}
if($_SERVER['REQUEST_METHOD']==='POST'){
 if(!hash_equals(csrf(),$_POST['csrf']??'')){
  $error='Security token expired.';
  $sendLoginJson(false, $error);
 } else {
  $isBioLogin = !empty($_POST['biometric_login']);
  $bioDevId   = trim((string)($_POST['device_id'] ?? ''));
  $bioToken   = trim((string)($_POST['biometric_token'] ?? ''));
  $bioUid     = (int)($_POST['biometric_user_id'] ?? 0);
  $bioSource  = trim((string)($_POST['biometric_source'] ?? 'hris'));
  $emailIn    = strtolower(trim($_POST['email']??''));
  $passIn     = $_POST['password']??'';

  // Brute-force rate limiter (5 failed attempts / 15 minutes per IP + account)
  $rlDir = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'kmc_login_rl';
  if (!is_dir($rlDir)) { @mkdir($rlDir, 0700, true); }
  $rlKey  = $isBioLogin ? ('bio:' . $bioDevId) : $emailIn;
  $rlFile = $rlDir . DIRECTORY_SEPARATOR . hash('sha256', (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0') . '|' . $rlKey) . '.json';
  $rlData = is_file($rlFile) ? (json_decode((string)@file_get_contents($rlFile), true) ?: []) : [];
  $rlNow  = time();
  $rlWait = max(0, (int)($rlData['locked_until'] ?? 0) - $rlNow);
  if ($rlWait > 0) {
   $mins = max(1, (int)ceil($rlWait / 60));
   $error = "Too many failed login attempts. Please wait {$mins} minute(s) before trying again.";
   if ($isAjaxReq) { http_response_code(429); }
   $sendLoginJson(false, $error);
  } else {

  // Helper to open Tire Inventory PDO when needed
  $openTirePdo = function (): PDO {
   $hostLow = strtolower($_SERVER['HTTP_HOST'] ?? 'localhost');
   $isLoc = in_array($hostLow, ['localhost', '127.0.0.1', '::1'], true) || strpos($hostLow, 'localhost:') === 0;
   $tDb = $isLoc ? 'tax_accounting_inventory' : (getenv('DB_NAME') ?: 'u893272946_KMC_DB_Tire');
   $tUser = $isLoc ? 'root' : (getenv('DB_USER') ?: 'u893272946_KMC_Tire');
   $tPass = $isLoc ? '' : (getenv('DB_PASS') ?: 'Concrete.Pancake2026!');
   return new PDO("mysql:host=127.0.0.1;dbname={$tDb};charset=utf8mb4", $tUser, $tPass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
  };

  // 0. BIOMETRIC LOGIN FOR TIRE INVENTORY / SUPER ADMIN ACCOUNTS
  if ($isBioLogin && $bioSource === 'tire' && $bioDevId !== '' && $bioToken !== '' && function_exists('kmc_tire_bio_verify')) {
   try {
    $tPdo = $openTirePdo();
    $tu = kmc_tire_bio_verify(db(), $tPdo, $bioDevId, $bioToken, $bioUid);
    if ($tu) {
     session_regenerate_id(true);
     $sid = session_id();
     try { $tPdo->prepare('UPDATE users SET current_session_id = ? WHERE id = ?')->execute([$sid, (int)$tu['id']]); } catch (Throwable $e2) {}
     $_SESSION['auth_session_id'] = $sid;
     $_SESSION['fresh_login'] = true;
     $_SESSION['last_activity_time'] = time();
     $accType = (string)($tu['access_type'] ?: ($tu['role'] === 'Admin' ? 'Company_Admin' : 'Full_Access'));
     $bDisp = $tu['branch_name'] ?: (!empty($tu['company_id']) ? 'All Company Branches' : 'Consolidated Head Office');
     $_SESSION['user'] = [
      'id'           => (int)$tu['id'],
      'name'         => (string)$tu['name'],
      'username'     => (string)$tu['username'],
      'email'        => (string)($tu['email'] ?? ''),
      'role'         => (string)$tu['role'],
      'access_type'  => $accType,
      'company_id'   => $tu['company_id'] ? (int)$tu['company_id'] : null,
      'branch_id'    => $tu['branch_id'] ? (int)$tu['branch_id'] : null,
      'company_name' => (string)($tu['company_name'] ?? 'All Companies'),
      'branch_name'  => $bDisp,
      'company_logo' => $tu['company_logo'] ?? null,
     ];
     $cUp = strtoupper((string)($tu['company_code'] ?? ''));
     $pKey = $cUp === 'MARPE' ? 'marpe_logistics' : ($cUp === 'SUNMARU' ? 'sun_maru' : ($cUp === 'CMR8' ? 'cmr8' : (empty($tu['company_id']) ? 'all_tire' : 'sun_maru')));
     $pName = $cUp === 'MARPE' ? 'Marpe Logistics Corp' : ($cUp === 'SUNMARU' ? 'Sun Maru Enterprise' : ($cUp === 'CMR8' ? 'CMR8' : (empty($tu['company_id']) ? 'Sun Maru, Marpe & CMR8 (All Tire Branches)' : (string)($tu['company_name'] ?? 'Tire Inventory'))));
     $_SESSION['tire_portal_user'] = [
      'id'           => (int)$tu['id'],
      'name'         => (string)$tu['name'],
      'username'     => (string)$tu['username'],
      'email'        => (string)($tu['email'] ?: ($tu['username'] . '@tire.kmc')),
      'role'         => (string)$tu['role'],
      'access_type'  => $accType,
      'company_id'   => $tu['company_id'] ? (int)$tu['company_id'] : null,
      'company_key'  => $pKey,
      'company_name' => $pName,
      'branch_name'  => $bDisp,
      'login_at'     => date('Y-m-d H:i:s'),
     ];
     $sendLoginJson(true, 'Biometric login successful.', 'portal_select.php');
     header('Location: portal_select.php');
     exit;
    } else {
     $error = 'Biometric credential not recognized or account is inactive. Please sign in with your password.';
     $sendLoginJson(false, $error);
    }
   } catch (Throwable $e) {
    $error = 'Unable to verify biometric credential right now.';
    $sendLoginJson(false, $error);
   }
  }

  // 1. PRIMARY AUTHENTICATION: Direct kmc_hris database table `users` (Biometric OR Password)
  $dbUser = null;
  $passMatched = false;
  if ($isBioLogin && $bioDevId !== '' && $bioToken !== '' && function_exists('kmc_hris_bio_verify')) {
   try {
    $dbUser = kmc_hris_bio_verify(db(), $bioDevId, $bioToken, $bioUid);
    if ($dbUser) {
     $passMatched = true;
    } else {
     $error = 'Biometric credential not recognized or account is inactive. Please sign in with your password.';
     $sendLoginJson(false, $error);
    }
   } catch (Throwable $e) {
    $error = 'Unable to verify biometric credential right now.';
    $sendLoginJson(false, $error);
   }
  } else {
   try {
    $s = db()->prepare('
     SELECT u.*, e.id AS employee_id, e.employee_code, e.full_name, e.department, e.position 
     FROM users u 
     LEFT JOIN employees e ON e.user_id = u.id 
     WHERE (
       LOWER(u.email) = ?
       OR LOWER(e.email) = ?
       OR LOWER(e.employee_code) = ?
       OR LOWER(SUBSTRING_INDEX(u.email, "@", 1)) = ?
     )
       AND u.is_active = 1
     LIMIT 1
    ');
    $s->execute([$emailIn, $emailIn, $emailIn, $emailIn]);
    $dbUser = $s->fetch();
   } catch(Throwable $e){}

   $passTrim = trim($passIn);
   $passMatched = $dbUser && (
    password_verify($passIn, (string)$dbUser['password_hash']) ||
    ($passTrim !== $passIn && $passTrim !== '' && password_verify($passTrim, (string)$dbUser['password_hash']))
   );
  }

  if($passMatched){
   session_regenerate_id(true);
   unset($_SESSION['tire_portal_user']);
   $_SESSION['user'] = [
    'id' => (int)$dbUser['id'],
    'employee_id' => (int)($dbUser['employee_id'] ?? $dbUser['id']),
    'email' => $dbUser['email'],
    'name' => $dbUser['full_name'] ?: $dbUser['email'],
    'role' => $dbUser['role'],
    'code' => $dbUser['employee_code'] ?? '',
    'department' => $dbUser['department'] ?? '',
    'position' => $dbUser['position'] ?? '',
    'team' => $dbUser['department'] ?? '',
    'designation' => $dbUser['position'] ?? '',
    'must_change_password' => !empty($dbUser['must_change_password'])
   ];

   try {
    db()->prepare('UPDATE users SET last_login_at = NOW() WHERE id = ?')->execute([$dbUser['id']]);
    audit((int)$dbUser['id'], $isBioLogin ? 'login_biometric' : 'login', 'session', session_id());
   } catch(Throwable $e){}

   if (!empty($_POST['remember_username']) && $emailIn !== '') {
    @setcookie('kmc_remember_username', $emailIn, time() + (86400 * 365), '/', '', !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off', false);
   }

   // Enroll permanent (non-expiring) per-user biometric credential if requested
   $enrolledBio = null;
   if (!empty($_POST['enable_biometric']) && function_exists('kmc_hris_bio_enroll')) {
    $enrollDevId = $bioDevId !== '' ? $bioDevId : ('dev_' . bin2hex(random_bytes(10)));
    $enrollDevName = trim((string)($_POST['device_name'] ?? ''));
    $enrollCredId  = trim((string)($_POST['cred_id'] ?? ''));
    try {
     $resBio = kmc_hris_bio_enroll(db(), (int)$dbUser['id'], $enrollDevId, $enrollDevName, $enrollCredId);
     if (!empty($resBio['ok'])) {
      $enrolledBio = [
       'user_id'   => (int)$dbUser['id'],
       'source'    => 'hris',
       'name'      => $_SESSION['user']['name'],
       'email'     => $_SESSION['user']['email'],
       'code'      => $_SESSION['user']['code'] ?: ('KMC-' . str_pad((string)$dbUser['id'], 3, '0', STR_PAD_LEFT)),
       'device_id' => $resBio['device_id'],
       'token'     => $resBio['token'],
       'expires'   => 'never',
      ];
     }
    } catch (Throwable $eBio) {}
   }

   // Prepare unified SSO sessions strictly from the logged-in user (never hardcode another employee's ID/code!)
   unset($_SESSION['kmc_auth_hris'], $_SESSION['kmc_auth_billing'], $_SESSION['kmc_auth_payroll'], $_SESSION['kmc_auth_crm']);
   $sharedAuth = [
    'id'          => (int)$_SESSION['user']['id'],
    'employee_id' => (int)($_SESSION['user']['employee_id'] ?? 0),
    'code'        => (string)($_SESSION['user']['code'] ?? ''),
    'name'        => (string)$_SESSION['user']['name'],
    'email'       => (string)$_SESSION['user']['email'],
    'role'        => $_SESSION['user']['role'] === 'admin' ? 'owner' : ($_SESSION['user']['role'] === 'hr' ? 'leader' : 'member'),
    'team'        => (string)($_SESSION['user']['department'] ?: 'Operations'),
    'designation' => (string)($_SESSION['user']['position'] ?: 'Team Member'),
    'login_at'    => date('Y-m-d H:i:s'),
   ];
   $_SESSION['kmc_auth_hris']    = array_merge($sharedAuth, ['system' => 'hris']);
   $_SESSION['kmc_auth_billing'] = array_merge($sharedAuth, ['system' => 'billing']);
   if (is_hr($_SESSION['user'])) {
    $_SESSION['kmc_auth_payroll'] = array_merge($sharedAuth, ['system' => 'payroll']);
   }
   if (is_marketing_team($_SESSION['user'])) {
    $_SESSION['kmc_auth_crm'] = array_merge($sharedAuth, ['system' => 'crm', 'team' => 'Marketing Team']);
   }

   $dest = !empty($_SESSION['user']['must_change_password']) ? 'change_password.php' : 'portal_select.php';
   if (is_file($rlFile)) { @unlink($rlFile); }
   $sendLoginJson(true, 'Login successful.', $dest, $enrolledBio);
   header('Location: ' . $dest);
   exit;
  }

  // 2. FALLBACK AUTHENTICATION: Ecosystem Core staff accounts
  $ecoAuth = function_exists('kmc_authenticate_system') ? kmc_authenticate_system($emailIn, $passIn, 'hris') : ['ok' => false];
  if(!empty($ecoAuth['ok'])){
   $eu = $ecoAuth['user'];
   session_regenerate_id(true);
   $_SESSION['user']=['id'=>(int)$eu['id'],'employee_id'=>(int)$eu['id'],'email'=>$eu['email'],'name'=>$eu['name'],'role'=>$eu['role']==='owner'?'admin':'employee','code'=>$eu['code'],'team'=>$eu['team'],'designation'=>$eu['designation']];
   if(is_marketing_team($_SESSION['user'])){
    $_SESSION['kmc_auth_crm'] = [
     'id' => (int)$eu['id'],
     'code' => $eu['code'],
     'name' => $eu['name'],
     'email' => $eu['email'],
     'role' => $eu['role'],
     'team' => $eu['team'],
     'designation' => $eu['designation'],
     'system' => 'crm',
     'login_at' => date('Y-m-d H:i:s')
    ];
    header('Location: portal_select.php');exit;
   }
   header('Location: index.php');exit;
  } elseif(!empty($ecoAuth['error']) && strpos($ecoAuth['error'],'Access Denied')!==false){
   $error = $ecoAuth['error'];
  } else {
   // 3. FALLBACK AUTHENTICATION: Tire Inventory accounts (staff_sunmaru, staff_marpe, admin_tire, kmc_admin)
  try {
   $hostLow = strtolower($_SERVER['HTTP_HOST'] ?? 'localhost');
   $isLoc = in_array($hostLow, ['localhost', '127.0.0.1', '::1'], true) || strpos($hostLow, 'localhost:') === 0;
   $tDb = $isLoc ? 'tax_accounting_inventory' : (getenv('DB_NAME') ?: 'u893272946_KMC_DB_Tire');
   $tUser = $isLoc ? 'root' : (getenv('DB_USER') ?: 'u893272946_KMC_Tire');
   $tPass = $isLoc ? '' : (getenv('DB_PASS') ?: 'Concrete.Pancake2026!');
   $tPdo = new PDO("mysql:host=127.0.0.1;dbname={$tDb};charset=utf8mb4", $tUser, $tPass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
   $stT = null;
   try {
    $stT = $tPdo->prepare('SELECT u.*, b.name AS branch_name, c.name AS company_name, c.code AS company_code, c.logo AS company_logo FROM users u LEFT JOIN branches b ON b.id = u.branch_id LEFT JOIN companies c ON c.id = u.company_id WHERE (LOWER(u.username) = ? OR LOWER(u.email) = ?) AND COALESCE(u.status, "Active") = "Active" LIMIT 1');
    $stT->execute([$emailIn, $emailIn]);
    $tu = $stT->fetch();
   } catch (Throwable $eCol) {
    $stT = $tPdo->prepare('SELECT u.*, b.name AS branch_name, c.name AS company_name, c.code AS company_code, c.logo AS company_logo FROM users u LEFT JOIN branches b ON b.id = u.branch_id LEFT JOIN companies c ON c.id = u.company_id WHERE LOWER(u.username) = ? AND COALESCE(u.status, "Active") = "Active" LIMIT 1');
    $stT->execute([$emailIn]);
    $tu = $stT->fetch();
   }
   $passTrimT = trim($passIn);
   if ($tu && (password_verify($passIn, (string)$tu['password']) || ($passTrimT !== $passIn && $passTrimT !== '' && password_verify($passTrimT, (string)$tu['password'])))) {
    session_regenerate_id(true);
    $sid = session_id();
    try { $tPdo->prepare('UPDATE users SET current_session_id = ? WHERE id = ?')->execute([$sid, (int)$tu['id']]); } catch (Throwable $e2) {}
    $_SESSION['auth_session_id'] = $sid;
    $_SESSION['fresh_login'] = true;
    $_SESSION['last_activity_time'] = time();
    $accType = (string)($tu['access_type'] ?: ($tu['role'] === 'Admin' ? 'Company_Admin' : 'Full_Access'));
    $bDisp = $tu['branch_name'] ?: (!empty($tu['company_id']) ? 'All Company Branches' : 'Consolidated Head Office');
    $_SESSION['user'] = [
     'id'           => (int)$tu['id'],
     'name'         => (string)$tu['name'],
     'username'     => (string)$tu['username'],
     'email'        => (string)($tu['email'] ?? ''),
     'role'         => (string)$tu['role'],
     'access_type'  => $accType,
     'company_id'   => $tu['company_id'] ? (int)$tu['company_id'] : null,
     'branch_id'    => $tu['branch_id'] ? (int)$tu['branch_id'] : null,
     'company_name' => (string)($tu['company_name'] ?? 'All Companies'),
     'branch_name'  => $bDisp,
     'company_logo' => $tu['company_logo'] ?? null,
    ];
    $cUp = strtoupper((string)($tu['company_code'] ?? ''));
    $pKey = $cUp === 'MARPE' ? 'marpe_logistics' : ($cUp === 'SUNMARU' ? 'sun_maru' : ($cUp === 'CMR8' ? 'cmr8' : (empty($tu['company_id']) ? 'all_tire' : 'sun_maru')));
    $pName = $cUp === 'MARPE' ? 'Marpe Logistics Corp' : ($cUp === 'SUNMARU' ? 'Sun Maru Enterprise' : ($cUp === 'CMR8' ? 'CMR8' : (empty($tu['company_id']) ? 'Sun Maru, Marpe & CMR8 (All Tire Branches)' : (string)($tu['company_name'] ?? 'Tire Inventory'))));
    $_SESSION['tire_portal_user'] = [
     'id'           => (int)$tu['id'],
     'name'         => (string)$tu['name'],
     'username'     => (string)$tu['username'],
     'email'        => (string)($tu['email'] ?: ($tu['username'] . '@tire.kmc')),
     'role'         => (string)$tu['role'],
     'access_type'  => $accType,
     'company_id'   => $tu['company_id'] ? (int)$tu['company_id'] : null,
     'company_key'  => $pKey,
     'company_name' => $pName,
     'branch_name'  => $bDisp,
     'login_at'     => date('Y-m-d H:i:s'),
    ];

    // Enroll permanent (non-expiring) biometric credential in Eco System DB if requested
    $enrolledTireBio = null;
    if (!empty($_POST['enable_biometric']) && function_exists('kmc_tire_bio_enroll')) {
     $enrollDevId   = $bioDevId !== '' ? $bioDevId : ('dev_' . bin2hex(random_bytes(10)));
     $enrollDevName = trim((string)($_POST['device_name'] ?? ''));
     $enrollCredId  = trim((string)($_POST['cred_id'] ?? ''));
     try {
      $resTBio = kmc_tire_bio_enroll(db(), (int)$tu['id'], $enrollDevId, $enrollDevName, $enrollCredId);
      if (!empty($resTBio['ok'])) {
       $enrolledTireBio = [
        'user_id'   => (int)$tu['id'],
        'source'    => 'tire',
        'name'      => (string)$tu['name'],
        'email'     => (string)($tu['email'] ?: $tu['username']),
        'code'      => (string)$tu['username'],
        'device_id' => $resTBio['device_id'],
        'token'     => $resTBio['token'],
        'expires'   => 'never',
       ];
      }
     } catch (Throwable $eTBio) {}
    }

    if (is_file($rlFile)) { @unlink($rlFile); }
    $sendLoginJson(true, 'Login successful.', 'portal_select.php', $enrolledTireBio);
    header('Location: portal_select.php');
    exit;
   }
  } catch (Throwable $e) {}

  // Record failed attempt for brute-force throttling (5 tries / 15 min)
  $rlAttempts = array_values(array_filter((array)($rlData['attempts'] ?? []), fn($ts) => ($rlNow - (int)$ts) < 900));
  $rlAttempts[] = $rlNow;
  @file_put_contents($rlFile, json_encode(['attempts' => $rlAttempts, 'locked_until' => count($rlAttempts) >= 5 ? ($rlNow + 900) : 0]), LOCK_EX);

  $error='Invalid email or password.';
  $sendLoginJson(false, $error);
  }
  } // end rate-limit else
 }
}
?><!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1,maximum-scale=1,user-scalable=no,viewport-fit=cover">
  <meta name="apple-mobile-web-app-capable" content="yes">
  <meta name="mobile-web-app-capable" content="yes">
  <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
  <meta name="apple-mobile-web-app-title" content="KM Castillo Eco System">
  <meta name="theme-color" content="#0B132B">
  <link rel="manifest" href="manifest.json">
  <link rel="apple-touch-icon" sizes="192x192" href="assets/images/hris_app_icon.png">
  <link rel="icon" type="image/png" href="assets/images/hris_app_icon.png">
  <title>Sign In | KM Castillo Eco System</title>
  <link rel="stylesheet" href="assets/style.css">
  <style>
    .bio-box {
      display: none;
      background: #f0fdf4;
      border: 1.5px solid #86efac;
      border-radius: 10px;
      padding: 12px 14px;
      margin-bottom: 12px;
    }
    .bio-box-title {
      font-size: 11.5px;
      font-weight: 800;
      color: #166534;
      text-transform: uppercase;
      letter-spacing: 0.4px;
      margin-bottom: 8px;
    }
    .bio-select {
      width: 100%;
      padding: 8px 10px;
      border: 1px solid #bbf7d0;
      border-radius: 8px;
      background: #fff;
      font-size: 13px;
      font-weight: 600;
      color: #0f172a;
      margin-bottom: 8px;
    }
    .bio-btn {
      width: 100%;
      display: flex;
      align-items: center;
      justify-content: center;
      gap: 8px;
      padding: 11px 14px;
      border: none;
      border-radius: 8px;
      background: #0B132B;
      color: #ffffff;
      font-size: 13.5px;
      font-weight: 700;
      cursor: pointer;
    }
    .bio-btn:hover { background: #1e293b; }
    .bio-hint {
      font-size: 11px;
      color: #15803d;
      margin-top: 6px;
      text-align: center;
      font-weight: 600;
    }
  </style>
</head>
<body class="auth-bg">
  <form class="auth-card" method="post" id="hrisLoginForm">
    <div class="auth-brand-badge">
      <img src="assets/images/KenLogo_white.png" alt="KM Castillo Logo">
      <div class="auth-brand-text"><b>KM Castillo</b><small>ECOSYSTEM</small></div>
    </div>
    <p class="eyebrow">EMPLOYEE PORTAL</p>
    <h1>Welcome back</h1>
    <p>Sign in to access your employee information and 201 file.</p>
    <?php if(isset($_GET['setup'])):?><div class="success">Administrator created. You may now sign in.</div><?php endif?>
    <?php if(isset($_GET['reset'])):?><div class="success">Password updated. You may now sign in.</div><?php endif?>
    <?php if($error):?><div class="alert" id="loginAlert"><?=e($error)?></div><?php else:?><div class="alert" id="loginAlert" style="display:none;"></div><?php endif?>

    <!-- Permanent Non-Expiring Per-User Biometric Sign-In -->
    <div class="bio-box" id="bioQuickBox">
      <div class="bio-box-title">&#128275; Enrolled Biometric Account (No Expiration)</div>
      <select id="bioProfileSelect" class="bio-select" style="display:none;"></select>
      <button type="button" class="bio-btn" id="bioSignInBtn">
        <span>&#128070;</span>
        <span id="bioSignInLabel">Sign In with Biometrics</span>
      </button>
      <div class="bio-hint">Permanent device biometric &bull; Face ID / Touch ID / Fingerprint</div>
    </div>
    <div id="bioReadyBanner" style="display:none;background:#eff6ff;border:1px solid #bfdbfe;border-radius:10px;padding:10px 12px;margin-bottom:10px;font-size:12px;color:#1e3a8a;line-height:1.4;">
      <b>&#128070; Biometric Login Ready:</b> Sign in once below with <b>Enable Permanent Biometric Login</b> checked to activate 1-tap Face ID / Touch ID / Fingerprint login on this device.
    </div>

    <input type="hidden" name="csrf" id="loginCsrf" value="<?=csrf()?>">
    <label>Email address or Username
      <input required type="text" name="email" id="loginEmailInput" autocomplete="username" value="<?= e((string)($_COOKIE['kmc_remember_username'] ?? '')) ?>" placeholder="email@kmcastillo.com or username">
    </label>
    <label>Password
      <input required type="password" name="password" id="loginPassInput" autocomplete="current-password">
    </label>
    <div style="display:flex;flex-direction:column;gap:6px;margin:2px 0 6px;">
      <label style="display:flex;flex-direction:row;align-items:center;gap:8px;font-size:13px;font-weight:500;color:#334155;cursor:pointer;">
        <input type="checkbox" name="remember_username" value="1" <?= !empty($_COOKIE['kmc_remember_username']) ? 'checked' : '' ?> style="width:16px;height:16px;margin:0;accent-color:#0B132B;">
        <span>Remember Username</span>
      </label>
      <label style="display:flex;flex-direction:row;align-items:center;gap:8px;font-size:13px;font-weight:600;color:#0B132B;cursor:pointer;">
        <input type="checkbox" name="enable_biometric" id="chkEnableBio" value="1" style="width:16px;height:16px;margin:0;accent-color:#0B132B;">
        <span>Enable Permanent Biometric Login (Fingerprint / Face ID)</span>
      </label>
    </div>
    <button class="primary" type="submit" id="loginSubmitBtn">Sign in securely</button>
    <a href="forgot.php" style="text-align:center;color:#0c5d91;font-weight:700;text-decoration:none">Forgot your password?</a>
    <small>Authorized employees and HR personnel only</small>
  </form>

  <script>
  (function() {
    const BIO_STORE_KEY = 'kmc_hris_bio_profiles_v1';
    const DEV_ID_KEY    = 'kmc_hris_device_id_v1';
    const form       = document.getElementById('hrisLoginForm');
    const alertEl    = document.getElementById('loginAlert');
    const bioBox     = document.getElementById('bioQuickBox');
    const bioReadyEl = document.getElementById('bioReadyBanner');
    const bioSel     = document.getElementById('bioProfileSelect');
    const bioBtn     = document.getElementById('bioSignInBtn');
    const bioLbl     = document.getElementById('bioSignInLabel');
    const chkBio     = document.getElementById('chkEnableBio');
    const submitBt   = document.getElementById('loginSubmitBtn');

    const isAndroidApk = !!(window.KmcAndroidBio && typeof window.KmcAndroidBio.authenticate === 'function');
    const isStandalone = !!(window.navigator.standalone === true || (window.matchMedia && window.matchMedia('(display-mode: standalone)').matches));
    const isAppQuery   = new URLSearchParams(window.location.search).get('app') === '1';
    if (isAndroidApk || isStandalone || isAppQuery) {
      document.cookie = 'kmc_eco_app_mode=1; path=/; max-age=31536000; SameSite=Lax';
    }
    const isIOS        = /iPad|iPhone|iPod/.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
    const hasWebAuthn  = !!(window.PublicKeyCredential && navigator.credentials && window.isSecureContext);

    function showErr(msg) {
      if (!alertEl) return;
      alertEl.textContent = msg;
      alertEl.style.display = 'block';
    }
    function b64uToBytes(str) {
      const pad = '='.repeat((4 - (str.length % 4)) % 4);
      const b64 = (str + pad).replace(/-/g, '+').replace(/_/g, '/');
      const bin = atob(b64);
      const arr = new Uint8Array(bin.length);
      for (let i = 0; i < bin.length; i++) arr[i] = bin.charCodeAt(i);
      return arr;
    }
    function bytesToB64u(buf) {
      const bytes = new Uint8Array(buf);
      let bin = '';
      for (let i = 0; i < bytes.length; i++) bin += String.fromCharCode(bytes[i]);
      return btoa(bin).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
    }
    function getDeviceId() {
      let id = localStorage.getItem(DEV_ID_KEY);
      if (!id) {
        const arr = new Uint8Array(12);
        crypto.getRandomValues(arr);
        id = 'kmcdev_' + Array.from(arr, b => b.toString(16).padStart(2, '0')).join('');
        localStorage.setItem(DEV_ID_KEY, id);
      }
      return id;
    }
    function loadProfiles() {
      try {
        const raw = localStorage.getItem(BIO_STORE_KEY);
        const obj = raw ? JSON.parse(raw) : {};
        return (obj && typeof obj === 'object') ? obj : {};
      } catch (e) { return {}; }
    }
    function profileKey(p) {
      return (p.source || 'hris') + ':' + String(p.user_id);
    }
    function saveProfile(p) {
      if (!p || !p.user_id || !p.token) return;
      const map = loadProfiles();
      const k = profileKey(p);
      map[k] = {
        key: k,
        user_id: p.user_id,
        source: p.source || 'hris',
        name: p.name || p.email,
        email: p.email || '',
        code: p.code || '',
        device_id: p.device_id || getDeviceId(),
        token: p.token,
        cred_id: p.cred_id || '',
        expires: 'never'
      };
      localStorage.setItem(BIO_STORE_KEY, JSON.stringify(map));
    }

    // Native Android APK BiometricPrompt OR WebAuthn (iOS Face ID / Touch ID / Android Chrome / Windows Hello)
    function promptDeviceBiometric(mode, reasonText, opts) {
      opts = opts || {};
      return new Promise((resolve) => {
        // 1. Native Android APK Bridge (Fingerprint / Face Unlock / Device PIN)
        if (isAndroidApk) {
          window.__kmcBioResolve = (ok, errMsg) => resolve({ ok: !!ok, error: errMsg || '' });
          try {
            window.KmcAndroidBio.authenticate(reasonText || 'Verify your identity for KM Castillo Eco System');
            return;
          } catch (e) { /* fall through */ }
        }

        // 2. WebAuthn Platform Authenticator (iOS Face ID / Touch ID & Modern Browsers)
        if (hasWebAuthn) {
          const ch = new Uint8Array(32);
          crypto.getRandomValues(ch);
          const rpId = window.location.hostname;

          // Sign-In with existing credential (triggers instant native iOS Face ID / Touch ID)
          if (mode === 'verify' && opts.cred_id) {
            try {
              const credBytes = b64uToBytes(opts.cred_id);
              navigator.credentials.get({
                publicKey: {
                  challenge: ch,
                  rpId: rpId,
                  allowCredentials: [{ id: credBytes, type: 'public-key', transports: ['internal'] }],
                  userVerification: 'required',
                  timeout: 45000
                }
              }).then(() => {
                resolve({ ok: true, cred_id: opts.cred_id });
              }).catch(() => {
                resolve({ ok: false, error: 'Biometric verification was cancelled or failed.' });
              });
              return;
            } catch (e) { /* fall through to create */ }
          }

          // Enrollment (or verify fallback when no cred_id stored yet)
          const uidBytes = new Uint8Array(16);
          crypto.getRandomValues(uidBytes);
          const labelName = opts.label || 'KMC Employee';
          navigator.credentials.create({
            publicKey: {
              challenge: ch,
              rp: { name: 'KM Castillo Eco System', id: rpId },
              user: { id: uidBytes, name: opts.email || 'kmc-user', displayName: labelName },
              pubKeyCredParams: [{ type: 'public-key', alg: -7 }, { type: 'public-key', alg: -257 }],
              authenticatorSelection: {
                authenticatorAttachment: 'platform',
                userVerification: 'required',
                residentKey: 'preferred'
              },
              timeout: 45000
            }
          }).then(cred => {
            const cid = (cred && cred.rawId) ? bytesToB64u(cred.rawId) : (cred ? cred.id : '');
            resolve({ ok: true, cred_id: cid });
          }).catch(() => {
            resolve({ ok: false, error: 'Biometric verification was cancelled.' });
          });
          return;
        }

        // 3. Fallback on non-HTTPS local testing
        resolve({ ok: true, cred_id: '' });
      });
    }

    function renderEnrolledBiometrics() {
      const map = loadProfiles();
      const entries = Object.entries(map);
      if (entries.length > 0 && bioBox) {
        bioBox.style.display = 'block';
        if (bioReadyEl) bioReadyEl.style.display = 'none';
        const bioIconLabel = isIOS ? 'Sign In with Face ID / Touch ID' : 'Sign In with Biometrics';
        if (entries.length === 1) {
          const p = entries[0][1];
          bioSel.style.display = 'none';
          bioLbl.textContent = bioIconLabel + ' (' + p.name + ')';
        } else {
          bioSel.style.display = 'block';
          bioSel.innerHTML = entries.map(([k, p]) =>
            `<option value="${k}">${p.name} (${p.code || p.email})</option>`
          ).join('');
          bioLbl.textContent = bioIconLabel;
        }
      } else {
        // First-time on APK / iOS Standalone / ?app=1 -> auto-check Enable Biometrics & show ready banner
        if (isAndroidApk || isStandalone || isAppQuery || isIOS) {
          if (chkBio) chkBio.checked = true;
          if (bioReadyEl) bioReadyEl.style.display = 'block';
        }
      }
    }
    renderEnrolledBiometrics();

    bioBtn?.addEventListener('click', async () => {
      const map = loadProfiles();
      const entries = Object.entries(map);
      if (!entries.length) return;
      const pickedKey = entries.length === 1 ? entries[0][0] : String(bioSel.value);
      const prof = map[pickedKey] || entries[0][1];

      bioBtn.disabled = true;
      const prevTxt = bioLbl.textContent;
      bioLbl.textContent = 'Verifying Biometrics…';

      const bioCheck = await promptDeviceBiometric('verify', 'Sign in as ' + prof.name, {
        cred_id: prof.cred_id || '',
        label: prof.name,
        email: prof.email
      });
      if (!bioCheck.ok) {
        showErr(bioCheck.error || 'Biometric verification failed.');
        bioBtn.disabled = false;
        bioLbl.textContent = prevTxt;
        return;
      }

      try {
        const fd = new FormData();
        fd.append('csrf', document.getElementById('loginCsrf').value);
        fd.append('biometric_login', '1');
        fd.append('biometric_source', prof.source || 'hris');
        fd.append('device_id', prof.device_id || getDeviceId());
        fd.append('biometric_token', prof.token);
        fd.append('biometric_user_id', String(prof.user_id));

        const res = await fetch('login.php', {
          method: 'POST',
          headers: { 'X-Requested-With': 'XMLHttpRequest' },
          body: fd
        });
        const data = await res.json();
        if (data.ok && data.redirect) {
          window.location.href = data.redirect;
          return;
        }
        showErr(data.message || 'Biometric login failed. Please sign in with your password.');
      } catch (err) {
        showErr('Network error during biometric sign-in.');
      }
      bioBtn.disabled = false;
      bioLbl.textContent = prevTxt;
    });

    form?.addEventListener('submit', async (e) => {
      const wantsBio = chkBio?.checked;
      if (!wantsBio) return; // normal form POST when not enrolling biometrics
      e.preventDefault();
      if (submitBt) { submitBt.disabled = true; submitBt.textContent = 'Signing in & Enrolling Biometrics…'; }

      const emailVal = (document.getElementById('loginEmailInput')?.value || '').trim();
      const bioCheck = await promptDeviceBiometric('enroll', 'Enroll permanent biometric login for KM Castillo Eco System', {
        email: emailVal || 'kmc-user',
        label: emailVal || 'KMC Employee'
      });
      if (!bioCheck.ok) {
        showErr(bioCheck.error || 'Biometric enrollment cancelled.');
        if (submitBt) { submitBt.disabled = false; submitBt.textContent = 'Sign in securely'; }
        return;
      }

      try {
        const fd = new FormData(form);
        fd.append('device_id', getDeviceId());
        fd.append('device_name', navigator.userAgent.slice(0, 120));
        if (bioCheck.cred_id) fd.append('cred_id', bioCheck.cred_id);

        const res = await fetch('login.php', {
          method: 'POST',
          headers: { 'X-Requested-With': 'XMLHttpRequest' },
          body: fd
        });
        const data = await res.json();
        if (data.ok && data.redirect) {
          if (data.biometric) {
            data.biometric.cred_id = bioCheck.cred_id || '';
            saveProfile(data.biometric);
          }
          window.location.href = data.redirect;
          return;
        }
        showErr(data.message || 'Invalid email or password.');
      } catch (err) {
        form.submit();
        return;
      }
      if (submitBt) { submitBt.disabled = false; submitBt.textContent = 'Sign in securely'; }
    });
  })();
  </script>
</body>
</html>