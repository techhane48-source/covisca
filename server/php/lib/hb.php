<?php
declare(strict_types=1);

/*
 * covisca — Hepsiburada MPOP (Merchant API) istemcisi.
 * Kaynak: https://developers.hepsiburada.com
 * Kimlik: HB Satıcı Paneli → Entegrasyon → Entegratör Bilgileri (sellerId, apiKey, apiSecret)
 * Güvenlik: Basic Auth + User-Agent "{sellerId} - SelfIntegration".
 */

const HB_BASE_PROD = 'https://mpop.hepsiburada.com';
const HB_BASE_STAGE = 'https://mpop-test.hepsiburada.com';

/** @return array<string,string> */
function hb_auth_headers(string $sellerId, string $apiKey, string $apiSecret): array {
    return [
        'Authorization' => 'Basic ' . base64_encode($apiKey . ':' . $apiSecret),
        'User-Agent' => $sellerId . ' - SelfIntegration',
        'Accept' => 'application/json',
    ];
}

/**
 * @return array{ok:bool, http:int, body:mixed, error:string}
 */
function hb_get(string $base, string $sellerId, string $apiKey, string $apiSecret, string $path, array $query = []): array {
    $url = $base . $path;
    if ($query) {
        $url .= '?' . http_build_query($query);
    }
    $headers = [];
    foreach (hb_auth_headers($sellerId, $apiKey, $apiSecret) as $k => $v) {
        $headers[] = "$k: $v";
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_CONNECTTIMEOUT => 10,
    ]);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = curl_error($ch);
    curl_close($ch);

    if ($body === false) {
        return ['ok' => false, 'http' => 0, 'body' => null, 'error' => 'Bağlantı hatası: ' . $err];
    }
    $decoded = json_decode($body, true);
    return ['ok' => ($code >= 200 && $code < 300), 'http' => $code, 'body' => $decoded ?? $body, 'error' => ''];
}

function hb_test_connection(string $sellerId, string $apiKey, string $apiSecret, string $base = HB_BASE_PROD): array {
    $r = hb_get($base, $sellerId, $apiKey, $apiSecret, hb_products_path($sellerId), ['offset' => '0', 'limit' => '1']);
    if ($r['http'] === 200) return ['ok' => true];
    if ($r['http'] === 401) {
        return ['ok' => false, 'error' => 'Kimlik bilgileri hatalı (401). Kullanıcı adı / şifre ve satıcı numarasını kontrol edin.'];
    }
    return ['ok' => false, 'error' => (is_string($r['body']) ? $r['body'] : json_encode($r['body'])) . ' (HTTP ' . $r['http'] . ')'];
}

function hb_products_path(string $sellerId): string {
    return '/product/api/products/merchantid/' . rawurlencode($sellerId);
}
function hb_orders_path(string $sellerId): string {
    return '/orders/api/orders/merchantid/' . rawurlencode($sellerId);
}
