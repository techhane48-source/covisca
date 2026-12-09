<?php
declare(strict_types=1);

/*
 * covisca — ürün kârı / maliyet girme / özet altın testi.
 */

require __DIR__ . '/../lib/crypto.php';
require __DIR__ . '/../lib/db.php';
require __DIR__ . '/../lib/auth.php';
require __DIR__ . '/../lib/sync.php';
require __DIR__ . '/../lib/products.php';

$passed = 0;
$failed = 0;
function check(string $label, string $actual, string $expected): void {
    global $passed, $failed;
    if ($actual === $expected) { $passed++; }
    else { $failed++; fwrite(STDERR, "  ✗ {$label}: beklenen \"{$expected}\", alınan \"{$actual}\"\n"); }
}

/* --- 1) Ürün kârı == motor (melontik referansı) --- */
{
    $pp = product_profit(['price' => 717.74, 'cost' => 400, 'commission_rate' => 19, 'cargo' => 65, 'kdv' => 20], 'trendyol');
    check('ürün kâr', calc_format($pp['profit']), '80,00');
    check('ürün marj', calc_format($pp['margin']), '11,15');
    check('ürün oran', calc_format($pp['ratio']), '20,00');
    check('ürün komisyon', calc_format($pp['commission']), '136,37');
    check('ürün netKDV', calc_format($pp['netKdv']), '17,20');
    check('ürün stopaj', calc_format($pp['stopaj']), '5,98');

    // maliyet yok → null; komisyon yok → null
    check('maliyetsiz null', product_profit(['price' => 100, 'commission_rate' => 19], 'trendyol') === null ? '1' : '0', '1');
    check('komisyonsuz null', product_profit(['price' => 100, 'cost' => 50], 'trendyol') === null ? '1' : '0', '1');
}

/* --- 2) Maliyet girme + liste + özet --- */
{
    $mem = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    covisca_migrate($mem);
    $reg = auth_register($mem, 'panele@covisca.com', '12345678');
    $uid = (int)$reg['id'];

    sync_upsert_catalog($mem, $uid, 'trendyol', [
        ['barcode' => '1001', 'name' => 'Kılıf', 'category' => 'Aksesuar', 'price' => 717.74, 'vat_rate' => 20, 'commission_rate' => 19],
        ['barcode' => '1002', 'name' => 'Şarj', 'category' => 'Aksesuar', 'price' => 200, 'vat_rate' => 20, 'commission_rate' => 19],
    ]);

    $r = product_set_cost($mem, $uid, 'trendyol', '1001', 400, 65);
    check('maliyet girme ok', $r['ok'] ? '1' : '0', '1');
    check('maliyet geçmişi 1 kayıt', (string)(int)$mem->query('SELECT COUNT(*) FROM cost_history')->fetchColumn(), '1');

    // liste: 1001 kârlı (maliyet 400), 1002 maliyetsiz
    $list = products_with_profit($mem, $uid, 'trendyol');
    check('liste adedi', (string)count($list), '2');
    $byBc = [];
    foreach ($list as $p) $byBc[$p['barcode']] = $p;
    check('1001 kâr', calc_format((float)$byBc['1001']['profit']), '80,00');
    check('1002 eksik işareti', (string)$byBc['1002']['missing'], 'maliyet girilmedi');

    // yeniden girme → geçmiş birikir, kargo (null geçilince) korunur
    product_set_cost($mem, $uid, 'trendyol', '1001', 410, null);
    check('maliyet geçmişi birikir', (string)(int)$mem->query('SELECT COUNT(*) FROM cost_history')->fetchColumn(), '2');
    $pr = $mem->query("SELECT cost, cargo FROM products WHERE barcode = '1001'")->fetch();
    check('maliyet güncellendi', calc_format((float)$pr['cost']), '410,00');
    check('kargo korundu', calc_format((float)$pr['cargo']), '65,00');

    check('negatif maliyet reddedilir', product_set_cost($mem, $uid, 'trendyol', '1001', -1)['ok'] ? '0' : '1', '1');
    check('bilinmeyen barkod reddedilir', product_set_cost($mem, $uid, 'trendyol', '9999', 10)['ok'] ? '0' : '1', '1');

    // desi: melontik Ürün Ayarları mantığı (fatura kesilene kadar kargo bundan hesaplanır)
    check('desi girme ok', product_set_desi($mem, $uid, 'trendyol', '1001', 2.5)['ok'] ? '1' : '0', '1');
    $byBc = [];
    foreach (products_with_profit($mem, $uid, 'trendyol') as $p) $byBc[$p['barcode']] = $p;
    check('ürün listesinde desi', calc_format((float)$byBc['1001']['desi']), '2,50');
    $bd = product_set_desis_bulk($mem, $uid, 'trendyol', [
        ['barcode' => '1001', 'desi' => 3],
        ['barcode' => '1002', 'desi' => 1.5],
    ]);
    check('toplu desi ok adedi', (string)$bd['ok'], '2');
    $d = $mem->query("SELECT desi FROM products WHERE barcode = '1002'")->fetch();
    check('toplu desi yazıldı', calc_format((float)$d['desi']), '1,50');
    check('negatif desi reddedilir', product_set_desi($mem, $uid, 'trendyol', '1001', -2)['ok'] ? '0' : '1', '1');
    check('bilinmeyen barkod desi reddedilir', product_set_desi($mem, $uid, 'trendyol', '9999', 1)['ok'] ? '0' : '1', '1');
}

/* --- 3) Özet --- */
{
    $mem = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    covisca_migrate($mem);
    $reg = auth_register($mem, 'ozet@covisca.com', '12345678');
    $uid = (int)$reg['id'];
    sync_upsert_catalog($mem, $uid, 'trendyol', [
        ['barcode' => '1001', 'name' => 'Kılıf', 'price' => 717.74, 'vat_rate' => 20, 'commission_rate' => 19],
        ['barcode' => '1002', 'name' => 'Şarj', 'price' => 200, 'vat_rate' => 20, 'commission_rate' => 19],
    ]);
    product_set_cost($mem, $uid, 'trendyol', '1001', 400, 65);

    $s = dashboard_summary($mem, $uid, 'trendyol');
    check('özet ürün adedi', (string)$s['product_count'], '2');
    check('özet maliyetli adedi', (string)$s['costed_count'], '1');
    check('özet eksik adedi', (string)$s['missing_cost'], '1');
    check('özet toplam kâr', calc_format($s['total_profit']), '80,00');
    check('özet toplam satış', calc_format($s['total_sale']), '717,74');
    check('özet ort. marj', calc_format($s['avg_margin']), '11,15');
}

/* --- 4) Gerçek sipariş özeti (orders tablosu) + liste --- */
{
    $mem = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    covisca_migrate($mem);
    $reg = auth_register($mem, 'siparis@covisca.com', '12345678');
    $uid = (int)$reg['id'];

    $mk = function (string $on, string $status, float $sale, float $cost, float $rate, float $cargo, string $src): array {
        return [
            'order_number' => $on, 'package_id' => '', 'status' => $status,
            'cargo' => $cargo, 'cargo_source' => $src,
            'lines' => [['sale' => $sale, 'cost' => $cost, 'commission_rate' => $rate, 'vat_rate' => 20]],
        ];
    };

    sync_store_orders($mem, $uid, 'trendyol', [
        $mk('A1', 'Delivered', 1000, 400, 20, 100, 'fatura'),
        $mk('B1', 'Shipped', 500, 200, 20, 50, 'desi tarifesi'),
        $mk('C1', 'Picking', 300, 100, 20, 0, '0 desi (minimum)'),
        $mk('D1', 'Cancelled', 999, 1, 20, 0, '0 desi (minimum)'),
    ]);

    $s = orders_summary($mem, $uid, 'trendyol');

    check('özet sipariş adedi (iptal hariç)', (string)$s['total']['count'], '3');
    check('özet satış toplamı', calc_format($s['total']['sale']), '1.800,00');
    check('özet maliyet toplamı', calc_format($s['total']['cost']), '700,00');
    check('özet kargo toplamı', calc_format($s['total']['cargo']), '150,00');

    $expProfit = calc_order_profit([['sale' => 1000, 'cost' => 400, 'commission_rate' => 20, 'vat_rate' => 20]], 'trendyol', ['cargo' => 100])['profit']
               + calc_order_profit([['sale' => 500, 'cost' => 200, 'commission_rate' => 20, 'vat_rate' => 20]], 'trendyol', ['cargo' => 50])['profit']
               + calc_order_profit([['sale' => 300, 'cost' => 100, 'commission_rate' => 20, 'vat_rate' => 20]], 'trendyol', ['cargo' => 0])['profit'];
    check('özet kâr == motor toplamı', calc_format($s['total']['profit']), calc_format($expProfit));

    check('tamamlanan adedi (Delivered+Shipped)', (string)$s['completed']['count'], '2');
    check('bekleyen adedi (Picking)', (string)$s['pending']['count'], '1');
    check('tamamlanan satış toplamı', calc_format($s['completed']['sale']), '1.500,00');

    $bySrc = [];
    foreach ($s['cargo_by_source'] as $c) $bySrc[$c['source']] = $c;
    check('kargo kaynağı fatura sayısı', (string)$bySrc['fatura']['count'], '1');
    check('kargo kaynağı desi tarifesi sayısı', (string)$bySrc['desi tarifesi']['count'], '1');
    check('kargo kaynağı 0 desi sayısı', (string)$bySrc['0 desi (minimum)']['count'], '1');

    $list = orders_list($mem, $uid, 'trendyol');
    check('sipariş listesi adedi (iptal hariç)', (string)count($list), '3');
}

/* --- Maliyet geçmişi (tarihli) --- */
{
    $mem = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    covisca_migrate($mem);
    $reg = auth_register($mem, 'ch@covisca.com', '12345678');
    $uid = (int)$reg['id'];
    $mem->prepare("INSERT INTO products (user_id, marketplace, barcode, cost) VALUES (?, 'trendyol', 'CH1', 500)")
        ->execute([$uid]);

    check('geçmiş kaydı eklendi', cost_history_record($mem, $uid, 'trendyol', 'CH1', 400, '2026-12-01 00:00:00') ? '1' : '0', '1');
    check('aynı geçmiş kaydı tekrar eklenmez', cost_history_record($mem, $uid, 'trendyol', 'CH1', 400, '2026-12-01 00:00:00') ? '1' : '0', '0');
    check('en son maliyet (400)', calc_format((float)cost_history_latest($mem, $uid, 'trendyol', 'CH1')), '400,00');
    $chMap = cost_history_by_barcode($mem, $uid, 'trendyol');
    check('barkod geçmişi adedi', (string)count($chMap['CH1'] ?? []), '1');
}

if ($failed > 0) {
    fwrite(STDERR, "{$failed} kontrol BAŞARISIZ.\n");
    exit(1);
}
echo "✔ PHP ürün kârı/maliyet/özet testi geçti: {$passed} kontrol.\n";
