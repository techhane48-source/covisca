<?php
declare(strict_types=1);

/*
 * covisca — Kampanya Excel (Avantajlı Teklifler / Sepet Kampanyaları) testleri.
 * Sütun tanıma + satır normalizasyonu + orijinal şablonu koruyan seçim yazımı.
 */

require __DIR__ . '/../lib/xlsx.php';
require __DIR__ . '/../lib/xlsx_write.php';
require __DIR__ . '/../lib/campaign_excel.php';

$passed = 0;
$failed = 0;
function check(string $label, string $actual, string $expected): void {
    global $passed, $failed;
    if ($actual === $expected) { $passed++; }
    else { $failed++; fwrite(STDERR, "  x {$label}: beklenen \"{$expected}\", alinan \"{$actual}\"\n"); }
}

/* --- 1) Türkçe fiyat ayrıştırma --- */
check('fiyat nokta+virgül', (string)campaign_parse_price('1.234,56 ₺'), '1234.56');
check('fiyat düz', (string)campaign_parse_price('999,00 TL'), '999');
check('fiyat boş', (string)(campaign_parse_price('') ?? 'null'), 'null');
check('fiyat tire', (string)(campaign_parse_price('-') ?? 'null'), 'null');

/* --- 2) Sütun tanıma --- */
$rows = [
    ['', ''],
    ['Barkod', 'Ürün Bilgisi', 'Marka', 'Model Kodu', 'Stok', 'Güncel Satış Fiyatı', 'Kampanya Fiyatı', 'Kampanyaya Dahil Edilsin Mi?'],
    ['B1', 'Ürün 1', 'Aura', 'M1', '10', '999,00', '899,10', ''],
    ['', '', '', '', '', '', '', ''],
    ['B2', 'Ürün 2', 'Navessa', 'M2', '20', '1.217,00', '1.095,30', 'Evet'],
];
$map = campaign_excel_detect($rows);
check('başlık satırı', (string)$map['header_row'], '1');
check('barkod sütunu', (string)$map['barcode'], '0');
check('başlık sütunu', (string)$map['title'], '1');
check('marka sütunu', (string)$map['brand'], '2');
check('model sütunu', (string)$map['model'], '3');
check('stok sütunu', (string)$map['stock'], '4');
check('seçim sütunu', (string)$map['join'], '7');
check('fiyat sütunları', implode(',', array_keys($map['price_cols'])), '5,6');
check('taban fiyat sütunu', (string)$map['base'], '5');
check('varsayılan kampanya sütunu', (string)campaign_files_default_price_col($map), '6');

$parsed = campaign_excel_rows($rows, $map, 6);
check('satır sayısı', (string)count($parsed), '2');
check('1. satır no', (string)$parsed[0]['row_no'], '3');
check('1. barkod', $parsed[0]['barcode'], 'B1');
check('1. kampanya fiyatı', (string)$parsed[0]['price'], '899.1');
check('2. kampanya fiyatı', (string)$parsed[1]['price'], '1095.3');
check('2. seçim değeri', $parsed[1]['join_value'], 'Evet');

/* --- 3) Seçim sütunu olmayan dosya: yeni sütun ekleme --- */
$dir = sys_get_temp_dir();
$src = $dir . '/covisca-camp-src.xlsx';
$out = $dir . '/covisca-camp-out.xlsx';
xlsx_write($src, [
    ['Barkod', 'Ürün Bilgisi', 'Kampanya Fiyatı'],
    ['B1', 'Ürün 1', '899,10'],
    ['B2', 'Ürün 2', '1.095,30'],
], 'Ürünler');
$map2 = campaign_excel_detect(xlsx_read_rows($src, 50));
check('sütunsuz başlık', (string)$map2['header_row'], '0');
check('sütunsuz seçim sütunu yok', (string)($map2['join'] ?? 'null'), 'null');

$ok = campaign_export_selection($src, $out, 3, 1, [1 => 'Kampanyaya Dahil Edilsin Mi?', 2 => 'Evet']);
check('yeni sütunla yazıldı', $ok ? '1' : '0', '1');
$read = xlsx_read_rows($out, 50);
check('yeni başlık', trim((string)($read[0][3] ?? '')), 'Kampanyaya Dahil Edilsin Mi?');
check('seçili satır', trim((string)($read[1][3] ?? '')), 'Evet');
check('seçili olmayan boş', trim((string)($read[2][3] ?? '')), '');

/* --- 4) Var olan boş seçim sütununa yazma --- */
$src2 = $dir . '/covisca-camp-src2.xlsx';
$out2 = $dir . '/covisca-camp-out2.xlsx';
xlsx_write($src2, [
    ['Barkod', 'Kampanya Fiyatı', 'Kampanyaya Dahil Edilsin Mi?'],
    ['B1', '899,10', ''],
    ['B2', '1.095,30', ''],
], 'Ürünler');
$ok2 = campaign_export_selection($src2, $out2, 2, 1, [2 => 'Evet']);
check('mevcut sütuna yazıldı', $ok2 ? '1' : '0', '1');
$read2 = xlsx_read_rows($out2, 50);
check('2. satır Evet', trim((string)($read2[1][2] ?? '')), 'Evet');
check('3. satır boş kaldı', trim((string)($read2[2][2] ?? '')), '');

/* --- 5) Sütun indeksi yardımcısı --- */
check('A=0', (string)xlsx_col_index('A'), '0');
check('H=7', (string)xlsx_col_index('H'), '7');
check('AA=26', (string)xlsx_col_index('AA'), '26');

echo ($failed === 0 ? "OK" : "FAIL") . " kampanya excel: {$passed} gecti, {$failed} kaldi\n";
exit($failed === 0 ? 0 : 1);
