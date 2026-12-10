<?php
declare(strict_types=1);


if (PHP_SAPI !== 'cli') { http_response_code(403); exit("Bu betik yalnızca komut satırından çalıştırılabilir.\n"); }
/*
 * covisca — Canlı Trendyol senkron testi (yerel).
 * Kullanım: php live-test.php <sellerId> <apiKey> <apiSecret>
 * Kendi Trendyol satıcı panelin → Hesap Bilgileri → Entegrasyon Bilgileri değerleriyle çalıştırılır.
 * Ürün+sipariş çeker, net kârı hesaplar, örnek kayıtları basar. Okuma amaçlıdır; fiyat/iade değiştirmez.
 */

require __DIR__ . '/lib/crypto.php';
require __DIR__ . '/lib/db.php';
require __DIR__ . '/lib/auth.php';
require __DIR__ . '/lib/integration.php';
require __DIR__ . '/lib/engine.php';
require __DIR__ . '/lib/order.php';
require __DIR__ . '/lib/trendyol.php';
require __DIR__ . '/lib/hb.php';
require __DIR__ . '/lib/sync.php';
require __DIR__ . '/lib/map.php';
require __DIR__ . '/lib/sync_run.php';

if ($argc < 4) {
    fwrite(STDERR, "Kullanım: php live-test.php <sellerId> <apiKey> <apiSecret>\n");
    exit(1);
}

$sellerId = trim($argv[1]);
$apiKey = trim($argv[2]);
$apiSecret = trim($argv[3]);

$db = covisca_db();

// test kullanıcısını bul ya da oluştur (mağaza başına ayrı kullanıcı: veriler karışmasın)
$email = 'live-test-' . preg_replace('/[^0-9A-Za-z_-]/', '', $sellerId) . '@covisca.com';
$st = $db->prepare('SELECT id FROM users WHERE email = ?');
$st->execute([$email]);
$u = $st->fetch();
if ($u) {
    $uid = (int)$u['id'];
} else {
    auth_register($db, $email, 'test-parola-123');
    $uid = (int)$db->lastInsertId();
}

// entegrasyonu şifreli kaydet
$s = integration_save($db, $uid, 'trendyol', $sellerId, $apiKey, $apiSecret);
if (!$s['ok']) {
    echo json_encode($s, JSON_UNESCAPED_UNICODE), "\n";
    exit(1);
}

echo "Senkron başlıyor (sellerId: {$sellerId})...\n";
$r = sync_trendyol($db, $uid, ['seller_id' => $sellerId, 'api_key' => $apiKey, 'api_secret' => $apiSecret], (int)$s['id']);

echo "SONUÇ: ", json_encode($r, JSON_UNESCAPED_UNICODE), "\n";

if ($r['ok']) {
    echo "\n--- ÜRÜN ÖRNEĞİ (son 5) ---\n";
    foreach ($db->query("SELECT barcode, name, category, price, kdv, commission_rate FROM products WHERE user_id = {$uid} ORDER BY id DESC LIMIT 5")->fetchAll(PDO::FETCH_ASSOC) as $p) {
        printf("  %s | %s (%s) | %s ₺ | KDV %s%% | komisyon %s%%\n",
            $p['barcode'], $p['name'], $p['category'], calc_format((float)$p['price']),
            $p['kdv'] ?? '-', $p['commission_rate'] ?? '-');
    }
    echo "\n--- AKTİF SİPARİŞ ÖRNEĞİ (son 5) ---\n";
    $orders = $db->query("SELECT order_number, status, sale, cost, commission, profit, net_kdv FROM orders WHERE user_id = {$uid} AND status NOT IN ('Cancelled','Returned','UnDelivered','UnSupplied') ORDER BY id DESC LIMIT 5")->fetchAll(PDO::FETCH_ASSOC);
    if (!$orders) {
        echo "  (son 30 günde aktif sipariş yok — iptal/iade edilenler kâra sayılmaz)\n";
    }
    foreach ($orders as $o) {
        printf("  %s | %s | satış %s ₺ | maliyet %s ₺ | komisyon %s ₺ | kâr %s ₺\n",
            $o['order_number'], $o['status'], calc_format((float)$o['sale']), calc_format((float)$o['cost']),
            calc_format((float)$o['commission']), calc_format((float)$o['profit']));
    }
}
