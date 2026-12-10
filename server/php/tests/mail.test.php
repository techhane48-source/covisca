<?php
declare(strict_types=1);

/*
 * covisca — e-posta motoru testi.
 * Şablon render, kaçış, URL doğrulama, CID/MIME yapısı, kuyruk idempotency/backoff,
 * günlük rapor verisi. Gerçek SMTP kullanılmaz.
 */

require __DIR__ . '/../lib/crypto.php';
require __DIR__ . '/../lib/db.php';
require __DIR__ . '/../lib/auth.php';
require __DIR__ . '/../lib/mailer.php';
require __DIR__ . '/../lib/mail.php';
require __DIR__ . '/../lib/verify.php';
require __DIR__ . '/../lib/mail_events.php';

$passed = 0;
$failed = 0;

// Testlerde GERÇEK e-posta gönderilmez: SMTP ortam değişkeni bilinçli olarak boşaltılır.
putenv('SMTP_HOST=');
putenv('APP_URL=');
$_ENV['SMTP_HOST'] = '';
$_ENV['APP_URL'] = '';

function check(string $label, string $actual, string $expected): void {
    global $passed, $failed;
    if ($actual === $expected) { $passed++; }
    else { $failed++; fwrite(STDERR, "  ✗ {$label}: beklenen \"{$expected}\", alınan \"{$actual}\"\n"); }
}

function ok(string $label, bool $cond): void {
    check($label, $cond ? '1' : '0', '1');
}

$mem = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$mem->exec('PRAGMA foreign_keys = ON');
covisca_migrate($mem);

/* ---- 1) Manifest bütünlüğü ---- */
$manifest = mail_manifest();
check('13 şablon yüklendi', (string)count($manifest), '13');
$ids = array_keys($manifest);
check('ilk şablon 01', (string)$ids[0], '01-dogrulama');
check('son şablon 13', (string)$ids[12], '13-abonelik-bitis');
foreach ($manifest as $id => $tpl) {
    ok('html dosyası var: ' . $id, is_file(__DIR__ . '/../app/mail/' . $tpl['html']));
    ok('txt dosyası var: ' . $id, is_file(__DIR__ . '/../app/mail/' . $tpl['text']));
    ok('konu dolu: ' . $id, trim((string)$tpl['subject']) !== '');
}

/* ---- 2) Tüm şablonlar gerçek değişkenlerle render edilir ---- */
$common = ['CUSTOMER_NAME' => 'Ayşe Yılmaz'];
$fixtures = [
    '01-dogrulama' => ['CODE' => '047382', 'EXPIRE_MINUTES' => '5'],
    '02-hos-geldin' => ['DASHBOARD_URL' => 'https://covisca.com/panel'],
    '03-sifre-sifirlama' => ['RESET_URL' => 'https://covisca.com/sifre-sifirla?token=abc123', 'EXPIRE_MINUTES' => '30'],
    '04-yeni-giris' => ['DEVICE' => 'Chrome · Windows', 'IP_ADDRESS' => '88.240.1.2', 'LOGIN_TIME' => '10 Aralık 2026 · 14:35', 'SECURITY_URL' => 'https://covisca.com/panel/ayarlar?tab=guvenlik'],
    '05-abonelik-aktif' => ['PLAN_NAME' => 'Başlangıç', 'STORE_NAME' => 'Aura Tekstil', 'BILLING_PERIOD' => 'Aylık', 'PERIOD_END' => '10 Ocak 2027', 'BILLING_URL' => 'https://covisca.com/panel/abonelik'],
    '06-odeme-onayi' => ['PLAN_NAME' => 'Başlangıç', 'AMOUNT' => '499,00 ₺', 'PAYMENT_DATE' => '10 Aralık 2026', 'TRANSACTION_ID' => 'TX-1', 'BILLING_URL' => 'https://covisca.com/panel/abonelik'],
    '07-abonelik-yenileme' => ['PLAN_NAME' => 'Başlangıç', 'RENEWAL_DATE' => '10 Ocak 2027', 'AMOUNT' => '499,00 ₺', 'BILLING_URL' => 'https://covisca.com/panel/abonelik'],
    '08-deneme-bitis' => ['HOURS_LEFT' => '24', 'TRIAL_END' => '11 Aralık 2026', 'PLANS_URL' => 'https://covisca.com/panel/abonelik'],
    '09-odeme-basarisiz' => ['PLAN_NAME' => 'Başlangıç', 'AMOUNT' => '499,00 ₺', 'PAYMENT_DATE' => '10 Aralık 2026', 'BILLING_URL' => 'https://covisca.com/panel/abonelik'],
    '10-gunluk-kar-raporu' => ['STORE_NAME' => 'Aura Tekstil', 'REPORT_DATE' => '9 Aralık 2026', 'NET_SALES' => '12.345,67 ₺', 'ORDER_COUNT' => '38', 'COMMISSION' => '1.234,56 ₺', 'SHIPPING_COST' => '890,12 ₺', 'RETURN_COST' => '120,00 ₺', 'NET_PROFIT' => '3.456,78 ₺', 'PROFIT_MARGIN' => '%28,00', 'REPORT_URL' => 'https://covisca.com/panel/rapor/siparis-karlilik'],
    '11-trendyol-baglanti' => ['STORE_NAME' => 'Mağaza #1081168', 'LAST_SYNC' => '9 Aralık 2026 · 18:20', 'ERROR_SUMMARY' => 'HTTP 401 Unauthorized', 'INTEGRATIONS_URL' => 'https://covisca.com/panel/entegrasyon'],
    '12-fatura-hazir' => ['INVOICE_NUMBER' => 'CVS-2026-0001', 'INVOICE_DATE' => '10 Aralık 2026', 'AMOUNT' => '499,00 ₺', 'INVOICE_URL' => 'https://covisca.com/panel/fatura'],
    '13-abonelik-bitis' => ['PLAN_NAME' => 'Başlangıç', 'PERIOD_END' => '10 Aralık 2026', 'PLANS_URL' => 'https://covisca.com/panel/abonelik'],
];

foreach ($fixtures as $id => $extra) {
    $res = mail_render($id, array_merge($common, $extra));
    ok('render ok: ' . $id, !empty($res['ok']));
    if (empty($res['ok'])) {
        fwrite(STDERR, '    → ' . $res['error'] . "\n");
        continue;
    }
    ok('konu dolu: ' . $id, trim((string)$res['subject']) !== '');
    ok('html dolu: ' . $id, strlen((string)$res['html']) > 500);
    ok('text dolu: ' . $id, strlen((string)$res['text']) > 40);
    ok('yer tutucu kalmadı: ' . $id, !preg_match('/\{\{[A-Z0-9_]+\}\}/', (string)$res['html']));
    ok('düz metinde yer tutucu yok: ' . $id, !preg_match('/\{\{[A-Z0-9_]+\}\}/', (string)$res['text']));
    ok('dinamik yıl: ' . $id, strpos((string)$res['html'], date('Y')) !== false);
}

/* ---- 3) Eksik değişkende gönderilmez ---- */
$missing = mail_render('01-dogrulama', ['CUSTOMER_NAME' => 'A']);
ok('eksik kod → hata', empty($missing['ok']));
ok('eksik değişken listesi', in_array('CODE', (array)($missing['missing'] ?? []), true));
ok('eksik EXPRE_MINUTES de bildirilir', in_array('EXPIRE_MINUTES', (array)($missing['missing'] ?? []), true));

$blank = mail_render('03-sifre-sifirlama', ['CUSTOMER_NAME' => 'A', 'RESET_URL' => '', 'EXPIRE_MINUTES' => '30']);
ok('boş URL → hata', empty($blank['ok']));

/* ---- 4) HTML kaçışı + URL doğrulama ---- */
$esc = mail_render('02-hos-geldin', ['CUSTOMER_NAME' => '<script>alert(1)</script>', 'DASHBOARD_URL' => 'https://covisca.com/panel']);
ok('escape edildi', strpos((string)$esc['html'], '&lt;script&gt;') !== false);
ok('ham script yok', strpos((string)$esc['html'], '<script>alert(1)</script>') === false);

$badUrl = mail_render('03-sifre-sifirlama', ['CUSTOMER_NAME' => 'A', 'RESET_URL' => 'javascript:alert(1)', 'EXPIRE_MINUTES' => '30']);
ok('javascript: URL reddedilir', empty($badUrl['ok']));
$badUrl2 = mail_render('02-hos-geldin', ['CUSTOMER_NAME' => 'A', 'DASHBOARD_URL' => 'https://x.com/"onmouseover="x']);
ok('tırnak içeren URL reddedilir', empty($badUrl2['ok']));

/* ---- 5) Ad yoksa doğal selamlama ---- */
$noName = mail_render('02-hos-geldin', ['DASHBOARD_URL' => 'https://covisca.com/panel']);
ok('adsız render ok', !empty($noName['ok']));
ok('adsız "Merhaba,", "Merhaba ," değil', strpos((string)$noName['html'], 'Merhaba,') !== false && strpos((string)$noName['html'], 'Merhaba ,') === false);

/* ---- 6) CID görselleri ---- */
$v01 = mail_render('01-dogrulama', array_merge($common, $fixtures['01-dogrulama']));
ok('logo CID', strpos((string)$v01['html'], 'cid:covisca-logo') !== false);
ok('hero CID (doğrulama)', strpos((string)$v01['html'], 'cid:covisca-hero') !== false);
ok('data URL yok', stripos((string)$v01['html'], 'data:image/') === false);

$v02 = mail_render('02-hos-geldin', array_merge($common, $fixtures['02-hos-geldin']));
ok('hero yalnız doğrulamada', strpos((string)$v02['html'], 'cid:covisca-hero') === false);

$assets01 = mail_inline_assets('01-dogrulama');
check('doğrulamada 2 görsel', (string)count($assets01), '2');
check('diğerlerinde 1 görsel', (string)count(mail_inline_assets('02-hos-geldin')), '1');
foreach ($assets01 as $a) {
    ok('görsel dosyası var: ' . $a['name'], is_file($a['path']) && filesize($a['path']) > 100);
}

/* ---- 7) MIME yapısı ---- */
$mime01 = mail_build_mime('<html>merhaba</html>', 'merhaba', $assets01);
ok('related kök (görselli)', strpos($mime01['content_type'], 'multipart/related') === 0);
ok('alternative içeride', strpos($mime01['body'], 'multipart/alternative') !== false);
ok('text/plain parçası', strpos($mime01['body'], 'Content-Type: text/plain; charset=UTF-8') !== false);
ok('text/html parçası', strpos($mime01['body'], 'Content-Type: text/html; charset=UTF-8') !== false);
ok('Content-ID başlığı', strpos($mime01['body'], 'Content-ID: <covisca-logo>') !== false);
ok('inline dispozisyon', strpos($mime01['body'], 'Content-Disposition: inline') !== false);
ok('gövde base64', strpos($mime01['body'], base64_encode('<html>merhaba</html>')) !== false || strpos($mime01['body'], chunk_split(base64_encode('<html>merhaba</html>'), 76, "\r\n")) !== false);

$mime02 = mail_build_mime('<html>x</html>', 'x', []);
ok('görselsiz kök alternative', strpos($mime02['content_type'], 'multipart/alternative') === 0);
ok('sınır parametresi var', strpos($mime02['content_type'], 'boundary=') !== false);

/* ---- 8) Kuyruk: idempotency ---- */
$u = auth_register($mem, 'mailtest@covisca.com', '12345678');
$uid = (int)$u['id'];

$id1 = mail_enqueue($mem, $uid, '02-hos-geldin', 'mailtest@covisca.com',
    ['CUSTOMER_NAME' => 'Test', 'DASHBOARD_URL' => 'https://covisca.com/panel'], 'welcome:' . $uid);
ok('kuyruğa eklendi', $id1 !== null);

$id2 = mail_enqueue($mem, $uid, '02-hos-geldin', 'mailtest@covisca.com',
    ['CUSTOMER_NAME' => 'Test', 'DASHBOARD_URL' => 'https://covisca.com/panel'], 'welcome:' . $uid);
ok('aynı dedupe anahtarı ikinci kez eklenmez', $id2 === null);
check('outbox tek satır', (string)(int)$mem->query('SELECT COUNT(*) FROM mail_outbox')->fetchColumn(), '1');

$bad = mail_enqueue($mem, $uid, '02-hos-geldin', 'gecersiz-adres', ['CUSTOMER_NAME' => 'X', 'DASHBOARD_URL' => 'https://covisca.com/panel'], null);
ok('geçersiz alıcı eklenmez', $bad === null);
$unknown = mail_enqueue($mem, $uid, '99-yok', 'mailtest@covisca.com', [], null);
ok('bilinmeyen şablon eklenmez', $unknown === null);

/* ---- 9) Kuyruk: SMTP yoksa atlanır (yanlış başarı sayılmaz) ---- */
$stats = mail_process_queue($mem, 10);
check('SMTP yok → skipped', (string)(int)$stats['skipped'], '1');
check('SMTP yok → sent 0', (string)(int)$stats['sent'], '0');

/* ---- 10) Günlük rapor: sipariş yoksa gönderilmez ---- */
$day = '2026-12-09';
check('sipariş yok → null', mail_daily_report_vars($mem, $uid, $day) === null ? '1' : '0', '1');
ok('sipariş yok → kuyruğa eklenmez', mail_event_daily_report($mem, $uid, $day) === false);

/* ---- 11) Günlük rapor: gerçek sipariş verisiyle ---- */
$mem->prepare("INSERT INTO integrations (user_id, marketplace, seller_id, api_key_enc, api_secret_enc, store_name, status, last_sync_at)
               VALUES (?, 'trendyol', '1081168', 'x', 'y', 'Aura Tekstil', 'ok', ?)")
    ->execute([$uid, gmdate('Y-m-d H:i:s')]);

$mem->prepare("INSERT INTO orders (user_id, marketplace, order_number, status, sale, cost, commission, cargo, net_kdv, stopaj,
                                    profit, margin, order_date, cost_missing, return_delivery_loss, extra_expense)
               VALUES (?, 'trendyol', 'T1', 'delivered', 1234.56, 500, 123.45, 89.01, 10, 5, 345.68, 28, ?, 0, 12.00, 0)")
    ->execute([$uid, $day . ' 12:00:00']);
$mem->prepare("INSERT INTO orders (user_id, marketplace, order_number, status, sale, cost, commission, cargo, net_kdv, stopaj,
                                    profit, margin, order_date, cost_missing, return_delivery_loss, extra_expense)
               VALUES (?, 'trendyol', 'T2', 'cancelled', 9999, 1, 1, 1, 0, 0, 9999, 100, ?, 0, 0, 0)")
    ->execute([$uid, $day . ' 13:00:00']);

$vars = mail_daily_report_vars($mem, $uid, $day);
ok('rapor verisi üretildi', is_array($vars));
if (is_array($vars)) {
    check('sipariş sayısı (iptal hariç)', $vars['ORDER_COUNT'], '1');
    check('ciro biçimi', $vars['NET_SALES'], '1.234,56 ₺');
    check('komisyon biçimi', $vars['COMMISSION'], '123,45 ₺');
    check('kargo biçimi', $vars['SHIPPING_COST'], '89,01 ₺');
    check('iade gideri', $vars['RETURN_COST'], '12,00 ₺');
    check('net kâr', $vars['NET_PROFIT'], '345,68 ₺');
    check('marj', $vars['PROFIT_MARGIN'], '%28,00');
    check('mağaza adı', $vars['STORE_NAME'], 'Aura Tekstil');
    check('rapor tarihi Türkçe', $vars['REPORT_DATE'], '9 Aralık 2026');
    ok('rapor linki https', strpos($vars['REPORT_URL'], 'https://') === 0);
}

ok('günlük rapor kuyruğa eklendi', mail_event_daily_report($mem, $uid, $day) === true);
check('günlük dedupe', (string)(int)$mem->query("SELECT COUNT(*) FROM mail_outbox WHERE template = '10-gunluk-kar-raporu'")->fetchColumn(), '1');
ok('ikinci kez eklenmez', mail_event_daily_report($mem, $uid, $day) === false);

/* ---- 12) Bayat senkron → gönderilmez ---- */
$mem->prepare("UPDATE integrations SET last_sync_at = ? WHERE user_id = ?")->execute([gmdate('Y-m-d H:i:s', time() - 40 * 3600), $uid]);
check('bayat senkron → null', mail_daily_report_vars($mem, $uid, $day) === null ? '1' : '0', '1');
ok('bayat senkron → kuyruğa eklenmez', mail_event_daily_report($mem, $uid, '2026-12-08') === false);

/* ---- 13) Trendyol hata postası: 24 saat cooldown ---- */
$mem->prepare("UPDATE integrations SET last_sync_at = ? WHERE user_id = ?")->execute([gmdate('Y-m-d H:i:s'), $uid]);
$intId = (int)$mem->query('SELECT id FROM integrations WHERE user_id = ' . $uid)->fetchColumn();
ok('hata postası kuyruğa eklendi', mail_event_sync_error($mem, $uid, $intId, 'HTTP 500 Internal Server Error') === true);
ok('24 saat içinde tekrar gönderilmez', mail_event_sync_error($mem, $uid, $intId, 'HTTP 500 Internal Server Error') === false);

$stored = (string)$mem->query("SELECT vars FROM mail_outbox WHERE template = '11-trendyol-baglanti'")->fetchColumn();
$decoded = json_decode($stored, true);
ok('hata özeti taşındı', is_array($decoded) && strpos((string)$decoded['ERROR_SUMMARY'], 'HTTP 500') === 0);
ok('mağaza adı ID ile', is_array($decoded) && $decoded['STORE_NAME'] === 'Aura Tekstil');

/* ---- 14) Şablon kapsamı raporu ---- */
$cov = mail_template_coverage();
check('kapsam 13 satır', (string)count($cov), '13');
$connected = 0;
foreach ($cov as $c) if ($c['connected']) $connected++;
check('bağlı şablon 6', (string)$connected, '6');
foreach ($cov as $c) {
    ok('kapsam notu dolu: ' . $c['id'], trim((string)$c['note']) !== '');
}

/* ---- 15) Denetim kaydı ---- */
mail_outbox_log($mem, $uid, '01-dogrulama', 'mailtest@covisca.com', [], true);
$row = $mem->query("SELECT status, vars FROM mail_outbox WHERE template = '01-dogrulama' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
check('doğrudan gönderim sent', (string)$row['status'], 'sent');
check('kod kaydı boş (sır saklanmaz)', (string)$row['vars'], '[]');

echo $failed === 0
    ? "✔ PHP e-posta motoru testi geçti: {$passed} kontrol.\n"
    : "✗ {$failed} kontrol başarısız, {$passed} geçti.\n";
exit($failed === 0 ? 0 : 1);
