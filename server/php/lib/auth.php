<?php
declare(strict_types=1);

/*
 * covisca — üyelik (kayıt/giriş). Parola: password_hash (bcrypt).
 * Oturum/fiş akışı ayrı katmanda; bu modül salt doğrulama + kayıt mantığı taşır.
 */

/**
 * @return array{ok:bool, id?:int, error?:string}
 */
function auth_register(PDO $db, string $email, string $password): array {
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
    $ins = $db->prepare('INSERT INTO users (email, password_hash) VALUES (?, ?)');
    $ins->execute([$email, $hash]);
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
    return ['ok' => true, 'id' => (int)$row['id'], 'email' => (string)$row['email']];
}
