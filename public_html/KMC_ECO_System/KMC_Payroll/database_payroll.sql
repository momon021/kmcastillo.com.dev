-- =====================================================================================
-- GENERIC & ENTERPRISE PAYROLL SYSTEM — RELATIONAL MYSQL TABLES
-- =====================================================================================
-- Directly linked to the HRIS `employees` table with Dynamic Pay Items (Shared Profit,
-- Commissions, Custom Allowances/Deductions) and Payroll Team Notifications & Reminders.
-- =====================================================================================

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
SET time_zone = "+08:00";
SET NAMES utf8mb4;

-- 1. GENERIC COMPANY & STATUTORY CONFIGURATION TABLE
CREATE TABLE IF NOT EXISTS `payroll_company_settings` (
  `id` TINYINT UNSIGNED NOT NULL PRIMARY KEY DEFAULT 1,
  `company_name` VARCHAR(190) NOT NULL DEFAULT 'K.M. CASTILLO TAX AND ACCOUNTING SERVICES',
  `brand_subtitle` VARCHAR(120) NOT NULL DEFAULT 'HRIS-Linked Enterprise Payroll',
  `pay_frequency` VARCHAR(40) NOT NULL DEFAULT 'Semi-Monthly',
  `tin` VARCHAR(50) NOT NULL DEFAULT '009-884-219-000',
  `rdo_code` VARCHAR(80) NOT NULL DEFAULT '043 - Pasig / Metro Manila',
  `sss_er_no` VARCHAR(50) NOT NULL DEFAULT '03-9182736-4',
  `phic_er_no` VARCHAR(50) NOT NULL DEFAULT '00-192837465-1',
  `hdmf_er_no` VARCHAR(50) NOT NULL DEFAULT '2019-8827-1920',
  `address` VARCHAR(255) NOT NULL DEFAULT '262 General Luna, Malabon City, Metro Manila',
  `funding_bank` VARCHAR(190) NOT NULL DEFAULT 'BDO Unibank — Corporate Payroll Account #0045-8800-0001',
  `signatory_prepared` VARCHAR(150) NOT NULL DEFAULT 'Ace & Kayla (Payroll & Disbursement Team)',
  `signatory_approved` VARCHAR(150) NOT NULL DEFAULT 'Kenneth Castillo / Monica Castillo (Management)',
  `work_days_per_year` INT NOT NULL DEFAULT 261,
  `cutoff_standard_days` DECIMAL(5,2) NOT NULL DEFAULT 11.00,
  `ot_regular_multiplier` DECIMAL(5,2) NOT NULL DEFAULT 1.25,
  `holiday_multiplier` DECIMAL(5,2) NOT NULL DEFAULT 1.30,
  `night_diff_percent` DECIMAL(5,2) NOT NULL DEFAULT 10.00,
  `phic_rate_percent` DECIMAL(5,2) NOT NULL DEFAULT 5.00,
  `hdmf_max_ee` DECIMAL(10,2) NOT NULL DEFAULT 200.00,
  `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. EMPLOYEE PAYROLL & COMPENSATION TABLE (LINKED TO HRIS `employees` TABLE)
CREATE TABLE IF NOT EXISTS `payroll_compensation` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `hris_employee_id` INT UNSIGNED NULL,
  `employee_code` VARCHAR(30) NOT NULL UNIQUE,
  `full_name` VARCHAR(190) NOT NULL,
  `email` VARCHAR(190) NOT NULL,
  `department` VARCHAR(150) NOT NULL,
  `position` VARCHAR(150) NOT NULL,
  `role_level` VARCHAR(40) NOT NULL DEFAULT 'member',
  `employment_status` VARCHAR(50) NOT NULL DEFAULT 'Regular',
  `tax_status` VARCHAR(40) NOT NULL DEFAULT 'Regular Taxable',
  `date_hired` DATE NULL,
  `monthly_basic` DECIMAL(14,2) NOT NULL DEFAULT 25000.00,
  `de_minimis` DECIMAL(14,2) NOT NULL DEFAULT 2200.00,
  `taxable_allowance` DECIMAL(14,2) NOT NULL DEFAULT 500.00,
  `bank_name` VARCHAR(100) NOT NULL DEFAULT 'BDO Unibank',
  `account_no` VARCHAR(80) NOT NULL DEFAULT '',
  `tin` VARCHAR(50) NULL,
  `sss` VARCHAR(50) NULL,
  `philhealth` VARCHAR(50) NULL,
  `pagibig` VARCHAR(50) NULL,
  `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX `idx_payroll_hris_emp`(`hris_employee_id`),
  CONSTRAINT `fk_payroll_hris_employee` FOREIGN KEY (`hris_employee_id`) REFERENCES `employees`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. DYNAMIC PAYROLL ITEMS TABLE (E.G. SHARED PROFIT, COMMISSIONS, CUSTOM ALLOWANCES/DEDUCTIONS)
CREATE TABLE IF NOT EXISTS `payroll_custom_items` (
  `item_code` VARCHAR(50) NOT NULL PRIMARY KEY,
  `item_name` VARCHAR(120) NOT NULL,
  `category` ENUM('earning_taxable','earning_nontaxable','deduction') NOT NULL DEFAULT 'earning_taxable',
  `calc_mode` ENUM('fixed','percent_basic','profit_pool_share') NOT NULL DEFAULT 'fixed',
  `default_value` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `pool_amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. PAYROLL CUTOFF RUNS TABLE
CREATE TABLE IF NOT EXISTS `payroll_runs` (
  `period_code` VARCHAR(40) NOT NULL PRIMARY KEY,
  `period_label` VARCHAR(150) NOT NULL,
  `pay_date` DATE NOT NULL,
  `status` VARCHAR(40) NOT NULL DEFAULT 'Approved',
  `headcount` INT UNSIGNED NOT NULL DEFAULT 0,
  `total_gross` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `total_deductions` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `total_net` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. PAYROLL RUN LINE ITEMS TABLE
CREATE TABLE IF NOT EXISTS `payroll_run_items` (
  `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `period_code` VARCHAR(40) NOT NULL,
  `employee_code` VARCHAR(30) NOT NULL,
  `days_worked` DECIMAL(6,2) NOT NULL DEFAULT 11.00,
  `ot_hours` DECIMAL(6,2) NOT NULL DEFAULT 0.00,
  `holiday_hours` DECIMAL(6,2) NOT NULL DEFAULT 0.00,
  `night_diff_hours` DECIMAL(6,2) NOT NULL DEFAULT 0.00,
  `paid_leave_days` DECIMAL(6,2) NOT NULL DEFAULT 0.00,
  `late_mins` INT NOT NULL DEFAULT 0,
  `bonus_incentive` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `other_deduction` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `dynamic_items_json` TEXT NULL,
  `remarks` VARCHAR(255) NULL,
  `semi_basic` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `overtime_pay` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `holiday_pay` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `taxable_allowance` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `de_minimis` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `tardiness_ded` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `gross_pay` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `sss_ee` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `sss_er` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `sss_ec` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `phic_ee` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `phic_er` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `hdmf_ee` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `hdmf_er` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `taxable_income` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `bir_wht` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `loan_ded` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `total_deductions` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `net_pay` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `line_status` VARCHAR(40) NOT NULL DEFAULT 'Computed',
  UNIQUE KEY `uk_period_emp` (`period_code`, `employee_code`),
  CONSTRAINT `fk_item_run` FOREIGN KEY (`period_code`) REFERENCES `payroll_runs`(`period_code`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 6. EMPLOYEE LOANS & CASH ADVANCES TABLE
CREATE TABLE IF NOT EXISTS `payroll_loans` (
  `loan_id` VARCHAR(40) NOT NULL PRIMARY KEY,
  `employee_code` VARCHAR(30) NOT NULL,
  `employee_name` VARCHAR(190) NOT NULL,
  `loan_type` VARCHAR(100) NOT NULL,
  `principal` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `balance` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `cutoff_amortization` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `start_date` DATE NOT NULL,
  `status` VARCHAR(40) NOT NULL DEFAULT 'Active',
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 7. BANK DISBURSEMENT BATCH LOGS TABLE
CREATE TABLE IF NOT EXISTS `payroll_disbursements` (
  `batch_id` VARCHAR(50) NOT NULL PRIMARY KEY,
  `period_code` VARCHAR(40) NOT NULL,
  `period_label` VARCHAR(150) NOT NULL,
  `bank_channels` VARCHAR(190) NOT NULL,
  `headcount` INT UNSIGNED NOT NULL DEFAULT 0,
  `total_net` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `prepared_by` VARCHAR(150) NOT NULL,
  `approved_by` VARCHAR(150) NOT NULL,
  `status` VARCHAR(80) NOT NULL DEFAULT 'Disbursed & Verified',
  `disbursed_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 8. PAYROLL TEAM NOTIFICATIONS, RECURRING CYCLES & PRE-REMINDERS TABLE
CREATE TABLE IF NOT EXISTS `payroll_notifications` (
  `notif_id` VARCHAR(40) NOT NULL PRIMARY KEY,
  `category` VARCHAR(60) NOT NULL DEFAULT 'Cutoff Reminder',
  `frequency` VARCHAR(40) NOT NULL DEFAULT 'Monthly',
  `pre_remind_days` INT NOT NULL DEFAULT 3,
  `priority` VARCHAR(30) NOT NULL DEFAULT 'High',
  `title` VARCHAR(190) NOT NULL,
  `message` TEXT NOT NULL,
  `action_steps` TEXT NULL,
  `target_view` VARCHAR(80) NULL DEFAULT 'view-payroll-register',
  `due_date` VARCHAR(40) NULL,
  `is_default` TINYINT(1) NOT NULL DEFAULT 0,
  `is_read` TINYINT(1) NOT NULL DEFAULT 0,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
