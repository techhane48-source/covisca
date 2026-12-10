<?php
declare(strict_types=1);


if (PHP_SAPI !== 'cli') { http_response_code(403); exit("Bu betik yalnızca komut satırından çalıştırılabilir.\n"); }
/*
 * covisca — geçmiş sipariş maliyetlerini melontik'ten backfill eder (tek seferlik migrasyon).
 *
 * Kullanım:
 *   php backfill-costs.php <userId> "<Bearer ...>" [gun=120]
 *
 * Melontik rapor API'si her sipariş satırının O GÜNKÜ maliyetini verir. Bunu cost_history'ye
 * sipariş tarihiyle yazarız; resolve_order_lines artık sipariş tarihinde geçerli maliyeti seçer.
 * item.cost = satır toplamı (adet × birim) → birim = cost / adet.
 */

require __DIR__ . '/lib/crypto.php';
require __DIR__ . '/lib/db.php';
require __DIR__ . '/lib/products.php';

$uid = (int)($argv[1] ?? 0);
$token = (string)($argv[2] ?? '');
$days = (int)($argv[3] ?? 120);
if ($uid <= 0 || $token === '') {
    fwrite(STDERR, "Kullanım: php backfill-costs.php <userId> \"<Bearer ...>\" [gun]\n");
    exit(2);
}
if (stripos($token, 'Bearer ') !== 0) {
    $token = 'Bearer ' . $token;
}

$db = covisca_db();
covisca_migrate($db);

$startIso = gmdate('Y-m-d\TH:i:s', time() - $days * 86400) . '.000Z';
$endIso = gmdate('Y-m-d\TH:i:s', time()) . '.000Z';

$inserted = 0;
$skipped = 0;
$orders = 0;
$items = 0;
$base = 'https://api.melontik.com/api/trendyol/report/order-profitability/';

// API tek istekte en fazla 31 gün kabul ediyor → 30 günlük pencereler.
// NOT: API `page` parametresini yok sayıyor; bir pencerenin TAMAMINI tek yanıtta veriyor.
for ($offset = 0; $offset < $days; $offset += 30) {
    $winStart = gmdate('Y-m-d\TH:i:s', time() - min($days, $offset + 30) * 86400) . '.000Z';
    $winEnd = gmdate('Y-m-d\TH:i:s', time() - $offset * 86400) . '.000Z';

    $url = $base . '?' . http_build_query([
        'start_date' => $winStart,
        'end_date' => $winEnd,
        'page' => 1,
        'page_size' => 1000,
        'include_missing_cost' => 'true',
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
        fwrite(STDERR, "API hatası: HTTP {$code} | " . substr((string)$body, 0, 300) . "\n");
        exit(1);
    }
    $json = json_decode($body, true);
    $arr = $json['result'] ?? [];
    if (!is_array($arr) || !$arr) continue;

    $own = !$db->inTransaction();
    if ($own) $db->beginTransaction();
    foreach ($arr as $o) {
        $orders++;
        $iso = (string)($o['order_date'] ?? '');
        if ($iso === '') continue;
        $ts = strtotime($iso);
        if ($ts === false) continue;
        // Melontik API order_date UTC; bizim order_date İstanbul yerel (UTC+3).
        $local = gmdate('Y-m-d H:i:s', $ts + 3 * 3600);
        foreach (($o['items'] ?? []) as $it) {
            $items++;
            $barcode = (string)($it['barcode'] ?? '');
            $qty = max(1, (int)($it['quantity'] ?? 1));
            $lineCost = (float)($it['cost'] ?? 0);
            if ($barcode === '' || $lineCost <= 0) { $skipped++; continue; }
            $unit = round($lineCost / $qty, 2);
            if (cost_history_record($db, $uid, 'trendyol', $barcode, $unit, $local)) {
                $inserted++;
            } else {
                $skipped++;
            }
        }
    }
    if ($own) $db->commit();
}

// Güncel ürün maliyetlerini "şimdi" damgasıyla geçmişe ekle (yeni siparişler bunu kullanır).
$cur = $db->prepare("SELECT barcode, cost FROM products WHERE user_id = ? AND marketplace = 'trendyol' AND cost IS NOT NULL");
$cur->execute([$uid]);
$nowIns = 0;
$own = !$db->inTransaction();
if ($own) $db->beginTransaction();
foreach ($cur->fetchAll(PDO::FETCH_ASSOC) as $p) {
    if (cost_history_record($db, $uid, 'trendyol', (string)$p['barcode'], (float)$p['cost'])) $nowIns++;
}
if ($own) $db->commit();

echo "Backfill tamam: sipariş={$orders} satır={$items} eklenen_geçmiş={$inserted} atlanan={$skipped} güncel_snapshot={$nowIns}\n";
