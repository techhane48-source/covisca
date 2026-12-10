<?php
declare(strict_types=1);


if (PHP_SAPI !== 'cli') { http_response_code(403); exit("Bu betik yalnızca komut satırından çalıştırılabilir.\n"); }
/*
 * Geçici: tek kullanıcı için tam senkron (kargo tahmini + fatura mutabakatı yenilensin).
 * Kullanım: php resync-user.php <userId> [pencere=14]
 */

require_once __DIR__ . '/lib/crypto.php';
require_once __DIR__ . '/lib/db.php';
require_once __DIR__ . '/lib/integration.php';
require_once __DIR__ . '/lib/sync_run.php';

$uid = (int)($argv[1] ?? 0);
$windows = (int)($argv[2] ?? COVISCA_ORDER_WINDOWS);
if ($uid <= 0) { fwrite(STDERR, "kullanim: php resync-user.php <userId> [pencere]\n"); exit(2); }

$db = covisca_db();
$st = $db->prepare("SELECT id, seller_id, api_key_enc, api_secret_enc FROM integrations WHERE user_id = ? AND marketplace = 'trendyol'");
$st->execute([$uid]);
$it = $st->fetch(PDO::FETCH_ASSOC);
if (!$it) { fwrite(STDERR, "entegrasyon yok\n"); exit(1); }

$creds = [
    'seller_id' => (string)$it['seller_id'],
    'api_key' => (string)covisca_decrypt((string)$it['api_key_enc']),
    'api_secret' => (string)covisca_decrypt((string)$it['api_secret_enc']),
];

$t0 = microtime(true);
$r = sync_trendyol_locked($db, $uid, $creds, (int)$it['id'], null, ['products' => false, 'windows' => $windows, 'invoices' => true]);
echo "user=$uid sonuc=" . json_encode($r, JSON_UNESCAPED_UNICODE) . " sure=" . round(microtime(true) - $t0, 1) . "s\n";
