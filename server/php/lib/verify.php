<?php
declare(strict_types=1);

/*
 * covisca — hesap güvenliği: e-posta doğrulama, şifre sıfırlama, cihaz kaydı.
 *
 * Kurallar (talimat):
 *   - 6 haneli, baştaki sıfırlar korunur, tek kullanımlık, 5 dakika
 *   - en fazla 5 yanlış deneme, yeniden gönderimde en az 60 saniye
 *   - yeni kod eskisini geçersiz kılar; kodlar HMAC ile saklanır, loglanmaz
 *   - şifre sıfırlama token'ı 32 bayt, 30 dakika, yalnız SHA-256 özeti saklanır
 *   - doğrulanmamış hesap panele giremez
 */

require_once __DIR__ . '/crypto.php';

const VERIFY_CODE_TTL = 300;        // 5 dakika
const VERIFY_MAX_ATTEMPTS = 5;
const VERIFY_RESEND_SECONDS = 60;
const VERIFY_USER_HOURLY_LIMIT = 6;
const VERIFY_IP_HOURLY_LIMIT = 20;
const RESET_TTL = 1800;             // 30 dakika
const RESET_USER_HOURLY_LIMIT = 3;
const RESET_IP_HOURLY_LIMIT = 10;

/** UTC zaman damgası ("Y-m-d H:i:s"). */
function verify_now(): string {
    return gmdate('Y-m-d H:i:s');
}

/** UTC metnini epoch'a çevirir. */
function verify_ts(string $utc): int {
    try {
        return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->getTimestamp();
    } catch (Throwable $e) {
        return 0;
    }
}

/* ---- Kullanıcı doğrulama durumu ---- */

function user_is_verified(PDO $db, int $userId): bool {
    $st = $db->prepare('SELECT email_verified_at FROM users WHERE id = ?');
    $st->execute([$userId]);
    $v = $st->fetchColumn();
    return is_string($v) && $v !== '';
}

function user_session_epoch(PDO $db, int $userId): int {
    $st = $db->prepare('SELECT session_epoch FROM users WHERE id = ?');
    $st->execute([$userId]);
    return (int)($st->fetchColumn() ?: 0);
}

/** Tüm oturumları geçersiz kılar (şifre değişimi / sıfırlama sonrası). */
function user_bump_session_epoch(PDO $db, int $userId): int {
    $db->prepare('UPDATE users SET session_epoch = session_epoch + 1 WHERE id = ?')->execute([$userId]);
    return user_session_epoch($db, $userId);
}

function user_mark_verified(PDO $db, int $userId): void {
    $db->prepare("UPDATE users SET email_verified_at = COALESCE(NULLIF(email_verified_at, ''), ?) WHERE id = ?")
        ->execute([verify_now(), $userId]);
}

/** Oturumdaki epoch hâlâ geçerli mi? */
function auth_session_ok(PDO $db, int $userId): bool {
    $epoch = (int)($_SESSION['epoch'] ?? -1);
    return $epoch === user_session_epoch($db, $userId);
}

/* ---- Doğrulama kodu ---- */

/** Kod özeti (HMAC; kod düz metin saklanmaz). */
function verify_code_hash(string $code): string {
    return hash_hmac('sha256', 'email-code|' . $code, covisca_enc_key());
}

/** Son kodun üzerinden geçen saniye (yoksa büyük değer). */
function verify_seconds_since_last(PDO $db, int $userId, string $purpose = 'verify'): int {
    $st = $db->prepare('SELECT created_at FROM email_codes WHERE user_id = ? AND purpose = ? ORDER BY id DESC LIMIT 1');
    $st->execute([$userId, $purpose]);
    $last = $st->fetchColumn();
    if (!is_string($last) || $last === '') return PHP_INT_MAX;
    return max(0, time() - verify_ts($last));
}

/**
 * Yeni doğrulama kodu üretir (eskisini geçersiz kılar).
 * @return array{ok:bool, code?:string, error?:string, retry_after?:int}
 */
function verify_issue(PDO $db, int $userId, string $ip = '', string $purpose = 'verify'): array {
    $since = verify_seconds_since_last($db, $userId, $purpose);
    if ($since < VERIFY_RESEND_SECONDS) {
        return ['ok' => false, 'error' => 'Yeni kod için ' . (VERIFY_RESEND_SECONDS - $since) . ' saniye bekleyin.',
                'retry_after' => VERIFY_RESEND_SECONDS - $since];
    }

    // Hesap bazlı saatlik limit
    $st = $db->prepare("SELECT COUNT(*) FROM email_codes WHERE user_id = ? AND purpose = ? AND created_at >= ?");
    $st->execute([$userId, $purpose, gmdate('Y-m-d H:i:s', time() - 3600)]);
    if ((int)$st->fetchColumn() >= VERIFY_USER_HOURLY_LIMIT) {
        return ['ok' => false, 'error' => 'Çok fazla kod istendi. Bir süre sonra tekrar deneyin.', 'retry_after' => 3600];
    }

    // IP bazlı saatlik limit (kötüye kullanım)
    if ($ip !== '') {
        $st = $db->prepare("SELECT COUNT(*) FROM email_codes WHERE ip = ? AND created_at >= ?");
        $st->execute([$ip, gmdate('Y-m-d H:i:s', time() - 3600)]);
        if ((int)$st->fetchColumn() >= VERIFY_IP_HOURLY_LIMIT) {
            return ['ok' => false, 'error' => 'Çok fazla deneme yapıldı. Daha sonra tekrar deneyin.', 'retry_after' => 3600];
        }
    }

    // Yeni kod eskisini geçersiz kılar.
    $db->prepare("UPDATE email_codes SET used_at = ? WHERE user_id = ? AND purpose = ? AND used_at IS NULL")
        ->execute([verify_now(), $userId, $purpose]);

    $code = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $db->prepare(
        "INSERT INTO email_codes (user_id, purpose, code_hash, expires_at, attempts, ip, created_at)
         VALUES (?, ?, ?, ?, 0, ?, ?)"
    )->execute([
        $userId,
        $purpose,
        verify_code_hash($code),
        gmdate('Y-m-d H:i:s', time() + VERIFY_CODE_TTL),
        $ip !== '' ? $ip : null,
        verify_now(),
    ]);

    return ['ok' => true, 'code' => $code];
}

/**
 * Kodu doğrular. Başarılıysa kod tek kullanımlık olarak tüketilir.
 * @return array{ok:bool, error?:string}
 */
function verify_check(PDO $db, int $userId, string $code, string $purpose = 'verify'): array {
    $code = preg_replace('/\D/', '', $code) ?? '';
    if ($code === '') return ['ok' => false, 'error' => 'Doğrulama kodunu girin.'];

    $st = $db->prepare(
        'SELECT id, code_hash, expires_at, attempts FROM email_codes
         WHERE user_id = ? AND purpose = ? AND used_at IS NULL ORDER BY id DESC LIMIT 1'
    );
    $st->execute([$userId, $purpose]);
    $row = $st->fetch(PDO::FETCH_ASSOC);

    if (!$row) return ['ok' => false, 'error' => 'Aktif kod bulunamadı. Yeni kod isteyin.'];

    if (verify_ts((string)$row['expires_at']) < time()) {
        return ['ok' => false, 'error' => 'Kodun süresi doldu. Yeni kod isteyin.'];
    }
    if ((int)$row['attempts'] >= VERIFY_MAX_ATTEMPTS) {
        return ['ok' => false, 'error' => 'Çok fazla yanlış deneme. Yeni kod isteyin.'];
    }

    if (!hash_equals((string)$row['code_hash'], verify_code_hash($code))) {
        // Deneme sayacı atomik artırılır.
        $db->prepare('UPDATE email_codes SET attempts = attempts + 1 WHERE id = ? AND used_at IS NULL')
            ->execute([(int)$row['id']]);
        $left = max(0, VERIFY_MAX_ATTEMPTS - ((int)$row['attempts'] + 1));
        return ['ok' => false, 'error' => 'Kod hatalı. Kalan deneme: ' . $left];
    }

    // Tek kullanımlık: atomik tüketim.
    $claim = $db->prepare('UPDATE email_codes SET used_at = ? WHERE id = ? AND used_at IS NULL');
    $claim->execute([verify_now(), (int)$row['id']]);
    if ($claim->rowCount() !== 1) {
        return ['ok' => false, 'error' => 'Bu kod zaten kullanıldı. Yeni kod isteyin.'];
    }

    return ['ok' => true];
}

/* ---- Şifre sıfırlama ---- */

/**
 * Sıfırlama talebi. Hesabın var olup olmadığını ASLA sızdırmaz.
 * Dönen 'mail' yalnızca gönderim için kullanılır, kullanıcıya gösterilmez.
 *
 * @return array{ok:true, mail?:array{user_id:int, email:string, token:string}}
 */
function reset_request(PDO $db, string $email, string $ip = ''): array {
    $email = mb_strtolower(trim($email));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) return ['ok' => true];

    if ($ip !== '') {
        $st = $db->prepare('SELECT COUNT(*) FROM password_resets WHERE ip = ? AND created_at >= ?');
        $st->execute([$ip, gmdate('Y-m-d H:i:s', time() - 3600)]);
        if ((int)$st->fetchColumn() >= RESET_IP_HOURLY_LIMIT) return ['ok' => true];
    }

    $st = $db->prepare('SELECT id, email FROM users WHERE email = ?');
    $st->execute([$email]);
    $user = $st->fetch(PDO::FETCH_ASSOC);
    if (!$user) return ['ok' => true];

    $userId = (int)$user['id'];

    $st = $db->prepare('SELECT COUNT(*) FROM password_resets WHERE user_id = ? AND created_at >= ?');
    $st->execute([$userId, gmdate('Y-m-d H:i:s', time() - 3600)]);
    if ((int)$st->fetchColumn() >= RESET_USER_HOURLY_LIMIT) return ['ok' => true];

    // Önceki token'lar geçersiz.
    $db->prepare('UPDATE password_resets SET used_at = ? WHERE user_id = ? AND used_at IS NULL')
        ->execute([verify_now(), $userId]);

    $token = bin2hex(random_bytes(32));
    $db->prepare(
        'INSERT INTO password_resets (user_id, token_hash, expires_at, ip, created_at) VALUES (?, ?, ?, ?, ?)'
    )->execute([
        $userId,
        hash('sha256', $token),
        gmdate('Y-m-d H:i:s', time() + RESET_TTL),
        $ip !== '' ? $ip : null,
        verify_now(),
    ]);

    return ['ok' => true, 'mail' => ['user_id' => $userId, 'email' => (string)$user['email'], 'token' => $token]];
}

/**
 * Geçerli token kaydı (kullanılmamış + süresi dolmamış).
 * @return array{id:int, user_id:int, email:string}|null
 */
function reset_find(PDO $db, string $token): ?array {
    $token = trim($token);
    if ($token === '' || !preg_match('/^[a-f0-9]{64}$/i', $token)) return null;

    $st = $db->prepare(
        'SELECT r.id, r.user_id, r.expires_at, u.email
         FROM password_resets r JOIN users u ON u.id = r.user_id
         WHERE r.token_hash = ? AND r.used_at IS NULL ORDER BY r.id DESC LIMIT 1'
    );
    $st->execute([hash('sha256', $token)]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) return null;
    if (verify_ts((string)$row['expires_at']) < time()) return null;

    return ['id' => (int)$row['id'], 'user_id' => (int)$row['user_id'], 'email' => (string)$row['email']];
}

/**
 * Yeni şifreyi uygular; token tek kullanımlık, tüm oturumlar iptal edilir.
 * @return array{ok:bool, user_id?:int, error?:string}
 */
function reset_apply(PDO $db, string $token, string $newPassword): array {
    if (strlen($newPassword) < 8) {
        return ['ok' => false, 'error' => 'Yeni şifre en az 8 karakter olmalı.'];
    }

    $row = reset_find($db, $token);
    if ($row === null) {
        return ['ok' => false, 'error' => 'Bağlantı geçersiz veya süresi dolmuş. Yeni talep oluşturun.'];
    }

    $claim = $db->prepare('UPDATE password_resets SET used_at = ? WHERE id = ? AND used_at IS NULL');
    $claim->execute([verify_now(), $row['id']]);
    if ($claim->rowCount() !== 1) {
        return ['ok' => false, 'error' => 'Bu bağlantı zaten kullanıldı. Yeni talep oluşturun.'];
    }

    $db->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
        ->execute([password_hash($newPassword, PASSWORD_DEFAULT), $row['user_id']]);

    // Aynı kullanıcının diğer token'ları da geçersiz.
    $db->prepare('UPDATE password_resets SET used_at = ? WHERE user_id = ? AND used_at IS NULL')
        ->execute([verify_now(), $row['user_id']]);

    // Tüm açık oturumlar düşer.
    user_bump_session_epoch($db, $row['user_id']);

    return ['ok' => true, 'user_id' => $row['user_id']];
}

/** Şifre değiştirme (mevcut şifre doğrulanır). */
function password_change(PDO $db, int $userId, string $current, string $new): array {
    if (strlen($new) < 8) {
        return ['ok' => false, 'error' => 'Yeni şifre en az 8 karakter olmalı.'];
    }
    $st = $db->prepare('SELECT password_hash FROM users WHERE id = ?');
    $st->execute([$userId]);
    $hash = (string)($st->fetchColumn() ?: '');
    if ($hash === '' || !password_verify($current, $hash)) {
        return ['ok' => false, 'error' => 'Mevcut şifre hatalı.'];
    }
    if (password_verify($new, $hash)) {
        return ['ok' => false, 'error' => 'Yeni şifre mevcut şifreyle aynı olamaz.'];
    }

    $db->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
        ->execute([password_hash($new, PASSWORD_DEFAULT), $userId]);
    $epoch = user_bump_session_epoch($db, $userId);

    return ['ok' => true, 'epoch' => $epoch];
}

/* ---- Cihaz kaydı ---- */

/** IP'yi cihaz ayırt etmek için kabalaştırır (dinamik IP gürültüsünü azaltır). */
function device_ip_prefix(string $ip): string {
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        $p = explode('.', $ip);
        return $p[0] . '.' . $p[1] . '.' . $p[2] . '.0';
    }
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
        $p = explode(':', $ip);
        return implode(':', array_slice($p, 0, 4));
    }
    return '';
}

/** User-Agent → okunabilir cihaz etiketi ("Chrome · Windows"). */
function device_label(string $ua): string {
    $ua = trim($ua);

    $browser = 'Bilinmeyen tarayıcı';
    foreach ([
        'Edg/' => 'Edge',
        'OPR/' => 'Opera',
        'SamsungBrowser/' => 'Samsung Internet',
        'Firefox/' => 'Firefox',
        'Chrome/' => 'Chrome',
        'Safari/' => 'Safari',
    ] as $needle => $name) {
        if (stripos($ua, $needle) !== false) { $browser = $name; break; }
    }

    $os = 'Bilinmeyen cihaz';
    foreach ([
        'iPhone' => 'iPhone',
        'iPad' => 'iPad',
        'Android' => 'Android',
        'Windows' => 'Windows',
        'Mac OS X' => 'macOS',
        'Linux' => 'Linux',
    ] as $needle => $name) {
        if (stripos($ua, $needle) !== false) { $os = $name; break; }
    }

    if ($ua === '') return 'Bilinmeyen cihaz';
    return $browser . ' · ' . $os;
}

/**
 * Oturum açan cihazı kaydeder.
 * @return array{new:bool, notify:bool, label:string}
 */
function device_register(PDO $db, int $userId, string $ua, string $ip): array {
    $label = device_label($ua);
    $key = hash('sha256', mb_substr($ua, 0, 300) . '|' . device_ip_prefix($ip));

    $st = $db->prepare('SELECT COUNT(*) FROM login_devices WHERE user_id = ?');
    $st->execute([$userId]);
    $knownCount = (int)$st->fetchColumn();

    $st = $db->prepare('SELECT id FROM login_devices WHERE user_id = ? AND device_key = ?');
    $st->execute([$userId, $key]);
    $existing = $st->fetchColumn();

    if ($existing !== false) {
        $db->prepare('UPDATE login_devices SET last_seen = ?, ip = ?, device_label = ? WHERE id = ?')
            ->execute([verify_now(), $ip !== '' ? $ip : null, $label, (int)$existing]);
        return ['new' => false, 'notify' => false, 'label' => $label];
    }

    $db->prepare(
        'INSERT INTO login_devices (user_id, device_key, device_label, ip, first_seen, last_seen)
         VALUES (?, ?, ?, ?, ?, ?)'
    )->execute([$userId, $key, $label, $ip !== '' ? $ip : null, verify_now(), verify_now()]);

    // İlk cihaz kayıt cihazıdır; "yeni cihaz" e-postası gönderilmez.
    return ['new' => true, 'notify' => $knownCount > 0, 'label' => $label];
}

/** Kullanıcının son görülen cihazları. */
function device_list(PDO $db, int $userId, int $limit = 10): array {
    $st = $db->prepare('SELECT device_label, ip, first_seen, last_seen FROM login_devices WHERE user_id = ? ORDER BY last_seen DESC LIMIT ' . max(1, min(50, $limit)));
    $st->execute([$userId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** İstemci IP'si (proxy başlıkları sınırlı güvenle). */
function verify_client_ip(): string {
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    if ($ip === '') return '';
    return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '';
}
