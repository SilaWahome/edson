<?php
// db_setup.php - Resilient MySQL + SQLite fallback database & seeder

define('APP_DB_HOST', 'localhost');
define('APP_DB_NAME', 'norland_dashboard');
define('APP_DB_USER', 'root');
define('APP_DB_PASS', '');

function getDbConnection(): PDO {
    static $pdo = null;
    if ($pdo !== null) {
        return $pdo;
    }

    $driver = 'mysql';
    try {
        $dsnNoDb = "mysql:host=" . APP_DB_HOST . ";charset=utf8mb4";
        $pdo = new PDO($dsnNoDb, APP_DB_USER, APP_DB_PASS, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_TIMEOUT => 2,
        ]);
        $dbName = APP_DB_NAME;
        $pdo->exec("CREATE DATABASE IF NOT EXISTS `{$dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $pdo->exec("USE `{$dbName}`");
    } catch (Throwable $e) {
        // Fallback to local SQLite if MySQL service is stopped
        $driver = 'sqlite';
        $sqlitePath = __DIR__ . '/norland_dashboard.sqlite';
        $pdo = new PDO("sqlite:" . $sqlitePath, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    }

    initializeTables($pdo, $driver);
    seedInitialData($pdo, $driver);

    return $pdo;
}

function initializeTables(PDO $pdo, string $driver): void {
    $autoInc = ($driver === 'sqlite') ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'INT AUTO_INCREMENT PRIMARY KEY';

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS distributors (
            id {$autoInc},
            norland_id VARCHAR(32) NOT NULL UNIQUE,
            username VARCHAR(64) DEFAULT NULL,
            role VARCHAR(24) NOT NULL DEFAULT 'distributor',
            name VARCHAR(120) NOT NULL,
            email VARCHAR(160) NOT NULL UNIQUE,
            phone VARCHAR(40) DEFAULT NULL,
            country VARCHAR(16) NOT NULL DEFAULT 'KE',
            password_hash VARCHAR(255) NOT NULL,
            sponsor_id VARCHAR(32) DEFAULT NULL,
            leg VARCHAR(16) NOT NULL DEFAULT 'LEFT',
            rank_title VARCHAR(64) NOT NULL DEFAULT 'Distributor',
            personal_bv INT NOT NULL DEFAULT 0,
            group_bv INT NOT NULL DEFAULT 0,
            total_sales_usd DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            income_m1_usd DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            income_m2_usd DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            income_m3_usd DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            avatar_url VARCHAR(255) DEFAULT './new-2.jpg',
            status VARCHAR(32) NOT NULL DEFAULT 'Active',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        );
    ");

    // Ensure columns exist if table was created earlier
    if ($driver === 'mysql') {
        $cols = $pdo->query("SHOW COLUMNS FROM distributors")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('username', $cols, true)) {
            $pdo->exec("ALTER TABLE distributors ADD COLUMN username VARCHAR(64) DEFAULT NULL AFTER norland_id");
        }
        if (!in_array('role', $cols, true)) {
            $pdo->exec("ALTER TABLE distributors ADD COLUMN role VARCHAR(24) NOT NULL DEFAULT 'distributor' AFTER username");
        }
        foreach (['income_m1_usd', 'income_m2_usd', 'income_m3_usd'] as $ic) {
            if (!in_array($ic, $cols, true)) {
                $pdo->exec("ALTER TABLE distributors ADD COLUMN {$ic} DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER total_sales_usd");
            }
        }
    } else {
        $cols = array_column($pdo->query("PRAGMA table_info(distributors)")->fetchAll(), 'name');
        foreach (['income_m1_usd', 'income_m2_usd', 'income_m3_usd'] as $ic) {
            if (!in_array($ic, $cols, true)) {
                $pdo->exec("ALTER TABLE distributors ADD COLUMN {$ic} DECIMAL(10,2) NOT NULL DEFAULT 0.00");
            }
        }
        foreach ([
            'member_status' => "VARCHAR(32) DEFAULT 'NEW'",
            'existing_norland_id' => "VARCHAR(64) DEFAULT NULL",
            'entry_tier' => "VARCHAR(64) DEFAULT 'Distributor'",
            'current_monthly_sales' => "REAL DEFAULT 0",
            'projected_monthly_sales' => "REAL DEFAULT 0",
            'cluster_category' => "VARCHAR(64) DEFAULT 'Graduate'",
            'consecutive_months_maintained' => "INTEGER DEFAULT 1",
            'masterclass_claimed' => "INTEGER DEFAULT 0"
        ] as $col => $type) {
            if (!in_array($col, $cols, true)) {
                $pdo->exec("ALTER TABLE distributors ADD COLUMN {$col} {$type}");
            }
        }

        $vidCols = array_column($pdo->query("PRAGMA table_info(videos)")->fetchAll(), 'name');
        if (!in_array('target_cluster', $vidCols, true)) {
            $pdo->exec("ALTER TABLE videos ADD COLUMN target_cluster VARCHAR(64) DEFAULT 'ALL'");
        }
    }

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS user_sessions (
            id {$autoInc},
            token VARCHAR(128) NOT NULL UNIQUE,
            norland_id VARCHAR(32) NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        );
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS datalogs (
            id {$autoInc},
            event_id VARCHAR(32) NOT NULL,
            category VARCHAR(48) NOT NULL,
            actor_name VARCHAR(120) NOT NULL,
            actor_norland_id VARCHAR(32) DEFAULT NULL,
            ip_node VARCHAR(80) NOT NULL,
            description TEXT NOT NULL,
            severity VARCHAR(24) NOT NULL DEFAULT 'INFO',
            payload_json TEXT DEFAULT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        );
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS videos (
            id {$autoInc},
            youtube_id VARCHAR(32) NOT NULL,
            title VARCHAR(255) NOT NULL,
            category VARCHAR(80) NOT NULL DEFAULT 'Tuesday Masterclass',
            duration VARCHAR(20) NOT NULL DEFAULT '45:00',
            added_by VARCHAR(120) NOT NULL DEFAULT 'Edson Prucka',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        );
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS site_metrics (
            metric_key VARCHAR(64) PRIMARY KEY,
            metric_value INT NOT NULL DEFAULT 0
        );
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS countries (
            id {$autoInc},
            code VARCHAR(16) NOT NULL UNIQUE,
            flag_code VARCHAR(8) NOT NULL,
            name VARCHAR(80) NOT NULL,
            hub_city VARCHAR(80) NOT NULL,
            share_pct INT NOT NULL DEFAULT 5,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        );
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS products (
            id {$autoInc},
            code VARCHAR(32) NOT NULL UNIQUE,
            name VARCHAR(160) NOT NULL,
            category VARCHAR(80) NOT NULL DEFAULT 'Health & Longevity',
            original_price DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            discount_pct INT NOT NULL DEFAULT 0,
            price DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            bv INT NOT NULL DEFAULT 0,
            stock_quantity INT NOT NULL DEFAULT 0,
            reorder_threshold INT NOT NULL DEFAULT 15,
            units_sold INT NOT NULL DEFAULT 0,
            show_price INT NOT NULL DEFAULT 1,
            is_featured INT NOT NULL DEFAULT 1,
            image_url VARCHAR(255) DEFAULT './logo.png',
            description TEXT DEFAULT NULL,
            status VARCHAR(32) NOT NULL DEFAULT 'In Stock',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        );
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS inventory_transactions (
            id {$autoInc},
            transaction_type VARCHAR(20) NOT NULL,
            product_id INT NOT NULL,
            product_code VARCHAR(32) NOT NULL,
            product_name VARCHAR(160) NOT NULL,
            quantity INT NOT NULL,
            document_ref VARCHAR(100) DEFAULT NULL,
            document_image VARCHAR(255) DEFAULT NULL,
            declared_qty INT NOT NULL DEFAULT 0,
            ocr_detected_qty INT DEFAULT NULL,
            verification_status VARCHAR(32) NOT NULL DEFAULT 'PENDING',
            ocr_details_json TEXT DEFAULT NULL,
            verified_by VARCHAR(120) NOT NULL DEFAULT 'Super Admin',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        );
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS blog_posts (
            id {$autoInc},
            title VARCHAR(255) NOT NULL,
            category VARCHAR(80) NOT NULL DEFAULT 'Leadership',
            date_str VARCHAR(40) NOT NULL,
            read_time VARCHAR(20) NOT NULL DEFAULT '5 min read',
            img_url VARCHAR(255) NOT NULL DEFAULT './new-3.jpg',
            excerpt TEXT NOT NULL,
            body_html LONGTEXT NOT NULL,
            author VARCHAR(100) NOT NULL DEFAULT 'Edson Prucka',
            is_published INT NOT NULL DEFAULT 1,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        );
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS gallery (
            id {$autoInc},
            img_url VARCHAR(255) NOT NULL,
            title VARCHAR(255) NOT NULL,
            cat VARCHAR(64) NOT NULL DEFAULT 'awards',
            label VARCHAR(100) NOT NULL DEFAULT 'Awards & Trophies',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        );
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS payments (
            id {$autoInc},
            reference VARCHAR(100) NOT NULL UNIQUE,
            gateway VARCHAR(32) NOT NULL,
            payment_method VARCHAR(32) NOT NULL DEFAULT 'card',
            amount_usd DECIMAL(10,2) NOT NULL,
            currency VARCHAR(10) NOT NULL DEFAULT 'USD',
            customer_name VARCHAR(120) NOT NULL,
            customer_email VARCHAR(160) NOT NULL,
            customer_phone VARCHAR(40) DEFAULT NULL,
            product_code VARCHAR(32) DEFAULT NULL,
            product_name VARCHAR(160) DEFAULT NULL,
            quantity INT NOT NULL DEFAULT 1,
            status VARCHAR(32) NOT NULL DEFAULT 'PENDING',
            raw_response TEXT DEFAULT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        );
    ");

    // Upgrade videos table for high-performance direct VPS streaming, Nginx offload & paid masterclasses
    try {
        $pdo->exec("ALTER TABLE videos ADD COLUMN video_source VARCHAR(20) DEFAULT 'YOUTUBE'");
    } catch (Exception $e) {}
    try {
        $pdo->exec("ALTER TABLE videos ADD COLUMN poster_url VARCHAR(255) DEFAULT ''");
    } catch (Exception $e) {}
    try {
        $pdo->exec("ALTER TABLE videos ADD COLUMN file_size_bytes BIGINT DEFAULT 0");
    } catch (Exception $e) {}
    try {
        $pdo->exec("ALTER TABLE videos ADD COLUMN storage_path VARCHAR(255) DEFAULT ''");
    } catch (Exception $e) {}
    try {
        $pdo->exec("ALTER TABLE videos ADD COLUMN is_paid INT DEFAULT 0");
    } catch (Exception $e) {}
    try {
        $pdo->exec("ALTER TABLE videos ADD COLUMN price_usd DECIMAL(10,2) DEFAULT 0.00");
    } catch (Exception $e) {}

    // Upgrade products table for Opening Stock & Restock reconciliation
    try {
        $pdo->exec("ALTER TABLE products ADD COLUMN opening_stock INT NOT NULL DEFAULT 0");
        $pdo->exec("UPDATE products SET opening_stock = stock_quantity + units_sold WHERE opening_stock = 0");
    } catch (Exception $e) {}
    try {
        $pdo->exec("ALTER TABLE products ADD COLUMN stock_added INT NOT NULL DEFAULT 0");
    } catch (Exception $e) {}

    // Upgrade payments table for item_type (product, masterclass, event_ticket), ticket_code & order scheduling
    try {
        $pdo->exec("ALTER TABLE payments ADD COLUMN item_type VARCHAR(32) DEFAULT 'product'");
    } catch (Exception $e) {}
    try {
        $pdo->exec("ALTER TABLE payments ADD COLUMN ticket_code VARCHAR(64) DEFAULT NULL");
    } catch (Exception $e) {}
    try {
        $pdo->exec("ALTER TABLE payments ADD COLUMN delivery_status VARCHAR(32) DEFAULT 'PENDING_DISPATCH'");
    } catch (Exception $e) {}
    try {
        $pdo->exec("ALTER TABLE payments ADD COLUMN scheduled_delivery_date VARCHAR(64) DEFAULT NULL");
    } catch (Exception $e) {}
    try {
        $pdo->exec("ALTER TABLE distributors ADD COLUMN permissions_json TEXT DEFAULT NULL");
    } catch (Exception $e) {}

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS events (
            id {$autoInc},
            code VARCHAR(32) NOT NULL UNIQUE,
            title VARCHAR(255) NOT NULL,
            event_date VARCHAR(100) NOT NULL,
            venue VARCHAR(255) NOT NULL,
            description TEXT DEFAULT NULL,
            general_price_usd DECIMAL(10,2) NOT NULL DEFAULT 25.00,
            vip_price_usd DECIMAL(10,2) NOT NULL DEFAULT 75.00,
            image_url VARCHAR(255) DEFAULT './pruckasss.jpg',
            is_active INT NOT NULL DEFAULT 1,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        );
    ");
}

function seedInitialData(PDO $pdo, string $driver = 'mysql'): void {
    $count = (int) $pdo->query("SELECT COUNT(*) FROM distributors")->fetchColumn();
    if ($count === 0) {
        $superPass = password_hash('Prucka@2026!', PASSWORD_DEFAULT);
        $memberPass = password_hash('password123', PASSWORD_DEFAULT);

        $seedUsers = [
            ['NL-778201', 'superadmin', 'superadmin', 'Edson Prucka', 'edson@norwell.com', '+254700100100', 'KE', $superPass, null, 'ROOT', 'Blue Diamond', 4850, 148250, 42800.00, 4200.00, 4600.00, 5100.00, './new-2.jpg'],
            ['NL-44102',  'sarah.ochieng', 'distributor', 'Sarah Ochieng', 'sarah@norwell.com', '+254711200300', 'KE', $memberPass, 'NL-778201', 'LEFT', 'Silver Diamond', 2400, 76400, 21400.00, 1800.00, 2100.00, 2400.00, './new-3.jpg'],
            ['NL-31908',  'bob.lee', 'distributor', 'Bob Lee', 'bob@norwell.com', '+256772300400', 'UG', $memberPass, 'NL-778201', 'RIGHT', 'Gold Leader', 1950, 71850, 19200.00, 1450.00, 1600.00, 1950.00, './new-4.jpg'],
            ['NL-61044',  'amina.uwase', 'distributor', 'Amina Uwase', 'amina@norwell.com', '+250788400500', 'RWA', $memberPass, 'NL-44102', 'LEFT', 'Silver Diamond', 1600, 42100, 12850.00, 620.00, 710.00, 840.00, './new-3.jpg'],
            ['NL-51209',  'grace.muthoni', 'distributor', 'Grace Muthoni', 'grace@norwell.com', '+254722500600', 'KE', $memberPass, 'NL-44102', 'RIGHT', 'Emerald Leader', 1200, 31900, 9450.00, 310.00, 340.00, 390.00, './edddsson.jpg'],
            ['NL-55219',  'david.kigozi', 'distributor', 'David Kigozi', 'david@norwell.com', '+256701600700', 'UG', $memberPass, 'NL-31908', 'LEFT', 'Gold Leader', 1450, 34200, 10200.00, 520.00, 580.00, 640.00, './pruckas.jpg'],
            ['NL-58912',  'john.deng', 'distributor', 'John Deng', 'john@norwell.com', '+211922700800', 'SSD', $memberPass, 'NL-31908', 'RIGHT', 'Emerald Leader', 1100, 29400, 8750.00, 305.00, 320.00, 350.00, './king.jpg'],
            ['NL-88301',  'chanda.mwamba', 'distributor', 'Chanda Mwamba', 'chanda@norwell.com', '+260977800900', 'ZM', $memberPass, 'NL-61044', 'LEFT', 'Gold Leader', 950, 24600, 7100.00, 180.00, 220.00, 310.00, './winners.jpg'],
            ['NL-90124',  'jean.ndayishimiye', 'distributor', 'Jean Ndayishimiye', 'jean@norwell.com', '+257799901000', 'BI', $memberPass, 'NL-55219', 'RIGHT', 'Rising Star', 650, 15900, 4650.00, 120.00, 190.00, 305.00, './pruckasss.jpg'],
        ];

        $stmt = $pdo->prepare("
            INSERT INTO distributors (norland_id, username, role, name, email, phone, country, password_hash, sponsor_id, leg, rank_title, personal_bv, group_bv, total_sales_usd, income_m1_usd, income_m2_usd, income_m3_usd, avatar_url)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        foreach ($seedUsers as $u) {
            $stmt->execute($u);
        }
    } else {
        // Ensure NL-778201 has superadmin username & role
        $pdo->exec("UPDATE distributors SET username = 'superadmin', role = 'superadmin' WHERE norland_id = 'NL-778201' AND (username IS NULL OR username = '')");
    }

    if ((int) $pdo->query("SELECT COUNT(*) FROM datalogs")->fetchColumn() === 0) {
        $seedLogs = [
            ['LOG-9042', 'GATEWAY_SYNC', 'Norland Core API', 'NL-778201', '102.89.44.12 [KE-Nairobi]', 'Binary leg BV sync completed across 6 country hubs', 'SUCCESS', '{"trace_id":"tr_9042_ke","latency_ms":42,"hubs":["UG","KE","SSD","ZM","BI","RWA"]}'],
            ['LOG-9041', 'BV_TRANSACTION', 'Sarah Ochieng', 'NL-44102', '41.90.12.88 [KE-Mombasa]', 'Silver Diamond renewal pack credited (+1,250 BV)', 'SUCCESS', '{"order_id":"ORD-8821","bv_added":1250,"leg":"LEFT"}'],
            ['LOG-9040', 'DOWNLINE_EVENT', 'David Kigozi', 'NL-55219', '197.157.8.4 [UG-Kampala]', 'New distributor enrolled under Kampala Hub', 'INFO', '{"sponsor_id":"NL-31908","country":"UG","placement":"LEFT"}'],
            ['LOG-9039', 'VIDEO_ACCESS', 'Edson Prucka', 'NL-778201', '102.89.44.12 [KE-Nairobi]', 'Embedded YouTube 1080p masterclass (0 MB disk used)', 'INFO', '{"provider":"youtube_unlisted","server_storage_bytes":0}'],
            ['LOG-9038', 'BV_TRANSACTION', 'Amina Uwase', 'NL-61044', '197.243.18.9 [RWA-Kigali]', 'GI Vital & Micro-circulation pack settled (+480 BV)', 'SUCCESS', '{"country":"RWA","bv_added":480,"sales_usd":640}'],
        ];
        $logStmt = $pdo->prepare("
            INSERT INTO datalogs (event_id, category, actor_name, actor_norland_id, ip_node, description, severity, payload_json)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ");
        foreach ($seedLogs as $l) {
            $logStmt->execute($l);
        }
    }

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS seed_state (
            seed_key VARCHAR(64) PRIMARY KEY,
            seeded_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        )
    ");
    $hasSeeded = function (string $key) use ($pdo): bool {
        $st = $pdo->prepare("SELECT 1 FROM seed_state WHERE seed_key = ? LIMIT 1");
        $st->execute([$key]);
        return (bool) $st->fetchColumn();
    };
    $markSeeded = function (string $key) use ($pdo, $driver): void {
        $ins = ($driver === 'sqlite') ? 'INSERT OR IGNORE' : 'INSERT IGNORE';
        $st = $pdo->prepare("{$ins} INTO seed_state (seed_key) VALUES (?)");
        $st->execute([$key]);
    };

    if (!$hasSeeded('videos')) {
        if ((int) $pdo->query("SELECT COUNT(*) FROM videos")->fetchColumn() === 0) {
            $seedVideos = [
                ['dQw4w9WgXcQ', 'Unlocking Blue & Silver Diamond Velocity', 'Tuesday Masterclass', '58:20', 'Edson Prucka', 1, 15.00],
                ['M7lc1UVf-VE', 'Nairobi Congress Keynote: Borderless Teams', 'Keynote Highlights', '24:10', 'Edson Prucka', 0, 0.00],
                ['dQw4w9WgXcQ', '72-Hour Onboarding & Binary Leg Balance', 'Tuesday Masterclass', '45:15', 'Edson Prucka', 0, 0.00],
            ];
            $vidStmt = $pdo->prepare("INSERT INTO videos (youtube_id, title, category, duration, added_by, is_paid, price_usd) VALUES (?, ?, ?, ?, ?, ?, ?)");
            foreach ($seedVideos as $v) {
                $vidStmt->execute($v);
            }
        }
        $markSeeded('videos');
    }

    if (!$hasSeeded('events')) {
        if ((int) $pdo->query("SELECT COUNT(*) FROM events")->fetchColumn() === 0) {
            $evtStmt = $pdo->prepare("INSERT INTO events (code, title, event_date, venue, description, general_price_usd, vip_price_usd, image_url, is_active) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1)");
            $evtStmt->execute([
                'EVT-NBO-2026',
                'Norwell Regional Leadership Summit 2026',
                'Saturday, 28th Nov 2026',
                'Sarit Expo Centre, Nairobi',
                'Join Edson Prucka and top international guest speakers for an intensive 2-day in-person summit in Nairobi. Featuring keynote presentations, car awards, diamond recognitions, and private executive roundtables.',
                25.00,
                75.00,
                './pruckasss.jpg'
            ]);
        }
        $markSeeded('events');
    }

    if ((int) $pdo->query("SELECT COUNT(*) FROM site_metrics")->fetchColumn() === 0) {
        $pdo->exec("INSERT INTO site_metrics (metric_key, metric_value) VALUES ('site_subscribers', 1284), ('site_visitors_today', 418), ('total_page_views', 18940)");
    }

    $seedCountries = [
        ['KE',  'ke', 'Kenya',        'Nairobi HQ',        35],
        ['UG',  'ug', 'Uganda',       'Kampala Hub',       20],
        ['TZ',  'tz', 'Tanzania',     'Dar es Salaam Hub', 10],
        ['RWA', 'rw', 'Rwanda',       'Kigali Hub',        9],
        ['SSD', 'ss', 'South Sudan',  'Juba Hub',          7],
        ['ZM',  'zm', 'Zambia',       'Lusaka Hub',        6],
        ['CD',  'cd', 'DR Congo',     'Kinshasa Hub',      5],
        ['BI',  'bi', 'Burundi',      'Bujumbura Hub',     4],
        ['NG',  'ng', 'Nigeria',      'Lagos Hub',         3],
        ['GH',  'gh', 'Ghana',        'Accra Hub',         2],
        ['CM',  'cm', 'Cameroon',     'Douala Hub',        2],
        ['ZA',  'za', 'South Africa', 'Johannesburg Hub',  2],
        ['ZW',  'zw', 'Zimbabwe',     'Harare Hub',        1],
        ['MW',  'mw', 'Malawi',       'Lilongwe Hub',      1],
        ['BW',  'bw', 'Botswana',     'Gaborone Hub',      1],
    ];
    $insertIgnoreCountry = ($driver === 'sqlite') ? 'INSERT OR IGNORE' : 'INSERT IGNORE';
    $cStmt = $pdo->prepare("{$insertIgnoreCountry} INTO countries (code, flag_code, name, hub_city, share_pct) VALUES (?, ?, ?, ?, ?)");
    foreach ($seedCountries as $c) {
        $cStmt->execute($c);
    }

    $seedProducts = [
        ['NL-WQD01', 'Wuqing Detox Pack', 'Health & Longevity', 310.00, 16, 260.00, 180, 25, 10, 12, 1, 1, '../uploads/products/NL-WQD01.webp', 'Comprehensive cellular and organ detoxification pack targeting liver, kidney, and circulatory pathways.', 'In Stock'],
        ['NL-GI01',  'GI Vital Softgel', 'Health & Longevity', 55.00, 18, 45.00, 35, 84, 15, 240, 1, 1, '../uploads/products/NL-GI01.webp', 'Flagship natural softgel for gastrointestinal mucosal healing, gut balance, and cellular regeneration.', 'In Stock'],
        ['NL-MMP02', 'Micro-Molecule Peptide', 'Health & Longevity', 85.00, 18, 70.00, 52, 45, 12, 64, 1, 1, '../uploads/products/NL-MMP02.webp', 'Bioactive small-molecule oligopeptides for rapid cellular repair, tissue recovery, and immunity.', 'In Stock'],
        ['NL-HYP07', 'Healthway Capsules (Hypoglycemic Capsules)', 'Health & Longevity', 65.00, 20, 52.00, 42, 48, 15, 88, 1, 1, '../uploads/products/NL-HYP07.webp', 'Botanical complex formulated to support pancreatic health, glucose regulation, and metabolic balance.', 'In Stock'],
        ['NL-VIS09', 'Healthway Vision Capsules', 'Health & Longevity', 58.00, 17, 48.00, 38, 36, 12, 42, 1, 1, '../uploads/products/NL-VIS09.webp', 'Targeted ocular nutrition rich in lutein and botanical antioxidants for eye clarity and retina protection.', 'In Stock'],
        ['NL-HRB10', 'Healthway Herbal Capsules', 'Health & Longevity', 54.00, 17, 45.00, 34, 40, 12, 51, 1, 0, '../uploads/products/NL-HRB10.webp', 'Traditional herbal vitality capsules supporting daily energy, circulation, and systemic resilience.', 'In Stock'],
        ['NL-IMP11', 'Immune+ Capsules', 'Health & Longevity', 60.00, 17, 50.00, 40, 52, 15, 73, 1, 1, '../uploads/products/NL-IMP11.webp', 'Daily immune defense complex designed to strengthen white blood cell response and seasonal resilience.', 'In Stock'],
        ['NL-IMV12', 'Immune Vital Capsules', 'Health & Longevity', 64.00, 16, 54.00, 42, 38, 12, 47, 1, 0, '../uploads/products/NL-IMV12.webp', 'Advanced immune vitality formulation combining herbal extracts and cellular co-factors.', 'In Stock'],
        ['NL-PRL13', 'Propolis-Lecithin Capsules', 'Health & Longevity', 56.00, 16, 47.00, 36, 44, 12, 55, 1, 0, '../uploads/products/NL-PRL13.webp', 'Bee propolis and soy lecithin synergy for vascular health, liver protection, and immune support.', 'In Stock'],
        ['NL-BCR14', 'Natural β-Carotene Capsules', 'Health & Longevity', 48.00, 17, 40.00, 30, 50, 15, 62, 1, 0, '../uploads/products/NL-BCR14.webp', 'Natural provitamin A antioxidant supporting vision, skin renewal, and cellular defense.', 'In Stock'],
        ['NL-CAL03', 'Healthway Calcium Iron Zinc Capsules', 'Health & Longevity', 36.00, 17, 30.00, 24, 62, 20, 110, 1, 1, '../uploads/products/NL-CAL03.webp', 'Triple-mineral bioavailable formula reinforcing bone density, blood health, and metabolic balance.', 'In Stock'],
        ['NL-NCP15', 'Nutrient Calcium Powder', 'Health & Longevity', 42.00, 17, 35.00, 28, 55, 15, 78, 1, 0, '../uploads/products/NL-NCP15.webp', 'High-absorption enzymatic calcium powder for strong bones, teeth, and neuromuscular function.', 'In Stock'],
        ['NL-GCS16', 'Ginseng Cordyceps Sinensis Tablet Candy', 'Health & Longevity', 46.00, 17, 38.00, 30, 48, 15, 65, 1, 0, '../uploads/products/NL-GCS16.webp', 'Convenient chewable ginseng and cordyceps blend for stamina, focus, and vitality.', 'In Stock'],
        ['NL-CRD17', 'Cordyceps Sinensis Capsules', 'Health & Longevity', 78.00, 17, 65.00, 50, 34, 12, 49, 1, 1, '../uploads/products/NL-CRD17.webp', 'Pure Cordyceps sinensis extract for respiratory oxygenation, kidney health, and endurance.', 'In Stock'],
        ['NL-SPR18', 'Green Spirulina Capsules', 'Health & Longevity', 40.00, 18, 33.00, 26, 70, 20, 94, 1, 0, '../uploads/products/NL-SPR18.webp', 'Nutrient-dense alkaline superfood rich in plant protein, chlorophyll, and trace minerals.', 'In Stock'],
        ['NL-SBJ19', 'Sea-Buckthorn Protoplasmic Juice', 'Health & Longevity', 68.00, 18, 56.00, 44, 30, 10, 38, 1, 1, '../uploads/products/NL-SBJ19.webp', 'Cold-pressed sea-buckthorn botanical juice rich in omega-7, vitamin C, and flavonoids.', 'In Stock'],
        ['NL-KUD05', 'Kuding Tea', 'Herbal Tonics', 30.00, 17, 25.00, 18, 40, 15, 65, 1, 0, '../uploads/products/NL-KUD05.webp', 'Whole-leaf bitter herbal infusion for cooling metabolic heat and supporting healthy lipid profiles.', 'In Stock'],
        ['NL-LVC20', 'Longvigor Coffee', 'Herbal Tonics', 36.00, 17, 30.00, 22, 65, 15, 82, 1, 0, '../uploads/products/NL-LVC20.webp', 'Energizing herbal-infused gourmet coffee crafted for sustained vitality and daily performance.', 'In Stock'],
        ['NL-COR04', 'Cordyceps Coffee', 'Herbal Tonics', 35.00, 20, 28.00, 20, 95, 20, 140, 1, 1, '../uploads/products/NL-COR04.webp', 'Aromatic instant coffee infused with Cordyceps militaris for endurance and respiratory support.', 'In Stock'],
        ['NL-MHP21', 'Men Health Care Pad', 'Daily Hygiene', 30.00, 17, 25.00, 18, 80, 20, 74, 1, 0, '../uploads/products/NL-MHP21.webp', 'Functional far-infrared and magnetic care pad engineered for male pelvic comfort and hygiene.', 'In Stock'],
        ['NL-NHP22', 'Nourishing Health Pad', 'Daily Hygiene', 30.00, 17, 25.00, 18, 85, 20, 91, 1, 0, '../uploads/products/NL-NHP22.webp', 'Botanical herbal-infused feminine care pad supporting comfort, freshness, and reproductive wellness.', 'In Stock'],
        ['NL-PAD02', 'Anion Sanitary Napkin / Anion Panty Liner', 'Daily Hygiene', 28.00, 21, 22.00, 15, 150, 25, 195, 1, 1, '../uploads/products/NL-PAD02.webp', 'Multi-layer hygienic napkin with anion, magnetic, and far-infrared strip for superior protection.', 'In Stock'],
        ['NL-HTP23', 'Herbal Toothpaste (Day Use)', 'Daily Hygiene', 16.00, 19, 13.00, 10, 120, 25, 130, 1, 0, '../uploads/products/NL-HTP23.webp', 'Botanical daytime oral care paste for fresh breath, gum protection, and enamel cleanliness.', 'In Stock'],
        ['NL-VPT24', 'Vital Probiotics Toothpaste (Night Use)', 'Daily Hygiene', 18.00, 17, 15.00, 12, 110, 25, 118, 1, 0, '../uploads/products/NL-VPT24.webp', 'Probiotic nighttime toothpaste balancing oral flora and protecting gums overnight.', 'In Stock'],
        ['NL-PRP25', 'Nouripad Pain Relief Patch', 'Daily Hygiene', 32.00, 19, 26.00, 20, 60, 15, 68, 1, 0, '../uploads/products/NL-PRP25.webp', 'Soothing herbal thermal patch for targeted joint, muscle, and lower-back relief.', 'In Stock'],
        ['NL-EYP26', 'Nouripad Herbal Eye Patch', 'Daily Hygiene', 28.00, 18, 23.00, 18, 72, 15, 84, 1, 0, '../uploads/products/NL-EYP26.webp', 'Cooling botanical eye compress to relieve eye fatigue, dryness, and screen strain.', 'In Stock'],
        ['NL-LIP27', 'Norland Matte Lipstick', 'Beauty & Wellness', 26.00, 19, 21.00, 16, 45, 12, 39, 1, 0, '../uploads/products/NL-LIP27.webp', 'Velvety botanical-enriched matte lip color for long-wear hydration and natural radiance.', 'In Stock'],
        ['NL-SKN28', 'Skin Rejuvenation Toner & Moisturizing Milk', 'Beauty & Wellness', 75.00, 17, 62.00, 48, 32, 10, 41, 1, 1, '../uploads/products/NL-SKN28.webp', 'Dual-step cellular skincare duo to deeply hydrate, smooth texture, and restore luminosity.', 'In Stock'],
        ['NL-EBR29', 'Energy Bracelet', 'Beauty & Wellness', 95.00, 16, 80.00, 60, 28, 8, 35, 1, 1, '../uploads/products/NL-EBR29.webp', 'Negative-ion and far-infrared bio-energy bracelet supporting micro-circulation and balance.', 'In Stock'],
        ['NL-HWC30', 'Healthway Cup', 'Beauty & Wellness', 140.00, 18, 115.00, 85, 22, 8, 29, 1, 1, '../uploads/products/NL-HWC30.webp', 'Alkaline hydrogen-rich mineral water tumbler for antioxidant hydration on the go.', 'In Stock'],
        ['NL-MFP31', 'Magic Frying Pan', 'Beauty & Wellness', 220.00, 16, 185.00, 130, 15, 5, 19, 1, 1, '../uploads/products/NL-MFP31.webp', 'Multi-layer low-oil healthy cookware engineered for even heat distribution and nutrient retention.', 'In Stock'],
        ['NL-NLD32', 'Non-Linear D-Machine', 'Beauty & Wellness', 1450.00, 14, 1250.00, 850, 6, 2, 5, 1, 1, '../uploads/products/NL-NLD32.webp', 'Professional non-linear bio-resonance wellness analyzer for distributor health centers.', 'In Stock'],
    ];

    if (!$hasSeeded('products')) {
        $insertIgnore = ($driver === 'sqlite') ? 'INSERT OR IGNORE' : 'INSERT IGNORE';
        $pStmt = $pdo->prepare("
            {$insertIgnore} INTO products (code, name, category, original_price, discount_pct, price, bv, opening_stock, stock_added, stock_quantity, reorder_threshold, units_sold, show_price, is_featured, image_url, description, status)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $uImgStmt = $pdo->prepare("UPDATE products SET image_url = ? WHERE code = ? AND (image_url = './logo.png' OR image_url = './new-2.jpg' OR image_url = '' OR image_url IS NULL)");
        foreach ($seedProducts as $sp) {
            $pStmt->execute([
                $sp[0], $sp[1], $sp[2], $sp[3], $sp[4], $sp[5], $sp[6],
                $sp[7], $sp[7], $sp[8], $sp[9], $sp[10], $sp[11], $sp[12], $sp[13], $sp[14]
            ]);
            $uImgStmt->execute([$sp[12], $sp[0]]);
        }
        $markSeeded('products');
    }

    if ((int) $pdo->query("SELECT COUNT(*) FROM inventory_transactions")->fetchColumn() === 0) {
        $txStmt = $pdo->prepare("
            INSERT INTO inventory_transactions (transaction_type, product_id, product_code, product_name, quantity, document_ref, declared_qty, ocr_detected_qty, verification_status, verified_by, ocr_details_json)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $txStmt->execute([
            'STOCK_IN', 1, 'NL-GI01', 'Norland GI Vital Softgel (Cellular Regeneration)', 100, 'WAYBILL-KE-8802', 100, 100, 'VERIFIED_MATCH', 'Edson Prucka',
            json_encode(['notes' => 'Supplier manifest scanned. Digits confirmed 100 units. Match confidence 99%.', 'match' => true])
        ]);
        $txStmt->execute([
            'STOCK_OUT', 1, 'NL-GI01', 'Norland GI Vital Softgel (Cellular Regeneration)', 16, 'INV-DISPATCH-4091', 16, 16, 'VERIFIED_MATCH', 'Sarah Ochieng',
            json_encode(['notes' => 'Sales order dispatch voucher confirmed 16 units for Mombasa distributor center.', 'match' => true])
        ]);
    }

    if (!$hasSeeded('blog_posts')) {
        if ((int) $pdo->query("SELECT COUNT(*) FROM blog_posts")->fetchColumn() === 0) {
            $seedBlogs = [
                [
                    'How to Duplicate Your First 10 Leaders Across East Africa in 90 Days',
                    'Leadership',
                    'Nov 12, 2026',
                    '5 min read',
                    './new-3.jpg',
                    'Why raw recruiting alone stalls — and how structured Tuesday Masterclasses turn new sign-ups into independent regional builders.',
                    '<p>Most new distributors focus exclusively on personal enrollments while neglecting structured onboarding. Within the Norwell system across Uganda, Kenya, South Sudan, Zambia, Burundi, and Rwanda, every new partner follows a 72-hour launch checklist:</p><ul><li><strong>Product Experience:</strong> Consuming GI Vital Softgel &amp; Anion Pads to gain conviction.</li><li><strong>Binary Leg Balance:</strong> Identifying 2 key anchor captains for Left and Right legs.</li><li><strong>Weekly Duplication:</strong> Attending Tuesday Masterclasses and regional weekend summits.</li></ul><p>When every distributor duplicates the same simple rhythm, momentum compounds exponentially without burn-out.</p>'
                ],
                [
                    'Cellular Vitality: Positioning Norland Health Solutions Ethically',
                    'Health Science',
                    'Nov 04, 2026',
                    '4 min read',
                    './new-4.jpg',
                    'Educating families and executives on preventative gut health, micro-circulation, and long-term cellular resilience.',
                    '<p>Sustainable network growth is always anchored in genuine product value. Rather than making exaggerated claims, Norwell leaders lead with scientific education — helping busy professionals understand gastrointestinal rejuvenation, immune balance, and daily nutritional support backed by Norland’s certified formulations.</p><blockquote>"Preventative cellular nutrition is the greatest asset an entrepreneur can build."</blockquote><p>Our focus is on root-cause mucosal restoration with GI Vital Softgel, coupled with alkaline mineral balance from Calcium Iron Zinc chewables.</p>'
                ],
                [
                    'The Road to Blue & Silver Diamond: Mindset Shifts for Passive Cashflow',
                    'Entrepreneurship',
                    'Oct 26, 2026',
                    '6 min read',
                    './silverdiamond.jpg',
                    'Lessons from the awards stage on consistency, tracking group PV telemetry, and building multi-generational freedom.',
                    '<p>Every Silver Diamond and Blue Diamond trophy on stage represents months of quiet, consistent execution. By tracking weekly Group PV balance through the Admin portal, mentoring your left and right leg leaders equally, and staying plugged into live summits, ordinary professionals build extraordinary residual income.</p><p>Key principles include:</p><ol><li>Protecting distributor margins through controlled pricing.</li><li>Never leaving a junior leg unmentored.</li><li>Leveraging digital systems to scale beyond borders.</li></ol>'
                ]
            ];

            $bStmt = $pdo->prepare("
                INSERT INTO blog_posts (title, category, date_str, read_time, img_url, excerpt, body_html, author, is_published)
                VALUES (?, ?, ?, ?, ?, ?, ?, 'Edson Prucka', 1)
            ");
            foreach ($seedBlogs as $b) {
                $bStmt->execute($b);
            }
        }
        $markSeeded('blog_posts');
    }

    if (!$hasSeeded('gallery')) {
        if ((int) $pdo->query("SELECT COUNT(*) FROM gallery")->fetchColumn() === 0) {
            $seedGallery = [
                ['./silverdiamond.jpg', 'Silver Diamond Trophy', 'awards', 'Awards & Trophies'],
                ['./new-2.jpg', 'Blue Diamond • Edson Prucka', 'studio', 'Studio Portraits'],
                ['./king.jpg', 'Nairobi Congress Keynote', 'keynotes', 'Keynotes'],
                ['./new-1.jpg', 'Silver Diamond Champions Lineup', 'awards', 'Awards & Trophies'],
                ['./new-3.jpg', 'Executive Mentorship Portrait', 'studio', 'Studio Portraits'],
                ['./pruckas.jpg', 'Tuesday Masterclass Stage', 'keynotes', 'Keynotes'],
                ['./new-4.jpg', 'Norwell Leadership Portrait', 'studio', 'Studio Portraits'],
                ['./winners.jpg', 'East Africa Qualifiers Gala', 'awards', 'Awards & Trophies'],
                ['./edddsson.jpg', 'Youth & Campus Empowerment', 'keynotes', 'Keynotes'],
                ['./pruckasss.jpg', 'Regional Directors Summit', 'keynotes', 'Keynotes']
            ];
            $gStmt = $pdo->prepare("INSERT INTO gallery (img_url, title, cat, label) VALUES (?, ?, ?, ?)");
            foreach ($seedGallery as $g) {
                $gStmt->execute($g);
            }
        }
        $markSeeded('gallery');
    }

    // ================= HOSPITAL / CLINIC TABLES =================
    $autoInc = ($driver === 'mysql') ? 'INT AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS medical_appointments (
            id {$autoInc},
            appointment_code VARCHAR(32) NOT NULL UNIQUE,
            patient_name VARCHAR(140) NOT NULL,
            patient_phone VARCHAR(40) DEFAULT NULL,
            patient_email VARCHAR(160) DEFAULT NULL,
            doctor_id INT DEFAULT NULL,
            doctor_name VARCHAR(120) DEFAULT NULL,
            scheduled_at VARCHAR(64) NOT NULL,
            reason TEXT DEFAULT NULL,
            consultation_fee_usd DECIMAL(10,2) NOT NULL DEFAULT 20.00,
            payment_reference VARCHAR(100) DEFAULT NULL,
            payment_status VARCHAR(32) NOT NULL DEFAULT 'PENDING',
            status VARCHAR(32) NOT NULL DEFAULT 'SCHEDULED',
            scheduled_by VARCHAR(120) DEFAULT NULL,
            notes TEXT DEFAULT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        );
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS medical_consultations (
            id {$autoInc},
            appointment_id INT NOT NULL,
            patient_name VARCHAR(140) NOT NULL,
            patient_phone VARCHAR(40) DEFAULT NULL,
            doctor_id INT DEFAULT NULL,
            doctor_name VARCHAR(120) NOT NULL,
            symptoms TEXT DEFAULT NULL,
            diagnosis TEXT NOT NULL,
            clinical_notes TEXT DEFAULT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        );
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS medical_prescriptions (
            id {$autoInc},
            consultation_id INT NOT NULL,
            appointment_id INT NOT NULL,
            patient_name VARCHAR(140) NOT NULL,
            doctor_name VARCHAR(120) NOT NULL,
            product_id INT NOT NULL,
            product_code VARCHAR(32) NOT NULL,
            product_name VARCHAR(160) NOT NULL,
            quantity INT NOT NULL DEFAULT 1,
            dosage_instructions VARCHAR(255) DEFAULT NULL,
            status VARCHAR(32) NOT NULL DEFAULT 'PENDING_DISPENSE',
            dispensed_by VARCHAR(120) DEFAULT NULL,
            dispense_explanation TEXT DEFAULT NULL,
            dispensed_at VARCHAR(64) DEFAULT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        );
    ");
}
