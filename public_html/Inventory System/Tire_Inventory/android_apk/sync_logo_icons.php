<?php
/**
 * Automatically generates Android APK Launcher Icons (Adaptive Foreground and Mipmap densities)
 * ensuring the KM Castillo logo fits perfectly inside Android launcher safe zones (squircle/circle).
 */
function sync_kmc_apk_logo_icons(): void {
    $srcPath = __DIR__ . '/../assets/images/logo.png';
    if (!is_file($srcPath)) {
        $srcPath = 'C:/xampp/htdocs/KM Website/Inventory System/Tire_Inventory/assets/images/logo.png';
    }
    $resBase = str_replace('\\', '/', __DIR__ . '/app/src/main/res');
    if (!is_file($srcPath)) {
        echo "Source logo not found at $srcPath\n";
        return;
    }

    $srcImg = function_exists('imagecreatefrompng') ? @imagecreatefrompng($srcPath) : false;
    if (!$srcImg) {
        echo "GD extension cannot load PNG or is missing.\n";
        return;
    }

    $srcW = imagesx($srcImg);
    $srcH = imagesy($srcImg);

    // 1. Generate Adaptive Icon Foreground (432x432 px transparent canvas)
    // The safe viewport for adaptive icons is the central 66dp of 108dp (61%).
    // We constrain the logo to a maximum of 215px (50% of 432px) to ensure no OEM mask (Samsung squircle, etc.) cuts it off.
    $drawDir = $resBase . '/drawable';
    if (!is_dir($drawDir)) {
        @mkdir($drawDir, 0777, true);
    }

    $fgDim = 432;
    $fgCanvas = imagecreatetruecolor($fgDim, $fgDim);
    imagealphablending($fgCanvas, false);
    imagesavealpha($fgCanvas, true);
    $transparent = imagecolorallocatealpha($fgCanvas, 0, 0, 0, 127);
    imagefill($fgCanvas, 0, 0, $transparent);
    imagealphablending($fgCanvas, true);

    $maxLogoDim = 215; // 50% of 432 ensures it stays comfortably inside any squircle / circle mask
    $ratio = min($maxLogoDim / $srcW, $maxLogoDim / $srcH);
    $dstW = max(1, (int)round($srcW * $ratio));
    $dstH = max(1, (int)round($srcH * $ratio));
    $dstX = (int)round(($fgDim - $dstW) / 2);
    $dstY = (int)round(($fgDim - $dstH) / 2);

    imagecopyresampled($fgCanvas, $srcImg, $dstX, $dstY, 0, 0, $dstW, $dstH, $srcW, $srcH);
    imagepng($fgCanvas, $drawDir . '/ic_launcher_foreground.png');
    imagepng($fgCanvas, $drawDir . '/app_logo.png');
    imagedestroy($fgCanvas);

    // 2. Generate Legacy Mipmap Icons (mdpi to xxxhdpi)
    $sizes = [
        'mipmap-mdpi'    => 48,
        'mipmap-hdpi'    => 72,
        'mipmap-xhdpi'   => 96,
        'mipmap-xxhdpi'  => 144,
        'mipmap-xxxhdpi' => 192,
    ];

    foreach ($sizes as $folder => $dim) {
        $dir = $resBase . '/' . $folder;
        if (!is_dir($dir)) {
            @mkdir($dir, 0777, true);
        }

        // ic_launcher.png (Navy #0B132B square canvas with centered logo)
        $canvas = imagecreatetruecolor($dim, $dim);
        imagealphablending($canvas, false);
        imagesavealpha($canvas, true);
        $navy = imagecolorallocate($canvas, 11, 19, 43);
        imagefill($canvas, 0, 0, $navy);
        imagealphablending($canvas, true);

        $maxDim = (int)round($dim * 0.52); // 52% of canvas
        $r = min($maxDim / $srcW, $maxDim / $srcH);
        $w = max(1, (int)round($srcW * $r));
        $h = max(1, (int)round($srcH * $r));
        $x = (int)round(($dim - $w) / 2);
        $y = (int)round(($dim - $h) / 2);

        imagecopyresampled($canvas, $srcImg, $x, $y, 0, 0, $w, $h, $srcW, $srcH);
        imagepng($canvas, $dir . '/ic_launcher.png');
        imagedestroy($canvas);

        // ic_launcher_round.png (Circular navy badge with centered logo)
        $roundCanvas = imagecreatetruecolor($dim, $dim);
        imagealphablending($roundCanvas, false);
        imagesavealpha($roundCanvas, true);
        $transRound = imagecolorallocatealpha($roundCanvas, 0, 0, 0, 127);
        imagefill($roundCanvas, 0, 0, $transRound);
        imagealphablending($roundCanvas, true);

        // Draw antialiased filled circle
        $navyRound = imagecolorallocate($roundCanvas, 11, 19, 43);
        imagefilledellipse($roundCanvas, (int)($dim / 2), (int)($dim / 2), $dim - 2, $dim - 2, $navyRound);

        imagecopyresampled($roundCanvas, $srcImg, $x, $y, 0, 0, $w, $h, $srcW, $srcH);
        imagepng($roundCanvas, $dir . '/ic_launcher_round.png');
        imagedestroy($roundCanvas);
    }

    imagedestroy($srcImg);
}

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === 'sync_logo_icons.php') {
    sync_kmc_apk_logo_icons();
}
