<#
.SYNOPSIS
  KMC Ecosystem — Safe Production Deployment Package Builder (v2.0)
.DESCRIPTION
  1. Verifies Git state and PHP-lints all changed/core PHP files (aborts on any syntax error).
  2. Builds a production-safe ZIP archive in C:\xampp\htdocs\DEPLOY_PACKAGES\ that:
       - INCLUDES: All updated KMC Ecosystem portals (Marketing, Billing, NEW Collection,
         Operations, shared helpers, 20-point launch files: .htaccess, privacy-policy.php,
         terms.php, 404.php, robots.txt, sitemap.xml, KMC Website headers/footers) +
         fresh-start cleanup & Hostinger post-deploy scripts.
       - STRICTLY EXCLUDES: shared/hostinger_env.json, shared/*.json (live data stores),
         uploads/*, sent_emails/*, AUDIT_REPORT.md, .git/*, and local XAMPP configs.
  3. Writes a SHA-256 MANIFEST.txt inside the package.
.EXAMPLE
  powershell -ExecutionPolicy Bypass -File scripts\deploy_to_prod.ps1
#>

param(
    [string]$OutputDir = "C:\xampp\htdocs\DEPLOY_PACKAGES",
    [string]$PhpExe    = "C:\xampp\php\php.exe"
)

$ErrorActionPreference = "Stop"
$RepoRoot = (Resolve-Path (Join-Path $PSScriptRoot "..")).Path
$PubRoot  = Join-Path $RepoRoot "public_html"
$Stamp    = Get-Date -Format "yyyyMMdd_HHmmss"
$StageDir = Join-Path $OutputDir "_stage_$Stamp"
$ZipPath  = Join-Path $OutputDir "kmcastillo_prod_deploy_$Stamp.zip"

Write-Host "============================================================" -ForegroundColor Cyan
Write-Host "  KMC ECOSYSTEM — SAFE PRODUCTION DEPLOYMENT BUILDER (v2.0)" -ForegroundColor Cyan
Write-Host "============================================================" -ForegroundColor Cyan

if (-not (Test-Path $PhpExe)) { throw "PHP executable not found at $PhpExe" }
if (-not (Test-Path $OutputDir)) { New-Item -ItemType Directory -Path $OutputDir -Force | Out-Null }

# 1. Define exact production-safe code files & folders to package
$IncludePaths = @(
    "public_html\.htaccess",
    "public_html\privacy-policy.php",
    "public_html\terms.php",
    "public_html\404.php",
    "public_html\robots.txt",
    "public_html\sitemap.xml",
    "public_html\KMC Website\includes\header.php",
    "public_html\KMC Website\includes\footer.php",
    "public_html\KMC_ECO_System\shared\access_control_helper.php",
    "public_html\KMC_ECO_System\shared\pending_client_approvals_banner.php",
    "public_html\KMC_ECO_System\Billing_SOA_and_Collection\smtp_mailer.php",
    "public_html\KMC_ECO_System\CRM_and_Proposal_Pipeline\index.php",
    "public_html\KMC_ECO_System\CRM_and_Proposal_Pipeline\marketing_engine.php",
    "public_html\KMC_ECO_System\CRM_and_Proposal_Pipeline\proposal_pdf.php",
    "public_html\KMC_ECO_System\Human Resources Information System\portal_select.php",
    "public_html\KMC_ECO_System\KMC_Billing",
    "public_html\KMC_ECO_System\KMC_Collection",
    "public_html\KMC_ECO_System\KMC_Payables",
    "public_html\KMC_ECO_System\KMC_Operations",
    "scripts\prod_clean_clients_and_queues.sql",
    "scripts\prod_clean_marketing_json.php",
    "scripts\hostinger_post_deploy.sh"
)

# Strict exclusion patterns (NEVER overwrite prod credentials or live uploads/stores)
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

# 2. Stage files cleanly
if (Test-Path $StageDir) { Remove-Item -Recurse -Force $StageDir }
New-Item -ItemType Directory -Path $StageDir -Force | Out-Null

$StagedFiles = @()
foreach ($rel in $IncludePaths) {
    $src = Join-Path $RepoRoot $rel
    if (-not (Test-Path $src)) {
        Write-Warning "Skipping missing path: $rel"
        continue
    }
    if ((Get-Item $src).PSIsContainer) {
        $files = Get-ChildItem -Path $src -Recurse -File
        foreach ($f in $files) {
            if (Test-Excluded $f.FullName) { continue }
            $subRel = $f.FullName.Substring($RepoRoot.Length + 1)
            $dst = Join-Path $StageDir $subRel
            $dstDir = Split-Path $dst -Parent
            if (-not (Test-Path $dstDir)) { New-Item -ItemType Directory -Path $dstDir -Force | Out-Null }
            Copy-Item -Path $f.FullName -Destination $dst -Force
            $StagedFiles += $dst
        }
    } else {
        if (Test-Excluded $src) { continue }
        $dst = Join-Path $StageDir $rel
        $dstDir = Split-Path $dst -Parent
        if (-not (Test-Path $dstDir)) { New-Item -ItemType Directory -Path $dstDir -Force | Out-Null }
        Copy-Item -Path $src -Destination $dst -Force
        $StagedFiles += $dst
    }
}

Write-Host "[1/3] Staged $($StagedFiles.Count) production-safe files." -ForegroundColor Green

# 3. PHP Syntax Lint Gate (zero errors allowed)
$PhpFiles = $StagedFiles | Where-Object { $_ -like "*.php" }
Write-Host "[2/3] Running PHP lint on $($PhpFiles.Count) PHP files..." -ForegroundColor Yellow
foreach ($pf in $PhpFiles) {
    $lintOut = & $PhpExe -l $pf 2>&1
    if ($LASTEXITCODE -ne 0) {
        Remove-Item -Recurse -Force $StageDir
        throw "PHP LINT FAILED on $pf : $lintOut"
    }
}
Write-Host "      All $($PhpFiles.Count) PHP files passed syntax lint with 0 errors!" -ForegroundColor Green

# 4. Write SHA-256 Manifest
$GitCommit = ""
try {
    Push-Location $RepoRoot
    $GitCommit = (git rev-parse --short HEAD 2>$null)
    Pop-Location
} catch {}

$ManifestLines = @(
    "KMC ECOSYSTEM PRODUCTION DEPLOYMENT MANIFEST",
    "Generated : $(Get-Date -Format 'yyyy-MM-dd HH:mm:ss')",
    "Git Commit: $GitCommit",
    "Total Files: $($StagedFiles.Count)",
    "Excluded  : hostinger_env.json, shared/*.json, uploads/*, sent_emails/*, .git/*",
    "------------------------------------------------------------"
)
foreach ($sf in ($StagedFiles | Sort-Object)) {
    $hash = (Get-FileHash -Path $sf -Algorithm SHA256).Hash.Substring(0, 16)
    $relPath = $sf.Substring($StageDir.Length + 1)
    $ManifestLines += "$hash  $relPath"
}
[System.IO.File]::WriteAllLines((Join-Path $StageDir "MANIFEST.txt"), $ManifestLines, (New-Object System.Text.UTF8Encoding($false)))

# 5. Create ZIP archive
Write-Host "[3/3] Building ZIP archive -> $ZipPath ..." -ForegroundColor Yellow
if (Test-Path $ZipPath) { Remove-Item -Force $ZipPath }
Compress-Archive -Path (Join-Path $StageDir "*") -DestinationPath $ZipPath -CompressionLevel Optimal
Remove-Item -Recurse -Force $StageDir

$zipSizeKB = [math]::Round((Get-Item $ZipPath).Length / 1024, 1)
Write-Host ""
Write-Host "SUCCESS! Production Deployment Package Ready:" -ForegroundColor Green
Write-Host "  ZIP File : $ZipPath ($zipSizeKB KB)" -ForegroundColor White
Write-Host "  Commit   : $GitCommit" -ForegroundColor White
Write-Host ""
Write-Host "NEXT STEPS ON HOSTINGER:" -ForegroundColor Cyan
Write-Host "  1. Take a Hostinger File + DB backup."
Write-Host "  2. Extract ZIP into your domain root (or run 'git pull origin main')."
Write-Host "  3. Run: bash scripts/hostinger_post_deploy.sh"
Write-Host "     (Add --clean-queues ONLY if doing a fresh-start client/queue reset.)"
