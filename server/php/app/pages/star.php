<?php
declare(strict_types=1);

/*
 * covisca — Avantajlı Ürün Etiketi (1/2/3 yıldız).
 * Yapı ÜRÜN KOMİSYON TARİFESİ ekranıyla birebir aynıdır (promo_tariff.php modeli):
 *   ürün kartı + "⌄ N" ile açılan varyant satırları + her varyantın kendi fiyat kutusu
 *   + ürün bazlı "Tüm Varyantlarını Seç" + varyant bazlı "Bu Varyantı Seç"
 *   + toplu seçim + manuel fiyat girişi + "Nasıl hesapladık?" modalı.
 */

require_once __DIR__ . '/../layout.php';
require_once __DIR__ . '/../../lib/star.php';
require_once __DIR__ . '/../../lib/promo.php';
require_once __DIR__ . '/../../lib/tariff.php';
require_once __DIR__ . '/../../lib/settings.php';
require_once __DIR__ . '/../../lib/cargo.php';
require_once __DIR__ . '/../../lib/xlsx.php';
require_once __DIR__ . '/../../lib/xlsx_write.php';
require_once __DIR__ . '/promo_tariff.php'; // promo_how_button + ortak sınıflar

/** Yıldız bandının kârı (s{b}_high fiyatı üzerinden). promo_band ile aynı döner yapı. */
function star_band(PDO $db, int $uid, array $it, int $b, ?array $product, array $settings, array $cargoRates): ?array {
    $price = $it['s' . $b . '_high'] !== null ? (float)$it['s' . $b . '_high'] : null;
    if ($price === null || $product === null) return null;
    $hit = tariff_lookup($db, $uid, 'trendyol', (string)$it['barcode'], $price);
    $rate = $hit !== null ? (float)$hit['rate'] : (float)($product['commission_rate'] ?? 0);
    if ($rate <= 0) return null;
    $r = promo_profit_at($price, $rate, $product, $settings, $cargoRates);
    if ($r === null) return null;
    $low = $it['s' . $b . '_low'] ?? null;
    $r['range'] = ($b === 1 && $low !== null)
        ? view_money((float)$low) . ' – ' . view_money($price)
        : view_money($price) . ' ve altı';
    return $r;
}

function app_star_page(PDO $db): void {
    $uid = app_require_user();
    app_require_feature('promo.tools');
    $base = '/panel/promosyon/avantajli-urun-etiketi';
    $exportsDir = covisca_data_dir() . '/exports';

    // İşlem sonrası aynı filtre + aynı ürün satırına dön (tarife ile aynı)
    $backTo = static function (array $extra = []) use ($base): string {
        $q = array_filter(array_merge([
            'q' => (string)($_POST['q'] ?? ''), 'qb' => (string)($_POST['qb'] ?? ''),
            'kategori' => (string)($_POST['kategori'] ?? ''), 'marka' => (string)($_POST['marka'] ?? ''),
            'stok_min' => (string)($_POST['stok_min'] ?? ''), 'stok_max' => (string)($_POST['stok_max'] ?? ''),
            'kolon' => (string)($_POST['kolon'] ?? ''), 'sayfa' => (string)($_POST['sayfa'] ?? ''),
            'p' => (string)($_POST['p'] ?? ''),
        ], $extra), static fn($v) => $v !== '');
        return $base . ($q ? '?' . http_build_query($q) : '');
    };

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        if (!csrf_valid($_POST['_csrf'] ?? null)) {
            flash_set('bad', 'Oturum doğrulaması başarısız.');
            header('Location: ' . $base);
            exit;
        }
        $action = (string)($_POST['action'] ?? '');
        $ajax = !empty($_POST['ajax']);
        $title = (string)($_POST['title'] ?? '');
        $model = (string)($_POST['model'] ?? '');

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
            // Ürün bazlı seçim: TÜM varyantlara uygulanır (tarife "Tüm Varyantlarını Seç").
            if ($title !== '' || $model !== '') {
                if ($action === 'deselect') {
                    $db->prepare('UPDATE promo_star SET selected_band = NULL, selected_price = NULL
                                  WHERE user_id = ? AND title = ? AND model_code = ?')
                        ->execute([$uid, $title, $model]);
                } else {
                    $band = (int)($_POST['band'] ?? -1);
                    if ($band >= 1 && $band <= 3) {
                        $col = 's' . $band . '_high';
                        $db->prepare("UPDATE promo_star SET selected_band = {$band}, selected_price = {$col}
                                      WHERE user_id = ? AND title = ? AND model_code = ?")
                            ->execute([$uid, $title, $model]);
                    } elseif ($band === 0) {
                        $price = isset($_POST['price']) && $_POST['price'] !== '' ? (float)str_replace(',', '.', (string)$_POST['price']) : 0.0;
                        if ($price > 0) {
                            $db->prepare('UPDATE promo_star SET selected_band = 0, selected_price = ?
                                          WHERE user_id = ? AND title = ? AND model_code = ?')
                                ->execute([$price, $uid, $title, $model]);
                        }
                    }
                }
            }
            if ($ajax) {
                covisca_respond_json([
                    'ok' => true,
                    'kind' => 'product',
                    'pid' => (string)($_POST['p'] ?? ''),
                    'selected' => $action !== 'deselect',
                    'product' => star_product_state($db, $uid, $title, $model),
                    'total' => (int)$db->query("SELECT COUNT(*) FROM promo_star WHERE user_id = {$uid} AND selected_price IS NOT NULL")->fetchColumn(),
                ]);
            }
            header('Location: ' . $backTo());
            exit;
        }

        if ($action === 'select_variant') {
            // Tek varyant seçimi: barcode bazlı (tarife "Bu Varyantı Seç").
            $barcode = (string)($_POST['barcode'] ?? '');
            $band = (int)($_POST['band'] ?? -1);
            $row = null;
            if ($barcode !== '') {
                if ($band >= 1 && $band <= 3) {
                    $col = 's' . $band . '_high';
                    $db->prepare("UPDATE promo_star SET selected_band = {$band}, selected_price = {$col}
                                  WHERE user_id = ? AND barcode = ?")
                        ->execute([$uid, $barcode]);
                } else {
                    $db->prepare('UPDATE promo_star SET selected_band = NULL, selected_price = NULL
                                  WHERE user_id = ? AND barcode = ?')
                        ->execute([$uid, $barcode]);
                }
                $st = $db->prepare('SELECT title, model_code, selected_band, selected_price FROM promo_star WHERE user_id = ? AND barcode = ? LIMIT 1');
                $st->execute([$uid, $barcode]);
                $row = $st->fetch(PDO::FETCH_ASSOC) ?: null;
            }
            if ($ajax) {
                $state = $row
                    ? star_product_state($db, $uid, (string)$row['title'], (string)$row['model_code'])
                    : ['mixed' => false, 'bands' => 0, 'selected' => 0, 'total' => 0, 'label' => null];
                covisca_respond_json([
                    'ok' => true,
                    'kind' => 'variant',
                    'pid' => (string)($_POST['p'] ?? ''),
                    'selected' => $row !== null && $row['selected_price'] !== null,
                    'band' => $row !== null && $row['selected_band'] !== null ? (int)$row['selected_band'] : null,
                    'price_text' => $row !== null && $row['selected_price'] !== null ? calc_format((float)$row['selected_price']) . ' ₺' : null,
                    'product' => $state,
                    'total' => (int)$db->query("SELECT COUNT(*) FROM promo_star WHERE user_id = {$uid} AND selected_price IS NOT NULL")->fetchColumn(),
                ]);
            }
            header('Location: ' . $backTo());
            exit;
        }

        if ($action === 'bulk') {
            // Toplu seçim: işaretli ürünlerin TÜM varyantlarına bant uygular (tarife ile aynı).
            $band = (int)($_POST['band'] ?? 0);
            $barcodes = array_map('strval', (array)($_POST['barcodes'] ?? []));
            if ($band >= 1 && $band <= 3 && $barcodes) {
                $find = $db->prepare('SELECT title, model_code FROM promo_star WHERE user_id = ? AND barcode = ? LIMIT 1');
                $upd = $db->prepare("UPDATE promo_star SET selected_band = {$band}, selected_price = s{$band}_high
                                     WHERE user_id = ? AND title = ? AND model_code = ?");
                $seen = [];
                $n = 0;
                foreach ($barcodes as $bc) {
                    $bc = trim($bc);
                    if ($bc === '') continue;
                    $find->execute([$uid, $bc]);
                    $r = $find->fetch(PDO::FETCH_ASSOC);
                    if (!$r) continue;
                    $key = $r['title'] . '|' . $r['model_code'];
                    if (isset($seen[$key])) continue;
                    $seen[$key] = true;
                    $upd->execute([$uid, (string)$r['title'], (string)$r['model_code']]);
                    $n++;
                }
                flash_set('ok', $n . ' ürün ' . $band . '. banda atandı.');
            } else {
                flash_set('warn', 'Toplu seçim için ürün ve bant seçin.');
            }
            header('Location: ' . $backTo());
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
    $qb = trim((string)($_GET['qb'] ?? ''));
    $cat = trim((string)($_GET['kategori'] ?? ''));
    $brand = trim((string)($_GET['marka'] ?? ''));
    $stockMin = trim((string)($_GET['stok_min'] ?? ''));
    $stockMax = trim((string)($_GET['stok_max'] ?? ''));
    $kolon = (int)($_GET['kolon'] ?? 0);
    if ($kolon < 0 || $kolon > 3) $kolon = 0;
    $page = max(1, (int)($_GET['sayfa'] ?? 1));
    $per = 50;

    $groups = [];
    $allItems = [];
    $cats = [];
    $brands = [];
    $selectedCount = 0;

    if ($uploadId > 0) {
        $where = ['upload_id = ?'];
        $args = [$uploadId];
        if ($q !== '') { $where[] = 'title LIKE ?'; $args[] = '%' . $q . '%'; }
        if ($qb !== '') { $where[] = '(barcode LIKE ? OR model_code LIKE ?)'; array_push($args, '%' . $qb . '%', '%' . $qb . '%'); }
        if ($cat !== '') { $where[] = 'category = ?'; $args[] = $cat; }
        if ($brand !== '') { $where[] = 'brand = ?'; $args[] = $brand; }
        if ($stockMin !== '' && is_numeric($stockMin)) { $where[] = 'stock >= ?'; $args[] = (float)$stockMin; }
        if ($stockMax !== '' && is_numeric($stockMax)) { $where[] = 'stock <= ?'; $args[] = (float)$stockMax; }

        $st = $db->prepare('SELECT * FROM promo_star WHERE ' . implode(' AND ', $where) . ' ORDER BY title, model_code, COALESCE(shown_price, 1000000000), barcode');
        $st->execute($args);
        $allItems = $st->fetchAll(PDO::FETCH_ASSOC);

        foreach ($allItems as $it) {
            $key = (string)$it['title'] . '|' . (string)$it['model_code'];
            if (!isset($groups[$key])) {
                $groups[$key] = [
                    'key' => $key, 'pid' => md5($key),
                    'title' => (string)$it['title'], 'model_code' => (string)$it['model_code'],
                    'category' => (string)$it['category'], 'brand' => (string)$it['brand'],
                    'stock' => 0.0, 'variants' => 0, 'rep' => $it,
                    'selected_band' => $it['selected_band'], 'selected_price' => $it['selected_price'],
                    'price_min' => null, 'price_max' => null,
                ];
            }
            $groups[$key]['stock'] += (float)($it['stock'] ?? 0);
            $groups[$key]['variants']++;

            $cur = (float)($it['shown_price'] ?? 0);
            if ($cur > 0 && ($groups[$key]['price_min'] === null || $cur < $groups[$key]['price_min'])) {
                $groups[$key]['price_min'] = $cur;
            }
            if ($cur > 0 && ($groups[$key]['price_max'] === null || $cur > $groups[$key]['price_max'])) {
                $groups[$key]['price_max'] = $cur;
            }
        }

        // Ürün kapak fotoğrafları (Trendyol CDN): sayfadaki grup temsilcileri products.image_url'den barkodla eşlenir
        $repBarcodes = [];
        foreach ($groups as $gImg) {
            $bc = trim((string)($gImg['rep']['barcode'] ?? ''));
            if ($bc !== '') $repBarcodes[] = $bc;
        }
        if ($repBarcodes !== []) {
            $inImg = implode(',', array_fill(0, count($repBarcodes), '?'));
            $imSt = $db->prepare("SELECT barcode, image_url FROM products WHERE user_id = ? AND marketplace = ? AND barcode IN ($inImg)");
            $imSt->execute(array_merge([$uid, 'trendyol'], $repBarcodes));
            $imgMap = [];
            foreach ($imSt->fetchAll(PDO::FETCH_ASSOC) as $rImg) {
                if (!empty($rImg['image_url'])) $imgMap[(string)$rImg['barcode']] = (string)$rImg['image_url'];
            }
            foreach ($groups as $kImg => $gImg) {
                $bc = trim((string)($gImg['rep']['barcode'] ?? ''));
                $groups[$kImg]['image'] = $imgMap[$bc] ?? '';
            }
        }

        $cats = $db->prepare('SELECT DISTINCT category FROM promo_star WHERE upload_id = ? AND category IS NOT NULL AND category <> "" ORDER BY category');
        $cats->execute([$uploadId]);
        $cats = array_column($cats->fetchAll(PDO::FETCH_ASSOC), 'category');
        $brands = $db->prepare('SELECT DISTINCT brand FROM promo_star WHERE upload_id = ? AND brand IS NOT NULL AND brand <> "" ORDER BY brand');
        $brands->execute([$uploadId]);
        $brands = array_column($brands->fetchAll(PDO::FETCH_ASSOC), 'brand');

        $selectedCount = (int)$db->query("SELECT COUNT(*) FROM promo_star WHERE upload_id = {$uploadId} AND selected_price IS NOT NULL")->fetchColumn();
    }

    $groups = array_values($groups);
    usort($groups, static fn($a, $b) => strcmp($a['title'], $b['title']));
    $totalGroups = count($groups);
    $pages = max(1, (int)ceil($totalGroups / $per));
    $pageGroups = array_slice($groups, ($page - 1) * $per, $per);

    // Varyantlar varsayılan KAPALI gelir; "⌄ N" ile tek grup açılır (tarife ile aynı).
    $expandPid = preg_match('/^[a-f0-9]{32}$/', (string)($_GET['varyant'] ?? '')) ? (string)$_GET['varyant'] : '';
    $vpageReq = max(1, (int)($_GET['vsayfa'] ?? 1));
    $vper = 100;

    $variantsByKey = [];
    foreach ($allItems as $it) {
        $variantsByKey[(string)$it['title'] . '|' . (string)$it['model_code']][] = $it;
    }

    $products = [];
    if ($pageGroups) {
        $barcodes = array_map(static fn($g) => (string)$g['rep']['barcode'], $pageGroups);
        $in = implode(',', array_fill(0, count($barcodes), '?'));
        $st = $db->prepare("SELECT barcode, cost, cost_vat, desi, kdv, commission_rate FROM products WHERE user_id = ? AND marketplace = 'trendyol' AND barcode IN ($in)");
        $st->execute(array_merge([$uid], $barcodes));
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $p) $products[(string)$p['barcode']] = $p;
    }

    // Varyant satırlarında da kâr gösterileceği için yalnız AÇILAN grubun varyant ürünleri yüklenir.
    $variantProducts = [];
    if ($expandPid !== '' && $pageGroups) {
        $vb = [];
        foreach ($pageGroups as $g) {
            if ($g['pid'] !== $expandPid) continue;
            foreach ($variantsByKey[$g['key']] ?? [] as $it) $vb[] = (string)$it['barcode'];
        }
        foreach (array_chunk(array_values(array_unique($vb)), 400) as $chunk) {
            if (!$chunk) continue;
            $in = implode(',', array_fill(0, count($chunk), '?'));
            $st = $db->prepare("SELECT barcode, cost, cost_vat, desi, kdv, commission_rate FROM products WHERE user_id = ? AND marketplace = 'trendyol' AND barcode IN ($in)");
            $st->execute(array_merge([$uid], $chunk));
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $p) $variantProducts[(string)$p['barcode']] = $p;
        }
    }

    $settings = settings_get($db, $uid);
    $cargoRates = cargo_rates_load($db, $uid, 'trendyol');

    // Manuel fiyat hesabı (tarife ile aynı akış)
    $manualPid = (string)($_GET['pid'] ?? '');
    $manualPrice = trim((string)($_GET['fiyat'] ?? ''));
    $manualResult = null;
    $manualGroup = null;
    if ($manualPid !== '' && $manualPrice !== '' && is_numeric(str_replace(',', '.', $manualPrice))) {
        foreach ($groups as $g) {
            if ($g['pid'] === $manualPid) { $manualGroup = $g; break; }
        }
        if ($manualGroup !== null) {
            $price = (float)str_replace(',', '.', $manualPrice);
            $rate = null;
            $hitBarcode = (string)$manualGroup['rep']['barcode'];
            foreach ($variantsByKey[$manualGroup['key']] ?? [$manualGroup['rep']] as $v) {
                $h = tariff_lookup($db, $uid, 'trendyol', (string)$v['barcode'], $price);
                if ($h !== null) { $rate = (float)$h['rate']; $hitBarcode = (string)$v['barcode']; break; }
            }
            $prod = $products[$hitBarcode] ?? null;
            if ($prod === null) {
                $st = $db->prepare("SELECT barcode, cost, cost_vat, desi, kdv, commission_rate FROM products WHERE user_id = ? AND marketplace = 'trendyol' AND barcode = ?");
                $st->execute([$uid, $hitBarcode]);
                $prod = $st->fetch(PDO::FETCH_ASSOC) ?: null;
            }
            if ($rate !== null && $prod !== null) {
                $manualResult = promo_profit_at($price, $rate, $prod, $settings, $cargoRates);
            }
        }
    }

    covisca_session_start();
    $exportFile = (string)($_SESSION['star_export'] ?? '');
    unset($_SESSION['star_export']);
    $email = app_user_email($db, $uid);
    $baseQuery = ['q' => $q, 'qb' => $qb, 'kategori' => $cat, 'marka' => $brand, 'stok_min' => $stockMin, 'stok_max' => $stockMax, 'kolon' => $kolon > 0 ? (string)$kolon : ''];
    $filterFields = ['q' => $q, 'qb' => $qb, 'kategori' => $cat, 'marka' => $brand, 'stok_min' => $stockMin, 'stok_max' => $stockMax, 'sayfa' => (string)$page, 'kolon' => $kolon > 0 ? (string)$kolon : ''];

    app_layout_start('Avantajlı Ürün Etiketi', $base, ['email' => $email]);
    app_page_head('Avantajlı Ürün Etiketi', $active
        ? $totalGroups . ' ürün · ' . count($allItems) . ' varyant'
        : 'Avantajlı etiket dosyasını yükle');
    flash_render();
    ?>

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
      </form>
    </div>

    <?php if (!$active): ?>
      <div class="card"><div class="empty"><h3>Etiket dosyası yüklenmedi</h3></div></div>
      <?php app_layout_end(); return; ?>
    <?php endif; ?>

    <?php if ($manualResult !== null && $manualGroup !== null): ?>
      <div class="alert ok" style="align-items:center">
        <div>
          <strong><?= view_e($manualGroup['title']) ?></strong> · manuel fiyat <?= view_money($manualResult['price']) ?>
          → komisyon %<?= calc_format($manualResult['rate']) ?>,
          kâr <strong><?= view_money($manualResult['profit']) ?></strong> (<?= view_pct($manualResult['margin']) ?>)
        </div>
        <form method="post" action="<?= $base ?>" style="margin-left:auto">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="select">
          <input type="hidden" name="title" value="<?= view_e($manualGroup['title']) ?>">
          <input type="hidden" name="model" value="<?= view_e($manualGroup['model_code']) ?>">
          <input type="hidden" name="band" value="0">
          <input type="hidden" name="price" value="<?= view_e((string)$manualResult['price']) ?>">
          <?php foreach ($filterFields as $k => $v): ?><input type="hidden" name="<?= view_e((string)$k) ?>" value="<?= view_e((string)$v) ?>"><?php endforeach; ?>
          <button class="btn btn-sm" type="submit">Bu fiyatı seç</button>
        </form>
      </div>
    <?php endif; ?>

    <div class="mcard">
      <div class="mtitle">
        <span>Avantajlı Ürün Etiketi Kârlılık Analizi</span>
        <div class="mzoom">
          <button type="button" class="mzoom-btn" data-zoom="0.85" title="Küçült">A−</button>
          <span class="mzoom-val" id="zoom-label">100%</span>
          <button type="button" class="mzoom-btn" data-zoom="1" title="Büyüt">A+</button>
          <button type="button" class="mzoom-btn" data-zoom="1.15" title="Genişlet">⛶</button>
        </div>
      </div>

      <div class="mtoolbar">
        <form id="bulk-form" method="post" action="<?= $base ?>">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="bulk">
          <?php foreach ($filterFields as $k => $v): ?><input type="hidden" name="<?= view_e((string)$k) ?>" value="<?= view_e((string)$v) ?>"><?php endforeach; ?>
        </form>
        <div class="mtoplu-wrap">
          <label class="mtoplu"><input type="checkbox" id="bulk-toggle"> Toplu Seçim</label>
          <select class="mselect" name="band" form="bulk-form">
            <option value="0">Kolon Seçimi</option>
            <?php for ($b = 1; $b <= 3; $b++): ?><option value="<?= $b ?>"><?= $b ?>. Yıldız</option><?php endfor; ?>
          </select>
          <select class="mselect" id="bulk-mode">
            <option value="margin">Kâr Oranı %</option>
            <option value="profit">Kâr Tutarı ₺</option>
          </select>
          <input class="minput" id="bulk-min" placeholder="Min" inputmode="decimal" style="width:78px">
          <button class="mbtn-outline" type="button" id="bulk-threshold">Eşiğe göre işaretle</button>
          <button class="mbtn-dark" type="submit" form="bulk-form">Seçilenlere Uygula</button>
        </div>
        <div class="mtoolbar-right">
          <span class="mcount"><?= $selectedCount ?> varyant seçili</span>
          <form method="post" action="<?= $base ?>" class="inline">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="export">
            <?php foreach ($filterFields as $k => $v): ?><input type="hidden" name="<?= view_e((string)$k) ?>" value="<?= view_e((string)$v) ?>"><?php endforeach; ?>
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
              <th class="c-var">Varyantlar</th>
              <th class="c-prod">Ürün</th>
              <th class="c-stock">Stok</th>
              <th class="c-price">Güncel Fiyat (₺)</th>
              <?php for ($b = 1; $b <= 3; $b++): if ($kolon > 0 && $b !== $kolon) continue; ?>
                <th class="c-band"><?= $b ?>. Yıldız Üst Fiyat <span class="msort">⇅</span></th>
              <?php endfor; ?>
              <th class="c-manual">Manuel Fiyat Girişi</th>
            </tr>
          </thead>
          <tbody>
            <?php if (!$pageGroups): ?>
              <tr><td colspan="8" style="padding:30px;text-align:center;color:var(--muted)">Kayıt yok.</td></tr>
            <?php endif; ?>
            <?php foreach ($pageGroups as $g):
                $rep = $g['rep'];
                $prod = $products[(string)$rep['barcode']] ?? null;
                $bands = [];
                for ($b = 1; $b <= 3; $b++) $bands[$b] = star_band($db, $uid, $rep, $b, $prod, $settings, $cargoRates);
                $pstate = star_product_state($db, $uid, $g['title'], $g['model_code']);
                $mixed = $pstate['mixed'];
                $selBand = (!$mixed && $pstate['bands'] === 1 && $g['rep']['selected_band'] !== null)
                    ? (int)$g['rep']['selected_band'] : null;
            ?>
              <tr class="mrow" id="p-<?= view_e($g['pid']) ?>"
                  data-b1-profit="<?= $bands[1] !== null ? view_e((string)$bands[1]['profit']) : '' ?>"
                  data-b1-margin="<?= $bands[1] !== null ? view_e((string)$bands[1]['margin']) : '' ?>"
                  data-b2-profit="<?= $bands[2] !== null ? view_e((string)$bands[2]['profit']) : '' ?>"
                  data-b2-margin="<?= $bands[2] !== null ? view_e((string)$bands[2]['margin']) : '' ?>"
                  data-b3-profit="<?= $bands[3] !== null ? view_e((string)$bands[3]['profit']) : '' ?>"
                  data-b3-margin="<?= $bands[3] !== null ? view_e((string)$bands[3]['margin']) : '' ?>">
                <td class="c-var">
                  <input type="checkbox" class="mrow-check" form="bulk-form" name="barcodes[]" value="<?= view_e((string)$rep['barcode']) ?>" hidden>
                  <a class="mpill" href="<?= view_e(view_url($base, ['sayfa' => (string)$page, 'varyant' => $g['pid'], 'vsayfa' => 1] + $baseQuery) . '#p-' . $g['pid']) ?>">⌄ <?= (int)$g['variants'] ?></a>
                  <?php if ($expandPid === $g['pid']): ?>
                    <a class="mpill-label" style="text-decoration:none" href="<?= view_e(view_url($base, ['sayfa' => (string)$page] + $baseQuery) . '#p-' . $g['pid']) ?>">Kapat</a>
                  <?php else: ?>
                    <div class="mpill-label">Varyantları Düzenle</div>
                  <?php endif; ?>
                </td>
                <td class="c-prod">
                  <?php if (!empty($g['image'])): ?>
                    <div class="mprod-img has-photo"><img src="<?= view_e($g['image']) ?>" alt="" loading="lazy" onerror="this.parentElement.classList.remove('has-photo'); this.remove()"></div>
                  <?php else: ?>
                    <div class="mprod-img"><?= view_e(mb_substr($g['brand'] !== '' ? $g['brand'] : $g['title'], 0, 1)) ?></div>
                  <?php endif; ?>
                  <div class="mprod-body">
                    <div class="mprod-title"><?= view_e($g['title']) ?></div>
                    <div class="mprod-meta">Kategori : <?= view_e($g['category']) ?></div>
                    <div class="mprod-meta">Model Kodu : <?= view_e($g['model_code']) ?></div>
                    <?php if ($prod === null || $prod['cost'] === null || (float)$prod['cost'] <= 0): ?>
                      <span class="badge warn" style="margin-top:4px">maliyet yok</span>
                    <?php endif; ?>
                    <span class="m-selbadge">
                      <?php if ($pstate['label'] !== null): ?>
                        <span class="badge <?= ($pstate['mixed'] || $pstate['selected'] < $pstate['total']) ? 'warn' : 'ok' ?>" style="margin-top:4px"><?= view_e($pstate['label']) ?></span>
                      <?php endif; ?>
                    </span>
                  </div>
                </td>
                <td class="c-stock"><?= number_format($g['stock'], 0, ',', '.') ?></td>
                <td class="c-price">
                  <?= $g['price_min'] !== null ? view_money((float)$g['price_min']) : '—' ?>
                  – <?= $g['price_max'] !== null ? view_money((float)$g['price_max']) : '—' ?>
                </td>

                <?php for ($b = 1; $b <= 3; $b++): if ($kolon > 0 && $b !== $kolon) continue; $lv = $bands[$b]; $isSel = $selBand === $b; ?>
                  <td class="c-band<?= $isSel ? ' is-sel' : '' ?>">
                    <?php if ($lv === null): ?>
                      <div class="mband-empty">—</div>
                    <?php else: ?>
                      <div class="mband-price"><?= view_money($lv['price']) ?></div>
                      <div class="mband-sub"><?= view_e($lv['range']) ?></div>
                      <div class="mband-kom">Komisyon <?= calc_format($lv['rate']) ?></div>
                      <div class="mprofit<?= $lv['profit'] < 0 ? ' neg' : '' ?>">
                        <?= view_money($lv['profit']) ?> Kâr (<?= view_pct($lv['margin']) ?>)
                      </div>
                      <form method="post" action="<?= $base ?>" class="mband-form">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="<?= $isSel ? 'deselect' : 'select' ?>">
                        <input type="hidden" name="title" value="<?= view_e($g['title']) ?>">
                        <input type="hidden" name="model" value="<?= view_e($g['model_code']) ?>">
                        <input type="hidden" name="band" value="<?= $b ?>">
                        <input type="hidden" name="p" value="<?= view_e($g['pid']) ?>">
                        <?php foreach ($filterFields as $k => $v): ?><input type="hidden" name="<?= view_e((string)$k) ?>" value="<?= view_e((string)$v) ?>"><?php endforeach; ?>
                        <button class="mselect-btn<?= $isSel ? ' is-on' : '' ?>" type="submit">
                          <span class="mtick"><?= $isSel ? '✓' : '○' ?></span>
                          <span><?= $isSel ? 'Varyant Seçimlerini Kaldır' : 'Tüm Varyantlarını Seç' ?></span>
                        </button>
                      </form>
                      <?= promo_how_button($lv, $g['title']) ?>
                    <?php endif; ?>
                  </td>
                <?php endfor; ?>

                <td class="c-manual">
                  <form method="get" action="<?= $base ?>">
                    <input type="hidden" name="pid" value="<?= view_e($g['pid']) ?>">
                    <?php foreach ($baseQuery as $k => $v): ?><input type="hidden" name="<?= view_e((string)$k) ?>" value="<?= view_e((string)$v) ?>"><?php endforeach; ?>
                    <input class="minput" name="fiyat" placeholder="Fiyat" inputmode="decimal">
                    <button class="mbtn-pink" type="submit">Hesapla</button>
                  </form>
                  <?php if ($selBand === 0 && $g['selected_price'] !== null): ?>
                    <div class="mmanual-sel">Manuel seçili · <?= view_money((float)$g['selected_price']) ?></div>
                  <?php endif; ?>
                </td>
              </tr>

              <?php
              $variants = $variantsByKey[$g['key']] ?? [];
              $vtotal = count($variants);
              $vpages = max(1, (int)ceil($vtotal / $vper));
              $vp = min($vpageReq, $vpages);
              if ($expandPid === $g['pid']) {
                  $variants = array_slice($variants, ($vp - 1) * $vper, $vper);
              } else {
                  $variants = [];
              }
              foreach ($variants as $it):
                  $vprod = $variantProducts[(string)$it['barcode']] ?? null;
                  $vSel = $it['selected_band'] !== null ? (int)$it['selected_band'] : null;
              ?>
                <tr class="mvar-item mvar-of-<?= view_e($g['pid']) ?>">
                  <td class="c-var"></td>
                  <td class="c-prod">
                    <div class="mvar-barcode"><?= view_e((string)$it['barcode']) ?></div>
                    <div class="mvar-meta"><?= $it['size'] !== null && $it['size'] !== '' ? 'Beden: ' . view_e((string)$it['size']) : '' ?></div>
                    <?php if ($vprod === null || $vprod['cost'] === null || (float)$vprod['cost'] <= 0): ?>
                      <span class="badge warn">maliyet yok</span>
                    <?php endif; ?>
                  </td>
                  <td class="c-stock"><?= $it['stock'] !== null ? number_format((float)$it['stock'], 0, ',', '.') : '—' ?></td>
                  <td class="c-price"><?= $it['shown_price'] !== null ? view_money((float)$it['shown_price']) : '—' ?></td>

                  <?php for ($b = 1; $b <= 3; $b++):
                      if ($kolon > 0 && $b !== $kolon) continue;
                      $lv = star_band($db, $uid, $it, $b, $vprod, $settings, $cargoRates);
                      $isSel = $vSel === $b;
                  ?>
                    <td class="c-band<?= $isSel ? ' is-sel' : '' ?>">
                      <?php if ($lv === null): ?>
                        <div class="mband-empty">—</div>
                      <?php else: ?>
                        <div class="mband-price"><?= view_money($lv['price']) ?></div>
                        <div class="mband-sub"><?= view_e($lv['range']) ?></div>
                        <div class="mband-kom">Komisyon <?= calc_format($lv['rate']) ?></div>
                        <div class="mprofit<?= $lv['profit'] < 0 ? ' neg' : '' ?>"><?= view_money($lv['profit']) ?> Kâr (<?= view_pct($lv['margin']) ?>)</div>
                        <form method="post" action="<?= $base ?>" class="mband-form">
                          <?= csrf_field() ?>
                          <input type="hidden" name="action" value="select_variant">
                          <input type="hidden" name="barcode" value="<?= view_e((string)$it['barcode']) ?>">
                          <input type="hidden" name="p" value="<?= view_e($g['pid']) ?>">
                          <input type="hidden" name="bandno" value="<?= $b ?>">
                          <?php foreach ($filterFields as $k => $v): ?><input type="hidden" name="<?= view_e((string)$k) ?>" value="<?= view_e((string)$v) ?>"><?php endforeach; ?>
                          <button class="mselect-btn<?= $isSel ? ' is-on' : '' ?>" type="submit" name="band" value="<?= $isSel ? -1 : $b ?>" data-band="<?= $b ?>">
                            <span class="mtick"><?= $isSel ? '✓' : '○' ?></span>
                            <span><?= $isSel ? 'Varyant Seçimlerini Kaldır' : 'Bu Varyantı Seç' ?></span>
                          </button>
                        </form>
                        <?= promo_how_button($lv, (string)$it['barcode'] . ($it['size'] !== '' ? ' · ' . $it['size'] : '')) ?>
                      <?php endif; ?>
                    </td>
                  <?php endfor; ?>

                  <td class="c-manual">
                    <?php if ($it['selected_price'] !== null): ?>
                      <div class="mmanual-sel"><?= view_money((float)$it['selected_price']) ?></div>
                    <?php endif; ?>
                  </td>
                </tr>
              <?php endforeach; ?>
              <?php if ($expandPid === $g['pid'] && $vpages > 1): ?>
                <tr>
                  <td colspan="8" style="padding:10px;text-align:center;background:var(--surface-2, #f7f8fa)">
                    <div style="display:flex;gap:6px;justify-content:center;flex-wrap:wrap;align-items:center">
                      <span class="small muted"><?= $vtotal ?> varyant · sayfa <?= $vp ?>/<?= $vpages ?></span>
                      <?php for ($vi = 1; $vi <= min($vpages, 10); $vi++): ?>
                        <a class="tab<?= $vi === $vp ? ' is-active' : '' ?>"
                           href="<?= view_e(view_url($base, ['sayfa' => (string)$page, 'varyant' => $g['pid'], 'vsayfa' => $vi] + $baseQuery) . '#p-' . $g['pid']) ?>"><?= $vi ?></a>
                      <?php endfor; ?>
                      <?php if ($vpages > 10): ?><span class="small muted">… <?= $vpages ?></span><?php endif; ?>
                    </div>
                  </td>
                </tr>
              <?php endif; ?>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php if ($pages > 1): ?>
        <div style="display:flex;gap:6px;justify-content:center;padding:14px">
          <?php for ($i = 1; $i <= min($pages, 12); $i++): ?>
            <a class="tab<?= $i === $page ? ' is-active' : '' ?>" href="<?= view_e(view_url($base, ['sayfa' => $i] + $baseQuery)) ?>"><?= $i ?></a>
          <?php endfor; ?>
          <?php if ($pages > 12): ?><span class="small muted" style="align-self:center">… <?= $pages ?> sayfa</span><?php endif; ?>
        </div>
      <?php endif; ?>
    </div>

    <?php if ($exportFile !== ''): ?>
      <div class="alert ok" style="margin-bottom:12px">
        <div>Excel oluşturuldu.</div>
        <a class="btn btn-sm" style="margin-left:auto" href="<?= $base ?>/download?f=<?= view_e(rawurlencode($exportFile)) ?>">Excel Dosyası İndir</a>
      </div>
    <?php endif; ?>

    <div class="mhow-modal" id="mhow-modal" hidden>
      <div class="mhow-card" role="dialog" aria-modal="true">
        <div class="mhow-head">
          <div id="mhow-title">Nasıl hesapladık?</div>
          <button type="button" class="mhow-close" id="mhow-close" aria-label="Kapat">×</button>
        </div>
        <div class="mhow-body" id="mhow-body"></div>
      </div>
    </div>

    <script>
      (function () {
        // Tıklamada sayfa başa atmasın: kaydırma + açık varyantlar korunur
        function saveState() {
          try {
            var open = [];
            document.querySelectorAll('.mvar-item').forEach(function (r) {
              if (!r.hidden) {
                var m = (r.className || '').match(/mvar-of-([a-f0-9]+)/);
                if (m) open.push(m[1]);
              }
            });
            sessionStorage.setItem('promoOpen', JSON.stringify(open));
            sessionStorage.setItem('promoScrollY', String(window.scrollY));
          } catch (e) {}
        }
        document.addEventListener('submit', saveState);

        if ('scrollRestoration' in history) history.scrollRestoration = 'manual';

        function restorePosition() {
          try {
            var open = JSON.parse(sessionStorage.getItem('promoOpen') || '[]');
            (open || []).forEach(function (pid) {
              document.querySelectorAll('.mvar-of-' + pid).forEach(function (r) { r.hidden = false; });
            });
            var p = new URLSearchParams(location.search).get('p');
            if (p) {
              var el = document.getElementById('p-' + p);
              if (el) {
                window.scrollTo(0, el.getBoundingClientRect().top + window.scrollY - 70);
                return;
              }
            }
            var y = sessionStorage.getItem('promoScrollY');
            if (y !== null) window.scrollTo(0, parseInt(y, 10) || 0);
          } catch (e) {}
        }
        window.addEventListener('load', function () {
          restorePosition();
          setTimeout(restorePosition, 150);
          setTimeout(restorePosition, 500);
        });
        setTimeout(restorePosition, 80);

        var table = document.querySelector('.mtable');
        var label = document.getElementById('zoom-label');
        document.querySelectorAll('[data-zoom]').forEach(function (b) {
          b.addEventListener('click', function () {
            var z = parseFloat(b.getAttribute('data-zoom'));
            if (table) table.style.fontSize = (z * 100) + '%';
            if (label) label.textContent = Math.round(z * 100) + '%';
          });
        });
        var bulk = document.getElementById('bulk-toggle');
        if (bulk) bulk.addEventListener('change', function () {
          document.querySelectorAll('.mrow-check').forEach(function (c) { c.hidden = !bulk.checked; });
        });
        var thBtn = document.getElementById('bulk-threshold');
        if (thBtn) thBtn.addEventListener('click', function () {
          var bandSel = document.querySelector('select[name="band"][form="bulk-form"]');
          var band = bandSel ? bandSel.value : '0';
          if (band === '0') { alert('Önce kolon (yıldız) seçin.'); return; }
          var mode = (document.getElementById('bulk-mode') || {}).value || 'margin';
          var raw = ((document.getElementById('bulk-min') || {}).value || '').replace(',', '.');
          var min = parseFloat(raw);
          if (isNaN(min)) { alert('Minimum değer girin.'); return; }
          document.querySelectorAll('tr.mrow').forEach(function (tr) {
            var v = tr.getAttribute('data-b' + band + '-' + mode);
            var ok = v !== null && v !== '' && !isNaN(parseFloat(v)) && parseFloat(v) >= min;
            var cb = tr.querySelector('.mrow-check');
            if (cb) { cb.checked = ok; cb.hidden = false; }
          });
          if (bulk) bulk.checked = true;
        });

        // --- Seçim AJAX: sayfa yenilenmez, ekran yerinden oynamaz ---
        function applyProductState(d) {
          var row = document.getElementById('p-' + d.pid);
          var badge = row ? row.querySelector('.m-selbadge') : null;
          if (badge) {
            if (d.product && d.product.label) {
              var tone = (d.product.mixed || (d.product.selected < d.product.total)) ? 'warn' : 'ok';
              badge.innerHTML = '<span class="badge ' + tone + '" style="margin-top:4px">' + d.product.label + '</span>';
            } else {
              badge.innerHTML = '';
            }
          }
          var cnt = document.querySelector('.mcount');
          if (cnt && typeof d.total !== 'undefined') cnt.textContent = d.total + ' varyant seçili';
        }

        document.querySelectorAll('form.mband-form').forEach(function (f) {
          f.addEventListener('submit', function (ev) {
            ev.preventDefault();
            var btn = f.querySelector('button[type=submit]');
            var wrap = document.querySelector('.mtable-wrap');
            var sx = wrap ? wrap.scrollLeft : 0;
            var sy = window.scrollY;
            var fd = new FormData(f);
            if (btn && btn.name) fd.append(btn.name, btn.value);
            fd.append('ajax', '1');
            fetch(f.getAttribute('action'), { method: 'POST', body: fd, credentials: 'same-origin' })
              .then(function (r) { return r.json(); })
              .then(function (d) {
                if (!d || !d.ok) return;
                var cell = f.closest('td');
                var on = !!d.selected;
                if (cell) cell.classList.toggle('is-sel', on);
                if (btn) {
                  btn.classList.toggle('is-on', on);
                  var tick = btn.querySelector('.mtick');
                  if (tick) tick.textContent = on ? '✓' : '○';
                  var labels = btn.querySelectorAll('span');
                  if (labels[1]) {
                    labels[1].textContent = on ? 'Varyant Seçimlerini Kaldır' : (d.kind === 'variant' ? 'Bu Varyantı Seç' : 'Tüm Varyantlarını Seç');
                  }
                  if (d.kind === 'variant') {
                    var bandno = f.querySelector('input[name=bandno]');
                    btn.value = on ? -1 : (bandno ? bandno.value : btn.getAttribute('data-band'));
                  }
                }
                // Aynı satırdaki DİĞER bant hücrelerindeki eski ✓ temizle (tek varyant = tek fiyat)
                var tr = f.closest('tr');
                if (tr) {
                  var clickedBand = null;
                  var bandIn = f.querySelector('input[name=band]');
                  if (bandIn) clickedBand = bandIn.value;
                  var bandBtnIn = f.querySelector('button[name=band]');
                  if (clickedBand === null && bandBtnIn) clickedBand = bandBtnIn.value;
                  tr.querySelectorAll('td.c-band').forEach(function (td) {
                    if (td === cell) return;
                    var other = td.querySelector('button.mselect-btn');
                    var otherBand = other ? (other.getAttribute('data-band') || '') : '';
                    var shouldBeOn = on && clickedBand !== null && otherBand === String(clickedBand) && d.kind === 'product';
                    td.classList.toggle('is-sel', shouldBeOn);
                    if (other) {
                      other.classList.toggle('is-on', shouldBeOn);
                      var otick = other.querySelector('.mtick');
                      if (otick) otick.textContent = shouldBeOn ? '✓' : '○';
                      var olabels = other.querySelectorAll('span');
                      if (olabels[1]) olabels[1].textContent = shouldBeOn ? 'Varyant Seçimlerini Kaldır' : (otherBand === '' ? 'Bu Varyantı Seç' : 'Bu Varyantı Seç');
                      if (other.name && other.name === 'band') other.value = shouldBeOn ? -1 : (otherBand || other.value);
                    }
                  });
                }
                if (d.kind === 'product') {
                  var act = f.querySelector('input[name=action]');
                  if (act) act.value = on ? 'deselect' : 'select';
                }
                applyProductState(d);
                // Ekran hiç oynamasın: yatay/dikey konumu birebir geri koy
                if (wrap) wrap.scrollLeft = sx;
                window.scrollTo(0, sy);
                if (btn) btn.blur();
                setTimeout(function () {
                  if (wrap) wrap.scrollLeft = sx;
                  window.scrollTo(0, sy);
                }, 60);
              })
              .catch(function () {});
          });
        });
        // --- "Nasıl hesapladık?" dökümü ---
        function trMoney(n) {
          return (Math.round(n * 100) / 100).toLocaleString('tr-TR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' ₺';
        }
        function trPct(n) {
          return '%' + (Math.round(n * 100) / 100).toLocaleString('tr-TR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        }
        var howModal = document.getElementById('mhow-modal');
        function closeHow() { if (howModal) howModal.hidden = true; }
        if (howModal) {
          howModal.addEventListener('click', function (ev) { if (ev.target === howModal) closeHow(); });
          var closeBtn = document.getElementById('mhow-close');
          if (closeBtn) closeBtn.addEventListener('click', closeHow);
          document.addEventListener('keydown', function (ev) { if (ev.key === 'Escape') closeHow(); });
        }
        document.querySelectorAll('.mhow-btn').forEach(function (b) {
          b.addEventListener('click', function (ev) {
            ev.preventDefault();
            var d = b.dataset;
            var rows = [
              ['Satış fiyatı', trMoney(+d.price)],
              ['Komisyon (' + trPct(+d.rate) + ')', '− ' + trMoney(+d.commission)],
              ['Kargo' + (d.cargoSource ? ' (' + d.cargoSource + ')' : ''), '− ' + trMoney(+d.cargo)],
              ['Ürün maliyeti (KDV dahil)', '− ' + trMoney(+d.cost)],
              ['Hizmet bedeli', '− ' + trMoney(+d.service)],
              ['Net KDV', '− ' + trMoney(+d.netkdv)],
              ['Stopaj (%1)', '− ' + trMoney(+d.stopaj)]
            ];
            var html = '<div class="mhow-sub">' + (d.title || '') + '</div><table class="mhow-table">';
            rows.forEach(function (r) { html += '<tr><td>' + r[0] + '</td><td class="num">' + r[1] + '</td></tr>'; });
            html += '</table><div class="mhow-total"><span>Kâr</span><strong>' + trMoney(+d.profit) + '</strong><span class="mhow-margin">marj ' + trPct(+d.margin) + '</span></div>';
            html += '<div class="mhow-formula">Kâr = Satış − Komisyon − Kargo − Maliyet − Hizmet bedeli − Net KDV − Stopaj</div>';
            var body = document.getElementById('mhow-body');
            if (body) body.innerHTML = html;
            if (howModal) howModal.hidden = false;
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
