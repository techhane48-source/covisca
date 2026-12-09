<?php
declare(strict_types=1);

/*
 * covisca — sipariş kârlılık listesi (dönem + durum + arama + sayfalama).
 */

require_once __DIR__ . '/../layout.php';
require_once __DIR__ . '/reports.php';

function app_orders_page(PDO $db): void {
    $uid = app_require_user();
    $mk = 'trendyol';

    [$period, $fromSql, $toSql] = app_report_period();

    $group = (string)($_GET['durum'] ?? 'aktif');
    $q = trim((string)($_GET['q'] ?? ''));
    $page = max(1, (int)($_GET['sayfa'] ?? 1));
    $per = 100;
    $offset = ($page - 1) * $per;

    $where = ['user_id = ?', 'marketplace = ?', 'order_date >= ?', 'order_date < ?'];
    $args = [$uid, $mk, $fromSql, $toSql];

    if ($group === 'aktif') {
        $where[] = "LOWER(status) NOT IN ('cancelled','returned','unsupplied')";
    } elseif ($group === 'teslim') {
        $where[] = "LOWER(status) IN ('delivered','shipped','invoiced')";
    } elseif ($group === 'bekleyen') {
        $where[] = "LOWER(status) NOT IN ('delivered','shipped','invoiced','cancelled','returned','unsupplied')";
    } elseif ($group === 'iptal') {
        $where[] = "LOWER(status) IN ('cancelled','returned','unsupplied')";
    }
    if ($q !== '') {
        $where[] = '(order_number LIKE ? OR package_id LIKE ?)';
        $args[] = '%' . $q . '%';
        $args[] = '%' . $q . '%';
    }
    $whereSql = implode(' AND ', $where);

    $st = $db->prepare("SELECT COUNT(*) c, COALESCE(SUM(sale),0) s, COALESCE(SUM(profit),0) p FROM orders WHERE $whereSql");
    $st->execute($args);
    $tot = $st->fetch(PDO::FETCH_ASSOC) ?: ['c' => 0, 's' => 0, 'p' => 0];

    if (isset($_GET['export'])) {
        $st = $db->prepare("SELECT order_number, package_id, status, order_date, sale, cost, extra_expense, commission, cargo,
                                   service_fee, net_kdv, stopaj, profit, margin, cost_missing
                            FROM orders WHERE $whereSql ORDER BY order_date DESC, id DESC");
        $st->execute($args);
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
        report_xlsx('covisca-siparis-karlilik.xlsx',
            ['Sipariş No', 'Paket', 'Tarih', 'Durum', 'Satış', 'Maliyet', 'Ekstra Gider', 'Komisyon', 'Kargo', 'Hizmet Bedeli', 'Net KDV', 'Stopaj', 'Kâr', 'Marj %'], $out, 'Sipariş Kârlılık');
    }

    $listSql = "SELECT order_number, package_id, status, order_date, sale, cost, commission, cargo,
                       cargo_source, commission_estimated, cost_missing, service_fee, net_kdv, stopaj, profit, margin
                FROM orders WHERE $whereSql ORDER BY order_date DESC, id DESC LIMIT $per OFFSET $offset";
    $st = $db->prepare($listSql);
    $st->execute($args);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);

    $pages = max(1, (int)ceil((int)$tot['c'] / $per));
    $email = app_user_email($db, $uid);

    app_layout_start('Sipariş Kârlılık Analizi', '/panel/rapor/siparis-karlilik', ['email' => $email]);
    app_page_head('Sipariş Kârlılık Analizi', view_date_range($fromSql, $toSql) . ' · ' . (int)$tot['c'] . ' sipariş',
        '<a class="btn btn-ghost btn-sm" href="' . view_e(view_url('/panel/rapor/siparis-karlilik', [
            'period' => $period, 'durum' => $group, 'q' => $q, 'export' => 1,
        ])) . '">Raporu İndir</a>');

    $baseQuery = ['durum' => $group, 'q' => $q];
    ?>

    <?php app_report_tabs('/panel/rapor/siparis-karlilik', $period, $baseQuery); ?>

    <div class="tabs" style="margin-bottom:12px">
      <?php foreach (['aktif' => 'Aktif', 'teslim' => 'Teslim/sevk', 'bekleyen' => 'Bekleyen', 'iptal' => 'İptal/iade', 'hepsi' => 'Hepsi'] as $k => $lab): ?>
        <a class="tab<?= $group === $k ? ' is-active' : '' ?>" href="<?= view_e(view_url('/panel/rapor/siparis-karlilik', ['durum' => $k, 'period' => $period] + $baseQuery)) ?>"><?= view_e($lab) ?></a>
      <?php endforeach; ?>
    </div>

    <form class="card" method="get" action="/panel/rapor/siparis-karlilik" style="display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap;margin-bottom:14px">
      <input type="hidden" name="period" value="<?= view_e($period) ?>">
      <input type="hidden" name="durum" value="<?= view_e($group) ?>">
      <div class="field" style="margin:0;min-width:260px">
        <label for="q">Sipariş / paket numarası</label>
        <input class="input" id="q" name="q" value="<?= view_e($q) ?>" placeholder="örn. 11914172439">
      </div>
      <button class="btn" type="submit">Ara</button>
      <?php if ($q !== ''): ?><a class="btn btn-ghost" href="<?= view_e(view_url('/panel/rapor/siparis-karlilik', ['period' => $period, 'durum' => $group])) ?>">Temizle</a><?php endif; ?>
      <span class="small muted" style="margin-left:auto">
        Toplam satış <strong><?= view_money((float)$tot['s']) ?></strong> ·
        toplam kâr <strong><?= view_money((float)$tot['p']) ?></strong>
      </span>
    </form>

    <div class="card">
      <div class="table-wrap">
        <table class="data">
          <thead>
            <tr>
              <th>Sipariş</th><th>Tarih</th><th>Durum</th>
              <th class="num">Satış</th><th class="num">Maliyet</th><th class="num">Komisyon</th>
              <th class="num">Kargo</th><th class="num">Kâr</th><th class="num">Marj</th>
            </tr>
          </thead>
          <tbody>
            <?php if (!$rows): ?>
              <tr><td colspan="9" class="muted" style="padding:24px;text-align:center">Kayıt yok.</td></tr>
            <?php endif; ?>
            <?php foreach ($rows as $r): [$sl, $tone] = view_status((string)$r['status']); ?>
              <tr>
                <td class="mono"><?= view_e((string)$r['order_number']) ?></td>
                <td><?= view_date((string)$r['order_date'], true) ?></td>
                <td><span class="badge <?= view_e($tone) ?>"><?= view_e($sl) ?></span></td>
                <td class="num"><?= view_money((float)$r['sale']) ?></td>
                <td class="num"><?= view_money((float)$r['cost']) ?></td>
                <td class="num"><?= view_money((float)$r['commission']) ?><?php if ((int)$r['commission_estimated'] === 1): ?> <span class="badge warn">tahmini</span><?php endif; ?></td>
                <td class="num"><?= view_money((float)$r['cargo']) ?></td>
                <td class="num"><strong><?= view_money((float)$r['profit']) ?></strong><?php if ((int)($r['cost_missing'] ?? 0) === 1): ?> <span class="badge warn">maliyet yok</span><?php endif; ?></td>
                <td class="num"><?= (int)($r['cost_missing'] ?? 0) === 1 ? '—' : view_pct((float)$r['margin']) ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php if ($pages > 1): ?>
        <div style="display:flex;gap:6px;justify-content:center;margin-top:14px">
          <?php for ($i = 1; $i <= min($pages, 12); $i++): ?>
            <a class="tab<?= $i === $page ? ' is-active' : '' ?>" href="<?= view_e(view_url('/panel/rapor/siparis-karlilik', ['sayfa' => $i] + $baseQuery)) ?>"><?= $i ?></a>
          <?php endfor; ?>
          <?php if ($pages > 12): ?><span class="small muted" style="align-self:center">… <?= $pages ?> sayfa</span><?php endif; ?>
        </div>
      <?php endif; ?>
    </div>
    <?php

    app_layout_end();
}
