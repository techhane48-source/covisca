<?php
declare(strict_types=1);

/*
 * covisca — Kendi Kampanyanı Oluştur (Trendyol kampanya Excel'i).
 *
 * Trendyol dosyası (çoklu kampanya):
 *   Satır 1: kampanya adı (K/L hücreleri)
 *   Satır 2: Barkod | Ürün Adı | Ürün Kodu | Kategori | Marka | Renk | Beden | Stok Kodu |
 *            Mevcut Stok | Mevcut Satış Fiyatı | İndirim Uygulanmadan Önceki Maksimum Fiyat |
 *            İndirim Uygulanmadan Önceki Fiyat | ListingId
 *   Satır 3+: ürünler
 *
 * Kârlılık, "İndirim Uygulanmadan Önceki Maksimum Fiyat" üzerinden hesaplanır; seçilen ürünlerde
 * "İndirim Uygulanmadan Önceki Fiyat" doldurulur, seçilmeyenlerde boş bırakılır.
 */

require_once __DIR__ . '/products.php';
require_once __DIR__ . '/settings.php';
require_once __DIR__ . '/tariff.php';
require_once __DIR__ . '/sync.php';
require_once __DIR__ . '/cargo.php';
require_once __DIR__ . '/xlsx_write.php';

function campaign_norm(string $s): string {
    $s = str_replace(["İ", "I", "ı"], ["i", "i", "i"], $s);
    $s = mb_strtolower(trim($s), 'UTF-8');
    $s = str_replace(['ş', 'ğ', 'ü', 'ö', 'ç', 'â', 'î', 'û'], ['s', 'g', 'u', 'o', 'c', 'a', 'i', 'u'], $s);
    $s = preg_replace('/[^a-z0-9]+/', ' ', $s) ?? '';
    return trim(preg_replace('/\s+/', ' ', $s) ?? '');
}

function campaign_num(string $v): ?float {
    $v = trim($v);
    if ($v === '' || $v === '-' || mb_strtolower($v) === 'uygun değil') return null;
    $v = str_replace(['₺', 'TL', ' ', "\u{00A0}"], '', $v);
    if (str_contains($v, ',') && str_contains($v, '.')) {
        $v = str_replace('.', '', $v);
        $v = str_replace(',', '.', $v);
    } elseif (str_contains($v, ',')) {
        $v = str_replace(',', '.', $v);
    }
    return is_numeric($v) ? (float)$v : null;
}

/**
 * @return array{campaign_name:string, rows:array<int,array>, errors:array<int,string>}
 */
function campaign_parse(array $rows): array {
    $errors = [];
    $out = [];
    if (!$rows) return ['campaign_name' => '', 'rows' => [], 'errors' => ['Dosya boş.']];

    $headerIdx = null;
    foreach ($rows as $i => $r) {
        foreach ((array)$r as $c) {
            if (campaign_norm((string)$c) === 'barkod') { $headerIdx = $i; break 2; }
        }
    }
    if ($headerIdx === null) return ['campaign_name' => '', 'rows' => [], 'errors' => ['Başlık satırı bulunamadı (Barkod).']];

    $campaignName = '';
    if ($headerIdx > 0) {
        foreach ((array)$rows[$headerIdx - 1] as $c) {
            $v = trim((string)$c);
            if ($v !== '') { $campaignName = $v; break; }
        }
    }

    $map = [];
    foreach ((array)$rows[$headerIdx] as $j => $h) $map[campaign_norm((string)$h)] = $j;
    $col = static function (array $needles) use ($map): ?int {
        foreach ($needles as $n) if (isset($map[$n])) return $map[$n];
        foreach ($needles as $n) {
            foreach ($map as $h => $j) if ($h !== '' && str_contains($h, $n) && !str_contains($n, 'fiyat')) return $j;
        }
        return null;
    };
    $cBarcode = $col(['barkod']);
    $cTitle = $col(['urun adi']);
    $cCode = $col(['urun kodu']);
    $cCategory = $col(['kategori']);
    $cBrand = $col(['marka']);
    $cColor = $col(['renk']);
    $cSize = $col(['beden']);
    $cStockCode = $col(['stok kodu']);
    $cStock = $col(['mevcut stok']);
    $cCurrent = $col(['mevcut satis fiyati']);
    // Maksimum önce denenir; "maksimum" içermeyen sütun satıcı fiyatıdır.
    $cMax = null; $cSeller = null;
    foreach ($map as $h => $j) {
        if (str_contains($h, 'maksimum fiyat')) { $cMax = $j; break; }
    }
    if ($cMax === null) $cMax = $col(['kampanya maksimum fiyati', 'indirim maksimum fiyati', 'maksimum fiyat']);
    foreach ($map as $h => $j) {
        if (str_contains($h, 'onceki fiyat') && !str_contains($h, 'maksimum')) { $cSeller = $j; break; }
    }
    if ($cSeller === null) $cSeller = $col(['kampanya fiyati']);
    $cListing = $col(['listingid', 'listing id']);

    if ($cBarcode === null || $cMax === null) {
        return ['campaign_name' => $campaignName, 'rows' => [], 'errors' => ['Barkod veya maksimum fiyat sütunu bulunamadı.']];
    }

    $rowNo = 0;
    foreach (array_slice($rows, $headerIdx + 1) as $r) {
        $rowNo++;
        $barcode = trim((string)($r[$cBarcode] ?? ''));
        if ($barcode === '') continue;
        $max = campaign_num((string)($r[$cMax] ?? ''));
        $current = $cCurrent !== null ? campaign_num((string)($r[$cCurrent] ?? '')) : null;
        if ($max === null) { $errors[] = $barcode . ': maksimum fiyat okunamadı'; continue; }
        $out[] = [
            'row_no' => $rowNo,
            'barcode' => $barcode,
            'title' => $cTitle !== null ? trim((string)($r[$cTitle] ?? '')) : '',
            'product_code' => $cCode !== null ? trim((string)($r[$cCode] ?? '')) : '',
            'category' => $cCategory !== null ? trim((string)($r[$cCategory] ?? '')) : '',
            'brand' => $cBrand !== null ? trim((string)($r[$cBrand] ?? '')) : '',
            'color' => $cColor !== null ? trim((string)($r[$cColor] ?? '')) : '',
            'size' => $cSize !== null ? trim((string)($r[$cSize] ?? '')) : '',
            'stock_code' => $cStockCode !== null ? trim((string)($r[$cStockCode] ?? '')) : '',
            'stock' => $cStock !== null ? campaign_num((string)($r[$cStock] ?? '')) : null,
            'current_price' => $current,
            'max_price' => $max,
            'seller_price' => $cSeller !== null ? campaign_num((string)($r[$cSeller] ?? '')) : $max,
            'listing_id' => $cListing !== null ? trim((string)($r[$cListing] ?? '')) : '',
        ];
    }
    return ['campaign_name' => $campaignName, 'rows' => $out, 'errors' => $errors];
}

/** @return array{ok:bool, upload_id?:int, rows?:int, error?:string} */
function campaign_import(PDO $db, int $userId, array $parsed, string $fileName = '', string $marketplace = 'trendyol'): array {
    $marketplace = $marketplace === 'hepsiburada' ? 'hepsiburada' : 'trendyol';
    $rows = $parsed['rows'] ?? [];
    if (!$rows) return ['ok' => false, 'error' => 'Anlaşılır ürün satırı bulunamadı.'];
    $name = (string)($parsed['campaign_name'] ?? '');
    $settings = settings_get($db, $userId);
    $rates = cargo_rates_load($db, $userId, $marketplace);
    $products = products_by_barcode($db, $userId, $marketplace);

    $own = !$db->inTransaction();
    if ($own) $db->beginTransaction();
    try {
        $db->prepare("UPDATE promo_uploads SET is_active = 0 WHERE user_id = ? AND file_type = 'campaign'")->execute([$userId]);
        $ins = $db->prepare("INSERT INTO promo_uploads (user_id, marketplace, file_type, period_start, period_end, file_name, campaign_name, row_count, error_count, is_active)
            VALUES (?, ?, 'campaign', NULL, NULL, ?, ?, ?, ?, 1)");
        $ins->execute([$userId, $marketplace, $fileName, $name, count($rows), count((array)($parsed['errors'] ?? []))]);
        $uploadId = (int)$db->lastInsertId();

        $rowIns = $db->prepare('INSERT INTO promo_campaign
            (upload_id, user_id, row_no, barcode, title, product_code, category, brand, color, size, stock_code,
             stock, current_price, max_price, seller_price, listing_id, cost, kdv, cost_vat, desi, commission_rate, profit, margin)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
        foreach ($rows as $r) {
            $p = $products[(string)$r['barcode']] ?? null;
            $profit = null; $margin = null; $rate = null; $cost = null; $kdv = null; $cvat = null; $desi = null;
            if ($p !== null) {
                $cost = $p['cost']; $kdv = $p['vat_rate']; $cvat = $p['cost_vat_rate']; $desi = $p['desi'];
                $rate = $p['commission_rate'];
                $hit = tariff_lookup($db, $userId, $marketplace, (string)$r['barcode'], (float)$r['max_price']);
                if ($hit !== null) $rate = (float)$hit['rate'];
                if ($cost !== null && $rate !== null) {
                    $prod = [
                        'price' => (float)$r['max_price'], 'cost' => (float)$cost, 'commission_rate' => (float)$rate,
                        'kdv' => $kdv, 'cost_vat' => $cvat, 'desi' => $desi,
                        'delivery_type' => $p['delivery_type'] ?? 'standart',
                        'extra_expense' => $p['extra_expense'] ?? 0,
                        'extra_expense_pct' => $p['extra_expense_pct'] ?? 0,
                    ];
                    $calc = product_profit($prod, $marketplace, $rates);
                    if ($calc !== null) { $profit = $calc['profit']; $margin = $calc['margin']; }
                }
            }
            $rowIns->execute([
                $uploadId, $userId, (int)$r['row_no'], (string)$r['barcode'], (string)$r['title'], (string)$r['product_code'],
                (string)$r['category'], (string)$r['brand'], (string)$r['color'], (string)$r['size'], (string)$r['stock_code'],
                $r['stock'], $r['current_price'], $r['max_price'], $r['seller_price'], (string)$r['listing_id'],
                $cost, $kdv, $cvat, $desi, $rate, $profit, $margin,
            ]);
        }
        if ($own) $db->commit();
    } catch (Throwable $e) {
        if ($own && $db->inTransaction()) $db->rollBack();
        return ['ok' => false, 'error' => 'Kayıt hatası: ' . $e->getMessage()];
    }
    return ['ok' => true, 'upload_id' => $uploadId, 'rows' => count($rows)];
}

function campaign_current_upload(PDO $db, int $uid): ?array {
    $st = $db->prepare("SELECT * FROM promo_uploads WHERE user_id = ? AND file_type = 'campaign' AND is_active = 1 ORDER BY id DESC LIMIT 1");
    $st->execute([$uid]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r === false ? null : $r;
}

function campaign_rows(PDO $db, int $uploadId): array {
    $st = $db->prepare('SELECT * FROM promo_campaign WHERE upload_id = ? ORDER BY row_no');
    $st->execute([$uploadId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Trendyol'a yüklenecek dosyayı üretir: seçilenlerde "İndirim Uygulanmadan Önceki Fiyat" dolar.
 * @param array<string,bool> $selected barcode => true
 * @param array<string,float> $prices barcode => satıcı fiyatı
 */
function campaign_export_xlsx(string $path, string $campaignName, array $rows, array $selected, array $prices): bool {
    $out = [];
    $top = array_fill(0, 13, '');
    $top[10] = $campaignName;
    $top[11] = $campaignName;
    $out[] = $top;
    $out[] = ['Barkod', 'Ürün Adı', 'Ürün Kodu', 'Kategori', 'Marka', 'Renk', 'Beden', 'Stok Kodu',
        'Mevcut Stok', 'Mevcut Satış Fiyatı', 'İndirim Uygulanmadan Önceki Maksimum Fiyat',
        'İndirim Uygulanmadan Önceki Fiyat', 'ListingId'];
    foreach ($rows as $r) {
        $bc = (string)$r['barcode'];
        $sell = null;
        if (isset($selected[$bc])) {
            $sell = $prices[$bc] ?? ($r['seller_price'] !== null ? (float)$r['seller_price'] : (float)$r['max_price']);
            if ($sell > (float)$r['max_price'] + 0.001) $sell = (float)$r['max_price'];
        }
        $out[] = [
            $bc, (string)$r['title'], (string)$r['product_code'], (string)$r['category'], (string)$r['brand'],
            (string)$r['color'], (string)$r['size'], (string)$r['stock_code'],
            $r['stock'] !== null ? (float)$r['stock'] : '', $r['current_price'] !== null ? (float)$r['current_price'] : '',
            (float)$r['max_price'], $sell !== null ? $sell : '', (string)$r['listing_id'],
        ];
    }
    return xlsx_write($path, $out, 'Kampanya');
}
