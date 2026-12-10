<?php
declare(strict_types=1);


if (PHP_SAPI !== 'cli') { http_response_code(403); exit("Bu betik yalnızca komut satırından çalıştırılabilir.\n"); }
/*
 * covisca — eksik kalan ürünlerin maliyetlerini uygular (tek seferlik).
 * Kullanıcının verdiği değerler:
 *   Fotoğraf çerçeve      → 10   ₺
 *   Klimalı yastık        → 200  ₺
 *   Yatak alezi (her ölçü) → 445 ₺
 *   Pamuk saten nevresim (tüm renkler/set) → 100 ₺/tanesi
 */

require __DIR__ . '/lib/crypto.php';
require __DIR__ . '/lib/db.php';
require __DIR__ . '/lib/auth.php';
require __DIR__ . '/lib/products.php';

$COSTS = [
    '15x21beyazcan'            => 10.0,    // Fotoğraf çerçeve
    'klimalıcan'              => 200.0,   // Klimalı silikon yastık
    '160x200ormealez'          => 445.0,   // Yatak alezi 160x200
    '100x200ormealez'          => 445.0,   // Yatak alezi 100x200
    '1cmyollugriset'           => 100.0,   // Nevresim gri set
    '1cmyollubeyazciftkisilik' => 100.0,   // Nevresim beyaz çift kişilik
    '1cmyollubej'              => 100.0,   // Nevresim bej
];

$db = covisca_db();
$row = $db->query('SELECT user_id FROM integrations ORDER BY id LIMIT 1')->fetch();
if (!$row) { fwrite(STDERR, "entegrasyon yok\n"); exit(1); }
$uid = (int)$row['user_id'];

$ok = 0; $fail = 0;
echo "=== UYGULANAN MALİYETLER ===\n";
foreach ($COSTS as $barcode => $cost) {
    $st = $db->prepare("SELECT name FROM products WHERE user_id = ? AND marketplace = 'trendyol' AND barcode = ?");
    $st->execute([$uid, $barcode]);
    $name = $st->fetchColumn();
    $r = product_set_cost($db, $uid, 'trendyol', $barcode, $cost, null);
    if ($r['ok']) {
        $ok++;
        printf("  %-28s => %s ₺  | %s\n", $barcode, number_format($cost, 2, ',', '.'), mb_substr((string)$name, 0, 40));
    } else {
        $fail++;
        printf("  %-28s => HATA: %s\n", $barcode, $r['error'] ?? '?');
    }
}
printf("\nToplam: %d ok, %d fail\n", $ok, $fail);
