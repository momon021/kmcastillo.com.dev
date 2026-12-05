<#
.SYNOPSIS
  KMC Ecosystem — Safe Manual Deployment Kit Builder (Files + phpMyAdmin SQL)
.DESCRIPTION
  Builds a ready-to-use MANUAL deployment folder (and matching ZIP) in
  C:\xampp\htdocs\DEPLOY_PACKAGES\ containing:
    - 01_UPLOAD_TO_PUBLIC_HTML\   Exact files to upload manually into Hostinger public_html/
    - 02_PHPMYADMIN_SQL\          Safe additive schema migration SQL + optional queue-cleanup SQL
    - 03_OPTIONAL_CLI_TOOLS\      Optional Marketing JSON fresh-start cleaner
    - 04_MANUAL_DEPLOYMENT_STEPS.txt  Step-by-step manual checklist + SHA-256 manifest

  SAFETY GATES:
    * PHP-lints every staged PHP file before packaging (aborts on any syntax error).
    * Strictly excludes hostinger_env.json, shared/*.json, uploads/*, sent_emails/*, .git/*.
.EXAMPLE
  powershell -ExecutionPolicy Bypass -File scripts\build_manual_deploy_kit.ps1
#>

param(
    [string]$OutputDir = "C:\xampp\htdocs\DEPLOY_PACKAGES",
    [string]$PhpExe    = "C:\xampp\php\php.exe"
)

$ErrorActionPreference = "Stop"
$RepoRoot = (Resolve-Path (Join-Path $PSScriptRoot "..")).Path
$PubRoot  = Join-Path $RepoRoot "public_html"
$Stamp    = Get-Date -Format "yyyyMMdd_HHmmss"
$KitName  = "KMC_MANUAL_DEPLOY_$Stamp"
$KitDir   = Join-Path $OutputDir $KitName
$ZipPath  = Join-Path $OutputDir "$KitName.zip"

$UploadDir = Join-Path $KitDir "01_UPLOAD_TO_PUBLIC_HTML"
$SqlDir    = Join-Path $KitDir "02_PHPMYADMIN_SQL"
$MktDir    = Join-Path $KitDir "03_FRESH_START_MARKETING_JSON"

Write-Host "============================================================" -ForegroundColor Cyan
Write-Host "  KMC ECOSYSTEM — SAFE MANUAL DEPLOYMENT KIT BUILDER" -ForegroundColor Cyan
Write-Host "============================================================" -ForegroundColor Cyan

if (-not (Test-Path $PhpExe)) { throw "PHP executable not found at $PhpExe" }
if (-not (Test-Path $OutputDir)) { New-Item -ItemType Directory -Path $OutputDir -Force | Out-Null }
if (Test-Path $KitDir) { Remove-Item -Recurse -Force $KitDir }

New-Item -ItemType Directory -Path $UploadDir, $SqlDir, $MktDir -Force | Out-Null

# Exact paths under public_html\ to stage for manual upload
$PublicIncludePaths = @(
    ".htaccess",
    "privacy-policy.php",
    "terms.php",
    "404.php",
    "robots.txt",
    "sitemap.xml",
    "KMC Website\includes\header.php",
    "KMC Website\includes\footer.php",
    "KMC_ECO_System\shared\access_control_helper.php",
    "KMC_ECO_System\shared\pending_client_approvals_banner.php",
    "KMC_ECO_System\Billing_SOA_and_Collection\smtp_mailer.php",
    "KMC_ECO_System\CRM_and_Proposal_Pipeline\index.php",
    "KMC_ECO_System\CRM_and_Proposal_Pipeline\marketing_engine.php",
    "KMC_ECO_System\CRM_and_Proposal_Pipeline\proposal_pdf.php",
    "KMC_ECO_System\Human Resources Information System\portal_select.php",
    "KMC_ECO_System\KMC_Billing",
    "KMC_ECO_System\KMC_Collection",
    "KMC_ECO_System\KMC_Payables",
    "KMC_ECO_System\KMC_Operations"
)

# Strict exclusion patterns (NEVER overwrite prod credentials, live JSON stores, or uploads)
$ExcludePatterns = @(
    "hostinger_env.json",
    "marketing_module_store.json",
    "ecosystem_state.json",
    "qbo_books.json",
    "AUDIT_REPORT.md",
    "\sent_emails\",
    "\uploads\",
    "\.git\"
)

function Test-Excluded([string]$FullPath) {
    foreach ($pat in $ExcludePatterns) {
        if ($FullPath -like "*$pat*") { return $true }
    }
    return $false
}

# 1. Stage public_html files
$StagedFiles = @()
foreach ($rel in $PublicIncludePaths) {
    $src = Join-Path $PubRoot $rel
    if (-not (Test-Path $src)) {
        Write-Warning "Skipping missing path: public_html\$rel"
        continue
    }
    if ((Get-Item $src).PSIsContainer) {
        $files = Get-ChildItem -Path $src -Recurse -File
        foreach ($f in $files) {
            if (Test-Excluded $f.FullName) { continue }
            $subRel = $f.FullName.Substring($PubRoot.Length + 1)
            $dst = Join-Path $UploadDir $subRel
            $dstDir = Split-Path $dst -Parent
            if (-not (Test-Path $dstDir)) { New-Item -ItemType Directory -Path $dstDir -Force | Out-Null }
            Copy-Item -Path $f.FullName -Destination $dst -Force
            $StagedFiles += $dst
        }
    } else {
        if (Test-Excluded $src) { continue }
        $dst = Join-Path $UploadDir $rel
        $dstDir = Split-Path $dst -Parent
        if (-not (Test-Path $dstDir)) { New-Item -ItemType Directory -Path $dstDir -Force | Out-Null }
        Copy-Item -Path $src -Destination $dst -Force
        $StagedFiles += $dst
    }
}

# 2. Stage SQL files for phpMyAdmin manual import & pre-cleaned Marketing JSON
$SchemaSqlSrc = Join-Path $RepoRoot "scripts\prod_schema_migration_safe.sql"
$CleanSqlSrc  = Join-Path $RepoRoot "scripts\prod_clean_clients_and_queues.sql"
$JsonCleanSrc = Join-Path $RepoRoot "scripts\prod_clean_marketing_json.php"
$MktStoreSrc  = Join-Path $PubRoot  "KMC_ECO_System\shared\marketing_module_store.json"

if (-not (Test-Path $SchemaSqlSrc)) { throw "Missing $SchemaSqlSrc" }
Copy-Item -Path $SchemaSqlSrc -Destination (Join-Path $SqlDir "01_schema_migration_safe.sql") -Force
if (Test-Path $CleanSqlSrc) {
    Copy-Item -Path $CleanSqlSrc -Destination (Join-Path $SqlDir "02_fresh_start_clean_clients_and_queues.sql") -Force
}
if (Test-Path $JsonCleanSrc) {
    $dstTool = Join-Path $MktDir "prod_clean_marketing_json.php"
    Copy-Item -Path $JsonCleanSrc -Destination $dstTool -Force
    $StagedFiles += $dstTool
}
if (Test-Path $MktStoreSrc) {
    $cleanJsonOut = Join-Path $MktDir "marketing_module_store.json"
    $tmpCleaner = Join-Path $env:TEMP "kmc_clean_mkt_$Stamp.php"
    $phpCleanCode = @'
<?php
$src = $argv[1];
$dst = $argv[2];
$raw = file_get_contents($src);
if (strncmp($raw, "\xEF\xBB\xBF", 3) === 0) $raw = substr($raw, 3);
$d = json_decode($raw, true);
if (!is_array($d)) { fwrite(STDERR, "Invalid JSON in $src\n"); exit(1); }
$d['clients'] = [];
$d['proposals'] = [];
$d['followups'] = [];
$d['turnovers'] = [];
$d['notifications'] = [];
$d['csv_synced_v1'] = true;
file_put_contents($dst, json_encode($d, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
echo "Cleaned Marketing JSON ready | master_pf=" . count($d['master_pf'] ?? []) . " | clients=0 | proposals=0\n";
'@
    [System.IO.File]::WriteAllText($tmpCleaner, $phpCleanCode, (New-Object System.Text.UTF8Encoding($false)))
    try {
        $cleanOut = & $PhpExe $tmpCleaner $MktStoreSrc $cleanJsonOut 2>&1
        if ($LASTEXITCODE -ne 0) { throw "Failed generating clean marketing_module_store.json: $cleanOut" }
        Write-Host "      $cleanOut" -ForegroundColor Green
    } finally {
        if (Test-Path $tmpCleaner) { Remove-Item -Force $tmpCleaner }
    }
}

Write-Host "[1/3] Staged $($StagedFiles.Count) code files + SQL & Fresh-Start Marketing JSON." -ForegroundColor Green

# 3. PHP Syntax Lint Gate (zero errors allowed)
$PhpFiles = $StagedFiles | Where-Object { $_ -like "*.php" }
Write-Host "[2/3] Running PHP syntax lint on $($PhpFiles.Count) PHP files..." -ForegroundColor Yellow
foreach ($pf in $PhpFiles) {
    $lintOut = & $PhpExe -l $pf 2>&1
    if ($LASTEXITCODE -ne 0) {
        Remove-Item -Recurse -Force $KitDir
        throw "PHP LINT FAILED on $pf : $lintOut"
    }
}
Write-Host "      All $($PhpFiles.Count) PHP files passed syntax lint with 0 errors!" -ForegroundColor Green

# 4. Write Manual Deployment Steps + SHA-256 Manifest
$GitCommit = ""
try {
    Push-Location $RepoRoot
    $GitCommit = (git rev-parse --short HEAD 2>$null)
    Pop-Location
} catch {}

$Steps = @(
    "============================================================================",
    "  KMC ECOSYSTEM — MANUAL PRODUCTION DEPLOYMENT & FRESH-START CHECKLIST",
    "============================================================================",
    "Generated  : $(Get-Date -Format 'yyyy-MM-dd HH:mm:ss')",
    "Git Commit : $GitCommit",
    "Safety     : 01_UPLOAD_TO_PUBLIC_HTML EXCLUDES hostinger_env.json, live JSONs,",
    "             uploads/*, and sent_emails/* so credentials are NEVER overwritten.",
    "",
    "STEP 1 — TAKE BACKUPS IN HOSTINGER (BEFORE TOUCHING ANYTHING)",
    "  1. Hostinger hPanel -> Files -> Backups -> Generate/verify latest file backup.",
    "  2. Hostinger hPanel -> Databases -> phpMyAdmin -> Export u893272946_kmc_eco_db (.sql).",
    "  3. Download a backup copy of:",
    "       public_html/KMC_ECO_System/shared/hostinger_env.json",
    "       public_html/KMC_ECO_System/shared/marketing_module_store.json",
    "",
    "STEP 2 — MANUAL FILE UPLOAD (Hostinger File Manager or SFTP)",
    "  1. Upload ALL files & folders inside:",
    "       01_UPLOAD_TO_PUBLIC_HTML\",
    "     directly into Hostinger's public_html/ folder (choose Overwrite).",
    "  2. NEVER touch or overwrite public_html/KMC_ECO_System/shared/hostinger_env.json.",
    "",
    "STEP 3 — MANUAL DATABASE MIGRATION & CLIENT/QUEUE CLEANUP (phpMyAdmin)",
    "  1. Open phpMyAdmin -> select database: u893272946_kmc_eco_db",
    "  2. Import FIRST (Required Schema Update):",
    "       02_PHPMYADMIN_SQL\01_schema_migration_safe.sql",
    "     Confirm output ends with: KMC_SCHEMA_MIGRATION_OK.",
    "  3. Import SECOND (Fresh-Start Client, History & Queue Cleanup):",
    "       02_PHPMYADMIN_SQL\02_fresh_start_clean_clients_and_queues.sql",
    "     Wipes all test clients, info, history, engagements, billing/collection/ops queues",
    "     and disables dummy auto-seeding, while 100% preserving HRIS users, employees,",
    "     payroll, DTR, and Access Control settings.",
    "",
    "STEP 4 — CLEAN MARKETING PORTAL CLIENTS & PROPOSALS (NO SSH NEEDED)",
    "  1. Upload:",
    "       03_FRESH_START_MARKETING_JSON\marketing_module_store.json",
    "     into Hostinger's:",
    "       public_html/KMC_ECO_System/shared/marketing_module_store.json (Overwrite).",
    "  2. This clears all test clients, proposals, follow-ups & turnovers while keeping",
    "     100% of your Master Price List (master_pf), Branding, and Email Defaults.",
    "",
    "STEP 5 — POST-DEPLOY VERIFICATION",
    "  1. Visit https://kmcastillo.com/ (verify HTTPS redirect + site loads cleanly)",
    "  2. Visit /privacy-policy, /terms, /robots.txt, /sitemap.xml (HTTP 200)",
    "  3. Visit /nonexistent-404-check (verify branded 404 page)",
    "  4. Log in to Marketing, KMC Billing, NEW KMC Collection, and KMC Operations.",
    "  5. Confirm 0 clients & 0 queue items across all portals, and Master Price List intact.",
    "",
    "============================================================================",
    "  SHA-256 FILE MANIFEST",
    "============================================================================"
)

$AllKitFiles = Get-ChildItem -Path $KitDir -Recurse -File | Sort-Object FullName
foreach ($kf in $AllKitFiles) {
    $hash = (Get-FileHash -Path $kf.FullName -Algorithm SHA256).Hash.Substring(0, 16)
    $relPath = $kf.FullName.Substring($KitDir.Length + 1)
    $Steps += "$hash  $relPath"
}

[System.IO.File]::WriteAllLines((Join-Path $KitDir "04_MANUAL_DEPLOYMENT_STEPS.txt"), $Steps, (New-Object System.Text.UTF8Encoding($false)))

# 5. Also build a matching ZIP copy for easy transfer
Write-Host "[3/3] Creating matching ZIP archive -> $ZipPath ..." -ForegroundColor Yellow
if (Test-Path $ZipPath) { Remove-Item -Force $ZipPath }
Compress-Archive -Path $KitDir -DestinationPath $ZipPath -CompressionLevel Optimal

$zipSizeKB = [math]::Round((Get-Item $ZipPath).Length / 1024, 1)
Write-Host ""
Write-Host "SUCCESS! Manual Deployment Kit Ready:" -ForegroundColor Green
Write-Host "  Folder : $KitDir" -ForegroundColor White
Write-Host "  ZIP    : $ZipPath ($zipSizeKB KB)" -ForegroundColor White
Write-Host "  SQL    : $SqlDir\01_schema_migration_safe.sql" -ForegroundColor White
