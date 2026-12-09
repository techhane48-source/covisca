<?php
declare(strict_types=1);

/*
 * covisca — Kendi Kampanyanı Oluştur (Trendyol kampanya Excel'i).
 * Akış: Excel yükle → kârlılığı gör → ürün seç → Trendyol'a yüklenecek Excel'i indir.
 */

require_once __DIR__ . '/../layout.php';
require_once __DIR__ . '/../../lib/campaign_builder.php';
require_once __DIR__ . '/../../lib/xlsx.php';

function campaign_builder_base(): string {
    return '/panel/promosyon/kampanya-olustur';
}

function app_campaign_builder_page(PDO $db): void {
    $uid = app_require_user();
    $base = campaign_builder_base();
    $exportsDir = covisca_data_dir() . '/exports';

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        if (!csrf_valid($_POST['_csrf'] ?? null)) {
            flash_set('bad', 'Oturum doğrulaması başarısız.');
            header('Location: ' . $base);
            exit;
        }
        $action = (string)($_POST['action'] ?? '');

        if ($action === 'upload') {
            $file = $_FILES['file'] ?? null;
            if (!$file || ($file['error'] ?? 1) !== 0 || !is_uploaded_file((string)$file['tmp_name'])) {
                flash_set('bad', 'Dosya yüklenemedi.');
            } else {
                try {
                    $rows = xlsx_read_rows((string)$file['tmp_name']);
                } catch (Throwable $e) {
                    $rows = [];
                }
                $parsed = campaign_parse($rows);
                if (!$parsed['rows']) {
                    flash_set('bad', $parsed['errors'] ? implode(' · ', array_slice($parsed['errors'], 0, 3)) : 'Satır bulunamadı.');
                } else {
                    $res = campaign_import($db, $uid, $parsed, (string)($file['name'] ?? 'kampanya.xlsx'));
                    flash_set(!empty($res['ok']) ? 'ok' : 'bad', !empty($res['ok'])
                        ? $res['rows'] . ' ürün yüklendi' . ($parsed['campaign_name'] !== '' ? ' · ' . $parsed['campaign_name'] : '')
                        : (string)($res['error'] ?? 'Dosya okunamadı.'));
                }
            }
            header('Location: ' . $base);
            exit;
        }

        if ($action === 'export') {
            $upload = campaign_current_upload($db, $uid);
            if (!$upload) {
                flash_set('bad', 'Önce kampanya Excel’i yükleyin.');
                header('Location: ' . $base);
                exit;
            }
            $selected = [];
            foreach ((array)($_POST['pick'] ?? []) as $b) $selected[(string)$b] = true;
            if (!$selected) {
                flash_set('bad', 'En az bir ürün seçin.');
                header('Location: ' . $base);
                exit;
            }
            $prices = [];
            foreach ((array)($_POST['price'] ?? []) as $b => $v) {
                $n = campaign_num((string)$v);
                if ($n !== null) $prices[(string)$b] = $n;
            }
            $rows = campaign_rows($db, (int)$upload['id']);
            $headers = json_decode((string)($upload['headers_json'] ?? '[]'), true);
            $top = json_decode((string)($upload['top_json'] ?? '[]'), true);
            if (!is_array($headers) || !$headers) {
                flash_set('bad', 'Dosya başlıkları bulunamadı; Excel’i tekrar yükleyin.');
                header('Location: ' . $base);
                exit;
            }
            if (!is_dir($exportsDir)) @mkdir($exportsDir, 0700, true);
            $name = 'covisca-kampanya-' . $uid . '-' . date('Ymd-His') . '.xlsx';
            $path = $exportsDir . '/' . $name;
            if (!campaign_export_xlsx($path, (string)$upload['campaign_name'], $headers, is_array($top) ? $top : [], (int)$upload['price_col'], $rows, $selected, $prices)) {
                flash_set('bad', 'Excel oluşturulamadı.');
                header('Location: ' . $base);
                exit;
            }
            header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
            header('Content-Disposition: attachment; filename="' . basename($path) . '"');
            header('Content-Length: ' . (string)filesize($path));
            readfile($path);
            @unlink($path);
            exit;
        }
    }

    $upload = campaign_current_upload($db, $uid);
    $rows = $upload ? campaign_rows($db, (int)$upload['id']) : [];
    $missing = 0; $totalProfit = 0.0; $withProfit = 0;
    foreach ($rows as $r) {
        if ($r['profit'] === null) { $missing++; continue; }
        $totalProfit += (float)$r['profit']; $withProfit++;
    }

    $email = app_user_email($db, $uid);
    app_layout_start('Kendi Kampanyanı Oluştur', $base, ['email' => $email]);
    app_page_head('Kendi Kampanyanı Oluştur', $upload
        ? ((string)$upload['campaign_name'] !== '' ? (string)$upload['campaign_name'] . ' · ' : '') . count($rows) . ' ürün'
        : 'Trendyol kampanya Excel dosyanızı yükleyin');
    flash_render();
    ?>

    <div class="card" style="margin-bottom:14px">
      <form method="post" enctype="multipart/form-data" action="<?= view_e($base) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="upload">
        <div style="display:flex;gap:12px;align-items:flex-end;flex-wrap:wrap">
          <div class="field" style="margin:0;min-width:360px;flex:1">
            <label for="file">Trendyol kampanya Excel (çoklu kampanya)</label>
            <input class="input" id="file" type="file" name="file" accept=".xlsx" required>
          </div>
          <button class="btn" type="submit">Yükle</button>
        </div>
        <p class="muted" style="margin:8px 0 0">
          Beklenen: <strong>Barkod</strong> + <strong>Kampanya Maksimum Fiyatı</strong> (varsa Kampanya Fiyatı, Mevcut Satış Fiyatı,
          Ürün Adı, Kategori, Marka, Stok, ListingId). Trendyol’dan: <strong>Kampanyalar → Ürün Ekle → Excel ile Toplu Ekle → Excel Oluştur</strong>.
          “İndirim Uygulanmadan Önceki Maksimum Fiyat” içeren çoklu kampanya dosyası bu ekrana uygun değildir.
        </p>
      </form>
    </div>

    <?php if ($upload): ?>
      <div class="kpi-grid" style="margin-bottom:14px">
        <div class="kpi"><div class="kpi-label">Ürün</div><div class="kpi-value"><?= count($rows) ?></div><div class="kpi-foot"><?= (int)$upload['row_count'] ?> satır</div></div>
        <div class="kpi"><div class="kpi-label">Kâr hesaplanan</div><div class="kpi-value"><?= $withProfit ?></div><div class="kpi-foot"><?= $missing ?> üründe maliyet/komisyon eksik</div></div>
        <div class="kpi"><div class="kpi-label">Toplam kâr (maks. fiyatta)</div><div class="kpi-value"><?= view_money($totalProfit) ?></div><div class="kpi-foot">seçim öncesi tahmin</div></div>
      </div>

      <div class="mcard">
        <div class="mcard-head" style="display:flex;gap:10px;align-items:center;justify-content:space-between;flex-wrap:wrap">
          <strong>Kampanya Kârlılık Analizi</strong>
          <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
            <select class="input input-sm" id="camp-basis" style="width:auto">
              <option value="margin">Kâr Marjı %</option>
              <option value="ratio">Kâr Oranı %</option>
              <option value="profit">Kâr Tutarı ₺</option>
            </select>
            <input class="input input-sm" id="camp-min" placeholder="Eşik" inputmode="decimal" style="width:82px">
            <button class="btn btn-ghost btn-sm" type="button" id="campThreshold">Eşiğe göre seç</button>
            <button class="btn btn-ghost btn-sm" type="button" id="campAll">Tümünü seç</button>
            <button class="btn btn-sm" type="submit" form="camp-export">Seçimlerimi Kaydet ve İndir</button>
          </div>
        </div>
        <form id="camp-export" method="post" action="<?= view_e($base) ?>">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="export">
        </form>
        <div class="mtable-wrap">
          <table class="mtable">
            <thead>
              <tr>
                <th></th><th>Ürün</th><th>Kategori</th><th class="num">Stok</th>
                <th class="num">Mevcut Fiyat</th><th class="num">Maks. Fiyat</th><th class="num">Kampanya Fiyatı</th>
                <th class="num">Kâr</th><th class="num">Marj</th>
              </tr>
            </thead>
            <tbody>
              <?php if (!$rows): ?><tr><td colspan="9" style="padding:26px;text-align:center;color:var(--muted)">Kayıt yok.</td></tr><?php endif; ?>
              <?php foreach ($rows as $r): ?>
                <tr>
                  <td><input type="checkbox" class="camp-pick" name="pick[]" form="camp-export" value="<?= view_e((string)$r['barcode']) ?>"
                             data-profit="<?= $r['profit'] !== null ? view_e((string)$r['profit']) : '' ?>"
                             data-margin="<?= $r['margin'] !== null ? view_e((string)$r['margin']) : '' ?>"
                             data-ratio="<?= ($r['profit'] !== null && $r['cost'] !== null && (float)$r['cost'] > 0) ? view_e((string)((float)$r['profit'] / (float)$r['cost'] * 100)) : '' ?>"></td>
                  <td style="min-width:260px">
                    <div class="mprod-title"><?= view_e((string)($r['title'] !== '' ? $r['title'] : $r['barcode'])) ?></div>
                    <div class="mprod-meta mono"><?= view_e((string)$r['barcode']) ?> · <?= view_e((string)$r['product_code']) ?> · <?= view_e((string)$r['brand']) ?></div>
                    <?php if ($r['profit'] === null): ?><span class="badge warn">maliyet/komisyon eksik</span><?php endif; ?>
                  </td>
                  <td><?= view_e((string)($r['category'] !== '' ? $r['category'] : '—')) ?></td>
                  <td class="num"><?= $r['stock'] !== null ? number_format((float)$r['stock'], 0, ',', '.') : '—' ?></td>
                  <td class="num"><?= $r['current_price'] !== null ? view_money((float)$r['current_price']) : '—' ?></td>
                  <td class="num"><strong><?= view_money((float)$r['max_price']) ?></strong></td>
                  <td class="num">
                    <input class="input input-sm" style="width:92px" name="price[<?= view_e((string)$r['barcode']) ?>]" form="camp-export"
                           inputmode="decimal" value="<?= calc_format((float)$r['max_price']) ?>">
                  </td>
                  <td class="num"><?= $r['profit'] !== null ? view_money((float)$r['profit']) : '—' ?></td>
                  <td class="num"><?= $r['margin'] !== null ? view_pct((float)$r['margin']) : '—' ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>
      <script>
        document.getElementById('campAll')?.addEventListener('click', function () {
          var boxes = document.querySelectorAll('input.camp-pick');
          var all = Array.prototype.every.call(boxes, function (b) { return b.checked; });
          boxes.forEach(function (b) { b.checked = !all; });
        });
        document.getElementById('campThreshold')?.addEventListener('click', function () {
          var basis = document.getElementById('camp-basis').value;
          var min = parseFloat((document.getElementById('camp-min').value || '').replace(',', '.'));
          if (isNaN(min)) { alert('Eşik değeri girin.'); return; }
          document.querySelectorAll('input.camp-pick').forEach(function (b) {
            var v = b.getAttribute('data-' + basis);
            b.checked = v !== null && v !== '' && !isNaN(parseFloat(v)) && parseFloat(v) >= min;
          });
        });
      </script>
    <?php else: ?>
      <div class="card" style="padding:26px;text-align:center;color:var(--muted)">Henüz kampanya dosyası yüklenmedi.</div>
    <?php endif; ?>
    <?php
    app_layout_end();
}
