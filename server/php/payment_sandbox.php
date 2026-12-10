<?php
declare(strict_types=1);

/*
 * covisca — iyzico sandbox hazırlık / güvenli doğrulama aracı.
 *
 *   php payment_sandbox.php check
 *       → anahtar, sandbox URL, plan provider_plan_ref ve provider seçimi raporu (gerçek ödeme YAPMAZ)
 *
 *   php payment_sandbox.php signature-selftest
 *       → yapılandırılmış secret ile sentetik webhook imza doğrulaması (ağ çağrısı yok)
 *
 * Bu araç canlı kart/ödeme oluşturmaz. Gerçek sandbox senaryoları (ilk ödeme, yenileme,
 * iptal, iade, başarısız ödeme, gecikmeli webhook) iyzico anahtarları + plan referansları
 * sağlandıktan sonra tarayıcı/iyzico paneli üzerinden yürütülmelidir.
 */

if (PHP_SAPI !== 'cli') { http_response_code(403); exit("Bu betik yalnızca komut satırından çalıştırılabilir.\n"); }

require_once __DIR__ . '/lib/crypto.php';
require_once __DIR__ . '/lib/env.php';
require_once __DIR__ . '/lib/db.php';
require_once __DIR__ . '/lib/payment.php';
require_once __DIR__ . '/lib/payment_iyzico.php';

$db = covisca_db();
$cmd = $argv[1] ?? 'check';

function ps_env(string $k, string $d = ''): string {
    return function_exists('covisca_env') ? covisca_env($k, $d) : (string)(getenv($k) ?: $d);
}

if ($cmd === 'check') {
    $provider = strtolower(ps_env('PAYMENT_PROVIDER', 'mock'));
    $apiKey = ps_env('IYZICO_API_KEY');
    $secret = ps_env('IYZICO_SECRET_KEY');
    $merchant = ps_env('IYZICO_MERCHANT_ID');
    $base = ps_env('IYZICO_BASE_URL', 'https://sandbox-api.iyzipay.com');
    $isSandbox = stripos($base, 'sandbox') !== false;
    $plans = $db->query('SELECT code, provider_plan_ref FROM plans WHERE is_public = 1 ORDER BY sort_order, id')->fetchAll(PDO::FETCH_ASSOC);
    $missingRefs = [];
    foreach ($plans as $p) {
        if (trim((string)($p['provider_plan_ref'] ?? '')) === '') $missingRefs[] = (string)$p['code'];
    }
    $ready = $provider === 'iyzico'
        && $apiKey !== '' && $secret !== '' && $merchant !== ''
        && $isSandbox
        && $missingRefs === [];
    echo json_encode([
        'ready_for_real_sandbox' => $ready,
        'payment_provider' => $provider,
        'keys_present' => ['api_key' => $apiKey !== '', 'secret_key' => $secret !== '', 'merchant_id' => $merchant !== ''],
        'base_url_sandbox' => $isSandbox,
        'base_url' => $base,
        'public_plans' => array_map(static fn(array $p): array => [
            'code' => (string)$p['code'],
            'provider_plan_ref_present' => trim((string)($p['provider_plan_ref'] ?? '')) !== '',
        ], $plans),
        'plans_missing_provider_ref' => $missingRefs,
        'blocked_reason' => $ready ? null : 'iyzico anahtarları / sandbox URL / plan provider_plan_ref eksik veya PAYMENT_PROVIDER=iyzico değil',
        'note' => 'Bu kontrol gerçek ödeme yapmaz; mock sonuçları gerçek sağlayıcı testi sayılmaz.',
    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n";
    exit($ready ? 0 : 3);
}

if ($cmd === 'signature-selftest') {
    if (ps_env('IYZICO_SECRET_KEY') === '' || ps_env('IYZICO_MERCHANT_ID') === '') {
        echo json_encode(['ok' => false, 'error' => 'IYZICO_SECRET_KEY / MERCHANT_ID yok'], JSON_UNESCAPED_UNICODE), "\n";
        exit(3);
    }
    $secret = ps_env('IYZICO_SECRET_KEY');
    $merchant = ps_env('IYZICO_MERCHANT_ID');
    $payload = [
        'orderReferenceCode' => 'selftest-order',
        'customerReferenceCode' => 'selftest-customer',
        'subscriptionReferenceCode' => 'selftest-sub',
        'iyziEventType' => 'subscription.order.success',
        'iyziReferenceCode' => 'selftest-ref',
        'iyziEventTime' => time() * 1000,
    ];
    $body = json_encode($payload);
    $msg = $merchant . $secret . 'subscription.order.success' . 'selftest-sub' . 'selftest-order' . 'selftest-customer';
    $sig = hash_hmac('sha256', $msg, $secret);
    $provider = new IyzicoPaymentProvider();
    $v = $provider->verifyWebhook(['x-iyz-signature-v3' => $sig], $body);
    echo json_encode(['ok' => !empty($v['ok']), 'event_id' => $v['event_id'] ?? null, 'synthetic' => true], JSON_UNESCAPED_UNICODE), "\n";
    exit(!empty($v['ok']) ? 0 : 1);
}

fwrite(STDERR, "Kullanım: php payment_sandbox.php check | signature-selftest\n");
exit(2);
