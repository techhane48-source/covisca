<?php
declare(strict_types=1);


if (PHP_SAPI !== 'cli') { http_response_code(403); exit("Bu betik yalnızca komut satırından çalıştırılabilir.\n"); }
/*
 * Faturası kesilmemiş (tahmini kargo) siparişlerin melontik ile karşılaştırması.
 * Kullanım: php dogrula-faturasiz.php "<Bearer>" [userId=3]
 */

require_once __DIR__ . '/lib/crypto.php';
require_once __DIR__ . '/lib/db.php';

$token = 'Bearer ' . (string)($argv[1] ?? '');
$uid = (int)($argv[2] ?? 3);
if (strlen($token) < 30) { fwrite(STDERR, "token gerekli\n"); exit(2); }

$url = 'https://api.melontik.com/api/trendyol/report/order-profitability/?' . http_build_query([
    'start_date' => '2026-11-09T21:00:00.000Z', 'end_date' => '2026-12-09T20:59:00.000Z',
    'page' => 1, 'page_size' => 1000, 'include_missing_cost' => 'true',
]);
$ch = curl_init($url);
curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['Authorization: ' . $token], CURLOPT_TIMEOUT => 180]);
$body = curl_exec($ch);
curl_close($ch);
$mel = json_decode((string)$body, true)['result'] ?? [];
if (!$mel) { fwrite(STDERR, "melontik veri yok\n"); exit(1); }

$M = [];
foreach ($mel as $r) {
    $n = (string)$r['order_number'];
    $M[$n] ??= ['kargo' => 0.0, 'src' => '', 'sale' => 0.0, 'profit' => 0.0, 'cost' => 0.0, 'calc' => false];
    $M[$n]['kargo'] += (float)$r['delivery_price'];
    $M[$n]['sale'] += (float)$r['sale'];
    $M[$n]['profit'] += (float)$r['profit'];
    $M[$n]['cost'] += (float)$r['cost'];
    $M[$n]['src'] = (string)(($r['delivery_price_detail'] ?? [])['source'] ?? '');
    if (!empty($r['profit_calculated'])) $M[$n]['calc'] = true;
}

$db = covisca_db();
$st = $db->prepare("SELECT order_number, order_date, status, SUM(cargo) k, SUM(profit) p, SUM(cost) c,
        SUM(sale) s, SUM(cost_missing) cm, GROUP_CONCAT(DISTINCT cargo_source) src
    FROM orders WHERE user_id = ? AND order_date >= ? AND order_date < ? AND LOWER(status) <> 'cancelled'
    GROUP BY order_number");
$st->execute([$uid, '2026-11-10 00:00:00', '2026-12-10 00:00:00']);

$groups = [
    'fatura'   => ['n' => 0, 'dk' => 0.0, 'dp' => 0.0, 'ds' => 0.0, 'dc' => 0.0, 'kendi' => 0.0, 'mel' => 0.0],
    'tahmini'  => ['n' => 0, 'dk' => 0.0, 'dp' => 0.0, 'ds' => 0.0, 'dc' => 0.0, 'kendi' => 0.0, 'mel' => 0.0],
];
$aging = [];
foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $n = (string)$r['order_number'];
    if (!isset($M[$n])) continue;
    $g = str_contains((string)$r['src'], 'fatura') ? 'fatura' : 'tahmini';
    $groups[$g]['n']++;
    $groups[$g]['dk'] += (float)$r['k'] - $M[$n]['kargo'];
    $groups[$g]['dp'] += (float)$r['p'] - $M[$n]['profit'];
    $groups[$g]['ds'] += (float)$r['s'] - $M[$n]['sale'];
    $groups[$g]['dc'] += (float)$r['c'] - $M[$n]['cost'];
    $groups[$g]['kendi'] += (float)$r['k'];
    $groups[$g]['mel'] += $M[$n]['kargo'];

    // yaş kovası (tahmini olanlar için)
    $age = (int)floor((strtotime('2026-12-09 23:59:59') - strtotime((string)$r['order_date'])) / 86400);
    $bucket = $g . '|' . ($age <= 7 ? '0-7g' : ($age <= 14 ? '8-14g' : ($age <= 21 ? '15-21g' : ($age <= 30 ? '22-30g' : '30g+'))));
    $aging[$bucket] ??= ['n' => 0, 'dk' => 0.0];
    $aging[$bucket]['n']++;
    $aging[$bucket]['dk'] += (float)$r['k'] - $M[$n]['kargo'];
}

echo "KARGO KAYNAĞI KIRILIMI (10 Kas – 9 Ara)\n";
foreach ($groups as $g => $v) {
    printf("%-8s n=%4d | kargo biz=%12s mel=%12s fark=%8s | kar fark=%8s | ciro fark=%7s | maliyet fark=%7s\n",
        $g, $v['n'],
        number_format($v['kendi'], 2, ',', '.'), number_format($v['mel'], 2, ',', '.'),
        number_format($v['dk'], 2, ',', '.'), number_format($v['dp'], 2, ',', '.'),
        number_format($v['ds'], 2, ',', '.'), number_format($v['dc'], 2, ',', '.'));
}
ksort($aging);
echo "\nYAŞ KOVASI (tahmini/fatura)\n";
foreach ($aging as $k => $v) {
    printf("%-16s n=%4d kargo fark=%8s\n", $k, $v['n'], number_format($v['dk'], 2, ',', '.'));
}
