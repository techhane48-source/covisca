<?php
declare(strict_types=1);

/*
 * covisca — kampanya Excel ayrıştırma + indirim kuralı + dışa aktarma testi.
 * Melontik'in kabul ettiği format: "Maksimum Girebileceğin Fiyat" + "Kampanya İndirimi Öncesi Fiyat".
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
    ['Barkod', 'Ürün Adı', 'Mevcut Satış Fiyatı', 'Maksimum Girebileceğin Fiyat', 'Kampanya İndirimi Öncesi Fiyat', 'ListingId'],
    ['BC1', 'Ürün 1', '1.399,80', '699,90', '', 'L1'],
    ['BC2', 'Ürün 2', '1731.0', '1731.0', '', 'L2'],
];
$parsed = campaign_parse($rows);
check('satır sayısı', (string)count($parsed['rows']), '2');
check('maksimum fiyat TR formatı', calc_format($parsed['rows'][0]['max_price']), '699,90');
check('mevcut fiyat', calc_format($parsed['rows'][0]['current_price']), '1.399,80');
check('fiyat sütunu', (string)$parsed['price_col'], '4');
check('üst satır yok', (string)count(array_filter($parsed['top'], static fn($v) => trim((string)$v) !== '')), '0');

// Melontik'in reddettiği eski/yankış dosya kabul edilmemeli.
$wrong = [
    ['Barkod', 'Ürün Adı', 'İndirim Uygulanmadan Önceki Maksimum Fiyat'],
    ['BC1', 'Ürün 1', '699.9'],
];
check('yanlış dosya reddedilir', (string)count(campaign_parse($wrong)['rows']), '0');

// İndirim kuralı (melontik canlı doğrulaması: 1731 → 1631, 699.9 → 699.9).
check('sepet TL: eşik üstü', calc_format(campaign_effective_price(1731, 'fixed_cart_discount', 1000, 100)), '1.631,00');
check('sepet TL: eşik altı', calc_format(campaign_effective_price(699.9, 'fixed_cart_discount', 1000, 100)), '699,90');
check('sepet %: eşik üstü', calc_format(campaign_effective_price(1000, 'percentage_cart_discount', 1000, 10)), '900,00');
check('ürün TL', calc_format(campaign_effective_price(500, 'fixed_item_discount', 0, 100)), '400,00');
check('ürün %', calc_format(campaign_effective_price(500, 'percentage_item_discount', 0, 10)), '450,00');

// Dışa aktarma: yüklenen başlıklar korunur, seçilen ürünün fiyatı maksimumun üstündeyse maksimuma çekilir.
$tmp = sys_get_temp_dir() . '/covisca-campaign-test.xlsx';
$dbRows = [
    ['barcode' => 'BC1', 'max_price' => 699.9, 'seller_price' => 699.9, 'profit' => -100.25, 'margin' => -14.32,
        'raw_json' => json_encode(['BC1', 'Ürün 1', '1399.8', '699.9', '', 'L1'])],
    ['barcode' => 'BC2', 'max_price' => 1731, 'seller_price' => 1731, 'profit' => 219.47, 'margin' => 13.46,
        'raw_json' => json_encode(['BC2', 'Ürün 2', '1731.0', '1731.0', '', 'L2'])],
];
campaign_export_xlsx($tmp, 'Test', $parsed['headers'], $parsed['top'], (int)$parsed['price_col'],
    $dbRows, ['BC1' => true, 'BC2' => true], ['BC1' => 9999, 'BC2' => 1500]);
$out = xlsx_read_rows($tmp, 4);
check('başlık barkod', (string)$out[0][0], 'Barkod');
check('başlık kampanya fiyatı', (string)$out[0][4], 'Kampanya İndirimi Öncesi Fiyat');
check('başlık kâr tutarı', (string)$out[0][6], 'Kar Tutarı');
check('başlık kâr/satış', (string)$out[0][7], 'Kar/Satış Fiyatı (%)');
check('seçilen BC1 maksimuma çekildi', (string)$out[1][4], '699.9');
check('seçilen BC1 kâr', (string)$out[1][6], '-100.25');
check('seçilen BC2 fiyatı', (string)$out[2][4], '1500');
check('seçilen BC2 kâr', (string)$out[2][6], '219.47');
@unlink($tmp);

// Sadece seçilenler: seçilmeyen satır dosyaya hiç yazılmaz.
$tmp2 = sys_get_temp_dir() . '/covisca-campaign-test-2.xlsx';
campaign_export_xlsx($tmp2, 'Test', $parsed['headers'], $parsed['top'], (int)$parsed['price_col'],
    $dbRows, ['BC1' => true], ['BC1' => 650]);
$out2 = xlsx_read_rows($tmp2, 5);
check('sadece seçilen: başlık + 1 satır', (string)count($out2), '2');
check('sadece seçilen: doğru barkod', (string)$out2[1][0], 'BC1');
check('sadece seçilen: fiyat', (string)$out2[1][4], '650');
@unlink($tmp2);

// DB içe aktarma + kâr hesabı (sepet indirimi eşik altında → indirim yok)
$mem = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
covisca_migrate($mem);
$reg = auth_register($mem, 'campaign@covisca.com', '12345678');
$uid = (int)$reg['id'];
$mem->prepare("INSERT INTO products (user_id, marketplace, barcode, name, price, cost, desi, kdv, cost_vat, commission_rate, updated_at)
    VALUES (?, 'trendyol', 'BC1', 'Ürün 1', 1399.8, 400, 2, 20, 20, 21, datetime('now'))")->execute([$uid]);
$res = campaign_import($mem, $uid, $parsed, 'test.xlsx', 'trendyol', ['type' => 'fixed_cart_discount', 'condition' => 1000, 'reward' => 100]);
check('içe aktarma ok', !empty($res['ok']) ? '1' : '0', '1');
$up = campaign_current_upload($mem, $uid);
check('yükleme kaydı', $up !== null ? '1' : '0', '1');
$r = campaign_rows($mem, (int)$up['id']);
check('DB satır sayısı', (string)count($r), '2');
check('BC1 eşik altı → hesaplama fiyatı maksimum', calc_format((float)$r[0]['calc_price']), '699,90');
check('BC1 kâr hesaplandı', $r[0]['profit'] !== null ? '1' : '0', '1');
check('başlıklar saklandı', (string)(json_decode((string)$up['headers_json'], true)[0] ?? ''), 'Barkod');

if ($failed > 0) {
    fwrite(STDERR, "{$failed} kontrol BAŞARISIZ.\n");
    exit(1);
}
echo "✔ PHP kampanya kurucu testi geçti: {$passed} kontrol.\n";
