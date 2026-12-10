<?php
declare(strict_types=1);

/*
 * covisca — Super Admin CLI.
 *
 *   php admin.php create <email> <parola> <ad> <rol>   → ilk/ek yönetici
 *   php admin.php list                                 → yöneticiler
 *   php admin.php reset2fa <id>                        → 2FA sıfırla
 *   php admin.php disable <id>                         → hesabı kapat
 *   php admin.php purge                                → süresi gelen hesap silmelerini uygula
 */

if (PHP_SAPI !== 'cli') { http_response_code(403); exit("Bu betik yalnızca komut satırından çalıştırılabilir.\n"); }

require_once __DIR__ . '/lib/crypto.php';
require_once __DIR__ . '/lib/db.php';
require_once __DIR__ . '/lib/admin.php';

$db = covisca_db();
$cmd = $argv[1] ?? 'help';

if ($cmd === 'create') {
    $email = (string)($argv[2] ?? '');
    $pass = (string)($argv[3] ?? '');
    $name = (string)($argv[4] ?? '');
    $role = (string)($argv[5] ?? 'super_admin');
    $r = admin_user_create($db, $email, $pass, $name, $role);
    if (empty($r['ok'])) { fwrite(STDERR, 'Hata: ' . ($r['error'] ?? '?') . "\n"); exit(1); }
    echo "Yönetici oluşturuldu: #" . (int)$r['id'] . " ($role)\n";
    echo "İlk girişte 2FA kurulumu zorunludur: /admin/giris\n";
    exit(0);
}

if ($cmd === 'list') {
    foreach ($db->query('SELECT id, email, name, role, is_active, twofa_enabled, last_login_at FROM admin_users ORDER BY id') as $a) {
        printf("#%d %-32s %-18s %-10s aktif=%d 2fa=%d son=%s\n",
            $a['id'], $a['email'], (string)$a['name'], $a['role'], $a['is_active'], $a['twofa_enabled'], (string)($a['last_login_at'] ?? '-'));
    }
    exit(0);
}

if ($cmd === 'reset2fa') {
    $id = (int)($argv[2] ?? 0);
    if ($id <= 0) { fwrite(STDERR, "Kullanım: php admin.php reset2fa <id>\n"); exit(2); }
    admin_twofa_reset($db, $id, 'cli');
    echo "2FA sıfırlandı: #$id\n";
    exit(0);
}

if ($cmd === 'disable') {
    $id = (int)($argv[2] ?? 0);
    $db->prepare('UPDATE admin_users SET is_active = 0, updated_at = ? WHERE id = ?')->execute([gmdate('Y-m-d H:i:s'), $id]);
    echo "Hesap kapatıldı: #$id\n";
    exit(0);
}

if ($cmd === 'purge') {
    $r = admin_purge_due_deletions($db);
    echo json_encode($r, JSON_UNESCAPED_UNICODE), "\n";
    exit(0);
}

echo "Kullanım:\n  php admin.php create <email> <parola> <ad> <rol>\n  php admin.php list\n  php admin.php reset2fa <id>\n  php admin.php disable <id>\n  php admin.php purge\n";
exit(0);
