<?php
declare(strict_types=1);

/*
 * covisca — ödeme sağlayıcısı soyutlaması.
 *
 * Amaç: iyzico bugün, PayTR yarın. İş mantığı (billing.php) yalnızca bu arayüzü tanır.
 * Kart bilgisi Covisca'ya girmez; sağlayıcının barındırılan formu kullanılır.
 *
 * Ortam değişkenleri:
 *   PAYMENT_PROVIDER=mock|iyzico        (varsayılan: mock)
 *   PAYMENT_MOCK_ENABLED=1              (mock yalnız açıkça etkinse)
 *   PAYMENT_MOCK_SECRET=...
 *   IYZICO_API_KEY / IYZICO_SECRET_KEY / IYZICO_MERCHANT_ID
 *   IYZICO_BASE_URL=https://sandbox-api.iyzipay.com  (canlı: https://api.iyzipay.com)
 */

require_once __DIR__ . '/env.php';

interface CoviscaPaymentProvider {
    public function code(): string;
    public function isConfigured(): bool;

    /**
     * Barındırılan ödeme formu oluşturur. Kart verisi ALINMAZ.
     * @param array $checkout payment_checkouts satırı
     * @param array $context  ['user'=>[], 'plan'=>[], 'callback_url'=>string]
     * @return array{ok:bool, token?:string, redirect_url?:string, html?:string, provider_ref?:string, error?:string, raw?:mixed}
     */
    public function createCheckout(array $checkout, array $context): array;

    /**
     * Ödeme sonucunu SUNUCU tarafında doğrular (tarayıcıya güvenilmez).
     * @return array{ok:bool, status?:string, provider_payment_id?:string, amount?:float, currency?:string, subscription_ref?:string, raw?:mixed, error?:string}
     */
    public function verifyPayment(string $token): array;

    /**
     * @return array{ok:bool, provider_ref?:string, raw?:mixed, error?:string}
     */
    public function refund(string $providerPaymentId, float $amount, string $reason): array;

    /**
     * Webhook imzasını resmî algoritmaya göre doğrular.
     * @param array<string,string> $headers küçük harfe indirgenmiş başlıklar
     * @return array{ok:bool, event_id?:string, type?:string, data?:array, error?:string}
     */
    public function verifyWebhook(array $headers, string $rawBody): array;
}

/** Seçili sağlayıcı (kod başına önbellek; ortam değişkeni değişirse sağlayıcı da değişir). */
function payment_provider(): CoviscaPaymentProvider {
    static $cache = [];
    $code = strtolower(covisca_env('PAYMENT_PROVIDER', 'mock'));
    if (!isset($cache[$code])) {
        if ($code === 'iyzico') {
            require_once __DIR__ . '/payment_iyzico.php';
            $cache[$code] = new IyzicoPaymentProvider();
        } else {
            require_once __DIR__ . '/payment_mock.php';
            $cache[$code] = new MockPaymentProvider();
        }
    }
    return $cache[$code];
}

/** Sağlayıcı hazır mı? (mock için açık izin gerekir) */
function payment_ready(): bool {
    return payment_provider()->isConfigured();
}

/** Başlıkları normalize eder (X-IYZ-SIGNATURE-V3 → x-iyz-signature-v3). */
function payment_headers(): array {
    $out = [];
    foreach ($_SERVER as $k => $v) {
        if (str_starts_with($k, 'HTTP_')) {
            $name = strtolower(str_replace('_', '-', substr($k, 5)));
            $out[$name] = (string)$v;
        }
    }
    if (isset($_SERVER['CONTENT_TYPE'])) $out['content-type'] = (string)$_SERVER['CONTENT_TYPE'];
    return $out;
}

/** Tutar/para birimi doğrulaması (kuruş toleransı). */
function payment_amount_matches(float $expected, float $actual, string $currencyExpected, string $currencyActual): bool {
    if (strtoupper($currencyExpected) !== strtoupper($currencyActual)) return false;
    return abs($expected - $actual) < 0.011;
}

/** Benzersiz işlem referansı. */
function payment_ref(string $prefix = 'cvs'): string {
    return $prefix . '_' . gmdate('Ymd') . '_' . bin2hex(random_bytes(8));
}
