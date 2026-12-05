-- ============================================================================
-- KMC ECOSYSTEM — SAFE ADDITIVE SCHEMA MIGRATION (FROM NEW CLIENT UPDATE)
-- 100% Idempotent (Safe to run multiple times on Hostinger phpMyAdmin)
-- Zero Data Loss: Creates missing tables/columns/indexes only.
-- ============================================================================

SET @db := DATABASE();

-- 1. billing_advances (Client Advances / Out-of-Pocket Reimbursements)
CREATE TABLE IF NOT EXISTS billing_advances (
    id INT AUTO_INCREMENT PRIMARY KEY,
    billing_id INT NOT NULL,
    engagement_id INT NOT NULL,
    client_id INT NOT NULL,
    category VARCHAR(60) NOT NULL DEFAULT 'Government / BIR / SEC Fee',
    description VARCHAR(255) NOT NULL,
    amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    receipt_ref VARCHAR(120) NULL,
    status VARCHAR(30) NOT NULL DEFAULT 'Pending Validation',
    added_by INT NOT NULL DEFAULT 0,
    added_by_name VARCHAR(150) NOT NULL DEFAULT '',
    validated_by INT NULL,
    validated_by_name VARCHAR(150) NULL,
    validation_notes TEXT NULL,
    validated_at DATETIME NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_adv_billing (billing_id),
    INDEX idx_adv_client (client_id),
    INDEX idx_adv_eng (engagement_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. ops_billing_ledger additive columns (advances_amount, advances_note, collection_remarks)
SET @sql := (SELECT IF(
    EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='ops_billing_ledger' AND COLUMN_NAME='advances_amount'),
    'SELECT 1',
    'ALTER TABLE ops_billing_ledger ADD COLUMN advances_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00'
));
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := (SELECT IF(
    EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='ops_billing_ledger' AND COLUMN_NAME='advances_note'),
    'SELECT 1',
    'ALTER TABLE ops_billing_ledger ADD COLUMN advances_note TEXT NULL'
));
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := (SELECT IF(
    EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='ops_billing_ledger' AND COLUMN_NAME='collection_remarks'),
    'SELECT 1',
    'ALTER TABLE ops_billing_ledger ADD COLUMN collection_remarks VARCHAR(255) NULL'
));
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 3. Accounts Payable & Disbursement Module tables
CREATE TABLE IF NOT EXISTS ap_disbursements (
    id INT AUTO_INCREMENT PRIMARY KEY,
    voucher_no VARCHAR(40) NOT NULL UNIQUE,
    payee_name VARCHAR(200) NOT NULL,
    payee_type VARCHAR(60) NOT NULL DEFAULT 'Vendor / Supplier',
    category VARCHAR(80) NOT NULL DEFAULT 'Operating Expense',
    description TEXT NOT NULL,
    amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    due_date DATE NULL,
    payment_method VARCHAR(60) NOT NULL DEFAULT 'Bank Transfer',
    reference_no VARCHAR(120) NULL,
    client_id INT NULL,
    engagement_id INT NULL,
    billing_id INT NULL,
    is_client_reimbursable TINYINT(1) NOT NULL DEFAULT 0,
    client_funding_status VARCHAR(40) NOT NULL DEFAULT 'N/A',
    status VARCHAR(40) NOT NULL DEFAULT 'Pending Approval',
    requested_by INT NOT NULL DEFAULT 0,
    requested_by_name VARCHAR(150) NOT NULL DEFAULT '',
    approved_by INT NULL,
    approved_by_name VARCHAR(150) NULL,
    approved_at DATETIME NULL,
    paid_by INT NULL,
    paid_by_name VARCHAR(150) NULL,
    paid_at DATETIME NULL,
    proof_file VARCHAR(255) NULL,
    remarks TEXT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_ap_status (status),
    INDEX idx_ap_client (client_id),
    INDEX idx_ap_due (due_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ap_recurring_obligations (
    id INT AUTO_INCREMENT PRIMARY KEY,
    obligation_name VARCHAR(200) NOT NULL,
    payee_name VARCHAR(200) NOT NULL,
    category VARCHAR(80) NOT NULL DEFAULT 'Utilities & Rent',
    frequency VARCHAR(30) NOT NULL DEFAULT 'Monthly',
    amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    due_day INT NOT NULL DEFAULT 15,
    next_due_date DATE NULL,
    status VARCHAR(30) NOT NULL DEFAULT 'Active',
    notes TEXT NULL,
    created_by INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. Billing SMTP Failed Email Retry Queue
CREATE TABLE IF NOT EXISTS billing_email_failures (
    id INT AUTO_INCREMENT PRIMARY KEY,
    billing_id INT NOT NULL,
    soa_no VARCHAR(40) NOT NULL,
    client_name VARCHAR(200) NOT NULL DEFAULT '',
    to_email VARCHAR(180) NOT NULL,
    cc_emails VARCHAR(255) NULL,
    subject VARCHAR(255) NOT NULL,
    payment_terms VARCHAR(120) NULL,
    due_date DATE NULL,
    custom_note TEXT NULL,
    error_message VARCHAR(255) NULL,
    retry_count INT NOT NULL DEFAULT 0,
    status VARCHAR(20) NOT NULL DEFAULT 'Failed',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_bef_status (status),
    INDEX idx_bef_bill (billing_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. Performance Composite Indexes (idempotent)
SET @sql := (SELECT IF(
    EXISTS(SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='ops_billing_ledger' AND INDEX_NAME='idx_ops_bill_client_status'),
    'SELECT 1',
    'ALTER TABLE ops_billing_ledger ADD INDEX idx_ops_bill_client_status (client_id, payment_status)'
));
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := (SELECT IF(
    EXISTS(SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='ops_engagements' AND INDEX_NAME='idx_ops_eng_svc_stage'),
    'SELECT 1',
    'ALTER TABLE ops_engagements ADD INDEX idx_ops_eng_svc_stage (service_line, stage_no)'
));
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SELECT 'KMC Client-Update Safe Migration Completed Successfully' AS result;
