<?php
declare(strict_types=1);

/* Covisca müşteri paneli: modül gezinmesi ve ortak sayfa başlığı. */

require_once __DIR__ . '/../lib/view.php';
require_once __DIR__ . '/brand.php';
require_once __DIR__ . '/../lib/verify.php';
require_once __DIR__ . '/../lib/subscription.php';

/** Menü tanımı: [grup başlığı => [ [etiket, yol], ... ]]. */
function app_nav(): array {
    return [
        'Genel' => [
            ['Mağaza Özeti', '/panel'],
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
    app_brand_state('Kısa bir bakım çalışması yapıyoruz', $msg !== '' ? $msg : 'Lütfen birkaç dakika sonra tekrar deneyin.');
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
    $navigation = app_nav();
    $group = '';
    $current = '';
    foreach ($navigation as $navGroup => $items) {
        foreach ($items as [,$href]) {
            if ($href === $route || ($href !== '/panel' && str_starts_with($route, $href . '/'))) {
                $group = $navGroup;
                $current = $href;
                break 2;
            }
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
<link rel="stylesheet" href="/assets/tokens.css?v=<?= (int)@filemtime(__DIR__ . '/../public/assets/tokens.css') ?>">
<link rel="stylesheet" href="/assets/app.css?v=<?= (int)@filemtime(__DIR__ . '/../public/assets/app.css') ?>">
<?php app_brand_link(); ?>
<link rel="stylesheet" href="/assets/panel.css?v=<?= (int)filemtime(__DIR__ . '/../public/assets/panel.css') ?>">
<script src="/assets/panel.js?v=<?= (int)filemtime(__DIR__ . '/../public/assets/panel.js') ?>" defer></script>
<?php if (!empty($opts['finance_chart'])): ?>
<script src="/assets/finance-chart.js?v=<?= (int)filemtime(__DIR__ . '/../public/assets/finance-chart.js') ?>" defer></script>
<?php endif; ?>
</head>
<body class="workspace">
<a class="workspace-skip" href="#panel-content">İçeriğe geç</a>
<header class="workspace-header">
  <div class="workspace-frame">
    <div class="workspace-masthead">
      <a class="workspace-brand" href="/panel" aria-label="Covisca mağaza özeti">
        <img src="/assets/brand/covisca-logo-koyu-zemin.svg" alt="Covisca">
      </a>
      <button class="workspace-nav-toggle" type="button" aria-controls="workspace-modules" aria-expanded="false">
        <span class="workspace-menu-icon" aria-hidden="true"></span>Menü
      </button>
      <nav class="workspace-modules" id="workspace-modules" aria-label="Panel modülleri">
        <?php foreach ($navigation as $navGroup => $items): ?>
          <?php $groupLabel = match ($navGroup) { 'Genel' => 'Genel Bakış', 'Promosyon Kârlılık' => 'Promosyonlar', default => $navGroup }; ?>
          <details class="workspace-module" name="workspace-module"<?= $navGroup === $group ? ' data-current-module' : '' ?>>
            <summary><?= view_e($groupLabel) ?></summary>
            <ul class="workspace-module-menu">
              <?php foreach ($items as [$label, $href]): ?>
                <li><a href="<?= view_e($href) ?>"<?= $href === $current ? ' aria-current="' . ($href === $route ? 'page' : 'true') . '"' : '' ?>><?= view_e($label) ?></a></li>
              <?php endforeach; ?>
            </ul>
          </details>
        <?php endforeach; ?>
      </nav>
      <?php if ($sbStore !== ''): ?>
        <a class="workspace-store" href="/panel/entegrasyon" aria-label="Mağaza entegrasyonu · <?= view_e($sbStore) ?>">
          <strong><?= view_e($sbStore) ?></strong>
          <?php if ($sbPlan !== ''): ?><span><?= view_e($sbPlan) ?></span><?php endif; ?>
        </a>
      <?php endif; ?>
      <div class="workspace-actions">
        <button class="workspace-search" type="button" aria-label="Sayfa ara" data-panel-search>
          <span class="workspace-search-icon" aria-hidden="true"></span><span>Sayfa ara</span><kbd aria-hidden="true">Ctrl K</kbd>
        </button>
        <details class="workspace-account">
          <summary aria-label="Hesap menüsü"><span class="workspace-avatar"><?= view_e($email !== '' ? mb_strtoupper(mb_substr($email, 0, 1)) : 'C') ?></span></summary>
          <div class="workspace-account-menu">
            <?php if ($email !== ''): ?><span><?= view_e($email) ?></span><?php endif; ?>
            <a href="/panel/hesabim">Hesabım</a>
            <form method="post" action="/cikis">
              <?= csrf_field() ?>
              <button type="submit">Çıkış yap</button>
            </form>
          </div>
        </details>
      </div>
    </div>
  </div>
</header>
<dialog class="workspace-finder" id="panel-finder" aria-labelledby="panel-finder-title">
  <div class="workspace-finder-head">
    <h2 id="panel-finder-title">Sayfa ara</h2>
    <form method="dialog"><button class="btn btn-ghost btn-sm" type="submit">Kapat</button></form>
  </div>
  <input class="input" id="panel-finder-input" type="search" aria-label="Sayfa adı" placeholder="Sayfa adı yaz" autofocus>
  <div class="workspace-finder-results">
    <?php foreach ($navigation as $navGroup => $items): ?>
      <section data-finder-group>
        <h3><?= view_e($navGroup) ?></h3>
        <?php foreach ($items as [$label, $href]): ?>
          <a href="<?= view_e($href) ?>"<?= $href === $route ? ' aria-current="page"' : '' ?>><?= view_e($label) ?></a>
        <?php endforeach; ?>
      </section>
    <?php endforeach; ?>
    <p id="panel-finder-empty" role="status" hidden>Aramana uygun sayfa bulunamadı.</p>
  </div>
</dialog>
<main id="panel-content" class="content workspace-content" tabindex="-1">
<?php
}

/** Sayısal filtrelerin alt ve üst sınırlarını birlikte gösterir. */
function app_filter_range(string $label, string $minName, string $maxName, ?float $min, ?float $max): void {
    ?>
    <fieldset class="workspace-filter-range">
      <legend><?= view_e($label) ?></legend>
      <div>
        <input class="input input-sm" name="<?= view_e($minName) ?>" value="<?= view_e((string)$min) ?>" placeholder="En az" aria-label="<?= view_e($label . ' en az') ?>" inputmode="decimal">
        <input class="input input-sm" name="<?= view_e($maxName) ?>" value="<?= view_e((string)$max) ?>" placeholder="En çok" aria-label="<?= view_e($label . ' en çok') ?>" inputmode="decimal">
      </div>
    </fieldset>
    <?php
}

function app_layout_end(): void {
    ?>
</main>
</body>
</html>
<?php
}

/** Sayfa içi kart başlığı. */
function app_page_head(string $title, string $subtitle = '', string $actions = ''): void {    ?>
    <div class="page-head">
      <div>
        <h1><?= view_e($title) ?></h1>
        <?php if ($subtitle !== ''): ?><p class="page-sub"><?= $subtitle ?></p><?php endif; ?>
      </div>
      <?php if ($actions !== ''): ?><div class="page-actions"><?= $actions ?></div><?php endif; ?>
    </div>
    <?php
}

/** Yeni dosya eylemi yalnızca ekranda mevcut bir dosya varsa başlıkta yer alır. */
function app_upload_action(bool $hasUpload): string {
    return $hasUpload ? '<button class="btn" type="button" data-workspace-upload>Yeni dosya yükle</button>' : '';
}

function app_upload_panel_start(bool $hasUpload, string $description): void {
    ?>
    <?php if ($hasUpload): ?>
      <dialog class="card tariff-upload tariff-upload-dialog" id="workspace-upload" aria-labelledby="workspace-upload-title">
    <?php else: ?>
      <section class="card tariff-upload tariff-upload-first" aria-labelledby="workspace-upload-title">
    <?php endif; ?>
      <div class="tariff-upload-head">
        <div>
          <h2 id="workspace-upload-title"><?= $hasUpload ? 'Yeni dosya yükle' : 'İlk dosyanı yükle' ?></h2>
          <p><?= view_e($description) ?></p>
        </div>
        <?php if ($hasUpload): ?>
          <form method="dialog"><button type="submit" class="btn btn-ghost btn-sm">Kapat</button></form>
        <?php endif; ?>
      </div>
    <?php
}

function app_upload_panel_end(bool $hasUpload): void {
    echo $hasUpload ? '</dialog>' : '</section>';
}

function app_upload_picker(bool $allowCsv = false): void {
    ?>
    <label class="tariff-dropzone" for="file">
      <span class="tariff-file-icon" aria-hidden="true"></span>
      <strong>Dosya seç</strong>
      <span><?= $allowCsv ? 'XLSX veya CSV' : 'XLSX' ?></span>
      <input id="file" name="file" type="file" accept="<?= $allowCsv ? '.xlsx,.csv' : '.xlsx' ?>" required data-workspace-file>
    </label>
    <p class="tariff-upload-selection" id="workspace-file-selection" role="status" hidden></p>
    <?php
}
