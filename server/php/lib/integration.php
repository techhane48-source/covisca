<?php
declare(strict_types=1);

/*
 * covisca — mağaza bağlama (entegrasyon) kayıtları.
 * API anahtarları veritabanına şifreli (AES-256-GCM) yazılır; düz metin hiç saklanmaz.
 */

/**
 * @return array{ok:bool, id?:int, error?:string}
 */
function integration_save(PDO $db, int $userId, string $marketplace, string $sellerId, string $apiKey, string $apiSecret, string $storeName = ''): array {
    $marketplace = $marketplace === 'hepsiburada' ? 'hepsiburada' : 'trendyol';
    $storeName = trim($storeName) !== '' ? $storeName : 'Mağaza ' . $sellerId;
    $sellerId = trim($sellerId);
    if ($sellerId === '' || $apiKey === '' || $apiSecret === '') {
        return ['ok' => false, 'error' => 'Satıcı ID, API anahtarı ve şifre zorunludur.'];
    }
    $storeName = trim(preg_replace('/\s+/u', ' ', $storeName) ?? $storeName);
    if (mb_strlen($storeName) > 120) $storeName = mb_substr($storeName, 0, 120);

    $keyEnc = covisca_encrypt($apiKey);
    $secretEnc = covisca_encrypt($apiSecret);

    // Mağaza kimliği: aynı kullanıcı aynı pazaryerinde FARKLI satıcı mağazaları ekleyebilir.
    $st = $db->prepare('SELECT id FROM integrations WHERE user_id = ? AND marketplace = ? AND seller_id = ?');
    $st->execute([$userId, $marketplace, $sellerId]);
    $row = $st->fetch();

    if ($row) {
        $up = $db->prepare("UPDATE integrations SET api_key_enc = ?, api_secret_enc = ?, store_name = ?, status = 'pending' WHERE id = ?");
        $up->execute([$keyEnc, $secretEnc, $storeName, (int)$row['id']]);
        return ['ok' => true, 'id' => (int)$row['id']];
    }

    $ins = $db->prepare('INSERT INTO integrations (user_id, marketplace, seller_id, api_key_enc, api_secret_enc, store_name) VALUES (?, ?, ?, ?, ?, ?)');
    $ins->execute([$userId, $marketplace, $sellerId, $keyEnc, $secretEnc, $storeName]);
    return ['ok' => true, 'id' => (int)$db->lastInsertId()];
}

/**
 * Kayıtlı kimlik bilgilerini çözer (düz metin). Kayıt yoksa null.
 * @return array{seller_id:string, api_key:string, api_secret:string}|null
 */
function integration_credentials(PDO $db, int $userId, string $marketplace): ?array {
    $marketplace = $marketplace === 'hepsiburada' ? 'hepsiburada' : 'trendyol';
    $st = $db->prepare('SELECT seller_id, api_key_enc, api_secret_enc FROM integrations WHERE user_id = ? AND marketplace = ? AND status = \'ok\' ORDER BY id DESC LIMIT 1');
    $st->execute([$userId, $marketplace]);
    $row = $st->fetch();
    if (!$row) {
        // ok durumda yoksa arşivdekileri dene (eski müşteriler)
        $st = $db->prepare('SELECT seller_id, api_key_enc, api_secret_enc FROM integrations WHERE user_id = ? AND marketplace = ? ORDER BY id DESC LIMIT 1');
        $st->execute([$userId, $marketplace]);
        $row = $st->fetch();
    }
    if (!$row) return null;
    return [
        'seller_id' => (string)$row['seller_id'],
        'api_key' => covisca_decrypt((string)$row['api_key_enc']),
        'api_secret' => covisca_decrypt((string)$row['api_secret_enc']),
    ];
}

/**
 * Mağaza bağlama akışı: kaydet (şifreli) → testConnection → durum kaydet.
 * $tester, (sellerId, apiKey, apiSecret) => ['ok'=>bool, 'error'=>?string]. Canlı çağrı dışarıdan
 * enjekte edilir ki testte sahte fonksiyonla doğrulanabilir, gerçekte trendyol_test_connection kullanılır.
 *
 * @return array{ok:bool, id?:int, connected?:bool, error?:string}
 */
function integration_connect(PDO $db, int $userId, string $marketplace, string $sellerId, string $apiKey, string $apiSecret, callable $tester, string $storeName = ''): array {
    $saved = integration_save($db, $userId, $marketplace, $sellerId, $apiKey, $apiSecret, $storeName);
    if (!$saved['ok']) {
        return $saved; // {'ok':false,'error':...}
    }
    $id = (int)$saved['id'];

    $test = $tester($sellerId, $apiKey, $apiSecret);

    // Mağaza adını Trendyol API'den otomatik çek (kullanıcı girmese bile)
    $autoName = '';
    if (!empty($test['ok']) && $marketplace === 'trendyol') {
        try {
            $si = trendyol_get_supplier_info(TRENDYOL_BASE_PROD, $sellerId, $apiKey, $apiSecret);
            if (!empty($si['ok']) && trim($si['store_name']) !== '') $autoName = trim($si['store_name']);
        } catch (Throwable $e) { /* otomatik ad alınamazsa mevcut isim korunur */ }
    }
    if ($autoName !== '') {
        $db->prepare('UPDATE integrations SET store_name = ? WHERE id = ?')->execute([$autoName, $id]);
    }

    $st = $db->prepare('UPDATE integrations SET status = ?, last_error = ?, last_sync_at = NULL WHERE id = ?');

    if (!empty($test['ok'])) {
        $st->execute(['ok', null, $id]);
        // Yeni mağaza: ürünleri hemen çekmek için arka planda TAM senkron kuyruğa alınır.
        // (cron normalde 30 dk'da bir ve yalnız ilk turda ürün çeker; müşteri beklememeli)
        try {
            require_once __DIR__ . '/resilience.php';
            job_enqueue($db, 'sync', ['integration_id' => $id, 'full' => true], "integration:{$id}");
        } catch (Throwable $e) { /* kuyruk yazılamazsa cron sonraki turda tam senkron yapar */ }
        return ['ok' => true, 'id' => $id, 'connected' => true, 'store_name' => $autoName !== '' ? $autoName : (string)$storeName];
    }

    $err = is_string($test['error'] ?? null) ? $test['error'] : 'Bağlantı doğrulanamadı.';
    $st->execute(['error', $err, $id]);
    return ['ok' => true, 'id' => $id, 'connected' => false, 'error' => $err];
}
