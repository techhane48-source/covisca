<?php
declare(strict_types=1);


if (PHP_SAPI !== 'cli') { http_response_code(403); exit("Bu betik yalnızca komut satırından çalıştırılabilir.\n"); }
/*
 * Kategori kırılımı: melontik profit_calculated / bizim cost_missing.
 * Kullanım: php dogrula-kategori.php "<Bearer>" [userId=3]
 */

require_once __DIR__ . '/lib/crypto.php';
require_once __DIR__ . '/lib/db.php';

$token = 'Bearer ' . (string)($argv[1] ?? '');
$uid = (int)($argv[2] ?? 3);

$url = 'https://api.melontik.com/api/trendyol/report/order-profitability/?' . http_build_query([
    'start_date' => '2026-11-09T21:00:00.000Z', 'end_date' => '2026-12-09T20:59:00.000Z',
    'page' => 1, 'page_size' => 1000, 'include_missing_cost' => 'true',
]);
$ch = curl_init($url);
curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['Authorization: ' . $token], CURLOPT_TIMEOUT => 180]);
$body = curl_exec($ch);
curl_close($ch);
$mel = json_decode((string)$body, true)['result'] ?? [];

$M = [];
foreach ($mel as $r) {
    $n = (string)$r['order_number'];
    $M[$n] ??= ['profit' => 0.0, 'cost' => 0.0, 'sale' => 0.0, 'calc' => false, 'items' => []];
    $M[$n]['profit'] += (float)$r['profit'];
    $M[$n]['cost'] += (float)$r['cost'];
    $M[$n]['sale'] += (float)$r['sale'];
    if (!empty($r['profit_calculated'])) $M[$n]['calc'] = true;
    foreach ((array)($r['items'] ?? []) as $it) $M[$n]['items'][] = $it;
}
$db = covisca_db();
$st = $db->prepare('SELECT order_number, SUM(cost_missing) cm, SUM(profit) p, SUM(cost) c, SUM(sale) s
    FROM orders WHERE user_id = ? AND order_date >= ? AND order_date < ? AND LOWER(status) <> \'cancelled\' GROUP BY order_number');
$st->execute([$uid, '2026-11-10 00:00:00', '2026-12-10 00:00:00']);
$O = [];
foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $O[(string)$r['order_number']] = ['cm' => (int)$r['cm'], 'profit' => (float)$r['p'], 'cost' => (float)$r['c'], 'sale' => (float)$r['s']];
}

$cats = [];
$odd = [];
foreach ($M as $n => $m) {
    if (!isset($O[$n])) continue;
    $o = $O[$n];
    $k = 'melCalc=' . ($m['calc'] ? 1 : 0) . ' bizCm=' . ($o['cm'] > 0 ? 1 : 0);
    $cats[$k] ??= ['n' => 0, 'dp' => 0.0, 'dc' => 0.0];
    $cats[$k]['n']++;
    $cats[$k]['dp'] += $o['profit'] - $m['profit'];
    $cats[$k]['dc'] += $o['cost'] - $m['cost'];
    // melontik kâr hesaplamadı ama bizde maliyet tam → hangi ürün?
    if (!$m['calc'] && $o['cm'] === 0 && abs($o['profit']) > 0.005) {
        $odd[] = [$n, round($o['profit'], 2), $m['items']];
    }
}
ksort($cats);
foreach ($cats as $k => $v) {
    printf("%-24s n=%4d dKar=%12s dMaliyet=%12s\n", $k, $v['n'],
        number_format($v['dp'], 2, ',', '.'), number_format($v['dc'], 2, ',', '.'));
}
echo "\nmelontik kâr hesaplamadı ama bizde kâr var: " . count($odd) . "\n";
foreach (array_slice($odd, 0, 5) as $x) {
    echo "  $x[0] bizKar=$x[1] melItems=" . count($x[2]) . "\n";
    foreach (array_slice($x[2], 0, 3) as $it) {
        echo "     " . ($it['barcode'] ?? '-') . ' cost=' . json_encode($it['cost'] ?? null) . ' q=' . ($it['quantity'] ?? '?') . "\n";
    }
}
