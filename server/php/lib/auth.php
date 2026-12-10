<?php
declare(strict_types=1);

/*
 * covisca — üyelik (kayıt/giriş). Parola: password_hash (bcrypt).
 * Oturum/fiş akışı ayrı katmanda; bu modül salt doğrulama + kayıt mantığı taşır.
 */

/**
 * @return array{ok:bool, id?:int, error?:string}
 */
function auth_register(PDO $db, string $email, string $password, string $name = ''): array {
    $email = mb_strtolower(trim($email));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return ['ok' => false, 'error' => 'Geçersiz e-posta adresi.'];
    }
    if (strlen($password) < 8) {
        return ['ok' => false, 'error' => 'Parola en az 8 karakter olmalı.'];
    }
    $st = $db->prepare('SELECT 1 FROM users WHERE email = ?');
    $st->execute([$email]);
    if ($st->fetchColumn()) {
        return ['ok' => false, 'error' => 'Bu e-posta zaten kayıtlı.'];
    }
    $hash = password_hash($password, PASSWORD_DEFAULT);
    $name = trim(preg_replace('/\s+/u', ' ', $name) ?? $name);
    $ins = $db->prepare('INSERT INTO users (email, password_hash, name, last_login_at) VALUES (?, ?, ?, ?)');
    $ins->execute([$email, $hash, $name !== '' ? mb_substr($name, 0, 80) : null, gmdate('Y-m-d H:i:s')]);
    return ['ok' => true, 'id' => (int)$db->lastInsertId()];
}

/**
 * @return array{ok:bool, id?:int, email?:string, error?:string}
 */
function auth_login(PDO $db, string $email, string $password): array {
    $email = mb_strtolower(trim($email));
    $st = $db->prepare('SELECT id, email, password_hash FROM users WHERE email = ?');
    $st->execute([$email]);
    $row = $st->fetch();
    // e-posta/parola ayrımını dışarı sızdırma
    if (!$row || !password_verify($password, (string)$row['password_hash'])) {
        return ['ok' => false, 'error' => 'E-posta veya parola hatalı.'];
    }
    $db->prepare('UPDATE users SET last_login_at = ? WHERE id = ?')
        ->execute([gmdate('Y-m-d H:i:s'), (int)$row['id']]);
    return ['ok' => true, 'id' => (int)$row['id'], 'email' => (string)$row['email']];
}

/** Kullanıcı adı (e-posta selamlaması için); yoksa boş. */
function auth_name(PDO $db, int $userId): string {
    $st = $db->prepare('SELECT name FROM users WHERE id = ?');
    $st->execute([$userId]);
    return trim((string)($st->fetchColumn() ?: ''));
}

/** @return array{ok:bool, error?:string} */
function auth_set_name(PDO $db, int $userId, string $name): array {
    $name = trim(preg_replace('/\s+/u', ' ', $name) ?? $name);
    if (mb_strlen($name) > 80) {
        return ['ok' => false, 'error' => 'Ad soyad en fazla 80 karakter olabilir.'];
    }
    $db->prepare('UPDATE users SET name = ? WHERE id = ?')
        ->execute([$name !== '' ? $name : null, $userId]);
    return ['ok' => true];
}
