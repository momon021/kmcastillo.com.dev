<#
.SYNOPSIS
    KMC Ecosystem — 100% Data-Safe Production Deployment Script (Code-Only Allowlist)

.DESCRIPTION
    Deploys ONLY verified code files from Dev to Production (or builds a clean Hostinger upload package).
    NEVER touches production data:
      - NEVER copies shared/*.json (marketing_module_store.json, ecosystem_state.json, qbo_books.json, etc.)
      - NEVER copies config.php / database credentials
      - NEVER copies uploads/, sent_emails/, profile_photos/, or *.sql
      - NEVER drops, truncates, or overwrites any production database tables

.EXAMPLE
    # 1. Dry-run preview against your prod backup folder (writes NOTHING):
    .\scripts\safe_deploy_to_prod.ps1 -Mode Apply -TargetPublicHtml "C:\xampp\htdocs\BACKUP\02122026\kmcastillo.com\public_html" -DryRun

    # 2. Build a clean code-only Hostinger upload folder + ZIP (Recommended):
    .\scripts\safe_deploy_to_prod.ps1 -Mode Package

    # 3. Apply directly to a local prod mirror (auto-creates timestamped rollback backup first):
    .\scripts\safe_deploy_to_prod.ps1 -Mode Apply -TargetPublicHtml "C:\xampp\htdocs\kmcastillo.com\public_html"
#>

[CmdletBinding()]
param(
    [ValidateSet('Package', 'Apply')]
    [string]$Mode = 'Package',

    [string]$DevPublicHtml = 'C:\xampp\htdocs\robust-aliceblue-snail-11.hostingersite.com\public_html',

    [string]$TargetPublicHtml = 'C:\xampp\htdocs\kmcastillo.com\public_html',

    [string]$PackageOutputRoot = 'C:\xampp\htdocs\DEPLOY_PACKAGES',

    [string]$PhpExe = 'C:\xampp\php\php.exe',

    [switch]$DryRun
)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'

# ==============================================================================
# 1. STRICT CODE-ONLY ALLOWLIST (19 VERIFIED FILES — ZERO DATA / ZERO CONFIG)
# ==============================================================================
$CodeManifest = @(
    # Shared Access Control & Telemetry
    'KMC_ECO_System\shared\access_control_helper.php',
    'KMC_ECO_System\shared\telemetry_api.php',
    'KMC_ECO_System\shared\kmc_telemetry.js',

    # HRIS (Department dropdowns, Portal Hub, System Monitor)
    'KMC_ECO_System\Human Resources Information System\access_control.php',
    'KMC_ECO_System\Human Resources Information System\index.php',
    'KMC_ECO_System\Human Resources Information System\portal_select.php',
    'KMC_ECO_System\Human Resources Information System\system_monitor.php',

    # Marketing & Proposal Pipeline
    'KMC_ECO_System\CRM_and_Proposal_Pipeline\index.php',
    'KMC_ECO_System\CRM_and_Proposal_Pipeline\marketing_engine.php',

    # KMC Billing, SOA & Collections (New Module)
    'KMC_ECO_System\KMC_Billing\index.php',
    'KMC_ECO_System\KMC_Billing\billing_api.php',
    'KMC_ECO_System\KMC_Billing\or_print.php',

    # KMC Operations Suite (New Module)
    'KMC_ECO_System\KMC_Operations\index.php',
    'KMC_ECO_System\KMC_Operations\ops_api.php',
    'KMC_ECO_System\KMC_Operations\ops_engine.php',
    'KMC_ECO_System\KMC_Operations\soa_print.php',
    'KMC_ECO_System\KMC_Operations\assets\app.js',
    'KMC_ECO_System\KMC_Operations\assets\style.css',

    # Website Telemetry Hook
    'KMC Website\includes\footer.php'
)

# Hard blocklist assertion — guarantees no data/config file can EVER slip into manifest
$ForbiddenPatterns = @('\.json$', 'config\.php$', '\\uploads\\', '\\sent_emails\\', '\.sql$', '\.env$', 'Tire_Inventory')
foreach ($rel in $CodeManifest) {
    foreach ($pat in $ForbiddenPatterns) {
        if ($rel -match $pat) {
            throw "SAFETY ABORT: Forbidden data/config path detected in manifest: $rel"
        }
    }
}

Write-Host "==================================================================" -ForegroundColor Cyan
Write-Host " KMC ECOSYSTEM — DATA-SAFE DEPLOYMENT ($Mode)$(if($DryRun){' [DRY RUN]'})" -ForegroundColor Cyan
Write-Host "==================================================================" -ForegroundColor Cyan
Write-Host "Source (Dev) : $DevPublicHtml"
if ($Mode -eq 'Apply') {
    Write-Host "Target (Prod): $TargetPublicHtml"
}

# ==============================================================================
# 2. PRE-FLIGHT EXISTENCE + PHP SYNTAX LINT GATE
# ==============================================================================
Write-Host "`n[Step 1/3] Verifying source files & running PHP syntax lint..." -ForegroundColor Yellow
$lintCount = 0
foreach ($rel in $CodeManifest) {
    $src = Join-Path $DevPublicHtml $rel
    if (-not (Test-Path -LiteralPath $src)) {
        throw "Missing source file in Dev: $src"
    }
    if ($rel.EndsWith('.php')) {
        if (-not (Test-Path -LiteralPath $PhpExe)) {
            throw "PHP CLI not found at $PhpExe"
        }
        $lintOut = & $PhpExe -l $src 2>&1
        if ($LASTEXITCODE -ne 0) {
            throw "PHP LINT FAILED on $rel :`n$lintOut"
        }
        $lintCount++
    }
}
Write-Host "  OK: All $($CodeManifest.Count) code files verified ($lintCount PHP files passed php -l with 0 errors)." -ForegroundColor Green

$stamp = Get-Date -Format 'yyyyMMdd_HHmmss'

# ==============================================================================
# 3A. PACKAGE MODE (Clean Hostinger Upload Folder + ZIP — 100% Data-Safe)
# ==============================================================================
if ($Mode -eq 'Package') {
    $pkgDir = Join-Path $PackageOutputRoot "kmc_prod_code_$stamp"
    $pkgPub = Join-Path $pkgDir 'public_html'
    $zipPath = Join-Path $PackageOutputRoot "kmc_prod_code_$stamp.zip"

    Write-Host "`n[Step 2/3] Staging $($CodeManifest.Count) code-only files..." -ForegroundColor Yellow
    foreach ($rel in $CodeManifest) {
        $src = Join-Path $DevPublicHtml $rel
        $dst = Join-Path $pkgPub $rel
        Write-Host "  [STAGE] $rel"
        if (-not $DryRun) {
            $parent = Split-Path -Parent $dst
            if (-not (Test-Path -LiteralPath $parent)) {
                New-Item -ItemType Directory -Path $parent -Force | Out-Null
            }
            Copy-Item -LiteralPath $src -Destination $dst -Force
        }
    }

    Write-Host "`n[Step 3/3] Creating Hostinger upload ZIP..." -ForegroundColor Yellow
    if ($DryRun) {
        Write-Host "  [DRY RUN] Would create: $zipPath" -ForegroundColor DarkYellow
    } else {
        Compress-Archive -Path (Join-Path $pkgPub '*') -DestinationPath $zipPath -Force
        Write-Host "  OK: Clean code-only package ready!" -ForegroundColor Green
        Write-Host "  Folder : $pkgPub" -ForegroundColor White
        Write-Host "  ZIP    : $zipPath" -ForegroundColor White
        Write-Host "`n  HOW TO DEPLOY TO HOSTINGER (ZERO DATA LOSS):" -ForegroundColor Cyan
        Write-Host "   1. Upload '$zipPath' into Hostinger File Manager -> public_html/"
        Write-Host "   2. Extract into public_html/ (overwrites ONLY these 19 code files; leaves all prod JSON, DB, configs & uploads 100% untouched)."
        Write-Host "   3. Delete the uploaded .zip file from public_html/."
        Write-Host "   4. Visit KMC_Operations/index.php once as Admin (auto-creates ops_* tables & syncs existing prod clients/proposals safely)."
    }
    exit 0
}

# ==============================================================================
# 3B. APPLY MODE (Direct Copy with Automatic Timestamped Rollback Backup)
# ==============================================================================
if (-not (Test-Path -LiteralPath $TargetPublicHtml)) {
    throw "Target public_html directory not found: $TargetPublicHtml"
}

$rollbackRoot = "C:\xampp\htdocs\BACKUP\PRE_DEPLOY_ROLLBACK_$stamp\public_html"
Write-Host "`n[Step 2/3] Comparing & deploying with automatic rollback backup..." -ForegroundColor Yellow
Write-Host "  Rollback Backup Dir: $rollbackRoot"

$cntNew = 0; $cntUpd = 0; $cntSame = 0
foreach ($rel in $CodeManifest) {
    $src = Join-Path $DevPublicHtml $rel
    $dst = Join-Path $TargetPublicHtml $rel
    $exists = Test-Path -LiteralPath $dst

    if ($exists) {
        $hSrc = (Get-FileHash -LiteralPath $src -Algorithm SHA256).Hash
        $hDst = (Get-FileHash -LiteralPath $dst -Algorithm SHA256).Hash
        if ($hSrc -eq $hDst) {
            Write-Host "  [IDENTICAL] $rel" -ForegroundColor DarkGray
            $cntSame++
            continue
        }
        Write-Host "  [UPDATE]    $rel" -ForegroundColor Yellow
        $cntUpd++
        if (-not $DryRun) {
            $rbDst = Join-Path $rollbackRoot $rel
            $rbParent = Split-Path -Parent $rbDst
            if (-not (Test-Path -LiteralPath $rbParent)) {
                New-Item -ItemType Directory -Path $rbParent -Force | Out-Null
            }
            Copy-Item -LiteralPath $dst -Destination $rbDst -Force
            Copy-Item -LiteralPath $src -Destination $dst -Force
        }
    } else {
        Write-Host "  [NEW]       $rel" -ForegroundColor Green
        $cntNew++
        if (-not $DryRun) {
            $dstParent = Split-Path -Parent $dst
            if (-not (Test-Path -LiteralPath $dstParent)) {
                New-Item -ItemType Directory -Path $dstParent -Force | Out-Null
            }
            Copy-Item -LiteralPath $src -Destination $dst -Force
        }
    }
}

Write-Host "`n[Step 3/3] Deployment Summary" -ForegroundColor Cyan
Write-Host "  New files      : $cntNew"
Write-Host "  Updated files  : $cntUpd"
Write-Host "  Unchanged      : $cntSame"
Write-Host "  Protected data : shared/*.json, config.php, uploads/, sent_emails/, DB tables (100% UNTOUCHED)" -ForegroundColor Green
if ($DryRun) {
    Write-Host "  DRY RUN COMPLETE — No files were modified." -ForegroundColor DarkYellow
} else {
    Write-Host "  DEPLOY COMPLETE — Rollback backup saved at: $rollbackRoot" -ForegroundColor Green
}
