# KMC HRIS — PHP/MySQL edition

Traditional PHP 8 + MySQL implementation of the employee portal. It contains no framework or build step and is intended for XAMPP, Laragon, WAMP, or ordinary Apache/PHP hosting.

## Requirements

- PHP 7.4+ with PDO MySQL, Fileinfo, and sessions
- MySQL 8+ or MariaDB 10.5+
- Apache with `.htaccess` support

## Install with XAMPP

1. Copy the `php-hris` folder to `C:\xampp\htdocs\kmc-hris`.
2. Start Apache and MySQL in the XAMPP Control Panel.
3. Open `http://localhost/phpmyadmin`, select **Import**, and import `database.sql`.
4. If your MySQL username or password differs, update `DB_USER` and `DB_PASS` in `config.php`.
5. Visit `http://localhost/kmc-hris/setup.php` and create the first administrator.
6. Sign in at `http://localhost/kmc-hris/login.php`.

## Main files

- `index.php` — responsive employee/HR dashboard
- `api.php` — authorized profile, employee, and document operations
- `login.php`, `logout.php`, `setup.php` — authentication and first-admin setup
- `forgot.php`, `reset.php` — expiring account-recovery tokens
- `download.php` — authorization-checked document streaming
- `database.sql` — MySQL schema
- `assets/style.css` — complete responsive interface
- `assets/app.js` — dashboard navigation, forms, search, upload, and API calls
- `storage/.htaccess` — blocks direct access to uploaded documents

## Security notes

- Passwords use PHP's `password_hash()` and `password_verify()`.
- Sessions are HTTP-only, SameSite=Lax, strict-mode, and Secure when HTTPS is active.
- All writes use CSRF protection and prepared SQL statements.
- Employee profiles are read-only for employees. Administrators can edit profiles and add or replace JPG or PNG photos up to 5 MB.
- An administrator's own photo is managed through their linked HRIS employee record. Ecosystem accounts match an HRIS record by email when the match is unique.
- Uploaded files are content-type checked, randomly renamed, size limited, and downloaded through an authorization check.
- Sensitive actions are written to `activity_logs`.
- Use HTTPS in production and store `storage/` outside the public web root when your hosting layout allows it.
- Configure SMTP/sendmail for production password-recovery email. On localhost, `forgot.php` displays the test recovery link.

## Backups

Back up both the `kmc_hris` database and the `storage/` directory. Test restoration regularly. Do not copy a live HR database into a public or development environment.
