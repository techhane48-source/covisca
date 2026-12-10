<?php
declare(strict_types=1);

/*
 * covisca — Flash Ürünler (24 saat) Excel içe aktarma.
 * Trendyol/melontik şablonu: Model Kodu, Barkod, Ürün Adı, Kategori, Marka, Stok,
 * Mevcut Fiyat, Müşterinin Gördüğü Fiyat, ..., 24 Saat Fiyat, 3 Saat Fiyat,
 * Flaş Fiyatı, tarih aralıkları, Komisyon Tarife Seçeneği, Kampanyalı Ürün, Ürün Id.
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/csv.php';

function flash_norm(string $s): string {
    return mb_strtoupper(trim(preg_replace('/\s+/u', ' ', $s) ?? ''), 'UTF-8');
}

/**
 * Excel "Güncellenecek Fiyat" (L) hücresine yazılacak flaş türü.
 * Trendyol doğrulaması: 24 Saat / 3 Saat / Senin Belirlediğin Flaş Fiyatı / Hiçbiri
 */
function flash_type_label(string $source): string {
    return match ($source) {
        '24h' => '24 Saat',
        '3h' => '3 Saat',
        default => 'Senin Belirlediğin Flaş Fiyatı',
    };
}

/** @return array{items: array<int,array>, errors: array<int,string>, period: ?array} */
function flash_parse_rows(array $rows): array {
    if (!$rows) return ['items' => [], 'errors' => ['Dosya boş.'], 'period' => null];

    $header = [];
    foreach ((array)$rows[0] as $i => $cell) {
        $h = flash_norm((string)$cell);
        if ($h !== '' && !isset($header[$h])) $header[$h] = (int)$i;
    }
    $col = static fn(string $name): ?int => $header[flash_norm($name)] ?? null;
    $get = static fn(array $r, ?int $i): string => $i === null ? '' : trim((string)($r[$i] ?? ''));
    $num = static function (array $r, ?int $i): ?float {
        $v = trim((string)($r[$i] ?? ''));
        if ($v === '') return null;
        return csv_parse_number($v);
    };

    $cBarcode = $col('Barkod');
    $cModel = $col('Model Kodu');
    $cTitle = $col('Ürün Adı');
    $cCat = $col('Kategori');
    $cBrand = $col('Marka');
    $cStock = $col('Stok');
    $cCur = $col('Mevcut Fiyat');
    $cCust = $col('Müşterinin Gördüğü Fiyat');
    $cPlus = $col('Plus Müşterinin Gördüğü Fiyat');
    $cPromo = $col('Güncel Uygulanan Promosyonlar');
    $cKom = $col('Mevcut Komisyon');
    $cNext = $col('Güncellenecek Fiyat');
    $c24 = $col('24 Saat Fiyat');
    $c3 = $col('3 Saat Fiyat');
    $cFlash = $col('Senin Belirlediğin Flaş Fiyatı');
    $c24s = $col('24 Saat Flaş Başlangıç Tarihi');
    $c24e = $col('24 Saat Flaş Bitiş Tarihi');
    $c3s = $col('3 Saat Flaş Başlangıç Tarihi');
    $c3e = $col('3 Saat Flaş Bitiş Tarihi');
    $cTariff = $col('Ürün Komisyon Tarife Seçeneği');
    $cCamp = $col('Kampanyalı Ürün');
    $cPid = $col('Ürün Id');

    if ($cBarcode === null) {
        return ['items' => [], 'errors' => ['BARKOD sütunu bulunamadı.'], 'period' => null];
    }

    $items = [];
    $errors = [];
    $seen = [];
    $period = null;
    foreach (array_slice($rows, 1) as $n => $row) {
        $rowNo = $n + 2;
        if (!is_array($row)) continue;
        $barcode = $get($row, $cBarcode);
        if ($barcode === '') continue;
        if (isset($seen[$barcode])) continue;
        $seen[$barcode] = true;

        $p24 = $num($row, $c24);
        if ($p24 === null || $p24 <= 0) {
            if (count($errors) < 50) $errors[] = "Satır {$rowNo}: {$barcode} için 24 saat fiyatı yok";
        }

        $start = $get($row, $c24s);
        $end = $get($row, $c24e);
        if ($period === null && $start !== '' && $end !== '') {
            $s = DateTime::createFromFormat('d/m/Y H:i', $start) ?: null;
            $e = DateTime::createFromFormat('d/m/Y H:i', $end) ?: null;
            if ($s && $e) $period = [$s->format('Y-m-d H:i:s'), $e->format('Y-m-d H:i:s')];
        }

        $items[] = [
            'barcode' => $barcode,
            'model_code' => $get($row, $cModel),
            'title' => $get($row, $cTitle),
            'category' => $get($row, $cCat),
            'brand' => $get($row, $cBrand),
            'stock' => $num($row, $cStock),
            'current_price' => $num($row, $cCur),
            'customer_price' => $num($row, $cCust),
            'plus_price' => $num($row, $cPlus),
            'promotions' => $get($row, $cPromo),
            'commission_rate' => $num($row, $cKom),
            'next_price' => $num($row, $cNext),
            'price_24h' => $p24,
            'price_3h' => $num($row, $c3),
            'flash_price' => $num($row, $cFlash),
            'date24_start' => $start,
            'date24_end' => $end,
            'date3_start' => $get($row, $c3s),
            'date3_end' => $get($row, $c3e),
            'tariff_option' => $get($row, $cTariff),
            'campaign' => $get($row, $cCamp),
            'product_id' => $get($row, $cPid),
            'row_no' => $rowNo,
        ];
    }

    return ['items' => $items, 'errors' => $errors, 'period' => $period];
}

/**
 * Trendyol'a geri yüklenecek Flash dosyası satırları (giriş şablonuyla aynı 22 sütun).
 * "Senin Belirlediğin Flaş Fiyatı" seçili satırlarda dolar.
 * @return array<int, array<int, string|float|null>>
 */
function flash_export_rows(PDO $db, int $userId): array {
    $header = [
        'Model Kodu', 'Barkod', 'Ürün Adı', 'Kategori', 'Marka', 'Stok', 'Mevcut Fiyat',
        'Müşterinin Gördüğü Fiyat', 'Plus Müşterinin Gördüğü Fiyat', 'Güncel Uygulanan Promosyonlar',
        'Mevcut Komisyon', 'Güncellenecek Fiyat', '24 Saat Fiyat', '3 Saat Fiyat',
        'Senin Belirlediğin Flaş Fiyatı', '24 Saat Flaş Başlangıç Tarihi', '24 Saat Flaş Bitiş Tarihi',
        '3 Saat Flaş Başlangıç Tarihi', '3 Saat Flaş Bitiş Tarihi', 'Ürün Komisyon Tarife Seçeneği',
        'Kampanyalı Ürün', 'Ürün Id',
    ];
    $st = $db->prepare('SELECT * FROM promo_flash WHERE user_id = ? ORDER BY COALESCE(row_no, 1000000), id');
    $st->execute([$userId]);
    $rows = [$header];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $rows[] = [
            (string)$r['model_code'], (string)$r['barcode'], (string)$r['title'], (string)$r['category'], (string)$r['brand'],
            $r['stock'] !== null ? (float)$r['stock'] : null,
            $r['current_price'] !== null ? (float)$r['current_price'] : null,
            $r['customer_price'] !== null ? (float)$r['customer_price'] : null,
            $r['plus_price'] !== null ? (float)$r['plus_price'] : null,
            (string)$r['promotions'],
            $r['commission_rate'] !== null ? (float)$r['commission_rate'] : null,
            $r['next_price'] !== null ? (float)$r['next_price'] : null,
            $r['price_24h'] !== null ? (float)$r['price_24h'] : null,
            $r['price_3h'] !== null ? (float)$r['price_3h'] : null,
            $r['selected_price'] !== null ? (float)$r['selected_price'] : ($r['flash_price'] !== null ? (float)$r['flash_price'] : null),
            (string)$r['date24_start'], (string)$r['date24_end'], (string)$r['date3_start'], (string)$r['date3_end'],
            (string)$r['tariff_option'], (string)$r['campaign'], (string)$r['product_id'],
        ];
    }
    return $rows;
}

/**
 * @param array{items:array, errors:array, period:?array} $parsed
 * @return array{ok:bool, upload_id?:int, rows?:int, error?:string}
 */
function flash_import(PDO $db, int $userId, array $parsed, string $fileName = ''): array {
    $items = $parsed['items'] ?? [];
    if (!$items) return ['ok' => false, 'error' => 'Dosyada geçerli satır yok.'];
    $period = $parsed['period'] ?? null;
    if ($period === null) {
        $now = new DateTimeImmutable('now', new DateTimeZone('Europe/Istanbul'));
        $period = [$now->format('Y-m-d H:i:s'), $now->modify('+1 day')->format('Y-m-d H:i:s')];
    }

    $db->beginTransaction();
    try {
        $db->prepare("UPDATE promo_uploads SET is_active = 0 WHERE user_id = ? AND marketplace = 'trendyol' AND file_type = 'flash'")
            ->execute([$userId]);
        $db->prepare("INSERT INTO promo_uploads (user_id, marketplace, file_type, period_start, period_end, file_name, row_count, error_count, is_active)
                      VALUES (?, 'trendyol', 'flash', ?, ?, ?, ?, ?, 1)")
            ->execute([$userId, $period[0], $period[1], $fileName, count($items), count($parsed['errors'] ?? [])]);
        $uploadId = (int)$db->lastInsertId();
        $db->prepare('DELETE FROM promo_flash WHERE user_id = ?')->execute([$userId]);

        $ins = $db->prepare('INSERT INTO promo_flash
            (upload_id, user_id, barcode, model_code, title, category, brand, stock, current_price, customer_price,
             plus_price, promotions, commission_rate, next_price, price_24h, price_3h, flash_price,
             date24_start, date24_end, date3_start, date3_end, tariff_option, campaign, product_id, row_no)
            VALUES (?,?,?,?,?,?,?,?,?,?, ?,?,?,?,?,?,?, ?,?,?,?,?,?,?,?)');
        foreach ($items as $it) {
            $ins->execute([
                $uploadId, $userId, $it['barcode'], $it['model_code'], $it['title'], $it['category'], $it['brand'],
                $it['stock'], $it['current_price'], $it['customer_price'], $it['plus_price'], $it['promotions'],
                $it['commission_rate'], $it['next_price'], $it['price_24h'], $it['price_3h'], $it['flash_price'],
                $it['date24_start'], $it['date24_end'], $it['date3_start'], $it['date3_end'],
                $it['tariff_option'], $it['campaign'], $it['product_id'], $it['row_no'],
            ]);
        }
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
    return ['ok' => true, 'upload_id' => $uploadId, 'rows' => count($items)];
}
