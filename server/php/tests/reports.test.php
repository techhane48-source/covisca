<?php
declare(strict_types=1);

/*
 * covisca — rapor katmanı testi: satır kârı paylaşımı, kategori toplama, iade özeti.
 */

require __DIR__ . '/../lib/crypto.php';
require __DIR__ . '/../lib/db.php';
require __DIR__ . '/../lib/engine.php';
require __DIR__ . '/../lib/reports.php';

$passed = 0;
$failed = 0;
function check(string $label, string $actual, string $expected): void {
    global $passed, $failed;
    if ($actual === $expected) { $passed++; }
    else { $failed++; fwrite(STDERR, "  ✗ {$label}: beklenen \"{$expected}\", alınan \"{$actual}\"\n"); }
}

$file = sys_get_temp_dir() . '/covisca-reports-' . bin2hex(random_bytes(4)) . '.sqlite';
$db = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('PRAGMA foreign_keys = ON;');
covisca_migrate($db);
$db->exec("INSERT INTO users (id, email, password_hash) VALUES (9, 'r@r.com', 'h')");

// Ürünler (kategori bilgisi rapor için)
$db->exec("INSERT INTO products (user_id, marketplace, barcode, name, category) VALUES (9,'trendyol','a','Ürün A','Kategori X')");
$db->exec("INSERT INTO products (user_id, marketplace, barcode, name, category) VALUES (9,'trendyol','b','Ürün B','Kategori X')");
$db->exec("INSERT INTO products (user_id, marketplace, barcode, name, category) VALUES (9,'trendyol','c','Ürün C','Kategori Y')");

// Sipariş 1: iki satırlı, aktif
$db->exec("INSERT INTO orders (id,user_id,marketplace,order_number,package_id,status,sale,cost,commission,cargo,cargo_source,service_fee,net_kdv,stopaj,profit,margin,ratio,order_date)
           VALUES (1,9,'trendyol','O1','p1','Shipped',300,150,30,30,'tarife',13.19,0,0,76.81,0,0,'2026-12-01 10:00:00')");
$db->exec("INSERT INTO order_lines (order_id,barcode,quantity,sale,cost,commission_rate,vat_rate,cost_vat_rate,net_vat,stopaj) VALUES (1,'a',1,100,50,10,10,10,0,0)");
$db->exec("INSERT INTO order_lines (order_id,barcode,quantity,sale,cost,commission_rate,vat_rate,cost_vat_rate,net_vat,stopaj) VALUES (1,'b',2,200,100,10,10,10,0,0)");

// Sipariş 2: tam iade (satır iade adedi ile işaretlenir; melontik: iade satırı aktif kâra girmez)
$db->exec("INSERT INTO orders (id,user_id,marketplace,order_number,package_id,status,sale,cost,commission,cargo,cargo_source,service_fee,net_kdv,stopaj,profit,margin,ratio,order_date,return_count,return_delivery_loss)
           VALUES (2,9,'trendyol','O2','p2','Returned',0,0,0,0,'tarife',0,0,0,0,0,0,'2026-12-02 10:00:00',1,20)");
$db->exec("INSERT INTO order_lines (order_id,barcode,quantity,sale,sale_orig,cost,commission_rate,vat_rate,cost_vat_rate,returned_qty,net_vat,stopaj) VALUES (2,'c',1,0,150,0,10,10,10,1,0,0)");

$rows = report_product_rows($db, 9, 'trendyol', '2026-12-01 00:00:00', '2026-12-03 00:00:00');
$byBc = [];
foreach ($rows as $r) $byBc[$r['barcode']] = $r;

check('ürün sayısı', (string)count($rows), '3');
check('A satış', calc_format($byBc['a']['sale']), '100,00');
check('A kâr (gider payı düşülmüş)', calc_format($byBc['a']['profit']), '25,60');
check('B kâr', calc_format($byBc['b']['profit']), '51,21');
check('A+B toplam kâr', calc_format($byBc['a']['profit'] + $byBc['b']['profit']), '76,81');
check('C iade tutarı', calc_format($byBc['c']['return_sale']), '150,00');
check('C iade adedi', (string)$byBc['c']['return_qty'], '1');
check('C iade kargo', calc_format($byBc['c']['return_cargo']), '20,00');
check('iade edilen satır aktif kâra girmez', calc_format($byBc['c']['profit']), '0,00');

$cats = report_category_rows($rows);
$catMap = [];
foreach ($cats as $c) $catMap[$c['category']] = $c;
check('kategori X satış', calc_format($catMap['Kategori X']['sale']), '300,00');
check('kategori X kâr', calc_format($catMap['Kategori X']['profit']), '76,81');
check('kategori Y iade kargo', calc_format($catMap['Kategori Y']['return_cargo']), '20,00');

$sum = report_return_summary($rows);
check('iade özet tutarı', calc_format($sum['return_sale']), '150,00');
check('iade özet adedi', (string)$sum['return_qty'], '1');
check('iade özet kargosu', calc_format($sum['return_cargo']), '20,00');
check('toplam satış (aktif+iade)', calc_format($sum['total_sale']), '450,00');

@unlink($file);
if ($failed > 0) {
    fwrite(STDERR, "{$failed} kontrol BAŞARISIZ.\n");
    exit(1);
}
echo "✔ PHP rapor katmanı testi geçti: {$passed} kontrol.\n";
