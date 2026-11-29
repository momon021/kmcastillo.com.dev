<?php
declare(strict_types=1);
require_once __DIR__ . '/../shared/workflow_actions.php';

$me = kmc_require_system_login('archiving');
$flash = kmc_handle_workflow_post('archiving', $me);
$state = kmc_get_state();
$unread = kmc_get_unread_notifications('archiving');
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Permanent Archiving &amp; Client Portal (Step 12) | KM Castillo ECOSYSTEM</title>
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
      <div class="nav-group expanded" data-group="archive">
        <button class="nav-group-btn" data-toggle="group">
          <span class="nav-group-left">
            <span class="nav-icon">🗃️</span>
            <span>Step 12: Archiving &amp; Vault</span>
          </span>
          <span class="nav-arrow">&#9660;</span>
        </button>
        <div class="nav-sub-menu">
          <button class="nav-sub-item active" data-view="view-permanent">
            <span class="nav-bullet">•</span>
            <span>12. Client Permanent Files</span>
          </button>
          <button class="nav-sub-item" data-view="view-boxes">
            <span class="nav-bullet">•</span>
            <span>Physical Box &amp; Drive Index</span>
          </button>
          <button class="nav-sub-item" data-view="view-deliverables">
            <span class="nav-bullet">•</span>
            <span>8 Official Deliverables Vault</span>
          </button>
        </div>
      </div>

    </nav>

    <div class="sidebar-footer">
      <div>KM Castillo &copy; <?=date('Y')?></div>
      <div style="color:#475569;margin-top:2px;">Archiving Team: Ace &amp; JP (Step 12)</div>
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
          <input type="text" id="globalSearch" placeholder="Search permanent file, client, rack box, or deliverable...">
        </div>
      </div>
      <div class="navbar-right">
        <div class="user-identity-box">
          <div class="user-text-info">
            <span class="user-full-name"><?=htmlspecialchars($me['name'])?></span>
            <span class="user-employee-id"><?=htmlspecialchars($me['team'])?> (<?=htmlspecialchars($me['code'])?>)</span>
          </div>
          <div class="user-initials-avatar" style="background:#854d27;"><?=htmlspecialchars(kmc_initials($me['name']))?></div>
        </div>
        <a href="logout.php" style="color:var(--text-muted);text-decoration:none;margin-left:8px;" title="Sign out of Archiving">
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

      <?php kmc_render_notification_banner('archiving'); ?>

      <!-- ======================================================== -->
      <!-- TAB 1: STEP 12 CLIENT PERMANENT FILES QUEUE              -->
      <!-- ======================================================== -->
      <section class="view-section active" id="view-permanent">
        <div class="greeting-bar">
          <div class="greeting-text">
            <h1>Step 12: Client Permanent Files &amp; Archiving Queue</h1>
            <p>Archiving Team (Ace &amp; JP): Save final documents in client's Permanent Files, organize bookkeeping/tax files, and maintain proper file naming.</p>
          </div>
        </div>

        <div class="table-card">
          <div class="table-card-header">
            <span class="table-card-title">Step 12 Permanent File Archiving Queue (Connected from Step 11 Tax)</span>
            <span class="operational-status-badge">Key Control #4: Proper File Naming &amp; Documentation</span>
          </div>
          <div class="table-wrapper">
            <table class="enterprise-table">
              <thead>
                <tr>
                  <th>ENGAGEMENT ID</th>
                  <th>CLIENT NAME</th>
                  <th>FILED DELIVERABLES</th>
                  <th>GOOGLE DRIVE PERMANENT PATH</th>
                  <th>STATUS</th>
                  <th>STEP 12 FINAL ARCHIVE ACTION</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($state['pipeline'] as $p):
                  if ((int)$p['current_step'] < 12) continue;
                  $slug = preg_replace('/[^A-Za-z0-9]+/', '_', $p['client']);
                ?>
                  <tr>
                    <td><b class="client-id-link"><?=htmlspecialchars($p['id'])?></b></td>
                    <td class="client-name-bold"><?=htmlspecialchars($p['client'])?></td>
                    <td><?=htmlspecialchars($p['service'])?></td>
                    <td style="font-family:monospace;font-size:12px;">/KMC_Drive/<?=$p['id']?>_<?=$slug?>/Permanent_Files</td>
                    <td><span class="health-pill <?=$p['current_step']>=13?'healthy':'review'?>"><?=htmlspecialchars($p['status_label'])?></span></td>
                    <td>
                      <?php if ((int)$p['current_step'] === 12): ?>
                        <form method="post" style="margin:0;">
                          <input type="hidden" name="wf_action" value="complete_archiving">
                          <input type="hidden" name="eng_id" value="<?=htmlspecialchars($p['id'])?>">
                          <button type="submit" class="btn-primary" style="padding:6px 12px;font-size:12px;">🔔 Save to Permanent Files &amp; Complete 12-Step Cycle</button>
                        </form>
                      <?php else: ?>
                        <span style="font-size:12px;color:var(--green);font-weight:700;">&#10003; Permanently Archived (Cycle Complete)</span>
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
      <!-- TAB 2: PHYSICAL FILE & GOOGLE DRIVE REGISTRY             -->
      <!-- ======================================================== -->
      <section class="view-section" id="view-boxes">
        <div class="client-portfolio-header">
          <h1>Physical Archive Box &amp; Google Drive Permanent Folder Index</h1>
          <p>Managed by Ace &amp; JP: Physical file organization, Google Drive management, document scanning, and permanent file indexing.</p>
        </div>
        <div class="table-card">
          <div class="table-wrapper">
            <table class="enterprise-table">
              <thead><tr><th>Client</th><th>Physical Storage Rack / Box</th><th>Standard Naming Convention</th><th>Custodian</th><th>Status</th></tr></thead>
              <tbody>
                <tr><td><b>Sun Maru Enterprise</b></td><td>Rack A-01 · Box #12</td><td><code>2026-11_SUNMARU_2550Q_v1.pdf</code></td><td>Ace &amp; JP</td><td><span class="health-pill healthy">Scanned &amp; Indexed</span></td></tr>
                <tr><td><b>Apex Global Holdings</b></td><td>Rack B-01 · Box #22</td><td><code>2026-11_APEX_AFS_Stamped.pdf</code></td><td>Ace &amp; JP</td><td><span class="health-pill healthy">Scanned &amp; Indexed</span></td></tr>
                <tr><td><b>CMR8 Trading Inc.</b></td><td>Rack A-03 · Box #19</td><td><code>2026-11_CMR8_SEC_GIS_v1.pdf</code></td><td>Ace &amp; JP</td><td><span class="health-pill healthy">Scanned &amp; Indexed</span></td></tr>
              </tbody>
            </table>
          </div>
        </div>
      </section>

      <!-- ======================================================== -->
      <!-- TAB 3: THE 8 OFFICIAL K.M. CASTILLO DELIVERABLES VAULT   -->
      <!-- ======================================================== -->
      <section class="view-section" id="view-deliverables">
        <div class="client-portfolio-header">
          <h1>The 8 Official Output / Deliverables Vault</h1>
          <p>Complete and organized client files matching the Output / Deliverables specification of the Process Flow.</p>
        </div>
        <div class="details-grid">
          <div class="card" style="padding:18px;"><b>1. Signed Contract / Engagement</b><p style="font-size:12px;color:var(--text-muted);margin-top:4px;">Counter-signed client engagement agreements from Step 5.</p></div>
          <div class="card" style="padding:18px;"><b>2. SOA / Invoice</b><p style="font-size:12px;color:var(--text-muted);margin-top:4px;">Official Statements of Account &amp; payment confirmations from Step 6–7.</p></div>
          <div class="card" style="padding:18px;"><b>3. BIR / SEC / LGU Filings</b><p style="font-size:12px;color:var(--text-muted);margin-top:4px;">Stamped &amp; e-filed government confirmations from Step 11.</p></div>
          <div class="card" style="padding:18px;"><b>4. Bookkeeping Reports (QBO/KMC)</b><p style="font-size:12px;color:var(--text-muted);margin-top:4px;">General Ledger, Trial Balance, P&amp;L, and Balance Sheet.</p></div>
          <div class="card" style="padding:18px;"><b>5. Tax Compliance Returns</b><p style="font-size:12px;color:var(--text-muted);margin-top:4px;">2550Q, 1701Q/1702Q, 0619E, 1601EQ, 1601C, 2307.</p></div>
          <div class="card" style="padding:18px;"><b>6. Audited Financial Statements (AFS)</b><p style="font-size:12px;color:var(--text-muted);margin-top:4px;">Annual CPA-audited financial statements (if applicable).</p></div>
          <div class="card" style="padding:18px;"><b>7. Client Advisory / Consultation Reports</b><p style="font-size:12px;color:var(--text-muted);margin-top:4px;">Written tax planning, LOA defense memos, and advisory notes.</p></div>
          <div class="card" style="padding:18px;"><b>8. Complete &amp; Organized Client Files</b><p style="font-size:12px;color:var(--text-muted);margin-top:4px;">Permanent physical &amp; cloud dossier per client.</p></div>
        </div>
      </section>

    </main>
  </div>
</div>
<div class="sidebar-overlay" id="sidebarOverlay"></div>
<script src="assets/app.js"></script>
</body>
</html>
