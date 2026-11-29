<?php
declare(strict_types=1);

/**
 * KM CASTILLO ECOSYSTEM — CENTRAL DATABASE CONFIGURATION (HOSTINGER & XAMPP READY)
 * --------------------------------------------------------------------------------
 * You can either:
 *   Option A: Open /KMC_ECO_System/hostinger_setup.php in your browser and enter
 *             your Hostinger MySQL details (saves to hostinger_env.json), OR
 *   Option B: Edit the 4 default values below directly with your Hostinger hPanel
 *             MySQL Database credentials.
 */

const KMC_ENV_FILE = __DIR__ . '/hostinger_env.json';

function kmc_db_credentials(): array {
    // Default credentials (configured for Hostinger deployment, with local XAMPP fallback)
    $defaults = [
        'db_host'   => 'localhost',
        'db_port'   => '3306',
        'db_name'   => 'u893272946_kmc_eco_db',
        'db_user'   => 'u893272946_kmc_eco',
        'db_pass'   => 'Concrete.EcoSystem026!',
        'smtp_host' => 'smtp.hostinger.com',
        'smtp_port' => 465,
        'smtp_user' => 'admin@kmcastillo.com',
        'smtp_pass' => '',
    ];

    if (file_exists(KMC_ENV_FILE)) {
        $raw = @file_get_contents(KMC_ENV_FILE);
        $saved = json_decode((string)$raw, true);
        if (is_array($saved)) {
            $defaults = array_merge($defaults, array_filter($saved, fn($v) => $v !== null && $v !== ''));
            if (array_key_exists('db_pass', $saved)) {
                $defaults['db_pass'] = (string)$saved['db_pass'];
            }
        }
    }
    return $defaults;
}

/**
 * Returns a shared PDO instance connected to the configured MySQL database,
 * or null if the database is not yet reachable (allowing graceful fallback).
 */
function kmc_pdo(bool $throwOnError = false): ?PDO {
    static $pdo = null;
    static $attempted = false;

    if ($pdo instanceof PDO) {
        return $pdo;
    }
    if ($attempted && !$throwOnError) {
        return null;
    }
    $attempted = true;

    $cfg = kmc_db_credentials();
    $dsn = sprintf(
        'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
        $cfg['db_host'],
        $cfg['db_port'] ?? '3306',
        $cfg['db_name']
    );

    try {
        $pdo = new PDO($dsn, $cfg['db_user'], $cfg['db_pass'], [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::ATTR_TIMEOUT            => 5,
        ]);
        kmc_ensure_schema($pdo);
        return $pdo;
    } catch (Throwable $e) {
        // Graceful fallback to local XAMPP kmc_hris if running in a local environment
        $isLocal = in_array($_SERVER['SERVER_NAME'] ?? '', ['localhost', '127.0.0.1'], true)
                || (php_sapi_name() === 'cli' && (stripos(PHP_OS, 'WIN') !== false || is_dir('C:\\xampp')));
        if ($isLocal) {
            try {
                $localPdo = new PDO('mysql:host=localhost;dbname=kmc_hris;charset=utf8mb4', 'root', '', [
                    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES   => false,
                    PDO::ATTR_TIMEOUT            => 3,
                ]);
                kmc_ensure_schema($localPdo);
                $pdo = $localPdo;
                return $pdo;
            } catch (Throwable $e2) {}
        }
        if ($throwOnError) {
            throw $e;
        }
        return null;
    }
}

/**
 * Ensures core ecosystem & HRIS tables exist when connected to MySQL.
 */
function kmc_ensure_schema(PDO $pdo): void {
    static $checked = false;
    if ($checked) return;
    $checked = true;

    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS kmc_state_store (
                store_key VARCHAR(64) NOT NULL PRIMARY KEY,
                payload LONGTEXT NOT NULL,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ");
    } catch (Throwable $e) {
        // Ignore if user has restricted DDL privileges; standard SQL import handles it
    }
}
