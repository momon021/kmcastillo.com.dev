<?php
/**
 * KM Castillo Eco System — Apple iOS Mobile App Installer & Shortcut Guide
 * Matches Tire Inventory apple_installer.php:
 *   - Guided Safari "Add to Home Screen" shortcut (full-screen mobile app mode)
 *   - Optional 1-tap Apple WebClip Profile (.mobileconfig) download
 *   - Uses KenLogo_white icon & "KM Castillo Eco System" branding
 */

$appUrl   = 'https://kmcastillo.com/KMC_ECO_System/Human%20Resources%20Information%20System/login.php?app=1';
$iconPath = __DIR__ . '/assets/images/hris_app_icon.png';
$iconBase64 = is_file($iconPath) ? base64_encode((string)file_get_contents($iconPath)) : '';

if (isset($_GET['download']) && $_GET['download'] === 'profile') {
    header('Content-Type: application/x-apple-aspen-config');
    header('Content-Disposition: attachment; filename="KM-Castillo-Eco-System.mobileconfig"');

    $uuidProfile = 'B4E91C22-7A01-4D88-9E3A-112233445566';
    $uuidPayload = 'C5F02D33-8B12-4E99-AF4B-667788990011';

    echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0">
<dict>
    <key>PayloadContent</key>
    <array>
        <dict>
            <key>FullScreen</key>
            <true/>
            <key>Icon</key>
            <data><?= $iconBase64 ?></data>
            <key>IsRemovable</key>
            <true/>
            <key>Label</key>
            <string>KM Castillo Eco System</string>
            <key>PayloadDescription</key>
            <string>Installs KM Castillo Eco System HRIS Mobile App on your iPhone or iPad Home Screen</string>
            <key>PayloadDisplayName</key>
            <string>KM Castillo Eco System</string>
            <key>PayloadIdentifier</key>
            <string>com.kmcastillo.hris.webclip</string>
            <key>PayloadType</key>
            <string>com.apple.webClip.managed</string>
            <key>PayloadUUID</key>
            <string><?= $uuidPayload ?></string>
            <key>PayloadVersion</key>
            <integer>1</integer>
            <key>Precomposed</key>
            <true/>
            <key>URL</key>
            <string><?= htmlspecialchars($appUrl, ENT_QUOTES, 'UTF-8') ?></string>
        </dict>
    </array>
    <key>PayloadDescription</key>
    <string>Install KM Castillo Eco System (HRIS, Payroll, Marketing &amp; Billing) on iPhone / iPad</string>
    <key>PayloadDisplayName</key>
    <string>KM Castillo Eco System App</string>
    <key>PayloadIdentifier</key>
    <string>com.kmcastillo.hris.profile</string>
    <key>PayloadOrganization</key>
    <string>K.M. Castillo Tax and Accounting Services</string>
    <key>PayloadRemovalDisallowed</key>
    <false/>
    <key>PayloadType</key>
    <string>Configuration</string>
    <key>PayloadUUID</key>
    <string><?= $uuidProfile ?></string>
    <key>PayloadVersion</key>
    <integer>1</integer>
</dict>
</plist>
<?php
    exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no, viewport-fit=cover">
  <title>KM Castillo Eco System &bull; Install on iPhone &amp; iPad</title>
  <link rel="icon" type="image/png" href="assets/images/hris_app_icon.png">
  <link rel="apple-touch-icon" href="assets/images/hris_app_icon.png">
  <link rel="manifest" href="manifest.json">
  <meta name="apple-mobile-web-app-capable" content="yes">
  <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
  <meta name="apple-mobile-web-app-title" content="KM Castillo Eco System">
  <meta name="theme-color" content="#0B132B">
  <style>
    * { box-sizing: border-box; margin: 0; padding: 0; font-family: -apple-system, BlinkMacSystemFont, 'SF Pro Display', 'Segoe UI', Roboto, sans-serif; }
    body {
      background: #0B132B;
      color: #FFFFFF;
      min-height: 100dvh;
      display: flex;
      flex-direction: column;
      align-items: center;
      justify-content: center;
      padding: calc(20px + env(safe-area-inset-top, 0px)) 18px calc(24px + env(safe-area-inset-bottom, 0px));
    }
    .card {
      background: #FFFFFF;
      color: #0B132B;
      width: 100%;
      max-width: 480px;
      border-radius: 22px;
      padding: 28px 22px;
      box-shadow: 0 22px 54px rgba(0,0,0,0.45);
      text-align: center;
    }
    .app-icon {
      width: 88px;
      height: 88px;
      border-radius: 20px;
      box-shadow: 0 10px 26px rgba(11,19,43,0.28);
      margin-bottom: 14px;
      border: 2px solid #E2E8F0;
      background: #0B132B;
      object-fit: cover;
    }
    .badge-free {
      display: inline-block;
      background: #DCFCE7;
      color: #166534;
      font-size: 11px;
      font-weight: 800;
      padding: 4px 10px;
      border-radius: 999px;
      margin-bottom: 10px;
      border: 1px solid #86EFAC;
      letter-spacing: 0.4px;
    }
    h1 { font-size: 21px; font-weight: 800; margin-bottom: 6px; color: #0B132B; }
    p.sub { font-size: 13.5px; color: #64748B; margin-bottom: 20px; line-height: 1.45; }
    .step-box {
      background: #F8FAFC;
      border: 1.5px solid #E2E8F0;
      border-radius: 14px;
      padding: 15px 16px;
      text-align: left;
      margin-bottom: 14px;
    }
    .step-box b { color: #0B132B; font-size: 14px; display: block; margin-bottom: 6px; }
    .step-box ol { padding-left: 18px; font-size: 13px; color: #334155; line-height: 1.55; }
    .step-box li { margin-bottom: 5px; }
    .bio-note {
      background: #EFF6FF;
      border: 1px solid #BFDBFE;
      color: #1E3A8A;
      border-radius: 10px;
      padding: 10px 13px;
      font-size: 12.2px;
      font-weight: 600;
      margin-bottom: 16px;
      text-align: left;
      line-height: 1.45;
    }
    .btn-apple {
      display: flex;
      align-items: center;
      justify-content: center;
      gap: 8px;
      width: 100%;
      background: #0B132B;
      color: #FFFFFF;
      text-decoration: none;
      padding: 14px 18px;
      border-radius: 12px;
      font-weight: 700;
      font-size: 14.5px;
      margin-bottom: 10px;
    }
    .btn-outline {
      display: block;
      width: 100%;
      background: #F8FAFC;
      color: #0284C7;
      text-decoration: none;
      padding: 12px 16px;
      border-radius: 12px;
      font-weight: 700;
      font-size: 13.5px;
      border: 1.5px solid #BAE6FD;
    }
  </style>
  <script>
    // If launched directly from the iOS Home Screen icon (standalone mobile app mode), go straight to Login
    if (window.navigator.standalone === true || window.matchMedia('(display-mode: standalone)').matches) {
      window.location.replace('login.php?app=1');
    }
  </script>
</head>
<body>
  <div class="card">
    <img src="assets/images/hris_app_icon.png" alt="KM Castillo Eco System" class="app-icon">
    <div><span class="badge-free">OFFICIAL iOS MOBILE APP SHORTCUT</span></div>
    <h1>KM Castillo Eco System</h1>
    <p class="sub">Install the full-screen <b>KM Castillo Eco System</b> mobile app on your iPhone or iPad Home Screen — looks &amp; works like a native iOS app with permanent Face ID / Touch ID login.</p>

    <div class="step-box">
      <b>&#128241; How to Add as Mobile App Shortcut (Safari — 10 Seconds)</b>
      <ol>
        <li>Open this page in <b>Safari</b> on your iPhone or iPad.</li>
        <li>Tap the <b>Share</b> button (<span style="font-weight:800;">&#8593;</span> square with upward arrow) at the bottom of Safari.</li>
        <li>Scroll down and tap <b>"Add to Home Screen"</b>.</li>
        <li>Confirm the name <b>KM Castillo Eco System</b> and tap <b>"Add"</b>.</li>
        <li>Open the new icon on your Home Screen — it launches in <b>full-screen mobile app mode</b> with no Safari address bar!</li>
      </ol>
    </div>

    <div class="bio-note">
      &#128275; <b>Permanent Biometric Login:</b> On first login, check <i>"Enable Permanent Biometric Login"</i> to unlock with <b>Face ID / Touch ID</b> every time (no expiration).
    </div>

    <a href="apple_installer.php?download=profile" class="btn-apple">&#63743; 1-Tap iOS Profile Installer (.mobileconfig)</a>
    <a href="login.php?app=1" class="btn-outline">Open KM Castillo Eco System Now &rarr;</a>
  </div>
</body>
</html>
