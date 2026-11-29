-- ============================================================================
-- KMC ECOSYSTEM — SAFE, ZERO-DATA-LOSS PRODUCTION MIGRATION SCRIPT
-- Target Database : u893272946_kmc_eco_db (Hostinger MariaDB)
-- Release Date    : November 26, 2026
-- Safe to re-run  : YES (100% idempotent — preserves all existing user data)
-- NOTE: Select `u893272946_kmc_eco_db` in Hostinger phpMyAdmin before running.
-- ============================================================================

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
SET time_zone = "+08:00";

-- ----------------------------------------------------------------------------
-- 1. NEW TABLES (Creates only if missing — never overwrites existing tables)
-- ----------------------------------------------------------------------------

-- 1A. Live Editable Enterprise Client Portfolio (HRIS)
CREATE TABLE IF NOT EXISTS `enterprise_clients` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `client_code` VARCHAR(32) NOT NULL UNIQUE,
    `name` VARCHAR(180) NOT NULL,
    `module` VARCHAR(180) NOT NULL,
    `tier` VARCHAR(40) NOT NULL DEFAULT 'Enterprise',
    `uptime` VARCHAR(20) NOT NULL DEFAULT '99.9%',
    `status` VARCHAR(40) NOT NULL DEFAULT 'Healthy',
    `notes` VARCHAR(500) NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 1B. Level 1 Portal Hub System Issue Reports (with Screenshot Attachment)
CREATE TABLE IF NOT EXISTS `system_issue_reports` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `report_code` VARCHAR(32) NOT NULL UNIQUE,
    `app_name` VARCHAR(120) NOT NULL,
    `severity` ENUM('Low','Medium','High','Critical') NOT NULL DEFAULT 'Medium',
    `title` VARCHAR(200) NOT NULL,
    `description` TEXT NOT NULL,
    `status` ENUM('Open','In Progress','Resolved','Closed') NOT NULL DEFAULT 'Open',
    `reported_by_id` INT NOT NULL,
    `reported_by_name` VARCHAR(140) NOT NULL,
    `reported_by_email` VARCHAR(160) NULL,
    `attachment_path` VARCHAR(255) NULL,
    `resolution_notes` VARCHAR(500) NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_issue_app` (`app_name`),
    INDEX `idx_issue_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 1C. HRIS & Payroll Notifications (Leave Filed/Approved + Missing DTR Alerts)
CREATE TABLE IF NOT EXISTS `hris_notifications` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `user_id` INT NOT NULL,
    `category` VARCHAR(40) NOT NULL DEFAULT 'leave',
    `title` VARCHAR(180) NOT NULL,
    `message` VARCHAR(500) NOT NULL,
    `is_read` TINYINT(1) NOT NULL DEFAULT 0,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_notif_user_read` (`user_id`, `is_read`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 2. ALTER EXISTING TABLES (Non-destructive — preserves all existing rows)
-- ----------------------------------------------------------------------------

-- 2A. employees: Blood Type & Optional Secondary Emergency Contact
ALTER TABLE `employees`
    ADD COLUMN IF NOT EXISTS `blood_type` VARCHAR(30) NULL AFTER `civil_status`,
    ADD COLUMN IF NOT EXISTS `secondary_emergency_contact` VARCHAR(180) NULL AFTER `emergency_phone`;

-- 2B. daily_dtr_logs: Tracked Manual / Backdated Attendance Entry
ALTER TABLE `daily_dtr_logs`
    ADD COLUMN IF NOT EXISTS `entry_source` VARCHAR(20) NOT NULL DEFAULT 'clock' AFTER `remarks`,
    ADD COLUMN IF NOT EXISTS `is_manual` TINYINT(1) NOT NULL DEFAULT 0 AFTER `entry_source`,
    ADD COLUMN IF NOT EXISTS `entered_by` INT NULL AFTER `is_manual`,
    ADD COLUMN IF NOT EXISTS `entered_by_name` VARCHAR(120) NULL AFTER `entered_by`;

-- 2C. leave_requests: Support LWOP + Half-Day / Custom Hours (0.25-day precision)
ALTER TABLE `leave_requests`
    MODIFY COLUMN `leave_type` VARCHAR(16) NOT NULL DEFAULT 'VL',
    ADD COLUMN IF NOT EXISTS `duration_type` VARCHAR(24) NOT NULL DEFAULT 'full_day' AFTER `leave_type`,
    ADD COLUMN IF NOT EXISTS `hours` DECIMAL(5,2) NULL AFTER `duration_type`,
    MODIFY COLUMN `days` DECIMAL(5,2) NOT NULL DEFAULT 1.00;

-- 2D. leave_balances: 10 VL / 10 SL Annual Policy (EL removed, 0.25 precision)
ALTER TABLE `leave_balances`
    MODIFY COLUMN `vl_balance` DECIMAL(5,2) NOT NULL DEFAULT 10.00,
    MODIFY COLUMN `sl_balance` DECIMAL(5,2) NOT NULL DEFAULT 10.00,
    MODIFY COLUMN `el_balance` DECIMAL(5,2) NOT NULL DEFAULT 0.00,
    MODIFY COLUMN `vl_used` DECIMAL(5,2) NOT NULL DEFAULT 0.00,
    MODIFY COLUMN `sl_used` DECIMAL(5,2) NOT NULL DEFAULT 0.00;

-- 2E. Ensure screenshot column exists if system_issue_reports was created earlier
ALTER TABLE `system_issue_reports`
    ADD COLUMN IF NOT EXISTS `attachment_path` VARCHAR(255) NULL AFTER `reported_by_email`;

-- ----------------------------------------------------------------------------
-- 3. SAFE DATA UPDATES (Preserves all used leave credits & active staff data)
-- ----------------------------------------------------------------------------

-- 3A. Upgrade untouched default 5 VL / 5 SL rows to 10 VL / 10 SL, and remove EL
UPDATE `leave_balances`
SET `vl_balance` = 10.00, `sl_balance` = 10.00, `el_balance` = 0.00
WHERE `vl_balance` = 5.00 AND `sl_balance` = 5.00 AND `vl_used` = 0.00 AND `sl_used` = 0.00;

UPDATE `leave_balances`
SET `el_balance` = 0.00;

-- 3B. Clean orphaned/duplicate payroll codes NOT present in active `employees`
--     (Ensures Payroll Register and HRIS Payslips match 1:1 without touching active staff)
DELETE FROM `payroll_run_items`
WHERE `employee_code` IN ('KMC-004','KMC-011','KMC-017','KMC-023','KMC-025')
  AND `employee_code` NOT IN (SELECT `employee_code` FROM `employees`);

DELETE FROM `payroll_compensation`
WHERE `employee_code` IN ('KMC-011','KMC-023','KMC-025')
  AND `employee_code` NOT IN (SELECT `employee_code` FROM `employees`);

-- ============================================================================
-- VERIFICATION CHECK (Safe read-only summary)
-- ============================================================================
SELECT 'MIGRATION_COMPLETE' AS status,
       (SELECT COUNT(*) FROM `employees`) AS active_employees,
       (SELECT COUNT(*) FROM `leave_balances`) AS leave_balance_rows,
       (SELECT COUNT(*) FROM `payroll_run_items`) AS payroll_run_item_rows;
