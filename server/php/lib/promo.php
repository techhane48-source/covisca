<?php
declare(strict_types=1);

/*
 * covisca — promosyon kâr hesabı (komisyon tarifesi, flash, indirim sayfaları ortak).
 * Melontik kalemleri 2 haneye yuvarlayıp kârı ondan sonra hesaplar (kuruş birebir eşleşme).
 */

require_once __DIR__ . '/engine.php';
require_once __DIR__ . '/cargo.php';

/**
 * Belirli fiyat + komisyon oranı için kâr.
 * @param array{cost:?float, cost_vat:?float, desi:?float, kdv:?float} $product
 * @param array{stopaj:int, net_vat_mode:string} $settings
 * @param array<int,float> $cargoRates
 */
function promo_profit_at(float $price, float $rate, array $product, array $settings, array $cargoRates): ?array {
    $cost = (float)($product['cost'] ?? 0);
    if ($cost <= 0) return null;

    $vat = isset($product['kdv']) && (float)$product['kdv'] > 0 ? (float)$product['kdv'] : 10.0;
    $costVat = isset($product['cost_vat']) && $product['cost_vat'] !== null ? (float)$product['cost_vat'] : $vat;
    $desi = isset($product['desi']) && $product['desi'] !== null ? (float)$product['desi'] : null;
    $cargoInfo = cargo_fee_estimate($desi, $price, null, $cargoRates);
    $cargo = (float)$cargoInfo['fee'];
    $service = 13.19;

    $commission = calc_round2($price * $rate / 100);
    $saleVat = $price * $vat / (100 + $vat);
    $costVatAmt = $cost * $costVat / (100 + $costVat);
    $commissionVat = $commission * 20 / 120;
    $cargoVat = $cargo * 20 / 120;
    $serviceVat = $service * 20 / 120;
    $rawNetKdv = $saleVat - $costVatAmt - $commissionVat - $cargoVat - $serviceVat;
    $netKdv = calc_round2(($settings['net_vat_mode'] ?? 'floor0') === 'negative' ? $rawNetKdv : max(0.0, $rawNetKdv));
    $stopaj = (int)($settings['stopaj'] ?? 1) === 1 ? calc_round2($price / (1 + $vat / 100) * 0.01) : 0.0;
    $profit = calc_round2($price - $cost - $commission - $cargo - $service - $netKdv - $stopaj);

    return [
        'price' => $price, 'rate' => $rate, 'commission' => $commission, 'cargo' => $cargo,
        'cargo_source' => (string)$cargoInfo['source'], 'service' => $service,
        'net_kdv' => $netKdv, 'stopaj' => $stopaj, 'cost' => $cost,
        'profit' => $profit, 'margin' => $price > 0 ? $profit / $price * 100 : 0.0,
    ];
}
