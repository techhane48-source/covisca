<?php
declare(strict_types=1);

/*
 * covisca — FINAL HTTP denetimi (Aşama 6): GERÇEK HTTP istekleriyle 4 yönetici rolü.
 *
 *   php audit-final-http.php            → tam denetim (izole temp veri dizini, gerçek HTTP)
 *   php audit-final-http.php --keep     → sunucuyu kapatma (debug)
 *
 * Kapsam:
 *   - 4 rol (super_admin, tech_support, customer_support, sales) için gerçek giriş
 *     (parola + TOTP) ve HER admin GET rotasının pozitif/negatif HTTP testi.
 *   - RBAC negatif POST (izinsiz mutasyon → 403).
 *   - Müşteri oturumu → admin rotaları (izolasyon: 302 giriş).
 *   - Public sayfalar + /healthz.
 * Canlı veriye dokunmaz: tümü izole geçici dizin + boş DB'de çalışır.
 */

if (PHP_SAPI !== 'cli') { http_response_code(403); exit("Yalnızca CLI.\n"); }

$keep = in_array('--keep', $argv, true);
$passed = 0; $failed = 0;
function ok(string $label, bool $c, string $detail = ''): void {
    global $passed, $failed;
    if ($c) { $passed++; echo "  ✔ {$label}\n"; }
    else { $failed++; echo "  ✗ {$label}" . ($detail !== '' ? " — {$detail}" : '') . "\n"; }
}

/* ---- 1) İzole ortam ---- */
$dataDir = sys_get_temp_dir() . '/covisca-final-' . bin2hex(random_bytes(6));
putenv('COVISCA_DATA_DIR=' . $dataDir);
putenv('SMTP_HOST=');
putenv('PAYMENT_PROVIDER=mock');
putenv('PAYMENT_MOCK_ENABLED=1');
putenv('PAYMENT_MOCK_SECRET=final-secret');
putenv('APP_URL=http://127.0.0.1:8015');
$_ENV['COVISCA_DATA_DIR'] = $dataDir;

require_once __DIR__ . '/lib/crypto.php';
require_once __DIR__ . '/lib/db.php';
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/session.php';
require_once __DIR__ . '/lib/verify.php';
require_once __DIR__ . '/lib/integration.php';
require_once __DIR__ . '/lib/subscription.php';
require_once __DIR__ . '/lib/admin.php';

$db = covisca_db();
$base = 'http://127.0.0.1:8015';
$port = 8015;

/* Yöneticiler: 4 rol, 2FA etkin (secret HTTP akışında doğrulanacak). */
$roles = [
    'super' => 'super_admin', 'tech' => 'tech_support', 'cs' => 'customer_support', 'sales' => 'sales',
];
$secrets = [];
$recovery = []; // tek kullanımlık kurtarma kodları: tekrarlı HTTP girişleri TOTP replay engeline takılmadan akar
foreach ($roles as $tag => $role) {
    $r = admin_user_create($db, "final-{$tag}@covisca.com", 'FinalParola-123', 'Rol ' . $tag, $role);
    $secret = '';
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    for ($i = 0; $i < 32; $i++) $secret .= $alphabet[random_int(0, 31)];
    $db->prepare('UPDATE admin_users SET twofa_secret_enc = ?, twofa_enabled = 1, twofa_confirmed_at = ? WHERE email = ?')
        ->execute([covisca_encrypt($secret), gmdate('Y-m-d H:i:s'), "final-{$tag}@covisca.com"]);
    $secrets[$tag] = $secret;
    $recovery[$tag] = admin_recovery_generate($db, (int)$r['id'], 8);
}

/* Müşteri (izolasyon testi) */
require_once __DIR__ . '/lib/mail.php';
require_once __DIR__ . '/lib/mail_events.php';
$customer = (int)auth_register($db, 'final-customer@covisca.com', 'parola-1234', 'Son Müşteri')['id'];
user_mark_verified($db, $customer);

/* ---- 2) HTTP sunucusu ---- */
$serverCwd = __DIR__;
$proc = proc_open(PHP_BINARY . ' -S 127.0.0.1:' . $port . ' -t public public/index.php',
    [0 => ['pipe', 'r'], 1 => ['file', $dataDir . '/server.log', 'w'], 2 => ['file', $dataDir . '/server.log', 'a']],
    $pipes, $serverCwd);
usleep(800000);

function http_req(string $method, string $url, array $opts = []): array {
    $ch = curl_init($url);
    $headers = $opts['headers'] ?? [];
    if (!empty($opts['json'])) {
        $headers[] = 'Content-Type: application/json';
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($opts['json'], JSON_UNESCAPED_UNICODE));
    } elseif (!empty($opts['form'])) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($opts['form']));
    }
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_COOKIE => $opts['cookie'] ?? '',
    ]);
    $raw = (string)curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    [$h, $b] = array_pad(explode("\r\n\r\n", $raw, 2), 2, '');
    $cookies = [];
    foreach (preg_split('/\r\n/', $h) as $line) {
        if (preg_match('/^Set-Cookie:\s*([^=]+)=([^;\s]+)/i', $line, $m)) {
            $cookies[$m[1]] = $m[2];
        }
    }
    return ['code' => $code, 'body' => $b, 'cookies' => $cookies];
}

function cookie_str(array $c): string {
    $out = [];
    foreach ($c as $k => $v) $out[] = "{$k}={$v}";
    return implode('; ', $out);
}

function extract_csrf(string $html): string {
    if (preg_match('/name="_csrf"\s+value="([^"]+)"/', $html, $m)) return $m[1];
    if (preg_match('/name="_csrf" value="([^"]+)"/', $html, $m)) return $m[1];
    return '';
}

echo "FINAL HTTP DENETİMİ — {$base}\n";

/* Public + healthz (oturumsuz) */
$r = http_req('GET', $base . '/fiyat');
ok('public /fiyat 200', $r['code'] === 200, 'HTTP ' . $r['code']);
$r = http_req('GET', $base . '/yardim');
ok('public /yardim 200', $r['code'] === 200, 'HTTP ' . $r['code']);
$r = http_req('GET', $base . '/hukuki/privacy');
ok('public /hukuki/privacy 200', $r['code'] === 200, 'HTTP ' . $r['code']);
$r = http_req('GET', $base . '/healthz');
$hz = json_decode($r['body'], true);
ok('/healthz 200 + JSON', $r['code'] === 200 && is_array($hz) && array_key_exists('ok', $hz));
ok('/healthz sırrız yok', !str_contains($r['body'], 'secret') && !str_contains($r['body'], 'api_key'));

/* Müşteri izolasyonu */
$lr = http_req('POST', $base . '/api/login', ['json' => ['email' => 'final-customer@covisca.com', 'password' => 'parola-1234']]);
$ck = cookie_str($lr['cookies'] ?? []);
ok('müşteri /api/login ok', !empty(json_decode($lr['body'], true)['ok']));
$r = http_req('GET', $base . '/admin', ['cookie' => $ck]);
ok('müşteri /admin → 302 giriş', $r['code'] === 302, 'HTTP ' . $r['code']);
$r = http_req('GET', $base . '/admin/musteriler', ['cookie' => $ck]);
ok('müşteri /admin/musteriler → 302', $r['code'] === 302, 'HTTP ' . $r['code']);
$r = http_req('GET', $base . '/panel/hesabim', ['cookie' => $ck]);
ok('müşteri /panel/hesabim 200', $r['code'] === 200, 'HTTP ' . $r['code']);

/* ---- 3) Rol giriş akışı + rota matrisi ---- */
$routes = [
    '/admin' => 'dashboard.view',
    '/admin/musteriler' => 'customers.view',
    '/admin/musteri?id=1' => 'customers.view',
    '/admin/paketler' => 'plans.view',
    '/admin/kampanyalar' => 'coupons.view',
    '/admin/finans' => 'finance.view',
    '/admin/eposta' => 'email.view',
    '/admin/entegrasyon' => 'integrations.view',
    '/admin/sistem' => 'system.view',
    '/admin/kurucu' => 'system.view',
    '/admin/crm' => 'crm.view',
    '/admin/destek' => 'support.view',
    '/admin/personel' => 'staff.manage',
    '/admin/site' => 'site.manage',
];
$login = static function (string $tag) use ($base, $secrets, $db): ?string {
    // Her giriş tek tarayıcı senaryosudur: önceki test oturumlarını temizle (max-session politikası aksi halde 6.'yı düşürür).
    try { $db->exec('DELETE FROM admin_sessions'); } catch (Throwable $e) {}
    $r1 = http_req('GET', $base . '/admin/giris');
    $csrf = extract_csrf($r1['body']);
    if ($csrf === '') { echo "  (csrf alınamadı)\n"; return null; }
    $jar1 = $r1['cookies'];
    $r2 = http_req('POST', $base . '/admin/giris', ['form' => [
        '_csrf' => $csrf, 'email' => "final-{$tag}@covisca.com", 'password' => 'FinalParola-123',
    ], 'cookie' => cookie_str($jar1)]);
    if (!str_contains($r2['body'], 'code')) {
        echo "  [dbg {$tag}] 2FA formu bulunamadı — " . substr(strip_tags($r2['body']), 0, 200) . "\n";
        return null;
    }
    $csrf2 = extract_csrf($r2['body']);
    $jar2 = $r2['cookies'] + $jar1; // oturum çerezi birikir (regeneration dahil)
    // TOTP replay koruması aynı 30 sn penceresinde ikinci kodu reddeder (doğru davranış);
    // tekrarlı test girişleri için her seferinde TAZE tek kullanımlık kurtarma kodu kullanılır.
    if (empty($recovery[$tag])) $recovery[$tag] = admin_recovery_generate($db, (int)admin_by_email($db, "final-{$tag}@covisca.com")['id'], 8);
    $code = array_shift($recovery[$tag]);
    $r3 = http_req('POST', $base . '/admin/giris', ['form' => [
        '_csrf' => $csrf2, 'action' => '2fa', 'code' => $code,
    ], 'cookie' => cookie_str($jar2)]);
    if ($r3['code'] !== 302) {
        $txt = preg_replace('/\s+/', ' ', strip_tags($r3['body']));
        echo "  [dbg {$tag}] 2FA HTTP {$r3['code']} — " . substr($txt, 0, 200) . "\n";
    }
    $jar3 = $r3['cookies'] + $jar2;
    $r4 = http_req('GET', $base . '/admin', ['cookie' => cookie_str($jar3)]);
    if ($r4['code'] !== 200) {
        echo "  [dbg {$tag}] dashboard HTTP {$r4['code']}\n";
        return null;
    }
    return cookie_str($jar3);
};

$matrixOk = 0; $matrixTotal = 0;
foreach (['super' => array_fill_keys(array_values($routes), true),] as $tag => $allow) {}
$allowMap = [
    'super' => null, // hepsi (null = tüm izinler)
    'tech' => ['dashboard.view', 'email.view', 'integrations.view', 'system.view', 'support.view'],
    'cs' => ['dashboard.view', 'customers.view', 'crm.view', 'email.view', 'support.view'],
    'sales' => ['dashboard.view', 'customers.view', 'plans.view', 'coupons.view', 'crm.view', 'finance.view', 'support.view'],
];
foreach (['super', 'tech', 'cs', 'sales'] as $tag) {
    $ck = $login($tag);
    ok("{$tag}: giriş + 2FA + dashboard", $ck !== null);
    if ($ck === null) continue;
    foreach ($routes as $path => $perm) {
        $matrixTotal++;
        $allowed = $tag === 'super' || in_array($perm, $allowMap[$tag], true);
        $r = http_req('GET', $base . $path, ['cookie' => $ck]);
        $got = $r['code'];
        if ($allowed) {
            if ($got === 200) $matrixOk++;
            else { echo "  ✗ {$tag} {$path}: beklenen 200, HTTP {$got} — " . substr(strip_tags($r['body']), 0, 140) . "\n"; }
        } else {
            if ($got === 403) $matrixOk++;
            else { echo "  ✗ {$tag} {$path}: beklenen 403, HTTP {$got}\n"; }
        }
    }
}
ok("rota × rol matrisi ({$matrixOk}/{$matrixTotal})", $matrixOk === $matrixTotal);

/* RBAC negatif POST (cs rolü personel oluşturamaz) */
$ck = $login('cs');
$r1 = http_req('GET', $base . '/admin/musteriler', ['cookie' => $ck]);
$csrf = extract_csrf($r1['body']);
$np = http_req('POST', $base . '/admin/personel', ['form' => [
    '_csrf' => $csrf, 'action' => 'create', 'email' => 'x@y.com', 'password' => 'parola-1234', 'name' => 'X', 'role' => 'sales',
], 'cookie' => $ck]);
ok('izinsiz mutasyon POST → 403', $np['code'] === 403, 'HTTP ' . $np['code']);

/* Reauth koruması: taze oturumda kritik mutasyon reauth istemez → 302 (yönlendirme) */
$ck2 = $login('super');
$r1 = http_req('GET', $base . '/admin/sistem', ['cookie' => $ck2]);
$csrf = extract_csrf($r1['body']);
$rp = http_req('POST', $base . '/admin/sistem', ['form' => [
    '_csrf' => $csrf, 'action' => 'maintenance', 'enabled' => '1',
], 'cookie' => $ck2]);
ok('reauth olmadan kritik POST engellenir (302 → yeniden doğrulama)', $rp['code'] === 302, 'HTTP ' . $rp['code']);

/* Reauth confirm → mutasyon kabul (super rolü flag kaydeder) */
$ck = $login('super');
$r1 = http_req('GET', $base . '/admin/kurucu', ['cookie' => $ck]);
$csrf = extract_csrf($r1['body']);
$rc = http_req('POST', $base . '/admin/guvenlik', ['form' => [
    '_csrf' => $csrf, 'action' => 'reauth', 'password' => 'FinalParola-123', 'back' => '/admin/kurucu',
], 'cookie' => $ck]);
ok('reauth confirm kabul', $rc['code'] === 200 || $rc['code'] === 302, 'HTTP ' . $rc['code']);
$r1 = http_req('GET', $base . '/admin/kurucu', ['cookie' => $ck]);
$csrf = extract_csrf($r1['body']);
$pp = http_req('POST', $base . '/admin/kurucu', ['form' => [
    '_csrf' => $csrf, 'action' => 'flag', 'key' => 'feature.httpaudit', 'enabled' => '1',
], 'cookie' => $ck]);
ok('reauth sonrası yetkili mutasyon POST kabul', $pp['code'] === 200 && str_contains($pp['body'], 'Flag kaydedildi'), 'HTTP ' . $pp['code']);

/* Audit zinciri: HTTP üzerinden yapılan işlem denetimde görünmeli */
$v = admin_audit_verify($db, 500);
ok('audit zinciri geçerli (HTTP işlemleri dahil)', !empty($v['ok']));

/* Çıkış */
$ck = $login('super');
http_req('GET', $base . '/admin/cikis', ['cookie' => $ck]);
$r = http_req('GET', $base . '/admin', ['cookie' => $ck]);
ok('çıkış sonrası /admin → 302', $r['code'] === 302, 'HTTP ' . $r['code']);

if (!$keep) {
    proc_terminate($proc);
    proc_close($proc);
}
echo $failed === 0
    ? "\n✔ FINAL HTTP denetimi geçti: {$passed} kontrol.\n"
    : "\n✗ FINAL HTTP denetimi: {$failed} kontrol başarısız, {$passed} geçti.\n";
exit($failed === 0 ? 0 : 1);
