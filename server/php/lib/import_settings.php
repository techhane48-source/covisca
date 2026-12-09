<?php
declare(strict_types=1);

/*
 * covisca — melontik "Ürün Ayarları → Excel Dosyasını İndir" çıktısını içe aktarır.
 * Sütunlar (başlık satırı): Barkod, Model Kodu, Stok kodu, Kategori İsmi, Ürün Adı,
 * Trendyol Satış Fiyatı, Stok, Ürün Maliyeti (KDV Dahil), Maliyet KDV Oranı, Para Birimi,
 * Ürün Desisi, Teslimat Tipi, Ekstra Maliyet (%), Ekstra Maliyet (TL), Renk, Beden, Marka
 *
 * Kural: boş hücre mevcut değeri SİLMEZ (melontik'te maliyeti boş ürünler de dışa aktarılır;
 * kullanıcı girdisini ezmeyiz). Yalnız dolu hücreler yazılır.
 */

require_once __DIR__ . '/xlsx.php';
require_once __DIR__ . '/products.php';

/** Metni normalize eder: boşlukları tekleştirir, küçük harfe çevirir (başlık eşleme için). */
function import_norm_header(string $s): string {
    $s = str_replace(["\u{00A0}", 'İ', 'I'], [' ', 'i', 'i'], $s);
    $s = mb_strtolower(trim($s));
    $s = preg_replace('/\s+/u', ' ', $s);
    return (string)$s;
}

/** Melontik "Teslimat Tipi" metnini iç anahtara çevirir. */
function import_delivery_type(string $raw): ?string {
    $n = import_norm_header($raw);
    if ($n === '') return null;
    if (str_contains($n, 'hızlı') || str_contains($n, 'hizli')) return 'hizli';
    if (str_contains($n, 'bugün') || str_contains($n, 'bugun')) return 'bugun';
    if (str_contains($n, 'standart')) return 'standart';
    return null;
}

/**
 * @return array{updated:int, missing:int, skipped:int, with_cost:int, with_desi:int,
 *               with_stock:int, with_delivery:int, with_extra:int}
 */
function import_product_settings(PDO $db, int $userId, string $path, string $marketplace = 'trendyol'): array {
    $marketplace = $marketplace === 'hepsiburada' ? 'hepsiburada' : 'trendyol';
    $rows = xlsx_read_rows($path);

    // Başlık satırını bul (ilk sütunu "barkod" olan satır).
    $headerIdx = null;
    foreach ($rows as $i => $r) {
        if (isset($r[0]) && import_norm_header((string)$r[0]) === 'barkod') {
            $headerIdx = $i;
            break;
        }
    }
    if ($headerIdx === null) {
        throw new RuntimeException('Excel başlık satırı (Barkod) bulunamadı.');
    }

    $map = [];
    foreach ($rows[$headerIdx] as $j => $h) {
        $map[import_norm_header((string)$h)] = $j;
    }
    $col = static function (string $needle) use ($map): ?int {
        // Önce TAM eşleşme (ör. "Stok" ≠ "Stok kodu"), sonra içeren.
        if (isset($map[$needle])) return $map[$needle];
        foreach ($map as $h => $j) {
            if (strpos($h, $needle) !== false) return $j;
        }
        return null;
    };

    $cBarcode = $col('barkod');
    $cCost = $col('ürün maliyeti');
    $cCostVat = $col('maliyet kdv');
    $cDesi = $col('ürün desisi');
    $cStock = $col('stok');
    $cStockCode = $col('stok kodu');
    $cModel = $col('model kodu');
    $cBrand = $col('marka');
    $cColor = $col('renk');
    $cSize = $col('beden');
    $cDelivery = $col('teslimat');
    $cExtraTl = $col('ekstra maliyet (tl)');
    $cExtraPct = $col('ekstra maliyet (%)');
    $cMinQty = $col('minimum sipariş');
    if ($cMinQty === null) $cMinQty = $col('min sipariş');
    if ($cBarcode === null || $cCost === null || $cDesi === null) {
        throw new RuntimeException('Excel sütunları eksik (Barkod / Ürün Maliyeti / Ürün Desisi).');
    }

    $num = static function (string $v): ?float {
        $v = trim(str_replace(["\u{00A0}", ' '], '', $v));
        if ($v === '') return null;
        $v = str_replace(',', '.', $v);
        return is_numeric($v) ? (float)$v : null;
    };

    $upd = $db->prepare("UPDATE products SET cost = ?, cost_vat = ?, desi = ?, stock = ?, model_code = ?, stock_code = ?,
                                brand = ?, color = ?, size = ?,
                                delivery_type = ?, extra_expense = ?, extra_expense_pct = ?, min_order_quantity = ?, updated_at = datetime('now')
                         WHERE user_id = ? AND marketplace = ? AND barcode = ?");

    $cur = $db->prepare('SELECT cost, cost_vat, desi, stock, model_code, stock_code, brand, color, size, delivery_type, extra_expense, extra_expense_pct, min_order_quantity
                         FROM products WHERE user_id = ? AND marketplace = ? AND barcode = ?');

    $updated = 0;
    $missing = 0;
    $skipped = 0;
    $withCost = 0;
    $withDesi = 0;
    $withStock = 0;
    $withDelivery = 0;
    $withExtra = 0;

    $db->beginTransaction();
    try {
        foreach (array_slice($rows, $headerIdx + 1) as $r) {
            $barcode = trim((string)($r[$cBarcode] ?? ''));
            if ($barcode === '') { $skipped++; continue; }

            $cost = $num((string)($r[$cCost] ?? ''));
            $costVat = $cCostVat !== null ? $num((string)($r[$cCostVat] ?? '')) : null;
            $desi = $num((string)($r[$cDesi] ?? ''));
            $stock = $cStock !== null ? $num((string)($r[$cStock] ?? '')) : null;
            $model = $cModel !== null ? trim((string)($r[$cModel] ?? '')) : '';
            $stockCode = $cStockCode !== null ? trim((string)($r[$cStockCode] ?? '')) : '';
            $brand = $cBrand !== null ? trim((string)($r[$cBrand] ?? '')) : '';
            $color = $cColor !== null ? trim((string)($r[$cColor] ?? '')) : '';
            $size = $cSize !== null ? trim((string)($r[$cSize] ?? '')) : '';
            $delivery = $cDelivery !== null ? import_delivery_type((string)($r[$cDelivery] ?? '')) : null;
            $extra = $cExtraTl !== null ? $num((string)($r[$cExtraTl] ?? '')) : null;
            $extraPct = $cExtraPct !== null ? $num((string)($r[$cExtraPct] ?? '')) : null;
            $minQty = $cMinQty !== null ? $num((string)($r[$cMinQty] ?? '')) : null;

            // Hiçbir alan dolu değilse satırı atla.
            if ($cost === null && $desi === null && $stock === null && $model === '' && $delivery === null
                && $extra === null && $extraPct === null && $minQty === null
                && $stockCode === '' && $brand === '' && $color === '' && $size === '') {
                $skipped++;
                continue;
            }

            $cur->execute([$userId, $marketplace, $barcode]);
            $c = $cur->fetch(PDO::FETCH_ASSOC);
            if (!$c) { $missing++; continue; }

            // Mevcut değerleri koru: boş gelen alan ezilmez.
            $newCost = $cost !== null ? $cost : ($c['cost'] ?? null);
            $newVat = $costVat !== null ? $costVat : ($c['cost_vat'] ?? null);
            $newDesi = $desi !== null ? $desi : ($c['desi'] ?? null);
            $newStock = $stock !== null ? $stock : ($c['stock'] ?? null);
            $newModel = $model !== '' ? $model : ($c['model_code'] ?? null);
            $newStockCode = $stockCode !== '' ? $stockCode : ($c['stock_code'] ?? null);
            $newBrand = $brand !== '' ? $brand : ($c['brand'] ?? null);
            $newColor = $color !== '' ? $color : ($c['color'] ?? null);
            $newSize = $size !== '' ? $size : ($c['size'] ?? null);
            $newDelivery = $delivery !== null ? $delivery : ($c['delivery_type'] ?? 'standart');
            $newExtra = $extra !== null ? $extra : ($c['extra_expense'] ?? 0);
            $newExtraPct = $extraPct !== null ? $extraPct : ($c['extra_expense_pct'] ?? 0);
            $newMinQty = $minQty !== null ? max(1, (int)round($minQty)) : (int)($c['min_order_quantity'] ?? 1);
            // Melontik: sabit TL ile yüzde birbirini dışlar.
            if ($extra !== null && $extra > 0) $newExtraPct = 0;
            if ($extraPct !== null && $extraPct > 0) $newExtra = 0;

            $upd->execute([$newCost, $newVat, $newDesi, $newStock, $newModel, $newStockCode, $newBrand, $newColor, $newSize,
                $newDelivery, $newExtra, $newExtraPct, $newMinQty, $userId, $marketplace, $barcode]);

            // Güncel maliyeti tarihli geçmişe yaz (yeni siparişler bunu kullanır).
            if ($newCost !== null && $cost !== null) {
                cost_history_record($db, $userId, $marketplace, $barcode, (float)$newCost);
            }
            if ($extra !== null && $extra > 0 && abs((float)$newExtra - (float)($c['extra_expense'] ?? 0)) >= 0.005) {
                extra_history_record($db, $userId, $marketplace, $barcode, (float)$newExtra, 'fixed');
            } elseif ($extraPct !== null && $extraPct > 0) {
                extra_history_record($db, $userId, $marketplace, $barcode, (float)$newExtraPct, 'pct');
            }

            $updated++;
            if ($cost !== null) $withCost++;
            if ($desi !== null) $withDesi++;
            if ($stock !== null) $withStock++;
            if ($delivery !== null) $withDelivery++;
            if ($extra !== null || $extraPct !== null) $withExtra++;
        }
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }

    return ['updated' => $updated, 'missing' => $missing, 'skipped' => $skipped,
            'with_cost' => $withCost, 'with_desi' => $withDesi, 'with_stock' => $withStock,
            'with_delivery' => $withDelivery, 'with_extra' => $withExtra];
}

/**
 * Desi bandlarını 1..maxDesi tam tabloya açar ve kargo anlaşması olarak kaydeder.
 * @param array{0..n: array{from:int, to:int, fee:float}} $bands
 */
function import_cargo_rate_bands(PDO $db, int $userId, array $bands, string $marketplace = 'trendyol'): int {
    $max = 0;
    foreach ($bands as $b) {
        $max = max($max, (int)$b['to']);
    }
    $rates = [];
    for ($d = 1; $d <= $max; $d++) {
        foreach ($bands as $b) {
            if ($d >= (int)$b['from'] && $d <= (int)$b['to']) {
                $rates[$d] = (float)$b['fee'];
                break;
            }
        }
    }
    return cargo_rates_save($db, $userId, $rates, $marketplace);
}
