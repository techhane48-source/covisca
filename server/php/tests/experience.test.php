<?php
declare(strict_types=1);

/*
 * covisca — müşteri deneyimi testi (Aşama 3, izole DB).
 * Kapsam: hukuki sürümler/taslak bayrağı, açık rıza kayıtları, pazarlama izni (varsayılan kapalı),
 * veri dışa aktarma izolasyonu, hesap silme talebi (otomatik ödeme iptali + anonimleştirme + yasal saklama),
 * müşteri destek akışı + admin bildirimi, public yardım merkezi, duyuru hedefleme, onboarding gerçek-veri adımları.
 */

require_once __DIR__ . '/../lib/crypto.php';
require_once __DIR__ . '/../lib/db.php';
require_once __DIR__ . '/../lib/session.php';
require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/../lib/integration.php';
require_once __DIR__ . '/../lib/handlers.php';
require_once __DIR__ . '/../lib/verify.php';
require_once __DIR__ . '/../lib/mail.php';
require_once __DIR__ . '/../lib/mail_events.php';
require_once __DIR__ . '/../lib/subscription.php';
require_once __DIR__ . '/../lib/billing.php';
require_once __DIR__ . '/../lib/admin.php';
require_once __DIR__ . '/../lib/experience.php';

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
$GLOBALS['db'] = $db;

/* ---- 1) Şema: rıza tablosu, hukuki taslak sürümleri, yardım içerikleri ---- */
ok('consents tablosu var', (int)$db->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='consents'")->fetchColumn() === 1);
foreach (COVISCA_LEGAL_KINDS as $k) {
    $row = legal_current($db, $k);
    ok("hukuki taslak yürürlükte: {$k}", $row !== null && (int)$row['is_current'] === 1 && legal_is_draft($row));
}
ok('yardım içerikleri tohumlandı', (int)$db->query('SELECT COUNT(*) FROM help_articles')->fetchColumn() >= 3);
ok('yardım: Trendyol API rehberi var', help_article_public($db, 'trendyol-api-nasil-alinir') !== null);
$u0 = (int)$db->query("SELECT COUNT(*) FROM pragma_table_info('users') WHERE name = 'marketing_consent'")->fetchColumn();
check('users.marketing_consent kolonu', (string)$u0, '1');

/* ---- 2) Kayıt → rıza kayıtları + pazarlama kapalı ---- */
$reg = handle_register($db, ['email' => 'exp-a@covisca.com', 'password' => 'parola-1234', 'name' => 'Ayla Kar']);
ok('kayıt başarılı', !empty($reg['ok']));
$uidA = (int)$reg['id'];
$consA = consents_of($db, $uidA);
check('kayıtta ' . (string)(count(COVISCA_LEGAL_KINDS) - 1) . ' rıza (refund hariç)', (string)count($consA), (string)(count(COVISCA_LEGAL_KINDS) - 1));
ok('rıza sürümü kayıtlı', (string)($consA[0]['version'] ?? '') !== '' && str_contains((string)($consA[0]['version'] ?? ''), 'draft'));
ok('pazarlama izni varsayılan kapalı', !marketing_consent($db, $uidA));
marketing_consent_set($db, $uidA, true);
ok('pazarlama izni açılabilir', marketing_consent($db, $uidA));
marketing_consent_set($db, $uidA, false);
ok('pazarlama izni kapatılabilir', !marketing_consent($db, $uidA));

/* ---- 3) Hukuki sürüm yönetimi: taslak → onaylı → yeni sürüm → yeni rıza ---- */
$r = admin_legal_save($db, 'terms', '2027-01', 'Onaylı kullanım koşulları.', true);
ok('yeni sürüm kaydedildi', !empty($r['ok']));
ok('yeni sürüm taslak değil', !legal_is_draft($db->query("SELECT * FROM legal_versions WHERE kind='terms' AND version='2027-01'")->fetch(PDO::FETCH_ASSOC)));
admin_legal_set_current($db, (int)$db->query("SELECT id FROM legal_versions WHERE kind='terms' AND version='2027-01'")->fetchColumn());
consents_record($db, $uidA, 'terms', 'accept');
$termsCons = $db->prepare("SELECT version FROM consents WHERE user_id = ? AND kind = 'terms' ORDER BY id DESC LIMIT 1");
$termsCons->execute([$uidA]);
check('yeni sürüm kabulü kaydedildi', (string)$termsCons->fetchColumn(), '2027-01');
ok('geçersiz tür reddedilir', empty(admin_legal_save($db, 'unknown', '1', 'x')['ok']));

/* ---- 4) Veri dışa aktarma: yalnız kendi verisi, hassas alanlar hariç ---- */
$sA = integration_save($db, $uidA, 'trendyol', '900100', 'kA', 'sA', 'Mağaza A');
$storeA = (int)$sA['id'];
$regB = handle_register($db, ['email' => 'exp-b@covisca.com', 'password' => 'parola-1234', 'name' => 'Bora K']);
$uidB = (int)$regB['id'];
integration_save($db, $uidB, 'trendyol', '900200', 'kB', 'sB', 'Mağaza B');
$db->prepare('INSERT INTO orders (user_id, marketplace, order_number, package_id, status, sale, order_date) VALUES (?, "trendyol", "ORD-1", "p1", "Completed", 100, ?)')
   ->execute([$uidB, gmdate('Y-m-d H:i:s')]);
$exp = account_data_export($db, $uidA);
check('export hesabı', (string)$exp['account']['email'], 'exp-a@covisca.com');
ok('export parola hash içermiyor', !array_key_exists('password_hash', $exp['account']));
ok('export API şifresi içermiyor', !array_key_exists('api_secret_enc', $exp['stores'][0] ?? []));
check('export başkasının siparişi yok', (string)($exp['orders']['summary'] ?? '-1'), '0');
$expB = account_data_export($db, $uidB);
check('export B sipariş özeti', (string)$expB['orders']['summary'], '1');
ok('export rızalar içeriyor', count($expB['consents']) >= 4);

/* ---- 5) Hesap silme talebi ---- */
sub_activate($db, $uidA, $storeA, 'starter', 'manual', 'T1');
$subA = sub_for_integration($db, $storeA);
check('abonelik active', (string)$subA['status'], 'active');
// Yasal saklama testi için finans kaydı (mock sağlayıcı kimliğiyle, izole DB — gerçek ödeme değildir).
$db->prepare("INSERT OR IGNORE INTO payments (user_id, integration_id, subscription_id, provider, provider_payment_id, kind, amount, currency, status, price_snapshot, contract_version, created_at, updated_at)
              VALUES (?, ?, ?, 'mock', 'exp-pay-1', 'first', 499.9, 'TRY', 'paid', '{}', '', ?, ?)")
    ->execute([$uidA, $storeA, (int)$subA['id'], gmdate('Y-m-d H:i:s'), gmdate('Y-m-d H:i:s')]);
$req = account_deletion_request($db, $uidA, 'deneme', 'user');
ok('silme talebi oluştu', !empty($req['ok']));
$subAfter = sub_for_integration($db, $storeA);
check('otomatik yenileme durduruldu', (string)$subAfter['cancel_at_period_end'], '1');
check('abonelik durumu korunur (dönem sonuna kadar erişim)', (string)$subAfter['status'], 'active');
$dup = account_deletion_request($db, $uidA, '', 'user');
ok('ikinci talep reddedilir', empty($dup['ok']));
$cancel = account_deletion_cancel($db, $uidA);
ok('talep iptal edilebilir', !empty($cancel['ok']));
check('iptal sonrası yenileme geri açılır', (string)sub_for_integration($db, $storeA)['cancel_at_period_end'], '0');
$req2 = account_deletion_request($db, $uidA, 'kesin', 'user');
ok('yeni talep yeniden oluşur', !empty($req2['ok']));

/* ---- 6) Vadesi gelen silme talebinin işlenmesi (anonimleştirme + finans saklama) ---- */
$db->prepare('UPDATE account_deletions SET scheduled_at = ? WHERE user_id = ?')->execute([gmdate('Y-m-d H:i:s', time() - 10), $uidA]);
$res = account_deletions_process($db);
check('silme işlendi', (string)$res['purged'], '1');
$row = $db->prepare('SELECT email, marketing_consent, session_epoch FROM users WHERE id = ?');
$row->execute([$uidA]);
$u = $row->fetch(PDO::FETCH_ASSOC);
ok('e-posta anonimleşti', str_contains((string)$u['email'], 'deleted-') && str_contains((string)$u['email'], 'anonymized.invalid'));
check('pazarlama izni sıfırlandı', (string)$u['marketing_consent'], '0');
ok('oturum epoch arttı (tüm oturumlar geçersiz)', (int)$u['session_epoch'] >= 1);
$keys = $db->prepare('SELECT api_key_enc, api_secret_enc, status FROM integrations WHERE id = ?');
$keys->execute([$storeA]);
$ik = $keys->fetch(PDO::FETCH_ASSOC);
check('API anahtarları imha edildi', (string)$ik['api_key_enc'] . (string)$ik['api_secret_enc'], '');
check('entegrasyon silindi işareti', (string)$ik['status'], 'deleted');
$fin = $db->prepare('SELECT COUNT(*) FROM payments WHERE user_id = ?');
$fin->execute([$uidA]);
ok('finans kayıtları yasal saklama için korunur', (int)$fin->fetchColumn() >= 1);
$purged = $db->prepare('SELECT purged_at FROM account_deletions WHERE user_id = ? ORDER BY id DESC LIMIT 1');
$purged->execute([$uidA]);
check('talep purged işaretlendi', (string)($purged->fetchColumn() !== false ? '1' : '0'), '1');

/* ---- 7) Müşteri destek akışı + admin bildirimi ---- */
$regC = handle_register($db, ['email' => 'exp-c@covisca.com', 'password' => 'parola-1234', 'name' => 'Cem D']);
$uidC = (int)$regC['id'];
$admR = admin_user_create($db, 'exp-admin@covisca.com', 'AdminParola-123', 'Den Yönetici', 'super_admin');
$admId = (int)$admR['id'];
$t = support_ticket_create($db, $uidC, 'Siparişlerim görünmüyor', 'İlk senkronizasyondan sonra sipariş listesi boş.', 'high');
ok('talep oluştu', !empty($t['ok']));
$tid = (int)$t['id'];
$tickets = support_tickets_for_user($db, $uidC);
check('talep listesi', (string)count($tickets), '1');
$ev = $db->prepare("SELECT COUNT(*) FROM admin_security_events WHERE kind = 'support.new_ticket'");
$ev->execute();
ok('admin bildirimi kaydedildi', (int)$ev->fetchColumn() >= 1);
ok('başkasının talebine erişim yok', empty(support_ticket_reply_user($db, $tid, $uidA + 99999, 'x')['ok']) && !support_ticket_reply_user($db, $tid, (int)$regB['id'], 'x')['ok']);
$rep = admin_ticket_reply($db, $tid, $admId, 'Senkronizasyonu yeniden tetikledik, kontrol eder misiniz?');
ok('admin yanıtı kabul', !empty($rep['ok']));
$tRow = $db->query("SELECT status, first_response_at FROM support_tickets WHERE id = {$tid}")->fetch(PDO::FETCH_ASSOC);
check('talep answered', (string)$tRow['status'], 'answered');
ok('ilk yanıt zamanı işlendi', (string)$tRow['first_response_at'] !== '');
$ur = support_ticket_reply_user($db, $tid, $uidC, 'Teşekkürler, şimdi görünüyor.');
ok('müşteri tekrar yanıt yazabilir', !empty($ur['ok']));
check('yanıt sonrası tekrar open', (string)$db->query("SELECT status FROM support_tickets WHERE id = {$tid}")->fetchColumn(), 'open');
admin_ticket_set_status($db, $tid, 'closed');
check('kapalı talebe müşteri yanıtı red', (string)(support_ticket_reply_user($db, $tid, $uidC, 'test')['ok'] ? '1' : '0'), '0');
ok('kısa mesaj red', empty(support_ticket_create($db, $uidC, '', 'x')['ok']));
ok('uzun mesaj red', empty(support_ticket_create($db, $uidC, 'a', str_repeat('x', 5001))['ok']));

/* ---- 8) Public yardım merkezi + duyuru hedefleme ---- */
$helps = help_articles_public($db);
ok('public yardım listesi', count($helps) >= 3);
ok('yayınlanmamış yazı gizli', help_article_public($db, 'yok-boyle-slug') === null);
admin_announcement_create($db, 'Genel duyuru', 'Herkes için.', 'all', true);
admin_announcement_create($db, 'Ücretli duyuru', 'Paid için.', 'paid', true);
admin_announcement_create($db, 'Taslak', 'Yayında değil.', 'all', false);
$subD = sub_start_trial($db, $uidB, (int)$db->query('SELECT id FROM integrations WHERE user_id = ' . $uidB . ' LIMIT 1')->fetchColumn());
$annsTrial = announcements_for($db, $uidB);
check('deneme kullanıcısı: genel + trial', (string)count(array_filter($annsTrial, static fn($a) => (int)$a['is_published'] === 1)), '1');
sub_activate($db, $uidB, (int)$db->query('SELECT id FROM integrations WHERE user_id = ' . $uidB . ' LIMIT 1')->fetchColumn(), 'starter', 'manual', 'T');
$annsPaid = announcements_for($db, $uidB);
ok('paid kullanıcı paid duyuruyu görür', count($annsPaid) >= 2);
ok('taslak duyuru hiçbir yerde', !in_array('Taslak', array_column($annsPaid, 'title'), true));

/* ---- 9) Onboarding: ilerleme tamamen gerçek veriden ---- */
$regE = handle_register($db, ['email' => 'exp-e@covisca.com', 'password' => 'parola-1234', 'name' => 'Ege F']);
$uidE = (int)$regE['id'];
$st0 = onboarding_state($db, $uidE);
check('yeni kullanıcı ilerleme 0', (string)$st0['progress'], '0');
ok('adım sayısı 5', count($st0['steps']) === 5);
$sE = integration_save($db, $uidE, 'trendyol', '900300', 'kE', 'sE', 'Mağaza E');
$db->prepare('UPDATE integrations SET status = "ok", last_sync_at = ? WHERE id = ?')
   ->execute([gmdate('Y-m-d H:i:s'), (int)$sE['id']]);
$st1 = onboarding_state($db, $uidE);
$doneKeys = array_column(array_filter($st1['steps'], static fn($s) => (bool)$s['done']), 'key');
ok('mağaza adımı tamam', in_array('store', $doneKeys, true));
ok('senkron adımı tamam (last_sync_at)', in_array('sync', $doneKeys, true));
$db->prepare('INSERT INTO orders (user_id, marketplace, order_number, package_id, status, sale, order_date) VALUES (?, "trendyol", "ORD-9", "p9", "Completed", 250, ?)')
   ->execute([$uidE, gmdate('Y-m-d H:i:s')]);
$st2 = onboarding_state($db, $uidE);
check('2 adım yapıldı → %40', (string)$st2['progress'], '40');
$db->prepare('INSERT INTO products (user_id, marketplace, barcode, name, price, cost, updated_at) VALUES (?, "trendyol", "111", "Ürün", 200, 120, ?)')
   ->execute([$uidE, gmdate('Y-m-d H:i:s')]);
$st3 = onboarding_state($db, $uidE);
check('4 adım → %80', (string)$st3['progress'], '80');
ok('ilk kâr raporu adımı hazır', in_array('report', array_column(array_filter($st3['steps'], static fn($s) => (bool)$s['done']), 'key'), true));
sub_start_trial($db, $uidE, (int)$sE['id']);
$st4 = onboarding_state($db, $uidE);
check('deneme bitişi görünür', (string)(($st4['trial']['trial_ends_at'] ?? '') !== '' ? '1' : '0'), '1');
ok('hata önerisi: 401 → yetki', str_contains(onboarding_advice('HTTP 401 Unauthorized'), 'yetki'));
ok('hata önerisi: 429 → hız sınırı', str_contains(onboarding_advice('HTTP 429 rate limit'), 'hız'));
check('hatasız durumda öneri yok', (string)onboarding_advice(''), '');

/* ---- 10) Public fiyatlandırma verisi (DB'den) ---- */
$plans = $db->query('SELECT code, price_monthly FROM plans WHERE is_public = 1 AND is_active = 1 AND price_monthly > 0 ORDER BY sort_order, id')->fetchAll(PDO::FETCH_ASSOC);
check('public planlar sadece ücretli', (string)implode(',', array_column($plans, 'code')), 'starter,pro');
check('starter fiyatı DB kaynaklı', (string)(float)$plans[0]['price_monthly'], '499.9');

echo $failed === 0
    ? "✔ Müşteri deneyimi testi geçti: {$passed} kontrol.\n"
    : "✗ {$failed} kontrol başarısız, {$passed} geçti.\n";
exit($failed === 0 ? 0 : 1);
