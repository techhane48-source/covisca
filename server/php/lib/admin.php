<?php
declare(strict_types=1);

/*
 * covisca — Super Admin çekirdeği.
 *
 * Müşteri panelinden TAMAMEN ayrıdır:
 *   - Ayrı oturum çerezi (covisca_admin)
 *   - Ayrı kimlik tablosu (admin_users) + rol/izin (admin_role_permissions)
 *   - Zorunlu TOTP 2FA
 *   - Kritik işlemlerde yeniden kimlik doğrulama (10 dk pencere)
 *   - Değişmez denetim kaydı (admin_audit)
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/crypto.php';
require_once __DIR__ . '/env.php';

const ADMIN_ROLES = [
    'super_admin' => 'Super Admin',
    'tech_support' => 'Teknik Destek',
    'customer_support' => 'Müşteri Destek',
    'sales' => 'Satış',
];

const ADMIN_REAUTH_TTL = 600;
const ADMIN_IDLE_TTL = 900;      // 15 dk
const ADMIN_ABSOLUTE_TTL = 28800; // 8 saat
const ADMIN_MAX_SESSIONS = 5;      // aynı anda en fazla aktif oturum
const ADMIN_2FA_MAX_TRIES = 5;     // 15 dk içinde en fazla başarısız 2FA
const ADMIN_NOTIFY_DEDUPE = 300;   // aynı olay için e-posta bombardımanı koruması (sn)

/* ---- Oturum ---- */

function admin_session_start(): void {
    if (session_status() === PHP_SESSION_NONE) {
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        session_name('covisca_admin');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.use_strict_mode', '1');
        session_start([
            'cookie_httponly' => true,
            'cookie_samesite' => 'Lax',
            'cookie_secure' => $https,
            'use_strict_mode' => true,
            'use_only_cookies' => true,
            'cookie_lifetime' => 0,
        ]);
    }
}

function admin_now(): string { return gmdate('Y-m-d H:i:s'); }
function admin_now_ts(): int { return time(); }

function admin_client_ip(): string {
    if (function_exists('verify_client_ip')) return (string)verify_client_ip();
    return (string)($_SERVER['REMOTE_ADDR'] ?? '');
}

function admin_ua(): string {
    $ua = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
    return mb_substr($ua, 0, 255);
}

function admin_session_issue(PDO $db, int $adminId): string {
    $sid = bin2hex(random_bytes(32));
    $now = admin_now();
    $abs = gmdate('Y-m-d H:i:s', admin_now_ts() + ADMIN_ABSOLUTE_TTL);
    $db->prepare('INSERT INTO admin_sessions (id, admin_id, created_at, last_seen_at, absolute_expires_at, ip, user_agent) VALUES (?, ?, ?, ?, ?, ?, ?)')
        ->execute([$sid, $adminId, $now, $now, $abs, admin_client_ip(), admin_ua()]);
    // Süresi geçmiş oturumları temizle ve eşzamanlı oturum sınırını uygula.
    $db->prepare('UPDATE admin_sessions SET revoked_at = ?, revoke_reason = ? WHERE admin_id = ? AND revoked_at IS NULL AND absolute_expires_at <= ?')
        ->execute([$now, 'expired', $adminId, $now]);
    $st = $db->prepare('SELECT id FROM admin_sessions WHERE admin_id = ? AND revoked_at IS NULL ORDER BY created_at DESC, rowid DESC');
    $st->execute([$adminId]);
    $active = $st->fetchAll(PDO::FETCH_COLUMN);
    if (count($active) > ADMIN_MAX_SESSIONS) {
        $extra = array_slice($active, ADMIN_MAX_SESSIONS);
        $rev = $db->prepare('UPDATE admin_sessions SET revoked_at = ?, revoke_reason = ? WHERE id = ? AND revoked_at IS NULL');
        foreach ($extra as $oldSid) {
            $rev->execute([$now, 'max_sessions', (string)$oldSid]);
        }
    }
    $_SESSION['admin_sid'] = $sid;
    $_SESSION['admin_last_seen'] = admin_now_ts();
    $_SESSION['admin_abs_expires'] = admin_now_ts() + ADMIN_ABSOLUTE_TTL;
    return $sid;
}

function admin_session_touch(PDO $db, array $admin): bool {
    admin_session_start();
    $nowTs = admin_now_ts();
    $abs = (int)($_SESSION['admin_abs_expires'] ?? 0);
    $last = (int)($_SESSION['admin_last_seen'] ?? 0);
    if ($abs <= 0 || $last <= 0) return false; // eski/eksik oturum
    if ($nowTs > $abs) return false;
    if (($nowTs - $last) > ADMIN_IDLE_TTL) return false;
    $_SESSION['admin_last_seen'] = $nowTs;

    $sid = (string)($_SESSION['admin_sid'] ?? '');
    if ($sid !== '') {
        $st = $db->prepare('SELECT revoked_at, absolute_expires_at FROM admin_sessions WHERE id = ? AND admin_id = ? LIMIT 1');
        $st->execute([$sid, (int)$admin['id']]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) return false;
        if (!empty($row['revoked_at'])) return false;
        $absDb = strtotime((string)$row['absolute_expires_at'] . ' UTC');
        if ($absDb === false || $nowTs > $absDb) return false;
        $db->prepare('UPDATE admin_sessions SET last_seen_at = ?, ip = ?, user_agent = ? WHERE id = ?')
            ->execute([admin_now(), admin_client_ip(), admin_ua(), $sid]);
    }
    return true;
}

function admin_session_revoke(PDO $db, string $sid, string $reason = 'logout'): void {
    $db->prepare('UPDATE admin_sessions SET revoked_at = ?, revoke_reason = ? WHERE id = ? AND revoked_at IS NULL')
        ->execute([admin_now(), mb_substr($reason, 0, 60), $sid]);
}

function admin_session_revoke_all(PDO $db, int $adminId, string $reason = 'revoke_all', string $exceptSid = ''): int {
    if ($exceptSid !== '') {
        $st = $db->prepare('UPDATE admin_sessions SET revoked_at = ?, revoke_reason = ? WHERE admin_id = ? AND revoked_at IS NULL AND id <> ?');
        $st->execute([admin_now(), mb_substr($reason, 0, 60), $adminId, $exceptSid]);
    } else {
        $st = $db->prepare('UPDATE admin_sessions SET revoked_at = ?, revoke_reason = ? WHERE admin_id = ? AND revoked_at IS NULL');
        $st->execute([admin_now(), mb_substr($reason, 0, 60), $adminId]);
    }
    return $st->rowCount();
}

function admin_sessions_list(PDO $db, int $adminId): array {
    $st = $db->prepare('SELECT id, created_at, last_seen_at, absolute_expires_at, ip, user_agent, revoked_at, revoke_reason FROM admin_sessions WHERE admin_id = ? ORDER BY last_seen_at DESC LIMIT 50');
    $st->execute([$adminId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

function admin_csrf_token(): string {
    admin_session_start();
    if (empty($_SESSION['admin_csrf'])) $_SESSION['admin_csrf'] = bin2hex(random_bytes(16));
    return $_SESSION['admin_csrf'];
}

function admin_csrf_valid(?string $token): bool {
    admin_session_start();
    return is_string($token) && $token !== '' && !empty($_SESSION['admin_csrf'])
        && hash_equals($_SESSION['admin_csrf'], $token);
}

function admin_csrf_field(): string {
    return '<input type="hidden" name="_csrf" value="' . htmlspecialchars(admin_csrf_token(), ENT_QUOTES, 'UTF-8') . '">';
}

/* ---- 2FA (TOTP, RFC 6238) ---- */

function admin_base32_encode(string $data): string {
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $bits = '';
    foreach (str_split($data) as $ch) $bits .= str_pad(decbin(ord($ch)), 8, '0', STR_PAD_LEFT);
    $out = '';
    foreach (str_split($bits, 5) as $chunk) {
        $out .= $alphabet[bindec(str_pad($chunk, 5, '0', STR_PAD_RIGHT))];
    }
    return $out;
}

function admin_base32_decode(string $b32): string {
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $b32 = strtoupper(preg_replace('/[^A-Z2-7]/i', '', $b32) ?? '');
    $bits = '';
    foreach (str_split($b32) as $ch) {
        $pos = strpos($alphabet, $ch);
        if ($pos === false) continue;
        $bits .= str_pad(decbin($pos), 5, '0', STR_PAD_LEFT);
    }
    $out = '';
    foreach (str_split($bits, 8) as $byte) {
        if (strlen($byte) < 8) break;
        $out .= chr(bindec($byte));
    }
    return $out;
}

function admin_totp_code(string $secretB32, ?int $time = null, int $digits = 6, int $period = 30): string {
    $key = admin_base32_decode($secretB32);
    if ($key === '') return '';
    $counter = intdiv($time ?? time(), $period);
    $bin = pack('N*', 0) . pack('N*', $counter);
    $hash = hash_hmac('sha1', $bin, $key, true);
    $offset = ord($hash[19]) & 0x0f;
    $part = substr($hash, $offset, 4);
    $value = unpack('N', $part)[1] & 0x7fffffff;
    return str_pad((string)($value % (10 ** $digits)), $digits, '0', STR_PAD_LEFT);
}

function admin_totp_step(?int $time = null, int $period = 30): int {
    return intdiv($time ?? time(), $period);
}

function admin_totp_verify(string $secretB32, string $code, ?int &$matchedStep = null): bool {
    $code = preg_replace('/\D/', '', $code) ?? '';
    if (strlen($code) !== 6) return false;
    $now = time();
    for ($w = -1; $w <= 1; $w++) {
        $step = admin_totp_step($now + $w * 30);
        $expected = admin_totp_code($secretB32, $now + $w * 30);
        if ($expected !== '' && hash_equals($expected, $code)) {
            $matchedStep = $step;
            return true;
        }
    }
    return false;
}

/** TOTP replay engeli: aynı step bir kez kullanılabilir. */
function admin_totp_claim(PDO $db, int $adminId, int $step): bool {
    try {
        $db->prepare('INSERT INTO admin_totp_used (admin_id, step, used_at) VALUES (?, ?, ?)')
            ->execute([$adminId, $step, admin_now()]);
        // eski kayıtları temizle (7 gün)
        $db->prepare('DELETE FROM admin_totp_used WHERE used_at < ?')->execute([gmdate('Y-m-d H:i:s', time() - 7 * 86400)]);
        return true;
    } catch (Throwable $e) {
        return false; // UNIQUE ihlali = replay
    }
}

/* ---- Kurtarma kodları (tek kullanımlık, hashli) ---- */

function admin_recovery_generate(PDO $db, int $adminId, int $count = 10): array {
    $db->prepare('DELETE FROM admin_recovery_codes WHERE admin_id = ? AND used_at IS NULL')->execute([$adminId]);
    $out = [];
    $ins = $db->prepare('INSERT INTO admin_recovery_codes (admin_id, code_hash, created_at) VALUES (?, ?, ?)');
    for ($i = 0; $i < $count; $i++) {
        $plain = strtoupper(rtrim(strtr(base64_encode(random_bytes(8)), '+/', 'AB'), '='));
        $plain = substr($plain, 0, 4) . '-' . substr($plain, 4, 4) . '-' . substr($plain, 8, 4);
        $out[] = $plain;
        $ins->execute([$adminId, password_hash($plain, PASSWORD_DEFAULT), admin_now()]);
    }
    admin_audit($db, 'admin.recovery_generated', 'admin', $adminId);
    return $out;
}

function admin_recovery_verify(PDO $db, int $adminId, string $code): bool {
    $code = strtoupper(trim($code));
    if ($code === '') return false;
    $st = $db->prepare('SELECT id, code_hash FROM admin_recovery_codes WHERE admin_id = ? AND used_at IS NULL ORDER BY id');
    $st->execute([$adminId]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if (password_verify($code, (string)$row['code_hash'])) {
            $up = $db->prepare('UPDATE admin_recovery_codes SET used_at = ? WHERE id = ? AND used_at IS NULL');
            $up->execute([admin_now(), (int)$row['id']]);
            if ($up->rowCount() === 1) {
                admin_audit($db, 'admin.recovery_used', 'admin', $adminId);
                return true;
            }
        }
    }
    return false;
}

function admin_recovery_remaining(PDO $db, int $adminId): int {
    $st = $db->prepare('SELECT COUNT(*) FROM admin_recovery_codes WHERE admin_id = ? AND used_at IS NULL');
    $st->execute([$adminId]);
    return (int)$st->fetchColumn();
}

function admin_twofa_secret(PDO $db, int $adminId): string {
    $st = $db->prepare('SELECT twofa_secret_enc FROM admin_users WHERE id = ?');
    $st->execute([$adminId]);
    $enc = (string)($st->fetchColumn() ?: '');
    if ($enc === '') return '';
    try { return covisca_decrypt($enc); } catch (Throwable $e) { return ''; }
}

/* ---- Kimlik ---- */

function admin_by_id(PDO $db, int $id): ?array {
    $st = $db->prepare('SELECT * FROM admin_users WHERE id = ? LIMIT 1');
    $st->execute([$id]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

function admin_by_email(PDO $db, string $email): ?array {
    $st = $db->prepare('SELECT * FROM admin_users WHERE email = ? LIMIT 1');
    $st->execute([mb_strtolower(trim($email))]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** Deneme sınırı (müşteri girişinden ayrı kind). */
function admin_throttle_check(PDO $db, string $email, string $ip): array {
    $since = gmdate('Y-m-d H:i:s', time() - 900);
    $st = $db->prepare("SELECT COUNT(*) FROM auth_throttle WHERE kind = 'admin_login' AND ident = ? AND ip = ? AND created_at >= ?");
    $st->execute([mb_strtolower($email), $ip, $since]);
    if ((int)$st->fetchColumn() >= 10) return ['ok' => false, 'error' => 'Çok fazla başarısız deneme. 15 dakika sonra tekrar deneyin.'];
    return ['ok' => true];
}

function admin_throttle_fail(PDO $db, string $email, string $ip): void {
    $db->prepare("INSERT INTO auth_throttle (kind, ident, ip, created_at) VALUES ('admin_login', ?, ?, ?)")
        ->execute([mb_strtolower($email), $ip, gmdate('Y-m-d H:i:s')]);
}

function admin_throttle_clear(PDO $db, string $email, string $ip): void {
    $db->prepare("DELETE FROM auth_throttle WHERE kind = 'admin_login' AND ident = ? AND ip = ?")
        ->execute([mb_strtolower($email), $ip]);
}

/** 2FA / kurtarma kodu denemeleri için hız sınırı (admin + IP). */
function admin_2fa_throttle_check(PDO $db, int $adminId, string $ip): array {
    $since = gmdate('Y-m-d H:i:s', time() - 900);
    $st = $db->prepare("SELECT COUNT(*) FROM auth_throttle WHERE kind = 'admin_2fa' AND ident = ? AND ip = ? AND created_at >= ?");
    $st->execute([(string)$adminId, $ip, $since]);
    if ((int)$st->fetchColumn() >= ADMIN_2FA_MAX_TRIES) {
        return ['ok' => false, 'error' => 'Çok fazla hatalı doğrulama. 15 dakika sonra tekrar deneyin.'];
    }
    return ['ok' => true];
}

function admin_2fa_throttle_fail(PDO $db, int $adminId, string $ip): void {
    $db->prepare("INSERT INTO auth_throttle (kind, ident, ip, created_at) VALUES ('admin_2fa', ?, ?, ?)")
        ->execute([(string)$adminId, $ip, gmdate('Y-m-d H:i:s')]);
}

function admin_2fa_throttle_clear(PDO $db, int $adminId, string $ip): void {
    $db->prepare("DELETE FROM auth_throttle WHERE kind = 'admin_2fa' AND ident = ? AND ip = ?")
        ->execute([(string)$adminId, $ip]);
}

/** Adım 1: e-posta + parola. 2FA gerekiyorsa pending döner. */
function admin_login(PDO $db, string $email, string $password, string $ip): array {
    $thr = admin_throttle_check($db, $email, $ip);
    if (empty($thr['ok'])) return ['ok' => false, 'error' => $thr['error']];

    $admin = admin_by_email($db, $email);
    if (!$admin || !password_verify($password, (string)$admin['password_hash'])) {
        admin_throttle_fail($db, $email, $ip);
        admin_security_event($db, $admin ? (int)$admin['id'] : 0, 'admin.login_failed', 'warn', ['email' => mb_strtolower(trim($email))]);
        admin_notify_security($db, $admin ? (int)$admin['id'] : 0, 'admin_login_failed', 'Başarısız yönetici girişi', 'E-posta: ' . mb_strtolower(trim($email)) . ' IP: ' . $ip);
        return ['ok' => false, 'error' => 'E-posta veya parola hatalı.'];
    }
    if ((int)$admin['is_active'] !== 1) {
        admin_security_event($db, (int)$admin['id'], 'admin.login_disabled', 'warn', []);
        return ['ok' => false, 'error' => 'Bu yönetici hesabı devre dışı.'];
    }
    admin_throttle_clear($db, $email, $ip);

    admin_session_start();
    $_SESSION['admin_pending_id'] = (int)$admin['id'];
    $_SESSION['admin_pending_at'] = time();
    unset($_SESSION['admin_id']);

    if ((int)$admin['twofa_enabled'] !== 1) {
        return ['ok' => true, 'need_setup' => true, 'admin_id' => (int)$admin['id']];
    }
    return ['ok' => true, 'need_2fa' => true, 'admin_id' => (int)$admin['id']];
}

function admin_login_2fa(PDO $db, string $code): array {
    admin_session_start();
    $id = (int)($_SESSION['admin_pending_id'] ?? 0);
    if ($id <= 0) return ['ok' => false, 'error' => 'Oturum süresi doldu, tekrar giriş yapın.'];
    $admin = admin_by_id($db, $id);
    if (!$admin || (int)$admin['is_active'] !== 1) return ['ok' => false, 'error' => 'Hesap bulunamadı.'];

    $ip2fa = admin_client_ip();
    $thr2fa = admin_2fa_throttle_check($db, $id, $ip2fa);
    if (empty($thr2fa['ok'])) {
        admin_security_event($db, $id, 'admin.2fa_throttled', 'warn', ['ip' => $ip2fa]);
        return ['ok' => false, 'error' => (string)$thr2fa['error']];
    }

    $secret = admin_twofa_secret($db, $id);
    $step = null;
    $ok = ($secret !== '' && admin_totp_verify($secret, $code, $step));
    if ($ok) {
        if ($step === null || !admin_totp_claim($db, $id, (int)$step)) {
            admin_security_event($db, $id, 'admin.2fa_replay', 'warn', []);
            admin_notify_security($db, $id, 'admin_2fa_replay', 'TOTP tekrar kullanım girişimi', 'Admin #' . $id . ' • IP: ' . admin_client_ip());
            return ['ok' => false, 'error' => 'Bu doğrulama kodu zaten kullanıldı. Yeni kodu girin.'];
        }
    } else {
        // kurtarma kodu dene
        if (!admin_recovery_verify($db, $id, $code)) {
            admin_2fa_throttle_fail($db, $id, $ip2fa);
            admin_security_event($db, $id, 'admin.2fa_failed', 'warn', []);
            admin_notify_security($db, $id, 'admin_2fa_failed', 'Başarısız 2FA doğrulaması', 'Admin ID: ' . $id . ' IP: ' . admin_client_ip());
            return ['ok' => false, 'error' => 'Doğrulama kodu hatalı.'];
        }
        admin_security_event($db, $id, 'admin.recovery_login', 'warn', []);
        admin_notify_security($db, $id, 'admin_recovery_used', 'Kurtarma kodu ile giriş', 'Admin ID: ' . $id . ' IP: ' . admin_client_ip());
    }

    admin_2fa_throttle_clear($db, $id, $ip2fa);
    $db->prepare('UPDATE admin_users SET last_login_at = ? WHERE id = ?')->execute([gmdate('Y-m-d H:i:s'), $id]);
    session_regenerate_id(true);
    $_SESSION['admin_id'] = $id;
    $_SESSION['admin_epoch'] = (int)$admin['id'] . ':' . (string)$admin['twofa_confirmed_at'];
    unset($_SESSION['admin_pending_id'], $_SESSION['admin_pending_at']);
    admin_session_issue($db, $id);

    admin_audit($db, 'admin.login', 'admin', $id);
    return ['ok' => true, 'admin_id' => $id];
}

function admin_logout(): void {
    admin_session_start();
    try {
        $db = covisca_db();
        $sid = (string)($_SESSION['admin_sid'] ?? '');
        if ($sid !== '') admin_session_revoke($db, $sid, 'logout');
    } catch (Throwable $e) { /* logout yine de tamamlanır */ }
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    }
    session_destroy();
}

/** Geçerli admin (oturum + aktiflik + epoch). */
function admin_current(PDO $db): ?array {
    admin_session_start();
    $id = (int)($_SESSION['admin_id'] ?? 0);
    if ($id <= 0) return null;
    $admin = admin_by_id($db, $id);
    if (!$admin || (int)$admin['is_active'] !== 1) { admin_logout(); return null; }
    // 2FA kapatılmış/password değişmişse oturumu düşür.
    $epoch = (int)$admin['id'] . ':' . (string)$admin['twofa_confirmed_at'];
    if ((string)($_SESSION['admin_epoch'] ?? '') !== $epoch) { admin_logout(); return null; }

    // Idle 15 dk + mutlak 8 saat + sunucu tarafı oturum kaydı.
    if (!admin_session_touch($db, $admin)) {
        admin_security_event($db, $id, 'admin.session_expired', 'info', ['sid' => (string)($_SESSION['admin_sid'] ?? '')]);
        admin_logout();
        return null;
    }
    return $admin;
}

function admin_permissions(PDO $db, string $role): array {
    static $cache = [];
    if (isset($cache[$role])) return $cache[$role];
    $st = $db->prepare('SELECT perm FROM admin_role_permissions WHERE role = ?');
    $st->execute([$role]);
    $cache[$role] = array_column($st->fetchAll(PDO::FETCH_ASSOC), 'perm');
    return $cache[$role];
}

function admin_can(PDO $db, ?array $admin, string $perm): bool {
    if ($admin === null) return false;
    $perms = admin_permissions($db, (string)$admin['role']);
    if (in_array('*', $perms, true)) return true;
    return in_array($perm, $perms, true);
}

/** Sayfa koruması: oturum + 2FA + izin. */
function admin_require(PDO $db, string $perm = 'dashboard.view'): array {
    admin_session_start();
    // 2FA kurulumu tamamlanmadan panele girilmez.
    $pending = (int)($_SESSION['admin_pending_id'] ?? 0);
    if ($pending > 0 && empty($_SESSION['admin_id'])) {
        header('Location: /admin/guvenlik?setup=1');
        exit;
    }
    $admin = admin_current($db);
    if ($admin === null) {
        header('Location: /admin/giris');
        exit;
    }
    if ((int)$admin['twofa_enabled'] !== 1) {
        header('Location: /admin/guvenlik?setup=1');
        exit;
    }
    if (!admin_can($db, $admin, $perm)) {
        http_response_code(403);
        admin_forbidden($admin, $perm);
        exit;
    }
    return $admin;
}

/** Kritik işlem: son 10 dk içinde parola doğrulanmış mı? */
function admin_reauth_ok(): bool {
    admin_session_start();
    return (int)($_SESSION['admin_reauth_until'] ?? 0) >= time();
}

function admin_reauth_confirm(PDO $db, string $password): array {
    $admin = admin_current($db);
    if ($admin === null) return ['ok' => false, 'error' => 'Oturum yok.'];
    if (!password_verify($password, (string)$admin['password_hash'])) {
        return ['ok' => false, 'error' => 'Parola hatalı.'];
    }
    admin_session_start();
    $_SESSION['admin_reauth_until'] = time() + ADMIN_REAUTH_TTL;
    admin_audit($db, 'admin.reauth', 'admin', (int)$admin['id']);
    return ['ok' => true];
}

function admin_reauth_require(PDO $db): void {
    if (admin_reauth_ok()) return;
    $back = urlencode((string)($_SERVER['REQUEST_URI'] ?? '/admin'));
    header('Location: /admin/guvenlik?reauth=1&back=' . $back);
    exit;
}

/* ---- Denetim ---- */

function admin_audit_scrub($value) {
    if (!is_array($value)) return $value;
    $out = [];
    foreach ($value as $k => $v) {
        $key = mb_strtolower((string)$k);
        if (preg_match('/(password|passwd|secret|token|api[_-]?key|authorization|smtp_pass|private[_-]?key|card|cvv|cvc)/i', $key)) {
            $out[$k] = '[redacted]';
        } elseif (is_array($v)) {
            $out[$k] = admin_audit_scrub($v);
        } else {
            $out[$k] = $v;
        }
    }
    return $out;
}

function admin_audit(PDO $db, string $action, string $entity = '', int $entityId = 0,
                     array $before = [], array $after = []): void {
    $admin = null;
    try { $admin = admin_current($db); } catch (Throwable $e) { $admin = null; }
    $now = gmdate('Y-m-d H:i:s');
    $adminId = $admin !== null ? (int)$admin['id'] : 0;
    $adminEmail = $admin !== null ? (string)$admin['email'] : 'system';
    $beforeJson = json_encode(admin_audit_scrub($before), JSON_UNESCAPED_UNICODE);
    $afterJson = json_encode(admin_audit_scrub($after), JSON_UNESCAPED_UNICODE);
    if ($beforeJson === false) $beforeJson = '{}';
    if ($afterJson === false) $afterJson = '{}';
    $ip = admin_client_ip();

    // Hash zinciri: eşzamanlı yazımlarda çatallanmayı önlemek için IMMEDIATE tx.
    $ownTx = !$db->inTransaction();
    $prev = '';
    $rowHash = '';
    $attempt = 0;
    while (true) {
        try {
            if ($ownTx) $db->exec('BEGIN IMMEDIATE');
            $prev = (string)($db->query('SELECT row_hash FROM admin_audit ORDER BY id DESC LIMIT 1')->fetchColumn() ?: '');
            $payload = implode('|', [$prev, $now, (string)$adminId, $adminEmail, $action, $entity, (string)$entityId, $beforeJson, $afterJson, $ip]);
            $rowHash = hash('sha256', $payload);
            $db->prepare(
                'INSERT INTO admin_audit (admin_id, admin_email, action, entity, entity_id, before_json, after_json, ip, created_at, prev_hash, row_hash)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([$adminId, $adminEmail, $action, $entity, $entityId, $beforeJson, $afterJson, $ip, $now, $prev, $rowHash]);
            if ($ownTx) $db->exec('COMMIT');
            break;
        } catch (Throwable $e) {
            if ($ownTx) { try { $db->exec('ROLLBACK'); } catch (Throwable $e2) {} }
            $attempt++;
            if ($attempt >= 4) throw $e;
            usleep(20000 * $attempt);
        }
    }

    admin_audit_external_append([
        'ts' => $now,
        'admin_id' => $adminId,
        'admin_email' => $adminEmail,
        'action' => $action,
        'entity' => $entity,
        'entity_id' => $entityId,
        'prev_hash' => $prev,
        'row_hash' => $rowHash,
    ]);
}

function admin_audit_log_path(): string {
    $dir = covisca_data_dir() . '/audit';
    if (!is_dir($dir)) @mkdir($dir, 0700, true);
    return $dir . '/admin-audit.log';
}

function admin_audit_external_append(array $entry): void {
    $line = json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($line === false) return;
    @file_put_contents(admin_audit_log_path(), $line . "\n", FILE_APPEND | LOCK_EX);
}

/** Denetim zinciri doğrulaması: DB hash zinciri + dış kayıt satırı varlığı. */
function admin_audit_verify(PDO $db, int $limit = 5000): array {
    $rows = $db->query('SELECT id, admin_id, admin_email, action, entity, entity_id, before_json, after_json, ip, created_at, prev_hash, row_hash FROM admin_audit ORDER BY id ASC LIMIT ' . max(1, $limit))->fetchAll(PDO::FETCH_ASSOC);
    $prev = '';
    $ok = 0;
    foreach ($rows as $r) {
        $payload = implode('|', [
            (string)($r['prev_hash'] ?? ''),
            (string)($r['created_at'] ?? ''),
            (string)(int)($r['admin_id'] ?? 0),
            (string)($r['admin_email'] ?? ''),
            (string)($r['action'] ?? ''),
            (string)($r['entity'] ?? ''),
            (string)(int)($r['entity_id'] ?? 0),
            (string)($r['before_json'] ?? '{}'),
            (string)($r['after_json'] ?? '{}'),
            (string)($r['ip'] ?? ''),
        ]);
        $expected = hash('sha256', $payload);
        $isLegacy = ((string)($r['row_hash'] ?? '') === '');
        if (!$isLegacy && (string)($r['prev_hash'] ?? '') !== $prev) {
            admin_audit_alarm($db, 'prev_hash uyuşmazlığı', (int)$r['id']);
            return ['ok' => false, 'error' => 'prev_hash uyuşmazlığı', 'id' => (int)$r['id'], 'checked' => $ok];
        }
        if (!$isLegacy && (string)($r['row_hash'] ?? '') !== $expected) {
            admin_audit_alarm($db, 'row_hash uyuşmazlığı', (int)$r['id']);
            return ['ok' => false, 'error' => 'row_hash uyuşmazlığı', 'id' => (int)$r['id'], 'checked' => $ok];
        }
        $prev = $expected;
        $ok++;
    }
    $log = admin_audit_log_path();
    $logLines = is_file($log) ? count(file($log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) : 0;
    return ['ok' => true, 'checked' => $ok, 'external_lines' => $logLines, 'external_path' => $log];
}

function admin_audit_alarm(PDO $db, string $reason, int $rowId = 0): void {
    try {
        admin_security_event($db, 0, 'admin.audit_integrity_failed', 'critical', ['reason' => $reason, 'row_id' => $rowId]);
        admin_notify_security($db, 0, 'audit_integrity_failed', 'Denetim bütünlüğü bozuldu', 'Neden: ' . $reason . ' • Kayıt #' . $rowId);
    } catch (Throwable $e) { /* alarm kaydı ana akışı bozmasın */ }
}

/* ---- Güvenlik olayları / bildirim ---- */

function admin_security_event(PDO $db, int $adminId, string $kind, string $severity = 'info', array $detail = []): void {
    try {
        $db->prepare('INSERT INTO admin_security_events (admin_id, kind, severity, detail, ip, created_at) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$adminId, $kind, $severity, json_encode($detail, JSON_UNESCAPED_UNICODE), admin_client_ip(), admin_now()]);
    } catch (Throwable $e) { /* güvenlik olayı loglanamazsa ana akışı bozma */ }
}

function admin_notify_security(PDO $db, int $adminId, string $kind, string $subject, string $body): void {
    // Kritik olaylar: audit + ops e-postası (yapılandırılmışsa) + outbox kaydı.
    admin_security_event($db, $adminId, $kind, 'warn', ['subject' => $subject, 'body' => $body]);
    // Aynı olay türü kısa sürede tekrar ediyorsa e-posta gönderme (bombardıman koruması).
    try {
        $st = $db->prepare('SELECT COUNT(*) FROM admin_security_events WHERE kind = ? AND created_at >= ?');
        $st->execute([$kind, gmdate('Y-m-d H:i:s', time() - ADMIN_NOTIFY_DEDUPE)]);
        if ((int)$st->fetchColumn() > 1) return;
    } catch (Throwable $e) { /* dedupe kontrolü başarısızsa devam */ }
    $to = '';
    try { $to = (string)sys_setting($db, 'security_notify_email', ''); } catch (Throwable $e) { $to = ''; }
    if ($to === '') {
        try { $to = (string)sys_setting($db, 'support_email', ''); } catch (Throwable $e) { $to = ''; }
    }
    if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) return;

    // Mail altyapısı varsa doğrudan dene; yoksa sessizce audit'te kalsın.
    try {
        if (function_exists('mail_config') && function_exists('mail_send_direct')) {
            $uid = 0;
            $cfg = mail_config($db, 0);
            $rendered = [
                'subject' => '[covisca güvenlik] ' . $subject,
                'html' => '<p>' . htmlspecialchars($body, ENT_QUOTES, 'UTF-8') . '</p><p><small>' . admin_now() . ' UTC / IP: ' . htmlspecialchars(admin_client_ip(), ENT_QUOTES, 'UTF-8') . '</small></p>',
                'text' => $body . "\n" . admin_now() . ' UTC',
            ];
            // doğrudan SMTP; şablon gerektirmez
            if (function_exists('smtp_send_mime')) {
                $mime = mail_build_mime($rendered['html'], $rendered['text'], []);
                smtp_send_mime($cfg, $to, $rendered['subject'], $mime['content_type'], $mime['body']);
            }
        }
    } catch (Throwable $e) {
        // bildirim gönderilemese bile audit/security_events kaydı vardır
    }
}

/* ---- Personel ---- */

function admin_user_create(PDO $db, string $email, string $password, string $name, string $role): array {
    $email = mb_strtolower(trim($email));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) return ['ok' => false, 'error' => 'Geçersiz e-posta.'];
    if (strlen($password) < 12) return ['ok' => false, 'error' => 'Yönetici parolası en az 12 karakter olmalı.'];
    if (!isset(ADMIN_ROLES[$role])) return ['ok' => false, 'error' => 'Geçersiz rol.'];
    if (admin_by_email($db, $email) !== null) return ['ok' => false, 'error' => 'Bu e-posta zaten kayıtlı.'];

    $db->prepare('INSERT INTO admin_users (email, password_hash, name, role, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([$email, password_hash($password, PASSWORD_DEFAULT), mb_substr(trim($name), 0, 80), $role, gmdate('Y-m-d H:i:s'), gmdate('Y-m-d H:i:s')]);
    $newId = (int)$db->lastInsertId();
    admin_audit($db, 'admin.created', 'admin', $newId, [], ['email' => $email, 'role' => $role]);
    admin_notify_security($db, $newId, 'admin_created', 'Yeni yönetici hesabı', 'E-posta: ' . $email . ' • Rol: ' . $role);
    return ['ok' => true, 'id' => $newId];
}

function admin_user_update(PDO $db, int $id, array $in): array {
    $admin = admin_by_id($db, $id);
    if ($admin === null) return ['ok' => false, 'error' => 'Yönetici bulunamadı.'];
    if (isset($in['role']) && !isset(ADMIN_ROLES[(string)$in['role']])) return ['ok' => false, 'error' => 'Geçersiz rol.'];
    $sets = [];
    $args = [];
    if (array_key_exists('name', $in)) { $sets[] = 'name = ?'; $args[] = mb_substr(trim((string)$in['name']), 0, 80); }
    if (array_key_exists('role', $in)) { $sets[] = 'role = ?'; $args[] = (string)$in['role']; }
    if (array_key_exists('is_active', $in)) { $sets[] = 'is_active = ?'; $args[] = !empty($in['is_active']) ? 1 : 0; }
    if (array_key_exists('password', $in) && (string)$in['password'] !== '') {
        if (strlen((string)$in['password']) < 12) return ['ok' => false, 'error' => 'Parola en az 12 karakter.'];
        $sets[] = 'password_hash = ?'; $args[] = password_hash((string)$in['password'], PASSWORD_DEFAULT);
    }
    if (!$sets) return ['ok' => true];
    $sets[] = 'updated_at = ?'; $args[] = gmdate('Y-m-d H:i:s');
    $args[] = $id;
    $db->prepare('UPDATE admin_users SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($args);

    // Hassas değişikliklerde tüm mevcut oturumları geçersiz kıl.
    $revoke = [];
    if (array_key_exists('role', $in) && (string)$in['role'] !== (string)$admin['role']) $revoke[] = 'role_changed';
    if (array_key_exists('is_active', $in) && empty($in['is_active'])) $revoke[] = 'deactivated';
    if (array_key_exists('password', $in) && (string)$in['password'] !== '') $revoke[] = 'password_changed';
    if ($revoke) {
        admin_session_revoke_all($db, $id, implode(',', $revoke));
        admin_notify_security($db, $id, 'admin_sessions_revoked', 'Yönetici oturumları kapatıldı', 'Admin #' . $id . ' • Neden: ' . implode(',', $revoke));
    }
    return ['ok' => true];
}

function admin_twofa_reset(PDO $db, int $id, string $actor = 'system'): array {
    $db->prepare("UPDATE admin_users SET twofa_secret_enc = '', twofa_enabled = 0, twofa_confirmed_at = NULL, updated_at = ? WHERE id = ?")
        ->execute([gmdate('Y-m-d H:i:s'), $id]);
    $db->prepare('DELETE FROM admin_recovery_codes WHERE admin_id = ?')->execute([$id]);
    admin_session_revoke_all($db, $id, 'twofa_reset');
    admin_audit($db, 'admin.twofa_reset', 'admin', $id, [], ['actor' => $actor]);
    admin_notify_security($db, $id, 'admin_2fa_reset', 'Yönetici 2FA sıfırlandı', 'Admin #' . $id . ' • İşlemi yapan: ' . $actor);
    return ['ok' => true];
}

/* ---- Sistem ayarları ---- */

function sys_setting(PDO $db, string $key, string $default = ''): string {
    try {
        $st = $db->prepare('SELECT value FROM system_settings WHERE key = ? LIMIT 1');
        $st->execute([$key]);
        $v = $st->fetchColumn();
        return $v === false ? $default : (string)$v;
    } catch (Throwable $e) {
        return $default;
    }
}

function sys_setting_set(PDO $db, string $key, string $value): void {
    $db->prepare('INSERT INTO system_settings (key, value, updated_at) VALUES (?, ?, ?)
                  ON CONFLICT(key) DO UPDATE SET value = excluded.value, updated_at = excluded.updated_at')
        ->execute([$key, $value, gmdate('Y-m-d H:i:s')]);
}

/* ---- Metrikler ---- */

/** @return array<string,mixed> */
function admin_metrics(PDO $db): array {
    $now = time();
    $monthAgo = gmdate('Y-m-d H:i:s', $now - 30 * 86400);

    $totalUsers = (int)$db->query('SELECT COUNT(*) FROM users')->fetchColumn();
    $activeStores = (int)$db->query("SELECT COUNT(*) FROM integrations")->fetchColumn();
    $trials = (int)$db->query("SELECT COUNT(*) FROM subscriptions WHERE status = 'trialing'")->fetchColumn();
    $activeSubs = (int)$db->query("SELECT COUNT(*) FROM subscriptions WHERE status = 'active'")->fetchColumn();
    $paidSubs = (int)$db->query("SELECT COUNT(*) FROM subscriptions WHERE status = 'active' AND price_snapshot > 0")->fetchColumn();
    $pastDue = (int)$db->query("SELECT COUNT(*) FROM subscriptions WHERE status = 'past_due'")->fetchColumn();

    // MRR: aktif ücretli aboneliklerin aylık normalize edilmiş değeri.
    $mrr = 0.0;
    foreach ($db->query("SELECT billing_period, price_snapshot FROM subscriptions WHERE status = 'active' AND price_snapshot > 0") as $r) {
        $price = (float)$r['price_snapshot'];
        $mrr += (string)$r['billing_period'] === 'yearly' ? $price / 12 : $price;
    }
    $arr = $mrr * 12;

    // Churn (son 30 gün): dönem başındaki aktif ücretli → bugün aktif olmayan.
    $churned = (int)$db->query("SELECT COUNT(*) FROM subscriptions WHERE status IN ('expired','canceled') AND updated_at >= " . $db->quote($monthAgo))->fetchColumn();
    $base = $activeSubs + $churned;
    $churnRate = $base > 0 ? $churned / $base * 100 : null;

    // Dönüşüm: deneme başlatmış mağazalar → ücretli olmuş.
    $trialStores = (int)$db->query("SELECT COUNT(DISTINCT s.integration_id) FROM subscription_events e
                                    JOIN subscriptions s ON s.id = e.subscription_id WHERE e.to_status = 'trialing'")->fetchColumn();
    $paidStores = (int)$db->query("SELECT COUNT(DISTINCT integration_id) FROM subscriptions WHERE price_snapshot > 0")->fetchColumn();
    $conversion = $trialStores > 0 ? $paidStores / $trialStores * 100 : null;

    // ARPU ve LTV (veri yoksa null — uydurma yok).
    $arpu = $paidSubs > 0 ? $mrr / $paidSubs : null;
    $ltv = ($arpu !== null && $churnRate !== null && $churnRate > 0) ? $arpu / ($churnRate / 100) : null;

    // CAC: son 30 gün pazarlama gideri / yeni ücretli müşteri.
    $marketing = (float)$db->query("SELECT COALESCE(SUM(amount),0) FROM expenses WHERE category = 'pazarlama' AND expense_date >= " . $db->quote(substr($monthAgo, 0, 10)))->fetchColumn();
    $newPaid = (int)$db->query("SELECT COUNT(DISTINCT integration_id) FROM subscriptions WHERE price_snapshot > 0 AND created_at >= " . $db->quote($monthAgo))->fetchColumn();
    $cac = ($marketing > 0 && $newPaid > 0) ? $marketing / $newPaid : null;

    $revenue = (float)$db->query("SELECT COALESCE(SUM(amount),0) FROM payments WHERE status = 'paid'")->fetchColumn();
    $refunds = (float)$db->query("SELECT COALESCE(SUM(amount),0) FROM refunds WHERE status = 'done'")->fetchColumn();
    $expenses = (float)$db->query('SELECT COALESCE(SUM(amount),0) FROM expenses')->fetchColumn();
    $fees = (float)$db->query('SELECT COALESCE(SUM(fee),0) FROM provider_fees')->fetchColumn();

    return [
        'total_users' => $totalUsers,
        'active_stores' => $activeStores,
        'trials' => $trials,
        'active_subs' => $activeSubs,
        'paid_subs' => $paidSubs,
        'past_due' => $pastDue,
        'mrr' => round($mrr, 2),
        'arr' => round($arr, 2),
        'churn_rate' => $churnRate !== null ? round($churnRate, 2) : null,
        'conversion' => $conversion !== null ? round($conversion, 2) : null,
        'arpu' => $arpu !== null ? round($arpu, 2) : null,
        'ltv' => $ltv !== null ? round($ltv, 2) : null,
        'cac' => $cac !== null ? round($cac, 2) : null,
        'revenue' => round($revenue, 2),
        'refunds' => round($refunds, 2),
        'expenses' => round($expenses, 2),
        'fees' => round($fees, 2),
        'pre_tax' => round($revenue - $refunds - $expenses - $fees, 2),
    ];
}

/** Büyüme serisi: yeni kullanıcı + yeni ödeme. */
function admin_growth(PDO $db, string $granularity = 'day', int $points = 30): array {
    $fmt = $granularity === 'year' ? 'Y' : ($granularity === 'month' ? 'Y-m' : ($granularity === 'week' ? 'Y-W' : 'Y-m-d'));
    $rows = [];
    $users = $db->query('SELECT created_at, COUNT(*) c FROM users GROUP BY strftime(' . $db->quote($fmt) . ', created_at)')->fetchAll(PDO::FETCH_ASSOC);
    $pays = $db->query("SELECT paid_at, COUNT(*) c, SUM(amount) s FROM payments WHERE status IN ('paid','partially_refunded') GROUP BY strftime(" . $db->quote($fmt) . ', paid_at)')->fetchAll(PDO::FETCH_ASSOC);
    $u = [];
    foreach ($users as $r) $u[(string)$r['created_at']] = (int)$r['c'];
    $p = [];
    foreach ($pays as $r) $p[(string)$r['paid_at']] = ['c' => (int)$r['c'], 's' => (float)$r['s']];
    for ($i = $points - 1; $i >= 0; $i--) {
        if ($granularity === 'year') $ts = strtotime('-' . $i . ' years');
        elseif ($granularity === 'month') $ts = strtotime('-' . $i . ' months');
        elseif ($granularity === 'week') $ts = strtotime('-' . ($i * 7) . ' days');
        else $ts = strtotime('-' . $i . ' days');
        $key = date($fmt, $ts);
        $rows[] = ['key' => $key, 'users' => $u[$key] ?? 0, 'payments' => $p[$key]['c'] ?? 0, 'revenue' => $p[$key]['s'] ?? 0.0];
    }
    return $rows;
}

/* ---- CRM segmentleri ---- */

function admin_crm_segments(PDO $db): array {
    $now = time();
    $in7 = gmdate('Y-m-d H:i:s', $now + 7 * 86400);
    $d30 = gmdate('Y-m-d H:i:s', $now - 30 * 86400);
    $d1 = gmdate('Y-m-d H:i:s', $now - 86400);

    $noStore = $db->query(
        "SELECT u.id, u.email, u.created_at FROM users u
         LEFT JOIN integrations i ON i.user_id = u.id
         WHERE i.id IS NULL AND u.created_at <= " . $db->quote($d1) . " ORDER BY u.id DESC LIMIT 200"
    )->fetchAll(PDO::FETCH_ASSOC);

    $trialEnding = $db->query(
        "SELECT s.id AS sub_id, s.trial_ends_at, u.id AS user_id, u.email, i.store_name, i.seller_id
         FROM subscriptions s JOIN users u ON u.id = s.user_id JOIN integrations i ON i.id = s.integration_id
         WHERE s.status = 'trialing' AND s.trial_ends_at <= " . $db->quote($in7) . " ORDER BY s.trial_ends_at LIMIT 200"
    )->fetchAll(PDO::FETCH_ASSOC);

    $abandoned = $db->query(
        "SELECT c.id, c.user_id, c.integration_id, c.amount, c.created_at, u.email
         FROM payment_checkouts c JOIN users u ON u.id = c.user_id
         WHERE c.status = 'pending' AND c.created_at <= " . $db->quote(gmdate('Y-m-d H:i:s', $now - 3600)) . "
         ORDER BY c.id DESC LIMIT 200"
    )->fetchAll(PDO::FETCH_ASSOC);

    $inactive = $db->query(
        "SELECT id, email, last_login_at FROM users
         WHERE (last_login_at IS NULL OR last_login_at < " . $db->quote($d30) . ")
         ORDER BY last_login_at ASC LIMIT 200"
    )->fetchAll(PDO::FETCH_ASSOC);

    $churn = $db->query(
        "SELECT s.id, s.cancel_reason, s.updated_at, u.email, i.store_name
         FROM subscriptions s JOIN users u ON u.id = s.user_id JOIN integrations i ON i.id = s.integration_id
         WHERE s.status IN ('expired','canceled') ORDER BY s.updated_at DESC LIMIT 200"
    )->fetchAll(PDO::FETCH_ASSOC);

    return [
        'no_store' => $noStore,
        'trial_ending' => $trialEnding,
        'abandoned' => $abandoned,
        'inactive' => $inactive,
        'churn' => $churn,
    ];
}

/* ---- KVKK ---- */

function admin_export_user(PDO $db, int $userId): ?array {
    $st = $db->prepare('SELECT id, email, name, created_at FROM users WHERE id = ?');
    $st->execute([$userId]);
    $user = $st->fetch(PDO::FETCH_ASSOC);
    if (!$user) return null;

    $q = static function (PDO $db, string $sql, int $id): array {
        $s = $db->prepare($sql);
        $s->execute([$id]);
        return $s->fetchAll(PDO::FETCH_ASSOC);
    };
    return [
        'user' => $user,
        'integrations' => $q($db, 'SELECT id, marketplace, seller_id, store_name, status, last_sync_at FROM integrations WHERE user_id = ?', $userId),
        'subscriptions' => $q($db, 'SELECT id, plan_id, status, billing_period, price_snapshot, current_period_start, current_period_end, created_at FROM subscriptions WHERE user_id = ?', $userId),
        'payments' => $q($db, 'SELECT id, amount, currency, status, paid_at, provider_payment_id FROM payments WHERE user_id = ?', $userId),
        'invoices' => $q($db, 'SELECT i.number, i.amount, i.issued_at FROM invoices i JOIN payments p ON p.id = i.payment_id WHERE p.user_id = ?', $userId),
        'support' => $q($db, 'SELECT id, subject, status, created_at FROM support_tickets WHERE user_id = ?', $userId),
        'exported_at' => gmdate('Y-m-d H:i:s'),
    ];
}

function admin_schedule_deletion(PDO $db, int $userId, string $reason, int $days = 30): array {
    $st = $db->prepare('SELECT 1 FROM users WHERE id = ?');
    $st->execute([$userId]);
    if (!$st->fetchColumn()) return ['ok' => false, 'error' => 'Kullanıcı bulunamadı.'];
    $st = $db->prepare('SELECT 1 FROM account_deletions WHERE user_id = ? AND purged_at IS NULL');
    $st->execute([$userId]);
    if ($st->fetchColumn()) return ['ok' => false, 'error' => 'Bu hesap için zaten silme talebi var.'];

    $db->prepare('INSERT INTO account_deletions (user_id, requested_by, reason, scheduled_at, created_at) VALUES (?, ?, ?, ?, ?)')
        ->execute([$userId, 'admin', $reason, gmdate('Y-m-d H:i:s', time() + $days * 86400), gmdate('Y-m-d H:i:s')]);
    return ['ok' => true, 'scheduled_at' => gmdate('Y-m-d H:i:s', time() + $days * 86400)];
}

/* ---- Destek servisleri ---- */

function admin_ticket_create(PDO $db, int $userId, string $subject, string $body,
                             string $priority = 'normal', int $adminId = 0): array {
    $subject = trim($subject);
    if ($subject === '' || trim($body) === '') return ['ok' => false, 'error' => 'Konu ve mesaj zorunlu.'];
    if (!in_array($priority, ['low', 'normal', 'high', 'urgent'], true)) $priority = 'normal';
    $db->prepare('INSERT INTO support_tickets (user_id, subject, status, priority, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([$userId, mb_substr($subject, 0, 120), 'open', $priority, gmdate('Y-m-d H:i:s'), gmdate('Y-m-d H:i:s')]);
    $id = (int)$db->lastInsertId();
    $db->prepare('INSERT INTO support_messages (ticket_id, author_type, author_id, body, created_at) VALUES (?, ?, ?, ?, ?)')
        ->execute([$id, 'admin', $adminId, mb_substr(trim($body), 0, 4000), gmdate('Y-m-d H:i:s')]);
    admin_audit($db, 'support.create', 'ticket', $id);
    return ['ok' => true, 'id' => $id];
}

function admin_ticket_reply(PDO $db, int $ticketId, int $adminId, string $body): array {
    $body = trim($body);
    if ($body === '') return ['ok' => false, 'error' => 'Mesaj boş olamaz.'];
    $st = $db->prepare('SELECT 1 FROM support_tickets WHERE id = ?');
    $st->execute([$ticketId]);
    if (!$st->fetchColumn()) return ['ok' => false, 'error' => 'Talep bulunamadı.'];

    $now = gmdate('Y-m-d H:i:s');
    $db->prepare('INSERT INTO support_messages (ticket_id, author_type, author_id, body, created_at) VALUES (?, ?, ?, ?, ?)')
        ->execute([$ticketId, 'admin', $adminId, mb_substr($body, 0, 4000), $now]);
    $db->prepare("UPDATE support_tickets SET status = 'answered', updated_at = ?, first_response_at = COALESCE(first_response_at, ?) WHERE id = ?")
        ->execute([$now, $now, $ticketId]);
    admin_audit($db, 'support.reply', 'ticket', $ticketId);
    return ['ok' => true];
}

function admin_ticket_set_status(PDO $db, int $ticketId, string $status): array {
    if (!in_array($status, ['open', 'answered', 'closed'], true)) return ['ok' => false, 'error' => 'Geçersiz durum.'];
    $db->prepare('UPDATE support_tickets SET status = ?, closed_at = ?, updated_at = ? WHERE id = ?')
        ->execute([$status, $status === 'closed' ? gmdate('Y-m-d H:i:s') : null, gmdate('Y-m-d H:i:s'), $ticketId]);
    admin_audit($db, 'support.status', 'ticket', $ticketId, [], ['status' => $status]);
    return ['ok' => true];
}

function admin_ticket_assign(PDO $db, int $ticketId, int $adminId): void {
    $db->prepare('UPDATE support_tickets SET assigned_admin_id = ?, updated_at = ? WHERE id = ?')
        ->execute([$adminId > 0 ? $adminId : null, gmdate('Y-m-d H:i:s'), $ticketId]);
    admin_audit($db, 'support.assign', 'ticket', $ticketId, [], ['admin' => $adminId]);
}

/* ---- Finans servisleri ---- */

function admin_expense_add(PDO $db, array $in, string $actor = 'admin'): array {
    $amount = round((float)str_replace(',', '.', (string)($in['amount'] ?? '0')), 2);
    if ($amount <= 0) return ['ok' => false, 'error' => 'Tutar 0’dan büyük olmalı.'];
    $cat = in_array((string)($in['category'] ?? ''), ['hosting', 'pazarlama', 'personel', 'yazılım', 'diğer'], true)
        ? (string)$in['category'] : 'diğer';
    $date = (string)($in['expense_date'] ?? gmdate('Y-m-d'));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) $date = gmdate('Y-m-d');
    $db->prepare('INSERT INTO expenses (category, vendor, amount, currency, expense_date, note, created_by, created_at)
                  VALUES (?, ?, ?, ?, ?, ?, ?, ?)')->execute([
        $cat, mb_substr(trim((string)($in['vendor'] ?? '')), 0, 80), $amount, 'TRY', $date,
        mb_substr(trim((string)($in['note'] ?? '')), 0, 250), $actor, gmdate('Y-m-d H:i:s'),
    ]);
    $id = (int)$db->lastInsertId();
    admin_audit($db, 'finance.expense_add', 'expense', $id, [], ['amount' => $amount, 'category' => $cat]);
    return ['ok' => true, 'id' => $id];
}

function admin_provider_fee_set(PDO $db, int $paymentId, float $fee, string $note = ''): array {
    if ($fee < 0) return ['ok' => false, 'error' => 'Komisyon negatif olamaz.'];
    $st = $db->prepare('SELECT 1 FROM payments WHERE id = ?');
    $st->execute([$paymentId]);
    if (!$st->fetchColumn()) return ['ok' => false, 'error' => 'Ödeme bulunamadı.'];
    $db->prepare('INSERT INTO provider_fees (payment_id, fee, currency, note, recorded_at) VALUES (?, ?, ?, ?, ?)
                  ON CONFLICT(payment_id) DO UPDATE SET fee = excluded.fee, note = excluded.note, recorded_at = excluded.recorded_at')
        ->execute([$paymentId, round($fee, 2), 'TRY', mb_substr($note, 0, 120), gmdate('Y-m-d H:i:s')]);
    admin_audit($db, 'finance.provider_fee', 'payment', $paymentId, [], ['fee' => round($fee, 2)]);
    return ['ok' => true];
}

/* ---- Site servisleri ---- */

function admin_announcement_create(PDO $db, string $title, string $body, string $audience = 'all', bool $publish = false): array {
    $title = trim($title);
    if ($title === '' || trim($body) === '') return ['ok' => false, 'error' => 'Başlık ve içerik zorunlu.'];
    $audience = in_array($audience, ['all', 'trial', 'paid'], true) ? $audience : 'all';
    $now = gmdate('Y-m-d H:i:s');
    $db->prepare('INSERT INTO announcements (title, body, audience, is_published, published_at, created_at) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([mb_substr($title, 0, 120), $body, $audience, $publish ? 1 : 0, $publish ? $now : null, $now]);
    $id = (int)$db->lastInsertId();
    admin_audit($db, 'site.announcement', 'announcement', $id, [], ['published' => $publish]);
    return ['ok' => true, 'id' => $id];
}

function admin_help_save(PDO $db, string $slug, string $title, string $body, string $category = 'genel'): array {
    $slug = strtolower(trim(preg_replace('/[^a-zA-Z0-9_-]/', '-', $slug) ?? ''));
    if ($slug === '' || trim($title) === '' || trim($body) === '') return ['ok' => false, 'error' => 'Slug, başlık ve içerik zorunlu.'];
    $db->prepare('INSERT INTO help_articles (slug, title, body, category, is_published, sort_order, created_at)
                  VALUES (?, ?, ?, ?, 1, 0, ?)
                  ON CONFLICT(slug) DO UPDATE SET title = excluded.title, body = excluded.body, category = excluded.category')
        ->execute([$slug, mb_substr(trim($title), 0, 120), $body, mb_substr($category, 0, 40), gmdate('Y-m-d H:i:s')]);
    admin_audit($db, 'site.help', 'help', 0, [], ['slug' => $slug]);
    return ['ok' => true];
}

function admin_legal_save(PDO $db, string $kind, string $version, string $body, bool $reviewed = false): array {
    $legalKinds = defined('COVISCA_LEGAL_KINDS') ? COVISCA_LEGAL_KINDS : ['kvkk', 'privacy', 'terms', 'subscription', 'refund', 'cookie', 'distance_sales', 'digital_delivery'];
    if (!in_array($kind, $legalKinds, true)) return ['ok' => false, 'error' => 'Geçersiz tür.'];
    $version = trim($version);
    if ($version === '' || trim($body) === '') return ['ok' => false, 'error' => 'Sürüm ve metin zorunlu.'];
    $db->prepare('INSERT INTO legal_versions (kind, version, body, published_at, is_current, reviewed) VALUES (?, ?, ?, ?, 0, ?)
                  ON CONFLICT(kind, version) DO UPDATE SET body = excluded.body, reviewed = excluded.reviewed')
        ->execute([$kind, $version, $body, gmdate('Y-m-d H:i:s'), $reviewed ? 1 : 0]);
    admin_audit($db, 'site.legal', 'legal', 0, [], ['kind' => $kind, 'version' => $version]);
    return ['ok' => true];
}

function admin_legal_set_current(PDO $db, int $id): array {
    $st = $db->prepare('SELECT kind FROM legal_versions WHERE id = ?');
    $st->execute([$id]);
    $kind = $st->fetchColumn();
    if ($kind === false) return ['ok' => false, 'error' => 'Sürüm bulunamadı.'];
    $db->prepare('UPDATE legal_versions SET is_current = 0 WHERE kind = ?')->execute([(string)$kind]);
    $db->prepare('UPDATE legal_versions SET is_current = 1 WHERE id = ?')->execute([$id]);
    admin_audit($db, 'site.legal_current', 'legal', $id, [], ['kind' => (string)$kind]);
    return ['ok' => true];
}

/** Duyuruyu yalnız pazarlama izni olan doğrulanmış kullanıcılara gönderir. */
function admin_announcement_email(PDO $db, int $announcementId, int $limit = 300): array {
    $st = $db->prepare('SELECT * FROM announcements WHERE id = ? AND is_published = 1');
    $st->execute([$announcementId]);
    $a = $st->fetch(PDO::FETCH_ASSOC);
    if (!$a) return ['ok' => false, 'error' => 'Yayınlanmış duyuru bulunamadı.'];

    $st = $db->prepare('SELECT id, email FROM users WHERE marketing_consent = 1 AND email_verified_at IS NOT NULL ORDER BY id LIMIT ' . max(1, min(1000, $limit)));
    $st->execute();
    $users = $st->fetchAll(PDO::FETCH_ASSOC);
    if (!$users) return ['ok' => true, 'sent' => 0, 'skipped' => 0];

    $cfg = mail_config($db, (int)($db->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn() ?: 1));
    $sent = 0;
    foreach ($users as $u) {
        $html = mail_wrap((string)$a['title'], nl2br(htmlspecialchars((string)$a['body'], ENT_QUOTES, 'UTF-8')));
        $r = smtp_send($cfg, (string)$u['email'], (string)$a['title'], $html);
        mail_outbox_log($db, (int)$u['id'], 'duyuru', (string)$u['email'], [], !empty($r['ok']),
            !empty($r['ok']) ? null : (string)($r['error'] ?? ''));
        if (!empty($r['ok'])) $sent++;
    }
    admin_audit($db, 'site.announcement_email', 'announcement', $announcementId, [], ['sent' => $sent]);
    return ['ok' => true, 'sent' => $sent, 'skipped' => count($users) - $sent];
}

/** Süresi gelen silme taleplerini işler (cron). */
function admin_purge_due_deletions(PDO $db): array {    $st = $db->prepare('SELECT * FROM account_deletions WHERE purged_at IS NULL AND scheduled_at <= ?');
    $st->execute([gmdate('Y-m-d H:i:s')]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    $n = 0;
    foreach ($rows as $r) {
        $uid = (int)$r['user_id'];
        $db->beginTransaction();
        try {
            // Kişisel veriler anonimleştirilir; finansal kayıtlar yasal saklama için kalır.
            $db->prepare("UPDATE users SET email = ?, name = NULL, password_hash = ? WHERE id = ?")
                ->execute(['deleted-' . $uid . '@covisca.invalid', password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT), $uid]);
            $db->prepare('UPDATE account_deletions SET purged_at = ? WHERE id = ?')->execute([gmdate('Y-m-d H:i:s'), (int)$r['id']]);
            $db->commit();
            $n++;
        } catch (Throwable $e) {
            @$db->rollBack();
        }
    }
    return ['purged' => $n];
}
