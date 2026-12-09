<?php
declare(strict_types=1);

/*
 * covisca — Trendyol JSON eşleme + JSON→kâr boru hattı altın testi.
 * Örnek JSON, resmî OpenAPI şemasından (getShipmentPackages / filterApprovedProducts)
 * birebir alınmış alan adlarıyla kurulur. Canlı API gerekmez.
 */

require __DIR__ . '/../lib/crypto.php';
require __DIR__ . '/../lib/db.php';
require __DIR__ . '/../lib/auth.php';
require __DIR__ . '/../lib/engine.php';
require __DIR__ . '/../lib/order.php';
require __DIR__ . '/../lib/sync.php';
require __DIR__ . '/../lib/map.php';

$passed = 0;
$failed = 0;
function check(string $label, string $actual, string $expected): void {
    global $passed, $failed;
    if ($actual === $expected) { $passed++; }
    else { $failed++; fwrite(STDERR, "  ✗ {$label}: beklenen \"{$expected}\", alınan \"{$actual}\"\n"); }
}

/* --- 1) Ürün eşleme --- */
{
    $json = [
        'content' => [[
            'title' => 'Silikon Kılıf',
            'category' => ['name' => 'Cep Telefonu Aksesuarı'],
            'variants' => [[
                'barcode' => '1001', 'onSale' => true,
                'price' => ['salePrice' => 150.0, 'listPrice' => 180.0],
                'vatRate' => 20,
                'commission' => 21,
            ]],
        ]],
    ];
    $rows = map_approved_products($json);
    check('ürün satır adedi', (string)count($rows), '1');
    check('ürün barkod', $rows[0]['barcode'], '1001');
    check('ürün ad', $rows[0]['name'], 'Silikon Kılıf');
    check('ürün kategori', $rows[0]['category'], 'Cep Telefonu Aksesuarı');
    check('ürün fiyat', calc_format((float)$rows[0]['price']), '150,00');
    check('ürün KDV', (string)$rows[0]['vat_rate'], '20');
    check('ürün komisyon', (string)$rows[0]['commission_rate'], '21');

    // satışta olmayan ürün (salePrice 0, placeholder listPrice 2000) → fiyat null
    $offS = map_approved_products([
        'content' => [[
            'title' => 'Çarşaf', 'category' => ['name' => 'X'],
            'variants' => [[ 'barcode' => 'z1', 'price' => ['salePrice' => 0, 'listPrice' => 2000] ]],
        ]],
    ]);
    check('off-sale fiyat null (placeholder girmez)', $offS[0]['price'] === null ? '1' : '0', '1');
}

/* --- 2) Sipariş eşleme --- */
{
    $json = [
        'content' => [[
            'id' => 9001,
            'orderNumber' => 'ABC123',
            'status' => 'Shipped',
            'totalPrice' => 717.74,
            'cargoDeci' => 5,
            'deci' => 2,
            'cargoProviderName' => 'Yurtiçi Kargo Marketplace',
            'lines' => [[
                'barcode' => '1001', 'productName' => 'Silikon Kılıf', 'merchantSku' => 'SK1',
                'quantity' => 1, 'price' => 717.74, 'amount' => 717.74,
                'productCategory' => 'Cep Telefonu Aksesuarı',
            ]],
        ]],
    ];
    $orders = map_shipment_orders($json);
    check('sipariş adedi', (string)count($orders), '1');
    $o = $orders[0];
    check('sipariş numarası', $o['order_number'], 'ABC123');
    check('sipariş paket id', $o['package_id'], '9001');
    check('sipariş durum', $o['status'], 'Shipped');
    check('sipariş desi (cargoDeci öncelikli)', (string)$o['deci'], '5');
    check('sipariş kargo firması', $o['cargo_provider'], 'Yurtiçi Kargo Marketplace');
    check('sipariş satır adedi', (string)count($o['lines']), '1');
    check('satır barkod', $o['lines'][0]['barcode'], '1001');
    check('satır adet', (string)$o['lines'][0]['quantity'], '1');
    check('satır fiyat', calc_format((float)$o['lines'][0]['price']), '717,74');
}

/* --- 2b) Sipariş satırındaki gerçek komisyon/KDV oranı katalogdan önce gelir --- */
{
    $order = map_shipment_orders([
        'content' => [[
            'id' => 9002, 'orderNumber' => 'LINE1', 'status' => 'Created',
            'lines' => [[
                'barcode' => '1001', 'productName' => 'Silikon Kılıf', 'quantity' => 1,
                'price' => 717.74, 'commission' => 18.6, 'vatRate' => 10,
            ]],
        ]],
    ])[0];

    check('satır komisyonu eşlendi', (string)$order['lines'][0]['commission_rate'], '18.6');
    check('satır KDV oranı eşlendi', (string)$order['lines'][0]['vat_rate'], '10');

    $products = ['1001' => ['cost' => 400, 'commission_rate' => 21, 'vat_rate' => 20, 'desi' => 2]];
    $resolved = resolve_order_lines($order, $products);
    check('satır komisyonu katalogu ezer (18,6)', (string)$resolved['lines'][0]['commission_rate'], '18.6');
    check('satır KDV oranı katalogu ezer (10)', (string)$resolved['lines'][0]['vat_rate'], '10');

    // Komisyon farkı kâra yansır: 21% yerine 18,6% → daha yüksek kâr.
    $line = $resolved['lines'][0];
    $line['vat_rate'] = 20; $line['cost_vat_rate'] = 20; // KDV etkisini ayrı test etmek için sabitle
    $p = calc_order_profit([$line], 'trendyol', ['cargo' => 65]);
    check('satır komisyonu kâra yansır', calc_format($p['profit']), '82,39');
}

/* --- 2c) Bölünmüş (split) sipariş: ana paket atlanır, alt paketler sayılır --- */
{
    $orders = map_shipment_orders(['content' => [
        // ana paket (bölünmüş, UnPacked) — sayılmamalı
        ['id' => 100, 'orderNumber' => 'SPLIT1', 'status' => 'UnPacked', 'originPackageIds' => null,
         'lines' => [
            ['barcode' => 'A', 'quantity' => 2, 'price' => 10],
            ['barcode' => 'B', 'quantity' => 1, 'price' => 20],
         ]],
        // alt paketler — sayılmalı
        ['id' => 101, 'orderNumber' => 'SPLIT1', 'status' => 'Delivered', 'originPackageIds' => [100],
         'lines' => [['barcode' => 'A', 'quantity' => 2, 'price' => 10]]],
        ['id' => 102, 'orderNumber' => 'SPLIT1', 'status' => 'Shipped', 'originPackageIds' => [100],
         'lines' => [['barcode' => 'B', 'quantity' => 1, 'price' => 20]]],
    ]]);
    check('split: ana paket atlandı (2 alt paket)', (string)count($orders), '2');
    check('split: paket id 101', $orders[0]['package_id'], '101');
    check('split: paket id 102', $orders[1]['package_id'], '102');

    // originPackageIds tek değer (string) olarak da gelebilir
    $orders2 = map_shipment_orders(['content' => [
        ['id' => 200, 'orderNumber' => 'S2', 'status' => 'UnPacked', 'lines' => []],
        ['id' => 201, 'orderNumber' => 'S2', 'status' => 'Delivered', 'originPackageIds' => '200',
         'lines' => [['barcode' => 'A', 'quantity' => 1, 'price' => 5]]],
    ]]);
    check('split: string origin ana paketi atlar', (string)count($orders2), '1');
    check('split: string origin alt paket', $orders2[0]['package_id'], '201');
}

/* --- 2d) Sipariş tarihinde geçerli maliyet (cost_history) --- */
{
    $order = [
        'order_date' => '2026-12-05 10:00:00',
        'lines' => [['barcode' => 'H1', 'quantity' => 1, 'price' => 1000, 'commission_rate' => 20, 'vat_rate' => 20]],
    ];
    $products = ['H1' => ['cost' => 500, 'commission_rate' => 20, 'vat_rate' => 20, 'cost_vat_rate' => 20, 'desi' => 1]];
    $history = ['H1' => [
        ['observed_at' => '2026-12-01 00:00:00', 'cost' => 400],
        ['observed_at' => '2026-12-06 00:00:00', 'cost' => 600], // sipariş tarihinden SONRA → kullanılmaz
    ]];
    $r = resolve_order_lines($order, $products, $history);
    check('sipariş tarihindeki maliyet (400) kullanıldı', calc_format($r['lines'][0]['cost']), '400,00');

    // Geçmişte kayıt yoksa güncel ürün maliyeti (500)
    $r2 = resolve_order_lines($order, $products, ['H1' => [['observed_at' => '2026-12-06 00:00:00', 'cost' => 600]]]);
    check('gelecek tarihli kayıt yok sayılır → güncel maliyet (500)', calc_format($r2['lines'][0]['cost']), '500,00');
}

/* --- 3) Çözümleme + JSON→kâr (uçtan uca) --- */
{
    $order = map_shipment_orders([
        'content' => [[
            'id' => 9001, 'orderNumber' => 'ABC123', 'status' => 'Shipped',
            'orderDate' => 1796674000000,
            'lines' => [[
                'barcode' => '1001', 'productName' => 'Silikon Kılıf', 'quantity' => 1,
                'price' => 717.74,
            ]],
        ]],
    ])[0];

    $products = ['1001' => ['cost' => 400, 'commission_rate' => 19, 'vat_rate' => 20, 'desi' => 2]];
    $resolved = resolve_order_lines($order, $products);
    check('çözümleme uyarısız', (string)count($resolved['warnings']), '0');
    check('sipariş tarihi (ms → tarih)', (string)$order['order_date'], gmdate('Y-m-d H:i:s', 1796674000));
    check('ürün desisi siparişe taşınır (2×1)', calc_format((float)$resolved['desi']), '2,00');

    $profit = calc_order_profit($resolved['lines'], 'trendyol', ['cargo' => 65]);
    check('JSON→net kâr', calc_format($profit['profit']), '80,00');
    check('JSON→net KDV', calc_format($profit['netKdv']), '17,20');
    check('JSON→stopaj', calc_format($profit['stopaj']), '5,98');
    check('JSON→kargo', calc_format($profit['cargo']), '65,00');
}

/* --- 4) Eksik maliyet/komisyon uyarıları --- */
{
    $order = map_shipment_orders([
        'content' => [[
            'id' => 2, 'orderNumber' => 'X2', 'lines' => [[ 'barcode' => '9999', 'quantity' => 1, 'price' => 100 ]],
        ]],
    ])[0];

    // barkod hiç yok → hem maliyet hem komisyon uyarısı
    $r1 = resolve_order_lines($order, []);
    check('eksik barkod uyarı adedi', (string)count($r1['warnings']), '2');

    // ürün var ama maliyet yok → maliyet 0, sipariş "kâr hesaplanamadı" olur (melontik birebir:
    // maliyet toplamı yalnız BİLİNEN maliyetlerin toplamıdır)
    $r2 = resolve_order_lines($order, ['9999' => ['commission_rate' => 20]]);
    check('maliyet eksik uyarısı', strpos(implode(' | ', $r2['warnings']), 'maliyet eksik') !== false ? '1' : '0', '1');
    check('maliyet yoksa maliyet 0 (satış 100)', calc_format($r2['lines'][0]['cost']), '0,00');
    check('maliyet eksik bayrağı', (string)$r2['lines'][0]['cost_missing'], '1');

    // ürün var ama komisyon yok
    $r3 = resolve_order_lines($order, ['9999' => ['cost' => 50]]);
    check('komisyon eksik uyarısı', in_array('komisyon eksik: 9999', $r3['warnings'], true) ? '1' : '0', '1');
}

/* --- 5) Katalog sync: API komisyonunu yazar, kullanıcı maliyet/kargosunu korur --- */
{
    $mem = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    covisca_migrate($mem);
    $reg = auth_register($mem, 'katalog@covisca.com', '12345678');
    $uid = (int)$reg['id'];

    sync_upsert_catalog($mem, $uid, 'trendyol', [
        ['barcode' => '1001', 'name' => 'Kılıf', 'category' => 'Aksesuar', 'price' => 150, 'vat_rate' => 20, 'commission_rate' => 21],
    ]);
    // kullanıcı maliyet ve kargo girer (komisyon API'den gelir)
    $mem->prepare("UPDATE products SET cost = 400, cargo = 65 WHERE barcode = '1001'")->execute();
    $p0 = $mem->query("SELECT commission_rate FROM products WHERE barcode = '1001'")->fetch();
    check('katalog API komisyonu yazar', calc_format((float)$p0['commission_rate']), '21,00');

    // API tekrar gelir (fiyat + komisyon değişti) — maliyet/kargo korunmalı, komisyon güncellenmeli
    sync_upsert_catalog($mem, $uid, 'trendyol', [
        ['barcode' => '1001', 'name' => 'Kılıf v2', 'category' => 'Aksesuar', 'price' => 160, 'vat_rate' => 20, 'commission_rate' => 22],
    ]);
    $p = $mem->query("SELECT price, cost, cargo, commission_rate FROM products WHERE barcode = '1001'")->fetch();
    check('katalog fiyatı günceller', calc_format((float)$p['price']), '160,00');
    check('katalog maliyeti korur', calc_format((float)$p['cost']), '400,00');
    check('katalog kargoyu korur', calc_format((float)$p['cargo']), '65,00');
    check('katalog komisyonu günceller (API)', calc_format((float)$p['commission_rate']), '22,00');

    // API komisyonsuz gelirse (COALESCE) mevcut komisyon korunur
    sync_upsert_catalog($mem, $uid, 'trendyol', [
        ['barcode' => '1001', 'name' => 'Kılıf v3', 'category' => 'Aksesuar', 'price' => 170, 'vat_rate' => 20],
    ]);
    $p2 = $mem->query("SELECT commission_rate FROM products WHERE barcode = '1001'")->fetch();
    check('katalog komisyonsuzda korur', calc_format((float)$p2['commission_rate']), '22,00');
}

if ($failed > 0) {
    fwrite(STDERR, "{$failed} kontrol BAŞARISIZ.\n");
    exit(1);
}
echo "✔ PHP JSON eşleme testi geçti: {$passed} kontrol.\n";
