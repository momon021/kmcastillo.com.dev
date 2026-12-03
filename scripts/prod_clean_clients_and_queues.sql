-- =============================================================================
-- KMC ECOSYSTEM — PRODUCTION FRESH-START CLIENT & QUEUE CLEANUP SCRIPT
-- =============================================================================
-- PURPOSE:
--   Wipes ONLY test/migrated client records, engagements, billing/collection
--   queues, tasks, approvals, and operational logs so the team starts clean
--   on Go-Live.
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
--   2. Also run `scripts/prod_clean_marketing_json.php` to clear test clients
--      and proposals in `shared/marketing_module_store.json` (preserving
--      Master PF & Services, Branding, and Email Defaults).
-- =============================================================================

SET FOREIGN_KEY_CHECKS = 0;

-- 1. Collection & Billing Transaction Queues
TRUNCATE TABLE billing_payments;
TRUNCATE TABLE billing_adjustments;
TRUNCATE TABLE collection_followups;
TRUNCATE TABLE ops_billing_ledger;

-- 2. Operations Service Delivery Queues & Audit Logs
TRUNCATE TABLE ops_engagement_comments;
TRUNCATE TABLE ops_tasks;
TRUNCATE TABLE ops_approvals;
TRUNCATE TABLE ops_documents;
TRUNCATE TABLE ops_notifications;
TRUNCATE TABLE ops_audit_log;
TRUNCATE TABLE ops_engagements;

-- 3. Client Master Portfolio & Subscriptions
TRUNCATE TABLE client_subscriptions;
TRUNCATE TABLE ops_clients;

SET FOREIGN_KEY_CHECKS = 1;

-- Verification Check (All preserved tables remain intact; cleared tables = 0)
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
SELECT 'billing_payments (CLEANED)',   COUNT(*) FROM billing_payments;
