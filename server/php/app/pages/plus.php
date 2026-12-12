<?php
declare(strict_types=1);

/*
 * covisca — Plus Komisyon Tarifesi (kart + seçim + Excel).
 */

require_once __DIR__ . '/../layout.php';
require_once __DIR__ . '/../../lib/plus.php';
require_once __DIR__ . '/../../lib/promo.php';
require_once __DIR__ . '/../../lib/settings.php';
require_once __DIR__ . '/../../lib/cargo.php';
require_once __DIR__ . '/../../lib/xlsx.php';
require_once __DIR__ . '/../../lib/xlsx_write.php';
require_once __DIR__ . '/../../lib/prodphoto.php';
require_once __DIR__ . '/../../lib/how_modal.php';

function app_plus_page(PDO $db): void {
    $uid = app_require_user();
    app_require_feature('promo.tools');
    $base = '/panel/promosyon/plus-komisyon-tarifesi';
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
                $name = (string)($file['name'] ?? 'plus');
                $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
                $rows = $ext === 'csv'
                    ? array_map(static fn($l) => array_map('trim', str_getcsv($l, ';', '"', '')), array_filter(preg_split('/\r\n|\r|\n/', (string)file_get_contents((string)$file['tmp_name'])) ?: []))
                    : xlsx_read_rows((string)$file['tmp_name'], 0);
                $parsed = plus_parse_rows($rows);
                $res = plus_import($db, $uid, $parsed, $name);
                if (!empty($res['ok']) && $ext !== 'csv' && !empty($res['upload_id'])) {
                    // Orijinal Trendyol şablonunu sakla (dışa aktarımda yalnız seçili hücreler yamalanacak).
                    $upDir = covisca_data_dir() . '/uploads';
                    if (!is_dir($upDir)) @mkdir($upDir, 0700, true);
                    $srcPath = $upDir . '/plus-' . (int)$res['upload_id'] . '.xlsx';
                    if (@copy((string)$file['tmp_name'], $srcPath)) {
                        $db->prepare('UPDATE promo_uploads SET source_path = ? WHERE id = ?')
                            ->execute([$srcPath, (int)$res['upload_id']]);
                    }
                }
                flash_set(!empty($res['ok']) ? 'ok' : 'bad', !empty($res['ok'])
                    ? $res['rows'] . ' plus ürün yüklendi'
                    : (string)($res['error'] ?? 'Dosya okunamadı.'));
            }
            header('Location: ' . $base);
            exit;
        }

        if ($action === 'select' || $action === 'deselect') {
            $st = $db->prepare('SELECT * FROM promo_plus WHERE id = ? AND user_id = ?');
            $st->execute([$fid, $uid]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                if ($action === 'select') {
                    $price = plus_candidate_price($row);
                    $db->prepare("UPDATE promo_plus SET selected_price = ?, selected_source = 'plus' WHERE id = ?")
                        ->execute([$price, $fid]);
                } else {
                    $db->prepare('UPDATE promo_plus SET selected_price = NULL, selected_source = NULL WHERE id = ?')->execute([$fid]);
                }
            }
            if ($ajax) {
                $st = $db->prepare('SELECT * FROM promo_plus WHERE id = ? AND user_id = ?');
                $st->execute([$fid, $uid]);
                $row = $st->fetch(PDO::FETCH_ASSOC) ?: null;
                $total = (int)$db->query("SELECT COUNT(*) FROM promo_plus WHERE user_id = {$uid} AND selected_price IS NOT NULL")->fetchColumn();
                covisca_respond_json([
                    'ok' => true,
                    'fid' => $fid,
                    'selected' => $row !== null && $row['selected_price'] !== null,
                    'price_text' => $row !== null && $row['selected_price'] !== null ? calc_format((float)$row['selected_price']) . ' ₺' : null,
                    'total' => $total,
                ]);
            }
            header('Location: ' . $base);
            exit;
        }

        if ($action === 'bulk_threshold') {
            $basis = (string)($_POST['basis'] ?? 'margin');
            if (!in_array($basis, ['profit', 'margin', 'ratio'], true)) $basis = 'margin';
            $value = (float)str_replace(',', '.', (string)($_POST['value'] ?? '0'));
            if ($value <= 0) {
                flash_set('bad', 'Eşik değeri 0’dan büyük olmalı.');
                header('Location: ' . $base);
                exit;
            }
            $settings = settings_get($db, $uid);
            $rates = cargo_rates_load($db, $uid, 'trendyol');
            $st = $db->prepare('SELECT * FROM promo_plus WHERE user_id = ? ORDER BY id');
            $st->execute([$uid]);
            $items = $st->fetchAll(PDO::FETCH_ASSOC);
            $prodSt = $db->prepare("SELECT cost, cost_vat, desi, kdv, commission_rate FROM products WHERE user_id = ? AND marketplace = 'trendyol' AND barcode = ?");
            $db->prepare("UPDATE promo_plus SET selected_price = NULL, selected_source = NULL WHERE user_id = ?")->execute([$uid]);
            $upd = $db->prepare("UPDATE promo_plus SET selected_price = ?, selected_source = 'plus' WHERE id = ?");
            $n = 0;
            foreach ($items as $it) {
                $prodSt->execute([$uid, (string)$it['barcode']]);
                $prod = $prodSt->fetch(PDO::FETCH_ASSOC) ?: null;
                $rate = $it['plus_commission'] !== null ? (float)$it['plus_commission'] : (float)($prod['commission_rate'] ?? 21.0);
                $price = plus_candidate_price($it);
                $lv = ($prod !== null && $price !== null) ? promo_profit_at($price, $rate, $prod, $settings, $rates) : null;
                if ($lv === null) continue;
                $ok = match ($basis) {
                    'profit' => (float)$lv['profit'] >= $value,
                    'ratio' => (float)$lv['profit'] / max(0.01, (float)($prod['cost'] ?? 0)) * 100 >= $value,
                    default => (float)$lv['margin'] >= $value,
                };
                if ($ok) { $upd->execute([$price, (int)$it['id']]); $n++; }
            }
            flash_set('ok', $n . ' ürün eşiği karşıladığı için seçildi.');
            header('Location: ' . $base);
            exit;
        }

        if ($action === 'clear') {
            $db->prepare('UPDATE promo_plus SET selected_price = NULL, selected_source = NULL WHERE user_id = ?')->execute([$uid]);
            flash_set('ok', 'Tüm seçimler kaldırıldı.');
            header('Location: ' . $base);
            exit;
        }

        if ($action === 'export') {
            $rows = plus_export_rows($db, $uid);
            if (count($rows) <= 1) {
                flash_set('bad', 'Dışa aktarılacak satır yok.');
                header('Location: ' . $base);
                exit;
            }
            if (!is_dir($exportsDir)) @mkdir($exportsDir, 0700, true);
            $name = 'covisca-plus-' . $uid . '-' . date('YmdHis') . '.xlsx';
            $path = $exportsDir . '/' . $name;

            $act = tariff_active($db, $uid, 'trendyol', 'plus');
            $source = (string)($act['source_path'] ?? '');
            $patched = false;
            if ($source !== '' && is_file($source)) {
                $templateRows = xlsx_read_rows($source, 0);
                $sel = [];
                $st = $db->prepare('SELECT barcode, selected_price FROM promo_plus WHERE upload_id = ? AND selected_price IS NOT NULL');
                $st->execute([(int)$act['id']]);
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $sr) $sel[(string)$sr['barcode']] = (float)$sr['selected_price'];
                $updates = [];
                for ($i = 1, $n = count($templateRows); $i < $n; $i++) {
                    $bc = (string)($templateRows[$i][2] ?? '');
                    if ($bc === '' || !isset($sel[$bc])) continue; // dokunma
                    $updates['T' . ($i + 1)] = ['value' => $sel[$bc], 'type' => 'n'];
                }
                // Trendyol Plus yükleyicisi inlineStr okumuyor: metinleri shared string'e,
                // "Ürün Id"yi (B) sayısal tipe çevir, sonra seçili T hücrelerini yaz.
                $tmp = $path . '.norm.xlsx';
                if (xlsx_shared_normalize($source, $tmp, ['B'])) {
                    $patched = xlsx_patch_cells($tmp, $path, $updates);
                    @unlink($tmp);
                }
            }
            if (!$patched) $patched = xlsx_write($path, $rows, 'Plus');
            if (!$patched) {
                flash_set('bad', 'Excel oluşturulamadı.');
            } else {
                covisca_session_start();
                $_SESSION['plus_export'] = $name;
                flash_set('ok', 'Excel oluşturuldu (Trendyol şablonu korunarak yalnız seçili fiyatlar işlendi). Dosyayı Trendyol paneline yükleyebilirsin.');
            }
            header('Location: ' . $base);
            exit;
        }
    }

    $active = tariff_active($db, $uid, 'trendyol', 'plus');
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
        $st = $db->prepare("SELECT COUNT(*) FROM promo_plus WHERE $whereSql");
        $st->execute($args);
        $total = (int)$st->fetchColumn();
        $st = $db->prepare("SELECT * FROM promo_plus WHERE $whereSql ORDER BY title, barcode LIMIT $per OFFSET " . (($page - 1) * $per));
        $st->execute($args);
        $items = $st->fetchAll(PDO::FETCH_ASSOC);
        $selectedCount = (int)$db->query("SELECT COUNT(*) FROM promo_plus WHERE user_id = {$uid} AND selected_price IS NOT NULL")->fetchColumn();
    }

    $settings = settings_get($db, $uid);
    $rates = cargo_rates_load($db, $uid, 'trendyol');

    covisca_session_start();
    $exportFile = (string)($_SESSION['plus_export'] ?? '');
    unset($_SESSION['plus_export']);
    $email = app_user_email($db, $uid);

    app_layout_start('Plus Komisyon Tarifesi', $base, ['email' => $email]);
    app_page_head('Plus Komisyon Tarifesi', $active ? (int)$active['row_count'] . ' ürün' : 'Plus tarifesi dosyasını yükle');
    flash_render();
    ?>

    <?php if ($exportFile !== ''): ?>
      <div class="alert ok" style="margin-bottom:12px">
        <div>Excel oluşturuldu.</div>
        <a class="btn btn-sm" style="margin-left:auto" href="<?= $base ?>/download?f=<?= view_e(rawurlencode($exportFile)) ?>">Excel Dosyası İndir</a>
      </div>
    <?php endif; ?>

    <div class="card" style="margin-bottom:14px">
      <div class="card-head"><h3>Plus Komisyon Tarifesi Excel Dosyası Yükle</h3></div>
      <form method="post" action="<?= $base ?>" enctype="multipart/form-data" style="display:flex;gap:12px;flex-wrap:wrap;align-items:flex-end">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="upload">
        <div class="field" style="margin:0">
          <label for="file">Dosya (.xlsx / .csv)</label>
          <input class="input" id="file" name="file" type="file" accept=".xlsx,.csv" required>
        </div>
        <button class="btn" type="submit">Yükle</button>
        <span class="small muted" style="margin-left:auto"><?= $total ?> ürün · <?= $selectedCount ?> seçili</span>
      </form>
    </div>

    <?php if (!$active): ?>
      <div class="card"><div class="empty"><h3>Plus dosyası yüklenmedi</h3></div></div>
      <?php app_layout_end(); return; ?>
    <?php endif; ?>

    <div class="mcard">
      <div class="mtitle"><span>Plus Komisyon Kârlılık Analizi</span>
        <div class="mzoom"><button type="button" class="mzoom-btn" data-zoom="0.85">A−</button><span class="mzoom-val" id="zoom-label">100%</span><button type="button" class="mzoom-btn" data-zoom="1">A+</button></div>
      </div>
      <div class="mtoolbar">
        <form method="post" action="<?= $base ?>" class="inline" style="display:flex;gap:6px;align-items:center;flex-wrap:wrap">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="bulk_threshold">
          <select class="input input-sm" name="basis" style="width:auto">
            <option value="margin">Kâr Marjı %</option>
            <option value="ratio">Kâr Oranı %</option>
            <option value="profit">Kâr Tutarı ₺</option>
          </select>
          <input class="input input-sm" name="value" placeholder="Eşik" inputmode="decimal" style="width:88px">
          <button class="mbtn-dark" type="submit">Eşiğe göre seç</button>
        </form>
        <span class="mcount" id="plus-count"><?= $selectedCount ?> ürün seçili</span>
        <div class="mtoolbar-right">
          <form method="post" action="<?= $base ?>" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="export"><button class="mbtn-outline" type="submit">Seçimlerimi Kaydet ve İndir</button></form>
          <form method="post" action="<?= $base ?>" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="clear"><button class="mbtn-outline" type="submit" <?= $selectedCount === 0 ? 'disabled' : '' ?>>Tüm Seçimleri Kaldır</button></form>
        </div>
      </div>
      <div class="mtable-wrap">
        <table class="mtable">
          <thead><tr><th>Ürün</th><th class="num">Stok</th><th class="num">Güncel TSF</th><th class="c-band">Plus Fiyatı</th></tr></thead>
          <tbody>
            <?php if (!$items): ?><tr><td colspan="4" style="padding:24px;text-align:center;color:var(--muted)">Kayıt yok.</td></tr><?php endif; ?>
            <?php $imgMap = products_image_map($db, $uid, 'trendyol', array_column($items, 'barcode')); ?>
            <?php foreach ($items as $it):
                $st = $db->prepare("SELECT cost, cargo, cost_vat, desi, kdv, commission_rate FROM products WHERE user_id=? AND marketplace='trendyol' AND barcode=?");
                $st->execute([$uid, (string)$it['barcode']]);
                $prod = $st->fetch(PDO::FETCH_ASSOC) ?: null;
                $rate = $it['plus_commission'] !== null ? (float)$it['plus_commission'] : (float)($prod['commission_rate'] ?? 21.0);
                $price = plus_candidate_price($it);
                $lv = ($prod !== null && $price !== null) ? promo_profit_at($price, $rate, $prod, $settings, $rates) : null;
                $isSel = $it['selected_price'] !== null;
            ?>
              <tr class="mrow" id="pl-<?= (int)$it['id'] ?>">
                <td style="min-width:260px">
                  <div class="pcell"><?= prod_img($imgMap[(string)$it['barcode']] ?? '', mb_substr((string)$it['title'], 0, 1)) ?><div>
                  <div class="mprod-title"><?= view_e((string)$it['title']) ?></div>
                  <div class="mprod-meta mono"><?= view_e((string)$it['barcode']) ?></div>
                  <div class="mprod-meta"><?= view_e((string)$it['category']) ?></div>
                  </div></div>
                  <?php if ($lv === null): ?><span class="badge warn" style="margin-top:4px">maliyet yok</span><?php endif; ?>
                  <span class="badge ok" style="margin-top:4px<?= $isSel ? '' : ';display:none' ?>">seçili: <?= $isSel ? view_money((float)$it['selected_price']) : '' ?></span>
                </td>
                <td class="num"><?= $it['stock'] !== null ? number_format((float)$it['stock'], 0, ',', '.') : '—' ?></td>
                <td class="num"><?= $it['current_tsf'] !== null ? view_money((float)$it['current_tsf']) : '—' ?></td>
                <td class="c-band<?= $isSel ? ' is-sel' : '' ?>" data-box="plus">
                  <div class="band">
                    <div class="band-range">Plus müşteri fiyatı</div>
                    <div class="band-price"><?= $price !== null ? view_money($price) : '—' ?></div>
                    <div class="band-row"><span class="band-label">Komisyon</span><span class="band-rate">%<?= calc_format($rate) ?></span></div>
                    <?php if ($lv !== null): ?><div class="mprofit<?= $lv['profit'] < 0 ? ' neg' : '' ?>"><?= view_money($lv['profit']) ?> Kâr (<?= view_pct($lv['margin']) ?>)</div> <?= how_button(['price' => (float)$price, 'cost' => (float)$prod['cost'], 'cargo' => (float)($prod['cargo'] ?? 0), 'kom' => (float)$price * $rate / 100, 'kar' => (float)$lv['profit'], 'title' => (string)$it['title'], 'size' => (string)$it['barcode'], 'foto' => (string)($imgMap[(string)$it['barcode']] ?? ''), 'lab' => 'Plus net kârı']) ?>
                    <?php else: ?><div class="mprofit" style="background:#F3EFED;color:#8D7F7C">maliyet yok</div><?php endif; ?>
                    <form method="post" action="<?= $base ?>" class="plus-select-form">
                      <?= csrf_field() ?>
                      <input type="hidden" name="action" value="<?= $isSel ? 'deselect' : 'select' ?>">
                      <input type="hidden" name="fid" value="<?= (int)$it['id'] ?>">
                      <button class="mselect-btn<?= $isSel ? ' is-on' : '' ?>" type="submit"><span class="mtick"><?= $isSel ? '✓' : '○' ?></span><span><?= $isSel ? 'Seçimi Kaldır' : 'Bu Fiyatı Seç' ?></span></button>
                    </form>
                  </div>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>

    <script>
      (function () {
        document.querySelectorAll('form.plus-select-form').forEach(function (f) {
          f.addEventListener('submit', function (ev) {
            ev.preventDefault();
            var fd = new FormData(f); fd.append('ajax', '1');
            fetch(f.getAttribute('action'), { method: 'POST', body: fd, credentials: 'same-origin' })
              .then(function (r) { return r.json(); })
              .then(function (d) {
                if (!d || !d.ok) return;
                var row = document.getElementById('pl-' + d.fid);
                if (!row) return;
                var cell = row.querySelector('[data-box="plus"]');
                var btn = row.querySelector('.mselect-btn');
                var badge = row.querySelector('.badge.ok');
                cell.classList.toggle('is-sel', d.selected);
                btn.classList.toggle('is-on', d.selected);
                btn.querySelector('.mtick').textContent = d.selected ? '✓' : '○';
                btn.querySelectorAll('span')[1].textContent = d.selected ? 'Seçimi Kaldır' : 'Bu Fiyatı Seç';
                var act = f.querySelector('input[name=action]'); if (act) act.value = d.selected ? 'deselect' : 'select';
                if (badge) { badge.style.display = d.selected ? '' : 'none'; if (d.price_text) badge.textContent = 'seçili: ' + d.price_text; }
                var cnt = document.getElementById('plus-count'); if (cnt) cnt.textContent = d.total + ' ürün seçili';
              }).catch(function () {});
          });
        });
      })();
    </script>
    <?php
    echo how_modal_html();
    echo how_modal_js();
    app_layout_end();
}

function app_plus_download(PDO $db): void {
    $uid = app_require_user();
    app_require_feature('export.excel');
    $name = (string)($_GET['f'] ?? '');
    if ($name === '' || !preg_match('/^covisca-plus-' . $uid . '-\d{14}\.xlsx$/', $name)) { http_response_code(404); exit; }
    $path = covisca_data_dir() . '/exports/' . $name;
    if (!is_file($path)) { http_response_code(404); exit; }
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $name . '"');
    header('Content-Length: ' . filesize($path));
    readfile($path);
    exit;
}
