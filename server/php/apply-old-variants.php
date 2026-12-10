<?php
declare(strict_types=1);


if (PHP_SAPI !== 'cli') { http_response_code(403); exit("Bu betik yalnızca komut satırından çalıştırılabilir.\n"); }
/*
 * covisca — eski koltuk örtüsü varyantlarını (katalogdan kaldırılmış ama siparişlerde var)
 * maliyetleriyle sisteme ekler: hepsi koltuk örtüsü = 335 ₺ (komisyon 21%, KDV 10%).
 */

require __DIR__ . '/lib/crypto.php';
require __DIR__ . '/lib/db.php';
require __DIR__ . '/lib/sync.php';
require __DIR__ . '/lib/products.php';

$db = covisca_db();
$row = $db->query('SELECT user_id FROM integrations ORDER BY id LIMIT 1')->fetch();
if (!$row) { fwrite(STDERR, "entegrasyon yok\n"); exit(1); }
$uid = (int)$row['user_id'];

$variants = [
    ['barcode' => 'ekrucanparlak', 'name' => 'Şönil Koltuk Örtüsü Premium Ekru Beyaz Çekyat Örtüsü'],
    ['barcode' => 'kanepecan',     'name' => 'Şönil Koltuk Örtüsü Premium Çekyat Örtüsü'],
    ['barcode' => 'grikanepecan',  'name' => 'Şönil Koltuk Örtüsü Premium Gri Çekyat Örtüsü'],
];

foreach ($variants as $v) {
    sync_upsert_catalog($db, $uid, 'trendyol', [[
        'barcode' => $v['barcode'],
        'name' => $v['name'],
        'category' => 'Koltuk Örtüsü',
        'price' => null,
        'vat_rate' => 10,
        'commission_rate' => 21,
    ]]);
    $r = product_set_cost($db, $uid, 'trendyol', $v['barcode'], 335.0, null);
    echo $v['barcode'] . ' → 335 ₺ : ' . ($r['ok'] ? 'ok' : 'HATA ' . ($r['error'] ?? '')) . "\n";
}
