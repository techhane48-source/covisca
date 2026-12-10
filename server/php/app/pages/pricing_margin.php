<?php
declare(strict_types=1);

/*
 * covisca — Ürün Fiyatlandırma (hedef kâra göre fiyat) + Kâr Marjı Listesi.
 */

require_once __DIR__ . '/../layout.php';
require_once __DIR__ . '/../../lib/engine.php';
require_once __DIR__ . '/../../lib/cargo.php';
require_once __DIR__ . '/../../lib/products.php';
require_once __DIR__ . '/../../lib/settings.php';
require_once __DIR__ . '/reports.php';

function app_pricing_page(PDO $db): void {
    $uid = app_require_user();
    app_require_feature('promo.tools');
    $mk = 'trendyol';
    $rates = cargo_rates_load($db, $uid, $mk);

    $cost = trim((string)($_GET['cost'] ?? ''));
    $vat = (string)($_GET['kdv'] ?? '20');
    $comm = trim((string)($_GET['komisyon'] ?? '21'));
    $desi = trim((string)($_GET['desi'] ?? ''));
    $cargoIn = trim((string)($_GET['kargo'] ?? ''));
    $delivery = (string)($_GET['teslimat'] ?? 'standart');
    $micro = !empty($_GET['mikro']);
    $mode = (string)($_GET['hedef_tip'] ?? 'marj');
    $settings = settings_get($db, $uid);
    $targetRaw = array_key_exists('hedef', $_GET) ? trim((string)$_GET['hedef']) : calc_format((float)$settings['target_margin']);

    $hasInput = $cost !== '' && $targetRaw !== '';
    $result = null;
    $breakEven = null;
    $cargoUsed = null;
    $cargoSource = '';

    if ($hasInput) {
        $c = (float)str_replace(',', '.', $cost);
        $cargo = $cargoIn !== '' ? (float)str_replace(',', '.', $cargoIn) : 0.0;
        if ($cargoIn === '' && $desi !== '' && (float)str_replace(',', '.', $desi) > 0) {
            $ce = cargo_fee_estimate((float)str_replace(',', '.', $desi), null, null, $rates);
            $cargo = (float)$ce['fee'];
            $cargoSource = (string)$ce['source'];
        }
        $in = [
            'marketplace' => 'trendyol',
            'cost' => $c,
            'commissionRate' => (float)str_replace(',', '.', $comm),
            'shipping' => $cargo,
            'shippingPayer' => 'seller',
            'vatRate' => (float)$vat,
            'microExport' => $micro,
            'sameDay' => $delivery === 'bugun',
        ];
        $target = (float)str_replace(',', '.', $targetRaw);
        if ($mode === 'marj') {
            $r = calc_solve_margin($in, $target);
            $result = $r['found'] ? $r : null;
        } else {
            $r = calc_solve_price($in, $mode === 'oran' ? ['ratioPct' => $target] : ['profit' => $target]);
            $result = $r['found'] ? $r : null;
        }
        $cargoUsed = $cargo;
        $be = calc_break_even($in);
        $breakEven = $be['found'] ? (float)$be['price'] : null;
    }

    $email = app_user_email($db, $uid);
    app_layout_start('Ürün Fiyatlandırma', '/panel/urun-fiyatlandirma', ['email' => $email]);
    app_page_head('Ürün Fiyatlandırma', 'Maliyet, kargo ve komisyondan hedef kâra göre fiyat üretir');
    ?>

    <form class="card" method="get" action="/panel/urun-fiyatlandirma" style="margin-bottom:14px">
      <div style="display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:10px">
        <div class="field" style="margin:0">
          <label for="cost">Ürün maliyeti (KDV dahil)</label>
          <input class="input" id="cost" name="cost" value="<?= view_e($cost) ?>" inputmode="decimal" placeholder="örn. 400">
        </div>
        <div class="field" style="margin:0">
          <label for="kdv">KDV</label>
          <select class="input" id="kdv" name="kdv">
            <?php foreach (['20' => '%20', '10' => '%10', '1' => '%1', '0' => '%0'] as $k => $l): ?>
              <option value="<?= $k ?>" <?= $vat === $k ? 'selected' : '' ?>><?= $l ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="field" style="margin:0">
          <label for="komisyon">Komisyon oranı (%)</label>
          <input class="input" id="komisyon" name="komisyon" value="<?= view_e($comm) ?>" inputmode="decimal">
        </div>
        <div class="field" style="margin:0">
          <label for="teslimat">Teslimat tipi</label>
          <select class="input" id="teslimat" name="teslimat">
            <option value="standart" <?= $delivery === 'standart' ? 'selected' : '' ?>>Standart</option>
            <option value="bugun" <?= $delivery === 'bugun' ? 'selected' : '' ?>>Bugün Kargoda</option>
          </select>
        </div>
        <div class="field" style="margin:0">
          <label for="desi">Desi (kargo tahmini için)</label>
          <input class="input" id="desi" name="desi" value="<?= view_e($desi) ?>" inputmode="decimal" placeholder="örn. 3">
        </div>
        <div class="field" style="margin:0">
          <label for="kargo">Kargo (₺, KDV dahil)</label>
          <input class="input" id="kargo" name="kargo" value="<?= view_e($cargoIn) ?>" inputmode="decimal" placeholder="boşsa desiden">
        </div>
        <div class="field" style="margin:0">
          <label for="hedef_tip">Hedef tipi</label>
          <select class="input" id="hedef_tip" name="hedef_tip">
            <option value="marj" <?= $mode === 'marj' ? 'selected' : '' ?>>Kâr marjı (kâr/satış %)</option>
            <option value="oran" <?= $mode === 'oran' ? 'selected' : '' ?>>Kâr oranı (kâr/maliyet %)</option>
            <option value="tutar" <?= $mode === 'tutar' ? 'selected' : '' ?>>Kâr tutarı (₺)</option>
          </select>
        </div>
        <div class="field" style="margin:0">
          <label for="hedef">Hedef</label>
          <input class="input" id="hedef" name="hedef" value="<?= view_e($targetRaw) ?>" inputmode="decimal" placeholder="örn. 25">
        </div>
        <label class="small" style="display:flex;gap:6px;align-items:center;grid-column:span 4">
          <input type="checkbox" name="mikro" value="1" <?= $micro ? 'checked' : '' ?>> Mikro ihracat (satış KDV %0, %6 uluslararası hizmet bedeli)
        </label>
      </div>
      <div style="margin-top:12px;display:flex;gap:8px">
        <button class="btn" type="submit">Fiyat hesapla</button>
        <a class="btn btn-ghost" href="/panel/urun-fiyatlandirma">Temizle</a>
      </div>
    </form>

    <?php if ($hasInput && $result === null): ?>
      <div class="alert bad">Bu hedefe ulaşan bir fiyat bulunamadı (hedef çok yüksek olabilir).</div>
    <?php endif; ?>

    <?php if ($result !== null): $r = $result['result']; ?>
      <div class="card" style="margin-bottom:14px">
        <div class="card-head"><h3>Sonuç</h3>
          <span style="margin-left:auto" class="small muted">Kargo: <?= view_money((float)$cargoUsed) ?><?= $cargoSource !== '' ? ' · ' . view_e($cargoSource) : '' ?></span>
        </div>
        <div class="kpi-grid" style="grid-template-columns:repeat(3,minmax(0,1fr));margin-bottom:0">
          <div class="kpi is-hero">
            <div class="kpi-label">Satış fiyatı</div>
            <div class="kpi-value"><?= view_money((float)$result['price']) ?></div>
            <div class="kpi-foot">bu fiyatla hedefe ulaşılır</div>
          </div>
          <div class="kpi">
            <div class="kpi-label">Kâr</div>
            <div class="kpi-value"><?= view_money((float)$r['profit']) ?></div>
            <div class="kpi-foot">marj <?= view_pct((float)$r['margin']) ?> · oran <?= view_pct((float)$r['ratio']) ?></div>
          </div>
          <div class="kpi">
            <div class="kpi-label">Başabaş fiyat</div>
            <div class="kpi-value"><?= $breakEven !== null ? view_money($breakEven) : '—' ?></div>
            <div class="kpi-foot">bunun altı zarar</div>
          </div>
        </div>

        <div class="breakdown" style="margin-top:14px">
          <div class="b-item"><span class="b-label">Ürün maliyeti</span><span class="b-value"><?= view_money((float)$r['cost']) ?></span></div>
          <div class="b-item"><span class="b-label">Komisyon</span><span class="b-value"><?= view_money((float)$r['commission']) ?></span></div>
          <div class="b-item"><span class="b-label">Kargo</span><span class="b-value"><?= view_money((float)$r['cargo']) ?></span></div>
          <div class="b-item"><span class="b-label">Hizmet bedeli</span><span class="b-value"><?= view_money((float)$r['serviceFee']) ?></span></div>
          <div class="b-item"><span class="b-label">Net KDV</span><span class="b-value"><?= view_money((float)$r['netKdv']) ?></span></div>
          <div class="b-item"><span class="b-label">Stopaj</span><span class="b-value"><?= view_money((float)$r['stopaj']) ?></span></div>
          <?php if ((float)($r['internationalFee'] ?? 0) > 0): ?>
            <div class="b-item"><span class="b-label">Uluslararası hizmet</span><span class="b-value"><?= view_money((float)$r['internationalFee']) ?></span></div>
          <?php endif; ?>
        </div>
      </div>
    <?php endif; ?>
    <?php
    app_layout_end();
}

function app_margin_list_page(PDO $db): void {
    $uid = app_require_user();
    app_require_feature('promo.tools');
    $mk = 'trendyol';

    $q = trim((string)($_GET['q'] ?? $_POST['q'] ?? ''));
    $cat = trim((string)($_GET['kategori'] ?? $_POST['kategori'] ?? ''));
    $filter = (string)($_GET['filtre'] ?? $_POST['filtre'] ?? 'hepsi');
    if (!in_array($filter, ['hepsi', 'kar', 'zarar'], true)) $filter = 'hepsi';
    $sort = (string)($_GET['sirala'] ?? $_POST['sirala'] ?? 'marj_asc');
    if (!in_array($sort, ['marj_asc', 'marj_desc', 'kar_desc'], true)) $sort = 'marj_asc';

    $all = products_with_profit($db, $uid, $mk);
    $cats = [];
    foreach ($all as $p) if ($p['category'] !== '') $cats[$p['category']] = true;
    $cats = array_keys($cats);
    sort($cats);

    $rows = [];
    foreach ($all as $p) {
        if ($p['profit'] === null) continue;
        if ($q !== '' && mb_stripos($p['barcode'] . ' ' . $p['name'], $q) === false) continue;
        if ($cat !== '' && $p['category'] !== $cat) continue;
        if ($filter === 'kar' && $p['profit'] <= 0) continue;
        if ($filter === 'zarar' && $p['profit'] >= 0) continue;
        $rows[] = $p;
    }
    usort($rows, static function ($a, $b) use ($sort) {
        if ($sort === 'marj_desc') return ($b['margin'] ?? 0) <=> ($a['margin'] ?? 0);
        if ($sort === 'kar_desc') return ($b['profit'] ?? 0) <=> ($a['profit'] ?? 0);
        return ($a['margin'] ?? 0) <=> ($b['margin'] ?? 0);
    });

    /* --- TSF güncelleme akışı (melontik: hesapla → raporu indir → güncelle) --- */
    $rates = cargo_rates_load($db, $uid, $mk);
    $preview = $_SESSION['margin_preview'] ?? null;
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        if (!csrf_valid($_POST['_csrf'] ?? null)) {
            flash_set('bad', 'Oturum doğrulaması başarısız.');
            header('Location: /panel/kar-marji-listesi');
            exit;
        }
        $action = (string)($_POST['action'] ?? '');

        if ($action === 'margin_calc') {
            $basis = (string)($_POST['basis'] ?? 'margin');
            if (!in_array($basis, ['profit', 'ratio', 'margin'], true)) $basis = 'margin';
            $value = (float)str_replace(',', '.', (string)($_POST['value'] ?? '0'));
            $scope = (string)($_POST['scope'] ?? 'filtered');
            $source = $scope === 'all'
                ? array_values(array_filter($all, static fn($p) => $p['profit'] !== null))
                : $rows;
            if ($value <= 0) {
                flash_set('bad', 'Hedef değer 0’dan büyük olmalı.');
            } elseif (count($source) > 1000) {
                flash_set('bad', 'Tek seferde en fazla 1.000 ürün güncellenebilir. Filtreleyin.');
            } else {
                $items = [];
                $notFound = 0;
                foreach ($source as $p) {
                    $t = product_solve_price($p, $mk, $rates, [$basis => $value]);
                    if (!$t['found']) { $notFound++; continue; }
                    $items[] = [
                        'barcode' => (string)$p['barcode'],
                        'name' => (string)$p['name'],
                        'stock' => $p['stock'] !== null ? (float)$p['stock'] : 0.0,
                        'old_price' => $p['price'] !== null ? (float)$p['price'] : null,
                        'new_price' => (float)$t['price'],
                        'profit' => (float)$t['profit'],
                        'margin' => (float)$t['margin'],
                    ];
                }
                $_SESSION['margin_preview'] = [
                    'created' => time(), 'basis' => $basis, 'value' => $value,
                    'items' => $items, 'downloaded_at' => 0, 'not_found' => $notFound,
                ];
                $preview = $_SESSION['margin_preview'];
                flash_set($items ? 'ok' : 'bad', $items
                    ? count($items) . ' ürün için yeni TSF hesaplandı' . ($notFound > 0 ? ' · ' . $notFound . ' üründe hedefe ulaşılamadı' : '') . '.'
                    : 'Hiçbir üründe hedefe ulaşan fiyat bulunamadı.');
            }
            header('Location: /panel/kar-marji-listesi');
            exit;
        }

        if ($action === 'margin_reset') {
            unset($_SESSION['margin_preview']);
            flash_set('ok', 'TSF güncelleme taslağı iptal edildi.');
            header('Location: /panel/kar-marji-listesi');
            exit;
        }

        if ($action === 'margin_download' && $preview !== null && !empty($preview['items'])) {
            $_SESSION['margin_preview']['downloaded_at'] = time();
            $out = [];
            foreach ($preview['items'] as $it) {
                $out[] = [$it['barcode'], $it['name'], (float)$it['old_price'], (float)$it['new_price'],
                    (float)$it['profit'], (float)$it['margin']];
            }
            report_xlsx('covisca-tsf-guncelleme.xlsx',
                ['Barkod', 'Ürün', 'Eski TSF', 'Yeni TSF', 'Kâr', 'Kâr Marjı %'], $out, 'TSF Güncelleme');
        }

        if ($action === 'margin_apply' && $preview !== null && !empty($preview['items'])) {
            if (empty($preview['downloaded_at'])) {
                flash_set('bad', 'Önce güncelleme raporunu indirin.');
            } else {
                require_once __DIR__ . '/../../lib/integration.php';
                require_once __DIR__ . '/../../lib/trendyol.php';
                $creds = integration_credentials($db, $uid, $mk);
                if ($creds === null) {
                    flash_set('bad', 'Trendyol entegrasyonu bulunamadı.');
                } else {
                    $items = [];
                    $skipped = 0;
                    foreach ($preview['items'] as $it) {
                        if ($it['stock'] === null) { $skipped++; continue; }
                        $price = round((float)$it['new_price'], 2);
                        $items[] = [
                            'barcode' => (string)$it['barcode'],
                            'quantity' => max(0, (int)round((float)$it['stock'])),
                            'salePrice' => $price,
                            'listPrice' => $price,
                        ];
                    }
                    if ($items === []) {
                        flash_set('bad', 'Stok bilgisi olmayan ürünler için güncelleme yapılmadı.');
                    } else {
                        $res = trendyol_update_prices($creds['seller_id'], $creds['api_key'], $creds['api_secret'], $items);
                        if ($res['ok']) {
                            flash_set('ok', count($items) . ' ürünün TSF fiyatı Trendyol’a gönderildi.'
                                . ($skipped > 0 ? ' ' . $skipped . ' ürün stok bilgisi olmadığı için atlandı.' : '')
                                . ' Trendyol panelinden sonucu kontrol edebilirsin.');
                            unset($_SESSION['margin_preview']);
                        } else {
                            flash_set('bad', 'Trendyol güncellemesi başarısız: ' . (string)($res['error'] ?? 'bilinmeyen hata'));
                        }
                    }
                }
            }
            header('Location: /panel/kar-marji-listesi');
            exit;
        }
    }

    $totProfit = 0.0;
    $karCount = 0;
    foreach ($rows as $r) { $totProfit += (float)$r['profit']; if ($r['profit'] > 0) $karCount++; }

    if (isset($_GET['export'])) {
        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                $r['barcode'], $r['name'], $r['category'],
                round((float)$r['price'], 2), round((float)$r['cost'], 2), round((float)$r['cargo'], 2),
                round((float)$r['profit'], 2), round((float)$r['ratio'], 2), round((float)$r['margin'], 2),
            ];
        }
        report_xlsx('covisca-kar-marji-listesi.xlsx',
            ['Barkod', 'Ürün', 'Kategori', 'Satış', 'Maliyet', 'Kargo', 'Kâr', 'Kâr Oranı', 'Kâr Marjı'], $out, 'Kâr Marjı');
    }

    $page = max(1, (int)($_GET['sayfa'] ?? 1));
    $per = 50;
    $pages = max(1, (int)ceil(count($rows) / $per));
    $pageRows = array_slice($rows, ($page - 1) * $per, $per);

    $email = app_user_email($db, $uid);
    $baseQuery = ['q' => $q, 'kategori' => $cat, 'filtre' => $filter, 'sirala' => $sort];
    $settings = settings_get($db, $uid);
    $palette = ['#FDE8ED', '#FBD3DE', '#F9BECE', '#F7CDD5', '#E8F7EC', '#D6F0DE', '#BFE9CB', '#A8E2B8'];
    app_layout_start('Kâr Marjı Listesi', '/panel/kar-marji-listesi', ['email' => $email]);
    app_page_head('Kâr Marjı Listesi', count($rows) . ' ürün · ' . $karCount . ' kârlı · toplam kâr ' . view_money($totProfit),
        '<a class="btn btn-ghost btn-sm" href="' . view_e(view_url('/panel/kar-marji-listesi', $baseQuery + ['export' => 1])) . '">Raporu İndir</a>');
    flash_render();
    ?>

    <div class="tabs" style="margin-bottom:12px">
      <?php foreach (['hepsi' => 'Hepsi', 'kar' => 'Kâr edenler', 'zarar' => 'Zarar edenler'] as $k => $l): ?>
        <a class="tab<?= $filter === $k ? ' is-active' : '' ?>" href="<?= view_e(view_url('/panel/kar-marji-listesi', ['filtre' => $k] + $baseQuery)) ?>"><?= view_e($l) ?></a>
      <?php endforeach; ?>
      <span style="width:8px"></span>
      <?php foreach (['marj_asc' => 'Marj (artan)', 'marj_desc' => 'Marj (azalan)', 'kar_desc' => 'Kâr (azalan)'] as $k => $l): ?>
        <a class="tab<?= $sort === $k ? ' is-active' : '' ?>" href="<?= view_e(view_url('/panel/kar-marji-listesi', ['sirala' => $k] + $baseQuery)) ?>"><?= view_e($l) ?></a>
      <?php endforeach; ?>
    </div>

    <details class="card" style="margin-bottom:14px">
      <summary style="cursor:pointer;font-weight:700">TSF güncelle — Trendyol’a fiyat yaz</summary>
      <p class="small muted" style="margin:10px 0">
        Hedef kâra göre yeni TSF hesaplanır; önce raporu indirip sonra “Şimdi Güncelle” ile Trendyol’a gönderilir.
        Tek seferde en fazla 1.000 ürün. Trendyol fiyat servisi stok alanını da istediği için mevcut stok değeri korunarak gönderilir;
        stok bilgisi olmayan ürünler atlanır.
      </p>
      <form method="post" action="/panel/kar-marji-listesi" style="display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="margin_calc">
        <?php foreach ($baseQuery as $k => $v): ?><input type="hidden" name="<?= view_e((string)$k) ?>" value="<?= view_e((string)$v) ?>"><?php endforeach; ?>
        <div class="field" style="margin:0">
          <label for="basis">Hedef türü</label>
          <select class="input" id="basis" name="basis">
            <option value="profit">Kâr tutarı (₺)</option>
            <option value="ratio">Kâr oranı (maliyete göre %)</option>
            <option value="margin" selected>Kâr marjı (satışa göre %)</option>
          </select>
        </div>
        <div class="field" style="margin:0">
          <label for="value">Hedef değer</label>
          <input class="input" id="value" name="value" inputmode="decimal" placeholder="örn. 25" style="width:120px">
        </div>
        <div class="field" style="margin:0">
          <label for="scope">Kapsam</label>
          <select class="input" id="scope" name="scope">
            <option value="filtered" selected>Filtrelenen ürünler (<?= count($rows) ?>)</option>
            <option value="all">Tüm ürünler (<?= count($all) ?>)</option>
          </select>
        </div>
        <button class="btn" type="submit">Fiyatları hesapla</button>
      </form>
    </details>

    <?php if (is_array($preview) && !empty($preview['items'])): ?>
      <div class="card" style="margin-bottom:14px">
        <div class="card-head">
          <h3>TSF güncelleme taslağı</h3>
          <span class="spacer"></span>
          <span class="small muted"><?= count($preview['items']) ?> ürün · hedef <?= view_e((string)$preview['value']) ?> (<?= $preview['basis'] === 'profit' ? 'kâr tutarı' : ($preview['basis'] === 'ratio' ? 'kâr oranı' : 'kâr marjı') ?>)</span>
        </div>
        <div class="table-wrap" style="max-height:360px;overflow:auto">
          <table class="data">
            <thead><tr><th>Barkod</th><th>Ürün</th><th class="num">Eski TSF</th><th class="num">Yeni TSF</th><th class="num">Kâr</th><th class="num">Marj</th></tr></thead>
            <tbody>
              <?php foreach (array_slice($preview['items'], 0, 200) as $it): ?>
                <tr>
                  <td class="mono"><?= view_e((string)$it['barcode']) ?></td>
                  <td style="white-space:normal;min-width:220px"><?= view_e((string)$it['name']) ?></td>
                  <td class="num"><?= $it['old_price'] !== null ? view_money((float)$it['old_price']) : '—' ?></td>
                  <td class="num"><strong><?= view_money((float)$it['new_price']) ?></strong></td>
                  <td class="num"><?= view_money((float)$it['profit']) ?></td>
                  <td class="num"><?= view_pct((float)$it['margin']) ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
        <?php if (count($preview['items']) > 200): ?><div class="hint">İlk 200 satır gösteriliyor; tamamı raporda.</div><?php endif; ?>
        <div style="display:flex;gap:10px;flex-wrap:wrap;margin-top:12px">
          <form method="post" action="/panel/kar-marji-listesi" class="inline">
            <?= csrf_field() ?><input type="hidden" name="action" value="margin_download">
            <button class="btn btn-ghost" type="submit">Raporu İndir</button>
          </form>
          <form method="post" action="/panel/kar-marji-listesi" class="inline" onsubmit="return confirm('<?= count($preview['items']) ?> ürünün TSF fiyatı Trendyol’da değiştirilecek. Onaylıyor musun?');">
            <?= csrf_field() ?><input type="hidden" name="action" value="margin_apply">
            <button class="btn" type="submit" <?= empty($preview['downloaded_at']) ? 'disabled' : '' ?>>Raporu İndirdim, Şimdi Güncelle</button>
          </form>
          <form method="post" action="/panel/kar-marji-listesi" class="inline">
            <?= csrf_field() ?><input type="hidden" name="action" value="margin_reset">
            <button class="btn btn-ghost" type="submit">Taslağı iptal et</button>
          </form>
        </div>
        <?php if (empty($preview['downloaded_at'])): ?>
          <div class="hint">“Şimdi Güncelle” için önce raporu indir.</div>
        <?php endif; ?>
      </div>
    <?php endif; ?>

    <form class="card" method="get" action="/panel/kar-marji-listesi" style="display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap;margin-bottom:14px">
      <input type="hidden" name="filtre" value="<?= view_e($filter) ?>">
      <input type="hidden" name="sirala" value="<?= view_e($sort) ?>">
      <div class="field" style="margin:0;min-width:260px">
        <label for="q">Ürün / barkod</label>
        <input class="input" id="q" name="q" value="<?= view_e($q) ?>" placeholder="Ürün adı veya barkod">
      </div>
      <div class="field" style="margin:0">
        <label for="kategori">Kategori</label>
        <select class="input" id="kategori" name="kategori">
          <option value="">Tümü</option>
          <?php foreach ($cats as $c): ?><option value="<?= view_e($c) ?>" <?= $cat === $c ? 'selected' : '' ?>><?= view_e($c) ?></option><?php endforeach; ?>
        </select>
      </div>
      <button class="btn" type="submit">Filtrele</button>
      <a class="btn btn-ghost" href="/panel/kar-marji-listesi">Temizle</a>
    </form>

    <div class="mcard">
      <div class="mtable-wrap">
        <table class="mtable">
          <thead>
            <tr><th>Ürün</th><th>Kategori</th><th class="num">Satış</th><th class="num">Maliyet</th>
              <th class="num">Kargo</th><th class="num">Komisyon</th><th class="num">Kâr</th><th class="num">Kâr Oranı</th><th class="num">Marj</th></tr>
          </thead>
          <tbody>
            <?php if (!$pageRows): ?><tr><td colspan="9" style="padding:26px;text-align:center;color:var(--muted)">Kayıt yok.</td></tr><?php endif; ?>
            <?php foreach ($pageRows as $r): $neg = (float)$r['profit'] < 0; ?>
              <tr>
                <td style="min-width:240px">
                  <div class="mprod-title"><?= view_e($r['name'] !== '' ? $r['name'] : $r['barcode']) ?></div>
                  <div class="mprod-meta mono"><?= view_e($r['barcode']) ?></div>
                </td>
                <td><?= view_e($r['category'] !== '' ? $r['category'] : '—') ?></td>
                <td class="num"><?= view_money((float)$r['price']) ?></td>
                <td class="num"><?= view_money((float)$r['cost']) ?></td>
                <td class="num"><?= view_money((float)$r['cargo']) ?></td>
                <td class="num"><?= view_money((float)$r['commission']) ?></td>
                <td class="num"><strong style="color:<?= $neg ? '#9F1239' : '#14532D' ?>"><?= view_money((float)$r['profit']) ?></strong></td>
                <td class="num"><?= view_pct((float)$r['ratio']) ?></td>
                <td class="num">
                  <?php $level = margin_level((float)$r['margin'], $settings['margin_colors']); ?>
                  <span class="badge" style="background:<?= $palette[$level] ?>;color:<?= $level < 4 ? '#9F1239' : '#14532D' ?>"><?= view_pct((float)$r['margin']) ?></span>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php if ($pages > 1): ?>
        <div style="display:flex;gap:6px;justify-content:center;padding:14px">
          <?php for ($i = 1; $i <= min($pages, 12); $i++): ?>
            <a class="tab<?= $i === $page ? ' is-active' : '' ?>" href="<?= view_e(view_url('/panel/kar-marji-listesi', ['sayfa' => $i] + $baseQuery)) ?>"><?= $i ?></a>
          <?php endfor; ?>
          <?php if ($pages > 12): ?><span class="small muted" style="align-self:center">… <?= $pages ?> sayfa</span><?php endif; ?>
        </div>
      <?php endif; ?>
    </div>
    <?php
    app_layout_end();
}
