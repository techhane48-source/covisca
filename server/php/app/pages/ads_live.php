<?php
declare(strict_types=1);

/*
 * covisca — Reklam Kârlılık Analizi + Canlı Performans.
 */

require_once __DIR__ . '/../layout.php';
require_once __DIR__ . '/reports.php';
require_once __DIR__ . '/../../lib/finance.php';
require_once __DIR__ . '/../../lib/reports.php';

function app_report_ads_page(PDO $db): void {
    $uid = app_require_user();
    $mk = 'trendyol';
    [$period, $fromSql, $toSql, $from] = app_report_period();

    $st = $db->prepare(
        "SELECT transaction_type, COALESCE(SUM(debt),0) d, COUNT(*) c
         FROM finance_items
         WHERE user_id = ? AND marketplace = ? AND transaction_date >= ? AND transaction_date < ? AND bucket = 'ads'
         GROUP BY transaction_type ORDER BY d DESC"
    );
    $st->execute([$uid, $mk, $fromSql, $toSql]);
    $types = $st->fetchAll(PDO::FETCH_ASSOC);

    $ads = 0.0;
    foreach ($types as $t) $ads += (float)$t['d'];

    $st = $db->prepare(
        "SELECT COUNT(*) c, COALESCE(SUM(sale),0) sale, COALESCE(SUM(profit),0) profit
         FROM orders WHERE user_id = ? AND marketplace = ? AND order_date >= ? AND order_date < ?
           AND LOWER(status) NOT IN ('cancelled','returned','unsupplied')"
    );
    $st->execute([$uid, $mk, $fromSql, $toSql]);
    $o = $st->fetch(PDO::FETCH_ASSOC) ?: ['c' => 0, 'sale' => 0, 'profit' => 0];
    $sale = (float)$o['sale'];
    $profit = (float)$o['profit'];

    $email = app_user_email($db, $uid);
    app_layout_start('Reklam Kârlılık Analizi', '/panel/rapor/reklam-karlilik', ['email' => $email]);
    app_page_head('Reklam Kârlılık Analizi', view_date($fromSql) . ' – ' . view_date($toSql));
    app_report_tabs('/panel/rapor/reklam-karlilik', $period);
    ?>

    <div class="kpi-grid">
      <div class="kpi">
        <div class="kpi-label">Toplam reklam harcaması</div>
        <div class="kpi-value"><?= view_money($ads) ?></div>
        <div class="kpi-foot"><?= count($types) ?> kalem</div>
      </div>
      <div class="kpi">
        <div class="kpi-label">Satış tutarı</div>
        <div class="kpi-value"><?= view_money($sale) ?></div>
        <div class="kpi-foot"><?= (int)$o['c'] ?> sipariş</div>
      </div>
      <div class="kpi">
        <div class="kpi-label">Kâr tutarı</div>
        <div class="kpi-value"><?= view_money($profit) ?></div>
        <div class="kpi-foot">reklam hariç</div>
      </div>
      <div class="kpi is-hero">
        <div class="kpi-label">Reklam / Satış</div>
        <div class="kpi-value"><?= $sale > 0 ? view_pct($ads / $sale * 100) : '—' ?></div>
        <div class="kpi-foot">Reklam / Kâr <?= $profit > 0 ? view_pct($ads / $profit * 100) : '—' ?></div>
      </div>
    </div>

    <div class="mcard">
      <div class="mtable-wrap">
        <table class="mtable">
          <thead><tr><th>Reklam kalemi</th><th class="num">Tutar</th><th class="num">Adet</th></tr></thead>
          <tbody>
            <?php if (!$types): ?><tr><td colspan="3" style="padding:26px;text-align:center;color:var(--muted)">Bu dönemde reklam gideri yok.</td></tr><?php endif; ?>
            <?php foreach ($types as $t): ?>
              <tr>
                <td><?= view_e((string)$t['transaction_type']) ?></td>
                <td class="num"><strong><?= view_money((float)$t['d']) ?></strong></td>
                <td class="num"><?= (int)$t['c'] ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
          <tfoot>
            <tr style="background:#FFF7F4;font-weight:700">
              <td>Toplam</td><td class="num"><?= view_money($ads) ?></td><td class="num"></td>
            </tr>
          </tfoot>
        </table>
      </div>
    </div>
    <p class="small muted" style="margin-top:10px">
      Influencer / Brandcenter / mikro influencer kesintileri Trendyol finans defterinde ayrı işlem tipi olarak gelmiyor;
      bu yüzden toplam reklam harcaması içinde gösteriliyor.
    </p>
    <?php
    app_layout_end();
}

function app_live_page(PDO $db): void {
    $uid = app_require_user();
    $mk = 'trendyol';

    $tz = new DateTimeZone('Europe/Istanbul');
    $now = new DateTimeImmutable('now', $tz);
    $from = $now->setTime(0, 0)->format('Y-m-d H:i:s');
    $to = $now->format('Y-m-d H:i:s');

    $st = $db->prepare(
        "SELECT COUNT(*) c, COALESCE(SUM(sale),0) sale, COALESCE(SUM(cost),0) cost,
                COALESCE(SUM(profit),0) profit, COALESCE(SUM(commission),0) commission,
                COALESCE(SUM(cargo),0) cargo, COALESCE(SUM(service_fee),0) service_fee,
                COALESCE(SUM(net_kdv),0) net_kdv, COALESCE(SUM(stopaj),0) stopaj
         FROM orders WHERE user_id = ? AND marketplace = ? AND order_date >= ? AND order_date < ?
           AND LOWER(status) NOT IN ('cancelled','returned','unsupplied')"
    );
    $st->execute([$uid, $mk, $from, $to]);
    $o = $st->fetch(PDO::FETCH_ASSOC) ?: [];
    $sale = (float)($o['sale'] ?? 0);
    $cost = (float)($o['cost'] ?? 0);
    $profit = (float)($o['profit'] ?? 0);

    // Saatlik kırılım
    $st = $db->prepare(
        "SELECT CAST(strftime('%H', order_date) AS INTEGER) h, COUNT(*) c,
                COALESCE(SUM(sale),0) sale, COALESCE(SUM(profit),0) profit
         FROM orders WHERE user_id = ? AND marketplace = ? AND order_date >= ? AND order_date < ?
           AND LOWER(status) NOT IN ('cancelled','returned','unsupplied')
         GROUP BY h ORDER BY h"
    );
    $st->execute([$uid, $mk, $from, $to]);
    $hourly = array_fill(0, 24, ['sale' => 0.0, 'profit' => 0.0, 'c' => 0]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $h = max(0, min(23, (int)$r['h']));
        $hourly[$h] = ['sale' => (float)$r['sale'], 'profit' => (float)$r['profit'], 'c' => (int)$r['c']];
    }
    $maxAbs = 1.0;
    foreach ($hourly as $h) $maxAbs = max($maxAbs, abs($h['profit']));

    // Bugünün ürünleri
    $rows = report_product_rows($db, $uid, $mk, $from, $to);
    $top = array_slice($rows, 0, 20);

    $barcodes = array_map(static fn($r) => $r['barcode'], $top);
    $prodInfo = [];
    if ($barcodes) {
        $in = implode(',', array_fill(0, count($barcodes), '?'));
        $st = $db->prepare("SELECT barcode, cost, return_rate, delivery_type, extra_expense FROM products WHERE user_id = ? AND marketplace = ? AND barcode IN ($in)");
        $st->execute(array_merge([$uid, $mk], $barcodes));
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $p) $prodInfo[(string)$p['barcode']] = $p;
    }

    $email = app_user_email($db, $uid);
    app_layout_start('Canlı Performans', '/panel/canli-performans', ['email' => $email]);
    app_page_head('Canlı Performans', 'Bugün · ' . view_date($from, false));
    ?>

    <div class="kpi-grid">
      <div class="kpi is-hero">
        <div class="kpi-label">Bugünkü net kâr</div>
        <div class="kpi-value"><?= view_money($profit) ?></div>
        <div class="kpi-foot"><?= (int)($o['c'] ?? 0) ?> sipariş</div>
      </div>
      <div class="kpi">
        <div class="kpi-label">Ciro</div>
        <div class="kpi-value"><?= view_money($sale) ?></div>
        <div class="kpi-foot">KDV dahil</div>
      </div>
      <div class="kpi">
        <div class="kpi-label">Kâr / Maliyet</div>
        <div class="kpi-value"><?= $cost > 0 ? view_pct($profit / $cost * 100) : '—' ?></div>
        <div class="kpi-foot">maliyet <?= view_money($cost) ?></div>
      </div>
      <div class="kpi">
        <div class="kpi-label">Kâr / Satış</div>
        <div class="kpi-value"><?= $sale > 0 ? view_pct($profit / $sale * 100) : '—' ?></div>
        <div class="kpi-foot">kâr marjı</div>
      </div>
    </div>

    <div class="mcard" style="padding:14px 16px;margin-bottom:14px">
      <div style="font-weight:700;color:#B8431F;font-size:12.5px;margin-bottom:10px">Saatlik kâr</div>
      <div class="hbar-chart">
        <?php for ($h = 0; $h < 24; $h++): $p = $hourly[$h]['profit']; $pct = (int)round(abs($p) / $maxAbs * 100); ?>
          <div class="hbar-col" title="<?= sprintf('%02d:00', $h) ?> · kâr <?= view_money($p) ?> · <?= $hourly[$h]['c'] ?> sipariş">
            <div class="hbar-track">
              <div class="hbar-fill<?= $p < 0 ? ' neg' : '' ?>" style="height:<?= max(2, $pct) ?>%"></div>
            </div>
            <div class="hbar-label"><?= $h % 3 === 0 ? $h : '' ?></div>
          </div>
        <?php endfor; ?>
      </div>
    </div>

    <div class="mcard">
      <div class="mtable-wrap">
        <table class="mtable">
          <thead>
            <tr>
              <th>Ürün</th><th class="num">Maliyet (KDV dahil)</th><th class="num">Kâr</th><th class="num">Marj</th>
              <th class="num">Stok</th><th class="num">İade Oranı</th><th>Teslimat</th><th class="num">Ekstra Gider</th>
            </tr>
          </thead>
          <tbody>
            <?php if (!$top): ?><tr><td colspan="8" style="padding:26px;text-align:center;color:var(--muted)">Bugün henüz sipariş yok.</td></tr><?php endif; ?>
            <?php foreach ($top as $r):
                $info = $prodInfo[$r['barcode']] ?? null;
                $unitCost = $r['qty'] > 0 ? $r['cost'] / $r['qty'] : $r['cost'];
            ?>
              <tr>
                <td style="min-width:240px">
                  <div class="mprod-title"><?= view_e($r['name'] !== '' ? $r['name'] : $r['barcode']) ?></div>
                  <div class="mprod-meta mono"><?= view_e($r['barcode']) ?></div>
                </td>
                <td class="num"><?= view_money($unitCost) ?></td>
                <td class="num"><strong><?= view_money($r['profit']) ?></strong></td>
                <td class="num"><?= $r['sale'] > 0 ? view_pct($r['profit'] / $r['sale'] * 100) : '—' ?></td>
                <td class="num muted">—</td>
                <td class="num"><?= $info && $info['return_rate'] !== null ? view_pct((float)$info['return_rate']) : '—' ?></td>
                <td><?= view_e(match ((string)($info['delivery_type'] ?? 'standart')) {
                    'hizli' => 'Hızlı', 'bugun' => 'Bugün Kargoda', default => 'Standart'
                }) ?></td>
                <td class="num"><?= $info && (float)($info['extra_expense'] ?? 0) > 0 ? view_money((float)$info['extra_expense']) : '—' ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
    <p class="small muted" style="margin-top:10px">
      İade oranı, teslimat tipi ve ekstra gider alanları ürün ayarları fazında eklenecek.
    </p>
    <?php
    app_layout_end();
}
