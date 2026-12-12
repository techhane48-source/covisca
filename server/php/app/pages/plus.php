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
      <div class="cards-wrap" id="cardsWrap">
        <div class="thead" style="grid-template-columns:86px minmax(230px,1.3fr) repeat(4,minmax(150px,1fr)) 108px">
          <div>Stok</div><div>Ürün</div>
          <div class="c">1. Fiyat Aralığı</div><div class="c">2. Fiyat Aralığı</div><div class="c">3. Fiyat Aralığı</div><div class="c">4. Fiyat Aralığı</div>
          <div>Güncel TSF</div>
        </div>
        <?php if (!$items): ?><div class="empty">Kayıt yok.</div><?php endif; ?>
        <?php $imgMap = products_image_map($db, $uid, 'trendyol', array_column($items, 'barcode')); ?>
        <?php
        $bandMap = [];
        $actCs = $db->prepare("SELECT id FROM promo_uploads WHERE user_id = ? AND marketplace = 'trendyol' AND file_type = 'commission' AND is_active = 1 ORDER BY id DESC LIMIT 1");
        $actCs->execute([$uid]);
        $actCid = (int)($actCs->fetchColumn() ?: 0);
        if ($actCid > 0 && $items) {
            $inB = implode(',', array_fill(0, count($items), '?'));
            $bsq = $db->prepare("SELECT barcode, p1_start, p1_end, r1, p2_start, p2_end, r2, p3_start, p3_end, r3, p4_start, p4_end, r4 FROM promo_items WHERE upload_id = ? AND barcode IN ($inB)");
            $bsq->execute(array_merge([$actCid], array_column($items, 'barcode')));
            foreach ($bsq->fetchAll(PDO::FETCH_ASSOC) as $br) {
                $bl = [];
                foreach ([1, 2, 3, 4] as $bi) {
                    $rk = 'r' . $bi;
                    if (empty($br[$rk]) || (float)$br[$rk] <= 0) continue;
                    $sv = (float)($br['p' . $bi . '_start'] ?? 0); $ev = (float)($br['p' . $bi . '_end'] ?? 0);
                    if ($bi === 1) { $bl[] = ['lo' => $sv, 'hi' => null, 'oran' => (float)$br[$rk]]; }
                    else { $bl[] = ['lo' => min($sv, $ev), 'hi' => max($sv, $ev), 'oran' => (float)$br[$rk]]; }
                }
                if ($bl) $bandMap[(string)$br['barcode']] = $bl;
            }
        }
        ?>
            <?php foreach ($items as $it):
                $st = $db->prepare("SELECT cost, cargo, cost_vat, desi, kdv, commission_rate FROM products WHERE user_id=? AND marketplace='trendyol' AND barcode=?");
                $st->execute([$uid, (string)$it['barcode']]);
                $prod = $st->fetch(PDO::FETCH_ASSOC) ?: null;
                $rate = $it['plus_commission'] !== null ? (float)$it['plus_commission'] : (float)($prod['commission_rate'] ?? 21.0);
                $price = plus_candidate_price($it);
                $lv = ($prod !== null && $price !== null) ? promo_profit_at($price, $rate, $prod, $settings, $rates) : null;
                $isSel = $it['selected_price'] !== null;
            ?>
              <div class="pcard mrow" id="pl-<?= (int)$it['id'] ?>">
                <div class="prow" style="grid-template-columns:86px minmax(230px,1.3fr) repeat(4,minmax(150px,1fr)) 108px">
                <div class="cvar"><div class="vtoggle"><?= $it['stock'] !== null ? number_format((float)$it['stock'], 0, ',', '.') : '—' ?><span>STOK</span></div></div>
                <div class="cprod">
                  <div class="pcell"><?= prod_img($imgMap[(string)$it['barcode']] ?? '', mb_substr((string)$it['title'], 0, 1)) ?><div>
                  <div class="mprod-title"><?= view_e((string)$it['title']) ?></div>
                  <div class="mprod-meta mono"><?= view_e((string)$it['barcode']) ?></div>
                  <div class="mprod-meta"><?= view_e((string)$it['category']) ?></div>
                  </div></div>
                  <?php if ($lv === null): ?><span class="badge warn" style="margin-top:4px">maliyet yok</span><?php endif; ?>
                  <span class="badge ok" style="margin-top:4px<?= $isSel ? '' : ';display:none' ?>">seçili: <?= $isSel ? view_money((float)$it['selected_price']) : '' ?></span>
                </div>
                <div class="bgrid" style="grid-column:3 / span 4;grid-template-columns:repeat(4,minmax(0,1fr))">
                <?php
                $cbands = $bandMap[(string)$it['barcode']] ?? [];
                $pPrice = $price !== null ? (float)$price : 0.0;
                $matchBi = null;
                foreach ($cbands as $cbi => $cb) {
                    if ($cb['hi'] === null) { if ($pPrice >= $cb['lo']) $matchBi = $cbi; }
                    elseif ($pPrice >= $cb['lo'] && $pPrice <= $cb['hi']) { $matchBi = $cbi; break; }
                }
                $fallbackBand = false;
                if (!$cbands || $matchBi === null) { $cbands = [['lo' => 0, 'hi' => null, 'oran' => $rate]]; $matchBi = 0; $fallbackBand = true; }
                foreach ($cbands as $cbi => $cb):
                    $isMatch = ($cbi === $matchBi);
                    $exPrice = $isMatch ? $pPrice : ($cb['hi'] === null ? max((float)$cb['lo'], $pPrice) : round(((float)$cb['lo'] + (float)$cb['hi']) / 2, 2));
                    $elv = ($prod !== null && $exPrice > 0) ? promo_profit_at($exPrice, (float)$cb['oran'], $prod, $settings, $rates) : null;
                    $rangetxt = $fallbackBand ? 'Plus müşteri fiyatı' : ($cb['hi'] === null ? view_money((float)$cb['lo']) . ' ₺ ve üzeri' : view_money((float)$cb['lo']) . ' – ' . view_money((float)$cb['hi']) . ' ₺');
                ?>
                  <div class="bcell c-band<?= ($isSel && $isMatch) ? ' is-sel' : '' ?>"<?= $isMatch ? ' data-box="plus"' : '' ?>>
                    <div class="brange"><?= $rangetxt ?></div>
                    <div class="bd-price"><?= $exPrice > 0 ? view_money($exPrice) : '—' ?> · komisyon <b>%<?= calc_format((float)$cb['oran']) ?></b></div>
                    <?php if ($elv !== null): ?>
                      <div class="bd-profit num <?= $elv['profit'] < 0 ? 'neg' : 'pos' ?>"><?= view_money((float)$elv['profit']) ?> <span class="bmarj">marj <?= view_pct((float)$elv['margin']) ?></span></div>
                    <?php else: ?>
                      <div class="mband-empty">maliyet yok</div>
                    <?php endif; ?>
                    <form method="post" action="<?= $base ?>" class="plus-select-form">
                      <?= csrf_field() ?>
                      <input type="hidden" name="action" value="<?= $isSel ? 'deselect' : 'select' ?>">
                      <input type="hidden" name="fid" value="<?= (int)$it['id'] ?>">
                      <button class="mselect-btn<?= ($isSel && $isMatch) ? ' is-on' : '' ?>" type="submit"><span class="mtick"><?= ($isSel && $isMatch) ? '✓' : '○' ?></span><span><?= ($isSel && $isMatch) ? 'Seçimi Kaldır' : 'Bu Fiyatı Seç' ?></span></button>
                    </form>
                    <?php if ($elv !== null): ?><?= how_button(['price' => $exPrice, 'cost' => (float)$elv['cost'], 'cargo' => (float)$elv['cargo'], 'kom' => (float)$elv['commission'], 'stopaj' => (float)$elv['stopaj'], 'kdv' => (float)$elv['net_kdv'], 'hizmet' => (float)$elv['service'], 'kar' => (float)$elv['profit'], 'title' => (string)$it['title'], 'size' => ($cbi + 1) . '. Bant · ' . $rangetxt, 'barcode' => (string)$it['barcode'], 'foto' => (string)($imgMap[(string)$it['barcode']] ?? ''), 'lab' => 'Plus net kârı']) ?><?php endif; ?>
                  </div>
                <?php endforeach; ?>
                </div>
                <div class="cman">
                  <div class="kpi-label">Güncel TSF</div>
                  <div class="bd-price" style="font-size:15px;font-weight:800"><?= $it['current_tsf'] !== null ? view_money((float)$it['current_tsf']) : '—' ?></div>
                </div>
                </div>
              </div>
            <?php endforeach; ?>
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
                var badge = row.querySelector('.badge.ok');
                if (cell) cell.classList.toggle('is-sel', d.selected);
                row.querySelectorAll('.mselect-btn').forEach(function (btn) {
                  btn.classList.toggle('is-on', d.selected);
                  var t = btn.querySelector('.mtick'); if (t) t.textContent = d.selected ? '✓' : '○';
                  var s = btn.querySelectorAll('span'); if (s[1]) s[1].textContent = d.selected ? 'Seçimi Kaldır' : 'Bu Fiyatı Seç';
                });
                row.querySelectorAll('form.plus-select-form').forEach(function (of) {
                  var a = of.querySelector('input[name=action]');
                  if (a) a.value = d.selected ? 'deselect' : 'select';
                });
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
