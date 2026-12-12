<?php
declare(strict_types=1);

/*
 * covisca — Trendyol JSON → normalize satır eşleme.
 * Alan adları resmî OpenAPI'den (getShipmentPackages / filterApprovedProducts) birebir alınmıştır.
 * Saf fonksiyon; canlı API olmadan örnek JSON ile test edilir.
 */

require_once __DIR__ . '/order.php';

/**
 * Onaylı ürün listesini normalize ürünlere çevirir.
 * content[] → variant[]: barcode, price.salePrice, vatRate, commission (gerçek komisyon oranı).
 * @return array{0..n: array{barcode:string, name:string, category:string, price:?float, vat_rate:?float, commission_rate:?float}}
 */
function map_approved_products(array $json): array {
    $rows = [];
    foreach (($json['content'] ?? []) as $content) {
        $title = (string)($content['title'] ?? '');
        $categoryName = (string)($content['category']['name'] ?? '');
        foreach (($content['variants'] ?? []) as $v) {
            $barcode = (string)($v['barcode'] ?? '');
            if ($barcode === '') continue;

            // Varyant özellikleri: "Boyut/Ebat" → beden, "Renk" → renk
            $size = null;
            $color = null;
            foreach (($v['attributes'] ?? []) as $a) {
                $an = mb_strtolower((string)($a['attributeName'] ?? ''), 'UTF-8');
                $av = trim((string)($a['attributeValue'] ?? ($a['customAttributeValue'] ?? '')));
                if ($av === '') continue;
                if ($size === null && (str_contains($an, 'boyut') || str_contains($an, 'beden') || str_contains($an, 'ebat'))) {
                    $size = $av;
                } elseif ($color === null && str_contains($an, 'renk')) {
                    $color = $av;
                }
            }

            $rows[] = [
                'barcode' => $barcode,
                'name' => $title,
                'category' => $categoryName,
                'price' => map_variant_price($v),
                'vat_rate' => isset($v['vatRate']) ? (float)$v['vatRate'] : null,
                'commission_rate' => isset($v['commission']) ? (float)$v['commission'] : null,
                'size' => $size,
                'color' => $color,
                'model_code' => (string)($content['productCode'] ?? $content['productMainId'] ?? $v['productCode'] ?? ''),
                'product_id' => isset($content['contentId']) ? (string)$content['contentId'] : (isset($content['id']) ? (string)$content['id'] : null),
                'image_url' => (isset($content['images'][0]['url']) && is_string($content['images'][0]['url']) && trim((string)$content['images'][0]['url']) !== '')
                    ? trim((string)$content['images'][0]['url'])
                    : (isset($v['images'][0]['url']) && is_string($v['images'][0]['url']) && trim((string)$v['images'][0]['url']) !== '' ? trim((string)$v['images'][0]['url']) : null),
            ];
        }
    }
    return $rows;
}

/** Varyant satış fiyatını güvenli okur: salePrice → priceSeenByCustomer. Placeholder listPrice kâra girmez. */
function map_variant_price(array $v): ?float {
    $p = $v['price'] ?? [];
    foreach (['salePrice', 'priceSeenByCustomer'] as $k) {
        if (isset($p[$k]) && is_numeric($p[$k]) && (float)$p[$k] > 0) {
            return (float)$p[$k];
        }
    }
    return null;
}

/**
 * Sipariş paketlerini normalize siparişlere çevirir.
 * ShipmentPackage → { order_number, package_id, status, total_price, deci, lines[] }
 * @return array{0..n: array}
 */
function map_shipment_orders(array $json): array {
    $packages = $json['content'] ?? [];

    // Bölünmüş (split) siparişlerde Trendyol, eski ANA paketi "UnPacked" olarak bırakır ve
    // alt paketler originPackageIds=[ana] taşır. Ana paket aynı satırları tekrar içerdiği için
    // sayılırsa çift sayım olur. Melontik yalnızca alt paketleri sayar → ana paketi atla.
    $originIds = [];
    foreach ($packages as $pkg) {
        $origins = $pkg['originPackageIds'] ?? [];
        if (is_array($origins)) {
            foreach ($origins as $oid) {
                if ($oid !== null && $oid !== '') $originIds[(string)$oid] = true;
            }
        } elseif ($origins !== null && $origins !== '') {
            $originIds[(string)$origins] = true;
        }
    }

    $orders = [];
    foreach ($packages as $pkg) {
        $pkgId = (string)($pkg['id'] ?? $pkg['shipmentNumber'] ?? '');
        // Bu paket başka paket(ler)in kaynağı (anası) ise bölünmüştür → yalnız alt paketler sayılır.
        if ($pkgId !== '' && isset($originIds[$pkgId])) continue;

        // Kargo firmasının kestiği desi: cargoDeci (kargoya verildikten sonra dolar).
        // 'deci' alanı Trendyol'da hep 0 döner; yalnızca fallback olarak kullanılır.
        $deciRaw = $pkg['cargoDeci'] ?? $pkg['deci'] ?? null;
        $orderDate = null;
        foreach (['orderDate', 'packageLastModifiedDate', 'createdDate'] as $k) {
            if (isset($pkg[$k]) && is_numeric($pkg[$k]) && (int)$pkg[$k] > 0) {
                // Trendyol orderDate epoch'u yerel saati (İstanbul) UTC gibi kodluyor.
                // Melontik de bu değeri olduğu gibi gösteriyor; bu yüzden gmdate kullanılır
                // (date() kullanılırsa +3 saat daha eklenip melontik'ten sapar).
                $orderDate = gmdate('Y-m-d H:i:s', (int)floor(((int)$pkg[$k]) / 1000));
                break;
            }
        }
        $orders[] = [
            'order_number' => (string)($pkg['orderNumber'] ?? ''),
            'package_id' => $pkgId,
            'status' => (string)($pkg['status'] ?? $pkg['shipmentPackageStatus'] ?? ''),
            'order_date' => $orderDate,
            'total_price' => isset($pkg['totalPrice']) ? (float)$pkg['totalPrice'] : null,
            'deci' => ($deciRaw !== null && $deciRaw !== '') ? (float)$deciRaw : null,
            // Kargo firmasının kestiği desi (yalnız cargoDeci). İade edilen pakette Trendyol 0 döner;
            // melontik bu 0'ı geçerli desi sayıp sepet baremine düşer (ürün desisine geri dönmez).
            'cargo_deci' => (isset($pkg['cargoDeci']) && is_numeric($pkg['cargoDeci'])) ? (float)$pkg['cargoDeci'] : null,
            'cargo_provider' => (string)($pkg['cargoProviderName'] ?? ''),
            // Melontik birebir: indirim öncesi brüt tutar + kampanya/indirim kalemleri.
            'gross_amount' => isset($pkg['packageGrossAmount']) && is_numeric($pkg['packageGrossAmount'])
                ? (float)$pkg['packageGrossAmount']
                : (isset($pkg['grossAmount']) && is_numeric($pkg['grossAmount']) ? (float)$pkg['grossAmount'] : null),
            'discount' => isset($pkg['packageTotalDiscount']) && is_numeric($pkg['packageTotalDiscount'])
                ? (float)$pkg['packageTotalDiscount']
                : (isset($pkg['totalDiscount']) && is_numeric($pkg['totalDiscount']) ? (float)$pkg['totalDiscount'] : null),
            'discounts' => map_discount_displays($pkg['discountDisplays'] ?? []),
            'lines' => map_order_lines($pkg['lines'] ?? []),
        ];
    }
    return $orders;
}

/** @return array{0..n: array{name:string, amount:float}} */
function map_discount_displays(array $list): array {
    $out = [];
    foreach ($list as $d) {
        if (!is_array($d)) continue;
        $name = trim((string)($d['displayName'] ?? ''));
        if ($name === '') continue;
        $out[] = ['name' => $name, 'amount' => isset($d['discountAmount']) && is_numeric($d['discountAmount']) ? (float)$d['discountAmount'] : 0.0];
    }
    return $out;
}

/** @return array{0..n: array} */
function map_order_lines(array $lines): array {
    $out = [];
    foreach ($lines as $l) {
        // Melontik birebir satış: (brüt birim tutar − SATICI indirimi). Trendyol'un finanse ettiği
        // indirim (tyDiscount / "Tedarik Sorunu Kuponu" vb.) satıcının cirosundan düşmez.
        $gross = isset($l['lineGrossAmount']) && is_numeric($l['lineGrossAmount']) ? (float)$l['lineGrossAmount']
            : (isset($l['amount']) && is_numeric($l['amount']) ? (float)$l['amount'] : null);
        $sellerDisc = isset($l['lineSellerDiscount']) && is_numeric($l['lineSellerDiscount']) ? (float)$l['lineSellerDiscount'] : null;
        if ($gross !== null && $sellerDisc !== null) {
            $unitPrice = max(0.0, $gross - $sellerDisc);
        } elseif (isset($l['price']) && is_numeric($l['price'])) {
            $unitPrice = (float)$l['price'];
        } else {
            $unitPrice = 0.0;
        }
        $out[] = [
            'barcode' => (string)($l['barcode'] ?? ''),
            'product_name' => (string)($l['productName'] ?? ''),
            'merchant_sku' => (string)($l['merchantSku'] ?? ''),
            'quantity' => (int)($l['quantity'] ?? 1),
            'price' => $unitPrice,
            'amount' => isset($l['amount']) ? (float)$l['amount'] : null,
            // Sipariş satırındaki GERÇEK komisyon oranı (kampanya/promosyonla değişebilir).
            // Katalogdaki oran değil, bu oran kullanılmalı (melontik de bunu kullanıyor).
            'commission_rate' => isset($l['commission']) && is_numeric($l['commission']) ? (float)$l['commission'] : null,
            'vat_rate' => isset($l['vatRate']) && is_numeric($l['vatRate']) ? (float)$l['vatRate'] : null,
            'product_category' => (string)($l['productCategory'] ?? ''),
            // Melontik birebir: iade eşleştirmesi, kampanya detayı ve brüt tutar için.
            'line_id' => (string)($l['lineId'] ?? $l['id'] ?? ''),
            'product_id' => (string)($l['contentId'] ?? $l['productCode'] ?? ''),
            'gross_amount' => isset($l['lineGrossAmount']) && is_numeric($l['lineGrossAmount'])
                ? (float)$l['lineGrossAmount']
                : (isset($l['amount']) && is_numeric($l['amount']) ? (float)$l['amount'] : null),
            'discount' => isset($l['lineTotalDiscount']) && is_numeric($l['lineTotalDiscount'])
                ? (float)$l['lineTotalDiscount'] : null,
        ];
    }
    return $out;
}

/**
 * Normalize sipariş satırlarını, barkod→ürün tablosuyla birleştirip motor girdisine çevirir.
 * $productsByBarcode: [barcode => ['cost'=>?, 'cargo'=>?, 'commission_rate'=>?, 'vat_rate'=>?, 'desi'=>?]]
 * $costHistory: [barcode => [{observed_at, cost}, ...]] — sipariş tarihinde geçerli maliyet için.
 * $extraHistory: [barcode => [{observed_at, amount}, ...]] — sipariş tarihinde geçerli ekstra gider için.
 *   (Melontik sipariş anındaki extra_cost değerini dondurur; yeni ayar eski siparişi değiştirmez.)
 *
 * Maliyet (Melontik kuralı): sipariş tarihinde geçerli maliyet kullanılır (cost_history);
 * yoksa güncel ürün maliyeti; o da yoksa "kâr 0" (maliyet = satış) varsayılır.
 *
 * Desi (Melontik mantığı): kargo faturası kesilene kadar kargo ücreti, ürün ayarlarındaki
 * desi üzerinden hesaplanır. Sipariş(paket) desi = Σ(ürün desi × adet). Desi girilmemiş
 * ürün 0 sayılır; toplam 0 çıkarsa taşıyıcının minimum (0 desi) ücreti uygulanır.
 *
 * @return array{lines:array, desi:?float, warnings:array<string>}
 */
function resolve_order_lines(array $order, array $productsByBarcode, array $costHistory = [], array $extraHistory = []): array {
    $lines = [];
    $warnings = [];
    $totalDesi = 0.0;
    $orderDate = (string)($order['order_date'] ?? '');
    foreach (($order['lines'] ?? []) as $l) {
        $bc = (string)($l['barcode'] ?? '');
        $qty = (int)($l['quantity'] ?? 1);
        $price = (float)($l['price'] ?? 0.0);
        $p = $productsByBarcode[$bc] ?? null;

        $cost = ($p !== null && is_numeric($p['cost'] ?? null)) ? (float)$p['cost'] : null;
        // Sipariş tarihinde geçerli maliyet (melontik: "sipariş tarihinde geçerli olan").
        if ($orderDate !== '' && !empty($costHistory[$bc])) {
            $picked = null;
            foreach ($costHistory[$bc] as $h) {
                if ($h['observed_at'] <= $orderDate) $picked = $h; else break;
            }
            if ($picked !== null) $cost = (float)$picked['cost'];
        }
        // Melontik kuralı: maliyeti girilmemiş ürünün siparişi "kâr hesaplanamadı" sayılır (kâr 0).
        // Maliyet 0 kabul edilir (satışa eşitlemek maliyet toplamını şişiriyordu; canlı veri:
        // melontik bu siparişlerde yalnız BİLİNEN maliyetleri topluyor).
        $costMissing = ($cost === null);
        if ($costMissing) {
            $cost = 0.0;
        }
        // Öncelik: sipariş satırındaki gerçek komisyon oranı → katalog oranı → 0 (uyarı).
        $lineRate = (isset($l['commission_rate']) && is_numeric($l['commission_rate'])) ? (float)$l['commission_rate'] : null;
        $rate = $lineRate ?? (($p !== null && isset($p['commission_rate']) && is_numeric($p['commission_rate']))
            ? (float)$p['commission_rate'] : null);
        // KDV: sipariş satırındaki oran → ürün kaydı → %20.
        $lineVat = (isset($l['vat_rate']) && is_numeric($l['vat_rate'])) ? (float)$l['vat_rate'] : null;
        $vat = $lineVat ?? (($p !== null && is_numeric($p['vat_rate'] ?? null)) ? (float)$p['vat_rate'] : 20.0);
        // Alış KDV'si satış KDV'sinden farklı olabilir (melontik: "Maliyet KDV Oranı").
        $costVat = ($p !== null && is_numeric($p['cost_vat_rate'] ?? null)) ? (float)$p['cost_vat_rate'] : $vat;
        $desi = ($p !== null && is_numeric($p['desi'] ?? null) && (float)$p['desi'] > 0)
            ? (float)$p['desi'] : null;
        // Ekstra gider (paketleme/operasyon): sipariş tarihinde geçerli kayıt (ürün anlık değeri DEĞİL).
        $extraTotal = 0.0;
        if ($orderDate !== '' && !empty($extraHistory[$bc])) {
            $pickedExtra = null;
            foreach ($extraHistory[$bc] as $h) {
                if ($h['observed_at'] <= $orderDate) $pickedExtra = $h; else break;
            }
            if ($pickedExtra !== null) {
                $mode = (string)($pickedExtra['mode'] ?? 'fixed');
                $amount = max(0.0, (float)$pickedExtra['amount']);
                $extraTotal = $mode === 'pct'
                    ? ($price * $qty * $amount / 100.0)
                    : ($amount * $qty);
            }
        }
        $deliveryType = ($p !== null && in_array((string)($p['delivery_type'] ?? ''), ['standart', 'hizli', 'bugun'], true))
            ? (string)$p['delivery_type'] : 'standart';

        if ($costMissing) $warnings[] = 'maliyet eksik (kâr 0 varsayıldı): ' . ($bc !== '' ? $bc : 'barkodsuz satır');
        if ($rate === null) $warnings[] = 'komisyon eksik: ' . ($bc !== '' ? $bc : 'barkodsuz satır');

        $totalDesi += ($desi ?? 0.0) * $qty;

        $lines[] = [
            'barcode' => $bc,
            'product_name' => (string)($l['product_name'] ?? ''),
            'quantity' => $qty,
            'price' => $price,
            'sale' => $price * $qty,
            'cost' => $cost * $qty,
            'commission_rate' => $rate ?? 0.0,
            'vat_rate' => $vat,
            'cost_vat_rate' => $costVat,
            'desi' => $desi,
            'cost_missing' => $costMissing ? 1 : 0,
            // Melontik ürün ayarları: ekstra gider (satır toplamı) + teslimat tipi.
            'extra_expense' => $extraTotal,
            'delivery_type' => $deliveryType,
            // Melontik birebir: iade eşleştirmesi + kampanya detayı için satır kimliği/brüt tutar.
            'line_id' => (string)($l['line_id'] ?? ''),
            'product_id' => (string)($l['product_id'] ?? ''),
            'gross_amount' => isset($l['gross_amount']) ? (float)$l['gross_amount'] : null,
            // Trendyol bu satırda komisyon oranını henüz bildirmediyse (NULL) oran katalogdan gelir;
            // kâr "tahmini" sayılır ve oran geldiğinde yeniden senkronla düzelir.
            'commission_estimated' => $lineRate === null ? 1 : 0,
        ];
    }
    return ['lines' => $lines, 'desi' => $totalDesi > 0 ? $totalDesi : null, 'warnings' => $warnings];
}

/**
 * Kargo faturası kalemlerini normalize eder (getcargoinvoiceitems).
 * @return array{0..n: array{shipmentPackageType:string, parcelUniqueId:int, orderNumber:string, amount:float, desi:int}}
 */
function map_cargo_invoice_items(array $json): array {
    $items = [];
    foreach (($json['content'] ?? []) as $it) {
        $items[] = [
            'shipmentPackageType' => (string)($it['shipmentPackageType'] ?? ''),
            'parcelUniqueId' => (int)($it['parcelUniqueId'] ?? 0),
            'orderNumber' => (string)($it['orderNumber'] ?? ''),
            'amount' => (float)($it['amount'] ?? 0.0),
            'desi' => (int)($it['desi'] ?? 0),
        ];
    }
    return $items;
}
