<?php
declare(strict_types=1);

/*
 * covisca — oturum yönetimi (PHP yerleşik session).
 * Giriş başarısında session id yenilenir (fixation koruması); cookie httponly.
 */

function covisca_session_start(): void {
    if (session_status() === PHP_SESSION_NONE) {
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        session_start([
            'cookie_httponly' => true,
            'cookie_samesite' => 'Lax',
            'cookie_secure' => $https,
        ]);
    }
}

/** Kullanıcıyı oturuma bağlar (fixation'a karşı id yenilenir). */
function covisca_login_user(int $userId, ?string $email = null, ?int $epoch = null): void {
    covisca_session_start();
    session_regenerate_id(true);
    $_SESSION['user_id'] = $userId;
    if ($email !== null) {
        $_SESSION['email'] = $email;
    }
    if ($epoch !== null) {
        $_SESSION['epoch'] = $epoch;
    }
}

/** Oturumun epoch damgasını günceller (şifre değişiminden sonra). */
function covisca_session_set_epoch(int $epoch): void {
    covisca_session_start();
    $_SESSION['epoch'] = $epoch;
}

/** Oturumdaki kullanıcı id; yoksa null. */
function covisca_current_user(): ?int {
    covisca_session_start();
    return isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
}

function covisca_logout(): void {
    covisca_session_start();
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    }
    session_destroy();
}
