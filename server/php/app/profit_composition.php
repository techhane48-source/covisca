<?php
declare(strict_types=1);

/** Dönem özetiyle aynı tutarları, Covisca simgesinden uyarlanan açık hat üzerinde gösterir. */
function app_profit_composition(array $period, string $dateLabel, bool $example = false, bool $ledgerLink = false): void {
    $order = $period['orders'];
    $hasOrders = (int)$order['count'] > 0;
    $sale = (float)$order['sale'];
    $orderProfit = (float)$order['profit'];
    $netProfit = (float)$period['real_profit'];
    $productCost = (float)$order['cost'] + (float)($order['extra_expense'] ?? 0);
    $parts = [
        ['product', 'Ürün maliyeti', $productCost, 'Ürün alış maliyeti ve siparişlerdeki ek ürün giderleri.'],
        ['orders', 'Sipariş kesintileri', $sale - $orderProfit - $productCost, 'Komisyon, kargo, hizmet, vergi ve siparişe işlenen diğer tutarlar.'],
        ['period', 'Dönem giderleri', $orderProfit - $netProfit, 'Sipariş kârından ayrıca düşülen reklam, ceza ve diğer faturalar.'],
        ['net', $netProfit < 0 ? 'Net zarar' : 'Net kâr', $netProfit, 'Sipariş kârı eksi dönem giderleri.'],
    ];
    $magnitude = array_sum(array_map(static fn(array $part): float => abs($part[2]), $parts));
    $hasNegative = min(array_column($parts, 2)) < 0;
    $netLabel = $hasOrders ? $parts[3][1] : 'Dönem net kârı';
    $netValue = $hasOrders ? view_money($netProfit) : '—';
    $caption = !$hasOrders
        ? 'Kâr hesabına giren sipariş yok.'
        : ($magnitude == 0.0
            ? 'Bu dönemde gösterilecek tutar yok.'
            : ($hasNegative ? 'Hat uzunlukları mutlak tutarları gösterir.' : 'Hattın tamamı maliyeti olan satışları gösterir.'));
    $track = 'M 466 70 H 201 Q 169 70 145 94 L 110 130 Q 89 152 89 184 V 215 Q 89 244 111 265 L 145 299 Q 168 320 202 320 H 325';
    ?>
    <section class="profit-composition<?= $example ? ' is-example' : '' ?><?= $hasOrders && $netProfit < 0 ? ' has-net-loss' : '' ?>" data-profit-composition aria-labelledby="profit-composition-title">
      <header class="profit-composition-head">
        <div>
          <p><?= view_e($dateLabel) ?></p>
          <h3 id="profit-composition-title">Satıştan net kâra</h3>
        </div>
        <?php if ($hasOrders): ?>
          <div class="profit-composition-sales">
            <span>Maliyeti olan satış</span>
            <strong><?= view_money($sale) ?></strong>
          </div>
        <?php endif; ?>
      </header>
      <div class="profit-composition-layout">
        <div class="profit-composition-figure">
          <svg viewBox="0 0 540 375" aria-hidden="true">
            <defs>
              <pattern id="profit-dot-grid" width="18" height="18" patternUnits="userSpaceOnUse">
                <circle cx="2" cy="2" r="1" fill="#7081ac" opacity=".3"/>
              </pattern>
            </defs>
            <rect width="540" height="375" rx="16" fill="url(#profit-dot-grid)"/>
            <path class="profit-track-frame" d="<?= $track ?>"/>
            <path class="profit-track-base" d="<?= $track ?>"/>
            <?php $start = 0.0; ?>
            <?php if ($hasOrders && $magnitude > 0): ?>
              <?php foreach ($parts as [$key, , $amount]):
                  $length = abs($amount) / $magnitude * 100;
                  if ($length <= 0) continue;
              ?>
                <path class="profit-segment<?= $key === 'net' ? ' is-selected' : '' ?>" d="<?= $track ?>" pathLength="100"
                      stroke-dasharray="<?= $length ?> <?= 100 - $length ?>" stroke-dashoffset="<?= -$start ?>"
                      data-profit-color="<?= $key ?>" data-profit-hit="<?= $key ?>"/>
                <?php $start += $length; ?>
              <?php endforeach; ?>
            <?php endif; ?>
            <path class="profit-brand-cut" d="M 352 269 L 409 211 H 463 L 406 269 Z"/>
            <circle class="profit-endpoint" cx="466" cy="70" r="4"/>
            <circle class="profit-endpoint" cx="325" cy="320" r="4"/>
          </svg>
          <div class="profit-composition-readout" role="status" aria-live="polite">
            <span data-profit-label><?= view_e($netLabel) ?></span>
            <strong data-profit-amount><?= $netValue ?></strong>
            <span data-profit-ratio><?= $hasOrders && $sale > 0 ? 'Satışa oranı ' . view_pct($netProfit / $sale * 100) : '' ?></span>
          </div>
        </div>
        <div class="profit-composition-details">
          <?php if ($hasOrders): ?>
            <div class="profit-composition-choices" role="group" aria-label="Kâr bileşenleri">
              <?php foreach ($parts as [$key, $label, $amount, $description]): ?>
                <button type="button" data-profit-choice="<?= $key ?>" data-profit-color="<?= $key ?>"
                        aria-pressed="<?= $key === 'net' ? 'true' : 'false' ?>"
                        data-label="<?= view_e($label) ?>" data-amount="<?= view_e(view_money($amount)) ?>"
                        data-ratio="<?= $sale > 0 ? view_e('Satışa oranı ' . view_pct($amount / $sale * 100)) : '' ?>"
                        data-description="<?= view_e($description) ?>">
                  <i aria-hidden="true"></i><span><?= view_e($label) ?></span><strong><?= view_money($amount) ?></strong>
                </button>
              <?php endforeach; ?>
            </div>
            <p class="profit-composition-description" data-profit-description><?= view_e($parts[3][3]) ?></p>
            <?php if ((int)($period['missing_cost_count'] ?? 0) > 0): ?>
              <p class="profit-composition-note"><?= (int)$period['missing_cost_count'] ?> maliyetsiz sipariş hesap dışında.</p>
            <?php endif; ?>
            <div class="profit-composition-note">
              <?php if (!$example): ?><?= how_button(['price' => $sale, 'cost' => $productCost, 'cargo' => (float)$order['cargo'], 'kom' => (float)$order['commission'], 'reklam' => (float)$period['ads'], 'stopaj' => (float)$order['stopaj'], 'kdv' => (float)$order['net_kdv'], 'ceza' => (float)$period['penalty'], 'hizmet' => (float)$order['service_fee'] + (float)$period['other'], 'kar' => $netProfit, 'title' => $dateLabel . ' · ' . (int)$order['count'] . ' sipariş', 'lab' => 'Dönem net kârı']) ?><?php endif; ?>
              <span><?= view_e($caption) ?></span>
            </div>
          <?php else: ?>
            <p class="profit-composition-description"><?= view_e($caption) ?></p>
          <?php endif; ?>
          <?php if ($ledgerLink): ?>
            <a class="profit-ledger-link" href="#kar-dokumu">Kâr dökümünü gör <span aria-hidden="true">↓</span></a>
          <?php endif; ?>
        </div>
      </div>
    </section>
    <?php
}
