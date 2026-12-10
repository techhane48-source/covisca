<?php
declare(strict_types=1);

/*
 * covisca — CHECKOUT iki adımlı akış GERÇEK HTTP E2E (Aşama 6+, izole ortam).
 *
 *   php audit-checkout-http.php
 *
 * Kapsam:
 *   1. Giriş (müşteri oturumu) → GET checkout → ADIM 1 (kupon + profil POST, op=preview)
 *      → sunucu onay kaydı token'ı HTML'den alınır → kuponlu kesin tutar ekranda.
 *   2. ADIM 2 (op=confirm, onay kutusu) → mock provider yönlendirmesi → mock ödeme → /odeme/sonuc paid.
 *   3. S2: değişen tutar — adım 1 sonrası paket fiyatı DB'den değiştirilir → eski confirm_token ile
 *      confirm → "Tutar değişti" hatası + yeniden onay zorunlu.
 *   4. S3: checkout kaydında pre_billing_json + consent_versions_json (8 sürüm) — DB'den doğrulanır.
 *   5. Profil yalnız adım 1'de kaydedilir (adım 2'de name alanı POST edilse bile değişmez).
 * Canlı veriye dokunmaz: izole temp veri dizini. Gerçek iyzico değil (mock sağlayıcı).
 */

if (PHP_SAPI !== 'cli') { http_response_code(403); exit("Yalnızca CLI.\n"); }

$passed = 0; $failed = 0;
function ok(string $label, bool $c, string $detail = ''): void {
    global $passed, $failed;
    if ($c) { $passed++; echo "  ✔ {$label}\n"; }
    else { $failed++; echo "  ✗ {$label}" . ($detail !== '' ? " — {$detail}" : '') . "\n"; }
}

$dataDir = sys_get_temp_dir() . '/covisca-ck-' . bin2hex(random_bytes(6));
putenv('COVISCA_DATA_DIR=' . $dataDir);
putenv('SMTP_HOST=');
putenv('PAYMENT_PROVIDER=mock');
putenv('PAYMENT_MOCK_ENABLED=1');
putenv('PAYMENT_MOCK_SECRET=ck-http-secret');
putenv('APP_URL=http://127.0.0.1:8024');
$_ENV['COVISCA_DATA_DIR'] = $dataDir;

require_once __DIR__ . '/lib/crypto.php';
require_once __DIR__ . '/lib/db.php';
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/session.php';
require_once __DIR__ . '/lib/verify.php';
require_once __DIR__ . '/lib/integration.php';
require_once __DIR__ . '/lib/subscription.php';
require_once __DIR__ . '/lib/mail.php';
require_once __DIR__ . '/lib/mail_events.php';
require_once __DIR__ . '/lib/billing.php';

$db = covisca_db();

/* Seed: müşteri + doğrulama + mağaza */
$uid = (int)auth_register($db, 'ck-http@covisca.com', 'parola-1234', 'Checkout HTTP')['id'];
user_mark_verified($db, $uid);
$store = (int)integration_save($db, $uid, 'trendyol', '500100', 'k', 's', 'HTTP Mağaza')['id'];
$db->prepare("UPDATE integrations SET status = 'ok' WHERE id = ?")->execute([$store]);
$db->prepare("INSERT INTO coupons (code, type, value, max_uses, is_active, created_at) VALUES ('HTTP20','percent',20,0,1,?)")
   ->execute([gmdate('Y-m-d H:i:s')]);
$db->prepare("INSERT INTO coupons (code, type, value, max_uses, is_active, created_at) VALUES ('HTTP30','percent',30,0,1,?)")
   ->execute([gmdate('Y-m-d H:i:s')]);

$port = 8024;
$base = "http://127.0.0.1:{$port}";
$proc = proc_open(PHP_BINARY . " -S 127.0.0.1:{$port} -t public public/index.php",
    [1 => ['file', $dataDir . '/server.log', 'w'], 2 => ['file', $dataDir . '/server.log', 'a']], $pipes, __DIR__);
usleep(900000);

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
        if (preg_match('/^Set-Cookie:\s*([^=]+)=([^;\s]+)/i', $line, $m)) $cookies[$m[1]] = $m[2];
    }
    $loc = '';
    if (preg_match('/^Location:\s*(\S+)/im', $h, $lm)) $loc = trim($lm[1]);
    return ['code' => $code, 'body' => $b, 'cookies' => $cookies, 'location' => $loc];
}
function cookie_str(array $c): string { $o = []; foreach ($c as $k => $v) $o[] = "$k=$v"; return implode('; ', $o); }
function extract_csrf(string $html): string {
    return preg_match('/name="_csrf"\s+value="([^"]+)"/', $html, $m) ? $m[1] : '';
}
function extract_hidden(string $html, string $name): string {
    return preg_match('/name="' . $name . '"\s+value="([^"]*)"/', $html, $m) ? $m[1] : '';
}

echo "CHECKOUT HTTP E2E — {$base}\n";

/* Giriş */
$lr = http_req('POST', $base . '/api/login', ['json' => ['email' => 'ck-http@covisca.com', 'password' => 'parola-1234']]);
$ck = cookie_str($lr['cookies'] ?? []);
ok('müşteri girişi', !empty(json_decode($lr['body'], true)['ok']));

/* ADIM 1: kuponlu preview */
$r1 = http_req('GET', $base . '/panel/abonelik/satin-al?plan=starter&period=monthly', ['cookie' => $ck]);
$csrf = extract_csrf($r1['body']);
ok('checkout sayfası 200', $r1['code'] === 200, 'HTTP ' . $r1['code']);
$p1 = http_req('POST', $base . '/panel/abonelik/satin-al', ['form' => [
    '_csrf' => $csrf, 'op' => 'preview', 'plan' => 'starter', 'period' => 'monthly',
    'integration_id' => (string)$store, 'coupon' => 'HTTP20',
    'name' => 'Http', 'surname' => 'Test', 'gsm' => '+905550000000',
    'identity_number' => '12345678901', 'address' => 'Adres 1', 'city' => 'İstanbul', 'country' => 'Türkiye',
], 'cookie' => $ck]);
if (!str_contains($p1['body'], 'Ön Bilgilendirme Formu')) { echo '  [dbg adım1] ' . substr(preg_replace('/\s+/', ' ', strip_tags($p1['body'])), 0, 220) . "\n"; }
ok('adım 1 → ön bilgilendirme ekranı', $p1['code'] === 200 && str_contains($p1['body'], 'Ön Bilgilendirme Formu'), 'HTTP ' . $p1['code']);
ok('kupon uygulanmış kesin tutar görünür (399,92 ₺)', str_contains($p1['body'], '399,92'));
$confirmToken = extract_hidden($p1['body'], 'confirm_token');
ok('sunucu onay token\'ı HTML\'de', $confirmToken !== '' && preg_match('/^[a-f0-9]{32}$/', $confirmToken) === 1);

/* ADIM 2: onay → mock yönlendirme */
$p2 = http_req('POST', $base . '/panel/abonelik/satin-al', ['form' => [
    '_csrf' => $csrf, 'op' => 'confirm', 'plan' => 'starter', 'period' => 'monthly',
    'integration_id' => (string)$store, 'coupon' => 'HTTP20',
    'confirm_token' => $confirmToken, 'pre_billing_consent' => '1',
], 'cookie' => $ck]);
$loc = (string)($p2['location'] ?? '');
ok('adım 2 → mock ödeme yönlendirmesi', $p2['code'] === 302 && str_contains($loc, '/odeme/mock'), 'HTTP ' . $p2['code'] . ' loc=' . $loc);
preg_match('/token=([A-Za-z0-9_\-]+)/', $loc, $tm);
$token = $tm[1] ?? '';

/* Mock ödeme + sonuç */
$mp = http_req('POST', $base . '/odeme/mock', ['form' => ['_csrf' => $csrf, 'token' => $token, 'outcome' => 'success'], 'cookie' => $ck]);
ok('mock ödeme kabul', $mp['code'] === 302);
$rs = http_req('GET', $base . '/odeme/sonuc?token=' . urlencode($token), ['cookie' => $ck]);
ok('ödeme sonucu: paid', $rs['code'] === 200 && str_contains($rs['body'], 'Ödeme alındı'), 'HTTP ' . $rs['code']);

/* S3: kabul kaydı checkout'ta */
$row = $db->prepare('SELECT pre_billing_json, consent_versions_json, amount FROM payment_checkouts WHERE token = ?');
$row->execute([$token]);
$row = $row->fetch(PDO::FETCH_ASSOC);
if ($row === false) { echo "  [dbg] checkout satırı yok\n"; }
$snap = $row !== false ? json_decode((string)$row['pre_billing_json'], true) : null;
$vers = $row !== false ? json_decode((string)$row['consent_versions_json'], true) : null;
$vers = json_decode((string)$row['consent_versions_json'], true);
ok('S3: ön bilgilendirme kaydı', isset($snap['text']) && str_contains((string)$snap['text'], 'Ön Bilgilendirme Formu'));
ok('S3: kayıtlı toplam kuponlu', (string)(float)$snap['total'] === '399.92', (string)($snap['total'] ?? ''));
ok('S3: 8 sözleşme sürümü', is_array($vers) && count($vers) === 8 && !in_array('', $vers, true));

/* S2: tutar değişimi → eski token ile confirm red (taze kupon: HTTP20 ilk satın almada tüketildi) */
$co2 = http_req('POST', $base . '/panel/abonelik/satin-al', ['form' => [
    '_csrf' => $csrf, 'op' => 'preview', 'plan' => 'starter', 'period' => 'monthly',
    'integration_id' => (string)$store, 'coupon' => 'HTTP30',
    'name' => 'Http', 'surname' => 'Test', 'gsm' => '+905550000000',
    'identity_number' => '12345678901', 'address' => 'Adres 1', 'city' => 'İstanbul', 'country' => 'Türkiye',
], 'cookie' => $ck]);
$tok2 = extract_hidden($co2['body'], 'confirm_token');
// Fiyatı DB'den değiştir (sağlayıcı form/teklif değişir)
$db->prepare('UPDATE plans SET price_monthly = 799 WHERE code = ?')->execute(['starter']);
$p2b = http_req('POST', $base . '/panel/abonelik/satin-al', ['form' => [
    '_csrf' => $csrf, 'op' => 'confirm', 'plan' => 'starter', 'period' => 'monthly',
    'integration_id' => (string)$store, 'coupon' => 'HTTP30',
    'confirm_token' => $tok2, 'pre_billing_consent' => '1',
], 'cookie' => $ck]);
if (!str_contains($p2b['body'], 'Tutar deği')) { $al = ''; if (preg_match('/alert bad\">([^<]*)</', $p2b['body'], $am)) $al = $am[1]; echo '  [dbg S2] alert=[' . $al . '] op-havuzu: preview=' . (str_contains($p2b['body'], 'kesin tutarı gör') ? '1' : '0') . ' confirm=' . (str_contains($p2b['body'], 'aboneliği başlat') ? '1' : '0') . "\n"; }
ok('S2: tutar değişti → red + yeniden onay', $p2b['code'] === 200 && str_contains($p2b['body'], 'Tutar deği'), 'HTTP ' . $p2b['code']);
ok('S2: yeni onay token\'ı verildi (yeniden onay ekranı)', extract_hidden($p2b['body'], 'confirm_token') !== '' && extract_hidden($p2b['body'], 'confirm_token') !== $tok2);
$db->prepare('UPDATE plans SET price_monthly = 499.90 WHERE code = ?')->execute(['starter']);

/* Profil yalnız adım 1'de kaydedilir */
$prof = billing_profile($db, $uid);
ok('profil adım 1\'de kaydedildi', $prof !== null && (string)$prof['name'] === 'Http');
// adım 2'de farklı name POST edilse bile değişmez
$p2c = http_req('POST', $base . '/panel/abonelik/satin-al', ['form' => [
    '_csrf' => $csrf, 'op' => 'confirm', 'plan' => 'starter', 'period' => 'monthly',
    'integration_id' => (string)$store, 'coupon' => 'HTTP20',
    'name' => 'DEĞİŞMEZ', 'confirm_token' => extract_hidden($co2['body'], 'confirm_token'), 'pre_billing_consent' => '1',
], 'cookie' => $ck]);
$prof2 = billing_profile($db, $uid);
ok('adım 2 profil güncellemez', (string)$prof2['name'] === 'Http', (string)($prof2['name'] ?? ''));

proc_terminate($proc);
proc_close($proc);

echo $failed === 0
    ? "\n✔ CHECKOUT HTTP E2E geçti: {$passed} kontrol.\n"
    : "\n✗ CHECKOUT HTTP E2E: {$failed} kontrol başarısız, {$passed} geçti.\n";
exit($failed === 0 ? 0 : 1);
