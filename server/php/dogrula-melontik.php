<?php
declare(strict_types=1);


if (PHP_SAPI !== 'cli') { http_response_code(403); exit("Bu betik yalnızca komut satırından çalıştırılabilir.\n"); }
/*
 * covisca — 30 günlük melontik karşılaştırması (sipariş bazında, kanıt aracı).
 * Kullanım: php dogrula-melontik.php <Bearer token> [userId=3] [baslangic=2026-11-10] [bitis=2026-12-09]
 *
 * Melontik order-profitability + campaign-profitability ile bizim veriyi kıyaslar.
 * Tarih aralığı İstanbul gün sınırlarına çevrilir (melontik: T21:00Z / T20:59Z).
 */

require_once __DIR__ . '/lib/crypto.php';
require_once __DIR__ . '/lib/db.php';
require_once __DIR__ . '/lib/order.php';
require_once __DIR__ . '/lib/campaigns.php';

$token = 'Bearer ' . (string)($argv[1] ?? '');
$uid = (int)($argv[2] ?? 3);
$fromD = (string)($argv[3] ?? '2026-11-10');
$toD = (string)($argv[4] ?? '2026-12-09');
if (strlen($token) < 30) {
    fwrite(STDERR, "Kullanım: php dogrula-melontik.php <Bearer token> [userId] [baslangic] [bitis]\n");
    exit(2);
}

function mel_get(string $url, string $token): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['Authorization: ' . $token, 'Accept: application/json'], CURLOPT_TIMEOUT => 180]);
    $b = curl_exec($ch);
    curl_close($ch);
    return json_decode((string)$b, true)['result'] ?? [];
}

// Melontik İstanbul gün sınırlarını UTC olarak kullanır: gün başı = önceki gün 21:00Z,
// gün sonu = bitiş günü 20:59Z. (Saat diliminden bağımsız, takvimle sabit hesap.)
$utc = new DateTimeZone('UTC');
$startDay = DateTimeImmutable::createFromFormat('Y-m-d', $fromD, $utc);
if ($startDay === false) { fwrite(STDERR, "geçersiz başlangıç tarihi\n"); exit(2); }
$startIso = $startDay->modify('-1 day')->format('Y-m-d') . 'T21:00:00.000Z';
$endIso = $toD . 'T20:59:00.000Z';
$from = $fromD . ' 00:00:00';
$to = date('Y-m-d', strtotime($toD . ' +1 day')) . ' 00:00:00';

echo "DÖNEM: $fromD → $toD\n";

/* --- Sipariş bazında --- */
$mel = mel_get('https://api.melontik.com/api/trendyol/report/order-profitability/?' . http_build_query([
    'start_date' => $startIso, 'end_date' => $endIso, 'page' => 1, 'page_size' => 1000, 'include_missing_cost' => 'true',
]), $token);

$M = [];
foreach ($mel as $r) {
    $n = (string)$r['order_number'];
    $M[$n] ??= ['sale' => 0.0, 'cost' => 0.0, 'profit' => 0.0, 'kargo' => 0.0, 'calc' => false];
    $M[$n]['sale'] += (float)$r['sale'];
    $M[$n]['cost'] += (float)$r['cost'];
    $M[$n]['profit'] += (float)$r['profit'];
    $M[$n]['kargo'] += (float)$r['delivery_price'];
    if (!empty($r['profit_calculated'])) $M[$n]['calc'] = true;
}

$db = covisca_db();
$st = $db->prepare("SELECT order_number, sale, cost, profit, cargo, cost_missing FROM orders
    WHERE user_id = ? AND marketplace = 'trendyol' AND order_date >= ? AND order_date < ?
    AND LOWER(status) NOT IN ('cancelled')");
$st->execute([$uid, $from, $to]);
$O = [];
foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $n = (string)$r['order_number'];
    $O[$n] ??= ['sale' => 0.0, 'cost' => 0.0, 'profit' => 0.0, 'kargo' => 0.0, 'cm' => 0];
    $O[$n]['sale'] += (float)$r['sale'];
    $O[$n]['cost'] += (float)$r['cost'];
    $O[$n]['profit'] += (float)$r['profit'];
    $O[$n]['kargo'] += (float)$r['cargo'];
    $O[$n]['cm'] = max($O[$n]['cm'], (int)$r['cost_missing']);
}

$common = array_intersect_key($M, $O);
$sum = ['sale' => 0.0, 'cost' => 0.0, 'profit' => 0.0, 'kargo' => 0.0];
$sumC = ['sale' => 0.0, 'cost' => 0.0, 'profit' => 0.0, 'kargo' => 0.0];
$nC = 0;
foreach ($common as $n => $m) {
    foreach ($sum as $k => $_) $sum[$k] += $O[$n][$k] - $m[$k];
    if ($m['calc'] && $O[$n]['cm'] === 0) {
        $nC++;
        foreach ($sumC as $k => $_) $sumC[$k] += $O[$n][$k] - $m[$k];
    }
}
echo 'sipariş: melontik=' . count($M) . ' biz=' . count($O)
    . ' | sadeceMel=' . count(array_diff_key($M, $O)) . ' sadeceBiz=' . count(array_diff_key($O, $M)) . "\n";
echo 'TÜM eşleşme (' . count($common) . '): ';
foreach ($sum as $k => $v) echo $k . '=' . number_format($v, 2, ',', '.') . ' ';
echo "\n";
echo "ikisinde de maliyet var ($nC): ";
foreach ($sumC as $k => $v) echo $k . '=' . number_format($v, 2, ',', '.') . ' ';
echo "\n";

/* --- Kampanya bazında --- */
$melC = mel_get('https://api.melontik.com/api/trendyol/report/campaign-profitability/?' . http_build_query([
    'start_date' => $startIso, 'end_date' => $endIso,
]), $token);
$our = [];
foreach (campaign_report($db, $uid, $from, $to)['rows'] as $r) $our[$r['name']] = $r;

$bad = 0; $exact = 0; $tot = 0.0; $orderBad = 0;
foreach ($melC as $m) {
    $n = (string)$m['campaign_name'];
    $o = $our[$n] ?? null;
    if (!$o) { echo "EKSİK KAMPANYA: $n\n"; continue; }
    $dk = round((float)$o['profit'] - (float)$m['total_profit'], 2);
    $ds = (int)$o['orders'] - (int)$m['order_count'];
    $tot += $dk;
    if ($ds !== 0) $orderBad++;
    if ($ds === 0 && abs($dk) < 0.01) $exact++; else $bad++;
}
echo 'kampanya: melontik=' . count($melC) . ' biz=' . count($our)
    . " | kuruşu kuruşuna aynı=$exact | sipariş farkı olan=$orderBad\n";
echo 'kampanya toplam kâr farkı=' . number_format($tot, 2, ',', '.') . "\n";
