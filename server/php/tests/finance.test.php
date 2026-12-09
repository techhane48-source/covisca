<?php
declare(strict_types=1);

/*
 * covisca — finans defteri + dönem gerçek net kâr testi.
 * Reklam/ceza/diğer sınıflandırması, çift sayım koruması ve dönem kârı doğrulanır.
 */

require __DIR__ . '/../lib/crypto.php';
require __DIR__ . '/../lib/db.php';
require __DIR__ . '/../lib/auth.php';
require __DIR__ . '/../lib/engine.php';
require __DIR__ . '/../lib/order.php';
require __DIR__ . '/../lib/sync.php';
require __DIR__ . '/../lib/finance.php';

$passed = 0;
$failed = 0;
function check(string $label, string $actual, string $expected): void {
    global $passed, $failed;
    if ($actual === $expected) { $passed++; }
    else { $failed++; fwrite(STDERR, "  ✗ {$label}: beklenen \"{$expected}\", alınan \"{$actual}\"\n"); }
}

/* --- 1) Sınıflandırma --- */
{
    check('reklam → ads', (string)finance_bucket('Reklam Bedeli'), 'ads');
    check('termin gecikme → ceza', (string)finance_bucket('Termin Gecikme Bedeli'), 'penalty');
    check('eksik ürün → ceza', (string)finance_bucket('Eksik Ürün Faturası'), 'penalty');
    check('yanlış ürün → ceza', (string)finance_bucket('Yanlış Ürün Faturası'), 'penalty');
    check('kusurlu ürün → ceza', (string)finance_bucket('Kusurlu Ürün Faturası'), 'penalty');
    check('kargo fatura → çift sayım yok (null)', finance_bucket('Kargo Fatura') === null ? '1' : '0', '1');
    check('komisyon fatura → çift sayım yok (null)', finance_bucket('Komisyon Faturası') === null ? '1' : '0', '1');
    check('platform hizmet → çift sayım yok (null)', finance_bucket('Platform Hizmet Bedeli') === null ? '1' : '0', '1');
    check('bilinmeyen → diğer', (string)finance_bucket('Fatura Kontör Satış Bedeli'), 'other');
}

/* --- 2) JSON eşleme --- */
{
    $items = map_finance_items(['content' => [[
        'id' => 'DDF1', 'transactionDate' => 1796593963844, 'transactionType' => 'Reklam Bedeli',
        'description' => 'Satıcı Reklamı', 'debt' => 4000, 'credit' => 0, 'paymentDate' => 1796507563844,
    ]]]);
    check('finans satır adedi', (string)count($items), '1');
    check('finans tarih (gmdate)', $items[0]['transaction_date'], gmdate('Y-m-d H:i:s', intdiv(1796593963844, 1000)));
    check('finans bucket', (string)$items[0]['bucket'], 'ads');
    check('finans debt', calc_format($items[0]['debt']), '4.000,00');
}

/* --- 3) Dönem özeti + gerçek net kâr (çift sayım koruması) --- */
{
    $mem = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    covisca_migrate($mem);
    $reg = auth_register($mem, 'fin@covisca.com', '12345678');
    $uid = (int)$reg['id'];

    // 2 sipariş: 1000 satış, 400 maliyet, %20 komisyon, 100 kargo (işlem neti hesaplanır)
    sync_store_orders($mem, $uid, 'trendyol', [[
        'order_number' => 'F1', 'package_id' => '', 'status' => 'Delivered', 'order_date' => '2026-12-07 10:00:00',
        'cargo' => 100, 'cargo_source' => 'kargo anlaşması',
        'lines' => [[ 'sale' => 1000, 'cost' => 400, 'commission_rate' => 20, 'vat_rate' => 20 ]],
    ]]);

    $o = $mem->query("SELECT profit FROM orders WHERE order_number='F1'")->fetch();
    $orderProfit = (float)$o['profit'];

    // finans: reklam 100, ceza 50, kargo faturası 999 (çift sayılmamalı)
    $ins = $mem->prepare("INSERT INTO finance_items (user_id, marketplace, source_id, transaction_date, transaction_type, bucket, debt, credit)
        VALUES (?,?,?,?,?,?,?,0)");
    $ins->execute([$uid, 'trendyol', 'A1', '2026-12-07 09:00:00', 'Reklam Bedeli', 'ads', 100]);
    $ins->execute([$uid, 'trendyol', 'A2', '2026-12-07 09:00:00', 'Termin Gecikme Bedeli', 'penalty', 50]);
    $ins->execute([$uid, 'trendyol', 'A3', '2026-12-07 09:00:00', 'Kargo Fatura', null, 999]);
    // dönem dışı reklam
    $ins->execute([$uid, 'trendyol', 'A4', '2026-12-01 09:00:00', 'Reklam Bedeli', 'ads', 777]);

    $fin = finance_period_summary($mem, $uid, 'trendyol', '2026-12-07 00:00:00', '2026-12-08 00:00:00');
    check('dönem reklam', calc_format($fin['ads']), '100,00');
    check('dönem ceza', calc_format($fin['penalty']), '50,00');
    check('dönem diğer (kargo fatura hariç)', calc_format($fin['other']), '0,00');
    check('dönem toplam ek gider', calc_format($fin['extra']), '150,00');

    $pp = period_profit_summary($mem, $uid, 'trendyol', '2026-12-07 00:00:00', '2026-12-08 00:00:00');
    check('dönem sipariş kârı', calc_format($pp['orders']['profit']), calc_format($orderProfit));
    check('gerçek net = işlem neti - 150', calc_format($pp['real_profit']), calc_format($orderProfit - 150));
    check('dönem dışı reklam düşülmedi', calc_format($pp['extra']), '150,00');

    // Saat dilimi: finans UTC saklanır, rapor dönemi İstanbul'dur.
    [$uf, $ut] = finance_utc_bounds('2026-11-10 00:00:00', '2026-11-11 00:00:00');
    check('İstanbul gün başı → UTC', $uf, '2026-11-09 21:00:00');
    check('İstanbul gün sonu → UTC', $ut, '2026-11-10 21:00:00');

    // 09.11 21:08 UTC = 10.11 00:08 İstanbul → 10 Kasım raporuna girer.
    $ins->execute([$uid, 'trendyol', 'A5', '2026-11-09 21:08:40', 'Reklam Bedeli', 'ads', 4000]);
    $finB = finance_period_summary($mem, $uid, 'trendyol', '2026-11-10 00:00:00', '2026-11-11 00:00:00');
    check('gece yarısı reklamı İstanbul gününe girer', calc_format($finB['ads']), '4.000,00');
}

if ($failed > 0) {
    fwrite(STDERR, "{$failed} kontrol BAŞARISIZ.\n");
    exit(1);
}
echo "✔ PHP finans defteri testi geçti: {$passed} kontrol.\n";
