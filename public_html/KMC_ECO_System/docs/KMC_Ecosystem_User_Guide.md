# KMC Ecosystem — Comprehensive User Guide (HRIS, Marketing & Payroll)

> [!NOTE]
> **System Scope:** `C:\xampp\htdocs\kmcastillo.com\public_html\KMC_ECO_System`  
> **Modules Covered:** Portal Hub (`portal_select.php`), **HRIS** (`Human Resources Information System`), **Marketing** (`CRM_and_Proposal_Pipeline`), and **Payroll** (`KMC_Payroll`)  
> **Database Backend:** Shared MySQL database `u893272946_kmc_eco_db` (local XAMPP fallback: `kmc_hris`)

---

## 1. System Overview & Ecosystem Architecture

The **KMC Ecosystem** connects Human Resources, Marketing/Proposals, and Enterprise Payroll onto a unified MySQL database and shared PHP session architecture. Instead of maintaining disconnected spreadsheets or separate logins, personnel records, overtime approvals, client proposals, and payroll computations flow across modules through shared tables and live synchronization hooks.

```mermaid
flowchart LR
    LOGIN["HRIS Login (login.php)"] --> PW["Forced Password Change (change_password.php)"]
    PW --> HUB["Portal Selector Hub (portal_select.php)"]
    HUB --> HRIS["Module 1: HRIS (Employees, 201 Files, OT, Announcements, Visits)"]
    HUB --> MKT["Module 2: Marketing (Inquiries, Proposals, Approvals, Turnover)"]
    HUB --> PAY["Module 3: Payroll (Register, Shared Profit, Statutory, BIR, Bank)"]
    HRIS -->|"Auto-Sync New Hires & Profiles (employees -> payroll_compensation)"| PAY
    HRIS -->|"Sync Approved OT Hours (overtime_requests -> payroll_run_items)"| PAY
    HRIS -->|"Sync Admin & Marketing Staff (employees -> User Management)"| MKT
    PAY -->|"Live Payslip History & PDF Links (payroll_runs -> Digital Payslips)"| HRIS
    MKT -->|"Engaged Client Turnover Package (kmc_state_store / ecosystem_state)"| OPS["Downstream: Billing SOA, Onboarding, Scheduling & QuickBooks"]
```

### Connected Data & Entry URLs (Localhost)

| Module | Directory | Local URL |
| :--- | :--- | :--- |
| **HRIS Login & SSO Hub** | `Human Resources Information System/` | `http://localhost/kmcastillo.com/public_html/KMC_ECO_System/Human%20Resources%20Information%20System/login.php` |
| **Portal Selector** | `Human Resources Information System/` | `http://localhost/kmcastillo.com/public_html/KMC_ECO_System/Human%20Resources%20Information%20System/portal_select.php` |
| **HRIS Portal** | `Human Resources Information System/` | `http://localhost/kmcastillo.com/public_html/KMC_ECO_System/Human%20Resources%20Information%20System/index.php` |
| **Marketing System** | `CRM_and_Proposal_Pipeline/` | `http://localhost/kmcastillo.com/public_html/KMC_ECO_System/CRM_and_Proposal_Pipeline/index.php` |
| **Payroll System** | `KMC_Payroll/` | `http://localhost/kmcastillo.com/public_html/KMC_ECO_System/KMC_Payroll/index.php` |

---

## 2. Access Levels & Role Capability Matrix ("Capability of Each Level")

### 2.1 Current Role Tiers vs. Target Enterprise Access Model

In the database `users.role` column, accounts carry one of three base roles (`admin`, `hr`, `employee`), combined with department/name rules (`is_marketing_team()`, `kmc_mkt_is_admin()`) for Marketing and Portal Selector visibility.

| Access Level | Ecosystem Tier Mapping | Representative Accounts (`u893272946_kmc_eco_db`) | Portal Selector Cards Visible |
| :--- | :--- | :--- | :--- |
| **Level 1: Owner / Admin / Developer** (`users.role = 'admin'`) | **Owner / Super Admin / Developer** (Full governance across Ecosystem) | Kenneth Castillo (`kenneth.castillo@kmcastillo.com`, `kenneth@kmcastillo.com`), Monica Castillo (`monica@kmcastillo.com`) | **4 Cards:** HRIS, Payroll, Marketing, Tire Inventory |
| **Level 2A: HR / Team Leader + Marketing** (`users.role = 'hr'` + Marketing match) | **Client Admin / Department Leader** | Angel (`angel@kmcastillo.com`) | **3 Cards:** HRIS, Payroll, Marketing |
| **Level 2B: HR / Team Leader (Non-Marketing)** (`users.role = 'hr'`) | **Client Admin / Operations Team Leader** | Joie (`joie@kmcastillo.com`), Erika (`erika@kmcastillo.com`), Moniks (`moniks@kmcastillo.com`), Lawrence (`lawrence@kmcastillo.com`) | **2 Cards:** HRIS, Payroll |
| **Level 3A: Marketing Specialist Staff** (`users.role = 'employee'` + Marketing Dept/Name) | **Staff (Marketing Specialist)** | Kayla (`kaylac.kmcastillo@gmail.com`), Beyonce, Sheila, plus any new Marketing hire (`is_marketing_team()`) | **2 Cards:** HRIS, Marketing |
| **Level 3B: Regular Staff** (`users.role = 'employee'`) | **Staff (Standard Employee)** | Charlie Ray Pascua (`charlieraypascua@gmail.com`), Christian, Rose, Jess, JP, Jash, Eli, Dom, Ace, Steph, Maria | **1 Card:** HRIS only |

> [!WARNING]
> **Critical Security Observation (Payroll RBAC Gap):** While `portal_select.php` and the Marketing sidebar hide Payroll links from `employee`-level users, `KMC_Payroll/index.php` and `KMC_Payroll/payslip_print.php` do **not** check `role` inside `kmc_payroll_require_login()`. Any authenticated HRIS employee who enters the direct Payroll URL can currently access Payroll or view another employee's `?emp=` printable payslip. See `./KMC_Ecosystem_Lifecycle_Gap_Analysis.md` for remediation details.

---

### 2.2 Detailed Capability Matrix by Module

#### A. Authentication & Portal Selector Capabilities

| Capability / Action | Admin (`admin`) | HR / Leader (`hr`) | Marketing Staff (`employee` + Mkt) | Regular Staff (`employee`) |
| :--- | :---: | :---: | :---: | :---: |
| Sign in via Email, Company Email, or Employee Code | Yes (`login.php` email input requires email format in HTML5 UI; Marketing/Payroll login accepts code too) | Same | Same | Same |
| Forced Password Change on 1st Login (`must_change_password=1`) | Yes | Yes | Yes | Yes |
| Self-Service Forgot / Reset Password (`forgot.php`, `reset.php`) | Yes | Yes | Yes | Yes |
| Single Sign-On to HRIS via Portal Selector | Yes | Yes | Yes | Yes |
| Single Sign-On to Marketing via Portal Selector | Yes | Only if `is_marketing_team()` (e.g., Angel) | Yes | Hidden |
| Single Sign-On to Payroll via Portal Selector | Yes | Yes | Hidden in UI | Hidden in UI |

#### B. HRIS Capabilities by Access Level

| HRIS Feature / Screen | Admin (`admin`) | HR / Leader (`hr`) | Staff (`employee`) | Notes / Code Behavior |
| :--- | :---: | :---: | :---: | :--- |
| Home Dashboard (`view-executive-overview`) | Yes | Yes | Yes | All see greeting, profile card & summary |
| Edit Own Personal Profile & Upload Photo (`Edit Profile`) | Yes | Yes | Yes (`$self` fields only) | HR/Admin can also edit employment/code/status fields (`$hr` fields); `role='employee'` cannot change Dept/Position/Status/Code (`api.php` lines 37–39) |
| View/Edit `Personal Information` & `Government IDs` (`Edit Information` / `Update IDs` buttons) | Yes (`is_admin`) | View Only | View Only | Subview buttons check `is_admin($u)`; Dashboard `Edit Profile` button works for all |
| Upload Documents to Own 201 File (`api.php?action=upload`) | Yes (for any employee) | Yes (for any employee) | API allows own ID; Upload form in `view-hr-dashboard` is HR/Admin only | HR/Admin uses `HR / Admin Dashboard` upload bar |
| Download 201 Documents (`download.php`) | Yes (any) | Yes (any) | Yes (own files only) | Enforced server-side |
| Publish Announcements (`announcement_api.php?action=create`) | Yes | Yes | No (Form hidden, API 403) | Employees only see feed & confirmation button |
| Track Announcement Read-Receipts (% Confirmed / Pending List) | Yes | Yes | No (Own status only) | Live query on `announcement_confirmations` |
| Confirm Announcement Read Receipt (`I have read this`) | Yes | Yes | Yes | Records timestamp per user |
| Geolocation Client Visit Time In / Out (`attendance_api.php`) | Yes | Yes | Yes | Uses GPS + municipality lookup (`resolve_municipality`) |
| Submit Overtime Request (`ot_api.php?action=submit_ot`) | Blocked (403, nav hidden) | Blocked (403, nav hidden) | **Yes** (`view-request-ot`) | Strictly `employee` role only; `is_hr()` receives HTTP 403 |
| Approve / Reject Overtime Requests | Backend API only (`ot_api.php?action=review_ot`) | Backend API only | No | **Gap:** No UI screen exists in HRIS to trigger `review_ot` |
| View Leave Management (`view-leave-balances`) | Static Mock UI | Static Mock UI | Static Mock UI | `+ File Leave Request` displays static JS `alert()` |
| View Own DB-Linked Digital Payslips (`view-digital-payslips`) | Yes + Payroll shortcut | Yes + Payroll shortcut | Yes | Reads `payroll_runs` & `payroll_run_items` |
| View `HR / Admin Dashboard` (`view-hr-dashboard`) | Yes | Yes | No | Master employee table, search, status filter |
| Onboard New Employee + Email Credentials (`create_employee`) | Yes | Yes | No (403) | Auto-syncs new hire into `KMC_Payroll` |
| Edit Other Employees (`Manage` button in HR Dashboard) | **Yes (`is_admin` only)** | **No** (Hidden) | No | Strictly gated to `is_admin($u)` (`index.php` line 1972) |
| Reset Employee Password (`Reset PW` button) | Yes | Yes | No (403) | Sets temp password & `must_change_password=1` |
| View Client Portfolio, Org Chart & Audit Trail Logs | Yes | Yes | No | Hidden under `ADMINISTRATION` section |

#### C. Marketing (`CRM_and_Proposal_Pipeline`) Capabilities by Access Level

| Marketing Feature / Action | Admin / Owner (`admin`, Kenneth, Monica) | Marketing Specialist (`is_marketing_team` Staff, e.g., Kayla, Beyonce, Sheila, Angel) | Non-Marketing Staff |
| :--- | :---: | :---: | :--- |
| Dashboard KPIs, Charts & 6-Stage Pipeline (`view-dashboard`) | Full | Full | Denied / Redirect unless Admin or Marketing |
| Record Client Inquiries & Auto-Route (`view-inquiries`) | Full | Full | N/A |
| Generate Proposals & Negotiated PF Overrides (`view-create-proposal`) | Full | Full (Negotiated PF flagged for Kenneth) | N/A |
| Add / Edit / Disable Scope Services on Create Proposal | Full | **Allowed (RBAC Gap `MKT-G1`)** — UI buttons visible & backend lacks `$isAdmin` check | N/A |
| Approve / Return for Revision / Reject Proposals (`Approval Center`) | **Yes (`$isAdmin` only)** | **Locked** (`🔒 Kenneth Castillo Only`, API rejects) | N/A |
| Email Approved Proposal to Client (`send_proposal_email`) | Unlocked after `Approved` | Unlocked after `Approved` (Blocked before approval) | N/A |
| Proposal Monitoring & Filters (`view-proposal-monitoring`) | Full | Full | N/A |
| Log Client Follow-ups & Status Changes (`view-followup-tracker`) | Full | Full | N/A |
| Client Documents Vault (`view-client-documents`) | View table (no download links) | View table (no download links) | N/A |
| Endorse & Acknowledge Operations Turnover (`view-operations-turnover`) | Full | Full (Specialists can endorse AND click Acknowledge) | N/A |
| View Marketing Reports (`view-marketing-reports`) | Full | Full | N/A |
| Edit Master PF Price List (`view-master-pf` -> `save_master_pf`) | **Yes (`$isAdmin` only)** | **Read-Only** (Editor hidden, Policy Banner shown, API blocks) | N/A |
| View HRIS-Connected User Management (`view-user-management`) | Full + HRIS Link | Full + HRIS Link | N/A |

#### D. Payroll (`KMC_Payroll`) Capabilities: Designed vs. Current Enforcement

| Payroll Feature / Action | Designed Authority | Actual Enforced Access in Current Code |
| :--- | :--- | :--- |
| Dashboard Summary, Reminders & Checklist | Admin & Payroll / HR Team | Open to any authenticated session entering `KMC_Payroll/index.php` (`Gap PAY-G1`) |
| Payroll Register Computation & Cutoff Creation (`create_cutoff_run`) | Admin & Payroll Team | Open if authenticated |
| Dynamic Pay Items & Shared Profit Pool Setup (`add_custom_item`, `update_custom_item`) | Admin & Payroll Team | Open if authenticated |
| DTR, Overtime, Holiday, Night Diff, Salary Increase Adjustments (`update_dtr`) | Admin & Payroll Team | Open if authenticated |
| Compensation Matrix, Bank & Tax Status Setup (`update_compensation`) | Admin & HR/Payroll | Open if authenticated |
| Loans & Cash Advances Enrollment (`add_loan`, `toggle_loan`) | Admin & Payroll Team | Open if authenticated |
| Approve & Mark Cutoff Disbursed (`disburse_payroll_run`) | Owner / Admin Only | **No role check** — any user clicking button can mark run Disbursed |
| Download Bank Advice CSV, Statutory CSV, BIR `.DAT` & Hostinger SQL | Admin & Payroll / Finance | Open via URL if logged into HRIS/Ecosystem |
| View Printable Individual Payslip (`payslip_print.php?period=...&emp=...`) | Employee (Own) / Admin & HR (All) | **No ownership check** — changing `?emp=` displays any staff payslip (`Gap PAY-G1b`) |

---

## 3. Module 1: Human Resources Information System (HRIS)

### 3.1 Employee & HR Lifecycle Diagram

```mermaid
flowchart TD
    S1["1. Admin/HR Onboards Employee (+ Add Employee)"] --> S2["2. System Creates users + employees + Syncs to Payroll"]
    S2 --> S3["3. Temp Password Issued & Welcome Email Archived/Sent"]
    S3 --> S4["4. 1st Login Forced Redirect (change_password.php)"]
    S4 --> S5["5. Portal Selector Hub & Profile / 201 Compliance (9 Docs)"]
    S5 --> S6["6. Daily Ops: Announcements, Client Visit GPS, OT Filing"]
    S6 --> S7["7. DB-Linked Payslips (view-digital-payslips -> payslip_print.php)"]
    S6 -.->|"Gap: Missing Leave DB & Daily Office DTR"| S6
    S6 -.->|"Gap: Missing HR OT Approval Screen in UI"| S7
    S7 -.->|"Gap: Missing Offboarding / Separation / Deactivation Cycle"| S8["8. Exit / Separation (Missing)"]
```

---

### 3.2 Complete Feature Reference (HRIS)

#### 1. Authentication, First-Login Password Enforcement & Recovery
- **Sign In (`login.php`):** Authenticates against `users` JOIN `employees` (`is_active = 1`) using `password_verify()`, with fallback to `ecosystem_state`. Updates `last_login_at`, writes a `login` audit log, and sets `kmc_auth_crm` + `kmc_auth_hris` if `is_marketing_team()`.
- **Forced First-Login Change (`change_password.php`):** When `must_change_password = 1`, `portal_select.php` and `index.php` block portal access until the user sets an 8+ character password verified by a real-time Password Assurance Checklist (length, letters+numbers complexity, match). Confirmation displays **"Your New Password is Active"** with a **"Proceed to My Portal →"** link.
- **Self-Service Recovery (`forgot.php`, `reset.php`):** Generates a 64-char SHA-256 hashed reset token valid for 30 minutes (`reset_expires_at = DATE_ADD(NOW(), INTERVAL 30 MINUTE)`). Dispatches HTML recovery email (SMTP or `mail()` + archive in `storage/sent_emails/`). On localhost/XAMPP, `forgot.php` also renders a **Local XAMPP Testing Link** box for instant verification.

#### 2. Executive Overview / Home Dashboard (`#view-executive-overview`)
- Displays dynamic time-of-day greeting (`Good morning/afternoon/evening`), live Manila clock (`#liveClock`), current date, Role pill (`Admin` / `HR` / `Employee`), Profile Card with uploaded photo (stored in `storage/` + backed up in `kmc_state_store`), employee code, date hired, and **Edit Profile** trigger.
- **Quick Access Grid:** 6 shortcut tiles (`My Profile`, `My 201 File`, `Government IDs`, `Leave Request`, `Attendance (DTR)`, `Payslips`).
- **My Government Information Card:** Displays SSS, PhilHealth, Pag-IBIG MID, and BIR TIN on file.
- **Home Widgets (`Recent Announcements` & `Upcoming Events` & 4 Top Metric Cards):** Currently render static summary cards (`10 days`, `100%`, `Complete`, `3 Completed`, plus Jan/Feb 2025 demo announcement/event notices). Live DB announcements reside in `#view-announcements-feed`.

#### 3. Profile Management (`#view-personal-info`, `#view-government-ids`, `#editDialog`)
- `GET/POST api.php?action=employee` loads and updates employee details plus profile photo (JPG/PNG/WEBP/GIF up to 5 MB).
- Role-separated field allowlist:
  - **Self-editable (`$self`):** `full_name`, `birthday`, `civil_status`, `address`, `phone`, `email`, `emergency_contact`, `emergency_phone`, `sss`, `philhealth`, `pag_ibig`, `tin`.
  - **HR/Admin-only (`$hr`):** `employee_code`, `date_hired`, `employment_status`, `position`, `department`, `supervisor`, `work_schedule`, `regularization_date`.
- Automatically triggers `kmc_payroll_load_store()` + `kmc_payroll_save_store()` to sync updates into Payroll.

#### 4. Digital 201 File (`#view-digital-201`) & Secure Downloads (`download.php`)
- Tracks **9 mandatory 201 compliance categories**:
  1. Resume and Employment Contract
  2. Government IDs
  3. NBI Clearance
  4. Diploma / Transcript
  5. Job Description
  6. Regularization Documents
  7. Training Certificates
  8. Performance Evaluations
  9. Other HR Documents
- Computes live completion percentage (`X% Verified`), shows `Uploaded` vs `Missing requirement` badges, and supports uploading PDF/JPG/PNG files up to 10 MB via `api.php?action=upload` (HR/Admin upload form in `#view-hr-dashboard`, or API self-upload).
- Downloads (`download.php?id=...`) stream files with `Cache-Control: private, no-store` strictly for the owning employee or HR/Admin, recording an audit log entry.

#### 5. Company Announcements & Awareness Tracking (`#view-announcements-feed`, `announcement_api.php`)
- **HR/Admin:** Can publish announcements with Title, Message, Priority (`normal`, `important`, `urgent`), and optional expiration timestamp. The UI displays real-time read-receipt analytics per announcement: `X of Y employees confirmed (Z%)` plus expandable lists of **Confirmed** (with timestamps) and **Pending** employees.
- **Employees:** See an unread badge counter in the top bell (`#notifBellBtn`) and sidebar, and click **`I have read this`** (`announcement_api.php?action=confirm`) to record acknowledgment in `announcement_confirmations`.

#### 6. Geolocation Client Visit Attendance (`#view-time-in-out`, `attendance_api.php`)
- Uses `navigator.geolocation.getCurrentPosition` (high accuracy, HTTPS or localhost required) + client reverse-geocoding (`bigdatacloud` / `nominatim`) + server-side Philippine municipality fallback (`resolve_municipality()` covering Bulacan, Metro Manila, Rizal, Cavite, Laguna, Pampanga, Bataan, Nueva Ecija, Tarlac, and regional hubs).
- Supports **`Time In`** (with optional client/purpose remarks, blocks duplicate open visits with HTTP 409) and **`Time Out`** (closes active visit, calculates location), saving coordinates, accuracy (`<= 5000 m`), and generating Google Maps links in the Client Visits table.

#### 7. Overtime (OT) Filing (`#view-request-ot`, `ot_api.php`)
- Visible in sidebar for non-HR/Admin employees (`!is_hr($u)`).
- Features stat cards (`TOTAL OT FILED`, `APPROVED OT`, `PENDING REVIEW`, `PAYROLL CYCLE`), quick hour pills (`+1.0 hr` to `+4.0 hrs`), Date, Hours (`0.5`–`24`), Start/End Time, Task Purpose / Client Engagement (`<= 500` chars), and **My Overtime (OT) History** table.
- Submissions insert into `overtime_requests` with status `Pending`. When reviewed via `ot_api.php?action=review_ot`, approved hours automatically synchronize into `KMC_Payroll` (note: HR approval screen is missing from HRIS UI — see Gap Analysis).

#### 8. DB-Linked Digital Payslips & Compensation Breakdown (`#view-digital-payslips`, `#view-bonus-allowance`)
- Queries `payroll_run_items` JOIN `payroll_runs` and `payroll_compensation` using code aliases (`KMC-MAC -> KMC-002`, `003 -> KMC-007`, `009 -> KMC-020`, `KMC-002 + Charlie -> KMC-015`) or email match.
- Lists cutoff period, pay date, semi-basic, gross, deductions, net pay, status, and **`View / Print PDF`** linking directly to `../KMC_Payroll/payslip_print.php?period=...&emp=...`.

#### 9. Administration Views (`is_hr()` / `is_admin()` Only)
- **HR / Admin Dashboard (`#view-hr-dashboard`):**
  - Search (`#hrSearchInput`) and status filter (`#hrStatusFilter`: `Active`, `Probationary`, `Regular`).
  - Upload 201 Document selector for any employee.
  - **`+ Add Employee Profile`** modal (`api.php?action=create_employee`): Creates `users` + `employees` transactionally, generates temporary password (`KMC-YYYY-XXXXXX`), optionally emails credentials + archives `.html` in `storage/sent_emails/`, auto-syncs to Payroll, and shows a copyable Created Credentials modal.
  - **`Manage`** button (`is_admin()` only) opens Edit Employee modal; **`Reset PW`** button (`is_hr()`) resets temporary password via `api.php?action=reset_employee_password` with `must_change_password = 1`.
- **Client Portfolio (`#view-client-accounts`), SLA Tracking (`#view-sla-tracking`), Subscribed Modules (`#view-subscribed-modules`):** Displays the 20 enterprise client accounts, SLA metrics, and active module subscriptions (currently populated from PHP/HTML datasets).
- **Organization Chart (`#view-org-chart`):** Displays KMC Organizational Chart (Owners Kenneth & Monica Castillo, Core Teams Angel, Joie, Monja, Erika, MAC, Functional Sub-Teams, plus live DB employee roster).
- **User Access & Security (`#view-user-security`):** Displays RBAC tier cards and live **Security & Activity Audit Logs** (`activity_logs` joined to actor emails — showing `login`, `logout`, `created`, `updated`, `uploaded`, `downloaded`, `published`, `acknowledged`, `request_ot`, `password_changed`, `admin_password_reset`).

#### 10. Static / Placeholder UI Screens (Not Yet DB-Backed)
- `Leave Management` (`#view-leave-balances`): Hardcoded balances (`5.0` VL / `5.0` SL / `3.0` EL — banner says `10.0 days`), static 2025 history, static 2026 holidays, mock `alert()` on `+ File Leave Request`.
- `Overtime (OT) Filing` (`#view-overtime-filing`): Duplicate legacy static mock view (hidden in nav; active flow uses `#view-request-ot`).
- `Document Vault` (`#view-document-vault`) & `Training & Certifications` (`#view-trainings-certs`): Static placeholder cards triggering JS `alert()`.

---

### 3.3 Core Step-by-Step Scenarios (HRIS)

1. **Scenario H1 — Onboarding a New Employee & Cross-Module Sync (Admin/HR):**
   - Sign in as Admin/HR → Click **Access HRIS** → Open **HR / Admin Dashboard** → Click **`+ Add Employee Profile`** → Fill Code, Name, Email, Department (set `Marketing` if granting Marketing Portal SSO), Position, Status, keep email & first-login password change checked → Submit.
   - Copy temporary password from the **Employee Profile Created** confirmation modal (or retrieve archived email in `storage/sent_emails/`).
   - Verify the new employee automatically appears in Payroll (`view-compensation-matrix` + unread HRIS alert) and in Marketing `User Management`.
2. **Scenario H2 — First-Time Employee Login & Forced Password Change:**
   - Open `login.php` → Sign in with email and temporary password → System redirects to `change_password.php` → Enter new 8+ character alphanumeric password twice until Password Assurance Checklist shows all 3 green checkmarks → Click **`Confirm & Save New Password`** → Click **`Proceed to My Portal →`**.
3. **Scenario H3 — Publishing & Tracking a Company Announcement (HR + Employee):**
   - HR/Admin opens **Announcements** → Enters Title, Priority (`Important` or `Urgent`), Message, optional expiry → Clicks **`Publish to all employees`**.
   - Employees see badge count on Bell & Sidebar → Open **Announcements** → Click **`I have read this`** → HR/Admin expands **`View confirmed and not-confirmed employees`** to track read-receipt compliance `%`.
4. **Scenario H4 — Submitting Overtime & Viewing Payslips (Regular Employee):**
   - Sign in as regular `employee` → Portal Selector shows **HRIS** only → Open **Request for OT** → Select Date, Hours (`2.0`), Time (`17:30`–`19:30`), Purpose → Click **`Submit OT Request`** (saved as `Pending`).
   - Open **Payslips** → Click **`View / Print PDF`** on any cutoff period to print/save PDF payslip.
5. **Scenario H5 — Password Recovery (Admin Reset vs. Self-Service):**
   - *Admin Reset:* **HR / Admin Dashboard** → Click **`Reset PW`** on employee row → Optionally leave blank for auto-generated password → Submit & share/email temporary password.
   - *Self-Service:* On `login.php`, click **`Forgot your password?`** → Enter email or Employee Code → Open recovery link (valid 30 min) via email (or Local XAMPP Testing Link) → Confirm new password on `reset.php`.

---

## 4. Module 2: Marketing (`CRM_and_Proposal_Pipeline`)

### 4.1 Marketing-to-Operations Lifecycle Diagram

```mermaid
flowchart TD
    M1["1. Record Client Inquiry (4 Sources + COR 2303 + Docs)"] --> M2["2. Auto-Route to Specialist (Angel/Sheila/Beyonce/Kayla)"]
    M2 --> M3["3. Create Proposal (Master PF List + Negotiated Override)"]
    M3 -->|"Status: For Approval / Email Locked"| M4["4. Owner Approval Center (Kenneth Castillo)"]
    M4 -->|"Revise"| M3
    M4 -->|"Reject / Declined"| END_DEC["Proposal Declined / Closed"]
    M4 -->|"Approve"| M5["5. Email Client Unlocked (SMTP Dispatch -> Sent + 3-Day Follow-up)"]
    M5 --> M6["6. Follow-up Tracker (For Follow-up / Pending Docs -> Engaged)"]
    M6 -->|"If PF or Scope Edited"| M4
    M6 -->|"Engaged"| M7["7. Endorse Operations Turnover (TOV-YYYY-NNN)"]
    M7 --> M8["8. Auto-Sync to Billing SOA, Onboarding, Scheduling & QuickBooks"]
    M8 --> M9["9. Operations Acknowledges Receipt"]
```

---

### 4.2 Complete Feature Reference (Marketing — All 11 Tabs + PDF Generator)

| Tab ID | Tab Name | Core Capabilities & Business Rules |
| :--- | :--- | :--- |
| `view-dashboard` | **Dashboard** | Live 5 KPI cards (`Total Proposals`, `For My Approval`, `Proposals Sent`, `Engaged Clients` with conversion rate `%`, `Total Quotation Value`); **Chart.js Donut** grouped by the 3 Official Natures (`Tax Department`, `Monthly`, `Audit`); clickable **6-Stage Proposal Pipeline** (`Draft / For Revision`, `For Approval`, `Approved / Sent`, `For Follow-up`, `Engaged`, `Declined / Closed`); **Monthly Proposal Trend** bar chart with `Proposals` vs `Value (₱)` toggle; **Recent Proposals** (`5` latest) & **Follow-up Action Items** (`5` latest). Live-merges historical records from `proposals_raw.csv`. |
| `view-inquiries` | **Client Inquiries** | Records inquiries from **4 sources**: `Walk-in (Office Visit)`, `Existing Client (Additional Service)`, `Client Referral`, `Facebook Page / Social Media`. Accepts BIR Form 2303 COR & SEC/Supporting Docs uploads (`CRM_and_Proposal_Pipeline/uploads/`, max/sanitized filename; defaults to `COR_2303_<Company>.pdf` if omitted). Auto-routes by Contract Type:<br>• `Audit Contract` → **Angel** (`Audit`)<br>• `Monthly Retainers Contract` → **Sheila** (`Monthly`)<br>• `SEC Proposal` → **Beyonce** (`Tax Department`)<br>• `Tax Department Proposal` → **Kayla** (`Tax Department`)<br>Each row has a **`⚡ Auto-Generate Proposal`** one-click launcher. |
| `view-create-proposal` | **Create Proposal** | Selects Client, Nature (1/2/3), Contract Type, HRIS-linked Marketing Specialist, and multi-selects services from the Master PF catalog (**234 active + 1 disabled** services synced in DB). Live search + nature filter pills + **`+ Add` / `Edit` / `Disable`** scope modals. Automatically sums `Standard PF`, accepts `Special / Negotiated PF Override`, and supports editing an existing proposal (automatically resets status to `For Approval` for Kenneth reapproval). |
| `view-approval-center` | **Approval Center** | Owner governance gate (`Kenneth Castillo` / Admin only). Pending filter badge shows count awaiting approval. **Approve**, **Revise**, and **Reject** buttons (`admin_decision`) are enabled only when `$isAdmin === true`; non-admin specialists see `🔒 Kenneth Castillo Only`. **`✉️ Email Client`** remains locked (`🔒 Email Locked`) until status becomes `Approved`, `Sent`, or `For Follow-up`. Dispatching email sends HTML quotation via SMTP (`smtp_mailer.php`), sets status to `Sent`, and auto-queues a Follow-up item due in `+3 days`. |
| `view-proposal-monitoring` | **Proposal Monitoring** | Master searchable registry of all proposals (live + CSV historical) filterable by Nature pills (`All`, `1. Audit`, `2. Tax Dept / LOA & SEC`, `3. Monthly`), Year filter (`All Years`, `2026 Only`, `2025 Only`), top search bar, or Dashboard chart/pipeline clicks. Links directly to Printable Contract PDF. |
| `view-followup-tracker` | **Follow-up Tracker** | Logs client responses (`client_response`), reassigns specialist, sets next follow-up date, and transitions proposal + follow-up status between `For Follow-up`, `Pending Docs`, `Engaged`, and `Declined`. |
| `view-client-documents` | **Client Documents** | Consolidated register of Client TIN, RDO, COR filename, Supporting Docs filename, and assigned specialist. *(Current limitation: displays filenames as text badges without download links.)* |
| `view-operations-turnover` | **Operations Turnover** | Packages Engaged proposal (`TOV-2026-NNN`), COR, supporting docs, Agreed PF, and Scope of Work to an Operations Team (`Team Angel`, `Team Joie / SEC`, `Team Monja / BIR LOA`, `Team Erika`, `Team MAC`). Simultaneously:<br>1. Appends live engagement to Step 6 of `ecosystem_state.json` / `kmc_pipeline`.<br>2. Sends cross-system notifications to **Billing**, **Onboarding**, and **Scheduling**.<br>3. Auto-seeds a client ledger in **QuickBooks Bookkeeping** (`qbo_engine.php`).<br>Operations teams click **`✔ Acknowledge Receipt`** to record timestamped sign-off. Also includes quick links to Billing SOA and Onboarding portals. |
| `view-marketing-reports` | **Marketing Reports** | Live scorecard per Specialist (`Angel`, `Sheila`, `Kayla`, `Beyonce` + any HRIS specialist who prepared a proposal): Employee Code, Contract Focus, Nature, Proposals Prepared, Total Quotation Value, and Engaged Count. |
| `view-master-pf` | **Master PF & Services** | Admin-only form (`$isAdmin`) to add/update Master Price List codes, Natures, Sub-Types, Default Specialists, Standard PF rates, and Scope descriptions. Non-admins see a read-only policy notice above the Master Price List table. |
| `view-user-management` | **User Management** | Live query (`kmc_mkt_hris_staff()`) against HRIS `employees` + `users` displaying all active personnel (`22` during QA with `KMC-QA1`), photos, departments, and Marketing authority level (`Owner / Admin & Final Approval`, `Marketing Specialist (Proposals & Turnover)`, or `HRIS Only`). Includes `+ Add / Manage Staff in HRIS` link. |
| `proposal_pdf.php?ref=...` | **Printable Contract PDF** | Formal KMC Engagement Proposal & Service Agreement (`K.M. CASTILLO TAX AND ACCOUNTING SERVICES`), TIN/RDO, client details, itemized Service Codes & Standard PF, Negotiated Adjustment line, **Final Agreed PF**, 50% DP terms & UnionBank/BPI bank details, green **`✔ APPROVED BY KENNETH CASTILLO`** stamp (or pending stamp), and 3 signature blocks (Prepared By, Approved By, Client Conforme). |

---

### 4.3 Core Step-by-Step Scenarios (Marketing)

1. **Scenario M1 — Client Inquiry Recording & Specialist Routing:**
   - Open **Client Inquiries** → Choose Inquiry Source + Contract/Proposal Routing → Enter Company Name, Business Classification, TIN, RDO, Contact Person, Email, Phone, Address → Attach BIR COR 2303 & SEC/Supporting Docs → Submit **`Save Inquiry & Route to Specialist`**.
2. **Scenario M2 — Automated Standard vs. Negotiated Proposal Generation:**
   - Click **`⚡ Auto-Generate Proposal`** on the client row (pre-fills Client, Nature, Contract Type, Specialist) → Check one or more Master PF services (or use `+ Add` to create a custom scope) → Confirm **Automatic Standard PF** → For discounted/custom pricing, enter **Special / Negotiated PF Override** → Submit **`Generate Official Automated Proposal & Submit to Kenneth for Approval`**.
3. **Scenario M3 — Owner Approval & Unlocked Email Dispatch:**
   - Kenneth Castillo opens **Approval Center** → Reviews Pending Approval rows (`Auto PF` vs `Final PF`, Negotiated flag) → Clicks **`✔ Approve`** (or `↺ Revise` / `✖ Reject`) → Clicks **`📄 View Automated Proposal`** to verify contract & approval stamp → Clicks unlocked **`✉️ Email Client`**.
4. **Scenario M4 — Proposal Revision & Reapproval Trigger:**
   - Specialist opens **Create Proposal** → Selects an existing proposal under **`Optional: Edit Existing Proposal`** → Picks revised services or Negotiated PF → Submits → System enforces Owner Policy by resetting status back to **`For Approval`** and clearing previous approval stamp.
5. **Scenario M5 — Follow-Up to Client Engagement & Operations Turnover:**
   - Open **Follow-up Tracker** → Pick Proposal Reference → Set outcome **`Engaged`**, enter client response remarks → Save → Open **Operations Turnover** → Select Engaged proposal + target Operations Team → Click **`🚀 Endorse Package & Sync to Billing, Operations & QuickBooks`** → Receiving lead clicks **`✔ Acknowledge Receipt`**.
6. **Scenario M6 — Updating Master Price List (Admin Only):**
   - Sign in as Kenneth/Admin → Open **Master PF & Services** → Enter Service Code (`PF-TAX-002` etc.), Nature, Sub-Type, Specialist, Standard PF, Billing Frequency, Title, Scope → Click **`Save / Update Master Price List`**.

---

## 5. Module 3: Payroll (`KMC_Payroll`)

### 5.1 Payroll Cutoff-to-Compliance Lifecycle Diagram

```mermaid
flowchart TD
    P1["1. HRIS Auto-Sync (New Hires Enrolled + Alert Generated)"] --> P2["2. Compensation & Gov/Bank Setup (HRIS-Linked Compensation)"]
    P2 --> P3["3. Dynamic Pay Items & Shared Profit Pool Setup"]
    P3 --> P4["4. Cutoff DTR, OT, Holiday, Night Diff, Leave & Salary Increase Adjust"]
    P4 --> P5["5. Automated Philippine Statutory & BIR TRAIN Withholding Tax Compute"]
    P5 --> P6["6. Payroll Register Audit & Loans Amortization"]
    P6 --> P7["7. Mark Cutoff Disbursed + Export Bank Advice CSV + Release Payslips"]
    P7 --> P8["8. Monthly Remittances: SSS R-3, PhilHealth RF-1, Pag-IBIG MCRF & BIR 1601-C (.DAT)"]
    P8 --> P9["9. Annual Compliance: PD 851 13th Month Pay (<= 90K Exempt) & BIR Form 2316"]
```

---

### 5.2 Complete Feature Reference (Payroll — All 12 Views + Print/Export Engines)

| View / Script | Feature Name | Capabilities & Functional Details |
| :--- | :--- | :--- |
| `view-company-dashboard` | **Dashboard Summary** | Displays active cutoff selector, `Alerts` counter, `+ New Cutoff Run` trigger, Company Summary card (TIN, RDO, Funding Bank), 4 KPI cards (`HRIS Personnel`, `Cutoff Net Pay / Gross`, `Shared Profit & Dynamic`, `Cutoff Statutory & Tax`), Department/Cost-Center Payroll Summary table, Cutoff History table, and Unread Pre-Configured & HRIS Sync Alerts panel. |
| `view-notifications-reminders` | **Notifications & Reminders** | Houses: (1) Urgent Pre-Payroll Incomplete Data Warning (missing TIN/SSS/Bank), (2) **6-Step Cutoff Process Checklist** with live statuses and deep-jump buttons, (3) **Custom Team Reminders & Live HRIS Alerts** table, (4) **`+ Add Flexible Custom Reminder & Pre-Reminder Alert`** modal supporting `Daily`, `Weekly`, `Semi-Monthly`, `Monthly`, `Quarterly`, `Annual`, and `One-Time` cycles with `0–7` Pre-Reminder Advance Days & Required Action Steps, and (5) **8 Pre-Configured Default Reminders** filterable by Weekly/Semi-Monthly/Monthly/Quarterly/Annual (no Daily default). |
| `view-payroll-register` | **Payroll Register** | Full active cutoff register with department filter (`#teamFilterSelect`), search (`#globalSearch`), `✓ Approve & Mark Cutoff Disbursed` action, `Manage Shared Profit / Items` shortcut, **`Print All Payslips`** (`payslip_print.php?period=...&batch=1`), **`Export Bank Advice (.CSV)`**, and per-row `✏️ Adjust`, `🧾 Slip`, and `👥 HRIS` buttons. |
| `view-dynamic-items` | **Dynamic Pay & Shared Profit** | Configures custom earnings (`earning_taxable`, `earning_nontaxable`) and custom deductions (`deduction`) across 3 calculation modes: `profit_pool_share` (divides `pool_amount` across active headcount, allowing per-employee override), `fixed`, and `percent_basic`. Default items: `SHARED_PROFIT` (`₱30,000` pool), `PERF_INCENTIVE`, `RICE_MEAL_SUB`, `HMO_WELFARE`. |
| `view-dtr-overtime` | **Attendance & Overtime** | Lists hourly rates, days worked, regular OT pay/hrs, holiday & night diff pay, Shared Profit, other dynamic pay, and tardiness deductions; opens `#editDtrModal` to adjust `monthly_basic` (inline salary increase), `days_worked`, `paid_leave_days`, `late_mins`, `ot_hours`, `holiday_hours`, `night_diff_hours`, per-employee dynamic items, and remarks. |
| `view-compensation-matrix` | **HRIS-Linked Compensation** | Master roster synced from HRIS `employees` (note: no manual "Add Personnel" button exists—new hires MUST be added via HRIS). `#editCompModal` edits Monthly Basic, De Minimis, Taxable Allowance, Tax Status (`Regular Taxable` vs `MWE Tax-Exempt`), Bank/Account No., Government IDs, HRIS Status, Date Hired, and recomputes payroll. |
| `view-loans-deductions` | **Loans & Cash Advances** | Tracks active loans (`SSS Salary Loan`, `SSS Calamity Loan`, `Pag-IBIG MPL`, `Pag-IBIG Calamity Loan`, `Company Cash Advance (Vale)`), automatically pulls per-cutoff amortization into payroll runs, and toggles `Active` vs `Paid / Closed`. |
| `view-digital-payslips` & `payslip_print.php` | **Digital Payslips** | Interactive single-employee paper preview (`?slip_emp=...`) plus single/batch printable PDF slips (`payslip_print.php?period=...&emp=...` or `&batch=1`) showing Company TIN/RDO, Employee Government IDs, Gross Earnings + Dynamic Items, Statutory/TRAIN Tax/Loan Deductions, Net Pay + Bank Account, Employer Statutory Counterparts, and 3 signature blocks. |
| `view-thirteenth-month` | **13th Month & Bonuses** | PD 851 Mandatory 13th Month Pay table computing `YTD Basic / 12` (currently assumes `12 mos` for all employees) and splitting into Tax-Exempt (`<= ₱90,000`) vs Taxable Excess. |
| `view-bank-disbursement` | **Bank Disbursement** | Breaks down cutoff net funding per bank channel (`BDO Unibank`, `BPI`, `UnionBank`, etc.), exports BDO-formatted `.CSV` bank advice (`bir_payroll_form.php?period=...&export_bank=1`), logs `DISB-YYYYMMDD-HHMMSS` batches, and sends a post-disbursement compliance reminder. |
| `view-statutory-remittance` | **SSS, PhilHealth & Pag-IBIG** | Computes monthly statutory schedules (`2x` semi-monthly cutoff shares) for SSS (`EE`, `ER`, `EC`), PhilHealth (`EE`, `ER`), and Pag-IBIG (`EE`, `ER`) and exports `KMC_Statutory_Remittance_<PERIOD>.csv`. |
| `view-bir-payroll-tax` & `bir_payroll_form.php` | **BIR Tax (1601-C & 2316)** | Displays cutoff Alphalist, opens printable **BIR Form 1601-C** (Part II Monthly Projection `2x` + Schedule 1), **BIR Form 2316** (`?form=2316&emp=...`, annualized `12x` / `24x`), and exports `BIR_1601C_ALPHALIST_<PERIOD>.DAT`. |
| `view-company-settings` & `setup.php` | **Multi-Company & Settings** | Generic multi-company configuration with 1-click presets (`K.M. Castillo`, `Sun Maru Enterprise`, `Marpe Logistics Corp`), editable company/TIN/RDO/ER IDs, work days/year, multipliers, signatories, live MySQL row counts across 11 tables, DB Setup Wizard (`setup.php`), and 1-click Hostinger SQL download (`?export_hostinger_sql=1` -> `kmc_payroll_hostinger.sql`). |

---

### 5.3 Exact Computation Formulas Used by `payroll_engine.php`

| Component | Formula in `kmc_build_payroll_run()` & `kmc_compute_ph_statutory()` |
| :--- | :--- |
| **Daily & Hourly Rate** | `Daily Rate = round((Monthly Basic * 12) / work_days_per_year, 2)` (default `261`) · `Hourly Rate = round(Daily Rate / 8, 2)` |
| **Basic Pay (Cutoff)** | If `(days_worked + paid_leave_days) == cutoff_standard_days` (default `11.0`): `Monthly Basic / 2`. Otherwise: `round(Daily Rate * (days_worked + paid_leave_days), 2)`. |
| **OT, Holiday & Night Diff** | `OT = ot_hours * Hourly Rate * 1.25` · `Holiday = holiday_hours * Hourly Rate * 1.30` · `Night Diff = night_diff_hours * Hourly Rate * 0.10` |
| **Tardiness Deduction** | `round((late_mins / 60) * Hourly Rate, 2)` |
| **Dynamic Profit Pool Share** | If no employee override in `dtr_adjustments`: `round(pool_amount / active_headcount, 2)` (where `active_headcount` excludes `Inactive`/`Resigned`). |
| **SSS (Monthly → Semi)** | `MSC = clamp(round(Monthly Basic / 500) * 500, 5000, 35000)` · Monthly: `EE = 5%`, `ER = 10%`, `EC = ₱30` (`>= ₱15k`) or `₱10` (`< ₱15k`). Semi-monthly = `Monthly / 2`. |
| **PhilHealth (Monthly → Semi)** | `Base = clamp(Monthly Basic, 10000, 100000)` · Monthly Total = `Base * 5%` (`phic_rate_percent`) split 50/50 EE & ER. Semi-monthly = `Monthly Share / 2`. |
| **Pag-IBIG / HDMF** | `Base = min(10000, Monthly Basic)` · Monthly EE = `min(hdmf_max_ee ₱200, Base * 2%)` (and equal ER). Semi-monthly = `Monthly / 2`. |
| **Gross Pay (Semi-Monthly)** | `Semi Basic + OT + Holiday + Night Diff + Taxable Allow/2 + De Minimis/2 + Dyn Taxable + Dyn Non-Taxable - Tardiness` |
| **Taxable Income (Semi-Monthly)** | If `MWE`/`Exempt`: `₱0.00`. Otherwise: `max(0, (Semi Basic + OT + Holiday + ND + Taxable Allow/2 + Dyn Taxable - Tardiness) - (SSS_EE + PHIC_EE + HDMF_EE))` |
| **BIR WHT (TRAIN Semi-Monthly)** | `<= 10,417`: `₱0` · `<= 16,666`: `15%` over `10,417` · `<= 33,332`: `937.50 + 20%` over `16,667` · `<= 83,332`: `4,270.70 + 25%` over `33,333` · `<= 333,332`: `16,770.70 + 30%` over `83,333` · `> 333,332`: `91,770.70 + 35%` over `333,333` |
| **Net Pay** | `Gross Pay - (Mandatory_EE + BIR_WHT + Active_Loan_Amortization + Dynamic_Deductions)` |

---

### 5.4 Core Step-by-Step Scenarios (Payroll)

1. **Scenario P1 — New HRIS Hire Onboarding into Payroll:**
   - After HR adds an employee in HRIS, open `KMC_Payroll/index.php` → System auto-enrolls the employee at default `₱25,000` basic salary and posts a high-priority **`New Personnel Added from HRIS`** alert → Open **HRIS-Linked Compensation**, click **`Configure Pay`**, set official Basic Salary, Allowances, Tax Status, Bank & Account No., TIN/SSS/PhilHealth/Pag-IBIG, and click **`Save to Payroll & Sync HRIS`**.
2. **Scenario P2 — Semi-Monthly Payroll Processing Cycle:**
   - Switch Cutoff Selector or click **`+ New Cutoff Run`** (e.g., `2026-12-A`) → Open **Notifications & Reminders** and review the 6-Step Checklist → Adjust DTR/OT/Holiday/Night Diff/Paid Leaves or grant a Mid-Year Salary Increase via **`✏️ Adjust`** in **Payroll Register** or **Attendance & Overtime** → Manage **Shared Profit** pool in **Dynamic Pay & Shared Profit** → Enroll any Vale/Loans in **Loans & Cash Advances** → Audit **Payroll Register** totals.
3. **Scenario P3 — Payout, Bank CSV & Digital Payslips:**
   - Open **Bank Disbursement** or **Payroll Register** → Export **Bank Advice (`.CSV`)** for bank batch upload → Click **`✓ Approve & Mark Cutoff Disbursed`** → Print or distribute payslips via **Print All Payslips** (`payslip_print.php?batch=1`) or HRIS Employee Self-Service.
4. **Scenario P4 — Monthly Government & Annual Tax Compliance:**
   - Open **SSS, PhilHealth & Pag-IBIG** → Export monthly `.CSV` remittance schedule.
   - Open **BIR Tax (1601-C & 2316)** → Open Printable **BIR Form 1601-C**, export **`.DAT` Alphalist** for eFPS/eBIRForms, and generate individual **BIR Form 2316** certificates plus verify **13th Month Pay** under `view-thirteenth-month`.
5. **Scenario P5 — Configuring a Client / Generic Company & Hostinger Backup:**
   - Open **Multi-Company & Settings** → Click a Preset (`Sun Maru Enterprise`, `Marpe Logistics Corp`) or enter custom TIN/RDO/ER IDs/Rates/Signatories → Click **`Save Settings & Recompute Payroll`** → Click **`Download Hostinger SQL (kmc_payroll_hostinger.sql)`** for deployment or backup.

---

## 6. Cross-Module Integration Reference

| Integration Flow | Trigger Source | Destination / Effect | Underlying Table / Key |
| :--- | :--- | :--- | :--- |
| **HRIS → Payroll Auto-Enroll** | HRIS `create_employee` or opening Payroll | Enrolls new HRIS staff in `payroll_compensation`, recomputes open cutoff runs, creates high-priority Payroll Team alert | `employees` -> `payroll_compensation`, `payroll_notifications`, `payroll_store_v4` |
| **HRIS → Payroll OT Sync** | HRIS `ot_api.php?action=review_ot` (`Approved`) | Sums approved `ot_hours` per employee into `dtr_adjustments` and recomputes Payroll | `overtime_requests` -> `payroll_run_items` |
| **Payroll → HRIS Payslips** | Any Payroll cutoff save/recompute | Immediately visible on Employee & Admin **Payslips** tab (`#view-digital-payslips`) & printable PDF link | `payroll_runs` & `payroll_run_items` -> HRIS `index.php` |
| **HRIS → Marketing Staff Sync** | Admin or Marketing dept added in HRIS (`users` + `employees`) | Auto-populates Marketing **User Management**, Proposal Specialist dropdown, and grants Portal Selector SSO card (`is_marketing_team()`) | `employees` + `users` -> `kmc_mkt_hris_staff()` |
| **Marketing → Downstream Turnover** | Clicking **`Endorse Package`** (`view-operations-turnover`) | Creates `TOV-YYYY-NNN`, adds Step 6 item to Ecosystem Pipeline, notifies Billing/Onboarding/Scheduling, and seeds QuickBooks ledger | `kmc_state_store` (`marketing_module_v2`, `ecosystem_state`, `qbo_bookkeeping_store`) |
