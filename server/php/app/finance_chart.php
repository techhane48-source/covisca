<?php
declare(strict_types=1);

/** Sipariş kârı ve saat karşılaştırması için ortak grafik görünümü. */
function app_finance_chart(array $points, string $interval, bool $comparison = false, bool $spending = false): void {
    $metric = $spending ? 'Harcama' : 'Sipariş kârı';
    $cumulative = $spending ? 'Birikimli harcama' : 'Biriken kâr';
    ?>
    <div class="finance-chart" data-finance-chart data-comparison="<?= $comparison ? '1' : '0' ?>" data-legend="<?= $spending ? 'Harcama' : 'Kâr' ?>" data-cumulative-legend="<?= view_e($cumulative) ?>">
      <div class="finance-chart-heading">
        <h3 id="finance-chart-title"><?= $comparison ? 'Bugün ve dün · Biriken sipariş kârı' : ($spending ? 'Günlük reklam harcaması' : 'Sipariş kârı') ?></h3>
        <?php if (!$comparison): ?>
          <div class="finance-chart-controls">
            <div class="finance-modes" aria-label="Grafik ölçümü">
              <button type="button" data-dseries="profit" aria-pressed="true"><?= view_e($interval) ?></button>
              <button type="button" data-dseries="cum" aria-pressed="false">Biriken</button>
            </div>
            <div class="finance-zoom" aria-label="Dönemi yakınlaştır">
              <button type="button" data-dzoom="-1" aria-label="Uzaklaştır">−</button>
              <span id="dZoomVal">%100</span>
              <button type="button" data-dzoom="1" aria-label="Yakınlaştır">+</button>
            </div>
          </div>
        <?php endif; ?>
      </div>
      <div class="finance-readout">
        <span class="finance-readout-date" data-chart-date></span>
        <span class="finance-readout-metric"><small><?= $comparison ? 'Bugün' : view_e($metric) ?></small><strong data-chart-primary>—</strong></span>
        <span class="finance-readout-metric"><small><?= $comparison ? 'Dün aynı saate kadar' : view_e($cumulative) ?></small><strong data-chart-secondary>—</strong></span>
        <?php if ($comparison): ?>
          <span class="finance-readout-metric"><small>Fark</small><strong data-chart-delta>—</strong></span>
        <?php endif; ?>
      </div>
      <div class="finance-plot" data-chart-plot tabindex="0" role="slider" aria-label="Grafikte tarih veya saat seç"
           aria-orientation="horizontal" aria-valuemin="1" aria-valuemax="<?= max(1, count($points)) ?>" aria-valuenow="1">
        <svg aria-hidden="true"></svg>
      </div>
      <div class="finance-chart-caption">
        <?php if ($comparison): ?>
          <span class="finance-legend"><i></i>Bugün</span>
          <span class="finance-legend is-prior"><i></i>Dün</span>
          <span>İstanbul saati</span>
        <?php else: ?>
          <span class="finance-legend"><i></i><span data-chart-legend><?= $spending ? 'Harcama' : 'Kâr' ?></span></span>
          <span class="finance-legend is-loss" data-chart-loss><i></i><?= $spending ? 'Ters kayıt' : 'Zarar' ?></span>
          <span><?= $spending ? 'Finans defterindeki reklam kayıtları · İstanbul saati' : 'Maliyeti tam siparişler · dönem giderleri hariç' ?></span>
        <?php endif; ?>
      </div>
      <script type="application/json" data-chart-points><?= json_encode($points, JSON_HEX_TAG | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) ?></script>
    </div>
    <?php
}
