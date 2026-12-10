<?php
declare(strict_types=1);


if (PHP_SAPI !== 'cli') { http_response_code(403); exit("Bu betik yalnızca komut satırından çalıştırılabilir.\n"); }
/*
 * covisca — SQLite yedeği (WAL güvenli, VACUUM INTO).
 * Kullanım: php backup.php [gun=14]
 * Cron önerisi: günde 1 kez → php /home/KULLANICI/.../server/php/backup.php 14
 *
 * Yedekler data/backups/ altına tarih damgasıyla yazılır; son N günden eskiler silinir.
 */

require_once __DIR__ . '/lib/crypto.php';
require_once __DIR__ . '/lib/db.php';

$keepDays = max(1, (int)($argv[1] ?? 14));

$dataDir = covisca_data_dir();
$backupDir = $dataDir . '/backups';
if (!is_dir($backupDir) && !@mkdir($backupDir, 0700, true) && !is_dir($backupDir)) {
    fwrite(STDERR, "Yedek dizini oluşturulamadı: {$backupDir}\n");
    exit(1);
}

$db = covisca_db(); // migration + WAL
$stamp = date('Ymd-His');
$target = $backupDir . '/app-' . $stamp . '.sqlite';

// VACUUM INTO canlı bağlantıda tutarlı kopya üretir (WAL dahil).
$quoted = str_replace("'", "''", $target);
$db->exec("VACUUM INTO '{$quoted}'");

if (!is_file($target)) {
    fwrite(STDERR, "Yedek yazılamadı: {$target}\n");
    exit(1);
}

// Eski yedekleri temizle
$deleted = 0;
$cutoff = time() - $keepDays * 86400;
foreach (glob($backupDir . '/app-*.sqlite') ?: [] as $file) {
    if (filemtime($file) < $cutoff) {
        if (@unlink($file)) $deleted++;
    }
}

cron_heartbeat($db, 'backup', 'ok', ['file' => basename($target), 'size' => filesize($target), 'deleted' => $deleted]);

printf("Yedek: %s (%.2f MB) · silinen eski yedek: %d · saklama: %d gün\n",
    $target, filesize($target) / 1048576, $deleted, $keepDays);
