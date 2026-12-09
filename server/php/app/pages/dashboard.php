<?php
declare(strict_types=1);

/*
 * covisca — dashboard: dönem net kârı + gider kalemleri + son siparişler.
 */

require_once __DIR__ . '/../layout.php';

function app_dashboard_page(PDO $db): void {
    $uid = app_require_user();
    $mk = 'trendyol';

    $intg = $db->prepare('SELECT status, last_error, last_sync_at, last_full_sync_at FROM integrations WHERE user_id = ? AND marketplace = ? ORDER BY id LIMIT 1');
    $intg->execute([$uid, $mk]);
    $intgRow = $intg->fetch(PDO::FETCH_ASSOC) ?: null;

    // dönem
    $tz = new DateTimeZone('Europe/Istanbul');
    $now = new DateTimeImmutable('now', $tz);
    $period = (string)($_GET['period'] ?? '30');
    if (!in_array($period, ['today', '7', '30', 'month'], true)) $period = '30';
    $from = match ($period) {
        'today' => $now->setTime(0, 0),
        '7'     => $now->modify('-6 days')->setTime(0, 0),
        'month' => $now->modify('first day of this month')->setTime(0, 0),
        default => $now->modify('-29 days')->setTime(0, 0),
    };
    $fromSql = $from->format('Y-m-d H:i:s');
    $toSql = $now->format('Y-m-d H:i:s');

    $pp = period_profit_summary($db, $uid, $mk, $fromSql, $toSql);
    $o = $pp['orders'];

    $st = $db->prepare('SELECT COUNT(*) t, COALESCE(SUM(CASE WHEN cost IS NULL OR cost <= 0 THEN 1 ELSE 0 END),0) m FROM products WHERE user_id = ? AND marketplace = ?');
    $st->execute([$uid, $mk]);
    $prod = $st->fetch(PDO::FETCH_ASSOC) ?: ['t' => 0, 'm' => 0];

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
        '7'     => 'Son 7 gün',
        'month' => 'Bu ay',
        default => 'Son 30 gün',
    };

    $email = app_user_email($db, $uid);

    app_layout_start('Dashboard', '/panel', ['email' => $email]);
    app_page_head('Dashboard', 'Dönem: ' . view_date($fromSql) . ' – ' . view_date($toSql));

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
      <?php foreach (['today' => 'Bugün', '7' => 'Son 7 gün', '30' => 'Son 30 gün', 'month' => 'Bu ay'] as $k => $lab): ?>
        <a class="tab<?= $period === $k ? ' is-active' : '' ?>" href="<?= view_e(view_url('/panel', ['period' => $k])) ?>"><?= view_e($lab) ?></a>
      <?php endforeach; ?>
      <span class="small muted" style="align-self:center;margin-left:6px">
        Son senkron: <?= view_date((string)($intgRow['last_sync_at'] ?? ''), true) ?>
      </span>
    </div>

    <div class="kpi-grid">
      <div class="kpi is-hero">
        <div class="kpi-label">Gerçek net kâr · <?= view_e($label) ?></div>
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
        <div class="kpi-foot"><?= (int)($pp['count_all'] ?? $o['count']) ?> sipariş · maliyeti olan <?= view_money($o['sale']) ?></div>
      </div>
      <div class="kpi">
        <div class="kpi-label">Sipariş neti</div>
        <div class="kpi-value"><?= view_money($o['profit']) ?></div>
        <div class="kpi-foot">reklam/ceza hariç</div>
      </div>
      <div class="kpi">
        <div class="kpi-label">Kâr marjı</div>
        <div class="kpi-value"><?= (int)$o['count'] > 0 ? view_pct($o['sale'] > 0 ? $o['profit'] / $o['sale'] * 100 : 0) : '—' ?></div>
        <div class="kpi-foot">kâr / satış</div>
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
        Bu siparişler kâr hesabına katılmadı (melontik ile aynı davranış). Maliyetleri
        <a href="/panel/urunler" style="font-weight:600;color:var(--primary-dark)">Ürün Ayarları</a>'ndan girebilirsin.</div>
      </div>
    <?php endif; ?>

    <div class="card">
      <div class="card-head">
        <h3>Gider kalemleri</h3>
        <span class="spacer"></span>
        <span class="small muted">KDV hariç/ dahil karışık değil — hepsi kârdan düşülen net tutarlar</span>
      </div>
      <div class="breakdown">
        <?php
        $items = [
            ['Ürün maliyeti', $o['cost']],
            ['Ekstra gider', $o['extra_expense'] ?? 0.0],
            ['Komisyon', $o['commission']],
            ['Kargo', $o['cargo']],
            ['Hizmet bedeli', $o['service_fee']],
            ['Net KDV', $o['net_kdv']],
            ['Stopaj', $o['stopaj']],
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
    <?php

    app_layout_end();
}
