<?php
declare(strict_types=1);

/**
 * covisca — hata izleme (harici servis yok; SQLite + admin panel + e-posta uyarısı).
 *
 * - Web isteklerindeki fatal/warning/exception'ları yakalar (shutdown handler dahil)
 * - error_events tablosuna yazar; AYNI hata tekrarlarını count ile birleştirir (spam yok)
 * - /admin/hatalar sayfasında son hatalar görüntülenir
 * - Saatte en fazla 1 kez: yeni/fırlayan hata türü varsa kurucuya e-posta (cron notify üzerinden)
 */

function monitor_log(PDO $db, string $level, string $message, string $file = '', int $line = 0, string $url = '', int $userId = 0): void {
    try {
        $db->prepare(
            "INSERT INTO error_events (first_seen, last_seen, level, message_hash, message, file, line, url, user_id, hits)
             VALUES (:n, :n, :l, :h, :m, :f, :i, :u, :uid, 1)
             ON CONFLICT(message_hash) DO UPDATE SET
                last_seen = excluded.last_seen,
                hits = hits + 1,
                url = excluded.url,
                user_id = excluded.user_id"
        )->execute([
            ':n' => gmdate('Y-m-d H:i:s'),
            ':l' => $level,
            ':h' => hash('sha256', $level . '|' . $message . '|' . basename($file) . '|' . $line),
            ':m' => mb_substr($message, 0, 500),
            ':f' => mb_substr($file, -120),
            ':i' => $line,
            ':u' => mb_substr($url, 0, 200),
            ':uid' => $userId,
        ]);
    } catch (Throwable $e) {
        // izleme kendisi hata üretmesin
    }
}

/** Web tarafı için kayıt (URL + kullanıcı bilgisiyle). */
function monitor_boot(PDO $db): void {
    if (PHP_SAPI === 'cli') return;

    $capture = static function (string $level, string $message, string $file = '', int $line = 0) use ($db): void {
        $url = ($_SERVER['REQUEST_URI'] ?? '') . (isset($_SERVER['REQUEST_METHOD']) ? ' [' . $_SERVER['REQUEST_METHOD'] . ']' : '');
        $uid = 0;
        if (isset($_SESSION['user_id'])) $uid = (int)$_SESSION['user_id'];
        monitor_log($db, $level, $message, $file, $line, $url, $uid);
    };

    // Ölümcül hatalar (bellek/time-out dahil) — kapanışta yakalanır
    register_shutdown_function(static function () use ($capture): void {
        $e = error_get_last();
        if ($e === null) return;
        if (!in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) return;
        $capture('fatal', $e['message'], (string)$e['file'], (int)$e['line']);
    });

    // Yakalanmamış exception
    set_exception_handler(static function (Throwable $e) use ($capture): void {
        $capture('exception', $e->getMessage(), $e->getFile(), $e->getLine());
        // varsayılan davranışı bozmayalım: hatayı tekrar fırlatma — HTTP 500 HTML dönsün
        if (!headers_sent()) http_response_code(500);
        echo '<!doctype html><meta charset="utf-8"><title>Hata</title><div style="font-family:sans-serif;padding:40px">Bir hata oluştu. Sorun kaydedildi; en kısa sürede düzelteceğiz. <a href="/">Geri dön</a></div>';
        exit(1);
    });

    // Uyarılar (E_WARNING vb.) — fatal olmayanlar sessiz kayda düşer
    set_error_handler(static function (int $no, string $str, string $file = '', int $line = 0) use ($capture): bool {
        if (!(error_reporting() & $no)) return false; // @ bastırılanlar kaydedilmez
        if (in_array($no, [E_WARNING, E_USER_WARNING, E_NOTICE, E_USER_NOTICE, E_DEPRECATED, E_USER_DEPRECATED], true)) {
            $level = in_array($no, [E_WARNING, E_USER_WARNING], true) ? 'warning' : 'notice';
            $capture($level, $str, $file, $line);
            return true; // standart çıktıyı bastır (duyuru ekrana sızmaz)
        }
        return false; // diğerlerini PHP'ye bırak
    });
}

/** Son hatalar (admin panel). */
function monitor_recent(PDO $db, int $limit = 50): array {
    try {
        return $db->query(
            "SELECT level, message, file, line, url, user_id, hits, first_seen, last_seen
             FROM error_events ORDER BY last_seen DESC LIMIT {$limit}"
        )->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return [];
    }
}

/** Son 24 saatte yeni/köpük yapan hata türü varsa kurucuya bildirim (saatte 1). */
function monitor_notify_if_new(PDO $db): array {
    try {
        $since = gmdate('Y-m-d H:i:s', time() - 3600); // son 1 saatte görülen
        $row = $db->query(
            "SELECT level, message, file, line, hits FROM error_events
             WHERE last_seen >= '{$since}' AND level IN ('fatal','exception')
             ORDER BY hits DESC LIMIT 5"
        )->fetchAll(PDO::FETCH_ASSOC);
        if (!$row) return ['ok' => true, 'notified' => false, 'issues' => 0];
        $body = '';
        foreach ($row as $r) {
            $body .= '- [' . $r['level'] . ' ×' . $r['hits'] . '] ' . $r['message']
                . ' (' . basename((string)$r['file']) . ':' . $r['line'] . ")\n";
        }
        $sent = 0;
        foreach ($db->query('SELECT id FROM admin_users WHERE is_active = 1 LIMIT 5') as $a) {
            if (function_exists('admin_notify_security')) {
                admin_notify_security($db, (int)$a['id'], 'ops.errors', 'covisca hata uyarısı', $body);
                $sent++;
            }
        }
        return ['ok' => true, 'notified' => $sent > 0, 'issues' => count($row), 'detail' => $body];
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => $e->getMessage()];
    }
}
