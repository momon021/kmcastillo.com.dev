<#
.SYNOPSIS
  KMC Ecosystem — Manual Deployment Kit Builder (Starting From New Client Update: f588d25)
.DESCRIPTION
  Packages ONLY the exact files added/modified starting from the New Client Update milestone (commit f588d25)
  through the current HEAD/working tree, lints all PHP and JS files, includes the safe idempotent SQL migration,
  excludes all live environment/JSON/uploads files, and produces a ready-to-upload folder + ZIP archive.
#>
param(
    [string]$BaseCommit = "f588d25~1",
    [string]$OutputRoot = "C:\xampp\htdocs\DEPLOY_PACKAGES"
)

$ErrorActionPreference = "Stop"
$RepoRoot = (Resolve-Path (Join-Path $PSScriptRoot "..")).Path
$PhpExe   = "C:\xampp\php\php.exe"
$Stamp    = Get-Date -Format "yyyyMMdd_HHmmss"
$KitName  = "KMC_CLIENT_UPDATE_DEPLOY_$Stamp"
$KitDir   = Join-Path $OutputRoot $KitName
$UploadDir = Join-Path $KitDir "01_UPLOAD_TO_PUBLIC_HTML"
$SqlDir    = Join-Path $KitDir "02_PHPMYADMIN_SQL"
$ZipPath   = Join-Path $OutputRoot "$KitName.zip"

Write-Host "============================================================" -ForegroundColor Cyan
Write-Host "  KMC ECOSYSTEM — CLIENT UPDATE MANUAL DEPLOYMENT BUILDER" -ForegroundColor Cyan
Write-Host "  Baseline: $BaseCommit -> Current Working Tree" -ForegroundColor Cyan
Write-Host "============================================================" -ForegroundColor Cyan

# 1. Collect changed files since New Client Update (f588d25)
Push-Location $RepoRoot
$prevEap = $ErrorActionPreference
$ErrorActionPreference = "Continue"
try {
    $committed = & git -c core.safecrlf=false diff --name-only $BaseCommit HEAD -- public_html/ 2>$null
    $unstaged  = & git -c core.safecrlf=false diff --name-only -- public_html/ 2>$null
    $staged    = & git -c core.safecrlf=false diff --cached --name-only -- public_html/ 2>$null
    $gitFiles  = @($committed) + @($unstaged) + @($staged) | Where-Object { $_ -and $_.Trim() -ne "" } | Sort-Object -Unique
} finally {
    $ErrorActionPreference = $prevEap
    Pop-Location
}

# Strict safety exclusions (never overwrite production env, live JSON stores, uploads, or sent emails)
$ExcludePatterns = @(
    "hostinger_env\.json$",
    "marketing_module_store\.json$",
    "ecosystem_state\.json$",
    "AUDIT_REPORT\.md$",
    "/uploads/",
    "/sent_emails/"
)

$TargetFiles = @()
foreach ($rel in $gitFiles) {
    $norm = $rel.Replace("\", "/")
    $skip = $false
    foreach ($pat in $ExcludePatterns) {
        if ($norm -match $pat) { $skip = $true; break }
    }
    if (-not $skip) {
        $full = Join-Path $RepoRoot $rel
        if (Test-Path $full -PathType Leaf) {
            $TargetFiles += $norm
        }
    }
}

if ($TargetFiles.Count -eq 0) {
    throw "No deployable files found since $BaseCommit!"
}

New-Item -ItemType Directory -Force -Path $UploadDir | Out-Null
New-Item -ItemType Directory -Force -Path $SqlDir | Out-Null

# 2. Stage files into 01_UPLOAD_TO_PUBLIC_HTML/
$PhpCount = 0
$JsCount  = 0
foreach ($rel in $TargetFiles) {
    $src = Join-Path $RepoRoot $rel
    # Strip leading "public_html/" so folder mirrors Hostinger public_html/ root directly
    $subRel = $rel -replace '^public_html/', ''
    $dst = Join-Path $UploadDir $subRel
    $dstParent = Split-Path $dst -Parent
    if (-not (Test-Path $dstParent)) {
        New-Item -ItemType Directory -Force -Path $dstParent | Out-Null
    }
    Copy-Item -Force $src $dst
    if ($dst -match '\.php$') { $PhpCount++ }
    if ($dst -match '\.js$')  { $JsCount++ }
}
Write-Host "[1/4] Staged $($TargetFiles.Count) updated files ($PhpCount PHP, $JsCount JS) into 01_UPLOAD_TO_PUBLIC_HTML/" -ForegroundColor Green

# 3. Copy safe idempotent SQL migration
$SqlSrc = Join-Path $RepoRoot "scripts\client_update_schema_migration_safe.sql"
$SqlDst = Join-Path $SqlDir "01_client_update_schema_migration_safe.sql"
Copy-Item -Force $SqlSrc $SqlDst

# 4. Syntax verification (PHP -l + node --check)
Write-Host "[2/4] Running PHP syntax lint on $PhpCount staged PHP files..." -ForegroundColor Yellow
$phpErrors = 0
Get-ChildItem -Path $UploadDir -Recurse -Filter "*.php" | ForEach-Object {
    $out = & $PhpExe -l $_.FullName 2>&1
    if ($LASTEXITCODE -ne 0) {
        Write-Host "  PHP ERROR: $($_.FullName)`n$out" -ForegroundColor Red
        $phpErrors++
    }
}
if ($phpErrors -gt 0) { throw "Aborting deploy package: $phpErrors PHP syntax error(s) found!" }
Write-Host "      All $PhpCount PHP files passed syntax lint with 0 errors!" -ForegroundColor Green

if ($JsCount -gt 0) {
    Write-Host "[3/4] Running JS syntax check on $JsCount staged JS file(s)..." -ForegroundColor Yellow
    Get-ChildItem -Path $UploadDir -Recurse -Filter "*.js" | ForEach-Object {
        $out = & node --check $_.FullName 2>&1
        if ($LASTEXITCODE -ne 0) {
            Write-Host "  JS ERROR: $($_.FullName)`n$out" -ForegroundColor Red
            throw "Aborting deploy package: JS syntax error in $($_.FullName)"
        }
    }
    Write-Host "      All $JsCount JS file(s) passed syntax check with 0 errors!" -ForegroundColor Green
}

# 5. Write Manual Deployment Instructions & File Manifest
$ManifestLines = ($TargetFiles | ForEach-Object { "  - " + ($_ -replace '^public_html/', '') }) -join "`r`n"
$Instructions = @"
================================================================================
  KMC ECOSYSTEM — MANUAL DEPLOYMENT INSTRUCTIONS (FROM NEW CLIENT UPDATE)
  Generated: $(Get-Date -Format "yyyy-MM-dd HH:mm:ss")
  Package  : $KitName
================================================================================

STEP 1 — DATABASE MIGRATION (ZERO DATA LOSS, IDEMPOTENT)
  1. Open Hostinger hPanel -> phpMyAdmin -> select your production database.
  2. Click the "Import" tab and upload:
       02_PHPMYADMIN_SQL\01_client_update_schema_migration_safe.sql
  3. Click "Go" — safe to run even if tables/columns already exist.

STEP 2 — UPLOAD UPDATED CODE FILES
  1. Open Hostinger File Manager (or FTP) -> navigate to public_html/
  2. Upload and merge the contents of:
       01_UPLOAD_TO_PUBLIC_HTML\
     directly into public_html/ (overwrite existing code files).
  3. NOTE: Live environment configs (hostinger_env.json), live JSON stores,
     uploaded proofs, and sent emails are EXCLUDED and will NOT be touched.

STEP 3 — POST-UPLOAD VERIFICATION CHECKLIST
  1. Hard-refresh browser (Ctrl + F5) to load updated JS/CSS.
  2. Open Portal Hub -> verify Payables & Disbursement tile + Collection icon.
  3. Open Marketing -> test + Add New Client (RDO optional, auto-selected),
     Proposal with Client Advances, Quick View PDF & Edit Proposal.
  4. Open Billing -> Issue SOA (multiple advances, live email breakdown) &
     verify Inactive clients cannot be billed for retainers.
  5. Open Collection -> verify SOA-Sent gate, Receive Payment, Non-Payment
     actions (Service On Hold / Defaulted), and OR breakdown.
  6. Open Operations -> verify Ticket 360° Assignee + Tasks + Step Handoff,
     Document Archiving compact vault, and Account Manager auto-assignment.

INCLUDED FILES ($($TargetFiles.Count) files):
$ManifestLines
"@
Set-Content -Path (Join-Path $KitDir "00_MANUAL_DEPLOY_INSTRUCTIONS.txt") -Value $Instructions -Encoding UTF8

# 6. Create matching ZIP archive
Write-Host "[4/4] Creating ZIP archive -> $ZipPath ..." -ForegroundColor Yellow
if (Test-Path $ZipPath) { Remove-Item -Force $ZipPath }
Compress-Archive -Path (Join-Path $KitDir "*") -DestinationPath $ZipPath -Force
$ZipKb = [math]::Round((Get-Item $ZipPath).Length / 1KB, 1)

Write-Host ""
Write-Host "SUCCESS! Client-Update Manual Deployment Kit Ready:" -ForegroundColor Green
Write-Host "  Folder : $KitDir"
Write-Host "  ZIP    : $ZipPath ($ZipKb KB)"
Write-Host "  SQL    : $SqlDst"
Write-Host "  Guide  : $(Join-Path $KitDir '00_MANUAL_DEPLOY_INSTRUCTIONS.txt')"
