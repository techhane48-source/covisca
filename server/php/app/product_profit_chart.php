<?php
declare(strict_types=1);

function app_product_profit_chart(array $groups, string $period): void {
    $gains = [];
    $losses = [];
    foreach ($groups as $group) {
        $amount = (int)round($group['profit'] * 100);
        if ($amount > 0) {
            $gains[] = [$group, $amount];
        } elseif ($amount < 0) {
            $losses[] = [$group, $amount];
        }
    }
    // report_group_products() returns highest profit first.
    $gains = array_slice($gains, 0, 3);
    $losses = array_slice(array_reverse($losses), 0, 3);
    $ranked = array_merge($gains, $losses);
    $limit = max([1, ...array_map(static fn(array $row): int => abs($row[1]), $ranked)]);
    $report = '/panel/rapor/urun-karlilik';
    ?>
    <section class="product-profit-chart" aria-labelledby="product-profit-title">
      <header class="product-profit-head">
        <h3 id="product-profit-title">Ürünlerin kâra etkisi</h3>
        <p>Ürün bazında sipariş kârı</p>
      </header>
      <?php if ($ranked): ?>
        <div class="product-profit-axis" aria-hidden="true"><span>Zarar</span><strong>0 ₺</strong><span>Kâr</span></div>
        <ul class="product-profit-rows">
          <?php foreach ($ranked as [$group, $amount]): ?>
            <li>
              <a class="product-profit-row<?= $amount < 0 ? ' is-loss' : '' ?>"
                 href="<?= view_e(view_url($report, ['period' => $period, 'urun' => $group['pid']])) ?>">
                <span class="product-profit-label"><?= view_e($group['title'] !== '' ? $group['title'] : $group['items'][0]['barcode']) ?></span>
                <strong class="product-profit-amount"><?= $amount < 0 ? '−' : '+' ?><?= view_money(abs($amount) / 100) ?></strong>
                <span class="product-profit-track" aria-hidden="true">
                  <span style="--profit-width:<?= round(abs($amount) / $limit * 50, 4) ?>%"></span>
                </span>
              </a>
            </li>
          <?php endforeach; ?>
        </ul>
      <?php else: ?>
        <p class="product-profit-empty">Bu dönemde grafiğe girecek ürün kârı veya zararı yok.</p>
      <?php endif; ?>
      <footer class="product-profit-footer">
        <p>Ürün Kârlılık Analizi ile aynı tutarlar. Dönem giderleri hariç.</p>
        <a href="<?= view_e(view_url($report, ['period' => $period])) ?>">Ürün raporunu aç <span aria-hidden="true">→</span></a>
      </footer>
    </section>
    <?php
}
