<?php
declare(strict_types=1);

/*
 * covisca — Trendyol Komisyon Tarifesi (4 fiyat bandı) içe aktarma + sorgu.
 *
 * Excel sütunları (Trendyol paneli dışa aktarımı):
 *   BARKOD, ÜRÜN İSMİ, BEDEN, MODEL KODU, KATEGORİ, MARKA, STOK,
 *   1.Fiyat Alt Limit, 2.Fiyat Üst/Alt, 3.Fiyat Üst/Alt, 4.Fiyat Üst,
 *   Tarih aralığı, 1..4 KOMİSYON, KOMİSYONA ESAS FİYAT, GÜNCEL TSF, Plus fiyat...
 *
 * Bant kuralı (melontik ile birebir doğrulandı):
 *   band1 = [1.Fiyat Alt, GÜNCEL TSF]  band2 = [2.Alt, 2.Üst]
 *   band3 = [3.Alt, 3.Üst]             band4 = [0, 4.Üst]
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/csv.php';

/** Başlık hücresini karşılaştırma için sadeleştirir. */
function tariff_norm(string $s): string {
    $s = trim(preg_replace('/\s+/u', ' ', $s) ?? '');
    $s = mb_strtoupper($s, 'UTF-8');
    return str_replace(['İ', 'I'], 'İ', $s); // tutarlılık
}

/** "3 Aralık 08.00-10 Aralık 07.59" → ['Y-m-d H:i:s', 'Y-m-d H:i:s'] */
function tariff_parse_period(string $text, ?DateTimeImmutable $now = null): ?array {
    $months = [
        'ocak' => 1, 'şubat' => 2, 'mart' => 3, 'nisan' => 4, 'mayıs' => 5, 'haziran' => 6,
        'temmuz' => 7, 'ağustos' => 8, 'eylül' => 9, 'ekim' => 10, 'kasım' => 11, 'aralık' => 12,
    ];
    $t = mb_strtolower(trim($text), 'UTF-8');
    $t = str_replace(['–', '—'], '-', $t);
    if (!preg_match('/(\d{1,2})\s+([a-zçğıöşü]+)\s+(\d{1,2})[.:](\d{2})\s*-\s*(\d{1,2})\s+([a-zçğıöşü]+)\s+(\d{1,2})[.:](\d{2})/u', $t, $m)) {
        return null;
    }
    $m1 = $months[$m[2]] ?? null;
    $m2 = $months[$m[6]] ?? null;
    if ($m1 === null || $m2 === null) return null;

    $now = $now ?? new DateTimeImmutable('now', new DateTimeZone('Europe/Istanbul'));
    $year = (int)$now->format('Y');

    $start = new DateTimeImmutable(sprintf('%04d-%02d-%02d %02d:%02d:00', $year, $m1, (int)$m[1], (int)$m[3], (int)$m[4]), new DateTimeZone('Europe/Istanbul'));
    if ($start > $now->modify('+180 days')) {
        $start = $start->modify('-1 year');
    }
    $end = new DateTimeImmutable(sprintf('%04d-%02d-%02d %02d:%02d:00', (int)$start->format('Y'), $m2, (int)$m[5], (int)$m[7], (int)$m[8]), new DateTimeZone('Europe/Istanbul'));
    if ($end <= $start) {
        $end = $end->modify('+1 year');
    }
    return [$start->format('Y-m-d H:i:s'), $end->format('Y-m-d H:i:s')];
}

/**
 * Excel satırlarını ayrıştırır (ilk satır başlık).
 * @return array{items:array<int,array>, errors:array<int,string>, period:?array, header:array<string,int>}
 */
function tariff_parse_commission_rows(array $rows): array {
    $errors = [];
    if (!$rows) return ['items' => [], 'errors' => ['Dosya boş.'], 'period' => null, 'header' => []];

    $header = [];
    foreach ((array)$rows[0] as $i => $cell) {
        $h = tariff_norm((string)$cell);
        if ($h !== '' && !isset($header[$h])) $header[$h] = (int)$i;
    }
    if (!isset($header['BARKOD'])) {
        return ['items' => [], 'errors' => ['BARKOD sütunu bulunamadı. Trendyol Komisyon Tarifesi dosyasını yükleyin.'], 'period' => null, 'header' => $header];
    }

    $col = static function (string $name) use ($header): ?int {
        return $header[tariff_norm($name)] ?? null;
    };
    $get = static function (array $row, ?int $idx): string {
        return $idx === null ? '' : trim((string)($row[$idx] ?? ''));
    };
    $num = static function (array $row, ?int $idx): ?float {
        $v = trim((string)($row[$idx] ?? ''));
        if ($v === '') return null;
        $n = csv_parse_number($v);
        return $n;
    };

    $cBarcode = $col('BARKOD');
    $cTitle = $col('ÜRÜN İSMİ');
    $cBrand = $col('MARKA');
    $cCat = $col('KATEGORİ');
    $cModel = $col('MODEL KODU');
    $cSize = $col('BEDEN');
    $cStock = $col('STOK');
    $cPeriod = $col('Tarih aralığı (7 Gün)');
    $cTsF = $col('GÜNCEL TSF');
    $cRef = $col('KOMİSYONA ESAS FİYAT');
    $cShown = $col('Müşterinin Gördüğü Güncel Fiyat');
    $cPlus = $col('Plus Müşterinin Gördüğü Fiyat');
    $cSku = $col('SATICI STOK KODU');
    $cPromotions = $col('Güncel Uygulanan Promosyonlar');
    $cExternal = $col('EXTERNAL ID');
    $cGroup = $col('TARİFE GRUBU');
    $cP1 = $col('1.Fiyat Alt Limit');
    $cP2e = $col('2.Fiyat Üst Limiti');
    $cP2 = $col('2.Fiyat Alt Limit');
    $cP3e = $col('3.Fiyat Üst Limiti');
    $cP3 = $col('3.Fiyat Alt Limit');
    $cP4e = $col('4.Fiyat Üst Limiti');
    $cR1 = $col('1.KOMİSYON');
    $cR2 = $col('2.KOMİSYON');
    $cR3 = $col('3.KOMİSYON');
    $cR4 = $col('4.KOMİSYON');

    $period = null;
    $items = [];
    $seen = [];
    foreach (array_slice($rows, 1) as $n => $row) {
        $rowNo = $n + 2;
        if (!is_array($row)) continue;
        $barcode = $get($row, $cBarcode);
        if ($barcode === '') continue;

        $r1 = $num($row, $cR1);
        if ($r1 === null || $r1 <= 0) {
            if (count($errors) < 50) $errors[] = "Satır {$rowNo}: {$barcode} için 1. komisyon yok.";
            $r1 = null; // satır yine de saklanır (Trendyol'a geri yükleme dosyası eksiksiz olsun)
        }
        if (isset($seen[$barcode])) continue;
        $seen[$barcode] = true;

        $p1s = $num($row, $cP1);
        $p1e = $num($row, $cTsF) ?? $num($row, $cRef) ?? $num($row, $cShown);
        if ($p1e === null) $p1e = $num($row, $cShown);

        $periodText = $get($row, $cPeriod);
        if ($period === null && $periodText !== '') {
            $period = tariff_parse_period($periodText);
        }

        $items[] = [
            'barcode' => $barcode,
            'title' => $get($row, $cTitle),
            'brand' => $get($row, $cBrand),
            'category' => $get($row, $cCat),
            'model_code' => $get($row, $cModel),
            'size' => $get($row, $cSize),
            'stock' => $num($row, $cStock),
            'current_price' => $p1e ?? $num($row, $cShown),
            'plus_price' => $num($row, $cPlus),
            'p1_start' => $p1s,
            'p1_end' => $p1e,
            'r1' => $r1,
            'p2_start' => $num($row, $cP2),
            'p2_end' => $num($row, $cP2e),
            'r2' => $num($row, $cR2),
            'p3_start' => $num($row, $cP3),
            'p3_end' => $num($row, $cP3e),
            'r3' => $num($row, $cR3),
            'p4_start' => 0.0,
            'p4_end' => $num($row, $cP4e),
            'r4' => $num($row, $cR4),
            // Trendyol'a geri yükleme için saklanan ek alanlar
            'sku' => $get($row, $cSku),
            'shown_price' => $num($row, $cShown),
            'promotions' => $get($row, $cPromotions),
            'external_id' => $get($row, $cExternal),
            'tariff_group' => $get($row, $cGroup),
            'period_text' => $periodText,
            'row_no' => $rowNo,
        ];
    }

    return ['items' => $items, 'errors' => $errors, 'period' => $period, 'header' => $header];
}

/**
 * Ayrıştırılmış tarifeyi kaydeder; aynı türün eski yüklemeleri pasifleşir.
 * @param array{items:array, errors:array, period:?array} $parsed
 * @return array{ok:bool, upload_id?:int, rows?:int, errors?:array, error?:string}
 */
function tariff_import(PDO $db, int $userId, string $marketplace, array $parsed, string $fileName = '', string $fileType = 'commission'): array {
    $marketplace = $marketplace === 'hepsiburada' ? 'hepsiburada' : 'trendyol';
    $items = $parsed['items'] ?? [];
    if (!$items) {
        return ['ok' => false, 'error' => 'Dosyada geçerli ürün satırı yok.', 'errors' => $parsed['errors'] ?? []];
    }
    $period = $parsed['period'] ?? null;
    if ($period === null) {
        $now = new DateTimeImmutable('now', new DateTimeZone('Europe/Istanbul'));
        $period = [$now->modify('-7 days')->format('Y-m-d H:i:s'), $now->format('Y-m-d H:i:s')];
    }

    $db->beginTransaction();
    try {
        $db->prepare('UPDATE promo_uploads SET is_active = 0 WHERE user_id = ? AND marketplace = ? AND file_type = ?')
            ->execute([$userId, $marketplace, $fileType]);

        $db->prepare('INSERT INTO promo_uploads (user_id, marketplace, file_type, period_start, period_end, file_name, row_count, error_count, is_active)
                      VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1)')
            ->execute([$userId, $marketplace, $fileType, $period[0], $period[1], $fileName, count($items), count($parsed['errors'] ?? [])]);
        $uploadId = (int)$db->lastInsertId();

        $ins = $db->prepare('INSERT INTO promo_items
            (upload_id, barcode, title, brand, category, model_code, size, stock, current_price, plus_price,
             p1_start, p1_end, r1, p2_start, p2_end, r2, p3_start, p3_end, r3, p4_start, p4_end, r4,
             sku, shown_price, promotions, external_id, tariff_group, period_text, row_no)
            VALUES (?,?,?,?,?,?,?,?,?,?, ?,?,?, ?,?,?, ?,?,?, ?,?,?, ?,?,?,?,?,?,?)');
        foreach ($items as $it) {
            $ins->execute([
                $uploadId, $it['barcode'], $it['title'], $it['brand'], $it['category'], $it['model_code'], $it['size'],
                $it['stock'], $it['current_price'], $it['plus_price'],
                $it['p1_start'], $it['p1_end'], $it['r1'],
                $it['p2_start'], $it['p2_end'], $it['r2'],
                $it['p3_start'], $it['p3_end'], $it['r3'],
                $it['p4_start'], $it['p4_end'], $it['r4'],
                $it['sku'], $it['shown_price'], $it['promotions'], $it['external_id'], $it['tariff_group'], $it['period_text'], $it['row_no'],
            ]);
        }
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }

    return ['ok' => true, 'upload_id' => $uploadId, 'rows' => count($items), 'errors' => $parsed['errors'] ?? []];
}

/** Yükleme sırasında atlanan satırları saklar (Excel Hatalarını Görüntüle). */
function tariff_store_errors(PDO $db, int $uploadId, array $errors): void {
    $db->prepare('UPDATE promo_uploads SET errors_json = ? WHERE id = ?')
        ->execute([json_encode(array_values($errors), JSON_UNESCAPED_UNICODE), $uploadId]);
}

/** @return array<int,string> */
function tariff_upload_errors(PDO $db, int $uploadId): array {
    $st = $db->prepare('SELECT errors_json FROM promo_uploads WHERE id = ?');
    $st->execute([$uploadId]);
    $raw = $st->fetchColumn();
    $arr = is_string($raw) ? json_decode($raw, true) : null;
    return is_array($arr) ? array_values(array_filter($arr, 'is_string')) : [];
}

/** Kullanıcının aktif tarifesi (en yeni). */
function tariff_active(PDO $db, int $userId, string $marketplace, string $fileType = 'commission'): ?array {    $st = $db->prepare('SELECT id, period_start, period_end, file_name, row_count, error_count, created_at, source_path
                        FROM promo_uploads WHERE user_id = ? AND marketplace = ? AND file_type = ? AND is_active = 1
                        ORDER BY id DESC LIMIT 1');
    $st->execute([$userId, $marketplace, $fileType]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ?: null;
}

/**
 * Barkod + fiyat için tarife oranını bulur.
 * @return array{rate:float, band:int, upload_id:int, period_start:string, period_end:string}|null
 */
function tariff_lookup(PDO $db, int $userId, string $marketplace, string $barcode, float $price, ?string $onDate = null): ?array {
    $sql = 'SELECT pi.*, pu.period_start, pu.period_end, pu.id AS upload_id
            FROM promo_items pi JOIN promo_uploads pu ON pu.id = pi.upload_id
            WHERE pu.user_id = ? AND pu.marketplace = ? AND pu.file_type = \'commission\' AND pu.is_active = 1 AND pi.barcode = ?';
    $args = [$userId, $marketplace, $barcode];
    if ($onDate !== null) {
        $sql .= ' AND pu.period_start <= ? AND pu.period_end >= ?';
        $args[] = $onDate;
        $args[] = $onDate;
    }
    $sql .= ' ORDER BY pu.id DESC LIMIT 5';
    $st = $db->prepare($sql);
    $st->execute($args);

    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $bands = [];
        if ($row['r1'] !== null && (float)$row['r1'] > 0) $bands[] = [1, $row['p1_start'], $row['p1_end'], $row['r1']];
        if ($row['r2'] !== null && (float)$row['r2'] > 0) $bands[] = [2, $row['p2_start'], $row['p2_end'], $row['r2']];
        if ($row['r3'] !== null && (float)$row['r3'] > 0) $bands[] = [3, $row['p3_start'], $row['p3_end'], $row['r3']];
        if ($row['r4'] !== null && (float)$row['r4'] > 0) $bands[] = [4, $row['p4_start'], $row['p4_end'], $row['r4']];

        foreach ($bands as [$band, $start, $end, $rate]) {
            $s = $start !== null ? (float)$start : 0.0;
            $e = $end !== null ? (float)$end : null;
            if ($price >= $s && ($e === null || $price <= $e)) {
                return [
                    'rate' => (float)$rate,
                    'band' => $band,
                    'upload_id' => (int)$row['upload_id'],
                    'period_start' => (string)$row['period_start'],
                    'period_end' => (string)$row['period_end'],
                ];
            }
        }
    }
    return null;
}

/**
 * Komisyonu "tahmini" olan sipariş satırlarını tarifeyle düzeltir, sonra etkilenen siparişleri
 * yeniden hesaplar. Tahmin bayrağı kalkar.
 * @return array{fixed:int, orders:int, missing:int}
 */
function tariff_apply_estimates(PDO $db, int $userId, string $marketplace): array {    $marketplace = $marketplace === 'hepsiburada' ? 'hepsiburada' : 'trendyol';

    $st = $db->prepare(
        "SELECT l.id, l.order_id, l.barcode, l.price, l.sale, l.quantity, o.order_date
         FROM order_lines l JOIN orders o ON o.id = l.order_id
         WHERE o.user_id = ? AND o.marketplace = ? AND l.commission_estimated = 1"
    );
    $st->execute([$userId, $marketplace]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);

    $upd = $db->prepare('UPDATE order_lines SET commission_rate = ?, commission_estimated = 0 WHERE id = ?');
    $fixed = 0;
    $missing = 0;
    $orders = [];
    foreach ($rows as $r) {
        $unit = (float)($r['price'] ?? 0);
        if ($unit <= 0) {
            $qty = max(1, (int)$r['quantity']);
            $unit = (float)$r['sale'] / $qty;
        }
        $hit = tariff_lookup($db, $userId, $marketplace, (string)$r['barcode'], $unit, (string)($r['order_date'] ?? ''));
        if ($hit === null) {
            $missing++;
            continue;
        }
        $upd->execute([(float)$hit['rate'], (int)$r['id']]);
        $fixed++;
        $orders[(int)$r['order_id']] = true;
    }

    $recalc = 0;
    if ($fixed > 0) {
        // Sipariş düzeyindeki "tahmini" bayrağını satırlara göre güncelle
        $db->prepare(
            'UPDATE orders SET commission_estimated = COALESCE(
                (SELECT MAX(l.commission_estimated) FROM order_lines l WHERE l.order_id = orders.id), 0)
             WHERE user_id = ? AND marketplace = ?'
        )->execute([$userId, $marketplace]);

        require_once __DIR__ . '/recalc.php';
        $recalc = orders_recalculate($db, $userId, $marketplace);
    }

    return ['fixed' => $fixed, 'orders' => count($orders), 'missing' => $missing, 'recalculated' => $recalc];
}

/* ---------- Seçim + Trendyol'a yüklenecek dosya ---------- */

/**
 * Ürünün TÜM varyantlarında band seçer (1..4) veya manuel fiyat yazar (band=0).
 * Melontik'in "Tüm Varyantlarını Seç" davranışı.
 * @return int etkilenen satır sayısı
 */
function tariff_set_selection(PDO $db, int $uploadId, string $title, string $modelCode, int $band, ?float $manualPrice = null): int {
    if ($band >= 1 && $band <= 4) {
        // Bant → fiyat sütunu (1. bant alt sınır, diğerleri üst sınır)
        $col = [1 => 'p1_start', 2 => 'p2_end', 3 => 'p3_end', 4 => 'p4_end'][$band];
        $st = $db->prepare(
            "UPDATE promo_items SET selected_band = {$band}, selected_price = {$col}
             WHERE upload_id = :u AND title = :t AND model_code = :m"
        );
        $st->execute([':u' => $uploadId, ':t' => $title, ':m' => $modelCode]);
        return $st->rowCount();
    }
    if ($manualPrice !== null && $manualPrice > 0) {
        $st = $db->prepare(
            'UPDATE promo_items SET selected_band = 0, selected_price = :p
             WHERE upload_id = :u AND title = :t AND model_code = :m'
        );
        $st->execute([':p' => $manualPrice, ':u' => $uploadId, ':t' => $title, ':m' => $modelCode]);
        return $st->rowCount();
    }
    return 0;
}

/** Ürünün seçimini kaldırır. */
function tariff_clear_selection(PDO $db, int $uploadId, string $title, string $modelCode): void {
    $db->prepare('UPDATE promo_items SET selected_band = NULL, selected_price = NULL
                  WHERE upload_id = ? AND title = ? AND model_code = ?')
        ->execute([$uploadId, $title, $modelCode]);
}

/** Tek varyantın bandını seçer (0 = temizle). */
function tariff_set_variant_selection(PDO $db, int $uploadId, string $barcode, int $band, ?float $manualPrice = null): void {
    if ($band >= 1 && $band <= 4) {
        $col = [1 => 'p1_start', 2 => 'p2_end', 3 => 'p3_end', 4 => 'p4_end'][$band];
        $db->prepare("UPDATE promo_items SET selected_band = {$band}, selected_price = {$col} WHERE upload_id = ? AND barcode = ?")
            ->execute([$uploadId, $barcode]);
        return;
    }
    if ($manualPrice !== null && $manualPrice > 0) {
        $db->prepare('UPDATE promo_items SET selected_band = 0, selected_price = ? WHERE upload_id = ? AND barcode = ?')
            ->execute([$manualPrice, $uploadId, $barcode]);
        return;
    }
    $db->prepare('UPDATE promo_items SET selected_band = NULL, selected_price = NULL WHERE upload_id = ? AND barcode = ?')
        ->execute([$uploadId, $barcode]);
}

/**
 * Verilen barkodların bağlı olduğu ürünlerin TÜM varyantlarında band seçer (toplu seçim).
 * @param array<int,string> $barcodes
 */
function tariff_set_selection_barcodes(PDO $db, int $uploadId, array $barcodes, int $band): int {
    $total = 0;
    $find = $db->prepare('SELECT title, model_code FROM promo_items WHERE upload_id = ? AND barcode = ? LIMIT 1');
    $seen = [];
    foreach ($barcodes as $barcode) {
        $barcode = trim((string)$barcode);
        if ($barcode === '') continue;
        $find->execute([$uploadId, $barcode]);
        $row = $find->fetch(PDO::FETCH_ASSOC);
        if (!$row) continue;
        $key = $row['title'] . '|' . $row['model_code'];
        if (isset($seen[$key])) continue;
        $seen[$key] = true;
        $total += tariff_set_selection($db, $uploadId, (string)$row['title'], (string)$row['model_code'], $band);
    }
    return $total;
}

/** Tarifedeki tüm seçimleri kaldırır. */
function tariff_clear_selections(PDO $db, int $uploadId): void {
    $db->prepare('UPDATE promo_items SET selected_band = NULL, selected_price = NULL WHERE upload_id = ?')
        ->execute([$uploadId]);
}

/** Seçili varyant sayısı. */
function tariff_selected_count(PDO $db, int $uploadId): int {
    $st = $db->prepare('SELECT COUNT(*) FROM promo_items WHERE upload_id = ? AND selected_price IS NOT NULL');
    $st->execute([$uploadId]);
    return (int)$st->fetchColumn();
}

/**
 * Ürünün seçim durumu (AJAX yanıtı için).
 * @return array{mixed:bool, bands:int, band:?int, selected:int, total:int, label:?string}
 */
function tariff_product_state(PDO $db, int $uploadId, string $title, string $modelCode): array {
    $st = $db->prepare('SELECT COUNT(*) FROM promo_items WHERE upload_id = ? AND title = ? AND model_code = ?');
    $st->execute([$uploadId, $title, $modelCode]);
    $total = (int)$st->fetchColumn();

    $st = $db->prepare('SELECT selected_band, selected_price, COUNT(*) c FROM promo_items
                        WHERE upload_id = ? AND title = ? AND model_code = ? AND selected_price IS NOT NULL
                        GROUP BY selected_band, selected_price');
    $st->execute([$uploadId, $title, $modelCode]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) return ['mixed' => false, 'bands' => 0, 'band' => null, 'selected' => 0, 'total' => $total, 'label' => null];

    $bands = [];
    $price = null;
    $selected = 0;
    foreach ($rows as $r) {
        $bands[(int)$r['selected_band']] = true;
        $price = (float)$r['selected_price'];
        $selected += (int)$r['c'];
    }
    if (count($bands) > 1) {
        return ['mixed' => true, 'bands' => count($bands), 'band' => null, 'selected' => $selected, 'total' => $total,
                'label' => 'karma seçim (' . count($bands) . ' bant)'];
    }
    if ($total > 0 && $selected >= $total) {
        $band = array_key_first($bands);
        $label = count($rows) === 1
            ? 'Seçili · ' . calc_format((float)$price) . ' ₺'
            : $selected . ' varyant · ' . ($band === 0 ? 'manuel fiyat' : $band . '. bant');
        return ['mixed' => false, 'bands' => 1, 'band' => $band, 'selected' => $selected, 'total' => $total,
                'label' => $label];
    }
    return ['mixed' => false, 'bands' => 1, 'band' => array_key_first($bands), 'selected' => $selected, 'total' => $total,
            'label' => $selected . ' / ' . $total . ' varyant seçili'];
}

/**
 * Trendyol'a geri yüklenecek dosyanın satırları (melontik ile aynı 30 sütun).
 * YENİ TSF + Tarife Seçimi yalnız seçili satırlarda dolar.
 * @return array<int, array<int, string|float|int|null>>
 */
function tariff_export_rows(PDO $db, int $uploadId): array {
    $header = [
        'ÜRÜN İSMİ', 'BARKOD', 'SATICI STOK KODU', 'BEDEN', 'MODEL KODU', 'KATEGORİ', 'MARKA', 'STOK',
        '1.Fiyat Alt Limit', '2.Fiyat Üst Limiti', '2.Fiyat Alt Limit', '3.Fiyat Üst Limiti', '3.Fiyat Alt Limit', '4.Fiyat Üst Limiti',
        'Tarih aralığı (7 Gün)', '1.KOMİSYON', '2.KOMİSYON', '3.KOMİSYON', '4.KOMİSYON',
        'KOMİSYONA ESAS FİYAT', 'GÜNCEL KOMİSYON', 'GÜNCEL TSF', 'Müşterinin Gördüğü Güncel Fiyat',
        'Plus Müşterinin Gördüğü Fiyat', 'Güncel Uygulanan Promosyonlar',
        'YENİ TSF (FİYAT GÜNCELLE)', 'Hesaplanan Komisyon (7 Gün)', 'Tarife Seçimi', 'EXTERNAL ID', 'TARİFE GRUBU',
    ];

    $st = $db->prepare('SELECT * FROM promo_items WHERE upload_id = ? ORDER BY COALESCE(row_no, 1000000), id');
    $st->execute([$uploadId]);

    $rows = [$header];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $selected = $r['selected_price'] !== null;
        $rows[] = [
            (string)$r['title'], (string)$r['barcode'], (string)($r['sku'] ?? ''), (string)($r['size'] ?? ''),
            (string)$r['model_code'], (string)$r['category'], (string)$r['brand'],
            $r['stock'] !== null ? (float)$r['stock'] : null,
            $r['p1_start'] !== null ? (float)$r['p1_start'] : null,
            $r['p2_end'] !== null ? (float)$r['p2_end'] : null,
            $r['p2_start'] !== null ? (float)$r['p2_start'] : null,
            $r['p3_end'] !== null ? (float)$r['p3_end'] : null,
            $r['p3_start'] !== null ? (float)$r['p3_start'] : null,
            $r['p4_end'] !== null ? (float)$r['p4_end'] : null,
            (string)($r['period_text'] ?? ''),
            $r['r1'] !== null ? (float)$r['r1'] : null,
            $r['r2'] !== null ? (float)$r['r2'] : null,
            $r['r3'] !== null ? (float)$r['r3'] : null,
            $r['r4'] !== null ? (float)$r['r4'] : null,
            $r['p1_end'] !== null ? (float)$r['p1_end'] : null,
            $r['r1'] !== null ? (float)$r['r1'] : null,
            $r['p1_end'] !== null ? (float)$r['p1_end'] : null,
            $r['shown_price'] !== null ? (float)$r['shown_price'] : ($r['p1_end'] !== null ? (float)$r['p1_end'] : null),
            $r['plus_price'] !== null ? (float)$r['plus_price'] : null,
            (string)($r['promotions'] ?? ''),
            // Seçim yapılmayan ürünler MEVCUT fiyatıyla yazılır (Trendyol'da değişiklik olmaz,
            // boş hücre nedeniyle yükleme hatası çıkmaz). Seçilenlerde bandın fiyatı yazılır.
            $selected ? (float)$r['selected_price'] : ($r['p1_end'] !== null ? (float)$r['p1_end'] : null),
            0,
            $selected ? '7 Günlük Fiyat' : 'Mevcut Fiyat',
            (string)($r['external_id'] ?? ''),
            (string)($r['tariff_group'] ?? ''),
        ];
    }
    return $rows;
}
