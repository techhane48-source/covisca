<?php
declare(strict_types=1);


if (PHP_SAPI !== 'cli') { http_response_code(403); exit("Bu betik yalnızca komut satırından çalıştırılabilir.\n"); }
/*
 * covisca — Kategori Kârlılık doğrulaması (melontik category-profitability ile).
 * Kullanım: php dogrula-kategori-rapor.php "<Bearer>" [userId=3] [baslangic] [bitis]
 */

require_once __DIR__ . '/lib/crypto.php';
require_once __DIR__ . '/lib/db.php';
require_once __DIR__ . '/lib/reports.php';

$token = 'Bearer ' . (string)($argv[1] ?? '');
$uid = (int)($argv[2] ?? 3);
$fromD = (string)($argv[3] ?? '2026-11-10');
$toD = (string)($argv[4] ?? '2026-12-09');

$utc = new DateTimeZone('UTC');
$startIso = DateTimeImmutable::createFromFormat('Y-m-d', $fromD, $utc)->modify('-1 day')->format('Y-m-d') . 'T21:00:00.000Z';
$endIso = $toD . 'T20:59:00.000Z';
$from = $fromD . ' 00:00:00';
$to = DateTimeImmutable::createFromFormat('Y-m-d', $toD, $utc)->modify('+1 day')->format('Y-m-d') . ' 00:00:00';

$url = 'https://api.melontik.com/api/trendyol/report/category-profitability/?' . http_build_query([
    'start_date' => $startIso, 'end_date' => $endIso,
]);
$ch = curl_init($url);
curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['Authorization: ' . $token], CURLOPT_TIMEOUT => 180]);
$body = curl_exec($ch);
curl_close($ch);
$mel = json_decode((string)$body, true)['result'] ?? [];
if (!$mel) { fwrite(STDERR, "melontik veri yok\n"); exit(1); }

echo 'melontik anahtar: ' . implode(',', array_keys($mel[0])) . "\n";

$db = covisca_db();
$ours = report_category_rows(report_product_rows($db, $uid, 'trendyol', $from, $to));
$O = [];
foreach ($ours as $r) $O[$r['category']] = $r;

$M = [];
foreach ($mel as $r) {
    $cat = (string)($r['category'] ?? $r['category_name'] ?? '');
    $M[$cat] = [
        'qty' => (int)($r['total_quantity'] ?? 0),
        'sale' => (float)($r['total_sale'] ?? 0),
        'cost' => (float)($r['total_cost'] ?? 0),
        'profit' => (float)($r['total_profit'] ?? 0),
    ];
}

$t = ['qty' => 0, 'sale' => 0.0, 'cost' => 0.0, 'profit' => 0.0];
$rows = [];
foreach (array_unique(array_merge(array_keys($M), array_keys($O))) as $cat) {
    $m = $M[$cat] ?? ['qty' => 0, 'sale' => 0.0, 'cost' => 0.0, 'profit' => 0.0];
    $o = $O[$cat] ?? ['qty' => 0, 'sale' => 0.0, 'cost' => 0.0, 'profit' => 0.0];
    $t['qty'] += $o['qty'] - $m['qty'];
    $t['sale'] += $o['sale'] - $m['sale'];
    $t['cost'] += $o['cost'] - $m['cost'];
    $t['profit'] += $o['profit'] - $m['profit'];
    if (abs($o['profit'] - $m['profit']) >= 0.01) {
        $rows[] = [$cat, $m['qty'], $o['qty'], round($o['sale'] - $m['sale'], 2), round($o['profit'] - $m['profit'], 2)];
    }
}
usort($rows, static fn($a, $b) => abs($b[4]) <=> abs($a[4]));
echo 'kategori melontik=' . count($M) . ' biz=' . count($O) . "\n";
echo 'fark: adet=' . $t['qty'] . ' ciro=' . number_format($t['sale'], 2, ',', '.')
    . ' maliyet=' . number_format($t['cost'], 2, ',', '.') . ' kâr=' . number_format($t['profit'], 2, ',', '.') . "\n";
echo 'farklı kategori=' . count($rows) . "\n";
foreach (array_slice($rows, 0, 10) as $x) {
    echo '  ' . mb_substr((string)$x[0], 0, 34) . ' adet=' . $x[1] . '/' . $x[2] . ' dCiro=' . $x[3] . ' dKar=' . $x[4] . "\n";
}
