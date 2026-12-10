<?php
declare(strict_types=1);

/*
 * covisca — Buybox: rakip mağaza fiyatları ile kendi fiyatlarımızı karşılaştırır.
 */

require_once __DIR__ . '/../layout.php';
require_once __DIR__ . '/../../lib/buybox.php';
require_once __DIR__ . '/../../lib/promo.php';
require_once __DIR__ . '/../../lib/settings.php';
require_once __DIR__ . '/../../lib/cargo.php';

function app_buybox_page(PDO $db): void {
    $uid = app_require_user();
    app_require_feature('promo.tools');
    $base = '/panel/buybox';

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && csrf_valid($_POST['_csrf'] ?? null)) {
        $action = (string)($_POST['action'] ?? '');
        if ($action === 'refresh') {
            $url = trim((string)($_POST['url'] ?? ''));
            if ($url === '' || !preg_match('#^https?://(www\.)?trendyol\.com/magaza/#i', $url)) {
                flash_set('bad', 'Geçerli bir Trendyol mağaza linki girin (…/magaza/…-m-<id>).');
            } else {
                $r = buybox_fetch_store($url);
                if (empty($r['ok'])) {
                    flash_set('bad', (string)($r['error'] ?? 'Mağaza okunamadı.'));
                } else {
                    $n = buybox_save_offers($db, $uid, (string)$r['store_id'], (string)$r['store_name'], $r['offers']);
                    flash_set('ok', $n . ' rakip ürün kaydedildi (mağaza ' . ($r['store_name'] !== '' ? $r['store_name'] : $r['store_id']) . ').');
                }
            }
        } elseif ($action === 'html') {
            $html = (string)($_POST['html'] ?? '');
            $url = trim((string)($_POST['url'] ?? ''));
            if (strlen($html) < 100) {
                flash_set('bad', 'Yapıştırılan içerik çok kısa.');
            } else {
                $r = buybox_parse_html($html, $url);
                if (empty($r['ok'])) {
                    flash_set('bad', (string)($r['error'] ?? 'Ürün kartı bulunamadı.'));
                } else {
                    if ($r['store_id'] === '') $r['store_id'] = 'manual-' . substr(md5($url . $html), 0, 6);
                    $n = buybox_save_offers($db, $uid, (string)$r['store_id'], (string)$r['store_name'], $r['offers']);
                    flash_set('ok', $n . ' rakip ürün kaydedildi (yapıştırılan HTML).');
                }
            }
        } elseif ($action === 'json') {
            $offers = json_decode((string)($_POST['offers'] ?? ''), true);
            $storeId = trim((string)($_POST['store_id'] ?? ''));
            $storeName = trim((string)($_POST['store_name'] ?? ''));
            if (!is_array($offers) || !$offers) {
                flash_set('bad', 'Aktarım verisi okunamadı.');
            } else {
                if ($storeId === '') $storeId = 'manual-' . substr(md5(json_encode($offers)), 0, 6);
                $n = buybox_save_offers($db, $uid, $storeId, $storeName, $offers);
                flash_set('ok', $n . ' rakip ürün aktarıldı.');
            }
        }
        header('Location: ' . $base);
        exit;
    }

    $storeFilter = trim((string)($_GET['magaza'] ?? ''));
    $matches = buybox_matches($db, $uid, $storeFilter !== '' ? $storeFilter : null);

    $st = $db->prepare('SELECT store_id, store_name, COUNT(*) c, MAX(fetched_at) last FROM buybox_offers WHERE user_id = ? GROUP BY store_id, store_name ORDER BY last DESC');
    $st->execute([$uid]);
    $stores = $st->fetchAll(PDO::FETCH_ASSOC);

    $settings = settings_get($db, $uid);
    $rates = cargo_rates_load($db, $uid, 'trendyol');

    $rows = [];
    $cheaper = 0; $pricier = 0; $equal = 0;
    foreach ($matches as $m) {
        $ourRaw = $m['price'] !== null ? (float)$m['price'] : null;
        $comp = (float)$m['competitor_price'];
        $diff = ($ourRaw !== null && $ourRaw > 0) ? $ourRaw - $comp : null;
        if ($diff !== null) {
            if ($diff > 0.5) $pricier++;
            elseif ($diff < -0.5) $cheaper++;
            else $equal++;
        }

        $prod = [
            'cost' => $m['cost'], 'cost_vat' => $m['cost_vat'], 'desi' => $m['desi'],
            'kdv' => $m['kdv'], 'commission_rate' => $m['commission_rate'],
        ];
        $lv = ((float)$m['cost'] > 0) ? promo_profit_at($comp, (float)($m['commission_rate'] ?? 21), $prod, $settings, $rates) : null;
        $m['our_price'] = $ourRaw;
        $m['diff'] = $diff;
        $m['profit_at_comp'] = $lv['profit'] ?? null;
        $m['margin_at_comp'] = $lv['margin'] ?? null;
        $rows[] = $m;
    }
    usort($rows, static fn($a, $b) => ($b['diff'] ?? -1e9) <=> ($a['diff'] ?? -1e9));

    $email = app_user_email($db, $uid);
    app_layout_start('Buybox', $base, ['email' => $email]);
    app_page_head('Buybox', count($rows) . ' eşleşen ürün · rakip mağaza fiyatlarıyla karşılaştırma');
    flash_render();
    ?>

    <div class="card" style="margin-bottom:14px">
      <div class="card-head"><h3>Rakip mağaza ekle / güncelle</h3></div>
      <form method="post" action="<?= $base ?>" style="display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="refresh">
        <div class="field" style="margin:0;flex:1 1 420px">
          <label for="url">Trendyol mağaza linki</label>
          <input class="input" id="url" name="url" placeholder="https://www.trendyol.com/magaza/belvedere-home-m-401616" required>
        </div>
        <button class="btn" type="submit">Verileri Güncelle</button>
      </form>
      <details style="margin-top:10px">
        <summary class="small" style="cursor:pointer;color:var(--primary-dark)">Trendyol sunucudan vermezse: HTML yapıştır</summary>
        <form method="post" action="<?= $base ?>" style="margin-top:10px">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="html">
          <div class="field">
            <label for="html">Mağaza sayfasının HTML'i (tarayıcıda Ctrl+A → Ctrl+C)</label>
            <textarea class="input" id="html" name="html" rows="5" placeholder="<html>… ürün kartları …</html>"></textarea>
          </div>
          <div class="field">
            <label for="htmlurl">Mağaza linki (isteğe bağlı, mağaza adı için)</label>
            <input class="input" id="htmlurl" name="url" placeholder="https://www.trendyol.com/magaza/…-m-401616">
          </div>
          <button class="btn" type="submit">HTML'i İçe Aktar</button>
        </form>
      </details>
      <?php if ($stores): ?>
        <div class="tabs" style="margin-top:12px;flex-wrap:wrap">
          <a class="tab<?= $storeFilter === '' ? ' is-active' : '' ?>" href="<?= $base ?>">Tümü</a>
          <?php foreach ($stores as $s): ?>
            <a class="tab<?= $storeFilter === (string)$s['store_id'] ? ' is-active' : '' ?>" href="<?= view_e(view_url($base, ['magaza' => (string)$s['store_id']])) ?>">
              <?= view_e($s['store_name'] !== '' ? $s['store_name'] : (string)$s['store_id']) ?> · <?= (int)$s['c'] ?>
            </a>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </div>

    <div class="kpi-grid" style="grid-template-columns:repeat(4,minmax(0,1fr))">
      <div class="kpi"><div class="kpi-label">Eşleşen ürün</div><div class="kpi-value"><?= count($rows) ?></div><div class="kpi-foot">ürün ID ile</div></div>
      <div class="kpi"><div class="kpi-label">Biz daha pahalı</div><div class="kpi-value"><?= $pricier ?></div><div class="kpi-foot">buybox'ı kaybediyoruz</div></div>
      <div class="kpi"><div class="kpi-label">Biz daha ucuz</div><div class="kpi-value"><?= $cheaper ?></div><div class="kpi-foot">buybox bizde</div></div>
      <div class="kpi"><div class="kpi-label">Aynı fiyat</div><div class="kpi-value"><?= $equal ?></div><div class="kpi-foot">±0,50 ₺</div></div>
    </div>

    <div class="mcard">
      <div class="mtable-wrap">
        <table class="mtable">
          <thead>
            <tr><th>Ürün</th><th>Mağaza</th><th class="num">Bizim fiyat</th><th class="num">Rakip fiyat</th>
              <th class="num">Fark</th><th>Durum</th><th class="num">Rakip fiyatta kâr</th><th class="num">Marj</th></tr>
          </thead>
          <tbody>
            <?php if (!$rows): ?>
              <tr><td colspan="8" style="padding:26px;text-align:center;color:var(--muted)">
                Eşleşme yok. Mağaza linkini ekleyip "Verileri Güncelle"ye bas.<br>
                <span class="small">Not: eşleşme Trendyol ürün ID'siyle yapılır; ürün ID'leri katalog senkronuyla dolar.</span>
              </td></tr>
            <?php endif; ?>
            <?php foreach ($rows as $r): $diff = $r['diff']; ?>
              <tr>
                <td style="min-width:240px">
                  <div class="mprod-title"><?= view_e((string)($r['name'] ?? $r['competitor_title'])) ?></div>
                  <div class="mprod-meta mono"><?= view_e((string)$r['barcode']) ?> · pid <?= view_e((string)$r['product_id']) ?></div>
                </td>
                <td><?= view_e((string)($r['store_name'] ?: $r['store_id'])) ?></td>
                <td class="num"><?= $r['our_price'] !== null && $r['our_price'] > 0 ? view_money((float)$r['our_price']) : '—' ?></td>
                <td class="num"><strong><?= view_money((float)$r['competitor_price']) ?></strong></td>
                <td class="num" style="color:<?= $diff === null ? '#8D7F7C' : ($diff > 0.5 ? '#9F1239' : ($diff < -0.5 ? '#14532D' : '#57443F')) ?>">
                  <?= $diff === null ? '—' : (($diff > 0 ? '+' : '') . view_money($diff)) ?>
                </td>
                <td>
                  <?php if ($diff === null): ?><span class="badge warn">bizde satışta değil</span>
                  <?php elseif ($diff > 0.5): ?><span class="badge bad">rakip ucuz</span>
                  <?php elseif ($diff < -0.5): ?><span class="badge ok">biz ucuz</span>
                  <?php else: ?><span class="badge warn">eşit</span><?php endif; ?>
                </td>
                <td class="num"><?= $r['profit_at_comp'] !== null ? view_money((float)$r['profit_at_comp']) : '—' ?></td>
                <td class="num"><?= $r['margin_at_comp'] !== null ? view_pct((float)$r['margin_at_comp']) : '—' ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
    <p class="small muted" style="margin-top:10px">
      "Rakip fiyatta kâr": rakip fiyata inildiğinde bu üründen kalan kâr (komisyon, kargo, KDV, stopaj düşülmüş).
    </p>
    <?php
    app_layout_end();
}
