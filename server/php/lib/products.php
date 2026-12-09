<?php
declare(strict_types=1);

/*
 * covisca — ürün kârı + maliyet girme + özet (ön yüz işlevlerinin çekirdeği).
 * Ürün bazında net kârı motorla (calc_compute) hesaplar; maliyet girme + liste + özet sunar.
 * Gerçek sipariş kârı orders tablosundan gelir; buradaki "ürün kârı" liste fiyatı bazlı tahmindir.
 */

require_once __DIR__ . '/engine.php';
require_once __DIR__ . '/order.php';
require_once __DIR__ . '/cargo.php';

/**
 * Tek ürünün net kârını motorla hesaplar. Maliyet/fiyat/komisyon eksikse null (hesaplanamaz).
 * @param array{price:?float, cost:?float, commission_rate:?float, cargo:?float, kdv:?float} $product
 */
function product_profit(array $product, string $marketplace, array $cargoRates = []): ?array {
    $price = $product['price'] ?? null;
    $cost = $product['cost'] ?? null;
    $rate = $product['commission_rate'] ?? null;
    if ($price === null || $price <= 0 || $cost === null || $rate === null) {
        return null;
    }
    $vat = isset($product['kdv']) && (float)$product['kdv'] > 0 ? (float)$product['kdv'] : 20.0;
    $costVat = isset($product['cost_vat']) && $product['cost_vat'] !== null ? (float)$product['cost_vat'] : $vat;

    // Kargo (melontik Kâr Marjı Listesi birebir):
    //  1) Sepet baremi: satış < 350 ₺ ve desi ≤ 10 → ürünün hızlı teslimat tipine göre Tablo 1/2.
    //  2) Kişisel kargo anlaşması (varsa).
    //  3) Taşıyıcı desi tarifesi.
    $cargo = 0.0;
    $desi = (isset($product['desi']) && $product['desi'] !== null && (float)$product['desi'] > 0)
        ? (float)$product['desi'] : null;
    $fast = in_array((string)($product['delivery_type'] ?? 'standart'), ['hizli', 'bugun'], true);
    if ($desi !== null) {
        if ($marketplace === 'trendyol' && (float)$price < 350 && $desi <= 10) {
            $cargo = (float)cargo_barem_fee('TEX', (float)$price, $fast)['fee'];
        } elseif ($cargoRates !== []) {
            $cargo = (float)cargo_fee_from_rates($cargoRates, $desi)['fee'];
        } else {
            $cargo = (float)cargo_fee_from_desi($desi)['fee'];
        }
    } elseif (array_key_exists('cargo', $product) && $product['cargo'] !== null) {
        $cargo = (float)$product['cargo'];
    }

    // Melontik "Kâr Marjı Listesi" birebir: komisyon ve KDV zinciri YUVARLANMADAN hesaplanır;
    // yalnız net KDV / stopaj / kâr 2 haneye yuvarlanır. Hizmet bedeli 13,19 ₺.
    $commission = (float)$price * (float)$rate / 100.0;
    $saleVat = $vat > 0 ? (float)$price * $vat / (100 + $vat) : 0.0;
    $costVatAmt = $costVat > 0 ? (float)$cost * $costVat / (100 + $costVat) : 0.0;
    $commissionVat = $commission * 20 / 120;
    $cargoVat = $cargo * 20 / 120;
    // Melontik kâr marjı/pricing: "Bugün Kargoda" ürününde hizmet bedeli 5,99 ₺, diğerlerinde 13,19 ₺.
    $serviceFee = ($marketplace === 'trendyol' && (string)($product['delivery_type'] ?? 'standart') === 'bugun') ? 5.99 : 13.19;
    $serviceVat = $serviceFee * 20 / 120;
    $netKdv = calc_order_round2(max(0.0, $saleVat - $costVatAmt - $commissionVat - $cargoVat - $serviceVat));
    $stopaj = calc_order_round2((float)$price / (1 + $vat / 100) * 0.01);

    $extraFixed = max(0.0, (float)($product['extra_expense'] ?? 0));
    $extraPct = max(0.0, (float)($product['extra_expense_pct'] ?? 0));
    // Melontik: ek ürün maliyeti ya sabit TL ya da satış fiyatının yüzdesi (biri seçilir).
    $extra = $extraFixed > 0 ? $extraFixed : ((float)$price * $extraPct / 100.0);
    $profit = calc_order_round2((float)$price - (float)$cost - $commission - $cargo - $serviceFee - $netKdv - $stopaj - $extra);

    return [
        'price' => (float)$price,
        'cost' => (float)$cost,
        'commission_rate' => (float)$rate,
        'cargo' => $cargo,
        'profit' => $profit,
        'margin' => $price > 0 ? $profit / (float)$price * 100 : 0.0,
        'ratio' => (float)$cost > 0 ? $profit / (float)$cost * 100 : 0.0,
        'commission' => calc_order_round2($commission),
        'netKdv' => $netKdv,
        'stopaj' => $stopaj,
        'serviceFee' => $serviceFee,
    ];
}

/**
 * Kâr Marjı Listesi'ndeki ürün için hedefe göre TSF fiyatı bulur.
 * Değerlendirici, listeyle birebir aynı product_profit'tir (kargo barem kademesi dahil).
 * @param array{profit?:float, ratio?:float, margin?:float} $target
 * @return array{found:bool, price:?float, profit:?float, margin:?float, ratio:?float}
 */
function product_solve_price(array $product, string $marketplace, array $cargoRates, array $target): array {
    $basis = 'profit';
    $value = 0.0;
    foreach (['profit' => 'profit', 'ratio' => 'ratio', 'margin' => 'margin'] as $k) {
        if (isset($target[$k]) && is_finite((float)$target[$k]) && (float)$target[$k] > 0) {
            $basis = $k;
            $value = (float)$target[$k];
            break;
        }
    }
    $cost = (float)($product['cost'] ?? 0);
    $ok = static function (int $cents) use ($product, $marketplace, $cargoRates, $basis, $value, $cost): bool {
        $p = $product;
        $p['price'] = $cents / 100.0;
        $r = product_profit($p, $marketplace, $cargoRates);
        if ($r === null) return false;
        if ($basis === 'profit') return (float)$r['profit'] >= $value - 1e-9;
        if ($basis === 'ratio') return (float)$r['profit'] >= $cost * $value / 100.0 - 1e-9;
        return (float)$r['profit'] >= $value / 100.0 * ($cents / 100.0) - 1e-9;
    };
    $hi = 100000000; // 1.000.000 TL
    if (!$ok($hi)) return ['found' => false, 'price' => null, 'profit' => null, 'margin' => null, 'ratio' => null];
    $lo = 1;
    $first = $ok(1) ? 1 : null;
    if ($first === null) {
        while ($lo <= $hi) {
            $mid = $lo + intdiv($hi - $lo, 2);
            if ($ok($mid)) { $first = $mid; $hi = $mid - 1; }
            else $lo = $mid + 1;
        }
    }
    if ($first === null) return ['found' => false, 'price' => null, 'profit' => null, 'margin' => null, 'ratio' => null];
    $p = $product;
    $p['price'] = $first / 100.0;
    $r = product_profit($p, $marketplace, $cargoRates);
    return [
        'found' => true,
        'price' => $first / 100.0,
        'profit' => $r !== null ? (float)$r['profit'] : null,
        'margin' => $r !== null ? (float)$r['margin'] : null,
        'ratio' => $r !== null ? (float)$r['ratio'] : null,
    ];
}

/**
 * Kullanıcının ürün listesi + ürün bazında kâr (maliyeti girilenlerde).
 * @return array{0..n: array{barcode:string, name:string, category:string, price:?float,
 *        cost:?float, commission_rate:?float, kdv:?float, desi:?float, profit:?float, margin:?float,
 *        ratio:?float, missing:?string}}
 */
function products_with_profit(PDO $db, int $userId, string $marketplace): array {
    $marketplace = $marketplace === 'hepsiburada' ? 'hepsiburada' : 'trendyol';
    $rates = cargo_rates_load($db, $userId, $marketplace);
    $st = $db->prepare('SELECT barcode, name, category, price, cost, cargo, desi, stock, commission_rate, kdv, cost_vat, return_rate, delivery_type, extra_expense, extra_expense_pct, min_order_quantity FROM products WHERE user_id = ? AND marketplace = ? ORDER BY name');
    $st->execute([$userId, $marketplace]);
    $list = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $p) {
        $profit = product_profit($p, $marketplace, $rates);
        $list[] = [
            'barcode' => (string)$p['barcode'],
            'name' => (string)$p['name'],
            'category' => (string)$p['category'],
            'price' => $p['price'] !== null ? (float)$p['price'] : null,
            'cost' => $p['cost'] !== null ? (float)$p['cost'] : null,
            'cargo' => $profit !== null ? (float)$profit['cargo'] : (isset($p['cargo']) && $p['cargo'] !== null ? (float)$p['cargo'] : 0.0),
            'commission' => $profit !== null ? (float)$profit['commission'] : null,
            'commission_rate' => $p['commission_rate'] !== null ? (float)$p['commission_rate'] : null,
            'kdv' => $p['kdv'] !== null ? (float)$p['kdv'] : null,
            'desi' => $p['desi'] !== null ? (float)$p['desi'] : null,
            'stock' => isset($p['stock']) && $p['stock'] !== null ? (float)$p['stock'] : null,
            'return_rate' => isset($p['return_rate']) && $p['return_rate'] !== null ? (float)$p['return_rate'] : null,
            'delivery_type' => (string)($p['delivery_type'] ?? 'standart'),
            'extra_expense' => isset($p['extra_expense']) ? (float)$p['extra_expense'] : 0.0,
            'extra_expense_pct' => isset($p['extra_expense_pct']) ? (float)$p['extra_expense_pct'] : 0.0,
            'min_order_quantity' => isset($p['min_order_quantity']) ? (int)$p['min_order_quantity'] : 1,
            'profit' => $profit !== null ? $profit['profit'] : null,
            'margin' => $profit !== null ? $profit['margin'] : null,
            'ratio' => $profit !== null ? $profit['ratio'] : null,
            'missing' => $profit !== null ? null
                : (($p['price'] === null || (float)$p['price'] <= 0) ? 'satışta değil'
                : ($p['cost'] === null ? 'maliyet girilmedi' : 'eksik veri')),
        ];
    }
    return $list;
}

/**
 * Ürün maliyeti (ve isteğe bağlı kargo) girer; maliyet geçmişine de yazar.
 * @return array{ok:bool, error?:string}
 */
function product_set_cost(PDO $db, int $userId, string $marketplace, string $barcode, ?float $cost, ?float $cargo = null): array {
    $marketplace = $marketplace === 'hepsiburada' ? 'hepsiburada' : 'trendyol';
    $st = $db->prepare('SELECT id, cargo FROM products WHERE user_id = ? AND marketplace = ? AND barcode = ?');
    $st->execute([$userId, $marketplace, $barcode]);
    $row = $st->fetch();
    if (!$row) {
        return ['ok' => false, 'error' => 'Ürün bulunamadı: ' . $barcode];
    }
    if ($cost === null || $cost < 0) {
        return ['ok' => false, 'error' => 'Geçerli bir maliyet girin (≥ 0).'];
    }
    $newCargo = $cargo !== null ? (float)$cargo : ($row['cargo'] !== null ? (float)$row['cargo'] : 0.0);
    $up = $db->prepare("UPDATE products SET cost = ?, cargo = ?, updated_at = datetime('now') WHERE id = ?");
    $up->execute([$cost, $newCargo, (int)$row['id']]);
    cost_history_record($db, $userId, $marketplace, $barcode, (float)$cost);
    return ['ok' => true];
}

/**
 * Maliyet geçmişine kayıt ekler (aynı barkod+tarih+maliyet varsa atlar).
 * $observedAt null ise "şimdi" ve son kayıtla aynıysa yazmaz (tekrar içe aktarma şişirmesin).
 */
function cost_history_record(PDO $db, int $userId, string $marketplace, string $barcode, float $cost, ?string $observedAt = null): bool {
    $marketplace = $marketplace === 'hepsiburada' ? 'hepsiburada' : 'trendyol';
    if ($barcode === '' || $cost < 0) return false;

    if ($observedAt === null) {
        $last = cost_history_latest($db, $userId, $marketplace, $barcode);
        if ($last !== null && abs($last - $cost) < 0.005) return false;
        $observedAt = date('Y-m-d H:i:s');
    }

    $st = $db->prepare('SELECT 1 FROM cost_history WHERE user_id = ? AND marketplace = ? AND barcode = ? AND observed_at = ? AND cost = ? LIMIT 1');
    $st->execute([$userId, $marketplace, $barcode, $observedAt, $cost]);
    if ($st->fetchColumn()) return false;

    $db->prepare('INSERT INTO cost_history (user_id, marketplace, barcode, cost, observed_at) VALUES (?, ?, ?, ?, ?)')
        ->execute([$userId, $marketplace, $barcode, $cost, $observedAt]);
    return true;
}

/** Barkodun en son kayıtlı maliyeti (yoksa null). */
function cost_history_latest(PDO $db, int $userId, string $marketplace, string $barcode): ?float {
    $marketplace = $marketplace === 'hepsiburada' ? 'hepsiburada' : 'trendyol';
    $st = $db->prepare('SELECT cost FROM cost_history WHERE user_id = ? AND marketplace = ? AND barcode = ? ORDER BY observed_at DESC, id DESC LIMIT 1');
    $st->execute([$userId, $marketplace, $barcode]);
    $v = $st->fetchColumn();
    return $v === false ? null : (float)$v;
}

/**
 * Tüm maliyet geçmişini barkoda göre (tarih sırasıyla) döndürür.
 * @return array<string, array{0..n: array{observed_at:string, cost:float}}>
 */
function cost_history_by_barcode(PDO $db, int $userId, string $marketplace): array {
    $marketplace = $marketplace === 'hepsiburada' ? 'hepsiburada' : 'trendyol';
    $st = $db->prepare('SELECT barcode, cost, observed_at FROM cost_history WHERE user_id = ? AND marketplace = ? ORDER BY barcode, observed_at, id');
    $st->execute([$userId, $marketplace]);
    $map = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $map[(string)$r['barcode']][] = [
            'observed_at' => (string)$r['observed_at'],
            'cost' => (float)$r['cost'],
        ];
    }
    return $map;
}

/**
 * Ekstra gider geçmişine kayıt ekler (aynı barkod+tarih+tutar varsa atlar).
 * $observedAt null ise "şimdi"; son kayıtla aynıysa yazmaz.
 */
function extra_history_record(PDO $db, int $userId, string $marketplace, string $barcode, float $amount, string $mode = 'fixed', ?string $observedAt = null): bool {
    $marketplace = $marketplace === 'hepsiburada' ? 'hepsiburada' : 'trendyol';
    $mode = $mode === 'pct' ? 'pct' : 'fixed';
    if ($barcode === '' || $amount < 0) return false;

    if ($observedAt === null) {
        $last = extra_history_latest($db, $userId, $marketplace, $barcode);
        if ($last !== null && abs($last['amount'] - $amount) < 0.005 && $last['mode'] === $mode) return false;
        $observedAt = date('Y-m-d H:i:s');
    }

    $st = $db->prepare('SELECT 1 FROM extra_history WHERE user_id = ? AND marketplace = ? AND barcode = ? AND observed_at = ? AND amount = ? AND mode = ? LIMIT 1');
    $st->execute([$userId, $marketplace, $barcode, $observedAt, $amount, $mode]);
    if ($st->fetchColumn()) return false;

    $db->prepare('INSERT INTO extra_history (user_id, marketplace, barcode, amount, mode, observed_at) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([$userId, $marketplace, $barcode, $amount, $mode, $observedAt]);
    return true;
}

/** Barkodun en son kayıtlı ekstra gideri (yoksa null). @return array{amount:float, mode:string}|null */
function extra_history_latest(PDO $db, int $userId, string $marketplace, string $barcode): ?array {
    $marketplace = $marketplace === 'hepsiburada' ? 'hepsiburada' : 'trendyol';
    $st = $db->prepare('SELECT amount, mode FROM extra_history WHERE user_id = ? AND marketplace = ? AND barcode = ? ORDER BY observed_at DESC, id DESC LIMIT 1');
    $st->execute([$userId, $marketplace, $barcode]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r === false ? null : ['amount' => (float)$r['amount'], 'mode' => (string)$r['mode']];
}

/**
 * Tüm ekstra gider geçmişini barkoda göre (tarih sırasıyla) döndürür.
 * @return array<string, array{0..n: array{observed_at:string, amount:float, mode:string}}>
 */
function extra_history_by_barcode(PDO $db, int $userId, string $marketplace): array {
    $marketplace = $marketplace === 'hepsiburada' ? 'hepsiburada' : 'trendyol';
    $st = $db->prepare('SELECT barcode, amount, mode, observed_at FROM extra_history WHERE user_id = ? AND marketplace = ? ORDER BY barcode, observed_at, id');
    $st->execute([$userId, $marketplace]);
    $map = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $map[(string)$r['barcode']][] = [
            'observed_at' => (string)$r['observed_at'],
            'amount' => (float)$r['amount'],
            'mode' => (string)$r['mode'],
        ];
    }
    return $map;
}

/**
 * Ürün desi bilgisini girer (kargo = tarife(desi) için, melontik Ürün Ayarları'ndaki gibi).
 * @return array{ok:bool, error?:string}
 */
function product_set_desi(PDO $db, int $userId, string $marketplace, string $barcode, ?float $desi): array {
    $marketplace = $marketplace === 'hepsiburada' ? 'hepsiburada' : 'trendyol';
    if ($desi !== null && $desi < 0) {
        return ['ok' => false, 'error' => 'Geçerli bir desi girin (≥ 0).'];
    }
    $st = $db->prepare('SELECT id FROM products WHERE user_id = ? AND marketplace = ? AND barcode = ?');
    $st->execute([$userId, $marketplace, $barcode]);
    $row = $st->fetch();
    if (!$row) {
        return ['ok' => false, 'error' => 'Ürün bulunamadı: ' . $barcode];
    }
    $up = $db->prepare("UPDATE products SET desi = ?, updated_at = datetime('now') WHERE id = ?");
    $up->execute([$desi, (int)$row['id']]);
    return ['ok' => true];
}

/**
 * Toplu maliyet girme: her satır için product_set_cost çalıştırır.
 * @param array{0..n: array{barcode:string, cost:float, cargo:?float}} $rows
 * @return array{ok:int, fail:int, errors:array<string>}
 */
function product_set_costs_bulk(PDO $db, int $userId, string $marketplace, array $rows): array {
    $ok = 0;
    $fail = 0;
    $errors = [];
    foreach ($rows as $row) {
        $r = product_set_cost($db, $userId, $marketplace, (string)($row['barcode'] ?? ''), $row['cost'] ?? null, $row['cargo'] ?? null);
        if ($r['ok']) { $ok++; }
        else { $fail++; $errors[] = ($row['barcode'] ?? '?') . ': ' . ($r['error'] ?? 'hata'); }
    }
    return ['ok' => $ok, 'fail' => $fail, 'errors' => $errors];
}

/**
 * Toplu desi girme: her satır için product_set_desi çalıştırır.
 * @param array{0..n: array{barcode:string, desi:?float}} $rows
 * @return array{ok:int, fail:int, errors:array<string>}
 */
function product_set_desis_bulk(PDO $db, int $userId, string $marketplace, array $rows): array {
    $ok = 0;
    $fail = 0;
    $errors = [];
    foreach ($rows as $row) {
        $r = product_set_desi($db, $userId, $marketplace, (string)($row['barcode'] ?? ''), $row['desi'] ?? null);
        if ($r['ok']) { $ok++; }
        else { $fail++; $errors[] = ($row['barcode'] ?? '?') . ': ' . ($r['error'] ?? 'hata'); }
    }
    return ['ok' => $ok, 'fail' => $fail, 'errors' => $errors];
}

/**
 * Ürün Ayarları ekranından tek seferde alan güncelleme.
 * Yalnız verilen anahtarlar yazılır; maliyet değişirse maliyet geçmişine de kaydedilir.
 * @param array{cost?:?float, cargo?:?float, desi?:?float, cost_vat?:?float, kdv?:?float, price?:?float} $fields
 * @return array{ok:bool, error?:string}
 */
function product_update_fields(PDO $db, int $userId, string $marketplace, string $barcode, array $fields): array {
    $marketplace = $marketplace === 'hepsiburada' ? 'hepsiburada' : 'trendyol';
    $st = $db->prepare('SELECT id FROM products WHERE user_id = ? AND marketplace = ? AND barcode = ?');
    $st->execute([$userId, $marketplace, $barcode]);
    $row = $st->fetch();
    if (!$row) return ['ok' => false, 'error' => 'Ürün bulunamadı: ' . $barcode];
    $id = (int)$row['id'];

    $sets = [];
    $args = [];

    if (array_key_exists('cost', $fields) && $fields['cost'] !== null) {
        $cost = (float)$fields['cost'];
        if ($cost < 0) return ['ok' => false, 'error' => 'Maliyet negatif olamaz.'];
        $sets[] = 'cost = ?';
        $args[] = $cost;
    }
    if (array_key_exists('cargo', $fields) && $fields['cargo'] !== null) {
        $cargo = (float)$fields['cargo'];
        if ($cargo < 0) return ['ok' => false, 'error' => 'Kargo negatif olamaz.'];
        $sets[] = 'cargo = ?';
        $args[] = $cargo;
    }
    if (array_key_exists('desi', $fields) && $fields['desi'] !== null) {
        $desi = (float)$fields['desi'];
        if ($desi < 0) return ['ok' => false, 'error' => 'Desi negatif olamaz.'];
        $sets[] = 'desi = ?';
        $args[] = $desi;
    }
    foreach (['cost_vat' => 100.0, 'kdv' => 100.0] as $key => $max) {
        if (array_key_exists($key, $fields) && $fields[$key] !== null) {
            $v = (float)$fields[$key];
            if ($v < 0 || $v > $max) return ['ok' => false, 'error' => 'KDV oranı 0–100 arasında olmalı.'];
            $sets[] = $key . ' = ?';
            $args[] = $v;
        }
    }
    if (array_key_exists('price', $fields) && $fields['price'] !== null) {
        $price = (float)$fields['price'];
        if ($price < 0) return ['ok' => false, 'error' => 'Fiyat negatif olamaz.'];
        $sets[] = 'price = ?';
        $args[] = $price;
    }
    if (array_key_exists('return_rate', $fields) && $fields['return_rate'] !== null) {
        $v = (float)$fields['return_rate'];
        if ($v < 0 || $v > 100) return ['ok' => false, 'error' => 'İade oranı 0–100 arasında olmalı.'];
        $sets[] = 'return_rate = ?';
        $args[] = $v;
    }
    $hasExtraFixed = array_key_exists('extra_expense', $fields) && $fields['extra_expense'] !== null;
    $hasExtraPct = array_key_exists('extra_expense_pct', $fields) && $fields['extra_expense_pct'] !== null;
    if ($hasExtraFixed) {
        $v = (float)$fields['extra_expense'];
        if ($v < 0) return ['ok' => false, 'error' => 'Ekstra gider negatif olamaz.'];
        $sets[] = 'extra_expense = ?';
        $args[] = $v;
        // Melontik: sabit TL ile yüzde birbirini dışlar.
        if ($v > 0) { $sets[] = 'extra_expense_pct = ?'; $args[] = 0; }
    }
    if ($hasExtraPct) {
        $v = (float)$fields['extra_expense_pct'];
        if ($v < 0 || $v > 100) return ['ok' => false, 'error' => 'Ekstra gider yüzdesi 0–100 arasında olmalı.'];
        $sets[] = 'extra_expense_pct = ?';
        $args[] = $v;
        if ($v > 0) { $sets[] = 'extra_expense = ?'; $args[] = 0; }
    }
    if (array_key_exists('min_order_quantity', $fields) && $fields['min_order_quantity'] !== null) {
        $v = (int)$fields['min_order_quantity'];
        if ($v < 1 || $v > 100) return ['ok' => false, 'error' => 'Minimum sipariş adedi 1–100 arasında olmalı.'];
        $sets[] = 'min_order_quantity = ?';
        $args[] = $v;
    }
    if (array_key_exists('delivery_type', $fields) && $fields['delivery_type'] !== null) {
        $v = (string)$fields['delivery_type'];
        if (!in_array($v, ['standart', 'hizli', 'bugun'], true)) {
            return ['ok' => false, 'error' => 'Geçersiz teslimat tipi.'];
        }
        $sets[] = 'delivery_type = ?';
        $args[] = $v;
    }
    if (array_key_exists('stock', $fields) && $fields['stock'] !== null) {
        $v = (float)$fields['stock'];
        if ($v < 0) return ['ok' => false, 'error' => 'Stok negatif olamaz.'];
        $sets[] = 'stock = ?';
        $args[] = $v;
    }

    if (!$sets) return ['ok' => false, 'error' => 'Güncellenecek alan yok.'];

    $sets[] = "updated_at = datetime('now')";
    $args[] = $id;
    $db->prepare('UPDATE products SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($args);

    if (array_key_exists('cost', $fields) && $fields['cost'] !== null) {
        cost_history_record($db, $userId, $marketplace, $barcode, (float)$fields['cost']);
    }
    if ($hasExtraFixed) {
        extra_history_record($db, $userId, $marketplace, $barcode, (float)$fields['extra_expense'], 'fixed');
    } elseif ($hasExtraPct) {
        extra_history_record($db, $userId, $marketplace, $barcode, (float)$fields['extra_expense_pct'], 'pct');
    }
    return ['ok' => true];
}

/**
 * Özet (ürün bazında; gerçek sipariş kârı değil, liste fiyatı bazlı tahmin).
 * @return array{product_count:int, costed_count:int, missing_cost:int, total_profit:float,
 *        total_sale:float, total_cost:float, avg_margin:float, avg_ratio:float}
 */
function dashboard_summary(PDO $db, int $userId, string $marketplace): array {
    $list = products_with_profit($db, $userId, $marketplace);
    $total = count($list);
    $costed = 0;
    $profitSum = 0.0;
    $saleSum = 0.0;
    $costSum = 0.0;
    foreach ($list as $p) {
        if ($p['profit'] !== null) {
            $costed++;
            $profitSum += $p['profit'];
            $saleSum += (float)$p['price'];
            $costSum += (float)$p['cost'];
        }
    }
    return [
        'product_count' => $total,
        'costed_count' => $costed,
        'missing_cost' => $total - $costed,
        'total_profit' => $profitSum,
        'total_sale' => $saleSum,
        'total_cost' => $costSum,
        'avg_margin' => $saleSum > 0 ? $profitSum / $saleSum * 100 : 0.0,
        'avg_ratio' => $costSum > 0 ? $profitSum / $costSum * 100 : 0.0,
    ];
}

/*
 * --- Gerçek sipariş (orders tablosu) bazlı net kâr ---
 * (dashboard_summary yalnızca ürün bazında "her üründen 1 adet" tahminidir;
 *  gerçek net kâr, sync ile saklanan orders satırlarından gelir.)
 */

/** Durum → grup: excluded (kâra girmez) / completed (teslim+sevk) / pending (beklemede). */
function order_status_group(string $status): string {
    $s = strtolower(trim($status));
    if (in_array($s, ['cancelled', 'returned', 'unsupplied'], true)) return 'excluded';
    if (in_array($s, ['delivered', 'shipped', 'invoiced'], true)) return 'completed';
    return 'pending';
}

/** Aktif sipariş filtresi (iptal/iade/karşılanamadı hariç; UnDelivered melontik'te aktif). */
function orders_active_sql(): string {
    return "LOWER(status) NOT IN ('cancelled','returned','unsupplied')";
}

/**
 * Gerçek sipariş net-kâr özeti. completed (teslim+sevk) vs pending (beklemede) ayrımı
 * ve kargo kaynağı dağılımı (fatura/desi tarifesi/0 desi) dahil.
 * @return array{completed:array, pending:array, total:array, cargo_by_source:array, by_status:array}
 */
function orders_summary(PDO $db, int $userId, string $marketplace): array {
    $marketplace = $marketplace === 'hepsiburada' ? 'hepsiburada' : 'trendyol';
    $active = orders_active_sql();
    $base = "user_id = ? AND marketplace = ? AND $active";

    $sum = function (string $extra) use ($db, $base, $userId, $marketplace): array {
        $st = $db->prepare(
            "SELECT COUNT(*) c, COALESCE(SUM(sale),0) sale, COALESCE(SUM(cost),0) cost,
                    COALESCE(SUM(commission),0) commission, COALESCE(SUM(cargo),0) cargo,
                    COALESCE(SUM(service_fee),0) service_fee, COALESCE(SUM(net_kdv),0) net_kdv,
                    COALESCE(SUM(stopaj),0) stopaj, COALESCE(SUM(profit),0) profit
             FROM orders WHERE $base $extra"
        );
        $st->execute([$userId, $marketplace]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        $sale = (float)$r['sale'];
        $profit = (float)$r['profit'];
        return [
            'count' => (int)$r['c'],
            'sale' => $sale,
            'cost' => (float)$r['cost'],
            'commission' => (float)$r['commission'],
            'cargo' => (float)$r['cargo'],
            'service_fee' => (float)$r['service_fee'],
            'net_kdv' => (float)$r['net_kdv'],
            'stopaj' => (float)$r['stopaj'],
            'profit' => $profit,
            'margin' => $sale > 0 ? $profit / $sale * 100 : 0.0,
        ];
    };

    $completed = $sum(" AND LOWER(status) IN ('delivered','shipped','invoiced')");
    $pending = $sum(" AND LOWER(status) NOT IN ('delivered','shipped','invoiced')");
    $total = $sum('');

    // Trendyol'un komisyon oranını henüz bildirmediği (tahmini hesaplanan) sipariş sayısı.
    $st = $db->prepare("SELECT COUNT(*) FROM orders WHERE $base AND commission_estimated = 1");
    $st->execute([$userId, $marketplace]);
    $estimated = (int)$st->fetchColumn();

    // kargo kaynağı dağılımı
    $cargo = [];
    $st = $db->prepare("SELECT cargo_source, COUNT(*) c, COALESCE(SUM(cargo),0) s FROM orders WHERE $base GROUP BY cargo_source ORDER BY s DESC");
    $st->execute([$userId, $marketplace]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $cargo[] = ['source' => (string)($r['cargo_source'] ?? ''), 'count' => (int)$r['c'], 'sum' => (float)$r['s']];
    }

    // durum kırılımı
    $statuses = [];
    $st = $db->prepare("SELECT status, COUNT(*) c, COALESCE(SUM(profit),0) p FROM orders WHERE $base GROUP BY status ORDER BY c DESC");
    $st->execute([$userId, $marketplace]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $statuses[] = ['status' => (string)($r['status'] ?? ''), 'count' => (int)$r['c'], 'profit' => (float)$r['p']];
    }

    return [
        'completed' => $completed,
        'pending' => $pending,
        'total' => $total,
        'commission_estimated' => $estimated,
        'cargo_by_source' => $cargo,
        'by_status' => $statuses,
    ];
}

/**
 * Gerçek siparişlerin listesi (net kâr + kargo kaynağıyla).
 * @return array{0..n: array}
 */
function orders_list(PDO $db, int $userId, string $marketplace, int $limit = 300): array {
    $marketplace = $marketplace === 'hepsiburada' ? 'hepsiburada' : 'trendyol';
    $active = orders_active_sql();
    $st = $db->prepare(
        "SELECT order_number, status, order_date, sale, cost, commission, cargo, cargo_source, commission_estimated, cost_missing, service_fee, net_kdv, stopaj, profit, margin
         FROM orders WHERE user_id = ? AND marketplace = ? AND $active ORDER BY order_date DESC, id DESC LIMIT ?"
    );
    $st->execute([$userId, $marketplace, $limit]);
    $rows = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $rows[] = [
            'order_number' => (string)$r['order_number'],
            'status' => (string)$r['status'],
            'order_date' => $r['order_date'] !== null ? (string)$r['order_date'] : null,
            'sale' => (float)$r['sale'],
            'cost' => (float)$r['cost'],
            'commission' => (float)$r['commission'],
            'cargo' => (float)$r['cargo'],
            'cargo_source' => (string)($r['cargo_source'] ?? ''),
            'commission_estimated' => (int)($r['commission_estimated'] ?? 0),
            'cost_missing' => (int)($r['cost_missing'] ?? 0),
            'service_fee' => (float)$r['service_fee'],
            'net_kdv' => (float)$r['net_kdv'],
            'stopaj' => (float)$r['stopaj'],
            'profit' => (float)$r['profit'],
            'margin' => (float)$r['margin'],
        ];
    }
    return $rows;
}
