<?php
declare(strict_types=1);

/*
 * covisca — Promosyon Kârlılık: Ürün Komisyon Tarifesi.
 * Akış: Trendyol tarifesi yüklenir → bantlardan biri seçilir → Trendyol'a yüklenecek Excel üretilir.
 */

require_once __DIR__ . '/../layout.php';
require_once __DIR__ . '/../../lib/tariff.php';
require_once __DIR__ . '/../../lib/promo.php';
require_once __DIR__ . '/../../lib/settings.php';
require_once __DIR__ . '/../../lib/cargo.php';
require_once __DIR__ . '/../../lib/xlsx.php';
require_once __DIR__ . '/../../lib/xlsx_write.php';
require_once __DIR__ . '/../../lib/how_modal.php';

/** "Nasıl hesapladık" butonu (detay modalını besler). */
function promo_how_button(array $lv, string $title): string {
    $attrs = [
        'data-title' => $title,
        'data-price' => (string)$lv['price'],
        'data-rate' => (string)$lv['rate'],
        'data-commission' => (string)$lv['commission'],
        'data-cargo' => (string)$lv['cargo'],
        'data-cargo-source' => (string)($lv['cargo_source'] ?? ''),
        'data-cost' => (string)$lv['cost'],
        'data-service' => (string)$lv['service'],
        'data-netkdv' => (string)$lv['net_kdv'],
        'data-stopaj' => (string)$lv['stopaj'],
        'data-profit' => (string)$lv['profit'],
        'data-margin' => (string)$lv['margin'],
    ];
    $html = '';
    foreach ($attrs as $k => $v) {
        $html .= ' ' . $k . '="' . view_e($v) . '"';
    }
    return '<button type="button" class="mhow-btn"' . $html . '>Nasıl hesapladık?</button>';
}

/** Tarifedeki bandın kârı. */
function promo_band(array $item, int $band, ?array $product, array $settings, array $cargoRates): ?array {
    [$price, $rate] = match ($band) {
        1 => [$item['p1_start'], $item['r1']],
        2 => [$item['p2_end'], $item['r2']],
        3 => [$item['p3_end'], $item['r3']],
        4 => [$item['p4_end'], $item['r4']],
        default => [null, null],
    };
    if ($price === null || $rate === null || (float)$rate <= 0) return null;
    if ($product === null) return null;
    $r = promo_profit_at((float)$price, (float)$rate, $product, $settings, $cargoRates);
    if ($r === null) return null;
    $r['range'] = $band === 1
        ? view_money((float)$item['p1_start']) . ' – ' . view_money((float)$item['p1_end'])
        : view_money((float)$price) . ' ve altı';
    return $r;
}

/** Ürün ve varyant bantları aynı metrik düzenini kullanır. */
function tariff_band_metrics(array $band): void {
    ?>
    <dl class="tariff-band-metrics">
      <div><dt>Fiyat</dt><dd><?= view_money((float)$band['price']) ?></dd></div>
      <div><dt>Komisyon</dt><dd><?= view_pct((float)$band['rate']) ?></dd></div>
      <div><dt>Kâr</dt><dd class="tariff-profit<?= $band['profit'] < 0 ? ' neg' : '' ?>"><?= view_money((float)$band['profit']) ?></dd></div>
      <div><dt>Marj</dt><dd><?= view_pct((float)$band['margin']) ?></dd></div>
    </dl>
    <p class="tariff-band-range"><?= view_e((string)($band['range'] ?? '')) ?></p>
    <?php
}

function app_promo_tariff_page(PDO $db): void {
    $uid = app_require_user();
    app_require_feature('promo.tools');
    $mk = 'trendyol';
    $base = '/panel/promosyon/urun-komisyon-tarifesi';
    $exportsDir = covisca_data_dir() . '/exports';

    // İşlem sonrası aynı filtre + aynı ürün satırına dön (sayfa başa atmasın)
    $backTo = static function (array $extra = []) use ($base): string {
        $q = array_filter(array_merge([
            'q' => (string)($_POST['q'] ?? ''), 'qb' => (string)($_POST['qb'] ?? ''),
            'sayfa' => (string)($_POST['sayfa'] ?? ''), 'kategori' => (string)($_POST['kategori'] ?? ''),
            'marka' => (string)($_POST['marka'] ?? ''), 'kolon' => (string)($_POST['kolon'] ?? ''),
            'p' => (string)($_POST['p'] ?? ''),
        ], $extra), static fn($v) => $v !== '');
        $url = $base . ($q ? '?' . http_build_query($q) : '');
        if (!empty($q['p'])) $url .= '#p-' . $q['p'];
        return $url;
    };

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        if (!csrf_valid($_POST['_csrf'] ?? null)) {
            flash_set('bad', 'Oturum doğrulaması başarısız. Tekrar deneyin.');
            header('Location: ' . $base);
            exit;
        }
        $action = (string)($_POST['action'] ?? '');
        $active = tariff_active($db, $uid, $mk);
        $uploadId = $active ? (int)$active['id'] : 0;

        if ($action === 'upload') {
            $file = $_FILES['file'] ?? null;
            if (!$file || ($file['error'] ?? 1) !== 0 || !is_uploaded_file((string)$file['tmp_name'])) {
                flash_set('bad', 'Dosya yüklenemedi.');
            } else {
                $name = (string)($file['name'] ?? 'tarife');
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
                $parsed = tariff_parse_commission_rows($rows);
                $res = tariff_import($db, $uid, $mk, $parsed, $name, 'commission');
                if (empty($res['ok'])) {
                    flash_set('bad', (string)($res['error'] ?? 'Dosya okunamadı.'));
                } else {
                    // Orijinal XLSX'i sakla: Trendyol'a geri yüklerken şablon/stil korunacak.
                    if ($ext !== 'csv' && !empty($res['upload_id'])) {
                        $upDir = covisca_data_dir() . '/uploads';
                        if (!is_dir($upDir)) @mkdir($upDir, 0700, true);
                        $srcPath = $upDir . '/tariff-' . (int)$res['upload_id'] . '.xlsx';
                        if (@copy((string)$file['tmp_name'], $srcPath)) {
                            $db->prepare('UPDATE promo_uploads SET source_path = ? WHERE id = ?')
                                ->execute([$srcPath, (int)$res['upload_id']]);
                        }
                    }
                    tariff_store_errors($db, (int)$res['upload_id'], $parsed['errors'] ?? []);
                    $p = $parsed['period'] ?? null;
                    $msg = $res['rows'] . ' ürün tarifeye eklendi';
                    if ($p !== null) $msg .= ' · ' . view_date($p[0], true) . ' – ' . view_date($p[1], true);
                    if (!empty($res['errors'])) $msg .= ' · ' . count($res['errors']) . ' satır uyarılı';
                    flash_set('ok', $msg);
                }
            }
            header('Location: ' . $base);
            exit;
        }

        if ($uploadId === 0) {
            flash_set('bad', 'Önce tarife dosyası yükleyin.');
            header('Location: ' . $base);
            exit;
        }

        if ($action === 'select' || $action === 'deselect') {
            $title = (string)($_POST['title'] ?? '');
            $model = (string)($_POST['model'] ?? '');
            $band = (int)($_POST['band'] ?? 0);
            if ($action === 'deselect') {
                tariff_clear_selection($db, $uploadId, $title, $model);
            } else {
                $price = isset($_POST['price']) && $_POST['price'] !== '' ? (float)str_replace(',', '.', (string)$_POST['price']) : null;
                tariff_set_selection($db, $uploadId, $title, $model, $band, $price);
            }
            if (!empty($_POST['ajax'])) {
                covisca_respond_json([
                    'ok' => true,
                    'kind' => 'product',
                    'pid' => (string)($_POST['p'] ?? ''),
                    'selected' => $action !== 'deselect',
                    'product' => tariff_product_state($db, $uploadId, $title, $model),
                    'total' => tariff_selected_count($db, $uploadId),
                ]);
            }
            header('Location: ' . $backTo());
            exit;
        }

        if ($action === 'select_variant') {
            $barcode = (string)($_POST['barcode'] ?? '');
            $band = (int)($_POST['band'] ?? -1);
            if ($barcode !== '') {
                tariff_set_variant_selection($db, $uploadId, $barcode, $band);
            }
            if (!empty($_POST['ajax'])) {
                $st = $db->prepare('SELECT title, model_code, selected_band, selected_price FROM promo_items WHERE upload_id = ? AND barcode = ? LIMIT 1');
                $st->execute([$uploadId, $barcode]);
                $row = $st->fetch(PDO::FETCH_ASSOC) ?: null;
                $state = $row
                    ? tariff_product_state($db, $uploadId, (string)$row['title'], (string)$row['model_code'])
                    : ['mixed' => false, 'bands' => 0, 'label' => null];
                covisca_respond_json([
                    'ok' => true,
                    'kind' => 'variant',
                    'pid' => (string)($_POST['p'] ?? ''),
                    'selected' => $row !== null && $row['selected_price'] !== null,
                    'band' => $row !== null && $row['selected_band'] !== null ? (int)$row['selected_band'] : null,
                    'price_text' => $row !== null && $row['selected_price'] !== null ? calc_format((float)$row['selected_price']) . ' ₺' : null,
                    'product' => $state,
                    'total' => tariff_selected_count($db, $uploadId),
                ]);
            }
            header('Location: ' . $backTo());
            exit;
        }

        if ($action === 'bulk') {
            $band = (int)($_POST['band'] ?? 0);
            $barcodes = array_map('strval', (array)($_POST['barcodes'] ?? []));
            if ($band >= 1 && $band <= 4 && $barcodes) {
                $n = tariff_set_selection_barcodes($db, $uploadId, $barcodes, $band);
                flash_set('ok', $n . ' varyant ' . $band . '. banda atandı.');
            } else {
                flash_set('warn', 'Toplu seçim için ürün ve bant seçin.');
            }
            header('Location: ' . $backTo());
            exit;
        }

        if ($action === 'clear') {
            tariff_clear_selections($db, $uploadId);
            flash_set('ok', 'Tüm seçimler kaldırıldı.');
            header('Location: ' . $backTo());
            exit;
        }

        if ($action === 'export') {
            $rows = tariff_export_rows($db, $uploadId);
            if (count($rows) <= 1) {
                flash_set('bad', 'Dışa aktarılacak satır yok.');
                header('Location: ' . $backTo());
                exit;
            }
            if (!is_dir($exportsDir)) @mkdir($exportsDir, 0700, true);
            $name = 'covisca-komisyon-' . $uid . '-' . date('YmdHis') . '.xlsx';
            $path = $exportsDir . '/' . $name;

            $source = (string)($active['source_path'] ?? '');
            $patched = false;
            if ($source !== '' && is_file($source)) {
                $templateRows = xlsx_read_rows($source, 0);
                $sel = [];
                $q = $db->prepare('SELECT barcode, selected_band, selected_price FROM promo_items WHERE upload_id = ? AND selected_band IS NOT NULL');
                $q->execute([$uploadId]);
                foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $sr) $sel[(string)$sr['barcode']] = $sr;
                $updates = [];
                for ($i = 1, $n = count($templateRows); $i < $n; $i++) {
                    $bc = (string)($templateRows[$i][1] ?? '');
                    if ($bc === '') continue;
                    $s = $sel[$bc] ?? null;
                    if ($s === null) continue; // seçilmeyen satırlara DOKUNMA (trendyol şablonu aynen korunur)
                    $excelRow = $i + 1;
                    $updates['Z' . $excelRow] = ['value' => (float)$s['selected_price'], 'type' => 'n'];
                    $updates['AB' . $excelRow] = ['value' => ((int)$s['selected_band'] === 0 ? 'Manuel Fiyat' : '7 Günlük Fiyat'), 'type' => 'inlineStr'];
                }
                if ($updates) $patched = xlsx_patch_cells($source, $path, $updates);
                else $patched = xlsx_patch_cells($source, $path, []);
            }
            if (!$patched) $patched = xlsx_write($path, $rows, 'Komisyon Tarifesi');
            if (!$patched) {
                flash_set('bad', 'Excel dosyası oluşturulamadı.');
            } else {
                covisca_session_start();
                $_SESSION['promo_export'] = $name;
                flash_set('ok', 'Excel oluşturuldu. Trendyol şablonu birebir korunarak yalnızca seçtiğin ürünlerin "YENİ TSF" ve "Tarife Seçimi" hücreleri değiştirildi. Dosyayı Trendyol paneline yükleyebilirsin.');
            }
            header('Location: ' . $backTo());
            exit;
        }

        if ($action === 'apply') {
            @set_time_limit(300);
            $r = tariff_apply_estimates($db, $uid, $mk);
            if ($r['fixed'] > 0) {
                flash_set('ok', $r['fixed'] . ' satır tarifeyle düzeltildi · ' . $r['orders'] . ' sipariş yeniden hesaplandı'
                    . ($r['missing'] > 0 ? ' · ' . $r['missing'] . ' satır tarifede bulunamadı' : ''));
            } else {
                flash_set('warn', 'Tarifeyle eşleşen tahmini komisyon bulunamadı'
                    . ($r['missing'] > 0 ? ' (' . $r['missing'] . ' satır tarifede yok)' : '') . '.');
            }
            header('Location: ' . $base);
            exit;
        }
    }

    if (isset($_GET['kapat'])) {
        covisca_session_start();
        unset($_SESSION['promo_export']);
        header('Location: ' . $base);
        exit;
    }

    $active = tariff_active($db, $uid, $mk);
    $uploadId = $active ? (int)$active['id'] : 0;

    $q = trim((string)($_GET['q'] ?? ''));
    $qb = trim((string)($_GET['qb'] ?? ''));
    $cat = trim((string)($_GET['kategori'] ?? ''));
    $brand = trim((string)($_GET['marka'] ?? ''));
    $stockMin = trim((string)($_GET['stok_min'] ?? ''));
    $stockMax = trim((string)($_GET['stok_max'] ?? ''));
    $kolon = (int)($_GET['kolon'] ?? 0);
    if ($kolon < 0 || $kolon > 4) $kolon = 0;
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

        $st = $db->prepare('SELECT * FROM promo_items WHERE ' . implode(' AND ', $where) . ' ORDER BY title, model_code, COALESCE(current_price, 1000000000)');
        $st->execute($args);
        $allItems = $st->fetchAll(PDO::FETCH_ASSOC);

        foreach ($allItems as $it) {
            $key = (string)$it['title'] . '|' . (string)$it['model_code'];
            if (!isset($groups[$key])) {
                $groups[$key] = [
                    'key' => $key, 'pid' => md5($key),
                    'title' => (string)$it['title'], 'model_code' => (string)$it['model_code'],
                    'category' => (string)$it['category'], 'brand' => (string)$it['brand'],
                    'stock' => 0.0, 'variants' => 0, 'rep' => $it, 'selected_band' => $it['selected_band'],
                    'selected_price' => $it['selected_price'],
                    'price_min' => null, 'price_max' => null,
                ];
            } else {
                $curPrice = (float)($it['current_price'] ?? 0);
                $repPrice = (float)($groups[$key]['rep']['current_price'] ?? 0);
                $curReal = $curPrice >= 10;
                $repReal = $repPrice >= 10;
                if (($curReal && (!$repReal || $curPrice < $repPrice)) || (!$curReal && !$repReal && $curPrice < $repPrice)) {
                    $groups[$key]['rep'] = $it;
                }
            }
            $groups[$key]['stock'] += (float)($it['stock'] ?? 0);
            $groups[$key]['variants']++;

            $cur = (float)($it['current_price'] ?? 0);
            if ($cur > 0 && ($groups[$key]['price_min'] === null || $cur < $groups[$key]['price_min'])) {
                $groups[$key]['price_min'] = $cur;
            }
            $end = (float)($it['p1_end'] ?? 0);
            if ($end > 0 && ($groups[$key]['price_max'] === null || $end > $groups[$key]['price_max'])) {
                $groups[$key]['price_max'] = $end;
            }
        }

        $cats = $db->prepare('SELECT DISTINCT category FROM promo_items WHERE upload_id = ? AND category IS NOT NULL AND category <> "" ORDER BY category');
        $cats->execute([$uploadId]);
        $cats = array_column($cats->fetchAll(PDO::FETCH_ASSOC), 'category');
        $brands = $db->prepare('SELECT DISTINCT brand FROM promo_items WHERE upload_id = ? AND brand IS NOT NULL AND brand <> "" ORDER BY brand');
        $brands->execute([$uploadId]);
        $brands = array_column($brands->fetchAll(PDO::FETCH_ASSOC), 'brand');

        $selectedCount = tariff_selected_count($db, $uploadId);
    }

    $groups = array_values($groups);
    usort($groups, static fn($a, $b) => strcmp($a['title'], $b['title']));
    $totalGroups = count($groups);
    $pages = max(1, (int)ceil($totalGroups / $per));
    $pageGroups = array_slice($groups, ($page - 1) * $per, $per);

    // Varyantlar varsayılan olarak KAPALI gelir; "Varyantları Düzenle" ile tek grup açılır.
    // Neden: bir grupta 150+ varyant olabiliyor; hepsini 4 bant formuyla basmak sayfayı 13 MB'a çıkarıyordu.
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
        $st = $db->prepare("SELECT barcode, cost, cost_vat, desi, kdv, image_url FROM products WHERE user_id = ? AND marketplace = ? AND barcode IN ($in)");
        $st->execute(array_merge([$uid, $mk], $barcodes));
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
            $st = $db->prepare("SELECT barcode, cost, cost_vat, desi, kdv, image_url FROM products WHERE user_id = ? AND marketplace = ? AND barcode IN ($in)");
            $st->execute(array_merge([$uid, $mk], $chunk));
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $p) $variantProducts[(string)$p['barcode']] = $p;
        }
    }

    $settings = settings_get($db, $uid);
    $cargoRates = cargo_rates_load($db, $uid, $mk);

    // Kolon seçimine göre ızgara genişliği
    $gridCols = $kolon > 0
        ? '2.4rem minmax(13rem, 1.8fr) 4.6rem 6.2rem minmax(12rem, 2fr) 9.2rem'
        : '2.4rem minmax(13rem, 1.8fr) 4.6rem 6.2rem repeat(4, minmax(9.8rem, 1fr)) 9.2rem';
    $spanCols = $kolon > 0 ? 5 : 8;

    // manuel fiyat hesabı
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
            $rep = $manualGroup['rep'];
            $rate = null;
            $hitBarcode = (string)$rep['barcode'];
            foreach ($variantsByKey[$manualGroup['key']] ?? [$rep] as $v) {
                $h = tariff_lookup($db, $uid, $mk, (string)$v['barcode'], $price);
                if ($h !== null) { $rate = (float)$h['rate']; $hitBarcode = (string)$v['barcode']; break; }
            }
            $prod = $products[$hitBarcode] ?? null;
            if ($prod === null) {
                $st = $db->prepare('SELECT barcode, cost, cost_vat, desi, kdv FROM products WHERE user_id = ? AND marketplace = ? AND barcode = ?');
                $st->execute([$uid, $mk, $hitBarcode]);
                $prod = $st->fetch(PDO::FETCH_ASSOC) ?: null;
            }
            if ($rate !== null && $prod !== null) {
                $manualResult = promo_profit_at($price, $rate, $prod, $settings, $cargoRates);
            }
        }
    }

    $errors = $active ? tariff_upload_errors($db, (int)$active['id']) : [];
    covisca_session_start();
    $exportFile = (string)($_SESSION['promo_export'] ?? '');
    // Kart her yenilemede tekrar çıkmasın: bir kez göster, oturumdan düşür.
    unset($_SESSION['promo_export']);
    $email = app_user_email($db, $uid);
    $baseQuery = ['q' => $q, 'qb' => $qb, 'kategori' => $cat, 'marka' => $brand, 'stok_min' => $stockMin, 'stok_max' => $stockMax, 'kolon' => $kolon > 0 ? (string)$kolon : ''];
    $filterFields = ['q' => $q, 'qb' => $qb, 'kategori' => $cat, 'marka' => $brand, 'stok_min' => $stockMin, 'stok_max' => $stockMax, 'sayfa' => (string)$page, 'kolon' => $kolon > 0 ? (string)$kolon : ''];

    app_layout_start('Ürün Komisyon Tarifesi', $base, ['email' => $email]);
    app_page_head('Ürün Komisyon Tarifesi', $active
        ? view_date((string)$active['period_start'], true) . ' – ' . view_date((string)$active['period_end'], true)
        : '',
        $active ? '<button class="btn" type="button" data-open-tariff-upload>Yeni tarife yükle</button>' : '');
    flash_render();
    ?>

    <?php if ($active): ?>
      <dialog class="card tariff-upload tariff-upload-dialog" id="tariff-upload-dialog" aria-labelledby="tariff-upload-title">
    <?php else: ?>
      <section class="card tariff-upload tariff-upload-first" aria-labelledby="tariff-upload-title">
    <?php endif; ?>
        <div class="tariff-upload-head">
          <div>
            <h2 id="tariff-upload-title"><?= $active ? 'Yeni tarife yükle' : 'İlk tarife dosyanı yükle' ?></h2>
            <p>Trendyol Satıcı Paneli’nden indirdiğin Ürün Komisyon Tarifesi dosyasını seç.</p>
          </div>
          <?php if ($active): ?>
            <form method="dialog"><button class="btn btn-ghost btn-sm" type="submit">Kapat</button></form>
          <?php endif; ?>
        </div>
        <form class="tariff-upload-form" method="post" action="<?= $base ?>" enctype="multipart/form-data">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="upload">
          <label class="tariff-dropzone" for="file">
            <span class="tariff-file-icon" aria-hidden="true"></span>
            <strong>Dosya seç</strong>
            <span>XLSX veya CSV</span>
            <input id="file" name="file" type="file" accept=".xlsx,.csv" required>
          </label>
          <p class="tariff-upload-selection" id="tariff-upload-selection" role="status" hidden></p>
          <div class="tariff-upload-footer">
            <p><?= $active
                ? 'Yükleme tamamlandığında yeni dosya aktif tarife olarak kullanılır.'
                : 'Yükleyince ürünlerin dört fiyat bandındaki komisyon ve kârı açılır.' ?></p>
            <button class="btn" type="submit">Tarifeyi yükle</button>
          </div>
        </form>
    <?php if ($active): ?>
      </dialog>

      <div class="tariff-active-strip">
        <div class="tariff-active-file">
          <strong>Aktif tarife</strong>
          <span><?= view_e((string)$active['file_name']) ?></span>
          <span class="tariff-row-count"><?= (int)$active['row_count'] ?> dosya satırı</span>
        </div>
        <details class="tariff-operations">
          <summary>Tarife işlemleri<?= $errors ? ' · ' . count($errors) . ' uyarı' : '' ?></summary>
          <div class="tariff-operations-panel">
            <p>Tarife kârı, ürün ayarlarındaki desi ve teslimat tipiyle tahmini kargo kullanır.</p>
            <a href="/panel/urunler">Ürün ayarlarında desiyi düzenle</a>
            <?php if ($errors): ?>
              <div class="tariff-errors">
                <strong>Dosya uyarıları</strong>
                <ul><?php foreach ($errors as $e): ?><li><?= view_e((string)$e) ?></li><?php endforeach; ?></ul>
              </div>
            <?php endif; ?>
            <form method="post" action="<?= $base ?>">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="apply">
              <button class="btn btn-ghost btn-sm" type="submit">Tahmini komisyonları tarifeyle düzelt</button>
            </form>
          </div>
        </details>
      </div>
    <?php else: ?>
      </section>
    <?php endif; ?>

    <script>
      (() => {
        const file = document.getElementById('file');
        const selection = document.getElementById('tariff-upload-selection');
        const dialog = document.getElementById('tariff-upload-dialog');

        file.addEventListener('change', () => {
          const name = file.files[0]?.name;
          selection.hidden = !name;
          selection.textContent = name || '';
        });

        if (dialog) {
          document.querySelector('[data-open-tariff-upload]').addEventListener('click', () => dialog.showModal());
        }
      })();
    </script>

    <?php if (!$active) { app_layout_end(); return; } ?>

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

    <?php $advancedActive = $stockMin !== '' || $stockMax !== '' || $cat !== '' || $brand !== '' || $kolon > 0; ?>
    <form class="card workspace-filters" method="get" action="<?= $base ?>" aria-label="Tarife ürün filtreleri">
      <div class="workspace-filter-row">
        <div class="field">
          <label for="q">Ürün adı</label>
          <input class="input" id="q" name="q" value="<?= view_e($q) ?>" placeholder="Ürün adı">
        </div>
        <div class="field">
          <label for="qb">Barkod / model kodu</label>
          <input class="input" id="qb" name="qb" value="<?= view_e($qb) ?>" placeholder="Barkod veya model kodu">
        </div>
        <div class="workspace-filter-actions">
          <button class="btn" type="submit">Filtrele</button>
          <?php if ($q !== '' || $qb !== '' || $advancedActive): ?>
            <a class="btn btn-ghost" href="<?= $base ?>">Temizle</a>
          <?php endif; ?>
        </div>
      </div>
      <details class="workspace-filter-disclosure"<?= $advancedActive ? ' open' : '' ?>>
        <summary class="workspace-filter-summary">Gelişmiş filtreler</summary>
        <div class="workspace-filter-fields">
          <div class="field">
            <label>Stok</label>
            <div style="display:flex;gap:6px">
              <input class="input" name="stok_min" aria-label="En az stok" value="<?= view_e($stockMin) ?>" placeholder="En az" inputmode="numeric">
              <input class="input" name="stok_max" aria-label="En çok stok" value="<?= view_e($stockMax) ?>" placeholder="En çok" inputmode="numeric">
            </div>
          </div>
          <div class="field">
            <label for="kategori">Kategori</label>
            <select class="input" id="kategori" name="kategori">
              <option value="">Tümü</option>
              <?php foreach ($cats as $c): ?><option value="<?= view_e($c) ?>" <?= $cat === $c ? 'selected' : '' ?>><?= view_e($c) ?></option><?php endforeach; ?>
            </select>
          </div>
          <div class="field">
            <label for="marka">Marka</label>
            <select class="input" id="marka" name="marka">
              <option value="">Tümü</option>
              <?php foreach ($brands as $b): ?><option value="<?= view_e($b) ?>" <?= $brand === $b ? 'selected' : '' ?>><?= view_e($b) ?></option><?php endforeach; ?>
            </select>
          </div>
          <div class="field">
            <label for="kolon">Fiyat bandı</label>
            <select class="input" id="kolon" name="kolon">
              <option value="0" <?= $kolon === 0 ? 'selected' : '' ?>>Tümü (4 fiyat aralığı)</option>
              <?php for ($b = 1; $b <= 4; $b++): ?>
                <option value="<?= $b ?>" <?= $kolon === $b ? 'selected' : '' ?>><?= $b ?>. Fiyat Aralığı</option>
              <?php endfor; ?>
            </select>
          </div>
        </div>
      </details>
    </form>

    <?php if ($exportFile !== ''): ?>
      <div class="alert ok" style="margin-bottom:12px">
        <div>Excel oluşturma işlemi başarıyla tamamlandı. Dosyayı <strong>Trendyol paneline yükleyerek</strong> seçtiğiniz fiyatları işleme alabilirsiniz.</div>
        <a class="btn btn-sm" style="margin-left:auto" href="<?= $base ?>/download?f=<?= view_e(rawurlencode($exportFile)) ?>">Excel Dosyası İndir</a>
      </div>
    <?php endif; ?>

    <section class="mcard tariff-comparison" aria-labelledby="tariff-comparison-title">
      <div class="tariff-board-head">
        <div class="tariff-board-title">
          <h2 id="tariff-comparison-title">Fiyat bantları</h2>
          <p><?= $totalGroups ?> ürün · <?= count($allItems) ?> varyant</p>
        </div>
        <div class="tariff-board-actions">
          <label class="tariff-density">Ölçek
            <select id="tariff-density" class="input input-sm">
              <option value="0.85">%85</option>
              <option value="1" selected>%100</option>
              <option value="1.15">%115</option>
            </select>
          </label>
          <label class="tariff-bulk-toggle"><input type="checkbox" id="bulk-toggle" aria-controls="bulk-form"> Toplu seçim</label>
          <span class="mcount" role="status"><?= $selectedCount ?> varyant seçili</span>
          <form method="post" action="<?= $base ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="export">
            <?php foreach ($filterFields as $k => $v): ?><input type="hidden" name="<?= view_e((string)$k) ?>" value="<?= view_e((string)$v) ?>"><?php endforeach; ?>
            <button class="btn btn-sm" id="tariff-export" type="submit" <?= $selectedCount === 0 ? 'disabled' : '' ?>>Excel oluştur</button>
          </form>
          <form method="post" action="<?= $base ?>" id="tariff-clear-form" <?= $selectedCount === 0 ? 'hidden' : '' ?>>
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="clear">
            <?php foreach ($filterFields as $k => $v): ?><input type="hidden" name="<?= view_e((string)$k) ?>" value="<?= view_e((string)$v) ?>"><?php endforeach; ?>
            <button class="btn btn-ghost btn-sm" type="submit">Seçimleri temizle</button>
          </form>
        </div>
      </div>
      <p class="tariff-selection-error" id="tariff-selection-error" role="alert" hidden></p>
      <form class="tariff-bulk-fields" id="bulk-form" method="post" action="<?= $base ?>" hidden>
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="bulk">
        <?php foreach ($filterFields as $k => $v): ?><input type="hidden" name="<?= view_e((string)$k) ?>" value="<?= view_e((string)$v) ?>"><?php endforeach; ?>
        <label>Fiyat bandı
          <select class="input input-sm" name="band" required>
            <option value="">Bant seç</option>
            <?php for ($b = 1; $b <= 4; $b++): ?><option value="<?= $b ?>"><?= $b ?>. bant</option><?php endfor; ?>
          </select>
        </label>
        <label>Ölçüt
          <select class="input input-sm" id="bulk-mode">
            <option value="margin">Kâr marjı (%)</option>
            <option value="profit">Kâr tutarı (₺)</option>
          </select>
        </label>
        <label>Minimum<input class="input input-sm" id="bulk-min" inputmode="decimal"></label>
        <button class="btn btn-ghost btn-sm" type="button" id="bulk-threshold">Eşiğe göre işaretle</button>
        <button class="btn btn-sm" type="submit">Seçilenlere uygula</button>
        <span id="tariff-marked-count" role="status"></span>
      </form>

      <?php $nBands = $kolon > 0 ? 1 : 4; ?>
      <div class="tariff-cards" id="cardsWrap" style="--tariff-bands:<?= $nBands ?>;--tariff-mobile-bands:<?= min(2, $nBands) ?>">
        <div class="tariff-matrix-head">
          <span>Ürün</span>
          <?php for ($b = 1; $b <= 4; $b++): if ($kolon > 0 && $b !== $kolon) continue; ?>
            <span><?= $b ?>. bant</span>
          <?php endfor; ?>
          <span>Manuel fiyat</span>
        </div>
        <?php if (!$pageGroups): ?>
          <div class="empty">Kayıt yok.</div>
        <?php endif; ?>
            <?php foreach ($pageGroups as $g):
                $rep = $g['rep'];
                $prod = $products[(string)$rep['barcode']] ?? null;
                $bands = [];
                for ($b = 1; $b <= 4; $b++) $bands[$b] = promo_band($rep, $b, $prod, $settings, $cargoRates);
                // Seçim durumu: tüm varyantlar aynı banttaysa göster, karışık/kısmi ise etiketle
                $pstate = tariff_product_state($db, (int)$active['id'], $g['title'], $g['model_code']);
                $selBand = $pstate['selected'] === $pstate['total'] ? $pstate['band'] : null;
            ?>
              <div class="pcard mrow" id="p-<?= view_e($g['pid']) ?>"
                  data-b1-profit="<?= $bands[1] !== null ? view_e((string)$bands[1]['profit']) : '' ?>"
                  data-b1-margin="<?= $bands[1] !== null ? view_e((string)$bands[1]['margin']) : '' ?>"
                  data-b2-profit="<?= $bands[2] !== null ? view_e((string)$bands[2]['profit']) : '' ?>"
                  data-b2-margin="<?= $bands[2] !== null ? view_e((string)$bands[2]['margin']) : '' ?>"
                  data-b3-profit="<?= $bands[3] !== null ? view_e((string)$bands[3]['profit']) : '' ?>"
                  data-b3-margin="<?= $bands[3] !== null ? view_e((string)$bands[3]['margin']) : '' ?>"
                  data-b4-profit="<?= $bands[4] !== null ? view_e((string)$bands[4]['profit']) : '' ?>"
                  data-b4-margin="<?= $bands[4] !== null ? view_e((string)$bands[4]['margin']) : '' ?>">
                <div class="prow tariff-product-row">
                <div class="cprod tariff-product">
                  <input type="checkbox" class="mrow-check" form="bulk-form" name="barcodes[]" value="<?= view_e((string)$rep['barcode']) ?>" aria-label="<?= view_e($g['title'] . ' ürününü işaretle') ?>" hidden>
                  <div class="mprod-img<?= !empty($prod['image_url'] ?? '') ? ' has-photo' : '' ?>"><?php if (!empty($prod['image_url'] ?? '')): ?><img src="<?= view_e((string)$prod['image_url']) ?>" alt="" loading="lazy" onerror="this.remove()"><?php else: ?><?= view_e(mb_substr($g['brand'] !== '' ? $g['brand'] : $g['title'], 0, 1)) ?><?php endif; ?></div>
                  <div class="mprod-body">
                    <div class="mprod-title"><?= view_e($g['title']) ?></div>
                    <div class="mprod-meta"><?= view_e($g['category']) ?></div>
                    <div class="mprod-meta">Model · <?= view_e($g['model_code']) ?></div>
                    <?php if ((int)$g['variants'] > 1): ?><div class="mprod-meta">Bant hesabı · <?= view_e((string)$rep['barcode']) ?></div><?php endif; ?>
                    <?php if ($prod === null || $prod['cost'] === null || (float)$prod['cost'] <= 0): ?>
                      <span class="badge warn" style="margin-top:4px">maliyet yok</span>
                    <?php endif; ?>
                    <span class="m-selbadge">
                      <span class="badge <?= $selBand === null ? 'warn' : 'ok' ?>" <?= $pstate['label'] === null ? 'hidden' : '' ?>><?= view_e($pstate['label'] ?? '') ?></span>
                    </span>
                    <div class="mprod-meta">Stok: <?= number_format($g['stock'], 0, ',', '.') ?> · Fiyat: <?= $g['price_min'] !== null ? view_money((float)$g['price_min']) : '—' ?> – <?= $g['price_max'] !== null ? view_money((float)$g['price_max']) : '—' ?></div>
                    <?php if ($expandPid === $g['pid']): ?>
                      <a class="tariff-variant-link" href="<?= view_e(view_url($base, ['sayfa' => (string)$page] + $baseQuery) . '#p-' . $g['pid']) ?>">Varyantları kapat</a>
                    <?php else: ?>
                      <a class="tariff-variant-link" href="<?= view_e(view_url($base, ['sayfa' => (string)$page, 'varyant' => $g['pid'], 'vsayfa' => 1] + $baseQuery) . '#p-' . $g['pid']) ?>"><?= (int)$g['variants'] ?> varyantı aç</a>
                    <?php endif; ?>
                  </div>
                </div>
                <div class="bgrid tariff-band-grid">

                  <?php for ($b = 1; $b <= 4; $b++): if ($kolon > 0 && $b !== $kolon) continue; $lv = $bands[$b]; $isSel = $selBand === $b; ?>
                    <div class="bcell c-band<?= $isSel ? ' is-sel' : '' ?>" data-tariff-band="<?= $b ?>">
                      <span class="tariff-band-label"><?= $b ?>. bant</span>
                      <?php if ($lv === null): ?>
                        <div class="tariff-band-empty">Hesaplanamadı</div>
                      <?php else: ?>
                        <?php tariff_band_metrics($lv); ?>
                        <form method="post" action="<?= $base ?>" class="mband-form">
                          <?= csrf_field() ?>
                          <input type="hidden" name="action" value="<?= $isSel ? 'deselect' : 'select' ?>">
                          <input type="hidden" name="title" value="<?= view_e($g['title']) ?>">
                          <input type="hidden" name="model" value="<?= view_e($g['model_code']) ?>">
                          <input type="hidden" name="band" value="<?= $b ?>">
                          <input type="hidden" name="p" value="<?= view_e($g['pid']) ?>">
                          <?php foreach ($filterFields as $k => $v): ?><input type="hidden" name="<?= view_e((string)$k) ?>" value="<?= view_e((string)$v) ?>"><?php endforeach; ?>
                          <button class="mselect-btn<?= $isSel ? ' is-on' : '' ?>" type="submit">
                            <span class="mtick" aria-hidden="true"><?= $isSel ? '✓' : '+' ?></span>
                            <span><?= $isSel ? 'Seçimi kaldır' : 'Tümünü seç' ?></span>
                          </button>
                        </form>
                        <?= how_button(['price' => (float)$lv['price'], 'cost' => (float)$lv['cost'], 'cargo' => (float)$lv['cargo'], 'kom' => (float)$lv['commission'], 'stopaj' => (float)$lv['stopaj'], 'kdv' => (float)$lv['net_kdv'], 'hizmet' => (float)$lv['service'], 'kar' => (float)$lv['profit'], 'title' => (string)$g['title'], 'size' => $b . '. Bant · ' . (string)($lv['range'] ?? ''), 'barcode' => (string)$rep['barcode'], 'foto' => (string)($prod['image_url'] ?? ''), 'lab' => 'Bu bantta net kâr']) ?>
                      <?php endif; ?>
                    </div>
                  <?php endfor; ?>
                  </div>

                <div class="cman">
                  <form method="get" action="<?= $base ?>">
                    <input type="hidden" name="pid" value="<?= view_e($g['pid']) ?>">
                    <?php foreach ($baseQuery as $k => $v): ?><input type="hidden" name="<?= view_e((string)$k) ?>" value="<?= view_e((string)$v) ?>"><?php endforeach; ?>
                    <input class="input input-sm" name="fiyat" aria-label="Manuel fiyat" placeholder="₺ Fiyat" inputmode="decimal">
                    <button class="btn btn-ghost btn-sm" type="submit">Hesapla</button>
                  </form>
                  <div class="mmanual-sel" <?= $selBand === 0 ? '' : 'hidden' ?>>Manuel seçili</div>
                </div>
                </div>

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
              if ($expandPid === $g['pid']): ?>
              <div class="vblock">
                <div class="vband-title">Varyant karşılaştırması</div>
              <?php endif; ?>
              <?php foreach ($variants as $it):
                  $vprod = $variantProducts[(string)$it['barcode']] ?? null;
                  $vSel = $it['selected_price'] !== null && $it['selected_band'] !== null ? (int)$it['selected_band'] : null;
                  $variantPrices = [1 => $it['p1_start'], 2 => $it['p2_end'], 3 => $it['p3_end'], 4 => $it['p4_end']];
              ?>
                <?php
                $vPriceF = $it['current_price'] !== null ? (float)$it['current_price'] : 0.0;
                $vMatch = 4;
                if ((float)($it['p1_start'] ?? 0) > 0 && $vPriceF >= (float)$it['p1_start']) $vMatch = 1;
                elseif ((float)($it['p2_start'] ?? 0) > 0 && $vPriceF >= (float)$it['p2_start']) $vMatch = 2;
                elseif ((float)($it['p3_start'] ?? 0) > 0 && $vPriceF >= (float)$it['p3_start']) $vMatch = 3;
                $vBands = [];
                for ($b = 1; $b <= 4; $b++) $vBands[$b] = promo_band($it, $b, $vprod, $settings, $cargoRates);
                ?>
                <div class="vrow2 mvar-item mvar-of-<?= view_e($g['pid']) ?>">
                  <div class="vrowhead">
                    <span class="mprod-img sm<?= !empty($vprod['image_url'] ?? '') ? ' has-photo' : '' ?>"><?php if (!empty($vprod['image_url'] ?? '')): ?><img src="<?= view_e((string)$vprod['image_url']) ?>" alt="" loading="lazy" onerror="this.remove()"><?php else: ?>?<?php endif; ?></span>
                    <div class="vheadinfo"><b><?= $it['size'] !== null && $it['size'] !== '' ? view_e((string)$it['size']) : '—' ?></b><span class="mono"><?= view_e((string)$it['barcode']) ?></span></div>
                    <div class="vprice num"><?= $it['current_price'] !== null ? view_money((float)$it['current_price']) : '—' ?></div>
                    <div class="vmatch">fiyat: <b><?= $vMatch ?>. Bant</b> · stok <?= $it['stock'] !== null ? number_format((float)$it['stock'], 0, ',', '.') : '—' ?></div>
                    <?php if ($vprod === null || $vprod['cost'] === null || (float)$vprod['cost'] <= 0): ?><span class="badge warn">maliyet yok</span><?php endif; ?>
                    <span class="badge ok tariff-variant-status" <?= $it['selected_price'] === null ? 'hidden' : '' ?>><?= $vSel === 0 ? 'Manuel · ' : 'Seçili · ' ?><?= $it['selected_price'] !== null ? view_money((float)$it['selected_price']) : '' ?></span>
                  </div>
                  <div class="bgrid tariff-band-grid">

                  <?php for ($b = 1; $b <= 4; $b++):
                      if ($kolon > 0 && $b !== $kolon) continue;
                      $lv = $vBands[$b];
                      $isSel = $vSel === $b;
                  ?>
                    <div class="bcell c-band<?= $isSel ? ' is-sel' : '' ?>" data-tariff-band="<?= $b ?>"
                         data-tariff-price="<?= $variantPrices[$b] !== null ? view_money((float)$variantPrices[$b]) : '' ?>">
                      <span class="tariff-band-label"><?= $b ?>. bant</span>
                      <?php if ($lv === null): ?>
                        <div class="tariff-band-empty">Hesaplanamadı</div>
                      <?php else: ?>
                        <?php tariff_band_metrics($lv); ?>
                        <form method="post" action="<?= $base ?>" class="mband-form">
                          <?= csrf_field() ?>
                          <input type="hidden" name="action" value="select_variant">
                          <input type="hidden" name="barcode" value="<?= view_e((string)$it['barcode']) ?>">
                          <input type="hidden" name="p" value="<?= view_e($g['pid']) ?>">
                          <input type="hidden" name="bandno" value="<?= $b ?>">
                          <?php foreach ($filterFields as $k => $v): ?><input type="hidden" name="<?= view_e((string)$k) ?>" value="<?= view_e((string)$v) ?>"><?php endforeach; ?>
                          <button class="mselect-btn<?= $isSel ? ' is-on' : '' ?>" type="submit" name="band" value="<?= $isSel ? -1 : $b ?>" data-band="<?= $b ?>">
                            <span class="mtick" aria-hidden="true"><?= $isSel ? '✓' : '+' ?></span>
                            <span><?= $isSel ? 'Seçimi kaldır' : 'Varyantı seç' ?></span>
                          </button>
                        </form>
                        <?= how_button(['price' => (float)$lv['price'], 'cost' => (float)$lv['cost'], 'cargo' => (float)$lv['cargo'], 'kom' => (float)$lv['commission'], 'stopaj' => (float)$lv['stopaj'], 'kdv' => (float)$lv['net_kdv'], 'hizmet' => (float)$lv['service'], 'kar' => (float)$lv['profit'], 'title' => (string)$it['barcode'] . ($it['size'] !== '' ? ' · ' . $it['size'] : ''), 'size' => $b . '. Bant', 'barcode' => (string)$it['barcode'], 'foto' => (string)($vprod['image_url'] ?? ''), 'lab' => 'Bu bantta net kâr']) ?>
                      <?php endif; ?>
                    </div>
                  <?php endfor; ?>
                  </div>
                </div>
              <?php endforeach; ?>
              <?php if ($expandPid === $g['pid'] && $vpages > 1): ?>
                <div style="display:flex;gap:6px;justify-content:center;flex-wrap:wrap;align-items:center;padding:10px">
                  <span class="small muted"><?= $vtotal ?> varyant · sayfa <?= $vp ?>/<?= $vpages ?></span>
                  <?php for ($vi = 1; $vi <= min($vpages, 10); $vi++): ?>
                    <a class="tab<?= $vi === $vp ? ' is-active' : '' ?>"
                       href="<?= view_e(view_url($base, ['sayfa' => (string)$page, 'varyant' => $g['pid'], 'vsayfa' => $vi] + $baseQuery) . '#p-' . $g['pid']) ?>"><?= $vi ?></a>
                  <?php endfor; ?>
                  <?php if ($vpages > 10): ?><span class="small muted">… <?= $vpages ?></span><?php endif; ?>
                </div>
              <?php endif; ?>
              <?php if ($expandPid === $g['pid']): ?>
              </div>
              <?php endif; ?>
              </div>
            <?php endforeach; ?>
      </div>
      <?php if ($pages > 1): ?>
        <div style="display:flex;gap:6px;justify-content:center;padding:14px">
          <?php for ($i = 1; $i <= min($pages, 12); $i++): ?>
            <a class="tab<?= $i === $page ? ' is-active' : '' ?>" href="<?= view_e(view_url($base, ['sayfa' => $i] + $baseQuery)) ?>"><?= $i ?></a>
          <?php endfor; ?>
          <?php if ($pages > 12): ?><span class="small muted" style="align-self:center">… <?= $pages ?> sayfa</span><?php endif; ?>
        </div>
      <?php endif; ?>
    </section>

    <?= how_modal_html() ?>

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

        const table = document.getElementById('cardsWrap');
        const bulk = document.getElementById('bulk-toggle');
        const bulkForm = document.getElementById('bulk-form');
        const markedCount = document.getElementById('tariff-marked-count');
        const checkboxes = [...table.querySelectorAll('.mrow-check')];
        const count = document.querySelector('.tariff-comparison .mcount');
        const exportButton = document.getElementById('tariff-export');
        const clearForm = document.getElementById('tariff-clear-form');
        const selectionError = document.getElementById('tariff-selection-error');

        document.getElementById('tariff-density').addEventListener('change', event => {
          table.style.fontSize = Number(event.target.value) * 100 + '%';
        });

        function updateMarkedCount() {
          const marked = checkboxes.filter(box => box.checked).length;
          markedCount.textContent = marked + ' ürün işaretli';
        }

        function updateBulkVisibility() {
          bulkForm.hidden = !bulk.checked;
          checkboxes.forEach(box => { box.hidden = !bulk.checked; });
          updateMarkedCount();
        }

        bulk.addEventListener('change', updateBulkVisibility);
        checkboxes.forEach(box => box.addEventListener('change', updateMarkedCount));
        updateBulkVisibility();
        document.getElementById('bulk-threshold').addEventListener('click', () => {
          if (!bulkForm.elements.band.reportValidity()) return;
          const mode = document.getElementById('bulk-mode').value;
          const minimum = document.getElementById('bulk-min');
          const raw = minimum.value.trim().replace(',', '.');
          const min = Number(raw);
          if (raw === '' || !Number.isFinite(min)) {
            minimum.focus();
            markedCount.textContent = 'Geçerli bir minimum değer gir.';
            return;
          }
          const key = 'data-b' + bulkForm.elements.band.value + '-' + mode;
          for (const box of checkboxes) {
            const metric = box.closest('.mrow').getAttribute(key);
            box.checked = metric !== null && metric !== '' && Number(metric) >= min;
          }
          updateMarkedCount();
        });

        function showBand(scope, activeBand, variant) {
          const cells = scope.querySelectorAll(':scope > .tariff-band-grid > .bcell');
          for (const cell of cells) {
            const button = cell.querySelector('.mselect-btn');
            const on = activeBand !== null && Number(cell.dataset.tariffBand) === activeBand;
            cell.classList.toggle('is-sel', on);
            if (!button) continue;
            button.classList.toggle('is-on', on);
            button.querySelector('.mtick').textContent = on ? '✓' : '+';
            button.lastElementChild.textContent = on ? 'Seçimi kaldır' : (variant ? 'Varyantı seç' : 'Tümünü seç');
            if (variant) button.value = on ? '-1' : cell.dataset.tariffBand;
            else button.form.elements.namedItem('action').value = on ? 'deselect' : 'select';
          }
        }

        function showVariant(variant, band, price) {
          showBand(variant, band, true);
          const status = variant.querySelector('.tariff-variant-status');
          status.hidden = !price;
          status.textContent = price ? (band === 0 ? 'Manuel · ' : 'Seçili · ') + price : '';
        }

        document.querySelectorAll('.tariff-comparison form.mband-form').forEach(form => {
          form.addEventListener('submit', async event => {
            if (typeof window.fetch !== 'function') return;
            event.preventDefault();
            const row = form.closest('.mrow');
            if (row.dataset.pending) return;
            const button = event.submitter || form.querySelector('.mselect-btn');
            const payload = new FormData(form);
            if (button.name) payload.append(button.name, button.value);
            payload.append('ajax', '1');
            row.dataset.pending = '1';
            button.disabled = true;
            selectionError.hidden = true;
            try {
              const response = await fetch(form.getAttribute('action'), { method: 'POST', body: payload, credentials: 'same-origin' });
              const data = await response.json();
              if (!response.ok || !data.ok || !data.product) throw new Error('Tarife seçimi kaydedilemedi');
              const product = data.product;
              const activeBand = product.total > 0 && product.selected === product.total ? product.band : null;
              showBand(row.querySelector('.tariff-product-row'), activeBand, false);
              const badge = row.querySelector('.m-selbadge .badge');
              badge.hidden = !product.label;
              badge.classList.toggle('ok', activeBand !== null);
              badge.classList.toggle('warn', activeBand === null);
              badge.textContent = product.label || '';
              row.querySelector('.mmanual-sel').hidden = activeBand !== 0;
              if (data.kind === 'variant') {
                showVariant(form.closest('.vrow2'), data.band, data.price_text);
              } else {
                const band = Number(payload.get('band'));
                for (const variant of row.querySelectorAll('.vrow2')) {
                  const cell = variant.querySelector('[data-tariff-band="' + band + '"]');
                  const price = data.selected && cell ? cell.dataset.tariffPrice : '';
                  showVariant(variant, price ? band : null, price);
                }
              }
              count.textContent = data.total + ' varyant seçili';
              exportButton.disabled = data.total === 0;
              clearForm.hidden = data.total === 0;
            } catch (error) {
              selectionError.textContent = 'Seçim güncellenemedi. Sayfayı yenileyip tekrar dene.';
              selectionError.hidden = false;
            } finally {
              button.disabled = false;
              delete row.dataset.pending;
            }
          });
        });
      })();
    </script>
    <?php
    echo how_modal_js();
    app_layout_end();
}

/** Oluşturulan Excel'i indirir. */
function app_promo_tariff_download(PDO $db): void {
    $uid = app_require_user();
    app_require_feature('export.excel');
    covisca_session_start();
    $name = (string)($_GET['f'] ?? '');
    if ($name === '' || !preg_match('/^covisca-komisyon-' . $uid . '-\d{14}\.xlsx$/', $name)) {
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
