<?php
declare(strict_types=1);

/* Geçici: Ayarlar > E-posta "Test e-postası gönder" uçtan uca testi. */

$base = 'http://localhost:8010';
$port = (int)($argv[1] ?? 2526);
$jar = sys_get_temp_dir() . '/covisca-mail.txt';
@unlink($jar);
function rq(string $url, array $opt = []): array {
    global $jar;
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar,
        CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 120] + $opt);
    $b = (string)curl_exec($ch); $c = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); curl_close($ch);
    return [$c, $b];
}
function csrf(string $h): string { return preg_match('/name="_csrf" value="([^"]+)"/', $h, $m) ? $m[1] : ''; }

[, $h] = rq($base . '/giris');
[, $h] = rq($base . '/giris', [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query([
    'action' => 'login', '_csrf' => csrf($h), 'email' => 'live-test-1081168@covisca.com', 'password' => 'test-parola-123',
])]);
[, $page] = rq($base . '/panel/ayarlar?tab=eposta');
$token = csrf($page);

$post = [
    '_csrf' => $token, 'tab' => 'eposta',
    'smtp_host' => '127.0.0.1', 'smtp_port' => (string)$port, 'smtp_user' => '',
    'smtp_secure' => 'none', 'mail_from' => 'bildirim@covisca.local', 'mail_from_name' => 'covisca',
    'mail_daily' => '1', 'smtp_test' => '1',
    'flags' => ['returns' => '1'],
];
[$c, $after] = rq($base . '/panel/ayarlar?tab=eposta', [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($post)]);
$msg = '';
if (preg_match('/flash[^>]*>(.*?)</s', $after, $m)) $msg = trim(strip_tags($m[1]));
if ($msg === '' && preg_match('/alert[^>]*>(.*?)</s', $after, $m)) $msg = trim(strip_tags($m[1]));
echo "http=$c mesaj=" . substr($msg, 0, 160) . "\n";
echo 'SMTP alanları=' . (str_contains($after, 'smtp_host') ? 'var' : 'YOK') . "\n";
