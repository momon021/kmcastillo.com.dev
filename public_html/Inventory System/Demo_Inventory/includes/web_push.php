<?php
/**
 * KM Castillo Inventory System
 * Pure PHP Web Push Dispatcher (RFC 8291 aes128gcm & RFC 8292 VAPID)
 * Natively delivers lock-screen notifications to Apple iOS (16.4+ APNs), Android Web, and Desktop browsers.
 */

if (!defined('KMC_VAPID_PUBLIC')) {
    define('KMC_VAPID_PUBLIC', 'BG6hVxVRfcnX1kC3VEPZKl2h6C0eoNkeNYpDdeaXbOoq_g2FRY8oTMH-SPja-yj5UcxETnMbqicLkG_1-yUPHHU');
}
if (!defined('KMC_VAPID_SUBJECT')) {
    define('KMC_VAPID_SUBJECT', 'mailto:admin@kmcastillo.com');
}

/**
 * Encrypts and sends a Web Push notification to an APNs/FCM endpoint.
 */
function kmc_send_web_push(array $subscription, array $payload): array {
    $endpoint = trim($subscription['endpoint'] ?? '');
    $clientPubB64 = trim($subscription['keys']['p256dh'] ?? ($subscription['p256dh'] ?? ''));
    $clientAuthB64 = trim($subscription['keys']['auth'] ?? ($subscription['auth'] ?? ''));

    if ($endpoint === '' || $clientPubB64 === '' || $clientAuthB64 === '') {
        return ['success' => false, 'error' => 'Missing subscription credentials'];
    }

    $clientPubRaw = kmc_b64url_decode($clientPubB64);
    $clientAuth = kmc_b64url_decode($clientAuthB64);

    if (strlen($clientPubRaw) !== 65 || strlen($clientAuth) < 16) {
        return ['success' => false, 'error' => 'Invalid client key length'];
    }

    // 1. Generate Ephemeral Server ECDH Key Pair on prime256v1
    $opensslCnf = 'C:/xampp/apache/conf/openssl.cnf';
    if (!is_file($opensslCnf)) {
        $opensslCnf = 'C:/xampp/php/extras/ssl/openssl.cnf';
    }
    if (is_file($opensslCnf)) {
        putenv("OPENSSL_CONF=" . $opensslCnf);
    }

    $ecConfig = [
        'curve_name'       => 'prime256v1',
        'private_key_type' => OPENSSL_KEYTYPE_EC,
    ];
    if (is_file($opensslCnf)) {
        $ecConfig['config'] = $opensslCnf;
    }

    $serverPriv = openssl_pkey_new($ecConfig);
    if (!$serverPriv) {
        return ['success' => false, 'error' => 'Failed to initialize server EC key: ' . openssl_error_string()];
    }

    $serverDetails = openssl_pkey_get_details($serverPriv);
    if (empty($serverDetails['ec']['x']) || empty($serverDetails['ec']['y'])) {
        return ['success' => false, 'error' => 'Failed to extract EC coordinates'];
    }
    $serverPubRaw = "\x04" . $serverDetails['ec']['x'] . $serverDetails['ec']['y'];

    // 2. Compute Shared Secret using ECDH
    $clientPubPem = kmc_pubkey_to_pem($clientPubRaw);
    $clientPubKeyResource = openssl_pkey_get_public($clientPubPem);
    if (!$clientPubKeyResource) {
        return ['success' => false, 'error' => 'Invalid client public key'];
    }

    $sharedSecret = openssl_pkey_derive($clientPubKeyResource, $serverPriv, 32);
    if (!$sharedSecret || strlen($sharedSecret) !== 32) {
        return ['success' => false, 'error' => 'ECDH derivation failed'];
    }

    // 3. RFC 8291 Key Derivation (AES-128-GCM)
    $salt = random_bytes(16);
    $authInfo = "WebPush: info\0" . $clientPubRaw . $serverPubRaw;
    $prkKey = kmc_hkdf($clientAuth, $sharedSecret, $authInfo, 32);

    $cekInfo = "Content-Encoding: aes128gcm\0";
    $cek = kmc_hkdf($salt, $prkKey, $cekInfo, 16);

    $nonceInfo = "Content-Encoding: nonce\0";
    $nonce = kmc_hkdf($salt, $prkKey, $nonceInfo, 12);

    $payloadJson = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $padded = $payloadJson . "\x02";

    $tag = '';
    $ciphertext = openssl_encrypt($padded, 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag, '', 16);
    if ($ciphertext === false) {
        return ['success' => false, 'error' => 'AES-128-GCM encryption failed'];
    }

    // Build RFC 8291 Body: salt (16) || rs (4) || idlen (1) || server_pub (65) || ciphertext + tag
    $recordSize = pack('N', 4096);
    $body = $salt . $recordSize . chr(strlen($serverPubRaw)) . $serverPubRaw . $ciphertext . $tag;

    // 4. VAPID JWT (RFC 8292)
    $parts = parse_url($endpoint);
    $aud = ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? 'web.push.apple.com');
    if (!empty($parts['port'])) {
        $aud .= ':' . $parts['port'];
    }

    $vapidJwt = kmc_generate_vapid_jwt($aud);
    if (!$vapidJwt) {
        return ['success' => false, 'error' => 'VAPID JWT generation failed'];
    }

    // 5. Send HTTP/2 Request to Apple APNs / Web Push Endpoint
    $headers = [
        'Content-Type: application/octet-stream',
        'Content-Encoding: aes128gcm',
        'TTL: 86400',
        'Urgency: high',
        'Authorization: vapid t=' . $vapidJwt . ', k=' . KMC_VAPID_PUBLIC
    ];

    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL            => $endpoint,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $body,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER         => true,
        CURLOPT_CONNECTTIMEOUT => 12,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2
    ]);

    // Request HTTP/2 if available in cURL
    if (defined('CURL_VERSION_HTTP2') && (curl_version()['features'] & CURL_VERSION_HTTP2)) {
        curl_setopt($ch, CURLOPT_HTTP_VERSION, CURL_HTTP_VERSION_2_0);
    }

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr  = curl_error($ch);
    curl_close($ch);

    $isSuccess = ($httpCode >= 200 && $httpCode < 300);

    return [
        'success'   => $isSuccess,
        'http_code' => $httpCode,
        'error'     => $isSuccess ? null : ($curlErr ?: ('HTTP ' . $httpCode))
    ];
}

/**
 * Dispatches a push notification to all registered Admin Apple & Web devices.
 */
function kmc_dispatch_admin_push(string $title, string $message, string $url = 'index.php?page=dashboard'): int {
    try {
        $pdo = db();
        $st = $pdo->query("
            SELECT id, device_id, device_type, push_endpoint, push_keys 
            FROM admin_alert_devices 
            WHERE is_active = 1 
              AND push_endpoint IS NOT NULL 
              AND push_endpoint != ''
        ");
        $devices = $st->fetchAll();
        if (empty($devices)) {
            return 0;
        }

        $payload = [
            'title'     => $title,
            'message'   => $message,
            'url'       => $url,
            'icon'      => 'assets/images/logo.png',
            'badge'     => 'assets/images/logo.png',
            'timestamp' => time()
        ];

        $delivered = 0;
        $stDeactivate = $pdo->prepare("UPDATE admin_alert_devices SET is_active = 0 WHERE id = ?");

        foreach ($devices as $d) {
            $keys = json_decode($d['push_keys'] ?? '', true);
            if (!is_array($keys)) continue;

            $sub = [
                'endpoint' => $d['push_endpoint'],
                'keys'     => $keys
            ];

            $res = kmc_send_web_push($sub, $payload);
            if ($res['success']) {
                $delivered++;
            } elseif (in_array((int)($res['http_code'] ?? 0), [404, 410], true)) {
                // Subscription has expired or user uninstalled PWA: deactivate
                try {
                    $stDeactivate->execute([(int)$d['id']]);
                } catch (Throwable $e) {}
            }
        }

        return $delivered;
    } catch (Throwable $e) {
        return 0;
    }
}

// -------------------------------------------------------------------------
// Cryptographic Helpers for RFC 8291 / 8292
// -------------------------------------------------------------------------

function kmc_b64url_encode(string $data): string {
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function kmc_b64url_decode(string $data): string {
    return base64_decode(strtr($data, '-_', '+/'));
}

function kmc_hkdf(string $salt, string $ikm, string $info, int $length): string {
    $prk = hash_hmac('sha256', $ikm, $salt, true);
    $okm = '';
    $prev = '';
    for ($i = 1; strlen($okm) < $length; $i++) {
        $prev = hash_hmac('sha256', $prev . $info . chr($i), $prk, true);
        $okm .= $prev;
    }
    return substr($okm, 0, $length);
}

function kmc_pubkey_to_pem(string $pubKeyRaw): string {
    $der = pack('H*', '3059301306072a8648ce3d020106082a8648ce3d030107034200') . $pubKeyRaw;
    return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
}

function kmc_generate_vapid_jwt(string $aud): ?string {
    $privKeyPem = "-----BEGIN EC PRIVATE KEY-----\n" .
        "MHcCAQEEIHM15TtW7NIgZL53La1DP6l63lbcfDcGASn8NRfP7l2doAoGCCqGSM49\n" .
        "AwEHoUQDQgAEbqFXFVF9ydfWQLdUQ9kqXaHoLR6g2R41ikN15pds6ir+DYVFjyhM\n" .
        "wf5I+Nr7KPlRzEROcxuqJwuQb/X7JQ8cdQ==\n" .
        "-----END EC PRIVATE KEY-----\n";

    $header = kmc_b64url_encode(json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
    $claims = kmc_b64url_encode(json_encode([
        'aud' => $aud,
        'exp' => time() + 86400,
        'sub' => KMC_VAPID_SUBJECT
    ]));

    $signingInput = $header . '.' . $claims;

    $privKey = openssl_pkey_get_private($privKeyPem);
    if (!$privKey) return null;

    $derSig = '';
    if (!openssl_sign($signingInput, $derSig, $privKey, OPENSSL_ALGO_SHA256)) {
        return null;
    }

    $rawSig = kmc_der_to_raw64($derSig);
    return $signingInput . '.' . kmc_b64url_encode($rawSig);
}

function kmc_der_to_raw64(string $der): string {
    $pos = 3;
    $rLen = ord($der[$pos]);
    $pos++;
    $r = substr($der, $pos, $rLen);
    $pos += $rLen + 1;
    $sLen = ord($der[$pos]);
    $pos++;
    $s = substr($der, $pos, $sLen);

    $r = ltrim($r, "\x00");
    $r = str_pad($r, 32, "\x00", STR_PAD_LEFT);
    $s = ltrim($s, "\x00");
    $s = str_pad($s, 32, "\x00", STR_PAD_LEFT);

    return $r . $s;
}
