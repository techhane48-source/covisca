<?php
declare(strict_types=1);

/*
 * covisca — komisyon tarifesi testi: dönem ayrıştırma, Excel satırları, bant sorgusu,
 * tahmini komisyonların tarifeyle düzeltilmesi.
 */

require __DIR__ . '/../lib/crypto.php';
require __DIR__ . '/../lib/db.php';
require __DIR__ . '/../lib/engine.php';
require __DIR__ . '/../lib/order.php';
require __DIR__ . '/../lib/csv.php';
require __DIR__ . '/../lib/tariff.php';

$passed = 0;
$failed = 0;
function check(string $label, string $actual, string $expected): void {
    global $passed, $failed;
    if ($actual === $expected) { $passed++; }
    else { $failed++; fwrite(STDERR, "  ✗ {$label}: beklenen \"{$expected}\", alınan \"{$actual}\"\n"); }
}

/* --- 1) Dönem ayrıştırma --- */
$now = new DateTimeImmutable('2026-12-08 03:00:00', new DateTimeZone('Europe/Istanbul'));
$p = tariff_parse_period('3 Aralık 08.00-10 Aralık 07.59', $now);
check('dönem başlangıç', $p[0], '2026-12-03 08:00:00');
check('dönem bitiş', $p[1], '2026-12-10 07:59:00');

$p2 = tariff_parse_period('28 Aralık 08.00-4 Ocak 07.59', $now);
check('yıl geçişi başlangıç', $p2[0], '2026-12-28 08:00:00');
check('yıl geçişi bitiş', $p2[1], '2027-01-04 07:59:00');
check('bozuk metin', tariff_parse_period('yok') === null ? '1' : '0', '1');

/* --- 2) Excel satırları --- */
$header = ['ÜRÜN İSMİ','BARKOD','SATICI STOK KODU','BEDEN','MODEL KODU','KATEGORİ','MARKA','STOK',
    '1.Fiyat Alt Limit','2.Fiyat Üst Limiti','2.Fiyat Alt Limit','3.Fiyat Üst Limiti','3.Fiyat Alt Limit','4.Fiyat Üst Limiti',
    'Tarih aralığı (7 Gün)','1.KOMİSYON','2.KOMİSYON','3.KOMİSYON','4.KOMİSYON',
    'KOMİSYONA ESAS FİYAT','GÜNCEL KOMİSYON','GÜNCEL TSF','Müşterinin Gördüğü Güncel Fiyat','Plus Müşterinin Gördüğü Fiyat'];
$row1 = ['Perde','p-1','','100 x 240','model1','Fon Perde','Marka',18860,
    634.0,633.99,614.74,614.73,596.9,596.89,'3 Aralık 08.00-10 Aralık 07.59',
    21.0,20.6,20.2,19.7,694.0,21.0,694.0,694.0,680.12];
$row2 = ['Tül','p-2','','','model2','Tül Perde','Marka',5,
    721.54,721.53,684.48,684.47,631.79,631.78,'3 Aralık 08.00-10 Aralık 07.59',
    21.0,20.3,19.5,18.2,956.0,21.0,956.0,956.0,936.0];
// aynı ürünün ikinci varyantı (bant seçimi tüm varyantlara uygulanmalı)
$row3 = ['Perde','p-1b','','120 x 200','model1','Fon Perde','Marka',7,
    634.0,633.99,614.74,614.73,596.9,596.89,'3 Aralık 08.00-10 Aralık 07.59',
    21.0,20.6,20.2,19.7,694.0,21.0,694.0,694.0,680.12];
$parsed = tariff_parse_commission_rows([$header, $row1, $row2, $row3]);
check('satır sayısı', (string)count($parsed['items']), '3');
$it = $parsed['items'][0];
check('band1 start', calc_format($it['p1_start']), '634,00');
check('band1 end (TSF)', calc_format($it['p1_end']), '694,00');
check('band2', calc_format($it['p2_end']), '633,99');
check('band4 end', calc_format($it['p4_end']), '596,89');
check('oran 2', calc_format($it['r2']), '20,60');
check('dönem okundu', $parsed['period'][0] ?? '', '2026-12-03 08:00:00');

/* --- 3) Kaydet + bant sorgusu --- */
$file = sys_get_temp_dir() . '/covisca-tariff-' . bin2hex(random_bytes(4)) . '.sqlite';
$db = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('PRAGMA foreign_keys = ON;');
covisca_migrate($db);
$db->exec("INSERT INTO users (id, email, password_hash) VALUES (3, 'x@y.com', 'h')");

$imp = tariff_import($db, 3, 'trendyol', $parsed, 'tarife.xlsx');
check('içe aktarma', !empty($imp['ok']) ? '1' : '0', '1');
check('kaydedilen satır', (string)($imp['rows'] ?? 0), '3');

$hit = tariff_lookup($db, 3, 'trendyol', 'p-2', 721.53, '2026-12-05 10:00:00');
check('band 2 oranı', calc_format((float)($hit['rate'] ?? 0)), '20,30');
check('band numarası', (string)($hit['band'] ?? 0), '2');

$hit = tariff_lookup($db, 3, 'trendyol', 'p-2', 500.0, '2026-12-05 10:00:00');
check('band 4 oranı', calc_format((float)($hit['rate'] ?? 0)), '18,20');

$hit = tariff_lookup($db, 3, 'trendyol', 'p-2', 721.53, '2026-12-20 10:00:00');
check('dönem dışı → bulunamaz', $hit === null ? '1' : '0', '1');

/* --- 4) Tahmini komisyonu düzelt --- */
$db->exec("INSERT INTO orders (id, user_id, marketplace, order_number, package_id, status, sale, cost, commission, cargo, cargo_source, service_fee, net_kdv, stopaj, profit, margin, ratio, order_date)
           VALUES (11, 3, 'trendyol', 'ORD1', 'a', 'Shipped', 721.53, 300, 0, 0, 'tarife', 13.19, 0, 0, 0, 0, 0, '2026-12-05 10:00:00')");
$db->exec("UPDATE orders SET commission_estimated = 1 WHERE id = 11");
$db->exec("INSERT INTO order_lines (order_id, barcode, quantity, price, sale, cost, commission_rate, vat_rate, cost_vat_rate, commission_estimated)
           VALUES (11, 'p-2', 1, 721.53, 721.53, 300, 21, 10, 10, 1)");

$app = tariff_apply_estimates($db, 3, 'trendyol');
check('düzeltilen satır', (string)$app['fixed'], '1');
check('bulunamayan', (string)$app['missing'], '0');

$line = $db->query("SELECT commission_rate, commission_estimated FROM order_lines WHERE order_id = 11")->fetch(PDO::FETCH_ASSOC);
check('satır oranı güncellendi', calc_format((float)$line['commission_rate']), '20,30');
check('tahmin bayrağı kalktı', (string)$line['commission_estimated'], '0');

$ord = $db->query("SELECT commission, commission_estimated, profit FROM orders WHERE id = 11")->fetch(PDO::FETCH_ASSOC);
check('sipariş komisyonu', calc_format((float)$ord['commission']), '146,47');
check('sipariş bayrağı', (string)$ord['commission_estimated'], '0');
check('kâr hesaplandı', (float)$ord['profit'] != 0.0 ? '1' : '0', '1');

/* --- 5) Seçim + Trendyol'a yüklenecek dosya --- */
$uplId = (int)$imp['upload_id'];
$item0 = $parsed['items'][0];
$rc = tariff_set_selection($db, $uplId, $item0['title'], $item0['model_code'], 2);
check('seçim satır sayısı (tüm varyantlar)', (string)$rc, '2');
check('seçili sayısı', (string)tariff_selected_count($db, $uplId), '2');

$exp = tariff_export_rows($db, $uplId);
check('başlık sayısı', (string)count($exp[0]), '30');
check('yeni TSF başlığı', $exp[0][25], 'YENİ TSF (FİYAT GÜNCELLE)');

$row1 = $exp[1];
check('seçili satır fiyatı (band 2 üst sınır)', calc_format((float)$row1[25]), '633,99');
check('tarife seçimi', (string)$row1[27], '7 Günlük Fiyat');
$row2 = $exp[2];
check('seçili olmayan satır mevcut fiyatla dolu', $row2[25] !== null && (float)$row2[25] === (float)$row2[21] ? '1' : '0', '1');
check('seçili olmayan satır etiketi', (string)$row2[27], 'Mevcut Fiyat');

// Tek varyant seçimi: aynı ürünün bir varyantını 4. banda al → diğerleri değişmez
tariff_set_variant_selection($db, $uplId, 'p-1b', 4);
check('varyant seçimi toplamı', (string)tariff_selected_count($db, $uplId), '2');
$p1b = $db->query("SELECT selected_band, selected_price FROM promo_items WHERE upload_id = {$uplId} AND barcode = 'p-1b'")->fetch(PDO::FETCH_ASSOC);
check('varyant bandı', (string)$p1b['selected_band'], '4');
check('varyant fiyatı', calc_format((float)$p1b['selected_price']), '596,89');
$p1 = $db->query("SELECT selected_band, selected_price FROM promo_items WHERE upload_id = {$uplId} AND barcode = 'p-1'")->fetch(PDO::FETCH_ASSOC);
check('diğer varyant korunur', (string)$p1['selected_band'], '2');

// Toplu seçim: barkod listesinden ürünün tüm varyantları
$bulk = tariff_set_selection_barcodes($db, $uplId, ['p-2'], 3);
check('toplu seçim satırı', (string)$bulk, '1');
check('toplu seçim toplamı', (string)tariff_selected_count($db, $uplId), '3');

tariff_clear_selections($db, $uplId);
check('seçimler temizlendi', (string)tariff_selected_count($db, $uplId), '0');

/* --- 6) XLSX yaz/oku turu --- */
require __DIR__ . '/../lib/xlsx_write.php';
$xp = sys_get_temp_dir() . '/covisca-w-' . bin2hex(random_bytes(4)) . '.xlsx';
$ok = xlsx_write($xp, [['BARKOD', 'FİYAT'], ['000123', 12.5], ['abc', 0]], 'Test');
check('xlsx yazıldı', $ok ? '1' : '0', '1');
require_once __DIR__ . '/../lib/xlsx.php';
$back = xlsx_read_rows($xp, 0);
check('xlsx satır', (string)count($back), '3');
check('xlsx metin barkod korunur', (string)$back[1][0], '000123');
check('xlsx sayı', calc_format((float)$back[1][1]), '12,50');
@unlink($xp);

/* --- 7) Orijinal şablonu bozmadan hücre yamalama (Trendyol komisyon yüklemesi şartı) --- */
$srcZip = sys_get_temp_dir() . '/covisca-tpl-' . bin2hex(random_bytes(4)) . '.xlsx';
$dstZip = sys_get_temp_dir() . '/covisca-tpl-out-' . bin2hex(random_bytes(4)) . '.xlsx';
$z = new ZipArchive();
$z->open($srcZip, ZipArchive::CREATE | ZipArchive::OVERWRITE);
$sheet = '<?xml version="1.0" encoding="UTF-8"?><worksheet><sheetData>'
    . '<row r="1"><c r="A1" s="5" t="inlineStr"><is><t>eski</t></is></c>'
    . '<c r="B1" s="7" t="n"><v>10</v></c>'
    . '<c r="Z1" s="7"></c></row></sheetData></worksheet>';
$z->addFromString('xl/worksheets/sheet1.xml', $sheet);
$z->addFromString('xl/drawings/drawing1.xml', '<drawing/>');
$z->addFromString('marker.txt', 'korunmali');
$z->close();

$patched = xlsx_patch_cells($srcZip, $dstZip, [
    'A1' => ['value' => 'yeni', 'type' => 'inlineStr'],
    'B1' => ['value' => 20, 'type' => 'n'],
    'Z1' => ['value' => 694, 'type' => 'n'],
]);
check('yama başarılı', $patched ? '1' : '0', '1');
$oz = new ZipArchive();
$oz->open($dstZip);
$oxml = (string)$oz->getFromName('xl/worksheets/sheet1.xml');
check('stil korunur (s=5)', str_contains($oxml, 'r="A1" s="5"') ? '1' : '0', '1');
check('stil korunur (s=7)', str_contains($oxml, 'r="B1" s="7"') ? '1' : '0', '1');
check('metin güncellendi', str_contains($oxml, '<t xml:space="preserve">yeni</t>') ? '1' : '0', '1');
check('sayı güncellendi', str_contains($oxml, '<c r="B1" s="7" t="n"><v>20</v></c>') ? '1' : '0', '1');
check('boş hücre dolduruldu', str_contains($oxml, '<c r="Z1" s="7" t="n"><v>694</v></c>') ? '1' : '0', '1');
check('drawing korunur', $oz->getFromName('xl/drawings/drawing1.xml') !== false ? '1' : '0', '1');
check('diğer dosya korunur', (string)$oz->getFromName('marker.txt'), 'korunmali');
$oz->close();
@unlink($srcZip);
@unlink($dstZip);

/* --- 8) Plus için shared-string normalizasyonu (inlineStr okunmuyor; Ürün Id sayısal) --- */
$s8src = sys_get_temp_dir() . '/covisca-s8-' . bin2hex(random_bytes(4)) . '.xlsx';
$s8dst = sys_get_temp_dir() . '/covisca-s8o-' . bin2hex(random_bytes(4)) . '.xlsx';
$z8 = new ZipArchive();
$z8->open($s8src, ZipArchive::CREATE | ZipArchive::OVERWRITE);
$z8->addFromString('xl/worksheets/sheet1.xml',
    '<?xml version="1.0" encoding="UTF-8"?><worksheet><sheetData>'
    . '<row r="1"><c r="B1" s="2" t="inlineStr"><is><t>Ürün Id</t></is></c></row>'
    . '<row r="2"><c r="B2" s="3" t="inlineStr"><is><t>123</t></is></c>'
    . '<c r="C2" s="4" t="inlineStr"><is><t>abc</t></is></c></row></sheetData></worksheet>');
$z8->addFromString('xl/sharedStrings.xml',
    '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
    . '<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" count="0" uniqueCount="0"></sst>');
$z8->addFromString('marker.txt', 'korunmali');
$z8->close();

$norm = xlsx_shared_normalize($s8src, $s8dst, ['B']);
check('normalize başarılı', $norm ? '1' : '0', '1');
$oz8 = new ZipArchive();
$oz8->open($s8dst);
$oxml8 = (string)$oz8->getFromName('xl/worksheets/sheet1.xml');
$osst8 = (string)$oz8->getFromName('xl/sharedStrings.xml');
check('satır1 başlık shared (sayıya çevrilmez)', str_contains($oxml8, '<c r="B1" s="2" t="s">') ? '1' : '0', '1');
check('başlık metni korunur', str_contains($osst8, 'Ürün Id') ? '1' : '0', '1');
check('veri satırı Ürün Id sayısal', str_contains($oxml8, '<c r="B2" s="3" t="n"><v>123</v></c>') ? '1' : '0', '1');
check('metin shared string', str_contains($oxml8, '<c r="C2" s="4" t="s">') ? '1' : '0', '1');
check('inlineStr kalmadı', preg_match('/t="inlineStr"/', $oxml8) ? '0' : '1', '1');
check('normalize marker korunur', (string)$oz8->getFromName('marker.txt'), 'korunmali');
$oz8->close();
@unlink($s8src);
@unlink($s8dst);

@unlink($file);
if ($failed > 0) {
    fwrite(STDERR, "{$failed} kontrol BAŞARISIZ.\n");
    exit(1);
}
echo "✔ PHP komisyon tarifesi testi geçti: {$passed} kontrol.\n";
