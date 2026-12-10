<?php
declare(strict_types=1);

/*
 * covisca — Super Admin CLI.
 *
 *   php admin.php create <email> <ad-soyad> [rol]     → ilk/ek yönetici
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
    // Güvenli mod: parola CLI argümanında VERİLMEZ (shell geçmişine düşer).
    $email = trim((string)($argv[2] ?? ''));
    $name = trim((string)($argv[3] ?? ''));
    $role = trim((string)($argv[4] ?? 'super_admin'));
    if ($email === '' || $name === '') {
        fwrite(STDERR, "Kullanım: php admin.php create <email> <ad-soyad> [rol]\n");
        fwrite(STDERR, "Parola argüman olarak alınmaz; güvenli şekilde gizli girişle sorulur.\n");
        exit(2);
    }
    if (isset($argv[5])) {
        fwrite(STDERR, "Güvenlik: parola CLI argümanı desteklenmiyor. Parola interaktif sorulacak.\n");
        exit(2);
    }
    $pass = '';
    if (function_exists('readline')) {
        // readline bazı ortamlarda parolayı gösterir; mümkünse gizli sor.
    }
    if (strncasecmp(PHP_OS, 'WIN', 3) === 0) {
        // PowerShell gizli okuma (geçmişe düşmez)
        $ps = 'powershell -NoProfile -Command "$p = Read-Host \'Yonetici parolasi\' -AsSecureString; $b=[Runtime.InteropServices.Marshal]::SecureStringToBSTR($p); try { [Runtime.InteropServices.Marshal]::PtrToStringBSTR($b) } finally { [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($b) }"';
        $pass = (string)shell_exec($ps);
        $pass = rtrim($pass, "\r\n");
        $ps2 = 'powershell -NoProfile -Command "$p = Read-Host \'Parola tekrar\' -AsSecureString; $b=[Runtime.InteropServices.Marshal]::SecureStringToBSTR($p); try { [Runtime.InteropServices.Marshal]::PtrToStringBSTR($b) } finally { [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($b) }"';
        $pass2 = rtrim((string)shell_exec($ps2), "\r\n");
    } else {
        // Linux/Hostinger: TTY varsa stty ile echo kapatılır; yoksa parola boru hattından okunur.
        $isTty = function_exists('stream_isatty') ? @stream_isatty(STDIN) : (function_exists('posix_isatty') && @posix_isatty(STDIN));
        $readSecret = static function (string $label) use ($isTty): string {
            fwrite(STDOUT, $label);
            $echoOff = false;
            if ($isTty) {
                @shell_exec('stty -echo 2>/dev/null');
                $echoOff = true;
            }
            $line = fgets(STDIN);
            if ($echoOff) {
                @shell_exec('stty echo 2>/dev/null');
                fwrite(STDOUT, "\n");
            }
            return rtrim((string)$line, "\r\n");
        };
        $pass = $readSecret('Yönetici parolası: ');
        $pass2 = $readSecret('Parola tekrar: ');
    }

    if ($pass === '' || $pass !== $pass2) { fwrite(STDERR, "Hata: parola boş veya eşleşmiyor.\n"); exit(1); }
    $r = admin_user_create($db, $email, $pass, $name, $role);
    $pass = $pass2 = '';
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
    if ($id <= 0) { fwrite(STDERR, "Kullanım: php admin.php disable <id>\n"); exit(2); }
    $r = admin_user_update($db, $id, ['is_active' => false]);
    if (empty($r['ok'])) { fwrite(STDERR, 'Hata: ' . ($r['error'] ?? '?') . "\n"); exit(1); }
    echo "Hesap kapatıldı ve oturumları sonlandırıldı: #$id\n";
    exit(0);
}

if ($cmd === 'purge') {
    $r = admin_purge_due_deletions($db);
    echo json_encode($r, JSON_UNESCAPED_UNICODE), "\n";
    exit(0);
}

echo "Kullanım:\n  php admin.php create <email> <ad-soyad> [rol]\n  php admin.php list\n  php admin.php reset2fa <id>\n  php admin.php disable <id>\n  php admin.php purge\n";
exit(0);
