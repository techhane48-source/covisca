<?php
declare(strict_types=1);

/*
 * covisca — faturalandırma cron'u.
 *
 * Kullanım:
 *   php billing.php cron                 → deneme/yenileme/bitiş e-postaları + süre tazeleme
 *   php billing.php reconcile [from] [to]→ yerel mutabakat raporu
 *   php billing.php retry                → eşleşmemiş webhook olaylarını yeniden işle
 *   php billing.php activate <uid> <storeId> <plan> [monthly|yearly] [gün]
 *                                        → ödeme sağlayıcısı olmadan aktivasyon (ops/admin)
 *
 * Cron: 0 8 * * * php .../billing.php cron
 */

if (PHP_SAPI !== 'cli') { http_response_code(403); exit("Bu betik yalnızca komut satırından çalıştırılabilir.\n"); }

require_once __DIR__ . '/lib/crypto.php';
require_once __DIR__ . '/lib/db.php';
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/subscription.php';
require_once __DIR__ . '/lib/billing.php';

$db = covisca_db();
$cmd = $argv[1] ?? 'cron';

if ($cmd === 'cron') {
    $sync = sub_sync_all($db);
    $stats = billing_cron($db);
    $retry = billing_retry_unmatched($db);
    cron_heartbeat($db, 'billing', 'ok', $stats + ['retry' => $retry]);
    echo json_encode([
        'subs_checked' => $sync['checked'],
        'subs_changed' => $sync['changed'],
        'trial_warn' => $stats['trial_warn'],
        'renew_warn' => $stats['renew_warn'],
        'expired_mail' => $stats['expired_mail'],
        'pending_plan' => $stats['pending_plan'],
        'retry_processed' => $retry['reprocessed'],
        'retry_pending' => $retry['pending'],
    ], JSON_UNESCAPED_UNICODE), "\n";
    exit(0);
}

if ($cmd === 'reconcile') {
    $from = (string)($argv[2] ?? '');
    $to = (string)($argv[3] ?? '');
    $r = billing_reconcile($db, $from, $to);
    echo json_encode($r, JSON_UNESCAPED_UNICODE), "\n";
    exit(empty($r['mismatched']) ? 0 : 1);
}

if ($cmd === 'retry') {
    echo json_encode(billing_retry_unmatched($db), JSON_UNESCAPED_UNICODE), "\n";
    exit(0);
}

if ($cmd === 'activate') {
    $uid = (int)($argv[2] ?? 0);
    $storeId = (int)($argv[3] ?? 0);
    $plan = (string)($argv[4] ?? '');
    $period = (string)($argv[5] ?? 'monthly');
    $days = isset($argv[6]) ? (int)$argv[6] : null;
    if ($uid <= 0 || $storeId <= 0 || $plan === '') {
        fwrite(STDERR, "Kullanım: php billing.php activate <uid> <storeId> <plan> [monthly|yearly] [gün]\n");
        exit(2);
    }
    $r = sub_activate($db, $uid, $storeId, $plan, 'manual', 'CLI', $days);
    if (empty($r['ok'])) { fwrite(STDERR, 'Hata: ' . ($r['error'] ?? '?') . "\n"); exit(1); }
    billing_audit($db, 'cli', 'subscription.manual_activate', 'subscription', (int)$r['subscription_id'], [], ['plan' => $plan, 'period' => $period]);
    echo "aktive edildi: subscription #" . (int)$r['subscription_id'] . "\n";
    exit(0);
}

fwrite(STDERR, "Bilinmeyen komut: $cmd\n");
exit(2);
