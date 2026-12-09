<?php
declare(strict_types=1);

/*
 * covisca — kayıtlı siparişleri yeni ayarlarla yeniden hesaplar.
 * Melontik'te "sipariş başına gider" gibi bir ayar değişince geçmiş siparişler de yeniden hesaplanır;
 * burada aynı davranış, Trendyol'a tekrar gitmeden (saklanan satırlardan) uygulanır.
 *
 * Kural seti sync_store_orders ile birebir aynıdır:
 *  - iade edilen satırın satış/maliyeti düşülür (orijinal *_orig sütunlarından yeniden türetilir),
 *  - hizmet bedeli ve sipariş başına gider siparişin yalnız ilk paketinde,
 *  - net KDV siparişin tüm paketlerinin HAM KDV'si toplanarak (taban 0) paketlere oransal dağıtılır,
 *  - 'negative' modunda taban uygulanmaz ve dağıtım yapılmaz.
 */

require_once __DIR__ . '/order.php';
require_once __DIR__ . '/settings.php';
require_once __DIR__ . '/sync.php';

function orders_recalculate(PDO $db, int $userId, string $marketplace, ?array $settings = null, ?array $onlyOrders = null): int {
    $marketplace = $marketplace === 'hepsiburada' ? 'hepsiburada' : 'trendyol';
    $settings = $settings ?? settings_get($db, $userId);

    $sql = 'SELECT id, order_number, cargo, cargo_base, cargo_source, return_delivery_loss, service_fee FROM orders WHERE user_id = ? AND marketplace = ?';
    $args = [$userId, $marketplace];
    if ($onlyOrders !== null) {
        $onlyOrders = array_values(array_unique(array_map('strval', $onlyOrders)));
        if ($onlyOrders === []) return 0;
        $sql .= ' AND order_number IN (' . implode(',', array_fill(0, count($onlyOrders), '?')) . ')';
        $args = array_merge($args, $onlyOrders);
    }
    $sql .= ' ORDER BY order_number, id';
    $st = $db->prepare($sql);
    $st->execute($args);
    $orders = $st->fetchAll(PDO::FETCH_ASSOC);
    if (!$orders) return 0;

    $returns = returns_map($db, $userId, $marketplace);

    $st = $db->prepare(
        'SELECT l.id, l.order_id, l.barcode, l.line_id, l.quantity, l.sale_orig, l.cost_orig, l.extra_orig,
                l.sale, l.cost, l.extra_expense, l.delivery_type, l.commission_rate, l.vat_rate, l.cost_vat_rate, l.cost_missing
         FROM order_lines l JOIN orders o ON o.id = l.order_id
         WHERE o.user_id = ? AND o.marketplace = ?'
    );
    $st->execute([$userId, $marketplace]);
    $linesByOrder = [];
    $lineRows = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $l) {
        $lineRows[(int)$l['id']] = $l;
    }

    $negativeMode = $settings['net_vat_mode'] === 'negative';
    $stopaj = (int)$settings['stopaj'] === 1;
    $orderExpense = (float)$settings['order_expense'];

    $updLine = $db->prepare('UPDATE order_lines SET sale = ?, cost = ?, extra_expense = ?, sale_orig = ?, cost_orig = ?, extra_orig = ?, returned_qty = ?, net_vat = ?, stopaj = ?, item_profit = ? WHERE id = ?');

    // Satırları iade düşülmüş "aktif" hâle getir; satır başına KDV/stopaj/kârı da hesapla.
    foreach ($lineRows as $lid => $l) {
        $qty = max(1, (int)$l['quantity']);
        $saleOrig = $l['sale_orig'] !== null ? (float)$l['sale_orig'] : (float)$l['sale'];
        $costOrig = $l['cost_orig'] !== null ? (float)$l['cost_orig'] : (float)$l['cost'];
        $extraOrig = $l['extra_orig'] !== null ? (float)$l['extra_orig'] : (float)$l['extra_expense'];
        $linesByOrder[(int)$l['order_id']][] = [
            'line_id_db' => $lid,
            'barcode' => (string)$l['barcode'],
            'line_id' => (string)$l['line_id'],
            'quantity' => $qty,
            'sale_orig' => $saleOrig,
            'cost_orig' => $costOrig,
            'extra_orig' => $extraOrig,
            'delivery_type' => (string)($l['delivery_type'] ?? 'standart'),
            'commission_rate' => (float)$l['commission_rate'],
            'vat_rate' => (float)$l['vat_rate'],
            'cost_vat_rate' => $l['cost_vat_rate'] !== null ? (float)$l['cost_vat_rate'] : null,
            'cost_missing' => (int)($l['cost_missing'] ?? 0),
        ];
    }

    // Sipariş numarasına göre grupla (paket sırası id'ye göre korunur).
    $groups = [];
    foreach ($orders as $o) {
        $groups[(string)$o['order_number']][] = $o;
    }

    $upd = $db->prepare('UPDATE orders SET sale = ?, cost = ?, extra_expense = ?, commission = ?, cargo = ?, cargo_base = ?, net_kdv = ?, stopaj = ?, profit = ?, margin = ?, ratio = ?, cost_missing = ?, return_count = ?, return_delivery_loss = ? WHERE id = ?');
    $updated = 0;

    $db->beginTransaction();
    try {
        foreach ($groups as $orderNumber => $packages) {
            $computed = [];
            // Bölünmüş siparişte iade çarpanı SİPARİŞ düzeyinde uygulanır (melontik birebir).
            $groupSplit = count($packages) > 1;
            $groupAnyReturn = false;
            if ($groupSplit) {
                foreach ($packages as $pkg0) {
                    foreach (($linesByOrder[(int)$pkg0['id']] ?? []) as $l0) {
                        if (returns_lookup($returns, (string)$orderNumber, (string)$l0['barcode'], (string)$l0['line_id']) > 0) {
                            $groupAnyReturn = true;
                            break 2;
                        }
                    }
                }
            }
            foreach ($packages as $idx => $pkg) {
                $id = (int)$pkg['id'];
                $lines = $linesByOrder[$id] ?? [];
                if (!$lines) continue;

                $returnCount = 0;
                $active = [];
                $lineSameDay = false;
                foreach ($lines as $line) {
                    $qty = (int)$line['quantity'];
                    $ret = returns_lookup($returns, (string)$orderNumber, $line['barcode'], $line['line_id']);
                    $ret = max(0, min($qty, $ret));
                    $factor = $qty > 0 ? ($qty - $ret) / $qty : 1.0;
                    $line['returned_qty'] = $ret;
                    $line['sale'] = $ret >= $qty ? 0.0 : $line['sale_orig'] * $factor;
                    $line['cost'] = $ret >= $qty ? 0.0 : $line['cost_orig'] * $factor;
                    $line['extra_expense'] = $ret >= $qty ? 0.0 : max(0.0, (float)$line['extra_orig']) * $factor;
                    if ((string)($line['delivery_type'] ?? 'standart') === 'bugun') $lineSameDay = true;
                    $returnCount += $ret;
                    $active[] = $line;
                }

                $opts = [
                    'cargo' => (float)$pkg['cargo'],
                    'serviceFee' => (float)$pkg['service_fee'],
                    'orderExpense' => $idx === 0 ? $orderExpense : 0.0,
                    'stopaj' => $stopaj,
                    'netVatMode' => $settings['net_vat_mode'],
                    'sameDay' => $lineSameDay,
                ];
                // Melontik: iade varsa kargo iki katına çıkar (gidiş + dönüş).
                // Kargo FATURASI kesilmişse tutar zaten gidiş + iade faturasını içerir → çarpma yok.
                $isInvoice = (string)($pkg['cargo_source'] ?? '') === 'fatura';
                $baseCargo = $pkg['cargo_base'] !== null ? (float)$pkg['cargo_base'] : (float)$pkg['cargo'];
                $doubled = $groupSplit ? $groupAnyReturn : ($returnCount > 0);
                if ($isInvoice) {
                    $opts['cargo'] = (float)$pkg['cargo'];
                } else {
                    $opts['cargo'] = $doubled ? $baseCargo * 2 : $baseCargo;
                }
                $missing = 0;
                foreach ($active as $ln) {
                    if (!empty($ln['cost_missing'])) { $missing = 1; break; }
                }
                $r = calc_order_profit($active, $marketplace, $opts);
                if ($missing) {
                    $r['profit'] = 0.0;
                    $r['margin'] = 0.0;
                    $r['ratio'] = 0.0;
                }
                $computed[] = ['id' => $id, 'r' => $r, 'missing' => $missing, 'lines' => $active,
                    'returnCount' => $returnCount, 'isInvoice' => $isInvoice, 'baseCargo' => $baseCargo,
                    'returnLoss' => $isInvoice
                        ? (float)($pkg['return_delivery_loss'] ?? 0.0)
                        : ($doubled ? (float)$opts['cargo'] : 0.0)];
            }
            if (!$computed) continue;

            if (!$negativeMode && count($computed) > 1) {
                $sumRaw = 0.0;
                $sumFloored = 0.0;
                foreach ($computed as $c) {
                    $sumRaw += (float)$c['r']['rawNetKdv'];
                    $sumFloored += max(0.0, (float)$c['r']['netKdv']);
                }
                if ($sumFloored > 0.0) {
                    $factor = max(0.0, $sumRaw) / $sumFloored;
                    if (abs($factor - 1.0) > 1e-12) {
                        foreach ($computed as &$c) {
                            $old = (float)$c['r']['netKdv'];
                            $new = $old * $factor;
                            $c['r']['profit'] -= ($new - $old);
                            $c['r']['netKdv'] = $new;
                            $c['r']['margin'] = $c['r']['sale'] > 0 ? $c['r']['profit'] / $c['r']['sale'] * 100 : 0.0;
                            $c['r']['ratio'] = $c['r']['cost'] > 0 ? $c['r']['profit'] / $c['r']['cost'] * 100 : 0.0;
                        }
                        unset($c);
                    }
                }
            }

            // Maliyeti eksik satırı olan siparişte TÜM paketler "kâr hesaplanamadı" olur (melontik birebir).
            // Net KDV dağıtımından SONRA uygulanır; aksi hâlde dağıtım sıfırlanan kârı geri ekliyordu.
            $groupMissing = 0;
            foreach ($computed as $c) { if (!empty($c['missing'])) { $groupMissing = 1; break; } }
            if ($groupMissing) {
                foreach ($computed as &$c) {
                    $c['r']['profit'] = 0.0;
                    $c['r']['margin'] = 0.0;
                    $c['r']['ratio'] = 0.0;
                    $c['missing'] = 1;
                }
                unset($c);
            }

            foreach ($computed as $c) {
                $r = $c['r'];
                $upd->execute([
                    (float)$r['sale'],
                    (float)$r['cost'],
                    (float)$r['extra'],
                    (float)$r['commission'],
                    (float)$r['cargo'],
                    (float)($c['baseCargo'] ?? $r['cargo']),
                    (float)$r['netKdv'],
                    (float)$r['stopaj'],
                    (float)$r['profit'],
                    (float)$r['margin'],
                    (float)$r['ratio'],
                    (int)($c['missing'] ?? 0),
                    (int)$c['returnCount'],
                    (float)($c['returnLoss'] ?? 0.0),
                    (int)$c['id'],
                ]);
                foreach ($c['lines'] as $line) {
                    $lt = calc_order_line($line, false, $stopaj);
                    $updLine->execute([
                        (float)$line['sale'],
                        (float)$line['cost'],
                        (float)$line['extra_expense'],
                        (float)$line['sale_orig'],
                        (float)$line['cost_orig'],
                        (float)$line['extra_orig'],
                        (int)$line['returned_qty'],
                        $lt['netVat'],
                        $lt['stopaj'],
                        $lt['profit'],
                        (int)$line['line_id_db'],
                    ]);
                }
                $updated++;
            }
        }
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }

    return $updated;
}
