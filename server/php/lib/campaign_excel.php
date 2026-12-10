<?php
declare(strict_types=1);

/*
 * covisca — Kampanya Excel'i (Avantajlı Teklifler / Sepet Kampanyaları).
 *
 * Trendyol'un kampanya ekranlarından indirilen Excel'lerin sütunları kampanyaya
 * göre değişiyor. Bu yüzden sabit bir şablon yerine sütunları OTOMATİK tanıyoruz:
 *   - Barkod / Ürün Bilgisi / Marka / Model Kodu / Stok
 *   - Fiyat sütunları (birden fazla olabilir) → kullanıcı kampanya fiyatını seçer
 *   - "…Dahil Edilsin Mi? / Katıl / Seç" sütunu → seçim yazılır
 *
 * Dışa aktarımda ORİJİNAL dosya kopyalanır, yalnızca seçim sütunu doldurulur;
 * böylece Trendyol'un beklediği biçim bozulmaz.
 */

require_once __DIR__ . '/xlsx_write.php';
require_once __DIR__ . '/discounts.php';

/** Türkçe fiyat metnini sayıya çevirir ("1.234,56 ₺" → 1234.56). */
function campaign_parse_price(?string $v): ?float {
    return discount_parse_price((string)$v);
}

/**
 * Excel satırlarından başlık + sütun haritası çıkarır.
 * @return array{header_row:int, barcode:?int, title:?int, brand:?int, model:?int, pid:?int,
 *               stock:?int, join:?int, base:?int, price_cols:array<int,string>, labels:array<int,string>}
 */
function campaign_excel_detect(array $rows): array {
    $empty = [
        'header_row' => -1, 'barcode' => null, 'title' => null, 'brand' => null, 'model' => null,
        'pid' => null, 'stock' => null, 'join' => null, 'base' => null, 'price_cols' => [], 'labels' => [],
    ];
    if (!$rows) return $empty;

    // Başlık satırı: "barkod" içeren ilk satır; yoksa en çok dolu hücreli ilk 20 satır.
    $headerIdx = null;
    $limit = min(count($rows), 25);
    for ($i = 0; $i < $limit; $i++) {
        foreach ((array)$rows[$i] as $c) {
            $v = mb_strtolower(trim((string)$c), 'UTF-8');
            if ($v !== '' && mb_strpos($v, 'barkod', 0, 'UTF-8') !== false) { $headerIdx = $i; break 2; }
        }
    }
    if ($headerIdx === null) {
        $best = 0;
        for ($i = 0; $i < $limit; $i++) {
            $n = 0;
            foreach ((array)$rows[$i] as $c) if (trim((string)$c) !== '') $n++;
            if ($n > $best) { $best = $n; $headerIdx = $i; }
        }
    }
    if ($headerIdx === null) return $empty;

    $labels = [];
    foreach ((array)$rows[$headerIdx] as $i => $c) $labels[(int)$i] = trim((string)$c);
    $has = static fn(string $needle): bool => mb_stripos(implode('|', $labels), $needle) !== false;

    $map = $empty;
    $map['header_row'] = $headerIdx;
    $map['labels'] = $labels;

    foreach ($labels as $i => $h) {
        $low = mb_strtolower($h, 'UTF-8');
        if ($low === '') continue;
        if ($map['barcode'] === null && mb_strpos($low, 'barkod', 0, 'UTF-8') !== false) { $map['barcode'] = $i; continue; }
        if ($map['pid'] === null && (mb_strpos($low, 'ürün id', 0, 'UTF-8') !== false || mb_strpos($low, 'product id', 0, 'UTF-8') !== false)) { $map['pid'] = $i; continue; }
        if ($map['title'] === null && (mb_strpos($low, 'ürün bilgi', 0, 'UTF-8') !== false || mb_strpos($low, 'ürün ad', 0, 'UTF-8') !== false || $low === 'ürün')) { $map['title'] = $i; continue; }
        if ($map['brand'] === null && mb_strpos($low, 'marka', 0, 'UTF-8') !== false) { $map['brand'] = $i; continue; }
        if ($map['model'] === null && mb_strpos($low, 'model', 0, 'UTF-8') !== false) { $map['model'] = $i; continue; }
        if ($map['stock'] === null && mb_strpos($low, 'stok', 0, 'UTF-8') !== false) { $map['stock'] = $i; continue; }
        if ($map['join'] === null && (mb_strpos($low, 'dahil', 0, 'UTF-8') !== false || mb_strpos($low, 'katıl', 0, 'UTF-8') !== false || mb_strpos($low, 'seçilsin', 0, 'UTF-8') !== false)) { $map['join'] = $i; continue; }
    }

    // Fiyat sütunları: fiyat/tutar içeren, komisyon olmayan sütunlar.
    foreach ($labels as $i => $h) {
        $low = mb_strtolower($h, 'UTF-8');
        if ($low === '' || mb_strpos($low, 'komisyon', 0, 'UTF-8') !== false) continue;
        if (mb_strpos($low, 'fiyat', 0, 'UTF-8') !== false || mb_strpos($low, 'tutar', 0, 'UTF-8') !== false || mb_strpos($low, '%', 0, 'UTF-8') !== false) {
            $map['price_cols'][$i] = $h;
        }
    }
    // Taban (indirim öncesi) fiyat sütunu.
    foreach ($map['price_cols'] as $i => $h) {
        $low = mb_strtolower($h, 'UTF-8');
        if (mb_strpos($low, 'güncel', 0, 'UTF-8') !== false || mb_strpos($low, 'mevcut', 0, 'UTF-8') !== false
            || mb_strpos($low, 'liste', 0, 'UTF-8') !== false || mb_strpos($low, 'satış fiyat', 0, 'UTF-8') !== false) {
            $map['base'] = $i;
            break;
        }
    }
    return $map;
}

/**
 * Varsayılan kampanya fiyat sütunu: "kampanya/teklif/indirim" içeren sütun,
 * yoksa en sağdaki fiyat sütunu.
 */
function campaign_files_default_price_col(array $map): int {
    $cols = $map['price_cols'] ?? [];
    foreach ($cols as $i => $h) {
        $low = mb_strtolower((string)$h, 'UTF-8');
        if (mb_strpos($low, 'kampanya', 0, 'UTF-8') !== false || mb_strpos($low, 'teklif', 0, 'UTF-8') !== false || mb_strpos($low, 'indirim', 0, 'UTF-8') !== false) {
            return (int)$i;
        }
    }
    if ($cols === []) return -1;
    $keys = array_keys($cols);
    return (int)end($keys);
}

/**
 * Satırları normalize eder (başlık altındaki, barkodu olan satırlar).
 * @return array<int, array{row_no:int, product_id:string, barcode:string, title:string,
 *         brand:string, model_code:string, price:?float, join_value:string}>
 */
function campaign_excel_rows(array $rows, array $map, int $priceCol): array {
    $out = [];
    if (($map['header_row'] ?? -1) < 0 || ($map['barcode'] ?? null) === null) return $out;
    $c = static fn(?int $i, array $r): string => $i !== null ? trim((string)($r[$i] ?? '')) : '';
    for ($i = (int)$map['header_row'] + 1; $i < count($rows); $i++) {
        $r = (array)$rows[$i];
        $barcode = $c($map['barcode'], $r);
        if ($barcode === '') continue;
        $out[] = [
            'row_no' => $i + 1,
            'product_id' => $c($map['pid'] ?? null, $r),
            'barcode' => $barcode,
            'title' => $c($map['title'] ?? null, $r),
            'brand' => $c($map['brand'] ?? null, $r),
            'model_code' => $c($map['model'] ?? null, $r),
            'price' => campaign_parse_price($c($priceCol, $r)),
            'join_value' => $c($map['join'] ?? null, $r),
        ];
    }
    return $out;
}

/**
 * Orijinal XLSX'i kopyalar ve hücreleri yazar; OLMAYAN hücreleri de ekler.
 * (xlsx_patch_cells yalnızca var olan hücreleri değiştirir; kampanya dosyalarında
 *  seçim sütunu boş hücrelerden oluşabildiği için ekleme gerekir.)
 * @param array<string, array{value:string|float|int, type?:string}> $updates A1 => değer
 */
function xlsx_patch_or_insert(string $srcPath, string $dstPath, array $updates): bool {
    if (!is_file($srcPath)) return false;
    $zip = new ZipArchive();
    if ($zip->open($srcPath) !== true) return false;
    $sheetName = 'xl/worksheets/sheet1.xml';
    $xml = $zip->getFromName($sheetName);
    $zip->close();
    if ($xml === false) return false;

    foreach ($updates as $ref => $u) {
        $ref = preg_replace('/[^A-Z0-9]/', '', strtoupper((string)$ref)) ?? '';
        if ($ref === '' || !preg_match('/^([A-Z]+)(\d+)$/', $ref, $m)) continue;
        $col = $m[1];
        $rowNum = (int)$m[2];
        $value = $u['value'] ?? '';
        $type = $u['type'] ?? (is_numeric($value) ? 'n' : 'inlineStr');
        if ($value === '' || $value === null) {
            $new = '<c r="' . $ref . '"/>';
        } elseif ($type === 'n') {
            $new = '<c r="' . $ref . '" t="n"><v>' . (is_numeric($value) ? (string)$value : '0') . '</v></c>';
        } else {
            $new = '<c r="' . $ref . '" t="inlineStr"><is><t xml:space="preserve">' . xlsx_x((string)$value) . '</t></is></c>';
        }

        $pattern = '#<c r="' . preg_quote($ref, '#') . '"(?:\s[^>]*)?(?:/>|>.*?</c>)#s';
        if (preg_match($pattern, $xml, $hit)) {
            $style = '';
            if (preg_match('/\ss="(\d+)"/', $hit[0], $sm)) $style = ' s="' . $sm[1] . '"';
            if ($style !== '' && strpos($new, ' s="') === false) {
                $new = preg_replace('/^<c r="' . preg_quote($ref, '#') . '"/', '<c r="' . $ref . '"' . $style, $new, 1) ?? $new;
            }
            $pos = strpos($xml, $hit[0]);
            if ($pos !== false) $xml = substr_replace($xml, $new, $pos, strlen($hit[0]));
            continue;
        }

        // Hücre yok → satıra sıralı ekle; satır da yoksa oluştur.
        $rowPattern = '#<row r="' . $rowNum . '"[^>]*?(/>|>.*?</row>)#s';
        if (preg_match($rowPattern, $xml, $rm, PREG_OFFSET_CAPTURE)) {
            $rowXml = $rm[0][0];
            $rowStart = $rm[0][1];
            $insertAt = null;
            if (preg_match_all('#<c r="([A-Z]+)\d+"#', $rowXml, $cm, PREG_OFFSET_CAPTURE)) {
                foreach ($cm[1] as $k => $colHit) {
                    $existingCol = $colHit[0];
                    if (xlsx_col_index($existingCol) > xlsx_col_index($col)) {
                        $cellPos = $cm[0][$k][1];
                        $insertAt = $rowStart + $cellPos;
                        break;
                    }
                }
            }
            if ($insertAt === null) {
                $closePos = strrpos($rowXml, '</row>');
                if ($closePos !== false) {
                    $insertAt = $rowStart + $closePos;
                } else {
                    $selfClose = strpos($rowXml, '/>');
                    $insertAt = $rowStart + (int)$selfClose;
                    $rowXml = str_replace('/>', '>' . $new . '</row>', $rowXml);
                    $xml = substr_replace($xml, $rowXml, $rowStart, strlen($rm[0][0]));
                    continue;
                }
            }
            $xml = substr_replace($xml, $new, $insertAt, 0);
        } else {
            $sheetDataClose = strpos($xml, '</sheetData>');
            if ($sheetDataClose === false) continue;
            $rowNew = '<row r="' . $rowNum . '">' . $new . '</row>';
            $xml = substr_replace($xml, $rowNew, $sheetDataClose, 0);
        }
    }

    $in = new ZipArchive();
    if ($in->open($srcPath) !== true) return false;
    $out = new ZipArchive();
    if ($out->open($dstPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) { $in->close(); return false; }
    for ($i = 0; $i < $in->numFiles; $i++) {
        $name = (string)$in->getNameIndex($i);
        if ($name === '' || str_ends_with($name, '/')) continue;
        $data = $in->getFromIndex($i);
        if ($name === $sheetName) $data = $xml;
        $out->addFromString($name, (string)$data);
    }
    $in->close();
    return $out->close();
}

/** Sütun harfini 0 tabanlı indekse çevirir (A=0). */
function xlsx_col_index(string $col): int {
    $n = 0;
    $col = strtoupper($col);
    for ($i = 0; $i < strlen($col); $i++) {
        $n = $n * 26 + (ord($col[$i]) - 64);
    }
    return max(0, $n - 1);
}

/**
 * Seçim sütununu işaretleyip dosyayı üretir.
 * @param array<int, string> $values row_no => 'Evet'|'Hayır'
 * @return bool
 */
function campaign_export_selection(string $srcPath, string $dstPath, int $joinCol, int $headerRowNo, array $values): bool {
    $updates = [];
    // Seçim sütunu yoksa en sağdaki sütunun bir yanına başlık ekle.
    if ($joinCol < 0) {
        $joinCol = $headerRowNo > 0 ? (count($values) ? 0 : 0) : 0;
        return false;
    }
    foreach ($values as $rowNo => $v) {
        if ($rowNo < 1) continue;
        $updates[xlsx_col($joinCol) . $rowNo] = ['value' => $v, 'type' => 'inlineStr'];
    }
    if ($updates === []) return false;
    return xlsx_patch_or_insert($srcPath, $dstPath, $updates);
}
