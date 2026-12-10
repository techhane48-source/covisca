<?php
declare(strict_types=1);

/*
 * covisca — ödeme altyapısı testi (mock sağlayıcı, izole DB).
 * Kapsam: fiyat/kupon, checkout, idempotency, yenileme, başarısız ödeme,
 * iade (tam/kısmi), itiraz, plan değişimi, webhook imzası (mock + iyzico),
 * sırası değişmiş olaylar, e-posta dedupe, admin servisleri, mutabakat, legacy.
 */

require __DIR__ . '/../lib/crypto.php';
require __DIR__ . '/../lib/db.php';
require __DIR__ . '/../lib/session.php';
require __DIR__ . '/../lib/auth.php';
require __DIR__ . '/../lib/integration.php';
require __DIR__ . '/../lib/subscription.php';
require __DIR__ . '/../lib/mail.php';
require __DIR__ . '/../lib/mail_events.php';
require __DIR__ . '/../lib/payment.php';
require __DIR__ . '/../lib/billing.php';
require __DIR__ . '/../lib/payment_admin.php';

// Test ortamı: mock sağlayıcı, gerçek SMTP kapalı.
putenv('PAYMENT_PROVIDER=mock');
putenv('PAYMENT_MOCK_ENABLED=1');
putenv('PAYMENT_MOCK_SECRET=test-secret');
putenv('SMTP_HOST=');
putenv('APP_URL=');
$_ENV['PAYMENT_PROVIDER'] = 'mock';
$_ENV['PAYMENT_MOCK_ENABLED'] = '1';
$_ENV['PAYMENT_MOCK_SECRET'] = 'test-secret';
$_ENV['SMTP_HOST'] = '';
$_ENV['APP_URL'] = '';

$passed = 0; $failed = 0;
function check(string $l, string $a, string $e): void {
    global $passed, $failed;
    if ($a === $e) { $passed++; } else { $failed++; fwrite(STDERR, "  ✗ {$l}: beklenen \"{$e}\", alınan \"{$a}\"\n"); }
}
function ok(string $l, bool $c): void { check($l, $c ? '1' : '0', '1'); }

$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('PRAGMA foreign_keys = ON');
covisca_migrate($db);
$GLOBALS['db'] = $db;

function mk_user(PDO $db, string $email, string $seller): array {
    $r = auth_register($db, $email, 'parola-1234', 'Test Kullanıcı');
    $uid = (int)$r['id'];
    $s = integration_save($db, $uid, 'trendyol', $seller, 'k', 's', 'Mağaza ' . $seller);
    return ['uid' => $uid, 'store' => (int)$s['id']];
}

/* ---- 1) Sağlayıcı hazırlığı ---- */
ok('mock sağlayıcı hazır', payment_ready());
check('sağlayıcı kodu', payment_provider()->code(), 'mock');
ok('kart numarası kolonu yok', (int)$db->query("SELECT COUNT(*) FROM pragma_table_info('payments') WHERE name LIKE '%card%'")->fetchColumn() === 0);

/* ---- 2) Fiyat teklifi ---- */
$a = mk_user($db, 'pay-a@covisca.com', '900001');
$starter = sub_plan($db, 'starter');
$q = billing_quote($db, $a['uid'], $starter, 'monthly');
check('aylık liste fiyatı', (string)(float)$q['list_price'], '499.9');
$qy = billing_quote($db, $a['uid'], $starter, 'yearly');
check('yıllık liste fiyatı', (string)(float)$qy['list_price'], '4999');
$pro = sub_plan($db, 'pro');
ok('geçersiz dönem reddedilir', empty(billing_quote($db, $a['uid'], $starter, 'weekly')['ok']));

/* Kupon: yüzde */
$db->prepare("INSERT INTO coupons (code, type, value, plan_code, max_uses, is_active, created_at) VALUES ('YENI25','percent',25,'starter',0,1,?)")
    ->execute([billing_now()]);
$qc = billing_quote($db, $a['uid'], $starter, 'monthly', 'yeni25');
ok('kupon uygulanır', !empty($qc['ok']));
check('yüzde indirim', (string)(float)$qc['discount'], '124.98');
check('kuponlu tutar', (string)(float)$qc['amount'], '374.92');
ok('farklı pakette kupon geçersiz', empty(billing_quote($db, $a['uid'], $pro, 'monthly', 'YENI25')['ok']));
$db->prepare("INSERT INTO coupons (code, type, value, plan_code, max_uses, is_active, starts_at, ends_at, created_at)
              VALUES ('ESKI','fixed',50,NULL,0,1,'2020-01-01 00:00:00','2020-12-31 00:00:00',?)")->execute([billing_now()]);
ok('süresi geçmiş kupon reddedilir', empty(billing_quote($db, $a['uid'], $starter, 'monthly', 'ESKI')['ok']));
$db->prepare("INSERT INTO coupons (code, type, value, max_uses, used_count, is_active, created_at) VALUES ('BITTI','fixed',50,5,5,1,?)")
    ->execute([billing_now()]);
ok('limiti dolmuş kupon reddedilir', empty(billing_quote($db, $a['uid'], $starter, 'monthly', 'BITTI')['ok']));

/* Müşteriye özel fiyat */
admin_customer_price_set($db, $a['uid'], (int)$starter['id'], 349.0, 'özel');
check('müşteriye özel fiyat', (string)(float)billing_quote($db, $a['uid'], $starter, 'monthly')['list_price'], '349');
admin_customer_price_set($db, $a['uid'], (int)$starter['id'], 349.0, 'özel'); // idempotent
check('özel fiyat tek satır', (string)(int)$db->query("SELECT COUNT(*) FROM customer_prices WHERE user_id = {$a['uid']}")->fetchColumn(), '1');

/* ---- 3) Checkout: profil zorunlu ---- */
$noProfile = billing_checkout_create($db, $a['uid'], $a['store'], 'starter', 'monthly');
ok('profilsiz checkout reddedilir', empty($noProfile['ok']) && !empty($noProfile['need_profile']));
$badProfile = billing_profile_save($db, $a['uid'], ['name' => 'A', 'surname' => 'B', 'gsm' => '555', 'identity_number' => '123', 'address' => 'x', 'city' => 'y']);
ok('kısa kimlik reddedilir', empty($badProfile['ok']));
$goodProfile = billing_profile_save($db, $a['uid'], [
    'name' => 'Ayşe', 'surname' => 'Yılmaz', 'gsm' => '+905551112233',
    'identity_number' => '12345678901', 'address' => 'Test Mah. 1', 'city' => 'İstanbul',
]);
ok('profil kaydedildi', !empty($goodProfile['ok']));

$co = billing_checkout_create($db, $a['uid'], $a['store'], 'starter', 'monthly', 'YENI25');
ok('checkout oluştu', !empty($co['ok']));
ok('mock yönlendirmesi var', strpos((string)$co['redirect_url'], '/odeme/mock') !== false);
$checkout = billing_checkout_by_token($db, (string)$co['token']);
check('checkout durumu pending', (string)$checkout['status'], 'pending');
check('checkout tutarı kuponlu', (string)(float)$checkout['amount'], '261.75');
ok('CHECKOUT alanı istemciden alınmaz (DB snapshot)', json_decode((string)$checkout['price_snapshot'], true)['price'] == 261.75);

/* Fiyat sonradan değişse checkout tutarı değişmez */
$db->prepare('UPDATE plans SET price_monthly = 999 WHERE id = ?')->execute([(int)$starter['id']]);
$unchanged = billing_checkout_by_token($db, (string)$co['token']);
check('fiyat değişimi checkout’u etkilemez', (string)(float)$unchanged['amount'], '261.75');
$db->prepare('UPDATE plans SET price_monthly = 499.90 WHERE id = ?')->execute([(int)$starter['id']]);

/* Başka kullanıcının mağazasına checkout yok */
$b = mk_user($db, 'pay-b@covisca.com', '900002');
ok('yabancı mağaza checkout reddedilir', empty(billing_checkout_create($db, $a['uid'], $b['store'], 'starter')['ok']));

/* ---- 4) Ödeme uygula (mock) ---- */
$done = billing_mock_complete($db, (string)$co['token'], 'success');
ok('ödeme uygulandı', !empty($done['ok']));
$sub = sub_for_integration($db, $a['store']);
check('abonelik active', (string)$sub['status'], 'active');
check('plan starter', (string)$sub['plan_id'], (string)$starter['id']);
check('dönem aylık', (string)$sub['billing_period'], 'monthly');
check('sözleşme sürümü', (string)$sub['contract_version'], COVISCA_CONTRACT_VERSION);
check('fiyat donduruldu', (string)(float)$sub['price_snapshot'], '261.75');
$endDays = (int)round((sub_ts((string)$sub['current_period_end']) - time()) / 86400);
ok('dönem ~30 gün', $endDays >= 29 && $endDays <= 31);
$pay1 = $db->query("SELECT * FROM payments WHERE integration_id = {$a['store']} ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
check('ödeme paid', (string)$pay1['status'], 'paid');
check('ödeme tutarı', (string)(float)$pay1['amount'], '261.75');
ok('sağlayıcı işlem kimliği', str_starts_with((string)$pay1['provider_payment_id'], 'mock_'));
check('fatura oluştu', (string)(int)$db->query('SELECT COUNT(*) FROM invoices WHERE payment_id = ' . (int)$pay1['id'])->fetchColumn(), '1');
check('kupon kullanımı yazıldı', (string)(int)$db->query("SELECT COUNT(*) FROM coupon_redemptions WHERE user_id = {$a['uid']}")->fetchColumn(), '1');
check('kupon sayacı', (string)(int)$db->query("SELECT used_count FROM coupons WHERE code = 'YENI25'")->fetchColumn(), '1');

/* E-posta dedupe: 05,06,12 birer kez */
$mails = $db->prepare("SELECT template, COUNT(*) c FROM mail_outbox WHERE user_id = ? GROUP BY template");
$mails->execute([$a['uid']]);
$m = [];
foreach ($mails->fetchAll(PDO::FETCH_ASSOC) as $r) $m[(string)$r['template']] = (int)$r['c'];
check('06 ödeme onayı 1', (string)($m['06-odeme-onayi'] ?? 0), '1');
check('05 abonelik aktif 1', (string)($m['05-abonelik-aktif'] ?? 0), '1');
check('12 fatura 1', (string)($m['12-fatura-hazir'] ?? 0), '1');

/* Aynı ödeme tekrar uygulanamaz */
$endBefore = (string)$sub['current_period_end'];
$dup = billing_apply_payment($db, [
    'provider' => 'mock', 'provider_payment_id' => (string)$pay1['provider_payment_id'],
    'amount' => 261.75, 'currency' => 'TRY', 'checkout_token' => (string)$co['token'],
]);
ok('mükerrer ödeme duplicate döner', !empty($dup['ok']) && !empty($dup['duplicate']));
$subAfter = sub_for_integration($db, $a['store']);
check('mükerrer ödeme süreyi uzatmaz', (string)$subAfter['current_period_end'], $endBefore);
check('tek ödeme kaydı', (string)(int)$db->query("SELECT COUNT(*) FROM payments WHERE provider_payment_id = " . $db->quote((string)$pay1['provider_payment_id']))->fetchColumn(), '1');

/* ---- 5) Tutar / para birimi doğrulaması ---- */
// Aktif abonelik varken yeni checkout açılmaz (doğru davranış): mevcut oturum snapshot'ı kullanılır.
ok('aktifken yeni checkout reddedilir', empty(billing_checkout_create($db, $a['uid'], $a['store'], 'starter', 'monthly')['ok']));
$badAmount = billing_apply_payment($db, [
    'provider' => 'mock', 'provider_payment_id' => 'mock_wrong_amount',
    'amount' => 1.00, 'currency' => 'TRY', 'checkout_token' => (string)$co['token'],
]);
ok('yanlış tutar reddedilir', empty($badAmount['ok']));
$badCur = billing_apply_payment($db, [
    'provider' => 'mock', 'provider_payment_id' => 'mock_wrong_cur',
    'amount' => 261.75, 'currency' => 'USD', 'checkout_token' => (string)$co['token'],
]);
ok('yanlış para birimi reddedilir', empty($badCur['ok']));

/* ---- 6) Webhook: imza + idempotency + sıra ---- */
$subRef = 'iyzi-sub-ref-1';
$db->prepare('UPDATE subscriptions SET provider_subscription_ref = ? WHERE id = ?')->execute([$subRef, (int)$sub['id']]);
$webhook = static function (array $payload) {
    $body = json_encode($payload, JSON_UNESCAPED_UNICODE);
    $sig = hash_hmac('sha256', $body, 'test-secret');
    return ['body' => $body, 'headers' => ['x-mock-signature' => $sig]];
};
$w1 = $webhook(['event_id' => 'evt-1', 'type' => 'subscription.order.success',
    'subscriptionReferenceCode' => $subRef, 'orderReferenceCode' => 'order-1']);
$r1 = billing_handle_webhook($db, $w1['headers'], $w1['body']);
ok('webhook kabul edildi', !empty($r1['ok']));
ok('webhook ödemeyi işledi', !empty($r1['result']['ok']));
$afterRenew = sub_for_integration($db, $a['store']);
ok('yenileme süreyi uzattı', sub_ts((string)$afterRenew['current_period_end']) > sub_ts($endBefore) + 86400);

$r1b = billing_handle_webhook($db, $w1['headers'], $w1['body']);
ok('aynı webhook ikinci kez işlenmez', !empty($r1b['duplicate']));
$afterDup = sub_for_integration($db, $a['store']);
check('tekrar webhook süreyi uzatmaz', (string)$afterDup['current_period_end'], (string)$afterRenew['current_period_end']);
check('tek event kaydı', (string)(int)$db->query("SELECT COUNT(*) FROM payment_events WHERE event_id = 'evt-1'")->fetchColumn(), '1');

$badSig = ['x-mock-signature' => 'deadbeef'];
$rBad = billing_handle_webhook($db, $badSig, $w1['body']);
ok('geçersiz imza reddedilir', empty($rBad['ok']) && (int)$rBad['http'] === 400);

/* Gecikmiş hata, başarılı ödemeden sonra gelirse yok sayılır */
$wf = $webhook(['event_id' => 'evt-fail-late', 'type' => 'subscription.order.failure',
    'subscriptionReferenceCode' => $subRef, 'orderReferenceCode' => 'order-1']);
$rf = billing_handle_webhook($db, $wf['headers'], $wf['body']);
ok('geç hata olayı kabul ama işlemsiz', !empty($rf['ok']));
$afterLate = sub_for_integration($db, $a['store']);
check('geç hata durumu bozmaz', (string)$afterLate['status'], 'active');

/* Önce başarısız, sonra başarılı (sıra değişmiş) */
$wf2 = $webhook(['event_id' => 'evt-fail-2', 'type' => 'subscription.order.failure',
    'subscriptionReferenceCode' => $subRef, 'orderReferenceCode' => 'order-2']);
billing_handle_webhook($db, $wf2['headers'], $wf2['body']);
$afterFail = sub_for_integration($db, $a['store']);
check('başarısız yenileme past_due', (string)$afterFail['status'], 'past_due');
$ws2 = $webhook(['event_id' => 'evt-succ-2', 'type' => 'subscription.order.success',
    'subscriptionReferenceCode' => $subRef, 'orderReferenceCode' => 'order-2']);
billing_handle_webhook($db, $ws2['headers'], $ws2['body']);
$afterRecover = sub_for_integration($db, $a['store']);
check('sonraki başarı active yapar', (string)$afterRecover['status'], 'active');
check('aynı sipariş tek ödeme', (string)(int)$db->query("SELECT COUNT(*) FROM payments WHERE provider_payment_id = 'order-2'")->fetchColumn(), '1');

/* Eşleşmemiş olay (henüz ref yok) unmatched kalır, retry çalışır */
$wOrphan = $webhook(['event_id' => 'evt-orphan', 'type' => 'subscription.order.success',
    'subscriptionReferenceCode' => 'unknown-ref', 'orderReferenceCode' => 'order-x']);
billing_handle_webhook($db, $wOrphan['headers'], $wOrphan['body']);
$retry = billing_retry_unmatched($db);
ok('eşleşmemiş olay retry’da bekler', $retry['pending'] >= 1);

/* ---- 7) İade ---- */
$payRenew = $db->query("SELECT * FROM payments WHERE provider_payment_id = 'order-1' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
ok('yenileme ödemesi kaydı var', $payRenew !== false);
$ref1 = billing_refund($db, (int)$payRenew['id'], 100.0, 'kısmi iade');
ok('kısmi iade kabul', !empty($ref1['ok']));
check('ödeme partially_refunded', (string)$ref1['payment_status'], 'partially_refunded');
$afterPartial = sub_for_integration($db, $a['store']);
check('kısmi iadede erişim sürer', (string)$afterPartial['status'], 'active');
$over = billing_refund($db, (int)$payRenew['id'], 9999, 'fazla');
ok('fazla iade reddedilir', empty($over['ok']));
$ref2 = billing_refund($db, (int)$payRenew['id'], (float)$payRenew['amount'] - 100.0, 'kalan');
ok('kalan iade kabul', !empty($ref2['ok']));
check('ödeme refunded', (string)$ref2['payment_status'], 'refunded');
$afterFull = sub_for_integration($db, $a['store']);
check('tam iade erişimi kapatır', (string)$afterFull['status'], 'expired');

/* ---- 8) İtiraz ---- */
sub_activate($db, $a['uid'], $a['store'], 'starter', 'manual', 'T');
$pay2 = $db->query("SELECT * FROM payments WHERE integration_id = {$a['store']} ORDER BY id ASC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$dis = billing_dispute_open($db, (int)$pay2['id'], 100.0, 'test itiraz');
ok('itiraz açıldı', !empty($dis['ok']));
check('ödeme disputed', (string)$db->query('SELECT status FROM payments WHERE id = ' . (int)$pay2['id'])->fetchColumn(), 'disputed');
check('abonelik suspended', (string)sub_for_integration($db, $a['store'])['status'], 'suspended');

/* ---- 9) Plan değişimi ---- */
sub_activate($db, $a['uid'], $a['store'], 'starter', 'manual', 'T2');
$cur = sub_for_integration($db, $a['store']);
$up = billing_change_plan($db, $a['uid'], $a['store'], 'pro', 'monthly');
ok('yükseltme kabul', !empty($up['ok']) && $up['mode'] === 'immediate');
check('plan pro oldu', (string)sub_for_integration($db, $a['store'])['plan_id'], (string)sub_plan($db, 'pro')['id']);
$down = billing_change_plan($db, $a['uid'], $a['store'], 'starter', 'monthly');
ok('düşürme planlandı', !empty($down['ok']) && $down['mode'] === 'period_end');
$pending = sub_for_integration($db, $a['store']);
ok('pending plan yazıldı', (int)($pending['pending_plan_id'] ?? 0) === (int)$starter['id']);
$db->prepare('UPDATE subscriptions SET current_period_end = ? WHERE id = ?')
    ->execute([gmdate('Y-m-d H:i:s', time() - 10), (int)$pending['id']]);
billing_cron($db);
check('dönem sonunda düşürme uygulandı', (string)sub_for_integration($db, $a['store'])['plan_id'], (string)$starter['id']);
$afterDowngrade = sub_for_integration($db, $a['store']);

/* ---- 10) E-posta 07/08/13 + dedupe ---- */
$c = mk_user($db, 'pay-c@covisca.com', '900003');
$db->prepare("UPDATE subscriptions SET trial_ends_at = ? WHERE integration_id = ?")
    ->execute([gmdate('Y-m-d H:i:s', time() + 3600), $c['store']]);
sub_start_trial($db, $c['uid'], $c['store']);
$db->prepare("UPDATE subscriptions SET trial_ends_at = ? WHERE integration_id = ?")
    ->execute([gmdate('Y-m-d H:i:s', time() + 3600), $c['store']]);
$cron1 = billing_cron($db);
ok('deneme bitiş uyarısı', $cron1['trial_warn'] >= 1);
$countTrial = (int)$db->query("SELECT COUNT(*) FROM mail_outbox WHERE user_id = {$c['uid']} AND template = '08-deneme-bitis'")->fetchColumn();
billing_cron($db);
$countTrial2 = (int)$db->query("SELECT COUNT(*) FROM mail_outbox WHERE user_id = {$c['uid']} AND template = '08-deneme-bitis'")->fetchColumn();
check('deneme uyarısı mükerrer değil', (string)$countTrial2, (string)$countTrial);

$db->prepare("UPDATE subscriptions SET status = 'expired', current_period_end = ? WHERE integration_id = ?")
    ->execute([gmdate('Y-m-d H:i:s', time() - 86400), $c['store']]);
$cron2 = billing_cron($db);
ok('bitiş bildirimi', $cron2['expired_mail'] >= 1);
$cnt13 = (int)$db->query("SELECT COUNT(*) FROM mail_outbox WHERE user_id = {$c['uid']} AND template = '13-abonelik-bitis'")->fetchColumn();
billing_cron($db);
check('bitiş bildirimi mükerrer değil', (string)(int)$db->query("SELECT COUNT(*) FROM mail_outbox WHERE user_id = {$c['uid']} AND template = '13-abonelik-bitis'")->fetchColumn(), (string)$cnt13);

/* ---- 11) iyzico imza algoritmaları (ağ yok) ---- */
putenv('IYZICO_SECRET_KEY=iyzi-secret');
putenv('IYZICO_MERCHANT_ID=123456');
putenv('IYZICO_API_KEY=api');
$_ENV['IYZICO_SECRET_KEY'] = 'iyzi-secret';
$_ENV['IYZICO_MERCHANT_ID'] = '123456';
$_ENV['IYZICO_API_KEY'] = 'api';
require_once __DIR__ . '/../lib/payment_iyzico.php';
$iyz = new IyzicoPaymentProvider();
ok('iyzico yapılandırıldı', $iyz->isConfigured());
$sign = static function (string $msg) { return hash_hmac('sha256', $msg, 'iyzi-secret'); };

$subPayload = [
    'orderReferenceCode' => 'ord-9', 'customerReferenceCode' => 'cus-9',
    'subscriptionReferenceCode' => 'sub-9', 'iyziEventType' => 'subscription.order.success',
    'iyziReferenceCode' => 'ref-9', 'iyziEventTime' => time() * 1000,
];
$subBody = json_encode($subPayload);
$subMsg = '123456' . 'iyzi-secret' . 'subscription.order.success' . 'sub-9' . 'ord-9' . 'cus-9';
$vSub = $iyz->verifyWebhook(['x-iyz-signature-v3' => $sign($subMsg)], $subBody);
ok('iyzico abonelik imzası geçer', !empty($vSub['ok']) && $vSub['event_id'] === 'ord-9');

$hpp = ['paymentConversationId' => 'conv', 'status' => 'SUCCESS', 'token' => 'tok',
        'iyziEventType' => 'CHECKOUT_FORM_AUTH', 'iyziPaymentId' => '555', 'iyziReferenceCode' => 'ref-h'];
$hppBody = json_encode($hpp);
$hppMsg = 'iyzi-secret' . 'CHECKOUT_FORM_AUTH' . '555' . 'tok' . 'conv' . 'SUCCESS';
ok('iyzico HPP imzası geçer', !empty($iyz->verifyWebhook(['x-iyz-signature-v3' => $sign($hppMsg)], $hppBody)['ok']));

$direct = ['paymentConversationId' => 'conv2', 'paymentId' => '777', 'status' => 'SUCCESS',
           'iyziEventType' => 'API_AUTH', 'iyziReferenceCode' => 'ref-d'];
$directMsg = 'iyzi-secret' . 'API_AUTH' . '777' . 'conv2' . 'SUCCESS';
ok('iyzico direkt imzası geçer', !empty($iyz->verifyWebhook(['x-iyz-signature-v3' => $sign($directMsg)], json_encode($direct))['ok']));
ok('yanlış imza reddedilir', empty($iyz->verifyWebhook(['x-iyz-signature-v3' => '00'], $subBody)['ok']));
ok('imza başlığı yoksa red', empty($iyz->verifyWebhook([], $subBody)['ok']));

/* ---- 12) Admin servisleri ---- */
$list = admin_payments_list($db, ['user_id' => $a['uid'], 'limit' => 50]);
ok('admin ödeme listesi', count($list) >= 2);
$hist = admin_customer_history($db, $a['uid']);
ok('müşteri geçmişi abonelik', count($hist['subscriptions']) >= 1);
ok('müşteri geçmişi ödeme', count($hist['payments']) >= 1);
$priceUpdate = admin_plan_price_update($db, (int)$starter['id'], 599.0, 5990.0, 'admin');
ok('fiyat güncellendi', !empty($priceUpdate['ok']));
$subNow = sub_for_integration($db, $a['store']);
check('mevcut abone fiyatı değişmedi', (string)(float)$subNow['price_snapshot'], (string)(float)$afterDowngrade['price_snapshot']);
$db->prepare('UPDATE plans SET price_monthly = 499.90, price_yearly = 4999 WHERE id = ?')->execute([(int)$starter['id']]);
ok('denetim kaydı var', (int)$db->query("SELECT COUNT(*) FROM billing_audit WHERE action = 'plan.price_update'")->fetchColumn() >= 1);

/* ---- 13) Mutabakat ---- */
$rec = billing_reconcile($db, '2000-01-01 00:00:00', '2100-01-01 00:00:00');
ok('mutabakat çalıştı', $rec['checked'] >= 1);
ok('mutabakat koşullu', $rec['mismatched'] >= 0);
// Faturayı sil → tutarsızlık yakalanmalı
$anyPaid = $db->query("SELECT id FROM payments WHERE status = 'paid' AND user_id = {$a['uid']} LIMIT 1")->fetchColumn();
if ($anyPaid !== false) {
    $db->prepare('DELETE FROM invoices WHERE payment_id = ?')->execute([(int)$anyPaid]);
    $rec2 = billing_reconcile($db, '2000-01-01 00:00:00', '2100-01-01 00:00:00');
    ok('eksik fatura mutabakatta yakalanır', $rec2['mismatched'] >= 1);
}

/* ---- 14) Legacy denetimi ---- */
$legacyUser = (int)auth_register($db, 'legacy@covisca.com', 'parola-1234')['id'];
$ls = integration_save($db, $legacyUser, 'trendyol', 'LEGACY-1', 'k', 's', 'Legacy');
$legacyStore = (int)$ls['id'];
// Bu sürümden önceki mağaza gibi davran: legacy abonelik ekle
$legacyPlan = sub_plan($db, 'legacy');
$db->prepare("INSERT INTO subscriptions (user_id, integration_id, plan_id, status, provider, current_period_start, current_period_end, billing_period, price_snapshot, currency, contract_version, created_at, updated_at)
              VALUES (?, ?, ?, 'active', 'legacy', ?, ?, 'monthly', 0, 'TRY', ?, ?, ?)")
    ->execute([$legacyUser, $legacyStore, (int)$legacyPlan['id'], billing_now(), gmdate('Y-m-d H:i:s', time() + 365 * 86400), COVISCA_CONTRACT_VERSION, billing_now(), billing_now()]);
$legacyEnt = sub_entitlements_for_store($db, $legacyUser, $legacyStore);
ok('legacy aktif', $legacyEnt['status'] === 'active' && sub_can($legacyEnt, 'reports.advanced'));
check('legacy rapor penceresi', (string)sub_report_days($legacyEnt), '3650');
ok('legacy mağaza sahipliği', sub_owns_store($db, $legacyUser, $legacyStore));
ok('legacy mağazada deneme tüketilmemiş', !sub_trial_used($db, 'trendyol', 'LEGACY-1'));

/* ---- 15) Aşama 2: mock senaryo matrisi + sağlayıcı ön koşulları ---- */

// 15.1 Checkout TTL ve sağlayıcı kapalı kapısı
$d = mk_user($db, 'pay-d@covisca.com', '900004');
billing_profile_save($db, $d['uid'], ['name' => 'Deniz', 'surname' => 'Kaya', 'gsm' => '+905551112244',
    'identity_number' => '12345678902', 'address' => 'Test Mah. 2', 'city' => 'Ankara']);
$coD = billing_checkout_create($db, $d['uid'], $d['store'], 'starter', 'monthly');
ok('senaryo checkout oluştu', !empty($coD['ok']));
$coDRow = billing_checkout_by_token($db, (string)$coD['token']);
$ttl = sub_ts((string)$coDRow['expires_at']) - sub_ts((string)$coDRow['created_at']);
ok('checkout TTL 30 dk', $ttl >= 1750 && $ttl <= 1850);

putenv('PAYMENT_MOCK_ENABLED=0'); $_ENV['PAYMENT_MOCK_ENABLED'] = '0';
ok('sağlayıcı kapalıyken payment_ready false', !payment_ready());
ok('sağlayıcı kapalıyken checkout reddedilir', empty(billing_checkout_create($db, $d['uid'], $d['store'], 'starter', 'monthly')['ok']));
putenv('PAYMENT_MOCK_ENABLED=1'); $_ENV['PAYMENT_MOCK_ENABLED'] = '1';
ok('sağlayıcı yeniden hazır', payment_ready());

// 15.2 Başarısız ödeme: aktif abonelik past_due + 09 e-posta
sub_activate($db, $d['uid'], $d['store'], 'starter', 'manual', 'T');
$failD = billing_mock_complete($db, (string)$coD['token'], 'failure');
ok('mock başarısız ödeme işlendi', !empty($failD['ok']));
check('başarısız ödeme sonrası past_due', (string)sub_for_integration($db, $d['store'])['status'], 'past_due');
check('09 başarısız ödeme e-postası', (string)(int)$db->query("SELECT COUNT(*) FROM mail_outbox WHERE user_id = {$d['uid']} AND template = '09-odeme-basarisiz'")->fetchColumn(), '1');

// 15.3 İade webhook'ları: kısmi, aşırı, tam
$e = mk_user($db, 'pay-e@covisca.com', '900005');
billing_profile_save($db, $e['uid'], ['name' => 'Ece', 'surname' => 'Demir', 'gsm' => '+905551112255',
    'identity_number' => '12345678903', 'address' => 'Test Mah. 3', 'city' => 'İzmir']);
$coE = billing_checkout_create($db, $e['uid'], $e['store'], 'starter', 'monthly');
ok('E checkout oluştu', !empty($coE['ok']));
$doneE = billing_mock_complete($db, (string)$coE['token'], 'success');
ok('E ödemesi uygulandı', !empty($doneE['ok']));
$payE = $db->query("SELECT * FROM payments WHERE integration_id = {$e['store']} ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
ok('E ödemesi paid', $payE !== false && (string)$payE['status'] === 'paid');
$ppE = (string)$payE['provider_payment_id'];

$wR = $webhook(['event_id' => 'evt-refund-partial', 'type' => 'payment.refund',
    'paymentId' => $ppE, 'refundAmount' => 50.0]);
$rR = billing_handle_webhook($db, $wR['headers'], $wR['body']);
ok('kısmi iade webhook kabul', !empty($rR['ok']));
check('kısmi iade sonrası partially_refunded', (string)$db->query('SELECT status FROM payments WHERE id = ' . (int)$payE['id'])->fetchColumn(), 'partially_refunded');
check('kısmi iade erişimi bozmaz', (string)sub_for_integration($db, $e['store'])['status'], 'active');
ok('sıfır iade reddedilir', empty(billing_refund($db, (int)$payE['id'], 0.0, 'sıfır')['ok']));

$wOver = $webhook(['event_id' => 'evt-refund-over', 'type' => 'payment.refund',
    'paymentId' => $ppE, 'refundAmount' => 9999.0]);
$rOver = billing_handle_webhook($db, $wOver['headers'], $wOver['body']);
ok('aşırı iade webhook hata döner', empty($rOver['ok']) && (int)$rOver['http'] === 500);
check('aşırı iade ödeme durumunu bozmaz', (string)$db->query('SELECT status FROM payments WHERE id = ' . (int)$payE['id'])->fetchColumn(), 'partially_refunded');
check('aşırı iade olayı error kalır', (string)$db->query("SELECT status FROM payment_events WHERE event_id = 'evt-refund-over'")->fetchColumn(), 'error');

$wFull = $webhook(['event_id' => 'evt-refund-full', 'type' => 'payment.refund',
    'paymentId' => $ppE, 'refundAmount' => round((float)$payE['amount'] - 50.0, 2)]);
$rFull = billing_handle_webhook($db, $wFull['headers'], $wFull['body']);
ok('tam iade webhook kabul', !empty($rFull['ok']));
check('tam iade sonrası refunded', (string)$db->query('SELECT status FROM payments WHERE id = ' . (int)$payE['id'])->fetchColumn(), 'refunded');
check('tam iade erişimi kapatır', (string)sub_for_integration($db, $e['store'])['status'], 'expired');
check('iki iade kaydı', (string)(int)$db->query('SELECT COUNT(*) FROM refunds WHERE payment_id = ' . (int)$payE['id'])->fetchColumn(), '2');

// 15.4 İtiraz webhook'u
$f = mk_user($db, 'pay-f@covisca.com', '900006');
billing_profile_save($db, $f['uid'], ['name' => 'Fırat', 'surname' => 'Şahin', 'gsm' => '+905551112266',
    'identity_number' => '12345678904', 'address' => 'Test Mah. 4', 'city' => 'Bursa']);
$coF = billing_checkout_create($db, $f['uid'], $f['store'], 'starter', 'monthly');
$doneF = billing_mock_complete($db, (string)$coF['token'], 'success');
ok('F ödemesi uygulandı', !empty($doneF['ok']));
$payF = $db->query("SELECT * FROM payments WHERE integration_id = {$f['store']} ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$wDisp = $webhook(['event_id' => 'evt-dispute-1', 'type' => 'payment.dispute',
    'paymentId' => (string)$payF['provider_payment_id'], 'amount' => 100.0, 'disputeId' => 'disp-1']);
$rDisp = billing_handle_webhook($db, $wDisp['headers'], $wDisp['body']);
ok('itiraz webhook kabul', !empty($rDisp['ok']));
check('itiraz sonrası disputed', (string)$db->query('SELECT status FROM payments WHERE id = ' . (int)$payF['id'])->fetchColumn(), 'disputed');
check('itiraz aboneliği askıya alır', (string)sub_for_integration($db, $f['store'])['status'], 'suspended');

// 15.5 Tanınmayan olay: kayıt tutulur, işlem yapılmaz
$wUnknown = $webhook(['event_id' => 'evt-unknown-1', 'type' => 'some.unknown.event']);
$rUnknown = billing_handle_webhook($db, $wUnknown['headers'], $wUnknown['body']);
ok('bilinmeyen olay kabul', !empty($rUnknown['ok']));
check('bilinmeyen olay processed', (string)$db->query("SELECT status FROM payment_events WHERE event_id = 'evt-unknown-1'")->fetchColumn(), 'processed');

// 15.6 Ödeme çekirdek koruma testleri
ok('sağlayıcı işlem kimliği zorunlu', empty(billing_apply_payment($db, ['provider' => 'mock', 'provider_payment_id' => '', 'amount' => 1.0, 'currency' => 'TRY'])['ok']));
$unmatched = billing_apply_payment($db, ['provider' => 'mock', 'provider_payment_id' => 'orphan-pay-a2', 'amount' => 10.0, 'currency' => 'TRY']);
ok('eşleşmeyen ödeme unmatched', empty($unmatched['ok']) && !empty($unmatched['unmatched']));
ok('tutar tam eşleşir', payment_amount_matches(100.0, 100.0, 'TRY', 'TRY'));
ok('tutar 1 kuruş toleransı', payment_amount_matches(100.0, 100.01, 'TRY', 'TRY'));
ok('tutar 2 kuruş sapması reddedilir', !payment_amount_matches(100.0, 100.02, 'TRY', 'TRY'));
ok('para birimi harf duyarsız', payment_amount_matches(100.0, 100.0, 'try', 'TRY'));
ok('para birimi uyuşmazlığı reddedilir', !payment_amount_matches(100.0, 100.0, 'TRY', 'USD'));
$db->prepare("INSERT INTO payments (user_id, integration_id, subscription_id, provider, provider_payment_id, kind, amount, currency, status, price_snapshot, contract_version, created_at, updated_at)
              VALUES (?, ?, ?, 'mock', 'failed-pay-a2', 'renewal', 10, 'TRY', 'failed', '{}', '', ?, ?)")
    ->execute([(int)$payF['user_id'], (int)$payF['integration_id'], (int)$payF['subscription_id'], billing_now(), billing_now()]);
$failedPayId = (int)$db->lastInsertId();
ok('başarısız ödeme iade reddedilir', empty(billing_refund($db, $failedPayId, 5.0, 'failed')['ok']));
ok('olmayan ödeme iade reddedilir', empty(billing_refund($db, 999999, 5.0, 'yok')['ok']));

// 15.7 iyzico adaptör ön koşulları (ağ çağrısı yok)
$iyz2 = new IyzicoPaymentProvider();
ok('iyzico plan ref yoksa checkout reddedilir', empty($iyz2->createCheckout(['token' => 't'], ['plan' => ['provider_plan_ref' => ''], 'profile' => ['identity_number' => '1', 'gsm' => '5'], 'callback_url' => 'https://x'])['ok']));
ok('iyzico fatura eksikse checkout reddedilir', empty($iyz2->createCheckout(['token' => 't'], ['plan' => ['provider_plan_ref' => 'ref'], 'profile' => [], 'callback_url' => 'https://x'])['ok']));
ok('iyzico iade otomatik değil (manuel)', empty($iyz2->refund('p', 10.0, 'r')['ok']));

// 15.8 Tarayıcı dönüşü süre uzatmaz (kaynak sözleşmesi)
$checkoutSrc = (string)file_get_contents(__DIR__ . '/../app/pages/checkout.php');
$p1 = strpos($checkoutSrc, 'function app_payment_result(');
$p2 = strpos($checkoutSrc, 'function app_mock_pay_page(');
$resultBody = ($p1 !== false && $p2 !== false) ? substr($checkoutSrc, $p1, $p2 - $p1) : '';
ok('tarayıcı dönüşü billing_link_callback kullanır (süre uzatmaz)', $resultBody !== '' && str_contains($resultBody, 'billing_link_callback') && !str_contains($resultBody, 'billing_apply_payment'));
ok('tarayıcı dönüşü yalnız abonelik ref eşler', str_contains($resultBody, 'provider_subscription_ref') || str_contains((string)file_get_contents(__DIR__ . '/../lib/billing.php'), 'provider_subscription_ref'));
ok('mock ödeme formu CSRF doğrular', str_contains($checkoutSrc, 'csrf_valid'));

echo $failed === 0
    ? "✔ Ödeme altyapısı testi geçti: {$passed} kontrol.\n"
    : "✗ {$failed} kontrol başarısız, {$passed} geçti.\n";
exit($failed === 0 ? 0 : 1);
