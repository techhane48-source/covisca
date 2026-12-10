<?php
declare(strict_types=1);


if (PHP_SAPI !== 'cli') { http_response_code(403); exit("Bu betik yalnızca komut satırından çalıştırılabilir.\n"); }
/*
 * covisca — SQLite yedeği (WAL güvenli, VACUUM INTO).
 *
 *   php backup.php [gun=14]            → yedek al + eski yedekleri temizle (cron: günde 1)
 *   php backup.php encrypt [dosya]     → AES-256-GCM; anahtar: COVISCA_BACKUP_KEY (SUNUCU DIŞINDA saklanır!)
 *   php backup.php decrypt <in> <out>  → şifreli kopyayı çözer
 *   php backup.php verify <dosya>      → integrity_check + tablo sayıları
 *   php backup.php restore-drill [dosya] → izole doğrulama + RPO/RTO ölçümü (canlı DB değişmez)
 */

require_once __DIR__ . '/lib/crypto.php';
require_once __DIR__ . '/lib/db.php';

function covisca_backup_key(): ?string {
    $key = (string)(getenv('COVISCA_BACKUP_KEY') ?: '');
    if ($key === '') return null;
    return hash('sha256', $key, true); // 32 baytlık türetilmiş anahtar
}

function covisca_backup_encrypt(string $src, string $dst): bool {
    $key = covisca_backup_key();
    if ($key === null) { fwrite(STDERR, "COVISCA_BACKUP_KEY tanımlı değil (anahtar sunucu dışında saklanmalı).\n"); return false; }
    $plain = (string)file_get_contents($src);
    $iv = random_bytes(12);
    $tag = '';
    $cipher = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
    if ($cipher === false) { fwrite(STDERR, "Şifreleme başarısız.\n"); return false; }
    file_put_contents($dst, 'CVB1' . $iv . $tag . $cipher);
    return is_file($dst);
}

function covisca_backup_decrypt(string $src, string $dst): bool {
    $key = covisca_backup_key();
    if ($key === null) { fwrite(STDERR, "COVISCA_BACKUP_KEY tanımlı değil.\n"); return false; }
    $raw = (string)file_get_contents($src);
    if (substr($raw, 0, 4) !== 'CVB1') { fwrite(STDERR, "Bilinmeyen şifreli yedek biçimi.\n"); return false; }
    $iv = substr($raw, 4, 12);
    $tag = substr($raw, 16, 16);
    $cipher = substr($raw, 32);
    $plain = openssl_decrypt($cipher, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
    if ($plain === false) { fwrite(STDERR, "Çözme başarısız (anahtar/bozulma).\n"); return false; }
    file_put_contents($dst, $plain);
    return is_file($dst);
}

function covisca_backup_verify(string $file): array {
    $tmp = tempnam(sys_get_temp_dir(), 'cvs-ver-');
    copy($file, $tmp);
    $pdo = new PDO('sqlite:' . $tmp, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $integrity = (string)$pdo->query('PRAGMA integrity_check')->fetchColumn();
    $counts = [];
    foreach (['users', 'orders', 'payments', 'subscriptions', 'products'] as $t) {
        try { $counts[$t] = (int)$pdo->query("SELECT COUNT(*) FROM {$t}")->fetchColumn(); }
        catch (Throwable $e) { $counts[$t] = null; }
    }
    @unlink($tmp);
    return ['integrity' => $integrity, 'counts' => $counts];
}

$arg1 = $argv[1] ?? '';
$arg2 = $argv[2] ?? '';
$arg3 = $argv[3] ?? '';

if (in_array($arg1, ['help', '--help', '-h'], true)) {
    fwrite(STDERR, "Kullanım: php backup.php [gun=14] | encrypt [dosya] | decrypt <in> <out> | verify <dosya> | restore-drill [dosya]\n");
    exit(0);
}

$dataDir = covisca_data_dir();
$backupDir = $dataDir . '/backups';
if (!is_dir($backupDir) && !@mkdir($backupDir, 0700, true) && !is_dir($backupDir)) {
    fwrite(STDERR, "Yedek dizini oluşturulamadı: {$backupDir}\n");
    exit(1);
}
$db = covisca_db(); // migration + WAL

if ($arg1 === 'encrypt') {
    $src = $arg2 !== '' ? $arg2 : (glob($backupDir . '/app-*.sqlite') ? array_reduce(glob($backupDir . '/app-*.sqlite'),
        static fn($c, $f) => (filemtime((string)$f) > filemtime((string)$c) ? $f : $c)) : '');
    if ($src === '' || !is_file($src)) { fwrite(STDERR, "Şifrelenecek yedek yok.\n"); exit(1); }
    echo 'Şifreli: ' . ($src . '.enc') . (covisca_backup_encrypt($src, $src . '.enc') ? " (ok)\n" : " (HATA)\n");
    exit(covisca_backup_encrypt($src, $src . '.enc') ? 0 : 1);
}
if ($arg1 === 'decrypt') {
    if ($arg2 === '' || $arg3 === '') { fwrite(STDERR, "Kullanım: php backup.php decrypt <in.enc> <out>\n"); exit(2); }
    exit(covisca_backup_decrypt($arg2, $arg3) ? 0 : 1);
}
if ($arg1 === 'verify') {
    if ($arg2 === '') { fwrite(STDERR, "Kullanım: php backup.php verify <dosya>\n"); exit(2); }
    echo json_encode(covisca_backup_verify($arg2), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n";
    exit(0);
}
if ($arg1 === 'restore-drill') {
    $file = $arg2 !== '' ? $arg2 : (glob($backupDir . '/app-*.sqlite') ? array_reduce(glob($backupDir . '/app-*.sqlite'),
        static fn($c, $f) => (filemtime((string)$f) > filemtime((string)$c) ? $f : $c)) : '');
    if ($file === '' || !is_file($file)) { fwrite(STDERR, "Yedek dosyası yok.\n"); exit(1); }
    $t0 = microtime(true);
    $res = covisca_backup_verify($file);
    $rto = round(microtime(true) - $t0, 2);
    $rpo = max(0, time() - (int)filemtime($file));
    $ok = $res['integrity'] === 'ok';
    cron_heartbeat($db, 'restore-drill', $ok ? 'ok' : 'error', ['file' => basename($file), 'rpo_s' => $rpo, 'rto_s' => $rto]);
    echo json_encode([
        'ok' => $ok,
        'file' => basename($file),
        'rpo_seconds' => $rpo,      // son yedekten bu yana geçen süre = olası veri kaybı penceresi
        'rto_seconds' => $rto,      // izole geri yükleme + bütünlük süresi
        'integrity' => $res['integrity'],
        'counts' => $res['counts'],
        'note' => 'Tatbikat izole geçici dizinde yapıldı; canlı DB değiştirilmedi.',
    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n";
    exit($ok ? 0 : 1);
}

/* ---- Varsayılan: yedek al ---- */
$keepDays = max(1, (int)($arg1 !== '' ? $arg1 : 14));
$stamp = date('Ymd-His');
$target = $backupDir . '/app-' . $stamp . '.sqlite';

// VACUUM INTO canlı bağlantıda tutarlı kopya üretir (WAL dahil).
$quoted = str_replace("'", "''", $target);
$db->exec("VACUUM INTO '{$quoted}'");

if (!is_file($target)) {
    fwrite(STDERR, "Yedek yazılamadı: {$target}\n");
    exit(1);
}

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
