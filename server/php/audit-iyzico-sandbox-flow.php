<?php
declare(strict_types=1);

/*
 * covisca — İZOLE iyzico SANDBOX AKIŞI (sahte sandbox sunucusu, gerçek adaptör + gerçek motor).
 *
 *   php audit-iyzico-sandbox-flow.php
 *
 * Nasıl çalışır:
 *   - IYZICO_BASE_URL → 127.0.0.1'de koşan SAHTE sandbox (iyzico API sözleşmesi:
 *     checkoutform/initialize, checkoutform/{token}, pricing-plans, cancel, webhook).
 *   - Gerçek IyzicoPaymentProvider kodu (auth başlığı, resolveDiscountedPlan, cancelSubscription,
 *     verifyWebhook imzası) canlı API'ye GİTMEZEN aynı yolları sahte sunucuda kullanır.
 *   - İzolasyon: COVISCA_DATA_DIR temp; PAYMENT_MOCK kapalı; CANLİ iyzico adresine istek YOK.
 *
 * Provalar:
 *   P1) Kuponlu kesin tutar = sağlayıcı formu tutarı (indirimli fiyat planı çözümü üzerinden).
 *   P2) Covisca panelinden iptal → iyzico cancelSubscription → sonraki tahsilat DURUR
 *       (sahte sandbox zamanlayıcısı iptal edilmiş abonelik için çekim üretmez).
 *   - iyzico_sandbox_verified bayrağı bu akışta SET EDİLMEZ; iki prova gerçek sandbox'ta da
 *     geçtikten sonra admin /admin/kurucu üzerinden işaretlenir. Çıktıda bu açıkça belirtilir.
 *   - CANLİ ödeme kapısı: canlı adres + doğrulama yok → kapalı (ayrı kontrol).
 */

if (PHP_SAPI !== 'cli') { http_response_code(403); exit("Yalnızca CLI.\n"); }

$passed = 0; $failed = 0;
function ok(string $l, bool $c, string $d = ''): void {
    global $passed, $failed;
    if ($c) { $passed++; echo "  ✔ {$l}\n"; }
    else { $failed++; echo "  ✗ {$l}" . ($d !== '' ? " — {$d}" : '') . "\n"; }
}
function check(string $l, string $a, string $e): void {
    global $passed, $failed;
    if ($a === $e) { $passed++; echo "  ✔ {$l}\n"; }
    else { $failed++; echo "  ✗ {$l}: beklenen \"{$e}\", alınan \"{$a}\"\n"; }
}

$dataDir = sys_get_temp_dir() . '/covisca-iyz-' . bin2hex(random_bytes(6));
$stateFile = $dataDir . '/iyzico-state.json';
@mkdir($dataDir, 0700, true);
putenv('COVISCA_DATA_DIR=' . $dataDir);
putenv('SMTP_HOST=');
putenv('PAYMENT_PROVIDER=iyzico');
putenv('PAYMENT_MOCK_ENABLED=0');
putenv('APP_URL=http://127.0.0.1:8026');
$IYZ_PORT = 8027;
$IYZ_BASE = "http://127.0.0.1:{$IYZ_PORT}";
putenv('IYZICO_BASE_URL=' . $IYZ_BASE);
putenv('IYZICO_API_KEY=sbx-key');
putenv('IYZICO_SECRET_KEY=sbx-secret');
putenv('IYZICO_MERCHANT_ID=sbx-mer');
$_ENV['COVISCA_DATA_DIR'] = $dataDir;
$_ENV['PAYMENT_PROVIDER'] = 'iyzico';
$_ENV['IYZICO_BASE_URL'] = $IYZ_BASE;

function baseApp(string $port): string { return 'http://127.0.0.1:' . $port; }

/* ---- Sahte sandbox router ---- */
$router = <<<PHP
<?php
\$stateFile = '{$stateFile}';
\$state = is_file(\$stateFile) ? json_decode((string)file_get_contents(\$stateFile), true) : [];
\$state = is_array(\$state) ? \$state : [];
\$uri = parse_url(\$_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
\$method = \$_SERVER['REQUEST_METHOD'];
\$raw = (string)file_get_contents('php://input');
\$in = json_decode(\$raw, true) ?: [];
header('Content-Type: application/json');

\$state['log'][] = \$method . ' ' . \$uri . ' ' . substr(\$raw, 0, 140);
file_put_contents(\$stateFile, json_encode(\$state, JSON_PRETTY_PRINT));
\$save = function () use (&\$state, \$stateFile) { file_put_contents(\$stateFile, json_encode(\$state, JSON_PRETTY_PRINT)); };
\$j = function (array \$d) { echo json_encode(\$d, JSON_UNESCAPED_UNICODE); exit; };

if (\$uri === '/reset') { \$state = ['plans' => [], 'forms' => [], 'subscriptions' => []]; \$save(); \$j(['ok' => true]); }

/* Plan oluşturma (indirimli fiyat) — resmî adres + zorunlu alan denetimi */
if (preg_match('#^/v2/subscription/products/([^/]+)/pricing-plans\$#', \$uri, \$m) && \$method === 'POST') {
    \$prod = \$m[1];
    foreach (['name','price','currencyCode','paymentInterval','planPaymentType'] as \$req) {
        if (!isset(\$in[\$req]) || \$in[\$req] === '' || \$in[\$req] === 0 && \$req === 'price' && false) { http_response_code(400); \$j(['status' => 'failure', 'errorMessage' => 'zorunlu alan eksik: ' . \$req]); }
    }
    if (!in_array(\$in['currencyCode'], ['TRY','USD','EUR'], true) || !in_array(\$in['paymentInterval'], ['DAILY','WEEKLY','MONTHLY','YEARLY'], true) || \$in['planPaymentType'] !== 'RECURRING') {
        http_response_code(400); \$j(['status' => 'failure', 'errorMessage' => 'geçersiz alan']);
    }
    \$ref = 'pl-' . bin2hex(random_bytes(4));
    \$state['plans'][\$ref] = [
        'referenceCode' => \$ref, 'productReferenceCode' => \$prod,
        'price' => (float)(\$in['price'] ?? 0), 'paymentInterval' => (string)(\$in['paymentInterval'] ?? 'MONTHLY'),
        'currency' => 'TRY',
    ];
    \$save();
    \$p2 = \$state['plans'][\$ref]; \$p2['currencyCode'] = 'TRY'; \$p2['planPaymentType'] = 'RECURRING';
    \$j(['status' => 'success', 'data' => \$p2]);
}

/* Plan detayı */
if (preg_match('#^/v2/subscription/pricing-plans/([^/]+)\$#', \$uri, \$m) && \$method === 'GET') {
    \$ref = \$m[1];
    if (!isset(\$state['plans'][\$ref])) { http_response_code(404); \$j(['status' => 'failure', 'errorMessage' => 'plan yok']); }
    \$j(['status' => 'success', 'data' => \$state['plans'][\$ref]]);
}

/* Ürün plan listesi */
if (preg_match('#^/v2/subscription/products/([^/]+)/pricing-plans\$#', \$uri, \$m) && \$method === 'GET') {
    \$prod = \$m[1];
    \$j(['status' => 'success', 'data' => ['items' => array_values(array_filter(\$state['plans'],
        fn(\$p) => \$p['productReferenceCode'] === \$prod)), 'totalCount' => 1]]);
}

/* Checkout form initialize */
if (\$uri === '/v2/subscription/checkoutform/initialize' && \$method === 'POST') {
    \$planRef = (string)(\$in['pricingPlanReferenceCode'] ?? '');
    \$plan = \$state['plans'][\$planRef] ?? null;
    if (\$plan === null) { http_response_code(404); \$j(['status' => 'failure', 'errorMessage' => 'plan yok']); }
    \$token = 'ckf-' . bin2hex(random_bytes(6));
    \$state['forms'][\$token] = [
        'plan_ref' => \$planRef, 'price' => \$plan['price'], 'interval' => \$plan['paymentInterval'],
        'paid' => false, 'conversationId' => (string)(\$in['conversationId'] ?? ''),
        'customer' => \$in['customer'] ?? [],
    ];
    \$save();
    \$j(['status' => 'success', 'token' => \$token, 'checkoutFormContent' => 'FORM:' . \$token,
        'formPrice' => \$plan['price'], 'formInterval' => \$plan['paymentInterval']]);
}

/* Ödeme sayfası (sahte form) */
if (preg_match('#^/pay/([^/]+)\$#', \$uri, \$m)) {
    \$t = \$m[1];
    if (!isset(\$state['forms'][\$t])) { http_response_code(404); exit('yok'); }
    if (\$method === 'GET') {
        header('Content-Type: text/html; charset=utf-8');
        echo '<html><body><h1>iyzico sandbox form</h1><p>Tutar: ' . \$state['forms'][\$t]['price'] . ' TRY</p>'
           . '<form method="post"><button name="pay" value="1">Öde</button></form></body></html>';
        exit;
    }
    \$state['forms'][\$t]['paid'] = true;
    \$subRef = 'sub-' . bin2hex(random_bytes(4));
    \$state['subscriptions'][\$subRef] = [
        'status' => 'ACTIVE', 'form_token' => \$t, 'price' => \$state['forms'][\$t]['price'],
        'interval' => \$state['forms'][\$t]['interval'], 'cancelled' => false, 'charges' => 0,
    ];
    \$save();
    header('Location: /paid/' . \$subRef); exit;
}
if (preg_match('#^/paid/([^/]+)\$#', \$uri, \$m)) { header('Content-Type: text/html; charset=utf-8'); echo 'paid ' . \$m[1]; exit; }

/* Checkoutform doğrulama */
if (preg_match('#^/v2/subscription/checkoutform/([^/]+)\$#', \$uri, \$m) && \$method === 'GET') {
    \$t = \$m[1];
    \$f = \$state['forms'][\$t] ?? null;
    if (\$f === null) { http_response_code(404); \$j(['status' => 'failure']); }
    \$subRef = null;
    foreach (\$state['subscriptions'] as \$r => \$sub) { if (\$sub['form_token'] === \$t) \$subRef = \$r; }
    \$j(['status' => 'success', 'data' => [
        'subscriptionStatus' => \$f['paid'] && \$subRef !== null ? 'ACTIVE' : 'PENDING',
        'referenceCode' => \$subRef ?? '',
    ]]);
}

/* İptal — YALNIZ resmî adres: POST /v2/subscription/subscriptions/{ref}/cancel */
if (preg_match('#^/v2/subscription/cancel/([^/]+)\$#', \$uri, \$m)) {
    /* Yanlış adres → sahte sunucu REDDEDER (canlıda da 404 olur) */
    http_response_code(404);
    \$j(['status' => 'failure', 'errorMessage' => 'yanlış iptal adresi']);
}
if (preg_match('#^/v2/subscription/subscriptions/([^/]+)/cancel\$#', \$uri, \$m) && \$method === 'POST') {
    \$ref = \$m[1];
    if (\$ref === 'cancel-200failure') {
        /* 200 + status:failure → adaptör BAŞARISIZ saymalı */
        \$j(['status' => 'failure', 'errorMessage' => 'sandbox reddetti']);
    }
    if (!isset(\$state['subscriptions'][\$ref])) { http_response_code(404); \$j(['status' => 'failure']); }
    \$state['subscriptions'][\$ref]['cancelled'] = true;
    \$save();
    \$j(['status' => 'success']);
}

/* Sahte zamanlayıcı: aktif abonelik için bir sonraki tahsilatı üretir (iptal edilmişse ÜRETMEZ) */
if (\$uri === '/dev/charge-all' && \$method === 'POST') {
    \$fired = [];
    foreach (\$state['subscriptions'] as \$ref => \$sub) {
        if (\$sub['status'] === 'ACTIVE' && empty(\$sub['cancelled'])) {
            \$sub['charges']++;
            \$state['subscriptions'][\$ref] = \$sub;
            \$fired[] = \$ref;
        }
    }
    \$save();
    \$j(['status' => 'success', 'charged' => \$fired]);
}

/* Durum (test doğrulaması) */
if (\$uri === '/dev/state') { \$j(\$state); }

http_response_code(404);
\$j(['status' => 'failure', 'errorMessage' => 'bilinmeyen uç: ' . \$uri]);
PHP;
$routerFile = $dataDir . '/fake-iyzico-router.php';
file_put_contents($routerFile, $router);

$proc = proc_open(PHP_BINARY . " -S 127.0.0.1:{$IYZ_PORT} " . escapeshellarg($routerFile),
    [1 => ['file', $dataDir . '/iyzico.log', 'w'], 2 => ['file', $dataDir . '/iyzico.log', 'a']], $pipes, __DIR__);
usleep(700000);

$appProc = proc_open(PHP_BINARY . " -S 127.0.0.1:8026 -t public public/index.php",
    [1 => ['file', $dataDir . '/app.log', 'w'], 2 => ['file', $dataDir . '/app.log', 'a']], $pipes, __DIR__);
usleep(800000);

/* ---- Covisca tarafı ---- */
require_once __DIR__ . '/lib/crypto.php';
require_once __DIR__ . '/lib/db.php';
require_once __DIR__ . '/lib/env.php';
require_once __DIR__ . '/lib/session.php';
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/verify.php';
require_once __DIR__ . '/lib/integration.php';
require_once __DIR__ . '/lib/subscription.php';
require_once __DIR__ . '/lib/mail.php';
require_once __DIR__ . '/lib/mail_events.php';
require_once __DIR__ . '/lib/payment.php';
require_once __DIR__ . '/lib/billing.php';
require_once __DIR__ . '/lib/admin.php';
require_once __DIR__ . '/lib/experience.php';
require_once __DIR__ . '/lib/founder.php';

$db = covisca_db();

/* Sahte sandbox'a iyzico planları: gerçek panelde oluşturulan referansları temsil eder */
$state = ['plans' => [], 'forms' => [], 'subscriptions' => []];
$mkPlan = function (string $ref, string $prod, float $price, string $interval) use ($stateFile, &$state) {
    $state['plans'][$ref] = ['referenceCode' => $ref, 'productReferenceCode' => $prod, 'price' => $price, 'paymentInterval' => $interval, 'currency' => 'TRY'];
    file_put_contents($stateFile, json_encode($state, JSON_PRETTY_PRINT));
};
$mkPlan('plan-starter-m', 'prod-starter', 499.90, 'MONTHLY');
$db->prepare("UPDATE plans SET provider_plan_ref = 'plan-starter-m' WHERE code = 'starter'")->execute();

/* Müşteri + mağaza + kupon */
$uid = (int)auth_register($db, 'iyz-sbx@covisca.com', 'parola-1234', 'Sandbox Prova')['id'];
user_mark_verified($db, $uid);
$store = (int)integration_save($db, $uid, 'trendyol', '600100', 'k', 's', 'İyz Prova Mağaza')['id'];
billing_profile_save($db, $uid, ['name' => 'İyz', 'surname' => 'Prova', 'gsm' => '+905550000000',
    'identity_number' => '12345678901', 'address' => 'Adres', 'city' => 'İstanbul']);
$db->prepare("INSERT INTO coupons (code, type, value, max_uses, is_active, created_at) VALUES ('SBX25','percent',25,0,1,?)")
   ->execute([gmdate('Y-m-d H:i:s')]);

echo "İZOLE iyzico SANDBOX AKIŞI — {$IYZ_BASE}\n";

function http_get(string $url): string {
    $ch = curl_init($url); curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_FOLLOWLOCATION => true]);
    $r = (string)curl_exec($ch); curl_close($ch); return $r;
}
function http_post(string $url, array|string $fields, array $headers = []): string {
    $ch = curl_init($url);
    $h = array_values($headers);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_POST => true, CURLOPT_POSTFIELDS => $fields, CURLOPT_HTTPHEADER => $h]);
    $r = (string)curl_exec($ch); curl_close($ch); return $r;
}


/* ---- P1: kuponlu kesin tutar = sağlayıcı form tutarı ---- */
$plan = sub_plan($db, 'starter');
$db->prepare("INSERT OR REPLACE INTO plan_features (plan_id, feature_key, enabled) VALUES (?, 'dashboard', 1)")
   ->execute([(int)$plan['id']]);
$quote = billing_quote($db, $uid, $plan, 'monthly', 'SBX25');
check('P1 kuponlu kesin tutar (374.92)', (string)(float)$quote['amount'], '374.92');
$co = billing_checkout_create($db, $uid, $store, 'starter', 'monthly', 'SBX25');
ok('P1 checkout oluşturuldu (sandbox kapı: canlı olmayan adres)', !empty($co['ok']) && str_contains((string)($co['html'] ?? ''), 'FORM:'), (string)($co['error'] ?? ''));
$formToken = str_replace('FORM:', '', (string)($co['html'] ?? ''));
/* Sahte formun tutarı: initialize yanıtı state'e yazıldı */
$st = json_decode((string)file_get_contents($stateFile), true);
check('P1 sağlayıcı form tutarı = Covisca tutarı', (string)(float)$st['forms'][$formToken]['price'], (string)(float)$quote['amount']);

/* Ödeme: sahte formda öde → checkoutform doğrulama → webhook ile aktivasyon */
$payPage = http_get($IYZ_BASE . '/pay/' . $formToken);
ok('P1 sahte form tutar sayfası', str_contains((string)$payPage, (string)$st['forms'][$formToken]['price']));
http_post($IYZ_BASE . '/pay/' . $formToken, []);
$verify = (new IyzicoPaymentProvider())->verifyPayment($formToken);
ok('P1 checkoutform doğrulama ACTIVE', !empty($verify['ok']) && ($verify['status'] ?? '') === 'success', (string)($verify['status'] ?? ''));
$subRef = (string)($verify['subscription_ref'] ?? '');
ok('P1 abonelik referansı', $subRef !== '');
billing_link_callback($db, (string)$co['token']);
/* Webhook: subscription.order.success (resmî imza) */
$payload = json_encode([
    'subscriptionReferenceCode' => $subRef, 'orderReferenceCode' => 'ord-' . $formToken,
    'customerReferenceCode' => 'cus-1', 'iyziEventType' => 'subscription.order.success',
    'iyziReferenceCode' => 'ref-1', 'iyziEventTime' => time() * 1000,
], JSON_UNESCAPED_UNICODE);
$sig = hash_hmac('sha256', 'sbx-mer' . 'sbx-secret' . 'subscription.order.success' . $subRef . 'ord-' . $formToken . 'cus-1', 'sbx-secret');
$wh = http_post(baseApp('8026') . '/webhook/odeme', $payload, ['Content-Type: application/json', 'X-IYZ-SIGNATURE-V3: ' . $sig]);
ok('P1 webhook kabul + işlendi', str_contains((string)$wh, '"ok":true'), substr((string)$wh, 0, 120));
$sub = sub_for_integration($db, $store);
ok('P1 abonelik active (paket aktivasyonu)', (string)$sub['status'] === 'active', (string)$sub['status']);
check('P1 abonelik fiyatı = sağlayıcı tahsilatı', (string)(float)$sub['price_snapshot'], (string)(float)$st['forms'][$formToken]['price']);
$pay = $db->query("SELECT amount FROM payments WHERE integration_id = {$store} ORDER BY id DESC LIMIT 1")->fetchColumn();
check('P1 payments.amount = kuponlu tutar', (string)(float)$pay, (string)(float)$quote['amount']);
$em = (int)$db->query("SELECT COUNT(*) FROM mail_outbox WHERE user_id = {$uid} AND template IN ('06-odeme-onayi','12-fatura-hazir')")->fetchColumn();
ok('P1 ödeme e-postaları kuyrukta', $em >= 1);

/* ---- P2: panelden iptal → iyzico cancelSubscription → sonraki tahsilat durur ---- */
$cancel = sub_cancel($db, $uid, (int)$sub['id']);
ok('P2 panel iptali kabul', !empty($cancel['ok']));
check('P2 cancel_at_period_end', (string)sub_for_integration($db, $store)['cancel_at_period_end'], '1');
$st2 = json_decode((string)file_get_contents($stateFile), true);
ok('P2 sağlayıcıda abonelik iptal edildi', !empty($st2['subscriptions'][$subRef]['cancelled']));
/* Sahte zamanlayıcı: iptal edilmiş abonelik için tahsilat ÜRETMEZ */
$charge = http_post($IYZ_BASE . '/dev/charge-all', []);
$st3 = json_decode((string)file_get_contents($stateFile), true);
check('P2 sonraki tahsilat DURDU (charges=0)', (string)(int)$st3['subscriptions'][$subRef]['charges'], '0');
$orders = (int)$db->query("SELECT COUNT(*) FROM payments WHERE integration_id = {$store}")->fetchColumn();
check('P2 yeni ödeme kaydı yok', (string)$orders, '1');
/* Webhook imzasız istek red */
$bad = http_post(baseApp('8026') . '/webhook/odeme', $payload, ['Content-Type: application/json', 'X-IYZ-SIGNATURE-V3: deadbeef']);
ok('P2 imzasız webhook red (400)', str_contains((string)$bad, '"ok":false'));

/* ---- P3: iptal başarısı katı tanımı + eksik referans ---- */
$badCancel = (new IyzicoPaymentProvider())->cancelSubscription('cancel-200failure');
ok('P3 iptal: HTTP 200 + status:failure → başarısız sayılır', empty($badCancel['ok']));
$noRefUid = (int)auth_register($db, 'iyz-noref@covisca.com', 'parola-1234', 'NoRef')['id'];
$noRefStore = (int)integration_save($db, $noRefUid, 'trendyol', '600200', 'k', 's', 'NoRef Mağaza')['id'];
$db->prepare("INSERT INTO subscriptions (user_id, integration_id, plan_id, status, provider, created_at, updated_at)
              VALUES (?, ?, ?, 'active', 'iyzico', ?, ?)")
   ->execute([$noRefUid, $noRefStore, (int)sub_plan($db, 'starter')['id'], gmdate('Y-m-d H:i:s'), gmdate('Y-m-d H:i:s')]);
$noRefSub = sub_for_integration($db, $noRefStore);
$noRef = sub_cancel($db, $noRefUid, (int)$noRefSub['id']);
ok('P3 eksik iyzico referansı → iptal ok:false', empty($noRef['ok']));
ok('P3 eksik referans hatası anlaşılır', str_contains((string)($noRef['error'] ?? ''), 'referans'));
check('P3 eksik referans durumunda cancel_at_period_end yazılmaz', (string)sub_for_integration($db, $noRefStore)['cancel_at_period_end'], '0');
// Sağlayıcı iptali başarısız olduktan sonra tekrar deneme: aynı abonelik için cancel yine çağrılabilir
$failRef = 'iyz-no-cancel';
$db->prepare("UPDATE subscriptions SET provider_subscription_ref = ? WHERE id = ?")
   ->execute([$failRef, (int)$noRefSub['id']]);
$retry = sub_cancel($db, $noRefUid, (int)$noRefSub['id']);
ok('P3 tekrar deneme sağlayıcıya yeniden istek atar (yine başarısız döner)', empty($retry['ok']));
check('P3 tekrar deneme sonrası da cancel_at_period_end yazılmaz', (string)sub_for_integration($db, $noRefStore)['cancel_at_period_end'], '0');

/* ---- Bayrak ve canlı kapı ---- */
check('bayrak bilinçli olarak SET EDİLMEDİ', (string)exp_setting($db, 'iyzico_sandbox_verified'), '0');
/* Canlı adres simülasyonu: doğrulama yok → kapalı */
putenv('IYZICO_BASE_URL=https://api.iyzipay.com'); $_ENV['IYZICO_BASE_URL'] = 'https://api.iyzipay.com';
launch_mode_set($db, 'PRODUCTION');
ok('CANLİ adres + doğrulama yok → gerçek ödeme kapalı', !real_payment_enabled($db));
putenv('IYZICO_BASE_URL=' . $IYZ_BASE); $_ENV['IYZICO_BASE_URL'] = $IYZ_BASE;
launch_mode_set($db, 'PRE_LAUNCH');
check('izole sandbox adresi → prova akışı çalışır', (string)real_payment_enabled($db), '1');

proc_terminate($proc); proc_close($proc);
proc_terminate($appProc); proc_close($appProc);

echo $failed === 0
    ? "\n✔ İZOLE iyzico SANDBOX AKIŞI geçti: {$passed} kontrol. — iyzico_sandbox_verified bayrağı bilinçli olarak SET EDİLMEDİ; iki prova gerçek sandbox'ta da geçince /admin/kurucu üzerinden işaretlenmelidir. Canlı ödeme kapalı.\n"
    : "\n✗ İZOLE SANDBOX AKIŞI: {$failed} kontrol başarısız, {$passed} geçti.\n";
exit($failed === 0 ? 0 : 1);

