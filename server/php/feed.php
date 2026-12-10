<?php
declare(strict_types=1);


if (PHP_SAPI !== 'cli') { http_response_code(403); exit("Bu betik yalnızca komut satırından çalıştırılabilir.\n"); }
/*
 * covisca — XML/CSV beslemesini çeker ve uygular (cron).
 * Kullanım:
 *   php feed.php              → besleme adresi tanımlı tüm kullanıcılar
 *   php feed.php --user=3     → yalnız bir kullanıcı
 *
 * Cron: 0 * * * * php /home/KULLANICI/.../server/php/feed.php
 */

require_once __DIR__ . '/lib/crypto.php';
require_once __DIR__ . '/lib/db.php';
require_once __DIR__ . '/lib/settings.php';
require_once __DIR__ . '/lib/feed.php';

date_default_timezone_set('Europe/Istanbul');

$onlyUser = 0;
foreach ($argv as $a) {
    if (preg_match('/^--user=(\d+)$/', $a, $m)) $onlyUser = (int)$m[1];
}

$db = covisca_db();
$sql = 'SELECT id, email FROM users';
$args = [];
if ($onlyUser > 0) { $sql .= ' WHERE id = ?'; $args[] = $onlyUser; }
$st = $db->prepare($sql);
$st->execute($args);

$ok = 0; $fail = 0; $skip = 0;
foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $u) {
    $uid = (int)$u['id'];
    $s = settings_get($db, $uid);
    if (trim((string)$s['feed_url']) === '') { $skip++; continue; }

    try {
        $r = feed_run($db, $uid, 'trendyol');
    } catch (Throwable $e) {
        $r = ['ok' => false, 'message' => 'Hata: ' . $e->getMessage()];
    }
    if ($r['ok']) {
        $ok++;
        $st2 = $r['stats'] ?? [];
        printf("ok: %s · %d satır, %d eşleşti, %d güncellendi, %d eşleşmedi, %d maliyet değişti\n",
            $u['email'], (int)($st2['rows'] ?? 0), (int)($st2['matched'] ?? 0), (int)($st2['updated'] ?? 0),
            (int)($st2['missing'] ?? 0), (int)($st2['cost_changed'] ?? 0));
    } else {
        $fail++;
        settings_save($db, $uid, ['feed_last_run' => date('Y-m-d H:i:s'), 'feed_last_status' => 'HATA · ' . (string)$r['message']]);
        fwrite(STDERR, "hata: {$u['email']} → " . (string)$r['message'] . "\n");
    }
}

echo "özet: ok={$ok} hata={$fail} atlanan={$skip}\n";
