<?php
declare(strict_types=1);

/*
 * covisca — CSV maliyet içe aktarma + toplu girme altın testi.
 */

require __DIR__ . '/../lib/crypto.php';
require __DIR__ . '/../lib/db.php';
require __DIR__ . '/../lib/auth.php';
require __DIR__ . '/../lib/csv.php';
require __DIR__ . '/../lib/products.php';

$passed = 0;
$failed = 0;
function check(string $label, string $actual, string $expected): void {
    global $passed, $failed;
    if ($actual === $expected) { $passed++; }
    else { $failed++; fwrite(STDERR, "  ✗ {$label}: beklenen \"{$expected}\", alınan \"{$actual}\"\n"); }
}

/* --- 1) CSV ayrıştırma (5 sütunlu şablon + Türkçe ondalık) --- */
{
    $csv = "barkod;urun;satis_fiyati;maliyet;kargo\n"
        . "1001;Kılıf;717,74;400;65\n"
        . "1002;Şarj;200;100,50;\n"
        . "1003;Boş maliyet;300;;\n";
    $rows = csv_parse_costs($csv);
    check('satır adedi (boş maliyet atlandı)', (string)count($rows), '2');
    check('1001 barkod', $rows[0]['barcode'], '1001');
    check('1001 maliyet', calc_format($rows[0]['cost']), '400,00');
    check('1001 kargo', calc_format((float)$rows[0]['cargo']), '65,00');
    check('1002 maliyet (virgül ondalık)', calc_format($rows[1]['cost']), '100,50');
    check('1002 kargo null', $rows[1]['cargo'] === null ? '1' : '0', '1');
}

/* --- 2) CSV ayrıştırma (kısa + virgül ayraç + tırnaklı sayısal barkod) --- */
{
    $rows = csv_parse_costs("1001,400\n1002,200\n");
    check('kısa biçim adedi', (string)count($rows), '2');
    check('kısa biçim maliyet', calc_format($rows[0]['cost']), '400,00');

    $rows2 = csv_parse_costs("\"8682157066645\";400,50\n\"abc123\";101\n");
    check('tırnaklı sayısal barkod korunur', $rows2[0]['barcode'], '8682157066645');
    check('tırnaklı barkod maliyeti', calc_format($rows2[0]['cost']), '400,50');
    check('harfli barkod korunur', $rows2[1]['barcode'], 'abc123');
}

/* --- 3) Toplu maliyet girme --- */
{
    $mem = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    covisca_migrate($mem);
    $reg = auth_register($mem, 'toplu@covisca.com', '12345678');
    $uid = (int)$reg['id'];

    require __DIR__ . '/../lib/sync.php';
    sync_upsert_catalog($mem, $uid, 'trendyol', [
        ['barcode' => '1001', 'name' => 'Kılıf', 'price' => 717.74, 'vat_rate' => 20, 'commission_rate' => 19],
        ['barcode' => '1002', 'name' => 'Şarj', 'price' => 200, 'vat_rate' => 20, 'commission_rate' => 19],
    ]);

    $r = product_set_costs_bulk($mem, $uid, 'trendyol', [
        ['barcode' => '1001', 'cost' => 400, 'cargo' => 65],
        ['barcode' => '1002', 'cost' => 100.5],
        ['barcode' => '9999', 'cost' => 50],
    ]);
    check('toplu ok adedi', (string)$r['ok'], '2');
    check('toplu hata adedi', (string)$r['fail'], '1');
    check('toplu hata herbiri', count($r['errors']) === 1 ? '1' : '0', '1');

    $p = $mem->query("SELECT cost, cargo FROM products WHERE barcode = '1001'")->fetch();
    check('toplu maliyet 1001', calc_format((float)$p['cost']), '400,00');
    check('toplu kargo 1001', calc_format((float)$p['cargo']), '65,00');
}

if ($failed > 0) {
    fwrite(STDERR, "{$failed} kontrol BAŞARISIZ.\n");
    exit(1);
}
echo "✔ PHP CSV maliyet testi geçti: {$passed} kontrol.\n";
