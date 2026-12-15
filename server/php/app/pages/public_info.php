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
    string $description = '',
    bool $noindex = false,
    ?string $pageScript = null
): void {
    if (!headers_sent()) header('Content-Type: text/html; charset=utf-8');
    $pageTitle = $title . ' · Covisca';
    $canonical = $canonicalPath === null ? null : COVISCA_SEO_ORIGIN . $canonicalPath;
    $ci = ($db instanceof PDO) ? company_info($db) : [];
    $band = ($db instanceof PDO) ? payment_logos_html($db) : '';
    $footerEmail = $db instanceof PDO ? trim((string)exp_setting($db, 'support_email')) : '';
    $footerPhone = trim((string)($ci['company_phone'] ?? ''));
    ?>
<!doctype html><html lang="tr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<link rel="icon" href="/assets/brand/favicon.svg" type="image/svg+xml">
<meta name="theme-color" content="#0B1220">
<title><?= view_e($pageTitle) ?></title>
<?php if ($noindex): ?><meta name="robots" content="noindex"><?php endif; ?>
<?php if ($description !== ''): ?>
<meta name="description" content="<?= view_e($description) ?>">
<meta property="og:description" content="<?= view_e($description) ?>">
<?php endif; ?>
<?php if ($canonical !== null): ?>
<link rel="canonical" href="<?= view_e($canonical) ?>">
<meta property="og:type" content="<?= str_starts_with($canonicalPath, COVISCA_GUIDES_PATH . '/') ? 'article' : 'website' ?>">
<meta property="og:title" content="<?= view_e($pageTitle) ?>">
<meta property="og:url" content="<?= view_e($canonical) ?>">
<meta property="og:site_name" content="Covisca">
<meta property="og:locale" content="tr_TR">
<?php endif; ?>
<?php if ($canonicalPath !== null && !$noindex): ?>
<script type="application/ld+json"><?= json_encode(
    app_public_schema($canonicalPath, $title), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG
) ?></script>
<?php endif; ?>
<link rel="stylesheet" href="/assets/tokens.css?v=<?= (int)@filemtime(__DIR__ . '/../../public/assets/tokens.css') ?>">
<link rel="stylesheet" href="/assets/app.css?v=<?= (int)@filemtime(__DIR__ . '/../../public/assets/app.css') ?>">
<?php app_brand_link(); ?>
<link rel="stylesheet" href="/assets/site.css?v=<?= (int)filemtime(__DIR__ . '/../../public/assets/site.css') ?>">
<?php if ($active === 'hesaplayici' || $active === 'rehberler'): ?>
<link rel="stylesheet" href="/assets/guides.css?v=<?= (int)filemtime(__DIR__ . '/../../public/assets/guides.css') ?>">
<?php endif; ?>
<?php if ($active === 'hesaplayici'): ?>
<script src="/assets/profit-calculator.js?v=<?= (int)filemtime(__DIR__ . '/../../public/assets/profit-calculator.js') ?>" defer></script>
<?php endif; ?>
<?php if ($pageScript !== null): ?>
<script src="/assets/<?= view_e($pageScript) ?>?v=<?= (int)filemtime(__DIR__ . '/../../public/assets/' . $pageScript) ?>" defer></script>
<?php endif; ?>
<?php if ($active === 'anasayfa'): ?>
<script src="/assets/finance-chart.js?v=<?= (int)filemtime(__DIR__ . '/../../public/assets/finance-chart.js') ?>" defer></script>
<?php endif; ?></head>
<body class="cv-body">
<a class="brand-skip" href="#site-content">İçeriğe geç</a>
<header class="cv-head"><div class="cv-head-in">
  <a class="cv-brand" href="/" aria-label="Covisca ana sayfa"><img src="/assets/brand/covisca-logo-koyu-zemin.svg" alt="Covisca"></a>
  <nav class="cv-nav" aria-label="Site menüsü">
    <a href="<?= COVISCA_ANALYTICS_PATH ?>"<?= $active === 'cozumler' ? ' class="cv-on"' : '' ?><?= $canonicalPath === COVISCA_ANALYTICS_PATH ? ' aria-current="page"' : '' ?>>Kâr analizi</a>
    <a href="/fiyat"<?= $active === 'fiyat' ? ' class="cv-on" aria-current="page"' : '' ?>>Paketler</a>
    <a href="<?= COVISCA_GUIDES_PATH ?>"<?= $active === 'rehberler' ? ' class="cv-on"' : '' ?><?= $canonicalPath === COVISCA_GUIDES_PATH ? ' aria-current="page"' : '' ?>>Rehberler</a>
    <a href="/yardim"<?= $active === 'yardim' ? ' class="cv-on"' : '' ?><?= $canonicalPath === '/yardim' ? ' aria-current="page"' : '' ?>>Yardım</a>
    <a href="/hakkimizda"<?= $active === 'hakkimizda' ? ' class="cv-on" aria-current="page"' : '' ?>>Hakkımızda</a>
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
    <a href="<?= COVISCA_ANALYTICS_PATH ?>">Trendyol kâr analizi</a><a href="<?= COVISCA_COST_PATH ?>">Ürün maliyeti takibi</a><a href="<?= COVISCA_PROFIT_GUIDE_PATH ?>">Trendyol kâr hesaplama</a><a href="<?= COVISCA_GUIDES_PATH ?>">Satıcı rehberleri</a><a href="/fiyat">Fiyatlandırma</a><a href="/yardim">Yardım Merkezi</a><a href="/giris">Giriş / Kayıt</a><a href="/panel/destek">Destek</a>
  </div>
  <div><h4>HUKUKİ</h4>
    <a href="/hukuki">Hukuki belgeler</a>
    <a href="/hukuki/privacy">Gizlilik Politikası</a><a href="/hukuki/kvkk">KVKK Aydınlatma Metni</a><a href="/hukuki/cookie">Çerez Politikası</a>
    <a href="/hukuki/terms">Kullanım Koşulları</a><a href="/hukuki/subscription">Abonelik Sözleşmesi</a>
    <a href="/hukuki/distance_sales">Mesafeli Satış</a><a href="/hukuki/digital_delivery">Teslimat Koşulları</a><a href="/hukuki/refund">İptal / İade</a>
  </div>
  <div><h4>İLETİŞİM</h4>
    <a href="/hakkimizda">Hakkımızda</a><a href="/iletisim">İletişim</a>
    <?php if ($footerEmail !== ''): ?><a href="mailto:<?= view_e($footerEmail) ?>"><?= view_e($footerEmail) ?></a><?php endif; ?>
    <?php if ($footerPhone !== ''): ?><a href="tel:<?= view_e(preg_replace('/[^+0-9]/', '', $footerPhone)) ?>"><?= view_e($footerPhone) ?></a><?php endif; ?>
    <?php if (trim((string)($ci['company_address'] ?? '')) !== ''): ?><p style="font-size:12px;line-height:1.7;margin:6px 0 0"><?= view_e((string)$ci['company_address']) ?></p><?php endif; ?>
    <?php if (trim((string)($ci['company_tax_no'] ?? '')) !== ''): ?><p style="font-size:12px;margin:2px 0 0">VKN: <?= view_e((string)$ci['company_tax_no']) ?><?= trim((string)($ci['company_tax_office'] ?? '')) !== '' ? ' · ' . view_e($ci['company_tax_office']) . ' VD' : '' ?></p><?php endif; ?>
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
    <p><a href="<?= COVISCA_PROFIT_GUIDE_PATH ?>">Trendyol kârını ücretsiz hesapla</a></p>
  </section>

  <section class="cv-section" aria-labelledby="cv-calisma-baslik">
    <h2 id="cv-calisma-baslik">Satış verilerinden hangi kararları çıkarabilirsin?</h2>
    <div class="cv-grid g2">
      <article class="cv-card cv-info-block">
        <h3>Hangi ürün ciro yapıyor, hangisi kâr bırakıyor?</h3>
        <p>Ürün ve siparişleri satış tutarı, maliyet ve kesintilerle birlikte incele. Kârlı görünen bir ürünün reklam veya iade giderinden sonra mağazaya ne bıraktığını değerlendir.</p>
        <a href="<?= COVISCA_ANALYTICS_PATH ?>">Trendyol kâr analizini incele</a>
      </article>
      <article class="cv-card cv-info-block">
        <h3>Hangi varyantın alış maliyeti eksik?</h3>
        <p>Aynı modelin farklı barkodları farklı maliyetlere sahip olabilir. Ürün maliyetlerini ayrı kaydet, toplu dosyayla güncelle ve raporu etkileyen eksikleri kontrol et.</p>
        <a href="<?= COVISCA_COST_PATH ?>">Trendyol ürün maliyetlerini nasıl takip edersin?</a>
      </article>
    </div>
  </section>
  <section class="cv-section cv-discovery">
    <div>
      <h2>600 ₺ mi, düşük komisyonlu 550 ₺ mi?</h2>
      <p>Örnek bir perdede ilk fiyat 180 ₺, teklif edilen fiyat 154 ₺ sipariş kârı bırakıyor. Teklife geçince aynı toplam kâr için 100 yerine 117 satış gerekiyor.</p>
      <a class="cv-btn" href="<?= COVISCA_PROFIT_GUIDE_PATH ?>?ornek=perde#hesaplayici">Örneği hesaplayıcıda aç</a>
    </div>
    <ul class="cv-link-list">
      <li><a href="<?= COVISCA_PRICE_BAND_GUIDE_PATH ?>">Komisyon bandı ne zaman avantajlı?</a></li>
      <li><a href="/rehberler/trendyol-iade-kargo-zarari">Bir Trendyol iadesi kaça mal olur?</a></li>
      <li><a href="/rehberler/trendyol-hakedis-ciro-net-kar-farki">Hakediş ile net kâr arasındaki fark</a></li>
    </ul>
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

/** Yayındaki şirket bilgileri yönetim panelinden gelir. */
function app_public_company_details(array $company): void {
    $tax = implode(' / ', array_filter([trim($company['company_tax_office'] ?? ''), trim($company['company_tax_no'] ?? '')]));
    $fields = [
        'Ticari unvan' => $company['company_title'] ?? '',
        'Adres' => $company['company_address'] ?? '',
        (trim($company['company_tax_no'] ?? '') === '' ? 'Vergi dairesi' : 'Vergi dairesi / no') => $tax,
        'Ticari sicil no' => $company['company_registry_no'] ?? '',
        'KEP' => $company['company_kep'] ?? '',
    ];
    ?>
    <dl class="cv-detail-list">
      <?php foreach ($fields as $label => $value): ?>
        <?php if (trim($value) !== ''): ?>
          <div><dt><?= view_e($label) ?></dt><dd><?= view_e($value) ?></dd></div>
        <?php endif; ?>
      <?php endforeach; ?>
    </dl>
<?php }

function app_about_page(PDO $db): void {
    $company = company_info($db);
    $about = trim((string)exp_setting($db, 'about_text'));
    app_public_shell('Hakkımızda | Trendyol Kârlılık Analizi', 'hakkimizda', static function () use ($company, $about) { ?>
      <div class="cv-public-page">
        <header class="cv-public-hero cv-public-hero-split">
          <div>
            <h1>Covisca hakkında</h1>
            <p>Trendyol mağazanda hangi ürünün kazandırdığını ve hangi giderin kârını düşürdüğünü sipariş verilerinle gör.</p>
            <a class="cv-btn" href="/fiyat">Paketleri incele</a>
          </div>
          <div class="cv-profit-flow">
            <span>Satış tutarı</span>
            <span>Ürün maliyeti, komisyon ve kargo</span>
            <strong>Sipariş kârı</strong>
          </div>
        </header>
        <div class="cv-info-grid">
          <section class="cv-card cv-info-block">
            <h2>Covisca ne yapar?</h2>
            <?php if ($about !== ''): ?>
              <div class="cv-document-text"><?= view_e($about) ?></div>
            <?php else: ?>
              <p>Covisca, Trendyol mağazanı API üzerinden bağlar. Siparişlerini ürün maliyetleri ve kesintilerle birlikte takip edebilir, fiyat değişikliğinin kâra etkisini inceleyebilirsin.</p>
              <p>Mağaza Özeti’nde sipariş kârını, iadeleri ve dönem giderlerini birlikte değerlendir. Ürün maliyetlerini tek tek veya Excel ile toplu ekleyebilirsin.</p>
            <?php endif; ?>
            <a href="<?= COVISCA_PROFIT_GUIDE_PATH ?>">Örnek bir siparişin kârını hesapla</a>
          </section>
          <section class="cv-card cv-info-block">
            <h2>Şirket bilgileri</h2>
            <?php app_public_company_details($company); ?>
            <a href="/iletisim">Covisca ile iletişime geç</a>
          </section>
        </div>
        <section class="cv-card cv-info-block cv-public-section">
          <h2>Covisca kimler için?</h2>
          <p>Siparişleri Trendyol’da, maliyetleri Excel’de, reklam giderlerini ayrı raporlarda takip eden mağazalar için. Özellikle aynı ürünün farklı ölçü, renk veya paketlerde farklı maliyet taşıdığı kataloglarda barkod bazında takip işe yarar.</p>
          <h3>İlk mağaza raporu nasıl oluşur?</h3>
          <ol class="cv-readable-list">
            <li>Mağazanı bağla ve aktarılan ilk siparişleri satıcı panelinle karşılaştır.</li>
            <li>Maliyetleri barkodla eşleştir. Eksik maliyetli kayıtları raporu yorumlamadan önce kontrol et.</li>
            <li>Siparişlerin kârını gördükten sonra reklam, iade ve diğer dönem giderlerinin mağaza sonucuna etkisini incele.</li>
          </ol>
          <p>Covisca bağımsız bir abonelik ürünüdür. Trendyol mağaza verilerine izin verdiğin bağlantı üzerinden erişir.</p>
          <a href="/rehberler/trendyol-magazasi-coviscaya-nasil-baglanir">Mağaza bağlantısı adımlarını gör</a>
        </section>
      </div>
    <?php }, $db, '/hakkimizda',
        'Covisca’nın Trendyol satıcıları için sipariş, ürün maliyeti ve mağaza kârlılığı verilerini nasıl bir araya getirdiğini öğren.');
}

function app_contact_page(PDO $db): void {
    $company = company_info($db);
    $email = trim((string)exp_setting($db, 'support_email'));
    $phone = trim((string)($company['company_phone'] ?? ''));
    $phoneLink = preg_replace('/[^+0-9]/', '', $phone);
    app_public_shell('İletişim ve Destek', 'iletisim', static function () use ($company, $email, $phone, $phoneLink) { ?>
      <div class="cv-public-page">
        <header class="cv-public-hero">
          <h1>Covisca iletişim</h1>
          <p>Mağaza bağlantısı, abonelik, ödeme veya hesabınla ilgili destek için Covisca ekibine ulaş.</p>
        </header>
        <div class="cv-info-grid">
          <section class="cv-card cv-info-block">
            <h2>Destek kanalları</h2>
            <dl class="cv-detail-list cv-contact-list">
              <?php if ($email !== ''): ?>
                <div><dt>E-posta</dt><dd><a href="mailto:<?= view_e($email) ?>"><?= view_e($email) ?></a></dd></div>
              <?php endif; ?>
              <?php if ($phoneLink !== ''): ?>
                <div><dt>Telefon</dt><dd><a href="tel:<?= view_e($phoneLink) ?>"><?= view_e($phone) ?></a></dd></div>
              <?php endif; ?>
              <div><dt>Covisca hesabın varsa</dt><dd><a href="/panel/destek">Destek talebi aç</a></dd></div>
            </dl>
            <p>Ödeme, abonelik ve iade taleplerinde kayıtlı e-posta adresini ve varsa işlem referansını belirt.</p>
            <a href="/yardim">Yardım Merkezi’ni incele</a>
          </section>
          <section class="cv-card cv-info-block">
            <h2>Şirket bilgileri</h2>
            <?php app_public_company_details($company); ?>
            <a href="/hukuki">Abonelik ve gizlilik belgelerini incele</a>
          </section>
        </div>
        <section class="cv-card cv-info-block cv-public-section">
          <h2>Talebine göre hangi yolu kullanmalısın?</h2>
          <dl class="cv-detail-list">
            <div><dt>Mağaza bağlantısı veya senkronizasyon</dt><dd>Mağaza adını ve ekranda gördüğün hata metnini belirt. <a href="/rehberler/trendyol-magazasi-coviscaya-nasil-baglanir">Bağlantı adımlarını kontrol et</a>.</dd></div>
            <div><dt>Ürün maliyeti veya kâr raporu</dt><dd>İlgili barkodu, tarih aralığını ve sorunun göründüğü ekranı belirt. <a href="<?= COVISCA_COST_PATH ?>">Maliyet eşleştirme akışını incele</a>.</dd></div>
            <div><dt>Abonelik, ödeme veya iade</dt><dd>Hesabına bağlı e-posta adresini ve varsa ödeme referansını ekle. <a href="/hukuki/refund">İptal ve iade koşullarını incele</a>.</dd></div>
          </dl>
        </section>
      </div>
    <?php }, $db, '/iletisim',
        'Covisca e-posta, telefon ve destek kanallarına ulaş. Trendyol mağaza bağlantısı, abonelik, ödeme ve iade talepleri için destek al.');
}

/** Paket özellikleri ve tutarlar abonelik kayıtlarından okunur. */
if (!function_exists('app_pricing_page')) {
function app_pricing_page(PDO $db): void {
    $plans = [];
    $featuresByPlan = [];
    $reportDaysByPlan = [];
    try {
        $plans = array_values(array_filter(sub_plans($db), static fn(array $plan): bool => (float)$plan['price_monthly'] > 0));
        foreach ($plans as $plan) {
            $id = (int)$plan['id'];
            $featuresByPlan[$id] = array_keys(array_filter(sub_plan_features($db, $id)));
            $reportDaysByPlan[$id] = (int)(sub_plan_limits($db, $id)['report_days'] ?? 0);
        }
    } catch (PDOException $e) {
        $plans = [];
    }
    $hasYearly = count(array_filter($plans, static fn(array $plan): bool => (float)$plan['price_yearly'] > 0)) > 0;
    app_public_shell('Trendyol Kâr Takip Paketleri ve Fiyatları', 'fiyat', static function () use ($plans, $featuresByPlan, $reportDaysByPlan, $hasYearly) { ?>
      <div class="cv-public-page">
        <header class="cv-public-hero">
          <h1>Covisca paketleri ve fiyatları</h1>
          <p>Trendyol mağazan için paket özelliklerini ve ödeme dönemlerini karşılaştır. Her abonelik bir mağaza için geçerlidir.</p>
        </header>

        <?php if ($hasYearly): ?>
          <div class="cv-switch cv-pricing-switch" id="cvSwitch" role="group" aria-label="Ödeme dönemi" hidden>
            <button type="button" class="on" data-cv-period="m" aria-pressed="true">Aylık</button>
            <button type="button" data-cv-period="y" aria-pressed="false">Yıllık</button>
          </div>
        <?php endif; ?>

        <div class="cv-grid g2 cv-price-grid">
          <?php if (!$plans): ?>
            <div class="cv-card"><p>Paketler şu an görüntülenemiyor. <a href="/iletisim">İletişim</a></p></div>
          <?php endif; ?>
          <?php foreach ($plans as $plan):
              $planId = (int)$plan['id'];
              $features = $featuresByPlan[$planId] ?? [];
              $reportDays = $reportDaysByPlan[$planId] ?? 0;
              $yearly = (float)$plan['price_yearly'];
              $advanced = in_array('reports.advanced', $features, true);
          ?>
            <section class="cv-card cv-price-card<?= $advanced ? ' is-pro' : '' ?>">
              <h2><?= view_e((string)$plan['name']) ?></h2>
              <div class="cv-price-amount" aria-live="polite">
                <div class="cv-pm"><?= view_money((float)$plan['price_monthly']) ?> <small>/ ay</small></div>
                <div class="cv-py" hidden>
                  <?php if ($yearly > 0): ?>
                    <?= view_money($yearly) ?> <small>/ yıl</small>
                    <p>Aylık karşılığı <?= view_money($yearly / 12) ?>. Ödeme yıllık alınır.</p>
                  <?php else: ?>
                    <p>Bu pakette yıllık seçenek bulunmuyor.</p>
                  <?php endif; ?>
                </div>
              </div>
              <?php if ($reportDays > 0 && in_array('reports.basic', $features, true)): ?>
                <p class="cv-price-history"><strong><?= number_format($reportDays, 0, ',', '.') ?> güne kadar kâr raporu geçmişi</strong></p>
              <?php endif; ?>
              <?php if ($features): ?>
                <ul class="cv-price-features">
                  <?php foreach ($features as $key): ?>
                    <?php if ($key !== 'reports.basic' || $reportDays <= 0): ?>
                      <li><?= view_e(sub_feature_label($key)) ?></li>
                    <?php endif; ?>
                  <?php endforeach; ?>
                </ul>
              <?php endif; ?>
              <a class="cv-btn cv-price-action" href="/giris?kayit=1">Ücretsiz denemeyi başlat</a>
            </section>
          <?php endforeach; ?>
        </div>

        <?php if (count($plans) > 1): ?>
          <section class="cv-card cv-info-block cv-public-section">
            <h2>Paketleri karşılaştır</h2>
            <div class="table-wrap cv-compare-wrap" role="region" aria-label="Paket karşılaştırması" tabindex="0">
              <table class="cv-compare-table">
                <thead><tr><th scope="col">Paket kapsamı</th>
                  <?php foreach ($plans as $plan): ?><th scope="col"><?= view_e($plan['name']) ?></th><?php endforeach; ?>
                </tr></thead>
                <tbody>
                  <tr><th scope="row">Kâr raporu geçmişi</th>
                    <?php foreach ($plans as $plan): $days = $reportDaysByPlan[(int)$plan['id']] ?? 0; ?>
                      <td><?= $days > 0 ? number_format($days, 0, ',', '.') . ' güne kadar' : 'Paket detayını incele' ?></td>
                    <?php endforeach; ?>
                  </tr>
                  <?php foreach (['reports.advanced', 'export.excel', 'promo.tools', 'reports.penalty_detail'] as $key): ?>
                    <tr><th scope="row"><?= view_e(sub_feature_label($key)) ?></th>
                      <?php foreach ($plans as $plan): ?>
                        <td><?= in_array($key, $featuresByPlan[(int)$plan['id']] ?? [], true) ? 'Dahil' : 'Dahil değil' ?></td>
                      <?php endforeach; ?>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
            <p>Paket seçerken geçmiş rapor ihtiyacına ve kullandığın analizlere bak. Birden fazla mağaza yönetiyorsan abonelik mağaza bazında açılır.</p>
          </section>
        <?php endif; ?>
        <section class="cv-card cv-info-block cv-public-section">
          <h2>Deneme ve abonelik</h2>
          <dl class="cv-detail-list">
            <div><dt>Deneme için kart gerekir mi?</dt><dd>Denemede kart bilgisi alınmaz. Süre sonunda otomatik ödeme yapılmaz.</dd></div>
            <div><dt>Denemede ilk hangi adımları atabilirim?</dt><dd>Mağazanı bağla, birkaç ürünün maliyetini ekle ve aynı siparişleri Trendyol paneliyle karşılaştır. <a href="<?= COVISCA_ANALYTICS_PATH ?>">Kâr analizi örneğini incele</a>.</dd></div>
            <div><dt>Abonelik nasıl yenilenir?</dt><dd>Mevcut dönem sona erdiğinde yenileme için yeni sipariş ve onay gerekir.</dd></div>
            <div><dt>İptal veya iade için nereye başvururum?</dt><dd>Abonelik ekranını kullanabilir veya <a href="/iletisim">destek ekibine ulaşabilirsin</a>. Koşullar <a href="/hukuki/subscription">Abonelik Sözleşmesi</a> ve <a href="/hukuki/refund">İptal ve İade Politikası</a> sayfalarında yer alır.</dd></div>
          </dl>
        </section>
      </div>
      <?php if ($hasYearly): ?>
        <script>
        (() => {
          const period = document.getElementById('cvSwitch');
          period.hidden = false;
          const buttons = period.querySelectorAll('button');
          buttons.forEach((button) => button.addEventListener('click', () => {
            const yearly = button.dataset.cvPeriod === 'y';
            buttons.forEach((item) => {
              item.classList.toggle('on', item === button);
              item.setAttribute('aria-pressed', String(item === button));
            });
            document.querySelectorAll('.cv-pm').forEach((price) => { price.hidden = yearly; });
            document.querySelectorAll('.cv-py').forEach((price) => { price.hidden = !yearly; });
          }));
        })();
        </script>
      <?php endif; ?>
    <?php }, $db, '/fiyat',
        'Covisca’nın Trendyol satıcıları için aylık ve yıllık abonelik paketlerini, sipariş kârlılığı raporlarını ve Excel özelliklerini karşılaştır.');
}
}

function app_help_page(PDO $db, string $slug = ''): void {
    if ($slug !== '') {
        $article = help_article_public($db, $slug);
        if ($article === null) {
            http_response_code(404);
            app_public_shell('Yardım yazısı bulunamadı', 'yardim', static function () { ?>
              <div class="cv-public-page"><h1>Yardım yazısı bulunamadı</h1><a href="/yardim">Yardım Merkezi’ne dön</a></div>
            <?php }, $db, noindex: true);
            return;
        }
        $title = (string)$article['title'];
        $description = mb_strimwidth(trim((string)preg_replace('/\s+/u', ' ', (string)$article['body'])), 0, 155, '…', 'UTF-8');
        app_public_shell($title, 'yardim', static function () use ($article, $title) { ?>
          <article class="cv-public-page cv-document">
            <a href="/yardim">← Yardım Merkezi</a>
            <header class="cv-document-heading"><h1><?= view_e($title) ?></h1></header>
            <div class="cv-document-text"><?= view_e($article['body']) ?></div>
          </article>
        <?php }, $db, '/yardim/' . rawurlencode((string)$article['slug']), $description);
        return;
    }

    $groups = [];
    foreach (help_articles_public($db) as $article) {
        $groups[trim((string)$article['category']) ?: 'Genel'][$article['slug']] = $article['title'];
    }
    app_public_shell('Yardım Merkezi ve Kullanım Rehberleri', 'yardim', static function () use ($groups) { ?>
      <div class="cv-public-page">
        <header class="cv-public-hero">
          <h1>Covisca Yardım Merkezi</h1>
          <p>Mağaza bağlantısı, ürün maliyetleri ve kâr raporları için kullanım adımlarını bul.</p>
        </header>
        <div class="cv-info-grid">
          <section class="cv-card cv-info-block">
            <h2>Kullanım yazıları</h2>
            <?php if (!$groups): ?><p>Mağaza ve kârlılık konuları için satıcı rehberlerine göz atabilirsin.</p><?php endif; ?>
            <?php foreach ($groups as $group => $articles): ?>
              <h3><?= view_e($group) ?></h3>
              <ul class="cv-link-list">
                <?php foreach ($articles as $slug => $title): ?>
                  <li><a href="/yardim/<?= rawurlencode((string)$slug) ?>"><?= view_e($title) ?></a></li>
                <?php endforeach; ?>
              </ul>
            <?php endforeach; ?>
            <a href="<?= COVISCA_GUIDES_PATH ?>">Trendyol satıcı rehberlerini aç</a>
          </section>
          <section class="cv-card cv-info-block">
            <h2>Destek al</h2>
            <p>Hesabın veya aboneliğin hakkında bize ulaşabilirsin.</p>
            <a class="cv-btn" href="/iletisim">İletişim seçeneklerini gör</a>
          </section>
        </div>
      </div>
    <?php }, $db, '/yardim',
        'Covisca kullanım rehberlerine göz at. Trendyol mağaza bağlantısı, ürün maliyetleri, kâr raporları ve destek hakkında bilgi al.');
}

const COVISCA_PUBLIC_LEGAL_TITLES = [
    'privacy' => 'Gizlilik Politikası', 'kvkk' => 'KVKK Aydınlatma Metni', 'cookie' => 'Çerez Politikası',
    'terms' => 'Kullanım Koşulları', 'subscription' => 'Abonelik Sözleşmesi', 'distance_sales' => 'Mesafeli Satış Sözleşmesi',
    'digital_delivery' => 'Dijital Teslimat Koşulları', 'refund' => 'İptal ve İade Politikası',
];

function app_legal_page(PDO $db, string $kind = ''): void {
    if ($kind === '') {
        app_public_shell('Hukuki Belgeler ve Abonelik Koşulları', '', static function () { ?>
          <div class="cv-public-page">
            <header class="cv-public-hero"><h1>Covisca hukuki belgeleri</h1><p>Gizlilik, kullanım, abonelik ve iade belgelerine buradan ulaş.</p></header>
            <ul class="cv-card cv-link-list cv-legal-list">
              <?php foreach (COVISCA_PUBLIC_LEGAL_TITLES as $key => $title): ?>
                <li><a href="/hukuki/<?= view_e($key) ?>"><?= view_e($title) ?></a></li>
              <?php endforeach; ?>
            </ul>
          </div>
        <?php }, $db, '/hukuki', 'Covisca gizlilik, KVKK, çerez, kullanım koşulları, abonelik, teslimat ve iade belgelerine ulaş.');
        return;
    }

    if (!isset(COVISCA_PUBLIC_LEGAL_TITLES[$kind])) {
        http_response_code(404);
        app_public_shell('Belge bulunamadı', '', static function () { ?>
          <div class="cv-public-page"><h1>Belge bulunamadı</h1><a href="/hukuki">Hukuki belgelere dön</a></div>
        <?php }, $db, noindex: true);
        return;
    }
    $row = legal_current($db, $kind);
    $title = COVISCA_PUBLIC_LEGAL_TITLES[$kind];
    $draft = $row !== null && legal_is_draft($row);
    app_public_shell($title, '', static function () use ($title, $row, $draft) { ?>
      <article class="cv-public-page cv-document">
        <a href="/hukuki">← Hukuki belgeler</a>
        <header class="cv-document-heading">
          <h1><?= view_e($title) ?></h1>
          <?php if ($row !== null): ?>
            <p>Sürüm <?= view_e($row['version']) ?><?php if ($draft): ?> · <strong>Taslak</strong><?php endif; ?></p>
          <?php else: ?>
            <p>Bu belge için yayımlanmış bir sürüm bulunmuyor.</p>
          <?php endif; ?>
        </header>
        <?php if ($row !== null): ?><div class="cv-document-text"><?= view_e($row['body']) ?></div><?php endif; ?>
      </article>
    <?php }, $db, '/hukuki/' . $kind, 'Covisca ' . $title . ' belgesinin güncel sürümünü incele.', noindex: $row === null || $draft);
}
