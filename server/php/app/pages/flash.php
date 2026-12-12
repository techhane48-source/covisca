<?php
declare(strict_types=1);

/*
 * covisca — Flash Ürünler (24 saat) — komisyon tarifesiyle aynı kart düzeni.
 * 24 saat fiyatı kutusu seçilebilir; manuel flaş fiyatı hesaplanıp seçilebilir; seçimler Excel'e yazılır.
 */

require_once __DIR__ . '/../layout.php';
require_once __DIR__ . '/../../lib/flash.php';
require_once __DIR__ . '/../../lib/promo.php';
require_once __DIR__ . '/../../lib/tariff.php';
require_once __DIR__ . '/../../lib/settings.php';
require_once __DIR__ . '/../../lib/cargo.php';
require_once __DIR__ . '/../../lib/xlsx.php';
require_once __DIR__ . '/../../lib/xlsx_write.php';
require_once __DIR__ . '/../../lib/prodphoto.php';
require_once __DIR__ . '/../../lib/how_modal.php';

function flash_product(PDO $db, int $uid, string $barcode): ?array {
    $st = $db->prepare("SELECT cost, cost_vat, desi, kdv, commission_rate FROM products WHERE user_id = ? AND marketplace = 'trendyol' AND barcode = ?");
    $st->execute([$uid, $barcode]);
    $p = $st->fetch(PDO::FETCH_ASSOC);
    return $p ?: null;
}

function flash_row_profit(PDO $db, int $uid, array $row, array $settings, array $rates): ?array {
    $prod = flash_product($db, $uid, (string)$row['barcode']);
    if ($prod === null) return null;
    $price = $row['selected_price'] !== null ? (float)$row['selected_price'] : ($row['price_24h'] !== null ? (float)$row['price_24h'] : null);
    if ($price === null || $price <= 0) return null;
    $rate = $row['commission_rate'] !== null ? (float)$row['commission_rate'] : (float)($prod['commission_rate'] ?? 21.0);
    return promo_profit_at($price, $rate, $prod, $settings, $rates);
}

function app_flash_page(PDO $db): void {
    $uid = app_require_user();
    app_require_feature('promo.tools');
    $base = '/panel/promosyon/flash-urunler';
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
                $name = (string)($file['name'] ?? 'flash');
                $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
                $rows = [];
                if ($ext === 'csv') {
                    $content = (string)file_get_contents((string)$file['tmp_name']);
                    $lines = preg_split('/\r\n|\r|\n/', $content) ?: [];
                    $delim = csv_detect_delimiter($lines);
                    foreach ($lines as $line) {
                        if (trim($line) === '') continue;
                        $rows[] = array_map('trim', str_getcsv($line, $delim, '"', ''));
                    }
                } else {
                    $rows = xlsx_read_rows((string)$file['tmp_name'], 0);
                }
                $parsed = flash_parse_rows($rows);
                $res = flash_import($db, $uid, $parsed, $name);
                if (empty($res['ok'])) {
                    flash_set('bad', (string)($res['error'] ?? 'Dosya okunamadı.'));
                } else {
                    if ($ext !== 'csv' && !empty($res['upload_id'])) {
                        $upDir = covisca_data_dir() . '/uploads';
                        if (!is_dir($upDir)) @mkdir($upDir, 0700, true);
                        $srcPath = $upDir . '/flash-' . (int)$res['upload_id'] . '.xlsx';
                        if (@copy((string)$file['tmp_name'], $srcPath)) {
                            $db->prepare('UPDATE promo_uploads SET source_path = ? WHERE id = ?')
                                ->execute([$srcPath, (int)$res['upload_id']]);
                        }
                    }
                    $msg = $res['rows'] . ' flash ürün yüklendi';
                    if (!empty($parsed['errors'])) $msg .= ' · ' . count($parsed['errors']) . ' satır uyarılı';
                    flash_set('ok', $msg);
                }
            }
            header('Location: ' . $base);
            exit;
        }

        if ($action === 'select24' || $action === 'select_manual' || $action === 'deselect') {
            $st = $db->prepare('SELECT * FROM promo_flash WHERE id = ? AND user_id = ?');
            $st->execute([$fid, $uid]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                if ($action === 'select24') {
                    $db->prepare("UPDATE promo_flash SET selected_price = price_24h, selected_source = '24h' WHERE id = ?")
                        ->execute([$fid]);
                } elseif ($action === 'select_manual') {
                    $p = (float)str_replace(',', '.', (string)($_POST['price'] ?? '0'));
                    if ($p > 0) {
                        $db->prepare("UPDATE promo_flash SET selected_price = ?, selected_source = 'manual' WHERE id = ?")
                            ->execute([$p, $fid]);
                    }
                } else {
                    $db->prepare('UPDATE promo_flash SET selected_price = NULL, selected_source = NULL WHERE id = ?')->execute([$fid]);
                }
            }

            if ($ajax) {
                $st = $db->prepare('SELECT * FROM promo_flash WHERE id = ? AND user_id = ?');
                $st->execute([$fid, $uid]);
                $row = $st->fetch(PDO::FETCH_ASSOC) ?: null;
                $settings = settings_get($db, $uid);
                $rates = cargo_rates_load($db, $uid, 'trendyol');
                $pf = $row ? flash_row_profit($db, $uid, $row, $settings, $rates) : null;
                $total = (int)$db->query("SELECT COUNT(*) FROM promo_flash WHERE user_id = {$uid} AND selected_price IS NOT NULL")->fetchColumn();
                covisca_respond_json([
                    'ok' => true,
                    'fid' => $fid,
                    'source' => $row['selected_source'] ?? null,
                    'selected' => $row !== null && $row['selected_price'] !== null,
                    'price_text' => $row !== null && $row['selected_price'] !== null ? calc_format((float)$row['selected_price']) . ' ₺' : null,
                    'profit_text' => $pf !== null ? calc_format((float)$pf['profit']) . ' ₺' : null,
                    'margin_text' => $pf !== null ? '%' . calc_format((float)$pf['margin']) : null,
                    'total' => $total,
                ]);
            }
            header('Location: ' . $base);
            exit;
        }

        if ($action === 'bulk_threshold') {
            $level = (string)($_POST['level'] ?? '24h');
            if (!in_array($level, ['24h', '3h'], true)) $level = '24h';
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
            $priceCol = $level === '3h' ? 'price_3h' : 'price_24h';
            $st = $db->prepare('SELECT * FROM promo_flash WHERE user_id = ? ORDER BY id');
            $st->execute([$uid]);
            $items = $st->fetchAll(PDO::FETCH_ASSOC);
            $prodSt = $db->prepare("SELECT cost, cost_vat, desi, kdv, commission_rate FROM products WHERE user_id = ? AND marketplace = 'trendyol' AND barcode = ?");
            $db->prepare('UPDATE promo_flash SET selected_price = NULL, selected_source = NULL WHERE user_id = ?')->execute([$uid]);
            $upd = $db->prepare('UPDATE promo_flash SET selected_price = ?, selected_source = ? WHERE id = ?');
            $n = 0;
            foreach ($items as $it) {
                $price = $it[$priceCol] !== null ? (float)$it[$priceCol] : null;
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
                if ($ok) { $upd->execute([$price, $level, (int)$it['id']]); $n++; }
            }
            flash_set('ok', $n . ' ürün ' . ($level === '3h' ? '3 saatlik' : '24 saatlik') . ' fiyatta eşiği karşıladı.');
            header('Location: ' . $base);
            exit;
        }

        if ($action === 'clear') {
            $db->prepare('UPDATE promo_flash SET selected_price = NULL, selected_source = NULL WHERE user_id = ?')->execute([$uid]);
            flash_set('ok', 'Tüm seçimler kaldırıldı.');
            header('Location: ' . $base);
            exit;
        }

        if ($action === 'export') {
            $rows = flash_export_rows($db, $uid);
            if (count($rows) <= 1) {
                flash_set('bad', 'Dışa aktarılacak satır yok.');
                header('Location: ' . $base);
                exit;
            }
            if (!is_dir($exportsDir)) @mkdir($exportsDir, 0700, true);
            $name = 'covisca-flash-' . $uid . '-' . date('YmdHis') . '.xlsx';
            $path = $exportsDir . '/' . $name;

            $act = tariff_active($db, $uid, 'trendyol', 'flash');
            $source = (string)($act['source_path'] ?? '');
            $patched = false;
            if ($source !== '' && is_file($source)) {
                $templateRows = xlsx_read_rows($source, 0);
                // Aynı ürün şablonda birden çok tarih satırında olabilir; covisca tek ürün tutar.
                // Bu yüzden barkod değil, kayıtlı Excel satırı (row_no) ile eşleştiriyoruz.
                $sel = [];
                $st = $db->prepare('SELECT row_no, selected_price, selected_source FROM promo_flash WHERE upload_id = ? AND selected_price IS NOT NULL');
                $st->execute([(int)$act['id']]);
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $sr) {
                    $sel[(int)$sr['row_no']] = ['price' => (float)$sr['selected_price'], 'source' => (string)($sr['selected_source'] ?? '')];
                }
                $updates = [];
                for ($i = 1, $n = count($templateRows); $i < $n; $i++) {
                    $rowNum = $i + 1;
                    if (!isset($sel[$rowNum])) continue;
                    $src = $sel[$rowNum]['source'];
                    // L = flaş türü (Trendyol doğrulaması: 24 Saat / 3 Saat / Senin Belirlediğin Flaş Fiyatı / Hiçbiri)
                    $type = flash_type_label($src);
                    $updates['L' . $rowNum] = ['value' => $type, 'type' => 'inlineStr'];
                    if ($type === 'Senin Belirlediğin Flaş Fiyatı') {
                        $updates['O' . $rowNum] = ['value' => $sel[$rowNum]['price'], 'type' => 'n'];
                    }
                }
                if ($updates) $patched = xlsx_patch_cells($source, $path, $updates);
                else $patched = xlsx_patch_cells($source, $path, []);
            }
            if (!$patched) $patched = xlsx_write($path, $rows, 'Flash Ürünler');
            if (!$patched) {
                flash_set('bad', 'Excel oluşturulamadı.');
            } else {
                covisca_session_start();
                $_SESSION['flash_export'] = $name;
                flash_set('ok', 'Excel oluşturuldu (Trendyol şablonu korunarak yalnız seçili flaş fiyatları işlendi). Dosyayı Trendyol paneline yükleyebilirsin.');
            }
            header('Location: ' . $base);
            exit;
        }
    }

    $active = tariff_active($db, $uid, 'trendyol', 'flash');
    $uploadId = $active ? (int)$active['id'] : 0;

    $q = trim((string)($_GET['q'] ?? ''));
    $cat = trim((string)($_GET['kategori'] ?? ''));
    $page = max(1, (int)($_GET['sayfa'] ?? 1));
    $per = 50;

    $items = [];
    $total = 0;
    $cats = [];
    $selectedCount = 0;
    if ($uploadId > 0) {
        $where = ['upload_id = ?'];
        $args = [$uploadId];
        if ($q !== '') { $where[] = '(barcode LIKE ? OR title LIKE ? OR model_code LIKE ?)'; array_push($args, "%$q%", "%$q%", "%$q%"); }
        if ($cat !== '') { $where[] = 'category = ?'; $args[] = $cat; }
        $whereSql = implode(' AND ', $where);

        $st = $db->prepare("SELECT COUNT(*) FROM promo_flash WHERE $whereSql");
        $st->execute($args);
        $total = (int)$st->fetchColumn();

        $st = $db->prepare("SELECT * FROM promo_flash WHERE $whereSql ORDER BY title, barcode LIMIT $per OFFSET " . (($page - 1) * $per));
        $st->execute($args);
        $items = $st->fetchAll(PDO::FETCH_ASSOC);

        $st = $db->prepare('SELECT DISTINCT category FROM promo_flash WHERE upload_id = ? AND category IS NOT NULL AND category <> "" ORDER BY category');
        $st->execute([$uploadId]);
        $cats = array_column($st->fetchAll(PDO::FETCH_ASSOC), 'category');

        $selectedCount = (int)$db->query("SELECT COUNT(*) FROM promo_flash WHERE user_id = {$uid} AND selected_price IS NOT NULL")->fetchColumn();
    }

    $settings = settings_get($db, $uid);
    $rates = cargo_rates_load($db, $uid, 'trendyol');

    // Manuel flaş fiyatı hesabı (tek satır)
    $mfid = (int)($_GET['fid'] ?? 0);
    $mprice = trim((string)($_GET['fiyat'] ?? ''));
    $manualRow = null;
    $manualResult = null;
    $manualPrice = null;
    if ($mfid > 0 && $mprice !== '' && is_numeric(str_replace(',', '.', $mprice))) {
        $st = $db->prepare('SELECT * FROM promo_flash WHERE id = ? AND user_id = ?');
        $st->execute([$mfid, $uid]);
        $manualRow = $st->fetch(PDO::FETCH_ASSOC) ?: null;
        if ($manualRow) {
            $manualPrice = (float)str_replace(',', '.', $mprice);
            $prod = flash_product($db, $uid, (string)$manualRow['barcode']);
            $rate = $manualRow['commission_rate'] !== null ? (float)$manualRow['commission_rate'] : (float)($prod['commission_rate'] ?? 21.0);
            if ($prod !== null) $manualResult = promo_profit_at($manualPrice, $rate, $prod, $settings, $rates);
        }
    }

    covisca_session_start();
    $exportFile = (string)($_SESSION['flash_export'] ?? '');
    unset($_SESSION['flash_export']);

    $email = app_user_email($db, $uid);
    $baseQuery = ['q' => $q, 'kategori' => $cat];
    app_layout_start('Flash Ürünler', $base, ['email' => $email]);
    app_page_head('Flash Ürünler', $active
        ? view_date((string)$active['period_start'], true) . ' – ' . view_date((string)$active['period_end'], true)
        : '24 saatlik flash fiyat dosyasını yükle');
    flash_render();
    ?>

    <?php if ($exportFile !== ''): ?>
      <div class="alert ok" style="margin-bottom:12px">
        <div>Excel oluşturuldu. Dosyayı <strong>Trendyol paneline yükleyerek</strong> flaş fiyatlarını işleme alabilirsin.</div>
        <a class="btn btn-sm" style="margin-left:auto" href="<?= $base ?>/download?f=<?= view_e(rawurlencode($exportFile)) ?>">Excel Dosyası İndir</a>
      </div>
    <?php endif; ?>

    <div class="card" style="margin-bottom:14px">
      <div class="card-head"><h3>Flash Ürünler Excel Dosyasını Yükle</h3></div>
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
      <div class="card"><div class="empty">
        <h3>Henüz flash dosyası yüklenmedi</h3>
        <p class="small">Dosyayı yükleyince 24 saatlik flash fiyatındaki kârlılık burada görünür.</p>
      </div></div>
      <?php app_layout_end(); return; ?>
    <?php endif; ?>

    <?php if ($manualResult !== null && $manualRow !== null): ?>
      <div class="alert ok" style="margin-bottom:12px;align-items:center">
        <div>
          <strong><?= view_e((string)$manualRow['title']) ?></strong> · flaş fiyatı <?= view_money((float)$manualPrice) ?>
          → komisyon %<?= calc_format((float)$manualResult['rate']) ?>,
          kâr <strong><?= view_money((float)$manualResult['profit']) ?></strong> (<?= view_pct((float)$manualResult['margin']) ?>)
        </div>
        <form method="post" action="<?= $base ?>" style="margin-left:auto" class="flash-select-form">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="select_manual">
          <input type="hidden" name="fid" value="<?= (int)$manualRow['id'] ?>">
          <input type="hidden" name="price" value="<?= view_e((string)$manualPrice) ?>">
          <button class="btn btn-sm" type="submit">Bu fiyatı seç</button>
        </form>
      </div>
    <?php endif; ?>

    <form class="card" method="get" action="<?= $base ?>" style="display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap;margin-bottom:14px">
      <div class="field" style="margin:0;min-width:260px">
        <label for="q">Ürün / barkod / model</label>
        <input class="input" id="q" name="q" value="<?= view_e($q) ?>" placeholder="örn. filetülperde-17">
      </div>
      <div class="field" style="margin:0">
        <label for="kategori">Kategori</label>
        <select class="input" id="kategori" name="kategori">
          <option value="">Tümü</option>
          <?php foreach ($cats as $c): ?><option value="<?= view_e($c) ?>" <?= $cat === $c ? 'selected' : '' ?>><?= view_e($c) ?></option><?php endforeach; ?>
        </select>
      </div>
      <button class="btn" type="submit">Filtrele</button>
      <a class="btn btn-ghost" href="<?= $base ?>">Temizle</a>
    </form>

    <div class="mcard">
      <div class="mtitle">
        <span>Flash Ürünler Kârlılık Analizi</span>
        <div class="mzoom">
          <button type="button" class="mzoom-btn" data-zoom="0.85">A−</button>
          <span class="mzoom-val" id="zoom-label">100%</span>
          <button type="button" class="mzoom-btn" data-zoom="1">A+</button>
        </div>
      </div>
      <div class="mtoolbar">
        <form method="post" action="<?= $base ?>" class="inline" style="display:flex;gap:6px;align-items:center;flex-wrap:wrap">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="bulk_threshold">
          <select class="input input-sm" name="level" style="width:auto">
            <option value="24h">24 Saatlik Fiyat</option>
            <option value="3h">3 Saatlik Fiyat</option>
          </select>
          <select class="input input-sm" name="basis" style="width:auto">
            <option value="margin">Kâr Marjı %</option>
            <option value="ratio">Kâr Oranı %</option>
            <option value="profit">Kâr Tutarı ₺</option>
          </select>
          <input class="input input-sm" name="value" placeholder="Eşik" inputmode="decimal" style="width:82px">
          <button class="mbtn-dark" type="submit">Eşiğe göre seç</button>
        </form>
        <span class="mcount" id="flash-count"><?= $selectedCount ?> ürün seçili</span>
        <div class="mtoolbar-right">
          <form method="post" action="<?= $base ?>" class="inline">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="export">
            <button class="mbtn-outline" type="submit">Seçimlerimi Kaydet ve İndir</button>
          </form>
          <form method="post" action="<?= $base ?>" class="inline">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="clear">
            <button class="mbtn-outline" type="submit" <?= $selectedCount === 0 ? 'disabled' : '' ?>>Tüm Seçimleri Kaldır</button>
          </form>
        </div>
      </div>

      <div class="mtable-wrap">
        <table class="mtable">
          <thead>
            <tr>
              <th>Ürün</th><th class="num">Stok</th><th class="num">Mevcut Fiyat</th>
              <th class="c-band">24 Saat Fiyatı</th>
              <th class="c-manual">Manuel Flaş Fiyatı</th>
            </tr>
          </thead>
          <tbody>
            <?php if (!$items): ?><tr><td colspan="5" style="padding:26px;text-align:center;color:var(--muted)">Kayıt yok.</td></tr><?php endif; ?>
            <?php $imgMap = products_image_map($db, $uid, 'trendyol', array_column($items, 'barcode')); ?>
            <?php foreach ($items as $it):
                $prod = flash_product($db, $uid, (string)$it['barcode']);
                $rate = $it['commission_rate'] !== null ? (float)$it['commission_rate'] : (float)($prod['commission_rate'] ?? 21.0);
                $lv24 = ($prod !== null && $it['price_24h'] !== null)
                    ? promo_profit_at((float)$it['price_24h'], $rate, $prod, $settings, $rates) : null;
                $is24 = ($it['selected_source'] ?? '') === '24h';
                $isManual = ($it['selected_source'] ?? '') === 'manual';
                $manualHere = ($manualRow !== null && (int)$manualRow['id'] === (int)$it['id']) ? $manualResult : null;
            ?>
              <tr class="mrow" id="f-<?= (int)$it['id'] ?>">
                <td style="min-width:260px">
                  <div class="pcell"><?= prod_img($imgMap[(string)$it['barcode']] ?? '', mb_substr((string)$it['title'], 0, 1)) ?><div>
                  <div class="mprod-title"><?= view_e((string)$it['title']) ?></div>
                  <div class="mprod-meta mono"><?= view_e((string)$it['barcode']) ?></div>
                  <div class="mprod-meta"><?= view_e((string)$it['category']) ?></div>
                  </div></div>
                  <?php if ($prod === null || (float)$prod['cost'] <= 0): ?>
                    <span class="badge warn" style="margin-top:4px">maliyet yok</span>
                  <?php endif; ?>
                  <?php if ($it['selected_price'] !== null): ?>
                    <span class="badge ok" style="margin-top:4px">seçili: <?= view_money((float)$it['selected_price']) ?></span>
                  <?php endif; ?>
                </td>
                <td class="num"><?= $it['stock'] !== null ? number_format((float)$it['stock'], 0, ',', '.') : '—' ?></td>
                <td class="num"><?= $it['current_price'] !== null ? view_money((float)$it['current_price']) : '—' ?></td>

                <td class="c-band<?= $is24 ? ' is-sel' : '' ?>" data-box="24h">
                  <div class="band">
                    <div class="band-range">24 saatlik flash fiyatı</div>
                    <div class="band-price"><?= $it['price_24h'] !== null ? view_money((float)$it['price_24h']) : '—' ?></div>
                    <div class="band-row"><span class="band-label">Komisyon</span><span class="band-rate">%<?= calc_format($rate) ?></span></div>
                    <?php if ($lv24 !== null): ?>
                      <div class="mprofit<?= $lv24['profit'] < 0 ? ' neg' : '' ?>"><?= view_money($lv24['profit']) ?> Kâr (<?= view_pct($lv24['margin']) ?>)</div> <?= how_button(['price' => (float)$it['price_24h'], 'cost' => (float)$prod['cost'], 'cargo' => max(0.0, (float)$it['price_24h'] - (float)$prod['cost'] - (float)$it['price_24h'] * $rate / 100 - (float)$lv24['profit']), 'kom' => (float)$it['price_24h'] * $rate / 100, 'kar' => (float)$lv24['profit'], 'title' => (string)$it['title'], 'size' => (string)$it['barcode'], 'foto' => (string)($imgMap[(string)$it['barcode']] ?? ''), 'lab' => 'Flash net kârı']) ?>
                    <?php else: ?>
                      <div class="mprofit" style="background:#F3EFED;color:#8D7F7C">maliyet yok</div>
                    <?php endif; ?>
                    <form method="post" action="<?= $base ?>" class="mband-form flash-select-form">
                      <?= csrf_field() ?>
                      <input type="hidden" name="action" value="<?= $is24 ? 'deselect' : 'select24' ?>">
                      <input type="hidden" name="fid" value="<?= (int)$it['id'] ?>">
                      <button class="mselect-btn<?= $is24 ? ' is-on' : '' ?>" type="submit">
                        <span class="mtick"><?= $is24 ? '✓' : '○' ?></span>
                        <span><?= $is24 ? 'Seçimi Kaldır' : 'Bu Fiyatı Seç' ?></span>
                      </button>
                    </form>
                  </div>
                </td>

                <td class="c-manual<?= $isManual ? ' is-sel' : '' ?>" data-box="manual">
                  <form method="get" action="<?= $base ?>" style="display:flex;gap:6px">
                    <input type="hidden" name="fid" value="<?= (int)$it['id'] ?>">
                    <input class="input input-sm" name="fiyat" placeholder="Flaş fiyatı" inputmode="decimal" style="width:100px">
                    <button class="btn btn-sm" type="submit">Hesapla</button>
                  </form>
                  <?php if ($manualHere !== null): ?>
                    <div class="mprofit<?= $manualHere['profit'] < 0 ? ' neg' : '' ?>" style="margin-top:6px">
                      <?= view_money($manualHere['profit']) ?> Kâr (<?= view_pct($manualHere['margin']) ?>)
                    </div>
                    <form method="post" action="<?= $base ?>" class="flash-select-form" style="margin-top:6px">
                      <?= csrf_field() ?>
                      <input type="hidden" name="action" value="select_manual">
                      <input type="hidden" name="fid" value="<?= (int)$it['id'] ?>">
                      <input type="hidden" name="price" value="<?= view_e((string)$manualPrice) ?>">
                      <button class="mselect-btn" type="submit"><span class="mtick">○</span><span>Bu Fiyatı Seç</span></button>
                    </form>
                  <?php endif; ?>
                  <?php if ($isManual): ?>
                    <div class="mmanual-sel">Manuel seçili · <?= view_money((float)$it['selected_price']) ?></div>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>

      <?php if ($total > $per): ?>
        <div style="display:flex;gap:6px;justify-content:center;padding:14px">
          <?php $pages = (int)ceil($total / $per); for ($i = 1; $i <= min($pages, 12); $i++): ?>
            <a class="tab<?= $i === $page ? ' is-active' : '' ?>" href="<?= view_e(view_url($base, ['sayfa' => $i] + $baseQuery)) ?>"><?= $i ?></a>
          <?php endfor; ?>
        </div>
      <?php endif; ?>
    </div>

    <script>
      (function () {
        var table = document.querySelector('.mtable');
        var label = document.getElementById('zoom-label');
        document.querySelectorAll('[data-zoom]').forEach(function (b) {
          b.addEventListener('click', function () {
            var z = parseFloat(b.getAttribute('data-zoom'));
            if (table) table.style.fontSize = (z * 100) + '%';
            if (label) label.textContent = Math.round(z * 100) + '%';
          });
        });

        document.querySelectorAll('form.flash-select-form').forEach(function (f) {
          f.addEventListener('submit', function (ev) {
            ev.preventDefault();
            var btn = f.querySelector('button[type=submit]');
            var fd = new FormData(f);
            fd.append('ajax', '1');
            fetch(f.getAttribute('action'), { method: 'POST', body: fd, credentials: 'same-origin' })
              .then(function (r) { return r.json(); })
              .then(function (d) {
                if (!d || !d.ok) return;
                var row = document.getElementById('f-' + d.fid);
                if (!row) return;
                row.querySelectorAll('[data-box]').forEach(function (cell) {
                  cell.classList.remove('is-sel');
                  var b = cell.querySelector('.mselect-btn');
                  if (b) { b.classList.remove('is-on'); var t = b.querySelector('.mtick'); if (t) t.textContent = '○'; var s = b.querySelectorAll('span'); if (s[1]) s[1].textContent = 'Bu Fiyatı Seç'; }
                });
                if (d.selected && d.source) {
                  var cell = row.querySelector('[data-box="' + d.source + '"]');
                  if (cell) {
                    cell.classList.add('is-sel');
                    var b = cell.querySelector('.mselect-btn');
                    if (b) { b.classList.add('is-on'); var t = b.querySelector('.mtick'); if (t) t.textContent = '✓'; var s = b.querySelectorAll('span'); if (s[1]) s[1].textContent = 'Seçimi Kaldır'; }
                  }
                }
                // rozet
                var badge = row.querySelector('.badge.ok');
                if (d.selected && d.price_text) {
                  if (!badge) { badge = document.createElement('span'); badge.className = 'badge ok'; badge.style.marginTop = '4px'; row.querySelector('.mprod-title').parentElement.appendChild(badge); }
                  badge.textContent = 'seçili: ' + d.price_text;
                } else if (badge) { badge.remove(); }
                var cnt = document.getElementById('flash-count');
                if (cnt) cnt.textContent = d.total + ' ürün seçili';
              })
              .catch(function () {});
          });
        });
      })();
    </script>
    <?php
    echo how_modal_html();
    echo how_modal_js();
    app_layout_end();
}

/** Oluşturulan flash Excel'ini indirir. */
function app_flash_download(PDO $db): void {
    $uid = app_require_user();
    app_require_feature('export.excel');
    covisca_session_start();
    $name = (string)($_GET['f'] ?? '');
    if ($name === '' || !preg_match('/^covisca-flash-' . $uid . '-\d{14}\.xlsx$/', $name)) {
        http_response_code(404);
        exit;
    }
    $path = covisca_data_dir() . '/exports/' . $name;
    if (!is_file($path)) {
        http_response_code(404);
        exit;
    }
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $name . '"');
    header('Content-Length: ' . filesize($path));
    readfile($path);
    exit;
}
