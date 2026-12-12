<?php
declare(strict_types=1);

/**
 * covisca — tek noktadan cron dağıtıcısı.
 *
 * Amaç: hPanel'de 6 ayrı cron yerine TEK satır. Dağıtıcı her çağrıda
 * cron_heartbeats tablosuna bakar; vakti gelen işi çalıştırır, nabzını yazar.
 *
 * Periyotlar (saniye):
 *   mail_queue    300   → e-posta kuyruğu (doğrulama/şifre/uyarı gönderimleri)
 *   ops-queue     600   → dead-letter senkron yeniden deneme
 *   sync          1800  → Trendyol senkron (son tam senkron ≥20 saatse tam, değilse hızlı)
 *   notify        86400 → sorun varsa kurucuya bildirim
 *   backup        86400 → şifreli SQLite yedeği + 14 gün saklama
 *   restore-drill 7 gün → izole yedek bütünlük tatbikatı
 *
 * Bütçe: tek çağrıda toplam ~240 sn'yi aşarsa yeni iş başlatmaz (ağır iş sonraki çağrıda).
 * Kilit: cron.lock — eşzamanlı iki dağıtıcı çalışmaz (hPanel + trafik çakışması güvenli).
 */

require_once __DIR__ . '/env.php';
covisca_env_load();

function cron_due(PDO $db, string $name, int $every): bool {
    try {
        $st = $db->prepare('SELECT last_run_at FROM cron_heartbeats WHERE name = ?');
        $st->execute([$name]);
        $last = (string)($st->fetchColumn() ?: '');
        if ($last === '') return true;
        return strtotime($last) < time() - $every;
    } catch (Throwable $e) {
        return true; // tablo yoksa/hata olursa çalıştır
    }
}

/** Vakti gelen işleri çalıştırır. $budgetSec: yeni iş başlatma bütçesi (saniye). */
function cron_dispatch(PDO $db, float $budgetSec = 240.0): array {
    $t0 = microtime(true);
    @ini_set('memory_limit', '1024M');
    @set_time_limit(0);

    $lockPath = covisca_data_dir() . '/cron.lock';
    $lock = @fopen($lockPath, 'c');
    if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
        return ['ok' => true, 'busy' => true, 'ran' => []];
    }
    register_shutdown_function(static function () use ($lock): void {
        if ($lock) { flock($lock, LOCK_UN); fclose($lock); }
    });

    covisca_migrate($db);
    $ran = [];

    $tasks = [

        // ── 1) E-posta kuyruğu (hızlı, önce koşar) ──
        ['name' => 'mail_queue', 'every' => 300, 'fn' => static function (PDO $db): array {
            require_once __DIR__ . '/mailer.php';
            $s = mail_process_queue($db, 50);
            return ['ok' => true, 'sent' => (int)($s['sent'] ?? 0), 'failed' => (int)($s['failed'] ?? 0)];
        }],

        // ── 2) Dead-letter senkron kuyruğu ──
        ['name' => 'ops-queue', 'every' => 600, 'fn' => static function (PDO $db): array {
            $handler = static function (array $payload) use ($db): bool {
                $iid = (int)($payload['integration_id'] ?? 0);
                if ($iid <= 0) return true;
                $st = $db->prepare('SELECT id, user_id, marketplace, status FROM integrations WHERE id = ?');
                $st->execute([$iid]);
                $row = $st->fetch(PDO::FETCH_ASSOC);
                if (!$row || (string)$row['marketplace'] !== 'trendyol') return true;
                if ((string)$row['status'] !== 'active') return true;
                // 'full' işaretli işler ürün + fatura da çeker (yeni mağaza bağlama akışı)
                $full = !empty($payload['full']);
                $creds = integration_credentials($db, (int)$row['user_id'], 'trendyol');
                if ($creds === null) return true;
                $r = sync_trendyol_locked($db, (int)$row['user_id'], $creds, $iid, null,
                    ['products' => $full, 'windows' => $full ? COVISCA_ORDER_WINDOWS : 1, 'invoices' => $full]);
                return !empty($r['ok']) || !empty($r['busy']);
            };
            $s = job_queue_process($db, 'sync', $handler, 5);
            $s['counts'] = job_queue_counts($db);
            $s['ok'] = (int)($s['failed'] ?? 0) === 0 && (int)($s['dead'] ?? 0) === 0;
            return $s;
        }],

        // ── 3) Trendyol senkron (auto mod birebir sync.php) ──
        ['name' => 'sync', 'every' => 1800, 'fn' => static function (PDO $db) use ($budgetSec, $t0): array {
            $lockPath = covisca_data_dir() . '/sync.lock';
            $lock = @fopen($lockPath, 'c');
            if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
                return ['ok' => false, 'error' => 'başka bir senkron zaten çalışıyor', 'busy' => true];
            }
            register_shutdown_function(static function () use ($lock): void {
                if ($lock) { flock($lock, LOCK_UN); fclose($lock); }
            });

            $fullPerRun = 5;
            $integrations = $db->query(
                "SELECT id, user_id, last_full_sync_at FROM integrations WHERE marketplace = 'trendyol'
                 ORDER BY (last_full_sync_at IS NOT NULL), last_full_sync_at ASC"
            )->fetchAll(PDO::FETCH_ASSOC);

            $summary = ['ok' => 0, 'error' => 0, 'products' => 0, 'orders' => 0, 'full' => 0, 'fast' => 0];
            $fullDone = 0;
            foreach ($integrations as $it) {
                if (microtime(true) - $t0 > $budgetSec + 120.0) { $summary['deferred'] = true; break; }
                $userId = (int)$it['user_id'];
                $creds = integration_credentials($db, $userId, 'trendyol');
                if ($creds === null) continue;
                $lastFull = (string)($it['last_full_sync_at'] ?? '');
                $isFull = ($lastFull === '' || strtotime($lastFull) < time() - 20 * 3600) && $fullDone < $fullPerRun;
                $opts = $isFull
                    ? ['products' => true, 'windows' => COVISCA_ORDER_WINDOWS, 'invoices' => true]
                    : ['products' => false, 'windows' => 1, 'invoices' => false];
                $r = sync_trendyol_locked($db, $userId, $creds, (int)$it['id'], null, $opts);
                $summary[$r['ok'] ? 'ok' : 'error']++;
                if (empty($r['ok'])) {
                    mail_event_sync_error($db, $userId, (int)$it['id'], (string)($r['error'] ?? 'Bilinmeyen hata'));
                }
                $summary['products'] += (int)($r['products'] ?? 0);
                $summary['orders'] += (int)($r['orders'] ?? 0);
                if ($isFull) $fullDone++;
            }
            $sub = sub_sync_all($db);
            $summary['subs_checked'] = (int)($sub['checked'] ?? 0);
            $summary['subs_changed'] = (int)($sub['changed'] ?? 0);
            return $summary;
        }],

        // ── 4) Günlük kurucu bildirimi ──
        ['name' => 'notify', 'every' => 86400, 'fn' => static function (PDO $db): array {
            $r = ops_notify_if_issues($db);
            $h = (array)($r['health'] ?? []);
            // ok = sağlık iyi, YA DA sorun var ama bildirim başarıyla iletildi
            $r['ok'] = empty($h) || !empty($h['ok']) || !empty($r['notified']);
            // hata izleme: son 1 saatte fatal/exception varsa kurucuya uyarı (saatte ≤1)
            require_once __DIR__ . '/monitor.php';
            $m = monitor_notify_if_new($db);
            $r['errors_monitor'] = $m;
            if (empty($m['ok'])) $r['ok'] = false;
            return $r;
        }],

        // ── 5) Günlük şifreli yedek ──
        ['name' => 'backup', 'every' => 86400, 'fn' => static function (PDO $db): array {
            $backupDir = covisca_data_dir() . '/backups';
            if (!is_dir($backupDir) && !@mkdir($backupDir, 0700, true) && !is_dir($backupDir)) {
                return ['ok' => false, 'error' => 'yedek dizini oluşturulamadı'];
            }
            $stamp = date('Ymd-His');
            $target = $backupDir . '/app-' . $stamp . '.sqlite';
            $quoted = str_replace("'", "''", $target);
            $db->exec("VACUUM INTO '{$quoted}'");
            if (!is_file($target)) return ['ok' => false, 'error' => 'yedek yazılamadı'];

            $deleted = 0;
            $cutoff = time() - 14 * 86400;
            foreach (glob($backupDir . '/app-*.sqlite') ?: [] as $file) {
                if (filemtime($file) < $cutoff) { if (@unlink($file)) $deleted++; }
            }
            $size = (int)filesize($target);

            // Şifreli kopya (backup.php ile aynı biçim: CVB1 + IV + tag + AES-256-GCM)
            $enc = false;
            $key = (string)covisca_env('COVISCA_BACKUP_KEY', '');
            if ($key !== '') {
                $dk = hash('sha256', $key, true);
                $plain = (string)file_get_contents($target);
                $iv = random_bytes(12);
                $tag = '';
                $cipher = openssl_encrypt($plain, 'aes-256-gcm', $dk, OPENSSL_RAW_DATA, $iv, $tag);
                if ($cipher !== false) {
                    $enc = (bool)file_put_contents($target . '.enc', 'CVB1' . $iv . $tag . $cipher);
                }
            }
            return ['ok' => true, 'file' => basename($target), 'size' => $size, 'deleted' => $deleted, 'encrypted' => $enc];
        }],

        // ── 6) Haftalık yedek bütünlük tatbikatı ──
        ['name' => 'restore-drill', 'every' => 7 * 86400, 'fn' => static function (PDO $db): array {
            $backupDir = covisca_data_dir() . '/backups';
            $files = glob($backupDir . '/app-*.enc') ?: glob($backupDir . '/app-*.sqlite') ?: [];
            if (!$files) return ['ok' => false, 'error' => 'yedek yok'];
            $file = array_reduce($files, static fn($c, $f) => filemtime((string)$f) > filemtime((string)$c) ? $f : $c, $files[0]);
            $key = (string)covisca_env('COVISCA_BACKUP_KEY', '');
            $plain = $file;
            if (str_ends_with((string)$file, '.enc') && $key !== '') {
                $dk = hash('sha256', $key, true);
                $raw = (string)file_get_contents((string)$file);
                if (substr($raw, 0, 4) === 'CVB1') {
                    $iv = substr($raw, 4, 12);
                    $tag = substr($raw, 16, 16);
                    $dec = openssl_decrypt(substr($raw, 32), 'aes-256-gcm', $dk, OPENSSL_RAW_DATA, $iv, $tag);
                    if ($dec === false) return ['ok' => false, 'error' => 'şifre çözme başarısız'];
                    $tmp = tempnam(sys_get_temp_dir(), 'cvs-');
                    file_put_contents($tmp, $dec);
                    $plain = $tmp;
                }
            }
            $tmp2 = tempnam(sys_get_temp_dir(), 'cvs-ver-');
            copy((string)$plain, $tmp2);
            $pdo = new PDO('sqlite:' . $tmp2, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $integrity = (string)$pdo->query('PRAGMA integrity_check')->fetchColumn();
            $counts = [];
            foreach (['users', 'orders', 'products', 'subscriptions'] as $t) {
                try { $counts[$t] = (int)$pdo->query("SELECT COUNT(*) FROM {$t}")->fetchColumn(); }
                catch (Throwable $e) { $counts[$t] = null; }
            }
            @unlink($tmp2);
            if (isset($tmp)) @unlink($tmp);
            return ['ok' => $integrity === 'ok', 'file' => basename((string)$file), 'integrity' => $integrity, 'counts' => $counts];
        }],
    ];

    // ── 7) Veri sağlığı hatırlatması (3 günde bir; kullanıcıya haftada ≤1 e-posta) ──
    $tasks[] = ['name' => 'nudge', 'every' => 3 * 86400, 'fn' => static function (PDO $db): array {        require_once __DIR__ . '/mail_events.php';
        $users = $db->query(
            "SELECT DISTINCT user_id FROM integrations WHERE status = 'ok' AND marketplace = 'trendyol'"
        )->fetchAll(PDO::FETCH_COLUMN);
        $sent = 0; $skipped = 0;
        foreach ($users as $uid) {
            $uid = (int)$uid;
            $st = $db->prepare('SELECT COUNT(*) FROM products WHERE user_id = ? AND (cost IS NULL OR cost <= 0)');
            $st->execute([$uid]);
            $missingProducts = (int)$st->fetchColumn();
            $st = $db->prepare('SELECT COUNT(*) FROM orders WHERE user_id = ? AND cost_missing = 1');
            $st->execute([$uid]);
            $missingOrders = (int)$st->fetchColumn();
            if ($missingProducts <= 0 && $missingOrders <= 0) { $skipped++; continue; }
            if (mail_event_data_health($db, $uid, $missingProducts, $missingOrders)) $sent++; else $skipped++;
        }
        return ['ok' => true, 'users' => count($users), 'sent' => $sent, 'skipped' => $skipped];
    }];

    // ── 8) Ödeme mutabakatı (15 dakikada bir): callback kaçan ödemeleri iyzico'dan sorgulayıp uygular ──
    $tasks[] = ['name' => 'payment-reconcile', 'every' => 900, 'fn' => static function (PDO $db): array {
        require_once __DIR__ . '/payment.php';
        require_once __DIR__ . '/payment_iyzico.php';
        require_once __DIR__ . '/billing.php';
        $prov = payment_provider();
        if (!method_exists($prov, 'retrieveOneTime')) return ['ok' => true, 'checked' => 0];
        // Bekleyen iyzico checkoutları: son 48 saatte oluşturulanlar
        $rows = $db->query(
            "SELECT token, provider_ref, created_at FROM payment_checkouts
             WHERE provider = 'iyzico' AND status = 'pending' AND provider_ref IS NOT NULL AND provider_ref != ''
               AND created_at >= datetime('now', '-48 hours')
             ORDER BY id DESC LIMIT 20"
        )->fetchAll(PDO::FETCH_ASSOC);
        $checked = 0; $applied = 0; $paid = 0;
        foreach ($rows as $r) {
            $checked++;
            $res = $prov->retrieveOneTime((string)$r['provider_ref'], (string)$r['token']);
            if (!empty($res['ok']) && ($res['paymentStatus'] ?? '') === 'SUCCESS' && ($res['paymentId'] ?? '') !== '') {
                $paid++;
                $ap = billing_apply_payment($db, [
                    'provider' => 'iyzico',
                    'provider_payment_id' => (string)$res['paymentId'],
                    'checkout_token' => (string)$r['token'],
                    'amount' => (float)($res['paidPrice'] ?? 0),
                    'currency' => (string)($res['currency'] ?? 'TRY'),
                ]);
                if (!empty($ap['ok'])) $applied++;
            }
        }
        return ['ok' => true, 'checked' => $checked, 'found_paid' => $paid, 'applied' => $applied];
    }];

    foreach ($tasks as $t) {
        $name = (string)$t['name'];
        $every = (int)$t['every'];
        if (microtime(true) - $t0 > $budgetSec) break; // bütçe doldu → kalan sonraki çağrıda
        if (!cron_due($db, $name, $every)) continue;
        $started = microtime(true);
        try {
            $out = (array)($t['fn'])($db);
            $ok = !empty($out['ok']) && empty($out['error']);
            if ($name === 'sync' && !empty($out['busy'])) { continue; } // kilitliyse nabzı yazma
            cron_heartbeat($db, $name, $ok ? 'ok' : 'error', $out + ['took_s' => round(microtime(true) - $started, 1)]);
            $ran[$name] = $out + ['status' => $ok ? 'ok' : 'error'];
        } catch (Throwable $e) {
            cron_heartbeat($db, $name, 'error', ['error' => $e->getMessage()]);
            $ran[$name] = ['status' => 'error', 'error' => $e->getMessage()];
        }
    }

    return ['ok' => true, 'ran' => $ran, 'elapsed_s' => round(microtime(true) - $t0, 1)];
}
