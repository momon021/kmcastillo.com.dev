-- =============================================================================
-- KMC Ecosystem — Optional Non-Destructive Post-Deploy Data Hygiene SQL
-- =============================================================================
-- NOTE:
--   * ZERO DROP / TRUNCATE / DELETE statements.
--   * All new KMC Operations & KMC Billing tables (ops_clients, ops_engagements,
--     ops_billing_ledger, ops_documents, ops_audit_logs, ops_engagement_comments,
--     billing_payments) are AUTO-CREATED safely with `CREATE TABLE IF NOT EXISTS`
--     the first time an Admin opens KMC_Operations/index.php or KMC_Billing/index.php.
--   * Existing production clients & Engaged proposals in shared/marketing_module_store.json
--     are synced automatically with INSERT IGNORE (zero overwrites).
-- =============================================================================

-- 1. Optional: Normalize double-space typo in HRIS employees.department
UPDATE employees
SET department = 'Tax Department'
WHERE department = 'Tax  Department';
