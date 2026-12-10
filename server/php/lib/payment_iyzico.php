<?php
declare(strict_types=1);

/*
 * covisca — iyzico sağlayıcı adaptörü.
 *
 * Kaynak: docs.iyzico.com (Abonelik + Webhook)
 *   POST /v2/subscription/checkoutform/initialize   → token + checkoutFormContent
 *   GET  /v2/subscription/checkoutform/{token}      → abonelik sonucu
 *   Webhook imza: X-IYZ-SIGNATURE-V3 = HMAC-SHA256(secretKey, mesaj) / hex
 *     Abonelik: merchantId + secretKey + eventType + subscriptionRef + orderRef + customerRef
 *     HPP     : secretKey + eventType + iyziPaymentId + token + conversationId + status
 *     Direkt  : secretKey + eventType + paymentId + conversationId + status
 *
 * Not: Bu adaptör canlı anahtarlarla test EDİLMEDİ (anahtar yok). Sandbox'ta
 * doğrulanana kadar "yapılandırıldı" sayılmaz.
 */

require_once __DIR__ . '/payment.php';

final class IyzicoPaymentProvider implements CoviscaPaymentProvider {
    public function code(): string { return 'iyzico'; }

    public function isConfigured(): bool {
        return covisca_env('IYZICO_API_KEY', '') !== ''
            && covisca_env('IYZICO_SECRET_KEY', '') !== ''
            && covisca_env('IYZICO_MERCHANT_ID', '') !== '';
    }

    private function base(): string {
        return rtrim(covisca_env('IYZICO_BASE_URL', 'https://sandbox-api.iyzipay.com'), '/');
    }

    /** IYZWSv2 yetkilendirme başlığı (resmî yöntem). */
    private function authHeader(): string {
        $apiKey = covisca_env('IYZICO_API_KEY', '');
        $secret = covisca_env('IYZICO_SECRET_KEY', '');
        $random = bin2hex(random_bytes(8));
        $signature = hash_hmac('sha256', $apiKey . $random . $secret, $secret);
        return 'IYZWSv2 ' . base64_encode('apiKey:' . $apiKey . '&randomKey:' . $random . '&signature:' . $signature);
    }

    /** @return array{http:int, body:array|string} */
    private function request(string $method, string $path, ?array $payload = null): array {
        $ch = curl_init($this->base() . $path);
        $headers = [
            'Authorization: ' . $this->authHeader(),
            'Accept: application/json',
            'Content-Type: application/json',
            'x-li-format: json',
        ];
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 45,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ];
        if ($method === 'POST') {
            $opts[CURLOPT_POST] = true;
            $opts[CURLOPT_POSTFIELDS] = json_encode($payload ?? [], JSON_UNESCAPED_UNICODE);
        }
        curl_setopt_array($ch, $opts);
        $raw = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($raw === false) return ['http' => 0, 'body' => ['error' => $err]];
        $decoded = json_decode((string)$raw, true);
        return ['http' => $code, 'body' => is_array($decoded) ? $decoded : (string)$raw];
    }

    public function createCheckout(array $checkout, array $context): array {
        if (!$this->isConfigured()) {
            return ['ok' => false, 'error' => 'iyzico yapılandırılmadı (IYZICO_API_KEY / SECRET / MERCHANT_ID).'];
        }
        $plan = $context['plan'] ?? [];
        $profile = $context['profile'] ?? [];
        $pricingRef = (string)($plan['provider_plan_ref'] ?? '');
        if ($pricingRef === '') {
            return ['ok' => false, 'error' => 'Bu paket için iyzico ödeme planı referansı tanımlı değil.'];
        }
        if (empty($profile['identity_number']) || empty($profile['gsm'])) {
            return ['ok' => false, 'error' => 'Fatura için kimlik ve telefon bilgisi gerekli.'];
        }

        $payload = [
            'locale' => 'tr',
            'callbackUrl' => (string)($context['callback_url'] ?? ''),
            'pricingPlanReferenceCode' => $pricingRef,
            'subscriptionInitialStatus' => 'ACTIVE',
            'conversationId' => (string)$checkout['token'],
            'customer' => [
                'name' => (string)($profile['name'] ?? ''),
                'surname' => (string)($profile['surname'] ?? ''),
                'email' => (string)($profile['email'] ?? ''),
                'gsmNumber' => (string)($profile['gsm'] ?? ''),
                'identityNumber' => (string)($profile['identity_number'] ?? ''),
                'billingAddress' => [
                    'address' => (string)($profile['address'] ?? ''),
                    'contactName' => trim((string)($profile['name'] ?? '') . ' ' . (string)($profile['surname'] ?? '')),
                    'city' => (string)($profile['city'] ?? ''),
                    'country' => (string)($profile['country'] ?? 'Türkiye'),
                ],
            ],
        ];

        $r = $this->request('POST', '/v2/subscription/checkoutform/initialize', $payload);
        $body = is_array($r['body']) ? $r['body'] : [];
        if (($body['status'] ?? '') !== 'success') {
            return ['ok' => false, 'error' => (string)($body['errorMessage'] ?? ('iyzico hatası (HTTP ' . $r['http'] . ')')), 'raw' => $r['body']];
        }

        return [
            'ok' => true,
            'token' => (string)($body['token'] ?? ''),
            'html' => (string)($body['checkoutFormContent'] ?? ''),
            'redirect_url' => null,
            'provider_ref' => (string)($body['token'] ?? ''),
            'raw' => $body,
        ];
    }

    public function verifyPayment(string $token): array {
        if (!$this->isConfigured()) return ['ok' => false, 'error' => 'iyzico yapılandırılmadı.'];
        $r = $this->request('GET', '/v2/subscription/checkoutform/' . rawurlencode($token));
        $body = is_array($r['body']) ? $r['body'] : [];
        if (($body['status'] ?? '') !== 'success') {
            return ['ok' => true, 'status' => 'failure', 'error' => (string)($body['errorMessage'] ?? 'Doğrulanamadı'), 'raw' => $r['body']];
        }
        $data = (array)($body['data'] ?? []);
        $subStatus = strtoupper((string)($data['subscriptionStatus'] ?? ''));
        return [
            'ok' => true,
            'status' => $subStatus === 'ACTIVE' ? 'success' : ($subStatus === 'PENDING' ? 'pending' : 'failure'),
            'provider_payment_id' => (string)($data['referenceCode'] ?? ''),
            'subscription_ref' => (string)($data['referenceCode'] ?? ''),
            'currency' => 'TRY',
            'raw' => $body,
        ];
    }

    public function refund(string $providerPaymentId, float $amount, string $reason): array {
        // iyzico abonelik iadeleri panel/özel servis üzerinden yürür.
        return [
            'ok' => false,
            'error' => 'iyzico abonelik iadesi otomatik değil; kayıt oluşturuldu, panelden tamamlanmalı.',
        ];
    }

    public function verifyWebhook(array $headers, string $rawBody): array {
        $secret = covisca_env('IYZICO_SECRET_KEY', '');
        if ($secret === '') return ['ok' => false, 'error' => 'IYZICO_SECRET_KEY tanımlı değil.'];
        $given = strtolower((string)($headers['x-iyz-signature-v3'] ?? ''));
        if ($given === '') return ['ok' => false, 'error' => 'X-IYZ-SIGNATURE-V3 başlığı yok.'];

        $data = json_decode($rawBody, true);
        if (!is_array($data)) return ['ok' => false, 'error' => 'Geçersiz JSON gövde.'];

        $eventType = (string)($data['iyziEventType'] ?? '');
        if ($eventType === '') return ['ok' => false, 'error' => 'iyziEventType yok.'];

        if (str_starts_with($eventType, 'subscription.')) {
            $merchantId = covisca_env('IYZICO_MERCHANT_ID', '');
            $msg = $merchantId . $secret . $eventType
                . (string)($data['subscriptionReferenceCode'] ?? '')
                . (string)($data['orderReferenceCode'] ?? '')
                . (string)($data['customerReferenceCode'] ?? '');
            $eventId = (string)($data['orderReferenceCode'] ?? $data['iyziReferenceCode'] ?? '');
        } elseif (isset($data['token'])) {
            $msg = $secret . $eventType
                . (string)($data['iyziPaymentId'] ?? '')
                . (string)($data['token'] ?? '')
                . (string)($data['paymentConversationId'] ?? '')
                . (string)($data['status'] ?? '');
            $eventId = (string)($data['iyziReferenceCode'] ?? $data['token']);
        } else {
            $msg = $secret . $eventType
                . (string)($data['paymentId'] ?? '')
                . (string)($data['paymentConversationId'] ?? '')
                . (string)($data['status'] ?? '');
            $eventId = (string)($data['iyziReferenceCode'] ?? $data['paymentId']);
        }

        $expected = hash_hmac('sha256', $msg, $secret);
        if (!hash_equals($expected, $given)) {
            return ['ok' => false, 'error' => 'Webhook imzası geçersiz.'];
        }

        return ['ok' => true, 'event_id' => $eventId, 'type' => $eventType, 'data' => $data];
    }
}
