<?php
/**
 * Interactive Quote Request Modal
 */
?>
<div class="modal-overlay" id="quoteModal" role="dialog" aria-modal="true" aria-labelledby="modalTitle">
  <div class="modal-card">
    <button class="modal-close-btn close-modal-trigger" aria-label="Close quote modal">
      <svg style="width: 20px; height: 20px; fill: currentColor;" viewBox="0 0 24 24"><path d="M19 6.41L17.59 5 12 10.59 6.41 5 5 6.41 10.59 12 5 17.59 6.41 19 12 13.41 17.59 19 19 17.59 13.41 12z"/></svg>
    </button>

    <div style="padding: 2.5rem;">
      <span class="section-tag">Direct Consultation</span>
      <h3 id="modalTitle" style="font-family: var(--font-heading); font-size: 1.8rem; font-weight: 800; color: var(--color-primary-dark); margin-bottom: 0.5rem;">
        Request a Free Quotation
      </h3>
      <p style="color: var(--color-text-muted); font-size: 0.95rem; margin-bottom: 2rem;">
        Tell us about your business or tax compliance requirements. We will review your case and get back to you promptly.
      </p>

      <form action="contact-handler.php" method="POST" data-ajax="true">
        <!-- Spam honeypot trap -->
        <input type="text" name="website_url" style="display: none !important;" tabindex="-1" autocomplete="off">

        <div class="form-row">
          <div class="form-group">
            <label class="form-label" for="modal_name">Full Name *</label>
            <input type="text" id="modal_name" name="name" class="form-input" placeholder="Juan Dela Cruz" required>
          </div>
          <div class="form-group">
            <label class="form-label" for="modal_phone">Mobile / Phone Number *</label>
            <input type="tel" id="modal_phone" name="phone" class="form-input" placeholder="0995 123 4567" required>
          </div>
        </div>

        <div class="form-row">
          <div class="form-group">
            <label class="form-label" for="modal_email">Email Address</label>
            <input type="email" id="modal_email" name="email" class="form-input" placeholder="juan@company.com">
          </div>
          <div class="form-group">
            <label class="form-label" for="modal_company">Business / Company Name</label>
            <input type="text" id="modal_company" name="company" class="form-input" placeholder="ABC Trading Corp.">
          </div>
        </div>

        <div class="form-group">
          <label class="form-label" for="modal_service">Service Needed *</label>
          <select id="modal_service" name="service" class="form-select" required>
            <option value="Monthly Bookkeeping & Tax Compliance">Monthly Bookkeeping & Tax Compliance (BIR)</option>
            <option value="New Business Registration (DTI / SEC / BIR / LGU)">New Business Registration (DTI / SEC / BIR / LGU)</option>
            <option value="BIR Compliance (ATP, Books, EFPS, eAFS, Tax Clearance)">BIR Compliance (ATP, Books, EFPS, eAFS, Tax Clearance)</option>
            <option value="SEC Compliance & MC28 Enrollment">SEC Compliance, MC28 & GIS Filing</option>
            <option value="Payroll Processing & Social Benefits (SSS, PhilHealth, Pag-IBIG)">Payroll & Mandated Benefits (SSS, PhilHealth, Pag-IBIG)</option>
            <option value="Financial Statement Audit & Advisory">Financial Statement Audit Support & Advisory</option>
            <option value="Business Closure / Retirement Processing">Business Closure / Retirement Processing</option>
            <option value="General Consultation">General Accounting Consultation</option>
          </select>
        </div>

        <div class="form-group">
          <label class="form-label" for="modal_message">Details / Questions *</label>
          <textarea id="modal_message" name="message" class="form-textarea" rows="3" placeholder="Please describe your current business setup, tax status, or any immediate deadlines..." required></textarea>
        </div>

        <div class="form-alert"></div>

        <button type="submit" class="btn btn-primary" style="width: 100%; padding: 0.95rem; font-size: 1rem;">
          <span>Submit Request</span>
          <svg style="width: 16px; height: 16px; fill: currentColor;" viewBox="0 0 24 24"><path d="M2.01 21L23 12 2.01 3 2 10l15 2-15 2z"/></svg>
        </button>
      </form>
    </div>
  </div>
</div>
