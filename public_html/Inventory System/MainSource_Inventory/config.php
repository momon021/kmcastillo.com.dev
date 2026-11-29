<?php
declare(strict_types=1);
date_default_timezone_set('Asia/Manila');

// Isolated session for GMFO TBS Inventory (Root-scoped cookie)
if (session_status() !== PHP_SESSION_ACTIVE) {
    if (!headers_sent()) {
        session_name('GMFOTBS_SESS');
        $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['SERVER_PORT'] ?? '') == 443)
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => '/',
            'domain'   => '',
            'secure'   => $isHttps,
            'httponly' => true,
            'samesite' => 'Lax'
        ]);
    }
    session_start();
}

// Fallback Bridge: If user authenticated via centralized login into root session
if (empty($_SESSION['gm_user']) && !empty($_COOKIE['PHPSESSID'])) {
    $currentGMSid = session_id();
    session_write_close();

    session_name('PHPSESSID');
    session_id($_COOKIE['PHPSESSID']);
    session_start();
    $bridgedUser = $_SESSION['gm_user'] ?? null;
    session_write_close();

    session_name('GMFOTBS_SESS');
    session_id($currentGMSid);
    session_start();
    if ($bridgedUser) {
        $_SESSION['gm_user'] = $bridgedUser;
    }
}

$serverHost = strtolower($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? 'localhost');
$isLocalhost = in_array($serverHost, ['localhost', '127.0.0.1', '::1']) || strpos($serverHost, 'localhost:') === 0 || strpos($serverHost, '127.0.0.1:') === 0;
$productionConfigFile = __DIR__.'/config.production.php';
$productionConfig = (!$isLocalhost && is_file($productionConfigFile)) ? require $productionConfigFile : [];

if ($isLocalhost) {
    define('DB_HOST', '127.0.0.1');
    define('DB_NAME', 'gmfotbs_inventory');
    define('DB_USER', 'root');
    define('DB_PASS', '');
    define('DB_AUTO_CREATE', true);
} else {
    define('DB_HOST', $productionConfig['host'] ?? '127.0.0.1');
    define('DB_NAME', $productionConfig['name'] ?? (getenv('GMFO_DB_NAME') ?: 'u893272946_MS_DB'));
    define('DB_USER', $productionConfig['user'] ?? (getenv('GMFO_DB_USER') ?: 'u893272946_MS_user'));
    define('DB_PASS', $productionConfig['pass'] ?? (getenv('GMFO_DB_PASS') ?: 'Concete.ms2026!'));
    define('DB_AUTO_CREATE', false);
}

function db(): PDO {
    static $pdo;
    if ($pdo) return $pdo;
    if (DB_AUTO_CREATE) {
        $root = new PDO('mysql:host='.DB_HOST.';charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
        $root->exec('CREATE DATABASE IF NOT EXISTS `'.str_replace('`','',DB_NAME).'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    }
    $pdo = new PDO('mysql:host='.DB_HOST.';dbname='.DB_NAME.';charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
    install_schema($pdo);
    return $pdo;
}

function install_schema(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS users (id INT AUTO_INCREMENT PRIMARY KEY,name VARCHAR(120),username VARCHAR(80) UNIQUE,password VARCHAR(255),role ENUM('Admin','Staff','Viewer') DEFAULT 'Staff',created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE IF NOT EXISTS skus (id INT AUTO_INCREMENT PRIMARY KEY,sku VARCHAR(80) UNIQUE NOT NULL,family VARCHAR(120),product VARCHAR(180),variant VARCHAR(120),unit_cost DECIMAL(14,2) DEFAULT 0,selling_price DECIMAL(14,2) DEFAULT 0,active TINYINT(1) DEFAULT 1,created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE IF NOT EXISTS periods (id INT AUTO_INCREMENT PRIMARY KEY,name VARCHAR(100),date_from DATE,date_to DATE,is_active TINYINT(1) DEFAULT 0,created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE IF NOT EXISTS opening_counts (id INT AUTO_INCREMENT PRIMARY KEY,period_id INT,sku_id INT,beginning_qty DECIMAL(14,2) DEFAULT 0,actual_ending_qty DECIMAL(14,2) NULL,variance_explanation TEXT NULL,UNIQUE KEY uq_period_sku(period_id,sku_id),FOREIGN KEY(sku_id) REFERENCES skus(id) ON DELETE CASCADE,FOREIGN KEY(period_id) REFERENCES periods(id) ON DELETE CASCADE) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE IF NOT EXISTS production_receipts (id INT AUTO_INCREMENT PRIMARY KEY,production_date DATE,sku_id INT,daily_schedule_ref VARCHAR(100),batch_bmr_no VARCHAR(100),bmr_actual_qty DECIMAL(14,2) DEFAULT 0,qa_release_ref VARCHAR(100),qa_passed_qty DECIMAL(14,2) DEFAULT 0,warehouse_receipt_ref VARCHAR(100),warehouse_accepted_qty DECIMAL(14,2) DEFAULT 0,evidence_status VARCHAR(60),remarks TEXT,created_by INT NULL,created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,FOREIGN KEY(sku_id) REFERENCES skus(id)) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE IF NOT EXISTS sales_deliveries (id INT AUTO_INCREMENT PRIMARY KEY,delivery_date DATE,sku_id INT,distributor_po VARCHAR(100),so_no VARCHAR(100),ordered_qty DECIMAL(14,2) DEFAULT 0,warehouse_release_ref VARCHAR(100),delivered_qty DECIMAL(14,2) DEFAULT 0,pod_ref VARCHAR(120),distributor_received_qty DECIMAL(14,2) DEFAULT 0,invoice_no VARCHAR(100),invoiced_qty DECIMAL(14,2) DEFAULT 0,unit_price DECIMAL(14,2) DEFAULT 0,invoice_amount DECIMAL(14,2) DEFAULT 0,status VARCHAR(50),evidence_status VARCHAR(60),invoice_status VARCHAR(60),distributor_name VARCHAR(180),created_by INT NULL,created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,FOREIGN KEY(sku_id) REFERENCES skus(id)) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE IF NOT EXISTS other_movements (id INT AUTO_INCREMENT PRIMARY KEY,movement_date DATE,sku_id INT,direction ENUM('IN','OUT'),movement_type VARCHAR(100),quantity DECIMAL(14,2) DEFAULT 0,document_reference VARCHAR(120),evidence_status VARCHAR(60),supplier VARCHAR(180),remarks TEXT,created_by INT NULL,created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,FOREIGN KEY(sku_id) REFERENCES skus(id)) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE IF NOT EXISTS audit_log (id BIGINT AUTO_INCREMENT PRIMARY KEY,user_id INT NULL,action VARCHAR(160),details TEXT,created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE IF NOT EXISTS bulk_items (id INT AUTO_INCREMENT PRIMARY KEY,code VARCHAR(80) UNIQUE NOT NULL,name VARCHAR(180) NOT NULL,unit VARCHAR(30) NOT NULL DEFAULT 'kg',standard_cost DECIMAL(14,4) DEFAULT 0,active TINYINT(1) DEFAULT 1,created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE IF NOT EXISTS bulk_receipts (id INT AUTO_INCREMENT PRIMARY KEY,bulk_item_id INT NOT NULL,receipt_date DATE NOT NULL,supplier VARCHAR(180),import_reference VARCHAR(120),lot_number VARCHAR(100) NOT NULL,expiry_date DATE NULL,quantity DECIMAL(16,4) NOT NULL,unit_cost DECIMAL(14,4) DEFAULT 0,evidence_status VARCHAR(60),remarks TEXT,created_by INT NULL,created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,INDEX idx_bulk_lot(bulk_item_id,lot_number),FOREIGN KEY(bulk_item_id) REFERENCES bulk_items(id)) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE IF NOT EXISTS repacking_orders (id INT AUTO_INCREMENT PRIMARY KEY,order_no VARCHAR(80) UNIQUE NOT NULL,repack_date DATE NOT NULL,bulk_receipt_id INT NOT NULL,bulk_issued_qty DECIMAL(16,4) NOT NULL,bulk_used_qty DECIMAL(16,4) NOT NULL,waste_qty DECIMAL(16,4) DEFAULT 0,sample_qty DECIMAL(16,4) DEFAULT 0,reject_qty DECIMAL(16,4) DEFAULT 0,unexplained_variance DECIMAL(16,4) DEFAULT 0,operator_name VARCHAR(120),qa_reference VARCHAR(120),status ENUM('Completed','Draft','Cancelled') DEFAULT 'Completed',remarks TEXT,created_by INT NULL,created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,FOREIGN KEY(bulk_receipt_id) REFERENCES bulk_receipts(id)) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE IF NOT EXISTS repacking_outputs (id INT AUTO_INCREMENT PRIMARY KEY,repacking_order_id INT NOT NULL,sku_id INT NOT NULL,pack_size_base_qty DECIMAL(16,6) NOT NULL,quantity_produced DECIMAL(14,2) NOT NULL,good_quantity DECIMAL(14,2) NOT NULL,bulk_equivalent_qty DECIMAL(16,4) NOT NULL,batch_no VARCHAR(100),expiry_date DATE NULL,FOREIGN KEY(repacking_order_id) REFERENCES repacking_orders(id) ON DELETE CASCADE,FOREIGN KEY(sku_id) REFERENCES skus(id)) ENGINE=InnoDB");
    $prodCols=$pdo->query('SHOW COLUMNS FROM production_receipts')->fetchAll(PDO::FETCH_COLUMN);
    if(!in_array('repacking_order_id',$prodCols,true)) $pdo->exec('ALTER TABLE production_receipts ADD COLUMN repacking_order_id INT NULL AFTER id, ADD INDEX idx_prod_repack(repacking_order_id)');

    // Seed default bulk items if table is empty
    if (!(int)$pdo->query('SELECT COUNT(*) FROM bulk_items')->fetchColumn()) {
        $ins = $pdo->prepare('INSERT INTO bulk_items(code,name,unit,standard_cost,active) VALUES(?,?,?,?,1)');
        $ins->execute(['BULK-FO', 'Bulk Omega-3 Fish Oil Softgels', 'softgels', 0.35]);
        $ins->execute(['BULK-GM', 'Bulk Goat\'s Milk Powder', 'kg', 340.00]);
        $ins->execute(['BULK-TBS', 'Bulk Fipronil Spray Liquid (Tickbuster)', 'liter', 275.00]);
    }
    // Seed initial bulk lots for testing repacking if empty
    if (!(int)$pdo->query('SELECT COUNT(*) FROM bulk_receipts')->fetchColumn()) {
        $bulkMap = $pdo->query('SELECT code, id FROM bulk_items')->fetchAll(PDO::FETCH_KEY_PAIR);
        if (!empty($bulkMap['BULK-TBS'])) {
            $pdo->prepare('INSERT INTO bulk_receipts(bulk_item_id,receipt_date,supplier,import_reference,lot_number,expiry_date,quantity,unit_cost,evidence_status,remarks) VALUES(?,?,?,?,?,?,?,?,?,?)')
                ->execute([$bulkMap['BULK-TBS'], '2026-08-01', 'Amchem Marketing / Sogomi', 'IMP-TBS-2026-01', 'LOT-TBS-BULK-01', '2028-08-01', 1000.00, 275.00, 'COMPLETE', 'Imported bulk fipronil liquid for repacking into 100mL, 200mL, 500mL, 1000mL']);
        }
        if (!empty($bulkMap['BULK-GM'])) {
            $pdo->prepare('INSERT INTO bulk_receipts(bulk_item_id,receipt_date,supplier,import_reference,lot_number,expiry_date,quantity,unit_cost,evidence_status,remarks) VALUES(?,?,?,?,?,?,?,?,?,?)')
                ->execute([$bulkMap['BULK-GM'], '2026-08-01', 'Dairy Global Import Corp', 'IMP-GM-2026-01', 'LOT-GM-BULK-01', '2027-12-31', 500.00, 340.00, 'COMPLETE', 'Imported bulk goat milk powder for repacking into 100g, 200g, 600g']);
        }
        if (!empty($bulkMap['BULK-FO'])) {
            $pdo->prepare('INSERT INTO bulk_receipts(bulk_item_id,receipt_date,supplier,import_reference,lot_number,expiry_date,quantity,unit_cost,evidence_status,remarks) VALUES(?,?,?,?,?,?,?,?,?,?)')
                ->execute([$bulkMap['BULK-FO'], '2026-08-01', 'Ocean Health Nutrition Ltd', 'IMP-FO-2026-01', 'LOT-FO-BULK-01', '2028-06-30', 250000.00, 0.35, 'COMPLETE', 'Imported bulk softgels for repacking into 30SG, 100SG, 500SG']);
        }
    }
}
function h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function require_login(): void { if (empty($_SESSION['gm_user'])) { header('Location: ../../login.php'); exit; } }
function csrf(): string { if (empty($_SESSION['csrf'])) $_SESSION['csrf']=bin2hex(random_bytes(24)); return $_SESSION['csrf']; }
function verify_csrf(): void { if (!hash_equals($_SESSION['csrf']??'', $_POST['csrf']??'')) throw new RuntimeException('Your session expired. Please retry.'); }
function audit(PDO $pdo,string $action,string $details=''): void { $pdo->prepare('INSERT INTO audit_log(user_id,action,details) VALUES(?,?,?)')->execute([$_SESSION['gm_user']['id']??null,$action,$details]); }
function n($v): float { return is_numeric($v) ? (float)$v : 0.0; }
function has_text(string $haystack,string $needle): bool { return strpos($haystack,$needle)!==false; }
