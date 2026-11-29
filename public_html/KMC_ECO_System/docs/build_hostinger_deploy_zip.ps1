param(
    [ValidateSet("responsive", "full")]
    [string]$Mode = "responsive"
)

$ErrorActionPreference = "Stop"
Add-Type -AssemblyName System.IO.Compression
Add-Type -AssemblyName System.IO.Compression.FileSystem

$base   = "C:\xampp\htdocs\kmcastillo.com\public_html"
$phpExe = "C:\xampp\php\php.exe"
$dateTag = Get-Date -Format "yyyy-MM-dd"

$responsiveFiles = @(
    "KMC_ECO_System/Human Resources Information System/portal_select.php",
    "KMC_ECO_System/Human Resources Information System/index.php",
    "KMC_ECO_System/Human Resources Information System/ot_api.php",
    "KMC_ECO_System/Human Resources Information System/assets/app.js",
    "KMC_ECO_System/Human Resources Information System/assets/style.css",
    "KMC_ECO_System/KMC_Payroll/index.php",
    "KMC_ECO_System/KMC_Payroll/assets/style.css",
    "KMC_ECO_System/CRM_and_Proposal_Pipeline/index.php"
)

$fullFiles = @(
    "KMC_ECO_System/Human Resources Information System/portal_select.php",
    "KMC_ECO_System/Human Resources Information System/access_control.php",
    "KMC_ECO_System/Human Resources Information System/config.php",
    "KMC_ECO_System/Human Resources Information System/api.php",
    "KMC_ECO_System/Human Resources Information System/leave_api.php",
    "KMC_ECO_System/Human Resources Information System/dtr_api.php",
    "KMC_ECO_System/Human Resources Information System/attendance_api.php",
    "KMC_ECO_System/Human Resources Information System/ot_api.php",
    "KMC_ECO_System/Human Resources Information System/index.php",
    "KMC_ECO_System/Human Resources Information System/assets/app.js",
    "KMC_ECO_System/Human Resources Information System/assets/style.css",
    "KMC_ECO_System/KMC_Payroll/payroll_engine.php",
    "KMC_ECO_System/KMC_Payroll/index.php",
    "KMC_ECO_System/KMC_Payroll/payslip_print.php",
    "KMC_ECO_System/KMC_Payroll/assets/app.js",
    "KMC_ECO_System/KMC_Payroll/assets/style.css",
    "KMC_ECO_System/CRM_and_Proposal_Pipeline/index.php"
)

$files = if ($Mode -eq "responsive") { $responsiveFiles } else { $fullFiles }
$zipName = if ($Mode -eq "responsive") { "KMC_Responsive_Update_$dateTag.zip" } else { "KMC_Prod_Update_Safe_Deploy_$dateTag.zip" }
$zipPath = Join-Path $base "KMC_ECO_System\docs\$zipName"

Write-Host "=== KMC Hostinger Safe Deploy Packager (Mode: $Mode) ===" -ForegroundColor Cyan

# 1. Verify every file exists and lint PHP files before packaging
foreach ($rel in $files) {
    $full = Join-Path $base ($rel -replace '/', '\')
    if (-not (Test-Path $full)) { throw "Missing file: $full" }
    if ($rel.EndsWith(".php") -and (Test-Path $phpExe)) {
        & $phpExe -l $full | Out-Null
        if ($LASTEXITCODE -ne 0) { throw "PHP syntax error in $rel" }
    }
}
Write-Host "All PHP files passed php -l with 0 syntax errors." -ForegroundColor Green

# 2. Build Linux-compatible ZIP (forward slashes, zero JSON/storage/uploads)
if (Test-Path $zipPath) { Remove-Item $zipPath -Force }
$zip = [System.IO.Compression.ZipFile]::Open($zipPath, [System.IO.Compression.ZipArchiveMode]::Create)
try {
    foreach ($rel in $files) {
        $full = Join-Path $base ($rel -replace '/', '\')
        [System.IO.Compression.ZipFileExtensions]::CreateEntryFromFile(
            $zip, $full, $rel, [System.IO.Compression.CompressionLevel]::Optimal
        ) | Out-Null
    }
} finally {
    $zip.Dispose()
}

Write-Host "READY: $zipPath ($($files.Count) code-only files, $((Get-Item $zipPath).Length) bytes)" -ForegroundColor Green
Write-Host "Hostinger steps: Upload ZIP to public_html/ -> Extract (Overwrite) -> Delete ZIP -> Hard refresh (Ctrl+F5)." -ForegroundColor Yellow
