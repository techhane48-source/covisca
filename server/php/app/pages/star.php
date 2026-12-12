<?php
declare(strict_types=1);

/*
 * covisca — Avantajlı Ürün Etiketi (1/2/3 yıldız): kart + seçim + Excel.
 */

require_once __DIR__ . '/../layout.php';
require_once __DIR__ . '/../../lib/star.php';
require_once __DIR__ . '/../../lib/promo.php';
require_once __DIR__ . '/../../lib/tariff.php';
require_once __DIR__ . '/../../lib/settings.php';
require_once __DIR__ . '/../../lib/cargo.php';
require_once __DIR__ . '/../../lib/xlsx.php';
require_once __DIR__ . '/../../lib/xlsx_write.php';

function app_star_page(PDO $db): void {
    $uid = app_require_user();
    app_require_feature('promo.tools');
    $base = '/panel/promosyon/avantajli-urun-etiketi';
    $exportsDir = covisca_data_dir() . '/exports';

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        if (!csrf_valid($_POST['_csrf'] ?? null)) {
            flash_set('bad', 'Oturum doğrulaması başarısız.');
            header('Location: ' . $base);
            exit;
        }
        $action = (string)($_POST['action'] ?? '');
        $ajax = !empty($_POST['ajax']);
        $fid = (int)($_POST['fid'] ?? 0);

        if ($action === 'upload') {
            $file = $_FILES['file'] ?? null;
            if (!$file || ($file['error'] ?? 1) !== 0 || !is_uploaded_file((string)$file['tmp_name'])) {
                flash_set('bad', 'Dosya yüklenemedi.');
            } else {
                $parsed = star_parse_rows(xlsx_read_rows((string)$file['tmp_name'], 0));
                $res = star_import($db, $uid, $parsed, (string)($file['name'] ?? 'star'));
                if (!empty($res['ok']) && !empty($res['upload_id'])) {
                    $upDir = covisca_data_dir() . '/uploads';
                    if (!is_dir($upDir)) @mkdir($upDir, 0700, true);
                    $srcPath = $upDir . '/star-' . (int)$res['upload_id'] . '.xlsx';
                    if (@copy((string)$file['tmp_name'], $srcPath)) {
                        $db->prepare('UPDATE promo_uploads SET source_path = ? WHERE id = ?')
                            ->execute([$srcPath, (int)$res['upload_id']]);
                    }
                }
                flash_set(!empty($res['ok']) ? 'ok' : 'bad', !empty($res['ok'])
                    ? $res['rows'] . ' ürün yüklendi'
                    : (string)($res['error'] ?? 'Dosya okunamadı.'));
            }
            header('Location: ' . $base);
            exit;
        }

        if ($action === 'select' || $action === 'deselect') {
            // Yıldız bandı ürün bazında uygulanır: aynı ürünün tüm varyantlarına uygula.
            $st = $db->prepare('SELECT * FROM promo_star WHERE id = ? AND user_id = ?');
            $st->execute([$fid, $uid]);
            $src = $st->fetch(PDO::FETCH_ASSOC) ?: null;
            if ($src !== null) {
                // Grup anahtarı = title|model_code (tarife ekranıyla aynı)
                $gWhere = 'user_id = ? AND title = ? AND model_code = ?';
                $gArgs = [$uid, (string)$src['title'], (string)$src['model_code']];
                if ($action === 'select') {
                    $band = (int)($_POST['band'] ?? 0);
                    if (in_array($band, [1, 2, 3], true)) {
                        $col = 's' . $band . '_high';
                        $db->prepare("UPDATE promo_star SET selected_price = $col, selected_band = ? WHERE $gWhere")
                            ->execute(array_merge([$band], $gArgs));
                    }
                } else {
                    $db->prepare("UPDATE promo_star SET selected_price = NULL, selected_band = NULL WHERE $gWhere")
                        ->execute($gArgs);
                }
            }
            if ($ajax) {
                $st2 = $db->prepare('SELECT * FROM promo_star WHERE id = ? AND user_id = ?');
                $st2->execute([$fid, $uid]);
                $row = $st2->fetch(PDO::FETCH_ASSOC) ?: null;
                $total = (int)$db->query("SELECT COUNT(*) FROM promo_star WHERE user_id = {$uid} AND selected_price IS NOT NULL")->fetchColumn();
                covisca_respond_json([
                    'ok' => true,
                    'fid' => $fid,
                    'band' => $row['selected_band'] !== null ? (int)$row['selected_band'] : null,
                    'price_text' => $row !== null && $row['selected_price'] !== null ? calc_format((float)$row['selected_price']) . ' ₺' : null,
                    'total' => $total,
                ]);
            }
            header('Location: ' . $base);
            exit;
        }

        if ($action === 'bulk_threshold') {
            $band = (int)($_POST['band'] ?? 0);
            $basis = (string)($_POST['basis'] ?? 'margin');
            if (!in_array($basis, ['profit', 'margin', 'ratio'], true)) $basis = 'margin';
            $value = (float)str_replace(',', '.', (string)($_POST['value'] ?? '0'));
            if (!in_array($band, [1, 2, 3], true) || $value <= 0) {
                flash_set('bad', 'Fiyat aralığı ve eşik değeri seçin.');
                header('Location: ' . $base);
                exit;
            }
            $settings = settings_get($db, $uid);
            $rates = cargo_rates_load($db, $uid, 'trendyol');
            $col = 's' . $band . '_high';
            $st = $db->prepare('SELECT * FROM promo_star WHERE user_id = ? ORDER BY id');
            $st->execute([$uid]);
            $items = $st->fetchAll(PDO::FETCH_ASSOC);
            $prodSt = $db->prepare("SELECT cost, cost_vat, desi, kdv, commission_rate FROM products WHERE user_id = ? AND marketplace = 'trendyol' AND barcode = ?");
            $db->prepare('UPDATE promo_star SET selected_price = NULL, selected_band = NULL WHERE user_id = ?')->execute([$uid]);
            $upd = $db->prepare("UPDATE promo_star SET selected_price = $col, selected_band = ? WHERE id = ?");
            $n = 0;
            foreach ($items as $it) {
                $price = $it[$col] !== null ? (float)$it[$col] : null;
                if ($price === null) continue;
                $prodSt->execute([$uid, (string)$it['barcode']]);
                $prod = $prodSt->fetch(PDO::FETCH_ASSOC) ?: null;
                if ($prod === null) continue;
                $hit = tariff_lookup($db, $uid, 'trendyol', (string)$it['barcode'], $price);
                $rate = $hit !== null ? (float)$hit['rate'] : (float)($prod['commission_rate'] ?? 21.0);
                $lv = promo_profit_at($price, $rate, $prod, $settings, $rates);
                if ($lv === null) continue;
                $ok = match ($basis) {
                    'profit' => (float)$lv['profit'] >= $value,
                    'ratio' => (float)$lv['profit'] / max(0.01, (float)$prod['cost']) * 100 >= $value,
                    default => (float)$lv['margin'] >= $value,
                };
                if ($ok) { $upd->execute([$band, (int)$it['id']]); $n++; }
            }
            flash_set('ok', $n . ' ürün ' . $band . '. fiyat aralığında eşiği karşıladı.');
            header('Location: ' . $base);
            exit;
        }

        if ($action === 'clear') {
            $db->prepare('UPDATE promo_star SET selected_price = NULL, selected_band = NULL WHERE user_id = ?')->execute([$uid]);
            flash_set('ok', 'Tüm seçimler kaldırıldı.');
            header('Location: ' . $base);
            exit;
        }

        if ($action === 'export') {
            $rows = star_export_rows($db, $uid);
            if (count($rows) <= 1) {
                flash_set('bad', 'Dışa aktarılacak satır yok.');
                header('Location: ' . $base);
                exit;
            }
            if (!is_dir($exportsDir)) @mkdir($exportsDir, 0700, true);
            $name = 'covisca-etiket-' . $uid . '-' . date('YmdHis') . '.xlsx';
            $path = $exportsDir . '/' . $name;

            $act = tariff_active($db, $uid, 'trendyol', 'star');
            $source = (string)($act['source_path'] ?? '');
            $patched = false;
            if ($source !== '' && is_file($source)) {
                $templateRows = xlsx_read_rows($source, 0);
                $sel = [];
                $st = $db->prepare('SELECT barcode, selected_price FROM promo_star WHERE upload_id = ? AND selected_price IS NOT NULL');
                $st->execute([(int)$act['id']]);
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $sr) $sel[(string)$sr['barcode']] = (float)$sr['selected_price'];
                $updates = [];
                for ($i = 1, $n = count($templateRows); $i < $n; $i++) {
                    $bc = (string)($templateRows[$i][1] ?? '');
                    if ($bc === '' || !isset($sel[$bc])) continue;
                    $updates['S' . ($i + 1)] = ['value' => $sel[$bc], 'type' => 'n'];
                }
                if ($updates) $patched = xlsx_patch_cells($source, $path, $updates);
                else $patched = xlsx_patch_cells($source, $path, []);
            }
            if (!$patched) $patched = xlsx_write($path, $rows, 'Etiket');
            if (!$patched) {
                flash_set('bad', 'Excel oluşturulamadı.');
            } else {
                covisca_session_start();
                $_SESSION['star_export'] = $name;
                flash_set('ok', 'Excel oluşturuldu (Trendyol şablonu korunarak yalnız seçili fiyatlar işlendi). Dosyayı Trendyol paneline yükleyebilirsin.');
            }
            header('Location: ' . $base);
            exit;
        }
    }

    $active = tariff_active($db, $uid, 'trendyol', 'star');
    $uploadId = $active ? (int)$active['id'] : 0;
    $q = trim((string)($_GET['q'] ?? ''));
    $page = max(1, (int)($_GET['sayfa'] ?? 1));
    $per = 50;

    $items = [];
    $total = 0;
    $totalGroups = 0;
    $selectedCount = 0;
    $groupList = [];
    if ($uploadId > 0) {
        $where = ['upload_id = ?'];
        $args = [$uploadId];
        if ($q !== '') { $where[] = '(barcode LIKE ? OR title LIKE ? OR model_code LIKE ?)'; array_push($args, "%$q%", "%$q%", "%$q%"); }
        $whereSql = implode(' AND ', $where);
        // Tarife ekranıyla birebir: tüm satırlar çekilir, ürün (title|model_code) bazında
        // gruplanır, sayfalama gruplar üzerinden yapılır — varyantlar sayfalara bölünmez.
        $st = $db->prepare("SELECT * FROM promo_star WHERE $whereSql ORDER BY title, model_code, barcode");
        $st->execute($args);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        $total = count($rows);
        $groups = [];
        foreach ($rows as $it) {
            $key = (string)$it['title'] . '|' . (string)$it['model_code'];
            if (!isset($groups[$key])) {
                $groups[$key] = ['model_code' => (string)$it['model_code'], 'title' => (string)$it['title'], 'items' => [], 'variants' => 0];
            }
            $groups[$key]['items'][] = $it;
            $groups[$key]['variants']++;
        }
        $allGroups = array_values($groups);
        usort($allGroups, static fn($a, $b) => strcmp($a['title'], $b['title']));
        $totalGroups = count($allGroups);
        $groupList = array_slice($allGroups, ($page - 1) * $per, $per);
        // Sayfadaki ürünlerin maliyet/vergi bilgilerini tek sorguda çek (N+1 yok)
        $pageBarcodes = [];
        foreach ($groupList as $grp) { foreach ($grp['items'] as $git) $pageBarcodes[(string)$git['barcode']] = true; }
        $prodMap = [];
        if ($pageBarcodes) {
            $in = implode(',', array_fill(0, count($pageBarcodes), '?'));
            $st = $db->prepare("SELECT barcode, cost, cost_vat, desi, kdv, commission_rate FROM products WHERE user_id = ? AND marketplace = 'trendyol' AND barcode IN ($in)");
            $st->execute(array_merge([$uid], array_keys($pageBarcodes)));
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $prodMap[(string)$r['barcode']] = $r;
        }
        $selectedCount = (int)$db->query("SELECT COUNT(*) FROM promo_star WHERE user_id = {$uid} AND selected_price IS NOT NULL")->fetchColumn();
    }

    $settings = settings_get($db, $uid);
    $rates = cargo_rates_load($db, $uid, 'trendyol');

    covisca_session_start();
    $exportFile = (string)($_SESSION['star_export'] ?? '');
    unset($_SESSION['star_export']);
    $email = app_user_email($db, $uid);

    app_layout_start('Avantajlı Ürün Etiketi', $base, ['email' => $email]);
    app_page_head('Avantajlı Ürün Etiketi', $active ? $totalGroups . ' ürün · ' . (int)$active['row_count'] . ' varyant' : 'Avantajlı etiket dosyasını yükle');
    flash_render();
    ?>

    <?php if ($exportFile !== ''): ?>
      <div class="alert ok" style="margin-bottom:12px">
        <div>Excel oluşturuldu.</div>
        <a class="btn btn-sm" style="margin-left:auto" href="<?= $base ?>/download?f=<?= view_e(rawurlencode($exportFile)) ?>">Excel Dosyası İndir</a>
      </div>
    <?php endif; ?>

    <div class="card" style="margin-bottom:14px">
      <div class="card-head"><h3>Avantajlı Ürün Etiketi Excel Dosyası Yükle</h3></div>
      <form method="post" action="<?= $base ?>" enctype="multipart/form-data" style="display:flex;gap:12px;flex-wrap:wrap;align-items:flex-end">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="upload">
        <div class="field" style="margin:0">
          <label for="file">Dosya (.xlsx)</label>
          <input class="input" id="file" name="file" type="file" accept=".xlsx,.csv" required>
        </div>
        <button class="btn" type="submit">Yükle</button>
        <span class="small muted" style="margin-left:auto"><?= $totalGroups ?> ürün · <?= $total ?> varyant · <?= $selectedCount ?> seçili</span>
      </form>
    </div>

    <?php if (!$active): ?>
      <div class="card"><div class="empty"><h3>Etiket dosyası yüklenmedi</h3></div></div>
      <?php app_layout_end(); return; ?>
    <?php endif; ?>

    <div class="mcard">
      <div class="mtitle"><span>Avantajlı Ürün Etiketi Kârlılık Analizi</span>
        <div class="mzoom"><button type="button" class="mzoom-btn" data-zoom="0.85">A−</button><span class="mzoom-val" id="zoom-label">100%</span><button type="button" class="mzoom-btn" data-zoom="1">A+</button></div>
      </div>
      <div class="mtoolbar">
        <form method="post" action="<?= $base ?>" class="inline" style="display:flex;gap:6px;align-items:center;flex-wrap:wrap">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="bulk_threshold">
          <select class="input input-sm" name="band" style="width:auto">
            <option value="1">1. Fiyat Aralığı</option>
            <option value="2">2. Fiyat Aralığı</option>
            <option value="3">3. Fiyat Aralığı</option>
          </select>
          <select class="input input-sm" name="basis" style="width:auto">
            <option value="margin">Kâr Marjı %</option>
            <option value="ratio">Kâr Oranı %</option>
            <option value="profit">Kâr Tutarı ₺</option>
          </select>
          <input class="input input-sm" name="value" placeholder="Eşik" inputmode="decimal" style="width:82px">
          <button class="mbtn-dark" type="submit">Eşiğe göre seç</button>
        </form>
        <span class="mcount" id="star-count"><?= $selectedCount ?> ürün seçili</span>
        <div class="mtoolbar-right">
          <form method="post" action="<?= $base ?>" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="export"><button class="mbtn-outline" type="submit">Seçimlerimi Kaydet ve İndir</button></form>
          <form method="post" action="<?= $base ?>" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="clear"><button class="mbtn-outline" type="submit" <?= $selectedCount === 0 ? 'disabled' : '' ?>>Tüm Seçimleri Kaldır</button></form>
        </div>
      </div>
      <div class="mtable-wrap">
        <table class="mtable">
          <thead><tr><th>Ürün</th><th class="num">Stok</th><th class="num">Güncel fiyat</th><th class="c-band">1 Yıldız</th><th class="c-band">2 Yıldız</th><th class="c-band">3 Yıldız</th></tr></thead>
          <tbody>
            <?php if (!$groupList): ?><tr><td colspan="6" style="padding:24px;text-align:center;color:var(--muted)">Kayıt yok.</td></tr><?php endif; ?>
            <?php foreach ($groupList as $grp):
                $firstIt = $grp['items'][0];
                $selBand = $firstIt['selected_band'] !== null ? (int)$firstIt['selected_band'] : 0;
                $expandId = 'stg-' . md5($grp['model_code']);
            ?>
              <tr class="mrow" id="<?= $expandId ?>">
                <td style="min-width:260px">
                  <div style="display:flex;gap:6px;align-items:center">
                    <a href="?<?= view_e(http_build_query(array_merge($_GET, ['q' => $grp['title']]))) ?>" class="mpill"><?= (int)$grp['variants'] ?> varyant</a>
                  </div>
                  <div class="mprod-title"><?= view_e($grp['title']) ?></div>
                  <div class="mprod-meta mono"><?= view_e($grp['model_code']) ?></div>
                  <?php $grpHasCost = false;
                    foreach ($grp['items'] as $git) {
                        $pc = $prodMap[(string)$git['barcode']]['cost'] ?? null;
                        if ($pc !== null && (float)$pc > 0) { $grpHasCost = true; break; }
                    }
                  ?>
                  <?php if (!$grpHasCost): ?><span class="badge warn" style="margin-top:4px">maliyet yok</span><?php endif; ?>
                </td>
                <td class="num"><?php $totStock = 0; foreach ($grp['items'] as $git) $totStock += (float)($git['stock'] ?? 0); echo number_format($totStock, 0, ',', '.') ?></td>
                <td class="num"><?= $firstIt['shown_price'] !== null ? view_money((float)$firstIt['shown_price']) : '—' ?></td>

                <?php for ($b = 1; $b <= 3; $b++):
                    $price = $firstIt['s' . $b . '_high'] !== null ? (float)$firstIt['s' . $b . '_high'] : null;
                    $firstBc = (string)($firstIt['barcode'] ?? '');
                    $prod = $prodMap[$firstBc] ?? null;
                    $hit = ($price !== null) ? tariff_lookup($db, $uid, 'trendyol', $firstBc, $price) : null;
                    $rate = $hit !== null ? (float)$hit['rate'] : (float)($prod['commission_rate'] ?? 21.0);
                    $lv = ($prod !== null && $price !== null) ? promo_profit_at($price, $rate, $prod, $settings, $rates) : null;
                    $isSel = $firstIt['selected_band'] !== null && (int)$firstIt['selected_band'] === $b;
                ?>
                  <td class="c-band<?= $isSel ? ' is-sel' : '' ?>" data-box="<?= $b ?>">
                    <?php if ($price === null): ?>
                      <div class="mband-empty">—</div>
                    <?php else: ?>
                      <div class="band">
                        <div class="band-range"><?= $b ?> yıldız üst fiyat</div>
                        <div class="band-price"><?= view_money($price) ?></div>
                        <div class="band-row"><span class="band-label">Komisyon</span><span class="band-rate">%<?= calc_format($rate) ?></span></div>
                        <?php if ($lv !== null): ?><div class="mprofit<?= $lv['profit'] < 0 ? ' neg' : '' ?>"><?= view_money($lv['profit']) ?> Kâr (<?= view_pct($lv['margin']) ?>)</div>
                        <?php else: ?><div class="mprofit" style="background:#F3EFED;color:#8D7F7C">maliyet yok</div><?php endif; ?>
                        <form method="post" action="<?= $base ?>" class="star-select-form">
                          <?= csrf_field() ?>
                          <input type="hidden" name="action" value="<?= $isSel ? 'deselect' : 'select' ?>">
                          <input type="hidden" name="fid" value="<?= (int)$firstIt['id'] ?>">
                          <input type="hidden" name="band" value="<?= $b ?>">
                          <button class="mselect-btn<?= $isSel ? ' is-on' : '' ?>" type="submit"><span class="mtick"><?= $isSel ? '✓' : '○' ?></span><span><?= $isSel ? 'Seçimi Kaldır' : 'Bu Fiyatı Seç' ?></span></button>
                        </form>
                      </div>
                    <?php endif; ?>
                  </td>
                <?php endfor; ?>
              </tr>
              <?php if ($grp['variants'] > 1): ?>
                <tr>
                  <td colspan="6" style="padding:0 0 10px 0;background:#fafafa">
                    <details>
                      <summary style="cursor:pointer;padding:6px 10px;font-size:12px;color:var(--muted)">Varyantları göster (<?= (int)$grp['variants'] ?> adet)</summary>
                      <table class="data" style="margin:6px 0 0">
                        <thead><tr><th>Barkod</th><th class="num">Stok</th><th class="num">1 Yıldız</th><th class="num">2 Yıldız</th><th class="num">3 Yıldız</th><th>Seçim</th></tr></thead>
                        <tbody>
                        <?php foreach ($grp['items'] as $it): ?>
                          <tr>
                            <td class="mono"><?= view_e((string)$it['barcode']) ?></td>
                            <td class="num"><?= $it['stock'] !== null ? number_format((float)$it['stock'], 0, ',', '.') : '—' ?></td>
                            <td class="num"><?= $it['s1_high'] !== null ? view_money((float)$it['s1_high']) : '—' ?></td>
                            <td class="num"><?= $it['s2_high'] !== null ? view_money((float)$it['s2_high']) : '—' ?></td>
                            <td class="num"><?= $it['s3_high'] !== null ? view_money((float)$it['s3_high']) : '—' ?></td>
                            <td><?= $it['selected_band'] !== null ? '<span class="badge ok">' . (int)$it['selected_band'] . '. fiyat seçili</span>' : '' ?></td>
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
        </table>
      </div>
    </div>

    <script>
      (function () {
        document.querySelectorAll('form.star-select-form').forEach(function (f) {
          f.addEventListener('submit', function (ev) {
            ev.preventDefault();
            var fd = new FormData(f); fd.append('ajax', '1');
            fetch(f.getAttribute('action'), { method: 'POST', body: fd, credentials: 'same-origin' })
              .then(function (r) { return r.json(); })
              .then(function (d) {
                if (!d || !d.ok) return;
                var row = f.closest('tr.mrow');
                if (!row) return;
                row.querySelectorAll('[data-box]').forEach(function (cell) {
                  cell.classList.remove('is-sel');
                  var b = cell.querySelector('.mselect-btn');
                  if (b) { b.classList.remove('is-on'); var t = b.querySelector('.mtick'); if (t) t.textContent = '○'; var s = b.querySelectorAll('span'); if (s[1]) s[1].textContent = 'Bu Fiyatı Seç'; }
                });
                if (d.band) {
                  var cell = row.querySelector('[data-box="' + d.band + '"]');
                  if (cell) {
                    cell.classList.add('is-sel');
                    var b = cell.querySelector('.mselect-btn');
                    if (b) { b.classList.add('is-on'); var t = b.querySelector('.mtick'); if (t) t.textContent = '✓'; var s = b.querySelectorAll('span'); if (s[1]) s[1].textContent = 'Seçimi Kaldır'; }
                  }
                }
                var det = row.nextElementSibling;
                if (det && det.querySelector('details')) {
                  det.querySelectorAll('tbody tr').forEach(function (tr) {
                    var last = tr.lastElementChild;
                    if (!last) return;
                    last.innerHTML = d.band ? '<span class="badge ok">' + d.band + '. fiyat seçili</span>' : '';
                  });
                }
                var cnt = document.getElementById('star-count'); if (cnt) cnt.textContent = d.total + ' ürün seçili';
              }).catch(function () {});
          });
        });
      })();
    </script>
    <?php
    app_layout_end();
}

function app_star_download(PDO $db): void {
    $uid = app_require_user();
    app_require_feature('export.excel');
    $name = (string)($_GET['f'] ?? '');
    if ($name === '' || !preg_match('/^covisca-etiket-' . $uid . '-\d{14}\.xlsx$/', $name)) { http_response_code(404); exit; }
    $path = covisca_data_dir() . '/exports/' . $name;
    if (!is_file($path)) { http_response_code(404); exit; }
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $name . '"');
    header('Content-Length: ' . filesize($path));
    readfile($path);
    exit;
}
