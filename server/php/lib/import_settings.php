<?php
declare(strict_types=1);

/*
 * covisca — melontik "Ürün Ayarları → Excel Dosyasını İndir" çıktısını içe aktarır.
 * Sütunlar (başlık satırı): Barkod, Model Kodu, Stok kodu, Kategori İsmi, Ürün Adı,
 * Trendyol Satış Fiyatı, Stok, Ürün Maliyeti (KDV Dahil), Maliyet KDV Oranı, Para Birimi,
 * Ürün Desisi, Teslimat Tipi, Ekstra Maliyet (%), Ekstra Maliyet (TL), Renk, Beden, Marka
 *
 * Kural: yalnızca maliyet/desi/KDV güncellenir. Boş maliyet mevcut değeri SİLMEZ
 * (melontik'te maliyeti boş ürünler de dışa aktarılır; kullanıcı girdisini ezmeyiz).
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

/**
 * @return array{updated:int, missing:int, skipped:int, with_cost:int, with_desi:int}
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
        foreach ($map as $h => $j) {
            if (strpos($h, $needle) !== false) return $j;
        }
        return null;
    };

    $cBarcode = $col('barkod');
    $cCost = $col('ürün maliyeti');
    $cCostVat = $col('maliyet kdv');
    $cDesi = $col('ürün desisi');
    if ($cBarcode === null || $cCost === null || $cDesi === null) {
        throw new RuntimeException('Excel sütunları eksik (Barkod / Ürün Maliyeti / Ürün Desisi).');
    }

    $num = static function (string $v): ?float {
        $v = trim(str_replace(["\u{00A0}", ' '], '', $v));
        if ($v === '') return null;
        $v = str_replace(',', '.', $v);
        return is_numeric($v) ? (float)$v : null;
    };

    $upd = $db->prepare("UPDATE products SET cost = ?, cost_vat = ?, desi = ?, updated_at = datetime('now')
                         WHERE user_id = ? AND marketplace = ? AND barcode = ?");

    $exists = $db->prepare('SELECT 1 FROM products WHERE user_id = ? AND marketplace = ? AND barcode = ?');

    $updated = 0;
    $missing = 0;
    $skipped = 0;
    $withCost = 0;
    $withDesi = 0;

    $db->beginTransaction();
    try {
        foreach (array_slice($rows, $headerIdx + 1) as $r) {
            $barcode = trim((string)($r[$cBarcode] ?? ''));
            if ($barcode === '') { $skipped++; continue; }

            $cost = $num((string)($r[$cCost] ?? ''));
            $costVat = $cCostVat !== null ? $num((string)($r[$cCostVat] ?? '')) : null;
            $desi = $num((string)($r[$cDesi] ?? ''));

            if ($cost === null && $desi === null) { $skipped++; continue; }

            $exists->execute([$userId, $marketplace, $barcode]);
            if (!$exists->fetchColumn()) { $missing++; continue; }

            // Mevcut değerleri koru: boş gelen alan NULL ile ezilmesin.
            $cur = $db->prepare('SELECT cost, cost_vat, desi FROM products WHERE user_id = ? AND marketplace = ? AND barcode = ?');
            $cur->execute([$userId, $marketplace, $barcode]);
            $c = $cur->fetch(PDO::FETCH_ASSOC) ?: [];
            $newCost = $cost !== null ? $cost : ($c['cost'] ?? null);
            $newVat = $costVat !== null ? $costVat : ($c['cost_vat'] ?? null);
            $newDesi = $desi !== null ? $desi : ($c['desi'] ?? null);

            $upd->execute([$newCost, $newVat, $newDesi, $userId, $marketplace, $barcode]);
            // Güncel maliyeti tarihli geçmişe yaz (bundan sonraki siparişler bunu kullanır).
            if ($newCost !== null) {
                cost_history_record($db, $userId, $marketplace, $barcode, (float)$newCost);
            }
            $updated++;
            if ($cost !== null) $withCost++;
            if ($desi !== null) $withDesi++;
        }
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }

    return ['updated' => $updated, 'missing' => $missing, 'skipped' => $skipped,
            'with_cost' => $withCost, 'with_desi' => $withDesi];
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
