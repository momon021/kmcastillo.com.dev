<?php
declare(strict_types=1);

/**
 * KMC Ecosystem — Centralized Level 1 Admin Access & Company Control Helper
 * Stores per-company app enablement and per-user per-app access overrides in `kmc_state_store` (`kmc_access_control_v1`).
 */

if (!function_exists('kmc_ac_apps_catalog')) {
    function kmc_ac_apps_catalog(): array {
        return [
            'operations' => [
                'key'   => 'operations',
                'title' => 'KMC Operations',
                'short' => 'Operations',
                'line1' => 'Enterprise Operations Management',
                'line2' => 'Audit, Tax, Monthly, Billing & Approvals',
                'btn'   => 'Access Operations',
                'url'   => '../KMC_Operations/index.php',
                'theme' => 'card-yellow',
                'logo'  => 'marketing_logo',
            ],
            'hris' => [
                'key'   => 'hris',
                'title' => 'HRIS',
                'short' => 'HRIS',
                'line1' => 'Human Resource Information System',
                'line2' => 'Employee & 201 File Mgmt',
                'btn'   => 'Access HRIS',
                'url'   => 'index.php',
                'theme' => 'card-yellow',
                'logo'  => 'hr_information_system_logo',
            ],
            'payroll' => [
                'key'   => 'payroll',
                'title' => 'Payroll',
                'short' => 'Payroll',
                'line1' => 'Enterprise Payroll System',
                'line2' => 'Salary, Statutory & Payslips',
                'btn'   => 'Access Payroll',
                'url'   => '../KMC_Payroll/index.php',
                'theme' => 'card-white',
                'logo'  => 'payroll_system_logo',
            ],
            'crm' => [
                'key'   => 'crm',
                'title' => 'Marketing',
                'short' => 'Marketing',
                'line1' => 'Marketing & Proposal Pipeline',
                'line2' => 'Campaigns & Proposals',
                'btn'   => 'Access Marketing',
                'url'   => '../CRM_and_Proposal_Pipeline/index.php',
                'theme' => 'card-coral',
                'logo'  => 'marketing_logo',
            ],
            'billing' => [
                'key'   => 'billing',
                'title' => 'Billing',
                'short' => 'Billing',
                'line1' => 'Billing & Statement of Account',
                'line2' => 'SOAs, Recurring Schedules & Billing Reports',
                'btn'   => 'Access Billing',
                'url'   => '../KMC_Billing/index.php',
                'theme' => 'card-white',
                'logo'  => 'billing_system_logo',
            ],
            'collection' => [
                'key'   => 'collection',
                'title' => 'Collection',
                'short' => 'Collection',
                'line1' => 'Collection & Accounts Receivable',
                'line2' => 'Payments, Proofs, Collection Receipts & AR Aging',
                'btn'   => 'Access Collection',
                'url'   => '../KMC_Collection/index.php',
                'theme' => 'card-mint',
                'logo'  => 'billing_system_logo',
            ],
            'payables' => [
                'key'   => 'payables',
                'title' => 'Payables & Disbursement',
                'short' => 'Payables',
                'line1' => 'Accounts Payable & Disbursement',
                'line2' => 'Operating Expenses, Gov Contributions & Reimbursements',
                'btn'   => 'Access Payables',
                'url'   => '../KMC_Payables/index.php',
                'theme' => 'card-white',
                'logo'  => 'billing_system_logo',
            ],
            'inventory' => [
                'key'   => 'inventory',
                'title' => 'Tire Inventory',
                'short' => 'Tire Inv',
                'line1' => 'Inventory Management System',
                'line2' => 'Stock & Asset Tracking',
                'btn'   => 'Access Inventory',
                'url'   => '../../Inventory System/Tire_Inventory/index.php',
                'theme' => 'card-mint',
                'logo'  => 'inventory_system_logo',
            ],
            'demo_inventory' => [
                'key'   => 'demo_inventory',
                'title' => 'Demo Inventory',
                'short' => 'Demo Inv',
                'line1' => 'Generic Demo Company Inventory',
                'line2' => 'Multi-Branch Demo Stock',
                'btn'   => 'Access Demo Inv',
                'url'   => '../../Inventory System/Demo_Inventory/index.php',
                'theme' => 'card-mint',
                'logo'  => 'inventory_system_logo',
            ],
        ];
    }
}

if (!function_exists('kmc_ac_default_store')) {
    function kmc_ac_default_store(): array {
        return [
            'companies' => [
                'kmc_main' => [
                    'key'        => 'kmc_main',
                    'name'       => 'K.M. Castillo Tax and Accounting Services',
                    'code'       => 'KMC-MAIN',
                    'is_active'  => true,
                    'apps'       => [
                        'operations'     => true,
                        'hris'           => true,
                        'payroll'        => true,
                        'crm'            => true,
                        'billing'        => true,
                        'collection'     => true,
                        'payables'       => true,
                        'inventory'      => false,
                        'demo_inventory' => false,
                    ],
                    'updated_at' => date('Y-m-d H:i:s'),
                ],
                'sun_maru' => [
                    'key'        => 'sun_maru',
                    'name'       => 'Sun Maru Enterprise',
                    'code'       => 'SUN-MARU',
                    'is_active'  => true,
                    'apps'       => [
                        'hris'           => false,
                        'payroll'        => false,
                        'crm'            => false,
                        'inventory'      => true,
                        'demo_inventory' => false,
                    ],
                    'updated_at' => date('Y-m-d H:i:s'),
                ],
                'marpe_logistics' => [
                    'key'        => 'marpe_logistics',
                    'name'       => 'Marpe Logistics Corp',
                    'code'       => 'MARPE-LOG',
                    'is_active'  => true,
                    'apps'       => [
                        'hris'           => false,
                        'payroll'        => false,
                        'crm'            => false,
                        'inventory'      => true,
                        'demo_inventory' => false,
                    ],
                    'updated_at' => date('Y-m-d H:i:s'),
                ],
                'cmr8' => [
                    'key'        => 'cmr8',
                    'name'       => 'CMR8',
                    'code'       => 'CMR8',
                    'is_active'  => true,
                    'apps'       => [
                        'hris'           => false,
                        'payroll'        => false,
                        'crm'            => false,
                        'inventory'      => true,
                        'demo_inventory' => false,
                    ],
                    'updated_at' => date('Y-m-d H:i:s'),
                ],
                'demo_company' => [
                    'key'        => 'demo_company',
                    'name'       => 'Demo Company (Client Presentation)',
                    'code'       => 'DEMO-CO',
                    'is_active'  => true,
                    'apps'       => [
                        'hris'           => false,
                        'payroll'        => false,
                        'crm'            => false,
                        'inventory'      => false,
                        'demo_inventory' => true,
                    ],
                    'updated_at' => date('Y-m-d H:i:s'),
                ],
            ],
            'user_access' => [],
        ];
    }
}

if (!function_exists('kmc_ac_load_store')) {
    function kmc_ac_load_store(PDO $pdo): array {
        $defaults = kmc_ac_default_store();
        try {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS kmc_state_store (
                    store_key VARCHAR(64) NOT NULL PRIMARY KEY,
                    payload LONGTEXT NOT NULL,
                    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");
            $st = $pdo->prepare('SELECT payload FROM kmc_state_store WHERE store_key = ? LIMIT 1');
            $st->execute(['kmc_access_control_v1']);
            $raw = $st->fetchColumn();
            if (is_string($raw) && $raw !== '') {
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    $companies = is_array($decoded['companies'] ?? null) && count($decoded['companies']) > 0
                        ? $decoded['companies']
                        : $defaults['companies'];
                    // Ensure newly registered 'billing', 'collection', and 'operations' apps default to enabled for kmc_main on existing DB stores
                    if (isset($companies['kmc_main']['apps']) && is_array($companies['kmc_main']['apps'])) {
                        if (!array_key_exists('billing', $companies['kmc_main']['apps'])) {
                            $companies['kmc_main']['apps']['billing'] = true;
                        }
                        if (!array_key_exists('collection', $companies['kmc_main']['apps'])) {
                            $companies['kmc_main']['apps']['collection'] = true;
                        }
                        if (!array_key_exists('operations', $companies['kmc_main']['apps'])) {
                            $companies['kmc_main']['apps']['operations'] = true;
                        }
                        if (!array_key_exists('payables', $companies['kmc_main']['apps'])) {
                            $companies['kmc_main']['apps']['payables'] = true;
                        }
                    }
                    $userAccess = is_array($decoded['user_access'] ?? null) ? $decoded['user_access'] : [];
                    return [
                        'companies'   => $companies,
                        'user_access' => $userAccess,
                    ];
                }
            }
        } catch (Throwable $e) {
            // Fall back cleanly to defaults
        }
        return $defaults;
    }
}

if (!function_exists('kmc_ac_save_store')) {
    function kmc_ac_save_store(PDO $pdo, array $store): bool {
        try {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS kmc_state_store (
                    store_key VARCHAR(64) NOT NULL PRIMARY KEY,
                    payload LONGTEXT NOT NULL,
                    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");
            $payload = json_encode($store, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $st = $pdo->prepare('INSERT INTO kmc_state_store (store_key, payload) VALUES (?, ?) ON DUPLICATE KEY UPDATE payload = VALUES(payload)');
            $st->execute(['kmc_access_control_v1', $payload]);
            return true;
        } catch (Throwable $e) {
            return false;
        }
    }
}

if (!function_exists('kmc_ac_role_default_apps')) {
    function kmc_ac_role_default_apps(array $u): array {
        $role    = strtolower(trim((string)($u['role'] ?? 'employee')));
        $isAdmin = function_exists('is_admin') ? is_admin($u) : in_array($role, ['admin', 'owner'], true);
        $isHr    = function_exists('is_hr') ? is_hr($u) : in_array($role, ['admin', 'owner', 'hr'], true);
        if (function_exists('is_marketing_team')) {
            $isMkt = is_marketing_team($u);
        } else {
            $email = strtolower(trim((string)($u['email'] ?? '')));
            $name  = strtolower(trim((string)($u['name'] ?? ($u['full_name'] ?? ''))));
            $code  = strtoupper(trim((string)($u['code'] ?? ($u['employee_code'] ?? ''))));
            $dept  = strtolower(trim((string)($u['department'] ?? ($u['team'] ?? ''))));
            $pos   = strtolower(trim((string)($u['position'] ?? ($u['designation'] ?? ''))));
            $isMkt = $isAdmin
                || strpos($dept, 'marketing') !== false || strpos($pos, 'marketing') !== false
                || strpos($dept, 'proposal') !== false  || strpos($pos, 'proposal') !== false
                || strpos($dept, 'crm') !== false       || strpos($pos, 'crm') !== false
                || strpos($name, 'kayla') !== false     || strpos($email, 'kayla') !== false
                || strpos($name, 'angel') !== false     || strpos($email, 'angel') !== false
                || strpos($name, 'beyonce') !== false   || strpos($email, 'beyonce') !== false
                || strpos($name, 'sheila') !== false    || strpos($email, 'sheila') !== false
                || strpos($name, 'monica') !== false    || strpos($email, 'monica') !== false
                || strpos($name, 'kenneth') !== false   || strpos($email, 'kenneth') !== false
                || in_array($code, ['009', 'KMC-001', 'KMC-003', 'KMC-011', 'KMC-012', 'KMC-020'], true);
        }

        if ($isAdmin) {
            return [
                'operations'     => true,
                'hris'           => true,
                'payroll'        => true,
                'crm'            => true,
                'billing'        => true,
                'collection'     => true,
                'payables'       => true,
                'inventory'      => true,
                'demo_inventory' => true,
            ];
        }
        return [
            'operations'     => true,
            'hris'           => true,
            'payroll'        => $isHr,
            'crm'            => $isMkt,
            'billing'        => false,
            'collection'     => false,
            'payables'       => false,
            'inventory'      => false,
            'demo_inventory' => false,
        ];
    }
}

if (!function_exists('kmc_ac_user_company_key')) {
    function kmc_ac_user_company_key(int $userId, array $store): string {
        $entry = $store['user_access'][(string)$userId] ?? null;
        $key = is_array($entry) ? (string)($entry['company_key'] ?? 'kmc_main') : 'kmc_main';
        if (!isset($store['companies'][$key])) {
            $firstKey = array_key_first($store['companies']);
            return is_string($firstKey) ? $firstKey : 'kmc_main';
        }
        return $key;
    }
}

if (!function_exists('kmc_ac_effective_apps')) {
    function kmc_ac_effective_apps(array $u, array $store): array {
        $uid = (int)($u['id'] ?? 0);
        $isAdmin = function_exists('is_admin') ? is_admin($u) : (($u['role'] ?? '') === 'admin');
        $companyKey = kmc_ac_user_company_key($uid, $store);
        $company = $store['companies'][$companyKey] ?? null;
        $companyActive = $company ? !empty($company['is_active']) : true;
        $companyApps = is_array($company['apps'] ?? null) ? $company['apps'] : [];

        $override = $store['user_access'][(string)$uid] ?? null;
        $useCustom = is_array($override) && (($override['mode'] ?? 'role_default') === 'custom') && is_array($override['apps'] ?? null);
        $baseApps = $useCustom ? $override['apps'] : kmc_ac_role_default_apps($u);

        $catalog = kmc_ac_apps_catalog();
        $effective = [];
        // Level 1 Developer Admin (admin under kmc_main) ALWAYS has full access to all apps
        if ($isAdmin && $companyKey === 'kmc_main') {
            foreach (array_keys($catalog) as $appKey) {
                $effective[$appKey] = true;
            }
            return $effective;
        }
        foreach (array_keys($catalog) as $appKey) {
            $userAllowed = !empty($baseApps[$appKey]);
            $companyAllowed = array_key_exists($appKey, $companyApps) ? !empty($companyApps[$appKey]) : true;
            if (!$companyActive && !$isAdmin) {
                $effective[$appKey] = false;
            } else {
                $effective[$appKey] = ($userAllowed && $companyAllowed);
            }
        }
        return $effective;
    }
}
