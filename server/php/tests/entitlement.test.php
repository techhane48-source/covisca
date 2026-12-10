<?php
declare(strict_types=1);

/*
 * covisca — Hakediş Kontrolü testleri.
 * Ekstre (settlements) senkronu + 3 kontrol:
 *   1) Fazla kargo faturası (fatura adedi > gerçek paket adedi)
 *   2) Eksik satış bedeli (ekstreye yansıyan net < sipariş satışı)
 *   3) Eksik iade komisyonu (iade var, komisyon iadesi yok)
 */

require __DIR__ . '/../lib/crypto.php';
require __DIR__ . '/../lib/db.php';
require __DIR__ . '/../lib/auth.php';
require __DIR__ . '/../lib/engine.php';
require __DIR__ . '/../lib/cargo.php';
require __DIR__ . '/../lib/settlements.php';
require __DIR__ . '/../lib/entitlement.php';

$passed = 0;
$failed = 0;
function check(string $label, string $actual, string $expected): void {
    global $passed, $failed;
    if ($actual === $expected) { $passed++; }
    else { $failed++; fwrite(STDERR, "  x {$label}: beklenen \"{$expected}\", alinan \"{$actual}\"\n"); }
}

/* ---- yardimcilar ---- */
function ent_db(): array {
    $mem = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    covisca_migrate($mem);
    $reg = auth_register($mem, 'hakedis' . random_int(1000, 9999) . '@covisca.com', '12345678');
    return [$mem, (int)$reg['id']];
}
function ent_order(PDO $db, int $uid, string $num, string $pkg, float $sale, string $status = 'Delivered', int $returns = 0, string $date = '2025-01-10 10:00:00'): void {
    $st = $db->prepare("INSERT INTO orders (user_id, marketplace, order_number, package_id, status, sale, return_count, order_date)
        VALUES (?, 'trendyol', ?, ?, ?, ?, ?, ?)");
    $st->execute([$uid, $num, $pkg, $status, $sale, $returns, $date]);
}
function ent_settle(PDO $db, int $uid, string $id, string $type, string $num, float $debt, float $credit, ?int $pkg = null, float $comm = 0.0, string $date = '2025-01-15 10:00:00'): void {
    $st = $db->prepare("INSERT INTO settlement_lines
        (user_id, marketplace, source_id, transaction_type, transaction_date, order_number, shipment_package_id, debt, credit, commission_amount)
        VALUES (?, 'trendyol', ?, ?, ?, ?, ?, ?, ?, ?)");
    $st->execute([$uid, $id, $type, $date, $num, $pkg, $debt, $credit, $comm]);
}
function ent_cargo(PDO $db, int $uid, string $serial, int $parcel, string $num, string $type, float $amount, int $desi = 1): void {
    $st = $db->prepare("INSERT INTO cargo_invoice_lines
        (user_id, marketplace, invoice_serial, parcel_unique_id, order_number, package_type, amount, desi)
        VALUES (?, 'trendyol', ?, ?, ?, ?, ?, ?)");
    $st->execute([$uid, $serial, $parcel, $num, $type, $amount, $desi]);
}
const ENT_FROM = '2025-01-01 00:00:00';
const ENT_TO = '2025-02-01 00:00:00';

/* --- 1) settlements_map_rows --- */
{
    $rows = settlements_map_rows(['content' => [[
        'id' => 'S1', 'transactionType' => 'Satış', 'transactionDate' => 1735689600000,
        'orderNumber' => 'O1', 'barcode' => 'B1', 'shipmentPackageId' => 777,
        'debt' => 0, 'credit' => 100.5, 'commissionAmount' => 21.1, 'commissionRate' => 21,
        'commissionInvoiceSerialNumber' => 'DCF1', 'paymentDate' => 1735776000000,
        'description' => 'Satış',
    ]]]);
    check('ekstre satir sayisi', (string)count($rows), '1');
    check('ekstre tip', $rows[0]['transaction_type'], 'Satış');
    check('ekstre tarih (UTC)', (string)$rows[0]['transaction_date'], '2025-01-01 00:00:00');
    check('ekstre siparis', $rows[0]['order_number'], 'O1');
    check('ekstre paket', (string)$rows[0]['shipment_package_id'], '777');
    check('ekstre credit', (string)$rows[0]['credit'], '100.5');
    check('ekstre komisyon', (string)$rows[0]['commission_amount'], '21.1');
    check('ekstre komisyon seri', (string)$rows[0]['commission_invoice_serial'], 'DCF1');

    $empty = settlements_map_rows(['content' => [['transactionType' => 'Satış']]]);
    check('id yoksa atlanir', (string)count($empty), '0');
}

/* --- 2) settlements_sync (sahte API) --- */
{
    [$db, $uid] = ent_db();
    $calls = [];
    $get = function (string $base, string $sid, string $key, string $sec, string $path, array $q) use (&$calls): array {
        $calls[] = $q['transactionType'];
        if ($q['transactionType'] !== 'Sale') return ['ok' => true, 'body' => ['content' => [], 'totalPages' => 1]];
        $page = (int)$q['page'];
        $content = $page === 0
            ? [['id' => 'S1', 'transactionType' => 'Satış', 'transactionDate' => 1735689600000, 'orderNumber' => 'A1', 'credit' => 10, 'debt' => 0]]
            : [['id' => 'S2', 'transactionType' => 'Satış', 'transactionDate' => 1735689600000, 'orderNumber' => 'A2', 'credit' => 20, 'debt' => 0]];
        return ['ok' => true, 'body' => ['content' => $content, 'totalPages' => 2]];
    };
    $r = settlements_sync($db, $uid, 'trendyol', ['seller_id' => '1', 'api_key' => 'k', 'api_secret' => 's'], 30, $get);
    check('senkron satir', (string)$r['stored'], '2');
    check('senkron tip sayisi', (string)count(COVISCA_SETTLEMENT_TYPES), '7');
    check('Sale cagrildi', (string)in_array('Sale', $calls, true), '1');
    check('Return cagrildi', (string)in_array('Return', $calls, true), '1');
    $n = (int)$db->query("SELECT COUNT(*) FROM settlement_lines WHERE order_number = 'A2'")->fetchColumn();
    check('ikinci sayfa yazildi', (string)$n, '1');

    settlements_sync($db, $uid, 'trendyol', ['seller_id' => '1', 'api_key' => 'k', 'api_secret' => 's'], 30, $get);
    $n2 = (int)$db->query('SELECT COUNT(*) FROM settlement_lines')->fetchColumn();
    check('tekrar senkron cogaltmaz', (string)$n2, '2');
}

/* --- 3) Fazla kargo faturasi --- */
{
    [$db, $uid] = ent_db();
    ent_order($db, $uid, 'O1', 'P1', 600);
    ent_order($db, $uid, 'O1', 'P2', 400);
    ent_settle($db, $uid, 'S1', 'Satış', 'O1', 0, 600, 111);
    ent_settle($db, $uid, 'S2', 'Satış', 'O1', 0, 400, 222);
    ent_cargo($db, $uid, 'D1', 900001, 'O1', 'Gönderi Kargo Bedeli', 150.0, 1);
    ent_cargo($db, $uid, 'D1', 900002, 'O1', 'Gönderi Kargo Bedeli', 120.0, 4);

    ent_order($db, $uid, 'O2', 'P3', 500);
    ent_settle($db, $uid, 'S3', 'Satış', 'O2', 0, 500, 333);
    ent_cargo($db, $uid, 'D2', 900003, 'O2', 'Gönderi Kargo Bedeli', 159.08, 3);
    ent_cargo($db, $uid, 'D2', 900004, 'O2', 'Gönderi Kargo Bedeli', 150.72, 6);

    // Ekstre kapsami olmayan siparis yanlis pozitif uretmemeli.
    ent_order($db, $uid, 'O3', 'P4', 300);
    ent_cargo($db, $uid, 'D3', 900005, 'O3', 'Gönderi Kargo Bedeli', 100.0, 1);
    ent_cargo($db, $uid, 'D3', 900006, 'O3', 'Gönderi Kargo Bedeli', 110.0, 2);

    $rows = entitlement_extra_cargo($db, $uid, 'trendyol', ENT_FROM, ENT_TO);
    check('fazla kargo adedi', (string)count($rows), '1');
    check('fazla kargo siparis', $rows[0]['order_number'], 'O2');
    check('fazla kargo paket', (string)$rows[0]['packages'], '1');
    check('fazla kargo fatura', (string)$rows[0]['invoices'], '2');
    check('fazla kargo toplam', calc_format((float)$rows[0]['total']), '309,80');
    check('fazla kargo tutar', calc_format((float)$rows[0]['extra']), '150,72');

    // Ayni parcel iki ayri faturada -> fazla.
    [$db2, $uid2] = ent_db();
    ent_order($db2, $uid2, 'O9', 'P9', 500);
    ent_settle($db2, $uid2, 'T1', 'Satış', 'O9', 0, 500, 999);
    ent_cargo($db2, $uid2, 'D9A', 900009, 'O9', 'Gönderi Kargo Bedeli', 150.0, 1);
    ent_cargo($db2, $uid2, 'D9B', 900009, 'O9', 'Gönderi Kargo Bedeli', 150.0, 1);
    $dup = entitlement_extra_cargo($db2, $uid2, 'trendyol', ENT_FROM, ENT_TO);
    check('cift parcel uyarisi', (string)count($dup), '1');
    check('cift parcel isareti', (string)$dup[0]['duplicate_parcel'], '1');
}

/* --- 4) Eksik satis bedeli --- */
{
    [$db, $uid] = ent_db();
    ent_order($db, $uid, 'A1', 'P1', 1000);
    ent_settle($db, $uid, 'S1', 'Satış', 'A1', 0, 1100, 111);
    ent_settle($db, $uid, 'S2', 'İndirim', 'A1', 100, 0, 111);

    ent_order($db, $uid, 'A2', 'P2', 1000);
    ent_settle($db, $uid, 'S3', 'Satış', 'A2', 0, 900, 222);

    ent_order($db, $uid, 'A3', 'P3', 700);

    $today = (new DateTimeImmutable('now', new DateTimeZone('Europe/Istanbul')))->format('Y-m-d H:i:s');
    ent_order($db, $uid, 'A4', 'P4', 800, 'Delivered', 0, $today);
    ent_settle($db, $uid, 'S4', 'Satış', 'A4', 0, 100, 444);

    ent_order($db, $uid, 'A5', 'P5', 900, 'Returned');
    ent_settle($db, $uid, 'S5', 'Satış', 'A5', 0, 900, 555);
    ent_settle($db, $uid, 'S6', 'İade', 'A5', 900, 0, 666);

    $rows = entitlement_missing_sale($db, $uid, 'trendyol', ENT_FROM, ENT_TO);
    check('eksik satis adedi', (string)count($rows), '1');
    check('eksik satis siparis', $rows[0]['order_number'], 'A2');
    check('eksik satis tutari', calc_format((float)$rows[0]['missing']), '100,00');
    check('eksik satis beklenen', calc_format((float)$rows[0]['expected']), '1.000,00');
    check('eksik satis yansiyan', calc_format((float)$rows[0]['settled']), '900,00');

    [$db2, $uid2] = ent_db();
    ent_order($db2, $uid2, 'B1', 'P1', 4708.90);
    ent_settle($db2, $uid2, 'S7', 'Satış', 'B1', 0, 4708.88, 111);
    check('kurus toleransi', (string)count(entitlement_missing_sale($db2, $uid2, 'trendyol', ENT_FROM, ENT_TO)), '0');
}

/* --- 5) Eksik iade komisyonu --- */
{
    [$db, $uid] = ent_db();
    ent_order($db, $uid, 'R1', 'P1', 500, 'Delivered', 1);
    ent_settle($db, $uid, 'S1', 'Satış', 'R1', 0, 500, 111);

    ent_order($db, $uid, 'R2', 'P2', 500, 'Delivered', 1);
    ent_settle($db, $uid, 'S2', 'Satış', 'R2', 0, 500, 222);
    ent_settle($db, $uid, 'S3', 'İade', 'R2', 250, 0, 333, 50.0);

    ent_order($db, $uid, 'R3', 'P3', 500, 'Delivered', 1);
    ent_settle($db, $uid, 'S4', 'Satış', 'R3', 0, 500, 444);
    ent_settle($db, $uid, 'S5', 'İade', 'R3', 250, 0, 555, 0.0);

    ent_order($db, $uid, 'R4', 'P4', 500);

    $rows = entitlement_unmatched_commission($db, $uid, 'trendyol', ENT_FROM, ENT_TO);
    $nums = array_map(static fn($r) => $r['order_number'], $rows);
    sort($nums);
    check('iade komisyon adedi', (string)count($rows), '2');
    check('iade komisyon siparisler', implode(',', $nums), 'R1,R3');
    $problems = array_map(static fn($r) => $r['problem'], $rows);
    $problems = array_values(array_unique($problems));
    sort($problems);
    check('iade komisyon sorunlari', implode('|', $problems), 'İade komisyonu yansımadı|İade satırı yok');
}

/* --- 6) Kargo fatura satiri deposu --- */
{
    [$db, $uid] = ent_db();
    $items = [
        ['shipmentPackageType' => 'Gönderi Kargo Bedeli', 'parcelUniqueId' => 1, 'orderNumber' => 'C1', 'amount' => 10.5, 'desi' => 2, 'serial' => 'DDF1'],
        ['shipmentPackageType' => 'Gönderi Kargo Bedeli', 'parcelUniqueId' => 2, 'orderNumber' => 'C1', 'amount' => 20.5, 'desi' => 3, 'serial' => 'DDF1'],
    ];
    check('kargo satir yazildi', (string)cargo_lines_store($db, $uid, 'trendyol', $items), '2');
    cargo_lines_store($db, $uid, 'trendyol', $items);
    check('kargo satir cogalmaz', (string)$db->query('SELECT COUNT(*) FROM cargo_invoice_lines')->fetchColumn(), '2');
    $sum = (float)$db->query("SELECT SUM(amount) FROM cargo_invoice_lines WHERE order_number = 'C1'")->fetchColumn();
    check('kargo satir toplami', calc_format($sum), '31,00');
}

echo ($failed === 0 ? "OK" : "FAIL") . " entitlement: {$passed} gecti, {$failed} kaldi\n";
exit($failed === 0 ? 0 : 1);
