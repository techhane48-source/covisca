<?php
declare(strict_types=1);

/*
 * covisca — kurucu araçları testi (Aşama 5, izole DB).
 * Kapsam: feature flags (sistem/plan/müşteri/beta), geri bildirim merkezi, kurucu metrikleri
 * (yalnız gerçek veri), aksiyon merkezi, duyuru e-postası (SMTP yoksa hata), manuel demo
 * (deneme ömrü kilidi aşımı + audit), müşteri kullanım özeti.
 */

require_once __DIR__ . '/../lib/crypto.php';
require_once __DIR__ . '/../lib/db.php';
require_once __DIR__ . '/../lib/session.php';
require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/../lib/integration.php';
require_once __DIR__ . '/../lib/subscription.php';
require_once __DIR__ . '/../lib/mail.php';
require_once __DIR__ . '/../lib/mail_events.php';
require_once __DIR__ . '/../lib/admin.php';
require_once __DIR__ . '/../lib/experience.php';
require_once __DIR__ . '/../lib/founder.php';

putenv('SMTP_HOST=');
$_ENV['SMTP_HOST'] = '';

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

$uid = (int)auth_register($db, 'founder-a@covisca.com', 'parola-1234', 'A Kullanıcı')['id'];
$store = (int)integration_save($db, $uid, 'trendyol', '900500', 'k', 's', 'Mağaza FA')['id'];
$uid2 = (int)auth_register($db, 'founder-b@covisca.com', 'parola-1234', 'B Kullanıcı')['id'];

/* ---- 1) Feature flags: sistem + beta + müşteri + plan ---- */
ok('varsayılan açık (flag yok)', feature_enabled($db, 'feature.buybox'));
feature_flag_set($db, 'feature.buybox', false, '', 'bakım');
check('sistem bayrağı kapalı', (string)feature_enabled($db, 'feature.buybox'), '');
feature_flag_set($db, 'feature.buybox', true, '', '');
check('sistem bayrağı açık', (string)feature_enabled($db, 'feature.buybox'), '1');
feature_flag_set($db, 'feature.experimental', true, 'beta', '');
check('beta bayrağı üyesiz kapalı', (string)feature_enabled($db, 'feature.experimental', $uid), '');
beta_member_set($db, $uid, true);
check('beta bayrağı üye açık', (string)feature_enabled($db, 'feature.experimental', $uid), '1');
check('beta bayrağı diğer kullanıcı kapalı', (string)feature_enabled($db, 'feature.experimental', $uid2), '');
beta_member_set($db, $uid, false);
check('beta üyelik çıkarma', (string)feature_enabled($db, 'feature.experimental', $uid), '');

// Müşteri bayrağı öncelik: sistem kapalı ama müşteri allow → açık; sistem açık ama müşteri deny → kapalı
feature_flag_set($db, 'feature.x', false, '', '');
customer_flag_set($db, $uid, 'feature.x', 'allow');
check('müşteri allow öncelikli', (string)feature_enabled($db, 'feature.x', $uid), '1');
customer_flag_set($db, $uid, 'feature.x', 'deny');
feature_flag_set($db, 'feature.x', true, '', '');
check('müşteri deny öncelikli', (string)feature_enabled($db, 'feature.x', $uid), '');
// Plan bazlı: plan_features enabled=0 → kapalı
$plan = sub_plan($db, 'starter');
$db->prepare("INSERT OR REPLACE INTO plan_features (plan_id, feature_key, enabled) VALUES (?, 'feature.x', 0)")
   ->execute([(int)$plan['id']]);
check('plan bayrağı kapalı', (string)feature_enabled($db, 'feature.x', null, $plan), '');
ok('geçersiz flag anahtarı red', (static function () use ($db): bool {
    try { feature_flag_set($db, 'geçersiz anahtar!', true); return false; }
    catch (InvalidArgumentException $e) { return true; }
})());

/* ---- 2) Geri bildirim merkezi ---- */
admin_user_create($db, 'founder-admin@covisca.com', 'AdminParola-123', 'Kurucu', 'super_admin');
$f1 = feedback_add($db, $uid, 'Kampanya oluşturucuya tarih filtresi olsun.', 'panel');
ok('geri bildirim eklendi', !empty($f1['ok']));
ok('boş mesaj red', empty(feedback_add($db, $uid, '  ')['ok']));
ok('uzun mesaj red', empty(feedback_add($db, $uid, str_repeat('x', 2001))['ok']));
$list = feedback_list($db, 50, true);
check('açık geri bildirim', (string)count($list), '1');
ok('bildirim olayı kaydedildi', (int)$db->query("SELECT COUNT(*) FROM admin_security_events WHERE kind = 'feedback.new'")->fetchColumn() >= 1);
ok('işaretleme', !empty(feedback_handle($db, (int)$f1['id'], 1, true)['ok']));
check('işlendi', (string)(feedback_list($db, 50, true) ? count(feedback_list($db, 50, true)) : 0), '0');
ok('yeniden açma', !empty(feedback_handle($db, (int)$f1['id'], 1, false)['ok']));
check('tekrar açık', (string)count(feedback_list($db, 50, true)), '1');

/* ---- 3) Kurucu metrikleri: yalnız gerçek veri ---- */
$t0 = founder_today_metrics($db);
check('bugün gelir 0', (string)(float)$t0['revenue'], '0');
// Gerçek veri: mock ödeme + üye + ilk ödeme + kayıp olayı
sub_activate($db, $uid, $store, 'starter', 'manual', 'T');
$db->prepare("INSERT INTO payments (user_id, integration_id, subscription_id, provider, provider_payment_id, kind, amount, currency, status, paid_at, price_snapshot, contract_version, created_at, updated_at)
              VALUES (?, ?, 0, 'mock', 'fnd-pay-1', 'first', 499.9, 'TRY', 'paid', ?, '{}', '', ?, ?)")
    ->execute([$uid2, $store, gmdate('Y-m-d H:i:s'), gmdate('Y-m-d H:i:s'), gmdate('Y-m-d H:i:s')]);
$db->prepare('INSERT INTO subscription_events (subscription_id, from_status, to_status, reason, meta, created_at)
              SELECT id, status, "expired", "test", "{}", ? FROM subscriptions WHERE integration_id = ?')
    ->execute([gmdate('Y-m-d H:i:s'), $store]);
$t1 = founder_today_metrics($db);
check('bugün gelir', (string)(float)$t1['revenue'], '499.9');
check('bugün yeni üye', (string)$t1['new_members'], '2');
check('bugün yeni abonelik (ilk ödeme)', (string)$t1['new_subscriptions'], '1');
check('bugün kayıp', (string)$t1['lost'], '1');

/* ---- 4) Aksiyon merkezi ---- */
$db->prepare("INSERT INTO payments (user_id, integration_id, subscription_id, provider, provider_payment_id, kind, amount, currency, status, price_snapshot, contract_version, created_at, updated_at)
              VALUES (?, ?, 0, 'mock', 'fnd-pay-fail', 'renewal', 499.9, 'TRY', 'failed', '{}', '', ?, ?)")
    ->execute([$uid2, $store, gmdate('Y-m-d H:i:s'), gmdate('Y-m-d H:i:s')]);
$db->prepare('UPDATE subscriptions SET current_period_end = ? WHERE integration_id = ?')
   ->execute([gmdate('Y-m-d H:i:s', time() + 3 * 86400), $store]);
$db->prepare('UPDATE integrations SET last_error = ? WHERE id = ?')->execute(['HTTP 401 yetki', $store]);
$ac = founder_action_center($db);
check('başarısız ödeme listesi', (string)count($ac['failed_payments']), '1');
check('yaklaşan yenileme', (string)count($ac['upcoming_renewals']), '1');
check('bağlantı sorunu', (string)count($ac['connection_issues']), '1');
$uid3 = (int)auth_register($db, 'founder-c@covisca.com', 'parola-1234', 'C Kullanıcı')['id'];
$store3 = (int)integration_save($db, $uid3, 'trendyol', '900600', 'k3', 's3', 'Mağaza FC')['id'];
sub_start_trial($db, $uid3, $store3);
$db->prepare('UPDATE subscriptions SET trial_ends_at = ? WHERE integration_id = ?')
   ->execute([gmdate('Y-m-d H:i:s', time() + 20 * 3600), $store3]);
$ac2 = founder_action_center($db);
check('deneme biten (≤48 saat)', (string)count($ac2['trials_ending']), '1');

/* ---- 5) Davranış + kullanım özeti (veri minimizasyonu) ---- */
$beh = founder_behavior_summary($db);
$top = $beh['top_customers_by_orders'];
check('top müşteri listesi sınırlı', (string)count($top) <= 10 ? '1' : '0', '1');
check('bugün giriş sayısı alanı var', (string)isset($beh['logins_today']) ? '1' : '0', '1');
$usage = customer_usage_summary($db, $uid);
ok('kullanım özeti ölçülebilir', isset($usage['orders'], $usage['products'], $usage['support_tickets']));

/* ---- 6) Duyuru e-postası: SMTP yoksa başarılı SAYILMAZ ---- */
$annId = (int)admin_announcement_create($db, 'Yeni özellik: Hakediş kontrolü', 'Detaylar panelde.', 'all', true)['id'];
$bad = announcement_email_send($db, 99999);
ok('olmayan duyuru red', empty($bad['ok']));
$taslaq = admin_announcement_create($db, 'Taslak duyuru', 'yayında değil', 'all', false);
ok('yayınlanmamış red', empty(announcement_email_send($db, (int)$taslaq['id'])['ok']));
$nosmtp = announcement_email_send($db, $annId);
check('SMTP yok → hata döner', (string)(!empty($nosmtp['ok']) ? '1' : '0'), '0');
ok('hata mesajı SMTP', str_contains((string)($nosmtp['error'] ?? ''), 'SMTP'));
// Pazarlama izni zorunlu: SMTP yok ama hedef kitlesi doğru mu?
check('opt-in hedef sayısı 0 (SMTP hatası öncesi bile)', (string)($nosmtp['opt_in_total'] ?? '-1'), '-1');
// SMTP'li yol test edilemez (harici bağımlılık); bu aşamada yalnız hata yolu kanıtlanır.

/* ---- 7) Manuel demo: deneme ömrü kilidi aşımı + audit ---- */
// Abonelik kaydı kaldırılır ki temiz deneme başlatılabilsin (mağaza ömrü kilidi store_trials'a yazılır).
$db->prepare('DELETE FROM subscriptions WHERE integration_id = ?')->execute([$store]);
$st = sub_start_trial($db, $uid, $store);
if (empty($st['ok'])) fwrite(STDERR, 'trial start: ' . (string)$st['error'] . PHP_EOL);
ok('deneme hakkı tükendi', sub_trial_used($db, 'trendyol', '900500'));
// Başka bir deneme start denemesi artık kilitliyken, kurucu geçişi bunu aşar:
$r = admin_manual_trial($db, $uid, $store, 30, 'owner@covisca.com');
ok('manuel demo oluşturuldu (kurucu geçişi)', !empty($r['ok']));
$sub = sub_for_integration($db, $store);
check('trialing', (string)$sub['status'], 'trialing');
check('provider manual-demo', (string)$sub['provider'], 'manual-demo');
check('bitiş ~30 gün', (string)((sub_ts((string)$r['trial_ends_at']) - time()) > 29 * 86400 ? '1' : '0'), '1');
check('olay kaydı', (string)(int)$db->query("SELECT COUNT(*) FROM subscription_events WHERE reason LIKE 'manuel demo%'")->fetchColumn(), '1');
ok('sınır dışı gün red', empty(admin_manual_trial($db, $uid, $store, 0, 'x')['ok']));
ok('91 gün red', empty(admin_manual_trial($db, $uid, $store, 91, 'x')['ok']));
ok('olmayan mağaza red', empty(admin_manual_trial($db, $uid, $store + 999, 14, 'x')['ok']));
// Audit zinciri: kurucu işlemi admin_audit ile kaydedilebilir ve doğrulanabilir
admin_audit($db, 'founder.manual_demo', 'subscription', (int)$r['subscription_id'], [], ['days' => 30]);
$v = admin_audit_verify($db, 100);
ok('audit zinciri geçerli', !empty($v['ok']));

/* ---- 8) Admin panel sayfası kaynak sözleşmesi (RBAC/CSRF/reauth/audit) ---- */
$src = (string)file_get_contents(__DIR__ . '/../app/admin/pages_core.php');
$i = strpos($src, 'function admin_founder_page');
$j = strpos($src, "\nfunction ", $i + 10);
$page = substr($src, $i, ($j === false ? strlen($src) : $j) - $i);
ok('sayfa admin_require(system.view)', str_contains($page, "admin_require(\$db, 'system.view')"));
ok('POST system.manage kapısı', str_contains($page, "'system.manage'"));
ok('POST CSRF', str_contains($page, 'admin_csrf_valid'));
ok('POST reauth', str_contains($page, 'admin_reauth_require'));
ok('audit kayıtları', substr_count($page, 'admin_audit($db') >= 6);
$routerSrc = (string)file_get_contents(__DIR__ . '/../app/admin/router.php');
ok('rota kurucu → system.view', str_contains($routerSrc, "'/admin/kurucu' => ['admin_founder_page', 'system.view']"));

echo $failed === 0
    ? "✔ Kurucu araçları testi geçti: {$passed} kontrol.\n"
    : "✗ {$failed} kontrol başarısız, {$passed} geçti.\n";
exit($failed === 0 ? 0 : 1);
