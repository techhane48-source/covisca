<?php
declare(strict_types=1);

/*
 * covisca — kontrollü yük testi (Aşama 6): GERÇEK HTTP, izole ortam.
 *
 *   php audit-load.php [10|50|100|250] [tekrar]
 *
 * Senaryo: N eşzamanlı istemci × tekrar × { /healthz, /fiyat, /giris (GET) }.
 * Salt okuma uçlar (veri mutasyonu yok). Sunucu: php -S izole temp veri dizininde.
 *
 * Sınır (dürüst rapor): bu test yerel makinede PHP built-in sunucuya karşıdır;
 * Hostinger üretim kapasitesini TEMSİL ETMEZ. Üretim ölçümü ayrıdır (harici bağımlılık).
 */

if (PHP_SAPI !== 'cli') { http_response_code(403); exit("Yalnızca CLI.\n"); }

$conc = max(1, (int)($argv[1] ?? 10));
$rounds = max(1, (int)($argv[2] ?? 5));
$fast = in_array('fast', $argv, true); // yalnız /healthz (yüksek eşzamanlılıkta süre disiplini)
if ($conc > 250) $conc = 250;

$dataDir = sys_get_temp_dir() . '/covisca-load-' . bin2hex(random_bytes(6));
putenv('COVISCA_DATA_DIR=' . $dataDir);
putenv('SMTP_HOST=');
putenv('PAYMENT_PROVIDER=mock');
putenv('PAYMENT_MOCK_ENABLED=1');

require_once __DIR__ . '/lib/crypto.php';
require_once __DIR__ . '/lib/db.php';
covisca_db(); // migration

$port = 8016;
$base = "http://127.0.0.1:{$port}";
$proc = proc_open(PHP_BINARY . " -S 127.0.0.1:{$port} -t public public/index.php",
    [1 => ['file', $dataDir . '/server.log', 'w'], 2 => ['file', $dataDir . '/server.log', 'a']], $pipes, __DIR__);
usleep(900000);

$paths = $fast ? ['/healthz'] : ['/healthz', '/fiyat', '/giris'];
$results = [];
$mh = curl_multi_init();
$totalReq = $conc * $rounds * count($paths);
$batch = [];

$t0 = microtime(true);
$issued = 0;
$latencies = [];
$errors = 0;

$launch = static function (string $path) use ($base, &$batch, &$issued): void {
    $ch = curl_init($base . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20,
        CURLOPT_FOLLOWLOCATION => false, CURLOPT_PRIVATE => $path . '|' . (string)(microtime(true))]);
    curl_multi_add_handle($batch['mh'], $ch);
    $batch['handles'][] = $ch;
    $issued++;
};

$collect = static function () use (&$batch, &$latencies, &$errors, &$done): void {
    do {
        curl_multi_exec($batch['mh'], $running);
        while ($msg = curl_multi_info_read($batch['mh'])) {
            $ch = $msg['handle'];
            $info = curl_getinfo($ch);
            $priv = (string)curl_getinfo($ch, CURLINFO_PRIVATE);
            [$path, $t] = explode('|', $priv);
            $latencies[$path][] = (microtime(true) - (float)$t) * 1000;
            $code = (int)$info['http_code'];
            if ($code < 200 || $code >= 500) $errors++;
            $done++;
            curl_multi_remove_handle($batch['mh'], $ch);
            curl_close($ch);
        }
        if ($running > 0) curl_multi_select($batch['mh'], 0.05);
    } while ($running > 0);
};

$batch['mh'] = $mh;
$done = 0;
while ($done < $totalReq) {
    while ($issued < min($totalReq, $done + $conc * count($paths))) {
        $p = $paths[$issued % count($paths)];
        $launch($p);
    }
    curl_multi_exec($mh, $running);
    usleep(2000);
    $collect();
}
$elapsed = microtime(true) - $t0;

$summary = ['concurrency' => $conc, 'rounds' => $rounds, 'paths' => implode(',', $paths), 'total_requests' => $totalReq,
            'elapsed_s' => round($elapsed, 2), 'rps' => round($totalReq / max(0.001, $elapsed), 1),
            'http_errors' => $errors];
foreach ($paths as $p) {
    $l = $latencies[$p] ?? [];
    sort($l);
    $n = count($l);
    $summary[$p] = $n === 0 ? null : [
        'n' => $n,
        'avg_ms' => round(array_sum($l) / $n, 1),
        'p50_ms' => round($l[(int)floor($n * 0.5)], 1),
        'p95_ms' => round($l[min($n - 1, (int)floor($n * 0.95))], 1),
        'max_ms' => round($l[$n - 1], 1),
    ];
}
$summary['note'] = 'Yerel PHP built-in sunucu; Hostinger üretim kapasitesini temsil etmez.';

proc_terminate($proc);
proc_close($proc);

echo json_encode($summary, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n";
exit($errors === 0 ? 0 : 1);
