<?php
declare(strict_types=1);

require __DIR__ . '/config.php';
$u = require_login();
header('Content-Type: application/json');
date_default_timezone_set('Asia/Manila');

function kmc_ensure_holidays_table(PDO $pdo): void {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS company_holidays (
            id INT AUTO_INCREMENT PRIMARY KEY,
            holiday_date DATE NOT NULL,
            name VARCHAR(160) NOT NULL,
            classification ENUM('Regular Holiday','Special Non-Working','Company Event') NOT NULL DEFAULT 'Regular Holiday',
            time_note VARCHAR(80) NULL,
            created_by INT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_holiday_date (holiday_date)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
    $cnt = (int)$pdo->query('SELECT COUNT(*) FROM company_holidays')->fetchColumn();
    if ($cnt === 0) {
        $yr = (int)date('Y');
        $seeds = [
            ["{$yr}-01-01", "New Year's Day", 'Regular Holiday', 'All Day'],
            ["{$yr}-04-09", 'Araw ng Kagitingan', 'Regular Holiday', 'All Day'],
            ["{$yr}-05-01", 'Labor Day', 'Regular Holiday', 'All Day'],
            ["{$yr}-06-12", 'Independence Day', 'Regular Holiday', 'All Day'],
            ["{$yr}-11-30", 'Bonifacio Day', 'Regular Holiday', 'All Day'],
            ["{$yr}-12-08", 'Feast of Immaculate Conception', 'Special Non-Working', 'All Day'],
            ["{$yr}-12-25", 'Christmas Day', 'Regular Holiday', 'All Day'],
            ["{$yr}-12-30", 'Rizal Day', 'Regular Holiday', 'All Day'],
        ];
        $ins = $pdo->prepare('INSERT INTO company_holidays (holiday_date, name, classification, time_note) VALUES (?, ?, ?, ?)');
        foreach ($seeds as $s) {
            $ins->execute($s);
        }
    }
}

try {
    verify_csrf();
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        json_error('Method not allowed', 405);
    }
    if (!is_hr($u)) {
        json_error('Only Level 1 Admin or Level 2 HR can manage the Holiday & Event Calendar.', 403);
    }

    $pdo = db();
    kmc_ensure_holidays_table($pdo);
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'add_holiday') {
        $date  = trim((string)($_POST['holiday_date'] ?? ''));
        $name  = trim((string)($_POST['name'] ?? ''));
        $class = trim((string)($_POST['classification'] ?? 'Regular Holiday'));
        $timeN = trim((string)($_POST['time_note'] ?? 'All Day')) ?: 'All Day';

        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $name === '') {
            json_error('Valid date and holiday/event name are required.', 422);
        }
        if (!in_array($class, ['Regular Holiday', 'Special Non-Working', 'Company Event'], true)) {
            $class = 'Regular Holiday';
        }
        $pdo->prepare('INSERT INTO company_holidays (holiday_date, name, classification, time_note, created_by) VALUES (?, ?, ?, ?, ?)')
            ->execute([$date, substr($name, 0, 160), $class, substr($timeN, 0, 80), (int)($u['id'] ?? 1)]);
        $id = (int)$pdo->lastInsertId();
        audit((int)($u['id'] ?? 1), 'added_holiday', 'company_holidays', (string)$id, "{$date} — {$name} ({$class})");
        echo json_encode(['ok' => true, 'id' => $id, 'message' => "Added \"{$name}\" ({$date}) to the calendar."]);
        exit;
    }

    if ($action === 'delete_holiday') {
        $id = (int)($_POST['holiday_id'] ?? 0);
        if ($id < 1) json_error('Valid holiday ID is required.');
        $pdo->prepare('DELETE FROM company_holidays WHERE id = ?')->execute([$id]);
        audit((int)($u['id'] ?? 1), 'deleted_holiday', 'company_holidays', (string)$id, "Removed holiday/event #{$id}");
        echo json_encode(['ok' => true, 'message' => 'Calendar entry removed.']);
        exit;
    }

    json_error('Invalid holiday action.', 400);
} catch (Throwable $e) {
    json_error('Calendar operation failed: ' . $e->getMessage(), 500);
}
