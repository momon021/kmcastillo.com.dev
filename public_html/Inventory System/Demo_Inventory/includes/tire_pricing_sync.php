<?php
/**
 * Generic Multi-Industry Catalog Pricing & Specifications Sync for Demo Company
 */

function get_tire_catalog_pricing_data(): array {
    return [
        // 1. Electronics, IT & Appliances
        'SKU-ELEC-LAPTOP-PRO15'   => ['srp' => 48500.00, 'dealer' => 41200.00, 'spec' => '15.6" FHD IPS, 16GB RAM, 512GB NVMe SSD, Commercial Grade'],
        'SKU-ELEC-POS-TERM01'     => ['srp' => 24900.00, 'dealer' => 19800.00, 'spec' => 'Dual-Screen Touch POS Terminal with 80mm Thermal Receipt Printer'],
        'SKU-ELEC-SCANNER-2D'     => ['srp' => 3850.00,  'dealer' => 2750.00,  'spec' => 'Wireless 2D QR & Barcode Scanner with USB Charging Cradle'],
        'SKU-ELEC-UPS-1500VA'     => ['srp' => 7450.00,  'dealer' => 5900.00,  'spec' => '1500VA / 900W Line-Interactive UPS with AVR & LCD Display'],
        'SKU-ELEC-MON-27UHD'      => ['srp' => 15800.00, 'dealer' => 12950.00, 'spec' => '27" 4K UHD Business Monitor, USB-C 65W PD & HDMI'],
        'SKU-ELEC-PRINTER-TANK'   => ['srp' => 12450.00, 'dealer' => 10200.00, 'spec' => 'All-in-One EcoTank Wireless Inkjet Printer (Print/Scan/Copy/ADF)'],

        // 2. Hardware, Tools & Construction
        'SKU-HDW-DRILL-18V'       => ['srp' => 6800.00,  'dealer' => 5200.00,  'spec' => '18V Brushless Cordless Hammer Drill Kit with 2x 4.0Ah Li-Ion Batteries'],
        'SKU-HDW-GRINDER-850W'    => ['srp' => 3250.00,  'dealer' => 2480.00,  'spec' => '4-Inch 850W Heavy-Duty Angle Grinder, 11,000 RPM'],
        'SKU-HDW-GENSET-5KW'      => ['srp' => 38900.00, 'dealer' => 32500.00, 'spec' => '5.5kW Silent Inverter Portable Generator, Electric Start'],
        'SKU-HDW-PAINT-ELAST20L'  => ['srp' => 4650.00,  'dealer' => 3790.00,  'spec' => '100% Acrylic Elastomeric Waterproofing Exterior Paint (20L Pail)'],
        'SKU-HDW-LED-HIGHBAY150'  => ['srp' => 3400.00,  'dealer' => 2550.00,  'spec' => '150W Industrial UFO LED High-Bay Warehouse Light, IP65 6500K'],
        'SKU-HDW-LADDER-8FT'      => ['srp' => 4200.00,  'dealer' => 3350.00,  'spec' => '8-Foot Heavy-Duty Fiberglass A-Frame Step Ladder (300 lbs Capacity)'],

        // 3. Office & Commercial Supplies
        'SKU-OFF-PAPER-A4BOX'     => ['srp' => 1350.00,  'dealer' => 1080.00,  'spec' => '80gsm Ultra-White Copy Paper, A4 Size (5 Reams / 2,500 Sheets per Box)'],
        'SKU-OFF-CHAIR-ERGO'      => ['srp' => 7950.00,  'dealer' => 6100.00,  'spec' => 'High-Back Ergonomic Mesh Executive Chair with Lumbar & 3D Armrest'],
        'SKU-OFF-CABINET-4DRW'    => ['srp' => 9800.00,  'dealer' => 7850.00,  'spec' => '4-Drawer Lateral Steel Filing Cabinet with Central Key Lock'],
        'SKU-OFF-TONER-85A'       => ['srp' => 2650.00,  'dealer' => 1950.00,  'spec' => 'High-Yield Black Laser Toner Cartridge (2,000 Pages Standard Yield)'],
        'SKU-OFF-SAFE-DIGITAL'    => ['srp' => 11500.00, 'dealer' => 8900.00,  'spec' => 'Fireproof Digital Commercial Cash & Document Safe Box (45kg)'],

        // 4. General Merchandise & Retail Goods
        'SKU-GEN-SHELF-5TIER'     => ['srp' => 4950.00,  'dealer' => 3800.00,  'spec' => '5-Tier Boltless Heavy-Duty Steel Warehouse Rack (200kg/Layer)'],
        'SKU-GEN-TROLLEY-300KG'   => ['srp' => 3600.00,  'dealer' => 2750.00,  'spec' => 'Foldable Platform Hand Truck Trolley, 300kg Load with Non-Slip Deck'],
        'SKU-GEN-COOLER-45L'      => ['srp' => 5400.00,  'dealer' => 4250.00,  'spec' => '45-Liter Commercial Insulated Ice Chest & Beverage Cooler Box'],
        'SKU-GEN-DISPENSER-HC'    => ['srp' => 6900.00,  'dealer' => 5450.00,  'spec' => 'Bottom-Load Hot, Normal & Cold Standing Water Dispenser'],
        'SKU-GEN-FAN-IND26'       => ['srp' => 5850.00,  'dealer' => 4600.00,  'spec' => '26-Inch Heavy-Duty Commercial Oscillating Stand Fan (3-Speed Copper Motor)'],

        // 5. FMCG, Food & Beverage / Commercial Goods
        'SKU-FMCG-COFFEE-1KG'     => ['srp' => 980.00,   'dealer' => 760.00,   'spec' => 'Premium Arabica & Robusta Espresso Whole Bean Coffee (1kg Valve Bag)'],
        'SKU-FMCG-OIL-17L'        => ['srp' => 1890.00,  'dealer' => 1580.00,  'spec' => '100% Pure Refined Vegetable Cooking Oil for Commercial Kitchens (17L Tin)'],
        'SKU-FMCG-RICE-25KG'      => ['srp' => 1480.00,  'dealer' => 1310.00,  'spec' => 'Premium Long-Grain Jasmine Commercial Sack Rice (25kg Woven Sack)'],
        'SKU-FMCG-SANITIZER-1GAL' => ['srp' => 650.00,   'dealer' => 480.00,   'spec' => '75% Ethyl Alcohol Commercial Disinfectant Solution (1 Gallon / 3.78L)'],

        // 6. Industrial, Auto & Machinery Parts
        'SKU-IND-BATTERY-N100'    => ['srp' => 7800.00,  'dealer' => 6350.00,  'spec' => '12V 100Ah Maintenance-Free Commercial Fleet & Genset Battery'],
        'SKU-IND-OIL-15W40-18L'   => ['srp' => 4850.00,  'dealer' => 3920.00,  'spec' => 'SAE 15W-40 API CI-4 Heavy-Duty Diesel Engine Oil (18L Pail)'],
        'SKU-IND-PALLET-JACK3T'   => ['srp' => 16500.00, 'dealer' => 13400.00, 'spec' => '3.0-Ton Hydraulic Hand Pallet Jack Truck (685x1220mm Forks, PU Wheels)'],
        'SKU-IND-COMPRESSOR-50L'  => ['srp' => 9400.00,  'dealer' => 7500.00,  'spec' => '2.5HP 50-Liter Direct-Drive Air Compressor (115 PSI Twin Cylinder)'],

        // 7. Medical, Health & Safety Supplies
        'SKU-MED-FIRSTAID-PRO'    => ['srp' => 2450.00,  'dealer' => 1820.00,  'spec' => 'DOLE/OSHA Compliant 100-Person Workplace First Aid Wall Cabinet Kit'],
        'SKU-MED-EXTINGUISHER-10' => ['srp' => 2150.00,  'dealer' => 1600.00,  'spec' => '10 lbs ABC Dry Chemical Fire Extinguisher with BFP/BPS Standard Seal'],
        'SKU-MED-PPE-HARDHAT'     => ['srp' => 580.00,   'dealer' => 410.00,   'spec' => 'ANSI Z89.1 Type I Class E Ratchet Suspension Safety Hard Hat'],
        'SKU-MED-GLOVES-NITRILE'  => ['srp' => 390.00,   'dealer' => 280.00,   'spec' => 'Powder-Free Exam & Industrial Nitrile Gloves (Box of 100 pcs)'],

        // 8. Packaging & Warehouse Consumables
        'SKU-PKG-STRETCH-500MM'   => ['srp' => 480.00,   'dealer' => 360.00,   'spec' => '500mm x 500m 23-Micron Industrial LLDPE Pallet Stretch Film Roll'],
        'SKU-PKG-TAPE-BOX72'      => ['srp' => 2520.00,  'dealer' => 1950.00,  'spec' => '2-Inch x 100m Heavy-Duty Acrylic Packaging Tape (Carton of 72 Rolls)'],
        'SKU-PKG-THERMAL-80MM'    => ['srp' => 1750.00,  'dealer' => 1350.00,  'spec' => '80mm x 70mm POS Thermal Receipt Paper Rolls (Box of 50 Rolls)'],
        'SKU-PKG-BOX-CORRUGATED'  => ['srp' => 1450.00,  'dealer' => 1100.00,  'spec' => 'Double-Wall Heavy-Duty Corrugated Shipping Boxes 60x40x40cm (Bundle of 20)'],
    ];
}

function sync_tire_catalog_pricing(PDO $pdo): void {
    try {
        $cols = $pdo->query("SHOW COLUMNS FROM items")->fetchAll(PDO::FETCH_COLUMN);
        if ($cols) {
            if (!in_array('category', $cols, true)) {
                $pdo->exec("ALTER TABLE items ADD COLUMN category VARCHAR(60) NOT NULL DEFAULT 'general' AFTER sku");
            }
            if (!in_array('srp_price', $cols, true)) {
                $pdo->exec("ALTER TABLE items ADD COLUMN srp_price DECIMAL(12,2) NULL DEFAULT NULL AFTER unit");
            }
            if (!in_array('dealer_price', $cols, true)) {
                $pdo->exec("ALTER TABLE items ADD COLUMN dealer_price DECIMAL(12,2) NULL DEFAULT NULL AFTER srp_price");
            }
            if (!in_array('image_url', $cols, true)) {
                $pdo->exec("ALTER TABLE items ADD COLUMN image_url VARCHAR(255) NULL DEFAULT NULL AFTER reorder_level");
            }
            if (!in_array('specification', $cols, true)) {
                $pdo->exec("ALTER TABLE items ADD COLUMN specification TEXT NULL AFTER image_url");
            }
        }
    } catch (Throwable $e) {}

    try {
        $unpricedCount = (int)$pdo->query("SELECT COUNT(*) FROM items WHERE srp_price IS NULL OR srp_price = 0")->fetchColumn();
        if ($unpricedCount > 0) {
            $pricing = get_tire_catalog_pricing_data();
            $stmt = $pdo->prepare("UPDATE items SET srp_price = ?, dealer_price = ?, specification = COALESCE(specification, ?) WHERE sku = ? AND (srp_price IS NULL OR srp_price = 0)");
            foreach ($pricing as $sku => $p) {
                $stmt->execute([$p['srp'], $p['dealer'], $p['spec'] ?? '', $sku]);
            }
        }
    } catch (Throwable $e) {}
}
