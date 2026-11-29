<?php
declare(strict_types=1);
require_once __DIR__ . '/../shared/workflow_actions.php';

$me = kmc_require_system_login('scheduling');
$flash = kmc_handle_workflow_post('scheduling', $me);
$state = kmc_get_state();
$unread = kmc_get_unread_notifications('scheduling');

$meetings = [
    ['id'=>'MTG-401', 'title'=>'Client Onboarding Kickoff: Golden Horizon Retail', 'type'=>'Client Consultation', 'datetime'=>'Nov 18, 2026 · 10:00 AM', 'participants'=>'Kenneth Castillo, Angel, Client CEO', 'coord'=>'Kayla', 'status'=>'Confirmed & Reminder Sent'],
    ['id'=>'MTG-402', 'title'=>'BIR RDO 047 Informal Conference (LOA Case)', 'type'=>'External / Agency Visit', 'datetime'=>'Nov 19, 2026 · 2:00 PM', 'participants'=>'Lawrence, Charly, BIR Examiner', 'coord'=>'Kayla', 'status'=>'Confirmed & Docs Ready'],
    ['id'=>'MTG-403', 'title'=>'Weekly Team Leaders Operations Sync', 'type'=>'Internal Meeting', 'datetime'=>'Nov 20, 2026 · 9:00 AM', 'participants'=>'Kenneth, Monica, Angel, Joie, Moniks, Lawrence, Erika', 'coord'=>'Kayla', 'status'=>'Scheduled'],
    ['id'=>'MTG-404', 'title'=>'Year-End AFS & Tax Planning Review: Apex Global', 'type'=>'Client Visit', 'datetime'=>'Nov 23, 2026 · 1:30 PM', 'participants'=>'Monica Castillo, Steph, Kayla', 'coord'=>'Kayla', 'status'=>'Confirmation Sent'],
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Meeting &amp; Scheduling System | KM Castillo ECOSYSTEM</title>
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
      <div class="nav-group expanded" data-group="sched">
        <button class="nav-group-btn" data-toggle="group">
          <span class="nav-group-left">
            <span class="nav-icon">📅</span>
            <span>Meeting &amp; Scheduling</span>
          </span>
          <span class="nav-arrow">&#9660;</span>
        </button>
        <div class="nav-sub-menu">
          <button class="nav-sub-item active" data-view="view-calendar">
            <span class="nav-bullet">•</span>
            <span>Master Client &amp; Team Calendar</span>
          </button>
          <button class="nav-sub-item" data-view="view-hearings">
            <span class="nav-bullet">•</span>
            <span>BIR / SEC Hearings &amp; Visits</span>
          </button>
          <button class="nav-sub-item" data-view="view-reminders">
            <span class="nav-bullet">•</span>
            <span>Reminders &amp; Confirmations</span>
          </button>
        </div>
      </div>

    </nav>

    <div class="sidebar-footer">
      <div>KM Castillo &copy; <?=date('Y')?></div>
      <div style="color:#475569;margin-top:2px;">Meeting &amp; Scheduling Team: Kayla</div>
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
          <input type="text" id="globalSearch" placeholder="Search meeting, client visit, BIR hearing, or participant...">
        </div>
      </div>
      <div class="navbar-right">
        <div class="user-identity-box">
          <div class="user-text-info">
            <span class="user-full-name"><?=htmlspecialchars($me['name'])?></span>
            <span class="user-employee-id"><?=htmlspecialchars($me['team'])?> (<?=htmlspecialchars($me['code'])?>)</span>
          </div>
          <div class="user-initials-avatar" style="background:#582c83;"><?=htmlspecialchars(kmc_initials($me['name']))?></div>
        </div>
        <a href="logout.php" style="color:var(--text-muted);text-decoration:none;margin-left:8px;" title="Sign out of Scheduling">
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

      <?php kmc_render_notification_banner('scheduling'); ?>

      <!-- TAB 1: MASTER CALENDAR -->
      <section class="view-section active" id="view-calendar">
        <div class="greeting-bar">
          <div class="greeting-text">
            <h1>Master Client &amp; Team Calendar (Coordinator: Kayla)</h1>
            <p>Schedule client meetings and visits, coordinate internal and external meetings, and maintain team &amp; client calendars.</p>
          </div>
          <button class="btn-primary" onclick="alert('Schedule New Meeting / Visit: Select Client or Team, Date/Time, and Send Confirmation.')">+ Schedule Meeting / Visit</button>
        </div>

        <div class="table-card">
          <div class="table-card-header">
            <span class="table-card-title">Upcoming Client Visits, Onboarding Briefings &amp; Internal Syncs</span>
            <span class="operational-status-badge">Connected to Step 8 Onboarding</span>
          </div>
          <div class="table-wrapper">
            <table class="enterprise-table">
              <thead>
                <tr>
                  <th>MEETING ID</th>
                  <th>MEETING / VISIT SUBJECT</th>
                  <th>CATEGORY</th>
                  <th>DATE &amp; TIME</th>
                  <th>PARTICIPANTS</th>
                  <th>STATUS</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach($meetings as $m): ?>
                  <tr>
                    <td><b class="client-id-link"><?=htmlspecialchars($m['id'])?></b></td>
                    <td class="client-name-bold"><?=htmlspecialchars($m['title'])?></td>
                    <td><span class="tier-pill standard"><?=htmlspecialchars($m['type'])?></span></td>
                    <td><b><?=htmlspecialchars($m['datetime'])?></b></td>
                    <td><?=htmlspecialchars($m['participants'])?></td>
                    <td><span class="health-pill healthy"><?=htmlspecialchars($m['status'])?></span></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>
      </section>

      <!-- TAB 2: BIR / SEC HEARINGS -->
      <section class="view-section" id="view-hearings">
        <div class="client-portfolio-header">
          <h1>BIR LOA Hearings &amp; SEC Agency Appearances</h1>
          <p>Coordinate hearing dates and external agency visits for the BIR LOA Team (Lawrence &amp; Charly) and SEC Team (Jash &amp; Beyonce).</p>
        </div>
        <div class="card" style="padding:20px;">
          <div class="gov-list">
            <div class="gov-item"><div><b>BIR RDO 047 — MetroBuild Construction (2024 VAT LOA)</b><br><small style="color:var(--text-muted);">Assigned: Lawrence &amp; Charly · Nov 19, 2026 at 2:00 PM</small></div><span class="health-pill healthy">Confirmed</span></div>
            <div class="gov-item"><div><b>SEC Main Office — Corporate Amendment Filing</b><br><small style="color:var(--text-muted);">Assigned: Jash &amp; Beyonce · Nov 24, 2026 at 10:00 AM</small></div><span class="health-pill healthy">Scheduled</span></div>
          </div>
        </div>
      </section>

      <!-- TAB 3: REMINDERS & CONFIRMATIONS -->
      <section class="view-section" id="view-reminders">
        <div class="client-portfolio-header">
          <h1>Send Reminders &amp; Client Confirmations</h1>
          <p>Automated 24-hour and 2-hour reminders via Viber, Email, and SMS to prevent missed appointments.</p>
        </div>
        <div class="card" style="padding:22px;">
          <b>Dispatch Batch Reminders</b>
          <p style="font-size:13px; color:var(--text-muted); margin:6px 0 14px;">Send instant confirmation notices to all clients and KMC team leaders scheduled for this week.</p>
          <button class="btn-primary" onclick="alert('All client & team reminders dispatched via Viber and Email!')">Send All Reminders &amp; Confirmations</button>
        </div>
      </section>

    </main>
  </div>
</div>
<div class="sidebar-overlay" id="sidebarOverlay"></div>
<script src="assets/app.js"></script>
</body>
</html>
