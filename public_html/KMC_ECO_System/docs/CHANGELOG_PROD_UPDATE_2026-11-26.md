# KMC Ecosystem — Production Update Change Log & Database Migrations

**Release Date:** November 26, 2026  
**Baseline:** Production Backup (`C:\xampp\htdocs\kmcastillo.com\public_html\`)  
**Target Production Databases:** `u893272946_kmc_eco_db` (KMC Ecosystem) · `u893272946_KMC_DB_Tire` (No schema changes)

---

## 1. Exact Files Modified (Upload List for Hostinger `public_html/`)

| # | Module | Relative Path from `public_html/` | Summary of Changes |
|---|---|---|---|
| 1 | **Portal Hub** | `KMC_ECO_System/Human Resources Information System/portal_select.php` | Added Level 1-only **Issue Reports** page (`?view=reports`) with Application selector, Severity, Status updater, Delete, and **Screenshot / Image Upload** (`assets/issue_uploads/`). |
| 2 | **Access Control** | `KMC_ECO_System/Human Resources Information System/access_control.php` | Added **Issue Reports (`L1`)** link to sidebar so it stays visible when switching to Access Control. |
| 3 | **HRIS Core** | `KMC_ECO_System/Human Resources Information System/config.php` | Added `kmc_hris_ensure_clients_table()` and `kmc_hris_get_clients()` for live MySQL Enterprise Client Portfolio. |
| 4 | **HRIS API** | `KMC_ECO_System/Human Resources Information System/api.php` | Added `blood_type` & `secondary_emergency_contact` profile edit support; added `save_client` & `delete_client` CRUD endpoints; added `submit_issue_report` / `update_issue_report` / `delete_issue_report` (Level 1 only). |
| 5 | **HRIS Leave API** | `KMC_ECO_System/Human Resources Information System/leave_api.php` | Updated defaults to **10 VL / 10 SL**; removed **EL**; added **LWOP**; added **Full Day / Half Day / Custom Hours** duration calculation; added **Admin File Leave for Staff** (`admin_file_leave`); added **Manual & CSV Balance Adjustment** (`admin_adjust_balance`, `admin_import_balances`, `download_template`); added live Leave Filed/Approved notifications & **Check All / Mark Read** (`mark_notifications_read`). |
| 6 | **HRIS DTR API** | `KMC_ECO_System/Human Resources Information System/dtr_api.php` | Implemented **8:00–8:15 AM Flexi-Grace** (0 late if out 5:00–5:15 PM; undertime if early out) & **8:16 AM+ Late** rule (`kmc_compute_dtr_tardiness()`); added **Tracked Manual / Backdated DTR Entry** (`manual_entry` with `is_manual`, `entry_source`, `entered_by`, `entered_by_name`). |
| 7 | **HRIS GPS Visits** | `KMC_ECO_System/Human Resources Information System/attendance_api.php` | Fixed 8-hour UTC timestamp offset by enforcing `Asia/Manila` PHP timestamps (`date('Y-m-d H:i:s')`) instead of MySQL `NOW()`. |
| 8 | **HRIS UI** | `KMC_ECO_System/Human Resources Information System/index.php` | Dynamic Birthday & Age; Blood Type & Secondary Emergency Contact in Edit modal; removed fake Emergency Contact defaults; 10 VL / 10 SL (no EL); LWOP + Hours/Half-Day leave modal; Admin File Leave for Staff; Admin SL/VL Balance Adjustment + CSV import; Top-Bar Notification Bell with **Check All**; Cutoff DTR Calendar (1–15 / 16–End) + Missing Past-Date Alerts + Tracked Manual DTR; Editable Client Portfolio CRUD; removed legacy Payslip name-remapping & fake fallback; hide unapproved `Draft` payslips until approved on Payroll. |
| 9 | **HRIS Frontend JS** | `KMC_ECO_System/Human Resources Information System/assets/app.js` | Global tab & scroll position persistence across reloads (no jumping back to Dashboard); removed legacy `#notifBellBtn` redirect to Announcements. |
| 10 | **Payroll Engine** | `KMC_ECO_System/KMC_Payroll/payroll_engine.php` | Synced live HRIS `daily_dtr_logs.late_mins` into Payroll tardiness deductions; added `kmc_payroll_audit_cutoff_dtr()` and `kmc_payroll_apply_dtr_deductions()` (auto-deduct Missing DTR & LWOP from Basic Pay, per-employee "Proceed without DTR" waiver, HRIS Missing DTR notifications). |
| 11 | **Payroll UI & Payslip** | `KMC_ECO_System/KMC_Payroll/index.php`, `KMC_ECO_System/KMC_Payroll/payslip_print.php`, `KMC_ECO_System/KMC_Payroll/assets/app.js` | Added `LESS: TARDINESS` column to Payroll Register; added **Missing DTR Alert Banner & Approval Modal** (Deduct Basic Pay vs Proceed without DTR); added **Reopen Cutoff (Draft)**; itemized **Absent / Missing DTR / LWOP** on Payslips; blocked non-admin direct access to unapproved `Draft` payslips; upgraded DTR tab with Absent/Missing DTR & Total Deductions; simplified Notifications & Reminders into a 3-tab inbox; fixed tab/scroll persistence (no jumping back to Payslip). |
| 12 | **Marketing / CRM** | `KMC_ECO_System/CRM_and_Proposal_Pipeline/index.php` | Added **Proposal Deletion** (`delete_proposal`) with confirmation; upgraded **Pipeline & Monthly Trend Analytics** with **Engaged / Pending / Closed + Trendline + Custom Filters**; added **Dashboard View Options** with **Save My Options** per user. |

*(New writable directory on server: `KMC_ECO_System/Human Resources Information System/assets/issue_uploads/` — auto-created on first image upload.)*

---

## 2. Database Changes (`u893272946_kmc_eco_db`)

> **Note:** All new tables and column additions are **auto-bootstrapped by PHP** on first page load/API call (`CREATE TABLE IF NOT EXISTS` / `SHOW COLUMNS` + `ALTER TABLE`). The SQL script below is provided for explicit DBA review or manual execution in Hostinger phpMyAdmin.  
> **Tire Inventory (`u893272946_KMC_DB_Tire`):** **No schema changes.**

### A. New Tables Added

```sql
-- 1. Live Editable Enterprise Client Portfolio (HRIS)
CREATE TABLE IF NOT EXISTS enterprise_clients (
    id INT AUTO_INCREMENT PRIMARY KEY,
    client_code VARCHAR(32) NOT NULL UNIQUE,
    name VARCHAR(180) NOT NULL,
    module VARCHAR(180) NOT NULL,
    tier VARCHAR(40) NOT NULL DEFAULT 'Enterprise',
    uptime VARCHAR(20) NOT NULL DEFAULT '99.9%',
    status VARCHAR(40) NOT NULL DEFAULT 'Healthy',
    notes VARCHAR(500) NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. Level 1 Portal Hub System Issue Reports (with Screenshot Attachment)
CREATE TABLE IF NOT EXISTS system_issue_reports (
    id INT AUTO_INCREMENT PRIMARY KEY,
    report_code VARCHAR(32) NOT NULL UNIQUE,
    app_name VARCHAR(120) NOT NULL,
    severity ENUM('Low','Medium','High','Critical') NOT NULL DEFAULT 'Medium',
    title VARCHAR(200) NOT NULL,
    description TEXT NOT NULL,
    status ENUM('Open','In Progress','Resolved','Closed') NOT NULL DEFAULT 'Open',
    reported_by_id INT NOT NULL,
    reported_by_name VARCHAR(140) NOT NULL,
    reported_by_email VARCHAR(160) NULL,
    attachment_path VARCHAR(255) NULL,
    resolution_notes VARCHAR(500) NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_issue_app (app_name),
    INDEX idx_issue_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. HRIS & Payroll User Notifications (Leave Filed/Approved, Missing DTR Notices)
CREATE TABLE IF NOT EXISTS hris_notifications (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    category VARCHAR(40) NOT NULL DEFAULT 'leave',
    title VARCHAR(180) NOT NULL,
    message VARCHAR(500) NOT NULL,
    is_read TINYINT(1) NOT NULL DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_notif_user_read (user_id, is_read)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

### B. Existing Tables Altered (Columns Added / Modified)

```sql
-- 1. employees: Blood Type & Secondary Emergency Contact
ALTER TABLE employees
    ADD COLUMN blood_type VARCHAR(30) NULL AFTER civil_status,
    ADD COLUMN secondary_emergency_contact VARCHAR(180) NULL AFTER emergency_phone;

-- 2. daily_dtr_logs: Tracked Manual / Backdated Attendance Entry
ALTER TABLE daily_dtr_logs
    ADD COLUMN entry_source VARCHAR(20) NOT NULL DEFAULT 'clock' AFTER remarks,
    ADD COLUMN is_manual TINYINT(1) NOT NULL DEFAULT 0 AFTER entry_source,
    ADD COLUMN entered_by INT NULL AFTER is_manual,
    ADD COLUMN entered_by_name VARCHAR(120) NULL AFTER entered_by;

-- 3. leave_requests: Support LWOP + Half-Day / Custom Hours Duration
ALTER TABLE leave_requests
    MODIFY COLUMN leave_type VARCHAR(16) NOT NULL DEFAULT 'VL',
    ADD COLUMN duration_type VARCHAR(24) NOT NULL DEFAULT 'full_day' AFTER leave_type,
    ADD COLUMN hours DECIMAL(5,2) NULL AFTER duration_type,
    MODIFY COLUMN days DECIMAL(5,2) NOT NULL DEFAULT 1.00;

-- 4. leave_balances: 10 VL / 10 SL Annual Policy (Remove EL, support 0.25 day precision)
ALTER TABLE leave_balances
    MODIFY COLUMN vl_balance DECIMAL(5,2) NOT NULL DEFAULT 10.00,
    MODIFY COLUMN sl_balance DECIMAL(5,2) NOT NULL DEFAULT 10.00,
    MODIFY COLUMN el_balance DECIMAL(5,2) NOT NULL DEFAULT 0.00,
    MODIFY COLUMN vl_used DECIMAL(5,2) NOT NULL DEFAULT 0.00,
    MODIFY COLUMN sl_used DECIMAL(5,2) NOT NULL DEFAULT 0.00;
```

### C. Recommended Data Migration / Cleanup SQL (Run Once on Production)

```sql
-- 1. Upgrade untouched default 5 VL / 5 SL balances to 10 VL / 10 SL and zero out EL
UPDATE leave_balances
SET vl_balance = 10.00, sl_balance = 10.00, el_balance = 0.00
WHERE vl_balance = 5.00 AND sl_balance = 5.00 AND vl_used = 0.00 AND sl_used = 0.00;

UPDATE leave_balances SET el_balance = 0.00;

-- 2. Remove orphaned/duplicate payroll rows so Payroll Register & Payslips match 1:1
DELETE FROM payroll_run_items WHERE employee_code IN ('KMC-004','KMC-011','KMC-017','KMC-023','KMC-025');
DELETE FROM payroll_compensation WHERE employee_code IN ('KMC-011','KMC-023','KMC-025');
```

---

## 3. Hostinger Production Deployment Checklist

1. **Back up** `u893272946_kmc_eco_db` before uploading files.
2. **Upload** only the 13 modified PHP/JS files listed in Section 1 (do **NOT** overwrite `KMC_Payroll/data/payroll_store.json` or `CRM_and_Proposal_Pipeline/data/marketing_module_store.json` on production).
3. **Run Section 2C Data Migration SQL** once in Hostinger phpMyAdmin (Sections 2A & 2B auto-run safely via PHP, or may be run manually beforehand).
4. **Verify permissions** on `KMC_ECO_System/Human Resources Information System/assets/issue_uploads/` (`0755`) for Issue Report screenshots.
5. **Do NOT push** local QA test accounts (`test.admin@kmcastillo.com`, `test.staff@kmcastillo.com`) or QA test issue report `ISS-202611-002` to production.
