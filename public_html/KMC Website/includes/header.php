<?php
require_once __DIR__ . '/config.php';
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <script>document.documentElement.classList.add('js');</script>
  <title><?php echo SITE_NAME; ?> — Professional Tax, Accounting & Business Registration in the Philippines</title>
  <meta name="description" content="Expert bookkeeping, BIR tax compliance, payroll processing, DTI/SEC registration, business permits, and corporate accounting services based in Malabon City, Metro Manila.">
  <meta name="keywords" content="KM Castillo, accounting services Philippines, tax compliance Malabon, BIR filing, DTI registration, SEC registration, business permit, Philippine bookkeeping">
  
  <!-- Open Graph / Social Preview -->
  <meta property="og:type" content="website">
  <meta property="og:title" content="<?php echo SITE_NAME; ?>">
  <meta property="og:description" content="<?php echo SITE_TAGLINE; ?>">
  <meta property="og:url" content="<?php echo SITE_URL; ?>">
  <meta property="og:image" content="<?php echo rtrim(SITE_URL, '/'); ?>/assets/images/KenBanner_white-2-1024x420.webp">
  <meta name="twitter:card" content="summary_large_image">
  <meta name="twitter:title" content="<?php echo SITE_NAME; ?>">
  <meta name="twitter:description" content="<?php echo SITE_TAGLINE; ?>">
  <meta name="twitter:image" content="<?php echo rtrim(SITE_URL, '/'); ?>/assets/images/KenBanner_white-2-1024x420.webp">

  <!-- Favicon -->
  <link rel="icon" type="image/png" href="assets/images/cropped-km-castillo-logo.png">

  <!-- Google Fonts Preconnect & Styles -->
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Outfit:wght@400;500;600;700;800&family=Plus+Jakarta+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">

  <!-- CSS Stylesheets -->
  <link rel="stylesheet" href="assets/css/style.css?v=<?php echo @filemtime(__DIR__ . '/../assets/css/style.css') ?: time(); ?>">
  <link rel="stylesheet" href="assets/css/animations.css?v=<?php echo @filemtime(__DIR__ . '/../assets/css/animations.css') ?: time(); ?>">
</head>
<body>

  <!-- Preloader Screen -->
  <div id="page-preloader">
    <div class="loader-brand">
      <img src="assets/images/KenLogo_white.png" alt="<?php echo SITE_NAME; ?> Logo">
      <div class="loader-spinner"></div>
      <div class="loader-text">Loading Experience...</div>
    </div>
  </div>

  <!-- Top Notification & Contact Bar -->
  <div class="top-bar">
    <div class="container">
      <div class="top-bar-left">
        <div class="status-badge">
          <span class="status-dot"></span>
          <span>Available for Consultations</span>
        </div>
        <div class="top-bar-item">
          <svg viewBox="0 0 24 24"><path d="M12 2C8.13 2 5 5.13 5 9c0 5.25 7 13 7 13s7-7.75 7-13c0-3.87-3.13-7-7-7zm0 9.5c-1.38 0-2.5-1.12-2.5-2.5s1.12-2.5 2.5-2.5 2.5 1.12 2.5 2.5-1.12 2.5-2.5 2.5z"/></svg>
          <span>Malabon City, Metro Manila</span>
        </div>
        <div class="top-bar-item">
          <svg viewBox="0 0 24 24"><path d="M11.99 2C6.47 2 2 6.48 2 12s4.47 10 9.99 10C17.52 22 22 17.52 22 12S17.52 2 11.99 2zM12 20c-4.42 0-8-3.58-8-8s3.58-8 8-8 8 3.58 8 8-3.58 8-8 8zm.5-13H11v6l5.25 3.15.75-1.23-4.5-2.67z"/></svg>
          <span><?php echo CONTACT_OFFICE_HOURS; ?></span>
        </div>
      </div>
      <div class="top-bar-right">
        <div class="top-bar-item">
          <svg viewBox="0 0 24 24"><path d="M6.62 10.79c1.44 2.83 3.76 5.14 6.59 6.59l2.2-2.2c.27-.27.67-.36 1.02-.24 1.12.37 2.33.57 3.57.57.55 0 1 .45 1 1V20c0 .55-.45 1-1 1-9.39 0-17-7.61-17-17 0-.55.45-1 1-1h3.5c.55 0 1 .45 1 1 0 1.25.2 2.45.57 3.57.11.35.03.74-.25 1.02l-2.2 2.2z"/></svg>
          <a href="tel:<?php echo CONTACT_PHONE_TEL; ?>"><strong><?php echo CONTACT_PHONE; ?></strong></a>
        </div>
        <div class="top-bar-item">
          <a href="<?php echo FACEBOOK_URL; ?>" target="_blank" rel="noopener noreferrer" style="color: #60A5FA; display: flex; align-items: center; gap: 0.35rem;">
            <svg style="fill: #1877F2; width: 14px; height: 14px;" viewBox="0 0 24 24"><path d="M24 12.073c0-6.627-5.373-12-12-12s-12 5.373-12 12c0 5.99 4.388 10.954 10.125 11.854v-8.385H7.078v-3.47h3.047V9.43c0-3.007 1.792-4.669 4.533-4.669 1.312 0 2.686.235 2.686.235v2.953H15.83c-1.491 0-1.956.925-1.956 1.874v2.25h3.328l-.532 3.47h-2.796v8.385C19.612 23.027 24 18.062 24 12.073z"/></svg>
            <span>Facebook Page</span>
          </a>
        </div>
      </div>
    </div>
  </div>

  <!-- Main Navigation Header -->
  <header class="site-header">
    <div class="container">
      <nav class="navbar">
        <a href="#home" class="brand-logo" aria-label="<?php echo SITE_NAME; ?>">
          <img src="assets/images/KenLogo_white.png" alt="KM Castillo Tax & Accounting Services">
        </a>

        <div class="nav-links">
          <a href="#home" class="nav-link active">Home</a>
          <a href="#about" class="nav-link">About</a>
          <a href="#services" class="nav-link">Services</a>
          <a href="#why-us" class="nav-link">Why Us</a>
          <a href="#process" class="nav-link">Process</a>
          <a href="#faq" class="nav-link">FAQs</a>
          <a href="#contact" class="nav-link">Contact</a>
        </div>

        <div class="nav-cta">
          <button class="btn btn-primary btn-shimmer trigger-quote-modal" style="padding: 0.62rem 1.25rem; font-size: 0.88rem;">
            <span>Request a Quote</span>
            <svg style="width: 15px; height: 15px; fill: currentColor;" viewBox="0 0 24 24"><path d="M5 13h11.86l-5.43 5.43 1.42 1.42L21.14 12l-8.29-8.29-1.42 1.42L16.86 11H5v2z"/></svg>
          </button>
          <button type="button" class="btn trigger-login-modal" style="padding: 0.58rem 1rem; font-size: 0.85rem; background: rgba(255, 255, 255, 0.08); border: 1.5px solid rgba(212, 175, 55, 0.5); color: #FFFFFF; display: inline-flex; align-items: center; gap: 0.45rem; border-radius: var(--radius-full); cursor: pointer; font-weight: 600; transition: all 0.2s ease;" onmouseover="this.style.background='rgba(212, 175, 55, 0.2)'; this.style.borderColor='#D4AF37';" onmouseout="this.style.background='rgba(255, 255, 255, 0.08)'; this.style.borderColor='rgba(212, 175, 55, 0.5)';">
            <svg style="width: 15px; height: 15px; fill: #D4AF37;" viewBox="0 0 24 24"><path d="M11 7L9.6 8.4l2.6 2.6H2v2h10.2l-2.6 2.6L11 17l5-5-5-5zm9 12h-8v2h8c1.1 0 2-.9 2-2V5c0-1.1-.9-2-2-2h-8v2h8v14z"/></svg>
            <span>Login</span>
          </button>
        </div>

        <!-- Mobile Toggle Button -->
        <button class="mobile-menu-btn" id="mobileMenuBtn" aria-label="Toggle navigation menu">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="3" y1="12" x2="21" y2="12"></line><line x1="3" y1="6" x2="21" y2="6"></line><line x1="3" y1="18" x2="21" y2="18"></line></svg>
        </button>
      </nav>
    </div>
  </header>

  <!-- Mobile Drawer Backdrop -->
  <div class="drawer-backdrop" id="drawerBackdrop"></div>

  <!-- Mobile Drawer Menu -->
  <div class="mobile-drawer" id="mobileDrawer">
    <div class="mobile-drawer-header">
      <img src="assets/images/KenLogo_white.png" alt="KM Castillo" style="height: 38px;">
      <button id="mobileDrawerClose" style="background: none; border: none; color: #fff; cursor: pointer;">
        <svg style="width: 24px; height: 24px; fill: currentColor;" viewBox="0 0 24 24"><path d="M19 6.41L17.59 5 12 10.59 6.41 5 5 6.41 10.59 12 5 17.59 6.41 19 12 13.41 17.59 19 19 17.59 13.41 12z"/></svg>
      </button>
    </div>
    <div class="mobile-nav-links">
      <a href="#home" class="mobile-nav-link">Home</a>
      <a href="#about" class="mobile-nav-link">About KM Castillo</a>
      <a href="#services" class="mobile-nav-link">Accounting & Tax Services</a>
      <a href="#why-us" class="mobile-nav-link">Why Choose Us</a>
      <a href="#process" class="mobile-nav-link">Process</a>
      <a href="#faq" class="mobile-nav-link">FAQs</a>
      <a href="#contact" class="mobile-nav-link">Contact</a>
    </div>
    <div class="mobile-drawer-cta">
      <a href="tel:<?php echo CONTACT_PHONE_TEL; ?>" class="btn btn-secondary" style="width: 100%;">
        Call: <?php echo CONTACT_PHONE; ?>
      </a>
      <a href="<?php echo FACEBOOK_URL; ?>" target="_blank" rel="noopener noreferrer" class="btn btn-facebook" style="width: 100%;">
        Message on Facebook
      </a>
      <button class="btn btn-primary trigger-quote-modal" style="width: 100%;">
        Request a Quote
      </button>
      <button type="button" class="btn btn-secondary trigger-login-modal" style="width: 100%; display: flex; align-items: center; justify-content: center; gap: 0.5rem;">
        <svg style="width: 16px; height: 16px; fill: #D4AF37;" viewBox="0 0 24 24"><path d="M11 7L9.6 8.4l2.6 2.6H2v2h10.2l-2.6 2.6L11 17l5-5-5-5zm9 12h-8v2h8c1.1 0 2-.9 2-2V5c0-1.1-.9-2-2-2h-8v2h8v14z"/></svg>
        <span>Login</span>
      </button>
    </div>
  </div>
