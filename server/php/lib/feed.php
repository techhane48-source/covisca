<?php
declare(strict_types=1);

/*
 * covisca — XML / CSV besleme (feed) içe aktarma.
 * Amaç: Trendyol/ERP XML'inden maliyet, stok, fiyat ve desi bilgisini periyodik çekmek.
 *
 * Desteklenen biçimler:
 *  - XML: tekrar eden ürün düğümleri (barkod + alanlar). Yaygın etiket adları otomatik tanınır.
 *  - CSV: başlık satırı olan virgül/noktalı virgül/sekme ayrımlı dosyalar.
 *
 * Güvenlik: yalnız http(s), 20 MB üst sınır, 30 sn zaman aşımı, yönlendirme takibi açık.
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/products.php';
require_once __DIR__ . '/settings.php';

const FEED_MAX_BYTES = 20 * 1024 * 1024;

/**
 * SSRF koruması: yalnız genel (public) IP'lere izin verir.
 * Özel/ayrılmış aralıklar (127/8, 10/8, 172.16/12, 192.168/16, 169.254/16, ::1, fc00::/7 …)
 * reddedilir. Yönlendirme takibi kapalıdır (redirect ile atlatma engellenir).
 * @return array{ok:bool, ip?:string, host?:string, port?:int, error?:string}
 */
function feed_url_guard(string $url): array {
    $p = parse_url($url);
    if (!is_array($p) || !in_array(strtolower((string)($p['scheme'] ?? '')), ['http', 'https'], true)) {
        return ['ok' => false, 'error' => 'Adres http(s) ile başlamalı.'];
    }
    $host = (string)($p['host'] ?? '');
    if ($host === '') return ['ok' => false, 'error' => 'Adres geçersiz.'];

    $lower = strtolower($host);
    if ($lower === 'localhost' || str_ends_with($lower, '.localhost') || str_ends_with($lower, '.internal')) {
        return ['ok' => false, 'error' => 'Bu adres güvenlik nedeniyle kullanılamaz.'];
    }

    $port = (int)($p['port'] ?? (strtolower((string)$p['scheme']) === 'https' ? 443 : 80));

    // IP doğrudan yazıldıysa DNS'e gerek yok.
    if (filter_var($host, FILTER_VALIDATE_IP)) {
        $ips = [$host];
    } else {
        $ips = [];
        $v4 = @gethostbynamel($host);
        if (is_array($v4)) $ips = $v4;
        $v6 = @dns_get_record($host, DNS_AAAA);
        if (is_array($v6)) {
            foreach ($v6 as $rec) if (!empty($rec['ipv6'])) $ips[] = (string)$rec['ipv6'];
        }
    }
    if (!$ips) return ['ok' => false, 'error' => 'Adres çözümlenemedi.'];

    foreach ($ips as $ip) {
        if (!filter_var($ip, FILTER_VALIDATE_IP)) return ['ok' => false, 'error' => 'Geçersiz IP.'];
        $public = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
        if ($public === false) {
            return ['ok' => false, 'error' => 'Yalnız herkese açık adresler kullanılabilir.'];
        }
    }

    return ['ok' => true, 'ip' => $ips[0], 'host' => $host, 'port' => $port];
}

/** URL'den içerik indirir. @return array{ok:bool, body?:string, error?:string, http?:int} */
function feed_fetch(string $url): array {
    $guard = feed_url_guard($url);
    if (empty($guard['ok'])) return ['ok' => false, 'error' => (string)($guard['error'] ?? 'Adres reddedildi.')];

    $ch = curl_init($url);
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,   // redirect ile SSRF atlatmasını engelle
        CURLOPT_TIMEOUT => 30,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_USERAGENT => 'covisca-feed/1.0',
        CURLOPT_MAXFILESIZE => FEED_MAX_BYTES,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ];
    // DNS rebinding'e karşı: çözümlenen IP'yi sabitle (yalnız IPv4).
    if (!empty($guard['ip']) && filter_var($guard['ip'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        $opts[CURLOPT_RESOLVE] = [$guard['host'] . ':' . $guard['port'] . ':' . $guard['ip']];
    }
    curl_setopt_array($ch, $opts);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = curl_error($ch);
    curl_close($ch);

    if ($body === false) return ['ok' => false, 'error' => 'İndirilemedi: ' . $err, 'http' => $code];
    if ($code >= 300 && $code < 400) return ['ok' => false, 'error' => 'Yönlendirme desteklenmiyor (HTTP ' . $code . ').', 'http' => $code];
    if ($code < 200 || $code >= 300) return ['ok' => false, 'error' => 'HTTP ' . $code, 'http' => $code];
    if (strlen((string)$body) > FEED_MAX_BYTES) return ['ok' => false, 'error' => 'Dosya çok büyük (20 MB üstü).'];
    return ['ok' => true, 'body' => (string)$body, 'http' => $code];
}

/** Metni küçük harfe indirir, Türkçe karakterleri sadeleştirir (etiket eşleme). */
function feed_key(string $s): string {
    $s = str_replace(['İ', 'I', 'ı'], ['i', 'i', 'i'], $s);
    $s = mb_strtolower(trim($s), 'UTF-8');
    $s = str_replace(['ş', 'ğ', 'ü', 'ö', 'ç'], ['s', 'g', 'u', 'o', 'c'], $s);
    return preg_replace('/[^a-z0-9]+/', '', $s) ?? '';
}

/** Alan adı eşlemeleri (feed_key uygulanmış). */
function feed_field_map(): array {
    return [
        'barcode' => ['barcode', 'barkod', 'stockcode', 'stokkodu', 'sku', 'merchantsku', 'code', 'urunbarkodu', 'ean'],
        'cost' => ['maliyet', 'cost', 'alisfiyati', 'alisfiyat', 'alis', 'purchaseprice', 'maliyetfiyati', 'urunkdvliMaliyet'],
        'stock' => ['stok', 'stock', 'quantity', 'adet', 'stokadedi', 'stockquantity', 'available', 'kalan', 'stocklevel'],
        'price' => ['fiyat', 'price', 'satisfiyati', 'satis', 'saleprice', 'listprice', 'liste', 'satisFiyati', 'psf', 'tsf'],
        'desi' => ['desi', 'dimensionalweight', 'desi̇', 'desi̇bilgisi', 'desimiktari'],
    ];
}

/** XML'i diziye çevirir (yerel düğüm adları, nitelikler @ ile). */
function feed_xml_to_array(string $xml): ?array {
    $prev = libxml_use_internal_errors(true);
    $doc = simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NOCDATA | LIBXML_NONET);
    libxml_use_internal_errors($prev);
    if ($doc === false) return null;
    $walk = function ($node) use (&$walk) {
        $out = [];
        foreach ($node->attributes() as $k => $v) $out['@' . (string)$k] = trim((string)$v);
        $children = $node->children();
        if (count($children) === 0) {
            $text = trim((string)$node);
            return $text !== '' ? $text : $out;
        }
        foreach ($children as $name => $child) {
            $val = $walk($child);
            if (array_key_exists($name, $out)) {
                if (!isset($out[$name][0]) || !is_array($out[$name]) || !array_is_list($out[$name])) {
                    $out[$name] = [$out[$name]];
                }
                $out[$name][] = $val;
            } else {
                $out[$name] = $val;
            }
        }
        return $out;
    };
    $res = $walk($doc);
    return is_array($res) ? $res : null;
}

/** Dizi içinde ürün kayıtlarını (barkod taşıyan düğümler) toplar. */
function feed_collect_items(array $data, array $map, int $depth = 0): array {
    if ($depth > 12) return [];
    $items = [];

    // Bir düğüm ürün mü? (barkod alanı olan düz dizi)
    $flat = [];
    foreach ($data as $k => $v) {
        if (is_scalar($v)) $flat[feed_key((string)$k)] = (string)$v;
    }
    $bc = null;
    foreach ($map['barcode'] as $alias) {
        if (isset($flat[$alias]) && $flat[$alias] !== '') { $bc = $flat[$alias]; break; }
    }
    if ($bc !== null) {
        $row = ['barcode' => $bc];
        foreach (['cost', 'stock', 'price', 'desi'] as $field) {
            foreach ($map[$field] as $alias) {
                if (isset($flat[$alias]) && $flat[$alias] !== '') { $row[$field] = $flat[$alias]; break; }
            }
        }
        $items[] = $row;
    }

    foreach ($data as $k => $v) {
        if (!is_array($v)) continue;
        if (array_is_list($v)) {
            foreach ($v as $child) {
                if (is_array($child)) $items = array_merge($items, feed_collect_items($child, $map, $depth + 1));
            }
        } else {
            $items = array_merge($items, feed_collect_items($v, $map, $depth + 1));
        }
    }
    return $items;
}

/** XML içeriğini satırlara çevirir. */
function feed_parse_xml(string $xml): array {
    $arr = feed_xml_to_array($xml);
    if ($arr === null) return [];
    $items = feed_collect_items($arr, feed_field_map());
    // Aynı barkod birden çok kez gelirse sonuncusu geçerli
    $out = [];
    foreach ($items as $it) $out[(string)$it['barcode']] = $it;
    return array_values($out);
}

/** CSV içeriğini satırlara çevirir (başlık eşlemeli). */
function feed_parse_csv(string $body): array {
    $body = preg_replace('/^\xEF\xBB\xBF/', '', $body) ?? $body;
    $lines = preg_split('/\r\n|\r|\n/', $body) ?: [];
    $lines = array_values(array_filter($lines, static fn($l) => trim((string)$l) !== ''));
    if (count($lines) < 2) return [];

    $delim = ';';
    $counts = [';' => substr_count($lines[0], ';'), ',' => substr_count($lines[0], ','), "\t" => substr_count($lines[0], "\t")];
    arsort($counts);
    $delim = (string)array_key_first($counts);
    if ($counts[$delim] === 0) $delim = ';';

    $header = array_map(static fn($h) => feed_key((string)$h), str_getcsv($lines[0], $delim, '"', ''));
    $map = feed_field_map();
    $col = [];
    foreach ($header as $i => $h) {
        foreach ($map as $field => $aliases) {
            if (isset($col[$field])) continue;
            if (in_array($h, $aliases, true)) $col[$field] = $i;
        }
    }
    if (!isset($col['barcode'])) return [];

    $out = [];
    foreach (array_slice($lines, 1) as $line) {
        $cells = str_getcsv($line, $delim, '"', '');
        $bc = trim((string)($cells[$col['barcode']] ?? ''));
        if ($bc === '') continue;
        $row = ['barcode' => $bc];
        foreach (['cost', 'stock', 'price', 'desi'] as $field) {
            if (!isset($col[$field])) continue;
            $v = trim((string)($cells[$col[$field]] ?? ''));
            if ($v !== '') $row[$field] = $v;
        }
        $out[$bc] = $row;
    }
    return array_values($out);
}

/** İçerikten biçimi tahmin edip satırlara çevirir. */
function feed_parse(string $body, string $format = 'auto'): array {
    $head = ltrim(substr($body, 0, 400));
    $isXml = str_starts_with($head, '<?xml') || str_starts_with($head, '<');
    if ($format === 'xml' || ($format === 'auto' && $isXml)) return feed_parse_xml($body);
    return feed_parse_csv($body);
}

/** Sayı ayrıştırma: "1.234,56" / "1234.56" / "₺1.234" → float|null */
function feed_num($v): ?float {
    if ($v === null) return null;
    $s = trim((string)$v);
    if ($s === '') return null;
    $s = str_replace(['₺', 'TL', ' ', "\u{00A0}"], '', $s);
    if (str_contains($s, ',') && str_contains($s, '.')) {
        // 1.234,56 → 1234.56
        $s = str_replace('.', '', $s);
        $s = str_replace(',', '.', $s);
    } elseif (str_contains($s, ',')) {
        $s = str_replace(',', '.', $s);
    }
    return is_numeric($s) ? (float)$s : null;
}

/**
 * Besleme satırlarını ürünlere uygular.
 * @param array<int,array{barcode:string, cost?:string, stock?:string, price?:string, desi?:string}> $rows
 * @param array{cost?:bool, stock?:bool, price?:bool, desi?:bool} $fields
 * @return array{matched:int, missing:int, updated:int, cost_changed:int, errors:array<string>}
 */
function feed_apply(PDO $db, int $userId, string $marketplace, array $rows, array $fields): array {
    $marketplace = $marketplace === 'hepsiburada' ? 'hepsiburada' : 'trendyol';
    $doCost = !empty($fields['cost']);
    $doStock = !empty($fields['stock']);
    $doPrice = !empty($fields['price']);
    $doDesi = !empty($fields['desi']);

    $find = $db->prepare('SELECT id, barcode, cost, stock, price, desi FROM products WHERE user_id = ? AND marketplace = ? AND barcode = ?');
    $upd = $db->prepare("UPDATE products SET cost = ?, stock = ?, price = ?, desi = ?, updated_at = datetime('now') WHERE id = ?");

    $matched = 0; $missing = 0; $updated = 0; $costChanged = 0; $errors = [];

    $db->beginTransaction();
    try {
        foreach ($rows as $r) {
            $bc = trim((string)($r['barcode'] ?? ''));
            if ($bc === '') continue;
            $find->execute([$userId, $marketplace, $bc]);
            $p = $find->fetch(PDO::FETCH_ASSOC);
            if (!$p) { $missing++; continue; }
            $matched++;

            $newCost = $p['cost'];
            if ($doCost && isset($r['cost'])) {
                $v = feed_num($r['cost']);
                if ($v !== null && $v >= 0) $newCost = $v;
            }
            $newStock = $p['stock'];
            if ($doStock && isset($r['stock'])) {
                $v = feed_num($r['stock']);
                if ($v !== null && $v >= 0) $newStock = $v;
            }
            $newPrice = $p['price'];
            if ($doPrice && isset($r['price'])) {
                $v = feed_num($r['price']);
                if ($v !== null && $v > 0) $newPrice = $v;
            }
            $newDesi = $p['desi'];
            if ($doDesi && isset($r['desi'])) {
                $v = feed_num($r['desi']);
                if ($v !== null && $v >= 0) $newDesi = $v;
            }

            $upd->execute([$newCost, $newStock, $newPrice, $newDesi, (int)$p['id']]);
            $updated++;

            if ($doCost && $newCost !== $p['cost'] && $newCost !== null) {
                cost_history_record($db, $userId, $marketplace, $bc, (float)$newCost);
                $costChanged++;
            }
        }
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }

    return ['matched' => $matched, 'missing' => $missing, 'updated' => $updated,
            'cost_changed' => $costChanged, 'errors' => $errors];
}

/**
 * Ayarlardaki beslemeyi çeker ve uygular (CLI + panel butonu).
 * @return array{ok:bool, message:string, stats?:array}
 */
function feed_run(PDO $db, int $userId, string $marketplace = 'trendyol'): array {
    $s = settings_get($db, $userId);
    $url = trim((string)($s['feed_url'] ?? ''));
    if ($url === '') return ['ok' => false, 'message' => 'Besleme adresi tanımlı değil.'];

    $f = feed_fetch($url);
    if (!$f['ok']) return ['ok' => false, 'message' => 'Besleme indirilemedi: ' . (string)($f['error'] ?? '?')];

    $rows = feed_parse((string)$f['body'], (string)($s['feed_format'] ?? 'auto'));
    if (!$rows) return ['ok' => false, 'message' => 'Beslemede anlaşılır ürün satırı bulunamadı (barkod sütunu/etiketi yok).'];

    $fields = (array)($s['feed_fields'] ?? ['cost' => 1, 'stock' => 1, 'price' => 1, 'desi' => 1]);
    $stats = feed_apply($db, $userId, $marketplace, $rows, $fields);

    settings_save($db, $userId, [
        'feed_last_run' => date('Y-m-d H:i:s'),
        'feed_last_status' => sprintf('OK · %d satır, %d eşleşti, %d güncellendi, %d eşleşmedi',
            count($rows), $stats['matched'], $stats['updated'], $stats['missing']),
    ]);

    return ['ok' => true, 'message' => 'Besleme uygulandı.', 'stats' => $stats + ['rows' => count($rows)]];
}
