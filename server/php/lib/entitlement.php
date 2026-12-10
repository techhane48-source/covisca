<?php
declare(strict_types=1);

/*
 * covisca — Hakediş Kontrolü (melontik'in 3 kontrolü).
 *
 *  1) Fazla Kargo Faturası      : siparişte olduğundan FAZLA "Gönderi Kargo Bedeli" kesilmiş mi?
 *  2) Eksik Satış Bedeli        : cari hesaba satış bedelinin tamamı yansımış mı?
 *  3) Eksik İade Komisyonu      : iade edilen ürünün komisyonu geri ödenmiş mi?
 *
 * Kural kaynağı: melontik ekranı + canlı Trendyol verisi (cargo invoice items + settlements).
 * Melontik'in kendi verisi bu siparişte eksik olduğu için (1787,52 ₺'lik paket onda yok)
 * uyarıyı "paket sayısı" temeline oturtuyoruz: fazla fatura = fatura adedi > paket adedi.
 */

require_once __DIR__ . '/cargo.php';
require_once __DIR__ . '/settlements.php';

/** Dönem içi sipariş numaraları + paket sayısı + satış toplamı. */
function entitlement_orders_in_period(PDO $db, int $userId, string $marketplace, string $from, string $to, array $excludeStatuses = ['cancelled', 'unsupplied']): array {
    $marketplace = $marketplace === 'hepsiburada' ? 'hepsiburada' : 'trendyol';
    $ph = implode(',', array_fill(0, count($excludeStatuses), '?'));
    $sql = "SELECT order_number, MIN(order_date) order_date, MIN(status) status,
                   COUNT(*) packages, COALESCE(SUM(sale),0) sale, COALESCE(SUM(return_count),0) returns,
                   MAX(cost_missing) cost_missing
            FROM orders
            WHERE user_id = ? AND marketplace = ? AND order_date >= ? AND order_date < ?";
    $args = [$userId, $marketplace, $from, $to];
    if ($excludeStatuses !== []) {
        $sql .= " AND LOWER(status) NOT IN ($ph)";
        $args = array_merge($args, array_map('strtolower', $excludeStatuses));
    }
    $sql .= ' GROUP BY order_number';
    $st = $db->prepare($sql);
    $st->execute($args);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[(string)$r['order_number']] = [
            'order_number' => (string)$r['order_number'],
            'order_date' => (string)$r['order_date'],
            'status' => (string)$r['status'],
            'packages' => (int)$r['packages'],
            'sale' => (float)$r['sale'],
            'returns' => (int)$r['returns'],
            'cost_missing' => (int)$r['cost_missing'],
        ];
    }
    return $out;
}

/**
 * 1) Fazla Kargo Faturası.
 * Siparişe ait "Gönderi Kargo Bedeli" fatura adedi, ekstrede görünen GERÇEK paket
 * adedinden fazlaysa uyarı (aynı parcel iki kez faturalanmışsa da uyarı).
 * Paket sayısı ekstreden (shipmentPackageId) alınır; ekstre kapsamı yoksa kontrol atlanır.
 */
function entitlement_extra_cargo(PDO $db, int $userId, string $marketplace, string $from, string $to): array {
    $marketplace = $marketplace === 'hepsiburada' ? 'hepsiburada' : 'trendyol';
    $orders = entitlement_orders_in_period($db, $userId, $marketplace, $from, $to);
    if ($orders === []) return [];

    // Gerçek paket sayısı: ekstredeki Satış + İade satırlarının shipmentPackageId'leri.
    // (İade edilen ürün ayrı bir paketle geri döner; o paketin de gönderi faturası olur.)
    $pkgSt = $db->prepare(
        "SELECT order_number, COUNT(DISTINCT shipment_package_id) pkgs
         FROM settlement_lines
         WHERE user_id = ? AND marketplace = ? AND transaction_type IN (?, ?) AND shipment_package_id IS NOT NULL
         GROUP BY order_number"
    );
    $pkgSt->execute([$userId, $marketplace, 'Satış', 'İade']);
    $pkgCount = [];
    foreach ($pkgSt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $pkgCount[(string)$r['order_number']] = (int)$r['pkgs'];
    }

    $st = $db->prepare(
        "SELECT order_number, package_type, parcel_unique_id, COUNT(*) n, COALESCE(SUM(amount),0) total,
                GROUP_CONCAT(amount, '|') amounts, MIN(desi) desi
         FROM cargo_invoice_lines
         WHERE user_id = ? AND marketplace = ?
         GROUP BY order_number, package_type, parcel_unique_id"
    );
    $st->execute([$userId, $marketplace]);

    $byOrder = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $num = (string)$r['order_number'];
        if (!isset($orders[$num])) continue;
        $byOrder[$num][] = $r;
    }

    $out = [];
    foreach ($byOrder as $num => $lines) {
        $outbound = [];
        $returnLeg = [];
        $dupParcel = false;
        $seen = [];
        foreach ($lines as $l) {
            $type = (string)$l['package_type'];
            if ($type === 'Gönderi Kargo Bedeli') {
                $parcel = (int)$l['parcel_unique_id'];
                if (isset($seen[$parcel]) || (int)$l['n'] > 1) $dupParcel = true;
                $seen[$parcel] = true;
                $outbound[] = $l;
            } elseif ($type === 'İade Kargo Bedeli') {
                $returnLeg[] = $l;
            }
        }
        if ($outbound === []) continue;

        // Ekstre kapsamı yoksa (paket bilinmiyor) yanlış pozitif üretmemek için atla.
        if (!array_key_exists($num, $pkgCount)) continue;
        $packages = (int)$pkgCount[$num];
        $count = count($outbound);
        if ($count <= max(1, $packages) && !$dupParcel) continue;

        $amounts = [];
        $total = 0.0;
        $desis = [];
        foreach ($outbound as $l) {
            $total += (float)$l['total'];
            $desis[] = (int)$l['desi'];
            foreach (explode('|', (string)$l['amounts']) as $a) {
                if ($a !== '') $amounts[] = (float)$a;
            }
        }
        // Paket sayısı kadar (en büyük) fatura "normal" kabul edilir; kalanlar fazladır.
        rsort($amounts);
        $normal = 0.0;
        $keep = max(1, $packages);
        foreach (array_slice($amounts, 0, min($keep, count($amounts))) as $a) $normal += $a;
        $extra = round($total - $normal, 2);
        if ($extra <= 0) $extra = round($total, 2);

        $retTotal = 0.0;
        foreach ($returnLeg as $l) $retTotal += (float)$l['total'];

        $out[] = [
            'order_number' => (string)$num,
            'order_date' => $orders[$num]['order_date'],
            'status' => $orders[$num]['status'],
            'packages' => max(1, $packages),
            'invoices' => $count,
            'total' => round($total, 2),
            'extra' => $extra,
            'return_cargo' => round($retTotal, 2),
            'desis' => implode(', ', $desis),
            'duplicate_parcel' => $dupParcel,
        ];
    }
    usort($out, static fn($a, $b) => $b['extra'] <=> $a['extra']);
    return $out;
}

/**
 * 2) Eksik Satış Bedeli.
 * Ekstreye yansıyan net satış (Satış − İade − İndirim − Kupon) siparişin satışından
 * düşükse uyarı. Yalnızca ekstresi BAŞLAMIŞ (en az bir Satış satırı olan) ve
 * 30 günden eski siparişler kontrol edilir (henüz ödenmemiş siparişler hariç).
 */
function entitlement_missing_sale(PDO $db, int $userId, string $marketplace, string $from, string $to, int $minAgeDays = 30, float $tolerance = 0.50): array {
    $marketplace = $marketplace === 'hepsiburada' ? 'hepsiburada' : 'trendyol';
    $orders = entitlement_orders_in_period($db, $userId, $marketplace, $from, $to, ['cancelled', 'returned', 'unsupplied']);
    if ($orders === []) return [];
    $totals = settlement_order_totals($db, $userId, $marketplace);
    $cutoff = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('-' . max(0, $minAgeDays) . ' days')->format('Y-m-d H:i:s');

    $out = [];
    foreach ($orders as $num => $o) {
        if ($o['sale'] <= 0) continue;
        if ((string)$o['order_date'] > $cutoff) continue;
        $t = $totals[$num] ?? null;
        if ($t === null || $t['sale_rows'] === 0) continue; // ekstre başlamamış
        $settled = round($t['sale'] - $t['ret'] - $t['disc'] - $t['coup'], 2);
        $diff = round($settled - $o['sale'], 2);
        if ($diff >= -$tolerance) continue;
        $out[] = [
            'order_number' => (string)$num,
            'order_date' => $o['order_date'],
            'status' => $o['status'],
            'expected' => round($o['sale'], 2),
            'settled' => $settled,
            'missing' => abs($diff),
            'sale' => round($t['sale'], 2),
            'return' => round($t['ret'], 2),
            'discount' => round($t['disc'], 2),
            'coupon' => round($t['coup'], 2),
        ];
    }
    usort($out, static fn($a, $b) => $b['missing'] <=> $a['missing']);
    return $out;
}

/**
 * 3) Eksik İade Komisyon Faturası.
 * İade kabul edilmiş ama ekstrede iade komisyonu (Return satırının commissionAmount'ı)
 * hiç yoksa uyarı. Ekstre başlamamış siparişler atlanır.
 */
function entitlement_unmatched_commission(PDO $db, int $userId, string $marketplace, string $from, string $to, int $minAgeDays = 45): array {
    $marketplace = $marketplace === 'hepsiburada' ? 'hepsiburada' : 'trendyol';
    $orders = entitlement_orders_in_period($db, $userId, $marketplace, $from, $to);
    if ($orders === []) return [];
    $totals = settlement_order_totals($db, $userId, $marketplace);
    $cutoff = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('-' . max(0, $minAgeDays) . ' days')->format('Y-m-d H:i:s');

    $out = [];
    foreach ($orders as $num => $o) {
        if ((int)$o['returns'] <= 0) continue;
        if ((string)$o['order_date'] > $cutoff) continue;
        $t = $totals[$num] ?? null;
        if ($t === null || $t['sale_rows'] === 0) continue;
        // İade satırı yok → komisyon faturası hiç kesilmemiş.
        if ($t['ret_rows'] === 0) {
            $out[] = [
                'order_number' => (string)$num,
                'order_date' => $o['order_date'],
                'status' => $o['status'],
                'returns' => (int)$o['returns'],
                'refunded_commission' => 0.0,
                'problem' => 'İade satırı yok',
            ];
            continue;
        }
        if ($t['ret_comm'] <= 0.009) {
            $out[] = [
                'order_number' => (string)$num,
                'order_date' => $o['order_date'],
                'status' => $o['status'],
                'returns' => (int)$o['returns'],
                'refunded_commission' => round($t['ret_comm'], 2),
                'problem' => 'İade komisyonu yansımadı',
            ];
        }
    }
    usort($out, static fn($a, $b) => strcmp($b['order_date'], $a['order_date']));
    return $out;
}
