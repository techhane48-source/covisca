<?php
declare(strict_types=1);

/*
 * covisca — Kampanya Kârlılık Analizi (Trendyol `discountDisplays` tabanlı).
 *
 * Melontik birebir (canlı veriyle doğrulandı: 20/20 kampanya, 0,00 fark):
 *  - Kaynak: sipariş paketlerindeki indirim kalemleri (`order_discounts`).
 *  - Kârı hesaplanamayan siparişler (maliyeti eksik, cost_missing=1) TAMAMEN dışlanır.
 *  - Sipariş her kampanya için bir kez sayılır; satış/maliyet/brüt/kâr siparişten gelir.
 *  - İndirim tutarı = kampanya kaleminin tutarı (sipariş düzeyinde).
 *  - Adet = iade EDİLMEYEN satır adetleri; ürün çeşidi = iade DAHİL tüm satırların ürün ID'si.
 *  - Oranlar: kâr/satış, kâr/maliyet, indirim/brüt. Sıralama kâra göre azalan.
 */

/**
 * Tek kampanyanın ürün kırılımı ("Detayları Gör").
 * @return array{name:string, rows:array, totals:array, orders:int}
 */
function campaign_detail(PDO $db, int $userId, string $from, string $to, string $name): array {
    $st = $db->prepare(
        "SELECT o.id, o.order_number, o.sale, o.cost, o.profit, o.gross_amount, o.cost_missing
         FROM orders o
         JOIN order_discounts d ON d.order_id = o.id
         WHERE o.user_id = ? AND o.marketplace = 'trendyol'
           AND o.order_date >= ? AND o.order_date < ?
           AND LOWER(o.status) NOT IN ('cancelled') AND d.name = ?"
    );
    $st->execute([$userId, $from, $to, $name]);
    $rowsAll = $st->fetchAll(PDO::FETCH_ASSOC);
    if (!$rowsAll) return ['name' => $name, 'rows' => [], 'totals' => [], 'orders' => 0];

    // Maliyeti eksik paketi olan sipariş TAMAMEN dışlanır (melontik birebir).
    $missingOrders = [];
    foreach ($rowsAll as $r) {
        if ((int)$r['cost_missing'] === 1) $missingOrders[(string)$r['order_number']] = true;
    }
    $orders = [];
    $seenOrder = [];
    foreach ($rowsAll as $r) {
        if (isset($missingOrders[(string)$r['order_number']])) continue;
        $oid = (int)$r['id'];
        if (isset($seenOrder[$oid])) continue;
        $seenOrder[$oid] = true;
        $orders[] = $r;
    }
    if (!$orders) return ['name' => $name, 'rows' => [], 'totals' => [], 'orders' => 0];

    $ids = array_map(static fn($o) => (int)$o['id'], $orders);
    $in = implode(',', array_fill(0, count($ids), '?'));
    $orderById = [];
    foreach ($orders as $o) $orderById[(int)$o['id']] = $o;

    $lst = $db->prepare(
        "SELECT order_id, barcode, product_name, product_id, quantity, returned_qty, sale_orig, cost_orig, item_profit
         FROM order_lines WHERE order_id IN ($in)"
    );
    $lst->execute($ids);
    $lines = $lst->fetchAll(PDO::FETCH_ASSOC);

    // Sipariş içindeki aktif satış (pay dağıtımı için).
    $orderSale = [];
    foreach ($lines as $l) {
        $qty = max(1, (int)$l['quantity']);
        $active = max(0, $qty - (int)($l['returned_qty'] ?? 0));
        $orderSale[(int)$l['order_id']] = ($orderSale[(int)$l['order_id']] ?? 0.0)
            + (float)($l['sale_orig'] ?? 0.0) * ($active / $qty);
    }

    // Kampanyaya ait sipariş indirimi.
    $dst = $db->prepare(
        "SELECT order_id, SUM(amount) AS disc FROM order_discounts
         WHERE order_id IN ($in) AND name = ? GROUP BY order_id"
    );
    $dst->execute(array_merge($ids, [$name]));
    $orderDisc = [];
    foreach ($dst->fetchAll(PDO::FETCH_ASSOC) as $r) $orderDisc[(int)$r['order_id']] = (float)$r['disc'];

    $byProduct = [];
    foreach ($lines as $l) {
        $qty = max(1, (int)$l['quantity']);
        $active = max(0, $qty - (int)($l['returned_qty'] ?? 0));
        if ($active <= 0) continue;
        $pid = (string)($l['product_id'] !== '' ? $l['product_id'] : $l['barcode']);
        $oid = (int)$l['order_id'];
        $sale = (float)($l['sale_orig'] ?? 0.0) * ($active / $qty);
        $cost = (float)($l['cost_orig'] ?? 0.0) * ($active / $qty);
        $base = $orderSale[$oid] ?? 0.0;
        $share = $base > 0 ? $sale / $base : 0.0;

        if (!isset($byProduct[$pid])) {
            $byProduct[$pid] = [
                'product_id' => $pid,
                'title' => (string)$l['product_name'],
                'barcode' => (string)$l['barcode'],
                'profit' => 0.0, 'sale' => 0.0, 'cost' => 0.0, 'gross' => 0.0, 'discount' => 0.0, 'qty' => 0,
            ];
        }
        $p = &$byProduct[$pid];
        $p['profit'] += (float)($l['item_profit'] ?? 0.0);
        $p['sale'] += $sale;
        $p['cost'] += $cost;
        $p['qty'] += $active;
        $p['gross'] += (float)($orderById[$oid]['gross_amount'] ?? 0.0) * $share;
        $p['discount'] += ($orderDisc[$oid] ?? 0.0) * $share;
        unset($p);
    }

    $rows = array_values($byProduct);
    usort($rows, static fn($a, $b) => $b['profit'] <=> $a['profit']);
    $tot = ['profit' => 0.0, 'sale' => 0.0, 'cost' => 0.0, 'gross' => 0.0, 'discount' => 0.0, 'qty' => 0];
    foreach ($rows as $r) {
        foreach ($tot as $k => $v) $tot[$k] = $v + (float)($r[$k] ?? 0.0);
    }
    // Toplam kârı sipariş kârıyla eşitle (melontik de sipariş kârını gösterir).
    $orderProfit = 0.0;
    foreach ($orders as $o) $orderProfit += (float)$o['profit'];
    $tot['profit'] = $orderProfit;

    return ['name' => $name, 'rows' => $rows, 'totals' => $tot, 'orders' => count($orders)];
}

/**
 * Kampanya özet tablosu.
 * @return array{rows:array, totals:array}
 */
function campaign_report(PDO $db, int $userId, string $from, string $to): array {
    $st = $db->prepare(
        "SELECT o.id, o.order_number, o.sale, o.cost, o.profit, o.gross_amount, o.cost_missing
         FROM orders o
         WHERE o.user_id = ? AND o.marketplace = 'trendyol'
           AND o.order_date >= ? AND o.order_date < ?
           AND LOWER(o.status) NOT IN ('cancelled')"
    );
    $st->execute([$userId, $from, $to]);
    $packages = $st->fetchAll(PDO::FETCH_ASSOC);
    if (!$packages) return ['rows' => [], 'totals' => []];

    // Sipariş düzeyinde birleştir: Trendyol indirim kalemleri paket düzeyinde tekrar eder,
    // melontik raporu sipariş başına bir kez sayar. Maliyeti eksik PAKET varsa siparişin TAMAMI
    // dışlanır (melontik: profit_calculated=false olan sipariş kampanya raporuna girmez).
    $orderAgg = [];
    $pkgIds = [];
    foreach ($packages as $p) {
        $num = (string)$p['order_number'];
        $pkgIds[(int)$p['id']] = $num;
        if (!isset($orderAgg[$num])) $orderAgg[$num] = ['sale' => 0.0, 'cost' => 0.0, 'profit' => 0.0, 'gross' => 0.0, 'missing' => 0];
        $orderAgg[$num]['sale'] += (float)$p['sale'];
        $orderAgg[$num]['cost'] += (float)$p['cost'];
        $orderAgg[$num]['profit'] += (float)$p['profit'];
        $orderAgg[$num]['gross'] += (float)($p['gross_amount'] ?? 0.0);
        $orderAgg[$num]['missing'] = max($orderAgg[$num]['missing'], (int)$p['cost_missing']);
    }
    foreach ($orderAgg as $num => $a) {
        if ($a['missing'] === 1) {
            unset($orderAgg[$num]);
            foreach ($pkgIds as $pid => $pnum) if ($pnum === $num) unset($pkgIds[$pid]);
        }
    }
    if (!$orderAgg) return ['rows' => [], 'totals' => []];

    $ids = array_map('intval', array_keys($pkgIds));
    $in = implode(',', array_fill(0, count($ids), '?'));

    $dst = $db->prepare("SELECT order_id, name, amount FROM order_discounts WHERE order_id IN ($in) AND name <> ''");
    $dst->execute($ids);
    $discs = $dst->fetchAll(PDO::FETCH_ASSOC);
    if (!$discs) return ['rows' => [], 'totals' => []];

    // order_number|name → indirim tutarı. Bölünmüş siparişte Trendyol aynı kampanyayı HER pakette
    // ayrı tutarla bildirir; melontik bunları TOPLAR (canlı veri: 38,09 + 44,66 = 82,75).
    $discByOrder = [];
    foreach ($discs as $d) {
        $num = $pkgIds[(int)$d['order_id']] ?? '';
        if ($num === '') continue;
        $k = $num . '|' . (string)$d['name'];
        $discByOrder[$k] ??= ['name' => (string)$d['name'], 'amount' => 0.0, 'order' => $num];
        $discByOrder[$k]['amount'] += (float)$d['amount'];
    }

    $lst = $db->prepare("SELECT order_id, product_name, product_id, barcode, quantity, returned_qty FROM order_lines WHERE order_id IN ($in)");
    $lst->execute($ids);
    $linesByOrder = [];
    foreach ($lst->fetchAll(PDO::FETCH_ASSOC) as $l) {
        $num = $pkgIds[(int)$l['order_id']] ?? '';
        if ($num === '') continue;
        $linesByOrder[$num][] = $l;
    }

    $camp = [];
    foreach ($discByOrder as $d) {
        $num = $d['order'];
        $o = $orderAgg[$num] ?? null;
        if (!$o) continue;
        $name = $d['name'];
        if (!isset($camp[$name])) {
            $camp[$name] = [
                'name' => $name, 'profit' => 0.0, 'sale' => 0.0, 'cost' => 0.0, 'gross' => 0.0,
                'discount' => 0.0, 'qty' => 0, 'orders' => 0, 'products' => [],
            ];
        }
        $c = &$camp[$name];
        $c['profit'] += $o['profit'];
        $c['sale'] += $o['sale'];
        $c['cost'] += $o['cost'];
        $c['gross'] += $o['gross'];
        $c['discount'] += $d['amount'];
        $c['orders']++;
        foreach (($linesByOrder[$num] ?? []) as $l) {
            $qty = max(1, (int)$l['quantity']);
            $c['qty'] += max(0, $qty - (int)($l['returned_qty'] ?? 0));
            // ?r?n ?e?idi: melontik ?r?n KARTI baz?nda sayar (beden/varyant ayr? say?lmaz).
            $card = preg_replace('/\\s*,\\s*[^,]*\d+\\s*[xX?]\\s*\d+[^,]*$/', '', (string)($l['product_name'] ?? ''));
            $pid = trim($card) !== '' ? mb_strtolower(trim($card)) : (string)($l['product_id'] !== '' ? $l['product_id'] : $l['barcode']);
            if ($pid !== '') $c['products'][$pid] = true;
        }
        unset($c);
    }

    $rows = [];
    foreach ($camp as $c) {
        $rows[] = [
            'name' => $c['name'],
            'profit' => $c['profit'],
            'sale' => $c['sale'],
            'cost' => $c['cost'],
            'gross' => $c['gross'],
            'discount' => $c['discount'],
            'qty' => $c['qty'],
            'orders' => $c['orders'],
            'products' => count($c['products']),
            'profit_rate_sale' => $c['sale'] > 0 ? $c['profit'] / $c['sale'] * 100 : 0.0,
            'profit_rate_cost' => $c['cost'] > 0 ? $c['profit'] / $c['cost'] * 100 : 0.0,
            'discount_rate' => $c['gross'] > 0 ? $c['discount'] / $c['gross'] * 100 : 0.0,
        ];
    }
    usort($rows, static fn($a, $b) => $b['profit'] <=> $a['profit']);

    $totals = ['profit' => 0.0, 'sale' => 0.0, 'cost' => 0.0, 'gross' => 0.0, 'discount' => 0.0, 'qty' => 0];
    foreach ($rows as $r) {
        $totals['profit'] += $r['profit'];
        $totals['sale'] += $r['sale'];
        $totals['cost'] += $r['cost'];
        $totals['gross'] += $r['gross'];
        $totals['discount'] += $r['discount'];
        $totals['qty'] += $r['qty'];
    }
    return ['rows' => $rows, 'totals' => $totals];
}
