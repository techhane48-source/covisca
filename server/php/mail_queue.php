<?php
declare(strict_types=1);


if (PHP_SAPI !== 'cli') { http_response_code(403); exit("Bu betik yalnızca komut satırından çalıştırılabilir.\n"); }
/*
 * covisca — e-posta kuyruğu işçisi.
 *
 * Hostinger cron (5 dakikada bir):
 *    *&#47;5 * * * * php /home/KULLANICI/.../server/php/mail_queue.php
 *
 * Davranış:
 *   - mail_outbox içindeki zamanı gelmiş 'pending' kayıtları gönderir
 *   - başarısızlıkta geri çekilme (1 dk → 5 → 15 → 1 saat → 3 saat), en fazla 5 deneme
 *   - aynı iş iki kez çalışmasın diye kilit dosyası
 *   - sırlar (doğrulama kodu / sıfırlama token'ı) bu kuyrukta tutulmaz
 */

require_once __DIR__ . '/lib/crypto.php';
require_once __DIR__ . '/lib/db.php';
require_once __DIR__ . '/lib/mailer.php';
require_once __DIR__ . '/lib/mail.php';

$limit = 50;
foreach ($argv ?? [] as $a) {
    if (preg_match('/^--limit=(\d+)$/', (string)$a, $m)) $limit = max(1, min(200, (int)$m[1]));
}

$db = covisca_db();
covisca_migrate($db);

$lockPath = covisca_data_dir() . '/mail-queue.lock';
$lock = @fopen($lockPath, 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    echo "başka bir kuyruk işçisi çalışıyor\n";
    exit(0);
}
register_shutdown_function(static function () use ($lock): void {
    if ($lock) { flock($lock, LOCK_UN); fclose($lock); }
});

$stats = mail_process_queue($db, $limit);
cron_heartbeat($db, 'mail_queue', (int)$stats['failed'] > 0 ? 'error' : 'ok', $stats);
echo json_encode($stats, JSON_UNESCAPED_UNICODE), "\n";
