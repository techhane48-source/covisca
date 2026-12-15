<?php
declare(strict_types=1);

/*
 * covisca — tek giriş noktası.
 *   HTML: /giris, /cikis, /panel ve alt sayfalar
 *   API : /api/*  (JSON)
 *
 * Geliştirme: php -S localhost:8010 -t server/php/public server/php/public/index.php
 */

require_once __DIR__ . '/../lib/crypto.php';
require_once __DIR__ . '/../lib/db.php';
require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/../lib/integration.php';
require_once __DIR__ . '/../lib/trendyol.php';
require_once __DIR__ . '/../lib/hb.php';
require_once __DIR__ . '/../lib/sync.php';
require_once __DIR__ . '/../lib/sync_run.php';
require_once __DIR__ . '/../lib/map.php';
require_once __DIR__ . '/../lib/csv.php';
require_once __DIR__ . '/../lib/finance.php';
require_once __DIR__ . '/../lib/session.php';
require_once __DIR__ . '/../lib/handlers.php';
require_once __DIR__ . '/../lib/view.php';
require_once __DIR__ . '/../lib/env.php';
require_once __DIR__ . '/../lib/mail.php';
require_once __DIR__ . '/../lib/verify.php';
require_once __DIR__ . '/../lib/mail_events.php';
require_once __DIR__ . '/../lib/throttle.php';
require_once __DIR__ . '/../lib/subscription.php';
require_once __DIR__ . '/../lib/billing.php';

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
$uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$route = rtrim($uri ?: '/', '/') ?: '/';

/* Üretimde hata ayrıntısını gösterme; yerelde göster. */
$host = (string)($_SERVER['HTTP_HOST'] ?? '');
if (!str_starts_with($host, 'localhost') && !str_starts_with($host, '127.0.0.1')) {
    ini_set('display_errors', '0');
    @ini_set('log_errors', '1');
}

set_exception_handler(static function (Throwable $e): void {
    error_log('covisca: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: text/html; charset=utf-8');
    }
    require_once __DIR__ . '/../app/brand.php';
    app_brand_state('İşlem tamamlanamadı', 'Lütfen tekrar deneyin.', '/panel', 'Panele dön');
});

/* ---- statik dosyalar (/assets/*) ---- */
if (str_starts_with($route, '/assets/')) {
    $assetsDir = realpath(__DIR__ . '/assets');
    if ($assetsDir && preg_match('#^/assets/([A-Za-z0-9._-]+(/[A-Za-z0-9._-]+)*)$#', $route, $m)) {
        $file = realpath($assetsDir . DIRECTORY_SEPARATOR . $m[1]);
        if ($file && str_starts_with($file, $assetsDir . DIRECTORY_SEPARATOR) && is_file($file)) {
            $types = [
                'css' => 'text/css; charset=utf-8',
                'js' => 'application/javascript; charset=utf-8',
                'svg' => 'image/svg+xml',
                'png' => 'image/png',
                'jpg' => 'image/jpeg',
                'jpeg' => 'image/jpeg',
                'webp' => 'image/webp',
                'ico' => 'image/x-icon',
                'woff2' => 'font/woff2',
            ];
            $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
            header('Content-Type: ' . ($types[$ext] ?? 'application/octet-stream'));
            header('Cache-Control: public, max-age=300');
            readfile($file);
            exit;
        }
    }
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../app/public_seo.php';

if ($method === 'GET' || $method === 'HEAD') {
    if ($route === '/robots.txt') {
        header('Content-Type: text/plain; charset=utf-8');
        echo "User-agent: *\nAllow: /\nSitemap: " . COVISCA_SEO_ORIGIN . "/sitemap.xml\n";
        exit;
    }
    if ($route === '/sitemap.xml') {
        app_public_sitemap();
        exit;
    }
}

$privateRoutes = ['/giris', '/cikis', '/dogrula', '/sifremi-unuttum', '/sifre-sifirla', '/healthz'];
if (in_array($route, $privateRoutes, true)
    || preg_match('#^/(admin|panel|api|odeme|webhook)(/|$)#', $route)) {
    header('X-Robots-Tag: noindex');
}

$db = covisca_db();

/* Hata izleme: fatal/warning/exception → error_events (admin: /admin/hatalar). */
require_once __DIR__ . '/../lib/monitor.php';
monitor_boot($db);

function covisca_respond_json(array $data): never {
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function covisca_json_input(): array {
    $raw = file_get_contents('php://input');
    $decoded = json_decode((string)$raw, true);
    if (is_array($decoded)) return $decoded;
    return $_POST;
}

/**
 * API için oturum kontrolü: giriş + epoch + e-posta doğrulaması.
 * Sayfa katmanındaki app_require_user() ile aynı kuralları uygular.
 */
function covisca_api_user(PDO $db): int {
    $uid = covisca_current_user();
    if ($uid === null) covisca_respond_json(['ok' => false, 'error' => 'Giriş gerekli']);

    if (!isset($_SESSION['epoch'])) {
        covisca_session_set_epoch(user_session_epoch($db, $uid));
    } elseif (!auth_session_ok($db, $uid)) {
        covisca_logout();
        covisca_respond_json(['ok' => false, 'error' => 'Oturum sona erdi, yeniden giriş yapın']);
    }

    if (!user_is_verified($db, $uid)) {
        covisca_respond_json(['ok' => false, 'error' => 'E-posta adresi doğrulanmadı']);
    }
    return (int)$uid;
}

/** API'de durum değiştiren istekler için CSRF (X-CSRF-Token başlığı veya _csrf alanı). */
function covisca_api_csrf(): void {
    $token = (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['_csrf'] ?? ''));
    if (!csrf_valid($token)) {
        covisca_respond_json(['ok' => false, 'error' => 'CSRF doğrulaması başarısız']);
    }
}

/** API + paket yetkisi (backend'de uygulanır; frontend'e güvenilmez). */
function covisca_api_user_paid(PDO $db): int {
    $uid = covisca_api_user($db);
    if (!sub_can(sub_entitlements($db, $uid), 'api.access')) {
        http_response_code(403);
        covisca_respond_json([
            'ok' => false,
            'error' => 'Bu özellik için aktif abonelik gerekli',
            'upgrade' => '/panel/abonelik',
        ]);
    }
    return $uid;
}

/** Yer tutucu (henüz yazılmamış) modül tanımı. */function covisca_placeholder_for(string $route): ?array {
    $map = [
        '/panel/canli-performans' => ['Canlı Performans', 'Saatlik kâr/ciro grafiği, bugün sipariş alan ürünler ve iade oranı.'],
        '/panel/promosyon/plus-komisyon-tarifesi' => ['Plus Komisyon Tarifesi', 'Trendyol Plus fiyatlandırmasında kârlılık.'],
        '/panel/promosyon/avantajli-urun-etiketi' => ['Avantajlı Ürün Etiketi', 'Süper/Çok/Avantaj etiketli fiyatlarda kârlılık analizi.'],        '/panel/promosyon/flash-urunler' => ['Flash Ürünler', '24 saatlik flash fiyatlarında kârlılık.'],
        '/panel/rapor/reklam-karlilik' => ['Reklam Kârlılık Analizi', 'Reklam harcaması, bakiye, kesintiler, reklam/satış ve reklam/kâr oranı.'],
        '/panel/buybox' => ['Buybox', 'Rakip fiyat takibi ve buybox kazanma oranı.'],
    ];
    return $map[$route] ?? null;
}

/* ---- HTML rotaları ---- */

/* Super Admin paneli (müşteri oturumundan bağımsız). */
if ($route === '/admin' || str_starts_with($route, '/admin/')) {
    require_once __DIR__ . '/../app/admin/router.php';
    admin_route($db, $route, $method);
    exit;
}

if ($route === '/') {
    if (covisca_current_user() !== null) { header('Location: /panel'); exit; }
    require_once __DIR__ . '/../app/pages/public_info.php';
    app_home_page($db);
    exit;
}
if ($route === COVISCA_PROFIT_GUIDE_PATH || $route === COVISCA_GUIDES_PATH
    || str_starts_with($route, COVISCA_GUIDES_PATH . '/')) {
    require_once __DIR__ . '/../app/pages/seller_guides.php';
    app_seller_resource_page($db, $route);
    exit;
}
if ($route === COVISCA_ANALYTICS_PATH || $route === COVISCA_COST_PATH) {
    require_once __DIR__ . '/../app/pages/product_public.php';
    app_public_product_page($db, $route);
    exit;
}
if ($route === '/hakkimizda') {
    require_once __DIR__ . '/../app/pages/public_info.php';
    app_about_page($db);
    exit;
}
if ($route === '/iletisim') {
    require_once __DIR__ . '/../app/pages/public_info.php';
    app_contact_page($db);
    exit;
}

if ($route === '/cikis') {
    if ($method === 'POST' && csrf_valid($_POST['_csrf'] ?? null)) {
        covisca_logout();
    }
    header('Location: /giris');
    exit;
}

if ($route === '/giris') {
    require_once __DIR__ . '/../app/pages/login.php';
    if ($method === 'GET' && covisca_current_user() !== null) {
        header('Location: /panel');
        exit;
    }
    app_login_page($db);
    exit;
}

if ($route === '/dogrula') {
    require_once __DIR__ . '/../app/pages/verify_email.php';
    app_verify_page($db);
    exit;
}

if ($route === '/sifremi-unuttum') {
    require_once __DIR__ . '/../app/pages/password_reset.php';
    app_forgot_page($db);
    exit;
}

if ($route === '/sifre-sifirla') {
    require_once __DIR__ . '/../app/pages/password_reset.php';
    app_reset_page($db);
    exit;
}

/* ---- Sağlık uç noktası (hassas bilgi yok: yalnız durum ve sayaçlar) ---- */
if ($route === '/healthz') {
    require_once __DIR__ . '/../lib/resilience.php';
    require_once __DIR__ . '/../lib/payment.php';
    require_once __DIR__ . '/../lib/mail.php';
    $health = ops_health($db);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($health, JSON_UNESCAPED_UNICODE);
    exit;
}

/* ---- Ödeme webhook (imzalı, oturumsuz) ---- */
if ($route === '/webhook/odeme') {
    if ($method !== 'POST') {
        http_response_code(405);
        exit;
    }
    $raw = (string)file_get_contents('php://input');
    $res = billing_handle_webhook($db, payment_headers(), $raw);
    http_response_code((int)($res['http'] ?? 200));
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => !empty($res['ok'])], JSON_UNESCAPED_UNICODE);
    exit;
}

/* ---- Ödeme dönüş / mock formu ---- */
if ($route === '/odeme/sonuc') {
    require_once __DIR__ . '/../app/pages/checkout.php';
    app_payment_result($db);
    exit;
}
if ($route === '/odeme/mock') {
    require_once __DIR__ . '/../app/pages/checkout.php';
    app_mock_pay_page($db);
    exit;
}

/* ---- Public bilgi sayfaları (oturum gerekmez) ---- */
if ($route === '/fiyat') {
    require_once __DIR__ . '/../app/pages/public_info.php';
    app_pricing_page($db);
    exit;
}
if ($route === '/yardim' || str_starts_with($route, '/yardim/')) {
    require_once __DIR__ . '/../app/pages/public_info.php';
    app_help_page($db, $route === '/yardim' ? '' : substr($route, strlen('/yardim/')));
    exit;
}
if ($route === '/hukuki' || str_starts_with($route, '/hukuki/')) {
    require_once __DIR__ . '/../app/pages/public_info.php';
    app_legal_page($db, $route === '/hukuki' ? '' : substr($route, strlen('/hukuki/')));
    exit;
}

if ($route === '/panel' || str_starts_with($route, '/panel/')) {
    require_once __DIR__ . '/../app/layout.php';
    require_once __DIR__ . '/../app/pages/dashboard.php';
    require_once __DIR__ . '/../app/pages/orders.php';
    require_once __DIR__ . '/../app/pages/products.php';
    require_once __DIR__ . '/../app/pages/integration.php';
    require_once __DIR__ . '/../app/pages/settings.php';
    require_once __DIR__ . '/../app/pages/promo_tariff.php';
    require_once __DIR__ . '/../app/pages/flash.php';
    require_once __DIR__ . '/../app/pages/plus.php';
    require_once __DIR__ . '/../app/pages/star.php';
    require_once __DIR__ . '/../app/pages/reports.php';
    require_once __DIR__ . '/../app/pages/campaigns.php';
    require_once __DIR__ . '/../app/pages/campaign_builder.php';
    require_once __DIR__ . '/../app/pages/discounts.php';
    require_once __DIR__ . '/../app/pages/campaign_files.php';
    require_once __DIR__ . '/../app/pages/ads_live.php';
    require_once __DIR__ . '/../app/pages/alerts_entitlement.php';
    require_once __DIR__ . '/../app/pages/pricing_margin.php';
    require_once __DIR__ . '/../app/pages/subscription.php';
    require_once __DIR__ . '/../app/pages/checkout.php';
    require_once __DIR__ . '/../app/pages/buybox.php';
    require_once __DIR__ . '/../app/pages/placeholder.php';
    require_once __DIR__ . '/../app/pages/support.php';
    require_once __DIR__ . '/../app/pages/account.php';
    require_once __DIR__ . '/../app/pages/onboarding.php';

    $uid = app_require_user();

    if ($route === '/panel') {
        app_dashboard_page($db);
        exit;
    }
    if ($route === '/panel/rapor/siparis-karlilik') {
        app_orders_page($db);
        exit;
    }
    if ($route === '/panel/rapor/urun-karlilik') {
        app_report_products_page($db);
        exit;
    }
    if ($route === '/panel/rapor/kategori-karlilik') {
        app_report_categories_page($db);
        exit;
    }
    if ($route === '/panel/rapor/iade-zarar') {
        app_report_returns_page($db);
        exit;
    }
    if ($route === '/panel/rapor/reklam-karlilik') {
        app_report_ads_page($db);
        exit;
    }
    if ($route === '/panel/canli-performans' || $route === '/panel/buybox') {
        // Sorunlu özelliği tamamen kapatmadan devre dışı bırakma: feature flag kapısı.
        require_once __DIR__ . '/../lib/founder.php';
        founder_migrate($db);
        $flagKey = $route === '/panel/buybox' ? 'feature.buybox' : 'feature.live_performance';
        if (!feature_enabled($db, $flagKey, $uid, sub_entitlements($db, $uid)['plan'] ?? null)) {
            app_placeholder_page('Geçici olarak kapalı', $route,
                'Bu araç bakım nedeniyle kısa süre devre dışı. Diğer araçlar çalışmaya devam ediyor.',
                [], app_user_email($db, $uid));
            exit;
        }
    }
    if ($route === '/panel/canli-performans') {
        app_live_page($db);
        exit;
    }
    if ($route === '/panel/uyarilar') {
        app_alerts_page($db);
        exit;
    }
    if ($route === '/panel/hakedis-desi') {
        app_entitlement_page($db);
        exit;
    }
    if ($route === '/panel/urun-fiyatlandirma') {
        app_pricing_page($db);
        exit;
    }
    if ($route === '/panel/kar-marji-listesi') {
        app_margin_list_page($db);
        exit;
    }
    if ($route === '/panel/buybox') {
        app_buybox_page($db);
        exit;
    }
    if ($route === '/panel/urunler') {
        app_products_page($db);
        exit;
    }
    if ($route === '/panel/urunler/sablon') {
        app_products_template($db);
        exit;
    }
    if ($route === '/panel/urunler/excel') {
        app_products_export($db);
        exit;
    }
    if ($route === '/panel/entegrasyon') {
        app_integration_page($db);
        exit;
    }
    if ($route === '/panel/kurulum') {
        app_onboarding_page($db);
        exit;
    }
    if ($route === '/panel/destek') {
        app_support_page($db);
        exit;
    }
    if ($route === '/panel/hesabim') {
        app_account_page($db);
        exit;
    }
    if ($route === '/panel/verilerim') {
        app_account_export($db);
        exit;
    }
    if ($route === '/panel/abonelik') {
        app_subscription_page($db);
        exit;
    }
    if ($route === '/panel/abonelik/satin-al') {
        app_checkout_page($db);
        exit;
    }
    if ($route === '/panel/ayarlar') {
        app_settings_page($db);
        exit;
    }
    if ($route === '/panel/promosyon/urun-komisyon-tarifesi') {
        app_promo_tariff_page($db);
        exit;
    }
    if ($route === '/panel/promosyon/plus-komisyon-tarifesi') {
        app_plus_page($db);
        exit;
    }
    if ($route === '/panel/promosyon/plus-komisyon-tarifesi/download') {
        app_plus_download($db);
        exit;
    }
    if ($route === '/panel/promosyon/avantajli-urun-etiketi') {
        app_star_page($db);
        exit;
    }
    if ($route === '/panel/promosyon/avantajli-urun-etiketi/download') {
        app_star_download($db);
        exit;
    }
    if ($route === '/panel/promosyon/flash-urunler') {
        app_flash_page($db);
        exit;
    }
    if ($route === '/panel/promosyon/flash-urunler/download') {
        app_flash_download($db);
        exit;
    }
    if ($route === '/panel/promosyon/urun-komisyon-tarifesi/download') {
        app_promo_tariff_download($db);
        exit;
    }
    if ($route === '/panel/promosyon/kampanyalar') {
        app_campaigns_page($db);
        exit;
    }
    if ($route === '/panel/promosyon/kampanya-olustur') {
        app_campaign_builder_page($db);
        exit;
    }
    if ($route === '/panel/promosyon/indirimler') {
        app_discounts_page($db);
        exit;
    }
    if ($route === '/panel/promosyon/avantajli-teklifler') {
        app_campaign_files_page($db, 'offers');
        exit;
    }
    if ($route === '/panel/promosyon/sepet-kampanyalari') {
        app_campaign_files_page($db, 'basket');
        exit;
    }
    if ($route === '/panel/rapor/kampanya-karlilik') {
        app_campaign_detail_page($db);
        exit;
    }

    $ph = covisca_placeholder_for($route);
    if ($ph !== null) {
        app_placeholder_page($ph[0], $route, $ph[1], [], app_user_email($db, $uid));
        exit;
    }

    http_response_code(404);
    app_placeholder_page('Sayfa bulunamadı', '/panel', 'Bu adres tanımlı değil.', [], app_user_email($db, $uid));
    exit;
}

/* ---- JSON API ---- */
try {
    switch ($route) {
        case '/api/register':
            if ($method !== 'POST') covisca_respond_json(['ok' => false, 'error' => 'Metot desteklenmiyor']);
            $ip = verify_client_ip();
            $thr = register_throttle_check($db, $ip);
            if (empty($thr['ok'])) covisca_respond_json(['ok' => false, 'error' => (string)$thr['error']]);
            // Yayın modu kapısı: PRE_LAUNCH/BETA yalnız davetli/beta üyesi e-postaları kabul eder.
            require_once __DIR__ . '/../lib/experience.php';
            require_once __DIR__ . '/../lib/founder.php';
            $regGate = registration_open($db, (string)(covisca_json_input()['email'] ?? ''));
            if (empty($regGate['ok'])) covisca_respond_json(['ok' => false, 'error' => (string)$regGate['error']]);
            $r = handle_register($db, covisca_json_input());
            if ($r['ok']) {
                register_throttle_record($db, $ip);
                covisca_login_user((int)$r['id'], null, user_session_epoch($db, (int)$r['id']));
                mail_event_verification($db, (int)$r['id'], $ip);
            }
            covisca_respond_json($r);

        case '/api/login-pin-request':
            if ($method !== 'POST') covisca_respond_json(['ok' => false, 'error' => 'Metot desteklenmiyor']);
            $ip = verify_client_ip();
            $thr = login_throttle_check($db, (string)(covisca_json_input()['email'] ?? ''), $ip);
            if (empty($thr['ok'])) covisca_respond_json(['ok' => false, 'error' => (string)$thr['error']]);
            covisca_respond_json(handle_login_pin_request($db, covisca_json_input()));

        case '/api/login-pin-verify':
            if ($method !== 'POST') covisca_respond_json(['ok' => false, 'error' => 'Metot desteklenmiyor']);
            covisca_respond_json(handle_login_pin_verify($db, covisca_json_input()));

        case '/api/login':
            if ($method !== 'POST') covisca_respond_json(['ok' => false, 'error' => 'Metot desteklenmiyor']);
            $input = covisca_json_input();
            $ip = verify_client_ip();
            $email = (string)($input['email'] ?? '');
            $thr = login_throttle_check($db, $email, $ip);
            if (empty($thr['ok'])) covisca_respond_json(['ok' => false, 'error' => (string)$thr['error']]);
            $r = handle_login($db, $input);
            if ($r['ok']) {
                login_throttle_clear($db, $email, $ip);
                covisca_login_user((int)$r['id'], (string)($r['email'] ?? $email), user_session_epoch($db, (int)$r['id']));
            } else {
                login_throttle_fail($db, $email, $ip);
            }
            covisca_respond_json($r);

        case '/api/logout':
            covisca_logout();
            covisca_respond_json(['ok' => true]);

        case '/api/me':
            $uid = covisca_current_user();
            covisca_respond_json($uid === null ? ['ok' => false] : ['ok' => true, 'user_id' => $uid]);

        case '/api/integration':
            if ($method !== 'POST') covisca_respond_json(['ok' => false, 'error' => 'Metot desteklenmiyor']);
            // Aboneliği olmayan YENİ müşteri için: bağlantı kurulur, ardından 7 günlük deneme
            // otomatik başlatılır (mağaza başına ömür boyu 1 kez; başkası kullanmışsa reddedilir).
            $uid = covisca_api_user($db);
            covisca_api_csrf();
            $res = handle_integration_save($db, $uid, covisca_json_input());
            if (!empty($res['ok'])) {
                $ent = sub_entitlements($db, $uid);
                if (!sub_can($ent, 'api.access')) {
                    $trial = sub_start_trial($db, $uid, (int)($res['id'] ?? 0));
                    if (empty($trial['ok'])) {
                        // Deneme hakkı yoksa entegrasyonu erişimsiz bırak (arşiv)
                        $db->prepare("UPDATE integrations SET status = 'archived' WHERE id = ? AND user_id = ?")
                            ->execute([(int)($res['id'] ?? 0), $uid]);
                        http_response_code(403);
                        covisca_respond_json([
                            'ok' => false,
                            'error' => (string)($trial['error'] ?? 'Bu özellik için aktif abonelik gerekli'),
                            'upgrade' => '/panel/abonelik',
                        ]);
                    }
                }
            }
            covisca_respond_json($res);

        case '/api/products/cost':
            if ($method !== 'POST') covisca_respond_json(['ok' => false, 'error' => 'Metot desteklenmiyor']);
            $uid = covisca_api_user_paid($db);
            covisca_api_csrf();
            covisca_respond_json(handle_product_set_cost($db, $uid, covisca_json_input()));

        case '/api/products/desi':
            if ($method !== 'POST') covisca_respond_json(['ok' => false, 'error' => 'Metot desteklenmiyor']);
            $uid = covisca_api_user_paid($db);
            covisca_api_csrf();
            covisca_respond_json(handle_product_set_desi($db, $uid, covisca_json_input()));

        case '/api/products/desi/bulk':
            if ($method !== 'POST') covisca_respond_json(['ok' => false, 'error' => 'Metot desteklenmiyor']);
            $uid = covisca_api_user_paid($db);
            covisca_api_csrf();
            covisca_respond_json(handle_product_set_desis_bulk($db, $uid, covisca_json_input()));

        case '/api/products':
            if ($method !== 'GET') covisca_respond_json(['ok' => false, 'error' => 'Metot desteklenmiyor']);
            $uid = covisca_api_user_paid($db);
            covisca_respond_json(handle_products_list($db, $uid, covisca_json_input()));

        case '/api/dashboard':
            if ($method !== 'GET') covisca_respond_json(['ok' => false, 'error' => 'Metot desteklenmiyor']);
            $uid = covisca_api_user_paid($db);
            covisca_respond_json(handle_dashboard($db, $uid, covisca_json_input()));

        case '/api/orders/summary':
            if ($method !== 'GET') covisca_respond_json(['ok' => false, 'error' => 'Metot desteklenmiyor']);
            $uid = covisca_api_user_paid($db);
            covisca_respond_json(handle_orders_summary($db, $uid, covisca_json_input()));

        case '/api/orders':
            if ($method !== 'GET') covisca_respond_json(['ok' => false, 'error' => 'Metot desteklenmiyor']);
            $uid = covisca_api_user_paid($db);
            covisca_respond_json(handle_orders_list($db, $uid, covisca_json_input()));

        default:
            http_response_code(404);
            covisca_respond_json(['ok' => false, 'error' => 'Bulunamadı: ' . $route]);
    }
} catch (Throwable $e) {
    http_response_code(500);
    covisca_respond_json(['ok' => false, 'error' => 'Sunucu hatası']);
}
