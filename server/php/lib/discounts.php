<?php
declare(strict_types=1);

/*
 * covisca — İndirimler (Trendyol "İndirim Excel"i) çekirdeği.
 *
 * Akış (melontik birebir):
 *   1) Trendyol panelinden indirilen 9 sütunlu "Ürünler" Excel'i yüklenir:
 *      Trendyol Ürün ID | Ürün Bilgisi | Marka | Renk | Barkod | Model Kodu |
 *      Güncel Satış Fiyatı | Buybox | Kampayaya Dahil Edilsin Mi?
 *   2) Ekranda indirim türü/tutarı seçilir; her ürün için indirimli fiyat kârı hesaplanır.
 *   3) Seçilen satırlar aynı dosya biçiminde, "Kampayaya Dahil Edilsin Mi?" = "Evet" olarak indirilir.
 *
 * Kâr formülü (melontik API'siyle doğrulandı):
 *   - Satış  = indirimli fiyat (D = P × (1 − oran/100))
 *   - KOMİSYON, indirim ÖNCESİ fiyat (P) üzerinden hesaplanır (Trendyol satıcı indiriminde taban düşmez).
 *   - Kargo: TEX desi tarifesi (kişisel anlaşma bu ekranda kullanılmaz) — doğrulandı: 98,34.
 *   - Hizmet 13,19 · stopaj %1 · net KDV taban 0 · kalemler 2 hane yuvarlanır.
 */

require_once __DIR__ . '/engine.php';
require_once __DIR__ . '/cargo.php';
require_once __DIR__ . '/settings.php';

const COVISCA_DISCOUNT_FILE_COLUMNS = [
    'Trendyol Ürün ID', 'Ürün Bilgisi', 'Marka', 'Renk', 'Barkod', 'Model Kodu',
    'Güncel Satış Fiyatı', 'Buybox', 'Kampayaya Dahil Edilsin Mi?',
];

/** "1.234,56 ₺" / "999 ₺" → float */
function discount_parse_price(string $v): ?float {
    $v = trim($v);
    if ($v === '' || $v === '-' || mb_strtolower($v) === 'uygun değil') return null;
    $v = str_replace(['₺', 'TL', ' '], '', $v);
    // Türkçe biçim: binlik nokta, ondalık virgül
    if (strpos($v, ',') !== false) {
        $v = str_replace('.', '', $v);
        $v = str_replace(',', '.', $v);
    }
    if (!is_numeric($v)) return null;
    return (float)$v;
}

/**
 * Excel satırlarını normalize eder.
 * @return array{rows:array<int,array>, errors:array<int,string>}
 */
function discount_parse_rows(array $rows): array {
    $errors = [];
    $out = [];
    if (!$rows) return ['rows' => [], 'errors' => ['Dosya boş.']];

    // Başlık satırını bul ('Trendyol Ürün ID' içeren satır).
    $headerIdx = null;
    foreach ($rows as $i => $r) {
        foreach ($r as $c) {
            if (trim((string)$c) === 'Trendyol Ürün ID') { $headerIdx = $i; break 2; }
        }
    }
    if ($headerIdx === null) return ['rows' => [], 'errors' => ['Başlık satırı bulunamadı (Trendyol Ürün ID).']];

    $header = array_map(static fn($v) => trim((string)$v), $rows[$headerIdx]);
    $col = static function (string $name) use ($header): ?int {
        foreach ($header as $i => $h) {
            if (mb_strtolower($h) === mb_strtolower($name)) return $i;
        }
        return null;
    };
    $cId = $col('Trendyol Ürün ID');
    $cTitle = $col('Ürün Bilgisi');
    $cBrand = $col('Marka');
    $cColor = $col('Renk');
    $cBarcode = $col('Barkod');
    $cModel = $col('Model Kodu');
    $cPrice = $col('Güncel Satış Fiyatı');
    $cBuybox = $col('Buybox');
    $cJoin = $col('Kampayaya Dahil Edilsin Mi?');
    if ($cJoin === null) $cJoin = $col('Kampanyaya Dahil Edilsin Mi?');

    if ($cBarcode === null || $cPrice === null) {
        return ['rows' => [], 'errors' => ['Barkod / Güncel Satış Fiyatı sütunları bulunamadı.']];
    }

    $n = 0;
    for ($i = $headerIdx + 1; $i < count($rows); $i++) {
        $r = $rows[$i];
        $barcode = trim((string)($r[$cBarcode] ?? ''));
        if ($barcode === '') continue;
        $n++;
        $price = discount_parse_price((string)($r[$cPrice] ?? ''));
        if ($price === null || $price <= 0) { $errors[] = 'satır ' . ($i + 1) . ': fiyat okunamadı'; continue; }
        $out[] = [
            'row_no' => $i + 1,
            'product_id' => $cId !== null ? trim((string)($r[$cId] ?? '')) : '',
            'title' => $cTitle !== null ? trim((string)($r[$cTitle] ?? '')) : '',
            'brand' => $cBrand !== null ? trim((string)($r[$cBrand] ?? '')) : '',
            'color' => $cColor !== null ? trim((string)($r[$cColor] ?? '')) : '',
            'barcode' => $barcode,
            'model_code' => $cModel !== null ? trim((string)($r[$cModel] ?? '')) : '',
            'price' => $price,
            'buybox' => $cBuybox !== null ? trim((string)($r[$cBuybox] ?? '')) : '',
            'join' => $cJoin !== null ? trim((string)($r[$cJoin] ?? '')) : '',
        ];
    }
    return ['rows' => $out, 'errors' => $errors];
}

/** Ürün ayarlarından maliyet/KDV/desi/komisyon (barkod ile). */
function discount_product_lookup(PDO $db, int $userId): array {
    $st = $db->prepare('SELECT barcode, cost, cost_vat, kdv, desi, commission_rate, size, color, name FROM products WHERE user_id = ? AND marketplace = ?');
    $st->execute([$userId, 'trendyol']);
    $map = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $p) $map[(string)$p['barcode']] = $p;
    return $map;
}

/**
 * Güncel fiyatın komisyon oranı: Ürün Komisyon Tarifesi'ndeki fiyat bandından.
 * (Melontik: "güncel fiyatın komisyon oranı" — indirim öncesi fiyatın düştüğü bandın oranı.)
 * Tarife yoksa null döner (çağıran katalog oranına düşer).
 */
function discount_tariff_rate(PDO $db, int $userId, string $barcode, float $price): ?float {
    $st = $db->prepare(
        "SELECT i.p1_start, i.p1_end, i.r1, i.p2_start, i.p2_end, i.r2,
                i.p3_start, i.p3_end, i.r3, i.p4_start, i.p4_end, i.r4
         FROM promo_items i JOIN promo_uploads u ON u.id = i.upload_id
         WHERE u.user_id = ? AND i.barcode = ? ORDER BY u.id DESC LIMIT 1"
    );
    $st->execute([$userId, $barcode]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) return null;
    for ($b = 1; $b <= 4; $b++) {
        $start = $r["p{$b}_start"];
        $end = $r["p{$b}_end"];
        $rate = $r["r{$b}"];
        if ($rate === null || $start === null || $end === null) continue;
        if ($price >= (float)$start - 0.005 && $price <= (float)$end + 0.005) return (float)$rate;
    }
    return null;
}

/**
 * Komisyon oranı: güncel fiyatın komisyon tarifesi bandı; tarife yoksa ürünün Trendyol komisyon oranı.
 * @return array{rate:?float, source:string}
 */
function discount_resolve_rate(PDO $db, int $userId, string $barcode, float $price, ?float $catalogRate): array {
    $band = discount_tariff_rate($db, $userId, $barcode, $price);
    if ($band !== null) return ['rate' => $band, 'source' => 'tarife bandı'];
    if ($catalogRate !== null && $catalogRate > 0) return ['rate' => $catalogRate, 'source' => 'ürün komisyonu'];
    return ['rate' => null, 'source' => 'yok'];
}

/**
 * İndirimli fiyat kârı (melontik birebir).
 * @param float $listPrice indirim öncesi (güncel) fiyat
 * @param float $discounted indirimli (satış) fiyat
 */
function discount_profit(float $listPrice, float $discounted, array $product, array $settings, ?float $cargoOverride = null, array $cargoRates = []): array {
    $cost = (float)($product['cost'] ?? 0);
    $vat = isset($product['kdv']) && (float)$product['kdv'] > 0 ? (float)$product['kdv'] : 20.0;
    $costVat = isset($product['cost_vat']) && $product['cost_vat'] !== null ? (float)$product['cost_vat'] : $vat;
    $rate = isset($product['commission_rate']) && $product['commission_rate'] !== null ? (float)$product['commission_rate'] : 0.0;
    $desi = isset($product['desi']) && $product['desi'] !== null ? (float)$product['desi'] : null;

    // Melontik birebir: komisyon, GÜNCEL (indirim öncesi) fiyat üzerinden hesaplanır.
    $commission = calc_round2($listPrice * $rate / 100);
    // Kargo: İndirimler ekranında taşıyıcı (TEX) desi tarifesi kullanılıyor (doğrulandı: 98,34).
    $cargoInfo = $cargoOverride !== null
        ? ['fee' => $cargoOverride, 'source' => 'sabit']
        : cargo_fee_from_desi($desi, 'TEX');
    $cargo = (float)$cargoInfo['fee'];
    $service = 13.19;

    $saleVat = calc_round2($discounted * $vat / (100 + $vat));
    $costVatAmt = calc_round2($cost * $costVat / (100 + $costVat));
    $commissionVat = calc_round2($commission * 20 / 120);
    $cargoVat = calc_round2($cargo * 20 / 120);
    $serviceVat = calc_round2($service * 20 / 120);
    $rawNetKdv = $saleVat - $costVatAmt - $commissionVat - $cargoVat - $serviceVat;
    $negative = (($settings['net_vat_mode'] ?? 'floor0') === 'negative');
    $netKdv = calc_round2($negative ? $rawNetKdv : max(0.0, $rawNetKdv));
    $stopaj = (int)($settings['stopaj'] ?? 1) === 1 ? calc_round2($discounted / (1 + $vat / 100) * 0.01) : 0.0;
    $profit = calc_round2($discounted - $cost - $commission - $cargo - $service - $netKdv - $stopaj);

    return [
        'list_price' => $listPrice, 'price' => $discounted, 'cost' => $cost, 'rate' => $rate,
        'commission' => $commission, 'cargo' => $cargo, 'cargo_source' => (string)$cargoInfo['source'],
        'service' => $service, 'net_kdv' => $netKdv, 'stopaj' => $stopaj,
        'profit' => $profit,
        'margin' => $discounted > 0 ? $profit / $discounted * 100 : 0.0,
        'ratio' => $cost > 0 ? $profit / $cost * 100 : 0.0,
    ];
}

/**
 * Başabaş indirimli fiyat (kâr ≥ 0 olan EN KÜÇÜK indirimli fiyat).
 * "İndirim Maksimum Fiyatı" olarak gösterilir (melontik: bu fiyatın altına inilmemeli).
 */
function discount_break_even(float $listPrice, array $product, array $settings, ?float $cargoOverride = null, float $step = 0.01): ?float {
    $cost = (float)($product['cost'] ?? 0);
    if ($cost <= 0) return null;
    $lo = 0.01;
    $hi = $listPrice;
    $profitAt = static fn(float $p): float => discount_profit($listPrice, $p, $product, $settings, $cargoOverride)['profit'];
    if ($profitAt($hi) < 0) return null; // mevcut fiyatta bile zarar
    if ($profitAt($lo) >= 0) return $lo;
    while ($hi - $lo > $step) {
        $mid = ($lo + $hi) / 2;
        if ($profitAt($mid) >= 0) $hi = $mid; else $lo = $mid;
    }
    return calc_round2($hi);
}
