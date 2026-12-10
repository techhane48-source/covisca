<?php
declare(strict_types=1);

/*
 * covisca — MOCK ödeme sağlayıcısı (yalnız test/geliştirme).
 * Gerçek kart çekmez. PAYMENT_MOCK_ENABLED=1 değilse kullanılamaz.
 */

require_once __DIR__ . '/payment.php';

final class MockPaymentProvider implements CoviscaPaymentProvider {
    public function code(): string { return 'mock'; }

    public function isConfigured(): bool {
        return covisca_env_bool('PAYMENT_MOCK_ENABLED', false);
    }

    public function createCheckout(array $checkout, array $context): array {
        if (!$this->isConfigured()) {
            return ['ok' => false, 'error' => 'Mock ödeme sağlayıcısı kapalı (PAYMENT_MOCK_ENABLED).'];
        }
        $token = (string)$checkout['token'];
        return [
            'ok' => true,
            'token' => $token,
            'redirect_url' => covisca_app_url() . '/odeme/mock?token=' . urlencode($token),
            'provider_ref' => 'mock_' . $token,
        ];
    }

    public function verifyPayment(string $token): array {
        // Mock akışında sonuç, /odeme/mock formundan billing'e iletilir.
        return ['ok' => false, 'status' => 'pending', 'error' => 'Mock sağlayıcıda doğrulama sunucu içi tamamlanır.'];
    }

    public function refund(string $providerPaymentId, float $amount, string $reason): array {
        if (!$this->isConfigured()) return ['ok' => false, 'error' => 'Mock sağlayıcı kapalı.'];
        return ['ok' => true, 'provider_ref' => 'mockref_' . bin2hex(random_bytes(6))];
    }

    /** Test webhook imzası: HMAC-SHA256(body, PAYMENT_MOCK_SECRET). */
    public function verifyWebhook(array $headers, string $rawBody): array {
        $secret = covisca_env('PAYMENT_MOCK_SECRET', '');
        if ($secret === '') return ['ok' => false, 'error' => 'PAYMENT_MOCK_SECRET tanımlı değil.'];
        $given = (string)($headers['x-mock-signature'] ?? '');
        $expected = hash_hmac('sha256', $rawBody, $secret);
        if ($given === '' || !hash_equals($expected, strtolower($given))) {
            return ['ok' => false, 'error' => 'Mock imza geçersiz.'];
        }
        $data = json_decode($rawBody, true);
        if (!is_array($data)) return ['ok' => false, 'error' => 'Geçersiz JSON.'];
        $eventId = (string)($data['event_id'] ?? '');
        if ($eventId === '') return ['ok' => false, 'error' => 'event_id yok.'];
        return [
            'ok' => true,
            'event_id' => $eventId,
            'type' => (string)($data['type'] ?? ''),
            'data' => $data,
        ];
    }
}
