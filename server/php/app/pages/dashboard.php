<?php
declare(strict_types=1);

/*
 * covisca — dashboard: dönem net kârı + gider kalemleri + son siparişler.
 */

require_once __DIR__ . '/../layout.php';
require_once __DIR__ . '/../finance_chart.php';
require_once __DIR__ . '/../profit_composition.php';
require_once __DIR__ . '/../profit_ledger.php';
require_once __DIR__ . '/../product_profit_chart.php';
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
    $ledger = app_profit_ledger_values($pp);

    $st = $db->prepare('SELECT COUNT(*) t, COALESCE(SUM(CASE WHEN cost IS NULL OR cost <= 0 THEN 1 ELSE 0 END),0) m FROM products WHERE user_id = ? AND marketplace = ?');
    $st->execute([$uid, $mk]);
    $prod = $st->fetch(PDO::FETCH_ASSOC) ?: ['t' => 0, 'm' => 0];

    // Sipariş kârı grafiği, dönem özetiyle aynı sipariş kapsamını kullanır.
    $st = $db->prepare(
        "SELECT date(order_date) d, COALESCE(SUM(sale),0) sale, COALESCE(SUM(profit),0) profit
         FROM orders WHERE user_id = ? AND marketplace = ? AND order_date >= ? AND order_date < ?
           AND LOWER(status) NOT IN ('cancelled','returned','unsupplied') AND cost_missing = 0
         GROUP BY date(order_date) ORDER BY d"
    );
    $st->execute([$uid, $mk, $fromSql, $toSql]);
    $dailyMap = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $dailyMap[(string)$r['d']] = ['sale' => (float)$r['sale'], 'profit' => (float)$r['profit']];
    }
    $days = [];
    $cursor = (new DateTimeImmutable($fromSql, $tz))->setTime(0, 0);
    $last = new DateTimeImmutable($toSql, $tz);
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
               AND LOWER(status) NOT IN ('cancelled','returned','unsupplied') AND cost_missing = 0
             GROUP BY h ORDER BY h"
        );
        $st->execute([$uid, $mk, $fromSql, $toSql]);
        $hm = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { $hm[max(0, min(23, (int)$r['h']))] = (float)$r['profit']; }
        $days = [];
        $cum = 0.0;
        for ($h = (int)$from->format('G'); $h <= ($period === 'today' ? (int)$now->format('G') : 23); $h++) {
            $p = (float)($hm[$h] ?? 0.0);
            $cum += $p;
            $days[] = ['label' => sprintf('%02d:00', $h), 'profit' => $p, 'cum' => $cum];
        }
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

    app_layout_start('Mağaza Özeti', '/panel', ['email' => $email, 'finance_chart' => true]);
    app_page_head('Mağaza Özeti', view_date_range($fromSql, $toSql),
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

    <div class="overview-toolbar">
      <form method="get" action="/panel" class="overview-period">
        <label for="overview-period">Dönem</label>
        <select class="input input-sm" name="period" id="overview-period">
          <?php foreach ([
              'today' => 'Bugün', 'yesterday' => 'Dün', 'week' => 'Bu hafta',
              '7' => 'Son 7 gün', '10' => 'Son 10 gün', '15' => 'Son 15 gün', '20' => 'Son 20 gün',
              '30' => 'Son 30 gün', 'month' => 'Bu ay', 'prevmonth' => 'Geçen ay', 'prevprevmonth' => 'Önceki ay',
          ] as $key => $caption): ?>
            <option value="<?= view_e($key) ?>"<?= $period === (string)$key ? ' selected' : '' ?>><?= view_e($caption) ?></option>
          <?php endforeach; ?>
        </select>
        <button class="btn btn-ghost btn-sm" type="submit">Uygula</button>
      </form>
      <a class="overview-sync" href="/panel/entegrasyon">
        <span class="sync-dot<?= ($intgRow['status'] ?? '') === 'ok' ? ' is-ready' : '' ?>" aria-hidden="true"></span>
        Son senkron · <?= view_date((string)($intgRow['last_sync_at'] ?? ''), true) ?>
      </a>
    </div>

    <div class="kpi-grid overview-kpis">
      <div class="kpi overview-net-kpi<?= (int)$o['count'] > 0 && $pp['real_profit'] < 0 ? ' is-loss' : '' ?>">
        <div class="kpi-label"><?= (int)$o['count'] > 0 && $pp['real_profit'] < 0 ? 'Dönem net zararı' : 'Dönem net kârı' ?></div>
        <div class="kpi-value"><?= (int)$o['count'] > 0 ? view_money($pp['real_profit']) : '—' ?></div>
        <div class="kpi-foot">Dönem giderleri sonrası</div>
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
        <div class="kpi-label">Sipariş kârı</div>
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

    <?php if ($pp['commission_estimated'] > 0): ?>
      <div class="alert warn">
        <div><strong><?= (int)$pp['commission_estimated'] ?> siparişte komisyon tahmini.</strong>
        Trendyol bu siparişlerde indirimli oranı henüz bildirmedi; tahmin kullanıldı. Oran gelince otomatik düzelir.</div>
      </div>
    <?php endif; ?>

    <?php if (($pp['missing_cost_count'] ?? 0) > 0): ?>
      <div class="alert warn">
        <div><strong><?= (int)$pp['missing_cost_count'] ?> siparişte maliyet yok.</strong>
        Bu siparişleri kâr hesabına dahil etmek için maliyetleri
        <a href="/panel/urunler" style="font-weight:600;color:var(--primary-dark)">Ürün Ayarları</a>'ndan girebilirsin.</div>
      </div>
    <?php endif; ?>

    <?php $showProductChart = sub_can(sub_entitlements($db, $uid), 'reports.basic'); ?>
    <div class="overview-analysis">
    <div class="overview-profit-pair<?= $showProductChart ? ' has-products' : '' ?>">
      <?php app_profit_composition($pp, $label, ledgerLink: true); ?>
      <?php if ($showProductChart): ?>
        <?php app_product_profit_chart(report_group_products(report_product_rows($db, $uid, $mk, $fromSql, $toSql)), $period); ?>
      <?php endif; ?>
    </div>
    <?php app_profit_ledger($pp, $ledger, $period); ?>
    <section class="card overview-trend" aria-label="Kâr görünümü">
      <?php app_finance_chart($days, $isHourly ? 'Saatlik' : 'Günlük'); ?>
    </section>

    <section class="card overview-expenses" aria-labelledby="expense-title">
      <?php
        $expenses = [];
        foreach ($ledger['order_deductions'] + $ledger['period_deductions'] as $name => $amount) {
            $expenses[] = [$name, -$amount / 100];
        }
        $totalCost = ($ledger['sales'] - $ledger['net']) / 100;
        $positive = array_values(array_filter($expenses, static fn(array $item): bool => $item[1] > 0));
        $credits = array_filter($expenses, static fn(array $item): bool => $item[1] < 0);
        usort($positive, static fn(array $a, array $b): int => $b[1] <=> $a[1]);
        $grossCost = array_sum(array_column($positive, 1));
        $share = static fn(float $amount): float => $amount / $grossCost * 100;
      ?>
      <div class="expense-head">
        <h3 id="expense-title">Gider dağılımı</h3>
        <strong><?= view_money($totalCost) ?></strong>
        <span>Toplam gider</span>
      </div>
      <?php if ($positive): ?>
        <div class="expense-composition" aria-hidden="true">
          <?php foreach ($positive as $rank => [$name, $amount]): ?>
            <span data-expense-rank="<?= min($rank, 4) ?>" style="width:<?= $share($amount) ?>%"></span>
          <?php endforeach; ?>
        </div>
        <ol class="expense-ranks">
          <?php foreach ($positive as $rank => [$name, $amount]): ?>
            <li data-expense-rank="<?= min($rank, 4) ?>">
              <span class="expense-name"><i aria-hidden="true"></i><?= view_e($name) ?></span>
              <strong><?= view_money($amount) ?></strong>
              <span class="expense-share"><?= view_pct($share($amount)) ?></span>
            </li>
          <?php endforeach; ?>
        </ol>
      <?php elseif (!$credits): ?>
        <p class="small muted">Bu dönemde gider kalemi yok.</p>
      <?php endif; ?>
      <?php if ($credits): ?>
        <div class="expense-adjustments">
          <small>Gideri azaltan kalemler · paylara dahil değil</small>
          <?php foreach ($credits as [$name, $amount]): ?>
            <div><span><?= view_e($name) ?></span><strong><?= view_money($amount) ?></strong></div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </section>
    </div>

    <div class="overview-metrics">
      <section class="card">
        <div class="card-head"><h3>Sipariş metrikleri</h3></div>
        <div class="breakdown">
          <div class="b-item"><span class="b-label">Sipariş</span><span class="b-value"><?= (int)($pp['count_all'] ?? 0) ?></span></div>
          <div class="b-item"><span class="b-label">Maliyeti tam</span><span class="b-value"><?= (int)$o['count'] ?></span></div>
          <div class="b-item"><span class="b-label">Maliyeti eksik</span><span class="b-value"><?= (int)($pp['missing_cost_count'] ?? 0) ?></span></div>
          <div class="b-item"><span class="b-label">Ortalama sipariş</span><span class="b-value"><?= (int)$o['count'] > 0 ? view_money($o['sale'] / (int)$o['count']) : '—' ?></span></div>
          <div class="b-item"><span class="b-label">İade adedi</span><span class="b-value"><?= (int)($retSum['return_qty'] ?? 0) ?></span></div>
        </div>
      </section>
      <section class="card">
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
      </section>
      <section class="card">
        <div class="card-head"><h3>İade metrikleri</h3></div>
        <div class="breakdown">
          <div class="b-item"><span class="b-label">İade tutarı</span><span class="b-value"><?= view_money((float)($retSum['return_sale'] ?? 0)) ?></span></div>
          <div class="b-item"><span class="b-label">İade kargo zararı</span><span class="b-value"><?= view_money((float)($retSum['return_cargo'] ?? 0)) ?></span></div>
          <div class="b-item"><span class="b-label">İade / satış</span><span class="b-value"><?= view_pct((float)($retSum['ratio'] ?? 0)) ?></span></div>
        </div>
      </section>
      <section class="card">
        <div class="card-head"><h3>Reklam metrikleri</h3></div>
        <div class="breakdown">
          <div class="b-item"><span class="b-label">Reklam harcaması</span><span class="b-value"><?= view_money((float)$pp['ads']) ?></span></div>
          <div class="b-item"><span class="b-label">Reklam / satış</span><span class="b-value"><?= (float)$o['sale'] > 0 ? view_pct((float)$pp['ads'] / (float)$o['sale'] * 100) : '—' ?></span></div>
          <div class="b-item"><span class="b-label">Reklam / kâr</span><span class="b-value"><?= (float)$pp['real_profit'] > 0 ? view_pct((float)$pp['ads'] / (float)$pp['real_profit'] * 100) : '—' ?></span></div>
        </div>
      </section>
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
    echo how_modal_js();
    app_layout_end();
}
