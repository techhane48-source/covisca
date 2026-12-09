<?php
declare(strict_types=1);

/*
 * covisca — kargo (desi → tarife → tahmin) + fatura mutabakatı altın testi.
 * Canlı API yok; tarife merdiveni + fatura kalem eşlemesi + tahmin→kesin değişimi doğrulanır.
 */

require __DIR__ . '/../lib/crypto.php';
require __DIR__ . '/../lib/db.php';
require __DIR__ . '/../lib/auth.php';
require __DIR__ . '/../lib/engine.php';
require __DIR__ . '/../lib/order.php';
require __DIR__ . '/../lib/sync.php';
require __DIR__ . '/../lib/cargo.php';
require __DIR__ . '/../lib/map.php';
require __DIR__ . '/../lib/sync_run.php';

$passed = 0;
$failed = 0;
function check(string $label, string $actual, string $expected): void {
    global $passed, $failed;
    if ($actual === $expected) { $passed++; }
    else { $failed++; fwrite(STDERR, "  ✗ {$label}: beklenen \"{$expected}\", alınan \"{$actual}\"\n"); }
}

/* --- 1) Desi → tarife --- */
{
    $r = cargo_fee_from_desi(null);
    check('desi yok → minimum (0 desi) 98,34', calc_format($r['fee']), '98,34');
    check('desi yok kaynak', $r['source'], '0 desi (minimum)');
    check('desi 0 → minimum 98,34', calc_format(cargo_fee_from_desi(0.0)['fee']), '98,34');
    check('desi 0.4 → 98,34', calc_format(cargo_fee_from_desi(0.4)['fee']), '98,34');
    check('desi 1 → 98,34', calc_format(cargo_fee_from_desi(1.0)['fee']), '98,34');
    check('desi 3 → 120,24', calc_format(cargo_fee_from_desi(3.0)['fee']), '120,24');
    check('desi 5 → 136,92', calc_format(cargo_fee_from_desi(5.0)['fee']), '136,92');
    check('desi 25 → 364,03', calc_format(cargo_fee_from_desi(25.0)['fee']), '364,03');
    check('desi 3 kaynak', cargo_fee_from_desi(3.0)['source'], 'desi tarifesi');

    // Yurtiçi taşıyıcı
    check('yurtiçi desi 3 → 159,07', calc_format(cargo_fee_from_desi(3.0, 'YURTICI')['fee']), '159,07');
    check('yurtiçi desi 5 → 188,59', calc_format(cargo_fee_from_desi(5.0, 'YURTICI')['fee']), '188,59');
    check('yurtiçi desi 6 → 197,70', calc_format(cargo_fee_from_desi(6.0, 'YURTICI')['fee']), '197,70');
    check('yurtiçi desi yok → min 146,10', calc_format(cargo_fee_from_desi(null, 'YURTICI')['fee']), '146,10');

    // taşıyıcı algılama
    check('taşıyıcı Yurtiçi algıla', cargo_carrier_from_name('Yurtiçi Kargo Marketplace'), 'YURTICI');
    check('taşıyıcı TEX algıla', cargo_carrier_from_name('Trendyol Express Marketplace'), 'TEX');
    check('taşıyıcı boş → TEX', cargo_carrier_from_name(null), 'TEX');
    check('taşıyıcı Aras algıla', cargo_carrier_from_name('Aras Kargo'), 'ARAS');
    check('taşıyıcı DHL algıla', cargo_carrier_from_name('DHL eCommerce Marketplace'), 'DHL');
    check('taşıyıcı PTT algıla', cargo_carrier_from_name('PTT Kargo Marketplace'), 'PTT');
    check('taşıyıcı Sürat algıla', cargo_carrier_from_name('Sürat Kargo'), 'SURAT');
    check('taşıyıcı Kolay Gelsin algıla', cargo_carrier_from_name('Kolay Gelsin Marketplace'), 'KOLAYGELSIN');
    check('taşıyıcı bilinmeyen → TEX', cargo_carrier_from_name('Bilinmeyen Firma'), 'TEX');
}

/* --- 2) Kargo faturası kalemi eşlemesi --- */
{
    $items = map_cargo_invoice_items([
        'content' => [
            ['shipmentPackageType' => 'Gönderi Kargo Bedeli', 'parcelUniqueId' => 7260001151141191, 'orderNumber' => '2111681160', 'amount' => 34.24, 'desi' => 1],
            ['shipmentPackageType' => 'İade Kargo Bedeli', 'parcelUniqueId' => 7265609146531138, 'orderNumber' => '2111161312', 'amount' => 34.24, 'desi' => 1],
        ],
    ]);
    check('fatura kalem adedi', (string)count($items), '2');
    check('kalem tip', $items[0]['shipmentPackageType'], 'Gönderi Kargo Bedeli');
    check('kalem sipariş no', $items[0]['orderNumber'], '2111681160');
    check('kalem tutar', calc_format($items[0]['amount']), '34,24');
    check('kalem desi', (string)$items[0]['desi'], '1');
}

/* --- 3) Tahmin → fatura mutabakatı --- */
{
    $mem = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    covisca_migrate($mem);
    $reg = auth_register($mem, 'kargo@covisca.com', '12345678');
    $uid = (int)$reg['id'];

    // tahmini kargolu sipariş (desi'den 65)
    sync_store_orders($mem, $uid, 'trendyol', [[
        'order_number' => 'A1', 'package_id' => '', 'status' => 'Shipped',
        'cargo' => 65, 'cargo_source' => 'desi tarifesi',
        'lines' => [[ 'sale' => 717.74, 'cost' => 400, 'commission_rate' => 19, 'vat_rate' => 20 ]],
    ]]);

    // fatura geldi: Gönderi Kargo Bedeli = 34.24 + İade Kargo Bedeli = 34.24
    // Melontik birebir (canlı doğrulandı): iadeli siparişte kargo = gönderi + iade faturası.
    $r = reconcile_cargo_invoices($mem, $uid, 'trendyol', [
        ['shipmentPackageType' => 'Gönderi Kargo Bedeli', 'orderNumber' => 'A1', 'amount' => 34.24, 'desi' => 1],
        ['shipmentPackageType' => 'İade Kargo Bedeli', 'orderNumber' => 'A1', 'amount' => 34.24, 'desi' => 1],
    ]);
    check('fatıralı eşleşme', (string)$r['matched'], '1');
    check('fatıralı güncelleme', (string)$r['updated'], '1');

    $o = $mem->query("SELECT cargo, cargo_source, profit, return_delivery_loss FROM orders WHERE order_number = 'A1'")->fetch();
    check('kargo = gönderi + iade faturası', calc_format((float)$o['cargo']), '68,48');
    check('iade kargo bedeli = siparişin toplam kargosu', calc_format((float)$o['return_delivery_loss']), '68,48');
    check('kargo kaynağı fatura', (string)$o['cargo_source'], 'fatura');

    $lines = order_lines_from_db($mem, 1);
    $expected = calc_order_profit($lines, 'trendyol', ['cargo' => 68.48]);
    check('kâr faturalı kargoyla yeniden hesaplandı', calc_format((float)$o['profit']), calc_format($expected['profit']));

    // Artımlı senkron tekrar tahmin gönderirse fatura korunmalı (fatura tahmine geri dönmez).
    sync_store_orders($mem, $uid, 'trendyol', [[
        'order_number' => 'A1', 'package_id' => '', 'status' => 'Delivered',
        'cargo' => 65, 'cargo_source' => 'desi tarifesi',
        'lines' => [[ 'sale' => 717.74, 'cost' => 400, 'commission_rate' => 19, 'vat_rate' => 20 ]],
    ]]);
    $o2 = $mem->query("SELECT cargo, cargo_source, profit FROM orders WHERE order_number = 'A1'")->fetch();
    check('tahmin gönderilse de fatura korunur', calc_format((float)$o2['cargo']), '68,48');
    check('kaynak fatura kalır', (string)$o2['cargo_source'], 'fatura');
    check('kâr faturayla kalır', calc_format((float)$o2['profit']), calc_format($expected['profit']));
}

/* --- 4) Kargo faturası senkronu (seri bul → kalem çek → mutabakat) --- */
{
    $mem = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    covisca_migrate($mem);
    $reg = auth_register($mem, 'fatura@covisca.com', '12345678');
    $uid = (int)$reg['id'];

    sync_store_orders($mem, $uid, 'trendyol', [[
        'order_number' => 'A1', 'package_id' => '', 'status' => 'Delivered',
        'cargo' => 65, 'cargo_source' => 'desi tarifesi',
        'lines' => [[ 'sale' => 300, 'cost' => 100, 'commission_rate' => 20, 'vat_rate' => 20 ]],
    ]]);

    $fakeGet = function (string $base, string $sid, string $key, string $sec, string $path, array $query): array {
        if (strpos($path, '/otherfinancials') !== false) {
            return ['ok' => true, 'http' => 200, 'body' => [
                'page' => 0, 'size' => 1000, 'totalPages' => 1, 'totalElements' => 1,
                'content' => [[ 'id' => 'S1', 'transactionType' => 'Kargo Fatura', 'debt' => 50, 'credit' => 0 ]],
            ], 'error' => ''];
        }
        if (strpos($path, '/cargo-invoice/') !== false) {
            return ['ok' => true, 'http' => 200, 'body' => [
                'page' => 0, 'size' => 500, 'totalPages' => 1, 'totalElements' => 1,
                'content' => [[ 'shipmentPackageType' => 'Gönderi Kargo Bedeli', 'orderNumber' => 'A1', 'amount' => 50, 'desi' => 2 ]],
            ], 'error' => ''];
        }
        return ['ok' => false, 'http' => 404, 'body' => null, 'error' => 'bilinmeyen uç: ' . $path];
    };

    $r = sync_cargo_invoices($mem, $uid, ['seller_id' => '1000', 'api_key' => 'k', 'api_secret' => 's'], $fakeGet);
    check('senkron seri adedi', (string)$r['serials'], '1');
    check('senkron kalem adedi', (string)$r['items'], '1');
    check('senkron eşleşme', (string)$r['matched'], '1');
    check('senkron güncelleme', (string)$r['updated'], '1');

    $o = $mem->query("SELECT cargo, cargo_source FROM orders WHERE order_number = 'A1'")->fetch();
    check('senkron kesin kargo (50)', calc_format((float)$o['cargo']), '50,00');
    check('senkron kaynak fatura', (string)$o['cargo_source'], 'fatura');
}

/* --- 5) Barem + kişisel kargo anlaşması + tahmin önceliği --- */
{
    // Barem (KDV dahil) — melontik "sepet tutarı baremi"
    $b = cargo_barem_fee('TEX', 100.0);
    check('barem TEX 0-199,99 → 46,49', calc_format($b['fee']), '46,49');
    check('barem kaynak', $b['source'], 'sepet tutarı baremi');
    check('barem TEX 200-349,99 → 84,49', calc_format(cargo_barem_fee('TEX', 250.0)['fee']), '84,49');
    // Melontik, taşıyıcıdan bağımsız olarak TEX barem satırını uyguluyor (canlı veriyle doğrulandı).
    check('barem DHL 0-199,99 → 46,49 (TEX satırı)', calc_format(cargo_barem_fee('DHL', 100.0)['fee']), '46,49');
    check('barem Yurtiçi 200-349,99 → 84,49 (TEX satırı)', calc_format(cargo_barem_fee('YURTICI', 300.0)['fee']), '84,49');

    // Kişisel anlaşma tablosu (sadece bantlar verilse bile tam tabloya açılır)
    $rates = [1 => 150.0, 2 => 150.0, 3 => 150.0, 4 => 150.0, 5 => 150.0, 6 => 160.0];
    check('rates desi 6 → 160', calc_format(cargo_fee_from_rates($rates, 6.0)['fee']), '160,00');
    check('rates kaynak', cargo_fee_from_rates($rates, 6.0)['source'], 'kargo anlaşması');
    check('rates desi 4 (5 bandında değil ama bant içi) → 150', calc_format(cargo_fee_from_rates($rates, 4.0)['fee']), '150,00');
    check('rates desi yok → min 150', calc_format(cargo_fee_from_rates($rates, null)['fee']), '150,00');

    // Tahmin önceliği: barem → kişisel → desi tarifesi
    $e1 = cargo_fee_estimate(5.0, 7.55, 'Trendyol Express Marketplace', $rates);
    check('tahmin: barem öncelikli (satış<350, desi≤10)', calc_format($e1['fee']), '46,49');
    $e2 = cargo_fee_estimate(6.0, 1388.0, 'DHL eCommerce Marketplace', $rates);
    check('tahmin: ≥350 → kişisel anlaşma (6→160)', calc_format($e2['fee']), '160,00');
    $e3 = cargo_fee_estimate(6.0, 1388.0, 'DHL eCommerce Marketplace', []);
    check('tahmin: anlaşma yok → desi tarifesi (TEX 6→150,72)', calc_format($e3['fee']), '150,72');
    $e4 = cargo_fee_estimate(11.0, 250.0, 'Trendyol Express Marketplace', $rates);
    check('tahmin: desi>10 → barem dışı → kişisel (üst kademe)', calc_format($e4['fee']), '160,00');
}

if ($failed > 0) {
    fwrite(STDERR, "{$failed} kontrol BAŞARISIZ.\n");
    exit(1);
}
echo "✔ PHP kargo testi geçti: {$passed} kontrol.\n";
