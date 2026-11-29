<?php
declare(strict_types=1);
require_once __DIR__ . '/ecosystem_core.php';

function kmc_handle_workflow_post(string $currentSys, array $currentUser): ?string {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || empty($_POST['wf_action'])) {
        return null;
    }

    $action = (string)$_POST['wf_action'];
    $state = kmc_get_state();
    $actor = $currentUser['name'] ?? 'Staff';
    $flash = null;

    if ($action === 'mark_read') {
        foreach ($state['notifications'] as &$n) {
            if ($n['target_system'] === $currentSys) {
                $n['is_read'] = true;
            }
        }
        unset($n);
        kmc_save_state($state);
        return 'All notifications for this system marked as read.';
    }

    if ($action === 'create_inquiry') {
        $client = trim((string)($_POST['client'] ?? ''));
        $channel = trim((string)($_POST['channel'] ?? 'Facebook Page'));
        $service = trim((string)($_POST['service'] ?? 'Monthly Bookkeeping & Tax Compliance'));
        $fee = (float)($_POST['fee'] ?? 20000);
        $isSpecial = !empty($_POST['is_special_project']);
        $team = trim((string)($_POST['assigned_team'] ?? 'Team Angel'));

        if ($client !== '') {
            $newId = 'ENG-2026-' . str_pad((string)(count($state['pipeline']) + 1), 3, '0', STR_PAD_LEFT);
            array_unshift($state['pipeline'], [
                'id' => $newId,
                'client' => $client,
                'channel' => $channel,
                'service' => $service,
                'is_special_project' => $isSpecial,
                'fee' => $fee,
                'paid' => 0,
                'owner_override' => false,
                'assigned_team' => $team,
                'assignee' => $actor,
                'priority_tag' => 'TO PASS',
                'current_step' => 5,
                'status_label' => 'Step 5: Engaged & Endorsed to Billing',
                'updated_at' => date('Y-m-d H:i:s')
            ]);
            kmc_add_notification(
                $state,
                'billing',
                'CRM & Proposal Pipeline (Steps 1–5)',
                $client,
                "Step 5 Engaged by {$actor}: Signed contract for '{$service}' (Fee: ₱" . number_format($fee, 2) . "). Please prepare SOA/Invoice in Billing (Step 6)."
            );
            kmc_save_state($state);
            $flash = "Client '{$client}' marked Engaged (Step 5) and live notification sent to Billing, SOA & Collection System!";
        }
    }

    if ($action === 'endorse_to_billing') {
        $engId = (string)($_POST['eng_id'] ?? '');
        foreach ($state['pipeline'] as &$item) {
            if ($item['id'] === $engId) {
                $item['current_step'] = 6;
                $reqDp = $item['is_special_project'] ? ' (Requires 50% DP: ₱' . number_format($item['fee'] * 0.5, 2) . ')' : '';
                $item['status_label'] = 'Step 6: SOA Issued — Awaiting Payment Confirmation' . $reqDp;
                $item['updated_at'] = date('Y-m-d H:i:s');
                kmc_add_notification(
                    $state,
                    'billing',
                    'CRM & Proposal Pipeline',
                    $item['client'],
                    "Step 5 Engaged by {$actor}: {$item['client']} is ready for Step 6 SOA issuance and Step 7 Collection."
                );
                $flash = "Endorsed {$item['client']} to Billing, SOA & Collection System (Step 6)!";
                break;
            }
        }
        unset($item);
        kmc_save_state($state);
    }

    if ($action === 'confirm_payment') {
        $engId = (string)($_POST['eng_id'] ?? '');
        $payAmount = (float)($_POST['pay_amount'] ?? 0);
        foreach ($state['pipeline'] as &$item) {
            if ($item['id'] === $engId) {
                $item['paid'] = max((float)$item['paid'], $payAmount > 0 ? $payAmount : (float)$item['fee']);
                $minRequired = $item['is_special_project'] ? ($item['fee'] * 0.5) : 1;
                if ($item['paid'] >= $minRequired || !empty($item['owner_override'])) {
                    $item['current_step'] = 8;
                    $item['status_label'] = 'Step 8: Payment Verified — Cleared for Onboarding & Service Execution';
                    $item['updated_at'] = date('Y-m-d H:i:s');
                    kmc_add_notification(
                        $state,
                        'onboarding',
                        'Billing, SOA & Collection (Steps 6–7)',
                        $item['client'],
                        "Step 7 Payment Confirmed by {$actor} (₱" . number_format((float)$item['paid'], 2) . "). {$item['client']} is now cleared for Step 8 Onboarding & Step 9 Service Execution!"
                    );
                    kmc_add_notification(
                        $state,
                        'scheduling',
                        'Billing, SOA & Collection (Steps 6–7)',
                        $item['client'],
                        "Step 8 Onboarding Cleared for {$item['client']}: Kayla, please schedule client kickoff & requirements meeting."
                    );
                    $flash = "Payment confirmed for {$item['client']}! Notification sent to Client Onboarding & Operations System (Step 8) and Scheduling System!";
                } else {
                    $flash = "Partial payment recorded, but Key Control #2 requires at least 50% DP (₱" . number_format($minRequired, 2) . ") before Onboarding.";
                }
                break;
            }
        }
        unset($item);
        kmc_save_state($state);
    }

    if ($action === 'owner_override') {
        $engId = (string)($_POST['eng_id'] ?? '');
        foreach ($state['pipeline'] as &$item) {
            if ($item['id'] === $engId) {
                $item['owner_override'] = true;
                $item['current_step'] = 8;
                $item['status_label'] = "Step 8: Owner Override by {$actor} — Cleared for Onboarding";
                $item['updated_at'] = date('Y-m-d H:i:s');
                kmc_add_notification(
                    $state,
                    'onboarding',
                    'Billing & Collection (Owner Override)',
                    $item['client'],
                    "Key Control #2 Override Authorized by {$actor}: {$item['client']} is cleared to proceed immediately to Step 8 Onboarding & Step 9 Execution."
                );
                $flash = "Owner Override authorized for {$item['client']}! Notification sent to Client Onboarding & Operations System (Step 8).";
                break;
            }
        }
        unset($item);
        kmc_save_state($state);
    }

    if ($action === 'submit_quality_review') {
        $engId = (string)($_POST['eng_id'] ?? '');
        $tag = (string)($_POST['priority_tag'] ?? 'TO PASS');
        foreach ($state['pipeline'] as &$item) {
            if ($item['id'] === $engId) {
                $item['priority_tag'] = $tag;
                $item['current_step'] = 10;
                $item['status_label'] = "Step 10: Tagged [{$tag}] by {$actor} — Awaiting Team Leader Quality Review";
                $item['updated_at'] = date('Y-m-d H:i:s');
                $flash = "{$item['client']} moved to Step 10 (Team Leader Quality Review) with tag [{$tag}].";
                break;
            }
        }
        unset($item);
        kmc_save_state($state);
    }

    if ($action === 'approve_quality_review') {
        $engId = (string)($_POST['eng_id'] ?? '');
        foreach ($state['pipeline'] as &$item) {
            if ($item['id'] === $engId) {
                $item['current_step'] = 11;
                $item['status_label'] = "Step 11: Quality Approved by {$actor} — Ready for BIR/SEC/LGU Filing & Delivery";
                $item['updated_at'] = date('Y-m-d H:i:s');
                kmc_add_notification(
                    $state,
                    'tax',
                    'Client Onboarding & Operations (Step 10 Quality Review)',
                    $item['client'],
                    "Step 10 Quality Review Approved by {$actor}: {$item['client']} working papers verified. Please proceed with Step 11 BIR/SEC/LGU Filing & Client Delivery."
                );
                $flash = "Quality Review approved for {$item['client']}! Live notification sent to Bookkeeping & Tax Compliance System (Step 11)!";
                break;
            }
        }
        unset($item);
        kmc_save_state($state);
    }

    if ($action === 'complete_tax_filing') {
        $engId = (string)($_POST['eng_id'] ?? '');
        foreach ($state['pipeline'] as &$item) {
            if ($item['id'] === $engId) {
                $item['current_step'] = 12;
                $item['status_label'] = "Step 12: Filed & Sent to Client by {$actor} — Ready for Permanent Archiving";
                $item['updated_at'] = date('Y-m-d H:i:s');
                kmc_add_notification(
                    $state,
                    'archiving',
                    'Bookkeeping & Tax Compliance (Step 11)',
                    $item['client'],
                    "Step 11 Completed by {$actor}: {$item['client']} reports/returns submitted to BIR/SEC/LGU and client copy sent. Ready for Step 12 Permanent File Archiving (Ace & JP)."
                );
                $flash = "Step 11 Filing & Client Delivery confirmed for {$item['client']}! Live notification sent to Permanent Archiving System (Step 12)!";
                break;
            }
        }
        unset($item);
        kmc_save_state($state);
    }

    if ($action === 'complete_archiving') {
        $engId = (string)($_POST['eng_id'] ?? '');
        foreach ($state['pipeline'] as &$item) {
            if ($item['id'] === $engId) {
                $item['current_step'] = 13;
                $item['status_label'] = "Completed (Steps 1–12): Permanently Archived by {$actor}";
                $item['updated_at'] = date('Y-m-d H:i:s');
                kmc_add_notification(
                    $state,
                    'hub',
                    'Permanent Archiving System (Step 12)',
                    $item['client'],
                    "Full 12-Step Cycle Completed: {$item['client']} deliverables have been organized and saved in Client Permanent Files by {$actor}."
                );
                $flash = "Permanent Archiving (Step 12) completed for {$item['client']}! Owners notified.";
                break;
            }
        }
        unset($item);
        kmc_save_state($state);
    }

    if ($action === 'update_staff_access' && ($currentUser['role'] ?? '') === 'owner') {
        $staffId = (int)($_POST['staff_id'] ?? 0);
        $allowed = $_POST['allowed_systems'] ?? [];
        if (!is_array($allowed)) $allowed = [];
        $newPass = trim((string)($_POST['new_password'] ?? ''));

        foreach ($state['staff'] as &$member) {
            if ((int)$member['id'] === $staffId) {
                if ($member['role'] === 'owner') {
                    $member['allowed_systems'] = array_keys(kmc_systems_catalog());
                } else {
                    $member['allowed_systems'] = array_values($allowed);
                }
                if ($newPass !== '') {
                    $member['password_Plain'] = $newPass;
                    $member['password_hash'] = password_hash($newPass, PASSWORD_DEFAULT);
                }
                $flash = "Updated system permissions" . ($newPass !== '' ? " and password" : "") . " for {$member['name']} ({$member['code']}).";
                break;
            }
        }
        unset($member);
        kmc_save_state($state);
    }

    if ($action === 'add_staff' && ($currentUser['role'] ?? '') === 'owner') {
        $name = trim((string)($_POST['name'] ?? ''));
        $email = strtolower(trim((string)($_POST['email'] ?? '')));
        $team = trim((string)($_POST['team'] ?? 'Team Angel'));
        $designation = trim((string)($_POST['designation'] ?? 'Team Member'));
        $pass = trim((string)($_POST['password'] ?? 'password123'));
        $allowed = $_POST['allowed_systems'] ?? ['hris'];

        if ($name !== '' && $email !== '') {
            $nextNum = count($state['staff']) + 1;
            $code = 'KMC-' . str_pad((string)$nextNum, 3, '0', STR_PAD_LEFT);
            $state['staff'][] = [
                'id' => $nextNum,
                'code' => $code,
                'name' => $name,
                'email' => $email,
                'password_Plain' => $pass,
                'password_hash' => password_hash($pass, PASSWORD_DEFAULT),
                'role' => 'member',
                'team' => $team,
                'designation' => $designation,
                'allowed_systems' => is_array($allowed) ? array_values($allowed) : ['hris']
            ];
            kmc_save_state($state);
            $flash = "Created staff account for {$name} ({$code}) with email {$email}.";
        }
    }

    return $flash;
}

function kmc_render_notification_banner(string $sysKey): void {
    $unread = kmc_get_unread_notifications($sysKey);
    if (empty($unread)) return;
    ?>
    <div class="card" style="padding:16px 20px; margin-bottom:20px; background:#fffbeb; border:1.5px solid #f59e0b;">
      <div style="display:flex; align-items:center; justify-content:space-between; margin-bottom:8px;">
        <div style="display:flex; align-items:center; gap:8px;">
          <span style="font-size:18px;">🔔</span>
          <b style="color:#b45309; font-size:14px;">Incoming Cross-System Process Flow Notifications (<?=count($unread)?> New)</b>
        </div>
        <form method="post" style="margin:0;">
          <input type="hidden" name="wf_action" value="mark_read">
          <button type="submit" class="btn-secondary" style="padding:4px 10px; font-size:11.5px;">✓ Mark All Read</button>
        </form>
      </div>
      <div style="display:flex; flex-direction:column; gap:8px;">
        <?php foreach ($unread as $n): ?>
          <div style="background:#ffffff; border:1px solid #fde68a; border-radius:8px; padding:10px 14px; display:flex; align-items:center; justify-content:space-between; gap:12px; flex-wrap:wrap;">
            <div>
              <span class="tier-pill enterprise" style="background:#0284c7;color:#fff;font-size:10px;">From: <?=htmlspecialchars($n['from_system'])?></span>
              <b style="font-size:13px; color:var(--text-dark); margin-left:6px;"><?=htmlspecialchars($n['client'])?></b>
              <div style="font-size:12.5px; color:var(--text-body); margin-top:3px;"><?=htmlspecialchars($n['message'])?></div>
            </div>
            <small style="color:var(--text-muted); white-space:nowrap;"><?=htmlspecialchars($n['created_at'])?></small>
          </div>
        <?php endforeach; ?>
      </div>
    </div>
    <?php
}
