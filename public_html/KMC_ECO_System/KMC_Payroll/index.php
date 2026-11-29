<?php
declare(strict_types=1);
require_once __DIR__ . '/payroll_engine.php';

$me = kmc_payroll_require_login();
$store = kmc_payroll_load_store();

// Direct 1-click download of the Hostinger-ready SQL database dump
if (!empty($_GET['export_hostinger_sql'])) {
    $sqlContent = kmc_payroll_generate_hostinger_sql($store);
    @file_put_contents(__DIR__ . '/kmc_payroll_hostinger.sql', $sqlContent);
    header('Content-Type: application/sql; charset=utf-8');
    header('Content-Disposition: attachment; filename="kmc_payroll_hostinger.sql"');
    header('Content-Length: ' . strlen($sqlContent));
    echo $sqlContent;
    exit;
}

$flash = null;
$initialView = trim((string)($_GET['view'] ?? 'view-company-dashboard'));

$defaultPeriod = (string)(array_key_first($store['runs']) ?? date('Y-m') . '-B');
$activePeriod = trim((string)($_GET['period'] ?? ($_POST['active_period'] ?? $defaultPeriod)));
if (!isset($store['runs'][$activePeriod])) {
    $activePeriod = (string)array_key_first($store['runs']);
}

// Handle Ecosystem workflow notifications if shared library is loaded
if (function_exists('kmc_handle_workflow_post') && !empty($_POST['wf_action'])) {
    $flash = kmc_handle_workflow_post('payroll', $me);
}

// Handle KMC Payroll POST Actions
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_POST['payroll_action'])) {
    $pAction = (string)$_POST['payroll_action'];

    // 1. Update Employee Compensation, Tax Status, Allowances, Bank & Statutory IDs (Synced to HRIS `employees`)
    if ($pAction === 'update_compensation') {
        $empCode = trim((string)($_POST['emp_code'] ?? ''));
        $workDays = max(200, (int)($store['company_profile']['work_days_per_year'] ?? 261));
        foreach ($store['employees'] as &$emp) {
            if ($emp['code'] === $empCode) {
                $emp['name']              = trim((string)($_POST['name'] ?? $emp['name']));
                $emp['email']             = trim((string)($_POST['email'] ?? ($emp['email'] ?? '')));
                $emp['team']              = trim((string)($_POST['team'] ?? $emp['team']));
                $emp['designation']       = trim((string)($_POST['designation'] ?? $emp['designation']));
                $emp['status']            = trim((string)($_POST['status'] ?? ($emp['status'] ?? 'Regular')));
                $emp['tax_status']        = trim((string)($_POST['tax_status'] ?? ($emp['tax_status'] ?? 'Regular Taxable')));
                $emp['date_hired']        = trim((string)($_POST['date_hired'] ?? ($emp['date_hired'] ?? date('Y-m-d'))));
                $emp['monthly_basic']     = max(1000.0, (float)($_POST['monthly_basic'] ?? $emp['monthly_basic']));
                $emp['de_minimis']        = max(0.0, (float)($_POST['de_minimis'] ?? $emp['de_minimis']));
                $emp['taxable_allowance'] = max(0.0, (float)($_POST['taxable_allowance'] ?? $emp['taxable_allowance']));
                $emp['bank']              = trim((string)($_POST['bank'] ?? $emp['bank']));
                $emp['account_no']        = trim((string)($_POST['account_no'] ?? $emp['account_no']));
                $emp['tin']               = trim((string)($_POST['tin'] ?? $emp['tin']));
                $emp['sss']               = trim((string)($_POST['sss'] ?? $emp['sss']));
                $emp['philhealth']        = trim((string)($_POST['philhealth'] ?? $emp['philhealth']));
                $emp['pagibig']           = trim((string)($_POST['pagibig'] ?? $emp['pagibig']));
                $emp['daily_rate']        = round(($emp['monthly_basic'] * 12.0) / $workDays, 2);
                $emp['hourly_rate']       = round($emp['daily_rate'] / 8.0, 2);
                $flash = "Updated HRIS & Payroll compensation profile for {$emp['name']} ({$empCode}). Active payroll recomputed!";
                break;
            }
        }
        unset($emp);
        kmc_payroll_recompute_run($store, $activePeriod);
        kmc_payroll_save_store($store);
        $initialView = 'view-compensation-matrix';
    }

    // 2. Manual Trigger: Sync with HRIS Personnel Database
    if ($pAction === 'sync_hris_now') {
        $imported = kmc_payroll_sync_with_hris($store);
        kmc_payroll_recompute_run($store, $activePeriod);
        kmc_payroll_save_store($store);
        if ($imported) {
            $flash = "New personnel detected in HRIS! Automatically added to Payroll Register and created a Payroll Team notification.";
        } else {
            $flash = "Synchronized all personnel records, departments, positions, and government IDs with KMC HRIS.";
        }
        $initialView = (string)($_POST['return_view'] ?? 'view-company-dashboard');
    }

    // 3. Update Employee Salary Increase, Cutoff DTR, Overtime, Leave, Night Diff & Dynamic Pay Items (Period-Scoped — PAY-G3 / PAY-G11)
    if ($pAction === 'update_dtr') {
        $empCode = trim((string)($_POST['emp_code'] ?? ''));
        if (($store['runs'][$activePeriod]['status'] ?? '') === 'Disbursed') {
            $flash = "Cutoff [{$activePeriod}] is already Disbursed and locked as a read-only snapshot. Create a new cutoff run to make adjustments.";
        } elseif ($empCode !== '') {
            if (!empty($_POST['monthly_basic']) && (float)$_POST['monthly_basic'] > 0) {
                $workDays = max(200, (int)($store['company_profile']['work_days_per_year'] ?? 261));
                foreach ($store['employees'] as &$emp) {
                    if ($emp['code'] === $empCode) {
                        $emp['monthly_basic'] = max(1000.0, (float)$_POST['monthly_basic']);
                        $emp['daily_rate']    = round(($emp['monthly_basic'] * 12.0) / $workDays, 2);
                        $emp['hourly_rate']   = round($emp['daily_rate'] / 8.0, 2);
                        break;
                    }
                }
                unset($emp);
            }
            $activeHead = max(1, count(array_filter($store['employees'], fn($e) => !in_array($e['status'] ?? 'Regular', ['Inactive', 'Resigned', 'Terminated'], true))));
            $poolDefaults = [];
            foreach (($store['custom_items'] ?? []) as $ci) {
                if (($ci['calc_mode'] ?? '') === 'profit_pool_share') {
                    $poolDefaults[$ci['code']] = round(((float)($ci['pool_amount'] ?? 0)) / $activeHead, 2);
                }
            }
            $dynIn = $_POST['dynamic_items'] ?? [];
            $cleanDyn = [];
            if (is_array($dynIn)) {
                foreach ($dynIn as $k => $v) {
                    if ($v !== '' && $v !== null) {
                        $numVal = max(0.0, (float)$v);
                        // PAY-G11: Do not freeze pool auto-share as a static override when unchanged
                        if (isset($poolDefaults[$k]) && abs($numVal - $poolDefaults[$k]) < 0.02) {
                            continue;
                        }
                        $cleanDyn[(string)$k] = $numVal;
                    }
                }
            }
            $store['dtr_adjustments']['by_period'][$activePeriod][$empCode] = [
                'days_worked'      => max(0.0, (float)($_POST['days_worked'] ?? 11.0)),
                'paid_leave_days'  => max(0.0, (float)($_POST['paid_leave_days'] ?? 0.0)),
                'ot_hours'         => max(0.0, (float)($_POST['ot_hours'] ?? 0.0)),
                'holiday_hours'    => max(0.0, (float)($_POST['holiday_hours'] ?? 0.0)),
                'night_diff_hours' => max(0.0, (float)($_POST['night_diff_hours'] ?? 0.0)),
                'late_mins'        => max(0, (int)($_POST['late_mins'] ?? 0)),
                'dynamic_items'    => $cleanDyn,
                'remarks'          => trim((string)($_POST['remarks'] ?? '')),
            ];
            kmc_payroll_recompute_run($store, $activePeriod);
            kmc_payroll_save_store($store);
            kmc_payroll_audit($me, 'payroll_update_dtr', $empCode, "Updated DTR/OT for {$empCode} in cutoff {$activePeriod}");
            $flash = "Updated salary, DTR, Overtime, and Dynamic Pay Items for {$empCode} (Period {$activePeriod}). Payroll automatically recomputed!";
        }
        $initialView = (string)($_POST['return_view'] ?? 'view-payroll-register');
    }

    // 4. Add New Dynamic Payroll Item (e.g. Shared Profit, Commission, Custom Allowance, Custom Deduction)
    if ($pAction === 'add_custom_item') {
        $rawName = trim((string)($_POST['item_name'] ?? ''));
        $rawCode = strtoupper(preg_replace('/[^A-Z0-9_]/', '_', trim((string)($_POST['item_code'] ?? ''))));
        if ($rawCode === '' && $rawName !== '') {
            $rawCode = strtoupper(preg_replace('/[^A-Z0-9]+/', '_', $rawName));
        }
        $cat      = (string)($_POST['category'] ?? 'earning_taxable');
        $calcMode = (string)($_POST['calc_mode'] ?? 'fixed');
        $defVal   = max(0.0, (float)($_POST['default_value'] ?? 0.0));
        $poolAmt  = max(0.0, (float)($_POST['pool_amount'] ?? 0.0));

        if ($rawName !== '' && $rawCode !== '') {
            $replaced = false;
            foreach ($store['custom_items'] as &$ci) {
                if ($ci['code'] === $rawCode) {
                    $ci['name']          = $rawName;
                    $ci['category']      = $cat;
                    $ci['calc_mode']     = $calcMode;
                    $ci['default_value'] = $defVal;
                    $ci['pool_amount']   = $poolAmt;
                    $ci['is_active']     = true;
                    $replaced = true;
                    break;
                }
            }
            unset($ci);
            if (!$replaced) {
                $store['custom_items'][] = [
                    'code'          => $rawCode,
                    'name'          => $rawName,
                    'category'      => $cat,
                    'calc_mode'     => $calcMode,
                    'default_value' => $defVal,
                    'pool_amount'   => $poolAmt,
                    'is_active'     => true,
                ];
            }
            kmc_payroll_recompute_run($store, $activePeriod);
            kmc_payroll_save_store($store);
            $flash = "Saved dynamic payroll item [{$rawName}] ({$rawCode}) and recomputed active payroll cutoff!";
        }
        $initialView = 'view-dynamic-items';
    }

    // 5. Update Existing Dynamic Payroll Item Pool / Value / Status
    if ($pAction === 'update_custom_item') {
        $iCode   = trim((string)($_POST['item_code'] ?? ''));
        $defVal  = max(0.0, (float)($_POST['default_value'] ?? 0.0));
        $poolAmt = max(0.0, (float)($_POST['pool_amount'] ?? 0.0));
        $toggle  = isset($_POST['toggle_active']);

        foreach ($store['custom_items'] as &$ci) {
            if ($ci['code'] === $iCode) {
                if ($toggle) {
                    $ci['is_active'] = empty($ci['is_active']);
                } else {
                    $ci['default_value'] = $defVal;
                    $ci['pool_amount']   = $poolAmt;
                }
                $flash = "Updated dynamic payroll item [{$ci['name']}] and recomputed all employee shares!";
                break;
            }
        }
        unset($ci);
        kmc_payroll_recompute_run($store, $activePeriod);
        kmc_payroll_save_store($store);
        $initialView = 'view-dynamic-items';
    }

    // 6. Notifications & Payroll Reminders Actions
    if ($pAction === 'mark_all_notifications_read') {
        foreach ($store['notifications'] as &$n) {
            $n['is_read'] = true;
        }
        unset($n);
        if (function_exists('kmc_get_state') && function_exists('kmc_save_state')) {
            $ecoSt = kmc_get_state();
            foreach ($ecoSt['notifications'] as &$en) {
                if (($en['target_system'] ?? '') === 'payroll') {
                    $en['is_read'] = true;
                }
            }
            unset($en);
            kmc_save_state($ecoSt);
        }
        kmc_payroll_save_store($store);
        $flash = "All Payroll Team notifications and reminders marked as read.";
        $initialView = (string)($_POST['return_view'] ?? 'view-notifications-reminders');
    }

    if ($pAction === 'toggle_notification_read') {
        $nId = trim((string)($_POST['notif_id'] ?? ''));
        foreach ($store['notifications'] as &$n) {
            if ($n['id'] === $nId) {
                $n['is_read'] = empty($n['is_read']);
                break;
            }
        }
        unset($n);
        kmc_payroll_save_store($store);
        $initialView = 'view-notifications-reminders';
    }

    if ($pAction === 'delete_payroll_reminder') {
        $nId = trim((string)($_POST['notif_id'] ?? ''));
        $store['notifications'] = array_values(array_filter($store['notifications'] ?? [], fn($n) => ($n['id'] ?? '') !== $nId));
        kmc_payroll_save_store($store);
        kmc_payroll_audit($me, 'payroll_delete_reminder', $nId, "Deleted custom reminder {$nId}");
        $flash = "Deleted reminder [{$nId}].";
        $initialView = 'view-notifications-reminders';
    }

    if ($pAction === 'add_payroll_reminder') {
        $cat       = trim((string)($_POST['category'] ?? 'Cutoff Reminder'));
        $freq      = trim((string)($_POST['frequency'] ?? 'Monthly'));
        $preDays   = max(0, (int)($_POST['pre_remind_days'] ?? 3));
        $prio      = trim((string)($_POST['priority'] ?? 'High'));
        $title     = trim((string)($_POST['title'] ?? ''));
        $msg       = trim((string)($_POST['message'] ?? ''));
        $steps     = trim((string)($_POST['action_steps'] ?? ''));
        $tView     = trim((string)($_POST['target_view'] ?? 'view-payroll-register'));
        $due       = trim((string)($_POST['due_date'] ?? date('Y-m-d')));
        if ($title !== '') {
            kmc_payroll_add_notification($store, $cat, $prio, $title, $msg ?: $title, $due, $freq, $preDays, $steps, $tView, false);
            kmc_payroll_save_store($store);
            $flash = "Added {$freq} reminder [{$title}] (Pre-Reminder: {$preDays} day(s) early) for the Payroll Team!";
        }
        $initialView = 'view-notifications-reminders';
    }

    // 7. Create New Semi-Monthly Payroll Cutoff Run
    if ($pAction === 'create_cutoff_run') {
        $newCode  = strtoupper(trim((string)($_POST['period_code'] ?? '2026-12-A')));
        $newLabel = trim((string)($_POST['period_label'] ?? 'Dec 01 – Dec 15, 2026 (1st Cutoff)'));
        $newDate  = trim((string)($_POST['pay_date'] ?? '2026-12-15'));

        if ($newCode !== '' && $newLabel !== '') {
            $newRun = kmc_build_payroll_run(
                $newCode,
                $newLabel,
                $newDate,
                'Approved',
                $store['employees'],
                $store['dtr_adjustments'] ?? [],
                $store['loans'] ?? [],
                $store['company_profile'] ?? [],
                $store['custom_items'] ?? []
            );
            $store['runs'] = [$newCode => $newRun] + $store['runs'];
            $activePeriod = $newCode;
            kmc_payroll_add_notification(
                $store,
                'Cutoff Generated',
                'Medium',
                "New Cutoff Run Generated: {$newLabel}",
                "Payroll Cutoff [{$newLabel}] was generated by {$me['name']}. Please verify DTR, Overtime, and Shared Profit before bank release on {$newDate}.",
                $newDate
            );
            kmc_payroll_save_store($store);
            $flash = "Created and computed new Payroll Cutoff Run: {$newLabel} ({$newCode})!";
            $initialView = 'view-payroll-register';
        }
    }

    // 8. Update Generic Company Profile & Statutory Settings
    if ($pAction === 'update_company_settings') {
        $store['company_profile']['name']                  = trim((string)($_POST['company_name'] ?? $store['company_profile']['name']));
        $store['company_profile']['brand_subtitle']        = trim((string)($_POST['brand_subtitle'] ?? ($store['company_profile']['brand_subtitle'] ?? 'HRIS-Linked Enterprise Payroll')));
        $store['company_profile']['pay_frequency']         = trim((string)($_POST['pay_frequency'] ?? ($store['company_profile']['pay_frequency'] ?? 'Semi-Monthly')));
        $store['company_profile']['tin']                   = trim((string)($_POST['tin'] ?? $store['company_profile']['tin']));
        $store['company_profile']['rdo_code']              = trim((string)($_POST['rdo_code'] ?? $store['company_profile']['rdo_code']));
        $store['company_profile']['sss_er_no']             = trim((string)($_POST['sss_er_no'] ?? $store['company_profile']['sss_er_no']));
        $store['company_profile']['phic_er_no']            = trim((string)($_POST['phic_er_no'] ?? $store['company_profile']['phic_er_no']));
        $store['company_profile']['hdmf_er_no']            = trim((string)($_POST['hdmf_er_no'] ?? $store['company_profile']['hdmf_er_no']));
        $store['company_profile']['address']               = trim((string)($_POST['address'] ?? $store['company_profile']['address']));
        $store['company_profile']['FundingBank']           = trim((string)($_POST['funding_bank'] ?? $store['company_profile']['FundingBank']));
        $store['company_profile']['signatory_prepared']    = trim((string)($_POST['signatory_prepared'] ?? ($store['company_profile']['signatory_prepared'] ?? '')));
        $store['company_profile']['signatory_approved']    = trim((string)($_POST['signatory_approved'] ?? ($store['company_profile']['signatory_approved'] ?? '')));
        $store['company_profile']['work_days_per_year']    = max(200, (int)($_POST['work_days_per_year'] ?? 261));
        $store['company_profile']['cutoff_standard_days']  = max(1.0, (float)($_POST['cutoff_standard_days'] ?? 11.0));
        $store['company_profile']['ot_regular_multiplier'] = max(1.0, (float)($_POST['ot_regular_multiplier'] ?? 1.25));
        $store['company_profile']['holiday_multiplier']    = max(1.0, (float)($_POST['holiday_multiplier'] ?? 1.30));
        $store['company_profile']['night_diff_percent']    = max(0.0, (float)($_POST['night_diff_percent'] ?? 10.0));
        $store['company_profile']['phic_rate_percent']     = max(1.0, (float)($_POST['phic_rate_percent'] ?? 5.00));
        $store['company_profile']['hdmf_max_ee']           = max(50.0, (float)($_POST['hdmf_max_ee'] ?? 200.00));

        kmc_payroll_sync_with_hris($store);
        kmc_payroll_recompute_run($store, $activePeriod);
        kmc_payroll_save_store($store);
        $flash = "Updated Generic Company Profile, Signatories & Statutory Multipliers. Active payroll run recomputed!";
        $initialView = 'view-company-settings';
    }

    // 9. Add / Toggle Employee Loan or Cash Advance
    if ($pAction === 'add_loan') {
        $empCode = trim((string)($_POST['emp_code'] ?? 'KMC-008'));
        $lType   = trim((string)($_POST['loan_type'] ?? 'SSS Salary Loan'));
        $princ   = max(100.0, (float)($_POST['principal'] ?? 10000));
        $amort   = max(50.0, (float)($_POST['cutoff_amortization'] ?? 500));

        $empName = $empCode;
        foreach ($store['employees'] as $e) {
            if ($e['code'] === $empCode) {
                $empName = $e['name'];
                break;
            }
        }
        $newLoanId = 'LN-' . date('Y') . '-' . str_pad((string)(count($store['loans']) + 1), 2, '0', STR_PAD_LEFT);
        array_unshift($store['loans'], [
            'id'                  => $newLoanId,
            'emp_code'            => $empCode,
            'emp_name'            => $empName,
            'type'                => $lType,
            'principal'           => $princ,
            'balance'             => $princ,
            'cutoff_amortization' => $amort,
            'start_date'          => date('Y-m-d'),
            'status'              => 'Active',
        ]);
        kmc_payroll_recompute_run($store, $activePeriod);
        kmc_payroll_save_store($store);
        $flash = "Recorded {$lType} ({$newLoanId}) for {$empName} with ₱" . number_format($amort, 2) . " cutoff deduction.";
        $initialView = 'view-loans-deductions';
    }

    if ($pAction === 'toggle_loan') {
        $loanId = trim((string)($_POST['loan_id'] ?? ''));
        foreach ($store['loans'] as &$ln) {
            if ($ln['id'] === $loanId) {
                $ln['status'] = ($ln['status'] === 'Active') ? 'Paid / Closed' : 'Active';
                $flash = "Loan {$loanId} ({$ln['emp_name']}) marked as [{$ln['status']}].";
                break;
            }
        }
        unset($ln);
        kmc_payroll_recompute_run($store, $activePeriod);
        kmc_payroll_save_store($store);
        $initialView = 'view-loans-deductions';
    }

    // 9b. Sync Missing DTR & Approved LWOP Deductions into Basic Pay (keeps Draft, respects per-employee waivers)
    if ($pAction === 'sync_missing_dtr_deductions') {
        $waiveCodes = (array)($_POST['waive_dtr'] ?? []);
        $res = kmc_payroll_apply_dtr_deductions($store, $activePeriod, $waiveCodes, false);
        kmc_payroll_save_store($store);
        $flash = "Synced HRIS Missing DTR & LWOP to Basic Pay for [{$store['runs'][$activePeriod]['label']}]: {$res['deducted']} employee(s) deducted, {$res['waived']} proceeded without DTR.";
        $initialView = 'view-payroll-register';
    }

    // 10b. Reopen a Disbursed Payroll Cutoff back to Draft (allows corrections & re-approval)
    if ($pAction === 'reopen_payroll_run') {
        if (isset($store['runs'][$activePeriod])) {
            $store['runs'][$activePeriod]['status'] = 'Draft';
            foreach ($store['runs'][$activePeriod]['lines'] as &$line) {
                $line['line_status'] = 'Computed';
            }
            unset($line);
            kmc_payroll_save_store($store);
            if (function_exists('kmc_payroll_audit_log')) {
                kmc_payroll_audit_log($me, 'reopen_payroll_run', $activePeriod, "Reopened cutoff {$activePeriod} back to Draft");
            }
            $flash = "Cutoff [{$store['runs'][$activePeriod]['label']}] has been reopened to Draft. You can now adjust DTR/items and re-approve.";
        }
        $initialView = 'view-payroll-register';
    }

    // 10. Approve & Disburse Payroll Cutoff Run (PAY-G3 Cutoff Lock + Missing DTR Check + PAY-G4 Auto-Decrement Loan Balances + PAY-G9 Audit)
    if ($pAction === 'disburse_payroll_run') {
        if (($store['runs'][$activePeriod]['status'] ?? '') === 'Disbursed') {
            $flash = "Cutoff [{$store['runs'][$activePeriod]['label']}] was already Disbursed. Duplicate disbursement blocked.";
            $initialView = 'view-bank-disbursement';
        } else {
            if (!empty($_POST['dtr_review_confirmed'])) {
                $waiveCodes = (array)($_POST['waive_dtr'] ?? []);
                $dtrRes = kmc_payroll_apply_dtr_deductions($store, $activePeriod, $waiveCodes, true);
            }
            $store['runs'][$activePeriod]['status'] = 'Disbursed';
            foreach ($store['runs'][$activePeriod]['lines'] as &$line) {
                $line['line_status'] = 'Paid / Released';
            }
            unset($line);

            // PAY-G4: Auto-decrement active loan balances and auto-close loans reaching ₱0.00
            $closedLoans = 0;
            foreach ($store['loans'] as &$ln) {
                if (($ln['status'] ?? 'Active') === 'Active' && isset($store['runs'][$activePeriod]['lines'][$ln['emp_code']])) {
                    $bal   = max(0.0, (float)($ln['balance'] ?? 0.0));
                    $amort = max(0.0, (float)($ln['cutoff_amortization'] ?? 0.0));
                    $paid  = min($bal, $amort);
                    $ln['balance'] = round(max(0.0, $bal - $paid), 2);
                    if ($ln['balance'] <= 0.001) {
                        $ln['balance'] = 0.0;
                        $ln['status']  = 'Paid / Closed';
                        $closedLoans++;
                    }
                }
            }
            unset($ln);

            $runTotals = kmc_payroll_compute_totals($store['runs'][$activePeriod]);
            $batchId = 'DISB-' . date('Ymd-His');

            array_unshift($store['disbursement_logs'], [
                'batch_id'    => $batchId,
                'period'      => $store['runs'][$activePeriod]['label'],
                'bank'        => 'BDO Corporate Payroll / BPI / UnionBank',
                'headcount'   => $runTotals['headcount'],
                'total_net'   => $runTotals['net_pay'],
                'prepared_by' => $me['name'] . ' (Payroll Team)',
                'approved_by' => $store['company_profile']['signatory_approved'] ?? 'Executive Management',
                'status'      => 'Disbursed & Credited to Employee Accounts',
                'timestamp'   => date('Y-m-d H:i:s'),
            ]);
            kmc_payroll_add_notification(
                $store,
                'Disbursement Completed',
                'Medium',
                "Payroll Disbursed: {$store['runs'][$activePeriod]['label']}",
                "Batch {$batchId} for ₱" . number_format($runTotals['net_pay'], 2) . " ({$runTotals['headcount']} personnel) has been marked Disbursed by {$me['name']}. Active loan balances decremented ({$closedLoans} closed).",
                date('Y-m-10', strtotime('+1 month'))
            );
            kmc_payroll_save_store($store);
            kmc_payroll_audit($me, 'payroll_disbursed', $activePeriod, "Batch {$batchId}, Net Pay ₱" . number_format($runTotals['net_pay'], 2) . ", Loans closed={$closedLoans}");

            $flash = "Payroll Cutoff [{$store['runs'][$activePeriod]['label']}] approved, locked as Disbursed, and loan balances decremented (Total Net Pay: ₱" . number_format($runTotals['net_pay'], 2) . ")!";
            $initialView = 'view-bank-disbursement';
        }
    }
}

$activeRun   = $store['runs'][$activePeriod];
$totals      = kmc_payroll_compute_totals($activeRun);
$teamSummary = kmc_payroll_team_summary($activeRun);
$company     = $store['company_profile'];
$customItems = $store['custom_items'] ?? [];
$logoPath    = kmc_payroll_logo_src();

// Combine internal Payroll notifications + Ecosystem cross-system notifications for 'payroll'
$ecoCrossNotifs = function_exists('kmc_get_unread_notifications') ? kmc_get_unread_notifications('payroll') : [];
$allNotifs = $store['notifications'] ?? [];
$unreadNotifs = array_values(array_filter($allNotifs, fn($n) => empty($n['is_read'])));
$totalUnreadCount = count($unreadNotifs) + count($ecoCrossNotifs);

// Automated Data Completeness Check for Payroll Team (alerts if any HRIS-synced employee is missing TIN/SSS/Bank)
$incompleteStaff = [];
foreach ($store['employees'] as $eCheck) {
    if (empty($eCheck['tin']) || empty($eCheck['sss']) || empty($eCheck['account_no'])) {
        $incompleteStaff[] = $eCheck['name'] . ' (' . $eCheck['code'] . ')';
    }
}

// Selected employee for interactive in-page Payslip preview
$previewEmpCode = trim((string)($_GET['slip_emp'] ?? ($me['code'] ?? 'KMC-001')));
if (!isset($activeRun['lines'][$previewEmpCode])) {
    $previewEmpCode = (string)array_key_first($activeRun['lines']);
}
$previewLine = $activeRun['lines'][$previewEmpCode];
$empMap = [];
foreach ($store['employees'] as $e) {
    $empMap[$e['code']] = $e;
}
$previewEmpInfo = $empMap[$previewEmpCode] ?? [];

$firstName = explode(' ', trim($me['name'] ?? 'Kenneth'))[0] ?: 'Admin';
$initials  = function_exists('kmc_initials') ? kmc_initials($me['name']) : strtoupper(substr($firstName, 0, 2));
$annual13thTotal = array_sum(array_column($store['employees'], 'monthly_basic'));

// Active Dynamic Items Map
$activeCustomItems = array_values(array_filter($customItems, fn($ci) => !empty($ci['is_active'])));
$sharedProfitTotal = (float)($totals['dynamic_by_code']['SHARED_PROFIT'] ?? 0.0);

// Live HRIS Missing DTR & LWOP Audit for Active Cutoff
$cutoffDtrAudit = kmc_payroll_audit_cutoff_dtr($store, $activePeriod);
$missingDtrList = $cutoffDtrAudit['missing_list'] ?? [];

// Fetch logged-in user's HRIS profile photo for unified sidebar user card
$hrisPhotoUrl = '';
$payPdo = kmc_payroll_ensure_tables();
if ($payPdo instanceof PDO) {
    try {
        $pEmail = strtolower(trim((string)($me['email'] ?? ($_SESSION['user']['email'] ?? ''))));
        $pCode  = strtolower(trim((string)($me['code'] ?? ($_SESSION['user']['code'] ?? ''))));
        $stPh = $payPdo->prepare('SELECT id, profile_picture FROM employees WHERE LOWER(email) = ? OR LOWER(employee_code) = ? LIMIT 1');
        $stPh->execute([$pEmail, $pCode]);
        $phRow = $stPh->fetch();
        if ($phRow && !empty($phRow['profile_picture'])) {
            $hrisPhotoUrl = '../Human Resources Information System/profile-photo.php?id=' . (int)$phRow['id'] . '&v=' . urlencode((string)$phRow['profile_picture']);
        }
    } catch (Throwable $e) {}
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <title><?=htmlspecialchars($company['name'])?> &mdash; Enterprise Payroll System</title>
  <link rel="stylesheet" href="assets/style.css?v=<?=filemtime(__DIR__.'/assets/style.css')?>">
</head>
<body>
<div class="app-layout">

  <!-- ======================================================== -->
  <!-- UNIFIED KMC ECOSYSTEM & HRIS SIDEBAR                     -->
  <!-- ======================================================== -->
  <aside class="sidebar" id="appSidebar">
    <div class="sidebar-header">
      <a class="logo-wrap" href="#" data-view="view-company-dashboard" title="<?=htmlspecialchars($company['name'])?>">
        <img src="<?=htmlspecialchars($logoPath)?>" alt="Company Logo">
        <div class="logo-text">
          <b>KMC ECOSYSTEM</b>
          <small>KMC PAYROLL<br><span style="color:#94a3b8;font-size:10px;font-weight:500;letter-spacing:normal;text-transform:none;"><?=htmlspecialchars($company['brand_subtitle'] ?? 'HRIS-Linked System')?></span></small>
        </div>
      </a>
      <button class="mobile-close-btn" id="sidebarCloseBtn" aria-label="Close menu">&times;</button>
    </div>

    <nav class="nav-links">
      <!-- Dashboard Summary -->
      <a class="nav-link-item active" href="#" data-view="view-company-dashboard">
        <svg viewBox="0 0 24 24"><path d="M10 20v-6h4v6h5v-8h3L12 3 2 12h3v8z"/></svg>
        <span>Dashboard Summary</span>
      </a>

      <!-- Notifications & Payroll Reminders -->
      <a class="nav-link-item" href="#" data-view="view-notifications-reminders" style="justify-content:space-between;">
        <span style="display:flex;align-items:center;gap:11px;">
          <svg viewBox="0 0 24 24"><path d="M12 22c1.1 0 2-.9 2-2h-4c0 1.1.89 2 2 2zm6-6v-5c0-3.07-1.64-5.64-4.5-6.32V4c0-.83-.67-1.5-1.5-1.5s-1.5.67-1.5 1.5v.68C7.63 5.36 6 7.92 6 11v5l-2 2v1h16v-1l-2-2z"/></svg>
          <span>Notifications &amp; Reminders</span>
        </span>
        <?php if ($totalUnreadCount > 0): ?>
          <span style="background:#EF4444;color:#fff;font-size:10.5px;font-weight:800;padding:1px 7px;border-radius:999px;"><?=$totalUnreadCount?></span>
        <?php endif; ?>
      </a>

      <!-- Payroll Register -->
      <a class="nav-link-item" href="#" data-view="view-payroll-register">
        <svg viewBox="0 0 24 24"><path d="M19 3H5c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h14c1.1 0 2-.9 2-2V5c0-1.1-.9-2-2-2zm-5 14H7v-2h7v2zm3-4H7v-2h10v2zm0-4H7V7h10v2z"/></svg>
        <span>Payroll Register</span>
      </a>

      <!-- Dynamic Pay Items (Shared Profit, Incentives, Custom Items) -->
      <a class="nav-link-item" href="#" data-view="view-dynamic-items">
        <svg viewBox="0 0 24 24"><path d="M19 13h-6v6h-2v-6H5v-2h6V5h2v6h6v2z"/></svg>
        <span>Dynamic Pay &amp; Shared Profit</span>
      </a>

      <!-- Attendance & Overtime -->
      <a class="nav-link-item" href="#" data-view="view-dtr-overtime">
        <svg viewBox="0 0 24 24"><path d="M11.99 2C6.47 2 2 6.48 2 12s4.47 10 9.99 10C17.52 22 22 17.52 22 12S17.52 2 11.99 2zM12 20c-4.42 0-8-3.58-8-8s3.58-8 8-8 8 3.58 8 8-3.58 8-8 8zm.5-13H11v6l5.25 3.15.75-1.23-4.5-2.67z"/></svg>
        <span>Attendance &amp; Overtime</span>
      </a>

      <!-- HRIS-Linked Compensation -->
      <a class="nav-link-item" href="#" data-view="view-compensation-matrix">
        <svg viewBox="0 0 24 24"><path d="M12 12c2.21 0 4-1.79 4-4s-1.79-4-4-4-4 1.79-4 4 1.79 4 4 4zm0 2c-2.67 0-8 1.34-8 4v2h16v-2c0-2.66-5.33-4-8-4z"/></svg>
        <span>HRIS-Linked Compensation</span>
      </a>

      <!-- Loans & Cash Advances -->
      <a class="nav-link-item" href="#" data-view="view-loans-deductions">
        <svg viewBox="0 0 24 24"><path d="M11.8 10.9c-2.27-.59-3-1.2-3-2.15 0-1.09 1.01-1.85 2.7-1.85 1.78 0 2.44.85 2.5 2.1h2.21c-.07-1.72-1.12-3.3-3.21-3.81V3h-3v2.16c-1.94.42-3.5 1.68-3.5 3.61 0 2.31 1.91 3.46 4.7 4.13 2.5.6 3 1.48 3 2.41 0 .69-.49 1.79-2.7 1.79-2.06 0-2.87-.92-2.98-2.1h-2.2c.12 2.19 1.76 3.42 3.68 3.83V21h3v-2.15c1.95-.37 3.5-1.5 3.5-3.55 0-2.84-2.43-3.81-4.7-4.4z"/></svg>
        <span>Loans &amp; Cash Advances</span>
      </a>

      <!-- Digital Payslips -->
      <a class="nav-link-item" href="#" data-view="view-digital-payslips">
        <svg viewBox="0 0 24 24"><path d="M14 2H6c-1.1 0-1.99.9-1.99 2L4 20c0 1.1.89 2 1.99 2H18c1.1 0 2-.9 2-2V8l-6-6zm2 16H8v-2h8v2zm0-4H8v-2h8v2zm-3-5V3.5L18.5 9H13z"/></svg>
        <span>Digital Payslips</span>
      </a>

      <!-- 13th Month & Bonuses -->
      <a class="nav-link-item" href="#" data-view="view-thirteenth-month">
        <svg viewBox="0 0 24 24"><path d="M20 6h-2.18c.11-.31.18-.65.18-1 0-1.66-1.34-3-3-3-1.05 0-1.96.54-2.5 1.35l-.5.67-.5-.68C10.96 2.54 10.05 2 9 2 7.34 2 6 3.34 6 5c0 .35.07.69.18 1H4c-1.11 0-1.99.89-1.99 2L2 19c0 1.11.89 2 2 2h16c1.11 0 2-.89 2-2V8c0-1.11-.89-2-2-2z"/></svg>
        <span>13th Month &amp; Bonuses</span>
      </a>

      <!-- Bank Disbursement -->
      <a class="nav-link-item" href="#" data-view="view-bank-disbursement">
        <svg viewBox="0 0 24 24"><path d="M4 10v7h3v-7H4zm6 0v7h3v-7h-3zM2 22h19v-3H2v3zm14-12v7h3v-7h-3zm-4.5-9L2 6v2h19V6l-9.5-5z"/></svg>
        <span>Bank Disbursement</span>
      </a>

      <div class="nav-section-label">COMPLIANCE &amp; GENERIC SETUP</div>

      <!-- Statutory Contributions -->
      <a class="nav-link-item" href="#" data-view="view-statutory-remittance">
        <svg viewBox="0 0 24 24"><path d="M12 1L3 5v6c0 5.55 3.84 10.74 9 12 5.16-1.26 9-6.45 9-12V5l-9-4zm0 10.99h7c-.53 4.12-3.28 7.79-7 8.94V12H5V6.3l7-3.11v8.8z"/></svg>
        <span>SSS, PhilHealth &amp; Pag-IBIG</span>
      </a>

      <!-- BIR Tax Compliance -->
      <a class="nav-link-item" href="#" data-view="view-bir-payroll-tax">
        <svg viewBox="0 0 24 24"><path d="M19 3H5c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h14c1.1 0 2-.9 2-2V5c0-1.1-.9-2-2-2zm-7 3c1.66 0 3 1.34 3 3s-1.34 3-3 3-3-1.34-3-3 1.34-3 3-3zm6 12H6v-1c0-2 4-3.1 6-3.1s6 1.1 6 3.1v1z"/></svg>
        <span>BIR Tax (1601-C &amp; 2316)</span>
      </a>

      <!-- Generic Company & Rate Settings -->
      <a class="nav-link-item" href="#" data-view="view-company-settings">
        <svg viewBox="0 0 24 24"><path d="M19.14 12.94c.04-.3.06-.61.06-.94 0-.32-.02-.64-.07-.94l2.03-1.58c.18-.14.23-.41.12-.61l-1.92-3.32c-.12-.22-.37-.29-.59-.22l-2.39.96c-.5-.38-1.03-.7-1.62-.94l-.36-2.54c-.04-.24-.24-.41-.48-.41h-3.84c-.24 0-.43.17-.47.41l-.36 2.54c-.59.24-1.13.57-1.62.94l-2.39-.96c-.22-.08-.47 0-.59.22L2.74 8.87c-.12.21-.08.47.12.61l2.03 1.58c-.05.3-.09.63-.09.94s.02.64.07.94l-2.03 1.58c-.18.14-.23.41-.12.61l1.92 3.32c.12.22.37.29.59.22l2.39-.96c.5.38 1.03.7 1.62.94l.36 2.54c.05.24.24.41.48.41h3.84c.24 0 .44-.17.47-.41l.36-2.54c.59-.24 1.13-.56 1.62-.94l2.39.96c.22.08.47 0 .59-.22l1.92-3.32c.12-.22.07-.47-.12-.61l-2.01-1.58z"/></svg>
        <span>Multi-Company &amp; Settings</span>
      </a>

      <div class="nav-section-label">CONNECTED SYSTEMS</div>

      <a class="nav-link-item" href="../Human%20Resources%20Information%20System/portal_select.php" style="color:#10b981;font-weight:700;">
        <svg viewBox="0 0 24 24" style="fill:#10b981;"><path d="M6.99 11L3 15l3.99 4v-3H14v-2H6.99v-3zM21 9l-3.99-4v3H10v2h7.01v3L21 9z"/></svg>
        <span>Switch Portal</span>
      </a>

      <a class="nav-link-item" href="../Human%20Resources%20Information%20System/index.php" style="color:#38bdf8;font-weight:700;">
        <svg viewBox="0 0 24 24" style="fill:#38bdf8;"><path d="M16 11c1.66 0 2.99-1.34 2.99-3S17.66 5 16 5c-1.66 0-3 1.34-3 3s1.34 3 3 3zm-8 0c1.66 0 2.99-1.34 2.99-3S9.66 5 8 5C6.34 5 5 6.34 5 8s1.34 3 3 3zm0 2c-2.33 0-7 1.17-7 3.5V19h14v-2.5c0-2.33-4.67-3.5-7-3.5zm8 0c-.29 0-.62.02-.97.05 1.16.84 1.97 1.97 1.97 3.45V19h6v-2.5c0-2.33-4.67-3.5-7-3.5z"/></svg>
        <span>HRIS System</span>
      </a>

      <a class="nav-link-item" href="../CRM_and_Proposal_Pipeline/index.php" style="color:#10b981;font-weight:700;">
        <svg viewBox="0 0 24 24" style="fill:#10b981;"><path d="M18 11v2h4v-2h-4zm-2 6.61c.96.71 2.21 1.65 3.2 2.39.4-.53.8-1.07 1.2-1.6-.99-.74-2.24-1.68-3.2-2.4-.4.54-.8 1.08-1.2 1.61zM20.4 5.6c-.4-.53-.8-1.07-1.2-1.6-.99.74-2.24 1.68-3.2 2.4.4.53.8 1.07 1.2 1.6.96-.72 2.21-1.65 3.2-2.4zM4 9c-1.1 0-2 .9-2 2v2c0 1.1.9 2 2 2h1v4h2v-4h1l5 3V6L8 9H4zm11.5 3c0-1.33-.58-2.53-1.5-3.35v6.69c.92-.81 1.5-2.01 1.5-3.34z"/></svg>
        <span>Marketing System</span>
      </a>

      <a class="nav-link-item" href="../Billing_SOA_and_Collection/index.php" style="color:#38bdf8;font-weight:700;">
        <svg viewBox="0 0 24 24" style="fill:#38bdf8;" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8l-6-6zm1 17H7v-2h8v2zm2-4H7v-2h10v2zm-4-6V3.5L18.5 9H13z"/></svg>
        <span>Billing System</span>
      </a>

    </nav>

    <div class="side-bottom">
      <div class="user-mini">
        <div class="avatar" style="overflow:hidden;">
          <?php if ($hrisPhotoUrl !== ''): ?>
            <img src="<?=htmlspecialchars($hrisPhotoUrl)?>" alt="" style="width:100%;height:100%;border-radius:50%;object-fit:cover;">
          <?php else: ?>
            <?=htmlspecialchars($initials)?>
          <?php endif; ?>
        </div>
        <div style="overflow: hidden; flex: 1;">
          <b style="display: block; text-overflow: ellipsis; overflow: hidden; white-space: nowrap;"><?=htmlspecialchars($me['name'])?></b>
          <small><?=htmlspecialchars($me['designation'])?> &bull; <?=htmlspecialchars($me['code'])?></small>
          <div style="margin-top: 3px;">
            <span style="font-size: 9px; background: rgba(16, 185, 129, 0.18); color: #10B981; border: 1px solid rgba(16, 185, 129, 0.35); padding: 1px 6px; font-weight: 800; border-radius: 999px;">HRIS Auto-Sync</span>
          </div>
        </div>
      </div>

      <a href="logout.php" class="logout" title="Sign out">
        <svg style="width: 16px; height: 16px; fill: currentColor;" viewBox="0 0 24 24"><path d="M10.09 15.59L11.5 17l5-5-5-5-1.41 1.41L12.67 11H3v2h9.67l-2.58 2.59zM19 3H5c-1.11 0-2 .9-2 2v4h2V5h14v14H5v-4H3v4c0 1.1.89 2 2 2h14c1.1 0 2-.9 2-2V5c0-1.1-.9-2-2-2z"/></svg>
        <span>Sign Out</span>
      </a>
    </div>
  </aside>

  <!-- ======================================================== -->
  <!-- MAIN WRAPPER & TOPBAR                                    -->
  <!-- ======================================================== -->
  <div class="main-wrapper">
    <header class="topbar">
      <div class="topbar-left">
        <button class="mobile-toggle-btn" id="hamburgerBtn" aria-label="Toggle navigation menu">
          <svg viewBox="0 0 24 24"><path d="M3 18h18v-2H3v2zm0-5h18v-2H3v2zm0-7v2h18V6H3z"/></svg>
        </button>
        <div class="topbar-search">
          <svg width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
            <circle cx="11" cy="11" r="8"></circle>
            <path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-4.35-4.35"></path>
          </svg>
          <input type="text" id="globalSearch" placeholder="Search employee, team, TIN, bank...">
        </div>
        <form method="get" style="display:flex; align-items:center; gap:6px;">
          <select name="period" onchange="this.form.submit()" style="padding:7px 12px; border:1px solid #CBD5E1; border-radius:8px; font-size:12.5px; font-weight:700; color:#0F172A; background:#F8FAFC;">
            <?php foreach ($store['runs'] as $pCode => $rInfo): ?>
              <option value="<?=htmlspecialchars($pCode)?>" <?=$pCode === $activePeriod ? 'selected' : ''?>>
                Cutoff: <?=htmlspecialchars($rInfo['label'])?> (<?=htmlspecialchars($rInfo['status'])?>)
              </option>
            <?php endforeach; ?>
          </select>
        </form>
      </div>

      <div class="topbar-right">
        <!-- Unified HRIS-Style Notification Bell + Dropdown Panel -->
        <?php $payLiveUnread = array_values(array_filter($allNotifs, fn($n) => empty($n['is_default']) && empty($n['is_read']))); ?>
        <div style="position:relative;">
          <button type="button" class="btn-secondary" id="payNotifBellBtn" title="Notifications" style="position:relative;width:40px;height:40px;padding:0;border-radius:50%;display:inline-flex;align-items:center;justify-content:center;">
            <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
              <path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"></path>
              <path d="M13.73 21a2 2 0 0 1-3.46 0"></path>
            </svg>
            <?php $payBellBadge = count($payLiveUnread) + ((!empty($missingDtrList) && ($activeRun['status'] ?? '') !== 'Disbursed') ? 1 : 0); ?>
            <?php if ($payBellBadge > 0): ?>
              <span style="position:absolute;top:-2px;right:-2px;min-width:18px;height:18px;padding:0 4px;border-radius:999px;background:#dc2626;color:#fff;font-size:10px;font-weight:800;display:inline-flex;align-items:center;justify-content:center;line-height:1;"><?=$payBellBadge?></span>
            <?php endif; ?>
          </button>

          <div id="payNotifDropdownPanel" style="display:none;position:absolute;right:0;top:46px;width:370px;max-width:92vw;background:#fff;border:1px solid #cbd5e1;border-radius:12px;box-shadow:0 16px 40px rgba(15,23,42,0.18);z-index:1200;overflow:hidden;text-align:left;">
            <div style="padding:11px 14px;background:#0f172a;color:#fff;display:flex;align-items:center;justify-content:space-between;gap:8px;">
              <b style="font-size:13px;">Notifications (<?=count($payLiveUnread)?> unread)</b>
              <button type="button" data-jump="view-notifications-reminders" onclick="document.getElementById('payNotifDropdownPanel').style.display='none';" style="background:none;border:none;color:#93c5fd;font-size:11.5px;font-weight:700;cursor:pointer;">Open Inbox &rarr;</button>
            </div>
            <div style="padding:8px 12px;background:#f8fafc;border-bottom:1px solid #e2e8f0;display:flex;gap:6px;justify-content:space-between;align-items:center;">
              <span style="font-size:11.5px;color:#64748b;font-weight:600;">Payroll &amp; HRIS Sync Alerts</span>
              <form method="post" style="margin:0;">
                <input type="hidden" name="payroll_action" value="mark_all_notifications_read">
                <button type="submit" class="btn-primary" style="padding:4px 10px;font-size:11.5px;">Mark All Read</button>
              </form>
            </div>
            <div style="max-height:340px;overflow-y:auto;">
              <?php if (!empty($missingDtrList) && ($activeRun['status'] ?? '') !== 'Disbursed'): ?>
                <div style="padding:10px 14px;background:#fef2f2;border-bottom:1px solid #fecaca;">
                  <div style="font-size:12px;font-weight:800;color:#b91c1c;">&#9888; Missing DTR (<?=count($missingDtrList)?> employee<?=count($missingDtrList)===1?'':'s'?>)</div>
                  <div style="font-size:11.5px;color:#7f1d1d;margin-top:2px;">Employees have missing DTR or LWOP in <?=htmlspecialchars($activeRun['label'])?>.</div>
                  <a href="#" data-jump="view-payroll-register" onclick="document.getElementById('payNotifDropdownPanel').style.display='none';" style="display:inline-block;margin-top:5px;font-size:11.5px;font-weight:700;color:#1d4ed8;">Review in Payroll Register &rarr;</a>
                </div>
              <?php endif; ?>
              <?php if (empty($payLiveUnread)): ?>
                <div style="padding:20px;text-align:center;font-size:12.5px;color:#64748b;">No unread payroll notifications.</div>
              <?php else: foreach (array_slice($payLiveUnread, 0, 12) as $pnf): ?>
                <div style="padding:10px 14px;border-bottom:1px solid #f1f5f9;background:#eff6ff;">
                  <div style="font-size:12px;font-weight:800;color:#0f172a;"><?=htmlspecialchars($pnf['title'])?></div>
                  <?php if (!empty($pnf['message'])): ?>
                    <div style="font-size:11.5px;color:#475569;margin-top:2px;line-height:1.4;"><?=htmlspecialchars($pnf['message'])?></div>
                  <?php endif; ?>
                  <div style="display:flex;justify-content:space-between;align-items:center;margin-top:5px;">
                    <span style="font-size:10.5px;color:#94a3b8;"><?=htmlspecialchars($pnf['due_date'] ?? '')?> &middot; <b style="color:#1d4ed8;">Unread</b></span>
                    <form method="post" style="margin:0;">
                      <input type="hidden" name="payroll_action" value="toggle_notification_read">
                      <input type="hidden" name="notif_id" value="<?=htmlspecialchars($pnf['id'])?>">
                      <button type="submit" class="btn-secondary" style="padding:2px 8px;font-size:10.5px;">✓ Read</button>
                    </form>
                  </div>
                </div>
              <?php endforeach; endif; ?>
            </div>
          </div>
        </div>
        <script>
        (function(){
          const b = document.getElementById('payNotifBellBtn');
          const p = document.getElementById('payNotifDropdownPanel');
          if (!b || !p) return;
          b.addEventListener('click', (e) => { e.stopPropagation(); p.style.display = p.style.display === 'block' ? 'none' : 'block'; });
          document.addEventListener('click', (e) => { if (!p.contains(e.target) && e.target !== b) p.style.display = 'none'; });
        })();
        </script>

        <button type="button" class="btn-primary" onclick="document.getElementById('newCutoffModal').showModal()">+ New Cutoff Run</button>
      </div>
    </header>

    <main class="main-content">

      <?php if ($flash): ?>
        <div class="card" style="padding:14px 18px; margin-bottom:18px; background:#f0fdf4; border:1px solid #bbf7d0; color:#15803d; font-weight:600; font-size:13.5px;">
          ✅ <?=htmlspecialchars($flash)?>
        </div>
      <?php endif; ?>

      <!-- Cross-System HRIS / Ecosystem Notifications Banner -->
      <?php if (function_exists('kmc_render_notification_banner')) { kmc_render_notification_banner('payroll'); } ?>

      <!-- ======================================================== -->
      <!-- VIEW: COMPANY DASHBOARD SUMMARY (DEFAULT LANDING PAGE)   -->
      <!-- ======================================================== -->
      <section class="view-section active" id="view-company-dashboard">
        <div class="dash-greeting-row">
          <div class="dash-greeting-left">
            <h1>Good day, <?=htmlspecialchars($firstName)?>! 👋</h1>
            <p><?=htmlspecialchars($company['name'])?> &mdash; Executive Payroll Summary &amp; HRIS-Linked Compensation Overview</p>
          </div>
          <div class="dash-greeting-right">
            <span class="badge-date"><?=date('D, M j, Y')?></span>
            <span class="badge-role">Active Cutoff: <?=htmlspecialchars($activeRun['label'])?></span>
          </div>
        </div>

        <!-- Top Grid: Company Summary Card (Left) + 4 Key Payroll Metric Cards (Right) -->
        <div class="dash-top-grid">
          <div class="card profile-overview-card">
            <div class="profile-card-body">
              <div class="company-badge-circle">
                <img src="<?=htmlspecialchars($logoPath)?>" alt="Company Logo">
              </div>
              <div class="profile-details-col">
                <h2 class="profile-name"><?=htmlspecialchars($company['name'])?></h2>
                <div class="profile-dept"><?=htmlspecialchars($company['address'])?></div>
                <div class="profile-pos">Funding Account: <?=htmlspecialchars($company['FundingBank'])?></div>
                <div class="profile-status-wrap">
                  <span class="status-pill-active">✓ Linked to HRIS Personnel Table</span>
                  <span class="tier-pill enterprise">Pay Cycle: <?=htmlspecialchars($company['pay_frequency'] ?? 'Semi-Monthly')?></span>
                </div>
                <div class="profile-meta-row">
                  <span>Employer TIN: <b><?=htmlspecialchars($company['tin'])?></b></span>
                  <span>&bull;</span>
                  <span>RDO: <b><?=htmlspecialchars($company['rdo_code'])?></b></span>
                  <span>&bull;</span>
                  <span>Payout Date: <b><?=htmlspecialchars($activeRun['pay_date'])?></b></span>
                </div>
              </div>
            </div>
            <button type="button" class="btn-edit-profile-action" data-jump="view-company-settings">
              <span>⚙️ Configure Company</span>
            </button>
          </div>

          <div class="metrics-4-grid">
            <div class="card metric-stat-card">
              <div class="metric-icon-wrap">
                <svg viewBox="0 0 24 24" fill="none" stroke="#2563EB" stroke-width="2"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path><circle cx="9" cy="7" r="4"></circle><path d="M23 21v-2a4 4 0 0 0-3-3.87"></path><path d="M16 3.13a4 4 0 0 1 0 7.75"></path></svg>
              </div>
              <div class="metric-meta">
                <span class="metric-title">HRIS Personnel</span>
                <span class="metric-main-val"><?=$totals['headcount']?> Active</span>
                <span class="metric-sub-val">Auto-Synced from HRIS</span>
              </div>
            </div>

            <div class="card metric-stat-card">
              <div class="metric-icon-wrap" style="background:#DCFCE7;">
                <svg viewBox="0 0 24 24" fill="none" stroke="#15803D" stroke-width="2"><rect x="2" y="5" width="20" height="14" rx="2"></rect><line x1="2" y1="10" x2="22" y2="10"></line></svg>
              </div>
              <div class="metric-meta">
                <span class="metric-title">Cutoff Net Pay</span>
                <span class="metric-main-val" style="color:#15803D;">₱<?=number_format($totals['net_pay'], 2)?></span>
                <span class="metric-sub-val">Gross: ₱<?=number_format($totals['gross_pay'], 2)?></span>
              </div>
            </div>

            <div class="card metric-stat-card">
              <div class="metric-icon-wrap" style="background:#EDE9FE;">
                <svg viewBox="0 0 24 24" fill="none" stroke="#6D28D9" stroke-width="2"><path d="M12 2v20M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"></path></svg>
              </div>
              <div class="metric-meta">
                <span class="metric-title">Shared Profit &amp; Dynamic</span>
                <span class="metric-main-val" style="color:#6D28D9;">₱<?=number_format($totals['dynamic_taxable_total'] + $totals['dynamic_nontaxable_total'], 2)?></span>
                <span class="metric-sub-val">Shared Profit: ₱<?=number_format($sharedProfitTotal, 2)?></span>
              </div>
            </div>

            <div class="card metric-stat-card">
              <div class="metric-icon-wrap" style="background:#FEF3C7;">
                <svg viewBox="0 0 24 24" fill="none" stroke="#B45309" stroke-width="2"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"></path></svg>
              </div>
              <div class="metric-meta">
                <span class="metric-title">Cutoff Statutory &amp; Tax</span>
                <span class="metric-main-val" style="color:#B45309;">₱<?=number_format($totals['mandatory_ee'] + $totals['bir_wht'], 2)?></span>
                <span class="metric-sub-val">EE Share + BIR 1601-C</span>
              </div>
            </div>
          </div>
        </div>

        <!-- Middle Row: Quick Access Cards (Left) + Company Statutory Registration (Right) -->
        <div class="dash-middle-grid">
          <div class="quick-access-section">
            <h3 class="section-heading">Quick Payroll &amp; Compliance Modules</h3>
            <div class="quick-action-cards-grid">
              <div class="quick-action-card" data-jump="view-payroll-register">
                <div class="quick-card-icon-box">
                  <svg viewBox="0 0 24 24" fill="none" stroke="#2563EB" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline></svg>
                </div>
                <div class="quick-card-text">
                  <b class="quick-card-title">Payroll Register</b>
                  <span class="quick-card-desc">Cutoff computation table</span>
                </div>
                <span class="quick-card-arrow">&rsaquo;</span>
              </div>

              <div class="quick-action-card" data-jump="view-dynamic-items">
                <div class="quick-card-icon-box" style="background:#EDE9FE;">
                  <svg viewBox="0 0 24 24" fill="none" stroke="#6D28D9" stroke-width="2"><line x1="12" y1="5" x2="12" y2="19"></line><line x1="5" y1="12" x2="19" y2="12"></line></svg>
                </div>
                <div class="quick-card-text">
                  <b class="quick-card-title">Shared Profit &amp; Items</b>
                  <span class="quick-card-desc">Add dynamic pay items</span>
                </div>
                <span class="quick-card-arrow">&rsaquo;</span>
              </div>

              <div class="quick-action-card" data-jump="view-notifications-reminders">
                <div class="quick-card-icon-box" style="background:#FEF3C7;">
                  <svg viewBox="0 0 24 24" fill="none" stroke="#B45309" stroke-width="2"><path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"></path><path d="M13.73 21a2 2 0 0 1-3.46 0"></path></svg>
                </div>
                <div class="quick-card-text">
                  <b class="quick-card-title">Team Reminders</b>
                  <span class="quick-card-desc">HRIS sync &amp; tax deadlines</span>
                </div>
                <span class="quick-card-arrow">&rsaquo;</span>
              </div>

              <div class="quick-action-card" data-jump="view-compensation-matrix">
                <div class="quick-card-icon-box">
                  <svg viewBox="0 0 24 24" fill="none" stroke="#2563EB" stroke-width="2"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"></path><circle cx="12" cy="7" r="4"></circle></svg>
                </div>
                <div class="quick-card-text">
                  <b class="quick-card-title">HRIS Compensation</b>
                  <span class="quick-card-desc">Basic pay, allowances &amp; IDs</span>
                </div>
                <span class="quick-card-arrow">&rsaquo;</span>
              </div>

              <div class="quick-action-card" data-jump="view-digital-payslips">
                <div class="quick-card-icon-box">
                  <svg viewBox="0 0 24 24" fill="none" stroke="#2563EB" stroke-width="2"><rect x="3" y="4" width="18" height="16" rx="2"></rect><line x1="7" y1="8" x2="17" y2="8"></line><line x1="7" y1="12" x2="17" y2="12"></line></svg>
                </div>
                <div class="quick-card-text">
                  <b class="quick-card-title">Digital Payslips</b>
                  <span class="quick-card-desc">Preview &amp; print PDF slips</span>
                </div>
                <span class="quick-card-arrow">&rsaquo;</span>
              </div>

              <div class="quick-action-card" data-jump="view-bir-payroll-tax">
                <div class="quick-card-icon-box">
                  <svg viewBox="0 0 24 24" fill="none" stroke="#2563EB" stroke-width="2"><path d="M3 21h18M3 10h18M5 6l7-3 7 3M4 10v11M20 10v11M8 14v3M12 14v3M16 14v3"></path></svg>
                </div>
                <div class="quick-card-text">
                  <b class="quick-card-title">BIR 1601-C &amp; 2316</b>
                  <span class="quick-card-desc">Withholding tax &amp; Alphalist</span>
                </div>
                <span class="quick-card-arrow">&rsaquo;</span>
              </div>
            </div>
          </div>

          <div class="card gov-info-panel">
            <div class="panel-header-row">
              <div class="panel-title-wrap">
                <h3>Company Statutory &amp; Employer Numbers</h3>
              </div>
              <button type="button" class="panel-header-link" data-jump="view-company-settings">Update Settings</button>
            </div>
            <div class="gov-records-list">
              <div class="gov-record-item">
                <span class="gov-record-label">BIR Employer TIN &amp; RDO</span>
                <span class="gov-record-val"><?=htmlspecialchars($company['tin'])?> (<?=htmlspecialchars($company['rdo_code'])?>)</span>
              </div>
              <div class="gov-record-item">
                <span class="gov-record-label">SSS Employer Number</span>
                <span class="gov-record-val"><?=htmlspecialchars($company['sss_er_no'])?></span>
              </div>
              <div class="gov-record-item">
                <span class="gov-record-label">PhilHealth Employer No.</span>
                <span class="gov-record-val"><?=htmlspecialchars($company['phic_er_no'])?></span>
              </div>
              <div class="gov-record-item">
                <span class="gov-record-label">Pag-IBIG (HDMF) Employer ID</span>
                <span class="gov-record-val"><?=htmlspecialchars($company['hdmf_er_no'])?></span>
              </div>
            </div>
          </div>
        </div>

        <!-- Company Department / Core Team Payroll Breakdown Table -->
        <div class="table-card">
          <div class="table-card-header">
            <div>
              <span class="table-card-title">Company Payroll Summary by Department / Cost Center &mdash; <?=htmlspecialchars($activeRun['label'])?></span>
            </div>
            <div style="display:flex; gap:8px;">
              <a href="../Human Resources Information System/index.php" class="btn-secondary">👥 Manage Personnel in HRIS</a>
              <button type="button" class="btn-primary" data-jump="view-payroll-register">Open Full Payroll Register &rarr;</button>
            </div>
          </div>
          <div class="table-wrapper">
            <table class="enterprise-table">
              <thead>
                <tr>
                  <th>DEPARTMENT / CORE TEAM</th>
                  <th class="num-col">HEADCOUNT</th>
                  <th class="num-col">BASIC PAY</th>
                  <th class="num-col">OT, HOLIDAY &amp; ND</th>
                  <th class="num-col">ALLOWANCES</th>
                  <th class="num-col">SHARED PROFIT &amp; DYNAMIC</th>
                  <th class="num-col">TOTAL GROSS PAY</th>
                  <th class="num-col">EMPLOYEE STATUTORY</th>
                  <th class="num-col">BIR WHT (1601-C)</th>
                  <th class="num-col">NET TAKE-HOME PAY</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($teamSummary as $ts): ?>
                  <tr>
                    <td><b><?=htmlspecialchars($ts['team'])?></b></td>
                    <td class="num-col"><span class="tier-pill standard"><?=(int)$ts['headcount']?> Staff</span></td>
                    <td class="num-col">₱<?=number_format($ts['semi_basic'], 2)?></td>
                    <td class="num-col">₱<?=number_format($ts['ot_holiday'], 2)?></td>
                    <td class="num-col">₱<?=number_format($ts['allowances'], 2)?></td>
                    <td class="num-col" style="color:#6D28D9;font-weight:700;">+₱<?=number_format($ts['dynamic_pay'], 2)?></td>
                    <td class="num-col"><b>₱<?=number_format($ts['gross_pay'], 2)?></b></td>
                    <td class="num-col" style="color:#b45309;">-₱<?=number_format($ts['statutory_ee'], 2)?></td>
                    <td class="num-col" style="color:#dc2626;">-₱<?=number_format($ts['bir_wht'], 2)?></td>
                    <td class="num-col"><b style="color:#15803d;">₱<?=number_format($ts['net_pay'], 2)?></b></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
              <tfoot>
                <tr>
                  <td>COMPANY TOTAL (ALL DEPARTMENTS)</td>
                  <td class="num-col"><?=$totals['headcount']?> Staff</td>
                  <td class="num-col">₱<?=number_format($totals['semi_basic'], 2)?></td>
                  <td class="num-col">₱<?=number_format($totals['overtime_pay'] + $totals['holiday_pay'] + $totals['night_diff_pay'], 2)?></td>
                  <td class="num-col">₱<?=number_format($totals['de_minimis'] + $totals['taxable_allowance'], 2)?></td>
                  <td class="num-col" style="color:#6D28D9;">+₱<?=number_format($totals['dynamic_taxable_total'] + $totals['dynamic_nontaxable_total'], 2)?></td>
                  <td class="num-col">₱<?=number_format($totals['gross_pay'], 2)?></td>
                  <td class="num-col">-₱<?=number_format($totals['mandatory_ee'], 2)?></td>
                  <td class="num-col">-₱<?=number_format($totals['bir_wht'], 2)?></td>
                  <td class="num-col" style="color:#15803d;font-size:14px;">₱<?=number_format($totals['net_pay'], 2)?></td>
                </tr>
              </tfoot>
            </table>
          </div>
        </div>

        <!-- Cutoff Periods Overview Table -->
        <div class="table-card">
          <div class="table-card-header">
            <span class="table-card-title">Company Payroll Cutoff Periods &amp; History Table</span>
            <button type="button" class="btn-secondary" onclick="document.getElementById('newCutoffModal').showModal()">+ Generate New Cutoff Period</button>
          </div>
          <div class="table-wrapper">
            <table class="enterprise-table">
              <thead>
                <tr>
                  <th>PERIOD CODE</th>
                  <th>CUTOFF PERIOD LABEL</th>
                  <th>PAYOUT DATE</th>
                  <th class="num-col">PERSONNEL COUNT</th>
                  <th class="num-col">TOTAL GROSS PAY</th>
                  <th class="num-col">TOTAL DEDUCTIONS</th>
                  <th class="num-col">TOTAL NET PAYOUT</th>
                  <th>STATUS</th>
                  <th>ACTION</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($store['runs'] as $pCode => $rItem):
                  $rTot = kmc_payroll_compute_totals($rItem);
                ?>
                  <tr>
                    <td><b><?=htmlspecialchars($pCode)?></b></td>
                    <td><b><?=htmlspecialchars($rItem['label'])?></b></td>
                    <td><?=htmlspecialchars($rItem['pay_date'])?></td>
                    <td class="num-col"><?=$rTot['headcount']?></td>
                    <td class="num-col">₱<?=number_format($rTot['gross_pay'], 2)?></td>
                    <td class="num-col" style="color:#dc2626;">-₱<?=number_format($rTot['total_deductions'], 2)?></td>
                    <td class="num-col"><b style="color:#15803d;">₱<?=number_format($rTot['net_pay'], 2)?></b></td>
                    <td><span class="health-pill <?=$rItem['status']==='Disbursed'?'healthy':'review'?>"><?=htmlspecialchars($rItem['status'])?></span></td>
                    <td>
                      <a href="index.php?period=<?=urlencode($pCode)?>&amp;view=view-payroll-register" class="btn-secondary" style="padding:5px 10px;font-size:11.5px;">Open Register</a>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>

        <!-- Default & Pre-Configured Payroll Team Reminders (Placed Below on Dashboard) -->
        <?php if (!empty($unreadNotifs)): ?>
          <div class="card" style="padding:18px 22px; margin-bottom:20px; background:#fffbeb; border:1.5px solid #f59e0b;">
            <div style="display:flex; align-items:center; justify-content:space-between; margin-bottom:12px; flex-wrap:wrap; gap:10px;">
              <div style="display:flex; align-items:center; gap:8px;">
                <span style="font-size:18px;">🔔</span>
                <b style="color:#b45309; font-size:14px;">Pre-Configured Payroll Team Reminders &amp; Statutory Alerts (<?=count($unreadNotifs)?> Active)</b>
              </div>
              <div style="display:flex; gap:8px;">
                <button type="button" class="btn-secondary" style="padding:4px 10px; font-size:11.5px;" data-jump="view-notifications-reminders">Manage All Reminders</button>
                <form method="post" style="margin:0;">
                  <input type="hidden" name="payroll_action" value="mark_all_notifications_read">
                  <input type="hidden" name="return_view" value="view-company-dashboard">
                  <button type="submit" class="btn-secondary" style="padding:4px 10px; font-size:11.5px;">✓ Acknowledge All</button>
                </form>
              </div>
            </div>
            <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(280px, 1fr)); gap:10px;">
              <?php foreach ($unreadNotifs as $un): ?>
                <div style="background:#ffffff; border:1px solid #fde68a; border-radius:8px; padding:10px 14px;">
                  <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:4px;">
                    <span class="tier-pill enterprise" style="background:<?=$un['priority']==='High'?'#dc2626':'#0284c7'?>;color:#fff;font-size:10px;"><?=htmlspecialchars($un['category'])?></span>
                    <small style="color:var(--text-muted);font-size:11px;">Due: <?=htmlspecialchars($un['due_date'])?></small>
                  </div>
                  <b style="font-size:13px; color:var(--text-dark); display:block;"><?=htmlspecialchars($un['title'])?></b>
                  <div style="font-size:12px; color:var(--text-muted); margin-top:3px; line-height:1.35;"><?=htmlspecialchars($un['message'])?></div>
                </div>
              <?php endforeach; ?>
            </div>
          </div>
        <?php endif; ?>
      </section>

      <!-- ======================================================== -->
      <!-- VIEW: NOTIFICATIONS & REMINDERS FOR THE PAYROLL TEAM     -->
      <!-- ======================================================== -->
      <section class="view-section" id="view-notifications-reminders">
        <?php
          $customOrLiveNotifs = array_values(array_filter($allNotifs, fn($n) => empty($n['is_default'])));
          $defaultNotifsBelow = array_values(array_filter($allNotifs, fn($n) => !empty($n['is_default'])));
          $unreadLiveNotifs   = array_values(array_filter($customOrLiveNotifs, fn($n) => empty($n['is_read'])));
          $unreadAllNotifs    = array_values(array_filter($allNotifs, fn($n) => empty($n['is_read'])));
        ?>
        <div class="greeting-bar" style="margin-bottom:14px;">
          <div class="greeting-text">
            <h1>Notifications &amp; Reminders</h1>
            <p>Simplified inbox for HRIS alerts, cutoff reminders, and statutory schedules.</p>
          </div>
          <div style="display:flex; gap:8px; flex-wrap:wrap;">
            <button type="button" class="btn-primary" onclick="openAddReminderModal()" style="padding:7px 13px;font-size:12.5px;">+ Add Reminder</button>
            <form method="post" style="margin:0;">
              <input type="hidden" name="payroll_action" value="mark_all_notifications_read">
              <input type="hidden" name="return_view" value="view-notifications-reminders">
              <button type="submit" class="btn-secondary" style="padding:7px 13px;font-size:12.5px;">✓ Mark All Read</button>
            </form>
          </div>
        </div>

        <?php if (!empty($incompleteStaff) || !empty($missingDtrList)): ?>
          <div style="display:flex;flex-wrap:wrap;gap:8px;margin-bottom:14px;">
            <?php if (!empty($missingDtrList) && ($activeRun['status'] ?? '') !== 'Disbursed'): ?>
              <div style="flex:1;min-width:260px;padding:10px 14px;border-radius:10px;background:#fef2f2;border:1px solid #fecaca;display:flex;align-items:center;justify-content:space-between;gap:10px;font-size:12.5px;color:#991b1b;">
                <span><b>Missing DTR:</b> <?=count($missingDtrList)?> employee(s) in <?=htmlspecialchars($activeRun['label'])?></span>
                <button type="button" class="btn-secondary" style="padding:4px 10px;font-size:11.5px;border-color:#fca5a5;color:#b91c1c;" data-jump="view-payroll-register">Review &rarr;</button>
              </div>
            <?php endif; ?>
            <?php if (!empty($incompleteStaff)): ?>
              <div style="flex:1;min-width:260px;padding:10px 14px;border-radius:10px;background:#fffbeb;border:1px solid #fde68a;display:flex;align-items:center;justify-content:space-between;gap:10px;font-size:12.5px;color:#92400e;">
                <span><b>Incomplete Profiles:</b> <?=count($incompleteStaff)?> staff missing TIN / SSS / Bank</span>
                <button type="button" class="btn-secondary" style="padding:4px 10px;font-size:11.5px;border-color:#fcd34d;color:#b45309;" data-jump="view-compensation-matrix">Fix &rarr;</button>
              </div>
            <?php endif; ?>
          </div>
        <?php endif; ?>

        <!-- Simplified Tabbed Notification Inbox -->
        <div class="card" style="padding:0;overflow:hidden;">
          <div style="padding:10px 16px;background:#f8fafc;border-bottom:1px solid var(--border);display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:8px;">
            <div style="display:flex;gap:6px;flex-wrap:wrap;">
              <button type="button" class="btn-primary pay-notif-tab" data-ntab="unread" style="padding:5px 12px;font-size:12px;">Unread (<?=count($unreadLiveNotifs)?>)</button>
              <button type="button" class="btn-secondary pay-notif-tab" data-ntab="live" style="padding:5px 12px;font-size:12px;">All Alerts (<?=count($customOrLiveNotifs)?>)</button>
              <button type="button" class="btn-secondary pay-notif-tab" data-ntab="statutory" style="padding:5px 12px;font-size:12px;">Statutory Schedule (<?=count($defaultNotifsBelow)?>)</button>
            </div>
            <select id="defaultReminderCycleFilter" onchange="filterDefaultReminders(this.value)" style="display:none;padding:5px 9px;border:1px solid var(--border);border-radius:6px;font-size:12px;font-weight:600;">
              <option value="">All Cycles</option>
              <option value="weekly">Weekly</option>
              <option value="semi-monthly">Semi-Monthly</option>
              <option value="monthly">Monthly</option>
              <option value="quarterly">Quarterly</option>
              <option value="annual">Annual</option>
            </select>
          </div>

          <!-- Panel 1: Unread Alerts (Default Clean View) -->
          <div class="pay-notif-panel" id="payNotifPanel-unread">
            <?php if (empty($unreadLiveNotifs)): ?>
              <div style="padding:28px 18px;text-align:center;color:var(--text-muted);font-size:13px;">
                ✓ You're all caught up — no unread notifications.
              </div>
            <?php else: foreach ($unreadLiveNotifs as $nf): ?>
              <div style="padding:12px 16px;border-bottom:1px solid #f1f5f9;display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;">
                <div style="flex:1;min-width:220px;">
                  <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                    <span style="width:7px;height:7px;border-radius:50%;background:#2563eb;display:inline-block;flex-shrink:0;"></span>
                    <b style="font-size:13px;color:var(--text-dark);"><?=htmlspecialchars($nf['title'])?></b>
                    <small style="color:#64748b;font-size:11px;"><?=htmlspecialchars($nf['due_date'] ?? '')?></small>
                  </div>
                  <?php if (!empty($nf['message'])): ?>
                    <div style="font-size:12px;color:#475569;margin:3px 0 0 15px;"><?=htmlspecialchars($nf['message'])?></div>
                  <?php endif; ?>
                </div>
                <div style="display:flex;gap:6px;align-items:center;">
                  <?php if (!empty($nf['target_view'])): ?>
                    <button type="button" class="btn-secondary" style="padding:4px 10px;font-size:11.5px;" data-jump="<?=htmlspecialchars($nf['target_view'])?>">Open</button>
                  <?php endif; ?>
                  <form method="post" style="margin:0;">
                    <input type="hidden" name="payroll_action" value="toggle_notification_read">
                    <input type="hidden" name="notif_id" value="<?=htmlspecialchars($nf['id'])?>">
                    <button type="submit" class="btn-primary" style="padding:4px 10px;font-size:11.5px;">✓ Done</button>
                  </form>
                </div>
              </div>
            <?php endforeach; endif; ?>
          </div>

          <!-- Panel 2: All Alerts (Custom + Live HRIS) -->
          <div class="pay-notif-panel" id="payNotifPanel-live" style="display:none;">
            <?php if (empty($customOrLiveNotifs)): ?>
              <div style="padding:28px 18px;text-align:center;color:var(--text-muted);font-size:13px;">No alerts or custom reminders yet.</div>
            <?php else: foreach ($customOrLiveNotifs as $nf): ?>
              <div style="padding:11px 16px;border-bottom:1px solid #f1f5f9;display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;opacity:<?=!empty($nf['is_read'])?'0.65':'1'?>;">
                <div style="flex:1;min-width:220px;">
                  <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                    <b style="font-size:13px;color:var(--text-dark);"><?=htmlspecialchars($nf['title'])?></b>
                    <span class="tier-pill standard" style="font-size:10px;padding:1px 7px;"><?=htmlspecialchars($nf['frequency'] ?? 'One-Time')?></span>
                    <small style="color:#64748b;font-size:11px;">Due: <?=htmlspecialchars($nf['due_date'] ?? '')?></small>
                  </div>
                  <?php if (!empty($nf['message'])): ?>
                    <div style="font-size:12px;color:#475569;margin-top:2px;"><?=htmlspecialchars($nf['message'])?></div>
                  <?php endif; ?>
                </div>
                <div style="display:flex;gap:6px;align-items:center;">
                  <?php if (!empty($nf['target_view'])): ?>
                    <button type="button" class="btn-secondary" style="padding:4px 10px;font-size:11.5px;" data-jump="<?=htmlspecialchars($nf['target_view'])?>">Open</button>
                  <?php endif; ?>
                  <form method="post" style="margin:0;">
                    <input type="hidden" name="payroll_action" value="toggle_notification_read">
                    <input type="hidden" name="notif_id" value="<?=htmlspecialchars($nf['id'])?>">
                    <button type="submit" class="btn-secondary" style="padding:4px 10px;font-size:11.5px;"><?=!empty($nf['is_read']) ? 'Unread' : '✓ Done'?></button>
                  </form>
                </div>
              </div>
            <?php endforeach; endif; ?>
          </div>

          <!-- Panel 3: Statutory Schedule (Hidden unless clicked) -->
          <div class="pay-notif-panel" id="payNotifPanel-statutory" style="display:none;">
            <table class="enterprise-table" id="defaultRemindersTable" style="font-size:12.5px;">
              <thead>
                <tr><th>Cycle</th><th>Reminder</th><th>Due</th><th>Action</th></tr>
              </thead>
              <tbody>
                <?php foreach ($defaultNotifsBelow as $nf):
                  $freqLabel = (string)($nf['frequency'] ?? 'Monthly');
                ?>
                  <tr data-cycle="<?=strtolower(htmlspecialchars($freqLabel))?>">
                    <td><span class="tier-pill standard"><?=htmlspecialchars($freqLabel)?></span></td>
                    <td><b><?=htmlspecialchars($nf['title'])?></b></td>
                    <td style="white-space:nowrap;"><?=htmlspecialchars($nf['due_date'])?></td>
                    <td style="white-space:nowrap;">
                      <div style="display:flex;gap:6px;">
                        <?php if (!empty($nf['target_view'])): ?>
                          <button type="button" class="btn-secondary" style="padding:3px 9px;font-size:11px;" data-jump="<?=htmlspecialchars($nf['target_view'])?>">Open</button>
                        <?php endif; ?>
                        <form method="post" style="margin:0;">
                          <input type="hidden" name="payroll_action" value="toggle_notification_read">
                          <input type="hidden" name="notif_id" value="<?=htmlspecialchars($nf['id'])?>">
                          <button type="submit" class="btn-secondary" style="padding:3px 9px;font-size:11px;"><?=!empty($nf['is_read']) ? 'Reset' : '✓ Done'?></button>
                        </form>
                      </div>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>
        <script>
        (function() {
          const tabs = document.querySelectorAll('.pay-notif-tab');
          const panels = document.querySelectorAll('.pay-notif-panel');
          const cycSel = document.getElementById('defaultReminderCycleFilter');
          tabs.forEach(btn => {
            btn.addEventListener('click', () => {
              const target = btn.getAttribute('data-ntab');
              tabs.forEach(b => {
                b.classList.toggle('btn-primary', b === btn);
                b.classList.toggle('btn-secondary', b !== btn);
              });
              panels.forEach(p => { p.style.display = p.id === ('payNotifPanel-' + target) ? '' : 'none'; });
              if (cycSel) cycSel.style.display = target === 'statutory' ? '' : 'none';
            });
          });
        })();
        </script>
      </section>

      <!-- ======================================================== -->
      <!-- VIEW: DYNAMIC PAY ITEMS & SHARED PROFIT MANAGER          -->
      <!-- ======================================================== -->
      <section class="view-section" id="view-dynamic-items">
        <div class="client-portfolio-header">
          <h1>Dynamic Payroll Items &amp; Shared Profit Configuration</h1>
          <p>Add or customize dynamic earnings, profit-sharing pools (e.g. <b>Shared Profit</b>), commissions, tax-exempt subsidies, or custom deductions. Active items automatically appear in the Payroll Register, Cutoff Adjustment Modal, and Printable Payslips.</p>
        </div>

        <div class="dashboard-grid-2col">
          <div class="table-card" style="margin-bottom:0;">
            <div class="table-card-header">
              <span class="table-card-title">Configured Dynamic Payroll Items (Live in Cutoff: <?=htmlspecialchars($activeRun['label'])?>)</span>
            </div>
            <div class="table-wrapper">
              <table class="enterprise-table">
                <thead>
                  <tr>
                    <th>ITEM CODE &amp; NAME</th>
                    <th>TAX CLASSIFICATION</th>
                    <th>CALCULATION FORMULA</th>
                    <th class="num-col">DEFAULT / POOL (₱)</th>
                    <th class="num-col">CUTOFF TOTAL</th>
                    <th>STATUS</th>
                    <th>UPDATE</th>
                  </tr>
                </thead>
                <tbody>
                  <?php foreach ($customItems as $ci):
                    $cCode = $ci['code'];
                    $cutoffSum = (float)($totals['dynamic_by_code'][$cCode] ?? 0.0);
                  ?>
                    <tr>
                      <form method="post">
                        <input type="hidden" name="payroll_action" value="update_custom_item">
                        <input type="hidden" name="active_period" value="<?=htmlspecialchars($activePeriod)?>">
                        <input type="hidden" name="item_code" value="<?=htmlspecialchars($cCode)?>">
                        <td>
                          <b><?=htmlspecialchars($ci['name'])?></b><br>
                          <code style="font-size:11px;color:#1D4ED8;"><?=htmlspecialchars($cCode)?></code>
                        </td>
                        <td>
                          <?php if ($ci['category'] === 'earning_taxable'): ?>
                            <span class="tier-pill enterprise" style="background:#dbeafe;color:#1e40af;">Taxable Earning</span>
                          <?php elseif ($ci['category'] === 'earning_nontaxable'): ?>
                            <span class="tier-pill enterprise" style="background:#dcfce7;color:#15803d;">Non-Taxable (Exempt)</span>
                          <?php else: ?>
                            <span class="tier-pill enterprise" style="background:#fee2e2;color:#b91c1c;">Custom Deduction</span>
                          <?php endif; ?>
                        </td>
                        <td>
                          <?php if ($ci['calc_mode'] === 'profit_pool_share'): ?>
                            <b>Shared Profit Pool</b><br><small style="color:var(--text-muted);">Divided across staff (or per-emp override)</small>
                          <?php elseif ($ci['calc_mode'] === 'percent_basic'): ?>
                            <b>% of Monthly Basic</b>
                          <?php else: ?>
                            <b>Fixed Default / Per-Staff</b>
                          <?php endif; ?>
                        </td>
                        <td class="num-col">
                          <?php if ($ci['calc_mode'] === 'profit_pool_share'): ?>
                            <label style="font-size:10px;color:var(--text-muted);display:block;">Pool Amount (₱):</label>
                            <input type="number" step="0.01" name="pool_amount" value="<?=number_format((float)$ci['pool_amount'], 2, '.', '')?>" style="width:110px;padding:4px 6px;border:1px solid var(--border);border-radius:4px;text-align:right;font-weight:700;">
                            <input type="hidden" name="default_value" value="<?=number_format((float)$ci['default_value'], 2, '.', '')?>">
                          <?php else: ?>
                            <label style="font-size:10px;color:var(--text-muted);display:block;"><?=$ci['calc_mode']==='percent_basic'?'Percent (%):':'Default (₱):'?></label>
                            <input type="number" step="0.01" name="default_value" value="<?=number_format((float)$ci['default_value'], 2, '.', '')?>" style="width:110px;padding:4px 6px;border:1px solid var(--border);border-radius:4px;text-align:right;font-weight:700;">
                            <input type="hidden" name="pool_amount" value="0">
                          <?php endif; ?>
                        </td>
                        <td class="num-col"><b style="color:#6D28D9;">₱<?=number_format($cutoffSum, 2)?></b></td>
                        <td>
                          <span class="health-pill <?=!empty($ci['is_active'])?'healthy':'review'?>"><?=!empty($ci['is_active'])?'Active':'Inactive'?></span>
                        </td>
                        <td>
                          <div style="display:flex;gap:4px;">
                            <button type="submit" class="btn-primary" style="padding:5px 9px;font-size:11px;">Save</button>
                            <button type="submit" name="toggle_active" value="1" class="btn-secondary" style="padding:5px 8px;font-size:11px;">
                              <?=!empty($ci['is_active']) ? 'Disable' : 'Enable'?>
                            </button>
                          </div>
                        </td>
                      </form>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          </div>

          <div class="card" style="padding:20px 22px;">
            <h3 style="font-size:15px;font-weight:800;color:var(--text-dark);margin-bottom:12px;">+ Add New Dynamic Payroll Item</h3>
            <form method="post" style="display:flex;flex-direction:column;gap:12px;">
              <input type="hidden" name="payroll_action" value="add_custom_item">
              <input type="hidden" name="active_period" value="<?=htmlspecialchars($activePeriod)?>">
              <div class="form-field">
                <label>Pay Item Name / Label</label>
                <input name="item_name" placeholder="e.g. Shared Profit, Audit Bonus, Hazard Pay, Uniform Deduction" required>
              </div>
              <div class="form-field">
                <label>Short Code (Optional — auto-generated if blank)</label>
                <input name="item_code" placeholder="e.g. SHARED_PROFIT or AUDIT_BONUS">
              </div>
              <div class="form-field">
                <label>Item Classification</label>
                <select name="category" required>
                  <option value="earning_taxable">Earning — Taxable (Added to Gross &amp; BIR Taxable Income)</option>
                  <option value="earning_nontaxable">Earning — Non-Taxable / De Minimis (Added to Gross, Tax-Exempt)</option>
                  <option value="deduction">Deduction — Subtracted from Net Take-Home Pay</option>
                </select>
              </div>
              <div class="form-field">
                <label>Calculation Mode</label>
                <select name="calc_mode" required>
                  <option value="profit_pool_share">Profit Pool Distribution (Divide Company Pool Across Staff)</option>
                  <option value="fixed">Fixed Default Amount per Employee (Customizable per Employee)</option>
                  <option value="percent_basic">Percentage (%) of Monthly Basic Salary</option>
                </select>
              </div>
              <div class="form-grid-2col">
                <div class="form-field">
                  <label>Default Amount / % Value</label>
                  <input type="number" step="0.01" name="default_value" value="1500">
                </div>
                <div class="form-field">
                  <label>Total Profit Pool (if Pool Mode ₱)</label>
                  <input type="number" step="0.01" name="pool_amount" value="30000">
                </div>
              </div>
              <button type="submit" class="btn-primary" style="justify-content:center;margin-top:4px;">Create Dynamic Item &amp; Recompute Payroll</button>
            </form>
          </div>
        </div>
      </section>

      <!-- ======================================================== -->
      <!-- VIEW: PAYROLL REGISTER (HRIS-LINKED + DYNAMIC ITEMS)     -->
      <!-- ======================================================== -->
      <section class="view-section" id="view-payroll-register">
        <div class="greeting-bar">
          <div class="greeting-text">
            <h1>Payroll Register (HRIS-Linked &amp; Dynamic Pay Items)</h1>
            <p><?=htmlspecialchars($company['name'])?> &mdash; Includes Dynamic Items (<b>Shared Profit</b>: ₱<?=number_format($sharedProfitTotal, 2)?>)</p>
          </div>
          <div style="display:flex; align-items:center; gap:10px; flex-wrap:wrap;">
            <select id="teamFilterSelect" style="padding:8px 12px; border:1px solid var(--border); border-radius:6px; font-size:12.5px; background:#fff;">
              <option value="">All Departments / Teams</option>
              <?php foreach ($teamSummary as $tsOpt): ?>
                <option value="<?=htmlspecialchars($tsOpt['team'])?>"><?=htmlspecialchars($tsOpt['team'])?></option>
              <?php endforeach; ?>
            </select>
            <button type="button" class="btn-secondary" data-jump="view-dynamic-items">✨ Manage Shared Profit / Items</button>
            <a href="payslip_print.php?period=<?=urlencode($activePeriod)?>&amp;batch=1" target="_blank" class="btn-secondary">🖨️ Print All Payslips</a>
            <a href="bir_payroll_form.php?period=<?=urlencode($activePeriod)?>&amp;export_bank=1" class="btn-primary">⬇️ Export Bank Advice (.CSV)</a>
          </div>
        </div>

        <div class="table-card">
          <div class="table-card-header">
            <div>
              <span class="table-card-title">Payroll Register Table &mdash; <?=htmlspecialchars($activeRun['label'])?></span>
              <span class="health-pill <?=$activeRun['status']==='Disbursed'?'healthy':'review'?>" style="margin-left:8px;"><?=htmlspecialchars($activeRun['status'])?></span>
            </div>
            <?php if (($activeRun['status'] ?? '') === 'Disbursed'): ?>
              <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                <span class="health-pill healthy">✓ Cutoff Approved &amp; Released</span>
                <form method="post" style="margin:0;" onsubmit="return confirm('Reopen cutoff <?=htmlspecialchars(addslashes($activeRun['label']), ENT_QUOTES)?> back to Draft? You can edit DTR/items and re-approve, and payslips will be hidden from staff until re-approved.');">
                  <input type="hidden" name="payroll_action" value="reopen_payroll_run">
                  <input type="hidden" name="active_period" value="<?=htmlspecialchars($activePeriod)?>">
                  <button type="submit" class="btn-secondary" style="padding:6px 12px;font-size:12px;color:#b45309;border-color:#fcd34d;background:#fffbeb;font-weight:700;">
                    ↩ Reopen Cutoff (Draft)
                  </button>
                </form>
              </div>
            <?php elseif (!empty($missingDtrList)): ?>
              <button type="button" class="btn-primary" style="background:#15803d; padding:7px 14px; font-size:12px;" onclick="document.getElementById('approveCutoffDtrModal').showModal()">
                ✓ Review Missing DTR &amp; Approve Cutoff (<?=count($missingDtrList)?>)
              </button>
            <?php else: ?>
              <form method="post" style="margin:0;">
                <input type="hidden" name="payroll_action" value="disburse_payroll_run">
                <input type="hidden" name="active_period" value="<?=htmlspecialchars($activePeriod)?>">
                <button type="submit" class="btn-primary" style="background:#15803d; padding:7px 14px; font-size:12px;">
                  ✓ Approve &amp; Mark Cutoff Disbursed
                </button>
              </form>
            <?php endif; ?>
          </div>
          <?php if (!empty($missingDtrList) && ($activeRun['status'] ?? '') !== 'Disbursed'): ?>
          <div style="margin:12px 16px 0;padding:12px 15px;border-radius:10px;background:#fef2f2;border:1px solid #fecaca;display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;">
            <div>
              <b style="color:#b91c1c;font-size:13px;">&#9888; Missing DTR / Unpaid Leave Alert (<?=count($missingDtrList)?> employee<?=count($missingDtrList)===1?'':'s'?> in <?=htmlspecialchars($activeRun['label'])?>)</b>
              <div style="font-size:12px;color:#7f1d1d;margin-top:2px;">
                Employees with missing DTR or LWOP:
                <?php
                  $mNames = array_map(fn($m) => $m['name'] . ' (' . $m['missing_days'] . 'd missing' . ($m['lwop_days'] > 0 ? ', ' . $m['lwop_days'] . 'd LWOP' : '') . ')', array_slice($missingDtrList, 0, 5));
                  echo htmlspecialchars(implode(' · ', $mNames));
                  if (count($missingDtrList) > 5) echo ' · +' . (count($missingDtrList) - 5) . ' more';
                ?>
              </div>
            </div>
            <button type="button" class="btn-primary" style="background:#b91c1c;padding:6px 12px;font-size:12px;" onclick="document.getElementById('approveCutoffDtrModal').showModal()">
              Review Missing DTR / Deduct Basic Pay
            </button>
          </div>
          <?php endif; ?>
          <div class="table-wrapper">
            <table class="enterprise-table" id="payrollRegisterTable">
              <thead>
                <tr>
                  <th>EMPLOYEE &amp; HRIS LINK</th>
                  <th class="num-col">BASIC PAY</th>
                  <th class="num-col">OT, HOL &amp; ND</th>
                  <th class="num-col">ALLOWANCES</th>
                  <th class="num-col">SHARED PROFIT &amp; DYNAMIC</th>
                  <th class="num-col">LESS: TARDINESS</th>
                  <th class="num-col">GROSS PAY</th>
                  <th class="num-col">SSS / PHIC / HDMF</th>
                  <th class="num-col">BIR WHT</th>
                  <th class="num-col">LOANS &amp; DED.</th>
                  <th class="num-col">NET PAY</th>
                  <th>STATUS</th>
                  <th>ACTIONS</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($activeRun['lines'] as $code => $line):
                  $hrisUrl = '../Human Resources Information System/index.php?emp_id=' . (int)($line['hris_id'] ?? 1);
                  $empDynEarnings = (float)($line['dynamic_taxable_total'] ?? 0) + (float)($line['dynamic_nontaxable_total'] ?? 0);
                  $empSharedProfit = (float)($line['dynamic_items']['SHARED_PROFIT'] ?? 0.0);
                ?>
                  <tr>
                    <td>
                      <a href="<?=htmlspecialchars($hrisUrl)?>" class="client-id-link" title="Open Employee 201 Profile in KMC HRIS"><?=htmlspecialchars($line['name'])?></a>
                      <span class="tier-pill standard"><?=htmlspecialchars($code)?></span><br>
                      <small style="color:var(--text-muted);"><?=htmlspecialchars($line['designation'])?> &bull; <?=htmlspecialchars($line['team'])?></small>
                    </td>
                    <td class="num-col">
                      <b>₱<?=number_format((float)$line['semi_basic'], 2)?></b><br>
                      <small style="color:var(--text-muted);"><?=number_format((float)$line['days_worked'], 1)?>d</small>
                    </td>
                    <td class="num-col">
                      ₱<?=number_format((float)$line['overtime_pay'] + (float)$line['holiday_pay'] + (float)($line['night_diff_pay'] ?? 0), 2)?><br>
                      <small style="color:var(--text-muted);"><?=number_format((float)$line['ot_hours'], 1)?>h OT</small>
                    </td>
                    <td class="num-col">
                      ₱<?=number_format((float)$line['de_minimis'] + (float)$line['taxable_allowance'], 2)?><br>
                      <small style="color:#15803d;">DeMin: ₱<?=number_format((float)$line['de_minimis'], 0)?></small>
                    </td>
                    <td class="num-col">
                      <b style="color:#6D28D9;">+₱<?=number_format($empDynEarnings, 2)?></b><br>
                      <small style="color:var(--text-muted);">Shared Profit: ₱<?=number_format($empSharedProfit, 0)?></small>
                    </td>
                    <td class="num-col">
                      <?php $empTardy = (float)($line['tardiness_ded'] ?? 0); ?>
                      <?=$empTardy > 0 ? '<span style="color:#dc2626;font-weight:600;">-₱' . number_format($empTardy, 2) . '</span><br><small style="color:var(--text-muted);">' . (int)($line['late_mins'] ?? 0) . 'm</small>' : '—'?>
                    </td>
                    <td class="num-col"><b>₱<?=number_format((float)$line['gross_pay'], 2)?></b></td>
                    <td class="num-col">
                      <span style="color:#b45309;font-weight:600;">-₱<?=number_format((float)$line['mandatory_ee'], 2)?></span><br>
                      <small style="color:var(--text-muted);"><?=number_format((float)$line['sss_ee'],0)?>/<?=number_format((float)$line['phic_ee'],0)?>/<?=number_format((float)$line['hdmf_ee'],0)?></small>
                    </td>
                    <td class="num-col" style="color:#dc2626;font-weight:600;">-₱<?=number_format((float)$line['bir_wht'], 2)?></td>
                    <td class="num-col">
                      <?php $totLoanOther = (float)$line['loan_ded'] + (float)($line['dynamic_deduction_total'] ?? 0); ?>
                      <?=$totLoanOther > 0 ? '-₱' . number_format($totLoanOther, 2) : '—'?>
                    </td>
                    <td class="num-col"><b style="color:#15803d;font-size:13.5px;">₱<?=number_format((float)$line['net_pay'], 2)?></b></td>
                    <td>
                      <span class="health-pill <?=$line['line_status']==='Paid / Released'?'healthy':'review'?>"><?=htmlspecialchars($line['line_status'])?></span>
                    </td>
                    <td>
                      <div style="display:flex; gap:5px;">
                        <button type="button" class="btn-secondary" style="padding:4px 8px;font-size:11.5px;" onclick='openDtrModal(<?=json_encode($line)?>, "view-payroll-register")'>✏️ Adjust</button>
                        <a href="payslip_print.php?period=<?=urlencode($activePeriod)?>&amp;emp=<?=urlencode($code)?>" target="_blank" class="btn-secondary" style="padding:4px 8px;font-size:11.5px;">🧾 Slip</a>
                        <a href="<?=htmlspecialchars($hrisUrl)?>" class="btn-secondary" style="padding:4px 8px;font-size:11.5px;" title="Open in KMC HRIS">👥 HRIS</a>
                      </div>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
              <tfoot>
                <tr>
                  <td>TOTAL (<?=$totals['headcount']?> PERSONNEL)</td>
                  <td class="num-col">₱<?=number_format($totals['semi_basic'], 2)?></td>
                  <td class="num-col">₱<?=number_format($totals['overtime_pay'] + $totals['holiday_pay'] + $totals['night_diff_pay'], 2)?></td>
                  <td class="num-col">₱<?=number_format($totals['de_minimis'] + $totals['taxable_allowance'], 2)?></td>
                  <td class="num-col" style="color:#6D28D9;">+₱<?=number_format($totals['dynamic_taxable_total'] + $totals['dynamic_nontaxable_total'], 2)?></td>
                  <td class="num-col" style="color:#dc2626;"><?=(float)($totals['tardiness_ded'] ?? 0) > 0 ? '-₱' . number_format((float)$totals['tardiness_ded'], 2) : '—'?></td>
                  <td class="num-col">₱<?=number_format($totals['gross_pay'], 2)?></td>
                  <td class="num-col">-₱<?=number_format($totals['mandatory_ee'], 2)?></td>
                  <td class="num-col">-₱<?=number_format($totals['bir_wht'], 2)?></td>
                  <td class="num-col">-₱<?=number_format($totals['loan_ded'] + $totals['dynamic_deduction_total'], 2)?></td>
                  <td class="num-col" style="color:#15803d;font-size:14px;">₱<?=number_format($totals['net_pay'], 2)?></td>
                  <td colspan="2"></td>
                </tr>
              </tfoot>
            </table>
          </div>
        </div>
      </section>

      <!-- ======================================================== -->
      <!-- VIEW: ATTENDANCE, OVERTIME & DYNAMIC ADJUSTMENTS         -->
      <!-- ======================================================== -->
      <section class="view-section" id="view-dtr-overtime">
        <div class="client-portfolio-header">
          <h1>Attendance (DTR), Overtime, Night Diff, Leave &amp; Dynamic Adjustments</h1>
          <p>Synchronized with HRIS Attendance. Adjust rendered days, paid leaves, overtime, holiday hours, night differential, and per-employee dynamic items (e.g. Shared Profit).</p>
        </div>

        <div class="table-card">
          <div class="table-card-header">
            <span class="table-card-title">Cutoff Attendance &amp; Dynamic Adjustment Sheet &mdash; <?=htmlspecialchars($activeRun['label'])?></span>
            <span class="operational-status-badge">OT <?=number_format((float)$company['ot_regular_multiplier']*100, 0)?>% &bull; Holiday <?=number_format((float)$company['holiday_multiplier']*100, 0)?>% &bull; Night Diff <?=number_format((float)($company['night_diff_percent'] ?? 10), 0)?>%</span>
          </div>
          <div class="table-wrapper">
            <table class="enterprise-table">
              <thead>
                <tr>
                  <th>EMPLOYEE &amp; HRIS LINK</th>
                  <th class="num-col">DAILY / HOURLY</th>
                  <th class="num-col">DAYS WORKED</th>
                  <th class="num-col">OT / HOL / ND</th>
                  <th class="num-col">DYNAMIC PAY</th>
                  <th class="num-col">ABSENT / MISSING DTR DED.</th>
                  <th class="num-col">TARDINESS DED.</th>
                  <th class="num-col">ALL DEDUCTIONS (TOTAL)</th>
                  <th>ACTION</th>
                </tr>
              </thead>
              <tbody>
                <?php
                  $stdCutDaysView = (float)($cutoffDtrAudit['std_cut_days'] ?? 10.88);
                  $sumAbsentDed = 0.0;
                  $sumTardyDed  = 0.0;
                  $sumAllDed    = 0.0;
                  foreach ($activeRun['lines'] as $code => $line):
                    $hrisUrl = '../Human Resources Information System/index.php?emp_id=' . (int)($line['hris_id'] ?? 1);
                    $allDynEarn = (float)($line['dynamic_taxable_total'] ?? 0) + (float)($line['dynamic_nontaxable_total'] ?? 0);
                    $empAudit = $cutoffDtrAudit['by_employee'][strtoupper($code)] ?? null;
                    $fullSemiBasic = round(((float)($line['monthly_basic'] ?? 0)) / 2.0, 2);
                    $actualSemiBasic = (float)($line['semi_basic'] ?? 0);
                    $absentDed = max(0.0, round($fullSemiBasic - $actualSemiBasic, 2));
                    $tardyDed  = (float)($line['tardiness_ded'] ?? 0);
                    $statTaxLoanDed = (float)($line['total_deductions'] ?? 0);
                    $totalAllLineDed = round($absentDed + $tardyDed + $statTaxLoanDed, 2);
                    $sumAbsentDed += $absentDed;
                    $sumTardyDed  += $tardyDed;
                    $sumAllDed    += $totalAllLineDed;
                    $missingDCount = (int)($empAudit['missing_days'] ?? 0);
                    $lwopDCount    = (float)($empAudit['lwop_days'] ?? 0);
                ?>
                  <tr>
                    <td>
                      <a href="<?=htmlspecialchars($hrisUrl)?>" class="client-id-link"><?=htmlspecialchars($line['name'])?></a>
                      <span class="tier-pill standard"><?=htmlspecialchars($code)?></span><br>
                      <small style="color:var(--text-muted);"><?=htmlspecialchars($line['team'])?><?=!empty($line['remarks']) ? ' &bull; ' . htmlspecialchars($line['remarks']) : ''?></small>
                    </td>
                    <td class="num-col">
                      ₱<?=number_format((float)$line['daily_rate'], 2)?>/d<br>
                      <small style="color:var(--text-muted);">₱<?=number_format((float)$line['hourly_rate'], 2)?>/hr</small>
                    </td>
                    <td class="num-col">
                      <b><?=number_format((float)$line['days_worked'], 2)?>d</b>
                      <?php if ($missingDCount > 0 || $lwopDCount > 0): ?>
                        <br><small style="color:#b91c1c;"><?=$missingDCount > 0 ? "{$missingDCount}d missing" : ''?><?=$lwopDCount > 0 ? ($missingDCount > 0 ? ' · ' : '') . number_format($lwopDCount, 1) . 'd LWOP' : ''?></small>
                      <?php endif; ?>
                    </td>
                    <td class="num-col">+₱<?=number_format((float)$line['overtime_pay'] + (float)$line['holiday_pay'] + (float)($line['night_diff_pay'] ?? 0), 2)?> <br><small style="color:var(--text-muted);"><?=number_format((float)$line['ot_hours'], 1)?>h OT</small></td>
                    <td class="num-col" style="color:#6D28D9;font-weight:700;"><?=$allDynEarn > 0 ? '+₱'.number_format($allDynEarn, 2) : '₱0.00'?></td>
                    <td class="num-col" style="color:#dc2626;font-weight:700;">
                      <?=$absentDed > 0 ? '-₱'.number_format($absentDed, 2) : '₱0.00'?>
                      <?php if ($absentDed > 0): ?>
                        <br><small style="color:#991b1b;">Basic reduced</small>
                      <?php endif; ?>
                    </td>
                    <td class="num-col" style="color:#dc2626;font-weight:700;">
                      <?=$tardyDed > 0 ? '-₱'.number_format($tardyDed, 2) : '₱0.00'?>
                      <?php if ((int)($line['late_mins'] ?? 0) > 0): ?>
                        <br><small style="color:#991b1b;"><?=(int)$line['late_mins']?> mins late</small>
                      <?php endif; ?>
                    </td>
                    <td class="num-col" style="color:#991b1b;font-weight:800;">
                      -₱<?=number_format($totalAllLineDed, 2)?><br>
                      <small style="color:var(--text-muted);font-weight:500;">Stat/Tax/Loan: ₱<?=number_format($statTaxLoanDed, 2)?></small>
                    </td>
                    <td>
                      <button type="button" class="btn-primary" style="padding:5px 10px;font-size:11.5px;" onclick='openDtrModal(<?=json_encode($line)?>, "view-dtr-overtime")'>Edit DTR / Items</button>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
              <tfoot>
                <tr>
                  <td colspan="5">TOTAL DTR &amp; PAYROLL DEDUCTIONS (<?=count($activeRun['lines'])?> PERSONNEL)</td>
                  <td class="num-col" style="color:#dc2626;">-₱<?=number_format($sumAbsentDed, 2)?></td>
                  <td class="num-col" style="color:#dc2626;">-₱<?=number_format($sumTardyDed, 2)?></td>
                  <td class="num-col" style="color:#991b1b;font-size:13.5px;">-₱<?=number_format($sumAllDed, 2)?></td>
                  <td></td>
                </tr>
              </tfoot>
            </table>
          </div>
        </div>
      </section>

      <!-- ======================================================== -->
      <!-- VIEW: HRIS-LINKED COMPENSATION MASTER TABLE              -->
      <!-- ======================================================== -->
      <section class="view-section" id="view-compensation-matrix">
        <div class="greeting-bar">
          <div class="greeting-text">
            <h1>HRIS-Linked Employee Compensation &amp; Statutory Master Table</h1>
            <p>Personnel onboarding is managed in <b>KMC HRIS</b>. When a new employee is added in HRIS, they are automatically synced here and trigger a Payroll Team notification.</p>
          </div>
          <div style="display:flex; gap:10px;">
            <a href="../Human Resources Information System/index.php" class="btn-primary">👥 Manage Personnel in HRIS &rarr;</a>
          </div>
        </div>

        <div class="table-card">
          <div class="table-card-header">
            <span class="table-card-title">HRIS-Linked Personnel Compensation &amp; Statutory Table (<?=count($store['employees'])?> Personnel)</span>
            <span class="operational-status-badge">Linked to HRIS <code>employees</code> Table</span>
          </div>
          <div class="table-wrapper">
            <table class="enterprise-table">
              <thead>
                <tr>
                  <th>EMPLOYEE &amp; HRIS PROFILE</th>
                  <th>DEPARTMENT &amp; POSITION</th>
                  <th>HRIS &amp; TAX STATUS</th>
                  <th class="num-col">MONTHLY BASIC</th>
                  <th class="num-col">DAILY / HOURLY</th>
                  <th class="num-col">DE MINIMIS</th>
                  <th class="num-col">TAXABLE ALLOW.</th>
                  <th>BANK &amp; ACCOUNT NO.</th>
                  <th>GOVERNMENT IDS</th>
                  <th>ACTION</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($store['employees'] as $emp):
                  $hrisUrl = '../Human Resources Information System/index.php?emp_id=' . (int)($emp['hris_id'] ?? $emp['id'] ?? 1);
                ?>
                  <tr>
                    <td>
                      <a href="<?=htmlspecialchars($hrisUrl)?>" class="client-id-link"><?=htmlspecialchars($emp['name'])?></a><br>
                      <span class="tier-pill standard"><?=htmlspecialchars($emp['code'])?></span>
                      <small style="color:var(--text-muted);margin-left:4px;">Hired: <?=htmlspecialchars($emp['date_hired'] ?? '—')?></small>
                    </td>
                    <td>
                      <b><?=htmlspecialchars($emp['designation'])?></b><br>
                      <small style="color:var(--text-muted);"><?=htmlspecialchars($emp['team'])?></small>
                    </td>
                    <td>
                      <span class="health-pill <?=($emp['status'] ?? 'Regular') === 'Probationary' ? 'review' : 'healthy'?>"><?=htmlspecialchars($emp['status'] ?? 'Regular')?></span><br>
                      <small style="color:var(--text-muted);"><?=htmlspecialchars($emp['tax_status'] ?? 'Regular Taxable')?></small>
                    </td>
                    <td class="num-col"><b style="color:var(--text-dark);font-size:13.5px;">₱<?=number_format((float)$emp['monthly_basic'], 2)?></b></td>
                    <td class="num-col">
                      ₱<?=number_format((float)$emp['daily_rate'], 2)?>/day<br>
                      <small style="color:var(--text-muted);">₱<?=number_format((float)$emp['hourly_rate'], 2)?>/hr</small>
                    </td>
                    <td class="num-col" style="color:#15803d;font-weight:700;">₱<?=number_format((float)$emp['de_minimis'], 2)?>/mo</td>
                    <td class="num-col">₱<?=number_format((float)$emp['taxable_allowance'], 2)?>/mo</td>
                    <td>
                      <b><?=htmlspecialchars($emp['bank'])?></b><br>
                      <code style="font-size:11.5px;color:#1D4ED8;"><?=htmlspecialchars($emp['account_no'])?></code>
                    </td>
                    <td style="font-size:11px;color:var(--text-muted);line-height:1.35;">
                      TIN: <b><?=htmlspecialchars($emp['tin'] ?: 'Missing')?></b> &bull; SSS: <?=htmlspecialchars($emp['sss'] ?: 'Missing')?><br>
                      PHIC: <?=htmlspecialchars($emp['philhealth'] ?: 'Missing')?> &bull; HDMF: <?=htmlspecialchars($emp['pagibig'] ?: 'Missing')?>
                    </td>
                    <td>
                      <div style="display:flex; gap:6px;">
                        <button type="button" class="btn-primary" style="padding:5px 10px;font-size:11.5px;" onclick='openEditCompModal(<?=json_encode($emp)?>)'>Configure Pay</button>
                        <a href="<?=htmlspecialchars($hrisUrl)?>" class="btn-secondary" style="padding:5px 10px;font-size:11.5px;">HRIS 201</a>
                      </div>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>
      </section>

      <!-- ======================================================== -->
      <!-- VIEW: SSS / PAG-IBIG LOANS & CASH ADVANCES               -->
      <!-- ======================================================== -->
      <section class="view-section" id="view-loans-deductions">
        <div class="client-portfolio-header">
          <h1>SSS Salary Loans, Pag-IBIG MPL &amp; Company Cash Advances</h1>
          <p>Active employee loans are automatically deducted per cutoff and itemized on digital payslips.</p>
        </div>

        <div class="dashboard-grid-2col">
          <div class="table-card" style="margin-bottom:0;">
            <div class="table-card-header">
              <span class="table-card-title">Employee Loan &amp; Cash Advance Amortization Table</span>
            </div>
            <div class="table-wrapper">
              <table class="enterprise-table">
                <thead>
                  <tr>
                    <th>LOAN ID</th>
                    <th>EMPLOYEE</th>
                    <th>LOAN TYPE</th>
                    <th class="num-col">PRINCIPAL</th>
                    <th class="num-col">BALANCE</th>
                    <th class="num-col">PER-CUTOFF DED.</th>
                    <th>STATUS</th>
                    <th>ACTION</th>
                  </tr>
                </thead>
                <tbody>
                  <?php foreach ($store['loans'] as $ln): ?>
                    <tr>
                      <td><b><?=htmlspecialchars($ln['id'])?></b></td>
                      <td><b><?=htmlspecialchars($ln['emp_name'])?></b> <small style="color:var(--text-muted);">(<?=htmlspecialchars($ln['emp_code'])?>)</small></td>
                      <td><?=htmlspecialchars($ln['type'])?></td>
                      <td class="num-col">₱<?=number_format((float)$ln['principal'], 2)?></td>
                      <td class="num-col"><b>₱<?=number_format((float)$ln['balance'], 2)?></b></td>
                      <td class="num-col" style="color:#dc2626;font-weight:700;">-₱<?=number_format((float)$ln['cutoff_amortization'], 2)?></td>
                      <td><span class="health-pill <?=$ln['status']==='Active'?'review':'healthy'?>"><?=htmlspecialchars($ln['status'])?></span></td>
                      <td>
                        <form method="post" style="margin:0;">
                          <input type="hidden" name="payroll_action" value="toggle_loan">
                          <input type="hidden" name="loan_id" value="<?=htmlspecialchars($ln['id'])?>">
                          <button type="submit" class="btn-secondary" style="padding:4px 8px;font-size:11px;">
                            <?=$ln['status']==='Active' ? 'Mark Paid' : 'Reactivate'?>
                          </button>
                        </form>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          </div>

          <div class="card" style="padding:20px 22px;">
            <h3 style="font-size:15px;font-weight:800;color:var(--text-dark);margin-bottom:12px;">+ Enroll New SSS / Pag-IBIG Loan or Cash Advance</h3>
            <form method="post" style="display:flex;flex-direction:column;gap:12px;">
              <input type="hidden" name="payroll_action" value="add_loan">
              <div class="form-field">
                <label>Select Employee</label>
                <select name="emp_code" required>
                  <?php foreach ($store['employees'] as $e): ?>
                    <option value="<?=htmlspecialchars($e['code'])?>"><?=htmlspecialchars($e['name'])?> (<?=htmlspecialchars($e['code'])?> &mdash; <?=htmlspecialchars($e['team'])?>)</option>
                  <?php endforeach; ?>
                </select>
              </div>
              <div class="form-field">
                <label>Loan / Deduction Classification</label>
                <select name="loan_type" required>
                  <option value="SSS Salary Loan">SSS Salary Loan</option>
                  <option value="SSS Calamity Loan">SSS Calamity Loan</option>
                  <option value="Pag-IBIG Multi-Purpose Loan (MPL)">Pag-IBIG Multi-Purpose Loan (MPL)</option>
                  <option value="Pag-IBIG Calamity Loan">Pag-IBIG Calamity Loan</option>
                  <option value="Company Cash Advance (Vale)">Company Cash Advance (Vale)</option>
                </select>
              </div>
              <div class="form-grid-2col">
                <div class="form-field">
                  <label>Total Loan Principal (₱)</label>
                  <input type="number" step="0.01" name="principal" value="12000" required>
                </div>
                <div class="form-field">
                  <label>Per-Cutoff Amortization (₱)</label>
                  <input type="number" step="0.01" name="cutoff_amortization" value="500" required>
                </div>
              </div>
              <button type="submit" class="btn-primary" style="justify-content:center;margin-top:4px;">Save Loan &amp; Update Payroll Run</button>
            </form>
          </div>
        </div>
      </section>

      <!-- ======================================================== -->
      <!-- VIEW: DIGITAL PAYSLIPS & INTERACTIVE PREVIEW             -->
      <!-- ======================================================== -->
      <section class="view-section" id="view-digital-payslips">
        <div class="greeting-bar">
          <div class="greeting-text">
            <h1>Digital Payslip Generator &amp; PDF Advice</h1>
            <p>Inspect, print, or batch-export official payslips including dynamic pay items (e.g. Shared Profit) for any employee.</p>
          </div>
          <div style="display:flex; gap:10px; align-items:center; flex-wrap:wrap;">
            <form method="get" style="display:flex; gap:8px; align-items:center;">
              <input type="hidden" name="view" value="view-digital-payslips">
              <input type="hidden" name="period" value="<?=htmlspecialchars($activePeriod)?>">
              <select name="slip_emp" onchange="this.form.submit()" style="padding:8px 12px; border:1px solid var(--border); border-radius:6px; font-size:13px; font-weight:700;">
                <?php foreach ($store['employees'] as $e): ?>
                  <option value="<?=htmlspecialchars($e['code'])?>" <?=$e['code'] === $previewEmpCode ? 'selected' : ''?>>
                    <?=htmlspecialchars($e['name'])?> (<?=htmlspecialchars($e['code'])?> &bull; <?=htmlspecialchars($e['designation'])?>)
                  </option>
                <?php endforeach; ?>
              </select>
            </form>
            <a href="payslip_print.php?period=<?=urlencode($activePeriod)?>&amp;emp=<?=urlencode($previewEmpCode)?>" target="_blank" class="btn-primary">🖨️ Open Printable PDF Payslip</a>
            <a href="payslip_print.php?period=<?=urlencode($activePeriod)?>&amp;batch=1" target="_blank" class="btn-secondary">📚 Print All Payslips</a>
          </div>
        </div>

        <div class="payslip-paper">
          <div class="payslip-header">
            <div>
              <div style="font-size:17px;font-weight:900;color:#0B132B;"><?=htmlspecialchars($company['name'])?></div>
              <div style="font-size:12px;color:var(--text-muted);margin-top:2px;">TIN: <?=htmlspecialchars($company['tin'])?> &bull; RDO: <?=htmlspecialchars($company['rdo_code'])?></div>
              <span class="tier-pill enterprise" style="background:#1D4ED8;color:#fff;margin-top:6px;">OFFICIAL DIGITAL PAYSLIP &mdash; <?=htmlspecialchars($activeRun['label'])?></span>
            </div>
            <div style="text-align:right;">
              <div style="font-size:13px;font-weight:800;color:var(--text-dark);">Pay Date: <?=htmlspecialchars($activeRun['pay_date'])?></div>
              <div style="font-size:12px;color:#15803d;font-weight:700;margin-top:2px;">Status: <?=htmlspecialchars($previewLine['line_status'])?></div>
            </div>
          </div>

          <div class="payslip-meta-grid">
            <div class="detail-item"><label>Employee Name</label><span><?=htmlspecialchars($previewLine['name'])?> (<?=htmlspecialchars($previewEmpCode)?>)</span></div>
            <div class="detail-item"><label>Department / Team</label><span><?=htmlspecialchars($previewLine['team'])?></span></div>
            <div class="detail-item"><label>Designation</label><span><?=htmlspecialchars($previewLine['designation'])?></span></div>
            <div class="detail-item"><label>Bank &amp; Account</label><span><?=htmlspecialchars($previewLine['bank'])?> &bull; <?=htmlspecialchars($previewLine['account_no'])?></span></div>
            <div class="detail-item"><label>Monthly Basic Salary</label><span>₱<?=number_format((float)$previewLine['monthly_basic'], 2)?></span></div>
            <div class="detail-item"><label>TIN / SSS No.</label><span><?=htmlspecialchars($previewEmpInfo['tin'] ?? '—')?> / <?=htmlspecialchars($previewEmpInfo['sss'] ?? '—')?></span></div>
            <div class="detail-item"><label>PhilHealth / Pag-IBIG</label><span><?=htmlspecialchars($previewEmpInfo['philhealth'] ?? '—')?> / <?=htmlspecialchars($previewEmpInfo['pagibig'] ?? '—')?></span></div>
            <div class="detail-item"><label>Rendered Attendance</label><span><?=number_format((float)$previewLine['days_worked'], 1)?> days (<?=number_format((float)$previewLine['ot_hours'], 1)?>h OT)</span></div>
          </div>

          <div class="payslip-2col">
            <div class="payslip-box">
              <div class="payslip-box-title">Earnings, Dynamic Pay &amp; Allowances</div>
              <?php
                $prevFullSemi = round(((float)($previewLine['monthly_basic'] ?? 0)) / 2.0, 2);
                $prevActualSemi = (float)($previewLine['semi_basic'] ?? 0);
                $prevAbsentDed = max(0.0, round($prevFullSemi - $prevActualSemi, 2));
                $prevDisplayBasic = $prevAbsentDed > 0.01 ? $prevFullSemi : $prevActualSemi;
                $prevAbsentNote = !empty($previewLine['remarks']) ? (string)$previewLine['remarks'] : (number_format((float)$previewLine['days_worked'], 2) . ' days rendered');
              ?>
              <div class="payslip-line"><span>Basic Pay (<?=htmlspecialchars($company['pay_frequency'] ?? 'Semi-Monthly')?>)</span><b>₱<?=number_format($prevDisplayBasic, 2)?></b></div>
              <?php if ($prevAbsentDed > 0.01): ?>
                <div class="payslip-line"><span>Less: Absent / Missing DTR / LWOP <small style="color:var(--text-muted);">(<?=htmlspecialchars($prevAbsentNote)?>)</small></span><b style="color:#dc2626;">(₱<?=number_format($prevAbsentDed, 2)?>)</b></div>
              <?php endif; ?>
              <div class="payslip-line"><span>Overtime Pay (<?=number_format((float)$previewLine['ot_hours'], 1)?> hrs)</span><b>₱<?=number_format((float)$previewLine['overtime_pay'], 2)?></b></div>
              <div class="payslip-line"><span>Holiday &amp; Night Differential Pay</span><b>₱<?=number_format((float)$previewLine['holiday_pay'] + (float)($previewLine['night_diff_pay'] ?? 0), 2)?></b></div>
              <div class="payslip-line"><span>Taxable Role Allowance</span><b>₱<?=number_format((float)$previewLine['taxable_allowance'], 2)?></b></div>
              <div class="payslip-line"><span>De Minimis Benefits (Non-Taxable)</span><b>₱<?=number_format((float)$previewLine['de_minimis'], 2)?></b></div>
              <?php foreach ($customItems as $aci):
                if ($aci['category'] === 'deduction') continue;
                $cVal = (float)($previewLine['dynamic_items'][$aci['code']] ?? 0.0);
                if ($cVal <= 0) continue;
              ?>
                <div class="payslip-line">
                  <span><?=htmlspecialchars($aci['name'])?> <?=$aci['category']==='earning_nontaxable' ? '(Exempt)' : ''?></span>
                  <b style="color:#6D28D9;">+₱<?=number_format($cVal, 2)?></b>
                </div>
              <?php endforeach; ?>
              <div class="payslip-line"><span>Less: Tardiness (<?=(int)$previewLine['late_mins']?> mins)</span><b style="color:#dc2626;">(₱<?=number_format((float)$previewLine['tardiness_ded'], 2)?>)</b></div>
              <div class="payslip-line" style="background:#f8fafc;font-weight:800;"><span>TOTAL GROSS EARNINGS</span><span>₱<?=number_format((float)$previewLine['gross_pay'], 2)?></span></div>
            </div>

            <div class="payslip-box">
              <div class="payslip-box-title" style="background:#7f1d1d;">Statutory, Tax &amp; Loan Deductions</div>
              <div class="payslip-line"><span>SSS Employee Share</span><b>₱<?=number_format((float)$previewLine['sss_ee'], 2)?></b></div>
              <div class="payslip-line"><span>PhilHealth Employee Share</span><b>₱<?=number_format((float)$previewLine['phic_ee'], 2)?></b></div>
              <div class="payslip-line"><span>Pag-IBIG (HDMF) Employee Share</span><b>₱<?=number_format((float)$previewLine['hdmf_ee'], 2)?></b></div>
              <div class="payslip-line"><span>BIR Withholding Tax (TRAIN Law)</span><b>₱<?=number_format((float)$previewLine['bir_wht'], 2)?></b></div>
              <div class="payslip-line"><span>Loans &amp; Cash Advance Amortization</span><b>₱<?=number_format((float)$previewLine['loan_ded'], 2)?></b></div>
              <?php foreach ($customItems as $aci):
                if ($aci['category'] !== 'deduction') continue;
                $cVal = (float)($previewLine['dynamic_items'][$aci['code']] ?? 0.0);
                if ($cVal <= 0) continue;
              ?>
                <div class="payslip-line">
                  <span><?=htmlspecialchars($aci['name'])?></span>
                  <b style="color:#dc2626;">-₱<?=number_format($cVal, 2)?></b>
                </div>
              <?php endforeach; ?>
              <div class="payslip-line"><span>Taxable Compensation Basis</span><span style="color:var(--text-muted);">₱<?=number_format((float)$previewLine['taxable_income'], 2)?></span></div>
              <div class="payslip-line" style="background:#f8fafc;font-weight:800;color:#dc2626;"><span>TOTAL DEDUCTIONS</span><span>-₱<?=number_format((float)$previewLine['total_deductions'], 2)?></span></div>
            </div>
          </div>

          <div class="payslip-net-banner">
            <div>
              <div style="font-size:11px;color:#94a3b8;text-transform:uppercase;font-weight:700;">NET TAKE-HOME PAY CREDITED TO <?=htmlspecialchars($previewLine['bank'])?> (<?=htmlspecialchars($previewLine['account_no'])?>)</div>
              <div style="font-size:12px;color:#fbbf24;margin-top:3px;">Employer Counterpart: SSS ER+EC ₱<?=number_format((float)$previewLine['sss_er']+(float)$previewLine['sss_ec'],2)?> &bull; PhilHealth ER ₱<?=number_format((float)$previewLine['phic_er'],2)?> &bull; Pag-IBIG ER ₱<?=number_format((float)$previewLine['hdmf_er'],2)?></div>
            </div>
            <div style="font-size:26px;font-weight:900;color:#4ade80;">₱<?=number_format((float)$previewLine['net_pay'], 2)?></div>
          </div>
        </div>
      </section>

      <!-- ======================================================== -->
      <!-- VIEW: 13TH MONTH PAY (PD 851) & BONUSES                  -->
      <!-- ======================================================== -->
      <section class="view-section" id="view-thirteenth-month">
        <div class="client-portfolio-header">
          <h1>Mandatory 13th Month Pay (PD 851) &amp; ₱90,000 BIR Tax-Exempt Ceiling</h1>
          <p>Automatic computation of full-year basic salary earned divided by 12, tracking non-taxable vs. taxable portions under the TRAIN Law.</p>
        </div>

        <div class="table-card">
          <div class="table-card-header">
            <span class="table-card-title">13th Month Pay Accrual &amp; Release Table</span>
            <span class="operational-status-badge">PD 851 Statutory Deadline: On or before December 24</span>
          </div>
          <div class="table-wrapper">
            <table class="enterprise-table">
              <thead>
                <tr>
                  <th>EMPLOYEE &amp; HRIS LINK</th>
                  <th>DEPARTMENT &amp; DESIGNATION</th>
                  <th class="num-col">MONTHLY BASIC</th>
                  <th class="num-col">MONTHS RENDERED</th>
                  <th class="num-col">TOTAL BASIC EARNED (YTD)</th>
                  <th class="num-col">13TH MONTH PAY</th>
                  <th class="num-col">TAX-EXEMPT (≤ ₱90K)</th>
                  <th class="num-col">TAXABLE EXCESS</th>
                  <th>PAYOUT STATUS</th>
                </tr>
              </thead>
              <tbody>
                <?php
                $tot13th = 0.0;
                $totExempt13 = 0.0;
                $totTax13 = 0.0;
                $curYear = (int)date('Y');
                $curMonth = (int)date('n');
                foreach ($store['employees'] as $emp):
                  $mBasic = (float)$emp['monthly_basic'];
                  // PAY-G6: Pro-rata PD 851 months rendered based on date_hired
                  $hireStr = (string)($emp['date_hired'] ?? '');
                  $hireTs  = $hireStr !== '' ? strtotime($hireStr) : false;
                  if ($hireTs !== false && (int)date('Y', $hireTs) === $curYear) {
                      $hireMonth = (int)date('n', $hireTs);
                      $months = max(1, min(12, (12 - $hireMonth) + 1));
                  } elseif ($hireTs !== false && (int)date('Y', $hireTs) > $curYear) {
                      $months = 0;
                  } else {
                      $months = 12;
                  }
                  $ytdBasic = $mBasic * $months;
                  $thirteenth = round($ytdBasic / 12.0, 2);
                  $exempt13 = min(90000.0, $thirteenth);
                  $taxable13 = max(0.0, $thirteenth - 90000.0);
                  $tot13th += $thirteenth;
                  $totExempt13 += $exempt13;
                  $totTax13 += $taxable13;
                  $hrisUrl = '../Human Resources Information System/index.php?emp_id=' . (int)($emp['hris_id'] ?? $emp['id'] ?? 1);
                ?>
                  <tr>
                    <td><a href="<?=htmlspecialchars($hrisUrl)?>" class="client-id-link"><?=htmlspecialchars($emp['name'])?></a> <span class="tier-pill standard"><?=htmlspecialchars($emp['code'])?></span></td>
                    <td><?=htmlspecialchars($emp['designation'])?> &bull; <small style="color:var(--text-muted);"><?=htmlspecialchars($emp['team'])?></small></td>
                    <td class="num-col">₱<?=number_format($mBasic, 2)?></td>
                    <td class="num-col"><?=$months?> mos<?=$months < 12 ? ' <small style="color:#d97706;">(Pro-Rata)</small>' : ''?></td>
                    <td class="num-col">₱<?=number_format($ytdBasic, 2)?></td>
                    <td class="num-col"><b style="color:#1D4ED8;">₱<?=number_format($thirteenth, 2)?></b></td>
                    <td class="num-col" style="color:#15803d;font-weight:700;">₱<?=number_format($exempt13, 2)?></td>
                    <td class="num-col"><?=$taxable13 > 0 ? '₱'.number_format($taxable13, 2) : '₱0.00 (Exempt)'?></td>
                    <td><span class="health-pill healthy">Accrued &bull; Ready for Release</span></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
              <tfoot>
                <tr>
                  <td colspan="5">TOTAL 13TH MONTH PAY LIABILITY (PD 851 PRO-RATA)</td>
                  <td class="num-col" style="color:#15803d;font-size:14px;">₱<?=number_format($tot13th, 2)?></td>
                  <td class="num-col">₱<?=number_format($totExempt13, 2)?></td>
                  <td class="num-col">₱<?=number_format($totTax13, 2)?></td>
                  <td><?=$totTax13 > 0 ? 'Partial Taxable' : '100% Tax-Exempt'?></td>
                </tr>
              </tfoot>
            </table>
          </div>
        </div>

        <!-- PAY-G7: Final Pay / Separation Pay Calculator for Resigned / Terminated / Inactive Staff -->
        <?php
        $separatedStaff = array_values(array_filter($store['employees'], fn($e) => in_array($e['status'] ?? 'Regular', ['Inactive', 'Resigned', 'Terminated'], true)));
        ?>
        <div class="table-card" style="margin-top:18px;">
          <div class="table-card-header">
            <span class="table-card-title">Final Pay &amp; Separation Clearance Calculator (Offboarded Staff)</span>
            <span class="operational-status-badge">Pro-Rata 13th Month &minus; Remaining Loan Balances</span>
          </div>
          <div class="table-wrapper">
            <table class="enterprise-table">
              <thead>
                <tr>
                  <th>Employee</th>
                  <th>Status</th>
                  <th class="num-col">Monthly Basic</th>
                  <th class="num-col">Pro-Rata 13th Month</th>
                  <th class="num-col">Remaining Loans Offset</th>
                  <th class="num-col">Estimated Net Final Pay</th>
                </tr>
              </thead>
              <tbody>
                <?php if (empty($separatedStaff)): ?>
                  <tr><td colspan="6" style="text-align:center;padding:20px;color:var(--text-muted);">No resigned, terminated, or inactive employees currently pending Final Pay computation.</td></tr>
                <?php else: foreach ($separatedStaff as $sep):
                  $sepBasic = (float)$sep['monthly_basic'];
                  $sep13 = round(($sepBasic * max(1, (int)date('n'))) / 12.0, 2);
                  $sepLoanBal = 0.0;
                  foreach ($store['loans'] as $ln) {
                      if (($ln['emp_code'] ?? '') === $sep['code'] && ($ln['status'] ?? '') === 'Active') {
                          $sepLoanBal += (float)($ln['balance'] ?? 0.0);
                      }
                  }
                  $estFinal = max(0.0, round($sep13 - $sepLoanBal, 2));
                ?>
                  <tr>
                    <td><b><?=htmlspecialchars($sep['name'])?></b> <span class="tier-pill standard"><?=htmlspecialchars($sep['code'])?></span></td>
                    <td><span class="health-pill review"><?=htmlspecialchars($sep['status'])?></span></td>
                    <td class="num-col">₱<?=number_format($sepBasic, 2)?></td>
                    <td class="num-col">₱<?=number_format($sep13, 2)?></td>
                    <td class="num-col" style="color:#dc2626;">-₱<?=number_format($sepLoanBal, 2)?></td>
                    <td class="num-col"><b style="color:#15803d;">₱<?=number_format($estFinal, 2)?></b></td>
                  </tr>
                <?php endforeach; endif; ?>
              </tbody>
            </table>
          </div>
        </div>
      </section>

      <!-- ======================================================== -->
      <!-- VIEW: BANK PAYROLL ADVICE & DISBURSEMENT                 -->
      <!-- ======================================================== -->
      <section class="view-section" id="view-bank-disbursement">
        <div class="greeting-bar">
          <div class="greeting-text">
            <h1>Bank Payroll Advice &amp; Disbursement</h1>
            <p>Generate bank batch credit files (BDO Unibank, BPI, UnionBank, Metrobank, GCash/Bayad Center) and record official company payroll disbursements.</p>
          </div>
          <div style="display:flex; gap:10px; flex-wrap:wrap;">
            <a href="bir_payroll_form.php?period=<?=urlencode($activePeriod)?>&amp;export_bank=1" class="btn-secondary">⬇️ Download Bank Advice (.CSV)</a>
            <a href="bir_payroll_form.php?period=<?=urlencode($activePeriod)?>&amp;export_jv=1" class="btn-secondary">📒 Export Accounting JV (.CSV)</a>
            <?php if (($activeRun['status'] ?? '') === 'Disbursed'): ?>
              <button type="button" class="btn-secondary" disabled style="opacity:0.7;cursor:not-allowed;">🔒 Cutoff Disbursed &amp; Locked</button>
            <?php else: ?>
              <form method="post" style="margin:0;">
                <input type="hidden" name="payroll_action" value="disburse_payroll_run">
                <input type="hidden" name="active_period" value="<?=htmlspecialchars($activePeriod)?>">
                <button type="submit" class="btn-primary" style="background:#15803d;">
                  ✓ Confirm Bank Disbursement for Cutoff
                </button>
              </form>
            <?php endif; ?>
          </div>
        </div>

        <?php
        $bankSummary = [];
        foreach ($activeRun['lines'] as $l) {
            $bName = $l['bank'];
            if (!isset($bankSummary[$bName])) {
                $bankSummary[$bName] = ['count' => 0, 'net' => 0.0];
            }
            $bankSummary[$bName]['count']++;
            $bankSummary[$bName]['net'] += (float)$l['net_pay'];
        }
        ?>
        <div class="stats-4col-row">
          <?php foreach ($bankSummary as $bName => $bData): ?>
            <div class="card stat-metric-card">
              <span class="stat-metric-label"><?=htmlspecialchars(strtoupper($bName))?> BATCH</span>
              <span class="stat-metric-value" style="color:#1D4ED8;">₱<?=number_format($bData['net'], 2)?></span>
              <span class="stat-metric-subtext"><?=$bData['count']?> Employee Account(s)</span>
            </div>
          <?php endforeach; ?>
          <div class="card stat-metric-card" style="background:#f0fdf4;border-color:#bbf7d0;">
            <span class="stat-metric-label" style="color:#15803d;">TOTAL BANK FUNDING REQUIRED</span>
            <span class="stat-metric-value" style="color:#15803d;">₱<?=number_format($totals['net_pay'], 2)?></span>
            <span class="stat-metric-subtext">Cutoff: <?=htmlspecialchars($activeRun['label'])?></span>
          </div>
        </div>

        <div class="table-card">
          <div class="table-card-header">
            <span class="table-card-title">Completed Payroll Disbursement Batch History Table</span>
          </div>
          <div class="table-wrapper">
            <table class="enterprise-table">
              <thead>
                <tr>
                  <th>BATCH ID</th>
                  <th>PAYROLL CUTOFF PERIOD</th>
                  <th>DISBURSEMENT CHANNELS</th>
                  <th class="num-col">HEADCOUNT</th>
                  <th class="num-col">TOTAL NET CREDITED</th>
                  <th>PREPARED BY</th>
                  <th>APPROVED BY</th>
                  <th>TIMESTAMP</th>
                  <th>STATUS</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($store['disbursement_logs'] as $dLog): ?>
                  <tr>
                    <td><b><?=htmlspecialchars($dLog['batch_id'])?></b></td>
                    <td><b><?=htmlspecialchars($dLog['period'])?></b></td>
                    <td><?=htmlspecialchars($dLog['bank'])?></td>
                    <td class="num-col"><?=(int)$dLog['headcount']?></td>
                    <td class="num-col"><b style="color:#15803d;">₱<?=number_format((float)$dLog['total_net'], 2)?></b></td>
                    <td><?=htmlspecialchars($dLog['prepared_by'])?></td>
                    <td><?=htmlspecialchars($dLog['approved_by'])?></td>
                    <td><small style="color:var(--text-muted);"><?=htmlspecialchars($dLog['timestamp'] ?? '')?></small></td>
                    <td><span class="health-pill healthy"><?=htmlspecialchars($dLog['status'])?></span></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>
      </section>

      <!-- ======================================================== -->
      <!-- VIEW: SSS, PHILHEALTH & PAG-IBIG REMITTANCE SCHEDULES    -->
      <!-- ======================================================== -->
      <section class="view-section" id="view-statutory-remittance">
        <div class="greeting-bar">
          <div class="greeting-text">
            <h1>SSS (R-3), PhilHealth (RF-1) &amp; Pag-IBIG (MCRF) Monthly Remittance</h1>
            <p>Full monthly statutory schedule combining Employee Share (EE), Employer Share (ER), and SSS Employees' Compensation (EC).</p>
          </div>
          <div>
            <a href="bir_payroll_form.php?period=<?=urlencode($activePeriod)?>&amp;export_statutory=1" class="btn-primary">⬇️ Export Monthly Statutory Schedule (.CSV)</a>
          </div>
        </div>

        <div class="stats-4col-row">
          <div class="card stat-metric-card">
            <span class="stat-metric-label">SSS MONTHLY REMITTANCE (EE+ER+EC)</span>
            <span class="stat-metric-value">₱<?=number_format(($totals['sss_ee'] + $totals['sss_er'] + $totals['sss_ec']) * 2, 2)?></span>
            <span class="stat-metric-subtext">EE: ₱<?=number_format($totals['sss_ee']*2,2)?> &bull; ER+EC: ₱<?=number_format(($totals['sss_er']+$totals['sss_ec'])*2,2)?></span>
          </div>
          <div class="card stat-metric-card">
            <span class="stat-metric-label">PHILHEALTH MONTHLY PREMIUM</span>
            <span class="stat-metric-value">₱<?=number_format(($totals['phic_ee'] + $totals['phic_er']) * 2, 2)?></span>
            <span class="stat-metric-subtext">EE: ₱<?=number_format($totals['phic_ee']*2,2)?> &bull; ER: ₱<?=number_format($totals['phic_er']*2,2)?></span>
          </div>
          <div class="card stat-metric-card">
            <span class="stat-metric-label">PAG-IBIG HDMF MONTHLY (EE+ER)</span>
            <span class="stat-metric-value">₱<?=number_format(($totals['hdmf_ee'] + $totals['hdmf_er']) * 2, 2)?></span>
            <span class="stat-metric-subtext">EE: ₱<?=number_format($totals['hdmf_ee']*2,2)?> &bull; ER: ₱<?=number_format($totals['hdmf_er']*2,2)?></span>
          </div>
          <div class="card stat-metric-card" style="background:#fffbeb;border-color:#fde68a;">
            <span class="stat-metric-label" style="color:#b45309;">TOTAL MONTHLY STATUTORY DUE</span>
            <span class="stat-metric-value" style="color:#b45309;">₱<?=number_format(($totals['mandatory_ee'] + $totals['mandatory_er']) * 2, 2)?></span>
            <span class="stat-metric-subtext">Combined SSS + PhilHealth + Pag-IBIG</span>
          </div>
        </div>

        <div class="table-card">
          <div class="table-card-header">
            <span class="table-card-title">Monthly Statutory Contribution Breakdown Table (2x Semi-Monthly Cutoff Shares)</span>
          </div>
          <div class="table-wrapper">
            <table class="enterprise-table">
              <thead>
                <tr>
                  <th>EMPLOYEE &amp; HRIS LINK</th>
                  <th>GOVT NUMBERS</th>
                  <th class="num-col">MONTHLY BASIC</th>
                  <th class="num-col">SSS EE</th>
                  <th class="num-col">SSS ER + EC</th>
                  <th class="num-col">PHIC EE</th>
                  <th class="num-col">PHIC ER</th>
                  <th class="num-col">HDMF EE</th>
                  <th class="num-col">HDMF ER</th>
                  <th class="num-col">TOTAL REMITTANCE</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($activeRun['lines'] as $code => $l):
                  $eInfo = $empMap[$code] ?? [];
                  $mSssEE = (float)$l['sss_ee'] * 2;
                  $mSssER = ((float)$l['sss_er'] + (float)$l['sss_ec']) * 2;
                  $mPhEE  = (float)$l['phic_ee'] * 2;
                  $mPhER  = (float)$l['phic_er'] * 2;
                  $mHdEE  = (float)$l['hdmf_ee'] * 2;
                  $mHdER  = (float)$l['hdmf_er'] * 2;
                  $mTot   = $mSssEE + $mSssER + $mPhEE + $mPhER + $mHdEE + $mHdER;
                  $hrisUrl = '../Human Resources Information System/index.php?emp_id=' . (int)($l['hris_id'] ?? 1);
                ?>
                  <tr>
                    <td><a href="<?=htmlspecialchars($hrisUrl)?>" class="client-id-link"><?=htmlspecialchars($l['name'])?></a> <span class="tier-pill standard"><?=htmlspecialchars($code)?></span></td>
                    <td style="font-size:11px;color:var(--text-muted);">
                      SSS: <?=htmlspecialchars($eInfo['sss'] ?? '')?><br>
                      PHIC: <?=htmlspecialchars($eInfo['philhealth'] ?? '')?> &bull; HDMF: <?=htmlspecialchars($eInfo['pagibig'] ?? '')?>
                    </td>
                    <td class="num-col">₱<?=number_format((float)$l['monthly_basic'], 2)?></td>
                    <td class="num-col">₱<?=number_format($mSssEE, 2)?></td>
                    <td class="num-col">₱<?=number_format($mSssER, 2)?></td>
                    <td class="num-col">₱<?=number_format($mPhEE, 2)?></td>
                    <td class="num-col">₱<?=number_format($mPhER, 2)?></td>
                    <td class="num-col">₱<?=number_format($mHdEE, 2)?></td>
                    <td class="num-col">₱<?=number_format($mHdER, 2)?></td>
                    <td class="num-col"><b>₱<?=number_format($mTot, 2)?></b></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>
      </section>

      <!-- ======================================================== -->
      <!-- VIEW: BIR FORM 1601-C, ALPHALIST & FORM 2316             -->
      <!-- ======================================================== -->
      <section class="view-section" id="view-bir-payroll-tax">
        <div class="greeting-bar">
          <div class="greeting-text">
            <h1>BIR Form 1601-C, Alphalist (.DAT) &amp; Certificate Form 2316</h1>
            <p>Philippine Bureau of Internal Revenue compensation withholding tax returns and annual employee tax certificates.</p>
          </div>
          <div style="display:flex; gap:10px; flex-wrap:wrap;">
            <a href="bir_payroll_form.php?period=<?=urlencode($activePeriod)?>&amp;form=1601C" target="_blank" class="btn-primary">🏛️ Open Official BIR Form 1601-C</a>
            <a href="bir_payroll_form.php?period=<?=urlencode($activePeriod)?>&amp;form=1601C&amp;export_dat=1" class="btn-secondary">⬇️ Export BIR Alphalist (.DAT)</a>
          </div>
        </div>

        <div class="table-card">
          <div class="table-card-header">
            <span class="table-card-title">Employee Withholding Tax Alphalist &amp; Individual BIR Form 2316 Generator Table</span>
            <span class="operational-status-badge">TRAIN Law Graduated Tax Schedule Verified</span>
          </div>
          <div class="table-wrapper">
            <table class="enterprise-table">
              <thead>
                <tr>
                  <th>EMPLOYEE &amp; HRIS LINK</th>
                  <th>BIR TIN</th>
                  <th class="num-col">GROSS PAY (CUTOFF)</th>
                  <th class="num-col">NON-TAXABLE / EXEMPT</th>
                  <th class="num-col">STATUTORY EXCLUSIONS</th>
                  <th class="num-col">NET TAXABLE INCOME</th>
                  <th class="num-col">WITHHOLDING TAX (1601-C)</th>
                  <th>BIR FORM 2316</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($activeRun['lines'] as $code => $l):
                  $eInfo = $empMap[$code] ?? [];
                  $hrisUrl = '../Human Resources Information System/index.php?emp_id=' . (int)($l['hris_id'] ?? 1);
                  $nonTaxTotal = (float)$l['de_minimis'] + (float)($l['dynamic_nontaxable_total'] ?? 0);
                ?>
                  <tr>
                    <td><a href="<?=htmlspecialchars($hrisUrl)?>" class="client-id-link"><?=htmlspecialchars($l['name'])?></a> <span class="tier-pill standard"><?=htmlspecialchars($code)?></span></td>
                    <td><code><?=htmlspecialchars($eInfo['tin'] ?? '—')?></code></td>
                    <td class="num-col">₱<?=number_format((float)$l['gross_pay'], 2)?></td>
                    <td class="num-col" style="color:#15803d;">₱<?=number_format($nonTaxTotal, 2)?></td>
                    <td class="num-col">₱<?=number_format((float)$l['mandatory_ee'], 2)?></td>
                    <td class="num-col"><b>₱<?=number_format((float)$l['taxable_income'], 2)?></b></td>
                    <td class="num-col" style="color:#dc2626;font-weight:800;">₱<?=number_format((float)$l['bir_wht'], 2)?></td>
                    <td>
                      <a href="bir_payroll_form.php?period=<?=urlencode($activePeriod)?>&amp;form=2316&amp;emp=<?=urlencode($code)?>" target="_blank" class="btn-secondary" style="padding:4px 10px;font-size:11.5px;">📄 Form 2316</a>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>
      </section>

      <!-- ======================================================== -->
      <!-- VIEW: MULTI-COMPANY GENERIC SETTINGS & DATABASE TABLES   -->
      <!-- ======================================================== -->
      <section class="view-section" id="view-company-settings">
        <div class="client-portfolio-header">
          <h1>Generic Multi-Company Configuration, Statutory Multipliers &amp; HRIS Database Tables</h1>
          <p>Designed to work seamlessly for <b>K.M. Castillo</b> or <b>any company / client organization</b>. Load a company preset or customize every payroll rule below.</p>
        </div>

        <!-- Generic Company Preset Switcher Bar -->
        <div class="card" style="padding:16px 20px; margin-bottom:20px; display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:12px;">
          <div>
            <b style="font-size:14px; color:var(--text-dark);">🏢 Quick Generic Company Profile Presets</b>
            <p style="font-size:12px; color:var(--text-muted);">Click any preset to populate the company configuration form below for multi-company payroll management.</p>
          </div>
          <div style="display:flex; gap:8px; flex-wrap:wrap;">
            <button type="button" class="btn-secondary" onclick='applyCompanyPreset(<?=json_encode([
              "name"=>"K.M. CASTILLO TAX AND ACCOUNTING SERVICES",
              "subtitle"=>"HRIS-Linked Enterprise Payroll",
              "tin"=>"009-884-219-000",
              "rdo"=>"043 - Pasig / Metro Manila",
              "address"=>"262 General Luna, Malabon City, Metro Manila",
              "bank"=>"BDO Unibank — Corporate Payroll Account #0045-8800-0001",
              "sig_prep"=>"Ace & Kayla (Payroll & Disbursement Team)",
              "sig_app"=>"Kenneth Castillo / Monica Castillo (Management)"
            ])?>)'>K.M. Castillo (Default)</button>
            <button type="button" class="btn-secondary" onclick='applyCompanyPreset(<?=json_encode([
              "name"=>"SUN MARU ENTERPRISE INC.",
              "subtitle"=>"Multi-Branch Retail & POS Payroll",
              "tin"=>"008-412-990-000",
              "rdo"=>"024 - Valenzuela / Metro Manila",
              "address"=>"MacArthur Highway, Valenzuela City, Metro Manila",
              "bank"=>"BPI Corporate Payroll — Account #3089-9900-12",
              "sig_prep"=>"HR & Payroll Officer",
              "sig_app"=>"General Manager / President"
            ])?>)'>Sun Maru Enterprise</button>
            <button type="button" class="btn-secondary" onclick='applyCompanyPreset(<?=json_encode([
              "name"=>"MARPE LOGISTICS CORP.",
              "subtitle"=>"Fleet & Operations Payroll",
              "tin"=>"010-553-218-000",
              "rdo"=>"041 - Mandaluyong City",
              "address"=>"Shaw Boulevard, Mandaluyong City, Metro Manila",
              "bank"=>"UnionBank Corporate Payroll — Account #1094-8800-4411",
              "sig_prep"=>"Payroll Specialist",
              "sig_app"=>"Operations Director"
            ])?>)'>Marpe Logistics Corp</button>
          </div>
        </div>

        <div class="dashboard-grid-2col">
          <div class="card" style="padding:22px 24px;">
            <h3 style="font-size:15.5px;font-weight:800;color:var(--text-dark);margin-bottom:14px;">Generic Company Profile, Signatories &amp; Statutory Multipliers</h3>
            <form method="post" style="display:flex;flex-direction:column;gap:14px;">
              <input type="hidden" name="payroll_action" value="update_company_settings">
              <input type="hidden" name="active_period" value="<?=htmlspecialchars($activePeriod)?>">
              <div class="form-grid-2col">
                <div class="form-field">
                  <label>Registered Company Name</label>
                  <input name="company_name" id="set_company_name" value="<?=htmlspecialchars($company['name'])?>" required>
                </div>
                <div class="form-field">
                  <label>System Brand Subtitle</label>
                  <input name="brand_subtitle" id="set_brand_subtitle" value="<?=htmlspecialchars($company['brand_subtitle'] ?? 'HRIS-Linked Enterprise Payroll')?>" required>
                </div>
              </div>
              <div class="form-grid-3col">
                <div class="form-field">
                  <label>Pay Frequency</label>
                  <select name="pay_frequency">
                    <?php foreach (['Semi-Monthly', 'Monthly', 'Bi-Weekly', 'Weekly'] as $pf): ?>
                      <option value="<?=$pf?>" <?=($company['pay_frequency'] ?? 'Semi-Monthly')===$pf?'selected':''?>><?=$pf?></option>
                    <?php endforeach; ?>
                  </select>
                </div>
                <div class="form-field"><label>Employer BIR TIN</label><input name="tin" id="set_tin" value="<?=htmlspecialchars($company['tin'])?>" required></div>
                <div class="form-field"><label>BIR RDO Code</label><input name="rdo_code" id="set_rdo_code" value="<?=htmlspecialchars($company['rdo_code'])?>" required></div>
              </div>
              <div class="form-grid-3col">
                <div class="form-field"><label>SSS Employer Number</label><input name="sss_er_no" value="<?=htmlspecialchars($company['sss_er_no'])?>" required></div>
                <div class="form-field"><label>PhilHealth Employer No.</label><input name="phic_er_no" value="<?=htmlspecialchars($company['phic_er_no'])?>" required></div>
                <div class="form-field"><label>Pag-IBIG Employer ID</label><input name="hdmf_er_no" value="<?=htmlspecialchars($company['hdmf_er_no'])?>" required></div>
              </div>
              <div class="form-grid-3col">
                <div class="form-field"><label>Work Days / Year (261 or 313)</label><input type="number" name="work_days_per_year" value="<?=(int)($company['work_days_per_year'] ?? 261)?>" required></div>
                <div class="form-field"><label>Standard Cutoff Days</label><input type="number" step="0.5" name="cutoff_standard_days" value="<?=number_format((float)($company['cutoff_standard_days'] ?? 11.0), 1, '.', '')?>" required></div>
                <div class="form-field"><label>Night Diff Rate (%)</label><input type="number" step="0.5" name="night_diff_percent" value="<?=number_format((float)($company['night_diff_percent'] ?? 10.0), 1, '.', '')?>" required></div>
              </div>
              <div class="form-grid-2col">
                <div class="form-field"><label>Regular OT Multiplier (1.25 = 125%)</label><input type="number" step="0.01" name="ot_regular_multiplier" value="<?=number_format((float)($company['ot_regular_multiplier'] ?? 1.25), 2, '.', '')?>" required></div>
                <div class="form-field"><label>Holiday / Rest Day Multiplier (1.30 = 130%)</label><input type="number" step="0.01" name="holiday_multiplier" value="<?=number_format((float)($company['holiday_multiplier'] ?? 1.30), 2, '.', '')?>" required></div>
                <div class="form-field"><label>PhilHealth Premium Rate % (Total)</label><input type="number" step="0.01" name="phic_rate_percent" value="<?=number_format((float)($company['phic_rate_percent'] ?? 5.00), 2, '.', '')?>" required></div>
                <div class="form-field"><label>Pag-IBIG Monthly Max EE Cap (₱)</label><input type="number" step="0.01" name="hdmf_max_ee" value="<?=number_format((float)($company['hdmf_max_ee'] ?? 200.00), 2, '.', '')?>" required></div>
              </div>
              <div class="form-grid-2col">
                <div class="form-field"><label>Payslip Signatory (Prepared By)</label><input name="signatory_prepared" id="set_sig_prep" value="<?=htmlspecialchars($company['signatory_prepared'] ?? 'Ace & Kayla (Payroll & Disbursement Team)')?>" required></div>
                <div class="form-field"><label>Payslip Signatory (Approved By)</label><input name="signatory_approved" id="set_sig_app" value="<?=htmlspecialchars($company['signatory_approved'] ?? 'Kenneth Castillo / Monica Castillo')?>" required></div>
              </div>
              <div class="form-field">
                <label>Registered Company Address</label>
                <input name="address" id="set_address" value="<?=htmlspecialchars($company['address'])?>" required>
              </div>
              <div class="form-field">
                <label>Default Corporate Payroll Funding Bank</label>
                <input name="funding_bank" id="set_funding_bank" value="<?=htmlspecialchars($company['FundingBank'])?>" required>
              </div>
              <button type="submit" class="btn-primary" style="justify-content:center;">Save Settings &amp; Recompute Payroll</button>
            </form>
          </div>

          <?php
            $livePdo = kmc_payroll_ensure_tables();
            $liveDbName = '';
            $liveCounts = [];
            if ($livePdo instanceof PDO) {
                try {
                    $liveDbName = (string)$livePdo->query("SELECT DATABASE()")->fetchColumn();
                    foreach (['users','employees','overtime_requests','payroll_compensation','payroll_custom_items','payroll_notifications','payroll_runs','payroll_run_items','payroll_loans','payroll_disbursements','payroll_company_settings'] as $lt) {
                        $liveCounts[$lt] = (int)$livePdo->query("SELECT COUNT(*) FROM `{$lt}`")->fetchColumn();
                    }
                } catch (Throwable $eDb) {}
            }
          ?>
          <div class="table-card" style="margin-bottom:0;">
            <div class="table-card-header" style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px;">
              <div>
                <span class="table-card-title">Connected MySQL Database Tables (<?= $liveDbName !== '' ? htmlspecialchars($liveDbName) : 'Hostinger Ready' ?>)</span>
                <?php if ($livePdo instanceof PDO && $liveDbName !== ''): ?>
                  <span class="health-pill healthy" style="margin-left:8px;">&#9679; MySQL Connected: <?= htmlspecialchars($liveDbName) ?></span>
                <?php else: ?>
                  <span class="health-pill review" style="margin-left:8px;">&#9679; Local Store Active</span>
                <?php endif; ?>
              </div>
              <div style="display:flex;gap:8px;flex-wrap:wrap;">
                <a href="setup.php" class="btn-secondary" style="text-decoration:none;padding:8px 14px;font-size:12px;">
                  &#9881; Open Payroll DB Setup Wizard
                </a>
                <a href="index.php?export_hostinger_sql=1" class="btn-primary" style="text-decoration:none;padding:8px 14px;font-size:12px;">
                  &#11015; Download Hostinger SQL (<code>kmc_payroll_hostinger.sql</code>)
                </a>
              </div>
            </div>
            <div class="table-wrapper">
              <table class="enterprise-table">
                <thead>
                  <tr>
                    <th>DATABASE TABLE NAME</th>
                    <th>LINKED HRIS / PAYROLL SCOPE</th>
                    <th>LIVE ROWS</th>
                    <th>STATUS</th>
                  </tr>
                </thead>
                <tbody>
                  <tr>
                    <td><code>users</code> &amp; <code>employees</code></td>
                    <td>HRIS 201 Master Table &amp; Login Accounts (New hires auto-sync to Payroll &amp; notify team)</td>
                    <td><b><?= (int)($liveCounts['users'] ?? 0) ?> users / <?= (int)($liveCounts['employees'] ?? 0) ?> employees</b></td>
                    <td><span class="health-pill healthy">Linked</span></td>
                  </tr>
                  <tr>
                    <td><code>payroll_compensation</code></td>
                    <td>Basic Salary, Tax Status, De Minimis, Bank &amp; FK to <code>employees(id)</code></td>
                    <td><b><?= (int)($liveCounts['payroll_compensation'] ?? 0) ?> rows</b></td>
                    <td><span class="health-pill healthy">Active</span></td>
                  </tr>
                  <tr>
                    <td><code>payroll_custom_items</code></td>
                    <td>Dynamic Pay Items (e.g. <b>Shared Profit</b>, Incentives, Custom Deductions)</td>
                    <td><b><?= (int)($liveCounts['payroll_custom_items'] ?? 0) ?> rows</b></td>
                    <td><span class="health-pill healthy">Active</span></td>
                  </tr>
                  <tr>
                    <td><code>payroll_notifications</code></td>
                    <td>HRIS New-Hire Alerts, Cutoff Reminders &amp; Statutory Tax Deadlines</td>
                    <td><b><?= (int)($liveCounts['payroll_notifications'] ?? 0) ?> rows</b></td>
                    <td><span class="health-pill healthy">Active</span></td>
                  </tr>
                  <tr>
                    <td><code>payroll_runs</code> &amp; <code>payroll_run_items</code></td>
                    <td>Cutoff Headers, Attendance, Dynamic Pay Items &amp; Net Pay</td>
                    <td><b><?= (int)($liveCounts['payroll_runs'] ?? 0) ?> runs / <?= (int)($liveCounts['payroll_run_items'] ?? 0) ?> payslips</b></td>
                    <td><span class="health-pill healthy">Active</span></td>
                  </tr>
                  <tr>
                    <td><code>payroll_loans</code> &amp; <code>payroll_disbursements</code></td>
                    <td>SSS/Pag-IBIG Loans, Cash Advances &amp; Bank Advice Logs</td>
                    <td><b><?= (int)($liveCounts['payroll_loans'] ?? 0) ?> loans / <?= (int)($liveCounts['payroll_disbursements'] ?? 0) ?> batches</b></td>
                    <td><span class="health-pill healthy">Active</span></td>
                  </tr>
                  <tr>
                    <td><code>payroll_company_settings</code></td>
                    <td>Generic Multi-Company Profile, Signatories &amp; Statutory Multipliers</td>
                    <td><b><?= (int)($liveCounts['payroll_company_settings'] ?? 0) ?> row</b></td>
                    <td><span class="health-pill healthy">Active</span></td>
                  </tr>
                </tbody>
              </table>
            </div>
          </div>
        </div>
      </section>

    </main>
  </div>
</div>

<div class="sidebar-overlay" id="sidebarOverlay"></div>
<div id="toast"></div>

<!-- ======================================================== -->
<!-- MODAL: CONFIGURE EMPLOYEE COMPENSATION & HRIS SYNC       -->
<!-- ======================================================== -->
<dialog id="editCompModal" class="app-dialog">
  <form method="post">
    <input type="hidden" name="payroll_action" value="update_compensation">
    <input type="hidden" name="active_period" value="<?=htmlspecialchars($activePeriod)?>">
    <input type="hidden" name="emp_code" id="comp_emp_code">
    <div class="dialog-header">
      <h2>Configure Employee Compensation, Tax Status &amp; Statutory IDs</h2>
      <button type="button" class="dialog-close" onclick="document.getElementById('editCompModal').close()">&times;</button>
    </div>
    <div class="dialog-body">
      <div class="form-grid-3col" style="margin-bottom:14px;">
        <div class="form-field"><label>Employee Full Name (HRIS)</label><input name="name" id="comp_emp_name" required></div>
        <div class="form-field"><label>Email Address</label><input type="email" name="email" id="comp_emp_email" required></div>
        <div class="form-field">
          <label>Employment Status (HRIS)</label>
          <select name="status" id="comp_emp_status">
            <option value="Active">Active</option>
            <option value="Regular">Regular</option>
            <option value="Probationary">Probationary</option>
            <option value="On Leave">On Leave</option>
            <option value="Inactive">Inactive / Resigned</option>
          </select>
        </div>
      </div>
      <div class="form-grid-3col" style="margin-bottom:14px;">
        <div class="form-field"><label>Department / Core Team</label><input name="team" id="comp_emp_team" required></div>
        <div class="form-field"><label>Position / Designation</label><input name="designation" id="comp_emp_desig" required></div>
        <div class="form-field">
          <label>BIR Tax Classification</label>
          <select name="tax_status" id="comp_tax_status">
            <option value="Regular Taxable">Regular Taxable (TRAIN Graduated)</option>
            <option value="MWE (Tax-Exempt)">Minimum Wage Earner (MWE — Tax-Exempt)</option>
          </select>
        </div>
      </div>
      <div class="form-grid-3col" style="margin-bottom:14px;">
        <div class="form-field"><label>Monthly Basic Salary (₱)</label><input type="number" step="0.01" name="monthly_basic" id="comp_monthly_basic" required></div>
        <div class="form-field"><label>Monthly De Minimis (Tax-Exempt ₱)</label><input type="number" step="0.01" name="de_minimis" id="comp_de_minimis" required></div>
        <div class="form-field"><label>Monthly Taxable Allowance (₱)</label><input type="number" step="0.01" name="taxable_allowance" id="comp_taxable_allowance" required></div>
      </div>
      <div class="form-grid-3col" style="margin-bottom:14px;">
        <div class="form-field">
          <label>Payroll Disbursement Bank</label>
          <select name="bank" id="comp_bank">
            <option value="BDO Unibank">BDO Unibank</option>
            <option value="BPI">Bank of the Philippine Islands (BPI)</option>
            <option value="UnionBank">UnionBank of the Philippines</option>
            <option value="Metrobank">Metrobank</option>
            <option value="LandBank">LandBank</option>
            <option value="Security Bank">Security Bank</option>
            <option value="KM Bayad Center / GCash">KM Bayad Center / GCash</option>
          </select>
        </div>
        <div class="form-field"><label>Bank Account Number</label><input name="account_no" id="comp_account_no" required></div>
        <div class="form-field"><label>Date Hired</label><input type="date" name="date_hired" id="comp_date_hired"></div>
      </div>
      <div class="form-grid-2col">
        <div class="form-field"><label>BIR TIN</label><input name="tin" id="comp_tin"></div>
        <div class="form-field"><label>SSS Number</label><input name="sss" id="comp_sss"></div>
        <div class="form-field"><label>PhilHealth Number</label><input name="philhealth" id="comp_philhealth"></div>
        <div class="form-field"><label>Pag-IBIG MID Number</label><input name="pagibig" id="comp_pagibig"></div>
      </div>
    </div>
    <div class="dialog-footer">
      <button type="button" class="btn-secondary" onclick="document.getElementById('editCompModal').close()">Cancel</button>
      <button type="submit" class="btn-primary">Save to Payroll &amp; Sync HRIS</button>
    </div>
  </form>
</dialog>

<!-- ======================================================== -->
<!-- MODAL: FLEXIBLE CUTOFF ADJUSTMENT (DTR & DYNAMIC ITEMS)  -->
<!-- ======================================================== -->
<dialog id="editDtrModal" class="app-dialog" style="width:min(680px, calc(100% - 32px));">
  <form method="post">
    <input type="hidden" name="payroll_action" value="update_dtr">
    <input type="hidden" name="active_period" value="<?=htmlspecialchars($activePeriod)?>">
    <input type="hidden" name="emp_code" id="dtr_emp_code">
    <input type="hidden" name="return_view" id="dtr_return_view" value="view-payroll-register">
    <div class="dialog-header">
      <h2>Adjust Salary, Attendance, Overtime &amp; Dynamic Pay Items</h2>
      <button type="button" class="dialog-close" onclick="document.getElementById('editDtrModal').close()">&times;</button>
    </div>
    <div class="dialog-body">
      <div class="form-grid-2col" style="margin-bottom:14px;">
        <div class="form-field">
          <label>Employee</label>
          <input id="dtr_emp_name" readonly style="background:#f8fafc;font-weight:700;">
        </div>
        <div class="form-field">
          <label>Monthly Basic Salary (₱ &mdash; Change for Salary Increase)</label>
          <input type="number" step="0.01" name="monthly_basic" id="dtr_monthly_basic" required style="font-weight:700;color:#15803d;">
        </div>
      </div>
      <div class="form-grid-3col" style="margin-bottom:14px;">
        <div class="form-field"><label>Days Worked (Std: <?=number_format((float)($company['cutoff_standard_days'] ?? 11.0), 1)?>)</label><input type="number" step="0.5" name="days_worked" id="dtr_days_worked" required></div>
        <div class="form-field"><label>Paid Leave Days (VL/SL)</label><input type="number" step="0.5" name="paid_leave_days" id="dtr_paid_leave_days" value="0"></div>
        <div class="form-field"><label>Tardiness / Late (Minutes)</label><input type="number" step="1" name="late_mins" id="dtr_late_mins" required></div>
      </div>
      <div class="form-grid-3col" style="margin-bottom:16px;">
        <div class="form-field"><label>Regular Overtime Hours</label><input type="number" step="0.5" name="ot_hours" id="dtr_ot_hours" required></div>
        <div class="form-field"><label>Holiday / Rest Day Hours</label><input type="number" step="0.5" name="holiday_hours" id="dtr_holiday_hours" required></div>
        <div class="form-field"><label>Night Differential Hours</label><input type="number" step="0.5" name="night_diff_hours" id="dtr_night_diff_hours" value="0"></div>
      </div>

      <div style="background:#f8fafc;border:1px solid var(--border);border-radius:8px;padding:14px 16px;margin-bottom:14px;">
        <b style="font-size:12.5px;color:#0F172A;display:block;margin-bottom:10px;">✨ Dynamic Payroll Items for this Employee (Shared Profit, Incentives &amp; Custom Items)</b>
        <div class="form-grid-2col">
          <?php foreach ($activeCustomItems as $aci): ?>
            <div class="form-field">
              <label><?=htmlspecialchars($aci['name'])?> (<?=$aci['category']==='deduction' ? '-₱ Deduction' : '+₱ Earning'?>)</label>
              <input type="number" step="0.01" name="dynamic_items[<?=htmlspecialchars($aci['code'])?>]" data-dyn-code="<?=htmlspecialchars($aci['code'])?>" value="0">
            </div>
          <?php endforeach; ?>
        </div>
      </div>

      <div class="form-field">
        <label>Adjustment Notes / Remarks</label>
        <input name="remarks" id="dtr_remarks" placeholder="Optional note for this cutoff adjustment...">
      </div>
    </div>
    <div class="dialog-footer">
      <button type="button" class="btn-secondary" onclick="document.getElementById('editDtrModal').close()">Cancel</button>
      <button type="submit" class="btn-primary">Save &amp; Recompute Cutoff</button>
    </div>
  </form>
</dialog>

<!-- ======================================================== -->
<!-- MODAL: ADD FLEXIBLE CUSTOM REMINDER & PRE-REMINDER ALERT -->
<!-- ======================================================== -->
<dialog id="addReminderModal" class="app-dialog" style="width:min(640px, calc(100% - 32px));">
  <form method="post">
    <input type="hidden" name="payroll_action" value="add_payroll_reminder">
    <div class="dialog-header">
      <h2>+ Add Flexible Custom Reminder &amp; Pre-Reminder Alert</h2>
      <button type="button" class="dialog-close" onclick="document.getElementById('addReminderModal').close()">&times;</button>
    </div>
    <div class="dialog-body" style="display:flex;flex-direction:column;gap:14px;">
      <div class="form-grid-2col">
        <div class="form-field">
          <label>Recurrence / Frequency</label>
          <select name="frequency" id="rem_frequency" required>
            <option value="Daily">Daily (Every Working Day)</option>
            <option value="Weekly">Weekly (Every Week)</option>
            <option value="Semi-Monthly" selected>Semi-Monthly (Every Cutoff)</option>
            <option value="Monthly">Monthly (Every Month)</option>
            <option value="Quarterly">Quarterly (Every Quarter)</option>
            <option value="Annual">Annual (Every Year)</option>
            <option value="One-Time">One-Time (Single Date)</option>
          </select>
        </div>
        <div class="form-field">
          <label>Pre-Reminder Advance Notice</label>
          <select name="pre_remind_days" id="rem_pre_days">
            <option value="0">Same Day (On Due Date)</option>
            <option value="1">1 Day Before Deadline</option>
            <option value="2">2 Days Before Deadline</option>
            <option value="3" selected>3 Days Before Deadline (Recommended)</option>
            <option value="5">5 Days Before Deadline</option>
            <option value="7">7 Days Before (1 Week Early)</option>
          </select>
        </div>
      </div>
      <div class="form-grid-2col">
        <div class="form-field">
          <label>Reminder Category</label>
          <select name="category" id="rem_category">
            <option value="Cutoff Reminder">Cutoff Reminder</option>
            <option value="HRIS Sync">HRIS Sync &amp; Onboarding</option>
            <option value="BIR Tax Deadline">BIR Tax Deadline (1601-C / 2316)</option>
            <option value="Statutory Remittance">Statutory Remittance (SSS/PHIC/HDMF)</option>
            <option value="Profit Sharing / Bonus">Profit Sharing / Bonus</option>
            <option value="Bank Disbursement">Bank Disbursement</option>
          </select>
        </div>
        <div class="form-field">
          <label>Priority &amp; Target Due Date</label>
          <div style="display:flex;gap:6px;">
            <select name="priority" id="rem_priority" style="width:110px;">
              <option value="High">High</option>
              <option value="Medium">Medium</option>
              <option value="Low">Low</option>
            </select>
            <input type="date" name="due_date" id="rem_due" value="<?=date('Y-m-d', strtotime('+3 days'))?>" style="flex:1;" required>
          </div>
        </div>
      </div>
      <div class="form-field">
        <label>Reminder Title</label>
        <input name="title" id="rem_title" placeholder="e.g. Lock DTR & Distribute Shared Profit Pool" required>
      </div>
      <div class="form-field">
        <label>Required Action Steps (So Payroll Team Won't Miss Anything)</label>
        <input name="action_steps" id="rem_steps" placeholder="e.g. Verify DTR -> Encode Shared Profit -> Audit Register -> Export Bank CSV">
      </div>
      <div class="form-grid-2col">
        <div class="form-field">
          <label>Linked Payroll Module (Quick Action)</label>
          <select name="target_view" id="rem_target_view">
            <option value="view-payroll-register">Payroll Register</option>
            <option value="view-dtr-overtime">Attendance &amp; Overtime</option>
            <option value="view-dynamic-items">Dynamic Pay &amp; Shared Profit</option>
            <option value="view-compensation-matrix">HRIS-Linked Compensation</option>
            <option value="view-loans-deductions">Loans &amp; Cash Advances</option>
            <option value="view-bank-disbursement">Bank Disbursement</option>
            <option value="view-statutory-remittance">SSS, PhilHealth &amp; Pag-IBIG</option>
            <option value="view-bir-payroll-tax">BIR Tax (1601-C &amp; 2316)</option>
            <option value="view-thirteenth-month">13th Month &amp; Bonuses</option>
          </select>
        </div>
        <div class="form-field">
          <label>Additional Notes / Guidelines</label>
          <input name="message" id="rem_message" placeholder="Detailed instructions for the Payroll Team..." required>
        </div>
      </div>
    </div>
    <div class="dialog-footer">
      <button type="button" class="btn-secondary" onclick="document.getElementById('addReminderModal').close()">Cancel</button>
      <button type="submit" class="btn-primary">Save Recurring / Custom Reminder</button>
    </div>
  </form>
</dialog>

<!-- ======================================================== -->
<!-- MODAL: CREATE NEW PAYROLL CUTOFF RUN                     -->
<!-- ======================================================== -->
<dialog id="newCutoffModal" class="app-dialog" style="width:min(520px, calc(100% - 32px));">
  <form method="post">
    <input type="hidden" name="payroll_action" value="create_cutoff_run">
    <div class="dialog-header">
      <h2>+ Generate New Payroll Cutoff Run</h2>
      <button type="button" class="dialog-close" onclick="document.getElementById('newCutoffModal').close()">&times;</button>
    </div>
    <div class="dialog-body" style="display:flex;flex-direction:column;gap:14px;">
      <div class="form-field">
        <label>Cutoff Period Code</label>
        <input name="period_code" value="2026-12-A" placeholder="e.g. 2026-12-A" required>
      </div>
      <div class="form-field">
        <label>Cutoff Display Label</label>
        <input name="period_label" value="Dec 01 – Dec 15, 2026 (1st Cutoff)" required>
      </div>
      <div class="form-field">
        <label>Scheduled Payout Date</label>
        <input type="date" name="pay_date" value="2026-12-15" required>
      </div>
    </div>
    <div class="dialog-footer">
      <button type="button" class="btn-secondary" onclick="document.getElementById('newCutoffModal').close()">Cancel</button>
      <button type="submit" class="btn-primary">Generate Payroll Run</button>
    </div>
  </form>
</dialog>

<script>
  window.KMC_INITIAL_VIEW = <?=json_encode($initialView)?>;
</script>
<script src="assets/app.js"></script>
<!-- Modal: Missing DTR Review & Cutoff Approval (Deduct Basic Pay or Proceed Without DTR) -->
<dialog id="approveCutoffDtrModal" class="app-dialog" style="max-width:760px;width:94vw;">
  <form method="post" id="approveCutoffDtrForm">
    <input type="hidden" name="payroll_action" id="dtrModalActionInput" value="disburse_payroll_run">
    <input type="hidden" name="active_period" value="<?=htmlspecialchars($activePeriod)?>">
    <input type="hidden" name="dtr_review_confirmed" value="1">
    <div class="dialog-header" style="border-bottom-color:#fecaca;">
      <h2 style="color:#991b1b;">&#9888; Missing DTR &amp; LWOP Review &mdash; <?=htmlspecialchars($activeRun['label'])?></h2>
      <button type="button" class="dialog-close" onclick="document.getElementById('approveCutoffDtrModal').close()">&times;</button>
    </div>
    <div class="dialog-body" style="max-height:65vh;overflow-y:auto;">
      <p style="font-size:12.5px;color:#475569;margin:0 0 12px;line-height:1.5;">
        The following employees have <b>missing DTR days</b> (no Time In/Out and no approved leave) or <b>Leave Without Pay (LWOP)</b> in this cutoff (<code><?=htmlspecialchars($cutoffDtrAudit['cut_start'])?></code> to <code><?=htmlspecialchars($cutoffDtrAudit['eval_end'])?></code>).<br>
        &bull; <b>Unchecked (Default):</b> Automatically deducts missing DTR days from <b>Basic Pay</b> (<code>daily_rate &times; missing_days</code>).<br>
        &bull; <b>Checked ("Proceed without DTR"):</b> Keeps full basic pay for that person (waives missing DTR). Approved LWOP is always deducted.
      </p>

      <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;padding:7px 10px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;font-size:12px;">
        <b><?=count($missingDtrList)?> Employee(s) Flagged</b>
        <label style="display:inline-flex;align-items:center;gap:6px;cursor:pointer;font-weight:700;color:#1d4ed8;">
          <input type="checkbox" id="chkWaiveAllDtr" onchange="document.querySelectorAll('.waive-dtr-chk').forEach(c=>c.checked=this.checked)">
          Proceed ALL without DTR (Waive All)
        </label>
      </div>

      <table class="enterprise-table" style="font-size:12px;">
        <thead>
          <tr>
            <th>Employee</th>
            <th class="num-col">Missing DTR</th>
            <th class="num-col">LWOP</th>
            <th class="num-col">Est. Basic Deduction</th>
            <th style="text-align:center;">Proceed Without DTR</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($missingDtrList as $md): ?>
          <tr>
            <td>
              <b><?=htmlspecialchars($md['name'])?></b> <small style="color:#64748b;">(<?=htmlspecialchars($md['code'])?>)</small>
              <?php if (!empty($md['missing_dates'])): ?>
                <div style="font-size:10.5px;color:#b91c1c;margin-top:2px;">Missing: <?=htmlspecialchars(implode(', ', array_slice($md['missing_dates'], 0, 6)))?><?=count($md['missing_dates'])>6?'...':''?></div>
              <?php endif; ?>
            </td>
            <td class="num-col"><b style="color:#dc2626;"><?=(int)$md['missing_days']?>d</b></td>
            <td class="num-col"><?=$md['lwop_days']>0 ? '<b style="color:#b45309;">'.number_format((float)$md['lwop_days'],1).'d</b>' : '—'?></td>
            <td class="num-col"><b style="color:#dc2626;">-₱<?=number_format((float)$md['est_deduction'], 2)?></b></td>
            <td style="text-align:center;">
              <label style="display:inline-flex;align-items:center;gap:5px;cursor:pointer;font-weight:600;color:#1e40af;">
                <input type="checkbox" class="waive-dtr-chk" name="waive_dtr[]" value="<?=htmlspecialchars($md['code'])?>" <?=!empty($md['waived'])?'checked':''?>>
                Proceed
              </label>
            </td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <div class="dialog-footer" style="display:flex;justify-content:space-between;flex-wrap:wrap;gap:8px;">
      <button type="button" class="btn-secondary" onclick="document.getElementById('approveCutoffDtrModal').close()">Cancel</button>
      <div style="display:flex;gap:8px;flex-wrap:wrap;">
        <button type="submit" class="btn-secondary" onclick="document.getElementById('dtrModalActionInput').value='sync_missing_dtr_deductions'" style="border-color:#2563eb;color:#1d4ed8;font-weight:700;">
          🔄 Apply Deductions Only (Keep Draft)
        </button>
        <button type="submit" class="btn-primary" onclick="document.getElementById('dtrModalActionInput').value='disburse_payroll_run'" style="background:#15803d;">
          ✓ Confirm, Notify Staff &amp; Approve Cutoff
        </button>
      </div>
    </div>
  </form>
</dialog>

</body>
</html>
