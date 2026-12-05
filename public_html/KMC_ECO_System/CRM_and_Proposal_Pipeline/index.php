<?php
declare(strict_types=1);
require_once __DIR__ . '/marketing_engine.php';

$me = kmc_require_system_login('crm');
$isAdmin = kmc_mkt_is_admin($me);
$store = kmc_mkt_load();
$branding = kmc_mkt_branding($store);
$routingMap = kmc_mkt_specialist_routing();
$flash = '';
$flashType = 'ok';
$activeTab = $_GET['tab'] ?? 'view-dashboard';

// Helper to build absolute URL back to this Marketing dashboard for email notification links
$mktDashboardBaseUrl = (function (): string {
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host   = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $script = $_SERVER['SCRIPT_NAME'] ?? '/KMC_ECO_System/CRM_and_Proposal_Pipeline/index.php';
    return $scheme . '://' . $host . $script;
})();

// Lightweight JSON polling endpoint for live Marketing notifications
if ($_SERVER['REQUEST_METHOD'] === 'GET' && !empty($_GET['mkt_poll_notifs'])) {
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    $data = kmc_mkt_get_user_notifications($store, $me, $isAdmin);
    echo json_encode(['ok' => true, 'unread_count' => $data['unread_count'], 'items' => $data['items']]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET' && !empty($_GET['flash'])) {
    $flash = trim((string)$_GET['flash']);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $act = $_POST['mkt_action'] ?? '';
    $activeTab = $_POST['return_tab'] ?? 'view-dashboard';

    // AJAX: Mark single Marketing notification as read
    if ($act === 'mark_notif_read') {
        $nid = trim((string)($_POST['notif_id'] ?? ''));
        $uKey = kmc_mkt_user_key($me);
        $changed = false;
        if ($nid !== '' && isset($store['notifications']) && is_array($store['notifications'])) {
            foreach ($store['notifications'] as &$nRow) {
                if (($nRow['id'] ?? '') === $nid) {
                    if (!isset($nRow['read_by']) || !is_array($nRow['read_by'])) {
                        $nRow['read_by'] = [];
                    }
                    if (!in_array($uKey, $nRow['read_by'], true)) {
                        $nRow['read_by'][] = $uKey;
                        $changed = true;
                    }
                    break;
                }
            }
            unset($nRow);
            if ($changed) {
                kmc_mkt_save($store);
            }
        }
        $data = kmc_mkt_get_user_notifications($store, $me, $isAdmin);
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(['ok' => true, 'unread_count' => $data['unread_count']]);
        exit;
    }

    // AJAX: Mark all visible Marketing notifications as read
    if ($act === 'mark_all_notifs_read') {
        $uKey = kmc_mkt_user_key($me);
        $changed = false;
        if (isset($store['notifications']) && is_array($store['notifications'])) {
            foreach ($store['notifications'] as &$nRow) {
                if (!is_array($nRow)) continue;
                if (!kmc_mkt_notification_matches_user($nRow, $me, $isAdmin)) continue;
                if (!isset($nRow['read_by']) || !is_array($nRow['read_by'])) {
                    $nRow['read_by'] = [];
                }
                if (!in_array($uKey, $nRow['read_by'], true)) {
                    $nRow['read_by'][] = $uKey;
                    $changed = true;
                }
            }
            unset($nRow);
            if ($changed) {
                kmc_mkt_save($store);
            }
        }
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(['ok' => true, 'unread_count' => 0]);
        exit;
    }

    // 1. Add Client Inquiry (4 Sources -> Auto-Route to Angel, Sheila, Beyonce, or Kayla)
    if ($act === 'add_client_inquiry') {
        $company = trim($_POST['company_name'] ?? '');
        $tinClean = trim($_POST['tin'] ?? '000-000-000-000');
        if ($company !== '') {
            // MKT-G6: Duplicate Company Name / TIN detection
            $dupFound = '';
            foreach ($store['clients'] as $existingC) {
                if (strcasecmp(trim((string)($existingC['company_name'] ?? '')), $company) === 0) {
                    $dupFound = "Company Name [{$company}] already exists ({$existingC['id']}).";
                    break;
                }
                if ($tinClean !== '' && $tinClean !== '000-000-000-000' && trim((string)($existingC['tin'] ?? '')) === $tinClean) {
                    $dupFound = "TIN [{$tinClean}] is already registered under [{$existingC['company_name']}] ({$existingC['id']}).";
                    break;
                }
            }
            if ($dupFound !== '') {
                $flash = "Duplicate Client Blocked: {$dupFound} Please select the existing client in Proposal Generator instead.";
                $flashType = 'err';
            } else {
                if (!is_dir(KMC_MKT_UPLOAD_DIR)) {
                    @mkdir(KMC_MKT_UPLOAD_DIR, 0775, true);
                }
                // MKT-G2: Only store real uploaded filenames (never synthesize fake PDF names)
                $corName = '';
                if (!empty($_FILES['cor_file']['name']) && $_FILES['cor_file']['error'] === UPLOAD_ERR_OK) {
                    $safeCor = 'COR_' . time() . '_' . preg_replace('/[^A-Za-z0-9._-]/', '_', basename($_FILES['cor_file']['name']));
                    if (@move_uploaded_file($_FILES['cor_file']['tmp_name'], KMC_MKT_UPLOAD_DIR . '/' . $safeCor)) {
                        $corName = $safeCor;
                    }
                }
                $docName = '';
                if (!empty($_FILES['other_docs']['name']) && $_FILES['other_docs']['error'] === UPLOAD_ERR_OK) {
                    $safeDoc = 'DOC_' . time() . '_' . preg_replace('/[^A-Za-z0-9._-]/', '_', basename($_FILES['other_docs']['name']));
                    if (@move_uploaded_file($_FILES['other_docs']['tmp_name'], KMC_MKT_UPLOAD_DIR . '/' . $safeDoc)) {
                        $docName = $safeDoc;
                    }
                }

                $rawCtArr = $_POST['contract_types'] ?? [];
                if (is_array($rawCtArr) && !empty($rawCtArr)) {
                    $cleanCt = array_values(array_filter(array_map('trim', $rawCtArr), fn($v) => $v !== ''));
                    $contractType = !empty($cleanCt) ? implode(', ', $cleanCt) : trim($_POST['contract_type'] ?? 'Monthly Retainers');
                } else {
                    $contractType = trim($_POST['contract_type'] ?? 'Monthly Retainers');
                }
                $contractNatureMap = [
                    'Audit Contract'             => 'Audit',
                    'Monthly Retainers'          => 'Monthly',
                    'Monthly Retainers Contract' => 'Monthly',
                    'Tax Department'             => 'Tax Department (includes LOA and SEC)',
                    'Tax Department Proposal'    => 'Tax Department (includes LOA and SEC)',
                    'SEC Proposal'               => 'Tax Department (includes LOA and SEC)',
                ];
                $assignedSpec = trim($_POST['assigned_specialist'] ?? '');
                if ($assignedSpec === '') {
                    $assignedSpec = trim((string)($me['name'] ?? 'Marketing'));
                }

                $newClient = [
                    'id'                  => 'CLI-' . date('Y') . '-' . str_pad((string)(count($store['clients']) + 1), 3, '0', STR_PAD_LEFT),
                    'company_name'        => $company,
                    'tin'                 => $tinClean ?: '000-000-000-000',
                    'rdo'                 => trim($_POST['rdo'] ?? 'RDO 026 - Malabon/Navotas'),
                    'business_type'       => trim($_POST['business_type'] ?? 'Domestic Corporation'),
                    'vat_status'          => trim($_POST['vat_status'] ?? 'VAT'),
                    'source'              => trim($_POST['source'] ?? 'Walk-in (Office Visit)'),
                    'contract_type'       => $contractType,
                    'assigned_specialist' => $assignedSpec,
                    'contact_person'      => trim($_POST['contact_person'] ?? $company),
                    'email'               => trim($_POST['email'] ?? 'client@company.ph'),
                    'phone'               => trim($_POST['phone'] ?? '+63 917 000 0000'),
                    'address'             => trim($_POST['address'] ?? 'Metro Manila, Philippines'),
                    'cor_file'            => $corName,
                    'other_docs'          => $docName,
                    'inquiry_status'      => 'New',
                    'encoded_by'          => $me['name'],
                    'created_at'          => date('Y-m-d'),
                ];
                array_unshift($store['clients'], $newClient);
                kmc_mkt_save($store);

                // Immediately sync newly added client into Client Portfolio (ops_clients) with status 'New Inquiry'
                try {
                    if (function_exists('kmc_pdo')) {
                        $opsPdoC = kmc_pdo();
                        if ($opsPdoC instanceof PDO) {
                            $stChkC = $opsPdoC->prepare('SELECT id FROM ops_clients WHERE client_code = ? OR LOWER(TRIM(name)) = LOWER(TRIM(?)) LIMIT 1');
                            $stChkC->execute([$newClient['id'], $company]);
                            if (!$stChkC->fetchColumn()) {
                                $creatorUid = (int)($me['id'] ?? 0) ?: null;
                                $opsPdoC->prepare("
                                    INSERT INTO ops_clients (client_code, name, tin, rdo_code, business_type, vat_status, contact_person, contact_email, contact_phone, address, billing_terms, assigned_tl_user_id, status, date_acquired, notes, created_by)
                                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'New Inquiry', ?, ?, ?)
                                ")->execute([
                                    $newClient['id'], $company, $newClient['tin'], $newClient['rdo'],
                                    $newClient['business_type'], $newClient['vat_status'], $newClient['contact_person'],
                                    $newClient['email'], $newClient['phone'], $newClient['address'],
                                    $contractType, $creatorUid, date('Y-m-d'), 'Added via Marketing Create Proposal', $creatorUid
                                ]);
                            }
                        }
                    }
                } catch (Throwable $e) {}

                $flash = "Client [{$company}] added & automatically selected below!";
                $retTab = trim((string)($_POST['return_tab'] ?? 'view-create-proposal')) ?: 'view-create-proposal';
                header('Location: index.php?tab=' . urlencode($retTab) . '&new_client_id=' . urlencode($newClient['id']) . '&flash=' . urlencode($flash));
                exit;
            }
        }
    }

    // 1b. Update Client Inquiry Qualification Status (MKT-G6)
    elseif ($act === 'update_inquiry_status') {
        $cid = trim($_POST['client_id'] ?? '');
        $qStatus = trim($_POST['inquiry_status'] ?? 'Qualified');
        if (in_array($qStatus, ['New', 'Qualified', 'Disqualified'], true)) {
            foreach ($store['clients'] as &$c) {
                if (($c['id'] ?? '') === $cid) {
                    $c['inquiry_status'] = $qStatus;
                    kmc_mkt_save($store);
                    $flash = "Client inquiry [{$c['company_name']}] status updated to [{$qStatus}].";
                    break;
                }
            }
            unset($c);
        }
        $retTab = trim((string)($_POST['return_tab'] ?? 'view-inquiries'));
        $activeTab = $retTab !== '' ? $retTab : 'view-inquiries';
    }

    // 1c. Edit Client Profile & Upload Documents from Client 360° View (Live-Synced with KMC Operations One Client Database)
    elseif ($act === 'update_client_profile') {
        $cid = trim((string)($_POST['client_id'] ?? ''));
        $onlyDocs = !empty($_POST['only_docs']);
        $updatedClient = null;
        $oldCompanyName = '';
        $newCorFile = '';
        $newOtherDoc = '';

        // Handle optional file uploads
        if (!empty($_FILES['cor_file']['name']) && $_FILES['cor_file']['error'] === UPLOAD_ERR_OK) {
            if (!is_dir(KMC_MKT_UPLOAD_DIR)) {
                @mkdir(KMC_MKT_UPLOAD_DIR, 0775, true);
            }
            $safeCor = 'COR_' . time() . '_' . preg_replace('/[^A-Za-z0-9._-]/', '_', basename($_FILES['cor_file']['name']));
            if (@move_uploaded_file($_FILES['cor_file']['tmp_name'], KMC_MKT_UPLOAD_DIR . '/' . $safeCor)) {
                $newCorFile = $safeCor;
            }
        }
        if (!empty($_FILES['other_docs']['name']) && $_FILES['other_docs']['error'] === UPLOAD_ERR_OK) {
            if (!is_dir(KMC_MKT_UPLOAD_DIR)) {
                @mkdir(KMC_MKT_UPLOAD_DIR, 0775, true);
            }
            $safeDoc = 'DOC_' . time() . '_' . preg_replace('/[^A-Za-z0-9._-]/', '_', basename($_FILES['other_docs']['name']));
            if (@move_uploaded_file($_FILES['other_docs']['tmp_name'], KMC_MKT_UPLOAD_DIR . '/' . $safeDoc)) {
                $newOtherDoc = $safeDoc;
            }
        }

        foreach ($store['clients'] as &$c) {
            if (($c['id'] ?? '') === $cid) {
                $oldCompanyName = (string)($c['company_name'] ?? '');
                if (!$onlyDocs) {
                    $newName = trim((string)($_POST['company_name'] ?? ''));
                    if ($newName !== '') $c['company_name'] = $newName;
                    $c['trade_name']          = trim((string)($_POST['trade_name'] ?? ($c['trade_name'] ?? '')));
                    $c['source']              = trim((string)($_POST['source'] ?? ($c['source'] ?? 'Walk-in (Office Visit)')));
                    $c['contract_type']       = trim((string)($_POST['contract_type'] ?? ($c['contract_type'] ?? 'Tax Department')));
                    $c['assigned_specialist'] = trim((string)($_POST['assigned_specialist'] ?? ($c['assigned_specialist'] ?? $me['name'])));
                    $c['business_type']       = trim((string)($_POST['business_type'] ?? ($c['business_type'] ?? 'Domestic Corporation')));
                    $c['vat_status']          = trim((string)($_POST['vat_status'] ?? ($c['vat_status'] ?? 'VAT')));
                    $c['tin']                 = trim((string)($_POST['tin'] ?? ($c['tin'] ?? '')));
                    $c['rdo']                 = trim((string)($_POST['rdo'] ?? ($c['rdo'] ?? '')));
                    $c['contact_person']      = trim((string)($_POST['contact_person'] ?? ($c['contact_person'] ?? '')));
                    $c['email']               = trim((string)($_POST['email'] ?? ($c['email'] ?? '')));
                    $c['phone']               = trim((string)($_POST['phone'] ?? ($c['phone'] ?? '')));
                    $c['address']             = trim((string)($_POST['address'] ?? ($c['address'] ?? '')));
                }
                if ($newCorFile !== '') {
                    $c['cor_file'] = $newCorFile;
                }
                if ($newOtherDoc !== '') {
                    $c['other_docs'] = $newOtherDoc;
                }
                $updatedClient = $c;
                break;
            }
        }
        unset($c);

        if ($updatedClient) {
            kmc_mkt_save($store);

            // Live-sync updated profile & uploaded documents to KMC Operations MySQL (One Client Database)
            try {
                if (function_exists('kmc_pdo')) {
                    $opsPdo = kmc_pdo();
                    if ($opsPdo instanceof PDO) {
                        $stFind = $opsPdo->prepare("SELECT id FROM ops_clients WHERE client_code = ? OR LOWER(TRIM(name)) = LOWER(TRIM(?)) OR LOWER(TRIM(name)) = LOWER(TRIM(?)) LIMIT 1");
                        $stFind->execute([$cid, $oldCompanyName, (string)$updatedClient['company_name']]);
                        $opsCid = (int)$stFind->fetchColumn();
                        if ($opsCid > 0) {
                            if (!$onlyDocs) {
                                $opsPdo->prepare("
                                    UPDATE ops_clients
                                    SET name = ?, trade_name = ?, business_type = ?, vat_status = ?,
                                        tin = ?, rdo_code = ?, contact_person = ?, contact_email = ?,
                                        contact_phone = ?, address = ?
                                    WHERE id = ?
                                ")->execute([
                                    (string)$updatedClient['company_name'],
                                    (string)($updatedClient['trade_name'] ?? ''),
                                    (string)($updatedClient['business_type'] ?? 'Domestic Corporation'),
                                    (string)($updatedClient['vat_status'] ?? 'VAT'),
                                    (string)($updatedClient['tin'] ?? ''),
                                    (string)($updatedClient['rdo'] ?? ''),
                                    (string)($updatedClient['contact_person'] ?? ''),
                                    (string)($updatedClient['email'] ?? ''),
                                    (string)($updatedClient['phone'] ?? ''),
                                    (string)($updatedClient['address'] ?? ''),
                                    $opsCid,
                                ]);
                            }
                            $insDoc = $opsPdo->prepare("INSERT INTO ops_documents (client_id, title, category, file_path, uploaded_by) VALUES (?, ?, ?, ?, ?)");
                            if ($newCorFile !== '') {
                                $insDoc->execute([$opsCid, 'BIR COR (Form 2303) — ' . $newCorFile, 'BIR COR', '../CRM_and_Proposal_Pipeline/download_doc.php?file=' . urlencode($newCorFile), (string)($me['name'] ?? 'Marketing')]);
                            }
                            if ($newOtherDoc !== '') {
                                $insDoc->execute([$opsCid, 'SEC / Supporting Doc — ' . $newOtherDoc, 'Supporting Docs', '../CRM_and_Proposal_Pipeline/download_doc.php?file=' . urlencode($newOtherDoc), (string)($me['name'] ?? 'Marketing')]);
                            }
                        }
                    }
                }
            } catch (Throwable $e) {}

            $flash = $onlyDocs
                ? "Document(s) uploaded for [{$updatedClient['company_name']}] and synced to Client 360° Vault!"
                : "Client profile for [{$updatedClient['company_name']}] updated and synced across Marketing & KMC Operations!";
        }
        $retTab = trim((string)($_POST['return_tab'] ?? 'view-inquiries'));
        $activeTab = $retTab !== '' ? $retTab : 'view-inquiries';
    }

    // 2. Automated Proposal Generator (Select Nature 1/2/3 + Scope -> Auto PF -> Generate Official Proposal)
    elseif ($act === 'create_proposal') {
        $clientId = trim($_POST['client_id'] ?? '');
        $nature = trim($_POST['nature'] ?? 'Tax Department (includes LOA and SEC)');
        $rawContractTypes = $_POST['contract_types'] ?? [];
        if (is_array($rawContractTypes) && !empty($rawContractTypes)) {
            $cleanTypes = array_values(array_filter(array_map('trim', $rawContractTypes), fn($v) => $v !== ''));
            $contractType = !empty($cleanTypes) ? implode(', ', $cleanTypes) : trim($_POST['contract_type'] ?? 'BIR Services');
        } else {
            $contractType = trim($_POST['contract_type'] ?? 'BIR Services');
        }
        $codes = $_POST['service_codes'] ?? [];
        if (!is_array($codes) || empty($codes)) {
            $codes = ['PF-TAX-001'];
        }

        $clientObj = null;
        foreach ($store['clients'] as $c) {
            if ($c['id'] === $clientId) {
                $clientObj = $c;
                break;
            }
        }
        if (!$clientObj) {
            $clientObj = $store['clients'][0];
        }

        $pfMap = [];
        foreach ($store['master_pf'] as $pf) {
            $pfMap[$pf['code']] = $pf;
        }

        $stdTotal = 0.0;
        $summaries = [];
        $details = [];
        $prefix = 'KMC-TD';
        foreach ($codes as $code) {
            if (isset($pfMap[$code])) {
                $stdTotal += (float)$pfMap[$code]['standard_pf'];
                $summaries[] = $pfMap[$code]['service_name'];
                $details[] = $pfMap[$code]['scope_of_work'];
                $prefix = $pfMap[$code]['prefix'] ?? 'KMC-TD';
            }
        }

        $negotiatedInput = trim($_POST['negotiated_pf'] ?? '');
        $finalPf = ($negotiatedInput !== '' && is_numeric($negotiatedInput) && (float)$negotiatedInput > 0)
            ? (float)$negotiatedInput
            : $stdTotal;
        $isNegotiated = abs($finalPf - $stdTotal) > 0.01;

        $allowedFreqs = ['One-Time', 'Monthly', 'Quarterly', 'Semi-Annual', 'Annual'];
        $billingFreq = '';
        $billingDay  = 20;
        $dueDay      = 5;
        // Inherit Billing & Retainer Schedule from the selected service(s) in Master Price List
        foreach ($codes as $code) {
            if (!isset($pfMap[$code])) continue;
            $rawF = trim((string)($pfMap[$code]['billing_frequency'] ?? ''));
            $normF = 'One-Time';
            if (in_array($rawF, $allowedFreqs, true)) {
                $normF = $rawF;
            } elseif (stripos($rawF, 'month') !== false) {
                $normF = 'Monthly';
            } elseif (stripos($rawF, 'quarter') !== false) {
                $normF = 'Quarterly';
            } elseif (stripos($rawF, 'semi') !== false) {
                $normF = 'Semi-Annual';
            } elseif (stripos($rawF, 'annual') !== false || stripos($rawF, 'year') !== false) {
                $normF = 'Annual';
            }
            if ($billingFreq === '' || ($billingFreq === 'One-Time' && $normF !== 'One-Time')) {
                $billingFreq = $normF;
                $billingDay  = max(1, min(28, (int)($pfMap[$code]['billing_day_of_month'] ?? 20)));
                $dueDay      = max(1, min(28, (int)($pfMap[$code]['due_day_of_month'] ?? 5)));
            }
        }
        if (!in_array($billingFreq, $allowedFreqs, true)) {
            $billingFreq = (stripos($nature, 'monthly') !== false || stripos($contractType, 'retainer') !== false) ? 'Monthly' : 'One-Time';
        }
        $nextBillDate = ($billingFreq !== 'One-Time')
            ? (date('Y-m-') . str_pad((string)$billingDay, 2, '0', STR_PAD_LEFT))
            : '';

        // Parse Multiple Client Advances (Always 100% Full Payment — Separate from PF)
        $proposalAdvances = [];
        $advancesTotal = 0.0;
        $rawAdvJson = trim((string)($_POST['proposal_advances_json'] ?? ''));
        if ($rawAdvJson !== '') {
            $decAdv = json_decode($rawAdvJson, true);
            if (is_array($decAdv)) {
                if (!isset($store['advance_categories']) || !is_array($store['advance_categories'])) {
                    $store['advance_categories'] = [
                        'SEC Filing Fee', 'BIR Tax / Documentary Stamp Tax', "LGU / Mayor's Permit Fee",
                        'Notarial / Legal Fee', 'SSS / PhilHealth / Pag-IBIG Contribution',
                        'Transportation / Messenger', 'Courier / Printing'
                    ];
                }
                foreach ($decAdv as $av) {
                    $aCat  = trim((string)($av['category'] ?? ''));
                    $aDesc = trim((string)($av['description'] ?? ''));
                    $aAmt  = round((float)($av['amount'] ?? 0), 2);
                    if ($aAmt <= 0 || ($aCat === '' && $aDesc === '')) continue;
                    if ($aCat === '') $aCat = 'Client Advance';
                    if ($aDesc === '') $aDesc = $aCat;
                    $proposalAdvances[] = [
                        'category'    => $aCat,
                        'description' => $aDesc,
                        'amount'      => $aAmt,
                        'terms'       => '100% Full Payment',
                    ];
                    $advancesTotal += $aAmt;
                    if (!in_array($aCat, $store['advance_categories'], true)) {
                        $store['advance_categories'][] = $aCat;
                    }
                }
            }
        }

        $editRef = trim($_POST['edit_ref_no'] ?? '');
        $actorName  = trim((string)($me['name'] ?? ($_SESSION['user']['name'] ?? 'Employee')));
        $actorEmail = strtolower(trim((string)($me['email'] ?? ($_SESSION['user']['email'] ?? ''))));
        $actorUid   = (int)($me['id'] ?? ($_SESSION['user']['id'] ?? 0));

        if ($editRef !== '') {
            // Reapproval rule: Any changes to approved PF or Scope of Work require reapproval by Admin/Owner
            $editedClientName = $clientObj['company_name'] ?? '';
            foreach ($store['proposals'] as &$existing) {
                if ($existing['ref_no'] === $editRef) {
                    $existing['nature'] = $nature;
                    $existing['contract_type'] = $contractType;
                    $existing['service_codes'] = $codes;
                    $existing['scope_summary'] = implode(' + ', $summaries);
                    $existing['scope_details'] = implode(' | ', $details);
                    $existing['standard_pf'] = $stdTotal;
                    $existing['final_pf'] = $finalPf;
                    $existing['advances'] = $proposalAdvances;
                    $existing['advances_total'] = $advancesTotal;
                    $existing['billing_frequency'] = $billingFreq;
                    $existing['billing_day_of_month'] = $billingDay;
                    $existing['due_day_of_month'] = $dueDay;
                    $existing['next_billing_date'] = $nextBillDate;
                    $existing['is_negotiated'] = $isNegotiated;
                    $existing['status'] = 'For Approval';
                    $existing['approval_by'] = '';
                    $existing['approval_date'] = '';
                    $existing['updated_by_name'] = $actorName;
                    $existing['updated_by_email'] = $actorEmail;
                    if (empty($existing['created_by_email']) && $actorEmail !== '') {
                        $existing['created_by_email'] = $actorEmail;
                    }
                    if (empty($existing['created_by_name'])) {
                        $existing['created_by_name'] = $actorName;
                    }
                    if (empty($existing['created_by_id']) && $actorUid > 0) {
                        $existing['created_by_id'] = $actorUid;
                    }
                    $existing['admin_remarks'] = 'Modified PF/Scope of Work by ' . $actorName . ' — Automatically routed back to Kenneth Castillo for Reapproval.';
                    $editedClientName = (string)($existing['client_name'] ?? $editedClientName);
                    break;
                }
            }
            unset($existing);

            // Notify Admin(s) of proposal revision awaiting re-approval
            kmc_mkt_push_notification($store, [
                'audience'    => 'admin',
                'type'        => 'proposal_reapproval',
                'ref_no'      => $editRef,
                'client_name' => $editedClientName,
                'title'       => "Proposal Updated for Re-Approval: {$editRef}",
                'message'     => "{$actorName} updated PF/Scope for {$editedClientName} (PF: ₱" . number_format($finalPf, 2) . "). Ready for your review.",
                'actor_name'  => $actorName,
                'tab'         => 'view-approval-center',
            ]);
            kmc_mkt_save($store);

            $adminEmails = kmc_mkt_resolve_admin_emails($branding);
            $editNotifDetails = [
                'Reference No.' => $editRef,
                'Client'        => $editedClientName,
                'Updated By'    => $actorName,
                'Contract Type' => $contractType,
                'Scope of Work' => implode(' + ', $summaries),
                'Proposed PF'   => 'PHP ' . number_format($finalPf, 2) . ($advancesTotal > 0 ? ' + Client Advances PHP ' . number_format($advancesTotal, 2) : ''),
            ];
            $editFlashMsg = "Proposal [{$editRef}] updated (PF: ₱" . number_format($finalPf, 2) . ($advancesTotal > 0 ? " + Advances: ₱" . number_format($advancesTotal, 2) : '') . ") and resubmitted for Admin Approval!";
            $editRedirect = 'index.php?tab=view-approval-center&quick_pdf=' . urlencode($editRef) . '&flash=' . urlencode($editFlashMsg);

            register_shutdown_function(function () use ($adminEmails, $branding, $editRef, $editedClientName, $editNotifDetails, $mktDashboardBaseUrl) {
                @ignore_user_abort(true);
                if (function_exists('fastcgi_finish_request')) {
                    @fastcgi_finish_request();
                }
                try {
                    kmc_mkt_send_proposal_notif_email(
                        $adminEmails, $branding,
                        "[For Re-Approval] Proposal {$editRef} — {$editedClientName}",
                        "Proposal Updated — Re-Approval Required", "For Approval", "#d97706",
                        $editNotifDetails, $mktDashboardBaseUrl . '?tab=view-approval-center', 'Review in Approval Center'
                    );
                } catch (Throwable $e) {}
            });
            header('Location: ' . $editRedirect);
            exit;
        } else {
            $nextNum = 2026110 + count($store['proposals']) + 1;
            $refNo = $prefix . '-' . $nextNum;
            $preparedBy = trim($_POST['prepared_by'] ?? ($clientObj['assigned_specialist'] ?? 'Angel'));

            $newProp = [
                'ref_no'           => $refNo,
                'client_id'        => $clientObj['id'],
                'client_name'      => $clientObj['company_name'],
                'client_email'     => $clientObj['email'],
                'nature'           => $nature,
                'contract_type'    => $contractType,
                'scope_summary'    => implode(' + ', $summaries),
                'service_codes'    => $codes,
                'scope_details'    => implode(' | ', $details),
                'standard_pf'          => $stdTotal,
                'final_pf'             => $finalPf,
                'advances'             => $proposalAdvances,
                'advances_total'       => $advancesTotal,
                'is_negotiated'        => $isNegotiated,
                'billing_frequency'    => $billingFreq,
                'billing_day_of_month' => $billingDay,
                'due_day_of_month'     => $dueDay,
                'next_billing_date'    => $nextBillDate,
                'prepared_by'          => $preparedBy,
                'created_by_id'        => $actorUid,
                'created_by_name'      => $actorName,
                'created_by_email'     => $actorEmail,
                'status'               => 'For Approval',
                'approval_by'          => '',
                'approval_date'        => '',
                'admin_remarks'        => $isNegotiated
                    ? "Special / Negotiated PF (₱" . number_format($finalPf) . " vs Standard ₱" . number_format($stdTotal) . ") prepared by {$preparedBy} — Requires Owner / Admin approval."
                    : "Prepared by {$preparedBy} ({$contractType} • {$billingFreq}) — Pending Owner / Admin approval.",
                'email_sent_at'    => '',
                'created_at'       => date('Y-m-d'),
            ];
            array_unshift($store['proposals'], $newProp);

            // Notify Admin(s) of new proposal awaiting approval
            kmc_mkt_push_notification($store, [
                'audience'    => 'admin',
                'type'        => 'proposal_created',
                'ref_no'      => $refNo,
                'client_name' => $clientObj['company_name'],
                'title'       => "New Proposal for Approval: {$refNo}",
                'message'     => "{$actorName} (Specialist: {$preparedBy}) created proposal {$refNo} for {$clientObj['company_name']} — ₱" . number_format($finalPf, 2) . ".",
                'actor_name'  => $actorName,
                'tab'         => 'view-approval-center',
            ]);
            kmc_mkt_save($store);

            $adminEmails = kmc_mkt_resolve_admin_emails($branding);
            $notifDetails = [
                'Reference No.' => $refNo,
                'Client'        => $clientObj['company_name'],
                'Created By'    => $actorName . ($preparedBy !== '' && strcasecmp($actorName, $preparedBy) !== 0 ? " (Specialist: {$preparedBy})" : ''),
                'Contract Type' => $contractType,
                'Scope of Work' => implode(' + ', $summaries),
                'Proposed PF'   => 'PHP ' . number_format($finalPf, 2) . ($advancesTotal > 0 ? ' + Client Advances PHP ' . number_format($advancesTotal, 2) : ''),
            ];
            $flashMsg = "Automated Proposal [{$refNo}] generated for {$clientObj['company_name']} (PF: ₱" . number_format($finalPf, 2) . ($advancesTotal > 0 ? " + Advances: ₱" . number_format($advancesTotal, 2) : '') . ") — Admin notified for Approval!";
            $redirectUrl = 'index.php?tab=view-approval-center&quick_pdf=' . urlencode($refNo) . '&flash=' . urlencode($flashMsg);

            // Send instant HTTP redirect first, then dispatch SMTP email in shutdown so user never waits!
            register_shutdown_function(function () use ($adminEmails, $branding, $refNo, $clientObj, $notifDetails, $mktDashboardBaseUrl) {
                @ignore_user_abort(true);
                if (function_exists('fastcgi_finish_request')) {
                    @fastcgi_finish_request();
                }
                try {
                    kmc_mkt_send_proposal_notif_email(
                        $adminEmails, $branding,
                        "[New Proposal for Approval] {$refNo} — {$clientObj['company_name']}",
                        "New Marketing Proposal Awaiting Approval", "For Approval", "#2563eb",
                        $notifDetails, $mktDashboardBaseUrl . '?tab=view-approval-center', 'Open Approval Center'
                    );
                } catch (Throwable $e) {}
            });
            header('Location: ' . $redirectUrl);
            exit;
        }
    }

    // 3. Admin (Kenneth Castillo) Approval Decision: Approve, Return for Revision, or Reject
    elseif ($act === 'admin_decision') {
        if (!$isAdmin) {
            $flash = 'Access Denied: Only Kenneth Castillo (Admin) has final proposal approval authority.';
            $flashType = 'err';
        } else {
            $refNo = trim($_POST['ref_no'] ?? '');
            $decision = trim($_POST['decision'] ?? 'Approved');
            $remarks = trim($_POST['admin_remarks'] ?? '');
            $decidedProp = null;
            foreach ($store['proposals'] as &$p) {
                if ($p['ref_no'] === $refNo) {
                    $p['status'] = $decision;
                    $p['approval_by'] = $me['name'];
                    $p['approval_date'] = date('Y-m-d H:i');
                    if ($remarks !== '') {
                        $p['admin_remarks'] = $remarks;
                    } elseif ($decision === 'Approved') {
                        $p['admin_remarks'] = 'Approved by ' . $me['name'] . '. Unlocked for client email dispatch.';
                    } elseif ($decision === 'Draft / For Revision') {
                        $p['admin_remarks'] = 'Returned for Revision by ' . $me['name'] . '. Please review scope/PF.';
                    } else {
                        $p['admin_remarks'] = 'Rejected / Declined by ' . $me['name'] . '.';
                    }
                    $decidedProp = $p;
                    break;
                }
            }
            unset($p);

            if ($decidedProp !== null) {
                $empEmail = kmc_mkt_resolve_employee_email($decidedProp);
                $empName  = (string)($decidedProp['created_by_name'] ?? ($decidedProp['prepared_by'] ?? 'Marketing Specialist'));
                $empUid   = (int)($decidedProp['created_by_id'] ?? 0);
                $clientNm = (string)($decidedProp['client_name'] ?? '');
                $finalRemarks = (string)($decidedProp['admin_remarks'] ?? '');

                if ($decision === 'Approved') {
                    $nType  = 'proposal_approved';
                    $nTitle = "Proposal Approved: {$refNo}";
                    $nBadge = 'Approved';
                    $nColor = '#16a34a';
                    $nMsg   = "{$me['name']} APPROVED proposal {$refNo} ({$clientNm}). Remarks: {$finalRemarks}";
                } elseif ($decision === 'Draft / For Revision') {
                    $nType  = 'proposal_revision';
                    $nTitle = "Proposal Returned for Revision: {$refNo}";
                    $nBadge = 'For Revision';
                    $nColor = '#d97706';
                    $nMsg   = "{$me['name']} returned proposal {$refNo} ({$clientNm}) for REVISION. Remarks: {$finalRemarks}";
                } else {
                    $nType  = 'proposal_rejected';
                    $nTitle = "Proposal Rejected: {$refNo}";
                    $nBadge = 'Rejected / Declined';
                    $nColor = '#dc2626';
                    $nMsg   = "{$me['name']} REJECTED proposal {$refNo} ({$clientNm}). Remarks: {$finalRemarks}";
                }

                // Notify the employee who created / prepared the proposal
                kmc_mkt_push_notification($store, [
                    'audience'       => 'employee',
                    'target_email'   => $empEmail,
                    'target_name'    => $empName,
                    'target_user_id' => $empUid,
                    'type'           => $nType,
                    'ref_no'         => $refNo,
                    'client_name'    => $clientNm,
                    'title'          => $nTitle,
                    'message'        => $nMsg,
                    'actor_name'     => (string)$me['name'],
                    'tab'            => 'view-proposal-monitoring',
                ]);

                if ($empEmail !== '') {
                    kmc_mkt_send_proposal_notif_email(
                        [$empEmail],
                        $branding,
                        "[{$nBadge}] Proposal {$refNo} — {$clientNm}",
                        $nTitle,
                        $nBadge,
                        $nColor,
                        [
                            'Reference No.' => $refNo,
                            'Client'        => $clientNm,
                            'Decision'      => $nBadge,
                            'Reviewed By'   => (string)$me['name'],
                            'Admin Remarks' => $finalRemarks,
                        ],
                        $mktDashboardBaseUrl . '?tab=view-proposal-monitoring',
                        'View Proposal in Dashboard'
                    );
                }
            }

            kmc_mkt_save($store);
            $flash = "Admin Decision Recorded: Proposal [{$refNo}] marked as [{$decision}] by {$me['name']} — Employee has been notified.";
        }
    }

    // 4. Email Approved Proposal to Client via SMTP (Strictly Blocked if not Approved)
    elseif ($act === 'save_proposal_email_settings') {
        $store['email_settings'] = [
            'from_name'       => trim((string)($_POST['default_from_name'] ?? 'K.M. Castillo Tax and Accounting Services')) ?: 'K.M. Castillo Tax and Accounting Services',
            'default_cc'      => trim((string)($_POST['default_cc'] ?? '')),
            'default_subject' => trim((string)($_POST['default_subject'] ?? 'Official Engagement Proposal ({ref_no}) - {client_name}')),
            'default_message' => trim((string)($_POST['default_message'] ?? '')),
        ];
        kmc_mkt_save($store);
        $flash = 'Proposal Email Default Settings saved!';
        $activeTab = trim((string)($_POST['return_tab'] ?? 'view-proposal-monitoring')) ?: 'view-proposal-monitoring';
    }

    elseif ($act === 'send_proposal_email') {
        $refNo      = trim($_POST['ref_no'] ?? '');
        $overrideTo = trim($_POST['to_email'] ?? '');
        $ccInput    = array_key_exists('cc_emails', $_POST)
            ? trim((string)$_POST['cc_emails'])
            : trim((string)($store['email_settings']['default_cc'] ?? ''));
        $customSubj = trim($_POST['custom_subject'] ?? '');
        $customNote = trim($_POST['custom_note'] ?? '');
        $fromName   = trim((string)($store['email_settings']['from_name'] ?? ($branding['company_name'] ?? 'K.M. Castillo Tax and Accounting Services')));
        foreach ($store['proposals'] as &$p) {
            if ($p['ref_no'] === $refNo) {
                if (!in_array($p['status'], ['Approved', 'Sent', 'For Follow-up', 'Pending Docs'], true)) {
                    $flash = "Blocked: Proposal [{$refNo}] cannot be emailed until approved by Owner / Administrator!";
                    $flashType = 'err';
                    break;
                }
                $targetEmail = ($overrideTo !== '' && filter_var($overrideTo, FILTER_VALIDATE_EMAIL))
                    ? $overrideTo
                    : trim((string)($p['client_email'] ?? ''));
                if ($targetEmail === '' || !filter_var($targetEmail, FILTER_VALIDATE_EMAIL)) {
                    $flash = "Please enter a valid client email address before sending Proposal [{$refNo}].";
                    $flashType = 'err';
                    break;
                }
                // Persist updated email on proposal & client profile
                $p['client_email'] = $targetEmail;
                foreach ($store['clients'] as &$clRec) {
                    if (($clRec['id'] ?? '') === ($p['client_id'] ?? '') || strcasecmp((string)($clRec['company_name'] ?? ''), (string)($p['client_name'] ?? '')) === 0) {
                        if (empty($clRec['email']) || $overrideTo !== '') {
                            $clRec['email'] = $targetEmail;
                        }
                        break;
                    }
                }
                unset($clRec);

                // Include direct contract/proposal PDF link + dynamic branding in email
                $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
                $host   = $_SERVER['HTTP_HOST'] ?? 'localhost';
                $dirUri = rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/CRM_and_Proposal_Pipeline/index.php'), '/\\');
                $contractUrl = $scheme . '://' . $host . $dirUri . '/proposal_pdf.php?ref=' . urlencode($p['ref_no']);

                $subject = $customSubj !== '' ? $customSubj : "Official Engagement Proposal ({$p['ref_no']}) - {$branding['company_name']}";
                $noteHtml = $customNote !== ''
                    ? "<p style='background:#eff6ff;border-left:3px solid #1d4ed8;padding:10px 12px;border-radius:6px;font-size:13px;color:#1e3a8a;'>" . nl2br(htmlspecialchars($customNote)) . "</p>"
                    : '';
                $htmlBody = "<div style='font-family:Segoe UI,Arial,sans-serif;color:#0f172a;max-width:640px;'>"
                    . "<h2 style='color:#0d1e3a;margin-bottom:4px;'>" . htmlspecialchars($branding['company_name']) . "</h2>"
                    . "<p style='color:#475569;font-size:13px;margin-top:0;'>Official Engagement Proposal &bull; Ref No: <b>{$p['ref_no']}</b></p>"
                    . "<p>Dear <b>" . htmlspecialchars($p['client_name']) . "</b>,</p>"
                    . "<p>Greetings from <b>" . htmlspecialchars($branding['company_name']) . "</b>! Please find below our approved Engagement Proposal for <b>" . htmlspecialchars($p['scope_summary']) . "</b>:</p>"
                    . $noteHtml
                    . "<table style='width:100%;border-collapse:collapse;margin:14px 0;font-size:13px;'>"
                    . "<tr style='background:#0d1e3a;color:#fff;'><th style='padding:8px;text-align:left;'>Scope of Work</th><th style='padding:8px;text-align:right;'>Agreed PF</th></tr>"
                    . "<tr><td style='padding:10px;border:1px solid #cbd5e1;'><b>" . htmlspecialchars($p['scope_summary']) . "</b><br><small>" . htmlspecialchars($p['scope_details']) . "</small></td>"
                    . "<td style='padding:10px;border:1px solid #cbd5e1;text-align:right;font-weight:700;'>PHP " . number_format((float)$p['final_pf'], 2) . "</td></tr>"
                    . "</table>"
                    . "<p style='margin:16px 0;'><a href='" . htmlspecialchars($contractUrl) . "' style='display:inline-block;background:#1e3a8a;color:#fff;padding:10px 18px;border-radius:6px;text-decoration:none;font-weight:700;'>&#128196; View / Print Official Engagement Proposal (PDF)</a></p>"
                    . "<p style='font-size:12.5px;color:#334155;'>Approved by: <b>" . htmlspecialchars($branding['approver_name']) . " (" . htmlspecialchars($branding['approver_title']) . ")</b><br>Prepared by: <b>" . htmlspecialchars($p['prepared_by']) . " (Marketing Team)</b></p>"
                    . "</div>";
                $plainBody = "Engagement Proposal {$p['ref_no']} for {$p['client_name']} - Scope: {$p['scope_summary']} - Agreed PF: PHP " . number_format((float)$p['final_pf'], 2) . "\n" . ($customNote !== '' ? "Note: {$customNote}\n" : '') . "Proposal PDF Link: {$contractUrl}";

                $smtpOpts = ['from_name' => $fromName];
                if ($ccInput !== '') {
                    $smtpOpts['cc'] = $ccInput;
                }
                $res = kmc_send_smtp_email($smtpOpts, $targetEmail, $subject, $htmlBody, $plainBody);
                $p['status'] = 'Sent';
                $p['email_sent_at'] = date('Y-m-d H:i');

                $ccNote = $ccInput !== '' ? " (CC: {$ccInput})" : '';
                array_unshift($store['followups'], [
                    'id'              => 'FUP-' . strtoupper(substr(bin2hex(random_bytes(2)), 0, 4)),
                    'ref_no'          => $p['ref_no'],
                    'date_badge'      => date('M j', strtotime('+3 days')),
                    'due_date'        => date('Y-m-d', strtotime('+3 days')),
                    'client_name'     => $p['client_name'],
                    'remarks'         => 'Follow-up on sent ' . ($p['contract_type'] ?? 'proposal') . ' (' . $p['scope_summary'] . ')',
                    'assigned_to'     => $p['prepared_by'],
                    'status'          => 'For Follow-up',
                    'client_response' => 'Approved proposal emailed to ' . $targetEmail . $ccNote . '; awaiting client signed conforme.',
                ]);

                kmc_mkt_save($store);
                $flash = "Approved Proposal [{$refNo}] emailed to {$targetEmail}{$ccNote} — " . ($res['message'] ?? $res['error'] ?? 'Sent') . " and scheduled in Follow-up Tracker!";
                break;
            }
        }
        unset($p);
        $activeTab = trim((string)($_POST['return_tab'] ?? 'view-proposal-monitoring')) ?: 'view-proposal-monitoring';
    }

    // 5. Log Client Follow-up / Mark Client as Engaged or Declined
    elseif ($act === 'update_followup') {
        $refNo = trim($_POST['ref_no'] ?? '');
        $newStatus = trim($_POST['new_status'] ?? 'For Follow-up');
        $response = trim($_POST['client_response'] ?? '');
        $assigned = trim($_POST['assigned_to'] ?? $me['name']);
        $dueDate = trim($_POST['due_date'] ?? date('Y-m-d', strtotime('+2 days')));

        $clientName = 'Client';
        $blockedEngagement = false;
        $engagedProp = null;
        foreach ($store['proposals'] as &$p) {
            if ($p['ref_no'] === $refNo) {
                $clientName = $p['client_name'];
                // MKT-G5: Prevent transitioning unapproved proposals directly to Engaged
                if ($newStatus === 'Engaged' && in_array($p['status'], ['For Approval', 'Draft / For Revision', 'Declined'], true)) {
                    $blockedEngagement = true;
                    $flash = "Blocked: Proposal [{$refNo}] is currently [{$p['status']}] and must be approved by {$branding['approver_name']} before it can be marked Engaged.";
                    $flashType = 'err';
                    break;
                }
                if (in_array($newStatus, ['Engaged', 'Declined', 'For Follow-up', 'Pending Docs'], true)) {
                    $p['status'] = $newStatus;
                    if ($newStatus === 'Engaged') {
                        $engagedProp = $p;
                    }
                }
                break;
            }
        }
        unset($p);

        if (!$blockedEngagement) {
        $updatedExisting = false;
        foreach ($store['followups'] as &$f) {
            if ($f['ref_no'] === $refNo) {
                $f['status'] = $newStatus;
                $f['assigned_to'] = $assigned;
                $f['due_date'] = $dueDate;
                $f['date_badge'] = date('M j', strtotime($dueDate));
                if ($response !== '') {
                    $f['client_response'] = $response;
                }
                $updatedExisting = true;
                break;
            }
        }
        unset($f);

        if (!$updatedExisting) {
            array_unshift($store['followups'], [
                'id'              => 'FUP-' . strtoupper(substr(bin2hex(random_bytes(2)), 0, 4)),
                'ref_no'          => $refNo,
                'date_badge'      => date('M j', strtotime($dueDate)),
                'due_date'        => $dueDate,
                'client_name'     => $clientName,
                'remarks'         => 'Follow-up logged by ' . $assigned,
                'assigned_to'     => $assigned,
                'status'          => $newStatus,
                'client_response' => $response ?: 'Follow-up recorded.',
            ]);
        }

        // Automatically qualify Client inquiry status when Proposal becomes ENGAGED
        if ($newStatus === 'Engaged' && $engagedProp) {
            $engCid  = (string)($engagedProp['client_id'] ?? '');
            $engName = (string)($engagedProp['client_name'] ?? $clientName);
            foreach ($store['clients'] as &$clItem) {
                if (($engCid !== '' && (string)($clItem['id'] ?? '') === $engCid)
                    || ($engName !== '' && strcasecmp((string)($clItem['company_name'] ?? ''), $engName) === 0)
                ) {
                    $clItem['status'] = 'Qualified';
                    break;
                }
            }
            unset($clItem);
        }

        kmc_mkt_save($store);

        // Automated Turnover when Status becomes ENGAGED -> One Engagement ID & One Client Database -> Billing + Operations
        if ($newStatus === 'Engaged' && $engagedProp) {
            $alreadyTov = false;
            foreach ($store['turnovers'] as $et) {
                if (($et['ref_no'] ?? '') === $refNo) {
                    $alreadyTov = true;
                    break;
                }
            }
            if (!$alreadyTov) {
                $clientObj = null;
                foreach ($store['clients'] as $c) {
                    if ($c['id'] === ($engagedProp['client_id'] ?? '') || $c['company_name'] === $engagedProp['client_name']) {
                        $clientObj = $c;
                        break;
                    }
                }
                $corFile = trim((string)($clientObj['cor_file'] ?? ''));
                $otherDocs = trim((string)($clientObj['other_docs'] ?? ''));
                $natLow = strtolower((string)($engagedProp['nature'] ?? ''));
                $autoTeam = (strpos($natLow, 'audit') !== false)
                    ? 'Audit Department'
                    : ((strpos($natLow, 'month') !== false) ? 'Monthly Retainers Department' : 'Tax Department');

                array_unshift($store['turnovers'], [
                    'turnover_id'      => 'TOV-' . date('Y') . '-' . str_pad((string)(count($store['turnovers']) + 1), 3, '0', STR_PAD_LEFT),
                    'ref_no'           => $engagedProp['ref_no'],
                    'client_name'      => $engagedProp['client_name'],
                    'nature'           => $engagedProp['nature'],
                    'agreed_pf'        => (float)$engagedProp['final_pf'],
                    'scope_of_work'    => trim(($engagedProp['scope_summary'] ?? '') . ' — ' . ($engagedProp['scope_details'] ?? ''), ' —'),
                    'cor_attached'     => $corFile !== '' ? $corFile : 'Pending COR Upload',
                    'supporting_docs'  => 'Official Approved Proposal ' . $engagedProp['ref_no'] . ($otherDocs !== '' ? ', ' . $otherDocs : ''),
                    'conforme_file'    => '',
                    'endorsed_by'      => ($engagedProp['prepared_by'] ?? $me['name']) . ' (Auto-Turnover)',
                    'endorsed_to_team' => $autoTeam,
                    'endorsed_at'      => date('Y-m-d H:i'),
                    'ops_status'       => 'Auto-Turned Over to Billing & Operations',
                    'acknowledged_by'  => '',
                    'acknowledged_at'  => '',
                ]);
                kmc_mkt_save($store);

                // Push to shared Ecosystem Pipeline (Billing + Operations)
                $ecoState = kmc_get_state();
                $isSpec = strpos($natLow, 'audit') !== false || strpos($natLow, 'tax') !== false;
                array_unshift($ecoState['pipeline'], [
                    'id'                 => $engagedProp['ref_no'],
                    'client'             => $engagedProp['client_name'],
                    'channel'            => $clientObj['source'] ?? 'Automated Marketing Turnover',
                    'service'            => $engagedProp['scope_summary'] ?? $engagedProp['contract_type'] ?? 'Accounting Service',
                    'is_special_project' => $isSpec,
                    'fee'                => (float)$engagedProp['final_pf'],
                    'paid'               => 0,
                    'owner_override'     => false,
                    'assigned_team'      => $autoTeam,
                    'assignee'           => $engagedProp['prepared_by'] ?? $me['name'],
                    'priority_tag'       => 'URGENT',
                    'current_step'       => 6,
                    'status_label'       => 'Automated Turnover (' . $engagedProp['ref_no'] . ') — Queued for Billing Preparation & Operations Assignment',
                    'updated_at'         => date('Y-m-d H:i:s'),
                ]);
                kmc_add_notification($ecoState, 'billing', 'Automated Turnover', $engagedProp['client_name'], "New Engaged Proposal {$engagedProp['ref_no']} (PF: ₱" . number_format((float)$engagedProp['final_pf']) . "). Ready for Billing preparation & SOA.");
                kmc_add_notification($ecoState, 'onboarding', 'Automated Turnover', $engagedProp['client_name'], "New Engagement {$engagedProp['ref_no']} assigned to {$autoTeam}. Scope & client documents synced for service execution.");
                kmc_save_state($ecoState);

                // Auto-initialize QuickBooks client ledger
                try {
                    require_once __DIR__ . '/../Bookkeeping_and_Tax_Compliance/qbo_engine.php';
                    $qboStore = kmc_qbo_load_store();
                    if (!isset($qboStore['clients'][$engagedProp['client_name']])) {
                        $qboStore['clients'][$engagedProp['client_name']] = kmc_qbo_seed_transactions($engagedProp['client_name']);
                        kmc_qbo_save_store($qboStore);
                    }
                } catch (Throwable $e) {}
            }

            // Live-sync One Engagement ID & One Client Database into KMC Operations + Billing MySQL tables immediately
            try {
                if (function_exists('kmc_pdo')) {
                    $opsPdo = kmc_pdo();
                    if ($opsPdo instanceof PDO) {
                        require_once __DIR__ . '/../KMC_Operations/ops_engine.php';
                        if (function_exists('ops_sync_external_portals')) {
                            ops_sync_external_portals($opsPdo, [
                                'id'   => (int)($me['id'] ?? 0),
                                'name' => (string)($me['name'] ?? 'Marketing'),
                            ]);
                        }
                        // Sync Proposal Client Advances (100% Full Payment) directly into Billing & Collection + Client Portfolio
                        $propAdvs = is_array($prop['advances'] ?? null) ? $prop['advances'] : [];
                        if (!empty($propAdvs)) {
                            $stBFind = $opsPdo->prepare("SELECT b.id, b.engagement_id, b.client_id FROM ops_billing_ledger b JOIN ops_engagements e ON e.id = b.engagement_id WHERE e.ref_no = ? ORDER BY b.id DESC LIMIT 1");
                            $stBFind->execute([(string)$prop['ref_no']]);
                            $bHit = $stBFind->fetch(PDO::FETCH_ASSOC);
                            if ($bHit) {
                                $bIdHit = (int)$bHit['id'];
                                $eIdHit = (int)$bHit['engagement_id'];
                                $cIdHit = (int)$bHit['client_id'];
                                $insAdv = $opsPdo->prepare("INSERT INTO billing_advances (billing_id, engagement_id, client_id, category, description, amount, receipt_ref, status, added_by, added_by_name) VALUES (?, ?, ?, ?, ?, ?, ?, 'Validated', ?, ?)");
                                foreach ($propAdvs as $pa) {
                                    $paAmt = round((float)($pa['amount'] ?? 0), 2);
                                    if ($paAmt <= 0) continue;
                                    $insAdv->execute([$bIdHit, $eIdHit, $cIdHit, (string)($pa['category'] ?? 'Client Advance'), (string)($pa['description'] ?? 'Proposal Advance'), $paAmt, (string)$prop['ref_no'], (int)($me['id'] ?? 0), (string)($me['name'] ?? 'Marketing')]);
                                }
                                $sumAdv = (float)$opsPdo->query("SELECT COALESCE(SUM(amount), 0) FROM billing_advances WHERE billing_id = {$bIdHit} AND status <> 'Disputed'")->fetchColumn();
                                $advRows = $opsPdo->query("SELECT description, amount FROM billing_advances WHERE billing_id = {$bIdHit} AND status <> 'Disputed' ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
                                $advNoteStr = implode(' | ', array_map(fn($x) => $x['description'] . ' (₱' . number_format((float)$x['amount'], 2) . ')', $advRows));
                                $opsPdo->prepare('UPDATE ops_billing_ledger SET advances_amount=?, advances_note=? WHERE id=?')->execute([$sumAdv, $advNoteStr, $bIdHit]);
                            }
                        }
                    }
                }
            } catch (Throwable $e) {}

            $flash = "Proposal [{$refNo}] ({$clientName}) marked ENGAGED — Automated Turnover completed! Live-synced to Billing (for SOA preparation) and Operations (for team assignment) under One Engagement ID.";
        } else {
            $flash = "Follow-up for [{$refNo}] ({$clientName}) updated to [{$newStatus}].";
        }
        }
    }

    // 6. Operations Turnover (Endorse Engaged Proposal, COR, Supporting Docs, Agreed PF & Scope to Operations, Billing & Bookkeeping)
    elseif ($act === 'endorse_turnover') {
        $refNo = trim($_POST['ref_no'] ?? '');
        $targetTeam = trim($_POST['endorsed_to_team'] ?? 'Tax Department');

        // MKT-G3: Block duplicate turnover for same ref_no
        $alreadyTurnedOver = false;
        foreach ($store['turnovers'] as $existingTov) {
            if (($existingTov['ref_no'] ?? '') === $refNo) {
                $alreadyTurnedOver = true;
                break;
            }
        }

        $prop = null;
        $blockedTurnover = false;
        if ($alreadyTurnedOver) {
            $blockedTurnover = true;
            $flash = "Blocked: Proposal [{$refNo}] has already been endorsed to Operations. Duplicate turnovers are not allowed.";
            $flashType = 'err';
        } else {
            foreach ($store['proposals'] as &$p) {
                if ($p['ref_no'] === $refNo) {
                    // MKT-G3: Require Owner-approved status before endorsement
                    if (!in_array($p['status'], ['Approved', 'Sent', 'For Follow-up', 'Engaged'], true)) {
                        $blockedTurnover = true;
                        $flash = "Blocked: Proposal [{$refNo}] is [{$p['status']}] and cannot be endorsed to Operations until approved by {$branding['approver_name']}!";
                        $flashType = 'err';
                        break;
                    }
                    $p['status'] = 'Engaged';
                    $prop = $p;
                    break;
                }
            }
            unset($p);
        }

        if ($prop && !$blockedTurnover) {
            $clientObj = null;
            foreach ($store['clients'] as $c) {
                if ($c['id'] === ($prop['client_id'] ?? '') || $c['company_name'] === $prop['client_name']) {
                    $clientObj = $c;
                    break;
                }
            }
            $corFile = trim((string)($clientObj['cor_file'] ?? ''));
            $otherDocs = trim((string)($clientObj['other_docs'] ?? ''));

            // MKT-G3: Optional signed Client Conforme upload
            $conformeFile = '';
            if (!empty($_FILES['conforme_file']['name']) && $_FILES['conforme_file']['error'] === UPLOAD_ERR_OK) {
                if (!is_dir(KMC_MKT_UPLOAD_DIR)) {
                    @mkdir(KMC_MKT_UPLOAD_DIR, 0775, true);
                }
                $safeConf = 'CONFORME_' . time() . '_' . preg_replace('/[^A-Za-z0-9._-]/', '_', basename($_FILES['conforme_file']['name']));
                if (@move_uploaded_file($_FILES['conforme_file']['tmp_name'], KMC_MKT_UPLOAD_DIR . '/' . $safeConf)) {
                    $conformeFile = $safeConf;
                }
            }

            $newTurnover = [
                'turnover_id'      => 'TOV-' . date('Y') . '-' . str_pad((string)(count($store['turnovers']) + 1), 3, '0', STR_PAD_LEFT),
                'ref_no'           => $prop['ref_no'],
                'client_name'      => $prop['client_name'],
                'nature'           => $prop['nature'],
                'agreed_pf'        => (float)$prop['final_pf'],
                'scope_of_work'    => $prop['scope_summary'] . ' — ' . $prop['scope_details'],
                'cor_attached'     => $corFile !== '' ? $corFile : 'Pending COR Upload',
                'supporting_docs'  => 'Official Approved Proposal ' . $prop['ref_no'] . ($otherDocs !== '' ? ', ' . $otherDocs : ''),
                'conforme_file'    => $conformeFile,
                'endorsed_by'      => $prop['prepared_by'] . ' (Marketing)',
                'endorsed_to_team' => $targetTeam,
                'endorsed_at'      => date('Y-m-d H:i'),
                'ops_status'       => 'Pending Operations Acknowledgment',
                'acknowledged_by'  => '',
                'acknowledged_at'  => '',
            ];
            array_unshift($store['turnovers'], $newTurnover);
            kmc_mkt_save($store);

            // Push directly to shared KMC Ecosystem Pipeline (Billing Step 6, Operations Step 8, Scheduling & QuickBooks)
            $ecoState = kmc_get_state();
            $isSpec = stripos($prop['nature'], 'Audit') !== false || stripos($prop['nature'], 'Tax Department') !== false;
            array_unshift($ecoState['pipeline'], [
                'id'                 => $prop['ref_no'],
                'client'             => $prop['client_name'],
                'channel'            => $clientObj['source'] ?? 'Marketing Turnover',
                'service'            => $prop['scope_summary'],
                'is_special_project' => $isSpec,
                'fee'                => (float)$prop['final_pf'],
                'paid'               => 0,
                'owner_override'     => false,
                'assigned_team'      => $targetTeam,
                'assignee'           => $prop['prepared_by'],
                'priority_tag'       => 'URGENT',
                'current_step'       => 6,
                'status_label'       => 'Step 6: Endorsed from Marketing (' . $prop['ref_no'] . ') — Ready for Billing SOA & Operations Turnover',
                'updated_at'         => date('Y-m-d H:i:s'),
            ]);
            kmc_add_notification($ecoState, 'billing', 'Marketing Module', $prop['client_name'], "Engaged Proposal {$prop['ref_no']} (PF: ₱" . number_format((float)$prop['final_pf']) . ") endorsed by {$prop['prepared_by']}. Please issue SOA.");
            kmc_add_notification($ecoState, 'onboarding', 'Marketing Module', $prop['client_name'], "Operations Turnover Package ({$prop['ref_no']}, COR: {$corFile}) endorsed to {$targetTeam}. Please acknowledge receipt.");
            kmc_add_notification($ecoState, 'scheduling', 'Marketing Module', $prop['client_name'], "New Engaged Client ({$prop['client_name']}) turned over to {$targetTeam}. Please schedule kickoff meeting.");
            kmc_save_state($ecoState);

            // Also auto-initialize client ledger in QuickBooks Bookkeeping Engine so no duplicate encoding is needed
            require_once __DIR__ . '/../Bookkeeping_and_Tax_Compliance/qbo_engine.php';
            $qboStore = kmc_qbo_load_store();
            if (!isset($qboStore['clients'][$prop['client_name']])) {
                $qboStore['clients'][$prop['client_name']] = kmc_qbo_seed_transactions($prop['client_name']);
                kmc_qbo_save_store($qboStore);
            }

            // Live-sync One Engagement ID & One Client Database into KMC Operations + Billing MySQL tables immediately
            try {
                if (function_exists('kmc_pdo')) {
                    $opsPdo = kmc_pdo();
                    if ($opsPdo instanceof PDO) {
                        require_once __DIR__ . '/../KMC_Operations/ops_engine.php';
                        if (function_exists('ops_sync_external_portals')) {
                            ops_sync_external_portals($opsPdo, [
                                'id'   => (int)($me['id'] ?? 0),
                                'name' => (string)($me['name'] ?? 'Marketing'),
                            ]);
                        }
                        // Sync Proposal Client Advances (100% Full Payment) directly into Billing & Collection + Client Portfolio
                        $propAdvs = is_array($prop['advances'] ?? null) ? $prop['advances'] : [];
                        if (!empty($propAdvs)) {
                            $stBFind = $opsPdo->prepare("SELECT b.id, b.engagement_id, b.client_id FROM ops_billing_ledger b JOIN ops_engagements e ON e.id = b.engagement_id WHERE e.ref_no = ? ORDER BY b.id DESC LIMIT 1");
                            $stBFind->execute([(string)$prop['ref_no']]);
                            $bHit = $stBFind->fetch(PDO::FETCH_ASSOC);
                            if ($bHit) {
                                $bIdHit = (int)$bHit['id'];
                                $eIdHit = (int)$bHit['engagement_id'];
                                $cIdHit = (int)$bHit['client_id'];
                                $insAdv = $opsPdo->prepare("INSERT INTO billing_advances (billing_id, engagement_id, client_id, category, description, amount, receipt_ref, status, added_by, added_by_name) VALUES (?, ?, ?, ?, ?, ?, ?, 'Validated', ?, ?)");
                                foreach ($propAdvs as $pa) {
                                    $paAmt = round((float)($pa['amount'] ?? 0), 2);
                                    if ($paAmt <= 0) continue;
                                    $insAdv->execute([$bIdHit, $eIdHit, $cIdHit, (string)($pa['category'] ?? 'Client Advance'), (string)($pa['description'] ?? 'Proposal Advance'), $paAmt, (string)$prop['ref_no'], (int)($me['id'] ?? 0), (string)($me['name'] ?? 'Marketing')]);
                                }
                                $sumAdv = (float)$opsPdo->query("SELECT COALESCE(SUM(amount), 0) FROM billing_advances WHERE billing_id = {$bIdHit} AND status <> 'Disputed'")->fetchColumn();
                                $advRows = $opsPdo->query("SELECT description, amount FROM billing_advances WHERE billing_id = {$bIdHit} AND status <> 'Disputed' ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
                                $advNoteStr = implode(' | ', array_map(fn($x) => $x['description'] . ' (₱' . number_format((float)$x['amount'], 2) . ')', $advRows));
                                $opsPdo->prepare('UPDATE ops_billing_ledger SET advances_amount=?, advances_note=? WHERE id=?')->execute([$sumAdv, $advNoteStr, $bIdHit]);
                            }
                        }
                    }
                }
            } catch (Throwable $e) {}

            $flash = "Operations Turnover Package for [{$prop['client_name']}] ({$prop['ref_no']}) endorsed to {$targetTeam} and live-synced with Billing/SOA, Operations, Onboarding & QuickBooks!";
        }
    }

    // 7. Operations Acknowledgment of Turnover
    elseif ($act === 'acknowledge_turnover') {
        $tovId = trim($_POST['turnover_id'] ?? '');
        foreach ($store['turnovers'] as &$t) {
            if ($t['turnover_id'] === $tovId) {
                $t['ops_status'] = 'Acknowledged by Operations';
                $t['acknowledged_by'] = $me['name'] . ' (' . $me['designation'] . ')';
                $t['acknowledged_at'] = date('Y-m-d H:i');
                break;
            }
        }
        unset($t);
        kmc_mkt_save($store);
        $flash = "Operations Receipt Acknowledged for Turnover [{$tovId}] by {$me['name']}.";
    }

    // 8. Admin Master PF Price List Update (Kenneth Castillo Only)
    elseif ($act === 'save_master_pf') {
        if (!$isAdmin) {
            $flash = 'Access Denied: Only Kenneth Castillo (Admin) can modify standard Master PF rates and Scope of Work.';
            $flashType = 'err';
        } else {
            $code = strtoupper(trim($_POST['pf_code'] ?? ''));
            $cat = trim($_POST['pf_category'] ?? 'Tax Department (includes LOA and SEC)');
            $subType = trim($_POST['pf_sub_type'] ?? 'Tax Department Proposal');
            $spec = trim($_POST['pf_specialist'] ?? 'Kayla');
            $name = trim($_POST['pf_name'] ?? '');
            $scope = trim($_POST['pf_scope'] ?? '');
            $rate = (float)($_POST['pf_rate'] ?? 10000);
            $allowedFreqs = ['One-Time', 'Monthly', 'Quarterly', 'Semi-Annual', 'Annual'];
            $freq = trim($_POST['pf_freq'] ?? 'Monthly');
            if (!in_array($freq, $allowedFreqs, true)) $freq = 'One-Time';
            $billDay = max(1, min(28, (int)($_POST['pf_bill_day'] ?? 20)));
            $dueDay  = max(1, min(28, (int)($_POST['pf_due_day'] ?? 5)));

            if ($code !== '' && $name !== '') {
                $prefixMap = [
                    'Audit' => 'KMC-AUD',
                    'Tax Department (includes LOA and SEC)' => 'KMC-TD',
                    'Monthly' => 'KMC-MON',
                ];
                $found = false;
                foreach ($store['master_pf'] as &$pf) {
                    if ($pf['code'] === $code) {
                        $pf['category'] = $cat;
                        $pf['sub_type'] = $subType;
                        $pf['default_specialist'] = $spec;
                        $pf['prefix'] = $prefixMap[$cat] ?? 'KMC-TD';
                        $pf['service_name'] = $name;
                        $pf['scope_of_work'] = $scope;
                        $pf['standard_pf'] = $rate;
                        $pf['billing_frequency'] = $freq;
                        $pf['billing_day_of_month'] = $billDay;
                        $pf['due_day_of_month'] = $dueDay;
                        $found = true;
                        break;
                    }
                }
                unset($pf);
                if (!$found) {
                    $store['master_pf'][] = [
                        'code' => $code,
                        'category' => $cat,
                        'sub_type' => $subType,
                        'default_specialist' => $spec,
                        'prefix' => $prefixMap[$cat] ?? 'KMC-TD',
                        'service_name' => $name,
                        'scope_of_work' => $scope,
                        'standard_pf' => $rate,
                        'billing_frequency' => $freq,
                        'billing_day_of_month' => $billDay,
                        'due_day_of_month' => $dueDay,
                        'is_special_project' => $cat !== 'Monthly',
                    ];
                }
                kmc_mkt_save($store);
                $flash = "Master Price List service [{$code}] updated by Admin ({$me['name']}) to ₱" . number_format($rate, 2) . ".";
            }
        }
    }

    // 9. Automated Proposal Generator — Add / Edit Scope Service directly from Create Proposal (Authorized Marketing Staff & Admins)
    elseif ($act === 'save_proposal_scope') {
        $origCode = strtoupper(trim((string)($_POST['orig_code'] ?? '')));
        $code     = strtoupper(trim((string)($_POST['pf_code'] ?? '')));
        $cat      = trim((string)($_POST['pf_category'] ?? 'Tax Department (includes LOA and SEC)'));
        $subType  = trim((string)($_POST['pf_sub_type'] ?? 'Tax Department Proposal'));
        $spec     = trim((string)($_POST['pf_specialist'] ?? ''));
        $name     = trim((string)($_POST['pf_name'] ?? ''));
        $scope    = trim((string)($_POST['pf_scope'] ?? ''));
        $rate     = max(0.0, (float)($_POST['pf_rate'] ?? 0));
        $allowedFreqs = ['One-Time', 'Monthly', 'Quarterly', 'Semi-Annual', 'Annual'];
        $freq     = trim((string)($_POST['pf_freq'] ?? 'One-Time'));
        if (!in_array($freq, $allowedFreqs, true)) $freq = 'One-Time';
        $billDay  = max(1, min(28, (int)($_POST['pf_bill_day'] ?? 20)));
        $dueDay   = max(1, min(28, (int)($_POST['pf_due_day'] ?? 5)));

        if ($name === '') {
            $flash = 'Service / Scope Name is required.';
            $flashType = 'err';
        } else {
            if ($code === '') {
                $code = 'PF-CUSTOM-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
            }
            $prefixMap = [
                'Audit' => 'KMC-AUD',
                'Tax Department (includes LOA and SEC)' => 'KMC-TD',
                'Monthly' => 'KMC-MON',
            ];
            $matchKey = $origCode !== '' ? $origCode : $code;
            $updated = false;
            foreach ($store['master_pf'] as &$pf) {
                if (strtoupper((string)($pf['code'] ?? '')) === $matchKey) {
                    $pf['code']                 = $code;
                    $pf['category']             = $cat;
                    $pf['sub_type']             = $subType;
                    $pf['default_specialist']   = $spec;
                    $pf['prefix']               = $prefixMap[$cat] ?? 'KMC-TD';
                    $pf['service_name']         = $name;
                    $pf['scope_of_work']        = $scope;
                    $pf['standard_pf']          = $rate;
                    $pf['billing_frequency']    = $freq;
                    $pf['billing_day_of_month'] = $billDay;
                    $pf['due_day_of_month']     = $dueDay;
                    $pf['is_special_project']   = ($cat !== 'Monthly');
                    $updated = true;
                    break;
                }
            }
            unset($pf);

            if (!$updated) {
                array_unshift($store['master_pf'], [
                    'code'                 => $code,
                    'category'             => $cat,
                    'sub_type'             => $subType,
                    'default_specialist'   => $spec,
                    'prefix'               => $prefixMap[$cat] ?? 'KMC-TD',
                    'service_name'         => $name,
                    'scope_of_work'        => $scope,
                    'standard_pf'          => $rate,
                    'billing_frequency'    => $freq,
                    'billing_day_of_month' => $billDay,
                    'due_day_of_month'     => $dueDay,
                    'is_special_project'   => ($cat !== 'Monthly'),
                    'is_disabled'          => false,
                ]);
                $flash = "Added new proposal service [{$name}] ({$code}) — ₱" . number_format($rate, 2) . ".";
            } else {
                $flash = "Updated proposal service [{$name}] ({$code}) — ₱" . number_format($rate, 2) . ".";
            }
            kmc_mkt_save($store);
        }
        $activeTab = 'view-create-proposal';
    }

    // 10. Automated Proposal Generator — Disable / Enable Scope Service (Authorized Marketing Staff & Admins)
    elseif ($act === 'toggle_disable_proposal_scope') {
        $targetCode = strtoupper(trim((string)($_POST['pf_code'] ?? '')));
        $mode       = trim((string)($_POST['disable_mode'] ?? 'disable'));
        $isDisable  = ($mode === 'disable');
        $foundName  = '';

        foreach ($store['master_pf'] as &$pf) {
            if (strtoupper((string)($pf['code'] ?? '')) === $targetCode) {
                $pf['is_disabled'] = $isDisable;
                $foundName = (string)($pf['service_name'] ?? $targetCode);
                break;
            }
        }
        unset($pf);

        if ($foundName !== '') {
            kmc_mkt_save($store);
            $flash = $isDisable
                ? "Service [{$foundName}] ({$targetCode}) has been disabled and hidden from active proposal selection."
                : "Service [{$foundName}] ({$targetCode}) has been re-enabled.";
        } else {
            $flash = "Service [{$targetCode}] was not found.";
            $flashType = 'err';
        }
        $activeTab = 'view-create-proposal';
    }

    // 10b. Save Dynamic Company & Proposal Contract Branding Settings (Level 1 Admin Only)
    elseif ($act === 'save_mkt_branding') {
        if (!$isAdmin) {
            $flash = "Access Denied: Only Level 1 Admin can update Company & Proposal Branding Settings.";
            $flashType = 'err';
        } else {
            $store['branding'] = [
                'company_name'   => trim((string)($_POST['b_company_name'] ?? '')) ?: $branding['company_name'],
                'brand_title'    => trim((string)($_POST['b_brand_title'] ?? '')) ?: $branding['brand_title'],
                'brand_subtitle' => trim((string)($_POST['b_brand_subtitle'] ?? '')) ?: $branding['brand_subtitle'],
                'approver_name'  => trim((string)($_POST['b_approver_name'] ?? '')) ?: $branding['approver_name'],
                'approver_title' => trim((string)($_POST['b_approver_title'] ?? '')) ?: $branding['approver_title'],
                'address'        => trim((string)($_POST['b_address'] ?? '')) ?: $branding['address'],
                'email'          => trim((string)($_POST['b_email'] ?? '')) ?: $branding['email'],
                'payment_terms'  => trim((string)($_POST['b_payment_terms'] ?? '')) ?: $branding['payment_terms'],
                'bank_details'   => trim((string)($_POST['b_bank_details'] ?? '')) ?: $branding['bank_details'],
            ];
            kmc_mkt_save($store);
            $branding = kmc_mkt_branding($store);
            $flash = "Company & Proposal Contract Branding updated successfully! All proposals, PDFs, and emails now reflect these settings.";
        }
        $activeTab = 'view-master-pf';
    }

    // 11. Proposal Monitoring — Update Proposal Date (Syncs Live to Dashboard Monthly Bar Chart)
    elseif ($act === 'update_proposal_date') {
        $pIdx    = (int)($_POST['proposal_idx'] ?? -1);
        $pRef    = trim((string)($_POST['ref_no'] ?? ''));
        $newDate = trim((string)($_POST['created_at'] ?? ''));
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $newDate)) {
            $updated = false;
            if ($pIdx >= 0 && isset($store['proposals'][$pIdx]) && (string)($store['proposals'][$pIdx]['ref_no'] ?? '') === $pRef) {
                $store['proposals'][$pIdx]['created_at'] = $newDate;
                $updated = true;
            } else {
                foreach ($store['proposals'] as &$p) {
                    if ((string)($p['ref_no'] ?? '') === $pRef) {
                        $p['created_at'] = $newDate;
                        $updated = true;
                        break;
                    }
                }
                unset($p);
            }
            if ($updated) {
                kmc_mkt_save($store);
                $flash = "Updated date for proposal [{$pRef}] to {$newDate}. Dashboard Monthly Bar Chart updated!";
            } else {
                $flash = "Proposal [{$pRef}] not found.";
                $flashType = 'err';
            }
        } else {
            $flash = 'Please enter a valid date (YYYY-MM-DD).';
            $flashType = 'err';
        }
        $activeTab = 'view-proposal-monitoring';
    }

    // 12. Proposal Deletion — Allow cleanup of outdated or test proposals
    elseif ($act === 'delete_proposal') {
        $delRef = trim((string)($_POST['ref_no'] ?? ''));
        $delIdx = (int)($_POST['proposal_idx'] ?? -1);
        $removed = null;

        if ($delIdx >= 0 && isset($store['proposals'][$delIdx]) && (string)($store['proposals'][$delIdx]['ref_no'] ?? '') === $delRef) {
            $removed = $store['proposals'][$delIdx];
            array_splice($store['proposals'], $delIdx, 1);
        } elseif ($delRef !== '') {
            foreach ($store['proposals'] as $idx => $pItem) {
                if ((string)($pItem['ref_no'] ?? '') === $delRef) {
                    $removed = $pItem;
                    array_splice($store['proposals'], $idx, 1);
                    break;
                }
            }
        }

        if ($removed !== null) {
            $store['proposals'] = array_values($store['proposals']);
            kmc_mkt_save($store);
            $rClient = (string)($removed['client_name'] ?? '');
            $flash = "Proposal [{$delRef}] ({$rClient}) has been permanently deleted.";
        } else {
            $flash = "Proposal [{$delRef}] could not be found.";
            $flashType = 'err';
        }
        $activeTab = trim((string)($_POST['return_tab'] ?? 'view-proposal-monitoring')) ?: 'view-proposal-monitoring';
    }
}

$metrics = kmc_mkt_compute_metrics($store);
$unread = kmc_get_unread_notifications('crm');
$hrisStaffList = function_exists('kmc_mkt_hris_staff') ? kmc_mkt_hris_staff() : [];
$mktAccessStaff = array_values(array_filter($hrisStaffList, fn($hs) => !empty($hs['is_marketing'])));

// Connect logged-in user info & profile photo directly to HRIS `employees` table
date_default_timezone_set('Asia/Manila');
$hrisEmp = null;
$isDevAdminNoHris = !empty($me['is_tire_dev']) || strtoupper(trim((string)($me['code'] ?? ''))) === 'DEV-ADMIN';
if (!$isDevAdminNoHris && function_exists('kmc_pdo')) {
    $hPdo = kmc_pdo();
    if ($hPdo instanceof PDO) {
        try {
            $hEmail = strtolower(trim((string)($me['email'] ?? ($_SESSION['user']['email'] ?? ''))));
            $hCode  = strtolower(trim((string)($me['code'] ?? ($_SESSION['user']['code'] ?? ''))));
            $hUid   = (int)($me['id'] ?? ($_SESSION['user']['id'] ?? 0));
            $hEmpId = (int)($me['employee_id'] ?? ($_SESSION['user']['employee_id'] ?? 0));

            if ($hEmpId > 0) {
                $stH = $hPdo->prepare('SELECT id, employee_code, full_name, department, position, employment_status, profile_picture FROM employees WHERE id = ? LIMIT 1');
                $stH->execute([$hEmpId]);
                $hrisEmp = $stH->fetch() ?: null;
            }
            if (!$hrisEmp && ($hUid > 0 || $hEmail !== '' || $hCode !== '')) {
                $conds = [];
                $params = [];
                if ($hUid > 0) { $conds[] = 'user_id = ?'; $params[] = $hUid; }
                if ($hEmail !== '') { $conds[] = 'LOWER(email) = ?'; $params[] = $hEmail; }
                if ($hCode !== '') { $conds[] = 'LOWER(employee_code) = ?'; $params[] = $hCode; }
                $stH = $hPdo->prepare('SELECT id, employee_code, full_name, department, position, employment_status, profile_picture FROM employees WHERE ' . implode(' OR ', $conds) . ' LIMIT 1');
                $stH->execute($params);
                $hrisEmp = $stH->fetch() ?: null;
            }
        } catch (Throwable $e) {}
    }
}
$hrisUserName = (string)($hrisEmp['full_name'] ?? ($me['name'] ?? 'User'));
$hrisDept     = (string)($hrisEmp['department'] ?? ($me['team'] ?? 'Marketing Team'));
$hrisPos      = (string)($hrisEmp['position'] ?? ($me['designation'] ?? 'Staff'));
$hrisStatus   = (string)($hrisEmp['employment_status'] ?? 'Active');
$hrisPhotoUrl = (!empty($hrisEmp['id']) && !empty($hrisEmp['profile_picture']))
    ? ('../Human Resources Information System/profile-photo.php?id=' . (int)$hrisEmp['id'] . '&v=' . urlencode((string)$hrisEmp['profile_picture']))
    : '';

// Load Marketing Notifications for the currently signed-in user (Admin or Employee)
$mktNotifData   = kmc_mkt_get_user_notifications($store, $me, $isAdmin, $hrisUserName);
$mktNotifItems  = $mktNotifData['items'];
$mktNotifUnread = (int)$mktNotifData['unread_count'];

function kmc_mkt_status_badge(string $status): string {
    switch ($status) {
        case 'For Approval':
            return '<span class="st-pill st-approval">For Approval</span>';
        case 'Approved':
            return '<span class="st-pill st-approved">Approved</span>';
        case 'Sent':
            return '<span class="st-pill st-sent">Sent</span>';
        case 'For Follow-up':
            return '<span class="st-pill st-followup">For Follow-up</span>';
        case 'Pending Docs':
            return '<span class="st-pill st-pendingdocs">Pending Docs</span>';
        case 'Engaged':
            return '<span class="st-pill st-engaged">Engaged</span>';
        case 'Draft / For Revision':
            return '<span class="st-pill st-draft">For Revision</span>';
        case 'Declined':
            return '<span class="st-pill st-declined">Declined</span>';
        default:
            return '<span class="st-pill st-sent">' . htmlspecialchars($status) . '</span>';
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <title>Marketing Management Dashboard | KM Castillo ECOSYSTEM</title>
  <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.3/dist/chart.umd.min.js"></script>
  <style>
    :root {
      --sidebar-bg: #0B132B;
      --sidebar-active: #1D4ED8;
      --sidebar-hover: rgba(255,255,255,0.06);
      --bg-main: #f4f6fa;
      --card-bg: #ffffff;
      --text-main: #0f172a;
      --text-body: #1e293b;
      --text-muted: #64748b;
      --border-color: #e2e8f0;
    }
    * { box-sizing: border-box; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif; }
    body { margin: 0; background: var(--bg-main); color: var(--text-body); -webkit-font-smoothing: antialiased; overflow-x: hidden; }
    .mkt-layout { display: flex; min-height: 100vh; }

    /* LEFT SIDEBAR */
    .mkt-sidebar {
      width: 255px;
      background: var(--sidebar-bg);
      color: #E2E8F0;
      display: flex;
      flex-direction: column;
      flex-shrink: 0;
      position: sticky;
      top: 0;
      height: 100vh;
      overflow-y: auto;
      padding: 18px 14px 14px;
      border-right: 1px solid rgba(255,255,255,0.08);
      box-shadow: 2px 0 16px rgba(0,0,0,0.18);
      scrollbar-width: thin;
      scrollbar-color: rgba(148,163,184,0.28) transparent;
    }
    .mkt-sidebar::-webkit-scrollbar { width: 5px; }
    .mkt-sidebar::-webkit-scrollbar-track { background: transparent; }
    .mkt-sidebar::-webkit-scrollbar-thumb { background: rgba(148,163,184,0.28); border-radius: 999px; }
    .mkt-sidebar::-webkit-scrollbar-thumb:hover { background: rgba(148,163,184,0.5); }
    /* Unified HRIS / Payroll Sidebar Header */
    .mkt-brand-unified {
      display: flex;
      align-items: center;
      gap: 11px;
      padding: 6px 6px 16px;
      border-bottom: 1px solid rgba(255,255,255,0.08);
      margin-bottom: 14px;
      text-decoration: none;
    }
    .mkt-brand-unified img {
      height: 42px;
      width: auto;
      object-fit: contain;
      flex-shrink: 0;
    }
    .mkt-brand-unified .u-title {
      font-size: 14px;
      font-weight: 800;
      letter-spacing: 0.4px;
      color: #ffffff;
      line-height: 1.15;
    }
    .mkt-brand-unified .u-mod {
      font-size: 11px;
      font-weight: 800;
      letter-spacing: 0.6px;
      color: #F59E0B;
      text-transform: uppercase;
      margin-top: 2px;
      display: block;
    }
    .mkt-brand-unified .u-sub {
      font-size: 10px;
      font-weight: 500;
      color: #94a3b8;
      display: block;
      margin-top: 1px;
    }
    .mkt-nav-icon svg {
      width: 18px;
      height: 18px;
      fill: currentColor;
      display: block;
    }
    /* HRIS-Style Sidebar Bottom */
    .side-bottom {
      margin-top: auto;
      padding-top: 14px;
      border-top: 1px solid rgba(255,255,255,0.1);
      display: flex;
      flex-direction: column;
      gap: 10px;
    }
    .user-mini {
      display: flex;
      align-items: center;
      gap: 10px;
      background: rgba(255,255,255,0.06);
      border: 1px solid rgba(255,255,255,0.1);
      border-radius: 10px;
      padding: 10px;
    }
    .user-mini .avatar {
      width: 38px;
      height: 38px;
      border-radius: 50%;
      background: #2563eb;
      color: #fff;
      font-weight: 800;
      font-size: 14px;
      display: grid;
      place-items: center;
      flex-shrink: 0;
      overflow: hidden;
    }
    .user-mini b {
      font-size: 12.5px;
      color: #fff;
    }
    .user-mini small {
      display: block;
      font-size: 10.5px;
      color: #94a3b8;
      white-space: nowrap;
      overflow: hidden;
      text-overflow: ellipsis;
    }
    .side-bottom .logout {
      display: flex;
      align-items: center;
      justify-content: center;
      gap: 8px;
      padding: 9px 12px;
      border-radius: 8px;
      background: rgba(239, 68, 68, 0.14);
      border: 1px solid rgba(239, 68, 68, 0.3);
      color: #fca5a5;
      font-size: 12.5px;
      font-weight: 700;
      text-decoration: none;
      transition: background 0.15s ease;
    }
    .side-bottom .logout:hover {
      background: rgba(239, 68, 68, 0.24);
      color: #fff;
    }
    .mkt-nav { display: flex; flex-direction: column; gap: 4px; flex: 1; }
    .mkt-nav-btn {
      display: flex;
      align-items: center;
      justify-content: space-between;
      width: 100%;
      background: transparent;
      color: #cbd5e1;
      border: none;
      padding: 10px 14px;
      border-radius: 9px;
      font-size: 13.5px;
      font-weight: 500;
      cursor: pointer;
      text-align: left;
      transition: all 0.15s ease;
    }
    .mkt-nav-btn:hover { background: var(--sidebar-hover); color: #fff; }
    .mkt-nav-btn.active { background: var(--sidebar-active); color: #fff; font-weight: 600; box-shadow: 0 4px 12px rgba(37,99,235,0.35); }
    .mkt-nav-left { display: flex; align-items: center; gap: 11px; }
    .mkt-nav-icon { width: 18px; text-align: center; font-size: 15px; opacity: 0.9; }
    .mkt-badge-red {
      background: #ef4444;
      color: #fff;
      font-size: 11px;
      font-weight: 800;
      padding: 2px 7px;
      border-radius: 999px;
      line-height: 1.2;
    }
    .mkt-sidebar-footer {
      margin-top: 16px;
      background: rgba(255,255,255,0.06);
      border: 1px solid rgba(255,255,255,0.1);
      border-radius: 10px;
      padding: 12px 14px;
      font-size: 12px;
    }
    .mkt-sidebar-footer .mod-row { display: flex; align-items: center; justify-content: space-between; font-weight: 700; color: #fff; margin-bottom: 3px; }
    .mkt-dot-green { width: 8px; height: 8px; background: #22c55e; border-radius: 50%; display: inline-block; box-shadow: 0 0 8px #22c55e; }

    /* MAIN CONTENT AREA */
    .mkt-main { flex: 1; padding: 20px 26px 36px; max-width: calc(100vw - 248px); }

    /* TOP BAR */
    .mkt-topbar {
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 16px;
      flex-wrap: wrap;
      margin-bottom: 18px;
    }
    .mkt-title-block h1 { margin: 0; font-size: 23px; font-weight: 800; color: #0f172a; letter-spacing: -0.3px; }
    .mkt-title-block p { margin: 3px 0 0; font-size: 12.5px; color: #64748b; }
    .mkt-topbar-controls { display: flex; align-items: center; gap: 12px; flex-wrap: wrap; }
    .mkt-date-pill {
      background: #fff;
      border: 1px solid var(--border-color);
      border-radius: 9px;
      padding: 8px 13px;
      font-size: 12.5px;
      font-weight: 600;
      color: #1e293b;
      display: flex;
      align-items: center;
      gap: 8px;
    }
    .mkt-search {
      background: #fff;
      border: 1px solid var(--border-color);
      border-radius: 9px;
      padding: 7px 13px;
      display: flex;
      align-items: center;
      gap: 8px;
      width: 280px;
    }
    .mkt-search input { border: none; outline: none; width: 100%; font-size: 12.5px; color: #0f172a; }
    .mkt-bell {
      position: relative;
      background: #fff;
      border: 1px solid var(--border-color);
      border-radius: 9px;
      width: 38px;
      height: 38px;
      display: flex;
      align-items: center;
      justify-content: center;
      cursor: pointer;
      font-size: 16px;
    }
    .mkt-bell span {
      position: absolute;
      top: -4px;
      right: -4px;
      background: #ef4444;
      color: #fff;
      font-size: 10px;
      font-weight: 800;
      min-width: 18px;
      height: 18px;
      padding: 0 4px;
      border-radius: 999px;
      display: flex;
      align-items: center;
      justify-content: center;
    }
    .mkt-bell span.zero { display: none; }
    .mkt-notif-wrap { position: relative; }
    .mkt-notif-panel {
      display: none;
      position: absolute;
      top: 46px;
      right: 0;
      width: 370px;
      max-width: calc(100vw - 24px);
      background: #fff;
      border: 1px solid #cbd5e1;
      border-radius: 12px;
      box-shadow: 0 18px 42px rgba(15, 23, 42, 0.18);
      z-index: 950;
      overflow: hidden;
    }
    .mkt-notif-panel.open { display: block; }
    .mkt-notif-head {
      display: flex;
      align-items: center;
      justify-content: space-between;
      padding: 12px 14px;
      background: #0B132B;
      color: #fff;
    }
    .mkt-notif-head-title { font-size: 13px; font-weight: 800; display: flex; align-items: center; gap: 7px; }
    .mkt-notif-head-badge {
      background: #ef4444;
      color: #fff;
      font-size: 10px;
      font-weight: 800;
      padding: 2px 7px;
      border-radius: 999px;
    }
    .mkt-notif-markall {
      background: rgba(255,255,255,0.12);
      border: 1px solid rgba(255,255,255,0.22);
      color: #e2e8f0;
      font-size: 11px;
      font-weight: 700;
      padding: 4px 9px;
      border-radius: 6px;
      cursor: pointer;
    }
    .mkt-notif-markall:hover { background: rgba(255,255,255,0.22); color: #fff; }
    .mkt-notif-list { max-height: 360px; overflow-y: auto; }
    .mkt-notif-item {
      display: flex;
      gap: 10px;
      padding: 11px 14px;
      border-bottom: 1px solid #f1f5f9;
      cursor: pointer;
      transition: background 0.15s ease;
    }
    .mkt-notif-item:hover { background: #f8fafc; }
    .mkt-notif-item.unread { background: #eff6ff; }
    .mkt-notif-item.unread:hover { background: #dbeafe; }
    .mkt-notif-dot {
      width: 10px;
      height: 10px;
      border-radius: 50%;
      margin-top: 5px;
      flex-shrink: 0;
    }
    .mkt-notif-dot.created, .mkt-notif-dot.reapproval { background: #2563eb; }
    .mkt-notif-dot.approved { background: #16a34a; }
    .mkt-notif-dot.revision { background: #d97706; }
    .mkt-notif-dot.rejected { background: #dc2626; }
    .mkt-notif-body { flex: 1; min-width: 0; }
    .mkt-notif-title { font-size: 12.5px; font-weight: 800; color: #0f172a; line-height: 1.3; }
    .mkt-notif-msg { font-size: 11.5px; color: #475569; margin-top: 3px; line-height: 1.4; }
    .mkt-notif-meta { display: flex; align-items: center; gap: 8px; margin-top: 5px; font-size: 10.5px; color: #64748b; }
    .mkt-notif-ref { background: #e2e8f0; color: #1e293b; font-weight: 700; padding: 1px 6px; border-radius: 4px; }
    .mkt-notif-empty { padding: 28px 16px; text-align: center; color: #64748b; font-size: 12.5px; }
    .mkt-notif-foot {
      padding: 9px 14px;
      background: #f8fafc;
      border-top: 1px solid #e2e8f0;
      text-align: center;
    }
    .mkt-notif-foot button {
      background: none;
      border: none;
      color: #1d4ed8;
      font-size: 12px;
      font-weight: 700;
      cursor: pointer;
    }
    .mkt-notif-foot button:hover { text-decoration: underline; }
    .mkt-user-pill {
      background: #fff;
      border: 1px solid var(--border-color);
      border-radius: 999px;
      padding: 5px 14px 5px 6px;
      display: flex;
      align-items: center;
      gap: 9px;
      font-size: 13px;
      font-weight: 700;
      color: #0f172a;
    }
    .mkt-avatar {
      width: 30px;
      height: 30px;
      border-radius: 50%;
      background: #1e3a8a;
      color: #fff;
      display: flex;
      align-items: center;
      justify-content: center;
      font-size: 11.5px;
      font-weight: 800;
    }

    /* 5 KPI CARDS ROW */
    .kpi-row {
      display: grid;
      grid-template-columns: repeat(5, 1fr);
      gap: 14px;
      margin-bottom: 16px;
    }
    @media (max-width: 1280px) { .kpi-row { grid-template-columns: repeat(3, 1fr); } }
    .kpi-card {
      border-radius: 14px;
      padding: 16px 18px;
      display: flex;
      align-items: flex-start;
      gap: 14px;
      border: 1px solid rgba(15,23,42,0.06);
      box-shadow: 0 2px 8px rgba(15,23,42,0.03);
      cursor: pointer;
      transition: transform 0.12s ease;
    }
    .kpi-card:hover { transform: translateY(-2px); }
    .kpi-blue   { background: linear-gradient(135deg, #e8f2ff 0%, #f3f8ff 100%); }
    .kpi-amber  { background: linear-gradient(135deg, #fff6e0 0%, #fffbf0 100%); }
    .kpi-cyan   { background: linear-gradient(135deg, #e6f6ff 0%, #f2faff 100%); }
    .kpi-green  { background: linear-gradient(135deg, #e3f9ed 0%, #f2fdf7 100%); }
    .kpi-purple { background: linear-gradient(135deg, #f1ebff 0%, #f8f5ff 100%); }
    .kpi-icon {
      width: 40px;
      height: 40px;
      border-radius: 10px;
      background: rgba(255,255,255,0.75);
      display: flex;
      align-items: center;
      justify-content: center;
      font-size: 19px;
      flex-shrink: 0;
    }
    .kpi-info .k-label { font-size: 12.5px; font-weight: 700; color: #1e293b; margin-bottom: 3px; }
    .kpi-info .k-val { font-size: 27px; font-weight: 900; color: #0f172a; line-height: 1.1; letter-spacing: -0.5px; }
    .kpi-info .k-sub { font-size: 11.5px; color: #475569; margin-top: 5px; font-weight: 600; }
    .kpi-info .k-sub.up { color: #16a34a; }

    /* DASHBOARD MIDDLE & BOTTOM GRIDS */
    .mid-grid {
      display: grid;
      grid-template-columns: 1.05fr 1.25fr;
      gap: 16px;
      margin-bottom: 16px;
    }
    .bot-grid {
      display: grid;
      grid-template-columns: 1.12fr 1.18fr;
      gap: 16px;
    }
    @media (max-width: 1150px) { .mid-grid, .bot-grid { grid-template-columns: 1fr; } }

    .m-card {
      background: var(--card-bg);
      border-radius: 14px;
      border: 1px solid var(--border-color);
      padding: 18px 20px;
      box-shadow: 0 2px 10px rgba(15,23,42,0.03);
    }
    .m-card-head {
      display: flex;
      align-items: center;
      justify-content: space-between;
      margin-bottom: 14px;
      flex-wrap: wrap;
      gap: 8px;
    }
    .m-card-head h3 { margin: 0; font-size: 15px; font-weight: 800; color: #0f172a; }
    .view-all-link { font-size: 12.5px; font-weight: 700; color: #2563eb; background: none; border: none; cursor: pointer; padding: 0; }

    /* NATURE OF ENGAGEMENT DONUT + TABLE */
    .nature-wrap { display: grid; grid-template-columns: 175px 1fr; gap: 14px; align-items: center; }
    .nature-table { width: 100%; border-collapse: collapse; font-size: 12.5px; }
    .nature-table th { text-align: left; color: #64748b; font-size: 11px; padding: 6px 6px 8px; border-bottom: 1px solid #f1f5f9; }
    .nature-table td { padding: 8px 6px; border-bottom: 1px solid #f8fafc; font-weight: 600; }
    .color-sq { width: 11px; height: 11px; border-radius: 3px; display: inline-block; margin-right: 7px; vertical-align: middle; }

    /* 6-STAGE PROPOSAL PIPELINE CARDS */
    .pipe-row { display: flex; align-items: center; justify-content: space-between; gap: 6px; }
    .pipe-box {
      flex: 1;
      border-radius: 11px;
      padding: 10px 8px;
      text-align: center;
      cursor: pointer;
      border: 1px solid rgba(15,23,42,0.06);
      transition: transform 0.12s;
    }
    .pipe-box:hover { transform: scale(1.03); }
    .pipe-box .p-icon { font-size: 16px; margin-bottom: 4px; }
    .pipe-box .p-lbl { font-size: 10.5px; font-weight: 700; color: #334155; line-height: 1.25; min-height: 26px; display: flex; align-items: center; justify-content: center; }
    .pipe-box .p-num { font-size: 21px; font-weight: 900; color: #0f172a; margin-top: 4px; }
    .pipe-arrow { color: #64748b; font-weight: 800; font-size: 13px; }

    /* MONTHLY TREND BAR CHART */
    .trend-bars {
      display: flex;
      align-items: flex-end;
      justify-content: space-between;
      height: 138px;
      padding: 18px 8px 0;
      border-bottom: 1px solid #e2e8f0;
      gap: 8px;
    }
    .t-col { flex: 1; display: flex; flex-direction: column; align-items: center; }
    .t-val { font-size: 11px; font-weight: 800; color: #1e293b; margin-bottom: 4px; }
    .t-bar { width: 22px; background: #3b82f6; border-radius: 4px 4px 0 0; transition: height 0.2s; }
    .t-bar.current { background: #1e3a8a; }
    .t-month { font-size: 10.5px; color: #64748b; margin-top: 6px; text-align: center; line-height: 1.15; }

    /* TABLES & STATUS PILLS */
    .mkt-table { width: 100%; border-collapse: collapse; font-size: 12.5px; }
    .mkt-table th { text-align: left; color: #475569; font-weight: 700; font-size: 11.5px; padding: 9px 8px; border-bottom: 1px solid #e2e8f0; background: #f8fafc; }
    .mkt-table td { padding: 10px 8px; border-bottom: 1px solid #f1f5f9; vertical-align: middle; }
    .st-pill { display: inline-block; padding: 4px 11px; border-radius: 999px; font-size: 11px; font-weight: 700; text-align: center; min-width: 82px; }
    .st-approval    { background: #fef08a; color: #854d0e; }
    .st-approved    { background: #bbf7d0; color: #166534; }
    .st-sent        { background: #bae6fd; color: #075985; }
    .st-followup    { background: #e9d5ff; color: #6b21a8; }
    .st-pendingdocs { background: #fde68a; color: #92400e; }
    .st-engaged     { background: #86efac; color: #14532d; }
    .st-draft       { background: #e2e8f0; color: #334155; }
    .st-declined    { background: #fecaca; color: #991b1b; }

    .date-chip {
      background: #fee2e2;
      color: #991b1b;
      font-weight: 800;
      font-size: 11px;
      padding: 4px 9px;
      border-radius: 6px;
      display: inline-block;
      min-width: 56px;
      text-align: center;
    }

    /* VIEW PANELS */
    .mkt-view { display: none; }
    .mkt-view.active { display: block; }

    /* FORMS & BUTTONS */
    .form-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 14px; margin-bottom: 14px; }
    .f-group label { display: block; font-size: 11.5px; font-weight: 700; color: #334155; margin-bottom: 5px; text-transform: uppercase; }
    .f-group input, .f-group select, .f-group textarea {
      width: 100%; padding: 9px 11px; border: 1px solid #cbd5e1; border-radius: 8px; font-size: 13px;
    }
    .btn {
      background: #2563eb; color: #fff; border: none; padding: 9px 15px; border-radius: 8px;
      font-size: 12.5px; font-weight: 700; cursor: pointer; text-decoration: none; display: inline-flex; align-items: center; gap: 6px;
    }
    .btn:hover { background: #1d4ed8; }
    .btn-green { background: #16a34a; }
    .btn-green:hover { background: #15803d; }
    .btn-amber { background: #d97706; }
    .btn-red { background: #dc2626; }
    .btn-outline { background: #fff; color: #1e293b; border: 1px solid #cbd5e1; }
    .btn-sm { padding: 5px 10px; font-size: 11.5px; border-radius: 6px; }
    .flash-banner {
      padding: 10px 14px; border-radius: 9px; font-size: 12.5px; font-weight: 600; margin-bottom: 12px;
      background: #dcfce7; color: #14532d; border: 1px solid #86efac;
    }
    .flash-banner.err { background: #fee2e2; color: #7f1d1d; border-color: #fca5a5; }
    .mkt-toast-stack {
      position: fixed; bottom: 22px; right: 22px; z-index: 99999;
      display: flex; flex-direction: column; gap: 10px; max-width: 440px; pointer-events: none;
    }
    .mkt-toast {
      pointer-events: auto; display: flex; align-items: flex-start; gap: 10px;
      padding: 13px 16px; border-radius: 12px; font-size: 13px; font-weight: 700; line-height: 1.4;
      background: #0f172a; color: #f8fafc; border-left: 4px solid #22c55e;
      box-shadow: 0 14px 36px rgba(15, 23, 42, 0.28);
      animation: mktToastIn 0.24s cubic-bezier(.16,1,.3,1);
      transition: opacity 0.25s ease, transform 0.25s ease;
    }
    .mkt-toast.err { background: #7f1d1d; color: #fef2f2; border-left-color: #f87171; }
    .mkt-toast-icon { font-size: 15px; line-height: 1.2; flex-shrink: 0; color: #4ade80; }
    .mkt-toast.err .mkt-toast-icon { color: #fca5a5; }
    .mkt-toast-msg { flex: 1; word-break: break-word; }
    .mkt-toast-close {
      background: transparent; border: none; color: rgba(255,255,255,0.65);
      font-size: 16px; line-height: 1; cursor: pointer; padding: 0 2px; flex-shrink: 0;
    }
    .mkt-toast-close:hover { color: #ffffff; }
    @keyframes mktToastIn {
      from { opacity: 0; transform: translateY(14px) scale(0.97); }
      to   { opacity: 1; transform: translateY(0) scale(1); }
    }
    .service-chk-card {
      border: 1.5px solid #cbd5e1; border-radius: 10px; padding: 11px 14px; background: #f8fafc;
      display: flex; align-items: flex-start; gap: 10px; cursor: pointer; margin-bottom: 8px; transition: all 0.15s;
    }
    .service-chk-card:hover, .service-chk-card.highlighted { border-color: #2563eb; background: #eff6ff; }
    .nature-pill-btn {
      border: 1.5px solid #cbd5e1; background: #fff; color: #1e293b; padding: 8px 14px; border-radius: 8px;
      font-size: 12.5px; font-weight: 700; cursor: pointer;
    }
    .nature-pill-btn.active { background: #1e3a8a; color: #fff; border-color: #1e3a8a; }
    /* MOBILE RESPONSIVE SUPPORT */
    .mkt-mobile-menu-btn {
      display: none;
      align-items: center;
      justify-content: center;
      width: 40px;
      height: 40px;
      border-radius: 9px;
      border: 1px solid #cbd5e1;
      background: #ffffff;
      color: #0f172a;
      font-size: 20px;
      font-weight: 800;
      cursor: pointer;
      flex-shrink: 0;
    }
    .mkt-sidebar-close {
      display: none;
      position: absolute;
      top: 12px;
      right: 12px;
      width: 32px;
      height: 32px;
      border-radius: 8px;
      border: 1px solid rgba(255,255,255,0.2);
      background: rgba(255,255,255,0.08);
      color: #fff;
      font-size: 20px;
      line-height: 1;
      cursor: pointer;
    }
    .mkt-sidebar-backdrop {
      display: none;
      position: fixed;
      inset: 0;
      background: rgba(15, 23, 42, 0.55);
      z-index: 998;
    }
    .mkt-sidebar-backdrop.open {
      display: block;
    }
    .mkt-table {
      max-width: 100%;
    }
    @media (max-width: 1024px) {
      html, body {
        overflow-x: hidden;
      }
      .mkt-sidebar {
        position: fixed !important;
        left: 0;
        top: 0;
        bottom: 0;
        width: 265px;
        z-index: 999;
        transform: translateX(-100%);
        transition: transform 0.25s ease;
      }
      .mkt-sidebar.open {
        transform: translateX(0);
      }
      .mkt-mobile-menu-btn {
        display: inline-flex;
      }
      .mkt-sidebar-close {
        display: inline-flex;
        align-items: center;
        justify-content: center;
      }
      .mkt-main {
        width: 100% !important;
        max-width: 100vw !important;
        padding: 16px 14px 36px !important;
      }
      .mkt-topbar {
        flex-wrap: wrap;
        gap: 10px;
      }
      .mkt-topbar-controls {
        flex-wrap: wrap;
        gap: 8px;
        width: 100%;
      }
      .mkt-search {
        flex: 1;
        min-width: 180px;
      }
      .mkt-table {
        display: block;
        overflow-x: auto;
        -webkit-overflow-scrolling: touch;
        white-space: nowrap;
      }
    }
    @media (max-width: 768px) {
      .kpi-row {
        grid-template-columns: repeat(2, 1fr) !important;
        gap: 10px !important;
      }
      .form-grid,
      #scopeCardsContainer,
      .nature-wrap {
        grid-template-columns: 1fr !important;
      }
      .pipe-row {
        flex-wrap: wrap;
      }
      .pipe-box {
        min-width: 96px;
      }
      #scopeCardSearch {
        width: 100% !important;
      }
      .m-card {
        padding: 14px 12px !important;
      }
      #scopeCrudModal .form-grid {
        grid-template-columns: 1fr !important;
      }
      #scopeCrudModal > div,
      #scopeDisableConfirmModal > div {
        max-height: 92vh;
        overflow-y: auto;
      }
      /* Stack the 7-column dashboard process bar cleanly on mobile */
      #view-dashboard > div[style*="grid-template-columns:1fr auto 1fr"] {
        grid-template-columns: 1fr !important;
        gap: 8px !important;
      }
      #view-dashboard > div[style*="grid-template-columns:1fr auto 1fr"] > div[style*="font-size:18px"] {
        display: none;
      }
    }
    @media (max-width: 480px) {
      .kpi-row {
        grid-template-columns: 1fr !important;
      }
      .mkt-title-block h1 {
        font-size: 18px !important;
      }
      .mkt-date-pill {
        display: none;
      }
      .mkt-user-pill > span {
        display: none;
      }
    }
    /* PROFESSIONAL CLIENT INQUIRY FORM & DIRECTORY */
    .inq-kpi-strip {
      display: grid;
      grid-template-columns: repeat(4, minmax(0, 1fr));
      gap: 12px;
      margin-bottom: 18px;
    }
    .inq-kpi-box {
      background: #ffffff;
      border: 1px solid #e2e8f0;
      border-radius: 12px;
      padding: 14px 16px;
      box-shadow: 0 1px 3px rgba(15, 23, 42, 0.04);
    }
    .inq-kpi-box small {
      display: block;
      font-size: 11px;
      font-weight: 700;
      text-transform: uppercase;
      letter-spacing: 0.05em;
      color: #64748b;
    }
    .inq-kpi-box b {
      display: block;
      font-size: 24px;
      font-weight: 800;
      color: #0f172a;
      margin-top: 4px;
      line-height: 1.1;
    }
    .inq-pro-section {
      background: #f8fafc;
      border: 1px solid #e2e8f0;
      border-radius: 11px;
      padding: 14px 16px;
      margin-bottom: 14px;
    }
    .inq-pro-title {
      font-size: 11.5px;
      font-weight: 800;
      text-transform: uppercase;
      letter-spacing: 0.06em;
      color: #1e3a8a;
      margin: 0 0 11px;
      padding-bottom: 7px;
      border-bottom: 1px solid #e2e8f0;
    }
    .inq-pro-grid-3 {
      display: grid;
      grid-template-columns: repeat(3, minmax(0, 1fr));
      gap: 12px 14px;
    }
    .inq-pro-grid-2 {
      display: grid;
      grid-template-columns: repeat(2, minmax(0, 1fr));
      gap: 12px 14px;
    }
    .inq-pro-section .f-group label {
      display: block;
      font-size: 11.5px;
      font-weight: 700;
      color: #334155;
      margin-bottom: 5px;
    }
    .inq-pro-section .f-group input[type="text"],
    .inq-pro-section .f-group input[type="email"],
    .inq-pro-section .f-group select {
      width: 100%;
      height: 38px;
      padding: 0 11px;
      border-radius: 8px;
      border: 1px solid #cbd5e1;
      background: #ffffff;
      font-size: 13px;
      color: #0f172a;
      box-sizing: border-box;
    }
    .inq-pro-section .f-group input[type="file"] {
      width: 100%;
      font-size: 12px;
      padding: 6px 8px;
      border: 1px dashed #cbd5e1;
      border-radius: 8px;
      background: #ffffff;
      box-sizing: border-box;
    }
    .inq-filter-bar {
      display: flex;
      gap: 8px;
      flex-wrap: wrap;
      align-items: center;
    }
    .inq-filter-bar select {
      height: 34px;
      padding: 0 10px;
      border-radius: 8px;
      border: 1px solid #cbd5e1;
      font-size: 12px;
      font-weight: 700;
      color: #0f172a;
      background: #ffffff;
    }
    @media (max-width: 960px) {
      .inq-kpi-strip { grid-template-columns: repeat(2, minmax(0, 1fr)); }
      .inq-pro-grid-3, .inq-pro-grid-2 { grid-template-columns: 1fr; }
    }
    .inq-compact-grid {
      display: grid;
      grid-template-columns: repeat(4, minmax(0, 1fr));
      gap: 10px 12px;
      align-items: end;
      background: #f8fafc;
      border: 1px solid #e2e8f0;
      border-radius: 10px;
      padding: 12px 14px;
      margin-bottom: 12px;
    }
    .inq-span-2 {
      grid-column: span 2;
    }
    .inq-compact-grid .f-group label {
      display: block;
      font-size: 11px;
      font-weight: 700;
      color: #334155;
      margin-bottom: 4px;
      white-space: nowrap;
      overflow: hidden;
      text-overflow: ellipsis;
    }
    .inq-compact-grid .f-group input[type="text"],
    .inq-compact-grid .f-group input[type="email"],
    .inq-compact-grid .f-group select {
      height: 34px;
      padding: 0 10px;
      border-radius: 7px;
      border: 1px solid #cbd5e1;
      background: #ffffff;
      font-size: 12.5px;
      color: #0f172a;
      width: 100%;
    }
    .inq-compact-grid .f-group input[type="file"] {
      height: 34px;
      padding: 4px 8px;
      border-radius: 7px;
      border: 1px dashed #cbd5e1;
      background: #ffffff;
      font-size: 11.5px;
      width: 100%;
    }
    .inq-compact-grid .f-group input:focus,
    .inq-compact-grid .f-group select:focus {
      outline: none;
      border-color: #2563eb;
      box-shadow: 0 0 0 2px rgba(37, 99, 235, 0.12);
    }
    .inq-actions {
      display: flex;
      align-items: center;
      justify-content: space-between;
      flex-wrap: wrap;
      gap: 8px;
    }
    @media (max-width: 1100px) {
      .inq-compact-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr));
      }
      .inq-span-2 {
        grid-column: span 2;
      }
    }
    @media (max-width: 640px) {
      .inq-compact-grid {
        grid-template-columns: 1fr;
        padding: 10px;
      }
      .inq-span-2 {
        grid-column: span 1;
      }
      .inq-actions .btn {
        width: 100%;
        justify-content: center;
      }
    }
    /* Cross-Platform Responsive Safeguards + Solid Sticky Topbar & HRIS-Unified Notifications */
    html, body, .mkt-layout, .mkt-main { overflow-x: clip !important; }
    .mkt-topbar, header.topbar {
      position: sticky !important;
      top: 0 !important;
      z-index: 80 !important;
      width: auto;
      background: #ffffff !important;
      border-bottom: 1px solid #e2e8f0;
      padding: 14px 26px !important;
      margin: -20px -26px 18px !important;
      box-shadow: 0 2px 8px rgba(15, 23, 42, 0.06);
      box-sizing: border-box;
    }
    .mkt-sidebar-backdrop { z-index: 990 !important; }
    .mkt-sidebar { z-index: 1000 !important; }
    .mkt-bell {
      width: 40px !important;
      height: 40px !important;
      border-radius: 50% !important;
      background: #fff !important;
      border: 1px solid #cbd5e1 !important;
      color: #334155 !important;
      display: inline-flex !important;
      align-items: center !important;
      justify-content: center !important;
      position: relative !important;
      cursor: pointer !important;
      padding: 0 !important;
    }
    .mkt-bell:hover { background: #f8fafc !important; border-color: #94a3b8 !important; }
    .mkt-bell svg { width: 19px; height: 19px; }
    .mkt-bell span#mktNotifBadge {
      position: absolute !important;
      top: -2px !important;
      right: -2px !important;
      min-width: 18px !important;
      height: 18px !important;
      padding: 0 4px !important;
      border-radius: 999px !important;
      background: #dc2626 !important;
      color: #fff !important;
      font-size: 10px !important;
      font-weight: 800 !important;
      display: inline-flex !important;
      align-items: center !important;
      justify-content: center !important;
      line-height: 1 !important;
    }
    .mkt-bell span#mktNotifBadge.zero { display: none !important; }
    .mkt-notif-panel {
      width: 370px !important;
      max-width: 92vw !important;
      border: 1px solid #cbd5e1 !important;
      border-radius: 12px !important;
      box-shadow: 0 16px 40px rgba(15, 23, 42, 0.18) !important;
      background: #fff !important;
      z-index: 1200 !important;
    }
    .mkt-notif-head {
      padding: 11px 14px !important;
      background: #0f172a !important;
      color: #fff !important;
    }
    .mkt-notif-actionbar {
      padding: 8px 12px;
      background: #f8fafc;
      border-bottom: 1px solid #e2e8f0;
      display: flex;
      gap: 6px;
      justify-content: space-between;
      align-items: center;
    }
    .mkt-notif-btn-sec {
      padding: 5px 10px;
      font-size: 11.5px;
      font-weight: 700;
      border-radius: 7px;
      border: 1px solid #cbd5e1;
      background: #fff;
      color: #334155;
      cursor: pointer;
    }
    .mkt-notif-btn-sec:hover { background: #f1f5f9; }
    .mkt-notif-btn-pri {
      padding: 5px 11px;
      font-size: 11.5px;
      font-weight: 700;
      border-radius: 7px;
      border: none;
      background: #0077b6;
      color: #fff;
      cursor: pointer;
    }
    .mkt-notif-btn-pri:hover { background: #0369a1; }
    .mkt-notif-item {
      display: flex !important;
      align-items: flex-start !important;
      gap: 9px !important;
      padding: 10px 14px !important;
      border-bottom: 1px solid #f1f5f9 !important;
      background: #fff !important;
    }
    .mkt-notif-item.unread { background: #eff6ff !important; }
    .mkt-notif-item:hover { background: #f8fafc !important; }
    .mkt-notif-item.unread:hover { background: #dbeafe !important; }
    .mid-grid > *, .bot-grid > *, .kpi-row > * { min-width: 0; }
    .m-card { min-width: 0; max-width: 100%; overflow-x: auto; -webkit-overflow-scrolling: touch; }
    .pipe-row { flex-wrap: wrap; gap: 6px; }
    .pipe-box { min-width: 82px; }
    .mkt-sidebar .mkt-brand-unified { padding-right: 40px; }
    #monthlyTrendChart, #natureDonutChart { max-width: 100% !important; }
    @media (max-width: 1024px) {
      .mkt-topbar, header.topbar {
        margin: -16px -14px 16px !important;
        padding: 12px 14px !important;
      }
      .mkt-view { max-width: 100%; overflow-x: clip; }
      .nature-wrap { flex-direction: column !important; align-items: stretch !important; }
      .mkt-table { min-width: 680px; }
    }
    @media (max-width: 640px) {
      .mkt-title-block p,
      .mkt-date-pill {
        display: none !important;
      }
      .mkt-notif-panel {
        position: fixed !important;
        top: 108px;
        left: 12px !important;
        right: 12px !important;
        width: auto !important;
        max-width: calc(100vw - 24px) !important;
        z-index: 900 !important;
      }
    }
  </style>
</head>
<body>
<div class="mkt-sidebar-backdrop" id="mktSidebarBackdrop" onclick="closeMktSidebar()"></div>
<div class="mkt-layout">

  <!-- LEFT SIDEBAR (Unified KMC Ecosystem Style matching HRIS & Payroll) -->
  <aside class="mkt-sidebar" id="mktSidebar">
    <button type="button" class="mkt-sidebar-close" id="mktSidebarClose" onclick="closeMktSidebar()" aria-label="Close menu">&times;</button>
    <a href="#" onclick="event.preventDefault();switchMktTab('view-dashboard');" style="display:block;padding:4px 6px 14px;border-bottom:1px solid rgba(255,255,255,0.08);margin-bottom:10px;text-decoration:none;">
      <div style="font-size:16px;font-weight:800;color:#ffffff;letter-spacing:0.2px;line-height:1.2;">KMC Marketing Portal</div>
      <div style="font-size:11px;color:#93c5fd;margin-top:3px;font-weight:600;">Proposal &amp; Client Pipeline</div>
    </a>

    <nav class="mkt-nav">
      <div style="font-size:10px;font-weight:800;letter-spacing:0.9px;color:#64748b;text-transform:uppercase;padding:8px 10px 6px;">MARKETING OPERATIONS</div>
      <button class="mkt-nav-btn <?= $activeTab === 'view-dashboard' ? 'active' : '' ?>" data-tab="view-dashboard">
        <span class="mkt-nav-left"><span class="mkt-nav-icon">📊</span><span>Dashboard</span></span>
      </button>
      <button class="mkt-nav-btn <?= $activeTab === 'view-create-proposal' ? 'active' : '' ?>" data-tab="view-create-proposal">
        <span class="mkt-nav-left"><span class="mkt-nav-icon">➕</span><span>Create Proposal</span></span>
      </button>
      <button class="mkt-nav-btn <?= $activeTab === 'view-approval-center' ? 'active' : '' ?>" data-tab="view-approval-center">
        <span class="mkt-nav-left"><span class="mkt-nav-icon">🛡️</span><span>Approval Center</span></span>
        <span class="mkt-badge-red"><?= (int)$metrics['for_approval'] ?></span>
      </button>
      <button class="mkt-nav-btn <?= ($activeTab === 'view-proposal-monitoring' || $activeTab === 'view-followup-tracker') ? 'active' : '' ?>" data-tab="view-proposal-monitoring">
        <span class="mkt-nav-left"><span class="mkt-nav-icon">📄</span><span>Proposal &amp; Follow-ups</span></span>
      </button>
      <button class="mkt-nav-btn <?= $activeTab === 'view-marketing-reports' ? 'active' : '' ?>" data-tab="view-marketing-reports">
        <span class="mkt-nav-left"><span class="mkt-nav-icon">📈</span><span>Marketing Reports</span></span>
      </button>
      <button class="mkt-nav-btn <?= $activeTab === 'view-master-pf' ? 'active' : '' ?>" data-tab="view-master-pf">
        <span class="mkt-nav-left"><span class="mkt-nav-icon">⚙️</span><span>Master PF &amp; Services</span></span>
      </button>

      <?php
        $mktEffApps = ['operations' => true, 'billing' => $isAdmin, 'collection' => $isAdmin, 'hris' => true, 'payroll' => $isAdmin];
        $acHelperPath = dirname(__DIR__) . '/shared/access_control_helper.php';
        if (is_file($acHelperPath)) {
            require_once $acHelperPath;
            if (function_exists('kmc_pdo') && function_exists('kmc_ac_load_store') && function_exists('kmc_ac_effective_apps')) {
                $acPdo = kmc_pdo(false);
                if ($acPdo) {
                    $acUser = $_SESSION['user'] ?? ['id' => 0, 'role' => $isAdmin ? 'admin' : 'employee'];
                    $mktEffApps = kmc_ac_effective_apps($acUser, kmc_ac_load_store($acPdo));
                }
            }
        }
      ?>
      <div style="font-size:10px;font-weight:800;letter-spacing:0.9px;color:#64748b;text-transform:uppercase;padding:14px 10px 6px;">CONNECTED SYSTEMS</div>

      <a class="mkt-nav-btn" href="../Human%20Resources%20Information%20System/portal_select.php" style="text-decoration:none;color:#34d399;font-weight:600;">
        <span class="mkt-nav-left"><span class="mkt-nav-icon">⇄</span><span>Switch Portal</span></span>
      </a>
      <?php if (!empty($mktEffApps['operations']) || $isAdmin): ?>
      <a class="mkt-nav-btn" href="../KMC_Operations/index.php" style="text-decoration:none;color:#cbd5e1;font-weight:600;">
        <span class="mkt-nav-left"><span class="mkt-nav-icon">🏢</span><span>KMC Operations</span></span>
      </a>
      <?php endif; ?>
      <?php if (!empty($mktEffApps['billing']) || $isAdmin): ?>
      <a class="mkt-nav-btn" href="../KMC_Billing/index.php" style="text-decoration:none;color:#cbd5e1;font-weight:600;">
        <span class="mkt-nav-left"><span class="mkt-nav-icon">🧾</span><span>Billing Portal</span></span>
      </a>
      <?php endif; ?>
      <?php if (!empty($mktEffApps['collection']) || $isAdmin): ?>
      <a class="mkt-nav-btn" href="../KMC_Collection/index.php" style="text-decoration:none;color:#cbd5e1;font-weight:600;">
        <span class="mkt-nav-left"><span class="mkt-nav-icon">💰</span><span>Collection Portal</span></span>
      </a>
      <?php endif; ?>
      <?php if (!empty($mktEffApps['payables']) || $isAdmin): ?>
      <a class="mkt-nav-btn" href="../KMC_Payables/index.php" style="text-decoration:none;color:#cbd5e1;font-weight:600;">
        <span class="mkt-nav-left"><span class="mkt-nav-icon">💸</span><span>Payables &amp; Disbursement</span></span>
      </a>
      <?php endif; ?>
      <?php if (!empty($mktEffApps['hris']) || $isAdmin): ?>
      <a class="mkt-nav-btn" href="../Human%20Resources%20Information%20System/index.php" style="text-decoration:none;color:#cbd5e1;font-weight:600;">
        <span class="mkt-nav-left"><span class="mkt-nav-icon">👥</span><span>HRIS System</span></span>
      </a>
      <?php endif; ?>
      <?php if (!empty($mktEffApps['payroll']) || $isAdmin): ?>
      <a class="mkt-nav-btn" href="../KMC_Payroll/index.php" style="text-decoration:none;color:#cbd5e1;font-weight:600;">
        <span class="mkt-nav-left"><span class="mkt-nav-icon">💳</span><span>Payroll System</span></span>
      </a>
      <?php endif; ?>
    </nav>

    <div class="side-bottom">
      <div class="user-mini">
        <div class="avatar">
          <?php if ($hrisPhotoUrl !== ''): ?>
            <img src="<?= htmlspecialchars($hrisPhotoUrl) ?>" alt="" style="width:100%;height:100%;border-radius:50%;object-fit:cover;">
          <?php else: ?>
            <?= htmlspecialchars(kmc_initials($hrisUserName)) ?>
          <?php endif; ?>
        </div>
        <div style="overflow: hidden; flex: 1;">
          <b style="display: block; text-overflow: ellipsis; overflow: hidden; white-space: nowrap;"><?= htmlspecialchars($hrisUserName) ?></b>
          <small><?= htmlspecialchars($hrisDept) ?> &bull; <?= htmlspecialchars($hrisPos) ?></small>
          <div style="margin-top: 3px;">
            <span style="font-size: 9px; background: rgba(16, 185, 129, 0.18); color: #10B981; border: 1px solid rgba(16, 185, 129, 0.35); padding: 1px 6px; font-weight: 800; border-radius: 999px;"><?= htmlspecialchars($hrisStatus) ?></span>
          </div>
        </div>
      </div>

      <a href="logout.php" class="logout" title="Sign out">
        <svg style="width: 16px; height: 16px; fill: currentColor;" viewBox="0 0 24 24"><path d="M10.09 15.59L11.5 17l5-5-5-5-1.41 1.41L12.67 11H3v2h9.67l-2.58 2.59zM19 3H5c-1.11 0-2 .9-2 2v4h2V5h14v14H5v-4H3v4c0 1.1.89 2 2 2h14c1.1 0 2-.9 2-2V5c0-1.1-.9-2-2-2z"/></svg>
        <span>Sign Out</span>
      </a>
    </div>
  </aside>

  <!-- MAIN AREA -->
  <main class="mkt-main">

    <!-- TOP BAR -->
    <header class="mkt-topbar">
      <div style="display:flex;align-items:center;gap:12px;">
        <button type="button" class="mkt-mobile-menu-btn" id="mktMobileMenuBtn" onclick="openMktSidebar()" aria-label="Open menu">&#9776;</button>
        <div class="mkt-title-block">
          <h1>Marketing Management Dashboard</h1>
          <p>Proposals &bull; Clients &bull; Follow-ups &bull; Engagements (100% Live Connected Ecosystem)</p>
        </div>
      </div>

      <div class="mkt-topbar-controls">
        <div class="mkt-date-pill" title="Today's Date (Asia/Manila)">
          <span>📅</span>
          <span><?= date('D, M j, Y') ?></span>
        </div>

        <div class="mkt-search">
          <span>🔍</span>
          <input type="text" id="mktSearchInput" placeholder="Search client, proposal or reference no.">
        </div>

        <div class="mkt-notif-wrap" id="mktNotifWrap">
          <button type="button" class="mkt-bell" id="mktNotifBellBtn" onclick="toggleMktNotifPanel(event)" title="Proposal Notifications">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
              <path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"></path>
              <path d="M13.73 21a2 2 0 0 1-3.46 0"></path>
            </svg>
            <span id="mktNotifBadge" class="<?= $mktNotifUnread > 0 ? '' : 'zero' ?>"><?= $mktNotifUnread ?></span>
          </button>
          <div class="mkt-notif-panel" id="mktNotifPanel">
            <div class="mkt-notif-head">
              <b style="font-size:13px;">Notifications (<span id="mktNotifHeadCount"><?= $mktNotifUnread ?></span> unread)</b>
              <label style="display:inline-flex;align-items:center;gap:5px;font-size:11.5px;cursor:pointer;font-weight:600;color:#e2e8f0;" onclick="event.stopPropagation();">
                <input type="checkbox" id="mktNotifCheckAll" onchange="toggleMktNotifCheckAll(this)"> Check All
              </label>
            </div>
            <div class="mkt-notif-actionbar">
              <button type="button" class="mkt-notif-btn-sec" onclick="markSelectedMktNotifsRead(event)">Mark Selected Read</button>
              <button type="button" class="mkt-notif-btn-pri" onclick="markAllMktNotifsRead(event)">Mark All Read</button>
            </div>
            <div class="mkt-notif-list" id="mktNotifList" style="max-height:340px;overflow-y:auto;">
              <?php if (empty($mktNotifItems)): ?>
                <div class="mkt-notif-empty" style="padding:20px;text-align:center;font-size:12.5px;color:#64748b;">No notifications yet.</div>
              <?php else: ?>
                <?php foreach ($mktNotifItems as $ni):
                  $nTab = (string)($ni['tab'] ?? ($isAdmin ? 'view-approval-center' : 'view-proposal-monitoring'));
                  $isUnread = empty($ni['is_read']);
                ?>
                  <div class="mkt-notif-item <?= $isUnread ? 'unread' : '' ?>"
                       data-nid="<?= htmlspecialchars((string)$ni['id']) ?>"
                       onclick="openMktNotifItem('<?= htmlspecialchars((string)$ni['id'], ENT_QUOTES) ?>', '<?= htmlspecialchars($nTab, ENT_QUOTES) ?>', '<?= htmlspecialchars((string)($ni['ref_no'] ?? ''), ENT_QUOTES) ?>')">
                    <input type="checkbox" class="mkt-notif-chk" value="<?= htmlspecialchars((string)$ni['id']) ?>" style="margin-top:3px;cursor:pointer;" onclick="event.stopPropagation();">
                    <div class="mkt-notif-body" style="flex:1;min-width:0;">
                      <div class="mkt-notif-title" style="font-size:12px;font-weight:<?= $isUnread ? '800' : '600' ?>;color:#0f172a;"><?= htmlspecialchars((string)($ni['title'] ?? 'Notification')) ?></div>
                      <div class="mkt-notif-msg" style="font-size:11.5px;color:#475569;margin-top:2px;line-height:1.4;"><?= htmlspecialchars((string)($ni['message'] ?? '')) ?></div>
                      <div class="mkt-notif-meta" style="font-size:10.5px;color:#94a3b8;margin-top:3px;display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
                        <?php if (!empty($ni['ref_no'])): ?>
                          <span class="mkt-notif-ref"><?= htmlspecialchars((string)$ni['ref_no']) ?></span>
                        <?php endif; ?>
                        <span><?= htmlspecialchars((string)($ni['created_at'] ?? '')) ?></span>
                        <?php if ($isUnread): ?><b style="color:#1d4ed8;">· Unread</b><?php endif; ?>
                      </div>
                    </div>
                  </div>
                <?php endforeach; ?>
              <?php endif; ?>
            </div>
            <div class="mkt-notif-foot">
              <button type="button" onclick="closeMktNotifPanel();switchMktTab('<?= $isAdmin ? 'view-approval-center' : 'view-proposal-monitoring' ?>')">
                <?= $isAdmin ? 'Open Approval Center (' . (int)$metrics['for_approval'] . ' Pending) →' : 'View Proposal Monitoring →' ?>
              </button>
            </div>
          </div>
        </div>

        <div class="mkt-user-pill" title="Logged in as <?= htmlspecialchars($hrisUserName) ?>">
          <div class="mkt-avatar" style="overflow:hidden;">
            <?php if ($hrisPhotoUrl !== ''): ?>
              <img src="<?= htmlspecialchars($hrisPhotoUrl) ?>" alt="<?= htmlspecialchars($hrisUserName) ?>" style="width:100%;height:100%;object-fit:cover;border-radius:50%;">
            <?php else: ?>
              <?= htmlspecialchars(kmc_initials($hrisUserName)) ?>
            <?php endif; ?>
          </div>
          <span><?= htmlspecialchars($hrisUserName) ?></span>
        </div>
      </div>
    </header>

    <div id="mktToastStack" class="mkt-toast-stack" aria-live="polite"></div>

    <?php
      if ($isAdmin && is_file(__DIR__ . '/../shared/pending_client_approvals_banner.php')) {
          require_once __DIR__ . '/../shared/pending_client_approvals_banner.php';
          kmc_render_pending_client_approvals_banner(function_exists('kmc_pdo') ? kmc_pdo() : null, true, 'Marketing Portal');
      }
    ?>

    <!-- =====================================================================
         TAB 1: DASHBOARD (REWORKED MODERN MARKETING PIPELINE & INTELLIGENT ALERTS)
         ===================================================================== -->
    <section class="mkt-view <?= $activeTab === 'view-dashboard' ? 'active' : '' ?>" id="view-dashboard">
      <?php
        $mktToday = date('Y-m-d');
        $approvedUnsentCnt = 0;
        foreach (($store['proposals'] ?? []) as $prChk) {
            if ((string)($prChk['status'] ?? '') === 'Approved' && empty($prChk['email_sent_at'])) {
                $approvedUnsentCnt++;
            }
        }
        $overdueFuCnt = 0;
        foreach (($store['followups'] ?? []) as $fuChk) {
            $fuSt = strtolower(trim((string)($fuChk['status'] ?? '')));
            $fuDue = (string)($fuChk['due_date'] ?? '');
            if (!in_array($fuSt, ['engaged', 'declined', 'closed'], true) && $fuDue !== '' && $fuDue <= $mktToday) {
                $overdueFuCnt++;
            }
        }
        $totalClientsCnt = count($store['clients'] ?? []);
        $qualifiedClientsCnt = count(array_filter($store['clients'] ?? [], fn($c) => strtolower(trim((string)($c['status'] ?? ''))) === 'qualified'));
        $newLeadsCnt = max(0, $totalClientsCnt - $qualifiedClientsCnt);
      ?>

      <!-- Intelligent Actionable Alerts Strip -->
      <?php if ($approvedUnsentCnt > 0 || $overdueFuCnt > 0 || (int)$metrics['for_approval'] > 0 || $newLeadsCnt > 0): ?>
      <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:10px;margin-bottom:14px;">
        <?php if ($approvedUnsentCnt > 0): ?>
        <div onclick="switchMktTab('view-proposal-monitoring')" style="cursor:pointer;background:#f0fdf4;border:1px solid #86efac;border-left:4px solid #16a34a;border-radius:10px;padding:10px 13px;display:flex;justify-content:space-between;align-items:center;gap:8px;">
          <div>
            <div style="font-size:11px;font-weight:800;color:#166534;text-transform:uppercase;">Ready to Email Client</div>
            <div style="font-size:12.5px;font-weight:700;color:#0f172a;margin-top:2px;"><?= $approvedUnsentCnt ?> approved proposal(s) unsent</div>
          </div>
          <span style="font-size:12px;font-weight:800;color:#16a34a;">Send →</span>
        </div>
        <?php endif; ?>
        <?php if ($overdueFuCnt > 0): ?>
        <div onclick="switchMktTab('view-proposal-monitoring')" style="cursor:pointer;background:#fef2f2;border:1px solid #fecaca;border-left:4px solid #dc2626;border-radius:10px;padding:10px 13px;display:flex;justify-content:space-between;align-items:center;gap:8px;">
          <div>
            <div style="font-size:11px;font-weight:800;color:#991b1b;text-transform:uppercase;">Follow-ups Due</div>
            <div style="font-size:12.5px;font-weight:700;color:#0f172a;margin-top:2px;"><?= $overdueFuCnt ?> client follow-up(s) due / overdue</div>
          </div>
          <span style="font-size:12px;font-weight:800;color:#dc2626;">View →</span>
        </div>
        <?php endif; ?>
        <?php if ((int)$metrics['for_approval'] > 0): ?>
        <div onclick="switchMktTab('view-approval-center')" style="cursor:pointer;background:#fffbeb;border:1px solid #fde68a;border-left:4px solid #d97706;border-radius:10px;padding:10px 13px;display:flex;justify-content:space-between;align-items:center;gap:8px;">
          <div>
            <div style="font-size:11px;font-weight:800;color:#92400e;text-transform:uppercase;">Pending Approval</div>
            <div style="font-size:12.5px;font-weight:700;color:#0f172a;margin-top:2px;"><?= (int)$metrics['for_approval'] ?> awaiting Owner / Admin</div>
          </div>
          <span style="font-size:12px;font-weight:800;color:#d97706;">Review →</span>
        </div>
        <?php endif; ?>
        <?php if ($newLeadsCnt > 0): ?>
        <div onclick="switchMktTab('view-inquiries')" style="cursor:pointer;background:#eff6ff;border:1px solid #bfdbfe;border-left:4px solid #1d4ed8;border-radius:10px;padding:10px 13px;display:flex;justify-content:space-between;align-items:center;gap:8px;">
          <div>
            <div style="font-size:11px;font-weight:800;color:#1e40af;text-transform:uppercase;">Active Client Leads</div>
            <div style="font-size:12.5px;font-weight:700;color:#0f172a;margin-top:2px;"><?= $newLeadsCnt ?> inquiry lead(s) in pipeline</div>
          </div>
          <span style="font-size:12px;font-weight:800;color:#1d4ed8;">Open →</span>
        </div>
        <?php endif; ?>
      </div>
      <?php endif; ?>

      <!-- Clean 1-Row Filter & Quick Action Bar -->
      <div class="m-card" style="margin-bottom:14px;padding:10px 14px;background:#fff;border:1px solid #e2e8f0;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:8px;">
        <div style="display:flex;align-items:center;gap:7px;flex-wrap:wrap;font-size:12px;">
          <b style="color:#0f172a;font-size:12px;">Filter Pipeline:</b>
          <select id="dashGlobalYear" onchange="applyGlobalDashboardFilters()" style="padding:5px 9px;border:1px solid #cbd5e1;border-radius:7px;font-size:12px;font-weight:700;background:#fff;">
            <option value="ALL">All Years</option>
          </select>
          <select id="dashGlobalMonth" onchange="applyGlobalDashboardFilters()" style="padding:5px 9px;border:1px solid #cbd5e1;border-radius:7px;font-size:12px;background:#fff;">
            <option value="ALL">All Months</option>
            <option value="01">January</option><option value="02">February</option><option value="03">March</option>
            <option value="04">April</option><option value="05">May</option><option value="06">June</option>
            <option value="07">July</option><option value="08">August</option><option value="09">September</option>
            <option value="10">October</option><option value="11">November</option><option value="12">December</option>
          </select>
          <select id="dashGlobalNature" onchange="applyGlobalDashboardFilters()" style="padding:5px 9px;border:1px solid #cbd5e1;border-radius:7px;font-size:12px;background:#fff;max-width:165px;">
            <option value="ALL">All Service Lines</option>
          </select>
          <select id="dashGlobalSpecialist" onchange="applyGlobalDashboardFilters()" style="padding:5px 9px;border:1px solid #cbd5e1;border-radius:7px;font-size:12px;background:#fff;max-width:165px;">
            <option value="ALL">All Specialists</option>
          </select>
        </div>
        <div style="display:flex;align-items:center;gap:7px;flex-wrap:wrap;">
          <button type="button" class="btn btn-outline btn-sm" onclick="switchMktTab('view-inquiries')" style="padding:6px 11px;font-size:12px;">+ New Inquiry</button>
          <button type="button" class="btn btn-sm" onclick="switchMktTab('view-create-proposal')" style="padding:6px 12px;font-size:12px;">+ Create Proposal</button>
        </div>
      </div>

      <!-- 5 Clean Operational KPI Cards (Zero Hardcoded Names) -->
      <div class="kpi-row" id="dashSecKpi">
        <div class="kpi-card kpi-blue" onclick="switchMktTab('view-proposal-monitoring')">
          <div class="kpi-icon" style="color:#2563eb;">📄</div>
          <div class="kpi-info">
            <div class="k-label">Total Proposals</div>
            <div class="k-val" id="kpiValTotal"><?= number_format($metrics['total_proposals']) ?></div>
            <div class="k-sub up" id="kpiSubTotal">Live Active Registry</div>
          </div>
        </div>

        <div class="kpi-card kpi-amber" onclick="switchMktTab('view-approval-center')">
          <div class="kpi-icon" style="color:#d97706;">🕒</div>
          <div class="kpi-info">
            <div class="k-label">Pending Approval</div>
            <div class="k-val" id="kpiValApproval"><?= number_format($metrics['for_approval']) ?></div>
            <div class="k-sub">Awaiting Owner / Admin Review</div>
          </div>
        </div>

        <div class="kpi-card kpi-cyan" onclick="switchMktTab('view-proposal-monitoring')">
          <div class="kpi-icon" style="color:#0284c7;">✈️</div>
          <div class="kpi-info">
            <div class="k-label">Approved &amp; Sent</div>
            <div class="k-val" id="kpiValSent"><?= number_format($metrics['proposals_sent']) ?></div>
            <div class="k-sub up"><?= $approvedUnsentCnt > 0 ? "{$approvedUnsentCnt} ready to email" : 'All approved dispatched' ?></div>
          </div>
        </div>

        <div class="kpi-card kpi-green" onclick="switchMktTab('view-operations-turnover')">
          <div class="kpi-icon" style="color:#16a34a;">🤝</div>
          <div class="kpi-info">
            <div class="k-label">Engaged Clients</div>
            <div class="k-val" id="kpiValEngaged"><?= number_format($metrics['engaged_clients']) ?></div>
            <div class="k-sub up" id="kpiSubConv"><?= number_format($metrics['conversion_rate'], 1) ?>% conversion rate</div>
          </div>
        </div>

        <div class="kpi-card kpi-purple" onclick="switchMktTab('view-inquiries')">
          <div class="kpi-icon" style="color:#7c3aed;">🏢</div>
          <div class="kpi-info">
            <div class="k-label">Client Inquiries</div>
            <div class="k-val" id="kpiValQuotation"><?= number_format($totalClientsCnt) ?></div>
            <div class="k-sub" id="kpiSubQuotation"><?= $qualifiedClientsCnt ?> Qualified &bull; <?= $newLeadsCnt ?> Active Leads</div>
          </div>
        </div>
      </div>

      <!-- Middle Row: Service Line Breakdown + 6-Stage Proposal Pipeline & Monthly Trend -->
      <div class="mid-grid" id="dashSecMid">
        <div class="m-card" id="dashSecNature">
          <div class="m-card-head">
            <h3>Proposals by Service Line (Live)</h3>
            <span style="font-size:11.5px;color:#64748b;">Click slice or row to filter</span>
          </div>
          <div class="nature-wrap">
            <div style="position:relative;width:175px;height:175px;margin:0 auto;">
              <canvas id="natureDonutChart" width="175" height="175"></canvas>
              <div style="position:absolute;inset:0;display:flex;flex-direction:column;align-items:center;justify-content:center;pointer-events:none;">
                <b style="font-size:22px;font-weight:900;color:#0f172a;line-height:1;"><?= number_format($metrics['total_proposals']) ?></b>
                <span style="font-size:11px;font-weight:700;color:#64748b;margin-top:2px;">Proposals</span>
              </div>
            </div>

            <table class="nature-table">
              <thead>
                <tr>
                  <th>Service Line</th>
                  <th style="text-align:right;">Count</th>
                  <th style="text-align:right;">Share</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($metrics['nature_breakdown'] as $cat): ?>
                  <tr onclick="jumpFilterByNature('<?= htmlspecialchars($cat['key'], ENT_QUOTES) ?>')" style="cursor:pointer;" title="Click to filter Proposal Monitoring by <?= htmlspecialchars($cat['name']) ?>">
                    <td>
                      <span class="color-sq" style="background:<?= htmlspecialchars($cat['color']) ?>;"></span>
                      <b><?= htmlspecialchars($cat['name']) ?></b>
                    </td>
                    <td style="text-align:right;font-weight:700;"><?= (int)$cat['count'] ?></td>
                    <td style="text-align:right;"><?= (int)$cat['pct'] ?>%</td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>

        <div style="display:flex;flex-direction:column;gap:16px;">
          <!-- 6-Stage Proposal Pipeline -->
          <div class="m-card">
            <div class="m-card-head">
              <h3>Proposal Pipeline (Click Any Stage to Filter)</h3>
            </div>
            <div class="pipe-row">
              <div class="pipe-box" style="background:#f1f5f9;" onclick="filterProposalsByStatus('Draft / For Revision')">
                <div class="p-icon">📝</div>
                <div class="p-lbl">Draft /<br>For Revision</div>
                <div class="p-num" id="pipeNumDraft"><?= (int)$metrics['pipe_draft'] ?></div>
              </div>
              <span class="pipe-arrow">&#10095;</span>
              <div class="pipe-box" style="background:#fef9c3;" onclick="switchMktTab('view-approval-center')">
                <div class="p-icon">🕒</div>
                <div class="p-lbl">For<br>Approval</div>
                <div class="p-num" id="pipeNumApproval"><?= (int)$metrics['pipe_approval'] ?></div>
              </div>
              <span class="pipe-arrow">&#10095;</span>
              <div class="pipe-box" style="background:#e0f2fe;" onclick="filterProposalsByStatus('Sent')">
                <div class="p-icon">✈️</div>
                <div class="p-lbl">Approved /<br>Sent</div>
                <div class="p-num" id="pipeNumSent"><?= (int)$metrics['pipe_sent'] ?></div>
              </div>
              <span class="pipe-arrow">&#10095;</span>
              <div class="pipe-box" style="background:#f3e8ff;" onclick="switchMktTab('view-followup-tracker')">
                <div class="p-icon">📞</div>
                <div class="p-lbl">For<br>Follow-up</div>
                <div class="p-num" id="pipeNumFollowup"><?= (int)$metrics['pipe_followup'] ?></div>
              </div>
              <span class="pipe-arrow">&#10095;</span>
              <div class="pipe-box" style="background:#dcfce7;" onclick="switchMktTab('view-operations-turnover')">
                <div class="p-icon">🤝</div>
                <div class="p-lbl">Engaged</div>
                <div class="p-num" id="pipeNumEngaged"><?= (int)$metrics['pipe_engaged'] ?></div>
              </div>
              <span class="pipe-arrow">&#10095;</span>
              <div class="pipe-box" style="background:#fee2e2;" onclick="filterProposalsByStatus('Declined')">
                <div class="p-icon">✖️</div>
                <div class="p-lbl">Declined /<br>Closed</div>
                <div class="p-num" id="pipeNumDeclined"><?= (int)$metrics['pipe_declined'] ?></div>
              </div>
            </div>
          </div>

          <!-- Monthly Proposal & Pipeline Trend (Engaged / Pending / Closed + Trendline + Custom Filters) -->
          <div class="m-card" id="dashSecTrend">
            <div class="m-card-head" style="margin-bottom:8px;flex-wrap:wrap;gap:6px;">
              <h3>Pipeline &amp; Monthly Trend Analytics</h3>
              <div style="display:flex;gap:5px;flex-wrap:wrap;">
                <button type="button" class="nature-pill-btn active" id="btnTrendCount" onclick="setTrendMetric('count')" style="padding:3px 9px;font-size:11px;">Deal Count</button>
                <button type="button" class="nature-pill-btn" id="btnTrendValue" onclick="setTrendMetric('value')" style="padding:3px 9px;font-size:11px;">Revenue (&#8369;)</button>
              </div>
            </div>

            <!-- Custom Analytics Filter Bar -->
            <div style="display:flex;flex-wrap:wrap;gap:6px;align-items:center;margin-bottom:8px;padding:7px 9px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;font-size:11px;">
              <select id="trendFilterYear" onchange="renderMonthlyTrendChart()" style="padding:3px 7px;border:1px solid #cbd5e1;border-radius:6px;font-size:11px;font-weight:700;background:#fff;">
                <option value="ALL">All Years</option>
              </select>
              <select id="trendFilterNature" onchange="renderMonthlyTrendChart()" style="padding:3px 7px;border:1px solid #cbd5e1;border-radius:6px;font-size:11px;background:#fff;max-width:130px;">
                <option value="ALL">All Natures</option>
              </select>
              <select id="trendFilterSpecialist" onchange="renderMonthlyTrendChart()" style="padding:3px 7px;border:1px solid #cbd5e1;border-radius:6px;font-size:11px;background:#fff;max-width:135px;">
                <option value="ALL">All Specialists</option>
              </select>
              <label style="display:inline-flex;align-items:center;gap:3px;cursor:pointer;font-weight:700;color:#047857;margin-left:auto;">
                <input type="checkbox" id="chkTrendEngaged" checked onchange="renderMonthlyTrendChart()"> Engaged
              </label>
              <label style="display:inline-flex;align-items:center;gap:3px;cursor:pointer;font-weight:700;color:#1d4ed8;">
                <input type="checkbox" id="chkTrendPending" checked onchange="renderMonthlyTrendChart()"> Pending
              </label>
              <label style="display:inline-flex;align-items:center;gap:3px;cursor:pointer;font-weight:700;color:#b91c1c;">
                <input type="checkbox" id="chkTrendClosed" checked onchange="renderMonthlyTrendChart()"> Closed
              </label>
              <label style="display:inline-flex;align-items:center;gap:3px;cursor:pointer;font-weight:700;color:#0f172a;">
                <input type="checkbox" id="chkTrendLine" checked onchange="renderMonthlyTrendChart()"> Trendline
              </label>
            </div>

            <!-- Live Deal Status Summary Pills (Engaged / Pending / Closed + Conversion) -->
            <div id="trendStatusSummary" style="display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:6px;margin-bottom:8px;font-size:11px;">
              <div style="background:#ecfdf5;border:1px solid #a7f3d0;border-radius:7px;padding:5px 8px;">
                <div style="color:#047857;font-weight:700;font-size:10px;text-transform:uppercase;">Engaged</div>
                <b id="sumEngagedVal" style="color:#065f46;font-size:13px;">0</b>
              </div>
              <div style="background:#eff6ff;border:1px solid #bfdbfe;border-radius:7px;padding:5px 8px;">
                <div style="color:#1d4ed8;font-weight:700;font-size:10px;text-transform:uppercase;">Pending</div>
                <b id="sumPendingVal" style="color:#1e3a8a;font-size:13px;">0</b>
              </div>
              <div style="background:#fef2f2;border:1px solid #fecaca;border-radius:7px;padding:5px 8px;">
                <div style="color:#b91c1c;font-weight:700;font-size:10px;text-transform:uppercase;">Closed</div>
                <b id="sumClosedVal" style="color:#991b1b;font-size:13px;">0</b>
              </div>
              <div style="background:#f8fafc;border:1px solid #cbd5e1;border-radius:7px;padding:5px 8px;">
                <div style="color:#475569;font-weight:700;font-size:10px;text-transform:uppercase;">Conversion</div>
                <b id="sumConvRate" style="color:#0f172a;font-size:13px;">0%</b>
              </div>
            </div>

            <div style="position:relative;height:185px;width:100%;">
              <canvas id="monthlyTrendChart"></canvas>
            </div>
          </div>
        </div>
      </div>

      <!-- Bottom Row: Recent Proposals + Follow-up & Action Items -->
      <div class="bot-grid" id="dashSecBottom">
        <div class="m-card">
          <div class="m-card-head">
            <h3>Recent Proposals</h3>
            <button class="view-all-link" onclick="switchMktTab('view-proposal-monitoring')">View All &#10095;</button>
          </div>
          <table class="mkt-table searchable-table">
            <thead>
              <tr>
                <th>Ref. No.</th>
                <th>Client</th>
                <th>Nature / Specialist</th>
                <th style="text-align:right;">PF (Final)</th>
                <th style="text-align:center;">Status</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach (array_slice($store['proposals'], 0, 5) as $p): ?>
                <tr>
                  <td><a href="proposal_pdf.php?ref=<?= urlencode($p['ref_no']) ?>" target="_blank" style="color:#0f172a;font-weight:800;text-decoration:none;"><?= htmlspecialchars($p['ref_no']) ?></a></td>
                  <td><b><?= htmlspecialchars($p['client_name']) ?></b><br><small style="color:#64748b;"><?= htmlspecialchars($p['scope_summary']) ?></small></td>
                  <td>
                    <b style="color:#1e3a8a;"><?= htmlspecialchars($p['nature']) ?></b><br>
                    <small style="color:#475569;"><?= htmlspecialchars($p['prepared_by']) ?> (<?= htmlspecialchars($p['contract_type'] ?? 'Proposal') ?>)</small>
                  </td>
                  <td style="text-align:right;font-weight:800;">&#8369;<?= number_format((float)$p['final_pf']) ?></td>
                  <td style="text-align:center;"><?= kmc_mkt_status_badge($p['status']) ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>

        <div class="m-card">
          <div class="m-card-head">
            <h3>Follow-up &amp; Action Items</h3>
            <button class="view-all-link" onclick="switchMktTab('view-followup-tracker')">View All &#10095;</button>
          </div>
          <table class="mkt-table searchable-table">
            <tbody>
              <?php foreach (array_slice($store['followups'], 0, 5) as $f): ?>
                <tr>
                  <td style="white-space:nowrap;width:1%;"><span class="date-chip" style="display:inline-flex;align-items:center;gap:5px;white-space:nowrap;"><span>📅</span><span><?= htmlspecialchars($f['date_badge']) ?></span></span></td>
                  <td><b><?= htmlspecialchars($f['client_name']) ?></b><br><small style="color:#64748b;">Assigned: <?= htmlspecialchars($f['assigned_to']) ?></small></td>
                  <td style="color:#334155;"><?= htmlspecialchars($f['remarks']) ?></td>
                  <td style="text-align:right;"><?= kmc_mkt_status_badge($f['status']) ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>
    </section>

    <!-- =====================================================================
         TAB 2: CLIENT INQUIRIES (EXECUTIVE INTAKE & SPECIALIST ASSIGNMENT)
         ===================================================================== -->
    <?php
      $inqTotal = count($store['clients']);
      $inqNewCnt = 0; $inqQualCnt = 0; $inqAuditCnt = 0; $inqMonthCnt = 0; $inqTaxCnt = 0;
      foreach ($store['clients'] as $ic) {
          $iqSt = $ic['inquiry_status'] ?? 'New';
          if ($iqSt === 'Qualified') $inqQualCnt++; elseif ($iqSt === 'New') $inqNewCnt++;
          $ict = strtolower((string)($ic['contract_type'] ?? ''));
          if (strpos($ict, 'audit') !== false) $inqAuditCnt++;
          elseif (strpos($ict, 'month') !== false) $inqMonthCnt++;
          else $inqTaxCnt++;
      }
    ?>
    <section class="mkt-view <?= $activeTab === 'view-inquiries' ? 'active' : '' ?>" id="view-inquiries">
      <div class="inq-kpi-strip">
        <div class="inq-kpi-box">
          <small>Total Client Inquiries</small>
          <b><?= $inqTotal ?></b>
        </div>
        <div class="inq-kpi-box">
          <small>New / For Qualification</small>
          <b style="color:#1d4ed8;"><?= $inqNewCnt ?></b>
        </div>
        <div class="inq-kpi-box">
          <small>Qualified Leads</small>
          <b style="color:#15803d;"><?= $inqQualCnt ?></b>
        </div>
        <div class="inq-kpi-box">
          <small>By Service Category</small>
          <div style="font-size:12px;font-weight:700;color:#334155;margin-top:6px;">
            Audit: <b style="display:inline;font-size:13px;color:#1d4ed8;"><?= $inqAuditCnt ?></b> &bull;
            Monthly: <b style="display:inline;font-size:13px;color:#0f766e;"><?= $inqMonthCnt ?></b> &bull;
            Tax: <b style="display:inline;font-size:13px;color:#b45309;"><?= $inqTaxCnt ?></b>
          </div>
        </div>
      </div>

      <div class="m-card" style="margin-bottom:18px;">
        <div class="m-card-head" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;">
          <div>
            <h3 style="margin:0;">Client Inquiry Lookup &amp; Intake</h3>
            <div style="font-size:12px;color:#64748b;margin-top:2px;">Search company first — view existing 360° profile or encode a new inquiry if not found</div>
          </div>
          <button type="button" class="btn btn-sm" id="toggleNewInqBtn" onclick="toggleCompactInquiryForm()">&#10010; New Client Inquiry</button>
        </div>

        <!-- Step 1: Search-First Company Lookup -->
        <div style="background:#f8fafc;border:1px solid #cbd5e1;border-radius:10px;padding:12px 14px;margin-bottom:12px;">
          <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
            <input type="text" id="inqCompanyLookup" oninput="runInqCompanyLookup()" placeholder="🔍 Search existing company name, TIN, or Client ID first..." style="flex:1;min-width:240px;height:38px;padding:0 12px;border-radius:8px;border:1px solid #94a3b8;font-size:13px;background:#ffffff;color:#0f172a;">
            <button type="button" class="btn btn-sm" style="background:#e2e8f0;color:#0f172a;" onclick="clearInqCompanyLookup()">Clear</button>
          </div>
          <div id="inqLookupResults" style="display:none;margin-top:10px;"></div>
        </div>

        <!-- Step 2: Compact Collapsible New Client Inquiry Form -->
        <div id="compactInqFormWrap" style="display:none;border-top:1px solid #e2e8f0;padding-top:12px;">
          <form method="post" enctype="multipart/form-data">
            <input type="hidden" name="mkt_action" value="add_client_inquiry">
            <input type="hidden" name="return_tab" value="view-inquiries">

            <div class="inq-pro-section" style="margin-bottom:10px;padding:12px 14px;">
              <div class="inq-pro-grid-3" style="gap:10px 12px;">
                <div class="f-group">
                  <label>Inquiry Source *</label>
                  <select name="source" required>
                    <option value="Walk-in (Office Visit)">Walk-in (Office Visit)</option>
                    <option value="Existing Client (Additional Service)">Existing Client (Additional Service)</option>
                    <option value="Client Referral">Client Referral</option>
                    <option value="Facebook Page / Social Media">Facebook Page / Social Media</option>
                  </select>
                </div>
                <div class="f-group">
                  <label>Service / Contract Type *</label>
                  <select name="contract_type" required>
                    <option value="Audit Contract">Audit Contract</option>
                    <option value="Monthly Retainers">Monthly Retainers</option>
                    <option value="Tax Department">Tax Department</option>
                  </select>
                </div>
                <div class="f-group">
                  <label>Marketing Specialist Assigned *</label>
                  <select name="assigned_specialist" required>
                    <?php foreach ($mktAccessStaff as $hs):
                      $sel = (strtolower($hs['full_name']) === strtolower($hrisUserName)) ? 'selected' : '';
                    ?>
                      <option value="<?= htmlspecialchars($hs['full_name']) ?>" <?= $sel ?>><?= htmlspecialchars($hs['full_name']) ?></option>
                    <?php endforeach; ?>
                  </select>
                </div>

                <div class="f-group">
                  <label>Client / Company Name *</label>
                  <input type="text" id="inqCompanyNameInput" name="company_name" required placeholder="e.g. SNS Construction & Supply OPC">
                </div>
                <div class="f-group">
                  <label>Business Classification</label>
                  <select name="business_type">
                    <option value="Individual/Professional">Individual/Professional</option>
                    <option value="Sole Proprietorship">Sole Proprietorship</option>
                    <option value="Domestic Corporation" selected>Domestic Corporation</option>
                    <option value="One Person Corporation">One Person Corporation</option>
                    <option value="Partnership">Partnership</option>
                    <option value="Representative Office">Representative Office</option>
                    <option value="Branch Office of Foreign Corporation">Branch Office of Foreign Corporation</option>
                    <option value="Non Stock / Non Profit Corporation">Non Stock / Non Profit Corporation</option>
                  </select>
                </div>
                <div class="f-group">
                  <label>VAT Registered Status</label>
                  <select name="vat_status">
                    <option value="VAT">VAT</option>
                    <option value="Non VAT">Non VAT</option>
                    <option value="Not Yet Registered">Not Yet Registered</option>
                    <option value="To Be Verified">To Be Verified</option>
                  </select>
                </div>
                <div class="f-group">
                  <label>BIR TIN</label>
                  <input type="text" name="tin" placeholder="000-000-000-000">
                </div>

                <div class="f-group">
                  <label>BIR RDO Code</label>
                  <input type="text" name="rdo" value="RDO 026 - Malabon/Navotas">
                </div>
                <div class="f-group">
                  <label>Contact Person</label>
                  <input type="text" name="contact_person" placeholder="Authorized Representative">
                </div>
                <div class="f-group">
                  <label>Client Email *</label>
                  <input type="email" name="email" required placeholder="client@company.com">
                </div>

                <div class="f-group">
                  <label>Phone / Viber</label>
                  <input type="text" name="phone" placeholder="+63 917 000 0000">
                </div>
                <div class="f-group" style="grid-column:span 2;">
                  <label>Registered Business Address</label>
                  <input type="text" name="address" placeholder="Street, Barangay, City">
                </div>

                <div class="f-group">
                  <label>Upload BIR COR (Form 2303)</label>
                  <input type="file" name="cor_file" accept=".pdf,.jpg,.jpeg,.png">
                </div>
                <div class="f-group">
                  <label>Upload SEC / Supporting Docs</label>
                  <input type="file" name="other_docs" accept=".pdf,.jpg,.jpeg,.png">
                </div>
                <div class="f-group" style="display:flex;align-items:flex-end;justify-content:flex-end;gap:8px;">
                  <button type="button" class="btn btn-sm" style="background:#e2e8f0;color:#0f172a;height:38px;" onclick="toggleCompactInquiryForm(false)">Cancel</button>
                  <button type="submit" class="btn" style="height:38px;padding:0 18px;font-size:13px;font-weight:700;">&#10010; Save Inquiry</button>
                </div>
              </div>
            </div>
          </form>
        </div>
      </div>

      <!-- Marketing Company Profile 360° Modal -->
      <div id="mktClient360Overlay" onclick="if(event.target===this)closeMktClient360()" style="display:none;position:fixed;inset:0;background:rgba(15,23,42,0.58);z-index:2000;align-items:center;justify-content:center;padding:16px;">
        <div style="background:#ffffff;border-radius:14px;width:820px;max-width:100%;max-height:88vh;overflow-y:auto;box-shadow:0 24px 60px rgba(15,23,42,0.35);">
          <div style="background:#0f172a;color:#ffffff;padding:14px 18px;display:flex;align-items:center;justify-content:space-between;position:sticky;top:0;z-index:2;">
            <div>
              <h3 id="mktC360Title" style="margin:0;font-size:15px;font-weight:800;">Company Profile 360°</h3>
              <div id="mktC360Sub" style="font-size:11.5px;color:#94a3b8;margin-top:2px;"></div>
            </div>
            <button type="button" onclick="closeMktClient360()" style="background:rgba(255,255,255,0.12);border:none;color:#ffffff;width:30px;height:30px;border-radius:8px;font-size:18px;cursor:pointer;">&times;</button>
          </div>
          <div id="mktC360Body" style="padding:18px;"></div>
        </div>
      </div>

      <?php
        $engagedClientIds = [];
        $engagedClientNames = [];
        foreach (($store['proposals'] ?? []) as $prEngChk) {
            if (strtolower(trim((string)($prEngChk['status'] ?? ''))) === 'engaged') {
                $eCid = trim((string)($prEngChk['client_id'] ?? ''));
                $eCnm = strtolower(trim((string)($prEngChk['client_name'] ?? '')));
                if ($eCid !== '') $engagedClientIds[$eCid] = true;
                if ($eCnm !== '') $engagedClientNames[$eCnm] = true;
            }
        }
        $activeInquiryClients = array_values(array_filter($store['clients'] ?? [], function($clRow) use ($engagedClientIds, $engagedClientNames) {
            $idKey = trim((string)($clRow['id'] ?? ''));
            $nmKey = strtolower(trim((string)($clRow['company_name'] ?? '')));
            return !isset($engagedClientIds[$idKey]) && !isset($engagedClientNames[$nmKey]);
        }));
      ?>
      <div class="m-card">
        <div class="m-card-head" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;">
          <div>
            <h3 style="margin:0;">Active Client Inquiries (<?= count($activeInquiryClients) ?> Leads)</h3>
            <div style="font-size:12px;color:#64748b;margin-top:2px;">Prospects not yet engaged &bull; Already-engaged clients are hidden here (use search above for repeat engagements)</div>
          </div>
          <div class="inq-filter-bar">
            <select id="inqFilterService" onchange="filterInquiriesTable()">
              <option value="">All Services</option>
              <option value="audit">Audit Contract</option>
              <option value="monthly">Monthly Retainers</option>
              <option value="tax">Tax Department</option>
            </select>
            <select id="inqFilterSpec" onchange="filterInquiriesTable()">
              <option value="">All Specialists</option>
              <?php foreach ($mktAccessStaff as $hs): ?>
                <option value="<?= htmlspecialchars(strtolower($hs['full_name'])) ?>"><?= htmlspecialchars($hs['full_name']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
        </div>
        <div style="overflow-x:auto;">
          <table class="mkt-table searchable-table" id="activeInquiriesTable">
            <thead>
              <tr>
                <th style="white-space:nowrap;">Client ID</th>
                <th>Company / Client</th>
                <th>Inquiry Source</th>
                <th>Service &amp; Specialist</th>
                <th>Contact &amp; Email</th>
                <th>COR &amp; Docs</th>
                <th>Next Step</th>
              </tr>
            </thead>
            <tbody>
              <?php if (empty($activeInquiryClients)): ?>
                <tr><td colspan="7" style="text-align:center;color:#64748b;padding:22px;">All recorded client inquiries have already been engaged! Click <b>+ New Client Inquiry</b> above to add a new lead.</td></tr>
              <?php endif; ?>
              <?php foreach ($activeInquiryClients as $c):
                $cTypeRaw = $c['contract_type'] ?? 'Monthly Retainers';
                $cTypeLow = strtolower((string)$cTypeRaw);
                if (strpos($cTypeLow, 'audit') !== false) {
                    $cTypeDisp = 'Audit Contract'; $cSvcKey = 'audit'; $cNatureVal = 'Audit';
                } elseif (strpos($cTypeLow, 'month') !== false) {
                    $cTypeDisp = 'Monthly Retainers'; $cSvcKey = 'monthly'; $cNatureVal = 'Monthly';
                } else {
                    $cTypeDisp = 'Tax Department'; $cSvcKey = 'tax'; $cNatureVal = 'Tax Department (includes LOA and SEC)';
                }
                $rInfo = $routingMap[$cTypeRaw] ?? ['specialist' => 'Kayla', 'nature' => $cNatureVal];
                $bType = $c['business_type'] ?? 'Corporate Client';
                $vStat = $c['vat_status'] ?? '';
                $bTypeDisp = $vStat !== '' ? ($bType . ' · ' . $vStat) : $bType;
                $cTin = $c['tin'] ?? 'N/A';
                $cSrc = $c['source'] ?? $c['inquiry_source'] ?? 'Direct Referral';
                $cSpec = $c['assigned_specialist'] ?? $c['specialist_assigned'] ?? $rInfo['specialist'];
                $cPerson = $c['contact_person'] ?? $c['company_name'];
                $cMail = $c['email'] ?? 'client@kmc.com';
                $cCor = $c['cor_file'] ?? '';
                $cDocs = $c['other_docs'] ?? '';
              ?>
                <tr data-svc="<?= htmlspecialchars($cSvcKey) ?>" data-spec="<?= htmlspecialchars(strtolower((string)$cSpec)) ?>">
                  <td style="white-space:nowrap;">
                    <button type="button" class="btn btn-sm" style="background:#0284c7;margin-bottom:4px;" onclick="openMktClient360('<?= htmlspecialchars($c['id'] ?? '') ?>')">360° View</button><br>
                    <b style="color:#0f172a;font-size:11.5px;"><?= htmlspecialchars($c['id'] ?? '') ?></b>
                  </td>
                  <td>
                    <a href="#" onclick="event.preventDefault();openMktClient360('<?= htmlspecialchars($c['id'] ?? '') ?>')" style="font-weight:800;color:#0f172a;font-size:13px;text-decoration:none;"><?= htmlspecialchars($c['company_name'] ?? '') ?></a><br>
                    <small style="color:#64748b;"><?= htmlspecialchars($bTypeDisp) ?> &bull; <?= htmlspecialchars($cTin) ?></small>
                  </td>
                  <td><span class="st-pill st-sent" style="white-space:nowrap;"><?= htmlspecialchars($cSrc) ?></span></td>
                  <td style="white-space:nowrap;">
                    <b style="color:#1e3a8a;"><?= htmlspecialchars($cTypeDisp) ?></b><br>
                    <span style="display:inline-block;margin-top:3px;font-size:11px;background:#ecfdf5;color:#047857;border:1px solid #a7f3d0;padding:1px 8px;border-radius:999px;font-weight:700;">👤 <?= htmlspecialchars($cSpec) ?></span>
                  </td>
                  <td><b><?= htmlspecialchars($cPerson) ?></b><br><small style="color:#2563eb;"><?= htmlspecialchars($cMail) ?></small></td>
                  <td style="white-space:nowrap;">
                    <?php
                      $cCorExists = ($cCor !== '' && $cCor !== 'COR.pdf' && is_file(KMC_MKT_UPLOAD_DIR . '/' . basename($cCor)));
                      $cDocExists = ($cDocs !== '' && $cDocs !== 'N/A' && is_file(KMC_MKT_UPLOAD_DIR . '/' . basename($cDocs)));
                    ?>
                    <?php if ($cCorExists): ?>
                      <a href="download_doc.php?file=<?= urlencode(basename($cCor)) ?>" target="_blank" style="font-size:11.5px;color:#15803d;font-weight:700;text-decoration:underline;">📄 COR Uploaded</a>
                    <?php else: ?>
                      <span style="font-size:11px;color:#b45309;font-weight:700;">⏳ COR Pending</span>
                    <?php endif; ?>
                    <br>
                    <?php if ($cDocExists): ?>
                      <a href="download_doc.php?file=<?= urlencode(basename($cDocs)) ?>" target="_blank" style="font-size:11px;color:#1d4ed8;text-decoration:underline;">📎 Supporting Doc</a>
                    <?php else: ?>
                      <small style="color:#94a3b8;">📎 No extra docs</small>
                    <?php endif; ?>
                  </td>
                  <td style="white-space:nowrap;">
                    <div style="display:flex;flex-direction:column;gap:5px;min-width:145px;">
                      <button type="button" class="btn btn-sm" onclick="launchProposalForClient('<?= htmlspecialchars($c['id'] ?? '') ?>', '<?= htmlspecialchars($cNatureVal) ?>', '<?= htmlspecialchars($cTypeDisp) ?>', '<?= htmlspecialchars($cSpec) ?>')">
                        &#9889; Generate Proposal
                      </button>
                      <form method="post" style="display:flex;gap:4px;align-items:center;margin:0;">
                        <input type="hidden" name="mkt_action" value="update_inquiry_status">
                        <input type="hidden" name="return_tab" value="view-inquiries">
                        <input type="hidden" name="client_id" value="<?= htmlspecialchars($c['id'] ?? '') ?>">
                        <?php $qSt = $c['inquiry_status'] ?? 'New'; ?>
                        <select name="inquiry_status" onchange="this.form.submit()" style="width:100%;font-size:11px;padding:4px 6px;border-radius:6px;border:1px solid #cbd5e1;font-weight:700;background:<?= $qSt === 'Qualified' ? '#dcfce7' : ($qSt === 'Disqualified' ? '#fee2e2' : '#f8fafc') ?>;">
                          <option value="New" <?= $qSt === 'New' ? 'selected' : '' ?>>Status: New</option>
                          <option value="Qualified" <?= $qSt === 'Qualified' ? 'selected' : '' ?>>✓ Qualified</option>
                          <option value="Disqualified" <?= $qSt === 'Disqualified' ? 'selected' : '' ?>>✕ Disqualified</option>
                        </select>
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
        window.__MKT_CLIENTS_DATA = <?= json_encode(array_values($store['clients'] ?? []), JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_AMP) ?>;
        window.__MKT_STAFF_NAMES = <?= json_encode(array_values(array_map(fn($hs) => (string)$hs['full_name'], $mktAccessStaff)), JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_AMP) ?>;
        window.__MKT_PROPOSALS_DATA = <?= json_encode(array_values($store['proposals'] ?? []), JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_AMP) ?>;

        function mktEsc(s) {
          return String(s ?? '').replace(/[&<>"']/g, function(c) {
            return ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[c];
          });
        }
        function normSvcInfo(ct) {
          var low = String(ct || '').toLowerCase();
          if (low.indexOf('audit') !== -1) return { disp: 'Audit Contract', nature: 'Audit' };
          if (low.indexOf('month') !== -1) return { disp: 'Monthly Retainers', nature: 'Monthly' };
          return { disp: 'Tax Department', nature: 'Tax Department (includes LOA and SEC)' };
        }
        function toggleCompactInquiryForm(forceOpen, prefillName) {
          var wrap = document.getElementById('compactInqFormWrap');
          var btn = document.getElementById('toggleNewInqBtn');
          if (!wrap) return;
          var willOpen = (typeof forceOpen === 'boolean') ? forceOpen : (wrap.style.display === 'none');
          wrap.style.display = willOpen ? 'block' : 'none';
          if (btn) btn.textContent = willOpen ? '✕ Close Form' : '✚ New Client Inquiry';
          if (willOpen && prefillName) {
            var inp = document.getElementById('inqCompanyNameInput');
            if (inp) { inp.value = prefillName; inp.focus(); }
          }
        }
        function clearInqCompanyLookup() {
          var inp = document.getElementById('inqCompanyLookup');
          var box = document.getElementById('inqLookupResults');
          if (inp) inp.value = '';
          if (box) { box.style.display = 'none'; box.innerHTML = ''; }
        }
        function runInqCompanyLookup() {
          var q = (document.getElementById('inqCompanyLookup')?.value || '').trim();
          var box = document.getElementById('inqLookupResults');
          if (!box) return;
          if (q.length < 2) { box.style.display = 'none'; box.innerHTML = ''; return; }
          var qLow = q.toLowerCase();
          var matches = (window.__MKT_CLIENTS_DATA || []).filter(function(c) {
            var hay = ((c.company_name || '') + ' ' + (c.tin || '') + ' ' + (c.id || '') + ' ' + (c.contact_person || '')).toLowerCase();
            return hay.indexOf(qLow) !== -1;
          });
          box.style.display = 'block';
          if (matches.length > 0) {
            box.innerHTML =
              '<div style="font-size:11.5px;font-weight:800;color:#15803d;margin-bottom:6px;">✓ Found ' + matches.length + ' existing company record(s) — open 360° profile instead of creating a duplicate:</div>' +
              '<div style="display:flex;flex-direction:column;gap:6px;">' +
              matches.slice(0, 6).map(function(c) {
                var si = normSvcInfo(c.contract_type);
                var sp = c.assigned_specialist || c.specialist_assigned || 'Kayla';
                return '<div style="display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap;background:#ffffff;border:1px solid #bbf7d0;border-radius:8px;padding:8px 12px;">' +
                  '<div><b style="color:#0f172a;font-size:13px;">' + mktEsc(c.company_name) + '</b> <span style="font-size:11px;color:#64748b;">(' + mktEsc(c.id) + ' · TIN: ' + mktEsc(c.tin || 'N/A') + ')</span><br>' +
                  '<small style="color:#475569;">' + mktEsc(si.disp) + ' · Assigned: <b>' + mktEsc(sp) + '</b> · ' + mktEsc(c.email || '') + '</small></div>' +
                  '<div style="display:flex;gap:6px;flex-wrap:wrap;">' +
                    '<button type="button" class="btn btn-sm" style="background:#0284c7;" onclick="openMktClient360(\'' + mktEsc(c.id) + '\')">👁️ Company 360°</button>' +
                    '<button type="button" class="btn btn-sm" onclick="launchProposalForClient(\'' + mktEsc(c.id) + '\',\'' + mktEsc(si.nature) + '\',\'' + mktEsc(si.disp) + '\',\'' + mktEsc(sp) + '\')">⚡ New Proposal</button>' +
                  '</div></div>';
              }).join('') +
              '</div>';
          } else {
            box.innerHTML =
              '<div style="display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap;background:#eff6ff;border:1px solid #bfdbfe;border-radius:8px;padding:10px 12px;">' +
                '<div style="font-size:12.5px;color:#1e3a8a;">No existing company found matching <b>"' + mktEsc(q) + '"</b>. Ready to encode as a new inquiry.</div>' +
                '<button type="button" class="btn btn-sm" onclick="toggleCompactInquiryForm(true, ' + JSON.stringify(q) + ')">✚ Fill Up New Inquiry for "' + mktEsc(q) + '"</button>' +
              '</div>';
          }
        }
        function switchMktC360Tab(paneId, btn) {
          document.querySelectorAll('.mc360-pane').forEach(function(p) { p.style.display = (p.id === paneId) ? 'block' : 'none'; });
          document.querySelectorAll('.mc360-tab').forEach(function(b) {
            b.style.background = '#f1f5f9'; b.style.color = '#334155';
          });
          if (btn) { btn.style.background = '#1d4ed8'; btn.style.color = '#ffffff'; }
        }
        async function openMktClient360(clientId) {
          var c = (window.__MKT_CLIENTS_DATA || []).find(function(x) { return String(x.id) === String(clientId); });
          if (!c) return;
          var ov = document.getElementById('mktClient360Overlay');
          if (ov && ov.parentNode !== document.body) document.body.appendChild(ov);
          var title = document.getElementById('mktC360Title');
          var sub = document.getElementById('mktC360Sub');
          var body = document.getElementById('mktC360Body');
          var si = normSvcInfo(c.contract_type);
          var sp = c.assigned_specialist || c.specialist_assigned || 'Kayla';
          title.textContent = 'Client Dashboard — ' + (c.company_name || '');
          sub.textContent = 'Loading live 360° profile across Marketing, Billing & Operations...';
          body.innerHTML = '<div style="padding:28px;text-align:center;color:#64748b;">Loading full 6-tab Individual Client Dashboard...</div>';
          ov.style.display = 'flex';

          // Fetch live Operations / Billing / Collection / Documents data (same source as KMC Ops Client 360°)
          var opsData = null;
          try {
            var q = 'action=get_client_360&client_code=' + encodeURIComponent(c.id || '') + '&company_name=' + encodeURIComponent(c.company_name || '');
            var res = await fetch('../KMC_Operations/ops_api.php?' + q, { credentials: 'same-origin' });
            var j = await res.json();
            if (j && j.ok) opsData = j;
          } catch (e) {}

          var oc = (opsData && opsData.client) ? opsData.client : null;
          var perms = (opsData && opsData.permissions) ? opsData.permissions : { can_view_billing: true };
          var totals = (opsData && opsData.totals) ? opsData.totals : { billed: 0, collected: 0, outstanding: 0 };
          var fmtMoney = function(v) { return '₱' + Number(v || 0).toLocaleString('en-PH', { minimumFractionDigits: 0, maximumFractionDigits: 2 }); };

          var dispId     = (oc && oc.client_code) ? oc.client_code : (c.id || '—');
          var dispStatus = (oc && oc.status) ? oc.status : (c.inquiry_status || 'Active');
          var dispVat    = (oc && oc.vat_status) ? oc.vat_status : (c.vat_status || (String(c.business_type || '').indexOf('Non-VAT') !== -1 ? 'Non VAT' : 'VAT'));
          var dispClass  = (oc && oc.business_type) ? (oc.business_type + (oc.vat_status ? ' — ' + oc.vat_status : '')) : ((c.business_type || 'Corporate Client') + (c.vat_status ? ' — ' + c.vat_status : ''));
          var dispTeam   = (oc && oc.tl_name && oc.tl_name !== 'Unassigned') ? oc.tl_name : sp;
          var dispTin    = (oc && oc.tin) ? oc.tin : (c.tin || '—');
          var dispRdo    = (oc && oc.rdo_code) ? oc.rdo_code : (c.rdo || '—');
          var dispAddr   = (oc && oc.address) ? oc.address : (c.address || '—');
          var dispContact = (oc && oc.contact_person) ? oc.contact_person : (c.contact_person || '—');
          var dispChannels = [(oc && oc.contact_email) || c.email, (oc && oc.contact_phone) || c.phone, (oc && oc.client_gc_link) || ''].filter(Boolean).join(' · ') || '—';
          var dispAcq    = (oc && oc.date_acquired) ? oc.date_acquired : (c.created_at || '—');
          var dispTrade  = (oc && oc.trade_name) ? oc.trade_name : '—';
          var dispSec    = (oc && oc.sec_dti_no) ? (oc.business_type + ' · ' + oc.sec_dti_no) : (c.business_type || '—');

          sub.textContent = dispId + ' · ' + dispClass + ' · Live synced with KMC Operations & Billing';

          // Engagements: prefer live KMC Ops engagements, fallback to Marketing proposals
          var opsEngs = (opsData && Array.isArray(opsData.engagements) && opsData.engagements.length) ? opsData.engagements : [];
          var mktProps = (window.__MKT_PROPOSALS_DATA || []).filter(function(p) {
            return String(p.client_id || '') === String(c.id) || String(p.client_name || '').toLowerCase() === String(c.company_name || '').toLowerCase();
          });

          var stageNames = {1:'Inquiry',2:'Assessment',3:'Proposal Review',4:'Follow-Up',5:'Engaged',6:'Billing & SOA',7:'Payment Verification',8:'Onboarding',9:'Service Execution',10:'Quality Review',11:'Delivery & Filing',12:'Archived'};

          var engRows = '';
          if (opsEngs.length) {
            engRows = opsEngs.map(function(e) {
              var feeLbl = fmtMoney(e.contract_fee) + (e.engagement_type === 'Monthly Retainer' || e.service_line === 'Monthly' ? '/month' : ' project');
              return '<tr><td><b>' + mktEsc(e.ref_no) + '</b>' + (e.ops_ticket_no ? '<br><small style="color:#1d4ed8;font-weight:700;">🎫 ' + mktEsc(e.ops_ticket_no) + '</small>' : '') + '</td><td><b>' + mktEsc(e.title) + '</b><br><small style="color:#64748b;">' + mktEsc(e.service_line) + '</small></td><td><b>' + mktEsc(feeLbl) + '</b></td><td><span class="st-pill st-sent">' + mktEsc(stageNames[e.stage_no] || 'Active') + '</span></td></tr>';
            }).join('');
          } else if (mktProps.length) {
            engRows = mktProps.map(function(p) {
              return '<tr><td><b>' + mktEsc(p.ref_no || '') + '</b></td><td><b>' + mktEsc(p.scope_summary || p.contract_type || '') + '</b></td><td><b>' + fmtMoney(p.total_fee) + '</b></td><td><span class="st-pill st-sent">' + mktEsc(p.status || 'Proposal') + '</span></td></tr>';
            }).join('');
          } else {
            engRows = '<tr><td colspan="4" style="text-align:center;color:#64748b;padding:18px;">No engagements or proposals recorded yet.</td></tr>';
          }

          var billingList = (opsData && Array.isArray(opsData.billing)) ? opsData.billing : [];
          var billRows = billingList.length
            ? billingList.map(function(b) {
                return '<tr><td><b>' + mktEsc(b.soa_no) + '</b></td><td>' + mktEsc(b.description) + '</td><td>' + mktEsc(String(b.created_at || '').slice(0, 10)) + '</td><td><b>' + fmtMoney(b.total_fee) + '</b></td><td><span class="st-pill st-sent">' + mktEsc(b.payment_status || 'Unpaid') + '</span></td></tr>';
              }).join('')
            : '<tr><td colspan="5" style="text-align:center;color:#64748b;padding:18px;">No billing records yet.</td></tr>';

          var colRows = billingList.length
            ? billingList.map(function(b) {
                var paid = Number(b.amount_paid || 0);
                var bal = Math.max(0, Number(b.total_fee || 0) - paid);
                return '<tr><td><b>' + mktEsc(b.or_reference || '—') + '</b></td><td>' + mktEsc(b.soa_no) + '</td><td>' + (b.paid_at ? mktEsc(String(b.paid_at).slice(0, 10)) : '<span style="color:#d97706;font-weight:700;">Pending</span>') + '</td><td style="color:#15803d;font-weight:700;">' + fmtMoney(paid) + '</td><td style="color:' + (bal > 0 ? '#dc2626' : '#64748b') + ';font-weight:700;">' + fmtMoney(bal) + '</td></tr>';
              }).join('')
            : '<tr><td colspan="5" style="text-align:center;color:#64748b;padding:18px;">No collection records yet.</td></tr>';

          var opsRows = opsEngs.length
            ? opsEngs.map(function(e) {
                var stNo = Number(e.stage_no || 0);
                var stLbl = stageNames[stNo] || 'Active';
                var nextActMap = { 8: 'Proceed to Service Execution', 9: 'Submit for Quality Review', 10: 'Proceed to Client Delivery & Filing', 11: 'Move to Permanent Archive', 12: 'Completed & Archived' };
                var nextAct = stNo < 8 ? 'Awaiting Billing / Collection Clearance' : (nextActMap[stNo] || stLbl);
                var stepIdx = stNo >= 8 ? Math.min(5, stNo - 7) : 0;
                var pct = stepIdx > 0 ? Math.round((stepIdx / 5) * 100) : 0;
                var progSub = stepIdx > 0 ? '<div style="font-size:11px;color:' + (stepIdx === 5 ? '#16a34a' : '#64748b') + ';font-weight:' + (stepIdx === 5 ? '700' : '500') + ';margin-top:2px;">Stage ' + stepIdx + '/5 (' + pct + '%)</div>' : '';
                return '<tr><td><b>' + mktEsc(e.title) + '</b>' + (e.ops_ticket_no ? '<br><small style="color:#1d4ed8;font-weight:700;">🎫 ' + mktEsc(e.ops_ticket_no) + '</small>' : '') + '</td><td><b>' + mktEsc(e.service_line) + '</b><br><small style="color:#64748b;">' + mktEsc(e.assignee_name || 'Unassigned') + '</small></td><td>' + mktEsc(nextAct) + '</td><td><span class="st-pill st-sent">' + mktEsc(stLbl) + '</span>' + progSub + '</td></tr>';
              }).join('')
            : '<tr><td colspan="4" style="text-align:center;color:#64748b;padding:18px;">No active operations assigned yet.</td></tr>';

          var docsList = (opsData && Array.isArray(opsData.documents)) ? opsData.documents.slice() : [];
          if (c.cor_file && c.cor_file !== 'COR.pdf') {
            var hasCor = docsList.some(function(d) { return String(d.title || '').indexOf(c.cor_file) !== -1 || String(d.url || d.file_path || '').indexOf(c.cor_file) !== -1; });
            if (!hasCor) {
              docsList.unshift({ title: 'BIR COR (Form 2303) — ' + c.cor_file, category: 'BIR COR', service_line: 'Client Master', source: 'Marketing', created_at: c.created_at || 'Uploaded', uploaded_by: c.encoded_by || 'Marketing', url: 'download_doc.php?file=' + encodeURIComponent(c.cor_file) });
            }
          }
          if (c.other_docs && c.other_docs !== 'N/A') {
            var hasOth = docsList.some(function(d) { return String(d.title || '').indexOf(c.other_docs) !== -1 || String(d.url || d.file_path || '').indexOf(c.other_docs) !== -1; });
            if (!hasOth) {
              docsList.unshift({ title: 'SEC / Supporting Doc — ' + c.other_docs, category: 'Supporting Docs', service_line: 'Client Master', source: 'Marketing', created_at: c.created_at || 'Uploaded', uploaded_by: c.encoded_by || 'Marketing', url: 'download_doc.php?file=' + encodeURIComponent(c.other_docs) });
            }
          }
          var docRows = docsList.length
            ? docsList.map(function(doc) {
                var href = doc.url || doc.file_path || doc.external_url || '#';
                return '<tr><td><b>' + mktEsc(doc.title) + '</b><br><small style="color:#64748b;">' + mktEsc(doc.category || '') + '</small></td><td>' + mktEsc(doc.service_line || 'Client Master') + '<br><small style="color:#64748b;">' + mktEsc(doc.source || 'Vault') + '</small></td><td>' + mktEsc(String(doc.created_at || 'Uploaded').slice(0, 10)) + '<br><small style="color:#64748b;">By: ' + mktEsc(doc.uploaded_by || 'System') + '</small></td><td><a class="btn btn-sm" style="background:#0284c7;" href="' + mktEsc(href) + '" target="_blank">Open ↗</a></td></tr>';
              }).join('')
            : '<tr><td colspan="4" style="text-align:center;color:#64748b;padding:18px;">No archived documents found for this client yet.</td></tr>';

          var buildOpts = function(arr, cur) {
            return arr.map(function(v) {
              var sel = (String(v).toLowerCase() === String(cur || '').toLowerCase()) ? ' selected' : '';
              return '<option value="' + mktEsc(v) + '"' + sel + '>' + mktEsc(v) + '</option>';
            }).join('');
          };
          var srcOpts  = ['Walk-in (Office Visit)', 'Existing Client (Additional Service)', 'Client Referral', 'Facebook / Social Media', 'Website / Email Inquiry', 'Direct Referral'];
          var svcOpts  = ['Audit Contract', 'Monthly Retainers', 'Tax Department'];
          var clsOpts  = ['Individual/Professional', 'Sole Proprietorship', 'Domestic Corporation', 'One Person Corporation', 'Partnership', 'Representative Office', 'Branch Office of Foreign Corporation', 'Non Stock / Non Profit Corporation'];
          var vatOpts  = ['VAT', 'Non VAT', 'Not Yet Registered', 'To Be Verified'];
          var stfOpts  = Array.isArray(window.__MKT_STAFF_NAMES) && window.__MKT_STAFF_NAMES.length ? window.__MKT_STAFF_NAMES : [sp];
          var curBType = (oc && oc.business_type) ? oc.business_type : (c.business_type || 'Domestic Corporation');
          var curEmail = (oc && oc.contact_email) ? oc.contact_email : (c.email || '');
          var curPhone = (oc && oc.contact_phone) ? oc.contact_phone : (c.phone || '');
          var curTrade = (oc && oc.trade_name) ? oc.trade_name : (c.trade_name || '');

          var tabBtnStyle = 'padding:6px 11px;border-radius:7px;border:none;font-size:12px;font-weight:700;cursor:pointer;';
          body.innerHTML =
            '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:10px;background:#0f172a;color:#f8fafc;padding:14px 16px;border-radius:12px;margin-bottom:14px;">' +
              '<div><small style="color:#94a3b8;font-size:10px;font-weight:800;">CLIENT ID</small><div style="font-size:15px;font-weight:800;color:#60a5fa;margin-top:2px;">' + mktEsc(dispId) + '</div></div>' +
              '<div><small style="color:#94a3b8;font-size:10px;font-weight:800;">STATUS</small><div style="margin-top:3px;"><span class="st-pill st-approved">' + mktEsc(String(dispStatus).toUpperCase()) + '</span></div></div>' +
              '<div><small style="color:#94a3b8;font-size:10px;font-weight:800;">CLASSIFICATION</small><div style="font-size:12.5px;font-weight:700;margin-top:2px;">' + mktEsc(dispClass) + '</div></div>' +
              '<div><small style="color:#94a3b8;font-size:10px;font-weight:800;">ASSIGNED TEAM</small><div style="font-size:13px;font-weight:700;color:#6ee7b7;margin-top:2px;">' + mktEsc(dispTeam) + '</div></div>' +
            '</div>' +

            '<div style="display:flex;gap:6px;flex-wrap:wrap;border-bottom:1px solid #e2e8f0;padding-bottom:10px;margin-bottom:14px;">' +
              '<button type="button" class="mc360-tab" style="' + tabBtnStyle + 'background:#1d4ed8;color:#ffffff;" onclick="switchMktC360Tab(\'mc360Profile\',this)">Company Profile</button>' +
              '<button type="button" class="mc360-tab" style="' + tabBtnStyle + 'background:#f1f5f9;color:#334155;" onclick="switchMktC360Tab(\'mc360Eng\',this)">Engagements (' + (opsEngs.length || mktProps.length) + ')</button>' +
              (perms.can_view_billing ? '<button type="button" class="mc360-tab" style="' + tabBtnStyle + 'background:#f1f5f9;color:#334155;" onclick="switchMktC360Tab(\'mc360Bill\',this)">Billing History (' + billingList.length + ')</button>' : '') +
              (perms.can_view_billing ? '<button type="button" class="mc360-tab" style="' + tabBtnStyle + 'background:#f1f5f9;color:#334155;" onclick="switchMktC360Tab(\'mc360Col\',this)">Collection History</button>' : '') +
              '<button type="button" class="mc360-tab" style="' + tabBtnStyle + 'background:#f1f5f9;color:#334155;" onclick="switchMktC360Tab(\'mc360Ops\',this)">Operations &amp; Assignments</button>' +
              '<button type="button" class="mc360-tab" style="' + tabBtnStyle + 'background:#f1f5f9;color:#334155;" onclick="switchMktC360Tab(\'mc360Docs\',this)">Client Documents (' + docsList.length + ')</button>' +
            '</div>' +

            '<div id="mc360Profile" class="mc360-pane">' +
              '<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px;flex-wrap:wrap;gap:8px;">' +
                '<h4 style="margin:0;font-size:13.5px;font-weight:800;color:#0f172a;">Company Profile</h4>' +
                '<div style="display:flex;gap:6px;flex-wrap:wrap;">' +
                  '<button type="button" class="btn btn-outline btn-sm" id="mc360ToggleEditBtn" onclick="var f=document.getElementById(\'mc360EditFormWrap\');var t=document.getElementById(\'mc360ProfileTableWrap\');var show=(f.style.display===\'none\');f.style.display=show?\'block\':\'none\';t.style.display=show?\'none\':\'block\';this.textContent=show?\'← Back to Profile\':\'✏️ Edit Profile & Upload Docs\';">✏️ Edit Profile &amp; Upload Docs</button>' +
                  '<button type="button" class="btn btn-sm" onclick="closeMktClient360();launchProposalForClient(\'' + mktEsc(c.id) + '\',\'' + mktEsc(si.nature) + '\',\'' + mktEsc(si.disp) + '\',\'' + mktEsc(sp) + '\')">⚡ Generate New Proposal</button>' +
                '</div>' +
              '</div>' +
              '<div id="mc360EditFormWrap" style="display:none;background:#f8fafc;border:1.5px solid #bfdbfe;border-radius:10px;padding:14px 16px;margin-bottom:12px;">' +
                '<form method="post" enctype="multipart/form-data">' +
                  '<input type="hidden" name="mkt_action" value="update_client_profile">' +
                  '<input type="hidden" name="return_tab" value="view-inquiries">' +
                  '<input type="hidden" name="client_id" value="' + mktEsc(c.id) + '">' +
                  '<div class="form-grid" style="gap:10px;">' +
                    '<div class="f-group"><label>Inquiry Source *</label><select name="source">' + buildOpts(srcOpts, c.source || c.inquiry_source || 'Walk-in (Office Visit)') + '</select></div>' +
                    '<div class="f-group"><label>Service / Contract Type *</label><select name="contract_type">' + buildOpts(svcOpts, si.disp) + '</select></div>' +
                    '<div class="f-group"><label>Marketing Specialist Assigned *</label><select name="assigned_specialist">' + buildOpts(stfOpts, sp) + '</select></div>' +
                    '<div class="f-group"><label>Client / Company Name *</label><input type="text" name="company_name" required value="' + mktEsc(c.company_name || '') + '"></div>' +
                    '<div class="f-group"><label>Business Classification</label><select name="business_type">' + buildOpts(clsOpts, curBType) + '</select></div>' +
                    '<div class="f-group"><label>VAT Registered Status</label><select name="vat_status">' + buildOpts(vatOpts, dispVat) + '</select></div>' +
                    '<div class="f-group"><label>BIR TIN</label><input type="text" name="tin" value="' + mktEsc(dispTin === '—' ? '' : dispTin) + '" placeholder="000-000-000-000"></div>' +
                    '<div class="f-group"><label>BIR RDO Code</label><input type="text" name="rdo" value="' + mktEsc(dispRdo === '—' ? '' : dispRdo) + '"></div>' +
                    '<div class="f-group"><label>Contact Person</label><input type="text" name="contact_person" value="' + mktEsc(dispContact === '—' ? '' : dispContact) + '"></div>' +
                    '<div class="f-group"><label>Client Email *</label><input type="email" name="email" required value="' + mktEsc(curEmail) + '"></div>' +
                    '<div class="f-group"><label>Phone / Viber</label><input type="text" name="phone" value="' + mktEsc(curPhone) + '"></div>' +
                    '<div class="f-group"><label>Trade Name (Optional)</label><input type="text" name="trade_name" value="' + mktEsc(curTrade) + '" placeholder="DBA / Trade Name"></div>' +
                    '<div class="f-group" style="grid-column:span 2;"><label>Registered Business Address</label><input type="text" name="address" value="' + mktEsc(dispAddr === '—' ? '' : dispAddr) + '"></div>' +
                    '<div class="f-group"><label>Upload BIR COR (Form 2303)</label><input type="file" name="cor_file" accept=".pdf,.jpg,.jpeg,.png"></div>' +
                    '<div class="f-group"><label>Upload SEC / Supporting Docs</label><input type="file" name="other_docs" accept=".pdf,.jpg,.jpeg,.png"></div>' +
                  '</div>' +
                  '<div style="display:flex;justify-content:flex-end;gap:8px;margin-top:10px;">' +
                    '<button type="button" class="btn btn-outline btn-sm" onclick="document.getElementById(\'mc360ToggleEditBtn\').click()">Cancel</button>' +
                    '<button type="submit" class="btn btn-sm">💾 Save Profile &amp; Documents</button>' +
                  '</div>' +
                '</form>' +
              '</div>' +
              '<div id="mc360ProfileTableWrap">' +
              '<table class="mkt-table"><thead><tr><th style="width:34%;">Field</th><th>Details</th></tr></thead><tbody>' +
                '<tr><td style="font-weight:700;color:#475569;">Registered Business Name</td><td><b>' + mktEsc(c.company_name || '—') + '</b></td></tr>' +
                '<tr><td style="font-weight:700;color:#475569;">Trade Name</td><td>' + mktEsc(dispTrade) + '</td></tr>' +
                '<tr><td style="font-weight:700;color:#475569;">TIN / RDO</td><td><b>' + mktEsc(dispTin) + '</b> · ' + mktEsc(dispRdo) + '</td></tr>' +
                '<tr><td style="font-weight:700;color:#475569;">SEC / DTI Registration</td><td>' + mktEsc(dispSec) + '</td></tr>' +
                '<tr><td style="font-weight:700;color:#475569;">VAT Status</td><td>' + mktEsc(dispVat) + '</td></tr>' +
                '<tr><td style="font-weight:700;color:#475569;">Business Address</td><td>' + mktEsc(dispAddr) + '</td></tr>' +
                '<tr><td style="font-weight:700;color:#475569;">Primary Contact</td><td><b>' + mktEsc(dispContact) + '</b></td></tr>' +
                '<tr><td style="font-weight:700;color:#475569;">Contact Channels</td><td>' + mktEsc(dispChannels) + '</td></tr>' +
                '<tr><td style="font-weight:700;color:#475569;">Date Acquired</td><td>' + mktEsc(dispAcq) + '</td></tr>' +
                '<tr><td style="font-weight:700;color:#475569;">Account Manager / Specialist</td><td><b>' + mktEsc(dispTeam) + '</b></td></tr>' +
              '</tbody></table>' +
              '</div>' +
            '</div>' +

            '<div id="mc360Eng" class="mc360-pane" style="display:none;">' +
              '<h4 style="margin:0 0 8px;font-size:13.5px;font-weight:800;">Engagements</h4>' +
              '<table class="mkt-table"><thead><tr><th>Engagement ID</th><th>Service</th><th>Professional Fee</th><th>Status</th></tr></thead><tbody>' + engRows + '</tbody></table>' +
            '</div>' +

            '<div id="mc360Bill" class="mc360-pane" style="display:none;">' +
              '<h4 style="margin:0 0 8px;font-size:13.5px;font-weight:800;">Billing History</h4>' +
              '<table class="mkt-table"><thead><tr><th>Billing Ref.</th><th>Engagement</th><th>Date Billed</th><th>Amount</th><th>Status</th></tr></thead><tbody>' + billRows + '</tbody></table>' +
              '<div style="margin-top:10px;padding:10px 12px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;font-size:12px;"><b>Total Billed: ' + fmtMoney(totals.billed) + '</b> &bull; <span style="color:#64748b;">Live from Billing System.</span></div>' +
            '</div>' +

            '<div id="mc360Col" class="mc360-pane" style="display:none;">' +
              '<h4 style="margin:0 0 8px;font-size:13.5px;font-weight:800;">Collection History</h4>' +
              '<table class="mkt-table"><thead><tr><th>Receipt Ref.</th><th>Related Billing</th><th>Date Received</th><th>Payment</th><th>Balance</th></tr></thead><tbody>' + colRows + '</tbody></table>' +
              '<div style="margin-top:10px;padding:10px 12px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;font-size:12px;"><b style="color:#15803d;">Total Collected: ' + fmtMoney(totals.collected) + '</b> &bull; <b style="color:' + (totals.outstanding > 0 ? '#dc2626' : '#64748b') + ';">Outstanding: ' + fmtMoney(totals.outstanding) + '</b></div>' +
            '</div>' +

            '<div id="mc360Ops" class="mc360-pane" style="display:none;">' +
              '<h4 style="margin:0 0 8px;font-size:13.5px;font-weight:800;">Operations &amp; Assignments</h4>' +
              '<table class="mkt-table"><thead><tr><th>Engagement</th><th>Assigned Unit</th><th>Next Action</th><th>Progress</th></tr></thead><tbody>' + opsRows + '</tbody></table>' +
            '</div>' +

            '<div id="mc360Docs" class="mc360-pane" style="display:none;">' +
              '<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px;flex-wrap:wrap;gap:8px;">' +
                '<h4 style="margin:0;font-size:13.5px;font-weight:800;">Client Documents</h4>' +
                '<button type="button" class="btn btn-sm" style="background:#0284c7;" onclick="var d=document.getElementById(\'mc360DocUploadWrap\');d.style.display=(d.style.display===\'none\')?\'block\':\'none\';">+ Upload Document</button>' +
              '</div>' +
              '<div id="mc360DocUploadWrap" style="display:none;background:#f8fafc;border:1.5px solid #bfdbfe;border-radius:10px;padding:12px 14px;margin-bottom:12px;">' +
                '<form method="post" enctype="multipart/form-data">' +
                  '<input type="hidden" name="mkt_action" value="update_client_profile">' +
                  '<input type="hidden" name="return_tab" value="view-inquiries">' +
                  '<input type="hidden" name="only_docs" value="1">' +
                  '<input type="hidden" name="client_id" value="' + mktEsc(c.id) + '">' +
                  '<div class="form-grid" style="gap:10px;">' +
                    '<div class="f-group"><label>Upload BIR COR (Form 2303)</label><input type="file" name="cor_file" accept=".pdf,.jpg,.jpeg,.png"></div>' +
                    '<div class="f-group"><label>Upload SEC / Supporting Docs</label><input type="file" name="other_docs" accept=".pdf,.jpg,.jpeg,.png"></div>' +
                  '</div>' +
                  '<div style="display:flex;justify-content:flex-end;gap:8px;margin-top:8px;">' +
                    '<button type="button" class="btn btn-outline btn-sm" onclick="document.getElementById(\'mc360DocUploadWrap\').style.display=\'none\';">Cancel</button>' +
                    '<button type="submit" class="btn btn-sm">📤 Upload &amp; Save</button>' +
                  '</div>' +
                '</form>' +
              '</div>' +
              '<table class="mkt-table"><thead><tr><th>Document</th><th>Linked To</th><th>Status / Date</th><th>Action</th></tr></thead><tbody>' + docRows + '</tbody></table>' +
            '</div>';
        }
        function closeMktClient360() {
          var ov = document.getElementById('mktClient360Overlay');
          if (ov && ov.parentNode !== document.body) document.body.appendChild(ov);
          if (ov) ov.style.display = 'none';
        }
        function filterInquiriesTable() {
          var svc = (document.getElementById('inqFilterService')?.value || '').toLowerCase();
          var spc = (document.getElementById('inqFilterSpec')?.value || '').toLowerCase();
          document.querySelectorAll('#activeInquiriesTable tbody tr').forEach(function(tr) {
            var okSvc = !svc || (tr.getAttribute('data-svc') || '') === svc;
            var okSpc = !spc || (tr.getAttribute('data-spec') || '').indexOf(spc) !== -1;
            tr.style.display = (okSvc && okSpc) ? '' : 'none';
          });
        }
      </script>
    </section>

    <!-- =====================================================================
         TAB 3: AUTOMATED PROPOSAL GENERATOR (3 NATURES + AUTO PF + CONTRACT PDF)
         ===================================================================== -->
    <section class="mkt-view <?= $activeTab === 'view-create-proposal' ? 'active' : '' ?>" id="view-create-proposal">
      <div class="m-card">
        <div class="m-card-head" style="margin-bottom:14px;">
          <div>
            <h3 style="margin:0;font-size:16px;">Automated Proposal Generator</h3>
            <div style="font-size:12px;color:#64748b;margin-top:2px;">Select Client, Nature &amp; Scope of Work — Professional Fee computes automatically from Master Price List</div>
          </div>
          <span style="font-size:11.5px;color:#1d4ed8;background:#eff6ff;border:1px solid #bfdbfe;padding:4px 10px;border-radius:999px;font-weight:700;">Audit &bull; Tax Department &bull; Monthly Retainers</span>
        </div>

        <form method="post" id="proposalGenForm">
          <input type="hidden" name="mkt_action" value="create_proposal">
          <input type="hidden" name="return_tab" value="view-approval-center">

          <?php
            // Pre-index existing proposals per client for intelligent duplicate/context alerts
            $propsByClient = [];
            foreach (($store['proposals'] ?? []) as $prItem) {
                $kId = (string)($prItem['client_id'] ?? '');
                $kNm = strtolower(trim((string)($prItem['client_name'] ?? '')));
                $summaryItem = [
                    'ref'    => (string)($prItem['ref_no'] ?? ''),
                    'status' => (string)($prItem['status'] ?? ''),
                    'pf'     => (float)($prItem['final_pf'] ?? 0),
                    'scope'  => (string)($prItem['scope_summary'] ?? ''),
                ];
                if ($kId !== '') $propsByClient[$kId][] = $summaryItem;
                if ($kNm !== '') $propsByClient['name:' . $kNm][] = $summaryItem;
            }
            $smartClientsPayload = [];
            foreach ($store['clients'] as $c) {
                $cidStr = (string)($c['id'] ?? '');
                $cName  = (string)($c['company_name'] ?? '');
                $cCtLow = strtolower((string)($c['contract_type'] ?? ''));
                $cNatDef = (strpos($cCtLow, 'audit') !== false)
                    ? 'Audit'
                    : ((strpos($cCtLow, 'month') !== false) ? 'Monthly' : 'Tax Department (includes LOA and SEC)');
                $cProps = $propsByClient[$cidStr] ?? ($propsByClient['name:' . strtolower(trim($cName))] ?? []);
                $activeProps = array_values(array_filter($cProps, fn($x) => !in_array(strtolower($x['status']), ['declined', 'engaged'], true)));
                $smartClientsPayload[$cidStr] = [
                    'id'          => $cidStr,
                    'name'        => $cName,
                    'email'       => (string)($c['email'] ?? ''),
                    'tin'         => (string)($c['tin'] ?? ''),
                    'btype'       => (string)($c['business_type'] ?? 'Corporation'),
                    'vat'         => (string)($c['vat_status'] ?? 'VAT'),
                    'status'      => (string)($c['status'] ?? 'New Lead'),
                    'nature'      => $cNatDef,
                    'spec'        => (string)($c['assigned_specialist'] ?? $c['specialist_assigned'] ?? ''),
                    'prop_count'  => count($cProps),
                    'active_refs' => array_slice($activeProps, 0, 3),
                ];
            }
          ?>
          <div class="form-grid" style="margin-bottom:12px;">
            <div class="f-group" style="position:relative;">
              <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:4px;">
                <label style="margin:0;">Select Client *</label>
                <button type="button" onclick="openMktQuickClientModal()" style="background:#eff6ff;border:1px solid #93c5fd;color:#1d4ed8;font-size:11px;font-weight:800;padding:3px 9px;border-radius:6px;cursor:pointer;">+ Add New Client</button>
              </div>
              <div style="position:relative;">
                <span style="position:absolute;left:10px;top:50%;transform:translateY(-50%);font-size:12px;color:#64748b;pointer-events:none;">🔍</span>
                <input type="text" id="genClientSearch" autocomplete="off" placeholder="Search client name, ID, TIN, or email..."
                  onfocus="openSmartClientList()" oninput="renderSmartClientList(this.value)"
                  style="width:100%;padding:8px 30px 8px 30px;border:1.5px solid #93c5fd;border-radius:8px;font-size:13px;font-weight:600;background:#fff;box-sizing:border-box;">
                <button type="button" onclick="clearSmartClientSearch()" title="Clear search"
                  style="position:absolute;right:8px;top:50%;transform:translateY(-50%);border:none;background:none;color:#94a3b8;cursor:pointer;font-size:14px;padding:0 4px;">&times;</button>
                <div id="genClientDropdown" style="display:none;position:absolute;left:0;right:0;top:calc(100% + 4px);max-height:260px;overflow-y:auto;background:#fff;border:1.5px solid #93c5fd;border-radius:10px;box-shadow:0 12px 30px rgba(15,23,42,0.16);z-index:250;"></div>
              </div>
              <select name="client_id" id="genClientId" required onchange="onGenClientChange(this);updateSmartClientBar();" style="display:none;">
                <option value="" selected>-- Select a Client --</option>
                <?php foreach ($store['clients'] as $c):
                  $cCtLow = strtolower((string)($c['contract_type'] ?? ''));
                  $cNatDef = (strpos($cCtLow, 'audit') !== false)
                    ? 'Audit'
                    : ((strpos($cCtLow, 'month') !== false) ? 'Monthly' : 'Tax Department (includes LOA and SEC)');
                  $cSpDef = (string)($c['assigned_specialist'] ?? $c['specialist_assigned'] ?? '');
                ?>
                  <option value="<?= htmlspecialchars($c['id'] ?? '') ?>" data-nature="<?= htmlspecialchars($cNatDef) ?>" data-spec="<?= htmlspecialchars($cSpDef) ?>"><?= htmlspecialchars($c['company_name'] ?? '') ?></option>
                <?php endforeach; ?>
              </select>
            </div>

            <div class="f-group">
              <label>Nature of Proposal *</label>
              <select name="nature" id="genNature" required onchange="onNatureChange(this.value)">
                <option value="Audit">Audit</option>
                <option value="Tax Department (includes LOA and SEC)" selected>Tax Department</option>
                <option value="Monthly">Monthly Retainers</option>
              </select>
            </div>

            <div class="f-group">
              <label>Marketing Specialist Assigned</label>
              <select name="prepared_by" id="genPreparedBy">
                <?php foreach ($mktAccessStaff as $hs):
                  $sel = (strtolower($hs['full_name']) === strtolower($hrisUserName)) ? 'selected' : '';
                ?>
                  <option value="<?= htmlspecialchars($hs['full_name']) ?>" <?= $sel ?>><?= htmlspecialchars($hs['full_name']) ?></option>
                <?php endforeach; ?>
              </select>
            </div>

            <!-- Intelligent Client Context & Duplicate Proposal Guard -->
            <div id="smartClientContextBar" style="grid-column:1 / -1;display:none;background:#f8fafc;border:1px solid #cbd5e1;border-left:4px solid #1d4ed8;border-radius:10px;padding:10px 14px;font-size:12px;">
              <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;">
                <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
                  <b id="scCtxName" style="color:#0f172a;font-size:13px;"></b>
                  <span id="scCtxId" style="font-size:11px;font-weight:700;color:#1d4ed8;background:#eff6ff;padding:2px 8px;border-radius:999px;"></span>
                  <span id="scCtxStatus" style="font-size:11px;font-weight:700;padding:2px 8px;border-radius:999px;"></span>
                  <span id="scCtxMeta" style="color:#475569;"></span>
                </div>
                <div id="scCtxEmailWrap" style="font-size:11.5px;color:#334155;"></div>
              </div>
              <div id="scCtxDupWarn" style="display:none;margin-top:8px;padding:7px 10px;background:#fffbeb;border:1px solid #fcd34d;border-radius:7px;color:#92400e;font-size:11.5px;font-weight:600;"></div>
            </div>

            <div class="f-group" style="grid-column: 1 / -1;">
              <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:6px;">
                <label style="margin:0;">Specific Contract / Proposal Type * <span style="font-weight:500;color:#64748b;text-transform:none;">(Select one or multiple — updates automatically with Nature of Proposal)</span></label>
                <span id="genContractTypeCount" style="font-size:11px;font-weight:700;color:#1d4ed8;background:#eff6ff;border:1px solid #bfdbfe;padding:2px 9px;border-radius:999px;">1 selected</span>
              </div>
              <input type="hidden" name="contract_type" id="genContractType" value="BIR Services">
              <div id="genContractTypesBox" style="display:flex;flex-wrap:wrap;gap:8px;padding:10px 12px;background:#f8fafc;border:1.5px solid #cbd5e1;border-radius:10px;"></div>
            </div>
          </div>

          <script>
            window.__SMART_CLIENTS = <?= json_encode($smartClientsPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;

            function openSmartClientList() {
              const inp = document.getElementById('genClientSearch');
              renderSmartClientList(inp ? inp.value : '');
              const dd = document.getElementById('genClientDropdown');
              if (dd) dd.style.display = 'block';
            }

            function clearSmartClientSearch() {
              const inp = document.getElementById('genClientSearch');
              const sel = document.getElementById('genClientId');
              const bar = document.getElementById('smartClientContextBar');
              if (sel) sel.value = '';
              if (bar) bar.style.display = 'none';
              if (inp) { inp.value = ''; inp.focus(); }
              renderSmartClientList('');
              const dd = document.getElementById('genClientDropdown');
              if (dd) dd.style.display = 'block';
            }

            function renderSmartClientList(query) {
              const dd = document.getElementById('genClientDropdown');
              if (!dd) return;
              const q = String(query || '').toLowerCase().trim();
              const all = Object.values(window.__SMART_CLIENTS || {});
              const matches = all.filter(c => {
                if (!q) return true;
                const hay = (c.name + ' ' + c.id + ' ' + c.tin + ' ' + c.email).toLowerCase();
                return hay.includes(q);
              }).slice(0, 40);

              if (!matches.length) {
                dd.innerHTML = '<div style="padding:12px 14px;font-size:12px;color:#64748b;text-align:center;">No matching client found. Click <b>+ New Client</b> above to add one.</div>';
                return;
              }
              const curId = (document.getElementById('genClientId') || {}).value || '';
              dd.innerHTML = matches.map(c => {
                const isSel = c.id === curId;
                const stClr = (c.status || '').toLowerCase() === 'qualified' ? '#166534;background:#dcfce7' : '#92400e;background:#fef3c7';
                const esc = s => String(s || '').replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m]));
                return '<div onclick="pickSmartClient(\'' + esc(c.id) + '\')" style="padding:9px 12px;cursor:pointer;border-bottom:1px solid #f1f5f9;background:' + (isSel ? '#eff6ff' : '#fff') + ';display:flex;justify-content:space-between;align-items:center;gap:8px;" onmouseover="this.style.background=\'#f8fafc\'" onmouseout="this.style.background=\'' + (isSel ? '#eff6ff' : '#fff') + '\'">' +
                  '<div style="min-width:0;">' +
                    '<div style="font-size:12.5px;font-weight:700;color:#0f172a;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">' + esc(c.name) + '</div>' +
                    '<div style="font-size:11px;color:#64748b;">' + esc(c.id) + (c.email ? ' &bull; ' + esc(c.email) : '') + (c.prop_count > 0 ? ' &bull; ' + c.prop_count + ' proposal(s)' : '') + '</div>' +
                  '</div>' +
                  '<span style="font-size:10px;font-weight:700;padding:2px 7px;border-radius:999px;flex-shrink:0;color:' + stClr + ';">' + esc(c.status || 'Lead') + '</span>' +
                '</div>';
              }).join('');
            }

            function pickSmartClient(cid) {
              const sel = document.getElementById('genClientId');
              const dd  = document.getElementById('genClientDropdown');
              if (sel) {
                sel.value = cid;
                if (typeof onGenClientChange === 'function') onGenClientChange(sel);
              }
              if (dd) dd.style.display = 'none';
              updateSmartClientBar();
            }

            function updateSmartClientBar() {
              const sel = document.getElementById('genClientId');
              const inp = document.getElementById('genClientSearch');
              const bar = document.getElementById('smartClientContextBar');
              if (!sel || !bar) return;
              const c = (window.__SMART_CLIENTS || {})[sel.value];
              if (!c) { bar.style.display = 'none'; return; }
              if (inp && document.activeElement !== inp) inp.value = c.name;
              bar.style.display = 'block';
              document.getElementById('scCtxName').textContent = c.name;
              document.getElementById('scCtxId').textContent = c.id;
              const stEl = document.getElementById('scCtxStatus');
              stEl.textContent = c.status || 'New Lead';
              const isQual = (c.status || '').toLowerCase() === 'qualified';
              stEl.style.background = isQual ? '#dcfce7' : '#fef3c7';
              stEl.style.color = isQual ? '#166534' : '#92400e';
              document.getElementById('scCtxMeta').textContent = (c.btype || 'Corporation') + ' • ' + (c.vat || 'VAT') + (c.prop_count > 0 ? ' • ' + c.prop_count + ' existing proposal(s)' : ' • First proposal');
              const emWrap = document.getElementById('scCtxEmailWrap');
              emWrap.innerHTML = c.email
                ? '✉️ <b>' + c.email.replace(/</g,'&lt;') + '</b>'
                : '<span style="color:#dc2626;font-weight:700;">⚠️ No email on file (can add when sending)</span>';
              const dup = document.getElementById('scCtxDupWarn');
              if (c.active_refs && c.active_refs.length > 0) {
                dup.style.display = 'block';
                dup.innerHTML = '💡 Active proposal(s) already exist for this client: ' + c.active_refs.map(r => '<b>' + r.ref + '</b> (' + r.status + ')').join(', ') + ' — confirm before creating a duplicate.';
              } else {
                dup.style.display = 'none';
              }
            }

            document.addEventListener('click', function(e) {
              const dd = document.getElementById('genClientDropdown');
              const inp = document.getElementById('genClientSearch');
              if (dd && inp && !dd.contains(e.target) && e.target !== inp) {
                dd.style.display = 'none';
              }
            });

            document.addEventListener('DOMContentLoaded', function() {
              updateSmartClientBar();
              const propForm = document.getElementById('proposalGenForm');
              if (propForm) {
                propForm.addEventListener('submit', function(e) {
                  const sel = document.getElementById('genClientId');
                  if (!sel || !sel.value) {
                    e.preventDefault();
                    alert('Please search and select a Client first.');
                    openSmartClientList();
                    const inp = document.getElementById('genClientSearch');
                    if (inp) inp.focus();
                  }
                });
              }
              const origLaunch = window.launchProposalForClient;
              if (typeof origLaunch === 'function') {
                window.launchProposalForClient = function() {
                  origLaunch.apply(this, arguments);
                  setTimeout(updateSmartClientBar, 30);
                };
              }
            });
          </script>

          <div style="padding:12px 14px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;margin-bottom:10px;">
            <?php
              $activePfList   = array_filter($store['master_pf'], fn($m) => empty($m['is_disabled']));
              $disabledPfList = array_filter($store['master_pf'], fn($m) => !empty($m['is_disabled']));
              $cntActiveAll   = count($activePfList);
              $cntDisabled    = count($disabledPfList);
              $cntAudit       = count(array_filter($activePfList, fn($m) => $m['category'] === 'Audit'));
              $cntTax         = count(array_filter($activePfList, fn($m) => $m['category'] === 'Tax Department (includes LOA and SEC)'));
              $cntMon         = count(array_filter($activePfList, fn($m) => $m['category'] === 'Monthly'));
            ?>
            <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:10px;">
              <div>
                <div style="font-size:12.5px;font-weight:800;color:#0f172a;text-transform:uppercase;letter-spacing:0.3px;">
                  Scope of Work (Auto Professional Fee from Master Price List)
                </div>
                <div style="font-size:11.5px;color:#64748b;margin-top:2px;">
                  Showing <b id="scopeVisibleCount"><?= $cntActiveAll ?></b> of <?= $cntActiveAll ?> active services &bull; Selected: <b id="scopeSelectedCount" style="color:#1d4ed8;">0</b> service(s)
                </div>
              </div>
              <button type="button" class="btn btn-sm" onclick="openAddScopeModal()" style="background:#16a34a;padding:7px 13px;font-size:12px;">+ Add Scope Service</button>
            </div>
            <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
              <div style="position:relative;flex:1;min-width:220px;">
                <span style="position:absolute;left:11px;top:50%;transform:translateY(-50%);font-size:13px;color:#64748b;pointer-events:none;">🔍</span>
                <input type="text" id="scopeCardSearch" placeholder="Search service code, title, description, or price..." oninput="filterScopeCardsSearch(this.value)" style="width:100%;padding:8px 12px 8px 32px;font-size:12.5px;border:1.5px solid #cbd5e1;border-radius:8px;background:#fff;box-sizing:border-box;">
              </div>
              <button type="button" class="nature-pill-btn" id="btnFilterAll" onclick="filterScopeCards('ALL')">All (<?= $cntActiveAll ?>)</button>
              <button type="button" class="nature-pill-btn" id="btnFilterAudit" onclick="filterScopeCards('Audit')">Audit (<?= $cntAudit ?>)</button>
              <button type="button" class="nature-pill-btn active" id="btnFilterTax" onclick="filterScopeCards('Tax Department (includes LOA and SEC)')">Tax Department (<?= $cntTax ?>)</button>
              <button type="button" class="nature-pill-btn" id="btnFilterMonthly" onclick="filterScopeCards('Monthly')">Monthly Retainers (<?= $cntMon ?>)</button>
              <?php if ($cntDisabled > 0): ?>
                <button type="button" class="nature-pill-btn" id="btnFilterDisabled" onclick="filterScopeCards('DISABLED')" style="border-color:#f59e0b;color:#b45309;">Disabled (<?= $cntDisabled ?>)</button>
              <?php endif; ?>
            </div>
          </div>

          <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-bottom:16px;max-height:540px;overflow-y:auto;padding:8px;background:#f8fafc;border:1.5px solid #e2e8f0;border-radius:10px;" id="scopeCardsContainer">
            <?php foreach ($store['master_pf'] as $idx => $pf):
              $isDis = !empty($pf['is_disabled']);
            ?>
              <label class="service-chk-card"
                data-code="<?= htmlspecialchars($pf['code'] ?? '') ?>"
                data-category="<?= htmlspecialchars($pf['category']) ?>"
                data-subtype="<?= htmlspecialchars($pf['sub_type'] ?? '') ?>"
                data-disabled="<?= $isDis ? '1' : '0' ?>"
                style="<?= $isDis ? 'display:none;opacity:0.75;background:#f1f5f9;border-style:dashed;border-color:#94a3b8;' : '' ?>">
                <input type="checkbox" name="service_codes[]" value="<?= htmlspecialchars($pf['code']) ?>" data-rate="<?= (float)$pf['standard_pf'] ?>" class="pf-service-chk" onchange="recalcProposalPF()" <?= $isDis ? 'disabled' : '' ?> style="width:18px;height:18px;margin-top:2px;">
                <div style="flex:1;min-width:0;">
                  <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;">
                    <b style="font-size:13px;color:#0f172a;">
                      <code style="background:#e2e8f0;color:#1e293b;font-size:10.5px;font-weight:800;padding:1px 6px;border-radius:4px;margin-right:5px;"><?= htmlspecialchars($pf['code'] ?? '') ?></code>
                      <?= htmlspecialchars($pf['service_name']) ?>
                      <?php if ($isDis): ?>
                        <span style="background:#fee2e2;color:#b91c1c;font-size:10px;font-weight:800;padding:2px 6px;border-radius:999px;margin-left:4px;">DISABLED</span>
                      <?php endif; ?>
                    </b>
                    <span style="font-weight:900;color:#1e3a8a;font-size:13.5px;white-space:nowrap;">&#8369;<?= number_format((float)$pf['standard_pf'], 2) ?></span>
                  </div>
                  <div style="font-size:11.5px;color:#475569;margin-top:3px;"><?= htmlspecialchars($pf['scope_of_work']) ?></div>
                  <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;margin-top:6px;flex-wrap:wrap;">
                    <div style="font-size:10.5px;color:#2563eb;font-weight:700;">
                      <?php
                        $catClean = ($pf['category'] === 'Audit') ? 'Audit' : (($pf['category'] === 'Monthly') ? 'Monthly Retainers' : 'Tax Department');
                        $pfFreqDisp = (string)($pf['billing_frequency'] ?? 'One-Time');
                        $pfBillDay  = (int)($pf['billing_day_of_month'] ?? 20);
                        $pfDueDay   = (int)($pf['due_day_of_month'] ?? 5);
                        $isRecCard  = (stripos($pfFreqDisp, 'one') === false && $pfFreqDisp !== '');
                      ?>
                      Nature: <?= htmlspecialchars($catClean) ?> &bull; <?= htmlspecialchars($pfFreqDisp) ?><?= $isRecCard ? " (Day {$pfBillDay} / Due {$pfDueDay}th)" : '' ?>
                    </div>
                    <div style="display:flex;gap:5px;flex-shrink:0;">
                      <button type="button"
                        onclick="event.preventDefault();event.stopPropagation();openEditScopeModal(this);"
                        data-code="<?= htmlspecialchars($pf['code'] ?? '') ?>"
                        data-category="<?= htmlspecialchars($pf['category'] ?? '') ?>"
                        data-subtype="<?= htmlspecialchars($pf['sub_type'] ?? '') ?>"
                        data-specialist="<?= htmlspecialchars($pf['default_specialist'] ?? '') ?>"
                        data-name="<?= htmlspecialchars($pf['service_name'] ?? '') ?>"
                        data-scope="<?= htmlspecialchars($pf['scope_of_work'] ?? '') ?>"
                        data-rate="<?= (float)($pf['standard_pf'] ?? 0) ?>"
                        data-freq="<?= htmlspecialchars($pf['billing_frequency'] ?? '') ?>"
                        data-bill-day="<?= $pfBillDay ?>"
                        data-due-day="<?= $pfDueDay ?>"
                        style="padding:3px 9px;font-size:11px;font-weight:700;border-radius:5px;border:1px solid #93c5fd;background:#eff6ff;color:#1d4ed8;cursor:pointer;">
                        Edit
                      </button>
                      <?php if (!$isDis): ?>
                        <button type="button"
                          onclick="event.preventDefault();event.stopPropagation();openDisableScopeModal(this);"
                          data-code="<?= htmlspecialchars($pf['code'] ?? '') ?>"
                          data-name="<?= htmlspecialchars($pf['service_name'] ?? '') ?>"
                          data-mode="disable"
                          style="padding:3px 9px;font-size:11px;font-weight:700;border-radius:5px;border:1px solid #fca5a5;background:#fef2f2;color:#b91c1c;cursor:pointer;">
                          Disable
                        </button>
                      <?php else: ?>
                        <button type="button"
                          onclick="event.preventDefault();event.stopPropagation();openDisableScopeModal(this);"
                          data-code="<?= htmlspecialchars($pf['code'] ?? '') ?>"
                          data-name="<?= htmlspecialchars($pf['service_name'] ?? '') ?>"
                          data-mode="enable"
                          style="padding:3px 9px;font-size:11px;font-weight:700;border-radius:5px;border:1px solid #86efac;background:#f0fdf4;color:#15803d;cursor:pointer;">
                          Enable
                        </button>
                      <?php endif; ?>
                    </div>
                  </div>
                </div>
              </label>
            <?php endforeach; ?>
          </div>

          <input type="hidden" name="proposal_advances_json" id="proposalAdvancesJson" value="[]">

          <?php
            $advCats = !empty($store['advance_categories']) && is_array($store['advance_categories'])
              ? $store['advance_categories']
              : ['SEC Filing Fee', 'BIR Tax / Documentary Stamp Tax', "LGU / Mayor's Permit Fee", 'Notarial / Legal Fee', 'SSS / PhilHealth / Pag-IBIG Contribution', 'Transportation / Messenger', 'Courier / Printing'];
          ?>
          <!-- MULTIPLE CLIENT ADVANCES (ALWAYS 100% FULL PAYMENT — SEPARATE ITEM) -->
          <div style="margin-top:14px;margin-bottom:14px;padding:14px 16px;background:#f0fdfa;border:1.5px solid #99f6e4;border-radius:10px;">
            <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:8px;">
              <div>
                <div style="font-size:13px;font-weight:800;color:#0f766e;">💳 Client Advances / Out-of-Pocket Reimbursements (Optional — Always 100% Full Payment)</div>
                <div style="font-size:11.5px;color:#475569;">Listed as a separate item on the Proposal PDF &amp; synced to Billing, Collection &amp; Client Portfolio.</div>
              </div>
              <button type="button" class="btn btn-sm" onclick="addProposalAdvanceRow()" style="background:#0d9488;padding:6px 12px;">+ Add Advance</button>
            </div>
            <div id="propAdvancesList" style="display:flex;flex-direction:column;gap:8px;"></div>
            <div id="propAdvancesSummary" style="display:none;margin-top:8px;padding:7px 11px;background:#0f766e;color:#fff;border-radius:7px;font-size:12px;font-weight:700;justify-content:space-between;align-items:center;">
              <span id="propAdvCountTxt">0 Advances</span>
              <span id="propAdvTotalTxt">Total Client Advances (100% Full Payment): ₱0.00</span>
            </div>
          </div>

          <div class="form-grid" style="background:#eff6ff;border:1.5px solid #93c5fd;border-radius:10px;padding:14px 16px;">
            <div class="f-group">
              <label>Automatic Standard PF (From Master Price List)</label>
              <input type="text" id="stdPfDisplay" value="₱0.00" readonly style="background:#fff;font-weight:900;font-size:16px;color:#1e3a8a;border-color:#2563eb;">
            </div>
            <div class="f-group">
              <label>Agreed Standard PF (Editable — Reflected Directly on Proposal PDF)</label>
              <input type="number" step="0.01" name="negotiated_pf" id="genNegotiatedPf" placeholder="Leave blank to use Automatic Master PF">
            </div>
            <div class="f-group">
              <label>Optional: Edit Existing Proposal (Auto-Pre-fills &amp; Triggers Reapproval)</label>
              <select name="edit_ref_no" id="genEditRefNo" onchange="prefillProposalForEdit(this.value)">
                <option value="">— Create New Proposal —</option>
                <?php foreach ($store['proposals'] as $p): ?>
                  <option value="<?= htmlspecialchars($p['ref_no']) ?>"><?= htmlspecialchars($p['ref_no']) ?> — <?= htmlspecialchars($p['client_name']) ?> (<?= htmlspecialchars($p['status']) ?>)</option>
                <?php endforeach; ?>
              </select>
            </div>
          </div>

          <div style="margin-top:16px;display:flex;gap:12px;align-items:center;">
            <button type="submit" class="btn">&#9889; Generate Official Automated Proposal &amp; Submit to <?= htmlspecialchars($branding['approver_name']) ?> for Approval</button>
          </div>
        </form>
      </div>

      <!-- INLINE ADD NEW CLIENT MODAL (WITH BIR RDO DROPDOWN & MULTI-CONTRACT TYPE) -->
      <div id="mktQuickClientModal" style="display:none;position:fixed;inset:0;background:rgba(15,23,42,.55);z-index:1200;align-items:center;justify-content:center;padding:16px;">
        <div style="background:#fff;border-radius:14px;width:100%;max-width:700px;max-height:92vh;overflow-y:auto;box-shadow:0 24px 60px rgba(15,23,42,.25);">
          <div style="padding:15px 20px;border-bottom:1px solid #e2e8f0;display:flex;justify-content:space-between;align-items:center;">
            <h3 style="margin:0;font-size:16px;color:#0f172a;">➕ Add New Client (Direct to Create Proposal)</h3>
            <button type="button" onclick="closeMktQuickClientModal()" style="border:0;background:#f1f5f9;padding:5px 10px;border-radius:7px;cursor:pointer;font-weight:800;">✕</button>
          </div>
          <form method="post" enctype="multipart/form-data" style="padding:18px 20px;">
            <input type="hidden" name="mkt_action" value="add_client_inquiry">
            <input type="hidden" name="return_tab" value="view-create-proposal">
            <div class="form-grid" style="margin-bottom:10px;">
              <div class="f-group"><label>Registered Business / Client Name *</label><input type="text" name="company_name" required placeholder="e.g. ABC Trading Corp."></div>
              <div class="f-group"><label>TIN</label><input type="text" name="tin" placeholder="000-000-000-000"></div>
              <div class="f-group">
                <label>BIR RDO Code (Optional)</label>
                <select name="rdo">
                  <option value="">-- Select BIR RDO (Optional) --</option>
                  <option value="RDO 024 - Valenzuela City">RDO 024 - Valenzuela City</option>
                  <option value="RDO 025A - Plaridel, Bulacan">RDO 025A - Plaridel, Bulacan</option>
                  <option value="RDO 025B - Sta. Maria, Bulacan">RDO 025B - Sta. Maria, Bulacan</option>
                  <option value="RDO 026 - Malabon / Navotas">RDO 026 - Malabon / Navotas</option>
                  <option value="RDO 027 - Caloocan City">RDO 027 - Caloocan City</option>
                  <option value="RDO 028 - Novaliches">RDO 028 - Novaliches</option>
                  <option value="RDO 029 - Tondo / San Nicolas">RDO 029 - Tondo / San Nicolas</option>
                  <option value="RDO 030 - Binondo">RDO 030 - Binondo</option>
                  <option value="RDO 031 - Sta. Cruz">RDO 031 - Sta. Cruz</option>
                  <option value="RDO 032 - Quiapo / Sampaloc / San Miguel">RDO 032 - Quiapo / Sampaloc / San Miguel</option>
                  <option value="RDO 033 - Intramuros / Ermita / Malate">RDO 033 - Intramuros / Ermita / Malate</option>
                  <option value="RDO 034 - Paco / Pandacan / Sta. Ana">RDO 034 - Paco / Pandacan / Sta. Ana</option>
                  <option value="RDO 038 - North Quezon City">RDO 038 - North Quezon City</option>
                  <option value="RDO 039 - South Quezon City">RDO 039 - South Quezon City</option>
                  <option value="RDO 040 - Cubao">RDO 040 - Cubao</option>
                  <option value="RDO 041 - Mandaluyong City">RDO 041 - Mandaluyong City</option>
                  <option value="RDO 042 - San Juan City">RDO 042 - San Juan City</option>
                  <option value="RDO 043 - Pasig City">RDO 043 - Pasig City</option>
                  <option value="RDO 044 - Taguig / Pateros">RDO 044 - Taguig / Pateros</option>
                  <option value="RDO 045 - Marikina City">RDO 045 - Marikina City</option>
                  <option value="RDO 046 - Cainta / Taytay">RDO 046 - Cainta / Taytay</option>
                  <option value="RDO 047 - East Makati">RDO 047 - East Makati</option>
                  <option value="RDO 048 - West Makati">RDO 048 - West Makati</option>
                  <option value="RDO 049 - North Makati">RDO 049 - North Makati</option>
                  <option value="RDO 050 - South Makati">RDO 050 - South Makati</option>
                  <option value="RDO 051 - Pasay City">RDO 051 - Pasay City</option>
                  <option value="RDO 052 - Parañaque City">RDO 052 - Parañaque City</option>
                  <option value="RDO 053A - Las Piñas City">RDO 053A - Las Piñas City</option>
                  <option value="RDO 053B - Muntinlupa City">RDO 053B - Muntinlupa City</option>
                  <option value="RDO 054A - Trece Martires, Cavite">RDO 054A - Trece Martires, Cavite</option>
                  <option value="RDO 054B - Bacoor, Cavite">RDO 054B - Bacoor, Cavite</option>
                  <option value="RDO 057 - Biñan, Laguna">RDO 057 - Biñan, Laguna</option>
                  <option value="RDO 116 / 121 / 125 / 127 - Large Taxpayers Service">RDO 116 / 121 / 125 / 127 - Large Taxpayers Service</option>
                  <option value="Other Provincial RDO">Other Provincial RDO</option>
                </select>
              </div>
              <div class="f-group">
                <label>Business Type</label>
                <select name="business_type">
                  <option value="Domestic Corporation">Domestic Corporation</option>
                  <option value="One Person Corporation">One Person Corporation</option>
                  <option value="Sole Proprietorship">Sole Proprietorship</option>
                  <option value="Partnership">Partnership</option>
                  <option value="Individual/Professional">Individual/Professional</option>
                </select>
              </div>
              <div class="f-group">
                <label>VAT Status</label>
                <select name="vat_status">
                  <option value="VAT">VAT</option>
                  <option value="Non VAT">Non VAT</option>
                  <option value="Not Yet Registered">Not Yet Registered</option>
                </select>
              </div>
              <div class="f-group"><label>Contact Person *</label><input type="text" name="contact_person" required></div>
              <div class="f-group"><label>Email *</label><input type="email" name="email" required></div>
              <div class="f-group"><label>Phone / Viber</label><input type="text" name="phone"></div>
            </div>
            <div class="f-group" style="margin-bottom:10px;"><label>Business Address</label><input type="text" name="address" placeholder="Complete office address"></div>
            <div class="f-group" style="margin-bottom:14px;">
              <label>Service / Contract Type * (Select One or Multiple)</label>
              <div style="display:flex;flex-wrap:wrap;gap:10px;padding:8px 10px;background:#f8fafc;border:1px solid #cbd5e1;border-radius:8px;font-size:12.5px;">
                <label style="display:flex;align-items:center;gap:5px;margin:0;cursor:pointer;"><input type="checkbox" name="contract_types[]" value="Monthly Retainers Contract" checked style="width:auto;"> Monthly Retainers</label>
                <label style="display:flex;align-items:center;gap:5px;margin:0;cursor:pointer;"><input type="checkbox" name="contract_types[]" value="Audit Contract" style="width:auto;"> Audit Contract</label>
                <label style="display:flex;align-items:center;gap:5px;margin:0;cursor:pointer;"><input type="checkbox" name="contract_types[]" value="Tax Department Proposal" style="width:auto;"> Tax Department / BIR LOA</label>
                <label style="display:flex;align-items:center;gap:5px;margin:0;cursor:pointer;"><input type="checkbox" name="contract_types[]" value="SEC Proposal" style="width:auto;"> SEC Services</label>
              </div>
            </div>
            <div style="display:flex;justify-content:flex-end;gap:8px;border-top:1px solid #e2e8f0;padding-top:12px;">
              <button type="button" class="btn btn-outline" onclick="closeMktQuickClientModal()">Cancel</button>
              <button type="submit" class="btn">💾 Save Client &amp; Return to Proposal</button>
            </div>
          </form>
        </div>
      </div>

      <script>
      const MKT_ADV_CATS = <?= json_encode(array_values($advCats), JSON_UNESCAPED_UNICODE) ?>;
      function openMktQuickClientModal(){ const m=document.getElementById('mktQuickClientModal'); if(m) m.style.display='flex'; }
      function closeMktQuickClientModal(){ const m=document.getElementById('mktQuickClientModal'); if(m) m.style.display='none'; }

      function onPropAdvCatChange(sel){
        const row = sel.closest('.prop-adv-row');
        const cust = row?.querySelector('.prop-adv-custom-cat');
        if (sel.value === '__ADD_NEW__') {
          if (cust) { cust.style.display = 'block'; cust.focus(); }
        } else {
          if (cust) { cust.style.display = 'none'; cust.value = ''; }
        }
        syncPropAdvancesJson();
      }
      function addProposalAdvanceRow(){
        const list = document.getElementById('propAdvancesList');
        if (!list) return;
        const div = document.createElement('div');
        div.className = 'prop-adv-row';
        div.style.cssText = 'display:grid;grid-template-columns:1.3fr 1.6fr 0.9fr auto;gap:8px;align-items:start;background:#fff;border:1px solid #99f6e4;border-radius:8px;padding:8px 10px;';
        const opts = MKT_ADV_CATS.map(c => `<option value="${c.replace(/"/g,'&quot;')}">${c}</option>`).join('');
        div.innerHTML = `
          <div>
            <select class="prop-adv-cat" onchange="onPropAdvCatChange(this)" style="width:100%;padding:7px 8px;border:1px solid #cbd5e1;border-radius:7px;font-size:12px;">
              ${opts}
              <option value="__ADD_NEW__">+ Add New Category...</option>
            </select>
            <input type="text" class="prop-adv-custom-cat" placeholder="Type new category name..." oninput="syncPropAdvancesJson()" style="display:none;width:100%;margin-top:5px;padding:6px 8px;border:1px solid #0d9488;border-radius:7px;font-size:12px;">
          </div>
          <div>
            <input type="text" class="prop-adv-desc" placeholder="Particulars (e.g. SEC Amendment Fee, BIR DST)" oninput="syncPropAdvancesJson()" style="width:100%;padding:7px 8px;border:1px solid #cbd5e1;border-radius:7px;font-size:12px;">
          </div>
          <div>
            <input type="number" step="0.01" min="0" class="prop-adv-amt" placeholder="0.00" oninput="syncPropAdvancesJson()" style="width:100%;padding:7px 8px;border:1px solid #cbd5e1;border-radius:7px;font-size:12px;font-weight:700;text-align:right;">
            <div style="font-size:10px;color:#0f766e;font-weight:700;text-align:right;margin-top:2px;">100% Full Payment</div>
          </div>
          <div>
            <button type="button" onclick="this.closest('.prop-adv-row').remove();syncPropAdvancesJson();" style="padding:7px 9px;border:1px solid #fecaca;background:#fef2f2;color:#b91c1c;border-radius:7px;font-weight:800;cursor:pointer;">✕</button>
          </div>
        `;
        list.appendChild(div);
        syncPropAdvancesJson();
      }
      function syncPropAdvancesJson(){
        const rows = document.querySelectorAll('#propAdvancesList .prop-adv-row');
        const arr = [];
        let tot = 0;
        rows.forEach(r => {
          const catSel = r.querySelector('.prop-adv-cat')?.value || '';
          const custCat = (r.querySelector('.prop-adv-custom-cat')?.value || '').trim();
          const cat = catSel === '__ADD_NEW__' ? custCat : catSel;
          const desc = (r.querySelector('.prop-adv-desc')?.value || '').trim();
          const amt = parseFloat(r.querySelector('.prop-adv-amt')?.value || '0') || 0;
          if (amt > 0) {
            arr.push({ category: cat || 'Client Advance', description: desc || cat || 'Client Advance', amount: amt });
            tot += amt;
          }
        });
        const hid = document.getElementById('proposalAdvancesJson');
        if (hid) hid.value = JSON.stringify(arr);
        const sumBox = document.getElementById('propAdvancesSummary');
        if (sumBox) {
          sumBox.style.display = rows.length > 0 ? 'flex' : 'none';
          document.getElementById('propAdvCountTxt').textContent = arr.length + ' Client Advance' + (arr.length === 1 ? '' : 's') + ' Added';
          document.getElementById('propAdvTotalTxt').textContent = 'Total Client Advances (100% Full Payment): ₱' + tot.toLocaleString('en-PH', {minimumFractionDigits:2, maximumFractionDigits:2});
        }
      }
      document.getElementById('proposalGenForm')?.addEventListener('submit', function(){
        syncPropAdvancesJson();
        const ov = document.getElementById('mktGeneratingOverlay');
        if (ov) ov.style.display = 'flex';
      });
      // Auto-select newly added client in Create Proposal + Auto-open Quick View PDF after generating
      window.openQuickPdfModal = function(refNo, statusStr) {
        const modal = document.getElementById('mktQuickPdfModal');
        const frame = document.getElementById('mktQuickPdfFrame');
        const openLink = document.getElementById('mktQuickPdfFullLink');
        const refLbl = document.getElementById('mktQuickPdfRef');
        const editBtn = document.getElementById('mktQuickPdfEditBtn');
        if (!modal || !frame || !refNo) return;
        const pdfUrl = 'proposal_pdf.php?ref=' + encodeURIComponent(refNo);
        frame.src = pdfUrl;
        if (openLink) openLink.href = pdfUrl;
        if (refLbl) refLbl.textContent = refNo;
        if (editBtn) {
          const stLow = String(statusStr || '').toLowerCase();
          const canEdit = !stLow || stLow.includes('approval') || stLow.includes('revision') || stLow.includes('reject') || stLow.includes('declin');
          editBtn.style.display = canEdit ? 'inline-flex' : 'none';
          editBtn.onclick = function() {
            modal.style.display = 'none';
            if (typeof switchMktTab === 'function') switchMktTab('view-create-proposal');
            const editSel = document.getElementById('genEditRefNo');
            if (editSel) editSel.value = refNo;
            if (typeof prefillProposalForEdit === 'function') prefillProposalForEdit(refNo);
          };
        }
        modal.style.display = 'flex';
      };
      window.mktToast = function(msg, isErr, durationMs) {
        if (!msg) return;
        const stack = document.getElementById('mktToastStack');
        if (!stack) return;
        const el = document.createElement('div');
        el.className = 'mkt-toast' + (isErr ? ' err' : '');
        const icon = document.createElement('span');
        icon.className = 'mkt-toast-icon';
        icon.textContent = isErr ? '⚠' : '✓';
        const body = document.createElement('span');
        body.className = 'mkt-toast-msg';
        body.textContent = msg;
        const closeBtn = document.createElement('button');
        closeBtn.type = 'button';
        closeBtn.className = 'mkt-toast-close';
        closeBtn.setAttribute('aria-label', 'Dismiss notification');
        closeBtn.textContent = '×';
        const dismiss = () => {
          el.style.opacity = '0';
          el.style.transform = 'translateY(8px)';
          setTimeout(() => el.remove(), 260);
        };
        closeBtn.addEventListener('click', dismiss);
        el.appendChild(icon);
        el.appendChild(body);
        el.appendChild(closeBtn);
        stack.appendChild(el);
        const ms = durationMs || (isErr ? 9000 : 5500);
        let timer = setTimeout(dismiss, ms);
        el.addEventListener('mouseenter', () => clearTimeout(timer));
        el.addEventListener('mouseleave', () => { timer = setTimeout(dismiss, 2500); });
      };
      window.addEventListener('DOMContentLoaded', function(){
        const initFlash = <?= json_encode($flash) ?>;
        const initFlashErr = <?= json_encode($flashType === 'err') ?>;
        if (initFlash) window.mktToast(initFlash, initFlashErr);
        const qs = new URLSearchParams(window.location.search);
        const newCid = qs.get('new_client_id');
        if (newCid) {
          const sel = document.getElementById('genClientId');
          if (sel) {
            sel.value = newCid;
            const opt = sel.options[sel.selectedIndex];
            const inp = document.getElementById('genClientSearch');
            if (inp && opt) inp.value = opt.textContent.trim();
            if (typeof onGenClientChange === 'function') onGenClientChange(sel);
            if (typeof updateSmartClientBar === 'function') updateSmartClientBar();
          }
        }
        const qPdf = qs.get('quick_pdf');
        if (qPdf && <?= json_encode($_SERVER['REQUEST_METHOD'] === 'GET') ?>) {
          window.openQuickPdfModal(qPdf, 'For Approval');
        }
        // Clean transient URL params so approving, rejecting, or refreshing NEVER re-opens Quick View PDF
        if (qs.has('quick_pdf') || qs.has('new_client_id') || qs.has('flash')) {
          const cleanTab = qs.get('tab') || 'view-approval-center';
          window.history.replaceState({}, '', 'index.php?tab=' + encodeURIComponent(cleanTab));
        }
      });
      </script>
    </section>

    <!-- =====================================================================
         TAB 4: APPROVAL CENTER & SMTP DISPATCH GATE (STEP 2)
         ===================================================================== -->
    <section class="mkt-view <?= $activeTab === 'view-approval-center' ? 'active' : '' ?>" id="view-approval-center">
      <div class="m-card" style="margin-bottom:14px;padding:16px 18px;">
        <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;margin-bottom:8px;">
          <div>
            <h3 style="margin:0;font-size:16px;">Owner Approval Center (<?= htmlspecialchars($branding['approver_name']) ?>) &amp; Client Email Dispatch</h3>
            <div style="font-size:12px;color:#64748b;margin-top:2px;">
              Proposals prepared by Marketing Specialists are routed here for final approval. Showing <b id="apprVisibleCount">0</b> proposal(s).
            </div>
          </div>
          <span class="st-pill <?= $isAdmin ? 'st-engaged' : 'st-approval' ?>">
            <?= $isAdmin ? 'Admin Mode (' . htmlspecialchars($me['name']) . ') — Final Approval Unlocked' : 'Marketing Mode (' . htmlspecialchars($me['name']) . ') — Awaiting Owner Approval' ?>
          </span>
        </div>

        <!-- Top Search & Filter Bar -->
        <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin:10px 0;">
          <div style="position:relative;flex:1;min-width:250px;">
            <span style="position:absolute;left:12px;top:50%;transform:translateY(-50%);font-size:14px;color:#64748b;pointer-events:none;">🔍</span>
            <input type="text" id="apprSearchInput" oninput="applyApprovalFilters()" placeholder="Search Ref. No., Client Name, Email, Scope, or Specialist..." style="width:100%;padding:9px 14px 9px 36px;border:1.5px solid #cbd5e1;border-radius:10px;font-size:13px;background:#fff;box-sizing:border-box;">
          </div>
          <select id="apprNatureFilter" onchange="applyApprovalFilters()" style="padding:9px 12px;border:1.5px solid #cbd5e1;border-radius:10px;font-size:12.5px;font-weight:700;color:#1e293b;background:#fff;">
            <option value="ALL">All Service Lines</option>
            <option value="Audit">Audit</option>
            <option value="Tax Department">Tax Department</option>
            <option value="Monthly">Monthly Retainers</option>
          </select>
        </div>

        <div style="display:flex;gap:6px;align-items:center;flex-wrap:wrap;">
          <button type="button" class="nature-pill-btn active" id="btnApprPending" onclick="filterApprovalTable('For Approval', this)">⏳ Pending Approval (<?= count(array_filter($store['proposals'], fn($p) => $p['status'] === 'For Approval')) ?>)</button>
          <button type="button" class="nature-pill-btn" id="btnApprApproved" onclick="filterApprovalTable('Approved', this)">✔ Approved / Unlocked (<?= count(array_filter($store['proposals'], fn($p) => in_array($p['status'], ['Approved', 'Sent', 'For Follow-up']))) ?>)</button>
          <button type="button" class="nature-pill-btn" id="btnApprAll" onclick="filterApprovalTable('ALL', this)">All Proposals (<?= count($store['proposals']) ?>)</button>
        </div>
      </div>

      <div class="m-card">
        <div style="overflow-x:auto;">
        <table class="mkt-table searchable-table" id="approvalTable">
          <thead>
            <tr>
              <th>Ref. No. &amp; Date</th>
              <th>Client &amp; Email</th>
              <th>Service Line &amp; Scope</th>
              <th style="text-align:right;">Fee</th>
              <th style="text-align:center;">Status</th>
              <th style="min-width:225px;">Owner Decision</th>
              <th>Proposal &amp; Dispatch</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($store['proposals'] as $p):
              $canEmail = in_array($p['status'], ['Approved', 'Sent', 'For Follow-up'], true);
              $aNatRaw = (string)($p['nature'] ?? '');
              $aNatClean = ($aNatRaw === 'Audit') ? 'Audit' : (($aNatRaw === 'Monthly') ? 'Monthly Retainers' : 'Tax Department');
              $rawRem = trim((string)($p['admin_remarks'] ?? ''));
              $isAutoRem = (stripos($rawRem, 'Prepared by ') === 0 && stripos($rawRem, 'Pending') !== false);
              $editRemVal = $isAutoRem ? '' : $rawRem;
            ?>
              <tr data-status="<?= htmlspecialchars($p['status']) ?>" data-nature="<?= htmlspecialchars($aNatRaw) ?>">
                <td style="white-space:nowrap;">
                  <b style="color:#0f172a;"><?= htmlspecialchars($p['ref_no']) ?></b><br>
                  <small style="color:#64748b;"><?= !empty($p['created_at']) ? htmlspecialchars(date('M d, Y', strtotime((string)$p['created_at']))) : '—' ?></small>
                </td>
                <td style="min-width:170px;">
                  <b style="color:#0f172a;font-size:13px;"><?= htmlspecialchars($p['client_name']) ?></b><br>
                  <small style="color:#2563eb;"><?= htmlspecialchars($p['client_email']) ?></small>
                </td>
                <td style="min-width:220px;">
                  <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;margin-bottom:3px;">
                    <span style="font-size:10.5px;font-weight:700;color:#1d4ed8;background:#eff6ff;border:1px solid #bfdbfe;padding:1px 8px;border-radius:999px;"><?= htmlspecialchars($aNatClean) ?></span>
                    <small style="color:#15803d;font-weight:700;">👤 <?= htmlspecialchars($p['prepared_by'] ?? '—') ?></small>
                  </div>
                  <div style="font-weight:700;color:#0f172a;font-size:12.5px;"><?= htmlspecialchars($p['scope_summary']) ?></div>
                  <?php if (!empty($p['is_negotiated'])): ?>
                    <span style="display:inline-block;margin-top:2px;color:#b45309;font-size:10.5px;font-weight:700;background:#fffbeb;border:1px solid #fde68a;padding:1px 6px;border-radius:6px;">⚠ Negotiated Rate</span>
                  <?php endif; ?>
                  <?php if ($editRemVal !== ''): ?>
                    <div style="font-size:11px;color:#64748b;margin-top:2px;">Note: <?= htmlspecialchars($editRemVal) ?></div>
                  <?php endif; ?>
                </td>
                <td style="text-align:right;white-space:nowrap;">
                  <?php
                    $pAdvTot = (float)($p['advances_total'] ?? 0);
                    if ($pAdvTot <= 0 && !empty($p['advances']) && is_array($p['advances'])) {
                        foreach ($p['advances'] as $paRow) $pAdvTot += (float)($paRow['amount'] ?? 0);
                    }
                  ?>
                  <b style="color:#0f172a;font-size:13px;">&#8369;<?= number_format((float)$p['final_pf'], 2) ?></b>
                  <?php if ($pAdvTot > 0.005): ?>
                    <div style="font-size:11px;color:#0f766e;font-weight:700;">+ Advances: &#8369;<?= number_format($pAdvTot, 2) ?></div>
                    <div style="font-size:11px;color:#1e3a8a;font-weight:800;">Total: &#8369;<?= number_format((float)$p['final_pf'] + $pAdvTot, 2) ?></div>
                  <?php endif; ?>
                </td>
                <td style="text-align:center;white-space:nowrap;"><?= kmc_mkt_status_badge($p['status']) ?></td>
                <td>
                  <?php if ($isAdmin): ?>
                    <form method="post" style="display:flex;flex-direction:column;gap:6px;margin:0;">
                      <input type="hidden" name="mkt_action" value="admin_decision">
                      <input type="hidden" name="return_tab" value="view-approval-center">
                      <input type="hidden" name="ref_no" value="<?= htmlspecialchars($p['ref_no']) ?>">
                      <input type="text" name="admin_remarks" value="<?= htmlspecialchars($editRemVal) ?>" placeholder="Remarks (optional)..." style="font-size:11.5px;padding:5px 8px;border:1px solid #cbd5e1;border-radius:6px;width:100%;box-sizing:border-box;">
                      <div style="display:flex;gap:4px;flex-wrap:nowrap;">
                        <button type="submit" name="decision" value="Approved" class="btn btn-green btn-sm" style="flex:1;padding:5px 7px;font-size:11px;white-space:nowrap;">&#10004; Approve</button>
                        <button type="submit" name="decision" value="Draft / For Revision" class="btn btn-amber btn-sm" style="flex:1;padding:5px 7px;font-size:11px;white-space:nowrap;">&#8634; Revise</button>
                        <button type="submit" name="decision" value="Declined" class="btn btn-red btn-sm" style="flex:1;padding:5px 7px;font-size:11px;white-space:nowrap;">&#10006; Reject</button>
                      </div>
                    </form>
                  <?php else: ?>
                    <span style="font-size:11.5px;color:#64748b;font-weight:600;">🔒 <?= htmlspecialchars($branding['approver_name']) ?> Only</span>
                  <?php endif; ?>
                </td>
                <td style="white-space:nowrap;">
                  <div style="display:flex;flex-direction:column;gap:5px;align-items:stretch;">
                    <?php
                      $isApprEditable = in_array((string)$p['status'], ['For Approval', 'For Revision', 'Revision Requested', 'Rejected', 'Declined'], true);
                    ?>
                    <button type="button" onclick="openQuickPdfModal('<?= htmlspecialchars($p['ref_no'], ENT_QUOTES) ?>','<?= htmlspecialchars((string)$p['status'], ENT_QUOTES) ?>')" class="btn btn-outline btn-sm" style="text-align:center;padding:5px 9px;font-size:11px;">📄 Quick View PDF</button>
                    <?php if ($isApprEditable): ?>
                      <button type="button" onclick="switchMktTab('view-create-proposal');const s=document.getElementById('genEditRefNo');if(s)s.value='<?= htmlspecialchars($p['ref_no'], ENT_QUOTES) ?>';if(typeof prefillProposalForEdit==='function')prefillProposalForEdit('<?= htmlspecialchars($p['ref_no'], ENT_QUOTES) ?>');" class="btn btn-sm" style="background:#f59e0b;color:#0f172a;text-align:center;padding:5px 9px;font-size:11px;font-weight:800;">✏️ Edit Proposal</button>
                    <?php endif; ?>
                    <?php if ($canEmail): ?>
                      <form method="post" style="margin:0;">
                        <input type="hidden" name="mkt_action" value="send_proposal_email">
                        <input type="hidden" name="return_tab" value="view-approval-center">
                        <input type="hidden" name="ref_no" value="<?= htmlspecialchars($p['ref_no']) ?>">
                        <button type="submit" class="btn btn-sm" style="width:100%;padding:5px 9px;font-size:11px;">✉️ Email Client</button>
                      </form>
                    <?php else: ?>
                      <button type="button" class="btn btn-outline btn-sm" disabled style="opacity:0.5;cursor:not-allowed;padding:5px 9px;font-size:11px;">🔒 Locked</button>
                    <?php endif; ?>
                  </div>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
        </div>
      </div>
    </section>

    <!-- =====================================================================
         TAB 5: MERGED PROPOSAL MONITORING & FOLLOW-UP TRACKER
         ===================================================================== -->
    <?php
      $latestFuByRef = [];
      foreach (($store['followups'] ?? []) as $fuRow) {
        $fRef = trim((string)($fuRow['ref_no'] ?? ''));
        if ($fRef !== '' && !isset($latestFuByRef[$fRef])) {
          $latestFuByRef[$fRef] = $fuRow;
        }
      }
      $availYears = [];
      foreach ($store['proposals'] as $pyRow) {
        $yr = strlen((string)($pyRow['created_at'] ?? '')) >= 4 ? substr((string)$pyRow['created_at'], 0, 4) : '';
        if ($yr !== '' && ctype_digit($yr)) {
          $availYears[$yr] = ($availYears[$yr] ?? 0) + 1;
        }
      }
      $currYr = date('Y');
      if (!isset($availYears[$currYr])) {
        $availYears[$currYr] = 0;
      }
      krsort($availYears);
    ?>
    <section class="mkt-view <?= ($activeTab === 'view-proposal-monitoring' || $activeTab === 'view-followup-tracker') ? 'active' : '' ?>" id="view-proposal-monitoring">
      <!-- Top Search + Quick Controls -->
      <div class="m-card" style="margin-bottom:14px;padding:16px 18px;">
        <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;margin-bottom:12px;">
          <div>
            <h3 style="margin:0;font-size:16px;">Proposal Monitoring &amp; Follow-up</h3>
            <div style="font-size:12px;color:#64748b;margin-top:2px;">
              Showing <b id="pmVisibleCount"><?= count($store['proposals']) ?></b> of <?= count($store['proposals']) ?> proposals &bull; <?= count($store['followups'] ?? []) ?> follow-up logs
            </div>
          </div>
          <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
            <button type="button" class="btn btn-outline btn-sm" onclick="openEmailSettingsModal()" style="padding:7px 12px;">⚙ Email Defaults</button>
          </div>
        </div>

        <!-- Prominent Top Search Bar -->
        <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin-bottom:10px;">
          <div style="position:relative;flex:1;min-width:260px;">
            <span style="position:absolute;left:12px;top:50%;transform:translateY(-50%);font-size:14px;color:#64748b;pointer-events:none;">🔍</span>
            <input type="text" id="pmSearchInput" oninput="applyMonitoringFilters()" placeholder="Search Ref. No., Client Name, Scope, Specialist, Status, or Follow-up Remarks..." style="width:100%;padding:10px 14px 10px 36px;border:1.5px solid #cbd5e1;border-radius:10px;font-size:13px;background:#fff;box-sizing:border-box;">
          </div>
          <select id="monitoringStatusFilter" onchange="applyMonitoringFilters()" style="padding:9px 12px;border:1.5px solid #cbd5e1;border-radius:10px;font-size:12.5px;font-weight:700;color:#1e293b;background:#fff;">
            <option value="ALL">All Statuses</option>
            <option value="For Approval">For Approval</option>
            <option value="Approved">Approved</option>
            <option value="For Follow-up">For Follow-up</option>
            <option value="Pending Docs">Pending Docs</option>
            <option value="Engaged">Engaged</option>
            <option value="Declined">Declined</option>
          </select>
          <select id="monitoringYearFilter" onchange="applyMonitoringFilters()" style="padding:9px 12px;border:1.5px solid #cbd5e1;border-radius:10px;font-size:12.5px;font-weight:700;color:#1e293b;background:#fff;">
            <option value="ALL">All Years (<?= count($store['proposals']) ?>)</option>
            <?php foreach ($availYears as $yrKey => $yrCnt): $yrStr = (string)$yrKey; ?>
              <option value="<?= htmlspecialchars($yrStr) ?>"><?= htmlspecialchars($yrStr) ?> (<?= (int)$yrCnt ?>)</option>
            <?php endforeach; ?>
          </select>
          <button type="button" class="btn btn-outline btn-sm" onclick="resetMonitoringFilters()" style="padding:9px 12px;">Reset</button>
        </div>

        <!-- Nature Filter Pills -->
        <div style="display:flex;gap:6px;flex-wrap:wrap;align-items:center;">
          <button type="button" class="nature-pill-btn active" data-pm-nature="ALL" onclick="filterMonitoringTable('ALL', this)">All (<?= count($store['proposals']) ?>)</button>
          <button type="button" class="nature-pill-btn" data-pm-nature="Audit" onclick="filterMonitoringTable('Audit', this)">Audit</button>
          <button type="button" class="nature-pill-btn" data-pm-nature="Tax Department" onclick="filterMonitoringTable('Tax Department', this)">Tax Department</button>
          <button type="button" class="nature-pill-btn" data-pm-nature="Monthly" onclick="filterMonitoringTable('Monthly', this)">Monthly Retainers</button>
        </div>

        <!-- Collapsible Quick Follow-up Drawer -->
        <div id="pmFollowupDrawer" style="display:none;margin-top:14px;padding:14px 16px;background:#f8fafc;border:1.5px solid #bfdbfe;border-radius:10px;">
          <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px;">
            <b style="font-size:13.5px;color:#0f172a;">📝 Record Client Follow-up / Update Proposal Status</b>
            <button type="button" onclick="togglePmFollowupDrawer(false)" style="background:none;border:none;color:#64748b;font-size:18px;cursor:pointer;line-height:1;">&times;</button>
          </div>
          <form method="post" onsubmit="return confirmEngagementSubmit(this);">
            <input type="hidden" name="mkt_action" value="update_followup">
            <input type="hidden" name="return_tab" value="view-proposal-monitoring">
            <div class="form-grid" style="gap:10px;">
              <div class="f-group">
                <label>Proposal Reference *</label>
                <select name="ref_no" id="pmFuRefNo" required>
                  <?php foreach ($store['proposals'] as $p):
                    $pStLow = strtolower(trim((string)($p['status'] ?? '')));
                    if (strpos($pStLow, 'engaged') !== false || strpos($pStLow, 'turned over') !== false) continue;
                  ?>
                    <option value="<?= htmlspecialchars($p['ref_no']) ?>"><?= htmlspecialchars($p['ref_no']) ?> — <?= htmlspecialchars($p['client_name']) ?> (<?= htmlspecialchars($p['status']) ?>)</option>
                  <?php endforeach; ?>
                </select>
              </div>
              <div class="f-group">
                <label>Assigned Specialist</label>
                <select name="assigned_to" id="pmFuAssignedTo">
                  <?php foreach ($mktAccessStaff as $hs): ?>
                    <option value="<?= htmlspecialchars($hs['full_name']) ?>"><?= htmlspecialchars($hs['full_name']) ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
              <div class="f-group">
                <label>Next Follow-up Date</label>
                <input type="date" name="due_date" value="<?= date('Y-m-d', strtotime('+2 days')) ?>">
              </div>
              <div class="f-group">
                <label>Client Outcome / Status</label>
                <select name="new_status" id="pmFuStatus">
                  <option value="For Follow-up">For Follow-up (Pending Client Decision)</option>
                  <option value="Pending Docs">Pending Docs (Waiting for COR / GIS)</option>
                  <option value="Engaged">Engaged (Auto-Turnover → Billing &amp; Operations)</option>
                  <option value="Declined">Declined / Closed</option>
                </select>
              </div>
              <div class="f-group" style="grid-column:1 / -1;">
                <label>Client Response / Follow-up Remarks *</label>
                <input type="text" name="client_response" id="pmFuRemarks" required placeholder="e.g. Client confirmed acceptance; sending signed proposal and COR today.">
              </div>
            </div>
            <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:8px;">
              <button type="button" class="btn btn-outline btn-sm" onclick="togglePmFollowupDrawer(false)">Cancel</button>
              <button type="submit" class="btn btn-sm">💾 Save Follow-up &amp; Update Status</button>
            </div>
          </form>
        </div>
      </div>

      <!-- Unified Simplified Proposal + Follow-up Table -->
      <div class="m-card" style="margin-bottom:14px;">
        <div style="overflow-x:auto;">
          <table class="mkt-table searchable-table" id="monitoringTable">
            <thead>
              <tr>
                <th>Ref. No. &amp; Date</th>
                <th>Client &amp; Proposal Scope</th>
                <th>Specialist</th>
                <th style="text-align:right;">Final PF</th>
                <th>Latest Follow-up</th>
                <th style="text-align:center;">Status</th>
                <th>Actions</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($store['proposals'] as $pIdx => $p):
                $pDate = trim((string)($p['created_at'] ?? ''));
                $pYm   = strlen($pDate) >= 7 ? substr($pDate, 0, 7) : '';
                $pYr   = strlen($pDate) >= 4 ? substr($pDate, 0, 4) : '';
                $pNatRaw = (string)($p['nature'] ?? '');
                $pNatClean = ($pNatRaw === 'Audit') ? 'Audit' : (($pNatRaw === 'Monthly') ? 'Monthly Retainers' : 'Tax Department');
                $fu = $latestFuByRef[$p['ref_no']] ?? null;
                $fuText = $fu ? trim((string)($fu['client_response'] ?? $fu['remarks'] ?? '')) : '';
                $pStLow = strtolower(trim((string)($p['status'] ?? '')));
                $isEngagedDone = (strpos($pStLow, 'engaged') !== false || strpos($pStLow, 'turned over') !== false);
              ?>
                <tr data-nature="<?= htmlspecialchars($pNatRaw) ?>" data-status="<?= htmlspecialchars($p['status']) ?>" data-ym="<?= htmlspecialchars($pYm) ?>" data-year="<?= htmlspecialchars($pYr) ?>">
                  <td style="white-space:nowrap;">
                    <b style="color:#0f172a;"><?= htmlspecialchars($p['ref_no']) ?></b><br>
                    <small style="color:#64748b;"><?= $pDate ? htmlspecialchars(date('M d, Y', strtotime($pDate))) : '&mdash;' ?></small>
                  </td>
                  <td style="min-width:220px;">
                    <b style="color:#0f172a;font-size:13px;"><?= htmlspecialchars($p['client_name']) ?></b><br>
                    <span style="display:inline-block;font-size:10.5px;font-weight:700;color:#1d4ed8;background:#eff6ff;border:1px solid #bfdbfe;padding:1px 7px;border-radius:999px;margin-top:2px;"><?= htmlspecialchars($pNatClean) ?></span>
                    <small style="color:#475569;margin-left:4px;"><?= htmlspecialchars($p['contract_type'] ?? '') ?></small>
                    <?php if (!empty($p['scope_summary'])): ?>
                      <div style="font-size:11.5px;color:#64748b;margin-top:2px;"><?= htmlspecialchars($p['scope_summary']) ?></div>
                    <?php endif; ?>
                  </td>
                  <td style="white-space:nowrap;font-size:12px;font-weight:700;color:#15803d;"><?= htmlspecialchars($p['prepared_by'] ?? '—') ?></td>
                  <td style="text-align:right;font-weight:800;white-space:nowrap;">&#8369;<?= number_format((float)$p['final_pf'], 2) ?></td>
                  <td style="max-width:230px;">
                    <?php if ($isEngagedDone): ?>
                      <span style="display:inline-block;font-size:11px;font-weight:700;color:#15803d;background:#f0fdf4;border:1px solid #bbf7d0;padding:2px 8px;border-radius:999px;">✓ Engaged · Auto-Synced to Billing &amp; Ops</span>
                    <?php elseif ($fu): ?>
                      <span class="date-chip" style="font-size:10.5px;">📅 <?= htmlspecialchars($fu['date_badge'] ?? 'Scheduled') ?></span>
                      <div style="font-size:11.5px;color:#475569;margin-top:3px;"><?= htmlspecialchars($fuText ?: 'Follow-up logged') ?></div>
                    <?php else: ?>
                      <small style="color:#94a3b8;">No follow-up yet</small>
                    <?php endif; ?>
                  </td>
                  <td style="text-align:center;white-space:nowrap;"><?= kmc_mkt_status_badge($p['status']) ?></td>
                  <td style="white-space:nowrap;">
                    <?php
                      $canSendClientEmail = in_array((string)($p['status'] ?? ''), ['Approved', 'Sent', 'For Follow-up', 'Pending Docs'], true);
                      $wasEmailedBefore   = !empty($p['email_sent_at']) || ((string)($p['status'] ?? '') === 'Sent');
                    ?>
                    <div style="display:inline-flex;gap:5px;align-items:center;flex-wrap:wrap;">
                      <?php if ($canSendClientEmail): ?>
                        <button type="button"
                          class="btn btn-sm"
                          style="background:<?= $wasEmailedBefore ? '#0f766e' : '#16a34a' ?>;padding:5px 10px;font-size:11px;"
                          data-ref="<?= htmlspecialchars($p['ref_no'], ENT_QUOTES) ?>"
                          data-client="<?= htmlspecialchars($p['client_name'], ENT_QUOTES) ?>"
                          data-email="<?= htmlspecialchars($p['client_email'] ?? '', ENT_QUOTES) ?>"
                          data-scope="<?= htmlspecialchars($p['scope_summary'] ?? '', ENT_QUOTES) ?>"
                          data-pf="<?= number_format((float)$p['final_pf'], 2) ?>"
                          onclick="openSendProposalEmailModal(this)"
                          title="<?= $wasEmailedBefore ? 'Resend approved proposal email to client' : 'Email approved proposal to client' ?>">
                          <?= $wasEmailedBefore ? '✉️ Resend' : '✉️ Send Proposal' ?>
                        </button>
                      <?php endif; ?>
                      <?php if (!$isEngagedDone): ?>
                        <button type="button" class="btn btn-sm" style="background:#0284c7;padding:5px 10px;font-size:11px;" onclick="openProposalStatus360('<?= htmlspecialchars($p['ref_no'], ENT_QUOTES) ?>')">🔄 Update Status</button>
                      <?php endif; ?>
                      <?php
                        $isPmEditable = in_array((string)$p['status'], ['For Approval', 'For Revision', 'Revision Requested', 'Rejected', 'Declined'], true);
                      ?>
                      <?php if ($isPmEditable): ?>
                        <button type="button" class="btn btn-sm" style="background:#f59e0b;color:#0f172a;padding:5px 9px;font-size:11px;font-weight:800;" onclick="switchMktTab('view-create-proposal');const s=document.getElementById('genEditRefNo');if(s)s.value='<?= htmlspecialchars($p['ref_no'], ENT_QUOTES) ?>';if(typeof prefillProposalForEdit==='function')prefillProposalForEdit('<?= htmlspecialchars($p['ref_no'], ENT_QUOTES) ?>');" title="Edit & Resubmit Proposal">✏️ Edit</button>
                      <?php endif; ?>
                      <button type="button" onclick="openQuickPdfModal('<?= htmlspecialchars($p['ref_no'], ENT_QUOTES) ?>','<?= htmlspecialchars((string)$p['status'], ENT_QUOTES) ?>')" class="btn btn-outline btn-sm" style="padding:5px 8px;font-size:11px;" title="Quick View / Print / Edit Proposal PDF">📄 PDF</button>
                      <form method="post" style="display:inline;margin:0;" onsubmit="return confirm('Permanently delete proposal <?= htmlspecialchars(addslashes($p['ref_no']), ENT_QUOTES) ?> (<?= htmlspecialchars(addslashes($p['client_name']), ENT_QUOTES) ?>)?');">
                        <input type="hidden" name="mkt_action" value="delete_proposal">
                        <input type="hidden" name="return_tab" value="view-proposal-monitoring">
                        <input type="hidden" name="proposal_idx" value="<?= (int)$pIdx ?>">
                        <input type="hidden" name="ref_no" value="<?= htmlspecialchars($p['ref_no']) ?>">
                        <button type="submit" class="btn btn-outline btn-sm" style="color:#b91c1c;border-color:#fecaca;background:#fef2f2;padding:5px 8px;font-size:11px;" title="Delete Proposal">🗑</button>
                      </form>
                    </div>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>

      <!-- Collapsible Chronological Follow-up Activity Log -->
      <details class="m-card" style="padding:14px 18px;">
        <summary style="cursor:pointer;font-weight:800;font-size:13.5px;color:#0f172a;list-style:none;display:flex;justify-content:space-between;align-items:center;">
          <span>📋 Full Follow-up Activity Log (<?= count($store['followups'] ?? []) ?>)</span>
          <span style="font-size:11.5px;color:#2563eb;font-weight:700;">Click to expand / collapse ▾</span>
        </summary>
        <div style="overflow-x:auto;margin-top:12px;">
          <table class="mkt-table searchable-table" id="pmFollowupLogTable">
            <thead>
              <tr>
                <th>Follow-up Date</th>
                <th>Ref. No.</th>
                <th>Client Name</th>
                <th>Remarks &amp; Client Response</th>
                <th>Specialist</th>
                <th style="text-align:center;">Status</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach (($store['followups'] ?? []) as $f): ?>
                <tr>
                  <td style="white-space:nowrap;">📅 <span class="date-chip"><?= htmlspecialchars($f['date_badge'] ?? '') ?></span></td>
                  <td style="white-space:nowrap;"><b><?= htmlspecialchars($f['ref_no'] ?? '') ?></b></td>
                  <td><b><?= htmlspecialchars($f['client_name'] ?? '') ?></b></td>
                  <td style="color:#475569;"><?= htmlspecialchars($f['client_response'] ?? $f['remarks'] ?? 'Pending response') ?></td>
                  <td style="white-space:nowrap;"><b><?= htmlspecialchars($f['assigned_to'] ?? 'Staff') ?></b></td>
                  <td style="text-align:center;"><?= kmc_mkt_status_badge($f['status'] ?? 'For Follow-up') ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </details>

      <!-- Proposal 360° & Update Status Modal -->
      <div id="mktProposalStatusModal" style="display:none;position:fixed;inset:0;background:rgba(15,23,42,.58);z-index:10000;align-items:center;justify-content:center;padding:18px;" onclick="if(event.target===this)closeProposalStatus360()">
        <div style="background:#fff;border-radius:14px;width:100%;max-width:860px;max-height:90vh;overflow:hidden;display:flex;flex-direction:column;box-shadow:0 24px 60px rgba(15,23,42,.35);">
          <div style="background:linear-gradient(135deg,#0f172a,#1e3a8a);color:#fff;padding:16px 22px;display:flex;justify-content:space-between;align-items:center;gap:12px;">
            <div>
              <h3 id="p360Title" style="margin:0;font-size:17px;color:#fff;">Proposal 360° — Update Status</h3>
              <div id="p360Sub" style="font-size:12px;color:#bfdbfe;margin-top:3px;">Proposal overview, follow-up timeline &amp; live status update</div>
            </div>
            <button type="button" onclick="closeProposalStatus360()" style="background:rgba(255,255,255,.15);border:none;color:#fff;width:32px;height:32px;border-radius:8px;font-size:18px;cursor:pointer;line-height:1;">&times;</button>
          </div>
          <div style="padding:18px 22px;overflow-y:auto;flex:1;">
            <!-- 4-Tile Summary Strip -->
            <div id="p360Tiles" style="display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:10px;margin-bottom:14px;"></div>

            <!-- Proposal & Client Overview Card -->
            <div id="p360Overview" style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:12px 15px;margin-bottom:16px;"></div>

            <!-- Status Update Form -->
            <div style="background:#fff;border:1.5px solid #bfdbfe;border-radius:10px;padding:15px 17px;margin-bottom:16px;">
              <div style="font-weight:800;font-size:13.5px;color:#0f172a;margin-bottom:10px;">🔄 Update Proposal Status &amp; Follow-up</div>
              <form method="post" id="p360StatusForm" onsubmit="return confirmEngagementSubmit(this);">
                <input type="hidden" name="mkt_action" value="update_followup">
                <input type="hidden" name="return_tab" value="view-proposal-monitoring">
                <input type="hidden" name="ref_no" id="p360RefInput" value="">
                <div class="form-grid" style="gap:10px;">
                  <div class="f-group">
                    <label>Client Outcome / Status *</label>
                    <select name="new_status" id="p360StatusSelect" onchange="onP360StatusChange(this.value)" required>
                      <option value="For Follow-up">For Follow-up (Pending Client Decision)</option>
                      <option value="Pending Docs">Pending Docs (Waiting for COR / GIS)</option>
                      <option value="Engaged" id="p360OptEngaged">Engaged (Auto-Qualify &amp; Turnover → Billing &amp; Operations)</option>
                      <option value="Declined">Declined / Closed</option>
                    </select>
                  </div>
                  <div class="f-group">
                    <label>Assigned Specialist</label>
                    <select name="assigned_to" id="p360SpecialistSelect">
                      <?php foreach ($mktAccessStaff as $hs): ?>
                        <option value="<?= htmlspecialchars($hs['full_name']) ?>"><?= htmlspecialchars($hs['full_name']) ?></option>
                      <?php endforeach; ?>
                    </select>
                  </div>
                  <div class="f-group" id="p360DueDateWrap">
                    <label>Next Follow-up Date</label>
                    <input type="date" name="due_date" id="p360DueDate" value="<?= date('Y-m-d', strtotime('+2 days')) ?>">
                  </div>
                  <div class="f-group" style="grid-column:1 / -1;">
                    <label>Client Response / Update Remarks *</label>
                    <input type="text" name="client_response" id="p360Remarks" required placeholder="e.g. Client signed proposal and confirmed engagement; ready for Billing &amp; Operations.">
                  </div>
                </div>
                <div id="p360EngagedBanner" style="display:none;margin-top:8px;padding:9px 12px;border-radius:8px;background:#f0fdf4;border:1px solid #86efac;color:#166534;font-size:12px;font-weight:700;">
                  ⚡ Automated Turnover: Saving as <b>Engaged</b> will automatically set Client status to <b>Qualified</b> and immediately sync this Engagement &amp; Client record to <b>Billing</b> (for SOA preparation) and <b>Operations</b> (for team assignment).
                </div>
                <script>
                  function confirmEngagementSubmit(form) {
                    var stEl = form.querySelector('select[name="new_status"]');
                    if (stEl && stEl.value === 'Engaged') {
                      return confirm(
                        'Confirm Client Engagement?\n\n' +
                        'Proceeding will:\n' +
                        '• Automatically update Client status to Qualified\n' +
                        '• Turn over this engagement to Billing & Operations\n\n' +
                        'Are you sure you want to proceed?'
                      );
                    }
                    return true;
                  }
                </script>
                <div id="p360ApprovalWarn" style="display:none;margin-top:8px;padding:9px 12px;border-radius:8px;background:#fffbeb;border:1px solid #fcd34d;color:#92400e;font-size:12px;font-weight:700;">
                  ⚠️ This proposal is still awaiting Admin approval. It must be approved in the Approval Center before it can be marked <b>Engaged</b>.
                </div>
                <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:12px;">
                  <button type="button" class="btn btn-outline btn-sm" onclick="closeProposalStatus360()">Cancel</button>
                  <button type="submit" class="btn btn-sm" id="p360SubmitBtn" style="background:#0284c7;">💾 Save Status Update</button>
                </div>
              </form>
            </div>

            <!-- Follow-up & Activity History for this Proposal -->
            <div>
              <div style="font-weight:800;font-size:13px;color:#0f172a;margin-bottom:8px;">📋 Follow-up &amp; Status History</div>
              <div id="p360History"></div>
            </div>
          </div>
        </div>
      </div>
      <script>
        window.__MKT_FOLLOWUPS_DATA = <?= json_encode(array_values($store['followups'] ?? []), JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE) ?: '[]' ?>;

        function onP360StatusChange(val) {
          var isEng = (val === 'Engaged');
          var isClosed = (val === 'Engaged' || val === 'Declined');
          var dueWrap = document.getElementById('p360DueDateWrap');
          var engBanner = document.getElementById('p360EngagedBanner');
          var subBtn = document.getElementById('p360SubmitBtn');
          if (dueWrap) dueWrap.style.display = isClosed ? 'none' : '';
          if (engBanner) engBanner.style.display = isEng ? 'block' : 'none';
          if (subBtn) {
            subBtn.style.background = isEng ? '#16a34a' : '#0284c7';
            subBtn.textContent = isEng ? '✓ Confirm Engaged & Auto-Turnover' : '💾 Save Status Update';
          }
        }

        function openProposalStatus360(refNo) {
          var props = window.__MKT_PROPOSALS_DATA || [];
          var p = props.find(function(x) { return String(x.ref_no || '') === String(refNo); });
          if (!p) {
            openFollowupForProposal(refNo, '', '');
            return;
          }
          var esc = function(s) {
            return String(s == null ? '' : s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
          };
          var natRaw = String(p.nature || '');
          var natClean = natRaw === 'Audit' ? 'Audit' : (natRaw === 'Monthly' ? 'Monthly Retainers' : 'Tax Department');
          var feeFmt = '₱' + Number(p.final_pf || 0).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
          var stRaw = String(p.status || 'Approved');
          var needsApproval = (stRaw === 'For Approval' || stRaw === 'Draft / For Revision');

          document.getElementById('p360Title').textContent = (p.client_name || 'Client') + ' — ' + (p.ref_no || '');
          document.getElementById('p360Sub').textContent = natClean + ' · ' + (p.contract_type || 'Proposal') + ' · Update status & track follow-ups';

          document.getElementById('p360Tiles').innerHTML =
            '<div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:10px 12px;"><div style="font-size:10px;font-weight:800;color:#64748b;text-transform:uppercase;">Proposal Ref. No.</div><div style="font-size:14px;font-weight:900;color:#0f172a;margin-top:3px;">' + esc(p.ref_no) + '</div></div>' +
            '<div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:10px 12px;"><div style="font-size:10px;font-weight:800;color:#64748b;text-transform:uppercase;">Final Professional Fee</div><div style="font-size:14px;font-weight:900;color:#1e3a8a;margin-top:3px;">' + esc(feeFmt) + '</div></div>' +
            '<div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:10px 12px;"><div style="font-size:10px;font-weight:800;color:#64748b;text-transform:uppercase;">Nature &amp; Type</div><div style="font-size:12.5px;font-weight:800;color:#0f172a;margin-top:3px;">' + esc(natClean) + '</div></div>' +
            '<div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:10px 12px;"><div style="font-size:10px;font-weight:800;color:#64748b;text-transform:uppercase;">Current Status</div><div style="font-size:13px;font-weight:800;color:#15803d;margin-top:3px;">' + esc(stRaw) + '</div></div>';

          document.getElementById('p360Overview').innerHTML =
            '<div style="display:flex;justify-content:space-between;align-items:flex-start;gap:12px;flex-wrap:wrap;">' +
              '<div style="flex:1;min-width:220px;">' +
                '<div style="font-size:12px;color:#475569;"><b>Client:</b> ' + esc(p.client_name) + ' &bull; <b>Specialist:</b> ' + esc(p.prepared_by || '—') + ' &bull; <b>Date:</b> ' + esc(p.created_at || '—') + '</div>' +
                '<div style="font-size:12px;color:#334155;margin-top:5px;"><b>Contract Type:</b> ' + esc(p.contract_type || '—') + '</div>' +
                '<div style="font-size:12px;color:#475569;margin-top:4px;"><b>Scope of Work:</b> ' + esc(p.scope_summary || '—') + '</div>' +
              '</div>' +
              '<a href="proposal_pdf.php?ref=' + encodeURIComponent(p.ref_no || '') + '" target="_blank" class="btn btn-outline btn-sm" style="white-space:nowrap;">📄 View / Print PDF</a>' +
            '</div>';

          document.getElementById('p360RefInput').value = p.ref_no || '';
          var spSel = document.getElementById('p360SpecialistSelect');
          if (spSel && p.prepared_by) {
            for (var i = 0; i < spSel.options.length; i++) {
              if (spSel.options[i].value.toLowerCase() === String(p.prepared_by).toLowerCase() || spSel.options[i].value.toLowerCase().indexOf(String(p.prepared_by).toLowerCase()) !== -1) {
                spSel.value = spSel.options[i].value;
                break;
              }
            }
          }
          var optEng = document.getElementById('p360OptEngaged');
          var warnEl = document.getElementById('p360ApprovalWarn');
          if (optEng) optEng.disabled = needsApproval;
          if (warnEl) warnEl.style.display = needsApproval ? 'block' : 'none';

          var stSel = document.getElementById('p360StatusSelect');
          if (stSel) {
            stSel.value = (!needsApproval && (stRaw === 'Approved' || stRaw === 'Sent')) ? 'Engaged' : (stRaw === 'Pending Docs' ? 'Pending Docs' : 'For Follow-up');
            onP360StatusChange(stSel.value);
          }
          var remEl = document.getElementById('p360Remarks');
          if (remEl) remEl.value = '';

          // History for this proposal
          var hist = (window.__MKT_FOLLOWUPS_DATA || []).filter(function(f) { return String(f.ref_no || '') === String(p.ref_no || ''); });
          var histBox = document.getElementById('p360History');
          if (hist.length) {
            histBox.innerHTML = '<table class="mkt-table"><thead><tr><th>Date</th><th>Remarks &amp; Client Response</th><th>Specialist</th><th>Status</th></tr></thead><tbody>' +
              hist.map(function(h) {
                return '<tr><td style="white-space:nowrap;">📅 ' + esc(h.date_badge || h.due_date || '—') + '</td><td>' + esc(h.client_response || h.remarks || '—') + '</td><td style="white-space:nowrap;"><b>' + esc(h.assigned_to || '—') + '</b></td><td style="white-space:nowrap;"><span class="st-pill st-sent">' + esc(h.status || '—') + '</span></td></tr>';
              }).join('') +
            '</tbody></table>';
          } else {
            histBox.innerHTML = '<div style="padding:12px;background:#f8fafc;border:1px dashed #cbd5e1;border-radius:8px;color:#64748b;font-size:12px;text-align:center;">No follow-up history logged for this proposal yet.</div>';
          }

          var m = document.getElementById('mktProposalStatusModal');
          if (m && m.parentNode !== document.body) document.body.appendChild(m);
          if (m) m.style.display = 'flex';
        }

        function closeProposalStatus360() {
          var m = document.getElementById('mktProposalStatusModal');
          if (m) m.style.display = 'none';
        }
      </script>
    </section>

    <!-- =====================================================================
         TAB 7: CLIENT DOCUMENTS VAULT (COR & SUPPORTING FILES)
         ===================================================================== -->
    <section class="mkt-view <?= $activeTab === 'view-client-documents' ? 'active' : '' ?>" id="view-client-documents">
      <?php
        $docTotalClients = count($store['clients']);
        $docVerifiedCnt = 0;
        $docPendingCnt  = 0;
        foreach ($store['clients'] as $dcRow) {
          $cfn = trim((string)($dcRow['cor_file'] ?? ''));
          if ($cfn !== '' && $cfn !== 'COR.pdf' && is_file(KMC_MKT_UPLOAD_DIR . '/' . basename($cfn))) {
            $docVerifiedCnt++;
          } else {
            $docPendingCnt++;
          }
        }
      ?>
      <div class="m-card" style="margin-bottom:14px;padding:16px 18px;">
        <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;margin-bottom:10px;">
          <div>
            <h3 style="margin:0;font-size:16px;">Client Documents Vault (BIR COR, SEC Articles &amp; Supporting Files)</h3>
            <div style="font-size:12px;color:#64748b;margin-top:2px;">
              Showing <b id="docVaultVisibleCount"><?= $docTotalClients ?></b> of <?= $docTotalClients ?> clients &bull; <b style="color:#15803d;"><?= $docVerifiedCnt ?> verified</b> &bull; <b style="color:#b45309;"><?= $docPendingCnt ?> pending COR</b>
            </div>
          </div>
          <button type="button" class="btn btn-sm" id="btnToggleDocVaultUpload" onclick="toggleDocVaultUpload()" style="background:#0284c7;">📤 Upload Client Document</button>
        </div>

        <!-- Top Search & Filter Strip -->
        <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;">
          <div style="position:relative;flex:1;min-width:250px;">
            <span style="position:absolute;left:12px;top:50%;transform:translateY(-50%);font-size:14px;color:#64748b;pointer-events:none;">🔍</span>
            <input type="text" id="docVaultSearchInput" oninput="applyDocVaultFilters()" placeholder="Search Client Name, TIN, RDO, Specialist, or File Name..." style="width:100%;padding:9px 14px 9px 36px;border:1.5px solid #cbd5e1;border-radius:10px;font-size:13px;background:#fff;box-sizing:border-box;">
          </div>
          <div style="display:flex;gap:6px;flex-wrap:wrap;">
            <button type="button" class="nature-pill-btn active" onclick="filterDocVaultStatus('ALL', this)">All (<?= $docTotalClients ?>)</button>
            <button type="button" class="nature-pill-btn" onclick="filterDocVaultStatus('verified', this)">✔ Verified on File (<?= $docVerifiedCnt ?>)</button>
            <button type="button" class="nature-pill-btn" onclick="filterDocVaultStatus('pending', this)">⏳ Pending Upload (<?= $docPendingCnt ?>)</button>
          </div>
        </div>

        <!-- Collapsible Quick Upload Drawer -->
        <div id="docVaultUploadDrawer" style="display:none;margin-top:14px;padding:14px 16px;background:#f8fafc;border:1.5px solid #bfdbfe;border-radius:10px;">
          <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px;">
            <b style="font-size:13.5px;color:#0f172a;">📤 Upload BIR COR or SEC / Supporting Documents</b>
            <button type="button" onclick="toggleDocVaultUpload(false)" style="background:none;border:none;color:#64748b;font-size:18px;cursor:pointer;line-height:1;">&times;</button>
          </div>
          <form method="post" enctype="multipart/form-data">
            <input type="hidden" name="mkt_action" value="update_client_profile">
            <input type="hidden" name="return_tab" value="view-client-documents">
            <input type="hidden" name="only_docs" value="1">
            <div class="form-grid" style="gap:10px;">
              <div class="f-group">
                <label>Select Client *</label>
                <select name="client_id" id="docVaultClientSelect" required>
                  <?php foreach ($store['clients'] as $cOpt): ?>
                    <option value="<?= htmlspecialchars($cOpt['id'] ?? '') ?>"><?= htmlspecialchars($cOpt['company_name'] ?? '') ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
              <div class="f-group">
                <label>BIR COR (Form 2303)</label>
                <input type="file" name="cor_file" accept=".pdf,.jpg,.jpeg,.png">
              </div>
              <div class="f-group">
                <label>SEC / Supporting Documents</label>
                <input type="file" name="other_docs" accept=".pdf,.jpg,.jpeg,.png">
              </div>
            </div>
            <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:8px;">
              <button type="button" class="btn btn-outline btn-sm" onclick="toggleDocVaultUpload(false)">Cancel</button>
              <button type="submit" class="btn btn-sm">📤 Upload &amp; Sync to 360° Vault</button>
            </div>
          </form>
        </div>
      </div>

      <div class="m-card">
        <div style="overflow-x:auto;">
        <table class="mkt-table searchable-table" id="clientDocsVaultTable">
          <thead>
            <tr>
              <th>360° View</th>
              <th>Client Name</th>
              <th>TIN &amp; RDO</th>
              <th>BIR COR (Form 2303)</th>
              <th>Supporting Documents</th>
              <th>Specialist</th>
              <th style="text-align:center;">Status &amp; Upload</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($store['clients'] as $c):
              $corFn = trim((string)($c['cor_file'] ?? ''));
              $docFn = trim((string)($c['other_docs'] ?? ''));
              $corOnDisk = ($corFn !== '' && $corFn !== 'COR.pdf' && is_file(KMC_MKT_UPLOAD_DIR . '/' . basename($corFn)));
              $docOnDisk = ($docFn !== '' && $docFn !== 'N/A' && is_file(KMC_MKT_UPLOAD_DIR . '/' . basename($docFn)));
              $tinClean = trim((string)($c['tin'] ?? ''));
              $rdoClean = trim((string)($c['rdo'] ?? ''));
              $tinRdoDisp = implode(' · ', array_filter([$tinClean, $rdoClean], fn($v) => $v !== '')) ?: '—';
            ?>
              <tr data-doc-status="<?= $corOnDisk ? 'verified' : 'pending' ?>">
                <td style="white-space:nowrap;">
                  <button type="button" class="btn btn-sm" style="background:#0284c7;padding:5px 10px;font-size:11px;" onclick="openMktClient360('<?= htmlspecialchars($c['id'] ?? '', ENT_QUOTES) ?>')">360° View</button>
                </td>
                <td>
                  <a href="#" onclick="event.preventDefault();openMktClient360('<?= htmlspecialchars($c['id'] ?? '', ENT_QUOTES) ?>')" style="font-weight:800;color:#0f172a;text-decoration:none;"><?= htmlspecialchars($c['company_name'] ?? '') ?></a>
                  <?php if (!empty($c['business_type'])): ?>
                    <br><small style="color:#64748b;"><?= htmlspecialchars($c['business_type']) ?></small>
                  <?php endif; ?>
                </td>
                <td style="font-size:12px;color:#334155;"><?= htmlspecialchars($tinRdoDisp) ?></td>
                <td>
                  <?php if ($corOnDisk): ?>
                    <a href="download_doc.php?file=<?= urlencode(basename($corFn)) ?>" target="_blank" style="color:#15803d;font-weight:700;text-decoration:underline;">📄 <?= htmlspecialchars($corFn) ?></a>
                  <?php elseif ($corFn !== ''): ?>
                    <span style="color:#b45309;font-weight:700;" title="File not yet uploaded to server storage">⏳ <?= htmlspecialchars($corFn) ?> (Pending Upload)</span>
                  <?php else: ?>
                    <span style="color:#b45309;font-weight:700;">⏳ Pending COR Upload</span>
                  <?php endif; ?>
                </td>
                <td>
                  <?php if ($docOnDisk): ?>
                    <a href="download_doc.php?file=<?= urlencode(basename($docFn)) ?>" target="_blank" style="color:#1e3a8a;font-weight:600;text-decoration:underline;">📎 <?= htmlspecialchars($docFn) ?></a>
                  <?php elseif ($docFn !== '' && $docFn !== 'N/A'): ?>
                    <span style="color:#64748b;font-weight:600;">📎 <?= htmlspecialchars($docFn) ?> (Pending Upload)</span>
                  <?php else: ?>
                    <span style="color:#94a3b8;">— None Uploaded —</span>
                  <?php endif; ?>
                </td>
                <td style="white-space:nowrap;"><b><?= htmlspecialchars($c['assigned_specialist'] ?? $c['encoded_by'] ?? $c['specialist_assigned'] ?? 'Specialist') ?></b></td>
                <td style="text-align:center;white-space:nowrap;">
                  <div style="display:inline-flex;gap:6px;align-items:center;">
                    <?php if ($corOnDisk): ?>
                      <span class="st-pill st-approved">&#10004; Verified</span>
                    <?php else: ?>
                      <span class="st-pill st-approval">⏳ Pending</span>
                    <?php endif; ?>
                    <button type="button" class="btn btn-outline btn-sm" style="padding:4px 8px;font-size:11px;" onclick="openDocVaultUploadFor('<?= htmlspecialchars($c['id'] ?? '', ENT_QUOTES) ?>')" title="Upload Document for this Client">📤 Upload</button>
                  </div>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
        </div>
      </div>
      <script>
        var docVaultStatusFilter = 'ALL';
        function toggleDocVaultUpload(forceOpen) {
          var d = document.getElementById('docVaultUploadDrawer');
          var b = document.getElementById('btnToggleDocVaultUpload');
          if (!d) return;
          var open = (typeof forceOpen === 'boolean') ? forceOpen : (d.style.display === 'none');
          d.style.display = open ? 'block' : 'none';
          if (b) b.textContent = open ? '✕ Close Upload Form' : '📤 Upload Client Document';
        }
        function openDocVaultUploadFor(clientId) {
          toggleDocVaultUpload(true);
          var sel = document.getElementById('docVaultClientSelect');
          if (sel && clientId) sel.value = clientId;
          document.getElementById('docVaultUploadDrawer')?.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
        }
        function filterDocVaultStatus(st, btnEl) {
          docVaultStatusFilter = st || 'ALL';
          if (btnEl && btnEl.parentElement) {
            btnEl.parentElement.querySelectorAll('.nature-pill-btn').forEach(function(b) { b.classList.remove('active'); });
            btnEl.classList.add('active');
          }
          applyDocVaultFilters();
        }
        function applyDocVaultFilters() {
          var q = (document.getElementById('docVaultSearchInput')?.value || '').toLowerCase().trim();
          var visible = 0;
          document.querySelectorAll('#clientDocsVaultTable tbody tr').forEach(function(tr) {
            var st = tr.getAttribute('data-doc-status') || '';
            var okSt = (docVaultStatusFilter === 'ALL' || st === docVaultStatusFilter);
            var okQ  = (!q || tr.textContent.toLowerCase().indexOf(q) !== -1);
            var show = okSt && okQ;
            tr.style.display = show ? '' : 'none';
            if (show) visible++;
          });
          var cnt = document.getElementById('docVaultVisibleCount');
          if (cnt) cnt.textContent = visible;
        }
      </script>
    </section>

    <!-- =====================================================================
         TAB 8: OPERATIONS TURNOVER & ECOSYSTEM SYNC (STEP 3)
         ===================================================================== -->
    <section class="mkt-view <?= $activeTab === 'view-operations-turnover' ? 'active' : '' ?>" id="view-operations-turnover">
      <div class="m-card" style="margin-bottom:16px;">
        <div class="m-card-head" style="margin-bottom:8px;">
          <div>
            <h3 style="margin:0;">Automated Turnover &amp; Manual Endorsement (Billing &amp; Operations)</h3>
            <div style="font-size:12px;color:#64748b;margin-top:2px;">
              Proposals marked <b>Engaged</b> automatically sync under <b>One Engagement ID &amp; One Client Database</b> to both <b>Billing</b> and <b>Operations</b>. Use this form for manual endorsement or to attach a Signed Client Conforme.
            </div>
          </div>
          <div style="display:flex;gap:8px;flex-wrap:wrap;">
            <a href="../KMC_Operations/index.php#view-billing" class="btn btn-outline btn-sm">Open Billing &amp; SOA &rarr;</a>
            <a href="../KMC_Operations/index.php" class="btn btn-outline btn-sm">Open KMC Operations &rarr;</a>
          </div>
        </div>
        <form method="post" enctype="multipart/form-data">
          <input type="hidden" name="mkt_action" value="endorse_turnover">
          <input type="hidden" name="return_tab" value="view-operations-turnover">
          <?php
            // MKT-G3: Only Approved/Sent/For Follow-up/Engaged proposals NOT already turned over
            $turnedOverRefs = [];
            foreach ($store['turnovers'] as $tRow) {
                $turnedOverRefs[(string)($tRow['ref_no'] ?? '')] = true;
            }
            $eligibleTurnovers = array_values(array_filter($store['proposals'], function($pRow) use ($turnedOverRefs) {
                $st = (string)($pRow['status'] ?? '');
                $ref = (string)($pRow['ref_no'] ?? '');
                return in_array($st, ['Approved', 'Sent', 'For Follow-up', 'Engaged'], true) && empty($turnedOverRefs[$ref]);
            }));
          ?>
          <div class="form-grid">
            <div class="f-group">
              <label>Select Approved / Engaged Proposal * (<?= count($eligibleTurnovers) ?> Eligible)</label>
              <select name="ref_no" id="tovPropSelect" required onchange="onTovProposalChange(this)">
                <?php if (empty($eligibleTurnovers)): ?>
                  <option value="">— No Approved Proposals Pending Turnover —</option>
                <?php else: ?>
                  <?php foreach ($eligibleTurnovers as $p):
                    $pNatR = (string)($p['nature'] ?? '');
                    $pNatC = ($pNatR === 'Audit') ? 'Audit Department' : (($pNatR === 'Monthly') ? 'Monthly Retainers' : 'Tax Department');
                  ?>
                    <option value="<?= htmlspecialchars($p['ref_no']) ?>" data-dept="<?= htmlspecialchars($pNatC) ?>" <?= $p['status'] === 'Engaged' ? 'selected' : '' ?>>
                      <?= htmlspecialchars($p['ref_no']) ?> — <?= htmlspecialchars($p['client_name']) ?> (<?= htmlspecialchars($pNatC) ?> &bull; &#8369;<?= number_format((float)$p['final_pf']) ?> &bull; <?= htmlspecialchars($p['status']) ?>)
                    </option>
                  <?php endforeach; ?>
                <?php endif; ?>
              </select>
            </div>
            <div class="f-group">
              <label>Operations Department *</label>
              <select name="endorsed_to_team" id="tovDeptSelect" required>
                <option value="Audit Department">Audit Department</option>
                <option value="Tax Department">Tax Department</option>
                <option value="Monthly Retainers">Monthly Retainers</option>
              </select>
            </div>
            <div class="f-group">
              <label>Signed Client Conforme Attachment (Optional PDF / Image)</label>
              <input type="file" name="conforme_file" accept=".pdf,.png,.jpg,.jpeg">
            </div>
          </div>
          <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:center;">
            <button type="submit" class="btn btn-green" <?= empty($eligibleTurnovers) ? 'disabled style="opacity:0.55;cursor:not-allowed;"' : '' ?>>🚀 Endorse &amp; Sync to Billing &amp; Operations</button>
          </div>
        </form>
        <script>
          function onTovProposalChange(sel) {
            if (!sel) return;
            var opt = sel.options[sel.selectedIndex];
            var dept = opt ? opt.getAttribute('data-dept') : '';
            var dSel = document.getElementById('tovDeptSelect');
            if (dSel && dept) dSel.value = dept;
          }
          document.addEventListener('DOMContentLoaded', function() {
            onTovProposalChange(document.getElementById('tovPropSelect'));
          });
          function filterTurnoverLog(val) {
            var q = (val || '').toLowerCase().trim();
            document.querySelectorAll('#turnoverLogTable tbody tr').forEach(function(tr) {
              tr.style.display = (!q || tr.textContent.toLowerCase().indexOf(q) !== -1) ? '' : 'none';
            });
          }
        </script>
      </div>

      <div class="m-card">
        <div class="m-card-head" style="gap:10px;flex-wrap:wrap;">
          <h3 style="margin:0;">Operations Turnover Log &amp; Receipt Acknowledgment (<?= count($store['turnovers']) ?>)</h3>
          <div style="position:relative;min-width:260px;flex:0 1 340px;">
            <span style="position:absolute;left:11px;top:50%;transform:translateY(-50%);font-size:13px;color:#64748b;pointer-events:none;">🔍</span>
            <input type="text" id="tovSearchInput" oninput="filterTurnoverLog(this.value)" placeholder="Search Turnover ID, Ref, Client, or Department..." style="width:100%;padding:8px 12px 8px 32px;border:1.5px solid #cbd5e1;border-radius:8px;font-size:12.5px;box-sizing:border-box;">
          </div>
        </div>
        <table class="mkt-table searchable-table" id="turnoverLogTable">
          <thead>
            <tr>
              <th>Turnover ID</th>
              <th>Proposal Ref</th>
              <th>Client Name</th>
              <th>Agreed PF &amp; Scope of Work</th>
              <th>Endorsed Documents (COR &amp; Proposal)</th>
              <th>Endorsed To</th>
              <th>Operations Acknowledgment</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($store['turnovers'] as $t): ?>
              <tr>
                <td><b><?= htmlspecialchars($t['turnover_id']) ?></b><br><small style="color:#64748b;"><?= htmlspecialchars($t['endorsed_at']) ?></small></td>
                <td><b><?= htmlspecialchars($t['ref_no']) ?></b></td>
                <td><b><?= htmlspecialchars($t['client_name']) ?></b></td>
                <td>
                  <b style="color:#15803d;">&#8369;<?= number_format((float)$t['agreed_pf'], 2) ?></b><br>
                  <small style="color:#475569;"><?= htmlspecialchars($t['scope_of_work']) ?></small>
                </td>
                <td>
                  <span style="font-size:11.5px;font-weight:700;color:#0f172a;">📄 <?= htmlspecialchars($t['cor_attached']) ?></span><br>
                  <small style="color:#64748b;">📎 <?= htmlspecialchars($t['supporting_docs']) ?></small>
                </td>
                <td><b><?= htmlspecialchars($t['endorsed_to_team']) ?></b><br><small style="color:#64748b;">By: <?= htmlspecialchars($t['endorsed_by']) ?></small></td>
                <td>
                  <?php if ($t['ops_status'] === 'Acknowledged by Operations'): ?>
                    <span class="st-pill st-engaged">&#10004; Acknowledged</span><br>
                    <small style="color:#475569;"><?= htmlspecialchars($t['acknowledged_by']) ?> (<?= htmlspecialchars($t['acknowledged_at']) ?>)</small>
                  <?php else: ?>
                    <form method="post" style="margin:0;">
                      <input type="hidden" name="mkt_action" value="acknowledge_turnover">
                      <input type="hidden" name="return_tab" value="view-operations-turnover">
                      <input type="hidden" name="turnover_id" value="<?= htmlspecialchars($t['turnover_id']) ?>">
                      <button type="submit" class="btn btn-sm">&#10004; Acknowledge Receipt</button>
                    </form>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </section>

    <!-- =====================================================================
         TAB 9: MARKETING REPORTS & SPECIALIST PERFORMANCE
         ===================================================================== -->
    <section class="mkt-view <?= $activeTab === 'view-marketing-reports' ? 'active' : '' ?>" id="view-marketing-reports">
      <?php
        // Live-computed Marketing Reports (100% dynamic — no hardcoded specialist-to-service locks)
        $rptTotalProps   = 0;
        $rptTotalVal     = 0.0;
        $rptEngagedCnt   = 0;
        $rptEngagedVal   = 0.0;

        $natureReport = [
            'Audit'             => ['proposals' => 0, 'engaged' => 0, 'value' => 0.0, 'engaged_val' => 0.0],
            'Tax Department'    => ['proposals' => 0, 'engaged' => 0, 'value' => 0.0, 'engaged_val' => 0.0],
            'Monthly Retainers' => ['proposals' => 0, 'engaged' => 0, 'value' => 0.0, 'engaged_val' => 0.0],
        ];

        // Map HRIS Marketing-access staff by lowercase full name & first name for clean canonical grouping
        $specCanonMap = [];
        $specCodeMap  = [];
        $specStats    = [];
        foreach ($mktAccessStaff as $hs) {
            $fn = trim((string)($hs['full_name'] ?? ''));
            if ($fn === '') continue;
            $fnL = strtolower($fn);
            $firstL = strtolower(explode(' ', $fn)[0]);
            $specCanonMap[$fnL] = $fn;
            if (!isset($specCanonMap[$firstL])) $specCanonMap[$firstL] = $fn;
            $specCodeMap[$fn] = (string)($hs['code'] ?? '—');
            $specStats[$fn] = ['name' => $fn, 'code' => $specCodeMap[$fn], 'proposals' => 0, 'engaged' => 0, 'value' => 0.0, 'engaged_val' => 0.0];
        }

        foreach ($store['proposals'] as $pr) {
            $pf = (float)($pr['final_pf'] ?? 0);
            $stL = strtolower(trim((string)($pr['status'] ?? '')));
            $isEng = (strpos($stL, 'engaged') !== false || strpos($stL, 'turned over') !== false);

            $rptTotalProps++;
            $rptTotalVal += $pf;
            if ($isEng) {
                $rptEngagedCnt++;
                $rptEngagedVal += $pf;
            }

            // Service Line bucket
            $natR = strtolower(trim((string)($pr['nature'] ?? '')));
            $natKey = (strpos($natR, 'audit') !== false)
                ? 'Audit'
                : ((strpos($natR, 'month') !== false) ? 'Monthly Retainers' : 'Tax Department');
            $natureReport[$natKey]['proposals']++;
            $natureReport[$natKey]['value'] += $pf;
            if ($isEng) {
                $natureReport[$natKey]['engaged']++;
                $natureReport[$natKey]['engaged_val'] += $pf;
            }

            // Specialist bucket (normalize short names like "Angel"/"Kayla" to full HRIS name if matched)
            $rawSp = trim((string)($pr['prepared_by'] ?? 'Unassigned'));
            if ($rawSp === '') $rawSp = 'Unassigned';
            $rawSpL = strtolower($rawSp);
            $canonSp = $specCanonMap[$rawSpL] ?? null;
            if (!$canonSp) {
                foreach ($specCanonMap as $kL => $fullN) {
                    if ($rawSpL !== '' && strpos($kL, $rawSpL) === 0) {
                        $canonSp = $fullN;
                        break;
                    }
                }
            }
            if (!$canonSp) $canonSp = $rawSp;
            if (!isset($specStats[$canonSp])) {
                $specStats[$canonSp] = ['name' => $canonSp, 'code' => $specCodeMap[$canonSp] ?? '—', 'proposals' => 0, 'engaged' => 0, 'value' => 0.0, 'engaged_val' => 0.0];
            }
            $specStats[$canonSp]['proposals']++;
            $specStats[$canonSp]['value'] += $pf;
            if ($isEng) {
                $specStats[$canonSp]['engaged']++;
                $specStats[$canonSp]['engaged_val'] += $pf;
            }
        }
        // Keep active specialists with proposals or Marketing access; sort by proposals desc
        uasort($specStats, fn($a, $b) => ($b['proposals'] <=> $a['proposals']) ?: ($b['value'] <=> $a['value']));
        $rptConv = $rptTotalProps > 0 ? round(($rptEngagedCnt / $rptTotalProps) * 100, 1) : 0.0;

        // Lead Source Conversion Breakdown
        $clientSourceMap = [];
        $sourceStats = [];
        foreach ($store['clients'] as $cl) {
            $src = trim((string)($cl['source'] ?? $cl['inquiry_source'] ?? 'Direct / Unspecified'));
            if ($src === '') $src = 'Direct / Unspecified';
            $clientSourceMap[(string)($cl['id'] ?? '')] = $src;
            $clientSourceMap[strtolower(trim((string)($cl['company_name'] ?? '')))] = $src;
            if (!isset($sourceStats[$src])) {
                $sourceStats[$src] = ['inquiries' => 0, 'proposals' => 0, 'engaged' => 0, 'value' => 0.0];
            }
            $sourceStats[$src]['inquiries']++;
        }
        foreach ($store['proposals'] as $pr) {
            $src = $clientSourceMap[(string)($pr['client_id'] ?? '')]
                ?? $clientSourceMap[strtolower(trim((string)($pr['client_name'] ?? '')))]
                ?? 'Direct / Unspecified';
            if (!isset($sourceStats[$src])) {
                $sourceStats[$src] = ['inquiries' => 0, 'proposals' => 0, 'engaged' => 0, 'value' => 0.0];
            }
            $sourceStats[$src]['proposals']++;
            $sourceStats[$src]['value'] += (float)($pr['final_pf'] ?? 0);
            $stL = strtolower(trim((string)($pr['status'] ?? '')));
            if (strpos($stL, 'engaged') !== false || strpos($stL, 'turned over') !== false) {
                $sourceStats[$src]['engaged']++;
            }
        }
        uasort($sourceStats, fn($a, $b) => ($b['proposals'] <=> $a['proposals']) ?: ($b['inquiries'] <=> $a['inquiries']));
      ?>

      <!-- Executive Summary KPI Strip -->
      <div style="display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px;margin-bottom:16px;">
        <div class="m-card" style="padding:14px 16px;margin:0;border-left:4px solid #1d4ed8;">
          <div style="font-size:11px;font-weight:800;color:#64748b;text-transform:uppercase;">Total Proposals</div>
          <div style="font-size:24px;font-weight:900;color:#0f172a;margin-top:4px;"><?= number_format($rptTotalProps) ?></div>
          <div style="font-size:11.5px;color:#64748b;margin-top:2px;"><?= count($store['clients']) ?> client inquiries</div>
        </div>
        <div class="m-card" style="padding:14px 16px;margin:0;border-left:4px solid #0284c7;">
          <div style="font-size:11px;font-weight:800;color:#64748b;text-transform:uppercase;">Total Quotation Value</div>
          <div style="font-size:22px;font-weight:900;color:#1e3a8a;margin-top:4px;">&#8369;<?= number_format($rptTotalVal, 0) ?></div>
          <div style="font-size:11.5px;color:#64748b;margin-top:2px;">Across all service lines</div>
        </div>
        <div class="m-card" style="padding:14px 16px;margin:0;border-left:4px solid #16a34a;">
          <div style="font-size:11px;font-weight:800;color:#64748b;text-transform:uppercase;">Engaged Deals</div>
          <div style="font-size:24px;font-weight:900;color:#15803d;margin-top:4px;"><?= number_format($rptEngagedCnt) ?></div>
          <div style="font-size:11.5px;color:#15803d;font-weight:700;margin-top:2px;">&#8369;<?= number_format($rptEngagedVal, 0) ?> closed value</div>
        </div>
        <div class="m-card" style="padding:14px 16px;margin:0;border-left:4px solid #0f766e;">
          <div style="font-size:11px;font-weight:800;color:#64748b;text-transform:uppercase;">Conversion Rate</div>
          <div style="font-size:24px;font-weight:900;color:#0f766e;margin-top:4px;"><?= number_format($rptConv, 1) ?>%</div>
          <div style="font-size:11.5px;color:#64748b;margin-top:2px;">Engaged / Total Proposals</div>
        </div>
      </div>

      <!-- 1. Service Line Performance -->
      <div class="m-card" style="margin-bottom:16px;">
        <div class="m-card-head">
          <div>
            <h3 style="margin:0;">Performance by Service Line</h3>
            <div style="font-size:12px;color:#64748b;margin-top:2px;">Audit, Tax Department, and Monthly Retainers breakdown</div>
          </div>
          <button type="button" class="btn btn-outline btn-sm" onclick="window.print()">&#128424; Print / Export Report</button>
        </div>
        <table class="mkt-table">
          <thead>
            <tr>
              <th>Service Line</th>
              <th style="text-align:right;">Proposals</th>
              <th style="text-align:right;">Total Quotation Value</th>
              <th style="text-align:right;">Engaged</th>
              <th style="text-align:right;">Engaged Value</th>
              <th style="text-align:right;">Conversion %</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($natureReport as $nLabel => $nr):
              $nConv = $nr['proposals'] > 0 ? round(($nr['engaged'] / $nr['proposals']) * 100, 1) : 0.0;
            ?>
              <tr>
                <td><b style="color:#0f172a;"><?= htmlspecialchars($nLabel) ?></b></td>
                <td style="text-align:right;font-weight:800;"><?= (int)$nr['proposals'] ?></td>
                <td style="text-align:right;font-weight:800;color:#1e3a8a;">&#8369;<?= number_format((float)$nr['value'], 2) ?></td>
                <td style="text-align:right;font-weight:800;color:#15803d;"><?= (int)$nr['engaged'] ?></td>
                <td style="text-align:right;font-weight:800;color:#15803d;">&#8369;<?= number_format((float)$nr['engaged_val'], 2) ?></td>
                <td style="text-align:right;font-weight:800;color:#0f766e;"><?= number_format($nConv, 1) ?>%</td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>

      <!-- 2. Marketing Specialist Performance -->
      <div class="m-card" style="margin-bottom:16px;">
        <div class="m-card-head">
          <div>
            <h3 style="margin:0;">Marketing Specialist Performance</h3>
            <div style="font-size:12px;color:#64748b;margin-top:2px;">Live proposal volume, pipeline value, and conversion per Marketing specialist</div>
          </div>
        </div>
        <table class="mkt-table">
          <thead>
            <tr>
              <th>Marketing Specialist</th>
              <th>Employee Code</th>
              <th style="text-align:right;">Proposals Prepared</th>
              <th style="text-align:right;">Total Quotation Value</th>
              <th style="text-align:right;">Engaged</th>
              <th style="text-align:right;">Engaged Value</th>
              <th style="text-align:right;">Conversion %</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($specStats as $tp):
              $spConv = ((int)$tp['proposals'] > 0) ? round(((int)$tp['engaged'] / (int)$tp['proposals']) * 100, 1) : 0.0;
            ?>
              <tr>
                <td><b><?= htmlspecialchars($tp['name']) ?></b></td>
                <td><code><?= htmlspecialchars($tp['code']) ?></code></td>
                <td style="text-align:right;font-weight:800;"><?= (int)$tp['proposals'] ?></td>
                <td style="text-align:right;font-weight:800;color:#1e3a8a;">&#8369;<?= number_format((float)$tp['value'], 2) ?></td>
                <td style="text-align:right;font-weight:800;color:#15803d;"><?= (int)$tp['engaged'] ?></td>
                <td style="text-align:right;font-weight:800;color:#15803d;">&#8369;<?= number_format((float)$tp['engaged_val'], 2) ?></td>
                <td style="text-align:right;font-weight:800;color:#0f766e;"><?= number_format($spConv, 1) ?>%</td>
              </tr>
            <?php endforeach; ?>
          </tbody>
          <tfoot>
            <tr style="background:#f1f5f9;font-weight:900;border-top:2px solid #0f172a;">
              <td colspan="2" style="text-align:right;color:#0f172a;">TOTAL MARKETING PIPELINE:</td>
              <td style="text-align:right;color:#0f172a;"><?= $rptTotalProps ?></td>
              <td style="text-align:right;color:#1e3a8a;">&#8369;<?= number_format($rptTotalVal, 2) ?></td>
              <td style="text-align:right;color:#15803d;"><?= $rptEngagedCnt ?></td>
              <td style="text-align:right;color:#15803d;">&#8369;<?= number_format($rptEngagedVal, 2) ?></td>
              <td style="text-align:right;color:#0f766e;"><?= number_format($rptConv, 1) ?>%</td>
            </tr>
          </tfoot>
        </table>
      </div>

      <!-- 3. Lead Source Conversion Breakdown -->
      <div class="m-card">
        <div class="m-card-head">
          <div>
            <h3 style="margin:0;">Lead Source Conversion Breakdown</h3>
            <div style="font-size:12px;color:#64748b;margin-top:2px;">Inquiries, proposals issued, and closed engagements by acquisition channel</div>
          </div>
        </div>
        <table class="mkt-table">
          <thead>
            <tr>
              <th>Inquiry / Lead Source</th>
              <th style="text-align:right;">Client Inquiries</th>
              <th style="text-align:right;">Proposals Issued</th>
              <th style="text-align:right;">Engaged Clients</th>
              <th style="text-align:right;">Conversion %</th>
              <th style="text-align:right;">Total Pipeline Value</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($sourceStats as $srcName => $ss):
              $srcConv = $ss['proposals'] > 0 ? round(($ss['engaged'] / $ss['proposals']) * 100, 1) : 0.0;
            ?>
              <tr>
                <td><b><?= htmlspecialchars((string)$srcName) ?></b></td>
                <td style="text-align:right;font-weight:700;"><?= (int)$ss['inquiries'] ?></td>
                <td style="text-align:right;font-weight:700;"><?= (int)$ss['proposals'] ?></td>
                <td style="text-align:right;font-weight:800;color:#15803d;"><?= (int)$ss['engaged'] ?></td>
                <td style="text-align:right;font-weight:800;color:#0f766e;"><?= number_format($srcConv, 1) ?>%</td>
                <td style="text-align:right;font-weight:800;color:#1e3a8a;">&#8369;<?= number_format((float)$ss['value'], 2) ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </section>

    <!-- =====================================================================
         TAB 10: MASTER PF & SERVICES DATABASE
         ===================================================================== -->
    <section class="mkt-view <?= $activeTab === 'view-master-pf' ? 'active' : '' ?>" id="view-master-pf">
      <?php if ($isAdmin): ?>
        <div class="m-card" id="mkt-branding-settings" style="margin-bottom:18px;border-left:4px solid #0f766e;">
          <div class="m-card-head">
            <h3>&#9881; Company &amp; Proposal Contract Branding Settings (Level 1 Admin Only)</h3>
            <span class="st-pill st-engaged">Dynamic PDF &amp; Email Branding</span>
          </div>
          <p style="font-size:12.5px;color:#475569;margin-top:0;">
            Update the official firm name, address, bank details, payment terms, and approving signatory shown on all generated Engagement Proposal PDFs and outgoing client emails.
          </p>
          <form method="post">
            <input type="hidden" name="mkt_action" value="save_mkt_branding">
            <input type="hidden" name="return_tab" value="view-master-pf">
            <div class="form-grid">
              <div class="f-group">
                <label>Official Firm / Company Name *</label>
                <input type="text" name="b_company_name" required value="<?= htmlspecialchars($branding['company_name']) ?>">
              </div>
              <div class="f-group">
                <label>Header Brand Title *</label>
                <input type="text" name="b_brand_title" required value="<?= htmlspecialchars($branding['brand_title']) ?>">
              </div>
              <div class="f-group">
                <label>Header Brand Subtitle *</label>
                <input type="text" name="b_brand_subtitle" required value="<?= htmlspecialchars($branding['brand_subtitle']) ?>">
              </div>
              <div class="f-group">
                <label>Final Approver Name *</label>
                <input type="text" name="b_approver_name" required value="<?= htmlspecialchars($branding['approver_name']) ?>">
              </div>
              <div class="f-group">
                <label>Final Approver Title *</label>
                <input type="text" name="b_approver_title" required value="<?= htmlspecialchars($branding['approver_title']) ?>">
              </div>
              <div class="f-group">
                <label>Official Contact Email *</label>
                <input type="email" name="b_email" required value="<?= htmlspecialchars($branding['email']) ?>">
              </div>
              <div class="f-group" style="grid-column: span 2;">
                <label>Registered Office Address</label>
                <textarea name="b_address" rows="2"><?= htmlspecialchars($branding['address']) ?></textarea>
              </div>
              <div class="f-group" style="grid-column: span 2;">
                <label>Bank Details for Client Settlement</label>
                <textarea name="b_bank_details" rows="2"><?= htmlspecialchars($branding['bank_details']) ?></textarea>
              </div>
              <div class="f-group" style="grid-column: span 2;">
                <label>Standard Terms &amp; Conditions (One bullet per line, optional Label: Text format)</label>
                <textarea name="b_payment_terms" rows="4"><?= htmlspecialchars($branding['payment_terms']) ?></textarea>
              </div>
            </div>
            <div style="margin-top:10px;">
              <button type="submit" class="btn btn-green">&#128190; Save Company &amp; Proposal Branding</button>
            </div>
          </form>
        </div>

        <div class="m-card" style="margin-bottom:18px;">
          <div class="m-card-head">
            <h3>Admin Master PF &amp; Scope of Work Editor (<?= htmlspecialchars($branding['approver_name']) ?> / Level 1 Admin)</h3>
            <span class="st-pill st-engaged">Admin Mode Unlocked</span>
          </div>
          <form method="post">
            <input type="hidden" name="mkt_action" value="save_master_pf">
            <input type="hidden" name="return_tab" value="view-master-pf">
            <div class="form-grid">
              <div class="f-group">
                <label>Service Code *</label>
                <input type="text" name="pf_code" required placeholder="e.g. PF-TAX-002">
              </div>
              <div class="f-group">
                <label>Official Nature (1/2/3) *</label>
                <select name="pf_category">
                  <option value="Audit">1. Audit</option>
                  <option value="Tax Department (includes LOA and SEC)" selected>2. Tax Department (includes LOA and SEC)</option>
                  <option value="Monthly">3. Monthly</option>
                </select>
              </div>
              <div class="f-group">
                <label>Contract / Proposal Sub-Type</label>
                <select name="pf_sub_type">
                  <option value="Audit Contract">Audit Contract</option>
                  <option value="Tax Department Proposal" selected>Tax Department Proposal</option>
                  <option value="SEC Proposal">SEC Proposal</option>
                  <option value="Monthly Retainers Contract">Monthly Retainers Contract</option>
                </select>
              </div>
              <div class="f-group">
                <label>Default Specialist</label>
                <select name="pf_specialist">
                  <?php foreach ($mktAccessStaff as $hs): ?>
                    <option value="<?= htmlspecialchars($hs['full_name']) ?>"><?= htmlspecialchars($hs['full_name']) ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
              <div class="f-group">
                <label>Standard Professional Fee (PHP) *</label>
                <input type="number" step="0.01" name="pf_rate" required placeholder="25000.00">
              </div>
              <div class="f-group">
                <label>Billing Frequency *</label>
                <select name="pf_freq">
                  <option value="One-Time">One-Time</option>
                  <option value="Monthly" selected>Monthly (Retainer)</option>
                  <option value="Quarterly">Quarterly</option>
                  <option value="Semi-Annual">Semi-Annual</option>
                  <option value="Annual">Annual</option>
                </select>
              </div>
              <div class="f-group">
                <label>Billing Day of Month (Retainers)</label>
                <select name="pf_bill_day">
                  <?php for ($d = 1; $d <= 28; $d++): ?>
                    <option value="<?= $d ?>" <?= $d === 20 ? 'selected' : '' ?>>Every <?= $d ?><?= $d === 1 ? 'st' : ($d === 2 ? 'nd' : ($d === 3 ? 'rd' : 'th')) ?> of month</option>
                  <?php endfor; ?>
                </select>
              </div>
              <div class="f-group">
                <label>Payment Due Day (Next Month)</label>
                <select name="pf_due_day">
                  <?php for ($d = 1; $d <= 28; $d++): ?>
                    <option value="<?= $d ?>" <?= $d === 5 ? 'selected' : '' ?>>Every <?= $d ?><?= $d === 1 ? 'st' : ($d === 2 ? 'nd' : ($d === 3 ? 'rd' : 'th')) ?> of next month</option>
                  <?php endfor; ?>
                </select>
              </div>
              <div class="f-group" style="grid-column: span 2;">
                <label>Service Title *</label>
                <input type="text" name="pf_name" required placeholder="Service Title">
              </div>
              <div class="f-group" style="grid-column: span 2;">
                <label>Official Scope of Work Description *</label>
                <input type="text" name="pf_scope" required placeholder="Detailed deliverables that will appear on the automated KMC Proposal">
              </div>
            </div>
            <button type="submit" class="btn">💾 Save / Update Master Price List</button>
          </form>
        </div>
      <?php else: ?>
        <div class="flash-banner" style="background:#eff6ff;color:#1e3a8a;border-color:#93c5fd;">
          &#128274; <b>Master PF Policy:</b> Marketing employees (Angel, Sheila, Beyonce, Kayla) can select services below when generating proposals, but only <b>Kenneth Castillo (Admin)</b> can modify standard Master PF rates.
        </div>
      <?php endif; ?>

      <div class="m-card">
        <div class="m-card-head">
          <h3>Approved Master Price List (Grouped by 1. Audit, 2. Tax Department [LOA &amp; SEC], 3. Monthly)</h3>
        </div>
        <table class="mkt-table searchable-table">
          <thead>
            <tr>
              <th>Code</th>
              <th>Official Nature</th>
              <th>Contract Type &amp; Specialist</th>
              <th>Service Name &amp; Scope of Work</th>
              <th style="text-align:right;">Standard PF</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($store['master_pf'] as $pf): ?>
              <tr>
                <td><b><?= htmlspecialchars($pf['code']) ?></b></td>
                <td><b style="color:#1e3a8a;"><?= htmlspecialchars($pf['category']) ?></b></td>
                <td><?= htmlspecialchars($pf['sub_type'] ?? '') ?><br><small style="color:#15803d;font-weight:700;">👤 <?= htmlspecialchars($pf['default_specialist'] ?? '') ?></small></td>
                <td><b><?= htmlspecialchars($pf['service_name']) ?></b><br><small style="color:#475569;"><?= htmlspecialchars($pf['scope_of_work']) ?></small></td>
                <td style="text-align:right;font-weight:800;color:#1e3a8a;">&#8369;<?= number_format((float)$pf['standard_pf'], 2) ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </section>

    <!-- =====================================================================
         TAB 11: USER MANAGEMENT (ANGEL, SHEILA, BEYONCE, KAYLA & KENNETH)
         ===================================================================== -->
    <section class="mkt-view <?= $activeTab === 'view-user-management' ? 'active' : '' ?>" id="view-user-management">
      <div class="m-card">
        <div class="m-card-head">
          <h3>HRIS-Connected Marketing &amp; Admin Personnel (Live Database Sync)</h3>
          <div style="display:flex;gap:8px;flex-wrap:wrap;">
            <a href="../Human Resources Information System/index.php" class="btn btn-sm" style="background:#0284c7;">+ Add / Manage Staff in HRIS</a>
          </div>
        </div>
        <p style="font-size:12.5px;color:#475569;margin-top:0;margin-bottom:12px;">
          Synced directly from <b>KMC HRIS (`employees` &amp; `users`)</b>. Any Admin or Marketing-department employee added in HRIS automatically gets Single Sign-On access here.
        </p>
        <table class="mkt-table">
          <thead>
            <tr>
              <th>Employee ID</th>
              <th>Employee (HRIS)</th>
              <th>Login Email</th>
              <th>Department &amp; Position</th>
              <th>Status</th>
              <th>Marketing System Authority</th>
            </tr>
          </thead>
          <tbody>
            <?php if (!empty($hrisStaffList)): ?>
              <?php foreach ($hrisStaffList as $hs): ?>
                <tr>
                  <td><code><?= htmlspecialchars($hs['code']) ?></code></td>
                  <td>
                    <div style="display:flex;align-items:center;gap:9px;">
                      <div style="width:30px;height:30px;border-radius:50%;background:#dbeafe;color:#1d4ed8;font-weight:800;font-size:11px;display:grid;place-items:center;overflow:hidden;flex-shrink:0;">
                        <?php if ($hs['photo_url'] !== ''): ?>
                          <img src="<?= htmlspecialchars($hs['photo_url']) ?>" alt="" style="width:100%;height:100%;object-fit:cover;">
                        <?php else: ?>
                          <?= htmlspecialchars(kmc_initials($hs['full_name'])) ?>
                        <?php endif; ?>
                      </div>
                      <b><?= htmlspecialchars($hs['full_name']) ?></b>
                    </div>
                  </td>
                  <td><code><?= htmlspecialchars($hs['email']) ?></code></td>
                  <td>
                    <b><?= htmlspecialchars($hs['department']) ?></b><br>
                    <small style="color:#64748b;"><?= htmlspecialchars($hs['position']) ?></small>
                  </td>
                  <td><span class="st-pill st-approved"><?= htmlspecialchars($hs['status']) ?></span></td>
                  <td>
                    <?php if ($hs['is_admin']): ?>
                      <span class="st-pill st-engaged">Owner / Admin &amp; Final Approval</span>
                    <?php elseif ($hs['is_marketing']): ?>
                      <span class="st-pill st-sent">Marketing Specialist (Proposals &amp; Turnover)</span>
                    <?php else: ?>
                      <span style="color:#64748b;font-size:12px;">HRIS Only (Non-Marketing)</span>
                    <?php endif; ?>
                  </td>
                </tr>
              <?php endforeach; ?>
            <?php else: ?>
              <tr>
                <td colspan="6" style="text-align:center;color:#64748b;padding:20px;">No HRIS personnel found. Add employees in HRIS to sync them here.</td>
              </tr>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </section>

  </main>
</div>

<script>
function switchMktTab(tabId) {
  if (tabId === 'view-followup-tracker') tabId = 'view-proposal-monitoring';
  document.querySelectorAll('.mkt-view').forEach(el => el.classList.remove('active'));
  document.querySelectorAll('.mkt-nav-btn').forEach(btn => {
    btn.classList.toggle('active', btn.getAttribute('data-tab') === tabId);
  });
  const target = document.getElementById(tabId);
  if (target) target.classList.add('active');
}

/* ===== MARKETING PROPOSAL NOTIFICATIONS (ADMIN <-> EMPLOYEE) ===== */
function toggleMktNotifPanel(e) {
  if (e) e.stopPropagation();
  const panel = document.getElementById('mktNotifPanel');
  const bell = document.getElementById('mktNotifBellBtn');
  if (!panel) return;
  const willOpen = !panel.classList.contains('open');
  if (willOpen && bell && window.innerWidth <= 640) {
    const r = bell.getBoundingClientRect();
    panel.style.top = Math.max(64, Math.round(r.bottom + 8)) + 'px';
  } else if (willOpen) {
    panel.style.top = '';
  }
  panel.classList.toggle('open');
}
function closeMktNotifPanel() {
  const panel = document.getElementById('mktNotifPanel');
  if (panel) panel.classList.remove('open');
}
document.addEventListener('click', function(e) {
  const wrap = document.getElementById('mktNotifWrap');
  if (wrap && !wrap.contains(e.target)) closeMktNotifPanel();
});

function updateMktNotifBadges(count) {
  const n = Math.max(0, parseInt(count, 10) || 0);
  const badge = document.getElementById('mktNotifBadge');
  const hCount = document.getElementById('mktNotifHeadCount');
  if (badge) {
    badge.textContent = String(n);
    badge.classList.toggle('zero', n === 0);
  }
  if (hCount) {
    hCount.textContent = String(n);
  }
}

function toggleMktNotifCheckAll(chk) {
  document.querySelectorAll('.mkt-notif-chk').forEach(c => { c.checked = !!chk.checked; });
}

function markSelectedMktNotifsRead(e) {
  if (e) e.stopPropagation();
  const checked = Array.from(document.querySelectorAll('.mkt-notif-chk:checked'));
  if (!checked.length) return;
  const reqs = checked.map(c => {
    const nid = c.value;
    const row = c.closest('.mkt-notif-item');
    if (row) row.classList.remove('unread');
    c.checked = false;
    const fd = new FormData();
    fd.append('mkt_action', 'mark_notif_read');
    fd.append('notif_id', nid);
    return fetch('index.php', { method: 'POST', body: fd, credentials: 'same-origin' })
      .then(r => r.json())
      .then(d => { if (d && d.ok) updateMktNotifBadges(d.unread_count); })
      .catch(() => {});
  });
  const ca = document.getElementById('mktNotifCheckAll');
  if (ca) ca.checked = false;
  Promise.all(reqs).then(() => pollMktNotifs());
}

function openMktNotifItem(nid, tabId, refNo) {
  closeMktNotifPanel();
  const el = document.querySelector('.mkt-notif-item[data-nid="' + CSS.escape(nid) + '"]');
  if (el) el.classList.remove('unread');

  const fd = new FormData();
  fd.append('mkt_action', 'mark_notif_read');
  fd.append('notif_id', nid);
  fetch('index.php', { method: 'POST', body: fd, credentials: 'same-origin' })
    .then(r => r.json())
    .then(d => { if (d && d.ok) updateMktNotifBadges(d.unread_count); })
    .catch(() => {});

  if (tabId) switchMktTab(tabId);
  if (refNo) {
    const search = document.getElementById('mktSearchInput');
    if (search) {
      search.value = refNo;
      search.dispatchEvent(new Event('input', { bubbles: true }));
    }
  }
}

function markAllMktNotifsRead(e) {
  if (e) e.stopPropagation();
  document.querySelectorAll('.mkt-notif-item.unread').forEach(el => el.classList.remove('unread'));
  document.querySelectorAll('.mkt-notif-chk').forEach(c => { c.checked = false; });
  const ca = document.getElementById('mktNotifCheckAll');
  if (ca) ca.checked = false;
  updateMktNotifBadges(0);
  const fd = new FormData();
  fd.append('mkt_action', 'mark_all_notifs_read');
  fetch('index.php', { method: 'POST', body: fd, credentials: 'same-origin' }).catch(() => {});
}

function escMktHtml(s) {
  return String(s || '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
}

function renderMktNotifList(items) {
  const list = document.getElementById('mktNotifList');
  if (!list) return;
  if (!Array.isArray(items) || items.length === 0) {
    list.innerHTML = '<div class="mkt-notif-empty" style="padding:20px;text-align:center;font-size:12.5px;color:#64748b;">No notifications yet.</div>';
    return;
  }
  const checkedIds = new Set(Array.from(document.querySelectorAll('.mkt-notif-chk:checked')).map(c => c.value));
  list.innerHTML = items.map(ni => {
    const isUnread = !ni.is_read;
    const unreadCls = isUnread ? 'unread' : '';
    const refHtml = ni.ref_no ? `<span class="mkt-notif-ref">${escMktHtml(ni.ref_no)}</span>` : '';
    const unreadTag = isUnread ? '<b style="color:#1d4ed8;">· Unread</b>' : '';
    const nidEsc = escMktHtml(ni.id);
    const chkAttr = checkedIds.has(String(ni.id)) ? ' checked' : '';
    return `<div class="mkt-notif-item ${unreadCls}" data-nid="${nidEsc}" onclick="openMktNotifItem('${nidEsc}','${escMktHtml(ni.tab || 'view-proposal-monitoring')}','${escMktHtml(ni.ref_no || '')}')">
      <input type="checkbox" class="mkt-notif-chk" value="${nidEsc}"${chkAttr} style="margin-top:3px;cursor:pointer;" onclick="event.stopPropagation();">
      <div class="mkt-notif-body" style="flex:1;min-width:0;">
        <div class="mkt-notif-title" style="font-size:12px;font-weight:${isUnread ? '800' : '600'};color:#0f172a;">${escMktHtml(ni.title || 'Notification')}</div>
        <div class="mkt-notif-msg" style="font-size:11.5px;color:#475569;margin-top:2px;line-height:1.4;">${escMktHtml(ni.message || '')}</div>
        <div class="mkt-notif-meta" style="font-size:10.5px;color:#94a3b8;margin-top:3px;display:flex;align-items:center;gap:6px;flex-wrap:wrap;">${refHtml}<span>${escMktHtml(ni.created_at || '')}</span>${unreadTag}</div>
      </div>
    </div>`;
  }).join('');
}

function pollMktNotifs() {
  fetch('index.php?mkt_poll_notifs=1', { credentials: 'same-origin', cache: 'no-store' })
    .then(r => r.json())
    .then(d => {
      if (d && d.ok) {
        updateMktNotifBadges(d.unread_count);
        renderMktNotifList(d.items);
      }
    })
    .catch(() => {});
}
setInterval(pollMktNotifs, 20000);

document.querySelectorAll('.mkt-nav-btn').forEach(btn => {
  btn.addEventListener('click', () => {
    const tabId = btn.getAttribute('data-tab');
    if (tabId) switchMktTab(tabId);
  });
});

function recalcProposalPF() {
  let sum = 0;
  let count = 0;
  document.querySelectorAll('.pf-service-chk:checked').forEach(chk => {
    sum += parseFloat(chk.getAttribute('data-rate') || '0');
    count++;
  });
  const disp = document.getElementById('stdPfDisplay');
  if (disp) {
    disp.value = '₱' + sum.toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2});
  }
  const selCnt = document.getElementById('scopeSelectedCount');
  if (selCnt) {
    selCnt.textContent = count;
  }
}
recalcProposalPF();

let currentScopeCategory = 'ALL';

function filterScopeCards(category) {
  currentScopeCategory = category;
  document.querySelectorAll('.nature-pill-btn').forEach(b => {
    if (b.id && b.id.startsWith('btnFilter')) {
      b.classList.remove('active');
      if (b.id === 'btnFilterDisabled') {
        b.style.background = '';
        b.style.color = '#b45309';
      }
    }
  });
  if (category === 'ALL') document.getElementById('btnFilterAll')?.classList.add('active');
  else if (category === 'Audit') document.getElementById('btnFilterAudit')?.classList.add('active');
  else if (category === 'Monthly') document.getElementById('btnFilterMonthly')?.classList.add('active');
  else if (category === 'DISABLED') {
    const disBtn = document.getElementById('btnFilterDisabled');
    if (disBtn) {
      disBtn.classList.add('active');
      disBtn.style.background = '#b45309';
      disBtn.style.color = '#fff';
    }
  } else {
    document.getElementById('btnFilterTax')?.classList.add('active');
  }
  applyScopeFilter();
}

function filterScopeCardsSearch(val) {
  applyScopeFilter();
}

function applyScopeFilter() {
  const searchVal = (document.getElementById('scopeCardSearch')?.value || '').toLowerCase().trim();
  let visible = 0;
  document.querySelectorAll('#scopeCardsContainer .service-chk-card').forEach(card => {
    const cat = card.getAttribute('data-category') || '';
    const code = (card.getAttribute('data-code') || '').toLowerCase();
    const isDis = card.getAttribute('data-disabled') === '1';
    const text = card.textContent.toLowerCase();
    const matchesSearch = !searchVal || code.includes(searchVal) || text.includes(searchVal);

    let matchesCat = false;
    if (currentScopeCategory === 'DISABLED') {
      matchesCat = isDis;
    } else if (currentScopeCategory === 'ALL') {
      matchesCat = !isDis;
    } else {
      matchesCat = (!isDis && cat === currentScopeCategory);
    }

    if (matchesCat && matchesSearch) {
      card.style.display = 'flex';
      visible++;
    } else {
      card.style.display = 'none';
    }
  });
  const cntEl = document.getElementById('scopeVisibleCount');
  if (cntEl) cntEl.textContent = visible;
}

const KMC_CONTRACT_TYPES_BY_NATURE = {
  'Audit': [
    'Audit of Financial Statements',
    'Audit and Annual ITR',
    'Special Audit Engagement'
  ],
  'Tax Department (includes LOA and SEC)': [
    'BIR Services',
    'SEC Services',
    'City Hall Services',
    'DTI Services',
    'LOA / Tax Assessment',
    'Other Government Agencies'
  ],
  'Monthly': [
    'Bookkeeping Only',
    'Bookkeeping and Tax Compliance',
    'Bookkeeping with Audit and ITR',
    'Monthly Consultancy',
    'Payroll Services'
  ]
};

function renderContractTypesForNature(natureVal, preselectedList) {
  const box = document.getElementById('genContractTypesBox');
  if (!box) return;
  const key = KMC_CONTRACT_TYPES_BY_NATURE[natureVal] ? natureVal : 'Tax Department (includes LOA and SEC)';
  const opts = KMC_CONTRACT_TYPES_BY_NATURE[key];
  let selSet = new Set();
  if (Array.isArray(preselectedList) && preselectedList.length) {
    preselectedList.forEach(s => { if (s) selSet.add(String(s).trim()); });
  }
  const hasMatch = opts.some(o => selSet.has(o));
  if (!hasMatch && opts.length) selSet = new Set([opts[0]]);

  box.innerHTML = opts.map(opt => {
    const isChk = selSet.has(opt);
    const bg = isChk ? '#eff6ff' : '#ffffff';
    const bdr = isChk ? '#2563eb' : '#cbd5e1';
    const col = isChk ? '#1e3a8a' : '#334155';
    return '<label class="ct-multi-pill" style="display:inline-flex;align-items:center;gap:7px;padding:7px 12px;border-radius:8px;border:1.5px solid ' + bdr + ';background:' + bg + ';color:' + col + ';font-size:12.5px;font-weight:700;cursor:pointer;user-select:none;transition:all .15s;">'
      + '<input type="checkbox" name="contract_types[]" value="' + opt.replace(/"/g, '&quot;') + '" ' + (isChk ? 'checked' : '') + ' onchange="syncSelectedContractTypes()" style="width:15px;height:15px;accent-color:#1d4ed8;margin:0;cursor:pointer;">'
      + '<span>' + opt + '</span>'
      + '</label>';
  }).join('');
  syncSelectedContractTypes();
}

function syncSelectedContractTypes() {
  const box = document.getElementById('genContractTypesBox');
  const hid = document.getElementById('genContractType');
  const badge = document.getElementById('genContractTypeCount');
  if (!box) return;
  const checkedVals = [];
  box.querySelectorAll('label.ct-multi-pill').forEach(lbl => {
    const inp = lbl.querySelector('input[type="checkbox"]');
    if (!inp) return;
    if (inp.checked) {
      checkedVals.push(inp.value);
      lbl.style.background = '#eff6ff';
      lbl.style.borderColor = '#2563eb';
      lbl.style.color = '#1e3a8a';
    } else {
      lbl.style.background = '#ffffff';
      lbl.style.borderColor = '#cbd5e1';
      lbl.style.color = '#334155';
    }
  });
  if (hid) hid.value = checkedVals.join(', ');
  if (badge) {
    badge.textContent = checkedVals.length + ' selected';
    badge.style.background = checkedVals.length ? '#eff6ff' : '#fef2f2';
    badge.style.color = checkedVals.length ? '#1d4ed8' : '#b91c1c';
    badge.style.borderColor = checkedVals.length ? '#bfdbfe' : '#fecaca';
  }
}

function onGenClientChange(sel) {
  if (!sel || !sel.options || sel.selectedIndex < 0) return;
  const opt = sel.options[sel.selectedIndex];
  const nat = opt.getAttribute('data-nature') || '';
  const sp  = opt.getAttribute('data-spec') || '';
  const natSel = document.getElementById('genNature');
  if (natSel && nat) {
    natSel.value = nat;
    renderContractTypesForNature(nat);
    filterScopeCards(nat);
  }
  const prepSel = document.getElementById('genPreparedBy');
  if (prepSel && sp) {
    for (const o of prepSel.options) {
      if (o.value.toLowerCase() === sp.toLowerCase() || o.value.toLowerCase().includes(sp.toLowerCase())) {
        prepSel.value = o.value;
        break;
      }
    }
  }
}

document.addEventListener('DOMContentLoaded', function() {
  const cliSel = document.getElementById('genClientId');
  const natSel = document.getElementById('genNature');
  if (cliSel && cliSel.options.length) {
    onGenClientChange(cliSel);
  } else if (natSel) {
    renderContractTypesForNature(natSel.value);
    filterScopeCards(natSel.value);
  }
});

function onNatureChange(natureVal) {
  renderContractTypesForNature(natureVal);
  filterScopeCards(natureVal);
  // Auto-check first matching active service in that Nature if none checked
  let anyChecked = document.querySelectorAll('#scopeCardsContainer .pf-service-chk:checked').length > 0;
  if (!anyChecked) {
    let checkedOne = false;
    document.querySelectorAll('#scopeCardsContainer .service-chk-card').forEach(card => {
      const chk = card.querySelector('.pf-service-chk');
      const isDis = card.getAttribute('data-disabled') === '1';
      if (!isDis && !chk.disabled && card.getAttribute('data-category') === natureVal && !checkedOne) {
        chk.checked = true;
        checkedOne = true;
      }
    });
  }
  recalcProposalPF();
}

function onContractTypeChange(contractType) {
  const natSel = document.getElementById('genNature');
  const ctLow = String(contractType || '').toLowerCase();
  if (ctLow.includes('audit')) {
    natSel.value = 'Audit';
  } else if (ctLow.includes('month') || ctLow.includes('bookkeeping') || ctLow.includes('payroll')) {
    natSel.value = 'Monthly';
  } else {
    natSel.value = 'Tax Department (includes LOA and SEC)';
  }
  const parts = String(contractType || '').split(',').map(s => s.trim()).filter(Boolean);
  renderContractTypesForNature(natSel.value, parts);
  filterScopeCards(natSel.value);
  recalcProposalPF();
}

function launchProposalForClient(clientId, natureVal, contractType, specialist) {
  switchMktTab('view-create-proposal');
  const cliSel = document.getElementById('genClientId');
  if (cliSel) cliSel.value = clientId;
  const natSel = document.getElementById('genNature');
  if (natSel && natureVal) {
    natSel.value = natureVal;
    const parts = String(contractType || '').split(',').map(s => s.trim()).filter(Boolean);
    renderContractTypesForNature(natureVal, parts);
    filterScopeCards(natureVal);
  } else {
    onContractTypeChange(contractType);
  }
  const prepSel = document.getElementById('genPreparedBy');
  if (prepSel && specialist) {
    for (const opt of prepSel.options) {
      if (opt.value.toLowerCase() === String(specialist).toLowerCase() || opt.text.toLowerCase().includes(String(specialist).toLowerCase())) {
        prepSel.value = opt.value;
        break;
      }
    }
  }
}

let pmActiveNature = 'ALL';
let pmActiveYm = '';

function togglePmFollowupDrawer(forceState) {
  const drawer = document.getElementById('pmFollowupDrawer');
  const btn = document.getElementById('btnTogglePmFollowup');
  if (!drawer) return;
  const open = (typeof forceState === 'boolean') ? forceState : (drawer.style.display === 'none');
  drawer.style.display = open ? 'block' : 'none';
  if (btn) btn.textContent = open ? '✕ Close Follow-up Form' : '+ Log Follow-up';
}

function openFollowupForProposal(refNo, specialist, status) {
  togglePmFollowupDrawer(true);
  const refSel = document.getElementById('pmFuRefNo');
  if (refSel && refNo) refSel.value = refNo;
  const spSel = document.getElementById('pmFuAssignedTo');
  if (spSel && specialist) {
    for (const opt of spSel.options) {
      if (opt.value.toLowerCase() === String(specialist).toLowerCase() || opt.value.toLowerCase().includes(String(specialist).toLowerCase())) {
        spSel.value = opt.value;
        break;
      }
    }
  }
  const stSel = document.getElementById('pmFuStatus');
  if (stSel && status) {
    for (const opt of stSel.options) {
      if (opt.value === status) { stSel.value = status; break; }
    }
  }
  const rem = document.getElementById('pmFuRemarks');
  if (rem) { rem.value = ''; rem.focus(); }
  document.getElementById('pmFollowupDrawer')?.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
}

function applyMonitoringFilters() {
  const q = (document.getElementById('pmSearchInput')?.value || '').toLowerCase().trim();
  const stFilter = document.getElementById('monitoringStatusFilter')?.value || 'ALL';
  const yrFilter = document.getElementById('monitoringYearFilter')?.value || 'ALL';
  let visible = 0;

  document.querySelectorAll('#monitoringTable tbody tr').forEach(row => {
    const nat = row.getAttribute('data-nature') || '';
    const st  = row.getAttribute('data-status') || '';
    const yr  = row.getAttribute('data-year') || '';
    const ym  = row.getAttribute('data-ym') || '';
    const txt = row.textContent.toLowerCase();

    const okNat = (pmActiveNature === 'ALL' || nat.includes(pmActiveNature));
    const okSt  = (stFilter === 'ALL' || st.includes(stFilter));
    const okYr  = (yrFilter === 'ALL' || yr === yrFilter);
    const okYm  = (!pmActiveYm || ym === pmActiveYm);
    const okQ   = (!q || txt.includes(q));

    const show = okNat && okSt && okYr && okYm && okQ;
    row.style.display = show ? '' : 'none';
    if (show) visible++;
  });

  const cntEl = document.getElementById('pmVisibleCount');
  if (cntEl) cntEl.textContent = visible;

  // Also filter collapsible Follow-up Activity Log by the top search bar
  document.querySelectorAll('#pmFollowupLogTable tbody tr').forEach(row => {
    row.style.display = (!q || row.textContent.toLowerCase().includes(q)) ? '' : 'none';
  });
}

function resetMonitoringFilters() {
  pmActiveNature = 'ALL';
  pmActiveYm = '';
  const inp = document.getElementById('pmSearchInput');
  if (inp) inp.value = '';
  const stSel = document.getElementById('monitoringStatusFilter');
  if (stSel) stSel.value = 'ALL';
  const yrSel = document.getElementById('monitoringYearFilter');
  if (yrSel) yrSel.value = 'ALL';
  document.querySelectorAll('[data-pm-nature]').forEach(b => {
    b.classList.toggle('active', b.getAttribute('data-pm-nature') === 'ALL');
  });
  applyMonitoringFilters();
}

function filterMonitoringTable(natureSubstr, btnEl) {
  pmActiveNature = natureSubstr || 'ALL';
  pmActiveYm = '';
  if (btnEl && btnEl.parentElement) {
    btnEl.parentElement.querySelectorAll('.nature-pill-btn').forEach(b => b.classList.remove('active'));
    btnEl.classList.add('active');
  } else {
    document.querySelectorAll('[data-pm-nature]').forEach(b => {
      b.classList.toggle('active', b.getAttribute('data-pm-nature') === pmActiveNature);
    });
  }
  applyMonitoringFilters();
}

function filterProposalsByStatus(statusStr) {
  switchMktTab('view-proposal-monitoring');
  const stSel = document.getElementById('monitoringStatusFilter');
  if (stSel) {
    stSel.value = statusStr || 'ALL';
  }
  applyMonitoringFilters();
}

let apprActiveStatus = 'For Approval';

function filterApprovalTable(statusFilter, btnEl) {
  apprActiveStatus = statusFilter || 'ALL';
  if (btnEl && btnEl.parentElement) {
    btnEl.parentElement.querySelectorAll('.nature-pill-btn').forEach(b => b.classList.remove('active'));
    btnEl.classList.add('active');
  }
  applyApprovalFilters();
}

function applyApprovalFilters() {
  const q = (document.getElementById('apprSearchInput')?.value || '').toLowerCase().trim();
  const natF = document.getElementById('apprNatureFilter')?.value || 'ALL';
  let visible = 0;
  document.querySelectorAll('#approvalTable tbody tr').forEach(row => {
    const st = row.getAttribute('data-status') || '';
    const nat = row.getAttribute('data-nature') || '';
    const txt = row.textContent.toLowerCase();

    let okSt = true;
    if (apprActiveStatus === 'For Approval') {
      okSt = (st === 'For Approval');
    } else if (apprActiveStatus === 'Approved') {
      okSt = (st === 'Approved' || st === 'Sent' || st === 'For Follow-up');
    }
    const okNat = (natF === 'ALL' || nat.includes(natF));
    const okQ = (!q || txt.includes(q));
    const show = okSt && okNat && okQ;
    row.style.display = show ? '' : 'none';
    if (show) visible++;
  });
  const cntEl = document.getElementById('apprVisibleCount');
  if (cntEl) cntEl.textContent = visible;
}

// Initial filter for Approval Center to show the 5 pending proposals
if (document.getElementById('approvalTable')) {
  filterApprovalTable('For Approval', document.getElementById('btnApprPending'));
}

// Live Search Filter across active tables
const searchInput = document.getElementById('mktSearchInput');
if (searchInput) {
  searchInput.addEventListener('input', function() {
    const q = this.value.toLowerCase().trim();
    document.querySelectorAll('.searchable-table tbody tr').forEach(row => {
      row.style.display = row.innerText.toLowerCase().includes(q) ? '' : 'none';
    });
  });
}

function normalizeScopeFreq(raw) {
  const s = (raw || '').toLowerCase();
  if (s.includes('month')) return 'Monthly';
  if (s.includes('quarter')) return 'Quarterly';
  if (s.includes('semi')) return 'Semi-Annual';
  if (s.includes('annual') || s.includes('year')) return 'Annual';
  return 'One-Time';
}

function toggleScopeScheduleDays() {
  const f = (document.getElementById('sc_pf_freq') || {}).value || 'One-Time';
  const show = (f !== 'One-Time');
  ['scWrapBillDay', 'scWrapDueDay'].forEach(id => {
    const el = document.getElementById(id);
    if (el) el.style.display = show ? '' : 'none';
  });
}

// Add / Edit / Disable Proposal Scope Modals
function openAddScopeModal() {
  const modal = document.getElementById('scopeCrudModal');
  if (!modal) return;
  document.getElementById('scopeCrudTitle').textContent = '+ Add New Proposal Service / Scope';
  document.getElementById('scopeCrudSubmitBtn').textContent = 'Save New Service';
  document.getElementById('sc_orig_code').value = '';
  document.getElementById('sc_pf_code').value = '';
  document.getElementById('sc_pf_name').value = '';
  const natVal = document.getElementById('genNature')?.value || 'Tax Department (includes LOA and SEC)';
  document.getElementById('sc_pf_category').value = natVal;
  document.getElementById('sc_pf_sub_type').value = document.getElementById('genContractType')?.value || 'Tax Department Proposal';
  const prepVal = document.getElementById('genPreparedBy')?.value || '';
  if (prepVal) document.getElementById('sc_pf_specialist').value = prepVal;
  document.getElementById('sc_pf_rate').value = '10000';
  document.getElementById('sc_pf_freq').value = (natVal === 'Monthly') ? 'Monthly' : 'One-Time';
  document.getElementById('sc_pf_bill_day').value = '20';
  document.getElementById('sc_pf_due_day').value = '5';
  toggleScopeScheduleDays();
  document.getElementById('sc_pf_scope').value = '';
  modal.style.display = 'flex';
}

function openEditScopeModal(btn) {
  const modal = document.getElementById('scopeCrudModal');
  if (!modal || !btn) return;
  document.getElementById('scopeCrudTitle').textContent = 'Edit Proposal Service / Scope';
  document.getElementById('scopeCrudSubmitBtn').textContent = 'Update Service';
  document.getElementById('sc_orig_code').value = btn.getAttribute('data-code') || '';
  document.getElementById('sc_pf_code').value = btn.getAttribute('data-code') || '';
  document.getElementById('sc_pf_name').value = btn.getAttribute('data-name') || '';
  document.getElementById('sc_pf_category').value = btn.getAttribute('data-category') || 'Tax Department (includes LOA and SEC)';
  document.getElementById('sc_pf_sub_type').value = btn.getAttribute('data-subtype') || 'Tax Department Proposal';
  const sp = btn.getAttribute('data-specialist') || '';
  if (sp) document.getElementById('sc_pf_specialist').value = sp;
  document.getElementById('sc_pf_rate').value = btn.getAttribute('data-rate') || '0';
  document.getElementById('sc_pf_freq').value = normalizeScopeFreq(btn.getAttribute('data-freq'));
  document.getElementById('sc_pf_bill_day').value = btn.getAttribute('data-bill-day') || '20';
  document.getElementById('sc_pf_due_day').value = btn.getAttribute('data-due-day') || '5';
  toggleScopeScheduleDays();
  document.getElementById('sc_pf_scope').value = btn.getAttribute('data-scope') || '';
  modal.style.display = 'flex';
}

function closeScopeCrudModal() {
  const modal = document.getElementById('scopeCrudModal');
  if (modal) modal.style.display = 'none';
}

function openDisableScopeModal(btn) {
  const modal = document.getElementById('scopeDisableConfirmModal');
  if (!modal || !btn) return;
  const code = btn.getAttribute('data-code') || '';
  const name = btn.getAttribute('data-name') || code;
  const mode = btn.getAttribute('data-mode') || 'disable';
  const isDis = (mode === 'disable');

  document.getElementById('sd_pf_code').value = code;
  document.getElementById('sd_disable_mode').value = mode;
  document.getElementById('sd_title').textContent = isDis ? 'Confirm Disable Service' : 'Confirm Re-Enable Service';
  document.getElementById('sd_message').innerHTML = isDis
    ? `Are you sure you want to disable <b>${name}</b> (<code>${code}</code>)?<br><br><span style="color:#64748b;font-size:12.5px;">Disabled services will be hidden from active proposal selection and cannot be checked, but can be re-enabled anytime via <b>Show Disabled</b>.</span>`
    : `Are you sure you want to re-enable <b>${name}</b> (<code>${code}</code>) so it is available again in the Automated Proposal Generator?`;

  const confirmBtn = document.getElementById('sd_confirm_btn');
  confirmBtn.textContent = isDis ? 'Yes, Disable Service' : 'Yes, Re-Enable Service';
  confirmBtn.style.background = isDis ? '#dc2626' : '#16a34a';
  modal.style.display = 'flex';
}

function openMktSidebar() {
  document.getElementById('mktSidebar')?.classList.add('open');
  document.getElementById('mktSidebarBackdrop')?.classList.add('open');
}
function closeMktSidebar() {
  document.getElementById('mktSidebar')?.classList.remove('open');
  document.getElementById('mktSidebarBackdrop')?.classList.remove('open');
}
document.querySelectorAll('.mkt-nav-btn').forEach(btn => {
  btn.addEventListener('click', () => {
    if (window.innerWidth <= 1024) closeMktSidebar();
  });
});

function closeDisableScopeModal() {
  const modal = document.getElementById('scopeDisableConfirmModal');
  if (modal) modal.style.display = 'none';
}

// =========================================================================
// LIVE INTERACTIVE CHARTS (Chart.js): Nature Donut + Monthly Proposal Trend
// =========================================================================
const mktNatureData = <?= json_encode(array_values($metrics['nature_breakdown'] ?? [])) ?>;
const mktMonthlyData = <?= json_encode(array_values($metrics['monthly_trend'] ?? [])) ?>;
const mktAllProposals = <?= json_encode(array_values(array_map(function($p) {
    return [
        'ref_no'      => (string)($p['ref_no'] ?? ''),
        'created_at'  => (string)($p['created_at'] ?? ''),
        'status'      => (string)($p['status'] ?? ''),
        'nature'      => (string)($p['nature'] ?? ''),
        'prepared_by' => (string)($p['prepared_by'] ?? ''),
        'final_pf'    => (float)($p['final_pf'] ?? 0),
    ];
}, $store['proposals'] ?? []))) ?>;
const mktCurrentYear = <?= json_encode((string)($metrics['trend_year'] ?? date('Y'))) ?>;
const mktCurrentMonth = <?= json_encode(date('M')) ?>;
let mktBarChart = null;
let mktTrendMode = 'count';

function classifyDealBucket(statusRaw) {
  const s = String(statusRaw || '').toLowerCase();
  if (s.includes('engaged') || s.includes('turned over') || s.includes('onboarding') || s.includes('won')) {
    return 'engaged';
  }
  if (s.includes('declined') || s.includes('closed') || s.includes('lost') || s.includes('cancelled') || s.includes('rejected')) {
    return 'closed';
  }
  return 'pending';
}

function initTrendFilterDropdowns() {
  const yrSel = document.getElementById('trendFilterYear');
  const natSel = document.getElementById('trendFilterNature');
  const spSel = document.getElementById('trendFilterSpecialist');
  if (!yrSel || !natSel || !spSel) return;

  const years = new Set([mktCurrentYear]);
  const natures = new Set();
  const specs = new Set();
  mktAllProposals.forEach(p => {
    if (p.created_at && p.created_at.length >= 4) years.add(p.created_at.slice(0, 4));
    if (p.nature) natures.add(p.nature);
    if (p.prepared_by) specs.add(p.prepared_by);
  });

  [...years].sort().reverse().forEach(y => {
    const opt = document.createElement('option');
    opt.value = y;
    opt.textContent = y;
    if (y === mktCurrentYear) opt.selected = true;
    yrSel.appendChild(opt);
  });
  [...natures].sort().forEach(n => {
    const opt = document.createElement('option');
    opt.value = n;
    opt.textContent = n;
    natSel.appendChild(opt);
  });
  [...specs].sort().forEach(s => {
    const opt = document.createElement('option');
    opt.value = s;
    opt.textContent = s;
    spSel.appendChild(opt);
  });
}

function jumpFilterByNature(natureKey) {
  switchMktTab('view-proposal-monitoring');
  filterMonitoringTable(natureKey || 'ALL');
}

function jumpFilterByMonth(ymStr) {
  switchMktTab('view-proposal-monitoring');
  pmActiveYm = ymStr || '';
  applyMonitoringFilters();
}

function filterMonitoringYear(yr) {
  const yrSel = document.getElementById('monitoringYearFilter');
  if (yrSel) yrSel.value = yr || 'ALL';
  applyMonitoringFilters();
}

function setTrendMetric(mode) {
  mktTrendMode = mode;
  document.getElementById('btnTrendCount')?.classList.toggle('active', mode === 'count');
  document.getElementById('btnTrendValue')?.classList.toggle('active', mode === 'value');
  renderMonthlyTrendChart();
}

function renderNatureDonutChart() {
  const ctx = document.getElementById('natureDonutChart');
  if (!ctx || typeof Chart === 'undefined') return;
  const labels = mktNatureData.map(d => d.name);
  const counts = mktNatureData.map(d => Number(d.count || 0));
  const colors = mktNatureData.map(d => d.color || '#3b82f6');
  const total = counts.reduce((a, b) => a + b, 0);

  new Chart(ctx, {
    type: 'doughnut',
    data: {
      labels: total > 0 ? labels : ['No Proposals Yet'],
      datasets: [{
        data: total > 0 ? counts : [1],
        backgroundColor: total > 0 ? colors : ['#e2e8f0'],
        borderWidth: 2,
        borderColor: '#ffffff',
        hoverOffset: 6
      }]
    },
    options: {
      responsive: true,
      maintainAspectRatio: true,
      cutout: '66%',
      plugins: {
        legend: { display: false },
        tooltip: {
          enabled: total > 0,
          callbacks: {
            label: function(context) {
              const item = mktNatureData[context.dataIndex];
              if (!item) return '';
              const pfStr = '₱' + Number(item.sum_pf || 0).toLocaleString('en-US');
              return `${item.name}: ${item.count} (${item.pct}%) — ${pfStr}`;
            }
          }
        }
      },
      onClick: function(evt, elements) {
        if (total > 0 && elements.length > 0) {
          const idx = elements[0].index;
          const item = mktNatureData[idx];
          if (item && item.key) jumpFilterByNature(item.key);
        }
      }
    }
  });
}

function renderMonthlyTrendChart() {
  const ctx = document.getElementById('monthlyTrendChart');
  if (!ctx || typeof Chart === 'undefined') return;
  if (mktBarChart) mktBarChart.destroy();

  const selYear = document.getElementById('trendFilterYear')?.value || mktCurrentYear;
  const selNat  = document.getElementById('trendFilterNature')?.value || 'ALL';
  const selSpec = document.getElementById('trendFilterSpecialist')?.value || 'ALL';
  const showEng = document.getElementById('chkTrendEngaged')?.checked ?? true;
  const showPen = document.getElementById('chkTrendPending')?.checked ?? true;
  const showClo = document.getElementById('chkTrendClosed')?.checked ?? true;
  const showLine = document.getElementById('chkTrendLine')?.checked ?? true;

  const monthNames = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
  const buckets = monthNames.map((lbl, idx) => ({
    label: lbl,
    ym: (selYear !== 'ALL' ? selYear : mktCurrentYear) + '-' + String(idx + 1).padStart(2, '0'),
    engaged: { count: 0, value: 0 },
    pending: { count: 0, value: 0 },
    closed:  { count: 0, value: 0 }
  }));

  let totEngC = 0, totEngV = 0, totPenC = 0, totPenV = 0, totCloC = 0, totCloV = 0;

  mktAllProposals.forEach(p => {
    const dt = String(p.created_at || '');
    const yr = dt.length >= 4 ? dt.slice(0, 4) : '';
    const mo = dt.length >= 7 ? parseInt(dt.slice(5, 7), 10) : 0;
    if (selYear !== 'ALL' && yr !== selYear) return;
    if (selNat !== 'ALL' && p.nature !== selNat) return;
    if (selSpec !== 'ALL' && p.prepared_by !== selSpec) return;

    const bKey = classifyDealBucket(p.status);
    const pf = Number(p.final_pf || 0);
    if (bKey === 'engaged') { totEngC++; totEngV += pf; }
    else if (bKey === 'closed') { totCloC++; totCloV += pf; }
    else { totPenC++; totPenV += pf; }

    if (mo >= 1 && mo <= 12) {
      buckets[mo - 1][bKey].count += 1;
      buckets[mo - 1][bKey].value += pf;
    }
  });

  const fmtVal = (c, v) => mktTrendMode === 'value' ? ('₱' + Math.round(v).toLocaleString('en-US')) : (c + ' deal' + (c === 1 ? '' : 's'));
  const elEng = document.getElementById('sumEngagedVal');
  const elPen = document.getElementById('sumPendingVal');
  const elClo = document.getElementById('sumClosedVal');
  const elConv = document.getElementById('sumConvRate');
  if (elEng) elEng.textContent = fmtVal(totEngC, totEngV);
  if (elPen) elPen.textContent = fmtVal(totPenC, totPenV);
  if (elClo) elClo.textContent = fmtVal(totCloC, totCloV);
  const totAll = totEngC + totPenC + totCloC;
  if (elConv) elConv.textContent = (totAll > 0 ? Math.round((totEngC / totAll) * 100) : 0) + '%';

  const datasets = [];
  if (showEng) {
    datasets.push({
      label: 'Engaged',
      data: buckets.map(b => mktTrendMode === 'value' ? b.engaged.value : b.engaged.count),
      backgroundColor: '#10b981',
      borderRadius: 4,
      maxBarThickness: 18
    });
  }
  if (showPen) {
    datasets.push({
      label: 'Pending',
      data: buckets.map(b => mktTrendMode === 'value' ? b.pending.value : b.pending.count),
      backgroundColor: '#3b82f6',
      borderRadius: 4,
      maxBarThickness: 18
    });
  }
  if (showClo) {
    datasets.push({
      type: 'bar',
      label: 'Closed',
      data: buckets.map(b => mktTrendMode === 'value' ? b.closed.value : b.closed.count),
      backgroundColor: '#ef4444',
      borderRadius: 4,
      maxBarThickness: 18,
      order: 2
    });
  }
  if (showLine) {
    datasets.push({
      type: 'line',
      label: 'Trendline (Total)',
      data: buckets.map(b => {
        let sum = 0;
        if (showEng) sum += (mktTrendMode === 'value' ? b.engaged.value : b.engaged.count);
        if (showPen) sum += (mktTrendMode === 'value' ? b.pending.value : b.pending.count);
        if (showClo) sum += (mktTrendMode === 'value' ? b.closed.value : b.closed.count);
        return sum;
      }),
      borderColor: '#0f172a',
      backgroundColor: 'rgba(15, 23, 42, 0.08)',
      borderWidth: 2.2,
      borderDash: [5, 4],
      pointRadius: 3.5,
      pointBackgroundColor: '#0f172a',
      tension: 0.35,
      fill: false,
      order: 1
    });
  }

  mktBarChart = new Chart(ctx, {
    type: 'bar',
    data: {
      labels: monthNames,
      datasets: datasets
    },
    options: {
      responsive: true,
      maintainAspectRatio: false,
      scales: {
        y: {
          beginAtZero: true,
          ticks: {
            precision: 0,
            font: { size: 10 },
            callback: function(v) {
              return mktTrendMode === 'value' ? '₱' + Number(v).toLocaleString('en-US') : v;
            }
          },
          grid: { color: '#f1f5f9' }
        },
        x: {
          ticks: { font: { size: 10, weight: 'bold' } },
          grid: { display: false }
        }
      },
      plugins: {
        legend: { display: true, position: 'bottom', labels: { boxWidth: 10, font: { size: 10.5 } } },
        tooltip: {
          callbacks: {
            label: function(context) {
              const m = buckets[context.dataIndex];
              if (!m) return '';
              if (context.dataset.type === 'line') {
                const v = Number(context.raw || 0);
                return mktTrendMode === 'value'
                  ? `Trendline Total: ₱${Math.round(v).toLocaleString('en-US')}`
                  : `Trendline Total: ${v} deal(s)`;
              }
              const key = context.dataset.label.toLowerCase();
              const cell = m[key] || { count: 0, value: 0 };
              const pfStr = '₱' + Number(cell.value || 0).toLocaleString('en-US');
              return `${context.dataset.label}: ${cell.count} deal(s) — ${pfStr}`;
            }
          }
        }
      },
      onClick: function(evt, elements) {
        if (elements.length > 0 && selYear !== 'ALL') {
          const m = buckets[elements[0].index];
          if (m && m.ym) jumpFilterByMonth(m.ym);
        }
      }
    }
  });
}

// Dashboard Global Filters, Named Saved Presets & Section Visibility Options
const MKT_DASH_PREFS_KEY = 'kmc_mkt_dash_prefs_v2_' + <?= json_encode((string)($me['email'] ?? 'default')) ?>;
const MKT_DASH_PRESETS_KEY = 'kmc_mkt_dash_presets_v1_' + <?= json_encode((string)($me['email'] ?? 'default')) ?>;

function initGlobalDashFilterDropdowns() {
  const gYr = document.getElementById('dashGlobalYear');
  const gNat = document.getElementById('dashGlobalNature');
  const gSpec = document.getElementById('dashGlobalSpecialist');
  if (!gYr || !gNat || !gSpec) return;

  const years = new Set([mktCurrentYear]);
  const natures = new Set();
  const specs = new Set();
  mktAllProposals.forEach(p => {
    if (p.created_at && p.created_at.length >= 4) years.add(p.created_at.slice(0, 4));
    if (p.nature) natures.add(p.nature);
    if (p.prepared_by) specs.add(p.prepared_by);
  });

  [...years].sort().reverse().forEach(y => {
    const o = document.createElement('option'); o.value = y; o.textContent = y; gYr.appendChild(o);
  });
  [...natures].sort().forEach(n => {
    const o = document.createElement('option'); o.value = n; o.textContent = n; gNat.appendChild(o);
  });
  [...specs].sort().forEach(s => {
    const o = document.createElement('option'); o.value = s; o.textContent = s; gSpec.appendChild(o);
  });
}

function applyGlobalDashboardFilters() {
  const gYr = document.getElementById('dashGlobalYear')?.value || 'ALL';
  const gMo = document.getElementById('dashGlobalMonth')?.value || 'ALL';
  const gNat = document.getElementById('dashGlobalNature')?.value || 'ALL';
  const gSpec = document.getElementById('dashGlobalSpecialist')?.value || 'ALL';

  // Sync Trend Analytics dropdowns with global filters
  const tYr = document.getElementById('trendFilterYear');
  const tNat = document.getElementById('trendFilterNature');
  const tSpec = document.getElementById('trendFilterSpecialist');
  if (tYr) tYr.value = gYr;
  if (tNat) tNat.value = gNat;
  if (tSpec) tSpec.value = gSpec;

  let total = 0, forApp = 0, sent = 0, engaged = 0, totalVal = 0;
  let pDraft = 0, pApp = 0, pSent = 0, pFollow = 0, pEng = 0, pDec = 0;

  mktAllProposals.forEach(p => {
    const dt = String(p.created_at || '');
    const yr = dt.length >= 4 ? dt.slice(0, 4) : '';
    const mo = dt.length >= 7 ? dt.slice(5, 7) : '';
    if (gYr !== 'ALL' && yr !== gYr) return;
    if (gMo !== 'ALL' && mo !== gMo) return;
    if (gNat !== 'ALL' && p.nature !== gNat) return;
    if (gSpec !== 'ALL' && p.prepared_by !== gSpec) return;

    total++;
    totalVal += Number(p.final_pf || 0);
    const s = String(p.status || '').toLowerCase();
    if (s.includes('engaged') || s.includes('turned over') || s.includes('onboarding') || s.includes('won')) {
      engaged++; pEng++;
    } else if (s.includes('declined') || s.includes('closed') || s.includes('lost') || s.includes('cancelled')) {
      pDec++;
    } else if (s.includes('follow')) {
      pFollow++; sent++;
    } else if (s.includes('sent') || s.includes('approved')) {
      pSent++; sent++;
    } else if (s.includes('pending') || s.includes('approval') || s.includes('for approval')) {
      forApp++; pApp++;
    } else {
      pDraft++;
    }
  });

  const setTxt = (id, v) => { const el = document.getElementById(id); if (el) el.textContent = v; };
  setTxt('kpiValTotal', total.toLocaleString('en-US'));
  setTxt('kpiValApproval', forApp.toLocaleString('en-US'));
  setTxt('kpiValSent', sent.toLocaleString('en-US'));
  setTxt('kpiValEngaged', engaged.toLocaleString('en-US'));
  setTxt('kpiSubConv', (total > 0 ? ((engaged / total) * 100).toFixed(1) : '0.0') + '% conversion rate');
  setTxt('kpiValQuotation', '₱' + Math.round(totalVal).toLocaleString('en-US'));
  setTxt('pipeNumDraft', String(pDraft));
  setTxt('pipeNumApproval', String(pApp));
  setTxt('pipeNumSent', String(pSent));
  setTxt('pipeNumFollowup', String(pFollow));
  setTxt('pipeNumEngaged', String(pEng));
  setTxt('pipeNumDeclined', String(pDec));

  renderMonthlyTrendChart();
}

function captureCurrentDashState() {
  const state = {
    sections: {},
    gYear: document.getElementById('dashGlobalYear')?.value || 'ALL',
    gMonth: document.getElementById('dashGlobalMonth')?.value || 'ALL',
    gNature: document.getElementById('dashGlobalNature')?.value || 'ALL',
    gSpec: document.getElementById('dashGlobalSpecialist')?.value || 'ALL',
    year: document.getElementById('trendFilterYear')?.value || mktCurrentYear,
    nature: document.getElementById('trendFilterNature')?.value || 'ALL',
    specialist: document.getElementById('trendFilterSpecialist')?.value || 'ALL',
    engaged: document.getElementById('chkTrendEngaged')?.checked ?? true,
    pending: document.getElementById('chkTrendPending')?.checked ?? true,
    closed: document.getElementById('chkTrendClosed')?.checked ?? true,
    trendline: document.getElementById('chkTrendLine')?.checked ?? true,
    metric: mktTrendMode
  };
  document.querySelectorAll('.dash-sec-toggle').forEach(cb => { state.sections[cb.dataset.sec] = cb.checked; });
  return state;
}

function applyDashStateObject(prefs) {
  if (!prefs) return;
  if (prefs.sections) {
    document.querySelectorAll('.dash-sec-toggle').forEach(cb => {
      if (cb.dataset.sec in prefs.sections) cb.checked = !!prefs.sections[cb.dataset.sec];
    });
  }
  const setVal = (id, val) => { const el = document.getElementById(id); if (el && val !== undefined) el.value = val; };
  const setChk = (id, val) => { const el = document.getElementById(id); if (el && val !== undefined) el.checked = !!val; };
  setVal('dashGlobalYear', prefs.gYear ?? 'ALL');
  setVal('dashGlobalMonth', prefs.gMonth ?? 'ALL');
  setVal('dashGlobalNature', prefs.gNature ?? 'ALL');
  setVal('dashGlobalSpecialist', prefs.gSpec ?? 'ALL');
  setVal('trendFilterYear', prefs.year);
  setVal('trendFilterNature', prefs.nature);
  setVal('trendFilterSpecialist', prefs.specialist);
  setChk('chkTrendEngaged', prefs.engaged);
  setChk('chkTrendPending', prefs.pending);
  setChk('chkTrendClosed', prefs.closed);
  setChk('chkTrendLine', prefs.trendline);
  if (prefs.metric === 'value' || prefs.metric === 'count') {
    mktTrendMode = prefs.metric;
    document.getElementById('btnTrendCount')?.classList.toggle('active', mktTrendMode === 'count');
    document.getElementById('btnTrendValue')?.classList.toggle('active', mktTrendMode === 'value');
  }
  applyDashboardPrefs();
  applyGlobalDashboardFilters();
}

function showSavedBadge(text) {
  const badge = document.getElementById('dashPrefsSavedBadge');
  if (badge) {
    badge.textContent = text || '✓ Saved';
    badge.style.display = 'inline-block';
    setTimeout(() => { badge.style.display = 'none'; }, 2400);
  }
}

function refreshDashPresetDropdown(selectedName = '') {
  const sel = document.getElementById('dashPresetSelect');
  if (!sel) return;
  sel.innerHTML = '<option value="">Saved Filter Views...</option>';
  try {
    const map = JSON.parse(localStorage.getItem(MKT_DASH_PRESETS_KEY) || '{}');
    Object.keys(map).sort().forEach(name => {
      const o = document.createElement('option');
      o.value = name;
      o.textContent = '★ ' + name;
      if (name === selectedName) o.selected = true;
      sel.appendChild(o);
    });
  } catch (e) {}
}

function saveNamedDashPreset() {
  const name = prompt('Enter a name for this saved Dashboard filter view (e.g., "2026 Engaged Only"):');
  if (!name || !name.trim()) return;
  const clean = name.trim();
  try {
    const map = JSON.parse(localStorage.getItem(MKT_DASH_PRESETS_KEY) || '{}');
    map[clean] = captureCurrentDashState();
    localStorage.setItem(MKT_DASH_PRESETS_KEY, JSON.stringify(map));
    refreshDashPresetDropdown(clean);
    showSavedBadge('✓ Preset "' + clean + '" Saved');
  } catch (e) {}
}

function loadNamedDashPreset(name) {
  if (!name) return;
  try {
    const map = JSON.parse(localStorage.getItem(MKT_DASH_PRESETS_KEY) || '{}');
    if (map[name]) {
      applyDashStateObject(map[name]);
      showSavedBadge('✓ Loaded "' + name + '"');
    }
  } catch (e) {}
}

function deleteNamedDashPreset() {
  const sel = document.getElementById('dashPresetSelect');
  const name = sel?.value || '';
  if (!name) { alert('Select a saved preset from the dropdown first.'); return; }
  if (!confirm('Delete saved filter view "' + name + '"?')) return;
  try {
    const map = JSON.parse(localStorage.getItem(MKT_DASH_PRESETS_KEY) || '{}');
    delete map[name];
    localStorage.setItem(MKT_DASH_PRESETS_KEY, JSON.stringify(map));
    refreshDashPresetDropdown('');
    showSavedBadge('Preset Deleted');
  } catch (e) {}
}

function applyDashboardPrefs() {
  const secState = { kpi: true, nature: true, pipeline: true, trend: true, bottom: true };
  document.querySelectorAll('.dash-sec-toggle').forEach(cb => {
    secState[cb.dataset.sec] = cb.checked;
  });
  const elKpi = document.getElementById('dashSecKpi');
  const elNat = document.getElementById('dashSecNature');
  const elTrend = document.getElementById('dashSecTrend');
  const elPipe = elTrend?.previousElementSibling;
  const elBot = document.getElementById('dashSecBottom');
  const elMid = document.getElementById('dashSecMid');

  if (elKpi) elKpi.style.display = secState.kpi ? '' : 'none';
  if (elNat) elNat.style.display = secState.nature ? '' : 'none';
  if (elPipe) elPipe.style.display = secState.pipeline ? '' : 'none';
  if (elTrend) elTrend.style.display = secState.trend ? '' : 'none';
  if (elBot) elBot.style.display = secState.bottom ? '' : 'none';
  if (elMid) {
    const anyMid = secState.nature || secState.pipeline || secState.trend;
    elMid.style.display = anyMid ? '' : 'none';
    elMid.style.gridTemplateColumns = (!secState.nature && (secState.pipeline || secState.trend)) ? '1fr' : '';
  }
}

function saveDashboardPrefs() {
  try { localStorage.setItem(MKT_DASH_PREFS_KEY, JSON.stringify(captureCurrentDashState())); } catch (e) {}
  showSavedBadge('✓ Default Saved');
}

function loadDashboardPrefs() {
  try {
    const raw = localStorage.getItem(MKT_DASH_PREFS_KEY);
    if (!raw) return;
    applyDashStateObject(JSON.parse(raw));
  } catch (e) {}
}

function resetDashboardPrefs() {
  try { localStorage.removeItem(MKT_DASH_PREFS_KEY); } catch (e) {}
  document.querySelectorAll('.dash-sec-toggle').forEach(cb => { cb.checked = true; });
  const setVal = (id, val) => { const el = document.getElementById(id); if (el) el.value = val; };
  const setChk = (id, val) => { const el = document.getElementById(id); if (el) el.checked = val; };
  setVal('dashGlobalYear', 'ALL');
  setVal('dashGlobalMonth', 'ALL');
  setVal('dashGlobalNature', 'ALL');
  setVal('dashGlobalSpecialist', 'ALL');
  setVal('dashPresetSelect', '');
  setVal('trendFilterYear', mktCurrentYear);
  setVal('trendFilterNature', 'ALL');
  setVal('trendFilterSpecialist', 'ALL');
  setChk('chkTrendEngaged', true);
  setChk('chkTrendPending', true);
  setChk('chkTrendClosed', true);
  setChk('chkTrendLine', true);
  mktTrendMode = 'count';
  document.getElementById('btnTrendCount')?.classList.add('active');
  document.getElementById('btnTrendValue')?.classList.remove('active');
  applyDashboardPrefs();
  applyGlobalDashboardFilters();
}

initGlobalDashFilterDropdowns();
initTrendFilterDropdowns();
refreshDashPresetDropdown();
loadDashboardPrefs();
applyDashboardPrefs();
renderNatureDonutChart();
renderMonthlyTrendChart();
</script>

<!-- Modal: Add / Edit Proposal Service / Scope -->
<div id="scopeCrudModal" style="display:none;position:fixed;inset:0;background:rgba(15,23,42,0.58);z-index:9999;align-items:center;justify-content:center;padding:16px;">
  <div style="background:#fff;border-radius:14px;max-width:600px;width:100%;box-shadow:0 20px 50px rgba(15,23,42,0.28);overflow:hidden;">
    <div style="background:#0d1e3a;color:#fff;padding:16px 20px;display:flex;justify-content:space-between;align-items:center;">
      <h3 id="scopeCrudTitle" style="margin:0;font-size:16px;font-weight:800;">+ Add New Proposal Service / Scope</h3>
      <button type="button" onclick="closeScopeCrudModal()" style="background:none;border:none;color:#cbd5e1;font-size:22px;cursor:pointer;line-height:1;">&times;</button>
    </div>
    <form method="post" style="padding:18px 20px;">
      <input type="hidden" name="mkt_action" value="save_proposal_scope">
      <input type="hidden" name="return_tab" value="view-create-proposal">
      <input type="hidden" name="orig_code" id="sc_orig_code" value="">

      <div class="form-grid" style="grid-template-columns:1fr 1fr;gap:12px;">
        <div class="f-group">
          <label>Service Code <small style="color:#64748b;">(auto if blank)</small></label>
          <input type="text" name="pf_code" id="sc_pf_code" placeholder="e.g. PF-TAX-099">
        </div>
        <div class="f-group">
          <label>Standard Professional Fee (&#8369;) *</label>
          <input type="number" step="0.01" min="0" name="pf_rate" id="sc_pf_rate" required value="10000">
        </div>
        <div class="f-group" style="grid-column:1 / -1;">
          <label>Service / Scope Title *</label>
          <input type="text" name="pf_name" id="sc_pf_name" required placeholder="e.g. BIR LOA Settlement &amp; Reconciliation">
        </div>
        <div class="f-group">
          <label>Nature of Proposal *</label>
          <select name="pf_category" id="sc_pf_category" required>
            <option value="Audit">Audit</option>
            <option value="Tax Department (includes LOA and SEC)">Tax Department (includes LOA and SEC)</option>
            <option value="Monthly">Monthly</option>
          </select>
        </div>
        <div class="f-group">
          <label>Contract / Proposal Type *</label>
          <select name="pf_sub_type" id="sc_pf_sub_type" required>
            <option value="Audit Contract">Audit Contract</option>
            <option value="Tax Department Proposal">Tax Department Proposal</option>
            <option value="SEC Proposal">SEC Proposal</option>
            <option value="Monthly Retainers Contract">Monthly Retainers Contract</option>
          </select>
        </div>
        <div class="f-group">
          <label>Default Specialist</label>
          <select name="pf_specialist" id="sc_pf_specialist">
            <?php foreach ($mktAccessStaff as $hs): ?>
              <option value="<?= htmlspecialchars($hs['full_name']) ?>"><?= htmlspecialchars($hs['full_name']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="f-group">
          <label>Billing Frequency *</label>
          <select name="pf_freq" id="sc_pf_freq" onchange="toggleScopeScheduleDays()" required>
            <option value="One-Time">One-Time</option>
            <option value="Monthly">Monthly (Retainer)</option>
            <option value="Quarterly">Quarterly</option>
            <option value="Semi-Annual">Semi-Annual</option>
            <option value="Annual">Annual</option>
          </select>
        </div>
        <div class="f-group" id="scWrapBillDay" style="display:none;">
          <label>Billing Day of Month</label>
          <select name="pf_bill_day" id="sc_pf_bill_day">
            <?php for ($d = 1; $d <= 28; $d++): ?>
              <option value="<?= $d ?>" <?= $d === 20 ? 'selected' : '' ?>>Every <?= $d ?><?= $d === 1 ? 'st' : ($d === 2 ? 'nd' : ($d === 3 ? 'rd' : 'th')) ?> of month</option>
            <?php endfor; ?>
          </select>
        </div>
        <div class="f-group" id="scWrapDueDay" style="display:none;">
          <label>Payment Due Day (Next Month)</label>
          <select name="pf_due_day" id="sc_pf_due_day">
            <?php for ($d = 1; $d <= 28; $d++): ?>
              <option value="<?= $d ?>" <?= $d === 5 ? 'selected' : '' ?>>Every <?= $d ?><?= $d === 1 ? 'st' : ($d === 2 ? 'nd' : ($d === 3 ? 'rd' : 'th')) ?> of next month</option>
            <?php endfor; ?>
          </select>
        </div>
        <div class="f-group" style="grid-column:1 / -1;">
          <label>Scope of Work Description</label>
          <textarea name="pf_scope" id="sc_pf_scope" rows="3" placeholder="Detailed scope of work included in this proposal service..."></textarea>
        </div>
      </div>

      <div style="display:flex;justify-content:flex-end;gap:10px;margin-top:16px;padding-top:12px;border-top:1px solid #e2e8f0;">
        <button type="button" onclick="closeScopeCrudModal()" style="padding:8px 16px;border-radius:7px;border:1px solid #cbd5e1;background:#f8fafc;color:#334155;font-weight:700;cursor:pointer;">Cancel</button>
        <button type="submit" class="btn" id="scopeCrudSubmitBtn" style="padding:8px 18px;">Save Service</button>
      </div>
    </form>
  </div>
</div>

<!-- Modal: Confirmation to Disable / Re-Enable Proposal Service -->
<div id="scopeDisableConfirmModal" style="display:none;position:fixed;inset:0;background:rgba(15,23,42,0.58);z-index:9999;align-items:center;justify-content:center;padding:16px;">
  <div style="background:#fff;border-radius:14px;max-width:440px;width:100%;box-shadow:0 20px 50px rgba(15,23,42,0.28);overflow:hidden;">
    <div style="background:#7f1d1d;color:#fff;padding:15px 20px;display:flex;justify-content:space-between;align-items:center;">
      <h3 id="sd_title" style="margin:0;font-size:15.5px;font-weight:800;">Confirm Disable Service</h3>
      <button type="button" onclick="closeDisableScopeModal()" style="background:none;border:none;color:#fecaca;font-size:22px;cursor:pointer;line-height:1;">&times;</button>
    </div>
    <form method="post" style="padding:18px 20px;">
      <input type="hidden" name="mkt_action" value="toggle_disable_proposal_scope">
      <input type="hidden" name="return_tab" value="view-create-proposal">
      <input type="hidden" name="pf_code" id="sd_pf_code" value="">
      <input type="hidden" name="disable_mode" id="sd_disable_mode" value="disable">

      <div id="sd_message" style="font-size:13.5px;color:#0f172a;line-height:1.55;margin-bottom:18px;"></div>

      <div style="display:flex;justify-content:flex-end;gap:10px;padding-top:12px;border-top:1px solid #e2e8f0;">
        <button type="button" onclick="closeDisableScopeModal()" style="padding:8px 16px;border-radius:7px;border:1px solid #cbd5e1;background:#f8fafc;color:#334155;font-weight:700;cursor:pointer;">Cancel</button>
        <button type="submit" id="sd_confirm_btn" style="padding:8px 18px;border-radius:7px;border:none;background:#dc2626;color:#fff;font-weight:800;cursor:pointer;">Yes, Disable Service</button>
      </div>
    </form>
  </div>
</div>

<script>
// MKT-G4: Pre-fill Proposal Generator form when selecting an existing proposal to edit
const KMC_PROPOSALS_MAP = <?= json_encode(array_values(array_map(function($p) {
    return [
        'ref_no'        => (string)($p['ref_no'] ?? ''),
        'client_id'     => (string)($p['client_id'] ?? ''),
        'client_name'   => (string)($p['client_name'] ?? ''),
        'nature'        => (string)($p['nature'] ?? ''),
        'contract_type' => (string)($p['contract_type'] ?? ''),
        'prepared_by'   => (string)($p['prepared_by'] ?? ''),
        'service_codes' => is_array($p['service_codes'] ?? null) ? array_values($p['service_codes']) : [],
        'standard_pf'   => (float)($p['standard_pf'] ?? 0),
        'final_pf'      => (float)($p['final_pf'] ?? 0),
        'is_negotiated' => !empty($p['is_negotiated']),
    ];
}, $store['proposals'] ?? [])), JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE) ?: '[]' ?>;

window.prefillProposalForEdit = function(refNo) {
  const rec = KMC_PROPOSALS_MAP.find(p => p.ref_no === refNo);
  const negEl = document.getElementById('genNegotiatedPf');
  const chks = document.querySelectorAll('.pf-service-chk');
  if (!rec) {
    chks.forEach(c => { c.checked = false; });
    if (negEl) negEl.value = '';
    if (typeof recalcProposalPF === 'function') recalcProposalPF();
    return;
  }
  const cidEl = document.getElementById('genClientId');
  if (cidEl) {
    if (rec.client_id) {
      cidEl.value = rec.client_id;
    }
    if (!cidEl.value && rec.client_name) {
      for (const opt of cidEl.options) {
        if (opt.text.toLowerCase().includes(rec.client_name.toLowerCase())) {
          cidEl.value = opt.value;
          break;
        }
      }
    }
  }
  const natEl = document.getElementById('genNature') || document.querySelector('select[name="nature"]');
  if (natEl && rec.nature) natEl.value = rec.nature;
  if (typeof renderContractTypesForNature === 'function') {
    const parts = String(rec.contract_type || '').split(',').map(s => s.trim()).filter(Boolean);
    renderContractTypesForNature((natEl && natEl.value) || rec.nature || 'Tax Department (includes LOA and SEC)', parts);
  }
  const spEl = document.getElementById('genPreparedBy') || document.querySelector('select[name="prepared_by"]');
  if (spEl && rec.prepared_by) spEl.value = rec.prepared_by;

  const codeSet = new Set(rec.service_codes || []);
  chks.forEach(c => {
    if (!c.disabled) c.checked = codeSet.has(c.value);
  });
  if (negEl) {
    negEl.value = (rec.is_negotiated || rec.final_pf !== rec.standard_pf) ? rec.final_pf : '';
  }
  if (typeof recalcProposalPF === 'function') recalcProposalPF();
};

<?php
  $savedEmailCfg = is_array($store['email_settings'] ?? null) ? $store['email_settings'] : [];
  $defFromName   = trim((string)($savedEmailCfg['from_name'] ?? 'K.M. Castillo Tax and Accounting Services')) ?: 'K.M. Castillo Tax and Accounting Services';
  $defCc         = trim((string)($savedEmailCfg['default_cc'] ?? ''));
  $defSubjTpl    = trim((string)($savedEmailCfg['default_subject'] ?? 'Official Engagement Proposal ({ref_no}) - {client_name}')) ?: 'Official Engagement Proposal ({ref_no}) - {client_name}';
  $defMsgTpl     = trim((string)($savedEmailCfg['default_message'] ?? ''));
  if ($defMsgTpl === '') {
      $defMsgTpl = "Thank you for your interest in partnering with K.M. Castillo Tax and Accounting Services.\n\n"
                 . "Please review our approved Engagement Proposal ({ref_no}) for {scope} using the link below. "
                 . "Should everything be in order, kindly reply with your confirmation or signed conforme so we can proceed with billing and onboarding.\n\n"
                 . "Please let us know if you have any questions or would like to schedule a quick call to discuss the scope and timeline.";
  }
?>
const PROPOSAL_EMAIL_DEFAULTS = <?= json_encode([
  'from_name'       => $defFromName,
  'default_cc'      => $defCc,
  'default_subject' => $defSubjTpl,
  'default_message' => $defMsgTpl,
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;

function applyEmailTpl(tpl, vars) {
  return String(tpl || '')
    .replace(/\{ref_no\}/gi, vars.ref || '')
    .replace(/\{client_name\}/gi, vars.client || '')
    .replace(/\{scope\}/gi, vars.scope || 'your requested services')
    .replace(/\{pf\}/gi, vars.pf || '0.00');
}

function openSendProposalEmailModal(btn) {
  const modal = document.getElementById('sendProposalEmailModal');
  if (!modal || !btn) return;
  const ref    = btn.getAttribute('data-ref') || '';
  const client = btn.getAttribute('data-client') || '';
  const email  = btn.getAttribute('data-email') || '';
  const scope  = btn.getAttribute('data-scope') || '';
  const pf     = btn.getAttribute('data-pf') || '0.00';
  const vars   = { ref, client, scope, pf };

  document.getElementById('spe_ref_no').value = ref;
  document.getElementById('spe_summary').textContent = ref + ' — ' + client + ' (₱' + pf + ')';
  document.getElementById('spe_scope_preview').textContent = scope || 'Approved Engagement Proposal';
  document.getElementById('spe_to_email').value = email;
  document.getElementById('spe_cc_emails').value = PROPOSAL_EMAIL_DEFAULTS.default_cc || '';
  document.getElementById('spe_subject').value = applyEmailTpl(PROPOSAL_EMAIL_DEFAULTS.default_subject, vars);
  document.getElementById('spe_note').value = applyEmailTpl(PROPOSAL_EMAIL_DEFAULTS.default_message, vars);
  document.getElementById('spe_pdf_link').href = 'proposal_pdf.php?ref=' + encodeURIComponent(ref);
  modal.style.display = 'flex';
}

function closeSendProposalEmailModal() {
  const modal = document.getElementById('sendProposalEmailModal');
  if (modal) modal.style.display = 'none';
}

function openEmailSettingsModal() {
  const m = document.getElementById('emailSettingsModal');
  if (m) m.style.display = 'flex';
}
function closeEmailSettingsModal() {
  const m = document.getElementById('emailSettingsModal');
  if (m) m.style.display = 'none';
}
</script>

<!-- Modal: Send Approved Proposal Email to Client -->
<div id="sendProposalEmailModal" style="display:none;position:fixed;inset:0;background:rgba(15,23,42,0.58);z-index:9999;align-items:center;justify-content:center;padding:16px;">
  <div style="background:#fff;border-radius:14px;max-width:560px;width:100%;max-height:92vh;overflow-y:auto;box-shadow:0 24px 60px rgba(15,23,42,0.28);">
    <div style="background:#0B132B;color:#fff;padding:15px 20px;display:flex;justify-content:space-between;align-items:center;">
      <div>
        <h3 style="margin:0;font-size:15.5px;font-weight:800;">✉️ Email Approved Proposal to Client</h3>
        <div id="spe_summary" style="font-size:11.5px;color:#93c5fd;margin-top:2px;"></div>
      </div>
      <button type="button" onclick="closeSendProposalEmailModal()" style="background:none;border:none;color:#cbd5e1;font-size:22px;cursor:pointer;line-height:1;">&times;</button>
    </div>
    <form method="post" style="padding:18px 20px;">
      <input type="hidden" name="mkt_action" value="send_proposal_email">
      <input type="hidden" name="return_tab" value="view-proposal-monitoring">
      <input type="hidden" name="ref_no" id="spe_ref_no" value="">

      <div style="background:#f0fdf4;border:1px solid #bbf7d0;border-radius:8px;padding:10px 12px;margin-bottom:14px;display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;">
        <div style="font-size:12px;color:#166534;">
          <b>Attached Proposal:</b> <span id="spe_scope_preview"></span>
        </div>
        <a id="spe_pdf_link" href="#" target="_blank" style="font-size:11.5px;font-weight:700;color:#1d4ed8;text-decoration:none;white-space:nowrap;">📄 Preview PDF ↗</a>
      </div>

      <div class="f-group" style="margin-bottom:12px;">
        <label style="display:block;font-size:11.5px;font-weight:700;margin-bottom:4px;">Client Email Address (To) *</label>
        <input type="email" name="to_email" id="spe_to_email" required placeholder="client@company.com" style="width:100%;padding:8px 10px;border:1.5px solid #cbd5e1;border-radius:8px;font-size:13px;box-sizing:border-box;">
      </div>

      <div class="f-group" style="margin-bottom:12px;">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:4px;">
          <label style="font-size:11.5px;font-weight:700;margin:0;">CC Email(s) <span style="font-weight:500;color:#64748b;">(comma-separated, optional)</span></label>
          <button type="button" onclick="closeSendProposalEmailModal();openEmailSettingsModal();" style="background:none;border:none;color:#1d4ed8;font-size:11px;font-weight:700;cursor:pointer;padding:0;">⚙ Edit Default CC &amp; Message</button>
        </div>
        <input type="text" name="cc_emails" id="spe_cc_emails" placeholder="e.g. manager@company.com, team@company.com" style="width:100%;padding:8px 10px;border:1.5px solid #cbd5e1;border-radius:8px;font-size:13px;box-sizing:border-box;">
      </div>

      <div class="f-group" style="margin-bottom:12px;">
        <label style="display:block;font-size:11.5px;font-weight:700;margin-bottom:4px;">Email Subject *</label>
        <input type="text" name="custom_subject" id="spe_subject" required style="width:100%;padding:8px 10px;border:1.5px solid #cbd5e1;border-radius:8px;font-size:13px;box-sizing:border-box;">
      </div>

      <div class="f-group" style="margin-bottom:14px;">
        <label style="display:block;font-size:11.5px;font-weight:700;margin-bottom:4px;">Cover Message (Pre-filled — Editable)</label>
        <textarea name="custom_note" id="spe_note" rows="5" placeholder="Add any custom message or instructions for the client..." style="width:100%;padding:8px 10px;border:1.5px solid #cbd5e1;border-radius:8px;font-size:13px;box-sizing:border-box;line-height:1.45;"></textarea>
      </div>

      <div style="font-size:11px;color:#64748b;margin-bottom:14px;">
        Sending this email includes the approved Proposal Summary, Agreed Fee, and direct PDF link, automatically sets status to <b>Sent</b>, and schedules a 3-day Follow-up.
      </div>

      <div style="display:flex;justify-content:flex-end;gap:10px;padding-top:12px;border-top:1px solid #e2e8f0;">
        <button type="button" onclick="closeSendProposalEmailModal()" style="padding:8px 16px;border-radius:7px;border:1px solid #cbd5e1;background:#f8fafc;color:#334155;font-weight:700;cursor:pointer;">Cancel</button>
        <button type="submit" class="btn" style="background:#16a34a;padding:8px 18px;">✉️ Send Proposal Email</button>
      </div>
    </form>
  </div>
</div>

<!-- Modal: Proposal Email Default Settings -->
<div id="emailSettingsModal" style="display:none;position:fixed;inset:0;background:rgba(15,23,42,0.58);z-index:9999;align-items:center;justify-content:center;padding:16px;">
  <div style="background:#fff;border-radius:14px;max-width:560px;width:100%;max-height:92vh;overflow-y:auto;box-shadow:0 24px 60px rgba(15,23,42,0.28);">
    <div style="background:#0B132B;color:#fff;padding:15px 20px;display:flex;justify-content:space-between;align-items:center;">
      <div>
        <h3 style="margin:0;font-size:15.5px;font-weight:800;">⚙ Proposal Email Default Settings</h3>
        <div style="font-size:11.5px;color:#93c5fd;margin-top:2px;">Pre-filled automatically whenever sending an approved proposal</div>
      </div>
      <button type="button" onclick="closeEmailSettingsModal()" style="background:none;border:none;color:#cbd5e1;font-size:22px;cursor:pointer;line-height:1;">&times;</button>
    </div>
    <form method="post" style="padding:18px 20px;">
      <input type="hidden" name="mkt_action" value="save_proposal_email_settings">
      <input type="hidden" name="return_tab" value="view-proposal-monitoring">

      <div class="f-group" style="margin-bottom:12px;">
        <label style="display:block;font-size:11.5px;font-weight:700;margin-bottom:4px;">Default Sender Display Name *</label>
        <input type="text" name="default_from_name" required value="<?= htmlspecialchars($defFromName) ?>" style="width:100%;padding:8px 10px;border:1.5px solid #cbd5e1;border-radius:8px;font-size:13px;box-sizing:border-box;">
      </div>

      <div class="f-group" style="margin-bottom:12px;">
        <label style="display:block;font-size:11.5px;font-weight:700;margin-bottom:4px;">Default CC Email(s) <span style="font-weight:500;color:#64748b;">(comma-separated, optional)</span></label>
        <input type="text" name="default_cc" value="<?= htmlspecialchars($defCc) ?>" placeholder="e.g. management@kmcastillo.com, sales@kmcastillo.com" style="width:100%;padding:8px 10px;border:1.5px solid #cbd5e1;border-radius:8px;font-size:13px;box-sizing:border-box;">
      </div>

      <div class="f-group" style="margin-bottom:12px;">
        <label style="display:block;font-size:11.5px;font-weight:700;margin-bottom:4px;">Default Email Subject Template *</label>
        <input type="text" name="default_subject" required value="<?= htmlspecialchars($defSubjTpl) ?>" style="width:100%;padding:8px 10px;border:1.5px solid #cbd5e1;border-radius:8px;font-size:13px;box-sizing:border-box;">
      </div>

      <div class="f-group" style="margin-bottom:12px;">
        <label style="display:block;font-size:11.5px;font-weight:700;margin-bottom:4px;">Default Cover Message Template</label>
        <textarea name="default_message" rows="6" style="width:100%;padding:8px 10px;border:1.5px solid #cbd5e1;border-radius:8px;font-size:13px;box-sizing:border-box;line-height:1.45;"><?= htmlspecialchars($defMsgTpl) ?></textarea>
        <div style="font-size:11px;color:#64748b;margin-top:4px;">Available placeholders: <code>{ref_no}</code>, <code>{client_name}</code>, <code>{scope}</code>, <code>{pf}</code></div>
      </div>

      <div style="display:flex;justify-content:flex-end;gap:10px;padding-top:12px;border-top:1px solid #e2e8f0;">
        <button type="button" onclick="closeEmailSettingsModal()" style="padding:8px 16px;border-radius:7px;border:1px solid #cbd5e1;background:#f8fafc;color:#334155;font-weight:700;cursor:pointer;">Cancel</button>
        <button type="submit" class="btn" style="background:#1d4ed8;padding:8px 18px;">💾 Save Email Defaults</button>
      </div>
    </form>
  </div>
</div>
<!-- GENERATING PROPOSAL LOADING OVERLAY (GLOBAL — OUTSIDE TABS) -->
<div id="mktGeneratingOverlay" style="display:none;position:fixed;inset:0;background:rgba(15,23,42,.65);z-index:2000;align-items:center;justify-content:center;">
  <div style="background:#fff;border-radius:14px;padding:28px 34px;text-align:center;box-shadow:0 24px 60px rgba(0,0,0,.3);max-width:380px;">
    <div style="font-size:34px;margin-bottom:8px;">⏳</div>
    <div style="font-size:16px;font-weight:800;color:#0f172a;">Generating Official Proposal...</div>
    <div style="font-size:12.5px;color:#64748b;margin-top:6px;">Preparing scope, standard PF, advances &amp; PDF preview. Please wait a moment.</div>
  </div>
</div>

<!-- QUICK VIEW PROPOSAL PDF MODAL (GLOBAL — AUTO-OPENS AFTER GENERATION, WITH EDIT OPTION) -->
<div id="mktQuickPdfModal" style="display:none;position:fixed;inset:0;background:rgba(15,23,42,.7);z-index:1900;align-items:center;justify-content:center;padding:16px;">
  <div style="background:#fff;border-radius:14px;width:100%;max-width:980px;height:90vh;display:flex;flex-direction:column;overflow:hidden;box-shadow:0 24px 60px rgba(0,0,0,.35);">
    <div style="padding:12px 18px;background:#0f172a;color:#fff;display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;">
      <div>
        <b style="font-size:14.5px;">📄 Proposal Quick View</b>
        <span id="mktQuickPdfRef" style="margin-left:8px;font-size:12px;background:rgba(56,189,248,.2);color:#7dd3fc;padding:2px 8px;border-radius:999px;font-weight:700;"></span>
      </div>
      <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
        <button type="button" id="mktQuickPdfEditBtn" style="display:inline-flex;align-items:center;gap:5px;padding:6px 12px;border-radius:7px;border:0;background:#f59e0b;color:#0f172a;font-size:12px;font-weight:800;cursor:pointer;">✏️ Edit Proposal</button>
        <a id="mktQuickPdfFullLink" href="#" target="_blank" style="padding:6px 12px;border-radius:7px;background:#0284c7;color:#fff;font-size:12px;font-weight:700;text-decoration:none;">↗ Open Full Tab / Print</a>
        <button type="button" onclick="document.getElementById('mktQuickPdfModal').style.display='none'" style="padding:6px 12px;border-radius:7px;border:0;background:#334155;color:#fff;font-size:12px;font-weight:700;cursor:pointer;">✕ Close</button>
      </div>
    </div>
    <iframe id="mktQuickPdfFrame" src="about:blank" style="flex:1;width:100%;border:0;background:#f1f5f9;"></iframe>
  </div>
</div>

</body>
</html>
