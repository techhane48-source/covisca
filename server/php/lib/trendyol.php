<?php
declare(strict_types=1);

/*
 * covisca — Trendyol Marketplace API istemcisi.
 * Kaynak (resmî OpenAPI): developers.trendyol.com — getShipmentPackages / filterApprovedProducts
 *
 *   Canlı base:  https://apigw.trendyol.com/integration
 *   Test  base:  https://stageapigw.trendyol.com/integration
 *   Sipariş:     GET /order/sellers/{sellerId}/orders            (getShipmentPackages)
 *   Onaylı ürün: GET /product/sellers/{sellerId}/products/approved (filterApprovedProducts)
 *
 * Kimlik: Satıcı Paneli → Hesap Bilgileri → Entegrasyon Bilgileri (sellerId, apiKey, apiSecret)
 * Güvenlik: Basic Auth + User-Agent "{sellerId} - SelfIntegration".
 */

const TRENDYOL_BASE_PROD = 'https://apigw.trendyol.com/integration';
const TRENDYOL_BASE_STAGE = 'https://stageapigw.trendyol.com/integration';
const TRENDYOL_FINANCE_CHE_BASE = 'https://apigw.trendyol.com/integration/finance/che';

/** @return array<string,string> */
function trendyol_auth_headers(string $sellerId, string $apiKey, string $apiSecret): array {
    return [
        'Authorization' => 'Basic ' . base64_encode($apiKey . ':' . $apiSecret),
        'User-Agent' => $sellerId . ' - SelfIntegration',
        'Accept' => 'application/json',
    ];
}

/**
 * Yetkilendirmeli GET isteği (curl).
 * @return array{ok:bool, http:int, body:mixed, error:string}
 */
function trendyol_get(string $base, string $sellerId, string $apiKey, string $apiSecret, string $path, array $query = []): array {
    $url = $base . $path;
    if ($query) {
        $url .= '?' . http_build_query($query);
    }
    $headers = [];
    foreach (trendyol_auth_headers($sellerId, $apiKey, $apiSecret) as $k => $v) {
        $headers[] = "$k: $v";
    }

    $maxAttempts = 3;
    $retryAfterSeen = 0;
    for ($attempt = 1; ; $attempt++) {
        $ch = curl_init($url);
        $respHeaders = '';
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$respHeaders): int {
                $respHeaders .= $line;
                return strlen($line);
            },
        ]);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        // Retry-After'a saygı (saniye; HTTP-date biçimi yok sayılır).
        if ($code === 429 && preg_match('/^retry-after:\s*(\d+)\s*$/im', $respHeaders, $m)) {
            $retryAfterSeen = (int)$m[1];
        }

        $networkFail = ($body === false);
        $retryable = $networkFail || in_array($code, [429, 500, 502, 503, 504], true);
        if ($retryable && $attempt < $maxAttempts) {
            // Exponential backoff + jitter; sunucu Retry-After verdiyse ona saygı.
            usleep(min(500 * (2 ** ($attempt - 1)), 8000) * 1000 + random_int(0, 250) * 1000);
            if ($retryAfterSeen > 0) usleep($retryAfterSeen * 1000000);
            continue;
        }

        if ($networkFail) {
            return ['ok' => false, 'http' => 0, 'body' => null, 'error' => 'Bağlantı hatası: ' . $err];
        }
        $decoded = json_decode($body, true);
        $out = ['ok' => ($code >= 200 && $code < 300), 'http' => $code, 'body' => $decoded ?? $body, 'error' => ''];
        if ($retryAfterSeen > 0) $out['meta'] = ['retry_after' => $retryAfterSeen];
        return $out;
    }
}

/** Kimlik doğrulamasını hafif bir istekle sınar (canlı kimlik gerektirir). */
/** Satıcı bilgisi (mağaza adı) — Trendyol API'den. */
function trendyol_get_supplier_info(string $base, string $sellerId, string $apiKey, string $apiSecret): array {
    $r = trendyol_get($base, $sellerId, $apiKey, $apiSecret, '/apigateway/suppliers/' . rawurlencode($sellerId));
    if ((int)$r['http'] !== 200) return ['ok' => false];
    $b = $r['body'];
    if (!is_array($b) || (string)($b['status'] ?? '') !== '200' || empty($b['result'][0])) return ['ok' => false];
    return ['ok' => true, 'store_name' => (string)($b['result'][0]['supplierName'] ?? '')];
}

function trendyol_test_connection(string $sellerId, string $apiKey, string $apiSecret, string $base = TRENDYOL_BASE_PROD): array {
    $r = trendyol_get($base, $sellerId, $apiKey, $apiSecret, trendyol_approved_products_path($sellerId), ['page' => 0, 'size' => 1]);
    if ($r['http'] === 200) return ['ok' => true];
    if ($r['http'] === 401 || $r['http'] === 403) {
        return ['ok' => false, 'error' => 'Kimlik bilgileri reddedildi (HTTP ' . $r['http'] . '). Satıcı ID / anahtar / şifreyi kontrol edin.'];
    }
    return ['ok' => false, 'error' => (is_string($r['body']) ? $r['body'] : json_encode($r['body'])) . ' (HTTP ' . $r['http'] . ')'];
}

/* --- Uç adresleri (resmî OpenAPI ile doğrulanmış) --- */

function trendyol_orders_path(string $sellerId): string {
    return '/order/sellers/' . rawurlencode($sellerId) . '/orders';
}

function trendyol_approved_products_path(string $sellerId): string {
    return '/product/sellers/' . rawurlencode($sellerId) . '/products/approved';
}

/** Kargo faturası kalemleri (getcargoinvoiceitems). serial, Cari Hesap Ekstresi'nden bulunur. */
function trendyol_cargo_invoice_path(string $sellerId, string $invoiceSerialNumber): string {
    return '/sellers/' . rawurlencode($sellerId) . '/cargo-invoice/' . rawurlencode($invoiceSerialNumber) . '/items';
}

/** Cari hesap ekstresi / muhasebe kayıtları (getsettlements). */
function trendyol_settlements_path(string $sellerId): string {
    return '/sellers/' . rawurlencode($sellerId) . '/settlements';
}

/** Diğer finansal kayıtlar (getotherfinancials; kargo fatura serisini buradan buluruz). */
function trendyol_otherfinancials_path(string $sellerId): string {
    return '/sellers/' . rawurlencode($sellerId) . '/otherfinancials';
}

/** Fiyat/stok güncelleme (updatePriceAndInventory). */
function trendyol_price_inventory_path(string $sellerId): string {
    return '/inventory/sellers/' . rawurlencode($sellerId) . '/products/price-and-inventory';
}

/**
 * Trendyol'da fiyat/stok günceller. Gerçek yazma yapar; yalnız kullanıcı onayıyla çağır.
 * @param array<int, array{barcode:string, quantity:int|float, salePrice:float, listPrice:float}> $items
 * @param callable|null $post test için enjekte edilebilir
 * @return array{ok:bool, http:int, body:mixed, error:string}
 */
function trendyol_update_prices(string $sellerId, string $apiKey, string $apiSecret, array $items, ?callable $post = null): array {
    if ($items === []) return ['ok' => false, 'http' => 0, 'body' => null, 'error' => 'Güncellenecek ürün yok.'];
    $path = trendyol_price_inventory_path($sellerId);
    if ($post !== null) {
        return $post($sellerId, $apiKey, $apiSecret, $path, ['items' => array_values($items)]);
    }
    $headers = [];
    foreach (trendyol_auth_headers($sellerId, $apiKey, $apiSecret) as $k => $v) {
        $headers[] = "$k: $v";
    }
    $headers[] = 'Content-Type: application/json';
    $ch = curl_init(TRENDYOL_BASE_PROD . $path);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode(['items' => array_values($items)], JSON_UNESCAPED_UNICODE),
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_TIMEOUT => 60,
        CURLOPT_CONNECTTIMEOUT => 10,
    ]);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($body === false) return ['ok' => false, 'http' => 0, 'body' => null, 'error' => 'Bağlantı hatası: ' . $err];
    $decoded = json_decode((string)$body, true);
    return ['ok' => ($code >= 200 && $code < 300), 'http' => $code, 'body' => $decoded ?? $body, 'error' => $code >= 300 ? ('HTTP ' . $code) : ''];
}
