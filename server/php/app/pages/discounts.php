<?php
declare(strict_types=1);

/*
 * covisca — İndirimler: Trendyol "İndirim Excel"i yükle → kârlılık → seç → aynı biçimde indir.
 * Melontik ile aynı akış ve aynı kâr formülü (lib/discounts.php).
 */

require_once __DIR__ . '/../layout.php';
require_once __DIR__ . '/../../lib/discounts.php';
require_once __DIR__ . '/../../lib/settings.php';
require_once __DIR__ . '/../../lib/xlsx.php';
require_once __DIR__ . '/../../lib/xlsx_write.php';
require_once __DIR__ . '/../../lib/prodphoto.php';
require_once __DIR__ . '/../../lib/how_modal.php';

function discounts_base(): string {
    return '/panel/promosyon/indirimler';
}

/** Güncel (aktif) yüklemeyi getirir. */
function discount_current_upload(PDO $db, int $uid): ?array {
    $st = $db->prepare("SELECT * FROM promo_uploads WHERE user_id = ? AND file_type = 'promotion_discount' AND is_active = 1 ORDER BY id DESC LIMIT 1");
    $st->execute([$uid]);
    $u = $st->fetch(PDO::FETCH_ASSOC);
    return $u ?: null;
}

function discount_rows(PDO $db, int $uploadId): array {
    $st = $db->prepare('SELECT * FROM promo_discount WHERE upload_id = ? ORDER BY product_id, row_no');
    $st->execute([$uploadId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** İndirim türüne göre indirimli fiyat. */
function discount_price_for(float $price, string $type, float $value): float {
    switch ($type) {
        case 'fixed_item_discount':
        case 'fixed_cart_discount':
            return max(0.01, $price - $value);
        default: // percentage_* 
            return max(0.01, $price * (1 - $value / 100));
    }
}

function discount_type_label(string $t): string {
    return [
        'percentage_item_discount' => 'Ürüne % İndirim',
        'fixed_item_discount' => 'Ürüne TL İndirim',
        'percentage_cart_discount' => 'Sepete % İndirim',
        'fixed_cart_discount' => 'Sepete TL İndirim',
    ][$t] ?? $t;
}

/** Excel'e yazılacak fiyat biçimi: "1.234,56 ₺" (Trendyol şablonuyla aynı). */
function discount_price_text(float $p): string {
    $int = abs($p - round($p)) < 0.005;
    return number_format($p, $int ? 0 : 2, ',', '.') . ' ₺';
}

function app_discounts_page(PDO $db): void {
    $uid = app_require_user();
    app_require_feature('promo.tools');
    $base = discounts_base();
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
        $parsed = discount_parse_rows($rows);
        if (!$parsed['rows']) {
            flash_set('bad', $parsed['errors'] ? implode(' · ', array_slice($parsed['errors'], 0, 3)) : 'Satır bulunamadı.');
            header('Location: ' . $base);
            exit;
        }

        $products = discount_product_lookup($db, $uid);
        $name = (string)($file['name'] ?? 'indirim.xlsx');
        $period = (string)($_POST['period'] ?? '30');

        $db->beginTransaction();
        try {
            $db->prepare("UPDATE promo_uploads SET is_active = 0 WHERE user_id = ? AND file_type = 'promotion_discount'")->execute([$uid]);
            $ins = $db->prepare(
                "INSERT INTO promo_uploads (user_id, marketplace, file_type, period_start, period_end, file_name, row_count, error_count, is_active)
                 VALUES (?, 'trendyol', 'promotion_discount', NULL, NULL, ?, ?, ?, 1)"
            );
            $ins->execute([$uid, $name, count($parsed['rows']), count($parsed['errors'])]);
            $uploadId = (int)$db->lastInsertId();

            $rowIns = $db->prepare(
                'INSERT INTO promo_discount (upload_id, user_id, row_no, product_id, title, brand, color, size, barcode, model_code,
                    price, stock, buybox, cost, kdv, cost_vat, desi, commission_rate, joined, selected)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,0)'
            );
            foreach ($parsed['rows'] as $r) {
                $p = $products[$r['barcode']] ?? null;
                $rowIns->execute([
                    $uploadId, $uid, $r['row_no'], $r['product_id'], $r['title'], $r['brand'], $r['color'],
                    $p['size'] ?? '', $r['barcode'], $r['model_code'], $r['price'], null,
                    $r['buybox'],
                    $p['cost'] !== null ? (float)$p['cost'] : null,
                    $p['kdv'] !== null ? (float)$p['kdv'] : 20.0,
                    $p['cost_vat'] !== null ? (float)$p['cost_vat'] : null,
                    $p['desi'] !== null ? (float)$p['desi'] : null,
                    $p['commission_rate'] !== null ? (float)$p['commission_rate'] : null,
                    $r['join'] !== '' ? $r['join'] : 'Hayır',
                ]);
            }
            $db->commit();
        } catch (Throwable $e) {
            $db->rollBack();
            flash_set('bad', 'Kayıt hatası: ' . $e->getMessage());
            header('Location: ' . $base);
            exit;
        }
        $msg = count($parsed['rows']) . ' ürün yüklendi';
        if ($parsed['errors']) $msg .= ' · ' . count($parsed['errors']) . ' satır atlandı';
        flash_set('ok', $msg);
        header('Location: ' . $base . '?period=' . urlencode($period));
        exit;
    }

    /* ---- Dışa aktarma ---- */
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_POST['action'] ?? '') === 'export') {
        if (!csrf_valid($_POST['_csrf'] ?? null)) {
            flash_set('bad', 'Oturum doğrulaması başarısız.');
            header('Location: ' . $base);
            exit;
        }
        $upload = discount_current_upload($db, $uid);
        if (!$upload) {
            flash_set('bad', 'Önce Excel yükleyin.');
            header('Location: ' . $base);
            exit;
        }
        $selected = [];
        foreach ((array)($_POST['pick'] ?? []) as $b) $selected[(string)$b] = true;

        $rows = discount_rows($db, (int)$upload['id']);
        $header = COVISCA_DISCOUNT_FILE_COLUMNS;
        $out = [$header];
        foreach ($rows as $r) {
            $out[] = [
                (string)$r['product_id'],
                (string)$r['title'],
                (string)$r['brand'],
                (string)$r['color'],
                (string)$r['barcode'],
                (string)$r['model_code'],
                discount_price_text((float)$r['price']),
                (string)$r['buybox'],
                isset($selected[(string)$r['barcode']]) ? 'Evet' : 'Hayır',
            ];
        }
        $dir = covisca_data_dir() . '/exports';
        if (!is_dir($dir)) @mkdir($dir, 0775, true);
        $path = $dir . '/indirim-' . $uid . '-' . date('Ymd-His') . '.xlsx';
        xlsx_write($path, $out, 'Ürünler');
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . basename($path) . '"');
        header('Content-Length: ' . (string)filesize($path));
        readfile($path);
        exit;
    }

    /* ---- Görünüm ---- */
    $upload = discount_current_upload($db, $uid);
    $rows = $upload ? discount_rows($db, (int)$upload['id']) : [];

    $type = (string)($_GET['tur'] ?? 'percentage_item_discount');
    if (!in_array($type, ['percentage_item_discount', 'fixed_item_discount', 'percentage_cart_discount', 'fixed_cart_discount'], true)) {
        $type = 'percentage_item_discount';
    }
    $value = (float)str_replace(',', '.', (string)($_GET['deger'] ?? '5'));
    if ($value <= 0) $value = 5.0;

    $groups = [];
    $totProfit = 0.0; $totPrice = 0.0; $cnt = 0; $noRate = 0;
    $cargoRates = cargo_rates_load($db, $uid, 'trendyol');

    // Melontik İndirimler kargo kuralı: yüklenen ürünlerin ORTALAMA desisi.
    // Ürün (item) indirimlerinde ortalamanın aşağı yuvarlanmış desi tarifesi (TEX),
    // sepet indirimlerinde kişisel anlaşma kullanılır.
    $desiSum = 0.0; $desiN = 0;
    foreach ($rows as $r0) {
        if ($r0['desi'] !== null && (float)$r0['desi'] > 0) { $desiSum += (float)$r0['desi']; $desiN++; }
    }
    $avgDesi = $desiN > 0 ? $desiSum / $desiN : 0.0;
    $isItemCampaign = str_contains($type, 'item');
    $cargoOverride = null;
    if ($avgDesi > 0) {
        $cargoOverride = $isItemCampaign
            ? (float)cargo_fee_from_desi(max(1.0, floor($avgDesi)), 'TEX')['fee']
            : (float)cargo_fee_estimate($avgDesi, 0.0, null, $cargoRates)['fee'];
    }
    foreach ($rows as $r) {
        $pid = (string)($r['product_id'] !== '' ? $r['product_id'] : $r['barcode']);
        // Komisyon oranı: tarife bandı → ürünün Trendyol komisyon oranı.
        $rr = discount_resolve_rate($db, $uid, (string)$r['barcode'], (float)$r['price'],
            $r['commission_rate'] !== null ? (float)$r['commission_rate'] : null);
        $prod = [
            'cost' => $r['cost'], 'kdv' => $r['kdv'], 'cost_vat' => $r['cost_vat'],
            'desi' => $r['desi'],
            'commission_rate' => $rr['rate'],
        ];
        $discounted = discount_price_for((float)$r['price'], $type, $value);
        $calc = null;
        $be = null;
        if ($rr['rate'] !== null) {
            $calc = discount_profit((float)$r['price'], $discounted, $prod, $settings, $cargoOverride);
            if ($r['cost'] !== null && (float)$r['cost'] > 0) {
                $be = discount_break_even((float)$r['price'], $prod, $settings, $cargoOverride);
            }
        } else {
            $noRate++;
        }
        $r['discounted'] = $discounted;
        $r['calc'] = $calc;
        $r['break_even'] = $be;
        $r['rate'] = $rr['rate'];
        $r['rate_source'] = $rr['source'];
        if (!isset($groups[$pid])) {
            $groups[$pid] = ['product_id' => $pid, 'title' => $r['title'], 'brand' => $r['brand'], 'model_code' => $r['model_code'], 'items' => []];
        }
        $groups[$pid]['items'][] = $r;
        if ($r['cost'] !== null && $calc !== null) { $totProfit += $calc['profit']; $totPrice += $discounted; $cnt++; }
    }

    $email = app_user_email($db, $uid);
    app_layout_start('İndirimler', $base, ['email' => $email]);
    app_page_head('İndirimler', $upload
        ? view_date((string)$upload['created_at']) . ' · ' . (int)$upload['row_count'] . ' ürün · ' . count($groups) . ' ürün kartı'
        : 'Trendyol İndirim Excel dosyanızı yükleyin');
    ?>
    <div class="info-banner"><span>ℹ</span><span>Kargo tutarı, ürün ayarlarınızdaki desi ve teslimat tipiyle tahmini hesaplanır. Gerçek siparişte pazaryerinin bildirdiği desi ve kargo faturası farklı olabilir.</span><a href="/panel/urunler" style="margin-left:auto">Ürün ayarlarında desiyi düzenle ›</a></div>

    <div class="card" style="margin-bottom:14px">
      <form method="post" enctype="multipart/form-data" action="<?= view_e($base) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="upload">
        <div style="display:flex;gap:12px;align-items:flex-end;flex-wrap:wrap">
          <div class="field" style="margin:0;min-width:320px;flex:1">
            <label for="file">Trendyol İndirim Excel (Ürünler.xlsx)</label>
            <input class="input" id="file" type="file" name="file" accept=".xlsx" required>
          </div>
          <button class="btn" type="submit">Yükle</button>
        </div>
        <p class="muted" style="margin:8px 0 0">Beklenen sütunlar: Trendyol Ürün ID · Ürün Bilgisi · Marka · Renk · Barkod · Model Kodu · Güncel Satış Fiyatı · Buybox · Kampayaya Dahil Edilsin Mi?</p>
      </form>
    </div>

    <?php if ($upload): ?>
    <form class="card" method="get" action="<?= view_e($base) ?>" style="display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap;margin-bottom:14px">
      <div class="field" style="margin:0;min-width:260px">
        <label for="tur">İndirim türü</label>
        <select class="input" id="tur" name="tur">
          <?php foreach (['percentage_item_discount' => 'Ürüne % İndirim', 'fixed_item_discount' => 'Ürüne TL İndirim', 'percentage_cart_discount' => 'Sepete % İndirim', 'fixed_cart_discount' => 'Sepete TL İndirim'] as $k => $lab): ?>
            <option value="<?= view_e($k) ?>" <?= $type === $k ? 'selected' : '' ?>><?= view_e($lab) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="field" style="margin:0;width:160px">
        <label for="deger">İndirim <?= str_contains($type, 'percentage') ? '(%)' : '(₺)' ?></label>
        <input class="input" id="deger" name="deger" value="<?= view_e((string)$value) ?>">
      </div>
      <button class="btn" type="submit">Hesapla</button>
    </form>
    <p class="muted" style="margin:-6px 0 12px">Komisyon, güncel (indirim öncesi) satış fiyatının <strong>komisyon tarifesi bandı</strong> oranıyla hesaplanır; tarife yoksa ürünün Trendyol komisyon oranı kullanılır.</p>

    <div class="kpi-grid">
      <div class="kpi"><div class="kpi-label">Toplam kâr (maliyetli)</div><div class="kpi-value"><?= view_money($totProfit) ?></div><div class="kpi-foot"><?= $cnt ?> varyant</div></div>
      <div class="kpi"><div class="kpi-label">İndirimli ciro</div><div class="kpi-value"><?= view_money($totPrice) ?></div></div>
      <div class="kpi"><div class="kpi-label">İndirim</div><div class="kpi-value"><?= $type && str_contains($type, 'percentage') ? view_e((string)$value) . '%' : view_money($value) ?></div></div>
      <div class="kpi"><div class="kpi-label">Ürün kartı</div><div class="kpi-value"><?= count($groups) ?></div></div>
    </div>
    <?php if ($noRate > 0): ?>
      <div class="card" style="padding:12px 14px;margin-bottom:12px;border-left:4px solid #E8A33D">
        <strong><?= (int)$noRate ?> üründe komisyon oranı bulunamadı.</strong>
        Bu ürünlerde ne komisyon tarifesi ne de ürün komisyon oranı var; kâr hesaplanmaz. Ürün Ayarları'ndan komisyon oranını girebilirsin.
      </div>
    <?php endif; ?>

    <form method="post" action="<?= view_e($base) ?>" id="indirimForm">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="export">
      <div class="mcard">
        <div class="mcard-head" style="display:flex;gap:10px;align-items:center;justify-content:space-between;flex-wrap:wrap">
          <strong>İndirimler Kârlılık Analizi</strong>
          <span class="small muted"><?= count($rows) ?> kayıt · <?= count($groups) ?> ürün kartı</span>
          <div class="mzoom"><button type="button" class="mzoom-btn" data-zoom="0.85">A−</button><span class="mzoom-val" id="zoom-label">100%</span><button type="button" class="mzoom-btn" data-zoom="1">A+</button></div>
          <div style="display:flex;gap:8px;align-items:center">
            <select class="input input-sm" id="disc-basis" style="width:auto">
              <option value="margin">Kâr Marjı %</option>
              <option value="ratio">Kâr Oranı %</option>
              <option value="profit">Kâr Tutarı ₺</option>
            </select>
            <input class="input input-sm" id="disc-min" placeholder="Eşik" inputmode="decimal" style="width:82px">
            <button class="btn btn-sm" type="button" id="discThreshold">Eşiğe göre seç</button>
            <button class="btn btn-ghost btn-sm" type="button" id="selectAll">Toplu Seçim ▾</button>
            <button class="btn btn-sm" type="submit">Seçimlerimi Kaydet ve İndir</button>
          </div>
        </div>
        <?php
        $allBc = [];
        foreach ($groups as $gg) { foreach ($gg['items'] as $ii) { $allBc[] = (string)$ii['barcode']; } }
        $imgMap = products_image_map($db, $uid, 'trendyol', $allBc);
        ?>
        <div class="cards-wrap" id="cardsWrap">
          <div class="thead" style="grid-template-columns:86px minmax(230px,1.3fr) repeat(4,minmax(150px,1fr)) 108px">
            <div>Seçim</div><div>Ürün</div>
            <div class="c">Güncel Fiyat</div><div class="c">İndirimli Fiyat</div><div class="c">Başabaş Fiyat</div><div class="c">Kâr Marjı</div>
            <div>İndirim</div>
          </div>
          <?php if (!$rows): ?><div class="empty">Kayıt yok.</div><?php endif; ?>
          <?php foreach ($groups as $g): $first = $g['items'][0]; ?>
            <div class="pcard mrow">
              <div class="prow" style="grid-template-columns:86px minmax(230px,1.3fr) repeat(4,minmax(150px,1fr)) 108px">
                <div class="cvar">
                  <input type="checkbox" class="pick" name="pick[]" value="<?= view_e($first['barcode']) ?>"
                         data-profit="<?= $first['calc'] !== null ? view_e((string)$first['calc']['profit']) : '' ?>"
                         data-margin="<?= $first['calc'] !== null ? view_e((string)$first['calc']['margin']) : '' ?>"
                         data-ratio="<?= $first['calc'] !== null ? view_e((string)$first['calc']['ratio']) : '' ?>"
                         style="width:18px;height:18px">
                  <div class="vtoggle"><?= count($g['items']) ?><span>varyant</span></div>
                </div>
                <div class="cprod">
                  <div class="pcell"><?= prod_img($imgMap[(string)$first['barcode']] ?? '', mb_substr($first['title'] !== '' ? $first['title'] : $first['barcode'], 0, 1)) ?><div>
                  <div class="mprod-title"><?= view_e($first['title'] !== '' ? $first['title'] : $first['barcode']) ?></div>
                  <div class="mprod-meta mono"><?= view_e($first['barcode']) ?><?= $first['size'] !== '' ? ' · ' . view_e($first['size']) : '' ?></div>
                  <div class="mprod-meta">Model: <?= view_e($g['model_code'] !== '' ? $g['model_code'] : '—') ?> · Marka: <?= view_e($g['brand'] !== '' ? $g['brand'] : '—') ?><?= $first['rate'] !== null ? ' · komisyon %' . view_e((string)$first['rate']) : ' · komisyon oranı yok' ?></div>
                  </div></div>
                </div>
                <div class="bgrid" style="grid-column:3 / span 4;grid-template-columns:repeat(4,minmax(0,1fr))">
                  <div class="bcell">
                    <div class="brange">Güncel fiyat</div>
                    <div class="bd-price"><?= view_money((float)$first['price']) ?></div>
                    <div class="bd-sub">komisyon <?= $first['rate'] !== null ? '%' . view_e((string)$first['rate']) : '—' ?></div>
                  </div>
                  <div class="bcell">
                    <div class="brange">İndirimli fiyat</div>
                    <div class="bd-price"><?= view_money((float)$first['discounted']) ?></div>
                    <?php if ($first['calc'] !== null): ?>
                      <div class="bd-profit num <?= $first['calc']['profit'] < 0 ? 'neg' : 'pos' ?>"><?= view_money($first['calc']['profit']) ?> <span class="bmarj">marj <?= view_pct($first['calc']['margin']) ?></span></div>
                      <?= how_button(['price' => (float)$first['discounted'], 'cost' => (float)$first['calc']['cost'], 'cargo' => (float)$first['calc']['cargo'], 'kom' => (float)$first['calc']['commission'], 'stopaj' => (float)$first['calc']['stopaj'], 'kdv' => (float)$first['calc']['net_kdv'], 'hizmet' => (float)$first['calc']['service'], 'kar' => (float)$first['calc']['profit'], 'title' => (string)$first['title'], 'size' => (string)$first['barcode'], 'foto' => (string)($imgMap[(string)$first['barcode']] ?? ''), 'lab' => 'İndirimli net kâr']) ?>
                    <?php else: ?><div class="mband-empty">hesaplanamadı</div><?php endif; ?>
                  </div>
                  <div class="bcell">
                    <div class="brange">İndirim Maksimum Fiyatı</div>
                    <div class="bd-price"><?= $first['break_even'] !== null ? view_money($first['break_even']) : '—' ?></div>
                    <div class="bd-sub">bu fiyatın altına inilmemeli</div>
                  </div>
                  <div class="bcell">
                    <div class="brange">Kâr Marjı / Oranı</div>
                    <div class="bd-price"><?= $first['calc'] !== null ? view_pct($first['calc']['margin']) : '—' ?></div>
                    <div class="bd-sub">oran <?= $first['calc'] !== null ? view_pct($first['calc']['ratio']) : '—' ?></div>
                  </div>
                </div>
                <div class="cman">
                  <div class="kpi-label">İndirim</div>
                  <div class="bd-price" style="font-size:15px;font-weight:800"><?= str_contains($type, 'percentage') ? view_e((string)$value) . '%' : view_money($value) ?></div>
                </div>
              </div>
              <?php foreach ($g['items'] as $it): ?>
                <div class="vrow2">
                  <div class="vrowhead">
                    <span class="mprod-img sm<?= !empty($imgMap[(string)$it['barcode']] ?? '') ? ' has-photo' : '' ?>"><?php if (!empty($imgMap[(string)$it['barcode']] ?? '')): ?><img src="<?= view_e((string)$imgMap[(string)$it['barcode']]) ?>" alt="" loading="lazy" onerror="this.remove()"><?php else: ?>?<?php endif; ?></span>
                    <div class="vheadinfo"><b><?= $it['size'] !== '' ? view_e($it['size']) : view_e($it['barcode']) ?></b><span class="mono"><?= view_e($it['barcode']) ?></span></div>
                    <div class="vprice num"><?= view_money((float)$it['price']) ?> → <?= view_money((float)$it['discounted']) ?></div>
                    <div class="vmatch">komisyon <?= $it['rate'] !== null ? '%' . view_e((string)$it['rate']) : 'yok' ?></div>
                  </div>
                  <div class="bgrid" style="grid-template-columns:repeat(3,minmax(0,1fr))">
                    <div class="bcell">
                      <div class="brange">İndirimli net kâr</div>
                      <?php if ($it['calc'] !== null): ?>
                        <div class="bd-profit num <?= $it['calc']['profit'] < 0 ? 'neg' : 'pos' ?>"><?= view_money($it['calc']['profit']) ?> <span class="bmarj">marj <?= view_pct($it['calc']['margin']) ?></span></div>
                        <?= how_button(['price' => (float)$it['discounted'], 'cost' => (float)$it['calc']['cost'], 'cargo' => (float)$it['calc']['cargo'], 'kom' => (float)$it['calc']['commission'], 'stopaj' => (float)$it['calc']['stopaj'], 'kdv' => (float)$it['calc']['net_kdv'], 'hizmet' => (float)$it['calc']['service'], 'kar' => (float)$it['calc']['profit'], 'title' => (string)$it['title'], 'size' => (string)$it['barcode'], 'foto' => (string)($imgMap[(string)$it['barcode']] ?? ''), 'lab' => 'İndirimli net kâr']) ?>
                      <?php else: ?><div class="mband-empty">hesaplanamadı</div><?php endif; ?>
                    </div>
                    <div class="bcell">
                      <div class="brange">Başabaş fiyat</div>
                      <div class="bd-price"><?= $it['break_even'] !== null ? view_money($it['break_even']) : '—' ?></div>
                    </div>
                    <div class="bcell">
                      <div class="brange">Kâr oranı</div>
                      <div class="bd-price"><?= $it['calc'] !== null ? view_pct($it['calc']['ratio']) : '—' ?></div>
                    </div>
                  </div>
                </div>
              <?php endforeach; ?>
            </div>
          <?php endforeach; ?>
        </div>
      </div>
    </form>
    <script>
      (function () {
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
      document.getElementById('selectAll')?.addEventListener('click', function () {
        var boxes = document.querySelectorAll('input.pick');
        var all = Array.prototype.every.call(boxes, function (b) { return b.checked; });
        boxes.forEach(function (b) { b.checked = !all; });
      });
      document.getElementById('discThreshold')?.addEventListener('click', function () {
        var basis = document.getElementById('disc-basis').value;
        var raw = (document.getElementById('disc-min').value || '').replace(',', '.');
        var min = parseFloat(raw);
        if (isNaN(min)) { alert('Eşik değeri girin.'); return; }
        document.querySelectorAll('input.pick').forEach(function (b) {
          var v = b.getAttribute('data-' + basis);
          b.checked = v !== null && v !== '' && !isNaN(parseFloat(v)) && parseFloat(v) >= min;
        });
      });
    </script>
    <?php else: ?>
      <div class="card" style="padding:26px;text-align:center;color:var(--muted)">Henüz dosya yüklenmedi.</div>
    <?php endif; ?>
    <?php
    echo how_modal_html();
    echo how_modal_js();
    app_layout_end();
}
