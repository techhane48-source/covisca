<?php
declare(strict_types=1);

/*
 * covisca — sipariş motoru + sipariş saklama altın testi.
 * calc_order_profit tek satırda, altın vektörlerdeki calc_compute ile birebir aynı sonucu
 * vermeli. Çoklu satır toplama ve sincaklamanın DB'ye doğru yazdığı da doğrulanır.
 * Canlı API gerekmez (sahte satırlarla).
 */

require __DIR__ . '/../lib/crypto.php';
require __DIR__ . '/../lib/db.php';
require __DIR__ . '/../lib/auth.php';
require __DIR__ . '/../lib/engine.php';
require __DIR__ . '/../lib/order.php';
require __DIR__ . '/../lib/sync.php';

$passed = 0;
$failed = 0;
function check(string $label, string $actual, string $expected): void {
    global $passed, $failed;
    if ($actual === $expected) { $passed++; }
    else { $failed++; fwrite(STDERR, "  ✗ {$label}: beklenen \"{$expected}\", alınan \"{$actual}\"\n"); }
}

/* --- 1) Tek satırlı sipariş == calc_compute (altın 4 senaryo) --- */
{
    $golden = json_decode(file_get_contents(__DIR__ . '/../../../shared/golden-vectors.json'), true);
    foreach ($golden['compute'] as $case) {
        $inp = $case['input'];
        $cargo = (($inp['shippingPayer'] ?? 'seller') === 'buyer') ? 0.0 : (float)$inp['shipping'];
        $lines = [[
            'sale' => (float)$inp['price'],
            'cost' => (float)$inp['cost'],
            'commission_rate' => (float)$inp['commissionRate'],
            'vat_rate' => (float)$inp['vatRate'],
            'cost_vat_rate' => (float)$inp['vatRate'],
        ]];
        $o = calc_order_profit($lines, $inp['marketplace'], [
            'cargo' => $cargo,
            'microExport' => !empty($inp['microExport']),
            'sameDay' => !empty($inp['sameDay']),
        ]);
        $c = calc_compute($inp);
        $pairs = [
            ['order' => 'sale', 'compute' => 'price'],
            ['order' => 'cost', 'compute' => 'cost'],
            ['order' => 'commission', 'compute' => 'commission'],
            ['order' => 'cargo', 'compute' => 'cargo'],
            ['order' => 'serviceFee', 'compute' => 'serviceFee'],
            ['order' => 'paymentFee', 'compute' => 'paymentFee'],
            ['order' => 'internationalFee', 'compute' => 'internationalFee'],
            ['order' => 'netKdv', 'compute' => 'netKdv'],
            ['order' => 'stopaj', 'compute' => 'stopaj'],
            ['order' => 'profit', 'compute' => 'profit'],
        ];
        foreach ($pairs as $pr) {
            check($case['id'] . '.order.' . $pr['order'], calc_format((float)$o[$pr['order']]), calc_format((float)$c[$pr['compute']]));
        }
    }
}

/* --- 2) Çoklu satır toplama --- */
{
    $lines = [
        ['sale' => 500, 'cost' => 300, 'commission_rate' => 20, 'vat_rate' => 20, 'cost_vat_rate' => 20],
        ['sale' => 200, 'cost' => 100, 'commission_rate' => 20, 'vat_rate' => 20, 'cost_vat_rate' => 20],
    ];
    $r = calc_order_profit($lines, 'trendyol', ['cargo' => 50]);
    check('çoklu satır toplam satış', calc_format($r['sale']), '700,00');
    check('çoklu satır toplam maliyet', calc_format($r['cost']), '400,00');
    check('çoklu satır toplam komisyon', calc_format($r['commission']), '140,00');
    check('çoklu satır kargo (sipariş başı)', calc_format($r['cargo']), '50,00');
    check('çoklu satır adedi', (string)$r['line_count'], '2');
}

/* --- 3) Sipariş saklama (upsert + kâr) --- */
{
    $mem = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    covisca_migrate($mem);
    $reg = auth_register($mem, 'orders@covisca.com', '12345678');
    $uid = (int)$reg['id'];

    $r = sync_store_orders($mem, $uid, 'trendyol', [[
        'order_number' => 'A1',
        'package_id' => '',
        'status' => 'shipped',
        'order_date' => '2026-12-06',
        'cargo' => 65,
        'cargo_source' => 'desi tarifesi',
        'lines' => [[
            'barcode' => '1001', 'product_name' => 'Kılıf', 'quantity' => 1, 'price' => 717.74,
            'sale' => 717.74, 'cost' => 400, 'commission_rate' => 19, 'vat_rate' => 20,
        ]],
    ]]);
    check('sipariş saklandı', (string)$r['stored'], '1');

    $p = $mem->query('SELECT profit, net_kdv, stopaj, cargo, cargo_source FROM orders')->fetch();
    check('sipariş net kâr', calc_format((float)$p['profit']), '80,00');
    check('sipariş net kdv', calc_format((float)$p['net_kdv']), '17,20');
    check('sipariş stopaj', calc_format((float)$p['stopaj']), '5,98');
    check('sipariş kargo', calc_format((float)$p['cargo']), '65,00');
    check('sipariş kargo kaynağı', (string)$p['cargo_source'], 'desi tarifesi');

    $lc = (int)$mem->query('SELECT COUNT(*) FROM order_lines')->fetchColumn();
    check('sipariş satırı yazılır', (string)$lc, '1');

    // yeniden aynı sipariş → çoğaltmaz
    sync_store_orders($mem, $uid, 'trendyol', [[
        'order_number' => 'A1', 'package_id' => '', 'cargo' => 65,
        'lines' => [[ 'sale' => 717.74, 'cost' => 400, 'commission_rate' => 19, 'vat_rate' => 20 ]],
    ]]);
    $oc = (int)$mem->query('SELECT COUNT(*) FROM orders')->fetchColumn();
    check('sipariş çoğaltılmaz', (string)$oc, '1');
}

if ($failed > 0) {
    fwrite(STDERR, "{$failed} kontrol BAŞARISIZ.\n");
    exit(1);
}
echo "✔ PHP sipariş motoru testi geçti: {$passed} kontrol.\n";
