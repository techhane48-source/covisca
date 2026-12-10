<?php
declare(strict_types=1);

/*
 * covisca — sunucu dayanıklılığı (Aşama 4).
 *
 *   - Trendyol API hız sınırı: global + mağaza bazlı pencere sayaçları (DB, birden çok süreç ortak).
 *   - 429: Retry-After'a saygı + exponential backoff + jitter.
 *   - Eşzamanlı senkron kilidi (mağaza bazlı, DB kaydıyla — cron + web aynı tabloyu paylaşır).
 *   - Dead-letter kuyruğu: başarısız işler exponential backoff ile yeniden denenir,
 *     maksimum denemeden sonra 'dead' kalır (admin panelde görünür).
 *   - API metrikleri (http kodu, 429 sayısı, gecikme) → admin panel.
 *   - /healthz + kurucu operasyon bildirimi (ops.health, dedupe'li).
 *
 * Hız sınırı değerleri koruyucu VARSAYILANLARDIR (system_settings ile ayarlanabilir):
 * Trendyol'un resmi limit kotası belgelenmediği için gerçek değerler canlı ölçümle güncellenmelidir.
 */

require_once __DIR__ . '/db.php';

const COVISCA_RATE_GLOBAL_PER_MIN = 120;   // koruyucu varsayılan; canlı ölçümle güncellenir
const COVISCA_RATE_STORE_PER_MIN = 60;     // mağaza başına; adalet sınırı
const COVISCA_RATE_WINDOW = 60;            // saniye
const COVISCA_JOB_MAX_ATTEMPTS = 5;
const COVISCA_SYNC_LOCK_TTL = 900;         // 15 dk

/* ---- Şema ---- */

function resilience_migrate(PDO $db): void {
    $db->exec("CREATE TABLE IF NOT EXISTS rate_counters (
        scope TEXT NOT NULL,
        window_start INTEGER NOT NULL,
        count INTEGER NOT NULL DEFAULT 0,
        PRIMARY KEY (scope, window_start)
    )");
    $db->exec("CREATE TABLE IF NOT EXISTS sync_locks (
        integration_id INTEGER PRIMARY KEY,
        owner TEXT NOT NULL,
        expires_at INTEGER NOT NULL
    )");
    $db->exec("CREATE TABLE IF NOT EXISTS job_queue (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        kind TEXT NOT NULL,
        dedupe_key TEXT NOT NULL DEFAULT '',
        payload TEXT NOT NULL DEFAULT '{}',
        status TEXT NOT NULL DEFAULT 'pending',
        attempts INTEGER NOT NULL DEFAULT 0,
        next_run_at INTEGER NOT NULL DEFAULT 0,
        lease_until INTEGER NOT NULL DEFAULT 0,
        last_error TEXT,
        created_at TEXT NOT NULL DEFAULT (datetime('now')),
        updated_at TEXT NOT NULL DEFAULT (datetime('now')),
        UNIQUE (kind, dedupe_key)
    )");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_job_queue_due ON job_queue(kind, status, next_run_at)");
    $db->exec("CREATE TABLE IF NOT EXISTS api_metrics (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        scope TEXT NOT NULL,
        endpoint TEXT NOT NULL DEFAULT '',
        http_code INTEGER NOT NULL,
        attempt INTEGER NOT NULL DEFAULT 1,
        latency_ms INTEGER NOT NULL DEFAULT 0,
        created_at TEXT NOT NULL DEFAULT (datetime('now'))
    )");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_api_metrics_time ON api_metrics(created_at)");
}

/* ---- Hız sınırı (global + mağaza) ---- */

function rate_setting(PDO $db, string $key, int $default): int {
    try {
        $st = $db->prepare("SELECT value FROM system_settings WHERE key = ?");
        $st->execute([$key]);
        $v = (string)$st->fetchColumn();
        return $v !== '' && is_numeric($v) ? max(1, (int)$v) : $default;
    } catch (Throwable $e) {
        return $default;
    }
}

/** Pencere içindeki istek sayısını artırır. */
function rate_record(PDO $db, string $scope, int $windowSec = COVISCA_RATE_WINDOW): void {
    $bucket = intdiv(time(), $windowSec) * $windowSec;
    try {
        $db->prepare('INSERT INTO rate_counters (scope, window_start, count) VALUES (?, ?, 1)
                      ON CONFLICT(scope, window_start) DO UPDATE SET count = count + 1')
            ->execute([$scope, $bucket]);
    } catch (Throwable $e) { /* sayaç yazılamazsa istek engellenmez; metrik kaybı kabul */ }
}

/** Pencere doluysa ok=false ve retry_after (saniye) döner. */
function rate_check(PDO $db, string $scope, int $limit, int $windowSec = COVISCA_RATE_WINDOW): array {
    $bucket = intdiv(time(), $windowSec) * $windowSec;
    $st = $db->prepare('SELECT count FROM rate_counters WHERE scope = ? AND window_start = ?');
    $st->execute([$scope, $bucket]);
    $count = (int)($st->fetchColumn() ?: 0);
    if ($count >= $limit) {
        $retry = $bucket + $windowSec - time();
        return ['ok' => false, 'count' => $count, 'limit' => $limit, 'retry_after' => max(1, $retry)];
    }
    return ['ok' => true, 'count' => $count, 'limit' => $limit, 'retry_after' => 0];
}

/** Eski pencere kayıtlarını siler (cron çağırır). */
function rate_cleanup(PDO $db, int $windowSec = COVISCA_RATE_WINDOW): int {
    $db->prepare('DELETE FROM rate_counters WHERE window_start < ?')->execute([time() - 10 * $windowSec]);
    return 0;
}

/**
 * Trendyol çağrısı öncesi kapı. Global + mağaza kapsamı.
 * @return array{ok:bool, retry_after:int, reason?:string}
 */
function trendyol_rate_gate(PDO $db, int $integrationId): array {
    $global = rate_check($db, 'global', rate_setting($db, 'rate_limit_global_per_min', COVISCA_RATE_GLOBAL_PER_MIN));
    if (!$global['ok']) {
        return ['ok' => false, 'retry_after' => $global['retry_after'], 'reason' => 'global'];
    }
    $store = rate_check($db, 'store:' . $integrationId, rate_setting($db, 'rate_limit_store_per_min', COVISCA_RATE_STORE_PER_MIN));
    if (!$store['ok']) {
        return ['ok' => false, 'retry_after' => $store['retry_after'], 'reason' => 'store:' . $integrationId];
    }
    return ['ok' => true, 'retry_after' => 0];
}

/** Başarılı geçişte sayaç + metrik kaydı. */
function trendyol_rate_record(PDO $db, int $integrationId, string $endpoint, int $http, int $attempt, int $latencyMs): void {
    rate_record($db, 'global');
    rate_record($db, 'store:' . $integrationId);
    try {
        $db->prepare('INSERT INTO api_metrics (scope, endpoint, http_code, attempt, latency_ms, created_at)
                      VALUES (?, ?, ?, ?, ?, ?)')
            ->execute(['store:' . $integrationId, $endpoint, $http, $attempt, $latencyMs, gmdate('Y-m-d H:i:s')]);
    } catch (Throwable $e) { /* metrik yazımı akışı bozmaz */ }
}

/* ---- Backoff ---- */

/** Exponential backoff + jitter; Retry-After'a saygı. */
function backoff_delay_ms(int $attempt, int $retryAfterSec = 0): int {
    $base = min(500 * max(1, 2 ** max(0, $attempt - 1)), 8000);
    if ($retryAfterSec > 0) $base = max($base, $retryAfterSec * 1000);
    $jitter = random_int(0, 250);
    return $base + $jitter;
}

/**
 * Hız kapılı trendyol GET. 429/5xx/ağ hatasında kapıya saygılı yeniden dener.
 * $get enjekte edilebilir (test); null ise gerçek trendyol_get çağrılır.
 */
function trendyol_get_throttled(PDO $db, int $integrationId, string $base, string $sellerId,
                                string $apiKey, string $apiSecret, string $path, array $query = [],
                                ?callable $get = null): array {
    resilience_migrate($db);
    $getFn = $get ?? static fn(string $b, string $s, string $k, string $sec, string $p, array $q): array
        => trendyol_get($b, $s, $k, $sec, $p, $q);
    $meta = [];
    $attempt = 0;
    $start = (int)(microtime(true) * 1000);
    for (;;) {
        $attempt++;
        $gate = trendyol_rate_gate($db, $integrationId);
        if (!$gate['ok']) {
            if ($attempt > 3) {
                return ['ok' => false, 'http' => 429, 'body' => null,
                        'error' => 'Hız sınırı (' . $gate['reason'] . '), yeniden deneme planlandı.', 'retry_after' => $gate['retry_after']];
            }
            usleep(max(50, $gate['retry_after']) * 1000);
            continue;
        }
        $r = $getFn($base, $sellerId, $apiKey, $apiSecret, $path, $query);
        $meta = $r['meta'] ?? [];
        trendyol_rate_record($db, $integrationId, $path, (int)$r['http'], $attempt, (int)(microtime(true) * 1000) - $start);
        $retryable = ((int)$r['http'] === 429) || in_array((int)$r['http'], [500, 502, 503, 504], true)
            || ((int)$r['http'] === 0);
        if ($retryable && $attempt < 4) {
            usleep(backoff_delay_ms($attempt, (int)($meta['retry_after'] ?? 0)) * 1000);
            $start = (int)(microtime(true) * 1000);
            continue;
        }
        if ((int)$r['http'] === 429) $r['retry_after'] = (int)($meta['retry_after'] ?? 1);
        return $r;
    }
}

/* ---- Mağaza senkron kilidi ---- */

/** @return array{ok:bool, token?:string, error?:string} */
function sync_lock_acquire(PDO $db, int $integrationId, string $owner = 'cron', int $ttl = COVISCA_SYNC_LOCK_TTL): array {
    resilience_migrate($db);
    $token = bin2hex(random_bytes(8));
    $fullOwner = $owner . ':' . $token;
    try {
        $db->exec('BEGIN IMMEDIATE');
        $st = $db->prepare('SELECT owner, expires_at FROM sync_locks WHERE integration_id = ?');
        $st->execute([$integrationId]);
        $cur = $st->fetch(PDO::FETCH_ASSOC);
        if ($cur !== false && (int)$cur['expires_at'] > time()) {
            $db->exec('ROLLBACK');
            return ['ok' => false, 'error' => 'Bu mağazanın senkronizasyonu zaten çalışıyor (' . (string)$cur['owner'] . ').'];
        }
        if ($cur === false) {
            $db->prepare('INSERT INTO sync_locks (integration_id, owner, expires_at) VALUES (?, ?, ?)')
                ->execute([$integrationId, $fullOwner, time() + $ttl]);
        } else {
            $db->prepare('UPDATE sync_locks SET owner = ?, expires_at = ? WHERE integration_id = ?')
                ->execute([$fullOwner, time() + $ttl, $integrationId]);
        }
        $db->exec('COMMIT');
        return ['ok' => true, 'token' => $fullOwner];
    } catch (Throwable $e) {
        @$db->exec('ROLLBACK');
        return ['ok' => false, 'error' => 'Kilit alınamadı: ' . $e->getMessage()];
    }
}

function sync_lock_release(PDO $db, int $integrationId, string $token): void {
    $db->prepare('DELETE FROM sync_locks WHERE integration_id = ? AND owner = ?')
        ->execute([$integrationId, $token]);
}

function sync_locks_stale(PDO $db): int {
    return (int)$db->query('SELECT COUNT(*) FROM sync_locks WHERE expires_at < ' . time())->fetchColumn();
}

/* ---- İş kuyruğu (dead-letter ile) ---- */

function job_enqueue(PDO $db, string $kind, array $payload, string $dedupeKey = ''): array {
    resilience_migrate($db);
    if ($dedupeKey !== '') {
        // Aynı iş beklemede/çalışıyorsa tekrar eklenmez; başarısızsa (failed/dead) yeniden eklenebilir.
        $st = $db->prepare("SELECT id, status FROM job_queue WHERE kind = ? AND dedupe_key = ? ORDER BY id DESC LIMIT 1");
        $st->execute([$kind, $dedupeKey]);
        $cur = $st->fetch(PDO::FETCH_ASSOC);
        if ($cur !== false && in_array((string)$cur['status'], ['pending', 'running'], true)) {
            return ['ok' => true, 'id' => (int)$cur['id'], 'deduped' => true];
        }
        $db->prepare('DELETE FROM job_queue WHERE kind = ? AND dedupe_key = ?')->execute([$kind, $dedupeKey]);
    }
    $db->prepare('INSERT INTO job_queue (kind, dedupe_key, payload, status, attempts, next_run_at, created_at, updated_at)
                  VALUES (?, ?, ?, "pending", 0, 0, ?, ?)')
        ->execute([$kind, $dedupeKey, json_encode($payload, JSON_UNESCAPED_UNICODE), gmdate('Y-m-d H:i:s'), gmdate('Y-m-d H:i:s')]);
    return ['ok' => true, 'id' => (int)$db->lastInsertId()];
}

/** Kuyruğu işler. $handler(payload) → true=başarılı, false/throw=başarısız (yeniden deneme). */
function job_queue_process(PDO $db, string $kind, callable $handler, int $limit = 10, int $maxAttempts = COVISCA_JOB_MAX_ATTEMPTS): array {
    resilience_migrate($db);
    $stats = ['done' => 0, 'failed' => 0, 'dead' => 0, 'requeued' => 0];
    // Ölü süreç bıraktığı 'running' işleri geri al.
    $db->prepare("UPDATE job_queue SET status = 'pending', updated_at = ? WHERE kind = ? AND status = 'running' AND lease_until < ?")
        ->execute([gmdate('Y-m-d H:i:s'), $kind, time()]);
    for ($i = 0; $i < $limit; $i++) {
        try {
            $db->exec('BEGIN IMMEDIATE');
            $st = $db->prepare("SELECT id, payload, attempts FROM job_queue
                                WHERE kind = ? AND status = 'pending' AND next_run_at <= ? ORDER BY id LIMIT 1");
            $st->execute([$kind, time()]);
            $job = $st->fetch(PDO::FETCH_ASSOC);
            if (!$job) { $db->exec('COMMIT'); break; }
            $db->prepare("UPDATE job_queue SET status = 'running', lease_until = ?, updated_at = ? WHERE id = ?")
                ->execute([time() + 600, gmdate('Y-m-d H:i:s'), (int)$job['id']]);
            $db->exec('COMMIT');
        } catch (Throwable $e) {
            @$db->exec('ROLLBACK');
            break;
        }
        $payload = json_decode((string)$job['payload'], true) ?: [];
        try {
            $ok = $handler($payload);
        } catch (Throwable $e) {
            $ok = false;
            error_log('covisca job #' . $job['id'] . ': ' . $e->getMessage());
        }
        $now = gmdate('Y-m-d H:i:s');
        if ($ok) {
            $db->prepare("UPDATE job_queue SET status = 'done', updated_at = ? WHERE id = ?")->execute([$now, (int)$job['id']]);
            $stats['done']++;
            continue;
        }
        $attempts = (int)$job['attempts'] + 1;
        if ($attempts >= $maxAttempts) {
            $db->prepare("UPDATE job_queue SET status = 'dead', attempts = ?, last_error = ?, updated_at = ? WHERE id = ?")
                ->execute([$attempts, 'maksimum deneme aşıldı', $now, (int)$job['id']]);
            $stats['dead']++;
            continue;
        }
        $db->prepare("UPDATE job_queue SET status = 'pending', attempts = ?, next_run_at = ?, last_error = ?, updated_at = ? WHERE id = ?")
            ->execute([$attempts, time() + backoff_delay_ms($attempts) / 1000, 'başarısız', $now, (int)$job['id']]);
        $stats['failed']++;
        $stats['requeued']++;
    }
    return $stats;
}

function job_queue_counts(PDO $db): array {
    $out = ['pending' => 0, 'running' => 0, 'done' => 0, 'failed' => 0, 'dead' => 0];
    foreach ($db->query('SELECT status, COUNT(*) c FROM job_queue GROUP BY status') as $r) {
        $out[(string)$r['status']] = (int)$r['c'];
    }
    return $out;
}

/* ---- API metrik özeti ---- */

function api_metrics_summary(PDO $db, int $minutes = 60): array {
    $since = gmdate('Y-m-d H:i:s', time() - $minutes * 60);
    $row = $db->prepare("SELECT COUNT(*) total,
                                SUM(CASE WHEN http_code = 429 THEN 1 ELSE 0 END) r429,
                                SUM(CASE WHEN http_code >= 500 OR http_code = 0 THEN 1 ELSE 0 END) r5xx,
                                AVG(latency_ms) avg_latency
                         FROM api_metrics WHERE created_at >= ?");
    $row->execute([$since]);
    $r = $row->fetch(PDO::FETCH_ASSOC) ?: [];
    return [
        'window_minutes' => $minutes,
        'total' => (int)($r['total'] ?? 0),
        'http_429' => (int)($r['r429'] ?? 0),
        'http_5xx' => (int)($r['r5xx'] ?? 0),
        'avg_latency_ms' => round((float)($r['avg_latency'] ?? 0), 1),
    ];
}

/* ---- /healthz + kurucu bildirimi ---- */

/**
 * Hizmet sağlığı. Sırlar/yol yok: yalnız durum sözcükleri ve sayaçlar.
 * Dönen: {ok, checks:{db, migrations, cron:{name:state}, queue:{...}, provider, smtp, locks}}
 */
function ops_health(PDO $db): array {
    resilience_migrate($db);
    $checks = [];
    $ok = true;
    try {
        $db->query('SELECT 1');
        $checks['db'] = 'ok';
    } catch (Throwable $e) {
        $checks['db'] = 'error';
        $ok = false;
    }
    try {
        $n = (int)$db->query('SELECT COUNT(*) FROM schema_meta')->fetchColumn();
        $checks['migrations'] = $n >= 0 ? 'ok' : 'error';
    } catch (Throwable $e) {
        $checks['migrations'] = 'unknown';
    }
    // Cron nabızları: bilinen isimler için son durum.
    $heartbeatStale = 26 * 3600;
    $cron = [];
    try {
        $rows = $db->query("SELECT name, last_status, last_run_at FROM cron_heartbeats ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
        $now = time();
        foreach ($rows as $r) {
            $age = $now - strtotime((string)$r['last_run_at'] . ' UTC');
            $state = ($age <= $heartbeatStale) ? ((string)$r['last_status'] === 'error' ? 'error' : 'ok') : 'stale';
            if ($state !== 'ok') $ok = false;
            $cron[(string)$r['name']] = $state;
        }
        if ($rows === []) { $cron['(hiç)'] = 'stale'; $ok = false; }
    } catch (Throwable $e) {
        $cron['(hata)'] = 'error';
        $ok = false;
    }
    $checks['cron'] = $cron;

    $queue = job_queue_counts($db);
    if ($queue['dead'] > 0) $ok = false;
    $checks['queue'] = $queue;

    $checks['provider'] = function_exists('payment_ready') ? (payment_ready() ? 'configured' : 'not_configured') : 'unknown';
    if ($checks['provider'] === 'not_configured') $ok = false;

    try {
        $cfg = function_exists('mail_config') ? mail_config($db, 0) : [];
        $checks['smtp'] = (function_exists('mail_configured') && mail_configured($cfg)) ? 'configured' : 'not_configured';
    } catch (Throwable $e) {
        $checks['smtp'] = 'unknown';
    }
    // SMTP yapılandırılmamış olması kritik engel sayılmaz (harici bağımlılık); sorun olarak işaretleme.
    if ($checks['smtp'] === 'not_configured' && $ok) { /* bilgi amaçlı */ }

    $staleLocks = sync_locks_stale($db);
    if ($staleLocks > 0) $ok = false;
    $checks['locks'] = ['stale' => $staleLocks];

    return ['ok' => $ok, 'checks' => $checks, 'generated_at' => gmdate('Y-m-d H:i:s') . ' UTC'];
}

/** Sorun varsa kurucuya bildirim (dedupe'li; e-posta yapılandırılmışsa SMTP). */
function ops_notify_if_issues(PDO $db): array {
    $health = ops_health($db);
    if (!empty($health['ok'])) return ['notified' => false];
    $body = 'Sistem sorunu: ' . json_encode($health['checks'], JSON_UNESCAPED_UNICODE);
    $notified = 0;
    foreach ($db->query('SELECT id FROM admin_users WHERE is_active = 1 LIMIT 10') as $a) {
        if (function_exists('admin_notify_security')) {
            admin_notify_security($db, (int)$a['id'], 'ops.health', 'covisca sistem sağlığı sorunu', $body);
            $notified++;
        }
    }
    return ['notified' => $notified > 0, 'admins' => $notified, 'health' => $health];
}
