<?php
declare(strict_types=1);

/**
 * covisca — hPanel Cron İşleri için CLI tetikleyici.
 *
 * hPanel komutu (önek otomatik: /usr/bin/php /home/u544161219/):
 *   domains/covisca.com/server/php/cron-tick-cli.php
 *
 * Yalnız CLI'da çalışır; web'den çağrılamaz (web için: /cron-tick.php?k=...).
 * Anahtar gerekmez — yerel dosya, dağıtıcı kendi .env'ini yükler.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Bu betik yalnızca komut satırından çalıştırılabilir.');
}

require_once __DIR__ . '/lib/env.php';
covisca_env_load();
require_once __DIR__ . '/lib/crypto.php';
require_once __DIR__ . '/lib/db.php';
require_once __DIR__ . '/lib/resilience.php';
require_once __DIR__ . '/lib/integration.php';
require_once __DIR__ . '/lib/engine.php';
require_once __DIR__ . '/lib/order.php';
require_once __DIR__ . '/lib/trendyol.php';
require_once __DIR__ . '/lib/map.php';
require_once __DIR__ . '/lib/sync.php';
require_once __DIR__ . '/lib/sync_run.php';
require_once __DIR__ . '/lib/mail.php';
require_once __DIR__ . '/lib/verify.php';
require_once __DIR__ . '/lib/mail_events.php';
require_once __DIR__ . '/lib/subscription.php';
require_once __DIR__ . '/lib/admin.php';
require_once __DIR__ . '/lib/payment.php';
require_once __DIR__ . '/lib/cron.php';

$db = covisca_db();
$out = cron_dispatch($db, 240.0);
echo json_encode($out, JSON_UNESCAPED_UNICODE), "\n";
