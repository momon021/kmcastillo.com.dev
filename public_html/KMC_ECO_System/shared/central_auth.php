<?php
declare(strict_types=1);

/**
 * KMC Ecosystem — Unified Central Authentication Bridge (Option B: Single Auth DB)
 *
 * Centralizes authentication, passwords, and active status in `u893272946_kmc_eco_db.users`
 * (using `kmc_access_control_v1` for per-company & per-app permissions), while resolving
 * app-scoped profile rows in `tax_accounting_inventory.users` via `central_user_id` so
 * existing Tire Inventory foreign keys (movements, transfers, audit_logs, biometrics) remain intact.
 */

require_once __DIR__ . '/access_control_helper.php';

if (!function_exists('kmc_central_pdo')) {
    function kmc_central_pdo(): ?PDO {
        static $pdo = null;
        if ($pdo instanceof PDO) {
            return $pdo;
        }
        $host = strtolower($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? 'localhost');
        $isLocal = in_array($host, ['localhost', '127.0.0.1', '::1'], true)
            || strpos($host, 'localhost:') === 0
            || strpos($host, '127.0.0.1:') === 0;

        $dbName = $isLocal ? 'u893272946_kmc_eco_db' : (getenv('ECO_DB_NAME') ?: 'u893272946_kmc_eco_db');
        $dbUser = $isLocal ? 'root' : (getenv('ECO_DB_USER') ?: 'u893272946_kmc_eco_user');
        $dbPass = $isLocal ? '' : (getenv('ECO_DB_PASS') ?: 'KmcEcoSystem2026!');

        try {
            $pdo = new PDO(
                "mysql:host=127.0.0.1;dbname={$dbName};charset=utf8mb4",
                $dbUser,
                $dbPass,
                [
                    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES   => false,
                ]
            );
            return $pdo;
        } catch (Throwable $e) {
            return null;
        }
    }
}

if (!function_exists('kmc_central_ensure_tire_link_column')) {
    function kmc_central_ensure_tire_link_column(PDO $tirePdo): void {
        static $checked = false;
        if ($checked) return;
        $checked = true;
        try {
            $cols = $tirePdo->query('SHOW COLUMNS FROM users')->fetchAll(PDO::FETCH_COLUMN);
            if ($cols && !in_array('central_user_id', $cols, true)) {
                $tirePdo->exec('ALTER TABLE users ADD COLUMN central_user_id INT NULL AFTER id, ADD INDEX idx_central_user_id (central_user_id)');
            }
        } catch (Throwable $e) {}
    }
}

if (!function_exists('kmc_central_authenticate')) {
    /**
     * Authenticate against central `u893272946_kmc_eco_db.users`.
     * Matches exact email, employee_code, or email local-part (e.g. `staff_sunmaru` -> `staff_sunmaru@tire.kmc`).
     * Returns ['ok' => true, 'user' => ...] or ['ok' => false, 'inactive' => bool].
     */
    function kmc_central_authenticate(string $identifier, string $password): array {
        $pdo = kmc_central_pdo();
        if (!$pdo instanceof PDO) {
            return ['ok' => false, 'unavailable' => true];
        }
        $idClean = strtolower(trim($identifier));
        if ($idClean === '' || $password === '') {
            return ['ok' => false];
        }
        try {
            $st = $pdo->prepare('
                SELECT u.id, u.email, u.password_hash, u.role, u.is_active, u.must_change_password,
                       e.id AS employee_id, e.employee_code, e.full_name, e.department, e.position
                FROM users u
                LEFT JOIN employees e ON e.user_id = u.id
                WHERE LOWER(u.email) = ?
                   OR LOWER(COALESCE(e.employee_code, "")) = ?
                   OR LOWER(SUBSTRING_INDEX(u.email, "@", 1)) = ?
                ORDER BY (LOWER(u.email) = ?) DESC
                LIMIT 1
            ');
            $st->execute([$idClean, $idClean, $idClean, $idClean]);
            $row = $st->fetch();
            if (!$row) {
                return ['ok' => false];
            }
            if (!password_verify($password, (string)$row['password_hash'])) {
                return ['ok' => false];
            }
            if (empty($row['is_active'])) {
                return ['ok' => false, 'inactive' => true];
            }
            try {
                $pdo->prepare('UPDATE users SET last_login_at = NOW() WHERE id = ?')->execute([(int)$row['id']]);
            } catch (Throwable $eUp) {}
            return ['ok' => true, 'user' => $row];
        } catch (Throwable $e) {
            return ['ok' => false];
        }
    }
}

if (!function_exists('kmc_central_resolve_tire_profile')) {
    /**
     * Given an authenticated central user, verify Tire Inventory access via `kmc_access_control_v1`
     * and return (or auto-provision) their linked `tax_accounting_inventory.users` profile row.
     */
    function kmc_central_resolve_tire_profile(PDO $tirePdo, array $centralUser): ?array {
        $centralPdo = kmc_central_pdo();
        if (!$centralPdo instanceof PDO) {
            return null;
        }
        kmc_central_ensure_tire_link_column($tirePdo);

        $cid = (int)$centralUser['id'];
        $email = strtolower(trim((string)($centralUser['email'] ?? '')));
        $fullName = (string)($centralUser['full_name'] ?: $email);
        $ecoRole = (string)($centralUser['role'] ?? 'employee');

        $acStore = kmc_ac_load_store($centralPdo);
        $compKey = kmc_ac_user_company_key($cid, $acStore);
        $effApps = kmc_ac_effective_apps(['id' => $cid, 'role' => $ecoRole], $acStore);

        // Super/Developer Admin (`admin` under `kmc_main`) always has Tire Inventory Super_Admin access
        $isDevAdmin = ($ecoRole === 'admin' && $compKey === 'kmc_main');
        $hasTireAccess = $isDevAdmin || !empty($effApps['inventory']);
        if (!$hasTireAccess) {
            return null;
        }

        // Map company_key -> tax_accounting_inventory.companies.id
        $codeMap = ['sun_maru' => 'SUNMARU', 'marpe_logistics' => 'MARPE', 'cmr8' => 'CMR8'];
        $tireCompId = null;
        if (!$isDevAdmin && isset($codeMap[$compKey])) {
            $stC = $tirePdo->prepare('SELECT id FROM companies WHERE UPPER(code) = ? LIMIT 1');
            $stC->execute([$codeMap[$compKey]]);
            $tireCompId = (int)($stC->fetchColumn() ?: 0) ?: null;
        }

        $tireRole = ($isDevAdmin || in_array($ecoRole, ['admin', 'hr'], true)) ? 'Admin' : 'Staff';
        $tireAcc  = $isDevAdmin ? 'Super_Admin' : ($tireRole === 'Admin' ? 'Company_Admin' : 'Full_Access');

        // Look up existing linked profile by central_user_id, email, or username
        $stFind = $tirePdo->prepare('
            SELECT id, branch_id, access_type, permissions
            FROM users
            WHERE central_user_id = ? OR LOWER(email) = ? OR LOWER(username) = ?
            ORDER BY (central_user_id = ?) DESC
            LIMIT 1
        ');
        $stFind->execute([$cid, $email, $email, $cid]);
        $existing = $stFind->fetch();

        if ($existing) {
            $tid = (int)$existing['id'];
            $finalAcc = ($existing['access_type'] === 'Super_Admin' && $isDevAdmin) ? 'Super_Admin' : $tireAcc;
            $tirePdo->prepare("
                UPDATE users
                SET central_user_id = ?, name = ?, email = ?, role = ?, access_type = ?, company_id = COALESCE(?, company_id), status = 'Active'
                WHERE id = ?
            ")->execute([$cid, $fullName, $email, $tireRole, $finalAcc, $tireCompId, $tid]);
        } else {
            $uname = $email !== '' ? $email : ('user_' . $cid);
            $tirePdo->prepare("
                INSERT INTO users (central_user_id, name, username, email, password, role, access_type, company_id, branch_id, status)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, NULL, 'Active')
            ")->execute([
                $cid,
                $fullName,
                $uname,
                $email,
                (string)$centralUser['password_hash'],
                $tireRole,
                $tireAcc,
                $tireCompId,
            ]);
            $tid = (int)$tirePdo->lastInsertId();
        }

        // Return full joined row expected by Tire_Inventory/login.php & login_dispatch.php
        $stFull = $tirePdo->prepare('
            SELECT u.*,
                   b.name AS branch_name, b.code AS branch_code,
                   c.name AS company_name, c.code AS company_code, c.logo AS company_logo
            FROM users u
            LEFT JOIN branches b ON b.id = u.branch_id
            LEFT JOIN companies c ON c.id = u.company_id
            WHERE u.id = ?
            LIMIT 1
        ');
        $stFull->execute([$tid]);
        return $stFull->fetch() ?: null;
    }
}

if (!function_exists('kmc_central_update_password')) {
    function kmc_central_update_password(int $centralUserId, string $newHash): bool {
        $pdo = kmc_central_pdo();
        if (!$pdo instanceof PDO || $centralUserId <= 0) return false;
        try {
            $pdo->prepare('UPDATE users SET password_hash = ?, must_change_password = 0 WHERE id = ?')
                ->execute([$newHash, $centralUserId]);
            return true;
        } catch (Throwable $e) {
            return false;
        }
    }
}
