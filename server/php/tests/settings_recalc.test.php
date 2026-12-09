<?php
declare(strict_types=1);

/*
 * covisca — ayarlar + yeniden hesaplama testi.
 * Sipariş başına gider, stopaj anahtarı ve negatif KDV modu kayıtlı siparişlere uygulanır.
 */

require __DIR__ . '/../lib/crypto.php';
require __DIR__ . '/../lib/db.php';
require __DIR__ . '/../lib/engine.php';
require __DIR__ . '/../lib/order.php';
require __DIR__ . '/../lib/settings.php';
require __DIR__ . '/../lib/recalc.php';

$passed = 0;
$failed = 0;
function check(string $label, string $actual, string $expected): void {
    global $passed, $failed;
    if ($actual === $expected) { $passed++; }
    else { $failed++; fwrite(STDERR, "  ✗ {$label}: beklenen \"{$expected}\", alınan \"{$actual}\"\n"); }
}

$file = sys_get_temp_dir() . '/covisca-recalc-' . bin2hex(random_bytes(4)) . '.sqlite';
$db = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('PRAGMA foreign_keys = ON;');
covisca_migrate($db);
$db->exec("INSERT INTO users (id, email, password_hash) VALUES (5, 'a@b.com', 'h')");

// İki paketli tek sipariş: paket a (negatif KDV'li), paket b (pozitif)
$db->exec("INSERT INTO orders (id, user_id, marketplace, order_number, package_id, status, sale, cost, commission, cargo, cargo_source, service_fee, net_kdv, stopaj, profit, margin, ratio, order_date)
           VALUES (1, 5, 'trendyol', 'NV1', 'a', 'Shipped', 100, 200, 0, 0, 'tarife', 13.19, 0, 0, 0, 0, 0, '2026-12-01 10:00:00')");
$db->exec("INSERT INTO orders (id, user_id, marketplace, order_number, package_id, status, sale, cost, commission, cargo, cargo_source, service_fee, net_kdv, stopaj, profit, margin, ratio, order_date)
           VALUES (2, 5, 'trendyol', 'NV1', 'b', 'Delivered', 1000, 100, 0, 0, 'tarife', 0, 0, 0, 0, 0, 0, '2026-12-01 10:00:00')");
$db->exec("INSERT INTO order_lines (order_id, barcode, quantity, sale, cost, commission_rate, vat_rate, cost_vat_rate) VALUES (1, 'x', 1, 100, 200, 0, 20, 20)");
$db->exec("INSERT INTO order_lines (order_id, barcode, quantity, sale, cost, commission_rate, vat_rate, cost_vat_rate) VALUES (2, 'y', 1, 1000, 100, 0, 20, 20)");

function totals(PDO $db): array {
    $r = $db->query("SELECT COALESCE(SUM(net_kdv),0) nkdv, COALESCE(SUM(stopaj),0) stopaj, COALESCE(SUM(profit),0) profit FROM orders WHERE user_id = 5")->fetch(PDO::FETCH_ASSOC);
    return [(float)$r['nkdv'], (float)$r['stopaj'], (float)$r['profit']];
}

$base = [
    'net_vat_mode' => 'floor0', 'stopaj' => 1, 'order_expense' => 0.0,
    'currency' => 'TRY', 'return_rate_enabled' => 0, 'return_rate' => 25.0, 'target_margin' => 25.0,
];

$n = orders_recalculate($db, 5, 'trendyol', $base);
check('kayıt sayısı', (string)$n, '2');
[$nkdv, $stopaj, $profit] = totals($db);
check('net KDV sipariş bazında taban (131,13)', calc_format($nkdv), '131,13');
check('stopaj toplamı (9,16)', calc_format($stopaj), '9,16');

$profitBase = $profit;

// 1) Sipariş başına gider: toplam kâr tam olarak 10 düşer (tek paket)
$withExpense = $base;
$withExpense['order_expense'] = 10.0;
orders_recalculate($db, 5, 'trendyol', $withExpense);
[$nkdv2, $stopaj2, $profit2] = totals($db);
check('gider kârdan düşer (−10)', calc_format($profit2 - $profitBase), '-10,00');
check('gider KDV\'yi değiştirmez', calc_format($nkdv2), '131,13');

// 2) Stopaj kapalı: stopaj 0, kâr stopaj kadar artar
$noStopaj = $withExpense;
$noStopaj['stopaj'] = 0;
orders_recalculate($db, 5, 'trendyol', $noStopaj);
[$nkdv3, $stopaj3, $profit3] = totals($db);
check('stopaj kapalı → 0', calc_format($stopaj3), '0,00');
check('stopaj kapalı → kâr artışı (9,16)', calc_format($profit3 - $profit2), '9,16');

// 3) Negatif KDV modu: paket a'nın KDV'si negatif kalır
$negative = $noStopaj;
$negative['net_vat_mode'] = 'negative';
orders_recalculate($db, 5, 'trendyol', $negative);
$neg = (float)$db->query("SELECT net_kdv FROM orders WHERE id = 1")->fetchColumn();
check('negatif modda paket KDV negatif', $neg < 0 ? '1' : '0', '1');

// 4) Ayarlar kaydı ve okuma
$r = settings_save($db, 5, ['order_expense' => '7,5', 'stopaj' => '0', 'net_vat_mode' => 'negative']);
check('ayar kaydı', $r['ok'] ? '1' : '0', '1');
$s = settings_get($db, 5);
check('gider okundu', calc_format((float)$s['order_expense']), '7,50');
check('stopaj 0 okundu', (string)$s['stopaj'], '0');
check('mod okundu', $s['net_vat_mode'], 'negative');

$r = settings_save($db, 5, ['net_vat_mode' => 'saçma']);
check('geçersiz mod reddedilir', $r['ok'] ? '1' : '0', '0');

/* --- Uyarılar / kârlılık listesi / renklendirme / e-posta --- */
$r = settings_save($db, 5, [
    'alert_min_margin' => '12,5',
    'alert_disabled' => 1,
    'profit_basis' => 'margin',
    'margin_colors' => [
        ['-100', '-40'], ['-40', '-20'], ['-20', '-5'], ['-5', '0'],
        ['0', '8'], ['8', '15'], ['15', '30'], ['30', '100'],
    ],
    'email_flags' => ['returns' => 0, 'ads' => 0],
]);
check('yeni ayarlar kaydedildi', $r['ok'] ? '1' : '0', '1');
$s = settings_get($db, 5);
check('min marj', calc_format((float)$s['alert_min_margin']), '12,50');
check('uyarı kapalı', (string)$s['alert_disabled'], '1');
check('marj çeşidi', $s['profit_basis'], 'margin');
check('renk eşiği 0 min', calc_format((float)$s['margin_colors'][0][0]), '-100,00');
check('renk eşiği 7 max', calc_format((float)$s['margin_colors'][7][1]), '100,00');
check('eposta iade kapalı', (string)$s['email_flags']['returns'], '0');
check('eposta reklam kapalı', (string)$s['email_flags']['ads'], '0');
check('eposta diğer açık', (string)$s['email_flags']['finance'], '1');

check('renk seviyesi -60', (string)margin_level(-60, $s['margin_colors']), '0');
check('renk seviyesi -10', (string)margin_level(-10, $s['margin_colors']), '2');
check('renk seviyesi 5', (string)margin_level(5, $s['margin_colors']), '4');
check('renk seviyesi 40', (string)margin_level(40, $s['margin_colors']), '7');

@unlink($file);
if ($failed > 0) {
    fwrite(STDERR, "{$failed} kontrol BAŞARISIZ.\n");
    exit(1);
}
echo "✔ PHP ayarlar + yeniden hesaplama testi geçti: {$passed} kontrol.\n";
