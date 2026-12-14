<?php
declare(strict_types=1);

/*
 * covisca — Kampanyalar (promosyon özeti) + Kampanya Kârlılık Analizi.
 * Melontik'teki iki ekran: /promotion-profitability-analysis/campaign-profitability-analysis
 * (özet) ve /reports/offer-profitability-analysis (detay: "Detayları Gör").
 */

require_once __DIR__ . '/../layout.php';
require_once __DIR__ . '/../../lib/campaigns.php';
require_once __DIR__ . '/../../lib/prodphoto.php';
require_once __DIR__ . '/../../lib/how_modal.php';
require_once __DIR__ . '/reports.php';

function campaigns_base_url(): string {
    return '/panel/promosyon/kampanyalar';
}

function app_campaigns_page(PDO $db): void {
    $uid = app_require_user();
    app_require_feature('promo.tools');
    [$period, $fromSql, $toSql] = app_report_period();
    $rep = campaign_report($db, $uid, $fromSql, $toSql);
    $rows = $rep['rows'];
    $tot = $rep['totals'];

    $q = trim((string)($_GET['q'] ?? ''));
    if ($q !== '') {
        $rows = array_values(array_filter($rows, static fn($r) => mb_stripos($r['name'], $q) !== false));
    }

    if (isset($_GET['export'])) {
        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                $r['name'], round((float)$r['profit'], 2), round((float)$r['sale'], 2), round((float)$r['cost'], 2),
                round((float)$r['gross'], 2), round((float)$r['discount'], 2), (int)$r['qty'], (int)$r['orders'], (int)$r['products'],
                round((float)$r['profit_rate_sale'], 2), round((float)$r['profit_rate_cost'], 2), round((float)$r['discount_rate'], 2),
            ];
        }
        report_xlsx('covisca-kampanyalar.xlsx',
            ['Kampanya', 'Kâr', 'Satış', 'Maliyet', 'Brüt Ciro', 'İndirim', 'Adet', 'Sipariş', 'Ürün Çeşidi', 'Kâr Marjı %', 'Kâr Oranı %', 'İndirim Oranı %'], $out, 'Kampanyalar');
    }

    $email = app_user_email($db, $uid);
    app_layout_start('Kampanyalar', campaigns_base_url(), ['email' => $email]);
    app_page_head('Kampanyalar', view_date_range($fromSql, $toSql) . ' · ' . count($rows) . ' kampanya',
        '<a class="btn btn-ghost btn-sm" href="' . view_e(view_url(campaigns_base_url(), ['period' => $period, 'q' => $q, 'export' => 1])) . '">Raporu İndir</a>');
    app_report_date_filters(campaigns_base_url(), $period, ['q' => $q]);
    ?>
    <form class="card" method="get" action="<?= view_e(campaigns_base_url()) ?>" style="display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap;margin-bottom:14px">
      <input type="hidden" name="period" value="<?= view_e($period) ?>">
      <div class="field" style="margin:0;min-width:280px">
        <label for="q">Kampanya</label>
        <input class="input" id="q" name="q" value="<?= view_e($q) ?>" placeholder="Kampanya adı">
      </div>
      <button class="btn" type="submit">Filtrele</button>
      <a class="btn btn-ghost" href="<?= view_e(campaigns_base_url()) ?>">Temizle</a>
    </form>

    <div class="kpi-grid">
      <div class="kpi"><div class="kpi-label">Kâr</div><div class="kpi-value"><?= view_money($tot['profit']) ?></div><div class="kpi-foot">kampanya toplamı <?= how_button(['price' => (float)$tot['gross'], 'cost' => (float)$tot['cost'], 'cargo' => 0, 'reklam' => (float)$tot['discount'], 'kar' => (float)$tot['profit'], 'title' => 'Kampanya toplamı', 'lab' => 'Kampanya net kârı']) ?></div></div>
      <div class="kpi"><div class="kpi-label">Satış</div><div class="kpi-value"><?= view_money($tot['sale']) ?></div><div class="kpi-foot"><?= (int)$tot['qty'] ?> adet</div></div>
      <div class="kpi"><div class="kpi-label">Brüt ciro</div><div class="kpi-value"><?= view_money($tot['gross']) ?></div><div class="kpi-foot">indirim öncesi</div></div>
      <div class="kpi"><div class="kpi-label">İndirim</div><div class="kpi-value"><?= view_money($tot['discount']) ?></div><div class="kpi-foot"><?= $tot['gross'] > 0 ? view_pct($tot['discount'] / $tot['gross'] * 100) : '—' ?></div></div>
    </div>

    <div class="mcard">
      <div class="mtable-wrap">
        <table class="mtable">
          <thead>
            <tr><th>Kampanya</th><th class="num">Kâr</th><th class="num">Satış</th><th class="num">Maliyet</th><th class="num">Brüt Ciro</th><th class="num">İndirim</th><th class="num">Adet</th><th class="num">Sipariş</th><th class="num">Ürün</th><th class="num">Kâr Marjı</th><th class="num">Kâr Oranı</th><th></th></tr>
          </thead>
          <tbody>
            <?php if (!$rows): ?>
              <tr><td colspan="12" style="padding:26px;text-align:center;color:var(--muted)">Bu dönemde kampanya indirimi yok.</td></tr>
            <?php endif; ?>
            <?php foreach ($rows as $r): ?>
              <tr>
                <td style="min-width:260px"><div class="mprod-title"><?= view_e($r['name']) ?></div></td>
                <td class="num"><strong><?= view_money($r['profit']) ?></strong> <?= how_button(['price' => (float)$r['gross'], 'cost' => (float)$r['cost'], 'cargo' => 0, 'reklam' => (float)$r['discount'], 'kar' => (float)$r['profit'], 'title' => (string)$r['name'], 'size' => 'Kampanya özeti', 'lab' => 'Kampanya net kârı']) ?></td>
                <td class="num"><?= view_money($r['sale']) ?></td>
                <td class="num"><?= view_money($r['cost']) ?></td>
                <td class="num"><?= view_money($r['gross']) ?></td>
                <td class="num"><?= view_money($r['discount']) ?></td>
                <td class="num"><?= (int)$r['qty'] ?></td>
                <td class="num"><?= (int)$r['orders'] ?></td>
                <td class="num"><?= (int)$r['products'] ?></td>
                <td class="num"><?= view_pct($r['profit_rate_sale']) ?></td>
                <td class="num"><?= view_pct($r['profit_rate_cost']) ?></td>
                <td class="num"><a class="btn btn-ghost btn-sm" href="<?= view_e(view_url('/panel/rapor/kampanya-karlilik', ['period' => $period, 'kampanya' => $r['name']])) ?>">Detayları Gör</a></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
    <?php
    echo how_modal_html();
    echo how_modal_js();
    app_layout_end();
}

function app_campaign_detail_page(PDO $db): void {
    $uid = app_require_user();
    app_require_feature('reports.advanced');
    [$period, $fromSql, $toSql] = app_report_period();
    $name = trim((string)($_GET['kampanya'] ?? ''));

    if ($name === '') {
        header('Location: ' . campaigns_base_url());
        exit;
    }

    $det = campaign_detail($db, $uid, $fromSql, $toSql, $name);
    $rows = $det['rows'];
    $tot = $det['totals'];

    if (isset($_GET['export'])) {
        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                $r['barcode'], $r['title'], $r['product_id'], calc_format($r['profit']), calc_format($r['sale']),
                calc_format($r['cost']), calc_format($r['gross']), calc_format($r['discount']), (int)$r['qty'],
                $r['sale'] > 0 ? calc_format($r['profit'] / $r['sale'] * 100) : '0,00',
                $r['cost'] > 0 ? calc_format($r['profit'] / $r['cost'] * 100) : '0,00',
            ];
        }
        report_csv('covisca-kampanya-detay.csv',
            ['Barkod', 'Ürün', 'Ürün ID', 'Kâr', 'Satış', 'Maliyet', 'Brüt Ciro', 'İndirim', 'Adet', 'Kâr Marjı %', 'Kâr Oranı %'], $out);
    }

    $email = app_user_email($db, $uid);
    app_layout_start('Kampanya Detayı', '/panel/rapor/kampanya-karlilik', ['email' => $email]);
    app_page_head($name, view_date_range($fromSql, $toSql) . ' · ' . $det['orders'] . ' sipariş · ' . count($rows) . ' ürün',
        '<a class="btn btn-ghost btn-sm" href="' . view_e(view_url('/panel/rapor/kampanya-karlilik', ['period' => $period, 'kampanya' => $name, 'export' => 1])) . '">Raporu İndir</a>');
    app_report_date_filters('/panel/rapor/kampanya-karlilik', $period, ['kampanya' => $name]);
    ?>
    <div class="kpi-grid">
      <div class="kpi"><div class="kpi-label">Kâr</div><div class="kpi-value"><?= view_money($tot['profit']) ?></div><div class="kpi-foot"><?= $tot['sale'] > 0 ? view_pct($tot['profit'] / $tot['sale'] * 100) : '—' ?> marj · <?= how_button(['price' => (float)$tot['gross'], 'cost' => (float)$tot['cost'], 'cargo' => 0, 'reklam' => (float)$tot['discount'], 'kar' => (float)$tot['profit'], 'title' => 'Kampanya toplamı', 'lab' => 'Kampanya net kârı']) ?></div></div>
      <div class="kpi"><div class="kpi-label">Satış</div><div class="kpi-value"><?= view_money($tot['sale']) ?></div><div class="kpi-foot"><?= (int)$tot['qty'] ?> adet</div></div>
      <div class="kpi"><div class="kpi-label">Maliyet</div><div class="kpi-value"><?= view_money($tot['cost']) ?></div></div>
      <div class="kpi"><div class="kpi-label">İndirim</div><div class="kpi-value"><?= view_money($tot['discount']) ?></div><div class="kpi-foot"><?= $tot['gross'] > 0 ? view_pct($tot['discount'] / $tot['gross'] * 100) : '—' ?> / brüt</div></div>
    </div>

    <div class="mcard">
      <div class="mtable-wrap">
        <table class="mtable">
          <thead>
            <tr><th>Ürün</th><th class="num">Kâr</th><th class="num">Satış</th><th class="num">Maliyet</th><th class="num">Brüt Ciro</th><th class="num">İndirim</th><th class="num">Adet</th><th class="num">Kâr Marjı</th><th class="num">Kâr Oranı</th></tr>
          </thead>
          <tbody>
            <?php if (!$rows): ?><tr><td colspan="9" style="padding:26px;text-align:center;color:var(--muted)">Kayıt yok.</td></tr><?php endif; ?>
            <?php $imgMap = products_image_map($db, $uid, 'trendyol', array_column($rows, 'barcode')); ?>
            <?php foreach ($rows as $r): ?>
              <tr>
                <td style="min-width:280px">
                  <div class="pcell"><?= prod_img($imgMap[(string)$r['barcode']] ?? '', mb_substr($r['title'] !== '' ? $r['title'] : $r['barcode'], 0, 1)) ?><div>
                  <div class="mprod-title"><?= view_e($r['title'] !== '' ? $r['title'] : $r['barcode']) ?></div>
                  <div class="mprod-meta mono"><?= view_e($r['barcode']) ?> · ID <?= view_e($r['product_id']) ?></div>
                  </div></div>
                </td>
                <td class="num"><strong><?= view_money($r['profit']) ?></strong> <?= how_button(['price' => (float)$r['gross'], 'cost' => (float)$r['cost'], 'cargo' => 0, 'reklam' => (float)$r['discount'], 'kar' => (float)$r['profit'], 'title' => (string)($r['title'] !== '' ? $r['title'] : $r['barcode']), 'size' => 'Kampanya · ' . (int)$r['qty'] . ' adet', 'barcode' => (string)$r['barcode'], 'foto' => (string)($imgMap[(string)$r['barcode']] ?? ''), 'lab' => 'Kampanya net kârı']) ?></td>
                <td class="num"><?= view_money($r['sale']) ?></td>
                <td class="num"><?= view_money($r['cost']) ?></td>
                <td class="num"><?= view_money($r['gross']) ?></td>
                <td class="num"><?= view_money($r['discount']) ?></td>
                <td class="num"><?= (int)$r['qty'] ?></td>
                <td class="num"><?= $r['sale'] > 0 ? view_pct($r['profit'] / $r['sale'] * 100) : '—' ?></td>
                <td class="num"><?= $r['cost'] > 0 ? view_pct($r['profit'] / $r['cost'] * 100) : '—' ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
    <?php
    echo how_modal_html();
    echo how_modal_js();
    app_layout_end();
}
