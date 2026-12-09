<?php
declare(strict_types=1);

/*
 * covisca — Buybox: rakip mağaza sayfasını okuyup ürün ID'siyle eşleştirir.
 * Trendyol ürün kartı ID'si (p-<id>) tüm satıcılarda aynıdır; fiyat karşılaştırması bunun üzerinden yapılır.
 */

require_once __DIR__ . '/db.php';

/** HTML'den ürün kartlarını ayrıştırır. */
function buybox_parse_html(string $html, string $url = ''): array {
    $storeId = '';
    if (preg_match('/-m-(\d+)/', $url, $m)) $storeId = $m[1];
    $storeName = '';
    if (preg_match('/magaza\/([a-z0-9\-]+)-m-\d+/i', $url, $m)) $storeName = $m[1];

    $offers = [];
    $seen = [];
    if (preg_match_all('/<a\b[^>]*href="([^"]*-p-(\d+)[^"]*)"[^>]*>(.*?)<\/a>/is', $html, $matches, PREG_SET_ORDER)) {
        foreach ($matches as $m) {
            $href = html_entity_decode($m[1], ENT_QUOTES, 'UTF-8');
            $pid = (string)$m[2];
            if (isset($seen[$pid])) continue;
            $text = trim(preg_replace('/\s+/u', ' ', strip_tags($m[3])) ?? '');
            if ($text === '') continue;

            $price = null;
            if (preg_match_all('/(\d{1,3}(?:\.\d{3})*,\d{2})\s*TL/u', $text, $pm)) {
                $price = (float)str_replace(['.', ','], ['', '.'], end($pm[1]));
            }
            if ($price === null) continue;

            if ($storeId === '' && preg_match('/merchantId=(\d+)/', $href, $mm)) $storeId = $mm[1];

            $title = $text;
            if (preg_match('/<h2[^>]*>(.*?)<\/h2>/is', $m[3], $hm)) {
                $title = trim(strip_tags($hm[1]));
            } elseif (mb_strlen($title) > 120) {
                $title = mb_substr($title, 0, 120);
            }

            $seen[$pid] = true;
            $offers[] = ['product_id' => $pid, 'title' => $title, 'price' => $price, 'url' => $href];
        }
    }

    return ['ok' => $offers !== [], 'store_id' => $storeId, 'store_name' => $storeName, 'offers' => $offers,
            'error' => $offers === [] ? 'HTML içinde ürün kartı bulunamadı.' : null];
}

/** Mağaza sayfasını indirir ve ürün kartlarını ayrıştırır (Trendyol bot koruması 403 dönebilir). */
function buybox_fetch_store(string $url): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT => 45,
        CURLOPT_ENCODING => '',
        CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
        CURLOPT_HTTPHEADER => [
            'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,*/*;q=0.8',
            'Accept-Language: tr-TR,tr;q=0.9,en;q=0.8',
            'Sec-Fetch-Dest: document', 'Sec-Fetch-Mode: navigate', 'Sec-Fetch-Site: none', 'Sec-Fetch-User: ?1',
            'Upgrade-Insecure-Requests: 1',
        ],
    ]);
    $html = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if (!is_string($html) || $code >= 400) {
        return ['ok' => false, 'error' => 'Trendyol sunucudan sayfayı vermedi (HTTP ' . $code . '). Sayfayı tarayıcıda açıp HTML\'i yapıştır.', 'offers' => []];
    }
    return buybox_parse_html($html, $url);
}

/** Teklifleri kaydeder (aynı mağaza için eskileri günceller). */
function buybox_save_offers(PDO $db, int $userId, string $storeId, string $storeName, array $offers): int {
    $st = $db->prepare(
        "INSERT INTO buybox_offers (user_id, store_id, store_name, product_id, title, price, url, fetched_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, datetime('now'))
         ON CONFLICT(user_id, store_id, product_id) DO UPDATE SET
             title = excluded.title, price = excluded.price, url = excluded.url, fetched_at = datetime('now')"
    );
    $own = !$db->inTransaction();
    if ($own) $db->beginTransaction();
    try {
        foreach ($offers as $o) {
            $st->execute([$userId, $storeId, $storeName, (string)$o['product_id'], (string)$o['title'], (float)$o['price'], (string)$o['url']]);
        }
        if ($own) $db->commit();
    } catch (Throwable $e) {
        if ($own && $db->inTransaction()) $db->rollBack();
        throw $e;
    }
    return count($offers);
}

/**
 * Bizim ürünlerle rakip teklifleri eşleştirir (aynı ürün ID).
 * @return array<int, array>
 */
function buybox_matches(PDO $db, int $userId, ?string $storeId = null): array {
    $sql = "SELECT p.barcode, p.name, p.product_id, p.price, p.cost, p.cost_vat, p.desi, p.kdv, p.commission_rate,
                   b.store_id, b.store_name, b.title AS competitor_title, MIN(b.price) AS competitor_price, b.fetched_at
            FROM buybox_offers b
            JOIN products p ON p.user_id = b.user_id AND p.product_id = b.product_id AND p.marketplace = 'trendyol'
            WHERE b.user_id = ?";
    $args = [$userId];
    if ($storeId !== null && $storeId !== '') { $sql .= ' AND b.store_id = ?'; $args[] = $storeId; }
    $sql .= " GROUP BY p.user_id, p.product_id, p.barcode ORDER BY p.product_id, p.price ASC";
    $st = $db->prepare($sql);
    $st->execute($args);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);

    // Ürün başına en ucuz bizim varyantı baz al
    $best = [];
    foreach ($rows as $r) {
        $pid = (string)$r['product_id'];
        if (!isset($best[$pid]) || (float)$r['price'] < (float)$best[$pid]['price']) $best[$pid] = $r;
    }
    return array_values($best);
}
