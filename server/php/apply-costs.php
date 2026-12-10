<?php
declare(strict_types=1);


if (PHP_SAPI !== 'cli') { http_response_code(403); exit("Bu betik yalnızca komut satırından çalıştırılabilir.\n"); }
/*
 * covisca — kullanıcının verdiği maliyetleri uygular (tek seferlik).
 *   Koltuk Örtüsü → 335  |  Yastık Alezi → 45 × paket adedi  |  Lastikli çarşaf → 25
 *   (takım/set/nevresim/yastıklı çarşaflar ve diğer kategoriler → atlanır)
 * Ne atadığını şeffaf biçimde loglar; maliyet geçmişine de yazar.
 */

require __DIR__ . '/lib/crypto.php';
require __DIR__ . '/lib/db.php';
require __DIR__ . '/lib/auth.php';
require __DIR__ . '/lib/products.php';

function suggest_cost(array $p): ?float {
    $cat = mb_strtolower((string)($p['category'] ?? ''));
    $name = mb_strtolower((string)($p['name'] ?? ''));

    if ($cat === 'koltuk örtüsü') return 335.0;

    if ($cat === 'yastık alezi') {
        $n = 1;
        if (preg_match('/(\d+)\s*adet/u', $name, $m)) $n = (int)$m[1];
        return 45.0 * $n;
    }

    if (($cat === 'çift kişilik çarşaf takımı' || $cat === 'tek kişilik çarşaf takımı')
        && mb_strpos($name, 'çarşaf') !== false) {
        foreach (['takım', 'takim', 'set', 'nevresim', 'yastık', 'yastik', 'kılıf', 'kilif', 'çeyiz', 'ceyiz'] as $w) {
            if (mb_strpos($name, $w) !== false) return null;
        }
        return 25.0;
    }

    return null;
}

$db = covisca_db();
$row = $db->query('SELECT user_id FROM integrations ORDER BY id LIMIT 1')->fetch();
if (!$row) { fwrite(STDERR, "entegrasyon yok\n"); exit(1); }
$uid = (int)$row['user_id'];

$all = $db->query("SELECT barcode, name, category FROM products WHERE user_id = {$uid} AND marketplace = 'trendyol'")->fetchAll(PDO::FETCH_ASSOC);

$rows = [];
$log = [];
$groups = ['koltuk' => 0, 'alezi' => 0, 'carsaf' => 0];
foreach ($all as $p) {
    $c = suggest_cost($p);
    if ($c === null) continue;
    $rows[] = ['barcode' => (string)$p['barcode'], 'cost' => $c, 'cargo' => null];
    $cat = mb_strtolower((string)$p['category']);
    if ($cat === 'koltuk örtüsü') $groups['koltuk']++;
    elseif ($cat === 'yastık alezi') $groups['alezi']++;
    else $groups['carsaf']++;
    $log[] = str_pad((string)$p['barcode'], 24) . ' => ' . number_format($c, 2, '.', '') . ' ₺  | ' . mb_substr((string)$p['name'], 0, 45);
}

$r = product_set_costs_bulk($db, $uid, 'trendyol', $rows);

echo "=== UYGULANAN MALİYETLER ===\n";
printf("Koltuk Örtüsü: %d · Yastık Alezi: %d · Lastikli Çarşaf: %d · Toplam: %d ürün\n",
    $groups['koltuk'], $groups['alezi'], $groups['carsaf'], count($rows));
echo "(ok: {$r['ok']}, fail: {$r['fail']})\n\n";
foreach ($log as $line) {
    echo "  {$line}\n";
}
if ($r['fail'] > 0) {
    foreach ($r['errors'] as $e) fwrite(STDOUT, "  HATA: {$e}\n");
}
