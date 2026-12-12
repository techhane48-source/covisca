<?php
declare(strict_types=1);

require_once __DIR__ . '/order.php';

/*
 * covisca — senkron (deterministik çekirdek).
 * Pazaryeri JSON'u -> normalize satır -> veritabanı upsert. Bu adım canlı API olmadan
 * test edilebilir (sahte satırlarla). JSON alan adı eşlemesi (fetch/normalize) ayrı katmanda
 * ve canlı yanıtla doğrulanır.
 */

/** PDO kullanıyorsa covisca_db(), yoksa covisca_migrate edilmiş herhangi bir PDO. */

/** sync edilebilir normalize ürün satırı. */
function sync_normalize_product(array $raw, string $marketplace): array {
    $barcode = trim((string)($raw['barcode'] ?? $raw['merchantSku'] ?? ''));
    return [
        'barcode' => $barcode,
        'name' => trim((string)($raw['name'] ?? $raw['title'] ?? '')),
        'category' => trim((string)($raw['category'] ?? '')),
        'price' => isset($raw['price']) ? (float)$raw['price'] : null,
        'cargo' => isset($raw['cargo']) ? (float)$raw['cargo'] : null,
        'desi' => isset($raw['desi']) ? (float)$raw['desi'] : null,
        'commission_rate' => isset($raw['commission_rate']) ? (float)$raw['commission_rate'] : null,
    ];
}

/**
 * Normalize ürün satırlarını veritabanına yazar (yeni ekle, var olanı güncelle).
 * Dönen: { upserted:int, skipped:int } — barkod boş olan satırlar atlanır.
 */
function sync_upsert_products(PDO $db, int $userId, string $marketplace, array $rows): array {
    $marketplace = $marketplace === 'hepsiburada' ? 'hepsiburada' : 'trendyol';
    $upserted = 0;
    $skipped = 0;

    $stmt = $db->prepare(
        "INSERT INTO products (user_id, marketplace, barcode, name, category, price, cargo, desi, commission_rate, updated_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, datetime('now'))
         ON CONFLICT(user_id, marketplace, barcode) DO UPDATE SET
             name = excluded.name,
             category = excluded.category,
             price = excluded.price,
             cargo = excluded.cargo,
             desi = excluded.desi,
             commission_rate = excluded.commission_rate,
             updated_at = datetime('now')"
    );

    foreach ($rows as $row) {
        $p = sync_normalize_product($row, $marketplace);
        if ($p['barcode'] === '') {
            $skipped++;
            continue;
        }
        $stmt->execute([
            $userId,
            $marketplace,
            $p['barcode'],
            $p['name'],
            $p['category'],
            $p['price'],
            $p['cargo'],
            $p['desi'],
            $p['commission_rate'],
        ]);
        $upserted++;
    }

    return ['upserted' => $upserted, 'skipped' => $skipped];
}

/**
 * Siparişin iade haritası: "order|barcode" ve "order|line_id" → iade edilen adet.
 * Kaynak: order_returns (Trendyol claims senkronundan gelir).
 * @return array{byBarcode:array<string,int>, byLine:array<string,int>}
 */
function returns_map(PDO $db, int $userId, string $marketplace): array {
    $st = $db->prepare('SELECT order_number, barcode, line_id, quantity FROM order_returns WHERE user_id = ? AND marketplace = ?');
    $st->execute([$userId, $marketplace]);
    $byBarcode = [];
    $byLine = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $qty = (int)$r['quantity'];
        if ($qty <= 0) continue;
        $num = (string)$r['order_number'];
        $bc = (string)$r['barcode'];
        $lid = (string)$r['line_id'];
        if ($bc !== '') $byBarcode[$num . '|' . $bc] = ($byBarcode[$num . '|' . $bc] ?? 0) + $qty;
        if ($lid !== '') $byLine[$num . '|' . $lid] = ($byLine[$num . '|' . $lid] ?? 0) + $qty;
    }
    return ['byBarcode' => $byBarcode, 'byLine' => $byLine];
}

/** Bir sipariş satırının iade edilen adedini bulur (önce line_id, sonra barkod). */
function returns_lookup(array $returns, string $orderNumber, string $barcode, string $lineId): int {
    if ($lineId !== '' && isset($returns['byLine'][$orderNumber . '|' . $lineId])) {
        return (int)$returns['byLine'][$orderNumber . '|' . $lineId];
    }
    if ($barcode !== '' && isset($returns['byBarcode'][$orderNumber . '|' . $barcode])) {
        return (int)$returns['byBarcode'][$orderNumber . '|' . $barcode];
    }
    return 0;
}

/**
 * İade (Trendyol claims) satırlarını saklar. Aynı satır tekrar gelirse adet güncellenir.
 * $rows: [{order_number, barcode, line_id, quantity, claim_date}]
 * @return array{stored:int}
 */
function sync_store_returns(PDO $db, int $userId, string $marketplace, array $rows): array {
    $marketplace = $marketplace === 'hepsiburada' ? 'hepsiburada' : 'trendyol';
    $st = $db->prepare(
        "INSERT INTO order_returns (user_id, marketplace, order_number, barcode, line_id, quantity, claim_date, updated_at)
         VALUES (?,?,?,?,?,?,?,datetime('now'))
         ON CONFLICT(user_id, marketplace, order_number, line_id, barcode) DO UPDATE SET
             quantity = excluded.quantity,
             claim_date = excluded.claim_date,
             updated_at = datetime('now')"
    );
    $n = 0;
    $del = $db->prepare('DELETE FROM order_returns WHERE user_id = ? AND marketplace = ? AND order_number = ? AND line_id = ? AND barcode = ?');
    $own = !$db->inTransaction();
    if ($own) $db->beginTransaction();
    try {
        foreach ($rows as $r) {
            $qty = (int)($r['quantity'] ?? 0);
            $orderNumber = (string)($r['order_number'] ?? '');
            $barcode = (string)($r['barcode'] ?? '');
            $lineId = (string)($r['line_id'] ?? '');
            if ($orderNumber === '') continue;
            if ($qty <= 0) {
                // Claim iptal edilmiş olabilir → eski iade kaydını temizle.
                $del->execute([$userId, $marketplace, $orderNumber, $lineId, $barcode]);
                continue;
            }
            $st->execute([
                $userId, $marketplace,
                $orderNumber,
                $barcode,
                $lineId,
                $qty,
                isset($r['claim_date']) ? (string)$r['claim_date'] : null,
            ]);
            $n++;
        }
        if ($own) $db->commit();
    } catch (Throwable $e) {
        if ($own && $db->inTransaction()) $db->rollBack();
        throw $e;
    }
    return ['stored' => $n];
}

/**
 * Normalize siparişleri hesaba katıp saklar (sipariş + satırlar + net kâr).
 * $orders: [ { order_number, package_id?, status?, order_date?, lines: [ { barcode, product_name,
 *            quantity, price, sale, cost, cargo, commission_rate, vat_rate, cost_vat_rate? } ] } ]
 * $opts: { sameDay?, microExport? }
 * @return array{stored:int}
 */
function sync_store_orders(PDO $db, int $userId, string $marketplace, array $orders, array $opts = []): array {
    $marketplace = $marketplace === 'hepsiburada' ? 'hepsiburada' : 'trendyol';
    $stored = 0;

    $returns = returns_map($db, $userId, $marketplace);
    $stopajEnabled = !array_key_exists('stopaj', $opts) || !empty($opts['stopaj']);

    $find = $db->prepare('SELECT id, cargo, cargo_base, cargo_source, return_delivery_loss FROM orders WHERE user_id = ? AND marketplace = ? AND order_number = ? AND package_id = ?');
    $update = $db->prepare(
        'UPDATE orders SET status = ?, sale = ?, cost = ?, extra_expense = ?, commission = ?, cargo = ?, cargo_base = ?, cargo_source = ?,
         desi = ?, cargo_provider = ?, commission_estimated = ?, cost_missing = ?,
         service_fee = ?, net_kdv = ?, stopaj = ?, profit = ?, margin = ?, ratio = ?, order_date = ?,
         gross_amount = ?, discount = ?, return_count = ?, return_delivery_loss = ? WHERE id = ?'
    );
    $insert = $db->prepare(
        'INSERT INTO orders (user_id, marketplace, order_number, package_id, status, sale, cost, extra_expense, commission, cargo,
         cargo_base, cargo_source, desi, cargo_provider, commission_estimated, cost_missing, service_fee, net_kdv, stopaj, profit, margin, ratio, order_date,
         gross_amount, discount, return_count, return_delivery_loss)
         VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
    );
    $delLines = $db->prepare('DELETE FROM order_lines WHERE order_id = ?');
    $delDiscounts = $db->prepare('DELETE FROM order_discounts WHERE order_id = ?');
    $insDiscount = $db->prepare('INSERT OR REPLACE INTO order_discounts (order_id, name, amount) VALUES (?,?,?)');
    $insLine = $db->prepare(
        'INSERT INTO order_lines (order_id, barcode, product_name, quantity, price, sale, cost, extra_expense, cargo, commission_rate, vat_rate, cost_vat_rate,
          delivery_type, commission_estimated, cost_missing, sale_orig, cost_orig, extra_orig, line_id, product_id, gross_amount, returned_qty, net_vat, stopaj, item_profit)
         VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
    );

    $own = !$db->inTransaction();
    if ($own) $db->beginTransaction();
    try {
    // 1) Ön geçiş: her paket için kâr hesapla. Hizmet bedeli sipariş başına,
    //    net KDV tabanı (0) sipariş başına uygulanacak.
    $computed = [];
    $seenOrders = [];
    $rawByOrder = [];
    foreach ($orders as $o) {
        $lines = $o['lines'] ?? [];
        if (!$lines) continue;

        // İade: iade edilen adet düşülür; satış/maliyet aktif tutara iner (tam iadede 0).
        $orderNumberForLines = (string)($o['order_number'] ?? '');
        $activeLines = [];
        $returnCount = 0;
        foreach ($lines as $line) {
            $qty = (int)($line['quantity'] ?? 1);
            $ret = returns_lookup($returns, $orderNumberForLines, (string)($line['barcode'] ?? ''), (string)($line['line_id'] ?? ''));
            $ret = max(0, min($qty, $ret));
            $factor = $qty > 0 ? ($qty - $ret) / $qty : 1.0;
            $line['returned_qty'] = $ret;
            $line['sale_orig'] = (float)($line['sale'] ?? 0.0);
            $line['cost_orig'] = (float)($line['cost'] ?? 0.0);
            $line['extra_orig'] = max(0.0, (float)($line['extra_expense'] ?? 0.0));
            $line['sale'] = $ret >= $qty ? 0.0 : $line['sale_orig'] * $factor;
            $line['cost'] = $ret >= $qty ? 0.0 : $line['cost_orig'] * $factor;
            $line['extra_expense'] = $ret >= $qty ? 0.0 : max(0.0, (float)($line['extra_expense'] ?? 0.0)) * $factor;
            $returnCount += $ret;
            $activeLines[] = $line;
        }
        $lines = $activeLines;

        // Kargo sipariş/paket başınadır (desi'den tarifeyle hesaplanır); istenirse order içinde "cargo" ile verilir.
        $baseCargo = (isset($o['cargo']) && $o['cargo'] !== null) ? (float)$o['cargo'] : 0.0;
        // Melontik: iade varsa kargo iki katına çıkar (gidiş + dönüş). Bölünmüş siparişte çarpan
        // sipariş düzeyinde uygulanır (bir pakette iade varsa tüm paketler 2 ile çarpılır).
        $hasReturn = !empty($o['cargo_final']) ? !empty($o['any_return']) : ($returnCount > 0);
        $cargo = $hasReturn ? $baseCargo * 2 : $baseCargo;
        $cargoSource = (string)($o['cargo_source'] ?? 'tarife');
        $orderNumber = (string)($o['order_number'] ?? '');
        // Hizmet bedeli SİPARİŞ başınadır, paket başına değil: bölünmüş siparişin 2. paketinde 0.
        $isFirstPackageOfOrder = !isset($seenOrders[$orderNumber]);
        $seenOrders[$orderNumber] = true;

        $opts2 = $opts;
        $opts2['cargo'] = $cargo;
        if (!$isFirstPackageOfOrder) {
            $opts2['serviceFee'] = 0.0;
            $opts2['orderExpense'] = 0.0; // sipariş başına gider tek kez
        }
        $r = calc_order_profit($lines, $marketplace, $opts2);

        $computed[] = [
            'o' => $o, 'r' => $r, 'lines' => $lines, 'cargoSource' => $cargoSource,
            'orderNumber' => $orderNumber, 'isFirst' => $isFirstPackageOfOrder,
            'baseCargo' => $baseCargo, 'returnCount' => $returnCount, 'hasReturn' => $hasReturn,
        ];
        $rawByOrder[$orderNumber][] = $r['rawNetKdv'];
    }

    // 2) Net KDV: siparişin tüm paketlerinin HAM KDV'si toplanır, taban 0 uygulanır.
    //    (Paket başına 0'a sabitlemek, negatif KDV mahsubunu kaybettiriyordu.)
    //    Sipariş düzeyindeki net KDV, paketlerin pozitif KDV'sine oransal dağıtılır.
    $byOrder = [];
    foreach ($computed as $idx => $c) $byOrder[$c['orderNumber']][] = $idx;
    foreach ($byOrder as $num => $idxs) {
        if (count($idxs) <= 1) continue;
        $sumRaw = 0.0;
        $sumFloored = 0.0;
        foreach ($idxs as $i) {
            $sumRaw += (float)$computed[$i]['r']['rawNetKdv'];
            $sumFloored += max(0.0, (float)$computed[$i]['r']['netKdv']);
        }
        if ($sumFloored <= 0.0) continue;
        $orderNet = max(0.0, $sumRaw);
        $factor = $orderNet / $sumFloored; // 0..1
        if (abs($factor - 1.0) < 1e-12) continue;
        foreach ($idxs as $i) {
            $old = (float)$computed[$i]['r']['netKdv'];
            $new = $old * $factor;
            $diff = $new - $old; // <= 0
            $computed[$i]['r']['netKdv'] = $new;
            $computed[$i]['r']['profit'] -= $diff;
            $computed[$i]['r']['margin'] = $computed[$i]['r']['sale'] > 0 ? $computed[$i]['r']['profit'] / $computed[$i]['r']['sale'] * 100 : 0.0;
            $computed[$i]['r']['ratio'] = $computed[$i]['r']['cost'] > 0 ? $computed[$i]['r']['profit'] / $computed[$i]['r']['cost'] * 100 : 0.0;
        }
    }

    // 3) Kaydet
    // Maliyeti eksik satırı olan sipariş: melontik siparişin TAMAMINI "kâr hesaplanamadı" yapar
    // (profit_calculated=false → maliyet/kâr 0). Paket bazında sıfırlamak, sağlam paketin kârını
    // (özellikle iadelerde negatif) rapora sızdırıyordu — canlı veride 62 siparişte −1.193,55 TL fark.
    $missingOrders = [];
    foreach ($computed as $c) {
        foreach ($c['lines'] as $ln) {
            if (!empty($ln['cost_missing'])) { $missingOrders[(string)$c['orderNumber']] = true; break; }
        }
    }
    foreach ($computed as $c) {
        $o = $c['o'];
        $r = $c['r'];
        $lines = $c['lines'];
        $orderNumber = $c['orderNumber'];
        $cargoSource = $c['cargoSource'];

        $packageId = (string)($o['package_id'] ?? '');
        $status = $o['status'] ?? null;
        $orderDate = $o['order_date'] ?? null;
        $desi = isset($o['desi']) ? $o['desi'] : null;
        $cargoProvider = (string)($o['cargo_provider'] ?? '');
        $estimated = 0;
        foreach ($lines as $line) {
            if (!empty($line['commission_estimated'])) { $estimated = 1; break; }
        }
        $costMissing = isset($missingOrders[$orderNumber]) ? 1 : 0;
        if ($costMissing) {
            // Maliyeti olmayan siparişte kâr hesaplanmaz (melontik: "Kâr hesaplanamadı").
            // Maliyet, bilinen satırların toplamı olarak kalır (melontik de öyle gösteriyor).
            $r['profit'] = 0.0;
            $r['margin'] = 0.0;
            $r['ratio'] = 0.0;
        }

        $find->execute([$userId, $marketplace, $orderNumber, $packageId]);
        $existing = $find->fetch();

        $storedBase = (float)$c['baseCargo'];
        // Melontik: iade edilen siparişte "iade kargo bedeli" = siparişin TOPLAM kargosu (gidiş+dönüş).
        $storedReturnLoss = !empty($c['hasReturn']) ? (float)$r['cargo'] : 0.0;

        // Kargo FATURASI kesilmiş siparişi sonraki (artımlı) senkron tahmine geri döndürmesin:
        // kayıtlı fatura tutarı korunur, kâr o tutarla yeniden hesaplanır.
        if ($existing && (string)($existing['cargo_source'] ?? '') === 'fatura' && $cargoSource !== 'fatura') {
            $cargoSource = 'fatura';
            $keepCargo = (float)$existing['cargo'];
            $storedBase = (float)($existing['cargo_base'] ?? $keepCargo);
            $storedReturnLoss = (float)($existing['return_delivery_loss'] ?? 0.0);
            $optsInv = $opts;
            $optsInv['cargo'] = $keepCargo;
            if (empty($c['isFirst'])) {
                $optsInv['serviceFee'] = 0.0;
                $optsInv['orderExpense'] = 0.0;
            }
            $r = calc_order_profit($lines, $marketplace, $optsInv);
            if ($costMissing) {
                $r['profit'] = 0.0;
                $r['margin'] = 0.0;
                $r['ratio'] = 0.0;
            }
        }

        if ($existing) {
            $orderId = (int)$existing['id'];
            $update->execute([
                $status, (float)$r['sale'], (float)$r['cost'], (float)$r['extra'], (float)$r['commission'], (float)$r['cargo'], $storedBase, $cargoSource,
                $desi, $cargoProvider, $estimated, $costMissing,
                (float)$r['serviceFee'], (float)$r['netKdv'], (float)$r['stopaj'], (float)$r['profit'],
                (float)$r['margin'], (float)$r['ratio'], $orderDate,
                isset($o['gross_amount']) ? (float)$o['gross_amount'] : null,
                isset($o['discount']) ? (float)$o['discount'] : null,
                (int)($c['returnCount'] ?? 0),
                $storedReturnLoss,
                $orderId,
            ]);
        } else {
            $insert->execute([
                $userId, $marketplace, $orderNumber, $packageId, $status,
                (float)$r['sale'], (float)$r['cost'], (float)$r['extra'], (float)$r['commission'], (float)$r['cargo'], $storedBase, $cargoSource,
                $desi, $cargoProvider, $estimated, $costMissing,
                (float)$r['serviceFee'], (float)$r['netKdv'], (float)$r['stopaj'], (float)$r['profit'],
                (float)$r['margin'], (float)$r['ratio'], $orderDate,
                isset($o['gross_amount']) ? (float)$o['gross_amount'] : null,
                isset($o['discount']) ? (float)$o['discount'] : null,
                (int)($c['returnCount'] ?? 0),
                $storedReturnLoss,
            ]);
            $orderId = (int)$db->lastInsertId();
        }

        $delDiscounts->execute([$orderId]);
        foreach (($o['discounts'] ?? []) as $d) {
            if (!is_array($d) || (string)($d['name'] ?? '') === '') continue;
            $insDiscount->execute([$orderId, (string)$d['name'], (float)($d['amount'] ?? 0.0)]);
        }

        $delLines->execute([$orderId]);
        foreach ($lines as $line) {
            $lt = calc_order_line($line, false, $stopajEnabled);
            $insLine->execute([
                $orderId,
                (string)($line['barcode'] ?? ''),
                (string)($line['product_name'] ?? ''),
                (int)($line['quantity'] ?? 1),
                (float)($line['price'] ?? 0.0),
                (float)($line['sale'] ?? 0.0),
                (float)($line['cost'] ?? 0.0),
                (float)($line['extra_expense'] ?? 0.0),
                0.0,
                (float)($line['commission_rate'] ?? 0.0),
                (float)($line['vat_rate'] ?? 20.0),
                isset($line['cost_vat_rate']) && $line['cost_vat_rate'] !== null ? (float)$line['cost_vat_rate'] : null,
                (string)($line['delivery_type'] ?? 'standart'),
                !empty($line['commission_estimated']) ? 1 : 0,
                !empty($line['cost_missing']) ? 1 : 0,
                (float)($line['sale_orig'] ?? $line['sale'] ?? 0.0),
                (float)($line['cost_orig'] ?? $line['cost'] ?? 0.0),
                (float)($line['extra_orig'] ?? $line['extra_expense'] ?? 0.0),
                (string)($line['line_id'] ?? ''),
                (string)($line['product_id'] ?? ''),
                isset($line['gross_amount']) ? (float)$line['gross_amount'] : null,
                (int)($line['returned_qty'] ?? 0),
                $lt['netVat'],
                $lt['stopaj'],
                $lt['profit'],
            ]);
        }
        $stored++;
    }

    if ($own) $db->commit();
    } catch (Throwable $e) {
        if ($own && $db->inTransaction()) $db->rollBack();
        throw $e;
    }

    return ['stored' => $stored];
}

/**
 * Siparişin kayıtlı satırlarını motor girdisine çevirir (kâr yeniden hesaplamak için).
 * @return array{0..n: array{sale:float, cost:float, commission_rate:float, vat_rate:float, cost_vat_rate:float}}
 */
function order_lines_from_db(PDO $db, int $orderId): array {
    $st = $db->prepare('SELECT sale, cost, commission_rate, vat_rate, cost_vat_rate, cost_missing FROM order_lines WHERE order_id = ?');
    $st->execute([$orderId]);
    $lines = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $vat = (float)$r['vat_rate'];
        $lines[] = [
            'sale' => (float)$r['sale'],
            'cost' => (float)$r['cost'],
            'commission_rate' => (float)$r['commission_rate'],
            'vat_rate' => $vat,
            'cost_vat_rate' => $r['cost_vat_rate'] !== null ? (float)$r['cost_vat_rate'] : $vat,
            'cost_missing' => (int)($r['cost_missing'] ?? 0),
        ];
    }
    return $lines;
}

/**
 * Kargo faturası kalemlerini siparişlerle eşleştirir; "Gönderi Kargo Bedeli" olanlar
 * tahmini kargonun yerine KESİN tutarı yazar (kaynak: fatura) ve net kârı yeniden hesaplar.
 * MVP: sipariş numarasıyla eşleşir (tek paket varsayımı). "İade Kargo Bedeli" ayrı işlenir (İade Zarar Analizi).
 * @return array{matched:int, updated:int}
 */
function reconcile_cargo_invoices(PDO $db, int $userId, string $marketplace, array $items): array {
    $marketplace = $marketplace === 'hepsiburada' ? 'hepsiburada' : 'trendyol';

    // Fatura kalemleri PARÇA bazında gelir; melontik sipariş düzeyinde toplar ve
    // iadeli siparişte "Gönderi Kargo Bedeli + İade Kargo Bedeli" yazar (2 katı DEĞİL;
    // canlı veriyle doğrulandı: 159,08 + 162,49 = 321,57).
    $byOrder = [];
    foreach ($items as $it) {
        $type = (string)($it['shipmentPackageType'] ?? '');
        if ($type !== 'Gönderi Kargo Bedeli' && $type !== 'İade Kargo Bedeli') continue;
        $num = (string)($it['orderNumber'] ?? '');
        if ($num === '') continue;
        $byOrder[$num] ??= ['out' => 0.0, 'ret' => 0.0, 'out_desis' => []];
        if ($type === 'Gönderi Kargo Bedeli') {
            $byOrder[$num]['out'] += (float)$it['amount'];
            $d = (int)($it['desi'] ?? 0);
            if ($d > 0) $byOrder[$num]['out_desis'][] = $d;
        } else {
            $byOrder[$num]['ret'] += (float)$it['amount'];
        }
    }

    $find = $db->prepare('SELECT id, service_fee, return_count, cargo_provider FROM orders WHERE user_id = ? AND marketplace = ? AND order_number = ? ORDER BY id');
    $upd = $db->prepare("UPDATE orders SET cargo = ?, cargo_base = ?, cargo_source = 'fatura', net_kdv = ?, stopaj = ?, profit = ?, margin = ?, ratio = ?, return_delivery_loss = ?, invoice_expected = ? WHERE id = ?");
    $matched = 0;
    $updated = 0;
    foreach ($byOrder as $orderNumber => $amt) {
        $out = $amt['out'];
        $ret = $amt['ret'];
        if ($out <= 0 && $ret <= 0) continue;
        $find->execute([$userId, $marketplace, $orderNumber]);
        $pkgs = $find->fetchAll(PDO::FETCH_ASSOC);
        if (!$pkgs) continue;
        $matched++;
        // İade varsa: iade kargo faturası geldiyse onu ekle; henüz gelmediyse gönderi tutarını
        // iki katına çıkar (melontik, fatura kesilene kadar tahmini böyle kullanıyor).
        $hasReturn = false;
        foreach ($pkgs as $p) { if ((int)($p['return_count'] ?? 0) > 0) { $hasReturn = true; break; } }
        $returnLeg = $ret > 0 ? $ret : ($hasReturn ? $out : 0.0);
        $total = $out + $returnLeg;
        // Siparişin herhangi bir satırında maliyet eksikse kâr hesaplanmaz (melontik: profit_calculated=false).
        $pkgLines = [];
        $anyMissing = false;
        foreach ($pkgs as $row) {
            $ls = order_lines_from_db($db, (int)$row['id']);
            $pkgLines[(int)$row['id']] = $ls;
            foreach ($ls as $l) { if (!empty($l['cost_missing'])) { $anyMissing = true; } }
        }
        // Beklenen fatura: her gönderi kaleminin desisi için taşıyıcı tarifesi toplamı.
        // (Melontik "fazla kargo faturası" uyarısı: fatura, aynı desinin tarifesinden yüksek mi?)
        if (!function_exists('cargo_fee_from_desi')) require_once __DIR__ . '/cargo.php';
        $expected = null;
        if ($amt['out_desis']) {
            $sum = 0.0;
            foreach ($amt['out_desis'] as $d) {
                // Taşıyıcı adı faturada yok; yanlış pozitif vermemek için desinin EN YÜKSEK
                // taşıyıcı tarifesi "beklenen" kabul edilir.
                $maxFee = 0.0;
                foreach (array_keys(COVISCA_CARRIER_TARIFFS) as $carrierKey) {
                    $maxFee = max($maxFee, (float)cargo_fee_from_desi((float)$d, $carrierKey)['fee']);
                }
                $sum += $maxFee;
            }
            $expected = round($sum, 2);
        }
        // Sipariş toplamı ilk pakete yazılır; diğer paketler 0 (toplam melontik ile aynı).
        foreach ($pkgs as $idx => $row) {
            $orderId = (int)$row['id'];
            $cargo = $idx === 0 ? $total : 0.0;
            $lines = $pkgLines[$orderId] ?? [];
            if (!$lines) continue;
            $r = calc_order_profit($lines, $marketplace, ['cargo' => $cargo, 'serviceFee' => (float)$row['service_fee']]);
            $profit = $anyMissing ? 0.0 : (float)$r['profit'];
            $margin = $anyMissing ? 0.0 : (float)$r['margin'];
            $ratio = $anyMissing ? 0.0 : (float)$r['ratio'];
            $upd->execute([
                $cargo, $idx === 0 ? $out : 0.0, (float)$r['netKdv'], (float)$r['stopaj'], $profit,
                $margin, $ratio,
                ($idx === 0 && ($ret > 0 || $hasReturn)) ? $total : 0.0,
                $idx === 0 ? $expected : null,
                $orderId,
            ]);
            $updated++;
        }
    }
    return ['matched' => $matched, 'updated' => $updated];
}

/**
 * API'den gelen ürün (katalog) bilgilerini yazar: barkod/ad/kategori/fiyat/KDV + API komisyonu.
 * Kullanıcının girdiği maliyet (cost) ve kargo (cargo) KORUNUR (dokunmaz).
 * commission_rate API'den gelirse güncellenir; gelmezse mevcut değer korunur (COALESCE).
 * @param array{0..n: array{barcode:string, name:string, category:string, price:?float, vat_rate:?float, commission_rate:?float}} $rows
 */
function sync_upsert_catalog(PDO $db, int $userId, string $marketplace, array $rows): array {
    $marketplace = $marketplace === 'hepsiburada' ? 'hepsiburada' : 'trendyol';
    $st = $db->prepare(
        "INSERT INTO products (user_id, marketplace, barcode, name, category, price, kdv, commission_rate, size, color, product_id, model_code, image_url, updated_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, datetime('now'))
         ON CONFLICT(user_id, marketplace, barcode) DO UPDATE SET
             name = excluded.name,
             category = excluded.category,
             price = excluded.price,
             kdv = excluded.kdv,
             commission_rate = COALESCE(excluded.commission_rate, products.commission_rate),
             size = COALESCE(excluded.size, products.size),
             color = COALESCE(excluded.color, products.color),
             product_id = COALESCE(excluded.product_id, products.product_id),
             model_code = COALESCE(excluded.model_code, products.model_code),
             image_url = COALESCE(excluded.image_url, products.image_url),
             updated_at = datetime('now')"
    );
    $upserted = 0;
    $skipped = 0;
    // 15 bin ürünü autocommit'te tek tek yazmak çok yavaş (her satır fsync). Tek transaction.
    $own = !$db->inTransaction();
    if ($own) $db->beginTransaction();
    try {
        foreach ($rows as $row) {
            $barcode = trim((string)($row['barcode'] ?? ''));
            if ($barcode === '') { $skipped++; continue; }
            $st->execute([
                $userId, $marketplace, $barcode,
                trim((string)($row['name'] ?? '')),
                trim((string)($row['category'] ?? '')),
                isset($row['price']) ? (float)$row['price'] : null,
                isset($row['vat_rate']) ? (float)$row['vat_rate'] : null,
                isset($row['commission_rate']) ? (float)$row['commission_rate'] : null,
                isset($row['size']) ? trim((string)$row['size']) : null,
                isset($row['color']) ? trim((string)$row['color']) : null,
                isset($row['product_id']) ? trim((string)$row['product_id']) : null,
                isset($row['model_code']) ? trim((string)$row['model_code']) : null,
                isset($row['image_url']) ? trim((string)$row['image_url']) : null,
            ]);
            $upserted++;
        }
        if ($own) $db->commit();
    } catch (Throwable $e) {
        if ($own && $db->inTransaction()) $db->rollBack();
        throw $e;
    }
    return ['upserted' => $upserted, 'skipped' => $skipped];
}

/**
 * Aktif satış mı? İptal/iade/karşılanamadı siparişler kâra sayılmaz.
 * NOT: "UnDelivered" (teslim edilemedi) melontik'te AKTİF sayılır → dışlanmaz.
 */
function is_active_order_status(string $status): bool {
    $s = strtolower(trim($status));
    return !in_array($s, ['cancelled', 'returned', 'unsupplied'], true);
}

/**
 * Barkod → kullanıcının girdiği maliyet/komisyon/kargo/KDV/desi/ekstra gider sözlüğü.
 * @return array<string, array{cost:?float, cargo:?float, commission_rate:?float, vat_rate:float,
 *         cost_vat_rate:float, desi:?float, extra_expense:float, delivery_type:string}>
 */
function products_by_barcode(PDO $db, int $userId, string $marketplace): array {
    $marketplace = $marketplace === 'hepsiburada' ? 'hepsiburada' : 'trendyol';
    $st = $db->prepare('SELECT barcode, cost, cargo, commission_rate, kdv, cost_vat, desi, extra_expense, extra_expense_pct, delivery_type
        FROM products WHERE user_id = ? AND marketplace = ?');
    $st->execute([$userId, $marketplace]);
    $map = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $vat = $r['kdv'] !== null ? (float)$r['kdv'] : 20.0;
        $map[(string)$r['barcode']] = [
            'cost' => $r['cost'] !== null ? (float)$r['cost'] : null,
            'cargo' => $r['cargo'] !== null ? (float)$r['cargo'] : null,
            'commission_rate' => $r['commission_rate'] !== null ? (float)$r['commission_rate'] : null,
            'vat_rate' => $vat,
            'cost_vat_rate' => $r['cost_vat'] !== null ? (float)$r['cost_vat'] : $vat,
            'desi' => $r['desi'] !== null ? (float)$r['desi'] : null,
            'extra_expense' => max(0.0, (float)($r['extra_expense'] ?? 0)),
            'extra_expense_pct' => max(0.0, (float)($r['extra_expense_pct'] ?? 0)),
            'delivery_type' => (string)($r['delivery_type'] ?? 'standart'),
        ];
    }
    return $map;
}
