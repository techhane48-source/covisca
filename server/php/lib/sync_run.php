<?php
declare(strict_types=1);

/*
 * covisca — Trendyol senkron çekirdeği (yeniden kullanılabilir).
 * sync.php (cron) ve live-test.php ikisi de bunu çağırır.
 */

require_once __DIR__ . '/cargo.php';
require_once __DIR__ . '/order.php';
require_once __DIR__ . '/map.php';
require_once __DIR__ . '/sync.php';
require_once __DIR__ . '/trendyol.php';
require_once __DIR__ . '/finance.php';
require_once __DIR__ . '/settlements.php';
require_once __DIR__ . '/products.php';
require_once __DIR__ . '/settings.php';
require_once __DIR__ . '/tariff.php';
require_once __DIR__ . '/resilience.php';

/*
 * Sipariş çekme pencereleri. Trendyol getShipmentPackages:
 *  - Tarih filtresiz → yalnızca son ~1 hafta döner (tarih kaybı).
 *  - startDate/endDate milisaniye alır; tek pencerede en çok ~2 hafta izin verilir.
 *  - Bu pencereleme ile ~3 aylık (mağazanın tüm geçmişi) siparişe inilir.
 */
// Trendyol startDate/endDate filtresi yaklaşık 11 günden uzun aralıklarda sessizce
// kayıt düşürüyor (ölçüldü: 13 gün → 686 paket, 10 gün → 731 paket). 7 gün güvenli.
const COVISCA_ORDER_WINDOW_DAYS = 7;   // pencere genişliği (gün)
const COVISCA_ORDER_WINDOWS = 14;      // 14 × 7 = 98 gün geriye gider

/**
 * @param array{seller_id:string, api_key:string, api_secret:string} $creds
/**
 * Kilitli senkron: aynı mağazanın eşzamanlı senkronizasyonunu engeller (DB kilidi).
 * Cron ve manuel çağrılar BUNU kullanmalı; testlerde enjekte edilmiş $get ile doğrudan
 * sync_trendyol çağrılabilir (kilit yok).
 */
function sync_trendyol_locked(PDO $db, int $userId, array $creds, int $integrationId, ?callable $get = null, array $opts = []): array {
    resilience_migrate($db);
    $lock = sync_lock_acquire($db, $integrationId, 'sync');
    if (!$lock['ok']) {
        return ['ok' => false, 'products' => 0, 'orders' => 0, 'mode' => 'locked',
                'busy' => true, 'error' => (string)$lock['error']];
    }
    try {
        $r = sync_trendyol($db, $userId, $creds, $integrationId, $get, $opts);
        if (empty($r['ok'])) {
            // Başarısız iş dead-letter kuyruğuna girer (exponential backoff ile yeniden deneme).
            job_enqueue($db, 'sync', ['integration_id' => $integrationId], 'integration:' . $integrationId);
        }
        return $r;
    } finally {
        sync_lock_release($db, $integrationId, (string)$lock['token']);
    }
}

/** @param callable|null $get  (base, sellerId, apiKey, apiSecret, path, query) => array{ok,http,body,error}
 *        enjekte edilirse canlı API olmadan sahte yanıtla uçtan uca test edilir.
 * @param array{products?:bool, windows?:int, invoices?:bool} $opts
 *        products=false → ürün kataloğunu atla (artımlı/saatlik mod).
 *        windows=N → yalnız son N adet 7 günlük pencereyi çek (1 = son 7 gün).
 *        invoices=false → kargo faturası mutabakatını atla (artımlı mod).
 * @return array{ok:bool, products:int, orders:int, mode:string}
 */
function sync_trendyol(PDO $db, int $userId, array $creds, int $integrationId, ?callable $get = null, array $opts = []): array {
    $sellerId = $creds['seller_id'];
    $apiKey = $creds['api_key'];
    $apiSecret = $creds['api_secret'];
    $base = TRENDYOL_BASE_PROD;

    $doProducts = array_key_exists('products', $opts) ? (bool)$opts['products'] : true;
    $windows = isset($opts['windows']) ? max(1, (int)$opts['windows']) : COVISCA_ORDER_WINDOWS;
    $doInvoices = array_key_exists('invoices', $opts) ? (bool)$opts['invoices'] : true;

    $getFn = $get ?? function (string $base, string $sellerId, string $apiKey, string $apiSecret, string $path, array $query) use ($db, $integrationId): array {
        // Canlı akış: hız kapısı + metrik + Retry-After'a saygılı backoff.
        return trendyol_get_throttled($db, $integrationId, $base, $sellerId, $apiKey, $apiSecret, $path, $query);
    };

    /* --- Ürünler (onaylı, sayfalı) — yalnız tam senkronda --- */
    $pu = ['upserted' => 0];
    if ($doProducts) {
        $productContent = [];
        $page = 0;
        while (true) {
            $r = $getFn($base, $sellerId, $apiKey, $apiSecret, trendyol_approved_products_path($sellerId), ['page' => $page, 'size' => 100]);
            if (!$r['ok']) {
                mark_error($db, $integrationId, $r['error'] !== '' ? $r['error'] : ('HTTP ' . $r['http']));
                return ['ok' => false, 'products' => 0, 'orders' => 0, 'mode' => 'full'];
            }
            $content = $r['body']['content'] ?? [];
            $productContent = array_merge($productContent, $content);
            $totalPages = (int)($r['body']['totalPages'] ?? 1);
            $page++;
            if (!$content || $page >= $totalPages || $page > 2000) break;
        }
        $productRows = map_approved_products(['content' => $productContent]);
        $pu = sync_upsert_catalog($db, $userId, 'trendyol', $productRows);
    }

    /* --- Siparişler (milisaniye pencereli: filtre 1 haftayla sınırlı, pencereyle ~3 aya iner) --- */
    // İlk pencerenin endDate'i geleceğe taşınır: Trendyol API shipDate ile filtreler — bugün
    // verilen siparişlerin kargo tarihi gelecekte olabilir; endDate=now onları kaçırmaktadır.
    // package_id + order_number ile tekil tutulur: pencereler arası kesişim/çakışmada aynı kayıt iki kez işlenmez.
    $seen = [];
    $now = time();
    for ($w = 0; $w < $windows; $w++) {
        $end = ($now - $w * COVISCA_ORDER_WINDOW_DAYS * 86400) * 1000;
        if ($w === 0) $end = ($now + 5 * 86400) * 1000;   // gelecekteki kargo tarihli siparişler için
        $start = ($now - ($w + 1) * COVISCA_ORDER_WINDOW_DAYS * 86400) * 1000;
        $page = 0;
        while (true) {
            $r = $getFn($base, $sellerId, $apiKey, $apiSecret, trendyol_orders_path($sellerId), [
                'page' => $page, 'size' => 200, 'startDate' => $start, 'endDate' => $end,
            ]);
            if (!$r['ok']) {
                mark_error($db, $integrationId, $r['error'] !== '' ? $r['error'] : ('HTTP ' . $r['http']));
                return ['ok' => false, 'products' => $pu['upserted'], 'orders' => 0];
            }
            $content = $r['body']['content'] ?? [];
            foreach ($content as $pkg) {
                $pid = (string)($pkg['id'] ?? $pkg['shipmentNumber'] ?? $pkg['orderNumber'] ?? '');
                $key = (string)($pkg['orderNumber'] ?? '') . '|' . $pid;
                if (!array_key_exists($key, $seen)) {
                    $seen[$key] = $pkg;
                }
            }
            $totalPages = (int)($r['body']['totalPages'] ?? 1);
            $page++;
            if (!$content || $page >= $totalPages || $page > 2000) break;
        }
    }
    $orders = map_shipment_orders(['content' => array_values($seen)]);
    $products = products_by_barcode($db, $userId, 'trendyol');
    // Sipariş tarihinde geçerli maliyet (melontik kuralı) için maliyet geçmişi.
    $costHistory = cost_history_by_barcode($db, $userId, 'trendyol');
    // Ekstra gider de sipariş anında dondurulur (melontik order.extra_cost).
    $extraHistory = extra_history_by_barcode($db, $userId, 'trendyol');
    // Satıcının kendi kargo anlaşması varsa desi tarifesi yerine o kullanılır (melontik kuralı).
    $cargoRates = cargo_rates_load($db, $userId, 'trendyol');

    // Bölünmüş siparişlerin ESKİ ANA paketleri daha önce yanlışlıkla sayılmış olabilir → sil.
    // (Alt paketler normal akışta upsert edilir; ana paket çift sayım kaynağıdır.)
    $parentIds = [];
    foreach ($seen as $pkg) {
        $origins = $pkg['originPackageIds'] ?? [];
        if (is_array($origins)) {
            foreach ($origins as $oid) if ($oid !== null && $oid !== '') $parentIds[(string)$oid] = true;
        } elseif ($origins !== null && $origins !== '') {
            $parentIds[(string)$origins] = true;
        }
    }
    if ($parentIds) {
        $delParent = $db->prepare("DELETE FROM orders WHERE user_id = ? AND marketplace = 'trendyol' AND package_id = ?");
        foreach (array_keys($parentIds) as $pid) $delParent->execute([$userId, $pid]);
    }

    $toStore = [];
    $returnsMap = returns_map($db, $userId, 'trendyol');
    // Bölünmüş (çok paketli) siparişler: melontik bu siparişleri tek satırda topluyor, kargo desisini
    // ÜRÜN AYARLARINDAN alıyor ve iade varsa sipariş toplamını 2 ile çarpıyor (canlı veriyle 7/7 doğrulandı).
    $pkgCount = [];
    $anyReturn = [];
    foreach ($orders as $o) {
        $num = (string)$o['order_number'];
        $pkgCount[$num] = ($pkgCount[$num] ?? 0) + 1;
    }
    foreach ($orders as $o) {
        $num = (string)$o['order_number'];
        if (!empty($anyReturn[$num])) continue;
        foreach (($o['lines'] ?? []) as $ln) {
            if (returns_lookup($returnsMap, $num, (string)($ln['barcode'] ?? ''), (string)($ln['line_id'] ?? '')) > 0) {
                $anyReturn[$num] = true;
                break;
            }
        }
    }
    // Bölünmüş sipariş tespiti SADECE bu partideki paketlere bakmamalı: artımlı senkronda bir siparişin
    // tek paketi gelebilir. Veritabanındaki mevcut paket sayısı ve iade durumu da dikkate alınır.
    $nums = array_keys($pkgCount);
    foreach (array_chunk($nums, 400) as $chunk) {
        $in = implode(',', array_fill(0, count($chunk), '?'));
        $q = $db->prepare("SELECT order_number, COUNT(*) c, COALESCE(SUM(return_count), 0) rc
                           FROM orders WHERE user_id = ? AND marketplace = 'trendyol' AND order_number IN ($in)
                           GROUP BY order_number");
        $q->execute(array_merge([$userId], $chunk));
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $num = (string)$r['order_number'];
            $pkgCount[$num] = max($pkgCount[$num] ?? 0, (int)$r['c']);
            if ((int)$r['rc'] > 0) $anyReturn[$num] = true;
        }
    }

    foreach ($orders as $o) {
        // İptal/iade siparişleri de SAKLANIR (durum güncellensin); dönem özetlerinde
        // orders_active_sql() ile dışlanır. Burada atlarsak eski "aktif" hâli kalıp kârı şişirir.
        $res = resolve_order_lines($o, $products, $costHistory, $extraHistory);

        // Trendyol komisyon oranını henüz bildirmediyse (status Created vb.) melontik, ÜRÜN KOMİSYON
        // TARİFESİ bandının oranını kullanır (canlı veride commission_source="tariff"); tarife yoksa
        // ürünün Trendyol komisyon oranına düşer. Oran bulunursa katalog oranını ezer.
        foreach ($res['lines'] as &$ln) {
            if (empty($ln['commission_estimated'])) continue;
            $t = tariff_lookup($db, $userId, 'trendyol', (string)($ln['barcode'] ?? ''), (float)($ln['price'] ?? 0.0));
            if ($t !== null) $ln['commission_rate'] = (float)$t['rate'];
        }
        unset($ln);

        // Kargo baremi İADE ÖNCESİ (orijinal) satışa göre seçilir — melontik birebir, canlı veriyle
        // doğrulandı: tamamı iade edilen 63 siparişte melontik kişisel anlaşma kargosunu (150→300)
        // kullanıyor; iade sonrası satışa bakan hesap yanlışlıkla sepet baremine (46,49→92,98) düşüyordu.
        $saleForCargo = 0.0;
        foreach ($res['lines'] as $ln) {
            $saleForCargo += (float)($ln['sale'] ?? 0.0);
        }

        // Melontik'in uygulama içi kuralı (sipariş detayı): kargo tahmini için
        // ÖNCE Trendyol'un siparişte bildirdiği desi (cargoDeci), o yoksa ÜRÜN AYARLARINDAKİ desi
        // (Σ ürün desisi × adet). Trendyol iade edilen pakette cargoDeci=0 döner; bu 0 GEÇERLİ desidir
        // (melontik bu durumda sepet baremine düşer, ürün desisine geri dönmez).
        // BÖLÜNMÜŞ siparişte ise her zaman ÜRÜN desisi kullanılır (melontik birebir).
        // Fatura kesilince (~30 gün) kesin tutar bu tahmini ezer.
        $num = (string)$o['order_number'];
        $isSplit = ($pkgCount[$num] ?? 1) > 1;
        $trendyolDesi = $o['cargo_deci'] ?? null;
        if ($isSplit) {
            $desi = $res['desi'];
        } else {
            $desi = $trendyolDesi !== null ? (float)$trendyolDesi : $res['desi'];
        }
        $carrier = cargo_carrier_from_name($o['cargo_provider']);
        // Barem → kişisel anlaşma → desi tarifesi (melontik kargo tahmin önceliği).
        $cargoInfo = cargo_fee_estimate($desi, $saleForCargo, $o['cargo_provider'], $cargoRates);

        $toStore[] = [
            'order_number' => $o['order_number'],
            'package_id' => $o['package_id'],
            'status' => $o['status'],
            'order_date' => $o['order_date'] ?? null,
            'cargo' => $cargoInfo['fee'],
            'cargo_source' => $cargoInfo['source'],
            'desi' => $desi,
            'cargo_final' => $isSplit,
            'any_return' => !empty($anyReturn[$num]),
            'cargo_provider' => (string)$o['cargo_provider'],
            'gross_amount' => $o['gross_amount'] ?? null,
            'discount' => $o['discount'] ?? null,
            'discounts' => $o['discounts'] ?? [],
            'lines' => $res['lines'],
        ];
    }

    // İadeler (Trendyol claims) — sipariş yazılmadan ÖNCE saklanır ki satırlar iade düşülerek hesaplansın.
    $ret = sync_returns($db, $userId, ['seller_id' => $sellerId, 'api_key' => $apiKey, 'api_secret' => $apiSecret], $getFn, $windows);
    if ($ret['stored'] > 0) {
        require_once __DIR__ . '/recalc.php';
        orders_recalculate($db, $userId, 'trendyol');
    }
    $settings = settings_get($db, $userId);
    $so = sync_store_orders($db, $userId, 'trendyol', $toStore, [
        'orderExpense' => (float)$settings['order_expense'],
        'stopaj' => (int)$settings['stopaj'] === 1,
        'netVatMode' => (string)$settings['net_vat_mode'],
    ]);

    // Net KDV/sipariş gideri SİPARİŞ düzeyinde dağıtılır. Artımlı senkronda bir siparişin tek paketi
    // gelebildiği için, yazılan siparişleri tam paket kümesiyle yeniden hesapla (küçük partide filtreli,
    // büyük partide tümü). Böylece tekrar senkron sayıları oynatmaz.
    if ($toStore) {
        require_once __DIR__ . '/recalc.php';
        $nums = array_values(array_unique(array_map(static fn($o) => (string)$o['order_number'], $toStore)));
        orders_recalculate($db, $userId, 'trendyol', $settings, count($nums) <= 800 ? $nums : null);
    }

    // Kargo faturalarını çek (tahmini kargonun yerine KESİN tutar) → gerçek kâr.
    $fin = ['items' => 0, 'stored' => 0];
    $settle = ['stored' => 0];
    if ($doInvoices) {
        sync_cargo_invoices($db, $userId, ['seller_id' => $sellerId, 'api_key' => $apiKey, 'api_secret' => $apiSecret], $getFn);
        // Finans defteri: reklam + ceza + diğer faturalar (gerçek net kâr için).
        $fin = sync_finance_items($db, $userId, 'trendyol', ['seller_id' => $sellerId, 'api_key' => $apiKey, 'api_secret' => $apiSecret], $getFn);
        // Cari hesap ekstresi: Hakediş Kontrolü (fazla kargo / eksik satış / iade komisyonu).
        // İlk senkronda 120 gün geriye; sonrasında yalnızca son 45 gün (hızlı artımlı).
        $cov = settlements_coverage($db, $userId, 'trendyol');
        $settleDays = (int)$cov['rows'] > 0 ? 45 : 120;
        $settle = settlements_sync($db, $userId, 'trendyol', ['seller_id' => $sellerId, 'api_key' => $apiKey, 'api_secret' => $apiSecret], $settleDays, $getFn);
    }

    $isFull = $doProducts && $windows >= COVISCA_ORDER_WINDOWS;
    if ($isFull) {
        $db->prepare("UPDATE integrations SET status = 'ok', last_error = NULL, last_sync_at = datetime('now'), last_full_sync_at = datetime('now') WHERE id = ?")
            ->execute([$integrationId]);
    } else {
        $db->prepare("UPDATE integrations SET status = 'ok', last_error = NULL, last_sync_at = datetime('now') WHERE id = ?")
            ->execute([$integrationId]);
    }

    return ['ok' => true, 'products' => $pu['upserted'], 'orders' => $so['stored'],
            'finance' => $fin['stored'], 'settlements' => $settle['stored'], 'mode' => $isFull ? 'full' : 'fast'];
}

/**
 * Kargo faturalarını çeker ve siparişlerle mutabakat eder (tahmin → kesin tutar).
 * 1) otherfinancials (DeductionInvoices) → "Kargo Fatura" kayıtlarının Id'si = fatura serisi.
 * 2) Her seri için getcargoinvoiceitems → {orderNumber, amount, desi, shipmentPackageType}.
 * 3) reconcile_cargo_invoices → "Gönderi Kargo Bedeli" tutarıyla kargoyu kesinleştir, kârı yeniden hesapla.
 * @return array{items:int, serials:int, matched:int, updated:int}
 */
function sync_cargo_invoices(PDO $db, int $userId, array $creds, ?callable $get = null): array {
    $sellerId = $creds['seller_id'];
    $apiKey = $creds['api_key'];
    $apiSecret = $creds['api_secret'];
    $base = TRENDYOL_FINANCE_CHE_BASE;

    $getFn = $get ?? function (string $base, string $sid, string $key, string $sec, string $path, array $query): array {
        return trendyol_get($base, $sid, $key, $sec, $path, $query);
    };

    // Son 180 gün, 15 günlük pencerelerde (startDate/endDate en çok 15 gün arayla olmalı).
    $now = time();
    $serials = [];
    for ($i = 0; $i < 12; $i++) {
        $end = ($now - $i * 15 * 86400) * 1000;
        $start = ($now - ($i + 1) * 15 * 86400) * 1000;
        $page = 0;
        while (true) {
            $r = $getFn($base, $sellerId, $apiKey, $apiSecret, trendyol_otherfinancials_path($sellerId), [
                'transactionType' => 'DeductionInvoices', 'startDate' => $start, 'endDate' => $end, 'page' => $page, 'size' => 1000,
            ]);
            if (!$r['ok']) break;
            foreach (($r['body']['content'] ?? []) as $it) {
                if (stripos((string)($it['transactionType'] ?? ''), 'kargo') !== false) {
                    $serials[(string)$it['id']] = true;
                }
            }
            $totalPages = (int)($r['body']['totalPages'] ?? 1);
            $page++;
            if ($page >= $totalPages || $page > 100) break;
        }
    }

    // Her seri için kargo faturası kalemlerini çek.
    $items = [];
    foreach (array_keys($serials) as $serial) {
        $page = 0;
        while (true) {
            $r = $getFn($base, $sellerId, $apiKey, $apiSecret, trendyol_cargo_invoice_path($sellerId, $serial), ['page' => $page, 'size' => 500]);
            if (!$r['ok']) break;
            $chunk = map_cargo_invoice_items($r['body']);
            foreach ($chunk as $c) {
                $c['serial'] = (string)$serial;
                $items[] = $c;
            }
            $totalPages = (int)($r['body']['totalPages'] ?? 1);
            $page++;
            if (!$chunk || $page >= $totalPages || $page > 100) break;
        }
    }

    if (function_exists('cargo_lines_store')) {
        cargo_lines_store($db, $userId, 'trendyol', $items);
    }
    $rec = reconcile_cargo_invoices($db, $userId, 'trendyol', $items);
    return ['items' => count($items), 'serials' => count($serials)] + $rec;
}

/**
 * İade (claims) senkronu: Trendyol /order/sellers/{id}/claims → kabul edilen kalemler.
 * Melontik kuralı: yalnız claimItemStatus = "Accepted" iade sayılır; Cancelled/Created sayılmaz.
 * @param array{seller_id:string, api_key:string, api_secret:string} $creds
 * @return array{stored:int, claims:int}
 */
function sync_returns(PDO $db, int $userId, array $creds, ?callable $get = null, int $windows = COVISCA_ORDER_WINDOWS): array {
    $sellerId = $creds['seller_id'];
    $apiKey = $creds['api_key'];
    $apiSecret = $creds['api_secret'];
    $base = TRENDYOL_BASE_PROD;

    $getFn = $get ?? function (string $base, string $sid, string $key, string $sec, string $path, array $query): array {
        return trendyol_get($base, $sid, $key, $sec, $path, $query);
    };
    $path = '/order/sellers/' . rawurlencode($sellerId) . '/claims';

    $now = time();
    $rows = [];
    $claimCount = 0;
    for ($w = 0; $w < $windows; $w++) {
        $end = ($now - $w * COVISCA_ORDER_WINDOW_DAYS * 86400) * 1000;
        $start = ($now - ($w + 1) * COVISCA_ORDER_WINDOW_DAYS * 86400) * 1000;
        $page = 0;
        while (true) {
            $r = $getFn($base, $sellerId, $apiKey, $apiSecret, $path, [
                'startDate' => $start, 'endDate' => $end, 'page' => $page, 'size' => 200,
            ]);
            if (!$r['ok']) break 2; // claims uç noktası hata verirse sipariş senkronunu durdurma.
            foreach (($r['body']['content'] ?? []) as $claim) {
                $claimCount++;
                $orderNumber = (string)($claim['orderNumber'] ?? '');
                $claimTs = isset($claim['claimDate']) && is_numeric($claim['claimDate'])
                    ? (int)floor(((int)$claim['claimDate']) / 1000) : 0;
                $claimDate = $claimTs > 0 ? gmdate('Y-m-d H:i:s', $claimTs) : null;
                // Melontik gibi "tamamlanmış" iadeyi say: talep en az 48 saat önce açılmış olmalı
                // (canlı veri: 22–27 saatlik talepler henüz sayılmıyor, 52 saatlik sayılıyor)
                // ve otomatik onay tarihi (varsa) bugünden ileri olmamalı; aksi hâlde iade yolda sayılır.
                $tz = new DateTimeZone('Europe/Istanbul');
                $todayEnd = (new DateTime('today 23:59:59', $tz))->getTimestamp();
                $freshCut = time() - 2 * 86400;
                foreach (($claim['items'] ?? []) as $item) {
                    $line = $item['orderLine'] ?? [];
                    $barcode = (string)($line['barcode'] ?? '');
                    $lineId = (string)($line['id'] ?? '');
                    $accepted = 0;
                    foreach (($item['claimItems'] ?? []) as $ci) {
                        if ((string)($ci['claimItemStatus']['name'] ?? '') !== 'Accepted') continue;
                        $auto = isset($ci['autoApproveDate']) && is_numeric($ci['autoApproveDate']) && (int)$ci['autoApproveDate'] > 0
                            ? (int)floor(((int)$ci['autoApproveDate']) / 1000) : 0;
                        if ($claimTs > 0 && $claimTs > $freshCut) continue;
                        if ($auto > 0 && $auto > $todayEnd) continue;
                        $accepted++;
                    }
                    if ($orderNumber === '' || ($barcode === '' && $lineId === '')) continue;
                    $key = $orderNumber . '|' . $lineId . '|' . $barcode;
                    if (!isset($rows[$key])) {
                        $rows[$key] = [
                            'order_number' => $orderNumber, 'barcode' => $barcode, 'line_id' => $lineId,
                            'quantity' => 0, 'claim_date' => $claimDate,
                        ];
                    }
                    $rows[$key]['quantity'] += $accepted;
                    if ($claimDate !== null && ($rows[$key]['claim_date'] === null || $claimDate > $rows[$key]['claim_date'])) {
                        $rows[$key]['claim_date'] = $claimDate;
                    }
                }
            }
            $totalPages = (int)($r['body']['totalPages'] ?? 1);
            $page++;
            if ($page >= $totalPages || $page > 500) break;
        }
    }

    $stored = 0;
    if ($rows) {
        $res = sync_store_returns($db, $userId, 'trendyol', array_values($rows));
        $stored = $res['stored'];
        // Bu aralıkta artık uygun olmayan (iptal/henüz tamamlanmamış) eski iade kayıtlarını temizle.
        $windowStart = gmdate('Y-m-d H:i:s', $now - $windows * COVISCA_ORDER_WINDOW_DAYS * 86400);
        $existing = $db->prepare('SELECT id, order_number, line_id, barcode, claim_date FROM order_returns WHERE user_id = ? AND marketplace = ?');
        $existing->execute([$userId, 'trendyol']);
        $delSt = $db->prepare('DELETE FROM order_returns WHERE id = ?');
        foreach ($existing->fetchAll(PDO::FETCH_ASSOC) as $ex) {
            $k = $ex['order_number'] . '|' . $ex['line_id'] . '|' . $ex['barcode'];
            if (isset($rows[$k])) continue;
            if ($ex['claim_date'] !== null && (string)$ex['claim_date'] >= $windowStart) {
                $delSt->execute([(int)$ex['id']]);
            }
        }
    }
    return ['stored' => $stored, 'claims' => $claimCount];
}

function mark_error(PDO $db, int $integrationId, string $error): void {
    $db->prepare("UPDATE integrations SET status = 'error', last_error = ?, last_sync_at = datetime('now') WHERE id = ?")
        ->execute([$error, $integrationId]);
}
