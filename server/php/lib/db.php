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

    // Ürün kapak fotoğrafı (Trendyol CDN) — komisyon tarifesi/star ekranlarında gösterilir
    $prodCols3 = array_column($db->query('PRAGMA table_info(products)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    if (!in_array('image_url', $prodCols3, true)) {
        $db->exec('ALTER TABLE products ADD COLUMN image_url TEXT');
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

    // ---- Ticari abonelik çekirdeği ----
    $db->exec("CREATE TABLE IF NOT EXISTS plans (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        code TEXT NOT NULL UNIQUE,
        name TEXT NOT NULL,
        price_monthly REAL NOT NULL DEFAULT 0,
        price_yearly REAL NOT NULL DEFAULT 0,
        currency TEXT NOT NULL DEFAULT 'TRY',
        trial_days INTEGER NOT NULL DEFAULT 7,
        grace_days INTEGER NOT NULL DEFAULT 3,
        is_public INTEGER NOT NULL DEFAULT 1,
        is_active INTEGER NOT NULL DEFAULT 1,
        sort_order INTEGER NOT NULL DEFAULT 0,
        created_at TEXT NOT NULL DEFAULT (datetime('now')),
        updated_at TEXT NOT NULL DEFAULT (datetime('now'))
    )");
    $db->exec("CREATE TABLE IF NOT EXISTS plan_features (
        plan_id INTEGER NOT NULL,
        feature_key TEXT NOT NULL,
        enabled INTEGER NOT NULL DEFAULT 1,
        PRIMARY KEY (plan_id, feature_key)
    )");
    $db->exec("CREATE TABLE IF NOT EXISTS plan_limits (
        plan_id INTEGER NOT NULL,
        limit_key TEXT NOT NULL,
        limit_value INTEGER NOT NULL DEFAULT 0,
        PRIMARY KEY (plan_id, limit_key)
    )");
    $db->exec("CREATE TABLE IF NOT EXISTS subscriptions (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL,
        integration_id INTEGER NOT NULL,
        plan_id INTEGER NOT NULL,
        status TEXT NOT NULL DEFAULT 'trialing',
        provider TEXT NOT NULL DEFAULT 'manual',
        provider_ref TEXT,
        trial_started_at TEXT,
        trial_ends_at TEXT,
        current_period_start TEXT,
        current_period_end TEXT,
        cancel_at_period_end INTEGER NOT NULL DEFAULT 0,
        canceled_at TEXT,
        suspended_at TEXT,
        created_at TEXT NOT NULL DEFAULT (datetime('now')),
        updated_at TEXT NOT NULL DEFAULT (datetime('now')),
        UNIQUE (integration_id),
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
        FOREIGN KEY (integration_id) REFERENCES integrations(id) ON DELETE CASCADE
    )");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_subscriptions_user ON subscriptions(user_id, status)');
    $db->exec("CREATE TABLE IF NOT EXISTS subscription_events (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        subscription_id INTEGER NOT NULL,
        from_status TEXT NOT NULL,
        to_status TEXT NOT NULL,
        reason TEXT NOT NULL DEFAULT '',
        meta TEXT NOT NULL DEFAULT '{}',
        created_at TEXT NOT NULL DEFAULT (datetime('now')),
        FOREIGN KEY (subscription_id) REFERENCES subscriptions(id) ON DELETE CASCADE
    )");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_sub_events ON subscription_events(subscription_id, id)');
    // Deneme defteri: mağaza başına ömür boyu 1 deneme (hesaplar arası suistimal engeli).
    $db->exec("CREATE TABLE IF NOT EXISTS store_trials (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        marketplace TEXT NOT NULL,
        seller_id TEXT NOT NULL,
        user_id INTEGER NOT NULL,
        first_trial_at TEXT NOT NULL DEFAULT (datetime('now')),
        UNIQUE (marketplace, seller_id)
    )");

    // Plan tohumları yalnız tablo boşsa eklenir (admin sonradan değiştirebilir).
    if ((int)$db->query('SELECT COUNT(*) FROM plans')->fetchColumn() === 0) {
        $seed = [
            ['trial', 'Ücretsiz Deneme', 0.0, 0.0, 7, 3, 0, 10, [
                'dashboard' => 1, 'orders' => 1, 'products' => 1, 'reports.basic' => 1, 'reports.advanced' => 1,
                'reports.penalty_detail' => 1, 'export.excel' => 1, 'promo.tools' => 1, 'api.access' => 1,
            ], ['report_days' => 7, 'max_products' => 500, 'max_stores' => -1]],
            ['starter', 'Başlangıç', 499.90, 4999.00, 7, 3, 1, 20, [
                'dashboard' => 1, 'orders' => 1, 'products' => 1, 'reports.basic' => 1,
                'reports.penalty_detail' => 1, 'export.excel' => 1, 'promo.tools' => 1, 'api.access' => 1,
            ], ['report_days' => 30, 'max_products' => 5000, 'max_stores' => 3]],
            ['pro', 'Profesyonel', 999.90, 9999.00, 7, 5, 1, 30, [
                'dashboard' => 1, 'orders' => 1, 'products' => 1, 'reports.basic' => 1, 'reports.advanced' => 1,
                'reports.penalty_detail' => 1, 'export.excel' => 1, 'promo.tools' => 1, 'api.access' => 1,
            ], ['report_days' => 3650, 'max_products' => -1, 'max_stores' => -1]],
            ['legacy', 'Mevcut Müşteri', 0.0, 0.0, 0, 3650, 0, 99, [
                'dashboard' => 1, 'orders' => 1, 'products' => 1, 'reports.basic' => 1, 'reports.advanced' => 1,
                'reports.penalty_detail' => 1, 'export.excel' => 1, 'promo.tools' => 1, 'api.access' => 1,
            ], ['report_days' => 3650, 'max_products' => -1, 'max_stores' => -1]],
        ];
        $insPlan = $db->prepare(
            "INSERT INTO plans (code, name, price_monthly, price_yearly, trial_days, grace_days, is_public, sort_order)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $insFeat = $db->prepare('INSERT INTO plan_features (plan_id, feature_key, enabled) VALUES (?, ?, ?)');
        $insLim = $db->prepare('INSERT INTO plan_limits (plan_id, limit_key, limit_value) VALUES (?, ?, ?)');
        foreach ($seed as [$code, $name, $pm, $py, $trialDays, $grace, $public, $sort, $features, $limits]) {
            $insPlan->execute([$code, $name, $pm, $py, $trialDays, $grace, $public, $sort]);
            $pid = (int)$db->lastInsertId();
            foreach ($features as $k => $v) $insFeat->execute([$pid, $k, (int)$v]);
            foreach ($limits as $k => $v) $insLim->execute([$pid, $k, (int)$v]);
        }
    }

    // Mağaza başına TEK abonelik; entegrasyon tekilliği (user, marketplace, seller_id).
    $db->exec('DROP INDEX IF EXISTS idx_integrations_user_market');
    try {
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS idx_integrations_store ON integrations(user_id, marketplace, seller_id)');
    } catch (Throwable $e) {
        // Eski mükerrer kayıt varsa index kurulamaz; veri temizlenince kurulur.
    }

    // ---- Ödeme altyapısı (sağlayıcıdan bağımsız) ----
    $db->exec("CREATE TABLE IF NOT EXISTS payment_checkouts (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        token TEXT NOT NULL UNIQUE,
        user_id INTEGER NOT NULL,
        integration_id INTEGER NOT NULL,
        plan_id INTEGER NOT NULL,
        billing_period TEXT NOT NULL DEFAULT 'monthly',
        amount REAL NOT NULL,
        currency TEXT NOT NULL DEFAULT 'TRY',
        discount REAL NOT NULL DEFAULT 0,
        coupon_id INTEGER,
        status TEXT NOT NULL DEFAULT 'pending',
        provider TEXT NOT NULL DEFAULT 'mock',
        provider_ref TEXT,
        provider_payload TEXT,
        price_snapshot TEXT NOT NULL DEFAULT '{}',
        created_at TEXT NOT NULL DEFAULT (datetime('now')),
        updated_at TEXT NOT NULL DEFAULT (datetime('now')),
        expires_at TEXT NOT NULL,
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
        FOREIGN KEY (integration_id) REFERENCES integrations(id) ON DELETE CASCADE
    )");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_checkout_user ON payment_checkouts(user_id, status)');

    $db->exec("CREATE TABLE IF NOT EXISTS payments (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL,
        integration_id INTEGER NOT NULL,
        subscription_id INTEGER,
        checkout_id INTEGER,
        provider TEXT NOT NULL,
        provider_payment_id TEXT NOT NULL UNIQUE,
        kind TEXT NOT NULL DEFAULT 'first',
        amount REAL NOT NULL,
        currency TEXT NOT NULL DEFAULT 'TRY',
        status TEXT NOT NULL DEFAULT 'pending',
        paid_at TEXT,
        period_start TEXT,
        period_end TEXT,
        price_snapshot TEXT NOT NULL DEFAULT '{}',
        contract_version TEXT NOT NULL DEFAULT '',
        created_at TEXT NOT NULL DEFAULT (datetime('now')),
        updated_at TEXT NOT NULL DEFAULT (datetime('now')),
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    )");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_payments_user ON payments(user_id, paid_at)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_payments_store ON payments(integration_id, paid_at)');

    // Değişmez olay defteri (webhook + iç olaylar). UPDATE/DELETE yok.
    $db->exec("CREATE TABLE IF NOT EXISTS payment_events (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        provider TEXT NOT NULL,
        event_id TEXT NOT NULL,
        type TEXT NOT NULL,
        payload TEXT NOT NULL DEFAULT '{}',
        status TEXT NOT NULL DEFAULT 'received',
        error TEXT,
        received_at TEXT NOT NULL DEFAULT (datetime('now')),
        processed_at TEXT,
        UNIQUE (provider, event_id)
    )");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_payment_events_status ON payment_events(status, received_at)');

    $db->exec("CREATE TABLE IF NOT EXISTS refunds (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        payment_id INTEGER NOT NULL,
        amount REAL NOT NULL,
        reason TEXT NOT NULL DEFAULT '',
        status TEXT NOT NULL DEFAULT 'pending',
        provider_ref TEXT,
        created_at TEXT NOT NULL DEFAULT (datetime('now')),
        FOREIGN KEY (payment_id) REFERENCES payments(id) ON DELETE CASCADE
    )");

    $db->exec("CREATE TABLE IF NOT EXISTS disputes (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        payment_id INTEGER NOT NULL,
        provider_ref TEXT,
        status TEXT NOT NULL DEFAULT 'open',
        amount REAL NOT NULL DEFAULT 0,
        note TEXT NOT NULL DEFAULT '',
        created_at TEXT NOT NULL DEFAULT (datetime('now')),
        FOREIGN KEY (payment_id) REFERENCES payments(id) ON DELETE CASCADE
    )");

    $db->exec("CREATE TABLE IF NOT EXISTS invoices (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        payment_id INTEGER NOT NULL UNIQUE,
        number TEXT NOT NULL UNIQUE,
        amount REAL NOT NULL,
        vat REAL NOT NULL DEFAULT 0,
        currency TEXT NOT NULL DEFAULT 'TRY',
        issued_at TEXT NOT NULL DEFAULT (datetime('now')),
        meta TEXT NOT NULL DEFAULT '{}',
        FOREIGN KEY (payment_id) REFERENCES payments(id) ON DELETE CASCADE
    )");

    $db->exec("CREATE TABLE IF NOT EXISTS coupons (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        code TEXT NOT NULL UNIQUE,
        type TEXT NOT NULL DEFAULT 'percent',
        value REAL NOT NULL DEFAULT 0,
        plan_code TEXT,
        max_uses INTEGER NOT NULL DEFAULT 0,
        used_count INTEGER NOT NULL DEFAULT 0,
        starts_at TEXT,
        ends_at TEXT,
        is_active INTEGER NOT NULL DEFAULT 1,
        created_at TEXT NOT NULL DEFAULT (datetime('now'))
    )");
    $db->exec("CREATE TABLE IF NOT EXISTS coupon_redemptions (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        coupon_id INTEGER NOT NULL,
        user_id INTEGER NOT NULL,
        payment_id INTEGER,
        created_at TEXT NOT NULL DEFAULT (datetime('now')),
        UNIQUE (coupon_id, user_id)
    )");

    // Müşteriye özel fiyat (kupon/kampanya dışı, kalıcı indirim).
    $db->exec("CREATE TABLE IF NOT EXISTS customer_prices (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL,
        plan_id INTEGER NOT NULL,
        price REAL NOT NULL,
        note TEXT NOT NULL DEFAULT '',
        created_at TEXT NOT NULL DEFAULT (datetime('now')),
        UNIQUE (user_id, plan_id)
    )");

    // Admin işlem denetimi (fiyat, iade, plan değişimi…).
    $db->exec("CREATE TABLE IF NOT EXISTS billing_audit (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        actor TEXT NOT NULL DEFAULT 'system',
        action TEXT NOT NULL,
        entity TEXT NOT NULL,
        entity_id INTEGER NOT NULL DEFAULT 0,
        before_json TEXT NOT NULL DEFAULT '{}',
        after_json TEXT NOT NULL DEFAULT '{}',
        created_at TEXT NOT NULL DEFAULT (datetime('now'))
    )");

    $db->exec("CREATE TABLE IF NOT EXISTS reconciliation_runs (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        provider TEXT NOT NULL,
        from_at TEXT NOT NULL,
        to_at TEXT NOT NULL,
        checked INTEGER NOT NULL DEFAULT 0,
        matched INTEGER NOT NULL DEFAULT 0,
        mismatched INTEGER NOT NULL DEFAULT 0,
        report_json TEXT NOT NULL DEFAULT '{}',
        created_at TEXT NOT NULL DEFAULT (datetime('now'))
    )");

    // Abonelik: fiyat/sözleşme dondurma, dönem tipi, sağlayıcı referansı, plan değişimi.
    $subCols = array_column($db->query('PRAGMA table_info(subscriptions)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    foreach ([
        'billing_period' => "TEXT NOT NULL DEFAULT 'monthly'",
        'price_snapshot' => 'REAL',
        'currency' => "TEXT NOT NULL DEFAULT 'TRY'",
        'contract_version' => "TEXT NOT NULL DEFAULT ''",
        'provider_subscription_ref' => 'TEXT',
        'pending_plan_id' => 'INTEGER',
        'pending_billing_period' => 'TEXT',
    ] as $col => $type) {
        if (!in_array($col, $subCols, true)) {
            $db->exec("ALTER TABLE subscriptions ADD COLUMN {$col} {$type}");
        }
    }

    $db->exec("CREATE TABLE IF NOT EXISTS payment_profiles (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL UNIQUE,
        name TEXT NOT NULL DEFAULT '',
        surname TEXT NOT NULL DEFAULT '',
        gsm TEXT NOT NULL DEFAULT '',
        identity_number TEXT NOT NULL DEFAULT '',
        address TEXT NOT NULL DEFAULT '',
        city TEXT NOT NULL DEFAULT '',
        country TEXT NOT NULL DEFAULT 'Türkiye',
        updated_at TEXT NOT NULL DEFAULT (datetime('now')),
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    )");

    // Paket ↔ sağlayıcı plan referansı (admin panelinden doldurulur).
    $planCols = array_column($db->query('PRAGMA table_info(plans)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    if (!in_array('provider_plan_ref', $planCols, true)) {
        $db->exec('ALTER TABLE plans ADD COLUMN provider_plan_ref TEXT');
    }

    // ---- Super Admin paneli ----
    $db->exec("CREATE TABLE IF NOT EXISTS admin_users (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        email TEXT NOT NULL UNIQUE,
        password_hash TEXT NOT NULL,
        name TEXT NOT NULL DEFAULT '',
        role TEXT NOT NULL DEFAULT 'customer_support',
        is_active INTEGER NOT NULL DEFAULT 1,
        twofa_secret_enc TEXT NOT NULL DEFAULT '',
        twofa_enabled INTEGER NOT NULL DEFAULT 0,
        twofa_confirmed_at TEXT,
        last_login_at TEXT,
        created_at TEXT NOT NULL DEFAULT (datetime('now')),
        updated_at TEXT NOT NULL DEFAULT (datetime('now'))
    )");
    $db->exec("CREATE TABLE IF NOT EXISTS admin_role_permissions (
        role TEXT NOT NULL,
        perm TEXT NOT NULL,
        PRIMARY KEY (role, perm)
    )");
    $db->exec("CREATE TABLE IF NOT EXISTS admin_audit (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        admin_id INTEGER NOT NULL DEFAULT 0,
        admin_email TEXT NOT NULL DEFAULT '',
        action TEXT NOT NULL,
        entity TEXT NOT NULL DEFAULT '',
        entity_id INTEGER NOT NULL DEFAULT 0,
        before_json TEXT NOT NULL DEFAULT '{}',
        after_json TEXT NOT NULL DEFAULT '{}',
        ip TEXT NOT NULL DEFAULT '',
        created_at TEXT NOT NULL DEFAULT (datetime('now'))
    )");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_admin_audit_time ON admin_audit(created_at)');

    // Aşama 1 sertleştirme: admin oturumları, kurtarma kodları, TOTP replay engeli, denetim bütünlüğü.
    $db->exec("CREATE TABLE IF NOT EXISTS admin_sessions (
        id TEXT PRIMARY KEY,
        admin_id INTEGER NOT NULL,
        created_at TEXT NOT NULL,
        last_seen_at TEXT NOT NULL,
        absolute_expires_at TEXT NOT NULL,
        ip TEXT NOT NULL DEFAULT '',
        user_agent TEXT NOT NULL DEFAULT '',
        revoked_at TEXT,
        revoke_reason TEXT NOT NULL DEFAULT '',
        FOREIGN KEY (admin_id) REFERENCES admin_users(id) ON DELETE CASCADE
    )");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_admin_sessions_admin ON admin_sessions(admin_id, revoked_at)');
    $db->exec("CREATE TABLE IF NOT EXISTS admin_recovery_codes (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        admin_id INTEGER NOT NULL,
        code_hash TEXT NOT NULL,
        used_at TEXT,
        created_at TEXT NOT NULL DEFAULT (datetime('now')),
        FOREIGN KEY (admin_id) REFERENCES admin_users(id) ON DELETE CASCADE
    )");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_admin_recovery_admin ON admin_recovery_codes(admin_id, used_at)');
    $db->exec("CREATE TABLE IF NOT EXISTS admin_totp_used (
        admin_id INTEGER NOT NULL,
        step INTEGER NOT NULL,
        used_at TEXT NOT NULL DEFAULT (datetime('now')),
        PRIMARY KEY (admin_id, step),
        FOREIGN KEY (admin_id) REFERENCES admin_users(id) ON DELETE CASCADE
    )");
    $db->exec("CREATE TABLE IF NOT EXISTS admin_security_events (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        admin_id INTEGER NOT NULL DEFAULT 0,
        kind TEXT NOT NULL,
        severity TEXT NOT NULL DEFAULT 'info',
        detail TEXT NOT NULL DEFAULT '{}',
        ip TEXT NOT NULL DEFAULT '',
        created_at TEXT NOT NULL DEFAULT (datetime('now'))
    )");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_admin_sec_events ON admin_security_events(created_at)');
    // admin_audit bütünlük zinciri (mevcut tabloya ek kolonlar).
    $auditCols = array_column($db->query('PRAGMA table_info(admin_audit)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    if (!in_array('prev_hash', $auditCols, true)) {
        $db->exec("ALTER TABLE admin_audit ADD COLUMN prev_hash TEXT NOT NULL DEFAULT ''");
    }
    if (!in_array('row_hash', $auditCols, true)) {
        $db->exec("ALTER TABLE admin_audit ADD COLUMN row_hash TEXT NOT NULL DEFAULT ''");
    }
    // Migration öncesi (hash'siz) audit kayıtlarını zincire dahil et ve doğrulanabilir yap.
    $legacyAudit = (int)$db->query("SELECT COUNT(*) FROM admin_audit WHERE row_hash = ''")->fetchColumn();
    if ($legacyAudit > 0) {
        $db->exec('DROP TRIGGER IF EXISTS trg_admin_audit_no_update');
        $db->exec('DROP TRIGGER IF EXISTS trg_admin_audit_no_delete');
        $prev = '';
        $upd = $db->prepare('UPDATE admin_audit SET prev_hash = ?, row_hash = ? WHERE id = ?');
        foreach ($db->query('SELECT id, admin_id, admin_email, action, entity, entity_id, before_json, after_json, ip, created_at FROM admin_audit ORDER BY id ASC')->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $payload = implode('|', [
                $prev,
                (string)$r['created_at'],
                (string)(int)$r['admin_id'],
                (string)$r['admin_email'],
                (string)$r['action'],
                (string)$r['entity'],
                (string)(int)$r['entity_id'],
                (string)$r['before_json'],
                (string)$r['after_json'],
                (string)$r['ip'],
            ]);
            $rowHash = hash('sha256', $payload);
            $upd->execute([$prev, $rowHash, (int)$r['id']]);
            $prev = $rowHash;
        }
    }
    // Append-only koruma: denetim kaydı güncellenemez/silinemez.
    $db->exec("CREATE TRIGGER IF NOT EXISTS trg_admin_audit_no_update BEFORE UPDATE ON admin_audit BEGIN SELECT RAISE(ABORT, 'admin_audit append-only'); END");
    $db->exec("CREATE TRIGGER IF NOT EXISTS trg_admin_audit_no_delete BEFORE DELETE ON admin_audit BEGIN SELECT RAISE(ABORT, 'admin_audit append-only'); END");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_admin_sessions_expiry ON admin_sessions(absolute_expires_at)');

    $db->exec("CREATE TABLE IF NOT EXISTS support_tickets (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL,
        subject TEXT NOT NULL,
        status TEXT NOT NULL DEFAULT 'open',
        priority TEXT NOT NULL DEFAULT 'normal',
        assigned_admin_id INTEGER,
        created_at TEXT NOT NULL DEFAULT (datetime('now')),
        updated_at TEXT NOT NULL DEFAULT (datetime('now')),
        first_response_at TEXT,
        closed_at TEXT,
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    )");
    $db->exec("CREATE TABLE IF NOT EXISTS support_messages (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        ticket_id INTEGER NOT NULL,
        author_type TEXT NOT NULL DEFAULT 'user',
        author_id INTEGER NOT NULL DEFAULT 0,
        body TEXT NOT NULL,
        created_at TEXT NOT NULL DEFAULT (datetime('now')),
        FOREIGN KEY (ticket_id) REFERENCES support_tickets(id) ON DELETE CASCADE
    )");
    $db->exec("CREATE TABLE IF NOT EXISTS announcements (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        title TEXT NOT NULL,
        body TEXT NOT NULL,
        audience TEXT NOT NULL DEFAULT 'all',
        is_published INTEGER NOT NULL DEFAULT 0,
        published_at TEXT,
        created_at TEXT NOT NULL DEFAULT (datetime('now'))
    )");
    $db->exec("CREATE TABLE IF NOT EXISTS help_articles (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        slug TEXT NOT NULL UNIQUE,
        title TEXT NOT NULL,
        body TEXT NOT NULL,
        category TEXT NOT NULL DEFAULT 'genel',
        is_published INTEGER NOT NULL DEFAULT 1,
        sort_order INTEGER NOT NULL DEFAULT 0,
        created_at TEXT NOT NULL DEFAULT (datetime('now'))
    )");
    $db->exec("CREATE TABLE IF NOT EXISTS legal_versions (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        kind TEXT NOT NULL,
        version TEXT NOT NULL,
        body TEXT NOT NULL,
        published_at TEXT NOT NULL DEFAULT (datetime('now')),
        is_current INTEGER NOT NULL DEFAULT 0,
        UNIQUE (kind, version)
    )");

    /* ---- Aşama 3: açık rıza kayıtları, hukuki sürüm denetimi, pazarlama izni ---- */
    $colExists = static function (PDO $db, string $table, string $col): bool {
        foreach ($db->query("PRAGMA table_info({$table})") as $ci) {
            if ((string)$ci['name'] === $col) return true;
        }
        return false;
    };
    if (!$colExists($db, 'legal_versions', 'reviewed')) {
        $db->exec('ALTER TABLE legal_versions ADD COLUMN reviewed INTEGER NOT NULL DEFAULT 0');
    }
    if (!$colExists($db, 'users', 'marketing_consent')) {
        $db->exec('ALTER TABLE users ADD COLUMN marketing_consent INTEGER NOT NULL DEFAULT 0');
    }
    $db->exec("CREATE TABLE IF NOT EXISTS consents (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL,
        kind TEXT NOT NULL,
        version TEXT NOT NULL,
        source TEXT NOT NULL DEFAULT 'register',
        ip TEXT NOT NULL DEFAULT '',
        created_at TEXT NOT NULL DEFAULT (datetime('now')),
        UNIQUE (user_id, kind, version),
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    )");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_consents_user ON consents(user_id, kind)');
    /* Ödeme oturumuna kabul kaydı: görülen Ön Bilgilendirme içeriği + kabul edilen sözleşme sürümleri. */
    $ckCols = array_column($db->query('PRAGMA table_info(payment_checkouts)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    if (!in_array('pre_billing_json', $ckCols, true)) {
        $db->exec('ALTER TABLE payment_checkouts ADD COLUMN pre_billing_json TEXT');
    }
    if (!in_array('consent_versions_json', $ckCols, true)) {
        $db->exec('ALTER TABLE payment_checkouts ADD COLUMN consent_versions_json TEXT');
    }
    /* Onay ekranı kaydı: gösterilen tutar/paket/mağaza/sürümler sunucuda saklanır; confirm bu kayıtla eşleşir. */
    $db->exec("CREATE TABLE IF NOT EXISTS checkout_confirmations (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL,
        token TEXT NOT NULL UNIQUE,
        plan_id INTEGER NOT NULL,
        integration_id INTEGER NOT NULL,
        period TEXT NOT NULL,
        amount REAL NOT NULL,
        coupon TEXT NOT NULL DEFAULT '',
        pre_billing_json TEXT NOT NULL DEFAULT '{}',
        consent_versions_json TEXT NOT NULL DEFAULT '{}',
        expires_at INTEGER NOT NULL,
        created_at TEXT NOT NULL DEFAULT (datetime('now')),
        consumed_at TEXT,
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    )");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_checkout_confirm_user ON checkout_confirmations(user_id, token)');
    $db->exec("CREATE TABLE IF NOT EXISTS beta_invites (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        email TEXT NOT NULL UNIQUE,
        invited_by TEXT NOT NULL DEFAULT '',
        created_at TEXT NOT NULL DEFAULT (datetime('now'))
    )");

    /* Hukuki metinler: uzman onayı bekleyen TASLAK sürümler (reviewed=0). */
    $legalSeeds = [
        'privacy' => ['2026-12-draft', <<<'LEGALTXT'
Covisca hizmetini Ümit Aslan işletir. Hesap oluşturduğunuzda ve hizmeti kullandığınızda hesabınızın kurulması, bağlı mağazanızın raporlarının hazırlanması, abonelik işlemleri, destek ve güvenlik için gerekli bilgiler işlenir.

Bağladığınız mağazanın sipariş, satış, iade, gider ve ürün bilgileri raporlama için kullanılır. Yalnızca yönetmeye ve bağlamaya yetkili olduğunuz mağazaları ekleyin. Destek başvurularına konu ile ilgisiz müşteri bilgilerini veya mağaza bağlantı anahtarlarını eklemeyin.

Kartlı ödeme işlemleri ödeme sağlayıcısının formunda gerçekleştirilir. Covisca, ödeme durumunu, işlem referansını ve aboneliğin dönem bilgilerini yönetir. Destek taleplerinde kart numarası, kart güvenlik kodu veya hesabınızın şifresini paylaşmayın.

Hesap ve kişisel veri işlemlerine ilişkin taleplerinizi info@covisca.com adresine iletebilirsiniz. Kişisel verilerin işlenme amaçları, hukuki sebepleri ve başvuru hakları covisca.com/hukuki/kvkk adresinde açıklanır.
LEGALTXT],
        'kvkk' => ['2026-12-draft', <<<'LEGALTXT'
Veri sorumlusu Ümit Aslan'dır. Başvuru adresi Kavakpınar Mahallesi, Burak Sokak, No: 24, İç Kapı No: 3, Pendik/İstanbul'dur. İletişim adresi info@covisca.com'dur.

Kişisel veriler kayıt ve hesap formları, destek yazışmaları, işlem ve güvenlik kayıtları, yetkilendirilen mağaza entegrasyonu ve ödeme sağlayıcısının işlem bildirimleri üzerinden elektronik ortamda toplanır.

Hesap ve iletişim bilgileri, abonelik ve işlem kayıtları ile hizmet için gerekli entegrasyon verileri, hesabın açılması, hizmetin sunulması ve taleplerin yanıtlanması için işlenir. Kişisel verileri sözleşmenin tarafına ait olan bu işlemlerde Kanun'un 5/2-c maddesindeki sözleşmenin kurulması veya ifası için gerekli olma şartına dayanılır. Bir işletmeyi temsilen iletişim kuran kişilerin iş iletişim bilgileri, hizmet ilişkisinin yürütülmesi için 5/2-f kapsamında ve temel hak ve özgürlüklerine zarar vermemek kaydıyla işlenir.

Fatura ve işlem verileri, mali kayıtların tutulması ve yetkili mercilere yapılması gereken bildirimler için 5/2-ç kapsamında işlenir. IP, oturum ve işlem günlükleri, erişim güvenliği, yetkisiz kullanımın önlenmesi ve sistem hatalarının incelenmesi için 5/2-f kapsamında işlenir. Bir hakkın kurulması, kullanılması veya korunması için gereken kayıtlar 5/2-e kapsamında işlenir. Ayrı pazarlama izni verdiğinizde iletişim bilgileriniz tanıtım iletileri amacıyla 5/1 uyarınca açık rızanıza dayanılarak işlenir. Pazarlama tercihinizi hesabınızdan değiştirebilir veya ilgili iletinin ret kanalını kullanabilirsiniz.

Ödeme işleminin kurulması ve sonuçlandırılması için gerekli müşteri, iletişim, fatura ve işlem bilgileri ödeme sağlayıcısı iyzico'ya iletilir. Barındırma ve e-posta hizmet sağlayıcıları, hizmetin sunulması ve işlem bildirimlerinin iletilmesi için gerekli verileri alabilir. Mali kayıtların yürütülmesi için gerekli bilgiler hizmet alınan mali müşavire ve hukuken zorunlu hallerde yetkili kamu kurumlarına aktarılabilir.

Veriler, işleme amacı ve geçerli yasal süreler boyunca tutulur. İşleme şartı sona erdiğinde ve başka saklama yükümlülüğü bulunmadığında silinir, yok edilir veya anonimleştirilir.

Kanun'un 11. maddesi uyarınca kişisel verilerinizin işlenip işlenmediğini öğrenebilir, işlenmişse bilgi alabilir, işleme amacını ve amaca uygun kullanımı öğrenebilir, yurt içi veya yurt dışındaki alıcıları öğrenebilirsiniz. Eksik veya yanlış verilerin düzeltilmesini, Kanun'daki şartlar oluştuğunda silinmesini veya yok edilmesini ve bu işlemlerin aktarılan üçüncü kişilere bildirilmesini talep edebilirsiniz. Yalnızca otomatik analiz sonucunda aleyhinize çıkan sonuca itiraz edebilir, hukuka aykırı işleme nedeniyle doğan zararınızın giderilmesini isteyebilirsiniz.

Kimliğinizi doğrulayan bilgileri ve talebinizi işyeri adresine yazılı olarak veya mevzuata uygun elektronik yöntemle iletebilirsiniz. Daha önce bize bildirdiğiniz ve sistemimizde kayıtlı olan e-posta adresinizden info@covisca.com adresine de başvurabilirsiniz.
LEGALTXT],
        'cookie' => ['2026-12-draft', <<<'LEGALTXT'
Covisca, oturumu başlatmak ve sürdürmek, oturum güvenliğini sağlamak ve form işlemlerini korumak için birinci taraf oturum çerezi kullanır. Bu çerez, tarayıcı ile sunucudaki oturumu eşleştiren bir tanımlayıcı taşır. Çıkış yaptığınızda oturum sonlandırılır. Tarayıcının oturum geri yükleme ayarları çerezin tarayıcıdaki saklanmasını etkileyebilir.

Hesap ve giriş işlevi için zorunlu oturum çerezi, hizmetin sunulması amacıyla kullanılır. Tarayıcınızdan çerezleri silebilir veya engelleyebilirsiniz. Oturum çerezi engellenirse giriş ve hesap işlemleri çalışmayabilir. Ödeme sağlayıcısının kendi hizmetindeki çerezler için ilgili sağlayıcının politikası geçerlidir.
LEGALTXT],
        'terms' => ['2026-12-draft', <<<'LEGALTXT'
Covisca, bağlı e-ticaret mağazasının verilerini izlemek ve operasyonel kârlılık hesapları hazırlamak üzere sunulur. Raporlar pazaryeri verileri, seçilen tarih aralığı ve kullanıcının girdiği maliyetler esas alınarak hazırlanır. Muhasebe ve vergi beyanı hazırlarken resmi belgelerinizi ve mali kayıtlarınızı esas alın.

Hesap ve mağaza bağlantıları için doğru bilgi sağlayın. Kendi mağazanızı veya yönetme yetkiniz bulunan mağazaları bağlayın. Hesap giriş bilgileriniz ile API anahtarlarınızı güvenli tutun ve yetkisiz erişimden şüphelendiğinizde bize bildirin.

Hizmetin çalışmasını engelleyen işlemler, yetkisiz erişim ve diğer kullanıcıların verilerine erişim girişimleri yasaktır. Güvenlik ihlali veya hukuki gereklilik halinde erişim, gerekli kapsam ve süreyle sınırlandırılabilir. Bildirim yapılması mümkünse kullanıcıya gerekçe ve destek kanalı iletilir. Kullanıcının kanundan doğan hakları saklıdır.
LEGALTXT],
        'subscription' => ['2026-12-draft', <<<'LEGALTXT'
Abonelik, ilgili mağaza için seçilen paketin özelliklerine ödeme ekranında gösterilen süre boyunca erişim sağlar. Her abonelik tek mağazaya bağlıdır. Paket, ödeme dönemi, vergiler dahil toplam bedel, indirimler ve varsa yenileme şartları sipariş onayından önce gösterilir.

Uygun mağazalarda yedi günlük ücretsiz deneme, panelden başlatılabilir. Deneme için kart bilgisi alınmaz ve sürenin sonunda kendiliğinden ücret tahsil edilmez. Ücretli hizmete geçmek için bir paket seçip ödeme işlemini ayrıca onaylamanız gerekir. Denemede erişilebilen özellikler panelde gösterilir.

Ücretli erişim ödeme doğrulandıktan sonra etkinleşir. Otomatik yenileme varsa yenileme dönemi, bedeli veya bedelin belirlenme biçimi ve iptal seçeneği önceden açıklanır. Belirli süreli tüketici aboneliği için uygun yenileme onayı olmadan süre uzatılmaz.

Abonelik ekranından veya yazılı olarak destek adresinden iptal talep edebilirsiniz. Yenilemenin kapatılması halinde erişim, kural olarak ödenmiş dönemin sonuna kadar sürer. Erken fesih, cayma ve iade konusunda emredici hükümler saklıdır. İptal ve iade ayrıntıları covisca.com/hukuki/refund adresindedir.
LEGALTXT],
        'distance_sales' => ['2026-12-draft', <<<'LEGALTXT'
1. Taraflar. Hizmet sağlayıcı Ümit Aslan'dır. İş yeri adresi Kavakpınar Mahallesi, Burak Sokak, No: 24, İç Kapı No: 3, Pendik/İstanbul'dur. İletişim bilgileri covisca.com/iletisim adresindedir. Müşteri, sipariş özetinde bilgileri yer alan gerçek veya tüzel kişidir.

2. Konu. Sözleşme, Covisca üzerinden seçilen yazılım paketine bir mağaza için uzaktan erişim sağlanmasını düzenler. Siparişe özel paket adı, özellikleri, dönem, toplam bedel, ödeme biçimi ve yenileme bilgileri Ön Bilgilendirme Formu ve sipariş özetinde gösterilir. Bu belgeler sözleşmenin parçasıdır.

3. Kuruluş ve ifa. Müşteri, ön bilgilendirme ve sözleşmeyi inceleyip ödeme yükümlülüğü doğuran siparişi onayladığında sözleşme kurulur. Ödeme doğrulandıktan sonra paket ilgili hesap ve mağaza için etkinleşir. Covisca fiziksel gönderim yapmaz. Müşteriye sözleşme ve sipariş bilgilerini saklayabileceği bir kopya sunulur.

4. Cayma, iptal ve iade. Tüketici işlemlerinde müşteri, uygulanabilir bir yasal istisna bulunmadığında sözleşmenin kurulduğu günden itibaren 14 gün içinde gerekçe göstermeden cayabilir. Cayma bildirimi info@covisca.com adresine veya sağlayıcının işyeri adresine yazılı olarak iletilebilir. Geçerli caymada, tahsil edilen bedel bildirimin ulaşmasından itibaren 14 gün içinde, masraf yüklenmeden ve ödeme aracına uygun biçimde iade edilir. Hizmetin cayma süresi dolmadan başlamasına ilişkin yasal istisnanın uygulanacağı durum ve sonuçları, ödeme öncesi uygun biçimde açıklanır ve gerekli onay alınır. Ticari veya mesleki amaçlı alımlarda sözleşmesel iptal ve iade koşulları ile uygulanabilir genel hükümler esas alınır.

5. Uyuşmazlık. Şikâyet ve ödeme itirazları destek adresine iletilebilir. Tüketici, görev ve parasal sınır kurallarına göre yetkili tüketici hakem heyetine veya gerektiğinde dava şartı arabuluculuk sonrası tüketici mahkemesine başvurabilir. Diğer uyuşmazlıklarda genel görev ve yetki kuralları uygulanır.
LEGALTXT],
        'digital_delivery' => ['2026-12-draft', <<<'LEGALTXT'
Ödeme işlemi doğrulandıktan sonra seçtiğiniz paket, siparişte belirtilen mağaza için Covisca hesabınızda etkinleştirilir. Hizmet internet bağlantısı ve güncel bir tarayıcıyla kullanılır. Mağaza raporlarının çalışması için geçerli mağaza bağlantısı ve gerekli erişim yetkileri gerekir.

Ödeme başarılı olduğu halde paketiniz açılmadıysa kayıtlı e-posta adresinizi ve ödeme referansınızı info@covisca.com adresine gönderin. Erişim sorunu incelenir. Paketin süresi ve durumu Abonelik ekranından takip edilebilir.
LEGALTXT],
        'refund' => ['2026-12-draft', <<<'LEGALTXT'
Ücretli aboneliğin yenilemesini Abonelik ekranından veya info@covisca.com adresine yazarak durdurabilirsiniz. Yenilemenin durdurulması, kural olarak ödenmiş dönemin sonunda geçerli olur. Kanundan doğan erken fesih, cayma veya iade hakları saklıdır.

Yasal cayma hakkınız varsa sözleşmenin kurulduğu günden itibaren 14 gün içinde gerekçesiz cayma bildiriminde bulunabilirsiniz. Başvuruda adınızı, kayıtlı e-posta adresinizi ve varsa sipariş referansınızı belirtin. Örnek bildirim: “Covisca aboneliğim için cayma hakkımı kullanıyorum. Sipariş referansım […]. Ad soyad […]. Bildirim tarihi […].”

Erişim sağlanmadığında, mükerrer ya da hatalı tahsilat olduğunda veya ücretin iadesini gerektiren başka bir durum bulunduğunda destek kanalına başvurabilirsiniz. Haklı iade talebi ödeme aracına uygun şekilde işleme alınır. Geçerli tüketici caymasında iade, bildirimin alınmasından itibaren 14 gün içinde masrafsız yapılır. Tam iadesi tamamlanan abonelikte ilgili paket erişimi sona erer. Kısmi iade tek başına erişimi sonlandırmaz.
LEGALTXT],
    ];

    foreach ($legalSeeds as $kind => [$version, $body]) {
        $st = $db->prepare('SELECT id, body, reviewed FROM legal_versions WHERE kind = ? AND version = ? LIMIT 1');
        $st->execute([$kind, $version]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            $db->prepare('INSERT INTO legal_versions (kind, version, body, published_at, is_current, reviewed)
                          VALUES (?, ?, ?, ?, 1, 0)')
                ->execute([$kind, $version, $body, gmdate('Y-m-d H:i:s')]);
        } elseif ((int)$row['reviewed'] === 0 && (string)$row['body'] !== $body) {
            // Uzman onaylı metne dokunulmaz; taslak sürüm en güncel taslakla yenilenir.
            $db->prepare('UPDATE legal_versions SET body = ? WHERE id = ?')->execute([$body, (int)$row['id']]);
        }
    }

    /* Yardım merkezi başlangıç içerikleri (admin panelinden düzenlenebilir). */
    if ((int)$db->query('SELECT COUNT(*) FROM help_articles')->fetchColumn() === 0) {
        $helpSeeds = [
            ['trendyol-api-nasil-alinir', 'Trendyol API bilgileri nasıl alınır?', 'baglanti',
             "1) Trendyol Satıcı Paneline (partner.trendyol.com) giriş yapın.\n"
             . "2) Ayarlar → Entegrasyon (API) bölümüne gidin.\n"
             . "3) API Key ve API Secret değerlerinizi kopyalayın. Secret yalnızca bir kez gösterilir.\n"
             . "4) Covisca → Entegrasyon sayfasına mağaza bilgilerinizle birlikte bu iki değeri girin.\n"
             . "Not: API erişimi için Trendyol hesabınızın aktif satıcı olması gerekir. Sorun yaşıyorsanız "
             . "Trendyol satıcı desteğine başvurun."],
            ['ilk-senkronizasyon', 'İlk senkronizasyon nasıl çalışır?', 'baglanti',
             "Mağaza bağlandıktan sonra Covisca son siparişleri Trendyol'dan çeker. İlk senkronizasyon "
             . "sipariş sayınıza göre birkaç dakika sürebilir. İlerleme panelin Kurulum ve Entegrasyon "
             . "ekranlarında gerçek verilerle gösterilir. Senkronizasyon başarısız olursa ekranda net "
             . "çözüm önerileri sunulur (API yetkisi, hız sınırı, bağlantı)."],
            ['maliyet-tanima', 'Ürün maliyetleri nasıl tanımlanır?', 'urunler',
             "Kârlılık hesabı için ürün başına alış maliyeti (KDV'siz) tanımlanmalıdır. Ürünler ekranında "
             . "satır düzenlemesi ya da Excel şablonuyla toplu yükleme yapabilirsiniz. Maliyeti tanımlanmamış "
             . "siparişler raporlarda 'maliyeti eksik' olarak işaretlenir ve kâr hesabına dahil edilmez."],
        ];
        foreach ($helpSeeds as [$slug, $title, $category, $body]) {
            $db->prepare('INSERT INTO help_articles (slug, title, body, category, is_published, sort_order, created_at)
                          VALUES (?, ?, ?, ?, 1, 0, ?)')
                ->execute([$slug, $title, $body, $category, gmdate('Y-m-d H:i:s')]);
        }
    }

    $db->exec("CREATE TABLE IF NOT EXISTS system_settings (
        key TEXT PRIMARY KEY,
        value TEXT NOT NULL DEFAULT '',
        updated_at TEXT NOT NULL DEFAULT (datetime('now'))
    )");
    /* Şirket bilgileri (iyzico İletişim gereksinimi). KEP/statü/sicil TEYİT BEKLİYOR: boş bırakılır. */
    $companySeed = [
        'company_title' => 'Ümit Aslan',
        'company_address' => 'Kavakpınar Mahallesi, Burak Sokak, No: 24, İç Kapı No: 3, Pendik/İstanbul',
        'company_tax_office' => 'Pendik',
        'company_phone' => '0544 914 76 47',
        'support_email' => 'info@covisca.com',
    ];
    foreach ($companySeed as $k => $v) {
        $cur = (string)$db->query("SELECT value FROM system_settings WHERE key = " . $db->quote($k))->fetchColumn();
        if (trim($cur) === '') {
            $db->prepare("INSERT OR REPLACE INTO system_settings (key, value, updated_at) VALUES (?, ?, ?)")
                ->execute([$k, $v, gmdate('Y-m-d H:i:s')]);
        }
    }

    /* Yayın modu varsayılanı: PRE_LAUNCH (iyzico incelemesi / kontrollü kabul). */
    $db->prepare("INSERT OR IGNORE INTO system_settings (key, value, updated_at) VALUES ('launch_mode', 'PRE_LAUNCH', ?)")
        ->execute([gmdate('Y-m-d H:i:s')]);
    /* Otomatik yenileme: sandbox'ta "panelden iptal → sonraki tahsilat durur" provası DOĞRULANMADAN kapalı kalır. */
    $db->prepare("INSERT OR IGNORE INTO system_settings (key, value, updated_at) VALUES ('auto_renewal', '0', ?)")
        ->execute([gmdate('Y-m-d H:i:s')]);
    $db->prepare("INSERT OR IGNORE INTO system_settings (key, value, updated_at) VALUES ('iyzico_sandbox_verified', '0', ?)")
        ->execute([gmdate('Y-m-d H:i:s')]);
    $db->exec("CREATE TABLE IF NOT EXISTS expenses (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        category TEXT NOT NULL,
        vendor TEXT NOT NULL DEFAULT '',
        amount REAL NOT NULL,
        currency TEXT NOT NULL DEFAULT 'TRY',
        expense_date TEXT NOT NULL,
        note TEXT NOT NULL DEFAULT '',
        created_by TEXT NOT NULL DEFAULT '',
        created_at TEXT NOT NULL DEFAULT (datetime('now'))
    )");
    $db->exec("CREATE TABLE IF NOT EXISTS provider_fees (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        payment_id INTEGER NOT NULL UNIQUE,
        fee REAL NOT NULL DEFAULT 0,
        currency TEXT NOT NULL DEFAULT 'TRY',
        note TEXT NOT NULL DEFAULT '',
        recorded_at TEXT NOT NULL DEFAULT (datetime('now')),
        FOREIGN KEY (payment_id) REFERENCES payments(id) ON DELETE CASCADE
    )");
    $db->exec("CREATE TABLE IF NOT EXISTS cron_heartbeats (
        name TEXT PRIMARY KEY,
        last_run_at TEXT,
        last_status TEXT NOT NULL DEFAULT '',
        meta TEXT NOT NULL DEFAULT '{}'
    )");
    $db->exec("CREATE TABLE IF NOT EXISTS deploy_history (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        version TEXT NOT NULL,
        note TEXT NOT NULL DEFAULT '',
        deployed_at TEXT NOT NULL DEFAULT (datetime('now')),
        deployed_by TEXT NOT NULL DEFAULT ''
    )");
    $db->exec("CREATE TABLE IF NOT EXISTS account_deletions (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL,
        requested_by TEXT NOT NULL DEFAULT '',
        reason TEXT NOT NULL DEFAULT '',
        scheduled_at TEXT NOT NULL,
        purged_at TEXT,
        created_at TEXT NOT NULL DEFAULT (datetime('now'))
    )");
    $db->exec("CREATE TABLE IF NOT EXISTS referrals (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        referrer_user_id INTEGER NOT NULL,
        code TEXT NOT NULL UNIQUE,
        referee_user_id INTEGER,
        reward_amount REAL NOT NULL DEFAULT 0,
        status TEXT NOT NULL DEFAULT 'pending',
        created_at TEXT NOT NULL DEFAULT (datetime('now'))
    )");

    // İptal nedeni (churn analizi).
    $subCols2 = array_column($db->query('PRAGMA table_info(subscriptions)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    if (!in_array('cancel_reason', $subCols2, true)) {
        $db->exec("ALTER TABLE subscriptions ADD COLUMN cancel_reason TEXT");
    }

    // Varsayılan sistem ayarları.
    $defaults = [
        'site_name' => 'covisca',
        'support_email' => 'info@covisca.com',
        'maintenance_mode' => '0',
        'maintenance_message' => 'Kısa bir bakım çalışması yapıyoruz. Lütfen birkaç dakika sonra tekrar deneyin.',
        'marketing_consent_default' => '0',
        'app_version' => '1.0.0',
    ];
    $insSetting = $db->prepare('INSERT OR IGNORE INTO system_settings (key, value, updated_at) VALUES (?, ?, datetime(\'now\'))');
    foreach ($defaults as $k => $v) $insSetting->execute([$k, $v]);

    // Rol → izin tohumları (yalnız tablo boşsa).
    if ((int)$db->query('SELECT COUNT(*) FROM admin_role_permissions')->fetchColumn() === 0) {
        $perms = [
            'super_admin' => ['*'],
            'tech_support' => ['dashboard.view', 'integrations.view', 'integrations.sync', 'system.view', 'system.manage',
                               'email.view', 'email.manage', 'support.view', 'support.manage', 'audit.view'],
            'customer_support' => ['dashboard.view', 'customers.view', 'customers.manage', 'crm.view',
                                   'support.view', 'support.manage', 'email.view'],
            'sales' => ['dashboard.view', 'customers.view', 'plans.view', 'coupons.view', 'coupons.manage',
                        'crm.view', 'finance.view', 'support.view'],
        ];
        $ins = $db->prepare('INSERT INTO admin_role_permissions (role, perm) VALUES (?, ?)');
        foreach ($perms as $role => $list) foreach ($list as $p) $ins->execute([$role, $p]);
    }

    // Pazarlama izni (duyuru e-postaları yalnız izinli kullanıcılara).
    $userCols2 = array_column($db->query('PRAGMA table_info(users)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    if (!in_array('marketing_consent', $userCols2, true)) {
        $db->exec('ALTER TABLE users ADD COLUMN marketing_consent INTEGER NOT NULL DEFAULT 0');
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

    // Tek seferlik: bu sürümden önceki mağazalar mevcut müşteri sayılır (erişim kesilmez).
    if ($db->query("SELECT value FROM schema_meta WHERE key = 'subscription_legacy_backfill'")->fetchColumn() === false) {
        $legacyId = (int)($db->query("SELECT id FROM plans WHERE code = 'legacy' LIMIT 1")->fetchColumn() ?: 0);
        if ($legacyId > 0) {
            $missing = $db->query(
                "SELECT i.id, i.user_id, i.marketplace, i.seller_id FROM integrations i
                 LEFT JOIN subscriptions s ON s.integration_id = i.id WHERE s.id IS NULL"
            )->fetchAll(PDO::FETCH_ASSOC);
            $now = gmdate('Y-m-d H:i:s');
            $end = gmdate('Y-m-d H:i:s', time() + 3650 * 86400);
            $insSub = $db->prepare(
                "INSERT INTO subscriptions (user_id, integration_id, plan_id, status, provider,
                        current_period_start, current_period_end, created_at, updated_at)
                 VALUES (?, ?, ?, 'active', 'legacy', ?, ?, ?, ?)"
            );
            $insEv = $db->prepare(
                "INSERT INTO subscription_events (subscription_id, from_status, to_status, reason, meta, created_at)
                 VALUES (?, 'none', 'active', 'mevcut müşteri (geçiş)', '{}', ?)"
            );
            $insTrial = $db->prepare(
                'INSERT OR IGNORE INTO store_trials (marketplace, seller_id, user_id, first_trial_at) VALUES (?, ?, ?, ?)'
            );
            foreach ($missing as $m) {
                $insSub->execute([(int)$m['user_id'], (int)$m['id'], $legacyId, $now, $end, $now, $now]);
                $sid = (int)$db->lastInsertId();
                $insEv->execute([$sid, $now]);
                $insTrial->execute([(string)$m['marketplace'], trim((string)$m['seller_id']), (int)$m['user_id'], $now]);
            }
        }
        $db->exec("INSERT INTO schema_meta (key, value) VALUES ('subscription_legacy_backfill', datetime('now'))");
    }

    // Tek seferlik: deneme planında mağaza sayısı sınırsız (suistimal mağaza başına engellenir).
    if ($db->query("SELECT value FROM schema_meta WHERE key = 'sub_trial_slots'")->fetchColumn() === false) {
        $trialPlanId = (int)($db->query("SELECT id FROM plans WHERE code = 'trial' LIMIT 1")->fetchColumn() ?: 0);
        if ($trialPlanId > 0) {
            $db->prepare("UPDATE plan_limits SET limit_value = -1 WHERE plan_id = ? AND limit_key = 'max_stores'")
                ->execute([$trialPlanId]);
        }
        $db->exec("INSERT INTO schema_meta (key, value) VALUES ('sub_trial_slots', datetime('now'))");
    }

    // Hata izleme tablosu (aynı hata tekrarları hits ile birleştirilir).
    $db->exec("CREATE TABLE IF NOT EXISTS error_events (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        first_seen TEXT NOT NULL,
        last_seen TEXT NOT NULL,
        level TEXT NOT NULL,
        message_hash TEXT NOT NULL UNIQUE,
        message TEXT NOT NULL,
        file TEXT NOT NULL DEFAULT '',
        line INTEGER NOT NULL DEFAULT 0,
        url TEXT NOT NULL DEFAULT '',
        user_id INTEGER NOT NULL DEFAULT 0,
        hits INTEGER NOT NULL DEFAULT 1
    )");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_error_events_seen ON error_events(last_seen)');

    // Tek seferlik: deneme süresince TÜM özellikler açık (deneme = ürünü tam görmek; api.access dahil).
    if ($db->query("SELECT value FROM schema_meta WHERE key = 'trial_features_full'")->fetchColumn() === false) {
        $trialPlanId = (int)($db->query("SELECT id FROM plans WHERE code = 'trial' LIMIT 1")->fetchColumn() ?: 0);
        if ($trialPlanId > 0) {
            $allFeatures = ['dashboard', 'orders', 'products', 'reports.basic', 'reports.advanced',
                'reports.penalty_detail', 'export.excel', 'promo.tools', 'api.access'];
            $upFeat = $db->prepare(
                "INSERT INTO plan_features (plan_id, feature_key, enabled) VALUES (?, ?, 1)
                 ON CONFLICT(plan_id, feature_key) DO UPDATE SET enabled = 1"
            );
            foreach ($allFeatures as $fk) {
                $upFeat->execute([$trialPlanId, $fk]);
            }
        }
        $db->exec("INSERT INTO schema_meta (key, value) VALUES ('trial_features_full', datetime('now'))");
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

/** Cron çalışma kaydı (admin sistem merkezi). */
function cron_heartbeat(PDO $db, string $name, string $status = 'ok', array $meta = []): void {
    try {
        $db->prepare(
            "INSERT INTO cron_heartbeats (name, last_run_at, last_status, meta) VALUES (?, ?, ?, ?)
             ON CONFLICT(name) DO UPDATE SET last_run_at = excluded.last_run_at,
               last_status = excluded.last_status, meta = excluded.meta"
        )->execute([$name, gmdate('Y-m-d H:i:s'), $status, json_encode($meta, JSON_UNESCAPED_UNICODE)]);
    } catch (Throwable $e) {
        // şema henüz hazır değilse yok say
    }
}
