<?php
declare(strict_types=1);

/** Mevcut dönem kârını gösterilen satırlara ayırır. Tüm uzlaştırma kuruş üzerinden yapılır. */
function app_profit_ledger_values(array $period): array {
    $orders = $period['orders'];
    $cents = static fn(float $amount): int => (int)round($amount * 100);
    $sales = $cents((float)$orders['sale']);
    $salesAll = $cents((float)$period['sale_all']);
    $orderProfit = $cents((float)$orders['profit']);
    $net = $cents((float)$period['real_profit']);

    $orderDeductions = [
        'Ürün alış maliyeti' => -$cents((float)$orders['cost']),
        'Ek ürün maliyeti' => -$cents((float)$orders['extra_expense']),
        'Komisyon' => -$cents((float)$orders['commission']),
        'Kargo' => -$cents((float)$orders['cargo']),
        'Hizmet bedeli' => -$cents((float)$orders['service_fee']),
        'Stopaj' => -$cents((float)$orders['stopaj']),
        'Net KDV' => -$cents((float)$orders['net_kdv']),
    ];
    $orderRemainder = $orderProfit - $sales - array_sum($orderDeductions);
    if ($orderRemainder !== 0) {
        $orderDeductions['Diğer sipariş farkları'] = $orderRemainder;
    }
    $periodDeductions = [
        'Reklam' => -$cents((float)$period['ads']),
        'Ceza' => -$cents((float)$period['penalty']),
        'Diğer faturalar' => -$cents((float)$period['other']),
    ];
    $periodRemainder = $net - $orderProfit - array_sum($periodDeductions);
    if ($periodRemainder !== 0) {
        $periodDeductions['Yuvarlama farkı'] = $periodRemainder;
    }

    return [
        'sales' => $sales,
        'excluded_sales' => $salesAll - $sales,
        'order_deductions' => $orderDeductions,
        'order_remainder' => $orderRemainder,
        'order_profit' => $orderProfit,
        'period_deductions' => $periodDeductions,
        'net' => $net,
    ];
}

function app_profit_ledger(array $period, array $ledger, string $periodKey): void {
    $orders = $period['orders'];
    $hasOrders = (int)$orders['count'] > 0;
    $sales = $ledger['sales'];
    $net = $ledger['net'];
    $missing = (int)$period['missing_cost_count'];
    $estimated = (int)$period['commission_estimated'];
    $money = static fn(int $amount): string => view_money($amount / 100);
    $signed = static fn(int $amount): string => ($amount > 0 ? '+' : ($amount < 0 ? '−' : '')) . view_money(abs($amount) / 100);
    $share = static fn(int $amount): string => $sales > 0 ? view_pct(abs($amount) / $sales * 100) : '—';
    $netTitle = $net < 0 ? 'Dönem net zararı' : 'Dönem net kârı';
    $netTone = $hasOrders && $net < 0 ? ' is-loss' : '';
    ?>
    <section id="kar-dokumu" class="card overview-ledger" aria-labelledby="ledger-title">
      <header class="ledger-head">
        <h2 id="ledger-title">Net kâr dökümü</h2>
        <p>Satıştan düşülen kalemler ve kâr hesabına giren siparişler.</p>
      </header>
      <div class="ledger-layout">
        <div class="ledger-sheet">
          <table class="ledger-table">
            <thead><tr><th scope="col">Hesap kalemi</th><th scope="col">Tutar</th><th scope="col">Satışa oranı</th></tr></thead>
            <tbody>
              <tr class="ledger-start">
                <th scope="row">Kâra dahil satış</th>
                <td><?= $money($sales) ?></td>
                <td><?= $share($sales) ?></td>
              </tr>
            </tbody>
            <tbody>
              <tr class="ledger-section"><th colspan="3" scope="rowgroup">Sipariş maliyetleri ve kesintiler</th></tr>
              <?php foreach ($ledger['order_deductions'] as $name => $amount): ?>
                <tr class="ledger-line<?= $amount === 0 ? ' is-zero' : '' ?>">
                  <th scope="row"><?= view_e($name) ?></th>
                  <td><?= $signed($amount) ?></td>
                  <td><?= $share($amount) ?></td>
                </tr>
              <?php endforeach; ?>
              <tr class="ledger-subtotal">
                <th scope="row">Sipariş kârı</th>
                <td><?= $hasOrders ? $money($ledger['order_profit']) : '—' ?></td>
                <td><?= $sales > 0 ? view_pct($ledger['order_profit'] / $sales * 100) : '—' ?></td>
              </tr>
            </tbody>
            <tbody>
              <tr class="ledger-section"><th colspan="3" scope="rowgroup">Dönem giderleri</th></tr>
              <?php foreach ($ledger['period_deductions'] as $name => $amount): ?>
                <tr class="ledger-line<?= $amount === 0 ? ' is-zero' : '' ?>">
                  <th scope="row"><?= view_e($name) ?></th>
                  <td><?= $signed($amount) ?></td>
                  <td><?= $share($amount) ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
            <tfoot>
              <tr class="ledger-result<?= $netTone ?>">
                <th scope="row"><?= $hasOrders ? $netTitle : 'Dönem net kârı' ?></th>
                <td><?= $hasOrders ? $money($net) : '—' ?></td>
                <td><?= $sales > 0 ? view_pct($net / $sales * 100) : '—' ?></td>
              </tr>
            </tfoot>
          </table>
          <?php if ($ledger['order_remainder'] !== 0): ?>
            <p class="ledger-note">Diğer sipariş farkları, kayıtlı sipariş kârı ile yukarıda tek tek gösterilebilen kalemler arasındaki farktır.</p>
          <?php endif; ?>
          <?php if (!$hasOrders): ?>
            <p class="ledger-note">Kâr hesabına giren sipariş yok. Varsa kayıtlı dönem giderleri tabloda yer alır.</p>
          <?php endif; ?>
        </div>
        <aside class="ledger-scope" aria-labelledby="ledger-scope-title">
          <h3 id="ledger-scope-title">Hesaba giren veriler</h3>
          <dl>
            <div><dt>Toplam satış</dt><dd><?= view_money((float)$period['sale_all']) ?></dd></div>
            <div><dt>Kâra dahil satış</dt><dd><?= $money($sales) ?></dd></div>
            <div><dt>Kârı hesaplanan kayıt</dt><dd><?= (int)$orders['count'] ?> / <?= (int)$period['count_all'] ?></dd></div>
            <div<?= $missing > 0 ? ' class="is-attention"' : '' ?>>
              <dt>Maliyeti eksik kayıt</dt><dd><?= $missing ?></dd>
            </div>
            <?php if ($missing > 0): ?>
              <div class="is-attention"><dt>Maliyet eksiği nedeniyle dışarıda kalan satış</dt><dd><?= $money($ledger['excluded_sales']) ?></dd></div>
            <?php endif; ?>
            <div<?= $estimated > 0 ? ' class="is-attention"' : '' ?>><dt>Komisyonu tahmini kayıt</dt><dd><?= $estimated ?></dd></div>
          </dl>
          <p>İptal, tamamen iade ve tedarik edilemeyen siparişler bu hesapta yer almaz. Oranlar kâra dahil satış üzerinden hesaplanır.</p>
          <div class="ledger-links">
            <a href="<?= view_e(view_url('/panel/rapor/siparis-karlilik', ['period' => $periodKey])) ?>">Sipariş kârlılığını aç <span aria-hidden="true">→</span></a>
            <a href="<?= view_e(view_url('/panel/rapor/iade-zarar', ['period' => $periodKey])) ?>">İade ve kargo zararını aç <span aria-hidden="true">→</span></a>
            <?php if ($missing > 0): ?><a href="/panel/urunler?filtre=eksik">Maliyeti eksik ürünleri aç <span aria-hidden="true">→</span></a><?php endif; ?>
          </div>
        </aside>
      </div>
    </section>
    <?php
}
