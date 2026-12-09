<?php
declare(strict_types=1);

/*
 * covisca — Uyarı Sayfası (zararına satış) + Hakediş & Desi Kontrolü.
 */

require_once __DIR__ . '/../layout.php';
require_once __DIR__ . '/reports.php';
require_once __DIR__ . '/../../lib/cargo.php';
require_once __DIR__ . '/../../lib/settings.php';

function app_alerts_page(PDO $db): void {
    $uid = app_require_user();
    $mk = 'trendyol';

    $q = trim((string)($_GET['q'] ?? ''));
    $cat = trim((string)($_GET['kategori'] ?? ''));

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

    $st = $db->prepare('SELECT COUNT(*) c FROM products WHERE user_id = ? AND marketplace = ?');
    $st->execute([$uid, $mk]);
    $total = (int)$st->fetchColumn();

    $st = $db->prepare("SELECT barcode, name, category, price, stock FROM products WHERE $w ORDER BY name LIMIT 500");
    $st->execute($args);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);

    $st = $db->prepare("SELECT category FROM products WHERE user_id = ? AND marketplace = ? AND category IS NOT NULL AND category <> '' GROUP BY category ORDER BY category");
    $st->execute([$uid, $mk]);
    $cats = $st->fetchAll(PDO::FETCH_COLUMN);

    $email = app_user_email($db, $uid);
    app_layout_start('Uyarı Sayfası', '/panel/uyarilar', ['email' => $email]);
    app_page_head('Uyarı Sayfası', 'Maliyeti girilmemiş ürünler · ' . $count . ' ürün');
    ?>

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

    <form class="card" method="get" action="/panel/uyarilar" style="display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap;margin-bottom:14px">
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
        <table class="mtable">
          <thead><tr><th>Ürün</th><th>Barkod</th><th>Kategori</th><th class="num">Satış</th><th class="num">Stok</th><th></th></tr></thead>
          <tbody>
            <?php if (!$rows): ?><tr><td colspan="6" style="padding:26px;text-align:center;color:var(--muted)">Maliyeti eksik ürün yok.</td></tr><?php endif; ?>
            <?php foreach ($rows as $r): ?>
              <tr>
                <td style="min-width:240px;white-space:normal"><?= view_e((string)($r['name'] ?? '')) ?></td>
                <td class="mono"><?= view_e((string)$r['barcode']) ?></td>
                <td><?= view_e((string)($r['category'] ?? '—')) ?></td>
                <td class="num"><?= $r['price'] !== null ? view_money((float)$r['price']) : '—' ?></td>
                <td class="num"><?= $r['stock'] !== null ? calc_format((float)$r['stock']) : '—' ?></td>
                <td><a class="btn btn-sm" href="/panel/urunler?q=<?= urlencode((string)$r['barcode']) ?>">Maliyet gir</a></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php if ($count > 500): ?><div class="hint">İlk 500 ürün gösteriliyor — daraltmak için filtre kullanın.</div><?php endif; ?>
    </div>
    <?php
    app_layout_end();
}

function app_entitlement_page(PDO $db): void {
    $uid = app_require_user();
    $mk = 'trendyol';
    [$period, $fromSql, $toSql, $from] = app_report_period();

    $rates = cargo_rates_load($db, $uid, $mk);

    // Sipariş bazında: ilk satırın barkodu + ürün desisi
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

    $overCargo = [];
    $desiDiff = [];
    foreach ($orders as $o) {
        // Gidiş (outbound) fatura tutarı ile beklenen tarife karşılaştırılır; iade bacağı hariç.
        $fee = $o['cargo_base'] !== null ? (float)$o['cargo_base'] : (float)$o['cargo'];
        // Melontik "fazla kargo faturası": fatura tutarı, kalemin KENDİ desisinin taşıyıcı
        // tarifesinden yüksekse uyarı. (Ürün desisiyle kıyaslamak yanlış pozitif üretiyordu.)
        $expected = $o['invoice_expected'] !== null ? (float)$o['invoice_expected'] : null;
        if (($o['cargo_source'] ?? '') === 'fatura' && $expected !== null && $fee > $expected + 0.5) {
            $overCargo[] = [
                'order_number' => (string)$o['order_number'],
                'order_date' => (string)$o['order_date'],
                'barcode' => (string)($o['barcode'] ?? ''),
                'desi' => $o['desi'] !== null ? (float)$o['desi'] : null,
                'invoice' => $fee,
                'estimate' => $expected,
                'diff' => $fee - $expected,
            ];
        }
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
    usort($overCargo, static fn($a, $b) => $b['diff'] <=> $a['diff']);
    usort($desiDiff, static fn($a, $b) => $b['diff'] <=> $a['diff']);

    $overTotal = 0.0;
    foreach ($overCargo as $r) $overTotal += $r['diff'];

    $email = app_user_email($db, $uid);
    app_layout_start('Hakediş & Desi Kontrolü', '/panel/hakedis-desi', ['email' => $email]);
    app_page_head('Hakediş & Desi Kontrolü', view_date($fromSql) . ' – ' . view_date($toSql));
    app_report_tabs('/panel/hakedis-desi', $period);
    ?>

    <div class="kpi-grid" style="grid-template-columns:repeat(3,minmax(0,1fr))">
      <div class="kpi">
        <div class="kpi-label">Fazla kargo faturası</div>
        <div class="kpi-value"><?= count($overCargo) ?></div>
        <div class="kpi-foot"><?= view_money($overTotal) ?> fazla kesilmiş</div>
      </div>
      <div class="kpi">
        <div class="kpi-label">Desi farkı</div>
        <div class="kpi-value"><?= count($desiDiff) ?></div>
        <div class="kpi-foot">Trendyol desisi ürün desisinden yüksek</div>
      </div>
      <div class="kpi">
        <div class="kpi-label">İncelenen sipariş</div>
        <div class="kpi-value"><?= count($orders) ?></div>
        <div class="kpi-foot">dönem içi aktif sipariş</div>
      </div>
    </div>

    <div class="card" style="margin-bottom:14px">
      <div class="card-head"><h3>Fazla Kargo Faturası</h3></div>
      <div class="table-wrap">
        <table class="data">
          <thead><tr><th>Sipariş</th><th>Tarih</th><th>Barkod</th><th class="num">Desi</th><th class="num">Fatura</th><th class="num">Tahmin</th><th class="num">Fark</th></tr></thead>
          <tbody>
            <?php if (!$overCargo): ?><tr><td colspan="7" class="muted" style="padding:22px;text-align:center">Fazla kargo faturası bulunmuyor.</td></tr><?php endif; ?>
            <?php foreach ($overCargo as $r): ?>
              <tr>
                <td class="mono"><?= view_e($r['order_number']) ?></td>
                <td><?= view_date($r['order_date'], true) ?></td>
                <td class="mono"><?= view_e($r['barcode']) ?></td>
                <td class="num"><?= $r['desi'] !== null ? calc_format($r['desi']) : '—' ?></td>
                <td class="num"><?= view_money($r['invoice']) ?></td>
                <td class="num"><?= view_money($r['estimate']) ?></td>
                <td class="num"><strong style="color:#9F1239"><?= view_money($r['diff']) ?></strong></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>

    <div class="card">
      <div class="card-head"><h3>Desi Farkı</h3></div>
      <div class="table-wrap">
        <table class="data">
          <thead><tr><th>Sipariş</th><th>Tarih</th><th>Barkod</th><th class="num">Trendyol desi</th><th class="num">Ürün desi</th><th class="num">Fark</th></tr></thead>
          <tbody>
            <?php if (!$desiDiff): ?><tr><td colspan="6" class="muted" style="padding:22px;text-align:center">Desi farkı bulunmuyor.</td></tr><?php endif; ?>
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
    <?php
    app_layout_end();
}
