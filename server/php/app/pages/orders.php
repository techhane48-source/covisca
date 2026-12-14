<?php
declare(strict_types=1);

/*
 * covisca — sipariş kârlılık listesi (dönem + durum + arama + sayfalama).
 */

require_once __DIR__ . '/../layout.php';
require_once __DIR__ . '/reports.php';
require_once __DIR__ . '/../../lib/how_modal.php';
require_once __DIR__ . '/../../lib/prodphoto.php';

function app_orders_page(PDO $db): void {
    $uid = app_require_user();
    app_require_feature('orders');
    $mk = 'trendyol';

    [$period, $fromSql, $toSql] = app_report_period();

    $statuses = ['aktif' => 'Aktif', 'teslim' => 'Teslim / sevk', 'bekleyen' => 'Bekleyen', 'iptal' => 'İptal / iade', 'hepsi' => 'Tümü'];
    $group = (string)($_GET['durum'] ?? 'aktif');
    if (!array_key_exists($group, $statuses)) $group = 'hepsi';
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
    $numParam = static function (string $k): ?float {
        $v = trim((string)($_GET[$k] ?? ''));
        if ($v === '') return null;
        $v = str_replace([' ', ','], ['', '.'], $v);
        return is_numeric($v) ? (float)$v : null;
    };
    $minTutar = $numParam('min_tutar'); $maxTutar = $numParam('max_tutar');
    $minKar = $numParam('min_kar'); $maxKar = $numParam('max_kar');
    $minMarj = $numParam('min_marj'); $maxMarj = $numParam('max_marj');
    foreach ([
        ['sale', $minTutar, '>='], ['sale', $maxTutar, '<='],
        ['profit', $minKar, '>='], ['profit', $maxKar, '<='],
        ['margin', $minMarj, '>='], ['margin', $maxMarj, '<='],
    ] as [$col, $val, $op]) {
        if ($val !== null) { $where[] = $col . ' ' . $op . ' ?'; $args[] = $val; }
    }
    $orderBy = (string)($_GET['sirala'] ?? 'tarih');
    $orderSql = match ($orderBy) {
        'tutar_asc' => 'sale ASC, id DESC',
        'tutar_desc' => 'sale DESC, id DESC',
        'kar_desc' => 'profit DESC, id DESC',
        'kar_asc' => 'profit ASC, id DESC',
        'marj_desc' => 'margin DESC, id DESC',
        'marj_asc' => 'margin ASC, id DESC',
        default => 'order_date DESC, id DESC',
    };
    if (!in_array($orderBy, ['tarih', 'tutar_asc', 'tutar_desc', 'kar_desc', 'kar_asc', 'marj_desc', 'marj_asc'], true)) $orderBy = 'tarih';
    $whereSql = implode(' AND ', $where);

    $st = $db->prepare("SELECT COUNT(*) c, COALESCE(SUM(sale),0) s, COALESCE(SUM(profit),0) p FROM orders WHERE $whereSql");
    $st->execute($args);
    $tot = $st->fetch(PDO::FETCH_ASSOC) ?: ['c' => 0, 's' => 0, 'p' => 0];

    if (isset($_GET['export'])) {
        app_require_feature('export.excel');
        $st = $db->prepare("SELECT order_number, package_id, status, order_date, sale, cost, extra_expense, commission, cargo,
                                   service_fee, net_kdv, stopaj, profit, margin, cost_missing
                            FROM orders WHERE $whereSql ORDER BY $orderSql");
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

    $listSql = "SELECT id, order_number, package_id, status, order_date, sale, cost, commission, cargo,
                       cargo_source, commission_estimated, cost_missing, service_fee, net_kdv, stopaj, profit, margin, extra_expense,
                       return_count, return_delivery_loss
                FROM orders WHERE $whereSql ORDER BY $orderSql LIMIT $per OFFSET $offset";
    $st = $db->prepare($listSql);
    $st->execute($args);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);

    // Sipariş detayı: satır kırılımı + indirimler (melontik "Detaylar").
    $linesByOrder = [];
    $discByOrder = [];
    $imgMap = [];
    if ($rows) {
        $ids = array_map(static fn($r) => (int)$r['id'], $rows);
        $in = implode(',', array_fill(0, count($ids), '?'));
        $lq = $db->prepare("SELECT order_id, barcode, product_name, quantity, sale, cost, extra_expense, commission_rate,
                                  vat_rate, net_vat, stopaj, item_profit, returned_qty, delivery_type
                           FROM order_lines WHERE order_id IN ($in) ORDER BY id");
        $lq->execute($ids);
        foreach ($lq->fetchAll(PDO::FETCH_ASSOC) as $ln) $linesByOrder[(int)$ln['order_id']][] = $ln;
        $dq = $db->prepare("SELECT order_id, name, amount FROM order_discounts WHERE order_id IN ($in) ORDER BY id");
        $dq->execute($ids);
        foreach ($dq->fetchAll(PDO::FETCH_ASSOC) as $d) $discByOrder[(int)$d['order_id']][] = $d;
        $allBc = [];
        foreach ($linesByOrder as $lls) { foreach ($lls as $ln) { $allBc[] = (string)$ln['barcode']; } }
        $imgMap = products_image_map($db, $uid, $mk, $allBc);
    }

    $pages = max(1, (int)ceil((int)$tot['c'] / $per));
    $email = app_user_email($db, $uid);

    $baseQuery = ['durum' => $group, 'q' => $q, 'sirala' => $orderBy];
    foreach ([
        'min_tutar' => $minTutar, 'max_tutar' => $maxTutar,
        'min_kar' => $minKar, 'max_kar' => $maxKar,
        'min_marj' => $minMarj, 'max_marj' => $maxMarj,
    ] as $k => $v) {
        if ($v !== null) $baseQuery[$k] = (string)$v;
    }
    $ranges = [
        'Tutar (₺)' => ['min_tutar', 'max_tutar', $minTutar, $maxTutar],
        'Kâr (₺)' => ['min_kar', 'max_kar', $minKar, $maxKar],
        'Marj (%)' => ['min_marj', 'max_marj', $minMarj, $maxMarj],
    ];
    $rangeCount = count($baseQuery) - 3;
    $advancedCount = $rangeCount + (int)($orderBy !== 'tarih');

    app_layout_start('Sipariş Kârlılık Analizi', '/panel/rapor/siparis-karlilik', ['email' => $email]);
    app_page_head('Sipariş Kârlılık Analizi', view_date_range($fromSql, $toSql) . ' · ' . (int)$tot['c'] . ' sipariş',
        '<a class="btn btn-ghost btn-sm" href="' . view_e(view_url('/panel/rapor/siparis-karlilik', ['period' => $period, 'export' => 1] + $baseQuery)) . '">Raporu İndir</a>');
    app_report_date_filters('/panel/rapor/siparis-karlilik', $period, $baseQuery);
    ?>

    <form class="card workspace-filters" method="get" action="/panel/rapor/siparis-karlilik" aria-label="Sipariş filtreleri">
      <input type="hidden" name="period" value="<?= view_e($period) ?>">
      <div class="workspace-filter-row">
        <div class="field workspace-filter-search">
          <label for="q">Sipariş / paket numarası</label>
          <input class="input" id="q" name="q" value="<?= view_e($q) ?>" placeholder="Sipariş veya paket numarası">
        </div>
        <div class="field">
          <label for="durum">Sipariş durumu</label>
          <select class="input" id="durum" name="durum">
            <?php foreach ($statuses as $key => $label): ?>
              <option value="<?= $key ?>"<?= $group === $key ? ' selected' : '' ?>><?= view_e($label) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="workspace-filter-actions">
          <button class="btn" type="submit">Filtrele</button>
          <?php if ($q !== '' || $group !== 'aktif' || $advancedCount > 0): ?>
            <a class="btn btn-ghost" href="<?= view_e(view_url('/panel/rapor/siparis-karlilik', ['period' => $period])) ?>">Temizle</a>
          <?php endif; ?>
        </div>
      </div>
      <details class="workspace-filter-disclosure"<?= $advancedCount > 0 ? ' open' : '' ?>>
        <summary class="workspace-filter-summary">Gelişmiş filtreler<?= $advancedCount ? ' (' . $advancedCount . ')' : '' ?></summary>
        <div class="workspace-filter-fields">
          <?php foreach ($ranges as $label => [$minName, $maxName, $min, $max]): ?>
            <?php app_filter_range($label, $minName, $maxName, $min, $max); ?>
          <?php endforeach; ?>
          <div class="field">
            <label for="sirala">Sıralama</label>
            <select class="input input-sm" id="sirala" name="sirala">
              <?php foreach (['tarih' => 'En yeni sipariş', 'tutar_desc' => 'En yüksek tutar', 'tutar_asc' => 'En düşük tutar', 'kar_desc' => 'En yüksek kâr', 'kar_asc' => 'En düşük kâr', 'marj_desc' => 'En yüksek marj', 'marj_asc' => 'En düşük marj'] as $key => $label): ?>
                <option value="<?= $key ?>"<?= $orderBy === $key ? ' selected' : '' ?>><?= view_e($label) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
        </div>
      </details>
    </form>

    <p class="workspace-filter-totals">
      Toplam satış <strong><?= view_money((float)$tot['s']) ?></strong>
      <span aria-hidden="true">·</span>
      Toplam kâr <strong><?= view_money((float)$tot['p']) ?></strong>
    </p>

    <div class="card">
      <div class="table-wrap">
        <table class="data">
          <thead>
            <tr>
              <th>Sipariş</th><th>Tarih</th><th>Durum</th>
              <th class="num">Satış</th><th class="num">Maliyet</th><th class="num">Komisyon</th>
              <th class="num">Kargo</th><th class="num">Kâr</th><th class="num">Kâr Oranı</th><th class="num">Kâr Marjı</th><th></th>
            </tr>
          </thead>
          <tbody>
            <?php if (!$rows): ?>
              <tr><td colspan="11" class="muted" style="padding:24px;text-align:center">Kayıt yok.</td></tr>
            <?php endif; ?>
            <?php foreach ($rows as $r): [$sl, $tone] = view_status((string)$r['status']); $oid = (int)$r['id']; ?>
              <tr>
                <td class="mono"><?= view_e((string)$r['order_number']) ?><?php if ((string)$r['package_id'] !== ''): ?><div class="small muted mono">paket <?= view_e((string)$r['package_id']) ?></div><?php endif; ?></td>
                <td><?= view_date((string)$r['order_date'], true) ?></td>
                <td><span class="badge <?= view_e($tone) ?>"><?= view_e($sl) ?></span></td>
                <td class="num"><?= view_money((float)$r['sale']) ?></td>
                <td class="num"><?= view_money((float)$r['cost']) ?></td>
                <td class="num"><?= view_money((float)$r['commission']) ?><?php if ((int)$r['commission_estimated'] === 1): ?> <span class="badge warn">tahmini</span><?php endif; ?></td>
                <td class="num"><?= view_money((float)$r['cargo']) ?></td>
                <td class="num"><strong><?= view_money((float)$r['profit']) ?></strong><?php if ((int)($r['cost_missing'] ?? 0) === 1): ?> <span class="badge warn">maliyet yok</span><?php endif; ?></td>
                <td class="num"><?= (int)($r['cost_missing'] ?? 0) === 1 || (float)$r['cost'] <= 0 ? '—' : view_pct((float)$r['profit'] / (float)$r['cost'] * 100) ?></td>
                <td class="num"><?= (int)($r['cost_missing'] ?? 0) === 1 ? '—' : view_pct((float)$r['margin']) ?></td>
                <td><?php $fl = $linesByOrder[$oid][0] ?? []; $detFoto = (string)($imgMap[(string)($fl['barcode'] ?? '')] ?? ''); ?>
                <button type="button" class="how-btn detay-btn" data-price="<?= (float)$r['sale'] ?>" data-cost="<?= (float)$r['cost'] + (float)($r['extra_expense'] ?? 0) ?>" data-cargo="<?= (float)$r['cargo'] ?>" data-kom="<?= (float)$r['commission'] ?>" data-oran="<?= $r['sale'] > 0 ? round((float)$r['commission'] / (float)$r['sale'] * 100, 2) : 0 ?>" data-reklam="0" data-stopaj="<?= (float)$r['stopaj'] ?>" data-kdv="<?= (float)$r['net_kdv'] ?>" data-ceza="<?= (float)($r['return_delivery_loss'] ?? 0) ?>" data-hizmet="<?= (float)$r['service_fee'] ?>" data-kar="<?= (float)$r['profit'] ?>" data-title="<?= view_e((string)($fl['product_name'] ?? '')) ?>" data-size="Sipariş #<?= view_e((string)$r['order_number']) ?> · <?= count($linesByOrder[$oid] ?? []) ?> Kalem" data-barcode="<?= view_e((string)($fl['barcode'] ?? '')) ?>" data-foto="<?= view_e($detFoto) ?>" data-lab="Bu siparişteki net kârınız" data-order="1"><i>ℹ</i> Detaylar</button></td>
              </tr>

            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php if ($pages > 1): ?>
        <div style="display:flex;gap:6px;justify-content:center;margin-top:14px">
          <?php for ($i = 1; $i <= min($pages, 12); $i++): ?>
            <a class="tab<?= $i === $page ? ' is-active' : '' ?>" href="<?= view_e(view_url('/panel/rapor/siparis-karlilik', ['sayfa' => $i, 'period' => $period] + $baseQuery)) ?>"><?= $i ?></a>
          <?php endfor; ?>
          <?php if ($pages > 12): ?><span class="small muted" style="align-self:center">… <?= $pages ?> sayfa</span><?php endif; ?>
        </div>
      <?php endif; ?>
    </div>
    <?php
    echo how_modal_html();
    echo how_modal_js();
    app_layout_end();
}
