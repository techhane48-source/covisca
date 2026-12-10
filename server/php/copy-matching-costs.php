<?php
declare(strict_types=1);


if (PHP_SAPI !== 'cli') { http_response_code(403); exit("Bu betik yalnızca komut satırından çalıştırılabilir.\n"); }
/*
 * covisca — mağazalar arası maliyet eşleştirme.
 * Aynı ürün adı + aynı beden (Boyut/Ebat) olan ve diğer mağazada TEK bir maliyeti olan ürünlerin
 * maliyetini (ve varsa KDV/desi bilgisini) hedef mağazaya kopyalar.
 *
 * Kullanım:
 *   php copy-matching-costs.php <kaynakUid> <hedefUid>           → yalnız rapor (yazmaz)
 *   php copy-matching-costs.php <kaynakUid> <hedefUid> --apply   → kopyalar + yeniden hesaplar
 */

require __DIR__ . '/lib/crypto.php';
require __DIR__ . '/lib/db.php';
require __DIR__ . '/lib/engine.php';
require __DIR__ . '/lib/order.php';
require __DIR__ . '/lib/settings.php';
require __DIR__ . '/lib/products.php';
require __DIR__ . '/lib/recalc.php';

$src = (int)($argv[1] ?? 0);
$dst = (int)($argv[2] ?? 0);
$apply = in_array('--apply', $argv, true);
if ($src <= 0 || $dst <= 0) {
    fwrite(STDERR, "Kullanım: php copy-matching-costs.php <kaynakUid> <hedefUid> [--apply]\n");
    exit(1);
}

$db = covisca_db();

$sql = "SELECT p4.barcode yeni, p3.cost, p3.cost_vat, p3.desi, COUNT(DISTINCT p3.cost) adet
        FROM products p4
        JOIN products p3 ON p3.user_id = :src AND p3.marketplace = p4.marketplace
                        AND p3.name = p4.name AND p3.size = p4.size AND p3.cost > 0
        WHERE p4.user_id = :dst AND (p4.cost IS NULL OR p4.cost <= 0)
        GROUP BY p4.barcode";
$st = $db->prepare($sql);
$st->execute([':src' => $src, ':dst' => $dst]);
$rows = $st->fetchAll(PDO::FETCH_ASSOC);

$matches = [];
$ambiguous = 0;
foreach ($rows as $r) {
    if ((int)$r['adet'] > 1) { $ambiguous++; continue; }
    $matches[(string)$r['yeni']] = $r;
}

echo "eşleşen ürün: " . count($matches) . " · belirsiz (birden fazla maliyet): {$ambiguous}\n";
if (!$matches) exit(0);

if (!$apply) {
    foreach (array_slice($matches, 0, 10) as $bc => $r) {
        echo "  {$bc} → maliyet " . calc_format((float)$r['cost']) . (is_numeric($r['desi']) ? ' · desi ' . $r['desi'] : '') . "\n";
    }
    echo "Yazmak için --apply ekleyin.\n";
    exit(0);
}

$upd = $db->prepare("UPDATE products SET cost = ?, cost_vat = COALESCE(?, cost_vat),
                     desi = CASE WHEN ? > 0 THEN ? ELSE desi END,
                     updated_at = datetime('now') WHERE user_id = ? AND marketplace = ? AND barcode = ?");
$historyAt = '2026-01-01 00:00:00';
$n = 0;
$db->beginTransaction();
try {
    foreach ($matches as $bc => $r) {
        $cost = (float)$r['cost'];
        $cvat = is_numeric($r['cost_vat']) ? (float)$r['cost_vat'] : null;
        $desi = is_numeric($r['desi']) ? (float)$r['desi'] : 0.0;
        $upd->execute([$cost, $cvat, $desi, $desi, $dst, 'trendyol', $bc]);
        cost_history_record($db, $dst, 'trendyol', $bc, $cost, $historyAt);
        $n++;
    }
    $db->commit();
} catch (Throwable $e) {
    $db->rollBack();
    throw $e;
}
echo "kopyalandı: {$n} ürün (maliyet geçmişi {$historyAt} tarihiyle)\n";

$rec = orders_recalculate($db, $dst, 'trendyol');
echo "yeniden hesaplanan sipariş: {$rec}\n";

$r = $db->query("SELECT COUNT(*) c, SUM(cost_missing) miss, ROUND(SUM(sale),2) sale, ROUND(SUM(cost),2) cost, ROUND(SUM(profit),2) kar
                 FROM orders WHERE user_id={$dst} AND LOWER(status) NOT IN ('cancelled','returned','unsupplied')")->fetch(PDO::FETCH_ASSOC);
echo "hedef mağaza: " . json_encode($r) . "\n";
