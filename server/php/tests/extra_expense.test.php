<?php
declare(strict_types=1);

/*
 * covisca — ürün "ekstra gider" ve "teslimat tipi" sipariş kârına giriyor mu?
 * Melontik ürün ayarlarındaki ekstra gider (paketleme/operasyon) satır toplamı olarak,
 * teslimat tipi "Bugün Kargoda" ise hizmet bedeli 5,99 ₺ olarak hesaba katılır.
 * İade edilen adet oranında ekstra gider de düşer. Recalc aynı sonucu üretmeli.
 */

require __DIR__ . '/../lib/crypto.php';
require __DIR__ . '/../lib/db.php';
require __DIR__ . '/../lib/auth.php';
require __DIR__ . '/../lib/engine.php';
require __DIR__ . '/../lib/order.php';
require __DIR__ . '/../lib/sync.php';
require __DIR__ . '/../lib/map.php';
require __DIR__ . '/../lib/recalc.php';

$passed = 0;
$failed = 0;
function check(string $label, string $actual, string $expected): void {
    global $passed, $failed;
    if ($actual === $expected) { $passed++; }
    else { $failed++; fwrite(STDERR, "  ✗ {$label}: beklenen \"{$expected}\", alınan \"{$actual}\"\n"); }
}

$mem = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
covisca_migrate($mem);
$reg = auth_register($mem, 'extra@covisca.com', '12345678');
$uid = (int)$reg['id'];

$ins = $mem->prepare("INSERT INTO products (user_id, marketplace, barcode, name, price, cost, cargo, desi, commission_rate, kdv, cost_vat, extra_expense, delivery_type, updated_at)
    VALUES (?, 'trendyol', ?, ?, 500, 400, NULL, 1, 20, 20, 20, ?, ?, datetime('now'))");
$ins->execute([$uid, 'BC1', 'Bugün ürün', 30, 'bugun']);
$ins->execute([$uid, 'BC2', 'Standart ürün', 0, 'standart']);

/* --- 1) Ürün haritası + satır çözümleme --- */
$map = products_by_barcode($mem, $uid, 'trendyol');
check('harita ekstra gider', calc_format($map['BC1']['extra_expense']), '30,00');
check('harita teslimat tipi', $map['BC1']['delivery_type'], 'bugun');

$res = resolve_order_lines([
    'order_number' => 'E1',
    'order_date' => '2026-12-06',
    'lines' => [[
        'barcode' => 'BC1', 'quantity' => 2, 'price' => 500, 'commission_rate' => 20, 'vat_rate' => 20, 'line_id' => 'L1',
    ]],
], $map);
check('satır ekstra toplamı (2 × 30)', calc_format((float)$res['lines'][0]['extra_expense']), '60,00');
check('satır teslimat tipi', (string)$res['lines'][0]['delivery_type'], 'bugun');

/* --- 2) Saklama: kâr, hizmet bedeli, ekstra gider --- */
$r = sync_store_orders($mem, $uid, 'trendyol', [[
    'order_number' => 'E1', 'package_id' => '', 'status' => 'shipped', 'order_date' => '2026-12-06',
    'cargo' => 0, 'cargo_source' => 'desi tarifesi',
    'lines' => $res['lines'],
]]);
check('sipariş saklandı', (string)$r['stored'], '1');

$o = $mem->query("SELECT extra_expense, service_fee, net_kdv, profit FROM orders WHERE order_number = 'E1'")->fetch(PDO::FETCH_ASSOC);
check('sipariş ekstra gider', calc_format((float)$o['extra_expense']), '60,00');
check('bugün kargoda hizmet bedeli', calc_format((float)$o['service_fee']), '5,99');
check('net KDV (negatif → 0)', calc_format((float)$o['net_kdv']), '0,00');
check('sipariş kârı (ekstra + 5,99 düşülmüş)', calc_format((float)$o['profit']), '-74,32');

$l = $mem->query('SELECT extra_expense, delivery_type FROM order_lines')->fetch(PDO::FETCH_ASSOC);
check('satır ekstra gider', calc_format((float)$l['extra_expense']), '60,00');
check('satır teslimat tipi', (string)$l['delivery_type'], 'bugun');

/* --- 3) Kısmi iade: ekstra gider adetle birlikte düşer --- */
$insRet = $mem->prepare("INSERT INTO order_returns (user_id, marketplace, order_number, barcode, line_id, quantity, claim_date)
    VALUES (?, 'trendyol', 'E1', 'BC1', 'L1', 1, '2026-12-07')");
$insRet->execute([$uid]);

sync_store_orders($mem, $uid, 'trendyol', [[
    'order_number' => 'E1', 'package_id' => '', 'status' => 'shipped', 'order_date' => '2026-12-06',
    'cargo' => 0, 'cargo_source' => 'desi tarifesi',
    'lines' => $res['lines'],
]]);
$o = $mem->query("SELECT extra_expense, profit FROM orders WHERE order_number = 'E1'")->fetch(PDO::FETCH_ASSOC);
check('iade sonrası ekstra gider (1 adet)', calc_format((float)$o['extra_expense']), '30,00');
check('iade sonrası kâr', calc_format((float)$o['profit']), '-40,16');

/* --- 4) Recalc aynı sonucu üretir --- */
orders_recalculate($mem, $uid, 'trendyol');
$o = $mem->query("SELECT extra_expense, profit FROM orders WHERE order_number = 'E1'")->fetch(PDO::FETCH_ASSOC);
check('recalc ekstra gider', calc_format((float)$o['extra_expense']), '30,00');
check('recalc kâr', calc_format((float)$o['profit']), '-40,16');
$l = $mem->query('SELECT extra_expense, extra_orig FROM order_lines')->fetch(PDO::FETCH_ASSOC);
check('recalc satır aktif ekstra', calc_format((float)$l['extra_expense']), '30,00');
check('recalc satır orijinal ekstra', calc_format((float)$l['extra_orig']), '60,00');

if ($failed > 0) {
    fwrite(STDERR, "{$failed} kontrol BAŞARISIZ.\n");
    exit(1);
}
echo "✔ PHP ekstra gider / teslimat tipi testi geçti: {$passed} kontrol.\n";
