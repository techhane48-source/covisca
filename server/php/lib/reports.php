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
        "SELECT l.order_id, l.barcode, l.quantity, l.sale, l.sale_orig, l.cost, l.commission_rate, l.returned_qty,
                l.net_vat AS lvat, l.stopaj AS lstop, o.order_number,
                o.sale AS osale, o.cargo, o.service_fee, o.net_kdv, o.stopaj, o.status, o.cost_missing,
                o.return_delivery_loss
         FROM order_lines l
         JOIN orders o ON o.id = l.order_id
         WHERE o.user_id = ? AND o.marketplace = ? AND o.order_date >= ? AND o.order_date < ?
           AND LOWER(o.status) NOT IN ('cancelled','unsupplied')
         ORDER BY o.order_number, l.id"
    );
    $st->execute([$userId, $marketplace, $from, $to]);
    $all = $st->fetchAll(PDO::FETCH_ASSOC);

    // Maliyeti eksik PAKETİ olan sipariş rapora TAMAMEN girmez (melontik: profit_calculated=false).
    $missingOrders = [];
    foreach ($all as $r) {
        if ((int)$r['cost_missing'] === 1) $missingOrders[(string)$r['order_number']] = true;
    }
    $rows = [];
    foreach ($all as $r) {
        if (isset($missingOrders[(string)$r['order_number']])) continue;
        $rows[] = $r;
    }

    // Bölünmüş siparişler TEK sipariş sayılır: giderler sipariş numarası düzeyinde toplanır,
    // paylaşım siparişin TOPLAM adedine (iade dahil) göre yapılır (melontik birebir).
    $lineCount = [];
    $orderQty = [];
    $orderLineVat = [];
    $orderMeta = [];
    $pkgSeen = [];
    foreach ($rows as $r) {
        $key = (string)$r['order_number'];
        $lineCount[$key] = ($lineCount[$key] ?? 0) + 1;
        $orderQty[$key] = ($orderQty[$key] ?? 0) + max(0, (int)$r['quantity']);
        $orderLineVat[$key] = ($orderLineVat[$key] ?? 0.0) + (float)$r['lvat'];
        if (!isset($orderMeta[$key])) {
            $orderMeta[$key] = ['cargo' => 0.0, 'service' => 0.0, 'net_kdv' => 0.0];
        }
        // Paket düzeyi tutarlar satır sayısınca TEKRARLANMAMALI: paket başına bir kez ekle.
        $oid = (int)$r['order_id'];
        if (!isset($pkgSeen[$oid])) {
            $pkgSeen[$oid] = true;
            $orderMeta[$key]['cargo'] += (float)$r['cargo'];
            $orderMeta[$key]['service'] += (float)$r['service_fee'];
            $orderMeta[$key]['net_kdv'] += (float)$r['net_kdv'];
        }
    }

    $agg = [];
    foreach ($rows as $r) {
        $barcode = (string)$r['barcode'];
        if ($barcode === '') continue;

        $sale = (float)$r['sale'];
        $cost = (float)$r['cost'];
        // Adet = iade EDİLMEYEN adet (melontik: total_quantity aktif adettir).
        $qty = max(0, (int)$r['quantity'] - (int)($r['returned_qty'] ?? 0));
        $commission = $sale * ((float)$r['commission_rate']) / 100.0;
        $key = (string)$r['order_number'];

        $alloc = $orderMeta[$key]['cargo'] + $orderMeta[$key]['service']
            + ($orderMeta[$key]['net_kdv'] - $orderLineVat[$key]);
        $qtyTotal = $orderQty[$key] ?? 0;
        $share = $qtyTotal > 0 ? max(0, (int)$r['quantity']) / $qtyTotal : (1.0 / max(1, $lineCount[$key] ?? 1));

        if (!isset($agg[$barcode])) {
            $agg[$barcode] = [
                'barcode' => $barcode, 'sale' => 0.0, 'qty' => 0, 'cost' => 0.0, 'profit' => 0.0,
                'return_sale' => 0.0, 'return_qty' => 0, 'return_cargo' => 0.0,
            ];
        }

        $profit = $sale - $cost - $commission - (float)$r['lvat'] - (float)$r['lstop'] - $alloc * $share;
        $agg[$barcode]['sale'] += $sale;
        $agg[$barcode]['qty'] += $qty;
        $agg[$barcode]['cost'] += $cost;
        $agg[$barcode]['profit'] += $profit;

        // İade bilgisi (iade edilen adet + iade tutarı + iade kargo zararı payı)
        $retQty = (int)($r['returned_qty'] ?? 0);
        if ($retQty > 0) {
            $fullQty = max(1, (int)$r['quantity']);
            $saleOrig = $r['sale_orig'] !== null ? (float)$r['sale_orig'] : (float)$r['sale'];
            $agg[$barcode]['return_qty'] += $retQty;
            $agg[$barcode]['return_sale'] += $saleOrig * ($retQty / $fullQty);
            $agg[$barcode]['return_cargo'] += (float)$r['return_delivery_loss'] * $share;
        }
    }

    if (!$agg) return [];

    // Ürün adı/kategori
    $barcodes = array_keys($agg);
    $info = [];
    foreach (array_chunk($barcodes, 400) as $chunk) {
        $in = implode(',', array_fill(0, count($chunk), '?'));
        $st = $db->prepare("SELECT barcode, name, category, product_id FROM products WHERE user_id = ? AND marketplace = ? AND barcode IN ($in)");
        $st->execute(array_merge([$userId, $marketplace], $chunk));
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $p) $info[(string)$p['barcode']] = $p;
    }

    $out = [];
    foreach ($agg as $barcode => $a) {
        $out[] = [
            'barcode' => $barcode,
            'product_id' => (string)($info[$barcode]['product_id'] ?? ''),
            'name' => (string)($info[$barcode]['name'] ?? ''),
            'category' => (string)($info[$barcode]['category'] ?? ''),
            'sale' => $a['sale'], 'qty' => $a['qty'], 'cost' => $a['cost'], 'profit' => $a['profit'],
            'return_sale' => $a['return_sale'], 'return_qty' => $a['return_qty'], 'return_cargo' => $a['return_cargo'],
        ];
    }
    usort($out, static fn($x, $y) => $y['profit'] <=> $x['profit']);
    return $out;
}

/** Aynı ürün kimliğine ait barkodları rapordaki ürün kartında toplar. */
function report_group_products(array $rows): array {
    $groups = [];
    foreach ($rows as $r) {
        $pid = report_product_group_key($r);
        if (!isset($groups[$pid])) {
            $title = (string)$r['name'];
            // Kart başlığından beden/ölçü eki temizlenir ("… , 150 x 250").
            $title = (string)preg_replace('/\s*,\s*\d+\s*x\s*\d+.*$/u', '', $title);
            $groups[$pid] = ['pid' => $pid, 'title' => $title, 'category' => $r['category'],
                'sale' => 0.0, 'qty' => 0, 'cost' => 0.0, 'profit' => 0.0, 'return_cargo' => 0.0, 'items' => []];
        }
        $g = &$groups[$pid];
        $g['sale'] += (float)$r['sale'];
        $g['qty'] += (int)$r['qty'];
        $g['cost'] += (float)$r['cost'];
        $g['profit'] += (float)$r['profit'];
        $g['return_cargo'] += (float)$r['return_cargo'];
        $g['items'][] = $r;
        unset($g);
    }
    $groups = array_values($groups);
    usort($groups, static fn($a, $b) => $b['profit'] <=> $a['profit']);
    return $groups;
}

/** Katalog eşleşmesi bulunmayan ürünler için barkodla kararlı bir kart kimliği sağlar. */
function report_product_group_key(array $row): string {
    return $row['product_id'] !== '' ? $row['product_id'] : 'bc:' . $row['barcode'];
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

/**
 * İade zarar analizi — iade edilen satırlar (maliyeti eksik siparişler DAHİL; melontik birebir).
 * @return array{rows:array, summary:array}
 */
function report_return_analysis(PDO $db, int $userId, string $marketplace, string $from, string $to): array {
    $marketplace = $marketplace === 'hepsiburada' ? 'hepsiburada' : 'trendyol';

    // Toplam satış: penceredeki TÜM siparişler (maliyeti eksik olanlar dahil, iptal hariç).
    $st = $db->prepare("SELECT COALESCE(SUM(sale),0) s FROM orders
        WHERE user_id = ? AND marketplace = ? AND order_date >= ? AND order_date < ? AND LOWER(status) <> 'cancelled'");
    $st->execute([$userId, $marketplace, $from, $to]);
    $totalSale = (float)$st->fetchColumn();

    $st = $db->prepare(
        "SELECT l.order_id, l.barcode, l.quantity, l.sale_orig, l.sale, l.returned_qty,
                o.order_number, o.cargo, o.return_delivery_loss
         FROM order_lines l JOIN orders o ON o.id = l.order_id
         WHERE o.user_id = ? AND o.marketplace = ? AND o.order_date >= ? AND o.order_date < ?
           AND LOWER(o.status) <> 'cancelled' AND l.returned_qty > 0
         ORDER BY o.order_number, l.id"
    );
    $st->execute([$userId, $marketplace, $from, $to]);
    $lines = $st->fetchAll(PDO::FETCH_ASSOC);

    // İade kargo zararı, siparişin toplam adedine göre satırlara paylaştırılır.
    $ordQty = [];
    $ordSeen = [];
    foreach ($lines as $l) {
        $key = (string)$l['order_number'];
        $ordQty[$key] = ($ordQty[$key] ?? 0) + max(0, (int)$l['quantity']);
    }
    // Not: payda, siparişin iade edilmeyen satırlarını da kapsamalı → tüm satırları ayrıca topla.
    $st2 = $db->prepare(
        "SELECT o.order_number, SUM(l.quantity) q FROM order_lines l JOIN orders o ON o.id = l.order_id
         WHERE o.user_id = ? AND o.marketplace = ? AND o.order_date >= ? AND o.order_date < ?
           AND LOWER(o.status) <> 'cancelled'
         GROUP BY o.order_number"
    );
    $st2->execute([$userId, $marketplace, $from, $to]);
    $fullQty = [];
    foreach ($st2->fetchAll(PDO::FETCH_ASSOC) as $r) $fullQty[(string)$r['order_number']] = max(1, (int)$r['q']);

    $byProduct = [];
    foreach ($lines as $l) {
        $bc = (string)$l['barcode'];
        if ($bc === '') continue;
        $key = (string)$l['order_number'];
        $qty = max(1, (int)$l['quantity']);
        $ret = (int)$l['returned_qty'];
        $saleOrig = $l['sale_orig'] !== null ? (float)$l['sale_orig'] : (float)$l['sale'];
        $share = $qty / ($fullQty[$key] ?? $qty);

        if (!isset($byProduct[$bc])) {
            $byProduct[$bc] = ['barcode' => $bc, 'name' => '', 'category' => '',
                'return_sale' => 0.0, 'return_qty' => 0, 'return_cargo' => 0.0];
        }
        $byProduct[$bc]['return_sale'] += $saleOrig * ($ret / $qty);
        $byProduct[$bc]['return_qty'] += $ret;
        $byProduct[$bc]['return_cargo'] += (float)$l['return_delivery_loss'] * $share;
    }

    // Ürün adı/kategori
    if ($byProduct) {
        foreach (array_chunk(array_keys($byProduct), 400) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            $q = $db->prepare("SELECT barcode, name, category FROM products WHERE user_id = ? AND marketplace = ? AND barcode IN ($in)");
            $q->execute(array_merge([$userId, $marketplace], $chunk));
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $p) {
                $bc = (string)$p['barcode'];
                $byProduct[$bc]['name'] = (string)$p['name'];
                $byProduct[$bc]['category'] = (string)$p['category'];
            }
        }
    }

    $rows = array_values($byProduct);
    usort($rows, static fn($a, $b) => $b['return_cargo'] <=> $a['return_cargo']);

    $sumSale = 0.0;
    $sumQty = 0;
    foreach ($rows as $r) {
        $sumSale += (float)$r['return_sale'];
        $sumQty += (int)$r['return_qty'];
    }

    // İade kargo zararı TOPLAMI sipariş düzeyinden alınır (melontik birebir: siparişin iade kargo
    // bedeli = toplam kargosu). Satır payları yuvarlama nedeniyle toplamı tutturamayabilir.
    $st = $db->prepare("SELECT COALESCE(SUM(return_delivery_loss),0) s FROM orders
        WHERE user_id = ? AND marketplace = ? AND order_date >= ? AND order_date < ? AND LOWER(status) <> 'cancelled'");
    $st->execute([$userId, $marketplace, $from, $to]);
    $sumCargo = (float)$st->fetchColumn();

    return [
        'rows' => $rows,
        'summary' => [
            'return_sale' => $sumSale,
            'return_qty' => $sumQty,
            'return_cargo' => $sumCargo,
            'total_sale' => $totalSale,
            'ratio' => $totalSale > 0 ? $sumCargo / $totalSale * 100 : 0.0,
        ],
    ];
}
