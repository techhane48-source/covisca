<?php
declare(strict_types=1);


if (PHP_SAPI !== 'cli') { http_response_code(403); exit("Bu betik yalnızca komut satırından çalıştırılabilir.\n"); }
/*
 * covisca — melontik ile dönem karşılaştırması (sipariş bazında).
 * Kullanım:
 *   php compare-melontik.php <userId> "<Bearer ...>" [baslangic=Y-m-d] [bitis=Y-m-d]
 *
 * Melontik rapor API'si (order-profitability) sipariş başına satış/maliyet/komisyon/kargo/
 * hizmet/net KDV/stopaj/kâr verir. Bizim orders tablosuyla sipariş numarası bazında kıyaslar.
 * Not: melontik maliyeti eksik siparişlerde profit_calculated=false döner; "maliyeti olan"
 * alt kümede kıyaslamak elmayla elmadır.
 */

require __DIR__ . '/lib/crypto.php';
require __DIR__ . '/lib/db.php';
require __DIR__ . '/lib/engine.php';

$uid = (int)($argv[1] ?? 0);
$token = (string)($argv[2] ?? '');
$fromD = $argv[3] ?? '2026-11-30';
$toD = $argv[4] ?? '2026-12-07';
if ($uid <= 0 || $token === '') {
    fwrite(STDERR, "Kullanım: php compare-melontik.php <userId> \"<Bearer ...>\" [Y-m-d] [Y-m-d]\n");
    exit(2);
}
if (stripos($token, 'Bearer ') !== 0) $token = 'Bearer ' . $token;

$db = covisca_db();
$from = $fromD . ' 00:00:00';
$to = date('Y-m-d', strtotime($toD . ' +1 day')) . ' 00:00:00';

// Melontik: ISO UTC aralık (İstanbul -3). API en fazla 31 gün.
$startIso = gmdate('Y-m-d\TH:i:s', strtotime($fromD . ' 00:00:00')) . '.000Z';
$endIso = gmdate('Y-m-d\TH:i:s', strtotime($toD . ' 23:59:59')) . '.000Z';

$url = 'https://api.melontik.com/api/trendyol/report/order-profitability/?' . http_build_query([
    'start_date' => $startIso, 'end_date' => $endIso, 'page' => 1, 'page_size' => 1000, 'include_missing_cost' => 'true',
]);
$ch = curl_init($url);
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER => ['Authorization: ' . $token, 'Accept: application/json'],
    CURLOPT_TIMEOUT => 90,
]);
$body = curl_exec($ch);
$code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
curl_close($ch);
if ($body === false || $code !== 200) {
    fwrite(STDERR, "Melontik API hatası: HTTP {$code} | " . substr((string)$body, 0, 300) . "\n");
    exit(1);
}
$mel = json_decode((string)$body, true)['result'] ?? [];

// Bizim siparişler (sipariş numarası bazında topla)
$st = $db->prepare(
    "SELECT order_number, sale, cost, commission, cargo, service_fee, net_kdv, stopaj, profit
     FROM orders WHERE user_id = ? AND marketplace = 'trendyol'
       AND order_date >= ? AND order_date < ?
       AND LOWER(status) NOT IN ('cancelled','returned','unsupplied')"
);
$st->execute([$uid, $from, $to]);
$our = [];
$srcMap = ['sale'=>'sale','cost'=>'cost','kom'=>'commission','kargo'=>'cargo','hizmet'=>'service_fee','nkdv'=>'net_kdv','stopaj'=>'stopaj','profit'=>'profit'];
foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $k = (string)$r['order_number'];
    if (!isset($our[$k])) $our[$k] = ['sale'=>0,'cost'=>0,'kom'=>0,'kargo'=>0,'hizmet'=>0,'nkdv'=>0,'stopaj'=>0,'profit'=>0];
    foreach ($srcMap as $f => $src) {
        $our[$k][$f] += (float)$r[$src];
    }
}

$both = [];
$melOnly = [];
$ourOnly = [];
foreach ($mel as $m) {
    $n = (string)$m['order_number'];
    if (!isset($our[$n])) { $melOnly[] = $m; continue; }
    if ($m['profit_calculated'] === true && $our[$n]['cost'] < $our[$n]['sale'] - 0.01) $both[] = [$m, $our[$n]];
}
$melNums = [];
foreach ($mel as $m) $melNums[(string)$m['order_number']] = true;
foreach ($our as $n => $a) {
    if (!isset($melNums[(string)$n])) $ourOnly[] = [(string)$n, $a];
}

$sum = static function (array $arr, callable $f): float {
    $t = 0.0; foreach ($arr as $x) $t += $f($x); return round($t, 2);
};
$agg = [
    'n' => count($both),
    'dSale' => $sum($both, fn($x) => $x[1]['sale'] - (float)$x[0]['sale']),
    'dCost' => $sum($both, fn($x) => $x[1]['cost'] - (float)$x[0]['cost']),
    'dKom' => $sum($both, fn($x) => $x[1]['kom'] - (float)$x[0]['commission_amount']),
    'dKargo' => $sum($both, fn($x) => $x[1]['kargo'] - (float)$x[0]['delivery_price']),
    'dHizmet' => $sum($both, fn($x) => $x[1]['hizmet'] - (float)$x[0]['platform_cost']),
    'dNkdv' => $sum($both, fn($x) => $x[1]['nkdv'] - (float)$x[0]['net_vat']),
    'dStopaj' => $sum($both, fn($x) => $x[1]['stopaj'] - (float)$x[0]['withholding_tax']),
    'dProfit' => $sum($both, fn($x) => $x[1]['profit'] - (float)$x[0]['profit']),
];

echo "DÖNEM: {$fromD} → {$toD} | melontik sipariş=" . count($mel) . " | bizim sipariş(benzersiz)=" . count($our) . "\n";
echo "Elmayla elma (ikisinde de maliyet var): n={$agg['n']}\n";
foreach (['dSale'=>'Satış','dCost'=>'Maliyet','dKom'=>'Komisyon','dKargo'=>'Kargo','dHizmet'=>'Hizmet','dNkdv'=>'NetKDV','dStopaj'=>'Stopaj','dProfit'=>'KÂR'] as $k => $label) {
    printf("  %-9s fark: %s\n", $label, calc_format((float)$agg[$k]));
}
printf("Sadece melontik: %d | sadece biz: %d\n", count($melOnly), count($ourOnly));

$diffs = [];
foreach ($both as [$m, $a]) {
    $d = round($a['profit'] - (float)$m['profit'], 2);
    if (abs($d) >= 0.2) $diffs[] = ['num'=>$m['order_number'],'d'=>$d,'ourKom'=>$a['kom'],'melKom'=>$m['commission_amount'],'pending'=>$m['commission_pending_processing']];
}
usort($diffs, fn($x, $y) => abs($y['d']) <=> abs($x['d']));
if ($diffs) {
    echo "Kâr farkı ≥0,20 olan siparişler:\n";
    foreach (array_slice($diffs, 0, 15) as $d) {
        printf("  %s fark=%s | komisyon biz=%s mel=%s | bekliyor=%s\n",
            $d['num'], calc_format($d['d']), calc_format((float)$d['ourKom']), calc_format((float)$d['melKom']),
            $d['pending'] ? 'evet' : 'hayır');
    }
}
