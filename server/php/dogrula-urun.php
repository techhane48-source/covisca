<?php
declare(strict_types=1);


if (PHP_SAPI !== 'cli') { http_response_code(403); exit("Bu betik yalnızca komut satırından çalıştırılabilir.\n"); }
/*
 * covisca — Ürün Kârlılık Analizi doğrulaması (melontik item-profitability ile).
 * Kullanım: php dogrula-urun.php "<Bearer>" [userId=3] [baslangic=2026-11-10] [bitis=2026-12-09]
 */

require_once __DIR__ . '/lib/crypto.php';
require_once __DIR__ . '/lib/db.php';
require_once __DIR__ . '/lib/reports.php';

$token = 'Bearer ' . (string)($argv[1] ?? '');
$uid = (int)($argv[2] ?? 3);
$fromD = (string)($argv[3] ?? '2026-11-10');
$toD = (string)($argv[4] ?? '2026-12-09');

$utc = new DateTimeZone('UTC');
$startDay = DateTimeImmutable::createFromFormat('Y-m-d', $fromD, $utc);
$startIso = $startDay->modify('-1 day')->format('Y-m-d') . 'T21:00:00.000Z';
$endIso = $toD . 'T20:59:00.000Z';
$from = $fromD . ' 00:00:00';
$to = date('Y-m-d', strtotime($toD . ' +1 day')) . ' 00:00:00';

$url = 'https://api.melontik.com/api/trendyol/report/item-profitability/?' . http_build_query([
    'start_date' => $startIso, 'end_date' => $endIso,
]);
$ch = curl_init($url);
curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['Authorization: ' . $token], CURLOPT_TIMEOUT => 180]);
$body = curl_exec($ch);
curl_close($ch);
$mel = json_decode((string)$body, true)['result'] ?? [];
if (!$mel) { fwrite(STDERR, "melontik veri yok\n"); exit(1); }

// Melontik: ürün kartı bazında toplamlar
$M = [];
foreach ($mel as $card) {
    $pid = (string)($card['product_content_id'] ?? '');
    $M[$pid] = [
        'title' => (string)($card['title'] ?? ''),
        'qty' => (int)($card['total_quantity'] ?? 0),
        'sale' => (float)($card['total_sale'] ?? 0),
        'cost' => (float)($card['total_cost'] ?? 0),
        'profit' => (float)($card['total_profit'] ?? 0),
    ];
}

// Bizim rapor satırları → ürün kartı bazında topla
$db = covisca_db();
$rows = report_product_rows($db, $uid, 'trendyol', $from, $to);
$O = [];
foreach ($rows as $r) {
    $pid = $r['product_id'] !== '' ? $r['product_id'] : 'bc:' . $r['barcode'];
    $O[$pid] ??= ['qty' => 0, 'sale' => 0.0, 'cost' => 0.0, 'profit' => 0.0];
    $O[$pid]['qty'] += (int)$r['qty'];
    $O[$pid]['sale'] += (float)$r['sale'];
    $O[$pid]['cost'] += (float)$r['cost'];
    $O[$pid]['profit'] += (float)$r['profit'];
}

$all = array_unique(array_merge(array_keys($M), array_keys($O)));
$t = ['n' => 0, 'qty' => 0, 'sale' => 0.0, 'cost' => 0.0, 'profit' => 0.0];
$tp = ['qty' => 0, 'sale' => 0.0, 'cost' => 0.0, 'profit' => 0.0];
$rowsDiff = [];
foreach ($all as $pid) {
    $m = $M[$pid] ?? ['qty' => 0, 'sale' => 0.0, 'cost' => 0.0, 'profit' => 0.0, 'title' => '—'];
    $o = $O[$pid] ?? ['qty' => 0, 'sale' => 0.0, 'cost' => 0.0, 'profit' => 0.0];
    $t['n']++;
    $t['qty'] += $o['qty'] - $m['qty'];
    $t['sale'] += $o['sale'] - $m['sale'];
    $t['cost'] += $o['cost'] - $m['cost'];
    $t['profit'] += $o['profit'] - $m['profit'];
    $tp['qty'] += $m['qty'];
    $tp['sale'] += $m['sale'];
    $tp['cost'] += $m['cost'];
    $tp['profit'] += $m['profit'];
    $d = round($o['profit'] - $m['profit'], 2);
    if (abs($d) >= 0.01 || $o['qty'] !== $m['qty'] || abs($o['sale'] - $m['sale']) >= 0.01) {
        $rowsDiff[] = [$pid, $m['title'], $m['qty'], $o['qty'], round($o['sale'] - $m['sale'], 2), round($o['cost'] - $m['cost'], 2), $d];
    }
}
echo "DÖNEM: $fromD → $toD | ürün kartı melontik=" . count($M) . " biz=" . count($O) . "\n";
echo 'melontik toplam: adet=' . $tp['qty'] . ' ciro=' . number_format($tp['sale'], 2, ',', '.')
    . ' maliyet=' . number_format($tp['cost'], 2, ',', '.') . ' kâr=' . number_format($tp['profit'], 2, ',', '.') . "\n";
echo 'fark            : adet=' . $t['qty'] . ' ciro=' . number_format($t['sale'], 2, ',', '.')
    . ' maliyet=' . number_format($t['cost'], 2, ',', '.') . ' kâr=' . number_format($t['profit'], 2, ',', '.') . "\n";
echo 'farklı ürün kartı=' . count($rowsDiff) . "\n";
usort($rowsDiff, static fn($a, $b) => abs($b[6]) <=> abs($a[6]));
foreach (array_slice($rowsDiff, 0, 12) as $x) {
    echo '  ' . $x[0] . ' adet=' . $x[2] . '/' . $x[3] . ' dCiro=' . $x[4] . ' dMaliyet=' . $x[5] . ' dKar=' . $x[6] . ' | ' . mb_substr((string)$x[1], 0, 40) . "\n";
}
