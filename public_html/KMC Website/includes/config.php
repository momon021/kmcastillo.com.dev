<?php
/**
 * Configuration & Business Details
 * KM Castillo Tax & Accounting Services
 */

// Production security: disable raw PHP error output to visitors
ini_set('display_errors', '0');
ini_set('log_errors', '1');

// Security headers against Clickjacking, MIME sniffing, and XSS
if (!headers_sent()) {
    header('X-Frame-Options: SAMEORIGIN');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('X-XSS-Protection: 1; mode=block');
    header("Content-Security-Policy: frame-ancestors 'self'; object-src 'none'; base-uri 'self';");
}

define('SITE_NAME', 'KM Castillo Tax & Accounting Services');
define('SITE_TAGLINE', 'Focus on Growing Your Business — We’ll Handle Your Taxes & Accounting.');
define('SITE_URL', 'https://kmcastillo.com');

// Contact & Location Details
define('CONTACT_PHONE', '+63 995 529 3429');
define('CONTACT_PHONE_TEL', '+639955293429');
define('CONTACT_EMAIL', 'admin@kmcastillo.com');
define('CONTACT_ADDRESS', '262 Gen. Luna Street, Brgy. Concepcion, Malabon City, 1470 Metro Manila, Philippines');
define('CONTACT_OFFICE_HOURS', 'Mon - Sat: 8:00 AM - 6:00 PM');

// Social Media Links
define('FACEBOOK_URL', 'https://www.facebook.com/profile.php?id=100085923773231');
define('MESSENGER_URL', 'https://m.me/100085923773231');

// Email Notification Settings for Contact Form
define('MAIL_TO', 'admin@kmcastillo.com');
define('MAIL_FROM_NAME', 'KM Castillo Website Inquiry');
?>