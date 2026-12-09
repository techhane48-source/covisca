<?php
declare(strict_types=1);

/*
 * covisca — dönem raporları (ürün / kategori / iade) için ortak veri katmanı.
 * Sipariş satırlarını okur; sipariş düzeyindeki giderleri (kargo, hizmet, net KDV, stopaj)
 * satır cirosuna göre paylaştırır. Böylece ürün bazında kâr, sipariş kârıyla tutarlı olur.
 */

require_once __DIR__ . '/db.php';

/**
 * Dönem satır verisi + ürün bilgisi.
 * @return array<int, array{barcode:string, name:string, category:string, sale:float, qty:int,
 *                          cost:float, profit:float, return_sale:float, return_qty:int, return_cargo:float}>
 */
function report_product_rows(PDO $db, int $userId, string $marketplace, string $from, string $to): array {
    $marketplace = $marketplace === 'hepsiburada' ? 'hepsiburada' : 'trendyol';

    $st = $db->prepare(
        "SELECT l.order_id, l.barcode, l.quantity, l.sale, l.cost, l.commission_rate,
                o.sale AS osale, o.cargo, o.service_fee, o.net_kdv, o.stopaj, o.status
         FROM order_lines l
         JOIN orders o ON o.id = l.order_id
         WHERE o.user_id = ? AND o.marketplace = ? AND o.order_date >= ? AND o.order_date < ?
           AND LOWER(o.status) NOT IN ('cancelled','unsupplied') AND o.cost_missing = 0
         ORDER BY l.order_id, l.id"
    );
    $st->execute([$userId, $marketplace, $from, $to]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);

    // Sipariş başına satır sayısı (ciro 0 ise eşit paylaşım için) ve satır cirosu toplamı
    $lineCount = [];
    $lineSaleSum = [];
    foreach ($rows as $r) {
        $oid = (int)$r['order_id'];
        $lineCount[$oid] = ($lineCount[$oid] ?? 0) + 1;
        $lineSaleSum[$oid] = ($lineSaleSum[$oid] ?? 0.0) + (float)$r['sale'];
    }

    $agg = [];
    foreach ($rows as $r) {
        $barcode = (string)$r['barcode'];
        if ($barcode === '') continue;

        $osale = (float)$r['osale'];
        $sale = (float)$r['sale'];
        $qty = max(1, (int)$r['quantity']);
        $cost = (float)$r['cost'];
        $commission = $sale * ((float)$r['commission_rate']) / 100.0;
        $orderCosts = (float)$r['cargo'] + (float)$r['service_fee'] + (float)$r['net_kdv'] + (float)$r['stopaj'];
        $oid = (int)$r['order_id'];
        // Sipariş düzeyi giderler, satır cirosu toplamına göre paylaştırılır (toplam = sipariş kârı).
        $base = $lineSaleSum[$oid] ?? 0.0;
        if ($base > 0) {
            $share = $sale / $base;
        } elseif ($osale > 0) {
            $share = $sale / $osale;
        } else {
            $share = 1.0 / max(1, $lineCount[$oid] ?? 1);
        }

        $isReturn = strtolower((string)$r['status']) === 'returned';

        if (!isset($agg[$barcode])) {
            $agg[$barcode] = [
                'barcode' => $barcode, 'sale' => 0.0, 'qty' => 0, 'cost' => 0.0, 'profit' => 0.0,
                'return_sale' => 0.0, 'return_qty' => 0, 'return_cargo' => 0.0,
            ];
        }
        if ($isReturn) {
            $agg[$barcode]['return_sale'] += $sale;
            $agg[$barcode]['return_qty'] += $qty;
            $agg[$barcode]['return_cargo'] += (float)$r['cargo'] * $share;
            continue;
        }

        $profit = $sale - $cost - $commission - $orderCosts * $share;
        $agg[$barcode]['sale'] += $sale;
        $agg[$barcode]['qty'] += $qty;
        $agg[$barcode]['cost'] += $cost;
        $agg[$barcode]['profit'] += $profit;
    }

    if (!$agg) return [];

    // Ürün adı/kategori
    $barcodes = array_keys($agg);
    $info = [];
    foreach (array_chunk($barcodes, 400) as $chunk) {
        $in = implode(',', array_fill(0, count($chunk), '?'));
        $st = $db->prepare("SELECT barcode, name, category FROM products WHERE user_id = ? AND marketplace = ? AND barcode IN ($in)");
        $st->execute(array_merge([$userId, $marketplace], $chunk));
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $p) $info[(string)$p['barcode']] = $p;
    }

    $out = [];
    foreach ($agg as $barcode => $a) {
        $out[] = [
            'barcode' => $barcode,
            'name' => (string)($info[$barcode]['name'] ?? ''),
            'category' => (string)($info[$barcode]['category'] ?? ''),
            'sale' => $a['sale'], 'qty' => $a['qty'], 'cost' => $a['cost'], 'profit' => $a['profit'],
            'return_sale' => $a['return_sale'], 'return_qty' => $a['return_qty'], 'return_cargo' => $a['return_cargo'],
        ];
    }
    usort($out, static fn($x, $y) => $y['profit'] <=> $x['profit']);
    return $out;
}

/** Ürün satırlarını kategori bazında toplar. */
function report_category_rows(array $productRows): array {
    $agg = [];
    foreach ($productRows as $r) {
        $cat = $r['category'] !== '' ? $r['category'] : 'Kategorisiz';
        if (!isset($agg[$cat])) {
            $agg[$cat] = ['category' => $cat, 'sale' => 0.0, 'qty' => 0, 'cost' => 0.0, 'profit' => 0.0, 'return_cargo' => 0.0];
        }
        $agg[$cat]['sale'] += $r['sale'];
        $agg[$cat]['qty'] += $r['qty'];
        $agg[$cat]['cost'] += $r['cost'];
        $agg[$cat]['profit'] += $r['profit'];
        $agg[$cat]['return_cargo'] += $r['return_cargo'];
    }
    $out = array_values($agg);
    usort($out, static fn($x, $y) => $y['profit'] <=> $x['profit']);
    return $out;
}

/**
 * İade özeti: iade tutarı/adet/kargo zararı + toplam satış.
 * @return array{return_sale:float, return_qty:int, return_cargo:float, total_sale:float, ratio:float}
 */
function report_return_summary(array $productRows): array {
    $returnSale = 0.0;
    $returnQty = 0;
    $returnCargo = 0.0;
    $totalSale = 0.0;
    foreach ($productRows as $r) {
        $returnSale += $r['return_sale'];
        $returnQty += $r['return_qty'];
        $returnCargo += $r['return_cargo'];
        $totalSale += $r['sale'] + $r['return_sale'];
    }
    return [
        'return_sale' => $returnSale,
        'return_qty' => $returnQty,
        'return_cargo' => $returnCargo,
        'total_sale' => $totalSale,
        'ratio' => $totalSale > 0 ? $returnCargo / $totalSale * 100 : 0.0,
    ];
}
