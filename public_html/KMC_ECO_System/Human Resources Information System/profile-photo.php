<?php
require __DIR__.'/config.php';
$u = require_login();
$id = (int)($_GET['id'] ?? 0);

try {
    if ($id > 0) {
        $pdo = db();
        $s = $pdo->prepare('SELECT profile_picture FROM employees WHERE id = ? LIMIT 1');
        $s->execute([$id]);
        $name = (string)$s->fetchColumn();
        $mime = profile_photo_mime($name);
        $path = STORAGE_PATH . '/' . $name;

        // 1. Serve from local/server storage directory if present
        if ($mime && $name !== '' && is_file($path)) {
            header('Content-Type: ' . $mime);
            header('X-Content-Type-Options: nosniff');
            header('Cache-Control: private, no-store, max-age=0');
            readfile($path);
            exit;
        }

        // 2. Fallback: Serve from Hostinger MySQL `kmc_state_store` (`profile_photo_{id}`)
        $st = $pdo->prepare('SELECT payload FROM kmc_state_store WHERE store_key = ? LIMIT 1');
        $st->execute(['profile_photo_' . $id]);
        $rawPayload = $st->fetchColumn();
        if ($rawPayload) {
            $data = json_decode((string)$rawPayload, true);
            if (is_array($data) && !empty($data['b64'])) {
                $bytes = base64_decode((string)$data['b64'], true);
                $dbMime = $data['mime'] ?? $mime ?? 'image/jpeg';
                if ($bytes !== false) {
                    if ($name !== '') {
                        if (!is_dir(STORAGE_PATH)) {
                            @mkdir(STORAGE_PATH, 0755, true);
                        }
                        @file_put_contents($path, $bytes);
                    }
                    header('Content-Type: ' . $dbMime);
                    header('X-Content-Type-Options: nosniff');
                    header('Cache-Control: private, no-store, max-age=0');
                    echo $bytes;
                    exit;
                }
            }
        }
    }
} catch (Throwable $error) {
    // Fall through to default logo
}

// 3. Graceful fallback to company logo so <img> never renders a broken image icon
$fallbackLogo = __DIR__ . '/assets/images/logo.png';
if (is_file($fallbackLogo)) {
    header('Content-Type: image/png');
    header('Cache-Control: private, no-store');
    readfile($fallbackLogo);
    exit;
}
http_response_code(404);
