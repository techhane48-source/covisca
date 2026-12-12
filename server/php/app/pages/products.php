<?php
declare(strict_types=1);

/*
 * covisca — Ürün Ayarları: maliyet / maliyet KDV / desi düzenleme, arama, CSV içe aktarma.
 */

require_once __DIR__ . '/../layout.php';
require_once __DIR__ . '/reports.php';
require_once __DIR__ . '/../../lib/import_settings.php';
require_once __DIR__ . '/../../lib/prodphoto.php';

function app_products_page(PDO $db): void {
    $uid = app_require_user();
    app_require_feature('products');
    $mk = 'trendyol';
    $rates = cargo_rates_load($db, $uid, $mk);

    /* --- POST --- */
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        if (!csrf_valid($_POST['_csrf'] ?? null)) {
            flash_set('bad', 'Oturum doğrulaması başarısız. Tekrar deneyin.');
            header('Location: /panel/urunler');
            exit;
        }
        $action = (string)($_POST['action'] ?? '');

        if ($action === 'update') {
            $barcode = trim((string)($_POST['barcode'] ?? ''));
            $fields = [];
            foreach (['cost', 'cost_vat', 'desi', 'stock', 'cargo', 'return_rate', 'extra_expense', 'extra_expense_pct', 'min_order_quantity'] as $k) {
                $raw = trim((string)($_POST[$k] ?? ''));
                $fields[$k] = $raw === '' ? null : csv_parse_number($raw);
                if ($raw !== '' && $fields[$k] === null) {
                    flash_set('bad', 'Geçersiz sayı: ' . $k);
                    header('Location: ' . ($_SERVER['HTTP_REFERER'] ?? '/panel/urunler'));
                    exit;
                }
            }
            $dt = (string)($_POST['delivery_type'] ?? '');
            $fields['delivery_type'] = in_array($dt, ['standart', 'hizli', 'bugun'], true) ? $dt : null;
            $r = product_update_fields($db, $uid, $mk, $barcode, $fields);
            flash_set($r['ok'] ? 'ok' : 'bad', $r['ok'] ? 'Kaydedildi: ' . $barcode : (string)($r['error'] ?? 'Hata'));
            header('Location: ' . ($_SERVER['HTTP_REFERER'] ?? '/panel/urunler'));
            exit;
        }

        if ($action === 'import') {
            $filePath = null;
            if (!empty($_FILES['file']['tmp_name']) && is_uploaded_file($_FILES['file']['tmp_name'])) {
                $filePath = (string)$_FILES['file']['tmp_name'];
            }
            $ext = $filePath !== null ? strtolower(pathinfo((string)($_FILES['file']['name'] ?? ''), PATHINFO_EXTENSION)) : '';
            $isXlsx = $filePath !== null && in_array($ext, ['xlsx', 'xlsm'], true);
            if ($isXlsx) {
                try {
                    $r = import_product_settings($db, $uid, $filePath, $mk);
                    $msg = $r['updated'] . ' ürün güncellendi';
                    if ($r['missing'] > 0) $msg .= ', ' . $r['missing'] . ' barkod katalogda yok';
                    if ($r['skipped'] > 0) $msg .= ', ' . $r['skipped'] . ' satır atlandı';
                    $msg .= ' — maliyet: ' . $r['with_cost'] . ', desi: ' . $r['with_desi']
                        . ', stok: ' . $r['with_stock'] . ', teslimat: ' . $r['with_delivery']
                        . ', ekstra maliyet: ' . $r['with_extra'];
                    flash_set($r['missing'] > 0 ? 'warn' : 'ok', $msg);
                } catch (Throwable $e) {
                    flash_set('bad', 'Excel okunamadı: ' . $e->getMessage());
                }
                header('Location: /panel/urunler');
                exit;
            }

            $content = '';
            if ($filePath !== null) {
                $content = (string)file_get_contents($filePath);
            }
            if (trim($content) === '') {
                $content = (string)($_POST['csv'] ?? '');
            }
            $rows = csv_parse_costs($content);
            if (!$rows) {
                flash_set('bad', 'Dosyada okunabilir satır bulunamadı. Biçim: barkod;maliyet veya barkod;urun;fiyat;maliyet;kargo');
            } else {
                $r = product_set_costs_bulk($db, $uid, $mk, $rows);
                $msg = $r['ok'] . ' satır kaydedildi';
                if ($r['fail'] > 0) $msg .= ', ' . $r['fail'] . ' satır atlandı (' . implode(' | ', array_slice($r['errors'], 0, 3)) . ')';
                flash_set($r['fail'] > 0 ? 'warn' : 'ok', $msg);
            }
            header('Location: /panel/urunler');
            exit;
        }
    }

    /* --- filtre --- */
    $q = trim((string)($_GET['q'] ?? ''));
    $filter = (string)($_GET['filtre'] ?? 'hepsi');
    if (!in_array($filter, ['hepsi', 'eksik', 'var'], true)) $filter = 'hepsi';
    $numParam = static function (string $k): ?float {
        $v = trim((string)($_GET[$k] ?? ''));
        if ($v === '') return null;
        $v = str_replace([' ', ','], ['', '.'], $v);
        return is_numeric($v) ? (float)$v : null;
    };
    $minStok = $numParam('min_stok'); $maxStok = $numParam('max_stok');
    $minMaliyet = $numParam('min_maliyet'); $maxMaliyet = $numParam('max_maliyet');
    $minDesi = $numParam('min_desi'); $maxDesi = $numParam('max_desi');
    $minIade = $numParam('min_iade'); $maxIade = $numParam('max_iade');
    $page = max(1, (int)($_GET['sayfa'] ?? 1));
    $per = 50;
    $offset = ($page - 1) * $per;

    $where = ['user_id = ?', 'marketplace = ?'];
    $args = [$uid, $mk];
    if ($q !== '') {
        $where[] = '(barcode LIKE ? OR name LIKE ? OR category LIKE ?)';
        array_push($args, '%' . $q . '%', '%' . $q . '%', '%' . $q . '%');
    }
    if ($filter === 'eksik') $where[] = '(cost IS NULL OR cost <= 0)';
    if ($filter === 'var') $where[] = 'cost > 0';
    foreach ([
        ['stock', $minStok, '>='], ['stock', $maxStok, '<='],
        ['cost', $minMaliyet, '>='], ['cost', $maxMaliyet, '<='],
        ['desi', $minDesi, '>='], ['desi', $maxDesi, '<='],
        ['return_rate', $minIade, '>='], ['return_rate', $maxIade, '<='],
    ] as [$col, $val, $op]) {
        if ($val === null) continue;
        $where[] = $col . ' ' . $op . ' ?';
        $args[] = $val;
    }
    $whereSql = implode(' AND ', $where);

    $st = $db->prepare("SELECT COUNT(*) c, COALESCE(SUM(CASE WHEN cost IS NULL OR cost <= 0 THEN 1 ELSE 0 END),0) m FROM products WHERE $whereSql");
    $st->execute($args);
    $tot = $st->fetch(PDO::FETCH_ASSOC) ?: ['c' => 0, 'm' => 0];

    $st = $db->prepare("SELECT barcode, name, category, price, cost, cargo, desi, stock, kdv, cost_vat, commission_rate, return_rate, delivery_type, extra_expense, extra_expense_pct, min_order_quantity, image_url
                        FROM products WHERE $whereSql ORDER BY (cost IS NULL OR cost <= 0) DESC, name LIMIT $per OFFSET $offset");
    $st->execute($args);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);

    $pages = max(1, (int)ceil((int)$tot['c'] / $per));
    $email = app_user_email($db, $uid);
    $baseQuery = ['q' => $q, 'filtre' => $filter];
    foreach ([
        'min_stok' => $minStok, 'max_stok' => $maxStok,
        'min_maliyet' => $minMaliyet, 'max_maliyet' => $maxMaliyet,
        'min_desi' => $minDesi, 'max_desi' => $maxDesi,
        'min_iade' => $minIade, 'max_iade' => $maxIade,
    ] as $k => $v) {
        if ($v !== null) $baseQuery[$k] = (string)$v;
    }

    app_layout_start('Ürün Ayarları', '/panel/urunler', ['email' => $email]);
    app_page_head('Ürün Ayarları', (int)$tot['c'] . ' ürün · ' . (int)$tot['m'] . ' tanesinde maliyet eksik');
    flash_render();
    ?>

    <div class="tabs" style="margin-bottom:12px">
      <?php foreach (['hepsi' => 'Hepsi', 'eksik' => 'Maliyeti eksik', 'var' => 'Maliyeti olan'] as $k => $lab): ?>
        <a class="tab<?= $filter === $k ? ' is-active' : '' ?>" href="<?= view_e(view_url('/panel/urunler', ['filtre' => $k] + $baseQuery)) ?>"><?= view_e($lab) ?></a>
      <?php endforeach; ?>
      <span style="width:8px"></span>
      <a class="tab" href="/panel/urunler/sablon">CSV şablonu indir</a>
      <a class="tab" href="/panel/urunler/excel">Excel dosyasını indir</a>
    </div>

    <form class="card" method="get" action="/panel/urunler" style="display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap;margin-bottom:14px">
      <input type="hidden" name="filtre" value="<?= view_e($filter) ?>">
      <div class="field" style="margin:0;min-width:320px">
        <label for="q">Ürün adı / barkod / kategori</label>
        <input class="input" id="q" name="q" value="<?= view_e($q) ?>" placeholder="örn. keten perde ya da ilyaketentülrenkbej-88">
      </div>
      <?php
      $rangeFields = [
          'stok' => ['min_stok', 'max_stok', $minStok, $maxStok],
          'maliyet' => ['min_maliyet', 'max_maliyet', $minMaliyet, $maxMaliyet],
          'desi' => ['min_desi', 'max_desi', $minDesi, $maxDesi],
          'iade %' => ['min_iade', 'max_iade', $minIade, $maxIade],
      ];
      foreach ($rangeFields as $lab => [$n1, $n2, $v1, $v2]): ?>
        <div class="field" style="margin:0">
          <label><?= view_e($lab) ?> min–maks</label>
          <div style="display:flex;gap:4px">
            <input class="input input-sm" style="width:78px" name="<?= $n1 ?>" value="<?= view_e($v1 !== null ? (string)$v1 : '') ?>" placeholder="min" inputmode="decimal">
            <input class="input input-sm" style="width:78px" name="<?= $n2 ?>" value="<?= view_e($v2 !== null ? (string)$v2 : '') ?>" placeholder="maks" inputmode="decimal">
          </div>
        </div>
      <?php endforeach; ?>
      <button class="btn" type="submit">Filtrele</button>
      <?php if ($q !== '' || $baseQuery !== ['q' => '', 'filtre' => 'hepsi']): ?><a class="btn btn-ghost" href="/panel/urunler">Temizle</a><?php endif; ?>
    </form>

    <div class="card" style="margin-bottom:14px">
      <div class="card-head"><h3>Excel / CSV ile yükle</h3></div>
      <form method="post" action="/panel/urunler" enctype="multipart/form-data" style="display:flex;gap:12px;flex-wrap:wrap;align-items:flex-end">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="import">
        <div class="field" style="margin:0">
          <label for="file">Dosya (.xlsx / .csv)</label>
          <input class="input" id="file" name="file" type="file" accept=".xlsx,.xlsm,.csv,text/csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet">
        </div>
        <div class="field" style="margin:0;flex:1 1 320px">
          <label for="csv">…veya doğrudan yapıştır</label>
          <textarea class="input" id="csv" name="csv" rows="2" placeholder="barkod;maliyet&#10;barkod;urun;fiyat;maliyet;kargo"></textarea>
        </div>
        <button class="btn" type="submit">Yükle</button>
      </form>
      <div class="hint">Melontik <strong>Ürün Ayarları → Excel Dosyasını İndir</strong> çıktısı doğrudan yüklenebilir (Barkod, Ürün Maliyeti, Maliyet KDV Oranı, Ürün Desisi, Stok, Teslimat Tipi, Ekstra Maliyet TL). Boş hücreler mevcut değeri silmez. Maliyet KDV dahildir; yüklenen maliyetler maliyet geçmişine de yazılır.</div>
    </div>

    <?php foreach ($rows as $i => $r): ?>
      <form id="pf<?= $i ?>" method="post" action="/panel/urunler" style="display:none">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="update">
        <input type="hidden" name="barcode" value="<?= view_e((string)$r['barcode']) ?>">
      </form>
    <?php endforeach; ?>

    <div class="card">
      <div class="table-wrap">
        <table class="data">
          <thead>
            <tr>
              <th>Ürün</th><th>Barkod</th><th>Kategori</th>
              <th class="num">Satış</th><th class="num">Komisyon</th>
              <th class="num">Maliyet (KDV dahil)</th><th class="num">Maliyet KDV %</th><th class="num">Desi</th>
              <th class="num">Stok</th><th class="num">Min adet</th>
              <th class="num">İade %</th><th>Teslimat</th><th class="num">Ekstra (TL / %)</th>
              <th class="num">Kâr (tahmini)</th><th></th>
            </tr>
          </thead>
          <tbody>
            <?php if (!$rows): ?>
              <tr><td colspan="15" class="muted" style="padding:24px;text-align:center">Ürün bulunamadı.</td></tr>
            <?php endif; ?>
            <?php foreach ($rows as $i => $r):
                $p = product_profit($r, $mk, $rates);
                $missing = $r['cost'] === null || (float)$r['cost'] <= 0;
            ?>
              <tr>
                <td style="white-space:normal;min-width:220px;max-width:340px"><div class="pcell"><?= prod_img((string)($r['image_url'] ?? ''), mb_substr((string)($r['name'] ?? '?'), 0, 1)) ?><div class="ptitle"><?= view_e((string)($r['name'] ?? '-')) ?></div></div></td>
                <td class="mono"><?= view_e((string)$r['barcode']) ?></td>
                <td><?= view_e((string)($r['category'] ?? '—')) ?></td>
                <td class="num"><?= $r['price'] !== null ? view_money((float)$r['price']) : '—' ?></td>
                <td class="num"><?= $r['commission_rate'] !== null ? '%' . calc_format((float)$r['commission_rate']) : '—' ?></td>
                <td class="num">
                  <input class="input input-sm" form="pf<?= $i ?>" name="cost" inputmode="decimal"
                         value="<?= $r['cost'] !== null ? calc_format((float)$r['cost']) : '' ?>" placeholder="0,00">
                </td>
                <td class="num">
                  <input class="input input-sm" form="pf<?= $i ?>" name="cost_vat" inputmode="decimal"
                         value="<?= $r['cost_vat'] !== null ? calc_format((float)$r['cost_vat']) : (($r['kdv'] !== null) ? calc_format((float)$r['kdv']) : '') ?>" placeholder="10">
                </td>
                <td class="num">
                  <input class="input input-sm" form="pf<?= $i ?>" name="desi" inputmode="decimal"
                         value="<?= $r['desi'] !== null ? calc_format((float)$r['desi']) : '' ?>" placeholder="1">
                </td>
                <td class="num">
                  <input class="input input-sm" form="pf<?= $i ?>" name="stock" inputmode="numeric"
                         value="<?= isset($r['stock']) && $r['stock'] !== null ? calc_format((float)$r['stock']) : '' ?>" placeholder="0" style="width:78px">
                </td>
                <td class="num">
                  <input class="input input-sm" form="pf<?= $i ?>" name="min_order_quantity" inputmode="numeric"
                         value="<?= (int)($r['min_order_quantity'] ?? 1) ?>" placeholder="1" style="width:62px">
                </td>
                <td class="num">
                  <input class="input input-sm" form="pf<?= $i ?>" name="return_rate" inputmode="decimal"
                         value="<?= $r['return_rate'] !== null ? calc_format((float)$r['return_rate']) : '' ?>" placeholder="0">
                </td>
                <td>
                  <select class="input input-sm" form="pf<?= $i ?>" name="delivery_type" style="width:118px;text-align:left">
                    <option value="standart" <?= ($r['delivery_type'] ?? 'standart') === 'standart' ? 'selected' : '' ?>>Standart</option>
                    <option value="hizli" <?= ($r['delivery_type'] ?? '') === 'hizli' ? 'selected' : '' ?>>Hızlı</option>
                    <option value="bugun" <?= ($r['delivery_type'] ?? '') === 'bugun' ? 'selected' : '' ?>>Bugün Kargoda</option>
                  </select>
                </td>
                <td class="num">
                  <div style="display:flex;gap:4px;justify-content:flex-end">
                    <input class="input input-sm" form="pf<?= $i ?>" name="extra_expense" inputmode="decimal"
                           value="<?= calc_format((float)($r['extra_expense'] ?? 0)) ?>" placeholder="TL" style="width:66px" title="Sabit TL">
                    <input class="input input-sm" form="pf<?= $i ?>" name="extra_expense_pct" inputmode="decimal"
                           value="<?= calc_format((float)($r['extra_expense_pct'] ?? 0)) ?>" placeholder="%" style="width:56px" title="Satış fiyatının yüzdesi">
                  </div>
                </td>
                <td class="num">
                  <?php if ($missing): ?>
                    <span class="badge warn">maliyet yok</span>
                  <?php elseif ($p !== null): ?>
                    <strong><?= view_money($p['profit']) ?></strong><br><span class="small muted"><?= view_pct($p['margin']) ?></span>
                  <?php else: ?>
                    <span class="muted">—</span>
                  <?php endif; ?>
                </td>
                <td><button class="btn btn-sm" type="submit" form="pf<?= $i ?>">Kaydet</button></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>

      <?php if ($pages > 1): ?>
        <div style="display:flex;gap:6px;justify-content:center;margin-top:14px">
          <?php for ($i = 1; $i <= min($pages, 12); $i++): ?>
            <a class="tab<?= $i === $page ? ' is-active' : '' ?>" href="<?= view_e(view_url('/panel/urunler', ['sayfa' => $i] + $baseQuery)) ?>"><?= $i ?></a>
          <?php endfor; ?>
          <?php if ($pages > 12): ?><span class="small muted" style="align-self:center">… <?= $pages ?> sayfa</span><?php endif; ?>
        </div>
      <?php endif; ?>
    </div>
    <?php

    app_layout_end();
}

/** CSV şablonu: barkod;urun;satis_fiyati;maliyet;kargo */
function app_products_template(PDO $db): void {
    $uid = app_require_user();
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="covisca-maliyet-sablonu.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF"); // Excel için UTF-8 BOM
    fwrite($out, "barkod;urun;satis_fiyati;maliyet;kargo\n");
    $st = $db->prepare('SELECT barcode, name, price FROM products WHERE user_id = ? AND marketplace = ? ORDER BY name LIMIT 5000');
    $st->execute([$uid, 'trendyol']);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        fwrite($out, implode(';', [
            csv_escape((string)$r['barcode']),
            csv_escape((string)($r['name'] ?? '')),
            $r['price'] !== null ? csv_num_cell((float)$r['price']) : '',
            '',
            '',
        ]) . "\n");
    }
    fclose($out);
}

/**
 * Melontik "Ürün Ayarları → Excel Dosyasını İndir" biçiminde tüm ürünleri indirir.
 * Sütunlar melontik dosyasıyla aynıdır; aynı dosya tekrar içe aktarılabilir.
 */
function app_products_export(PDO $db): void {
    $uid = app_require_user();
    app_require_feature('export.excel');
    $mk = 'trendyol';
    $st = $db->prepare('SELECT barcode, model_code, stock_code, category, name, price, stock, cost, cost_vat,
                               desi, delivery_type, extra_expense_pct, extra_expense, color, size, brand
                        FROM products WHERE user_id = ? AND marketplace = ? ORDER BY name');
    $st->execute([$uid, $mk]);
    $rows = [[
        'Barkod', 'Model Kodu', 'Stok kodu', 'Kategori İsmi', 'Ürün Adı', 'Trendyol  Satış Fiyatı', 'Stok',
        'Ürün Maliyeti ( KDV Dahil)', 'Maliyet KDV Oranı', 'Para Birimi', 'Ürün Desisi', 'Teslimat Tipi',
        'Ekstra Maliyet (%)', 'Ekstra Maliyet (TL)', 'Renk', 'Beden', 'Marka',
    ]];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $dt = match ((string)($r['delivery_type'] ?? 'standart')) {
            'hizli' => 'Hızlı Teslimat',
            'bugun' => 'Bugün Kargoda',
            default => 'Standart',
        };
        $rows[] = [
            (string)$r['barcode'],
            (string)($r['model_code'] ?? ''),
            (string)($r['stock_code'] ?? ''),
            (string)($r['category'] ?? ''),
            (string)($r['name'] ?? ''),
            $r['price'] !== null ? (float)$r['price'] : '',
            $r['stock'] !== null ? (float)$r['stock'] : '',
            $r['cost'] !== null ? (float)$r['cost'] : '',
            $r['cost_vat'] !== null ? (float)$r['cost_vat'] : '',
            'TRY',
            $r['desi'] !== null ? (float)$r['desi'] : '',
            $dt,
            (float)($r['extra_expense_pct'] ?? 0),
            (float)($r['extra_expense'] ?? 0),
            (string)($r['color'] ?? ''),
            (string)($r['size'] ?? ''),
            (string)($r['brand'] ?? ''),
        ];
    }
    report_xlsx('covisca-urun-ayarlari.xlsx', array_shift($rows), $rows, 'Ürün Ayarları');
}
