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
require_once __DIR__ . '/../public_seo.php';
require_once __DIR__ . '/../profit_composition.php';
require_once __DIR__ . '/../../lib/experience.php';

/** Public kabuk: panel dışı; header + footer + hukuki bağlantılar. */
function app_public_shell(
    string $title,
    string $active,
    callable $content,
    ?PDO $db = null,
    ?string $canonicalPath = null,
    string $description = ''
): void {
    if (!headers_sent()) header('Content-Type: text/html; charset=utf-8');
    $pageTitle = $title . ' · Covisca';
    $canonical = $canonicalPath === null ? null : COVISCA_SEO_ORIGIN . $canonicalPath;
    $ci = ($db instanceof PDO) ? company_info($db) : [];
    $band = ($db instanceof PDO) ? payment_logos_html($db) : '';
    ?>
<!doctype html><html lang="tr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<link rel="icon" href="/assets/brand/favicon.svg" type="image/svg+xml">
<meta name="theme-color" content="#0B1220">
<title><?= view_e($pageTitle) ?></title>
<?php if ($description !== ''): ?>
<meta name="description" content="<?= view_e($description) ?>">
<meta property="og:description" content="<?= view_e($description) ?>">
<?php endif; ?>
<?php if ($canonical !== null): ?>
<link rel="canonical" href="<?= view_e($canonical) ?>">
<meta property="og:type" content="website">
<meta property="og:title" content="<?= view_e($pageTitle) ?>">
<meta property="og:url" content="<?= view_e($canonical) ?>">
<meta property="og:site_name" content="Covisca">
<meta property="og:locale" content="tr_TR">
<?php endif; ?>
<?php if ($canonicalPath === '/'): ?>
<script type="application/ld+json"><?= json_encode([
    '@context' => 'https://schema.org',
    '@type' => 'WebSite',
    'name' => 'Covisca',
    'url' => $canonical,
], JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) ?></script>
<?php endif; ?>
<link rel="stylesheet" href="/assets/tokens.css?v=<?= (int)@filemtime(__DIR__ . '/../../public/assets/tokens.css') ?>">
<link rel="stylesheet" href="/assets/app.css?v=<?= (int)@filemtime(__DIR__ . '/../../public/assets/app.css') ?>">
<?php app_brand_link(); ?>
<link rel="stylesheet" href="/assets/site.css?v=<?= (int)filemtime(__DIR__ . '/../../public/assets/site.css') ?>">
<?php if ($active === 'anasayfa'): ?>
<script src="/assets/finance-chart.js?v=<?= (int)filemtime(__DIR__ . '/../../public/assets/finance-chart.js') ?>" defer></script>
<?php endif; ?></head>
<body class="cv-body">
<a class="brand-skip" href="#site-content">İçeriğe geç</a>
<header class="cv-head"><div class="cv-head-in">
  <a class="cv-brand" href="/" aria-label="Covisca ana sayfa"><img src="/assets/brand/covisca-logo-koyu-zemin.svg" alt="Covisca"></a>
  <nav class="cv-nav" aria-label="Site menüsü">
    <a href="/#nasil">Nasıl çalışır</a>
    <a href="/fiyat"<?= $active === 'fiyat' ? ' class="cv-on" aria-current="page"' : '' ?>>Paketler</a>
    <a href="/yardim"<?= $active === 'yardim' ? ' class="cv-on" aria-current="page"' : '' ?>>Yardım</a>
    <a href="/iletisim"<?= $active === 'iletisim' ? ' class="cv-on" aria-current="page"' : '' ?>>İletişim</a>
  </nav>
  <div class="cv-account"><a href="/giris">Giriş yap</a><a class="cv-cta" href="/giris?kayit=1">Ücretsiz dene</a></div>
</div></header>
<main class="cv-main" id="site-content" tabindex="-1"><?php $content(); ?></main>
<footer class="cv-foot"><div class="cv-foot-in">
  <div>
    <img src="/assets/brand/covisca-logo-koyu-zemin.svg" alt="Covisca" class="cv-footer-logo">
    <p style="font-size:13px;line-height:1.7;margin:0 0 8px">Trendyol satıcıları için sipariş bazında<br>gerçek net kâr analizi.</p>
    <?php if ($band !== ''): ?><div class="cv-band" style="margin-top:12px;background:#fff;border-radius:10px;padding:10px 14px;display:inline-block"><?= $band ?></div><?php endif; ?>
  </div>
  <div><h4>ÜRÜN</h4>
    <a href="<?= COVISCA_PROFIT_GUIDE_PATH ?>">Trendyol kâr hesaplama</a><a href="/fiyat">Fiyatlandırma</a><a href="/yardim">Yardım Merkezi</a><a href="/giris">Giriş / Kayıt</a><a href="/panel/destek">Destek</a>
  </div>
  <div><h4>HUKUKİ</h4>
    <a href="/hukuki/privacy">Gizlilik Politikası</a><a href="/hukuki/kvkk">KVKK Aydınlatma Metni</a><a href="/hukuki/cookie">Çerez Politikası</a>
    <a href="/hukuki/terms">Kullanım Koşulları</a><a href="/hukuki/subscription">Abonelik Sözleşmesi</a>
    <a href="/hukuki/distance_sales">Mesafeli Satış</a><a href="/hukuki/digital_delivery">Teslimat Koşulları</a><a href="/hukuki/refund">İptal / İade</a>
  </div>
  <div><h4>İLETİŞİM</h4>
    <a href="/hakkimizda">Hakkımızda</a><a href="/iletisim">İletişim</a>
    <a href="mailto:info@covisca.com">info@covisca.com</a>
    <a href="tel:05449147647">0544 914 76 47</a>
    <?php if (trim((string)($ci['company_address'] ?? '')) !== ''): ?><p style="font-size:12px;line-height:1.7;margin:6px 0 0"><?= view_e((string)$ci['company_address']) ?></p><?php endif; ?>
    <?php if (trim((string)($ci['company_tax_no'] ?? '')) !== ''): ?><p style="font-size:12px;margin:2px 0 0">VKN: <?= view_e((string)$ci['company_tax_no']) ?> · Pendik VD</p><?php endif; ?>
  </div>
</div>
<div class="cv-copy">© <?= date('Y') ?> Covisca · Ümit Aslan. Tüm hakları saklıdır.</div>
</footer></body></html>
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
            return '<div class="small muted" style="margin-top:10px;display:flex;align-items:center;flex-wrap:wrap">'
                . '<img src="' . $base . '/' . $f . '" alt="iyzico ile öde — Visa, Mastercard, Troy" '
                . 'style="height:26px;width:auto;max-width:260px;vertical-align:middle;margin-right:10px"></div>';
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
        $plans = $db->query('SELECT name, price_monthly, price_yearly FROM plans WHERE is_public = 1 AND is_active = 1 AND price_monthly > 0 ORDER BY sort_order, id LIMIT 4')->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {}
    app_public_shell('Trendyol Satıcıları İçin Net Kâr Analizi', 'anasayfa', static function () use ($plans, $db) { ?>
  <section class="cv-hero cv-home-hero">
    <div class="cv-hero-grid">
      <div class="cv-hero-copy">
        <p class="cv-eyebrow">Trendyol satıcıları için</p>
        <h1>Trendyol satışlarının net kârını gör</h1>
        <p>Ürün maliyeti, kargo, komisyon ve reklam giderlerini tek yerde gör. Hangi ürünün kazandırdığını ve hangi kampanya fiyatının kâr bıraktığını hesapla.</p>
        <div class="cv-actions">
          <a class="cv-btn" href="/giris?kayit=1">Ücretsiz dene</a>
          <a class="cv-btn ghost" href="#nasil">Nasıl çalışır?</a>
        </div>
        <p class="cv-trial-note">7 gün deneme · Kredi kartı gerekmez</p>
      </div>
      <?php app_profit_composition([
          'orders' => ['count' => 63, 'sale' => 42519.0, 'profit' => 10794.53, 'cost' => 15752.30],
          'real_profit' => 8054.53,
      ], 'Örnek mağaza', true); ?>
    </div>
  </section>

  <section class="cv-section" id="ozellikler">
    <h2>Üründen siparişe kârını takip et</h2>
    <div class="cv-feature-ledger">
      <article><h3>Mağaza performansı</h3><p>Bugünü dünün aynı saatine göre karşılaştır. Ürün ve kategori bazında kâra en çok katkı yapanları gör.</p></article>
      <article><h3>Promosyon kararları</h3><p>Komisyon tarifesi, Plus, Flash ve kampanya dosyalarında fiyat seçmeden önce maliyeti ve kârı hesapla.</p></article>
      <article><h3>İade ve gider kontrolü</h3><p>İade kargo zararını, reklam harcamalarını ve maliyeti eksik siparişleri ayrı ayrı incele.</p></article>
    </div>
  </section>

  <section class="cv-section cv-setup" id="nasil">
    <h2>İlk kârlılık raporuna ulaş</h2>
    <ol class="cv-steps">
      <li class="cv-step"><b>Trendyol mağazanı bağla</b><p>Satıcı bilgilerini gir. Ürün ve sipariş verileri mağazandan alınır.</p></li>
      <li class="cv-step"><b>Ürün maliyetlerini ekle</b><p>Maliyetleri ürün bazında ya da Excel dosyasıyla toplu gir.</p></li>
      <li class="cv-step"><b>Kârını incele</b><p>Mağaza Özetini açarak sipariş kârı, dönem giderleri ve net sonucu gör.</p></li>
    </ol>
    <p><a href="<?= COVISCA_PROFIT_GUIDE_PATH ?>">Örnek siparişle Trendyol kâr hesaplamasını incele</a></p>
  </section>

  <?php if ($plans): ?>
    <section class="cv-section">
      <h2>Mağazana uygun paket</h2>
      <div class="cv-grid g2 cv-home-plans">
        <?php foreach ($plans as $p): ?>
          <div class="cv-card">
            <h3><?= view_e((string)$p['name']) ?></h3>
            <p class="cv-plan-price"><?= view_money((float)$p['price_monthly']) ?> <small>/ ay</small></p>
          </div>
        <?php endforeach; ?>
      </div>
      <a class="cv-btn ghost" href="/fiyat">Paketleri karşılaştır</a>
    </section>
  <?php endif; ?>
<?php }, $db, '/',
    'Trendyol mağazanı bağla. Sipariş bazında net kârı, komisyon ve kargo kesintilerini, ürün maliyetlerini ve reklam giderlerini Covisca’da takip et.');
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
<?php }, $db, '/hakkimizda',
    'Covisca’nın Trendyol satıcıları için sipariş, maliyet ve kârlılık verilerini nasıl bir araya getirdiğini öğren.');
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
<?php }, $db, '/iletisim',
    'Covisca ekibine abonelik, Trendyol mağaza bağlantısı, ödeme ve destek taleplerin için ulaş.');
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
    app_public_shell('Trendyol Kâr Takip Paketleri ve Fiyatları', 'fiyat', static function () use ($plans, $featuresByPlan) { ?>
  <header class="cv-page-heading">
    <div>
      <h1>Paketler ve fiyatlar</h1>
      <p>Her abonelik tek mağaza için geçerlidir. 7 günlük denemeyi kart bilgisi girmeden başlatabilirsin.</p>
    </div>
    <div class="cv-switch" id="cvSwitch" aria-label="Ödeme dönemi">
      <button type="button" class="on" data-cv-period="m" aria-pressed="true">Aylık</button>
      <button type="button" data-cv-period="y" aria-pressed="false">Yıllık</button>
    </div>
  </header>
  <div class="cv-grid g2 cv-price-grid">
    <?php if (!$plans): ?>
      <div class="cv-card"><p>Paket bilgisi şu an görüntülenemiyor.</p></div>
    <?php endif; ?>
    <?php foreach ($plans as $i => $p):
        $feats = $featuresByPlan[(int)$p['id']] ?? [];
        if (function_exists('sub_feature_label')) {
            $feats = array_map(static fn(string $k): string => sub_feature_label($k), $feats);
        }
        $isPro = mb_stripos((string)$p['name'], 'pro') !== false || $i === count($plans) - 1;
        $yearly = (float)$p['price_yearly'];
    ?>
    <div class="cv-card cv-price-card<?= $isPro ? ' is-pro' : '' ?>">
      <h2 style="margin:0 0 2px;font-size:18px"><?= view_e((string)$p['name']) ?></h2>
      <div style="font-size:32px;font-weight:800;margin:8px 0 2px"><span class="cv-pm"><?= number_format((float)$p['price_monthly'], 2, ',', '.') ?> ₺<span style="font-size:14px;font-weight:400;color:#5a6b85"> /ay</span></span><span class="cv-py" hidden><?= number_format((float)$yearly, 2, ',', '.') ?> ₺<span style="font-size:14px;font-weight:400;color:#5a6b85"> /yıl</span></span></div>
      <?php if ($yearly > 0): ?><div class="small cv-yr-note" style="color:#5a6b85;margin-bottom:12px" hidden>Yıllık ödemede <strong><?= number_format($yearly / 12, 2, ',', '.') ?> ₺/ay'a gelir</strong> — 1 yıl erişim</div><?php endif; ?>
      <?php if ($feats): ?>
        <ul class="cv-price-features">
          <?php foreach ($feats as $f): ?><li style="border-bottom:1px solid #eef3fb;font-size:13.5px">✓ <?= view_e((string)$f) ?></li><?php endforeach; ?>
        </ul>
      <?php endif; ?>
      <a class="cv-btn cv-price-action" href="/giris?kayit=1"><?= $isPro ? 'Profesyoneli dene' : 'Ücretsiz denemeyi başlat' ?></a>
    </div>
    <?php endforeach; ?>
  </div>
  <div class="cv-card small" style="margin-top:18px;line-height:1.8">
    <strong>Bilmeniz gerekenler:</strong> Denemede kart bilgisi alınmaz ve süre sonunda otomatik ücret çekilmez.
    Ücretli erişim ödemeniz doğrulandıktan sonra etkinleşir. Abonelik dönem sonunda sona erer; yenileme için
    yeni sipariş ve onay gerekir. İptal için Abonelik ekranı veya info@covisca.com.
    Ayrıntılar: <a href="/hukuki/subscription">Abonelik Sözleşmesi</a> ·
    <a href="/hukuki/refund">İptal / İade Politikası</a>.
  </div>
  <script>
  (function () {
    var sw = document.getElementById('cvSwitch'); if (!sw) return;
    sw.querySelectorAll('button').forEach(function (b) {
      b.addEventListener('click', function () {
        var y = b.dataset.cvPeriod === 'y';
        sw.querySelectorAll('button').forEach(function (x) { x.classList.toggle('on', x === b); x.setAttribute('aria-pressed', String(x === b)); });
        document.querySelectorAll('.cv-pm').forEach(function (e) { e.hidden = y; });
        document.querySelectorAll('.cv-py').forEach(function (e) { e.hidden = !y; });
        document.querySelectorAll('.cv-yr-note').forEach(function (e) { e.hidden = !y; });
      });
    });
  })();
  </script>
<?php }, $db, '/fiyat',
    'Covisca’nın Trendyol satıcıları için aylık ve yıllık abonelik paketlerini, kârlılık raporlarını ve paket özelliklerini karşılaştır.');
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
        <?php }, canonicalPath: '/yardim/' . rawurlencode((string)$article['slug']));
        return;
    }
    $articles = help_articles_public($db);
    app_public_shell('Yardım Merkezi ve Kullanım Rehberleri', 'yardim', static function () use ($articles) { ?>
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
    <?php }, $db, '/yardim',
    'Covisca kullanımıyla ilgili yardım yazılarına göz at ve mağaza bağlantısı, ürün maliyetleri ve kârlılık takibi hakkında bilgi al.');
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

/** /trendyol-kar-hesaplama — sipariş kârlılığı için örnek hesap. */
function app_profit_guide_page(PDO $db): void {
    app_public_shell('Trendyol Kâr Hesaplama Rehberi', '', static function () { ?>
    <article class="cv-card">
      <h1>Trendyol kârı nasıl hesaplanır?</h1>
      <p>Trendyol’da bir siparişten ne kadar kazandığını bulmak için satış tutarından ürün maliyetini,
        komisyonu, kargoyu ve siparişe yansıyan diğer kesintileri düş. Kampanya fiyatını değerlendirirken
        aynı hesabı indirimden sonraki tutarla tekrar yap.</p>

      <h2>Örnek Trendyol sipariş hesabı</h2>
      <p>Bu örnekte tüm tutarlar aynı hesaplama bazında verilmiştir. Komisyon ve diğer kesintiler örnek tutarlardır.</p>
      <table class="data">
        <thead><tr><th scope="col">Kalem</th><th scope="col">Tutar</th></tr></thead>
        <tbody>
          <tr><th scope="row">Satış tutarı</th><td>600 TL</td></tr>
          <tr><th scope="row">Ürün maliyeti</th><td>−250 TL</td></tr>
          <tr><th scope="row">Komisyon</th><td>−90 TL</td></tr>
          <tr><th scope="row">Kargo</th><td>−65 TL</td></tr>
          <tr><th scope="row">Diğer sipariş kesintileri</th><td>−15 TL</td></tr>
        </tbody>
        <tfoot><tr><th scope="row">Örnek sipariş kârı</th><td><strong>180 TL</strong></td></tr></tfoot>
      </table>
      <p>180 TL’yi 600 TL satış tutarına böldüğünde örnek siparişin kâr marjı %30 çıkar.
        Kendi hesabın için komisyon ve kargo tutarlarını satıcı panelindeki ilgili siparişten kontrol et.</p>

      <h2>Kampanya fiyatı kârı nasıl etkiler?</h2>
      <p>Aynı ürünün satıcı indirimi sonrası satış tutarı 550 TL’ye, komisyonu 82,50 TL’ye düşerse
        diğer kalemler aynı kaldığında sipariş kârı 137,50 TL’ye iner. Bu örnekte 50 TL’lik fiyat düşüşü,
        komisyon da azaldığı için kârı 42,50 TL azaltır.</p>

      <h2>Sipariş kârı ile mağaza kârını birlikte takip et</h2>
      <p>Ay sonunda sipariş sonuçlarını toplarken iadelerin etkisini, reklam harcamalarını ve dönem giderlerini
        de hesaba kat. Covisca’da sipariş kârını, ürün kârlılığını ve dönem giderlerini Mağaza Özeti’nde inceleyebilirsin.</p>
      <div class="cv-actions">
        <a class="cv-btn" href="/giris?kayit=1">Covisca’yı ücretsiz dene</a>
        <a class="cv-btn ghost" href="/fiyat">Paketleri karşılaştır</a>
      </div>
    </article>
    <?php }, $db, COVISCA_PROFIT_GUIDE_PATH,
        'Trendyol sipariş kârını satış fiyatı, komisyon, kargo ve ürün maliyetiyle hesapla. Örnek sipariş ve kampanya üzerinden kâr marjını incele.');
}
