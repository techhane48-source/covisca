<?php
declare(strict_types=1);

/*
 * covisca — istek işleyicileri (salt mantık, HTTP'den bağımsız).
 * Router bu fonksiyonları çağırır; test de HTTP olmadan bunları doğrular.
 * Mağaza bağlama testi, canlı testConnection yerine enjekte edilebilir tester ile kilitlenir.
 */

require_once __DIR__ . '/products.php';
require_once __DIR__ . '/experience.php';

/** @return array{ok:bool, id?:int, error?:string} */
function handle_register(PDO $db, array $input): array {
    $r = auth_register(
        $db,
        (string)($input['email'] ?? ''),
        (string)($input['password'] ?? ''),
        (string)($input['name'] ?? '')
    );
    // KVKK: kayıt sırasında yürürlükteki hukuki sürümlerin kabulü kayda geçer (pazarlama izni hariç).
    if (!empty($r['ok'])) {
        $ip = function_exists('verify_client_ip') ? verify_client_ip() : '';
        consents_accept_required($db, (int)$r['id'], 'register', $ip);
    }
    return $r;
}

/** @return array{ok:bool, id?:int, email?:string, error?:string} */
function handle_login(PDO $db, array $input): array {
    return auth_login($db, (string)($input['email'] ?? ''), (string)($input['password'] ?? ''));
}

/**
 * Kayıtlı kullanıcının mağaza bağlama isteği: kaydet + testConnection + durum.
 * $tester enjekte edilmezse canlı teste gider (trendyol/hb test_connection).
 *
 * @return array{ok:bool, id?:int, connected?:bool, error?:string}
 */
function handle_integration_save(PDO $db, int $userId, array $input, ?callable $tester = null): array {
    $marketplace = (($input['marketplace'] ?? 'trendyol') === 'hepsiburada') ? 'hepsiburada' : 'trendyol';

    if ($tester === null) {
        $tester = function (string $sellerId, string $apiKey, string $apiSecret) use ($marketplace): array {
            return $marketplace === 'hepsiburada'
                ? hb_test_connection($sellerId, $apiKey, $apiSecret)
                : trendyol_test_connection($sellerId, $apiKey, $apiSecret);
        };
    }

    return integration_connect(
        $db,
        $userId,
        $marketplace,
        (string)($input['seller_id'] ?? ''),
        (string)($input['api_key'] ?? ''),
        (string)($input['api_secret'] ?? ''),
        $tester,
        (string)($input['store_name'] ?? '')
    );
}

/** @return array{ok:bool, error?:string} */
function handle_product_set_cost(PDO $db, int $userId, array $input): array {
    $marketplace = (($input['marketplace'] ?? 'trendyol') === 'hepsiburada') ? 'hepsiburada' : 'trendyol';
    $barcode = trim((string)($input['barcode'] ?? ''));
    $cost = (array_key_exists('cost', $input) && $input['cost'] !== '') ? (float)$input['cost'] : null;
    $cargo = (array_key_exists('cargo', $input) && $input['cargo'] !== '') ? (float)$input['cargo'] : null;
    return product_set_cost($db, $userId, $marketplace, $barcode, $cost, $cargo);
}

/** @return array{ok:bool, error?:string} */
function handle_product_set_desi(PDO $db, int $userId, array $input): array {
    $marketplace = (($input['marketplace'] ?? 'trendyol') === 'hepsiburada') ? 'hepsiburada' : 'trendyol';
    $barcode = trim((string)($input['barcode'] ?? ''));
    $desi = (array_key_exists('desi', $input) && $input['desi'] !== '') ? (float)$input['desi'] : null;
    return product_set_desi($db, $userId, $marketplace, $barcode, $desi);
}

/** @return array{ok:int, fail:int, errors:array<string>} */
function handle_product_set_desis_bulk(PDO $db, int $userId, array $input): array {
    $marketplace = (($input['marketplace'] ?? 'trendyol') === 'hepsiburada') ? 'hepsiburada' : 'trendyol';
    $rows = [];
    foreach ((array)($input['rows'] ?? []) as $r) {
        $rows[] = [
            'barcode' => (string)($r['barcode'] ?? ''),
            'desi' => isset($r['desi']) && $r['desi'] !== '' ? (float)$r['desi'] : null,
        ];
    }
    return product_set_desis_bulk($db, $userId, $marketplace, $rows);
}

/* ---- Şifresiz PIN girişi ---- */

/**
 * Adım 1: e-posta → giriş kodu (6 hane, 5 dk, tek kullanımlık).
 * Hesap yoksa / doğrulanmamışsa açıkça söyler (B2B panel; kayıt ekranı zaten yol gösterir).
 */
function handle_login_pin_request(PDO $db, array $input): array {
    $email = mb_strtolower(trim((string)($input['email'] ?? '')));
    if ($email === '' || !str_contains($email, '@')) return ['ok' => false, 'error' => 'Geçerli bir e-posta girin.'];
    $ip = verify_client_ip();

    // IP bazlı kaba sınır (15 dk'da 8 istek) — verify_issue'ın saatlik limitine ek olarak
    $st = $db->prepare("SELECT COUNT(*) FROM auth_throttle WHERE kind = 'pin_ip' AND ip = ? AND created_at >= ?");
    $st->execute([$ip, gmdate('Y-m-d H:i:s', time() - 900)]);
    if ((int)$st->fetchColumn() >= 8) {
        return ['ok' => false, 'error' => 'Çok fazla istek. 15 dakika sonra tekrar deneyin.'];
    }
    $db->prepare("INSERT INTO auth_throttle (kind, ident, ip, created_at) VALUES ('pin_ip', ?, ?, ?)")
        ->execute([$email, $ip, gmdate('Y-m-d H:i:s')]);

    $st = $db->prepare('SELECT id, email_verified_at FROM users WHERE lower(email) = ? LIMIT 1');
    $st->execute([$email]);
    $u = $st->fetch(PDO::FETCH_ASSOC);
    if (!$u) return ['ok' => false, 'error' => 'Bu e-posta ile kayıtlı hesap bulunamadı. Kayıt olabilirsiniz.'];
    if (empty($u['email_verified_at'])) {
        return ['ok' => false, 'error' => 'E-posta adresiniz doğrulanmamış.', 'verify' => '/dogrula'];
    }

    $issued = verify_issue($db, (int)$u['id'], $ip, 'login');
    if (empty($issued['ok'])) return $issued; // 60 sn yeniden gönderim / saatlik limit

    $sent = mail_event_login_code($db, (int)$u['id'], $email, (string)$issued['code']);
    if (!$sent) {
        return ['ok' => false, 'error' => 'E-posta gönderilemedi. Birkaç dakika sonra tekrar deneyin.'];
    }
    return ['ok' => true, 'step' => 'code', 'sent' => true];
}

/**
 * Adım 2: kod → oturum. Kod doğrulanırsa oturum açılır (parola gerekmez).
 */
function handle_login_pin_verify(PDO $db, array $input): array {
    $email = mb_strtolower(trim((string)($input['email'] ?? '')));
    $code = (string)($input['code'] ?? '');
    $st = $db->prepare('SELECT id FROM users WHERE lower(email) = ? LIMIT 1');
    $st->execute([$email]);
    $uid = (int)($st->fetchColumn() ?: 0);
    if ($uid <= 0) return ['ok' => false, 'error' => 'Oturum doğrulaması başarısız. Tekrar deneyin.'];

    $r = verify_check($db, $uid, $code, 'login');
    if (empty($r['ok'])) return $r;
    if (!user_is_verified($db, $uid)) return ['ok' => false, 'error' => 'E-posta adresiniz doğrulanmamış.', 'verify' => '/dogrula'];

    covisca_login_user($uid, $email, user_session_epoch($db, $uid));

    // Gerçek yeni cihaz bildirimi (giriş akışıyla aynı davranış)
    $ip = verify_client_ip();
    $ua = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
    $dev = device_register($db, $uid, $ua, $ip);
    if (!empty($dev['notify'])) {
        mail_event_new_device($db, $uid, (string)$dev['label'], $ip);
    }
    return ['ok' => true, 'redirect' => '/panel'];
}

/** @return array{ok:bool, products:array} */
function handle_products_list(PDO $db, int $userId, array $input): array {    $marketplace = (($input['marketplace'] ?? 'trendyol') === 'hepsiburada') ? 'hepsiburada' : 'trendyol';
    return ['ok' => true, 'products' => products_with_profit($db, $userId, $marketplace)];
}

/** @return array{ok:bool, summary:array} */
function handle_dashboard(PDO $db, int $userId, array $input): array {
    $marketplace = (($input['marketplace'] ?? 'trendyol') === 'hepsiburada') ? 'hepsiburada' : 'trendyol';
    return [
        'ok' => true,
        'summary' => dashboard_summary($db, $userId, $marketplace),
        'orders' => orders_summary($db, $userId, $marketplace),
    ];
}

/** @return array{ok:bool, summary:array} */
function handle_orders_summary(PDO $db, int $userId, array $input): array {
    $marketplace = (($input['marketplace'] ?? 'trendyol') === 'hepsiburada') ? 'hepsiburada' : 'trendyol';
    return ['ok' => true, 'summary' => orders_summary($db, $userId, $marketplace)];
}

/** @return array{ok:bool, orders:array} */
function handle_orders_list(PDO $db, int $userId, array $input): array {
    $marketplace = (($input['marketplace'] ?? 'trendyol') === 'hepsiburada') ? 'hepsiburada' : 'trendyol';
    $limit = isset($input['limit']) ? max(1, (int)$input['limit']) : 300;
    return ['ok' => true, 'orders' => orders_list($db, $userId, $marketplace, $limit)];
}
