<?php
declare(strict_types=1);

/*
 * covisca — Kâr Marjı'ndan TSF çözümü + Trendyol fiyat güncelleme isteği testi.
 * Gerçek Trendyol'a YAZMAZ; POST fonksiyonu enjekte edilir.
 */

require __DIR__ . '/../lib/engine.php';
require __DIR__ . '/../lib/order.php';
require __DIR__ . '/../lib/cargo.php';
require __DIR__ . '/../lib/products.php';
require __DIR__ . '/../lib/trendyol.php';

$passed = 0;
$failed = 0;
function check(string $label, string $actual, string $expected): void {
    global $passed, $failed;
    if ($actual === $expected) { $passed++; }
    else { $failed++; fwrite(STDERR, "  ✗ {$label}: beklenen \"{$expected}\", alınan \"{$actual}\"\n"); }
}

$product = [
    'price' => 1000.0, 'cost' => 400.0, 'commission_rate' => 20.0, 'kdv' => 20.0, 'cost_vat' => 20.0,
    'desi' => 3.0, 'delivery_type' => 'standart', 'extra_expense' => 0.0,
];
$rates = [1 => 150.0, 2 => 150.0, 3 => 150.0, 5 => 150.0];

// Kâr tutarı 100 TL
$r = product_solve_price($product, 'trendyol', $rates, ['profit' => 100.0]);
check('kâr tutarı bulundu', $r['found'] ? '1' : '0', '1');
check('kâr tutarı sağlanır', $r['profit'] >= 100.0 ? '1' : '0', '1');
check('kâr tutarı hedefe yakın (<1 TL)', abs($r['profit'] - 100.0) < 1.0 ? '1' : '0', '1');

// Kâr oranı (maliyete göre) %25 → kâr = 100 TL
$r2 = product_solve_price($product, 'trendyol', $rates, ['ratio' => 25.0]);
check('kâr oranı bulundu', $r2['found'] ? '1' : '0', '1');
check('kâr oranı maliyete göre %25', $r2['ratio'] >= 25.0 ? '1' : '0', '1');

// Kâr marjı (satışa göre) %15
$r3 = product_solve_price($product, 'trendyol', $rates, ['margin' => 15.0]);
check('marj bulundu', $r3['found'] ? '1' : '0', '1');
check('marj satışa göre %15', $r3['margin'] >= 15.0 ? '1' : '0', '1');

// Trendyol isteği: doğru yol + gövde
$captured = null;
$res = trendyol_update_prices('123', 'key', 'secret', [
    ['barcode' => 'BC1', 'quantity' => 5, 'salePrice' => 199.9, 'listPrice' => 199.9],
], static function (string $sid, string $key, string $sec, string $path, array $body) use (&$captured): array {
    $captured = ['sid' => $sid, 'path' => $path, 'body' => $body];
    return ['ok' => true, 'http' => 200, 'body' => ['batchRequestId' => 'x'], 'error' => ''];
});
check('güncelleme ok', $res['ok'] ? '1' : '0', '1');
check('doğru uç nokta', $captured['path'], '/inventory/sellers/123/products/price-and-inventory');
check('gövde items', isset($captured['body']['items'][0]['barcode']) ? $captured['body']['items'][0]['barcode'] : '', 'BC1');
check('satış fiyatı', calc_format((float)$captured['body']['items'][0]['salePrice']), '199,90');

if ($failed > 0) {
    fwrite(STDERR, "{$failed} kontrol BAŞARISIZ.\n");
    exit(1);
}
echo "✔ PHP TSF güncelleme testi geçti: {$passed} kontrol.\n";
