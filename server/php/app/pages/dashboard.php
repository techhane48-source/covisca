<?php
declare(strict_types=1);

/*
 * covisca — dashboard: dönem net kârı + gider kalemleri + son siparişler.
 */

require_once __DIR__ . '/../layout.php';
require_once __DIR__ . '/../../lib/reports.php';
require_once __DIR__ . '/../../lib/experience.php';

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
        "SELECT order_number, status, order_date, sale, profit, margin, commission_estimated, cost_missing
         FROM orders
         WHERE user_id = ? AND marketplace = ? AND order_date >= ? AND order_date < ?
           AND LOWER(status) NOT IN ('cancelled','returned','unsupplied')
         ORDER BY order_date DESC, id DESC LIMIT 15"
    );
    $st->execute([$uid, $mk, $fromSql, $toSql]);
    $recent = $st->fetchAll(PDO::FETCH_ASSOC);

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
        <h3>Kâr performansı</h3>
        <span class="spacer"></span>
        <span class="small muted">maliyeti tam siparişler · iptal hariç</span>
      </div>
      <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(300px,1fr));gap:18px">
        <div>
          <div style="font-weight:700;font-size:12.5px;color:#B8431F;margin-bottom:8px">Günlük net kâr</div>
          <div style="display:flex;gap:2px;align-items:flex-end;height:120px;overflow-x:auto">
            <?php foreach ($days as $d): $h = $maxDay > 0 ? max(2, (int)round(abs($d['profit']) / $maxDay * 100)) : 2; ?>
              <div title="<?= view_e($d['label']) ?> · <?= view_money($d['profit']) ?>"
                   style="flex:1 0 8px;display:flex;flex-direction:column;justify-content:flex-end;height:100%">
                <div style="height:<?= $h ?>%;background:<?= $d['profit'] < 0 ? '#C0392B' : '#2E8B57' ?>;border-radius:2px 2px 0 0"></div>
              </div>
            <?php endforeach; ?>
          </div>
          <div class="small muted" style="display:flex;justify-content:space-between;margin-top:4px">
            <span><?= $days ? view_e($days[0]['label']) : '' ?></span>
            <span><?= $days ? view_e($days[count($days) - 1]['label']) : '' ?></span>
          </div>
        </div>
        <div>
          <div style="font-weight:700;font-size:12.5px;color:#B8431F;margin-bottom:8px">Kümülatif net kâr</div>
          <div style="display:flex;gap:2px;align-items:flex-end;height:120px;overflow-x:auto">
            <?php foreach ($days as $d): $h = $maxCum > 0 ? max(2, (int)round(abs($d['cum']) / $maxCum * 100)) : 2; ?>
              <div title="<?= view_e($d['label']) ?> · <?= view_money($d['cum']) ?>"
                   style="flex:1 0 8px;display:flex;flex-direction:column;justify-content:flex-end;height:100%">
                <div style="height:<?= $h ?>%;background:<?= $d['cum'] < 0 ? '#C0392B' : '#B8431F' ?>;border-radius:2px 2px 0 0"></div>
              </div>
            <?php endforeach; ?>
          </div>
          <div class="small muted" style="display:flex;justify-content:space-between;margin-top:4px">
            <span><?= $days ? view_e($days[0]['label']) : '' ?></span>
            <span><?= $days ? view_e(end($days)['label']) : '' ?></span>
          </div>
        </div>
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
      <div class="breakdown">
        <?php
        $totalCost = (float)$o['cost'] + (float)($o['extra_expense'] ?? 0) + (float)$o['commission']
            + (float)$o['cargo'] + (float)$o['service_fee'] + (float)$o['net_kdv'] + (float)$o['stopaj']
            + (float)$pp['ads'] + (float)$pp['penalty'] + (float)$pp['other'];
        $items = [
            ['Toplam maliyet', $totalCost],
            ['Ürün maliyeti', $o['cost']],
            ['Ek ürün maliyeti', $o['extra_expense'] ?? 0.0],
            ['Komisyon', $o['commission']],
            ['Kargo', $o['cargo']],
            ['Hizmet bedeli', $o['service_fee']],
            ['Stopaj', $o['stopaj']],
            ['Net KDV', $o['net_kdv']],
            ['Reklam', $pp['ads']],
            ['Ceza', $pp['penalty']],
            ['Diğer faturalar', $pp['other']],
        ];
        foreach ($items as [$lab, $val]): ?>
          <div class="b-item">
            <span class="b-label"><?= view_e($lab) ?></span>
            <span class="b-value"><?= view_money((float)$val) ?></span>
          </div>
        <?php endforeach; ?>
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
              <th>Sipariş</th><th>Tarih</th><th>Durum</th>
              <th class="num">Satış</th><th class="num">Kâr</th><th class="num">Marj</th>
            </tr>
          </thead>
          <tbody>
            <?php if (!$recent): ?>
              <tr><td colspan="6" class="muted" style="padding:24px;text-align:center">Bu dönemde sipariş yok.</td></tr>
            <?php endif; ?>
            <?php foreach ($recent as $r): [$sl, $tone] = view_status((string)$r['status']); ?>
              <tr>
                <td class="mono"><?= view_e((string)$r['order_number']) ?></td>
                <td><?= view_date((string)$r['order_date'], true) ?></td>
                <td><span class="badge <?= view_e($tone) ?>"><?= view_e($sl) ?></span></td>
                <td class="num"><?= view_money((float)$r['sale']) ?></td>
                <td class="num">
                  <?php if ((int)($r['cost_missing'] ?? 0) === 1): ?>
                    <span class="badge warn">kâr hesaplanamadı</span>
                  <?php else: ?>
                    <strong><?= view_money((float)$r['profit']) ?></strong>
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

    app_layout_end();
}
