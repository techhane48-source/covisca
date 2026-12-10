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

    // Melontik'in kabul ettiği format: "Kampanya Maksimum Fiyatı" sütunu şart.
    // (Senin gönderdiğin "İndirim Uygulanmadan Önceki Maksimum Fiyat" dosyası melontik tarafından reddediliyor.)
    $cMax = null;
    foreach ($map as $h => $j) {
        if (str_contains($h, 'kampanya maksimum fiyati') || str_contains($h, 'maksimum girebilecegin fiyat')) { $cMax = $j; break; }
    }
    if ($cMax === null) {
        return [
            'campaign_name' => $campaignName,
            'rows' => [],
            'errors' => ['Bu dosya kampanya Excel’i değil: "Kampanya Maksimum Fiyatı" veya "Maksimum Girebileceğin Fiyat" sütunu yok. Trendyol’dan Kampanyalar → Ürün Ekle → Excel ile Toplu Ekle → Excel Oluştur dosyasını indir.'],
        ];
    }

    $col = static function (array $needles) use ($map): ?int {
        foreach ($needles as $n) if (isset($map[$n])) return $map[$n];
        foreach ($needles as $n) {
            foreach ($map as $h => $j) if ($h !== '' && str_contains($h, $n) && !str_contains($n, 'fiyat')) return $j;
        }
        return null;
    };
    $cBarcode = $col(['barkod']);
    $cTitle = $col(['urun adi']);
    $cCode = $col(['urun kodu', 'model kodu']);
    $cCategory = $col(['kategori']);
    $cBrand = $col(['marka']);
    $cColor = $col(['renk']);
    $cSize = $col(['beden']);
    $cStockCode = $col(['stok kodu']);
    $cStock = $col(['mevcut stok', 'stok']);
    $cCurrent = $col(['mevcut satis fiyati', 'guncel satis fiyati', 'trendyol satis fiyati']);
    $cSeller = $col(['kampanya indirimi oncesi fiyat', 'kampanya fiyati']);
    $cListing = $col(['listingid', 'listing id']);

    $headers = array_map(static fn($v) => (string)$v, (array)$rows[$headerIdx]);
    $top = $headerIdx > 0
        ? array_map(static fn($v) => (string)$v, array_pad((array)$rows[$headerIdx - 1], count($headers), ''))
        : array_fill(0, count($headers), '');
    $top = array_slice($top, 0, count($headers));
    $priceCol = $cSeller ?? $cMax;
    if ($cBarcode === null) {
        return ['campaign_name' => $campaignName, 'rows' => [], 'errors' => ['Barkod sütunu bulunamadı.']];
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
            'raw' => array_map(static fn($v) => (string)$v, array_pad((array)$r, count($headers), '')),
        ];
    }
    return ['campaign_name' => $campaignName, 'headers' => $headers, 'top' => $top, 'price_col' => $priceCol, 'rows' => $out, 'errors' => $errors];
}

/** Kampanya indirimi uygulanmış hesaplama fiyatı. */
function campaign_effective_price(float $price, string $type, float $condition, float $reward): float {
    if ($reward <= 0) return $price;
    switch ($type) {
        case 'fixed_cart_discount':
            return $condition > 0 && $price >= $condition ? max(0.0, $price - $reward) : $price;
        case 'percentage_cart_discount':
            return $condition > 0 && $price >= $condition ? max(0.0, $price * (1 - $reward / 100)) : $price;
        case 'fixed_item_discount':
            return max(0.0, $price - $reward);
        case 'percentage_item_discount':
            return max(0.0, $price * (1 - $reward / 100));
        default:
            return $price;
    }
}

/** Dosya/kampanya adından indirim parametrelerini tahmin eder. */
function campaign_guess_params(string $name): array {
    $n = campaign_norm($name);
    $cond = 0.0; $reward = 0.0;
    if (preg_match('/(\d+(?:[.,]\d+)?)\s*tl\s*uzerine\s*(\d+(?:[.,]\d+)?)\s*tl/', $n, $m)) {
        $cond = (float)str_replace(',', '.', $m[1]);
        $reward = (float)str_replace(',', '.', $m[2]);
        return ['type' => 'fixed_cart_discount', 'condition' => $cond, 'reward' => $reward];
    }
    if (preg_match('/(\d+(?:[.,]\d+)?)\s*tl\s*uzerine\s*%\s*(\d+(?:[.,]\d+)?)/', $n, $m)) {
        $cond = (float)str_replace(',', '.', $m[1]);
        $reward = (float)str_replace(',', '.', $m[2]);
        return ['type' => 'percentage_cart_discount', 'condition' => $cond, 'reward' => $reward];
    }
    if (preg_match('/%\s*(\d+(?:[.,]\d+)?)/', $n, $m)) {
        return ['type' => 'percentage_item_discount', 'condition' => 0.0, 'reward' => (float)str_replace(',', '.', $m[1])];
    }
    return ['type' => 'fixed_cart_discount', 'condition' => 0.0, 'reward' => 0.0];
}

/** @return array{ok:bool, upload_id?:int, rows?:int, error?:string} */
function campaign_import(PDO $db, int $userId, array $parsed, string $fileName = '', string $marketplace = 'trendyol', array $promo = []): array {
    $marketplace = $marketplace === 'hepsiburada' ? 'hepsiburada' : 'trendyol';
    $rows = $parsed['rows'] ?? [];
    if (!$rows) return ['ok' => false, 'error' => 'Anlaşılır ürün satırı bulunamadı.'];
    $name = (string)($parsed['campaign_name'] ?? '');
    if ($name === '' && $fileName !== '') $name = pathinfo($fileName, PATHINFO_FILENAME);
    $promoType = (string)($promo['type'] ?? 'fixed_cart_discount');
    if (!in_array($promoType, ['fixed_cart_discount', 'percentage_cart_discount', 'fixed_item_discount', 'percentage_item_discount'], true)) {
        $promoType = 'fixed_cart_discount';
    }
    $condition = max(0.0, (float)($promo['condition'] ?? 0));
    $reward = max(0.0, (float)($promo['reward'] ?? 0));
    $settings = settings_get($db, $userId);
    $rates = cargo_rates_load($db, $userId, $marketplace);
    $products = products_by_barcode($db, $userId, $marketplace);

    $own = !$db->inTransaction();
    if ($own) $db->beginTransaction();
    try {
        $db->prepare("UPDATE promo_uploads SET is_active = 0 WHERE user_id = ? AND file_type = 'campaign'")->execute([$userId]);
        $ins = $db->prepare("INSERT INTO promo_uploads (user_id, marketplace, file_type, period_start, period_end, file_name, campaign_name, headers_json, top_json, price_col, promo_type, promo_condition, promo_reward, row_count, error_count, is_active)
            VALUES (?, ?, 'campaign', NULL, NULL, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1)");
        $ins->execute([
            $userId, $marketplace, $fileName, $name,
            json_encode(array_values((array)($parsed['headers'] ?? [])), JSON_UNESCAPED_UNICODE),
            json_encode(array_values((array)($parsed['top'] ?? [])), JSON_UNESCAPED_UNICODE),
            (int)($parsed['price_col'] ?? 0),
            $promoType, $condition, $reward,
            count($rows), count((array)($parsed['errors'] ?? [])),
        ]);
        $uploadId = (int)$db->lastInsertId();

        $rowIns = $db->prepare('INSERT INTO promo_campaign
            (upload_id, user_id, row_no, barcode, title, product_code, category, brand, color, size, stock_code,
             stock, current_price, max_price, seller_price, listing_id, cost, kdv, cost_vat, desi, commission_rate, profit, margin, calc_price, raw_json)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
        foreach ($rows as $r) {
            $calcPrice = campaign_effective_price((float)$r['max_price'], $promoType, $condition, $reward);
            $p = $products[(string)$r['barcode']] ?? null;
            $profit = null; $margin = null; $rate = null; $cost = null; $kdv = null; $cvat = null; $desi = null;
            if ($p !== null) {
                $cost = $p['cost']; $kdv = $p['vat_rate']; $cvat = $p['cost_vat_rate']; $desi = $p['desi'];
                $rate = $p['commission_rate'];
                $hit = tariff_lookup($db, $userId, $marketplace, (string)$r['barcode'], $calcPrice);
                if ($hit !== null) $rate = (float)$hit['rate'];
                if ($cost !== null && $rate !== null) {
                    $prod = [
                        'price' => $calcPrice, 'cost' => (float)$cost, 'commission_rate' => (float)$rate,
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
                $cost, $kdv, $cvat, $desi, $rate, $profit, $margin, $calcPrice,
                json_encode(array_values((array)($r['raw'] ?? [])), JSON_UNESCAPED_UNICODE),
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
 * Trendyol'a yüklenecek dosyayı üretir: yüklenen dosyanın başlık/üst satırı ve sütunları korunur;
 * seçilenlerde fiyat sütunu doldurulur, seçilmeyenlerde boş bırakılır.
 * @param array<int,string> $headers
 * @param array<int,string> $top
 * @param array<string,bool> $selected barcode => true
 * @param array<string,float> $prices barcode => satıcı fiyatı
 */
function campaign_export_xlsx(string $path, string $campaignName, array $headers, array $top, int $priceCol, array $rows, array $selected, array $prices, bool $onlySelected = true): bool {
    $headers = array_values($headers);
    $headers[] = 'Kar Tutarı';
    $headers[] = 'Kar/Satış Fiyatı (%)';
    $n = count($headers);
    $priceCol = max(0, min($n - 3, $priceCol));
    $numericCols = [];
    foreach ($headers as $i => $h) {
        $hn = campaign_norm($h);
        if (str_contains($hn, 'stok') || str_contains($hn, 'fiyat') || str_contains($hn, 'kar')) $numericCols[$i] = true;
    }

    $topRow = array_pad(array_slice(array_values($top), 0, $n - 2), $n - 2, '');
    $hasTop = false;
    foreach ($topRow as $v) if (trim((string)$v) !== '') { $hasTop = true; break; }
    if ($hasTop && trim((string)($topRow[$priceCol] ?? '')) === '') $topRow[$priceCol] = $campaignName;
    $topRow = array_pad($topRow, $n, '');
    $out = [];
    if ($hasTop) $out[] = $topRow;
    $out[] = $headers;

    foreach ($rows as $r) {
        $bc = (string)$r['barcode'];
        $isSelected = isset($selected[$bc]);
        if ($onlySelected && !$isSelected) continue;
        $raw = json_decode((string)($r['raw_json'] ?? '[]'), true);
        if (!is_array($raw)) $raw = [];
        $raw = array_pad(array_slice(array_values($raw), 0, $n - 2), $n - 2, '');
        $sell = null;
        if ($isSelected) {
            $sell = $prices[$bc] ?? ($r['seller_price'] !== null ? (float)$r['seller_price'] : (float)$r['max_price']);
            if ($sell > (float)$r['max_price'] + 0.001) $sell = (float)$r['max_price'];
        }
        $raw[$priceCol] = $sell !== null ? $sell : '';
        foreach ($raw as $i => $v) {
            if (isset($numericCols[$i]) && $v !== '' && $v !== null) {
                $num = campaign_num((string)$v);
                if ($num !== null) $raw[$i] = $num;
            }
        }
        // Melontik çıktısı: kâr sütunları yalnız seçilen satırlarda dolu.
        $raw[] = $isSelected && $r['profit'] !== null ? round((float)$r['profit'], 2) : '';
        $raw[] = $isSelected && $r['margin'] !== null ? round((float)$r['margin'], 2) : '';
        $out[] = $raw;
    }
    return xlsx_write($path, $out, 'Kampanya');
}
