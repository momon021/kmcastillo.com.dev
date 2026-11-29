<?php
/**
 * Contact & Quote Request Form Handler
 * KM Castillo Tax & Accounting Services
 */

require_once __DIR__ . '/includes/config.php';

header('Content-Type: application/json; charset=UTF-8');

// Only allow POST
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method Not Allowed']);
    exit;
}

// Honeypot spam check
if (!empty($_POST['website_url'])) {
    // Hidden bot trap filled, pretend success
    echo json_encode(['success' => true, 'message' => 'Thank you for reaching out! We will contact you shortly.']);
    exit;
}

// Extract and sanitize inputs (strip CRLF to prevent Email Header Injection)
function clean_text_input(string $val, int $maxLen = 500): string {
    $val = trim(strip_tags($val));
    $val = str_replace(["\r", "\n", "%0a", "%0d", "\0"], ' ', $val);
    return mb_substr($val, 0, $maxLen, 'UTF-8');
}

$name    = isset($_POST['name']) ? clean_text_input($_POST['name'], 120) : '';
$email   = isset($_POST['email']) ? filter_var(clean_text_input($_POST['email'], 150), FILTER_SANITIZE_EMAIL) : '';
$phone   = isset($_POST['phone']) ? clean_text_input($_POST['phone'], 50) : '';
$service = isset($_POST['service']) ? clean_text_input($_POST['service'], 150) : 'General Inquiry';
$company = isset($_POST['company']) ? clean_text_input($_POST['company'], 150) : '';
$message = isset($_POST['message']) ? mb_substr(trim(strip_tags($_POST['message'])), 0, 3000, 'UTF-8') : '';

// Validation
$errors = [];
if (empty($name)) {
    $errors[] = 'Please enter your full name.';
}
if (empty($phone) && (empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL))) {
    $errors[] = 'Please provide a valid email address or phone number.';
}
if (empty($message)) {
    $errors[] = 'Please provide details about your inquiry.';
}

if (!empty($errors)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'errors' => $errors, 'message' => implode(' ', $errors)]);
    exit;
}

// Rate-limiting check (max 5 submissions per 10 minutes per IP)
$clientIp = $_SERVER['REMOTE_ADDR'] ?? 'Unknown';
$logFile = __DIR__ . '/includes/inquiries_log.json';
$currentLogs = [];
if (file_exists($logFile)) {
    $currentContent = @file_get_contents($logFile);
    $currentLogs = json_decode($currentContent, true) ?: [];
}

$tenMinsAgo = time() - 600;
$recentFromIp = 0;
foreach ($currentLogs as $entry) {
    if (($entry['ip'] ?? '') === $clientIp && isset($entry['timestamp']) && strtotime($entry['timestamp']) >= $tenMinsAgo) {
        $recentFromIp++;
    }
}
if ($recentFromIp >= 5) {
    http_response_code(429);
    echo json_encode(['success' => false, 'message' => 'Too many requests. Please wait a few minutes or call us directly.']);
    exit;
}

// Prepare email message
$subject = "New Inquiry: $service - $name";
$body = "You have received a new consultation inquiry from your website (kmcastillo.com):\n\n";
$body .= "Name: " . $name . "\n";
$body .= "Email: " . ($email ?: 'Not provided') . "\n";
$body .= "Phone: " . ($phone ?: 'Not provided') . "\n";
$body .= "Company / Business: " . ($company ?: 'N/A') . "\n";
$body .= "Service Needed: " . $service . "\n";
$body .= "Date & Time: " . date('F j, Y, g:i a') . "\n\n";
$body .= "Message / Details:\n" . $message . "\n\n";
$body .= "---\nKM Castillo Tax & Accounting Services (kmcastillo.com)";

$headers  = "From: no-reply@kmcastillo.com\r\n";
if (!empty($email) && filter_var($email, FILTER_VALIDATE_EMAIL)) {
    $safeReplyEmail = str_replace(["\r", "\n"], '', $email);
    $headers .= "Reply-To: $safeReplyEmail\r\n";
}
$headers .= "X-Mailer: PHP/" . phpversion();

// Send email (suppress warning on local testing servers without sendmail)
$mailSent = @mail(MAIL_TO, $subject, $body, $headers);

// Also log submission to protected includes/inquiries_log.json for reliable backup
$logEntry = [
    'timestamp' => date('c'),
    'name'      => $name,
    'email'     => $email,
    'phone'     => $phone,
    'company'   => $company,
    'service'   => $service,
    'message'   => $message,
    'ip'        => $clientIp
];

$currentLogs[] = $logEntry;
@file_put_contents($logFile, json_encode($currentLogs, JSON_PRETTY_PRINT), LOCK_EX);

echo json_encode([
    'success' => true,
    'message' => 'Thank you, ' . htmlspecialchars($name) . '! Your message has been received. KM Castillo will get back to you within 24 hours.'
]);
?>
