<?php
declare(strict_types=1);

/*
 * covisca — dashboard: dönem net kârı + gider kalemleri + son siparişler.
 */

require_once __DIR__ . '/../layout.php';
require_once __DIR__ . '/../../lib/reports.php';
require_once __DIR__ . '/../../lib/experience.php';
require_once __DIR__ . '/../../lib/how_modal.php';

function app_dashboard_page(PDO $db): void {
    $uid = app_require_user();
    app_require_feature('dashboard');
    $mk = 'trendyol';

    $intg = $db->prepare('SELECT status, last_error, last_sync_at, last_full_sync_at FROM integrations WHERE user_id = ? AND marketplace = ? ORDER BY id LIMIT 1');
    $intg->execute([$uid, $mk]);
    $intgRow = $intg->fetch(PDO::FETCH_ASSOC) ?: null;

    // dönem
    $tz = new DateTimeZone('Europe/Istanbul');
    $now = new DateTimeImmutable('now', $tz);
    $period = (string)($_GET['period'] ?? '30');
    if (!in_array($period, ['today', 'yesterday', '7', '10', '15', '20', 'week', '30', 'month', 'prevmonth', 'prevprevmonth'], true)) $period = '30';
    $to = $now;
    $from = match ($period) {
        'today' => $now->setTime(0, 0),
        'yesterday' => $now->modify('-1 day')->setTime(0, 0),
        '7' => $now->modify('-6 days')->setTime(0, 0),
        '10' => $now->modify('-9 days')->setTime(0, 0),
        '15' => $now->modify('-14 days')->setTime(0, 0),
        '20' => $now->modify('-19 days')->setTime(0, 0),
        'week' => $now->modify('monday this week')->setTime(0, 0),
        'month' => $now->modify('first day of this month')->setTime(0, 0),
        'prevmonth' => $now->modify('first day of last month')->setTime(0, 0),
        'prevprevmonth' => $now->modify('first day of -2 months')->setTime(0, 0),
        default => $now->modify('-29 days')->setTime(0, 0),
    };
    if ($period === 'yesterday') $to = $now->setTime(0, 0);
    if ($period === 'prevmonth') $to = $now->modify('first day of this month')->setTime(0, 0);
    if ($period === 'prevprevmonth') $to = $now->modify('first day of last month')->setTime(0, 0);
    // Paket penceresi (deneme 7 gün / ücretli 30 gün / pro sınırsız).
    $dashFloor = sub_report_floor();
    if ($dashFloor !== null && $from < $dashFloor) $from = $dashFloor;
    $fromSql = $from->format('Y-m-d H:i:s');
    $toSql = $to->format('Y-m-d H:i:s');

    $pp = period_profit_summary($db, $uid, $mk, $fromSql, $toSql);
    $o = $pp['orders'];

    $st = $db->prepare('SELECT COUNT(*) t, COALESCE(SUM(CASE WHEN cost IS NULL OR cost <= 0 THEN 1 ELSE 0 END),0) m FROM products WHERE user_id = ? AND marketplace = ?');
    $st->execute([$uid, $mk]);
    $prod = $st->fetch(PDO::FETCH_ASSOC) ?: ['t' => 0, 'm' => 0];

    // Melontik dashboard: günlük kâr grafiği (maliyeti tam siparişler, iptal hariç).
    $st = $db->prepare(
        "SELECT date(order_date) d, COALESCE(SUM(sale),0) sale, COALESCE(SUM(profit),0) profit
         FROM orders WHERE user_id = ? AND marketplace = ? AND order_date >= ? AND order_date < ?
           AND LOWER(status) NOT IN ('cancelled','unsupplied') AND cost_missing = 0
         GROUP BY date(order_date) ORDER BY d"
    );
    $st->execute([$uid, $mk, $fromSql, $toSql]);
    $dailyMap = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $dailyMap[(string)$r['d']] = ['sale' => (float)$r['sale'], 'profit' => (float)$r['profit']];
    }
    $days = [];
    $cursor = (new DateTimeImmutable($fromSql, $tz))->setTime(0, 0);
    $last = (new DateTimeImmutable($toSql, $tz))->setTime(0, 0);
    $cum = 0.0;
    while ($cursor < $last && count($days) < 400) {
        $key = $cursor->format('Y-m-d');
        $p = (float)($dailyMap[$key]['profit'] ?? 0.0);
        $cum += $p;
        $days[] = ['label' => $cursor->format('d.m'), 'profit' => $p, 'cum' => $cum];
        $cursor = $cursor->modify('+1 day');
    }
    // Bugün/dün seçiliyse grafik SAATLİK olur (önizlemedeki saatlik görünüm).
    $isHourly = in_array($period, ['today', 'yesterday'], true);
    if ($isHourly) {
        $st = $db->prepare(
            "SELECT CAST(strftime('%H', order_date) AS INTEGER) h, COALESCE(SUM(profit),0) profit
             FROM orders WHERE user_id = ? AND marketplace = ? AND order_date >= ? AND order_date < ?
               AND LOWER(status) NOT IN ('cancelled','unsupplied') AND cost_missing = 0
             GROUP BY h ORDER BY h"
        );
        $st->execute([$uid, $mk, $fromSql, $toSql]);
        $hm = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { $hm[max(0, min(23, (int)$r['h']))] = (float)$r['profit']; }
        $days = [];
        $cum = 0.0;
        for ($h = 0; $h < 24; $h++) {
            $p = (float)($hm[$h] ?? 0.0);
            $cum += $p;
            $days[] = ['label' => sprintf('%02d:00', $h), 'profit' => $p, 'cum' => $cum];
        }
    }
    $maxDay = 0.0;
    $maxCum = 0.0;
    foreach ($days as $d) {
        $maxDay = max($maxDay, abs($d['profit']));
        $maxCum = max($maxCum, abs($d['cum']));
    }

    // Ürün metrikleri (dönemde satılan varyant/adet + en çok satan).
    $st = $db->prepare(
        "SELECT COUNT(DISTINCT l.barcode) v, COALESCE(SUM(l.quantity),0) q
         FROM order_lines l JOIN orders o ON o.id = l.order_id
         WHERE o.user_id = ? AND o.marketplace = ? AND o.order_date >= ? AND o.order_date < ?
           AND LOWER(o.status) NOT IN ('cancelled','unsupplied') AND o.cost_missing = 0"
    );
    $st->execute([$uid, $mk, $fromSql, $toSql]);
    $prodMetrics = $st->fetch(PDO::FETCH_ASSOC) ?: ['v' => 0, 'q' => 0];

    $st = $db->prepare(
        "SELECT l.product_name, l.barcode, COALESCE(SUM(l.quantity),0) q
         FROM order_lines l JOIN orders o ON o.id = l.order_id
         WHERE o.user_id = ? AND o.marketplace = ? AND o.order_date >= ? AND o.order_date < ?
           AND LOWER(o.status) NOT IN ('cancelled','unsupplied') AND o.cost_missing = 0
         GROUP BY l.barcode ORDER BY q DESC LIMIT 1"
    );
    $st->execute([$uid, $mk, $fromSql, $toSql]);
    $topProduct = $st->fetch(PDO::FETCH_ASSOC) ?: null;

    // İade metrikleri.
    $ret = report_return_analysis($db, $uid, $mk, $fromSql, $toSql);
    $retSum = $ret['summary'];

    $recent = [];
    $st = $db->prepare(
        "SELECT id, order_number, status, order_date, sale, profit, margin, commission_estimated, cost_missing
         FROM orders
         WHERE user_id = ? AND marketplace = ? AND order_date >= ? AND order_date < ?
           AND LOWER(status) NOT IN ('cancelled','returned','unsupplied')
         ORDER BY order_date DESC, id DESC LIMIT 15"
    );
    $st->execute([$uid, $mk, $fromSql, $toSql]);
    $recent = $st->fetchAll(PDO::FETCH_ASSOC);

    // Son siparişlerin ürün fotoğrafı + kalem toplamları (satır "Nasıl hesapladık?" modalı için)
    $recentMeta = [];
    if ($recent) {
        $inIds = implode(',', array_map('intval', array_column($recent, 'id')));
        $stm = $db->prepare("SELECT l.order_id oid, l.product_name pname, p.image_url pimg, SUM(l.cost) mc, SUM(l.cargo) cg, SUM(l.commission_estimated) cm FROM order_lines l JOIN orders o ON o.id = l.order_id LEFT JOIN products p ON p.user_id = o.user_id AND p.barcode = l.barcode WHERE l.order_id IN ($inIds) GROUP BY l.order_id");
        $stm->execute();
        foreach ($stm->fetchAll(PDO::FETCH_ASSOC) as $mm) { $recentMeta[(int)$mm['oid']] = $mm; }
    }

    $label = match ($period) {
        'today' => 'Bugün',
        'yesterday' => 'Dün',
        '7' => 'Son 7 gün',
        '10' => 'Son 10 gün',
        '15' => 'Son 15 gün',
        '20' => 'Son 20 gün',
        'week' => 'Bu hafta',
        'month' => 'Bu ay',
        'prevmonth' => 'Geçen ay',
        'prevprevmonth' => 'Önceki ay',
        default => 'Son 30 gün',
    };

    $email = app_user_email($db, $uid);

    app_layout_start('Dashboard', '/panel', ['email' => $email]);
    app_page_head('Dashboard', 'Dönem: ' . view_date_range($fromSql, $toSql),
        '<button class="btn btn-ghost btn-sm" type="button" onclick="window.print()">PDF olarak indir</button>');

    if ($intgRow === null) {
        ?>
        <div class="card">
          <div class="empty">
            <h3>Henüz mağaza bağlanmadı</h3>
            <p class="small">Trendyol API bilgilerini girerek senkronu başlat.</p>
            <p style="margin-top:14px"><a class="btn" href="/panel/entegrasyon">Entegrasyonu kur</a></p>
          </div>
        </div>
        <?php
        app_layout_end();
        return;
    }

    if (($intgRow['status'] ?? '') !== 'ok') {
        ?>
        <div class="alert bad">
          <div>
            <strong>Son senkron başarısız.</strong>
            <?= view_e((string)($intgRow['last_error'] ?? 'Bilinmeyen hata')) ?>
            · son deneme: <?= view_date((string)($intgRow['last_sync_at'] ?? ''), true) ?>
          </div>
        </div>
        <?php
    }
    ?>

    <div class="tabs" style="margin-bottom:14px">
      <?php foreach ([
          'today' => 'Bugün', 'yesterday' => 'Dün', 'week' => 'Bu hafta',
          '7' => 'Son 7 gün', '10' => 'Son 10 gün', '15' => 'Son 15 gün', '20' => 'Son 20 gün',
          '30' => 'Son 30 gün', 'month' => 'Bu ay', 'prevmonth' => 'Geçen ay', 'prevprevmonth' => 'Önceki ay',
      ] as $k => $lab): ?>
        <a class="tab<?= $period === $k ? ' is-active' : '' ?>" href="<?= view_e(view_url('/panel', ['period' => $k])) ?>"><?= view_e($lab) ?></a>
      <?php endforeach; ?>
      <span class="small muted" style="align-self:center;margin-left:6px">
        Son senkron: <?= view_date((string)($intgRow['last_sync_at'] ?? ''), true) ?>
      </span>
    </div>

    <div class="kpi-grid">
      <div class="kpi is-hero">
        <div class="kpi-label">Net kâr · <?= view_e($label) ?></div>
        <div class="kpi-value"><?= (int)$o['count'] > 0 ? view_money($pp['real_profit']) : '—' ?></div>
        <div class="kpi-foot">
          <?php if ((int)$o['count'] > 0): ?>
            <?= ($pp['missing_cost_count'] ?? 0) > 0
                ? 'Kısmi: ' . (int)$pp['missing_cost_count'] . ' sipariş maliyetsiz · marj ' . view_pct($pp['real_margin'])
                : 'Marj ' . view_pct($pp['real_margin']) . ' · reklam/ceza/diğer düşülmüş' ?>
          <?php else: ?>
            maliyet girilmeden kâr hesaplanamaz
          <?php endif; ?>
          <?php if ((int)$o['count'] > 0): ?>
            <?= how_button(['price' => (float)$o['sale'], 'cost' => (float)$o['cost'] + (float)($o['extra_expense'] ?? 0), 'cargo' => (float)$o['cargo'], 'kom' => (float)$o['commission'], 'reklam' => (float)$pp['ads'], 'stopaj' => (float)$o['stopaj'], 'kdv' => (float)$o['net_kdv'], 'ceza' => (float)$pp['penalty'], 'hizmet' => (float)$o['service_fee'] + (float)($pp['other'] ?? 0), 'kar' => (float)$pp['real_profit'], 'title' => $label . ' · ' . (int)$o['count'] . ' sipariş', 'lab' => 'Dönem net kârı']) ?>
          <?php endif; ?>
        </div>
      </div>
      <div class="kpi">
        <div class="kpi-label">Ciro</div>
        <div class="kpi-value"><?= view_money($pp['sale_all'] ?? $o['sale']) ?></div>
        <div class="kpi-foot"><?= (int)($pp['count_all'] ?? $o['count']) ?> sipariş</div>
      </div>
      <div class="kpi">
        <div class="kpi-label">Maliyeti olan ciro</div>
        <div class="kpi-value"><?= view_money($o['sale']) ?></div>
        <div class="kpi-foot"><?= (int)$o['count'] ?> sipariş · kâr hesabına giren</div>
      </div>
      <div class="kpi">
        <div class="kpi-label">Brüt kâr</div>
        <div class="kpi-value"><?= view_money($o['profit']) ?></div>
        <div class="kpi-foot">reklam/ceza/diğer hariç</div>
      </div>
      <div class="kpi">
        <div class="kpi-label">Net kâr / satış</div>
        <div class="kpi-value"><?= (int)$o['count'] > 0 && $o['sale'] > 0 ? view_pct((float)$pp['real_profit'] / $o['sale'] * 100) : '—' ?></div>
        <div class="kpi-foot">net kâr / maliyetli ciro</div>
      </div>
      <div class="kpi">
        <div class="kpi-label">Net kâr / ürün maliyeti</div>
        <div class="kpi-value"><?= (int)$o['count'] > 0 && $o['cost'] > 0 ? view_pct((float)$pp['real_profit'] / $o['cost'] * 100) : '—' ?></div>
        <div class="kpi-foot">net kâr / ürün maliyeti</div>
      </div>
    </div>
    <div class="small muted" style="margin:10px 2px 0;line-height:1.7">
      <strong>Nasıl hesaplanır?</strong> Sipariş kârı = Satış − Ürün maliyeti − Komisyon − Kargo − Hizmet bedeli − Net KDV − Stopaj
      − Ek gider (− İade kargo zararı, iadesi varsa). Her siparişin satırında <strong>Detaylar</strong>'a basınca
      bu zincirin siparişe özel dökümü görünür. İptal/temin edilemeyen siparişler hesaba girmez.
    </div>

    <?php if ($pp['commission_estimated'] > 0): ?>
      <div class="alert warn">
        <div><strong><?= (int)$pp['commission_estimated'] ?> siparişte komisyon tahmini.</strong>
        Trendyol bu siparişlerde indirimli oranı henüz bildirmedi; tahmin kullanıldı. Oran gelince otomatik düzelir.</div>
      </div>
    <?php endif; ?>

    <?php if (($pp['missing_cost_count'] ?? 0) > 0): ?>
      <div class="alert warn">
        <div><strong><?= (int)$pp['missing_cost_count'] ?> siparişte maliyet yok.</strong>
        Bu siparişler kâr hesabına katılmadı (melontik ile aynı davranış). Maliyetleri
        <a href="/panel/urunler" style="font-weight:600;color:var(--primary-dark)">Ürün Ayarları</a>'ndan girebilirsin.</div>
      </div>
    <?php endif; ?>

    <div class="card" style="margin-bottom:14px">
      <div class="card-head">
        <h3><?= !empty($isHourly) ? 'Saatlik net kâr' : 'Günlük net kâr' ?></h3>
        <span class="spacer"></span>
        <div class="zoomer">
          <button type="button" data-dzoom="-1" aria-label="Uzaklaştır">−</button><b id="dZoomVal">%100</b><button type="button" data-dzoom="1" aria-label="Yakınlaştır">+</button>
        </div>
        <div class="tabs">
          <button type="button" class="tab is-active" data-dseries="profit"><?= !empty($isHourly) ? 'Saatlik net kâr' : 'Günlük net kâr' ?></button>
          <button type="button" class="tab" data-dseries="cum">Kümülatif</button>
        </div>
      </div>
      <div class="arwrap">
        <svg id="arChartD">
          <defs>
            <linearGradient id="gFillD" x1="0" y1="0" x2="0" y2="1"><stop offset="0%" stop-color="#3B82F6" stop-opacity=".30"/><stop offset="55%" stop-color="#8B5CF6" stop-opacity=".13"/><stop offset="100%" stop-color="#8B5CF6" stop-opacity="0"/></linearGradient>
            <linearGradient id="gLineD" x1="0" y1="0" x2="1" y2="0"><stop offset="0%" stop-color="#3B82F6"/><stop offset="100%" stop-color="#8B5CF6"/></linearGradient>
          </defs>
          <g id="arGridD"></g><path id="arAreaD" fill="url(#gFillD)"></path>
          <path id="arPathD" fill="none" stroke="url(#gLineD)" stroke-width="2.5" stroke-linejoin="round" stroke-linecap="round"></path>
          <circle id="arDotD" r="4.5" fill="#fff" stroke="#3B82F6" stroke-width="2.5" opacity="0"/>
        </svg>
        <div class="ar-cross" id="arCrossD"></div><div class="ar-tip" id="arTipD"></div>
      </div>
      <div class="chart-foot">
        <span>Toplam: <b><?= view_money((float)$pp['real_profit']) ?></b></span>
        <span>Dönem: <b><?= view_e($label) ?></b></span>
        <span>maliyeti tam siparişler · iptal hariç</span>
      </div>
    </div>

    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:14px;margin-bottom:14px">
      <div class="card" style="margin:0">
        <div class="card-head"><h3>Sipariş metrikleri</h3></div>
        <div class="breakdown">
          <div class="b-item"><span class="b-label">Sipariş</span><span class="b-value"><?= (int)($pp['count_all'] ?? 0) ?></span></div>
          <div class="b-item"><span class="b-label">Maliyeti tam</span><span class="b-value"><?= (int)$o['count'] ?></span></div>
          <div class="b-item"><span class="b-label">Maliyeti eksik</span><span class="b-value"><?= (int)($pp['missing_cost_count'] ?? 0) ?></span></div>
          <div class="b-item"><span class="b-label">Ortalama sipariş</span><span class="b-value"><?= (int)$o['count'] > 0 ? view_money($o['sale'] / (int)$o['count']) : '—' ?></span></div>
          <div class="b-item"><span class="b-label">İade adedi</span><span class="b-value"><?= (int)($retSum['return_qty'] ?? 0) ?></span></div>
        </div>
      </div>
      <div class="card" style="margin:0">
        <div class="card-head"><h3>Ürün metrikleri</h3></div>
        <div class="breakdown">
          <div class="b-item"><span class="b-label">Satılan varyant</span><span class="b-value"><?= (int)($prodMetrics['v'] ?? 0) ?></span></div>
          <div class="b-item"><span class="b-label">Satılan adet</span><span class="b-value"><?= (int)($prodMetrics['q'] ?? 0) ?></span></div>
          <div class="b-item"><span class="b-label">Takip edilen ürün</span><span class="b-value"><?= (int)$prod['t'] ?></span></div>
          <div class="b-item<?= (int)$prod['m'] > 0 ? ' is-neg' : '' ?>"><span class="b-label">Maliyeti eksik ürün</span><span class="b-value"><?= (int)$prod['m'] ?></span></div>
          <?php if ($topProduct !== null): ?>
            <div class="b-item"><span class="b-label">En çok satan</span><span class="b-value"><?= (int)$topProduct['q'] ?> adet</span></div>
          <?php endif; ?>
        </div>
        <?php if ($topProduct !== null): ?>
          <div class="small muted" style="padding:0 12px 12px"><?= view_e((string)($topProduct['product_name'] !== '' ? $topProduct['product_name'] : $topProduct['barcode'])) ?></div>
        <?php endif; ?>
      </div>
      <div class="card" style="margin:0">
        <div class="card-head"><h3>İade metrikleri</h3></div>
        <div class="breakdown">
          <div class="b-item"><span class="b-label">İade tutarı</span><span class="b-value"><?= view_money((float)($retSum['return_sale'] ?? 0)) ?></span></div>
          <div class="b-item"><span class="b-label">İade kargo zararı</span><span class="b-value"><?= view_money((float)($retSum['return_cargo'] ?? 0)) ?></span></div>
          <div class="b-item"><span class="b-label">İade / satış</span><span class="b-value"><?= view_pct((float)($retSum['ratio'] ?? 0)) ?></span></div>
        </div>
      </div>
      <div class="card" style="margin:0">
        <div class="card-head"><h3>Reklam metrikleri</h3></div>
        <div class="breakdown">
          <div class="b-item"><span class="b-label">Reklam harcaması</span><span class="b-value"><?= view_money((float)$pp['ads']) ?></span></div>
          <div class="b-item"><span class="b-label">Reklam / satış</span><span class="b-value"><?= (float)$o['sale'] > 0 ? view_pct((float)$pp['ads'] / (float)$o['sale'] * 100) : '—' ?></span></div>
          <div class="b-item"><span class="b-label">Reklam / kâr</span><span class="b-value"><?= (float)$pp['real_profit'] > 0 ? view_pct((float)$pp['ads'] / (float)$pp['real_profit'] * 100) : '—' ?></span></div>
        </div>
      </div>
    </div>

    <div class="card">
      <div class="card-head">
        <h3>Gider kalemleri</h3>
        <span class="spacer"></span>
        <span class="small muted">KDV hariç/ dahil karışık değil — hepsi kârdan düşülen net tutarlar</span>
      </div>
      <?php
        $totalCost = (float)$o['cost'] + (float)($o['extra_expense'] ?? 0) + (float)$o['commission']
            + (float)$o['cargo'] + (float)$o['service_fee'] + (float)$o['net_kdv'] + (float)$o['stopaj']
            + (float)$pp['ads'] + (float)$pp['penalty'] + (float)$pp['other'];
        $donutItems = array_values(array_filter([
            ['Ürün maliyeti', (float)$o['cost']],
            ['Ek ürün maliyeti', (float)($o['extra_expense'] ?? 0)],
            ['Komisyon', (float)$o['commission']],
            ['Kargo', (float)$o['cargo']],
            ['Hizmet bedeli', (float)$o['service_fee']],
            ['Stopaj', (float)$o['stopaj']],
            ['Net KDV', (float)$o['net_kdv']],
            ['Reklam', (float)$pp['ads']],
            ['Ceza', (float)$pp['penalty']],
            ['Diğer faturalar', (float)$pp['other']],
        ], static fn($x) => $x[1] > 0));
        $donutColors = ['#3B82F6','#8B5CF6','#22d3ee','#f59e0b','#10b981','#94a3b8','#ef4444','#6366f1','#14b8a6','#f97316'];
      ?>
      <div class="donut-wrap">
        <div class="donut">
          <svg id="donutDash" width="170" height="170" viewBox="0 0 190 190"><circle cx="95" cy="95" r="70" fill="none" stroke="#eef2fa" stroke-width="22"/><g id="donutDashSegs"></g></svg>
          <div class="c-total"><div><small>Toplam Masraf</small><b><?= view_money($totalCost) ?></b></div></div>
        </div>
        <div class="dlegend">
          <?php foreach ($donutItems as $di => $dit): ?>
            <div class="ditem"><span class="dot" style="background:<?= $donutColors[$di % count($donutColors)] ?>"></span><?= view_e((string)$dit[0]) ?><b><?= view_money((float)$dit[1]) ?></b></div>
          <?php endforeach; ?>
          <?php if (!$donutItems): ?><span class="muted">Bu dönemde gider kalemi yok.</span><?php endif; ?>
        </div>
      </div>
    </div>

    <div class="card">
      <div class="card-head">
        <h3>Son siparişler</h3>
        <span class="spacer"></span>
        <a class="btn btn-ghost btn-sm" href="/panel/rapor/siparis-karlilik">Tüm siparişler</a>
      </div>
      <div class="table-wrap">
        <table class="data">
          <thead>
            <tr>
              <th>Sipariş</th><th>Ürün</th><th>Durum</th>
              <th class="num">Satış</th><th class="num">Kâr</th><th class="num">Marj</th>
            </tr>
          </thead>
          <tbody>
            <?php if (!$recent): ?>
              <tr><td colspan="6" class="muted" style="padding:24px;text-align:center">Bu dönemde sipariş yok.</td></tr>
            <?php endif; ?>
            <?php foreach ($recent as $r): [$sl, $tone] = view_status((string)$r['status']); $rm = $recentMeta[(int)$r['id']] ?? []; ?>
              <tr>
                <td class="mono"><?= view_e((string)$r['order_number']) ?></td>
                <td><div class="pcell">
                  <?php if (!empty($rm['pimg'])): ?>
                    <span class="pimg"><img src="<?= view_e((string)$rm['pimg']) ?>" alt="" loading="lazy" onerror="this.parentElement.style.display='none'"></span>
                  <?php else: ?>
                    <span class="pimg"><?= view_e(mb_substr((string)($rm['pname'] ?? '?'), 0, 1)) ?></span>
                  <?php endif; ?>
                  <div><div class="ptitle"><?= view_e((string)($rm['pname'] ?? '—')) ?></div><div class="pmeta"><?= view_date((string)$r['order_date'], true) ?></div></div>
                </div></td>
                <td><span class="badge <?= view_e($tone) ?>"><?= view_e($sl) ?></span></td>
                <td class="num"><?= view_money((float)$r['sale']) ?></td>
                <td class="num">
                  <?php if ((int)($r['cost_missing'] ?? 0) === 1): ?>
                    <span class="badge warn">kâr hesaplanamadı</span>
                  <?php else: ?>
                    <strong><?= view_money((float)$r['profit']) ?></strong> <?= how_button(['price' => (float)$r['sale'], 'cost' => (float)($rm['mc'] ?? 0), 'cargo' => (float)($rm['cg'] ?? 0), 'kar' => (float)$r['profit'], 'title' => (string)($rm['pname'] ?? ''), 'size' => 'Sipariş #' . (string)$r['order_number'], 'foto' => (string)($rm['pimg'] ?? ''), 'lab' => 'Bu siparişteki net kârınız', 'order' => true]) ?>
                  <?php endif; ?>
                </td>
                <td class="num"><?= (int)($r['cost_missing'] ?? 0) === 1 ? '—' : view_pct((float)$r['margin']) ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>

    <div class="card">
      <div class="card-head">
        <h3>Ürün verisi</h3>
        <span class="spacer"></span>
        <a class="btn btn-ghost btn-sm" href="/panel/urunler">Ürün ayarları</a>
      </div>
      <div class="breakdown">
        <div class="b-item"><span class="b-label">Takip edilen ürün</span><span class="b-value"><?= (int)$prod['t'] ?></span></div>
        <div class="b-item<?= (int)$prod['m'] > 0 ? ' is-neg' : '' ?>"><span class="b-label">Maliyeti eksik</span><span class="b-value"><?= (int)$prod['m'] ?></span></div>
        <div class="b-item"><span class="b-label">Maliyeti girilmiş</span><span class="b-value"><?= (int)$prod['t'] - (int)$prod['m'] ?></span></div>
      </div>
    </div>
    <style>
      @media print {
        .sidebar, .topbar, .tabs, .btn, .alert { display: none !important; }
        .main { margin: 0 !important; padding: 0 !important; }
        .card, .kpi { break-inside: avoid; box-shadow: none !important; }
        body { background: #fff !important; }
      }
    </style>
    <?php

        /* Duyurular / changelog (admin Site yönetimi → Duyuru yayınla) */
    try {
        $announcements = announcements_for($db, $uid);
    } catch (Throwable $e) {
        $announcements = [];
    }
    if ($announcements): ?>
    <div class="card">
      <h3>Duyurular</h3>
      <?php foreach ($announcements as $an): ?>
        <div style="border-left:3px solid #39bdf8;padding:6px 10px;margin-bottom:8px">
          <strong><?= view_e((string)$an['title']) ?></strong>
          <div class="small" style="white-space:pre-wrap"><?= view_e((string)$an['body']) ?></div>
        </div>
      <?php endforeach; ?>
    </div>
    <?php endif;

    echo how_modal_html();
    ?>
<script>
(function () {
  var DATA = <?= json_encode(array_map(static fn($d) => ['l' => $d['label'], 'p' => (float)$d['profit'], 'c' => (float)$d['cum']], $days), JSON_UNESCAPED_UNICODE) ?>;
  var fmtT = function (v) { return v.toLocaleString('tr-TR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' ₺'; };
  var svg = document.getElementById('arChartD');
  if (svg && DATA.length) {
    var series = 'profit', zoom = 1;
    function render() {
      if (!DATA.length) return;
      var vals = DATA.map(function (d) { return series === 'cum' ? d.c : d.p; });
      var W = svg.parentElement.clientWidth || 640, H = 190, pad = { t: 12, b: 22, l: 8, r: 8 };
      var min = Math.min.apply(null, vals.concat([0])), max = Math.max.apply(null, vals.concat([0]));
      var mid = (max + min) / 2, span = Math.max(1, (max - min) / zoom);
      min = mid - span / 2; max = mid + span / 2;
      function X(i) { return pad.l + (W - pad.l - pad.r) * (DATA.length > 1 ? i / (DATA.length - 1) : 0); }
      function Y(v) { return pad.t + (H - pad.t - pad.b) * (1 - (v - min) / (max - min)); }
      var pts = vals.map(function (v, i) { return [X(i), Y(v)]; });
      var d = 'M' + pts[0][0] + ',' + pts[0][1];
      for (var i = 0; i < pts.length - 1; i++) {
        var p0 = pts[Math.max(0, i - 1)], p1 = pts[i], p2 = pts[i + 1], p3 = pts[Math.min(pts.length - 1, i + 2)];
        d += 'C' + (p1[0] + (p2[0] - p0[0]) / 6) + ',' + (p1[1] + (p2[1] - p0[1]) / 6) + ' ' + (p2[0] - (p3[0] - p1[0]) / 6) + ',' + (p2[1] - (p3[1] - p1[1]) / 6) + ' ' + p2[0] + ',' + p2[1];
      }
      svg.setAttribute('viewBox', '0 0 ' + W + ' ' + H); svg.setAttribute('width', W); svg.setAttribute('height', H);
      var grid = '';
      for (var r = 0; r <= 4; r++) { var y = pad.t + (H - pad.t - pad.b) * r / 4; grid += '<line x1="' + pad.l + '" x2="' + (W - pad.r) + '" y1="' + y + '" y2="' + y + '" stroke="#e8edf8" stroke-dasharray="3 4"/>'; }
      var y0 = (min <= 0 && max >= 0) ? Y(0) : (H - pad.b);
      grid += '<line x1="' + pad.l + '" x2="' + (W - pad.r) + '" y1="' + y0 + '" y2="' + y0 + '" stroke="#c9d5ee"/>';
      var step = Math.max(1, Math.ceil(DATA.length / 7));
      for (var i2 = 0; i2 < DATA.length; i2 += step) { grid += '<text x="' + X(i2) + '" y="' + (H - 6) + '" font-size="9" fill="#96a3bd" text-anchor="middle">' + DATA[i2].l + '</text>'; }
      document.getElementById('arGridD').innerHTML = grid;
      document.getElementById('arPathD').setAttribute('d', d);
      document.getElementById('arAreaD').setAttribute('d', d + 'L' + pts[pts.length - 1][0] + ',' + y0 + 'L' + pts[0][0] + ',' + y0 + 'Z');
      var cross = document.getElementById('arCrossD'), tip = document.getElementById('arTipD'), dot = document.getElementById('arDotD');
      svg.onmousemove = function (e) {
        var rc = svg.getBoundingClientRect();
        var i = DATA.length > 1 ? Math.round((e.clientX - rc.left - pad.l) / ((W - pad.l - pad.r) / (DATA.length - 1))) : 0;
        i = Math.max(0, Math.min(DATA.length - 1, i));
        cross.style.left = pts[i][0] + 'px'; cross.style.opacity = 1;
        dot.setAttribute('cx', pts[i][0]); dot.setAttribute('cy', pts[i][1]); dot.setAttribute('opacity', 1);
        dot.setAttribute('stroke', vals[i] < 0 ? '#e5484d' : '#3B82F6');
        tip.style.left = Math.max(56, Math.min(W - 56, pts[i][0])) + 'px';
        tip.style.top = (pts[i][1] - 6) + 'px'; tip.style.opacity = 1;
        tip.innerHTML = (vals[i] < 0 ? '−' : '+') + fmtT(Math.abs(vals[i])) + '<small>' + DATA[i].l + '</small>';
      };
      svg.onmouseleave = function () { cross.style.opacity = 0; tip.style.opacity = 0; dot.setAttribute('opacity', 0); };
      document.getElementById('dZoomVal').textContent = '%' + Math.round(zoom * 100);
    }
    render();
    window.addEventListener('resize', render);
    document.querySelectorAll('[data-dseries]').forEach(function (b) {
      b.addEventListener('click', function () {
        series = b.dataset.dseries;
        document.querySelectorAll('[data-dseries]').forEach(function (x) { x.classList.toggle('is-active', x === b); });
        render();
      });
    });
    document.querySelectorAll('[data-dzoom]').forEach(function (b) {
      b.addEventListener('click', function () {
        zoom = Math.min(4, Math.max(0.5, zoom + parseInt(b.dataset.dzoom, 10) * 0.25));
        render();
      });
    });
  }
  var g = document.getElementById('donutDashSegs');
  if (g) {
    var SEGS = <?= json_encode($donutItems, JSON_UNESCAPED_UNICODE) ?>;
    var COLS = <?= json_encode($donutColors) ?>;
    var total = SEGS.reduce(function (a, s) { return a + s[1]; }, 0);
    if (total > 0) {
      var C = 2 * Math.PI * 70, off = 0, html = '';
      SEGS.forEach(function (s, i) {
        var len = C * s[1] / total, gap = 3;
        html += '<circle class="seg" cx="95" cy="95" r="70" fill="none" stroke="' + COLS[i % COLS.length] + '" stroke-width="22" stroke-dasharray="' + Math.max(0, len - gap) + ' ' + (C - len + gap) + '" stroke-dashoffset="' + (-off) + '"><title>' + s[0] + ' · ' + fmtT(s[1]) + '</title></circle>';
        off += len;
      });
      g.innerHTML = html;
    }
  }
})();
</script>
    <?php
    echo how_modal_js();
    app_layout_end();
}
