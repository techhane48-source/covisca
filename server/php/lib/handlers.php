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

/** @return array{ok:bool, products:array} */
function handle_products_list(PDO $db, int $userId, array $input): array {
    $marketplace = (($input['marketplace'] ?? 'trendyol') === 'hepsiburada') ? 'hepsiburada' : 'trendyol';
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
