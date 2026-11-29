<?php
declare(strict_types=1);

/**
 * KMC Ecosystem / HRIS — Permanent (Non-Expiring) Per-User Biometric Authentication Helper
 * -----------------------------------------------------------------------------------------
 * - Each employee/user in `u893272946_kmc_eco_db.users` can enroll their own biometric device
 *   (Android Fingerprint/Face Unlock via APK BiometricPrompt, iOS Face ID/Touch ID, Windows Hello).
 * - Biometric credentials NEVER expire automatically; they remain valid permanently until
 *   explicitly revoked or the user account is deleted/deactivated (`ON DELETE CASCADE`).
 */

function kmc_hris_bio_ensure_table(PDO $pdo): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `hris_biometric_devices` (
                `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                `user_id` INT UNSIGNED NOT NULL,
                `device_id` VARCHAR(120) NOT NULL,
                `token_hash` CHAR(64) NOT NULL,
                `cred_id` VARCHAR(255) NULL,
                `device_name` VARCHAR(160) NULL,
                `is_active` TINYINT(1) NOT NULL DEFAULT 1,
                `last_used_at` DATETIME NULL,
                `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY `uniq_hris_bio_user_device` (`user_id`, `device_id`),
                KEY `idx_hris_bio_device` (`device_id`),
                CONSTRAINT `fk_hris_bio_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
    } catch (Throwable $e) {
        // Fallback without FK if table engine/privileges differ
        try {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS `hris_biometric_devices` (
                    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    `user_id` INT UNSIGNED NOT NULL,
                    `device_id` VARCHAR(120) NOT NULL,
                    `token_hash` CHAR(64) NOT NULL,
                    `cred_id` VARCHAR(255) NULL,
                    `device_name` VARCHAR(160) NULL,
                    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
                    `last_used_at` DATETIME NULL,
                    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    UNIQUE KEY `uniq_hris_bio_user_device` (`user_id`, `device_id`),
                    KEY `idx_hris_bio_device` (`device_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");
        } catch (Throwable $e2) {}
    }
}

/**
 * Enrolls or refreshes a permanent (non-expiring) biometric token for a specific user & device.
 */
function kmc_hris_bio_enroll(PDO $pdo, int $userId, string $deviceId, string $deviceName = '', string $credId = ''): array {
    kmc_hris_bio_ensure_table($pdo);
    $cleanDev = preg_replace('/[^a-zA-Z0-9_\-\.]/', '', trim($deviceId));
    if ($userId < 1 || $cleanDev === '') {
        return ['ok' => false, 'error' => 'Invalid user or device ID.'];
    }
    $rawToken  = bin2hex(random_bytes(32));
    $tokenHash = hash('sha256', $rawToken);
    $devLabel  = substr(trim($deviceName) ?: ($_SERVER['HTTP_USER_AGENT'] ?? 'Mobile Device'), 0, 155);
    $credClean = substr(trim($credId), 0, 250) ?: null;

    $st = $pdo->prepare("
        INSERT INTO `hris_biometric_devices` (`user_id`, `device_id`, `token_hash`, `cred_id`, `device_name`, `is_active`, `last_used_at`)
        VALUES (?, ?, ?, ?, ?, 1, NOW())
        ON DUPLICATE KEY UPDATE
            `token_hash`   = VALUES(`token_hash`),
            `cred_id`      = COALESCE(VALUES(`cred_id`), `cred_id`),
            `device_name`  = VALUES(`device_name`),
            `is_active`    = 1,
            `last_used_at` = NOW()
    ");
    $st->execute([$userId, $cleanDev, $tokenHash, $credClean, $devLabel]);

    return [
        'ok'        => true,
        'user_id'   => $userId,
        'device_id' => $cleanDev,
        'token'     => $rawToken,
        'expires'   => 'never',
    ];
}

/**
 * Verifies a permanent (non-expiring) biometric token for a specific user & device.
 * Never expires by time; only fails if token mismatches, device revoked, or user deleted/inactive.
 */
function kmc_hris_bio_verify(PDO $pdo, string $deviceId, string $rawToken, int $expectedUserId = 0): ?array {
    kmc_hris_bio_ensure_table($pdo);
    $cleanDev = preg_replace('/[^a-zA-Z0-9_\-\.]/', '', trim($deviceId));
    $rawToken = trim($rawToken);
    if ($cleanDev === '' || $rawToken === '') {
        return null;
    }
    $tokenHash = hash('sha256', $rawToken);

    $sql = "
        SELECT u.*, e.id AS employee_id, e.employee_code, e.full_name, e.department, e.position,
               d.id AS bio_row_id, d.cred_id
        FROM `hris_biometric_devices` d
        INNER JOIN `users` u ON u.id = d.user_id
        LEFT JOIN `employees` e ON e.user_id = u.id
        WHERE d.device_id = ?
          AND d.token_hash = ?
          AND d.is_active = 1
          AND u.is_active = 1
    ";
    $params = [$cleanDev, $tokenHash];
    if ($expectedUserId > 0) {
        $sql .= " AND u.id = ?";
        $params[] = $expectedUserId;
    }
    $sql .= " LIMIT 1";

    $st = $pdo->prepare($sql);
    $st->execute($params);
    $row = $st->fetch();
    if (!$row) {
        return null;
    }

    try {
        $pdo->prepare("UPDATE `hris_biometric_devices` SET `last_used_at` = NOW() WHERE `id` = ?")
            ->execute([(int)$row['bio_row_id']]);
    } catch (Throwable $e) {}

    return $row;
}

/**
 * Removes all biometric enrollments for a deleted or deactivated user.
 */
function kmc_hris_bio_revoke_user(PDO $pdo, int $userId): void {
    if ($userId < 1) return;
    try {
        kmc_hris_bio_ensure_table($pdo);
        $pdo->prepare("DELETE FROM `hris_biometric_devices` WHERE `user_id` = ?")->execute([$userId]);
    } catch (Throwable $e) {}
}

/**
 * Ensures the permanent biometric table for Tire Inventory / Super Admin accounts exists.
 */
function kmc_tire_bio_ensure_table(PDO $ecoPdo): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $ecoPdo->exec("
            CREATE TABLE IF NOT EXISTS `tire_biometric_devices` (
                `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                `tire_user_id` INT UNSIGNED NOT NULL,
                `device_id` VARCHAR(120) NOT NULL,
                `token_hash` CHAR(64) NOT NULL,
                `cred_id` VARCHAR(255) NULL,
                `device_name` VARCHAR(160) NULL,
                `is_active` TINYINT(1) NOT NULL DEFAULT 1,
                `last_used_at` DATETIME NULL,
                `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY `uniq_tire_bio_user_device` (`tire_user_id`, `device_id`),
                KEY `idx_tire_bio_device` (`device_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
    } catch (Throwable $e) {}
}

/**
 * Enrolls a permanent (non-expiring) biometric token for a Tire Inventory / Super Admin user.
 */
function kmc_tire_bio_enroll(PDO $ecoPdo, int $tireUserId, string $deviceId, string $deviceName = '', string $credId = ''): array {
    kmc_tire_bio_ensure_table($ecoPdo);
    $cleanDev = preg_replace('/[^a-zA-Z0-9_\-\.]/', '', trim($deviceId));
    if ($tireUserId < 1 || $cleanDev === '') {
        return ['ok' => false, 'error' => 'Invalid user or device ID.'];
    }
    $rawToken  = bin2hex(random_bytes(32));
    $tokenHash = hash('sha256', $rawToken);
    $devLabel  = substr(trim($deviceName) ?: ($_SERVER['HTTP_USER_AGENT'] ?? 'Mobile Device'), 0, 155);
    $credClean = substr(trim($credId), 0, 250) ?: null;

    $st = $ecoPdo->prepare("
        INSERT INTO `tire_biometric_devices` (`tire_user_id`, `device_id`, `token_hash`, `cred_id`, `device_name`, `is_active`, `last_used_at`)
        VALUES (?, ?, ?, ?, ?, 1, NOW())
        ON DUPLICATE KEY UPDATE
            `token_hash`   = VALUES(`token_hash`),
            `cred_id`      = COALESCE(VALUES(`cred_id`), `cred_id`),
            `device_name`  = VALUES(`device_name`),
            `is_active`    = 1,
            `last_used_at` = NOW()
    ");
    $st->execute([$tireUserId, $cleanDev, $tokenHash, $credClean, $devLabel]);

    return [
        'ok'        => true,
        'user_id'   => $tireUserId,
        'device_id' => $cleanDev,
        'token'     => $rawToken,
        'source'    => 'tire',
        'expires'   => 'never',
    ];
}

/**
 * Verifies a permanent (non-expiring) biometric token for a Tire Inventory / Super Admin user.
 */
function kmc_tire_bio_verify(PDO $ecoPdo, PDO $tirePdo, string $deviceId, string $rawToken, int $expectedTireUserId = 0): ?array {
    kmc_tire_bio_ensure_table($ecoPdo);
    $cleanDev = preg_replace('/[^a-zA-Z0-9_\-\.]/', '', trim($deviceId));
    $rawToken = trim($rawToken);
    if ($cleanDev === '' || $rawToken === '') {
        return null;
    }
    $tokenHash = hash('sha256', $rawToken);

    $sql = "SELECT id, tire_user_id, cred_id FROM `tire_biometric_devices` WHERE device_id = ? AND token_hash = ? AND is_active = 1";
    $params = [$cleanDev, $tokenHash];
    if ($expectedTireUserId > 0) {
        $sql .= " AND tire_user_id = ?";
        $params[] = $expectedTireUserId;
    }
    $sql .= " LIMIT 1";

    $st = $ecoPdo->prepare($sql);
    $st->execute($params);
    $devRow = $st->fetch();
    if (!$devRow) {
        return null;
    }

    $stT = $tirePdo->prepare('SELECT u.*, b.name AS branch_name, c.name AS company_name, c.code AS company_code, c.logo AS company_logo FROM users u LEFT JOIN branches b ON b.id = u.branch_id LEFT JOIN companies c ON c.id = u.company_id WHERE u.id = ? AND COALESCE(u.status, "Active") = "Active" LIMIT 1');
    $stT->execute([(int)$devRow['tire_user_id']]);
    $tu = $stT->fetch();
    if (!$tu) {
        return null;
    }

    try {
        $ecoPdo->prepare("UPDATE `tire_biometric_devices` SET `last_used_at` = NOW() WHERE `id` = ?")
            ->execute([(int)$devRow['id']]);
    } catch (Throwable $e) {}

    return $tu;
}
