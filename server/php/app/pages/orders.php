<?php
declare(strict_types=1);

/*
 * covisca — sipariş kârlılık listesi (dönem + durum + arama + sayfalama).
 */

require_once __DIR__ . '/../layout.php';
require_once __DIR__ . '/reports.php';

function app_orders_page(PDO $db): void {
    $uid = app_require_user();
    app_require_feature('orders');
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
    }

    $pages = max(1, (int)ceil((int)$tot['c'] / $per));
    $email = app_user_email($db, $uid);

    app_layout_start('Sipariş Kârlılık Analizi', '/panel/rapor/siparis-karlilik', ['email' => $email]);
    app_page_head('Sipariş Kârlılık Analizi', view_date_range($fromSql, $toSql) . ' · ' . (int)$tot['c'] . ' sipariş',
        '<a class="btn btn-ghost btn-sm" href="' . view_e(view_url('/panel/rapor/siparis-karlilik', [
            'period' => $period, 'durum' => $group, 'q' => $q, 'export' => 1,
        ])) . '">Raporu İndir</a>');

    $baseQuery = ['durum' => $group, 'q' => $q, 'sirala' => $orderBy];
    foreach ([
        'min_tutar' => $minTutar, 'max_tutar' => $maxTutar,
        'min_kar' => $minKar, 'max_kar' => $maxKar,
        'min_marj' => $minMarj, 'max_marj' => $maxMarj,
    ] as $k => $v) {
        if ($v !== null) $baseQuery[$k] = (string)$v;
    }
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
      <div class="field" style="margin:0;min-width:220px">
        <label for="q">Sipariş / paket numarası</label>
        <input class="input" id="q" name="q" value="<?= view_e($q) ?>" placeholder="örn. 11914172439">
      </div>
      <?php
      $ranges = [
          'Tutar' => ['min_tutar', 'max_tutar', $minTutar, $maxTutar],
          'Kâr' => ['min_kar', 'max_kar', $minKar, $maxKar],
          'Marj %' => ['min_marj', 'max_marj', $minMarj, $maxMarj],
      ];
      foreach ($ranges as $lab => [$n1, $n2, $v1, $v2]): ?>
        <div class="field" style="margin:0">
          <label><?= view_e($lab) ?> min–maks</label>
          <div style="display:flex;gap:4px">
            <input class="input input-sm" style="width:78px" name="<?= $n1 ?>" value="<?= view_e($v1 !== null ? (string)$v1 : '') ?>" placeholder="min" inputmode="decimal">
            <input class="input input-sm" style="width:78px" name="<?= $n2 ?>" value="<?= view_e($v2 !== null ? (string)$v2 : '') ?>" placeholder="maks" inputmode="decimal">
          </div>
        </div>
      <?php endforeach; ?>
      <div class="field" style="margin:0">
        <label for="sirala">Sırala</label>
        <select class="input" id="sirala" name="sirala">
          <?php foreach (['tarih' => 'Tarih (yeni)', 'tutar_desc' => 'Tutar (azalan)', 'tutar_asc' => 'Tutar (artan)', 'kar_desc' => 'Kâr (azalan)', 'kar_asc' => 'Kâr (artan)', 'marj_desc' => 'Marj (azalan)', 'marj_asc' => 'Marj (artan)'] as $k => $lab): ?>
            <option value="<?= $k ?>" <?= $orderBy === $k ? 'selected' : '' ?>><?= view_e($lab) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <button class="btn" type="submit">Filtrele</button>
      <?php if ($q !== '' || $orderBy !== 'tarih' || $minTutar !== null || $maxTutar !== null || $minKar !== null || $maxKar !== null || $minMarj !== null || $maxMarj !== null): ?>
        <a class="btn btn-ghost" href="<?= view_e(view_url('/panel/rapor/siparis-karlilik', ['period' => $period, 'durum' => $group])) ?>">Temizle</a>
      <?php endif; ?>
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
                <td><button class="btn btn-ghost btn-sm" type="button" onclick="var d=document.getElementById('det-<?= $oid ?>');d.style.display=d.style.display==='none'?'':'none';">Detaylar</button></td>
              </tr>
              <tr id="det-<?= $oid ?>" style="display:none">
                <td colspan="11" style="background:#FBFAF8;padding:14px 16px">
                  <div style="background:#eef4ff;border:1px solid #cfe0ff;border-radius:10px;padding:10px 14px;margin-bottom:10px;font-size:13px;line-height:1.8">
                    <strong>Nasıl hesaplandı?</strong>
                    Satış <?= view_money((float)$r['sale']) ?>
                    − Ürün maliyeti <?= view_money((float)$r['cost']) ?>
                    − Komisyon <?= view_money((float)$r['commission']) ?><?= (int)$r['commission_estimated'] === 1 ? ' (tahmini)' : '' ?>
                    − Kargo <?= view_money((float)$r['cargo']) ?>
                    − Hizmet bedeli <?= view_money((float)$r['service_fee']) ?>
                    − Net KDV <?= view_money((float)$r['net_kdv']) ?>
                    − Stopaj <?= view_money((float)$r['stopaj']) ?>
                    − Ek gider <?= view_money((float)($r['extra_expense'] ?? 0)) ?>
                    <?php if ((int)($r['return_count'] ?? 0) > 0): ?> − İade kargo zararı <?= view_money((float)($r['return_delivery_loss'] ?? 0)) ?><?php endif; ?>
                    = <strong>Net kâr <?= view_money((float)$r['profit']) ?></strong>
                    <span class="small muted"> (Kâr marjı <?= (int)($r['cost_missing'] ?? 0) === 1 ? '—' : view_pct((float)$r['margin']) ?>)</span>
                  </div>
                  <div style="display:flex;gap:18px;flex-wrap:wrap;margin-bottom:10px" class="small">
                    <span>Kargo kaynağı: <strong><?= view_e((string)($r['cargo_source'] ?? '—')) ?></strong></span>
                    <span>Hizmet bedeli: <strong><?= view_money((float)$r['service_fee']) ?></strong></span>
                    <span>Net KDV: <strong><?= view_money((float)$r['net_kdv']) ?></strong></span>
                    <span>Stopaj: <strong><?= view_money((float)$r['stopaj']) ?></strong></span>
                    <span>Ek ürün maliyeti: <strong><?= view_money((float)($r['extra_expense'] ?? 0)) ?></strong></span>
                    <?php if ((int)($r['return_count'] ?? 0) > 0): ?>
                      <span>İade: <strong><?= (int)$r['return_count'] ?> adet</strong> · iade kargo zararı <strong><?= view_money((float)($r['return_delivery_loss'] ?? 0)) ?></strong></span>
                    <?php endif; ?>
                  </div>
                  <?php if (!empty($discByOrder[$oid])): ?>
                    <div class="small" style="margin-bottom:8px">İndirimler:
                      <?= implode(' · ', array_map(static fn($d) => '<strong>' . view_e((string)$d['name']) . '</strong> ' . view_money((float)$d['amount']), $discByOrder[$oid])) ?>
                    </div>
                  <?php endif; ?>
                  <table class="data" style="background:#fff">
                    <thead>
                      <tr><th>Ürün</th><th>Barkod</th><th class="num">Adet</th><th class="num">Satış</th><th class="num">Maliyet</th>
                        <th class="num">Ek maliyet</th><th class="num">Komisyon</th><th class="num">Net KDV</th><th class="num">Stopaj</th><th class="num">Kâr</th></tr>
                    </thead>
                    <tbody>
                      <?php foreach (($linesByOrder[$oid] ?? []) as $ln): ?>
                        <tr>
                          <td style="white-space:normal;min-width:200px"><?= view_e((string)($ln['product_name'] !== '' ? $ln['product_name'] : '—')) ?></td>
                          <td class="mono"><?= view_e((string)$ln['barcode']) ?></td>
                          <td class="num"><?= (int)$ln['quantity'] ?><?php if ((int)$ln['returned_qty'] > 0): ?> <span class="badge warn"><?= (int)$ln['returned_qty'] ?> iade</span><?php endif; ?></td>
                          <td class="num"><?= view_money((float)$ln['sale']) ?></td>
                          <td class="num"><?= view_money((float)$ln['cost']) ?></td>
                          <td class="num"><?= view_money((float)($ln['extra_expense'] ?? 0)) ?></td>
                          <td class="num"><?= view_money((float)((float)$ln['sale'] * (float)$ln['commission_rate'] / 100)) ?> <span class="small muted">%<?= calc_format((float)$ln['commission_rate']) ?></span></td>
                          <td class="num"><?= view_money((float)$ln['net_vat']) ?></td>
                          <td class="num"><?= view_money((float)$ln['stopaj']) ?></td>
                          <td class="num"><strong><?= view_money((float)$ln['item_profit']) ?></strong></td>
                        </tr>
                      <?php endforeach; ?>
                    </tbody>
                  </table>
                </td>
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

    app_layout_end();
}
