<?php
declare(strict_types=1);

require_once __DIR__ . '/../shared/db_config.php';

const KMC_QBO_FILE = __DIR__ . '/../shared/qbo_books.json';

function kmc_qbo_default_coa(): array {
    return [
        ['code' => '1010', 'name' => 'Cash in Bank - UnionBank / BPI', 'type' => 'Asset', 'detail' => 'Bank'],
        ['code' => '1100', 'name' => 'Accounts Receivable', 'type' => 'Asset', 'detail' => 'Accounts Receivable'],
        ['code' => '1150', 'name' => 'Merchandise / Tire Inventory', 'type' => 'Asset', 'detail' => 'Other Current Assets'],
        ['code' => '1200', 'name' => 'Input VAT (12% Recoverable)', 'type' => 'Asset', 'detail' => 'Other Current Assets'],
        ['code' => '1210', 'name' => 'Creditable Withholding Tax (BIR 2307)', 'type' => 'Asset', 'detail' => 'Other Current Assets'],
        ['code' => '1500', 'name' => 'Property & Office Equipment', 'type' => 'Asset', 'detail' => 'Fixed Assets'],
        ['code' => '2000', 'name' => 'Accounts Payable', 'type' => 'Liability', 'detail' => 'Accounts Payable'],
        ['code' => '2100', 'name' => 'Output VAT Payable (12%)', 'type' => 'Liability', 'detail' => 'Other Current Liabilities'],
        ['code' => '2110', 'name' => 'Expanded Withholding Tax Payable (0619E/1601EQ)', 'type' => 'Liability', 'detail' => 'Other Current Liabilities'],
        ['code' => '2120', 'name' => 'Withholding Tax on Compensation (1601C)', 'type' => 'Liability', 'detail' => 'Other Current Liabilities'],
        ['code' => '2130', 'name' => 'SSS, PhilHealth & Pag-IBIG Contributions Payable', 'type' => 'Liability', 'detail' => 'Other Current Liabilities'],
        ['code' => '3000', 'name' => 'Capital / Retained Earnings', 'type' => 'Equity', 'detail' => 'Owner\'s Equity'],
        ['code' => '4000', 'name' => 'Sales / Service Revenue (VATable)', 'type' => 'Income', 'detail' => 'Service/Fee Income'],
        ['code' => '5000', 'name' => 'Cost of Goods Sold / Direct Cost', 'type' => 'COGS', 'detail' => 'Supplies & Materials'],
        ['code' => '6000', 'name' => 'Rent Expense (5% EWT)', 'type' => 'Expense', 'detail' => 'Rent or Lease'],
        ['code' => '6100', 'name' => 'Salaries & Wages Expense', 'type' => 'Expense', 'detail' => 'Payroll Expenses'],
        ['code' => '6200', 'name' => 'Professional & Retainer Fees (10% EWT)', 'type' => 'Expense', 'detail' => 'Legal & Professional Fees'],
        ['code' => '6300', 'name' => 'Utilities, Electricity & Internet', 'type' => 'Expense', 'detail' => 'Utilities'],
        ['code' => '6400', 'name' => 'Taxes, Permits & SEC/BIR Licenses', 'type' => 'Expense', 'detail' => 'Taxes Paid'],
    ];
}

function kmc_qbo_seed_transactions(string $clientName): array {
    return [
        [
            'id' => 'JE-2026-001',
            'date' => '2026-11-02',
            'type' => 'Journal Entry',
            'ref' => 'INIT-CAP',
            'payee' => $clientName . ' (Initial Working Capital)',
            'memo' => 'Opening working capital & bank balance setup in QBO',
            'reconciled' => true,
            'lines' => [
                ['account' => '1010', 'debit' => 850000.00, 'credit' => 0.00, 'tax' => 'Out of Scope'],
                ['account' => '3000', 'debit' => 0.00, 'credit' => 850000.00, 'tax' => 'Out of Scope'],
            ]
        ],
        [
            'id' => 'INV-2026-101',
            'date' => '2026-11-05',
            'type' => 'Sales / Invoice',
            'ref' => 'OR-4401',
            'payee' => 'Corporate B2B Customer',
            'memo' => 'Monthly vatable sales revenue collected in bank (12% Output VAT)',
            'reconciled' => true,
            'lines' => [
                ['account' => '1010', 'debit' => 560000.00, 'credit' => 0.00, 'tax' => 'None'],
                ['account' => '4000', 'debit' => 0.00, 'credit' => 500000.00, 'tax' => '12% Output VAT'],
                ['account' => '2100', 'debit' => 0.00, 'credit' => 60000.00, 'tax' => '12% Output VAT'],
            ]
        ],
        [
            'id' => 'EXP-2026-201',
            'date' => '2026-11-08',
            'type' => 'Expense / Bill',
            'ref' => 'CV-8812',
            'payee' => 'Rosas Commercial Properties Inc.',
            'memo' => 'Monthly office/store rent with 12% Input VAT and 5% EWT (BIR 0619E)',
            'reconciled' => true,
            'lines' => [
                ['account' => '6000', 'debit' => 60000.00, 'credit' => 0.00, 'tax' => '12% Input VAT'],
                ['account' => '1200', 'debit' => 7200.00, 'credit' => 0.00, 'tax' => '12% Input VAT'],
                ['account' => '2110', 'debit' => 0.00, 'credit' => 3000.00, 'tax' => '5% EWT (WC100)'],
                ['account' => '1010', 'debit' => 0.00, 'credit' => 64200.00, 'tax' => 'None'],
            ]
        ],
        [
            'id' => 'EXP-2026-202',
            'date' => '2026-11-09',
            'type' => 'Expense / Bill',
            'ref' => 'SOA-243013',
            'payee' => 'K.M. Castillo Tax and Accounting Services',
            'memo' => 'Accounting setup & monthly inventory system subscription (10% EWT)',
            'reconciled' => true,
            'lines' => [
                ['account' => '6200', 'debit' => 16000.00, 'credit' => 0.00, 'tax' => '10% EWT (WC010)'],
                ['account' => '2110', 'debit' => 0.00, 'credit' => 1600.00, 'tax' => '10% EWT (WC010)'],
                ['account' => '1010', 'debit' => 0.00, 'credit' => 14400.00, 'tax' => 'None'],
            ]
        ],
        [
            'id' => 'EXP-2026-203',
            'date' => '2026-11-15',
            'type' => 'Payroll Journal',
            'ref' => 'PAY-1115',
            'payee' => 'Staff Payroll Cutoff',
            'memo' => 'Semi-monthly payroll with 1601C withholding tax & statutory deductions',
            'reconciled' => true,
            'lines' => [
                ['account' => '6100', 'debit' => 145000.00, 'credit' => 0.00, 'tax' => 'Compensation'],
                ['account' => '2120', 'debit' => 0.00, 'credit' => 8400.00, 'tax' => '1601C WHT'],
                ['account' => '2130', 'debit' => 0.00, 'credit' => 11600.00, 'tax' => 'SSS/PHIC/HDMF'],
                ['account' => '1010', 'debit' => 0.00, 'credit' => 125000.00, 'tax' => 'None'],
            ]
        ],
    ];
}

function kmc_qbo_load_store(): array {
    $pdo = kmc_pdo();
    if ($pdo instanceof PDO) {
        try {
            $stmt = $pdo->prepare("SELECT payload FROM kmc_state_store WHERE store_key = 'qbo_books' LIMIT 1");
            $stmt->execute();
            $row = $stmt->fetch();
            if ($row && !empty($row['payload'])) {
                $dbData = json_decode((string)$row['payload'], true);
                if (is_array($dbData) && !empty($dbData['coa'])) {
                    return $dbData;
                }
            }
        } catch (Throwable $e) {
            // Fall through to seed
        }
    }

    if (file_exists(KMC_QBO_FILE)) {
        $data = json_decode((string)@file_get_contents(KMC_QBO_FILE), true);
        if (is_array($data) && !empty($data['coa'])) {
            if ($pdo instanceof PDO) {
                kmc_qbo_save_store($data);
            }
            return $data;
        }
    }

    $initial = [
        'coa' => kmc_qbo_default_coa(),
        'clients' => [
            'Sun Maru Enterprise' => kmc_qbo_seed_transactions('Sun Maru Enterprise'),
            'Marpe Logistics Corp' => kmc_qbo_seed_transactions('Marpe Logistics Corp'),
            'CMR8 Trading Inc.' => kmc_qbo_seed_transactions('CMR8 Trading Inc.'),
            'Golden Horizon Retail Corp.' => kmc_qbo_seed_transactions('Golden Horizon Retail Corp.'),
            'HAZEL DAYAO CONEJOS' => kmc_qbo_seed_transactions('HAZEL DAYAO CONEJOS'),
        ]
    ];
    kmc_qbo_save_store($initial);
    return $initial;
}

function kmc_qbo_save_store(array $store): void {
    $json = json_encode($store, JSON_PRETTY_PRINT);
    @file_put_contents(KMC_QBO_FILE, $json);

    $pdo = kmc_pdo();
    if ($pdo instanceof PDO) {
        try {
            $stmt = $pdo->prepare("
                INSERT INTO kmc_state_store (store_key, payload)
                VALUES ('qbo_books', ?)
                ON DUPLICATE KEY UPDATE payload = VALUES(payload)
            ");
            $stmt->execute([$json]);

            if (!empty($store['clients']) && is_array($store['clients'])) {
                $stTx = $pdo->prepare("
                    INSERT INTO kmc_qbo_transactions (tx_id, client_name, tx_date, tx_type, ref_no, payee, memo, reconciled, lines_json)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
                    ON DUPLICATE KEY UPDATE
                        reconciled = VALUES(reconciled),
                        lines_json = VALUES(lines_json)
                ");
                foreach ($store['clients'] as $cName => $txList) {
                    foreach ($txList as $tx) {
                        $stTx->execute([
                            (string)$tx['id'],
                            (string)$cName,
                            (string)$tx['date'],
                            (string)$tx['type'],
                            (string)($tx['ref'] ?? ''),
                            (string)($tx['payee'] ?? ''),
                            (string)($tx['memo'] ?? ''),
                            !empty($tx['reconciled']) ? 1 : 0,
                            json_encode($tx['lines'] ?? [])
                        ]);
                    }
                }
            }
        } catch (Throwable $e) {
            // Graceful fallback
        }
    }
}

/**
 * Compute Trial Balance, P&L, Balance Sheet, and Tax Summaries for a given client
 */
function kmc_qbo_compute_financials(array $store, string $client): array {
    $coa = [];
    foreach ($store['coa'] as $acc) {
        $coa[$acc['code']] = $acc + ['debit' => 0.0, 'credit' => 0.0, 'balance' => 0.0];
    }

    $txns = $store['clients'][$client] ?? kmc_qbo_seed_transactions($client);
    foreach ($txns as $tx) {
        foreach ($tx['lines'] as $ln) {
            $code = (string)$ln['account'];
            if (!isset($coa[$code])) continue;
            $coa[$code]['debit'] += (float)$ln['debit'];
            $coa[$code]['credit'] += (float)$ln['credit'];
        }
    }

    $totalDebit = 0.0;
    $totalCredit = 0.0;
    $totalIncome = 0.0;
    $totalCogs = 0.0;
    $totalExpense = 0.0;
    $totalAssets = 0.0;
    $totalLiabilities = 0.0;
    $totalEquity = 0.0;

    foreach ($coa as $code => &$acc) {
        $totalDebit += $acc['debit'];
        $totalCredit += $acc['credit'];

        if (in_array($acc['type'], ['Asset', 'COGS', 'Expense'], true)) {
            $acc['balance'] = $acc['debit'] - $acc['credit'];
        } else {
            $acc['balance'] = $acc['credit'] - $acc['debit'];
        }

        if ($acc['type'] === 'Income') $totalIncome += $acc['balance'];
        elseif ($acc['type'] === 'COGS') $totalCogs += $acc['balance'];
        elseif ($acc['type'] === 'Expense') $totalExpense += $acc['balance'];
        elseif ($acc['type'] === 'Asset') $totalAssets += $acc['balance'];
        elseif ($acc['type'] === 'Liability') $totalLiabilities += $acc['balance'];
        elseif ($acc['type'] === 'Equity') $totalEquity += $acc['balance'];
    }
    unset($acc);

    $grossProfit = $totalIncome - $totalCogs;
    $netIncome = $grossProfit - $totalExpense;

    $outputVat = $coa['2100']['balance'] ?? 0.0;
    $inputVat = $coa['1200']['balance'] ?? 0.0;
    $netVatPayable = max(0.0, $outputVat - $inputVat);
    $ewtPayable = $coa['2110']['balance'] ?? 0.0;
    $whtCompPayable = $coa['2120']['balance'] ?? 0.0;
    $cashBalance = $coa['1010']['balance'] ?? 0.0;

    return [
        'coa' => $coa,
        'txns' => $txns,
        'total_debit' => $totalDebit,
        'total_credit' => $totalCredit,
        'total_income' => $totalIncome,
        'total_cogs' => $totalCogs,
        'total_expense' => $totalExpense,
        'gross_profit' => $grossProfit,
        'net_income' => $netIncome,
        'total_assets' => $totalAssets,
        'total_liabilities' => $totalLiabilities,
        'total_equity_with_ni' => $totalEquity + $netIncome,
        'output_vat' => $outputVat,
        'input_vat' => $inputVat,
        'net_vat_payable' => $netVatPayable,
        'ewt_payable' => $ewtPayable,
        'wht_comp_payable' => $whtCompPayable,
        'cash_balance' => $cashBalance,
    ];
}
