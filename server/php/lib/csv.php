<?php
declare(strict_types=1);

/*
 * covisca — CSV maliyet içe/dışa aktarma yardımcıları.
 * Türkçe ondalık (virgül), nokta binlik, başlık satırı ve tırnaklı alanlar desteklenir.
 */

/** Türkçe/ondalık sayıyı float'a çevirir; boş/geçersiz ise null. */
function csv_parse_number(string $s): ?float {
    $v = trim($s);
    if ($v === '') return null;
    $v = str_replace(["\u{00A0}", "\u{202F}", '₺', '%'], '', $v);
    $neg = str_starts_with($v, '-');
    $v = ltrim($v, '-');
    // "1.234,56" → 1234.56 ; "1234,56" → 1234.56 ; "1234.56" → 1234.56
    if (strpos($v, ',') !== false) {
        $v = str_replace('.', '', $v);
        $v = str_replace(',', '.', $v);
    }
    if (preg_match('/^\d+(\.\d+)?$/', $v) !== 1) return null;
    $n = (float)$v;
    return $neg ? -$n : $n;
}

/** Satırlardaki ayraç algılar (noktalı virgül öncelikli). */
function csv_detect_delimiter(array $lines): string {
    foreach ($lines as $line) {
        $t = trim($line);
        if ($t === '') continue;
        // başlık satırını atla
        if (preg_match('/^(barkod|barcode|sku|urun_kodu|urun|merchantsku)\b/i', $t)) continue;
        if (strpos($t, ';') !== false) return ';';
        if (strpos($t, ',') !== false) return ',';
    }
    return ';';
}

/**
 * "barkod;urun;satis_fiyati;maliyet;kargo" (5 sütun) veya "barkod;maliyet;kargo" (3 sütun)
 * biçimini ayrıştırır. Başlık satırını atlar; boş/geçersiz satırları atlar.
 * @return array{0..n: array{barcode:string, cost:float, cargo:?float}}
 */
function csv_parse_costs(string $content): array {
    $lines = preg_split('/\r\n|\r|\n/', $content);
    if ($lines === false) return [];
    $delim = csv_detect_delimiter($lines) === ';' ? ';' : ',';
    $rows = [];
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '') continue;
        $cells = array_map('trim', str_getcsv($line, $delim, '"', ''));
        if (count($cells) < 2) continue;
        $first = strtolower((string)($cells[0] ?? ''));
        if (in_array($first, ['barcode', 'barkod', 'sku', 'urun', 'urun_kodu', 'merchantsku'], true)) continue;

        $barcode = (string)($cells[0] ?? '');
        if ($barcode === '') continue;

        if (count($cells) >= 5) {
            $cost = csv_parse_number((string)$cells[3]);
            $cargoCell = (string)$cells[4];
        } else {
            $cost = csv_parse_number((string)$cells[1]);
            $cargoCell = (string)($cells[2] ?? '');
        }
        if ($cost === null) continue;
        $cargo = csv_parse_number($cargoCell !== '' ? $cargoCell : '');

        $rows[] = ['barcode' => $barcode, 'cost' => $cost, 'cargo' => $cargo];
    }
    return $rows;
}

/** Hücreyi CSV'ye güvenli yazar (ayraç/tırnak içeriyorsa tırnak içine alır). */
function csv_escape(string $cell, string $delim = ';'): string {
    if (strpos($cell, $delim) !== false || strpos($cell, '"') !== false
        || strpos($cell, ',') !== false || strpos($cell, "\n") !== false || strpos($cell, "\r") !== false) {
        return '"' . str_replace('"', '""', $cell) . '"';
    }
    return $cell;
}

/** null/boş için boş, değer için Türkçe ondalıklı (virgül) yazar. */
function csv_num_cell($x): string {
    if ($x === null || $x === '') return '';
    return number_format((float)$x, 2, ',', '');
}

/** Metni her zaman tırnak içine alır (Excel'de sayıya çevrilmesin — barkod gibi). */
function csv_force_text(string $cell): string {
    return '"' . str_replace('"', '""', $cell) . '"';
}
