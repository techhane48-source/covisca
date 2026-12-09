<?php
declare(strict_types=1);

/**
 * covisca — hesap motoru (PHP, sunucu tarafı).
 *
 * Tek gerçek kaynak shared/golden-vectors.json'dur; bu motor JS'teki
 * calc-engine.js'in birebir portudur ve AYNI altın değerlere karşı test edilir.
 * İki taraftan biri saparsa test kırmızıya döner.
 *
 * Model: melontik'in resmî formülü
 *   Net kâr = Satış − Alış − Komisyon − Hizmet bedeli − Kargo − Net KDV − Stopaj
 *            − (HB) Ödeme hizmet bedeli − (mikro ihracat) Uluslararası hizmet bedeli
 *   Komisyon = oran × KDV dahil satış;  Stopaj = %1 × KDV hariç satış;
 *   Net KDV = Satış KDV − (alış+komisyon+kargo+hizmet+ödeme bedeli) KDV'si → taban 0.
 */

/* ---- Yardımcılar ---- */

function calc_round2(float $x): float {
    if (!is_finite($x)) return 0.0;
    $sign = $x < 0 ? -1.0 : 1.0;
    $shifted = abs($x) * 100.0;
    return $sign * round($shifted + 1e-9) / 100.0;
}

/** Türkçe biçim: "1.234,56" (virgül ondalık, nokta binlik). */
function calc_format(float $x): string {
    $r = calc_round2($x);
    $neg = $r < 0;
    return ($neg ? '-' : '') . number_format(abs($r), 2, ',', '.');
}

/* ---- Kategoriler (temsilî; elle düzeltilebilir) ---- */

const COVISCA_CATEGORIES = [
    'aksesuar'   => ['name' => 'Cep Telefonu Aksesuarı (Kılıf)', 'tyr' => 22, 'hb' => 15],
    'kadin'      => ['name' => 'Kadın Giyim',                     'tyr' => 20, 'hb' => 18],
    'erkek'      => ['name' => 'Erkek Giyim',                     'tyr' => 18, 'hb' => 15],
    'ayakkabi'   => ['name' => 'Ayakkabı',                        'tyr' => 20, 'hb' => 18],
    'kozmetik'   => ['name' => 'Kozmetik & Kişisel Bakım',        'tyr' => 15, 'hb' => 15],
    'elektronik' => ['name' => 'Elektronik',                      'tyr' => 12, 'hb' => 12],
    'ev'         => ['name' => 'Ev & Mutfak',                     'tyr' => 18, 'hb' => 15],
    'tekstil'    => ['name' => 'Ev Tekstili',                     'tyr' => 18, 'hb' => 15],
    'taki'       => ['name' => 'Takı & Aksesuar',                 'tyr' => 20, 'hb' => 15],
    'bebek'      => ['name' => 'Anne & Bebek',                    'tyr' => 18, 'hb' => 15],
    'spor'       => ['name' => 'Spor & Outdoor',                  'tyr' => 18, 'hb' => 15],
    'gida'       => ['name' => 'Kahve & Gıda',                    'tyr' => 15, 'hb' => 12],
    'kitap'      => ['name' => 'Kitap & Kırtasiye',               'tyr' => 15, 'hb' => 12],
    'canta'      => ['name' => 'Çanta & Cüzdan',                  'tyr' => 18, 'hb' => 15],
    'oto'        => ['name' => 'Otomotiv Aksesuar',               'tyr' => 15, 'hb' => 12],
];

function calc_category_rate(string $id, string $marketplace): ?int {
    if (!isset(COVISCA_CATEGORIES[$id])) return null;
    $c = COVISCA_CATEGORIES[$id];
    return $marketplace === 'hepsiburada' ? $c['hb'] : $c['tyr'];
}

/* ---- Çekirdek ---- */

/**
 * @param array{
 *   marketplace?:string, price?:float, cost?:float, commissionRate?:float,
 *   shipping?:float, shippingPayer?:string, vatRate?:float,
 *   microExport?:bool, sameDay?:bool
 * } $in
 */
function calc_compute(array $in): array {
    $marketplace = (($in['marketplace'] ?? 'trendyol') === 'hepsiburada') ? 'hepsiburada' : 'trendyol';
    $price = (float)($in['price'] ?? 0.0);
    $cost = (float)($in['cost'] ?? 0.0);
    $rate = (float)($in['commissionRate'] ?? 0.0);
    $vatRate = (float)($in['vatRate'] ?? 0.0);
    $microExport = !empty($in['microExport']) && $marketplace === 'trendyol';
    $sameDay = !empty($in['sameDay']);

    $saleVatRate = $microExport ? 0.0 : $vatRate;   // mikro ihracat: satış KDV %0
    $costVatRate = array_key_exists('costVatRate', $in) && $in['costVatRate'] !== null
        ? (float)$in['costVatRate']
        : $vatRate;                                   // alış KDV: verilmezse satış KDV'si

    $cargo = (($in['shippingPayer'] ?? 'seller') === 'buyer')
        ? 0.0 : (float)($in['shipping'] ?? 0.0);

    if ($microExport) $serviceFee = 0.0;                       // platform bedeli mikro ihracatta yok
    elseif ($sameDay && $marketplace === 'trendyol') $serviceFee = 5.99;  // Bugün Kargoda
    elseif ($marketplace === 'trendyol') $serviceFee = 13.19;
    else $serviceFee = 0.0;                                     // HB: standart 0

    $internationalFee = $microExport ? $price * 6 / 100 : 0.0;  // ürün başına KDV dahil %6
    $paymentFeeRate = $marketplace === 'hepsiburada' ? 0.8 : 0.0;

    $commission = $price * $rate / 100;

    $saleVat = $saleVatRate > 0 ? $price * $saleVatRate / (100 + $saleVatRate) : 0.0;
    $costVat = $costVatRate > 0 ? $cost * $costVatRate / (100 + $costVatRate) : 0.0;
    $commissionVat = $commission * 20 / 120;
    $cargoVat = $cargo * 20 / 120;
    $serviceVat = $serviceFee * 20 / 120;

    $paymentFee = 0.0;
    if ($paymentFeeRate > 0) {
        $base = $paymentFeeRate / 100 * ($price / (1 + $saleVatRate / 100));
        $paymentFee = $base * 1.20;
    }
    $paymentFeeVat = $paymentFee * 20 / 120;
    $internationalFeeVat = $internationalFee * 20 / 120;

    $rawNetKdv = $saleVat - $costVat - $commissionVat - $cargoVat - $serviceVat - $paymentFeeVat - $internationalFeeVat;
    $netVatNegative = (($in['netVatMode'] ?? 'floor0') === 'negative');
    $netKdv = ($netVatNegative || $rawNetKdv >= 0) ? $rawNetKdv : 0.0;

    $stopajEnabled = !array_key_exists('stopaj', $in) || !empty($in['stopaj']);
    $stopaj = $stopajEnabled ? 1 / 100 * ($price / (1 + $saleVatRate / 100)) : 0.0;

    $profit = $price - $cost - $commission - $serviceFee - $paymentFee - $internationalFee - $cargo - $netKdv - $stopaj;
    $margin = $price > 0 ? $profit / $price * 100 : 0.0;
    $ratio = $cost > 0 ? $profit / $cost * 100 : 0.0;

    return [
        'marketplace' => $marketplace, 'price' => $price, 'cost' => $cost,
        'commission' => $commission, 'serviceFee' => $serviceFee,
        'paymentFee' => $paymentFee, 'internationalFee' => $internationalFee,
        'cargo' => $cargo, 'netKdv' => $netKdv, 'stopaj' => $stopaj,
        'profit' => $profit, 'margin' => $margin, 'ratio' => $ratio,
        'microExport' => $microExport, 'sameDay' => $sameDay,
    ];
}

/** "kâr ≥ target" olan en küçük kuruş; bulunamazsa null. */
function calc_solve_cents(array $in, float $target): ?int {
    $MAX_CENTS = 100000000;
    $profitAt = function (int $cents) use ($in): float {
        $i = $in;
        $i['price'] = $cents / 100.0;
        $r = calc_compute($i);
        return (float)$r['profit'];
    };
    $need = $target - 1e-9;
    if ($profitAt($MAX_CENTS) < $need) return null;
    if ($profitAt(1) >= $need) return 1;
    $lo = 1;
    $hi = $MAX_CENTS;
    $first = null;
    while ($lo <= $hi) {
        $mid = $lo + intdiv($hi - $lo, 2);
        if ($profitAt($mid) >= $need) { $first = $mid; $hi = $mid - 1; }
        else $lo = $mid + 1;
    }
    return $first;
}

/**
 * Hedef kâra (₺) ya da hedef kâr oranına (maliyet üzerinden %) göre satış fiyatı.
 * @param array{profit?:float, ratioPct?:float} $opts
 */
function calc_solve_price(array $in, array $opts): array {
    $target = 0.0;
    $basis = 'profit';
    if (isset($opts['profit']) && is_finite((float)$opts['profit']) && (float)$opts['profit'] > 0) {
        $target = (float)$opts['profit'];
    } elseif (isset($opts['ratioPct']) && is_finite((float)$opts['ratioPct']) && (float)$opts['ratioPct'] > 0) {
        $target = ((float)($in['cost'] ?? 0.0)) * (float)$opts['ratioPct'] / 100.0;
        $basis = 'ratio';
    }
    $cents = calc_solve_cents($in, $target);
    if ($cents === null) {
        return ['found' => false, 'cents' => null, 'price' => null, 'result' => null, 'targetProfit' => $target, 'targetBasis' => $basis];
    }
    $price = $cents / 100.0;
    $i = $in;
    $i['price'] = $price;
    return ['found' => true, 'cents' => $cents, 'price' => $price, 'result' => calc_compute($i), 'targetProfit' => $target, 'targetBasis' => $basis];
}

/**
 * Hedef kâr marjına (kâr / satış fiyatı, %) göre satış fiyatı.
 * @return array{found:bool, cents:?int, price:?float, result:?array, targetMargin:float}
 */
function calc_solve_margin(array $in, float $marginPct): array {
    if ($marginPct <= 0 || $marginPct >= 100) {
        return ['found' => false, 'cents' => null, 'price' => null, 'result' => null, 'targetMargin' => $marginPct];
    }
    $ok = static function (int $cents) use ($in, $marginPct): bool {
        $i = $in;
        $i['price'] = $cents / 100.0;
        $r = calc_compute($i);
        return (float)$r['profit'] >= $marginPct / 100.0 * ($cents / 100.0) - 1e-9;
    };
    $hi = 100000000;
    if (!$ok($hi)) {
        return ['found' => false, 'cents' => null, 'price' => null, 'result' => null, 'targetMargin' => $marginPct];
    }
    $first = $ok(1) ? 1 : null;
    if ($first === null) {
        $lo = 1;
        while ($lo <= $hi) {
            $mid = $lo + intdiv($hi - $lo, 2);
            if ($ok($mid)) { $first = $mid; $hi = $mid - 1; }
            else { $lo = $mid + 1; }
        }
    }
    if ($first === null) {
        return ['found' => false, 'cents' => null, 'price' => null, 'result' => null, 'targetMargin' => $marginPct];
    }
    $price = $first / 100.0;
    $i = $in;
    $i['price'] = $price;
    return ['found' => true, 'cents' => $first, 'price' => $price, 'result' => calc_compute($i), 'targetMargin' => $marginPct];
}

/** Başabaş: kârın ≥ 0 olduğu en küçük kuruş fiyat. */function calc_break_even(array $in): array {
    $cents = calc_solve_cents($in, 0.0);
    if ($cents === null) {
        return ['found' => false, 'cents' => null, 'price' => null, 'discountPct' => null];
    }
    $price = $cents / 100.0;
    $p = (float)($in['price'] ?? 0.0);
    $discountPct = $p > 0 ? (1 - $price / $p) * 100 : 0.0;
    return ['found' => true, 'cents' => $cents, 'price' => $price, 'discountPct' => $discountPct];
}

/** Belirli bir indirim oranındaki sonuç. */
function calc_discount(array $in, float $discountPct): array {
    $base = calc_compute($in);
    $price = (float)($in['price'] ?? 0.0) * (1 - $discountPct / 100);
    $i = $in;
    $i['price'] = $price;
    $r = calc_compute($i);
    return [
        'price' => $price,
        'profit' => (float)$r['profit'],
        'margin' => (float)$r['margin'],
        'profitChange' => (float)$r['profit'] - (float)$base['profit'],
    ];
}
