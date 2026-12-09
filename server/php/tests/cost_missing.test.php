<?php
declare(strict_types=1);

/*
 * covisca — maliyeti eksik sipariş testi.
 * Melontik davranışı: maliyeti olmayan siparişte kâr hesaplanmaz (0), ciroya girer,
 * kâr toplamlarına katılmaz.
 */

require __DIR__ . '/../lib/crypto.php';
require __DIR__ . '/../lib/db.php';
require __DIR__ . '/../lib/engine.php';
require __DIR__ . '/../lib/order.php';
require __DIR__ . '/../lib/sync.php';
require __DIR__ . '/../lib/map.php';
require __DIR__ . '/../lib/finance.php';

$passed = 0;
$failed = 0;
function check(string $label, string $actual, string $expected): void {
    global $passed, $failed;
    if ($actual === $expected) { $passed++; }
    else { $failed++; fwrite(STDERR, "  ✗ {$label}: beklenen \"{$expected}\", alınan \"{$actual}\"\n"); }
}

$file = sys_get_temp_dir() . '/covisca-missing-' . bin2hex(random_bytes(4)) . '.sqlite';
$db = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('PRAGMA foreign_keys = ON;');
covisca_migrate($db);
$db->exec("INSERT INTO users (id, email, password_hash) VALUES (6, 'm@m.com', 'h')");

sync_store_orders($db, 6, 'trendyol', [
    [
        'order_number' => 'M1', 'package_id' => 'a', 'status' => 'Delivered', 'cargo' => 0,
        'order_date' => '2026-12-01 10:00:00',
        'lines' => [['barcode' => 'yok', 'quantity' => 1, 'sale' => 100, 'cost' => 100, 'commission_rate' => 20, 'vat_rate' => 10, 'cost_vat_rate' => 10, 'cost_missing' => 1]],
    ],
    [
        'order_number' => 'M2', 'package_id' => 'a', 'status' => 'Delivered', 'cargo' => 0,
        'order_date' => '2026-12-02 10:00:00',
        'lines' => [['barcode' => 'var', 'quantity' => 1, 'sale' => 200, 'cost' => 100, 'commission_rate' => 20, 'vat_rate' => 10, 'cost_vat_rate' => 10]],
    ],
]);

$m1 = $db->query("SELECT cost_missing, profit, margin FROM orders WHERE order_number = 'M1'")->fetch(PDO::FETCH_ASSOC);
check('maliyeti eksik bayrağı', (string)$m1['cost_missing'], '1');
check('maliyeti eksik kâr 0', calc_format((float)$m1['profit']), '0,00');
check('maliyeti eksik marj 0', calc_format((float)$m1['margin']), '0,00');

$m2 = $db->query("SELECT cost_missing, profit FROM orders WHERE order_number = 'M2'")->fetch(PDO::FETCH_ASSOC);
check('maliyeti olan bayrak 0', (string)$m2['cost_missing'], '0');
check('maliyeti olan kâr', calc_format((float)$m2['profit']), '44,77');

$l = $db->query("SELECT cost_missing FROM order_lines WHERE barcode = 'yok'")->fetchColumn();
check('satır bayrağı', (string)$l, '1');

$pp = period_profit_summary($db, 6, 'trendyol', '2026-12-01 00:00:00', '2026-12-03 00:00:00');
check('kâra giren sipariş sayısı', (string)$pp['orders']['count'], '1');
check('kâra giren ciro', calc_format($pp['orders']['sale']), '200,00');
check('tüm ciro', calc_format($pp['sale_all']), '300,00');
check('maliyeti eksik sipariş', (string)$pp['missing_cost_count'], '1');
check('marj yalnız maliyetli ciroya göre', calc_format($pp['real_margin']), '22,39');

@unlink($file);
if ($failed > 0) {
    fwrite(STDERR, "{$failed} kontrol BAŞARISIZ.\n");
    exit(1);
}
echo "✔ PHP maliyeti eksik sipariş testi geçti: {$passed} kontrol.\n";
