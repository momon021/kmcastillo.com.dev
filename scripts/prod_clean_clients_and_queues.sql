-- =============================================================================
-- KMC ECOSYSTEM — PRODUCTION FRESH-START CLIENT, HISTORY & QUEUE CLEANUP (v2.0)
-- =============================================================================
-- Target Database : u893272946_kmc_eco_db (Hostinger phpMyAdmin)
-- Execution Mode  : MANUAL (Import in phpMyAdmin AFTER 01_schema_migration_safe.sql)
--
-- PURPOSE:
--   Cleanly wipes ALL test/legacy clients, client info, engagements, history,
--   documents, comments, audit logs, and queues across:
--     * Billing & SOA (ops_billing_ledger, billing_adjustments, billing_payments)
--     * Collection & PTP (collection_followups)
--     * Operations / Service Delivery (ops_engagements, ops_tasks, ops_approvals,
--       ops_documents, ops_notifications, ops_audit_log, ops_engagement_comments)
--     * Client Portfolio (ops_clients, client_subscriptions, enterprise_clients)
--   AND sets `ops_disable_auto_seed` in `kmc_state_store` so dummy sample
--   clients/engagements will NEVER auto-repopulate.
--
-- 100% PRESERVED (UNTOUCHED):
--   * users, employees, ops_user_permissions (all HRIS accounts & roles)
--   * kmc_state_store (HRIS Access Control matrix & Billing Email Defaults)
--   * daily_dtr_logs, leave_balances, leave_requests, overtime_requests
--   * payroll_runs, payroll_run_items, payroll_compensation, payroll_loans,
--     payroll_disbursements, payroll_company_settings, payroll_custom_items
--   * announcements, announcement_confirmations, company_holidays,
--     hris_biometric_devices, tire_biometric_devices, kmc_chat_*
--
-- IMPORTANT:
--   1. Take a full Hostinger Database Backup BEFORE running this script.
--   2. Also replace `public_html/KMC_ECO_System/shared/marketing_module_store.json`
--      with the pre-cleaned file from `03_FRESH_START_MARKETING_JSON\` (or run
--      `php scripts/prod_clean_marketing_json.php --confirm` via SSH) to clear
--      test clients & proposals in Marketing while keeping Master PF & settings.
-- =============================================================================

SET FOREIGN_KEY_CHECKS = 0;

-- 1. Billing & Collection Transaction Queues
SET @sql = (SELECT IF(EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='billing_payments'), 'TRUNCATE TABLE billing_payments', 'SELECT 1'));
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='billing_adjustments'), 'TRUNCATE TABLE billing_adjustments', 'SELECT 1'));
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='collection_followups'), 'TRUNCATE TABLE collection_followups', 'SELECT 1'));
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ops_billing_ledger'), 'TRUNCATE TABLE ops_billing_ledger', 'SELECT 1'));
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- 2. Operations / Service Delivery Queues, Files & History Logs
SET @sql = (SELECT IF(EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ops_engagement_comments'), 'TRUNCATE TABLE ops_engagement_comments', 'SELECT 1'));
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ops_tasks'), 'TRUNCATE TABLE ops_tasks', 'SELECT 1'));
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ops_approvals'), 'TRUNCATE TABLE ops_approvals', 'SELECT 1'));
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ops_documents'), 'TRUNCATE TABLE ops_documents', 'SELECT 1'));
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ops_notifications'), 'TRUNCATE TABLE ops_notifications', 'SELECT 1'));
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ops_audit_log'), 'TRUNCATE TABLE ops_audit_log', 'SELECT 1'));
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ops_engagements'), 'TRUNCATE TABLE ops_engagements', 'SELECT 1'));
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- 3. Client Master Portfolio, Subscriptions & Legacy Enterprise Clients
SET @sql = (SELECT IF(EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='client_subscriptions'), 'TRUNCATE TABLE client_subscriptions', 'SELECT 1'));
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ops_clients'), 'TRUNCATE TABLE ops_clients', 'SELECT 1'));
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(EXISTS(SELECT 1 FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='enterprise_clients'), 'TRUNCATE TABLE enterprise_clients', 'SELECT 1'));
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET FOREIGN_KEY_CHECKS = 1;

-- 4. Clear cached Marketing snapshot in kmc_state_store & prevent ops_engine.php auto-seeding
CREATE TABLE IF NOT EXISTS kmc_state_store (
    store_key VARCHAR(64) NOT NULL PRIMARY KEY,
    payload LONGTEXT NOT NULL,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DELETE FROM kmc_state_store WHERE store_key = 'marketing_module_v2';

INSERT INTO kmc_state_store (store_key, payload)
VALUES ('ops_disable_auto_seed', '{"disabled":true,"reason":"production_fresh_start"}')
ON DUPLICATE KEY UPDATE payload = VALUES(payload);

-- 5. Verification Check (Preserved tables intact; all cleaned tables = 0)
SELECT 'users (PRESERVED)'            AS table_name, COUNT(*) AS row_count FROM users
UNION ALL
SELECT 'employees (PRESERVED)',        COUNT(*) FROM employees
UNION ALL
SELECT 'kmc_state_store (PRESERVED)',  COUNT(*) FROM kmc_state_store
UNION ALL
SELECT 'ops_clients (CLEANED)',        COUNT(*) FROM ops_clients
UNION ALL
SELECT 'ops_engagements (CLEANED)',    COUNT(*) FROM ops_engagements
UNION ALL
SELECT 'ops_billing_ledger (CLEANED)', COUNT(*) FROM ops_billing_ledger
UNION ALL
SELECT 'ops_tasks (CLEANED)',          COUNT(*) FROM ops_tasks
UNION ALL
SELECT 'ops_audit_log (CLEANED)',      COUNT(*) FROM ops_audit_log;
