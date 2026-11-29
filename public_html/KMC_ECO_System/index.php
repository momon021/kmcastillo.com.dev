<?php
declare(strict_types=1);
require_once __DIR__ . '/shared/workflow_actions.php';

$me = kmc_require_system_login('hub');
$flash = kmc_handle_workflow_post('hub', $me);
$state = kmc_get_state();
$catalog = kmc_systems_catalog();
$unread = kmc_get_unread_notifications('hub');

$systems = [
    [
        'key' => 'crm',
        'title' => '1. CRM, Marketing & Proposal Pipeline',
        'folder' => 'CRM_and_Proposal_Pipeline/login.php',
        'badge' => 'Steps 1 to 5 · Standalone Login',
        'color' => '#15803d',
        'icon' => '📢',
        'desc' => 'Receive client inquiries, prepare proposals/contracts, monitor status (Sent -> Review -> On Hold -> Engaged), and notify Billing (Step 6).'
    ],
    [
        'key' => 'billing',
        'title' => '2. Billing, SOA & Collection System',
        'folder' => 'Billing_SOA_and_Collection/login.php',
        'badge' => 'Steps 6 & 7 · Standalone Login',
        'color' => '#e06622',
        'icon' => '📋',
        'desc' => 'Receives engaged notifications from CRM. Issues SOAs, enforces the 50% DP Gatekeeper (or Owner Override), confirms payment, and notifies Onboarding (Step 8).'
    ],
    [
        'key' => 'onboarding',
        'title' => '3. Client Onboarding & Operations Workflow',
        'folder' => 'Client_Onboarding_and_Operations/login.php',
        'badge' => 'Steps 8 to 10 · Standalone Login',
        'color' => '#0d56a6',
        'icon' => '⚙️',
        'desc' => 'Receives payment clearance from Collection. Executes services across 5 Teams (URGENT / TO PASS / PARK), performs Quality Review (Step 10), and notifies Tax (Step 11).'
    ],
    [
        'key' => 'tax',
        'title' => '4. Bookkeeping & Tax Compliance Engine',
        'folder' => 'Bookkeeping_and_Tax_Compliance/login.php',
        'badge' => 'Step 11 · Standalone Login',
        'color' => '#167c9c',
        'icon' => '🏛️',
        'desc' => 'Receives Quality Review approval from Team Leaders. Submits BIR/SEC/LGU filings, dispatches client copies, and notifies Permanent Archiving (Step 12).'
    ],
    [
        'key' => 'archiving',
        'title' => '5. Permanent Archiving & Client Portal',
        'folder' => 'Permanent_Archiving_and_Client_Portal/login.php',
        'badge' => 'Step 12 · Standalone Login',
        'color' => '#854d27',
        'icon' => '🗃️',
        'desc' => 'Receives filed deliverables from Step 11. Organizes Google Drive & physical Permanent Files (Ace & JP) and notifies Executive Management upon completion.'
    ],
    [
        'key' => 'scheduling',
        'title' => '6. Meeting & Scheduling System',
        'folder' => 'Meeting_and_Scheduling_System/login.php',
        'badge' => 'Scheduling Team (Kayla) · Standalone Login',
        'color' => '#582c43',
        'icon' => '📅',
        'desc' => 'Receives onboarding & hearing triggers. Coordinates client visits, BIR RDO hearings, internal syncs, and automated reminders.'
    ],
    [
        'key' => 'hris',
        'title' => '7. Human Resources Information System (HRIS)',
        'folder' => 'Human Resources Information System/login.php',
        'badge' => 'Internal People Ops · Standalone Login',
        'color' => '#0284c7',
        'icon' => '👥',
        'desc' => 'Employee 201 files, DTR & geofencing, leave/OT balances, digital payslips, and official 20-personnel Organizational Chart.'
    ],
    [
        'key' => 'inventory',
        'title' => '8. Multi-Branch Inventory & POS System',
        'folder' => '../Inventory System/Tire_Inventory/login.php',
        'badge' => 'Multi-Company POS · Standalone Login',
        'color' => '#1b2c47',
        'icon' => '📦',
        'desc' => 'Multi-company & multi-branch inventory, stock transfers, POS cashiering, Android APK, and Windows Desktop EXE.'
    ],
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Owner Access Control &amp; Ecosystem Hub | KM Castillo ECOSYSTEM</title>
  <link rel="stylesheet" href="Human Resources Information System/assets/style.css">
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
      <div class="nav-group expanded" data-group="hub">
        <button class="nav-group-btn" data-toggle="group">
          <span class="nav-group-left">
            <span class="nav-icon">👑</span>
            <span>Owner / Admin Command</span>
          </span>
          <span class="nav-arrow">&#9660;</span>
        </button>
        <div class="nav-sub-menu">
          <button class="nav-sub-item active" data-view="view-access-control">
            <span class="nav-bullet">•</span>
            <span>Staff System Access Control</span>
          </button>
          <button class="nav-sub-item" data-view="view-pipeline-flow">
            <span class="nav-bullet">•</span>
            <span>Live 12-Step Connected Flow</span>
          </button>
          <button class="nav-sub-item" data-view="view-launcher">
            <span class="nav-bullet">•</span>
            <span>All 8 Standalone Systems</span>
          </button>
          <button class="nav-sub-item" data-view="view-benchmark">
            <span class="nav-bullet">•</span>
            <span>SaaS Subscription Benchmark</span>
          </button>
          <a class="nav-sub-item" href="hostinger_setup.php" style="text-decoration:none;color:inherit;">
            <span class="nav-bullet">•</span>
            <span>Hostinger DB &amp; SMTP Setup</span>
          </a>
        </div>
      </div>
    </nav>

    <div class="sidebar-footer">
      <div>KM Castillo &copy; <?=date('Y')?></div>
      <div style="color:#475569;margin-top:2px;">Owner Access Control Center</div>
    </div>
  </aside>

  <div class="main-wrapper">
    <header class="top-navbar">
      <div class="navbar-left">
        <button class="hamburger-btn" id="hamburgerBtn">
          <svg width="22" height="22" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M4 6h16M4 12h16M4 18h16"/></svg>
        </button>
        <b style="font-size:14.5px;color:var(--text-dark);">OWNER / ADMIN ACCESS CONTROL &amp; 12-STEP ECOSYSTEM BUS</b>
      </div>
      <div class="navbar-right">
        <div class="user-identity-box">
          <div class="user-text-info">
            <span class="user-full-name"><?=htmlspecialchars($me['name'])?></span>
            <span class="user-employee-id"><?=htmlspecialchars($me['designation'])?> (<?=htmlspecialchars($me['code'])?>)</span>
          </div>
          <div class="user-initials-avatar" style="background:#0b1a30;"><?=htmlspecialchars(kmc_initials($me['name']))?></div>
        </div>
        <a href="logout.php" style="color:var(--text-muted);text-decoration:none;margin-left:8px;" title="Sign out of Hub">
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

      <?php kmc_render_notification_banner('hub'); ?>

      <!-- ======================================================== -->
      <!-- VIEW 1: STAFF SYSTEM ACCESS CONTROL MATRIX (OWNER/ADMIN) -->
      <!-- ======================================================== -->
      <section class="view-section active" id="view-access-control">
        <div class="greeting-bar">
          <div class="greeting-text">
            <h1>Staff Credentials &amp; System Access Control Matrix</h1>
            <p>Control exactly which standalone systems each of the 20 K.M. Castillo personnel can log into using their given credentials.</p>
          </div>
        </div>

        <!-- Create New Staff Account Form -->
        <details class="card" style="padding:16px 20px; margin-bottom:20px;">
          <summary style="cursor:pointer; font-weight:700; font-size:14px; color:var(--blue);">+ Add New Staff Account &amp; Assign Allowed Systems</summary>
          <form method="post" style="margin-top:14px;">
            <input type="hidden" name="wf_action" value="add_staff">
            <div class="form-grid-2col">
              <div class="form-field"><label>Staff Full Name</label><input required name="name" placeholder="e.g. Carlo Mendoza"></div>
              <div class="form-field"><label>Email Address (Login ID)</label><input required type="email" name="email" placeholder="carlo@kmcastillo.com"></div>
              <div class="form-field"><label>Assigned Team</label><input required name="team" placeholder="e.g. Team Angel / Marketing"></div>
              <div class="form-field"><label>Initial Password</label><input required name="password" value="password123"></div>
            </div>
            <div style="margin:12px 0; font-size:12.5px;">
              <b style="display:block; margin-bottom:6px;">Grant Access to Systems:</b>
              <div style="display:flex; flex-wrap:wrap; gap:14px;">
                <?php foreach (['hris'=>'HRIS', 'crm'=>'CRM (Steps 1–5)', 'billing'=>'Billing & Collection (Steps 6–7)', 'onboarding'=>'Onboarding & Ops (Steps 8–10)', 'tax'=>'Tax & Bookkeeping (Step 11)', 'archiving'=>'Archiving (Step 12)', 'scheduling'=>'Scheduling'] as $k => $lbl): ?>
                  <label style="display:inline-flex; align-items:center; gap:5px;"><input type="checkbox" name="allowed_systems[]" value="<?=$k?>" <?=$k==='hris'?'checked':''?>> <?=$lbl?></label>
                <?php endforeach; ?>
              </div>
            </div>
            <button type="submit" class="btn-primary">Create Staff Account</button>
          </form>
        </details>

        <div class="table-card">
          <div class="table-card-header">
            <span class="table-card-title">20 K.M. Castillo Personnel — Standalone System Login Permissions</span>
            <span class="operational-status-badge">Default Password: password123 (Customizable per Staff)</span>
          </div>
          <div class="table-wrapper">
            <table class="enterprise-table">
              <thead>
                <tr>
                  <th>STAFF &amp; TEAM</th>
                  <th>LOGIN EMAIL &amp; ID</th>
                  <th>ALLOWED STANDALONE SYSTEMS (CHECK TO GRANT ACCESS)</th>
                  <th>SET NEW PASSWORD</th>
                  <th>SAVE</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($state['staff'] as $st):
                  $allowed = $st['allowed_systems'] ?? [];
                  $isOwner = ($st['role'] === 'owner');
                ?>
                  <tr>
                    <form method="post">
                      <input type="hidden" name="wf_action" value="update_staff_access">
                      <input type="hidden" name="staff_id" value="<?=(int)$st['id']?>">
                      <td>
                        <b><?=htmlspecialchars($st['name'])?></b>
                        <span class="tier-pill <?=$isOwner?'enterprise':'standard'?>"><?=htmlspecialchars($st['designation'])?></span><br>
                        <small style="color:var(--text-muted);"><?=htmlspecialchars($st['team'])?></small>
                      </td>
                      <td>
                        <code style="font-size:12px;color:#0284c7;font-weight:700;"><?=htmlspecialchars($st['email'])?></code><br>
                        <small style="color:var(--text-muted);">ID: <?=htmlspecialchars($st['code'])?> · Pass: <code><?=htmlspecialchars($st['password_Plain'] ?? 'password123')?></code></small>
                      </td>
                      <td style="white-space:normal; min-width:380px;">
                        <div style="display:grid; grid-template-columns:repeat(4, auto); gap:6px 12px; font-size:11.5px;">
                          <?php foreach ([
                            'crm' => '1–5: CRM',
                            'billing' => '6–7: Billing',
                            'onboarding' => '8–10: Ops',
                            'tax' => '11: Tax/QBO',
                            'archiving' => '12: Archive',
                            'scheduling' => 'Scheduling',
                            'hris' => 'HRIS',
                            'hub' => 'Owner Hub'
                          ] as $sysKey => $sysLabel): ?>
                            <label style="display:inline-flex; align-items:center; gap:4px; cursor:pointer;">
                              <input type="checkbox" name="allowed_systems[]" value="<?=$sysKey?>" <?=in_array($sysKey, $allowed, true) || $isOwner ? 'checked' : ''?> <?=$isOwner ? 'disabled' : ''?>>
                              <span><?=$sysLabel?></span>
                            </label>
                          <?php endforeach; ?>
                        </div>
                      </td>
                      <td>
                        <input type="text" name="new_password" placeholder="New password..." style="padding:5px 8px; border:1px solid var(--border); border-radius:6px; font-size:12px; width:130px;">
                      </td>
                      <td>
                        <button type="submit" class="btn-primary" style="padding:6px 12px; font-size:12px;">Save Access</button>
                      </td>
                    </form>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>
      </section>

      <!-- ======================================================== -->
      <!-- VIEW 2: LIVE 12-STEP CONNECTED PIPELINE MONITOR          -->
      <!-- ======================================================== -->
      <section class="view-section" id="view-pipeline-flow">
        <div class="client-portfolio-header">
          <h1>Live 12-Step Process Flow Monitor (Cross-System Handoffs)</h1>
          <p>Real-time view of every client moving from Step 1 (CRM) &rarr; Step 6–7 (Billing/Collection) &rarr; Step 8–10 (Onboarding/Ops/Quality) &rarr; Step 11 (Tax) &rarr; Step 12 (Archiving).</p>
        </div>

        <div class="table-card">
          <div class="table-card-header">
            <span class="table-card-title">Connected Client Pipeline Across All Standalone Systems</span>
          </div>
          <div class="table-wrapper">
            <table class="enterprise-table">
              <thead>
                <tr>
                  <th>ENGAGEMENT ID</th>
                  <th>CLIENT NAME</th>
                  <th>SERVICE</th>
                  <th>FEE &amp; PAYMENT</th>
                  <th>ASSIGNED TEAM</th>
                  <th>CURRENT PROCESS STEP</th>
                  <th>LAST HANDOFF</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($state['pipeline'] as $p): ?>
                  <tr>
                    <td><b class="client-id-link"><?=htmlspecialchars($p['id'])?></b></td>
                    <td class="client-name-bold"><?=htmlspecialchars($p['client'])?></td>
                    <td><?=htmlspecialchars($p['service'])?></td>
                    <td>₱<?=number_format((float)$p['fee'], 2)?> <small style="color:var(--text-muted);">(Paid: ₱<?=number_format((float)$p['paid'], 2)?>)</small></td>
                    <td><?=htmlspecialchars($p['assigned_team'])?></td>
                    <td><span class="health-pill <?=$p['current_step']>=12?'healthy':'review'?>"><?=htmlspecialchars($p['status_label'])?></span></td>
                    <td><small style="color:var(--text-muted);"><?=htmlspecialchars($p['updated_at'])?></small></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>
      </section>

      <!-- ======================================================== -->
      <!-- VIEW 3: ALL 8 STANDALONE SYSTEMS LAUNCHER                -->
      <!-- ======================================================== -->
      <section class="view-section" id="view-launcher">
        <div class="client-portfolio-header">
          <h1>Launch Standalone Ecosystem Systems</h1>
          <p>Each system has its own standalone login gate and communicates automatically with the next system in the 12-Step Process Flow.</p>
        </div>
        <div class="details-grid" style="grid-template-columns: repeat(auto-fit, minmax(320px, 1fr)); padding:0; gap:18px;">
          <?php foreach ($systems as $s):
            $unreadCnt = count(kmc_get_unread_notifications($s['key']));
          ?>
            <div class="card" style="padding:22px; border-top:4px solid <?=htmlspecialchars($s['color'])?>; display:flex; flex-direction:column; justify-content:space-between; gap:14px;">
              <div>
                <div style="display:flex; align-items:center; justify-content:space-between; gap:10px; margin-bottom:10px;">
                  <span style="font-size:26px;"><?=$s['icon']?></span>
                  <div style="display:flex; gap:6px; align-items:center;">
                    <?php if ($unreadCnt > 0): ?>
                      <span class="health-pill review" style="background:#fef3c7;color:#b45309;">🔔 <?=$unreadCnt?> New</span>
                    <?php endif; ?>
                    <span class="tier-pill standard" style="font-size:10.5px;"><?=htmlspecialchars($s['badge'])?></span>
                  </div>
                </div>
                <h3 style="font-size:16px; font-weight:800; color:var(--text-dark); margin-bottom:6px;"><?=htmlspecialchars($s['title'])?></h3>
                <p style="font-size:12.5px; color:var(--text-muted); line-height:1.45;"><?=htmlspecialchars($s['desc'])?></p>
              </div>
              <a href="<?=htmlspecialchars($s['folder'])?>" class="btn-primary" style="text-decoration:none; justify-content:center; background:<?=htmlspecialchars($s['color'])?>;">Open Standalone Login &rarr;</a>
            </div>
          <?php endforeach; ?>
        </div>
      </section>

      <!-- ======================================================== -->
      <!-- VIEW 4: SAAS SUBSCRIPTION & COMPETITOR BENCHMARK         -->
      <!-- ======================================================== -->
      <section class="view-section" id="view-benchmark">
        <div class="client-portfolio-header">
          <h1>KMC ECOSYSTEM &mdash; SaaS Subscription &amp; Competitor Pricing Benchmark</h1>
          <p>Official comparison of third-party inventory, accounting, and Philippine tax subscriptions vs. your all-in-one in-house KM Castillo ECOSYSTEM.</p>
        </div>

        <div class="table-card">
          <div class="table-card-header">
            <span class="table-card-title">Provider Rate in Pesos &amp; Feature Coverage inside KMC ECOSYSTEM</span>
            <span class="operational-status-badge">All 7 Platforms Replaced In-House</span>
          </div>
          <div class="table-wrapper">
            <table class="enterprise-table">
              <thead>
                <tr>
                  <th>PROVIDER</th>
                  <th>PUBLISHED RATE IN PESOS</th>
                  <th>WHAT THEY OFFER (BENCHMARK)</th>
                  <th>KMC ECOSYSTEM EQUIVALENT MODULE</th>
                </tr>
              </thead>
              <tbody>
                <tr>
                  <td><b>Loyverse</b></td>
                  <td><b>~₱1,500/store/month</b> (Advanced Inventory)<br><small style="color:var(--text-muted);">+ ~₱1,500/store/mo for Staff Permissions</small></td>
                  <td>Basic POS + Advanced stock transfers &amp; stock counts.</td>
                  <td><span class="health-pill healthy">&#10003; Built into Tire Inventory + QBO Stock Sync</span></td>
                </tr>
                <tr>
                  <td><b>StoreHub Philippines</b></td>
                  <td><b>₱2,249/month</b> Starter or<br><b>₱4,499/month</b> Advanced</td>
                  <td>POS with inventory, multi-location management &amp; stock transfers.</td>
                  <td><span class="health-pill healthy">&#10003; Built into Multi-Branch Inventory &amp; POS</span></td>
                </tr>
                <tr>
                  <td><b>Zoho Inventory</b></td>
                  <td><b>~₱1,740/month</b> Standard (2 locations, 3 users)<br><b>~₱4,740/month</b> Premium (4 locations, 5 users)</td>
                  <td>Dedicated multi-warehouse inventory software billed annually.</td>
                  <td><span class="health-pill healthy">&#10003; Built into Multi-Company Inventory Suite</span></td>
                </tr>
                <tr>
                  <td><b>Odoo</b></td>
                  <td><b>~₱2,940/user/month</b> introductory<br><b>~₱3,660/user/month</b> regular (Custom plan)</td>
                  <td>Multi-company ERP &amp; Inventory under Custom tier.</td>
                  <td><span class="health-pill healthy">&#10003; Multi-Company (Sun Maru, Marpe, CMR8) Included</span></td>
                </tr>
                <tr>
                  <td><b>QuickBooks Online Philippines</b></td>
                  <td><b>₱1,287/month</b> Simple Start<br><small style="color:var(--text-muted);">Inventory tracking requires higher <b>Plus</b> tier</small></td>
                  <td>Double-entry accounting, COA, Journal Entries, P&amp;L, Balance Sheet, Inventory Tracking.</td>
                  <td><span class="health-pill healthy">&#10003; Built into KMC QuickBooks Accountant Suite</span></td>
                </tr>
                <tr>
                  <td><b>Xero Philippines</b></td>
                  <td><b>~₱420</b> Lite &bull; <b>~₱1,740</b> Starter<br><b>~₱3,000</b> Standard &bull; <b>~₱4,500/mo</b> Premium</td>
                  <td>Cloud accounting software benchmark &amp; stock workflow add-ons.</td>
                  <td><span class="health-pill healthy">&#10003; Built into Bookkeeping &amp; Bank Reconciliation</span></td>
                </tr>
                <tr>
                  <td><b>JuanTax / Juan Accounting</b></td>
                  <td><b>₱2,000/month</b> per organization</td>
                  <td>Philippine BIR Tax Returns (2550Q, 0619E, 1601C, 1702Q, 2307) &amp; .DAT files.</td>
                  <td><span class="health-pill healthy">&#10003; Built into KMC JuanTax Form &amp; .DAT Engine</span></td>
                </tr>
                <tr style="background:#f0fdf4;">
                  <td><b style="color:#15803d;font-size:14px;">KM CASTILLO ECOSYSTEM</b></td>
                  <td><b style="color:#15803d;font-size:14px;">₱6,000/month Subscription</b><br><small style="color:#15803d;">(Covers Sun Maru, Marpe &amp; CMR8 + ₱10,000 One-Time Setup)</small></td>
                  <td><b>All-in-One</b>: Multi-Company POS &amp; Inventory + QuickBooks/Xero Ledger + JuanTax BIR Forms/.DAT + 12-Step CRM/Billing/Ops/Archiving + HRIS.</td>
                  <td><span class="health-pill healthy" style="background:#16a34a;color:#fff;">100% Complete In-House Ecosystem</span></td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>
      </section>

    </main>
  </div>
</div>
<div class="sidebar-overlay" id="sidebarOverlay"></div>
<script src="Human Resources Information System/assets/app.js"></script>
</body>
</html>
