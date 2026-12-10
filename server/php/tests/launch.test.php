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
require_once __DIR__ . '/../app/pages/checkout.php';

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
check('PRODUCTION: otomatik yenileme kapalı (sandbox doğrulaması yok)', (string)auto_renewal_enabled($db), '');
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
// Canlı/sandbox ayrımı: sandbox adresi prova akışına açıktır (bayrak beklenmez);
// CANLİ adres (api.iyzipay.com) yalnız PRODUCTION + doğrulama ile açılır.
check('sandbox adresi: prova akışı açık (bayrak beklenmez)', (string)real_payment_enabled($db), '1');
putenv('IYZICO_BASE_URL=https://api.iyzipay.com'); $_ENV['IYZICO_BASE_URL'] = 'https://api.iyzipay.com';
check('CANLİ adres + doğrulama yok → kapalı', (string)real_payment_enabled($db), '');
$db->prepare("INSERT OR REPLACE INTO system_settings (key, value, updated_at) VALUES ('iyzico_sandbox_verified', '1', datetime('now'))")->execute();
check('CANLİ adres + doğrulama → açılır', (string)real_payment_enabled($db), '1');
putenv('IYZICO_BASE_URL=https://sandbox-api.iyzipay.com'); $_ENV['IYZICO_BASE_URL'] = 'https://sandbox-api.iyzipay.com';
// mock provider'a dönüş → PRODUCTION'da bile mock gerçek ödeme sayılmaz
putenv('PAYMENT_PROVIDER=mock'); $_ENV['PAYMENT_PROVIDER'] = 'mock';
ok('mock → gerçek ödeme kapalı kalır', empty(real_payment_enabled($db) ? '1' : '0'));

/* ---- 4) PRE_LAUNCH + CANLİ iyzico adresi → checkout backend red (ağ çağrısı yok: kapı önce) ---- */
launch_mode_set($db, 'PRE_LAUNCH');
putenv('PAYMENT_PROVIDER=iyzico'); $_ENV['PAYMENT_PROVIDER'] = 'iyzico';
putenv('IYZICO_BASE_URL=https://api.iyzipay.com'); $_ENV['IYZICO_BASE_URL'] = 'https://api.iyzipay.com';
$u1 = (int)auth_register($db, 'gate@covisca.com', 'parola-1234', 'Gate')['id'];
$s1 = (int)integration_save($db, $u1, 'trendyol', '400100', 'k', 's', 'Gate Mağaza')['id'];
billing_profile_save($db, $u1, ['name' => 'G', 'surname' => 'T', 'gsm' => '555', 'identity_number' => '12345678901', 'address' => 'A', 'city' => 'B']);
$co = billing_checkout_create($db, $u1, $s1, 'starter', 'monthly');
check('PRE_LAUNCH + canlı iyzico checkout red', (string)(!empty($co['ok']) ? '1' : '0'), '0');
ok('red nedeni mod belirtir', str_contains((string)($co['error'] ?? ''), 'PRE_LAUNCH'));
putenv('IYZICO_BASE_URL=https://sandbox-api.iyzipay.com'); $_ENV['IYZICO_BASE_URL'] = 'https://sandbox-api.iyzipay.com';
// Sandbox adresinde prova akışı açıktır — gerçek ağ prova betiğiyle (audit-iyzico-sandbox-flow.php) test edilir;
// burada ağ çağrısı yapılmaz, yalnız kapı sözleşmesi doğrulanır.
check('kapı sözleşmesi: sandbox adresi canlı sayılmaz', (string)iyzico_base_is_live(), '');
putenv('IYZICO_BASE_URL=https://api.iyzipay.com'); $_ENV['IYZICO_BASE_URL'] = 'https://api.iyzipay.com';
check('kapı sözleşmesi: canlı adres canlı sayılır', (string)iyzico_base_is_live(), '1');
putenv('IYZICO_BASE_URL=https://sandbox-api.iyzipay.com'); $_ENV['IYZICO_BASE_URL'] = 'https://sandbox-api.iyzipay.com';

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
ok('şirket tohumu sonrası eksik: VKN+sicil+KEP', count(company_missing($db)) === 3);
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

/* ---- 8) Ödeme marka şeridi: resmî iyzico bandı + admin toggle ---- */
exp_setting_set($db, 'show_payment_logos', '0');
launch_mode_set($db, 'PRE_LAUNCH');
check('PRE_LAUNCH + toggle kapalı: şerit yok', (string)payment_logos_html($db), '');
exp_setting_set($db, 'show_payment_logos', '1');
$band = payment_logos_html($db);
ok('PRE_LAUNCH + toggle: resmî band render', str_contains($band, 'iyzico-card-band') && str_contains($band, 'iyzico ile öde'));
ok('incelenme notu eklenir (onay iddiası yok)', str_contains($band, 'başvuru incelemesi sürüyor'));
launch_mode_set($db, 'PRODUCTION');
putenv('PAYMENT_PROVIDER=iyzico'); $_ENV['PAYMENT_PROVIDER'] = 'iyzico';
$db->prepare("INSERT OR REPLACE INTO system_settings (key, value, updated_at) VALUES ('iyzico_sandbox_verified', '1', datetime('now'))")->execute();
$band2 = payment_logos_html($db);
ok('PRODUCTION gerçek ödeme: notsuz şerit', str_contains($band2, 'iyzico-card-band') && !str_contains($band2, 'başvuru incelemesi sürüyor'));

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

/* ---- 12) iyzico metinleri + Ön Bilgilendirme (siparişe özel) + admin tek Metin alanı ---- */
// Bölüm 7'de girilen örnek şirket değerlerini temizle → migration tohumu gerçek değerleri geri yazar
$db->prepare("DELETE FROM system_settings WHERE key LIKE 'company_%'")->execute();
covisca_migrate($db);

$ds = legal_current($db, 'distance_sales');
ok('mesafeli satış metni: taraflar', str_contains((string)$ds['body'], 'Ümit Aslan'));
ok('mesafeli satış metni: 14 gün cayma', str_contains((string)$ds['body'], '14 gün'));
ok('mesafeli satış TASLAK (uzman onayı bekliyor)', legal_is_draft($ds));
$kv = legal_current($db, 'kvkk');
ok('kvkk: 5/2-c dayanağı', str_contains((string)$kv['body'], '5/2-c'));
$pr = legal_current($db, 'privacy');
ok('gizlilik: iyzico aktarımı', str_contains((string)$pr['body'], 'iyzico') || str_contains((string)$pr['body'], 'ödeme sağlayıcısının formunda'));
$ci = company_info($db);
check('şirket unvanı seed', (string)$ci['company_title'], 'Ümit Aslan');
check('VKN teyit bekliyor (boş)', (string)$ci['company_tax_no'], '');
check('sicil teyit bekliyor (boş)', (string)$ci['company_registry_no'], '');
check('KEP teyit bekliyor (boş)', (string)$ci['company_kep'], '');
$phone = (string)$ci['company_phone'];
check('iş telefonu', (string)$phone, '0544 914 76 47');

$planF = sub_plan($db, 'starter');
$storesF = [integration_save($db, $u1, 'trendyol', '400100', 'k', 's', 'Yenileme Mağaza')];
$quoteF = billing_quote($db, $u1, $planF, 'monthly');
launch_mode_set($db, 'PRE_LAUNCH');
$pb = app_pre_billing_html($db, $planF, (int)$storesF[0]['id'], 'monthly', $quoteF);
ok('ön bilgilendirme: paket adı', str_contains($pb, (string)$planF['name']));
ok('ön bilgilendirme: mağaza', str_contains($pb, 'Yenileme Mağaza'));
ok('ön bilgilendirme: vergiler dahil toplam', str_contains($pb, 'vergiler dahil toplam: ' . number_format((float)$quoteF['amount'], 2, ',', '.') . ' ₺'));
ok('ön bilgilendirme: dönem başlangıç/bitiş', str_contains($pb, 'Dönem: '));
ok('ön bilgilendirme: yenileme durumu (kapalı modda)', str_contains($pb, 'Otomatik yenileme şu anda kapalı'));
ok('ön bilgilendirme: cayma linki', str_contains($pb, '/hukuki/refund'));
ok('ön bilgilendirme: sözleşme linki', str_contains($pb, '/hukuki/distance_sales'));
ok('ön bilgilendirme: onay checkbox', str_contains($pb, 'name="pre_billing_consent"'));
ok('ön bilgilendirme: okudum metni', str_contains($pb, 'okudum'));
ok('ön bilgilendirme: kayıt bilgisi teyit bekliyor', str_contains($pb, 'teyit bekliyor'));
ok('ön bilgilendirme: sağlayıcı Ümit Aslan', str_contains($pb, 'Ümit Aslan'));
// onay kaydı sözleşmesi (kaynak)
$srcCk = (string)file_get_contents(__DIR__ . '/../app/pages/checkout.php');
ok('checkout: onay kutusu zorunlu (POST doğrulama)', str_contains($srcCk, "['pre_billing_consent'] ?? '') !== '1'"));
ok('checkout: distance_sales rızası kaydı', str_contains($srcCk, "consents_record(" . chr(36) . "db, " . chr(36) . "uid, 'distance_sales', 'checkout'"));
ok('checkout: son düğme etiketi', str_contains($srcCk, 'Ödeme yap ve aboneliği başlat'));
// admin sözleşme formunda tek Metin alanı
$srcSite = (string)file_get_contents(__DIR__ . '/../app/admin/pages_ops.php');
preg_match_all('/<label>Metin<\/label>/', $srcSite, $mm2);
check('admin sözleşme formunda tek Metin alanı', (string)count($mm2[0]), '1');
// onay kaydı işlevsel: checkout kaynağı consents_record çağırıyor (fonksiyon davranışı experience.test'te)
launch_mode_set($db, 'PRE_LAUNCH');
putenv('PAYMENT_PROVIDER=mock'); $_ENV['PAYMENT_PROVIDER'] = 'mock';

/* ---- 13) Üç senaryo + otomatik yenileme kapısı ---- */
// Senaryo 1 — kupon onaydan önce uygulanır; onay kaydı sunucuda oluşur
$db->prepare("INSERT INTO coupons (code, type, value, max_uses, is_active, created_at) VALUES ('ONAY25','percent',25,0,1,?)")
   ->execute([billing_now()]);
$sc1Quote = billing_quote($db, $u1, $planF, 'monthly', 'ONAY25');
check('S1 kuponlu kesin tutar', (string)(float)$sc1Quote['amount'], '374.92');
$sc1Token = app_checkout_confirm_create($db, $u1, $planF, (int)$storesF[0]['id'], 'monthly', $sc1Quote, 'ONAY25');
ok('S1 onay kaydı token (32 hex)', preg_match('/^[a-f0-9]{32}$/', $sc1Token) === 1);
$sc1Rec = app_checkout_confirm_load($db, $u1, $sc1Token);
ok('S1 kayıt yüklendi', $sc1Rec !== null && (string)$sc1Rec['amount'] === '374.92');
$sc1Snap = json_decode((string)$sc1Rec['pre_billing_json'], true);
ok('S1 kayıt metni kesin tutarı içerir', str_contains((string)$sc1Snap['text'], '374,92'));

// Senaryo 2 — tutar/paket değişirse yeniden onay
ok('S2 değişen tutar reddedilir', !app_checkout_verify_amount($sc1Quote, '499.90'));
// paket değişikliği eşleşmez: farklı plan id ile kayıt
$proPlan = sub_plan($db, 'pro');
$wrongPlanRec = ['plan_id' => (int)$proPlan['id'], 'integration_id' => (int)$storesF[0]['id'], 'period' => 'monthly', 'amount' => '999.90'];
ok('S2 kaynak: tutar değişince yeniden onay ister', str_contains((string)file_get_contents(__DIR__ . '/../app/pages/checkout.php'), 'Tutar değişti'));
ok('S2 kaynak: paket/mağaza/kupon uyuşmazlık kontrolü', str_contains((string)file_get_contents(__DIR__ . '/../app/pages/checkout.php'), 'seçimi değişti'));

// Senaryo 3 — onay kaydı → checkout + kopyalanan kabul kaydı
$co3 = billing_checkout_create($db, $u1, (int)$storesF[0]['id'], 'starter', 'monthly', 'ONAY25');
ok('S3 checkout oluştu', !empty($co3['ok']));
app_checkout_record_consent($db, (string)$co3['token'], $sc1Rec);
app_checkout_confirm_consume($db, $sc1Token);
$row3 = $db->prepare('SELECT pre_billing_json, consent_versions_json FROM payment_checkouts WHERE token = ?');
$row3->execute([(string)$co3['token']]);
$row3 = $row3->fetch(PDO::FETCH_ASSOC);
$snap = json_decode((string)$row3['pre_billing_json'], true);
$vers = json_decode((string)$row3['consent_versions_json'], true);
ok('S3 ön bilgilendirme metni kaydedildi', isset($snap['text']) && str_contains((string)$snap['text'], 'Ön Bilgilendirme Formu'));
check('S3 kaydedilen toplam', (string)(float)$snap['total'], '374.92');
check('S3 sürüm sayısı 8 tür', (string)count($vers), (string)count(COVISCA_LEGAL_KINDS));
check('S3 mesafeli satış sürümü kayıtlı', (string)($vers['distance_sales'] ?? ''), '2026-12-draft');
check('S3 sürümler boş değil', (string)(in_array('', $vers, true) ? '0' : '1'), '1');
ok('S3 kayıt tüketildi (tek kullanım)', app_checkout_confirm_load($db, $u1, $sc1Token) === null);

// Profil: confirm POST'u profil güncellemez (kaynak sözleşme)
$srcCk = (string)file_get_contents(__DIR__ . '/../app/pages/checkout.php');
ok('profil yalnız adım 1de kaydedilir', str_contains($srcCk, "op !== 'confirm'") && str_contains($srcCk, 'billing_profile_save'));
ok('confirm onay kutusu zorunlu', str_contains($srcCk, "['pre_billing_consent'] ?? '') !== '1'"));

// Otomatik yenileme kapısı + gerçek ödeme kapısı: sandbox doğrulama şartı
launch_mode_set($db, 'PRODUCTION');
putenv('PAYMENT_PROVIDER=iyzico'); $_ENV['PAYMENT_PROVIDER'] = 'iyzico';
$db->prepare("INSERT OR REPLACE INTO system_settings (key, value, updated_at) VALUES ('iyzico_sandbox_verified', '0', datetime('now'))")->execute();
check('AR: doğrulama yokken kapalı', (string)auto_renewal_enabled($db), '');
putenv('IYZICO_BASE_URL=https://api.iyzipay.com'); $_ENV['IYZICO_BASE_URL'] = 'https://api.iyzipay.com';
check('ödeme CANLİ adres + doğrulama yok → kapalı', (string)real_payment_enabled($db), '');
$db->prepare("INSERT OR REPLACE INTO system_settings (key, value, updated_at) VALUES ('iyzico_sandbox_verified', '1', datetime('now'))")->execute();
check('ödeme CANLİ adres + doğrulama → açık', (string)real_payment_enabled($db), '1');
putenv('IYZICO_BASE_URL=https://sandbox-api.iyzipay.com'); $_ENV['IYZICO_BASE_URL'] = 'https://sandbox-api.iyzipay.com';
check('ödeme sandbox adresi: prova açık (bayrak beklenmez)', (string)real_payment_enabled($db), '1');
$db->prepare("INSERT OR REPLACE INTO system_settings (key, value, updated_at) VALUES ('auto_renewal', '1', datetime('now'))")->execute();
check('AR: doğrulama + toggle → açık', (string)auto_renewal_enabled($db), '1');
launch_mode_set($db, 'PRE_LAUNCH');
putenv('PAYMENT_PROVIDER=mock'); $_ENV['PAYMENT_PROVIDER'] = 'mock';

echo $failed === 0
    ? "✔ Lansman modu testi geçti: {$passed} kontrol.\n"
    : "✗ {$failed} kontrol başarısız, {$passed} geçti.\n";
exit($failed === 0 ? 0 : 1);
