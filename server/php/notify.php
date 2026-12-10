<?php
declare(strict_types=1);


if (PHP_SAPI !== 'cli') { http_response_code(403); exit("Bu betik yalnızca komut satırından çalıştırılabilir.\n"); }
/*
 * covisca — günlük performans raporu (şablon 10).
 * Kullanım:
 *   php notify.php            → dünün özetini kuyruğa ekler ve gönderir (günde 1 kez, ayarlarda açıksa)
 *   php notify.php --force    → bugün gönderilmiş olsa da tekrar dener
 *   php notify.php --user=3   → yalnız bir kullanıcı
 *   php notify.php --today    → dün yerine bugünü raporlar
 *
 * Cron: 0 9 * * * php /home/KULLANICI/.../server/php/notify.php
 *
 * Kurallar:
 *   - Sipariş yoksa e-posta GÖNDERİLMEZ (eksik veri sıfır sayılmaz).
 *   - Son senkron 26 saatten eskiyse gönderilmez.
 *   - Mükerrer gönderim dedupe anahtarıyla engellenir (daily:uid:gün).
 */

require_once __DIR__ . '/lib/crypto.php';
require_once __DIR__ . '/lib/db.php';
require_once __DIR__ . '/lib/settings.php';
require_once __DIR__ . '/lib/finance.php';
require_once __DIR__ . '/lib/reports.php';
require_once __DIR__ . '/lib/products.php';
require_once __DIR__ . '/lib/mailer.php';
require_once __DIR__ . '/lib/mail.php';
require_once __DIR__ . '/lib/verify.php';
require_once __DIR__ . '/lib/mail_events.php';
require_once __DIR__ . '/lib/subscription.php';

date_default_timezone_set('Europe/Istanbul');

$force = in_array('--force', $argv, true);
$onlyUser = 0;
foreach ($argv as $a) {
    if (preg_match('/^--user=(\d+)$/', $a, $m)) $onlyUser = (int)$m[1];
}

$db = covisca_db();
covisca_migrate($db);

$today = date('Y-m-d');
// Sabah 09:00'da gönderilen özet DÜNÜN tamamını kapsar.
$reportDay = in_array('--today', $argv, true) ? $today : date('Y-m-d', strtotime($today . ' -1 day'));

$sql = 'SELECT id, email FROM users';
$args = [];
if ($onlyUser > 0) {
    $sql .= ' WHERE id = ?';
    $args[] = $onlyUser;
}
$st = $db->prepare($sql);
$st->execute($args);
$users = $st->fetchAll(PDO::FETCH_ASSOC);

$queued = 0;
$skipped = 0;
$notReady = 0;

foreach ($users as $u) {
    $uid = (int)$u['id'];

    // Doğrulanmamış hesaba rapor gönderilmez.
    if (!user_is_verified($db, $uid)) {
        $skipped++;
        continue;
    }

    $s = settings_get($db, $uid);
    if ((int)$s['mail_daily'] !== 1 && !$force) {
        $skipped++;
        continue;
    }
    // Paket erişimi olmayan (deneme/abonelik bitmiş) kullanıcıya rapor gönderilmez.
    if (!sub_can(sub_entitlements($db, $uid), 'dashboard')) {
        $skipped++;
        continue;
    }
    if (!$force && (string)$s['last_daily_mail'] === $today) {
        $skipped++;
        continue;
    }

    $ok = mail_event_daily_report($db, $uid, $reportDay);
    if ($ok) {
        settings_save($db, $uid, ['last_daily_mail' => $today]);
        $queued++;
    } else {
        // Sipariş yok, senkron bayat veya zaten gönderilmiş.
        $notReady++;
    }
}

// Kuyruğu hemen boşalt (cron aralığını beklemeden).
$q = mail_process_queue($db, 100);
cron_heartbeat($db, 'notify', (int)$q['failed'] > 0 ? 'error' : 'ok', $q);

echo 'özet: kuyruğa=' . $queued . ' atlanan=' . $skipped . ' uygun_değil=' . $notReady
    . ' gönderilen=' . (int)$q['sent'] . ' yeniden=' . (int)$q['retry'] . ' hata=' . (int)$q['failed'] . "\n";
