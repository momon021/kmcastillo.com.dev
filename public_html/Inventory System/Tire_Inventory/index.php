<?php
require_once 'config.php';

// Self-contained compatibility helpers (works even if Hostinger config.php is from an earlier version)
if (!function_exists('ensure_user_schema')) {
    function ensure_user_schema(PDO $pdo): void {
        if (!empty($_SESSION['schema_v3_checked'])) return;
        try {
            $cols = $pdo->query("SHOW COLUMNS FROM users")->fetchAll(PDO::FETCH_COLUMN);
            if ($cols) {
                if (!in_array('email', $cols, true)) {
                    try { $pdo->exec("ALTER TABLE users ADD COLUMN email VARCHAR(150) NULL AFTER username"); } catch (Throwable $e) {}
                }
                if (!in_array('access_type', $cols, true)) {
                    try { $pdo->exec("ALTER TABLE users ADD COLUMN access_type VARCHAR(40) NOT NULL DEFAULT 'Full_Access' AFTER role"); } catch (Throwable $e) {}
                }
                if (!in_array('permissions', $cols, true)) {
                    try { $pdo->exec("ALTER TABLE users ADD COLUMN permissions TEXT NULL AFTER access_type"); } catch (Throwable $e) {}
                }
                if (!in_array('status', $cols, true)) {
                    try { $pdo->exec("ALTER TABLE users ADD COLUMN status ENUM('Active','Inactive') NOT NULL DEFAULT 'Active' AFTER branch_id"); } catch (Throwable $e) {}
                }
                if (!in_array('current_session_id', $cols, true)) {
                    try { $pdo->exec("ALTER TABLE users ADD COLUMN current_session_id VARCHAR(128) NULL AFTER status"); } catch (Throwable $e) {}
                }
                $_SESSION['schema_v3_checked'] = true;
            }
        } catch (Throwable $e) {}
    }
}
if (!function_exists('default_user_permissions')) {
    function default_user_permissions(string $role = 'Staff', string $accessType = 'Full_Access'): array {
        if ($role === 'Admin' || $accessType === 'Company_Admin') {
            return ['catalog' => 1, 'stock_in' => 1, 'stock_out' => 1, 'transfers' => 1, 'adjustments' => 1, 'reports' => 1];
        }
        if ($accessType === 'Reports_Only') {
            return ['catalog' => 0, 'stock_in' => 0, 'stock_out' => 0, 'transfers' => 0, 'adjustments' => 0, 'reports' => 1];
        }
        return ['catalog' => 1, 'stock_in' => 1, 'stock_out' => 1, 'transfers' => 1, 'adjustments' => 1, 'reports' => 1];
    }
}
if (!function_exists('parse_user_permissions')) {
    function parse_user_permissions(?string $json, string $role = 'Staff', string $accessType = 'Full_Access'): array {
        $defaults = default_user_permissions($role, $accessType);
        if ($role === 'Admin' || $accessType === 'Reports_Only' || !$json) return $defaults;
        $decoded = json_decode($json, true);
        if (!is_array($decoded)) return $defaults;
        foreach ($defaults as $k => $v) {
            $defaults[$k] = !empty($decoded[$k]) ? 1 : 0;
        }
        return $defaults;
    }
}
if (!function_exists('user_can')) {
    function user_can(string $permKey): bool {
        if (is_admin()) return true;
        $u = current_user();
        $perms = $u['permissions'] ?? default_user_permissions($u['role'] ?? 'Staff', $u['access_type'] ?? 'Full_Access');
        if (is_string($perms)) {
            $perms = parse_user_permissions($perms, $u['role'] ?? 'Staff', $u['access_type'] ?? 'Full_Access');
        }
        return !empty($perms[$permKey]);
    }
}
if (!function_exists('is_branch_allowed')) {
    function is_branch_allowed(PDO $pdo, int $branchId): bool {
        if ($branchId <= 0) return false;
        $u = current_user();
        if (is_superadmin() || (is_admin() && empty($u['company_id']))) return true;
        if (!empty($u['branch_id'])) return (int)$u['branch_id'] === $branchId;
        if (!empty($u['company_id'])) {
            $st = $pdo->prepare('SELECT company_id FROM branches WHERE id = ?');
            $st->execute([$branchId]);
            return (int)$st->fetchColumn() === (int)$u['company_id'];
        }
        return false;
    }
}

// Background Admin Alerts Endpoint (TIRE-G1: Strictly requires authenticated Admin session OR pre-registered Admin device)
if (isset($_GET['admin_bg_alerts'])) {
    header('Content-Type: application/json; charset=UTF-8');
    $pdo = db();
    $deviceId = trim($_GET['device_id'] ?? '');

    $isAuthorized = false;
    if (function_exists('is_admin') && is_admin()) {
        $isAuthorized = true;
    } elseif ($deviceId !== '') {
        try {
            $stDev = $pdo->prepare("
                SELECT d.id
                FROM admin_alert_devices d
                JOIN users u ON u.id = d.user_id
                WHERE d.device_id = ? AND d.is_active = 1 AND u.role = 'Admin' AND u.status = 'Active'
                LIMIT 1
            ");
            $stDev->execute([$deviceId]);
            $devRow = $stDev->fetch();
            if ($devRow) {
                $isAuthorized = true;
                $pdo->prepare("UPDATE admin_alert_devices SET last_seen_at = NOW() WHERE id = ?")->execute([(int)$devRow['id']]);
            }
        } catch (Throwable $e) {}
    }

    if (!$isAuthorized) {
        http_response_code(401);
        echo json_encode(['success' => false, 'message' => 'Unauthorized: Active Administrator session or registered Admin device required.']);
        exit;
    }

    // Optional Instant Test Ping
    if (isset($_GET['test'])) {
        echo json_encode([
            'success'             => true,
            'total_action_needed' => 1,
            'pending_adjustments' => 1,
            'pending_transfers'   => 0,
            'latest_alert'        => [
                'title'     => 'KM Castillo • Alert Test',
                'message'   => 'Background notification service is active and communicating with the server.',
                'url'       => 'index.php?page=dashboard',
                'timestamp' => time()
            ],
            'server_time'         => time()
        ]);
        exit;
    }

    // 1. Fetch pending stock adjustments
    $pendingAdjustments = 0;
    $latestAdj = null;
    try {
        $stAdj = $pdo->query("
            SELECT sa.id, sa.adjustment_no, sa.adjustment_type, sa.quantity, sa.requested_at,
                   b.name AS branch_name, c.name AS company_name, i.brand, i.tire_size
            FROM stock_adjustments sa
            JOIN branches b ON b.id = sa.branch_id
            JOIN companies c ON c.id = b.company_id
            JOIN items i ON i.id = sa.item_id
            WHERE sa.status = 'Pending'
            ORDER BY sa.requested_at DESC
        ");
        $adjList = $stAdj->fetchAll();
        $pendingAdjustments = count($adjList);
        if ($pendingAdjustments > 0) {
            $latestAdj = $adjList[0];
        }
    } catch (Throwable $e) {}

    // 2. Fetch pending transfers
    $pendingTransfers = 0;
    $latestTrf = null;
    try {
        $stTrf = $pdo->query("
            SELECT t.id, t.transfer_no, t.quantity, t.created_at,
                   fb.name AS from_branch, tb.name AS to_branch,
                   fc.name AS from_company, tc.name AS to_company,
                   i.brand, i.tire_size
            FROM transfers t
            JOIN branches fb ON fb.id = t.from_branch_id
            JOIN branches tb ON tb.id = t.to_branch_id
            JOIN companies fc ON fc.id = fb.company_id
            JOIN companies tc ON tc.id = tb.company_id
            JOIN items i ON i.id = t.item_id
            WHERE t.status = 'Pending'
            ORDER BY t.created_at DESC
        ");
        $trfList = $stTrf->fetchAll();
        $pendingTransfers = count($trfList);
        if ($pendingTransfers > 0) {
            $latestTrf = $trfList[0];
        }
    } catch (Throwable $e) {}

    $totalActions = $pendingAdjustments + $pendingTransfers;
    $latestAlert = null;

    if ($totalActions > 0) {
        $alertTitle = 'KM Castillo • Action Required (' . $totalActions . ')';
        $alertMsg = '';
        $alertUrl = 'index.php?page=dashboard';
        $alertTs = time();

        if ($latestAdj && $latestTrf) {
            $adjTs = strtotime($latestAdj['requested_at'] ?? 'now');
            $trfTs = strtotime($latestTrf['created_at'] ?? 'now');
            if ($adjTs >= $trfTs) {
                $alertMsg = 'Stock Adjustment ' . $latestAdj['adjustment_no'] . ' (' . $latestAdj['company_name'] . '): ' . $latestAdj['adjustment_type'] . ' ' . $latestAdj['quantity'] . ' pcs needs approval.';
                $alertUrl = 'index.php?page=adjustments';
                $alertTs = $adjTs;
            } else {
                $alertMsg = 'Transfer ' . $latestTrf['transfer_no'] . ' (' . $latestTrf['from_company'] . '): ' . $latestTrf['quantity'] . ' pcs in transit to ' . $latestTrf['to_branch'] . '.';
                $alertUrl = 'index.php?page=transfers';
                $alertTs = $trfTs;
            }
        } elseif ($latestAdj) {
            $alertMsg = 'Stock Adjustment ' . $latestAdj['adjustment_no'] . ' (' . $latestAdj['company_name'] . '): ' . $latestAdj['adjustment_type'] . ' ' . $latestAdj['quantity'] . ' pcs needs approval.';
            $alertUrl = 'index.php?page=adjustments';
            $alertTs = strtotime($latestAdj['requested_at'] ?? 'now');
        } elseif ($latestTrf) {
            $alertMsg = 'Transfer ' . $latestTrf['transfer_no'] . ' (' . $latestTrf['from_company'] . '): ' . $latestTrf['quantity'] . ' pcs in transit to ' . $latestTrf['to_branch'] . '.';
            $alertUrl = 'index.php?page=transfers';
            $alertTs = strtotime($latestTrf['created_at'] ?? 'now');
        }

        $latestAlert = [
            'title'     => $alertTitle,
            'message'   => $alertMsg,
            'url'       => $alertUrl,
            'timestamp' => $alertTs
        ];
    } else {
        // 3. Fallback: Check for latest Stock In / Stock Out movement within last 24h
        try {
            $stMov = $pdo->query("
                SELECT m.id, m.movement_type, m.quantity, m.reference_no, m.created_at,
                       b.name AS branch_name, c.name AS company_name, i.brand, i.tire_size,
                       u.name AS user_name
                FROM movements m
                JOIN branches b ON b.id = m.branch_id
                JOIN companies c ON c.id = b.company_id
                JOIN items i ON i.id = m.item_id
                LEFT JOIN users u ON u.id = m.user_id
                ORDER BY m.created_at DESC
                LIMIT 1
            ");
            $latestMov = $stMov->fetch();
            if ($latestMov) {
                $movTs = strtotime($latestMov['created_at'] ?? 'now');
                if ((time() - $movTs) < 86400) {
                    $totalActions = 1;
                    $latestAlert = [
                        'title'     => 'KM Castillo • ' . $latestMov['company_name'],
                        'message'   => 'Stock ' . $latestMov['movement_type'] . ': ' . $latestMov['quantity'] . ' pcs (' . $latestMov['brand'] . ' ' . $latestMov['tire_size'] . ') at ' . $latestMov['branch_name'] . ($latestMov['user_name'] ? ' by ' . $latestMov['user_name'] : '') . '.',
                        'url'       => 'index.php?page=reports',
                        'timestamp' => $movTs
                    ];
                }
            }
        } catch (Throwable $e) {}
    }

    echo json_encode([
        'success'             => true,
        'total_action_needed' => $totalActions,
        'pending_adjustments' => $pendingAdjustments,
        'pending_transfers'   => $pendingTransfers,
        'latest_alert'        => $latestAlert,
        'server_time'         => time()
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

// Device registration for Web Push and APK background alerts
if (isset($_REQUEST['register_admin_device'])) {
    header('Content-Type: application/json; charset=UTF-8');
    header('Access-Control-Allow-Origin: *');
    $pdo = db();
    $deviceId = trim($_REQUEST['device_id'] ?? '');
    $deviceType = trim($_REQUEST['device_type'] ?? 'android_apk');
    $pushEndpoint = trim($_REQUEST['push_endpoint'] ?? '');
    $pushKeys = trim($_REQUEST['push_keys'] ?? '');
    $deviceName = trim($_REQUEST['device_name'] ?? '');
    $u = function_exists('current_user') ? current_user() : null;
    $userId = !empty($u['id']) ? (int)$u['id'] : null;

    if ($deviceId !== '') {
        try {
            $st = $pdo->prepare("
                INSERT INTO admin_alert_devices (device_id, user_id, device_type, device_name, push_endpoint, push_keys, is_active, last_seen_at)
                VALUES (?, ?, ?, ?, ?, ?, 1, NOW())
                ON DUPLICATE KEY UPDATE 
                    user_id = COALESCE(VALUES(user_id), user_id),
                    device_type = VALUES(device_type),
                    device_name = COALESCE(NULLIF(VALUES(device_name), ''), device_name),
                    push_endpoint = COALESCE(NULLIF(VALUES(push_endpoint), ''), push_endpoint),
                    push_keys = COALESCE(NULLIF(VALUES(push_keys), ''), push_keys),
                    is_active = 1,
                    last_seen_at = NOW()
            ");
            $st->execute([$deviceId, $userId, $deviceType, $deviceName, $pushEndpoint, $pushKeys]);
            echo json_encode(['success' => true, 'message' => 'Device successfully registered for lock-screen push alerts.']);
            exit;
        } catch (Throwable $e) {
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
            exit;
        }
    }
    echo json_encode(['success' => false, 'message' => 'Missing device ID.']);
    exit;
}

// Apple iOS (16.4+) & Browser Web Push Registration
if (isset($_REQUEST['register_web_push'])) {
    header('Content-Type: application/json; charset=UTF-8');
    header('Access-Control-Allow-Origin: *');
    $pdo = db();
    $rawInput = file_get_contents('php://input');
    $inputData = json_decode($rawInput, true) ?: $_REQUEST;

    $endpoint = trim($inputData['endpoint'] ?? '');
    $p256dh   = trim($inputData['keys']['p256dh'] ?? ($inputData['p256dh'] ?? ''));
    $auth     = trim($inputData['keys']['auth'] ?? ($inputData['auth'] ?? ''));
    $devType  = trim($inputData['device_type'] ?? 'ios_pwa');
    $devName  = trim($inputData['device_name'] ?? 'Apple Device');
    $devId    = trim($inputData['device_id'] ?? ('ios_' . substr(md5($endpoint), 0, 16)));

    $u = function_exists('current_user') ? current_user() : null;
    $userId = !empty($u['id']) ? (int)$u['id'] : null;

    if ($endpoint !== '' && $p256dh !== '' && $auth !== '') {
        $pushKeys = json_encode(['p256dh' => $p256dh, 'auth' => $auth]);
        try {
            $st = $pdo->prepare("
                INSERT INTO admin_alert_devices (device_id, user_id, device_type, device_name, push_endpoint, push_keys, is_active, last_seen_at)
                VALUES (?, ?, ?, ?, ?, ?, 1, NOW())
                ON DUPLICATE KEY UPDATE 
                    user_id = COALESCE(VALUES(user_id), user_id),
                    device_type = VALUES(device_type),
                    device_name = COALESCE(NULLIF(VALUES(device_name), ''), device_name),
                    push_endpoint = VALUES(push_endpoint),
                    push_keys = VALUES(push_keys),
                    is_active = 1,
                    last_seen_at = NOW()
            ");
            $st->execute([$devId, $userId, $devType, $devName, $endpoint, $pushKeys]);

            // Dispatch instant welcome notification to confirm subscription
            require_once __DIR__ . '/includes/web_push.php';
            kmc_send_web_push([
                'endpoint' => $endpoint,
                'keys'     => ['p256dh' => $p256dh, 'auth' => $auth]
            ], [
                'title'   => 'KM Castillo • Lock-Screen Connected',
                'message' => 'Real-time push alerts are now active for your iPhone!',
                'url'     => 'index.php?page=dashboard'
            ]);

            echo json_encode(['success' => true, 'message' => 'Apple Web Push subscribed successfully.']);
            exit;
        } catch (Throwable $e) {
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
            exit;
        }
    }
    echo json_encode(['success' => false, 'message' => 'Invalid push subscription payload.']);
    exit;
}

// Instant Test Push Trigger for Admins
if (isset($_REQUEST['send_test_push'])) {
    header('Content-Type: application/json; charset=UTF-8');
    require_once __DIR__ . '/includes/web_push.php';
    $delivered = kmc_dispatch_admin_push(
        'KM Castillo • Test Push',
        'Testing Lock-Screen Push: Your iPhone push notifications are working properly! (' . date('h:i A') . ')',
        'index.php?page=dashboard'
    );
    echo json_encode([
        'success'         => true,
        'delivered_count' => $delivered,
        'message'         => $delivered > 0 
            ? "Test push sent to $delivered active device(s)!" 
            : "No active Apple Web Push subscriptions found. Please enable iPhone push alerts first."
    ]);
    exit;
}

require_login();
verify_csrf();

$pdo = db();
ensure_user_schema($pdo);
if (empty($_SESSION['branches_v9_synced'])) {
    try {
        $pdo->exec("UPDATE companies SET logo = 'assets/images/marpe.png' WHERE UPPER(code) = 'MARPE' OR UPPER(name) LIKE '%MARPE%' OR logo LIKE '%marpe_%'");
        foreach (['marpe_badge.png', 'marpe_cropped.png', 'marpe_logo.png', 'marpe_logo.svg', 'marpe_transparent.png'] as $oldMarpeLogo) {
            $oldLogoPath = __DIR__ . '/assets/images/' . $oldMarpeLogo;
            if (is_file($oldLogoPath)) {
                @unlink($oldLogoPath);
            }
        }
        $movCols = $pdo->query("SHOW COLUMNS FROM movements")->fetchAll(PDO::FETCH_COLUMN);
        if ($movCols) {
            if (!in_array('po_number', $movCols, true)) {
                $pdo->exec("ALTER TABLE movements ADD COLUMN po_number VARCHAR(80) NULL AFTER reference_no");
            }
            if (!in_array('attachment_path', $movCols, true)) {
                $pdo->exec("ALTER TABLE movements ADD COLUMN attachment_path VARCHAR(255) NULL AFTER po_number");
            }
        }

        $compMap = [];
        foreach ($pdo->query("SELECT id, UPPER(code) AS ucode FROM companies")->fetchAll() as $cr) {
            $compMap[$cr['ucode']] = (int)$cr['id'];
        }
        if (!empty($compMap)) {
            $legacyRenames = [
                ['old_code' => 'SM-MAIN',  'old_name' => 'Sun Maru - Main Store',        'new_code' => 'SM-STACRUZ',      'name' => 'SUN MARU MAIN STA. CRUZ', 'address' => 'Santa Cruz, Manila'],
                ['old_code' => 'SM-BR2',   'old_name' => 'Sun Maru - Valenzuela Branch', 'new_code' => 'SM-NE-BR',        'name' => 'SUN MARU N.E BRANCH',     'address' => 'Nueva Ecija'],
                ['old_code' => 'MP-MAIN',  'old_name' => 'Marpe - Central Hub',          'new_code' => 'MP-TMAPUA',       'name' => 'MARPE BLDG TMAPUA',       'address' => 'T. Mapua St., Santa Cruz, Manila'],
                ['old_code' => 'MP-BR2',   'old_name' => 'Marpe - Caloocan Store',       'new_code' => 'MP-YUSECO',       'name' => 'MARPE BLDG YUSECO',       'address' => 'Yuseco St., Santa Cruz, Manila'],
                ['old_code' => 'CMR-MAIN', 'old_name' => 'CMR8 - Main Warehouse',        'new_code' => 'CMR-MORONG',      'name' => 'CMR8 MAIN MORONG',        'address' => 'Morong, Bataan'],
                ['old_code' => 'CMR-BR2',  'old_name' => 'CMR8 - Manila Branch',         'new_code' => 'CMR-DINALUPIHAN', 'name' => 'CMR8 MAIN DINALUPIHAN',   'address' => 'Dinalupihan, Bataan']
            ];
            $stRename = $pdo->prepare("UPDATE branches SET code = ?, name = ?, address = ? WHERE code = ? OR name = ?");
            foreach ($legacyRenames as $lr) {
                $stRename->execute([$lr['new_code'], $lr['name'], $lr['address'], $lr['old_code'], $lr['old_name']]);
            }

            $officialBranches = [];
            if (!empty($compMap['SUNMARU'])) {
                $officialBranches[] = [$compMap['SUNMARU'], 'SM-STACRUZ', 'SUN MARU MAIN STA. CRUZ', 'Santa Cruz, Manila', '0917-100-0001'];
                $officialBranches[] = [$compMap['SUNMARU'], 'SM-NE-BR',   'SUN MARU N.E BRANCH',     'Nueva Ecija',        '0917-100-0002'];
                $officialBranches[] = [$compMap['SUNMARU'], 'SM-NE-WH',   'SUN MARU N.E WAREHOUSE',  'Nueva Ecija Warehouse', '0917-100-0003'];
            }
            if (!empty($compMap['MARPE'])) {
                $officialBranches[] = [$compMap['MARPE'], 'MP-TMAPUA', 'MARPE BLDG TMAPUA', 'T. Mapua St., Santa Cruz, Manila', '0918-200-0001'];
                $officialBranches[] = [$compMap['MARPE'], 'MP-YUSECO', 'MARPE BLDG YUSECO', 'Yuseco St., Santa Cruz, Manila',   '0918-200-0002'];
            }
            if (!empty($compMap['CMR8'])) {
                $officialBranches[] = [$compMap['CMR8'], 'CMR-MORONG',      'CMR8 MAIN MORONG',      'Morong, Bataan',      '0919-300-0001'];
                $officialBranches[] = [$compMap['CMR8'], 'CMR-DINALUPIHAN', 'CMR8 MAIN DINALUPIHAN', 'Dinalupihan, Bataan', '0919-300-0002'];
            }

            $stUpsertB = $pdo->prepare("INSERT INTO branches (company_id, code, name, address, phone) VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE name = VALUES(name), address = VALUES(address)");
            foreach ($officialBranches as $ob) {
                $stUpsertB->execute($ob);
            }

            $smBIds = $pdo->query("SELECT id FROM branches WHERE code IN ('SM-STACRUZ', 'SM-NE-BR', 'SM-NE-WH')")->fetchAll(PDO::FETCH_COLUMN);
            $smItems = $pdo->query("SELECT id, reorder_level FROM items WHERE sku LIKE 'TIRE-%'")->fetchAll();
            if ($smBIds && $smItems) {
                $stCheckInv = $pdo->prepare("SELECT COUNT(*) FROM branch_inventory WHERE branch_id = ? AND item_id = ?");
                $stInsInv = $pdo->prepare("INSERT INTO branch_inventory (branch_id, item_id, quantity, beginning_quantity, reorder_level) VALUES (?, ?, ?, ?, ?)");
                $stInsBegMov = $pdo->prepare("INSERT INTO movements (branch_id, item_id, movement_type, quantity, balance_before, balance_after, reference_no, party_name, remarks, transaction_date, created_by) VALUES (?, ?, 'IN', ?, 0, ?, 'BEG-INV', 'Initial Setup', 'Beginning Inventory Entry', NOW(), NULL)");
                foreach ($smBIds as $bId) {
                    foreach ($smItems as $itm) {
                        $stCheckInv->execute([(int)$bId, (int)$itm['id']]);
                        if (!$stCheckInv->fetchColumn()) {
                            $initQ = 20;
                            $stInsInv->execute([(int)$bId, (int)$itm['id'], $initQ, $initQ, (int)($itm['reorder_level'] ?? 5)]);
                            $stInsBegMov->execute([(int)$bId, (int)$itm['id'], $initQ, $initQ]);
                        }
                    }
                }
            }

            $seedFile = __DIR__ . '/includes/branch_inventory_seed_data.php';
            if (is_file($seedFile)) {
                require_once $seedFile;
                if (function_exists('sync_official_branch_inventory')) {
                    sync_official_branch_inventory($pdo, !empty($u['id']) ? (int)$u['id'] : null);
                }
            }
        }
        $_SESSION['branches_v9_synced'] = true;
    } catch (Throwable $e) {}
}

if (!function_exists('save_compressed_movement_attachment')) {
    function save_compressed_movement_attachment(): ?string {
        $subDir = 'uploads/movements/' . date('Y-m');
        $fullDir = __DIR__ . '/' . $subDir;

        $ensureUploadDir = function() use ($fullDir) {
            if (!is_dir($fullDir)) {
                @mkdir($fullDir, 0755, true);
            }
            $rootUpload = __DIR__ . '/uploads';
            if (is_dir($rootUpload) && !file_exists($rootUpload . '/index.php')) {
                @file_put_contents($rootUpload . '/index.php', "<?php http_response_code(403); exit;\n");
            }
        };

        // 1. Check client-side pre-compressed canvas image data URI (~80KB - 120KB)
        $dataUri = trim($_POST['compressed_attachment_data'] ?? '');
        if ($dataUri !== '' && preg_match('/^data:image\/(jpeg|jpg|webp|png);base64,(.+)$/i', $dataUri, $m)) {
            $ext = strtolower($m[1]) === 'webp' ? 'webp' : (strtolower($m[1]) === 'png' ? 'png' : 'jpg');
            $rawBytes = base64_decode($m[2], true);
            if ($rawBytes !== false && strlen($rawBytes) > 0 && strlen($rawBytes) <= 5 * 1024 * 1024) {
                $ensureUploadDir();
                $rand = substr(md5(uniqid((string)mt_rand(), true)), 0, 8);
                $fileName = 'mov_' . time() . '_' . $rand . '.' . $ext;
                $destFull = $fullDir . '/' . $fileName;
                if (@file_put_contents($destFull, $rawBytes) !== false) {
                    return $subDir . '/' . $fileName;
                }
            }
        }

        // 2. Fallback: standard multipart file upload with server-side GD compression
        if (!empty($_FILES['attachment_file']['tmp_name']) && ($_FILES['attachment_file']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
            $tmpName = $_FILES['attachment_file']['tmp_name'];
            $info = @getimagesize($tmpName);
            if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
                throw new Exception('Invalid image format. Please attach a JPG, PNG, or WebP photo.');
            }
            $ensureUploadDir();
            $rand = substr(md5(uniqid((string)mt_rand(), true)), 0, 8);
            $fileName = 'mov_' . time() . '_' . $rand . '.jpg';
            $destFull = $fullDir . '/' . $fileName;

            if (function_exists('imagecreatefromstring')) {
                $rawContent = @file_get_contents($tmpName);
                $srcImg = $rawContent ? @imagecreatefromstring($rawContent) : false;
                if ($srcImg) {
                    $w = imagesx($srcImg);
                    $h = imagesy($srcImg);
                    $maxDim = 1280;
                    if ($w > $maxDim || $h > $maxDim) {
                        $ratio = min($maxDim / $w, $maxDim / $h);
                        $newW = max(1, (int)round($w * $ratio));
                        $newH = max(1, (int)round($h * $ratio));
                        $dstImg = imagecreatetruecolor($newW, $newH);
                        $white = imagecolorallocate($dstImg, 255, 255, 255);
                        imagefill($dstImg, 0, 0, $white);
                        imagecopyresampled($dstImg, $srcImg, 0, 0, 0, 0, $newW, $newH, $w, $h);
                        imagejpeg($dstImg, $destFull, 75);
                        imagedestroy($dstImg);
                    } else {
                        imagejpeg($srcImg, $destFull, 75);
                    }
                    imagedestroy($srcImg);
                    if (file_exists($destFull)) {
                        return $subDir . '/' . $fileName;
                    }
                }
            }

            if (@move_uploaded_file($tmpName, $destFull)) {
                return $subDir . '/' . $fileName;
            }
        }

        return null;
    }
}
$u = current_user();
$isAdmin = is_admin();
$page = $_GET['page'] ?? 'dashboard';

// Early authorization gate for Developer / Owner Console (before any HTML output)
if ($page === 'developer' && !is_superadmin()) {
    flash('Access Denied: The Developer / Owner License Console is restricted.');
    header('Location: index.php');
    exit;
}

// User scope filter (also supports company-wide staff branch filter)
$filter = get_user_scope_filter();
if (!$isAdmin && !empty($u['company_id']) && empty($u['branch_id']) && !empty($_SESSION['staff_branch_filter'])) {
    $filter['branch_id'] = (int)$_SESSION['staff_branch_filter'];
}
$branchFilter = $filter['branch_id'];
$companyFilter = $filter['company_id'];

// Live AJAX Notifications Endpoint (Transfers & Adjustments)
if (isset($_GET['ajax_notifications'])) {
    header('Content-Type: application/json; charset=UTF-8');
    try {
        // Strict Per-Company Scope:
        // If user is assigned to a specific company (Sun Maru, Marpe, or CMR8), strictly lock to that company_id.
        // If user is a Global Owner Admin (no company_id), use active company/branch filter if set.
        $notifCompanyId = !empty($u['company_id']) ? (int)$u['company_id'] : ($companyFilter ? (int)$companyFilter : null);
        $notifBranchId  = !empty($u['branch_id']) ? (int)$u['branch_id'] : ($branchFilter ? (int)$branchFilter : null);

        if ($notifBranchId && !$notifCompanyId) {
            $stBC = $pdo->prepare('SELECT company_id FROM branches WHERE id = ?');
            $stBC->execute([$notifBranchId]);
            $notifCompanyId = (int)$stBC->fetchColumn() ?: null;
        }

        $notifications = [];
        $pendingTransfersActionCount = 0;
        $pendingAdjustmentsActionCount = 0;

        // 1. ADJUSTMENT REQUESTS & APPROVALS (Per-Company)
        $sqlAdjNotif = "
            SELECT sa.id, sa.adjustment_no, sa.adjustment_type, sa.quantity, sa.reason, sa.status,
                   sa.requested_at, sa.reviewed_at, sa.branch_id,
                   b.name AS branch_name,
                   c.id AS company_id, c.name AS company_name, c.logo AS company_logo,
                   i.sku, i.brand, i.tire_size,
                   ru.name AS requested_user,
                   au.name AS approved_user
            FROM stock_adjustments sa
            JOIN branches b ON b.id = sa.branch_id
            JOIN companies c ON c.id = b.company_id
            JOIN items i ON i.id = sa.item_id
            LEFT JOIN users ru ON ru.id = sa.requested_by
            LEFT JOIN users au ON au.id = sa.approved_by
            WHERE (sa.status = 'Pending' OR sa.reviewed_at >= (NOW() - INTERVAL 24 HOUR))
        ";
        $adjParams = [];
        if ($notifCompanyId) {
            $sqlAdjNotif .= " AND c.id = ?";
            $adjParams[] = $notifCompanyId;
        }
        if (!empty($u['branch_id']) && !$isAdmin) {
            $sqlAdjNotif .= " AND sa.branch_id = ?";
            $adjParams[] = (int)$u['branch_id'];
        }
        $sqlAdjNotif .= " ORDER BY FIELD(sa.status, 'Pending', 'Approved', 'Rejected'), COALESCE(sa.reviewed_at, sa.requested_at) DESC LIMIT 20";
        $stAN = $pdo->prepare($sqlAdjNotif);
        $stAN->execute($adjParams);
        $adjRows = $stAN->fetchAll();

        foreach ($adjRows as $ar) {
            $isPending = ($ar['status'] === 'Pending');
            if ($isPending) {
                $pendingAdjustmentsActionCount++;
            }
            $eventTime = $isPending ? $ar['requested_at'] : ($ar['reviewed_at'] ?: $ar['requested_at']);
            $statusLabel = $isPending ? 'Approval Needed' : ('Adjustment ' . $ar['status']);
            $title = $ar['company_name'] . ' • ' . $statusLabel;
            $msg = $ar['adjustment_no'] . ': ' . $ar['adjustment_type'] . ' ' . (int)$ar['quantity'] . ' pcs of ' . $ar['brand'] . ' ' . $ar['tire_size'] . ' at ' . $ar['branch_name'];
            if ($isPending) {
                $msg .= ' (Requested by ' . ($ar['requested_user'] ?? 'Staff') . ')';
            } elseif (!empty($ar['approved_user'])) {
                $msg .= ' (Reviewed by ' . $ar['approved_user'] . ')';
            }

            $notifications[] = [
                'uid'          => 'adj_' . (int)$ar['id'] . '_' . $ar['status'],
                'category'     => 'adjustment',
                'status'       => $ar['status'],
                'needs_action' => $isPending,
                'company_id'   => (int)$ar['company_id'],
                'company_name' => $ar['company_name'],
                'company_logo' => $ar['company_logo'] ?: 'assets/images/logo.png',
                'branch_name'  => $ar['branch_name'],
                'title'        => $title,
                'message'      => $msg,
                'url'          => 'index.php?page=adjustments',
                'timestamp'    => date('M d, h:i A', strtotime($eventTime)),
                'sort_ts'      => strtotime($eventTime)
            ];
        }

        // 2. TRANSFERS MONITOR (Per-Company: Incoming In-Transit & Recent Updates)
        $sqlTrfNotif = "
            SELECT t.id, t.transfer_ref, t.status, t.dispatched_at, t.received_at,
                   t.from_branch_id, t.to_branch_id,
                   fb.name AS from_branch_name, fc.id AS from_company_id, fc.name AS from_company_name,
                   tb.name AS to_branch_name, tc.id AS to_company_id, tc.name AS to_company_name, tc.logo AS to_company_logo,
                   du.name AS dispatched_user, ru.name AS received_user,
                   (SELECT COALESCE(SUM(ti.quantity), 0) FROM transfer_items ti WHERE ti.transfer_id = t.id) AS total_pcs,
                   (SELECT COUNT(*) FROM transfer_items ti WHERE ti.transfer_id = t.id) AS sku_count
            FROM transfers t
            JOIN branches fb ON fb.id = t.from_branch_id
            JOIN companies fc ON fc.id = fb.company_id
            JOIN branches tb ON tb.id = t.to_branch_id
            JOIN companies tc ON tc.id = tb.company_id
            LEFT JOIN users du ON du.id = t.dispatched_by
            LEFT JOIN users ru ON ru.id = t.received_by
            WHERE (t.status = 'In Transit' OR t.received_at >= (NOW() - INTERVAL 24 HOUR))
        ";
        $trfParams = [];
        if ($notifCompanyId) {
            // Strictly notify the company involved (receiving company for In Transit, or origin/destination for updates)
            $sqlTrfNotif .= " AND (tc.id = ? OR (fc.id = ? AND t.status != 'In Transit'))";
            $trfParams[] = $notifCompanyId;
            $trfParams[] = $notifCompanyId;
        }
        if (!empty($u['branch_id']) && !$isAdmin) {
            $sqlTrfNotif .= " AND (t.to_branch_id = ? OR (t.from_branch_id = ? AND t.status != 'In Transit'))";
            $trfParams[] = (int)$u['branch_id'];
            $trfParams[] = (int)$u['branch_id'];
        }
        $sqlTrfNotif .= " ORDER BY FIELD(t.status, 'In Transit', 'Received', 'Cancelled'), COALESCE(t.received_at, t.dispatched_at) DESC LIMIT 20";
        $stTN = $pdo->prepare($sqlTrfNotif);
        $stTN->execute($trfParams);
        $trfRows = $stTN->fetchAll();

        foreach ($trfRows as $tr) {
            $isInTransit = ($tr['status'] === 'In Transit');
            if ($isInTransit) {
                $pendingTransfersActionCount++;
            }
            $eventTime = $isInTransit ? $tr['dispatched_at'] : ($tr['received_at'] ?: $tr['dispatched_at']);
            $targetCompName = $isInTransit ? $tr['to_company_name'] : $tr['from_company_name'];
            $title = $tr['to_company_name'] . ' • ' . ($isInTransit ? 'Incoming Transfer (Needs Receipt)' : ('Transfer ' . $tr['status']));
            $msg = $tr['transfer_ref'] . ': ' . (int)$tr['total_pcs'] . ' pcs (' . (int)$tr['sku_count'] . ' SKU) from ' . $tr['from_company_name'] . ' (' . $tr['from_branch_name'] . ') to ' . $tr['to_company_name'] . ' (' . $tr['to_branch_name'] . ')';

            $notifications[] = [
                'uid'          => 'trf_' . (int)$tr['id'] . '_' . str_replace(' ', '_', $tr['status']),
                'category'     => 'transfer',
                'status'       => $tr['status'],
                'needs_action' => $isInTransit,
                'company_id'   => (int)$tr['to_company_id'],
                'company_name' => $tr['to_company_name'],
                'company_logo' => $tr['to_company_logo'] ?: 'assets/images/logo.png',
                'branch_name'  => $tr['to_branch_name'],
                'title'        => $title,
                'message'      => $msg,
                'url'          => 'index.php?page=transfers',
                'timestamp'    => date('M d, h:i A', strtotime($eventTime)),
                'sort_ts'      => strtotime($eventTime)
            ];
        }

        // 3. STOCK IN & STOCK OUT MOVEMENTS (Deliveries & Sales) - Admin Real-Time Awareness
        if ($isAdmin) {
            $sqlMovNotif = "
                SELECT m.id, m.branch_id, m.item_id, m.movement_type, m.quantity,
                       m.balance_before, m.balance_after, m.reference_no, m.po_number, m.attachment_path, m.party_name,
                       m.remarks, m.transaction_date, m.created_at, m.created_by,
                       b.name AS branch_name,
                       c.id AS company_id, c.name AS company_name, c.logo AS company_logo,
                       i.sku, i.brand, i.tire_size,
                       u.name AS created_user
                FROM movements m
                JOIN branches b ON b.id = m.branch_id
                JOIN companies c ON c.id = b.company_id
                JOIN items i ON i.id = m.item_id
                LEFT JOIN users u ON u.id = m.created_by
                WHERE m.movement_type IN ('IN', 'OUT')
                  AND (m.reference_no IS NULL OR m.reference_no != 'BEG-INV')
                  AND m.created_at >= (NOW() - INTERVAL 24 HOUR)
            ";
            $movParams = [];
            if ($notifCompanyId) {
                $sqlMovNotif .= " AND c.id = ?";
                $movParams[] = $notifCompanyId;
            }
            if ($notifBranchId) {
                $sqlMovNotif .= " AND m.branch_id = ?";
                $movParams[] = $notifBranchId;
            }
            $sqlMovNotif .= " ORDER BY m.id DESC LIMIT 25";
            $stMN = $pdo->prepare($sqlMovNotif);
            $stMN->execute($movParams);
            $movRows = $stMN->fetchAll();

            foreach ($movRows as $mr) {
                $isStockIn = ($mr['movement_type'] === 'IN');
                $typeLabel = $isStockIn ? 'Stock IN (Delivery)' : 'Stock OUT (Sale)';
                $sign = $isStockIn ? '+' : '-';
                $eventTime = $mr['created_at'] ?: $mr['transaction_date'];

                $msgParts = [];
                if (!empty($mr['reference_no'])) {
                    $msgParts[] = $mr['reference_no'] . (!empty($mr['po_number']) ? ' [PO: ' . $mr['po_number'] . ']:' : ':');
                } elseif (!empty($mr['po_number'])) {
                    $msgParts[] = 'PO ' . $mr['po_number'] . ':';
                }
                $msgParts[] = $sign . (int)$mr['quantity'] . ' pcs of ' . $mr['brand'] . ' ' . $mr['tire_size'];
                $msgParts[] = 'at ' . $mr['branch_name'];
                if (!empty($mr['created_user'])) {
                    $msgParts[] = 'by ' . $mr['created_user'];
                }
                if (!empty($mr['party_name'])) {
                    $msgParts[] = '(' . $mr['party_name'] . ')';
                }
                if (!empty($mr['attachment_path'])) {
                    $msgParts[] = '• 📷 Photo Attached';
                }
                $msg = implode(' ', $msgParts);

                $notifications[] = [
                    'uid'          => 'mov_' . (int)$mr['id'] . '_' . $mr['movement_type'],
                    'category'     => 'movement',
                    'movement_type'=> $mr['movement_type'],
                    'status'       => 'Stock ' . $mr['movement_type'],
                    'needs_action' => false,
                    'company_id'   => (int)$mr['company_id'],
                    'company_name' => $mr['company_name'],
                    'company_logo' => $mr['company_logo'] ?: 'assets/images/logo.png',
                    'branch_name'  => $mr['branch_name'],
                    'title'        => $mr['company_name'] . ' • ' . $typeLabel,
                    'message'      => $msg,
                    'url'          => 'index.php?page=movements',
                    'timestamp'    => date('M d, h:i A', strtotime($eventTime)),
                    'sort_ts'      => strtotime($eventTime)
                ];
            }
        }

        // Sort notifications: action-needed first, then newest first
        usort($notifications, function($a, $b) {
            if ($a['needs_action'] !== $b['needs_action']) {
                return $a['needs_action'] ? -1 : 1;
            }
            return ($b['sort_ts'] ?? 0) <=> ($a['sort_ts'] ?? 0);
        });

        echo json_encode([
            'success'             => true,
            'scope_company_id'    => $notifCompanyId,
            'pending_transfers'   => $pendingTransfersActionCount,
            'pending_adjustments' => $pendingAdjustmentsActionCount,
            'total_action_needed' => $pendingTransfersActionCount + $pendingAdjustmentsActionCount,
            'notifications'       => $notifications
        ]);
    } catch (Throwable $e) {
        echo json_encode([
            'success'       => false,
            'notifications' => []
        ]);
    }
    exit;
}

// POST Action Dispatcher
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $action = $_POST['action'] ?? '';
    try {
        /* ------------------------------------------------------------------
           1. SAVE PRODUCT / CATALOG ITEM
           ------------------------------------------------------------------ */
        if ($action === 'save_item') {
            if (!user_can('catalog')) {
                throw new Exception('Access denied: Your account does not have permission to add or edit Products (SKUs) items.');
            }
            $id = (int)($_POST['id'] ?? 0);
            $sku = strtoupper(trim($_POST['sku'] ?? ''));
            $brand = trim($_POST['brand'] ?? '');
            $category = trim($_POST['category'] ?? 'tires');
            $tireSize = trim($_POST['tire_size'] ?? '');
            $modelPattern = trim($_POST['model_pattern'] ?? '');
            $unit = trim($_POST['unit'] ?? 'pcs') ?: 'pcs';
            $reorderLevel = max(0, (int)($_POST['reorder_level'] ?? 5));
            $description = trim($_POST['description'] ?? '');

            if ($sku === '' || $brand === '' || $tireSize === '' || $modelPattern === '') {
                throw new Exception('Please fill in all required fields (SKU, Brand, Size/Dimension, Model/Specification).');
            }

            // Ensure category column exists in items table
            static $catColChecked = false;
            $hasCategoryCol = true;
            if (!$catColChecked) {
                try {
                    $colsTest = $pdo->query("SHOW COLUMNS FROM items LIKE 'category'")->fetchAll();
                    if (empty($colsTest)) {
                        $pdo->exec("ALTER TABLE items ADD COLUMN category VARCHAR(50) NOT NULL DEFAULT 'tires' AFTER brand");
                    }
                } catch (Exception $eCol) {
                    $hasCategoryCol = false;
                }
                $catColChecked = true;
            }

            $pdo->beginTransaction();

            if ($id > 0) {
                // Check SKU uniqueness
                $check = $pdo->prepare('SELECT COUNT(*) FROM items WHERE sku = ? AND id != ?');
                $check->execute([$sku, $id]);
                if ($check->fetchColumn()) throw new Exception('SKU / Item Code "'.$sku.'" is already in use.');

                if ($hasCategoryCol) {
                    $stmt = $pdo->prepare('UPDATE items SET sku = ?, brand = ?, category = ?, tire_size = ?, model_pattern = ?, unit = ?, reorder_level = ?, description = ? WHERE id = ?');
                    $stmt->execute([$sku, $brand, $category, $tireSize, $modelPattern, $unit, $reorderLevel, $description, $id]);
                } else {
                    $stmt = $pdo->prepare('UPDATE items SET sku = ?, brand = ?, tire_size = ?, model_pattern = ?, unit = ?, reorder_level = ?, description = ? WHERE id = ?');
                    $stmt->execute([$sku, $brand, $tireSize, $modelPattern, $unit, $reorderLevel, $description, $id]);
                }

                // Update reorder level and beginning inventory per branch if submitted
                $branches = $pdo->query('SELECT id FROM branches')->fetchAll(PDO::FETCH_COLUMN);
                foreach ($branches as $bId) {
                    if (!is_branch_allowed($pdo, (int)$bId)) {
                        continue;
                    }
                    $pdo->prepare('UPDATE branch_inventory SET reorder_level = ? WHERE branch_id = ? AND item_id = ?')->execute([$reorderLevel, $bId, $id]);

                    if (isset($_POST['beg_branch_'.$bId])) {
                        $newBeg = max(0, (int)$_POST['beg_branch_'.$bId]);
                        $sInv = $pdo->prepare('SELECT quantity, beginning_quantity FROM branch_inventory WHERE branch_id = ? AND item_id = ? FOR UPDATE');
                        $sInv->execute([$bId, $id]);
                        $invRow = $sInv->fetch();
                        if (!$invRow) {
                            $pdo->prepare('INSERT INTO branch_inventory (branch_id, item_id, quantity, beginning_quantity, reorder_level) VALUES (?, ?, ?, ?, ?)')
                                ->execute([$bId, $id, $newBeg, $newBeg, $reorderLevel]);
                            if ($newBeg > 0) {
                                $pdo->prepare('INSERT INTO movements (branch_id, item_id, movement_type, quantity, balance_before, balance_after, reference_no, party_name, remarks, created_by) VALUES (?, ?, "IN", ?, 0, ?, "BEG-INV", "Initial Setup", "Beginning Inventory Entry", ?)')
                                    ->execute([$bId, $id, $newBeg, $newBeg, $u['id']]);
                            }
                        } else {
                            $oldBeg = (int)$invRow['beginning_quantity'];
                            $currQty = (int)$invRow['quantity'];
                            if ($newBeg !== $oldBeg) {
                                $diff = $newBeg - $oldBeg;
                                $updatedQty = $currQty + $diff;
                                if ($updatedQty < 0) {
                                    throw new Exception('Cannot reduce beginning inventory below already issued stock (would result in negative inventory).');
                                }
                                $pdo->prepare('UPDATE branch_inventory SET beginning_quantity = ?, quantity = ? WHERE branch_id = ? AND item_id = ?')
                                    ->execute([$newBeg, $updatedQty, $bId, $id]);
                                $pdo->prepare('INSERT INTO movements (branch_id, item_id, movement_type, quantity, balance_before, balance_after, reference_no, party_name, remarks, created_by) VALUES (?, ?, "ADJUSTMENT", ?, ?, ?, "BEG-INV", "Beginning Inventory Update", "Updated Beginning Inventory from '.$oldBeg.' to '.$newBeg.' pcs", ?)')
                                    ->execute([$bId, $id, abs($diff), $currQty, $updatedQty, $u['id']]);
                            }
                        }
                    }
                }

                log_audit('Updated product SKU: '.$brand.' '.$tireSize.' ('.$sku.')');
            } else {
                // Check SKU uniqueness
                $check = $pdo->prepare('SELECT COUNT(*) FROM items WHERE sku = ?');
                $check->execute([$sku]);
                if ($check->fetchColumn()) throw new Exception('SKU / Item Code "'.$sku.'" already exists.');

                if ($hasCategoryCol) {
                    $stmt = $pdo->prepare('INSERT INTO items (sku, brand, category, tire_size, model_pattern, unit, reorder_level, description) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
                    $stmt->execute([$sku, $brand, $category, $tireSize, $modelPattern, $unit, $reorderLevel, $description]);
                } else {
                    $stmt = $pdo->prepare('INSERT INTO items (sku, brand, tire_size, model_pattern, unit, reorder_level, description) VALUES (?, ?, ?, ?, ?, ?, ?)');
                    $stmt->execute([$sku, $brand, $tireSize, $modelPattern, $unit, $reorderLevel, $description]);
                }
                $id = (int)$pdo->lastInsertId();
                log_audit('Created new product SKU: '.$brand.' '.$tireSize.' ('.$sku.')');

                // Initialize beginning inventory per branch if provided
                $branches = $pdo->query('SELECT id FROM branches')->fetchAll(PDO::FETCH_COLUMN);
                $insInv = $pdo->prepare('INSERT INTO branch_inventory (branch_id, item_id, quantity, beginning_quantity, reorder_level) VALUES (?, ?, ?, ?, ?)');
                $insMove = $pdo->prepare('INSERT INTO movements (branch_id, item_id, movement_type, quantity, balance_before, balance_after, reference_no, party_name, remarks, created_by) VALUES (?, ?, "IN", ?, 0, ?, "BEG-INV", "Initial Setup", "Beginning Inventory Entry", ?)');

                $anyBranchAssigned = false;
                foreach ($branches as $bId) {
                    $canSet = is_branch_allowed($pdo, (int)$bId);
                    $begQty = $canSet ? max(0, (int)($_POST['beg_branch_'.$bId] ?? 0)) : 0;
                    if ($begQty > 0) {
                        $insInv->execute([$bId, $id, $begQty, $begQty, $reorderLevel]);
                        $insMove->execute([$bId, $id, $begQty, $begQty, $u['id']]);
                        $anyBranchAssigned = true;
                    }
                }
                if (!$anyBranchAssigned && !empty($u['branch_id'])) {
                    $insInv->execute([(int)$u['branch_id'], $id, 0, 0, $reorderLevel]);
                }
            }

            $pdo->commit();
            flash('Product SKU saved successfully.');
            header('Location: index.php?page=items');
            exit;
        }

        /* ------------------------------------------------------------------
           2. DELETE PRODUCT ITEM (Allows BEG-INV cleanup & Admin Force Delete)
           ------------------------------------------------------------------ */
        if ($action === 'delete_item') {
            require_admin();
            $id = (int)($_POST['id'] ?? 0);
            $forceDelete = !empty($_POST['force_delete']);
            if ($id <= 0) {
                throw new Exception('Invalid product record selected.');
            }

            $stIt = $pdo->prepare('SELECT id, sku, brand, tire_size, model_pattern FROM items WHERE id = ? LIMIT 1');
            $stIt->execute([$id]);
            $itemRow = $stIt->fetch();
            if (!$itemRow) {
                throw new Exception('Product record not found.');
            }
            $itemLabel = trim(($itemRow['brand'] ?? '') . ' ' . ($itemRow['tire_size'] ?? '') . ' (' . ($itemRow['sku'] ?? '') . ')');

            // Count REAL operational movements (exclude initial BEG-INV opening balance setup entries)
            $checkReal = $pdo->prepare("SELECT COUNT(*) FROM movements WHERE item_id = ? AND COALESCE(reference_no, '') <> 'BEG-INV'");
            $checkReal->execute([$id]);
            $realMovCnt = (int)$checkReal->fetchColumn();

            $checkAll = $pdo->prepare('SELECT COUNT(*) FROM movements WHERE item_id = ?');
            $checkAll->execute([$id]);
            $totalMovCnt = (int)$checkAll->fetchColumn();

            if ($realMovCnt > 0 && !$forceDelete) {
                $_SESSION['pending_force_delete_item'] = [
                    'id'        => $id,
                    'label'     => $itemLabel,
                    'real_cnt'  => $realMovCnt,
                    'total_cnt' => $totalMovCnt,
                ];
                $retQ = trim((string)($_POST['return_q'] ?? ''));
                header('Location: index.php?page=items' . ($retQ !== '' ? '&q=' . urlencode($retQ) : ''));
                exit;
            }

            unset($_SESSION['pending_force_delete_item']);
            $pdo->prepare('DELETE FROM items WHERE id = ?')->execute([$id]);
            $logMsg = $forceDelete
                ? "Force-deleted duplicate product SKU: {$itemLabel} (removed {$totalMovCnt} movement record(s))"
                : "Deleted product SKU: {$itemLabel}" . ($totalMovCnt > 0 ? " (cleaned up {$totalMovCnt} BEG-INV entry)" : '');
            log_audit($logMsg);
            flash('Product record "'.$itemLabel.'" deleted successfully.');
            $retQ = trim((string)($_POST['return_q'] ?? ''));
            header('Location: index.php?page=items' . ($retQ !== '' ? '&q=' . urlencode($retQ) : ''));
            exit;
        }

        /* ------------------------------------------------------------------
           2.b SAVE TIRE CATALOG PRICING & IMAGE
           ------------------------------------------------------------------ */
        if ($action === 'save_tire_catalog') {
            if (!is_admin()) {
                if (!empty($_POST['is_ajax'])) {
                    header('Content-Type: application/json');
                    http_response_code(403);
                    echo json_encode(['success' => false, 'message' => 'Access Denied: Only administrators are permitted to edit tire catalog prices and photos.']);
                    exit;
                }
                require_admin();
            }
            $id = (int)($_POST['item_id'] ?? 0);
            if ($id <= 0) throw new Exception('Invalid product record ID.');

            $srpPrice = isset($_POST['srp_price']) && $_POST['srp_price'] !== '' ? max(0, (float)$_POST['srp_price']) : null;
            $dealerPrice = isset($_POST['dealer_price']) && $_POST['dealer_price'] !== '' ? max(0, (float)$_POST['dealer_price']) : null;
            $specification = trim($_POST['specification'] ?? '');
            $category = trim($_POST['category'] ?? 'tires');
            
            // Check image file upload
            $imageUrl = trim($_POST['image_url'] ?? '');
            if (!empty($_FILES['image_file']['tmp_name']) && ($_FILES['image_file']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
                $ext = strtolower(pathinfo($_FILES['image_file']['name'], PATHINFO_EXTENSION));
                if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp'])) {
                    throw new Exception('Invalid image format. Only JPG, PNG, and WEBP files are allowed.');
                }
                $uploadDir = __DIR__ . '/uploads/products';
                if (!is_dir($uploadDir)) {
                    @mkdir($uploadDir, 0777, true);
                }
                $newFileName = 'tire_' . $id . '_' . time() . '.' . $ext;
                $destPath = $uploadDir . '/' . $newFileName;
                if (move_uploaded_file($_FILES['image_file']['tmp_name'], $destPath)) {
                    $imageUrl = 'uploads/products/' . $newFileName;
                }
            }

            // Update database
            $params = [$srpPrice, $dealerPrice, $specification, $category];
            $sqlUp = "UPDATE items SET srp_price = ?, dealer_price = ?, specification = ?, category = ?";
            if (!empty($imageUrl)) {
                $sqlUp .= ", image_url = ?";
                $params[] = $imageUrl;
            }
            $sqlUp .= " WHERE id = ?";
            $params[] = $id;

            $pdo->prepare($sqlUp)->execute($params);

            log_audit('Updated Tire Catalog pricing & photo for SKU #' . $id . ' (SRP: ₱' . number_format($srpPrice ?? 0, 2) . ')');

            if (!empty($_POST['is_ajax'])) {
                header('Content-Type: application/json');
                echo json_encode([
                    'success' => true,
                    'message' => 'Pricing & Product Photo updated successfully!',
                    'data' => [
                        'id' => $id,
                        'srp' => $srpPrice,
                        'srp_fmt' => $srpPrice ? '₱' . number_format($srpPrice, 2) : 'Not Set',
                        'dealer' => $dealerPrice,
                        'dealer_fmt' => $dealerPrice ? '₱' . number_format($dealerPrice, 2) : 'Not Set',
                        'image_url' => $imageUrl,
                        'specification' => $specification
                    ]
                ]);
                exit;
            }

            flash('Tire product pricing and photo updated successfully!');
            $retQuery = $_POST['return_query'] ?? '';
            header('Location: index.php?page=tire_catalog' . ($retQuery ? '&' . ltrim($retQuery, '?&') : ''));
            exit;
        }

        /* ------------------------------------------------------------------
           3. RECORD STOCK IN / STOCK OUT (Supports Single or Multiple Tire Items)
           ------------------------------------------------------------------ */
        if ($action === 'stock_movement') {
            $type = $_POST['movement_type'] ?? '';
            $refNo = trim($_POST['reference_no'] ?? '');
            $poNumber = trim($_POST['po_number'] ?? '');
            $partyName = trim($_POST['party_name'] ?? '');
            $remarks = trim($_POST['remarks'] ?? '');
            $rawTxDate = trim($_POST['transaction_date'] ?? '');
            $txDate = ($rawTxDate && strtotime($rawTxDate)) ? date('Y-m-d H:i:s', strtotime($rawTxDate)) : date('Y-m-d H:i:s');

            // Support both array item_ids[]/quantities[] and single item_id/quantity
            $rawItems = $_POST['item_ids'] ?? (isset($_POST['item_id']) ? [$_POST['item_id']] : []);
            $rawQtys  = $_POST['quantities'] ?? (isset($_POST['quantity']) ? [$_POST['quantity']] : []);

            $lineItems = [];
            foreach ($rawItems as $idx => $rItemId) {
                $iId = (int)$rItemId;
                $q   = (int)($rawQtys[$idx] ?? 0);
                if ($iId > 0 && $q > 0) {
                    if (isset($lineItems[$iId])) {
                        $lineItems[$iId] += $q;
                    } else {
                        $lineItems[$iId] = $q;
                    }
                }
            }

            // Check QuickBooks-style module permissions
            if ($type === 'IN' && !user_can('stock_in')) {
                throw new Exception('Access denied: Your account does not have permission to record Stock In deliveries.');
            }
            if ($type === 'OUT' && !user_can('stock_out')) {
                throw new Exception('Access denied: Your account does not have permission to record Stock Out sales.');
            }

            // Determine target branch (supports Admin, Company-wide Staff, and Single-Branch Staff)
            $targetBranchId = ($isAdmin || empty($u['branch_id'])) ? (int)($_POST['branch_id'] ?? 0) : (int)$u['branch_id'];
            if (!$targetBranchId || !is_branch_allowed($pdo, $targetBranchId)) {
                throw new Exception('Please select a valid branch within your assigned company scope.');
            }
            if (empty($lineItems)) {
                throw new Exception('Please select at least one tire item and enter a valid quantity (at least 1 pc).');
            }
            if (!in_array($type, ['IN', 'OUT'])) {
                throw new Exception('Invalid movement type specified.');
            }

            $attachmentPath = save_compressed_movement_attachment();

            $pdo->beginTransaction();

            $stmtLock = $pdo->prepare('SELECT id, quantity FROM branch_inventory WHERE branch_id = ? AND item_id = ? FOR UPDATE');
            $stmtSku  = $pdo->prepare('SELECT sku, brand, tire_size FROM items WHERE id = ?');
            $updInv   = $pdo->prepare('UPDATE branch_inventory SET quantity = ? WHERE branch_id = ? AND item_id = ?');
            $insM     = $pdo->prepare('
                INSERT INTO movements (branch_id, item_id, movement_type, quantity, balance_before, balance_after, reference_no, po_number, attachment_path, party_name, remarks, transaction_date, created_by)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ');

            $totalPcsMoved = 0;
            foreach ($lineItems as $itemId => $qty) {
                $stmtLock->execute([$targetBranchId, $itemId]);
                $inv = $stmtLock->fetch();

                if (!$inv) {
                    $pdo->prepare('INSERT INTO branch_inventory (branch_id, item_id, quantity, beginning_quantity) VALUES (?, ?, 0, 0)')
                        ->execute([$targetBranchId, $itemId]);
                    $currentBal = 0;
                } else {
                    $currentBal = (int)$inv['quantity'];
                }

                // CONTROL: PREVENT NEGATIVE INVENTORY
                if ($type === 'OUT' && $qty > $currentBal) {
                    $stmtSku->execute([$itemId]);
                    $itemMeta = $stmtSku->fetch();
                    $itemLabel = $itemMeta ? ($itemMeta['brand'].' '.$itemMeta['tire_size'].' ['.$itemMeta['sku'].']') : ('Item #'.$itemId);
                    throw new Exception('Insufficient stock for '.$itemLabel.'! Current stock at this branch is only '.$currentBal.' pcs. You cannot deduct '.$qty.' pcs.');
                }

                $newBal = $type === 'IN' ? ($currentBal + $qty) : ($currentBal - $qty);
                $updInv->execute([$newBal, $targetBranchId, $itemId]);
                $insM->execute([$targetBranchId, $itemId, $type, $qty, $currentBal, $newBal, $refNo, ($poNumber !== '' ? $poNumber : null), $attachmentPath, $partyName, $remarks, $txDate, $u['id']]);
                $totalPcsMoved += $qty;
            }

            $pdo->commit();

            // Real-time Push to Admin iPhones (Apple APNs) & Web Devices
            try {
                require_once __DIR__ . '/includes/web_push.php';
                $stBName = $pdo->prepare("SELECT b.name AS branch_name, c.name AS company_name FROM branches b JOIN companies c ON c.id = b.company_id WHERE b.id = ?");
                $stBName->execute([$targetBranchId]);
                $bInfo = $stBName->fetch();
                $bTitle = $bInfo['company_name'] ?? 'KM Castillo';
                $bLoc = $bInfo['branch_name'] ?? 'Branch';
                kmc_dispatch_admin_push(
                    'KM Castillo • Stock ' . $type . ' (' . $bTitle . ')',
                    $totalPcsMoved . ' pcs ' . ($type === 'IN' ? 'received at ' : 'sold from ') . $bLoc . ' (' . count($lineItems) . ' SKU(s)). Ref: ' . $refNo,
                    'index.php?page=movements'
                );
            } catch (Throwable $e) {}

            log_audit('Recorded Stock '.$type.' ('.count($lineItems).' SKU(s), '.$totalPcsMoved.' pcs total)', $targetBranchId, 'Ref: '.$refNo.($poNumber !== '' ? ' | PO: '.$poNumber : '').($attachmentPath ? ' | Photo attached' : ''));
            flash('Stock '.$type.' transaction ('.$refNo.($poNumber !== '' ? ' / PO: '.$poNumber : '').') saved! '.count($lineItems).' tire item(s) totaling '.$totalPcsMoved.' pcs updated.');
            header('Location: index.php?page=movements');
            exit;
        }

        /* ------------------------------------------------------------------
           4. DISPATCH INVENTORY TRANSFER (Branch-to-branch & Intercompany)
           ------------------------------------------------------------------ */
        if ($action === 'transfer_dispatch') {
            if (!company_can('transfers')) {
                throw new Exception('Inter-Branch Transfers feature is not included in your current Basic subscription plan. Please contact KM Castillo to upgrade to Premium.');
            }
            if (!user_can('transfers')) {
                throw new Exception('Access denied: Your account does not have permission to dispatch Inventory Transfers.');
            }
            $fromBranchId = ($isAdmin || empty($u['branch_id'])) ? (int)($_POST['from_branch_id'] ?? 0) : (int)$u['branch_id'];
            if (!$fromBranchId || !is_branch_allowed($pdo, $fromBranchId)) {
                throw new Exception('Please select a valid origin branch within your assigned company scope.');
            }
            $toBranchId = (int)($_POST['to_branch_id'] ?? 0);
            $notes = trim($_POST['notes'] ?? '');
            $transferRef = trim($_POST['transfer_ref'] ?? '') ?: ('TRF-'.date('Ymd').'-'.strtoupper(substr(bin2hex(random_bytes(3)), 0, 5)));

            // Support both array item_ids[]/quantities[] and single item_id/quantity
            $rawItems = $_POST['item_ids'] ?? (isset($_POST['item_id']) ? [$_POST['item_id']] : []);
            $rawQtys  = $_POST['quantities'] ?? (isset($_POST['quantity']) ? [$_POST['quantity']] : []);

            $lineItems = [];
            foreach ($rawItems as $idx => $rItemId) {
                $iId = (int)$rItemId;
                $q   = (int)($rawQtys[$idx] ?? 0);
                if ($iId > 0 && $q > 0) {
                    if (isset($lineItems[$iId])) {
                        $lineItems[$iId] += $q;
                    } else {
                        $lineItems[$iId] = $q;
                    }
                }
            }

            if (!$fromBranchId || !$toBranchId) {
                throw new Exception('Please select both origin and destination branches.');
            }
            if ($fromBranchId === $toBranchId) {
                throw new Exception('Origin and destination branch cannot be the same store.');
            }
            if (empty($lineItems)) {
                throw new Exception('Please select at least one tire item and enter a transfer quantity of at least 1 piece.');
            }

            $pdo->beginTransaction();

            // Create Transfer header first
            $pdo->prepare('
                INSERT INTO transfers (transfer_ref, from_branch_id, to_branch_id, status, notes, dispatched_by, dispatched_at)
                VALUES (?, ?, ?, "In Transit", ?, ?, NOW())
            ')->execute([$transferRef, $fromBranchId, $toBranchId, $notes, $u['id']]);
            $transferId = (int)$pdo->lastInsertId();

            $stmtLock = $pdo->prepare('SELECT quantity FROM branch_inventory WHERE branch_id = ? AND item_id = ? FOR UPDATE');
            $stmtSku  = $pdo->prepare('SELECT sku, brand, tire_size FROM items WHERE id = ?');
            $updInv   = $pdo->prepare('UPDATE branch_inventory SET quantity = ? WHERE branch_id = ? AND item_id = ?');
            $insM     = $pdo->prepare('
                INSERT INTO movements (branch_id, item_id, movement_type, quantity, balance_before, balance_after, reference_no, party_name, remarks, created_by)
                VALUES (?, ?, "TRANSFER_DISPATCH", ?, ?, ?, ?, "Transfer Out", ?, ?)
            ');
            $insTI    = $pdo->prepare('INSERT INTO transfer_items (transfer_id, item_id, quantity) VALUES (?, ?, ?)');

            $totalTransferQty = 0;
            foreach ($lineItems as $itemId => $qty) {
                $stmtLock->execute([$fromBranchId, $itemId]);
                $currentStock = $stmtLock->fetchColumn();

                if ($currentStock === false || (int)$currentStock < $qty) {
                    $avail = $currentStock === false ? 0 : (int)$currentStock;
                    $stmtSku->execute([$itemId]);
                    $itemMeta = $stmtSku->fetch();
                    $itemLabel = $itemMeta ? ($itemMeta['brand'].' '.$itemMeta['tire_size'].' ['.$itemMeta['sku'].']') : ('Item #'.$itemId);
                    throw new Exception('Cannot dispatch transfer for '.$itemLabel.'. Available stock at origin branch is only '.$avail.' pcs.');
                }

                $balBefore = (int)$currentStock;
                $balAfter = $balBefore - $qty;

                // Deduct immediately from source branch and tag as In Transit
                $updInv->execute([$balAfter, $fromBranchId, $itemId]);
                $insM->execute([$fromBranchId, $itemId, $qty, $balBefore, $balAfter, $transferRef, $notes, $u['id']]);
                $insTI->execute([$transferId, $itemId, $qty]);
                $totalTransferQty += $qty;
            }

            $pdo->commit();

            // Real-time Push to Admin iPhones (Apple APNs) & Web Devices
            try {
                require_once __DIR__ . '/includes/web_push.php';
                $stTrfB = $pdo->prepare("SELECT b.name FROM branches b WHERE b.id = ?");
                $stTrfB->execute([$toBranchId]);
                $destBName = $stTrfB->fetchColumn() ?: ('Branch #' . $toBranchId);
                kmc_dispatch_admin_push(
                    'KM Castillo • Transfer In Transit',
                    'Transfer ' . $transferRef . ': ' . $totalTransferQty . ' pcs dispatched to ' . $destBName . ' (Awaiting confirmation).',
                    'index.php?page=transfers'
                );
            } catch (Throwable $e) {}

            log_audit('Dispatched Transfer '.$transferRef.' ('.count($lineItems).' SKU(s), '.$totalTransferQty.' pcs)', $fromBranchId, 'Dest Branch #'.$toBranchId);
            flash('Transfer '.$transferRef.' dispatched! '.$totalTransferQty.' pcs deducted from origin and marked as In Transit.');
            header('Location: index.php?page=transfers');
            exit;
        }

        /* ------------------------------------------------------------------
           5. CONFIRM TRANSFER RECEIPT
           ------------------------------------------------------------------ */
        if ($action === 'transfer_receive') {
            if (!user_can('transfers')) {
                throw new Exception('Access denied: Your account does not have permission to receive Inventory Transfers.');
            }
            $transferId = (int)($_POST['transfer_id'] ?? 0);

            $pdo->beginTransaction();

            $stmt = $pdo->prepare('SELECT * FROM transfers WHERE id = ? FOR UPDATE');
            $stmt->execute([$transferId]);
            $trf = $stmt->fetch();

            if (!$trf || $trf['status'] !== 'In Transit') {
                throw new Exception('Transfer record not found or is no longer In Transit.');
            }

            // Check permissions: Staff can only confirm transfers directed to their branch or assigned company
            if (!is_branch_allowed($pdo, (int)$trf['to_branch_id'])) {
                throw new Exception('Access denied. Only the destination branch or company staff can confirm receipt.');
            }

            // Fetch transfer items
            $stmtItems = $pdo->prepare('SELECT * FROM transfer_items WHERE transfer_id = ?');
            $stmtItems->execute([$transferId]);
            $items = $stmtItems->fetchAll();

            $destBranchId = (int)$trf['to_branch_id'];

            foreach ($items as $it) {
                $itemId = (int)$it['item_id'];
                $qty = (int)$it['quantity'];

                // Lock destination inventory row
                $sInv = $pdo->prepare('SELECT quantity FROM branch_inventory WHERE branch_id = ? AND item_id = ? FOR UPDATE');
                $sInv->execute([$destBranchId, $itemId]);
                $curr = $sInv->fetchColumn();

                if ($curr === false) {
                    $pdo->prepare('INSERT INTO branch_inventory (branch_id, item_id, quantity, beginning_quantity) VALUES (?, ?, ?, 0)')
                        ->execute([$destBranchId, $itemId, $qty]);
                    $balBefore = 0;
                    $balAfter = $qty;
                } else {
                    $balBefore = (int)$curr;
                    $balAfter = $balBefore + $qty;
                    $pdo->prepare('UPDATE branch_inventory SET quantity = ? WHERE branch_id = ? AND item_id = ?')
                        ->execute([$balAfter, $destBranchId, $itemId]);
                }

                // Record movement at destination
                $pdo->prepare('
                    INSERT INTO movements (branch_id, item_id, movement_type, quantity, balance_before, balance_after, reference_no, party_name, remarks, created_by)
                    VALUES (?, ?, "TRANSFER_RECEIVE", ?, ?, ?, ?, "Transfer In", "Received from Transfer", ?)
                ')->execute([$destBranchId, $itemId, $qty, $balBefore, $balAfter, $trf['transfer_ref'], $u['id']]);
            }

            // Update transfer status
            $pdo->prepare('UPDATE transfers SET status = "Received", received_by = ?, received_at = NOW() WHERE id = ?')
                ->execute([$u['id'], $transferId]);

            $pdo->commit();

            // Real-time Push to Admin iPhones (Apple APNs) & Web Devices
            try {
                require_once __DIR__ . '/includes/web_push.php';
                $stTrfB = $pdo->prepare("SELECT b.name FROM branches b WHERE b.id = ?");
                $stTrfB->execute([$destBranchId]);
                $destBName = $stTrfB->fetchColumn() ?: ('Branch #' . $destBranchId);
                kmc_dispatch_admin_push(
                    'KM Castillo • Transfer Received',
                    'Transfer ' . $trf['transfer_ref'] . ' successfully received at ' . $destBName . '.',
                    'index.php?page=transfers'
                );
            } catch (Throwable $e) {}

            log_audit('Confirmed receipt of Transfer '.$trf['transfer_ref'], $destBranchId);
            flash('Transfer '.$trf['transfer_ref'].' confirmed and added to destination branch stock.');
            header('Location: index.php?page=transfers');
            exit;
        }

        /* ------------------------------------------------------------------
           6. CANCEL IN-TRANSIT TRANSFER
           ------------------------------------------------------------------ */
        if ($action === 'transfer_cancel') {
            if (!user_can('transfers')) {
                throw new Exception('Access denied: Your account does not have permission to cancel Inventory Transfers.');
            }
            $transferId = (int)($_POST['transfer_id'] ?? 0);

            $pdo->beginTransaction();

            $stmt = $pdo->prepare('SELECT * FROM transfers WHERE id = ? FOR UPDATE');
            $stmt->execute([$transferId]);
            $trf = $stmt->fetch();

            if (!$trf || $trf['status'] !== 'In Transit') {
                throw new Exception('Transfer record not found or cannot be cancelled.');
            }

            if (!is_branch_allowed($pdo, (int)$trf['from_branch_id'])) {
                throw new Exception('Only the origin branch/company staff or Administrator can cancel this transfer.');
            }

            // Return goods back to origin branch
            $stmtItems = $pdo->prepare('SELECT * FROM transfer_items WHERE transfer_id = ?');
            $stmtItems->execute([$transferId]);
            $items = $stmtItems->fetchAll();

            $fromBranchId = (int)$trf['from_branch_id'];

            foreach ($items as $it) {
                $itemId = (int)$it['item_id'];
                $qty = (int)$it['quantity'];

                $sInv = $pdo->prepare('SELECT quantity FROM branch_inventory WHERE branch_id = ? AND item_id = ? FOR UPDATE');
                $sInv->execute([$fromBranchId, $itemId]);
                $curr = (int)$sInv->fetchColumn();

                $balAfter = $curr + $qty;
                $pdo->prepare('UPDATE branch_inventory SET quantity = ? WHERE branch_id = ? AND item_id = ?')
                    ->execute([$balAfter, $fromBranchId, $itemId]);

                $pdo->prepare('
                    INSERT INTO movements (branch_id, item_id, movement_type, quantity, balance_before, balance_after, reference_no, party_name, remarks, created_by)
                    VALUES (?, ?, "ADJUSTMENT", ?, ?, ?, ?, "Transfer Reversal", "Cancelled In-Transit Transfer", ?)
                ')->execute([$fromBranchId, $itemId, $qty, $curr, $balAfter, $trf['transfer_ref'], $u['id']]);
            }

            $pdo->prepare('UPDATE transfers SET status = "Cancelled", cancelled_by = ?, cancelled_at = NOW() WHERE id = ?')
                ->execute([$u['id'], $transferId]);

            $pdo->commit();
            log_audit('Cancelled Transfer '.$trf['transfer_ref'], $fromBranchId);
            flash('Transfer '.$trf['transfer_ref'].' cancelled. Items restored to origin branch stock.');
            header('Location: index.php?page=transfers');
            exit;
        }

        /* ------------------------------------------------------------------
           7. SUBMIT STOCK ADJUSTMENT (Requires mandatory reason & Admin approval)
           ------------------------------------------------------------------ */
        if ($action === 'request_adjustment') {
            if (!user_can('adjustments')) {
                throw new Exception('Access denied: Your account does not have permission to request Stock Adjustments.');
            }
            $branchId = ($isAdmin || empty($u['branch_id'])) ? (int)($_POST['branch_id'] ?? 0) : (int)$u['branch_id'];
            if (!$branchId || !is_branch_allowed($pdo, $branchId)) {
                throw new Exception('Please select a valid branch within your assigned company scope.');
            }
            $itemId = (int)($_POST['item_id'] ?? 0);
            $adjType = $_POST['adjustment_type'] ?? '';
            $qty = (int)($_POST['quantity'] ?? 0);
            $reason = trim($_POST['reason'] ?? '');

            if (!$branchId || !$itemId) throw new Exception('Please select both branch and item.');
            if (!in_array($adjType, ['ADD', 'DEDUCT', 'SET'])) throw new Exception('Invalid adjustment type.');
            if ($qty < 0) throw new Exception('Quantity cannot be negative.');
            if ($reason === '') {
                throw new Exception('Client policy requires a detailed reason for all stock adjustments.');
            }

            $adjNo = 'ADJ-'.date('Ymd').'-'.strtoupper(substr(bin2hex(random_bytes(3)), 0, 5));

            // If user is Admin, they can choose to approve immediately or queue it
            $isDirect = $isAdmin && isset($_POST['auto_approve']) && $_POST['auto_approve'] == '1';
            $status = $isDirect ? 'Approved' : 'Pending';

            $pdo->beginTransaction();

            // Lock or initialize branch_inventory row
            $sInv = $pdo->prepare('SELECT quantity FROM branch_inventory WHERE branch_id = ? AND item_id = ? FOR UPDATE');
            $sInv->execute([$branchId, $itemId]);
            $currVal = $sInv->fetchColumn();
            if ($currVal === false) {
                $pdo->prepare('INSERT INTO branch_inventory (branch_id, item_id, quantity, beginning_quantity) VALUES (?, ?, 0, 0)')
                    ->execute([$branchId, $itemId]);
                $curr = 0;
            } else {
                $curr = (int)$currVal;
            }

            if ($adjType === 'DEDUCT' && $qty > $curr) {
                throw new Exception('Cannot deduct '.$qty.' pcs. Current available stock at this branch is only '.$curr.' pcs (Negative inventory is strictly prevented).');
            }

            $stmt = $pdo->prepare('
                INSERT INTO stock_adjustments (adjustment_no, branch_id, item_id, adjustment_type, quantity, reason, status, requested_by, approved_by, admin_notes, reviewed_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ');
            $stmt->execute([
                $adjNo, $branchId, $itemId, $adjType, $qty, $reason, $status,
                $u['id'],
                $isDirect ? $u['id'] : null,
                $isDirect ? 'Approved directly by Administrator' : null,
                $isDirect ? date('Y-m-d H:i:s') : null
            ]);
            $adjId = (int)$pdo->lastInsertId();

            if ($isDirect) {
                // Apply stock adjustment immediately
                if ($adjType === 'ADD') {
                    $newQty = $curr + $qty;
                } elseif ($adjType === 'DEDUCT') {
                    $newQty = $curr - $qty;
                } else { // SET
                    $newQty = $qty;
                }

                $pdo->prepare('UPDATE branch_inventory SET quantity = ? WHERE branch_id = ? AND item_id = ?')
                    ->execute([$newQty, $branchId, $itemId]);

                $pdo->prepare('
                    INSERT INTO movements (branch_id, item_id, movement_type, quantity, balance_before, balance_after, reference_no, party_name, remarks, created_by)
                    VALUES (?, ?, "ADJUSTMENT", ?, ?, ?, ?, "Stock Adjustment", ?, ?)
                ')->execute([$branchId, $itemId, abs($newQty - $curr), $curr, $newQty, $adjNo, $reason, $u['id']]);

                log_audit('Approved direct stock adjustment '.$adjNo.' (New Bal: '.$newQty.')', $branchId, $reason);
                flash('Stock adjustment '.$adjNo.' applied successfully. Updated balance: '.$newQty.' pcs.');
            } else {
                log_audit('Submitted stock adjustment request '.$adjNo, $branchId, $reason);
                flash('Adjustment request '.$adjNo.' submitted. Awaiting Administrator review and approval.');

                // Push to Admin iPhones (Apple APNs)
                try {
                    require_once __DIR__ . '/includes/web_push.php';
                    $stAB = $pdo->prepare("SELECT b.name AS branch_name, c.name AS company_name FROM branches b JOIN companies c ON c.id = b.company_id WHERE b.id = ?");
                    $stAB->execute([$branchId]);
                    $abInfo = $stAB->fetch();
                    $abCompany = $abInfo['company_name'] ?? 'Company';
                    $abBranch = $abInfo['branch_name'] ?? 'Branch';
                    kmc_dispatch_admin_push(
                        'KM Castillo • Adjustment Approval Needed',
                        'Stock Adjustment ' . $adjNo . ' (' . $abCompany . ' - ' . $abBranch . '): ' . $adjType . ' ' . $qty . ' pcs needs Admin approval.',
                        'index.php?page=adjustments'
                    );
                } catch (Throwable $e) {}
            }

            $pdo->commit();
            header('Location: index.php?page=adjustments');
            exit;
        }

        /* ------------------------------------------------------------------
           8. ADMIN REVIEW ADJUSTMENT (Approve or Reject)
           ------------------------------------------------------------------ */
        if ($action === 'review_adjustment') {
            require_admin();
            $adjId = (int)($_POST['adjustment_id'] ?? 0);
            $decision = $_POST['decision'] ?? '';
            $adminNotes = trim($_POST['admin_notes'] ?? '');

            if (!in_array($decision, ['Approved', 'Rejected'])) {
                throw new Exception('Invalid decision action.');
            }

            $pdo->beginTransaction();

            $stmt = $pdo->prepare('SELECT * FROM stock_adjustments WHERE id = ? FOR UPDATE');
            $stmt->execute([$adjId]);
            $adj = $stmt->fetch();

            if (!$adj || $adj['status'] !== 'Pending') {
                throw new Exception('Adjustment request not found or has already been reviewed.');
            }

            if ($decision === 'Approved') {
                $branchId = (int)$adj['branch_id'];
                $itemId = (int)$adj['item_id'];
                $adjType = $adj['adjustment_type'];
                $qty = (int)$adj['quantity'];

                $sInv = $pdo->prepare('SELECT quantity FROM branch_inventory WHERE branch_id = ? AND item_id = ? FOR UPDATE');
                $sInv->execute([$branchId, $itemId]);
                $currVal = $sInv->fetchColumn();
                if ($currVal === false) {
                    $pdo->prepare('INSERT INTO branch_inventory (branch_id, item_id, quantity, beginning_quantity) VALUES (?, ?, 0, 0)')
                        ->execute([$branchId, $itemId]);
                    $curr = 0;
                } else {
                    $curr = (int)$currVal;
                }

                if ($adjType === 'ADD') {
                    $newQty = $curr + $qty;
                } elseif ($adjType === 'DEDUCT') {
                    if ($qty > $curr) {
                        throw new Exception('Cannot approve deduction of '.$qty.' pcs. Current available stock is only '.$curr.' pcs.');
                    }
                    $newQty = $curr - $qty;
                } else { // SET
                    $newQty = $qty;
                }

                $pdo->prepare('UPDATE branch_inventory SET quantity = ? WHERE branch_id = ? AND item_id = ?')
                    ->execute([$newQty, $branchId, $itemId]);

                $pdo->prepare('
                    INSERT INTO movements (branch_id, item_id, movement_type, quantity, balance_before, balance_after, reference_no, party_name, remarks, created_by)
                    VALUES (?, ?, "ADJUSTMENT", ?, ?, ?, ?, "Approved Adjustment", ?, ?)
                ')->execute([$branchId, $itemId, abs($newQty - $curr), $curr, $newQty, $adj['adjustment_no'], $adj['reason'], $u['id']]);

                $pdo->prepare('UPDATE stock_adjustments SET status = "Approved", approved_by = ?, admin_notes = ?, reviewed_at = NOW() WHERE id = ?')
                    ->execute([$u['id'], $adminNotes, $adjId]);

                log_audit('Approved adjustment '.$adj['adjustment_no'], $branchId, $adminNotes);
                flash('Adjustment '.$adj['adjustment_no'].' approved and applied to inventory.');
            } else {
                $pdo->prepare('UPDATE stock_adjustments SET status = "Rejected", approved_by = ?, admin_notes = ?, reviewed_at = NOW() WHERE id = ?')
                    ->execute([$u['id'], $adminNotes, $adjId]);

                log_audit('Rejected adjustment '.$adj['adjustment_no'], (int)$adj['branch_id'], $adminNotes);
                flash('Adjustment request '.$adj['adjustment_no'].' was rejected.');
            }

            $pdo->commit();
            header('Location: index.php?page=adjustments');
            exit;
        }

        /* ------------------------------------------------------------------
           9. SAVE COMPANY (Admin only)
           ------------------------------------------------------------------ */
        if ($action === 'save_company') {
            require_admin();
            $id = (int)($_POST['id'] ?? 0);
            $code = strtoupper(trim($_POST['code'] ?? ''));
            $name = trim($_POST['name'] ?? '');
            $desc = trim($_POST['description'] ?? '');

            if ($code === '' || $name === '') throw new Exception('Company code and name are required.');

            // Subscription Plan & License parameters (SuperAdmin controlled)
            $plan = in_array($_POST['subscription_plan'] ?? '', ['Basic', 'Premium', 'Custom'], true) ? $_POST['subscription_plan'] : 'Premium';
            $status = in_array($_POST['plan_status'] ?? '', ['Active', 'Suspended', 'Trial', 'Expired'], true) ? $_POST['plan_status'] : 'Active';

            $defaultMaxBranches = ($plan === 'Basic' ? 1 : ($plan === 'Premium' ? 5 : 999));
            $defaultMaxUsers = ($plan === 'Basic' ? 2 : ($plan === 'Premium' ? 10 : 999));

            $maxBranches = !empty($_POST['max_branches']) ? max(1, (int)$_POST['max_branches']) : $defaultMaxBranches;
            $maxUsers = !empty($_POST['max_users']) ? max(1, (int)$_POST['max_users']) : $defaultMaxUsers;

            $aiEnabled = isset($_POST['ai_enabled']) ? 1 : ($plan !== 'Basic' ? 1 : 0);
            $apkEnabled = isset($_POST['apk_enabled']) ? 1 : ($plan !== 'Basic' ? 1 : 0);
            $expiresAt = !empty($_POST['subscription_expires_at']) ? trim($_POST['subscription_expires_at']) : null;
            $notes = trim($_POST['license_notes'] ?? '');

            if ($id > 0) {
                if (is_superadmin()) {
                    $pdo->prepare('UPDATE companies SET code = ?, name = ?, description = ?, subscription_plan = ?, plan_status = ?, max_branches = ?, max_users = ?, ai_enabled = ?, apk_enabled = ?, subscription_expires_at = ?, license_notes = ? WHERE id = ?')
                        ->execute([$code, $name, $desc, $plan, $status, $maxBranches, $maxUsers, $aiEnabled, $apkEnabled, $expiresAt, $notes, $id]);
                    log_audit('Updated company subscription: '.$name.' ['.$plan.']');
                } else {
                    $pdo->prepare('UPDATE companies SET code = ?, name = ?, description = ? WHERE id = ?')
                        ->execute([$code, $name, $desc, $id]);
                    log_audit('Updated company: '.$name);
                }
            } else {
                if (!is_superadmin() && !company_can('multi_company')) {
                    throw new Exception('Adding new company entities is restricted to Custom Enterprise subscriptions.');
                }
                $pdo->prepare('INSERT INTO companies (code, name, description, subscription_plan, plan_status, max_branches, max_users, ai_enabled, apk_enabled, subscription_expires_at, license_notes) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
                    ->execute([$code, $name, $desc, $plan, $status, $maxBranches, $maxUsers, $aiEnabled, $apkEnabled, $expiresAt, $notes]);
                log_audit('Created company: '.$name.' ['.$plan.']');
            }

            flash('Company details and subscription plan settings saved successfully.');
            $redirectPage = (!empty($_POST['from_developer_page']) || is_superadmin()) ? 'developer' : 'branches';
            header('Location: index.php?page=' . $redirectPage);
            exit;
        }

        /* ------------------------------------------------------------------
           9B. TOGGLE COMPANY STATUS (SuperAdmin Owner only)
           ------------------------------------------------------------------ */
        if ($action === 'toggle_company_status') {
            if (!is_superadmin()) {
                throw new Exception('Only the software developer/owner can toggle company status.');
            }
            $targetCompId = (int)($_POST['company_id'] ?? 0);
            $newStatus = in_array($_POST['new_status'] ?? '', ['Active', 'Suspended', 'Trial', 'Expired'], true) ? $_POST['new_status'] : 'Active';
            if ($targetCompId > 0) {
                $stUpd = $pdo->prepare('UPDATE companies SET plan_status = ? WHERE id = ?');
                $stUpd->execute([$newStatus, $targetCompId]);
                log_audit("Developer toggled company #{$targetCompId} status to {$newStatus}");
                flash("Company subscription status updated to {$newStatus}.");
            }
            header('Location: index.php?page=developer');
            exit;
        }

        /* ------------------------------------------------------------------
           10. SAVE BRANCH (Admin only)
           ------------------------------------------------------------------ */
        if ($action === 'save_branch') {
            require_admin();
            $id = (int)($_POST['id'] ?? 0);
            $companyId = (int)($_POST['company_id'] ?? 0);
            $code = strtoupper(trim($_POST['code'] ?? ''));
            $name = trim($_POST['name'] ?? '');
            $address = trim($_POST['address'] ?? '');
            $phone = trim($_POST['phone'] ?? '');

            if (!$companyId || $code === '' || $name === '') {
                throw new Exception('Company, Branch Code, and Branch Name are required.');
            }

            // Quota Enforcement: Check max branch limit when adding a new branch
            if ($id === 0 && !is_superadmin()) {
                $planInfo = get_active_company_plan($companyId);
                $stBranchCount = $pdo->prepare('SELECT COUNT(*) FROM branches WHERE company_id = ?');
                $stBranchCount->execute([$companyId]);
                $currBranches = (int)$stBranchCount->fetchColumn();
                if ($currBranches >= $planInfo['max_branches']) {
                    throw new Exception("Branch store limit reached for {$planInfo['company_name']} ({$planInfo['plan_title']} allows maximum {$planInfo['max_branches']} branch locations). Please contact KM Castillo to upgrade.");
                }
            }

            $pdo->beginTransaction();

            if ($id > 0) {
                $pdo->prepare('UPDATE branches SET company_id = ?, code = ?, name = ?, address = ?, phone = ? WHERE id = ?')
                    ->execute([$companyId, $code, $name, $address, $phone, $id]);
                log_audit('Updated branch: '.$name, $id);
            } else {
                $pdo->prepare('INSERT INTO branches (company_id, code, name, address, phone) VALUES (?, ?, ?, ?, ?)')
                    ->execute([$companyId, $code, $name, $address, $phone]);
                $newBranchId = (int)$pdo->lastInsertId();

                // Initialize branch inventory records for all existing items
                $items = $pdo->query('SELECT id, reorder_level FROM items')->fetchAll();
                $ins = $pdo->prepare('INSERT INTO branch_inventory (branch_id, item_id, quantity, beginning_quantity, reorder_level) VALUES (?, ?, 0, 0, ?)');
                foreach ($items as $it) {
                    $ins->execute([$newBranchId, $it['id'], $it['reorder_level']]);
                }

                log_audit('Created new branch: '.$name, $newBranchId);
            }

            $pdo->commit();
            flash('Branch store saved successfully.');
            header('Location: index.php?page=branches');
            exit;
        }

        /* ------------------------------------------------------------------
           11. SAVE USER ACCOUNT (QuickBooks-Style User & Staff Setup)
           ------------------------------------------------------------------ */
        if ($action === 'save_user') {
            require_admin();
            $id = (int)($_POST['id'] ?? 0);
            $name = trim($_POST['name'] ?? '');
            $username = trim($_POST['username'] ?? '');
            $email = trim($_POST['email'] ?? '');
            $password = $_POST['password'] ?? '';
            $accessType = $_POST['access_type'] ?? 'Full_Access';
            $status = in_array($_POST['status'] ?? '', ['Active', 'Inactive'], true) ? $_POST['status'] : 'Active';

            $existingTarget = null;
            if ($id > 0) {
                $stEx = $pdo->prepare('SELECT id, username, name, role, access_type FROM users WHERE id = ?');
                $stEx->execute([$id]);
                $existingTarget = $stEx->fetch();
                if (!$existingTarget) {
                    throw new Exception('User account not found.');
                }
                if (in_array(strtolower($existingTarget['username']), ['kmc_admin', 'admin'], true) || stripos($existingTarget['name'], 'KM Castillo') !== false) {
                    throw new Exception('Protected system owner account cannot be modified here.');
                }
            }

            if (in_array(strtolower($username), ['kmc_admin', 'admin'], true)) {
                throw new Exception('That username is reserved for the system owner.');
            }

            $isKmcOwner = is_superadmin();

            // Only Super_Admin (e.g. kmc_admin, momon_admin) can create or modify Company Admin accounts; other admins can only manage Staff accounts
            if ($existingTarget && $existingTarget['role'] === 'Admin') {
                if (!$isKmcOwner) {
                    throw new Exception('Access denied: Only Super Admin can modify Company Admin accounts.');
                }
                $accessType = ($existingTarget['access_type'] === 'Super_Admin') ? 'Super_Admin' : 'Company_Admin';
                $role = 'Admin';
            } elseif ($accessType === 'Company_Admin') {
                if (!$isKmcOwner) {
                    throw new Exception('Access denied: Only Super Admin can create Company Admin accounts.');
                }
                $role = 'Admin';
            } else {
                if (!in_array($accessType, ['Full_Access', 'Limited_Access', 'Reports_Only'], true)) {
                    $accessType = 'Full_Access';
                }
                $role = 'Staff';
            }

            if (!is_superadmin() && !empty($u['company_id'])) {
                // Scoped company admins can only assign users to their own company
                $companyId = (int)$u['company_id'];
            } else {
                $companyId = ((int)($_POST['company_id'] ?? 0) ?: null);
            }
            $branchId = ($role === 'Staff') ? ((int)($_POST['branch_id'] ?? 0) ?: null) : null;

            if ($name === '' || $username === '') {
                throw new Exception('Full Name and Username are required.');
            }
            if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new Exception('Please enter a valid email address or leave it blank.');
            }
            if ($id > 0 && $id === (int)$u['id'] && $status === 'Inactive') {
                throw new Exception('You cannot deactivate your own currently logged-in Administrator account.');
            }

            // Quota Enforcement: Check active staff seats limit when adding a new user
            if ($id === 0 && $companyId && !is_superadmin()) {
                $planInfo = get_active_company_plan($companyId);
                $stUserCount = $pdo->prepare('SELECT COUNT(*) FROM users WHERE company_id = ? AND status = "Active"');
                $stUserCount->execute([$companyId]);
                $currActiveUsers = (int)$stUserCount->fetchColumn();
                if ($currActiveUsers >= $planInfo['max_users']) {
                    throw new Exception("Staff account limit reached for {$planInfo['company_name']} ({$planInfo['plan_title']} allows maximum {$planInfo['max_users']} active user accounts). Please upgrade your subscription plan.");
                }
            }

            if ($role === 'Staff') {
                // If branch is chosen, automatically ensure companyId matches that branch's company
                if ($branchId) {
                    $stmtC = $pdo->prepare('SELECT company_id FROM branches WHERE id = ?');
                    $stmtC->execute([$branchId]);
                    $foundComp = $stmtC->fetchColumn();
                    if (!$foundComp) {
                        throw new Exception('Selected branch store does not exist.');
                    }
                    $companyId = (int)$foundComp;
                }
                if (!$companyId) {
                    throw new Exception('Please select one of the 3 companies (Sun Maru, Marpe, or CMR8) to assign this staff member.');
                }
            }
            // Admin accounts may be scoped to a single company OR to All 3 Companies (company_id = NULL)

            // Build QuickBooks-style permissions JSON
            if ($role === 'Admin') {
                $perms = default_user_permissions('Admin', 'Company_Admin');
            } elseif ($accessType === 'Reports_Only') {
                $perms = default_user_permissions('Staff', 'Reports_Only');
            } elseif ($accessType === 'Full_Access') {
                $perms = default_user_permissions('Staff', 'Full_Access');
            } else {
                // Limited_Access custom checkboxes
                $perms = [
                    'catalog'     => !empty($_POST['perm_catalog']) ? 1 : 0,
                    'stock_in'    => !empty($_POST['perm_stock_in']) ? 1 : 0,
                    'stock_out'   => !empty($_POST['perm_stock_out']) ? 1 : 0,
                    'transfers'   => !empty($_POST['perm_transfers']) ? 1 : 0,
                    'adjustments' => !empty($_POST['perm_adjustments']) ? 1 : 0,
                    'reports'     => !empty($_POST['perm_reports']) ? 1 : 0
                ];
                if (array_sum($perms) === 0) {
                    throw new Exception('For Limited Access users, please select at least one module permission.');
                }
            }
            $permsJson = json_encode($perms);

            if ($id > 0) {
                $check = $pdo->prepare('SELECT COUNT(*) FROM users WHERE username = ? AND id != ?');
                $check->execute([$username, $id]);
                if ($check->fetchColumn()) {
                    throw new Exception('Username "'.$username.'" is already taken by another user.');
                }

                if ($password !== '') {
                    if (strlen($password) < 6) {
                        throw new Exception('New password must be at least 6 characters.');
                    }
                    $pdo->prepare('UPDATE users SET name = ?, username = ?, email = ?, password = ?, role = ?, access_type = ?, permissions = ?, company_id = ?, branch_id = ?, status = ? WHERE id = ?')
                        ->execute([$name, $username, $email ?: null, password_hash($password, PASSWORD_DEFAULT), $role, $accessType, $permsJson, $companyId, $branchId, $status, $id]);
                } else {
                    $pdo->prepare('UPDATE users SET name = ?, username = ?, email = ?, role = ?, access_type = ?, permissions = ?, company_id = ?, branch_id = ?, status = ? WHERE id = ?')
                        ->execute([$name, $username, $email ?: null, $role, $accessType, $permsJson, $companyId, $branchId, $status, $id]);
                }
                log_audit('Updated user account: '.$username.' ('.$accessType.')', $branchId);
                flash('User account for "'.$name.'" (@'.$username.') updated successfully.');
            } else {
                if (strlen($password) < 6) {
                    throw new Exception('Initial password must be at least 6 characters.');
                }
                $check = $pdo->prepare('SELECT COUNT(*) FROM users WHERE username = ?');
                $check->execute([$username]);
                if ($check->fetchColumn()) {
                    throw new Exception('Username "'.$username.'" is already taken.');
                }

                $pdo->prepare('INSERT INTO users (name, username, email, password, role, access_type, permissions, company_id, branch_id, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
                    ->execute([$name, $username, $email ?: null, password_hash($password, PASSWORD_DEFAULT), $role, $accessType, $permsJson, $companyId, $branchId, $status]);
                log_audit('Created user account: '.$username.' ('.$accessType.')', $branchId);
                flash('New user account "'.$name.'" (@'.$username.') created successfully!');
            }

            header('Location: index.php?page=users');
            exit;
        }

        /* ------------------------------------------------------------------
           12. TOGGLE USER STATUS (Activate / Deactivate like QuickBooks)
           ------------------------------------------------------------------ */
        if ($action === 'toggle_user_status') {
            require_admin();
            $targetId = (int)($_POST['user_id'] ?? 0);
            if ($targetId <= 0) {
                throw new Exception('Invalid user selected.');
            }
            if ($targetId === (int)$u['id']) {
                throw new Exception('You cannot deactivate your own active Administrator account.');
            }

            $stU = $pdo->prepare('SELECT id, name, username, status FROM users WHERE id = ?');
            $stU->execute([$targetId]);
            $targetUser = $stU->fetch();
            if (!$targetUser || in_array(strtolower($targetUser['username']), ['kmc_admin', 'admin'], true) || stripos($targetUser['name'], 'KM Castillo') !== false) {
                throw new Exception('User account not found.');
            }

            $newStatus = (($targetUser['status'] ?? 'Active') === 'Active') ? 'Inactive' : 'Active';
            $pdo->prepare('UPDATE users SET status = ? WHERE id = ?')->execute([$newStatus, $targetId]);
            log_audit('Changed user status to '.$newStatus.': '.$targetUser['username']);
            flash('User "'.$targetUser['name'].'" is now marked as '.$newStatus.'.');
            header('Location: index.php?page=users');
            exit;
        }

        /* ------------------------------------------------------------------
           13. DELETE USER ACCOUNT (Admin only, if no transaction history)
           ------------------------------------------------------------------ */
        if ($action === 'delete_user') {
            require_admin();
            $targetId = (int)($_POST['user_id'] ?? 0);
            if ($targetId <= 0) {
                throw new Exception('Invalid user selected.');
            }
            if ($targetId === (int)$u['id']) {
                throw new Exception('You cannot delete your own active Administrator account.');
            }

            $stU = $pdo->prepare('SELECT id, name, username FROM users WHERE id = ?');
            $stU->execute([$targetId]);
            $targetUser = $stU->fetch();
            if (!$targetUser || in_array(strtolower($targetUser['username']), ['kmc_admin', 'admin'], true) || stripos($targetUser['name'], 'KM Castillo') !== false) {
                throw new Exception('User account not found.');
            }

            $stMov = $pdo->prepare('SELECT COUNT(*) FROM movements WHERE created_by = ?');
            $stMov->execute([$targetId]);
            if ((int)$stMov->fetchColumn() > 0) {
                throw new Exception('Cannot permanently delete "'.$targetUser['name'].'" because they have recorded stock movements. Use "Make Inactive" instead to revoke their access while preserving audit history.');
            }

            $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$targetId]);
            log_audit('Deleted user account: '.$targetUser['username']);
            flash('User account "'.$targetUser['name'].'" deleted.');
            header('Location: index.php?page=users');
            exit;
        }

        /* ------------------------------------------------------------------
           14. SAVE SYSTEM BRANDING & REPORT SETTINGS (TIRE-G5: Strict Access Hierarchy)
           - Super_Admin: Global branding + Report Signatories + Default Reorder Level
           - Company_Admin: Report Signatories + Default Reorder Level only
           - Staff: Blocked via require_admin() (HTTP 403)
           ------------------------------------------------------------------ */
        if ($action === 'save_tire_settings') {
            require_admin();
            $allowGlobal = is_superadmin();
            save_tire_settings($pdo, $_POST, $allowGlobal, (int)($u['id'] ?? 0));
            log_audit('Updated Tire System Settings', null, $allowGlobal ? 'Global Branding + Report Signatories updated by Super_Admin' : 'Report Signatories & Reorder settings updated by Company_Admin');
            flash('System Branding & Report Settings saved successfully.');
            header('Location: index.php?page=settings');
            exit;
        }

        /* ------------------------------------------------------------------
           15. SELF-SERVICE CHANGE OWN PASSWORD (All logged-in Admin/Owner & Staff)
           ------------------------------------------------------------------ */
        if ($action === 'change_own_password') {
            $curPw  = (string)($_POST['current_password'] ?? '');
            $newPw  = (string)($_POST['new_password'] ?? '');
            $confPw = (string)($_POST['confirm_password'] ?? '');
            if (strlen($newPw) < 8) {
                throw new Exception('New password must be at least 8 characters long.');
            }
            if ($newPw !== $confPw) {
                throw new Exception('New password and confirmation do not match.');
            }
            $stMe = $pdo->prepare('SELECT id, password FROM users WHERE id = ? LIMIT 1');
            $stMe->execute([(int)$u['id']]);
            $meRow = $stMe->fetch();
            if (!$meRow || !password_verify($curPw, (string)$meRow['password'])) {
                throw new Exception('Your current password is incorrect.');
            }
            if (password_verify($newPw, (string)$meRow['password'])) {
                throw new Exception('Please choose a new password different from your current password.');
            }
            $newHash = password_hash($newPw, PASSWORD_DEFAULT);
            $pdo->prepare('UPDATE users SET password = ? WHERE id = ?')
                ->execute([$newHash, (int)$u['id']]);
            // Option B: Keep Central Auth DB (u893272946_kmc_eco_db.users) as the single password source of truth
            $centralAuthFile = __DIR__ . '/../../KMC_ECO_System/shared/central_auth.php';
            if (is_file($centralAuthFile)) {
                require_once $centralAuthFile;
                $stCid = $pdo->prepare('SELECT central_user_id FROM users WHERE id = ? LIMIT 1');
                $stCid->execute([(int)$u['id']]);
                $cUid = (int)($stCid->fetchColumn() ?: 0);
                if ($cUid > 0) {
                    kmc_central_update_password($cUid, $newHash);
                }
            }
            log_audit('Changed own password', $u['branch_id'] ?? null, 'Self-service password updated by ' . ($u['username'] ?? 'user'));
            flash('Your password has been updated successfully.');
            header('Location: index.php?page=change_password');
            exit;
        }

    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        flash('Action Failed: ' . $e->getMessage());
        header('Location: ' . ($_SERVER['HTTP_REFERER'] ?? 'index.php?page='.$page));
        exit;
    }
}

require 'includes/header.php';

if ($page === 'dashboard'):
    // Scope conditions
    $scopeParams = [];
    $scopeWhereInv = '';
    $scopeWhereM = '';

    if ($branchFilter) {
        $scopeWhereInv = ' AND bi.branch_id = ?';
        $scopeWhereM = ' AND m.branch_id = ?';
        $scopeParams[] = $branchFilter;
    } elseif ($companyFilter) {
        $scopeWhereInv = ' AND b.company_id = ?';
        $scopeWhereM = ' AND b.company_id = ?';
        $scopeParams[] = $companyFilter;
    }

    // Total SKUs (scoped to active branch/company when selected)
    if ($branchFilter || $companyFilter) {
        $sqlSkus = "SELECT COUNT(DISTINCT bi.item_id) FROM branch_inventory bi JOIN branches b ON b.id = bi.branch_id WHERE 1=1" . $scopeWhereInv;
        $stmtSkus = $pdo->prepare($sqlSkus);
        $stmtSkus->execute($scopeParams);
        $totalSkus = (int)$stmtSkus->fetchColumn();
    } else {
        $totalSkus = (int)$pdo->query('SELECT COUNT(*) FROM items')->fetchColumn();
    }

    // Total Units in Stock (within scope)
    $sqlUnits = "SELECT COALESCE(SUM(bi.quantity), 0) FROM branch_inventory bi JOIN branches b ON b.id = bi.branch_id WHERE 1=1" . $scopeWhereInv;
    $stmtUnits = $pdo->prepare($sqlUnits);
    $stmtUnits->execute($scopeParams);
    $totalUnits = (int)$stmtUnits->fetchColumn();

    // Low stock count (within scope)
    $sqlLow = "SELECT COUNT(*) FROM branch_inventory bi JOIN branches b ON b.id = bi.branch_id WHERE bi.quantity > 0 AND bi.quantity <= bi.reorder_level" . $scopeWhereInv;
    $stmtLow = $pdo->prepare($sqlLow);
    $stmtLow->execute($scopeParams);
    $lowCount = (int)$stmtLow->fetchColumn();

    // Out of stock count (within scope)
    $sqlOut = "SELECT COUNT(*) FROM branch_inventory bi JOIN branches b ON b.id = bi.branch_id WHERE bi.quantity = 0" . $scopeWhereInv;
    $stmtOut = $pdo->prepare($sqlOut);
    $stmtOut->execute($scopeParams);
    $outCount = (int)$stmtOut->fetchColumn();

    // In Transit Transfers count
    $sqlTrf = "SELECT COUNT(*) FROM transfers WHERE status = 'In Transit'";
    if (!$isAdmin && !empty($u['branch_id'])) {
        $sqlTrf .= " AND (from_branch_id = ".(int)$u['branch_id']." OR to_branch_id = ".(int)$u['branch_id'].")";
    }
    $inTransitCount = (int)$pdo->query($sqlTrf)->fetchColumn();

    // Recent Stock Movements with Dynamic Dropdown Filters
    $dashDate = trim($_GET['dash_date'] ?? 'latest');
    $dashType = trim($_GET['dash_type'] ?? '');
    $dashBrand = trim($_GET['dash_brand'] ?? '');
    $dashBranch = (int)($_GET['dash_branch'] ?? 0);

    $recentParams = $scopeParams;
    $sqlRecent = "
        SELECT m.*, 
               b.name AS branch_name, c.name AS company_name,
               i.sku, i.brand, i.tire_size, i.model_pattern,
               u.name AS user_name
        FROM movements m
        JOIN branches b ON b.id = m.branch_id
        JOIN companies c ON c.id = b.company_id
        JOIN items i ON i.id = m.item_id
        LEFT JOIN users u ON u.id = m.created_by
        WHERE 1=1 " . $scopeWhereM . "
    ";

    if ($dashBranch > 0) {
        $sqlRecent .= " AND m.branch_id = ?";
        $recentParams[] = $dashBranch;
    }
    if ($dashType !== '') {
        $sqlRecent .= " AND m.movement_type = ?";
        $recentParams[] = $dashType;
    }
    if ($dashBrand !== '') {
        $sqlRecent .= " AND i.brand = ?";
        $recentParams[] = $dashBrand;
    }

    if ($dashDate === 'today') {
        $sqlRecent .= " AND DATE(m.transaction_date) = CURDATE()";
    } elseif ($dashDate === 'yesterday') {
        $sqlRecent .= " AND DATE(m.transaction_date) = CURDATE() - INTERVAL 1 DAY";
    } elseif ($dashDate === 'last_7') {
        $sqlRecent .= " AND m.transaction_date >= CURDATE() - INTERVAL 7 DAY";
    } elseif ($dashDate === 'last_30') {
        $sqlRecent .= " AND m.transaction_date >= CURDATE() - INTERVAL 30 DAY";
    } elseif ($dashDate === 'this_month') {
        $sqlRecent .= " AND YEAR(m.transaction_date) = YEAR(CURDATE()) AND MONTH(m.transaction_date) = MONTH(CURDATE())";
    }

    $dashOrder = ($dashDate === 'oldest') ? "ASC" : "DESC";
    $sqlRecent .= " ORDER BY m.transaction_date {$dashOrder}, m.id {$dashOrder} LIMIT 25";
    $stmtRecent = $pdo->prepare($sqlRecent);
    $stmtRecent->execute($recentParams);
    $recentMoves = $stmtRecent->fetchAll();

    $dashBrands = $pdo->query('SELECT DISTINCT brand FROM items ORDER BY brand')->fetchAll(PDO::FETCH_COLUMN);
    $dashBranches = [];
    if ($isAdmin) {
        $dashBranches = $allBranches;
    } elseif ($isCompanyWideStaff) {
        $dashBranches = $staffCompanyBranches;
    }
?>
  <div class="welcome">
    <div>
      <h1>Welcome, <?= h(explode(' ', $u['name'] ?? 'User')[0]) ?>!</h1>
      <p>Tire &amp; Gulong Inventory Monitoring &bull; Quantity tracking across Sun Maru, Marpe, and CMR8.</p>
    </div>
    <div style="display: flex; gap: 8px; flex-wrap: wrap;">
      <a class="btn primary" href="index.php?page=movements">
        <svg style="width: 15px; height: 15px; fill: currentColor;" viewBox="0 0 24 24"><path d="M19 13h-6v6h-2v-6H5v-2h6V5h2v6h6v2z"/></svg>
        <span>Record Stock In / Out</span>
      </a>
      <a class="btn light" href="index.php?page=transfers">
        <svg style="width: 15px; height: 15px; fill: currentColor;" viewBox="0 0 24 24"><path d="M19 7v4H5.83l3.58-3.59L8 6l-6 6 6 6 1.41-1.41L5.83 13H21V7h-2z"/></svg>
        <span>Dispatch Transfer</span>
      </a>
    </div>
  </div>

  <?php if ($pendingTransfersCount > 0): ?>
    <div class="alert warning" style="margin-bottom: 20px; display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 10px;">
      <div>
        <strong>Heads Up:</strong> You have <b><?= $pendingTransfersCount ?></b> incoming transfer shipment(s) currently <em>In Transit</em>.
      </div>
      <a href="index.php?page=transfers" class="btn primary" style="padding: 6px 14px; font-size: 12.5px;">Review &amp; Confirm Receipt &rarr;</a>
    </div>
  <?php endif; ?>

  <div class="stats">
    <div class="stat-card">
      <span class="stat-icon blue">
        <svg viewBox="0 0 24 24"><path d="M4 6H2v14c0 1.1.9 2 2 2h14v-2H4V6zm16-4H8c-1.1 0-2 .9-2 2v12c0 1.1.9 2 2 2h12c1.1 0 2-.9 2-2V4c0-1.1-.9-2-2-2zm0 14H8V4h12v12z"/></svg>
      </span>
      <small>Total Registered SKUs</small>
      <strong><?= $totalSkus ?></strong>
      <em>Products (SKUs) models</em>
    </div>

    <div class="stat-card">
      <span class="stat-icon green">
        <svg viewBox="0 0 24 24"><path d="M19 3H5c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h14c1.1 0 2-.9 2-2V5c0-1.1-.9-2-2-2zm-5 14H7v-2h7v2zm3-4H7v-2h10v2zm0-4H7V7h10v2z"/></svg>
      </span>
      <small>Physical Stock On Hand</small>
      <strong><?= number_format($totalUnits) ?> pcs</strong>
      <em><?= htmlspecialchars(strip_tags($activeScopeText)) ?></em>
    </div>

    <div class="stat-card">
      <span class="stat-icon amber">
        <svg viewBox="0 0 24 24"><path d="M1 21h22L12 2 1 21zm12-3h-2v-2h2v2zm0-4h-2v-4h2v4z"/></svg>
      </span>
      <small>Low Stock Alerts</small>
      <strong><?= $lowCount ?></strong>
      <em>At or below reorder level (5 pcs)</em>
    </div>

    <div class="stat-card">
      <span class="stat-icon red">
        <svg viewBox="0 0 24 24"><path d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm1 15h-2v-2h2v2zm0-4h-2V7h2v6z"/></svg>
      </span>
      <small>Out of Stock SKUs</small>
      <strong><?= $outCount ?></strong>
      <em>Zero physical quantity</em>
    </div>
  </div>

  <!-- Participating Companies / Assigned Store Summary Cards -->
  <?php if ($isAdmin): ?>
    <?php
      $companiesSummary = $pdo->query("
          SELECT c.*, 
                 (SELECT COUNT(*) FROM branches b WHERE b.company_id = c.id) AS branch_count,
                 (SELECT COALESCE(SUM(bi.quantity), 0) FROM branch_inventory bi JOIN branches b ON b.id = bi.branch_id WHERE b.company_id = c.id) AS company_stock
          FROM companies c
          ORDER BY c.name
      ")->fetchAll();
    ?>
    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(260px, 1fr)); gap: 14px; margin-bottom: 24px;">
      <?php foreach ($companiesSummary as $cs): 
        $isSelectedComp = ($companyFilter == $cs['id'] && !$branchFilter);
      ?>
        <a href="index.php?page=dashboard&switch_filter=1&scope_val=<?= $isSelectedComp ? '' : 'company_'.$cs['id'] ?>" style="text-decoration: none; background: #FFFFFF; border: <?= $isSelectedComp ? '2px solid #D4AF37' : '1px solid #E2E8F0' ?>; border-radius: 12px; padding: 14px 18px; display: flex; align-items: center; justify-content: space-between; gap: 14px; box-shadow: var(--shadow-sm); transition: transform 0.15s ease;" title="Click to filter by <?= h($cs['name']) ?>">
          <div style="display: flex; align-items: center; gap: 12px;">
            <div style="width: 50px; height: 50px; background: #F8FAFC; border: 1px solid #E2E8F0; border-radius: 10px; display: flex; align-items: center; justify-content: center; padding: 5px; flex-shrink: 0; box-shadow: 0 1px 2px rgba(0,0,0,0.03);">
              <?php if (!empty($cs['logo'])): ?>
                <img src="<?= h($cs['logo']) ?>" alt="<?= h($cs['name']) ?>" style="max-height: 100%; max-width: 100%; object-fit: contain;">
              <?php else: ?>
                <span style="font-size: 13px; font-weight: 800; color: #0284C7; letter-spacing: 0.04em;"><?= h(substr($cs['code'], 0, 5)) ?></span>
              <?php endif; ?>
            </div>
            <div>
              <h4 style="margin: 0; font-size: 14.5px; color: #0B132B;"><?= h($cs['name']) ?></h4>
              <span style="font-size: 12px; color: #64748B;"><?= (int)$cs['branch_count'] ?> Store Branch(es)</span>
            </div>
          </div>
          <div style="text-align: right;">
            <strong style="font-size: 17px; color: #0B132B; display: block;"><?= number_format($cs['company_stock']) ?></strong>
            <small style="font-size: 10.5px; color: #10B981; font-weight: 700; text-transform: uppercase;">pcs total</small>
          </div>
        </a>
      <?php endforeach; ?>
    </div>
  <?php else: ?>
    <!-- Staff User: Strictly display only their Assigned Store Location -->
    <?php
      $stBranch = $pdo->prepare("
          SELECT b.*, c.name AS company_name, c.logo AS company_logo,
                 (SELECT COALESCE(SUM(bi.beginning_quantity), 0) FROM branch_inventory bi WHERE bi.branch_id = b.id) AS beg_stock,
                 (SELECT COALESCE(SUM(bi.quantity), 0) FROM branch_inventory bi WHERE bi.branch_id = b.id) AS curr_stock
          FROM branches b
          JOIN companies c ON c.id = b.company_id
          WHERE b.id = ?
      ");
      $stBranch->execute([(int)($u['branch_id'] ?? 0)]);
      $myStore = $stBranch->fetch();
    ?>
    <?php if ($myStore): ?>
      <div style="background: #FFFFFF; border: 1px solid #E2E8F0; border-radius: 12px; padding: 16px 20px; display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 16px; margin-bottom: 24px; box-shadow: var(--shadow-sm);">
        <div style="display: flex; align-items: center; gap: 14px;">
          <?php if (!empty($myStore['company_logo'])): ?>
            <div style="width: 54px; height: 54px; background: #F8FAFC; border: 1px solid #E2E8F0; border-radius: 10px; display: flex; align-items: center; justify-content: center; padding: 5px; flex-shrink: 0;">
              <img src="<?= h($myStore['company_logo']) ?>" alt="<?= h($myStore['company_name']) ?>" style="max-height: 100%; max-width: 100%; object-fit: contain;">
            </div>
          <?php endif; ?>
          <div>
            <span style="font-size: 11px; font-weight: 700; text-transform: uppercase; color: #936D06; background: rgba(212, 175, 55, 0.2); padding: 2px 8px; border-radius: 99px;">Assigned Store Location</span>
            <h4 style="margin: 4px 0 2px; font-size: 16px; color: #0B132B;"><?= h($myStore['company_name']) ?> &mdash; <?= h($myStore['name']) ?></h4>
            <span style="font-size: 12px; color: #64748B;">Branch Code: <code><?= h($myStore['code']) ?></code> &bull; <?= h($myStore['address'] ?: 'Store Location') ?></span>
          </div>
        </div>
        <div style="display: flex; gap: 24px; align-items: center;">
          <div style="text-align: right;">
            <small style="font-size: 11px; color: #64748B; display: block;">Beginning Inventory</small>
            <strong style="font-size: 16px; color: #475569;"><?= number_format($myStore['beg_stock']) ?> pcs</strong>
          </div>
          <div style="text-align: right;">
            <small style="font-size: 11px; color: #10B981; font-weight: 700; text-transform: uppercase; display: block;">Current Store Stock</small>
            <strong style="font-size: 18px; color: #0B132B;"><?= number_format($myStore['curr_stock']) ?> pcs</strong>
          </div>
        </div>
      </div>
    <?php endif; ?>
  <?php endif; ?>

  <div class="panel">
    <div class="panel-head">
      <div>
        <h3>Recent Stock Movements</h3>
        <p>Latest deliveries (Stock In), sales (Stock Out), transfers, and adjustments</p>
      </div>
      <a href="index.php?page=reports" class="btn light" style="font-size: 12px; padding: 6px 12px;">
        <span>View Full History &rarr;</span>
      </a>
    </div>

    <!-- Dashboard Recent Movements Dropdown Filter Bar (Latest Dates Default) -->
    <form method="get" class="searchbar filter-bar dashboard-filter-bar">
      <input type="hidden" name="page" value="dashboard">
      
      <!-- Date Filter Dropdown (Default: Latest Dates) -->
      <label>
        <span>📅 Date:</span>
        <select name="dash_date" onchange="this.form.submit()" style="font-weight: 600;">
          <option value="latest" <?= $dashDate === 'latest' ? 'selected' : '' ?>>Latest Dates (Default)</option>
          <option value="today" <?= $dashDate === 'today' ? 'selected' : '' ?>>Today</option>
          <option value="yesterday" <?= $dashDate === 'yesterday' ? 'selected' : '' ?>>Yesterday</option>
          <option value="last_7" <?= $dashDate === 'last_7' ? 'selected' : '' ?>>Last 7 Days</option>
          <option value="last_30" <?= $dashDate === 'last_30' ? 'selected' : '' ?>>Last 30 Days</option>
          <option value="this_month" <?= $dashDate === 'this_month' ? 'selected' : '' ?>>This Month</option>
          <option value="oldest" <?= $dashDate === 'oldest' ? 'selected' : '' ?>>Oldest Dates First</option>
        </select>
      </label>

      <!-- Movement Type Dropdown -->
      <label>
        <span>📦 Type:</span>
        <select name="dash_type" onchange="this.form.submit()">
          <option value="">All Movement Types</option>
          <option value="IN" <?= $dashType === 'IN' ? 'selected' : '' ?>>Stock IN (Deliveries)</option>
          <option value="OUT" <?= $dashType === 'OUT' ? 'selected' : '' ?>>Stock OUT (Sales)</option>
          <option value="TRANSFER_DISPATCH" <?= $dashType === 'TRANSFER_DISPATCH' ? 'selected' : '' ?>>Transfer Out</option>
          <option value="TRANSFER_RECEIVE" <?= $dashType === 'TRANSFER_RECEIVE' ? 'selected' : '' ?>>Transfer In</option>
          <option value="ADJUSTMENT" <?= $dashType === 'ADJUSTMENT' ? 'selected' : '' ?>>Adjustments</option>
        </select>
      </label>

      <!-- Tire Brand Dropdown -->
      <label>
        <span>🏷️ Brand:</span>
        <select name="dash_brand" onchange="this.form.submit()">
          <option value="">All Tire Brands</option>
          <?php foreach ($dashBrands as $db): ?>
            <option value="<?= h($db) ?>" <?= $dashBrand === $db ? 'selected' : '' ?>><?= h($db) ?></option>
          <?php endforeach; ?>
        </select>
      </label>

      <?php if (!empty($dashBranches)): ?>
      <!-- Store Location Dropdown -->
      <label>
        <span>🏢 Branch:</span>
        <select name="dash_branch" onchange="this.form.submit()">
          <option value="">All Scoped Branches</option>
          <?php foreach ($dashBranches as $dbh): ?>
            <option value="<?= (int)$dbh['id'] ?>" <?= $dashBranch === (int)$dbh['id'] ? 'selected' : '' ?>>
              <?= h(($dbh['company_name'] ?? '') . ' — ' . $dbh['name']) ?>
            </option>
          <?php endforeach; ?>
        </select>
      </label>
      <?php endif; ?>

      <?php if ($dashDate !== 'latest' || $dashType !== '' || $dashBrand !== '' || $dashBranch > 0): ?>
        <div class="filter-btn-group">
          <a href="index.php?page=dashboard" class="btn light">Reset</a>
        </div>
      <?php endif; ?>
    </form>

    <div class="table-wrap">
      <table>
        <thead>
          <tr>
            <th>Date &amp; Time</th>
            <th>Reference No</th>
            <th>Type</th>
            <th>Store Branch</th>
            <th>Tire Item Details</th>
            <th>Quantity</th>
            <th>Balance After</th>
            <th>Processed By</th>
          </tr>
        </thead>
        <tbody>
          <?php if (!$recentMoves): ?>
            <tr>
              <td colspan="8" class="empty">No stock transactions recorded yet for this location.</td>
            </tr>
          <?php endif; ?>
          <?php foreach ($recentMoves as $rm): ?>
            <tr>
              <td><?= h(date('M d, Y h:i A', strtotime($rm['transaction_date']))) ?></td>
              <td><code><?= h($rm['reference_no'] ?: '—') ?></code></td>
              <td>
                <?php if ($rm['movement_type'] === 'IN'): ?>
                  <span class="pill pill-green">Stock IN</span>
                <?php elseif ($rm['movement_type'] === 'OUT'): ?>
                  <span class="pill pill-blue">Stock OUT</span>
                <?php elseif (strpos($rm['movement_type'], 'TRANSFER') !== false): ?>
                  <span class="pill pill-amber"><?= h(str_replace('_', ' ', $rm['movement_type'])) ?></span>
                <?php else: ?>
                  <span class="pill pill-red">Adjustment</span>
                <?php endif; ?>
              </td>
              <td>
                <b><?= h($rm['branch_name']) ?></b>
                <small class="subline"><?= h($rm['company_name']) ?></small>
              </td>
              <td>
                <b><?= h($rm['brand']) ?> <?= h($rm['tire_size']) ?></b>
                <small class="subline"><?= h($rm['model_pattern']) ?> &bull; <code><?= h($rm['sku']) ?></code></small>
              </td>
              <td><b><?= h($rm['quantity']) ?> pcs</b></td>
              <td><b><?= h($rm['balance_after']) ?> pcs</b></td>
              <td><?= h($rm['user_name'] ?? 'System') ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>

<?php elseif ($page === 'items'):
    // Ensure category column exists in items table (transparent migration)
    try {
        $colsTest = $pdo->query("SHOW COLUMNS FROM items LIKE 'category'")->fetchAll();
        if (empty($colsTest)) {
            $pdo->exec("ALTER TABLE items ADD COLUMN category VARCHAR(50) NOT NULL DEFAULT 'tires' AFTER brand");
            $pdo->exec("UPDATE items SET category = 'batteries' WHERE tire_size LIKE 'BATTERY%'");
            $pdo->exec("UPDATE items SET category = 'rims' WHERE tire_size LIKE 'RIM%'");
            $pdo->exec("UPDATE items SET category = 'tubes' WHERE tire_size LIKE '%TUBE%'");
            $pdo->exec("UPDATE items SET category = 'flaps' WHERE tire_size = 'FLAP'");
            $pdo->exec("UPDATE items SET category = 'recap' WHERE tire_size LIKE '%RECAP%'");
            $pdo->exec("UPDATE items SET category = 'mc_tires' WHERE tire_size = 'MC TIRE'");
            $pdo->exec("UPDATE items SET category = 'accessories' WHERE tire_size IN ('TIRE VALVE', 'TIRE WEIGHTS', 'TIRE PATCHES')");
        }
    } catch (Exception $eCol) {
        // Fallback gracefully
    }

    $categoryPills = [
        'tires'       => ['label' => 'Tires',          'emoji' => '🛞', 'bg' => '#EFF6FF', 'color' => '#1E40AF', 'border' => '#BFDBFE'],
        'batteries'   => ['label' => 'Battery',        'emoji' => '🔋', 'bg' => '#FEF3C7', 'color' => '#92400E', 'border' => '#FDE68A'],
        'rims'        => ['label' => 'Wheels / Rim',   'emoji' => '⚙️', 'bg' => '#F3E8FF', 'color' => '#6B21A8', 'border' => '#E9D5FF'],
        'tubes'       => ['label' => 'Inner Tube',     'emoji' => '⭕', 'bg' => '#CFFAFE', 'color' => '#155E75', 'border' => '#A5F3FC'],
        'flaps'       => ['label' => 'Tire Flap',      'emoji' => '🛡️', 'bg' => '#F1F5F9', 'color' => '#334155', 'border' => '#CBD5E1'],
        'recap'       => ['label' => 'Recap Tire',     'emoji' => '♻️', 'bg' => '#DCFCE7', 'color' => '#166534', 'border' => '#BBF7D0'],
        'mc_tires'    => ['label' => 'Motorcycle',     'emoji' => '🏍️', 'bg' => '#EEF2FF', 'color' => '#3730A3', 'border' => '#C7D2FE'],
        'accessories' => ['label' => 'Accessories',    'emoji' => '🔧', 'bg' => '#FFEDD5', 'color' => '#9A3412', 'border' => '#FED7AA'],
        'general'     => ['label' => 'General Supply', 'emoji' => '📦', 'bg' => '#F8FAFC', 'color' => '#475569', 'border' => '#E2E8F0'],
    ];

    $detectCategory = function($it) {
        if (!empty($it['category'])) return $it['category'];
        $ts = strtoupper($it['tire_size'] ?? '');
        if (strpos($ts, 'BATTERY') !== false) return 'batteries';
        if (strpos($ts, 'RIM') !== false) return 'rims';
        if (strpos($ts, 'TUBE') !== false) return 'tubes';
        if (trim($ts) === 'FLAP' || strpos($ts, 'FLAP') !== false) return 'flaps';
        if (strpos($ts, 'RECAP') !== false) return 'recap';
        if (strpos($ts, 'MC TIRE') !== false || strpos($ts, 'MOTORCYCLE') !== false) return 'mc_tires';
        if (in_array(trim($ts), ['TIRE VALVE', 'TIRE WEIGHTS', 'TIRE PATCHES'])) return 'accessories';
        return 'tires';
    };

    $edit = null;
    $editBegMap = [];
    if (isset($_GET['edit'])) {
        $s = $pdo->prepare('SELECT * FROM items WHERE id = ?');
        $s->execute([(int)$_GET['edit']]);
        $edit = $s->fetch();
        if ($edit) {
            $stBeg = $pdo->prepare('SELECT branch_id, beginning_quantity, quantity FROM branch_inventory WHERE item_id = ?');
            $stBeg->execute([(int)$edit['id']]);
            foreach ($stBeg->fetchAll() as $bRow) {
                $editBegMap[(int)$bRow['branch_id']] = $bRow;
            }
        }
    }

    $curEditCat = $edit ? $detectCategory($edit) : 'tires';

    $q = trim($_GET['q'] ?? '');
    $filterCategory = trim($_GET['category'] ?? '');
    $filterBrand = trim($_GET['brand'] ?? '');
    $filterSize = trim($_GET['tire_size'] ?? '');
    $filterItemBranch = (int)($_GET['item_branch'] ?? 0);

    // Fetch branches for Beginning Inventory input fields & Branch filter dropdown
    if ($isAdmin) {
        $allBranchesForBeg = $pdo->query('SELECT b.id, b.code, b.name, c.name AS company_name FROM branches b JOIN companies c ON c.id = b.company_id ORDER BY c.name, b.name')->fetchAll();
    } elseif (!empty($u['branch_id'])) {
        $stB = $pdo->prepare('SELECT b.id, b.code, b.name, c.name AS company_name FROM branches b JOIN companies c ON c.id = b.company_id WHERE b.id = ?');
        $stB->execute([(int)$u['branch_id']]);
        $allBranchesForBeg = $stB->fetchAll();
    } else {
        $stB = $pdo->prepare('SELECT b.id, b.code, b.name, c.name AS company_name FROM branches b JOIN companies c ON c.id = b.company_id WHERE b.company_id = ? ORDER BY b.name');
        $stB->execute([(int)($u['company_id'] ?? 0)]);
        $allBranchesForBeg = $stB->fetchAll();
    }

    $effectiveBranchId = $filterItemBranch > 0 ? $filterItemBranch : (int)$branchFilter;

    // Distinct brands and sizes scoped to active branch/company so dropdowns only show products carried by that branch
    if ($effectiveBranchId > 0) {
        $stBrList = $pdo->prepare('SELECT DISTINCT i.brand FROM items i JOIN branch_inventory bi ON bi.item_id = i.id WHERE bi.branch_id = ? ORDER BY i.brand');
        $stBrList->execute([$effectiveBranchId]);
        $brandsList = $stBrList->fetchAll(PDO::FETCH_COLUMN);

        $stSzList = $pdo->prepare('SELECT DISTINCT i.tire_size FROM items i JOIN branch_inventory bi ON bi.item_id = i.id WHERE bi.branch_id = ? ORDER BY i.tire_size');
        $stSzList->execute([$effectiveBranchId]);
        $sizesList = $stSzList->fetchAll(PDO::FETCH_COLUMN);
    } elseif ($companyFilter) {
        $stBrList = $pdo->prepare('SELECT DISTINCT i.brand FROM items i JOIN branch_inventory bi ON bi.item_id = i.id JOIN branches b ON b.id = bi.branch_id WHERE b.company_id = ? ORDER BY i.brand');
        $stBrList->execute([(int)$companyFilter]);
        $brandsList = $stBrList->fetchAll(PDO::FETCH_COLUMN);

        $stSzList = $pdo->prepare('SELECT DISTINCT i.tire_size FROM items i JOIN branch_inventory bi ON bi.item_id = i.id JOIN branches b ON b.id = bi.branch_id WHERE b.company_id = ? ORDER BY i.tire_size');
        $stSzList->execute([(int)$companyFilter]);
        $sizesList = $stSzList->fetchAll(PDO::FETCH_COLUMN);
    } else {
        $brandsList = $pdo->query('SELECT DISTINCT brand FROM items ORDER BY brand')->fetchAll(PDO::FETCH_COLUMN);
        $sizesList = $pdo->query('SELECT DISTINCT tire_size FROM items ORDER BY tire_size')->fetchAll(PDO::FETCH_COLUMN);
    }

    // Fetch all existing registered products & models for quick-select combobox dropdowns
    $allExistingItems = $pdo->query('SELECT id, sku, brand, tire_size, model_pattern, category, unit, reorder_level FROM items ORDER BY brand, tire_size, sku')->fetchAll();
    $modelsList = $pdo->query('SELECT DISTINCT model_pattern FROM items WHERE model_pattern IS NOT NULL AND model_pattern != "" ORDER BY model_pattern LIMIT 250')->fetchAll(PDO::FETCH_COLUMN);

    // Fetch items strictly scoped to the selected branch/company when filtered
    $params = [];
    if ($effectiveBranchId > 0) {
        $sql = "
            SELECT i.*, 
                   COALESCE(SUM(bi.quantity), 0) AS total_stock,
                   COALESCE(SUM(bi.beginning_quantity), 0) AS total_beg_stock
            FROM items i
            JOIN branch_inventory bi ON bi.item_id = i.id AND bi.branch_id = ?
            JOIN branches b ON b.id = bi.branch_id
            WHERE 1=1
        ";
        $params[] = $effectiveBranchId;
    } elseif ($companyFilter) {
        $sql = "
            SELECT i.*, 
                   COALESCE(SUM(bi.quantity), 0) AS total_stock,
                   COALESCE(SUM(bi.beginning_quantity), 0) AS total_beg_stock
            FROM items i
            JOIN branch_inventory bi ON bi.item_id = i.id
            JOIN branches b ON b.id = bi.branch_id AND b.company_id = ?
            WHERE 1=1
        ";
        $params[] = (int)$companyFilter;
    } else {
        $sql = "
            SELECT i.*, 
                   COALESCE(SUM(bi.quantity), 0) AS total_stock,
                   COALESCE(SUM(bi.beginning_quantity), 0) AS total_beg_stock
            FROM items i
            LEFT JOIN branch_inventory bi ON bi.item_id = i.id
            LEFT JOIN branches b ON b.id = bi.branch_id
            WHERE 1=1
        ";
    }

    if ($q !== '') {
        $sql .= " AND (i.sku LIKE ? OR i.brand LIKE ? OR i.tire_size LIKE ? OR i.model_pattern LIKE ? OR i.description LIKE ?)";
        $params[] = "%$q%";
        $params[] = "%$q%";
        $params[] = "%$q%";
        $params[] = "%$q%";
        $params[] = "%$q%";
    }
    if ($filterCategory !== '') {
        if ($filterCategory === 'tires') {
            $sql .= " AND (i.category = 'tires' OR (i.category IS NULL AND i.tire_size NOT LIKE 'BATTERY%' AND i.tire_size NOT LIKE 'RIM%' AND i.tire_size NOT LIKE '%TUBE%' AND i.tire_size != 'FLAP' AND i.tire_size NOT LIKE '%RECAP%' AND i.tire_size != 'MC TIRE' AND i.tire_size NOT LIKE 'TIRE %'))";
        } elseif ($filterCategory === 'batteries') {
            $sql .= " AND (i.category = 'batteries' OR i.tire_size LIKE 'BATTERY%')";
        } elseif ($filterCategory === 'rims') {
            $sql .= " AND (i.category = 'rims' OR i.tire_size LIKE 'RIM%')";
        } elseif ($filterCategory === 'tubes') {
            $sql .= " AND (i.category = 'tubes' OR i.tire_size LIKE '%TUBE%')";
        } elseif ($filterCategory === 'flaps') {
            $sql .= " AND (i.category = 'flaps' OR i.tire_size = 'FLAP')";
        } elseif ($filterCategory === 'recap') {
            $sql .= " AND (i.category = 'recap' OR i.tire_size LIKE '%RECAP%')";
        } elseif ($filterCategory === 'mc_tires') {
            $sql .= " AND (i.category = 'mc_tires' OR i.tire_size = 'MC TIRE')";
        } elseif ($filterCategory === 'accessories') {
            $sql .= " AND (i.category = 'accessories' OR i.tire_size IN ('TIRE VALVE', 'TIRE WEIGHTS', 'TIRE PATCHES'))";
        } elseif ($filterCategory === 'general') {
            $sql .= " AND (i.category = 'general')";
        }
    }
    if ($filterBrand !== '') {
        $sql .= " AND i.brand = ?";
        $params[] = $filterBrand;
    }
    if ($filterSize !== '') {
        $sql .= " AND i.tire_size = ?";
        $params[] = $filterSize;
    }

    $sql .= " GROUP BY i.id ORDER BY i.brand, i.tire_size, i.sku";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $itemList = $stmt->fetchAll();

    $pendingForceDel = $_SESSION['pending_force_delete_item'] ?? null;
    unset($_SESSION['pending_force_delete_item']);
?>
  <?php if ($isAdmin && is_array($pendingForceDel) && !empty($pendingForceDel['id'])): ?>
    <div style="background:#FEF2F2;border:1.5px solid #FCA5A5;border-radius:12px;padding:14px 18px;margin-bottom:16px;display:flex;align-items:center;justify-content:space-between;gap:14px;flex-wrap:wrap;">
      <div style="color:#991B1B;font-size:13px;line-height:1.45;">
        <b>⚠️ Product has <?= (int)$pendingForceDel['real_cnt'] ?> stock transaction(s):</b>
        <span><?= h($pendingForceDel['label']) ?></span><br>
        <small style="color:#7F1D1D;">If this was an accidental <b>double entry</b>, you can permanently delete this product and its <?= (int)$pendingForceDel['total_cnt'] ?> associated movement record(s).</small>
      </div>
      <div style="display:flex;gap:8px;align-items:center;">
        <form method="post" onsubmit="return confirm('PERMANENTLY delete <?= h(addslashes($pendingForceDel['label'])) ?> and its <?= (int)$pendingForceDel['total_cnt'] ?> movement record(s)? This cannot be undone.');">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="delete_item">
          <input type="hidden" name="id" value="<?= (int)$pendingForceDel['id'] ?>">
          <input type="hidden" name="force_delete" value="1">
          <input type="hidden" name="return_q" value="<?= h($q) ?>">
          <button type="submit" class="btn" style="background:#DC2626;color:#FFFFFF;border:none;padding:8px 14px;font-size:12.5px;font-weight:700;border-radius:8px;cursor:pointer;">🗑️ Force Delete Duplicate SKU</button>
        </form>
        <a href="index.php?page=items" class="btn light" style="padding:8px 12px;font-size:12.5px;">Cancel</a>
      </div>
    </div>
  <?php endif; ?>
  <div class="two-col">
    <!-- Product Form -->
    <div class="panel">
      <div class="panel-head">
        <div>
          <h3><?= $edit ? 'Edit Product Record' : 'Register New Product SKU' ?></h3>
          <p>Add &amp; manage Tires, Batteries, Wheels, Inner Tubes, Flaps, Recaps, Accessories &amp; General Supplies</p>
        </div>
      </div>

      <form method="post" class="form-grid" id="productForm">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="save_item">
        <input type="hidden" name="id" value="<?= h($edit['id'] ?? '') ?>">

        <!-- Quick-Select from Existing Products Combobox -->
        <div class="span-2" style="background: #EFF6FF; border: 1.5px dashed #3B82F6; padding: 12px; border-radius: var(--radius-md); box-sizing: border-box; width: 100%; max-width: 100%;">
          <div style="display: flex; justify-content: space-between; align-items: flex-start; flex-wrap: wrap; gap: 4px; margin-bottom: 6px;">
            <b style="font-size: 12.5px; color: #1E40AF; display: flex; align-items: center; gap: 6px;">
              <span>⚡ Quick-Select Existing Product (Auto-Fill Form):</span>
            </b>
            <small style="color: #64748B; font-size: 11px;">Pick from dropdown OR type details manually below</small>
          </div>
          <input list="existing_products_datalist" id="quick_product_select" placeholder="🔍 Type or click to choose from <?= count($allExistingItems) ?> existing products (e.g. MRF 11R22.5, AMARON 3SM)..." onchange="autoFillFromExisting(this.value)" style="background: #FFFFFF; font-size: 13px; font-weight: 500; width: 100%; max-width: 100%; box-sizing: border-box;">
          <datalist id="existing_products_datalist">
            <?php foreach ($allExistingItems as $exIt): 
              $exCat = $detectCategory($exIt);
              $exLabel = $exIt['brand'] . ' ' . $exIt['tire_size'] . ' (' . $exIt['model_pattern'] . ') — ' . $exIt['sku'];
            ?>
              <option value="<?= h($exLabel) ?>" 
                      data-cat="<?= h($exCat) ?>"
                      data-brand="<?= h($exIt['brand']) ?>"
                      data-size="<?= h($exIt['tire_size']) ?>"
                      data-model="<?= h($exIt['model_pattern']) ?>"
                      data-unit="<?= h($exIt['unit']) ?>"
                      data-reorder="<?= (int)$exIt['reorder_level'] ?>"><?= h($exIt['sku']) ?></option>
            <?php endforeach; ?>
          </datalist>
        </div>

        <!-- 1. Product Category Selection -->
        <label class="span-2" style="background: #F8FAFC; border: 1.5px solid #CBD5E1; padding: 12px; border-radius: var(--radius-md); box-sizing: border-box; width: 100%; max-width: 100%;">
          <span style="font-size: 13px; font-weight: 700; color: #0B132B; display: flex; align-items: center; flex-wrap: wrap; gap: 6px; margin-bottom: 6px;">
            <span>📦 Product Category *</span>
            <small style="font-weight: 400; color: #64748B;">(Adapts fields &amp; SKU auto-generator)</small>
          </span>
          <select name="category" id="prod_category" required onchange="handleCategoryChange(this.value)" style="font-size: 13px; font-weight: 600; background: #FFFFFF; border-color: #94A3B8; width: 100%; max-width: 100%; min-width: 0; box-sizing: border-box; text-overflow: ellipsis;">
            <option value="tires" <?= $curEditCat === 'tires' ? 'selected' : '' ?>>🛞 Commercial &amp; Passenger Tires (TBR, PCR, SUV, Truck)</option>
            <option value="batteries" <?= $curEditCat === 'batteries' ? 'selected' : '' ?>>🔋 Automotive &amp; Commercial Batteries (Amaron, GS Yuasa, Incoe, etc.)</option>
            <option value="rims" <?= $curEditCat === 'rims' ? 'selected' : '' ?>>⚙️ Wheels, Rims &amp; Lock Rings (10-Hole, 8-Hole, Demountable)</option>
            <option value="tubes" <?= $curEditCat === 'tubes' ? 'selected' : '' ?>>⭕ Inner Tubes &amp; Ibaba Tubes (Commercial &amp; Passenger)</option>
            <option value="flaps" <?= $curEditCat === 'flaps' ? 'selected' : '' ?>>🛡️ Tire Flaps (Truck &amp; Heavy Equipment)</option>
            <option value="recap" <?= $curEditCat === 'recap' ? 'selected' : '' ?>>♻️ Recap &amp; Parecap Tires (Cold Cure, Drive Lug)</option>
            <option value="mc_tires" <?= $curEditCat === 'mc_tires' ? 'selected' : '' ?>>🏍️ Motorcycle Tires (Scooter, Underbone, Big Bike)</option>
            <option value="accessories" <?= $curEditCat === 'accessories' ? 'selected' : '' ?>>🔧 Valves, Weights, Patches &amp; Vulcanizing Supplies</option>
            <option value="general" <?= $curEditCat === 'general' ? 'selected' : '' ?>>📦 General Automotive Supplies &amp; Spare Parts</option>
          </select>
        </label>

        <!-- 2. SKU / Item Code with Auto-Generator -->
        <label>
          <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 4px;">
            <span>SKU / Product Code *</span>
            <button type="button" onclick="generateSKU()" style="background: none; border: none; color: #2563EB; font-size: 11.5px; font-weight: 700; cursor: pointer; text-decoration: underline; padding: 0;">
              ⚡ Auto-Generate SKU
            </button>
          </div>
          <input name="sku" id="prod_sku" required value="<?= h($edit['sku'] ?? '') ?>" placeholder="e.g. SKU-11R225-MRF-MIX16PR">
        </label>

        <!-- 3. Brand / Manufacturer (Combobox: Dropdown list + Manual typing) -->
        <label>
          <span id="lbl_brand">Brand / Manufacturer *</span>
          <input name="brand" id="prod_brand" list="brand_datalist" required value="<?= h($edit['brand'] ?? '') ?>" placeholder="Choose from list or type new brand...">
          <datalist id="brand_datalist">
            <?php foreach ($brandsList as $b): ?>
              <option value="<?= h($b) ?>"></option>
            <?php endforeach; ?>
          </datalist>
          <small id="hint_brand" style="color: #64748B; font-size: 11px; margin-top: 3px; display: block;">Pick from dropdown or type any new brand</small>
        </label>

        <!-- 4. Size / Capacity / Dimension (Combobox: Dropdown list + Manual typing) -->
        <label>
          <span id="lbl_size">Size / Dimension / Capacity *</span>
          <input name="tire_size" id="prod_size" list="size_datalist" required value="<?= h($edit['tire_size'] ?? '') ?>" placeholder="Choose from list or type new size...">
          <datalist id="size_datalist">
            <?php foreach ($sizesList as $sz): ?>
              <option value="<?= h($sz) ?>"></option>
            <?php endforeach; ?>
          </datalist>
        </label>

        <!-- 5. Model / Pattern / Specification (Combobox: Dropdown list + Manual typing) -->
        <label>
          <span id="lbl_model">Model / Pattern / Specification *</span>
          <input name="model_pattern" id="prod_model" list="model_datalist" required value="<?= h($edit['model_pattern'] ?? '') ?>" placeholder="Choose from list or type new pattern...">
          <datalist id="model_datalist">
            <?php foreach ($modelsList as $m): ?>
              <option value="<?= h($m) ?>"></option>
            <?php endforeach; ?>
          </datalist>
        </label>

        <!-- 6. Unit of Measure -->
        <label>
          Unit of Measure *
          <select name="unit" id="prod_unit" style="font-weight: 600;">
            <option value="pcs" <?= ($edit['unit'] ?? 'pcs') === 'pcs' ? 'selected' : '' ?>>pcs (Pieces - Default)</option>
            <option value="set" <?= ($edit['unit'] ?? '') === 'set' ? 'selected' : '' ?>>set (Sets - e.g. Rim + Ring set)</option>
            <option value="box" <?= ($edit['unit'] ?? '') === 'box' ? 'selected' : '' ?>>box (Boxes / Cases - e.g. Box of Valves)</option>
            <option value="pack" <?= ($edit['unit'] ?? '') === 'pack' ? 'selected' : '' ?>>pack (Packs)</option>
            <option value="pair" <?= ($edit['unit'] ?? '') === 'pair' ? 'selected' : '' ?>>pair (Pairs)</option>
            <option value="roll" <?= ($edit['unit'] ?? '') === 'roll' ? 'selected' : '' ?>>roll (Rolls)</option>
            <option value="can" <?= ($edit['unit'] ?? '') === 'can' ? 'selected' : '' ?>>can / pail (Fluids / Sealants)</option>
          </select>
        </label>

        <!-- 7. Reorder Alert Level -->
        <label>
          Reorder Alert Level
          <input type="number" min="0" name="reorder_level" value="<?= h($edit['reorder_level'] ?? 5) ?>">
        </label>

        <!-- 8. Description / Notes -->
        <label class="span-2">
          Description / Vehicle Fitment / Application Notes
          <textarea name="description" rows="2" placeholder="e.g. Commercial 10-wheeler steer axle; or Heavy-duty truck battery; or Tubeless passenger rim..."><?= h($edit['description'] ?? '') ?></textarea>
        </label>

        <!-- 9. Initial Beginning Inventory per Branch -->
        <div class="span-2" style="background: #F8FAFC; border: 1px solid #E2E8F0; padding: 14px; border-radius: var(--radius-md); margin-top: 4px; box-sizing: border-box; width: 100%; max-width: 100%;">
          <b style="color: #0B132B; font-size: 13px; display: block; margin-bottom: 4px;">
            <?= $edit ? 'Beginning Inventory per Branch (Physical Stock):' : 'Initial Beginning Inventory per Branch:' ?>
          </b>
          <small style="color: #64748B; display: block; margin-bottom: 12px;">
            <?= $edit ? 'View or update the starting physical stock balance per store location:' : 'Enter the starting physical stock count for each location:' ?>
          </small>
          <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(140px, 1fr)); gap: 10px; width: 100%; box-sizing: border-box;">
            <?php foreach ($allBranchesForBeg as $ab): 
              $begVal = isset($editBegMap[(int)$ab['id']]) ? (int)$editBegMap[(int)$ab['id']]['beginning_quantity'] : 0;
              $curVal = isset($editBegMap[(int)$ab['id']]) ? (int)$editBegMap[(int)$ab['id']]['quantity'] : 0;
            ?>
              <label style="margin: 0; font-size: 12px; font-weight: 600;">
                <?= h($ab['company_name']) ?> &bull; <?= h($ab['name']) ?>
                <?php if ($edit): ?>
                  <span style="font-weight: 400; color: #64748B; font-size: 11px;">(Curr: <?= $curVal ?> <?= h($edit['unit'] ?? 'pcs') ?>)</span>
                <?php endif; ?>
                <input type="number" min="0" name="beg_branch_<?= $ab['id'] ?>" value="<?= $begVal ?>" style="padding: 6px 10px; font-size: 13px;">
              </label>
            <?php endforeach; ?>
          </div>
        </div>

        <div class="span-2 form-actions">
          <button type="submit" class="btn primary">
            <?= $edit ? 'Update Product SKU' : 'Save &amp; Register Product SKU' ?>
          </button>
          <?php if ($edit): ?>
            <a class="btn light" href="index.php?page=items">Cancel</a>
          <?php endif; ?>
        </div>
      </form>
    </div>

    <!-- Products List Table -->
    <div class="panel">
      <div class="panel-head">
        <div>
          <h3>Registered Products Master List</h3>
          <p><?= count($itemList) ?> product item(s) &bull; <?= htmlspecialchars(strip_tags($activeScopeText)) ?></p>
        </div>
      </div>

      <form class="searchbar filter-bar" method="get">
        <input type="hidden" name="page" value="items">
        <div class="search-input-wrap">
          <input name="q" value="<?= h($q) ?>" placeholder="Search by SKU, Brand, Size, Pattern, or Notes...">
        </div>
        <?php if (count($allBranchesForBeg) > 1): ?>
        <select name="item_branch" onchange="this.form.submit()" style="font-weight: 600;">
          <option value="">🏢 All Scoped Branches</option>
          <?php foreach ($allBranchesForBeg as $bfOpt): ?>
            <option value="<?= (int)$bfOpt['id'] ?>" <?= ($effectiveBranchId === (int)$bfOpt['id']) ? 'selected' : '' ?>>
              <?= h($bfOpt['company_name'] . ' — ' . $bfOpt['name']) ?>
            </option>
          <?php endforeach; ?>
        </select>
        <?php endif; ?>
        <select name="category" onchange="this.form.submit()">
          <option value="">All Product Categories</option>
          <option value="tires" <?= $filterCategory === 'tires' ? 'selected' : '' ?>>🛞 Commercial &amp; Passenger Tires</option>
          <option value="batteries" <?= $filterCategory === 'batteries' ? 'selected' : '' ?>>🔋 Automotive &amp; Commercial Batteries</option>
          <option value="rims" <?= $filterCategory === 'rims' ? 'selected' : '' ?>>⚙️ Wheels, Rims &amp; Lock Rings</option>
          <option value="tubes" <?= $filterCategory === 'tubes' ? 'selected' : '' ?>>⭕ Inner Tubes &amp; Ibaba Tubes</option>
          <option value="flaps" <?= $filterCategory === 'flaps' ? 'selected' : '' ?>>🛡️ Tire Flaps</option>
          <option value="recap" <?= $filterCategory === 'recap' ? 'selected' : '' ?>>♻️ Recap &amp; Parecap Tires</option>
          <option value="mc_tires" <?= $filterCategory === 'mc_tires' ? 'selected' : '' ?>>🏍️ Motorcycle Tires</option>
          <option value="accessories" <?= $filterCategory === 'accessories' ? 'selected' : '' ?>>🔧 Valves, Weights &amp; Consumables</option>
          <option value="general" <?= $filterCategory === 'general' ? 'selected' : '' ?>>📦 General Supplies &amp; Spare Parts</option>
        </select>
        <select name="brand" onchange="this.form.submit()">
          <option value="">All Brands</option>
          <?php foreach ($brandsList as $b): ?>
            <option value="<?= h($b) ?>" <?= ($filterBrand === $b) ? 'selected' : '' ?>><?= h($b) ?></option>
          <?php endforeach; ?>
        </select>
        <select name="tire_size" onchange="this.form.submit()">
          <option value="">All Sizes / Specifications</option>
          <?php foreach ($sizesList as $sz): ?>
            <option value="<?= h($sz) ?>" <?= ($filterSize === $sz) ? 'selected' : '' ?>><?= h($sz) ?></option>
          <?php endforeach; ?>
        </select>
        <div class="filter-btn-group">
          <button type="submit" class="btn light">Search</button>
          <?php if ($q !== '' || $filterItemBranch > 0 || $filterCategory !== '' || $filterBrand !== '' || $filterSize !== ''): ?>
            <a href="index.php?page=items" class="btn light">Clear</a>
          <?php endif; ?>
        </div>
      </form>

      <?php
        $itemsTotalCount = count($itemList);
        $itemsPerPage    = 50;
        $itemsTotalPages = max(1, (int)ceil($itemsTotalCount / $itemsPerPage));
        $itemsCurPage    = min($itemsTotalPages, max(1, (int)($_GET['p'] ?? 1)));
        $itemsOffset     = ($itemsCurPage - 1) * $itemsPerPage;
        $pagedItemList   = array_slice($itemList, $itemsOffset, $itemsPerPage);
        $itemsBaseParams = array_filter([
            'page'        => 'items',
            'q'           => $q,
            'item_branch' => $filterItemBranch > 0 ? $filterItemBranch : '',
            'category'    => $filterCategory,
            'brand'       => $filterBrand,
            'tire_size'   => $filterSize,
        ], fn($v) => $v !== '' && $v !== null);
      ?>
      <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:8px;font-size:12px;color:#475569;">
        <span>
          <?php if ($itemsTotalCount > 0): ?>
            Showing <b><?= number_format($itemsOffset + 1) ?>–<?= number_format(min($itemsOffset + $itemsPerPage, $itemsTotalCount)) ?></b> of <b><?= number_format($itemsTotalCount) ?></b> product SKUs
          <?php else: ?>
            Showing <b>0</b> product SKUs
          <?php endif; ?>
        </span>
        <?php if ($itemsTotalPages > 1): ?>
          <div style="display:flex;align-items:center;gap:6px;">
            <?php if ($itemsCurPage > 1): ?>
              <a class="btn light" style="padding:4px 10px;font-size:12px;" href="index.php?<?= h(http_build_query(array_merge($itemsBaseParams, ['p' => $itemsCurPage - 1]))) ?>">&larr; Prev</a>
            <?php endif; ?>
            <span style="font-weight:700;color:#0F172A;">Page <?= $itemsCurPage ?> of <?= $itemsTotalPages ?></span>
            <?php if ($itemsCurPage < $itemsTotalPages): ?>
              <a class="btn light" style="padding:4px 10px;font-size:12px;" href="index.php?<?= h(http_build_query(array_merge($itemsBaseParams, ['p' => $itemsCurPage + 1]))) ?>">Next &rarr;</a>
            <?php endif; ?>
          </div>
        <?php endif; ?>
      </div>

      <div class="table-wrap">
        <table>
          <thead>
            <tr>
              <th>SKU / Brand</th>
              <th>Category &amp; Size</th>
              <th>Model / Specification</th>
              <th>Beginning</th>
              <th>Stock on Hand</th>
              <th>Status</th>
              <th>Actions</th>
            </tr>
          </thead>
          <tbody>
            <?php if (!$pagedItemList): ?>
              <tr>
                <td colspan="7" class="empty">No product SKUs found matching your search.</td>
              </tr>
            <?php endif; ?>
            <?php foreach ($pagedItemList as $it): 
              $rowCat = $detectCategory($it);
              $pill = $categoryPills[$rowCat] ?? $categoryPills['tires'];
            ?>
              <tr>
                <td>
                  <b><?= h($it['brand']) ?></b>
                  <small class="subline"><code><?= h($it['sku']) ?></code></small>
                </td>
                <td>
                  <div style="display: flex; flex-direction: column; gap: 3px; align-items: flex-start;">
                    <span style="display: inline-flex; align-items: center; gap: 4px; font-size: 11px; font-weight: 700; padding: 2px 7px; border-radius: 12px; background: <?= $pill['bg'] ?>; color: <?= $pill['color'] ?>; border: 1px solid <?= $pill['border'] ?>;">
                      <span><?= $pill['emoji'] ?></span>
                      <span><?= $pill['label'] ?></span>
                    </span>
                    <span style="font-size: 13.5px; font-weight: 700; color: #0B132B;"><?= h($it['tire_size']) ?></span>
                  </div>
                </td>
                <td>
                  <div><?= h($it['model_pattern']) ?></div>
                  <?php if (!empty($it['description'])): ?>
                    <small style="color: #64748B; font-size: 11px; display: block; max-width: 260px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis;"><?= h($it['description']) ?></small>
                  <?php endif; ?>
                </td>
                <td style="color: #64748B;"><?= (int)$it['total_beg_stock'] ?> <?= h($it['unit']) ?></td>
                <td>
                  <b style="font-size: 14px;"><?= (int)$it['total_stock'] ?></b> <?= h($it['unit']) ?>
                </td>
                <td>
                  <?php if ((int)$it['total_stock'] == 0): ?>
                    <span class="pill pill-red">Out of stock</span>
                  <?php elseif ((int)$it['total_stock'] <= (int)$it['reorder_level']): ?>
                    <span class="pill pill-amber">Low stock</span>
                  <?php else: ?>
                    <span class="pill pill-green">In stock</span>
                  <?php endif; ?>
                </td>
                <td>
                  <div class="actions">
                    <a href="index.php?page=items&edit=<?= $it['id'] ?>">Edit</a>
                    <?php if ($isAdmin): ?>
                      <form method="post" onsubmit="return confirm('Are you sure you want to delete this product record?');">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="delete_item">
                        <input type="hidden" name="id" value="<?= $it['id'] ?>">
                        <input type="hidden" name="return_q" value="<?= h($q) ?>">
                        <button type="submit" class="link-danger">Delete</button>
                      </form>
                    <?php endif; ?>
                  </div>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>

  <script>
  function handleCategoryChange(cat) {
    var lblBrand = document.getElementById('lbl_brand');
    var lblSize = document.getElementById('lbl_size');
    var lblModel = document.getElementById('lbl_model');
    var inpSize = document.getElementById('prod_size');
    var inpModel = document.getElementById('prod_model');
    var inpBrand = document.getElementById('prod_brand');
    var hintBrand = document.getElementById('hint_brand');

    if (!lblBrand || !lblSize || !lblModel) return;

    if (cat === 'batteries') {
      lblBrand.innerHTML = 'Battery Brand / Manufacturer *';
      lblSize.innerHTML = 'Battery Size / Group Size *';
      lblModel.innerHTML = 'Model / Amperage / Chemistry *';
      inpSize.placeholder = 'e.g. 1SN, 2SM, 3SM, 4SM, 6SM, N150, N200';
      inpModel.placeholder = 'e.g. Maintenance Free 12V 70Ah, Low Maintenance';
      hintBrand.innerHTML = 'Common: Amaron, GS Yuasa, Incoe, Motolite, Panasonic, Rocket';
    } else if (cat === 'rims') {
      lblBrand.innerHTML = 'Rim / Wheel Brand *';
      lblSize.innerHTML = 'Rim Dimension / Size *';
      lblModel.innerHTML = 'Specification / Holes / PCD *';
      inpSize.placeholder = 'e.g. 8.25x22.5, 7.50x20, 6.00x16, 15x6.5J';
      inpModel.placeholder = 'e.g. 10 Holes ISO 335, 8 Holes, 6 Holes Demountable, Lock Ring';
      hintBrand.innerHTML = 'Common: Steel Wheels, Accuride, Maxion, Local Demountable';
    } else if (cat === 'tubes') {
      lblBrand.innerHTML = 'Tube Brand / Line *';
      lblSize.innerHTML = 'Tube Size / Fitment *';
      lblModel.innerHTML = 'Valve Type / Specification *';
      inpSize.placeholder = 'e.g. 11.00R20, 10.00R20, 7.50R16, 2.50-17, Ibaba';
      inpModel.placeholder = 'e.g. TR78A Long Valve, TR179A, TR13 Short, Heavy Duty Butyl';
      hintBrand.innerHTML = 'Common: Dong Ah, Nexen, Goodway, Heungah, Sun Maru';
    } else if (cat === 'flaps') {
      lblBrand.innerHTML = 'Flap Brand *';
      lblSize.innerHTML = 'Flap Size / Wheel Match *';
      lblModel.innerHTML = 'Specification / Type *';
      inpSize.placeholder = 'e.g. 20 inch, 22.5 inch, 16 inch';
      inpModel.placeholder = 'e.g. Commercial Truck Flap, Heavy Duty Rubber';
      hintBrand.innerHTML = 'Common: Dong Ah, Goodway, Standard Flap';
    } else if (cat === 'accessories') {
      lblBrand.innerHTML = 'Manufacturer / Brand *';
      lblSize.innerHTML = 'Item Size / Code *';
      lblModel.innerHTML = 'Specification / Type *';
      inpSize.placeholder = 'e.g. TR413, TR414, 5g/10g/15g, 55mm';
      inpModel.placeholder = 'e.g. Tubeless Rubber Snap-in Valve, Clip-on Balance Weights, Radial Patch';
      hintBrand.innerHTML = 'Common: Tech, Maruni, Wonder, Rema Tip Top';
    } else if (cat === 'mc_tires') {
      lblBrand.innerHTML = 'Tire Brand *';
      lblSize.innerHTML = 'Motorcycle Tire Size *';
      lblModel.innerHTML = 'Pattern / Ply *';
      inpSize.placeholder = 'e.g. 70/90-17, 80/90-17, 110/70-13';
      inpModel.placeholder = 'e.g. Tubeless, Street Tread, Dual Sport';
      hintBrand.innerHTML = 'Common: Maxxis, IRC, Quick, Michelin, Swallow';
    } else if (cat === 'recap') {
      lblBrand.innerHTML = 'Casing Brand / Capper *';
      lblSize.innerHTML = 'Recap Size *';
      lblModel.innerHTML = 'Tread Pattern / Cap Type *';
      inpSize.placeholder = 'e.g. 11R22.5, 295/80R22.5, 10.00R20';
      inpModel.placeholder = 'e.g. Cold Cure Highway Rib, Parecap Drive Lug';
      hintBrand.innerHTML = 'Common: Bandag, Vacu-Lug, KM Parecap';
    } else if (cat === 'general') {
      lblBrand.innerHTML = 'Brand / Supplier *';
      lblSize.innerHTML = 'Part / Dimension / Size *';
      lblModel.innerHTML = 'Model / Part Number / Spec *';
      inpSize.placeholder = 'e.g. Standard, 500ml, Universal';
      inpModel.placeholder = 'e.g. OEM #, Part Specification, Grade';
      hintBrand.innerHTML = 'General fleet & automotive supplies';
    } else {
      // Default: tires
      lblBrand.innerHTML = 'Tire Brand / Manufacturer *';
      lblSize.innerHTML = 'Tire Size / Dimension *';
      lblModel.innerHTML = 'Model / Pattern / Ply *';
      inpSize.placeholder = 'e.g. 11R22.5, 195/65R15, 7.50R16, 295/80R22.5';
      inpModel.placeholder = 'e.g. MIX 16PR, EP150, All-Terrain, Highway Rib';
      hintBrand.innerHTML = 'Common: Bridgestone, MRF, Michelin, Sailun, Westlake, Giti, Dunlop';
    }
  }

  function autoFillFromExisting(val) {
    if (!val) return;
    var datalist = document.getElementById('existing_products_datalist');
    if (!datalist) return;
    var options = datalist.querySelectorAll('option');
    for (var i = 0; i < options.length; i++) {
      if (options[i].value === val) {
        var cat = options[i].getAttribute('data-cat');
        var brand = options[i].getAttribute('data-brand');
        var size = options[i].getAttribute('data-size');
        var model = options[i].getAttribute('data-model');
        var unit = options[i].getAttribute('data-unit') || 'pcs';
        var reorder = options[i].getAttribute('data-reorder') || '5';

        if (cat) {
          var catSelect = document.getElementById('prod_category');
          if (catSelect) {
            catSelect.value = cat;
            handleCategoryChange(cat);
          }
        }
        if (brand) document.getElementById('prod_brand').value = brand;
        if (size) document.getElementById('prod_size').value = size;
        if (model) document.getElementById('prod_model').value = model;
        if (unit) {
          var uSel = document.getElementById('prod_unit');
          if (uSel) uSel.value = unit;
        }
        var rInp = document.querySelector('input[name="reorder_level"]');
        if (rInp) rInp.value = reorder;

        // Auto-generate SKU if adding new item
        var idInp = document.querySelector('input[name="id"]');
        if (!idInp || !idInp.value) {
          generateSKU();
        }
        break;
      }
    }
  }

  function generateSKU() {
    var cat = (document.getElementById('prod_category').value || 'tires');
    var brand = (document.getElementById('prod_brand').value || '').trim().replace(/[^a-zA-Z0-9]/g, '').toUpperCase();
    var size = (document.getElementById('prod_size').value || '').trim().replace(/[^a-zA-Z0-9]/g, '').toUpperCase();
    var modelRaw = (document.getElementById('prod_model').value || '').trim().split(' ')[0];
    var model = modelRaw.replace(/[^a-zA-Z0-9]/g, '').toUpperCase();

    var prefix = 'SKU';
    if (cat === 'batteries') prefix = 'SKU-BAT';
    else if (cat === 'rims') prefix = 'SKU-RIM';
    else if (cat === 'tubes') prefix = 'SKU-TUBE';
    else if (cat === 'flaps') prefix = 'SKU-FLAP';
    else if (cat === 'accessories') prefix = 'SKU-ACC';
    else if (cat === 'mc_tires') prefix = 'SKU-MC';
    else if (cat === 'recap') prefix = 'SKU-RCP';
    else if (cat === 'general') prefix = 'SKU-GEN';

    var parts = [prefix];
    if (size) parts.push(size);
    if (brand) parts.push(brand.substring(0, 8));
    if (model) parts.push(model.substring(0, 10));

    if (parts.length === 1) {
      alert('Please enter Size, Brand, or Model first to auto-generate a descriptive SKU.');
      return;
    }

    // Append 5-character uppercase hex suffix matching existing catalog SKUs (e.g. -50FAA)
    var suffix = '';
    try {
      var rnd = new Uint8Array(3);
      crypto.getRandomValues(rnd);
      suffix = Array.from(rnd, function(b) { return b.toString(16).padStart(2, '0'); }).join('').toUpperCase().substring(0, 5);
    } catch (e) {
      suffix = Math.floor(0x10000 + Math.random() * 0xEFFFF).toString(16).toUpperCase().substring(0, 5);
    }
    parts.push(suffix);

    var generated = parts.join('-');
    document.getElementById('prod_sku').value = generated;
  }

  // Initialize form labels on page load
  document.addEventListener('DOMContentLoaded', function() {
    var sel = document.getElementById('prod_category');
    if (sel) handleCategoryChange(sel.value);
  });
  </script>

<?php elseif ($page === 'tire_catalog'):
    require_once __DIR__ . '/includes/tire_catalog_page.php';
?>

<?php elseif ($page === 'movements'):
    // Fetch available branches for Admin or Company-Wide Staff dropdown
    if ($isAdmin) {
        $branchList = $pdo->query('SELECT b.id, b.name, b.company_id, c.name AS company_name FROM branches b JOIN companies c ON c.id = b.company_id ORDER BY c.name, b.name')->fetchAll();
    } elseif (!empty($u['branch_id'])) {
        $stBL = $pdo->prepare('SELECT b.id, b.name, b.company_id, c.name AS company_name FROM branches b JOIN companies c ON c.id = b.company_id WHERE b.id = ?');
        $stBL->execute([(int)$u['branch_id']]);
        $branchList = $stBL->fetchAll();
    } else {
        $stBL = $pdo->prepare('SELECT b.id, b.name, b.company_id, c.name AS company_name FROM branches b JOIN companies c ON c.id = b.company_id WHERE b.company_id = ? ORDER BY b.name');
        $stBL->execute([(int)($u['company_id'] ?? 0)]);
        $branchList = $stBL->fetchAll();
    }

    // Active branch selection (respects branch filter or company filter)
    $targetBranch = $branchFilter;
    if (!$targetBranch && $companyFilter) {
        foreach ($branchList as $blItem) {
            if ((int)$blItem['company_id'] === (int)$companyFilter) {
                $targetBranch = (int)$blItem['id'];
                break;
            }
        }
    }
    if (!$targetBranch && !empty($branchList)) {
        $targetBranch = (int)$branchList[0]['id'];
    }

    // Fetch items registered for the selected branch with current stock for dropdown
    $stmtItems = $pdo->prepare('
        SELECT i.id, i.sku, i.brand, i.tire_size, i.model_pattern, i.unit,
               bi.quantity AS branch_stock
        FROM items i
        JOIN branch_inventory bi ON bi.item_id = i.id AND bi.branch_id = ?
        ORDER BY i.brand, i.tire_size, i.sku
    ');
    $stmtItems->execute([(int)$targetBranch]);
    $availableItems = $stmtItems->fetchAll();

    // Filters for Movement History with Dropdowns (Latest Dates Default)
    $mSearch = trim($_GET['q'] ?? '');
    $mTypeFilter = trim($_GET['movement_type'] ?? '');
    $mDatePeriod = trim($_GET['date_period'] ?? 'latest');
    $mBrandFilter = trim($_GET['brand'] ?? '');
    $mBranchFilter = (int)($_GET['m_branch_id'] ?? 0);
    $mFromDate = trim($_GET['from_date'] ?? '');
    $mToDate = trim($_GET['to_date'] ?? '');

    // Movement History List
    $sqlM = "
        SELECT m.*, 
               b.name AS branch_name, c.name AS company_name,
               i.sku, i.brand, i.tire_size, i.model_pattern,
               u.name AS user_name
        FROM movements m
        JOIN branches b ON b.id = m.branch_id
        JOIN companies c ON c.id = b.company_id
        JOIN items i ON i.id = m.item_id
        LEFT JOIN users u ON u.id = m.created_by
        WHERE 1=1
    ";
    $mParams = [];
    if ($branchFilter) {
        $sqlM .= " AND m.branch_id = ?";
        $mParams[] = $branchFilter;
    } elseif ($companyFilter) {
        $sqlM .= " AND b.company_id = ?";
        $mParams[] = $companyFilter;
    }
    if ($mBranchFilter > 0) {
        $sqlM .= " AND m.branch_id = ?";
        $mParams[] = $mBranchFilter;
    }
    if ($mSearch !== '') {
        $sqlM .= " AND (m.reference_no LIKE ? OR m.po_number LIKE ? OR m.party_name LIKE ? OR i.sku LIKE ? OR i.brand LIKE ? OR i.tire_size LIKE ?)";
        $mParams[] = "%$mSearch%";
        $mParams[] = "%$mSearch%";
        $mParams[] = "%$mSearch%";
        $mParams[] = "%$mSearch%";
        $mParams[] = "%$mSearch%";
        $mParams[] = "%$mSearch%";
    }
    if ($mTypeFilter !== '') {
        $sqlM .= " AND m.movement_type = ?";
        $mParams[] = $mTypeFilter;
    }
    if ($mBrandFilter !== '') {
        $sqlM .= " AND i.brand = ?";
        $mParams[] = $mBrandFilter;
    }

    if ($mDatePeriod === 'today') {
        $sqlM .= " AND DATE(m.transaction_date) = CURDATE()";
    } elseif ($mDatePeriod === 'yesterday') {
        $sqlM .= " AND DATE(m.transaction_date) = CURDATE() - INTERVAL 1 DAY";
    } elseif ($mDatePeriod === 'last_7') {
        $sqlM .= " AND m.transaction_date >= CURDATE() - INTERVAL 7 DAY";
    } elseif ($mDatePeriod === 'last_30') {
        $sqlM .= " AND m.transaction_date >= CURDATE() - INTERVAL 30 DAY";
    } elseif ($mDatePeriod === 'this_month') {
        $sqlM .= " AND YEAR(m.transaction_date) = YEAR(CURDATE()) AND MONTH(m.transaction_date) = MONTH(CURDATE())";
    } elseif ($mDatePeriod === 'last_month') {
        $sqlM .= " AND m.transaction_date >= DATE_SUB(DATE_SUB(CURDATE(), INTERVAL DAY(CURDATE())-1 DAY), INTERVAL 1 MONTH) AND m.transaction_date < DATE_SUB(CURDATE(), INTERVAL DAY(CURDATE())-1 DAY)";
    } elseif ($mDatePeriod === 'custom') {
        if ($mFromDate !== '') {
            $sqlM .= " AND DATE(m.transaction_date) >= ?";
            $mParams[] = $mFromDate;
        }
        if ($mToDate !== '') {
            $sqlM .= " AND DATE(m.transaction_date) <= ?";
            $mParams[] = $mToDate;
        }
    }

    $mOrder = ($mDatePeriod === 'oldest') ? "ASC" : "DESC";
    $sqlM .= " ORDER BY m.transaction_date {$mOrder}, m.id {$mOrder} LIMIT 100";
    $stmtM = $pdo->prepare($sqlM);
    $stmtM->execute($mParams);
    $history = $stmtM->fetchAll();

    $mBrandsList = $pdo->query('SELECT DISTINCT brand FROM items ORDER BY brand')->fetchAll(PDO::FETCH_COLUMN);
?>
  <div class="two-col">
    <!-- Movement Form -->
    <div class="panel">
      <div class="panel-head">
        <div>
          <h3>Record Stock Movement</h3>
          <p>Purchases/deliveries add to branch quantity; Sales deduct from branch quantity.</p>
        </div>
      </div>

      <form method="post" class="form-grid" id="movementForm" enctype="multipart/form-data">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="stock_movement">
        <input type="hidden" name="compressed_attachment_data" id="compressedAttachmentData" value="">

        <?php if ($isAdmin): ?>
          <label class="span-2">
            Target Branch Store *
            <select name="branch_id" required onchange="window.location.href='index.php?page=movements&switch_filter=1&filter_branch='+this.value">
              <?php foreach ($branchList as $bl): ?>
                <option value="<?= $bl['id'] ?>" <?= ($targetBranch == $bl['id']) ? 'selected' : '' ?>>
                  <?= h($bl['company_name']) ?> &mdash; <?= h($bl['name']) ?>
                </option>
              <?php endforeach; ?>
            </select>
          </label>
        <?php elseif (empty($u['branch_id'])): ?>
          <label class="span-2">
            Target <?= h($u['company_name'] ?? 'Company') ?> Branch *
            <select name="branch_id" required onchange="window.location.href='index.php?page=movements&switch_staff_branch=1&staff_branch_id='+this.value">
              <?php foreach ($branchList as $bl): ?>
                <option value="<?= $bl['id'] ?>" <?= ($targetBranch == $bl['id']) ? 'selected' : '' ?>>
                  <?= h($bl['company_name']) ?> &mdash; <?= h($bl['name']) ?>
                </option>
              <?php endforeach; ?>
            </select>
          </label>
        <?php else: ?>
          <input type="hidden" name="branch_id" value="<?= (int)$u['branch_id'] ?>">
        <?php endif; ?>

        <label>
          Movement Type *
          <select name="movement_type" required id="movTypeSelect">
            <?php if (user_can('stock_in')): ?>
              <option value="IN">Stock IN (Delivery / Purchase)</option>
            <?php endif; ?>
            <?php if (user_can('stock_out')): ?>
              <option value="OUT">Stock OUT (Customer Sale)</option>
            <?php endif; ?>
          </select>
        </label>

        <label>
          Invoice / DR / Reference No *
          <input name="reference_no" required placeholder="e.g. DR-88902 / SI-44120">
        </label>

        <label class="span-2">
          Purchase Order Number
          <input name="po_number" placeholder="e.g. PO-2026-00145 (Optional)">
        </label>

        <!-- Multi-item container -->
        <div class="span-2" style="background: #F8FAFC; border: 1px solid #E2E8F0; border-radius: 10px; padding: 12px;">
          <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 8px;">
            <b style="font-size: 13px; color: #0B132B;">Tire Item(s) &amp; Quantities *</b>
            <button type="button" class="btn light" style="padding: 4px 10px; font-size: 11.5px;" onclick="addMovementRow()">+ Add Another Tire Item</button>
          </div>
          <div id="movementItemsContainer" style="display: flex; flex-direction: column; gap: 10px;">
            <div class="movement-item-row" style="display: grid; grid-template-columns: 1fr 110px auto; gap: 8px; align-items: start;">
              <div>
                <input list="movement_items_datalist" 
                       class="item-search-input" 
                       placeholder="🔍 Search SKU, Brand, or Size (e.g. MRF 11R22.5)..." 
                       oninput="handleSkuSearchInput(this)" 
                       onchange="handleSkuSearchInput(this)" 
                       autocomplete="off" 
                       required 
                       style="background: #FFFFFF; font-size: 13px; font-weight: 500; width: 100%; box-sizing: border-box;">
                <input type="hidden" name="item_ids[]" class="item-id-hidden">
                <div class="row-stock-badge-container" style="display: flex; align-items: center; gap: 6px; margin-top: 4px;">
                  <span class="row-stock-badge pill pill-green" style="display: none; font-size: 11px;"></span>
                </div>
              </div>
              <div>
                <input type="number" min="1" name="quantities[]" required placeholder="Qty (pcs)" style="width: 100%;">
              </div>
              <button type="button" class="btn light remove-row-btn" style="padding: 8px 10px; color: #EF4444; display: none;" onclick="this.closest('.movement-item-row').remove()" title="Remove item">&times;</button>
            </div>
          </div>
          <datalist id="movement_items_datalist">
            <?php foreach ($availableItems as $ai): 
              $mLabel = $ai['brand'] . ' ' . $ai['tire_size'] . (!empty($ai['model_pattern']) ? ' (' . $ai['model_pattern'] . ')' : '') . ' — ' . $ai['sku'] . ' [Stock: ' . (int)$ai['branch_stock'] . ' pcs]';
            ?>
              <option value="<?= h($mLabel) ?>" 
                      data-id="<?= (int)$ai['id'] ?>" 
                      data-sku="<?= h($ai['sku']) ?>"
                      data-brand="<?= h($ai['brand']) ?>"
                      data-size="<?= h($ai['tire_size']) ?>"
                      data-stock="<?= (int)$ai['branch_stock'] ?>">
                <?= h($ai['sku']) ?> (Stock: <?= (int)$ai['branch_stock'] ?>)
              </option>
            <?php endforeach; ?>
          </datalist>
          <small style="color: #64748B; font-size: 11px; display: block; margin-top: 6px;">Negative inventory is strictly prevented on Stock OUT.</small>
        </div>

        <label>
          Party Name / Vehicle Details
          <input name="party_name" placeholder="Supplier (for In) or Customer/Plate No (for Out)">
        </label>

        <label>
          <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 4px;">
            <span>Transaction Date &amp; Time *</span>
            <button type="button" onclick="setMovementDateNow()" style="background: none; border: none; color: #0284C7; font-size: 11.5px; font-weight: 700; cursor: pointer; text-decoration: underline; padding: 0;">⏱️ Set to Current Time</button>
          </div>
          <input type="datetime-local" name="transaction_date" id="movementTransactionDate" required value="<?= date('Y-m-d\TH:i') ?>" style="width: 100%;">
          <small style="color: #64748B; font-size: 11px; margin-top: 3px; display: block;">Defaults to current date &amp; time. You can change this anytime.</small>
        </label>

        <label class="span-2">
          Remarks / Notes
          <input name="remarks" placeholder="e.g. Set of 4 for Innova / Restock delivery">
        </label>

        <!-- Mobile Camera & Image Attachment (Auto-Compressed to ~80-120KB) -->
        <div class="span-2" style="background: #F8FAFC; border: 1.5px dashed #CBD5E1; border-radius: 12px; padding: 12px 14px;">
          <div style="display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 8px; margin-bottom: 8px;">
            <div>
              <b style="font-size: 12.5px; color: #0B132B; display: block;">📷 Receipt / Invoice / PO Photo Attachment (Optional)</b>
              <small style="font-size: 11px; color: #64748B;">Auto-compresses camera photos (~80–120 KB) for fast mobile upload &amp; minimal storage.</small>
            </div>
          </div>

          <!-- Hidden File Inputs: 1 for Direct Mobile Rear Camera, 1 for Gallery/File Picker -->
          <input type="file" id="cameraCaptureInput" accept="image/*" capture="environment" style="display: none;" onchange="handleMovementPhotoSelect(this)">
          <input type="file" id="galleryUploadInput" name="attachment_file" accept="image/*" style="display: none;" onchange="handleMovementPhotoSelect(this)">

          <style>
            .mobile-tablet-only-camera-btn {
              display: none !important;
            }
            @media (max-width: 1024px), (hover: none) and (pointer: coarse) {
              .mobile-tablet-only-camera-btn {
                display: inline-flex !important;
              }
            }
            body.is-kmc-apk .mobile-tablet-only-camera-btn {
              display: inline-flex !important;
            }
          </style>

          <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(145px, 1fr)); gap: 8px;">
            <button type="button" class="mobile-tablet-only-camera-btn" onclick="triggerStockCameraCapture()" style="align-items: center; justify-content: center; gap: 7px; padding: 10px 12px; border-radius: 9px; border: 1.5px solid #0B132B; background: #0B132B; color: #FFFFFF; font-size: 12.5px; font-weight: 700; cursor: pointer; transition: all 0.15s ease;">
              <svg style="width: 16px; height: 16px; fill: #C5A059; flex-shrink: 0;" viewBox="0 0 24 24"><path d="M12 15.2a3.2 3.2 0 1 0 0-6.4 3.2 3.2 0 0 0 0 6.4z"/><path d="M9 2L7.17 4H4c-1.1 0-2 .9-2 2v12c0 1.1.9 2 2 2h16c1.1 0 2-.9 2-2V6c0-1.1-.9-2-2-2h-3.17L15 2H9zm3 15c-2.76 0-5-2.24-5-5s2.24-5 5-5 5 2.24 5 5-2.24 5-5 5z"/></svg>
              <span>Take Photo (Camera)</span>
            </button>
            <button type="button" onclick="document.getElementById('galleryUploadInput').click()" style="display: inline-flex; align-items: center; justify-content: center; gap: 7px; padding: 10px 12px; border-radius: 9px; border: 1.5px solid #CBD5E1; background: #FFFFFF; color: #0B132B; font-size: 12.5px; font-weight: 700; cursor: pointer; transition: all 0.15s ease;">
              <svg style="width: 16px; height: 16px; fill: #2563EB; flex-shrink: 0;" viewBox="0 0 24 24"><path d="M21 19V5c0-1.1-.9-2-2-2H5c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h14c1.1 0 2-.9 2-2zM8.5 13.5l2.5 3.01L14.5 12l4.5 6H5l3.5-4.5z"/></svg>
              <span>Upload Gallery Image</span>
            </button>
          </div>

          <!-- Live Compressed Thumbnail Preview -->
          <div id="attachmentPreviewCard" style="display: none; margin-top: 10px; background: #FFFFFF; border: 1px solid #E2E8F0; border-radius: 10px; padding: 9px 11px; align-items: center; justify-content: space-between; gap: 10px;">
            <div style="display: flex; align-items: center; gap: 10px; min-width: 0;">
              <img id="attachmentPreviewImg" src="" alt="Preview" onclick="openReceiptPhotoModal(this.src, 'Draft Attachment Preview', '')" style="width: 52px; height: 52px; object-fit: cover; border-radius: 7px; border: 1px solid #CBD5E1; cursor: pointer; flex-shrink: 0;">
              <div style="min-width: 0;">
                <b id="attachmentPreviewName" style="font-size: 12px; color: #0B132B; display: block; white-space: nowrap; overflow: hidden; text-overflow: ellipsis;">Receipt Photo Ready</b>
                <span id="attachmentPreviewMeta" style="font-size: 11px; color: #15803D; font-weight: 700; display: inline-block; margin-top: 2px;">Compressed ✓</span>
              </div>
            </div>
            <button type="button" onclick="clearMovementPhoto()" style="background: #FEF2F2; color: #DC2626; border: 1px solid #FECACA; border-radius: 7px; padding: 5px 10px; font-size: 11.5px; font-weight: 700; cursor: pointer; flex-shrink: 0;">Remove</button>
          </div>
        </div>

        <div class="span-2 form-actions">
          <button type="submit" class="btn primary">Save Stock Transaction</button>
        </div>
      </form>
    </div>

    <!-- Movement History -->
    <div class="panel">
      <div class="panel-head">
        <div class="panel-head-title">
          <h3>Transaction History</h3>
          <p><?= count($history) ?> movement(s) shown &bull; <?= htmlspecialchars(strip_tags($activeScopeText)) ?></p>
        </div>
        <div class="panel-head-actions">
          <a href="export.php?type=movements&q=<?= urlencode($mSearch) ?>&movement_type=<?= urlencode($mTypeFilter) ?>&date_period=<?= urlencode($mDatePeriod) ?>&brand=<?= urlencode($mBrandFilter) ?>&m_branch_id=<?= (int)$mBranchFilter ?>&from_date=<?= urlencode($mFromDate) ?>&to_date=<?= urlencode($mToDate) ?>" class="btn light" style="font-size: 12px; padding: 6px 12px;">
            <svg style="width: 14px; height: 14px; fill: currentColor;" viewBox="0 0 24 24"><path d="M19 9h-4V3H9v6H5l7 7 7-7zM5 18v2h14v-2H5z"/></svg>
            <span>Export Excel (CSV)</span>
          </a>
        </div>
      </div>

      <!-- Stock Movements Dropdown Filter Bar (Latest Dates Default) -->
      <form class="searchbar filter-bar" method="get">
        <input type="hidden" name="page" value="movements">
        <div class="search-input-wrap">
          <input name="q" value="<?= h($mSearch) ?>" placeholder="Ref No, PO No, Party, or SKU...">
        </div>
        
        <!-- Date Dropdown (Default: Latest Dates) -->
        <select name="date_period" onchange="this.form.submit()" style="font-weight: 600;">
          <option value="latest" <?= $mDatePeriod === 'latest' ? 'selected' : '' ?>>📅 Latest Dates (Default)</option>
          <option value="today" <?= $mDatePeriod === 'today' ? 'selected' : '' ?>>Today</option>
          <option value="yesterday" <?= $mDatePeriod === 'yesterday' ? 'selected' : '' ?>>Yesterday</option>
          <option value="last_7" <?= $mDatePeriod === 'last_7' ? 'selected' : '' ?>>Last 7 Days</option>
          <option value="last_30" <?= $mDatePeriod === 'last_30' ? 'selected' : '' ?>>Last 30 Days</option>
          <option value="this_month" <?= $mDatePeriod === 'this_month' ? 'selected' : '' ?>>This Month</option>
          <option value="last_month" <?= $mDatePeriod === 'last_month' ? 'selected' : '' ?>>Last Month</option>
          <option value="oldest" <?= $mDatePeriod === 'oldest' ? 'selected' : '' ?>>Oldest Dates First</option>
          <option value="custom" <?= $mDatePeriod === 'custom' ? 'selected' : '' ?>>Custom Date Range...</option>
        </select>

        <!-- Movement Type Dropdown -->
        <select name="movement_type" onchange="this.form.submit()">
          <option value="">All Movement Types</option>
          <option value="IN" <?= $mTypeFilter === 'IN' ? 'selected' : '' ?>>Stock IN (Deliveries)</option>
          <option value="OUT" <?= $mTypeFilter === 'OUT' ? 'selected' : '' ?>>Stock OUT (Sales)</option>
          <option value="TRANSFER_DISPATCH" <?= $mTypeFilter === 'TRANSFER_DISPATCH' ? 'selected' : '' ?>>Transfer Out</option>
          <option value="TRANSFER_RECEIVE" <?= $mTypeFilter === 'TRANSFER_RECEIVE' ? 'selected' : '' ?>>Transfer In</option>
          <option value="ADJUSTMENT" <?= $mTypeFilter === 'ADJUSTMENT' ? 'selected' : '' ?>>Adjustments</option>
        </select>

        <!-- Brand Dropdown -->
        <select name="brand" onchange="this.form.submit()">
          <option value="">All Brands</option>
          <?php foreach ($mBrandsList as $mb): ?>
            <option value="<?= h($mb) ?>" <?= $mBrandFilter === $mb ? 'selected' : '' ?>><?= h($mb) ?></option>
          <?php endforeach; ?>
        </select>

        <?php if (!empty($branchList) && count($branchList) > 1): ?>
        <!-- Branch Dropdown -->
        <select name="m_branch_id" onchange="this.form.submit()">
          <option value="">All Branches</option>
          <?php foreach ($branchList as $bl): ?>
            <option value="<?= (int)$bl['id'] ?>" <?= $mBranchFilter === (int)$bl['id'] ? 'selected' : '' ?>><?= h(($bl['company_name'] ?? '') . ' — ' . $bl['name']) ?></option>
          <?php endforeach; ?>
        </select>
        <?php endif; ?>

        <?php if ($mDatePeriod === 'custom'): ?>
          <input type="date" name="from_date" value="<?= h($mFromDate) ?>" title="From Date">
          <input type="date" name="to_date" value="<?= h($mToDate) ?>" title="To Date">
        <?php endif; ?>

        <div class="filter-btn-group">
          <button type="submit" class="btn light">Filter</button>
          <?php if ($mSearch !== '' || $mTypeFilter !== '' || $mDatePeriod !== 'latest' || $mBrandFilter !== '' || $mBranchFilter > 0): ?>
            <a href="index.php?page=movements" class="btn light">Reset</a>
          <?php endif; ?>
        </div>
      </form>

      <div class="table-wrap">
        <table>
          <thead>
            <tr>
              <th>Date</th>
              <th>Company &amp; Branch</th>
              <th>Ref / PO No.</th>
              <th>Type</th>
              <th>Tire Item</th>
              <th>Qty</th>
              <th>Balance</th>
              <th>Party / User</th>
            </tr>
          </thead>
          <tbody>
            <?php if (!$history): ?>
              <tr>
                <td colspan="8" class="empty">No inventory movements found matching your filter.</td>
              </tr>
            <?php endif; ?>
            <?php foreach ($history as $hItem): ?>
              <tr>
                <td>
                  <?= h(date('M d, Y', strtotime($hItem['transaction_date']))) ?>
                  <small class="subline"><?= h(date('h:i A', strtotime($hItem['transaction_date']))) ?></small>
                </td>
                <td>
                  <b><?= h($hItem['company_name']) ?></b>
                  <small class="subline"><?= h($hItem['branch_name']) ?></small>
                </td>
                <td>
                  <code><?= h($hItem['reference_no'] ?: '—') ?></code>
                  <?php if (!empty($hItem['po_number'])): ?>
                    <small class="subline" style="color: #2563EB; font-weight: 600;">PO: <?= h($hItem['po_number']) ?></small>
                  <?php endif; ?>
                  <?php if (!empty($hItem['attachment_path'])): ?>
                    <div style="margin-top: 4px;">
                      <button type="button" onclick="openReceiptPhotoModal(<?= htmlspecialchars(json_encode($hItem['attachment_path']), ENT_QUOTES, 'UTF-8') ?>, <?= htmlspecialchars(json_encode(($hItem['reference_no'] ?: 'Movement') . (!empty($hItem['po_number']) ? ' • PO: ' . $hItem['po_number'] : '')), ENT_QUOTES, 'UTF-8') ?>, <?= htmlspecialchars(json_encode($hItem['company_name'] . ' — ' . $hItem['branch_name'] . ' (' . date('M d, Y h:i A', strtotime($hItem['transaction_date'])) . ')'), ENT_QUOTES, 'UTF-8') ?>)" style="display: inline-flex; align-items: center; gap: 4px; background: #EFF6FF; color: #1D4ED8; border: 1px solid #BFDBFE; border-radius: 6px; padding: 2px 7px; font-size: 11px; font-weight: 700; cursor: pointer;">
                        📷 View Photo
                      </button>
                    </div>
                  <?php endif; ?>
                </td>
                <td>
                  <?php if ($hItem['movement_type'] === 'IN'): ?>
                    <span class="pill pill-green">IN</span>
                  <?php elseif ($hItem['movement_type'] === 'OUT'): ?>
                    <span class="pill pill-blue">OUT</span>
                  <?php else: ?>
                    <span class="pill pill-amber"><?= h(str_replace('_', ' ', $hItem['movement_type'])) ?></span>
                  <?php endif; ?>
                </td>
                <td>
                  <b><?= h($hItem['brand']) ?> <?= h($hItem['tire_size']) ?></b>
                  <small class="subline"><?= h($hItem['model_pattern']) ?> &bull; <code><?= h($hItem['sku']) ?></code></small>
                </td>
                <td><b><?= h($hItem['quantity']) ?> pcs</b></td>
                <td><b><?= h($hItem['balance_after']) ?> pcs</b></td>
                <td>
                  <?= h($hItem['party_name'] ?: '—') ?>
                  <small class="subline">By: <?= h($hItem['user_name'] ?? 'System') ?></small>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>

  <!-- Receipt / Invoice Photo Lightbox Modal -->
  <div id="receiptPhotoModal" onclick="if(event.target===this)closeReceiptPhotoModal()" style="display: none; position: fixed; inset: 0; background: rgba(11, 19, 43, 0.82); z-index: 10000; align-items: center; justify-content: center; padding: 16px;">
    <div style="background: #FFFFFF; border-radius: 14px; max-width: 680px; width: 100%; max-height: 90vh; display: flex; flex-direction: column; overflow: hidden; box-shadow: 0 24px 48px rgba(0,0,0,0.35);">
      <div style="background: #0B132B; color: #FFFFFF; padding: 12px 16px; display: flex; align-items: center; justify-content: space-between; gap: 10px;">
        <div style="min-width: 0;">
          <b id="receiptModalTitle" style="font-size: 14px; display: block; color: #FFFFFF;">Receipt Attachment</b>
          <small id="receiptModalSub" style="font-size: 11.5px; color: #C5A059; display: block;"></small>
        </div>
        <div style="display: flex; align-items: center; gap: 8px;">
          <a id="receiptModalDownload" href="#" download style="background: rgba(255,255,255,0.14); color: #FFFFFF; text-decoration: none; font-size: 11.5px; font-weight: 700; padding: 6px 10px; border-radius: 7px;">⬇ Download</a>
          <button type="button" onclick="closeReceiptPhotoModal()" style="background: none; border: none; color: #FFFFFF; font-size: 22px; line-height: 1; cursor: pointer; padding: 0 4px;">&times;</button>
        </div>
      </div>
      <div style="padding: 14px; background: #F8FAFC; overflow: auto; display: flex; align-items: center; justify-content: center; flex: 1;">
        <img id="receiptModalImg" src="" alt="Attachment" style="max-width: 100%; max-height: 74vh; border-radius: 8px; object-fit: contain; box-shadow: 0 4px 14px rgba(0,0,0,0.12);">
      </div>
    </div>
  </div>

  <script>
    if (window.KMCAndroid || navigator.userAgent.indexOf('KMCInventoryApp') !== -1) {
      document.body.classList.add('is-kmc-apk');
    }

    function triggerStockCameraCapture() {
      if (window.KMCAndroid && typeof window.KMCAndroid.captureCameraPhoto === 'function') {
        window.KMCAndroid.captureCameraPhoto();
        return;
      }
      const camIn = document.getElementById('cameraCaptureInput');
      if (camIn) camIn.click();
    }

    window.onKMCCameraPhotoCaptured = function(base64DataUrl, label) {
      if (!base64DataUrl) return;
      const img = new Image();
      img.onload = function() {
        const maxDim = 1280;
        let w = img.width;
        let h = img.height;
        if (w > maxDim || h > maxDim) {
          const ratio = Math.min(maxDim / w, maxDim / h);
          w = Math.max(1, Math.round(w * ratio));
          h = Math.max(1, Math.round(h * ratio));
        }
        const canvas = document.createElement('canvas');
        canvas.width = w;
        canvas.height = h;
        const ctx = canvas.getContext('2d');
        ctx.fillStyle = '#FFFFFF';
        ctx.fillRect(0, 0, w, h);
        ctx.drawImage(img, 0, 0, w, h);
        let dataUrl = canvas.toDataURL('image/webp', 0.75);
        if (!dataUrl || dataUrl.indexOf('data:image/webp') !== 0) {
          dataUrl = canvas.toDataURL('image/jpeg', 0.75);
        }
        const compKB = Math.max(1, Math.round((dataUrl.length * 0.75) / 1024));
        const hiddenField = document.getElementById('compressedAttachmentData');
        if (hiddenField) hiddenField.value = dataUrl;

        const card = document.getElementById('attachmentPreviewCard');
        const prevImg = document.getElementById('attachmentPreviewImg');
        const prevName = document.getElementById('attachmentPreviewName');
        const prevMeta = document.getElementById('attachmentPreviewMeta');
        if (prevImg) prevImg.src = dataUrl;
        if (prevName) prevName.textContent = label || 'APK Camera Photo';
        if (prevMeta) prevMeta.textContent = 'Compressed: ~' + compKB + ' KB ✓';
        if (card) card.style.display = 'flex';
      };
      img.src = base64DataUrl;
    };

    function handleMovementPhotoSelect(input) {
      if (!input.files || !input.files[0]) return;
      const file = input.files[0];
      const origKB = Math.max(1, Math.round(file.size / 1024));

      const reader = new FileReader();
      reader.onload = function(e) {
        const img = new Image();
        img.onload = function() {
          const maxDim = 1280;
          let w = img.width;
          let h = img.height;
          if (w > maxDim || h > maxDim) {
            const ratio = Math.min(maxDim / w, maxDim / h);
            w = Math.max(1, Math.round(w * ratio));
            h = Math.max(1, Math.round(h * ratio));
          }

          const canvas = document.createElement('canvas');
          canvas.width = w;
          canvas.height = h;
          const ctx = canvas.getContext('2d');
          ctx.fillStyle = '#FFFFFF';
          ctx.fillRect(0, 0, w, h);
          ctx.drawImage(img, 0, 0, w, h);

          // Try WebP first for smallest size, fallback to JPEG at 0.75 quality
          let dataUrl = canvas.toDataURL('image/webp', 0.75);
          if (!dataUrl || dataUrl.indexOf('data:image/webp') !== 0) {
            dataUrl = canvas.toDataURL('image/jpeg', 0.75);
          }

          const compKB = Math.max(1, Math.round((dataUrl.length * 0.75) / 1024));
          const hiddenField = document.getElementById('compressedAttachmentData');
          if (hiddenField) hiddenField.value = dataUrl;

          // Clear raw file input so browser only uploads the tiny compressed dataUrl
          const camIn = document.getElementById('cameraCaptureInput');
          const galIn = document.getElementById('galleryUploadInput');
          if (camIn) camIn.value = '';
          if (galIn) galIn.value = '';

          const card = document.getElementById('attachmentPreviewCard');
          const prevImg = document.getElementById('attachmentPreviewImg');
          const prevName = document.getElementById('attachmentPreviewName');
          const prevMeta = document.getElementById('attachmentPreviewMeta');

          if (prevImg) prevImg.src = dataUrl;
          if (prevName) prevName.textContent = file.name || 'Camera Photo';
          if (prevMeta) prevMeta.textContent = 'Compressed: ~' + compKB + ' KB (from ' + origKB + ' KB) ✓';
          if (card) card.style.display = 'flex';
        };
        img.src = e.target.result;
      };
      reader.readAsDataURL(file);
    }

    function clearMovementPhoto() {
      const hiddenField = document.getElementById('compressedAttachmentData');
      const camIn = document.getElementById('cameraCaptureInput');
      const galIn = document.getElementById('galleryUploadInput');
      const card = document.getElementById('attachmentPreviewCard');
      if (hiddenField) hiddenField.value = '';
      if (camIn) camIn.value = '';
      if (galIn) galIn.value = '';
      if (card) card.style.display = 'none';
    }

    function openReceiptPhotoModal(src, title, sub) {
      const modal = document.getElementById('receiptPhotoModal');
      const img = document.getElementById('receiptModalImg');
      const tEl = document.getElementById('receiptModalTitle');
      const sEl = document.getElementById('receiptModalSub');
      const dl = document.getElementById('receiptModalDownload');
      if (!modal || !img) return;
      img.src = src;
      if (tEl) tEl.textContent = title || 'Receipt Attachment';
      if (sEl) sEl.textContent = sub || '';
      if (dl) dl.href = src;
      modal.style.display = 'flex';
    }

    function closeReceiptPhotoModal() {
      const modal = document.getElementById('receiptPhotoModal');
      if (modal) modal.style.display = 'none';
    }
  </script>

<?php elseif ($page === 'transfers'): ?>
  <?php if (!company_can('transfers')): ?>
    <div class="panel" style="max-width: 820px; margin: 30px auto; padding: 40px 30px; text-align: center; border-top: 4px solid #C5A059; background: #FFFFFF; border-radius: 14px; box-shadow: 0 4px 16px rgba(0,0,0,0.06);">
      <div style="width: 64px; height: 64px; background: #FEF3C7; border-radius: 50%; display: flex; align-items: center; justify-content: center; margin: 0 auto 16px; font-size: 28px;">
        🔒
      </div>
      <span class="eyebrow" style="color: #C5A059; font-weight: 800; letter-spacing: 1.5px; font-size: 11px;">PREMIUM FEATURE &bull; INTER-BRANCH TRANSFERS</span>
      <h2 style="font-size: 24px; font-weight: 800; color: #0B132B; margin: 8px 0 10px;">Upgrade to Premium to Unlock Stock Transfers</h2>
      <p style="color: #64748B; font-size: 13.5px; max-width: 580px; margin: 0 auto 24px; line-height: 1.6;">
        Your company is currently active on the <b>Basic Plan</b> (Single Store). Multi-branch transfer dispatch, transit status tracking, and destination receiving verification require the <b>Premium Plan</b>.
      </p>

      <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 14px; text-align: left; max-width: 620px; margin: 0 auto 28px;">
        <div style="background: #F8FAFC; border: 1px solid #E2E8F0; border-radius: 10px; padding: 16px;">
          <b style="color: #0B132B; font-size: 12.5px; display: block; margin-bottom: 6px;">Included in Premium Plan:</b>
          <ul style="font-size: 12px; color: #475569; margin: 0; padding-left: 18px; line-height: 1.7;">
            <li>Up to 5 Store Branches / Hubs</li>
            <li>In-Transit Stock Lifecycle Tracking</li>
            <li>Digital Receiving Acknowledgment</li>
          </ul>
        </div>
        <div style="background: #F8FAFC; border: 1px solid #E2E8F0; border-radius: 10px; padding: 16px;">
          <b style="color: #0B132B; font-size: 12.5px; display: block; margin-bottom: 6px;">Also Unlocks:</b>
          <ul style="font-size: 12px; color: #475569; margin: 0; padding-left: 18px; line-height: 1.7;">
            <li>AI Predictive Inventory Advisor</li>
            <li>Standalone Mobile Android App (.APK)</li>
            <li>Up to 10 Scoped Staff Accounts</li>
          </ul>
        </div>
      </div>

      <div style="display: flex; gap: 12px; justify-content: center; align-items: center; flex-wrap: wrap;">
        <a href="mailto:admin@kmcastillo.com?subject=Inquiry%3A%20Upgrade%20to%20Premium%20Plan" class="btn primary" style="background: #C5A059; color: #0B132B; font-weight: 800; padding: 10px 22px; font-size: 13px;">
          Contact KM Castillo to Upgrade
        </a>
        <a href="index.php" class="btn light" style="padding: 10px 20px; font-size: 13px;">Return to Dashboard</a>
      </div>
    </div>
  <?php else: ?>
<?php
    // Fetch all branches across all 3 companies (for Destination dropdown)
    $branchesAll = $pdo->query('SELECT b.id, b.company_id, b.name, c.name AS company_name FROM branches b JOIN companies c ON c.id = b.company_id ORDER BY c.id, b.name')->fetchAll();

    // Fetch allowed origin branches for the current user
    if ($isAdmin) {
        $allowedOriginBranches = $branchesAll;
    } elseif (!empty($u['branch_id'])) {
        $allowedOriginBranches = array_values(array_filter($branchesAll, function($b) use ($u) {
            return (int)$b['id'] === (int)$u['branch_id'];
        }));
    } else {
        $allowedOriginBranches = array_values(array_filter($branchesAll, function($b) use ($u) {
            return (int)$b['company_id'] === (int)($u['company_id'] ?? 0);
        }));
    }

    // Active origin branch selection
    $fromBranch = $branchFilter;
    if (!$fromBranch && $companyFilter) {
        foreach ($allowedOriginBranches as $ob) {
            if ((int)$ob['company_id'] === (int)$companyFilter) {
                $fromBranch = (int)$ob['id'];
                break;
            }
        }
    }
    if (!$fromBranch && !empty($allowedOriginBranches)) {
        $fromBranch = (int)$allowedOriginBranches[0]['id'];
    }
    $statusFilter = trim($_GET['status'] ?? '');

    // Fetch items with current stock for dropdown at origin branch
    $stmtItems = $pdo->prepare('
        SELECT i.id, i.sku, i.brand, i.tire_size, i.model_pattern,
               COALESCE(bi.quantity, 0) AS origin_stock
        FROM items i
        LEFT JOIN branch_inventory bi ON bi.item_id = i.id AND bi.branch_id = ?
        ORDER BY i.brand, i.tire_size
    ');
    $stmtItems->execute([(int)$fromBranch]);
    $transferableItems = $stmtItems->fetchAll();

    // Fetch In Transit and recent transfers
    $sqlTransfers = "
        SELECT t.*, 
               fb.name AS from_branch_name, fc.name AS from_company_name, fc.id AS from_company_id,
               tb.name AS to_branch_name, tc.name AS to_company_name, tc.id AS to_company_id,
               du.name AS dispatched_user,
               ru.name AS received_user,
               ti.quantity AS item_qty,
               i.sku, i.brand, i.tire_size, i.model_pattern
        FROM transfers t
        JOIN branches fb ON fb.id = t.from_branch_id
        JOIN companies fc ON fc.id = fb.company_id
        JOIN branches tb ON tb.id = t.to_branch_id
        JOIN companies tc ON tc.id = tb.company_id
        LEFT JOIN users du ON du.id = t.dispatched_by
        LEFT JOIN users ru ON ru.id = t.received_by
        LEFT JOIN transfer_items ti ON ti.transfer_id = t.id
        LEFT JOIN items i ON i.id = ti.item_id
        WHERE 1=1
    ";
    $trfParams = [];
    if (!$isAdmin && !empty($u['branch_id'])) {
        $sqlTransfers .= " AND (t.from_branch_id = ? OR t.to_branch_id = ?)";
        $trfParams[] = (int)$u['branch_id'];
        $trfParams[] = (int)$u['branch_id'];
    } elseif ($branchFilter) {
        $sqlTransfers .= " AND (t.from_branch_id = ? OR t.to_branch_id = ?)";
        $trfParams[] = $branchFilter;
        $trfParams[] = $branchFilter;
    } elseif ($companyFilter) {
        $sqlTransfers .= " AND (fb.company_id = ? OR tc.id = ?)";
        $trfParams[] = $companyFilter;
        $trfParams[] = $companyFilter;
    }
    if ($statusFilter !== '') {
        $sqlTransfers .= " AND t.status = ?";
        $trfParams[] = $statusFilter;
    }
    $sqlTransfers .= " ORDER BY FIELD(t.status, 'In Transit', 'Received', 'Cancelled'), t.dispatched_at DESC LIMIT 80";
    $stTrf = $pdo->prepare($sqlTransfers);
    $stTrf->execute($trfParams);
    $rawTransfers = $stTrf->fetchAll();

    // Group rows by transfer_id so multi-item transfers display cleanly together
    $transfersGrouped = [];
    foreach ($rawTransfers as $row) {
        $tid = (int)$row['id'];
        if (!isset($transfersGrouped[$tid])) {
            $transfersGrouped[$tid] = $row;
            $transfersGrouped[$tid]['lines'] = [];
        }
        if (!empty($row['sku'])) {
            $transfersGrouped[$tid]['lines'][] = [
                'sku' => $row['sku'],
                'brand' => $row['brand'],
                'tire_size' => $row['tire_size'],
                'model_pattern' => $row['model_pattern'],
                'qty' => (int)$row['item_qty']
            ];
        }
    }
?>
  <div class="two-col">
    <!-- Dispatch Form -->
    <div class="panel">
      <div class="panel-head">
        <div>
          <h3>Dispatch New Transfer</h3>
          <p>Branch-to-branch &amp; Intercompany transfers (Deducts from source &amp; tags as In Transit).</p>
        </div>
      </div>

      <form method="post" class="form-grid" id="transferForm">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="transfer_dispatch">

        <label>
          Origin Branch (Source) *
          <?php if ($isAdmin): ?>
            <select name="from_branch_id" required onchange="window.location.href='index.php?page=transfers&switch_filter=1&filter_branch='+this.value">
              <?php foreach ($allowedOriginBranches as $b): ?>
                <option value="<?= $b['id'] ?>" <?= ($fromBranch == $b['id']) ? 'selected' : '' ?>>
                  <?= h($b['company_name']) ?> &mdash; <?= h($b['name']) ?>
                </option>
              <?php endforeach; ?>
            </select>
          <?php elseif (empty($u['branch_id'])): ?>
            <select name="from_branch_id" required onchange="window.location.href='index.php?page=transfers&switch_staff_branch=1&staff_branch_id='+this.value">
              <?php foreach ($allowedOriginBranches as $b): ?>
                <option value="<?= $b['id'] ?>" <?= ($fromBranch == $b['id']) ? 'selected' : '' ?>>
                  <?= h($b['company_name']) ?> &mdash; <?= h($b['name']) ?>
                </option>
              <?php endforeach; ?>
            </select>
          <?php else: ?>
            <input type="hidden" name="from_branch_id" value="<?= (int)$u['branch_id'] ?>">
            <input readonly value="<?= h($u['company_name']) ?> &mdash; <?= h($u['branch_name']) ?>" style="background: #F1F5F9;">
          <?php endif; ?>
        </label>

        <label>
          Destination Branch (Same Company or Intercompany) *
          <select name="to_branch_id" required>
            <option value="">-- Choose Destination Store --</option>
            <?php 
            $originCompId = 0;
            foreach ($branchesAll as $bCheck) {
                if ((int)$bCheck['id'] === (int)$fromBranch) {
                    $originCompId = (int)$bCheck['company_id'];
                    break;
                }
            }
            foreach ($branchesAll as $b): 
              if ($b['id'] != $fromBranch):
                $transferKind = ((int)$b['company_id'] === $originCompId) ? 'Same Company' : 'Intercompany';
            ?>
                <option value="<?= $b['id'] ?>">
                  <?= h($b['company_name']) ?> &mdash; <?= h($b['name']) ?> [<?= $transferKind ?>]
                </option>
              <?php endif; ?>
            <?php endforeach; ?>
          </select>
        </label>

        <!-- Multi-item Transfer Rows -->
        <div class="span-2" style="background: #F8FAFC; border: 1px solid #E2E8F0; border-radius: 10px; padding: 12px;">
          <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 8px;">
            <b style="font-size: 13px; color: #0B132B;">Tire Item(s) to Transfer *</b>
            <button type="button" class="btn light" style="padding: 4px 10px; font-size: 11.5px;" onclick="addTransferRow()">+ Add Another Tire Item</button>
          </div>
          <div id="transferItemsContainer" style="display: flex; flex-direction: column; gap: 10px;">
            <div class="transfer-item-row" style="display: grid; grid-template-columns: 1fr 110px auto; gap: 8px; align-items: start;">
              <div>
                <input list="transfer_items_datalist" 
                       class="item-search-input" 
                       placeholder="🔍 Search SKU, Brand, or Size (e.g. MRF 11R22.5)..." 
                       oninput="handleSkuSearchInput(this)" 
                       onchange="handleSkuSearchInput(this)" 
                       autocomplete="off" 
                       required 
                       style="background: #FFFFFF; font-size: 13px; font-weight: 500; width: 100%; box-sizing: border-box;">
                <input type="hidden" name="item_ids[]" class="item-id-hidden">
                <div class="row-stock-badge-container" style="display: flex; align-items: center; gap: 6px; margin-top: 4px;">
                  <span class="row-stock-badge pill pill-green" style="display: none; font-size: 11px;"></span>
                </div>
              </div>
              <div>
                <input type="number" min="1" name="quantities[]" required placeholder="Qty (pcs)" style="width: 100%;">
              </div>
              <button type="button" class="btn light remove-row-btn" style="padding: 8px 10px; color: #EF4444; display: none;" onclick="this.closest('.transfer-item-row').remove()" title="Remove item">&times;</button>
            </div>
          </div>
          <datalist id="transfer_items_datalist">
            <?php foreach ($transferableItems as $ti): 
              $tLabel = $ti['brand'] . ' ' . $ti['tire_size'] . (!empty($ti['model_pattern']) ? ' (' . $ti['model_pattern'] . ')' : '') . ' — ' . $ti['sku'] . ' [Avail: ' . (int)$ti['origin_stock'] . ' pcs]';
            ?>
              <option value="<?= h($tLabel) ?>" 
                      data-id="<?= (int)$ti['id'] ?>" 
                      data-sku="<?= h($ti['sku']) ?>"
                      data-brand="<?= h($ti['brand']) ?>"
                      data-size="<?= h($ti['tire_size']) ?>"
                      data-stock="<?= (int)$ti['origin_stock'] ?>">
                <?= h($ti['sku']) ?> (Avail: <?= (int)$ti['origin_stock'] ?>)
              </option>
            <?php endforeach; ?>
          </datalist>
        </div>

        <label class="span-2">
          Transfer Reference No. *
          <input name="transfer_ref" required value="TRF-<?= date('Ymd') ?>-<?= strtoupper(substr(bin2hex(random_bytes(2)), 0, 4)) ?>">
        </label>

        <label class="span-2">
          Carrier / Driver / Dispatch Notes
          <textarea name="notes" rows="2" placeholder="e.g. Sent via Lalamove / Company Delivery Van plate ABC-1234"></textarea>
        </label>

        <div class="span-2 form-actions">
          <button type="submit" class="btn primary">Dispatch Transfer (Deduct from Source)</button>
        </div>
      </form>
    </div>

    <!-- Active Transfers List -->
    <div class="panel">
      <div class="panel-head">
        <div class="panel-head-title">
          <h3>Transfers Monitor</h3>
          <p>Real-time status of branch-to-branch &amp; intercompany transfers</p>
        </div>
        <div class="panel-head-actions">
          <a href="export.php?type=transfers&status=<?= urlencode($statusFilter) ?>" class="btn light" style="font-size: 12px; padding: 6px 12px;">
            <svg style="width: 14px; height: 14px; fill: currentColor;" viewBox="0 0 24 24"><path d="M19 9h-4V3H9v6H5l7 7 7-7zM5 18v2h14v-2H5z"/></svg>
            <span>Export Excel (CSV)</span>
          </a>
        </div>
      </div>

      <!-- Status Filter Bar -->
      <div class="status-filter-pills" style="display: flex; gap: 6px; flex-wrap: wrap; margin-bottom: 14px;">
        <a href="index.php?page=transfers" class="btn <?= $statusFilter === '' ? 'primary' : 'light' ?>" style="padding: 6px 12px; font-size: 12px;">All Transfers</a>
        <a href="index.php?page=transfers&status=In+Transit" class="btn <?= $statusFilter === 'In Transit' ? 'primary' : 'light' ?>" style="padding: 6px 12px; font-size: 12px;">In Transit (Pending)</a>
        <a href="index.php?page=transfers&status=Received" class="btn <?= $statusFilter === 'Received' ? 'primary' : 'light' ?>" style="padding: 6px 12px; font-size: 12px;">Received</a>
        <a href="index.php?page=transfers&status=Cancelled" class="btn <?= $statusFilter === 'Cancelled' ? 'primary' : 'light' ?>" style="padding: 6px 12px; font-size: 12px;">Cancelled</a>
      </div>

      <div class="table-wrap">
        <table>
          <thead>
            <tr>
              <th>Ref No. &amp; Status</th>
              <th>Origin &rarr; Destination</th>
              <th>Tire Item(s) &amp; Qty</th>
              <th>Dispatched</th>
              <th>Action</th>
            </tr>
          </thead>
          <tbody>
            <?php if (!$transfersGrouped): ?>
              <tr>
                <td colspan="5" class="empty">No transfer records found.</td>
              </tr>
            <?php endif; ?>
            <?php foreach ($transfersGrouped as $t): 
              $isIntercompany = ($t['from_company_id'] != $t['to_company_id']);
            ?>
              <tr>
                <td>
                  <b><?= h($t['transfer_ref']) ?></b>
                  <div style="margin-top: 3px; display: flex; gap: 4px; flex-wrap: wrap;">
                    <?php if ($t['status'] === 'In Transit'): ?>
                      <span class="pill pill-amber" style="animation: pulse 2s infinite;">In Transit</span>
                    <?php elseif ($t['status'] === 'Received'): ?>
                      <span class="pill pill-green">Received</span>
                    <?php else: ?>
                      <span class="pill pill-red">Cancelled</span>
                    <?php endif; ?>
                    <span class="pill <?= $isIntercompany ? 'pill-blue' : '' ?>" style="font-size: 10px; background: <?= $isIntercompany ? '#E0F2FE' : '#F1F5F9' ?>; color: <?= $isIntercompany ? '#0369A1' : '#475569' ?>;">
                      <?= $isIntercompany ? 'Intercompany' : 'Branch-to-Branch' ?>
                    </span>
                  </div>
                </td>
                <td>
                  <div style="font-size: 12.5px;">
                    <b>From:</b> <?= h($t['from_company_name']) ?> &bull; <?= h($t['from_branch_name']) ?>
                  </div>
                  <div style="font-size: 12.5px; color: #0284C7; font-weight: 600;">
                    <b>To:</b> <?= h($t['to_company_name']) ?> &bull; <?= h($t['to_branch_name']) ?>
                  </div>
                </td>
                <td>
                  <?php foreach ($t['lines'] as $ln): ?>
                    <div style="margin-bottom: 4px;">
                      <b><?= (int)$ln['qty'] ?> pcs</b> &bull; <?= h($ln['brand']) ?> <?= h($ln['tire_size']) ?>
                      <small class="subline"><?= h($ln['model_pattern']) ?> (<code><?= h($ln['sku']) ?></code>)</small>
                    </div>
                  <?php endforeach; ?>
                </td>
                <td>
                  <?= h(date('M d, Y', strtotime($t['dispatched_at']))) ?>
                  <small class="subline">By: <?= h($t['dispatched_user'] ?? '—') ?></small>
                </td>
                <td>
                  <?php if ($t['status'] === 'In Transit'): ?>
                    <?php if (is_branch_allowed($pdo, (int)$t['to_branch_id'])): ?>
                      <form method="post" style="display: inline-block;">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="transfer_receive">
                        <input type="hidden" name="transfer_id" value="<?= $t['id'] ?>">
                        <button type="submit" class="btn primary" style="padding: 5px 10px; font-size: 12px;">Confirm Receipt</button>
                      </form>
                    <?php endif; ?>

                    <?php if (is_branch_allowed($pdo, (int)$t['from_branch_id'])): ?>
                      <form method="post" style="display: inline-block; margin-top: 4px;" onsubmit="return confirm('Cancel this transfer and return stock to origin branch?');">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="transfer_cancel">
                        <input type="hidden" name="transfer_id" value="<?= $t['id'] ?>">
                        <button type="submit" class="btn light" style="padding: 5px 8px; font-size: 11px; color: #EF4444;">Cancel</button>
                      </form>
                    <?php endif; ?>
                  <?php else: ?>
                    <small style="color: #64748B;">
                      <?= h($t['status']) ?><br>
                      <?= h($t['received_at'] ? date('M d, Y', strtotime($t['received_at'])) : '') ?>
                      <?php if (!empty($t['received_user'])): ?>
                        <br>By: <?= h($t['received_user']) ?>
                      <?php endif; ?>
                    </small>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>
  <?php endif; ?>

<?php elseif ($page === 'adjustments'):
    if ($isAdmin) {
        $branchesAll = $pdo->query('SELECT b.id, b.company_id, b.name, c.name AS company_name FROM branches b JOIN companies c ON c.id = b.company_id ORDER BY c.id, b.name')->fetchAll();
    } elseif (!empty($u['branch_id'])) {
        $stBA = $pdo->prepare('SELECT b.id, b.company_id, b.name, c.name AS company_name FROM branches b JOIN companies c ON c.id = b.company_id WHERE b.id = ?');
        $stBA->execute([(int)$u['branch_id']]);
        $branchesAll = $stBA->fetchAll();
    } else {
        $stBA = $pdo->prepare('SELECT b.id, b.company_id, b.name, c.name AS company_name FROM branches b JOIN companies c ON c.id = b.company_id WHERE b.company_id = ? ORDER BY b.name');
        $stBA->execute([(int)($u['company_id'] ?? 0)]);
        $branchesAll = $stBA->fetchAll();
    }
    $itemsAll = $pdo->query('SELECT id, sku, brand, tire_size, model_pattern FROM items ORDER BY brand, tire_size')->fetchAll();

    // Adjustments list
    $sqlAdj = "
        SELECT sa.*, 
               b.name AS branch_name, c.name AS company_name,
               i.sku, i.brand, i.tire_size, i.model_pattern,
               ru.name AS requested_user,
               au.name AS approved_user
        FROM stock_adjustments sa
        JOIN branches b ON b.id = sa.branch_id
        JOIN companies c ON c.id = b.company_id
        JOIN items i ON i.id = sa.item_id
        LEFT JOIN users ru ON ru.id = sa.requested_by
        LEFT JOIN users au ON au.id = sa.approved_by
        WHERE 1=1
    ";
    if (!$isAdmin && !empty($u['branch_id'])) {
        $sqlAdj .= " AND sa.branch_id = ".(int)$u['branch_id'];
    } elseif ($branchFilter) {
        $sqlAdj .= " AND sa.branch_id = ".(int)$branchFilter;
    } elseif ($companyFilter) {
        $sqlAdj .= " AND b.company_id = ".(int)$companyFilter;
    }
    $sqlAdj .= " ORDER BY FIELD(sa.status, 'Pending', 'Approved', 'Rejected'), sa.requested_at DESC LIMIT 50";
    $adjList = $pdo->query($sqlAdj)->fetchAll();
?>
  <div class="two-col">
    <!-- Adjustment Request Form -->
    <div class="panel">
      <div class="panel-head">
        <div>
          <h3>Request Stock Adjustment</h3>
          <p>Strict Control: Requires mandatory reason and Administrator approval.</p>
        </div>
      </div>

      <form method="post" class="form-grid">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="request_adjustment">

        <label>
          Branch Store *
          <?php if ($isAdmin || empty($u['branch_id'])): ?>
            <select name="branch_id" required>
              <?php foreach ($branchesAll as $b): ?>
                <option value="<?= $b['id'] ?>" <?= ($branchFilter == $b['id']) ? 'selected' : '' ?>><?= h($b['company_name']) ?> &mdash; <?= h($b['name']) ?></option>
              <?php endforeach; ?>
            </select>
          <?php else: ?>
            <input type="hidden" name="branch_id" value="<?= (int)$u['branch_id'] ?>">
            <input readonly value="<?= h($u['company_name']) ?> &mdash; <?= h($u['branch_name']) ?>" style="background: #F1F5F9;">
          <?php endif; ?>
        </label>

        <label>
          <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 4px;">
            <span>Tire Item *</span>
            <small style="color: #64748B; font-size: 11px;">🔍 Search SKU, Brand, or Size</small>
          </div>
          <input list="adjustment_items_datalist" 
                 id="adj_item_search" 
                 class="item-search-input" 
                 placeholder="🔍 Search SKU, Brand, or Size (e.g. MRF 11R22.5)..." 
                 oninput="handleSkuSearchInput(this)" 
                 onchange="handleSkuSearchInput(this)" 
                 autocomplete="off" 
                 required 
                 style="background: #FFFFFF; font-size: 13px; font-weight: 500; width: 100%; box-sizing: border-box;">
          <input type="hidden" name="item_id" id="adj_item_id" class="item-id-hidden">
          <div class="row-stock-badge-container" style="display: flex; align-items: center; gap: 6px; margin-top: 4px;">
            <span class="row-stock-badge pill pill-green" style="display: none; font-size: 11px;"></span>
          </div>
          <datalist id="adjustment_items_datalist">
            <?php foreach ($itemsAll as $it): 
              $itLabel = $it['brand'] . ' ' . $it['tire_size'] . (!empty($it['model_pattern']) ? ' (' . $it['model_pattern'] . ')' : '') . ' — ' . $it['sku'];
            ?>
              <option value="<?= h($itLabel) ?>" 
                      data-id="<?= (int)$it['id'] ?>" 
                      data-sku="<?= h($it['sku']) ?>"
                      data-brand="<?= h($it['brand']) ?>"
                      data-size="<?= h($it['tire_size']) ?>">
                <?= h($it['sku']) ?>
              </option>
            <?php endforeach; ?>
          </datalist>
        </label>

        <label>
          Adjustment Action Type *
          <select name="adjustment_type" required>
            <option value="ADD">ADD Stock (Physical count surplus / Found tire)</option>
            <option value="DEDUCT">DEDUCT Stock (Damaged tire / Scrap / Count shrinkage)</option>
            <option value="SET">SET Exact Stock (Audit reset to specific count)</option>
          </select>
        </label>

        <label>
          Adjustment Quantity (pcs) *
          <input type="number" min="0" name="quantity" required placeholder="Quantity value">
        </label>

        <label class="span-2">
          Mandatory Reason / Justification *
          <textarea name="reason" rows="3" required placeholder="Explain why this adjustment is needed (e.g. Factory sidewall bubble defect returned to supplier; Month-end physical count reconciliation discrepancy)."></textarea>
          <small style="color: #64748B;">Client policy requires all stock adjustments to have a clear reason and audit trail.</small>
        </label>

        <?php if ($isAdmin): ?>
          <label class="span-2" style="display: flex; align-items: center; gap: 8px; font-weight: 600; cursor: pointer;">
            <input type="checkbox" name="auto_approve" value="1" checked style="width: auto;">
            <span>Administrator Quick Approval (Apply stock adjustment immediately)</span>
          </label>
        <?php endif; ?>

        <div class="span-2 form-actions">
          <button type="submit" class="btn primary">
            <?= $isAdmin ? 'Submit &amp; Apply Adjustment' : 'Submit for Admin Approval' ?>
          </button>
        </div>
      </form>
    </div>

    <!-- Adjustments Log Table -->
    <div class="panel">
      <div class="panel-head">
        <div>
          <h3>Adjustment Requests &amp; Approvals</h3>
          <p>Audit trail of all requested inventory corrections</p>
        </div>
      </div>

      <div class="table-wrap">
        <table>
          <thead>
            <tr>
              <th>Ref &amp; Status</th>
              <th>Company, Branch &amp; Item</th>
              <th>Type &amp; Qty</th>
              <th>Reason</th>
              <th>Action</th>
            </tr>
          </thead>
          <tbody>
            <?php if (!$adjList): ?>
              <tr>
                <td colspan="5" class="empty">No stock adjustments requested yet.</td>
              </tr>
            <?php endif; ?>
            <?php foreach ($adjList as $a): ?>
              <tr>
                <td>
                  <b><?= h($a['adjustment_no']) ?></b>
                  <div>
                    <?php if ($a['status'] === 'Pending'): ?>
                      <span class="pill pill-amber">Pending Approval</span>
                    <?php elseif ($a['status'] === 'Approved'): ?>
                      <span class="pill pill-green">Approved</span>
                    <?php else: ?>
                      <span class="pill pill-red">Rejected</span>
                    <?php endif; ?>
                  </div>
                  <small class="subline"><?= h(date('M d, Y', strtotime($a['requested_at']))) ?></small>
                </td>
                <td>
                  <b><?= h($a['company_name']) ?> &bull; <?= h($a['branch_name']) ?></b>
                  <div style="font-size: 12.5px;"><?= h($a['brand']) ?> <?= h($a['tire_size']) ?></div>
                  <small class="subline"><?= h($a['model_pattern']) ?> (<code><?= h($a['sku']) ?></code>)</small>
                </td>
                <td>
                  <b><?= h($a['adjustment_type']) ?></b>: <?= h($a['quantity']) ?> pcs
                </td>
                <td>
                  <div style="font-size: 12px; max-width: 220px;"><?= h($a['reason']) ?></div>
                  <small class="subline">Requested by: <?= h($a['requested_user'] ?? 'Staff') ?></small>
                  <?php if (!empty($a['admin_notes'])): ?>
                    <small class="subline" style="color: #0284C7;">Admin Note: <?= h($a['admin_notes']) ?></small>
                  <?php endif; ?>
                </td>
                <td>
                  <?php if ($a['status'] === 'Pending' && $isAdmin): ?>
                    <form method="post" style="display: flex; flex-direction: column; gap: 5px; min-width: 140px;">
                      <?= csrf_field() ?>
                      <input type="hidden" name="action" value="review_adjustment">
                      <input type="hidden" name="adjustment_id" value="<?= $a['id'] ?>">
                      <input type="text" name="admin_notes" placeholder="Review note (optional)" style="padding: 4px 6px; font-size: 11px;">
                      <div style="display: flex; gap: 4px;">
                        <button type="submit" name="decision" value="Approved" class="btn primary" style="padding: 4px 8px; font-size: 11px; flex: 1;">Approve</button>
                        <button type="submit" name="decision" value="Rejected" class="btn light" style="padding: 4px 8px; font-size: 11px; color: #EF4444; flex: 1;" onclick="return confirm('Reject this adjustment request?');">Reject</button>
                      </div>
                    </form>
                  <?php elseif ($a['status'] === 'Approved'): ?>
                    <small style="color: #10B981; font-weight: 600;">Approved by<br><?= h($a['approved_user'] ?? 'Admin') ?></small>
                  <?php elseif ($a['status'] === 'Rejected'): ?>
                    <small style="color: #EF4444; font-weight: 600;">Rejected by<br><?= h($a['approved_user'] ?? 'Admin') ?></small>
                  <?php else: ?>
                    <small style="color: #D97706;">Awaiting Admin</small>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>

<?php elseif ($page === 'reports'):
    $rDatePeriod = trim($_GET['date_period'] ?? 'latest');
    
    // Compute As-Of-Date from Date Period dropdown (Latest/Today is default)
    if ($rDatePeriod === 'yesterday') {
        $asOfDate = date('Y-m-d', strtotime('-1 day'));
    } elseif ($rDatePeriod === 'end_last_week') {
        $asOfDate = date('Y-m-d', strtotime('last sunday'));
    } elseif ($rDatePeriod === 'end_last_month') {
        $asOfDate = date('Y-m-d', strtotime('last day of last month'));
    } elseif ($rDatePeriod === 'custom' && !empty($_GET['as_of_date'])) {
        $asOfDate = trim($_GET['as_of_date']);
    } else {
        $rDatePeriod = 'latest';
        $asOfDate = date('Y-m-d');
    }
    $asOfDateTime = $asOfDate . ' 23:59:59';

    $rSearch = trim($_GET['q'] ?? '');
    $rCategory = trim($_GET['category'] ?? '');
    $rBrand = trim($_GET['brand'] ?? '');
    $rSize = trim($_GET['tire_size'] ?? '');
    $rStatus = trim($_GET['stock_status'] ?? '');
    $rBranch = (int)($_GET['r_branch_id'] ?? 0);

    $brandsList = $pdo->query('SELECT DISTINCT brand FROM items ORDER BY brand')->fetchAll(PDO::FETCH_COLUMN);
    $sizesList = $pdo->query('SELECT DISTINCT tire_size FROM items ORDER BY tire_size')->fetchAll(PDO::FETCH_COLUMN);
    $reportBranches = [];
    if ($isAdmin) {
        $reportBranches = $allBranches;
    } elseif ($isCompanyWideStaff) {
        $reportBranches = $staffCompanyBranches;
    }

    // 1. Company & Branch Summary Query
    $sqlSum = "
        SELECT b.id AS branch_id, b.code AS branch_code, b.name AS branch_name,
               c.name AS company_name, c.logo AS company_logo,
               (SELECT COUNT(*) FROM branch_inventory bi WHERE bi.branch_id = b.id AND bi.quantity > 0) AS active_skus,
               (SELECT COALESCE(SUM(bi.beginning_quantity), 0) FROM branch_inventory bi WHERE bi.branch_id = b.id) AS beg_qty,
               (SELECT COALESCE(SUM(m.quantity), 0) FROM movements m WHERE m.branch_id = b.id AND m.movement_type = 'IN' AND m.reference_no != 'BEG-INV') AS total_in,
               (SELECT COALESCE(SUM(m.quantity), 0) FROM movements m WHERE m.branch_id = b.id AND m.movement_type = 'OUT') AS total_out,
               (SELECT COALESCE(SUM(ti.quantity), 0) FROM transfers t JOIN transfer_items ti ON ti.transfer_id = t.id WHERE t.from_branch_id = b.id AND t.status = 'In Transit') AS transit_out,
               (SELECT COALESCE(SUM(ti.quantity), 0) FROM transfers t JOIN transfer_items ti ON ti.transfer_id = t.id WHERE t.to_branch_id = b.id AND t.status = 'In Transit') AS transit_in,
               (SELECT COALESCE(SUM(ti.quantity), 0) FROM transfers t JOIN transfer_items ti ON ti.transfer_id = t.id WHERE t.from_branch_id = b.id AND t.status != 'Cancelled') AS transfers_out_qty,
               (SELECT COALESCE(SUM(ti.quantity), 0) FROM transfers t JOIN transfer_items ti ON ti.transfer_id = t.id WHERE t.to_branch_id = b.id AND t.status != 'Cancelled') AS transfers_in_qty,
               (SELECT COUNT(DISTINCT t.id) FROM transfers t WHERE (t.from_branch_id = b.id OR t.to_branch_id = b.id) AND t.status != 'Cancelled') AS transfers_count,
               (SELECT COALESCE(SUM(m.quantity), 0) FROM movements m WHERE m.branch_id = b.id AND m.movement_type = 'ADJUSTMENT') AS total_adj_qty,
               (SELECT COUNT(*) FROM movements m WHERE m.branch_id = b.id AND m.movement_type = 'ADJUSTMENT') AS total_adj_count,
               (SELECT COUNT(*) FROM stock_adjustments sa WHERE sa.branch_id = b.id AND sa.status = 'Pending') AS pending_adj_count,
               (SELECT COALESCE(SUM(bi.quantity), 0) FROM branch_inventory bi WHERE bi.branch_id = b.id) AS current_stock
        FROM branches b
        JOIN companies c ON c.id = b.company_id
        WHERE 1=1
    ";
    $sumParams = [];
    if ($branchFilter) {
        $sqlSum .= " AND b.id = ?";
        $sumParams[] = $branchFilter;
    } elseif ($companyFilter) {
        $sqlSum .= " AND b.company_id = ?";
        $sumParams[] = $companyFilter;
    }
    $sqlSum .= " ORDER BY c.name, b.name";
    $stSum = $pdo->prepare($sqlSum);
    $stSum->execute($sumParams);
    $branchSummaries = $stSum->fetchAll();

    // 2. Detailed Current Balances Query
    $sqlBal = "
        SELECT bi.*, 
               b.name AS branch_name, b.code AS branch_code,
               c.name AS company_name, c.logo AS company_logo,
               i.sku, i.brand, i.tire_size, i.model_pattern, i.unit
        FROM branch_inventory bi
        JOIN branches b ON b.id = bi.branch_id
        JOIN companies c ON c.id = b.company_id
        JOIN items i ON i.id = bi.item_id
        WHERE 1=1
    ";
    $balParams = [];
    if ($branchFilter) {
        $sqlBal .= " AND bi.branch_id = ?";
        $balParams[] = $branchFilter;
    } elseif ($companyFilter) {
        $sqlBal .= " AND b.company_id = ?";
        $balParams[] = $companyFilter;
    }
    if ($rBranch > 0) {
        $sqlBal .= " AND bi.branch_id = ?";
        $balParams[] = $rBranch;
    }
    if ($rSearch !== '') {
        $sqlBal .= " AND (i.sku LIKE ? OR i.brand LIKE ? OR i.tire_size LIKE ? OR i.model_pattern LIKE ?)";
        $balParams[] = "%$rSearch%";
        $balParams[] = "%$rSearch%";
        $balParams[] = "%$rSearch%";
        $balParams[] = "%$rSearch%";
    }
    if ($rCategory !== '') {
        if ($rCategory === 'tires') {
            $sqlBal .= " AND i.tire_size NOT LIKE 'BATTERY%' AND i.tire_size NOT LIKE 'RIM%' AND i.tire_size NOT LIKE '%TUBE%' AND i.tire_size != 'FLAP' AND i.tire_size NOT LIKE '%RECAP%' AND i.tire_size != 'MC TIRE' AND i.tire_size NOT LIKE 'TIRE %'";
        } elseif ($rCategory === 'batteries') {
            $sqlBal .= " AND i.tire_size LIKE 'BATTERY%'";
        } elseif ($rCategory === 'rims') {
            $sqlBal .= " AND i.tire_size LIKE 'RIM%'";
        } elseif ($rCategory === 'tubes') {
            $sqlBal .= " AND i.tire_size LIKE '%TUBE%'";
        } elseif ($rCategory === 'flaps') {
            $sqlBal .= " AND i.tire_size = 'FLAP'";
        } elseif ($rCategory === 'recap') {
            $sqlBal .= " AND i.tire_size LIKE '%RECAP%'";
        } elseif ($rCategory === 'mc_tires') {
            $sqlBal .= " AND i.tire_size = 'MC TIRE'";
        } elseif ($rCategory === 'accessories') {
            $sqlBal .= " AND i.tire_size IN ('TIRE VALVE', 'TIRE WEIGHTS', 'TIRE PATCHES')";
        }
    }
    if ($rBrand !== '') {
        $sqlBal .= " AND i.brand = ?";
        $balParams[] = $rBrand;
    }
    if ($rSize !== '') {
        $sqlBal .= " AND i.tire_size = ?";
        $balParams[] = $rSize;
    }
    if ($rStatus === 'out') {
        $sqlBal .= " AND bi.quantity = 0";
    } elseif ($rStatus === 'low') {
        $sqlBal .= " AND bi.quantity > 0 AND bi.quantity <= bi.reorder_level";
    } elseif ($rStatus === 'in') {
        $sqlBal .= " AND bi.quantity > bi.reorder_level";
    }
    $sqlBal .= " ORDER BY c.name, b.name, i.brand, i.tire_size";
    $stmtBal = $pdo->prepare($sqlBal);
    $stmtBal->execute($balParams);
    $balances = $stmtBal->fetchAll();

    // Calculate historical balance as of date for each item
    $afterStmt = $pdo->prepare("
        SELECT movement_type, quantity, balance_before, balance_after
        FROM movements
        WHERE branch_id = ? AND item_id = ? AND transaction_date > ?
        ORDER BY transaction_date DESC
    ");

    // Movements map for Detailed SKU Inventory table expandable rows
    $skuMovementsMap = [];
    if (!empty($balances)) {
        $skuBranchIds = array_unique(array_column($balances, 'branch_id'));
        $skuItemIds = array_unique(array_column($balances, 'item_id'));
        if (!empty($skuBranchIds) && !empty($skuItemIds)) {
            $bIdList = implode(',', array_map('intval', $skuBranchIds));
            $iIdList = implode(',', array_map('intval', $skuItemIds));

            // 1. Ledger movements
            $stSkuM = $pdo->query("
                SELECT m.*, u.name AS user_name
                FROM movements m
                LEFT JOIN users u ON u.id = m.created_by
                WHERE m.branch_id IN ($bIdList) AND m.item_id IN ($iIdList)
                ORDER BY m.transaction_date DESC, m.id DESC
            ");
            while ($mr = $stSkuM->fetch()) {
                $k = (int)$mr['branch_id'] . '_' . (int)$mr['item_id'];
                $skuMovementsMap[$k]['ledger'][] = $mr;
            }

            // 2. Pending In-Transit transfers
            $stSkuTrf = $pdo->query("
                SELECT t.id, t.transfer_ref, t.from_branch_id, t.to_branch_id, t.status, t.notes, t.dispatched_at,
                       fb.name AS from_branch_name, fb.code AS from_branch_code,
                       tb.name AS to_branch_name, tb.code AS to_branch_code,
                       ti.item_id, ti.quantity,
                       du.name AS dispatched_by_name
                FROM transfers t
                JOIN transfer_items ti ON ti.transfer_id = t.id
                JOIN branches fb ON fb.id = t.from_branch_id
                JOIN branches tb ON tb.id = t.to_branch_id
                LEFT JOIN users du ON du.id = t.dispatched_by
                WHERE t.status = 'In Transit' AND ti.item_id IN ($iIdList) AND (t.from_branch_id IN ($bIdList) OR t.to_branch_id IN ($bIdList))
                ORDER BY t.dispatched_at DESC
            ");
            while ($tr = $stSkuTrf->fetch()) {
                $fKey = (int)$tr['from_branch_id'] . '_' . (int)$tr['item_id'];
                $tKey = (int)$tr['to_branch_id'] . '_' . (int)$tr['item_id'];
                $skuMovementsMap[$fKey]['in_transit'][] = array_merge($tr, ['direction' => 'OUT']);
                $skuMovementsMap[$tKey]['in_transit'][] = array_merge($tr, ['direction' => 'IN']);
            }

            // 3. Pending Adjustments
            $stSkuAdj = $pdo->query("
                SELECT sa.*, ru.name AS requested_by_name
                FROM stock_adjustments sa
                LEFT JOIN users ru ON ru.id = sa.requested_by
                WHERE sa.status = 'Pending' AND sa.branch_id IN ($bIdList) AND sa.item_id IN ($iIdList)
                ORDER BY sa.requested_at DESC
            ");
            while ($ar = $stSkuAdj->fetch()) {
                $k = (int)$ar['branch_id'] . '_' . (int)$ar['item_id'];
                $skuMovementsMap[$k]['pending_adjustments'][] = $ar;
            }
        }
    }

    // 3. Pending Transfers (In Transit) Query
    $sqlPendTrf = "
        SELECT t.*,
               fb.name AS from_branch_name, fc.name AS from_company_name, fc.id AS from_company_id,
               tb.name AS to_branch_name, tc.name AS to_company_name, tc.id AS to_company_id,
               du.name AS dispatched_user,
               ti.quantity AS item_qty,
               i.sku, i.brand, i.tire_size, i.model_pattern
        FROM transfers t
        JOIN branches fb ON fb.id = t.from_branch_id
        JOIN companies fc ON fc.id = fb.company_id
        JOIN branches tb ON tb.id = t.to_branch_id
        JOIN companies tc ON tc.id = tb.company_id
        LEFT JOIN users du ON du.id = t.dispatched_by
        LEFT JOIN transfer_items ti ON ti.transfer_id = t.id
        LEFT JOIN items i ON i.id = ti.item_id
        WHERE t.status = 'In Transit'
    ";
    $ptParams = [];
    if ($branchFilter) {
        $sqlPendTrf .= " AND (t.from_branch_id = ? OR t.to_branch_id = ?)";
        $ptParams[] = $branchFilter;
        $ptParams[] = $branchFilter;
    } elseif ($companyFilter) {
        $sqlPendTrf .= " AND (fb.company_id = ? OR tb.company_id = ?)";
        $ptParams[] = $companyFilter;
        $ptParams[] = $companyFilter;
    }
    $sqlPendTrf .= " ORDER BY t.dispatched_at DESC";
    $stPT = $pdo->prepare($sqlPendTrf);
    $stPT->execute($ptParams);
    $pendingTransfersReport = $stPT->fetchAll();

    // 4. Movement details query for expandable Inventory Summary rows
    $summaryBranchIds = array_column($branchSummaries, 'branch_id');
    $branchMovementsData = [];
    if (!empty($summaryBranchIds)) {
        $inIds = implode(',', array_map('intval', $summaryBranchIds));
        
        // Transfers (In Transit and completed)
        $stSumTrf = $pdo->query("
            SELECT t.id, t.transfer_ref, t.from_branch_id, t.to_branch_id, t.status, t.notes, t.dispatched_at, t.received_at,
                   fb.name AS from_branch_name, fb.code AS from_branch_code,
                   tb.name AS to_branch_name, tb.code AS to_branch_code,
                   ti.quantity, i.sku, i.brand, i.tire_size, i.model_pattern,
                   du.name AS dispatched_by_name, ru.name AS received_by_name
            FROM transfers t
            JOIN branches fb ON fb.id = t.from_branch_id
            JOIN branches tb ON tb.id = t.to_branch_id
            JOIN transfer_items ti ON ti.transfer_id = t.id
            JOIN items i ON i.id = ti.item_id
            LEFT JOIN users du ON du.id = t.dispatched_by
            LEFT JOIN users ru ON ru.id = t.received_by
            WHERE t.status != 'Cancelled' AND (t.from_branch_id IN ($inIds) OR t.to_branch_id IN ($inIds))
            ORDER BY COALESCE(t.received_at, t.dispatched_at, t.created_at) DESC
        ");
        while ($r = $stSumTrf->fetch()) {
            $fromId = (int)$r['from_branch_id'];
            $toId = (int)$r['to_branch_id'];
            if (in_array($fromId, $summaryBranchIds, true)) {
                $branchMovementsData[$fromId]['transfers'][] = array_merge($r, ['direction' => 'OUT']);
                if ($r['status'] === 'In Transit') {
                    $branchMovementsData[$fromId]['transit'][] = array_merge($r, ['direction' => 'OUT']);
                }
            }
            if (in_array($toId, $summaryBranchIds, true)) {
                $branchMovementsData[$toId]['transfers'][] = array_merge($r, ['direction' => 'IN']);
                if ($r['status'] === 'In Transit') {
                    $branchMovementsData[$toId]['transit'][] = array_merge($r, ['direction' => 'IN']);
                }
            }
        }

        // Adjustments: Query both applied adjustments from movements and pending requests from stock_adjustments
        $stSumAdj = $pdo->query("
            SELECT m.id, m.branch_id, m.item_id, m.quantity, m.balance_before, m.balance_after,
                   m.reference_no, m.party_name, m.remarks, m.transaction_date,
                   i.sku, i.brand, i.tire_size, i.model_pattern,
                   u.name AS user_name,
                   COALESCE(sa.adjustment_no, m.reference_no) AS adjustment_no,
                   COALESCE(sa.adjustment_type, CASE WHEN m.balance_after >= m.balance_before THEN 'ADD' ELSE 'DEDUCT' END) AS adjustment_type,
                   COALESCE(sa.reason, m.remarks, m.party_name) AS reason,
                   'Approved' AS status,
                   au.name AS approved_by_name,
                   sa.requested_at
            FROM movements m
            JOIN items i ON i.id = m.item_id
            LEFT JOIN users u ON u.id = m.created_by
            LEFT JOIN stock_adjustments sa ON sa.adjustment_no = m.reference_no
            LEFT JOIN users au ON au.id = sa.approved_by
            WHERE m.movement_type = 'ADJUSTMENT' AND m.branch_id IN ($inIds)

            UNION ALL

            SELECT sa.id, sa.branch_id, sa.item_id, sa.quantity, NULL AS balance_before, NULL AS balance_after,
                   sa.adjustment_no AS reference_no, 'Pending Request' AS party_name, sa.reason AS remarks, sa.requested_at AS transaction_date,
                   i.sku, i.brand, i.tire_size, i.model_pattern,
                   ru.name AS user_name,
                   sa.adjustment_no,
                   sa.adjustment_type,
                   sa.reason,
                   sa.status,
                   NULL AS approved_by_name,
                   sa.requested_at
            FROM stock_adjustments sa
            JOIN items i ON i.id = sa.item_id
            LEFT JOIN users ru ON ru.id = sa.requested_by
            WHERE sa.status = 'Pending' AND sa.branch_id IN ($inIds)

            ORDER BY transaction_date DESC
        ");
        while ($r = $stSumAdj->fetch()) {
            $branchMovementsData[(int)$r['branch_id']]['adjustments'][] = $r;
        }
    }
?>
  <!-- Section 1: Inventory Summary per Company & Branch -->
  <div class="panel" style="margin-bottom: 24px;">
    <div class="panel-head">
      <div class="panel-head-title">
        <h3>Inventory Summary per Company &amp; Branch</h3>
        <p>Consolidated stock metrics across stores &bull; <?= htmlspecialchars(strip_tags($activeScopeText)) ?></p>
      </div>
      <div class="panel-head-actions">
        <a href="export.php?type=company_summary" class="btn light" style="font-size: 12.5px;">
          <svg style="width: 14px; height: 14px; fill: currentColor;" viewBox="0 0 24 24"><path d="M19 9h-4V3H9v6H5l7 7 7-7zM5 18v2h14v-2H5z"/></svg>
          <span>Export Branch Summary to Excel</span>
        </a>
      </div>
    </div>

    <div class="table-wrap">
      <table>
        <thead>
          <tr>
            <th>Company &amp; Store Branch</th>
            <th>Active SKUs</th>
            <th>Beginning Inv</th>
            <th>Total Stock IN</th>
            <th>Total Stock OUT</th>
            <th>In-Transit (Out / In)</th>
            <th>Inventory Transfer</th>
            <th>Adjustments</th>
            <th>Current Stock Balance</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($branchSummaries as $bs): 
            $bId = (int)$bs['branch_id'];
            $totalTrfQty = (int)$bs['transfers_out_qty'] + (int)$bs['transfers_in_qty'];
            $bTransits = $branchMovementsData[$bId]['transit'] ?? [];
            $bTransfers = $branchMovementsData[$bId]['transfers'] ?? [];
            $bAdjustments = $branchMovementsData[$bId]['adjustments'] ?? [];
            $hasMovement = ((int)$bs['transit_out'] > 0 || (int)$bs['transit_in'] > 0 || (int)$bs['transfers_count'] > 0 || (int)$bs['total_adj_count'] > 0 || (int)$bs['pending_adj_count'] > 0 || !empty($bTransits) || !empty($bTransfers) || !empty($bAdjustments));
          ?>
            <tr class="branch-summary-main-row <?= $hasMovement ? 'has-movements clickable-row' : '' ?>" 
                id="bs-main-row-<?= $bId ?>" 
                data-target="mov-row-<?= $bId ?>"
                <?= $hasMovement ? 'style="cursor: pointer;" title="Click row to view stock movements for ' . h($bs['branch_name']) . '"' : '' ?>>
              <td>
                <div style="display: flex; align-items: center; gap: 10px;">
                  <?php if (!empty($bs['company_logo'])): ?>
                    <div style="width: 30px; height: 30px; background: #FFFFFF; border: 1px solid #E2E8F0; border-radius: 6px; padding: 2px; display: flex; align-items: center; justify-content: center; flex-shrink: 0;">
                      <img src="<?= h($bs['company_logo']) ?>" alt="Logo" style="max-height: 100%; max-width: 100%; object-fit: contain;">
                    </div>
                  <?php endif; ?>
                  <div>
                    <div style="display: flex; align-items: center; gap: 6px; flex-wrap: wrap;">
                      <b><?= h($bs['branch_name']) ?></b>
                      <?php if ($hasMovement): ?>
                        <span class="movement-expand-indicator" style="display: inline-flex; align-items: center; gap: 3px; font-size: 10.5px; font-weight: 600; color: #4338CA; background: #EEF2FF; border: 1px solid #C7D2FE; padding: 1px 7px; border-radius: 10px; transition: all 0.2s ease;">
                          <span>View Movements</span>
                          <svg style="width: 10px; height: 10px; transition: transform 0.2s;" class="chev-icon" viewBox="0 0 24 24"><path fill="currentColor" d="M7.41 8.59L12 13.17l4.59-4.58L18 10l-6 6-6-6 1.41-1.41z"/></svg>
                        </span>
                      <?php endif; ?>
                    </div>
                    <small class="subline"><?= h($bs['company_name']) ?> &bull; <code><?= h($bs['branch_code']) ?></code></small>
                  </div>
                </div>
              </td>
              <td><b><?= (int)$bs['active_skus'] ?></b> SKUs</td>
              <td><?= number_format($bs['beg_qty']) ?> pcs</td>
              <td style="color: #10B981; font-weight: 600;">+<?= number_format($bs['total_in']) ?> pcs</td>
              <td style="color: #0284C7; font-weight: 600;">-<?= number_format($bs['total_out']) ?> pcs</td>
              <td>
                <span class="pill pill-amber" style="font-size: 11px;">Out: <?= (int)$bs['transit_out'] ?> pcs</span>
                <span class="pill pill-blue" style="font-size: 11px;">In: <?= (int)$bs['transit_in'] ?> pcs</span>
              </td>
              <td>
                <div style="font-weight: 600; color: #6366F1;"><?= number_format($totalTrfQty) ?> pcs</div>
                <small class="subline" style="font-size: 11px;">Out: <?= number_format($bs['transfers_out_qty']) ?> &bull; In: <?= number_format($bs['transfers_in_qty']) ?> (<?= (int)$bs['transfers_count'] ?> trf)</small>
              </td>
              <td>
                <div style="font-weight: 600; color: #D97706;"><?= number_format($bs['total_adj_qty']) ?> pcs</div>
                <small class="subline" style="font-size: 11px;">
                  <?= (int)$bs['total_adj_count'] ?> adjusted
                  <?php if (!empty($bs['pending_adj_count'])): ?>
                    &bull; <span class="pill pill-amber" style="padding: 1px 5px; font-size: 10px;"><?= (int)$bs['pending_adj_count'] ?> pending</span>
                  <?php endif; ?>
                </small>
              </td>
              <td><b style="font-size: 15px; color: #0B132B;"><?= number_format($bs['current_stock']) ?> pcs</b></td>
            </tr>

            <?php if ($hasMovement): ?>
              <tr id="mov-row-<?= $bId ?>" class="movement-details-row" style="display: none; background: #F8FAFC;">
                <td colspan="9" style="padding: 16px 20px; border-bottom: 2px solid #E2E8F0;">
                  <div style="background: #FFFFFF; border: 1px solid #E2E8F0; border-radius: 8px; padding: 16px; box-shadow: 0 1px 3px rgba(0,0,0,0.05);">
                    <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 12px; border-bottom: 1px solid #F1F5F9; padding-bottom: 8px;">
                      <h4 style="margin: 0; font-size: 13.5px; color: #0F172A; display: flex; align-items: center; gap: 6px;">
                        <svg style="width: 16px; height: 16px; fill: #D4AF37;" viewBox="0 0 24 24"><path d="M19 3H5c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h14c1.1 0 2-.9 2-2V5c0-1.1-.9-2-2-2zm-5 14H7v-2h7v2zm3-4H7v-2h10v2zm0-4H7V7h10v2z"/></svg>
                        Stock Movement Breakdown for <?= h($bs['branch_name']) ?>
                      </h4>
                      <span style="font-size: 11.5px; color: #64748B;">Detailed active In-Transit, Inter-Branch Transfers, and Stock Adjustments</span>
                    </div>

                    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(320px, 1fr)); gap: 16px;">
                      <!-- 1. In-Transit Items -->
                      <div style="border: 1px solid #E2E8F0; border-radius: 6px; padding: 12px; background: #FAFAFA;">
                        <div style="font-size: 12px; font-weight: 700; color: #B45309; margin-bottom: 8px; display: flex; align-items: center; gap: 6px;">
                          <span class="pill pill-amber" style="padding: 2px 6px;">In-Transit</span>
                          <span>Pending Shipments (<?= count($bTransits) ?> items)</span>
                        </div>
                        <?php if (empty($bTransits)): ?>
                          <div style="font-size: 11.5px; color: #94A3B8; font-style: italic; padding: 6px 0;">No active in-transit shipments for this store.</div>
                        <?php else: ?>
                          <div style="max-height: 190px; overflow-y: auto;">
                            <table style="width: 100%; font-size: 11px; border-collapse: collapse;">
                              <thead>
                                <tr style="border-bottom: 1px solid #E2E8F0; color: #64748B; text-align: left;">
                                  <th style="padding: 4px;">Ref / Flow</th>
                                  <th style="padding: 4px;">Item</th>
                                  <th style="padding: 4px; text-align: right;">Qty</th>
                                  <th style="padding: 4px;">Route</th>
                                </tr>
                              </thead>
                              <tbody>
                                <?php foreach ($bTransits as $ti): ?>
                                  <tr style="border-bottom: 1px solid #F1F5F9;">
                                    <td style="padding: 4px;">
                                      <code><?= h($ti['transfer_ref']) ?></code><br>
                                      <?php if ($ti['direction'] === 'OUT'): ?>
                                        <span class="pill pill-amber" style="font-size: 9.5px; padding: 1px 4px;">Dispatching Out</span>
                                      <?php else: ?>
                                        <span class="pill pill-blue" style="font-size: 9.5px; padding: 1px 4px;">Receiving In</span>
                                      <?php endif; ?>
                                    </td>
                                    <td style="padding: 4px;">
                                      <b><?= h($ti['brand']) ?></b> <?= h($ti['tire_size']) ?><br>
                                      <small class="subline"><?= h($ti['sku']) ?></small>
                                    </td>
                                    <td style="padding: 4px; text-align: right; font-weight: 700; color: #0F172A;"><?= number_format($ti['quantity']) ?></td>
                                    <td style="padding: 4px; font-size: 10.5px;">
                                      <?= h($ti['from_branch_code']) ?> &rarr; <?= h($ti['to_branch_code']) ?><br>
                                      <small class="subline"><?= $ti['dispatched_at'] ? date('M d, Y', strtotime($ti['dispatched_at'])) : '-' ?></small>
                                    </td>
                                  </tr>
                                <?php endforeach; ?>
                              </tbody>
                            </table>
                          </div>
                        <?php endif; ?>
                      </div>

                      <!-- 2. Inter-Branch Transfers -->
                      <div style="border: 1px solid #E2E8F0; border-radius: 6px; padding: 12px; background: #FAFAFA;">
                        <div style="font-size: 12px; font-weight: 700; color: #4F46E5; margin-bottom: 8px; display: flex; align-items: center; gap: 6px;">
                          <span class="pill pill-blue" style="padding: 2px 6px;">Transfers</span>
                          <span>Inter-Branch History (<?= count($bTransfers) ?> records)</span>
                        </div>
                        <?php if (empty($bTransfers)): ?>
                          <div style="font-size: 11.5px; color: #94A3B8; font-style: italic; padding: 6px 0;">No inter-branch transfers recorded.</div>
                        <?php else: ?>
                          <div style="max-height: 190px; overflow-y: auto;">
                            <table style="width: 100%; font-size: 11px; border-collapse: collapse;">
                              <thead>
                                <tr style="border-bottom: 1px solid #E2E8F0; color: #64748B; text-align: left;">
                                  <th style="padding: 4px;">Ref / Status</th>
                                  <th style="padding: 4px;">Item</th>
                                  <th style="padding: 4px; text-align: right;">Qty</th>
                                  <th style="padding: 4px;">Partner Store</th>
                                </tr>
                              </thead>
                              <tbody>
                                <?php foreach (array_slice($bTransfers, 0, 8) as $tr): ?>
                                  <tr style="border-bottom: 1px solid #F1F5F9;">
                                    <td style="padding: 4px;">
                                      <code><?= h($tr['transfer_ref']) ?></code><br>
                                      <?php if ($tr['direction'] === 'OUT'): ?>
                                        <span style="color: #0284C7; font-size: 10px; font-weight: 600;">Outgoing</span>
                                      <?php else: ?>
                                        <span style="color: #10B981; font-size: 10px; font-weight: 600;">Incoming</span>
                                      <?php endif; ?>
                                      &bull; <span class="pill pill-<?= $tr['status'] === 'Completed' ? 'green' : ($tr['status'] === 'In Transit' ? 'amber' : 'gray') ?>" style="font-size: 9.5px; padding: 1px 4px;"><?= h($tr['status']) ?></span>
                                    </td>
                                    <td style="padding: 4px;">
                                      <b><?= h($tr['brand']) ?></b> <?= h($tr['tire_size']) ?>
                                    </td>
                                    <td style="padding: 4px; text-align: right; font-weight: 700; color: #4F46E5;"><?= number_format($tr['quantity']) ?></td>
                                    <td style="padding: 4px; font-size: 10.5px;">
                                      <?= $tr['direction'] === 'OUT' ? 'To: ' . h($tr['to_branch_code']) : 'From: ' . h($tr['from_branch_code']) ?><br>
                                      <small class="subline"><?= $tr['received_at'] ? date('M d', strtotime($tr['received_at'])) : ($tr['dispatched_at'] ? date('M d', strtotime($tr['dispatched_at'])) : '-') ?></small>
                                    </td>
                                  </tr>
                                <?php endforeach; ?>
                              </tbody>
                            </table>
                          </div>
                        <?php endif; ?>
                      </div>

                      <!-- 3. Stock Adjustments -->
                      <div style="border: 1px solid #E2E8F0; border-radius: 6px; padding: 12px; background: #FAFAFA;">
                        <div style="font-size: 12px; font-weight: 700; color: #D97706; margin-bottom: 8px; display: flex; align-items: center; gap: 6px;">
                          <span class="pill pill-amber" style="padding: 2px 6px;">Adjustments</span>
                          <span>Manual Counts &amp; Discrepancies (<?= count($bAdjustments) ?> entries)</span>
                        </div>
                        <?php if (empty($bAdjustments)): ?>
                          <div style="font-size: 11.5px; color: #94A3B8; font-style: italic; padding: 6px 0;">No stock adjustments logged for this store.</div>
                        <?php else: ?>
                          <div style="max-height: 190px; overflow-y: auto;">
                            <table style="width: 100%; font-size: 11px; border-collapse: collapse;">
                              <thead>
                                <tr style="border-bottom: 1px solid #E2E8F0; color: #64748B; text-align: left;">
                                  <th style="padding: 4px;">Adj No / Type</th>
                                  <th style="padding: 4px;">Item</th>
                                  <th style="padding: 4px; text-align: right;">Qty</th>
                                  <th style="padding: 4px;">Status / Reason</th>
                                </tr>
                              </thead>
                              <tbody>
                                <?php foreach (array_slice($bAdjustments, 0, 8) as $sa): ?>
                                  <tr style="border-bottom: 1px solid #F1F5F9;">
                                    <td style="padding: 4px;">
                                      <code><?= h($sa['adjustment_no']) ?></code><br>
                                      <span class="pill pill-<?= $sa['adjustment_type'] === 'ADD' ? 'green' : ($sa['adjustment_type'] === 'DEDUCT' ? 'red' : 'blue') ?>" style="font-size: 9.5px; padding: 1px 4px;"><?= h($sa['adjustment_type']) ?></span>
                                    </td>
                                    <td style="padding: 4px;">
                                      <b><?= h($sa['brand']) ?></b> <?= h($sa['tire_size']) ?>
                                    </td>
                                    <td style="padding: 4px; text-align: right; font-weight: 700; color: <?= $sa['adjustment_type'] === 'DEDUCT' ? '#EF4444' : '#10B981' ?>;">
                                      <?= ($sa['adjustment_type'] === 'DEDUCT' ? '-' : '+') . number_format($sa['quantity']) ?>
                                    </td>
                                    <td style="padding: 4px; font-size: 10.5px;">
                                      <span class="pill pill-<?= $sa['status'] === 'Approved' ? 'green' : ($sa['status'] === 'Pending' ? 'amber' : 'red') ?>" style="font-size: 9.5px; padding: 1px 4px;"><?= h($sa['status']) ?></span><br>
                                      <small class="subline" title="<?= h($sa['reason']) ?>"><?= htmlspecialchars(mb_strimwidth($sa['reason'] ?? '', 0, 20, '...')) ?></small>
                                    </td>
                                  </tr>
                                <?php endforeach; ?>
                              </tbody>
                            </table>
                          </div>
                        <?php endif; ?>
                      </div>
                    </div>
                  </div>
                </td>
              </tr>
            <?php endif; ?>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <style>
      tr.clickable-row,
      tr.clickable-sku-row {
        cursor: pointer;
        user-select: none;
        transition: background-color 0.15s ease;
      }
      tr.clickable-row:hover td,
      tr.clickable-sku-row:hover td {
        background-color: #F8FAFC !important;
      }
      tr.clickable-row.is-expanded td,
      tr.clickable-sku-row.is-expanded td {
        background-color: #F1F5F9 !important;
      }
      tr.clickable-row.is-expanded,
      tr.clickable-sku-row.is-expanded {
        box-shadow: inset 3px 0 0 #4F46E5;
      }
    </style>
    <script>
      (function() {
        function toggleRowMovements(rowEl) {
          var targetId = rowEl.getAttribute('data-target');
          if (!targetId) return;
          var detailsRow = document.getElementById(targetId);
          if (!detailsRow) return;

          var willShow = (detailsRow.style.display === 'none' || detailsRow.style.display === '');
          detailsRow.style.display = willShow ? 'table-row' : 'none';
          rowEl.classList.toggle('is-expanded', willShow);

          var chev = rowEl.querySelector('.chev-icon');
          if (chev) {
            chev.style.transform = willShow ? 'rotate(180deg)' : 'rotate(0deg)';
          }

          var ind = rowEl.querySelector('.movement-expand-indicator');
          if (ind) {
            ind.style.background = willShow ? '#4338CA' : '#EEF2FF';
            ind.style.color = willShow ? '#FFFFFF' : '#4338CA';
            ind.style.borderColor = willShow ? '#4338CA' : '#C7D2FE';
            var txt = ind.querySelector('span');
            if (txt) {
              txt.textContent = willShow ? 'Hide Movements' : 'View Movements';
            }
          }
        }

        document.querySelectorAll('tr.clickable-row').forEach(function(row) {
          row.addEventListener('click', function(e) {
            // Ignore if clicked on an anchor tag or interactive button
            if (e.target.closest('a')) return;
            toggleRowMovements(this);
          });
        });
      })();
    </script>
  </div>

  <!-- Section 2: Detailed Tire Balances & Historical As-Of-Date Balance -->
  <style>
    .panel-head-stacked {
      display: flex !important;
      flex-direction: column !important;
      align-items: stretch !important;
      gap: 14px !important;
      margin-bottom: 20px !important;
    }
    .export-toolbar-grid {
      display: grid !important;
      grid-template-columns: repeat(4, 1fr) !important;
      gap: 10px !important;
      width: 100% !important;
    }
    .export-toolbar-grid .btn {
      width: 100% !important;
      min-height: 38px !important;
      display: inline-flex !important;
      align-items: center !important;
      justify-content: center !important;
      text-align: center !important;
      white-space: nowrap !important;
      font-size: 12px !important;
      font-weight: 700 !important;
      padding: 8px 12px !important;
      box-sizing: border-box !important;
      border-radius: 6px !important;
      text-decoration: none !important;
      transition: all 0.2s ease !important;
    }
    .export-toolbar-grid .btn svg {
      flex-shrink: 0;
      margin-right: 6px;
    }
    .btn-export-pdf {
      background: #FEF2F2 !important;
      border: 1px solid #F87171 !important;
      color: #991B1B !important;
    }
    .btn-export-pdf:hover {
      background: #FEE2E2 !important;
      border-color: #EF4444 !important;
      color: #7F1D1D !important;
      box-shadow: 0 2px 8px rgba(239, 68, 68, 0.2) !important;
    }
    .btn-export-asof {
      background: #FEF9C3 !important;
      border: 1px solid #FBBF24 !important;
      color: #92400E !important;
    }
    .btn-export-asof:hover {
      background: #FEF08A !important;
      border-color: #F59E0B !important;
      color: #78350F !important;
      box-shadow: 0 2px 8px rgba(245, 158, 11, 0.2) !important;
    }

    .responsive-filter-bar {
      display: flex !important;
      gap: 8px !important;
      flex-wrap: wrap !important;
      align-items: center !important;
      background: #F8FAFC !important;
      padding: 12px 14px !important;
      border-radius: 8px !important;
      border: 1px solid #E2E8F0 !important;
      margin-bottom: 18px !important;
    }
    .responsive-filter-bar .search-input-wrap {
      flex: 1 1 200px !important;
      min-width: 160px !important;
    }
    .responsive-filter-bar input[type="text"],
    .responsive-filter-bar input[type="search"],
    .responsive-filter-bar input[type="date"],
    .responsive-filter-bar select {
      height: 38px !important;
      padding: 0 10px !important;
      border-radius: 6px !important;
      border: 1px solid #CBD5E1 !important;
      font-size: 13px !important;
      color: #0B132B !important;
      background: #FFFFFF !important;
      box-sizing: border-box !important;
    }
    .responsive-filter-bar select {
      cursor: pointer !important;
    }
    .responsive-filter-bar .filter-btn-group {
      display: inline-flex !important;
      align-items: center !important;
      gap: 6px !important;
    }
    .responsive-filter-bar .filter-btn-group .btn {
      height: 38px !important;
      padding: 0 16px !important;
      display: inline-flex !important;
      align-items: center !important;
      justify-content: center !important;
    }

    /* Tablet breakpoint (<= 1100px) */
    @media (max-width: 1100px) {
      .export-toolbar-grid {
        grid-template-columns: repeat(2, 1fr) !important;
        gap: 8px !important;
      }
      .responsive-filter-bar {
        display: grid !important;
        grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)) !important;
        gap: 8px !important;
        padding: 12px !important;
      }
      .responsive-filter-bar .search-input-wrap {
        grid-column: 1 / -1 !important;
        width: 100% !important;
      }
      .responsive-filter-bar select,
      .responsive-filter-bar input[type="date"] {
        width: 100% !important;
      }
      .responsive-filter-bar .filter-btn-group {
        grid-column: 1 / -1 !important;
        display: flex !important;
        gap: 8px !important;
        width: 100% !important;
      }
      .responsive-filter-bar .filter-btn-group .btn {
        flex: 1 !important;
        height: 38px !important;
        justify-content: center !important;
      }
    }

    /* Mobile phones (<= 640px) */
    @media (max-width: 640px) {
      .export-toolbar-grid {
        grid-template-columns: 1fr !important;
        gap: 8px !important;
      }
      .export-toolbar-grid .btn {
        min-height: 42px !important;
        font-size: 13px !important;
      }
      .responsive-filter-bar {
        display: flex !important;
        flex-direction: column !important;
        gap: 10px !important;
        padding: 12px 10px !important;
      }
      .responsive-filter-bar .search-input-wrap,
      .responsive-filter-bar input,
      .responsive-filter-bar select {
        width: 100% !important;
        height: 42px !important;
        font-size: 14px !important;
      }
      .responsive-filter-bar .filter-btn-group {
        display: flex !important;
        flex-direction: row !important;
        gap: 8px !important;
        width: 100% !important;
      }
      .responsive-filter-bar .filter-btn-group .btn {
        flex: 1 !important;
        height: 42px !important;
        justify-content: center !important;
      }
    }
  </style>

  <div class="panel" style="margin-bottom: 24px;">
    <div class="panel-head panel-head-stacked">
      <div class="panel-head-title">
        <h3 style="font-size: 18px; font-weight: 800; color: #0F172A; margin: 0 0 4px;">Detailed SKU Inventory Balances &amp; As-Of-Date Report</h3>
        <p style="color: #64748B; font-size: 13px; margin: 0;">Real-time physical stock counts and historical balance as of selected date (With Excel Export)</p>
      </div>
      
      <!-- Full-Width 4-Column Responsive Toolbar (Equal widths, 100% aligned, never orphans!) -->
      <div class="export-toolbar-grid">
        <a href="export.php?type=balances_pdf&date=<?= urlencode($asOfDate) ?>&q=<?= urlencode($rSearch) ?>&brand=<?= urlencode($rBrand) ?>&tire_size=<?= urlencode($rSize) ?>&status=<?= urlencode($rStatus) ?>&branch_id=<?= (int)$rBranch ?>" target="_blank" class="btn btn-export-pdf">
          <svg style="width: 14px; height: 14px; fill: currentColor;" viewBox="0 0 24 24"><path d="M20 2H8c-1.1 0-2 .9-2 2v12c0 1.1.9 2 2 2h12c1.1 0 2-.9 2-2V4c0-1.1-.9-2-2-2zm-8.5 7.5c0 .83-.67 1.5-1.5 1.5H9v2H7.5V7H10c.83 0 1.5.67 1.5 1.5v1zm5 2c0 .83-.67 1.5-1.5 1.5h-2.5V7H15c.83 0 1.5.67 1.5 1.5v3zm4-3H19v1h1.5V11H19v2h-1.5V7h3v1.5zM9 9.5h1v-1H9v1zM4 6H2v14c0 1.1.9 2 2 2h14v-2H4V6zm10 5.5h1v-3h-1v3z"/></svg>
          <span>Download PDF Report</span>
        </a>
        <a href="export.php?type=balances&q=<?= urlencode($rSearch) ?>&brand=<?= urlencode($rBrand) ?>&tire_size=<?= urlencode($rSize) ?>" class="btn primary">
          <svg style="width: 14px; height: 14px; fill: currentColor;" viewBox="0 0 24 24"><path d="M19 9h-4V3H9v6H5l7 7 7-7zM5 18v2h14v-2H5z"/></svg>
          <span>Export Balances to Excel (CSV)</span>
        </a>
        <a href="export.php?type=as_of_date&date=<?= urlencode($asOfDate) ?>&q=<?= urlencode($rSearch) ?>&brand=<?= urlencode($rBrand) ?>&tire_size=<?= urlencode($rSize) ?>" class="btn btn-export-asof">
          <svg style="width: 14px; height: 14px; fill: currentColor;" viewBox="0 0 24 24"><path d="M19 9h-4V3H9v6H5l7 7 7-7zM5 18v2h14v-2H5z"/></svg>
          <span>Export As-Of (<?= h($asOfDate) ?>) to Excel</span>
        </a>
        <a href="export.php?type=movements" class="btn light">
          <svg style="width: 14px; height: 14px; fill: currentColor;" viewBox="0 0 24 24"><path d="M19 9h-4V3H9v6H5l7 7 7-7zM5 18v2h14v-2H5z"/></svg>
          <span>Export Movements to Excel</span>
        </a>
      </div>
    </div>

    <!-- Reports Dropdown Filter Bar (Latest Dates Default) -->
    <form method="get" class="searchbar filter-bar responsive-filter-bar">
      <input type="hidden" name="page" value="reports">
      <div class="search-input-wrap">
        <input name="q" value="<?= h($rSearch) ?>" placeholder="Search SKU or Model...">
      </div>
      
      <!-- Date Period Dropdown (Default: Latest / Real-Time) -->
      <select name="date_period" onchange="this.form.submit()" style="font-weight: 600;">
        <option value="latest" <?= $rDatePeriod === 'latest' ? 'selected' : '' ?>>📅 Latest / Real-Time (Default)</option>
        <option value="yesterday" <?= $rDatePeriod === 'yesterday' ? 'selected' : '' ?>>As of Yesterday</option>
        <option value="end_last_week" <?= $rDatePeriod === 'end_last_week' ? 'selected' : '' ?>>As of End of Last Week</option>
        <option value="end_last_month" <?= $rDatePeriod === 'end_last_month' ? 'selected' : '' ?>>As of End of Last Month</option>
        <option value="custom" <?= $rDatePeriod === 'custom' ? 'selected' : '' ?>>Custom As-Of Date...</option>
      </select>

      <?php if ($rDatePeriod === 'custom'): ?>
        <input type="date" name="as_of_date" value="<?= h($asOfDate) ?>" max="<?= date('Y-m-d') ?>" onchange="this.form.submit()">
      <?php endif; ?>

      <!-- Stock Status Dropdown -->
      <select name="stock_status" onchange="this.form.submit()">
        <option value="">All Stock Levels</option>
        <option value="low" <?= $rStatus === 'low' ? 'selected' : '' ?>>⚠️ Low Stock (At/Below Reorder)</option>
        <option value="out" <?= $rStatus === 'out' ? 'selected' : '' ?>>❌ Out of Stock (0 pcs)</option>
        <option value="in" <?= $rStatus === 'in' ? 'selected' : '' ?>>✓ In Stock (Healthy)</option>
      </select>

      <!-- Product Category Dropdown -->
      <select name="category" onchange="this.form.submit()">
        <option value="">All Categories</option>
        <option value="tires" <?= $rCategory === 'tires' ? 'selected' : '' ?>>🛞 Commercial &amp; Passenger Tires</option>
        <option value="batteries" <?= $rCategory === 'batteries' ? 'selected' : '' ?>>🔋 Batteries &amp; Accessories</option>
        <option value="rims" <?= $rCategory === 'rims' ? 'selected' : '' ?>>⚙️ Rims, Lock Rings &amp; O-Rings</option>
        <option value="tubes" <?= $rCategory === 'tubes' ? 'selected' : '' ?>>⭕ Inner Tubes &amp; Ibaba Tubes</option>
        <option value="flaps" <?= $rCategory === 'flaps' ? 'selected' : '' ?>>🛡️ Tire Flaps</option>
        <option value="recap" <?= $rCategory === 'recap' ? 'selected' : '' ?>>♻️ Recap &amp; Parecap Tires</option>
        <option value="mc_tires" <?= $rCategory === 'mc_tires' ? 'selected' : '' ?>>🏍️ Motorcycle Tires</option>
        <option value="accessories" <?= $rCategory === 'accessories' ? 'selected' : '' ?>>🔧 Valves, Weights &amp; Patches</option>
      </select>

      <!-- Brand Dropdown -->
      <select name="brand" onchange="this.form.submit()">
        <option value="">All Brands</option>
        <?php foreach ($brandsList as $b): ?>
          <option value="<?= h($b) ?>" <?= ($rBrand === $b) ? 'selected' : '' ?>><?= h($b) ?></option>
        <?php endforeach; ?>
      </select>

      <!-- Tire Size Dropdown -->
      <select name="tire_size" onchange="this.form.submit()">
        <option value="">All Sizes / Categories</option>
        <?php foreach ($sizesList as $sz): ?>
          <option value="<?= h($sz) ?>" <?= ($rSize === $sz) ? 'selected' : '' ?>><?= h($sz) ?></option>
        <?php endforeach; ?>
      </select>

      <?php if (!empty($reportBranches)): ?>
      <!-- Branch Dropdown -->
      <select name="r_branch_id" onchange="this.form.submit()">
        <option value="">All Branches</option>
        <?php foreach ($reportBranches as $rb): ?>
          <option value="<?= (int)$rb['id'] ?>" <?= $rBranch === (int)$rb['id'] ? 'selected' : '' ?>><?= h(($rb['company_name'] ?? '') . ' — ' . $rb['name']) ?></option>
        <?php endforeach; ?>
      </select>
      <?php endif; ?>

      <div class="filter-btn-group">
        <button type="submit" class="btn light">Apply</button>
        <?php if ($rSearch !== '' || $rCategory !== '' || $rBrand !== '' || $rSize !== '' || $rStatus !== '' || $rBranch > 0 || $rDatePeriod !== 'latest'): ?>
          <a href="index.php?page=reports" class="btn light">Reset</a>
        <?php endif; ?>
      </div>
    </form>

    <div class="table-wrap">
      <table>
        <thead>
          <tr>
            <th>Company &amp; Branch</th>
            <th>SKU / Item Code</th>
            <th>Brand &amp; Tire Size</th>
            <th>Model / Pattern</th>
            <th>Beginning Inv</th>
            <th>Current Stock</th>
            <th>Balance As Of <?= h($asOfDate) ?></th>
            <th>Status</th>
            <th style="text-align: center;">SHOW MOVEMENTS</th>
          </tr>
        </thead>
        <tbody>
          <?php
            $balTotalCount = count($balances);
            $balPerPage    = 100;
            $balTotalPages = max(1, (int)ceil($balTotalCount / $balPerPage));
            $balCurPage    = min($balTotalPages, max(1, (int)($_GET['rp'] ?? 1)));
            $balOffset     = ($balCurPage - 1) * $balPerPage;
            $pagedBalances = array_slice($balances, $balOffset, $balPerPage);
            $balBaseParams = $_GET;
            $balBaseParams['page'] = 'reports';
            unset($balBaseParams['rp']);
          ?>
          <?php if (!$pagedBalances): ?>
            <tr>
              <td colspan="9" class="empty">No inventory records match your filter.</td>
            </tr>
          <?php endif; ?>
          <?php foreach ($pagedBalances as $idx => $b): 
              $rowKey = (int)$b['branch_id'] . '_' . (int)$b['item_id'] . '_' . $idx;
              $bKey = (int)$b['branch_id'] . '_' . (int)$b['item_id'];
              $itemLedger = $skuMovementsMap[$bKey]['ledger'] ?? [];
              $itemTransit = $skuMovementsMap[$bKey]['in_transit'] ?? [];
              $itemPendingAdj = $skuMovementsMap[$bKey]['pending_adjustments'] ?? [];
              $totalItemMoves = count($itemLedger) + count($itemTransit) + count($itemPendingAdj);
              $hasSkuMoves = ($totalItemMoves > 0);

              // Calculate as-of date balance
              $afterStmt->execute([$b['branch_id'], $b['item_id'], $asOfDateTime]);
              $postMoves = $afterStmt->fetchAll();
              $asOfQty = (int)$b['quantity'];
              foreach ($postMoves as $pm) {
                  $mt = $pm['movement_type'];
                  $q = (int)$pm['quantity'];
                  if ($mt === 'IN' || $mt === 'TRANSFER_RECEIVE') {
                      $asOfQty -= $q;
                  } elseif ($mt === 'OUT' || $mt === 'TRANSFER_DISPATCH') {
                      $asOfQty += $q;
                  } elseif ($mt === 'ADJUSTMENT') {
                      $asOfQty = (int)$pm['balance_before'];
                  }
              }
              $asOfQty = max(0, $asOfQty);
          ?>
            <tr class="sku-summary-main-row <?= $hasSkuMoves ? 'clickable-sku-row' : '' ?>" 
                id="sku-main-row-<?= $rowKey ?>" 
                data-target="sku-mov-row-<?= $rowKey ?>"
                <?= $hasSkuMoves ? 'style="cursor: pointer;" title="Click row to view stock movements for ' . h($b['sku']) . '"' : '' ?>>
              <td>
                <div style="display: flex; align-items: center; gap: 8px;">
                  <?php if (!empty($b['company_logo'])): ?>
                    <div style="width: 28px; height: 28px; background: #FFFFFF; border: 1px solid #E2E8F0; border-radius: 5px; padding: 2px; display: flex; align-items: center; justify-content: center; flex-shrink: 0;">
                      <img src="<?= h($b['company_logo']) ?>" alt="Logo" style="max-height: 100%; max-width: 100%; object-fit: contain;">
                    </div>
                  <?php endif; ?>
                  <div>
                    <b><?= h($b['branch_name']) ?></b>
                    <small class="subline"><?= h($b['company_name']) ?></small>
                  </div>
                </div>
              </td>
              <td><code><?= h($b['sku']) ?></code></td>
              <td>
                <b><?= h($b['brand']) ?></b> <?= h($b['tire_size']) ?>
              </td>
              <td><?= h($b['model_pattern']) ?></td>
              <td><?= (int)$b['beginning_quantity'] ?> pcs</td>
              <td><b style="font-size: 14px;"><?= (int)$b['quantity'] ?> pcs</b></td>
              <td><b style="font-size: 14px; color: #0284C7;"><?= $asOfQty ?> pcs</b></td>
              <td>
                <?php if ((int)$b['quantity'] == 0): ?>
                  <span class="pill pill-red">Out of stock</span>
                <?php elseif ((int)$b['quantity'] <= (int)$b['reorder_level']): ?>
                  <span class="pill pill-amber">Low stock</span>
                <?php else: ?>
                  <span class="pill pill-green">In stock</span>
                <?php endif; ?>
              </td>
              <td style="text-align: center; white-space: nowrap;">
                <?php if ($hasSkuMoves): ?>
                  <button type="button" class="btn light btn-toggle-sku-movement" data-target="sku-mov-row-<?= $rowKey ?>" style="padding: 2px 8px; font-size: 11px; display: inline-flex; align-items: center; gap: 4px; border-color: #CBD5E1; color: #1E293B; background: #FFFFFF; cursor: pointer; border-radius: 4px; font-weight: 600;">
                    <span>View Movements (<?= $totalItemMoves ?>)</span>
                    <svg style="width: 11px; height: 11px; transition: transform 0.2s;" class="chev-icon" viewBox="0 0 24 24"><path fill="currentColor" d="M7.41 8.59L12 13.17l4.59-4.58L18 10l-6 6-6-6 1.41-1.41z"/></svg>
                  </button>
                <?php else: ?>
                  <span style="color: #94A3B8; font-size: 11px; font-style: italic;">No movements</span>
                <?php endif; ?>
              </td>
            </tr>

            <?php if ($hasSkuMoves): ?>
              <tr id="sku-mov-row-<?= $rowKey ?>" class="sku-movement-details-row" style="display: none; background: #F8FAFC;">
                <td colspan="9" style="padding: 16px 20px; border-bottom: 2px solid #E2E8F0;">
                  <div style="background: #FFFFFF; border: 1px solid #E2E8F0; border-radius: 8px; padding: 16px; box-shadow: 0 1px 3px rgba(0,0,0,0.05);">
                    
                    <!-- Header Banner -->
                    <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 12px; border-bottom: 1px solid #F1F5F9; padding-bottom: 8px; flex-wrap: wrap; gap: 8px;">
                      <div>
                        <h4 style="margin: 0; font-size: 13.5px; color: #0F172A; display: flex; align-items: center; gap: 6px;">
                          <svg style="width: 16px; height: 16px; fill: #4F46E5;" viewBox="0 0 24 24"><path d="M19 3H5c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h14c1.1 0 2-.9 2-2V5c0-1.1-.9-2-2-2zm-5 14H7v-2h7v2zm3-4H7v-2h10v2zm0-4H7V7h10v2z"/></svg>
                          <span>Stock Movement Audit: <b><?= h($b['brand']) ?> <?= h($b['tire_size']) ?></b> (<code><?= h($b['sku']) ?></code>)</span>
                        </h4>
                        <small style="color: #64748B; font-size: 11px;">Store: <b><?= h($b['branch_name']) ?></b> &bull; <?= h($b['company_name']) ?> &bull; Model: <?= h($b['model_pattern'] ?: 'Standard') ?></small>
                      </div>
                      <div style="display: flex; gap: 8px; align-items: center; flex-wrap: wrap;">
                        <span class="pill pill-gray" style="font-size: 11px;">Beginning: <b><?= (int)$b['beginning_quantity'] ?> pcs</b></span>
                        <span class="pill pill-blue" style="font-size: 11px;">Current: <b><?= (int)$b['quantity'] ?> pcs</b></span>
                        <span class="pill pill-green" style="font-size: 11px;">As Of <?= h($asOfDate) ?>: <b><?= $asOfQty ?> pcs</b></span>
                      </div>
                    </div>

                    <!-- Pending In-Transit Alert (if any) -->
                    <?php if (!empty($itemTransit)): ?>
                      <div style="margin-bottom: 12px; padding: 10px 14px; background: #FFFBEB; border: 1px solid #FDE68A; border-radius: 6px;">
                        <div style="font-size: 11.5px; font-weight: 700; color: #B45309; margin-bottom: 6px; display: flex; align-items: center; gap: 6px;">
                          <span class="pill pill-amber" style="padding: 1px 6px; font-size: 10px;">In-Transit</span>
                          <span>Pending Transfer Deliveries in Transit (<?= count($itemTransit) ?> active shipments)</span>
                        </div>
                        <div style="display: flex; gap: 12px; flex-wrap: wrap;">
                          <?php foreach ($itemTransit as $it): ?>
                            <div style="background: #FFFFFF; border: 1px solid #FCD34D; border-radius: 4px; padding: 6px 10px; font-size: 11px;">
                              <b><?= h($it['transfer_ref']) ?></b> &bull;
                              <?= $it['direction'] === 'OUT' ? '<span class="pill pill-amber" style="font-size: 9.5px; padding: 1px 4px;">Outgoing</span>' : '<span class="pill pill-blue" style="font-size: 9.5px; padding: 1px 4px;">Incoming</span>' ?>
                              <b><?= number_format($it['quantity']) ?> pcs</b> &bull;
                              Route: <?= h($it['from_branch_code']) ?> &rarr; <?= h($it['to_branch_code']) ?> &bull;
                              <span style="color: #64748B;"><?= $it['dispatched_at'] ? date('M d, Y', strtotime($it['dispatched_at'])) : '-' ?></span>
                            </div>
                          <?php endforeach; ?>
                        </div>
                      </div>
                    <?php endif; ?>

                    <!-- Pending Adjustments Alert (if any) -->
                    <?php if (!empty($itemPendingAdj)): ?>
                      <div style="margin-bottom: 12px; padding: 10px 14px; background: #FEF2F2; border: 1px solid #FECACA; border-radius: 6px;">
                        <div style="font-size: 11.5px; font-weight: 700; color: #B91C1C; margin-bottom: 6px; display: flex; align-items: center; gap: 6px;">
                          <span class="pill pill-red" style="padding: 1px 6px; font-size: 10px;">Pending Approval</span>
                          <span>Adjustment Requests Awaiting Review (<?= count($itemPendingAdj) ?> request)</span>
                        </div>
                        <div style="display: flex; gap: 12px; flex-wrap: wrap;">
                          <?php foreach ($itemPendingAdj as $ipa): ?>
                            <div style="background: #FFFFFF; border: 1px solid #FCA5A5; border-radius: 4px; padding: 6px 10px; font-size: 11px;">
                              <b><?= h($ipa['adjustment_no']) ?></b> &bull;
                              <span class="pill pill-<?= $ipa['adjustment_type'] === 'ADD' ? 'green' : 'red' ?>" style="font-size: 9.5px; padding: 1px 4px;"><?= h($ipa['adjustment_type']) ?> <?= number_format($ipa['quantity']) ?> pcs</span> &bull;
                              Reason: <i><?= h($ipa['reason']) ?></i> &bull;
                              <span style="color: #64748B;">Requested by <?= h($ipa['requested_by_name'] ?? 'Staff') ?></span>
                            </div>
                          <?php endforeach; ?>
                        </div>
                      </div>
                    <?php endif; ?>

                    <!-- Detailed Movement History Ledger Table -->
                    <div style="font-size: 12px; font-weight: 700; color: #1E293B; margin-bottom: 8px;">
                      Chronological Stock Movements Ledger (<?= count($itemLedger) ?> records)
                    </div>
                    <?php if (empty($itemLedger)): ?>
                      <div style="font-size: 11.5px; color: #94A3B8; font-style: italic; padding: 8px 0;">No stock movements recorded yet for this tire.</div>
                    <?php else: ?>
                      <div style="max-height: 240px; overflow-y: auto; border: 1px solid #E2E8F0; border-radius: 6px;">
                        <table style="width: 100%; font-size: 11px; border-collapse: collapse;">
                          <thead>
                            <tr style="background: #F8FAFC; border-bottom: 1px solid #E2E8F0; color: #64748B; text-align: left;">
                              <th style="padding: 6px 10px;">Date &amp; Time</th>
                              <th style="padding: 6px 10px;">Movement Type</th>
                              <th style="padding: 6px 10px;">Reference No</th>
                              <th style="padding: 6px 10px; text-align: right;">Qty</th>
                              <th style="padding: 6px 10px; text-align: center;">Balance Shift</th>
                              <th style="padding: 6px 10px;">Party / Remarks</th>
                              <th style="padding: 6px 10px;">Logged By</th>
                            </tr>
                          </thead>
                          <tbody>
                            <?php foreach ($itemLedger as $lm): 
                              $mType = $lm['movement_type'];
                              $qtyVal = (int)$lm['quantity'];
                              $isPositive = ($mType === 'IN' || $mType === 'TRANSFER_RECEIVE' || ($mType === 'ADJUSTMENT' && (int)$lm['balance_after'] >= (int)$lm['balance_before']));
                            ?>
                              <tr style="border-bottom: 1px solid #F1F5F9;">
                                <td style="padding: 6px 10px; white-space: nowrap; color: #475569;">
                                  <?= date('M d, Y h:i A', strtotime($lm['transaction_date'])) ?>
                                </td>
                                <td style="padding: 6px 10px; white-space: nowrap;">
                                  <?php if ($mType === 'IN'): ?>
                                    <span class="pill pill-green" style="font-size: 9.5px; padding: 1px 5px;">Stock IN</span>
                                  <?php elseif ($mType === 'OUT'): ?>
                                    <span class="pill pill-blue" style="font-size: 9.5px; padding: 1px 5px;">Stock OUT</span>
                                  <?php elseif ($mType === 'TRANSFER_DISPATCH'): ?>
                                    <span class="pill pill-amber" style="font-size: 9.5px; padding: 1px 5px;">Transfer OUT</span>
                                  <?php elseif ($mType === 'TRANSFER_RECEIVE'): ?>
                                    <span class="pill pill-blue" style="font-size: 9.5px; padding: 1px 5px;">Transfer IN</span>
                                  <?php elseif ($mType === 'ADJUSTMENT'): ?>
                                    <span class="pill pill-amber" style="font-size: 9.5px; padding: 1px 5px;">Adjustment</span>
                                  <?php else: ?>
                                    <span class="pill pill-gray" style="font-size: 9.5px; padding: 1px 5px;"><?= h($mType) ?></span>
                                  <?php endif; ?>
                                </td>
                                <td style="padding: 6px 10px; white-space: nowrap;">
                                  <code><?= h($lm['reference_no']) ?></code>
                                </td>
                                <td style="padding: 6px 10px; text-align: right; font-weight: 700; white-space: nowrap; color: <?= $isPositive ? '#10B981' : '#EF4444' ?>;">
                                  <?= ($isPositive ? '+' : '-') . number_format($qtyVal) ?> pcs
                                </td>
                                <td style="padding: 6px 10px; text-align: center; white-space: nowrap; font-size: 10.5px; color: #64748B;">
                                  <?= number_format((int)$lm['balance_before']) ?> &rarr; <b style="color: #0F172A;"><?= number_format((int)$lm['balance_after']) ?></b>
                                </td>
                                <td style="padding: 6px 10px; max-width: 200px;">
                                  <?php if (!empty($lm['party_name'])): ?>
                                    <span style="font-weight: 600; color: #1E293B;"><?= h($lm['party_name']) ?></span> &bull; 
                                  <?php endif; ?>
                                  <span style="color: #64748B;"><?= h($lm['remarks']) ?></span>
                                </td>
                                <td style="padding: 6px 10px; white-space: nowrap; color: #64748B;">
                                  <?= h($lm['user_name'] ?? 'System') ?>
                                </td>
                              </tr>
                            <?php endforeach; ?>
                          </tbody>
                        </table>
                      </div>
                    <?php endif; ?>

                  </div>
                </td>
              </tr>
            <?php endif; ?>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php if ($balTotalCount > 0): ?>
      <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-top:12px;font-size:12px;color:#475569;">
        <span>Showing <b><?= number_format($balOffset + 1) ?>–<?= number_format(min($balOffset + $balPerPage, $balTotalCount)) ?></b> of <b><?= number_format($balTotalCount) ?></b> balance records (Excel export includes all <?= number_format($balTotalCount) ?> records)</span>
        <?php if ($balTotalPages > 1): ?>
          <div style="display:flex;align-items:center;gap:6px;">
            <?php if ($balCurPage > 1): ?>
              <a class="btn light" style="padding:4px 10px;font-size:12px;" href="index.php?<?= h(http_build_query(array_merge($balBaseParams, ['rp' => $balCurPage - 1]))) ?>">&larr; Prev</a>
            <?php endif; ?>
            <span style="font-weight:700;color:#0F172A;">Page <?= $balCurPage ?> of <?= $balTotalPages ?></span>
            <?php if ($balCurPage < $balTotalPages): ?>
              <a class="btn light" style="padding:4px 10px;font-size:12px;" href="index.php?<?= h(http_build_query(array_merge($balBaseParams, ['rp' => $balCurPage + 1]))) ?>">Next &rarr;</a>
            <?php endif; ?>
          </div>
        <?php endif; ?>
      </div>
    <?php endif; ?>

    <script>
      (function() {
        function toggleSkuRowMovements(rowEl) {
          var targetId = rowEl.getAttribute('data-target');
          if (!targetId) return;
          var detailsRow = document.getElementById(targetId);
          if (!detailsRow) return;

          var willShow = (detailsRow.style.display === 'none' || detailsRow.style.display === '');
          detailsRow.style.display = willShow ? 'table-row' : 'none';
          rowEl.classList.toggle('is-expanded', willShow);

          var chev = rowEl.querySelector('.chev-icon');
          if (chev) {
            chev.style.transform = willShow ? 'rotate(180deg)' : 'rotate(0deg)';
          }

          var btn = rowEl.querySelector('.btn-toggle-sku-movement');
          if (btn) {
            btn.style.background = willShow ? '#EFF6FF' : '#FFFFFF';
            btn.style.borderColor = willShow ? '#3B82F6' : '#CBD5E1';
          }
        }

        document.querySelectorAll('tr.clickable-sku-row').forEach(function(row) {
          row.addEventListener('click', function(e) {
            if (e.target.closest('a')) return;
            toggleSkuRowMovements(this);
          });
        });
      })();
    </script>
  </div>

  <!-- Section 3: Pending Transfers (In Transit) Report -->
  <div class="panel">
    <div class="panel-head">
      <div>
        <h3>Pending Transfers (In Transit) Report</h3>
        <p>Stock deducted from source branch awaiting receiving store confirmation</p>
      </div>
      <a href="export.php?type=transfers&status=In+Transit" class="btn light" style="font-size: 12.5px;">
        <svg style="width: 14px; height: 14px; fill: currentColor;" viewBox="0 0 24 24"><path d="M19 9h-4V3H9v6H5l7 7 7-7zM5 18v2h14v-2H5z"/></svg>
        <span>Export Pending Transfers to Excel</span>
      </a>
    </div>

    <div class="table-wrap">
      <table>
        <thead>
          <tr>
            <th>Transfer Ref</th>
            <th>Type</th>
            <th>Origin Branch</th>
            <th>Destination Branch</th>
            <th>Tire Item</th>
            <th>Qty In Transit</th>
            <th>Dispatched Date &amp; User</th>
          </tr>
        </thead>
        <tbody>
          <?php if (!$pendingTransfersReport): ?>
            <tr>
              <td colspan="7" class="empty">No pending In-Transit transfers at this time.</td>
            </tr>
          <?php endif; ?>
          <?php foreach ($pendingTransfersReport as $pt): 
            $isInter = ($pt['from_company_id'] != $pt['to_company_id']);
          ?>
            <tr>
              <td>
                <b><?= h($pt['transfer_ref']) ?></b>
                <div><span class="pill pill-amber">In Transit</span></div>
              </td>
              <td>
                <span class="pill" style="font-size: 11px; background: <?= $isInter ? '#E0F2FE' : '#F1F5F9' ?>; color: <?= $isInter ? '#0369A1' : '#475569' ?>;">
                  <?= $isInter ? 'Intercompany' : 'Branch-to-Branch' ?>
                </span>
              </td>
              <td><b><?= h($pt['from_company_name']) ?></b> &bull; <?= h($pt['from_branch_name']) ?></td>
              <td><b style="color: #0284C7;"><?= h($pt['to_company_name']) ?></b> &bull; <?= h($pt['to_branch_name']) ?></td>
              <td>
                <b><?= h($pt['brand']) ?> <?= h($pt['tire_size']) ?></b>
                <small class="subline"><?= h($pt['model_pattern']) ?> (<code><?= h($pt['sku']) ?></code>)</small>
              </td>
              <td><b><?= (int)$pt['item_qty'] ?> pcs</b></td>
              <td>
                <?= h(date('M d, Y h:i A', strtotime($pt['dispatched_at']))) ?>
                <small class="subline">By: <?= h($pt['dispatched_user'] ?? '—') ?></small>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>

<?php
elseif ($page === 'branches' && $isAdmin):
    $editBranch = null;
    if (isset($_GET['edit'])) {
        $stEB = $pdo->prepare('SELECT * FROM branches WHERE id = ?');
        $stEB->execute([(int)$_GET['edit']]);
        $editBranch = $stEB->fetch();
    }

    $compList = $pdo->query('SELECT id, code, name, logo, subscription_plan, max_branches, max_users FROM companies ORDER BY name')->fetchAll();
    $branchDetails = $pdo->query('
        SELECT b.*, c.name AS company_name, c.code AS company_code, c.logo AS company_logo,
               (SELECT COUNT(*) FROM users u WHERE u.branch_id = b.id) AS user_count,
               (SELECT COALESCE(SUM(bi.quantity), 0) FROM branch_inventory bi WHERE bi.branch_id = b.id) AS total_tires
        FROM branches b
        JOIN companies c ON c.id = b.company_id
        ORDER BY c.name, b.name
    ')->fetchAll();

    $tenantPlan = get_active_company_plan();
    $isSuper = is_superadmin();

    // Calculate active company usage for the top overview
    $currCompId = (int)($tenantPlan['company_id'] ?? 0);
    $compBrCount = 0;
    $compUsrCount = 0;
    if ($currCompId > 0) {
        $stBrCount = $pdo->prepare('SELECT COUNT(*) FROM branches WHERE company_id = ?');
        $stBrCount->execute([$currCompId]);
        $compBrCount = (int)$stBrCount->fetchColumn();

        $stUsrCount = $pdo->prepare('SELECT COUNT(*) FROM users WHERE company_id = ? AND status = "Active"');
        $stUsrCount->execute([$currCompId]);
        $compUsrCount = (int)$stUsrCount->fetchColumn();
    }
    $maxBrAllowed = (int)($tenantPlan['max_branches'] ?? 1);
    $maxUsrAllowed = (int)($tenantPlan['max_users'] ?? 2);
?>

  <!-- Company Branch Quota Banner -->
  <div class="panel" style="margin-bottom: 20px; background: #FFFFFF; border-left: 4px solid #0284C7; padding: 14px 20px;">
    <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px;">
      <div>
        <div style="display: flex; align-items: center; gap: 8px;">
          <h3 style="font-size: 16px; margin: 0; color: #0B132B;">Store Locations &amp; Branches</h3>
          <?php if ($isSuper): ?>
            <span class="pill" style="font-size: 10px; background: rgba(197, 160, 89, 0.18); color: #C5A059; border: 1px solid rgba(197, 160, 89, 0.4); font-weight: 800;">
              👑 SYSTEM OWNER
            </span>
          <?php else: ?>
            <span class="pill" style="font-size: 10px; background: #F1F5F9; color: #334155; font-weight: 700;">
              <?= h($tenantPlan['plan_title']) ?>
            </span>
          <?php endif; ?>
        </div>
        <p style="color: #64748B; font-size: 11.5px; margin: 3px 0 0;">
          Manage physical store locations, hub addresses, and branch stock allocation.
        </p>
      </div>
      
      <div style="display: flex; align-items: center; gap: 16px;">
        <?php if ($isSuper): ?>
          <a href="index.php?page=developer" class="btn" style="background: #C5A059; color: #0B132B; font-weight: 800; font-size: 11.5px; padding: 6px 14px;">
            🛡️ Open Owner License Console &rarr;
          </a>
        <?php else: ?>
          <div style="font-size: 11.5px; color: #334155; background: #F8FAFC; border: 1px solid #E2E8F0; padding: 6px 12px; border-radius: 8px;">
            Branch Capacity: <b><?= $compBrCount ?> / <?= $maxBrAllowed >= 999 ? 'Unlimited' : $maxBrAllowed ?></b> Stores Used
          </div>
        <?php endif; ?>
      </div>
    </div>
  </div>

  <div class="two-col">
    <!-- Branch Form -->
    <div class="panel">
      <div class="panel-head">
        <div>
          <h3><?= $editBranch ? 'Edit Branch Store' : 'Add / Configure Branch Store' ?></h3>
          <p>Assign stores to Sun Maru, Marpe, or CMR8</p>
        </div>
      </div>

      <form method="post" class="form-grid">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="save_branch">
        <input type="hidden" name="id" value="<?= h($editBranch['id'] ?? '') ?>">

        <label class="span-2">
          Company *
          <select name="company_id" required>
            <option value="">-- Select Company --</option>
            <?php foreach ($compList as $c): ?>
              <option value="<?= $c['id'] ?>" <?= (($editBranch['company_id'] ?? '') == $c['id']) ? 'selected' : '' ?>>
                <?= h($c['name']) ?> (<?= h($c['code']) ?>)
              </option>
            <?php endforeach; ?>
          </select>
        </label>

        <label>
          Branch Code *
          <input name="code" required value="<?= h($editBranch['code'] ?? '') ?>" placeholder="e.g. SM-BR3 / MP-VAL">
        </label>

        <label>
          Branch Store Name *
          <input name="name" required value="<?= h($editBranch['name'] ?? '') ?>" placeholder="e.g. SUN MARU MAIN STA. CRUZ">
        </label>

        <label class="span-2">
          Store Address
          <input name="address" value="<?= h($editBranch['address'] ?? '') ?>" placeholder="Physical street address / city">
        </label>

        <label class="span-2">
          Contact Phone Number
          <input name="phone" value="<?= h($editBranch['phone'] ?? '') ?>" placeholder="e.g. 0917-123-4567">
        </label>

        <div class="span-2 form-actions">
          <button type="submit" class="btn primary"><?= $editBranch ? 'Update Branch Store' : 'Save Branch Store' ?></button>
          <?php if ($editBranch): ?>
            <a href="index.php?page=branches" class="btn light">Cancel</a>
          <?php endif; ?>
        </div>
      </form>
    </div>

    <!-- Branches List -->
    <div class="panel">
      <div class="panel-head">
        <div>
          <h3>Configured Branches &amp; Stores</h3>
          <p>Independent inventory per location</p>
        </div>
      </div>

      <div class="table-wrap">
        <table>
          <thead>
            <tr>
              <th>Company &amp; Branch</th>
              <th>Code</th>
              <th>Contact Info</th>
              <th>Tire Stock</th>
              <th>Staff</th>
              <th>Action</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($branchDetails as $bd): ?>
              <tr>
                <td>
                  <div style="display: flex; align-items: center; gap: 10px;">
                    <?php if (!empty($bd['company_logo'])): ?>
                      <div style="width: 34px; height: 34px; background: #FFFFFF; border: 1px solid #E2E8F0; border-radius: 6px; padding: 3px; display: flex; align-items: center; justify-content: center; flex-shrink: 0;">
                        <img src="<?= h($bd['company_logo']) ?>" alt="Logo" style="max-height: 100%; max-width: 100%; object-fit: contain;">
                      </div>
                    <?php endif; ?>
                    <div>
                      <b><?= h($bd['name']) ?></b>
                      <small class="subline"><?= h($bd['company_name']) ?></small>
                    </div>
                  </div>
                </td>
                <td><code><?= h($bd['code']) ?></code></td>
                <td>
                  <?= h($bd['phone'] ?: '—') ?>
                  <small class="subline"><?= h($bd['address'] ?: '') ?></small>
                </td>
                <td><b><?= number_format($bd['total_tires']) ?> pcs</b></td>
                <td><?= (int)$bd['user_count'] ?> staff</td>
                <td>
                  <div class="actions">
                    <a href="index.php?page=branches&edit=<?= $bd['id'] ?>">Edit</a>
                  </div>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>

<?php
elseif ($page === 'developer'): 
    // Strict Developer / Owner Authorization Gate
    if (!is_superadmin()) {
        http_response_code(403);
        flash('Access Denied: The Developer / Owner License Console is restricted.');
        header('Location: index.php');
        exit;
    }

    $editCompany = null;
    if (isset($_GET['edit_company'])) {
        $stEC = $pdo->prepare('SELECT * FROM companies WHERE id = ?');
        $stEC->execute([(int)$_GET['edit_company']]);
        $editCompany = $stEC->fetch();
    }

    // Comprehensive Developer Query across all tenants
    $allTenants = $pdo->query('
        SELECT c.*,
               (SELECT COUNT(*) FROM branches b WHERE b.company_id = c.id) AS branch_count,
               (SELECT COUNT(*) FROM users u WHERE u.company_id = c.id AND u.status = "Active") AS active_users_count,
               (SELECT COUNT(*) FROM users u WHERE u.company_id = c.id) AS total_users_count,
               (SELECT COALESCE(SUM(bi.quantity), 0) FROM branch_inventory bi JOIN branches b ON b.id = bi.branch_id WHERE b.company_id = c.id) AS total_inventory_tires,
               (SELECT COUNT(*) FROM movements m JOIN branches b ON b.id = m.branch_id WHERE b.company_id = c.id) AS total_transactions
        FROM companies c
        ORDER BY c.name
    ')->fetchAll();

    // Summary statistics for developer
    $totalCompanies = count($allTenants);
    $totalBranches = 0;
    $totalUsers = 0;
    $totalStock = 0;
    $planCounts = ['Basic' => 0, 'Premium' => 0, 'Custom' => 0];
    $statusCounts = ['Active' => 0, 'Suspended' => 0, 'Trial' => 0, 'Expired' => 0];

    foreach ($allTenants as $t) {
        $totalBranches += (int)$t['branch_count'];
        $totalUsers += (int)$t['active_users_count'];
        $totalStock += (int)$t['total_inventory_tires'];
        $p = $t['subscription_plan'] ?? 'Premium';
        if (isset($planCounts[$p])) $planCounts[$p]++;
        $st = $t['plan_status'] ?? 'Active';
        if (isset($statusCounts[$st])) $statusCounts[$st]++;
    }
?>

  <div style="max-width: 1320px; margin: 0 auto;">

    <!-- Executive Developer Topbar Banner -->
    <div style="background: linear-gradient(135deg, #0B132B 0%, #152238 100%); color: #FFFFFF; padding: 22px 28px; border-radius: 14px; margin-bottom: 22px; border-bottom: 4px solid #C5A059; box-shadow: 0 4px 18px rgba(11, 19, 43, 0.15); display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 16px;">
      <div>
        <div style="display: inline-flex; align-items: center; gap: 6px; background: rgba(197, 160, 89, 0.18); border: 1px solid rgba(197, 160, 89, 0.4); color: #C5A059; padding: 2px 10px; border-radius: 20px; font-size: 10px; font-weight: 800; text-transform: uppercase; letter-spacing: 1px; margin-bottom: 6px;">
          👑 SYSTEM OWNER &amp; SOFTWARE DEVELOPER
        </div>
        <h1 style="font-size: 22px; font-weight: 800; margin: 0 0 4px; color: #FFFFFF; font-family: var(--font-heading);">
          Company Licensing &amp; Subscription Control Center
        </h1>
        <p style="color: #94A3B8; font-size: 12.5px; margin: 0;">
          Direct controls for the software owner: Manage client subscriptions, enforce store &amp; user limits, toggle features, or pause accounts.
        </p>
      </div>

      <div style="display: flex; gap: 10px; align-items: center; flex-wrap: wrap;">
        <a href="index.php?page=developer&new_company=1#comp-license-form" class="btn primary" style="background: #C5A059; color: #0B132B; font-weight: 800; font-size: 12px; border: none; padding: 9px 18px; display: inline-flex; align-items: center; gap: 6px;">
          <span>+ Onboard New Client Company</span>
        </a>
        <a href="subscription_plans.html" target="_blank" class="btn light" style="background: rgba(255,255,255,0.08); color: #FFFFFF; border-color: rgba(255,255,255,0.2); font-size: 12px; padding: 9px 16px;">
          📄 Plan Specs Explorer &nearr;
        </a>
      </div>
    </div>

    <!-- Platform KPI Overview Cards -->
    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(210px, 1fr)); gap: 14px; margin-bottom: 22px;">
      
      <div class="panel" style="margin-bottom: 0; padding: 16px;">
        <div style="font-size: 11px; font-weight: 800; color: #64748B; text-transform: uppercase; letter-spacing: 0.5px;">Active Companies</div>
        <div style="font-size: 26px; font-weight: 800; color: #0B132B; margin: 4px 0;"><?= $totalCompanies ?></div>
        <div style="font-size: 11px; color: #059669; font-weight: 600;"><?= $statusCounts['Active'] ?> Active &bull; <?= $statusCounts['Suspended'] ?> Suspended</div>
      </div>

      <div class="panel" style="margin-bottom: 0; padding: 16px;">
        <div style="font-size: 11px; font-weight: 800; color: #64748B; text-transform: uppercase; letter-spacing: 0.5px;">Subscription Plans</div>
        <div style="display: flex; gap: 8px; align-items: baseline; margin: 4px 0;">
          <span style="font-size: 18px; font-weight: 800; color: #475569;"><?= $planCounts['Basic'] ?> <small style="font-size: 10.5px;">Basic</small></span>
          <span style="color: #CBD5E1;">&bull;</span>
          <span style="font-size: 18px; font-weight: 800; color: #D97706;"><?= $planCounts['Premium'] ?> <small style="font-size: 10.5px;">Prem</small></span>
          <span style="color: #CBD5E1;">&bull;</span>
          <span style="font-size: 18px; font-weight: 800; color: #7C3AED;"><?= $planCounts['Custom'] ?> <small style="font-size: 10.5px;">Cust</small></span>
        </div>
        <div style="font-size: 11px; color: #64748B;">Commercial tier allocation</div>
      </div>

      <div class="panel" style="margin-bottom: 0; padding: 16px;">
        <div style="font-size: 11px; font-weight: 800; color: #64748B; text-transform: uppercase; letter-spacing: 0.5px;">Connected Stores</div>
        <div style="font-size: 26px; font-weight: 800; color: #0284C7; margin: 4px 0;"><?= $totalBranches ?></div>
        <div style="font-size: 11px; color: #64748B;">Physical store locations active</div>
      </div>

      <div class="panel" style="margin-bottom: 0; padding: 16px;">
        <div style="font-size: 11px; font-weight: 800; color: #64748B; text-transform: uppercase; letter-spacing: 0.5px;">Licensed Staff Seats</div>
        <div style="font-size: 26px; font-weight: 800; color: #0B132B; margin: 4px 0;"><?= $totalUsers ?></div>
        <div style="font-size: 11px; color: #64748B;">Company admins &amp; store clerks</div>
      </div>

      <div class="panel" style="margin-bottom: 0; padding: 16px;">
        <div style="font-size: 11px; font-weight: 800; color: #64748B; text-transform: uppercase; letter-spacing: 0.5px;">Total Tires Tracked</div>
        <div style="font-size: 26px; font-weight: 800; color: #C5A059; margin: 4px 0;"><?= number_format($totalStock) ?></div>
        <div style="font-size: 11px; color: #64748B;">Live pieces across all inventories</div>
      </div>

    </div>

    <!-- What You Can Control as Owner (Quick Reference Guide) -->
    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap: 14px; margin-bottom: 22px;">
      <div style="background: #FFFFFF; border: 1px solid #E2E8F0; border-radius: 10px; padding: 14px 16px;">
        <div style="display: flex; align-items: center; gap: 8px; margin-bottom: 4px;">
          <span style="font-size: 16px;">📦</span>
          <b style="font-size: 13px; color: #0B132B;">1. Plan Tier &amp; Limits</b>
        </div>
        <p style="font-size: 11.5px; color: #64748B; margin: 0; line-height: 1.4;">
          Assign <b>Basic</b> (1 store, 2 staff), <b>Premium</b> (5 stores, 10 staff), or <b>Custom</b>. Limits automatically block clients from exceeding what they paid for.
        </p>
      </div>

      <div style="background: #FFFFFF; border: 1px solid #E2E8F0; border-radius: 10px; padding: 14px 16px;">
        <div style="display: flex; align-items: center; gap: 8px; margin-bottom: 4px;">
          <span style="font-size: 16px;">🛑</span>
          <b style="font-size: 13px; color: #0B132B;">2. Instant Kill-Switch</b>
        </div>
        <p style="font-size: 11.5px; color: #64748B; margin: 0; line-height: 1.4;">
          Late on their subscription invoice? Hit <b>Pause Account</b> with 1 click to suspend their access until payment is settled.
        </p>
      </div>

      <div style="background: #FFFFFF; border: 1px solid #E2E8F0; border-radius: 10px; padding: 14px 16px;">
        <div style="display: flex; align-items: center; gap: 8px; margin-bottom: 4px;">
          <span style="font-size: 16px;">🧩</span>
          <b style="font-size: 13px; color: #0B132B;">3. Modular Add-On Toggles</b>
        </div>
        <p style="font-size: 11.5px; color: #64748B; margin: 0; line-height: 1.4;">
          Turn ON or OFF premium add-ons for any client: <b>AI Demand Forecast</b>, <b>Android APK Scanner</b>, and <b>Inter-Branch Transfers</b>.
        </p>
      </div>
    </div>

    <!-- Company License Control Center -->
    <div class="panel" style="margin-bottom: 24px;">
      <div class="panel-head">
        <div>
          <h3 style="font-size: 17px; margin: 0 0 2px;">Client Companies &amp; Active Subscriptions</h3>
          <p style="color: #64748B; font-size: 12px; margin: 0;">Manage each client's subscription tier, store capacity, staff seats, and feature access.</p>
        </div>
      </div>

      <div class="table-wrap">
        <table>
          <thead>
            <tr>
              <th style="width: 22%;">Company Client</th>
              <th style="width: 14%;">Subscription Plan</th>
              <th style="width: 10%;">Status</th>
              <th style="width: 12%;">Store Quota</th>
              <th style="width: 12%;">Staff Quota</th>
              <th style="width: 14%;">Enabled Modules</th>
              <th style="width: 16%;">Owner Controls</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($allTenants as $tenant): 
              $tPlan = $tenant['subscription_plan'] ?? 'Premium';
              $tStatus = $tenant['plan_status'] ?? 'Active';
              $tMaxBr = (int)($tenant['max_branches'] ?? ($tPlan === 'Basic' ? 1 : ($tPlan === 'Premium' ? 5 : 999)));
              $tMaxUsr = (int)($tenant['max_users'] ?? ($tPlan === 'Basic' ? 2 : ($tPlan === 'Premium' ? 10 : 999)));
              $tBrCount = (int)$tenant['branch_count'];
              $tUsrCount = (int)$tenant['active_users_count'];
              $tAi = ($tPlan !== 'Basic') && !empty($tenant['ai_enabled']);
              $tApk = ($tPlan !== 'Basic') && !empty($tenant['apk_enabled']);
              $tTransfers = ($tPlan !== 'Basic');
            ?>
              <tr style="<?= ($editCompany && $editCompany['id'] == $tenant['id']) ? 'background: #FFFDF8; border-left: 3px solid #C5A059;' : '' ?>">
                <td>
                  <div style="display: flex; align-items: center; gap: 10px;">
                    <?php if (!empty($tenant['logo'])): ?>
                      <div style="width: 34px; height: 34px; background: #FFFFFF; border: 1px solid #E2E8F0; border-radius: 6px; padding: 2px; display: flex; align-items: center; justify-content: center;">
                        <img src="<?= h($tenant['logo']) ?>" alt="Logo" style="max-height: 100%; max-width: 100%; object-fit: contain;">
                      </div>
                    <?php endif; ?>
                    <div>
                      <b style="font-size: 13px; color: #0B132B;"><?= h($tenant['name']) ?></b>
                      <small class="subline">Code: <code><?= h($tenant['code']) ?></code> &bull; <?= (int)$tenant['total_inventory_tires'] ?> tires</small>
                    </div>
                  </div>
                </td>

                <td>
                  <?php if ($tPlan === 'Basic'): ?>
                    <span class="pill" style="background: #F1F5F9; color: #475569; font-weight: 800; font-size: 10.5px;">🥉 Basic Plan</span>
                  <?php elseif ($tPlan === 'Premium'): ?>
                    <span class="pill pill-amber" style="background: #FEF3C7; color: #92400E; font-weight: 800; font-size: 10.5px; border: 1px solid #FDE68A;">🥈 Premium Plan ★</span>
                  <?php else: ?>
                    <span class="pill pill-purple" style="background: #FAF5FF; color: #6B21A8; font-weight: 800; font-size: 10.5px; border: 1px solid #E9D5FF;">🥇 Custom Enterprise</span>
                  <?php endif; ?>
                </td>

                <td>
                  <?php if ($tStatus === 'Active'): ?>
                    <span class="pill pill-green">✓ Active</span>
                  <?php elseif ($tStatus === 'Trial'): ?>
                    <span class="pill pill-blue">Trial</span>
                  <?php elseif ($tStatus === 'Suspended'): ?>
                    <span class="pill pill-red" style="background: #FEE2E2; color: #991B1B; font-weight: 800;">⏸️ Suspended</span>
                  <?php else: ?>
                    <span class="pill" style="background: #E2E8F0; color: #64748B;">Expired</span>
                  <?php endif; ?>
                </td>

                <td>
                  <span style="font-weight: 700; color: <?= $tBrCount >= $tMaxBr ? '#DC2626' : '#0B132B' ?>;">
                    <?= $tBrCount ?> / <?= $tMaxBr >= 999 ? '∞' : $tMaxBr ?>
                  </span>
                  <small class="subline">stores used</small>
                </td>

                <td>
                  <span style="font-weight: 700; color: <?= $tUsrCount >= $tMaxUsr ? '#DC2626' : '#0B132B' ?>;">
                    <?= $tUsrCount ?> / <?= $tMaxUsr >= 999 ? '∞' : $tMaxUsr ?>
                  </span>
                  <small class="subline">seats used</small>
                </td>

                <td>
                  <div style="font-size: 11px; line-height: 1.5;">
                    <span style="color: <?= $tTransfers ? '#059669' : '#94A3B8' ?>;"><?= $tTransfers ? '✓' : '✕' ?> Transfers</span><br>
                    <span style="color: <?= $tAi ? '#059669' : '#94A3B8' ?>;"><?= $tAi ? '✓' : '✕' ?> AI Advisor</span> &bull;
                    <span style="color: <?= $tApk ? '#059669' : '#94A3B8' ?>;"><?= $tApk ? '✓' : '✕' ?> APK</span>
                  </div>
                </td>

                <td>
                  <div style="display: flex; gap: 6px; align-items: center; flex-wrap: wrap;">
                    <!-- Edit Plan & Limits Button -->
                    <a href="index.php?page=developer&edit_company=<?= $tenant['id'] ?>#comp-license-form" class="btn light" style="padding: 4px 8px; font-size: 11px; font-weight: 700; color: #0284C7;" title="Change Plan, Limits or Modules">
                      ⚙️ Manage
                    </a>

                    <!-- 1-Click Kill-Switch (Pause / Reactivate) -->
                    <form method="post" style="display: inline;">
                      <?= csrf_field() ?>
                      <input type="hidden" name="action" value="toggle_company_status">
                      <input type="hidden" name="company_id" value="<?= $tenant['id'] ?>">
                      <input type="hidden" name="new_status" value="<?= $tStatus === 'Active' ? 'Suspended' : 'Active' ?>">
                      <button type="submit" class="btn light" style="padding: 4px 8px; font-size: 11px; font-weight: 700; color: <?= $tStatus === 'Active' ? '#DC2626' : '#059669' ?>;" title="<?= $tStatus === 'Active' ? 'Suspend account for unpaid bill' : 'Reactivate client account' ?>">
                        <?= $tStatus === 'Active' ? '⏸️ Pause' : '▶️ Resume' ?>
                      </button>
                    </form>

                    <!-- 1-Click Inspect (Jump to Company Scope) -->
                    <a href="index.php?page=dashboard&switch_filter=1&scope_val=company_<?= $tenant['id'] ?>" class="btn light" style="padding: 4px 8px; font-size: 11px; font-weight: 700; color: #475569;" title="View this client's inventory dashboard">
                      👁️ Inspect
                    </a>
                  </div>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>

    <!-- Edit / Create License Form Panel -->
    <?php if ($editCompany || isset($_GET['new_company'])): ?>
      <div id="comp-license-form" class="panel" style="border-left: 4px solid #C5A059;">
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 16px; border-bottom: 1px solid #E2E8F0; padding-bottom: 12px;">
          <div>
            <span class="eyebrow" style="color: #C5A059; font-weight: 800; font-size: 11px;">OWNER CONFIGURATION</span>
            <h3 style="font-size: 18px; margin: 2px 0 0; color: #0B132B;">
              <?= $editCompany ? 'Modify License &amp; Limits: '.h($editCompany['name']) : 'Onboard &amp; License New Company Client' ?>
            </h3>
          </div>
          <a href="index.php?page=developer" class="btn light" style="font-size: 11.5px;">Close Editor ✕</a>
        </div>

        <form method="post" class="form-grid">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="save_company">
          <input type="hidden" name="from_developer_page" value="1">
          <input type="hidden" name="id" value="<?= h($editCompany['id'] ?? '') ?>">

          <label>
            Company Code *
            <input name="code" required value="<?= h($editCompany['code'] ?? '') ?>" placeholder="e.g. SUNMARU / MARPE / CMR8">
          </label>

          <label>
            Company Name *
            <input name="name" required value="<?= h($editCompany['name'] ?? '') ?>" placeholder="e.g. Sun Maru Tire Trading & Services">
          </label>

          <label class="span-2">
            Company Business Description
            <input name="description" value="<?= h($editCompany['description'] ?? '') ?>" placeholder="Brief description or industry">
          </label>

          <!-- Plan Tier Dropdown -->
          <label>
            Subscription Plan Tier *
            <select name="subscription_plan" id="planSelect" onchange="autoFillTierDefaults()" style="font-weight: 700;">
              <option value="Basic" <?= (($editCompany['subscription_plan'] ?? '') === 'Basic') ? 'selected' : '' ?>>🥉 Basic Plan (1 Store &bull; 2 Staff Seats)</option>
              <option value="Premium" <?= (($editCompany['subscription_plan'] ?? 'Premium') === 'Premium') ? 'selected' : '' ?>>🥈 Premium Plan (Up to 5 Stores &bull; 10 Staff &bull; AI &bull; APK)</option>
              <option value="Custom" <?= (($editCompany['subscription_plan'] ?? '') === 'Custom') ? 'selected' : '' ?>>🥇 Custom Enterprise (Unlimited Stores &amp; Staff &bull; All Modules)</option>
            </select>
          </label>

          <!-- Status Dropdown -->
          <label>
            Account Billing Status *
            <select name="plan_status">
              <option value="Active" <?= (($editCompany['plan_status'] ?? 'Active') === 'Active') ? 'selected' : '' ?>>Active (Can Sign In &bull; Operations Enabled)</option>
              <option value="Trial" <?= (($editCompany['plan_status'] ?? '') === 'Trial') ? 'selected' : '' ?>>Trial (Time Limited)</option>
              <option value="Suspended" <?= (($editCompany['plan_status'] ?? '') === 'Suspended') ? 'selected' : '' ?>>Suspended (Access Frozen for Unpaid Bill)</option>
              <option value="Expired" <?= (($editCompany['plan_status'] ?? '') === 'Expired') ? 'selected' : '' ?>>Expired</option>
            </select>
          </label>

          <!-- Quota Limits -->
          <label>
            Store Branches Limit
            <input type="number" id="maxBranchesInput" name="max_branches" min="1" max="999" value="<?= h($editCompany['max_branches'] ?? 5) ?>">
            <small style="color: #64748B;">Standard: Basic = 1 store, Premium = 5 stores, Custom = 999</small>
          </label>

          <label>
            Staff User Seats Limit
            <input type="number" id="maxUsersInput" name="max_users" min="1" max="999" value="<?= h($editCompany['max_users'] ?? 10) ?>">
            <small style="color: #64748B;">Standard: Basic = 2 staff, Premium = 10 staff, Custom = 999</small>
          </label>

          <!-- Module Permissions -->
          <div class="span-2" style="background: #F8FAFC; padding: 14px 16px; border-radius: 8px; border: 1px solid #E2E8F0; display: flex; gap: 24px; align-items: center; flex-wrap: wrap;">
            <span style="font-size: 11px; font-weight: 800; color: #475569; text-transform: uppercase;">Modular Feature Toggles:</span>
            <label style="display: inline-flex; align-items: center; gap: 6px; font-size: 12.5px; cursor: pointer;">
              <input type="checkbox" id="chkAiAdvisor" name="ai_enabled" value="1" <?= (!isset($editCompany) || !empty($editCompany['ai_enabled'])) ? 'checked' : '' ?>>
              <span>AI Predictive Tire Advisor</span>
            </label>
            <label style="display: inline-flex; align-items: center; gap: 6px; font-size: 12.5px; cursor: pointer;">
              <input type="checkbox" id="chkApk" name="apk_enabled" value="1" <?= (!isset($editCompany) || !empty($editCompany['apk_enabled'])) ? 'checked' : '' ?>>
              <span>Standalone Mobile Android App (.APK)</span>
            </label>
          </div>

          <!-- Expiry Date & Notes -->
          <label>
            Subscription Expiration / Renewal Date
            <input type="date" name="subscription_expires_at" value="<?= h($editCompany['subscription_expires_at'] ?? '') ?>">
            <small style="color: #64748B;">Leave blank for continuous / recurring billing</small>
          </label>

          <label>
            Billing / Invoicing Notes (Private to Owner)
            <input name="license_notes" value="<?= h($editCompany['license_notes'] ?? '') ?>" placeholder="e.g. Paid Maya Ref #49102, Annual contract expires Dec 2026">
          </label>

          <div class="span-2 form-actions">
            <button type="submit" class="btn primary" style="background: #C5A059; color: #0B132B; font-weight: 800;">
              <?= $editCompany ? 'Save License &amp; Limits' : 'Onboard &amp; Activate Company' ?>
            </button>
            <a href="index.php?page=developer" class="btn light">Cancel</a>
          </div>
        </form>

        <script>
          function autoFillTierDefaults() {
            var p = document.getElementById('planSelect').value;
            var mb = document.getElementById('maxBranchesInput');
            var mu = document.getElementById('maxUsersInput');
            var ai = document.getElementById('chkAiAdvisor');
            var apk = document.getElementById('chkApk');

            if (p === 'Basic') {
              mb.value = 1;
              mu.value = 2;
              ai.checked = false;
              apk.checked = false;
            } else if (p === 'Premium') {
              mb.value = 5;
              mu.value = 10;
              ai.checked = true;
              apk.checked = true;
            } else if (p === 'Custom') {
              mb.value = 999;
              mu.value = 999;
              ai.checked = true;
              apk.checked = true;
            }
          }
        </script>
      </div>
    <?php endif; ?>

  </div>

<?php
elseif ($page === 'users' && $isAdmin):
    $editUser = null;
    if (isset($_GET['edit'])) {
        $stEU = $pdo->prepare("SELECT * FROM users WHERE id = ? AND LOWER(username) NOT IN ('kmc_admin', 'admin') AND name NOT LIKE '%KM Castillo%'");
        $stEU->execute([(int)$_GET['edit']]);
        $editUser = $stEU->fetch();
    }

    $preselectCompanyId = isset($_GET['company_id']) ? (int)$_GET['company_id'] : (int)($editUser['company_id'] ?? 0);
    $filterCompanyTab = isset($_GET['tab_company']) ? trim($_GET['tab_company']) : 'all';
    $userSearch = trim($_GET['uq'] ?? '');

    $companiesForUsers = $pdo->query('SELECT id, code, name, logo FROM companies ORDER BY id')->fetchAll();
    $branchesList = $pdo->query('SELECT b.id, b.company_id, b.code, b.name, c.name AS company_name, c.logo AS company_logo FROM branches b JOIN companies c ON c.id = b.company_id ORDER BY c.id, b.name')->fetchAll();

    $users = $pdo->query("
        SELECT u.*, 
               b.name AS branch_name, b.code AS branch_code,
               c.name AS company_name, c.code AS company_code, c.logo AS company_logo,
               (SELECT COUNT(*) FROM movements m WHERE m.created_by = u.id) AS tx_count
        FROM users u
        LEFT JOIN branches b ON b.id = u.branch_id
        LEFT JOIN companies c ON c.id = u.company_id
        WHERE LOWER(u.username) NOT IN ('kmc_admin', 'admin')
          AND u.name NOT LIKE '%KM Castillo%'
        ORDER BY FIELD(u.role, 'Admin', 'Staff'), c.id ASC, u.name ASC
    ")->fetchAll();

    // Calculate counts per company
    $compUserCounts = [];
    $adminCount = 0;
    foreach ($companiesForUsers as $cfu) {
        $compUserCounts[(int)$cfu['id']] = 0;
    }
    foreach ($users as $usr) {
        if ($usr['role'] === 'Admin') {
            $adminCount++;
        } elseif (!empty($usr['company_id']) && isset($compUserCounts[(int)$usr['company_id']])) {
            $compUserCounts[(int)$usr['company_id']]++;
        }
    }

    // Current form state for Edit vs Create
    $curAccessType = $editUser
        ? ($editUser['access_type'] ?? ($editUser['role'] === 'Admin' ? 'Company_Admin' : 'Full_Access'))
        : 'Full_Access';
    $curPerms = parse_user_permissions(
        $editUser['permissions'] ?? null,
        $editUser['role'] ?? 'Staff',
        $curAccessType
    );
    $curStatus = $editUser['status'] ?? 'Active';
    $curBranchId = (int)($editUser['branch_id'] ?? 0);
    $isEditingAdmin = ($editUser && ($editUser['role'] ?? '') === 'Admin');
    if ($isEditingAdmin) {
        $preselectCompanyId = (int)($editUser['company_id'] ?? 0); // 0 = All 3 Companies
    } elseif (!$preselectCompanyId && !empty($companiesForUsers)) {
        $preselectCompanyId = (int)$companiesForUsers[0]['id'];
    }
?>
  <style>
    .qb-company-bar {
      display: grid;
      grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
      gap: 12px;
      margin-bottom: 20px;
    }
    .qb-comp-card {
      background: #FFFFFF;
      border: 1.5px solid #E2E8F0;
      border-radius: 12px;
      padding: 14px 16px;
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 12px;
      cursor: pointer;
      transition: all 0.18s ease;
      text-decoration: none;
      color: inherit;
    }
    .qb-comp-card:hover {
      border-color: #C5A059;
      transform: translateY(-1px);
      box-shadow: 0 6px 16px rgba(11, 19, 43, 0.06);
    }
    .qb-comp-card.active {
      border-color: #0B132B;
      background: #F8FAFC;
      box-shadow: 0 0 0 2px rgba(11, 19, 43, 0.12);
    }
    .qb-step-badge {
      display: inline-flex;
      align-items: center;
      justify-content: center;
      width: 22px;
      height: 22px;
      border-radius: 50%;
      background: #0B132B;
      color: #C5A059;
      font-size: 11.5px;
      font-weight: 800;
      margin-right: 7px;
    }
    .qb-step-title {
      font-size: 13px;
      font-weight: 700;
      color: #0B132B;
      text-transform: uppercase;
      letter-spacing: 0.03em;
      margin-bottom: 10px;
      display: flex;
      align-items: center;
    }
    .qb-role-grid {
      display: grid;
      grid-template-columns: repeat(3, 1fr);
      gap: 10px;
    }
    @media (max-width: 640px) {
      .qb-role-grid {
        grid-template-columns: 1fr;
      }
    }
    .qb-role-option {
      border: 1.5px solid #E2E8F0;
      border-radius: 10px;
      padding: 11px 13px;
      cursor: pointer;
      background: #FFFFFF;
      transition: all 0.15s ease;
      display: flex;
      align-items: flex-start;
      gap: 10px;
    }
    .qb-role-option:hover {
      border-color: #94A3B8;
    }
    .qb-role-option.selected {
      border-color: #0B132B;
      background: #F8FAFC;
      box-shadow: 0 0 0 1px #0B132B;
    }
    .qb-role-option input[type="radio"] {
      width: 16px;
      height: 16px;
      margin-top: 2px;
      accent-color: #0B132B;
      flex-shrink: 0;
    }
    .qb-comp-pick-grid {
      display: grid;
      grid-template-columns: repeat(3, 1fr);
      gap: 10px;
      margin-bottom: 12px;
    }
    @media (max-width: 640px) {
      .qb-comp-pick-grid {
        grid-template-columns: 1fr;
      }
    }
    .qb-comp-pick {
      border: 1.5px solid #E2E8F0;
      border-radius: 10px;
      padding: 10px;
      text-align: center;
      cursor: pointer;
      background: #FFFFFF;
      transition: all 0.15s ease;
    }
    .qb-comp-pick:hover {
      border-color: #94A3B8;
    }
    .qb-comp-pick.selected {
      border-color: #C5A059;
      background: #FFFBEB;
      box-shadow: 0 0 0 1.5px #C5A059;
    }
    .qb-perm-grid {
      display: grid;
      grid-template-columns: repeat(2, 1fr);
      gap: 8px;
      background: #F8FAFC;
      border: 1px solid #E2E8F0;
      border-radius: 10px;
      padding: 12px;
    }
    @media (max-width: 640px) {
      .qb-perm-grid {
        grid-template-columns: 1fr;
      }
    }
    .qb-perm-item {
      display: flex;
      align-items: flex-start;
      gap: 8px;
      font-size: 12.5px;
      color: #1E293B;
      cursor: pointer;
      padding: 6px 8px;
      border-radius: 6px;
      background: #FFFFFF;
      border: 1px solid #E2E8F0;
    }
    .qb-perm-item input[type="checkbox"] {
      width: 15px;
      height: 15px;
      margin-top: 2px;
      accent-color: #0B132B;
      flex-shrink: 0;
    }
  </style>

  <!-- QuickBooks-Style Company Summary & Filter Cards -->
  <div class="qb-company-bar">
    <a href="index.php?page=users&tab_company=all" class="qb-comp-card <?= $filterCompanyTab === 'all' ? 'active' : '' ?>">
      <div>
        <small style="font-size: 11px; color: #64748B; font-weight: 700; text-transform: uppercase;">All Accounts</small>
        <div style="font-size: 20px; font-weight: 800; color: #0B132B; margin-top: 2px;"><?= count($users) ?> Users</div>
        <small style="font-size: 11.5px; color: #64748B;"><?= $adminCount ?> Admin(s) &bull; <?= count($users) - $adminCount ?> Staff</small>
      </div>
      <div style="width: 40px; height: 40px; border-radius: 10px; background: #0B132B; color: #C5A059; display: flex; align-items: center; justify-content: center; font-weight: 800;">
        ALL
      </div>
    </a>

    <?php foreach ($companiesForUsers as $cfu): 
      $cid = (int)$cfu['id'];
      $cnt = $compUserCounts[$cid] ?? 0;
      $isTabActive = ($filterCompanyTab === (string)$cid);
    ?>
      <div class="qb-comp-card <?= $isTabActive ? 'active' : '' ?>" onclick="window.location.href='index.php?page=users&tab_company=<?= $cid ?>&company_id=<?= $cid ?>'">
        <div>
          <small style="font-size: 11px; color: #64748B; font-weight: 700; text-transform: uppercase;"><?= h($cfu['name']) ?></small>
          <div style="font-size: 20px; font-weight: 800; color: #0B132B; margin-top: 2px;"><?= $cnt ?> Staff</div>
          <span style="font-size: 11px; color: #0284C7; font-weight: 600;">+ Click to Filter / Add Staff</span>
        </div>
        <?php if (!empty($cfu['logo'])): ?>
          <div style="width: 48px; height: 42px; background: #FFFFFF; border: 1px solid #E2E8F0; border-radius: 8px; padding: 4px; display: flex; align-items: center; justify-content: center; flex-shrink: 0;">
            <img src="<?= h($cfu['logo']) ?>" alt="<?= h($cfu['name']) ?>" style="max-height: 100%; max-width: 100%; object-fit: contain;">
          </div>
        <?php endif; ?>
      </div>
    <?php endforeach; ?>
  </div>

  <div class="two-col" style="align-items: start;">
    <!-- Left Column: QuickBooks-Style Guided Add/Edit User Wizard -->
    <div class="panel" id="userSetupPanel">
      <div class="panel-head">
        <div>
          <h3><?= $editUser ? 'Edit User &amp; Access Permissions' : 'Add Staff / User Account' ?></h3>
          <p>QuickBooks-style role, company assignment (Sun Maru, Marpe, CMR8), and module permissions</p>
        </div>
        <?php if ($editUser): ?>
          <a href="index.php?page=users" class="btn light" style="font-size: 12px; padding: 6px 10px;">+ New User</a>
        <?php endif; ?>
      </div>

      <form method="post" id="qbUserForm" style="display: flex; flex-direction: column; gap: 18px;">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="save_user">
        <input type="hidden" name="id" value="<?= h($editUser['id'] ?? '') ?>">

        <!-- STEP 1: SELECT USER ROLE / ACCESS TYPE -->
        <?php if ($editUser && ($editUser['role'] ?? '') === 'Admin'): ?>
          <input type="hidden" name="access_type" value="Company_Admin">
        <?php else: ?>
        <div>
          <div class="qb-step-title">
            <span class="qb-step-badge">1</span>
            <span>Select Staff Role &amp; Access Level</span>
          </div>
          <div class="qb-role-grid">
            <label class="qb-role-option <?= $curAccessType === 'Full_Access' ? 'selected' : '' ?>" onclick="selectAccessType('Full_Access')">
              <input type="radio" name="access_type" value="Full_Access" <?= $curAccessType === 'Full_Access' ? 'checked' : '' ?>>
              <div>
                <b style="display: block; font-size: 13px; color: #0B132B;">Standard Staff (Full)</b>
                <small style="color: #64748B; font-size: 11.5px; line-height: 1.35; display: block;">Stock In/Out, Transfers, Catalog &amp; Reports for their assigned store.</small>
              </div>
            </label>

            <label class="qb-role-option <?= $curAccessType === 'Limited_Access' ? 'selected' : '' ?>" onclick="selectAccessType('Limited_Access')">
              <input type="radio" name="access_type" value="Limited_Access" <?= $curAccessType === 'Limited_Access' ? 'checked' : '' ?>>
              <div>
                <b style="display: block; font-size: 13px; color: #0B132B;">Custom / Limited Staff</b>
                <small style="color: #64748B; font-size: 11.5px; line-height: 1.35; display: block;">Choose specific modules (e.g. Stock In only, Sales Out only, or Transfers only).</small>
              </div>
            </label>

            <label class="qb-role-option <?= $curAccessType === 'Reports_Only' ? 'selected' : '' ?>" onclick="selectAccessType('Reports_Only')">
              <input type="radio" name="access_type" value="Reports_Only" <?= $curAccessType === 'Reports_Only' ? 'checked' : '' ?>>
              <div>
                <b style="display: block; font-size: 13px; color: #0B132B;">Reports-Only Viewer</b>
                <small style="color: #64748B; font-size: 11.5px; line-height: 1.35; display: block;">View balances, movement history &amp; export Excel. Cannot alter stock.</small>
              </div>
            </label>

            <?php if (is_superadmin()): ?>
            <label class="qb-role-option <?= $curAccessType === 'Company_Admin' ? 'selected' : '' ?>" onclick="selectAccessType('Company_Admin')" style="border-color: rgba(197, 160, 89, 0.55); background: #FFFBEB;">
              <input type="radio" name="access_type" value="Company_Admin" <?= $curAccessType === 'Company_Admin' ? 'checked' : '' ?>>
              <div>
                <b style="display: block; font-size: 13px; color: #0B132B;">👑 Company Admin (Full Company Control)</b>
                <small style="color: #92400E; font-size: 11.5px; line-height: 1.35; display: block;">Manages all branches, staff accounts, approvals &amp; reports for the assigned company.</small>
              </div>
            </label>
            <?php endif; ?>
          </div>
        </div>
        <?php endif; ?>

        <!-- STEP 2: ASSIGN TO COMPANY (SUN MARU, MARPE, CMR8) & STORE LOCATION -->
        <div id="qbCompanyStepWrap" style="display: block;">
          <div class="qb-step-title">
            <span class="qb-step-badge">2</span>
            <span>Assign Company (Sun Maru, Marpe, or CMR8) &amp; Store</span>
          </div>

          <input type="hidden" name="company_id" id="qbCompanyIdInput" value="<?= $preselectCompanyId ?>">

          <div class="qb-comp-pick-grid" style="grid-template-columns: repeat(auto-fit, minmax(115px, 1fr));">
            <?php if (is_superadmin()):
              $isAllCompSel = ($preselectCompanyId === 0);
              $showAllCard  = in_array($curAccessType, ['Company_Admin', 'Super_Admin'], true);
            ?>
              <div class="qb-comp-pick <?= $isAllCompSel ? 'selected' : '' ?>" id="qbAllCompaniesCard" data-comp-id="0" onclick="selectCompanyCard(0)" style="display: <?= $showAllCard ? 'block' : 'none' ?>;">
                <div style="height: 34px; display: flex; align-items: center; justify-content: center; margin-bottom: 6px; font-size: 22px;">🌐</div>
                <b style="font-size: 12.5px; color: #0B132B; display: block;">All 3 Companies</b>
                <small style="font-size: 10.5px; color: #64748B;">ALL / HEAD OFFICE</small>
              </div>
            <?php endif; ?>
            <?php foreach ($companiesForUsers as $cfu): 
              $cId = (int)$cfu['id'];
              $isCompSel = ($preselectCompanyId === $cId);
            ?>
              <div class="qb-comp-pick <?= $isCompSel ? 'selected' : '' ?>" data-comp-id="<?= $cId ?>" onclick="selectCompanyCard(<?= $cId ?>)">
                <?php if (!empty($cfu['logo'])): ?>
                  <div style="height: 34px; display: flex; align-items: center; justify-content: center; margin-bottom: 6px;">
                    <img src="<?= h($cfu['logo']) ?>" alt="<?= h($cfu['name']) ?>" style="max-height: 32px; max-width: 90%; object-fit: contain;">
                  </div>
                <?php endif; ?>
                <b style="font-size: 12.5px; color: #0B132B; display: block;"><?= h($cfu['name']) ?></b>
                <small style="font-size: 10.5px; color: #64748B;"><?= h($cfu['code']) ?></small>
              </div>
            <?php endforeach; ?>
          </div>

          <div id="qbBranchSelectWrap" style="display: <?= in_array($curAccessType, ['Company_Admin', 'Super_Admin'], true) ? 'none' : 'block' ?>;">
            <label style="margin: 0;">
              Assigned Branch / Store Scope *
              <select name="branch_id" id="qbBranchSelect">
                <!-- Populated dynamically by JS based on selected company -->
              </select>
              <small style="color: #64748B; font-size: 11.5px; display: block; margin-top: 4px;">
                Assign this staff member to a <b>specific store branch</b> or allow them to manage <b>all branches of the selected company</b>.
              </small>
            </label>
          </div>
          <div id="qbAdminBranchNote" style="display: <?= in_array($curAccessType, ['Company_Admin', 'Super_Admin'], true) ? 'block' : 'none' ?>; background: #FFFBEB; border: 1px solid #FDE68A; color: #92400E; padding: 10px 12px; border-radius: 8px; font-size: 12px; font-weight: 600;">
            <?= $preselectCompanyId === 0
                ? '👑 Consolidated Head Office Scope: Full administrative access across ALL 3 Companies (Sun Maru, Marpe, CMR8) and all branches.'
                : '👑 Company Admin Scope: Automatically has full administrative access to ALL branches under the selected company.' ?>
          </div>
        </div>

        <!-- STEP 3: MODULE PERMISSIONS (WHAT CAN THIS USER DO?) -->
        <div id="qbPermissionsStepWrap" style="display: <?= $curAccessType === 'Company_Admin' ? 'none' : 'block' ?>;">
          <div class="qb-step-title">
            <span class="qb-step-badge">3</span>
            <span>Module Permissions ("What can this user do?")</span>
          </div>

          <div class="qb-perm-grid">
            <label class="qb-perm-item">
              <input type="checkbox" name="perm_stock_in" id="perm_stock_in" value="1" <?= !empty($curPerms['stock_in']) ? 'checked' : '' ?>>
              <div>
                <b style="display: block;">Stock In (Deliveries)</b>
                <small style="color: #64748B;">Record supplier purchases &amp; restocks</small>
              </div>
            </label>

            <label class="qb-perm-item">
              <input type="checkbox" name="perm_stock_out" id="perm_stock_out" value="1" <?= !empty($curPerms['stock_out']) ? 'checked' : '' ?>>
              <div>
                <b style="display: block;">Stock Out (Sales)</b>
                <small style="color: #64748B;">Record customer tire sales &amp; deductions</small>
              </div>
            </label>

            <label class="qb-perm-item">
              <input type="checkbox" name="perm_transfers" id="perm_transfers" value="1" <?= !empty($curPerms['transfers']) ? 'checked' : '' ?>>
              <div>
                <b style="display: block;">Inventory Transfers</b>
                <small style="color: #64748B;">Dispatch &amp; confirm inter-branch transfers</small>
              </div>
            </label>

            <label class="qb-perm-item">
              <input type="checkbox" name="perm_adjustments" id="perm_adjustments" value="1" <?= !empty($curPerms['adjustments']) ? 'checked' : '' ?>>
              <div>
                <b style="display: block;">Stock Adjustments</b>
                <small style="color: #64748B;">Submit adjustment requests for Admin approval</small>
              </div>
            </label>

            <label class="qb-perm-item">
              <input type="checkbox" name="perm_catalog" id="perm_catalog" value="1" <?= !empty($curPerms['catalog']) ? 'checked' : '' ?>>
              <div>
                <b style="display: block;">Products Catalog (SKUs)</b>
                <small style="color: #64748B;">Add or update products &amp; specifications (Tires, Batteries, Rims, Tubes, Parts)</small>
              </div>
            </label>

            <label class="qb-perm-item">
              <input type="checkbox" name="perm_reports" id="perm_reports" value="1" <?= !empty($curPerms['reports']) ? 'checked' : '' ?>>
              <div>
                <b style="display: block;">Balances &amp; Excel Reports</b>
                <small style="color: #64748B;">View stock reports &amp; download Excel</small>
              </div>
            </label>
          </div>
        </div>

        <!-- STEP 4: STAFF DETAILS & LOGIN CREDENTIALS -->
        <div>
          <div class="qb-step-title">
            <span class="qb-step-badge">4</span>
            <span>Staff Profile &amp; Login Credentials</span>
          </div>

          <div class="form-grid">
            <label>
              Full Name *
              <input name="name" id="qbStaffName" required value="<?= h($editUser['name'] ?? '') ?>" placeholder="e.g. Juan Dela Cruz" oninput="suggestUsernameFromName(this.value)">
            </label>

            <label>
              Email Address <small style="font-weight: 400; color: #64748B;">(Optional)</small>
              <input type="email" name="email" value="<?= h($editUser['email'] ?? '') ?>" placeholder="e.g. staff@kmcastillo.com">
            </label>

            <label>
              Username *
              <input name="username" id="qbUsername" required value="<?= h($editUser['username'] ?? '') ?>" placeholder="e.g. sm_juan">
            </label>

            <label>
              Account Status
              <select name="status">
                <option value="Active" <?= $curStatus === 'Active' ? 'selected' : '' ?>>Active (Can Sign In)</option>
                <option value="Inactive" <?= $curStatus === 'Inactive' ? 'selected' : '' ?>>Inactive (Access Suspended)</option>
              </select>
            </label>

            <div class="span-2">
              <label style="margin-bottom: 4px;">
                <?= $editUser ? 'Reset Password (leave blank to keep current)' : 'Initial Sign-In Password *' ?>
              </label>
              <div style="display: flex; gap: 8px;">
                <input type="text" name="password" id="qbPasswordInput" minlength="6" <?= $editUser ? '' : 'required' ?> placeholder="<?= $editUser ? 'Leave blank to keep existing password' : 'Enter or generate password (min 6 chars)' ?>" style="flex: 1;">
                <button type="button" class="btn light" onclick="generateStaffPassword()" style="white-space: nowrap; font-size: 12px; padding: 8px 12px;">
                  Generate Password
                </button>
              </div>
            </div>
          </div>
        </div>

        <div class="form-actions" style="border-top: 1px solid #E2E8F0; padding-top: 14px; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px;">
          <div style="display: flex; gap: 8px;">
            <button type="submit" class="btn primary">
              <?= $editUser ? 'Save User Changes' : 'Create User Account' ?>
            </button>
            <?php if ($editUser): ?>
              <a href="index.php?page=users" class="btn light">Cancel</a>
            <?php endif; ?>
          </div>
          <button type="button" class="btn light" onclick="copyCredentialPreview()" style="font-size: 12px;">
            Copy Login Invite Details
          </button>
        </div>
      </form>
    </div>

    <!-- Right Column: Users Directory by Company -->
    <div class="panel">
      <div class="panel-head">
        <div>
          <h3>System Users &amp; Company Staff Directory</h3>
          <p>Manage access across Sun Maru, Marpe Tire Trading, and CMR8</p>
        </div>
      </div>

      <!-- Filter Bar -->
      <form method="get" class="searchbar filter-bar">
        <input type="hidden" name="page" value="users">
        <div class="search-input-wrap">
          <input name="uq" value="<?= h($userSearch) ?>" placeholder="Search by staff name, username, or branch...">
        </div>
        <select name="tab_company" onchange="this.form.submit()">
          <option value="all" <?= $filterCompanyTab === 'all' ? 'selected' : '' ?>>All Companies &amp; Admins</option>
          <?php foreach ($companiesForUsers as $cfu): ?>
            <option value="<?= (int)$cfu['id'] ?>" <?= $filterCompanyTab === (string)$cfu['id'] ? 'selected' : '' ?>>
              <?= h($cfu['name']) ?> Staff Only
            </option>
          <?php endforeach; ?>
          <option value="admin" <?= $filterCompanyTab === 'admin' ? 'selected' : '' ?>>Company Admins Only</option>
        </select>
        <div class="filter-btn-group">
          <button type="submit" class="btn light">Filter</button>
          <?php if ($userSearch !== '' || $filterCompanyTab !== 'all'): ?>
            <a href="index.php?page=users" class="btn light">Reset</a>
          <?php endif; ?>
        </div>
      </form>

      <div class="table-wrap">
        <table>
          <thead>
            <tr>
              <th>Staff / User</th>
              <th>Company &amp; Store Scope</th>
              <th>Access &amp; Permissions</th>
              <th>Status</th>
              <th>Action</th>
            </tr>
          </thead>
          <tbody>
            <?php 
            $shownUsers = 0;
            foreach ($users as $us): 
              if ($filterCompanyTab === 'admin' && $us['role'] !== 'Admin') continue;
              if ($filterCompanyTab !== 'all' && $filterCompanyTab !== 'admin' && (int)($us['company_id'] ?? 0) !== (int)$filterCompanyTab) continue;
              if ($userSearch !== '') {
                  $hay = strtolower(($us['name'] ?? '').' '.($us['username'] ?? '').' '.($us['email'] ?? '').' '.($us['company_name'] ?? '').' '.($us['branch_name'] ?? ''));
                  if (strpos($hay, strtolower($userSearch)) === false) continue;
              }
              $shownUsers++;
              $uStatus = $us['status'] ?? 'Active';
              $uAccess = $us['access_type'] ?? ($us['role'] === 'Admin' ? 'Company_Admin' : 'Full_Access');
              $uPerms = parse_user_permissions($us['permissions'] ?? null, $us['role'], $uAccess);
            ?>
              <tr style="<?= $uStatus === 'Inactive' ? 'opacity: 0.65; background: #F8FAFC;' : '' ?>">
                <td>
                  <b><?= h($us['name']) ?></b>
                  <small class="subline">Username: <code><?= h($us['username']) ?></code></small>
                  <?php if (!empty($us['email'])): ?>
                    <small class="subline" style="color: #64748B;"><?= h($us['email']) ?></small>
                  <?php endif; ?>
                </td>

                <td>
                  <?php if ($us['role'] === 'Admin'): ?>
                    <span class="pill pill-amber">All 3 Companies</span>
                    <small class="subline">Consolidated Head Office</small>
                  <?php else: ?>
                    <div style="display: flex; align-items: center; gap: 8px;">
                      <?php if (!empty($us['company_logo'])): ?>
                        <div style="width: 30px; height: 28px; background: #FFFFFF; border: 1px solid #E2E8F0; border-radius: 5px; padding: 2px; display: flex; align-items: center; justify-content: center; flex-shrink: 0;">
                          <img src="<?= h($us['company_logo']) ?>" alt="Logo" style="max-height: 100%; max-width: 100%; object-fit: contain;">
                        </div>
                      <?php endif; ?>
                      <div>
                        <b><?= h($us['company_name'] ?? 'Unassigned') ?></b>
                        <small class="subline">
                          <?php if (!empty($us['branch_name'])): ?>
                            <?= h($us['branch_name']) ?>
                          <?php else: ?>
                            <span style="color: #0284C7; font-weight: 600;">★ All <?= h($us['company_name'] ?? '') ?> Branches</span>
                          <?php endif; ?>
                        </small>
                      </div>
                    </div>
                  <?php endif; ?>
                </td>

                <td>
                  <?php if ($us['role'] === 'Admin'): ?>
                    <span class="pill pill-amber">Company Admin</span>
                    <small class="subline">Full System &amp; Approval Rights</small>
                  <?php elseif ($uAccess === 'Reports_Only'): ?>
                    <span class="pill pill-gray">Reports-Only</span>
                    <small class="subline">View Balances &amp; Excel Export</small>
                  <?php elseif ($uAccess === 'Limited_Access'): ?>
                    <span class="pill pill-blue">Custom Access</span>
                    <small class="subline">
                      <?php
                        $pLabels = [];
                        if (!empty($uPerms['stock_in'])) $pLabels[] = 'In';
                        if (!empty($uPerms['stock_out'])) $pLabels[] = 'Out';
                        if (!empty($uPerms['transfers'])) $pLabels[] = 'Transfers';
                        if (!empty($uPerms['adjustments'])) $pLabels[] = 'Adjust';
                        if (!empty($uPerms['catalog'])) $pLabels[] = 'SKUs';
                        if (!empty($uPerms['reports'])) $pLabels[] = 'Reports';
                        echo h(implode(', ', $pLabels));
                      ?>
                    </small>
                  <?php else: ?>
                    <span class="pill pill-blue">Standard Staff (Full)</span>
                    <small class="subline">In/Out, Transfers, SKUs, Reports</small>
                  <?php endif; ?>
                </td>

                <td>
                  <span class="pill <?= $uStatus === 'Active' ? 'pill-green' : 'pill-red' ?>">
                    <?= h($uStatus) ?>
                  </span>
                </td>

                <td>
                  <div class="actions" style="display: flex; gap: 6px; flex-wrap: wrap; align-items: center;">
                    <a href="index.php?page=users&edit=<?= $us['id'] ?>" class="btn light" style="padding: 4px 9px; font-size: 11.5px;">Edit</a>

                    <?php if ((int)$us['id'] !== (int)$u['id']): ?>
                      <form method="post" style="display: inline;" onsubmit="return confirm('Change status for <?= h(addslashes($us['name'])) ?>?');">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="toggle_user_status">
                        <input type="hidden" name="user_id" value="<?= (int)$us['id'] ?>">
                        <button type="submit" class="btn light" style="padding: 4px 9px; font-size: 11.5px; color: <?= $uStatus === 'Active' ? '#D97706' : '#059669' ?>;">
                          <?= $uStatus === 'Active' ? 'Deactivate' : 'Activate' ?>
                        </button>
                      </form>

                      <?php if ((int)($us['tx_count'] ?? 0) === 0): ?>
                        <form method="post" style="display: inline;" onsubmit="return confirm('Permanently delete user account <?= h(addslashes($us['username'])) ?>?');">
                          <?= csrf_field() ?>
                          <input type="hidden" name="action" value="delete_user">
                          <input type="hidden" name="user_id" value="<?= (int)$us['id'] ?>">
                          <button type="submit" class="btn light" style="padding: 4px 9px; font-size: 11.5px; color: #DC2626;">Delete</button>
                        </form>
                      <?php endif; ?>
                    <?php endif; ?>
                  </div>
                </td>
              </tr>
            <?php endforeach; ?>
            <?php if ($shownUsers === 0): ?>
              <tr>
                <td colspan="5" class="empty">No user accounts found for this filter.</td>
              </tr>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>

  <script>
    const allBranchesData = <?= json_encode(array_map(function($b) {
        return [
            'id'           => (int)$b['id'],
            'company_id'   => (int)$b['company_id'],
            'code'         => $b['code'],
            'name'         => $b['name'],
            'company_name' => $b['company_name']
        ];
    }, $branchesList)) ?>;

    const companiesData = <?= json_encode(array_map(function($c) {
        return [
            'id'   => (int)$c['id'],
            'code' => $c['code'],
            'name' => $c['name']
        ];
    }, $companiesForUsers)) ?>;

    let currentSelectedBranchId = <?= (int)$curBranchId ?>;
    const isEditingExistingUser = <?= $editUser ? 'true' : 'false' ?>;

    function selectCompanyCard(companyId) {
      document.getElementById('qbCompanyIdInput').value = companyId;
      document.querySelectorAll('.qb-comp-pick').forEach(card => {
        if (parseInt(card.getAttribute('data-comp-id'), 10) === companyId) {
          card.classList.add('selected');
        } else {
          card.classList.remove('selected');
        }
      });

      const adminNote = document.getElementById('qbAdminBranchNote');
      if (adminNote) {
        adminNote.textContent = companyId === 0
          ? '👑 Consolidated Head Office Scope: Full administrative access across ALL 3 Companies (Sun Maru, Marpe, CMR8) and all branches.'
          : '👑 Company Admin Scope: Automatically has full administrative access to ALL branches under the selected company.';
      }

      const branchSelect = document.getElementById('qbBranchSelect');
      if (!branchSelect) return;
      if (companyId === 0) {
        branchSelect.innerHTML = '<option value="0" selected>★ All 3 Companies (Consolidated Head Office)</option>';
        return;
      }
      const compObj = companiesData.find(c => c.id === companyId);
      const compName = compObj ? compObj.name : 'Selected Company';
      const compBranches = allBranchesData.filter(b => b.company_id === companyId);

      branchSelect.innerHTML = '';

      // Add individual branches for this company
      compBranches.forEach((b, idx) => {
        const opt = document.createElement('option');
        opt.value = b.id;
        opt.textContent = b.company_name + ' — ' + b.name + ' (' + b.code + ')';
        if (currentSelectedBranchId > 0 && currentSelectedBranchId === b.id) {
          opt.selected = true;
        } else if (!isEditingExistingUser && currentSelectedBranchId === 0 && idx === 0) {
          opt.selected = true;
        }
        branchSelect.appendChild(opt);
      });

      // Also allow assigning to ALL branches of this company (Company-Wide Supervisor/Staff)
      const allOpt = document.createElement('option');
      allOpt.value = '0';
      allOpt.textContent = '★ All Branches under ' + compName + ' (Company-Wide Staff)';
      if (isEditingExistingUser && currentSelectedBranchId === 0) {
        allOpt.selected = true;
      }
      branchSelect.appendChild(allOpt);
    }

    function selectAccessType(type) {
      document.querySelectorAll('.qb-role-option').forEach(el => {
        const radio = el.querySelector('input[type="radio"]');
        if (radio && radio.value === type) {
          radio.checked = true;
          el.classList.add('selected');
        } else {
          el.classList.remove('selected');
        }
      });

      const compStep = document.getElementById('qbCompanyStepWrap');
      const allCompCard = document.getElementById('qbAllCompaniesCard');
      const branchWrap = document.getElementById('qbBranchSelectWrap');
      const adminBranchNote = document.getElementById('qbAdminBranchNote');
      const permStep = document.getElementById('qbPermissionsStepWrap');
      const permKeys = ['stock_in', 'stock_out', 'transfers', 'adjustments', 'catalog', 'reports'];

      if (type === 'Company_Admin' || type === 'Super_Admin') {
        if (compStep) compStep.style.display = 'block';
        if (allCompCard) allCompCard.style.display = 'block';
        if (branchWrap) branchWrap.style.display = 'none';
        if (adminBranchNote) adminBranchNote.style.display = 'block';
        if (permStep) permStep.style.display = 'none';
      } else {
        if (compStep) compStep.style.display = 'block';
        if (allCompCard) allCompCard.style.display = 'none';
        if (parseInt(document.getElementById('qbCompanyIdInput')?.value || '0', 10) === 0 && companiesData.length > 0) {
          selectCompanyCard(companiesData[0].id);
        }
        if (branchWrap) branchWrap.style.display = 'block';
        if (adminBranchNote) adminBranchNote.style.display = 'none';
        if (permStep) permStep.style.display = 'block';

        if (type === 'Full_Access') {
          permKeys.forEach(k => {
            const cb = document.getElementById('perm_' + k);
            if (cb) {
              cb.checked = true;
              cb.onclick = function() { selectAccessType('Limited_Access'); };
            }
          });
        } else if (type === 'Reports_Only') {
          permKeys.forEach(k => {
            const cb = document.getElementById('perm_' + k);
            if (cb) {
              cb.checked = (k === 'reports');
              cb.onclick = function() { selectAccessType('Limited_Access'); };
            }
          });
        } else {
          permKeys.forEach(k => {
            const cb = document.getElementById('perm_' + k);
            if (cb) {
              cb.onclick = null;
            }
          });
        }
      }
    }

    function generateStaffPassword() {
      const chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789!@#';
      let pass = '';
      for (let i = 0; i < 10; i++) {
        pass += chars.charAt(Math.floor(Math.random() * chars.length));
      }
      const inp = document.getElementById('qbPasswordInput');
      inp.value = pass;
      inp.focus();
      inp.select();
    }

    function suggestUsernameFromName(fullName) {
      if (isEditingExistingUser) return;
      const uInput = document.getElementById('qbUsername');
      if (uInput.dataset.manuallyEdited === '1') return;

      const compId = parseInt(document.getElementById('qbCompanyIdInput').value, 10);
      const compObj = companiesData.find(c => c.id === compId);
      const prefix = compObj ? compObj.code.toLowerCase().replace(/[^a-z0-9]/g, '') + '_' : '';
      const clean = fullName.trim().toLowerCase().replace(/[^a-z0-9\s]/g, '').split(/\s+/);
      if (clean.length > 0 && clean[0] !== '') {
        const slug = clean.length > 1 ? (clean[0].charAt(0) + clean[clean.length - 1]) : clean[0];
        uInput.value = prefix + slug;
      }
    }

    document.getElementById('qbUsername').addEventListener('input', function() {
      this.dataset.manuallyEdited = '1';
    });

    function copyCredentialPreview() {
      const name = document.getElementById('qbStaffName').value.trim() || 'Staff Member';
      const username = document.getElementById('qbUsername').value.trim() || '(username)';
      const password = document.getElementById('qbPasswordInput').value.trim() || '(your current password)';
      const branchSel = document.getElementById('qbBranchSelect');
      const scopeText = branchSel && branchSel.options[branchSel.selectedIndex]
        ? branchSel.options[branchSel.selectedIndex].text
        : 'All Companies & Branches';

      const text = [
        'KM Castillo Inventory System — Staff Login Details',
        '------------------------------------------------',
        'Staff Name: ' + name,
        'Assigned Location: ' + scopeText,
        'Login Website: ' + window.location.origin,
        'Username: ' + username,
        'Password: ' + password
      ].join('\n');

      navigator.clipboard.writeText(text).then(() => {
        alert('Staff login invite details copied to clipboard! You can now paste and send it to ' + name + '.');
      });
    }

    // Initialize company card & branch options on page load
    selectCompanyCard(<?= (int)$preselectCompanyId ?>);
  </script>

<?php elseif ($page === 'audit' && $isAdmin):
    $auditSearch = trim($_GET['aq'] ?? '');
    $auditAction = trim($_GET['action'] ?? '');
    $auditDateFilter = trim($_GET['date_filter'] ?? 'latest');

    $sqlAudit = "
        SELECT al.*, 
               u.name AS user_name, u.username, u.role AS user_role,
               b.name AS branch_name,
               c.name AS company_name, c.logo AS company_logo
        FROM audit_logs al
        LEFT JOIN users u ON u.id = al.user_id
        LEFT JOIN branches b ON b.id = al.branch_id
        LEFT JOIN companies c ON c.id = COALESCE(b.company_id, u.company_id)
        WHERE 1=1
    ";
    $auditParams = [];
    if ($branchFilter) {
        $sqlAudit .= " AND al.branch_id = ?";
        $auditParams[] = $branchFilter;
    } elseif ($companyFilter) {
        $sqlAudit .= " AND COALESCE(b.company_id, u.company_id) = ?";
        $auditParams[] = $companyFilter;
    }
    if ($auditSearch !== '') {
        $sqlAudit .= " AND (al.action LIKE ? OR al.details LIKE ? OR u.name LIKE ? OR u.username LIKE ? OR b.name LIKE ? OR c.name LIKE ?)";
        for ($i = 0; $i < 6; $i++) {
            $auditParams[] = "%$auditSearch%";
        }
    }
    if ($auditAction !== '') {
        $sqlAudit .= " AND al.action = ?";
        $auditParams[] = $auditAction;
    }

    if ($auditDateFilter === 'today') {
        $sqlAudit .= " AND DATE(al.created_at) = CURDATE()";
    } elseif ($auditDateFilter === 'yesterday') {
        $sqlAudit .= " AND DATE(al.created_at) = CURDATE() - INTERVAL 1 DAY";
    } elseif ($auditDateFilter === 'last_7') {
        $sqlAudit .= " AND al.created_at >= CURDATE() - INTERVAL 7 DAY";
    } elseif ($auditDateFilter === 'last_30') {
        $sqlAudit .= " AND al.created_at >= CURDATE() - INTERVAL 30 DAY";
    } elseif ($auditDateFilter === 'this_month') {
        $sqlAudit .= " AND YEAR(al.created_at) = YEAR(CURDATE()) AND MONTH(al.created_at) = MONTH(CURDATE())";
    }

    $auditOrder = ($auditDateFilter === 'oldest') ? "ASC" : "DESC";
    $sqlAudit .= " ORDER BY al.created_at {$auditOrder}, al.id {$auditOrder} LIMIT 250";
    $stAudit = $pdo->prepare($sqlAudit);
    $stAudit->execute($auditParams);
    $logs = $stAudit->fetchAll();

    $auditActionsList = $pdo->query('SELECT DISTINCT action FROM audit_logs WHERE action IS NOT NULL AND action != "" ORDER BY action')->fetchAll(PDO::FETCH_COLUMN);
?>
  <div class="panel">
    <div class="panel-head">
      <div class="panel-head-title">
        <h3>Security Audit Trail &amp; Multi-Company Transaction Activity</h3>
        <p>Immutable log of Stock In/Out, Transfers, Adjustments, and User Actions across Sun Maru, Marpe, and CMR8</p>
      </div>
      <div class="panel-head-actions">
        <a href="export.php?type=audit&aq=<?= urlencode($auditSearch) ?>&action=<?= urlencode($auditAction) ?>&date_filter=<?= urlencode($auditDateFilter) ?>" class="btn primary" style="font-size: 12.5px;">
          <svg style="width: 14px; height: 14px; fill: currentColor;" viewBox="0 0 24 24"><path d="M19 9h-4V3H9v6H5l7 7 7-7zM5 18v2h14v-2H5z"/></svg>
          <span>Export Audit Trail to Excel (CSV)</span>
        </a>
      </div>
    </div>

    <form method="get" class="searchbar filter-bar">
      <input type="hidden" name="page" value="audit">
      <div class="search-input-wrap">
        <input name="aq" value="<?= h($auditSearch) ?>" placeholder="Search staff, company, branch, details...">
      </div>
      
      <select name="date_filter" onchange="this.form.submit()" style="font-weight: 600;">
        <option value="latest" <?= $auditDateFilter === 'latest' ? 'selected' : '' ?>>Latest Dates (Default)</option>
        <option value="today" <?= $auditDateFilter === 'today' ? 'selected' : '' ?>>Today</option>
        <option value="yesterday" <?= $auditDateFilter === 'yesterday' ? 'selected' : '' ?>>Yesterday</option>
        <option value="last_7" <?= $auditDateFilter === 'last_7' ? 'selected' : '' ?>>Last 7 Days</option>
        <option value="last_30" <?= $auditDateFilter === 'last_30' ? 'selected' : '' ?>>Last 30 Days</option>
        <option value="this_month" <?= $auditDateFilter === 'this_month' ? 'selected' : '' ?>>This Month</option>
        <option value="oldest" <?= $auditDateFilter === 'oldest' ? 'selected' : '' ?>>Oldest Dates First</option>
      </select>

      <select name="action" onchange="this.form.submit()">
        <option value="">All Audit Actions</option>
        <?php foreach ($auditActionsList as $act): ?>
          <option value="<?= h($act) ?>" <?= $auditAction === $act ? 'selected' : '' ?>><?= h($act) ?></option>
        <?php endforeach; ?>
      </select>

      <div class="filter-btn-group">
        <button type="submit" class="btn light">Filter</button>
        <?php if ($auditSearch !== '' || $auditAction !== '' || $auditDateFilter !== 'latest'): ?>
          <a href="index.php?page=audit" class="btn light">Reset</a>
        <?php endif; ?>
      </div>
    </form>

    <div class="table-wrap">
      <table>
        <thead>
          <tr>
            <th>Timestamp</th>
            <th>Staff / User</th>
            <th>Company &amp; Branch</th>
            <th>Action Recorded</th>
            <th>Details / Reference</th>
            <th>IP Address</th>
          </tr>
        </thead>
        <tbody>
          <?php if (!$logs): ?>
            <tr>
              <td colspan="6" class="empty">No audit records logged matching your filter.</td>
            </tr>
          <?php endif; ?>
          <?php foreach ($logs as $l): ?>
            <tr>
              <td><?= h(date('M d, Y h:i:s A', strtotime($l['created_at']))) ?></td>
              <td>
                <b><?= h($l['user_name'] ?? 'System') ?></b>
                <small class="subline"><code><?= h($l['username'] ?? '') ?></code></small>
              </td>
              <td>
                <?php if (!empty($l['company_name'])): ?>
                  <b><?= h($l['company_name']) ?></b>
                  <small class="subline"><?= h($l['branch_name'] ?? 'All Company Branches') ?></small>
                <?php else: ?>
                  <span style="color: #64748B;"><?= h($l['branch_name'] ?? 'Global / Head Office') ?></span>
                <?php endif; ?>
              </td>
              <td><b><?= h($l['action']) ?></b></td>
              <td><span style="font-size: 12.5px;"><?= h($l['details'] ?: '—') ?></span></td>
              <td><code><?= h($l['ip_address'] ?? '127.0.0.1') ?></code></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>

<?php elseif ($page === 'ai_advisor'): 
    if (!is_superadmin()) {
        http_response_code(403);
        flash('Access Denied: The AI Stock Advisor is exclusively reserved for the Super Admin.', 'danger');
        header('Location: index.php');
        exit;
    }
?>
  <?php if (!company_can('ai_advisor')): ?>
    <div class="panel" style="max-width: 820px; margin: 30px auto; padding: 40px 30px; text-align: center; border-top: 4px solid #C5A059; background: #FFFFFF; border-radius: 14px; box-shadow: 0 4px 16px rgba(0,0,0,0.06);">
      <div style="width: 64px; height: 64px; background: #FEF3C7; border-radius: 50%; display: flex; align-items: center; justify-content: center; margin: 0 auto 16px; font-size: 28px;">
        🤖
      </div>
      <span class="eyebrow" style="color: #C5A059; font-weight: 800; letter-spacing: 1.5px; font-size: 11px;">PREMIUM FEATURE &bull; AI PREDICTIVE ADVISOR</span>
      <h2 style="font-size: 24px; font-weight: 800; color: #0B132B; margin: 8px 0 10px;">Upgrade to Premium for AI Predictive Insights</h2>
      <p style="color: #64748B; font-size: 13.5px; max-width: 580px; margin: 0 auto 24px; line-height: 1.6;">
        Natural-language tire stock questions, 30-day reorder calculations, and stock-out prevention analytics require a <b>Premium Plan</b> or <b>Custom Plan</b> subscription.
      </p>

      <div style="display: flex; gap: 12px; justify-content: center; align-items: center; flex-wrap: wrap;">
        <a href="mailto:admin@kmcastillo.com?subject=Inquiry%3A%20Upgrade%20to%20Premium%20Plan" class="btn primary" style="background: #C5A059; color: #0B132B; font-weight: 800; padding: 10px 22px; font-size: 13px;">
          Contact KM Castillo to Upgrade
        </a>
        <a href="index.php" class="btn light" style="padding: 10px 20px; font-size: 13px;">Return to Dashboard</a>
      </div>
    </div>
  <?php else: ?>
<?php
    // --------------------------------------------------------------------------
    // AI STOCK ADVISOR (Built-in Predictive Analytics & Conversational Engine)
    // --------------------------------------------------------------------------
    $analysisDays = isset($_GET['days']) ? max(7, min(180, (int)$_GET['days'])) : 30;
    $targetCompId = isset($_GET['ai_company_id']) && $_GET['ai_company_id'] !== '' ? (int)$_GET['ai_company_id'] : $companyFilter;
    $targetBrId   = isset($_GET['ai_branch_id']) && $_GET['ai_branch_id'] !== '' ? (int)$_GET['ai_branch_id'] : $branchFilter;

    // Fetch companies & branches for selector
    $aiCompanies = $pdo->query('SELECT id, code, name, logo FROM companies ORDER BY id')->fetchAll();
    $aiBranches  = $pdo->query('SELECT b.id, b.code, b.name, b.company_id, c.name AS company_name FROM branches b JOIN companies c ON c.id = b.company_id ORDER BY c.id, b.name')->fetchAll();

    // Query historical sales (Stock OUT) within selected timeframe
    $sqlSales = "
        SELECT m.item_id, m.branch_id,
               b.company_id,
               SUM(m.quantity) AS total_sold,
               COUNT(m.id) AS tx_count
        FROM movements m
        JOIN branches b ON b.id = m.branch_id
        WHERE m.movement_type = 'OUT'
          AND m.transaction_date >= (NOW() - INTERVAL ? DAY)
    ";
    $salesParams = [$analysisDays];
    if ($targetBrId) {
        $sqlSales .= " AND m.branch_id = ?";
        $salesParams[] = $targetBrId;
    } elseif ($targetCompId) {
        $sqlSales .= " AND b.company_id = ?";
        $salesParams[] = $targetCompId;
    }
    $sqlSales .= " GROUP BY m.item_id, m.branch_id";
    $stSales = $pdo->prepare($sqlSales);
    $stSales->execute($salesParams);
    $salesRows = $stSales->fetchAll();

    // Map sales by item_id (sum across filtered branches)
    $itemSalesMap = [];
    $totalPcsSoldAll = 0;
    foreach ($salesRows as $sr) {
        $iId = (int)$sr['item_id'];
        $sold = (int)$sr['total_sold'];
        $itemSalesMap[$iId] = ($itemSalesMap[$iId] ?? 0) + $sold;
        $totalPcsSoldAll += $sold;
    }

    // Query current inventory across filtered branches
    $sqlCurInv = "
        SELECT bi.item_id, bi.branch_id, b.company_id, bi.quantity, bi.reorder_level,
               i.sku, i.brand, i.tire_size, i.model_pattern, i.unit,
               b.name AS branch_name, c.name AS company_name, c.logo AS company_logo
        FROM branch_inventory bi
        JOIN items i ON i.id = bi.item_id
        JOIN branches b ON b.id = bi.branch_id
        JOIN companies c ON c.id = b.company_id
        WHERE 1=1
    ";
    $invParams = [];
    if ($targetBrId) {
        $sqlCurInv .= " AND bi.branch_id = ?";
        $invParams[] = $targetBrId;
    } elseif ($targetCompId) {
        $sqlCurInv .= " AND b.company_id = ?";
        $invParams[] = $targetCompId;
    }
    $stInv = $pdo->prepare($sqlCurInv);
    $stInv->execute($invParams);
    $invRows = $stInv->fetchAll();

    // Group inventory per item and compute metrics
    $itemForecasts = [];
    $criticalStockoutCount = 0;
    $needRestockCount = 0;
    $excessStockCount = 0;

    foreach ($invRows as $row) {
        $iId = (int)$row['item_id'];
        if (!isset($itemForecasts[$iId])) {
            $soldPeriod = $itemSalesMap[$iId] ?? 0;
            $dailyVelocity = $soldPeriod / max(1, $analysisDays);
            $weeklyVelocity = $dailyVelocity * 7;
            $projected30dDemand = ceil($dailyVelocity * 30);
            $projected60dDemand = ceil($dailyVelocity * 60);

            $itemForecasts[$iId] = [
                'id'            => $iId,
                'sku'           => $row['sku'],
                'brand'         => $row['brand'],
                'tire_size'     => $row['tire_size'],
                'model_pattern' => $row['model_pattern'],
                'unit'          => $row['unit'],
                'current_stock' => 0,
                'sold_period'   => $soldPeriod,
                'daily_rate'    => $dailyVelocity,
                'weekly_rate'   => $weeklyVelocity,
                'demand_30d'    => $projected30dDemand,
                'demand_60d'    => $projected60dDemand,
                'branches'      => []
            ];
        }
        $itemForecasts[$iId]['current_stock'] += (int)$row['quantity'];
        $itemForecasts[$iId]['branches'][] = [
            'branch_name'  => $row['branch_name'],
            'company_name' => $row['company_name'],
            'stock'        => (int)$row['quantity']
        ];
    }

    // Secondary calculation: Days to stockout, Restock need, Velocity Tier
    foreach ($itemForecasts as $k => $f) {
        $curr = $f['current_stock'];
        $daily = $f['daily_rate'];
        $daysLeft = $daily > 0 ? floor($curr / $daily) : ($curr > 0 ? 999 : 0);
        $safetyStock = max(4, ceil($daily * 7)); // 7-day safety buffer
        $orderNeeded30d = max(0, ($f['demand_30d'] + $safetyStock) - $curr);

        if ($curr == 0 && $f['sold_period'] > 0) {
            $urgency = 'Critical Out of Stock';
            $criticalStockoutCount++;
        } elseif ($daysLeft <= 14 && $f['sold_period'] > 0) {
            $urgency = 'High Risk (< 14 Days)';
            $criticalStockoutCount++;
        } elseif ($orderNeeded30d > 0) {
            $urgency = 'Order Needed';
            $needRestockCount++;
        } elseif ($curr > ($f['demand_60d'] * 2) && $curr > 10) {
            $urgency = 'Excess / Slow-Moving';
            $excessStockCount++;
        } else {
            $urgency = 'Healthy Stock';
        }

        $itemForecasts[$k]['days_left'] = $daysLeft;
        $itemForecasts[$k]['order_needed_30d'] = $orderNeeded30d;
        $itemForecasts[$k]['urgency'] = $urgency;
    }

    // Sort: items needing urgent attention first
    uasort($itemForecasts, function($a, $b) {
        if ($a['order_needed_30d'] !== $b['order_needed_30d']) {
            return $b['order_needed_30d'] <=> $a['order_needed_30d'];
        }
        return $b['sold_period'] <=> $a['sold_period'];
    });

    $topSellingItems = array_slice(array_values(array_filter($itemForecasts, fn($i) => $i['sold_period'] > 0)), 0, 8);
    $urgentRestockList = array_slice(array_values(array_filter($itemForecasts, fn($i) => $i['order_needed_30d'] > 0)), 0, 10);
?>
  <!-- AI Stock Advisor Container -->
  <div style="display: flex; flex-direction: column; gap: 20px;">
    
    <!-- Top Hero Header & Filter Bar -->
    <div class="panel" style="background: linear-gradient(135deg, #0B132B 0%, #1C2541 100%); color: #FFFFFF; border: none; padding: 22px 24px;">
      <div style="display: flex; justify-content: space-between; align-items: flex-start; flex-wrap: wrap; gap: 16px;">
        <div>
          <div style="display: inline-flex; align-items: center; gap: 6px; background: rgba(197, 160, 89, 0.2); border: 1px solid rgba(197, 160, 89, 0.5); border-radius: 999px; padding: 4px 12px; margin-bottom: 8px;">
            <svg style="width: 14px; height: 14px; fill: #C5A059;" viewBox="0 0 24 24"><path d="M19 9l1.25-2.75L23 5l-2.75-1.25L19 1l-1.25 2.75L15 5l2.75 1.25L19 9zm-7.5.5L9 4 6.5 9.5 1 12l5.5 2.5L9 20l2.5-5.5L17 12l-5.5-2.5z"/></svg>
            <span style="font-size: 11px; font-weight: 800; color: #C5A059; letter-spacing: 0.05em; text-transform: uppercase;">Built-In Predictive AI Engine</span>
          </div>
          <h2 style="color: #FFFFFF; font-size: 22px; margin: 0 0 6px;">AI Sales Trend &amp; Stock Projection Advisor</h2>
          <p style="color: #94A3B8; font-size: 13px; margin: 0; max-width: 650px;">
            Analyzes historical sales velocities and predicts tire demand, stockout countdowns, and 30-day restocking needs across Sun Maru, Marpe, and CMR8.
          </p>
        </div>

        <!-- Filter Controls -->
        <form method="get" style="display: flex; gap: 8px; flex-wrap: wrap; align-items: center; background: rgba(255,255,255,0.08); padding: 8px 12px; border-radius: 10px; border: 1px solid rgba(255,255,255,0.12);">
          <input type="hidden" name="page" value="ai_advisor">
          
          <select name="days" onchange="this.form.submit()" style="background: #FFFFFF; color: #0B132B; font-weight: 600; padding: 6px 10px; font-size: 12px; border-radius: 6px;">
            <option value="14" <?= $analysisDays == 14 ? 'selected' : '' ?>>Last 14 Days History</option>
            <option value="30" <?= $analysisDays == 30 ? 'selected' : '' ?>>Last 30 Days History</option>
            <option value="60" <?= $analysisDays == 60 ? 'selected' : '' ?>>Last 60 Days History</option>
            <option value="90" <?= $analysisDays == 90 ? 'selected' : '' ?>>Last 90 Days History</option>
          </select>

          <select name="ai_company_id" onchange="this.form.submit()" style="background: #FFFFFF; color: #0B132B; font-weight: 600; padding: 6px 10px; font-size: 12px; border-radius: 6px;">
            <option value="">All Companies (Consolidated)</option>
            <?php foreach ($aiCompanies as $ac): ?>
              <option value="<?= $ac['id'] ?>" <?= ($targetCompId == $ac['id']) ? 'selected' : '' ?>>
                <?= h($ac['name']) ?>
              </option>
            <?php endforeach; ?>
          </select>

          <select name="ai_branch_id" onchange="this.form.submit()" style="background: #FFFFFF; color: #0B132B; font-weight: 600; padding: 6px 10px; font-size: 12px; border-radius: 6px;">
            <option value="">All Branch Locations</option>
            <?php foreach ($aiBranches as $ab): 
              if ($targetCompId && $ab['company_id'] != $targetCompId) continue;
            ?>
              <option value="<?= $ab['id'] ?>" <?= ($targetBrId == $ab['id']) ? 'selected' : '' ?>>
                <?= h($ab['company_name']) ?> — <?= h($ab['name']) ?>
              </option>
            <?php endforeach; ?>
          </select>
        </form>
      </div>

      <!-- Quick KPI Counters -->
      <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 12px; margin-top: 18px;">
        <div style="background: rgba(255,255,255,0.06); border: 1px solid rgba(255,255,255,0.1); border-radius: 10px; padding: 12px 14px;">
          <small style="color: #94A3B8; font-size: 11px; text-transform: uppercase;">Sales Volume (Past <?= $analysisDays ?>d)</small>
          <div style="font-size: 22px; font-weight: 800; color: #FFFFFF; margin-top: 2px;"><?= number_format($totalPcsSoldAll) ?> <span style="font-size: 13px; font-weight: 500;">pcs</span></div>
        </div>

        <div style="background: rgba(239, 68, 68, 0.12); border: 1px solid rgba(239, 68, 68, 0.3); border-radius: 10px; padding: 12px 14px;">
          <small style="color: #FCA5A5; font-size: 11px; text-transform: uppercase;">At Risk / Stockout Soon</small>
          <div style="font-size: 22px; font-weight: 800; color: #F87171; margin-top: 2px;"><?= $criticalStockoutCount ?> <span style="font-size: 13px; font-weight: 500;">SKUs</span></div>
        </div>

        <div style="background: rgba(245, 158, 11, 0.12); border: 1px solid rgba(245, 158, 11, 0.3); border-radius: 10px; padding: 12px 14px;">
          <small style="color: #FCD34D; font-size: 11px; text-transform: uppercase;">Restock Recommended</small>
          <div style="font-size: 22px; font-weight: 800; color: #FBBF24; margin-top: 2px;"><?= count($urgentRestockList) ?> <span style="font-size: 13px; font-weight: 500;">SKUs</span></div>
        </div>

        <div style="background: rgba(59, 130, 246, 0.12); border: 1px solid rgba(59, 130, 246, 0.3); border-radius: 10px; padding: 12px 14px;">
          <small style="color: #93C5FD; font-size: 11px; text-transform: uppercase;">Slow-Moving / Excess</small>
          <div style="font-size: 22px; font-weight: 800; color: #60A5FA; margin-top: 2px;"><?= $excessStockCount ?> <span style="font-size: 13px; font-weight: 500;">SKUs</span></div>
        </div>
      </div>
    </div>

    <!-- AI Conversational Interactive Chat Interface -->
    <div class="panel" style="border: 1.5px solid #C5A059; border-radius: 14px; box-shadow: 0 8px 24px rgba(11,19,43,0.06); padding: 0; overflow: hidden;">
      <div style="background: #0B132B; padding: 14px 18px; display: flex; align-items: center; justify-content: space-between;">
        <div style="display: flex; align-items: center; gap: 10px;">
          <div style="width: 32px; height: 32px; border-radius: 50%; background: #C5A059; color: #0B132B; display: flex; align-items: center; justify-content: center; font-weight: 900; font-size: 14px;">
            AI
          </div>
          <div>
            <b style="color: #FFFFFF; font-size: 13.5px;">Ask AI Tire Inventory Advisor</b>
            <small style="color: #94A3B8; display: block; font-size: 11px;">Ask in English or Tagalog • Instant calculations from your database</small>
          </div>
        </div>
      </div>

      <!-- Quick Action Questions Prompt Pills -->
      <div class="ai-quick-prompts" style="padding: 10px 14px; background: #F8FAFC; border-bottom: 1px solid #E2E8F0; display: flex; gap: 8px; flex-wrap: wrap; align-items: center;">
        <span style="font-size: 11px; font-weight: 700; color: #64748B;">Quick Ask:</span>
        <button type="button" class="btn light" onclick="askAiQuestion('What are our top selling tires?')" style="padding: 3px 8px; font-size: 11.5px;">🔥 Top Selling Tires</button>
        <button type="button" class="btn light" onclick="askAiQuestion('What tires do we need to restock for the next 30 days?')" style="padding: 3px 8px; font-size: 11.5px;">⚠️ Restock Recommendations</button>
        <button type="button" class="btn light" onclick="askAiQuestion('Which tires are at risk of running out of stock?')" style="padding: 3px 8px; font-size: 11.5px;">⏳ Stockout Countdown</button>
        <button type="button" class="btn light" onclick="askAiQuestion('Are there slow-moving tires we can transfer between companies?')" style="padding: 3px 8px; font-size: 11.5px;">🔄 Inter-Company Transfer Ideas</button>
      </div>

      <!-- Chat Log Stream -->
      <div id="aiChatLog" style="max-height: 380px; overflow-y: auto; padding: 16px; display: flex; flex-direction: column; gap: 14px; background: #FFFFFF;">
        <!-- Initial Greeting Message -->
        <div style="display: flex; gap: 10px; align-items: flex-start;">
          <div style="width: 28px; height: 28px; border-radius: 50%; background: #0B132B; color: #C5A059; display: flex; align-items: center; justify-content: center; font-weight: 800; font-size: 12px; flex-shrink: 0;">AI</div>
          <div style="background: #F1F5F9; border-radius: 12px; padding: 12px 14px; font-size: 12.5px; color: #1E293B; max-width: 85%; line-height: 1.45;">
            Hello! I am your <b>AI Inventory Advisor</b>. I have analyzed your transactions across <b>Sun Maru, Marpe, and CMR8</b> for the past <b><?= $analysisDays ?> days</b>.
            <br><br>
            You can ask me questions like:
            <ul style="margin: 4px 0 0 16px; padding: 0;">
              <li><i>"What tires should Sun Maru order this week?"</i></li>
              <li><i>"Which tire size is our fastest seller?"</i></li>
              <li><i>"Anong gulong ang paubos na at kailangan nang i-order?"</i></li>
            </ul>
          </div>
        </div>
      </div>

      <!-- Chat Input Field -->
      <form id="aiChatForm" onsubmit="handleAiChatSubmit(event)" style="padding: 12px 14px; background: #F8FAFC; border-top: 1px solid #E2E8F0; display: flex; gap: 8px;">
        <input type="text" id="aiChatInput" placeholder="Ask anything about sales trends, projected stocks, or restock needs..." style="flex: 1; padding: 9px 12px; font-size: 13px; border: 1.5px solid #CBD5E1; border-radius: 8px;" required>
        <button type="submit" class="btn primary" style="padding: 9px 18px; font-size: 12.5px;">Ask AI</button>
      </form>
    </div>

    <!-- Projected Restock & Demand Table -->
    <div class="panel">
      <div class="panel-head">
        <div>
          <h3>AI 30-Day Restocking Recommendations</h3>
          <p>Projected demand based on <?= $analysisDays ?>-day run rate + 7-day safety buffer</p>
        </div>
        <button type="button" class="btn light" onclick="window.print()" style="font-size: 12px;">Print / Export Report</button>
      </div>

      <div class="table-wrap">
        <table>
          <thead>
            <tr>
              <th>Tire Item &amp; Size</th>
              <th>Current Stock</th>
              <th>Sales (Past <?= $analysisDays ?>d)</th>
              <th>Run Rate</th>
              <th>Days to Empty</th>
              <th>30-Day Demand</th>
              <th>AI Restock Order</th>
              <th>Urgency Status</th>
            </tr>
          </thead>
          <tbody>
            <?php if (empty($itemForecasts)): ?>
              <tr><td colspan="8" class="empty">No inventory data available for this selection.</td></tr>
            <?php endif; ?>
            <?php foreach ($itemForecasts as $fc): ?>
              <tr>
                <td>
                  <b><?= h($fc['brand']) ?> <?= h($fc['tire_size']) ?></b>
                  <small class="subline"><?= h($fc['model_pattern']) ?> &bull; <code><?= h($fc['sku']) ?></code></small>
                </td>
                <td><b><?= (int)$fc['current_stock'] ?></b> <?= h($fc['unit']) ?></td>
                <td><?= (int)$fc['sold_period'] ?> pcs</td>
                <td><?= number_format($fc['weekly_rate'], 1) ?> pcs/wk</td>
                <td>
                  <?php if ($fc['days_left'] <= 7): ?>
                    <span style="color: #DC2626; font-weight: 700;"><?= $fc['days_left'] ?> days</span>
                  <?php elseif ($fc['days_left'] <= 14): ?>
                    <span style="color: #D97706; font-weight: 700;"><?= $fc['days_left'] ?> days</span>
                  <?php elseif ($fc['days_left'] >= 999): ?>
                    <span style="color: #94A3B8;">No sales</span>
                  <?php else: ?>
                    <span><?= $fc['days_left'] ?> days</span>
                  <?php endif; ?>
                </td>
                <td><b><?= (int)$fc['demand_30d'] ?> pcs</b></td>
                <td>
                  <?php if ($fc['order_needed_30d'] > 0): ?>
                    <b style="color: #D97706; font-size: 13.5px;">+<?= (int)$fc['order_needed_30d'] ?> pcs</b>
                  <?php else: ?>
                    <span style="color: #059669; font-size: 12px;">Sufficient</span>
                  <?php endif; ?>
                </td>
                <td>
                  <?php if (strpos($fc['urgency'], 'Critical') !== false): ?>
                    <span class="pill pill-red"><?= h($fc['urgency']) ?></span>
                  <?php elseif (strpos($fc['urgency'], 'High Risk') !== false || strpos($fc['urgency'], 'Order Needed') !== false): ?>
                    <span class="pill pill-amber"><?= h($fc['urgency']) ?></span>
                  <?php elseif (strpos($fc['urgency'], 'Excess') !== false): ?>
                    <span class="pill pill-blue"><?= h($fc['urgency']) ?></span>
                  <?php else: ?>
                    <span class="pill pill-green"><?= h($fc['urgency']) ?></span>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>

  <!-- Client-side Conversational AI Script -->
  <script>
    const aiData = <?= json_encode([
        'days'        => $analysisDays,
        'scope'       => strip_tags($activeScopeText),
        'total_sold'  => $totalPcsSoldAll,
        'top_sellers' => array_values($topSellingItems),
        'restock'     => array_values($urgentRestockList),
        'all_items'   => array_values($itemForecasts)
    ]) ?>;

    function askAiQuestion(q) {
      const input = document.getElementById('aiChatInput');
      if (input) {
        input.value = q;
      }
      processAiQuestion(q);
    }

    function handleAiChatSubmit(e) {
      if (e) {
        e.preventDefault();
        e.stopPropagation();
      }
      const input = document.getElementById('aiChatInput');
      const q = input.value.trim();
      if (!q) return false;
      input.value = '';
      processAiQuestion(q);
      return false;
    }

    function processAiQuestion(q) {
      appendChatMessage('User', q, '#0B132B', '#FFFFFF', true);

      // Conversational Engine: Parse question and generate contextual insights
      setTimeout(() => {
        const reply = generateAiResponse(q);
        appendChatMessage('AI', reply, '#F1F5F9', '#1E293B', false);
      }, 300);
    }

    function appendChatMessage(sender, htmlContent, bg, color, isUser) {
      const log = document.getElementById('aiChatLog');
      const row = document.createElement('div');
      row.style.cssText = 'display: flex; gap: 10px; align-items: flex-start;' + (isUser ? 'flex-direction: row-reverse;' : '');

      const avatar = document.createElement('div');
      avatar.style.cssText = 'width: 28px; height: 28px; border-radius: 50%; font-weight: 800; font-size: 11.5px; display: flex; align-items: center; justify-content: center; flex-shrink: 0;' +
        (isUser ? 'background: #0B132B; color: #FFFFFF;' : 'background: #C5A059; color: #0B132B;');
      avatar.textContent = isUser ? 'You' : 'AI';

      const bubble = document.createElement('div');
      bubble.style.cssText = 'background: ' + bg + '; color: ' + color + '; border-radius: 12px; padding: 11px 14px; font-size: 12.5px; line-height: 1.45; max-width: 85%;';
      bubble.innerHTML = htmlContent;

      row.appendChild(avatar);
      row.appendChild(bubble);
      log.appendChild(row);
      log.scrollTop = log.scrollHeight;
    }

    function generateAiResponse(query) {
      const q = query.toLowerCase().trim();

      // 1. Polite Greetings & Courtesy
      const greetings = ['hello', 'hi', 'hey', 'good morning', 'good afternoon', 'good evening', 'kumusta', 'kamusta', 'sup'];
      if (greetings.some(g => q === g || q.startsWith(g + ' ') || q.endsWith(' ' + g))) {
        return "Hello! I am your <b>KM Castillo AI Tire Inventory Advisor</b>. I can assist you with tire sales run rates, 30-day restock orders, stockout risks, and branch stock balances for Sun Maru, Marpe, and CMR8.<br><br>How can I assist your inventory operations today?";
      }
      if (q === 'thank you' || q === 'thanks' || q === 'salamat' || q.includes('thank you') || q.includes('salamat')) {
        return "You're welcome! Let me know if you need any other tire forecasts, restock recommendations, or transfer calculations.";
      }

      // 2. Help / Capabilities
      if (q === 'help' || q.includes('what can you do') || q.includes('features') || q.includes('tulong') || q.includes('who are you')) {
        return "I am the dedicated <b>AI Inventory Advisor</b> for the KM Castillo Tire Inventory System. Here is what I can calculate from your live database:<br><ul style='margin:6px 0 0 16px; padding:0;'><li><b>Top Moving Tires:</b> Fastest-selling sizes and patterns.</li><li><b>30-Day Restock Forecasting:</b> Order recommendations with safety buffers.</li><li><b>Stockout Risk Alert:</b> Tires with under 14 days of remaining stock.</li><li><b>Branch Transfers:</b> Identifying slow-moving inventory to balance across stores.</li><li><b>Brand & Size Lookups:</b> Checking specific tires like <i>Bridgestone</i>, <i>Michelin</i>, or <i>195/65R15</i>.</li></ul>";
      }

      // 3. Brand Search (e.g. Bridgestone, Michelin, Goodyear, Yokohama, Dunlop, Sailun, Maxxis)
      const brands = ['bridgestone', 'michelin', 'goodyear', 'yokohama', 'dunlop', 'sailun', 'maxxis'];
      const matchedBrand = brands.find(b => q.includes(b));
      if (matchedBrand && (q.includes('stock') || q.includes('sale') || q.includes('status') || q.includes('how') || q.includes('ilan') || q.includes('marami') || q.length < 20)) {
        const brandItems = aiData.all_items.filter(i => (i.brand || '').toLowerCase().includes(matchedBrand));
        if (brandItems.length > 0) {
          let totalStock = brandItems.reduce((acc, i) => acc + (i.current_stock || 0), 0);
          let totalSold = brandItems.reduce((acc, i) => acc + (i.sold_period || 0), 0);
          let res = "Here is the performance for <b>" + matchedBrand.toUpperCase() + "</b> across your inventory:<br>";
          res += "• Total Current Stock: <b>" + totalStock + " pcs</b><br>";
          res += "• Past " + aiData.days + "-Day Sales: <b>" + totalSold + " pcs</b><br><br>";
          res += "<b>SKU Breakdown:</b><ul style='margin:4px 0 0 16px; padding:0;'>";
          brandItems.slice(0, 5).forEach(i => {
            res += "<li><b>" + i.tire_size + "</b> (" + i.model_pattern + "): " + i.current_stock + " pcs in stock (" + i.sold_period + " sold)</li>";
          });
          res += "</ul>";
          return res;
        }
      }

      // 4. Specific Size Search (e.g., 195/65R15, 205/55R16, 265/70R17)
      const sizeMatch = q.match(/\d{3}\/\d{2}\s*r\s*\d{2}/i) || q.match(/\d{3}-\d{2}\s*r\s*\d{2}/i);
      if (sizeMatch) {
        const targetSize = sizeMatch[0].replace(/\s+/g, '').toUpperCase();
        const matchedItems = aiData.all_items.filter(i => (i.tire_size || '').replace(/\s+/g, '').toUpperCase().includes(targetSize));
        if (matchedItems.length > 0) {
          let res = "Here is the inventory status for size <b>" + targetSize + "</b>:<br><ul style='margin:6px 0 0 16px; padding:0;'>";
          matchedItems.forEach(i => {
            res += "<li><b>" + i.brand + " " + i.tire_size + "</b> (" + i.model_pattern + "): <b>" + i.current_stock + " pcs</b> available (Run rate: ~" + i.daily_rate.toFixed(1) + " pcs/day, " + i.sold_period + " sold in " + aiData.days + "d)</li>";
          });
          res += "</ul>";
          return res;
        }
      }

      // 5. Top sellers intent
      if (q.includes('top') || q.includes('best') || q.includes('fast') || q.includes('mabilis') || q.includes('mabili') || q.includes('pinakamabenta') || q.includes('lakas')) {
        if (!aiData.top_sellers || aiData.top_sellers.length === 0) {
          return "Based on your <b>" + aiData.days + "-day</b> history, no tire sales (Stock OUT) have been recorded yet in this scope.";
        }
        let res = "Here are your <b>fastest-moving tire SKUs</b> over the past " + aiData.days + " days:<br><ol style='margin:6px 0 0 16px; padding:0;'>";
        aiData.top_sellers.slice(0, 5).forEach(item => {
          res += "<li><b>" + item.brand + " " + item.tire_size + "</b> (" + item.model_pattern + ") — <b>" + item.sold_period + " pcs sold</b> (Current Stock: " + item.current_stock + " pcs)</li>";
        });
        res += "</ol><br>💡 <i>Recommendation: Ensure healthy buffer inventory for these top 5 SKUs to prevent missed sales.</i>";
        return res;
      }

      // 6. Restock needed intent
      if (q.includes('restock') || q.includes('order') || q.includes('need') || q.includes('kailangan') || q.includes('kulang') || q.includes('ubos') || q.includes('reorder') || q.includes('bili')) {
        if (!aiData.restock || aiData.restock.length === 0) {
          return "Great news! Current stock balances across all registered tires are sufficient for the next 30 days based on your recent sales velocity.";
        }
        let res = "Here is the <b>AI Recommended 30-Day Restock List</b> based on current sales speed:<br><ul style='margin:6px 0 0 16px; padding:0;'>";
        aiData.restock.slice(0, 5).forEach(item => {
          res += "<li><b>" + item.brand + " " + item.tire_size + "</b>: Order <b>+" + item.order_needed_30d + " pcs</b> (Current: " + item.current_stock + " pcs, 30d Demand: ~" + item.demand_30d + " pcs)</li>";
        });
        res += "</ul><br>⚠️ <i>Action: Placing purchase orders for these items now will protect against stockouts over the next month.</i>";
        return res;
      }

      // 7. Stockout countdown intent
      if (q.includes('out of stock') || q.includes('empty') || q.includes('run out') || q.includes('maubos') || q.includes('paubos') || q.includes('countdown') || q.includes('danger') || q.includes('risk')) {
        const atRisk = aiData.all_items.filter(i => i.days_left <= 14 && i.sold_period > 0);
        if (atRisk.length === 0) {
          return "All actively selling tires have more than 14 days of supply remaining at current sales run rates.";
        }
        let res = "⚠️ <b>Warning: The following tire items are at high risk of running out soon:</b><br><ul style='margin:6px 0 0 16px; padding:0;'>";
        atRisk.slice(0, 5).forEach(item => {
          const daysText = item.days_left <= 0 ? "<span style='color:#DC2626; font-weight:700;'>OUT OF STOCK TODAY</span>" : "<span style='color:#D97706; font-weight:700;'>" + item.days_left + " days remaining</span>";
          res += "<li><b>" + item.brand + " " + item.tire_size + "</b> (" + item.sku + ") — " + daysText + " (Stock: " + item.current_stock + " pcs)</li>";
        });
        res += "</ul>";
        return res;
      }

      // 8. Transfer / Excess intent
      if (q.includes('transfer') || q.includes('slow') || q.includes('sobra') || q.includes('excess') || q.includes('intercompany') || q.includes('lipat') || q.includes('stagnant')) {
        const slow = aiData.all_items.filter(i => i.urgency.includes('Excess') || (i.current_stock > 10 && i.sold_period <= 2));
        if (slow.length === 0) {
          return "No excessive or stagnant tire inventories detected across branches.";
        }
        let res = "🔄 <b>Smart Transfer Opportunity:</b> The following SKUs have high stock with low recent sales, making them ideal candidates for inter-branch or intercompany transfers:<br><ul style='margin:6px 0 0 16px; padding:0;'>";
        slow.slice(0, 4).forEach(item => {
          res += "<li><b>" + item.brand + " " + item.tire_size + "</b>: Has <b>" + item.current_stock + " pcs</b> sitting with only " + item.sold_period + " pcs sold in " + aiData.days + " days.</li>";
        });
        res += "</ul><br>💡 <i>Tip: Check if another sister branch has demand for these sizes before placing fresh supplier orders.</i>";
        return res;
      }

      // 9. General Inventory Status / Summary / Overview intent
      if (q.includes('summary') || q.includes('overview') || q.includes('status') || q.includes('total') || q.includes('report') || q.includes('inventory') || q.includes('stock') || q.includes('ilan') || q.includes('bilang') || q.includes('dami') || q.includes('balance')) {
        const totalStock = aiData.all_items.reduce((acc, i) => acc + (i.current_stock || 0), 0);
        return "Here is your <b>Inventory Overview</b> for <i>" + aiData.scope + "</i> over the past <b>" + aiData.days + " days</b>:<br>" +
          "• Total Current Tires in Stock: <b>" + totalStock + " pcs</b><br>" +
          "• Total Tires Sold (Out): <b>" + aiData.total_sold + " pcs</b><br>" +
          "• SKUs Needing Reorder: <b>" + (aiData.restock ? aiData.restock.length : 0) + " items</b><br>" +
          "• Active Moving SKUs: <b>" + (aiData.top_sellers ? aiData.top_sellers.length : 0) + " items</b>.<br><br>" +
          "💡 <i>You can ask: 'What are our top sellers?' or 'Which tires do we need to order?'</i>";
      }

      // 10. Check if query is related to company, branches, or movements
      const domainTerms = [
        'tire', 'tires', 'gulong', 'sku', 'pattern', 'size', 'wheel', 'rubber',
        'sun maru', 'sunmaru', 'marpe', 'cmr8', 'branch', 'store', 'bodega', 'warehouse',
        'tmapua', 'mapua', 'yuseco', 'morong', 'dinalupihan', 'sta. cruz', 'sta cruz', 'n.e', 'nueva ecija', 'manila',
        'movement', 'delivery', 'dispatch', 'receive', 'adjustment', 'audit',
        'supplier', 'velocity', 'run rate', 'buffer', 'buffer stock', 'lead time',
        'sales', 'benta', 'bentahe', 'demand', 'forecast', 'projection', 'predict',
        'admin', 'staff', 'user', 'permission', 'quickbooks', 'accounting'
      ];

      const isDomainRelated = domainTerms.some(term => q.includes(term));

      if (isDomainRelated) {
        return "I found data related to your query in your tire inventory system. For <i>" + aiData.scope + "</i>, you currently have <b>" + aiData.total_sold + " pcs sold</b> and <b>" + (aiData.restock ? aiData.restock.length : 0) + " items</b> flagged for restocking.<br><br>Could you be more specific? For example, you can ask:<br>• <i>'What are our top selling tires?'</i><br>• <i>'What tires should we restock?'</i><br>• <i>'Which tires are at risk of running out?'</i>";
      }

      // 11. STRICT BOUNDARY: The question is NOT related to the inventory or system!
      return "I'm sorry, but I am an AI assistant specifically dedicated to the <b>KM Castillo Tire Inventory System</b>, so I can only answer questions related to our tire stocks, sales trends, restock recommendations, and branch movements. I can't answer general questions outside of our inventory operations.<br><br>" +
        "<i>Feel free to ask me questions like:</i>" +
        "<ul style='margin:6px 0 0 16px; padding:0; line-height: 1.6;'>" +
        "<li><i>\"What are our top selling tires?\"</i></li>" +
        "<li><i>\"What tires do we need to restock for the next 30 days?\"</i></li>" +
        "<li><i>\"Which tires are at risk of running out of stock?\"</i></li>" +
        "<li><i>\"Are there slow-moving tires we can transfer between companies?\"</i></li>" +
        "</ul>";
    }
  </script>
  <?php endif; ?>

<?php elseif ($page === 'settings'): ?>
  <?php
    if (!is_admin()) {
        http_response_code(403);
        echo '<div class="panel"><h3>Access Restricted</h3><p>Administrator privileges (Super_Admin or Company_Admin) are required to manage System Branding &amp; Report Settings.</p><a href="index.php" class="btn primary" style="margin-top:12px;">Return to Dashboard</a></div>';
    } else {
        $isSuper = is_superadmin();
        $ts = get_tire_settings($pdo);
  ?>
  <style>
    .tire-cfg-panel { max-width: 960px; }
    .tire-cfg-section {
      background: #F8FAFC;
      border: 1px solid #E2E8F0;
      border-radius: 12px;
      padding: 18px 20px;
      margin-bottom: 16px;
    }
    .tire-cfg-grid {
      display: grid;
      grid-template-columns: repeat(2, minmax(0, 1fr));
      gap: 14px 16px;
    }
    .tire-cfg-full { grid-column: 1 / -1; }
    .tire-cfg-label {
      display: block;
      font-size: 12px;
      font-weight: 700;
      color: #334155;
      margin-bottom: 6px;
      letter-spacing: 0.1px;
    }
    .tire-cfg-panel .input {
      display: block;
      width: 100%;
      height: 42px;
      padding: 9px 13px;
      font-size: 13.5px;
      font-weight: 500;
      color: #0F172A;
      background: #FFFFFF;
      border: 1.5px solid #CBD5E1;
      border-radius: 9px;
      box-sizing: border-box;
      transition: border-color 0.16s ease, box-shadow 0.16s ease, background-color 0.16s ease;
    }
    .tire-cfg-panel .input:hover:not([readonly]) {
      border-color: #94A3B8;
    }
    .tire-cfg-panel .input:focus {
      outline: none;
      border-color: #2563EB;
      box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.14);
    }
    .tire-cfg-panel .input[readonly] {
      background: #F1F5F9;
      color: #64748B;
      border-color: #CBD5E1;
      border-style: dashed;
      cursor: not-allowed;
    }
    @media (max-width: 768px) {
      .tire-cfg-grid { grid-template-columns: 1fr; }
      .tire-cfg-panel .input { font-size: 16px; }
    }
  </style>
  <div class="panel tire-cfg-panel">
    <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:16px;">
      <div>
        <h2 style="margin:0;color:#0B132B;">&#9881; System Branding &amp; Report Settings</h2>
        <p style="margin:4px 0 0;color:#64748B;font-size:13px;">
          Eliminates hardcoded firm names, report headers, signatories, and default reorder thresholds while enforcing role hierarchy.
        </p>
      </div>
      <span class="badge" style="background:<?= $isSuper ? '#FEF3C7;color:#92400E;border:1px solid #FCD34D;' : '#DBEAFE;color:#1E40AF;border:1px solid #93C5FD;' ?>padding:5px 12px;border-radius:999px;font-weight:800;font-size:12px;">
        <?= $isSuper ? 'Super_Admin — Full Global & Report Access' : 'Company_Admin — Signatories & Reorder Access' ?>
      </span>
    </div>

    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="save_tire_settings">

      <div class="tire-cfg-section">
        <h4 style="margin:0 0 12px;color:#0B132B;display:flex;align-items:center;gap:8px;">
          1. Global System &amp; PDF Report Branding
          <?php if (!$isSuper): ?>
            <span style="font-size:11px;font-weight:700;color:#B45309;background:#FEF3C7;padding:2px 8px;border-radius:999px;">&#128274; Super_Admin Only</span>
          <?php endif; ?>
        </h4>
        <div class="tire-cfg-grid">
          <div>
            <label class="tire-cfg-label">Sidebar Brand Name</label>
            <input type="text" name="system_brand_name" value="<?= h($ts['system_brand_name']) ?>" <?= $isSuper ? 'required' : 'readonly' ?> class="input">
          </div>
          <div>
            <label class="tire-cfg-label">Sidebar Subtitle</label>
            <input type="text" name="system_subtitle" value="<?= h($ts['system_subtitle']) ?>" <?= $isSuper ? 'required' : 'readonly' ?> class="input">
          </div>
          <div>
            <label class="tire-cfg-label">Official Firm Heading (PDF Reports)</label>
            <input type="text" name="firm_name" value="<?= h($ts['firm_name']) ?>" <?= $isSuper ? 'required' : 'readonly' ?> class="input">
          </div>
          <div>
            <label class="tire-cfg-label">Firm Tagline (Audit Stamp)</label>
            <input type="text" name="firm_tagline" value="<?= h($ts['firm_tagline']) ?>" <?= $isSuper ? 'required' : 'readonly' ?> class="input">
          </div>
          <div class="tire-cfg-full">
            <label class="tire-cfg-label">PDF Report Footer Line</label>
            <input type="text" name="report_footer" value="<?= h($ts['report_footer']) ?>" <?= $isSuper ? 'required' : 'readonly' ?> class="input">
          </div>
        </div>
      </div>

      <div class="tire-cfg-section">
        <h4 style="margin:0 0 12px;color:#0B132B;">2. Report Signatories &amp; Default Inventory Thresholds (Super_Admin &amp; Company_Admin)</h4>
        <div class="tire-cfg-grid">
          <div>
            <label class="tire-cfg-label">Signatory 1 Title (Prepared By)</label>
            <input type="text" name="signatory_1_title" value="<?= h($ts['signatory_1_title']) ?>" required class="input">
          </div>
          <div>
            <label class="tire-cfg-label">Default SKU Reorder Level (pcs)</label>
            <input type="number" min="0" max="9999" name="default_reorder_level" value="<?= h($ts['default_reorder_level']) ?>" required class="input">
          </div>
          <div>
            <label class="tire-cfg-label">Signatory 2 Title (Certified By)</label>
            <input type="text" name="signatory_2_title" value="<?= h($ts['signatory_2_title']) ?>" required class="input">
          </div>
          <div>
            <label class="tire-cfg-label">Signatory 2 Name (Blank = Signature Line)</label>
            <input type="text" name="signatory_2_name" value="<?= h($ts['signatory_2_name']) ?>" placeholder="Leave blank for manual signature line" class="input">
          </div>
          <div class="tire-cfg-full">
            <label class="tire-cfg-label">Signatory 2 Role / Subtitle</label>
            <input type="text" name="signatory_2_role" value="<?= h($ts['signatory_2_role']) ?>" required class="input">
          </div>
          <div>
            <label class="tire-cfg-label">Signatory 3 Title (Approved By)</label>
            <input type="text" name="signatory_3_title" value="<?= h($ts['signatory_3_title']) ?>" required class="input">
          </div>
          <div>
            <label class="tire-cfg-label">Signatory 3 Name</label>
            <input type="text" name="signatory_3_name" value="<?= h($ts['signatory_3_name']) ?>" required class="input">
          </div>
          <div class="tire-cfg-full">
            <label class="tire-cfg-label">Signatory 3 Role / Subtitle</label>
            <input type="text" name="signatory_3_role" value="<?= h($ts['signatory_3_role']) ?>" required class="input">
          </div>
        </div>
      </div>

      <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;">
        <button type="submit" class="btn primary">&#128190; Save Branding &amp; Report Settings</button>
        <a href="export.php?type=balances_pdf" target="_blank" class="btn" style="background:#0F766E;color:#fff;">&#128196; Preview PDF Report</a>
      </div>
    </form>
  </div>
  <?php } ?>

<?php elseif ($page === 'change_password'): ?>
  <style>
    .tire-pw-panel { max-width: 540px; }
    .tire-pw-label {
      display: block;
      font-size: 12px;
      font-weight: 700;
      color: #334155;
      margin-bottom: 6px;
    }
    .tire-pw-wrap {
      position: relative;
      display: flex;
      align-items: center;
    }
    .tire-pw-panel .input {
      display: block;
      width: 100%;
      height: 44px;
      padding: 10px 72px 10px 14px;
      font-size: 14px;
      font-weight: 500;
      color: #0F172A;
      background: #FFFFFF;
      border: 1.5px solid #CBD5E1;
      border-radius: 9px;
      box-sizing: border-box;
      transition: border-color 0.16s ease, box-shadow 0.16s ease;
    }
    .tire-pw-panel .input:hover {
      border-color: #94A3B8;
    }
    .tire-pw-panel .input:focus {
      outline: none;
      border-color: #2563EB;
      box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.14);
    }
    .tire-pw-toggle {
      position: absolute;
      right: 8px;
      background: #F1F5F9;
      border: 1px solid #CBD5E1;
      color: #334155;
      font-size: 11.5px;
      font-weight: 700;
      padding: 5px 10px;
      border-radius: 6px;
      cursor: pointer;
    }
    .tire-pw-toggle:hover {
      background: #E2E8F0;
    }
    @media (max-width: 768px) {
      .tire-pw-panel .input { font-size: 16px; }
    }
  </style>
  <div class="panel tire-pw-panel">
    <h2 style="margin:0 0 6px;color:#0B132B;">&#128274; Change My Password</h2>
    <p style="margin:0 0 18px;color:#64748B;font-size:13px;">
      Signed in as <b><?= h($u['name'] ?? '') ?></b> (<code><?= h($u['username'] ?? '') ?></code> &bull; <?= h($u['role'] ?? 'Staff') ?>).
    </p>
    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="change_own_password">
      <div style="display:flex;flex-direction:column;gap:14px;">
        <div>
          <label class="tire-pw-label">Current Password *</label>
          <div class="tire-pw-wrap">
            <input type="password" id="tire_cur_pw" name="current_password" required autocomplete="current-password" class="input" placeholder="Enter your current password">
            <button type="button" class="tire-pw-toggle" data-pw-toggle="tire_cur_pw">Show</button>
          </div>
        </div>
        <div>
          <label class="tire-pw-label">New Password * (Minimum 8 characters)</label>
          <div class="tire-pw-wrap">
            <input type="password" id="tire_new_pw" name="new_password" required minlength="8" autocomplete="new-password" class="input" placeholder="At least 8 characters">
            <button type="button" class="tire-pw-toggle" data-pw-toggle="tire_new_pw">Show</button>
          </div>
        </div>
        <div>
          <label class="tire-pw-label">Confirm New Password *</label>
          <div class="tire-pw-wrap">
            <input type="password" id="tire_cfm_pw" name="confirm_password" required minlength="8" autocomplete="new-password" class="input" placeholder="Re-enter your new password">
            <button type="button" class="tire-pw-toggle" data-pw-toggle="tire_cfm_pw">Show</button>
          </div>
        </div>
        <div style="display:flex;gap:10px;margin-top:6px;flex-wrap:wrap;">
          <button type="submit" class="btn primary">&#128190; Update Password</button>
          <a href="index.php?page=dashboard" class="btn" style="background:#F1F5F9;color:#334155;">Cancel</a>
        </div>
      </div>
    </form>
  </div>
  <script>
    document.querySelectorAll('[data-pw-toggle]').forEach(function(btn) {
      btn.addEventListener('click', function() {
        var inp = document.getElementById(btn.getAttribute('data-pw-toggle'));
        if (!inp) return;
        var isPw = inp.type === 'password';
        inp.type = isPw ? 'text' : 'password';
        btn.textContent = isPw ? 'Hide' : 'Show';
      });
    });
  </script>

<?php else: ?>
  <div class="panel">
    <h3>Page Not Found or Access Restricted</h3>
    <p>You do not have permission to access the requested inventory view.</p>
    <a href="index.php" class="btn primary" style="margin-top: 14px;">Return to Dashboard</a>
  </div>
<?php endif; ?>

<?php require 'includes/footer.php'; ?>
