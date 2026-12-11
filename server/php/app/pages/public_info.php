<?php
declare(strict_types=1);

/*
 * covisca — public bilgi sayfaları (Aşama 3).
 *   app_public_shell()   : ortak public kabuk (mevcut tasarım dili: auth-wrap/card)
 *   app_pricing_page()   : /fiyat      — paketler doğrudan DB'den (plans/plan_features/plan_limits)
 *   app_help_page()      : /yardim     — admin panelinden yönetilen yardım merkezi
 *   app_legal_page()     : /hukuki/*   — sürümlü hukuki metinler (taslak bayrağı görünür)
 */

require_once __DIR__ . '/../layout.php';
require_once __DIR__ . '/../../lib/experience.php';

/** Public kabuk: panel dışı; header + footer + hukuki bağlantılar. */
function app_public_shell(string $title, string $active, callable $content, ?PDO $db = null): void {
    if (!headers_sent()) header('Content-Type: text/html; charset=utf-8');
    ?>
<!doctype html><html lang="tr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<link rel="icon" href="/assets/brand/favicon.ico" sizes="16x16 32x32 48x48">
<link rel="icon" href="/assets/brand/favicon.svg" type="image/svg+xml">
<link rel="apple-touch-icon" href="/assets/brand/apple-touch-icon.png" sizes="180x180">
<meta name="theme-color" content="#12172B">
<title><?= view_e($title) ?> · covisca</title><link rel="stylesheet" href="/assets/app.css"></head>
<body class="public-body"><div class="auth-wrap" style="max-width:980px">
  <div style="display:flex;gap:14px;align-items:center;flex-wrap:wrap;margin-bottom:18px">
    <a href="/" style="display:inline-flex;align-items:center"><img src="/assets/brand/covisca-logo.svg" alt="Covisca" style="height:34px;display:block"></a>
    <nav style="display:flex;gap:12px;margin-left:auto;flex-wrap:wrap">
      <a href="/hakkimizda" style="<?= $active === 'hakkimizda' ? 'font-weight:700' : '' ?>">Hakkımızda</a>
      <a href="/iletisim" style="<?= $active === 'iletisim' ? 'font-weight:700' : '' ?>">İletişim</a>
      <a href="/fiyat" style="<?= $active === 'fiyat' ? 'font-weight:700' : '' ?>">Fiyatlandırma</a>
      <a href="/yardim" style="<?= $active === 'yardim' ? 'font-weight:700' : '' ?>">Yardım Merkezi</a>
      <a href="/giris">Giriş / Kayıt</a>
    </nav>
  </div>
  <?php $content(); ?>
  <footer class="small muted" style="margin-top:26px;border-top:1px solid var(--line,#2a3b55);padding-top:14px;display:flex;gap:14px;flex-wrap:wrap">
    <a href="/hukuki/privacy">Gizlilik Politikası</a>
    <a href="/hukuki/kvkk">KVKK Aydınlatma Metni</a>
    <a href="/hukuki/cookie">Çerez Politikası</a>
    <a href="/hukuki/terms">Kullanım Koşulları</a>
    <a href="/hukuki/subscription">Abonelik Sözleşmesi</a>
    <a href="/hukuki/distance_sales">Mesafeli Satış Sözleşmesi</a>
    <a href="/hukuki/digital_delivery">Teslimat Koşulları</a>
    <a href="/hukuki/refund">İptal / İade Politikası</a>
    <a href="/hakkimizda">Hakkımızda</a>
    <a href="/iletisim">İletişim</a>
    <a href="/giris?kayit=1">Kayıt Ol</a>
  </footer>
  <?php echo ($db instanceof PDO) ? payment_logos_html($db) : ''; ?>
  <?php $ci = ($db instanceof PDO) ? company_info($db) : []; if (trim((string)($ci['company_title'] ?? '')) !== ''): ?>
    <footer class="small muted" style="margin-top:12px"><?= view_e((string)$ci['company_title']) ?>
      <?php if (trim((string)$ci['company_address']) !== ''): ?> · <?= view_e((string)$ci['company_address']) ?><?php endif; ?>
      <?php if (trim((string)$ci['company_tax_no']) !== ''): ?> · VKN: <?= view_e((string)$ci['company_tax_no']) ?><?php endif; ?>
    </footer>
  <?php endif; ?>
</div></body></html>
<?php
}

/**
 * Ödeme marka şeridi. iyzico'nun resmî "footer band" görseli (iyzico ile öde + Visa, Mastercard, Troy)
 * varsa öncelikli o kullanılır; yoksa ayrı marka dosyaları render edilir. Oran/renk bozulmaz (orijinal dosya).
 *
 * Görünürlük koşulu (onaysız gösterim yok):
 *   - Gerçek ödeme aktifse (PRODUCTION + iyzico) → göster.
 *   - Ya da admin "show_payment_logos" ayarı açıkken (iyzico başvuru incelemesi hazırlığı; PRE_LAUNCH).
 *   - Bandın altında gerçek ödeme henüz açılmamışsa açıklama satırı eklenir ("hizmet altyapısı iyzico...").
 */
function payment_logos_html(PDO $db): string {
    $show = real_payment_enabled($db) || exp_setting($db, 'show_payment_logos') === '1';
    if (!$show) return '';
    $dir = __DIR__ . '/../../public/assets/pay';
    if (!is_dir($dir)) return '';
    $base = '/assets/pay';
    // 1) Resmî band (iyzico + kart markaları tek görsel)
    foreach (['iyzico-card-band.svg', 'iyzico-card-band@2x.png'] as $f) {
        if (is_file($dir . '/' . $f)) {
            $out = '<div class="small muted" style="margin-top:10px;display:flex;align-items:center;flex-wrap:wrap">'
                . '<img src="' . $base . '/' . $f . '" alt="iyzico ile öde — Visa, Mastercard, Troy" '
                . 'style="height:26px;width:auto;max-width:260px;vertical-align:middle;margin-right:10px">';
            if (!real_payment_enabled($db)) {
                $out .= '<span>Ödeme altyapısı iyzico üzerinden sağlanacaktır (başvuru incelemesi sürüyor).</span>';
            }
            return $out . '</div>';
        }
    }
    // 2) Yedek: ayrı marka dosyaları
    $out = [];
    foreach (['iyzico', 'visa', 'mastercard', 'troy'] as $brand) {
        foreach (['svg', 'png', 'webp'] as $ext) {
            $f = $dir . '/' . $brand . '.' . $ext;
            if (is_file($f)) {
                $out[] = '<img src="' . $base . '/' . $brand . '.' . $ext . '" alt="' . htmlspecialchars($brand, ENT_QUOTES, 'UTF-8')
                    . '" style="height:22px;width:auto;vertical-align:middle;margin:0 8px 0 0">';
                break;
            }
        }
    }
    if (!$out) return '';
    return '<div class="small muted" style="margin-top:10px;display:flex;align-items:center">Ödeme: ' . implode('', $out) . '</div>';
}

/** / — public ana sayfa (PRE_LAUNCH'ta açık; iyzico incelemesi için giriş vitrini). */
function app_home_page(PDO $db): void {
    $plans = [];
    try {
        $plans = $db->query('SELECT name, price_monthly FROM plans WHERE is_public = 1 AND is_active = 1 AND price_monthly > 0 ORDER BY sort_order, id LIMIT 4')->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {}
    app_public_shell('Trendyol satıcıları için net kâr analizi', 'anasayfa', static function () use ($plans, $db) { ?>
  <div class="card">
    <h1 style="font-size:30px;margin:0 0 10px">Trendyol kârınızı <b style="color:#39bdf8">net</b> görün.</b></h1>
    <p style="font-size:16px;line-height:1.7;margin:0">Sipariş bazında net kâr: komisyon, kargo, iade, ceza ve ek giderler dahil.
       Maliyeti tanımladıktan sonra her siparişin gerçek kârını, ürün ve kategori kırılımını, hakediş risklerini görün.</p>
    <div style="display:flex;gap:10px;margin-top:14px;flex-wrap:wrap">
      <a class="btn" href="/fiyat">Paketleri ve fiyatları gör</a>
      <a class="btn ghost" href="/giris?kayit=1">Ücretsiz denemeyi başlat</a>
      <a class="btn ghost" href="/yardim">Yardım Merkezi</a>
    </div>
  </div>
  <div class="grid g3" style="margin-top:14px">
    <div class="card"><h3>Sipariş net kâr</h3><p class="small">Kargo tarife/hakediş ayrımı, komisyon tahmini→gerçek, iade zararı, ekstra giderler.</p></div>
    <div class="card"><h3>Ürün &amp; kategori</h3><p class="small">Ürün kârlılığı, kategori kırılımı, maliyeti eksik uyarıları.</p></div>
    <div class="card"><h3>Promosyon araçları</h3><p class="small">Flash/Plus/etiket tarifeleri, kampanya kârlılığı, indirimler.</p></div>
  </div>
  <?php if ($plans): ?>
  <div class="card" style="margin-top:14px">
    <h3>Paketler</h3>
    <?php foreach ($plans as $p): ?>
      <p class="small" style="margin:6px 0"><?= view_e((string)$p['name']) ?> —
        <?= number_format((float)$p['price_monthly'], 2, ',', '.') ?> ₺/ay · <a href="/fiyat">ayrıntı</a></p>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
<?php }, $db);
}

/** /hakkimizda — iyzico başvuru gereksinimi. */
function app_about_page(PDO $db): void {
    $ci = company_info($db);
    $about = trim((string)exp_setting($db, 'about_text'));
    app_public_shell('Hakkımızda', 'hakkimizda', static function () use ($ci, $db, $about) { ?>
  <div class="card">
    <h1 style="margin:0 0 10px;font-size:26px">Hakkımızda</h1>
    <?php if ($about !== ''): ?>
      <div style="white-space:pre-wrap;line-height:1.8"><?= view_e($about) ?></div>
    <?php else: ?>
    <p style="line-height:1.8">Covisca; Trendyol satıcılarının sipariş, maliyet ve kâr verilerini tek panelde
       birleştiren bir <strong>dijital abonelik (SaaS) hizmetidir</strong>. Hizmetimiz aylık/yıllık abonelikle sunulur;
       tüm veriler müşteriye aittir ve KVKK kapsamında korunur.</p>
    <?php endif; ?>
    <h3 style="margin-top:16px">Şirket bilgileri</h3>
    <?php if (trim((string)$ci['company_title']) !== ''): ?>
      <p class="small" style="line-height:1.9">
        <strong><?= view_e((string)$ci['company_title']) ?></strong><br>
        <?= view_e((string)$ci['company_address']) ?><br>
        Vergi Dairesi/No: <?= view_e((string)$ci['company_tax_office']) ?> / <?= view_e((string)$ci['company_tax_no']) ?><br>
        MERSİS/Sicil: <?= view_e((string)$ci['company_registry_no']) ?><br>
        Telefon: <?= view_e((string)$ci['company_phone']) ?> · E-posta: <?= view_e((string)exp_setting($db, 'support_email')) ?>
        <?php if (trim((string)$ci['company_kep']) !== ''): ?><br>KEP: <?= view_e((string)$ci['company_kep']) ?><?php endif; ?>
      </p>
    <?php else: ?>
      <p class="small muted">Şirket bilgileri yayınlanmak üzere hazırlanıyor. Sorularınız için:
        <?= view_e((string)exp_setting($db, 'support_email')) ?></p>
    <?php endif; ?>
    <p class="small" style="margin-top:14px">Destek ve iş modeli: <a href="/iletisim">İletişim</a> ·
       Fiyatlar: <a href="/fiyat">Fiyatlandırma</a></p>
  </div>
<?php }, $db);
}

/** /iletisim — iyzico başvuru gereksinimi (unvan, adres, telefon, e-posta, sicil). */
function app_contact_page(PDO $db): void {
    $ci = company_info($db);
    $support = (string)exp_setting($db, 'support_email');
    app_public_shell('İletişim', 'iletisim', static function () use ($ci, $support, $db) { ?>
  <div class="card">
    <h1 style="margin:0 0 10px;font-size:26px">İletişim</h1>
    <?php if (trim((string)$ci['company_title']) !== ''): ?>
      <table style="line-height:1.9">
        <tr><td class="small muted">Ticari unvan</td><td><?= view_e((string)$ci['company_title']) ?></td></tr>
        <tr><td class="small muted">Adres</td><td><?= view_e((string)$ci['company_address']) ?></td></tr>
        <tr><td class="small muted">Vergi dairesi / no</td><td><?= view_e((string)$ci['company_tax_office']) ?> / <?= view_e((string)$ci['company_tax_no']) ?></td></tr>
        <tr><td class="small muted">MERSİS / sicil no</td><td><?= view_e((string)$ci['company_registry_no']) ?></td></tr>
        <tr><td class="small muted">Telefon</td><td><?= view_e((string)$ci['company_phone']) ?></td></tr>
        <tr><td class="small muted">Destek e-posta</td><td><a href="mailto:<?= view_e($support) ?>"><?= view_e($support) ?></a></td></tr>
        <?php if (trim((string)$ci['company_kep']) !== ''): ?><tr><td class="small muted">KEP</td><td><?= view_e((string)$ci['company_kep']) ?></td></tr><?php endif; ?>
      </table>
    <?php else: ?>
      <p class="small muted">İletişim bilgileri hazırlanıyor. Sorularınız için: <?= view_e($support) ?></p>
    <?php endif; ?>
    <p class="small" style="margin-top:14px;line-height:1.8">Abonelik, ödeme, erişim, iptal ve iade talepleriniz için
      kayıtlı e-posta adresinizden bize ulaşabilirsiniz. Başvurunuzda talebinizi ve varsa işlem referansını belirtin.</p>
    <p class="small" style="margin-top:10px">Destek talepleri için oturum açtıktan sonra
      <a href="/panel/destek">Destek</a> ekranını kullanabilirsiniz.</p>
  </div>
<?php }, $db);
}

/** /fiyat — paket/fiyat verisi tek kaynak: DB. Statik fiyat yazılmaz. (Panel routes'ta pricing_margin.php önceliklidir.) */
if (!function_exists('app_pricing_page')) {
function app_pricing_page(PDO $db): void {
    $plans = [];
    $featuresByPlan = [];
    try {
        $plans = $db->query('SELECT * FROM plans WHERE is_public = 1 AND is_active = 1 AND price_monthly > 0 ORDER BY sort_order, id')->fetchAll(PDO::FETCH_ASSOC);
        foreach ($plans as $p) {
            $st = $db->prepare('SELECT feature_key FROM plan_features WHERE plan_id = ? AND enabled = 1 ORDER BY feature_key');
            $st->execute([(int)$p['id']]);
            $featuresByPlan[(int)$p['id']] = $st->fetchAll(PDO::FETCH_COLUMN);
        }
    } catch (Throwable $e) {}
    app_public_shell('Fiyatlandırma', 'fiyat', static function () use ($plans, $featuresByPlan) { ?>
  <div class="card">
    <h1 style="margin:0 0 6px;font-size:26px">Fiyatlandırma</h1>
    <p class="small muted" style="margin:0">Paketler ve fiyatlar anlık olarak sistemden gelir; satın alma anında fiyatınız dondurulur.</p>
  </div>
  <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:14px;margin-top:14px">
    <?php if (!$plans): ?>
      <div class="card"><p>Paket bilgisi şu an görüntülenemiyor.</p></div>
    <?php endif; ?>
    <?php foreach ($plans as $p):
        $feats = $featuresByPlan[(int)$p['id']] ?? [];
        if (function_exists('sub_feature_label')) {
            $feats = array_map(static fn(string $k): string => sub_feature_label($k), $feats);
        }
        $period = (float)$p['price_yearly'] > 0 && (float)$p['price_monthly'] > 0
            ? 'Aylık ' . number_format((float)$p['price_monthly'], 2, ',', '.') . ' ₺ · Yıllık ' . number_format((float)$p['price_yearly'], 0, ',', '.') . ' ₺'
            : number_format((float)$p['price_monthly'], 2, ',', '.') . ' ₺ / ay';
    ?>
    <div class="card">
      <h2 style="margin:0 0 4px"><?= view_e((string)$p['name']) ?></h2>
      <div style="font-size:20px;font-weight:700;margin-bottom:10px"><?= view_e($period) ?></div>
      <?php if ($feats): ?>
        <ul class="small" style="margin:10px 0;padding-left:18px;line-height:1.7">
          <?php foreach ($feats as $f): ?><li><?= view_e((string)$f) ?></li><?php endforeach; ?>
        </ul>
      <?php endif; ?>
      <a class="btn" style="margin-top:10px;display:inline-block" href="/giris?kayit=1">Ücretsiz denemeyi başlat</a>
    </div>
    <?php endforeach; ?>
  </div>
  <div class="card small muted" style="margin-top:14px">İptal eden müşteri dönem sonuna kadar erişir; tam iade erişimi kapatır.
    Ayrıntılar için <a href="/hukuki/refund">İptal / İade Politikası</a>.</div>
<?php }, $db);
}
}

/** /yardim ve /yardim/{slug} */
function app_help_page(PDO $db, string $slug = ''): void {
    if ($slug !== '') {
        $article = help_article_public($db, $slug);
        if ($article === null) {
            http_response_code(404);
            app_public_shell('Yardım', 'yardim', static function () { ?>
              <div class="card"><h1>Yazı bulunamadı</h1><p><a class="btn" href="/yardim">Yardım Merkezi'ne dön</a></p></div>
            <?php });
            return;
        }
        app_public_shell((string)$article['title'], 'yardim', static function () use ($article) { ?>
          <div class="card">
            <p class="small muted"><a href="/yardim">← Yardım Merkezi</a></p>
            <h1 style="margin:6px 0"><?= view_e((string)$article['title']) ?></h1>
            <div style="white-space:pre-wrap;line-height:1.75"><?= view_e((string)$article['body']) ?></div>
          </div>
        <?php });
        return;
    }
    $articles = help_articles_public($db);
    app_public_shell('Yardım Merkezi', 'yardim', static function () use ($articles) { ?>
      <div class="card">
        <h1 style="margin:0 0 6px;font-size:26px">Yardım Merkezi</h1>
        <p class="small muted" style="margin:0">İçerikler sistem yöneticileri tarafından güncellenir.</p>
      </div>
      <div class="card" style="margin-top:14px">
        <?php if (!$articles): ?><p>Henüz yayınlanmış içerik yok.</p><?php endif; ?>
        <ul style="margin:0;padding-left:18px;line-height:2">
          <?php foreach ($articles as $a): ?>
            <li><a href="/yardim/<?= view_e((string)$a['slug']) ?>"><?= view_e((string)$a['title']) ?></a>
                <span class="small muted">(<?= view_e((string)$a['category']) ?>)</span></li>
          <?php endforeach; ?>
        </ul>
      </div>
    <?php }, $db);
}

/** /hukuki/{kind} — sürümlü hukuki metinler. */
function app_legal_page(PDO $db, string $kind): void {
    if (!in_array($kind, COVISCA_LEGAL_KINDS, true)) {
        http_response_code(404);
        app_public_shell('Bulunamadı', '', static function () { ?>
          <div class="card"><h1>Sayfa bulunamadı</h1></div>
        <?php });
        return;
    }
    $row = legal_current($db, $kind);
    $titles = ['privacy' => 'Gizlilik Politikası', 'kvkk' => 'KVKK Aydınlatma Metni',
               'terms' => 'Kullanım Koşulları', 'subscription' => 'Abonelik Sözleşmesi',
               'refund' => 'İptal / İade Politikası', 'cookie' => 'Çerez Politikası',
               'distance_sales' => 'Mesafeli Satış Sözleşmesi', 'digital_delivery' => 'Dijital Teslimat Koşulları'];
    app_public_shell($titles[$kind], '', static function () use ($row, $kind, $titles) { ?>
      <div class="card">
        <h1 style="margin:0 0 4px;font-size:24px"><?= view_e($titles[$kind]) ?></h1>
        <?php if ($row !== null): ?>
          <p class="small muted" style="margin:0">
            Sürüm: <?= view_e((string)$row['version']) ?> ·
            <?= (int)$row['is_current'] === 1 ? 'yürürlükte' : 'arşiv' ?>
            <?php if (legal_is_draft($row)): ?>
              · <strong style="color:#f0b429">TASLAK — hukuki uzman onayı bekliyor</strong>
            <?php endif; ?>
          </p>
        <?php else: ?>
          <p class="small muted" style="margin:0">Bu metin için yayınlanmış sürüm yok.</p>
        <?php endif; ?>
        <div style="white-space:pre-wrap;line-height:1.75;margin-top:14px">
<?= $row !== null ? view_e((string)$row['body']) : 'Metin hazırlanıyor.' ?>
        </div>
      </div>
    <?php }, $db);
}
