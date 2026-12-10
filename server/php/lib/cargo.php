<?php
declare(strict_types=1);

/*
 * covisca — desi → kargo tarifesi (TAŞIYICIYA GÖRE).
 * Kaynak: Trendyol Anlaşmalı Kargo desi tarifesi · 10 Ağustos 2026 (resmî, KDV hariç).
 * Burada KDV dahil (×1,20, 2 ondalık) saklanır. Trendyol'un fatura tutarı 1 kuruş sapabilir.
 *
 * NOTLAR:
 *  - Ücret her kargo firması için ayrıdır. Şu an TEX + Yurtiçi tablosu var (satıcının kullandığı 2 firma).
 *    Başka firma görünürse (Aras/PTT/Sürat/DHL) tablosu eklenir; yoksa TEX varsayılır.
 *  - 350 TL altı siparişlerde desi tarifesi DEĞİL, "barem" (sipariş tutarına bağlı sabit ücret) uygulanır.
 *  - KESİN kargo, kargo faturasından (getcargoinvoiceitems) gelir; bu tablo yalnızca TAHMİN içindir.
 */

/** TEX (Trendyol Express) desi → KDV dahil. desi yukarı yuvarlanır. (KDV hariç 81,95 → 81,95×1,2=98,34) */
const COVISCA_DESI_TARIFF_TEX = [
    1 => 98.34, 2 => 98.34,
    3 => 120.24, 4 => 128.64, 5 => 136.92,
    6 => 150.72, 7 => 160.09, 8 => 170.78, 9 => 180.77,
    10 => 197.02, 11 => 208.10, 12 => 218.64, 13 => 228.55, 14 => 237.72,
    15 => 247.24, 16 => 256.58, 17 => 269.18, 18 => 280.58, 19 => 291.94,
    20 => 303.32, 21 => 316.01, 22 => 327.13, 23 => 339.89, 24 => 352.02,
    25 => 364.03, 26 => 379.18, 27 => 393.31, 28 => 406.37, 29 => 420.78,
    30 => 432.66,
];

/** Yurtiçi Kargo desi → KDV dahil (KDV hariç tablodan ×1,20). */
const COVISCA_DESI_TARIFF_YURTICI = [
    1 => 146.10, 2 => 146.10,
    3 => 159.07, 4 => 162.49, 5 => 188.59,
    6 => 197.70, 7 => 223.61, 8 => 232.20, 9 => 246.60,
    10 => 257.51, 11 => 274.18, 12 => 291.41, 13 => 300.62, 14 => 324.16,
    15 => 341.45, 16 => 351.23, 17 => 370.75, 18 => 389.15, 19 => 397.22,
    20 => 405.78, 21 => 428.80, 22 => 442.02, 23 => 458.71, 24 => 467.89,
    25 => 499.48, 26 => 546.07, 27 => 571.91, 28 => 597.79, 29 => 618.50,
    30 => 624.84,
];

const COVISCA_CARRIER_TARIFFS = [
    'TEX' => COVISCA_DESI_TARIFF_TEX,
    'YURTICI' => COVISCA_DESI_TARIFF_YURTICI,
];

/**
 * Kargo firması adından taşıyıcı anahtarı (TEX/YURTICI/DHL/ARAS/PTT/SURAT/KOLAYGELSIN).
 * Bilinmeyen/boş → TEX (melontik varsayılanı: Trendyol Express).
 */
function cargo_carrier_from_name(?string $cargoProviderName): string {
    $n = mb_strtolower(trim((string)$cargoProviderName));
    if (strpos($n, 'yurti') !== false) return 'YURTICI';
    if (strpos($n, 'dhl') !== false) return 'DHL';
    if (strpos($n, 'aras') !== false) return 'ARAS';
    if (strpos($n, 'sürat') !== false || strpos($n, 'surat') !== false) return 'SURAT';
    if (strpos($n, 'ptt') !== false) return 'PTT';
    if (strpos($n, 'kolay') !== false) return 'KOLAYGELSIN';
    return 'TEX';
}

/**
 * Desi'den tahmini kargo ücretini döndürür (KDV dahil, taşıyıcıya göre).
 * desi girilmemiş (null) ya da 0 ise → o taşıyıcının minimum desi bandı (0–2 desi) ücreti döner.
 * @return array{fee:float, source:string}
 */
function cargo_fee_from_desi(?float $desi, string $carrier = 'TEX'): array {
    $table = COVISCA_CARRIER_TARIFFS[$carrier] ?? COVISCA_DESI_TARIFF_TEX;
    if ($desi === null || $desi <= 0) {
        return ['fee' => $table[1], 'source' => '0 desi (minimum)'];
    }
    $d = (int)ceil($desi);
    if ($d < 1) $d = 1;
    if (isset($table[$d])) {
        return ['fee' => $table[$d], 'source' => 'desi tarifesi'];
    }
    // 30 desi üstü: son kademeler arası farkla lineer uzat
    $keys = array_keys($table);
    $last = $keys[count($keys) - 1];
    $prev = $keys[count($keys) - 2];
    $inc = $table[$last] - $table[$prev];
    $fee = round($table[$last] + ($d - $last) * $inc, 2);
    return ['fee' => $fee, 'source' => 'desi tarifesi'];
}

/**
 * Satıcının KENDİ kargo anlaşması: desi → ücret (KDV dahil) tablosunu yükler.
 * Melontik "Kargo Ayarları → Satıcı Kargo Anlaşması Desi Fiyatları" karşılığı.
 * @return array<int, float>
 */
function cargo_rates_load(PDO $db, int $userId, string $marketplace = 'trendyol'): array {
    $st = $db->prepare('SELECT desi, fee FROM cargo_rates WHERE user_id = ? AND marketplace = ? ORDER BY desi');
    $st->execute([$userId, $marketplace]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[(int)$r['desi']] = (float)$r['fee'];
    }
    return $out;
}

/**
 * Kişisel kargo anlaşması tablosunu kaydeder (tümünü değiştirir).
 * @param array<int, float> $rates desi → ücret
 * @return int yazılan satır sayısı
 */
function cargo_rates_save(PDO $db, int $userId, array $rates, string $marketplace = 'trendyol'): int {
    $marketplace = $marketplace === 'hepsiburada' ? 'hepsiburada' : 'trendyol';
    $db->beginTransaction();
    try {
        $db->prepare('DELETE FROM cargo_rates WHERE user_id = ? AND marketplace = ?')->execute([$userId, $marketplace]);
        $ins = $db->prepare('INSERT INTO cargo_rates (user_id, marketplace, desi, fee) VALUES (?, ?, ?, ?)');
        $n = 0;
        foreach ($rates as $desi => $fee) {
            $ins->execute([$userId, $marketplace, (int)$desi, round((float)$fee, 2)]);
            $n++;
        }
        $db->commit();
        return $n;
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
}

/**
 * Kişisel anlaşma tablosundan kargo ücreti (KDV dahil).
 * desi null/0 → en düşük kademe (melontik: ürün desisi yoksa minimum).
 * desi tablodaki en büyük kademeden büyükse → son kademe.
 * @param array<int, float> $rates
 * @return array{fee:float, source:string}
 */
function cargo_fee_from_rates(array $rates, ?float $desi): array {
    if ($rates === []) {
        return ['fee' => 0.0, 'source' => 'kargo anlaşması yok'];
    }
    ksort($rates);
    $keys = array_keys($rates);
    $min = $keys[0];
    $max = $keys[count($keys) - 1];

    if ($desi === null || $desi <= 0) {
        return ['fee' => $rates[$min], 'source' => 'kargo anlaşması (0 desi)'];
    }
    $d = (int)ceil($desi);
    if (isset($rates[$d])) {
        return ['fee' => $rates[$d], 'source' => 'kargo anlaşması'];
    }
    if ($d > $max) {
        return ['fee' => $rates[$max], 'source' => 'kargo anlaşması (üst kademe)'];
    }
    // Tabloda boşluk varsa: o desiye kadarki en yüksek tanımlı kademeyi kullan.
    $floor = $min;
    foreach ($keys as $k) {
        if ($k <= $d) $floor = $k; else break;
    }
    return ['fee' => $rates[$floor], 'source' => 'kargo anlaşması'];
}

/*
 * Trendyol "Barem Destek" (KDV dahil, fatura kuruşu).
 * Uygulanma: sipariş tutarı < 350 ₺ VE paket desisi ≤ 10 VE Trendyol anlaşmalı kargo.
 * Tablo 1 = termini 1 gün yapan ya da Hızlı Teslimat/Bugün Kargoda etiketini zamanında karşılayan
 * (avantajlı). Tablo 2 = diğerleri. Melontik, kargo faturası kesilene kadar (tahmin) Tablo 1'i kullanır;
 * ~30 gün sonra fatura kesin tutarı ezer. Kaynak: Trendyol 10 Ağustos 2026 barem tarifesi ×%20 KDV.
 */
const COVISCA_BAREM_KDV = [
    'TEX'        => ['low' => ['t1' => 46.49, 't2' => 88.00],  'mid' => ['t1' => 84.49, 't2' => 94.49]],
    'PTT'        => ['low' => ['t1' => 46.49, 't2' => 87.99],  'mid' => ['t1' => 84.49, 't2' => 94.49]],
    'ARAS'       => ['low' => ['t1' => 57.99, 't2' => 96.99],  'mid' => ['t1' => 94.99, 't2' => 103.49]],
    'SURAT'      => ['low' => ['t1' => 65.49, 't2' => 104.49], 'mid' => ['t1' => 102.49, 't2' => 110.99]],
    'KOLAYGELSIN'=> ['low' => ['t1' => 66.99, 't2' => 105.99], 'mid' => ['t1' => 103.99, 't2' => 112.49]],
    'DHL'        => ['low' => ['t1' => 68.49, 't2' => 107.49], 'mid' => ['t1' => 105.49, 't2' => 113.99]],
    'YURTICI'    => ['low' => ['t1' => 99.99, 't2' => 136.99], 'mid' => ['t1' => 135.99, 't2' => 142.99]],
];

/**
 * Barem ücreti. $fast = true → Tablo 1 (avantajlı), false → Tablo 2.
 * Melontik: sipariş tahmininde Tablo 1; ürün kâr marjı listesinde ürünün
 * hızlı teslimat tipine göre Tablo 1/2.
 * NOT: Melontik, taşıyıcı adı ne olursa olsun barem tablosunda TEX (Trendyol Express)
 * satırını kullanıyor (canlı veriyle doğrulandı: Yurtiçi görünen siparişte de 46,49 uygulanmış).
 * @return array{fee:float, source:string}|null
 */
function cargo_barem_fee(string $carrier, float $sale, bool $fast = true): ?array {
    $t = COVISCA_BAREM_KDV['TEX'];
    $band = $sale <= 199.99 ? 'low' : 'mid';
    return ['fee' => $t[$band][$fast ? 't1' : 't2'], 'source' => 'sepet tutarı baremi'];
}

/**
 * Melontik kargo tahmin kuralı (sipariş detayındaki aynı öncelik):
 *  1) barem: satış < 350 ₺ VE desi ∈ (0,10] → sepet tutarı baremi (Tablo 1).
 *  2) yoksa kişisel kargo anlaşması tablosu (varsa).
 *  3) yoksa taşıyıcının desi tarifesi.
 * @param array<int, float> $personalRates satıcının kişisel anlaşma tablosu
 * @return array{fee:float, source:string}
 */
function cargo_fee_estimate(?float $desi, ?float $sale, ?string $carrier, array $personalRates): array {
    $key = cargo_carrier_from_name($carrier);
    // Barem: satış < 350 ₺ ve desi ≤ 10 (desi bilinmiyorsa/0 ise de barem uygulanır).
    if ($sale !== null && $sale < 350.0 && ($desi === null || $desi <= 10.0)) {
        $b = cargo_barem_fee($key, $sale);
        if ($b !== null) return $b;
    }
    if ($personalRates !== []) {
        return cargo_fee_from_rates($personalRates, $desi);
    }
    return cargo_fee_from_desi($desi, $key);
}

/**
 * Kargo faturası kalemlerini (parça bazında) saklar — Hakediş ekranı "kaç ayrı
 * gönderi kargo faturası kesilmiş" sorusunu buradan yanıtlar.
 * @param array<int, array{shipmentPackageType?:string, package_type?:string, parcelUniqueId?:int,
 *        parcel_unique_id?:int, orderNumber?:string, order_number?:string, amount?:float,
 *        desi?:int, serial?:string, invoice_serial?:string}> $items
 * @return int yazılan satır sayısı
 */
function cargo_lines_store(PDO $db, int $userId, string $marketplace, array $items): int {
    $marketplace = $marketplace === 'hepsiburada' ? 'hepsiburada' : 'trendyol';
    $up = $db->prepare(
        "INSERT INTO cargo_invoice_lines (user_id, marketplace, invoice_serial, parcel_unique_id, order_number, package_type, amount, desi)
         VALUES (?,?,?,?,?,?,?,?)
         ON CONFLICT(user_id, marketplace, invoice_serial, parcel_unique_id, package_type) DO UPDATE SET
             order_number = excluded.order_number,
             amount = excluded.amount,
             desi = excluded.desi"
    );
    $n = 0;
    foreach ($items as $it) {
        $type = (string)($it['shipmentPackageType'] ?? $it['package_type'] ?? '');
        $order = (string)($it['orderNumber'] ?? $it['order_number'] ?? '');
        if ($order === '' || $type === '') continue;
        $parcel = (int)($it['parcelUniqueId'] ?? $it['parcel_unique_id'] ?? 0);
        $serial = (string)($it['serial'] ?? $it['invoice_serial'] ?? '');
        $up->execute([
            $userId, $marketplace, $serial, $parcel, $order, $type,
            (float)($it['amount'] ?? 0), (int)($it['desi'] ?? 0),
        ]);
        $n++;
    }
    return $n;
}
