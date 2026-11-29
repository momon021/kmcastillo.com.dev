<?php
/**
 * KM Castillo Tax & Accounting Services - Homepage
 */
require_once __DIR__ . '/includes/config.php';
include __DIR__ . '/includes/header.php';
?>

  <!-- Hero Section -->
  <section class="hero-section" id="home">
    <div class="ambient-glow glow-gold"></div>
    <div class="ambient-glow glow-blue"></div>

    <div class="container">
      <div class="hero-wrapper">
        <div class="hero-content">
          <div class="badge-tag animate-onload delay-1">
            <span class="status-dot"></span>
            <span>Your Growth And Sustainability Matters To Us!</span>
          </div>

          <h1 class="hero-title animate-onload delay-2">
            Focus on Growing Your Business — <br>
            <span class="text-gold">We’ll Handle Your Taxes &amp; Accounting</span>
          </h1>

          <p class="hero-subtitle animate-onload delay-3">
            We provide bookkeeping, tax compliance, business registration, and financial advisory support to help businesses stay organized, meet regulatory requirements, and make informed financial decisions.
          </p>

          <div class="hero-actions animate-onload delay-4">
            <button class="btn btn-primary btn-shimmer trigger-quote-modal" data-service="General Consultation">
              <span>Book a Free Consultation</span>
              <svg style="width: 18px; height: 18px; fill: currentColor;" viewBox="0 0 24 24"><path d="M5 13h11.86l-5.43 5.43 1.42 1.42L21.14 12l-8.29-8.29-1.42 1.42L16.86 11H5v2z"/></svg>
            </button>
            <a href="#services" class="btn btn-secondary">
              <span>View Services &amp; Packages</span>
            </a>
            <a href="tel:<?php echo CONTACT_PHONE_TEL; ?>" class="btn btn-secondary" style="border-color: rgba(212, 175, 55, 0.4);">
              <svg style="width: 16px; height: 16px; fill: #F59E0B;" viewBox="0 0 24 24"><path d="M6.62 10.79c1.44 2.83 3.76 5.14 6.59 6.59l2.2-2.2c.27-.27.67-.36 1.02-.24 1.12.37 2.33.57 3.57.57.55 0 1 .45 1 1V20c0 .55-.45 1-1 1-9.39 0-17-7.61-17-17 0-.55.45-1 1-1h3.5c.55 0 1 .45 1 1 0 1.25.2 2.45.57 3.57.11.35.03.74-.25 1.02l-2.2 2.2z"/></svg>
              <span>Call: <?php echo CONTACT_PHONE; ?></span>
            </a>
          </div>

          <!-- Hero Key Metrics -->
          <div class="hero-stats-row animate-onload delay-5">
            <div class="hero-stat-item">
              <div class="stat-number stat-counter" data-target="2021">2021</div>
              <div class="stat-label">Firm Established</div>
            </div>
            <div class="hero-stat-item">
              <div class="stat-number stat-counter" data-target="10" data-suffix="+">10+</div>
              <div class="stat-label">Years Financial Experience</div>
            </div>
            <div class="hero-stat-item">
              <div class="stat-number stat-counter" data-target="250" data-suffix="+">250+</div>
              <div class="stat-label">Business Owners &amp; MSMEs Served</div>
            </div>
          </div>
        </div>

        <!-- Hero Portrait Image Card -->
        <div class="hero-image-wrap animate-onload delay-4">
          <div class="hero-image-card">
            <img src="assets/images/KM_Castillo-122.jpg?v=<?php echo @filemtime(__DIR__ . '/assets/images/KM_Castillo-122.jpg') ?: 1; ?>" alt="Kenneth Castillo at the KM Castillo office" width="1800" height="1200" fetchpriority="high" decoding="async">
          </div>

          <!-- Floating Credential Card -->
          <div class="hero-floating-card animate-float">
            <div class="icon-box">
              <svg viewBox="0 0 24 24"><path d="M12 1L3 5v6c0 5.55 3.84 10.74 9 12 5.16-1.26 9-6.45 9-12V5l-9-4zm-2 16l-4-4 1.41-1.41L10 14.17l6.59-6.59L18 9l-8 8z"/></svg>
            </div>
            <div>
              <div class="text-title">KM Castillo</div>
              <div class="text-desc">Tax &amp; Accounting Consultant</div>
            </div>
          </div>
        </div>
      </div>
    </div>
  </section>

  <!-- Government & Corporate Compliance Ribbon -->
  <section class="partners-ribbon">
    <div class="container reveal">
      <div class="ribbon-title">OUR CERTIFICATIONS &amp; BUSINESS PARTNERSHIPS</div>
      <div class="logos-grid">
        <img src="assets/images/bir.png" alt="Bureau of Internal Revenue (BIR)" title="Bureau of Internal Revenue" width="405" height="295" loading="lazy">
        <img src="assets/images/nc3.png" alt="Bookkeeping NC III (TESDA)" title="TESDA Bookkeeping NC III Certified" width="403" height="294" loading="lazy">
        <img src="assets/images/qb.png" alt="QuickBooks" title="QuickBooks Accounting Software" width="405" height="292" loading="lazy">
        <img src="assets/images/bayad.png" alt="Bayad" title="Bayad Authorized Partner" width="404" height="295" loading="lazy">
      </div>
    </div>
  </section>

  <!-- About KM Castillo Section -->
  <section class="about-section" id="about">
    <div class="container">
      <div class="about-grid">
        <!-- Image Column -->
        <div class="about-image-column reveal-left">
          <div class="about-image-card">
            <img src="assets/images/KM_Castillo-107-x.webp" alt="KM Castillo Consulting with Clients">
          </div>
          <div class="about-badge-card animate-float">
            <div class="num">Since 2021</div>
            <div class="txt">Professional accounting, tax, and business support</div>
          </div>
        </div>

        <!-- Text Column -->
        <div class="about-text-column reveal-right">
          <div class="section-header">
            <span class="section-tag">Established in 2021</span>
            <h2 class="section-title">About K.M. Castillo</h2>
          </div>

          <p class="about-lead">
            Established in 2021 by Kenneth and Monica Castillo, K.M. Castillo Tax and Accounting Services is a professional firm providing accounting, taxation, bookkeeping, audit, business documentation, and advisory services.
          </p>

          <p class="about-bio">
            Our team works with businesses from various industries, assisting with financial reporting, tax compliance, government registrations, and other business requirements.
          </p>

          <p class="about-bio">
            We believe in building long-term client relationships through professional service, clear communication, and practical business support.
          </p>

          <div class="values-grid">
            <div class="value-item">
              <div class="value-icon">
                <svg viewBox="0 0 24 24"><path d="M12 2C6.5 2 2 6.5 2 12s4.5 10 10 10 10-4.5 10-10S17.5 2 12 2zm4.2 14.2L11 13V7h1.5v5.2l4.5 2.7-.8 1.3z"/></svg>
              </div>
              <div>
                <div class="value-title">Timely &amp; Organized Compliance</div>
                <div class="value-desc">We maintain organized calendars and monitor filing requirements to support timely submissions.</div>
              </div>
            </div>

            <div class="value-item">
              <div class="value-icon">
                <svg viewBox="0 0 24 24"><path d="M18 8h-1V6c0-2.76-2.24-5-5-5S7 3.24 7 6v2H6c-1.1 0-2 .9-2 2v10c0 1.1.9 2 2 2h12c1.1 0 2-.9 2-2V10c0-1.1-.9-2-2-2zm-6 9c-1.1 0-2-.9-2-2s.9-2 2-2 2 .9 2 2-.9 2-2 2zm3.1-9H8.9V6c0-1.71 1.39-3.1 3.1-3.1 1.71 0 3.1 1.39 3.1 3.1v2z"/></svg>
              </div>
              <div>
                <div class="value-title">Confidentiality &amp; Professional Integrity</div>
                <div class="value-desc">We handle financial statements, ledgers, and business information with professional care and confidentiality.</div>
              </div>
            </div>

            <div class="value-item">
              <div class="value-icon">
                <svg viewBox="0 0 24 24"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41z"/></svg>
              </div>
              <div>
                <div class="value-title">Accuracy Through Proper Review</div>
                <div class="value-desc">We perform regular reconciliations and reviews to identify and address discrepancies.</div>
              </div>
            </div>

            <div class="value-item">
              <div class="value-icon">
                <svg viewBox="0 0 24 24"><path d="M20 2H4c-1.1 0-1.99.9-1.99 2L2 22l4-4h14c1.1 0 2-.9 2-2V4c0-1.1-.9-2-2-2zm-7 12h-2v-2h2v2zm0-4h-2V6h2v4z"/></svg>
              </div>
              <div>
                <div class="value-title">Coordinated Business Support</div>
                <div class="value-desc">We coordinate clearly with clients and provide practical support based on each engagement’s requirements.</div>
              </div>
            </div>
          </div>

          <div style="display: flex; gap: 1rem; flex-wrap: wrap;">
            <button class="btn btn-primary trigger-quote-modal" data-service="General Consultation">
              <span>Schedule a Meeting</span>
            </button>
            <a href="<?php echo FACEBOOK_URL; ?>" target="_blank" rel="noopener noreferrer" class="btn btn-facebook">
              <span>View Client Reviews on Facebook</span>
            </a>
          </div>
        </div>
      </div>
    </div>
  </section>

  <!-- Services Section -->
  <section class="services-section" id="services">
    <div class="container">
      <div class="section-header reveal">
        <span class="section-tag">Our Professional Services</span>
        <h2 class="section-title">Accounting, Tax Compliance &amp; Business Support</h2>
        <p class="section-desc">
          We provide accounting, taxation, business registration, payroll, and advisory services to sole proprietors, corporations, and businesses across various industries.
        </p>
        <p class="section-desc">
          Our services are tailored to each client’s requirements, with a focus on organized financial records, regulatory compliance assistance, and practical business support.
        </p>
      </div>

      <!-- Service Filter Tabs -->
      <div class="service-nav-tabs reveal">
        <button class="tab-btn active" data-filter="all">All Services</button>
        <button class="tab-btn" data-filter="tax">Accounting &amp; Payroll</button>
        <button class="tab-btn" data-filter="registration">Business Registration</button>
        <button class="tab-btn" data-filter="bir">BIR Compliance</button>
        <button class="tab-btn" data-filter="sec">SEC &amp; Corporate</button>
        <button class="tab-btn" data-filter="audit">Audit &amp; Advisory</button>
      </div>

      <div class="services-grid">
        <!-- 1. Accounting & Bookkeeping -->
        <div class="service-card reveal" data-category="tax">
          <div class="service-number">01</div>
          <div class="service-icon-wrap">
            <svg viewBox="0 0 24 24"><path d="M19 3H5c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h14c1.1 0 2-.9 2-2V5c0-1.1-.9-2-2-2zm-5 14H7v-2h7v2zm3-4H7v-2h10v2zm0-4H7V7h10v2z"/></svg>
          </div>
          <h3 class="service-title">Accounting &amp; Bookkeeping Services</h3>
          <p class="service-desc">
            We assist businesses in maintaining accounting records, preparing financial reports, and managing their regular bookkeeping and tax compliance requirements.
          </p>
          <h4 class="service-scope-title">Scope of Services:</h4>
          <ul class="service-checklist">
            <li>
              <svg viewBox="0 0 24 24"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41z"/></svg>
              <span>Bookkeeping and maintenance of books of accounts</span>
            </li>
            <li>
              <svg viewBox="0 0 24 24"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41z"/></svg>
              <span>Preparation of financial statements and management reports</span>
            </li>
            <li>
              <svg viewBox="0 0 24 24"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41z"/></svg>
              <span>Monthly and quarterly accounting and tax compliance</span>
            </li>
            <li>
              <svg viewBox="0 0 24 24"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41z"/></svg>
              <span>Bank reconciliation and account analysis</span>
            </li>
            <li>
              <svg viewBox="0 0 24 24"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41z"/></svg>
              <span>Accounting system setup and migration</span>
            </li>
            <li>
              <svg viewBox="0 0 24 24"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41z"/></svg>
              <span>QuickBooks Online training and support</span>
            </li>
          </ul>
          <div style="margin-top: 1.5rem;">
            <button class="btn btn-secondary trigger-quote-modal" data-service="Monthly Bookkeeping & Tax Compliance" style="width: 100%; color: var(--color-primary-dark); border-color: #CBD5E1;">
              Inquire About Accounting Services
            </button>
          </div>
        </div>

        <!-- 2. Business Registration -->
        <div class="service-card reveal" data-category="registration">
          <div class="service-number">02</div>
          <div class="service-icon-wrap" style="background: rgba(14, 165, 233, 0.12);">
            <svg style="fill: var(--color-teal);" viewBox="0 0 24 24"><path d="M12 7V3H2v18h20V7H12zM6 19H4v-2h2v2zm0-4H4v-2h2v2zm0-4H4V9h2v2zm0-4H4V5h2v2zm4 12H8v-2h2v2zm0-4H8v-2h2v2zm0-4H8V9h2v2zm0-4H8V5h2v2zm10 12h-8v-2h2v-2h-2v-2h2v-2h-2V9h8v10zm-2-8h-2v2h2v-2zm0 4h-2v2h2v-2z"/></svg>
          </div>
          <h3 class="service-title">Business Registration &amp; Licensing</h3>
          <p class="service-desc">
            We assist entrepreneurs and companies with business registration, documentation, and government registration requirements.
          </p>
          <h4 class="service-scope-title">Scope of Services:</h4>
          <ul class="service-checklist">
            <li>
              <svg viewBox="0 0 24 24"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41z"/></svg>
              <span>DTI business name registration</span>
            </li>
            <li>
              <svg viewBox="0 0 24 24"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41z"/></svg>
              <span>SEC company registration (OPC and corporations)</span>
            </li>
            <li>
              <svg viewBox="0 0 24 24"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41z"/></svg>
              <span>BIR registration and updates</span>
            </li>
            <li>
              <svg viewBox="0 0 24 24"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41z"/></svg>
              <span>Barangay clearance and business permit applications</span>
            </li>
            <li>
              <svg viewBox="0 0 24 24"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41z"/></svg>
              <span>Business permit renewals</span>
            </li>
            <li>
              <svg viewBox="0 0 24 24"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41z"/></svg>
              <span>SSS, PhilHealth, and Pag-IBIG employer registration</span>
            </li>
          </ul>
          <div style="margin-top: 1.5rem;">
            <button class="btn btn-secondary trigger-quote-modal" data-service="New Business Registration (DTI / SEC / BIR / LGU)" style="width: 100%; color: var(--color-primary-dark); border-color: #CBD5E1;">
              Inquire About Business Registration
            </button>
          </div>
        </div>

        <!-- 3. BIR-Related Services -->
        <div class="service-card reveal" data-category="bir">
          <div class="service-number">03</div>
          <div class="service-icon-wrap" style="background: rgba(16, 185, 129, 0.12);">
            <svg style="fill: var(--color-success);" viewBox="0 0 24 24"><path d="M14 2H6c-1.1 0-1.99.9-1.99 2L4 20c0 1.1.89 2 1.99 2H18c1.1 0 2-.9 2-2V8l-6-6zm2 16H8v-2h8v2zm0-4H8v-2h8v2zm-3-5V3.5L18.5 9H13z"/></svg>
          </div>
          <h3 class="service-title">Tax Compliance &amp; BIR Services</h3>
          <p class="service-desc">
            We provide tax preparation, filing, and BIR documentation assistance based on applicable tax requirements and the nature of each client’s business.
          </p>
          <h4 class="service-scope-title">Scope of Services:</h4>
          <ul class="service-checklist">
            <li>
              <svg viewBox="0 0 24 24"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41z"/></svg>
              <span>Income tax return preparation and filing</span>
            </li>
            <li>
              <svg viewBox="0 0 24 24"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41z"/></svg>
              <span>VAT and percentage tax compliance</span>
            </li>
            <li>
              <svg viewBox="0 0 24 24"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41z"/></svg>
              <span>Withholding tax preparation and filing</span>
            </li>
            <li>
              <svg viewBox="0 0 24 24"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41z"/></svg>
              <span>Inventory list and other BIR reportorial requirements</span>
            </li>
            <li>
              <svg viewBox="0 0 24 24"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41z"/></svg>
              <span>Registration and updating of books of accounts</span>
            </li>
            <li>
              <svg viewBox="0 0 24 24"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41z"/></svg>
              <span>Authority to Print (ATP) assistance</span>
            </li>
            <li>
              <svg viewBox="0 0 24 24"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41z"/></svg>
              <span>eFPS, eAFS, and ORUS assistance</span>
            </li>
            <li>
              <svg viewBox="0 0 24 24"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41z"/></svg>
              <span>BIR assessment and Letter of Authority (LOA) assistance</span>
            </li>
            <li>
              <svg viewBox="0 0 24 24"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41z"/></svg>
              <span>Tax clearance and business closure assistance</span>
            </li>
          </ul>
          <div style="margin-top: 1.5rem;">
            <button class="btn btn-secondary trigger-quote-modal" data-service="BIR Compliance (ATP, Books, EFPS, eAFS, Tax Clearance)" style="width: 100%; color: var(--color-primary-dark); border-color: #CBD5E1;">
              Inquire About BIR Services
            </button>
          </div>
        </div>

        <!-- 4. SEC Corporate Services -->
        <div class="service-card reveal" data-category="sec">
          <div class="service-number">04</div>
          <div class="service-icon-wrap" style="background: rgba(139, 92, 246, 0.12);">
            <svg style="fill: #8B5CF6;" viewBox="0 0 24 24"><path d="M4 6H2v14c0 1.1.9 2 2 2h14v-2H4V6zm16-4H8c-1.1 0-2 .9-2 2v12c0 1.1.9 2 2 2h12c1.1 0 2-.9 2-2V4c0-1.1-.9-2-2-2zm0 14H8V4h12v12zm-7-2h2v-4h4V8h-4V4h-2v4H9v2h4z"/></svg>
          </div>
          <h3 class="service-title">SEC &amp; Corporate Compliance</h3>
          <p class="service-desc">
            We assist corporations in preparing and submitting SEC reportorial requirements and processing corporate documentation and amendments.
          </p>
          <h4 class="service-scope-title">Scope of Services:</h4>
          <ul class="service-checklist">
            <li>
              <svg viewBox="0 0 24 24"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41z"/></svg>
              <span>SEC eFAST enrollment and report submissions</span>
            </li>
            <li>
              <svg viewBox="0 0 24 24"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41z"/></svg>
              <span>MC28 compliance assistance</span>
            </li>
            <li>
              <svg viewBox="0 0 24 24"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41z"/></svg>
              <span>General Information Sheet (GIS) preparation and filing</span>
            </li>
            <li>
              <svg viewBox="0 0 24 24"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41z"/></svg>
              <span>SEC corporate amendments</span>
            </li>
            <li>
              <svg viewBox="0 0 24 24"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41z"/></svg>
              <span>Change of corporate address</span>
            </li>
            <li>
              <svg viewBox="0 0 24 24"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41z"/></svg>
              <span>Amendment of primary or secondary purpose</span>
            </li>
            <li>
              <svg viewBox="0 0 24 24"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41z"/></svg>
              <span>Increase in authorized capital stock</span>
            </li>
            <li>
              <svg viewBox="0 0 24 24"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41z"/></svg>
              <span>Corporate documentation and compliance assistance</span>
            </li>
          </ul>
          <div style="margin-top: 1.5rem;">
            <button class="btn btn-secondary trigger-quote-modal" data-service="SEC Compliance & MC28 Enrollment" style="width: 100%; color: var(--color-primary-dark); border-color: #CBD5E1;">
              Inquire About SEC Services
            </button>
          </div>
        </div>

        <!-- 5. Payroll & Government Contributions -->
        <div class="service-card reveal" data-category="tax">
          <div class="service-number">05</div>
          <div class="service-icon-wrap" style="background: rgba(245, 158, 11, 0.12);">
            <svg style="fill: #F59E0B;" viewBox="0 0 24 24"><path d="M11.8 10.9c-2.27-.59-3-1.2-3-2.15 0-1.09 1.01-1.85 2.7-1.85 1.78 0 2.44.85 2.5 2.1h2.21c-.07-1.72-1.12-3.3-3.21-3.81V3h-3v2.16c-1.94.42-3.5 1.68-3.5 3.61 0 2.31 1.91 3.46 4.7 4.13 2.5.6 3 1.48 3 2.41 0 .69-.49 1.79-2.7 1.79-2.06 0-2.87-.92-2.98-2.1h-2.2c.12 2.19 1.76 3.42 3.68 3.83V21h3v-2.15c1.95-.37 3.5-1.5 3.5-3.55 0-2.84-2.43-3.81-4.7-4.4z"/></svg>
          </div>
          <h3 class="service-title">Payroll &amp; Government Contributions</h3>
          <p class="service-desc">
            We provide payroll preparation and government contribution assistance to support businesses in managing employee compensation and related reportorial requirements.
          </p>
          <h4 class="service-scope-title">Scope of Services:</h4>
          <ul class="service-checklist">
            <li>
              <svg viewBox="0 0 24 24"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41z"/></svg>
              <span>Payroll computation and processing</span>
            </li>
            <li>
              <svg viewBox="0 0 24 24"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41z"/></svg>
              <span>Preparation of payslips and payroll summaries</span>
            </li>
            <li>
              <svg viewBox="0 0 24 24"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41z"/></svg>
              <span>SSS, PhilHealth, and Pag-IBIG contribution reporting</span>
            </li>
            <li>
              <svg viewBox="0 0 24 24"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41z"/></svg>
              <span>Withholding tax on compensation</span>
            </li>
            <li>
              <svg viewBox="0 0 24 24"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41z"/></svg>
              <span>BIR Form 2316 preparation</span>
            </li>
            <li>
              <svg viewBox="0 0 24 24"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41z"/></svg>
              <span>Annual withholding tax reporting and alphalist</span>
            </li>
            <li>
              <svg viewBox="0 0 24 24"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41z"/></svg>
              <span>13th-month pay computation</span>
            </li>
          </ul>
          <div style="margin-top: 1.5rem;">
            <button class="btn btn-secondary trigger-quote-modal" data-service="Payroll Processing & Social Benefits (SSS, PhilHealth, Pag-IBIG)" style="width: 100%; color: var(--color-primary-dark); border-color: #CBD5E1;">
              Inquire About Payroll Services
            </button>
          </div>
        </div>

        <!-- 6. Audit & Business Advisory -->
        <div class="service-card reveal" data-category="audit">
          <div class="service-number">06</div>
          <div class="service-icon-wrap" style="background: rgba(225, 29, 72, 0.12);">
            <svg style="fill: #E11D48;" viewBox="0 0 24 24"><path d="M9 17H7v-7h2v7zm4 0h-2V7h2v10zm4 0h-2v-4h2v4zm2.5 2.1h-15V5h15v14.1m0-16.1h-15c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h15c1.1 0 2-.9 2-2V5c0-1.1-.9-2-2-2z"/></svg>
          </div>
          <h3 class="service-title">Audit &amp; Business Advisory</h3>
          <p class="service-desc">
            We provide audit-related services, financial reporting assistance, and business advisory support based on the needs of each engagement.
          </p>
          <h4 class="service-scope-title">Scope of Services:</h4>
          <ul class="service-checklist">
            <li>
              <svg viewBox="0 0 24 24"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41z"/></svg>
              <span>Financial statement audit services, subject to applicable professional requirements</span>
            </li>
            <li>
              <svg viewBox="0 0 24 24"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41z"/></svg>
              <span>Financial statement preparation and compilation</span>
            </li>
            <li>
              <svg viewBox="0 0 24 24"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41z"/></svg>
              <span>Accounting records review and reconciliation</span>
            </li>
            <li>
              <svg viewBox="0 0 24 24"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41z"/></svg>
              <span>Management advisory services</span>
            </li>
            <li>
              <svg viewBox="0 0 24 24"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41z"/></svg>
              <span>Business and tax consultancy</span>
            </li>
            <li>
              <svg viewBox="0 0 24 24"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41z"/></svg>
              <span>Cash flow and financial reporting assistance</span>
            </li>
            <li>
              <svg viewBox="0 0 24 24"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41z"/></svg>
              <span>BIR audit and assessment assistance</span>
            </li>
          </ul>
          <div style="margin-top: 1.5rem;">
            <button class="btn btn-secondary trigger-quote-modal" data-service="Financial Statement Audit & Advisory" style="width: 100%; color: var(--color-primary-dark); border-color: #CBD5E1;">
              Inquire About Audit &amp; Advisory
            </button>
          </div>
        </div>
      </div>
    </div>
  </section>

  <!-- Why Choose Us Section -->
  <section class="why-section" id="why-us">
    <div class="container">
      <div class="section-header reveal">
        <span class="section-tag" style="color: var(--color-accent);">Why Choose KMC?</span>
        <h2 class="section-title text-white">Your Growth and Sustainability Matter to Us.</h2>
        <p class="section-desc text-light">
          At KM Castillo Tax and Accounting Services, we believe that accounting is more than compliance. We are committed to building long-term partnerships by providing dependable financial services, responsive client support, and practical business solutions.
        </p>
      </div>

      <div class="features-grid features-grid-four">
        <div class="feature-box reveal">
          <div class="feature-icon-circle">
            <svg viewBox="0 0 24 24"><path d="M16 11c1.66 0 2.99-1.34 2.99-3S17.66 5 16 5c-.32 0-.63.05-.91.14C15.7 5.93 16 6.93 16 8s-.3 2.07-.91 2.86c.28.09.59.14.91.14zm-8 0c1.66 0 2.99-1.34 2.99-3S9.66 5 8 5 5 6.34 5 8s1.34 3 3 3zm0 2c-2.33 0-7 1.17-7 3.5V19h14v-2.5C15 14.17 10.33 13 8 13zm8 0c-.29 0-.62.02-.97.05 1.16.84 1.97 1.97 1.97 3.45V19h6v-2.5c0-2.33-4.67-3.5-7-3.5z"/></svg>
          </div>
          <h3 class="feature-title">1. Dedicated Team, Focused Service</h3>
          <p class="feature-desc">
            Every client is supported by an assigned team of accounting and tax professionals who understand their business requirements, monitor ongoing tasks, and provide consistent assistance.
          </p>
        </div>

        <div class="feature-box reveal">
          <div class="feature-icon-circle" style="background: rgba(14, 165, 233, 0.15);">
            <svg style="fill: var(--color-teal);" viewBox="0 0 24 24"><path d="M20 2H4c-1.1 0-1.99.9-1.99 2L2 22l4-4h14c1.1 0 2-.9 2-2V4c0-1.1-.9-2-2-2zm-2 12H6v-2h12v2zm0-3H6V9h12v2zm0-3H6V6h12v2z"/></svg>
          </div>
          <h3 class="feature-title">2. Fast and Clear Communication</h3>
          <p class="feature-desc">
            We value accessible and transparent communication. Our team provides regular updates, addresses concerns, and coordinates closely with clients to keep them informed of important financial and compliance matters.
          </p>
        </div>

        <div class="feature-box reveal">
          <div class="feature-icon-circle" style="background: rgba(16, 185, 129, 0.15);">
            <svg style="fill: #10B981;" viewBox="0 0 24 24"><path d="M12 1L3 5v6c0 5.55 3.84 10.74 9 12 5.16-1.26 9-6.45 9-12V5l-9-4zm-2 16l-4-4 1.41-1.41L10 14.17l6.59-6.59L18 9l-8 8z"/></svg>
          </div>
          <h3 class="feature-title">3. Proactive Compliance Assistance</h3>
          <p class="feature-desc">
            We assist businesses in managing their BIR, SEC, and other regulatory requirements through organized monitoring, timely preparation, and proactive compliance support.
          </p>
        </div>

        <div class="feature-box reveal">
          <div class="feature-icon-circle" style="background: rgba(168, 85, 247, 0.15);">
            <svg style="fill: #A855F7;" viewBox="0 0 24 24"><path d="M4 10v7h3v-7H4zm6 0v7h3v-7h-3zm-8 9v3h20v-3H2zM16 10v7h3v-7h-3zm-4-9L2 6v2h20V6L12 1z"/></svg>
          </div>
          <h3 class="feature-title">4. Experience Across Multiple Industries</h3>
          <p class="feature-desc">
            Our experience spans construction, manufacturing, real estate, education, pharmaceuticals, foundations, retail, wholesale, media production, and service businesses, including foreign representative offices.
          </p>
        </div>
      </div>
    </div>
  </section>

  <!-- Process Timeline Section -->
  <section class="process-section" id="process">
    <div class="container">
      <div class="section-header reveal">
        <span class="section-tag">How It Works</span>
        <h2 class="section-title">A Seamless 4-Step Process</h2>
        <p class="section-desc">
          Getting your business compliant and having organized financial records is straightforward.
        </p>
      </div>

      <div class="process-steps">
        <div class="step-card reveal">
          <div class="step-badge">1</div>
          <h3 class="step-title">Initial Consultation</h3>
          <p class="step-desc">
            We discuss your business structure, tax profile, current status, or licensing needs via phone, online, or at our Malabon office.
          </p>
        </div>

        <div class="step-card reveal">
          <div class="step-badge">2</div>
          <h3 class="step-title">Assessment &amp; Plan</h3>
          <p class="step-desc">
            We review your previous filings, books of accounts, or registration documents and deliver a clear checklist with transparent quotation.
          </p>
        </div>

        <div class="step-card reveal">
          <div class="step-badge">3</div>
          <h3 class="step-title">Filing &amp; Processing</h3>
          <p class="step-desc">
            We encode your financial data, reconcile figures, and submit your returns or applications directly through BIR eFPS, eAFS, SEC eFAST, or LGU portals.
          </p>
        </div>

        <div class="step-card reveal">
          <div class="step-badge">4</div>
          <h3 class="step-title">Confirmation &amp; Support</h3>
          <p class="step-desc">
            You receive official confirmation receipts, stamped documents, and ongoing monthly advisory so you always know where your business stands.
          </p>
        </div>
      </div>
    </div>
  </section>

  <!-- Testimonials Section -->
  <section class="testimonials-section" id="testimonials">
    <div class="container">
      <div class="section-header reveal">
        <span class="section-tag">Testimonials</span>
        <h2 class="section-title">What My Clients Say</h2>
        <p class="section-desc">
          Read feedback from business owners, freelancers, and corporations who trust KM Castillo with their compliance.
        </p>
      </div>

      <div class="testimonials-grid">
        <!-- Testimonial 1: Christine Venzon (CV Houses Realty Corporation) -->
        <div class="testimonial-card reveal">
          <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 1.25rem;">
            <div class="star-rating" style="margin-bottom: 0;">
              <svg viewBox="0 0 24 24"><path d="M12 17.27L18.18 21l-1.64-7.03L22 9.24l-7.19-.61L12 2 9.19 8.63 2 9.24l5.46 4.73L5.82 21z"/></svg>
              <svg viewBox="0 0 24 24"><path d="M12 17.27L18.18 21l-1.64-7.03L22 9.24l-7.19-.61L12 2 9.19 8.63 2 9.24l5.46 4.73L5.82 21z"/></svg>
              <svg viewBox="0 0 24 24"><path d="M12 17.27L18.18 21l-1.64-7.03L22 9.24l-7.19-.61L12 2 9.19 8.63 2 9.24l5.46 4.73L5.82 21z"/></svg>
              <svg viewBox="0 0 24 24"><path d="M12 17.27L18.18 21l-1.64-7.03L22 9.24l-7.19-.61L12 2 9.19 8.63 2 9.24l5.46 4.73L5.82 21z"/></svg>
              <svg viewBox="0 0 24 24"><path d="M12 17.27L18.18 21l-1.64-7.03L22 9.24l-7.19-.61L12 2 9.19 8.63 2 9.24l5.46 4.73L5.82 21z"/></svg>
            </div>
            <span style="font-size: 0.72rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.05em; color: #0284C7; background: #E0F2FE; padding: 3px 9px; border-radius: 99px;">Realty &amp; Property</span>
          </div>
          <p class="testimonial-quote">
            &ldquo;To KMC Accounting Services, wanted to express our sincere appreciation to your work. Efficiency and reliability in handling our financial matters are outstanding, ensuring deadlines are met, provide clear and actionable advice, and proactive approach in identifying opportunities and potential issues, truly adding value beyond just number crunching.&rdquo;
          </p>
          <div class="testimonial-author">
            <div class="author-avatar" style="width: 44px; height: 44px; min-width: 44px; min-height: 44px; flex-shrink: 0; border-radius: 50%; background: linear-gradient(135deg, #0B132B 0%, #1E293B 100%); border: 2px solid #D4AF37; font-weight: 800;">CV</div>
            <div>
              <div class="author-name">Christine Venzon</div>
              <div class="author-role">CEO of CV Houses Realty Corporation</div>
            </div>
          </div>
        </div>

        <!-- Testimonial 2: Daughlet B. Ordinario (Daughlet Bautista Foundation, Inc.) -->
        <div class="testimonial-card reveal">
          <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 1.25rem;">
            <div class="star-rating" style="margin-bottom: 0;">
              <svg viewBox="0 0 24 24"><path d="M12 17.27L18.18 21l-1.64-7.03L22 9.24l-7.19-.61L12 2 9.19 8.63 2 9.24l5.46 4.73L5.82 21z"/></svg>
              <svg viewBox="0 0 24 24"><path d="M12 17.27L18.18 21l-1.64-7.03L22 9.24l-7.19-.61L12 2 9.19 8.63 2 9.24l5.46 4.73L5.82 21z"/></svg>
              <svg viewBox="0 0 24 24"><path d="M12 17.27L18.18 21l-1.64-7.03L22 9.24l-7.19-.61L12 2 9.19 8.63 2 9.24l5.46 4.73L5.82 21z"/></svg>
              <svg viewBox="0 0 24 24"><path d="M12 17.27L18.18 21l-1.64-7.03L22 9.24l-7.19-.61L12 2 9.19 8.63 2 9.24l5.46 4.73L5.82 21z"/></svg>
              <svg viewBox="0 0 24 24"><path d="M12 17.27L18.18 21l-1.64-7.03L22 9.24l-7.19-.61L12 2 9.19 8.63 2 9.24l5.46 4.73L5.82 21z"/></svg>
            </div>
            <span style="font-size: 0.72rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.05em; color: #D97706; background: #FEF3C7; padding: 3px 9px; border-radius: 99px;">Client Since 2018</span>
          </div>
          <p class="testimonial-quote">
            &ldquo;Mr Kenneth Castillo was referred to us in April 2018 when our last accountant was unable to file our income tax return that year. In such a short notice he was able to help us and filed our tax return on time. Since then, he and his team have advised us in all our compliance reporting with the SEC and BIR. All of our questions and concerns were addressed professionally, and our inquiries were returned promptly. We highly recommend their services to any individual, or business companies for any accounting and tax services.&rdquo;
          </p>
          <div class="testimonial-author">
            <div class="author-avatar" style="width: 44px; height: 44px; min-width: 44px; min-height: 44px; flex-shrink: 0; border-radius: 50%; background: linear-gradient(135deg, #D97706 0%, #B45309 100%); font-weight: 800;">DO</div>
            <div>
              <div class="author-name">Daughlet B. Ordinario</div>
              <div class="author-role">President, Daughlet Bautista Foundation, Inc. (Pandan, Antique)</div>
            </div>
          </div>
        </div>

        <!-- Testimonial 3: Ryan O. Monta (Kunimori Engineering Works Co. Ltd.) -->
        <div class="testimonial-card reveal">
          <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 1.25rem;">
            <div class="star-rating" style="margin-bottom: 0;">
              <svg viewBox="0 0 24 24"><path d="M12 17.27L18.18 21l-1.64-7.03L22 9.24l-7.19-.61L12 2 9.19 8.63 2 9.24l5.46 4.73L5.82 21z"/></svg>
              <svg viewBox="0 0 24 24"><path d="M12 17.27L18.18 21l-1.64-7.03L22 9.24l-7.19-.61L12 2 9.19 8.63 2 9.24l5.46 4.73L5.82 21z"/></svg>
              <svg viewBox="0 0 24 24"><path d="M12 17.27L18.18 21l-1.64-7.03L22 9.24l-7.19-.61L12 2 9.19 8.63 2 9.24l5.46 4.73L5.82 21z"/></svg>
              <svg viewBox="0 0 24 24"><path d="M12 17.27L18.18 21l-1.64-7.03L22 9.24l-7.19-.61L12 2 9.19 8.63 2 9.24l5.46 4.73L5.82 21z"/></svg>
              <svg viewBox="0 0 24 24"><path d="M12 17.27L18.18 21l-1.64-7.03L22 9.24l-7.19-.61L12 2 9.19 8.63 2 9.24l5.46 4.73L5.82 21z"/></svg>
            </div>
            <span style="font-size: 0.72rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.05em; color: #059669; background: #D1FAE5; padding: 3px 9px; border-radius: 99px;">Partner Since 2013</span>
          </div>
          <p class="testimonial-quote">
            &ldquo;We have been working with Monica and Kenneth Castillo since 2013, and they have been consistently dependable in handling our representative office&rsquo;s compliance requirements. From bookkeeping and payroll to government remittances and regular filings, they&rsquo;ve provided us with efficient and accurate support. Since the establishment of their firm, K.M. Castillo Tax and Accounting Services, in 2021, they have continued to deliver the same professional service, always keeping us updated on new regulations and readily assisting with any additional needs. We truly value their commitment and long-standing partnership with us.&rdquo;
          </p>
          <div class="testimonial-author">
            <div class="author-avatar" style="width: 44px; height: 44px; min-width: 44px; min-height: 44px; flex-shrink: 0; border-radius: 50%; background: linear-gradient(135deg, #059669 0%, #047857 100%); font-weight: 800;">RM</div>
            <div>
              <div class="author-name">Ryan O. Monta</div>
              <div class="author-role">Resident Agent, Kunimori Engineering Works Co. Ltd. &ndash; Manila Office</div>
            </div>
          </div>
        </div>
      </div>
    </div>
  </section>

  <!-- FAQ Section -->
  <section class="faq-section" id="faq">
    <div class="container">
      <div class="section-header reveal">
        <span class="section-tag">Frequently Asked Questions</span>
        <h2 class="section-title">Common Tax &amp; Business Inquiries</h2>
        <p class="section-desc">
          Answers to typical compliance questions from Philippine entrepreneurs.
        </p>
      </div>

      <div class="faq-container reveal">
        <div class="faq-item">
          <button class="faq-question">
            <span>What are the basic requirements to register a new business in the Philippines?</span>
            <svg viewBox="0 0 24 24"><path d="M7.41 8.59L12 13.17l4.59-4.58L18 10l-6 6-6-6 1.41-1.41z"/></svg>
          </button>
          <div class="faq-answer">
            <p>
              For Sole Proprietorships, you need DTI Business Name registration, Barangay Business Clearance, City/Mayor's Permit with Fire Safety Inspection, and BIR Certificate of Registration (Form 2303) plus books of accounts and Authority to Print (ATP) receipts. For Corporations or Partnerships, SEC registration and Articles of Incorporation come first before the LGU and BIR stages. We provide end-to-end guidance and processing for both.
            </p>
          </div>
        </div>

        <div class="faq-item">
          <button class="faq-question">
            <span>Can you help me clear BIR open cases or stop-filer penalties?</span>
            <svg viewBox="0 0 24 24"><path d="M7.41 8.59L12 13.17l4.59-4.58L18 10l-6 6-6-6 1.41-1.41z"/></svg>
          </button>
          <div class="faq-answer">
            <p>
              Yes. We can pull your Case Monitoring System (CMS) record from your BIR Revenue District Office (RDO), identify which exact quarters/years were unfiled or miscalculated, prepare the required returns, compute compromise penalties accurately, and obtain your official BIR Tax Clearance.
            </p>
          </div>
        </div>

        <div class="faq-item">
          <button class="faq-question">
            <span>What is SEC MC28 compliance and do I need to enroll?</span>
            <svg viewBox="0 0 24 24"><path d="M7.41 8.59L12 13.17l4.59-4.58L18 10l-6 6-6-6 1.41-1.41z"/></svg>
          </button>
          <div class="faq-answer">
            <p>
              Under SEC Memorandum Circular No. 28, series of 2020, every registered corporation, partnership, and association must create and designate official and alternate company email addresses and mobile numbers for official SEC communications. Non-compliance results in heavy monetary fines. We handle MC28 compliance enrollment and certification on your behalf.
            </p>
          </div>
        </div>

        <div class="faq-item">
          <button class="faq-question">
            <span>Do you accept clients outside of Malabon City?</span>
            <svg viewBox="0 0 24 24"><path d="M7.41 8.59L12 13.17l4.59-4.58L18 10l-6 6-6-6 1.41-1.41z"/></svg>
          </button>
          <div class="faq-answer">
            <p>
              Yes! While our primary office is at 262 Gen. Luna St, Malabon City, we service clients across Metro Manila (Caloocan, Navotas, Manila, Quezon City, Valenzuela, etc.) and provincial businesses through electronic filing portals (BIR eFPS, eAFS, SEC eFAST, and online banking).
            </p>
          </div>
        </div>

        <div class="faq-item">
          <button class="faq-question">
            <span>How does the monthly accounting retainer work?</span>
            <svg viewBox="0 0 24 24"><path d="M7.41 8.59L12 13.17l4.59-4.58L18 10l-6 6-6-6 1.41-1.41z"/></svg>
          </button>
          <div class="faq-answer">
            <p>
              Each month, you send us your sales invoices, purchase receipts, and payroll summaries (physically or digitally). Our team encodes and reconciles the entries in your books of accounts, prepares and submits all required BIR tax returns, sends you the confirmation slips, and provides monthly profit and loss summaries.
            </p>
          </div>
        </div>
      </div>
    </div>
  </section>

  <!-- Contact & Location Section -->
  <section class="contact-section" id="contact">
    <div class="container">
      <div class="contact-grid">
        <!-- Contact Information Column -->
        <div class="contact-info-col reveal-left">
          <span class="section-tag">Get in Touch</span>
          <h2 class="section-title text-white">Let’s Discuss Your Business &amp; Tax Needs</h2>
          <p class="section-desc text-light" style="margin-bottom: 2.5rem;">
            Whether you need urgent tax advice, want to register a new venture, or need reliable monthly bookkeeping, KM Castillo is ready to assist.
          </p>

          <div class="contact-card-item">
            <div class="contact-card-icon">
              <svg viewBox="0 0 24 24"><path d="M12 2C8.13 2 5 5.13 5 9c0 5.25 7 13 7 13s7-7.75 7-13c0-3.87-3.13-7-7-7zm0 9.5c-1.38 0-2.5-1.12-2.5-2.5s1.12-2.5 2.5-2.5 2.5 1.12 2.5 2.5-1.12 2.5-2.5 2.5z"/></svg>
            </div>
            <div>
              <div class="contact-card-title">Office Location</div>
              <div class="contact-card-value">
                <?php echo CONTACT_ADDRESS; ?>
              </div>
            </div>
          </div>

          <div class="contact-card-item">
            <div class="contact-card-icon">
              <svg viewBox="0 0 24 24"><path d="M6.62 10.79c1.44 2.83 3.76 5.14 6.59 6.59l2.2-2.2c.27-.27.67-.36 1.02-.24 1.12.37 2.33.57 3.57.57.55 0 1 .45 1 1V20c0 .55-.45 1-1 1-9.39 0-17-7.61-17-17 0-.55.45-1 1-1h3.5c.55 0 1 .45 1 1 0 1.25.2 2.45.57 3.57.11.35.03.74-.25 1.02l-2.2 2.2z"/></svg>
            </div>
            <div>
              <div class="contact-card-title">Direct Phone / Mobile</div>
              <div class="contact-card-value">
                <a href="tel:<?php echo CONTACT_PHONE_TEL; ?>"><strong><?php echo CONTACT_PHONE; ?></strong></a>
              </div>
            </div>
          </div>

          <div class="contact-card-item">
            <div class="contact-card-icon">
              <svg viewBox="0 0 24 24"><path d="M11.99 2C6.47 2 2 6.48 2 12s4.47 10 9.99 10C17.52 22 22 17.52 22 12S17.52 2 11.99 2zM12 20c-4.42 0-8-3.58-8-8s3.58-8 8-8 8 3.58 8 8-3.58 8-8 8zm.5-13H11v6l5.25 3.15.75-1.23-4.5-2.67z"/></svg>
            </div>
            <div>
              <div class="contact-card-title">Consultation Hours</div>
              <div class="contact-card-value">
                <?php echo CONTACT_OFFICE_HOURS; ?><br>
                <span style="color: #94A3B8; font-size: 0.85rem;">(Sundays by appointment)</span>
              </div>
            </div>
          </div>

          <!-- Facebook Official Page Highlight -->
          <div class="facebook-banner-card">
            <svg viewBox="0 0 24 24"><path d="M24 12.073c0-6.627-5.373-12-12-12s-12 5.373-12 12c0 5.99 4.388 10.954 10.125 11.854v-8.385H7.078v-3.47h3.047V9.43c0-3.007 1.792-4.669 4.533-4.669 1.312 0 2.686.235 2.686.235v2.953H15.83c-1.491 0-1.956.925-1.956 1.874v2.25h3.328l-.532 3.47h-2.796v8.385C19.612 23.027 24 18.062 24 12.073z"/></svg>
            <div>
              <div class="fb-card-title">Visit Our Official Facebook Page</div>
              <div class="fb-card-sub">Follow us for tax updates, advisory tips, and announcements.</div>
              <a href="<?php echo FACEBOOK_URL; ?>" target="_blank" rel="noopener noreferrer" class="btn btn-facebook" style="padding: 0.4rem 0.9rem; font-size: 0.82rem;">
                Open Facebook Page
              </a>
            </div>
          </div>
        </div>

        <!-- Contact Form Column -->
        <div class="contact-form-col reveal-right">
          <div class="contact-form-box">
            <h3 class="form-title">Send a Direct Message</h3>
            <p class="form-subtitle">Fill in the form below and we will contact you within 24 hours.</p>

            <form action="contact-handler.php" method="POST" data-ajax="true">
              <!-- Bot honeypot -->
              <input type="text" name="website_url" style="display: none !important;" tabindex="-1" autocomplete="off">

              <div class="form-row">
                <div class="form-group">
                  <label class="form-label" for="contact_name">Your Name *</label>
                  <input type="text" id="contact_name" name="name" class="form-input" placeholder="e.g. Maria Santos" required>
                </div>
                <div class="form-group">
                  <label class="form-label" for="contact_phone">Contact Number *</label>
                  <input type="tel" id="contact_phone" name="phone" class="form-input" placeholder="e.g. 0995 529 3429" required>
                </div>
              </div>

              <div class="form-row">
                <div class="form-group">
                  <label class="form-label" for="contact_email">Email Address</label>
                  <input type="email" id="contact_email" name="email" class="form-input" placeholder="e.g. maria@example.com">
                </div>
                <div class="form-group">
                  <label class="form-label" for="contact_company">Business or Trade Name</label>
                  <input type="text" id="contact_company" name="company" class="form-input" placeholder="e.g. Santos Trading">
                </div>
              </div>

              <div class="form-group">
                <label class="form-label" for="contact_service">Service of Interest *</label>
                <select id="contact_service" name="service" class="form-select" required>
                  <option value="Tax & Bookkeeping Retainer">Monthly Tax Compliance &amp; Bookkeeping Retainer</option>
                  <option value="Business Registration (DTI/SEC/BIR/LGU)">New Business Registration (DTI, SEC, BIR, Mayor's Permit)</option>
                  <option value="BIR Compliance (ATP, Books, eFPS, Tax Clearance)">BIR Compliance (ATP Receipts, Books, eFPS, eAFS)</option>
                  <option value="SEC Reportorial & MC28 Compliance">SEC Reportorial, MC28 Compliance &amp; GIS Filing</option>
                  <option value="Payroll & Benefits (SSS/PHIC/HDMF)">Payroll &amp; Government Benefits (SSS, PhilHealth, Pag-IBIG)</option>
                  <option value="Financial Statement Audit Coordination">Financial Statement Audit Coordination &amp; Advisory</option>
                  <option value="BIR Open Cases / Penalty Resolution">BIR Open Cases / Penalty Resolution</option>
                  <option value="Other Inquiries">Other Inquiries / Free Initial Review</option>
                </select>
              </div>

              <div class="form-group">
                <label class="form-label" for="contact_message">Your Message or Requirements *</label>
                <textarea id="contact_message" name="message" class="form-textarea" placeholder="Tell us about your current requirements, location, or deadlines..." required></textarea>
              </div>

              <div class="form-alert"></div>

              <button type="submit" class="btn btn-primary btn-shimmer" style="width: 100%; padding: 1rem; font-size: 1.05rem;">
                <span>Send Message to KM Castillo</span>
                <svg style="width: 18px; height: 18px; fill: currentColor;" viewBox="0 0 24 24"><path d="M2.01 21L23 12 2.01 3 2 10l15 2-15 2z"/></svg>
              </button>
            </form>
          </div>
        </div>
      </div>
    </div>
  </section>

<?php
include __DIR__ . '/includes/footer.php';
?>
