<?php
declare(strict_types=1);

/*
 * covisca — sunucu dayanıklılığı testi (Aşama 4, izole DB + geçici dizin).
 * Kapsam: hız sınırı (global/mağaza), backoff, mağaza senkron kilidi, dead-letter kuyruğu,
 * API metrikleri, healthz kontrolleri + kurucu bildirimi, yedekleme (VACUUM INTO),
 * şifreleme döngüsü, GERÇEK restore tatbikatı (RPO/RTO), rollback senaryosu.
 * Gerçek Trendyol API'sine istek ATILMAZ; ağ işlemleri enjekte edilmiş $get ile sınanır.
 */

require_once __DIR__ . '/../lib/crypto.php';
require_once __DIR__ . '/../lib/db.php';
require_once __DIR__ . '/../lib/env.php';
require_once __DIR__ . '/../lib/resilience.php';
require_once __DIR__ . '/../lib/admin.php';
require_once __DIR__ . '/../lib/subscription.php';
require_once __DIR__ . '/../lib/payment.php';
require_once __DIR__ . '/../lib/mail.php';
putenv('PAYMENT_PROVIDER=mock');
putenv('PAYMENT_MOCK_ENABLED=1');
putenv('PAYMENT_MOCK_SECRET=res-test-secret');
$_ENV['PAYMENT_PROVIDER'] = 'mock';
$_ENV['PAYMENT_MOCK_ENABLED'] = '1';
$_ENV['PAYMENT_MOCK_SECRET'] = 'res-test-secret';

$passed = 0; $failed = 0;
function check(string $l, string $a, string $e): void {
    global $passed, $failed;
    if ($a === $e) { $passed++; } else { $failed++; fwrite(STDERR, "  ✗ {$l}: beklenen \"{$e}\", alınan \"{$a}\"\n"); }
}
function ok(string $l, bool $c): void { check($l, $c ? '1' : '0', '1'); }

$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('PRAGMA foreign_keys = ON');
covisca_migrate($db);
resilience_migrate($db);
$GLOBALS['db'] = $db;

/* ---- 1) Hız sınırı: pencere dolması, retry_after, kapsam ayrımı ---- */
rate_setting_put($db);
function rate_setting_put(PDO $db): void {
    $db->prepare("INSERT OR REPLACE INTO system_settings (key, value, updated_at) VALUES ('rate_limit_store_per_min', '3', ?)")
       ->execute([gmdate('Y-m-d H:i:s')]);
}
ok('mağaza kapısı açık (0/3)', trendyol_rate_gate($db, 1)['ok']);
rate_record($db, 'store:1');
rate_record($db, 'store:1');
ok('mağaza kapısı açık (2/3)', trendyol_rate_gate($db, 1)['ok']);
rate_record($db, 'store:1');
$g = trendyol_rate_gate($db, 1);
check('mağaza kapısı kapalı (3/3)', (string)$g['ok'], '');
ok('retry_after > 0', (int)$g['retry_after'] > 0);
ok('global kapsam bağımsız', trendyol_rate_gate($db, 2)['ok']);
$g2 = rate_check($db, 'store:9', 2);
check('boş kapsam 0/2', (string)$g2['count'] . '/' . $g2['limit'], '0/2');

/* ---- 2) Backoff: exponential + jitter + Retry-After saygısı ---- */
$d1 = backoff_delay_ms(1, 0);
$d2 = backoff_delay_ms(2, 0);
$d3 = backoff_delay_ms(3, 0);
ok('deneme 1: 500-750 ms', $d1 >= 500 && $d1 <= 750);
ok('deneme 2: 1000-1250 ms', $d2 >= 1000 && $d2 <= 1250);
ok('deneme 3: 2000-2250 ms', $d3 >= 2000 && $d3 <= 2250);
ok('tavan 8 sn', backoff_delay_ms(10, 0) <= 8250);
ok('Retry-After 12 sn → ≥12 sn', backoff_delay_ms(1, 12) >= 12000);

$db->prepare("UPDATE system_settings SET value = '100' WHERE key = 'rate_limit_store_per_min'")->execute();

/* ---- 3) Hız kapılı fetch (enjekte edilmiş, ağ yok) ---- */
$calls = 0;
$fake = static function () use (&$calls): array {
    $calls++;
    return ['ok' => true, 'http' => 200, 'body' => ['content' => []], 'error' => ''];
};
$r = trendyol_get_throttled($db, 5, 'https://api.test', '999', 'k', 's', '/x', [], $fake);
check('enjekte çağrı tek turda başarılı', (string)$calls, '1');
check('metrik kaydı', (string)(int)$db->query('SELECT COUNT(*) FROM api_metrics WHERE scope = "store:5"')->fetchColumn(), '1');
$fail = static function () use (&$calls): array {
    $calls++;
    return ['ok' => false, 'http' => 500, 'body' => null, 'error' => 'boom'];
};
$r = trendyol_get_throttled($db, 6, 'https://api.test', '999', 'k', 's', '/y', [], $fail);
check('5xx 3 deneme → başarısız döner', (string)$r['http'], '500');
check('metrik denemeleri', (string)(int)$db->query('SELECT COUNT(*) FROM api_metrics WHERE scope = "store:6"')->fetchColumn(), '4');

/* ---- 4) Mağaza senkron kilidi ---- */
$l1 = sync_lock_acquire($db, 11, 'cron');
ok('kilit alındı', !empty($l1['ok']));
$l2 = sync_lock_acquire($db, 11, 'web');
check('ikinci kilit reddedilir', (string)(!empty($l2['ok']) ? '1' : '0'), '0');
ok('başka mağaza bağımsız', !empty(sync_lock_acquire($db, 12, 'cron')['ok']));
sync_lock_release($db, 11, (string)$l1['token']);
ok('kilit bırakıldı → yeni kilit alınır', !empty(sync_lock_acquire($db, 11, 'web')['ok']));
$db->prepare('UPDATE sync_locks SET expires_at = ? WHERE integration_id = 12')->execute([time() - 5]);
ok('süresi geçmiş kilit devralınır', !empty(sync_lock_acquire($db, 12, 'cron')['ok']));

/* ---- 5) Kuyruk: deneme, exponential, dead-letter ---- */
$attempts = [];
$r1 = job_enqueue($db, 'sync', ['integration_id' => 21], 'integration:21');
ok('iş eklendi', !empty($r1['ok']));
$r1b = job_enqueue($db, 'sync', ['integration_id' => 21], 'integration:21');
check('aynı iş dedupe', (string)($r1b['deduped'] ?? '0'), '1');
$flaky = static function (array $p) use (&$attempts): bool {
    $attempts[] = $p;
    return count($attempts) >= 2; // ilk deneme başarısız
};
$s = job_queue_process($db, 'sync', $flaky, 5);
check('1. tur: failed', (string)$s['failed'], '1');
$st = $db->query("SELECT status, attempts, next_run_at FROM job_queue WHERE kind='sync' AND dedupe_key='integration:21'")->fetch(PDO::FETCH_ASSOC);
check('attempts=1, pending', (string)$st['status'] . ':' . $st['attempts'], 'pending:1');
ok('backoff planlandı (gelecekte)', (int)$st['next_run_at'] >= time() && (int)$st['next_run_at'] <= time() + 30);
$db->prepare("UPDATE job_queue SET next_run_at = 0 WHERE dedupe_key = 'integration:21'")->execute();
$s = job_queue_process($db, 'sync', $flaky, 5);
check('2. tur: done', (string)$s['done'], '1');
check('deneme sayısı', (string)count($attempts), '2');

job_enqueue($db, 'sync', ['integration_id' => 99], 'integration:99');
$alwaysFail = static function (): bool { return false; };
for ($i = 0; $i < 6; $i++) { job_queue_process($db, 'sync', $alwaysFail, 5); $db->exec("UPDATE job_queue SET next_run_at = 0 WHERE status = 'pending'"); }
$dead = (int)$db->query("SELECT COUNT(*) FROM job_queue WHERE status = 'dead' AND dedupe_key = 'integration:99'")->fetchColumn();
ok('dead-letter oluştu', $dead >= 1);

/* ---- 6) Metrik özeti ---- */
$m = api_metrics_summary($db, 60);
check('metrik toplam', (string)$m['total'], '5');
check('429 yok', (string)$m['http_429'], '0');

$db->prepare("DELETE FROM job_queue WHERE status = 'dead'")->execute();

/* ---- 7) healthz + kurucu bildirimi ---- */
adm_seed($db);
function adm_seed(PDO $db): void {
    admin_user_create($db, 'ops-admin@covisca.com', 'OpsParola-123', 'Ops Kurucu', 'super_admin');
}
cron_heartbeat($db, 'sync', 'ok', ['test' => true]);
cron_heartbeat($db, 'backup', 'ok', ['test' => true]);
$h = ops_health($db);
check('db ok', (string)$h['checks']['db'], 'ok');
check('queue dead=0', (string)$h['checks']['queue']['dead'], '0');
check('provider configured', (string)$h['checks']['provider'], 'configured');
check('healthz ok', (string)$h['ok'], '1');
if ($h['ok'] !== true) { fwrite(STDERR, json_encode($h['checks'], JSON_UNESCAPED_UNICODE) . PHP_EOL); }
// Sorun senaryosu: dead job + stale lock → ok=false + bildirim
$db->prepare("UPDATE job_queue SET status = 'dead' WHERE dedupe_key != 'integration:21'")->execute();
$db->prepare('INSERT INTO sync_locks (integration_id, owner, expires_at) VALUES (99, "ghost", ?)')->execute([time() - 100]);
$h2 = ops_health($db);
check('sorunlu healthz ok=false', (string)$h2['ok'], '');
$notified = ops_notify_if_issues($db);
check('bildirim gönderildi', (string)($notified['notified'] ? '1' : '0'), '1');
$ev = (int)$db->query("SELECT COUNT(*) FROM admin_security_events WHERE kind = 'ops.health'")->fetchColumn();
ok('ops.health güvenlik olayı', $ev >= 1);
// Sorunları temizle → sağlıklı
$db->prepare("DELETE FROM job_queue WHERE status = 'dead'")->execute();
$db->prepare('DELETE FROM sync_locks WHERE integration_id = 99')->execute();
check('temiz healthz ok=true', (string)ops_health($db)['ok'], '1');

/* ---- 8) Yedekleme + GERÇEK restore/rollback tatbikatı (izole geçici dizin) ---- */
$dir = sys_get_temp_dir() . '/covisca-res-' . bin2hex(random_bytes(6));
putenv('COVISCA_DATA_DIR=' . $dir);
$_ENV['COVISCA_DATA_DIR'] = $dir;
mkdir($dir, 0700, true);
$livePath = $dir . '/drill.sqlite';
$pdb = new PDO('sqlite:' . $livePath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdb->exec('PRAGMA journal_mode = WAL');
covisca_migrate($pdb);
$pdb->exec("INSERT INTO plans (code, name) VALUES ('drill-marker', 'Tatbikat İşareti')");
$backupDir = $dir . '/backups';
if (!is_dir($backupDir)) mkdir($backupDir, 0700, true);
$bfile = $dir . '/backups/drill.sqlite';
$pdb->exec("VACUUM INTO '" . str_replace("'", "''", $bfile) . "'");
ok('yedek dosyası oluştu', is_file($bfile) && filesize($bfile) > 0);

// Rollback senaryosu: "deployment" veri bozması → DB dosyasını yedekten geri yükle → eski veri geri gelir
$pdb->exec("DELETE FROM plans WHERE code = 'drill-marker'");
$pdb->exec("UPDATE plans SET name = 'BOZULDU' WHERE code = 'starter'");
$livePath = $dir . '/drill.sqlite';
check('bozulma yapıldı', (string)$pdb->query("SELECT COUNT(*) FROM plans WHERE code = 'drill-marker'")->fetchColumn(), '0');
$rollbackT0 = microtime(true);
// Canlı DB kapatılır ve yedek dosyası yerine konur (gerçek rollback adımı)
$pdb = null;
unlink($livePath);
copy($bfile, $livePath);
$pdb = new PDO('sqlite:' . $livePath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdb->exec('PRAGMA journal_mode = WAL');
$rollbackSecs = round(microtime(true) - $rollbackT0, 3);
check('rollback sonrası işaret geri geldi', (string)$pdb->query("SELECT COUNT(*) FROM plans WHERE code = 'drill-marker'")->fetchColumn(), '1');
check('bozulmuş ad yok', (string)$pdb->query("SELECT COUNT(*) FROM plans WHERE name = 'BOZULDU'")->fetchColumn(), '0');
ok('rollback süresi ölçüldü (RTO < 5 sn)', $rollbackSecs < 5);

// integrity_check + RPO/RTO
$pdoVer = new PDO('sqlite:' . $bfile);
check('yedek integrity ok', (string)$pdoVer->query('PRAGMA integrity_check')->fetchColumn(), 'ok');
$rpo = max(0, time() - (int)filemtime($bfile));
ok('RPO ölçülebilir (< 1 saat)', $rpo >= 0 && $rpo < 3600);

/* ---- 9) Şifreli yedek döngüsü ---- */
putenv('COVISCA_BACKUP_KEY=drill-secret-key');
$_ENV['COVISCA_BACKUP_KEY'] = 'drill-secret-key';
$enc = $bfile . '.enc';
$rawKey = hash('sha256', 'drill-secret-key', true);
$plain = (string)file_get_contents($bfile);
$iv = random_bytes(12);
$tag = '';
$cipher = openssl_encrypt($plain, 'aes-256-gcm', $rawKey, OPENSSL_RAW_DATA, $iv, $tag);
file_put_contents($enc, 'CVB1' . $iv . $tag . $cipher);
$dec = $dir . '/backups/drill-dec.sqlite';
$raw2 = (string)file_get_contents($enc);
$decrypted = openssl_decrypt(substr($raw2, 32), 'aes-256-gcm', $rawKey, OPENSSL_RAW_DATA, substr($raw2, 4, 12), substr($raw2, 16, 16));
file_put_contents($dec, (string)$decrypted);
$pdoEnc = new PDO('sqlite:' . $dec);
check('şifreli yedek çözülüp açıldı', (string)$pdoEnc->query("SELECT COUNT(*) FROM plans WHERE code = 'drill-marker'")->fetchColumn(), '1');
ok('şifreli dosya düz metin değil', substr((string)file_get_contents($enc), 0, 4) === 'CVB1' && !str_contains((string)file_get_contents($enc), 'Tatbikat İşareti'));
putenv('COVISCA_BACKUP_KEY=');

/* ---- 10) Kuyruk dedupe + metrikler admin panelde sorgulanabilir ---- */
$counts = job_queue_counts($db);
ok('kuyruk sayacı tam', isset($counts['pending'], $counts['dead'], $counts['done']));
$m2 = api_metrics_summary($db, 1440);
check('geniş pencere toplam', (string)$m2['total'], '5');

echo $failed === 0
    ? "✔ Dayanıklılık testi geçti: {$passed} kontrol.\n"
    : "✗ {$failed} kontrol başarısız, {$passed} geçti.\n";
exit($failed === 0 ? 0 : 1);
