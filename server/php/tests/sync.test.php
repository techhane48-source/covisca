<?php
declare(strict_types=1);

/*
 * covisca — Trendyol senkronu UÇTAN UCA altın testi (canlı API yok, sahte yanıtla).
 * sync_trendyol'un tam boru hattını (çek → eşle → katalog → kâr → sakla → durum) doğrular:
 * gerçek JSON şemasından kurulan örnek yanıtlarla.
 */

require __DIR__ . '/../lib/crypto.php';
require __DIR__ . '/../lib/db.php';
require __DIR__ . '/../lib/auth.php';
require __DIR__ . '/../lib/integration.php';
require __DIR__ . '/../lib/engine.php';
require __DIR__ . '/../lib/order.php';
require __DIR__ . '/../lib/trendyol.php';
require __DIR__ . '/../lib/sync.php';
require __DIR__ . '/../lib/map.php';
require __DIR__ . '/../lib/sync_run.php';
require_once __DIR__ . '/../lib/products.php';

$passed = 0;
$failed = 0;
function check(string $label, string $actual, string $expected): void {
    global $passed, $failed;
    if ($actual === $expected) { $passed++; }
    else { $failed++; fwrite(STDERR, "  ✗ {$label}: beklenen \"{$expected}\", alınan \"{$actual}\"\n"); }
}

$mem = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
covisca_migrate($mem);
$reg = auth_register($mem, 'sync@covisca.com', '12345678');
$uid = (int)$reg['id'];

// Kullanıcı ürün maliyetini daha önce girmiş gibi hazırla (barkod 1001).
sync_upsert_catalog($mem, $uid, 'trendyol', [
    ['barcode' => '1001', 'name' => 'Silikon Kılıf', 'category' => 'Aksesuar', 'price' => 150, 'vat_rate' => 20],
]);
$mem->exec("UPDATE products SET cost = 400, cargo = 65 WHERE barcode = '1001'");

// Sahte Trendyol yanıtları (resmî şema).
$productsBody = [
    'page' => 0, 'size' => 100, 'totalPages' => 1, 'totalElements' => 1,
    'content' => [[
        'contentId' => 1,
        'title' => 'Silikon Kılıf',
        'category' => ['id' => 100, 'name' => 'Cep Telefonu Aksesuarı'],
        'variants' => [[
            'barcode' => '1001', 'onSale' => true,
            'price' => ['salePrice' => 150.0, 'listPrice' => 180.0],
            'vatRate' => 20,
            'commission' => 19,
        ]],
    ]],
];
$ordersBody = [
    'page' => 0, 'size' => 200, 'totalPages' => 1, 'totalElements' => 2,
    'content' => [
        [
            'id' => 9001, 'orderNumber' => 'ABC123', 'status' => 'Shipped', 'totalPrice' => 717.74,
            'cargoDeci' => 3, 'cargoProviderName' => 'Yurtiçi Kargo Marketplace',
            'orderDate' => 1796674000000,
            'lines' => [[
                'barcode' => '1001', 'productName' => 'Silikon Kılıf', 'merchantSku' => 'SK1',
                'quantity' => 1, 'price' => 717.74, 'amount' => 717.74,
                'productCategory' => 'Cep Telefonu Aksesuarı',
            ]],
        ],
        [
            'id' => 9002, 'orderNumber' => 'XYZ999', 'status' => 'Cancelled', 'totalPrice' => 100,
            'lines' => [[
                'barcode' => '1001', 'productName' => 'Silikon Kılıf', 'quantity' => 1, 'price' => 100,
            ]],
        ],
        [
            'id' => 9003, 'orderNumber' => 'DEF456', 'status' => 'Shipped', 'totalPrice' => 500,
            'cargoProviderName' => 'Yurtiçi Kargo Marketplace',
            'lines' => [[
                'barcode' => '1001', 'productName' => 'Silikon Kılıf', 'quantity' => 1, 'price' => 500,
            ]],
        ],
    ],
];

$fakeGet = function (string $base, string $sid, string $key, string $sec, string $path, array $query) use ($productsBody, $ordersBody): array {
    if (strpos($path, '/products/approved') !== false) {
        return ['ok' => true, 'http' => 200, 'body' => $productsBody, 'error' => ''];
    }
    if (strpos($path, '/orders') !== false) {
        return ['ok' => true, 'http' => 200, 'body' => $ordersBody, 'error' => ''];
    }
    return ['ok' => false, 'http' => 404, 'body' => null, 'error' => 'bilinmeyen uç: ' . $path];
};

$iid = (int)integration_save($mem, $uid, 'trendyol', '1000', 'key', 'sec')['id'];

$r = sync_trendyol($mem, $uid, ['seller_id' => '1000', 'api_key' => 'key', 'api_secret' => 'sec'], $iid, $fakeGet);

check('sync ok', $r['ok'] ? '1' : '0', '1');
check('sync ürün adedi', (string)$r['products'], '1');
check('sync sipariş adedi', (string)$r['orders'], '3');

// maliyet korundu mu
$p = $mem->query("SELECT price, cost, cargo, commission_rate FROM products WHERE barcode = '1001'")->fetch();
check('katalog maliyet korundu', calc_format((float)$p['cost']), '400,00');
check('katalog API komisyonu yazıldı', calc_format((float)$p['commission_rate']), '19,00');

// sipariş kârı: kargo, taşıyıcıya göre (Yurtiçi) kargo firmasının kestiği desi'den (cargoDeci 3 → 159,07) hesaplanır.
$cargoExpected = cargo_fee_from_desi(3.0, 'YURTICI');
$o = $mem->query("SELECT sale, cost, profit, net_kdv, stopaj, cargo, cargo_source, order_date FROM orders WHERE order_number = 'ABC123'")->fetch();
check('sipariş tarihi eşlendi', (string)$o['order_date'], gmdate('Y-m-d H:i:s', 1796674000));
check('sipariş satış', calc_format((float)$o['sale']), '717,74');
check('sipariş maliyet', calc_format((float)$o['cost']), '400,00');
check('sipariş kargo (Yurtiçi 3 desi → 159,07)', calc_format((float)$o['cargo']), calc_format($cargoExpected['fee']));
check('sipariş kargo kaynağı', (string)$o['cargo_source'], 'desi tarifesi');
$exp = calc_order_profit([[ 'sale' => 717.74, 'cost' => 400, 'commission_rate' => 19, 'vat_rate' => 20 ]], 'trendyol', ['cargo' => $cargoExpected['fee']]);
check('sipariş net kâr (kargolu)', calc_format((float)$o['profit']), calc_format($exp['profit']));
check('sipariş net KDV', calc_format((float)$o['net_kdv']), calc_format($exp['netKdv']));
check('sipariş stopaj', calc_format((float)$o['stopaj']), calc_format($exp['stopaj']));

// iptal edilen sipariş DURUMUYLA saklanır (sonra iptal olan aktif kayıt kârı şişirmesin),
// ama aktif/dönem özetlerine girmez.
$cancelled = (int)$mem->query("SELECT COUNT(*) FROM orders WHERE order_number = 'XYZ999' AND status = 'Cancelled'")->fetchColumn();
check('iptal sipariş durumuyla saklanır', (string)$cancelled, '1');
$activeCancelled = (int)$mem->query("SELECT COUNT(*) FROM orders WHERE order_number = 'XYZ999' AND LOWER(status) NOT IN ('cancelled','returned','unsupplied')")->fetchColumn();
check('iptal sipariş aktif özete girmez', (string)$activeCancelled, '0');

// Melontik kuralı: Trendyol'un bildirdiği desi (cargoDeci) önce gelir; yoksa ürün desisi.
// Ürün desisi 5 girilse bile ABC123'te cargoDeci=3 olduğu için kargo 159,07 kalır.
product_set_desi($mem, $uid, 'trendyol', '1001', 5);
sync_trendyol($mem, $uid, ['seller_id' => '1000', 'api_key' => 'key', 'api_secret' => 'sec'], $iid, $fakeGet);
$o2 = $mem->query("SELECT cargo, cargo_source FROM orders WHERE order_number = 'ABC123'")->fetch();
check('Trendyol desisi (3) ürün desisini ezer → 159,07', calc_format((float)$o2['cargo']), calc_format(cargo_fee_from_desi(3.0, 'YURTICI')['fee']));
check('Trendyol desisi kaynağı', (string)$o2['cargo_source'], 'desi tarifesi');

// cargoDeci yoksa ürün desisi (5) kullanılır → 188,59
$o3 = $mem->query("SELECT cargo FROM orders WHERE order_number = 'DEF456'")->fetch();
check('Trendyol desisi yoksa ürün desisi → 188,59', calc_format((float)$o3['cargo']), calc_format(cargo_fee_from_desi(5.0, 'YURTICI')['fee']));

// entegrasyon durumu ok
$status = $mem->query("SELECT status FROM integrations WHERE id = {$iid}")->fetch();
check('entegrasyon durumu ok', (string)$status['status'], 'ok');

/* --- Bölünmüş siparişte hizmet bedeli sipariş başına BİR kez --- */
{
    $mem = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    covisca_migrate($mem);
    $reg = auth_register($mem, 'split-svc@covisca.com', '12345678');
    $uid = (int)$reg['id'];

    sync_store_orders($mem, $uid, 'trendyol', [
        ['order_number' => 'SP1', 'package_id' => 'p1', 'status' => 'Shipped', 'cargo' => 0,
         'lines' => [['sale' => 500, 'cost' => 200, 'commission_rate' => 20, 'vat_rate' => 20]]],
        ['order_number' => 'SP1', 'package_id' => 'p2', 'status' => 'Delivered', 'cargo' => 0,
         'lines' => [['sale' => 300, 'cost' => 100, 'commission_rate' => 20, 'vat_rate' => 20]]],
    ]);

    $svc = (float)$mem->query("SELECT SUM(service_fee) FROM orders WHERE order_number = 'SP1'")->fetchColumn();
    check('bölünmüş siparişte hizmet bedeli bir kez (13,19)', calc_format($svc), '13,19');

    // Net KDV tabanı sipariş başına: 1. paket negatif, 2. paket pozitif → toplam sipariş KDV'si
    sync_store_orders($mem, $uid, 'trendyol', [
        ['order_number' => 'NV1', 'package_id' => 'a', 'status' => 'Shipped', 'cargo' => 0,
         'lines' => [['sale' => 100, 'cost' => 200, 'commission_rate' => 0, 'vat_rate' => 20]]],
        ['order_number' => 'NV1', 'package_id' => 'b', 'status' => 'Delivered', 'cargo' => 0,
         'lines' => [['sale' => 1000, 'cost' => 100, 'commission_rate' => 0, 'vat_rate' => 20]]],
    ]);
    // ham KDV: paket a = 100*20/120 - 200*20/120 - hizmet KDV(13,19*20/120) ≈ -18,87 ; paket b = +150
    // sipariş toplamı = 131,13 (satır KDV'leri 2 haneye yuvarlandıktan sonra; paket başına 0'a sabitlenseydi 150 olurdu)
    $nkdv = (float)$mem->query("SELECT SUM(net_kdv) FROM orders WHERE order_number = 'NV1'")->fetchColumn();
    check('net KDV sipariş başına taban (131,13)', calc_format($nkdv), '131,13');
    $neg = (int)$mem->query("SELECT COUNT(*) FROM orders WHERE order_number = 'NV1' AND net_kdv < 0")->fetchColumn();
    check('paket net KDV negatif değil', (string)$neg, '0');
}

if ($failed > 0) {
    fwrite(STDERR, "{$failed} kontrol BAŞARISIZ.\n");
    exit(1);
}
echo "✔ PHP Trendyol senkronu (uçtan uca) testi geçti: {$passed} kontrol.\n";
