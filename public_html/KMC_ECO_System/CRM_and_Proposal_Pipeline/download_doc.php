<?php
declare(strict_types=1);

require_once __DIR__ . '/marketing_engine.php';

$me = kmc_require_system_login('crm');

$rawFile = (string)($_GET['file'] ?? '');
$safeName = basename($rawFile);

if ($safeName === '' || $safeName === '.' || $safeName === '..' || strpos($safeName, '/') !== false || strpos($safeName, '\\') !== false) {
    http_response_code(400);
    echo 'Invalid document filename.';
    exit;
}

$fullPath = KMC_MKT_UPLOAD_DIR . '/' . $safeName;
if (!is_file($fullPath) || !is_readable($fullPath)) {
    http_response_code(404);
    echo 'Document file not found on server storage. Please upload the actual file via Client Inquiries or Operations Turnover.';
    exit;
}

$ext = strtolower(pathinfo($safeName, PATHINFO_EXTENSION));
$mimeMap = [
    'pdf'  => 'application/pdf',
    'png'  => 'image/png',
    'jpg'  => 'image/jpeg',
    'jpeg' => 'image/jpeg',
    'gif'  => 'image/gif',
    'webp' => 'image/webp',
    'doc'  => 'application/msword',
    'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    'xls'  => 'application/vnd.ms-excel',
    'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    'csv'  => 'text/csv',
    'txt'  => 'text/plain',
];
$mime = $mimeMap[$ext] ?? 'application/octet-stream';
$disposition = isset($_GET['download']) ? 'attachment' : 'inline';

header('Content-Type: ' . $mime);
header('Content-Disposition: ' . $disposition . '; filename="' . str_replace('"', '', $safeName) . '"');
header('Content-Length: ' . (string)filesize($fullPath));
header('X-Content-Type-Options: nosniff');
readfile($fullPath);
exit;
