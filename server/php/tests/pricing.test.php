<?php
declare(strict_types=1);

/*
 * covisca — fiyat üretimi testi (hedef tutar / kâr oranı / kâr marjı).
 */

require __DIR__ . '/../lib/engine.php';

$passed = 0;
$failed = 0;
function check(string $label, string $actual, string $expected): void {
    global $passed, $failed;
    if ($actual === $expected) { $passed++; }
    else { $failed++; fwrite(STDERR, "  ✗ {$label}: beklenen \"{$expected}\", alınan \"{$actual}\"\n"); }
}

$base = [
    'marketplace' => 'trendyol',
    'cost' => 100.0,
    'commissionRate' => 0.0,
    'shipping' => 0.0,
    'shippingPayer' => 'seller',
    'vatRate' => 20.0,
    'microExport' => false,
    'sameDay' => false,
];

/* Tutar hedefi: kâr ≈ 50 ₺ */
$r = calc_solve_price($base, ['profit' => 50.0]);
check('tutar hedefi bulundu', $r['found'] ? '1' : '0', '1');
check('tutar hedefi kâr', calc_format((float)$r['result']['profit']), '50,00');
check('tutar hedefi hemen altı başarısız', calc_format((float)(function () use ($base, $r) {
    $i = $base; $i['price'] = $r['price'] - 0.01;
    return calc_compute($i)['profit'];
})()), '49,99');

/* Kâr oranı (maliyet üzerinden) %25 → kâr ≈ 25 ₺ */
$r = calc_solve_price($base, ['ratioPct' => 25.0]);
check('oran hedefi kâr', calc_format((float)$r['result']['profit']), '25,00');

/* Kâr marjı (satış üzerinden) %20 */
$m = calc_solve_margin($base, 20.0);
check('marj hedefi bulundu', $m['found'] ? '1' : '0', '1');
$margin = $m['result']['profit'] / $m['price'] * 100;
check('marj hedefi oran', calc_format($margin), '20,00');
$i = $base; $i['price'] = $m['price'] - 0.01;
check('marj hedefi hemen altı <%20', (calc_compute($i)['profit'] / ($m['price'] - 0.01) * 100) < 20 ? '1' : '0', '1');

check('geçersiz marj', calc_solve_margin($base, 0.0)['found'] ? '1' : '0', '0');

/* Başabaş */
$b = calc_break_even($base);
check('başabaş bulundu', $b['found'] ? '1' : '0', '1');
$bi = $base; $bi['price'] = (float)$b['price'];
check('başabaş kâr ≥ 0', calc_compute($bi)['profit'] >= 0 ? '1' : '0', '1');
$i = $base; $i['price'] = $b['price'] - 0.01;
check('başabaş altı zarar', calc_compute($i)['profit'] < 0 ? '1' : '0', '1');

if ($failed > 0) {
    fwrite(STDERR, "{$failed} kontrol BAŞARISIZ.\n");
    exit(1);
}
echo "✔ PHP fiyat üretimi testi geçti: {$passed} kontrol.\n";
