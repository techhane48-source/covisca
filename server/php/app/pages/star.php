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
            if ($action === 'select') {
                $band = (int)($_POST['band'] ?? 0);
                if (in_array($band, [1, 2, 3], true)) {
                    $col = 's' . $band . '_high';
                    $db->prepare("UPDATE promo_star SET selected_price = $col, selected_band = ? WHERE id = ? AND user_id = ?")
                        ->execute([$band, $fid, $uid]);
                }
            } else {
                $db->prepare('UPDATE promo_star SET selected_price = NULL, selected_band = NULL WHERE id = ? AND user_id = ?')
                    ->execute([$fid, $uid]);
            }
            if ($ajax) {
                $st = $db->prepare('SELECT * FROM promo_star WHERE id = ? AND user_id = ?');
                $st->execute([$fid, $uid]);
                $row = $st->fetch(PDO::FETCH_ASSOC) ?: null;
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
    $selectedCount = 0;
    if ($uploadId > 0) {
        $where = ['upload_id = ?'];
        $args = [$uploadId];
        if ($q !== '') { $where[] = '(barcode LIKE ? OR title LIKE ? OR model_code LIKE ?)'; array_push($args, "%$q%", "%$q%", "%$q%"); }
        $whereSql = implode(' AND ', $where);
        $st = $db->prepare("SELECT COUNT(*) FROM promo_star WHERE $whereSql");
        $st->execute($args);
        $total = (int)$st->fetchColumn();
        $st = $db->prepare("SELECT * FROM promo_star WHERE $whereSql ORDER BY title, barcode LIMIT $per OFFSET " . (($page - 1) * $per));
        $st->execute($args);
        $items = $st->fetchAll(PDO::FETCH_ASSOC);
        $selectedCount = (int)$db->query("SELECT COUNT(*) FROM promo_star WHERE user_id = {$uid} AND selected_price IS NOT NULL")->fetchColumn();
    }

    $settings = settings_get($db, $uid);
    $rates = cargo_rates_load($db, $uid, 'trendyol');

    covisca_session_start();
    $exportFile = (string)($_SESSION['star_export'] ?? '');
    unset($_SESSION['star_export']);
    $email = app_user_email($db, $uid);

    app_layout_start('Avantajlı Ürün Etiketi', $base, ['email' => $email]);
    app_page_head('Avantajlı Ürün Etiketi', $active ? (int)$active['row_count'] . ' ürün' : 'Avantajlı etiket dosyasını yükle');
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
        <span class="small muted" style="margin-left:auto"><?= $total ?> ürün · <?= $selectedCount ?> seçili</span>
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
            <?php if (!$items): ?><tr><td colspan="6" style="padding:24px;text-align:center;color:var(--muted)">Kayıt yok.</td></tr><?php endif; ?>
            <?php foreach ($items as $it):
                $st = $db->prepare("SELECT cost, cost_vat, desi, kdv, commission_rate FROM products WHERE user_id=? AND marketplace='trendyol' AND barcode=?");
                $st->execute([$uid, (string)$it['barcode']]);
                $prod = $st->fetch(PDO::FETCH_ASSOC) ?: null;
                $selBand = $it['selected_band'] !== null ? (int)$it['selected_band'] : 0;
            ?>
              <tr class="mrow" id="st-<?= (int)$it['id'] ?>">
                <td style="min-width:260px">
                  <div class="mprod-title"><?= view_e((string)$it['title']) ?></div>
                  <div class="mprod-meta mono"><?= view_e((string)$it['barcode']) ?></div>
                  <div class="mprod-meta"><?= view_e((string)$it['category']) ?></div>
                  <?php if ($prod === null || (float)$prod['cost'] <= 0): ?><span class="badge warn" style="margin-top:4px">maliyet yok</span><?php endif; ?>
                </td>
                <td class="num"><?= $it['stock'] !== null ? number_format((float)$it['stock'], 0, ',', '.') : '—' ?></td>
                <td class="num"><?= $it['shown_price'] !== null ? view_money((float)$it['shown_price']) : '—' ?></td>

                <?php for ($b = 1; $b <= 3; $b++):
                    $price = $it['s' . $b . '_high'] !== null ? (float)$it['s' . $b . '_high'] : null;
                    $hit = ($price !== null) ? tariff_lookup($db, $uid, 'trendyol', (string)$it['barcode'], $price) : null;
                    $rate = $hit !== null ? (float)$hit['rate'] : (float)($prod['commission_rate'] ?? 21.0);
                    $lv = ($prod !== null && $price !== null) ? promo_profit_at($price, $rate, $prod, $settings, $rates) : null;
                    $isSel = $selBand === $b;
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
                          <input type="hidden" name="fid" value="<?= (int)$it['id'] ?>">
                          <input type="hidden" name="band" value="<?= $b ?>">
                          <button class="mselect-btn<?= $isSel ? ' is-on' : '' ?>" type="submit"><span class="mtick"><?= $isSel ? '✓' : '○' ?></span><span><?= $isSel ? 'Seçimi Kaldır' : 'Bu Fiyatı Seç' ?></span></button>
                        </form>
                      </div>
                    <?php endif; ?>
                  </td>
                <?php endfor; ?>
              </tr>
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
                var row = document.getElementById('st-' + d.fid);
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
