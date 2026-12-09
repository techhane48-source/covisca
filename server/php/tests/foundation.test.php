<?php
declare(strict_types=1);

/*
 * covisca — backend temeli (üyelik + güvenlik + entegrasyon + istemciler) altın testi.
 * Canlı API gerekmez; şifreleme, şema, kayıt/giriş ve kimlik bilgisi gidiş-dönüşü kilitlenir.
 */

require __DIR__ . '/../lib/crypto.php';
require __DIR__ . '/../lib/db.php';
require __DIR__ . '/../lib/auth.php';
require __DIR__ . '/../lib/integration.php';
require __DIR__ . '/../lib/trendyol.php';
require __DIR__ . '/../lib/hb.php';
require __DIR__ . '/../lib/sync.php';

$passed = 0;
$failed = 0;

function check(string $label, string $actual, string $expected): void {
    global $passed, $failed;
    if ($actual === $expected) { $passed++; }
    else { $failed++; fwrite(STDERR, "  ✗ {$label}: beklenen \"{$expected}\", alınan \"{$actual}\"\n"); }
}

/* --- 1) Şifreleme (AES-256-GCM) --- */
{
    $plain = 'secret-api-key-123';
    $enc = covisca_encrypt($plain);
    check('şifreli != düz', $enc === $plain ? '1' : '0', '0');
    check('gidiş-dönüş', covisca_decrypt($enc), $plain);
    $enc2 = covisca_encrypt($plain);
    check('iv rastgele (farklı)', $enc === $enc2 ? '0' : '1', '1');
    check('ikinci şifre çözülür', covisca_decrypt($enc2), $plain);
    check('boş metin gidiş-dönüşü', covisca_decrypt(covisca_encrypt('')), '');
    check('anahtar 32 bayt', (string)strlen(covisca_enc_key()), '32');
    $threw = false;
    try { covisca_decrypt('abc'); } catch (RuntimeException $e) { $threw = true; }
    check('hatalı yük hata verir', $threw ? '1' : '0', '1');
}

/* --- 2) SQLite şeması --- */
{
    $mem = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    covisca_migrate($mem);
    $tables = $mem->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'")
        ->fetchAll(PDO::FETCH_COLUMN);
    foreach (['users', 'integrations', 'products', 'cost_history'] as $t) {
        check('tablo ' . $t, in_array($t, $tables, true) ? '1' : '0', '1');
    }
}

/* --- 3) Üyelik (kayıt/giriş) --- */
{
    $mem = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    covisca_migrate($mem);

    $r = auth_register($mem, 'test@covisca.com', '12345678');
    check('kayıt ok', $r['ok'] ? '1' : '0', '1');

    $dup = auth_register($mem, 'test@covisca.com', '87654321');
    check('mükerrer reddedilir', $dup['ok'] ? '0' : '1', '1');

    $badMail = auth_register($mem, 'gecersiz', '12345678');
    check('geçersiz e-posta reddedilir', $badMail['ok'] ? '0' : '1', '1');

    $shortPw = auth_register($mem, 'kisa@covisca.com', '123');
    check('kısa parola reddedilir', $shortPw['ok'] ? '0' : '1', '1');

    $login = auth_login($mem, 'test@covisca.com', '12345678');
    check('giriş ok', $login['ok'] ? '1' : '0', '1');

    $wrongPw = auth_login($mem, 'test@covisca.com', 'yanlis-parola');
    check('yanlış parola reddedilir', $wrongPw['ok'] ? '0' : '1', '1');

    $unknown = auth_login($mem, 'yok@covisca.com', '12345678');
    check('bilinmeyen e-posta reddedilir', $unknown['ok'] ? '0' : '1', '1');

    $hashStored = $mem->query('SELECT password_hash FROM users WHERE id = 1')->fetchColumn();
    check('parola hash saklanır (düz değil)', strpos((string)$hashStored, '12345678') === false ? '1' : '0', '1');
}

/* --- 4) Entegrasyon (şifreli saklama + çözme) --- */
{
    $mem = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    covisca_migrate($mem);
    auth_register($mem, 'user@covisca.com', '12345678');
    $uid = (int)$mem->lastInsertId();

    $s = integration_save($mem, $uid, 'trendyol', '1000', 'key-xyz', 'secret-abc');
    check('entegrasyon kaydı ok', $s['ok'] ? '1' : '0', '1');

    $creds = integration_credentials($mem, $uid, 'trendyol');
    check('seller_id çözülür', (string)$creds['seller_id'], '1000');
    check('api_key çözülür', (string)$creds['api_key'], 'key-xyz');
    check('api_secret çözülür', (string)$creds['api_secret'], 'secret-abc');

    // veritabanında düz metin saklanmamalı
    $raw = $mem->query('SELECT api_key_enc FROM integrations LIMIT 1')->fetchColumn();
    check('db üstünde düz metin yok', strpos((string)$raw, 'key-xyz') === false ? '1' : '0', '1');

    // upsert: aynı marketplace ikinci kayıt yeni kayıt açmaz
    $s2 = integration_save($mem, $uid, 'trendyol', '1000', 'key-2', 'secret-2');
    check('upsert aynı id', (string)$s2['id'], (string)$s['id']);
    $creds2 = integration_credentials($mem, $uid, 'trendyol');
    check('upsert günceller', (string)$creds2['api_key'], 'key-2');

    $empty = integration_save($mem, $uid, 'hepsiburada', '', '', '');
    check('boş alanlar reddedilir', $empty['ok'] ? '0' : '1', '1');
}

/* --- 5) İstemci kimlik başlıkları + uç adresleri --- */
{
    $t = trendyol_auth_headers('9999', 'keyX', 'secretY');
    check('trendyol Basic', $t['Authorization'], 'Basic ' . base64_encode('keyX:secretY'));
    check('trendyol User-Agent', $t['User-Agent'], '9999 - SelfIntegration');
    check('trendyol sipariş yolu', trendyol_orders_path('9999'), '/order/sellers/9999/orders');
    check('trendyol onaylı ürün yolu', trendyol_approved_products_path('9999'), '/product/sellers/9999/products/approved');

    $h = hb_auth_headers('123', 'u', 'p');
    check('hb Basic', $h['Authorization'], 'Basic ' . base64_encode('u:p'));
    check('hb User-Agent', $h['User-Agent'], '123 - SelfIntegration');
    check('hb ürün yolu', hb_products_path('123'), '/product/api/products/merchantid/123');
    check('hb sipariş yolu', hb_orders_path('123'), '/orders/api/orders/merchantid/123');
}

/* --- 6) Mağaza bağlama akışı (kaydet + doğrula + durum) --- */
{
    $mem = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    covisca_migrate($mem);
    auth_register($mem, 'conn@covisca.com', '12345678');
    $uid = (int)$mem->lastInsertId();

    $ok = integration_connect($mem, $uid, 'trendyol', '10', 'key', 'sec', function () {
        return ['ok' => true];
    });
    check('connect kaydetti', $ok['ok'] ? '1' : '0', '1');
    check('connect bağlı', $ok['connected'] ? '1' : '0', '1');
    $status = $mem->query('SELECT status FROM integrations WHERE id = ' . (int)$ok['id'])->fetch();
    check('connect durum ok', (string)$status['status'], 'ok');

    $fail = integration_connect($mem, $uid, 'hepsiburada', '20', 'key2', 'sec2', function () {
        return ['ok' => false, 'error' => '401 reddedildi'];
    });
    check('connect hatalıda bağlı değil', $fail['connected'] ? '0' : '1', '1');
    $status2 = $mem->query('SELECT status, last_error FROM integrations WHERE id = ' . (int)$fail['id'])->fetch();
    check('connect durum error', (string)$status2['status'], 'error');
    check('connect hata mesajı saklandı', (string)$status2['last_error'], '401 reddedildi');
}

/* --- 7) Senkron: normalize + upsert --- */
{
    $mem = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    covisca_migrate($mem);
    auth_register($mem, 'sync@covisca.com', '12345678');
    $uid = (int)$mem->lastInsertId();

    $r = sync_upsert_products($mem, $uid, 'trendyol', [
        ['barcode' => '1001', 'name' => 'Kılıf', 'category' => 'Aksesuar', 'price' => 150, 'cargo' => 40, 'commission_rate' => 22],
        ['barcode' => '', 'name' => 'boş', 'price' => 1],
        ['barcode' => '1002', 'name' => 'Şarj', 'price' => 200],
    ]);
    check('sync upsert adedi', (string)$r['upserted'], '2');
    check('sync skipped adedi', (string)$r['skipped'], '1');

    sync_upsert_products($mem, $uid, 'trendyol', [['barcode' => '1001', 'name' => 'Kılıf v2', 'price' => 140]]);
    $cnt = (int)$mem->query('SELECT COUNT(*) FROM products')->fetchColumn();
    check('sync güncelleme yeni satır açmaz', (string)$cnt, '2');
    $p = $mem->query("SELECT name, price FROM products WHERE barcode = '1001'")->fetch();
    check('sync günceller name', (string)$p['name'], 'Kılıf v2');
    check('sync günceller price', (string)(float)$p['price'], '140');
}

if ($failed > 0) {
    fwrite(STDERR, "{$failed} kontrol BAŞARISIZ.\n");
    exit(1);
}
echo "✔ PHP backend temeli testi geçti: {$passed} kontrol.\n";
