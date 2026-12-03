<?php
require_once __DIR__ . '/config.php';
?>
  <!-- Footer -->
  <footer class="site-footer">
    <div class="container">
      <div class="footer-grid">
        <!-- Brand Info -->
        <div class="footer-brand">
          <img src="assets/images/KenLogo_white.png" alt="<?php echo SITE_NAME; ?>">
          <p class="footer-desc">
            <?php echo SITE_TAGLINE; ?> Professional accounting, tax compliance, and business registration services tailored for MSMEs, corporations, and professionals across the Philippines.
          </p>
          <div style="display: flex; gap: 0.75rem;">
            <a href="<?php echo FACEBOOK_URL; ?>" target="_blank" rel="noopener noreferrer" class="btn btn-facebook" style="padding: 0.5rem 1rem; font-size: 0.85rem;" aria-label="Visit Facebook Page">
              <svg style="width: 15px; height: 15px; fill: currentColor;" viewBox="0 0 24 24"><path d="M24 12.073c0-6.627-5.373-12-12-12s-12 5.373-12 12c0 5.99 4.388 10.954 10.125 11.854v-8.385H7.078v-3.47h3.047V9.43c0-3.007 1.792-4.669 4.533-4.669 1.312 0 2.686.235 2.686.235v2.953H15.83c-1.491 0-1.956.925-1.956 1.874v2.25h3.328l-.532 3.47h-2.796v8.385C19.612 23.027 24 18.062 24 12.073z"/></svg>
              <span>Follow on Facebook</span>
            </a>
          </div>
        </div>

        <!-- Quick Links -->
        <div>
          <h4 class="footer-heading">Quick Links</h4>
          <ul class="footer-links">
            <li><a href="#home">Home</a></li>
            <li><a href="#about">About KM Castillo</a></li>
            <li><a href="#services">Services & Packages</a></li>
            <li><a href="#why-us">Why Work With Us</a></li>
            <li><a href="#process">How It Works</a></li>
            <li><a href="#testimonials">Client Testimonials</a></li>
            <li><a href="#faq">Frequently Asked Questions</a></li>
            <li style="margin-top: 6px; padding-top: 6px; border-top: 1px dashed rgba(255,255,255,0.15);">
              <a href="Inventory System/Tire_Inventory/login.php" style="color: #D4AF37; font-weight: 600;">🛞 Tire Inventory Portal</a>
            </li>
            <li>
              <a href="Inventory System/MainSource_Inventory/login.php" style="color: #38BDF8; font-weight: 600;">🏭 MainSource Inventory &amp; Audit</a>
            </li>
          </ul>
        </div>

        <!-- Key Services -->
        <div>
          <h4 class="footer-heading">Services</h4>
          <ul class="footer-links">
            <li><a href="#services">Tax Compliance (BIR)</a></li>
            <li><a href="#services">Bookkeeping & Payroll</a></li>
            <li><a href="#services">DTI & SEC Registration</a></li>
            <li><a href="#services">Mayor's & Business Permits</a></li>
            <li><a href="#services">SSS, PhilHealth, Pag-IBIG</a></li>
            <li><a href="#services">Authority to Print (ATP)</a></li>
            <li><a href="#services">Audit & Advisory Support</a></li>
          </ul>
        </div>

        <!-- Office & Contact Details -->
        <div>
          <h4 class="footer-heading">Office & Contact</h4>
          <ul class="footer-links">
            <li style="display: flex; gap: 0.5rem; color: #CBD5E1;">
              <svg style="width: 18px; height: 18px; fill: #D4AF37; flex-shrink: 0; margin-top: 2px;" viewBox="0 0 24 24"><path d="M12 2C8.13 2 5 5.13 5 9c0 5.25 7 13 7 13s7-7.75 7-13c0-3.87-3.13-7-7-7zm0 9.5c-1.38 0-2.5-1.12-2.5-2.5s1.12-2.5 2.5-2.5 2.5 1.12 2.5 2.5-1.12 2.5-2.5 2.5z"/></svg>
              <span><?php echo CONTACT_ADDRESS; ?></span>
            </li>
            <li style="display: flex; gap: 0.5rem; margin-top: 0.75rem;">
              <svg style="width: 18px; height: 18px; fill: #D4AF37; flex-shrink: 0;" viewBox="0 0 24 24"><path d="M6.62 10.79c1.44 2.83 3.76 5.14 6.59 6.59l2.2-2.2c.27-.27.67-.36 1.02-.24 1.12.37 2.33.57 3.57.57.55 0 1 .45 1 1V20c0 .55-.45 1-1 1-9.39 0-17-7.61-17-17 0-.55.45-1 1-1h3.5c.55 0 1 .45 1 1 0 1.25.2 2.45.57 3.57.11.35.03.74-.25 1.02l-2.2 2.2z"/></svg>
              <a href="tel:<?php echo CONTACT_PHONE_TEL; ?>"><strong><?php echo CONTACT_PHONE; ?></strong></a>
            </li>
            <li style="display: flex; gap: 0.5rem; margin-top: 0.75rem;">
              <svg style="width: 18px; height: 18px; fill: #D4AF37; flex-shrink: 0;" viewBox="0 0 24 24"><path d="M20 4H4c-1.1 0-1.99.9-1.99 2L2 18c0 1.1.9 2 2 2h16c1.1 0 2-.9 2-2V6c0-1.1-.9-2-2-2zm0 4l-8 5-8-5V6l8 5 8-5v2z"/></svg>
              <a href="mailto:<?php echo CONTACT_EMAIL; ?>"><?php echo CONTACT_EMAIL; ?></a>
            </li>
            <li style="margin-top: 1rem; color: #94A3B8; font-size: 0.85rem;">
              Business Hours: <?php echo CONTACT_OFFICE_HOURS; ?>
            </li>
          </ul>
        </div>
      </div>

      <div class="footer-bottom">
        <p>&copy; <?php echo date('Y'); ?> <?php echo SITE_NAME; ?>. All Rights Reserved.</p>
        <p style="color: #64748B;">
          Malabon City, Metro Manila
        </p>
      </div>
    </div>
  </footer>

  <!-- Floating Action Buttons -->
  <div class="floating-actions">
    <!-- Facebook Messenger Button -->
    <a href="<?php echo FACEBOOK_URL; ?>" target="_blank" rel="noopener noreferrer" class="float-btn float-messenger" aria-label="Chat on Facebook Messenger" title="Chat on Facebook">
      <svg viewBox="0 0 24 24"><path d="M12 2C6.477 2 2 6.145 2 11.258c0 2.908 1.455 5.503 3.733 7.158V22l3.418-1.875c.91.252 1.87.388 2.849.388 5.523 0 10-4.145 10-9.255C22 6.145 17.523 2 12 2zm1.047 12.443l-2.617-2.793-5.111 2.793 5.623-5.968 2.682 2.793 5.045-2.793-5.622 5.968z"/></svg>
    </a>
    
    <!-- Phone Call Button -->
    <a href="tel:<?php echo CONTACT_PHONE_TEL; ?>" class="float-btn float-call" aria-label="Call Mobile" title="Call <?php echo CONTACT_PHONE; ?>">
      <svg viewBox="0 0 24 24"><path d="M6.62 10.79c1.44 2.83 3.76 5.14 6.59 6.59l2.2-2.2c.27-.27.67-.36 1.02-.24 1.12.37 2.33.57 3.57.57.55 0 1 .45 1 1V20c0 .55-.45 1-1 1-9.39 0-17-7.61-17-17 0-.55.45-1 1-1h3.5c.55 0 1 .45 1 1 0 1.25.2 2.45.57 3.57.11.35.03.74-.25 1.02l-2.2 2.2z"/></svg>
    </a>

    <!-- Back to top -->
    <button id="backToTop" class="float-btn back-to-top" aria-label="Back to Top">
      <svg viewBox="0 0 24 24" style="fill: #CBD5E1;"><path d="M7.41 15.41L12 10.83l4.59 4.58L18 14l-6-6-6 6z"/></svg>
    </button>
  </div>

  <?php include __DIR__ . '/quote-modal.php'; ?>

  <!-- Inventory System Login Modal -->
  <div class="modal-overlay" id="inventoryLoginModal" role="dialog" aria-modal="true" aria-labelledby="inventoryLoginTitle">
    <style>
      #inventoryLoginTitle, #inventoryLoginModal h3 { display: none !important; }
      .inv-bio-mobile-only { display: none !important; }
      @media (max-width: 1024px), (hover: none) and (pointer: coarse) {
        .inv-bio-mobile-only { display: flex !important; }
      }
      body.is-kmc-apk .inv-bio-mobile-only { display: flex !important; }
    </style>
    <div class="modal-card" style="max-width: 400px;">
      <button class="modal-close-btn close-login-modal" aria-label="Close login modal">
        <svg style="width: 20px; height: 20px; fill: currentColor;" viewBox="0 0 24 24"><path d="M19 6.41L17.59 5 12 10.59 6.41 5 5 6.41 10.59 12 5 17.59 6.41 19 12 13.41 17.59 19 19 17.59 13.41 12z"/></svg>
      </button>

      <div style="padding: 2.25rem 2rem; text-align: center;">
        <div style="background: #0B132B; padding: 12px 20px; border-radius: 12px; margin-bottom: 22px; display: inline-block;">
          <img src="assets/images/KenLogo_white.png" alt="KM Castillo" style="max-height: 46px; width: auto; display: block;">
        </div>

        <?php $modalRememberedUser = isset($_COOKIE['kmc_remember_username']) ? htmlspecialchars($_COOKIE['kmc_remember_username'], ENT_QUOTES, 'UTF-8') : ''; ?>
        <form action="login_dispatch.php" method="POST" id="inventoryLoginForm" style="text-align: left;">
          <input type="hidden" name="biometric_login" id="inv_biometric_login_flag" value="0">
          <input type="hidden" name="device_id" id="inv_bio_device_id" value="">
          <input type="hidden" name="biometric_token" id="inv_bio_token_input" value="">
          <input type="hidden" name="cred_id" id="inv_bio_cred_id" value="">

          <div class="form-group" style="margin-bottom: 1rem;">
            <label class="form-label" for="inv_username">Email or Username</label>
            <input type="text" id="inv_username" name="username" class="form-input" placeholder="Enter your email or username" value="<?php echo $modalRememberedUser; ?>" required autocomplete="username">
          </div>

          <div class="form-group" style="margin-bottom: 0.85rem;">
            <label class="form-label" for="inv_password">Password</label>
            <input type="password" id="inv_password" name="password" class="form-input" placeholder="Enter your password" required autocomplete="current-password">
          </div>

          <div style="display: flex; flex-direction: column; gap: 8px; margin-bottom: 1.15rem;">
            <label for="inv_remember_username" style="display: inline-flex; align-items: center; gap: 8px; font-size: 0.875rem; font-weight: 500; color: #334155; cursor: pointer; margin: 0; user-select: none;">
              <input type="checkbox" id="inv_remember_username" name="remember_username" value="1" <?php echo $modalRememberedUser !== '' ? 'checked' : ''; ?> style="width: 16px; height: 16px; margin: 0; accent-color: #0B132B; cursor: pointer;">
              <span>Remember Username</span>
            </label>

            <div id="inv_enable_biometric_wrapper" style="display: flex; flex-direction: column; gap: 4px;">
              <label for="inv_enable_biometric" style="display: inline-flex; align-items: center; gap: 8px; font-size: 0.875rem; font-weight: 500; color: #0B132B; cursor: pointer; margin: 0; user-select: none;">
                <input type="checkbox" id="inv_enable_biometric" name="enable_biometric" value="1" style="width: 16px; height: 16px; margin: 0; accent-color: #0B132B; cursor: pointer;">
                <span>Enable Biometric Login (1-Time Setup)</span>
              </label>
              <small style="font-size: 0.75rem; color: #64748B; margin-left: 24px; line-height: 1.35;">
                Confirm once with your password. Future logins require only 1 touch of your Fingerprint or Face.
              </small>
            </div>
          </div>

          <div class="form-alert" id="invLoginAlert" style="display: none; margin-bottom: 1rem;"></div>

          <button type="submit" class="btn btn-primary" style="width: 100%; padding: 0.9rem; font-size: 0.95rem; justify-content: center;">
            <span>Sign In</span>
          </button>

          <button type="button" id="invBiometricSignInBtn" class="inv-bio-mobile-only" style="width: 100%; margin-top: 0.65rem; padding: 0.8rem 1rem; border-radius: 10px; border: 1.5px solid #0B132B; background: #F8FAFC; color: #0B132B; font-size: 0.9rem; font-weight: 700; align-items: center; justify-content: center; gap: 8px; cursor: pointer;">
            <svg style="width: 19px; height: 19px; fill: #C5A059; flex-shrink: 0;" viewBox="0 0 24 24">
              <path d="M17.81 4.47c-.08 0-.16-.02-.23-.06C15.66 3.42 14 3 12.01 3c-1.98 0-3.86.47-5.57 1.41-.24.13-.54.04-.68-.2-.13-.24-.04-.55.2-.68C7.82 2.52 9.86 2 12.01 2c2.13 0 3.99.47 6.03 1.52.25.13.34.43.21.67-.09.18-.26.28-.44.28zM3.5 9.72c-.1 0-.2-.03-.29-.09-.23-.16-.28-.47-.12-.7.99-1.4 2.25-2.5 3.75-3.27C9.98 4.04 14 4.03 17.15 5.65c1.5.77 2.76 1.86 3.75 3.25.16.22.11.54-.12.7-.23.16-.54.11-.7-.12-.9-1.26-2.04-2.25-3.39-2.94-2.87-1.47-6.54-1.47-9.4.01-1.36.7-2.5 1.7-3.4 2.96-.08.14-.23.21-.39.21zm6.25 12.07c-.13 0-.26-.05-.35-.15-.87-.87-1.34-1.43-2.01-2.64-.69-1.23-1.05-2.73-1.05-4.34 0-2.97 2.54-5.39 5.66-5.39s5.66 2.42 5.66 5.39c0 .28-.22.5-.5.5s-.5-.22-.5-.5c0-2.42-2.09-4.39-4.66-4.39-2.57 0-4.66 1.97-4.66 4.39 0 1.44.32 2.77.93 3.85.64 1.15 1.08 1.64 1.85 2.42.19.2.19.51 0 .71-.11.1-.24.15-.37.15zm7.17-1.85c-1.19 0-2.24-.3-3.1-.89-1.49-1.01-2.38-2.65-2.38-4.39 0-.28.22-.5.5-.5s.5.22.5.5c0 1.41.72 2.74 1.94 3.56.71.48 1.54.71 2.54.71.26 0 .64-.03 1.04-.1.27-.05.53.13.58.41.05.27-.13.53-.41.58-.57.11-1.07.12-1.21.12zM14.91 22c-.04 0-.09-.01-.13-.02-1.59-.44-2.63-1.03-3.72-2.1-1.4-1.39-2.17-3.24-2.17-5.22 0-1.62 1.38-2.94 3.08-2.94 1.7 0 3.08 1.32 3.08 2.94 0 1.07.93 1.94 2.08 1.94s2.08-.87 2.08-1.94c0-3.77-3.25-6.83-7.25-6.83-2.84 0-5.44 1.58-6.61 4.03-.39.81-.59 1.76-.59 2.8 0 .78.07 2.01.67 3.61.1.26-.03.55-.29.64-.26.1-.55-.04-.64-.29-.49-1.31-.73-2.61-.73-3.96 0-1.2.23-2.29.68-3.24 1.33-2.79 4.28-4.6 7.51-4.6 4.55 0 8.25 3.51 8.25 7.83 0 1.62-1.38 2.94-3.08 2.94s-3.08-1.32-3.08-2.94c0-1.07-.93-1.94-2.08-1.94s-2.08.87-2.08 1.94c0 1.71.66 3.31 1.87 4.51.95.94 1.86 1.46 3.27 1.85.27.07.42.35.35.61-.05.23-.26.38-.48.38z"/>
            </svg>
            <span id="invBiometricSignInBtnText">Sign In with Biometrics (Fingerprint / Face)</span>
          </button>
        </form>
      </div>
    </div>
  </div>

  <!-- Lightweight Cookie & Privacy Notice Banner -->
  <div id="kmcCookieBanner" role="region" aria-label="Cookie Notice" style="display:none;position:fixed;left:16px;right:16px;bottom:16px;max-width:720px;margin:0 auto;background:#0B132B;color:#e2e8f0;border:1px solid rgba(255,255,255,.15);border-radius:12px;padding:13px 16px;box-shadow:0 16px 40px rgba(0,0,0,.35);z-index:9998;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;font-size:12.5px;">
    <div style="flex:1;min-width:220px;line-height:1.45;">
      We use essential cookies to keep this site secure and improve your experience. View our <a href="/privacy-policy" style="color:#93c5fd;font-weight:700;text-decoration:underline;">Privacy Policy</a> and <a href="/terms" style="color:#93c5fd;font-weight:700;text-decoration:underline;">Terms of Service</a>.
    </div>
    <button type="button" onclick="try{localStorage.setItem('kmc_cookie_ok','1');}catch(e){}document.getElementById('kmcCookieBanner').style.display='none';" style="background:#1d4ed8;color:#fff;border:0;border-radius:8px;padding:8px 15px;font-weight:700;font-size:12px;cursor:pointer;white-space:nowrap;">Accept</button>
  </div>
  <script>
    (function(){try{if(!localStorage.getItem('kmc_cookie_ok')){var b=document.getElementById('kmcCookieBanner');if(b)b.style.display='flex';}}catch(e){}})();
  </script>

  <!-- Core JavaScript -->
  <script src="assets/js/main.js?v=<?php echo @filemtime(__DIR__ . '/../assets/js/main.js') ?: time(); ?>"></script>
  <script defer src="/KMC_ECO_System/shared/kmc_telemetry.js"></script>
</body>
</html>
