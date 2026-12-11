<?php
declare(strict_types=1);

/**
 * covisca — web cron tetikleyicisi (tek noktadan dağıtıcı).
 *
 * hPanel Cron İşleri'nde TEK satır yeter (her 5 dakikada):
 *   wget -q -O /dev/null "https://ALANADI/cron-tick.php?k=CRON_KEY"
 *
 * Korumalıdır: ?k= değeri server/.env içindeki COVISCA_CRON_KEY ile eşleşmezse 403.
 */

if (PHP_SAPI === 'cli') {
    // CLI'da da çalışabilir (hPanel komut tipi cron için)
    $key = $_GET['k'] ?? ($argv[1] ?? '');
} else {
    $key = $_GET['k'] ?? '';
}

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../server/php/lib/env.php';
covisca_env_load();

$expected = covisca_env('COVISCA_CRON_KEY', '');
if ($expected === '' || !is_string($key) || !hash_equals($expected, $key)) {
    http_response_code(403);
    exit(json_encode(['ok' => false, 'error' => 'yetkisiz']));
}

require_once __DIR__ . '/../server/php/lib/crypto.php';
require_once __DIR__ . '/../server/php/lib/db.php';
require_once __DIR__ . '/../server/php/lib/resilience.php';
require_once __DIR__ . '/../server/php/lib/integration.php';
require_once __DIR__ . '/../server/php/lib/engine.php';
require_once __DIR__ . '/../server/php/lib/order.php';
require_once __DIR__ . '/../server/php/lib/trendyol.php';
require_once __DIR__ . '/../server/php/lib/map.php';
require_once __DIR__ . '/../server/php/lib/sync.php';
require_once __DIR__ . '/../server/php/lib/sync_run.php';
require_once __DIR__ . '/../server/php/lib/mail.php';
require_once __DIR__ . '/../server/php/lib/verify.php';
require_once __DIR__ . '/../server/php/lib/mail_events.php';
require_once __DIR__ . '/../server/php/lib/subscription.php';
require_once __DIR__ . '/../server/php/lib/admin.php';
require_once __DIR__ . '/../server/php/lib/payment.php';
require_once __DIR__ . '/../server/php/lib/cron.php';

$db = covisca_db();
$out = cron_dispatch($db, 240.0);
echo json_encode($out, JSON_UNESCAPED_UNICODE), "\n";
