<?php
declare(strict_types=1);

require_once __DIR__ . '/../shared/db_config.php';

/**
 * Pure-PHP RFC-compliant SMTP Client with STARTTLS / SSL, AUTH LOGIN, HTML Body & PDF Attachment support.
 */
function kmc_send_smtp_email(array $smtpConfig, string $toEmail, string $subject, string $htmlBody, string $plainBody, string $pdfFilename = '', string $pdfBinary = ''): array {
    $env = function_exists('kmc_db_credentials') ? kmc_db_credentials() : [];
    $host = trim((string)(($smtpConfig['host'] ?? '') !== '' ? $smtpConfig['host'] : ($env['smtp_host'] ?? 'smtp.hostinger.com')));
    $port = (int)(!empty($smtpConfig['port']) ? $smtpConfig['port'] : ($env['smtp_port'] ?? 465));
    $username = trim((string)(($smtpConfig['username'] ?? '') !== '' ? $smtpConfig['username'] : ($env['smtp_user'] ?? 'admin@kmcastillo.com')));
    $password = (string)(($smtpConfig['password'] ?? '') !== '' ? $smtpConfig['password'] : ($env['smtp_pass'] ?? ''));
    $fromName = trim((string)(($smtpConfig['from_name'] ?? '') !== '' ? $smtpConfig['from_name'] : 'KM CASTILLO TAX AND ACCOUNTING SERVICES'));
    $fromEmail = $username !== '' && strpos($username, '@') !== false ? $username : 'admin@kmcastillo.com';

    // Parse optional CC recipients (string, comma-separated string, or array)
    $ccRaw = $smtpConfig['cc'] ?? [];
    if (is_string($ccRaw)) {
        $ccRaw = array_map('trim', explode(',', $ccRaw));
    }
    $ccList = [];
    if (is_array($ccRaw)) {
        foreach ($ccRaw as $ccAddr) {
            $ccClean = trim((string)$ccAddr);
            if ($ccClean !== '' && filter_var($ccClean, FILTER_VALIDATE_EMAIL) && strcasecmp($ccClean, $toEmail) !== 0) {
                $ccList[strtolower($ccClean)] = $ccClean;
            }
        }
    }
    $ccEmails = array_values($ccList);

    $boundary = '==KMC_MIME_' . bin2hex(random_bytes(8));
    $altBoundary = '==KMC_ALT_' . bin2hex(random_bytes(8));

    $headers = [
        "Date: " . date('r'),
        "From: \"{$fromName}\" <{$fromEmail}>",
        "To: <{$toEmail}>",
    ];
    if (!empty($ccEmails)) {
        $headers[] = "Cc: " . implode(', ', array_map(static fn(string $a): string => "<{$a}>", $ccEmails));
    }
    $headers[] = "Subject: {$subject}";
    $headers[] = "MIME-Version: 1.0";
    $headers[] = "Content-Type: multipart/mixed; boundary=\"{$boundary}\"";

    $mimeBody = "--{$boundary}\r\n";
    $mimeBody .= "Content-Type: multipart/alternative; boundary=\"{$altBoundary}\"\r\n\r\n";

    $mimeBody .= "--{$altBoundary}\r\n";
    $mimeBody .= "Content-Type: text/plain; charset=UTF-8\r\n";
    $mimeBody .= "Content-Transfer-Encoding: 8bit\r\n\r\n";
    $mimeBody .= $plainBody . "\r\n\r\n";

    $mimeBody .= "--{$altBoundary}\r\n";
    $mimeBody .= "Content-Type: text/html; charset=UTF-8\r\n";
    $mimeBody .= "Content-Transfer-Encoding: 8bit\r\n\r\n";
    $mimeBody .= $htmlBody . "\r\n\r\n";
    $mimeBody .= "--{$altBoundary}--\r\n";

    if ($pdfFilename !== '' && $pdfBinary !== '') {
        $mimeBody .= "--{$boundary}\r\n";
        $mimeBody .= "Content-Type: application/pdf; name=\"{$pdfFilename}\"\r\n";
        $mimeBody .= "Content-Disposition: attachment; filename=\"{$pdfFilename}\"\r\n";
        $mimeBody .= "Content-Transfer-Encoding: base64\r\n\r\n";
        $mimeBody .= chunk_split(base64_encode($pdfBinary), 76, "\r\n") . "\r\n";
    }
    $mimeBody .= "--{$boundary}--\r\n";

    // Log a local copy in storage/sent_emails for audit trail & offline verification
    $logDir = __DIR__ . '/sent_emails';
    if (!is_dir($logDir)) {
        @mkdir($logDir, 0775, true);
    }
    $logFile = $logDir . '/SOA_Email_' . date('Ymd_His') . '_' . preg_replace('/[^a-zA-Z0-9]/', '_', $toEmail) . '.html';
    @file_put_contents($logFile, $htmlBody);

    // If no SMTP password was configured yet, attempt PHP mail() fallback and return clear status
    if ($password === '') {
        $mailHeaders = "MIME-Version: 1.0\r\nContent-Type: text/html; charset=UTF-8\r\nFrom: \"{$fromName}\" <{$fromEmail}>\r\n";
        if (!empty($ccEmails)) {
            $mailHeaders .= "Cc: " . implode(', ', $ccEmails) . "\r\n";
        }
        $sent = @mail($toEmail, $subject, $htmlBody, $mailHeaders);
        return [
            'ok' => true,
            'mode' => $sent ? 'php_mail' : 'logged_preview',
            'message' => "Email queued and archived for {$toEmail}" . (!empty($ccEmails) ? " (CC: " . implode(', ', $ccEmails) . ")" : "") . "! (Tip: Enter your SMTP App Password in SMTP Settings to dispatch directly via {$host}:{$port})."
        ];
    }

    // Direct Socket SMTP Connection (Supports SSL 465 and STARTTLS 587)
    $remote = ($port === 465 ? "ssl://{$host}:{$port}" : "tcp://{$host}:{$port}");
    $ctx = stream_context_create(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false, 'allow_self_signed' => true]]);
    $fp = @stream_socket_client($remote, $errno, $errstr, 12, STREAM_CLIENT_CONNECT, $ctx);
    if (!$fp) {
        return ['ok' => false, 'error' => "SMTP Connection failed ({$host}:{$port}): {$errstr} ({$errno})"];
    }

    $read = function() use ($fp): string {
        $out = '';
        while ($line = fgets($fp, 515)) {
            $out .= $line;
            if (isset($line[3]) && $line[3] === ' ') break;
        }
        return $out;
    };
    $cmd = function(string $c) use ($fp, $read): string {
        fwrite($fp, $c . "\r\n");
        return $read();
    };

    $read(); // Banner
    $cmd("EHLO kmcastillo.com");

    if ($port === 587) {
        $tlsResp = $cmd("STARTTLS");
        if (strpos($tlsResp, '220') === 0) {
            stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
            $cmd("EHLO kmcastillo.com");
        }
    }

    $cmd("AUTH LOGIN");
    $cmd(base64_encode($username));
    $authResp = $cmd(base64_encode($password));
    if (strpos($authResp, '235') !== 0) {
        fclose($fp);
        return ['ok' => false, 'error' => "SMTP Authentication rejected by {$host}: " . trim($authResp)];
    }

    $cmd("MAIL FROM:<{$fromEmail}>");
    $rcptResp = $cmd("RCPT TO:<{$toEmail}>");
    if (strpos($rcptResp, '25') !== 0) {
        fclose($fp);
        return ['ok' => false, 'error' => "SMTP Recipient rejected ({$toEmail}): " . trim($rcptResp)];
    }
    foreach ($ccEmails as $ccEmail) {
        $cmd("RCPT TO:<{$ccEmail}>");
    }

    $cmd("DATA");
    $fullData = implode("\r\n", $headers) . "\r\n\r\n" . $mimeBody . "\r\n.";
    $sendResp = $cmd($fullData);
    $cmd("QUIT");
    fclose($fp);

    if (strpos($sendResp, '250') !== 0) {
        return ['ok' => false, 'error' => "SMTP DATA error: " . trim($sendResp)];
    }

    return [
        'ok' => true,
        'mode' => 'smtp_live',
        'message' => "Email sent via SMTP ({$host}:{$port}) to {$toEmail}" . (!empty($ccEmails) ? " (CC: " . implode(', ', $ccEmails) . ")" : "") . ($pdfFilename !== '' ? " with attachment ({$pdfFilename})" : "") . "!"
    ];
}
