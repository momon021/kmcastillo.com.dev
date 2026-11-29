# KMC Ecosystem — Developer Merge Changelog (2026-11-23 to 2026-11-24)

**Release Scope**: Full QA Remediation (40/40 gaps fixed), Hardcoding Elimination, Option B Unified Central Auth (`central_auth.php`), Level 1 Developer Admin & Level 2 Client Admin Access Control, 5-Company Portal Hub Redesign (with Download Apps & How-To Guides), Self-Service Change Password, Desktop Biometric Consistency, and Unified Logout Routing.  
**Regression Test Status**: **100% PASS** across all **36 modified/created PHP files** (`0` syntax errors, `0` PHP runtime errors, `0` JS console errors) verified live from `http://localhost/kmcastillo.com/public_html/`.

---

## 1. Root Website & Unified Login Router (`public_html/` & `KMC Website/`)
- **`login_dispatch.php`** *(Modified)*
  - Bridged Tire Inventory web logins (`SUNMARU`, `MARPE`, `CMR8`, and global Tire Admins) into `$_SESSION['tire_portal_user']` and routed web logins to `KMC_ECO_System/Human Resources Information System/portal_select.php`.
- **`login.php`** *(Modified)*
  - Updated already-authenticated redirect to `KMC_ECO_System/Human Resources Information System/portal_select.php`.
- **`KMC Website/includes/footer.php`** *(Modified)*
  - Removed `inv-bio-mobile-only` class so **Enable Biometric Login (1-Time Setup)** is consistently visible on Desktop & Mobile; updated login label to **Email or Username**.

---

## 2. Portal Hub & Level 1 Access Control (`KMC_ECO_System/shared/` & `Human Resources Information System/`)
- **`KMC_ECO_System/shared/central_auth.php`** *(Created — Option B: Unified Central Auth DB)*
  - Centralizes authentication, passwords, and active status in `u893272946_kmc_eco_db.users` + `kmc_access_control_v1`.
  - Auto-adds `central_user_id` column on `tax_accounting_inventory.users` and lazily links/provisions Tire Inventory profile rows (`kmc_central_resolve_tire_profile()`) so password changes, account creation, and deactivations in Access Control take effect immediately in Tire Inventory (Web, Desktop `.exe`, Android APK) with zero password drift.
- **`KMC_ECO_System/shared/access_control_helper.php`** *(Created)*
  - Centralized per-company app enablement and per-user override store persisted in `u893272946_kmc_eco_db.kmc_state_store` (`store_key = 'kmc_access_control_v1'`).
  - Configured exact per-company app separation:
    - `K.M. Castillo Tax and Accounting Services (KMC-MAIN)`: HRIS, Payroll, Marketing
    - `Sun Maru Enterprise (SUN-MARU)`: Tire Inventory only
    - `Marpe Logistics Corp (MARPE-LOG)`: Tire Inventory only
    - `CMR8 (CMR8)`: Tire Inventory only
    - `Demo Company (Client Presentation) (DEMO-CO)`: Demo Inventory only
- **`KMC_ECO_System/Human Resources Information System/access_control.php`** *(Created)*
  - 2-tier Access Control & Account Maintenance Center (`HTTP 403` for non-admin Staff):
    - **Level 1 Super Admin (`kmc_main`)**: Full global governance across all 5 companies, all roles, and company app toggles.
    - **Company Admin (`hr` / client company admin / bridged Tire `Admin`)**: Scoped strictly to creating and managing **Staff (`employee`) accounts under their own company only** (Section 1 Companies table hidden; company CRUD, cross-company edits, and role escalation blocked both in UI and server-side POST handlers).
  - Compact 5-column Companies table + paginated/searchable 6-column User Directory.
  - 3-tab **Manage Account** modal (*Access & Apps*, *Account Info*, *Password & Security*) + **+ Create Account** modal + self-lockout prevention + audit logging.
  - Sticky full-height sidebar matching `portal_select.php` pixel-for-pixel.
- **`KMC_ECO_System/Human Resources Information System/portal_select.php`** *(Modified)*
  - Split into 4 distinct sidebar views: **Dashboard** (KPI strip, Quick Launch, interactive **User Traffic Trend** chart strictly locked to `$isLevel1DevAdmin` with instant `7/14/30 Days`, `All/Eco/Tire` System, and `Both/Logins/Actions` Metric filters, Upcoming Holidays & Events, Level 1 Admin Recent Activity & Last Login Info), **Applications** (per-company separated compact 48×48 SaaS app launcher across all 5 companies with company filter bar), **How-To Guides** (role-filtered per-app guides with downloadable `.docx` manuals), and **Download Apps** (access-filtered Android APK, Windows Desktop EXE, and iOS install guides & direct downloads).
  - Removed `Pending HRIS Approvals` and `Proposals For Approval` from landing page for all users; hid HRIS Holidays for non-HRIS users.
  - Added Tire Inventory session bridge (`$_SESSION['tire_portal_user']`) and `$_SESSION['fresh_login'] = true` on app launch.
  - Sticky `100vh` sidebar with `overflow-x: clip` so `Sign Out` is always visible without scrolling.
- **`KMC_ECO_System/Human Resources Information System/change_password.php`** *(Modified)*
  - Added dual-database support so both KMC Ecosystem users (`u893272946_kmc_eco_db.users`) and bridged Tire Inventory users (`tax_accounting_inventory.users`) can self-service change their password with current-password verification, 8-char minimum, CSRF protection, and audit logging.
- **`KMC_ECO_System/Human Resources Information System/login.php`** *(Modified)*
  - Changed login input from `type="email"` to `type="text"` (`Email address or Username`).
  - Added Tire Inventory fallback authentication against `tax_accounting_inventory.users` (including `SUNMARU`, `MARPE`, and `CMR8` mapping) and cleared `$_SESSION['tire_portal_user']` on HRIS logins.

---

## 3. HRIS (`KMC_ECO_System/Human Resources Information System/`)
- **`index.php`** *(Modified)*: Fixed timezone ordering (`Asia/Manila` before `$todayDate`), resolved all 11 HRIS gaps (`HRIS-04`, `HRIS-10`, `HRIS-G1`–`HRIS-G11`), and wired dynamic editable **Upcoming Holidays & Events** calendar (`company_holidays` table) with Admin/HR modal CRUD.
- **`holiday_api.php`** *(Created)*: CRUD JSON endpoint for `company_holidays` (Admin/HR write-gated, all authenticated users read).
- **`api.php`**, **`dtr_api.php`**, **`leave_api.php`**, **`announcement_api.php`** *(Modified)*: Hardened RBAC, validation, date/timezone consistency, and audit logging for DTR, Leave/OT, and Announcements.

---

## 4. Enterprise Payroll (`KMC_ECO_System/KMC_Payroll/`)
- **`payroll_engine.php`**, **`index.php`**, **`setup.php`** *(Modified)*:
  - Resolved all 12 Payroll gaps (`PAY-G1`–`PAY-G12`).
  - Replaced hardcoded period defaults with dynamic current period calculation.
  - Fixed `.DAT` and statutory `.CSV` exports to aggregate actual monthly payroll totals instead of single cutoff approximations.
  - Added dynamic Company & Signatory Settings (`payroll_company_settings` table) editable by Admin/HR.
- **`bir_payroll_form.php`** *(Modified)*: Wired company name, TIN, RDO, address, eFPS ref, and signatories dynamically from `payroll_company_settings` + added `Edit Company / Signatories` toolbar button.
- **`payslip_print.php`** *(Modified)*: Wired dynamic company header and signatory metadata.

---

## 5. Marketing & Proposal Pipeline (`KMC_ECO_System/CRM_and_Proposal_Pipeline/` & `shared/`)
- **`download_doc.php`** *(Created)*: Authenticated secure file streaming endpoint for real uploaded COR / Supporting / Conforme documents (`MKT-G2`).
- **`marketing_engine.php`** *(Modified)*: Added `kmc_mkt_branding($store)` helper with dynamic defaults for firm name, brand title/subtitle, approver name/title, address, email, payment terms, and bank details.
- **`index.php`** *(Modified)*:
  - Resolved all 10 Marketing gaps (`MKT-G1`–`MKT-G10`):
    - `MKT-G1`: Gated `+ Add`, `Edit`, `Disable` scope buttons and POST handlers behind `$isAdmin`.
    - `MKT-G2`: Stopped synthesizing fake `COR_2303_*.pdf` filenames; verify `is_file()` on disk and render `download_doc.php` links or `Pending Upload` badges.
    - `MKT-G3`: Filtered Operations Turnover strictly to approved/non-turned-over proposals; added signed Client Conforme upload (`conforme_file`).
    - `MKT-G4`: Added JS auto-prefill (`prefillProposalForEdit`) when editing existing proposals and added `admin_remarks` input in Approval Center.
    - `MKT-G5`: Blocked `update_followup` from forcing unapproved proposals directly to `Engaged`.
    - `MKT-G6`: Added duplicate Company Name / TIN check and `New / Qualified / Disqualified` lead qualification status.
    - `MKT-G7`: Included direct clickable contract PDF link (`proposal_pdf.php?ref=...`) in proposal emails.
    - `MKT-G8`: Dynamic year filter in Proposal Monitoring (`#monitoringYearFilter`).
    - `MKT-G9`: Added `TOTAL MARKETING PIPELINE` footer row, Lead Source Conversion Breakdown table, and Print/Export Report button.
  - Added Level 1 Admin-only **Company & Proposal Contract Branding Settings** (`#mkt-branding-settings`) in Master PF.
- **`proposal_pdf.php`** *(Modified)*: Wired letterhead, address, email, payment terms, bank details, approval stamps, and signatory block dynamically from `kmc_mkt_branding($store)` + added `Edit Branding / Signatories` toolbar button for Admins.
- **`KMC_ECO_System/shared/ecosystem_core.php`** *(Modified)*: Enforced Marketing module/role/ACL check inside `kmc_authenticate_system()` for `$sysKey === 'crm'` (`MKT-G10`).

---

## 6. Tire Inventory (`Inventory System/Tire_Inventory/`)
- **`config.php`** *(Modified)*:
  - `TIRE-G2`: Changed `kmc_admin` and `admin_tire` seeding in `ensure_user_schema()` to `INSERT`-only (never overwrite existing admin passwords on fresh sessions).
  - `TIRE-G3`: Hardened `is_branch_allowed()` so company-scoped `Company_Admin` accounts cannot cross into other companies' branches.
  - `TIRE-G5`: Added `tire_system_settings` table + `get_tire_settings()` / `save_tire_settings()` helpers enforcing 3-tier access hierarchy (`Super_Admin` vs `Company_Admin` vs `Staff`).
- **`index.php`** *(Modified)*:
  - `TIRE-G1`: Hardened `?admin_bg_alerts` endpoint to require an active Admin session or registered Admin device (`HTTP 401` for unauthenticated callers).
  - `TIRE-G5`: Added `save_tire_settings` POST action (`require_admin()`) and `?page=settings` (**Branding & Report Settings**) view.
  - Added self-service **Change Password** (`?page=change_password` + `change_own_password` POST handler) for all logged-in `Super_Admin`, `Company_Admin`, and `Staff` accounts with current-password verification, CSRF protection, and audit logging.
- **`export.php`** *(Modified)*:
  - `TIRE-G4`: Added server-side `if (!$isAdmin && !user_can('reports'))` HTTP `403` guard.
  - `TIRE-G5`: Wired PDF report headers, audit stamp, 3-column signatories, and footer dynamically from `get_tire_settings($pdo)`.
- **`includes/header.php`** *(Modified)*:
  - Wired `<title>` and sidebar brand dynamically from `get_tire_settings($pdo)`.
  - Fixed `&mdash;` double-escaping in `$activeScopeText` so branch scope subtitles render cleanly.
  - Added Admin-only **Branding & Settings** sidebar link (`?page=settings`), all-roles **Change Password** link (`?page=change_password`), and updated footer link to **Back to Portal Hub** (`portal_select.php`).
- **`login.php`** *(Modified)*:
  - Option B Central Auth: authenticates directly against `u893272946_kmc_eco_db.users` via `shared/central_auth.php` (accepting email or username) and lazily links/resolves `tax_accounting_inventory.users` via `central_user_id`.
  - Removed `bio-mobile-only` class from `#enable_biometric_wrapper` and `#biometricSignInBtn` so Desktop `.exe` and Web show **Enable Biometric Login** consistently on first login and after logout.
  - Bridged web Tire Inventory logins (`SUNMARU`, `MARPE`, `CMR8`, and global Tire Admins) into `$_SESSION['tire_portal_user']` and redirected web logins (including `logged_in()` and AJAX root modal logins) to `portal_select.php`.
  - Guaranteed `Super_Admin` sessions retain full Level 1 Developer Admin access to all 5 companies and all apps in `portal_select.php`, `access_control.php`, and `access_control_helper.php`.

---

## 7. Demo Inventory (`Inventory System/Demo_Inventory/`) & Unified Logout Routing
- **`Inventory System/Demo_Inventory/index.php`**, **`export.php`**, **`includes/header.php`** *(Modified)*:
  - Hardened `?admin_bg_alerts` endpoint (`HTTP 401` for unauthenticated callers) and `is_branch_allowed()` for company-scoped Admins.
  - Added `user_can('reports')` HTTP `403` guard on `export.php`.
  - Added self-service **Change Password** (`?page=change_password` + `change_own_password`) for all logged-in Admin/Owner and Staff accounts.
- **`Human Resources Information System/logout.php`**, **`KMC_Payroll/logout.php`**, **`CRM_and_Proposal_Pipeline/logout.php`** *(Modified)*:
  - Unified full session destruction and post-logout redirect back to `http://localhost/kmcastillo.com/public_html/` on localhost (`https://kmcastillo.com/` in production).
- **`Human Resources Information System/access_control.php`** *(Final Polish)*:
  - Renamed tier labels to **Level 1 Developer Admins** (`L1: Developer Admin`) and **Level 2 Client Admins** (`L2: Client Admin`).
  - Added auto-sync of newly created Staff under Sun Maru / Marpe / CMR8 into `tax_accounting_inventory.users`.

---

## 8. Database / Schema Merge Checklist for Other Dev
All new tables are **auto-created on first load** (`CREATE TABLE IF NOT EXISTS`), so no manual SQL migration is strictly required, but verify these tables exist after merge:
1. `u893272946_kmc_eco_db.kmc_state_store` (`store_key = 'kmc_access_control_v1'`) — Company & user app access control JSON.
2. `u893272946_kmc_eco_db.company_holidays` — Dynamic HRIS & Portal Hub upcoming holidays/events.
3. `u893272946_kmc_eco_db.payroll_company_settings` — Dynamic Payroll company & signatory settings.
4. `tax_accounting_inventory.tire_system_settings` — Dynamic Tire Inventory branding, signatories & default reorder level.
5. **Note on JSON Data Files**: Do **not** overwrite production `KMC_Payroll/data/payroll_store.json` or `shared/marketing_module_store.json` with local test data during merge — merge PHP code files only.
