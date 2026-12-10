<?php
declare(strict_types=1);

/*
 * covisca — veritabanı (SQLite, PDO).
 * Şema Faz ilerlerken forward-compatible: kullanıcı + entegrasyon + ürün +
 * maliyet geçmişi. Sipariş/finans tabloları Faz 3'te eklenir.
 */

function covisca_db_file(): string {
    return covisca_data_dir() . '/app.sqlite';
}

/** Uygulama bağlantısı (singleton). Dışarıdan PDO enjekte edilmemek istenirse covisca_migrate kullan. */
function covisca_db(): PDO {
    static $db = null;
    if ($db === null) {
        if (!is_dir(covisca_data_dir())) {
            @mkdir(covisca_data_dir(), 0700, true);
        }
        $db = new PDO('sqlite:' . covisca_db_file(), null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $db->exec('PRAGMA journal_mode = WAL;');
        $db->exec('PRAGMA foreign_keys = ON;');
        $db->exec('PRAGMA busy_timeout = 5000;');
        covisca_migrate($db);
    }
    return $db;
}

/** Idempotent şema kurulumu. */
function covisca_migrate(PDO $db): void {
    $ddl = [
        <<<SQL
        CREATE TABLE IF NOT EXISTS users (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            email TEXT NOT NULL UNIQUE,
            password_hash TEXT NOT NULL,
            created_at TEXT NOT NULL DEFAULT (datetime('now'))
        )
        SQL,
        <<<SQL
        CREATE TABLE IF NOT EXISTS integrations (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            marketplace TEXT NOT NULL,
            seller_id TEXT NOT NULL,
            api_key_enc TEXT NOT NULL,
            api_secret_enc TEXT NOT NULL,
            status TEXT NOT NULL DEFAULT 'pending',
            last_error TEXT,
            last_sync_at TEXT,
            last_full_sync_at TEXT,
            created_at TEXT NOT NULL DEFAULT (datetime('now')),
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        )
        SQL,
        <<<SQL
        CREATE TABLE IF NOT EXISTS products (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            marketplace TEXT NOT NULL,
            barcode TEXT NOT NULL,
            name TEXT,
            category TEXT,
            price REAL,
            cost REAL,
            cargo REAL,
            desi REAL,
            kdv REAL DEFAULT 20,
            cost_vat REAL,
            commission_rate REAL,
            updated_at TEXT,
            UNIQUE (user_id, marketplace, barcode),
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        )
        SQL,
        <<<SQL
        CREATE TABLE IF NOT EXISTS cost_history (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            marketplace TEXT NOT NULL,
            barcode TEXT NOT NULL,
            cost REAL NOT NULL,
            observed_at TEXT NOT NULL DEFAULT (datetime('now')),
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        )
        SQL,
        <<<SQL
        CREATE TABLE IF NOT EXISTS extra_history (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            marketplace TEXT NOT NULL,
            barcode TEXT NOT NULL,
            amount REAL NOT NULL,
            mode TEXT NOT NULL DEFAULT 'fixed',
            observed_at TEXT NOT NULL DEFAULT (datetime('now')),
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        )
        SQL,
        <<<SQL
        CREATE TABLE IF NOT EXISTS orders (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            marketplace TEXT NOT NULL,
            order_number TEXT NOT NULL,
            package_id TEXT NOT NULL DEFAULT '',
            status TEXT,
            sale REAL,
            cost REAL,
            commission REAL,
            cargo REAL,
            cargo_source TEXT NOT NULL DEFAULT 'tarife',
            commission_estimated INTEGER NOT NULL DEFAULT 0,
            service_fee REAL,
            net_kdv REAL,
            stopaj REAL,
            profit REAL,
            margin REAL,
            ratio REAL,
            order_date TEXT,
            created_at TEXT NOT NULL DEFAULT (datetime('now')),
            UNIQUE (user_id, marketplace, order_number, package_id),
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        )
        SQL,
        <<<SQL
        CREATE TABLE IF NOT EXISTS order_lines (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            order_id INTEGER NOT NULL,
            barcode TEXT,
            product_name TEXT,
            quantity INTEGER DEFAULT 1,
            price REAL,
            sale REAL,
            cost REAL,
            cargo REAL,
            commission_rate REAL,
            vat_rate REAL,
            cost_vat_rate REAL,
            commission_estimated INTEGER NOT NULL DEFAULT 0,
            FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE
        )
        SQL,
        <<<SQL
        CREATE TABLE IF NOT EXISTS cargo_rates (
            user_id INTEGER NOT NULL,
            marketplace TEXT NOT NULL DEFAULT 'trendyol',
            desi INTEGER NOT NULL,
            fee REAL NOT NULL,
            updated_at TEXT NOT NULL DEFAULT (datetime('now')),
            PRIMARY KEY (user_id, marketplace, desi),
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        )
        SQL,
        <<<SQL
        CREATE TABLE IF NOT EXISTS finance_items (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            marketplace TEXT NOT NULL DEFAULT 'trendyol',
            source_id TEXT NOT NULL,
            transaction_date TEXT,
            transaction_type TEXT,
            bucket TEXT,
            description TEXT,
            debt REAL NOT NULL DEFAULT 0,
            credit REAL NOT NULL DEFAULT 0,
            payment_date TEXT,
            created_at TEXT NOT NULL DEFAULT (datetime('now')),
            UNIQUE (user_id, marketplace, source_id),
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        )
        SQL,
        <<<SQL
        CREATE TABLE IF NOT EXISTS campaign_file_rows (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            upload_id INTEGER NOT NULL,
            user_id INTEGER NOT NULL,
            row_no INTEGER NOT NULL,
            product_id TEXT NOT NULL DEFAULT '',
            barcode TEXT NOT NULL DEFAULT '',
            title TEXT NOT NULL DEFAULT '',
            brand TEXT NOT NULL DEFAULT '',
            model_code TEXT NOT NULL DEFAULT '',
            price REAL,
            base_price REAL,
            join_value TEXT NOT NULL DEFAULT '',
            FOREIGN KEY (upload_id) REFERENCES promo_uploads(id) ON DELETE CASCADE
        )
        SQL,
        <<<SQL
        CREATE TABLE IF NOT EXISTS settlement_lines (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            marketplace TEXT NOT NULL DEFAULT 'trendyol',
            source_id TEXT NOT NULL,
            transaction_type TEXT NOT NULL DEFAULT '',
            transaction_date TEXT,
            order_number TEXT NOT NULL DEFAULT '',
            barcode TEXT,
            shipment_package_id INTEGER,
            debt REAL NOT NULL DEFAULT 0,
            credit REAL NOT NULL DEFAULT 0,
            commission_amount REAL NOT NULL DEFAULT 0,
            commission_rate REAL,
            commission_invoice_serial TEXT,
            payment_date TEXT,
            description TEXT,
            created_at TEXT NOT NULL DEFAULT (datetime('now')),
            UNIQUE (user_id, marketplace, source_id),
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        )
        SQL,
        <<<SQL
        CREATE TABLE IF NOT EXISTS cargo_invoice_lines (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            marketplace TEXT NOT NULL DEFAULT 'trendyol',
            invoice_serial TEXT NOT NULL DEFAULT '',
            parcel_unique_id INTEGER NOT NULL DEFAULT 0,
            order_number TEXT NOT NULL DEFAULT '',
            package_type TEXT NOT NULL DEFAULT '',
            amount REAL NOT NULL DEFAULT 0,
            desi INTEGER NOT NULL DEFAULT 0,
            created_at TEXT NOT NULL DEFAULT (datetime('now')),
            UNIQUE (user_id, marketplace, invoice_serial, parcel_unique_id, package_type),
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        )
        SQL,
        <<<SQL
        CREATE TABLE IF NOT EXISTS settings (
            user_id INTEGER PRIMARY KEY,
            data TEXT NOT NULL DEFAULT '{}',
            updated_at TEXT NOT NULL DEFAULT (datetime('now')),
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        )
        SQL,
        <<<SQL
        CREATE TABLE IF NOT EXISTS promo_uploads (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            marketplace TEXT NOT NULL DEFAULT 'trendyol',
            file_type TEXT NOT NULL DEFAULT 'commission',
            period_start TEXT,
            period_end TEXT,
            file_name TEXT,
            row_count INTEGER NOT NULL DEFAULT 0,
            error_count INTEGER NOT NULL DEFAULT 0,
            is_active INTEGER NOT NULL DEFAULT 1,
            created_at TEXT NOT NULL DEFAULT (datetime('now')),
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        )
        SQL,
        <<<SQL
        CREATE TABLE IF NOT EXISTS promo_items (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            upload_id INTEGER NOT NULL,
            barcode TEXT NOT NULL,
            title TEXT,
            brand TEXT,
            category TEXT,
            model_code TEXT,
            size TEXT,
            stock REAL,
            current_price REAL,
            plus_price REAL,
            p1_start REAL, p1_end REAL, r1 REAL,
            p2_start REAL, p2_end REAL, r2 REAL,
            p3_start REAL, p3_end REAL, r3 REAL,
            p4_start REAL, p4_end REAL, r4 REAL,
            FOREIGN KEY (upload_id) REFERENCES promo_uploads(id) ON DELETE CASCADE
        )
        SQL,
        <<<SQL
        CREATE TABLE IF NOT EXISTS promo_flash (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            upload_id INTEGER NOT NULL,
            user_id INTEGER NOT NULL,
            barcode TEXT NOT NULL,
            model_code TEXT,
            title TEXT,
            category TEXT,
            brand TEXT,
            stock REAL,
            current_price REAL,
            customer_price REAL,
            plus_price REAL,
            promotions TEXT,
            commission_rate REAL,
            next_price REAL,
            price_24h REAL,
            price_3h REAL,
            flash_price REAL,
            date24_start TEXT,
            date24_end TEXT,
            date3_start TEXT,
            date3_end TEXT,
            tariff_option TEXT,
            campaign TEXT,
            product_id TEXT,
            row_no INTEGER,
            FOREIGN KEY (upload_id) REFERENCES promo_uploads(id) ON DELETE CASCADE
        )
        SQL,
        <<<SQL
        CREATE TABLE IF NOT EXISTS promo_plus (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            upload_id INTEGER NOT NULL,
            user_id INTEGER NOT NULL,
            barcode TEXT NOT NULL,
            product_id TEXT,
            sku TEXT,
            size TEXT,
            model_code TEXT,
            title TEXT,
            category TEXT,
            brand TEXT,
            stock REAL,
            current_tsf REAL,
            commission_base REAL,
            current_commission REAL,
            plus_cap REAL,
            period_text TEXT,
            plus_commission REAL,
            plus_base REAL,
            shown_price REAL,
            plus_shown_price REAL,
            promotions TEXT,
            plus_selection TEXT,
            tariff_selection TEXT,
            calculated_commission REAL,
            cancelled TEXT,
            external_id TEXT,
            tariff_group TEXT,
            row_no INTEGER,
            selected_price REAL,
            selected_source TEXT,
            FOREIGN KEY(upload_id) REFERENCES promo_uploads(id) ON DELETE CASCADE
        )
        SQL,
        <<<SQL
        CREATE TABLE IF NOT EXISTS promo_star (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            upload_id INTEGER NOT NULL,
            user_id INTEGER NOT NULL,
            barcode TEXT NOT NULL,
            title TEXT,
            size TEXT,
            model_code TEXT,
            category TEXT,
            brand TEXT,
            stock REAL,
            commission_tariff TEXT,
            s1_high REAL,
            s1_low REAL,
            s2_high REAL,
            s2_low REAL,
            s3_high REAL,
            customer_price REAL,
            trendyol_price REAL,
            shown_price REAL,
            plus_price REAL,
            promotions TEXT,
            new_price REAL,
            apply_until TEXT,
            external_id TEXT,
            tariff_group TEXT,
            row_no INTEGER,
            selected_price REAL,
            selected_band INTEGER,
            FOREIGN KEY(upload_id) REFERENCES promo_uploads(id) ON DELETE CASCADE
        )
        SQL,
    ];
    foreach ($ddl as $sql) {
        $db->exec($sql);
    }

    // Eski veritabanları için: orders.cargo_source sütununu ekle (idempotent).
    $ordersCols = array_column($db->query('PRAGMA table_info(orders)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    if (!in_array('cargo_source', $ordersCols, true)) {
        $db->exec("ALTER TABLE orders ADD COLUMN cargo_source TEXT NOT NULL DEFAULT 'tarife'");
    }
    if (!in_array('desi', $ordersCols, true)) {
        $db->exec('ALTER TABLE orders ADD COLUMN desi REAL');
    }
    if (!in_array('cargo_provider', $ordersCols, true)) {
        $db->exec("ALTER TABLE orders ADD COLUMN cargo_provider TEXT NOT NULL DEFAULT ''");
    }

    $integrCols = array_column($db->query('PRAGMA table_info(integrations)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    if (!in_array('last_full_sync_at', $integrCols, true)) {
        $db->exec('ALTER TABLE integrations ADD COLUMN last_full_sync_at TEXT');
    }

    $promoCols = array_column($db->query('PRAGMA table_info(promo_uploads)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    if (!in_array('errors_json', $promoCols, true)) {
        $db->exec('ALTER TABLE promo_uploads ADD COLUMN errors_json TEXT');
    }
    if (!in_array('campaign_name', $promoCols, true)) {
        $db->exec('ALTER TABLE promo_uploads ADD COLUMN campaign_name TEXT');
    }
    foreach ([
        'headers_json' => 'TEXT',
        'top_json' => 'TEXT',
        'price_col' => 'INTEGER',
        'promo_type' => 'TEXT',
        'promo_condition' => 'REAL',
        'promo_reward' => 'REAL',
        'source_path' => 'TEXT',
    ] as $col => $type) {
        if (!in_array($col, $promoCols, true)) $db->exec("ALTER TABLE promo_uploads ADD COLUMN {$col} {$type}");
    }

    $db->exec("CREATE TABLE IF NOT EXISTS promo_campaign (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        upload_id INTEGER NOT NULL,
        user_id INTEGER NOT NULL,
        row_no INTEGER,
        barcode TEXT,
        title TEXT,
        product_code TEXT,
        category TEXT,
        brand TEXT,
        color TEXT,
        size TEXT,
        stock_code TEXT,
        stock REAL,
        current_price REAL,
        max_price REAL,
        seller_price REAL,
        listing_id TEXT,
        cost REAL,
        kdv REAL,
        cost_vat REAL,
        desi REAL,
        commission_rate REAL,
        profit REAL,
        margin REAL,
        calc_price REAL,
        raw_json TEXT,
        UNIQUE(upload_id, row_no)
    )");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_promo_campaign_upload ON promo_campaign(upload_id)');
    $campCols = array_column($db->query('PRAGMA table_info(promo_campaign)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    if (!in_array('raw_json', $campCols, true)) {
        $db->exec('ALTER TABLE promo_campaign ADD COLUMN raw_json TEXT');
    }
    if (!in_array('calc_price', $campCols, true)) {
        $db->exec('ALTER TABLE promo_campaign ADD COLUMN calc_price REAL');
    }

    if ($db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='promo_flash'")->fetchColumn()) {
        $flashCols = array_column($db->query('PRAGMA table_info(promo_flash)')->fetchAll(PDO::FETCH_ASSOC), 'name');
        if (!in_array('selected_price', $flashCols, true)) {
            $db->exec('ALTER TABLE promo_flash ADD COLUMN selected_price REAL');
        }
        if (!in_array('selected_source', $flashCols, true)) {
            $db->exec('ALTER TABLE promo_flash ADD COLUMN selected_source TEXT');
        }
    }

    // Trendyol'a geri yüklenecek dosya için gereken ek sütunlar + seçim durumu.
    $itemCols = array_column($db->query('PRAGMA table_info(promo_items)')->fetchAll(PDO::FETCH_ASSOC), 'name');    foreach ([
        'sku' => 'TEXT',
        'shown_price' => 'REAL',
        'promotions' => 'TEXT',
        'external_id' => 'TEXT',
        'tariff_group' => 'TEXT',
        'period_text' => 'TEXT',
        'row_no' => 'INTEGER',
        'selected_band' => 'INTEGER',
        'selected_price' => 'REAL',
    ] as $col => $type) {
        if (!in_array($col, $itemCols, true)) {
            $db->exec("ALTER TABLE promo_items ADD COLUMN {$col} {$type}");
        }
    }

    $lineCols = array_column($db->query('PRAGMA table_info(order_lines)')->fetchAll(PDO::FETCH_ASSOC), 'name');    if (!in_array('cost_vat_rate', $lineCols, true)) {
        $db->exec('ALTER TABLE order_lines ADD COLUMN cost_vat_rate REAL');
    }
    // Melontik birebir: iade satırları satış/maliyetten düşülür; orijinal değerler saklanır.
    foreach ([
        'sale_orig' => 'REAL',
        'cost_orig' => 'REAL',
        'line_id' => 'TEXT',
        'product_id' => 'TEXT',
        'gross_amount' => 'REAL',
        'returned_qty' => 'INTEGER NOT NULL DEFAULT 0',
        'net_vat' => 'REAL',
        'stopaj' => 'REAL',
        'item_profit' => 'REAL',
        'extra_expense' => 'REAL NOT NULL DEFAULT 0',
        'extra_orig' => 'REAL NOT NULL DEFAULT 0',
        'delivery_type' => "TEXT NOT NULL DEFAULT 'standart'",
    ] as $col => $type) {
        if (!in_array($col, $lineCols, true)) {
            $db->exec("ALTER TABLE order_lines ADD COLUMN {$col} {$type}");
        }
    }
    // Melontik birebir: siparişin indirim öncesi brüt tutarı ve indirim kalemleri.
    foreach ([
        'gross_amount' => 'REAL',
        'discount' => 'REAL',
        'return_count' => 'INTEGER NOT NULL DEFAULT 0',
        'return_delivery_loss' => 'REAL NOT NULL DEFAULT 0',
        'cargo_base' => 'REAL',
        'extra_expense' => 'REAL NOT NULL DEFAULT 0',
    ] as $col => $type) {
        if (!in_array($col, $ordersCols, true)) {
            $db->exec("ALTER TABLE orders ADD COLUMN {$col} {$type}");
        }
    }
    $db->exec("CREATE TABLE IF NOT EXISTS order_discounts (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        order_id INTEGER NOT NULL,
        name TEXT NOT NULL DEFAULT '',
        amount REAL NOT NULL DEFAULT 0,
        UNIQUE(order_id, name),
        FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE
    )");
    $db->exec("CREATE TABLE IF NOT EXISTS order_returns (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL,
        marketplace TEXT NOT NULL,
        order_number TEXT NOT NULL,
        barcode TEXT NOT NULL DEFAULT '',
        line_id TEXT NOT NULL DEFAULT '',
        quantity INTEGER NOT NULL DEFAULT 0,
        claim_date TEXT,
        updated_at TEXT NOT NULL DEFAULT (datetime('now')),
        UNIQUE(user_id, marketplace, order_number, line_id, barcode),
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    )");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_order_returns_num ON order_returns(user_id, marketplace, order_number)');
    // İndirimler: Trendyol "İndirim Excel"i satırları (9 sütunlu ürün listesi).
    $db->exec("CREATE TABLE IF NOT EXISTS promo_discount (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        upload_id INTEGER NOT NULL,
        user_id INTEGER NOT NULL,
        row_no INTEGER,
        product_id TEXT,
        title TEXT,
        brand TEXT,
        color TEXT,
        size TEXT,
        barcode TEXT,
        model_code TEXT,
        price REAL,
        stock REAL,
        buybox TEXT,
        cost REAL,
        kdv REAL,
        cost_vat REAL,
        desi REAL,
        commission_rate REAL,
        joined TEXT DEFAULT 'Hayır',
        selected INTEGER NOT NULL DEFAULT 0,
        FOREIGN KEY (upload_id) REFERENCES promo_uploads(id) ON DELETE CASCADE
    )");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_promo_discount_upload ON promo_discount(upload_id)');    // Eski kayıtlar: taban kargo = mevcut kargo (iade çarpanı sonradan uygulanır).
    $db->exec('UPDATE orders SET cargo_base = cargo WHERE cargo_base IS NULL');
    if (!in_array('commission_estimated', $lineCols, true)) {
        $db->exec('ALTER TABLE order_lines ADD COLUMN commission_estimated INTEGER NOT NULL DEFAULT 0');
    }
    if (!in_array('cost_missing', $lineCols, true)) {
        $db->exec('ALTER TABLE order_lines ADD COLUMN cost_missing INTEGER NOT NULL DEFAULT 0');
    }
    if (!in_array('commission_estimated', $ordersCols, true)) {
        $db->exec('ALTER TABLE orders ADD COLUMN commission_estimated INTEGER NOT NULL DEFAULT 0');
    }
    if (!in_array('cost_missing', $ordersCols, true)) {
        $db->exec('ALTER TABLE orders ADD COLUMN cost_missing INTEGER NOT NULL DEFAULT 0');
    }
    if (!in_array('invoice_expected', $ordersCols, true)) {
        $db->exec('ALTER TABLE orders ADD COLUMN invoice_expected REAL');
    }

    // Ürün ayarları ek alanları (melontik: iade oranı, teslimat tipi, ekstra gider)
    $prodCols = array_column($db->query('PRAGMA table_info(products)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    if (!in_array('return_rate', $prodCols, true)) {
        $db->exec('ALTER TABLE products ADD COLUMN return_rate REAL');
    }
    if (!in_array('delivery_type', $prodCols, true)) {
        $db->exec("ALTER TABLE products ADD COLUMN delivery_type TEXT NOT NULL DEFAULT 'standart'");
    }
    if (!in_array('extra_expense', $prodCols, true)) {
        $db->exec('ALTER TABLE products ADD COLUMN extra_expense REAL NOT NULL DEFAULT 0');
    }
    if (!in_array('extra_expense_pct', $prodCols, true)) {
        $db->exec('ALTER TABLE products ADD COLUMN extra_expense_pct REAL NOT NULL DEFAULT 0');
    }
    if (!in_array('min_order_quantity', $prodCols, true)) {
        $db->exec('ALTER TABLE products ADD COLUMN min_order_quantity INTEGER NOT NULL DEFAULT 1');
    }
    // Ekstra gider geçmişi: melontik sipariş anındaki değeri dondurur (order.extra_cost).
    // Mevcut ürünler için başlangıç kaydı = ürünün son güncellenme zamanı; eski siparişler 0 kalır.
    $ehCols = array_column($db->query('PRAGMA table_info(extra_history)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    if (!in_array('mode', $ehCols, true)) {
        $db->exec("ALTER TABLE extra_history ADD COLUMN mode TEXT NOT NULL DEFAULT 'fixed'");
    }
    if ((int)$db->query('SELECT COUNT(*) FROM extra_history')->fetchColumn() === 0) {
        $db->exec("INSERT INTO extra_history (user_id, marketplace, barcode, amount, mode, observed_at)
                   SELECT user_id, marketplace, barcode, extra_expense, 'fixed', COALESCE(NULLIF(updated_at, ''), datetime('now'))
                   FROM products WHERE extra_expense > 0");
    }
    if (!in_array('stock', $prodCols, true)) {
        $db->exec('ALTER TABLE products ADD COLUMN stock REAL');
    }
    if (!in_array('model_code', $prodCols, true)) {
        $db->exec('ALTER TABLE products ADD COLUMN model_code TEXT');
    }
    if (!in_array('size', $prodCols, true)) {
        $db->exec('ALTER TABLE products ADD COLUMN size TEXT');
    }
    if (!in_array('color', $prodCols, true)) {
        $db->exec('ALTER TABLE products ADD COLUMN color TEXT');
    }
    if (!in_array('brand', $prodCols, true)) {
        $db->exec('ALTER TABLE products ADD COLUMN brand TEXT');
    }
    if (!in_array('stock_code', $prodCols, true)) {
        $db->exec('ALTER TABLE products ADD COLUMN stock_code TEXT');
    }

    // Satıcı paneli ürünleri için Trendyol ürün içerik ID'si (buybox eşleştirmesi)
    $prodCols2 = array_column($db->query('PRAGMA table_info(products)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    if (!in_array('product_id', $prodCols2, true)) {
        $db->exec('ALTER TABLE products ADD COLUMN product_id TEXT');
    }
    $db->exec('CREATE INDEX IF NOT EXISTS idx_products_pid ON products(user_id, product_id)');

    // Buybox: rakip mağaza teklifleri
    $db->exec("CREATE TABLE IF NOT EXISTS buybox_offers (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL,
        store_id TEXT NOT NULL,
        store_name TEXT,
        product_id TEXT NOT NULL,
        title TEXT,
        price REAL,
        url TEXT,
        fetched_at TEXT NOT NULL DEFAULT (datetime('now')),
        UNIQUE(user_id, store_id, product_id)
    )");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_buybox_user_pid ON buybox_offers(user_id, product_id)');

    // ---- Hesap güvenliği & e-posta ----
    $userCols = array_column($db->query('PRAGMA table_info(users)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    foreach ([
        'name' => 'TEXT',
        'email_verified_at' => 'TEXT',
        'session_epoch' => 'INTEGER NOT NULL DEFAULT 0',
        'last_login_at' => 'TEXT',
    ] as $col => $type) {
        if (!in_array($col, $userCols, true)) {
            $db->exec("ALTER TABLE users ADD COLUMN {$col} {$type}");
        }
    }

    $intCols = array_column($db->query('PRAGMA table_info(integrations)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    if (!in_array('store_name', $intCols, true)) {
        $db->exec('ALTER TABLE integrations ADD COLUMN store_name TEXT');
    }
    if (!in_array('mail_error_sent_at', $intCols, true)) {
        $db->exec('ALTER TABLE integrations ADD COLUMN mail_error_sent_at TEXT');
    }

    // Doğrulama kodları: HMAC ile saklanır, tek kullanımlık, süreli.
    $db->exec("CREATE TABLE IF NOT EXISTS email_codes (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL,
        purpose TEXT NOT NULL DEFAULT 'verify',
        code_hash TEXT NOT NULL,
        expires_at TEXT NOT NULL,
        attempts INTEGER NOT NULL DEFAULT 0,
        used_at TEXT,
        ip TEXT,
        created_at TEXT NOT NULL DEFAULT (datetime('now')),
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    )");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_email_codes_user ON email_codes(user_id, purpose, used_at)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_email_codes_ip ON email_codes(ip, created_at)');

    // Şifre sıfırlama: yalnız token'ın SHA-256 özeti saklanır.
    $db->exec("CREATE TABLE IF NOT EXISTS password_resets (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL,
        token_hash TEXT NOT NULL UNIQUE,
        expires_at TEXT NOT NULL,
        used_at TEXT,
        ip TEXT,
        created_at TEXT NOT NULL DEFAULT (datetime('now')),
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    )");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_password_resets_user ON password_resets(user_id, used_at)');

    // Giriş yapılan cihazlar (yeni cihaz bildirimi için).
    $db->exec("CREATE TABLE IF NOT EXISTS login_devices (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL,
        device_key TEXT NOT NULL,
        device_label TEXT NOT NULL DEFAULT '',
        ip TEXT,
        first_seen TEXT NOT NULL DEFAULT (datetime('now')),
        last_seen TEXT NOT NULL DEFAULT (datetime('now')),
        UNIQUE(user_id, device_key),
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    )");

    // E-posta kuyruğu: idempotency (dedupe_key) + backoff + deneme limiti.
    $db->exec("CREATE TABLE IF NOT EXISTS mail_outbox (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL,
        template TEXT NOT NULL,
        to_email TEXT NOT NULL,
        vars TEXT NOT NULL DEFAULT '{}',
        dedupe_key TEXT,
        status TEXT NOT NULL DEFAULT 'pending',
        attempts INTEGER NOT NULL DEFAULT 0,
        next_at TEXT NOT NULL,
        last_error TEXT,
        sent_at TEXT,
        created_at TEXT NOT NULL DEFAULT (datetime('now'))
    )");
    $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS idx_mail_outbox_dedupe ON mail_outbox(dedupe_key) WHERE dedupe_key IS NOT NULL');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_mail_outbox_due ON mail_outbox(status, next_at)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_mail_outbox_user ON mail_outbox(user_id, status)');

    // Giriş/kayıt denemesi sınırlama (brute-force koruması).
    $db->exec("CREATE TABLE IF NOT EXISTS auth_throttle (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        kind TEXT NOT NULL,
        ident TEXT NOT NULL DEFAULT '',
        ip TEXT NOT NULL DEFAULT '',
        created_at TEXT NOT NULL DEFAULT (datetime('now'))
    )");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_throttle_lookup ON auth_throttle(kind, ident, ip, created_at)');

    // Kullanıcı + pazaryeri başına TEK entegrasyon (eşzamanlı kayıtta mükerrer engeli).
    try {
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS idx_integrations_user_market ON integrations(user_id, marketplace)');
    } catch (Throwable $e) {
        // Mevcut mükerrer kayıt varsa index kurulamaz; veri temizlenince kurulur.
    }

    // Şema işaretleri (tek seferlik veri geçişleri).
    $db->exec("CREATE TABLE IF NOT EXISTS schema_meta (
        key TEXT PRIMARY KEY,
        value TEXT,
        updated_at TEXT NOT NULL DEFAULT (datetime('now'))
    )");
    if ($db->query("SELECT value FROM schema_meta WHERE key = 'email_verify_backfill'")->fetchColumn() === false) {
        // Bu sürümden ÖNCE kayıtlı kullanıcılar doğrulanmış sayılır; mevcut akış bozulmaz.
        $db->exec("UPDATE users SET email_verified_at = COALESCE(created_at, datetime('now'))
                   WHERE email_verified_at IS NULL OR email_verified_at = ''");
        $db->exec("INSERT INTO schema_meta (key, value) VALUES ('email_verify_backfill', datetime('now'))");
    }

    // Sorgu performansı için index'ler (100+ mağaza hedefi). Idempotent.
    $db->exec('CREATE INDEX IF NOT EXISTS idx_orders_user_date ON orders(user_id, marketplace, order_date)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_orders_user_status ON orders(user_id, marketplace, status)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_order_lines_order ON order_lines(order_id)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_cost_history_user ON cost_history(user_id, barcode)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_extra_history_user ON extra_history(user_id, barcode)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_integrations_user ON integrations(user_id, marketplace)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_finance_user_date ON finance_items(user_id, marketplace, transaction_date)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_promo_items_upload ON promo_items(upload_id)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_promo_items_barcode ON promo_items(barcode)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_promo_uploads_user ON promo_uploads(user_id, file_type)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_settlement_user_order ON settlement_lines(user_id, marketplace, order_number)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_settlement_user_date ON settlement_lines(user_id, marketplace, transaction_date)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_cargo_lines_user_order ON cargo_invoice_lines(user_id, marketplace, order_number)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_cargo_lines_user_parcel ON cargo_invoice_lines(user_id, marketplace, parcel_unique_id)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_campaign_file_rows_upload ON campaign_file_rows(upload_id)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_campaign_file_rows_barcode ON campaign_file_rows(user_id, barcode)');
}
