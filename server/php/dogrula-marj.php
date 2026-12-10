<?php
declare(strict_types=1);


if (PHP_SAPI !== 'cli') { http_response_code(403); exit("Bu betik yalnızca komut satırından çalıştırılabilir.\n"); }
/*
 * covisca — Kâr Marjı Listesi doğrulaması (melontik product/profit-margins ile).
 * Kullanım: php dogrula-marj.php "<Bearer>" [userId=3]
 */

require_once __DIR__ . '/lib/crypto.php';
require_once __DIR__ . '/lib/db.php';
require_once __DIR__ . '/lib/products.php';
require_once __DIR__ . '/lib/cargo.php';

$token = 'Bearer ' . (string)($argv[1] ?? '');
$uid = (int)($argv[2] ?? 3);

$ch = curl_init('https://api.melontik.com/api/trendyol/product/profit-margins/');
curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['Authorization: ' . $token], CURLOPT_TIMEOUT => 240]);
$body = curl_exec($ch);
curl_close($ch);
$json = json_decode((string)$body, true);
$mel = $json['result'] ?? [];
if (!$mel) { fwrite(STDERR, "melontik veri yok\n"); exit(1); }

$M = [];
foreach ($mel as $card) {
    foreach ((array)($card['items'] ?? []) as $it) {
        $M[(string)$it['barcode']] = $it;
    }
}

$db = covisca_db();
$rates = cargo_rates_load($db, $uid, 'trendyol');
$get = $db->prepare('SELECT barcode, name, price, cost, cargo, desi, kdv, cost_vat, commission_rate, extra_expense, extra_expense_pct, delivery_type
    FROM products WHERE user_id = ? AND barcode = ?');

$checked = 0; $badProfit = 0; $badNkdv = 0; $badStopaj = 0; $sum = 0.0; $missing = 0;
$examples = [];
foreach ($M as $bc => $m) {
    $get->execute([$uid, $bc]);
    $p = $get->fetch(PDO::FETCH_ASSOC);
    if (!$p) { $missing++; continue; }
    if ($p['cost'] === null || (float)$p['cost'] <= 0) continue;
    $r = product_profit($p, 'trendyol', $rates);
    if ($r === null) continue;
    $checked++;
    $d = round($r['profit'] - (float)$m['profit'], 2);
    $dn = round((float)$r['netKdv'] - (float)$m['net_vat'], 2);
    $ds = round((float)$r['stopaj'] - (float)$m['withholding_tax'], 2);
    if (abs($d) >= 0.01) $badProfit++;
    if (abs($dn) >= 0.01) $badNkdv++;
    if (abs($ds) >= 0.01) $badStopaj++;
    $sum += $d;
    if (abs($d) >= 0.5 && count($examples) < 10) {
        $examples[] = [$bc, $d, $r['profit'], (float)$m['profit'], $r['cargo'], (float)$m['delivery_price'], $p['price'], (float)$m['list_price']];
    }
}
echo 'melontik varyant=' . count($M) . " | bizde yok=$missing | karşılaştırılan=$checked\n";
echo 'kâr farkı olan=' . $badProfit . ' | netKDV farklı=' . $badNkdv . ' | stopaj farklı=' . $badStopaj . "\n";
echo 'kâr farkı toplamı=' . number_format($sum, 2, ',', '.') . "\n";
foreach ($examples as $x) {
    echo '  ' . $x[0] . ' dKar=' . $x[1] . ' biz=' . $x[2] . ' mel=' . $x[3] . ' kargo=' . $x[4] . '/' . $x[5] . ' fiyat=' . $x[6] . '/' . $x[7] . "\n";
}
