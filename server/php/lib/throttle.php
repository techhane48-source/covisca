<?php
declare(strict_types=1);

/*
 * covisca — kimlik doğrulama denemelerini sınırlar (brute-force koruması).
 *
 * Kural:
 *   - giriş: aynı e-posta + IP için 15 dakikada en fazla 10 başarısız deneme
 *   - giriş: aynı IP için 15 dakikada en fazla 30 başarısız deneme
 *   - kayıt: aynı IP için saatte en fazla 5 yeni hesap
 * Başarılı girişte o e-posta+IP kayıtları temizlenir.
 */

const THROTTLE_LOGIN_WINDOW = 900;   // 15 dk
const THROTTLE_LOGIN_PER_IDENT = 10;
const THROTTLE_LOGIN_PER_IP = 30;
const THROTTLE_REGISTER_WINDOW = 3600;
const THROTTLE_REGISTER_PER_IP = 5;

/** Eski kayıtları temizle (ucuz; her yazımda en fazla bir kez). */
function throttle_prune(PDO $db): void {
    static $done = false;
    if ($done) return;
    $done = true;
    $db->prepare('DELETE FROM auth_throttle WHERE created_at < ?')
        ->execute([gmdate('Y-m-d H:i:s', time() - 86400)]);
}

/** @return array{ok:bool, error?:string, retry_after?:int} */
function login_throttle_check(PDO $db, string $email, string $ip): array {
    $email = mb_strtolower(trim($email));
    $since = gmdate('Y-m-d H:i:s', time() - THROTTLE_LOGIN_WINDOW);

    if ($email !== '') {
        $st = $db->prepare("SELECT COUNT(*) FROM auth_throttle WHERE kind = 'login' AND ident = ? AND ip = ? AND created_at >= ?");
        $st->execute([$email, $ip, $since]);
        if ((int)$st->fetchColumn() >= THROTTLE_LOGIN_PER_IDENT) {
            return ['ok' => false, 'retry_after' => THROTTLE_LOGIN_WINDOW,
                    'error' => 'Çok fazla başarısız deneme. 15 dakika sonra tekrar deneyin.'];
        }
    }

    if ($ip !== '') {
        $st = $db->prepare("SELECT COUNT(*) FROM auth_throttle WHERE kind = 'login' AND ip = ? AND created_at >= ?");
        $st->execute([$ip, $since]);
        if ((int)$st->fetchColumn() >= THROTTLE_LOGIN_PER_IP) {
            return ['ok' => false, 'retry_after' => THROTTLE_LOGIN_WINDOW,
                    'error' => 'Çok fazla başarısız deneme. 15 dakika sonra tekrar deneyin.'];
        }
    }

    return ['ok' => true];
}

function login_throttle_fail(PDO $db, string $email, string $ip): void {
    throttle_prune($db);
    $db->prepare("INSERT INTO auth_throttle (kind, ident, ip, created_at) VALUES ('login', ?, ?, ?)")
        ->execute([mb_strtolower(trim($email)), $ip, gmdate('Y-m-d H:i:s')]);
}

function login_throttle_clear(PDO $db, string $email, string $ip): void {
    $db->prepare("DELETE FROM auth_throttle WHERE kind = 'login' AND ident = ? AND ip = ?")
        ->execute([mb_strtolower(trim($email)), $ip]);
}

/** @return array{ok:bool, error?:string} */
function register_throttle_check(PDO $db, string $ip): array {
    if ($ip === '') return ['ok' => true];
    $st = $db->prepare("SELECT COUNT(*) FROM auth_throttle WHERE kind = 'register' AND ip = ? AND created_at >= ?");
    $st->execute([$ip, gmdate('Y-m-d H:i:s', time() - THROTTLE_REGISTER_WINDOW)]);
    if ((int)$st->fetchColumn() >= THROTTLE_REGISTER_PER_IP) {
        return ['ok' => false, 'error' => 'Bu ağdan çok fazla kayıt denemesi yapıldı. Daha sonra tekrar deneyin.'];
    }
    return ['ok' => true];
}

function register_throttle_record(PDO $db, string $ip): void {
    if ($ip === '') return;
    throttle_prune($db);
    $db->prepare("INSERT INTO auth_throttle (kind, ident, ip, created_at) VALUES ('register', '', ?, ?)")
        ->execute([$ip, gmdate('Y-m-d H:i:s')]);
}
