<?php
/**
 * Demo Company Official Generic Multi-Industry Inventory Seeder
 * Seeds 38 universal products across 8 business categories, branch inventory across
 * Demo Company's 3 branches, and sample Stock In, Stock Out, Transfers, and Adjustments.
 */

require_once __DIR__ . '/tire_pricing_sync.php';

function get_demo_catalog_seed_items(): array {
    // [sku, category, brand, variant_size (tire_size), model_name (model_pattern), unit, reorder_level, description, [main_qty, north_qty, south_qty]]
    return [
        // 1. Electronics, IT & Appliances
        ['SKU-ELEC-LAPTOP-PRO15',  'electronics', 'LenovoPro',   '15.6-INCH / 16GB',  'ThinkBook 15 Gen 5 Business Laptop',      'pcs', 5,  'Corporate & retail workstation laptop with 512GB NVMe SSD', [18, 12, 9]],
        ['SKU-ELEC-POS-TERM01',    'electronics', 'SunmiTech',   '15.6" DUAL TOUCH',  'T2 Pro All-in-One POS Terminal',          'set', 4,  'Retail & restaurant dual-display touchscreen POS system',   [14, 8,  6]],
        ['SKU-ELEC-SCANNER-2D',    'electronics', 'ZebraTech',   '2D WIRELESS USB',   'DS2278 Cordless 2D Barcode Scanner',      'pcs', 8,  'Omnidirectional 1D/2D QR & barcode scanner for checkout',   [32, 24, 18]],
        ['SKU-ELEC-UPS-1500VA',    'electronics', 'APC Power',   '1500VA / 900W',     'Smart-UPS Line Interactive AVR',          'pcs', 6,  'Battery backup & surge protection for servers and POS',     [22, 15, 10]],
        ['SKU-ELEC-MON-27UHD',     'electronics', 'DellUltra',   '27-INCH 4K UHD',    'UltraSharp USB-C Hub Monitor U2723',      'pcs', 5,  '4K IPS business display with 65W USB-C power delivery',     [15, 10, 7]],
        ['SKU-ELEC-PRINTER-TANK',  'electronics', 'EpsonBiz',    'A4 / LEGAL ADF',    'EcoTank L5290 Wi-Fi Duplex All-in-One',   'pcs', 5,  'High-volume continuous ink tank business printer',          [20, 14, 11]],

        // 2. Hardware, Tools & Construction
        ['SKU-HDW-DRILL-18V',      'hardware',    'MakitaPro',   '18V LXT 4.0AH',     'Brushless Cordless Hammer Drill Kit',     'set', 6,  'Heavy-duty cordless impact drill driver with dual battery', [25, 18, 14]],
        ['SKU-HDW-GRINDER-850W',   'hardware',    'BoschPro',    '100MM / 850W',      'GWS 850 Professional Angle Grinder',      'pcs', 8,  '4-inch heavy-duty industrial metal & masonry grinder',      [30, 22, 16]],
        ['SKU-HDW-GENSET-5KW',     'hardware',    'HondaPower',  '5.5KW / 220V',      'Silent Inverter Commercial Generator',    'pcs', 3,  'Backup standby generator for stores and construction sites',[6,  4,  3]],
        ['SKU-HDW-PAINT-ELAST20L', 'hardware',    'BoysenPro',   '20-LITER PAIL',     'Permacoat Elastomeric Exterior Paint',    'can', 10, 'Weather-resistant elastomeric wall & roof coating',          [45, 35, 28]],
        ['SKU-HDW-LED-HIGHBAY150', 'hardware',    'PhilipsLED',  '150W / 6500K IP65', 'CoreLine Industrial UFO High-Bay Light',  'pcs', 10, 'Energy-saving warehouse & showroom ceiling fixture',        [40, 30, 20]],
        ['SKU-HDW-LADDER-8FT',     'hardware',    'WernerSafe',  '8-FOOT / 300LBS',   'Heavy-Duty Fiberglass A-Frame Ladder',    'pcs', 5,  'Non-conductive industrial safety step ladder',              [12, 9,  5]],

        // 3. Office & Commercial Supplies
        ['SKU-OFF-PAPER-A4BOX',    'office',      'PaperOne',    'A4 80GSM (5 REAM)', 'All-Purpose Premium Copy Paper Box',      'box', 15, '5 reams (2,500 sheets) high-whiteness laser & inkjet paper',[85, 60, 45]],
        ['SKU-OFF-CHAIR-ERGO',     'office',      'HermanStyle', 'HIGH-BACK MESH',    'ErgoPro Executive Office Task Chair',     'pcs', 6,  'Breathable mesh office chair with adjustable lumbar',       [16, 12, 8]],
        ['SKU-OFF-CABINET-4DRW',   'office',      'SteelCraft',  '4-DRAWER LATERAL',  'Heavy-Duty Steel Filing Cabinet',         'pcs', 4,  'Lockable powder-coated steel legal/A4 document cabinet',    [10, 7,  4]],
        ['SKU-OFF-TONER-85A',      'office',      'HP Original', 'CE285A HIGH YIELD', 'LaserJet Black Toner Cartridge 85A',      'pcs', 10, 'Original monochrome laser toner (2,000-page yield)',        [38, 25, 19]],
        ['SKU-OFF-SAFE-DIGITAL',   'office',      'SentrySafe',  '45KG / DIGITAL',    'Fireproof Commercial Cash & Vault Safe',  'pcs', 3,  'Dual digital keypad + override key fire-resistant safe',    [8,  5,  3]],

        // 4. General Merchandise & Retail Goods
        ['SKU-GEN-SHELF-5TIER',    'general',     'RackMaster',  '180X90X45CM 5-TIER','Boltless Heavy-Duty Steel Storage Rack',  'set', 8,  '200kg per shelf modular warehouse & backroom shelving',     [28, 20, 15]],
        ['SKU-GEN-TROLLEY-300KG',  'general',     'PrestarPro',  '300KG FOLDABLE',    'Heavy-Duty Platform Hand Truck Trolley',  'pcs', 5,  'Silent caster warehouse & delivery pushcart trolley',       [18, 14, 10]],
        ['SKU-GEN-COOLER-45L',     'general',     'ColemanPro',  '45-LITER INSULATED','Xtreme Commercial Ice & Beverage Cooler', 'pcs', 6,  '5-day ice retention commercial catering & retail cooler',   [14, 10, 6]],
        ['SKU-GEN-DISPENSER-HC',   'general',     'Fujidenzo',   'BOTTOM-LOAD 3-TAP', 'Hot, Normal & Cold Water Dispenser',      'pcs', 4,  'Commercial stainless tank standing water dispenser',        [11, 8,  5]],
        ['SKU-GEN-FAN-IND26',      'general',     'AsahiPro',    '26-INCH INDUSTRIAL','Heavy-Duty Oscillating Industrial Fan',   'pcs', 5,  '3-speed high-velocity warehouse & commercial stand fan',    [16, 12, 9]],

        // 5. FMCG, Food & Consumer Goods
        ['SKU-FMCG-COFFEE-1KG',    'fmcg',        'BrewReserve', '1KG VALVE BAG',     'Signature Arabica & Robusta Whole Beans', 'pack',12, 'Medium-dark roast commercial cafe & office coffee beans',   [65, 48, 40]],
        ['SKU-FMCG-OIL-17L',       'fmcg',        'GoldenChef',  '17-LITER TIN',      '100% Pure Refined Vegetable Cooking Oil', 'can', 10, 'Cholesterol-free commercial foodservice frying oil',        [50, 38, 30]],
        ['SKU-FMCG-RICE-25KG',     'fmcg',        'RoyalGrain',  '25KG WOVEN SACK',   'Premium Long-Grain Jasmine Rice',         'pack',15, ' AAA commercial grade fragrant white jasmine rice',         [75, 55, 42]],
        ['SKU-FMCG-SANITIZER-1GAL','fmcg',        'CleanShield', '1 GALLON (3.78L)',  '75% Ethyl Alcohol Antiseptic Disinfectant','can',12, 'Hospital & commercial grade surface and hand sanitizer',    [60, 42, 35]],

        // 6. Industrial, Auto & Machinery Parts
        ['SKU-IND-BATTERY-N100',   'industrial',  'MotolitePro', 'N100 / 12V 100AH',  'TruckMaster Maintenance-Free Battery',    'pcs', 5,  'Heavy-duty commercial delivery truck & generator battery',  [14, 10, 4]],
        ['SKU-IND-OIL-15W40-18L',  'industrial',  'ShellRimula', '18-LITER PAIL',     'Rimula R4 X 15W-40 Diesel Engine Oil',    'can', 8,  'Fleet & heavy equipment diesel engine lubricant pail',      [24, 18, 12]],
        ['SKU-IND-PALLET-JACK3T',  'industrial',  'CrownLift',   '3.0-TON / 1220MM',  'Hydraulic Hand Pallet Truck PU Wheels',   'pcs', 3,  'Standard warehouse pallet mover with tandem polyurethane',  [7,  6,  4]],
        ['SKU-IND-COMPRESSOR-50L', 'industrial',  'VespaAir',    '2.5HP / 50-LITER',  'Direct-Drive Twin Cylinder Air Compressor','pcs',3,  '115 PSI portable shop & service bay air compressor',        [8,  5,  3]],

        // 7. Medical, Health & Safety Supplies
        ['SKU-MED-FIRSTAID-PRO',   'medical',     'SafeGuard',   '100-PERSON CABINET','OSHA/DOLE Workplace First Aid Kit',       'set', 5,  'Complete emergency trauma, bandage & antiseptic wall kit',  [16, 12, 10]],
        ['SKU-MED-EXTINGUISHER-10','medical',     'FireStop',    '10 LBS ABC DRY',    'Multi-Purpose Dry Chemical Extinguisher', 'pcs', 8,  'BFP-compliant 10lb monoammonium phosphate fire unit',       [30, 22, 18]],
        ['SKU-MED-PPE-HARDHAT',    'medical',     '3M Safety',   'ANSI Z89.1 RATCHET','SecureFit Industrial Safety Hard Hat',    'pcs', 12, 'High-visibility vented construction & warehouse helmet',    [55, 40, 30]],
        ['SKU-MED-GLOVES-NITRILE', 'medical',     'MediGrip',    'LARGE (100 PCS/BX)','Powder-Free Nitrile Exam & Work Gloves',  'box', 15, 'Textured fingertip disposable nitrile protective gloves',   [90, 70, 50]],

        // 8. Packaging & Warehouse Consumables
        ['SKU-PKG-STRETCH-500MM',  'packaging',   'WrapLock',    '500MM X 500M 23MIC','Industrial Pallet Stretch Film Roll',     'roll',15, 'High-tensile clear LLDPE cargo & pallet wrapping film',     [80, 65, 45]],
        ['SKU-PKG-TAPE-BOX72',     'packaging',   'ScotchPro',   '2-INCH X 100M (72)','Heavy-Duty Carton Sealing Tape Box',      'box', 8,  '72 rolls per master carton clear/tan packaging tape',       [26, 20, 15]],
        ['SKU-PKG-THERMAL-80MM',   'packaging',   'POSRoll',     '80MM X 70MM (50RL)','BPA-Free Thermal Receipt Paper Box',      'box', 10, '50 rolls per box high-contrast POS thermal paper',          [35, 25, 20]],
        ['SKU-PKG-BOX-CORRUGATED', 'packaging',   'PackStrong',  '60X40X40CM (20PCS)','Double-Wall Corrugated Balikbayan Box',   'pack',12, 'Bundle of 20 heavy-duty 5-ply shipping & storage boxes',    [48, 36, 24]],
    ];
}

function sync_official_branch_inventory(PDO $pdo, ?int $adminUserId = null): void {
    // 1. Ensure Demo Company exists
    $pdo->exec("
        INSERT INTO companies (code, name, description, logo, subscription_plan, plan_status, max_branches, max_users, ai_enabled, apk_enabled)
        VALUES ('DEMO', 'Demo Company', 'Demo Company — Multi-Industry Retail, Distribution & Commercial Enterprise', 'assets/images/logo.png', 'Custom', 'Active', 25, 50, 1, 1)
        ON DUPLICATE KEY UPDATE
            name = 'Demo Company',
            description = 'Demo Company — Multi-Industry Retail, Distribution & Commercial Enterprise',
            logo = COALESCE(NULLIF(logo, ''), 'assets/images/logo.png'),
            subscription_plan = 'Custom',
            plan_status = 'Active',
            ai_enabled = 1,
            apk_enabled = 1
    ");

    $demoCompId = (int)$pdo->query("SELECT id FROM companies WHERE code = 'DEMO' LIMIT 1")->fetchColumn();
    if (!$demoCompId) {
        return;
    }

    // 2. Ensure Demo Company's 3 Official Branches exist
    $demoBranches = [
        [$demoCompId, 'DEMO-MAIN',  'DEMO COMPANY - MAIN HEADQUARTERS',      'Makati Central Business District, Metro Manila', '0917-800-1001'],
        [$demoCompId, 'DEMO-NORTH', 'DEMO COMPANY - NORTH DISTRIBUTION HUB', 'Quezon City, North Metro Manila',                '0917-800-1002'],
        [$demoCompId, 'DEMO-SOUTH', 'DEMO COMPANY - SOUTH RETAIL & WAREHOUSE','Alabang, Muntinlupa City, Metro Manila',        '0917-800-1003'],
    ];
    $stBranch = $pdo->prepare("
        INSERT INTO branches (company_id, code, name, address, phone)
        VALUES (?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE
            company_id = VALUES(company_id),
            name = VALUES(name),
            address = VALUES(address),
            phone = VALUES(phone)
    ");
    foreach ($demoBranches as $db) {
        $stBranch->execute($db);
    }

    $branchMap = [];
    foreach ($pdo->query("SELECT id, code FROM branches WHERE company_id = {$demoCompId}")->fetchAll() as $br) {
        $branchMap[$br['code']] = (int)$br['id'];
    }
    $bMain  = $branchMap['DEMO-MAIN'] ?? 0;
    $bNorth = $branchMap['DEMO-NORTH'] ?? 0;
    $bSouth = $branchMap['DEMO-SOUTH'] ?? 0;

    // 3. Seed 38 Multi-Industry Generic Demo Items with SRP & Dealer Pricing
    $pricingMap = get_tire_catalog_pricing_data();
    $seedItems  = get_demo_catalog_seed_items();

    $stItem = $pdo->prepare("
        INSERT INTO items (sku, category, brand, tire_size, model_pattern, unit, srp_price, dealer_price, reorder_level, specification, description)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE
            category = VALUES(category),
            brand = VALUES(brand),
            tire_size = VALUES(tire_size),
            model_pattern = VALUES(model_pattern),
            unit = VALUES(unit),
            srp_price = COALESCE(srp_price, VALUES(srp_price)),
            dealer_price = COALESCE(dealer_price, VALUES(dealer_price)),
            specification = COALESCE(specification, VALUES(specification)),
            description = COALESCE(description, VALUES(description))
    ");

    $stCheckInv = $pdo->prepare("SELECT id FROM branch_inventory WHERE branch_id = ? AND item_id = ?");
    $stInsInv   = $pdo->prepare("INSERT INTO branch_inventory (branch_id, item_id, quantity, beginning_quantity, reorder_level) VALUES (?, ?, ?, ?, ?)");

    $itemIdsBySku = [];
    foreach ($seedItems as $row) {
        [$sku, $cat, $brand, $size, $model, $unit, $reorder, $desc, $qtys] = $row;
        $pInfo = $pricingMap[$sku] ?? ['srp' => 1500.00, 'dealer' => 1150.00, 'spec' => $desc];
        $stItem->execute([
            $sku,
            $cat,
            $brand,
            $size,
            $model,
            $unit,
            $pInfo['srp'],
            $pInfo['dealer'],
            $reorder,
            $pInfo['spec'],
            $desc
        ]);

        $stGetId = $pdo->prepare("SELECT id FROM items WHERE sku = ? LIMIT 1");
        $stGetId->execute([$sku]);
        $itemId = (int)$stGetId->fetchColumn();
        if (!$itemId) continue;
        $itemIdsBySku[$sku] = $itemId;

        $branchQtys = [
            $bMain  => (int)($qtys[0] ?? 15),
            $bNorth => (int)($qtys[1] ?? 10),
            $bSouth => (int)($qtys[2] ?? 8),
        ];
        foreach ($branchQtys as $bId => $qVal) {
            if ($bId <= 0) continue;
            $stCheckInv->execute([$bId, $itemId]);
            if (!$stCheckInv->fetchColumn()) {
                $stInsInv->execute([$bId, $itemId, $qVal, $qVal, $reorder]);
            }
        }
    }

    // 4. Seed Sample Movements, Transfers & Stock Adjustments if movements table is empty
    $movCount = (int)$pdo->query("SELECT COUNT(*) FROM movements")->fetchColumn();
    if ($movCount === 0 && $bMain > 0 && !empty($itemIdsBySku)) {
        $stMov = $pdo->prepare("
            INSERT INTO movements (branch_id, item_id, movement_type, quantity, balance_before, balance_after, reference_no, po_number, party_name, remarks, transaction_date, created_by)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");

        $sampleMovements = [
            [$bMain,  'SKU-ELEC-LAPTOP-PRO15',  'IN',  10, 10, 20, 'DR-2026-1001', 'PO-DEMO-8801', 'Lenovo Philippines Distribution', 'Supplier Delivery — Q4 Corporate Batch', '-6 days'],
            [$bMain,  'SKU-ELEC-LAPTOP-PRO15',  'OUT',  2, 20, 18, 'SI-2026-4401', 'PO-CLI-102',   'Apex Global Holdings Corp.',      'Corporate IT Equipment Purchase',        '-5 days'],
            [$bNorth, 'SKU-OFF-PAPER-A4BOX',    'IN',  30, 35, 65, 'DR-2026-1002', 'PO-DEMO-8805', 'PaperOne Commercial Supply',      'Monthly Office Paper Restock',           '-4 days'],
            [$bNorth, 'SKU-OFF-PAPER-A4BOX',    'OUT',  5, 65, 60, 'SI-2026-4408', 'PO-CLI-119',   'MetroBuild Construction Inc.',    'Office Supplies Wholesale Order',        '-3 days'],
            [$bSouth, 'SKU-HDW-DRILL-18V',      'OUT',  4, 18, 14, 'SI-2026-4415', 'PO-CLI-124',   'SNS Construction & Supply OPC',   'Contractor Power Tools Order',           '-2 days'],
            [$bMain,  'SKU-GEN-SHELF-5TIER',    'IN',  12, 16, 28, 'DR-2026-1010', 'PO-DEMO-8812', 'RackMaster Industrial Systems',   'Warehouse Rack Restock Delivery',        '-2 days'],
            [$bMain,  'SKU-FMCG-COFFEE-1KG',    'OUT', 10, 75, 65, 'SI-2026-4422', 'PO-CLI-131',   'Saints and Lattes Restaurant',    'Monthly Cafe Espresso Beans Supply',     '-1 day'],
            [$bNorth, 'SKU-ELEC-SCANNER-2D',    'OUT',  4, 28, 24, 'SI-2026-4429', 'PO-CLI-138',   'ZMD Ecommerce Corporation',       'Warehouse Barcode Scanner Upgrade',      '-12 hours'],
            [$bSouth, 'SKU-PKG-STRETCH-500MM',  'OUT',  8, 53, 45, 'SI-2026-4435', 'PO-CLI-142',   'Prime Cargo Logistics Phils.',    'Logistics Pallet Wrapping Film Order',   '-4 hours'],
            [$bMain,  'SKU-ELEC-POS-TERM01',    'OUT',  2, 16, 14, 'SI-2026-4440', 'PO-CLI-149',   'Golden Horizon Retail Corp.',     'Retail Branch POS Terminal Rollout',     '-1 hour'],
        ];

        foreach ($sampleMovements as $sm) {
            [$brId, $skuKey, $mType, $mQty, $bBef, $bAft, $refNo, $poNo, $party, $rem, $relTime] = $sm;
            $itId = $itemIdsBySku[$skuKey] ?? 0;
            if ($brId > 0 && $itId > 0) {
                $dt = date('Y-m-d H:i:s', strtotime($relTime));
                $stMov->execute([$brId, $itId, $mType, $mQty, $bBef, $bAft, $refNo, $poNo, $party, $rem, $dt, $adminUserId]);
            }
        }
    }

    // 5. Seed Sample Branch-to-Branch Transfers if transfers table is empty
    $trfCount = (int)$pdo->query("SELECT COUNT(*) FROM transfers")->fetchColumn();
    if ($trfCount === 0 && $bMain > 0 && $bNorth > 0 && $bSouth > 0) {
        $stTrf = $pdo->prepare("
            INSERT INTO transfers (transfer_ref, from_branch_id, to_branch_id, status, notes, dispatched_by, dispatched_at, received_by, received_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $stTrfItem = $pdo->prepare("INSERT INTO transfer_items (transfer_id, item_id, quantity) VALUES (?, ?, ?)");

        // Transfer 1: Received
        $stTrf->execute([
            'TRF-DEMO-2026-001',
            $bMain,
            $bNorth,
            'Received',
            'Replenishment of POS Scanners & Thermal Paper Rolls for North Distribution Hub',
            $adminUserId,
            date('Y-m-d H:i:s', strtotime('-3 days')),
            $adminUserId,
            date('Y-m-d H:i:s', strtotime('-2 days'))
        ]);
        $tId1 = (int)$pdo->lastInsertId();
        if ($tId1 && !empty($itemIdsBySku['SKU-ELEC-SCANNER-2D'])) {
            $stTrfItem->execute([$tId1, $itemIdsBySku['SKU-ELEC-SCANNER-2D'], 5]);
        }

        // Transfer 2: In Transit (Shows live badge in sidebar & notification bell for demo!)
        $stTrf->execute([
            'TRF-DEMO-2026-002',
            $bMain,
            $bSouth,
            'In Transit',
            'Urgent stock transfer of Cordless Drills & Safety Hard Hats to South Retail & Warehouse',
            $adminUserId,
            date('Y-m-d H:i:s', strtotime('-3 hours')),
            null,
            null
        ]);
        $tId2 = (int)$pdo->lastInsertId();
        if ($tId2 && !empty($itemIdsBySku['SKU-HDW-DRILL-18V'])) {
            $stTrfItem->execute([$tId2, $itemIdsBySku['SKU-HDW-DRILL-18V'], 4]);
        }
    }

    // 6. Seed Sample Stock Adjustments if stock_adjustments table is empty
    $adjCount = (int)$pdo->query("SELECT COUNT(*) FROM stock_adjustments")->fetchColumn();
    if ($adjCount === 0 && $bMain > 0 && $adminUserId) {
        $stAdj = $pdo->prepare("
            INSERT INTO stock_adjustments (adjustment_no, branch_id, item_id, adjustment_type, quantity, reason, status, requested_by, requested_at, approved_by, admin_notes, reviewed_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        if (!empty($itemIdsBySku['SKU-OFF-PAPER-A4BOX'])) {
            $stAdj->execute([
                'ADJ-DEMO-2026-001',
                $bMain,
                $itemIdsBySku['SKU-OFF-PAPER-A4BOX'],
                'ADD',
                5,
                'Physical count reconciliation: 5 bonus promotional boxes from supplier delivery',
                'Approved',
                $adminUserId,
                date('Y-m-d H:i:s', strtotime('-4 days')),
                $adminUserId,
                'Verified against warehouse receiving tally sheet',
                date('Y-m-d H:i:s', strtotime('-4 days'))
            ]);
        }
        if (!empty($itemIdsBySku['SKU-MED-GLOVES-NITRILE']) && $bNorth > 0) {
            $stAdj->execute([
                'ADJ-DEMO-2026-002',
                $bNorth,
                $itemIdsBySku['SKU-MED-GLOVES-NITRILE'],
                'DEDUCT',
                2,
                '2 boxes opened for internal warehouse staff safety & packing use',
                'Pending',
                $adminUserId,
                date('Y-m-d H:i:s', strtotime('-2 hours')),
                null,
                null,
                null
            ]);
        }
    }
}
