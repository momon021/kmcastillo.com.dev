-- =============================================================================
-- KMC ECOSYSTEM — SAFE MANUAL PRODUCTION SCHEMA MIGRATION (v2.0)
-- =============================================================================
-- Target Database : u893272946_kmc_eco_db (Hostinger phpMyAdmin)
-- Execution Mode  : MANUAL (Import directly in phpMyAdmin -> SQL / Import tab)
-- Safety Guarantee:
--   * 100% ADDITIVE & IDEMPOTENT (uses CREATE TABLE IF NOT EXISTS +
--     INFORMATION_SCHEMA checks — safe to run multiple times without errors).
--   * NEVER drops tables, columns, or deletes any existing production data.
--   * Compatible with MariaDB 10.x and MySQL 5.7/8.0 (no stored procedures or
--     DELIMITER changes required).
-- =============================================================================

SET NAMES utf8mb4;

-- -----------------------------------------------------------------------------
-- 1. CORE OPERATIONS, BILLING & COLLECTION TABLES (CREATE IF NOT EXISTS)
-- -----------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS ops_user_permissions (
    user_id INT PRIMARY KEY,
    ops_role VARCHAR(80) NOT NULL DEFAULT 'Associate / Specialist',
    departments_json TEXT NOT NULL,
    can_approve TINYINT(1) NOT NULL DEFAULT 0,
    can_manage_users TINYINT(1) NOT NULL DEFAULT 0,
    can_waive_dp TINYINT(1) NOT NULL DEFAULT 0,
    updated_by INT NULL,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ops_clients (
    id INT AUTO_INCREMENT PRIMARY KEY,
    client_code VARCHAR(40) NOT NULL UNIQUE,
    name VARCHAR(200) NOT NULL,
    trade_name VARCHAR(200) NULL,
    tin VARCHAR(50) NULL,
    rdo_code VARCHAR(30) NULL,
    business_type VARCHAR(80) NOT NULL DEFAULT 'Corporation',
    vat_status VARCHAR(60) NOT NULL DEFAULT 'VAT Registered',
    sec_dti_no VARCHAR(80) NULL,
    contact_person VARCHAR(150) NULL,
    contact_email VARCHAR(150) NULL,
    contact_phone VARCHAR(60) NULL,
    address VARCHAR(300) NULL,
    google_drive_url VARCHAR(500) NULL,
    client_gc_link VARCHAR(300) NULL,
    billing_terms VARCHAR(80) NOT NULL DEFAULT 'Monthly Retainer',
    retainer_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    assigned_tl_user_id INT NULL,
    status VARCHAR(40) NOT NULL DEFAULT 'Active',
    date_acquired DATE NULL,
    notes TEXT NULL,
    created_by INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ops_engagements (
    id INT AUTO_INCREMENT PRIMARY KEY,
    ref_no VARCHAR(40) NOT NULL UNIQUE,
    ops_ticket_no VARCHAR(40) NULL,
    client_id INT NOT NULL,
    title VARCHAR(220) NOT NULL,
    service_line VARCHAR(60) NOT NULL DEFAULT 'Monthly',
    engagement_type VARCHAR(60) NOT NULL DEFAULT 'Monthly Retainer',
    is_recurring TINYINT(1) NOT NULL DEFAULT 0,
    billing_frequency VARCHAR(30) NOT NULL DEFAULT 'One-Time',
    billing_day_of_month TINYINT NOT NULL DEFAULT 20,
    due_day_of_month TINYINT NOT NULL DEFAULT 5,
    next_billing_date DATE NULL,
    recurring_status VARCHAR(20) NOT NULL DEFAULT 'Active',
    stage_no TINYINT NOT NULL DEFAULT 1,
    priority_tag VARCHAR(20) NOT NULL DEFAULT 'NORMAL',
    contract_fee DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    dp_required_pct DECIMAL(5,2) NOT NULL DEFAULT 50.00,
    dp_paid_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    dp_waived TINYINT(1) NOT NULL DEFAULT 0,
    dp_waived_by VARCHAR(150) NULL,
    billing_status VARCHAR(40) NOT NULL DEFAULT 'Unbilled',
    assigned_user_id INT NULL,
    qa_reviewer_user_id INT NULL,
    due_date DATE NULL,
    period_label VARCHAR(80) NULL,
    last_renewed_period VARCHAR(20) NULL,
    scope_notes TEXT NULL,
    status VARCHAR(40) NOT NULL DEFAULT 'Active',
    created_by INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_ops_eng_client (client_id),
    INDEX idx_ops_eng_service (service_line),
    INDEX idx_ops_eng_stage (stage_no)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ops_tasks (
    id INT AUTO_INCREMENT PRIMARY KEY,
    engagement_id INT NOT NULL,
    client_id INT NOT NULL,
    title VARCHAR(220) NOT NULL,
    department VARCHAR(60) NOT NULL DEFAULT 'Monthly',
    priority_tag VARCHAR(20) NOT NULL DEFAULT 'NORMAL',
    status VARCHAR(30) NOT NULL DEFAULT 'Pending',
    assigned_user_id INT NULL,
    due_date DATE NULL,
    remarks VARCHAR(500) NULL,
    completed_by INT NULL,
    completed_at DATETIME NULL,
    created_by INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_ops_task_eng (engagement_id),
    INDEX idx_ops_task_dept (department)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ops_approvals (
    id INT AUTO_INCREMENT PRIMARY KEY,
    engagement_id INT NULL,
    client_id INT NULL,
    approval_type VARCHAR(60) NOT NULL,
    department VARCHAR(60) NOT NULL DEFAULT 'Executive',
    title VARCHAR(220) NOT NULL,
    details TEXT NULL,
    amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    status VARCHAR(30) NOT NULL DEFAULT 'Pending',
    requested_by INT NOT NULL,
    requested_by_name VARCHAR(150) NOT NULL,
    decided_by INT NULL,
    decided_by_name VARCHAR(150) NULL,
    decision_remarks TEXT NULL,
    decided_at DATETIME NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_ops_app_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ops_billing_ledger (
    id INT AUTO_INCREMENT PRIMARY KEY,
    soa_no VARCHAR(40) NOT NULL UNIQUE,
    engagement_id INT NOT NULL,
    client_id INT NOT NULL,
    service_line VARCHAR(60) NOT NULL DEFAULT 'Monthly',
    description VARCHAR(240) NOT NULL,
    billing_period_key VARCHAR(60) NULL,
    billing_frequency VARCHAR(30) NOT NULL DEFAULT 'One-Time',
    payment_terms VARCHAR(100) NOT NULL DEFAULT '50% DP / 50% Upon Delivery',
    total_fee DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    adjustment_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    dp_required DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    amount_paid DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    payment_status VARCHAR(40) NOT NULL DEFAULT 'SOA Sent',
    or_reference VARCHAR(100) NULL,
    payment_mode VARCHAR(60) NULL,
    due_date DATE NULL,
    paid_at DATETIME NULL,
    routed_to_ops TINYINT(1) NOT NULL DEFAULT 0,
    special_case_note TEXT NULL,
    owner_approved_by VARCHAR(150) NULL,
    soa_sent_at DATETIME NULL,
    soa_sent_to VARCHAR(180) NULL,
    created_by INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_ops_bill_client (client_id),
    INDEX idx_ops_bill_eng (engagement_id),
    INDEX idx_ops_bill_period_key (billing_period_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ops_documents (
    id INT AUTO_INCREMENT PRIMARY KEY,
    client_id INT NOT NULL,
    engagement_id INT NULL,
    service_line VARCHAR(60) NOT NULL DEFAULT 'Monthly',
    category VARCHAR(100) NOT NULL DEFAULT 'Permanent File Archive',
    title VARCHAR(220) NOT NULL,
    file_path VARCHAR(500) NULL,
    external_url VARCHAR(500) NULL,
    file_size INT NOT NULL DEFAULT 0,
    tax_period VARCHAR(60) NULL,
    notes VARCHAR(400) NULL,
    uploaded_by INT NOT NULL,
    uploaded_by_name VARCHAR(150) NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_ops_doc_client (client_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ops_notifications (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    title VARCHAR(200) NOT NULL,
    message TEXT NOT NULL,
    target_tab VARCHAR(80) NOT NULL DEFAULT 'view-dashboard',
    is_read TINYINT(1) NOT NULL DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_ops_notif_user (user_id, is_read)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ops_audit_log (
    id INT AUTO_INCREMENT PRIMARY KEY,
    client_id INT NULL,
    engagement_id INT NULL,
    user_id INT NOT NULL,
    user_name VARCHAR(150) NOT NULL,
    user_dept VARCHAR(100) NULL,
    action VARCHAR(100) NOT NULL,
    summary TEXT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_ops_audit_client (client_id),
    INDEX idx_ops_audit_eng (engagement_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ops_engagement_comments (
    id INT AUTO_INCREMENT PRIMARY KEY,
    engagement_id INT NOT NULL,
    client_id INT NOT NULL,
    user_id INT NOT NULL,
    user_name VARCHAR(150) NOT NULL,
    user_role VARCHAR(100) NULL,
    comment TEXT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_ops_cmt_eng (engagement_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS billing_adjustments (
    id INT AUTO_INCREMENT PRIMARY KEY,
    billing_id INT NOT NULL,
    engagement_id INT NOT NULL,
    client_id INT NOT NULL,
    adjustment_type VARCHAR(30) NOT NULL DEFAULT 'Credit Memo',
    amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    reason TEXT NOT NULL,
    status VARCHAR(30) NOT NULL DEFAULT 'Pending',
    requested_by INT NOT NULL,
    requested_by_name VARCHAR(150) NOT NULL,
    decided_by INT NULL,
    decided_by_name VARCHAR(150) NULL,
    decision_remarks TEXT NULL,
    decided_at DATETIME NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_ba_billing (billing_id),
    INDEX idx_ba_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS collection_followups (
    id INT AUTO_INCREMENT PRIMARY KEY,
    billing_id INT NOT NULL,
    engagement_id INT NOT NULL,
    client_id INT NOT NULL,
    followup_type VARCHAR(40) NOT NULL DEFAULT 'Promise to Pay',
    contact_person VARCHAR(150) NULL,
    ptp_date DATE NULL,
    ptp_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    status VARCHAR(30) NOT NULL DEFAULT 'Open',
    notes TEXT NULL,
    next_followup_date DATE NULL,
    created_by INT NOT NULL,
    created_by_name VARCHAR(150) NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_cf_billing (billing_id),
    INDEX idx_cf_client (client_id),
    INDEX idx_cf_status (status),
    INDEX idx_cf_ptp (ptp_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS client_subscriptions (
    id INT AUTO_INCREMENT PRIMARY KEY,
    client_id INT NOT NULL,
    product_name VARCHAR(80) NOT NULL,
    plan_name VARCHAR(100) NULL,
    billing_frequency VARCHAR(30) NOT NULL DEFAULT 'Monthly',
    recurring_fee DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    status VARCHAR(30) NOT NULL DEFAULT 'Active',
    start_date DATE NULL,
    next_renewal_date DATE NULL,
    notes TEXT NULL,
    created_by INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_cs_client (client_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 2. SAFE ADDITIVE COLUMN MIGRATIONS FOR EXISTING TABLES (NO-OP IF PRESENT)
-- -----------------------------------------------------------------------------

-- ops_clients new columns
SET @sql = (SELECT IF(EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ops_clients' AND COLUMN_NAME='trade_name'), 'SELECT 1', 'ALTER TABLE ops_clients ADD COLUMN trade_name VARCHAR(200) NULL AFTER name'));
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ops_clients' AND COLUMN_NAME='vat_status'), 'SELECT 1', 'ALTER TABLE ops_clients ADD COLUMN vat_status VARCHAR(60) NOT NULL DEFAULT ''VAT Registered'' AFTER business_type'));
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ops_clients' AND COLUMN_NAME='date_acquired'), 'SELECT 1', 'ALTER TABLE ops_clients ADD COLUMN date_acquired DATE NULL AFTER status'));
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- ops_engagements new columns
SET @sql = (SELECT IF(EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ops_engagements' AND COLUMN_NAME='is_recurring'), 'SELECT 1', 'ALTER TABLE ops_engagements ADD COLUMN is_recurring TINYINT(1) NOT NULL DEFAULT 0 AFTER engagement_type'));
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ops_engagements' AND COLUMN_NAME='last_renewed_period'), 'SELECT 1', 'ALTER TABLE ops_engagements ADD COLUMN last_renewed_period VARCHAR(20) NULL AFTER period_label'));
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ops_engagements' AND COLUMN_NAME='ops_ticket_no'), 'SELECT 1', 'ALTER TABLE ops_engagements ADD COLUMN ops_ticket_no VARCHAR(40) NULL AFTER ref_no'));
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ops_engagements' AND COLUMN_NAME='billing_frequency'), 'SELECT 1', 'ALTER TABLE ops_engagements ADD COLUMN billing_frequency VARCHAR(30) NOT NULL DEFAULT ''One-Time'' AFTER is_recurring'));
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ops_engagements' AND COLUMN_NAME='billing_day_of_month'), 'SELECT 1', 'ALTER TABLE ops_engagements ADD COLUMN billing_day_of_month TINYINT NOT NULL DEFAULT 20 AFTER billing_frequency'));
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ops_engagements' AND COLUMN_NAME='due_day_of_month'), 'SELECT 1', 'ALTER TABLE ops_engagements ADD COLUMN due_day_of_month TINYINT NOT NULL DEFAULT 5 AFTER billing_day_of_month'));
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ops_engagements' AND COLUMN_NAME='next_billing_date'), 'SELECT 1', 'ALTER TABLE ops_engagements ADD COLUMN next_billing_date DATE NULL AFTER due_day_of_month'));
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ops_engagements' AND COLUMN_NAME='recurring_status'), 'SELECT 1', 'ALTER TABLE ops_engagements ADD COLUMN recurring_status VARCHAR(20) NOT NULL DEFAULT ''Active'' AFTER next_billing_date'));
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- ops_billing_ledger new columns & index
SET @sql = (SELECT IF(EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ops_billing_ledger' AND COLUMN_NAME='payment_terms'), 'SELECT 1', 'ALTER TABLE ops_billing_ledger ADD COLUMN payment_terms VARCHAR(100) NOT NULL DEFAULT ''50% DP / 50% Upon Delivery'' AFTER description'));
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ops_billing_ledger' AND COLUMN_NAME='payment_mode'), 'SELECT 1', 'ALTER TABLE ops_billing_ledger ADD COLUMN payment_mode VARCHAR(60) NULL AFTER or_reference'));
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ops_billing_ledger' AND COLUMN_NAME='special_case_note'), 'SELECT 1', 'ALTER TABLE ops_billing_ledger ADD COLUMN special_case_note TEXT NULL AFTER routed_to_ops'));
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ops_billing_ledger' AND COLUMN_NAME='owner_approved_by'), 'SELECT 1', 'ALTER TABLE ops_billing_ledger ADD COLUMN owner_approved_by VARCHAR(150) NULL AFTER special_case_note'));
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ops_billing_ledger' AND COLUMN_NAME='soa_sent_at'), 'SELECT 1', 'ALTER TABLE ops_billing_ledger ADD COLUMN soa_sent_at DATETIME NULL AFTER owner_approved_by'));
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ops_billing_ledger' AND COLUMN_NAME='soa_sent_to'), 'SELECT 1', 'ALTER TABLE ops_billing_ledger ADD COLUMN soa_sent_to VARCHAR(180) NULL AFTER soa_sent_at'));
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ops_billing_ledger' AND COLUMN_NAME='billing_period_key'), 'SELECT 1', 'ALTER TABLE ops_billing_ledger ADD COLUMN billing_period_key VARCHAR(60) NULL AFTER description'));
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ops_billing_ledger' AND INDEX_NAME='idx_ops_bill_period_key'), 'SELECT 1', 'ALTER TABLE ops_billing_ledger ADD INDEX idx_ops_bill_period_key (billing_period_key)'));
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ops_billing_ledger' AND COLUMN_NAME='billing_frequency'), 'SELECT 1', 'ALTER TABLE ops_billing_ledger ADD COLUMN billing_frequency VARCHAR(30) NOT NULL DEFAULT ''One-Time'' AFTER billing_period_key'));
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ops_billing_ledger' AND COLUMN_NAME='adjustment_amount'), 'SELECT 1', 'ALTER TABLE ops_billing_ledger ADD COLUMN adjustment_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER total_fee'));
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ops_billing_ledger' AND COLUMN_NAME='advances_amount'), 'SELECT 1', 'ALTER TABLE ops_billing_ledger ADD COLUMN advances_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER adjustment_amount'));
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ops_billing_ledger' AND COLUMN_NAME='advances_note'), 'SELECT 1', 'ALTER TABLE ops_billing_ledger ADD COLUMN advances_note TEXT NULL AFTER advances_amount'));
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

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
    added_by INT NOT NULL,
    added_by_name VARCHAR(150) NOT NULL,
    validated_by INT NULL,
    validated_by_name VARCHAR(150) NULL,
    validation_notes TEXT NULL,
    validated_at DATETIME NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_badv_billing (billing_id),
    INDEX idx_badv_client (client_id),
    INDEX idx_badv_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ap_disbursements (
    id INT AUTO_INCREMENT PRIMARY KEY,
    voucher_no VARCHAR(40) NOT NULL UNIQUE,
    category VARCHAR(50) NOT NULL DEFAULT 'KMC Operating Expenses',
    classification VARCHAR(80) NOT NULL DEFAULT 'General Operating Expense',
    client_id INT NULL,
    engagement_id INT NULL,
    billing_id INT NULL,
    contribution_period VARCHAR(40) NULL,
    payee VARCHAR(180) NOT NULL,
    particulars TEXT NOT NULL,
    amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    due_date DATE NULL,
    payment_method VARCHAR(50) NOT NULL DEFAULT 'Bank Transfer',
    payment_reference VARCHAR(120) NULL,
    is_reimbursable TINYINT(1) NOT NULL DEFAULT 0,
    is_loan_principal TINYINT(1) NOT NULL DEFAULT 0,
    client_funds_confirmed TINYINT(1) NOT NULL DEFAULT 0,
    owner_advance_override TINYINT(1) NOT NULL DEFAULT 0,
    supporting_doc_path VARCHAR(300) NULL,
    proof_payment_path VARCHAR(300) NULL,
    status VARCHAR(40) NOT NULL DEFAULT 'For Approval',
    reimbursement_status VARCHAR(40) NOT NULL DEFAULT 'N/A',
    reimbursed_billing_advance_id INT NULL,
    requested_by INT NOT NULL,
    requested_by_name VARCHAR(150) NOT NULL,
    requested_dept VARCHAR(100) NULL,
    approved_by INT NULL,
    approved_by_name VARCHAR(150) NULL,
    approval_remarks TEXT NULL,
    approved_at DATETIME NULL,
    paid_by INT NULL,
    paid_by_name VARCHAR(150) NULL,
    paid_at DATETIME NULL,
    liquidated_at DATETIME NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_ap_cat (category),
    INDEX idx_ap_status (status),
    INDEX idx_ap_client (client_id),
    INDEX idx_ap_due (due_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ap_recurring_obligations (
    id INT AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(180) NOT NULL,
    classification VARCHAR(80) NOT NULL DEFAULT 'Utilities',
    payee VARCHAR(180) NOT NULL,
    amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    frequency VARCHAR(30) NOT NULL DEFAULT 'Monthly',
    due_day_of_month TINYINT NOT NULL DEFAULT 15,
    next_due_date DATE NULL,
    payment_method VARCHAR(50) NOT NULL DEFAULT 'Bank Transfer',
    is_loan_principal TINYINT(1) NOT NULL DEFAULT 0,
    is_payroll_linked TINYINT(1) NOT NULL DEFAULT 0,
    status VARCHAR(20) NOT NULL DEFAULT 'Active',
    notes TEXT NULL,
    created_by INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_ap_rec_next (next_due_date, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 3. VERIFICATION SUMMARY
-- -----------------------------------------------------------------------------
SELECT 'KMC_SCHEMA_MIGRATION_OK' AS status, DATABASE() AS active_db, COUNT(*) AS total_tables
FROM INFORMATION_SCHEMA.TABLES
WHERE TABLE_SCHEMA = DATABASE();
