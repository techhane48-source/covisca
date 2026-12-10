<?php
declare(strict_types=1);


if (PHP_SAPI !== 'cli') { http_response_code(403); exit("Bu betik yalnızca komut satırından çalıştırılabilir.\n"); }
/*
 * covisca — ürün maliyeti girme (CLI, tasarımsız).
 * Kullanım: php cost.php <barcode> <maliyet> [kargo]
 * (bağlı ilk mağaza kullanılır; maliyet geçmişine de kaydedilir)
 */

require __DIR__ . '/lib/crypto.php';
require __DIR__ . '/lib/db.php';
require __DIR__ . '/lib/auth.php';
require __DIR__ . '/lib/products.php';

if ($argc < 3) {
    fwrite(STDERR, "Kullanım: php server/php/cost.php <barcode> <maliyet> [kargo]\n");
    exit(1);
}

$db = covisca_db();

$row = $db->query('SELECT user_id FROM integrations ORDER BY id LIMIT 1')->fetch();
if (!$row) {
    fwrite(STDERR, "Bağlı mağaza yok. Önce: php server/php/live-test.php <sellerId> <apiKey> <apiSecret>\n");
    exit(1);
}
$userId = (int)$row['user_id'];

$barcode = trim($argv[1]);
$cost = (float)$argv[2];
$cargo = isset($argv[3]) && $argv[3] !== '' ? (float)$argv[3] : null;

$r = product_set_cost($db, $userId, 'trendyol', $barcode, $cost, $cargo);
echo json_encode($r, JSON_UNESCAPED_UNICODE), "\n";
