<?php
declare(strict_types=1);

/*
 * covisca — sipariş bazında net kâr (satırları toplar, tek sipariş hesabı).
 * calc_compute'un (tek ürün) birebir aynı formüllerini, çoklu satır için toplayarak uygular.
 * Hizmet bedeli/stopaj/ödeme bedeli satır başı değil sipariş başı ayrıştırılır;
 * KDV ve stopaj satır bazında doğru toplanır. Tek satırda calc_compute ile birebir aynı sonucu verir.
 *
 * YUVARLAMA (melontik birebir, canlı veriyle doğrulandı — 1.148 siparişte 0,00 fark):
 *     satır KDV    = round2(satışKDV − maliyetKDV − komisyonKDV)   (satırda negatif olabilir)
 *     satır stopaj = round2(%1 × satış/(1+KDV))
 *     sipariş KDV  = round2(max(0, Σ satır KDV − kargoKDV − hizmetKDV …))
 *     kâr          = round2(satış − maliyet − komisyon − kargo − hizmet − KDV − stopaj − gider)
 *
 * İADE (melontik birebir): iade edilen satırın satışı/maliyeti/komisyonu tamamen düşülür;
 * yalnız kargo + hizmet bedeli siparişte kalır (kâr negatife düşer). Satırlar bu yüzden
 * "aktif" tutarlarla (iade düşülmüş) beslenir.
 */

/** Melontik ile aynı 2 hane yuvarlama (yarım kuruş yukarı). */
function calc_order_round2(float $x): float {
    if (!is_finite($x)) return 0.0;
    return round($x + 1e-9, 2);
}

/**
 * Tek satırın kâr bileşenleri (melontik item alanlarıyla birebir).
 * @param array{sale:float, cost:float, commission_rate:float, vat_rate:float, cost_vat_rate:?float} $line
 * @return array{commission:float, netVat:float, stopaj:float, profit:float}
 */
function calc_order_line(array $line, bool $microExport = false, bool $stopajEnabled = true): array {
    $sale = (float)($line['sale'] ?? 0.0);
    $cost = (float)($line['cost'] ?? 0.0);
    // Ekstra gider (paketleme/operasyon): ürün ayarından gelir, KDV'siz net gider varsayılır.
    $extra = max(0.0, (float)($line['extra_expense'] ?? 0.0));
    $rate = (float)($line['commission_rate'] ?? 0.0);
    $vatRate = (float)($line['vat_rate'] ?? 20.0);
    $costVatRate = array_key_exists('cost_vat_rate', (array)$line) && $line['cost_vat_rate'] !== null
        ? (float)$line['cost_vat_rate']
        : $vatRate;

    $saleVatRate = $microExport ? 0.0 : $vatRate; // mikro ihracatta satış KDV'si %0
    $commission = calc_order_round2($sale * $rate / 100.0);

    $saleVat = $saleVatRate > 0 ? $sale * $saleVatRate / (100 + $saleVatRate) : 0.0;
    $costVat = $costVatRate > 0 ? $cost * $costVatRate / (100 + $costVatRate) : 0.0;
    $commissionVat = $commission * 20 / 120;
    $netVat = calc_order_round2($saleVat - $costVat - $commissionVat);

    $stopaj = $stopajEnabled ? calc_order_round2(1 / 100 * ($sale / (1 + $saleVatRate / 100))) : 0.0;
    $profit = calc_order_round2($sale - $cost - $extra - $commission - $netVat - $stopaj);

    return ['commission' => $commission, 'netVat' => $netVat, 'stopaj' => $stopaj, 'profit' => $profit, 'extra' => $extra];
}

/**
 * @param array{0..n: array{sale:float, cost:float, commission_rate:float, vat_rate:float, cost_vat_rate:?float}} $lines
 * @param array{cargo?:float, microExport?:bool, sameDay?:bool, serviceFee?:float,
 *              orderExpense?:float, stopaj?:bool, netVatMode?:string} $opts
 *        cargo = sipariş/paket kargosu (KDV dahil); orderExpense = sipariş başına sabit gider;
 *        stopaj = false ise stopaj kesintisi hesaplanmaz; netVatMode = 'negative' ise negatif KDV 0'a sabitlenmez.
 */
function calc_order_profit(array $lines, string $marketplace, array $opts = []): array {
    $marketplace = $marketplace === 'hepsiburada' ? 'hepsiburada' : 'trendyol';
    $microExport = !empty($opts['microExport']) && $marketplace === 'trendyol';
    $sameDay = !empty($opts['sameDay']);
    $stopajEnabled = !array_key_exists('stopaj', $opts) || !empty($opts['stopaj']);
    $netVatNegative = (($opts['netVatMode'] ?? 'floor0') === 'negative');

    $sale = 0.0;
    $cost = 0.0;
    $extraTotal = 0.0;
    $commission = 0.0;
    $stopaj = 0.0;
    $lineNetVatSum = 0.0;
    $paymentBase = 0.0;
    $count = 0;

    foreach ($lines as $line) {
        $l = calc_order_line($line, $microExport, $stopajEnabled);
        $sale += (float)($line['sale'] ?? 0.0);
        $cost += (float)($line['cost'] ?? 0.0);
        $commission += $l['commission'];
        $stopaj += $l['stopaj'];
        $extraTotal += $l['extra'];
        $lineNetVatSum += $l['netVat'];

        if ($marketplace === 'hepsiburada') {
            $vatRate = (float)($line['vat_rate'] ?? 20.0);
            $paymentBase += 0.8 / 100 * ((float)($line['sale'] ?? 0.0) / (1 + $vatRate / 100));
        }
        $count++;
    }

    // Kargo sipariş/paket başınadır (satır başına değil); desi'den gelir, istenirse opts ile verilir.
    $cargo = isset($opts['cargo']) ? (float)$opts['cargo'] : 0.0;
    $cargoVat = calc_order_round2($cargo * 20 / 120);

    if (array_key_exists('serviceFee', $opts)) $serviceFee = (float)$opts['serviceFee'];
    elseif ($microExport) $serviceFee = 0.0;
    elseif ($sameDay && $marketplace === 'trendyol') $serviceFee = 5.99;
    elseif ($marketplace === 'trendyol') $serviceFee = 13.19;
    else $serviceFee = 0.0;
    $serviceVat = calc_order_round2($serviceFee * 20 / 120);

    $internationalFee = $microExport ? $sale * 6 / 100 : 0.0;
    $internationalFeeVat = calc_order_round2($internationalFee * 20 / 120);

    $paymentFee = $paymentBase * 1.20;           // üstüne %20 KDV
    $paymentFeeVat = calc_order_round2($paymentBase * 0.20);

    // Önce satır KDV'leri toplanır, sonra sipariş düzeyinde gider KDV'leri düşülür.
    $rawNetKdv = $lineNetVatSum - $cargoVat - $serviceVat - $paymentFeeVat - $internationalFeeVat;
    $netKdv = ($netVatNegative || $rawNetKdv >= 0) ? $rawNetKdv : 0.0;
    $netKdv = calc_order_round2($netKdv);

    // Sipariş başına sabit gider (paketleme vb.). Çağıran taraf, bölünmüş siparişte yalnız ilk pakete verir.
    $orderExpense = max(0.0, (float)($opts['orderExpense'] ?? 0.0));

    $profit = calc_order_round2(
        $sale - $cost - $extraTotal - $commission - $serviceFee - $paymentFee - $internationalFee
        - $cargo - $netKdv - $stopaj - $orderExpense
    );
    $margin = $sale > 0 ? $profit / $sale * 100 : 0.0;
    $ratio = $cost > 0 ? $profit / $cost * 100 : 0.0;

    return [
        'sale' => $sale, 'cost' => $cost, 'extra' => $extraTotal,
        'commission' => $commission, 'cargo' => $cargo,
        'serviceFee' => $serviceFee, 'paymentFee' => $paymentFee, 'internationalFee' => $internationalFee,
        'netKdv' => $netKdv, 'rawNetKdv' => $rawNetKdv, 'stopaj' => $stopaj,
        'orderExpense' => $orderExpense, 'profit' => $profit,
        'margin' => $margin, 'ratio' => $ratio, 'line_count' => $count,
    ];
}
