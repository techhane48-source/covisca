<?php
declare(strict_types=1);

/*
 * covisca — güvenlik regresyon testi.
 * Kapsam: brute-force sınırı, kayıt sınırı, tek entegrasyon kısıtı,
 * CLI betik koruması, yükleme boyutu sınırı.
 */

require __DIR__ . '/../lib/crypto.php';
require __DIR__ . '/../lib/db.php';
require __DIR__ . '/../lib/throttle.php';
require __DIR__ . '/../lib/integration.php';
require __DIR__ . '/../lib/xlsx.php';

$passed = 0; $failed = 0;
function check(string $l, string $a, string $e): void {
    global $passed, $failed;
    if ($a === $e) { $passed++; } else { $failed++; fwrite(STDERR, "  ✗ {$l}: beklenen \"{$e}\", alınan \"{$a}\"\n"); }
}
function ok(string $l, bool $c): void { check($l, $c ? '1' : '0', '1'); }

$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('PRAGMA foreign_keys = ON');
covisca_migrate($db);

/* 1) Giriş denemesi sınırı */
$email = 'kurban@covisca.com';
$ip = '203.0.113.9';
ok('başlangıçta giriş serbest', !empty(login_throttle_check($db, $email, $ip)['ok']));
for ($i = 0; $i < 9; $i++) login_throttle_fail($db, $email, $ip);
ok('9 hatadan sonra hâlâ serbest', !empty(login_throttle_check($db, $email, $ip)['ok']));
login_throttle_fail($db, $email, $ip);
$blocked = login_throttle_check($db, $email, $ip);
ok('10 hatadan sonra kilit', empty($blocked['ok']));
ok('kilit mesajı', strpos((string)($blocked['error'] ?? ''), 'Çok fazla') !== false);
login_throttle_clear($db, $email, $ip);
ok('başarılı giriş kilidi kaldırır', !empty(login_throttle_check($db, $email, $ip)['ok']));

/* 2) Aynı IP'den farklı e-postalarla deneme de sınırlanır */
$ip2 = '198.51.100.7';
for ($i = 0; $i < 30; $i++) login_throttle_fail($db, 'farkli' . $i . '@x.com', $ip2);
ok('IP bazlı limit uygulanır', empty(login_throttle_check($db, 'yeni@x.com', $ip2)['ok']));

/* 3) Kayıt sınırı (IP başına saatte 5) */
$ip3 = '192.0.2.44';
for ($i = 0; $i < 5; $i++) register_throttle_record($db, $ip3);
ok('5 kayıttan sonra kayıt engellenir', empty(register_throttle_check($db, $ip3)['ok']));
ok('başka IP etkilenmez', !empty(register_throttle_check($db, '192.0.2.45')['ok']));

/* 4) Mağaza tekilliği: aynı satıcı mükerrer olamaz, farklı mağaza eklenebilir */
$db->exec("INSERT INTO users (email, password_hash) VALUES ('ent@covisca.com', 'x')");
$uid = (int)$db->lastInsertId();
$okSave = integration_save($db, $uid, 'trendyol', '111', 'k', 's');
ok('ilk entegrasyon kaydı', !empty($okSave['ok']));
$dupThrew = false;
try {
    $db->exec("INSERT INTO integrations (user_id, marketplace, seller_id, api_key_enc, api_secret_enc) VALUES ($uid, 'trendyol', '111', 'k2', 's2')");
} catch (Throwable $e) {
    $dupThrew = true;
}
ok('aynı mağaza DB seviyesinde reddedilir', $dupThrew);

$second = integration_save($db, $uid, 'trendyol', '222', 'k4', 's4');
ok('farklı mağaza eklenebilir', !empty($second['ok']));
check('iki mağaza satırı', (string)(int)$db->query("SELECT COUNT(*) FROM integrations WHERE user_id = $uid")->fetchColumn(), '2');

$upd = integration_save($db, $uid, 'trendyol', '333', 'k3', 's3');
ok('yeni mağaza upsert ile eklenir', !empty($upd['ok']));
$again = integration_save($db, $uid, 'trendyol', '333', 'k5', 's5');
check('aynı mağaza güncellenir (yeni satır açmaz)', (string)(int)$again['id'], (string)(int)$upd['id']);

/* 5) CLI betikleri web erişimine kapalı */$root = dirname(__DIR__);
$unguarded = [];
foreach (glob($root . '/*.php') as $f) {
    $src = (string)file_get_contents($f);
    if (!str_contains($src, "PHP_SAPI !== 'cli'")) $unguarded[] = basename($f);
}
check('korumasız CLI betiği yok', implode(',', $unguarded), '');

/* 6) Büyük dosya yükleme sınırı */
$tmp = sys_get_temp_dir() . '/covisca-big-' . bin2hex(random_bytes(3)) . '.xlsx';
$fp = fopen($tmp, 'wb');
fseek($fp, 21 * 1024 * 1024);
fwrite($fp, 'x');
fclose($fp);
$threw = false;
try { xlsx_read_rows($tmp); } catch (Throwable $e) { $threw = strpos($e->getMessage(), 'çok büyük') !== false; }
@unlink($tmp);
ok('20 MB üstü dosya reddedilir', $threw);

/* 7) Şifre sıfırlama token'ı tahmin edilemez ve DB'de düz değil */
require_once __DIR__ . '/../lib/verify.php';
$req = reset_request($db, 'ent@covisca.com', '192.0.2.1');
$token = (string)($req['mail']['token'] ?? '');
ok('token 64 hex', preg_match('/^[a-f0-9]{64}$/', $token) === 1);
check('token düz metin saklanmaz', (string)(int)$db->query('SELECT COUNT(*) FROM password_resets WHERE token_hash = ' . $db->quote($token))->fetchColumn(), '0');

/* 8) SSRF koruması: özel/ayrılmış adresler reddedilir, genel IP kabul */
require_once __DIR__ . '/../lib/feed.php';
ok('127.0.0.1 reddedilir', empty(feed_url_guard('http://127.0.0.1/feed.xml')['ok']));
ok('169.254.169.254 reddedilir', empty(feed_url_guard('http://169.254.169.254/latest/meta-data')['ok']));
ok('localhost reddedilir', empty(feed_url_guard('http://localhost/feed.xml')['ok']));
ok('10.0.0.0/8 reddedilir', empty(feed_url_guard('http://10.1.2.3/feed.xml')['ok']));
ok('192.168/16 reddedilir', empty(feed_url_guard('http://192.168.1.5/feed.xml')['ok']));
ok('file:// reddedilir', empty(feed_url_guard('file:///etc/passwd')['ok']));
ok('*.internal reddedilir', empty(feed_url_guard('http://db.internal/feed.xml')['ok']));
$pub = feed_url_guard('https://93.184.216.34/feed.xml');
ok('genel IP kabul edilir', !empty($pub['ok']) && (int)$pub['port'] === 443);

echo $failed === 0
    ? "✔ PHP güvenlik testi geçti: {$passed} kontrol.\n"
    : "✗ {$failed} kontrol başarısız, {$passed} geçti.\n";
exit($failed === 0 ? 0 : 1);
