<?php
declare(strict_types=1);

/*
 * covisca — uygulama kabuğu (sol menü + üst bar).
 * Bilgi mimarisi melontik ile aynı; görünüm covisca'ya ait.
 */

require_once __DIR__ . '/../lib/view.php';
require_once __DIR__ . '/../lib/verify.php';
require_once __DIR__ . '/../lib/subscription.php';

/** Menü tanımı: [grup başlığı => [ [etiket, yol], ... ]]. */
function app_nav(): array {
    return [
        'Genel' => [
            ['Dashboard', '/panel'],
            ['Canlı Performans', '/panel/canli-performans'],
        ],
        'Promosyon Kârlılık' => [
            ['Ürün Komisyon Tarifesi', '/panel/promosyon/urun-komisyon-tarifesi'],
            ['Plus Komisyon Tarifesi', '/panel/promosyon/plus-komisyon-tarifesi'],
            ['Avantajlı Ürün Etiketi', '/panel/promosyon/avantajli-urun-etiketi'],
            ['Flash Ürünler', '/panel/promosyon/flash-urunler'],
            ['İndirimler', '/panel/promosyon/indirimler'],
            ['Kampanyalar', '/panel/promosyon/kampanyalar'],
            ['Kampanya Oluştur', '/panel/promosyon/kampanya-olustur'],
            ['Avantajlı Teklifler', '/panel/promosyon/avantajli-teklifler'],
            ['Sepet Kampanyaları', '/panel/promosyon/sepet-kampanyalari'],
        ],
        'Raporlar' => [
            ['Sipariş Kârlılık Analizi', '/panel/rapor/siparis-karlilik'],
            ['Ürün Kârlılık Analizi', '/panel/rapor/urun-karlilik'],
            ['Kategori Kârlılık Analizi', '/panel/rapor/kategori-karlilik'],
            ['İade Zarar Analizi', '/panel/rapor/iade-zarar'],
            ['Reklam Kârlılık Analizi', '/panel/rapor/reklam-karlilik'],
            ['Kampanya Kârlılık Analizi', '/panel/rapor/kampanya-karlilik'],
        ],
        'Araçlar' => [
            ['Kâr Marjı Listesi', '/panel/kar-marji-listesi'],
            ['Buybox', '/panel/buybox'],
            ['Ürün Fiyatlandırma', '/panel/urun-fiyatlandirma'],
            ['Uyarı Sayfası', '/panel/uyarilar'],
            ['Hakediş & Desi Kontrolü', '/panel/hakedis-desi'],
        ],
        'Yönetim' => [
            ['Ürün Ayarları', '/panel/urunler'],
            ['Abonelik', '/panel/abonelik'],
            ['Ayarlar', '/panel/ayarlar'],
            ['Entegrasyon', '/panel/entegrasyon'],
            ['Kurulum Sihirbazı', '/panel/kurulum'],
            ['Destek', '/panel/destek'],
            ['Hesabım', '/panel/hesabim'],
        ],
    ];
}

/** Oturum yoksa giriş ekranına yollar; varsa kullanıcı id döner. */
function app_require_user(): int {
    $uid = covisca_current_user();
    if ($uid === null) {
        header('Location: /giris');
        exit;
    }

    $db = $GLOBALS['db'] ?? null;
    if (!$db instanceof PDO) {
        return $uid;
    }

    // Eski oturumlarda epoch yoksa ilk istekte damgalanır.
    if (!isset($_SESSION['epoch'])) {
        covisca_session_set_epoch(user_session_epoch($db, $uid));
    } elseif (!auth_session_ok($db, $uid)) {
        // Şifre değişti / sıfırlandı → tüm oturumlar düşer.
        covisca_logout();
        header('Location: /giris?expired=1');
        exit;
    }

    // E-posta doğrulanmadan panel yetkileri açılmaz.
    if (!user_is_verified($db, $uid)) {
        header('Location: /dogrula');
        exit;
    }

    // Bakım modu: müşteri paneli kapatılır (yönetici paneli etkilenmez).
    try {
        $mm = $db->query("SELECT value FROM system_settings WHERE key = 'maintenance_mode'")->fetchColumn();
        if ((string)$mm === '1') {
            http_response_code(503);
            app_maintenance_page($db);
            exit;
        }
    } catch (Throwable $e) {
        // tablo yoksa yok say
    }

    return $uid;
}

/** Bakım modu ekranı. */
function app_maintenance_page(PDO $db): void {
    $msg = '';
    try {
        $st = $db->prepare("SELECT value FROM system_settings WHERE key = 'maintenance_message'");
        $st->execute();
        $msg = (string)($st->fetchColumn() ?: '');
    } catch (Throwable $e) {}
    if (!headers_sent()) header('Content-Type: text/html; charset=utf-8');
    ?><!doctype html><html lang="tr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Bakım · covisca</title>
<style>body{margin:0;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Arial,sans-serif;background:radial-gradient(1200px 600px at 20% 0%,#0d2a67,#081426);color:#fff;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:20px}
.card{max-width:520px;text-align:center}.logo{font-size:26px;font-weight:800;letter-spacing:.5px}.logo b{color:#39bdf8}
h1{font-size:24px;margin:18px 0 8px}p{color:#c7d6ea;line-height:1.6}</style></head>
<body><div class="card"><div class="logo">covis<b>ca</b></div>
<h1>Kısa bir bakım çalışması yapıyoruz</h1>
<p><?= htmlspecialchars($msg !== '' ? $msg : 'Lütfen birkaç dakika sonra tekrar deneyin.', ENT_QUOTES, 'UTF-8') ?></p>
<p style="color:#7ecbff;font-size:13px">Verileriniz güvende.</p></div></body></html>
<?php
}

/**
 * Paket yetkisi (backend). Yetki yoksa kurumsal premium ekranı basar ve çıkar.
 * Süper admin / legacy planlar tüm özelliklere sahiptir (DB'de tanımlı).
 */
function app_require_feature(string $feature): void {
    $db = $GLOBALS['db'] ?? null;
    if (!$db instanceof PDO) return;

    $uid = covisca_current_user();
    if ($uid === null) {
        header('Location: /giris');
        exit;
    }

    $ent = sub_entitlements($db, $uid);
    if (sub_can($ent, $feature)) return;

    require_once __DIR__ . '/pages/subscription.php';
    if (!headers_sent()) http_response_code(403);
    app_premium_page($db, $feature);
    exit;
}

/** Oturumdaki e-posta; yoksa veritabanından bir kez okunup oturuma yazılır. */
function app_user_email(PDO $db, int $uid): string {
    $e = (string)($_SESSION['email'] ?? '');
    if ($e !== '') return $e;
    $st = $db->prepare('SELECT email FROM users WHERE id = ?');
    $st->execute([$uid]);
    $e = (string)($st->fetchColumn() ?: '');
    if ($e !== '') {
        covisca_session_start();
        $_SESSION['email'] = $e;
    }
    return $e;
}

/** HTML başlığı + menü + üst bar. */
function app_layout_start(string $title, string $route, array $opts = []): void {
    $email = (string)($opts['email'] ?? '');
    $group = '';
    foreach (app_nav() as $g => $items) {
        foreach ($items as [$label, $href]) {
            if ($href === $route) { $group = $g; break 2; }
        }
    }
    $sbStore = ''; $sbPlan = '';
    try {
        $db = $GLOBALS['db'] ?? null;
        $uid = covisca_current_user();
        if ($db instanceof PDO && $uid !== null) {
            $ent = sub_entitlements($db, $uid);
            $plan = $ent['plan'] ?? null;
            if (is_array($plan)) {
                $sbPlan = (string)($plan['name'] ?? $plan['plan_name'] ?? '');
                if ($sbPlan === '' && !empty($plan['code'])) {
                    $sbPlan = ['start' => 'Başlangıç', 'pro' => 'Profesyonel', 'enterprise' => 'Kurumsal'][(string)$plan['code']] ?? (string)$plan['code'];
                }
            }
            $intg = $ent['integration'] ?? null;
            if (is_array($intg)) $sbStore = (string)($intg['store_name'] ?? '');
            if ($sbStore === '') {
                $st = $db->prepare("SELECT store_name FROM integrations WHERE user_id = ? ORDER BY id DESC LIMIT 1");
                $st->execute([$uid]);
                $sbStore = (string)($st->fetchColumn() ?: '');
            }
        }
    } catch (Throwable $e) { /* kabuk süsü: hata paneli bozmaz */ }
    header('Content-Type: text/html; charset=utf-8');
    ?><!doctype html>
<html lang="tr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= view_e($title) ?> · covisca</title>
<link rel="icon" href="/assets/brand/favicon.svg" type="image/svg+xml">
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="/assets/tokens.css?v=<?= (int)@filemtime(__DIR__ . '/../public/assets/tokens.css') ?>">
<link rel="stylesheet" href="/assets/app.css?v=<?= (int)@filemtime(__DIR__ . '/../public/assets/app.css') ?>">
</head>
<body>
<div class="app" id="app">
  <div class="scrim" data-close-nav></div>
  <aside class="sidebar">
    <a class="brand" href="/panel">
      <img class="brand-logo" src="/assets/brand/covisca-logo-koyu-zemin.svg" alt="covisca">
    </a>
    <div class="nav-search-wrap"><input id="navSearch" class="nav-search" type="search" placeholder="Menüde ara…" aria-label="Menüde ara"></div>
    <nav class="nav">
      <?php foreach (app_nav() as $navGroup => $navItems): ?>
        <div class="nav-group">
          <button type="button" class="nav-title nav-title-btn" data-nav-toggle><?= view_e($navGroup) ?></button>
          <div class="nav-items">
          <?php foreach ($navItems as [$label, $href]): ?>
            <a class="nav-item<?= view_active($href, $route) ? ' is-active' : '' ?>" href="<?= view_e($href) ?>"><?= view_e($label) ?></a>
          <?php endforeach; ?>
          </div>
        </div>
      <?php endforeach; ?>
    </nav>
    <?php if ($sbStore !== '' || $sbPlan !== ''): ?>
    <div class="sb-foot">
      <?php if ($sbStore !== ''): ?><div class="sb-store"><?= view_e($sbStore) ?></div><?php endif; ?>
      <?php if ($sbPlan !== ''): ?><div class="sb-plan"><i></i><?= view_e($sbPlan) ?></div><?php endif; ?>
    </div>
    <?php endif; ?>
  </aside>

  <div class="main">
    <header class="topbar">
      <button class="icon-btn nav-toggle" type="button" data-open-nav aria-label="Menü">☰</button>
      <span class="crumb"><?= view_e($group !== '' ? $group : 'Panel') ?> › <b><?= view_e($title) ?></b></span>
      <div class="topbar-right">
        <?php if ($email !== ''): ?><span class="avatar"><?= view_e(mb_strtoupper(mb_substr($email, 0, 1))) ?></span><span class="user-email"><?= view_e($email) ?></span><?php endif; ?>
        <form method="post" action="/cikis" class="inline">
          <?= csrf_field() ?>
          <button class="btn btn-ghost btn-sm" type="submit">Çıkış</button>
        </form>
      </div>
    </header>
    <main class="content">
<?php
}

function app_layout_end(): void {
    ?>
    </main>
  </div>
</div>
<script>
  (function () {
    var app = document.getElementById('app');
    var open = document.querySelectorAll('[data-open-nav]');
    var close = document.querySelectorAll('[data-close-nav]');
    open.forEach(function (b) { b.addEventListener('click', function () { app.classList.add('nav-open'); }); });
    close.forEach(function (b) { b.addEventListener('click', function () { app.classList.remove('nav-open'); }); });
    try {
      var closed = JSON.parse(localStorage.getItem('navClosed') || '[]');
      document.querySelectorAll('.nav-group').forEach(function (g, i) {
        if (closed.indexOf(i) >= 0) g.classList.add('collapsed');
      });
      document.querySelectorAll('[data-nav-toggle]').forEach(function (b) {
        b.addEventListener('click', function () {
          var g = b.closest('.nav-group');
          g.classList.toggle('collapsed');
          var now = [];
          document.querySelectorAll('.nav-group').forEach(function (x, xi) { if (x.classList.contains('collapsed')) now.push(xi); });
          try { localStorage.setItem('navClosed', JSON.stringify(now)); } catch (e) {}
        });
      });
      var ns = document.getElementById('navSearch');
      if (ns) ns.addEventListener('input', function () {
        var q = ns.value.trim().toLocaleLowerCase('tr-TR');
        document.querySelectorAll('.nav-group').forEach(function (g) {
          var any = false;
          g.querySelectorAll('.nav-item').forEach(function (a) {
            var hit = !q || a.textContent.toLocaleLowerCase('tr-TR').indexOf(q) >= 0;
            a.classList.toggle('nav-hide', !hit);
            if (hit) any = true;
          });
          g.classList.toggle('nav-hide', !any);
          if (q) g.classList.remove('collapsed');
        });
      });
    } catch (e) {}
  })();
</script>
</body>
</html>
<?php
}

/** Sayfa içi kart başlığı. */
function app_page_head(string $title, string $subtitle = '', string $actions = ''): void {    ?>
    <div class="page-head">
      <div>
        <h2><?= view_e($title) ?></h2>
        <?php if ($subtitle !== ''): ?><p class="page-sub"><?= $subtitle ?></p><?php endif; ?>
      </div>
      <?php if ($actions !== ''): ?><div class="page-actions"><?= $actions ?></div><?php endif; ?>
    </div>
    <?php
}
