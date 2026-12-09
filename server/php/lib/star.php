<?php
declare(strict_types=1);

/*
 * covisca — Avantajlı Ürün Etiketi (1/2/3 yıldız) Excel içe/dışa aktarma.
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/csv.php';

function star_norm(string $s): string {
    $s = mb_strtoupper(trim(preg_replace('/\s+/u', ' ', $s) ?? ''), 'UTF-8');
    // Excel başlıkları "FİYAT" (U+0130) yazıyor; bizim anahtarlar "FIYAT" oluyor → eşitle.
    return str_replace(['İ', 'ı'], 'I', $s);
}

/** @return array{items:array, errors:array} */
function star_parse_rows(array $rows): array {
    if (!$rows) return ['items' => [], 'errors' => ['Dosya boş.']];
    $header = [];
    foreach ((array)$rows[0] as $i => $cell) {
        $h = star_norm((string)$cell);
        if ($h !== '' && !isset($header[$h])) $header[$h] = (int)$i;
    }
    $col = static fn(string $n): ?int => $header[star_norm($n)] ?? null;
    $get = static fn(array $r, ?int $i): string => $i === null ? '' : trim((string)($r[$i] ?? ''));
    $num = static function (array $r, ?int $i): ?float {
        $v = trim((string)($r[$i] ?? ''));
        return $v === '' ? null : csv_parse_number($v);
    };

    $cBarcode = $col('Barkod');
    if ($cBarcode === null) return ['items' => [], 'errors' => ['Barkod sütunu yok.']];

    $items = [];
    $seen = [];
    $errors = [];
    foreach (array_slice($rows, 1) as $n => $row) {
        if (!is_array($row)) continue;
        $b = $get($row, $cBarcode);
        if ($b === '' || isset($seen[$b])) continue;
        $seen[$b] = true;
        $items[] = [
            'barcode' => $b,
            'title' => $get($row, $col('Ürün İsmi')),
            'size' => $get($row, $col('Beden')),
            'model_code' => $get($row, $col('Model Kodu')),
            'category' => $get($row, $col('Kategori')),
            'brand' => $get($row, $col('Marka')),
            'stock' => $num($row, $col('Stok')),
            'commission_tariff' => $get($row, $col('KOMİSYON TARİFESİ')),
            's1_high' => $num($row, $col('1 Yıldız Üst Fiyat')),
            's1_low' => $num($row, $col('1 Yıldız Alt Fiyat')),
            's2_high' => $num($row, $col('2 Yıldız Üst Fiyat')),
            's2_low' => $num($row, $col('2 Yıldız Alt Fiyat')),
            's3_high' => $num($row, $col('3 Yıldız Üst Fiyat')),
            'customer_price' => $num($row, $col('Müşterinin Gördüğü Fiyat')),
            'trendyol_price' => $num($row, $col('TRENDYOL SATIŞ FİYATI')),
            'shown_price' => $num($row, $col('Müşterinin Gördüğü Güncel Fiyat')),
            'plus_price' => $num($row, $col('Plus Müşterinin Gördüğü Fiyat')),
            'promotions' => $get($row, $col('Güncel Uygulanan Promosyonlar')),
            'new_price' => $num($row, $col('YENİ TSF (FİYAT GÜNCELLE)')),
            'apply_until' => $get($row, $col('Tarife Sonuna Kadar Uygula')),
            'external_id' => $get($row, $col('EXTERNAL ID')),
            'tariff_group' => $get($row, $col('TARİFE GRUBU')),
            'row_no' => $n + 2,
        ];
    }
    return ['items' => $items, 'errors' => $errors];
}

/** @return array{ok:bool, upload_id?:int, rows?:int, error?:string} */
function star_import(PDO $db, int $userId, array $parsed, string $fileName = ''): array {
    $items = $parsed['items'] ?? [];
    if (!$items) return ['ok' => false, 'error' => 'Geçerli satır yok.'];
    $db->beginTransaction();
    try {
        $db->prepare("UPDATE promo_uploads SET is_active = 0 WHERE user_id = ? AND marketplace = 'trendyol' AND file_type = 'star'")->execute([$userId]);
        $now = (new DateTimeImmutable('now', new DateTimeZone('Europe/Istanbul')))->format('Y-m-d H:i:s');
        $db->prepare("INSERT INTO promo_uploads (user_id, marketplace, file_type, period_start, period_end, file_name, row_count, error_count, is_active)
                      VALUES (?, 'trendyol', 'star', ?, ?, ?, ?, 0, 1)")
            ->execute([$userId, $now, $now, $fileName, count($items)]);
        $up = (int)$db->lastInsertId();
        $db->prepare('DELETE FROM promo_star WHERE user_id = ?')->execute([$userId]);

        $ins = $db->prepare('INSERT INTO promo_star
            (upload_id, user_id, barcode, title, size, model_code, category, brand, stock, commission_tariff,
             s1_high, s1_low, s2_high, s2_low, s3_high, customer_price, trendyol_price, shown_price, plus_price,
             promotions, new_price, apply_until, external_id, tariff_group, row_no)
            VALUES (?,?,?,?,?,?,?,?,?,?, ?,?,?,?,?,?,?,?,?, ?,?,?,?,?,?)');
        foreach ($items as $it) {
            $ins->execute([
                $up, $userId, $it['barcode'], $it['title'], $it['size'], $it['model_code'], $it['category'], $it['brand'],
                $it['stock'], $it['commission_tariff'],
                $it['s1_high'], $it['s1_low'], $it['s2_high'], $it['s2_low'], $it['s3_high'],
                $it['customer_price'], $it['trendyol_price'], $it['shown_price'], $it['plus_price'],
                $it['promotions'], $it['new_price'], $it['apply_until'], $it['external_id'], $it['tariff_group'], $it['row_no'],
            ]);
        }
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
    return ['ok' => true, 'upload_id' => $up, 'rows' => count($items)];
}

/** @return array<int, array<int, string|float|null>> */
function star_export_rows(PDO $db, int $userId): array {
    $header = [
        'ÜRÜN İSMİ', 'BARKOD', 'BEDEN', 'MODEL KODU', 'KATEGORİ', 'MARKA', 'STOK', 'KOMİSYON TARİFESİ',
        '1 Yıldız Üst Fiyat', '1 Yıldız Alt Fiyat', '2 Yıldız Üst Fiyat', '2 Yıldız Alt Fiyat', '3 Yıldız Üst Fiyat',
        'MÜŞTERİNİN GÖRDÜĞÜ FİYAT', 'TRENDYOL SATIŞ FİYATI', 'Müşterinin Gördüğü Güncel Fiyat',
        'Plus Müşterinin Gördüğü Fiyat', 'Güncel Uygulanan Promosyonlar', 'YENİ TSF (FİYAT GÜNCELLE)',
        'Tarife Sonuna Kadar Uygula', 'EXTERNAL ID', 'TARİFE GRUBU',
    ];
    $st = $db->prepare('SELECT * FROM promo_star WHERE user_id = ? ORDER BY COALESCE(row_no, 1000000), id');
    $st->execute([$userId]);
    $rows = [$header];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $rows[] = [
            (string)$r['title'], (string)$r['barcode'], (string)$r['size'], (string)$r['model_code'], (string)$r['category'],
            (string)$r['brand'], $r['stock'] !== null ? (float)$r['stock'] : null, (string)$r['commission_tariff'],
            $r['s1_high'] !== null ? (float)$r['s1_high'] : null, $r['s1_low'] !== null ? (float)$r['s1_low'] : null,
            $r['s2_high'] !== null ? (float)$r['s2_high'] : null, $r['s2_low'] !== null ? (float)$r['s2_low'] : null,
            $r['s3_high'] !== null ? (float)$r['s3_high'] : null,
            $r['customer_price'] !== null ? (float)$r['customer_price'] : null,
            $r['trendyol_price'] !== null ? (float)$r['trendyol_price'] : null,
            $r['shown_price'] !== null ? (float)$r['shown_price'] : null,
            $r['plus_price'] !== null ? (float)$r['plus_price'] : null,
            (string)$r['promotions'],
            $r['selected_price'] !== null ? (float)$r['selected_price'] : ($r['new_price'] !== null ? (float)$r['new_price'] : null),
            (string)$r['apply_until'], (string)$r['external_id'], (string)$r['tariff_group'],
        ];
    }
    return $rows;
}
