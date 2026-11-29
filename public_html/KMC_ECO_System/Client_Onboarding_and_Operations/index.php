<?php
declare(strict_types=1);
require_once __DIR__ . '/../shared/workflow_actions.php';

$me = kmc_require_system_login('onboarding');
$flash = kmc_handle_workflow_post('onboarding', $me);
$state = kmc_get_state();
$unread = kmc_get_unread_notifications('onboarding');
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Client Onboarding &amp; Operations (Steps 8–10) | KM Castillo ECOSYSTEM</title>
  <link rel="stylesheet" href="assets/style.css">
</head>
<body>
<div class="app-layout">

  <aside class="sidebar" id="sidebar">
    <div class="sidebar-header">
      <a class="logo-wrap" href="index.php" title="KM Castillo ECOSYSTEM">
        <img src="assets/images/KenLogo_white.png" alt="KM Castillo Logo">
        <div class="logo-text">
          <b>KM Castillo</b>
          <small>ECOSYSTEM</small>
        </div>
      </a>
      <button class="sidebar-close-btn" id="sidebarCloseBtn">&times;</button>
    </div>

    <nav class="nav-menu">
      <div class="nav-group expanded" data-group="ops">
        <button class="nav-group-btn" data-toggle="group">
          <span class="nav-group-left">
            <span class="nav-icon">⚙️</span>
            <span>Steps 8–10: Operations</span>
          </span>
          <span class="nav-arrow">&#9660;</span>
        </button>
        <div class="nav-sub-menu">
          <button class="nav-sub-item active" data-view="view-execution">
            <span class="nav-bullet">•</span>
            <span>9. Service Execution (URGENT/TO PASS)</span>
          </button>
          <button class="nav-sub-item" data-view="view-onboarding">
            <span class="nav-bullet">•</span>
            <span>8. Client Onboarding Checklist</span>
          </button>
          <button class="nav-sub-item" data-view="view-bir-sec">
            <span class="nav-bullet">•</span>
            <span>BIR LOA &amp; SEC Team Trackers</span>
          </button>
          <button class="nav-sub-item" data-view="view-quality">
            <span class="nav-bullet">•</span>
            <span>10. Team Leader Quality Review</span>
          </button>
        </div>
      </div>

      <div class="nav-group">
        <a class="nav-group-btn" href="../Bookkeeping_and_Tax_Compliance/login.php" style="text-decoration:none;">
          <span class="nav-group-left">
            <span class="nav-icon">➡️</span>
            <span>Next: Tax &amp; Delivery (Step 11)</span>
          </span>
        </a>
      </div>
    </nav>

    <div class="sidebar-footer">
      <div>KM Castillo &copy; <?=date('Y')?></div>
      <div style="color:#475569;margin-top:2px;">Standalone Operations System (Steps 8–10)</div>
    </div>
  </aside>

  <div class="main-wrapper">
    <header class="top-navbar">
      <div class="navbar-left">
        <button class="hamburger-btn" id="hamburgerBtn">
          <svg width="22" height="22" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M4 6h16M4 12h16M4 18h16"/></svg>
        </button>
        <div class="search-bar">
          <svg fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><circle cx="11" cy="11" r="8"/><path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-4.35-4.35"/></svg>
          <input type="text" id="globalSearch" placeholder="Search client, team, or tag (URGENT / TO PASS / PARK)...">
        </div>
      </div>
      <div class="navbar-right">
        <div class="user-identity-box">
          <div class="user-text-info">
            <span class="user-full-name"><?=htmlspecialchars($me['name'])?></span>
            <span class="user-employee-id"><?=htmlspecialchars($me['team'])?> (<?=htmlspecialchars($me['code'])?>)</span>
          </div>
          <div class="user-initials-avatar" style="background:#0d56a6;"><?=htmlspecialchars(kmc_initials($me['name']))?></div>
        </div>
        <a href="logout.php" style="color:var(--text-muted);text-decoration:none;margin-left:8px;" title="Sign out of Operations">
          <svg width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1"/></svg>
        </a>
      </div>
    </header>

    <main class="main-content">

      <?php if ($flash): ?>
        <div class="card" style="padding:14px 18px; margin-bottom:18px; background:#f0fdf4; border:1px solid #bbf7d0; color:#15803d; font-weight:600; font-size:13.5px;">
          ✅ <?=htmlspecialchars($flash)?>
        </div>
      <?php endif; ?>

      <?php kmc_render_notification_banner('onboarding'); ?>

      <!-- ======================================================== -->
      <!-- TAB 1: STEP 9 SERVICE EXECUTION & STEP 10 HANDOFF        -->
      <!-- ======================================================== -->
      <section class="view-section active" id="view-execution">
        <div class="greeting-bar">
          <div class="greeting-text">
            <h1>Steps 9–10: Service Execution &amp; Quality Review Board</h1>
            <p>Perform Bookkeeping, Tax Compliance, Payroll, Registration, LOA Handling &amp; AFS Audit. Tag tasks (<b>URGENT</b> / <b>TO PASS</b> / <b>PARK</b>) and approve Quality Review to notify Step 11.</p>
          </div>
        </div>

        <div class="table-card">
          <div class="table-card-header">
            <span class="table-card-title">5 Core Teams Execution Queue (Connected from Billing Step 7 &rarr; Notifies Tax Step 11)</span>
            <span class="operational-status-badge">Key Control #3: Follow Team SOPs &amp; Deadlines</span>
          </div>
          <div class="table-wrapper">
            <table class="enterprise-table">
              <thead>
                <tr>
                  <th>ENGAGEMENT ID</th>
                  <th>CLIENT NAME</th>
                  <th>SERVICE &amp; ASSIGNED TEAM</th>
                  <th>PRIORITY TAG</th>
                  <th>CURRENT WORKFLOW STEP</th>
                  <th>STEP 9 TAG &amp; STEP 10 QC APPROVAL (NOTIFY STEP 11)</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($state['pipeline'] as $p):
                  if ((int)$p['current_step'] < 8) continue;
                  $tag = $p['priority_tag'] ?? 'TO PASS';
                  $tagStyle = $tag==='URGENT' ? 'background:#fee2e2;color:#b91c1c;' : ($tag==='TO PASS' ? 'background:#e0f2fe;color:#0369a1;' : 'background:#f1f5f9;color:#475569;');
                ?>
                  <tr>
                    <td><b class="client-id-link"><?=htmlspecialchars($p['id'])?></b></td>
                    <td class="client-name-bold"><?=htmlspecialchars($p['client'])?></td>
                    <td><?=htmlspecialchars($p['service'])?><br><small style="color:var(--text-muted);"><?=htmlspecialchars($p['assigned_team'])?></small></td>
                    <td><span class="health-pill" style="<?=$tagStyle?>"><?=htmlspecialchars($tag)?></span></td>
                    <td><span class="health-pill <?=$p['current_step']>=11?'healthy':'review'?>"><?=htmlspecialchars($p['status_label'])?></span></td>
                    <td>
                      <?php if ((int)$p['current_step'] < 11): ?>
                        <div style="display:flex; gap:6px; align-items:center; flex-wrap:wrap;">
                          <form method="post" style="margin:0; display:flex; gap:4px; align-items:center;">
                            <input type="hidden" name="wf_action" value="submit_quality_review">
                            <input type="hidden" name="eng_id" value="<?=htmlspecialchars($p['id'])?>">
                            <select name="priority_tag" style="padding:5px 8px;border:1px solid var(--border);border-radius:6px;font-size:11.5px;">
                              <option value="URGENT" <?=$tag==='URGENT'?'selected':''?>>URGENT</option>
                              <option value="TO PASS" <?=$tag==='TO PASS'?'selected':''?>>TO PASS</option>
                              <option value="PARK" <?=$tag==='PARK'?'selected':''?>>PARK</option>
                            </select>
                            <button type="submit" class="btn-secondary" style="padding:5px 10px;font-size:11.5px;">Tag for QC</button>
                          </form>
                          <form method="post" style="margin:0;">
                            <input type="hidden" name="wf_action" value="approve_quality_review">
                            <input type="hidden" name="eng_id" value="<?=htmlspecialchars($p['id'])?>">
                            <button type="submit" class="btn-primary" style="padding:6px 10px;font-size:11.5px;">🔔 Approve QC &amp; Notify Tax (Step 11)</button>
                          </form>
                        </div>
                      <?php else: ?>
                        <span style="font-size:12px;color:var(--green);font-weight:700;">&#10003; QC Approved &amp; Notified Tax (Step <?=$p['current_step']?>)</span>
                      <?php endif; ?>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>
      </section>

      <!-- ======================================================== -->
      <!-- TAB 2: STEP 8 CLIENT ONBOARDING CHECKLIST                -->
      <!-- ======================================================== -->
      <section class="view-section" id="view-onboarding">
        <div class="client-portfolio-header">
          <h1>Step 8: Client Onboarding Setup Checklist</h1>
          <p>Mandatory 4-point onboarding protocol once Collection confirms payment clearance.</p>
        </div>
        <div class="card" style="padding:20px;">
          <div class="gov-list">
            <div class="gov-item"><div><b>1. Create Client Folder (Google Drive)</b><br><small style="color:var(--text-muted);">Standardized K.M. Castillo folder hierarchy provisioned</small></div><span class="health-pill healthy">Verified</span></div>
            <div class="gov-item"><div><b>2. Set Up Client Group Chat (GC) per Team</b><br><small style="color:var(--text-muted);">Dedicated Viber / Messenger GC with assigned Team Leader &amp; Members</small></div><span class="health-pill healthy">Verified</span></div>
            <div class="gov-item"><div><b>3. Request &amp; Secure Complete Client Documents</b><br><small style="color:var(--text-muted);">BIR COR (2303), SEC Articles/GIS, Mayor's Permit, Books of Accounts, Prior Returns</small></div><span class="health-pill healthy">Verified</span></div>
            <div class="gov-item"><div><b>4. Discuss Initial Requirements &amp; Timeline with Client</b><br><small style="color:var(--text-muted);">Coordinated with Kayla (Meeting &amp; Scheduling System)</small></div><span class="health-pill healthy">Verified</span></div>
          </div>
        </div>
      </section>

      <!-- ======================================================== -->
      <!-- TAB 3: SPECIALIZED TRACKERS — BIR LOA & SEC TEAM         -->
      <!-- ======================================================== -->
      <section class="view-section" id="view-bir-sec">
        <div class="client-portfolio-header">
          <h1>BIR LOA Team (Lawrence &amp; Charly) &amp; SEC Team (Jash &amp; Beyonce)</h1>
          <p>Specialized case management for BIR Letter of Authority defense and SEC corporate filings.</p>
        </div>

        <div class="dashboard-grid-2col">
          <div class="table-card" style="border-top:4px solid #167c9c;">
            <div class="table-card-header"><span class="table-card-title">📁 BIR LOA Team Tracker (Lawrence &amp; Charly)</span></div>
            <div class="table-wrapper">
              <table class="enterprise-table">
                <thead><tr><th>Client</th><th>Case Type</th><th>Stage / Action</th><th>Deadline</th></tr></thead>
                <tbody>
                  <tr><td><b>MetroBuild Construction</b></td><td>2024 VAT LOA</td><td>Prepare Reconciliation &amp; Response</td><td><span class="health-pill review">Nov 25, 2026</span></td></tr>
                  <tr><td><b>Golden Summit Dist.</b></td><td>PAN / FAN Defense</td><td>Submit Protest &amp; Supporting Schedules</td><td><span class="health-pill healthy">Filed on Time</span></td></tr>
                </tbody>
              </table>
            </div>
          </div>

          <div class="table-card" style="border-top:4px solid #1e3a8a;">
            <div class="table-card-header"><span class="table-card-title">🏛️ SEC Team Tracker (Jash &amp; Beyonce)</span></div>
            <div class="table-wrapper">
              <table class="enterprise-table">
                <thead><tr><th>Client</th><th>SEC Filing</th><th>eSPARC / eFAST Status</th></tr></thead>
                <tbody>
                  <tr><td><b>CMR8 Trading Inc.</b></td><td>Annual GIS &amp; Amendment</td><td><span class="health-pill healthy">Ready for Step 11 eFAST</span></td></tr>
                  <tr><td><b>Lumiere Aesthetics</b></td><td>New SEC Incorporation</td><td><span class="health-pill review">Name Reservation Approved</span></td></tr>
                </tbody>
              </table>
            </div>
          </div>
        </div>
      </section>

      <!-- ======================================================== -->
      <!-- TAB 4: STEP 10 TEAM LEADER QUALITY REVIEW GATE           -->
      <!-- ======================================================== -->
      <section class="view-section" id="view-quality">
        <div class="client-portfolio-header">
          <h1>Step 10: Team Leader Quality Review Gate</h1>
          <p>6 Team Leaders (Angel, Joie, Moniks, Lawrence, Erika, Monica Castillo) cross-check accuracy, compliance, and complete support documents before Step 11 filing.</p>
        </div>
        <div class="card" style="padding:22px;">
          <b>Quality Review Control Protocol</b>
          <ul style="margin:10px 0 16px 20px;font-size:13px;color:var(--text-body);line-height:1.6;">
            <li>Team Leader reviews working papers and tax schedules for mathematical &amp; statutory accuracy.</li>
            <li>Cross-checks that all supporting attachments (2307s, official receipts, SLSP) are complete.</li>
            <li>Addresses comments and finalizes revisions before endorsing to Step 11 (Client Delivery &amp; Compliance).</li>
          </ul>
          <a href="../Bookkeeping_and_Tax_Compliance/login.php" class="btn-primary" style="text-decoration:none;">Open Step 11: Bookkeeping &amp; Tax Compliance System &rarr;</a>
        </div>
      </section>

    </main>
  </div>
</div>
<div class="sidebar-overlay" id="sidebarOverlay"></div>
<script src="assets/app.js"></script>
</body>
</html>
