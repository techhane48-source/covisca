<?php
declare(strict_types=1);

/*
 * covisca — Ürün Kârlılık Analizi (dönem, ürün bazında).
 */

require_once __DIR__ . '/../layout.php';
require_once __DIR__ . '/../../lib/reports.php';

function app_report_period(): array {
    $tz = new DateTimeZone('Europe/Istanbul');
    $now = new DateTimeImmutable('now', $tz);
    $period = (string)($_GET['period'] ?? '30');
    if (!in_array($period, ['today', '7', '30', 'month'], true)) $period = '30';
    $from = match ($period) {
        'today' => $now->setTime(0, 0),
        '7' => $now->modify('-6 days')->setTime(0, 0),
        'month' => $now->modify('first day of this month')->setTime(0, 0),
        default => $now->modify('-29 days')->setTime(0, 0),
    };
    return [$period, $from->format('Y-m-d H:i:s'), $now->format('Y-m-d H:i:s'), $from];
}

function app_report_tabs(string $base, string $period, array $extra = []): void {
    echo '<div class="tabs" style="margin-bottom:12px">';
    foreach (['today' => 'Bugün', '7' => 'Son 7 gün', '30' => 'Son 30 gün', 'month' => 'Bu ay'] as $k => $lab) {
        $href = view_url($base, array_merge($extra, ['period' => $k]));
        echo '<a class="tab' . ($period === $k ? ' is-active' : '') . '" href="' . view_e($href) . '">' . view_e($lab) . '</a>';
    }
    echo '</div>';
}

function report_csv(string $filename, array $header, array $rows): never {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fwrite($out, implode(';', $header) . "\n");
    foreach ($rows as $r) {
        fwrite($out, implode(';', array_map(static fn($v) => csv_escape((string)$v), $r)) . "\n");
    }
    fclose($out);
    exit;
}

function app_report_products_page(PDO $db): void {
    $uid = app_require_user();
    $mk = 'trendyol';
    [$period, $fromSql, $toSql, $from] = app_report_period();

    $rows = report_product_rows($db, $uid, $mk, $fromSql, $toSql);

    $q = trim((string)($_GET['q'] ?? ''));
    $cat = trim((string)($_GET['kategori'] ?? ''));
    $cats = [];
    foreach ($rows as $r) {
        if ($r['category'] !== '') $cats[$r['category']] = true;
    }
    $cats = array_keys($cats);
    sort($cats);

    if ($q !== '' || $cat !== '') {
        $rows = array_values(array_filter($rows, static function ($r) use ($q, $cat) {
            if ($cat !== '' && $r['category'] !== $cat) return false;
            if ($q !== '' && mb_stripos($r['barcode'] . ' ' . $r['name'], $q) === false) return false;
            return true;
        }));
    }

    $totSale = $totQty = $totCost = 0;
    $totProfit = 0.0;
    $totReturn = 0.0;
    foreach ($rows as $r) {
        $totSale += $r['sale'];
        $totQty += $r['qty'];
        $totCost += $r['cost'];
        $totProfit += $r['profit'];
        $totReturn += $r['return_cargo'];
    }

    if (isset($_GET['export'])) {
        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                $r['barcode'], $r['name'], $r['category'], calc_format($r['sale']), $r['qty'], calc_format($r['profit']),
                calc_format($r['return_cargo']),
                $r['cost'] > 0 ? calc_format($r['profit'] / $r['cost'] * 100) : '0,00',
                $r['sale'] > 0 ? calc_format($r['profit'] / $r['sale'] * 100) : '0,00',
            ];
        }
        report_csv('covisca-urun-karlilik.csv',
            ['Barkod', 'Ürün', 'Kategori', 'Satış', 'Adet', 'Kâr', 'İade Kargo Zararı', 'Kâr Oranı %', 'Kâr Marjı %'], $out);
    }

    $email = app_user_email($db, $uid);
    app_layout_start('Ürün Kârlılık Analizi', '/panel/rapor/urun-karlilik', ['email' => $email]);
    app_page_head('Ürün Kârlılık Analizi', view_date($fromSql) . ' – ' . view_date($toSql) . ' · ' . count($rows) . ' ürün',
        '<a class="btn btn-ghost btn-sm" href="' . view_e(view_url('/panel/rapor/urun-karlilik', ['period' => $period, 'q' => $q, 'kategori' => $cat, 'export' => 1])) . '">Raporu İndir</a>');
    app_report_tabs('/panel/rapor/urun-karlilik', $period, ['q' => $q, 'kategori' => $cat]);
    ?>

    <form class="card" method="get" action="/panel/rapor/urun-karlilik" style="display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap;margin-bottom:14px">
      <input type="hidden" name="period" value="<?= view_e($period) ?>">
      <div class="field" style="margin:0;min-width:260px">
        <label for="q">Ürün / barkod</label>
        <input class="input" id="q" name="q" value="<?= view_e($q) ?>" placeholder="Ürün adı veya barkod">
      </div>
      <div class="field" style="margin:0">
        <label for="kategori">Kategori</label>
        <select class="input" id="kategori" name="kategori">
          <option value="">Tümü</option>
          <?php foreach ($cats as $c): ?><option value="<?= view_e($c) ?>" <?= $cat === $c ? 'selected' : '' ?>><?= view_e($c) ?></option><?php endforeach; ?>
        </select>
      </div>
      <button class="btn" type="submit">Filtrele</button>
      <a class="btn btn-ghost" href="/panel/rapor/urun-karlilik">Temizle</a>
    </form>

    <div class="mcard">
      <div class="mtable-wrap">
        <table class="mtable">
          <thead>
            <tr>
              <th>Ürün</th><th>Kategori</th><th class="num">Satış</th><th class="num">Adet</th>
              <th class="num">Kâr</th><th class="num">İade Kargo Zararı</th><th class="num">Kâr Oranı</th><th class="num">Kâr Marjı</th>
            </tr>
          </thead>
          <tbody>
            <?php if (!$rows): ?>
              <tr><td colspan="8" style="padding:26px;text-align:center;color:var(--muted)">Kayıt yok.</td></tr>
            <?php endif; ?>
            <?php foreach ($rows as $r): ?>
              <tr>
                <td style="min-width:240px">
                  <div class="mprod-title"><?= view_e($r['name'] !== '' ? $r['name'] : $r['barcode']) ?></div>
                  <div class="mprod-meta mono"><?= view_e($r['barcode']) ?></div>
                </td>
                <td><?= view_e($r['category'] !== '' ? $r['category'] : '—') ?></td>
                <td class="num"><?= view_money($r['sale']) ?></td>
                <td class="num"><?= (int)$r['qty'] ?></td>
                <td class="num"><strong><?= view_money($r['profit']) ?></strong></td>
                <td class="num"><?= view_money($r['return_cargo']) ?></td>
                <td class="num"><?= $r['cost'] > 0 ? view_pct($r['profit'] / $r['cost'] * 100) : '—' ?></td>
                <td class="num"><?= $r['sale'] > 0 ? view_pct($r['profit'] / $r['sale'] * 100) : '—' ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
          <tfoot>
            <tr style="background:#FFF7F4;font-weight:700">
              <td>Toplam</td><td></td>
              <td class="num"><?= view_money($totSale) ?></td>
              <td class="num"><?= $totQty ?></td>
              <td class="num"><?= view_money($totProfit) ?></td>
              <td class="num"><?= view_money($totReturn) ?></td>
              <td class="num"><?= $totCost > 0 ? view_pct($totProfit / $totCost * 100) : '—' ?></td>
              <td class="num"><?= $totSale > 0 ? view_pct($totProfit / $totSale * 100) : '—' ?></td>
            </tr>
          </tfoot>
        </table>
      </div>
    </div>
    <?php
    app_layout_end();
}

function app_report_categories_page(PDO $db): void {
    $uid = app_require_user();
    $mk = 'trendyol';
    [$period, $fromSql, $toSql] = app_report_period();

    $rows = report_category_rows(report_product_rows($db, $uid, $mk, $fromSql, $toSql));

    $totSale = 0.0; $totProfit = 0.0; $totCost = 0.0;
    foreach ($rows as $r) { $totSale += $r['sale']; $totProfit += $r['profit']; $totCost += $r['cost']; }

    if (isset($_GET['export'])) {
        $out = [];
        foreach ($rows as $r) {
            $out[] = [$r['category'], calc_format($r['sale']), $r['qty'], calc_format($r['profit']),
                $r['cost'] > 0 ? calc_format($r['profit'] / $r['cost'] * 100) : '0,00',
                $r['sale'] > 0 ? calc_format($r['profit'] / $r['sale'] * 100) : '0,00'];
        }
        report_csv('covisca-kategori-karlilik.csv', ['Kategori', 'Satış', 'Adet', 'Kâr', 'Kâr Oranı %', 'Kâr Marjı %'], $out);
    }

    $email = app_user_email($db, $uid);
    app_layout_start('Kategori Kârlılık Analizi', '/panel/rapor/kategori-karlilik', ['email' => $email]);
    app_page_head('Kategori Kârlılık Analizi', view_date($fromSql) . ' – ' . view_date($toSql),
        '<a class="btn btn-ghost btn-sm" href="' . view_e(view_url('/panel/rapor/kategori-karlilik', ['period' => $period, 'export' => 1])) . '">Raporu İndir</a>');
    app_report_tabs('/panel/rapor/kategori-karlilik', $period);
    ?>

    <div class="mcard">
      <div class="mtable-wrap">
        <table class="mtable">
          <thead>
            <tr><th>Kategori</th><th class="num">Satış</th><th class="num">Adet</th><th class="num">Kâr</th><th class="num">Kâr Oranı</th><th class="num">Kâr Marjı</th></tr>
          </thead>
          <tbody>
            <?php if (!$rows): ?><tr><td colspan="6" style="padding:26px;text-align:center;color:var(--muted)">Kayıt yok.</td></tr><?php endif; ?>
            <?php foreach ($rows as $r): ?>
              <tr>
                <td><?= view_e($r['category']) ?></td>
                <td class="num"><?= view_money($r['sale']) ?></td>
                <td class="num"><?= (int)$r['qty'] ?></td>
                <td class="num"><strong><?= view_money($r['profit']) ?></strong></td>
                <td class="num"><?= $r['cost'] > 0 ? view_pct($r['profit'] / $r['cost'] * 100) : '—' ?></td>
                <td class="num"><?= $r['sale'] > 0 ? view_pct($r['profit'] / $r['sale'] * 100) : '—' ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
          <tfoot>
            <tr style="background:#FFF7F4;font-weight:700">
              <td>Toplam</td>
              <td class="num"><?= view_money($totSale) ?></td>
              <td class="num"></td>
              <td class="num"><?= view_money($totProfit) ?></td>
              <td class="num"><?= $totCost > 0 ? view_pct($totProfit / $totCost * 100) : '—' ?></td>
              <td class="num"><?= $totSale > 0 ? view_pct($totProfit / $totSale * 100) : '—' ?></td>
            </tr>
          </tfoot>
        </table>
      </div>
    </div>
    <?php
    app_layout_end();
}

function app_report_returns_page(PDO $db): void {
    $uid = app_require_user();
    $mk = 'trendyol';
    [$period, $fromSql, $toSql] = app_report_period();

    $rows = report_product_rows($db, $uid, $mk, $fromSql, $toSql);
    $sum = report_return_summary($rows);

    // Ürün bazında iade kırılımı
    $byProduct = array_values(array_filter($rows, static fn($r) => $r['return_sale'] > 0 || $r['return_cargo'] > 0));
    usort($byProduct, static fn($x, $y) => $y['return_cargo'] <=> $x['return_cargo']);

    $email = app_user_email($db, $uid);
    app_layout_start('İade Zarar Analizi', '/panel/rapor/iade-zarar', ['email' => $email]);
    app_page_head('İade Zarar Analizi', view_date($fromSql) . ' – ' . view_date($toSql));
    app_report_tabs('/panel/rapor/iade-zarar', $period);
    ?>

    <div class="kpi-grid">
      <div class="kpi">
        <div class="kpi-label">İade tutarı</div>
        <div class="kpi-value"><?= view_money($sum['return_sale']) ?></div>
        <div class="kpi-foot"><?= (int)$sum['return_qty'] ?> adet</div>
      </div>
      <div class="kpi">
        <div class="kpi-label">İade kargo zararı</div>
        <div class="kpi-value"><?= view_money($sum['return_cargo']) ?></div>
        <div class="kpi-foot">iade edilen siparişlerin kargo payı</div>
      </div>
      <div class="kpi">
        <div class="kpi-label">Toplam satış</div>
        <div class="kpi-value"><?= view_money($sum['total_sale']) ?></div>
        <div class="kpi-foot">aktif + iade</div>
      </div>
      <div class="kpi">
        <div class="kpi-label">İade zararı / satış</div>
        <div class="kpi-value"><?= view_pct($sum['ratio']) ?></div>
        <div class="kpi-foot">kargo zararı oranı</div>
      </div>
    </div>

    <div class="mcard">
      <div class="mtable-wrap">
        <table class="mtable">
          <thead>
            <tr><th>Ürün</th><th>Kategori</th><th class="num">İade Tutarı</th><th class="num">İade Adedi</th><th class="num">İade Kargo Zararı</th></tr>
          </thead>
          <tbody>
            <?php if (!$byProduct): ?><tr><td colspan="5" style="padding:26px;text-align:center;color:var(--muted)">Bu dönemde iade yok.</td></tr><?php endif; ?>
            <?php foreach ($byProduct as $r): ?>
              <tr>
                <td style="min-width:240px">
                  <div class="mprod-title"><?= view_e($r['name'] !== '' ? $r['name'] : $r['barcode']) ?></div>
                  <div class="mprod-meta mono"><?= view_e($r['barcode']) ?></div>
                </td>
                <td><?= view_e($r['category'] !== '' ? $r['category'] : '—') ?></td>
                <td class="num"><?= view_money($r['return_sale']) ?></td>
                <td class="num"><?= (int)$r['return_qty'] ?></td>
                <td class="num"><strong><?= view_money($r['return_cargo']) ?></strong></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
    <?php
    app_layout_end();
}
