<?php
$apkRelPath = 'downloads/KMC-Inventory.apk';
$apkFullPath = __DIR__ . '/../downloads/KMC-Inventory.apk';
$apkExists = is_file($apkFullPath);
$apkSizeMB = $apkExists ? number_format(filesize($apkFullPath) / (1024 * 1024), 2) . ' MB' : '6.6 MB';
$apkModTime = $apkExists ? filemtime($apkFullPath) : time();

$exeRelPath = 'downloads/desktop_app/KM_Castillo_Tire_Inventory.exe';
$exeFullPath = __DIR__ . '/../downloads/desktop_app/KM_Castillo_Tire_Inventory.exe';
$exeExists = is_file($exeFullPath);
$exeSizeKB = $exeExists ? number_format(filesize($exeFullPath) / 1024, 1) . ' KB' : '8.7 KB';
$exeModTime = $exeExists ? filemtime($exeFullPath) : time();

// Detect base path whether accessed via /download_page, /download_page/, or /download_page.php
$scriptUri = $_SERVER['REQUEST_URI'] ?? '';
$assetPrefix = (strpos($scriptUri, '/download_page/') !== false) ? '../' : '';

if (isset($_GET['download_apk']) && $apkExists) {
    header('Content-Type: application/vnd.android.package-archive');
    header('Content-Disposition: attachment; filename="KMC-Inventory.apk"');
    header('Content-Length: ' . filesize($apkFullPath));
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    header('Expires: 0');
    readfile($apkFullPath);
    exit;
}

if (isset($_GET['download_exe']) && $exeExists) {
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="KM_Castillo_Tire_Inventory.exe"');
    header('Content-Length: ' . filesize($exeFullPath));
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    header('Expires: 0');
    readfile($exeFullPath);
    exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
  <title>Download Desktop &amp; Mobile App | KM Castillo Inventory System</title>
  <link rel="icon" type="image/png" href="<?= $assetPrefix ?>Inventory%20System/Tire_Inventory/assets/images/logo.png">
  <link rel="apple-touch-icon" href="<?= $assetPrefix ?>Inventory%20System/Tire_Inventory/assets/images/logo.png">
  <link rel="manifest" href="<?= $assetPrefix ?>Inventory%20System/Tire_Inventory/manifest.json">
  <meta name="theme-color" content="#0B132B">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
  <style>
    :root {
      --navy: #0B132B;
      --navy-light: #1C2541;
      --gold: #C5A059;
      --gold-light: #DFB970;
      --slate: #64748B;
      --bg: #F8FAFC;
    }
    * {
      box-sizing: border-box;
      margin: 0;
      padding: 0;
    }
    body {
      font-family: 'Inter', -apple-system, BlinkMacSystemFont, sans-serif;
      background: linear-gradient(155deg, #0B132B 0%, #162247 55%, #0F172A 100%);
      color: #1E293B;
      min-height: 100vh;
      display: flex;
      flex-direction: column;
      align-items: center;
      justify-content: center;
      padding: 28px 16px;
    }
    .dl-shell {
      max-width: 890px;
      width: 100%;
      background: #FFFFFF;
      border-radius: 22px;
      box-shadow: 0 28px 65px rgba(0, 0, 0, 0.42);
      overflow: hidden;
      border: 1px solid rgba(197, 160, 89, 0.28);
    }
    .dl-hero {
      background: linear-gradient(135deg, #0B132B 0%, #1C2541 100%);
      color: #FFFFFF;
      padding: 36px 32px;
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 24px;
      flex-wrap: wrap;
      border-bottom: 3px solid var(--gold);
    }
    .dl-brand {
      display: flex;
      align-items: center;
      gap: 18px;
      flex: 1;
      min-width: 260px;
    }
    .dl-app-icon {
      width: 84px;
      height: 84px;
      border-radius: 20px;
      background: #0B132B;
      border: 2px solid var(--gold);
      box-shadow: 0 10px 25px rgba(0, 0, 0, 0.35);
      display: flex;
      align-items: center;
      justify-content: center;
      padding: 10px;
      flex-shrink: 0;
    }
    .dl-app-icon img {
      max-width: 100%;
      max-height: 100%;
      object-fit: contain;
    }
    .dl-eyebrow {
      display: inline-block;
      font-size: 11px;
      font-weight: 800;
      text-transform: uppercase;
      letter-spacing: 0.1em;
      color: var(--gold);
      background: rgba(197, 160, 89, 0.14);
      border: 1px solid rgba(197, 160, 89, 0.35);
      padding: 4px 10px;
      border-radius: 999px;
      margin-bottom: 8px;
    }
    .dl-hero h1 {
      font-size: 24px;
      font-weight: 800;
      line-height: 1.25;
      color: #FFFFFF;
    }
    .dl-hero p {
      font-size: 13.5px;
      color: #CBD5E1;
      margin-top: 6px;
      line-height: 1.5;
    }
    .dl-body {
      padding: 32px;
    }
    .dl-cta-box {
      background: #F8FAFC;
      border: 2px solid #E2E8F0;
      border-radius: 16px;
      padding: 24px;
      text-align: center;
      margin-bottom: 28px;
    }
    .dl-btn-group {
      display: flex;
      flex-wrap: wrap;
      gap: 12px;
      justify-content: center;
      margin-top: 16px;
    }
    .btn-install-apk {
      display: inline-flex;
      align-items: center;
      justify-content: center;
      gap: 10px;
      background: var(--navy);
      color: #FFFFFF;
      text-decoration: none;
      font-size: 15.5px;
      font-weight: 800;
      padding: 15px 28px;
      border-radius: 12px;
      border: 2px solid var(--gold);
      box-shadow: 0 10px 24px rgba(11, 19, 43, 0.22);
      cursor: pointer;
      transition: all 0.18s ease;
    }
    .btn-install-apk:hover {
      background: #162247;
      transform: translateY(-2px);
      box-shadow: 0 14px 28px rgba(11, 19, 43, 0.3);
    }
    .btn-install-pwa {
      display: inline-flex;
      align-items: center;
      justify-content: center;
      gap: 8px;
      background: #FFFFFF;
      color: var(--navy);
      text-decoration: none;
      font-size: 14px;
      font-weight: 700;
      padding: 14px 22px;
      border-radius: 12px;
      border: 1.5px solid #CBD5E1;
      cursor: pointer;
      transition: all 0.18s ease;
    }
    .btn-install-pwa:hover {
      border-color: var(--navy);
      background: #F1F5F9;
    }
    .dl-meta {
      display: flex;
      justify-content: center;
      gap: 18px;
      flex-wrap: wrap;
      margin-top: 14px;
      font-size: 12px;
      color: var(--slate);
      font-weight: 600;
    }
    .dl-features {
      display: grid;
      grid-template-columns: repeat(auto-fit, minmax(230px, 1fr));
      gap: 16px;
      margin-bottom: 28px;
    }
    .dl-feat-card {
      background: #FFFFFF;
      border: 1.5px solid #E2E8F0;
      border-radius: 14px;
      padding: 18px;
    }
    .dl-feat-icon {
      width: 40px;
      height: 40px;
      border-radius: 10px;
      background: #0B132B;
      color: var(--gold);
      display: flex;
      align-items: center;
      justify-content: center;
      font-size: 19px;
      margin-bottom: 10px;
    }
    .dl-feat-card h3 {
      font-size: 14.5px;
      font-weight: 800;
      color: var(--navy);
      margin-bottom: 6px;
    }
    .dl-feat-card p {
      font-size: 12.5px;
      color: var(--slate);
      line-height: 1.5;
    }
    .dl-steps {
      background: #FFFBEB;
      border: 1px solid #FDE68A;
      border-radius: 14px;
      padding: 18px 20px;
    }
    .dl-steps h4 {
      font-size: 13.5px;
      font-weight: 800;
      color: #92400E;
      margin-bottom: 10px;
    }
    .dl-steps ol {
      padding-left: 18px;
      font-size: 12.5px;
      color: #78350F;
      line-height: 1.75;
    }
    .dl-footer {
      background: #F8FAFC;
      border-top: 1px solid #E2E8F0;
      padding: 16px 32px;
      display: flex;
      justify-content: space-between;
      align-items: center;
      flex-wrap: wrap;
      gap: 12px;
      font-size: 12.5px;
      color: var(--slate);
    }
    .dl-footer a {
      color: var(--navy);
      font-weight: 700;
      text-decoration: none;
    }
    @media (max-width: 640px) {
      .dl-hero { padding: 26px 20px; }
      .dl-body { padding: 22px 18px; }
      .btn-install-apk, .btn-install-pwa { width: 100%; }
    }
  </style>
</head>
<body>
  <div class="dl-shell">
    <div class="dl-hero">
      <div class="dl-brand">
        <div class="dl-app-icon">
          <img src="<?= $assetPrefix ?>Inventory%20System/Tire_Inventory/assets/images/logo.png" alt="KM Castillo App Logo">
        </div>
        <div>
          <span class="dl-eyebrow">Official Desktop &amp; Mobile App Suite</span>
          <h1>KM Castillo Inventory System</h1>
          <p>Native Desktop &amp; Mobile Software for Windows PC, Android, and Apple iOS</p>
        </div>
      </div>
    </div>

    <div class="dl-body">
      <div class="dl-cta-box">
        <div class="dl-tabs" style="display: flex; justify-content: center; gap: 8px; margin-bottom: 20px; flex-wrap: wrap;">
          <button type="button" id="tabWindowsBtn" class="dl-tab active" onclick="switchTab('windows')" style="padding: 10px 20px; border-radius: 999px; font-size: 13.5px; font-weight: 700; cursor: pointer; border: 1.5px solid #0B132B; background: #0B132B; color: #FFFFFF; transition: all 0.15s ease;">
            💻 Windows Desktop PC (.exe)
          </button>
          <button type="button" id="tabAndroidBtn" class="dl-tab" onclick="switchTab('android')" style="padding: 10px 20px; border-radius: 999px; font-size: 13.5px; font-weight: 700; cursor: pointer; border: 1.5px solid #CBD5E1; background: #FFFFFF; color: #334155; transition: all 0.15s ease;">
            🤖 Android Phone / Tablet (.apk)
          </button>
          <button type="button" id="tabIosBtn" class="dl-tab" onclick="switchTab('ios')" style="padding: 10px 20px; border-radius: 999px; font-size: 13.5px; font-weight: 700; cursor: pointer; border: 1.5px solid #CBD5E1; background: #FFFFFF; color: #334155; transition: all 0.15s ease;">
            🍏 Apple iPhone / iPad
          </button>
        </div>

        <!-- Windows Desktop PC CTA Pane -->
        <div id="windowsPane">
          <h2 style="font-size: 18px; font-weight: 800; color: #0B132B;">Install on Your Windows Desktop or Laptop PC</h2>
          <p style="font-size: 13px; color: #64748B; margin-top: 4px;">
            Download the native Windows desktop application (.exe). Runs in a dedicated, distraction-free software window without the browser URL address bar.
          </p>

          <div class="dl-btn-group">
            <a href="?download_exe=1&v=<?= $exeModTime ?>" class="btn-install-apk" id="downloadExeBtn" style="background: #0B132B;">
              <svg style="width: 22px; height: 22px; fill: #C5A059; flex-shrink: 0;" viewBox="0 0 24 24">
                <path d="M0 3.449L9.75 2.1v9.451H0m10.949-9.602L24 0v11.4H10.949M0 12.6h9.75v9.451L0 20.699M10.949 12.6H24V24l-12.9-1.801"/>
              </svg>
              <span>Download Desktop App (.exe)</span>
            </a>

            <a href="<?= $assetPrefix ?>Inventory%20System/Tire_Inventory/login.php" class="btn-install-pwa" id="openWebSystemBtn">
              <svg style="width: 18px; height: 18px; fill: #0B132B; flex-shrink: 0;" viewBox="0 0 24 24">
                <path d="M19 19H5V5h7V3H5c-1.11 0-2 .9-2 2v14c0 1.1.89 2 2 2h14c1.1 0 2-.9 2-2v-7h-2v7zM14 3v2h3.59l-9.83 9.83 1.41 1.41L19 6.41V10h2V3h-7z"/>
              </svg>
              <span>Open in Web Browser</span>
            </a>
          </div>

          <div class="dl-meta">
            <span>📦 File: <b>KM_Castillo_Tire_Inventory.exe</b> (<?= htmlspecialchars($exeSizeKB) ?>)</span>
            <span>💻 System: <b>Windows 10, 11 &amp; Server (64-bit / 32-bit)</b></span>
            <span>⚡ Mode: <b>Dedicated Software Window (No URL Bar)</b></span>
            <span>🏢 Database: <b>Live Real-Time Cloud Sync (kmcastillo.com)</b></span>
          </div>
        </div>

        <!-- Android CTA Pane -->
        <div id="androidPane" style="display: none;">
          <h2 style="font-size: 18px; font-weight: 800; color: #0B132B;">Install on Your Android Phone or Tablet</h2>
          <p style="font-size: 13px; color: #64748B; margin-top: 4px;">
            Download the official Android APK package or launch the web app directly on your device.
          </p>

          <div class="dl-btn-group">
            <a href="?download_apk=1&v=<?= $apkModTime ?>" class="btn-install-apk" id="downloadApkBtn">
              <svg style="width: 22px; height: 22px; fill: #C5A059; flex-shrink: 0;" viewBox="0 0 24 24">
                <path d="M17.6 9.48l1.84-3.18c.16-.31.04-.69-.26-.85-.29-.15-.65-.06-.83.22l-1.88 3.24c-2.86-1.21-6.08-1.21-8.94 0L5.65 5.67c-.19-.28-.54-.37-.83-.22-.3.16-.42.54-.26.85l1.84 3.18C2.92 11.43 1 14.92 1 19h22c0-4.08-1.92-7.57-5.4-9.52zM7 15.25c-.69 0-1.25-.56-1.25-1.25s.56-1.25 1.25-1.25 1.25.56 1.25 1.25-.56 1.25-1.25 1.25zm10 0c-.69 0-1.25-.56-1.25-1.25s.56-1.25 1.25-1.25 1.25.56 1.25 1.25-.56 1.25-1.25 1.25z"/>
              </svg>
              <span>Install Mobile App (Download APK)</span>
            </a>

            <a href="<?= $assetPrefix ?>Inventory%20System/Tire_Inventory/login.php?app=1" class="btn-install-pwa" id="openWebAppBtn">
              <svg style="width: 18px; height: 18px; fill: #0B132B; flex-shrink: 0;" viewBox="0 0 24 24">
                <path d="M19 19H5V5h7V3H5c-1.11 0-2 .9-2 2v14c0 1.1.89 2 2 2h14c1.1 0 2-.9 2-2v-7h-2v7zM14 3v2h3.59l-9.83 9.83 1.41 1.41L19 6.41V10h2V3h-7z"/>
              </svg>
              <span>Open Inventory Login</span>
            </a>
          </div>

          <div class="dl-meta">
            <span>📦 File: <b>KMC-Inventory.apk</b> (<?= htmlspecialchars($apkSizeMB) ?>)</span>
            <span>📱 Supports: <b>Android 8.0 to Android 15</b></span>
            <span>🔒 Version: <b>v2.1.0 (Background Alerts)</b></span>
            <span>🔔 Lock-Screen: <b>Active When Closed</b></span>
          </div>
        </div>

        <!-- iOS CTA Pane -->
        <div id="iosPane" style="display: none;">
          <h2 style="font-size: 18px; font-weight: 800; color: #0B132B;">Install on Your iPhone or iPad</h2>
          <p style="font-size: 13px; color: #64748B; margin-top: 4px;">
            Apple iOS allows installing the standalone app directly to your Home Screen with zero App Store downloads or fees.
          </p>

          <!-- Warning banner if opened inside Messenger / Instagram / WhatsApp in-app browser -->
          <div id="iosInAppWarning" style="display: none; background: #FFFBEB; border: 1.5px solid #F59E0B; border-radius: 12px; padding: 12px 14px; margin-top: 14px; text-align: left;">
            <div style="display: flex; gap: 10px; align-items: flex-start;">
              <span style="font-size: 20px; flex-shrink: 0;">🧭</span>
              <div>
                <b style="color: #92400E; font-size: 13px; display: block;">You are inside an In-App Browser (Messenger / Social)</b>
                <p style="color: #78350F; font-size: 12px; margin: 3px 0 8px; line-height: 1.45;">
                  Apple restricts Home Screen installation and Face ID inside Messenger. To install:
                </p>
                <div style="background: rgba(245,158,11,0.15); padding: 7px 10px; border-radius: 6px; font-size: 11.5px; color: #78350F; margin-bottom: 8px;">
                  👉 Tap the <b>three dots (...)</b> or <b>Share icon (📤)</b> in the corner and tap <b>"Open in Safari"</b>.
                </div>
                <button type="button" onclick="copyIosLink()" style="background: #0B132B; color: #FFFFFF; border: none; padding: 7px 12px; border-radius: 6px; font-size: 11.5px; font-weight: 700; cursor: pointer; display: inline-flex; align-items: center; gap: 6px;">
                  📋 <span id="iosCopyBtnText">Copy Link to Paste into Safari</span>
                </button>
              </div>
            </div>
          </div>

          <div class="dl-btn-group">
            <a href="<?= $assetPrefix ?>Inventory%20System/Tire_Inventory/apple_installer.php?download=profile" class="btn-install-apk" style="background: #0B132B;">
              <svg style="width: 22px; height: 22px; fill: #C5A059; flex-shrink: 0;" viewBox="0 0 24 24">
                <path d="M18.71 19.5c-.83 1.24-1.71 2.45-3.05 2.47-1.34.03-1.77-.79-3.29-.79-1.53 0-2 .77-3.27.82-1.31.05-2.3-1.32-3.14-2.53C4.25 17 2.94 12.45 4.7 9.39c.87-1.52 2.43-2.48 4.12-2.51 1.28-.02 2.5.87 3.29.87.78 0 2.26-1.07 3.81-.91.65.03 2.47.26 3.64 1.98-.09.06-2.17 1.28-2.15 3.81.03 3.02 2.65 4.03 2.68 4.04-.03.07-.42 1.44-1.38 2.83M15.97 6.37c.61-.75 1.04-1.8 0.92-2.87-.9.04-2.03.6-2.68 1.36-.57.66-.99 1.73-.86 2.76 1.01.08 2.01-.5 2.62-1.25z"/>
              </svg>
              <span>Download iOS App Profile (.mobileconfig)</span>
            </a>

            <a href="<?= $assetPrefix ?>Inventory%20System/Tire_Inventory/login.php?app=1" class="btn-install-pwa">
              <svg style="width: 18px; height: 18px; fill: #0B132B; flex-shrink: 0;" viewBox="0 0 24 24">
                <path d="M19 19H5V5h7V3H5c-1.11 0-2 .9-2 2v14c0 1.1.89 2 2 2h14c1.1 0 2-.9 2-2v-7h-2v7zM14 3v2h3.59l-9.83 9.83 1.41 1.41L19 6.41V10h2V3h-7z"/>
              </svg>
              <span>Open in Safari &rarr; Add to Home Screen</span>
            </a>

            <button type="button" onclick="copyIosLink()" class="btn-install-pwa" style="cursor: pointer;">
              <span>📋 Copy Link for Safari</span>
            </button>
          </div>

          <div class="dl-meta">
            <span>🍏 Platform: <b>Apple iOS &amp; iPadOS</b></span>
            <span>📱 Full Screen: <b>Native Standalone Mode</b></span>
            <span>🔔 Lock-Screen: <b>Apple APNs Web Push Active</b></span>
            <span>🫆 Supports: <b>Face ID &amp; Touch ID</b></span>
          </div>
        </div>
      </div>

      <div class="dl-features">
        <div class="dl-feat-card">
          <div class="dl-feat-icon">💻</div>
          <h3>Dedicated Desktop Window</h3>
          <p>Windows PC app launches in a clean, standalone application window without address bar or browser tabs, keeping cashier screens focused.</p>
        </div>

        <div class="dl-feat-card">
          <div class="dl-feat-icon">📷</div>
          <h3>Stock In / Out Camera</h3>
          <p>Capture delivery receipts, sales invoices, and Purchase Orders directly from your mobile, tablet, or webcam with automatic compression.</p>
        </div>

        <div class="dl-feat-card">
          <div class="dl-feat-icon">🔔</div>
          <h3>Real-Time Push Alerts</h3>
          <p>Receive notifications for Stock In/Out, Transfers in transit, and Adjustment Approvals even when the application is minimized or closed.</p>
        </div>
      </div>

      <!-- Windows Installation Guide -->
      <div class="dl-steps" id="windowsSteps">
        <h4 style="display: flex; align-items: center; gap: 8px; font-size: 15px; margin-bottom: 14px;">
          <span>💻</span> How to Install &amp; Run on Windows PC (Cashier / Warehouse):
        </h4>
        <div style="display: flex; flex-direction: column; gap: 12px;">
          <div style="display: flex; gap: 12px; align-items: flex-start;">
            <span style="background: #0B132B; color: #FFFFFF; font-size: 11px; font-weight: 800; border-radius: 6px; padding: 3px 8px; flex-shrink: 0; margin-top: 2px;">STEP 1</span>
            <div>
              <b style="color: #0B132B;">Download the Executable (.exe):</b>
              <p style="margin-top: 2px; color: #78350F; font-size: 12.5px;">
                Click <b>"Download Desktop App (.exe)"</b> above and save the file to your computer (e.g. into your <b>Downloads</b> or <b>Documents</b> folder).
              </p>
            </div>
          </div>

          <div style="display: flex; gap: 12px; align-items: flex-start;">
            <span style="background: #C5A059; color: #0B132B; font-size: 11px; font-weight: 800; border-radius: 6px; padding: 3px 8px; flex-shrink: 0; margin-top: 2px;">STEP 2</span>
            <div>
              <b style="color: #0B132B;">Copy or Send to Desktop:</b>
              <p style="margin-top: 2px; color: #78350F; font-size: 12.5px;">
                Drag or copy <b>KM_Castillo_Tire_Inventory.exe</b> onto your computer's <b>Desktop</b> (or right-click &rarr; <i>Send to &rarr; Desktop (create shortcut)</i>) for 1-click access every morning.
              </p>
            </div>
          </div>

          <div style="display: flex; gap: 12px; align-items: flex-start;">
            <span style="background: #10B981; color: #FFFFFF; font-size: 11px; font-weight: 800; border-radius: 6px; padding: 3px 8px; flex-shrink: 0; margin-top: 2px;">STEP 3</span>
            <div>
              <b style="color: #0B132B;">Launch in Dedicated Software Mode:</b>
              <p style="margin-top: 2px; color: #78350F; font-size: 12.5px;">
                Double-click the desktop icon. The Tire Inventory System launches in its own standalone, distraction-free application window with no browser address bar or tabs.
              </p>
            </div>
          </div>

          <div style="display: flex; gap: 12px; align-items: flex-start;">
            <span style="background: #3B82F6; color: #FFFFFF; font-size: 11px; font-weight: 800; border-radius: 6px; padding: 3px 8px; flex-shrink: 0; margin-top: 2px;">STEP 4</span>
            <div>
              <b style="color: #0B132B;">Sign In with Branch Credentials:</b>
              <p style="margin-top: 2px; color: #78350F; font-size: 12.5px;">
                Sign in with your branch store staff or administrator account. All inventory movements, transfers, and transactions are synchronized in real-time across Sun Maru, Marpe, and CMR8.
              </p>
            </div>
          </div>
        </div>
      </div>

      <!-- Android Installation & Notification Guide -->
      <div class="dl-steps" id="androidSteps" style="display: none;">
        <h4 style="display: flex; align-items: center; gap: 8px; font-size: 15px; margin-bottom: 14px;">
          <span>🤖</span> How to Install &amp; Enable Notifications on Android:
        </h4>
        <div style="display: flex; flex-direction: column; gap: 12px;">
          <div style="display: flex; gap: 12px; align-items: flex-start;">
            <span style="background: #0B132B; color: #FFFFFF; font-size: 11px; font-weight: 800; border-radius: 6px; padding: 3px 8px; flex-shrink: 0; margin-top: 2px;">STEP 1</span>
            <div>
              <b style="color: #0B132B;">Download &amp; Install the APK:</b>
              <p style="margin-top: 2px; color: #78350F; font-size: 12.5px;">
                Tap <b>"Install Mobile App (Download APK)"</b> above. Open the downloaded file from your Downloads folder. If prompted by Android, tap <b>Settings &rarr; Allow from this source</b>, then tap <b>Install</b>.
              </p>
            </div>
          </div>

          <div style="display: flex; gap: 12px; align-items: flex-start;">
            <span style="background: #F59E0B; color: #FFFFFF; font-size: 11px; font-weight: 800; border-radius: 6px; padding: 3px 8px; flex-shrink: 0; margin-top: 2px;">STEP 2</span>
            <div>
              <b style="color: #0B132B;">🔔 Allow Push Notifications:</b>
              <p style="margin-top: 2px; color: #78350F; font-size: 12.5px;">
                When you first launch the app, Android will ask <i>"Allow KM Castillo Inventory to send you notifications?"</i> &rarr; Tap <b>Allow</b>. This ensures you receive instant sound, vibration, and status bar alerts for stock movements and approvals.
              </p>
            </div>
          </div>

          <div style="display: flex; gap: 12px; align-items: flex-start;">
            <span style="background: #10B981; color: #FFFFFF; font-size: 11px; font-weight: 800; border-radius: 6px; padding: 3px 8px; flex-shrink: 0; margin-top: 2px;">STEP 3</span>
            <div>
              <b style="color: #0B132B;">📷 Allow Camera for Stock In / Out:</b>
              <p style="margin-top: 2px; color: #78350F; font-size: 12.5px;">
                When capturing delivery receipts, invoices, or POs, tap <b>"While using the app"</b> to grant camera permissions for instant receipt photo uploads.
              </p>
            </div>
          </div>

          <div style="display: flex; gap: 12px; align-items: flex-start;">
            <span style="background: #3B82F6; color: #FFFFFF; font-size: 11px; font-weight: 800; border-radius: 6px; padding: 3px 8px; flex-shrink: 0; margin-top: 2px;">STEP 4</span>
            <div>
              <b style="color: #0B132B;">🫆 Enable Biometric Login (1-Time Setup):</b>
              <p style="margin-top: 2px; color: #78350F; font-size: 12.5px;">
                On your first sign-in, enter your Username and Password with <b>"Enable Biometric Login (1-Time Setup)"</b> checked. From then on, the app automatically prompts your fingerprint or face to sign in with one touch.
              </p>
            </div>
          </div>
        </div>
      </div>

      <!-- iOS Installation & Notification Guide -->
      <div class="dl-steps" id="iosSteps" style="display: none; background: #F0FDF4; border-color: #BBF7D0;">
        <h4 style="display: flex; align-items: center; gap: 8px; font-size: 15px; color: #166534; margin-bottom: 14px;">
          <span>🍏</span> How to Install &amp; Enable Notifications on Apple iPhone / iPad:
        </h4>
        <div style="display: flex; flex-direction: column; gap: 12px;">
          <div style="display: flex; gap: 12px; align-items: flex-start;">
            <span style="background: #0B132B; color: #FFFFFF; font-size: 11px; font-weight: 800; border-radius: 6px; padding: 3px 8px; flex-shrink: 0; margin-top: 2px;">STEP 1</span>
            <div>
              <b style="color: #14532D;">Install to Home Screen (Safari):</b>
              <p style="margin-top: 2px; color: #166534; font-size: 12.5px;">
                Open this page in <b>Safari</b> on your iPhone or iPad. Tap the <b>Share</b> button <span style="font-size: 14px;">📤</span> <i>(the square icon with the upward arrow at the bottom)</i>, scroll down and tap <b>"Add to Home Screen"</b> <span style="font-size: 14px;">➕</span>, then tap <b>Add</b> in the top-right corner.
              </p>
            </div>
          </div>

          <div style="display: flex; gap: 12px; align-items: flex-start;">
            <span style="background: #16A34A; color: #FFFFFF; font-size: 11px; font-weight: 800; border-radius: 6px; padding: 3px 8px; flex-shrink: 0; margin-top: 2px;">STEP 2</span>
            <div>
              <b style="color: #14532D;">🔔 Enable Push Notifications:</b>
              <p style="margin-top: 2px; color: #166534; font-size: 12.5px;">
                <b>Important:</b> Open the app from your <b>iPhone Home Screen icon</b> (not a browser tab). Sign in, then tap <b>"Enable Notifications"</b> on the banner at the top. When iOS asks <i>"'KM Castillo' Would Like to Send You Notifications"</i>, tap <b>Allow</b>.
              </p>
            </div>
          </div>

          <div style="display: flex; gap: 12px; align-items: flex-start;">
            <span style="background: #3B82F6; color: #FFFFFF; font-size: 11px; font-weight: 800; border-radius: 6px; padding: 3px 8px; flex-shrink: 0; margin-top: 2px;">STEP 3</span>
            <div>
              <b style="color: #14532D;">🫆 Set Up Face ID / Touch ID (Passkey):</b>
              <p style="margin-top: 2px; color: #166534; font-size: 12.5px;">
                Enter your Username and Password with <b>"Enable Biometric Login (1-Time Setup)"</b> checked, then tap <b>Sign In</b>. When iOS displays <i>"Do you want to save a passkey for [username]?"</i>, tap <b>Continue</b> and scan your Face ID. Future logins will unlock in 1 second with Face ID!
              </p>
            </div>
          </div>

          <div style="display: flex; gap: 12px; align-items: flex-start;">
            <span style="background: #0284C7; color: #FFFFFF; font-size: 11px; font-weight: 800; border-radius: 6px; padding: 3px 8px; flex-shrink: 0; margin-top: 2px;">STEP 4</span>
            <div>
              <b style="color: #14532D;">📷 Camera Access for Receipts:</b>
              <p style="margin-top: 2px; color: #166534; font-size: 12.5px;">
                When recording Stock In or Stock Out, tap the receipt attachment button &rarr; select <b>Take Photo</b> to capture invoices directly with your iPhone camera.
              </p>
            </div>
          </div>
        </div>
      </div>
    </div>

    <script>
      function switchTab(platform) {
        const windowsBtn = document.getElementById('tabWindowsBtn');
        const androidBtn = document.getElementById('tabAndroidBtn');
        const iosBtn = document.getElementById('tabIosBtn');

        const windowsPane = document.getElementById('windowsPane');
        const androidPane = document.getElementById('androidPane');
        const iosPane = document.getElementById('iosPane');

        const windowsSteps = document.getElementById('windowsSteps');
        const androidSteps = document.getElementById('androidSteps');
        const iosSteps = document.getElementById('iosSteps');

        windowsPane.style.display = 'none';
        androidPane.style.display = 'none';
        iosPane.style.display = 'none';

        windowsSteps.style.display = 'none';
        androidSteps.style.display = 'none';
        iosSteps.style.display = 'none';

        [windowsBtn, androidBtn, iosBtn].forEach(btn => {
          btn.style.background = '#FFFFFF';
          btn.style.color = '#334155';
          btn.style.borderColor = '#CBD5E1';
        });

        if (platform === 'windows') {
          windowsPane.style.display = 'block';
          windowsSteps.style.display = 'block';
          windowsBtn.style.background = '#0B132B';
          windowsBtn.style.color = '#FFFFFF';
          windowsBtn.style.borderColor = '#0B132B';
        } else if (platform === 'ios') {
          iosPane.style.display = 'block';
          iosSteps.style.display = 'block';
          iosBtn.style.background = '#0B132B';
          iosBtn.style.color = '#FFFFFF';
          iosBtn.style.borderColor = '#0B132B';
        } else {
          androidPane.style.display = 'block';
          androidSteps.style.display = 'block';
          androidBtn.style.background = '#0B132B';
          androidBtn.style.color = '#FFFFFF';
          androidBtn.style.borderColor = '#0B132B';
        }
      }

      // Automatically detect user device platform
      try {
        const ua = navigator.userAgent || '';
        const isIos = /iPad|iPhone|iPod/.test(ua) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
        const isAndroid = /Android/.test(ua);
        const isWindows = /Windows/.test(ua);

        if (isIos) {
          switchTab('ios');

          // Check if user is trapped inside an In-App Browser (Messenger, Instagram, WhatsApp, Line, etc.)
          const isFb = ua.indexOf('FBAN') > -1 || ua.indexOf('FBAV') > -1 || ua.indexOf('FB_IAB') > -1;
          const isInsta = ua.indexOf('Instagram') > -1;
          const isTwitter = ua.indexOf('Twitter') > -1;
          const isLine = ua.indexOf('Line') > -1;
          const isViber = ua.indexOf('Viber') > -1;
          const isGenericWebView = !('standalone' in window.navigator && window.navigator.standalone) && !window.safari;

          if (isFb || isInsta || isTwitter || isLine || isViber || (isGenericWebView && !window.safari)) {
            const warningEl = document.getElementById('iosInAppWarning');
            if (warningEl) warningEl.style.display = 'block';
          }
        } else if (isAndroid) {
          switchTab('android');
        } else if (isWindows) {
          switchTab('windows');
        } else {
          switchTab('windows');
        }
      } catch (e) {}

      function copyIosLink() {
        const link = window.location.origin + '/Inventory%20System/Tire_Inventory/login.php?app=1';
        if (navigator.clipboard && navigator.clipboard.writeText) {
          navigator.clipboard.writeText(link).then(onCopied).catch(fallbackCopy);
        } else {
          fallbackCopy();
        }
        function fallbackCopy() {
          const ta = document.createElement('textarea');
          ta.value = link;
          document.body.appendChild(ta);
          ta.select();
          try { document.execCommand('copy'); onCopied(); } catch (err) {}
          document.body.removeChild(ta);
        }
        function onCopied() {
          const btnText = document.getElementById('iosCopyBtnText');
          if (btnText) {
            btnText.textContent = '✓ Copied! Now open Safari & paste link';
            setTimeout(() => { btnText.textContent = 'Copy Link to Paste into Safari'; }, 4000);
          }
          alert('Link copied to clipboard!\n\n1. Open Safari on your iPhone\n2. Paste the link into Safari address bar and press Go\n3. Tap Share 📤 & select "Add to Home Screen" ➕');
        }
      }
    </script>

    <div class="dl-footer">
      <span>&copy; <?= date('Y') ?> KM Castillo Tax &amp; Accounting Services</span>
      <div>
        <a href="<?= $assetPrefix ?>index.php">&larr; Back to Main Website</a>
        &nbsp;&bull;&nbsp;
        <a href="<?= $assetPrefix ?>Inventory%20System/Tire_Inventory/login.php">Sign In to Inventory &rarr;</a>
      </div>
    </div>
  </div>
</body>
</html>
