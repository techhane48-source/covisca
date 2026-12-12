<?php
declare(strict_types=1);

/*
 * covisca — e-posta gönderimi (bağımlılıksız SMTP istemcisi).
 * Hostinger paylaşımlı hostingde composer yok; fsockopen + STARTTLS/SSL + AUTH LOGIN kullanılır.
 *
 * İki katman:
 *   - smtp_send()      : tek parça HTML (eski çağrılar / Ayarlar test butonu)
 *   - smtp_send_mime() : hazır MIME gövdesi (multipart/alternative + related, CID görseller)
 *
 * Yapılandırma önceliği: sunucu ortam değişkenleri (.env) → kullanıcı ayarları (DB).
 */

require_once __DIR__ . '/settings.php';
require_once __DIR__ . '/env.php';

/**
 * Etkin SMTP yapılandırması (şifre çözülmüş).
 * .env tanımlıysa oradan, değilse kullanıcı ayarlarından okunur.
 *
 * @return array{host:string,port:int,user:string,pass:string,secure:string,from:string,from_name:string,daily:int,source:string}
 */
function mail_config(PDO $db, int $userId): array {
    $s = settings_get($db, $userId);

    $envHost = covisca_env('SMTP_HOST', '');
    $useEnv = $envHost !== '';

    if ($useEnv) {
        $secureRaw = strtolower(covisca_env('SMTP_SECURE', 'true'));
        $secure = in_array($secureRaw, ['true', 'ssl', 'tls-implicit', '1', 'yes'], true) ? 'ssl'
            : ($secureRaw === 'false' || $secureRaw === 'none' || $secureRaw === '0' ? 'none' : 'tls');
        $port = covisca_env_int('SMTP_PORT', $secure === 'ssl' ? 465 : 587);
        $from = covisca_env('MAIL_FROM_ADDRESS', covisca_env('SMTP_USER', ''));
        return [
            'host' => $envHost,
            'port' => $port,
            'user' => covisca_env('SMTP_USER', ''),
            'pass' => covisca_env('SMTP_PASSWORD', ''),
            'secure' => $secure,
            'from' => $from,
            'from_name' => covisca_env('MAIL_FROM_NAME', 'covisca'),
            'daily' => (int)$s['mail_daily'],
            'source' => 'env',
        ];
    }

    $pass = '';
    if (($s['smtp_pass_enc'] ?? '') !== '') {
        try { $pass = (string)covisca_decrypt((string)$s['smtp_pass_enc']); } catch (Throwable $e) { $pass = ''; }
    }
    return [
        'host' => (string)$s['smtp_host'],
        'port' => (int)$s['smtp_port'],
        'user' => (string)$s['smtp_user'],
        'pass' => $pass,
        'secure' => (string)$s['smtp_secure'],
        'from' => (string)$s['mail_from'],
        'from_name' => (string)$s['mail_from_name'],
        'daily' => (int)$s['mail_daily'],
        'source' => 'db',
    ];
}

/** SMTP yapılandırılmış mı? */
function mail_configured(array $cfg): bool {
    return $cfg['host'] !== '' && $cfg['port'] > 0 && $cfg['from'] !== '';
}

/** SMTP sunucusundan yanıt okur (çok satırlı 250-... desteği). */
function smtp_read($fp): string {
    $out = '';
    while (($line = fgets($fp, 2048)) !== false) {
        $out .= $line;
        if (strlen($line) < 4 || $line[3] !== '-') break;
    }
    return $out;
}

/**
 * Zarf + kimlik doğrulama + DATA. Gövde tamamen hazır mesaj (başlıklar dahil).
 * @return array{ok:bool, error?:string, log?:array<string>}
 */
function smtp_deliver(array $cfg, string $to, string $message): array {
    if (!mail_configured($cfg)) return ['ok' => false, 'error' => 'SMTP ayarları eksik (sunucu / gönderen adresi).'];
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) return ['ok' => false, 'error' => 'Alıcı e-posta adresi geçersiz.'];

    $host = (string)$cfg['host'];
    $port = (int)$cfg['port'];
    $secure = (string)$cfg['secure'];
    $remote = ($secure === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;

    $ctx = stream_context_create(['ssl' => [
        'SNI_enabled' => true,
        'peer_name' => $host,
        // Sertifika doğrulaması AÇIK (talimat: TLS doğrulamasını kapatma).
        'verify_peer' => true,
        'verify_peer_name' => true,
    ]]);
    $errno = 0; $errstr = '';
    $fp = @stream_socket_client($remote, $errno, $errstr, 20, STREAM_CLIENT_CONNECT, $ctx);
    if (!$fp) return ['ok' => false, 'error' => 'SMTP bağlantısı kurulamadı: ' . $errstr];
    stream_set_timeout($fp, 20);

    $log = [];
    $expect = static function ($fp, array $codes, string $step) use (&$log): ?string {
        $resp = smtp_read($fp);
        $log[] = $step . ' << ' . trim($resp);
        $code = (int)substr($resp, 0, 3);
        return in_array($code, $codes, true) ? null : ($step . ' başarısız (SMTP ' . $code . '): ' . trim($resp));
    };
    $say = static function ($fp, string $cmd, bool $hide = false) use (&$log): void {
        $log[] = '>> ' . ($hide ? '***' : trim($cmd));
        fwrite($fp, $cmd . "\r\n");
    };
    $fail = static function (string $err, $fp, array $log): array {
        @fwrite($fp, "QUIT\r\n");
        @fclose($fp);
        return ['ok' => false, 'error' => $err, 'log' => $log];
    };

    if (($e = $expect($fp, [220], 'bağlantı')) !== null) return $fail($e, $fp, $log);

    $ehloHost = parse_url(covisca_app_url(), PHP_URL_HOST);
    $ehlo = 'EHLO ' . ($ehloHost !== null && $ehloHost !== false && $ehloHost !== '' ? $ehloHost : 'covisca.local');
    $say($fp, $ehlo);
    if (($e = $expect($fp, [250], 'EHLO')) !== null) return $fail($e, $fp, $log);

    if ($secure === 'tls') {
        $say($fp, 'STARTTLS');
        if (($e = $expect($fp, [220], 'STARTTLS')) !== null) return $fail($e, $fp, $log);
        $crypto = STREAM_CRYPTO_METHOD_TLS_CLIENT;
        if (defined('STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT')) $crypto |= STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT;
        if (!@stream_socket_enable_crypto($fp, true, $crypto)) return $fail('TLS el sıkışması başarısız.', $fp, $log);
        $log[] = 'TLS OK';
        $say($fp, $ehlo);
        if (($e = $expect($fp, [250], 'EHLO(TLS)')) !== null) return $fail($e, $fp, $log);
    }

    if ($cfg['user'] !== '') {
        $say($fp, 'AUTH LOGIN');
        if (($e = $expect($fp, [334], 'AUTH LOGIN')) !== null) return $fail($e, $fp, $log);
        $say($fp, base64_encode((string)$cfg['user']), true);
        if (($e = $expect($fp, [334], 'AUTH kullanıcı')) !== null) return $fail($e, $fp, $log);
        $say($fp, base64_encode((string)$cfg['pass']), true);
        if (($e = $expect($fp, [235], 'AUTH şifre')) !== null) return $fail($e, $fp, $log);
    }

    $from = (string)$cfg['from'];
    $say($fp, 'MAIL FROM:<' . $from . '>');
    if (($e = $expect($fp, [250], 'MAIL FROM')) !== null) return $fail($e, $fp, $log);
    $say($fp, 'RCPT TO:<' . $to . '>');
    if (($e = $expect($fp, [250, 251], 'RCPT TO')) !== null) return $fail($e, $fp, $log);
    $say($fp, 'DATA');
    if (($e = $expect($fp, [354], 'DATA')) !== null) return $fail($e, $fp, $log);

    // Satır başındaki noktaları kaçır (SMTP dot-stuffing)
    $data = preg_replace('/^\./m', '..', $message);
    fwrite($fp, $data . "\r\n.\r\n");
    if (($e = $expect($fp, [250], 'gövde')) !== null) return $fail($e, $fp, $log);

    $say($fp, 'QUIT');
    @fclose($fp);
    return ['ok' => true, 'log' => $log];
}

/** Ortak başlıklar (Date / From / To / Subject). */
function smtp_headers(array $cfg, string $to, string $subject, string $extraContentType): string {
    $fromName = (string)$cfg['from_name'] !== '' ? (string)$cfg['from_name'] : 'covisca';
    $headers = [
        'Date: ' . date('r'),
        'From: =?UTF-8?B?' . base64_encode($fromName) . '?= <' . $cfg['from'] . '>',
        'To: <' . $to . '>',
        'Subject: =?UTF-8?B?' . base64_encode($subject) . '?=',
        'MIME-Version: 1.0',
        $extraContentType,
        'Message-ID: <' . bin2hex(random_bytes(10)) . '@' . (parse_url(covisca_app_url(), PHP_URL_HOST) ?: 'covisca') . '>',
        'X-Mailer: covisca',
        'Auto-Submitted: auto-generated',
    ];
    return implode("\r\n", $headers);
}

/**
 * E-posta gönderir (tek parça HTML). Geriye dönük uyumlu imza.
 * @return array{ok:bool, error?:string, log?:array<string>}
 */
function smtp_send(array $cfg, string $to, string $subject, string $html): array {
    if (!mail_configured($cfg)) return ['ok' => false, 'error' => 'SMTP ayarları eksik (sunucu / gönderen adresi).'];
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) return ['ok' => false, 'error' => 'Alıcı e-posta adresi geçersiz.'];

    $headers = smtp_headers($cfg, $to, $subject, "Content-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64");
    $body = chunk_split(base64_encode($html), 76, "\r\n");
    return smtp_deliver($cfg, $to, $headers . "\r\n\r\n" . $body);
}

/**
 * Hazır MIME mesajı gönderir (mail_build_mime çıktısı).
 * @param array{content_type:string, body:string} $mime
 * @return array{ok:bool, error?:string, log?:array<string>}
 */
function smtp_send_mime(array $cfg, string $to, string $subject, array $mime): array {
    if (!mail_configured($cfg)) return ['ok' => false, 'error' => 'SMTP ayarları eksik (sunucu / gönderen adresi).'];
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) return ['ok' => false, 'error' => 'Alıcı e-posta adresi geçersiz.'];

    $headers = smtp_headers($cfg, $to, $subject, 'Content-Type: ' . $mime['content_type']);
    return smtp_deliver($cfg, $to, $headers . "\r\n\r\n" . $mime['body']);
}

/** Basit HTML gövde şablonu (eski çağrılar için). */
function mail_wrap(string $title, string $innerHtml): string {
    return '<div style="font-family:Arial,Helvetica,sans-serif;max-width:640px;margin:0 auto;color:#222">'
        . '<div style="background-color:#2563eb;background-image:linear-gradient(110deg,#3B82F6,#8B5CF6);color:#fff;padding:14px 18px;border-radius:8px 8px 0 0;font-weight:700">'
        . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</div>'
        . '<div style="border:1px solid #eee;border-top:0;border-radius:0 0 8px 8px;padding:16px 18px">'
        . $innerHtml . '</div></div>';
}
