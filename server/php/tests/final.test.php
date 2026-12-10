<?php
declare(strict_types=1);

/*
 * covisca — FINAL lansman denetimi (Aşama 6, izole DB).
 * Kapsam:
 *   A) Müşteri E2E: kayıt → e-posta doğrulama → mağaza bağlantısı → maliyet → senkron →
 *      kâr raporu → abonelik satın alma → iptal → destek.
 *   B) Menü/bağlantı sözleşmesi: panel + admin menülerinin hedefleri tanımlı rotalarla eşleşir.
 *   C) Responsive sözleşme: viewport meta + media queries.
 *   D) Kesiştirilmiş işlem bütünlüğü: senkron + ödeme + finans yazımları aynı DB'de karışık
 *      sırayla çalışırken bütünlük (tek ödeme, fatura, sipariş/çizgi tutarlılığı).
 *
 * Sınırlar (dürüst): gerçek eşzamanlılık HTTP düzeyinde audit-final-http.php/audit-load.php'dedir;
 * gerçek mobil cihaz/emülasyon testi bu betikte YOKTUR.
 */

require_once __DIR__ . '/../lib/crypto.php';
require_once __DIR__ . '/../lib/db.php';
require_once __DIR__ . '/../lib/session.php';
require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/../lib/integration.php';
require_once __DIR__ . '/../lib/handlers.php';
require_once __DIR__ . '/../lib/verify.php';
require_once __DIR__ . '/../lib/mail.php';
require_once __DIR__ . '/../lib/mail_events.php';
require_once __DIR__ . '/../lib/subscription.php';
require_once __DIR__ . '/../lib/billing.php';
require_once __DIR__ . '/../lib/trendyol.php';
require_once __DIR__ . '/../lib/sync.php';
require_once __DIR__ . '/../lib/map.php';
require_once __DIR__ . '/../lib/sync_run.php';
require_once __DIR__ . '/../lib/engine.php';
require_once __DIR__ . '/../lib/experience.php';
require_once __DIR__ . '/../lib/founder.php';
require_once __DIR__ . '/../lib/admin.php';

putenv('SMTP_HOST=');
putenv('PAYMENT_PROVIDER=mock');
putenv('PAYMENT_MOCK_ENABLED=1');
putenv('PAYMENT_MOCK_SECRET=final-test-secret');
$_ENV['SMTP_HOST'] = '';
$_ENV['PAYMENT_PROVIDER'] = 'mock';
$_ENV['PAYMENT_MOCK_ENABLED'] = '1';
$_ENV['PAYMENT_MOCK_SECRET'] = 'final-test-secret';

$passed = 0; $failed = 0;
function check(string $l, string $a, string $e): void {
    global $passed, $failed;
    if ($a === $e) { $passed++; } else { $failed++; fwrite(STDERR, "  ✗ {$l}: beklenen \"{$e}\", alınan \"{$a}\"\n"); }
}
function ok(string $l, bool $c): void { check($l, $c ? '1' : '0', '1'); }

$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('PRAGMA foreign_keys = ON');
covisca_migrate($db);
founder_migrate($db);
$GLOBALS['db'] = $db;

/* ---- A) Müşteri E2E ---- */
$reg = handle_register($db, ['email' => 'e2e@covisca.com', 'password' => 'parola-1234', 'name' => 'E2E Kullanıcı']);
$uid = (int)$reg['id'];
check('A kayıt', (string)(!empty($reg['ok']) ? '1' : '0'), '1');
$issued = verify_issue($db, $uid, '127.0.0.1', 'verify');
ok('A doğrulama kodu üretildi', !empty($issued['ok']));
$vc = verify_check($db, $uid, (string)$issued['code']);
ok('A doğrulama kabul', !empty($vc['ok']));
user_mark_verified($db, $uid); // doğrulama sayfası bunu yapar
ok('A kullanıcı doğrulandı', user_is_verified($db, $uid));

$conn = handle_integration_save($db, $uid, [
    'marketplace' => 'trendyol', 'seller_id' => '1000', 'api_key' => 'k', 'api_secret' => 's', 'store_name' => 'E2E Mağaza',
], static fn(string $s, string $k, string $sec): array => ['ok' => true]);
ok('A mağaza bağlandı', !empty($conn['ok']));
$store = (int)$conn['id'];
check('A entegrasyon ok', (string)$db->query("SELECT status FROM integrations WHERE id = {$store}")->fetchColumn(), 'ok');

$productsBody = ['page' => 0, 'size' => 100, 'totalPages' => 1, 'totalElements' => 1, 'content' => [[
    'contentId' => 1, 'title' => 'Silikon Kılıf',
    'category' => ['id' => 100, 'name' => 'Aksesuar'],
    'variants' => [['barcode' => '1001', 'onSale' => true,
        'price' => ['salePrice' => 150.0, 'listPrice' => 180.0], 'vatRate' => 20, 'commission' => 19]],
]]];
$ordersBody = ['page' => 0, 'size' => 200, 'totalPages' => 1, 'totalElements' => 1, 'content' => [[
    'id' => 9001, 'orderNumber' => 'ABC123', 'status' => 'Shipped', 'totalPrice' => 717.74,
    'cargoDeci' => 3, 'cargoProviderName' => 'Yurtiçi Kargo Marketplace', 'orderDate' => 1796674000000,
    'lines' => [['barcode' => '1001', 'productName' => 'Silikon Kılıf', 'merchantSku' => 'SK1',
        'quantity' => 1, 'price' => 717.74, 'amount' => 717.74, 'productCategory' => 'Aksesuar']],
]]];
$fakeGet = static function (string $base, string $sid, string $k, string $s, string $path, array $q) use ($productsBody, $ordersBody): array {
    if (str_contains($path, '/products/approved')) return ['ok' => true, 'http' => 200, 'body' => $productsBody, 'error' => ''];
    if (str_contains($path, '/orders')) return ['ok' => true, 'http' => 200, 'body' => $ordersBody, 'error' => ''];
    return ['ok' => false, 'http' => 404, 'body' => null, 'error' => 'bilinmeyen uç'];
};
$sync = sync_trendyol($db, $uid, ['seller_id' => '1000', 'api_key' => 'k', 'api_secret' => 's'], $store, $fakeGet);
ok('A senkron ok', !empty($sync['ok']));
check('A sipariş adedi', (string)$sync['orders'], '1');
// Ürün kataloğu senkronla geldi; şimdi maliyet tanımla ve ikinci senkronla kârı yeniden hesapla:
$cost = handle_product_set_cost($db, $uid, ['barcode' => '1001', 'cost' => 400, 'cargo' => 65]);
ok('A maliyet tanımlandı', !empty($cost['ok']));
$sync2 = sync_trendyol($db, $uid, ['seller_id' => '1000', 'api_key' => 'k', 'api_secret' => 's'], $store, $fakeGet);
ok('A ikinci senkron ok', !empty($sync2['ok']));
$profit = $db->query("SELECT COUNT(*) FROM orders WHERE user_id = {$uid} AND profit IS NOT NULL")->fetchColumn();
ok('A kâr hesaplandı', (int)$profit >= 1);
$st = onboarding_state($db, $uid);
check('A onboarding ilerlemesi 100%', (string)$st['progress'], '100');

ok('A fatura profili kaydedildi', !empty(billing_profile_save($db, $uid, [
    'name' => 'E2E', 'surname' => 'Test', 'gsm' => '+905551112233',
    'identity_number' => '12345678901', 'address' => 'Adres 1', 'city' => 'İstanbul',
])['ok']));
$co = billing_checkout_create($db, $uid, $store, 'starter', 'monthly');
ok('A checkout oluştu', !empty($co['ok']));
$pay = billing_mock_complete($db, (string)$co['token'], 'success');
ok('A ödeme uygulandı', !empty($pay['ok']));
check('A abonelik active', (string)sub_for_integration($db, $store)['status'], 'active');
$subRow = sub_for_integration($db, $store);
check('A iptal (dönem sonu)', (string)(!empty(sub_cancel($db, $uid, (int)$subRow['id'])['ok']) ? '1' : '0'), '1');
check('A cancel_at_period_end', (string)sub_for_integration($db, $store)['cancel_at_period_end'], '1');
ok('A dönem sonuna kadar erişim', sub_status_grants('active', sub_for_integration($db, $store)));
$t = support_ticket_create($db, $uid, 'E2E destek', 'Rapor güzel görünüyor, teşekkürler.');
ok('A destek talebi', !empty($t['ok']));
$fb = feedback_add($db, $uid, 'Hakediş ekranı çok yardımcı oldu.');
ok('A geri bildirim', !empty($fb['ok']));

/* ---- B) Menü/bağlantı sözleşmesi ---- */
$idxSrc = (string)file_get_contents(__DIR__ . '/../public/index.php');
$routerSrc = (string)file_get_contents(__DIR__ . '/../app/admin/router.php');
$layoutSrc = (string)file_get_contents(__DIR__ . '/../app/layout.php');
$adminLayoutSrc = (string)file_get_contents(__DIR__ . '/../app/admin/layout.php');
preg_match_all("/'\/panel[a-z-]*[^']*'/", $layoutSrc, $mm1);
$panelLinks = array_map(static fn($s) => trim($s, "'"), array_unique($mm1[0] ?? []));
$bad = [];
foreach ($panelLinks as $href) {
    $pathOnly = explode('?', $href)[0];
    if (!str_contains($idxSrc, "'{$pathOnly}'")) $bad[] = $href;
}
check('B panel menü bağlantıları çözümleniyor', (string)count($bad), '0');
preg_match_all("/'\/admin[a-z-]*'/", $adminLayoutSrc, $mm2);
$adminLinks = array_map(static fn($s) => trim($s, "'"), array_unique($mm2[0] ?? []));
$bad2 = [];
foreach ($adminLinks as $href) {
    if (!str_contains($routerSrc, "'{$href}'")) $bad2[] = $href;
}
check('B admin menü bağlantıları çözümleniyor', (string)count($bad2), '0');
ok('B 404 sayfası tanımlı', str_contains($idxSrc, 'Sayfa bulunamadı'));

/* ---- C) Responsive sözleşme ---- */
$css = (string)file_get_contents(__DIR__ . '/../public/assets/app.css');
$mediaCount = substr_count($css, '@media');
ok('C media queries var (≥4)', $mediaCount >= 4);
ok('C layout viewport meta', str_contains($layoutSrc, 'viewport'));
ok('C public shell viewport', str_contains((string)file_get_contents(__DIR__ . '/../app/pages/public_info.php'), 'viewport'));
ok('C mobil nav toggle', str_contains($layoutSrc, 'nav-toggle'));

/* ---- D) Kesiştirilmiş işlem bütünlüğü ---- */
$db2 = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db2->exec('PRAGMA foreign_keys = ON');
covisca_migrate($db2);
founder_migrate($db2);
$GLOBALS['db'] = $db2;
$u2 = (int)auth_register($db2, 'mix@covisca.com', 'parola-1234', 'Mix')['id'];
$s2 = (int)integration_save($db2, $u2, 'trendyol', '2000', 'k', 's', 'Mix')['id'];
billing_profile_save($db2, $u2, ['name' => 'M', 'surname' => 'I', 'gsm' => '555', 'identity_number' => '12345678901', 'address' => 'A', 'city' => 'B']);
$db2->prepare("INSERT INTO coupons (code, type, value, max_uses, is_active, created_at) VALUES ('MIX10','percent',10,0,1,?)")
    ->execute([billing_now()]);

$ordersRows = [];
for ($i = 1; $i <= 15; $i++) {
    $ordersRows[] = [
        'id' => 10000 + $i, 'orderNumber' => 'MIX' . $i, 'status' => 'Shipped', 'totalPrice' => 100 + $i,
        'cargoProviderName' => 'Yurtiçi Kargo Marketplace', 'orderDate' => (time() - $i * 3600) * 1000,
        'lines' => [['barcode' => '2001', 'productName' => 'Mix Ürün', 'quantity' => 1, 'price' => 100 + $i]],
    ];
}
$productsBody2 = ['page' => 0, 'size' => 100, 'totalPages' => 1, 'totalElements' => 1, 'content' => [[
    'contentId' => 2, 'title' => 'Mix Ürün', 'category' => ['id' => 9, 'name' => 'Karışık'],
    'variants' => [['barcode' => '2001', 'onSale' => true, 'price' => ['salePrice' => 110.0, 'listPrice' => 130.0], 'vatRate' => 20, 'commission' => 15]],
]]];
$ordersBody2 = ['page' => 0, 'size' => 200, 'totalPages' => 1, 'totalElements' => count($ordersRows), 'content' => $ordersRows];
$fake2 = static function (string $b, string $s, string $k, string $sec, string $path, array $q) use ($productsBody2, $ordersBody2): array {
    if (str_contains($path, '/products/approved')) return ['ok' => true, 'http' => 200, 'body' => $productsBody2, 'error' => ''];
    if (str_contains($path, '/orders')) return ['ok' => true, 'http' => 200, 'body' => $ordersBody2, 'error' => ''];
    return ['ok' => false, 'http' => 404, 'body' => null, 'error' => 'bilinmeyen uç'];
};
// Kesiştirme: senkron → ödeme → mutabakat → senkron → ödeme...
$sync1 = sync_trendyol($db2, $u2, ['seller_id' => '2000', 'api_key' => 'k', 'api_secret' => 's'], $s2, $fake2);
$co2 = billing_checkout_create($db2, $u2, $s2, 'starter', 'monthly', 'MIX10');
$pay2 = billing_mock_complete($db2, (string)$co2['token'], 'success');
$sync2 = sync_trendyol($db2, $u2, ['seller_id' => '2000', 'api_key' => 'k', 'api_secret' => 's'], $s2, $fake2);
$rec = billing_reconcile($db2, '2000-01-01 00:00:00', '2100-01-01 00:00:00');
$pay3 = billing_mock_complete($db2, (string)$co2['token'], 'success'); // idempotent tekrar

ok('D kesiştirilmiş senkron ok', !empty($sync1['ok']) && !empty($sync2['ok']));
check('D sipariş çift yazım yok', (string)(int)$db2->query("SELECT COUNT(*) FROM orders WHERE user_id = {$u2}")->fetchColumn(), '15');
check('D tek ödeme (idempotent)', (string)(int)$db2->query("SELECT COUNT(*) FROM payments WHERE provider_payment_id = 'mock_" . (string)$co2['token'] . "'")->fetchColumn(), '1');
check('D kupon tek kullanım', (string)(int)$db2->query("SELECT COUNT(*) FROM coupon_redemptions WHERE user_id = {$u2}")->fetchColumn(), '1');
check('D mutabakat uyumsuzluk 0', (string)$rec['mismatched'], '0');
$orphan = (int)$db2->query("SELECT COUNT(*) FROM order_lines l LEFT JOIN orders o ON o.id = l.order_id WHERE o.id IS NULL")->fetchColumn();
check('D yetim sipariş çizgisi yok', (string)$orphan, '0');
$noInvoice = (int)$db2->query("SELECT COUNT(*) FROM payments p LEFT JOIN invoices iv ON iv.payment_id = p.id WHERE p.status = 'paid' AND iv.id IS NULL")->fetchColumn();
check('D faturasız ödeme yok', (string)$noInvoice, '0');
$v = admin_audit_verify($db2, 500);
ok('D admin audit zinciri korunur', !empty($v['ok']));

echo $failed === 0
    ? "✔ Final denetimi geçti: {$passed} kontrol.\n"
    : "✗ {$failed} kontrol başarısız, {$passed} geçti.\n";
exit($failed === 0 ? 0 : 1);
