<?php
declare(strict_types=1);


if (PHP_SAPI !== 'cli') { http_response_code(403); exit("Bu betik yalnızca komut satırından çalıştırılabilir.\n"); }
/*
 * covisca — melontik verilerini içe aktarır (tek seferlik / tekrar çalıştırılabilir).
 *
 * Kullanım:
 *   php server/php/import-melontik.php 3 [xlsx-yolu]
 *   php server/php/import-melontik.php ornek@covisca.com
 *
 * Kaynak: melontik → Ürün Ayarları → "Excel Dosyasını İndir" (maliyet + maliyet KDV + desi).
 * Kargo: melontik → Ayarlar → Kargo Ayarları → "Kargo Barem Fiyatları" (desi → ücret, KDV dahil).
 */

require __DIR__ . '/lib/crypto.php';
require __DIR__ . '/lib/db.php';
require __DIR__ . '/lib/cargo.php';
require __DIR__ . '/lib/import_settings.php';

$ref = $argv[1] ?? '3';
$xlsx = $argv[2] ?? (__DIR__ . '/../data/melontik-products.xlsx');

$db = covisca_db();
covisca_migrate($db);

// Kullanıcıyı çöz: e-posta ya da id.
if (preg_match('/^\d+$/', $ref)) {
    $st = $db->prepare('SELECT id, email FROM users WHERE id = ?');
    $st->execute([(int)$ref]);
} else {
    $st = $db->prepare('SELECT id, email FROM users WHERE email = ?');
    $st->execute([$ref]);
}
$user = $st->fetch(PDO::FETCH_ASSOC);
if (!$user) {
    fwrite(STDERR, "Kullanıcı bulunamadı: {$ref}\n");
    exit(1);
}
$uid = (int)$user['id'];
echo "Kullanıcı: {$uid} ({$user['email']})\n";

if (!is_file($xlsx)) {
    fwrite(STDERR, "Excel bulunamadı: {$xlsx}\n");
    exit(1);
}

$r = import_product_settings($db, $uid, $xlsx);
echo "ÜRÜN AYARLARI: güncellenen={$r['updated']} eksik_barkod={$r['missing']} atlanan={$r['skipped']}"
   . " maliyetli={$r['with_cost']} desili={$r['with_desi']}\n";

/*
 * Satıcının kişisel kargo anlaşması (melontik Kargo Ayarları ekranından birebir okundu).
 * 1-5=150 · 6=160 · 7-8=180 · 9=200 · 10-15=250 · 16=270 · 17=280 · 18=290 · 19=300
 * 20-23=260 · 24+=350 (₺, KDV dahil). Doğrulama: 6 desi sipariş → 160,00 ₺ (melontik sipariş detayı).
 */
const COVISCA_MELONTIK_BANDS = [
    ['from' => 1,  'to' => 5,   'fee' => 150.0],
    ['from' => 6,  'to' => 6,   'fee' => 160.0],
    ['from' => 7,  'to' => 8,   'fee' => 180.0],
    ['from' => 9,  'to' => 9,   'fee' => 200.0],
    ['from' => 10, 'to' => 15,  'fee' => 250.0],
    ['from' => 16, 'to' => 16,  'fee' => 270.0],
    ['from' => 17, 'to' => 17,  'fee' => 280.0],
    ['from' => 18, 'to' => 18,  'fee' => 290.0],
    ['from' => 19, 'to' => 19,  'fee' => 300.0],
    ['from' => 20, 'to' => 23,  'fee' => 260.0],
    ['from' => 24, 'to' => 500, 'fee' => 350.0],
];

$n = import_cargo_rate_bands($db, $uid, COVISCA_MELONTIK_BANDS);
echo "KARGO ANLAŞMASI: {$n} desi kademesi kaydedildi.\n";

$cnt = $db->prepare('SELECT COUNT(*) FROM products WHERE user_id = ? AND marketplace = ?');
$cnt->execute([$uid, 'trendyol']);
$cost = $db->prepare('SELECT COUNT(*) FROM products WHERE user_id = ? AND marketplace = ? AND cost IS NOT NULL');
$cost->execute([$uid, 'trendyol']);
$desi = $db->prepare('SELECT COUNT(*) FROM products WHERE user_id = ? AND marketplace = ? AND desi IS NOT NULL AND desi > 0');
$desi->execute([$uid, 'trendyol']);
echo 'DURUM: ürün=' . $cnt->fetchColumn() . ' maliyetli=' . $cost->fetchColumn() . ' desili=' . $desi->fetchColumn() . "\n";
