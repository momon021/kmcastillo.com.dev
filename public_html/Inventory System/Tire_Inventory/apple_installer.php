<?php
/**
 * KM Castillo Inventory — Apple iOS Installer & Mobile Profile Generator
 * Generates an official Apple iOS WebClip Configuration Profile (.mobileconfig)
 * or provides Safari "Add to Home Screen" instructions for iPhone & iPad.
 */

require_once 'config.php';

$appUrl = 'https://kmcastillo.com/Inventory%20System/Tire_Inventory/login.php?app=1';
$iconPath = __DIR__ . '/assets/images/logo.png';
$iconBase64 = '';
if (file_exists($iconPath)) {
    $iconBase64 = base64_encode(file_get_contents($iconPath));
}

// If direct download of .mobileconfig profile is requested
if (isset($_GET['download']) && $_GET['download'] === 'profile') {
    header('Content-Type: application/x-apple-aspen-config');
    header('Content-Disposition: attachment; filename="KMCastillo-Inventory.mobileconfig"');

    $uuidProfile = '9C2A4F3D-7E81-49B2-9F1C-D3E4F5A6B7C8';
    $uuidPayload = 'A1B2C3D4-E5F6-4A5B-8C9D-0E1F2A3B4C5D';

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
            <string>KM Castillo</string>
            <key>PayloadDescription</key>
            <string>Configures KM Castillo Tire Inventory System Web Clip on Home Screen</string>
            <key>PayloadDisplayName</key>
            <string>KM Castillo Inventory</string>
            <key>PayloadIdentifier</key>
            <string>com.kmcastillo.inventory.webclip</string>
            <key>PayloadType</key>
            <string>com.apple.webClip.managed</string>
            <key>PayloadUUID</key>
            <string><?= $uuidPayload ?></string>
            <key>PayloadVersion</key>
            <integer>1</integer>
            <key>Precomposed</key>
            <true/>
            <key>URL</key>
            <string><?= htmlspecialchars($appUrl) ?></string>
        </dict>
    </array>
    <key>PayloadDescription</key>
    <string>Install KM Castillo Inventory Management App on iPhone / iPad</string>
    <key>PayloadDisplayName</key>
    <string>KM Castillo App Installer</string>
    <key>PayloadIdentifier</key>
    <string>com.kmcastillo.inventory.profile</string>
    <key>PayloadOrganization</key>
    <string>KM Castillo Tire Inventory</string>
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
  <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
  <title>KM Castillo • Install App on iPhone &amp; iPad</title>
  <link rel="icon" type="image/png" href="assets/images/logo.png">
  <link rel="apple-touch-icon" href="assets/images/apple-touch-icon.png">
  <meta name="apple-mobile-web-app-capable" content="yes">
  <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
  <style>
    :root {
      --navy: #0B132B;
      --navy-light: #1C2541;
      --gold: #C5A059;
      --gold-hover: #D4AF37;
      --emerald: #10B981;
      --bg: #F8FAFC;
    }
    * { box-sizing: border-box; margin: 0; padding: 0; font-family: -apple-system, BlinkMacSystemFont, 'SF Pro Display', 'Segoe UI', Roboto, sans-serif; }
    body { background: #0B132B; color: #FFFFFF; min-height: 100vh; display: flex; flex-direction: column; align-items: center; justify-content: center; padding: 20px; }
    .card { background: #FFFFFF; color: #0B132B; width: 100%; max-width: 480px; border-radius: 20px; padding: 28px 24px; box-shadow: 0 20px 50px rgba(0,0,0,0.4); text-align: center; }
    .app-icon { width: 84px; height: 84px; border-radius: 18px; box-shadow: 0 8px 24px rgba(0,0,0,0.15); margin-bottom: 16px; border: 2px solid #E2E8F0; }
    h1 { font-size: 22px; font-weight: 800; margin-bottom: 6px; color: #0B132B; }
    p.sub { font-size: 13.5px; color: #64748B; margin-bottom: 24px; line-height: 1.45; }
    .step-box { background: #F8FAFC; border: 1.5px solid #E2E8F0; border-radius: 14px; padding: 16px; text-align: left; margin-bottom: 16px; }
    .step-box b { color: #0B132B; font-size: 14.5px; display: block; margin-bottom: 4px; }
    .step-box p { font-size: 13px; color: #475569; line-height: 1.4; margin: 0; }
    .btn-apple { display: flex; align-items: center; justify-content: center; gap: 10px; width: 100%; background: #0B132B; color: #FFFFFF; text-decoration: none; padding: 14px 20px; border-radius: 12px; font-weight: 700; font-size: 15px; margin-bottom: 12px; transition: transform 0.15s ease; border: none; cursor: pointer; }
    .btn-apple:hover { transform: scale(1.02); }
    .btn-outline { display: block; width: 100%; background: transparent; color: #0284C7; text-decoration: none; padding: 12px; border-radius: 12px; font-weight: 700; font-size: 14px; border: 1.5px solid #BAE6FD; }
    .badge-free { display: inline-block; background: #DCFCE7; color: #166534; font-size: 11px; font-weight: 800; padding: 3px 8px; border-radius: 999px; margin-bottom: 12px; border: 1px solid #86EFAC; }
  </style>
</head>
<body>

  <div class="card">
    <img src="assets/images/logo.png" alt="KM Castillo" class="app-icon">
    <span class="badge-free">OFFICIAL APPLE iOS INSTALLER</span>
    <h1>KM Castillo Inventory</h1>
    <p class="sub">Install the full app on your iPhone or iPad for native full-screen view and lock-screen push alerts.</p>

    <div class="step-box">
      <b>Method 1: Safari 1-Tap Home Screen (Recommended)</b>
      <p>1. Open this website in <b>Safari</b> on your iPhone.<br>
         2. Tap the <b>Share</b> button <span style="font-size:16px;">📤</span> (box with up arrow).<br>
         3. Scroll down and tap <b>"Add to Home Screen"</b> <span style="font-size:16px;">➕</span>.<br>
         4. Tap <b>Add</b> at top right. The KM Castillo icon will appear on your home screen!</p>
    </div>

    <div class="step-box" style="background: #F0FDF4; border-color: #BBF7D0;">
      <b style="color: #166534;">Method 2: 1-Click iOS Profile (.mobileconfig)</b>
      <p style="color: #166534;">Download the Apple Configuration Profile directly to add the app icon automatically to your home screen.</p>
    </div>

    <a href="apple_installer.php?download=profile" class="btn-apple">
      <svg style="width: 20px; height: 20px; fill: currentColor;" viewBox="0 0 24 24"><path d="M18.71 19.5c-.83 1.24-1.71 2.45-3.05 2.47-1.34.03-1.77-.79-3.29-.79-1.53 0-2 .77-3.27.82-1.31.05-2.3-1.32-3.14-2.53C4.25 17 2.94 12.45 4.7 9.39c.87-1.52 2.43-2.48 4.12-2.51 1.28-.02 2.5.87 3.29.87.78 0 2.26-1.07 3.81-.91.65.03 2.47.26 3.64 1.98-.09.06-2.17 1.28-2.15 3.81.03 3.02 2.65 4.03 2.68 4.04-.03.07-.42 1.44-1.38 2.83M15.97 6.37c.62-.75 1.04-1.8 0.92-2.85-.9.04-2 .6-2.65 1.35-.56.64-1.06 1.71-.92 2.74 1.01.08 2.03-.49 2.65-1.24z"/></svg>
      <span>Download iOS App Profile</span>
    </a>

    <a href="login.php" class="btn-outline">
      &larr; Return to Sign In
    </a>
  </div>

</body>
</html>
