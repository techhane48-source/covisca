<?php
declare(strict_types=1);

/*
 * covisca — kampanya Excel ayrıştırma + dışa aktarma testi.
 * Melontik'in kabul ettiği format: "Kampanya Maksimum Fiyatı" + "Kampanya Fiyatı".
 */

require __DIR__ . '/../lib/crypto.php';
require __DIR__ . '/../lib/db.php';
require __DIR__ . '/../lib/auth.php';
require __DIR__ . '/../lib/campaign_builder.php';
require __DIR__ . '/../lib/xlsx.php';

$passed = 0;
$failed = 0;
function check(string $label, string $actual, string $expected): void {
    global $passed, $failed;
    if ($actual === $expected) { $passed++; }
    else { $failed++; fwrite(STDERR, "  ✗ {$label}: beklenen \"{$expected}\", alınan \"{$actual}\"\n"); }
}

$rows = [
    ['', '', '', '', 'Test Kampanyası - 123', ''],
    ['Barkod', 'Ürün Adı', 'Mevcut Satış Fiyatı', 'Kampanya Maksimum Fiyatı', 'Kampanya Fiyatı', 'ListingId'],
    ['BC1', 'Ürün 1', '1.399,80', '699,90', '', 'L1'],
    ['BC2', 'Ürün 2', '1731.0', '1731.0', '', 'L2'],
];
$parsed = campaign_parse($rows);
check('kampanya adı', $parsed['campaign_name'], 'Test Kampanyası - 123');
check('satır sayısı', (string)count($parsed['rows']), '2');
check('maksimum fiyat TR formatı', calc_format($parsed['rows'][0]['max_price']), '699,90');
check('mevcut fiyat', calc_format($parsed['rows'][0]['current_price']), '1.399,80');
check('fiyat sütunu', (string)$parsed['price_col'], '4');

// Yanlış dosya (melontik'in reddettiği format) kabul edilmemeli.
$wrong = [
    ['', '', ''],
    ['Barkod', 'Ürün Adı', 'İndirim Uygulanmadan Önceki Maksimum Fiyat'],
    ['BC1', 'Ürün 1', '699.9'],
];
$bad = campaign_parse($wrong);
check('yanlış dosya reddedilir', (string)count($bad['rows']), '0');

// Dışa aktarma: başlıklar korunur, seçilen ürünün fiyatı maksimumun üstündeyse maksimuma çekilir.
$tmp = sys_get_temp_dir() . '/covisca-campaign-test.xlsx';
$dbRows = [
    ['barcode' => 'BC1', 'max_price' => 699.9, 'seller_price' => 699.9,
        'raw_json' => json_encode(['BC1', 'Ürün 1', '1399.8', '699.9', '', 'L1'])],
    ['barcode' => 'BC2', 'max_price' => 1731, 'seller_price' => 1731,
        'raw_json' => json_encode(['BC2', 'Ürün 2', '1731.0', '1731.0', '', 'L2'])],
];
campaign_export_xlsx($tmp, 'Test Kampanyası - 123', $parsed['headers'], $parsed['top'], (int)$parsed['price_col'],
    $dbRows, ['BC1' => true, 'BC2' => true], ['BC1' => 9999, 'BC2' => 1500]);
$out = xlsx_read_rows($tmp, 4);
check('üst satır kampanya', (string)$out[0][4], 'Test Kampanyası - 123');
check('başlık barkod', (string)$out[1][0], 'Barkod');
check('başlık kampanya fiyatı', (string)$out[1][4], 'Kampanya Fiyatı');
check('seçilen BC1 maksimuma çekildi', (string)$out[2][4], '699.9');
check('seçilen BC2 fiyatı', (string)$out[3][4], '1500');
@unlink($tmp);

// DB içe aktarma + kâr hesabı
$mem = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
covisca_migrate($mem);
$reg = auth_register($mem, 'campaign@covisca.com', '12345678');
$uid = (int)$reg['id'];
$mem->prepare("INSERT INTO products (user_id, marketplace, barcode, name, price, cost, desi, kdv, cost_vat, commission_rate, updated_at)
    VALUES (?, 'trendyol', 'BC1', 'Ürün 1', 1399.8, 400, 2, 20, 20, 21, datetime('now'))")->execute([$uid]);
$res = campaign_import($mem, $uid, $parsed, 'test.xlsx');
check('içe aktarma ok', !empty($res['ok']) ? '1' : '0', '1');
$up = campaign_current_upload($mem, $uid);
check('yükleme kaydı', $up !== null ? '1' : '0', '1');
$r = campaign_rows($mem, (int)$up['id']);
check('DB satır sayısı', (string)count($r), '2');
check('BC1 kâr hesaplandı', $r[0]['profit'] !== null ? '1' : '0', '1');
check('başlıklar saklandı', (string)(json_decode((string)$up['headers_json'], true)[0] ?? ''), 'Barkod');

if ($failed > 0) {
    fwrite(STDERR, "{$failed} kontrol BAŞARISIZ.\n");
    exit(1);
}
echo "✔ PHP kampanya kurucu testi geçti: {$passed} kontrol.\n";
