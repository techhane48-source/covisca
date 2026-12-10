<?php
declare(strict_types=1);

/*
 * covisca — abonelik çekirdeği testi.
 * Planlar (DB), 7 gün deneme, deneme suistimali, durum geçişleri, süre bitişi,
 * yeniden abonelik, mağaza kotası, mağazalar arası yetki ayrımı, limitler.
 * Gerçek ödeme/SMTP kullanılmaz; izole in-memory DB.
 */

require __DIR__ . '/../lib/crypto.php';
require __DIR__ . '/../lib/db.php';
require __DIR__ . '/../lib/session.php';
require __DIR__ . '/../lib/auth.php';
require __DIR__ . '/../lib/integration.php';
require __DIR__ . '/../lib/subscription.php';

$passed = 0; $failed = 0;
function check(string $l, string $a, string $e): void {
    global $passed, $failed;
    if ($a === $e) { $passed++; } else { $failed++; fwrite(STDERR, "  ✗ {$l}: beklenen \"{$e}\", alınan \"{$a}\"\n"); }
}
function ok(string $l, bool $c): void { check($l, $c ? '1' : '0', '1'); }

$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('PRAGMA foreign_keys = ON');
covisca_migrate($db);

/* ---- 1) Planlar veritabanından gelir (hardcode değil) ---- */
$plans = sub_plans($db, false);
check('4 plan tohumlandı', (string)count($plans), '4');
ok('trial planı var', sub_plan($db, 'trial') !== null);
ok('starter planı var', sub_plan($db, 'starter') !== null);
ok('legacy planı var', sub_plan($db, 'legacy') !== null);
ok('public listede trial yok', !in_array('trial', array_column(sub_plans($db, true), 'code'), true));
$starter = sub_plan($db, 'starter');
check('başlangıç fiyatı DB değeri', (string)(float)$starter['price_monthly'], '499.9');
// Fiyat değişince kod değişmeden yansımalı
$db->prepare('UPDATE plans SET price_monthly = 749.90 WHERE code = ?')->execute(['starter']);
check('fiyat güncellenince yansır', (string)(float)sub_plan($db, 'starter')['price_monthly'], '749.9');
$db->prepare('UPDATE plans SET price_monthly = 499.90 WHERE code = ?')->execute(['starter']);

$trialFeat = sub_plan_features($db, (int)sub_plan($db, 'trial')['id']);
$starterFeat = sub_plan_features($db, (int)$starter['id']);
$proFeat = sub_plan_features($db, (int)sub_plan($db, 'pro')['id']);
ok('deneme: dashboard var', !empty($trialFeat['dashboard']));
ok('deneme: rapor yok', empty($trialFeat['reports.basic']));
ok('deneme: excel yok', empty($trialFeat['export.excel']));
ok('deneme: promosyon yok', empty($trialFeat['promo.tools']));
ok('başlangıç: rapor var', !empty($starterFeat['reports.basic']));
ok('başlangıç: ceza detayı var', !empty($starterFeat['reports.penalty_detail']));
ok('başlangıç: gelişmiş analiz yok', empty($starterFeat['reports.advanced']));
ok('pro: gelişmiş analiz var', !empty($proFeat['reports.advanced']));
ok('trial limitleri DB', sub_limit(['limits' => sub_plan_limits($db, (int)sub_plan($db, 'trial')['id']), 'active' => true], 'report_days') === 7);

/* ---- 2) Kullanıcı + mağaza ---- */
$a = (int)auth_register($db, 'a@sub.com', 'parola-1234')['id'];
$b = (int)auth_register($db, 'b@sub.com', 'parola-1234')['id'];
integration_save($db, $a, 'trendyol', '1001', 'k', 's', 'A Mağaza');
integration_save($db, $a, 'trendyol', '1002', 'k', 's', 'A Mağaza 2');
integration_save($db, $b, 'trendyol', '1001', 'k', 's', 'B Mağaza');
$checkStore = $db->query("SELECT seller_id FROM integrations WHERE user_id = $a ORDER BY id")->fetchColumn();
check('aynı kullanıcı 2 mağaza ekleyebildi', (string)(int)$db->query("SELECT COUNT(*) FROM integrations WHERE user_id = $a")->fetchColumn(), '2');
$storeA1 = (int)$db->query("SELECT id FROM integrations WHERE user_id = $a AND seller_id = '1001'")->fetchColumn();
$storeA2 = (int)$db->query("SELECT id FROM integrations WHERE user_id = $a AND seller_id = '1002'")->fetchColumn();
$storeB1 = (int)$db->query("SELECT id FROM integrations WHERE user_id = $b AND seller_id = '1001'")->fetchColumn();
ok('mağaza ID çözüldü', $storeA1 > 0 && $storeA2 > 0 && $storeB1 > 0);

/* ---- 3) Deneme başlatma ---- */
$t = sub_start_trial($db, $a, $storeA1);
ok('deneme başladı', !empty($t['ok']));
$subA1 = sub_for_integration($db, $storeA1);
check('durum trialing', (string)$subA1['status'], 'trialing');
$days = (int)round((sub_ts((string)$subA1['trial_ends_at']) - time()) / 86400);
check('deneme 7 gün', (string)$days, '7');
ok('deneme defterine yazıldı', sub_trial_used($db, 'trendyol', '1001'));
$ent = sub_entitlements_for_store($db, $a, $storeA1);
ok('deneme: panel açık', sub_can($ent, 'dashboard') && sub_can($ent, 'products') && sub_can($ent, 'orders'));
ok('deneme: rapor kapalı', !sub_can($ent, 'reports.basic'));
ok('deneme: excel kapalı', !sub_can($ent, 'export.excel'));
ok('deneme: promosyon kapalı', !sub_can($ent, 'promo.tools'));
check('deneme rapor penceresi 7 gün', (string)sub_report_days($ent), '7');
check('deneme geçmişi kaydedildi', (string)(int)$db->query("SELECT COUNT(*) FROM subscription_events WHERE subscription_id = " . (int)$subA1['id'])->fetchColumn(), '1');

/* ---- 4) Aynı mağaza, farklı hesap → deneme YOK ---- */
$tb = sub_start_trial($db, $b, $storeB1);
ok('başka hesap aynı mağazada deneme alamaz', empty($tb['ok']));
ok('suistimal mesajı', strpos((string)($tb['error'] ?? ''), 'daha önce kullanılmış') !== false);

/* ---- 5) Aynı mağazada tekrar deneme YOK ---- */
$again = sub_start_trial($db, $a, $storeA1);
ok('aynı mağazada ikinci deneme yok', empty($again['ok']));

/* ---- 6) Aynı hesap, farklı mağaza → ayrı deneme (mağaza başına hak) ---- */
$t2 = sub_start_trial($db, $a, $storeA2);
ok('2. mağaza için ayrı deneme başlar', !empty($t2['ok']));
check('2. mağaza durumu trialing', (string)sub_for_integration($db, $storeA2)['status'], 'trialing');

/* ---- 7) Ücretli aktivasyon + 2. mağaza denemesi ---- */
$act = sub_activate($db, $a, $storeA1, 'starter', 'manual', 'TEST-1');
ok('starter aktive edildi', !empty($act['ok']));
$subA1 = sub_for_integration($db, $storeA1);
check('durum active', (string)$subA1['status'], 'active');
$ent = sub_entitlements_for_store($db, $a, $storeA1);
ok('aktif: rapor açık', sub_can($ent, 'reports.basic'));
ok('aktif: excel açık', sub_can($ent, 'export.excel'));
ok('aktif: promosyon açık', sub_can($ent, 'promo.tools'));
check('aktif rapor penceresi 30', (string)sub_report_days($ent), '30');
check('starter mağaza kotası 3', (string)sub_limit($ent, 'max_stores'), '3');
// Deneme zaten kullanıldı; aynı mağazada tekrar deneme reddedilir.
ok('aktif mağazada tekrar deneme reddedilir', empty(sub_start_trial($db, $a, $storeA1)['ok']));

/* ---- 8) Durum geçiş matrisi ---- */
$badTr = sub_transition($db, (int)$subA1['id'], 'trialing', 'geri dönüş denemesi');
ok('active → trialing reddedilir', empty($badTr['ok']));
$okTr = sub_transition($db, (int)$subA1['id'], 'suspended', 'test');
ok('active → suspended izinli', !empty($okTr['ok']));
ok('suspended → trialing reddedilir', empty(sub_transition($db, (int)$subA1['id'], 'trialing')['ok']));
$back = sub_transition($db, (int)$subA1['id'], 'active', 'test geri');
ok('suspended → active izinli', !empty($back['ok']));
ok('geçersiz durum reddedilir', empty(sub_transition($db, (int)$subA1['id'], 'uydurma')['ok']));

/* ---- 9) Mağazalar arası yetki ayrımı ---- */
$ent2 = sub_entitlements_for_store($db, $a, $storeA2);
check('2. mağaza ayrı deneme', (string)$ent2['status'], 'trialing');
ok('2. mağaza raporu kapalı', !sub_can($ent2, 'reports.basic'));
ok('1. mağaza raporu açık', sub_can(sub_entitlements_for_store($db, $a, $storeA1), 'reports.basic'));
ok('başka kullanıcının mağazasına erişim yok', !sub_owns_store($db, $a, $storeB1));
$foreign = sub_entitlements_for_store($db, $a, $storeB1);
check('yabancı mağaza yetkisiz', (string)$foreign['status'], 'none');

/* ---- 10) Deneme süresi bitişi ---- */
$db->prepare('UPDATE subscriptions SET trial_ends_at = ? WHERE integration_id = ?')
    ->execute([gmdate('Y-m-d H:i:s', time() - 60), $storeA2]);
$ent2 = sub_entitlements_for_store($db, $a, $storeA2);
check('süre bitince expired', (string)$ent2['status'], 'expired');
ok('expired: rapor kapalı', !sub_can($ent2, 'reports.basic'));
ok('expired: panel kapalı', !sub_can($ent2, 'dashboard'));
check('veri silinmedi (mağaza satırı duruyor)', (string)(int)$db->query("SELECT COUNT(*) FROM integrations WHERE id = $storeA2")->fetchColumn(), '1');

/* ---- 11) Yeniden abonelik → erişim geri ---- */
$re = sub_activate($db, $a, $storeA2, 'pro', 'manual', 'TEST-2');
ok('expired → active olur', !empty($re['ok']));
$ent2 = sub_entitlements_for_store($db, $a, $storeA2);
check('yeniden aktif', (string)$ent2['status'], 'active');
ok('pro: gelişmiş analiz açık', sub_can($ent2, 'reports.advanced'));
check('pro rapor penceresi 3650', (string)sub_report_days($ent2), '3650');

/* ---- 12) Dönem bitişi → past_due → grace → expired ---- */
$db->prepare('UPDATE subscriptions SET current_period_end = ?, cancel_at_period_end = 0 WHERE integration_id = ?')
    ->execute([gmdate('Y-m-d H:i:s', time() - 60), $storeA2]);
$ent2 = sub_entitlements_for_store($db, $a, $storeA2);
check('dönem bitince past_due', (string)$ent2['status'], 'past_due');
ok('grace içinde erişim devam', sub_can($ent2, 'reports.basic'));
// grace (5 gün) de geçsin
$db->prepare('UPDATE subscriptions SET current_period_end = ? WHERE integration_id = ?')
    ->execute([gmdate('Y-m-d H:i:s', time() - 10 * 86400), $storeA2]);
$ent2 = sub_entitlements_for_store($db, $a, $storeA2);
check('grace sonrası expired', (string)$ent2['status'], 'expired');

/* ---- 13) Dönem sonunda iptal ---- */
sub_activate($db, $a, $storeA2, 'starter', 'manual', 'TEST-3');
$sub2 = sub_for_integration($db, $storeA2);
$c = sub_cancel($db, $a, (int)$sub2['id']);
ok('iptal işaretlendi', !empty($c['ok']));
check('cancel_at_period_end', (string)(int)sub_for_integration($db, $storeA2)['cancel_at_period_end'], '1');
ok('dönem içinde erişim devam', sub_can(sub_entitlements_for_store($db, $a, $storeA2), 'reports.basic'));
$db->prepare('UPDATE subscriptions SET current_period_end = ? WHERE integration_id = ?')
    ->execute([gmdate('Y-m-d H:i:s', time() - 60), $storeA2]);
$ent2 = sub_entitlements_for_store($db, $a, $storeA2);
check('iptal sonrası expired', (string)$ent2['status'], 'expired');

/* ---- 14) Mağazasız yeni kullanıcı: temel ekranlar açık ---- */
$c1 = (int)auth_register($db, 'c@sub.com', 'parola-1234')['id'];
$entC = sub_entitlements($db, $c1);
ok('mağazasız: dashboard açık', sub_can($entC, 'dashboard'));
ok('mağazasız: rapor kapalı', !sub_can($entC, 'reports.basic'));
ok('mağazasız: deneme hakkı harcanmadı', !sub_trial_used($db, 'trendyol', '9999'));

/* ---- 15) Olay defteri ---- */
$ev = sub_events($db, (int)$subA1['id'], 20);
ok('olay geçmişi var', count($ev) >= 3);

/* ---- 15b) Rapor penceresi sunucu tarafında sınırlanır ---- */
// A kullanıcısının ilk mağazası starter (30 gün)
$floor = sub_report_floor('Europe/Istanbul', $a, $db);
ok('starter rapor tabanı ~30 gün', $floor !== null && abs((time() - $floor->getTimestamp()) - 29 * 86400) < 2 * 86400);
$b2 = (int)auth_register($db, 'floor@sub.com', 'parola-1234')['id'];
integration_save($db, $b2, 'trendyol', '8888', 'k', 's', 'Floor');
$bStore = (int)$db->query("SELECT id FROM integrations WHERE user_id = $b2")->fetchColumn();
sub_start_trial($db, $b2, $bStore);
$floorTrial = sub_report_floor('Europe/Istanbul', $b2, $db);
ok('deneme rapor tabanı ~7 gün', $floorTrial !== null && abs((time() - $floorTrial->getTimestamp()) - 6 * 86400) < 2 * 86400);

/* ---- 16) Eşzamanlılık altyapısı: aynı mağazaya ikinci abonelik DB'de engelli ---- */
$dupThrew = false;
try {
    $db->exec("INSERT INTO subscriptions (user_id, integration_id, plan_id, status) VALUES ($a, $storeA1, 1, 'active')");
} catch (Throwable $e) { $dupThrew = true; }
ok('aynı mağazaya ikinci abonelik satırı engellenir', $dupThrew);

echo $failed === 0
    ? "✔ Abonelik testi geçti: {$passed} kontrol.\n"
    : "✗ {$failed} kontrol başarısız, {$passed} geçti.\n";
exit($failed === 0 ? 0 : 1);
