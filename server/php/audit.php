<?php
declare(strict_types=1);

/*
 * covisca — Super Admin denetim (audit) aracı.
 *
 *   php audit.php verify                 → DB hash zinciri + dış log doğrulama
 *   php audit.php snapshot [outDir]      → HMAC imzalı, sunucudan bağımsız arşive itilmeye hazır snapshot
 *
 * Snapshot dosyası: audit-YYYYmmdd-Hisss.json + .sig (HMAC-SHA256, data/.enc-key).
 * Bu dosya NFS/S3/rclone/rsync ile başka bir sunucuya kopyalanabilir; DB ele geçirilse
 * bile geçmiş zincir diske yazılmış imzalı snapshot ile çapraz doğrulanabilir.
 */

if (PHP_SAPI !== 'cli') { http_response_code(403); exit("Bu betik yalnızca komut satırından çalıştırılabilir.\n"); }

require_once __DIR__ . '/lib/crypto.php';
require_once __DIR__ . '/lib/db.php';
require_once __DIR__ . '/lib/admin.php';

$db = covisca_db();
$cmd = $argv[1] ?? 'verify';

if ($cmd === 'verify') {
    $r = admin_audit_verify($db, 100000);
    echo json_encode($r, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n";
    exit(!empty($r['ok']) ? 0 : 1);
}

if ($cmd === 'snapshot') {
    $outDir = trim((string)($argv[2] ?? '')) ?: (covisca_data_dir() . '/audit-archive');
    if (!is_dir($outDir) && !@mkdir($outDir, 0700, true) && !is_dir($outDir)) {
        fwrite(STDERR, "Arşiv dizini oluşturulamadı: {$outDir}\n");
        exit(1);
    }
    $verify = admin_audit_verify($db, 100000);
    $last = $db->query('SELECT id, row_hash, created_at FROM admin_audit ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC) ?: [];
    $count = (int)$db->query('SELECT COUNT(*) FROM admin_audit')->fetchColumn();
    $log = admin_audit_log_path();
    $logHash = is_file($log) ? hash_file('sha256', $log) : '';
    $payload = [
        'generated_at' => gmdate('Y-m-d H:i:s'),
        'verify' => $verify,
        'audit_count' => $count,
        'last' => $last,
        'external_log' => ['path' => $log, 'sha256' => $logHash],
    ];
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) { fwrite(STDERR, "Snapshot üretilemedi.\n"); exit(1); }
    $stamp = gmdate('Ymd-His');
    $file = $outDir . '/audit-' . $stamp . '.json';
    file_put_contents($file, $json, LOCK_EX);
    $sig = hash_hmac('sha256', $json, covisca_enc_key());
    file_put_contents($file . '.sig', $sig . "\n", LOCK_EX);
    @chmod($file, 0600);
    @chmod($file . '.sig', 0600);
    echo json_encode(['ok' => !empty($verify['ok']), 'file' => $file, 'sig' => $file . '.sig', 'sha256' => hash('sha256', $json)], JSON_UNESCAPED_UNICODE), "\n";
    exit(!empty($verify['ok']) ? 0 : 2);
}

fwrite(STDERR, "Kullanım: php audit.php verify | snapshot [outDir]\n");
exit(2);
