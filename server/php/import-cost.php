<?php
declare(strict_types=1);


if (PHP_SAPI !== 'cli') { http_response_code(403); exit("Bu betik yalnızca komut satırından çalıştırılabilir.\n"); }
/*
 * covisca — Maliyet CSV'sini içe aktar (toplu maliyet girme).
 * Kullanım: php import-cost.php <dosya.csv>
 * Şablon: barkod;urun;satis_fiyati;maliyet;kargo  (yalnız maliyet sütunu doldurulur)
 *          veya kısa: barkod;maliyet[;kargo]
 */

require __DIR__ . '/lib/crypto.php';
require __DIR__ . '/lib/db.php';
require __DIR__ . '/lib/auth.php';
require __DIR__ . '/lib/products.php';
require __DIR__ . '/lib/csv.php';

if ($argc < 2) {
    fwrite(STDERR, "Kullanım: php server/php/import-cost.php <dosya.csv>\n");
    exit(1);
}

$file = $argv[1];
$content = @file_get_contents($file);
if ($content === false) {
    fwrite(STDERR, "Dosya okunamadı: {$file}\n");
    exit(1);
}

$rows = csv_parse_costs($content);
$db = covisca_db();

$rowU = $db->query('SELECT user_id FROM integrations ORDER BY id LIMIT 1')->fetch();
if (!$rowU) {
    fwrite(STDERR, "Bağlı mağaza yok. Önce: php server/php/live-test.php <sellerId> <apiKey> <apiSecret>\n");
    exit(1);
}
$userId = (int)$rowU['user_id'];

$r = product_set_costs_bulk($db, $userId, 'trendyol', $rows);

echo json_encode(['parsed' => count($rows), 'ok' => $r['ok'], 'fail' => $r['fail']], JSON_UNESCAPED_UNICODE), "\n";
foreach ($r['errors'] as $e) {
    fwrite(STDOUT, "  HATA: {$e}\n");
}
