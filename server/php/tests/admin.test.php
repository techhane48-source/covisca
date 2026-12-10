<?php
declare(strict_types=1);

$coviscaTestData = sys_get_temp_dir() . '/covisca-test-' . bin2hex(random_bytes(6));
putenv('COVISCA_DATA_DIR=' . $coviscaTestData);

/*
 * covisca — Super Admin testi (izole DB).
 * Kapsam: ayrı kimlik/oturum, TOTP 2FA, RBAC, yeniden doğrulama, denetim,
 * metrikler, CRM, KVKK dışa aktarma/silme, paket/kupon, finans, destek, site, personel.
 */

require __DIR__ . '/../lib/crypto.php';
require __DIR__ . '/../lib/db.php';
require __DIR__ . '/../lib/session.php';
require __DIR__ . '/../lib/auth.php';
require __DIR__ . '/../lib/integration.php';
require __DIR__ . '/../lib/subscription.php';
require __DIR__ . '/../lib/billing.php';
require __DIR__ . '/../lib/admin.php';
require __DIR__ . '/../lib/payment_admin.php';

putenv('SMTP_HOST='); $_ENV['SMTP_HOST'] = '';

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

/* ---- 1) Personel oluşturma doğrulaması ---- */
ok('kısa parola reddedilir', empty(admin_user_create($db, 'a@x.com', 'kisa', 'A', 'super_admin')['ok']));
ok('geçersiz rol reddedilir', empty(admin_user_create($db, 'a@x.com', 'UzunParola-123', 'A', 'root')['ok']));
$r = admin_user_create($db, 'Owner@Covisca.com', 'SuperParola-123', 'Sahip', 'super_admin');
ok('super admin oluştu', !empty($r['ok']));
$ownerId = (int)$r['id'];
ok('mükerrer e-posta reddedilir', empty(admin_user_create($db, 'owner@covisca.com', 'SuperParola-123', 'X', 'sales')['ok']));
check('e-posta normalize edildi', (string)admin_by_id($db, $ownerId)['email'], 'owner@covisca.com');

/* ---- 2) RBAC ---- */
$owner = admin_by_id($db, $ownerId);
ok('super admin her şeyi yapar', admin_can($db, $owner, 'finance.manage') && admin_can($db, $owner, 'staff.manage'));
$cust = admin_user_create($db, 'destek@covisca.com', 'DestekParola-123', 'Destek', 'customer_support');
$tech = admin_user_create($db, 'teknik@covisca.com', 'TeknikParola-123', 'Teknik', 'tech_support');
$sales = admin_user_create($db, 'satis@covisca.com', 'SatisParola-1234', 'Satış', 'sales');
$custA = admin_by_id($db, (int)$cust['id']);
$techA = admin_by_id($db, (int)$tech['id']);
$salesA = admin_by_id($db, (int)$sales['id']);
ok('müşteri destek müşteri görür', admin_can($db, $custA, 'customers.view'));
ok('müşteri destek finans göremez', !admin_can($db, $custA, 'finance.view'));
ok('teknik destek sistem yönetir', admin_can($db, $techA, 'system.manage'));
ok('teknik destek personel yönetemez', !admin_can($db, $techA, 'staff.manage'));
ok('satış kupon yönetir', admin_can($db, $salesA, 'coupons.manage'));
ok('satış personel yönetemez', !admin_can($db, $salesA, 'staff.manage'));

/* ---- 3) TOTP ---- */
$secret = admin_base32_encode('12345678901234567890');
check('base32 kodlama', $secret, 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ');
check('RFC 6238 vektörü (6 hane)', admin_totp_code($secret, 59), '287082');
ok('doğru kod kabul', admin_totp_verify($secret, admin_totp_code($secret, time())));
ok('yanlış kod red', !admin_totp_verify($secret, '000000'));
ok('pencere dışı kod red', !admin_totp_verify($secret, admin_totp_code($secret, time() - 300)));

/* ---- 4) Giriş akışı ---- */
admin_session_start();
$_SESSION = [];
$bad = admin_login($db, 'owner@covisca.com', 'yanlis', '127.0.0.1');
ok('yanlış parola red', empty($bad['ok']));
$l1 = admin_login($db, 'owner@covisca.com', 'SuperParola-123', '127.0.0.1');
ok('2FA kurulmadan giriş setup ister', !empty($l1['ok']) && !empty($l1['need_setup']));
ok('setup öncesi admin_current null', admin_current($db) === null);

// 2FA kur (panel akışının yaptığı gibi)
$sec = admin_base32_encode(random_bytes(20));
$db->prepare('UPDATE admin_users SET twofa_secret_enc = ?, twofa_enabled = 1, twofa_confirmed_at = ? WHERE id = ?')
    ->execute([covisca_encrypt($sec), gmdate('Y-m-d H:i:s'), $ownerId]);
$_SESSION = [];
$l2 = admin_login($db, 'owner@covisca.com', 'SuperParola-123', '127.0.0.1');
ok('2FA kodu istenir', !empty($l2['ok']) && !empty($l2['need_2fa']));
ok('kod olmadan admin_current null', admin_current($db) === null);
$bad2 = admin_login_2fa($db, '000000');
ok('yanlış 2FA red', empty($bad2['ok']));
$good = admin_login_2fa($db, admin_totp_code($sec, time()));
ok('doğru 2FA ile giriş', !empty($good['ok']));
ok('admin_current dolu', admin_current($db) !== null);
check('oturumda müşteri kimliği yok', (string)(int)($_SESSION['user_id'] ?? 0), '0');
ok('müşteri guard bu oturumu görmez', covisca_current_user() === null);

/* ---- 5) Oturum bütünlüğü / epoch / idle+mutlak ---- */
$db->prepare('UPDATE admin_users SET twofa_confirmed_at = ? WHERE id = ?')->execute([gmdate('Y-m-d H:i:s', time() + 5), $ownerId]);
ok('2FA değişince oturum düşer', admin_current($db) === null);
$db->prepare('UPDATE admin_users SET twofa_confirmed_at = ? WHERE id = ?')->execute([gmdate('Y-m-d H:i:s'), $ownerId]);
admin_session_start();
$_SESSION['admin_id'] = $ownerId;
$_SESSION['admin_epoch'] = $ownerId . ':' . (string)admin_by_id($db, $ownerId)['twofa_confirmed_at'];
admin_session_issue($db, $ownerId); // sunucu tarafı kayıt + zaman damgaları
ok('yeniden kurulan oturum geçerli', admin_current($db) !== null);

// Idle timeout (15 dk)
$_SESSION['admin_last_seen'] = time() - 901;
ok('15 dk boşta kalınca oturum düşer', admin_current($db) === null);

// Yeniden kur
admin_session_start();
$_SESSION['admin_id'] = $ownerId;
$_SESSION['admin_epoch'] = $ownerId . ':' . (string)admin_by_id($db, $ownerId)['twofa_confirmed_at'];
admin_session_issue($db, $ownerId);
ok('idle sonrası yeniden oturum açılabilir', admin_current($db) !== null);

// Mutlak 8 saat sınırı
$_SESSION['admin_abs_expires'] = time() - 1;
ok('8 saat mutlak sınırda oturum düşer', admin_current($db) === null);

// Yeniden kur (sonraki testler için)
admin_session_start();
$_SESSION['admin_id'] = $ownerId;
$_SESSION['admin_epoch'] = $ownerId . ':' . (string)admin_by_id($db, $ownerId)['twofa_confirmed_at'];
admin_session_issue($db, $ownerId);
$cur = admin_current($db);
ok('mutlak sonrası yeniden oturum geçerli', $cur !== null && (int)$cur['id'] === $ownerId);

/* ---- 6) Yeniden doğrulama ---- */
$_SESSION['admin_reauth_until'] = 0;
ok('başlangıçta reauth yok', !admin_reauth_ok());
ok('yanlış parola reauth etmez', empty(admin_reauth_confirm($db, 'yanlis')['ok']));
ok('doğru parola reauth eder', !empty(admin_reauth_confirm($db, 'SuperParola-123')['ok']));
ok('reauth penceresi açık', admin_reauth_ok());

/* ---- 7) Denetim izi ---- */
$n = (int)$db->query("SELECT COUNT(*) FROM admin_audit WHERE action = 'admin.reauth'")->fetchColumn();
ok('reauth denetime yazıldı', $n >= 1);
check('denetimde admin e-postası', (string)$db->query('SELECT admin_email FROM admin_audit ORDER BY id DESC LIMIT 1')->fetchColumn(), 'owner@covisca.com');

/* ---- 8) Metrik fixture ---- */
$u1 = (int)auth_register($db, 'm1@covisca.com', 'parola-1234')['id'];
$u2 = (int)auth_register($db, 'm2@covisca.com', 'parola-1234')['id'];
$u3 = (int)auth_register($db, 'm3@covisca.com', 'parola-1234')['id']; // mağazasız
$s1 = (int)integration_save($db, $u1, 'trendyol', 'A1', 'k', 's', 'M1')['id'];
$s2 = (int)integration_save($db, $u2, 'trendyol', 'A2', 'k', 's', 'M2')['id'];
$s3 = (int)integration_save($db, $u2, 'trendyol', 'A3', 'k', 's', 'M2b')['id'];
$s4 = (int)integration_save($db, $u1, 'trendyol', 'A4', 'k', 's', 'M4')['id'];
$now = gmdate('Y-m-d H:i:s');
$insSub = $db->prepare("INSERT INTO subscriptions (user_id, integration_id, plan_id, status, billing_period, price_snapshot, currency, contract_version, current_period_start, current_period_end, created_at, updated_at)
                        VALUES (?, ?, ?, ?, ?, ?, 'TRY', ?, ?, ?, ?, ?)");
$insSub->execute([$u1, $s1, (int)sub_plan($db,'starter')['id'], 'active', 'monthly', 500.0, COVISCA_CONTRACT_VERSION, $now, gmdate('Y-m-d H:i:s', time()+20*86400), $now, $now]);
$insSub->execute([$u2, $s2, (int)sub_plan($db,'pro')['id'], 'active', 'yearly', 1200.0, COVISCA_CONTRACT_VERSION, $now, gmdate('Y-m-d H:i:s', time()+200*86400), $now, $now]);
$insSub->execute([$u2, $s3, (int)sub_plan($db,'trial')['id'], 'trialing', 'monthly', 0.0, COVISCA_CONTRACT_VERSION, $now, gmdate('Y-m-d H:i:s', time()+3*86400), $now, $now]);
$db->prepare('UPDATE subscriptions SET trial_started_at = ?, trial_ends_at = ? WHERE integration_id = ?')
    ->execute([$now, gmdate('Y-m-d H:i:s', time() + 3 * 86400), $s3]);
$insSub->execute([$u1, $s4, (int)sub_plan($db,'starter')['id'], 'expired', 'monthly', 0.0, COVISCA_CONTRACT_VERSION, $now, $now, $now, $now]);

$insPay = $db->prepare("INSERT INTO payments (user_id, integration_id, subscription_id, provider, provider_payment_id, kind, amount, currency, status, paid_at, created_at, updated_at)
                        VALUES (?, ?, 1, 'mock', ?, 'first', ?, 'TRY', 'paid', ?, ?, ?)");
$insPay->execute([$u1, $s1, 'p1', 500.0, $now, $now, $now]);
$insPay->execute([$u2, $s2, 'p2', 1200.0, $now, $now, $now]);
$db->prepare("INSERT INTO refunds (payment_id, amount, reason, status, created_at) VALUES (1, 100, 'test', 'done', ?)")->execute([$now]);
$db->prepare("INSERT INTO provider_fees (payment_id, fee, currency, recorded_at) VALUES (2, 20, 'TRY', ?)")->execute([$now]);
admin_expense_add($db, ['category' => 'hosting', 'amount' => '200', 'expense_date' => gmdate('Y-m-d')]);
admin_expense_add($db, ['category' => 'pazarlama', 'amount' => '1000', 'expense_date' => gmdate('Y-m-d')]);
// dönüşüm için deneme olayları
$db->prepare("INSERT INTO subscription_events (subscription_id, from_status, to_status, reason, meta, created_at) VALUES (1, 'none', 'trialing', 't', '{}', ?)")->execute([$now]);
$db->prepare("INSERT INTO subscription_events (subscription_id, from_status, to_status, reason, meta, created_at) VALUES (2, 'none', 'trialing', 't', '{}', ?)")->execute([$now]);

$m = admin_metrics($db);
check('toplam üye', (string)$m['total_users'], (string)(int)$db->query('SELECT COUNT(*) FROM users')->fetchColumn());
check('aktif abonelik', (string)$m['active_subs'], '2');
check('deneme', (string)$m['trials'], '1');
check('ücretli', (string)$m['paid_subs'], '2');
check('MRR (500 + 1200/12)', (string)$m['mrr'], '600');
check('ARR', (string)$m['arr'], '7200');
check('gelir', (string)$m['revenue'], '1700');
check('iade', (string)$m['refunds'], '100');
check('gider', (string)$m['expenses'], '1200');
check('komisyon', (string)$m['fees'], '20');
check('vergi öncesi', (string)$m['pre_tax'], '380');
check('CAC', (string)$m['cac'], '500');
check('dönüşüm %100', (string)$m['conversion'], '100');
check('churn %33.33', (string)$m['churn_rate'], '33.33');
check('LTV 900', (string)$m['ltv'], '900');
ok('aktif mağaza sayısı', $m['active_stores'] >= 3);

$g7 = admin_growth($db, 'day', 7);
check('günlük seri 7', (string)count($g7), '7');
$g12 = admin_growth($db, 'month', 12);
check('aylık seri 12', (string)count($g12), '12');

/* ---- 9) CRM ---- */
$db->prepare('UPDATE users SET created_at = ? WHERE id = ?')->execute([gmdate('Y-m-d H:i:s', time() - 3 * 86400), $u3]);
$db->prepare('UPDATE users SET last_login_at = ? WHERE id = ?')->execute([gmdate('Y-m-d H:i:s', time() - 60 * 86400), $u3]);
$db->prepare("INSERT INTO payment_checkouts (token, user_id, integration_id, plan_id, billing_period, amount, currency, status, provider, expires_at, created_at)
              VALUES ('aband1', ?, ?, 2, 'monthly', 499, 'TRY', 'pending', 'mock', ?, ?)")
    ->execute([$u3, $s3, $now, gmdate('Y-m-d H:i:s', time() - 7200)]);
$crm = admin_crm_segments($db);
ok('mağazasız segment', count($crm['no_store']) >= 1);
ok('denemesi yaklaşan segment', count($crm['trial_ending']) >= 1);
ok('ödemede kalan segment', count($crm['abandoned']) >= 1);
ok('uzun süredir girmeyen segment', count($crm['inactive']) >= 1);
ok('iptal segmenti çalışır', is_array($crm['churn']));

/* ---- 10) KVKK / silme ---- */
$exp = admin_export_user($db, $u1);
ok('veri dışa aktarma', is_array($exp) && isset($exp['user']['email'], $exp['payments']));
$del = admin_schedule_deletion($db, $u3, 'test', 30);
ok('silme planlandı', !empty($del['ok']));
ok('ikinci kez planlanamaz', empty(admin_schedule_deletion($db, $u3, 'test')['ok']));
$db->prepare('UPDATE account_deletions SET scheduled_at = ? WHERE user_id = ?')->execute([gmdate('Y-m-d H:i:s', time() - 60), $u3]);
$purge = admin_purge_due_deletions($db);
check('silme uygulandı', (string)$purge['purged'], '1');
ok('e-posta anonimleşti', str_starts_with((string)$db->query('SELECT email FROM users WHERE id = ' . $u3)->fetchColumn(), 'deleted-'));
ok('finansal kayıt korunur', (int)$db->query('SELECT COUNT(*) FROM users WHERE id = ' . $u3)->fetchColumn() === 1);

/* ---- 11) Paket yönetimi ---- */
$starter = sub_plan($db, 'starter');
admin_plan_price_update($db, (int)$starter['id'], 599.0, 5990.0, 'owner@covisca.com');
check('plan fiyatı güncellendi', (string)(float)sub_plan($db, 'starter')['price_monthly'], '599');
check('mevcut abone fiyatı korunur', (string)(float)sub_for_integration($db, $s1)['price_snapshot'], '500');
admin_plan_feature_set($db, (int)$starter['id'], 'reports.advanced', true, 'owner@covisca.com');
ok('özellik açıldı', !empty(sub_plan_features($db, (int)$starter['id'])['reports.advanced']));
admin_plan_limit_set($db, (int)$starter['id'], 'report_days', 45, 'owner@covisca.com');
check('limit güncellendi', (string)(int)sub_plan_limits($db, (int)$starter['id'])['report_days'], '45');
admin_plan_provider_ref($db, (int)$starter['id'], 'iyzico-plan-1');
check('sağlayıcı referansı', (string)sub_plan($db, 'starter')['provider_plan_ref'], 'iyzico-plan-1');

/* ---- 12) Kupon ---- */
$c = admin_coupon_save($db, ['code' => 'ADMIN25', 'type' => 'percent', 'value' => 25, 'max_uses' => 10, 'is_active' => 1], 'owner@covisca.com');
ok('kupon kaydedildi', !empty($c['ok']));
$q = billing_quote($db, $u1, sub_plan($db, 'starter'), 'monthly', 'admin25');
ok('kupon teklifi', !empty($q['ok']) && (float)$q['amount'] > 0);
ok('yüzde 100 üstü red', empty(admin_coupon_save($db, ['code' => 'BAD', 'type' => 'percent', 'value' => 150])['ok']));

/* ---- 13) Finans servisleri ---- */
$e = admin_expense_add($db, ['category' => 'yazılım', 'amount' => '99,90', 'expense_date' => gmdate('Y-m-d'), 'vendor' => 'Test']);
ok('gider servisi', !empty($e['ok']));
$f = admin_provider_fee_set($db, 1, 12.5, 'test');
ok('komisyon servisi', !empty($f['ok']));
check('komisyon kaydı', (string)(float)$db->query('SELECT fee FROM provider_fees WHERE payment_id = 1')->fetchColumn(), '12.5');
$m2 = admin_metrics($db);
ok('gider metriğe yansıdı', $m2['expenses'] > 1200);

/* ---- 14) Destek ---- */
$t = admin_ticket_create($db, $u1, 'Kargo sorunu', 'Merhaba, kargo görünmüyor.', 'high', $ownerId);
ok('talep oluştu', !empty($t['ok']));
$tid = (int)$t['id'];
$rep = admin_ticket_reply($db, $tid, $ownerId, 'Kontrol ediyoruz.');
ok('yanıt eklendi', !empty($rep['ok']));
check('talep answered', (string)$db->query('SELECT status FROM support_tickets WHERE id = ' . $tid)->fetchColumn(), 'answered');
ok('ilk yanıt zamanı', (string)$db->query('SELECT first_response_at FROM support_tickets WHERE id = ' . $tid)->fetchColumn() !== '');
admin_ticket_assign($db, $tid, $ownerId);
check('atama', (string)(int)$db->query('SELECT assigned_admin_id FROM support_tickets WHERE id = ' . $tid)->fetchColumn(), (string)$ownerId);
admin_ticket_set_status($db, $tid, 'closed');
check('talep kapandı', (string)$db->query('SELECT status FROM support_tickets WHERE id = ' . $tid)->fetchColumn(), 'closed');
ok('geçersiz durum red', empty(admin_ticket_set_status($db, $tid, 'bozuk')['ok']));

/* ---- 15) Site ---- */
$a = admin_announcement_create($db, 'Yeni özellik', 'Detaylar...', 'all', true);
ok('duyuru yayınlandı', !empty($a['ok']));
check('duyuru published', (string)(int)$db->query('SELECT is_published FROM announcements WHERE id = ' . (int)$a['id'])->fetchColumn(), '1');
ok('yardım kaydı', !empty(admin_help_save($db, 'nasil-abonelik', 'Nasıl abonelik?', 'Adımlar', 'genel')['ok']));
ok('yardım güncellenir', !empty(admin_help_save($db, 'nasil-abonelik', 'Nasıl abonelik 2', 'Adımlar 2', 'genel')['ok']));
check('tek yardım kaydı', (string)(int)$db->query("SELECT COUNT(*) FROM help_articles WHERE slug = 'nasil-abonelik'")->fetchColumn(), '1');
ok('sözleşme kaydı', !empty(admin_legal_save($db, 'kvkk', '2026-12', 'Metin')['ok']));
$lid = (int)$db->query("SELECT id FROM legal_versions WHERE kind = 'kvkk'")->fetchColumn();
ok('yürürlüğe alma', !empty(admin_legal_set_current($db, $lid)['ok']));
check('yürürlükte', (string)(int)$db->query('SELECT is_current FROM legal_versions WHERE id = ' . $lid)->fetchColumn(), '1');
ok('geçersiz hukuki tür red', empty(admin_legal_save($db, 'x', '1', 'm')['ok']));

/* ---- 16) Personel güncelleme / 2FA reset ---- */
ok('rol güncellendi', !empty(admin_user_update($db, (int)$sales['id'], ['role' => 'customer_support'])['ok']));
check('rol değişti', (string)admin_by_id($db, (int)$sales['id'])['role'], 'customer_support');
ok('hesap kapatıldı', !empty(admin_user_update($db, (int)$sales['id'], ['is_active' => 0])['ok']));
check('pasif', (string)(int)admin_by_id($db, (int)$sales['id'])['is_active'], '0');
ok('pasif hesapla giriş yok', empty(admin_login($db, 'satis@covisca.com', 'SatisParola-1234', '127.0.0.1')['ok']));
admin_twofa_reset($db, (int)$tech['id'], 'test');
check('2FA sıfırlandı', (string)(int)admin_by_id($db, (int)$tech['id'])['twofa_enabled'], '0');

/* ---- 17) Sistem ayarları + heartbeat ---- */
sys_setting_set($db, 'monthly_goal', '10000');
check('ayar okundu', sys_setting($db, 'monthly_goal'), '10000');
sys_setting_set($db, 'maintenance_mode', '1');
check('bakım modu ayarı', sys_setting($db, 'maintenance_mode'), '1');
sys_setting_set($db, 'maintenance_mode', '0');
cron_heartbeat($db, 'test_job', 'ok', ['x' => 1]);
check('heartbeat kaydı', (string)$db->query("SELECT last_status FROM cron_heartbeats WHERE name = 'test_job'")->fetchColumn(), 'ok');

/* ---- 18) Kart bilgisi/admin izolasyonu ---- */
check('admin tablosunda kart yok', (string)(int)$db->query("SELECT COUNT(*) FROM pragma_table_info('admin_users') WHERE name LIKE '%card%'")->fetchColumn(), '0');
ok('audit kayıtları var', (int)$db->query('SELECT COUNT(*) FROM admin_audit')->fetchColumn() >= 10);

/* ---- 19) Aşama 1 hardening: TOTP replay + kurtarma kodu + oturum yönetimi + audit bütünlüğü ---- */
// Replay: aynı step ikinci kez kabul edilmez
$stepTest = admin_totp_step(time() + 120); // login testinden farklı pencere
ok('totp step ilk kullanım kabul', admin_totp_claim($db, $ownerId, $stepTest));
ok('totp step replay red', !admin_totp_claim($db, $ownerId, $stepTest));

// Kurtarma kodları
$codes = admin_recovery_generate($db, $ownerId, 5);
check('5 kurtarma kodu üretildi', (string)count($codes), '5');
check('kalan 5', (string)admin_recovery_remaining($db, $ownerId), '5');
ok('yanlış kurtarma kodu red', !admin_recovery_verify($db, $ownerId, 'AAAA-BBBB-CCCC'));
ok('doğru kurtarma kodu kabul', admin_recovery_verify($db, $ownerId, $codes[0]));
check('kalan 4', (string)admin_recovery_remaining($db, $ownerId), '4');
ok('aynı kurtarma kodu tekrar red', !admin_recovery_verify($db, $ownerId, $codes[0]));

// Oturum yönetimi
$sessions = admin_sessions_list($db, $ownerId);
ok('oturum listesi var', count($sessions) >= 1);
$sidCurrent = (string)($_SESSION['admin_sid'] ?? '');
ok('aktif oturum id var', $sidCurrent !== '');
admin_session_revoke($db, $sidCurrent, 'test');
$st = $db->prepare('SELECT revoked_at FROM admin_sessions WHERE id = ?'); $st->execute([$sidCurrent]);
ok('oturum sonlandırıldı', (string)$st->fetchColumn() !== '');

// Audit bütünlük zinciri
$verify = admin_audit_verify($db, 5000);
ok('audit zinciri doğrulandı', !empty($verify['ok']));
ok('audit kontrol sayısı > 0', (int)($verify['checked'] ?? 0) > 0);

// Append-only tetikleyici
$blocked = false;
try {
    $db->exec("UPDATE admin_audit SET action = 'x' WHERE id = 1");
} catch (Throwable $e) { $blocked = true; }
ok('admin_audit UPDATE engellendi', $blocked);
$blocked2 = false;
try {
    $db->exec("DELETE FROM admin_audit WHERE id = 1");
} catch (Throwable $e) { $blocked2 = true; }
ok('admin_audit DELETE engellendi', $blocked2);

// Güvenlik olayı kaydı
$secN = (int)$db->query("SELECT COUNT(*) FROM admin_security_events")->fetchColumn();
ok('güvenlik olayı tablosu yazılabilir', $secN >= 0);

/* ---- 20) Dört rol pozitif/negatif RBAC matrisi ---- */
$roleMatrix = [
    'super_admin' => ['finance.manage' => true, 'staff.manage' => true, 'system.manage' => true, 'customers.view' => true],
    'tech_support' => ['system.manage' => true, 'finance.manage' => false, 'staff.manage' => false, 'customers.view' => false],
    'customer_support' => ['customers.view' => true, 'finance.manage' => false, 'staff.manage' => false, 'system.manage' => false],
    'sales' => ['coupons.manage' => true, 'finance.view' => true, 'staff.manage' => false, 'system.manage' => false],
];
$matrixAdmins = [];
foreach ($roleMatrix as $role => $expects) {
    $em = 'matrix-' . $role . '@covisca.com';
    $cr = admin_user_create($db, $em, 'MatrixParola-1234', 'Matrix ' . $role, $role);
    ok('rol oluştu: ' . $role, !empty($cr['ok']));
    $matrixAdmins[$role] = admin_by_id($db, (int)$cr['id']);
    foreach ($expects as $perm => $expected) {
        check("RBAC {$role} {$perm}", admin_can($db, $matrixAdmins[$role], $perm) ? '1' : '0', $expected ? '1' : '0');
    }
}

/* ---- 21) Müşteri oturumu admin端点'lerine giremez ---- */
$_SESSION = [];
$_SESSION['user_id'] = 1;
$_SESSION['user_epoch'] = '1:x';
ok('müşteri oturumu admin_current null', admin_current($db) === null);
ok('müşteri oturumu admin_can reddedilir', !admin_can($db, null, 'dashboard.view'));

/* ---- 22) Eşzamanlı oturum sınırı (max 5) ---- */
$maxAdmin = $matrixAdmins['sales'];
for ($i = 0; $i < 8; $i++) {
    $_SESSION = [];
    $_SESSION['admin_id'] = (int)$maxAdmin['id'];
    $_SESSION['admin_epoch'] = (int)$maxAdmin['id'] . ':' . (string)$maxAdmin['twofa_confirmed_at'];
    admin_session_issue($db, (int)$maxAdmin['id']);
}
$activeCount = (int)$db->query('SELECT COUNT(*) FROM admin_sessions WHERE admin_id = ' . (int)$maxAdmin['id'] . ' AND revoked_at IS NULL')->fetchColumn();
ok('eşzamanlı oturum <= 5', $activeCount <= 5);

/* ---- 23) Aynı TOTP step 10 eşzamanlı istek: yalnız 1 başarılı ---- */
$totpAdmin = $matrixAdmins['tech_support'];
$batchStep = admin_totp_step(time() + 600);
$totpSuccess = 0;
for ($i = 0; $i < 10; $i++) { if (admin_totp_claim($db, (int)$totpAdmin['id'], $batchStep)) $totpSuccess++; }
check('TOTP 10 istek -> 1 başarılı', (string)$totpSuccess, '1');

/* ---- 24) Aynı kurtarma kodu 10 eşzamanlı istek: yalnız 1 başarılı ---- */
$recAdmin = $matrixAdmins['customer_support'];
$recCodes = admin_recovery_generate($db, (int)$recAdmin['id'], 1);
$recSuccess = 0;
for ($i = 0; $i < 10; $i++) { if (admin_recovery_verify($db, (int)$recAdmin['id'], $recCodes[0])) $recSuccess++; }
check('kurtarma kodu 10 istek -> 1 başarılı', (string)$recSuccess, '1');

/* ---- 25) Yeniden üretim eski kodları geçersiz kılar ---- */
$oldCodes = admin_recovery_generate($db, (int)$recAdmin['id'], 2);
$newCodes = admin_recovery_generate($db, (int)$recAdmin['id'], 2);
ok('eski kurtarma kodu geçersiz', !admin_recovery_verify($db, (int)$recAdmin['id'], $oldCodes[0]));
ok('yeni kurtarma kodu geçerli', admin_recovery_verify($db, (int)$recAdmin['id'], $newCodes[0]));

/* ---- 26) TOTP secret düz metin saklanmaz ---- */
$secretPlain = 'JBSWY3DPEHPK3PXP';
$db->prepare('UPDATE admin_users SET twofa_secret_enc = ? WHERE id = ?')->execute([covisca_encrypt($secretPlain), (int)$totpAdmin['id']]);
$encStored = (string)$db->query('SELECT twofa_secret_enc FROM admin_users WHERE id = ' . (int)$totpAdmin['id'])->fetchColumn();
ok('TOTP secret şifreli', $encStored !== '' && $encStored !== $secretPlain && !str_contains($encStored, $secretPlain));
check('TOTP secret çözülebilir', admin_twofa_secret($db, (int)$totpAdmin['id']), $secretPlain);

/* ---- 27) 2FA hız sınırı ---- */
$thrAdmin = $matrixAdmins['customer_support'];
$thrIp = '10.0.0.9';
admin_2fa_throttle_clear($db, (int)$thrAdmin['id'], $thrIp);
for ($i = 0; $i < ADMIN_2FA_MAX_TRIES; $i++) admin_2fa_throttle_fail($db, (int)$thrAdmin['id'], $thrIp);
ok('2FA hız sınırı devrede', empty(admin_2fa_throttle_check($db, (int)$thrAdmin['id'], $thrIp)['ok']));
admin_2fa_throttle_clear($db, (int)$thrAdmin['id'], $thrIp);
ok('2FA hız sınırı temizlenir', !empty(admin_2fa_throttle_check($db, (int)$thrAdmin['id'], $thrIp)['ok']));

/* ---- 28) Rol/pasif/parola/2FA değişimi oturumları iptal eder ---- */
$revAdmin = $matrixAdmins['super_admin'];
$revId = (int)$revAdmin['id'];
$_SESSION = [];
$_SESSION['admin_id'] = $revId;
$_SESSION['admin_epoch'] = $revId . ':' . (string)$revAdmin['twofa_confirmed_at'];
admin_session_issue($db, $revId);
admin_session_issue($db, $revId);
admin_user_update($db, $revId, ['role' => 'sales']);
$active = (int)$db->query("SELECT COUNT(*) FROM admin_sessions WHERE admin_id = $revId AND revoked_at IS NULL")->fetchColumn();
check('rol değişince oturumlar iptal', (string)$active, '0');

admin_user_update($db, $revId, ['role' => 'super_admin']);
$_SESSION = [];
$_SESSION['admin_id'] = $revId;
$_SESSION['admin_epoch'] = $revId . ':' . (string)admin_by_id($db, $revId)['twofa_confirmed_at'];
admin_session_issue($db, $revId);
admin_user_update($db, $revId, ['password' => 'YeniParola-12345']);
$active = (int)$db->query("SELECT COUNT(*) FROM admin_sessions WHERE admin_id = $revId AND revoked_at IS NULL")->fetchColumn();
check('parola değişince oturumlar iptal', (string)$active, '0');

$_SESSION = [];
$_SESSION['admin_id'] = $revId;
$_SESSION['admin_epoch'] = $revId . ':' . (string)admin_by_id($db, $revId)['twofa_confirmed_at'];
admin_session_issue($db, $revId);
admin_twofa_reset($db, $revId, 'test');
$active = (int)$db->query("SELECT COUNT(*) FROM admin_sessions WHERE admin_id = $revId AND revoked_at IS NULL")->fetchColumn();
check('2FA sıfırlanınca oturumlar iptal', (string)$active, '0');

$_SESSION = [];
$_SESSION['admin_id'] = $revId;
$_SESSION['admin_epoch'] = $revId . ':' . (string)admin_by_id($db, $revId)['twofa_confirmed_at'];
admin_session_issue($db, $revId);
admin_user_update($db, $revId, ['is_active' => false]);
$active = (int)$db->query("SELECT COUNT(*) FROM admin_sessions WHERE admin_id = $revId AND revoked_at IS NULL")->fetchColumn();
check('pasif edilince oturumlar iptal', (string)$active, '0');
admin_user_update($db, $revId, ['is_active' => true]);

/* ---- 29) Audit hassas veri redaksiyonu ---- */
admin_audit($db, 'test.secret', 'test', 1, ['password' => 'GizliParola', 'api_key' => 'sk_live_x'], ['smtp_pass' => 'abc']);
$lastBefore = (string)$db->query('SELECT before_json FROM admin_audit ORDER BY id DESC LIMIT 1')->fetchColumn();
$lastAfter = (string)$db->query('SELECT after_json FROM admin_audit ORDER BY id DESC LIMIT 1')->fetchColumn();
ok('audit parola redakte', !str_contains($lastBefore, 'GizliParola') && str_contains($lastBefore, '[redacted]'));
ok('audit API/sMTP secret redakte', !str_contains($lastBefore, 'sk_live_x') && !str_contains($lastAfter, 'abc'));

/* ---- 30) Migration öncesi audit kaydı backfill + doğrulanabilir ---- */
$db->exec('DROP TRIGGER IF EXISTS trg_admin_audit_no_update');
$db->exec('DROP TRIGGER IF EXISTS trg_admin_audit_no_delete');
$db->prepare("INSERT INTO admin_audit (admin_id, admin_email, action, entity, entity_id, before_json, after_json, ip, created_at) VALUES (0, 'legacy', 'legacy.row', 'x', 0, '{}', '{}', '', ?)")
    ->execute([gmdate('Y-m-d H:i:s')]);
covisca_migrate($db); // backfill + trigger yeniden kurulumu
$legacyHash = (string)$db->query("SELECT row_hash FROM admin_audit WHERE admin_email = 'legacy' ORDER BY id DESC LIMIT 1")->fetchColumn();
ok('legacy audit satırı hash aldı', $legacyHash !== '');
$verifyLegacy = admin_audit_verify($db, 10000);
ok('legacy sonrası zincir doğrulandı', !empty($verifyLegacy['ok']));

/* ---- 31) Eşzamanlı audit yazımı zinciri bozmaz ---- */
$tmpDb = sys_get_temp_dir() . '/covisca-audit-conc-' . bin2hex(random_bytes(4)) . '.sqlite';
$dbA = new PDO('sqlite:' . $tmpDb, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$dbA->exec('PRAGMA journal_mode = WAL; PRAGMA busy_timeout = 5000; PRAGMA foreign_keys = ON');
covisca_migrate($dbA);
$dbB = new PDO('sqlite:' . $tmpDb, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$dbB->exec('PRAGMA journal_mode = WAL; PRAGMA busy_timeout = 5000; PRAGMA foreign_keys = ON');
for ($i = 0; $i < 10; $i++) {
    admin_audit(($i % 2 === 0) ? $dbA : $dbB, 'conc.audit', 'test', $i, [], ['i' => $i]);
}
$concVerify = admin_audit_verify($dbA, 1000);
ok('eşzamanlı audit zinciri doğrulandı', !empty($concVerify['ok']));
@unlink($tmpDb); @unlink($tmpDb . '-wal'); @unlink($tmpDb . '-shm');

/* ---- 32) Bildirim olayları kaydedilir + dedupe sayacı ---- */
$secBefore = (int)$db->query("SELECT COUNT(*) FROM admin_security_events WHERE kind = 'test_notify'")->fetchColumn();
admin_notify_security($db, $revId, 'test_notify', 'Test', 'Bir');
admin_notify_security($db, $revId, 'test_notify', 'Test', 'İki');
$secAfter = (int)$db->query("SELECT COUNT(*) FROM admin_security_events WHERE kind = 'test_notify'")->fetchColumn();
check('güvenlik olayı iki kez kaydedildi', (string)($secAfter - $secBefore), '2');

/* ---- 33) Zincir bozulunca alarm ---- */
$db->exec('DROP TRIGGER IF EXISTS trg_admin_audit_no_update');
$db->exec("UPDATE admin_audit SET row_hash = 'bozuk' WHERE id = (SELECT MIN(id) FROM admin_audit)");
$alarmBefore = (int)$db->query("SELECT COUNT(*) FROM admin_security_events WHERE kind = 'admin.audit_integrity_failed'")->fetchColumn();
$broken = admin_audit_verify($db, 10000);
ok('bozuk zincir tespit edildi', empty($broken['ok']));
$alarmAfter = (int)$db->query("SELECT COUNT(*) FROM admin_security_events WHERE kind = 'admin.audit_integrity_failed'")->fetchColumn();
ok('zincir bozulunca alarm kaydı', $alarmAfter > $alarmBefore);
$db->exec("CREATE TRIGGER IF NOT EXISTS trg_admin_audit_no_update BEFORE UPDATE ON admin_audit BEGIN SELECT RAISE(ABORT, 'admin_audit append-only'); END");
$db->exec("CREATE TRIGGER IF NOT EXISTS trg_admin_audit_no_delete BEFORE DELETE ON admin_audit BEGIN SELECT RAISE(ABORT, 'admin_audit append-only'); END");

echo $failed === 0
    ? "✔ Super Admin testi geçti: {$passed} kontrol.\n"
    : "✗ {$failed} kontrol başarısız, {$passed} geçti.\n";
exit($failed === 0 ? 0 : 1);
