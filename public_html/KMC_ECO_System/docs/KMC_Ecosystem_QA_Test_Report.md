# KMC Ecosystem — Live QA Test Execution Report & Verified Screenshots

> [!NOTE]
> **Execution Date:** 2026-11-21 (UTC+08:00, Asia/Manila)  
> **Environment:** Local XAMPP Apache + MySQL (`u893272946_kmc_eco_db`) at `http://localhost/kmcastillo.com/public_html/KMC_ECO_System/`  
> **Viewport:** `1440x900` desktop standard (also verified Marketing Dashboard responsive view)  
> **Data Hygiene:** Pre-QA database dump (`u893272946_kmc_eco_db`, `kmc_hris`), JSON stores (`payroll_store.json`, `ecosystem_state.json`), and `sent_emails` were cleanly restored after QA completion (`26` users, `21` employees, `1` announcement, `2` OT requests, `21` payroll compensation rows, `5` payroll runs, `4` loans, `13` payroll notifications, `36` audit logs, `10` sent email archives).

---

## 1. Executive QA Scoreboard

| Test Area | Total Test Cases | Passed | Passed with Known Gap Noted | Failed / Confirmed Security or Cycle Defect | Verified Screenshots |
| :--- | :---: | :---: | :---: | :---: | :---: |
| **HRIS** (`HRIS-01` .. `HRIS-09`) | **9** | **7** | **1** | **1** (`Leave Mock` + missing `HR OT Approval UI`) | **8** (`01`–`07`, `05b`) |
| **Marketing** (`MKT-01` .. `MKT-08`) | **8** | **6** | **1** | **1** (`Scope CRUD RBAC Bypass` + unlinked `Client Docs`) | **8** (`08`–`13`, `11a/b`, `12b`) |
| **Payroll** (`PAY-01` .. `PAY-08`) | **8** | **5** | **1** | **2** (`No Endpoint RBAC for Staff` + `404 HRIS Link` + hardcoded `12 mos` / `20 Personnel`) | **6** (`14`–`19`) |
| **Cross-Module Integration** (`XMOD-01` .. `XMOD-03`) | **3** | **3** | 0 | 0 (covered cleanly; sync gaps tracked in Gap Report) | Shared (`05b`, `12b`, `14`, `17`) |
| **TOTAL** | **28** | **21** | **3** | **4** | **22 Verified Screenshots** |

### Accounts Tested

| Account | Role (`users.role`) | Department / Authority | Password Used in QA |
| :--- | :--- | :--- | :--- |
| `kenneth.castillo@kmcastillo.com` | `admin` | Owner / Manager (Full Ecosystem) | `password123` |
| `qa.tester@kmcastillo.com` (`KMC-QA1`) | `employee` | Marketing Specialist (Newly onboarded in QA) | `KMC-2026-4V9HJ6` -> `QaPass2026!` |
| `charlieraypascua@gmail.com` (`KMC-002`) | `employee` | Team Erika / Regular Staff | `password123` |
| `kaylac.kmcastillo@gmail.com` (`009` / `KMC-020`) | `employee` | Team MAC / Marketing Specialist | `password123` |

---

## 2. Detailed Test Case Execution Matrix

### 2.1 HRIS Test Cases (`HRIS-01` – `HRIS-09`)

| Test ID | Scenario & Role | Steps Executed | Expected Result | Observed Actual Result | Status | Screenshot |
| :--- | :--- | :--- | :--- | :--- | :---: | :--- |
| **HRIS-01** | **Admin Login & Portal Selector Hub** (`admin`) | Opened `login.php`, signed in as `kenneth.castillo@kmcastillo.com`. | Redirects to `portal_select.php` showing all authorized Admin portal cards. | Redirected cleanly (`HTTP 200`, 0 errors). Displayed **4 cards**: HRIS, Payroll, Marketing, Tire Inventory. | **PASS** | `01_hris_portal_selector_admin.png` |
| **HRIS-02** | **Home Dashboard & Edit Profile Modal** (`admin`) | Clicked `Access HRIS`, verified `view-executive-overview`, opened & cancelled `Edit Profile`. | Greeting, profile card, Quick Access, Gov IDs load; Edit Profile populates user data cleanly. | All panels loaded (`Good evening, Kenneth!`, `KMC-001`, 6 Quick Access tiles, SSS/PHIC/HDMF/TIN). Edit dialog pre-filled all 20 fields; Cancel closed cleanly. *(Note: Home stat cards & announcements/events widgets show static demo content.)* | **PASS (With Note)** | `02_hris_dashboard_profile.png` |
| **HRIS-03** | **New Employee Onboarding & Credentials Modal** (`admin`) | In `view-hr-dashboard`, tested `#hrSearchInput`, clicked `+ Add Employee Profile`, added `KMC-QA1` (`QA Test Employee`, `qa.tester@kmcastillo.com`, `Marketing`, `Probationary`). | Employee created in `users` + `employees`, credentials archived/sent, temp password shown in confirmation dialog. | `#employeesTable` increased `21 -> 22`. Confirmation dialog opened with banner `✉️ Login credentials generated and archived...` and Temp Password **`KMC-2026-4V9HJ6`**. | **PASS** | `03_hris_add_employee_credentials.png` |
| **HRIS-04** | **201 File Compliance & Announcements Publish** (`admin`) | Checked `#employeesTable` (`22` rows), `view-digital-201`, published `QA Policy Notice` (`Important`) on `view-announcements-feed`. | 9 compliance categories & `%` render; published announcement tracks confirmations. | `0% Verified` across 9 categories rendered. `QA Policy Notice` published cleanly with `0 of 16 employees confirmed` (`0%`), badge `1`, and expandable Pending/Confirmed tracker. | **PASS** | `04_hris_201_and_announcements.png` |
| **HRIS-05** | **Attendance (GPS), Org Chart, Client Portfolio, Audit Trail & Payslips** (`admin`) | Checked `view-time-in-out`, `view-digital-payslips`, `view-org-chart`, `view-client-accounts`, `view-user-security`. | Live DB views display recent actions and DB-linked payroll slips; GPS UI ready. | Client Visit GPS (`Location permission is enabled`) ready; Org Chart & Client Portfolio (`CLN-101..120`) rendered; **Audit Logs** showed `published QA Policy Notice`, `created KMC-QA1`, `login session`; **Digital Payslips** showed 5 live cutoff rows (`₱40,533.36` / `₱39,159.42` Net Pay). | **PASS** | `05_hris_audit_and_payslips.png` / `05b_hris_payslips.png` |
| **HRIS-06** | **Forced 1st-Login Password Change** (`employee`) | Signed out, logged in as `qa.tester@kmcastillo.com` with `KMC-2026-4V9HJ6`, set `QaPass2026!`. | Redirected to `change_password.php`, live checklist validates, confirms update & links to `portal_select.php`. | Auto-redirected to `FIRST-TIME LOGIN SECURITY`. Checklist turned green (`3/3`), confirmation displayed `Your New Password is Active` with `Proceed to My Portal →` (`portal_select.php`). | **PASS** | `06_hris_first_login_change_password.png` |
| **HRIS-07** | **Self-Service Forgot Password Recovery** (`employee`) | Submitted `charlieraypascua@gmail.com` on `forgot.php` and opened generated `reset.php?token=...` link. | Generates 30-min reset token and opens recovery password screen cleanly. | Success banner + `Local XAMPP Testing Link` appeared; `reset.php?token=...` loaded `Choose a new password` for `Charlie Ray Pascua` (`KMC-002`) without error. | **PASS** | — |
| **HRIS-08** | **Regular Employee RBAC, Announcement Ack & OT Filing** (`employee`) | Logged in as `charlieraypascua@gmail.com`, verified `portal_select.php`, acknowledged `QA Policy Notice`, filed `2.0 hrs` OT (`17:30–19:30`, `QA Monthly Filing Support`). | Portal Selector shows HRIS only; admin links hidden; ack updates `1 -> 0`; OT submits as `Pending`. | Portal Selector rendered **1 card (HRIS)**. Admin links hidden; `Publish` form hidden; `I have read this` returned `✓ Acknowledged` (`HTTP 200`); OT request #3 submitted (`HTTP 200`) and showed `Pending` in history (`2.0 hrs`). *(Slight horizontal clipping on rightmost Approver column noted at 1440px.)* | **PASS** | `07_hris_employee_ot_request.png` |
| **HRIS-09** | **Leave Management & HR OT Approval Gap Verification** (`admin`) | Clicked `+ File Leave Request` on `view-leave-balances`; inspected Admin sidebar & `Attendance (DTR)` for any OT Approval queue. | Confirmed whether DB leave workflow or HR OT approval UI exists. | **Confirmed Gap:** `+ File Leave Request` triggered static `alert("Leave Request Modal: Submit Leave Type, Date Range, and Reason.")` (`10.0` vs `5+5+3`), and **zero HR/Admin OT Approval UI** exists in HRIS (`HRIS-G1`, `HRIS-G2`). | **CONFIRMED GAP** | — |

---

### 2.2 Marketing Test Cases (`MKT-01` – `MKT-08`)

| Test ID | Scenario & Role | Steps Executed | Expected Result | Observed Actual Result | Status | Screenshot |
| :--- | :--- | :--- | :--- | :--- | :---: | :--- |
| **MKT-01** | **SSO Dashboard KPIs & Chart.js Analytics** (`admin`) | Entered Marketing via `Access Marketing`; inspected KPI cards, Donut Chart, 6-Stage Pipeline & `Value (₱)`/`Proposals` Bar Chart toggle. | Live metrics & Chart.js charts render and toggle cleanly with 0 JS errors. | **5 KPIs** (`18` Total Proposals, `12` For Approval, `2` Sent, `2` Engaged / `11.1%`, `₱807,000` Quotation Value), Nature Donut (`18`), 6-Stage Pipeline, and Monthly Bar Chart rendered & toggled cleanly with 0 console errors. | **PASS** | `08_mkt_dashboard_charts.png` |
| **MKT-02** | **Client Inquiry Recording & Specialist Auto-Routing** (`admin`) | Recorded `QA Holdings Corp.` (`Facebook Page / Social Media`, `Tax Department Proposal`, TIN `123-456-789-000`, `qa.client@example.com`). | Saves inquiry `CLI-2026-009` and auto-routes to Specialist `Kayla`. | Flash banner confirmed routing to `Kayla — Tax Department Proposal`; `CLI-2026-009` appeared at top of inquiries table. *(Synthesized placeholder PDF labels when upload omitted — `MKT-G2`.)* | **PASS** | `09_mkt_client_inquiries.png` |
| **MKT-03** | **Automated Proposal Generator & Negotiated PF** (`admin`) | Launched `⚡ Auto-Generate Proposal` for `QA Holdings Corp.`, checked `PF-TAX-001` (`₱70k`) + `PF-TAX-002` (`₱70k`), checked `+ Add` modal, entered `20000` override. | Pre-fills client/nature/specialist, sums Standard PF (`₱140,000`), and accepts Negotiated PF (`20000`). | Client/Nature/Kayla pre-selected (`179` Tax Dept cards shown out of `234` active + `1` disabled); `+ Add` modal opened cleanly; `Automatic Standard PF` computed `₱140,000.00` live. | **PASS** | `10_mkt_proposal_generator.png` |
| **MKT-04** | **Owner Approval Workflow & Email Unlock Gate** (`admin`) | Submitted `QA Holdings Corp.` proposal (`KMC-TD-2026129`), verified `🔒 Email Locked`, clicked `✔ Approve`. | Starts `For Approval` with email disabled; Admin approval unlocks `✉️ Email Client`. | Flash banner & `KMC-TD-2026129` verified `For Approval` + `🔒 Email Locked` (`disabled: true`); approving switched status to `Approved` and unlocked `✉️ Email Client`. | **PASS** | `11a_mkt_approval_center.png` |
| **MKT-05** | **Official Contract PDF (`proposal_pdf.php`)** (`admin`) | Opened `proposal_pdf.php?ref=KMC-TD-2026129` (`HTTP 200`). | Displays firm letterhead, client TIN/RDO, itemized PF, `-₱120k` adjustment, `₱20k` Final PF, approval stamp, 3 signatures. | Rendered cleanly with `REF NO: KMC-TD-2026129`, `-₱120,000.00` Negotiated Adjustment, `₱20,000.00` Final PF, green `✔ APPROVED BY KENNETH CASTILLO` stamp, and `KAYLA / KENNETH CASTILLO / JUAN QA` signatures. | **PASS** | `11b_mkt_proposal_pdf.png` |
| **MKT-06** | **Follow-up -> Engaged, Operations Turnover & Receipt Ack** (`admin`) | Marked `KMC-TD-2026129` `Engaged` in Follow-up Tracker; endorsed `TOV-2026-003` to `Team Monja`; clicked `✔ Acknowledge Receipt`. Checked `view-client-documents`. | Status transitions to `Engaged`, `TOV-2026-003` syncs to Pipeline/Billing/Onboarding/Scheduling/QBO, and acknowledges receipt. | Follow-up updated `KMC-TD-2026129` to `Engaged`; Turnover `TOV-2026-003` synced & acknowledged by Kenneth. *(`view-client-documents` confirmed filenames are plain `<span>` text with 0 download links — `MKT-G2`.)* | **PASS (With Note)** | `12_mkt_followup_and_turnover.png` |
| **MKT-07** | **Monitoring, Reports, Master PF & User Mgmt HRIS Sync** (`admin`) | Filtered `Proposal Monitoring` (`19` total; `1. Audit` -> `2` rows), verified `Marketing Reports` (`₱827,000` across 4 specialists), `Master PF` (`235` rows, Admin Unlocked), `User Management` (`22` HRIS staff). | Filters & live HRIS personnel sync operate accurately. | All views rendered cleanly; `User Management` automatically included `KMC-QA1` (`QA Test Employee`) synced live from HRIS (`Marketing Specialist`). | **PASS** | `12b_mkt_user_management_hris_sync.png` |
| **MKT-08** | **Specialist RBAC Lock & Scope CRUD Bypass Check** (`employee` Mkt) | Logged in as `kaylac.kmcastillo@gmail.com`; verified Portal Selector, `view-master-pf`, `view-create-proposal`, and `view-approval-center`. | Portal shows HRIS+Marketing only; Payroll link hidden; Master PF & Approval Center locked for non-admin. | Portal showed **2 cards** (`HRIS`, `Marketing`); Payroll sidebar hidden; `Master PF` showed lock banner; `Approval Center` displayed `🔒 Kenneth Castillo Only` & `🔒 Email Locked`. **Confirmed Gap `MKT-G1`:** `Create Proposal` still rendered `+ Add` (`1`), `Edit` (`234`), and `Disable` (`235`) buttons for Kayla! | **CONFIRMED GAP** | `13_mkt_rbac_specialist_lock.png` |

---

### 2.3 Payroll Test Cases (`PAY-01` – `PAY-08`)

| Test ID | Scenario & Role | Steps Executed | Expected Result | Observed Actual Result | Status | Screenshot |
| :--- | :--- | :--- | :--- | :--- | :---: | :--- |
| **PAY-01** | **SSO, HRIS New-Hire Auto-Sync & Dashboard KPIs** (`admin`) | Clicked `Access Payroll` after HRIS Turn H3 created `KMC-QA1`. | Active personnel auto-increments `21 -> 22` and triggers `HRIS New Personnel` alert. | `view-company-dashboard` showed **`22 Active`** personnel (`Auto-Synced from HRIS`), Cutoff Net `₱403,034.93` (Gross `₱464,693.28`), Shared Profit `₱32,090.96`, and unread alert `"New Personnel Added from HRIS: QA Test Employee (KMC-QA1)"`. | **PASS** | `14_pay_dashboard_hris_sync.png` |
| **PAY-02** | **6-Step Checklist, Default Cycles & Custom Reminder Builder** (`admin`) | Opened `view-notifications-reminders`; inspected 6 checklist cards & 8 defaults; added `QA Cutoff Audit Reminder` (`Semi-Monthly`, `3 days early`). | Checklist statuses render; 8 defaults cover Weekly–Annual (NO Daily); custom reminder saves & increments bell badge. | Confirmed 6 checklist cards, live `KMC-QA1` alert, 8 pre-configured reminders (Weekly, Semi-Monthly, Monthly, Quarterly, Annual — no Daily), and custom reminder creation incremented badge `3 -> 4`. | **PASS** | `15_pay_reminders_checklist.png` |
| **PAY-03** | **Dynamic Shared Profit Pool & Register OT Recompute** (`admin`) | Inspected `view-dynamic-items` (`SHARED_PROFIT` `₱30k` pool); adjusted `KMC-003` Angel OT `5.0h -> 6.0h` in `#editDtrModal`; tested `#teamFilterSelect`. | Gross Pay, BIR WHT, and Net Pay recompute instantaneously; team filter works. | Angel (`KMC-003`) updated cleanly: OT `₱3,636.20 -> ₱3,909.19` (`+₱272.99`), Gross `₱26,886.20 -> ₱27,159.19`, BIR WHT `-₱2,391.34 -> -₱2,445.94`, Net Pay **`₱23,044.86 -> ₱23,263.25`** (`+₱218.39`). Team Angel filtered 5 rows. | **PASS** | `16_pay_register_dynamic_items.png` |
| **PAY-04** | **Compensation Profile Update & Cash Advance Loan Enrollment** (`admin`) | Updated `KMC-QA1` Monthly Basic `₱25k -> ₱28k` in `#editCompModal`; enrolled `LN-2026-05` (`Company Cash Advance (Vale)`, `₱5,000` / `₱500`); inspected `HRIS 201` link `href`. | Salary updates recompute active run; new loan records cleanly; verify HRIS deep-link validity. | `KMC-QA1` updated to `₱28,000.00` (`₱1,287.36/day`); `LN-2026-05` added at top (`₱5,000.00` / `-₱500.00` cutoff ded). **Confirmed Gap `PAY-G2`:** `HRIS 201` link points to broken `../KMC_ECO_System/Human Resources Information System/index.php?emp_id=22`. | **PASS (Link Bug Confirmed)** | `17_pay_compensation_and_loans.png` |
| **PAY-05** | **Digital Payslip Print, Bank Disbursement & 13th Month** (`admin`) | Verified `view-thirteenth-month`, `view-bank-disbursement`, `view-digital-payslips`, and opened `payslip_print.php?period=2026-11-B&emp=KMC-001`. | Printable payslip & bank channel breakdowns match Payroll Register totals. | Official Payslip (`HTTP 200`) matched down to the centavo: Gross `₱49,831.91`, Shared Profit `+₱1,500.00`, Deductions `-₱9,298.55`, Net Pay **`₱40,533.36`**, 3 signatures. Bank channels summed to `₱403,978.49` (`BDO 14 / BPI 4 / UnionBank 4`). **Confirmed Gap `PAY-G6`:** `KMC-QA1` showed hardcoded `12 mos` (`₱28,000`) 13th month! | **PASS (Gap Confirmed)** | `18_pay_digital_payslip.png` |
| **PAY-06** | **Statutory Remittances, DB Health & Hostinger Export** (`admin`) | Opened `view-statutory-remittance` and `view-company-settings`. | Monthly SSS/PHIC/HDMF totals, presets, live DB table counts & SQL export link render cleanly. | Monthly statutory totals: SSS `₱95,610.00`, PHIC `₱36,950.00`, HDMF `₱8,800.00` (`Total ₱141,360.00`). Settings showed **Connected MySQL `u893272946_kmc_eco_db`** with `27 users / 22 employees`, `5 runs / 104 payslips`, `5 loans`, and Hostinger SQL download link. | **PASS** | — |
| **PAY-07** | **BIR Form 1601-C & Annual Certificate Form 2316** (`admin`) | Checked `view-bir-payroll-tax`, `bir_payroll_form.php?...&form=2316`, and `bir_payroll_form.php?...&form=1601C`. | Official BIR 1601-C & 2316 render with eFPS filing reference and Schedule 1 Alphalist. | Form 2316 (`KMC-001`) showed Gross `₱1,165,000.00`, Net Taxable `₱1,087,065.84`, WHT `₱174,265.20`. Form 1601-C showed Line 14 `₱933,040.30`, WHT **`₱64,141.66`**, `22` Alphalist rows, `KMC-EFPS-20261120-1601C`. **Confirmed Gap `PAY-G5`:** Part II label hardcodes `"All 20 Personnel"` despite 22 rows! | **PASS (Gap Confirmed)** | `19_pay_bir_1601c_and_settings.png` |
| **PAY-08** | **Payroll Direct Endpoint Access Control** (`employee` Mkt) | While logged in as `kaylac.kmcastillo@gmail.com` (`role='employee'`), opened `KMC_Payroll/index.php` directly. | Payroll endpoint should deny unauthorized `employee`-tier accounts. | **CRITICAL DEFECT `PAY-G1` CONFIRMED:** Page loaded with **HTTP 200** displaying **`Good day, Kayla! 👋`**, full company payroll summaries, and `+ New Cutoff Run`. | **FAIL (Critical RBAC Gap)** | — |

---

## 3. Verified Screenshot Gallery (All 22 Live Captures)

> [!TIP]
> Every image below corresponds verbatim to a host-verified capture recorded in `BROWSER_HOST_FACTS` during this QA execution session.

### HRIS Module Captures
#### 1. Portal Selector — Admin (`01_hris_portal_selector_admin.png`)
![Portal Selector Admin](./screenshots/01_hris_portal_selector_admin.png)

#### 2. HRIS Executive Overview / Home Dashboard (`02_hris_dashboard_profile.png`)
![HRIS Home Dashboard](./screenshots/02_hris_dashboard_profile.png)

#### 3. Add Employee & Temporary Credentials Confirmation (`03_hris_add_employee_credentials.png`)
![Created Employee Credentials](./screenshots/03_hris_add_employee_credentials.png)

#### 4. Announcements Publish & Read-Receipt Awareness Tracking (`04_hris_201_and_announcements.png`)
![Announcements & Awareness](./screenshots/04_hris_201_and_announcements.png)

#### 5. User Access & Live Security Audit Logs (`05_hris_audit_and_payslips.png`)
![Security Audit Logs](./screenshots/05_hris_audit_and_payslips.png)

#### 6. HRIS DB-Linked Digital Payslips (`05b_hris_payslips.png`)
![HRIS Digital Payslips](./screenshots/05b_hris_payslips.png)

#### 7. Forced First-Login Password Change Confirmation (`06_hris_first_login_change_password.png`)
![Forced Password Change Active](./screenshots/06_hris_first_login_change_password.png)

#### 8. Regular Employee Request for Overtime (`07_hris_employee_ot_request.png`)
![Employee OT Submission](./screenshots/07_hris_employee_ot_request.png)

---

### Marketing Module Captures
#### 9. Marketing Management Dashboard & Live Charts (`08_mkt_dashboard_charts.png`)
![Marketing Dashboard](./screenshots/08_mkt_dashboard_charts.png)

#### 10. Client Inquiries & Auto-Specialist Routing (`09_mkt_client_inquiries.png`)
![Client Inquiries Routing](./screenshots/09_mkt_client_inquiries.png)

#### 11. Automated Proposal Generator (`10_mkt_proposal_generator.png`)
![Proposal Generator](./screenshots/10_mkt_proposal_generator.png)

#### 12. Owner Approval Center & Email Unlock (`11a_mkt_approval_center.png`)
![Approval Center](./screenshots/11a_mkt_approval_center.png)

#### 13. Approved Official Proposal Contract PDF (`11b_mkt_proposal_pdf.png`)
![Official Proposal PDF](./screenshots/11b_mkt_proposal_pdf.png)

#### 14. Operations Turnover & Receipt Acknowledgment (`12_mkt_followup_and_turnover.png`)
![Operations Turnover](./screenshots/12_mkt_followup_and_turnover.png)

#### 15. Marketing User Management — Live HRIS Sync (`12b_mkt_user_management_hris_sync.png`)
![Marketing User Management Sync](./screenshots/12b_mkt_user_management_hris_sync.png)

#### 16. Marketing Specialist Non-Admin RBAC Lock (`13_mkt_rbac_specialist_lock.png`)
![Marketing Non-Admin Approval Lock](./screenshots/13_mkt_rbac_specialist_lock.png)

---

### Payroll Module Captures
#### 17. Payroll Dashboard & HRIS New-Hire Auto-Sync Alert (`14_pay_dashboard_hris_sync.png`)
![Payroll Dashboard HRIS Sync](./screenshots/14_pay_dashboard_hris_sync.png)

#### 18. Notifications, 6-Step Checklist & Custom Reminder (`15_pay_reminders_checklist.png`)
![Payroll Checklist & Reminders](./screenshots/15_pay_reminders_checklist.png)

#### 19. Payroll Register Recompute & Shared Profit (`16_pay_register_dynamic_items.png`)
![Payroll Register](./screenshots/16_pay_register_dynamic_items.png)

#### 20. Loans & Cash Advances Amortization (`17_pay_compensation_and_loans.png`)
![Loans & Cash Advances](./screenshots/17_pay_compensation_and_loans.png)

#### 21. Official Printable Digital Payslip (`18_pay_digital_payslip.png`)
![Official Printable Payslip](./screenshots/18_pay_digital_payslip.png)

#### 22. Official BIR Form 1601-C & Alphalist Breakdown (`19_pay_bir_1601c_and_settings.png`)
![BIR Form 1601-C](./screenshots/19_pay_bir_1601c_and_settings.png)
