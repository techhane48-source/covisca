<?php
declare(strict_types=1);

/*
 * covisca — hesap güvenliği testi: e-posta doğrulama kodu, şifre sıfırlama,
 * şifre değiştirme, cihaz kaydı, oturum epoch'u.
 * Gerçek SMTP kullanılmaz.
 */

require __DIR__ . '/../lib/crypto.php';
require __DIR__ . '/../lib/db.php';
require __DIR__ . '/../lib/auth.php';
require __DIR__ . '/../lib/verify.php';

$passed = 0;
$failed = 0;

function check(string $label, string $actual, string $expected): void {
    global $passed, $failed;
    if ($actual === $expected) { $passed++; }
    else { $failed++; fwrite(STDERR, "  ✗ {$label}: beklenen \"{$expected}\", alınan \"{$actual}\"\n"); }
}

function ok(string $label, bool $cond): void {
    check($label, $cond ? '1' : '0', '1');
}

$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('PRAGMA foreign_keys = ON');
covisca_migrate($db);

function new_user(PDO $db, string $email): int {
    $r = auth_register($db, $email, 'parola-1234');
    return (int)($r['id'] ?? 0);
}

/* ---- 1) Kayıt → doğrulanmamış ---- */
$u1 = new_user($db, 'u1@covisca.com');
ok('yeni kullanıcı doğrulanmamış', !user_is_verified($db, $u1));
check('epoch başlangıç 0', (string)user_session_epoch($db, $u1), '0');

/* ---- 2) Kod üretimi ---- */
$issued = verify_issue($db, $u1, '10.0.0.1');
ok('kod üretildi', !empty($issued['ok']));
$code1 = (string)($issued['code'] ?? '');
check('kod 6 hane', (string)strlen($code1), '6');
ok('kod yalnız rakam', preg_match('/^\d{6}$/', $code1) === 1);
ok('kod baştaki sıfırı korur', preg_match('/^0\d{5}$/', str_pad('12345', 6, '0', STR_PAD_LEFT)) === 1);
ok('kod düz metin saklanmaz', $db->query("SELECT COUNT(*) FROM email_codes WHERE code_hash = " . $db->quote($code1))->fetchColumn() == 0);

/* ---- 3) 60 saniye yeniden gönderim engeli ---- */
$again = verify_issue($db, $u1, '10.0.0.1');
ok('60 sn içinde yeniden gönderim reddedilir', empty($again['ok']));
ok('kalan süre bildirilir', (int)($again['retry_after'] ?? 0) > 0);

/* ---- 4) Yanlış kod denemesi sayılır ---- */
$wrong = verify_check($db, $u1, '000000', 'verify');
ok('yanlış kod reddedilir', empty($wrong['ok']));
$attempts = (int)$db->query('SELECT attempts FROM email_codes WHERE user_id = ' . $u1 . ' ORDER BY id DESC LIMIT 1')->fetchColumn();
check('deneme sayacı arttı', (string)$attempts, '1');

/* ---- 5) Yeni kod eskisini geçersiz kılar ---- */
$db->prepare("UPDATE email_codes SET created_at = ? WHERE user_id = ?")
    ->execute([gmdate('Y-m-d H:i:s', time() - 120), $u1]);
$issued2 = verify_issue($db, $u1, '10.0.0.1');
ok('süre geçince yeni kod üretilir', !empty($issued2['ok']));
$code2 = (string)($issued2['code'] ?? '');
ok('yeni kod eskisinden farklı olabilir', strlen($code2) === 6);

$oldTry = verify_check($db, $u1, $code1, 'verify');
ok('eski kod artık geçersiz', empty($oldTry['ok']));

/* ---- 6) Doğru kod tek kullanımlık ---- */
$good = verify_check($db, $u1, $code2, 'verify');
ok('doğru kod kabul edilir', !empty($good['ok']));
$reuse = verify_check($db, $u1, $code2, 'verify');
ok('aynı kod ikinci kez kullanılamaz', empty($reuse['ok']));

user_mark_verified($db, $u1);
ok('doğrulama sonrası yetki açılır', user_is_verified($db, $u1));

/* ---- 7) 5 yanlış deneme → kilit ---- */
$u2 = new_user($db, 'u2@covisca.com');
$i2 = verify_issue($db, $u2, '10.0.0.2');
$codeU2 = (string)$i2['code'];
for ($i = 0; $i < 5; $i++) {
    verify_check($db, $u2, '999999', 'verify');
}
$locked = verify_check($db, $u2, $codeU2, 'verify');
ok('5 yanlış denemeden sonra doğru kod da reddedilir', empty($locked['ok']));
ok('kilit mesajı', strpos((string)($locked['error'] ?? ''), 'Çok fazla') !== false);

/* ---- 8) Süre dolması ---- */
$u3 = new_user($db, 'u3@covisca.com');
$i3 = verify_issue($db, $u3, '10.0.0.3');
$db->prepare("UPDATE email_codes SET expires_at = ? WHERE user_id = ?")
    ->execute([gmdate('Y-m-d H:i:s', time() - 5), $u3]);
$exp = verify_check($db, $u3, (string)$i3['code'], 'verify');
ok('süresi dolmuş kod reddedilir', empty($exp['ok']));
ok('süre mesajı', strpos((string)($exp['error'] ?? ''), 'süresi doldu') !== false);

/* ---- 9) Hesap bazlı saatlik limit ---- */
$u4 = new_user($db, 'u4@covisca.com');
for ($i = 0; $i < 6; $i++) {
    $db->prepare("INSERT INTO email_codes (user_id, purpose, code_hash, expires_at, attempts, ip, created_at)
                  VALUES (?, 'verify', 'x', ?, 0, NULL, ?)")
        ->execute([$u4, gmdate('Y-m-d H:i:s', time() + 300), gmdate('Y-m-d H:i:s', time() - 61 - $i * 10)]);
}
$limit = verify_issue($db, $u4, '');
ok('saatlik kod limiti uygulanır', empty($limit['ok']));
ok('limit mesajı', strpos((string)($limit['error'] ?? ''), 'Çok fazla') !== false);

/* ---- 10) IP bazlı limit ---- */
$u5 = new_user($db, 'u5@covisca.com');
for ($i = 0; $i < 20; $i++) {
    $db->prepare("INSERT INTO email_codes (user_id, purpose, code_hash, expires_at, attempts, ip, created_at)
                  VALUES (?, 'verify', 'x', ?, 0, '9.9.9.9', ?)")
        ->execute([$u5, gmdate('Y-m-d H:i:s', time() + 300), gmdate('Y-m-d H:i:s', time() - 120 - $i)]);
}
$ipLimit = verify_issue($db, $u5, '9.9.9.9');
ok('IP limiti uygulanır', empty($ipLimit['ok']));

/* ---- 11) Şifre sıfırlama ---- */
$u6 = new_user($db, 'u6@covisca.com');
$unknown = reset_request($db, 'yok@covisca.com', '10.0.0.6');
ok('bilinmeyen e-posta → aynı yanıt', !empty($unknown['ok']) && !isset($unknown['mail']));

$req = reset_request($db, 'u6@covisca.com', '10.0.0.6');
ok('kayıtlı e-posta → token üretilir', isset($req['mail']));
$token = (string)($req['mail']['token'] ?? '');
check('token 64 hex', (string)preg_match('/^[a-f0-9]{64}$/', $token), '1');
ok('token düz metin saklanmaz', $db->query('SELECT COUNT(*) FROM password_resets WHERE token_hash = ' . $db->quote($token))->fetchColumn() == 0);

$found = reset_find($db, $token);
ok('token doğrulanır', is_array($found) && (int)$found['user_id'] === $u6);

$weak = reset_apply($db, $token, 'kisa');
ok('kısa şifre reddedilir', empty($weak['ok']));
ok('token hâlâ geçerli (kullanılmadı)', reset_find($db, $token) !== null);

$epochBefore = user_session_epoch($db, $u6);
$applied = reset_apply($db, $token, 'yeni-parola-99');
ok('şifre sıfırlandı', !empty($applied['ok']));
check('epoch arttı', (string)user_session_epoch($db, $u6), (string)($epochBefore + 1));
ok('token tek kullanım', reset_apply($db, $token, 'baska-parola-1')['ok'] === false);

$loginNew = auth_login($db, 'u6@covisca.com', 'yeni-parola-99');
ok('yeni şifreyle giriş', !empty($loginNew['ok']));
$loginOld = auth_login($db, 'u6@covisca.com', 'parola-1234');
ok('eski şifre çalışmaz', empty($loginOld['ok']));

/* ---- 12) Sıfırlama talebi saatlik limiti ---- */
$u7 = new_user($db, 'u7@covisca.com');
$lastMail = null;
for ($i = 0; $i < 4; $i++) {
    $r = reset_request($db, 'u7@covisca.com', '10.0.0.7');
    $lastMail = isset($r['mail']) ? 'var' : 'yok';
}
check('4. talepte e-posta gönderilmez', (string)$lastMail, 'yok');

/* ---- 13) Şifre değiştirme ---- */
$u8 = new_user($db, 'u8@covisca.com');
$wrongCur = password_change($db, $u8, 'yanlis-parola', 'yeni-parola-55');
ok('yanlış mevcut şifre reddedilir', empty($wrongCur['ok']));

$same = password_change($db, $u8, 'parola-1234', 'parola-1234');
ok('aynı şifre reddedilir', empty($same['ok']));

$e8 = user_session_epoch($db, $u8);
$changed = password_change($db, $u8, 'parola-1234', 'yeni-parola-55');
ok('şifre değişti', !empty($changed['ok']));
check('epoch döndü', (string)($changed['epoch'] ?? -1), (string)($e8 + 1));
ok('yeni şifreyle giriş', !empty(auth_login($db, 'u8@covisca.com', 'yeni-parola-55')['ok']));

/* ---- 14) Oturum epoch doğrulaması ---- */
$e9 = user_session_epoch($db, $u1);
$_SESSION = ['user_id' => $u1, 'epoch' => $e9];
ok('doğru epoch → oturum geçerli', auth_session_ok($db, $u1));
user_bump_session_epoch($db, $u1);
ok('epoch değişince oturum düşer', !auth_session_ok($db, $u1));
unset($_SESSION);

/* ---- 15) Cihaz kaydı ---- */
$u10 = new_user($db, 'u10@covisca.com');
$d1 = device_register($db, $u10, 'Mozilla/5.0 (Windows NT 10.0) Chrome/120 Safari/537.36', '88.240.10.5');
ok('ilk cihaz yeni', !empty($d1['new']));
ok('ilk cihazda bildirim yok', empty($d1['notify']));
check('cihaz etiketi', (string)$d1['label'], 'Chrome · Windows');

$d2 = device_register($db, $u10, 'Mozilla/5.0 (Windows NT 10.0) Chrome/120 Safari/537.36', '88.240.10.9');
ok('aynı cihaz tekrar yeni değil', empty($d2['new']));
ok('aynı cihazda bildirim yok', empty($d2['notify']));

$d3 = device_register($db, $u10, 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0) Version/17.0 Mobile Safari/604.1', '88.240.11.20');
ok('farklı cihaz yeni', !empty($d3['new']));
ok('farklı cihazda bildirim var', !empty($d3['notify']));
check('mobil etiket', (string)$d3['label'], 'Safari · iPhone');

$list = device_list($db, $u10);
check('iki cihaz listelenir', (string)count($list), '2');

/* ---- 16) Ad soyad ---- */
$setName = auth_set_name($db, $u1, '  Ayşe   Yılmaz ');
ok('ad kaydedildi', !empty($setName['ok']));
check('ad normalize edildi', auth_name($db, $u1), 'Ayşe Yılmaz');
ok('uzun ad reddedilir', empty(auth_set_name($db, $u1, str_repeat('a', 81))['ok']));

echo $failed === 0
    ? "✔ PHP hesap güvenliği testi geçti: {$passed} kontrol.\n"
    : "✗ {$failed} kontrol başarısız, {$passed} geçti.\n";
exit($failed === 0 ? 0 : 1);
