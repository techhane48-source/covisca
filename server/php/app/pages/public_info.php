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
    $ci = ($db instanceof PDO) ? company_info($db) : [];
    $band = ($db instanceof PDO) ? payment_logos_html($db) : '';
    ?>
<!doctype html><html lang="tr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<link rel="icon" href="/assets/brand/favicon.ico" sizes="16x16 32x32 48x48">
<link rel="icon" href="/assets/brand/favicon.svg" type="image/svg+xml">
<link rel="apple-touch-icon" href="/assets/brand/apple-touch-icon.png" sizes="180x180">
<meta name="theme-color" content="#0B1220">
<title><?= view_e($title) ?> · Covisca</title>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="/assets/tokens.css?v=<?= (int)@filemtime(__DIR__ . '/../../public/assets/tokens.css') ?>">
<link rel="stylesheet" href="/assets/app.css?v=<?= (int)@filemtime(__DIR__ . '/../../public/assets/app.css') ?>">
<style>
.cv-body{margin:0;background:var(--bg);font-family:var(--font);color:var(--text)}
.cv-head{position:sticky;top:0;z-index:50;background:var(--navy-900);background-image:linear-gradient(140deg,var(--navy-900),#1d2a52);box-shadow:0 2px 14px rgba(11,18,32,.35)}
.cv-head-in{max-width:1120px;margin:0 auto;display:flex;gap:16px;align-items:center;padding:10px 18px;flex-wrap:wrap}
.cv-head img{height:30px;display:block}
.cv-nav{margin-left:auto;display:flex;gap:4px;flex-wrap:wrap;align-items:center}
.cv-nav a{color:#b9c6e2;text-decoration:none;font-size:14px;padding:8px 12px;border-radius:8px}
.cv-nav a:hover{background:rgba(59,130,246,.16);color:#fff}
.cv-nav a.cv-on{color:#fff;background:rgba(59,130,246,.24);font-weight:700}
.cv-nav a.cv-cta{background:var(--grad);color:#fff;font-weight:700;margin-left:6px}
.cv-main{max-width:1120px;margin:0 auto;padding:26px 18px 40px}
.cv-card{background:#fff;border:1px solid var(--border);border-radius:16px;padding:24px;box-shadow:var(--sh-sm)}
.cv-card h1{font-size:26px;margin:0 0 10px}.cv-card h2{font-size:20px;margin:0 0 8px}.cv-card h3{font-size:16px;margin:0 0 6px}
.cv-btn{display:inline-block;padding:12px 20px;border-radius:10px;background:var(--grad);color:#fff!important;font-weight:700;text-decoration:none;border:0;box-shadow:0 4px 14px rgba(59,130,246,.3)}
.cv-btn.ghost{background:var(--surface-2);color:var(--primary-dark)!important;border:1px solid #cfe0fb;box-shadow:none}
.cv-grid{display:grid;gap:16px;margin-top:16px}
@media(min-width:760px){.cv-grid.g3{grid-template-columns:repeat(3,1fr)}.cv-grid.g2{grid-template-columns:repeat(2,1fr)}}
.cv-grid .cv-card p{line-height:1.7;margin:0 0 6px}
.cv-eyebrow{font-size:11px;color:var(--blue-500);font-weight:700;letter-spacing:2px;margin:0 0 8px}
.cv-foot{background:var(--navy-900);color:#a9b9cf;margin-top:30px}
.cv-foot-in{max-width:1120px;margin:0 auto;padding:30px 18px 22px;display:grid;gap:22px}
@media(min-width:760px){.cv-foot-in{grid-template-columns:2fr 1fr 1fr 1fr}}
.cv-foot h4{color:#fff;font-size:13px;letter-spacing:1px;margin:0 0 10px}
.cv-foot a{color:#b9c6e2;text-decoration:none;font-size:13px;line-height:2;display:block}
.cv-foot a:hover{color:#7db3ff}
.cv-copy{max-width:1120px;margin:0 auto;padding:0 18px 26px;color:#6d84a8;font-size:12px;border-top:1px solid rgba(255,255,255,.08);padding-top:14px}
.cv-main .card{background:#fff;border:1px solid var(--border);border-radius:16px;padding:24px;box-shadow:var(--sh-sm)}
.cv-hero{background:radial-gradient(900px 420px at 78% -10%,rgba(139,92,246,.4),transparent 60%),radial-gradient(700px 380px at 8% 10%,rgba(59,130,246,.28),transparent 60%),var(--navy-900);border-radius:18px;padding:44px 34px;color:#fff;box-shadow:0 10px 40px rgba(11,18,32,.35)}
.cv-hero h1{font-size:38px;line-height:1.15;margin:6px 0 14px;color:#fff}
.cv-hero h1 span{background:linear-gradient(90deg,#6ea8ff,#b79cff);-webkit-background-clip:text;background-clip:text;color:transparent}
.cv-hero p{font-size:16px;line-height:1.75;color:#cfe2ff;margin:0 0 22px;max-width:640px}
.cv-hero-grid{display:grid;grid-template-columns:1.05fr .95fr;gap:44px;align-items:center}
@media(max-width:900px){.cv-hero-grid{grid-template-columns:1fr}}
.cv-shot{background:#fff;border-radius:16px;padding:16px;color:var(--text);box-shadow:0 30px 80px rgba(3,8,20,.55);transform:rotate(-2deg);text-align:left}
.cv-shot .s-head{display:flex;align-items:center;gap:8px;margin-bottom:12px}
.cv-shot .s-head b{font-size:12px}
.cv-shot .s-head .badge{margin-left:auto}
.cv-shot .s-kpis{display:grid;grid-template-columns:1fr 1fr;gap:8px;margin-bottom:10px}
.cv-shot .s-kpi{background:#f6f8fd;border:1px solid var(--border);border-radius:10px;padding:9px 11px}
.cv-shot .s-kpi small{display:block;font-size:9.5px;color:var(--muted)}
.cv-shot .s-kpi b{font-size:15px;font-weight:800}
.cv-shot .s-bars{display:flex;gap:4px;align-items:flex-end;height:64px;padding:8px 8px 4px;background:#f6f8fd;border-radius:10px;border:1px solid var(--border)}
.cv-shot .s-bars i{flex:1;background:var(--grad);border-radius:4px;min-height:4px}
.cv-shot .s-bars i.neg{background:#f2b8bc}
.cv-shot .s-line{height:8px;border-radius:5px;background:#eef2fa;margin-top:9px}
.cv-shot .s-line.w60{width:60%}.cv-shot .s-line.w80{width:80%}
.cv-hero .cv-btn{font-size:15px;padding:14px 24px}.cv-hero .cv-btn.ghost{background:rgba(255,255,255,.06);color:#fff!important;border:1px solid rgba(255,255,255,.25);box-shadow:none}
.cv-chips{display:flex;gap:10px;flex-wrap:wrap;margin-top:22px}
.cv-chips span{font-size:12px;color:#bcd6ff;border:1px solid rgba(125,179,255,.35);padding:6px 12px;border-radius:999px;background:rgba(59,130,246,.12)}
.cv-ico{width:44px;height:44px;border-radius:12px;background:var(--grad-soft);color:var(--primary-dark);display:flex;align-items:center;justify-content:center;font-size:20px;margin-bottom:12px}
.cv-foot .cv-band img{height:24px;vertical-align:middle;margin-right:8px}
.cv-trust{display:flex;gap:26px;flex-wrap:wrap;align-items:center;justify-content:center;padding:15px 18px;background:#0c1528;color:#93a5c8;font-size:12px;font-weight:600;border-radius:0 0 18px 18px;margin-top:-18px;position:relative;z-index:1}
.cv-trust span{display:flex;gap:7px;align-items:center}
.cv-steps{display:grid;gap:16px;margin-top:18px}
@media(min-width:760px){.cv-steps{grid-template-columns:repeat(3,1fr)}}
.cv-step{background:#fff;border:1px solid var(--border);border-radius:16px;padding:20px;box-shadow:var(--sh-sm)}
.cv-step .n{width:30px;height:30px;border-radius:10px;background:var(--grad);color:#fff;font-weight:800;display:grid;place-items:center;font-size:13px;margin-bottom:12px}
.cv-step b{display:block;font-size:14px;margin-bottom:4px}
.cv-step p{font-size:12.5px;color:var(--muted);line-height:1.6;margin:0}
.cv-faq .fitem{background:#fff;border:1px solid var(--border);border-radius:12px;padding:14px 18px;margin-bottom:10px}
.cv-faq .fitem b{font-size:13px}
.cv-faq .fitem p{font-size:12.5px;color:var(--muted);margin:4px 0 0;line-height:1.55}
.cv-cta-band{margin-top:30px;background:linear-gradient(110deg,#1b2450,#3a2a7a);border-radius:20px;padding:30px 34px;display:flex;align-items:center;gap:20px;flex-wrap:wrap;color:#fff;position:relative;overflow:hidden}
.cv-cta-band::after{content:'';position:absolute;right:-60px;top:-60px;width:220px;height:220px;border-radius:50%;background:radial-gradient(circle,rgba(139,92,246,.45),transparent 70%)}
.cv-switch{display:inline-flex;background:#eef2fb;border-radius:999px;padding:4px}
.cv-switch button{border:0;background:none;padding:7px 18px;border-radius:999px;font:inherit;font-size:12.5px;font-weight:600;color:var(--muted);cursor:pointer}
.cv-switch button.on{background:var(--navy-900);color:#fff}
.cv-save{font-size:11px;font-weight:700;color:#067647;background:var(--success-tint);border-radius:999px;padding:3px 9px}
</style></head>
<body class="cv-body">
<header class="cv-head"><div class="cv-head-in">
  <a href="/"><img src="/assets/brand/covisca-logo.svg" alt="Covisca"></a>
  <nav class="cv-nav">
    <a href="/" class="<?= $active === 'anasayfa' ? 'cv-on' : '' ?>">Ana Sayfa</a>
    <a href="/hakkimizda" class="<?= $active === 'hakkimizda' ? 'cv-on' : '' ?>">Hakkımızda</a>
    <a href="/fiyat" class="<?= $active === 'fiyat' ? 'cv-on' : '' ?>">Fiyatlandırma</a>
    <a href="/yardim" class="<?= $active === 'yardim' ? 'cv-on' : '' ?>">Yardım</a>
    <a href="/iletisim" class="<?= $active === 'iletisim' ? 'cv-on' : '' ?>">İletişim</a>
    <a href="/giris" class="cv-cta">Giriş / Kayıt</a>
  </nav>
</div></header>
<main class="cv-main"><?php $content(); ?></main>
<footer class="cv-foot"><div class="cv-foot-in">
  <div>
    <img src="/assets/brand/covisca-logo.svg" alt="Covisca" style="height:26px;margin-bottom:10px">
    <p style="font-size:13px;line-height:1.7;margin:0 0 8px">Trendyol satıcıları için sipariş bazında<br>gerçek net kâr analizi.</p>
    <?php if ($band !== ''): ?><div class="cv-band" style="margin-top:12px;background:#fff;border-radius:10px;padding:10px 14px;display:inline-block"><?= $band ?></div><?php endif; ?>
  </div>
  <div><h4>ÜRÜN</h4>
    <a href="/fiyat">Fiyatlandırma</a><a href="/yardim">Yardım Merkezi</a><a href="/giris">Giriş / Kayıt</a><a href="/panel/destek">Destek</a>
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
<div class="cv-copy">© <?= date('Y') ?> Covisca · Ümit Aslan. Tüm hakları saklıdır. Bu site 128 bit SSL ile korunur.</div>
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
    app_public_shell('Trendyol satıcıları için net kâr analizi', 'anasayfa', static function () use ($plans, $db) { ?>
  <div class="cv-hero">
    <div class="cv-hero-grid">
      <div>
        <p class="cv-eyebrow">TRENDYOL SATICILARI İÇİN FINANSAL ANALİZ</p>
        <h1>Trendyol kârınızı<br><span>kuruşuna kadar</span> görün.</h1>
        <p>Sipariş bazında gerçek net kâr: komisyon, kargo tarife, iade zararı, Net KDV ve stopaj dahil.
           Maliyetleri girin, her siparişin, her ürünün, her kategorinin kârını tek panelde görün.</p>
        <div style="display:flex;gap:12px;flex-wrap:wrap">
          <a class="cv-btn" href="/giris?kayit=1">Mağazanı bağla — Ücretsiz dene</a>
          <a class="cv-btn ghost" href="/fiyat">Paketleri gör</a>
        </div>
        <div style="margin-top:14px;font-size:12px;color:#8fa0c4">Kredi kartı gerekmez · 7 gün ücretsiz · Kurulum 5 dakika</div>
        <div class="cv-chips">
          <span>✓ Kart gerektiren deneme yok</span><span>✓ 7 gün ücretsiz</span><span>✓ Tek mağaza, tüm raporlar</span><span>✓ Kurulum 5 dakika</span>
        </div>
      </div>
      <div class="cv-shot" aria-hidden="true">
        <div class="s-head"><b>Dashboard · Navessa</b><span class="badge ok">✓ Canlı</span></div>
        <div class="s-kpis">
          <div class="s-kpi"><small>Net kâr · 30 gün</small><b style="color:#067647">₺52.965,43</b></div>
          <div class="s-kpi"><small>Ciro</small><b>₺412.806</b></div>
        </div>
        <div class="s-bars"><i style="height:38%"></i><i style="height:55%"></i><i style="height:44%"></i><i style="height:70%"></i><i class="neg" style="height:22%"></i><i style="height:62%"></i><i style="height:88%"></i><i style="height:74%"></i></div>
        <div class="s-line"></div><div class="s-line w80"></div><div class="s-line w60"></div>
      </div>
    </div>
  </div>
  <div class="cv-trust">
    <span>🔒 256-bit SSL</span><span>💳 iyzico altyapısı</span><span>📋 KVKK uyumlu</span><span>🔗 Trendyol resmi API</span><span>🇹🇷 Türkiye'de geliştirildi</span>
  </div>

  <div style="max-width:520px;margin:34px auto 0;text-align:center">
    <p class="cv-eyebrow" style="text-align:center">ÖZELLİKLER</p>
    <h2 style="font-size:28px;margin:0">Kârınızı etkileyen her kalemi takip edin</h2>
    <p style="color:#5a6b85;font-size:15px;margin:10px 0 0">Trendyol satıcı cüzdanından ve API'den gelen verilerle; komisyon, kargo, iade ve giderlerin tamamı sipariş bazında hesaplanır.</p>
  </div>
  <div class="cv-grid g3" style="margin-top:18px">
    <div class="cv-card"><div class="cv-ico">₺</div><h3>Sipariş net kâr</h3><p class="small">Kargo tarife ve hakediş ayrımı, komisyon tahmini→gerçek, iade zararı, ekstra giderler dahil sipariş bazında kâr.</p></div>
    <div class="cv-card"><div class="cv-ico">📊</div><h3>Ürün &amp; kategori kârlılığı</h3><p class="small">Hangi ürün kazandırıyor, hangisi zarar ettiriyor? Kategori kırılımı, maliyeti eksik uyarıları.</p></div>
    <div class="cv-card"><div class="cv-ico">🏷️</div><h3>Promosyon araçları</h3><p class="small">Flash fiyat, Plus komisyon, avantajlı etiket tarifeleri ve kampanya kârlılığı — yükle, analiz et, Trendyol'a gönder.</p></div>
    <div class="cv-card"><div class="cv-ico">🔄</div><h3>Otomatik senkron</h3><p class="small">Mağazanıza bağlanın; ürünler, siparişler ve iadeler periyodik olarak otomatik çekilir.</p></div>
    <div class="cv-card"><div class="cv-ico">⚠️</div><h3>Hakediş &amp; desi kontrol</h3><p class="small">Trendyol'un kesintilerinde sürpriz yaşamayın: desi, paketleme ve ceza kalemlerini önceden görün.</p></div>
    <div class="cv-card"><div class="cv-ico">📤</div><h3>Excel içe/dışa aktarım</h3><p class="small">Maliyetleri CSV ile toplu girin; raporlarınızı ve fiyat dosyalarını Excel'e indirin.</p></div>
  </div>

  <div style="max-width:520px;margin:34px auto 0;text-align:center">
    <p class="cv-eyebrow" style="text-align:center">NASIL ÇALIŞIR</p>
    <h2 style="font-size:26px;margin:0">3 adımda kârını gör</h2>
  </div>
  <div class="cv-steps">
    <div class="cv-step"><div class="n">1</div><b>Mağazanı bağla</b><p>Trendyol satıcı panelinden API bilgilerini al, 2 dakikada bağla. Ürünlerin ve siparişlerin dakikalar içinde çekilir.</p></div>
    <div class="cv-step"><div class="n">2</div><b>Maliyetleri gir</b><p>Ürün başına maliyet, kargo ve KDV — CSV ile toplu veya tek tek. Barkod eşleşmesiyle otomatik bağlanır.</p></div>
    <div class="cv-step"><div class="n">3</div><b>Kârını izle</b><p>Senkron her çalıştığında raporlar güncellenir; net kâr, promosyon bantları ve uyarılar anlık görünür.</p></div>
  </div>

  <?php if ($plans): ?>
  <div style="max-width:520px;margin:34px auto 0;text-align:center">
    <p class="cv-eyebrow" style="text-align:center">PAKETLER</p>
    <h2 style="font-size:28px;margin:0">Şeffaf fiyatlandırma</h2>
    <p style="color:#5a6b85;font-size:13px;margin:8px 0 0">Kârınızı artırmadıysa paranın anlamı yok: 14 gün koşulsuz iade garantisi.</p>
  </div>
  <div class="cv-grid g2" style="margin-top:18px">
    <?php foreach ($plans as $p): ?>
      <div class="cv-card" style="display:flex;flex-direction:column;justify-content:space-between">
        <div><h3 style="font-size:17px"><?= view_e((string)$p['name']) ?></h3>
          <div style="font-size:24px;font-weight:800;margin:6px 0"><?= number_format((float)$p['price_monthly'], 2, ',', '.') ?> ₺<span style="font-size:13px;font-weight:400;color:#5a6b85"> /ay</span></div></div>
        <a class="cv-btn ghost" style="margin-top:10px" href="/fiyat">Ayrıntılar</a>
      </div>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>

  <div class="cv-faq" style="margin-top:34px">
    <h2 style="font-size:22px;margin:0 0 12px;text-align:center">Sık sorulan sorular</h2>
    <div class="fitem"><b>API anahtarımı vermem güvenli mi?</b><p>Evet. Anahtarlar AES-256 ile şifrelenmiş saklanır, düz metin olarak hiçbir yerde tutulmaz ve yalnız senkron için kullanılır.</p></div>
    <div class="fitem"><b>Maliyet verimi nereden giriyorum?</b><p>Excel ile toplu yükleyebilir veya ürün sayfasından tek tek girebilirsin. Barkod/model eşleşmesiyle zaten girilmiş maliyetler otomatik bağlanır.</p></div>
    <div class="fitem"><b>Hangi paketi seçmeliyim?</b><p>Tek mağaza ve temel raporlar için Başlangıç; promosyon araçları ve tüm raporlar için Profesyonel. 14 gün koşulsuz iade garantisiyle deneyebilirsin.</p></div>
  </div>
  <div class="cv-cta-band">
    <div style="position:relative;z-index:2"><h3 style="font-size:19px;margin:0 0 4px;color:#fff">Kârınızı bugün görmeye başlayın.</h3>
      <p style="font-size:12.5px;color:#b7c4e6;margin:0">7 gün ücretsiz deneme · kart gerekmez · tek mağaza tüm raporlar</p></div>
    <a class="cv-btn" style="margin-left:auto;position:relative;z-index:2" href="/giris?kayit=1">Ücretsiz denemeyi başlat →</a>
  </div>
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
  <div class="cv-hero" style="padding:36px 30px;text-align:center">
    <p class="cv-eyebrow" style="text-align:center">PAKETLER VE FİYATLAR</p>
    <h1 style="font-size:32px;margin:4px 0 10px">Sade fiyatlandırma.<br><span>Gizli ücret yok.</span></h1>
    <p style="color:#cfe2ff;font-size:15px;margin:0 0 16px">Tek mağaza için sınırsız rapor · 7 gün ücretsiz deneme · kart gerekmez · dilediğin zaman iptal et</p>
  </div>
  <div style="text-align:center;margin-top:18px">
    <div class="cv-switch" id="cvSwitch">
      <button type="button" class="on" data-cv-period="m">Aylık</button>
      <button type="button" data-cv-period="y">Yıllık <span class="cv-save">2 ay bedava</span></button>
    </div>
  </div>
  <div class="cv-grid g2" style="margin-top:20px">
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
    <div class="cv-card" style="position:relative;border:2px solid <?= $isPro ? '#229bff' : '#dfe7f7' ?>;<?= $isPro ? 'box-shadow:0 12px 40px rgba(34,155,255,.18)' : '' ?>">
      <?php if ($isPro): ?><span style="position:absolute;top:-12px;right:16px;background:linear-gradient(110deg,#168bf5,#1543d9);color:#fff;font-size:11px;font-weight:700;padding:5px 12px;border-radius:999px;letter-spacing:1px">EN ÇOK SEÇİLEN</span><?php endif; ?>
      <h2 style="margin:0 0 2px;font-size:18px"><?= view_e((string)$p['name']) ?></h2>
      <div style="font-size:32px;font-weight:800;margin:8px 0 2px"><span class="cv-pm"><?= number_format((float)$p['price_monthly'], 2, ',', '.') ?> ₺<span style="font-size:14px;font-weight:400;color:#5a6b85"> /ay</span></span><span class="cv-py" hidden><?= number_format((float)$yearly, 2, ',', '.') ?> ₺<span style="font-size:14px;font-weight:400;color:#5a6b85"> /yıl</span></span></div>
      <?php if ($yearly > 0): ?><div class="small cv-yr-note" style="color:#5a6b85;margin-bottom:12px" hidden>Yıllık ödemede <strong><?= number_format($yearly / 12, 2, ',', '.') ?> ₺/ay'a gelir</strong> — 1 yıl erişim</div><?php endif; ?>
      <?php if ($feats): ?>
        <ul style="margin:12px 0;padding:0;list-style:none;line-height:2.1">
          <?php foreach ($feats as $f): ?><li style="border-bottom:1px solid #eef3fb;font-size:13.5px">✓ <?= view_e((string)$f) ?></li><?php endforeach; ?>
        </ul>
      <?php endif; ?>
      <a class="cv-btn" style="margin-top:14px;display:block;text-align:center" href="/giris?kayit=1"><?= $isPro ? 'Profesyoneli dene →' : 'Ücretsiz denemeyi başlat' ?></a>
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
        sw.querySelectorAll('button').forEach(function (x) { x.classList.toggle('on', x === b); });
        document.querySelectorAll('.cv-pm').forEach(function (e) { e.hidden = y; });
        document.querySelectorAll('.cv-py').forEach(function (e) { e.hidden = !y; });
        document.querySelectorAll('.cv-yr-note').forEach(function (e) { e.hidden = !y; });
      });
    });
  })();
  </script>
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
