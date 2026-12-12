<?php
declare(strict_types=1);

/*
 * covisca — ürün kapak fotoğrafı yardımcıları (Trendyol CDN, products.image_url).
 */

/** Barkod listesi için ürün görsel adresi haritası (tek sorgu). @return array<string,string> */
function products_image_map(PDO $db, int $userId, string $marketplace, array $barcodes): array {
    $marketplace = $marketplace === 'hepsiburada' ? 'hepsiburada' : 'trendyol';
    $barcodes = array_values(array_unique(array_filter(
        array_map(static fn($b) => trim((string)$b), $barcodes),
        static fn($b) => $b !== ''
    )));
    if (!$barcodes) return [];
    $in = implode(',', array_fill(0, count($barcodes), '?'));
    try {
        $st = $db->prepare("SELECT barcode, image_url FROM products WHERE user_id = ? AND marketplace = ? AND barcode IN ($in) AND image_url IS NOT NULL AND image_url <> ''");
        $st->execute(array_merge([$userId, $marketplace], $barcodes));
        $m = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { $m[(string)$r['barcode']] = (string)$r['image_url']; }
        return $m;
    } catch (Throwable $e) {
        return [];
    }
}

/** Ürün hücresi görseli: fotoğraf varsa <img>, yoksa baş harf. */
function prod_img(string $url, string $fallback): string {
    $e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
    if (trim($url) !== '') {
        return '<span class="pimg"><img src="' . $e($url) . '" alt="" loading="lazy" onerror="this.remove()"></span>';
    }
    return '<span class="pimg">' . $e($fallback !== '' ? $fallback : '?') . '</span>';
}
