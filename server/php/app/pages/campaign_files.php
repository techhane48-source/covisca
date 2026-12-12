<?php
declare(strict_types=1);

/*
 * covisca — Kampanya Excel ekranları.
 *   /panel/promosyon/avantajli-teklifler  → Avantajlı Teklifler
 *   /panel/promosyon/sepet-kampanyalari   → Sepet Kampanyaları
 *
 * Akış (melontik birebir):
 *  1) Trendyol kampanya ekranından indirilen Excel yüklenir.
 *  2) Sütunlar otomatik tanınır (barkod / fiyat / seçim).
 *  3) Kampanya fiyatındaki kâr hesaplanır; filtre + seçim yapılır.
 *  4) "Seçimlerimi Kaydet ve İndir" → ORİJİNAL dosya kopyalanır, yalnızca
 *     seçim sütunu doldurulur (Trendyol formatı bozulmaz).
 */

require_once __DIR__ . '/../layout.php';
require_once __DIR__ . '/../../lib/campaign_excel.php';
require_once __DIR__ . '/../../lib/settings.php';
require_once __DIR__ . '/../../lib/cargo.php';
require_once __DIR__ . '/../../lib/xlsx.php';
require_once __DIR__ . '/../../lib/how_modal.php';
require_once __DIR__ . '/../../lib/prodphoto.php';

function campaign_files_base(string $type): string {
    return $type === 'basket' ? '/panel/promosyon/sepet-kampanyalari' : '/panel/promosyon/avantajli-teklifler';
}

function campaign_files_label(string $type): string {
    return $type === 'basket' ? 'Sepet Kampanyaları' : 'Avantajlı Teklifler';
}

function campaign_files_current(PDO $db, int $uid, string $type): ?array {
    $st = $db->prepare("SELECT * FROM promo_uploads WHERE user_id = ? AND file_type = ? AND is_active = 1 ORDER BY id DESC LIMIT 1");
    $st->execute([$uid, $type]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ?: null;
}

function campaign_files_rows(PDO $db, int $uploadId): array {
    $st = $db->prepare('SELECT * FROM campaign_file_rows WHERE upload_id = ? ORDER BY row_no');
    $st->execute([$uploadId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

function campaign_files_meta(?array $upload): array {
    if (!$upload) return [];
    $j = json_decode((string)($upload['headers_json'] ?? ''), true);
    return is_array($j) ? $j : [];
}

/** Kampanya fiyatı için varsayılan sütun: "kampanya/teklif/indirim" içeren, yoksa son fiyat sütunu. */

function app_campaign_files_page(PDO $db, string $type = 'offers'): void {
    $uid = app_require_user();
    app_require_feature('promo.tools');
    $type = $type === 'basket' ? 'basket' : 'offers';
    $base = campaign_files_base($type);
    $label = campaign_files_label($type);
    $settings = settings_get($db, $uid);

    /* ---- Yükleme ---- */
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_POST['action'] ?? '') === 'upload') {
        if (!csrf_valid($_POST['_csrf'] ?? null)) {
            flash_set('bad', 'Oturum doğrulaması başarısız.');
            header('Location: ' . $base);
            exit;
        }
        $file = $_FILES['file'] ?? null;
        if (!$file || ($file['error'] ?? 1) !== 0 || !is_uploaded_file((string)$file['tmp_name'])) {
            flash_set('bad', 'Dosya yüklenemedi.');
            header('Location: ' . $base);
            exit;
        }
        try {
            $rows = xlsx_read_rows((string)$file['tmp_name']);
        } catch (Throwable $e) {
            flash_set('bad', 'Excel okunamadı: ' . $e->getMessage());
            header('Location: ' . $base);
            exit;
        }
        $map = campaign_excel_detect($rows);
        if (($map['header_row'] ?? -1) < 0 || ($map['barcode'] ?? null) === null) {
            flash_set('bad', 'Başlık satırı / Barkod sütunu bulunamadı. Trendyol kampanya Excel\'ini yükleyin.');
            header('Location: ' . $base);
            exit;
        }
        $priceCol = (int)($_POST['price_col'] ?? -1);
        if ($priceCol < 0 || !isset($map['price_cols'][$priceCol])) $priceCol = campaign_files_default_price_col($map);
        $baseCol = $map['base'] ?? null;
        $normalized = campaign_excel_rows($rows, $map, $priceCol);
        if ($normalized === []) {
            flash_set('bad', 'Dosyada barkodlu satır bulunamadı.');
            header('Location: ' . $base);
            exit;
        }

        // Orijinal dosyayı sakla (dışa aktarımda şablon olarak kullanılır).
        $dir = covisca_data_dir() . '/uploads';
        if (!is_dir($dir)) @mkdir($dir, 0775, true);
        $stored = $dir . '/kampanya-' . $type . '-' . $uid . '-' . date('Ymd-His') . '-' . bin2hex(random_bytes(3)) . '.xlsx';
        @copy((string)$file['tmp_name'], $stored);

        $db->beginTransaction();
        try {
            $db->prepare('UPDATE promo_uploads SET is_active = 0 WHERE user_id = ? AND file_type = ?')->execute([$uid, $type]);
            $ins = $db->prepare(
                "INSERT INTO promo_uploads (user_id, marketplace, file_type, file_name, row_count, error_count, is_active, source_path, price_col, headers_json)
                 VALUES (?, 'trendyol', ?, ?, ?, 0, 1, ?, ?, ?)"
            );
            $ins->execute([
                $uid, $type, (string)($file['name'] ?? 'kampanya.xlsx'), count($normalized),
                is_file($stored) ? $stored : null, $priceCol,
                json_encode(['map' => $map, 'price_col' => $priceCol], JSON_UNESCAPED_UNICODE),
            ]);
            $uploadId = (int)$db->lastInsertId();
            $rowIns = $db->prepare(
                'INSERT INTO campaign_file_rows (upload_id, user_id, row_no, product_id, barcode, title, brand, model_code, price, base_price, join_value)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?)'
            );
            $baseVals = [];
            $headerIdx = (int)$map['header_row'];
            foreach ($normalized as $r) {
                $basePrice = null;
                if ($baseCol !== null) {
                    $excelRow = $rows[$r['row_no'] - 1] ?? [];
                    $basePrice = campaign_parse_price((string)($excelRow[$baseCol] ?? ''));
                }
                $rowIns->execute([
                    $uploadId, $uid, $r['row_no'], $r['product_id'], $r['barcode'], $r['title'], $r['brand'],
                    $r['model_code'], $r['price'], $basePrice, $r['join_value'],
                ]);
            }
            $db->commit();
        } catch (Throwable $e) {
            $db->rollBack();
            flash_set('bad', 'Kayıt hatası: ' . $e->getMessage());
            header('Location: ' . $base);
            exit;
        }
        flash_set('ok', count($normalized) . ' ürün yüklendi · fiyat sütunu: ' . (string)($map['price_cols'][$priceCol] ?? '—'));
        header('Location: ' . $base);
        exit;
    }

    /* ---- Dışa aktarım ---- */
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_POST['action'] ?? '') === 'export') {
        app_require_feature('export.excel');
        if (!csrf_valid($_POST['_csrf'] ?? null)) {
            flash_set('bad', 'Oturum doğrulaması başarısız.');
            header('Location: ' . $base);
            exit;
        }
        $upload = campaign_files_current($db, $uid, $type);
        if (!$upload) {
            flash_set('bad', 'Önce Excel yükleyin.');
            header('Location: ' . $base);
            exit;
        }
        $meta = campaign_files_meta($upload);
        $map = $meta['map'] ?? [];
        $src = (string)($upload['source_path'] ?? '');
        if (!is_file($src)) {
            flash_set('bad', 'Kaynak dosya bulunamadı. Excel\'i tekrar yükleyin.');
            header('Location: ' . $base);
            exit;
        }
        $joinCol = $map['join'] ?? null;
        $selected = [];
        foreach ((array)($_POST['pick'] ?? []) as $rn) $selected[(int)$rn] = true;

        $values = [];
        foreach (campaign_files_rows($db, (int)$upload['id']) as $r) {
            if (isset($selected[(int)$r['row_no']])) $values[(int)$r['row_no']] = 'Evet';
        }
        if ($values === []) {
            flash_set('bad', 'Hiç ürün seçilmedi.');
            header('Location: ' . $base);
            exit;
        }

        $dir = covisca_data_dir() . '/exports';
        if (!is_dir($dir)) @mkdir($dir, 0775, true);
        $out = $dir . '/kampanya-' . $type . '-' . $uid . '-' . date('Ymd-His') . '.xlsx';

        if ($joinCol === null) {
            // Seçim sütunu yoksa en sağdaki başlıktan sonra yeni sütun aç.
            $labels = $map['labels'] ?? [];
            $nextCol = $labels ? (max(array_keys($labels)) + 1) : 0;
            $headerRow = (int)($map['header_row'] ?? 0) + 1;
            $values[$headerRow] = 'Kampanyaya Dahil Edilsin Mi?';
            $joinCol = $nextCol;
        }
        $ok = campaign_export_selection($src, $out, (int)$joinCol, (int)($map['header_row'] ?? 0) + 1, $values);
        if (!$ok || !is_file($out)) {
            flash_set('bad', 'Dosya oluşturulamadı.');
            header('Location: ' . $base);
            exit;
        }
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $label . ' - ' . basename((string)$upload['file_name']) . '"');
        header('Content-Length: ' . (string)filesize($out));
        readfile($out);
        exit;
    }

    /* ---- Görünüm ---- */
    $upload = campaign_files_current($db, $uid, $type);
    $rows = $upload ? campaign_files_rows($db, (int)$upload['id']) : [];
    $meta = campaign_files_meta($upload);
    $map = $meta['map'] ?? [];
    $priceCol = (int)($upload['price_col'] ?? ($meta['price_col'] ?? -1));
    $priceLabel = (string)($map['price_cols'][$priceCol] ?? '—');

    $q = trim((string)($_GET['q'] ?? ''));
    $brand = trim((string)($_GET['marka'] ?? ''));
    $minStock = trim((string)($_GET['min_stok'] ?? ''));
    $maxStock = trim((string)($_GET['max_stok'] ?? ''));
    $minPrice = trim((string)($_GET['min_fiyat'] ?? ''));
    $maxPrice = trim((string)($_GET['max_fiyat'] ?? ''));

    $products = discount_product_lookup($db, $uid);
    $rates = cargo_rates_load($db, $uid, 'trendyol');

    $view = [];
    $summary = ['n' => 0, 'profit' => 0.0, 'neg' => 0, 'missing' => 0];
    $brands = [];
    foreach ($rows as $r) {
        $b = (string)$r['brand'];
        if ($b !== '') $brands[$b] = true;
        if ($q !== '') {
            $hay = mb_strtolower((string)$r['barcode'] . ' ' . (string)$r['title'] . ' ' . $b, 'UTF-8');
            if (mb_stripos($hay, mb_strtolower($q, 'UTF-8')) === false) continue;
        }
        if ($brand !== '' && $b !== $brand) continue;

        $p = $products[(string)$r['barcode']] ?? null;
        if ($minStock !== '' && ($p === null || (float)($p['stock'] ?? 0) < (float)$minStock)) continue;
        if ($maxStock !== '' && ($p === null || (float)($p['stock'] ?? 0) > (float)$maxStock)) continue;

        $campaignPrice = $r['price'] !== null ? (float)$r['price'] : null;
        $basePrice = $r['base_price'] !== null ? (float)$r['base_price'] : ($p !== null && $p['price'] !== null ? (float)$p['price'] : null);
        if ($campaignPrice === null) { $summary['missing']++; continue; }
        if ($minPrice !== '' && $campaignPrice < (float)$minPrice) continue;
        if ($maxPrice !== '' && $campaignPrice > (float)$maxPrice) continue;

        $calc = null;
        if ($p !== null && $p['cost'] !== null && (float)$p['cost'] > 0) {
            $list = $basePrice !== null && $basePrice > 0 ? $basePrice : $campaignPrice;
            if ($campaignPrice > $list) $list = $campaignPrice;
            $calc = discount_profit($list, $campaignPrice, $p, $settings, null, $rates);
            $summary['profit'] += (float)$calc['profit'];
            if ((float)$calc['profit'] < 0) $summary['neg']++;
        } else {
            $summary['missing']++;
        }
        $summary['n']++;
        $view[] = ['row' => $r, 'product' => $p, 'calc' => $calc, 'campaign_price' => $campaignPrice, 'base_price' => $basePrice];
    }
    usort($view, static function ($a, $b) {
        $pa = $a['calc']['profit'] ?? PHP_FLOAT_MAX;
        $pb = $b['calc']['profit'] ?? PHP_FLOAT_MAX;
        return $pa <=> $pb;
    });
    $brands = array_keys($brands);
    sort($brands);

    $email = app_user_email($db, $uid);
    app_layout_start($label, $base, ['email' => $email]);
    app_page_head($label, $upload
        ? view_e((string)$upload['file_name']) . ' · ' . count($rows) . ' ürün · kampanya fiyatı: ' . view_e($priceLabel)
        : 'Trendyol kampanya Excel\'ini yükleyin');
    ?>
    <div class="info-banner"><span>ℹ</span><span>Kargo tutarı, ürün ayarlarınızdaki desi ve teslimat tipiyle tahmini hesaplanır. Gerçek siparişte pazaryerinin bildirdiği desi ve kargo faturası farklı olabilir.</span><a href="/panel/urunler" style="margin-left:auto">Ürün ayarlarında desiyi düzenle ›</a></div>

    <div class="card" style="margin-bottom:14px">
      <div class="card-head"><h3><?= view_e($label) ?> Excel Dosyası Yükle</h3></div>
      <form method="post" action="<?= view_e($base) ?>" enctype="multipart/form-data" style="display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap;padding:12px 14px">
        <input type="hidden" name="_csrf" value="<?= view_e(csrf_token()) ?>">
        <input type="hidden" name="action" value="upload">
        <div class="field" style="margin:0;min-width:260px">
          <label for="file">Excel (.xlsx)</label>
          <input class="input" type="file" id="file" name="file" accept=".xlsx" required>
        </div>
        <button class="btn" type="submit">Yükle</button>
        <?php if ($rows): ?>
          <a class="btn btn-ghost" href="<?= view_e($base) ?>?temizle=0">Yenile</a>
        <?php endif; ?>
      </form>
      <div class="hint" style="padding:0 14px 12px">
        Trendyol kampanya ekranındaki “Excel ile Toplu İşlem / Excel Oluştur” ile indirdiğiniz dosyayı yükleyin.
        Sütunlar otomatik tanınır; seçtiğiniz ürünler aynı dosya biçiminde geri indirilir.
      </div>
    </div>

    <?php if ($upload): ?>
    <div class="kpi-grid" style="grid-template-columns:repeat(3,minmax(0,1fr))">
      <div class="kpi is-hero">
        <div class="kpi-label">Listelenen ürün</div>
        <div class="kpi-value"><?= $summary['n'] ?></div>
        <div class="kpi-foot"><?= $summary['neg'] ?> ürün zararda</div>
      </div>
      <div class="kpi">
        <div class="kpi-label">Toplam kâr</div>
        <div class="kpi-value"><?= view_money($summary['profit']) ?></div>
        <div class="kpi-foot">kampanya fiyatıyla</div>
      </div>
      <div class="kpi">
        <div class="kpi-label">Maliyeti eksik</div>
        <div class="kpi-value"><?= $summary['missing'] ?></div>
        <div class="kpi-foot">kâr hesaplanamadı</div>
      </div>
    </div>

    <form class="card" method="get" action="<?= view_e($base) ?>" style="display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap;margin-bottom:14px">
      <div class="field" style="margin:0;min-width:220px">
        <label for="q">Ürün / barkod</label>
        <input class="input" id="q" name="q" value="<?= view_e($q) ?>" placeholder="Ürün adı veya barkod">
      </div>
      <div class="field" style="margin:0">
        <label for="marka">Marka</label>
        <select class="input" id="marka" name="marka">
          <option value="">Tümü</option>
          <?php foreach ($brands as $b): ?><option value="<?= view_e($b) ?>" <?= $brand === $b ? 'selected' : '' ?>><?= view_e($b) ?></option><?php endforeach; ?>
        </select>
      </div>
      <div class="field" style="margin:0;width:110px">
        <label for="min_stok">Min stok</label>
        <input class="input" id="min_stok" name="min_stok" value="<?= view_e($minStock) ?>">
      </div>
      <div class="field" style="margin:0;width:110px">
        <label for="max_stok">Max stok</label>
        <input class="input" id="max_stok" name="max_stok" value="<?= view_e($maxStock) ?>">
      </div>
      <div class="field" style="margin:0;width:110px">
        <label for="min_fiyat">Min fiyat</label>
        <input class="input" id="min_fiyat" name="min_fiyat" value="<?= view_e($minPrice) ?>">
      </div>
      <div class="field" style="margin:0;width:110px">
        <label for="max_fiyat">Max fiyat</label>
        <input class="input" id="max_fiyat" name="max_fiyat" value="<?= view_e($maxPrice) ?>">
      </div>
      <button class="btn" type="submit">Filtrele</button>
      <a class="btn btn-ghost" href="<?= view_e($base) ?>">Temizle</a>
    </form>

    <form method="post" action="<?= view_e($base) ?>">
      <input type="hidden" name="_csrf" value="<?= view_e(csrf_token()) ?>">
      <input type="hidden" name="action" value="export">
      <div class="mcard">
        <div class="mtitle"><span><?= view_e($label) ?> Kârlılık Analizi</span>
          <span class="small muted"><?= $summary['n'] ?> kayıt</span>
          <div class="mzoom"><button type="button" class="mzoom-btn" data-zoom="0.85">A−</button><span class="mzoom-val" id="zoom-label">100%</span><button type="button" class="mzoom-btn" data-zoom="1">A+</button></div>
          <label class="small muted" style="display:flex;align-items:center;gap:6px;margin-left:auto">
            <input type="checkbox" id="campAll"> Tümünü seç
          </label>
          <button class="btn-ghost btn-sm" type="button" id="campBulk">Toplu Seçim ▾</button>
          <button class="btn" type="submit">Seçimlerimi Kaydet ve İndir</button>
        </div>
        <?php $cImgMap = products_image_map($db, $uid, 'trendyol', array_map(static fn($v) => (string)$v['row']['barcode'], $view)); ?>
        <div class="cards-wrap" id="cardsWrap">
          <div class="thead" style="grid-template-columns:86px minmax(230px,1.3fr) repeat(4,minmax(150px,1fr)) 108px">
            <div>Seçim</div><div>Ürün</div>
            <div class="c">Baz Fiyat</div><div class="c">Kampanya Fiyatı</div><div class="c">Komisyon + Kargo</div><div class="c">Net Kâr</div>
            <div>Durum</div>
          </div>
          <?php if (!$view): ?><div class="empty">Filtreye uyan ürün yok.</div><?php endif; ?>
          <?php foreach ($view as $v): $r = $v['row']; $c = $v['calc']; $neg = $c !== null && (float)$c['profit'] < 0; ?>
            <div class="pcard mrow" id="cp-<?= (int)$r['row_no'] ?>">
              <div class="prow" style="grid-template-columns:86px minmax(230px,1.3fr) repeat(4,minmax(150px,1fr)) 108px">
                <div class="cvar">
                  <input type="checkbox" class="camp-pick" name="pick[]" value="<?= (int)$r['row_no'] ?>" style="width:18px;height:18px">
                </div>
                <div class="cprod">
                  <div class="pcell"><?= prod_img($cImgMap[(string)$r['barcode']] ?? '', mb_substr((string)$r['title'], 0, 1)) ?><div>
                  <div class="mprod-title"><?= view_e((string)$r['title']) ?></div>
                  <div class="mprod-meta mono"><?= view_e((string)$r['barcode']) ?></div>
                  <div class="mprod-meta"><?= view_e((string)$r['brand'] !== '' ? (string)$r['brand'] : '—') ?><?= $v['product'] !== null && $v['product']['stock'] !== null ? ' · Stok: ' . number_format((float)$v['product']['stock'], 0, ',', '.') : '' ?></div>
                  </div></div>
                  <?php if ($c === null): ?><span class="badge warn" style="margin-top:4px">maliyet yok</span><?php endif; ?>
                </div>
                <div class="bgrid" style="grid-column:3 / span 4;grid-template-columns:repeat(4,minmax(0,1fr))">
                  <div class="bcell">
                    <div class="brange">Baz fiyat</div>
                    <div class="bd-price"><?= $v['base_price'] !== null ? view_money((float)$v['base_price']) : '—' ?></div>
                  </div>
                  <div class="bcell">
                    <div class="brange">Kampanya fiyatı</div>
                    <div class="bd-price"><?= view_money((float)$v['campaign_price']) ?></div>
                  </div>
                  <div class="bcell">
                    <div class="brange">Komisyon + kargo</div>
                    <div class="bd-price"><?= $c ? view_money((float)$c['commission'] + (float)$c['cargo']) : '—' ?></div>
                    <div class="bd-sub"><?= $c ? 'komisyon ' . view_money((float)$c['commission']) . ' · kargo ' . view_money((float)$c['cargo']) : '' ?></div>
                  </div>
                  <div class="bcell">
                    <div class="brange">Net kâr</div>
                    <?php if ($c !== null): ?>
                      <div class="bd-profit num <?= $neg ? 'neg' : 'pos' ?>"><?= view_money((float)$c['profit']) ?> <span class="bmarj">marj <?= view_pct((float)$c['margin']) ?></span></div>
                      <?= how_button(['price' => (float)$v['campaign_price'], 'cost' => (float)$c['cost'], 'cargo' => (float)$c['cargo'], 'kom' => (float)$c['commission'], 'stopaj' => (float)$c['stopaj'], 'kdv' => (float)$c['net_kdv'], 'hizmet' => (float)$c['service'], 'kar' => (float)$c['profit'], 'title' => (string)$r['title'], 'size' => (string)$r['barcode'], 'foto' => (string)($cImgMap[(string)$r['barcode']] ?? ''), 'lab' => 'Kampanya net kârı']) ?>
                    <?php else: ?><div class="mband-empty">maliyet yok</div><?php endif; ?>
                  </div>
                </div>
                <div class="cman">
                  <?php if ($c === null): ?><span class="badge warn">maliyet yok</span>
                  <?php elseif ($neg): ?><span class="badge bad">Zararda</span>
                  <?php else: ?><span class="badge ok">Kârlı</span><?php endif; ?>
                </div>
              </div>
            </div>
          <?php endforeach; ?>
        </div>
      </div>
    </form>
    <script>
    (function () {
      var all = document.getElementById('campAll');
      if (all) all.addEventListener('change', function () {
        document.querySelectorAll('input.camp-pick').forEach(function (b) { b.checked = all.checked; });
      });
      var bulk = document.getElementById('campBulk');
      if (bulk) bulk.addEventListener('click', function () {
        var boxes = document.querySelectorAll('input.camp-pick');
        var allChecked = Array.prototype.every.call(boxes, function (b) { return b.checked; });
        boxes.forEach(function (b) { b.checked = !allChecked; });
        if (all) all.checked = !allChecked;
      });
      var table = document.getElementById('cardsWrap');
      var label = document.getElementById('zoom-label');
      document.querySelectorAll('[data-zoom]').forEach(function (b) {
        b.addEventListener('click', function () {
          var z = parseFloat(b.getAttribute('data-zoom')) || 1;
          if (table) table.style.fontSize = (z * 100) + '%';
          if (label) label.textContent = Math.round(z * 100) + '%';
        });
      });
    })();
    </script>
    <?php echo how_modal_html(); echo how_modal_js(); ?>
    <?php else: ?>
      <div class="card"><div class="hint" style="padding:20px">Henüz Excel yüklenmedi. Yukarıdan Trendyol kampanya dosyanı yükle.</div></div>
    <?php endif; ?>

    <?php
    app_layout_end();
}
