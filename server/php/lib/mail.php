<?php
declare(strict_types=1);

/*
 * covisca — merkezî e-posta servisi.
 *
 * - manifest.json: 13 şablonun konusu + zorunlu değişkenleri
 * - render: {{DEĞİŞKEN}} doldurma, HTML kaçışı, URL doğrulama, eksik değişkende GÖNDERMEME
 * - MIME: multipart/alternative (düz metin + HTML) + multipart/related (CID logo/görsel)
 * - kuyruk: mail_outbox (idempotency + backoff + deneme limiti)
 * - doğrulama kodu / şifre sıfırlama gibi SIR içeren postalar doğrudan gönderilir, kuyruğa yazılmaz.
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/env.php';
require_once __DIR__ . '/mailer.php';
require_once __DIR__ . '/engine.php';

const MAIL_LOGO_CID = 'covisca-logo';
const MAIL_HERO_CID = 'covisca-hero';

/** Şablon manifesti (id → tanım). */
function mail_manifest(): array {
    static $cache = null;
    if ($cache !== null) return $cache;

    $file = __DIR__ . '/../app/mail/manifest.json';
    $raw = is_file($file) ? (string)file_get_contents($file) : '';
    $rows = json_decode($raw, true);
    $cache = [];
    if (is_array($rows)) {
        foreach ($rows as $row) {
            if (is_array($row) && isset($row['id'])) $cache[(string)$row['id']] = $row;
        }
    }
    return $cache;
}

/** Otomatik doldurulan değişkenler (manifestte zorunlu sayılmaz). */
function mail_auto_vars(): array {
    return ['LOGO_URL', 'HERO_URL', 'YEAR'];
}

/** İsteğe bağlı değişkenler (boşsa doğal selamlama kullanılır). */
function mail_optional_vars(): array {
    return ['CUSTOMER_NAME'];
}

/** URL türündeki değişkenler (şema doğrulaması yapılır). */
function mail_url_vars(): array {
    return ['DASHBOARD_URL', 'RESET_URL', 'SECURITY_URL', 'BILLING_URL', 'PLANS_URL',
            'REPORT_URL', 'INTEGRATIONS_URL', 'INVOICE_URL'];
}

/** Yıl (dinamik). */
function mail_year(): string {
    return date('Y');
}

/** Para biçimi: "1.234,56 ₺". */
function mail_money(float $v): string {
    return calc_format($v) . ' ₺';
}

/** Yüzde: "%12,34". */
function mail_pct(float $v): string {
    return '%' . calc_format($v);
}

/** Tarih (Europe/Istanbul): "10 Aralık 2026". */
function mail_date(string $value): string {
    $ts = strtotime($value);
    if ($ts === false) return $value;
    $months = [1 => 'Ocak', 'Şubat', 'Mart', 'Nisan', 'Mayıs', 'Haziran',
               'Temmuz', 'Ağustos', 'Eylül', 'Ekim', 'Kasım', 'Aralık'];
    return date('j', $ts) . ' ' . $months[(int)date('n', $ts)] . ' ' . date('Y', $ts);
}

/** Tarih + saat (Europe/Istanbul): "10 Aralık 2026 · 14:35". */
function mail_datetime(string $value): string {
    $ts = strtotime($value);
    if ($ts === false) return $value;
    return mail_date($value) . ' · ' . date('H:i', $ts);
}

/** Müşteri görünen adı (users.name; yoksa boş → doğal selamlama). */
function mail_customer_name(PDO $db, int $userId): string {
    $st = $db->prepare('SELECT name FROM users WHERE id = ?');
    $st->execute([$userId]);
    $name = (string)($st->fetchColumn() ?: '');
    $name = trim($name);
    if ($name === '') return '';
    // Tek satır, makul uzunluk
    $name = preg_replace('/\s+/u', ' ', $name) ?? $name;
    return mb_substr($name, 0, 80);
}

/**
 * Mağaza adı. Kayıtlı ad yoksa: raporlarda "Trendyol", tekil uyarılarda "Mağaza #ID".
 */
function mail_store_name(PDO $db, int $userId, string $marketplace = 'trendyol', bool $withId = false): string {
    $st = $db->prepare('SELECT seller_id, store_name FROM integrations WHERE user_id = ? AND marketplace = ? ORDER BY id LIMIT 1');
    $st->execute([$userId, $marketplace]);
    $row = $st->fetch(PDO::FETCH_ASSOC) ?: [];
    $name = trim((string)($row['store_name'] ?? ''));
    if ($name !== '') return $name;

    $sellerId = trim((string)($row['seller_id'] ?? ''));
    if ($withId) {
        return $sellerId !== '' ? 'Mağaza #' . $sellerId : 'Mağazanız';
    }
    return 'Trendyol';
}

/** Şablondaki görselleri CID eki olarak tanımlar. */
function mail_inline_assets(string $templateId): array {
    $dir = __DIR__ . '/../app/mail/assets';
    $assets = [
        ['cid' => MAIL_LOGO_CID, 'path' => $dir . '/logo.png', 'type' => 'image/png', 'name' => 'covisca-logo.png'],
    ];
    if ($templateId === '01-dogrulama') {
        $assets[] = ['cid' => MAIL_HERO_CID, 'path' => $dir . '/verification-hero.jpg', 'type' => 'image/jpeg', 'name' => 'covisca-guvenlik.jpg'];
    }
    return $assets;
}

/** URL güvenli mi (http/https + boşluk/tırnak yok)? */
function mail_url_ok(string $url): bool {
    return preg_match('#^https?://[^\s"\'<>]+$#i', $url) === 1;
}

/**
 * Şablonu doldurur.
 * @return array{ok:bool, subject?:string, html?:string, text?:string, error?:string, missing?:array<int,string>}
 */
function mail_render(string $templateId, array $vars): array {
    $templates = mail_manifest();
    if (!isset($templates[$templateId])) {
        return ['ok' => false, 'error' => 'Bilinmeyen e-posta şablonu: ' . $templateId];
    }
    $tpl = $templates[$templateId];

    $auto = array_merge(mail_auto_vars(), mail_optional_vars());
    $required = [];
    foreach ((array)($tpl['variables'] ?? []) as $key) {
        if (!in_array($key, $auto, true)) $required[] = (string)$key;
    }

    $missing = [];
    foreach ($required as $key) {
        if (!array_key_exists($key, $vars)) { $missing[] = $key; continue; }
        $value = $vars[$key];
        if ($value === null || (is_string($value) && trim($value) === '')) $missing[] = $key;
    }
    if ($missing) {
        return ['ok' => false, 'error' => 'Eksik değişken: ' . implode(', ', $missing), 'missing' => $missing];
    }

    // URL değişkenleri doğrulanır (güvenilmeyen değer linke giremez).
    foreach (mail_url_vars() as $key) {
        if (!array_key_exists($key, $vars)) continue;
        if (!mail_url_ok((string)$vars[$key])) {
            return ['ok' => false, 'error' => 'Geçersiz URL değişkeni: ' . $key];
        }
    }

    $htmlVars = [];
    $textVars = [];
    foreach ($vars as $key => $value) {
        if (!is_scalar($value)) continue;
        $str = (string)$value;
        $htmlVars['{{' . $key . '}}'] = htmlspecialchars($str, ENT_QUOTES, 'UTF-8');
        $textVars['{{' . $key . '}}'] = $str;
    }
    $htmlVars['{{LOGO_URL}}'] = 'cid:' . MAIL_LOGO_CID;
    $htmlVars['{{HERO_URL}}'] = 'cid:' . MAIL_HERO_CID;
    $htmlVars['{{YEAR}}'] = mail_year();
    $htmlVars['{{CUSTOMER_NAME}}'] = htmlspecialchars(
        isset($vars['CUSTOMER_NAME']) ? (string)$vars['CUSTOMER_NAME'] : '', ENT_QUOTES, 'UTF-8');
    $textVars['{{LOGO_URL}}'] = '';
    $textVars['{{HERO_URL}}'] = '';
    $textVars['{{YEAR}}'] = mail_year();
    $textVars['{{CUSTOMER_NAME}}'] = isset($vars['CUSTOMER_NAME']) ? (string)$vars['CUSTOMER_NAME'] : '';

    $dir = __DIR__ . '/../app/mail/';
    $htmlFile = $dir . (string)$tpl['html'];
    $textFile = $dir . (string)$tpl['text'];
    $htmlRaw = is_file($htmlFile) ? (string)file_get_contents($htmlFile) : '';
    $textRaw = is_file($textFile) ? (string)file_get_contents($textFile) : '';
    if ($htmlRaw === '') {
        return ['ok' => false, 'error' => 'Şablon dosyası bulunamadı: ' . (string)$tpl['html']];
    }

    $html = strtr($htmlRaw, $htmlVars);
    $text = strtr($textRaw, $textVars);

    // Ad yoksa doğal selamlama: "Merhaba ," → "Merhaba,"
    if (!isset($vars['CUSTOMER_NAME']) || trim((string)$vars['CUSTOMER_NAME']) === '') {
        $html = preg_replace('/Merhaba\s+,/u', 'Merhaba,', $html) ?? $html;
        $text = preg_replace('/Merhaba\s+,/u', 'Merhaba,', $text) ?? $text;
    }

    // Doldurulmamış yer tutucu kaldıysa gönderme (şablon/manifest uyumsuzluğu).
    if (preg_match('/\{\{[A-Z0-9_]+\}\}/', $html, $m) || preg_match('/\{\{[A-Z0-9_]+\}\}/', $text, $m2)) {
        $left = $m[0] ?? $m2[0];
        return ['ok' => false, 'error' => 'Şablonda doldurulmamış değişken kaldı: ' . $left];
    }

    return [
        'ok' => true,
        'subject' => (string)$tpl['subject'],
        'html' => $html,
        'text' => $text,
    ];
}

/** Rastgele MIME sınırı. */
function mail_boundary(string $prefix = 'covisca'): string {
    return $prefix . '-' . bin2hex(random_bytes(12));
}

/**
 * MIME gövdesi kurar: multipart/alternative (± multipart/related CID görseller).
 * @param array<int, array{cid:string,path:string,type:string,name:string}> $inline
 * @return array{content_type:string, body:string}
 */
function mail_build_mime(string $html, string $text, array $inline = []): array {
    $altBoundary = mail_boundary('alt');
    $textPart = "Content-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
        . chunk_split(base64_encode($text), 76, "\r\n");
    $htmlPart = "Content-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
        . chunk_split(base64_encode($html), 76, "\r\n");

    $alt = "--{$altBoundary}\r\n{$textPart}\r\n--{$altBoundary}\r\n{$htmlPart}\r\n--{$altBoundary}--\r\n";

    if (!$inline) {
        return ['content_type' => 'multipart/alternative; boundary="' . $altBoundary . '"', 'body' => $alt];
    }

    $relBoundary = mail_boundary('rel');
    $body = "--{$relBoundary}\r\n"
        . "Content-Type: multipart/alternative; boundary=\"{$altBoundary}\"\r\n\r\n"
        . $alt . "\r\n";

    foreach ($inline as $img) {
        $path = (string)$img['path'];
        $data = is_file($path) ? (string)file_get_contents($path) : '';
        if ($data === '') continue;
        $type = (string)$img['type'];
        $name = (string)$img['name'];
        $cid = (string)$img['cid'];
        $body .= "--{$relBoundary}\r\n"
            . "Content-Type: {$type}; name=\"{$name}\"\r\n"
            . "Content-Transfer-Encoding: base64\r\n"
            . "Content-ID: <{$cid}>\r\n"
            . "Content-Disposition: inline; filename=\"{$name}\"\r\n\r\n"
            . chunk_split(base64_encode($data), 76, "\r\n") . "\r\n";
    }
    $body .= "--{$relBoundary}--\r\n";

    return ['content_type' => 'multipart/related; boundary="' . $relBoundary . '"', 'body' => $body];
}

/**
 * Şablonu render edip MIME ile birlikte döndürür.
 * @return array{ok:bool, subject?:string, mime?:array, error?:string}
 */
function mail_prepare(string $templateId, array $vars): array {
    $r = mail_render($templateId, $vars);
    if (empty($r['ok'])) return ['ok' => false, 'error' => (string)($r['error'] ?? 'render hatası')];

    return [
        'ok' => true,
        'subject' => (string)$r['subject'],
        'mime' => mail_build_mime((string)$r['html'], (string)$r['text'], mail_inline_assets($templateId)),
    ];
}

/**
 * SIR içeren postalar (doğrulama kodu, şifre sıfırlama) doğrudan gönderilir.
 * Kuyruğa yazılmaz; böylece kod/token veritabanında düz metin olarak durmaz.
 *
 * @return array{ok:bool, error?:string}
 */
function mail_send_direct(PDO $db, int $userId, string $templateId, string $to, array $vars): array {
    $cfg = mail_config($db, $userId);
    if (!mail_configured($cfg)) {
        return ['ok' => false, 'error' => 'SMTP yapılandırılmamış (sunucu .env veya Ayarlar → E-posta).'];
    }

    $prepared = mail_prepare($templateId, $vars);
    if (empty($prepared['ok'])) return ['ok' => false, 'error' => (string)$prepared['error']];

    $res = smtp_send_mime($cfg, $to, (string)$prepared['subject'], (array)$prepared['mime']);

    // Denetim kaydı: değişkenler (kod/token) SAKLANMAZ.
    mail_outbox_log($db, $userId, $templateId, $to, [], !empty($res['ok']),
        !empty($res['ok']) ? null : (string)($res['error'] ?? 'bilinmeyen hata'));

    return ['ok' => !empty($res['ok']), 'error' => $res['error'] ?? null];
}

/**
 * Otomatik tetikleyici açık mı? (Admin e-posta merkezinden yönetilir.)
 * Güvenlik e-postaları (01 doğrulama, 03 sıfırlama, 04 yeni cihaz) kapatılamaz.
 */
function mail_trigger_enabled(PDO $db, string $templateId): bool {
    if (in_array($templateId, ['01-dogrulama', '03-sifre-sifirlama', '04-yeni-giris'], true)) return true;
    static $cache = [];
    if (array_key_exists($templateId, $cache)) return $cache[$templateId];
    $key = 'mail_trigger_' . $templateId;
    try {
        $st = $db->prepare('SELECT value FROM system_settings WHERE key = ? LIMIT 1');
        $st->execute([$key]);
        $v = $st->fetchColumn();
        $cache[$templateId] = $v === false ? true : (string)$v === '1';
    } catch (Throwable $e) {
        $cache[$templateId] = true;
    }
    return $cache[$templateId];
}

/** Kuyruğa (outbox) e-posta ekler. Aynı dedupe anahtarı ikinci kez eklenmez. */
function mail_enqueue(PDO $db, int $userId, string $templateId, string $to, array $vars,
                      ?string $dedupeKey = null, int $delaySeconds = 0): ?int {
    if (!mail_trigger_enabled($db, $templateId)) return null;
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) return null;
    if (!isset(mail_manifest()[$templateId])) return null;

    $now = time();
    $nextAt = gmdate('Y-m-d H:i:s', $now + max(0, $delaySeconds));
    $json = json_encode($vars, JSON_UNESCAPED_UNICODE);

    // Idempotency: aynı anahtar ikinci kez eklenmez.
    if ($dedupeKey !== null) {
        $st = $db->prepare('SELECT 1 FROM mail_outbox WHERE dedupe_key = ?');
        $st->execute([$dedupeKey]);
        if ($st->fetchColumn()) return null;
    }

    try {
        $db->prepare(
            "INSERT INTO mail_outbox (user_id, template, to_email, vars, dedupe_key, status, attempts, next_at, created_at)
             VALUES (?, ?, ?, ?, ?, 'pending', 0, ?, datetime('now'))"
        )->execute([$userId, $templateId, $to, (string)$json, $dedupeKey, $nextAt]);
    } catch (PDOException $e) {
        // Yarış durumunda unique index korur.
        return null;
    }

    $id = (int)$db->lastInsertId();
    return $id > 0 ? $id : null;
}

/** Denetim kaydı (doğrudan gönderimler için). */
function mail_outbox_log(PDO $db, int $userId, string $templateId, string $to, array $vars,
                         bool $ok, ?string $error = null): void {
    $db->prepare(
        "INSERT INTO mail_outbox (user_id, template, to_email, vars, status, attempts, next_at, last_error, sent_at, created_at)
         VALUES (?, ?, ?, ?, ?, 1, datetime('now'), ?, ?, datetime('now'))"
    )->execute([
        $userId,
        $templateId,
        $to,
        json_encode($vars, JSON_UNESCAPED_UNICODE),
        $ok ? 'sent' : 'failed',
        $error !== null ? mb_substr($error, 0, 500) : null,
        $ok ? gmdate('Y-m-d H:i:s') : null,
    ]);
}

/** Bekleyen kuyruğu işler (cron: 5 dakikada bir). */
function mail_process_queue(PDO $db, int $limit = 25): array {
    $stats = ['sent' => 0, 'failed' => 0, 'skipped' => 0, 'retry' => 0];
    $now = gmdate('Y-m-d H:i:s');

    $st = $db->prepare(
        "SELECT * FROM mail_outbox WHERE status = 'pending' AND next_at <= ? ORDER BY id LIMIT " . max(1, min(200, $limit))
    );
    $st->execute([$now]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);

    // Deneme aralıkları (saniye): 1 dk, 5 dk, 15 dk, 1 saat, 3 saat
    $backoff = [60, 300, 900, 3600, 10800];
    $maxAttempts = count($backoff);

    foreach ($rows as $row) {
        $id = (int)$row['id'];
        $uid = (int)$row['user_id'];
        $vars = json_decode((string)$row['vars'], true);
        if (!is_array($vars)) $vars = [];

        $cfg = mail_config($db, $uid);
        if (!mail_configured($cfg)) {
            $stats['skipped']++;
            continue;
        }

        $prepared = mail_prepare((string)$row['template'], $vars);
        if (empty($prepared['ok'])) {
            // Kalıcı hata: yeniden denemek anlamsız → failed.
            $db->prepare("UPDATE mail_outbox SET status = 'failed', last_error = ? WHERE id = ?")
                ->execute([mb_substr((string)$prepared['error'], 0, 500), $id]);
            $stats['failed']++;
            continue;
        }

        $res = smtp_send_mime($cfg, (string)$row['to_email'], (string)$prepared['subject'], (array)$prepared['mime']);
        $attempts = (int)$row['attempts'] + 1;

        if (!empty($res['ok'])) {
            $db->prepare("UPDATE mail_outbox SET status = 'sent', attempts = ?, sent_at = ?, last_error = NULL WHERE id = ?")
                ->execute([$attempts, gmdate('Y-m-d H:i:s'), $id]);
            $stats['sent']++;
            continue;
        }

        $err = mb_substr((string)($res['error'] ?? 'bilinmeyen hata'), 0, 500);
        if ($attempts >= $maxAttempts) {
            $db->prepare("UPDATE mail_outbox SET status = 'failed', attempts = ?, last_error = ? WHERE id = ?")
                ->execute([$attempts, $err, $id]);
            $stats['failed']++;
        } else {
            $delay = $backoff[min($attempts, count($backoff) - 1)];
            $db->prepare("UPDATE mail_outbox SET attempts = ?, next_at = ?, last_error = ? WHERE id = ?")
                ->execute([$attempts, gmdate('Y-m-d H:i:s', time() + $delay), $err, $id]);
            $stats['retry']++;
        }
    }

    return $stats;
}

/** Kuyrukta bekleyen / hatalı sayıları (panelde göstermek için). */
function mail_outbox_stats(PDO $db, int $userId): array {
    $st = $db->prepare(
        "SELECT status, COUNT(*) c FROM mail_outbox WHERE user_id = ? AND status IN ('pending','failed') GROUP BY status"
    );
    $st->execute([$userId]);
    $out = ['pending' => 0, 'failed' => 0];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[(string)$r['status']] = (int)$r['c'];
    }
    return $out;
}
