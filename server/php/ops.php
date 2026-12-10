<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(403); exit("Bu betik yalnızca komut satırından çalıştırılabilir.\n"); }
/*
 * covisca — operasyon CLI (Aşama 4).
 *   php ops.php health          → /healthz ile aynı kontrol; sorun varsa exit 1
 *   php ops.php notify          → sorun varsa kurucuya bildirim (dedupe'li)
 *   php ops.php queue [N]       → dead-letter kuyruğunu işler (başarısız senkron yeniden deneme)
 *   php ops.php metrics [dk]    → son N dakikalık API metrikleri
 *
 * Cron önerisi:
 *   every 10 min: php .../ops.php queue 5
 *   daily 06:00:  php .../ops.php notify
 */

require __DIR__ . '/lib/crypto.php';
require __DIR__ . '/lib/db.php';
require __DIR__ . '/lib/resilience.php';
require __DIR__ . '/lib/integration.php';
require __DIR__ . '/lib/engine.php';
require __DIR__ . '/lib/order.php';
require __DIR__ . '/lib/trendyol.php';
require __DIR__ . '/lib/map.php';
require __DIR__ . '/lib/sync.php';
require __DIR__ . '/lib/sync_run.php';
require __DIR__ . '/lib/mail.php';
require __DIR__ . '/lib/verify.php';
require __DIR__ . '/lib/mail_events.php';
require __DIR__ . '/lib/subscription.php';
require __DIR__ . '/lib/admin.php';
require __DIR__ . '/lib/payment.php';

$cmd = $argv[1] ?? 'health';
$db = covisca_db();
covisca_migrate($db);
resilience_migrate($db);

if ($cmd === 'health') {
    $h = ops_health($db);
    echo json_encode($h, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n";
    exit($h['ok'] ? 0 : 1);
}

if ($cmd === 'notify') {
    $r = ops_notify_if_issues($db);
    echo json_encode($r, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n";
    exit(0);
}

if ($cmd === 'queue') {
    $limit = max(1, (int)($argv[2] ?? 5));
    $handler = static function (array $payload) use ($db): bool {
        $iid = (int)($payload['integration_id'] ?? 0);
        if ($iid <= 0) return true; // bozuk payload → kuyruktan düş (done)
        $it = $db->prepare('SELECT id, user_id, marketplace, status FROM integrations WHERE id = ?');
        $it->execute([$iid]);
        $row = $it->fetch(PDO::FETCH_ASSOC);
        if (!$row || (string)$row['marketplace'] !== 'trendyol') return true;
        if ((string)$row['status'] !== 'active') return true; // bağlantı yoksa yeniden deneme anlamsız
        $creds = integration_credentials($db, (int)$row['user_id'], 'trendyol');
        if ($creds === null) return true;
        $r = sync_trendyol_locked($db, (int)$row['user_id'], $creds, $iid, null,
            ['products' => false, 'windows' => 1, 'invoices' => false]);
        return !empty($r['ok']) || !empty($r['busy']); // kilitliyse tekrar kuyrukta kalır
    };
    $s = job_queue_process($db, 'sync', $handler, $limit);
    $s['counts'] = job_queue_counts($db);
    cron_heartbeat($db, 'ops-queue', 'ok', $s);
    echo json_encode($s, JSON_UNESCAPED_UNICODE), "\n";
    exit(0);
}

if ($cmd === 'metrics') {
    $minutes = max(1, (int)($argv[2] ?? 60));
    echo json_encode(api_metrics_summary($db, $minutes), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n";
    exit(0);
}

fwrite(STDERR, "Kullanım: php ops.php health | notify | queue [N] | metrics [dk]\n");
exit(2);
