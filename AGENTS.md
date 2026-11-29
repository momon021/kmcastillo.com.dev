# KM Castillo Tax & Accounting Services (`kmcastillo.com`) — Project Knowledge

This repository contains the local XAMPP development mirror and deployment assets for **KM Castillo Tax & Accounting Services** (`kmcastillo.com`), hosted on **Hostinger** and developed locally on **Windows (XAMPP / Apache + PHP + MySQL)**.

## 1. Repository & Directory Structure

```text
.
├── db_backups/                 # Database backups (never expose publicly)
├── deploy_packages/            # Hostinger deployment zip bundles
├── DO_NOT_UPLOAD_HERE          # Reminder marker (only upload public_html/ to Hostinger)
└── public_html/                # Web root deployed to Hostinger
    ├── .htaccess               # Root Apache security, headers, and stealth routing
    ├── index.php               # Entry point -> requires KMC Website/index.php
    ├── login.php               # Unified portal login UI
    ├── login_dispatch.php      # Centralized multi-system login dispatcher
    ├── KMC Website/            # Public marketing website, contact handler, download page
    ├── Inventory System/       # Standalone client inventory apps
    │   ├── Demo_Inventory/
    │   ├── MainSource_Inventory/
    │   └── Tire_Inventory/
    └── KMC_ECO_System/         # Internal KMC ERP / Business Ecosystem
        ├── shared/             # Core shared PHP helpers, auth, DB config, workflow actions
        ├── docs/               # Changelogs, QA reports, user guides, deploy scripts
        ├── assets/             # Shared CSS/JS/images
        ├── Billing_SOA_and_Collection/
        ├── Bookkeeping_and_Tax_Compliance/
        ├── Client_Onboarding_and_Operations/
        ├── CRM_and_Proposal_Pipeline/
        ├── Human Resources Information System/
        ├── KMC_Billing/
        ├── KMC_Operations/
        ├── KMC_Payroll/
        ├── Meeting_and_Scheduling_System/
        └── Permanent_Archiving_and_Client_Portal/
```

## 2. Routing & Entry Points (`public_html/.htaccess`)

- **Stealth Website Routing:** Requests to `/` or non-existent root paths are silently rewritten to `public_html/KMC Website/` (`index.php` also requires `KMC Website/index.php`).
- **Clean URLs:**
  - `/login` -> `public_html/login.php`
  - `/download_page` -> `public_html/KMC Website/download_page/index.php`
- **Mobile / Legacy App Compatibility Rewrites (do not break):**
  - `/tax_accounting_inventory/*` -> `Inventory System/Tire_Inventory/*`
  - `/GMFOTBS_inventory/*` -> `Inventory System/MainSource_Inventory/*`
- **Direct Passthrough Folders:** `Inventory System`, `KMC_ECO_System`, and `KMC Website` pass through directly.
- **PWA Manifests:** `manifest.json` is explicitly allowed with `application/manifest+json`.
- **Blocked Files:** `.htaccess` denies public web access to `.sql`, `.log`, `.md`, `.txt`, `.sh`, `.bak`, `.conf`, `config.php`, `composer.json`, and `package.json`.

## 3. Authentication & Sessions

- **Timezone:** `Asia/Manila` (`date_default_timezone_set('Asia/Manila')`).
- **Unified Portal Dispatcher (`public_html/login_dispatch.php`):**
  - Routes logins to the appropriate inventory system based on account lookup.
  - Uses isolated session names (`PHPSESSID` for Tire Inventory, `GMFOTBS_SESS` for Main Source Inventory) with `httponly`, `samesite=Lax`, and `secure` when HTTPS is detected.
- **KMC Ecosystem Auth (`public_html/KMC_ECO_System/shared/`):**
  - `central_auth.php` — central authentication logic.
  - `access_control_helper.php` — role/module permissions.
  - `db_config.php` — environment-aware database connection config (XAMPP local vs. Hostinger production).
  - `ecosystem_core.php` & `workflow_actions.php` — core shared ecosystem helpers and cross-module workflows.

## 4. Coding & Security Conventions

- **PHP:** Use `declare(strict_types=1);` in new/updated PHP files where compatible with surrounding code.
- **Database Access:** Always use prepared statements (PDO / parameterized queries). Never interpolate user input directly into SQL strings.
- **Output Escaping:** Escape dynamic HTML output with `htmlspecialchars($val, ENT_QUOTES, 'UTF-8')` to prevent XSS.
- **Folder Names with Spaces:** Several directories contain spaces (e.g., `Inventory System`, `KMC Website`, `Human Resources Information System`). Always quote paths in PHP, `.htaccess`, PowerShell, and URL-encode links properly.
- **Secrets & Production Credentials:**
  - Never hardcode or commit new production passwords, API keys, or Hostinger credentials in plain text.
  - Double-check `db_config.php`, `hostinger_env.json`, and `.sql` dumps before pushing or packaging.
- **Local vs. Hostinger Parity:**
  - Local dev runs on Windows (case-insensitive filesystem), while Hostinger runs on Linux (case-sensitive filesystem). Always match exact filename casing in `require`, `include`, CSS/JS `<link>`/`<script>` tags, and image paths.

## 5. Deployment & Git Workflow

- **Hostinger Deploy:** Only files inside `public_html/` are uploaded to Hostinger (see `public_html/KMC_ECO_System/docs/build_hostinger_deploy_zip.ps1` for safe production packaging).
- **Documentation & Migrations:** Existing user guides, QA reports, changelogs, and safe DB migration scripts live in `public_html/KMC_ECO_System/docs/`. Consult the latest changelog and migration script before modifying database schemas.
- **Git Branch:** `main` tracks `origin/main` (`https://github.com/momon021/kmcastillo.com.dev.git`). Keep commits focused with clear, descriptive messages.
