<?php
declare(strict_types=1);


if (PHP_SAPI !== 'cli') { http_response_code(403); exit("Bu betik yalnızca komut satırından çalıştırılabilir.\n"); }
/*
 * covisca — Özet + kâr listesi (CLI, tasarımsız).
 * Kullanım: php report.php [userId]   (userId verilmezse bağlı ilk mağaza kullanılır)
 */

require __DIR__ . '/lib/crypto.php';
require __DIR__ . '/lib/db.php';
require __DIR__ . '/lib/auth.php';
require __DIR__ . '/lib/products.php';

$db = covisca_db();

$userId = isset($argv[1]) && $argv[1] !== '' ? (int)$argv[1] : 0;
if ($userId <= 0) {
    $row = $db->query('SELECT user_id FROM integrations ORDER BY id LIMIT 1')->fetch();
    if (!$row) {
        fwrite(STDERR, "Bağlı mağaza yok. Önce: php server/php/live-test.php <sellerId> <apiKey> <apiSecret>\n");
        exit(1);
    }
    $userId = (int)$row['user_id'];
}

$s = dashboard_summary($db, $userId, 'trendyol');

echo "=== ÖZET (Trendyol) ===\n";
printf("  Ürün: %d | Maliyet girilen: %d | Maliyet girilmeyen: %d\n",
    $s['product_count'], $s['costed_count'], $s['missing_cost']);
printf("  Ürün bazında (her üründen 1 adet satılsa): kâr %s ₺ | satış %s ₺ | ort. marj %%%s\n",
    calc_format($s['total_profit']), calc_format($s['total_sale']), calc_format($s['avg_margin']));

echo "\n=== KÂR LİSTESİ (maliyet girilenler) ===\n";
$shown = 0;
foreach (products_with_profit($db, $userId, 'trendyol') as $p) {
    if ($p['profit'] === null) continue;
    printf("  %-28s | satış %10s ₺ | maliyet %10s ₺ | kom. %s%% | kâr %10s ₺ (%%%s)\n",
        $p['barcode'], calc_format((float)$p['price']), calc_format((float)$p['cost']),
        $p['commission_rate'], calc_format($p['profit']), calc_format($p['margin']));
    $shown++;
}
if ($shown === 0) {
    echo "  (henüz maliyet girilen ürün yok — 'php server/php/cost.php <barkod> <maliyet>' ile gir)\n";
}
echo "\nMaliyet girilmeyen ürün: {$s['missing_cost']} adet\n";
