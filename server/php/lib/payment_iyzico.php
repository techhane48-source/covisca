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

    public function base(): string {
        return rtrim(covisca_env('IYZICO_BASE_URL', 'https://sandbox-api.iyzipay.com'), '/');
    }

    /** IYZWSv2 yetkilendirme başlığı (resmî HMACSHA256 yöntemi): imza = HMACSHA256(randomKey + uri.path + body, secretKey). */
    private function authHeader(string $uriPath, string $body = ''): string {
        $apiKey = covisca_env('IYZICO_API_KEY', '');
        $secret = covisca_env('IYZICO_SECRET_KEY', '');
        // randomKey: tarih tabanlı + rastgele ek (yalnızca alfanumerik olmalı)
        $random = str_replace('.', '', (string)microtime(true)) . random_int(1000, 9999);
        $encryptedData = hash_hmac('sha256', $random . $uriPath . $body, $secret);
        $authStr = 'apiKey:' . $apiKey . '&randomKey:' . $random . '&signature:' . $encryptedData;
        return 'IYZWSv2 ' . base64_encode($authStr);
    }

    /** @return array{http:int, body:array|string} */
    private function request(string $method, string $path, ?array $payload = null): array {
        $bodyJson = '';
        $ch = curl_init($this->base() . $path);
        $headers = [
            'Authorization: ' . $this->authHeader($path, $payload !== null ? json_encode($payload, JSON_UNESCAPED_UNICODE) : ''),
            'Accept: application/json',
            'Content-Type: application/json',
            'x-iyzi-rnd: ' . time() . '000',
        ];
        if ($payload !== null) {
            $bodyJson = json_encode($payload, JSON_UNESCAPED_UNICODE);
            $headers[] = 'Content-Length: ' . strlen($bodyJson);
        }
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
            $opts[CURLOPT_POSTFIELDS] = $bodyJson;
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

        // Kuponlu/özel fiyat: sağlayıcı formu Covisca'daki kesin tutarla eşleşmeli.
        $period = (string)($context['period'] ?? 'monthly');
        $listAmount = round((float)($plan[$period === 'yearly' ? 'price_yearly' : 'price_monthly'] ?? 0), 2);
        $payAmount = round((float)($checkout['amount'] ?? 0), 2);
        if ($payAmount > 0 && abs($payAmount - $listAmount) > 0.005) {
            $resolved = $this->resolveDiscountedPlan($pricingRef, $payAmount, $period);
            if (empty($resolved['ok'])) {
                return ['ok' => false, 'error' => (string)($resolved['error'] ?? 'İndirimli fiyat planı çözümlenemedi.'), 'raw' => $resolved['raw'] ?? null];
            }
            $pricingRef = (string)$resolved['reference'];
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

    /**
     * TEK SEFERLİK ödeme (manuel yenileme modeli): standart checkout form.
     * iyzico Abonelik ürününe ihtiyaç yoktur; tutar = Covisca Ön Bilgilendirme tutarı.
     */
    public function createOneTimeCheckout(array $checkout, array $context): array {
        if (!$this->isConfigured()) {
            return ['ok' => false, 'error' => 'iyzico yapılandırılmadı (IYZICO_API_KEY / SECRET / MERCHANT_ID).'];
        }
        $plan = $context['plan'] ?? [];
        $profile = $context['profile'] ?? [];
        if (empty($profile['identity_number']) || empty($profile['gsm'])) {
            return ['ok' => false, 'error' => 'Fatura için kimlik ve telefon bilgisi gerekli.'];
        }
        $amount = round((float)($checkout['amount'] ?? 0), 2);
        if ($amount <= 0) return ['ok' => false, 'error' => 'Tutar geçersiz.'];
        $token = (string)($checkout['token'] ?? '');
        $periodLabel = (string)($context['period'] ?? 'monthly') === 'yearly' ? '1 yıl' : '1 ay';
        $nameParts = preg_split('/\s+/u', trim((string)($profile['name'] ?? '')) ?: 'Covisca') ?: ['Covisca'];
        $firstName = array_shift($nameParts);
        $lastName = trim(implode(' ', $nameParts)) ?: 'Müşteri';

        $payload = [
            'locale' => 'tr',
            'conversationId' => $token,
            'price' => $amount,
            'paidPrice' => $amount,
            'currency' => (string)($checkout['currency'] ?? 'TRY'),
            'basketId' => $token,
            'paymentGroup' => 'SUBSCRIPTION',
            'paymentChannel' => 'WEB',
            'installment' => 1,
            'billingAddress' => [
                'address' => (string)($profile['address'] ?? ''),
                'contactName' => trim((string)($profile['name'] ?? '') . ' ' . (string)($profile['surname'] ?? '')),
                'city' => (string)($profile['city'] ?? 'İstanbul'),
                'country' => (string)($profile['country'] ?? 'Türkiye'),
                'zipCode' => '34920',
            ],
            'shippingAddress' => [
                'address' => (string)($profile['address'] ?? ''),
                'contactName' => trim((string)($profile['name'] ?? '') . ' ' . (string)($profile['surname'] ?? '')),
                'city' => (string)($profile['city'] ?? 'İstanbul'),
                'country' => (string)($profile['country'] ?? 'Türkiye'),
                'zipCode' => '34920',
            ],
            'buyer' => [
                'id' => (string)($profile['user_id'] ?? ''),
                'name' => (string)$firstName,
                'surname' => (string)$lastName,
                'email' => (string)($profile['email'] ?? ''),
                'ip' => (string)($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'),
                'gsmNumber' => (string)($profile['gsm'] ?? ''),
                'identityNumber' => (string)($profile['identity_number'] ?? ''),
                'city' => (string)($profile['city'] ?? 'İstanbul'),
                'country' => (string)($profile['country'] ?? 'Türkiye'),
                'address' => (string)($profile['address'] ?? ''),
                'registrationAddress' => (string)($profile['address'] ?? ''),
                'zipCode' => '34920',
                'registrationDate' => gmdate('Y-m-d H:i:s', time() - 86400 * 30),
                'lastLoginDate' => gmdate('Y-m-d H:i:s'),
            ],
            'basketItems' => [[
                'id' => (string)($plan['code'] ?? 'plan'),
                'name' => 'Covisca ' . (string)($plan['name'] ?? 'Paket') . ' (' . $periodLabel . ')',
                'category1' => 'Yazılım Hizmeti',
                'category2' => 'Abonelik',
                'itemType' => 'VIRTUAL',
                'price' => $amount,
            ]],
            'callbackUrl' => (string)($context['callback_url'] ?? ''),
            'enabledInstallments' => [1, 3, 6, 9, 12],
        ];
        $r = $this->request('POST', '/payment/iyzipos/checkoutform/initialize/auth/ecom', $payload);
        $body = is_array($r['body']) ? $r['body'] : [];
        if (($body['status'] ?? '') !== 'success') {
            return ['ok' => false, 'error' => (string)($body['errorMessage'] ?? ('iyzico hatası (HTTP ' . $r['http'] . ')')), 'raw' => $r['body']];
        }
        return [
            'ok' => true,
            'token' => (string)($body['token'] ?? ''),
            'html' => (string)($body['checkoutFormContent'] ?? ''),
            'provider_ref' => (string)($body['token'] ?? ''),
            'raw' => $body,
        ];
    }

    /** Tek seferlik ödemenin sonucunu sorgular (callback/webhook bağımsız kaynak).
     *  $conversationId: form başlatılırken gönderilen checkout token'ı (aynısı geri dönmeli). */
    public function retrieveOneTime(string $token, string $conversationId = ''): array {
        $payload = ['locale' => 'tr', 'conversationId' => $conversationId !== '' ? $conversationId : 'cf-sonuc', 'token' => $token];
        $r = $this->request('POST', '/payment/iyzipos/checkoutform/auth/retrieve', $payload);
        $body = is_array($r['body']) ? $r['body'] : [];
        return [
            'ok' => is_array($body) && ($body['status'] ?? '') === 'success',
            'paymentStatus' => (string)($body['paymentStatus'] ?? ''),
            'paymentId' => (string)($body['paymentId'] ?? ''),
            'paidPrice' => (float)($body['paidPrice'] ?? 0),
            'currency' => (string)($body['currency'] ?? 'TRY'),
            'raw' => $body,
        ];
    }

    /**
     * İndirimli tutar için aynı üründe fiyatı birebir eşit olan fiyat planını bulur;
     * yoksa oluşturur (GET ürün planları → POST yeni plan). Sonuç: iyzico formundaki
     * tutar = Covisca Ön Bilgilendirme tutarı.
     */
    private function resolveDiscountedPlan(string $pricingRef, float $amount, string $period): array {
        $detail = $this->request('GET', '/v2/subscription/pricing-plans/' . rawurlencode($pricingRef));
        $body = is_array($detail['body']) ? $detail['body'] : [];
        $productRef = (string)($body['data']['productReferenceCode'] ?? '');
        if ($detail['http'] !== 200 || $productRef === '') {
            return ['ok' => false, 'error' => 'Fiyat planı ürünü çözümlenemedi.', 'raw' => $body];
        }
        $interval = $period === 'yearly' ? 'YEARLY' : 'MONTHLY';
        $list = $this->request('GET', '/v2/subscription/products/' . rawurlencode($productRef) . '/pricing-plans?page=0&count=100');
        $lbody = is_array($list['body']) ? $list['body'] : [];
        foreach ((array)($lbody['data']['items'] ?? []) as $pl) {
            if ((string)($pl['paymentInterval'] ?? '') === $interval
                && abs((float)($pl['price'] ?? 0) - $amount) < 0.005
                && (string)($pl['currencyCode'] ?? 'TRY') === 'TRY') {
                return ['ok' => true, 'reference' => (string)($pl['referenceCode'] ?? '')];
            }
        }
        // Resmî şema zorunlu alanlar: name, price, currencyCode, paymentInterval, planPaymentType.
        $create = $this->request('POST', '/v2/subscription/products/' . rawurlencode($productRef) . '/pricing-plans', [
            'locale' => 'tr',
            'name' => 'covisca-discounted-' . number_format($amount, 2, '', ''),
            'price' => $amount,
            'currencyCode' => 'TRY',
            'paymentInterval' => $interval,
            'paymentIntervalCount' => 1,
            'planPaymentType' => 'RECURRING',
            'recurrenceCount' => 0,
            'trialPeriodDays' => 0,
        ]);
        $cbody = is_array($create['body']) ? $create['body'] : [];
        $ref = (string)($cbody['data']['referenceCode'] ?? '');
        if ($create['http'] >= 200 && $create['http'] < 300 && $ref !== '') {
            return ['ok' => true, 'reference' => $ref];
        }
        return ['ok' => false, 'error' => (string)($cbody['errorMessage'] ?? 'İndirimli plan oluşturulamadı.'), 'raw' => $cbody];
    }

    /**
     * Panelden iptal → iyzico abonelik iptali (sonraki tahsilatı durdurur).
     * Sonuç sağlayıcıdan doğrulanır ve abonelik olayına işlenir.
     */
    public function cancelSubscription(string $subscriptionRef): array {
        if (!$this->isConfigured()) return ['ok' => false, 'error' => 'iyzico yapılandırılmadı.'];
        $r = $this->request('POST', '/v2/subscription/subscriptions/' . rawurlencode($subscriptionRef) . '/cancel', ['locale' => 'tr']);
        $body = is_array($r['body']) ? $r['body'] : [];
        // Başarı: HTTP 2xx VE status:success BİRLİKTE zorunlu (200+failure = başarısız).
        $ok = ($r['http'] >= 200 && $r['http'] < 300) && (($body['status'] ?? '') === 'success');
        return ['ok' => $ok, 'http' => $r['http'], 'raw' => $body];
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
