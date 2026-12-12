<?php
declare(strict_types=1);

/*
 * covisca — Uyarı Sayfası (zararına satış) + Hakediş & Desi Kontrolü.
 */

require_once __DIR__ . '/../layout.php';
require_once __DIR__ . '/reports.php';
require_once __DIR__ . '/../../lib/cargo.php';
require_once __DIR__ . '/../../lib/settings.php';
require_once __DIR__ . '/../../lib/products.php';
require_once __DIR__ . '/../../lib/entitlement.php';

require_once __DIR__ . '/../../lib/how_modal.php';
require_once __DIR__ . '/../../lib/prodphoto.php';

function app_alerts_page(PDO $db): void {
    $uid = app_require_user();
    $mk = 'trendyol';

    $tab = (string)($_GET['tur'] ?? 'maliyet');
    if (!in_array($tab, ['maliyet', 'marj'], true)) $tab = 'maliyet';
    $q = trim((string)($_GET['q'] ?? ''));
    $cat = trim((string)($_GET['kategori'] ?? ''));
    $cfg = settings_get($db, $uid);
    $minMargin = (float)$cfg['alert_min_margin'];

    $st = $db->prepare('SELECT COUNT(*) c FROM products WHERE user_id = ? AND marketplace = ?');
    $st->execute([$uid, $mk]);
    $total = (int)$st->fetchColumn();

    $st = $db->prepare("SELECT category FROM products WHERE user_id = ? AND marketplace = ? AND category IS NOT NULL AND category <> '' GROUP BY category ORDER BY category");
    $st->execute([$uid, $mk]);
    $cats = $st->fetchAll(PDO::FETCH_COLUMN);

    if ($tab === 'marj') {
        $all = products_with_profit($db, $uid, $mk);
        $rows = [];
        foreach ($all as $p) {
            if ($p['cost'] === null || (float)$p['cost'] <= 0 || $p['profit'] === null) continue;
            if ((float)$p['margin'] >= $minMargin) continue;
            if ($q !== '') {
                $hay = mb_strtolower((string)$p['name'] . ' ' . (string)$p['barcode'] . ' ' . (string)$p['category'], 'UTF-8');
                if (mb_stripos($hay, mb_strtolower($q, 'UTF-8')) === false) continue;
            }
            if ($cat !== '' && (string)$p['category'] !== $cat) continue;
            $rows[] = $p;
        }
        usort($rows, static fn($a, $b) => (float)$a['margin'] <=> (float)$b['margin']);
        $count = count($rows);
        $rows = array_slice($rows, 0, 500);
        $lowest = $rows ? (float)$rows[0]['margin'] : null;
    } else {
        $where = ['user_id = ?', 'marketplace = ?', '(cost IS NULL OR cost <= 0)'];
        $args = [$uid, $mk];
        if ($q !== '') {
            $where[] = '(barcode LIKE ? OR name LIKE ? OR category LIKE ?)';
            array_push($args, '%' . $q . '%', '%' . $q . '%', '%' . $q . '%');
        }
        if ($cat !== '') {
            $where[] = 'category = ?';
            $args[] = $cat;
        }
        $w = implode(' AND ', $where);

        $st = $db->prepare("SELECT COUNT(*) c FROM products WHERE $w");
        $st->execute($args);
        $count = (int)$st->fetchColumn();

        $st = $db->prepare("SELECT barcode, name, category, price, stock FROM products WHERE $w ORDER BY name LIMIT 500");
        $st->execute($args);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    }

    $imgMap = products_image_map($db, $uid, $mk, array_column($rows, 'barcode'));
    $email = app_user_email($db, $uid);
    app_layout_start('Uyarı Sayfası', '/panel/uyarilar', ['email' => $email]);
    app_page_head('Uyarı Sayfası', $tab === 'marj'
        ? 'Kâr marjı %' . calc_format($minMargin) . ' altındaki ürünler · ' . $count . ' ürün'
        : 'Maliyeti girilmemiş ürünler · ' . $count . ' ürün');
    ?>

    <div class="tabs" style="margin-bottom:12px">
      <a class="tab<?= $tab === 'maliyet' ? ' is-active' : '' ?>" href="<?= view_e(view_url('/panel/uyarilar', ['tur' => 'maliyet', 'q' => $q, 'kategori' => $cat])) ?>">Maliyeti eksik</a>
      <a class="tab<?= $tab === 'marj' ? ' is-active' : '' ?>" href="<?= view_e(view_url('/panel/uyarilar', ['tur' => 'marj', 'q' => $q, 'kategori' => $cat])) ?>">Düşük kâr marjı</a>
      <span class="small muted" style="align-self:center;margin-left:auto">Eşik: <strong>%<?= calc_format($minMargin) ?></strong> · <a href="/panel/ayarlar?tab=uyarilar">değiştir</a></span>
    </div>

    <?php if ($tab === 'maliyet'): ?>
    <div class="kpi-grid" style="grid-template-columns:repeat(3,minmax(0,1fr))">
      <div class="kpi is-hero">
        <div class="kpi-label">Maliyeti eksik ürün</div>
        <div class="kpi-value"><?= $count ?></div>
        <div class="kpi-foot">maliyet girilmeden kâr hesaplanamaz</div>
      </div>
      <div class="kpi">
        <div class="kpi-label">Toplam ürün</div>
        <div class="kpi-value"><?= $total ?></div>
        <div class="kpi-foot">katalogdaki varyant</div>
      </div>
      <div class="kpi">
        <div class="kpi-label">Eksik oranı</div>
        <div class="kpi-value"><?= $total > 0 ? view_pct($count / $total * 100) : '—' ?></div>
        <div class="kpi-foot">maliyeti girilmemiş payı</div>
      </div>
    </div>
    <?php else: ?>
    <div class="kpi-grid" style="grid-template-columns:repeat(3,minmax(0,1fr))">
      <div class="kpi is-hero">
        <div class="kpi-label">Eşiğin altında</div>
        <div class="kpi-value"><?= $count ?></div>
        <div class="kpi-foot">kâr marjı %<?= calc_format($minMargin) ?> altı</div>
      </div>
      <div class="kpi">
        <div class="kpi-label">En düşük marj</div>
        <div class="kpi-value"><?= $lowest !== null ? view_pct($lowest) : '—' ?></div>
        <div class="kpi-foot">listelenen ürünlerde</div>
      </div>
      <div class="kpi">
        <div class="kpi-label">Toplam ürün</div>
        <div class="kpi-value"><?= $total ?></div>
        <div class="kpi-foot">katalogdaki varyant</div>
      </div>
    </div>
    <?php endif; ?>

    <form class="card" method="get" action="/panel/uyarilar" style="display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap;margin-bottom:14px">
      <input type="hidden" name="tur" value="<?= view_e($tab) ?>">
      <div class="field" style="margin:0;min-width:280px">
        <label for="q">Ürün / barkod</label>
        <input class="input" id="q" name="q" value="<?= view_e($q) ?>" placeholder="Ürün adı veya barkod">
      </div>
      <div class="field" style="margin:0">
        <label for="kategori">Kategori</label>
        <select class="input" id="kategori" name="kategori">
          <option value="">Tümü</option>
          <?php foreach ($cats as $c): ?><option value="<?= view_e((string)$c) ?>" <?= $cat === (string)$c ? 'selected' : '' ?>><?= view_e((string)$c) ?></option><?php endforeach; ?>
        </select>
      </div>
      <button class="btn" type="submit">Filtrele</button>
      <a class="btn btn-ghost" href="/panel/uyarilar">Temizle</a>
    </form>

    <div class="mcard">
      <div class="mtable-wrap">
        <?php if ($tab === 'marj'): ?>
        <table class="mtable">
          <thead><tr><th>Ürün</th><th>Barkod</th><th>Kategori</th><th class="num">Satış</th><th class="num">Maliyet</th><th class="num">Kâr</th><th class="num">Marj</th><th></th></tr></thead>
          <tbody>
            <?php if (!$rows): ?><tr><td colspan="8" style="padding:26px;text-align:center;color:var(--muted)">Eşiğin altında ürün yok.</td></tr><?php endif; ?>
            <?php foreach ($rows as $r): ?>
              <tr>
                <td style="min-width:220px;white-space:normal"><div class="pcell"><?= prod_img($imgMap[(string)$r['barcode']] ?? '', mb_substr((string)($r['name'] ?? '?'), 0, 1)) ?><div class="ptitle"><?= view_e((string)($r['name'] ?? '')) ?></div></div></td>
                <td class="mono"><?= view_e((string)$r['barcode']) ?></td>
                <td><?= view_e((string)($r['category'] !== '' ? $r['category'] : '—')) ?></td>
                <td class="num"><?= view_money((float)$r['price']) ?></td>
                <td class="num"><?= view_money((float)$r['cost']) ?></td>
                <td class="num" style="color:<?= (float)$r['profit'] < 0 ? '#c01048' : 'inherit' ?>"><strong><?= view_money((float)$r['profit']) ?></strong> <?= how_button(['price' => (float)$r['price'], 'cost' => (float)$r['cost'], 'cargo' => 0, 'kar' => (float)$r['profit'], 'title' => (string)($r['name'] ?? ''), 'size' => 'Marj %' . calc_format((float)$r['margin']), 'barcode' => (string)$r['barcode'], 'foto' => (string)($imgMap[(string)$r['barcode']] ?? ''), 'lab' => 'Ürün net kârı']) ?></td>
                <td class="num"><?= view_pct((float)$r['margin']) ?></td>
                <td><a class="btn btn-sm" href="/panel/urunler?q=<?= urlencode((string)$r['barcode']) ?>">Düzenle</a></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
        <?php else: ?>
        <table class="mtable">
          <thead><tr><th>Ürün</th><th>Barkod</th><th>Kategori</th><th class="num">Satış</th><th class="num">Stok</th><th></th></tr></thead>
          <tbody>
            <?php if (!$rows): ?><tr><td colspan="6" style="padding:26px;text-align:center;color:var(--muted)">Maliyeti eksik ürün yok.</td></tr><?php endif; ?>
            <?php foreach ($rows as $r): ?>
              <tr>
                <td style="min-width:240px;white-space:normal"><div class="pcell"><?= prod_img($imgMap[(string)$r['barcode']] ?? '', mb_substr((string)($r['name'] ?? '?'), 0, 1)) ?><div class="ptitle"><?= view_e((string)($r['name'] ?? '')) ?></div></div></td>
                <td class="mono"><?= view_e((string)$r['barcode']) ?></td>
                <td><?= view_e((string)($r['category'] ?? '—')) ?></td>
                <td class="num"><?= $r['price'] !== null ? view_money((float)$r['price']) : '—' ?></td>
                <td class="num"><?= $r['stock'] !== null ? calc_format((float)$r['stock']) : '—' ?></td>
                <td><a class="btn btn-sm" href="/panel/urunler?q=<?= urlencode((string)$r['barcode']) ?>">Maliyet gir</a></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
        <?php endif; ?>
      </div>
      <?php if ($count > 500): ?><div class="hint">İlk 500 ürün gösteriliyor — daraltmak için filtre kullanın.</div><?php endif; ?>
    </div>
    <?php
    echo how_modal_html();
    echo how_modal_js();
    app_layout_end();
}

/**
 * Hakediş & Desi Kontrolü.
 *
 * Melontik'teki 3 hakediş kontrolü + desi kontrolü:
 *   kargo   → Fazla Kargo Faturası      (fatura adedi > gerçek paket adedi)
 *   komisyon→ Eksik İade Komisyon Faturası
 *   satis   → Eksik Satış Bedeli
 *   desi    → Trendyol desisi ürün desisinden büyük olan siparişler
 *
 * Ekstre (settlements) kapsamı yoksa kontroller "veri bekleniyor" der; yanlış
 * pozitif üretmemek için sessizce atlanır.
 */
function app_entitlement_page(PDO $db): void {
    $uid = app_require_user();
    app_require_feature('reports.penalty_detail');
    $mk = 'trendyol';
    [$period, $fromSql, $toSql, $from] = app_report_period();

    $kontrol = (string)($_GET['kontrol'] ?? 'kargo');
    if (!in_array($kontrol, ['kargo', 'komisyon', 'satis', 'desi'], true)) $kontrol = 'kargo';

    $coverage = settlements_coverage($db, $uid, $mk);
    $hasSettlement = (int)$coverage['rows'] > 0;

    $extraCargo = [];
    $missingSale = [];
    $unmatched = [];
    if ($hasSettlement) {
        $extraCargo = entitlement_extra_cargo($db, $uid, $mk, $fromSql, $toSql);
        $missingSale = entitlement_missing_sale($db, $uid, $mk, $fromSql, $toSql);
        $unmatched = entitlement_unmatched_commission($db, $uid, $mk, $fromSql, $toSql);
    }

    // Desi kontrolü (mevcut mantık): Trendyol desisi > ürün desisi.
    $st = $db->prepare(
        "SELECT o.id, o.order_number, o.order_date, o.desi, o.cargo, o.cargo_base, o.cargo_source, o.invoice_expected, o.sale,
                (SELECT l.barcode FROM order_lines l WHERE l.order_id = o.id LIMIT 1) AS barcode,
                (SELECT p.desi FROM products p JOIN order_lines l ON l.barcode = p.barcode
                   WHERE l.order_id = o.id AND p.user_id = o.user_id AND p.marketplace = o.marketplace LIMIT 1) AS pdesi
         FROM orders o
         WHERE o.user_id = ? AND o.marketplace = ? AND o.order_date >= ? AND o.order_date < ?
           AND LOWER(o.status) NOT IN ('cancelled','returned','unsupplied')
         ORDER BY o.order_date DESC"
    );
    $st->execute([$uid, $mk, $fromSql, $toSql]);
    $orders = $st->fetchAll(PDO::FETCH_ASSOC);

    $desiDiff = [];
    foreach ($orders as $o) {
        if ($o['desi'] !== null && $o['pdesi'] !== null && (float)$o['desi'] > (float)$o['pdesi'] + 0.01) {
            $desiDiff[] = [
                'order_number' => (string)$o['order_number'],
                'order_date' => (string)$o['order_date'],
                'barcode' => (string)($o['barcode'] ?? ''),
                'trendyol' => (float)$o['desi'],
                'product' => (float)$o['pdesi'],
                'diff' => (float)$o['desi'] - (float)$o['pdesi'],
            ];
        }
    }
    usort($desiDiff, static fn($a, $b) => $b['diff'] <=> $a['diff']);

    $extraTotal = 0.0;
    foreach ($extraCargo as $r) $extraTotal += (float)$r['extra'];
    $missingTotal = 0.0;
    foreach ($missingSale as $r) $missingTotal += (float)$r['missing'];

    $email = app_user_email($db, $uid);
    app_layout_start('Hakediş & Desi Kontrolü', '/panel/hakedis-desi', ['email' => $email]);
    app_page_head('Hakediş & Desi Kontrolü', view_date_range($fromSql, $toSql));
    app_report_tabs('/panel/hakedis-desi', $period);

    $tabs = [
        'kargo' => ['Fazla Kargo Faturası', count($extraCargo)],
        'komisyon' => ['Eksik İade Komisyonu', count($unmatched)],
        'satis' => ['Eksik Satış Bedeli', count($missingSale)],
        'desi' => ['Desi Kontrolü', count($desiDiff)],
    ];
    ?>

    <div class="tabs" style="margin-bottom:12px">
      <?php foreach ($tabs as $key => [$label, $n]): ?>
        <a class="tab<?= $kontrol === $key ? ' is-active' : '' ?>" href="<?= view_e(view_url('/panel/hakedis-desi', ['kontrol' => $key])) ?>">
          <?= view_e($label) ?><?php if ($n > 0): ?> <span class="badge"><?= $n ?></span><?php endif; ?>
        </a>
      <?php endforeach; ?>
    </div>

    <div class="kpi-grid" style="grid-template-columns:repeat(3,minmax(0,1fr))">
      <div class="kpi is-hero">
        <div class="kpi-label"><?= view_e($tabs[$kontrol][0]) ?></div>
        <div class="kpi-value"><?= $tabs[$kontrol][1] ?></div>
        <div class="kpi-foot"><?= $kontrol === 'kargo' && $extraTotal > 0 ? view_money($extraTotal) . ' fazla kesilmiş' : 'dönem içinde' ?></div>
      </div>
      <div class="kpi">
        <div class="kpi-label">Ekstre kapsamı</div>
        <div class="kpi-value" style="font-size:16px"><?= $hasSettlement ? view_date((string)$coverage['from'], false) . ' – ' . view_date((string)$coverage['to'], false) : '—' ?></div>
        <div class="kpi-foot"><?= (int)$coverage['rows'] ?> cari hesap satırı</div>
      </div>
      <div class="kpi">
        <div class="kpi-label">İncelenen sipariş</div>
        <div class="kpi-value"><?= count($orders) ?></div>
        <div class="kpi-foot">dönem içi aktif sipariş</div>
      </div>
    </div>

    <?php if (!$hasSettlement): ?>
      <div class="card">
        <div class="card-head"><h3>Veri bekleniyor</h3></div>
        <div class="hint" style="padding:14px">
          Hakediş kontrolleri Trendyol cari hesap ekstresiyle çalışır. Entegrasyon senkronu tamamlandığında
          bu ekran otomatik dolacak. (Entegrasyon → <a href="/panel/entegrasyon">senkronu çalıştır</a>)
        </div>
      </div>
    <?php elseif ($kontrol === 'kargo'): ?>
      <div class="card">
        <div class="card-head"><h3>Fazla Kargo Faturası</h3></div>
        <div class="hint" style="padding:0 14px 10px">
          Siparişe ait “Gönderi Kargo Bedeli” adedi, ekstredeki gerçek paket adedinden fazlaysa listelenir.
          Fark tutarı için Trendyol destek ekibine sipariş numarası ile kayıt açtırabilirsiniz.
        </div>
        <div class="table-wrap">
          <table class="data">
            <thead><tr><th>Sipariş</th><th>Tarih</th><th>Durum</th><th class="num">Paket</th><th class="num">Fatura</th><th class="num">Kargo</th><th class="num">Fazla</th><th class="num">İade kargo</th><th>Desiler</th></tr></thead>
            <tbody>
              <?php if (!$extraCargo): ?><tr><td colspan="9" class="muted" style="padding:26px;text-align:center">Fazla kargo faturası bulunmuyor.</td></tr><?php endif; ?>
              <?php foreach ($extraCargo as $r): ?>
                <tr>
                  <td class="mono"><?= view_e($r['order_number']) ?></td>
                  <td><?= view_date($r['order_date'], true) ?></td>
                  <td><?= view_e($r['status']) ?></td>
                  <td class="num"><?= (int)$r['packages'] ?></td>
                  <td class="num"><?= (int)$r['invoices'] ?></td>
                  <td class="num"><?= view_money((float)$r['total']) ?></td>
                  <td class="num"><strong style="color:#9F1239"><?= view_money((float)$r['extra']) ?></strong></td>
                  <td class="num"><?= (float)$r['return_cargo'] > 0 ? view_money((float)$r['return_cargo']) : '—' ?></td>
                  <td class="mono small"><?= view_e($r['desis']) ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>

    <?php elseif ($kontrol === 'komisyon'): ?>
      <div class="card">
        <div class="card-head"><h3>Eksik İade Komisyon Faturası</h3></div>
        <div class="hint" style="padding:0 14px 10px">
          İade kabul edilmiş ama cari hesapta iade komisyonu (komisyon iadesi) yansımamış siparişler.
          Tespit edilen tutar için Trendyol’dan komisyon iadesi talep edilir.
        </div>
        <div class="table-wrap">
          <table class="data">
            <thead><tr><th>Sipariş</th><th>Tarih</th><th>Durum</th><th class="num">İade adedi</th><th class="num">Geri ödenen komisyon</th><th>Sorun</th></tr></thead>
            <tbody>
              <?php if (!$unmatched): ?><tr><td colspan="6" class="muted" style="padding:26px;text-align:center">Eksik iade komisyonu bulunmuyor.</td></tr><?php endif; ?>
              <?php foreach ($unmatched as $r): ?>
                <tr>
                  <td class="mono"><?= view_e($r['order_number']) ?></td>
                  <td><?= view_date($r['order_date'], true) ?></td>
                  <td><?= view_e($r['status']) ?></td>
                  <td class="num"><?= (int)$r['returns'] ?></td>
                  <td class="num"><?= view_money((float)$r['refunded_commission']) ?></td>
                  <td><?= view_e($r['problem']) ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>

    <?php elseif ($kontrol === 'satis'): ?>
      <div class="card">
        <div class="card-head"><h3>Eksik Satış Bedeli</h3></div>
        <div class="hint" style="padding:0 14px 10px">
          Cari hesaba yansıyan net satış (satış − iade − indirim − kupon) siparişin satışından düşükse listelenir.
          Yalnızca ekstresi başlamış ve 30 günden eski siparişler kontrol edilir.
        </div>
        <div class="table-wrap">
          <table class="data">
            <thead><tr><th>Sipariş</th><th>Tarih</th><th>Durum</th><th class="num">Beklenen</th><th class="num">Yansıyan</th><th class="num">Eksik</th><th class="num">Satış</th><th class="num">İade</th><th class="num">İndirim</th><th class="num">Kupon</th></tr></thead>
            <tbody>
              <?php if (!$missingSale): ?><tr><td colspan="10" class="muted" style="padding:26px;text-align:center">Eksik satış bedeli bulunmuyor.</td></tr><?php endif; ?>
              <?php foreach ($missingSale as $r): ?>
                <tr>
                  <td class="mono"><?= view_e($r['order_number']) ?></td>
                  <td><?= view_date($r['order_date'], true) ?></td>
                  <td><?= view_e($r['status']) ?></td>
                  <td class="num"><?= view_money((float)$r['expected']) ?></td>
                  <td class="num"><?= view_money((float)$r['settled']) ?></td>
                  <td class="num"><strong style="color:#9F1239"><?= view_money((float)$r['missing']) ?></strong></td>
                  <td class="num"><?= view_money((float)$r['sale']) ?></td>
                  <td class="num"><?= (float)$r['return'] > 0 ? view_money((float)$r['return']) : '—' ?></td>
                  <td class="num"><?= (float)$r['discount'] > 0 ? view_money((float)$r['discount']) : '—' ?></td>
                  <td class="num"><?= (float)$r['coupon'] > 0 ? view_money((float)$r['coupon']) : '—' ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>

    <?php else: ?>
      <div class="card">
        <div class="card-head"><h3>Desi Farkı</h3></div>
        <div class="hint" style="padding:0 14px 10px">
          Trendyol’un siparişte bildirdiği desi, ürün ayarlarındaki desiden büyükse listelenir.
          Fazla kesilen desi kargosu için itiraz edebilirsiniz.
        </div>
        <div class="table-wrap">
          <table class="data">
            <thead><tr><th>Sipariş</th><th>Tarih</th><th>Barkod</th><th class="num">Trendyol desi</th><th class="num">Ürün desi</th><th class="num">Fark</th></tr></thead>
            <tbody>
              <?php if (!$desiDiff): ?><tr><td colspan="6" class="muted" style="padding:26px;text-align:center">Desi farkı bulunmuyor.</td></tr><?php endif; ?>
              <?php foreach ($desiDiff as $r): ?>
                <tr>
                  <td class="mono"><?= view_e($r['order_number']) ?></td>
                  <td><?= view_date($r['order_date'], true) ?></td>
                  <td class="mono"><?= view_e($r['barcode']) ?></td>
                  <td class="num"><?= calc_format($r['trendyol']) ?></td>
                  <td class="num"><?= calc_format($r['product']) ?></td>
                  <td class="num"><strong><?= calc_format($r['diff']) ?></strong></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>
    <?php endif; ?>

    <?php
    app_layout_end();
}
