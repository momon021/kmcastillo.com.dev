<?php
declare(strict_types=1);

require_once __DIR__ . '/../shared/ecosystem_core.php';
require_once __DIR__ . '/../Billing_SOA_and_Collection/smtp_mailer.php';

const KMC_MKT_FILE = __DIR__ . '/../shared/marketing_module_store.json';
const KMC_MKT_UPLOAD_DIR = __DIR__ . '/uploads';

/**
 * Marketing Team Assignment Map (Per Owner / Marketing Process Summary):
 * - Angel   -> Audit Contract (Nature: 1. Audit)
 * - Sheila  -> Monthly Retainers Contract (Nature: 3. Monthly)
 * - Beyonce -> SEC Proposal (Nature: 2. Tax Department (includes LOA and SEC))
 * - Kayla   -> Tax Department Proposal (Nature: 2. Tax Department (includes LOA and SEC))
 */
function kmc_mkt_specialist_routing(): array {
    return [
        'Audit Contract' => [
            'specialist' => 'Angel',
            'nature'     => 'Audit',
            'code'       => 'KMC-003',
            'badge'      => 'Angel — Audit Contract Specialist',
        ],
        'Monthly Retainers Contract' => [
            'specialist' => 'Sheila',
            'nature'     => 'Monthly',
            'code'       => 'KMC-012',
            'badge'      => 'Sheila — Monthly Retainers Specialist',
        ],
        'SEC Proposal' => [
            'specialist' => 'Beyonce',
            'nature'     => 'Tax Department (includes LOA and SEC)',
            'code'       => 'KMC-011',
            'badge'      => 'Beyonce — SEC Proposal Specialist',
        ],
        'Tax Department Proposal' => [
            'specialist' => 'Kayla',
            'nature'     => 'Tax Department (includes LOA and SEC)',
            'code'       => 'KMC-020',
            'badge'      => 'Kayla — Tax Department & LOA Specialist',
        ],
    ];
}

/**
 * Default Master Price List organized into the 3 Official Proposal Natures:
 * 1. Audit (Angel)
 * 2. Tax Department (includes LOA and SEC) (Kayla & Beyonce)
 * 3. Monthly (Sheila)
 */
function kmc_mkt_default_master_pf(): array {
    $regFile = __DIR__ . '/master_pf_registry.json';
    if (file_exists($regFile)) {
        $loaded = json_decode((string)file_get_contents($regFile), true);
        if (is_array($loaded) && !empty($loaded)) {
            return $loaded;
        }
    }
    return [
        // 1. AUDIT (Angel - Audit Contract)
        [
            'code' => 'PF-AUD-001',
            'category' => 'Audit',
            'sub_type' => 'Audit Contract',
            'default_specialist' => 'Angel',
            'prefix' => 'KMC-AUD',
            'service_name' => 'Statutory Financial Audit & Annual AFS Preparation (BIR & SEC)',
            'scope_of_work' => 'Independent CPA statutory audit, internal control evaluation, working trial balance reconciliation, and signing of Audited Financial Statements (AFS) for BIR & SEC filing.',
            'standard_pf' => 60000.00,
            'billing_frequency' => 'Annual / Special Engagement (50% DP)',
            'is_special_project' => true,
        ],
        [
            'code' => 'PF-AUD-002',
            'category' => 'Audit',
            'sub_type' => 'Audit Contract',
            'default_specialist' => 'Angel',
            'prefix' => 'KMC-AUD',
            'service_name' => 'Internal Audit, Tax Compliance Health Check & Books Reconstruction',
            'scope_of_work' => 'Comprehensive review of prior period books of accounts, reconciliation of general ledger vs. filed tax returns, and internal audit report.',
            'standard_pf' => 45000.00,
            'billing_frequency' => 'One-Time Audit Engagement (50% DP)',
            'is_special_project' => true,
        ],

        // 2. TAX DEPARTMENT (INCLUDES LOA AND SEC) — Kayla (Tax/LOA) & Beyonce (SEC)
        [
            'code' => 'PF-TAX-001',
            'category' => 'Tax Department (includes LOA and SEC)',
            'sub_type' => 'Tax Department Proposal',
            'default_specialist' => 'Kayla',
            'prefix' => 'KMC-TD',
            'service_name' => 'BIR Tax Compliance, Tax Clearance / Compromise & Open Case Closure (CMS)',
            'scope_of_work' => 'Verification of BIR Integrated Tax System (ITS) open cases, preparation/filing of delinquent returns, penalty compromise computation, and BIR Certificate of No Outstanding Tax Liability.',
            'standard_pf' => 25000.00,
            'billing_frequency' => 'Special Tax Engagement (50% DP)',
            'is_special_project' => true,
        ],
        [
            'code' => 'PF-LOA-001',
            'category' => 'Tax Department (includes LOA and SEC)',
            'sub_type' => 'Tax Department Proposal',
            'default_specialist' => 'Kayla',
            'prefix' => 'KMC-LOA',
            'service_name' => 'BIR LOA Assistance & Tax Audit Defense (eLA / Subpoena / NIC / PAN / FAN)',
            'scope_of_work' => 'Representation before BIR Revenue District Office / Regional Office, reconciliation of alleged tax deficiencies, Protest Letters/Position Papers, and LOA settlement.',
            'standard_pf' => 60000.00,
            'billing_frequency' => 'Special LOA Engagement (50% DP)',
            'is_special_project' => true,
        ],
        [
            'code' => 'PF-SEC-001',
            'category' => 'Tax Department (includes LOA and SEC)',
            'sub_type' => 'SEC Proposal',
            'default_specialist' => 'Beyonce',
            'prefix' => 'KMC-SEC',
            'service_name' => 'SEC New Corporation / OPC Registration, BIR COR (2303), ATP & LGU Permit',
            'scope_of_work' => 'End-to-end SEC One Person Corporation (OPC) or Regular Domestic Corp registration, Articles of Incorporation/By-Laws, BIR COR (Form 2303), ATP, Books stamping, and Mayor\'s Permit.',
            'standard_pf' => 57000.00,
            'billing_frequency' => 'One-Time Registration Package (50% DP)',
            'is_special_project' => true,
        ],
        [
            'code' => 'PF-SEC-002',
            'category' => 'Tax Department (includes LOA and SEC)',
            'sub_type' => 'SEC Proposal',
            'default_specialist' => 'Beyonce',
            'prefix' => 'KMC-SEC',
            'service_name' => 'SEC Amendment, Capital Increase, GIS Filing & BIR COR / ATP Update',
            'scope_of_work' => 'Preparation and filing of Amended Articles/By-Laws, General Information Sheet (GIS), eFAST submission, and corresponding BIR Form 1905 / COR 2303 update.',
            'standard_pf' => 18000.00,
            'billing_frequency' => 'One-Time SEC/BIR Engagement',
            'is_special_project' => true,
        ],

        // 3. MONTHLY (Sheila - Monthly Retainers Contract)
        [
            'code' => 'PF-MON-001',
            'category' => 'Monthly',
            'sub_type' => 'Monthly Retainers Contract',
            'default_specialist' => 'Sheila',
            'prefix' => 'KMC-MON',
            'service_name' => 'Monthly Retainer – Bookkeeping & Tax Compliance (Non-VAT / Sole Prop)',
            'scope_of_work' => 'Monthly recording of books of accounts, preparation and filing of BIR Forms 0619E, 1601C, 2551Q (Percentage Tax), 1601EQ, and Quarterly Income Tax (1701Q).',
            'standard_pf' => 10000.00,
            'billing_frequency' => 'Monthly Retainer Contract',
            'is_special_project' => false,
        ],
        [
            'code' => 'PF-MON-002',
            'category' => 'Monthly',
            'sub_type' => 'Monthly Retainers Contract',
            'default_specialist' => 'Sheila',
            'prefix' => 'KMC-MON',
            'service_name' => 'Monthly Retainer – Corporate VAT Bookkeeping, SLSP & Tax Compliance',
            'scope_of_work' => 'Full double-entry bookkeeping (QuickBooks), SLSP (Summary List of Sales & Purchases), SAWT/QAP alphalists, BIR Forms 2550Q, 0619E, 1601EQ, 1601C, and 1702Q.',
            'standard_pf' => 25000.00,
            'billing_frequency' => 'Monthly Retainer Contract',
            'is_special_project' => false,
        ],
        [
            'code' => 'PF-MON-003',
            'category' => 'Monthly',
            'sub_type' => 'Monthly Retainers Contract',
            'default_specialist' => 'Sheila',
            'prefix' => 'KMC-MON',
            'service_name' => 'Monthly Retainer – Payroll Processing & Statutory Remittances (SSS/PHIC/HDMF)',
            'scope_of_work' => 'Semi-monthly payroll computation, payslip generation, SSS/PhilHealth/Pag-IBIG contribution schedules, and BIR Form 1601C monthly remittance.',
            'standard_pf' => 8500.00,
            'billing_frequency' => 'Monthly Retainer Contract',
            'is_special_project' => false,
        ],
        [
            'code' => 'PF-MON-004',
            'category' => 'Monthly',
            'sub_type' => 'Monthly Retainers Contract',
            'default_specialist' => 'Sheila',
            'prefix' => 'KMC-MON',
            'service_name' => 'KMC Inventory & Accounting System Setup + Monthly Subscription',
            'scope_of_work' => 'One-time Inventory Accounting System setup (₱10,000) + Monthly multi-branch system subscription (₱6,000/month).',
            'standard_pf' => 16000.00,
            'billing_frequency' => 'Setup + Monthly Retainer',
            'is_special_project' => false,
        ],
    ];
}

function kmc_mkt_default_store(): array {
    return [
        'master_pf' => kmc_mkt_default_master_pf(),
        'clients' => [
            [
                'id' => 'CLI-2026-001',
                'company_name' => 'SNS Construction & Supply OPC',
                'tin' => '612-448-901-000',
                'rdo' => 'RDO 026 - Malabon/Navotas',
                'business_type' => 'One Person Corporation (VAT)',
                'source' => '4. Facebook Page',
                'contract_type' => 'Monthly Retainers Contract',
                'assigned_specialist' => 'Sheila',
                'contact_person' => 'Engr. Samuel N. Santos',
                'email' => 'snssupply.opc@gmail.com',
                'phone' => '+63 917 501 2281',
                'address' => 'Gov. Pascual Ave., Malabon City',
                'cor_file' => 'COR_2303_SNS_Construction.pdf',
                'other_docs' => 'SEC_Certificate_OPC_SNS.pdf',
                'encoded_by' => 'Sheila',
                'created_at' => '2026-11-16',
            ],
            [
                'id' => 'CLI-2026-002',
                'company_name' => 'ZMD Ecommerce Corporation',
                'tin' => '489-112-330-000',
                'rdo' => 'RDO 027 - Caloocan',
                'business_type' => 'Domestic Corporation (VAT)',
                'source' => '3. Referral',
                'contract_type' => 'SEC Proposal',
                'assigned_specialist' => 'Beyonce',
                'contact_person' => 'Zoe M. Dizon',
                'email' => 'accounts@zmdecommerce.ph',
                'phone' => '+63 918 334 9012',
                'address' => 'Grace Park, Caloocan City',
                'cor_file' => 'COR_2303_ZMD_Ecommerce.pdf',
                'other_docs' => 'SEC_AOI_ByLaws_ZMD.pdf',
                'encoded_by' => 'Beyonce',
                'created_at' => '2026-11-15',
            ],
            [
                'id' => 'CLI-2026-003',
                'company_name' => 'Jose Calma Development Corp.',
                'tin' => '204-887-551-000',
                'rdo' => 'RDO 039 - Quezon City',
                'business_type' => 'Real Estate Developer (VAT)',
                'source' => 'Existing Client (Additional Service)',
                'contract_type' => 'Tax Department Proposal',
                'assigned_specialist' => 'Kayla',
                'contact_person' => 'Jose R. Calma Jr.',
                'email' => 'jcalma@calmadevcorp.com',
                'phone' => '+63 917 889 4410',
                'address' => 'Timog Ave., Quezon City',
                'cor_file' => 'COR_2303_JoseCalmaDev.pdf',
                'other_docs' => 'BIR_LOA_2024_Copy.pdf',
                'encoded_by' => 'Kayla',
                'created_at' => '2026-11-14',
            ],
            [
                'id' => 'CLI-2026-004',
                'company_name' => 'Saints and Lattes Restaurant',
                'tin' => '319-772-104-000',
                'rdo' => 'RDO 026 - Malabon/Navotas',
                'business_type' => 'Sole Proprietorship (Non-VAT)',
                'source' => 'Walk-in (Office Visit)',
                'contract_type' => 'Monthly Retainers Contract',
                'assigned_specialist' => 'Sheila',
                'contact_person' => 'Clarisse Tan',
                'email' => 'saintsandlattes@gmail.com',
                'phone' => '+63 998 441 7720',
                'address' => 'General Luna St., Malabon City',
                'cor_file' => 'COR_2303_SaintsAndLattes.pdf',
                'other_docs' => 'DTI_Permit_SaintsAndLattes.pdf',
                'encoded_by' => 'Sheila',
                'created_at' => '2026-11-12',
            ],
            [
                'id' => 'CLI-2026-005',
                'company_name' => 'Kush & Kush Corporation',
                'tin' => '501-992-811-000',
                'rdo' => 'RDO 043 - Pasig',
                'business_type' => 'Domestic Corporation (VAT)',
                'source' => '3. Referral',
                'contract_type' => 'Audit Contract',
                'assigned_specialist' => 'Angel',
                'contact_person' => 'Kush Finance Dept.',
                'email' => 'kush.finance@kushcorp.ph',
                'phone' => '+63 917 612 8890',
                'address' => 'Ortigas Center, Pasig City',
                'cor_file' => 'COR_2303_KushCorp.pdf',
                'other_docs' => 'Prior_Year_AFS_TrialBalance.pdf',
                'encoded_by' => 'Angel',
                'created_at' => '2026-11-09',
            ],
            [
                'id' => 'CLI-2026-006',
                'company_name' => 'Inline Grayson Trading',
                'tin' => '712-309-441-000',
                'rdo' => 'RDO 024 - Valenzuela',
                'business_type' => 'Domestic Corporation (VAT)',
                'source' => '4. Facebook Page',
                'contract_type' => 'SEC Proposal',
                'assigned_specialist' => 'Beyonce',
                'contact_person' => 'Mark Grayson',
                'email' => 'mgrayson@inlinegrayson.com',
                'phone' => '+63 917 402 1198',
                'address' => 'MacArthur Hwy, Valenzuela City',
                'cor_file' => 'COR_2303_InlineGrayson.pdf',
                'other_docs' => 'GIS_2025_InlineGrayson.pdf',
                'encoded_by' => 'Beyonce',
                'created_at' => '2026-11-15',
            ],
            [
                'id' => 'CLI-2026-007',
                'company_name' => 'Sun Maru Global Marketing Corp.',
                'tin' => '009-442-819-000',
                'rdo' => 'RDO 026 - Malabon/Navotas',
                'business_type' => 'Multi-Branch Retail & Distribution (VAT)',
                'source' => 'Existing Client (Additional Service)',
                'contract_type' => 'Tax Department Proposal',
                'assigned_specialist' => 'Kayla',
                'contact_person' => 'Hazel Dayao Conejos',
                'email' => 'hazeldayaoconejos@gmail.com',
                'phone' => '+63 917 990 1122',
                'address' => 'Malabon City, Metro Manila',
                'cor_file' => 'COR_2303_SunMaruGlobal.pdf',
                'other_docs' => 'BIR_LOA_Notice_SunMaru.pdf',
                'encoded_by' => 'Kayla',
                'created_at' => '2026-11-10',
            ],
        ],
        'proposals' => [
            [
                'ref_no' => 'KMC-MON-2026117',
                'client_id' => 'CLI-2026-001',
                'client_name' => 'SNS Construction & Supply OPC',
                'client_email' => 'snssupply.opc@gmail.com',
                'nature' => 'Monthly',
                'contract_type' => 'Monthly Retainers Contract',
                'scope_summary' => 'Monthly – Bookkeeping & Tax Compliance (VAT)',
                'service_codes' => ['PF-MON-002'],
                'scope_details' => 'Full double-entry bookkeeping (QuickBooks), SLSP, SAWT/QAP alphalists, BIR Forms 2550Q, 0619E, 1601EQ, 1601C, and 1702Q.',
                'standard_pf' => 25000.00,
                'final_pf' => 25000.00,
                'is_negotiated' => false,
                'prepared_by' => 'Sheila',
                'status' => 'For Approval',
                'approval_by' => '',
                'approval_date' => '',
                'admin_remarks' => 'Prepared by Sheila (Monthly Retainers Contract) — Pending Kenneth Castillo approval.',
                'email_sent_at' => '',
                'created_at' => '2026-11-16',
            ],
            [
                'ref_no' => 'KMC-SEC-2026116',
                'client_id' => 'CLI-2026-002',
                'client_name' => 'ZMD Ecommerce Corporation',
                'client_email' => 'accounts@zmdecommerce.ph',
                'nature' => 'Tax Department (includes LOA and SEC)',
                'contract_type' => 'SEC Proposal',
                'scope_summary' => 'BIR, SEC & LGU Registration',
                'service_codes' => ['PF-SEC-001'],
                'scope_details' => 'End-to-end SEC Domestic Corp registration, Articles/By-Laws, BIR COR (Form 2303), ATP, Books stamping, and Mayor\'s Permit.',
                'standard_pf' => 57000.00,
                'final_pf' => 57000.00,
                'is_negotiated' => false,
                'prepared_by' => 'Beyonce',
                'status' => 'Approved',
                'approval_by' => 'Kenneth Castillo',
                'approval_date' => '2026-11-16 14:20',
                'admin_remarks' => 'Approved by Kenneth Castillo. Unlocked to email to client.',
                'email_sent_at' => '',
                'created_at' => '2026-11-15',
            ],
            [
                'ref_no' => 'KMC-LOA-2026115',
                'client_id' => 'CLI-2026-003',
                'client_name' => 'Jose Calma Development Corp.',
                'client_email' => 'jcalma@calmadevcorp.com',
                'nature' => 'Tax Department (includes LOA and SEC)',
                'contract_type' => 'Tax Department Proposal',
                'scope_summary' => 'BIR LOA Assistance & Tax Audit Defense',
                'service_codes' => ['PF-LOA-001'],
                'scope_details' => 'Representation before BIR RDO/Regional Office, reconciliation of tax discrepancies, Protest Letters/Position Papers, and LOA settlement.',
                'standard_pf' => 60000.00,
                'final_pf' => 60000.00,
                'is_negotiated' => false,
                'prepared_by' => 'Kayla',
                'status' => 'Sent',
                'approval_by' => 'Kenneth Castillo',
                'approval_date' => '2026-11-14 11:05',
                'admin_remarks' => 'Approved. 50% DP required upon client acceptance.',
                'email_sent_at' => '2026-11-14 15:10',
                'created_at' => '2026-11-14',
            ],
            [
                'ref_no' => 'KMC-MON-2026114',
                'client_id' => 'CLI-2026-004',
                'client_name' => 'Saints and Lattes Restaurant',
                'client_email' => 'saintsandlattes@gmail.com',
                'nature' => 'Monthly',
                'contract_type' => 'Monthly Retainers Contract',
                'scope_summary' => 'Monthly – Bookkeeping & Tax (Non-VAT)',
                'service_codes' => ['PF-MON-001'],
                'scope_details' => 'Monthly recording of books of accounts, preparation and filing of BIR Forms 0619E, 1601C, 2551Q, 1601EQ, and 1701Q.',
                'standard_pf' => 10000.00,
                'final_pf' => 10000.00,
                'is_negotiated' => false,
                'prepared_by' => 'Sheila',
                'status' => 'For Follow-up',
                'approval_by' => 'Kenneth Castillo',
                'approval_date' => '2026-11-12 09:40',
                'admin_remarks' => 'Approved standard Non-VAT monthly retainer.',
                'email_sent_at' => '2026-11-12 10:15',
                'created_at' => '2026-11-12',
            ],
            [
                'ref_no' => 'KMC-AUD-2026113',
                'client_id' => 'CLI-2026-005',
                'client_name' => 'Kush & Kush Corporation',
                'client_email' => 'kush.finance@kushcorp.ph',
                'nature' => 'Audit',
                'contract_type' => 'Audit Contract',
                'scope_summary' => 'Audit / Internal Control Review & Annual AFS',
                'service_codes' => ['PF-AUD-001'],
                'scope_details' => 'Independent CPA statutory audit, internal control evaluation, working trial balance reconciliation, and signing of Audited Financial Statements (AFS) for BIR & SEC.',
                'standard_pf' => 60000.00,
                'final_pf' => 60000.00,
                'is_negotiated' => false,
                'prepared_by' => 'Angel',
                'status' => 'Engaged',
                'approval_by' => 'Kenneth Castillo',
                'approval_date' => '2026-11-09 16:00',
                'admin_remarks' => 'Approved. Client signed engagement proposal.',
                'email_sent_at' => '2026-11-09 16:30',
                'created_at' => '2026-11-09',
            ],
            [
                'ref_no' => 'KMC-SEC-2026112',
                'client_id' => 'CLI-2026-006',
                'client_name' => 'Inline Grayson Trading',
                'client_email' => 'mgrayson@inlinegrayson.com',
                'nature' => 'Tax Department (includes LOA and SEC)',
                'contract_type' => 'SEC Proposal',
                'scope_summary' => 'SEC Amendment, GIS Filing & BIR ATP Update',
                'service_codes' => ['PF-SEC-002'],
                'scope_details' => 'Preparation and filing of Amended Articles/By-Laws, General Information Sheet (GIS), eFAST submission, and BIR COR 2303 update.',
                'standard_pf' => 18000.00,
                'final_pf' => 15000.00,
                'is_negotiated' => true,
                'prepared_by' => 'Beyonce',
                'status' => 'For Approval',
                'approval_by' => '',
                'approval_date' => '',
                'admin_remarks' => 'Negotiated PF requested by Beyonce (₱15,000 vs ₱18,000 standard) — Pending Kenneth approval.',
                'email_sent_at' => '',
                'created_at' => '2026-11-15',
            ],
            [
                'ref_no' => 'KMC-TD-2026111',
                'client_id' => 'CLI-2026-007',
                'client_name' => 'Sun Maru Global Marketing Corp.',
                'client_email' => 'hazeldayaoconejos@gmail.com',
                'nature' => 'Tax Department (includes LOA and SEC)',
                'contract_type' => 'Tax Department Proposal',
                'scope_summary' => 'BIR LOA Assistance & Open Case Reconciliation',
                'service_codes' => ['PF-LOA-001', 'PF-TAX-001'],
                'scope_details' => 'Representation before BIR RDO 026 + Verification and closure of open cases.',
                'standard_pf' => 85000.00,
                'final_pf' => 75000.00,
                'is_negotiated' => true,
                'prepared_by' => 'Kayla',
                'status' => 'For Approval',
                'approval_by' => '',
                'approval_date' => '',
                'admin_remarks' => 'Multi-service Tax & LOA proposal prepared by Kayla (₱75,000 negotiated) — For Kenneth approval.',
                'email_sent_at' => '',
                'created_at' => '2026-11-16',
            ],
            [
                'ref_no' => 'KMC-MON-2026110',
                'client_id' => 'CLI-2026-007',
                'client_name' => 'Sun Maru Global Marketing Corp.',
                'client_email' => 'hazeldayaoconejos@gmail.com',
                'nature' => 'Monthly',
                'contract_type' => 'Monthly Retainers Contract',
                'scope_summary' => 'KMC Inventory & Accounting System Setup + Monthly Retainer',
                'service_codes' => ['PF-MON-004'],
                'scope_details' => 'One-time Inventory Accounting System setup (₱10,000) + Monthly multi-branch subscription (₱6,000/month).',
                'standard_pf' => 16000.00,
                'final_pf' => 16000.00,
                'is_negotiated' => false,
                'prepared_by' => 'Sheila',
                'status' => 'Engaged',
                'approval_by' => 'Kenneth Castillo',
                'approval_date' => '2026-11-09 10:00',
                'admin_remarks' => 'Approved & Billed under SOA #243013.',
                'email_sent_at' => '2026-11-09 10:30',
                'created_at' => '2026-11-09',
            ],
        ],
        'followups' => [
            [
                'id' => 'FUP-001',
                'ref_no' => 'KMC-SEC-2026112',
                'date_badge' => 'Nov 18',
                'due_date' => '2026-11-18',
                'client_name' => 'Inline Grayson Trading',
                'remarks' => 'Follow-up on SEC Proposal (ATP & SEC Amendment)',
                'assigned_to' => 'Beyonce',
                'status' => 'For Follow-up',
                'client_response' => 'Client reviewing board resolution signatory with corporate secretary.',
            ],
            [
                'id' => 'FUP-002',
                'ref_no' => 'KMC-MON-2026114',
                'date_badge' => 'Nov 19',
                'due_date' => '2026-11-19',
                'client_name' => 'Saints and Lattes Restaurant',
                'remarks' => 'Follow-up on Monthly Retainers Contract',
                'assigned_to' => 'Sheila',
                'status' => 'For Follow-up',
                'client_response' => 'Sent Viber message and email copy; owner promised signed conforme by Thursday.',
            ],
            [
                'id' => 'FUP-003',
                'ref_no' => 'KMC-SEC-2026116',
                'date_badge' => 'Nov 20',
                'due_date' => '2026-11-20',
                'client_name' => 'ZMD Ecommerce Corporation',
                'remarks' => 'Confirm SEC registration engagement & COR turnover',
                'assigned_to' => 'Beyonce',
                'status' => 'Pending Docs',
                'client_response' => 'Client verbally accepted; waiting for scanned government IDs and SEC name verification slip.',
            ],
            [
                'id' => 'FUP-004',
                'ref_no' => 'KMC-LOA-2026115',
                'date_badge' => 'Nov 20',
                'due_date' => '2026-11-20',
                'client_name' => 'Jose Calma Development Corp.',
                'remarks' => 'Follow-up on Tax Department / BIR LOA Proposal',
                'assigned_to' => 'Kayla',
                'status' => 'For Follow-up',
                'client_response' => 'Scheduled call with Accounting Head regarding 50% downpayment for BIR LOA handling.',
            ],
            [
                'id' => 'FUP-005',
                'ref_no' => 'KMC-TD-2026111',
                'date_badge' => 'Nov 21',
                'due_date' => '2026-11-21',
                'client_name' => 'Sun Maru Global Marketing Corp.',
                'remarks' => 'Tax Dept / LOA proposal – client\'s decision',
                'assigned_to' => 'Kayla',
                'status' => 'For Follow-up',
                'client_response' => 'Discussed 50% DP requirement and checklist of books needed for RDO 026 LOA.',
            ],
        ],
        'turnovers' => [
            [
                'turnover_id' => 'TOV-2026-001',
                'ref_no' => 'KMC-AUD-2026113',
                'client_name' => 'Kush & Kush Corporation',
                'nature' => 'Audit',
                'agreed_pf' => 60000.00,
                'scope_of_work' => 'Audit / Internal Control Review & Annual AFS Preparation',
                'cor_attached' => 'COR_2303_KushCorp.pdf',
                'supporting_docs' => 'Signed Audit Contract KMC-AUD-2026113, Prior_Year_AFS_TrialBalance.pdf',
                'endorsed_by' => 'Angel (Audit Contract Specialist)',
                'endorsed_to_team' => 'Team MAC (Monica Castillo / Steph)',
                'endorsed_at' => '2026-11-10 09:30',
                'ops_status' => 'Acknowledged by Operations',
                'acknowledged_by' => 'Monica Castillo (Owner / Team Leader)',
                'acknowledged_at' => '2026-11-10 11:15',
            ],
            [
                'turnover_id' => 'TOV-2026-002',
                'ref_no' => 'KMC-MON-2026110',
                'client_name' => 'Sun Maru Global Marketing Corp.',
                'nature' => 'Monthly',
                'agreed_pf' => 16000.00,
                'scope_of_work' => 'KMC Inventory & Accounting System Setup + Monthly Retainer',
                'cor_attached' => 'COR_2303_SunMaruGlobal.pdf',
                'supporting_docs' => 'Signed Monthly Contract KMC-MON-2026110, SOA #243013',
                'endorsed_by' => 'Sheila (Monthly Retainers Specialist)',
                'endorsed_to_team' => 'Team Angel & Billing Team (Moniks / Erika)',
                'endorsed_at' => '2026-11-09 14:00',
                'ops_status' => 'Acknowledged by Operations',
                'acknowledged_by' => 'Moniks (Billing & Operations Co-TL)',
                'acknowledged_at' => '2026-11-09 15:05',
            ],
        ],
    ];
}

/**
 * Parse historical & current proposals from proposals_raw.csv (uploaded Excel export)
 * so all missing proposals and their exact dates populate Proposal Monitoring & Bar Chart.
 */
function kmc_mkt_parse_proposals_csv(): array {
    $csvPath = __DIR__ . '/proposals_raw.csv';
    if (!is_file($csvPath)) {
        return [];
    }
    $fp = @fopen($csvPath, 'r');
    if (!$fp) {
        return [];
    }

    $monthMap = [
        'january' => 1, 'february' => 2, 'march' => 3, 'april' => 4,
        'may' => 5, 'june' => 6, 'july' => 7, 'august' => 8,
        'september' => 9, 'october' => 10, 'november' => 11, 'december' => 12,
    ];

    $parseMoney = function ($raw): float {
        $s = trim((string)$raw);
        if ($s === '') return 0.0;
        if (preg_match('/([0-9][0-9,]*(?:\.[0-9]+)?)/', $s, $m)) {
            return (float)str_replace(',', '', $m[1]);
        }
        return 0.0;
    };

    $curYear  = 2026;
    $curMonth = 11;
    $curDay   = 1;
    $seenJan  = false;
    $results  = [];
    $seq      = 0;

    while (($row = fgetcsv($fp)) !== false) {
        $c0 = trim((string)($row[0] ?? ''));
        $c1 = trim((string)($row[1] ?? ''));
        $c2 = trim((string)($row[2] ?? ''));
        $c3 = trim((string)($row[3] ?? ''));
        $c4 = trim((string)($row[4] ?? ''));
        $c5 = trim((string)($row[5] ?? ''));
        $c6 = trim((string)($row[6] ?? ''));
        $c7 = trim((string)($row[7] ?? ''));
        $c8 = trim((string)($row[8] ?? ''));
        $c9 = trim((string)($row[9] ?? ''));
        $c10 = trim((string)($row[10] ?? ''));

        $c0Low = strtolower($c0);
        if ($c0Low === 'legend' || stripos($c0, 'KMC SPECIAL PROJECT') !== false || stripos($c0, 'KMC MARKETING PROJECT') !== false) {
            break;
        }
        if (isset($monthMap[$c0Low])) {
            $newMonth = $monthMap[$c0Low];
            if ($seenJan && $newMonth === 12) {
                $curYear = 2025;
            }
            if ($newMonth === 1) {
                $seenJan = true;
            }
            $curMonth = $newMonth;
            $curDay   = 1;
        }

        if ($c1 !== '' && ctype_digit($c1)) {
            $d = (int)$c1;
            if ($d >= 1 && $d <= 31) {
                $curDay = $d;
            }
        }

        // Skip header/empty rows (must have a Client Name in col 2 and either code or description)
        if ($c2 === '' || strtolower($c2) === 'client' || ($c3 === '' && $c7 === '')) {
            continue;
        }

        $seq++;
        // Clean ref_no (first line if multi-line note)
        $refClean = trim(preg_split('/\r\n|\r|\n/', $c3)[0] ?? '');
        if ($refClean === '') {
            $refClean = sprintf('KMC-CSV-%04d%02d-%03d', $curYear, $curMonth, $seq);
        }

        // Infer year from ref code if explicitly 2025 or 2026
        $rowYear = $curYear;
        if (preg_match('/(202[4-7])(0[1-9]|1[0-2])/', $refClean, $ym)) {
            $rowYear = (int)$ym[1];
        }
        $maxDay = cal_days_in_month(CAL_GREGORIAN, $curMonth, $rowYear);
        $safeDay = min($curDay, $maxDay);
        $createdAt = sprintf('%04d-%02d-%02d', $rowYear, $curMonth, $safeDay);

        // Normalize Author -> Specialist name
        $authLow = strtolower($c4);
        if (strpos($authLow, 'kayla') !== false) $prepBy = 'Kayla';
        elseif (strpos($authLow, 'sheila') !== false) $prepBy = 'Sheila';
        elseif (strpos($authLow, 'beyonce') !== false) $prepBy = 'Beyonce';
        elseif (strpos($authLow, 'angel') !== false) $prepBy = 'Angel';
        elseif ($c4 !== '') $prepBy = $c4;
        else $prepBy = 'Kayla';

        // Normalize Nature & Contract Type
        $natRaw = strtolower($c5 . ' ' . $c6);
        if (strpos($natRaw, 'audit') !== false) {
            $nature = 'Audit';
            $contractType = 'Audit Contract';
        } elseif (strpos($natRaw, 'monthly') !== false || strpos($natRaw, 'mon') !== false || strpos($natRaw, 'quickbooks') !== false) {
            $nature = 'Monthly';
            $contractType = 'Monthly Retainers Contract';
        } elseif (strpos($natRaw, 'sec') !== false) {
            $nature = 'Tax Department (includes LOA and SEC)';
            $contractType = 'SEC Proposal';
        } else {
            $nature = 'Tax Department (includes LOA and SEC)';
            $contractType = 'Tax Department Proposal';
        }

        $quoted = $parseMoney($c8);
        $final  = $parseMoney($c9);
        if ($final <= 0.0) {
            $final = $quoted;
        }

        // Normalize Status
        $stRaw = strtolower($c10);
        if (strpos($stRaw, 'engaged') !== false) {
            $status = 'Engaged';
        } elseif (strpos($stRaw, 'approved') !== false) {
            $status = 'Approved';
        } elseif (strpos($stRaw, 'sent') !== false) {
            $status = 'Sent';
        } elseif (strpos($stRaw, 'follow') !== false || strpos($stRaw, 'review') !== false || strpos($stRaw, 'negotiat') !== false) {
            $status = 'For Follow-up';
        } elseif (strpos($stRaw, 'lost') !== false || strpos($stRaw, 'closed') !== false || strpos($stRaw, 'declin') !== false) {
            $status = 'Declined';
        } else {
            $status = 'For Approval';
        }

        $descClean = trim(preg_replace('/\s+/', ' ', $c7));
        if ($descClean === '') {
            $descClean = $c5 ?: 'Engagement Proposal';
        }

        $results[] = [
            'ref_no'        => $refClean,
            'client_id'     => '',
            'client_name'   => trim(preg_replace('/\s+/', ' ', $c2)),
            'client_email'  => '',
            'nature'        => $nature,
            'contract_type' => $contractType,
            'scope_summary' => $descClean,
            'service_codes' => [],
            'scope_details' => $descClean,
            'standard_pf'   => $quoted,
            'final_pf'      => $final,
            'is_negotiated' => ($final > 0 && $quoted > 0 && abs($final - $quoted) > 0.01),
            'prepared_by'   => $prepBy,
            'status'        => $status,
            'approval_by'   => in_array($status, ['Approved', 'Sent', 'For Follow-up', 'Engaged'], true) ? 'Kenneth Castillo' : '',
            'approval_date' => in_array($status, ['Approved', 'Sent', 'For Follow-up', 'Engaged'], true) ? $createdAt : '',
            'admin_remarks' => 'Imported from KMC Proposal Monitoring Excel (' . ($c10 ?: 'Active') . ')',
            'email_sent_at' => in_array($status, ['Sent', 'For Follow-up', 'Engaged'], true) ? $createdAt : '',
            'created_at'    => $createdAt,
        ];
    }

    fclose($fp);
    return $results;
}

function kmc_mkt_merge_csv_proposals(array &$store): bool {
    if (!empty($store['csv_synced_v1'])) {
        return false;
    }
    $csvRows = kmc_mkt_parse_proposals_csv();
    if (empty($csvRows)) {
        return false;
    }

    $existingKeys = [];
    foreach ($store['proposals'] ?? [] as $p) {
        $k = strtoupper(trim((string)($p['ref_no'] ?? ''))) . '|' . strtolower(trim((string)($p['client_name'] ?? '')));
        $existingKeys[$k] = true;
    }

    $added = 0;
    foreach ($csvRows as $row) {
        $k = strtoupper(trim($row['ref_no'])) . '|' . strtolower(trim($row['client_name']));
        if (!isset($existingKeys[$k])) {
            $store['proposals'][] = $row;
            $existingKeys[$k] = true;
            $added++;
        }
    }

    // Sort newest first by created_at
    usort($store['proposals'], function ($a, $b) {
        return strcmp((string)($b['created_at'] ?? ''), (string)($a['created_at'] ?? ''));
    });

    $store['csv_synced_v1'] = true;
    return $added > 0;
}

function kmc_mkt_load(): array {
    $pdo = kmc_pdo();
    $store = null;

    if ($pdo instanceof PDO) {
        try {
            $stmt = $pdo->prepare("SELECT payload FROM kmc_state_store WHERE store_key = 'marketing_module_v2' LIMIT 1");
            $stmt->execute();
            $row = $stmt->fetch();
            if ($row && !empty($row['payload'])) {
                $dbData = json_decode((string)$row['payload'], true);
                if (is_array($dbData) && isset($dbData['clients'], $dbData['proposals']) && is_array($dbData['clients']) && is_array($dbData['proposals']) && !empty($dbData['master_pf'])) {
                    $store = $dbData;
                }
            }
        } catch (Throwable $e) {
            // Fall through
        }
    }

    if (!$store && file_exists(KMC_MKT_FILE)) {
        $data = json_decode((string)@file_get_contents(KMC_MKT_FILE), true);
        // Accept valid v2 schema even when clients/proposals are intentionally empty (fresh start)
        if (is_array($data) && isset($data['clients'], $data['proposals']) && is_array($data['clients']) && is_array($data['proposals']) && !empty($data['master_pf'])) {
            $store = $data;
        }
    }

    if (!$store) {
        $store = kmc_mkt_default_store();
    }

    // Normalize any legacy Taglish inquiry source labels to professional English
    $srcMap = [
        '1. Walk-in sa Office'                    => 'Walk-in (Office Visit)',
        '2. Existing Client (may need ipaprocess)' => 'Existing Client (Additional Service)',
        '3. Referral'                             => 'Client Referral',
        '4. Facebook Page'                        => 'Facebook Page / Social Media',
    ];
    $srcUpdated = false;
    foreach ($store['clients'] as &$cli) {
        $oldSrc = (string)($cli['source'] ?? '');
        if (isset($srcMap[$oldSrc])) {
            $cli['source'] = $srcMap[$oldSrc];
            $srcUpdated = true;
        }
    }
    unset($cli);

    if (kmc_mkt_merge_csv_proposals($store) || $srcUpdated) {
        kmc_mkt_save($store);
    } elseif ($pdo instanceof PDO && !isset($row['payload'])) {
        kmc_mkt_save($store);
    }

    return $store;
}

function kmc_mkt_save(array $store): void {
    $json = json_encode($store, JSON_PRETTY_PRINT);
    @file_put_contents(KMC_MKT_FILE, $json);

    $pdo = kmc_pdo();
    if ($pdo instanceof PDO) {
        try {
            $stmt = $pdo->prepare("
                INSERT INTO kmc_state_store (store_key, payload)
                VALUES ('marketing_module_v2', ?)
                ON DUPLICATE KEY UPDATE payload = VALUES(payload)
            ");
            $stmt->execute([$json]);
        } catch (Throwable $e) {
            // Graceful fallback
        }
    }
}

function kmc_mkt_is_admin(array $me): bool {
    $role = strtolower((string)($me['role'] ?? ''));
    $sessRole = strtolower((string)($_SESSION['user']['role'] ?? ''));
    $email = strtolower(trim((string)($me['email'] ?? '')));
    return $role === 'owner'
        || $role === 'admin'
        || $sessRole === 'admin'
        || in_array($email, ['kenneth@kmcastillo.com', 'kenneth.castillo@kmcastillo.com', 'monica@kmcastillo.com'], true);
}

/**
 * Fetch live HRIS employees from MySQL (`employees` + `users`) for Marketing System integration.
 */
function kmc_mkt_hris_staff(): array {
    $staff = [];
    if (!function_exists('kmc_pdo')) {
        return $staff;
    }
    $pdo = kmc_pdo();
    if (!($pdo instanceof PDO)) {
        return $staff;
    }
    try {
        if (!function_exists('kmc_ac_load_store')) {
            $acFile = dirname(__DIR__) . '/shared/access_control_helper.php';
            if (is_file($acFile)) {
                require_once $acFile;
            }
        }
        $acStore = function_exists('kmc_ac_load_store') ? kmc_ac_load_store($pdo) : null;

        $rows = $pdo->query("
            SELECT e.id, e.user_id, e.employee_code, e.full_name, e.email,
                   e.department, e.position, e.employment_status, e.profile_picture,
                   u.role, u.is_active
            FROM employees e
            LEFT JOIN users u ON u.id = e.user_id
            WHERE COALESCE(u.is_active, 1) = 1
            ORDER BY e.id ASC
        ")->fetchAll();

        foreach ($rows as $r) {
            $deptL = strtolower((string)($r['department'] ?? ''));
            $posL  = strtolower((string)($r['position'] ?? ''));
            $roleL = strtolower((string)($r['role'] ?? 'employee'));
            $isAdminRow = ($roleL === 'admin');

            if ($acStore !== null && function_exists('kmc_ac_effective_apps')) {
                $uRow = [
                    'id'         => (int)($r['user_id'] ?? 0),
                    'role'       => $roleL,
                    'full_name'  => (string)($r['full_name'] ?? ''),
                    'email'      => (string)($r['email'] ?? ''),
                    'department' => (string)($r['department'] ?? ''),
                    'position'   => (string)($r['position'] ?? ''),
                ];
                $eff = kmc_ac_effective_apps($uRow, $acStore);
                $isMktRow = !empty($eff['crm']);
            } else {
                $isMktRow = $isAdminRow
                    || strpos($deptL, 'marketing') !== false
                    || strpos($posL, 'marketing') !== false
                    || strpos($deptL, 'proposal') !== false
                    || strpos($posL, 'proposal') !== false;
            }

            $photoUrl = !empty($r['profile_picture'])
                ? ('../Human Resources Information System/profile-photo.php?id=' . (int)$r['id'] . '&v=' . urlencode((string)$r['profile_picture']))
                : '';

            $staff[] = [
                'id'            => (int)$r['id'],
                'code'          => (string)($r['employee_code'] ?? ''),
                'full_name'     => (string)($r['full_name'] ?? ''),
                'email'         => (string)($r['email'] ?? ''),
                'department'    => (string)($r['department'] ?: 'Operations'),
                'position'      => (string)($r['position'] ?: 'Team Member'),
                'status'        => (string)($r['employment_status'] ?: 'Active'),
                'role'          => $roleL,
                'is_admin'      => $isAdminRow,
                'is_marketing'  => $isMktRow,
                'photo_url'     => $photoUrl,
            ];
        }
    } catch (Throwable $e) {}
    return $staff;
}

/**
 * 100% Live-Computed Dashboard & Pipeline Metrics across the 3 Official Proposal Natures:
 * 1. Audit (Angel)
 * 2. Tax Department (includes LOA and SEC) (Kayla & Beyonce)
 * 3. Monthly (Sheila)
 */
function kmc_mkt_compute_metrics(array $store): array {
    $proposals = $store['proposals'] ?? [];

    $forApprovalCount = 0;
    $approvedCount = 0;
    $sentCount = 0;
    $followupCount = 0;
    $engagedCount = 0;
    $draftRevCount = 0;
    $declinedCount = 0;
    $totalQuotedValue = 0.0;

    // 3 Official Natures tally
    $natureTally = [
        'Tax Department (includes LOA and SEC)' => ['name' => 'Tax Department (LOA & SEC)', 'specialist' => 'Kayla & Beyonce', 'color' => '#3b82f6', 'count' => 0, 'sum_pf' => 0.0],
        'Monthly'                               => ['name' => 'Monthly Retainers',          'specialist' => 'Sheila',          'color' => '#22c55e', 'count' => 0, 'sum_pf' => 0.0],
        'Audit'                                 => ['name' => 'Audit Contract',             'specialist' => 'Angel',           'color' => '#facc15', 'count' => 0, 'sum_pf' => 0.0],
    ];

    // Marketing Specialist live performance
    $teamStats = [
        'Angel'   => ['name' => 'Angel',   'code' => 'KMC-003', 'role' => 'Audit Contract Specialist',          'nature' => '1. Audit',                             'proposals' => 0, 'value' => 0.0, 'engaged' => 0, 'pending' => 0],
        'Sheila'  => ['name' => 'Sheila',  'code' => 'KMC-012', 'role' => 'Monthly Retainers Contract',         'nature' => '3. Monthly',                           'proposals' => 0, 'value' => 0.0, 'engaged' => 0, 'pending' => 0],
        'Beyonce' => ['name' => 'Beyonce', 'code' => 'KMC-011', 'role' => 'SEC Proposal Specialist',            'nature' => '2. Tax Department (includes LOA & SEC)','proposals' => 0, 'value' => 0.0, 'engaged' => 0, 'pending' => 0],
        'Kayla'   => ['name' => 'Kayla',   'code' => 'KMC-020', 'role' => 'Tax Department & LOA Specialist',    'nature' => '2. Tax Department (includes LOA & SEC)','proposals' => 0, 'value' => 0.0, 'engaged' => 0, 'pending' => 0],
    ];

    foreach ($proposals as $p) {
        $st = $p['status'] ?? 'For Approval';
        $pf = (float)($p['final_pf'] ?? 0);
        $totalQuotedValue += $pf;

        if ($st === 'For Approval') $forApprovalCount++;
        elseif ($st === 'Approved') $approvedCount++;
        elseif ($st === 'Sent') $sentCount++;
        elseif ($st === 'For Follow-up') $followupCount++;
        elseif ($st === 'Engaged') $engagedCount++;
        elseif ($st === 'Draft / For Revision') $draftRevCount++;
        elseif ($st === 'Declined') $declinedCount++;

        // Map to one of the 3 Official Natures
        $nat = $p['nature'] ?? 'Tax Department (includes LOA and SEC)';
        if (stripos($nat, 'Audit') !== false) {
            $nKey = 'Audit';
        } elseif (stripos($nat, 'Monthly') !== false && stripos($nat, 'SEC') === false) {
            $nKey = 'Monthly';
        } else {
            $nKey = 'Tax Department (includes LOA and SEC)';
        }
        $natureTally[$nKey]['count']++;
        $natureTally[$nKey]['sum_pf'] += $pf;

        // Specialist stats (supports both default specialists & any live HRIS staff)
        $prep = trim((string)($p['prepared_by'] ?? 'Angel'));
        if ($prep === '') $prep = 'Angel';
        if (!isset($teamStats[$prep])) {
            $teamStats[$prep] = [
                'name'      => $prep,
                'code'      => 'HRIS',
                'role'      => 'HRIS Linked Specialist',
                'nature'    => $nat,
                'proposals' => 0,
                'value'     => 0.0,
                'engaged'   => 0,
                'pending'   => 0,
            ];
        }
        $teamStats[$prep]['proposals']++;
        $teamStats[$prep]['value'] += $pf;
        if ($st === 'Engaged') {
            $teamStats[$prep]['engaged']++;
        }
        if ($st === 'For Approval') {
            $teamStats[$prep]['pending']++;
        }
    }

    $totalProposals = count($proposals);
    $conversionRate = $totalProposals > 0 ? round(($engagedCount / $totalProposals) * 100, 1) : 0.0;

    $natureBreakdown = [];
    foreach ($natureTally as $key => $row) {
        $pct = $totalProposals > 0 ? (int)round(($row['count'] / $totalProposals) * 100) : 0;
        $avg = $row['count'] > 0 ? round($row['sum_pf'] / $row['count'], 0) : 0;
        $natureBreakdown[] = [
            'key'        => $key,
            'name'       => $row['name'],
            'specialist' => $row['specialist'],
            'color'      => $row['color'],
            'count'      => $row['count'],
            'pct'        => $pct,
            'avg_pf'     => $avg,
            'sum_pf'     => $row['sum_pf'],
        ];
    }

    // 100% Live 12-Month Proposal Trend computed from actual proposal `created_at` dates
    $trendYear = (int)date('Y');
    $monthNames = [
        1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr',
        5 => 'May', 6 => 'Jun', 7 => 'Jul', 8 => 'Aug',
        9 => 'Sep', 10 => 'Oct', 11 => 'Nov', 12 => 'Dec',
    ];
    $monthlyTrend = [];
    foreach ($monthNames as $mNum => $mLbl) {
        $ym = sprintf('%04d-%02d', $trendYear, $mNum);
        $monthlyTrend[$mLbl] = [
            'label' => $mLbl,
            'ym'    => $ym,
            'count' => 0,
            'value' => 0.0,
        ];
    }
    foreach ($proposals as $p) {
        $dt = trim((string)($p['created_at'] ?? ''));
        $ts = $dt !== '' ? strtotime($dt) : false;
        if ($ts !== false && (int)date('Y', $ts) === $trendYear) {
            $mIdx = (int)date('n', $ts);
            $mLbl = $monthNames[$mIdx] ?? null;
            if ($mLbl && isset($monthlyTrend[$mLbl])) {
                $monthlyTrend[$mLbl]['count']++;
                $monthlyTrend[$mLbl]['value'] += (float)($p['final_pf'] ?? 0);
            }
        }
    }

    return [
        'total_proposals'   => $totalProposals,
        'for_approval'      => $forApprovalCount,
        'proposals_sent'    => $sentCount + $approvedCount,
        'engaged_clients'   => $engagedCount,
        'total_value'       => $totalQuotedValue,
        'conversion_rate'   => $conversionRate,
        'pipe_draft'        => $draftRevCount,
        'pipe_approval'     => $forApprovalCount,
        'pipe_sent'         => $sentCount + $approvedCount,
        'pipe_followup'     => $followupCount,
        'pipe_engaged'      => $engagedCount,
        'pipe_declined'     => $declinedCount,
        'nature_breakdown'  => $natureBreakdown,
        'monthly_trend'     => $monthlyTrend,
        'trend_year'        => $trendYear,
        'team_performance'  => $teamStats,
    ];
}

/**
 * Dynamic Company & Proposal Contract Branding Settings (editable by Level 1 Admin in Master PF tab).
 */
function kmc_mkt_branding(array $store): array {
    $defaults = [
        'company_name'   => 'K.M. CASTILLO TAX AND ACCOUNTING SERVICES',
        'brand_title'    => 'KM CASTILLO',
        'brand_subtitle' => 'TAX AND ACCOUNTING SERVICES',
        'approver_name'  => 'Kenneth Castillo',
        'approver_title' => 'Owner / Manager',
        'address'        => "Ground Floor Rosas Arcade Building 262 General Luna\nMalabon City, Metro Manila, Philippines 1470",
        'email'          => 'admin@kmcastillo.com',
        'payment_terms'  => "Final Engagement Document: Upon signature by the Client below, this approved proposal serves as the official and binding Engagement Agreement.\nPayment Terms: For special projects (BIR LOA, SEC/BIR Registration, Audit/AFS), a 50% Downpayment is required prior to onboarding and execution unless explicitly authorized by the Owner/Manager. Monthly retainers are billed via official Statement of Account (SOA).\nOut-of-Pocket & Government Fees: Official BIR taxes, penalties, SEC filing fees, and LGU regulatory fees are for the account of the Client and supported by official receipts.",
        'bank_details'   => 'UnionBank of the Philippines (Acct No. 0031-7000-5532) or BPI (Acct No. 3979-5272-37) under K.M. Castillo Tax and Accounting Services.',
    ];
    $saved = (isset($store['branding']) && is_array($store['branding'])) ? $store['branding'] : [];
    $merged = array_merge($defaults, $saved);
    foreach ($defaults as $k => $v) {
        if (trim((string)($merged[$k] ?? '')) === '') {
            $merged[$k] = $v;
        }
    }
    return $merged;
}

/**
 * Stable per-user key for tracking read/unread state of Marketing notifications.
 */
function kmc_mkt_user_key(array $me): string {
    $email = strtolower(trim((string)($me['email'] ?? ($_SESSION['user']['email'] ?? ''))));
    if ($email !== '') {
        return 'email:' . $email;
    }
    $uid = (int)($me['id'] ?? ($_SESSION['user']['id'] ?? 0));
    if ($uid > 0) {
        return 'uid:' . $uid;
    }
    $name = strtolower(trim((string)($me['name'] ?? ($_SESSION['user']['name'] ?? 'user'))));
    return 'name:' . $name;
}

/**
 * Push a new notification into the Marketing store (capped at 200 latest entries).
 */
function kmc_mkt_push_notification(array &$store, array $notif): array {
    if (!isset($store['notifications']) || !is_array($store['notifications'])) {
        $store['notifications'] = [];
    }
    $entry = [
        'id'             => 'NTF-' . strtoupper(bin2hex(random_bytes(4))),
        'audience'       => (string)($notif['audience'] ?? 'admin'), // 'admin' | 'employee'
        'target_email'   => strtolower(trim((string)($notif['target_email'] ?? ''))),
        'target_name'    => trim((string)($notif['target_name'] ?? '')),
        'target_user_id' => (int)($notif['target_user_id'] ?? 0),
        'type'           => (string)($notif['type'] ?? 'info'),
        'ref_no'         => (string)($notif['ref_no'] ?? ''),
        'client_name'    => (string)($notif['client_name'] ?? ''),
        'title'          => (string)($notif['title'] ?? 'Marketing Notification'),
        'message'        => (string)($notif['message'] ?? ''),
        'actor_name'     => (string)($notif['actor_name'] ?? ''),
        'tab'            => (string)($notif['tab'] ?? 'view-proposal-monitoring'),
        'created_at'     => date('Y-m-d H:i'),
        'read_by'        => [],
    ];
    array_unshift($store['notifications'], $entry);
    if (count($store['notifications']) > 200) {
        $store['notifications'] = array_slice($store['notifications'], 0, 200);
    }
    return $entry;
}

/**
 * Check if a given notification is visible to the current user.
 */
function kmc_mkt_notification_matches_user(array $n, array $me, bool $isAdmin, string $hrisFullName = ''): bool {
    $aud = (string)($n['audience'] ?? '');
    if ($aud === 'admin') {
        return $isAdmin;
    }
    if ($aud === 'employee') {
        $myEmail = strtolower(trim((string)($me['email'] ?? ($_SESSION['user']['email'] ?? ''))));
        $myUid   = (int)($me['id'] ?? ($_SESSION['user']['id'] ?? 0));
        $myNames = array_filter(array_unique([
            strtolower(trim((string)($me['name'] ?? ''))),
            strtolower(trim((string)($_SESSION['user']['name'] ?? ''))),
            strtolower(trim($hrisFullName)),
        ]));

        $tEmail = strtolower(trim((string)($n['target_email'] ?? '')));
        $tUid   = (int)($n['target_user_id'] ?? 0);
        $tName  = strtolower(trim((string)($n['target_name'] ?? '')));

        if ($tEmail !== '' && $myEmail !== '' && $tEmail === $myEmail) {
            return true;
        }
        if ($tUid > 0 && $myUid > 0 && $tUid === $myUid) {
            return true;
        }
        if ($tName !== '' && !empty($myNames)) {
            foreach ($myNames as $mn) {
                if ($mn === $tName) {
                    return true;
                }
                // Match first-name specialist aliases (e.g. "Sheila" <-> "Sheila Marie ...")
                $tFirst = explode(' ', $tName)[0] ?? '';
                $mFirst = explode(' ', $mn)[0] ?? '';
                if ($tFirst !== '' && $mFirst !== '' && strlen($tFirst) >= 3 && $tFirst === $mFirst) {
                    return true;
                }
            }
        }
        return false;
    }
    return false;
}

/**
 * Retrieve notifications visible to the logged-in user along with their unread count.
 */
function kmc_mkt_get_user_notifications(array $store, array $me, bool $isAdmin, string $hrisFullName = ''): array {
    $all = (isset($store['notifications']) && is_array($store['notifications'])) ? $store['notifications'] : [];
    $uKey = kmc_mkt_user_key($me);
    $items = [];
    $unreadCount = 0;

    foreach ($all as $n) {
        if (!is_array($n)) continue;
        if (!kmc_mkt_notification_matches_user($n, $me, $isAdmin, $hrisFullName)) continue;
        $readBy = (isset($n['read_by']) && is_array($n['read_by'])) ? $n['read_by'] : [];
        $isRead = in_array($uKey, $readBy, true);
        if (!$isRead) {
            $unreadCount++;
        }
        $n['is_read'] = $isRead;
        $items[] = $n;
        if (count($items) >= 40) {
            break;
        }
    }

    return [
        'items'        => $items,
        'unread_count' => $unreadCount,
    ];
}

/**
 * Resolve active Admin email addresses from HRIS users table (best-effort).
 */
function kmc_mkt_resolve_admin_emails(array $branding): array {
    $emails = [];
    $pdo = kmc_pdo();
    if ($pdo instanceof PDO) {
        try {
            $st = $pdo->query("SELECT email FROM users WHERE is_active = 1 AND LOWER(role) IN ('admin','owner','super_admin') AND email IS NOT NULL AND email != ''");
            if ($st) {
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $em = strtolower(trim((string)($r['email'] ?? '')));
                    if ($em !== '' && filter_var($em, FILTER_VALIDATE_EMAIL)) {
                        $emails[$em] = $em;
                    }
                }
            }
        } catch (Throwable $e) {}
    }
    $brandEmail = strtolower(trim((string)($branding['email'] ?? '')));
    if ($brandEmail !== '' && filter_var($brandEmail, FILTER_VALIDATE_EMAIL) && empty($emails)) {
        $emails[$brandEmail] = $brandEmail;
    }
    return array_values($emails);
}

/**
 * Resolve employee email from proposal metadata or HRIS employees/users lookup.
 */
function kmc_mkt_resolve_employee_email(array $proposal): string {
    $direct = strtolower(trim((string)($proposal['created_by_email'] ?? '')));
    if ($direct !== '' && filter_var($direct, FILTER_VALIDATE_EMAIL)) {
        return $direct;
    }
    $pdo = kmc_pdo();
    if (!($pdo instanceof PDO)) {
        return '';
    }
    $uid = (int)($proposal['created_by_id'] ?? 0);
    if ($uid > 0) {
        try {
            $st = $pdo->prepare('SELECT email FROM users WHERE id = ? AND is_active = 1 LIMIT 1');
            $st->execute([$uid]);
            $em = strtolower(trim((string)($st->fetchColumn() ?: '')));
            if ($em !== '' && filter_var($em, FILTER_VALIDATE_EMAIL)) {
                return $em;
            }
        } catch (Throwable $e) {}
    }
    $name = trim((string)($proposal['created_by_name'] ?? ($proposal['prepared_by'] ?? '')));
    if ($name !== '') {
        try {
            $st = $pdo->prepare('SELECT email FROM employees WHERE LOWER(full_name) = ? OR LOWER(full_name) LIKE ? LIMIT 1');
            $low = strtolower($name);
            $st->execute([$low, $low . ' %']);
            $em = strtolower(trim((string)($st->fetchColumn() ?: '')));
            if ($em !== '' && filter_var($em, FILTER_VALIDATE_EMAIL)) {
                return $em;
            }
        } catch (Throwable $e) {}
    }
    return '';
}

/**
 * Send a branded Marketing workflow notification email (best-effort, non-blocking).
 */
function kmc_mkt_send_proposal_notif_email(
    array $recipients,
    array $branding,
    string $subject,
    string $headline,
    string $badgeText,
    string $badgeColor,
    array $rows,
    string $portalUrl,
    string $ctaLabel
): void {
    if (empty($recipients) || !function_exists('kmc_send_smtp_email')) {
        return;
    }
    $rowsHtml = '';
    $rowsPlain = '';
    foreach ($rows as $label => $val) {
        $rowsHtml .= "<tr><td style='padding:7px 10px;border:1px solid #e2e8f0;background:#f8fafc;font-weight:700;color:#334155;width:165px;'>" . htmlspecialchars((string)$label) . "</td>"
            . "<td style='padding:7px 10px;border:1px solid #e2e8f0;color:#0f172a;'>" . htmlspecialchars((string)$val) . "</td></tr>";
        $rowsPlain .= "{$label}: {$val}\n";
    }
    $html = "<div style='font-family:Segoe UI,Arial,sans-serif;color:#0f172a;max-width:600px;margin:0 auto;border:1px solid #e2e8f0;border-radius:10px;overflow:hidden;'>"
        . "<div style='background:#0B132B;color:#fff;padding:18px 22px;'>"
        . "<div style='font-size:11px;letter-spacing:1.2px;text-transform:uppercase;color:#93c5fd;font-weight:700;'>" . htmlspecialchars($branding['company_name'] ?? 'KM Castillo Eco System') . "</div>"
        . "<h2 style='margin:6px 0 0;font-size:18px;color:#fff;'>" . htmlspecialchars($headline) . "</h2>"
        . "</div>"
        . "<div style='padding:20px 22px;background:#fff;'>"
        . "<div style='display:inline-block;background:" . htmlspecialchars($badgeColor) . ";color:#fff;font-size:12px;font-weight:700;padding:4px 12px;border-radius:999px;margin-bottom:14px;'>" . htmlspecialchars($badgeText) . "</div>"
        . "<table style='width:100%;border-collapse:collapse;font-size:13px;margin:8px 0 18px;'>{$rowsHtml}</table>"
        . "<p style='margin:0;'><a href='" . htmlspecialchars($portalUrl) . "' style='display:inline-block;background:#1e3a8a;color:#fff;padding:10px 18px;border-radius:7px;text-decoration:none;font-weight:700;font-size:13px;'>" . htmlspecialchars($ctaLabel) . "</a></p>"
        . "</div></div>";
    $plain = "{$headline}\nStatus: {$badgeText}\n\n{$rowsPlain}\nOpen Dashboard: {$portalUrl}";

    foreach ($recipients as $to) {
        try {
            @kmc_send_smtp_email([], (string)$to, $subject, $html, $plain);
        } catch (Throwable $e) {
            // Never block UI if SMTP fails
        }
    }
}
