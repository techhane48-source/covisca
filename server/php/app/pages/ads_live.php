<?php
declare(strict_types=1);

/*
 * covisca — Reklam Kârlılık Analizi + Canlı Performans.
 */

require_once __DIR__ . '/../layout.php';
require_once __DIR__ . '/reports.php';
require_once __DIR__ . '/../../lib/finance.php';
require_once __DIR__ . '/../../lib/reports.php';
require_once __DIR__ . '/../../lib/products.php';
require_once __DIR__ . '/../../lib/csv.php';
require_once __DIR__ . '/../../lib/recalc.php';
require_once __DIR__ . '/../../lib/prodphoto.php';
require_once __DIR__ . '/../../lib/how_modal.php';
require_once __DIR__ . '/../../lib/settings.php';
require_once __DIR__ . '/../../lib/integration.php';
require_once __DIR__ . '/../../lib/sync_run.php';

function app_report_ads_page(PDO $db): void {
    $uid = app_require_user();
    app_require_feature('reports.advanced');
    $mk = 'trendyol';
    [$period, $fromSql, $toSql, $from] = app_report_period();

    $st = $db->prepare(
        "SELECT transaction_type, COALESCE(SUM(debt),0) d, COUNT(*) c
         FROM finance_items
         WHERE user_id = ? AND marketplace = ? AND transaction_date >= ? AND transaction_date < ? AND bucket = 'ads'
         GROUP BY transaction_type ORDER BY d DESC"
    );
    [$finFrom, $finTo] = finance_utc_bounds($fromSql, $toSql);
    $st->execute([$uid, $mk, $finFrom, $finTo]);
    $types = $st->fetchAll(PDO::FETCH_ASSOC);

    $ads = 0.0;
    foreach ($types as $t) $ads += (float)$t['d'];

    // Melontik birebir: satış = maliyeti TAM olan siparişlerin cirosu (ürün raporuyla aynı küme),
    // kâr = tüm siparişlerin kârı (maliyeti eksiklerde zaten 0).
    $st = $db->prepare(
        "SELECT
            (SELECT COUNT(*) FROM orders WHERE user_id = ? AND marketplace = ? AND order_date >= ? AND order_date < ?
                AND LOWER(status) NOT IN ('cancelled','unsupplied')) c,
            (SELECT COALESCE(SUM(sale),0) FROM orders WHERE user_id = ? AND marketplace = ? AND order_date >= ? AND order_date < ?
                AND LOWER(status) NOT IN ('cancelled','unsupplied')) sale,
            (SELECT COALESCE(SUM(profit),0) FROM orders WHERE user_id = ? AND marketplace = ? AND order_date >= ? AND order_date < ?
                AND LOWER(status) NOT IN ('cancelled','unsupplied')) profit"
    );
    $st->execute([$uid, $mk, $fromSql, $toSql, $uid, $mk, $fromSql, $toSql, $uid, $mk, $fromSql, $toSql]);
    $o = $st->fetch(PDO::FETCH_ASSOC) ?: ['c' => 0, 'sale' => 0, 'profit' => 0];
    $sale = (float)$o['sale'];
    $profit = (float)$o['profit'];

    $email = app_user_email($db, $uid);
    app_layout_start('Reklam Kârlılık Analizi', '/panel/rapor/reklam-karlilik', ['email' => $email]);
    app_page_head('Reklam Kârlılık Analizi', view_date_range($fromSql, $toSql));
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
        <div class="kpi-foot">reklam hariç · tüm siparişler <?= how_button(['price' => $sale, 'cost' => max(0.0, $sale - $profit), 'cargo' => 0, 'kar' => $profit, 'title' => 'Dönem toplam kârı', 'size' => view_date_range($fromSql, $toSql), 'lab' => 'Toplam net kâr']) ?></div>
      </div>
      <div class="kpi is-hero">
        <div class="kpi-label">Reklam / Satış</div>
        <div class="kpi-value"><?= $sale > 0 ? view_pct($ads / $sale * 100) : '—' ?></div>
        <div class="kpi-foot">Reklam / Kâr <?= $profit > 0 ? view_pct($ads / $profit * 100) : '—' ?></div>
      </div>
    </div>

    <?php if ($types): $maxD = 0.0; foreach ($types as $t0) { $maxD = max($maxD, (float)$t0['d']); } ?>
    <div class="card" style="margin-bottom:14px">
      <div class="card-head"><h3>Reklam gider dağılımı</h3><span class="spacer"></span><span class="badge info">ACOS / ROAS</span></div>
      <?php foreach ($types as $t): $w = $maxD > 0 ? max(4.0, (float)$t['d'] / $maxD * 100) : 0.0; ?>
        <div class="hbar-row"><span><?= view_e((string)$t['transaction_type']) ?></span><div class="hbar-track"><div class="hbar-fill" style="width:<?= calc_format($w) ?>%"></div></div><b class="num"><?= view_money((float)$t['d']) ?></b></div>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>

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
    echo how_modal_html();
    echo how_modal_js();
    app_layout_end();
}

function app_live_page(PDO $db): void {
    $uid = app_require_user();
    $mk = 'trendyol';

    $tz = new DateTimeZone('Europe/Istanbul');
    $now = new DateTimeImmutable('now', $tz);
    $from = $now->setTime(0, 0)->format('Y-m-d H:i:s');
    $to = $now->add(new DateInterval('P1D'))->setTime(0, 0)->format('Y-m-d H:i:s'); // gün sonu (tamamı)
    $yFrom = $now->modify('-1 day')->setTime(0, 0)->format('Y-m-d H:i:s');
    $yTo = $from;

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        if (!csrf_valid($_POST['_csrf'] ?? null)) {
            flash_set('bad', 'Oturum doğrulaması başarısız.');
            header('Location: /panel/canli-performans');
            exit;
        }
        $action = (string)($_POST['action'] ?? '');

        if ($action === 'cost') {
            $barcode = trim((string)($_POST['barcode'] ?? ''));
            $raw = trim((string)($_POST['cost'] ?? ''));
            $cost = $raw !== '' ? csv_parse_number($raw) : null;
            if ($barcode === '' || $cost === null || $cost < 0) {
                flash_set('bad', 'Geçerli bir maliyet girin.');
            } else {
                $up = $db->prepare("UPDATE products SET cost = ?, updated_at = datetime('now') WHERE user_id = ? AND marketplace = ? AND barcode = ?");
                $up->execute([$cost, $uid, $mk, $barcode]);
                if ($up->rowCount() > 0) {
                    // Bugünkü siparişler yeni maliyetle hesaplansın; geçmiş siparişler eski geçmişte kalır.
                    cost_history_record($db, $uid, $mk, $barcode, $cost, $from);
                    $q = $db->prepare("SELECT DISTINCT o.order_number FROM orders o JOIN order_lines l ON l.order_id = o.id
                        WHERE o.user_id = ? AND o.marketplace = ? AND o.order_date >= ? AND o.order_date < ? AND l.barcode = ?");
                    $q->execute([$uid, $mk, $from, $to, $barcode]);
                    $nums = $q->fetchAll(PDO::FETCH_COLUMN);
                    if ($nums) orders_recalculate($db, $uid, $mk, settings_get($db, $uid), $nums);
                    flash_set('ok', 'Maliyet güncellendi: ' . $barcode . ' · ' . calc_format($cost) . ' ₺');
                } else {
                    flash_set('bad', 'Ürün bulunamadı: ' . $barcode);
                }
            }
            header('Location: /panel/canli-performans');
            exit;
        }

        if ($action === 'sync') {
            $creds = integration_credentials($db, $uid, $mk);
            $st = $db->prepare("SELECT id FROM integrations WHERE user_id = ? AND marketplace = ? AND status = 'ok' ORDER BY id DESC LIMIT 1");
            $st->execute([$uid, $mk]);
            $iid = (int)$st->fetchColumn();
            if ($creds === null || $iid <= 0) {
                flash_set('bad', 'Trendyol entegrasyonu bulunamadı.');
            } else {
                $res = sync_trendyol($db, $uid, $creds, $iid, null, ['products' => false, 'windows' => 1, 'invoices' => false]);
                flash_set(!empty($res['ok']) ? 'ok' : 'bad', !empty($res['ok'])
                    ? 'Veriler güncellendi · ' . (int)($res['orders'] ?? 0) . ' sipariş işlendi.'
                    : 'Senkron başarısız: ' . (string)($res['error'] ?? 'bilinmeyen hata'));
            }
            header('Location: /panel/canli-performans');
            exit;
        }
    }

    if (isset($_GET['export'])) {
        $st = $db->prepare("SELECT order_number, package_id, order_date, status, sale, cost, extra_expense, commission, cargo,
                                   service_fee, net_kdv, stopaj, profit, margin, cost_missing
                            FROM orders WHERE user_id = ? AND marketplace = ? AND order_date >= ? AND order_date < ?
                              AND LOWER(status) NOT IN ('cancelled','unsupplied')
                            ORDER BY order_date DESC, id DESC");
        $st->execute([$uid, $mk, $from, $to]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[] = [
                (string)$r['order_number'], (string)$r['package_id'], (string)$r['order_date'], (string)$r['status'],
                round((float)$r['sale'], 2), round((float)$r['cost'], 2), round((float)($r['extra_expense'] ?? 0), 2),
                round((float)$r['commission'], 2), round((float)$r['cargo'], 2), round((float)$r['service_fee'], 2),
                round((float)$r['net_kdv'], 2), round((float)$r['stopaj'], 2),
                (int)$r['cost_missing'] === 1 ? 'Hesaplanamadı' : round((float)$r['profit'], 2),
                (int)$r['cost_missing'] === 1 ? '' : round((float)$r['margin'], 2),
            ];
        }
        report_xlsx('covisca-canli-performans.xlsx',
            ['Sipariş No', 'Paket', 'Tarih', 'Durum', 'Satış', 'Maliyet', 'Ek ürün maliyeti', 'Komisyon', 'Kargo', 'Hizmet Bedeli', 'Net KDV', 'Stopaj', 'Kâr', 'Marj %'], $out, 'Canlı Performans');
    }

    // Melontik "günlük finans raporu": satış/maliyet yalnız maliyeti TAM siparişlerden,
    // kâr tüm siparişlerden (maliyeti eksiklerde 0). İade/iade edilmiş siparişler DAHİL, iptal hariç.
    $aggSql = "SELECT COUNT(*) c, COALESCE(SUM(sale),0) sale, COALESCE(SUM(CASE WHEN cost_missing = 0 THEN cost END),0) cost,
                COALESCE(SUM(extra_expense),0) extra_expense,
                COALESCE(SUM(CASE WHEN cost_missing = 0 THEN profit END),0) profit, COALESCE(SUM(commission),0) commission,
                COALESCE(SUM(cargo),0) cargo, COALESCE(SUM(service_fee),0) service_fee,
                COALESCE(SUM(net_kdv),0) net_kdv, COALESCE(SUM(stopaj),0) stopaj,
                COALESCE(SUM(discount),0) discount, COALESCE(SUM(return_count),0) ret,
                COALESCE(SUM(CASE WHEN cost_missing = 1 THEN 1 ELSE 0 END),0) missing_count,
                COALESCE(SUM(CASE WHEN cost_missing = 1 THEN sale ELSE 0 END),0) missing_sale
         FROM orders WHERE user_id = ? AND marketplace = ? AND order_date >= ? AND order_date < ?
           AND LOWER(status) NOT IN ('cancelled','unsupplied')";
    $st = $db->prepare($aggSql);
    $st->execute([$uid, $mk, $from, $to]);
    $o = $st->fetch(PDO::FETCH_ASSOC) ?: [];
    $st->execute([$uid, $mk, $yFrom, $yTo]);
    $yo = $st->fetch(PDO::FETCH_ASSOC) ?: [];

    $sale = (float)($o['sale'] ?? 0);
    $cost = (float)($o['cost'] ?? 0);
    $profit = (float)($o['profit'] ?? 0);

    // Bugünün reklam/ceza giderleri (finans defteri)
    $st = $db->prepare("SELECT bucket, COALESCE(SUM(debt),0) d FROM finance_items
        WHERE user_id = ? AND marketplace = ? AND transaction_date >= ? AND transaction_date < ?
          AND bucket IN ('ads','penalty','other') GROUP BY bucket");
    [$finFrom, $finTo] = finance_utc_bounds($from, $to);
    $st->execute([$uid, $mk, $finFrom, $finTo]);
    $fin = ['ads' => 0.0, 'penalty' => 0.0, 'other' => 0.0];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $fin[(string)$r['bucket']] = (float)$r['d'];

    // Saatlik KÜMÜLATİF kâr (bugün ve dün)
    $hourSql = "SELECT CAST(strftime('%H', order_date) AS INTEGER) h, COALESCE(SUM(profit),0) profit
         FROM orders WHERE user_id = ? AND marketplace = ? AND order_date >= ? AND order_date < ?
           AND LOWER(status) NOT IN ('cancelled','unsupplied')
         GROUP BY h ORDER BY h";
    $hs = $db->prepare($hourSql);
    $todayH = array_fill(0, 24, 0.0);
    $yestH = array_fill(0, 24, 0.0);
    $hs->execute([$uid, $mk, $from, $to]);
    foreach ($hs->fetchAll(PDO::FETCH_ASSOC) as $r) $todayH[max(0, min(23, (int)$r['h']))] = (float)$r['profit'];
    $hs->execute([$uid, $mk, $yFrom, $yTo]);
    foreach ($hs->fetchAll(PDO::FETCH_ASSOC) as $r) $yestH[max(0, min(23, (int)$r['h']))] = (float)$r['profit'];
    // Kümülatif
    $curT = 0.0; $curY = 0.0;
    $hourly = [];
    for ($h = 0; $h < 24; $h++) {
        $curT += $todayH[$h];
        $curY += $yestH[$h];
        $hourly[$h] = ['today' => $curT, 'yesterday' => $curY];
    }
    $maxAbs = 1.0;
    foreach ($hourly as $h) $maxAbs = max($maxAbs, abs($h['today']), abs($h['yesterday']));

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

    $yProfit = (float)($yo['profit'] ?? 0);
    $ySale = (float)($yo['sale'] ?? 0);
    $dProfitPct = $yProfit != 0.0 ? ($profit - $yProfit) / abs($yProfit) * 100 : null;
    $dSalePct = $ySale != 0.0 ? ($sale - $ySale) / abs($ySale) * 100 : null;

    $email = app_user_email($db, $uid);
    app_layout_start('Canlı Performans', '/panel/canli-performans', ['email' => $email]);
    app_page_head('Canlı Performans', 'Bugün · ' . view_date($from, false),
        '<form method="post" action="/panel/canli-performans" style="display:inline">'
        . csrf_field()
        . '<input type="hidden" name="action" value="sync">'
        . '<button class="btn btn-ghost btn-sm" type="submit">Verileri Güncelle</button></form> '
        . '<a class="btn btn-ghost btn-sm" href="' . view_e(view_url('/panel/canli-performans', ['export' => 1])) . '">Rapor İndir</a>');
    flash_render();
    ?>

    <div class="kpi-grid">
      <div class="kpi is-hero">
        <div class="kpi-label">Bugünkü net kâr</div>
        <div class="kpi-value"><?= view_money($profit) ?></div>
        <div class="kpi-foot"><?= (int)($o['c'] ?? 0) ?> sipariş · dün <?= view_money($yProfit) ?>
          <?= $dProfitPct !== null ? '(' . ($dProfitPct >= 0 ? '+' : '') . view_pct($dProfitPct) . ')' : '' ?></div>
      </div>
      <div class="kpi">
        <div class="kpi-label">Ciro</div>
        <div class="kpi-value"><?= view_money($sale) ?></div>
        <div class="kpi-foot">dün <?= view_money($ySale) ?>
          <?= $dSalePct !== null ? '(' . ($dSalePct >= 0 ? '+' : '') . view_pct($dSalePct) . ')' : '' ?></div>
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

    <div class="card" style="margin-bottom:14px">
      <div class="card-head"><h3>Günlük finans</h3><span class="small muted" style="margin-left:auto">iptal hariç · maliyeti eksik siparişler satışa girmez</span></div>
      <div class="table-wrap"><table class="data">
        <tbody>
          <tr><td>Satış</td><td class="num"><?= view_money($sale) ?></td></tr>
          <tr><td>Maliyet</td><td class="num">-<?= view_money($cost) ?></td></tr>
          <tr><td>Ekstra gider</td><td class="num">-<?= view_money((float)($o['extra_expense'] ?? 0)) ?></td></tr>
          <tr><td>Komisyon</td><td class="num">-<?= view_money((float)($o['commission'] ?? 0)) ?></td></tr>
          <tr><td>Kargo</td><td class="num">-<?= view_money((float)($o['cargo'] ?? 0)) ?></td></tr>
          <tr><td>Hizmet bedeli</td><td class="num">-<?= view_money((float)($o['service_fee'] ?? 0)) ?></td></tr>
          <tr><td>Net KDV</td><td class="num">-<?= view_money((float)($o['net_kdv'] ?? 0)) ?></td></tr>
          <tr><td>Stopaj</td><td class="num">-<?= view_money((float)($o['stopaj'] ?? 0)) ?></td></tr>
          <tr><td>Reklam</td><td class="num">-<?= view_money($fin['ads']) ?></td></tr>
          <tr><td>Ceza</td><td class="num">-<?= view_money($fin['penalty']) ?></td></tr>
          <tr style="font-weight:700;background:#FFF7F4"><td>Kâr (reklam/ceza hariç)</td><td class="num"><?= view_money($profit) ?></td></tr>
        </tbody>
      </table></div>
    </div>

    <div class="mcard" style="padding:14px 16px;margin-bottom:14px">
      <div class="card-head" style="margin-bottom:8px">
        <h3 style="font-size:12.5px">Saatlik kümülatif kâr</h3>
        <span class="spacer"></span>
        <span class="small muted"><span style="color:var(--blue-500)">━</span> Bugün · <span style="color:#94a3b8">┅</span> Dün</span>
      </div>
      <div class="arwrap">
        <svg id="arChartL">
          <defs>
            <linearGradient id="gFillL" x1="0" y1="0" x2="0" y2="1"><stop offset="0%" stop-color="#3B82F6" stop-opacity=".30"/><stop offset="55%" stop-color="#8B5CF6" stop-opacity=".13"/><stop offset="100%" stop-color="#8B5CF6" stop-opacity="0"/></linearGradient>
            <linearGradient id="gLineL" x1="0" y1="0" x2="1" y2="0"><stop offset="0%" stop-color="#3B82F6"/><stop offset="100%" stop-color="#8B5CF6"/></linearGradient>
          </defs>
          <g id="arGridL"></g><path id="arAreaL" fill="url(#gFillL)"></path>
          <path id="arPathYL" fill="none" stroke="#94a3b8" stroke-width="1.8" stroke-dasharray="5 4" stroke-linejoin="round"></path>
          <path id="arPathL" fill="none" stroke="url(#gLineL)" stroke-width="2.5" stroke-linejoin="round" stroke-linecap="round"></path>
          <circle id="arDotL" r="4.5" fill="#fff" stroke="#3B82F6" stroke-width="2.5" opacity="0"/>
        </svg>
        <div class="ar-cross" id="arCrossL"></div><div class="ar-tip" id="arTipL"></div>
      </div>
      <script>
      (function () {
        var T = <?= json_encode(array_map(static fn($h) => (float)$h['today'], $hourly)) ?>;
        var YD = <?= json_encode(array_map(static fn($h) => (float)$h['yesterday'], $hourly)) ?>;
        var svg = document.getElementById('arChartL'); if (!svg) return;
        function fmtT(v) { return v.toLocaleString('tr-TR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' ₺'; }
        function smooth(pts) {
          var d = 'M' + pts[0][0] + ',' + pts[0][1];
          for (var i = 0; i < pts.length - 1; i++) {
            var p0 = pts[Math.max(0, i - 1)], p1 = pts[i], p2 = pts[i + 1], p3 = pts[Math.min(pts.length - 1, i + 2)];
            d += 'C' + (p1[0] + (p2[0] - p0[0]) / 6) + ',' + (p1[1] + (p2[1] - p0[1]) / 6) + ' ' + (p2[0] - (p3[0] - p1[0]) / 6) + ',' + (p2[1] - (p3[1] - p1[1]) / 6) + ' ' + p2[0] + ',' + p2[1];
          }
          return d;
        }
        function render() {
          var W = svg.parentElement.clientWidth || 640, H = 170, pad = { t: 10, b: 20, l: 8, r: 8 };
          var all = T.concat(YD, [0]);
          var min = Math.min.apply(null, all), max = Math.max.apply(null, all);
          if (max - min < 1) { max = min + 1; }
          function Xp(i) { return pad.l + (W - pad.l - pad.r) * i / 23; }
          function Yp(v) { return pad.t + (H - pad.t - pad.b) * (1 - (v - min) / (max - min)); }
          var pT = T.map(function (v, i) { return [Xp(i), Yp(v)]; });
          var pY = YD.map(function (v, i) { return [Xp(i), Yp(v)]; });
          var dT = smooth(pT), dY = smooth(pY);
          svg.setAttribute('viewBox', '0 0 ' + W + ' ' + H); svg.setAttribute('width', W); svg.setAttribute('height', H);
          var grid = '';
          for (var r = 0; r <= 3; r++) { var y = pad.t + (H - pad.t - pad.b) * r / 3; grid += '<line x1="' + pad.l + '" x2="' + (W - pad.r) + '" y1="' + y + '" y2="' + y + '" stroke="#e8edf8" stroke-dasharray="3 4"/>'; }
          for (var h = 0; h < 24; h += 4) { grid += '<text x="' + Xp(h) + '" y="' + (H - 5) + '" font-size="9" fill="#96a3bd" text-anchor="middle">' + (h < 10 ? '0' + h : h) + '</text>'; }
          document.getElementById('arGridL').innerHTML = grid;
          document.getElementById('arPathL').setAttribute('d', dT);
          document.getElementById('arPathYL').setAttribute('d', dY);
          var y0 = (min <= 0 && max >= 0) ? Yp(0) : (H - pad.b);
          document.getElementById('arAreaL').setAttribute('d', dT + 'L' + pT[23][0] + ',' + y0 + 'L' + pT[0][0] + ',' + y0 + 'Z');
          var cross = document.getElementById('arCrossL'), tip = document.getElementById('arTipL'), dot = document.getElementById('arDotL');
          svg.onmousemove = function (e) {
            var rc = svg.getBoundingClientRect();
            var i = Math.round((e.clientX - rc.left - pad.l) / ((W - pad.l - pad.r) / 23));
            i = Math.max(0, Math.min(23, i));
            cross.style.left = pT[i][0] + 'px'; cross.style.opacity = 1;
            dot.setAttribute('cx', pT[i][0]); dot.setAttribute('cy', pT[i][1]); dot.setAttribute('opacity', 1);
            dot.setAttribute('stroke', T[i] < 0 ? '#e5484d' : '#3B82F6');
            tip.style.left = Math.max(60, Math.min(W - 60, pT[i][0])) + 'px';
            tip.style.top = (pT[i][1] - 6) + 'px'; tip.style.opacity = 1;
            tip.innerHTML = (T[i] < 0 ? '−' : '+') + fmtT(Math.abs(T[i])) + '<small>' + (i < 10 ? '0' + i : i) + ':00 · dün ' + fmtT(YD[i]) + '</small>';
          };
          svg.onmouseleave = function () { cross.style.opacity = 0; tip.style.opacity = 0; dot.setAttribute('opacity', 0); };
        }
        render();
        window.addEventListener('resize', render);
      })();
      </script>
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
            <?php $imgMap = products_image_map($db, $uid, 'trendyol', array_column($top, 'barcode')); ?>
            <?php foreach ($top as $r):
                $info = $prodInfo[$r['barcode']] ?? null;
                $unitCost = $r['qty'] > 0 ? $r['cost'] / $r['qty'] : $r['cost'];
            ?>
              <tr>
                <td style="min-width:240px">
                  <div class="pcell"><?= prod_img($imgMap[(string)$r['barcode']] ?? '', mb_substr($r['name'] !== '' ? $r['name'] : $r['barcode'], 0, 1)) ?><div>
                  <div class="mprod-title"><?= view_e($r['name'] !== '' ? $r['name'] : $r['barcode']) ?></div>
                  <div class="mprod-meta mono"><?= view_e($r['barcode']) ?></div>
                  </div></div>
                </td>
                <td class="num">
                  <form method="post" action="/panel/canli-performans" style="display:flex;gap:4px;justify-content:flex-end">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="cost">
                    <input type="hidden" name="barcode" value="<?= view_e((string)$r['barcode']) ?>">
                    <input class="input input-sm" name="cost" value="<?= calc_format((float)$unitCost) ?>" inputmode="decimal" style="width:86px">
                    <button class="btn btn-ghost btn-sm" type="submit">Kaydet</button>
                  </form>
                </td>
                <td class="num"><strong><?= view_money($r['profit']) ?></strong> <?= how_button(['price' => (float)$r['sale'], 'cost' => (float)$r['cost'], 'cargo' => 0, 'reklam' => 0, 'kar' => (float)$r['profit'], 'title' => (string)($r['name'] !== '' ? $r['name'] : $r['barcode']), 'size' => 'Bugün · ' . (int)$r['qty'] . ' adet', 'barcode' => (string)$r['barcode'], 'foto' => (string)($imgMap[(string)$r['barcode']] ?? ''), 'lab' => 'Bugünkü net kâr']) ?></td>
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
    echo how_modal_html();
    echo how_modal_js();
    app_layout_end();
}
