<?php
declare(strict_types=1);

/*
 * covisca — cari hesap ekstresi (Trendyol CHE /settlements).
 *
 * Neden ayrı bir defter: "Hakediş Kontrolü" (melontik'te 3 kontrol) yalnızca
 * ekstre satırlarıyla yapılabilir:
 *   - Satış bedeli kesildi mi?            → Sale satırları
 *   - İade komisyonu geri geldi mi?       → Return satırlarının commissionAmount'ı
 *   - Fazla kargo faturası                → DeliveryFee / kargo fatura kalemleri
 *
 * Endpoint kuralları (canlı doğrulandı):
 *   - transactionType ZORUNLU (Sale, Return, Discount, Coupon …)
 *   - size yalnızca 500 veya 1000
 *   - startDate/endDate milisaniye ve en çok 15 gün aralık
 */

require_once __DIR__ . '/trendyol.php';

/** covisca'nın hakediş için senkronladığı ekstre tipleri. */
const COVISCA_SETTLEMENT_TYPES = [
    'Sale', 'Return', 'Discount', 'DiscountCancel', 'Coupon', 'CouponCancel', 'DeliveryFee',
];

/**
 * settlements JSON → normalize satırlar.
 * @return array<int, array{source_id:string, transaction_type:string, transaction_date:?string,
 *         order_number:string, barcode:?string, shipment_package_id:?int, debt:float, credit:float,
 *         commission_amount:float, commission_rate:?float, commission_invoice_serial:?string,
 *         payment_date:?string, description:?string}>
 */
function settlements_map_rows(array $json): array {
    $out = [];
    foreach (($json['content'] ?? []) as $it) {
        $id = (string)($it['id'] ?? '');
        if ($id === '') continue;
        $ms = (int)($it['transactionDate'] ?? 0);
        $td = $ms > 0 ? gmdate('Y-m-d H:i:s', intdiv($ms, 1000)) : null;
        $pms = (int)($it['paymentDate'] ?? 0);
        $pd = $pms > 0 ? gmdate('Y-m-d H:i:s', intdiv($pms, 1000)) : null;
        $pkg = $it['shipmentPackageId'] ?? null;
        $serial = trim((string)($it['commissionInvoiceSerialNumber'] ?? ''));
        $out[] = [
            'source_id' => $id,
            'transaction_type' => (string)($it['transactionType'] ?? ''),
            'transaction_date' => $td,
            'order_number' => (string)($it['orderNumber'] ?? ''),
            'barcode' => isset($it['barcode']) ? (string)$it['barcode'] : null,
            'shipment_package_id' => $pkg !== null && $pkg !== '' ? (int)$pkg : null,
            'debt' => (float)($it['debt'] ?? 0),
            'credit' => (float)($it['credit'] ?? 0),
            'commission_amount' => (float)($it['commissionAmount'] ?? 0),
            'commission_rate' => isset($it['commissionRate']) && is_numeric($it['commissionRate']) ? (float)$it['commissionRate'] : null,
            'commission_invoice_serial' => $serial !== '' ? $serial : null,
            'payment_date' => $pd,
            'description' => isset($it['description']) ? (string)$it['description'] : null,
        ];
    }
    return $out;
}

/**
 * Ekstre defterini çeker ve upsert eder (son $days gün, 15 günlük pencereler).
 * @param array{seller_id:string, api_key:string, api_secret:string} $creds
 * @return array{items:int, stored:int, windows:int}
 */
function settlements_sync(PDO $db, int $userId, string $marketplace, array $creds, int $days = 120, ?callable $get = null): array {
    $marketplace = $marketplace === 'hepsiburada' ? 'hepsiburada' : 'trendyol';
    $sellerId = $creds['seller_id'];
    $apiKey = $creds['api_key'];
    $apiSecret = $creds['api_secret'];
    $base = TRENDYOL_FINANCE_CHE_BASE;

    $getFn = $get ?? function (string $base, string $sid, string $key, string $sec, string $path, array $query): array {
        return trendyol_get($base, $sid, $key, $sec, $path, $query);
    };

    $rows = [];
    $windows = 0;
    // Bugünden geriye 15 günlük pencereler (endDate gün sonuna hizalanır).
    $end = new DateTimeImmutable('tomorrow 00:00:00', new DateTimeZone('UTC'));
    $stop = $end->modify('-' . max(1, $days) . ' days');
    while ($end > $stop) {
        $start = $end->modify('-15 days');
        if ($start < $stop) $start = $stop;
        $windows++;
        foreach (COVISCA_SETTLEMENT_TYPES as $type) {
            $page = 0;
            while (true) {
                $r = $getFn($base, $sellerId, $apiKey, $apiSecret, trendyol_settlements_path($sellerId), [
                    'transactionType' => $type,
                    'startDate' => $start->getTimestamp() * 1000,
                    'endDate' => ($end->getTimestamp() - 1) * 1000,
                    'page' => $page,
                    'size' => 500,
                ]);
                if (empty($r['ok'])) break;
                $chunk = settlements_map_rows($r['body']);
                foreach ($chunk as $row) $rows[$row['source_id']] = $row;
                $totalPages = (int)($r['body']['totalPages'] ?? 1);
                $page++;
                if (!$chunk || $page >= $totalPages || $page > 200) break;
            }
        }
        $end = $start;
    }

    $up = $db->prepare(
        "INSERT INTO settlement_lines (user_id, marketplace, source_id, transaction_type, transaction_date,
            order_number, barcode, shipment_package_id, debt, credit, commission_amount, commission_rate,
            commission_invoice_serial, payment_date, description)
         VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
         ON CONFLICT(user_id, marketplace, source_id) DO UPDATE SET
            transaction_type = excluded.transaction_type,
            transaction_date = excluded.transaction_date,
            order_number = excluded.order_number,
            barcode = excluded.barcode,
            shipment_package_id = excluded.shipment_package_id,
            debt = excluded.debt,
            credit = excluded.credit,
            commission_amount = excluded.commission_amount,
            commission_rate = excluded.commission_rate,
            commission_invoice_serial = excluded.commission_invoice_serial,
            payment_date = excluded.payment_date,
            description = excluded.description"
    );
    $count = 0;
    $own = !$db->inTransaction();
    if ($own) $db->beginTransaction();
    try {
        foreach ($rows as $row) {
            $up->execute([
                $userId, $marketplace, $row['source_id'], $row['transaction_type'], $row['transaction_date'],
                $row['order_number'], $row['barcode'], $row['shipment_package_id'], $row['debt'], $row['credit'],
                $row['commission_amount'], $row['commission_rate'], $row['commission_invoice_serial'],
                $row['payment_date'], $row['description'],
            ]);
            $count++;
        }
        if ($own) $db->commit();
    } catch (Throwable $e) {
        if ($own && $db->inTransaction()) $db->rollBack();
        throw $e;
    }

    return ['items' => count($rows), 'stored' => $count, 'windows' => $windows];
}

/**
 * Sipariş bazında ekstre özeti.
 *  net = Sale credit − Return debt − Discount debit (+iptal) − Coupon debit (+iptal)
 * @return array<string, array{sale:float, ret:float, ret_comm:float, ret_rows:int, disc:float,
 *         coup:float, sale_rows:int, rows:int, first_date:?string, last_date:?string}>
 */
function settlement_order_totals(PDO $db, int $userId, string $marketplace, ?string $fromUtc = null, ?string $toUtc = null): array {
    $marketplace = $marketplace === 'hepsiburada' ? 'hepsiburada' : 'trendyol';
    $where = ['user_id = ?', 'marketplace = ?', "order_number <> ''"];
    $args = [$userId, $marketplace];
    if ($fromUtc !== null) { $where[] = 'transaction_date >= ?'; $args[] = $fromUtc; }
    if ($toUtc !== null) { $where[] = 'transaction_date < ?'; $args[] = $toUtc; }
    $st = $db->prepare(
        'SELECT order_number,
                COALESCE(SUM(CASE WHEN transaction_type = ? THEN credit ELSE 0 END),0) sale,
                COALESCE(SUM(CASE WHEN transaction_type = ? THEN debt ELSE 0 END),0) ret,
                COALESCE(SUM(CASE WHEN transaction_type = ? THEN commission_amount ELSE 0 END),0) ret_comm,
                COALESCE(SUM(CASE WHEN transaction_type = ? THEN 1 ELSE 0 END),0) ret_rows,
                COALESCE(SUM(CASE WHEN transaction_type = ? THEN debt ELSE 0 END),0) disc,
                COALESCE(SUM(CASE WHEN transaction_type = ? THEN credit ELSE 0 END),0) disc_cancel,
                COALESCE(SUM(CASE WHEN transaction_type = ? THEN debt ELSE 0 END),0) coup,
                COALESCE(SUM(CASE WHEN transaction_type = ? THEN credit ELSE 0 END),0) coup_cancel,
                COALESCE(SUM(CASE WHEN transaction_type = ? THEN 1 ELSE 0 END),0) sale_rows,
                COUNT(*) rows, MIN(transaction_date) first_date, MAX(transaction_date) last_date
         FROM settlement_lines
         WHERE ' . implode(' AND ', $where) . '
         GROUP BY order_number'
    );
    $st->execute(array_merge(
        ['Satış', 'İade', 'İade', 'İade', 'İndirim', 'İndirim İptal', 'Kupon', 'Kupon İptal', 'Satış'],
        $args
    ));
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[(string)$r['order_number']] = [
            'sale' => (float)$r['sale'],
            'ret' => (float)$r['ret'],
            'ret_comm' => (float)$r['ret_comm'],
            'ret_rows' => (int)$r['ret_rows'],
            'disc' => (float)$r['disc'] - (float)$r['disc_cancel'],
            'coup' => (float)$r['coup'] - (float)$r['coup_cancel'],
            'sale_rows' => (int)$r['sale_rows'],
            'rows' => (int)$r['rows'],
            'first_date' => $r['first_date'],
            'last_date' => $r['last_date'],
        ];
    }
    return $out;
}

/** Ekstre kapsama aralığı (hangi tarihler arası veri var). */
function settlements_coverage(PDO $db, int $userId, string $marketplace): array {
    $marketplace = $marketplace === 'hepsiburada' ? 'hepsiburada' : 'trendyol';
    $st = $db->prepare('SELECT COUNT(*) n, MIN(transaction_date) mn, MAX(transaction_date) mx FROM settlement_lines WHERE user_id = ? AND marketplace = ?');
    $st->execute([$userId, $marketplace]);
    $r = $st->fetch(PDO::FETCH_ASSOC) ?: ['n' => 0, 'mn' => null, 'mx' => null];
    return ['rows' => (int)$r['n'], 'from' => $r['mn'], 'to' => $r['mx']];
}
