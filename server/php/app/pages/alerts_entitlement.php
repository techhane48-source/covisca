<?php
declare(strict_types=1);

/*
 * covisca — Uyarı Sayfası (zararına satış) + Hakediş & Desi Kontrolü.
 */

require_once __DIR__ . '/../layout.php';
require_once __DIR__ . '/reports.php';
require_once __DIR__ . '/../../lib/cargo.php';
require_once __DIR__ . '/../../lib/settings.php';

function app_alerts_page(PDO $db): void {
    $uid = app_require_user();
    $mk = 'trendyol';
    [$period, $fromSql, $toSql, $from] = app_report_period();

    $st = $db->prepare(
        "SELECT order_number, order_date, status, sale, cost, commission, cargo, service_fee, net_kdv, stopaj, profit,
                (SELECT COUNT(*) FROM order_lines l WHERE l.order_id = orders.id) AS line_count,
                (SELECT COALESCE(SUM(quantity),0) FROM order_lines l WHERE l.order_id = orders.id) AS qty
         FROM orders
         WHERE user_id = ? AND marketplace = ? AND order_date >= ? AND order_date < ?
           AND LOWER(status) NOT IN ('cancelled','returned','unsupplied') AND profit < 0
         ORDER BY profit ASC"
    );
    $st->execute([$uid, $mk, $fromSql, $toSql]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);

    $totalLoss = 0.0;
    foreach ($rows as $r) $totalLoss += (float)$r['profit'];

    // Minimum kâr marjı eşiği (Ayarlar → Uyarılar)
    $settings = settings_get($db, $uid);
    $threshold = (float)$settings['alert_min_margin'];
    $below = [];
    if ((int)$settings['alert_disabled'] === 0 && $threshold > 0) {
        $st = $db->prepare(
            "SELECT order_number, order_date, sale, profit, margin
             FROM orders
             WHERE user_id = ? AND marketplace = ? AND order_date >= ? AND order_date < ?
               AND LOWER(status) NOT IN ('cancelled','returned','unsupplied')
               AND cost_missing = 0 AND profit >= 0 AND margin < ?
             ORDER BY margin ASC LIMIT 200"
        );
        $st->execute([$uid, $mk, $fromSql, $toSql, $threshold]);
        $below = $st->fetchAll(PDO::FETCH_ASSOC);
    }

    $email = app_user_email($db, $uid);
    app_layout_start('Uyarı Sayfası', '/panel/uyarilar', ['email' => $email]);
    app_page_head('Uyarı Sayfası', view_date($fromSql) . ' – ' . view_date($toSql));
    app_report_tabs('/panel/uyarilar', $period);
    ?>

    <div class="kpi-grid" style="grid-template-columns:repeat(3,minmax(0,1fr))">
      <div class="kpi">
        <div class="kpi-label">Zararına satış</div>
        <div class="kpi-value"><?= count($rows) ?> sipariş</div>
        <div class="kpi-foot">kârı 0'ın altında</div>
      </div>
      <div class="kpi">
        <div class="kpi-label">Eşik altı</div>
        <div class="kpi-value"><?= $threshold > 0 && (int)$settings['alert_disabled'] === 0 ? count($below) . ' sipariş' : 'kapalı' ?></div>
        <div class="kpi-foot"><?= $threshold > 0 ? 'marj < %' . calc_format($threshold) : 'Ayarlar → Uyarılar' ?></div>
      </div>
      <div class="kpi is-hero">
        <div class="kpi-label">Toplam zarar</div>
        <div class="kpi-value"><?= view_money($totalLoss) ?></div>
        <div class="kpi-foot">bu dönemde</div>
      </div>
    </div>

    <div class="mcard">
      <div class="mtable-wrap">
        <table class="mtable">
          <thead>
            <tr>
              <th>Sipariş</th><th>Tarih</th><th class="num">Ürün</th><th class="num">Satış</th><th class="num">Maliyet</th>
              <th class="num">Kargo</th><th class="num">Komisyon</th><th class="num">Net KDV</th><th class="num">Kâr</th>
              <th class="num">Kâr/Maliyet</th><th class="num">Kâr/Satış</th>
            </tr>
          </thead>
          <tbody>
            <?php if (!$rows): ?>
              <tr><td colspan="11" style="padding:26px;text-align:center;color:var(--muted)">Bu dönemde zararına satış yok.</td></tr>
            <?php endif; ?>
            <?php foreach ($rows as $r): $p = (float)$r['profit']; ?>
              <tr>
                <td class="mono"><?= view_e((string)$r['order_number']) ?></td>
                <td><?= view_date((string)$r['order_date'], true) ?></td>
                <td class="num"><?= (int)$r['qty'] ?> adet</td>
                <td class="num"><?= view_money((float)$r['sale']) ?></td>
                <td class="num"><?= view_money((float)$r['cost']) ?></td>
                <td class="num"><?= view_money((float)$r['cargo']) ?></td>
                <td class="num"><?= view_money((float)$r['commission']) ?></td>
                <td class="num"><?= view_money((float)$r['net_kdv']) ?></td>
                <td class="num"><strong style="color:#9F1239"><?= view_money($p) ?></strong></td>
                <td class="num"><?= (float)$r['cost'] > 0 ? view_pct($p / (float)$r['cost'] * 100) : '—' ?></td>
                <td class="num"><?= (float)$r['sale'] > 0 ? view_pct($p / (float)$r['sale'] * 100) : '—' ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>

    <?php if ($threshold > 0 && (int)$settings['alert_disabled'] === 0): ?>
      <div class="card" style="margin-top:14px">
        <div class="card-head"><h3>Eşik altı siparişler · marj &lt; %<?= calc_format($threshold) ?></h3></div>
        <div class="table-wrap">
          <table class="data">
            <thead><tr><th>Sipariş</th><th>Tarih</th><th class="num">Satış</th><th class="num">Kâr</th><th class="num">Marj</th></tr></thead>
            <tbody>
              <?php if (!$below): ?><tr><td colspan="5" class="muted" style="padding:22px;text-align:center">Eşik altında sipariş yok.</td></tr><?php endif; ?>
              <?php foreach ($below as $r): ?>
                <tr>
                  <td class="mono"><?= view_e((string)$r['order_number']) ?></td>
                  <td><?= view_date((string)$r['order_date'], true) ?></td>
                  <td class="num"><?= view_money((float)$r['sale']) ?></td>
                  <td class="num"><?= view_money((float)$r['profit']) ?></td>
                  <td class="num"><span class="badge warn"><?= view_pct((float)$r['margin']) ?></span></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>
    <?php endif; ?>
    <?php
    app_layout_end();
}

function app_entitlement_page(PDO $db): void {
    $uid = app_require_user();
    $mk = 'trendyol';
    [$period, $fromSql, $toSql, $from] = app_report_period();

    $rates = cargo_rates_load($db, $uid, $mk);

    // Sipariş bazında: ilk satırın barkodu + ürün desisi
    $st = $db->prepare(
        "SELECT o.id, o.order_number, o.order_date, o.desi, o.cargo, o.cargo_source, o.sale,
                (SELECT l.barcode FROM order_lines l WHERE l.order_id = o.id LIMIT 1) AS barcode,
                (SELECT p.desi FROM products p JOIN order_lines l ON l.barcode = p.barcode
                   WHERE l.order_id = o.id AND p.user_id = o.user_id AND p.marketplace = o.marketplace LIMIT 1) AS pdesi
         FROM orders o
         WHERE o.user_id = ? AND o.marketplace = ? AND o.order_date >= ? AND o.order_date < ?
           AND LOWER(o.status) NOT IN ('cancelled','returned','unsupplied')
         ORDER BY o.order_date DESC"
    );
    $st->execute([$uid, $mk, $fromSql, $toSql]);
    $orders = $st->fetchAll(PDO::FETCH_ASSOC);

    $overCargo = [];
    $desiDiff = [];
    foreach ($orders as $o) {
        $fee = (float)$o['cargo'];
        $estimate = null;
        if ($o['pdesi'] !== null && (float)$o['pdesi'] > 0) {
            $estimate = cargo_fee_estimate((float)$o['pdesi'], (float)$o['sale'], null, $rates);
        }
        if (($o['cargo_source'] ?? '') === 'fatura' && $estimate !== null && $fee > (float)$estimate['fee'] + 0.5) {
            $overCargo[] = [
                'order_number' => (string)$o['order_number'],
                'order_date' => (string)$o['order_date'],
                'barcode' => (string)($o['barcode'] ?? ''),
                'desi' => $o['pdesi'] !== null ? (float)$o['pdesi'] : null,
                'invoice' => $fee,
                'estimate' => (float)$estimate['fee'],
                'diff' => $fee - (float)$estimate['fee'],
            ];
        }
        if ($o['desi'] !== null && $o['pdesi'] !== null && (float)$o['desi'] > (float)$o['pdesi'] + 0.01) {
            $desiDiff[] = [
                'order_number' => (string)$o['order_number'],
                'order_date' => (string)$o['order_date'],
                'barcode' => (string)($o['barcode'] ?? ''),
                'trendyol' => (float)$o['desi'],
                'product' => (float)$o['pdesi'],
                'diff' => (float)$o['desi'] - (float)$o['pdesi'],
            ];
        }
    }
    usort($overCargo, static fn($a, $b) => $b['diff'] <=> $a['diff']);
    usort($desiDiff, static fn($a, $b) => $b['diff'] <=> $a['diff']);

    $overTotal = 0.0;
    foreach ($overCargo as $r) $overTotal += $r['diff'];

    $email = app_user_email($db, $uid);
    app_layout_start('Hakediş & Desi Kontrolü', '/panel/hakedis-desi', ['email' => $email]);
    app_page_head('Hakediş & Desi Kontrolü', view_date($fromSql) . ' – ' . view_date($toSql));
    app_report_tabs('/panel/hakedis-desi', $period);
    ?>

    <div class="kpi-grid" style="grid-template-columns:repeat(3,minmax(0,1fr))">
      <div class="kpi">
        <div class="kpi-label">Fazla kargo faturası</div>
        <div class="kpi-value"><?= count($overCargo) ?></div>
        <div class="kpi-foot"><?= view_money($overTotal) ?> fazla kesilmiş</div>
      </div>
      <div class="kpi">
        <div class="kpi-label">Desi farkı</div>
        <div class="kpi-value"><?= count($desiDiff) ?></div>
        <div class="kpi-foot">Trendyol desisi ürün desisinden yüksek</div>
      </div>
      <div class="kpi">
        <div class="kpi-label">İncelenen sipariş</div>
        <div class="kpi-value"><?= count($orders) ?></div>
        <div class="kpi-foot">dönem içi aktif sipariş</div>
      </div>
    </div>

    <div class="card" style="margin-bottom:14px">
      <div class="card-head"><h3>Fazla Kargo Faturası</h3></div>
      <div class="table-wrap">
        <table class="data">
          <thead><tr><th>Sipariş</th><th>Tarih</th><th>Barkod</th><th class="num">Desi</th><th class="num">Fatura</th><th class="num">Tahmin</th><th class="num">Fark</th></tr></thead>
          <tbody>
            <?php if (!$overCargo): ?><tr><td colspan="7" class="muted" style="padding:22px;text-align:center">Fazla kargo faturası bulunmuyor.</td></tr><?php endif; ?>
            <?php foreach ($overCargo as $r): ?>
              <tr>
                <td class="mono"><?= view_e($r['order_number']) ?></td>
                <td><?= view_date($r['order_date'], true) ?></td>
                <td class="mono"><?= view_e($r['barcode']) ?></td>
                <td class="num"><?= $r['desi'] !== null ? calc_format($r['desi']) : '—' ?></td>
                <td class="num"><?= view_money($r['invoice']) ?></td>
                <td class="num"><?= view_money($r['estimate']) ?></td>
                <td class="num"><strong style="color:#9F1239"><?= view_money($r['diff']) ?></strong></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>

    <div class="card">
      <div class="card-head"><h3>Desi Farkı</h3></div>
      <div class="table-wrap">
        <table class="data">
          <thead><tr><th>Sipariş</th><th>Tarih</th><th>Barkod</th><th class="num">Trendyol desi</th><th class="num">Ürün desi</th><th class="num">Fark</th></tr></thead>
          <tbody>
            <?php if (!$desiDiff): ?><tr><td colspan="6" class="muted" style="padding:22px;text-align:center">Desi farkı bulunmuyor.</td></tr><?php endif; ?>
            <?php foreach ($desiDiff as $r): ?>
              <tr>
                <td class="mono"><?= view_e($r['order_number']) ?></td>
                <td><?= view_date($r['order_date'], true) ?></td>
                <td class="mono"><?= view_e($r['barcode']) ?></td>
                <td class="num"><?= calc_format($r['trendyol']) ?></td>
                <td class="num"><?= calc_format($r['product']) ?></td>
                <td class="num"><strong><?= calc_format($r['diff']) ?></strong></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
    <?php
    app_layout_end();
}
