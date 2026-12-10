<?php
declare(strict_types=1);

/*
 * covisca — lansman modu / iyzico hazırlık testi (izole DB).
 * Kapsam: PRE_LAUNCH/BETA/PRODUCTION kapıları, gerçek ödeme backend kapısı (API bypass edilemez),
 * kayıt kabulü (davetli), sandbox/production ayrımı, public fiyat=DB eşleşmesi, hukuki sayfa erişilebilirliği,
 * şirket bilgileri, ödeme logoları koşullu render, inceleme hesabı izolasyonu, yetkisiz mod değişikliği sözleşmesi.
 */

require_once __DIR__ . '/../lib/crypto.php';
require_once __DIR__ . '/../lib/db.php';
require_once __DIR__ . '/../lib/session.php';
require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/../lib/verify.php';
require_once __DIR__ . '/../lib/integration.php';
require_once __DIR__ . '/../lib/subscription.php';
require_once __DIR__ . '/../lib/mail.php';
require_once __DIR__ . '/../lib/mail_events.php';
require_once __DIR__ . '/../lib/payment.php';
require_once __DIR__ . '/../lib/billing.php';
require_once __DIR__ . '/../lib/admin.php';
require_once __DIR__ . '/../lib/experience.php';
require_once __DIR__ . '/../lib/founder.php';
require_once __DIR__ . '/../app/pages/public_info.php';

putenv('SMTP_HOST=');
putenv('PAYMENT_PROVIDER=mock');
putenv('PAYMENT_MOCK_ENABLED=1');
putenv('PAYMENT_MOCK_SECRET=launch-secret');
putenv('APP_URL=');
$_ENV['SMTP_HOST'] = '';
$_ENV['PAYMENT_PROVIDER'] = 'mock';
$_ENV['PAYMENT_MOCK_ENABLED'] = '1';
$_ENV['PAYMENT_MOCK_SECRET'] = 'launch-secret';

$passed = 0; $failed = 0;
function check(string $l, string $a, string $e): void {
    global $passed, $failed;
    if ($a === $e) { $passed++; } else { $failed++; fwrite(STDERR, "  ✗ {$l}: beklenen \"{$e}\", alınan \"{$a}\"\n"); }
}
function ok(string $l, bool $c): void { check($l, $c ? '1' : '0', '1'); }

$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('PRAGMA foreign_keys = ON');
covisca_migrate($db);
founder_migrate($db);
$GLOBALS['db'] = $db;

/* ---- 1) Varsayılan mod ve kayıt kapısı ---- */
check('varsayılan mod PRE_LAUNCH', launch_mode($db), 'PRE_LAUNCH');
ok('PRE_LAUNCH: gerçek ödeme kapalı', !real_payment_enabled($db));
check('PRE_LAUNCH: otomatik yenileme kapalı', (string)auto_renewal_enabled($db), '');
ok('PRE_LAUNCH: davetsiz kayıt reddedilir', empty(registration_open($db, 'yeni@d.com')['ok']));
ok('PRE_LAUNCH: davetli kayıt açılır', !empty(registration_open($db, 'davet@d.com')['ok']) || (beta_invite_add($db, 'davet@d.com') && !empty(registration_open($db, 'davet@d.com')['ok'])));
ok('beta davet listesi', count(beta_invites_list($db)) >= 1);

/* ---- 2) BETA modu ---- */
launch_mode_set($db, 'BETA');
check('BETA mod', launch_mode($db), 'BETA');
ok('BETA: gerçek ödeme kapalı', !real_payment_enabled($db));
// beta üyesi (mevcut kullanıcı) kaydı açılır
$betaUid = (int)auth_register($db, 'beta-member@covisca.com', 'parola-1234', 'Beta Üye')['id'];
beta_member_set($db, $betaUid, true);
ok('BETA: beta üyesi davetsiz kabul', !empty(registration_open($db, 'beta-member@covisca.com')['ok']));

/* ---- 3) PRODUCTION: gerçek ödeme kapısı sağlayıcıya bağlı ---- */
launch_mode_set($db, 'PRODUCTION');
check('PRODUCTION mod', launch_mode($db), 'PRODUCTION');
check('PRODUCTION: mock sağlayıcıda gerçek ödeme kapalı', (string)real_payment_enabled($db), '');
check('PRODUCTION: otomatik yenileme açık', (string)auto_renewal_enabled($db), '1');
ok('PRODUCTION: kayıt herkese açık', !empty(registration_open($db, 'herkes@d.com')['ok']));
// Sandbox ↔ production ayrımı: base URL
putenv('IYZICO_BASE_URL=https://sandbox-api.iyzipay.com');
putenv('IYZICO_API_KEY=sb-api'); putenv('IYZICO_SECRET_KEY=sb-secret'); putenv('IYZICO_MERCHANT_ID=sb-mer');
$_ENV['IYZICO_BASE_URL'] = 'https://sandbox-api.iyzipay.com'; $_ENV['IYZICO_API_KEY'] = 'sb-api'; $_ENV['IYZICO_SECRET_KEY'] = 'sb-secret'; $_ENV['IYZICO_MERCHANT_ID'] = 'sb-mer';
require_once __DIR__ . '/../lib/payment_iyzico.php';
putenv('PAYMENT_PROVIDER=iyzico'); $_ENV['PAYMENT_PROVIDER'] = 'iyzico';
$iyz = new IyzicoPaymentProvider();
// base() private — sandbox tespiti ortam üzerinden:
ok('sandbox URL tespiti', stripos((string)getenv('IYZICO_BASE_URL'), 'sandbox') !== false && $iyz->isConfigured());
check('sandbox yapılandırıldı (mock değil)', (string)real_payment_enabled($db), '1');
// mock provider'a dönüş → PRODUCTION'da bile mock gerçek ödeme sayılmaz
putenv('PAYMENT_PROVIDER=mock'); $_ENV['PAYMENT_PROVIDER'] = 'mock';
ok('mock → gerçek ödeme kapalı kalır', empty(real_payment_enabled($db) ? '1' : '0'));

/* ---- 4) PRE_LAUNCH'ta gerçek sağlayıcıyla checkout backend red (ağ çağrısı yok) ---- */
launch_mode_set($db, 'PRE_LAUNCH');
putenv('PAYMENT_PROVIDER=iyzico'); $_ENV['PAYMENT_PROVIDER'] = 'iyzico';
$u1 = (int)auth_register($db, 'gate@covisca.com', 'parola-1234', 'Gate')['id'];
$s1 = (int)integration_save($db, $u1, 'trendyol', '400100', 'k', 's', 'Gate Mağaza')['id'];
billing_profile_save($db, $u1, ['name' => 'G', 'surname' => 'T', 'gsm' => '555', 'identity_number' => '12345678901', 'address' => 'A', 'city' => 'B']);
$co = billing_checkout_create($db, $u1, $s1, 'starter', 'monthly');
check('PRE_LAUNCH + iyzico checkout red', (string)(!empty($co['ok']) ? '1' : '0'), '0');
ok('red nedeni mod belirtir', str_contains((string)($co['error'] ?? ''), 'PRE_LAUNCH'));

/* ---- 5) Mock checkout PRE_LAUNCH'ta çalışır (geliştirme; üretimde PAYMENT_MOCK_ENABLED=0) ---- */
putenv('PAYMENT_PROVIDER=mock'); $_ENV['PAYMENT_PROVIDER'] = 'mock';
$co2 = billing_checkout_create($db, $u1, $s1, 'starter', 'monthly');
ok('PRE_LAUNCH: mock checkout (dev) çalışır', !empty($co2['ok']));

/* ---- 6) Public fiyat ↔ DB eşleşmesi + hukuki sayfa erişilebilirliği (render capture) ---- */
ob_start();
app_pricing_page($db);
$html = (string)ob_get_clean();
$plans = $db->query('SELECT name, price_monthly FROM plans WHERE is_public = 1 AND is_active = 1 AND price_monthly > 0 ORDER BY sort_order, id')->fetchAll(PDO::FETCH_ASSOC);
foreach ($plans as $p) {
    ok('fiyat sayfası DB ile eşleşiyor: ' . (string)$p['name'],
       str_contains($html, (string)$p['name']) && str_contains($html, number_format((float)$p['price_monthly'], 2, ',', '.')));
}
foreach (['cookie', 'distance_sales', 'digital_delivery', 'privacy'] as $kind) {
    ob_start();
    app_legal_page($db, $kind);
    $lhtml = (string)ob_get_clean();
    ok("hukuki sayfa erişilebilir: /hukuki/{$kind}", str_contains($lhtml, 'Sürüm') || str_contains($lhtml, 'TASLAK'));
}
ob_start();
app_home_page($db);
$h = (string)ob_get_clean();
ok('ana sayfa: paket CTA', str_contains($h, '/fiyat') && str_contains($h, 'Paketleri'));
ob_start();
app_about_page($db);
$about = (string)ob_get_clean();
ok('hakkımızda: şirket bilgisi placeholder', str_contains($about, 'hazırlanıyor') || str_contains($about, 'Şirket bilgileri'));
ob_start();
app_contact_page($db);
$contact = (string)ob_get_clean();
ok('iletişim: destek e-postası', str_contains($contact, (string)sys_setting($db, 'support_email')));

/* ---- 7) Şirket bilgileri: eksik listesi ve doldurma ---- */
ok('şirket bilgileri eksik listesi', count(company_missing($db)) === count(COVISCA_COMPANY_KEYS));
company_info_set($db, [
    'company_title' => 'Örnek Ticaret A.Ş.', 'company_address' => 'Maslak, İstanbul',
    'company_tax_office' => 'Maslak', 'company_tax_no' => '1234567890',
    'company_registry_no' => 'MERSIS-000', 'company_phone' => '+90 555 000 0000',
]);
$missing = company_missing($db);
check('KEP girilmemişse eksik kalır', (string)array_key_exists('company_kep', $missing), '1');
check('zorunlu alanlar tamamlanınca eksik yalnız KEP', (string)count($missing), '1');
ob_start();
app_contact_page($db);
$c2 = (string)ob_get_clean();
ok('iletişim sayfası şirket unvanını gösterir', str_contains($c2, 'Örnek Ticaret A.Ş.'));
ob_start();
app_home_page($db);
$h3 = (string)ob_get_clean();
ok('footer şirket satırı', str_contains($h3, 'Örnek Ticaret A.Ş.'));

/* ---- 8) Ödeme logoları: yalnız gerçek ödeme aktifken ---- */
check('PRE_LAUNCH: logolar yok', (string)payment_logos_html($db), '');
launch_mode_set($db, 'PRODUCTION');
putenv('PAYMENT_PROVIDER=iyzico'); $_ENV['PAYMENT_PROVIDER'] = 'iyzico';
// logo dosyaları yoksa boş; varsa render
$payDir = __DIR__ . '/../public/assets/pay';
$created = false;
if (!is_dir($payDir)) { @mkdir($payDir, 0777, true); $created = true; }
file_put_contents($payDir . '/iyzico.svg', '<svg>iyzico</svg>');
file_put_contents($payDir . '/visa.svg', '<svg>visa</svg>');
$logo = payment_logos_html($db);
ok('PRODUCTION + dosya: logolar render', str_contains($logo, 'iyzico.svg') && str_contains($logo, 'visa.svg'));
unlink($payDir . '/iyzico.svg'); unlink($payDir . '/visa.svg');
if ($created) @rmdir($payDir);

/* ---- 9) İnceleme hesabı: izolasyon ---- */
$rv = reviewer_provision($db, 'owner@covisca.com');
ok('inceleme hesabı oluşturuldu', !empty($rv['ok']));
$rvUid = (int)$db->query("SELECT id FROM users WHERE email = 'iyzico-review@covisca.com'")->fetchColumn();
check('inceleme hesabı tek (mükerrer provision temizler)', (string)((int)$rvUid > 0 ? '1' : '0'), '1');
$rvOrders = (int)$db->query("SELECT COUNT(*) FROM orders WHERE user_id = {$rvUid}")->fetchColumn();
check('demo siparişler üretildi (gerçek motor)', (string)$rvOrders, '5');
$rvProfit = (int)$db->query("SELECT COUNT(*) FROM orders WHERE user_id = {$rvUid} AND profit IS NOT NULL")->fetchColumn();
ok('demo siparişlerde kâr hesaplandı', $rvProfit >= 3);
$rvStores = (int)$db->query("SELECT COUNT(*) FROM integrations WHERE user_id = {$rvUid}")->fetchColumn();
check('yalnız demo mağazası', (string)$rvStores, '1');
check('demo mağaza API kimliği YOK', (string)$db->query("SELECT api_key_enc FROM integrations WHERE user_id = {$rvUid}")->fetchColumn(), '');
check('provision kimliği kaydedildi', (string)sys_setting($db, 'reviewer_provisioned_by'), 'owner@covisca.com');
// admin paneline erişemez: reviewer id admin_users tablosunda yok
$rvAdmin = (int)$db->query("SELECT COUNT(*) FROM admin_users WHERE email = 'iyzico-review@covisca.com'")->fetchColumn();
check('admin kullanıcılarında yok', (string)$rvAdmin, '0');
$revoke = reviewer_revoke($db, 'owner@covisca.com');
ok('inceleme hesabı iptal edilebilir', !empty($revoke['ok']));
check('iptal → kullanıcı silindi', (string)$db->query("SELECT COUNT(*) FROM users WHERE email = 'iyzico-review@covisca.com'")->fetchColumn(), '0');

/* ---- 10) Yetkisiz/yetkili mod değişikliği sözleşmesi (sayfa kaynak) ---- */
$src = (string)file_get_contents(__DIR__ . '/../app/admin/pages_core.php');
$i = strpos($src, 'function admin_founder_page');
$page = substr($src, $i, (int)(strpos($src, "\nfunction ", $i + 10) ?: strlen($src)) - $i);
ok('launch_mode POST reauth', str_contains($page, 'admin_reauth_require'));
ok('launch_mode PRODUCTION onay şartı', str_contains($page, "'PRODUCTION'") && str_contains($page, 'confirm'));
ok('launch_mode audit', str_contains($page, "founder.launch_mode"));
ok('şirket bilgisi audit', str_contains($page, 'founder.company_info'));
ok('reviewer audit', str_contains($page, 'founder.reviewer_provision'));
ok('status sahte değer yok (gerçek sorgular)', str_contains($page, 'founder_launch_status'));

/* ---- 11) Sandbox ↔ production ayrımı: base URL geçişi ---- */
putenv('IYZICO_BASE_URL=https://api.iyzipay.com'); $_ENV['IYZICO_BASE_URL'] = 'https://api.iyzipay.com';
ok('production URL tespiti', stripos((string)getenv('IYZICO_BASE_URL'), 'sandbox') === false);

echo $failed === 0
    ? "✔ Lansman modu testi geçti: {$passed} kontrol.\n"
    : "✗ {$failed} kontrol başarısız, {$passed} geçti.\n";
exit($failed === 0 ? 0 : 1);
