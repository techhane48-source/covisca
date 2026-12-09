<?php
declare(strict_types=1);

/*
 * covisca — melontik Ürün Ayarları Excel içe aktarma testi.
 * Gerçek .xlsx üretilip (xlsx_write) okunur; maliyet/KDV/desi/stok/teslimat/ekstra maliyet aktarımı
 * ve "boş hücre mevcut değeri silmez" kuralı doğrulanır.
 */

require __DIR__ . '/../lib/crypto.php';
require __DIR__ . '/../lib/db.php';
require __DIR__ . '/../lib/auth.php';
require __DIR__ . '/../lib/products.php';
require __DIR__ . '/../lib/xlsx_write.php';
require __DIR__ . '/../lib/import_settings.php';

$passed = 0;
$failed = 0;
function check(string $label, string $actual, string $expected): void {
    global $passed, $failed;
    if ($actual === $expected) { $passed++; }
    else { $failed++; fwrite(STDERR, "  ✗ {$label}: beklenen \"{$expected}\", alınan \"{$actual}\"\n"); }
}

$mem = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
covisca_migrate($mem);
$reg = auth_register($mem, 'urunler@covisca.com', '12345678');
$uid = (int)$reg['id'];

foreach ([
    ['BC1', 100.0, 10.0, 2.0],
    ['BC2', 250.0, 20.0, 1.0],
    ['BC3', null, 10.0, 0.0],
] as [$bc, $cost, $vat, $desi]) {
    $st = $mem->prepare('INSERT INTO products (user_id, marketplace, barcode, name, cost, cost_vat, desi, kdv, updated_at)
                         VALUES (?,?,?,?,?,?,?,?,datetime(\'now\'))');
    $st->execute([$uid, 'trendyol', $bc, 'Ürün ' . $bc, $cost, $vat, $desi, 20]);
}

// Melontik çıktısındaki başlık (17 sütun) + 4 veri satırı
$header = ['Barkod', 'Model Kodu', 'Stok kodu', 'Kategori İsmi', 'Ürün Adı', 'Trendyol  Satış Fiyatı',
    'Stok', 'Ürün Maliyeti ( KDV Dahil)', 'Maliyet KDV Oranı', 'Para Birimi', 'Ürün Desisi',
    'Teslimat Tipi', 'Ekstra Maliyet (%)', 'Ekstra Maliyet (TL)', 'Renk', 'Beden', 'Marka'];
$data = [
    ['BC1', 'MOD1', '', 'Kategori', 'Ürün 1', 500, 12, 130, 10, 'TRY', 3, 'Standart', 0, 5, 'Bej', '100 x 200', 'Marka'],
    ['BC2', 'MOD2', '', 'Kategori', 'Ürün 2', 600, 0, 260, 20, 'TRY', 2, 'Hızlı Teslimat', 0, 0, '', '', ''],
    ['BC3', 'MOD3', '', 'Kategori', 'Ürün 3', 700, 4, '', '', 'TRY', 4, 'Bugün Kargoda', 0, 0, '', '', ''],
    ['YOK1', 'MOD4', '', 'Kategori', 'Katalogda yok', 800, 1, 90, 20, 'TRY', 1, 'Standart', 0, 0, '', '', ''],
];
$path = sys_get_temp_dir() . '/covisca-urunler-' . getmypid() . '.xlsx';
check('xlsx yazıldı', xlsx_write($path, array_merge([$header], $data)) ? '1' : '0', '1');

$r = import_product_settings($mem, $uid, $path, 'trendyol');
check('güncellenen ürün', (string)$r['updated'], '3');
check('katalogda olmayan barkod', (string)$r['missing'], '1');
check('atlanan satır', (string)$r['skipped'], '0');
check('maliyet dolu satır', (string)$r['with_cost'], '2');
check('desi dolu satır', (string)$r['with_desi'], '3');
check('stok dolu satır', (string)$r['with_stock'], '3');
check('teslimat dolu satır', (string)$r['with_delivery'], '3');
check('ekstra maliyet dolu satır', (string)$r['with_extra'], '3');

$q = static function (string $bc) use ($mem, $uid): array {
    $st = $mem->prepare('SELECT * FROM products WHERE user_id = ? AND barcode = ?');
    $st->execute([$uid, $bc]);
    return (array)$st->fetch(PDO::FETCH_ASSOC);
};

$p1 = $q('BC1');
check('BC1 maliyet', calc_format((float)$p1['cost']), '130,00');
check('BC1 maliyet KDV', calc_format((float)$p1['cost_vat']), '10,00');
check('BC1 desi', calc_format((float)$p1['desi']), '3,00');
check('BC1 stok', calc_format((float)$p1['stock']), '12,00');
check('BC1 model kodu', (string)$p1['model_code'], 'MOD1');
check('BC1 teslimat', (string)$p1['delivery_type'], 'standart');
check('BC1 ekstra maliyet', calc_format((float)$p1['extra_expense']), '5,00');

$p2 = $q('BC2');
check('BC2 maliyet', calc_format((float)$p2['cost']), '260,00');
check('BC2 teslimat', (string)$p2['delivery_type'], 'hizli');

$p3 = $q('BC3');
// Boş maliyet hücresi mevcut değeri SİLMEZ
check('BC3 maliyet korunur (boş hücre)', $p3['cost'] === null ? 'null' : calc_format((float)$p3['cost']), 'null');
check('BC3 desi güncellendi', calc_format((float)$p3['desi']), '4,00');
check('BC3 stok', calc_format((float)$p3['stock']), '4,00');
check('BC3 teslimat', (string)$p3['delivery_type'], 'bugun');

// Maliyet geçmişine yazıldı mı
$h = $mem->prepare('SELECT COUNT(*) FROM cost_history WHERE user_id = ? AND barcode = ?');
$h->execute([$uid, 'BC1']);
check('BC1 maliyet geçmişi', (string)$h->fetchColumn(), '1');

@unlink($path);

if ($failed > 0) {
    fwrite(STDERR, "{$failed} kontrol BAŞARISIZ. ({$passed} geçti)\n");
    exit(1);
}
echo "import_settings: {$passed} kontrol geçti\n";
