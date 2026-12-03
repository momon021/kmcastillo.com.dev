<?php
declare(strict_types=1);

/**
 * KMC ECOSYSTEM — PRODUCTION FRESH-START MARKETING JSON CLEANUP
 * -----------------------------------------------------------------------------
 * Run from CLI on Hostinger SSH (or locally before upload):
 *   php scripts/prod_clean_marketing_json.php --confirm
 *
 * PRESERVED 100%:
 *   - master_pf (Master Price List & Per-Service Billing/Retainer Schedules)
 *   - branding (Company Name, Approver Title, Logo Settings)
 *   - email_settings (Saved Default CC, Subject & Cover Message Templates)
 *
 * CLEANED (Reset to empty arrays):
 *   - clients, proposals, followups, turnovers, notifications
 *
 * A timestamped backup is automatically created BEFORE modifying the file.
 */

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit('CLI execution only.');
}

$confirmed = in_array('--confirm', $argv ?? [], true);
$storeFile = dirname(__DIR__) . '/public_html/KMC_ECO_System/shared/marketing_module_store.json';

if (!is_file($storeFile)) {
    fwrite(STDERR, "ERROR: Store file not found at {$storeFile}\n");
    exit(1);
}

$raw = file_get_contents($storeFile);
$data = json_decode((string)$raw, true);
if (!is_array($data)) {
    fwrite(STDERR, "ERROR: Invalid JSON in {$storeFile}\n");
    exit(1);
}

echo "Current Marketing JSON Counts:\n";
echo "  clients:       " . count($data['clients'] ?? []) . "\n";
echo "  proposals:     " . count($data['proposals'] ?? []) . "\n";
echo "  followups:     " . count($data['followups'] ?? []) . "\n";
echo "  turnovers:     " . count($data['turnovers'] ?? []) . "\n";
echo "  notifications: " . count($data['notifications'] ?? []) . "\n";
echo "  master_pf (PRESERVED): " . count($data['master_pf'] ?? []) . "\n";

if (!$confirmed) {
    echo "\nDRY RUN ONLY. Re-run with --confirm to create a backup and clear clients/proposals/queues.\n";
    exit(0);
}

$backupFile = $storeFile . '.pre_golive_' . date('Ymd_His') . '.bak';
if (!copy($storeFile, $backupFile)) {
    fwrite(STDERR, "ERROR: Could not create backup at {$backupFile}\n");
    exit(1);
}
echo "\nBackup created: {$backupFile}\n";

$data['clients']       = [];
$data['proposals']     = [];
$data['followups']     = [];
$data['turnovers']     = [];
$data['notifications'] = [];

$written = file_put_contents(
    $storeFile,
    json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
);
if ($written === false) {
    fwrite(STDERR, "ERROR: Failed to write cleaned JSON.\n");
    exit(1);
}

echo "CLEANED successfully! Preserved " . count($data['master_pf'] ?? []) . " Master Services, branding, and email_settings.\n";
