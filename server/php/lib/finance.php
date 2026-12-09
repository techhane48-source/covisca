<?php
declare(strict_types=1);

/*
 * covisca — finansal defter (Trendyol CHE / otherfinancials → DeductionInvoices).
 *
 * Amaç: "gerçek net kâr". Sipariş bazında hesaplanan komisyon/kargo/hizmet/stopaj/KDV'ye
 * EK OLARAK dönem bazında düşülen kalemler:
 *   - Reklam Bedeli            → ads
 *   - Termin Gecikme / Eksik / Yanlış / Kusurlu Ürün faturaları → penalty (melontik "Ceza")
 *   - Diğer (ör. Fatura Kontör, bilinmeyen tipler) → other
 *
 * Zaten sipariş bazında düşülen tipler (Kargo Fatura, Komisyon Faturası, Platform Hizmet Bedeli)
 * burada bucket=null olarak SAKLANIR ama dönem kârından TEKRAR düşülmez (çift sayım olmasın).
 *
 * Dönem filtresi transactionDate (yerel saat, gmdate ile saklanır) üzerinden YAPILIR.
 * Trendyol API'sinin startDate/endDate filtresi gevşek (bir gün öncesini de getirebiliyor),
 * bu yüzden dönem seçimi her zaman DB'deki transaction_date ile yapılır.
 */

require_once __DIR__ . '/trendyol.php';

/** İşlem tipini dönem kârı kovasına çevirir. null = sipariş kârında zaten var (tekrar düşme). */
function finance_bucket(string $transactionType): ?string {
    $t = trim($transactionType);
    if ($t === 'Reklam Bedeli') return 'ads';
    if (in_array($t, [
        'Termin Gecikme Bedeli', 'Eksik Ürün Faturası', 'Yanlış Ürün Faturası', 'Kusurlu Ürün Faturası',
    ], true)) return 'penalty';
    if (in_array($t, [
        'Kargo Fatura', 'Komisyon Faturası', 'Platform Hizmet Bedeli', 'E-ticaret Stopajı',
    ], true)) return null; // sipariş bazında zaten düşülüyor
    return 'other';
}

/**
 * otherfinancials JSON → normalize finans satırları.
 * @return array{0..n: array{source_id:string, transaction_date:?string, transaction_type:string, bucket:?string,
 *         description:string, debt:float, credit:float, payment_date:?string}}
 */
function map_finance_items(array $json): array {
    $out = [];
    foreach (($json['content'] ?? []) as $it) {
        $ms = (int)($it['transactionDate'] ?? 0);
        $td = $ms > 0 ? gmdate('Y-m-d H:i:s', intdiv($ms, 1000)) : null;
        $pms = (int)($it['paymentDate'] ?? 0);
        $pd = $pms > 0 ? gmdate('Y-m-d H:i:s', intdiv($pms, 1000)) : null;
        $type = (string)($it['transactionType'] ?? '');
        $out[] = [
            'source_id' => (string)($it['id'] ?? ''),
            'transaction_date' => $td,
            'transaction_type' => $type,
            'bucket' => finance_bucket($type),
            'description' => (string)($it['description'] ?? ''),
            'debt' => (float)($it['debt'] ?? 0),
            'credit' => (float)($it['credit'] ?? 0),
            'payment_date' => $pd,
        ];
    }
    return $out;
}

/**
 * Finans defterini çeker (son 120 gün, 15 günlük pencereler) ve upsert eder.
 * @param array{seller_id:string, api_key:string, api_secret:string} $creds
 * @return array{items:int, stored:int}
 */
function sync_finance_items(PDO $db, int $userId, string $marketplace, array $creds, ?callable $get = null): array {
    $marketplace = $marketplace === 'hepsiburada' ? 'hepsiburada' : 'trendyol';
    $sellerId = $creds['seller_id'];
    $apiKey = $creds['api_key'];
    $apiSecret = $creds['api_secret'];
    $base = TRENDYOL_FINANCE_CHE_BASE;

    $getFn = $get ?? function (string $base, string $sid, string $key, string $sec, string $path, array $query): array {
        return trendyol_get($base, $sid, $key, $sec, $path, $query);
    };

    $rows = [];
    $now = time();
    for ($i = 0; $i < 8; $i++) {
        $end = ($now - $i * 15 * 86400) * 1000;
        $start = ($now - ($i + 1) * 15 * 86400) * 1000;
        $page = 0;
        while (true) {
            $r = $getFn($base, $sellerId, $apiKey, $apiSecret, trendyol_otherfinancials_path($sellerId), [
                'transactionType' => 'DeductionInvoices', 'startDate' => $start, 'endDate' => $end,
                'page' => $page, 'size' => 500,
            ]);
            if (!$r['ok']) break;
            $chunk = map_finance_items($r['body']);
            foreach ($chunk as $row) {
                if ($row['source_id'] !== '') $rows[$row['source_id']] = $row;
            }
            $totalPages = (int)($r['body']['totalPages'] ?? 1);
            $page++;
            if (!$chunk || $page >= $totalPages || $page > 100) break;
        }
    }

    $up = $db->prepare(
        "INSERT INTO finance_items (user_id, marketplace, source_id, transaction_date, transaction_type, bucket, description, debt, credit, payment_date)
         VALUES (?,?,?,?,?,?,?,?,?,?)
         ON CONFLICT(user_id, marketplace, source_id) DO UPDATE SET
             transaction_date = excluded.transaction_date,
             transaction_type = excluded.transaction_type,
             bucket = excluded.bucket,
             description = excluded.description,
             debt = excluded.debt,
             credit = excluded.credit,
             payment_date = excluded.payment_date"
    );
    $count = 0;
    $own = !$db->inTransaction();
    if ($own) $db->beginTransaction();
    try {
        foreach ($rows as $row) {
            $up->execute([
                $userId, $marketplace, $row['source_id'], $row['transaction_date'], $row['transaction_type'],
                $row['bucket'], $row['description'], $row['debt'], $row['credit'], $row['payment_date'],
            ]);
            $count++;
        }
        if ($own) $db->commit();
    } catch (Throwable $e) {
        if ($own && $db->inTransaction()) $db->rollBack();
        throw $e;
    }

    return ['items' => count($rows), 'stored' => $count];
}

/** Rapor dönemi İstanbul saatidir; finance_items.transaction_date UTC saklanır. */
function finance_utc_bounds(string $from, string $to): array {
    $tz = new DateTimeZone('Europe/Istanbul');
    $utc = new DateTimeZone('UTC');
    try {
        $f = new DateTimeImmutable($from, $tz);
        $t = new DateTimeImmutable($to, $tz);
    } catch (Throwable $e) {
        return [$from, $to];
    }
    return [$f->setTimezone($utc)->format('Y-m-d H:i:s'), $t->setTimezone($utc)->format('Y-m-d H:i:s')];
}

/**
 * Dönem finans özeti (reklam/ceza/diğer). Dönem: [from, to) — 'Y-m-d H:i:s' (İstanbul).
 * finance_items.transaction_date UTC saklanır; sınırlar UTC'ye çevrilir.
 * @return array{ads:float, penalty:float, other:float, extra:float, credits:float, by_type:array}
 */
function finance_period_summary(PDO $db, int $userId, string $marketplace, string $from, string $to): array {
    $marketplace = $marketplace === 'hepsiburada' ? 'hepsiburada' : 'trendyol';
    [$fromUtc, $toUtc] = finance_utc_bounds($from, $to);
    $st = $db->prepare(
        "SELECT bucket, COALESCE(SUM(debt),0) d, COALESCE(SUM(credit),0) c, COUNT(*) n
         FROM finance_items
         WHERE user_id = ? AND marketplace = ? AND transaction_date >= ? AND transaction_date < ?
           AND bucket IS NOT NULL
         GROUP BY bucket"
    );
    $st->execute([$userId, $marketplace, $fromUtc, $toUtc]);
    $sum = ['ads' => 0.0, 'penalty' => 0.0, 'other' => 0.0];
    $credits = 0.0;
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $b = (string)$r['bucket'];
        if (isset($sum[$b])) $sum[$b] += (float)$r['d'];
        $credits += (float)$r['c'];
    }
    $sum['extra'] = $sum['ads'] + $sum['penalty'] + $sum['other'];
    $sum['credits'] = $credits;
    return $sum;
}

/**
 * Dönem gerçek net kârı: sipariş neti − (reklam + ceza + diğer).
 * @return array{orders:array, ads:float, penalty:float, other:float, extra:float,
 *               real_profit:float, real_margin:float, commission_estimated:int}
 */
function period_profit_summary(PDO $db, int $userId, string $marketplace, string $from, string $to): array {
    $marketplace = $marketplace === 'hepsiburada' ? 'hepsiburada' : 'trendyol';
    $st = $db->prepare(
        "SELECT COUNT(*) c, COALESCE(SUM(sale),0) sale, COALESCE(SUM(cost),0) cost,
                COALESCE(SUM(extra_expense),0) extra_expense,
                COALESCE(SUM(commission),0) commission, COALESCE(SUM(cargo),0) cargo,
                COALESCE(SUM(service_fee),0) service_fee, COALESCE(SUM(net_kdv),0) net_kdv,
                COALESCE(SUM(stopaj),0) stopaj, COALESCE(SUM(profit),0) profit,
                COALESCE(SUM(commission_estimated),0) estimated
         FROM orders
         WHERE user_id = ? AND marketplace = ? AND order_date >= ? AND order_date < ?
           AND LOWER(status) NOT IN ('cancelled','returned','unsupplied')
           AND cost_missing = 0"
    );
    $st->execute([$userId, $marketplace, $from, $to]);
    $o = $st->fetch(PDO::FETCH_ASSOC);
    $orders = [
        'count' => (int)$o['c'],
        'sale' => (float)$o['sale'],
        'cost' => (float)$o['cost'],
        'extra_expense' => (float)$o['extra_expense'],
        'commission' => (float)$o['commission'],
        'cargo' => (float)$o['cargo'],
        'service_fee' => (float)$o['service_fee'],
        'net_kdv' => (float)$o['net_kdv'],
        'stopaj' => (float)$o['stopaj'],
        'profit' => (float)$o['profit'],
    ];

    $fin = finance_period_summary($db, $userId, $marketplace, $from, $to);
    $real = $orders['profit'] - $fin['extra'];

    // Tüm siparişler (maliyeti eksik olanlar dahil) — ciro için
    $st = $db->prepare(
        "SELECT COUNT(*) c, COALESCE(SUM(sale),0) sale
         FROM orders
         WHERE user_id = ? AND marketplace = ? AND order_date >= ? AND order_date < ?
           AND LOWER(status) NOT IN ('cancelled','returned','unsupplied')"
    );
    $st->execute([$userId, $marketplace, $from, $to]);
    $all = $st->fetch(PDO::FETCH_ASSOC);

    return [
        'orders' => $orders,
        'count_all' => (int)$all['c'],
        'sale_all' => (float)$all['sale'],
        'sale_costed' => $orders['sale'],
        'missing_cost_count' => max(0, (int)$all['c'] - $orders['count']),
        'ads' => $fin['ads'],
        'penalty' => $fin['penalty'],
        'other' => $fin['other'],
        'extra' => $fin['extra'],
        'real_profit' => $real,
        'real_margin' => $orders['sale'] > 0 ? $real / $orders['sale'] * 100 : 0.0,
        'commission_estimated' => (int)$o['estimated'],
    ];
}
