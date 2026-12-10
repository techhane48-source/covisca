<?php
declare(strict_types=1);


if (PHP_SAPI !== 'cli') { http_response_code(403); exit("Bu betik yalnızca komut satırından çalıştırılabilir.\n"); }
/*
 * covisca — Maliyet şablonunu dışa aktar (CSV, Excel uyumlu UTF-8 BOM'lu).
 * Kullanım: php export-cost-template.php > maliyet_sablonu.csv
 * Sonra Excel'de yalnızca "maliyet" (ve istersen "kargo") sütununu doldurup kaydet,
 * ardından: php import-cost.php maliyet_sablonu.csv
 */

require __DIR__ . '/lib/crypto.php';
require __DIR__ . '/lib/db.php';
require __DIR__ . '/lib/csv.php';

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

fwrite(STDOUT, "\xEF\xBB\xBF"); // Excel'de Türkçe karakterler için BOM
fwrite(STDOUT, "barkod;urun;satis_fiyati;maliyet;kargo\n");

$st = $db->prepare("SELECT barcode, name, price, cost, cargo FROM products WHERE user_id = ? AND marketplace = 'trendyol' ORDER BY name");
$st->execute([$userId]);
foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $p) {
    fwrite(STDOUT, csv_force_text((string)$p['barcode']) . ';'
        . csv_escape((string)$p['name']) . ';'
        . csv_num_cell($p['price']) . ';'
        . csv_num_cell($p['cost']) . ';'
        . csv_num_cell($p['cargo']) . "\n");
}
