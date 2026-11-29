<?php
declare(strict_types=1);
require_once __DIR__ . '/../shared/ecosystem_core.php';

/**
 * Prepare both transparent black PNG (for HTML) and flat white-background JPEG (for native PDF /DCTDecode)
 */
function kmc_prepare_black_logo_assets(): array {
    $whitePath = __DIR__ . '/assets/images/KenLogo_white.png';
    $blackPngPath = __DIR__ . '/assets/images/KenLogo_black.png';
    $blackJpgPath = __DIR__ . '/assets/images/KenLogo_black_flat.jpg';

    if (file_exists($whitePath) && function_exists('imagecreatefrompng') && !file_exists($blackJpgPath)) {
        $src = @imagecreatefrompng($whitePath);
        if ($src) {
            $w = imagesx($src);
            $h = imagesy($src);

            // Invert white strokes to black while preserving alpha channel
            imagealphablending($src, false);
            imagesavealpha($src, true);
            imagefilter($src, IMG_FILTER_NEGATE);
            @imagepng($src, $blackPngPath);

            // Composite black logo with alpha onto a pure white canvas for PDF /DCTDecode XObject
            $jpgOut = imagecreatetruecolor($w, $h);
            $white = imagecolorallocate($jpgOut, 255, 255, 255);
            imagefill($jpgOut, 0, 0, $white);
            imagealphablending($jpgOut, true);
            imagecopy($jpgOut, $src, 0, 0, 0, 0, $w, $h);
            @imagejpeg($jpgOut, $blackJpgPath, 98);

            imagedestroy($jpgOut);
            imagedestroy($src);
        }
    }

    return [
        'png' => $blackPngPath,
        'jpg' => $blackJpgPath,
        'white' => $whitePath,
    ];
}

function kmc_get_black_logo_data_uri(): string {
    $paths = kmc_prepare_black_logo_assets();
    $usePath = file_exists($paths['png']) ? $paths['png'] : $paths['white'];
    if (file_exists($usePath)) {
        return 'data:image/png;base64,' . base64_encode((string)file_get_contents($usePath));
    }
    return 'assets/images/KenLogo_white.png';
}

/**
 * Retrieve or build SOA record by ID
 */
function kmc_get_soa_record(string $soaId): array {
    $state = kmc_get_state();
    $soas = $state['soas'] ?? [];
    foreach ($soas as $s) {
        if ((string)$s['soa_no'] === $soaId || (string)($s['eng_id'] ?? '') === $soaId) {
            return $s;
        }
    }

    foreach ($state['pipeline'] as $p) {
        if ($p['id'] === $soaId) {
            $num = preg_replace('/\D+/', '', $p['id']);
            $soaNo = '243' . str_pad(substr($num, -3), 3, '0', STR_PAD_LEFT);
            return [
                'soa_no' => $soaNo,
                'eng_id' => $p['id'],
                'client_name' => strtoupper($p['client']),
                'client_email' => strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $p['client'])) . '@gmail.com',
                'date' => date('m/d/Y'),
                'terms' => 'Due on receipt',
                'due_date' => date('m/d/Y'),
                'items' => [
                    [
                        'type' => $p['is_special_project'] ? 'Professional fee-Special' : 'Professional fee-Retainer',
                        'description' => 'Professional fee for ' . $p['service'],
                        'rate' => (float)$p['fee'],
                        'amount' => (float)$p['fee'],
                    ]
                ]
            ];
        }
    }

    return [
        'soa_no' => '243013',
        'eng_id' => 'ENG-2026-000',
        'client_name' => 'HAZEL DAYAO CONEJOS',
        'client_email' => 'hazeldayaoconejos@gmail.com',
        'date' => '11/09/2026',
        'terms' => 'Due on receipt',
        'due_date' => '11/09/2026',
        'items' => [
            [
                'type' => 'Professional fee-Special',
                'description' => 'Professional fee for One time Set up fee of Inventory Accounting System',
                'rate' => 10000.00,
                'amount' => 10000.00,
            ],
            [
                'type' => 'Professional fee-Special',
                'description' => 'Professional fee for the Monthly Inventory System Subscription (Sun Maru, Marpe and CMR8)',
                'rate' => 6000.00,
                'amount' => 6000.00,
            ]
        ]
    ];
}

/**
 * Pure-PHP PDF 1.4 Generator with Embedded KM CASTILLO Logo Image (/Im1 DCTDecode XObject)
 */
function kmc_generate_soa_pdf_binary(array $soa): string {
    $paths = kmc_prepare_black_logo_assets();
    $hasJpgLogo = file_exists($paths['jpg']);
    $jpgBytes = $hasJpgLogo ? (string)file_get_contents($paths['jpg']) : '';
    $imgInfo = $hasJpgLogo ? @getimagesize($paths['jpg']) : false;
    $imgW = $imgInfo ? (int)$imgInfo[0] : 400;
    $imgH = $imgInfo ? (int)$imgInfo[1] : 300;

    $total = 0.0;
    foreach ($soa['items'] as $it) {
        $total += (float)$it['amount'];
    }
    $esc = fn(string $s): string => str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $s);

    $lines = [];
    // Company Header (Top Right)
    $lines[] = "0 0 0 rg";
    $lines[] = "BT /F2 11 Tf 395 752 Td (KM CASTILLO TAX AND) Tj ET";
    $lines[] = "BT /F2 11 Tf 395 738 Td (ACCOUNTING SERVICES) Tj ET";
    $lines[] = "BT /F1 8.5 Tf 395 723 Td (Ground Floor Rosas Arcade Building 262 General Luna) Tj ET";
    $lines[] = "BT /F1 8.5 Tf 395 711 Td (Malabon City, PHILIPPINES) Tj ET";
    $lines[] = "BT /F1 8.5 Tf 395 699 Td (1470) Tj ET";
    $lines[] = "BT /F1 8.5 Tf 395 687 Td (admin@kmcastillo.com) Tj ET";

    // Draw actual embedded KM CASTILLO script logo image at Top Left
    if ($hasJpgLogo && $jpgBytes !== '') {
        $drawW = 192;
        $drawH = (int)round($drawW * ($imgH / max(1, $imgW)));
        $drawY = 768 - $drawH;
        $lines[] = "q {$drawW} 0 0 {$drawH} 34 {$drawY} cm /Im1 Do Q";
    } else {
        $lines[] = "BT /F2 26 Tf 38 740 Td (KM CASTILLO) Tj ET";
    }

    // STATEMENT OF ACCOUNT Heading (#5a87a1)
    $lines[] = "0.35 0.53 0.63 rg BT /F1 14 Tf 36 616 Td (STATEMENT OF ACCOUNT) Tj ET";

    // BILL TO & Metadata
    $lines[] = "0.55 0.61 0.65 rg BT /F1 8.5 Tf 36 592 Td (BILL TO) Tj ET";
    $lines[] = "0 0 0 rg BT /F1 9.5 Tf 36 578 Td (" . $esc(strtoupper((string)$soa['client_name'])) . ") Tj ET";

    $lines[] = "0.55 0.61 0.65 rg BT /F1 8.5 Tf 380 592 Td (STATEMENT OF) Tj ET";
    $lines[] = "0.55 0.61 0.65 rg BT /F1 8.5 Tf 380 580 Td (ACCOUNT) Tj ET";
    $lines[] = "0 0 0 rg BT /F1 9 Tf 462 592 Td (" . $esc((string)$soa['soa_no']) . ") Tj ET";

    $lines[] = "0.55 0.61 0.65 rg BT /F1 8.5 Tf 380 564 Td (DATE) Tj ET";
    $lines[] = "0 0 0 rg BT /F1 9 Tf 462 564 Td (" . $esc((string)$soa['date']) . ") Tj ET";

    $lines[] = "0.55 0.61 0.65 rg BT /F1 8.5 Tf 380 550 Td (TERMS) Tj ET";
    $lines[] = "0 0 0 rg BT /F1 9 Tf 462 550 Td (" . $esc((string)$soa['terms']) . ") Tj ET";

    $lines[] = "0.55 0.61 0.65 rg BT /F1 8.5 Tf 380 536 Td (DUE DATE) Tj ET";
    $lines[] = "0 0 0 rg BT /F1 9 Tf 462 536 Td (" . $esc((string)$soa['due_date']) . ") Tj ET";

    // Table Header Bar (#dce8f0)
    $lines[] = "0.863 0.910 0.941 rg 36 496 540 20 re f";
    $lines[] = "0.35 0.53 0.63 rg BT /F1 8.5 Tf 122 503 Td (DESCRIPTION) Tj ET";
    $lines[] = "0.35 0.53 0.63 rg BT /F1 8.5 Tf 402 503 Td (RATE) Tj ET";
    $lines[] = "0.35 0.53 0.63 rg BT /F1 8.5 Tf 520 503 Td (AMOUNT) Tj ET";

    // Line Items
    $y = 476;
    $lines[] = "0 0 0 rg";
    foreach ($soa['items'] as $item) {
        $typeParts = explode('-', (string)$item['type'], 2);
        $lines[] = "BT /F1 9 Tf 40 {$y} Td (" . $esc($typeParts[0] . (isset($typeParts[1]) ? '-' : '')) . ") Tj ET";
        if (isset($typeParts[1])) {
            $lines[] = "BT /F1 9 Tf 40 " . ($y - 12) . " Td (" . $esc($typeParts[1]) . ") Tj ET";
        }
        $descLines = explode("\n", wordwrap((string)$item['description'], 48, "\n"));
        $dy = $y;
        foreach ($descLines as $dl) {
            $lines[] = "BT /F1 9 Tf 122 {$dy} Td (" . $esc($dl) . ") Tj ET";
            $dy -= 12;
        }
        $rateStr = number_format((float)$item['rate'], 2);
        $amtStr = number_format((float)$item['amount'], 2);
        $lines[] = "BT /F1 9 Tf 392 {$y} Td (" . $esc($rateStr) . ") Tj ET";
        $lines[] = "BT /F1 9 Tf 515 {$y} Td (" . $esc($amtStr) . ") Tj ET";
        $y = min($dy, $y - 24) - 8;
    }

    // Dashed Line
    $dashY = $y - 4;
    $lines[] = "0.72 0.77 0.80 RG 0.8 w [3 3] 0 d 36 {$dashY} m 576 {$dashY} l S [] 0 d";

    // Balance Due
    $balY = $dashY - 24;
    $lines[] = "0.55 0.61 0.65 rg BT /F1 9.5 Tf 298 {$balY} Td (BALANCE DUE) Tj ET";
    $lines[] = "0 0 0 rg BT /F2 13.5 Tf 482 {$balY} Td (PHP" . $esc(number_format($total, 2)) . ") Tj ET";

    // Bank Details Box (#e3eff6)
    $boxTop = $balY - 18;
    $boxH = 88;
    $boxBottom = $boxTop - $boxH;
    $lines[] = "0.890 0.937 0.965 rg 36 {$boxBottom} 540 {$boxH} re f";
    $lines[] = "0 0 0 rg";
    $by = $boxTop - 14;
    foreach ([
        "Bank Details",
        "Unionbank of the Philippines",
        "K.M. Castillo Tax and Accounting Services",
        "Account No. 0031-7000-5532",
        "",
        "Bank of the Philippine Islands:",
        "KM Castillo Tax and Accounting Services",
        "Account No. 3979-5272-37"
    ] as $bl) {
        if ($bl !== '') {
            $lines[] = "BT /F1 8.5 Tf 44 {$by} Td (" . $esc($bl) . ") Tj ET";
        }
        $by -= 10;
    }

    // Footer Page 1 of 1
    $lines[] = "0.55 0.61 0.65 rg BT /F1 8 Tf 285 28 Td (Page 1 of 1) Tj ET";

    $stream = implode("\n", $lines);
    $len = strlen($stream);

    $objs = [];
    $objs[1] = "1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n";
    $objs[2] = "2 0 obj\n<< /Type /Pages /Kids [3 0 R] /Count 1 >>\nendobj\n";
    $xObjRef = ($hasJpgLogo && $jpgBytes !== '') ? " /XObject << /Im1 7 0 R >>" : "";
    $objs[3] = "3 0 obj\n<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 4 0 R /F2 5 0 R >>{$xObjRef} >> /Contents 6 0 R >>\nendobj\n";
    $objs[4] = "4 0 obj\n<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>\nendobj\n";
    $objs[5] = "5 0 obj\n<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >>\nendobj\n";
    $objs[6] = "6 0 obj\n<< /Length {$len} >>\nstream\n{$stream}\nendstream\nendobj\n";
    if ($hasJpgLogo && $jpgBytes !== '') {
        $jpgLen = strlen($jpgBytes);
        $objs[7] = "7 0 obj\n<< /Type /XObject /Subtype /Image /Width {$imgW} /Height {$imgH} /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length {$jpgLen} >>\nstream\n{$jpgBytes}\nendstream\nendobj\n";
    }

    $pdf = "%PDF-1.4\n";
    $offsets = [];
    $countObjs = count($objs);
    foreach ($objs as $i => $obj) {
        $offsets[$i] = strlen($pdf);
        $pdf .= $obj;
    }
    $xrefPos = strlen($pdf);
    $totalEntries = $countObjs + 1;
    $pdf .= "xref\n0 {$totalEntries}\n0000000000 65535 f \n";
    for ($i = 1; $i <= $countObjs; $i++) {
        $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
    }
    $pdf .= "trailer\n<< /Size {$totalEntries} /Root 1 0 R >>\nstartxref\n{$xrefPos}\n%%EOF";
    return $pdf;
}

/**
 * Render the 100% Carbon-Copy Statement of Account HTML (for PDF Print View & Email Preview)
 */
function kmc_render_soa_document_html(array $soa, bool $isEmbedded = false): string {
    $logoSrc = kmc_get_black_logo_data_uri();
    $hasBlackFile = file_exists(__DIR__ . '/assets/images/KenLogo_black.png');
    $imgFilter = $hasBlackFile ? '' : 'filter: brightness(0); -webkit-filter: brightness(0);';

    $total = 0.0;
    foreach ($soa['items'] as $it) {
        $total += (float)$it['amount'];
    }

    ob_start();
    ?>
    <div class="soa-paper" style="width:100%;max-width:794px;min-height:<?=$isEmbedded?'680px':'1050px'?>;margin:0 auto;background:#ffffff;color:#000000;font-family:Arial,Helvetica,sans-serif;padding:<?=$isEmbedded?'32px 36px':'48px 54px'?>;box-sizing:border-box;position:relative;display:flex;flex-direction:column;justify-content:space-between;<?=!$isEmbedded?'box-shadow:0 6px 24px rgba(0,0,0,0.12);':''?>">
      <div>
        <!-- Top Header: Left Logo & Right Company Address -->
        <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:24px;">
          <div style="padding-top:4px;">
            <img src="<?=$logoSrc?>" alt="KM CASTILLO" style="width:245px;max-width:100%;height:auto;object-fit:contain;<?=$imgFilter?>">
          </div>
          <div style="width:265px;text-align:left;line-height:1.35;">
            <div style="font-size:13.5px;font-weight:700;color:#000000;letter-spacing:0.01em;">
              KM CASTILLO TAX AND<br>ACCOUNTING SERVICES
            </div>
            <div style="font-size:10.5px;color:#111111;margin-top:4px;line-height:1.45;">
              Ground Floor Rosas Arcade Building 262 General Luna<br>
              Malabon City, PHILIPPINES<br>
              1470<br>
              admin@kmcastillo.com
            </div>
          </div>
        </div>

        <!-- Title: STATEMENT OF ACCOUNT -->
        <div style="font-size:19px;font-weight:400;color:#5a87a1;letter-spacing:0.01em;margin:34px 0 14px;">
          STATEMENT OF ACCOUNT
        </div>

        <!-- BILL TO & Metadata Grid -->
        <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:24px;margin-bottom:28px;">
          <div style="flex:1;">
            <div style="font-size:11px;color:#8c9ba5;text-transform:uppercase;margin-bottom:4px;">BILL TO</div>
            <div style="font-size:12px;color:#000000;font-weight:400;text-transform:uppercase;"><?=htmlspecialchars((string)$soa['client_name'])?></div>
          </div>

          <table style="border-collapse:collapse;font-size:11.5px;width:270px;">
            <tr>
              <td style="color:#8c9ba5;padding:2px 14px 2px 0;vertical-align:top;text-transform:uppercase;">STATEMENT OF<br>ACCOUNT</td>
              <td style="color:#000000;padding:2px 0;vertical-align:top;"><?=htmlspecialchars((string)$soa['soa_no'])?></td>
            </tr>
            <tr>
              <td style="color:#8c9ba5;padding:4px 14px 2px 0;text-transform:uppercase;">DATE</td>
              <td style="color:#000000;padding:4px 0 2px;"><?=htmlspecialchars((string)$soa['date'])?></td>
            </tr>
            <tr>
              <td style="color:#8c9ba5;padding:3px 14px 2px 0;text-transform:uppercase;">TERMS</td>
              <td style="color:#000000;padding:3px 0 2px;"><?=htmlspecialchars((string)$soa['terms'])?></td>
            </tr>
            <tr>
              <td style="color:#8c9ba5;padding:3px 14px 2px 0;text-transform:uppercase;">DUE DATE</td>
              <td style="color:#000000;padding:3px 0 2px;"><?=htmlspecialchars((string)$soa['due_date'])?></td>
            </tr>
          </table>
        </div>

        <!-- Line Items Table -->
        <table style="width:100%;border-collapse:collapse;margin-bottom:8px;">
          <thead>
            <tr style="background-color:#dce8f0;color:#5a87a1;font-size:11.5px;text-transform:uppercase;">
              <th style="width:20%;padding:7px 8px;text-align:left;font-weight:400;"></th>
              <th style="width:52%;padding:7px 8px;text-align:left;font-weight:400;">DESCRIPTION</th>
              <th style="width:14%;padding:7px 8px;text-align:right;font-weight:400;">RATE</th>
              <th style="width:14%;padding:7px 8px;text-align:right;font-weight:400;">AMOUNT</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($soa['items'] as $it):
              $typeFormatted = str_replace('-', "-<br>", htmlspecialchars((string)$it['type']));
            ?>
              <tr style="font-size:12px;color:#000000;vertical-align:top;">
                <td style="padding:10px 8px;line-height:1.35;"><?=$typeFormatted?></td>
                <td style="padding:10px 8px;line-height:1.35;"><?=nl2br(htmlspecialchars((string)$it['description']))?></td>
                <td style="padding:10px 8px;text-align:right;"><?=number_format((float)$it['rate'], 2)?></td>
                <td style="padding:10px 8px;text-align:right;"><?=number_format((float)$it['amount'], 2)?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>

        <!-- Dashed Divider -->
        <div style="border-top:1px dashed #b8c4cc;margin:14px 0 18px;"></div>

        <!-- Balance Due Row -->
        <div style="display:flex;justify-content:flex-end;align-items:baseline;gap:90px;padding:0 8px;margin-bottom:18px;">
          <span style="font-size:12px;color:#8c9ba5;text-transform:uppercase;">BALANCE DUE</span>
          <span style="font-size:18.5px;font-weight:700;color:#000000;">PHP<?=number_format($total, 2)?></span>
        </div>

        <!-- Bank Details Box -->
        <div style="background-color:#e3eff6;padding:13px 16px;font-size:11.5px;color:#000000;line-height:1.35;">
          <div>Bank Details</div>
          <div>Unionbank of the Philippines</div>
          <div>K.M. Castillo Tax and Accounting Services</div>
          <div>Account No. 0031-7000-5532</div>
          <br>
          <div>Bank of the Philippine Islands:</div>
          <div>KM Castillo Tax and Accounting Services</div>
          <div>Account No. 3979-5272-37</div>
        </div>
      </div>

      <!-- Footer -->
      <div style="text-align:center;font-size:10px;color:#8c9ba5;padding-top:36px;">
        Page 1 of 1
      </div>
    </div>
    <?php
    return (string)ob_get_clean();
}

// Direct invocation for viewing / printing / downloading PDF
if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === 'soa_pdf.php') {
    $soaId = (string)($_GET['id'] ?? '243013');
    $soa = kmc_get_soa_record($soaId);

    if (!empty($_GET['download'])) {
        $pdfBytes = kmc_generate_soa_pdf_binary($soa);
        $safeClient = preg_replace('/[^A-Z0-9]+/', '_', strtoupper((string)$soa['client_name']));
        $fname = "SOA_{$soa['soa_no']}_{$safeClient}.pdf";
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="' . $fname . '"');
        header('Content-Length: ' . strlen($pdfBytes));
        echo $pdfBytes;
        exit;
    }
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <title>Statement of Account #<?=htmlspecialchars((string)$soa['soa_no'])?> - <?=htmlspecialchars((string)$soa['client_name'])?></title>
  <style>
    body { margin: 0; background: #525659; font-family: Arial, sans-serif; padding: 28px 16px; }
    .print-toolbar {
      max-width: 794px; margin: 0 auto 16px; background: #1e293b; color: #fff;
      padding: 12px 20px; border-radius: 8px; display: flex; align-items: center; justify-content: space-between;
    }
    .print-toolbar a, .print-toolbar button {
      background: #0284c7; color: #fff; border: none; padding: 8px 14px; border-radius: 6px;
      font-size: 13px; font-weight: 600; cursor: pointer; text-decoration: none; margin-left: 8px;
    }
    @media print {
      body { background: #ffffff; padding: 0; }
      .print-toolbar { display: none !important; }
      .soa-paper { box-shadow: none !important; padding: 20px 28px !important; min-height: 96vh !important; }
    }
  </style>
</head>
<body>
  <div class="print-toolbar">
    <div>
      <b>STATEMENT OF ACCOUNT #<?=htmlspecialchars((string)$soa['soa_no'])?></b>
      <span style="font-size:12px;color:#cbd5e1;margin-left:10px;"><?=htmlspecialchars((string)$soa['client_name'])?></span>
    </div>
    <div>
      <a href="index.php" style="background:#475569;">&larr; Back to Billing</a>
      <a href="soa_pdf.php?id=<?=urlencode((string)$soa['soa_no'])?>&amp;download=1" style="background:#15803d;">⬇️ Download .PDF</a>
      <button onclick="window.print()">🖨️ Print / Save PDF</button>
    </div>
  </div>
  <?=kmc_render_soa_document_html($soa, false)?>
  <?php if (!empty($_GET['autoprint'])): ?>
    <script>window.onload = function(){ window.print(); };</script>
  <?php endif; ?>
</body>
</html>
<?php
}
