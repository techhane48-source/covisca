<?php
declare(strict_types=1);

/*
 * covisca — API katmanı altın testi (oturum + işleyiciler, HTTP olmadan).
 */

require __DIR__ . '/../lib/crypto.php';
require __DIR__ . '/../lib/db.php';
require __DIR__ . '/../lib/auth.php';
require __DIR__ . '/../lib/integration.php';
require __DIR__ . '/../lib/trendyol.php';
require __DIR__ . '/../lib/hb.php';
require __DIR__ . '/../lib/sync.php';
require __DIR__ . '/../lib/session.php';
require __DIR__ . '/../lib/handlers.php';

$passed = 0;
$failed = 0;
function check(string $label, string $actual, string $expected): void {
    global $passed, $failed;
    if ($actual === $expected) { $passed++; }
    else { $failed++; fwrite(STDERR, "  ✗ {$label}: beklenen \"{$expected}\", alınan \"{$actual}\"\n"); }
}

/* --- 1) Oturum --- */
{
    covisca_login_user(5);
    check('session login set', (string)covisca_current_user(), '5');
    covisca_logout();
    check('session logout temizler', covisca_current_user() === null ? '1' : '0', '1');
}

/* --- 2) register / login işleyicileri --- */
{
    $mem = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    covisca_migrate($mem);

    $r = handle_register($mem, ['email' => 'API@COVISCA.com', 'password' => '12345678']);
    check('register işleyici ok', $r['ok'] ? '1' : '0', '1');

    $dup = handle_register($mem, ['email' => 'api@covisca.com', 'password' => '12345678']);
    check('register mükerrer reddedilir', $dup['ok'] ? '0' : '1', '1');

    $l = handle_login($mem, ['email' => 'api@covisca.com', 'password' => '12345678']);
    check('login işleyici ok', $l['ok'] ? '1' : '0', '1');
    check('login id', (string)$l['id'], '1');

    $bad = handle_login($mem, ['email' => 'api@covisca.com', 'password' => 'yanlis']);
    check('login yanlış parola reddedilir', $bad['ok'] ? '0' : '1', '1');
}

/* --- 3) integration işleyicisi (sahte tester ile) --- */
{
    $mem = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    covisca_migrate($mem);
    $r = handle_register($mem, ['email' => 'z@covisca.com', 'password' => '12345678']);
    $uid = (int)$r['id'];

    $okTester = function () { return ['ok' => true]; };
    $s = handle_integration_save($mem, $uid, [
        'marketplace' => 'trendyol', 'seller_id' => '7', 'api_key' => 'k', 'api_secret' => 's',
    ], $okTester);
    check('integration işleyici ok', $s['ok'] ? '1' : '0', '1');
    check('integration bağlı', $s['connected'] ? '1' : '0', '1');

    $creds = integration_credentials($mem, $uid, 'trendyol');
    check('kayıtlı anahtar çözülür', (string)$creds['api_key'], 'k');
}

if ($failed > 0) {
    fwrite(STDERR, "{$failed} kontrol BAŞARISIZ.\n");
    exit(1);
}
echo "✔ PHP API katmanı testi geçti: {$passed} kontrol.\n";
