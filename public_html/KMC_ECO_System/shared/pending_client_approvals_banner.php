<?php
/**
 * Shared Admin Pending Client Activation Approvals Banner
 * Renders across Marketing, KMC Billing & KMC Collection whenever a non-Admin
 * adds a new client with Billing/Collection/Operations services awaiting Admin approval.
 */
if (!function_exists('kmc_render_pending_client_approvals_banner')) {
    function kmc_render_pending_client_approvals_banner(?PDO $pdo, bool $isAdminUser, string $portalLabel = 'Portal'): void {
        if (!$isAdminUser || !($pdo instanceof PDO)) return;
        try {
            $rows = $pdo->query("
                SELECT id, title, details, amount, requested_by_name, created_at
                FROM ops_approvals
                WHERE status = 'Pending'
                  AND approval_type = 'Client Activation — Marketing, Billing & Collection'
                ORDER BY id DESC
                LIMIT 10
            ")->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            return;
        }
        if (empty($rows)) return;

        if (session_status() === PHP_SESSION_ACTIVE) {
            if (empty($_SESSION['ops_csrf'])) {
                $_SESSION['ops_csrf'] = bin2hex(random_bytes(24));
            }
            $csrfTok = (string)$_SESSION['ops_csrf'];
        } else {
            $csrfTok = '';
        }
        ?>
        <div id="kmcPendingClientApprovalsBar" style="margin:0 0 16px;padding:13px 16px;background:linear-gradient(135deg,#fffbeb 0%,#fef3c7 100%);border:1.5px solid #f59e0b;border-left:5px solid #d97706;border-radius:12px;color:#78350f;box-shadow:0 4px 12px rgba(217,119,6,.1);">
          <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:8px;">
            <div style="font-size:13px;font-weight:800;color:#92400e;">
              🛡️ Admin Approval Required — <?= count($rows) ?> Pending New Client Activation<?= count($rows) === 1 ? '' : 's' ?> (Marketing, Billing &amp; Collection)
            </div>
            <span style="font-size:11px;font-weight:700;background:#fff;border:1px solid #fcd34d;color:#92400e;padding:2px 9px;border-radius:999px;">Synced Live · <?= htmlspecialchars($portalLabel, ENT_QUOTES, 'UTF-8') ?></span>
          </div>
          <div style="display:flex;flex-direction:column;gap:8px;">
            <?php foreach ($rows as $ap):
              $cleanDesc = trim((string)preg_replace('/<!--META:\{.*?\}-->/s', '', (string)($ap['details'] ?? '')));
            ?>
              <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;background:#fff;border:1px solid #fde68a;border-radius:9px;padding:10px 12px;">
                <div style="flex:1;min-width:240px;">
                  <div style="font-size:12.5px;font-weight:800;color:#0f172a;"><?= htmlspecialchars((string)$ap['title'], ENT_QUOTES, 'UTF-8') ?></div>
                  <div style="font-size:11.5px;color:#475569;margin-top:2px;white-space:pre-line;"><?= htmlspecialchars($cleanDesc, ENT_QUOTES, 'UTF-8') ?></div>
                  <div style="font-size:11px;color:#64748b;margin-top:3px;">
                    Requested by <b><?= htmlspecialchars((string)$ap['requested_by_name'], ENT_QUOTES, 'UTF-8') ?></b>
                    · Total Fee: <b>₱<?= number_format((float)$ap['amount'], 2) ?></b>
                    · <?= htmlspecialchars((string)$ap['created_at'], ENT_QUOTES, 'UTF-8') ?>
                  </div>
                </div>
                <div style="display:flex;gap:6px;flex-shrink:0;">
                  <button type="button" onclick="kmcDecideClientApproval(<?= (int)$ap['id'] ?>, 'Approved', this)" style="padding:7px 12px;border:0;border-radius:7px;background:#059669;color:#fff;font-size:12px;font-weight:700;cursor:pointer;">✓ Approve &amp; Activate</button>
                  <button type="button" onclick="kmcDecideClientApproval(<?= (int)$ap['id'] ?>, 'Rejected', this)" style="padding:7px 12px;border:1px solid #fecaca;border-radius:7px;background:#fef2f2;color:#b91c1c;font-size:12px;font-weight:700;cursor:pointer;">✕ Reject</button>
                </div>
              </div>
            <?php endforeach; ?>
          </div>
        </div>
        <script>
        if (!window.kmcDecideClientApproval) {
          window.kmcDecideClientApproval = async function(approvalId, decision, btn) {
            const remarks = decision === 'Rejected'
              ? (prompt('Enter reason for rejecting this client activation:') || '')
              : (prompt('Optional approval remarks (or leave blank):') || '');
            if (decision === 'Rejected' && !remarks.trim()) {
              alert('Please provide a reason when rejecting.');
              return;
            }
            if (btn) btn.disabled = true;
            try {
              const fd = new FormData();
              fd.append('csrf', <?= json_encode($csrfTok) ?>);
              fd.append('approval_id', String(approvalId));
              fd.append('decision', decision);
              fd.append('remarks', remarks);
              const res = await fetch('../KMC_Operations/ops_api.php?action=decide_approval', { method: 'POST', body: fd, credentials: 'same-origin' });
              const data = await res.json();
              if (!res.ok || !data.ok) throw new Error(data.error || 'Action failed');
              alert(data.message || ('Approval ' + decision));
              location.reload();
            } catch (err) {
              if (btn) btn.disabled = false;
              alert('Error: ' + err.message);
            }
          };
        }
        </script>
        <?php
    }
}
