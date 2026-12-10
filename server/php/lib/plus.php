<?php
declare(strict_types=1);

/*
 * covisca — Plus Komisyon Tarifesi Excel içe aktarma ve dışa aktarma.
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/csv.php';

function plus_norm(string $s): string {
    return mb_strtoupper(trim(preg_replace('/\s+/u', ' ', $s) ?? ''), 'UTF-8');
}

/** @return array{items:array, errors:array} */
function plus_parse_rows(array $rows): array {
    if (!$rows) return ['items' => [], 'errors' => ['Dosya boş.']];
    $header = [];
    foreach ((array)$rows[0] as $i => $cell) {
        $h = plus_norm((string)$cell);
        if ($h !== '' && !isset($header[$h])) $header[$h] = (int)$i;
    }
    $col = static fn(string $n): ?int => $header[plus_norm($n)] ?? null;
    $get = static fn(array $r, ?int $i): string => $i === null ? '' : trim((string)($r[$i] ?? ''));
    $num = static function (array $r, ?int $i): ?float {
        $v = trim((string)($r[$i] ?? ''));
        return $v === '' ? null : csv_parse_number($v);
    };

    $cBarcode = $col('Barkod');
    if ($cBarcode === null) return ['items' => [], 'errors' => ['Barkod sütunu yok.']];

    $items = [];
    $errors = [];
    $seen = [];
    foreach (array_slice($rows, 1) as $n => $row) {
        if (!is_array($row)) continue;
        $b = $get($row, $cBarcode);
        if ($b === '' || isset($seen[$b])) continue;
        $seen[$b] = true;

        $items[] = [
            'barcode' => $b,
            'product_id' => $get($row, $col('Ürün Id')),
            'sku' => $get($row, $col('Satıcı Stok Kodu')),
            'size' => $get($row, $col('Beden')),
            'model_code' => $get($row, $col('Model Kodu')),
            'title' => $get($row, $col('Ürün İsmi')),
            'category' => $get($row, $col('Kategori')),
            'brand' => $get($row, $col('Marka')),
            'stock' => $num($row, $col('Stok')),
            'current_tsf' => $num($row, $col('Güncel TSF')),
            'commission_base' => $num($row, $col('Komisyona Esas Fiyat')),
            'current_commission' => $num($row, $col('Güncel Komisyon')),
            'plus_cap' => $num($row, $col('Plus Fiyat Üst Limiti')),
            'period_text' => $get($row, $col('Tarih Aralığı (7 Gün)')),
            'plus_commission' => $num($row, $col('Plus Komisyon Teklifi')),
            'plus_base' => $num($row, $col('Plus Komisyona Esas Fiyatı')),
            'shown_price' => $num($row, $col('Müşterinin Gördüğü Güncel Fiyat')),
            'plus_shown_price' => $num($row, $col('Plus Müşterinin Gördüğü Fiyat')),
            'promotions' => $get($row, $col('Güncel Uygulanan Promosyonlar')),
            'plus_selection' => $get($row, $col('Plus Fiyat Seçimi')),
            'tariff_selection' => $get($row, $col('Tarife Seçimi')),
            'calculated_commission' => $num($row, $col('Hesaplanan Komisyon (7 Gün)')),
            'cancelled' => $get($row, $col('İptal')),
            'external_id' => $get($row, $col('External Id')),
            'tariff_group' => $get($row, $col('Tarife Grubu')),
            'row_no' => $n + 2,
        ];
    }
    return ['items' => $items, 'errors' => $errors];
}

/**
 * Plus ekranında seçilebilecek fiyat: Trendyol kuralı gereği "Plus Fiyat Seçimi"
 * "Plus Fiyat Üst Limiti"nden büyük olamaz. Mevcut Plus fiyatı limitin üstündeyse
 * en yüksek geçerli fiyat = üst limit kullanılır.
 */
function plus_candidate_price(array $row): ?float {
    $shown = isset($row['plus_shown_price']) && $row['plus_shown_price'] !== null ? (float)$row['plus_shown_price'] : null;
    $cap = isset($row['plus_cap']) && $row['plus_cap'] !== null ? (float)$row['plus_cap'] : null;
    if ($shown !== null && $cap !== null) return min($shown, $cap);
    return $shown ?? $cap;
}

/** @return array{ok:bool, upload_id?:int, rows?:int, error?:string} */
function plus_import(PDO $db, int $userId, array $parsed, string $fileName = ''): array {    $items = $parsed['items'] ?? [];
    if (!$items) return ['ok' => false, 'error' => 'Geçerli satır yok.'];
    $db->beginTransaction();
    try {
        $db->prepare("UPDATE promo_uploads SET is_active = 0 WHERE user_id = ? AND marketplace = 'trendyol' AND file_type = 'plus'")->execute([$userId]);
        $now = (new DateTimeImmutable('now', new DateTimeZone('Europe/Istanbul')))->format('Y-m-d H:i:s');
        $db->prepare("INSERT INTO promo_uploads (user_id, marketplace, file_type, period_start, period_end, file_name, row_count, error_count, is_active)
                      VALUES (?, 'trendyol', 'plus', ?, ?, ?, ?, 0, 1)")
            ->execute([$userId, $now, $now, $fileName, count($items)]);
        $up = (int)$db->lastInsertId();
        $db->prepare('DELETE FROM promo_plus WHERE user_id = ?')->execute([$userId]);

        $ins = $db->prepare('INSERT INTO promo_plus
            (upload_id, user_id, barcode, product_id, sku, size, model_code, title, category, brand, stock,
             current_tsf, commission_base, current_commission, plus_cap, period_text, plus_commission, plus_base,
             shown_price, plus_shown_price, promotions, plus_selection, tariff_selection, calculated_commission,
             cancelled, external_id, tariff_group, row_no)
            VALUES (?,?,?,?,?,?,?,?,?,?,?, ?,?,?,?,?,?,?, ?,?,?,?,?,?, ?,?,?,?)');
        foreach ($items as $it) {
            $ins->execute([
                $up, $userId, $it['barcode'], $it['product_id'], $it['sku'], $it['size'], $it['model_code'],
                $it['title'], $it['category'], $it['brand'], $it['stock'],
                $it['current_tsf'], $it['commission_base'], $it['current_commission'], $it['plus_cap'], $it['period_text'],
                $it['plus_commission'], $it['plus_base'], $it['shown_price'], $it['plus_shown_price'], $it['promotions'],
                $it['plus_selection'], $it['tariff_selection'], $it['calculated_commission'],
                $it['cancelled'], $it['external_id'], $it['tariff_group'], $it['row_no'],
            ]);
        }
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
    return ['ok' => true, 'upload_id' => $up, 'rows' => count($items)];
}

/** Trendyol'a yüklenecek Plus dosyası (giriş şablonuyla aynı sütunlar). */
function plus_export_rows(PDO $db, int $userId): array {
    $header = [
        'Ürün İsmi', 'Ürün Id', 'Barkod', 'Satıcı Stok Kodu', 'Beden', 'Model Kodu', 'Kategori', 'Marka', 'Stok',
        'Güncel TSF', 'Komisyona Esas Fiyat', 'Güncel Komisyon', 'Plus Fiyat Üst Limiti', 'Tarih Aralığı (7 Gün)',
        'Plus Komisyon Teklifi', 'Plus Komisyona Esas Fiyatı', 'Müşterinin Gördüğü Güncel Fiyat',
        'Plus Müşterinin Gördüğü Fiyat', 'Güncel Uygulanan Promosyonlar', 'Plus Fiyat Seçimi', 'Tarife Seçimi',
        'Hesaplanan Komisyon (7 Gün)', 'İptal', 'External Id', 'Tarife Grubu',
    ];
    $st = $db->prepare('SELECT * FROM promo_plus WHERE user_id = ? ORDER BY COALESCE(row_no, 1000000), id');
    $st->execute([$userId]);
    $rows = [$header];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $rows[] = [
            (string)$r['title'], (string)$r['product_id'], (string)$r['barcode'], (string)$r['sku'], (string)$r['size'],
            (string)$r['model_code'], (string)$r['category'], (string)$r['brand'],
            $r['stock'] !== null ? (float)$r['stock'] : null,
            $r['current_tsf'] !== null ? (float)$r['current_tsf'] : null,
            $r['commission_base'] !== null ? (float)$r['commission_base'] : null,
            $r['current_commission'] !== null ? (float)$r['current_commission'] : null,
            $r['plus_cap'] !== null ? (float)$r['plus_cap'] : null,
            (string)$r['period_text'],
            $r['plus_commission'] !== null ? (float)$r['plus_commission'] : null,
            $r['plus_base'] !== null ? (float)$r['plus_base'] : null,
            $r['shown_price'] !== null ? (float)$r['shown_price'] : null,
            $r['plus_shown_price'] !== null ? (float)$r['plus_shown_price'] : null,
            (string)$r['promotions'],
            // "Plus Fiyat Seçimi": yalnız kullanıcı seçim yaptıysa dolu (melontik birebir; kaynak değer taşınmaz)
            $r['selected_price'] !== null ? (float)$r['selected_price'] : '',
            // "Tarife Seçimi": kaynaktan gelen 0/0.0 anlamsız değeri taşınmaz
            (in_array(trim((string)($r['tariff_selection'] ?? '')), ['', '0', '0.0'], true) ? '' : (string)$r['tariff_selection']),
            // "Hesaplanan Komisyon": seçim yoksa melontik "-" yazar
            ($r['calculated_commission'] !== null && (float)$r['calculated_commission'] != 0.0)
                ? (float)$r['calculated_commission'] : '-',
            (in_array(trim((string)$r['cancelled']), ['', '0', '0.0'], true) ? '' : (string)$r['cancelled']),
            (string)$r['external_id'], (string)$r['tariff_group'],
        ];
    }
    return $rows;
}
