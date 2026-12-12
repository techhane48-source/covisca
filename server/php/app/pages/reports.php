<?php
declare(strict_types=1);

/*
 * covisca — Ürün Kârlılık Analizi (dönem, ürün bazında).
 */

require_once __DIR__ . '/../layout.php';
require_once __DIR__ . '/../../lib/reports.php';
require_once __DIR__ . '/../../lib/how_modal.php';
require_once __DIR__ . '/../../lib/prodphoto.php';

function app_report_period(): array {
    $tz = new DateTimeZone('Europe/Istanbul');
    $now = new DateTimeImmutable('now', $tz);
    $period = (string)($_GET['period'] ?? '30');
    if (!in_array($period, ['today', 'yesterday', '7', '10', '15', '20', 'week', '30', 'month', 'prevmonth', 'prevprevmonth', 'custom'], true)) $period = '30';

    // Melontik: her raporda serbest tarih aralığı. Seçim oturumda tutulur ki
    // filtre/sekme/export bağlantıları aralığı kaybetmesin.
    $fromParam = trim((string)($_GET['from'] ?? ''));
    $toParam = trim((string)($_GET['to'] ?? ''));
    $validDate = static fn(string $d): bool =>
        (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && strtotime($d) !== false;
    if ($validDate($fromParam) && $validDate($toParam) && $fromParam <= $toParam) {
        $_SESSION['report_from'] = $fromParam;
        $_SESSION['report_to'] = $toParam;
        $period = 'custom';
    }
    if ($period === 'custom') {
        $f = (string)($_SESSION['report_from'] ?? '');
        $t = (string)($_SESSION['report_to'] ?? '');
        if ($validDate($f) && $validDate($t) && $f <= $t) {
            $from = new DateTimeImmutable($f . ' 00:00:00', $tz);
            $to = (new DateTimeImmutable($t . ' 00:00:00', $tz))->modify('+1 day');
            $customFloor = sub_report_floor();
            if ($customFloor !== null && $from < $customFloor) {
                $from = $customFloor;
                $GLOBALS['covisca_period_clamped'] = true;
            }
            return ['custom', $from->format('Y-m-d H:i:s'), $to->format('Y-m-d H:i:s'), $from];
        }
        $period = '30';
    }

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
    // Paket penceresi: deneme 7 gün, ücretli 30 gün (pro sınırsız).
    $floor = sub_report_floor();
    if ($floor !== null && $from < $floor) {
        $from = $floor;
        $GLOBALS['covisca_period_clamped'] = true;
    }
    $to = $now;
    if ($period === 'yesterday') $to = $now->setTime(0, 0);
    if ($period === 'prevmonth') $to = $now->modify('first day of this month')->setTime(0, 0);
    if ($period === 'prevprevmonth') $to = $now->modify('first day of last month')->setTime(0, 0);
    return [$period, $from->format('Y-m-d H:i:s'), $to->format('Y-m-d H:i:s'), $from];
}

function app_report_tabs(string $base, string $period, array $extra = []): void {
    echo '<div class="tabs" style="margin-bottom:12px">';
    foreach ([
        'today' => 'Bugün', 'yesterday' => 'Dün', 'week' => 'Bu hafta',
        '7' => 'Son 7 gün', '10' => 'Son 10 gün', '15' => 'Son 15 gün', '20' => 'Son 20 gün',
        '30' => 'Son 30 gün', 'month' => 'Bu ay', 'prevmonth' => 'Geçen ay', 'prevprevmonth' => 'Önceki ay',
    ] as $k => $lab) {
        $href = view_url($base, array_merge($extra, ['period' => $k]));
        echo '<a class="tab' . ($period === $k ? ' is-active' : '') . '" href="' . view_e($href) . '">' . view_e($lab) . '</a>';
    }
    $rf = (string)($_SESSION['report_from'] ?? '');
    $rt = (string)($_SESSION['report_to'] ?? '');
    echo '<form method="get" action="' . view_e($base) . '" style="display:flex;gap:6px;align-items:center;margin-left:10px">';
    foreach ($extra as $k => $v) {
        if (is_scalar($v)) echo '<input type="hidden" name="' . view_e((string)$k) . '" value="' . view_e((string)$v) . '">';
    }
    echo '<input type="hidden" name="period" value="custom">';
    echo '<input class="input input-sm" type="date" name="from" value="' . view_e($rf) . '" style="width:150px">';
    echo '<span class="small muted">–</span>';
    echo '<input class="input input-sm" type="date" name="to" value="' . view_e($rt) . '" style="width:150px">';
    echo '<button class="btn btn-ghost btn-sm" type="submit">Uygula</button>';
    echo '</form>';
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

/**
 * Raporu XLSX (Excel) olarak indirir. Melontik raporları Excel üretir.
 * Hücreler sayı ise sayı, metin ise metin olarak yazılır (barkod bozulmaz).
 * @param array<int, string|int|float|null> $header
 * @param array<int, array<int, string|int|float|null>> $rows
 */
function report_xlsx(string $filename, array $header, array $rows, string $sheet = 'Rapor'): never {
    require_once __DIR__ . '/../../lib/xlsx_write.php';
    $dir = covisca_data_dir() . '/exports';
    if (!is_dir($dir)) @mkdir($dir, 0700, true);
    $tmp = $dir . '/rapor-' . bin2hex(random_bytes(6)) . '.xlsx';
    $all = array_merge([$header], $rows);
    if (!xlsx_write($tmp, $all, $sheet)) {
        http_response_code(500);
        echo 'Rapor dosyası oluşturulamadı.';
        exit;
    }
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . (string)filesize($tmp));
    readfile($tmp);
    @unlink($tmp);
    exit;
}

function app_report_products_page(PDO $db): void {
    $uid = app_require_user();
    app_require_feature('reports.basic');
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

    // Ürün KARTI bazında grupla (melontik: varyantlar tek ürün kartı altında toplanır).
    $groups = [];
    foreach ($rows as $r) {
        $pid = $r['product_id'] !== '' ? $r['product_id'] : 'bc:' . $r['barcode'];
        if (!isset($groups[$pid])) {
            $title = (string)$r['name'];
            // Kart başlığından beden/ölçü eki temizlenir ("… , 150 x 250").
            $title = (string)preg_replace('/\s*,\s*\d+\s*x\s*\d+.*$/u', '', $title);
            $groups[$pid] = ['pid' => $pid, 'title' => $title, 'category' => $r['category'],
                'sale' => 0.0, 'qty' => 0, 'cost' => 0.0, 'profit' => 0.0, 'return_cargo' => 0.0, 'items' => []];
        }
        $g = &$groups[$pid];
        $g['sale'] += (float)$r['sale'];
        $g['qty'] += (int)$r['qty'];
        $g['cost'] += (float)$r['cost'];
        $g['profit'] += (float)$r['profit'];
        $g['return_cargo'] += (float)$r['return_cargo'];
        $g['items'][] = $r;
        unset($g);
    }
    $groups = array_values($groups);
    usort($groups, static fn($a, $b) => $b['profit'] <=> $a['profit']);
    $imgMap = products_image_map($db, $uid, $mk, array_column($rows, 'barcode'));

    if (isset($_GET['export'])) {
        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                $r['barcode'], $r['name'], $r['category'],
                round((float)$r['sale'], 2), (int)$r['qty'], round((float)$r['profit'], 2),
                round((float)$r['return_cargo'], 2),
                $r['cost'] > 0 ? round($r['profit'] / $r['cost'] * 100, 2) : 0.0,
                $r['sale'] > 0 ? round($r['profit'] / $r['sale'] * 100, 2) : 0.0,
            ];
        }
        report_xlsx('covisca-urun-karlilik.xlsx',
            ['Barkod', 'Ürün', 'Kategori', 'Satış', 'Adet', 'Kâr', 'İade Kargo Zararı', 'Kâr Oranı %', 'Kâr Marjı %'], $out, 'Ürün Kârlılık');
    }

    $email = app_user_email($db, $uid);
    app_layout_start('Ürün Kârlılık Analizi', '/panel/rapor/urun-karlilik', ['email' => $email]);
    app_page_head('Ürün Kârlılık Analizi', view_date_range($fromSql, $toSql) . ' · ' . count($groups) . ' ürün kartı · ' . count($rows) . ' varyant',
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
            <?php if (!$groups): ?>
              <tr><td colspan="8" style="padding:26px;text-align:center;color:var(--muted)">Kayıt yok.</td></tr>
            <?php endif; ?>
            <?php foreach ($groups as $g): ?>
              <tr>
                <td style="min-width:240px">
                  <div class="pcell"><?= prod_img($imgMap[(string)$g['items'][0]['barcode']] ?? '', mb_substr($g['title'] !== '' ? $g['title'] : $g['pid'], 0, 1)) ?><div>
                  <div class="mprod-title"><?= view_e($g['title'] !== '' ? $g['title'] : $g['pid']) ?></div>
                  <div class="mprod-meta mono"><?= count($g['items']) ?> varyant · <a href="?<?= view_e(http_build_query(array_merge($_GET, ['period' => $period, 'q' => $g['items'][0]['barcode']]))) ?>">detay</a></div>
                  </div></div>
                </td>
                <td><?= view_e($g['category'] !== '' ? $g['category'] : '—') ?></td>
                <td class="num"><?= view_money($g['sale']) ?></td>
                <td class="num"><?= (int)$g['qty'] ?></td>
                <td class="num"><strong><?= view_money($g['profit']) ?></strong> <?= how_button(['price' => (float)$g['sale'], 'cost' => (float)$g['cost'], 'cargo' => 0, 'reklam' => (float)$g['return_cargo'], 'kar' => (float)$g['profit'], 'title' => (string)$g['title'], 'size' => count($g['items']) . ' varyant · ' . (int)$g['qty'] . ' adet', 'barcode' => (string)$g['items'][0]['barcode'], 'foto' => (string)($imgMap[(string)$g['items'][0]['barcode']] ?? ''), 'lab' => 'Ürün kartı net kârı']) ?></td>
                <td class="num"><?= view_money($g['return_cargo']) ?></td>
                <td class="num"><?= $g['cost'] > 0 ? view_pct($g['profit'] / $g['cost'] * 100) : '—' ?></td>
                <td class="num"><?= $g['sale'] > 0 ? view_pct($g['profit'] / $g['sale'] * 100) : '—' ?></td>
              </tr>
              <?php if (count($g['items']) > 1 || $g['qty'] > 0): ?>
                <tr>
                  <td colspan="8" style="padding:0 0 10px 0;background:#fafafa">
                    <details>
                      <summary style="cursor:pointer;padding:6px 10px;font-size:12px;color:var(--muted)">Varyantları göster · Nasıl hesaplandı?</summary>
                      <div style="background:#eef4ff;border:1px solid #cfe0ff;border-radius:10px;padding:10px 14px;margin:8px 10px;font-size:13px;line-height:1.8">
                        <strong>Nasıl hesaplandı?</strong>
                        Bu ürün kartının kârı, dönem içindeki her sipariş kaleminin kârının toplamıdır.
                        Kalemdir kârı = <em>Satış − Ürün maliyeti − Komisyon (satış × %<?= calc_format((float)($g['items'][0]['commission_rate'] ?? 0)) ?>) − Net KDV − Stopaj</em>;
                        siparişin kargo, hizmet bedeli ve ek giderleri sipariş toplamından paylaştırılır, iade kargo zararı ayrı gösterilir.
                        <br>Toplam: Satış <?= view_money($g['sale']) ?> · Maliyet <?= view_money($g['cost']) ?> · İade kargo zararı <?= view_money($g['return_cargo']) ?> → <strong>Net kâr <?= view_money($g['profit']) ?></strong>
                        <?= $g['sale'] > 0 ? ' (marj ' . view_pct($g['profit'] / $g['sale'] * 100) . ')' : '' ?>
                      </div>
                      <table class="data" style="margin:6px 0 0">
                        <thead><tr><th>Barkod</th><th>Ürün</th><th class="num">Satış</th><th class="num">Adet</th><th class="num">Kâr</th><th class="num">Marj</th></tr></thead>
                        <tbody>
                        <?php foreach ($g['items'] as $it): ?>
                          <tr>
                            <td class="mono"><?= view_e($it['barcode']) ?></td>
                            <td style="max-width:320px;white-space:normal"><?= view_e($it['name'] !== '' ? $it['name'] : $it['barcode']) ?></td>
                            <td class="num"><?= view_money($it['sale']) ?></td>
                            <td class="num"><?= (int)$it['qty'] ?></td>
                            <td class="num"><?= view_money($it['profit']) ?> <?= how_button(['price' => (float)$it['sale'], 'cost' => (float)$it['cost'], 'cargo' => 0, 'kom' => (float)$it['sale'] * (float)($it['commission_rate'] ?? 0) / 100, 'kar' => (float)$it['profit'], 'title' => (string)$it['name'], 'size' => (string)$it['barcode'], 'barcode' => (string)$it['barcode'], 'foto' => (string)($imgMap[(string)$it['barcode']] ?? ''), 'lab' => 'Varyant net kârı']) ?></td>
                            <td class="num"><?= $it['sale'] > 0 ? view_pct($it['profit'] / $it['sale'] * 100) : '—' ?></td>
                          </tr>
                        <?php endforeach; ?>
                        </tbody>
                      </table>
                    </details>
                  </td>
                </tr>
              <?php endif; ?>
            <?php endforeach; ?>
          </tbody>
          <tfoot>
            <tr style="background:#FFF7F4;font-weight:700">
              <td>Toplam</td><td></td>
              <td class="num"><?= view_money($totSale) ?></td>
              <td class="num"><?= $totQty ?></td>
              <td class="num"><?= view_money($totProfit) ?> <?= how_button(['price' => (float)$totSale, 'cost' => (float)$totCost, 'cargo' => 0, 'reklam' => (float)$totReturn, 'kar' => (float)$totProfit, 'title' => 'Tüm ürün kartları', 'lab' => 'Toplam net kâr']) ?></td>
              <td class="num"><?= view_money($totReturn) ?></td>
              <td class="num"><?= $totCost > 0 ? view_pct($totProfit / $totCost * 100) : '—' ?></td>
              <td class="num"><?= $totSale > 0 ? view_pct($totProfit / $totSale * 100) : '—' ?></td>
            </tr>
          </tfoot>
        </table>
      </div>
    </div>
    <?php
    echo how_modal_html();
    echo how_modal_js();
    app_layout_end();
}

function app_report_categories_page(PDO $db): void {
    $uid = app_require_user();
    app_require_feature('reports.advanced');
    $mk = 'trendyol';
    [$period, $fromSql, $toSql] = app_report_period();

    $rows = report_category_rows(report_product_rows($db, $uid, $mk, $fromSql, $toSql));

    $totSale = 0.0; $totProfit = 0.0; $totCost = 0.0;
    foreach ($rows as $r) { $totSale += $r['sale']; $totProfit += $r['profit']; $totCost += $r['cost']; }

    if (isset($_GET['export'])) {
        $out = [];
        foreach ($rows as $r) {
            $out[] = [$r['category'], round((float)$r['sale'], 2), (int)$r['qty'], round((float)$r['profit'], 2),
                $r['cost'] > 0 ? round($r['profit'] / $r['cost'] * 100, 2) : 0.0,
                $r['sale'] > 0 ? round($r['profit'] / $r['sale'] * 100, 2) : 0.0];
        }
        report_xlsx('covisca-kategori-karlilik.xlsx', ['Kategori', 'Satış', 'Adet', 'Kâr', 'Kâr Oranı %', 'Kâr Marjı %'], $out, 'Kategori Kârlılık');
    }

    $email = app_user_email($db, $uid);
    app_layout_start('Kategori Kârlılık Analizi', '/panel/rapor/kategori-karlilik', ['email' => $email]);
    app_page_head('Kategori Kârlılık Analizi', view_date_range($fromSql, $toSql),
        '<a class="btn btn-ghost btn-sm" href="' . view_e(view_url('/panel/rapor/kategori-karlilik', ['period' => $period, 'export' => 1])) . '">Raporu İndir</a>');
    app_report_tabs('/panel/rapor/kategori-karlilik', $period);
    ?>

    <?php if ($rows): $maxP = 0.0; foreach ($rows as $r0) { $maxP = max($maxP, abs((float)$r0['profit'])); } ?>
    <div class="card" style="margin-bottom:14px">
      <div class="card-head"><h3>Kategori kâr dağılımı</h3></div>
      <?php foreach (array_slice($rows, 0, 8) as $r): $w = $maxP > 0 ? max(4.0, abs((float)$r['profit']) / $maxP * 100) : 0.0; ?>
        <div class="hbar-row"><span><?= view_e((string)$r['category']) ?></span><div class="hbar-track"><div class="hbar-fill<?= (float)$r['profit'] < 0 ? ' neg' : '' ?>" style="width:<?= calc_format($w) ?>%"></div></div><b class="num"><?= view_money((float)$r['profit']) ?></b></div>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>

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
                <td class="num"><strong><?= view_money($r['profit']) ?></strong> <?= how_button(['price' => (float)$r['sale'], 'cost' => (float)$r['cost'], 'cargo' => 0, 'kar' => (float)$r['profit'], 'title' => (string)$r['category'], 'size' => (int)$r['qty'] . ' adet', 'lab' => 'Kategori net kârı']) ?></td>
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
              <td class="num"><?= view_money($totProfit) ?> <?= how_button(['price' => (float)$totSale, 'cost' => (float)$totCost, 'cargo' => 0, 'kar' => (float)$totProfit, 'title' => 'Tüm kategoriler', 'lab' => 'Toplam net kâr']) ?></td>
              <td class="num"><?= $totCost > 0 ? view_pct($totProfit / $totCost * 100) : '—' ?></td>
              <td class="num"><?= $totSale > 0 ? view_pct($totProfit / $totSale * 100) : '—' ?></td>
            </tr>
          </tfoot>
        </table>
      </div>
    </div>
    <?php
    echo how_modal_html();
    echo how_modal_js();
    app_layout_end();
}

function app_report_returns_page(PDO $db): void {
    $uid = app_require_user();
    app_require_feature('reports.basic');
    $mk = 'trendyol';
    [$period, $fromSql, $toSql] = app_report_period();

    $analysis = report_return_analysis($db, $uid, $mk, $fromSql, $toSql);
    $sum = $analysis['summary'];
    $byProduct = $analysis['rows'];

    $email = app_user_email($db, $uid);
    app_layout_start('İade Zarar Analizi', '/panel/rapor/iade-zarar', ['email' => $email]);
    app_page_head('İade Zarar Analizi', view_date_range($fromSql, $toSql));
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
        <div class="kpi-label">Mikro iade zararı</div>
        <div class="kpi-value"><?= view_money((float)($sum['return_micro_loss'] ?? 0)) ?></div>
        <div class="kpi-foot">mikro ihracat iade kaybı</div>
      </div>
      <div class="kpi">
        <div class="kpi-label">Toplam iade zararı</div>
        <div class="kpi-value"><?= view_money((float)($sum['return_cargo'] ?? 0) + (float)($sum['return_micro_loss'] ?? 0)) ?></div>
        <div class="kpi-foot">kargo + mikro <?= how_button(['price' => (float)$sum['return_sale'], 'cost' => (float)$sum['return_sale'], 'cargo' => (float)$sum['return_cargo'], 'reklam' => (float)($sum['return_micro_loss'] ?? 0), 'kom' => 0, 'kar' => -((float)($sum['return_cargo'] ?? 0) + (float)($sum['return_micro_loss'] ?? 0)), 'title' => 'Toplam iade zararı', 'lab' => 'Toplam iade zararı']) ?></div>
      </div>
      <div class="kpi">
        <div class="kpi-label">Toplam satış</div>
        <div class="kpi-value"><?= view_money($sum['total_sale']) ?></div>
        <div class="kpi-foot">dönem satışı (iade düşülmüş)</div>
      </div>
      <div class="kpi">
        <div class="kpi-label">İade zararı / satış</div>
        <div class="kpi-value"><?= view_pct($sum['ratio']) ?></div>
        <div class="kpi-foot">kargo zararı oranı</div>
      </div>
    </div>

    <?php $imgMap = products_image_map($db, $uid, $mk, array_column($byProduct, 'barcode')); ?>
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
                  <div class="pcell"><?= prod_img($imgMap[(string)$r['barcode']] ?? '', mb_substr($r['name'] !== '' ? $r['name'] : $r['barcode'], 0, 1)) ?><div>
                  <div class="mprod-title"><?= view_e($r['name'] !== '' ? $r['name'] : $r['barcode']) ?></div>
                  <div class="mprod-meta mono"><?= view_e($r['barcode']) ?></div>
                  </div></div>
                </td>
                <td><?= view_e($r['category'] !== '' ? $r['category'] : '—') ?></td>
                <td class="num"><?= view_money($r['return_sale']) ?></td>
                <td class="num"><?= (int)$r['return_qty'] ?></td>
                <td class="num"><strong><?= view_money($r['return_cargo']) ?></strong> <?= how_button(['price' => (float)$r['return_sale'], 'cost' => (float)$r['return_sale'], 'cargo' => (float)$r['return_cargo'], 'kom' => 0, 'kar' => -(float)$r['return_cargo'], 'title' => (string)$r['name'], 'size' => (string)$r['barcode'] . ' · ' . (int)$r['return_qty'] . ' iade', 'barcode' => (string)$r['barcode'], 'foto' => (string)($imgMap[(string)$r['barcode']] ?? ''), 'lab' => 'İade net etkisi']) ?></td>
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
