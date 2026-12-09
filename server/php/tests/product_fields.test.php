<?php
declare(strict_types=1);

/*
 * covisca — ürün alan güncelleme (maliyet / maliyet KDV / desi) testi.
 * Tek çağrıda çoklu alan + maliyet geçmişi kaydı doğrulanır.
 */

require __DIR__ . '/../lib/crypto.php';
require __DIR__ . '/../lib/db.php';
require __DIR__ . '/../lib/engine.php';
require __DIR__ . '/../lib/cargo.php';
require __DIR__ . '/../lib/products.php';

$passed = 0;
$failed = 0;
function check(string $label, string $actual, string $expected): void {
    global $passed, $failed;
    if ($actual === $expected) { $passed++; }
    else { $failed++; fwrite(STDERR, "  ✗ {$label}: beklenen \"{$expected}\", alınan \"{$actual}\"\n"); }
}

$file = sys_get_temp_dir() . '/covisca-prodfields-' . bin2hex(random_bytes(4)) . '.sqlite';
$db = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('PRAGMA foreign_keys = ON;');
covisca_migrate($db);

$db->exec("INSERT INTO users (id, email, password_hash) VALUES (7, 'x@y.com', 'h')");
$db->exec("INSERT INTO products (user_id, marketplace, barcode, name, price, cost, desi, kdv, cost_vat, commission_rate)
           VALUES (7, 'trendyol', 'abc-1', 'Test Ürün', 1000, NULL, NULL, 20, NULL, 21)");

$r = product_update_fields($db, 7, 'trendyol', 'abc-1', ['cost' => 400.0, 'cost_vat' => 10.0, 'desi' => 3.0]);
check('güncelleme başarılı', $r['ok'] ? '1' : '0', '1');

$row = $db->query("SELECT cost, cost_vat, desi FROM products WHERE barcode = 'abc-1'")->fetch(PDO::FETCH_ASSOC);
check('maliyet yazıldı', calc_format((float)$row['cost']), '400,00');
check('maliyet KDV yazıldı', calc_format((float)$row['cost_vat']), '10,00');
check('desi yazıldı', calc_format((float)$row['desi']), '3,00');

$hist = (int)$db->query("SELECT COUNT(*) FROM cost_history WHERE barcode = 'abc-1'")->fetchColumn();
check('maliyet geçmişine yazıldı', (string)$hist, '1');

$r = product_update_fields($db, 7, 'trendyol', 'abc-1', ['cost' => -5.0]);
check('negatif maliyet reddedilir', $r['ok'] ? '1' : '0', '0');

$r = product_update_fields($db, 7, 'trendyol', 'abc-1', ['cost_vat' => 120.0]);
check('geçersiz KDV reddedilir', $r['ok'] ? '1' : '0', '0');

$r = product_update_fields($db, 7, 'trendyol', 'yok-999', ['cost' => 1.0]);
check('olmayan ürün reddedilir', $r['ok'] ? '1' : '0', '0');

$r = product_update_fields($db, 7, 'trendyol', 'abc-1', ['garbage' => 1]);
check('boş alan kümesi reddedilir', $r['ok'] ? '1' : '0', '0');

/* --- yeni ürün alanları: iade oranı, teslimat tipi, ekstra gider --- */
$r = product_update_fields($db, 7, 'trendyol', 'abc-1', [
    'return_rate' => 12.5, 'delivery_type' => 'hizli', 'extra_expense' => 7.5,
]);
check('yeni alanlar kaydedildi', $r['ok'] ? '1' : '0', '1');
$row = $db->query("SELECT return_rate, delivery_type, extra_expense FROM products WHERE barcode = 'abc-1'")->fetch(PDO::FETCH_ASSOC);
check('iade oranı', calc_format((float)$row['return_rate']), '12,50');
check('teslimat tipi', (string)$row['delivery_type'], 'hizli');
check('ekstra gider', calc_format((float)$row['extra_expense']), '7,50');

$r = product_update_fields($db, 7, 'trendyol', 'abc-1', ['return_rate' => 120]);
check('geçersiz iade oranı reddedilir', $r['ok'] ? '1' : '0', '0');
$r = product_update_fields($db, 7, 'trendyol', 'abc-1', ['delivery_type' => 'ucan']);
check('geçersiz teslimat tipi reddedilir', $r['ok'] ? '1' : '0', '0');

// Ekstra gider ürün kârından düşer
$db->exec("UPDATE products SET price = 1000, commission_rate = 20, desi = 3, kdv = 10, cost = 400, extra_expense = 0 WHERE barcode = 'abc-1'");
$p = $db->query("SELECT barcode, price, cost, desi, kdv, cost_vat, commission_rate, extra_expense FROM products WHERE barcode = 'abc-1'")->fetch(PDO::FETCH_ASSOC);
$base = product_profit($p, 'trendyol');
$db->exec("UPDATE products SET extra_expense = 25 WHERE barcode = 'abc-1'");
$p['extra_expense'] = 25;
$withExtra = product_profit($p, 'trendyol');
check('ekstra gider kârdan düşer (−25)', calc_format($withExtra['profit'] - $base['profit']), '-25,00');

@unlink($file);
if ($failed > 0) {
    fwrite(STDERR, "{$failed} kontrol BAŞARISIZ.\n");
    exit(1);
}
echo "✔ PHP ürün alan güncelleme testi geçti: {$passed} kontrol.\n";
