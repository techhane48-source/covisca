<?php
declare(strict_types=1);

/*
 * covisca — faturalandırma / abonelik ödeme iş mantığı.
 *
 * Sağlayıcıdan bağımsız: yalnızca CoviscaPaymentProvider arayüzünü tanır.
 * Tek giriş noktası: billing_apply_payment() — aynı ödeme iki kez süre uzatamaz.
 *
 * Ticari kurallar:
 *   - Fiyat/sözleşme satın alma anında dondurulur (subscriptions.price_snapshot / payments.price_snapshot).
 *   - Plan fiyatı sonradan değişse mevcut abone etkilenmez.
 *   - Ücretsiz deneme kart istemez (mevcut akış korunur).
 *   - İptal eden müşteri, iade/askı yoksa dönem sonuna kadar erişir.
 *   - Tam iade erişimi kapatır; kısmi iade erişimi etkilemez.
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/subscription.php';
require_once __DIR__ . '/payment.php';
require_once __DIR__ . '/mail.php';
require_once __DIR__ . '/mail_events.php';

const COVISCA_CONTRACT_VERSION = '2026-12-v1';
const BILLING_CHECKOUT_TTL = 1800; // 30 dk

/* ---- Yardımcılar ---- */

function billing_now(): string { return gmdate('Y-m-d H:i:s'); }

function billing_days(string $period): int {
    return $period === 'yearly' ? 365 : 30;
}

/** Dönem ekleme (ay/yıl, takvim taşması güvenli). */
function billing_add_period(string $fromUtc, string $period): string {
    try {
        $d = new DateTimeImmutable($fromUtc, new DateTimeZone('UTC'));
    } catch (Throwable $e) {
        $d = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }
    $d = $period === 'yearly' ? $d->modify('+1 year') : $d->modify('+1 month');
    return $d->format('Y-m-d H:i:s');
}

function billing_currency(array $plan): string {
    $c = strtoupper((string)($plan['currency'] ?? 'TRY'));
    return in_array($c, ['TRY', 'USD', 'EUR'], true) ? $c : 'TRY';
}

/** Listeden paket fiyatı (müşteriye özel fiyat varsa o). */
function billing_list_price(PDO $db, int $userId, array $plan, string $period): float {
    $base = $period === 'yearly' ? (float)$plan['price_yearly'] : (float)$plan['price_monthly'];
    $st = $db->prepare('SELECT price FROM customer_prices WHERE user_id = ? AND plan_id = ? LIMIT 1');
    $st->execute([$userId, (int)$plan['id']]);
    $special = $st->fetchColumn();
    if ($special !== false && $special !== null && (float)$special > 0) return round((float)$special, 2);
    return round($base, 2);
}

/**
 * Kupon doğrulama + fiyat teklifi.
 * @return array{ok:bool, amount?:float, list_price?:float, discount?:float, currency?:string, coupon_id?:int, error?:string}
 */
function billing_quote(PDO $db, int $userId, array $plan, string $period, string $couponCode = ''): array {
    if (!in_array($period, ['monthly', 'yearly'], true)) return ['ok' => false, 'error' => 'Geçersiz dönem.'];
    $list = billing_list_price($db, $userId, $plan, $period);
    if ($list <= 0) return ['ok' => false, 'error' => 'Bu paket satın alınamaz (fiyat tanımsız).'];

    $discount = 0.0;
    $couponId = null;
    $code = strtoupper(trim($couponCode));
    if ($code !== '') {
        $st = $db->prepare('SELECT * FROM coupons WHERE code = ? AND is_active = 1 LIMIT 1');
        $st->execute([$code]);
        $c = $st->fetch(PDO::FETCH_ASSOC);
        if (!$c) return ['ok' => false, 'error' => 'Kupon geçersiz.'];
        $now = billing_now();
        if (!empty($c['starts_at']) && (string)$c['starts_at'] > $now) return ['ok' => false, 'error' => 'Kupon henüz başlamadı.'];
        if (!empty($c['ends_at']) && (string)$c['ends_at'] < $now) return ['ok' => false, 'error' => 'Kuponun süresi doldu.'];
        if ((int)$c['max_uses'] > 0 && (int)$c['used_count'] >= (int)$c['max_uses']) {
            return ['ok' => false, 'error' => 'Kupon kullanım limiti doldu.'];
        }
        if ((string)($c['plan_code'] ?? '') !== '' && (string)$c['plan_code'] !== (string)$plan['code']) {
            return ['ok' => false, 'error' => 'Kupon bu pakette geçerli değil.'];
        }
        $st = $db->prepare('SELECT 1 FROM coupon_redemptions WHERE coupon_id = ? AND user_id = ?');
        $st->execute([(int)$c['id'], $userId]);
        if ($st->fetchColumn()) return ['ok' => false, 'error' => 'Bu kuponu zaten kullandınız.'];

        $discount = (string)$c['type'] === 'fixed'
            ? (float)$c['value']
            : round($list * (float)$c['value'] / 100, 2);
        $discount = max(0.0, min($discount, $list));
        $couponId = (int)$c['id'];
    }

    return [
        'ok' => true,
        'amount' => round($list - $discount, 2),
        'list_price' => $list,
        'discount' => round($discount, 2),
        'currency' => billing_currency($plan),
        'coupon_id' => $couponId,
    ];
}

/** Kullanıcının fatura profili. */
function billing_profile(PDO $db, int $userId): ?array {
    $st = $db->prepare('SELECT * FROM payment_profiles WHERE user_id = ? LIMIT 1');
    $st->execute([$userId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function billing_profile_save(PDO $db, int $userId, array $in): array {
    $clean = [
        'name' => mb_substr(trim((string)($in['name'] ?? '')), 0, 60),
        'surname' => mb_substr(trim((string)($in['surname'] ?? '')), 0, 60),
        'gsm' => mb_substr(trim((string)($in['gsm'] ?? '')), 0, 20),
        'identity_number' => preg_replace('/\D/', '', (string)($in['identity_number'] ?? '')) ?? '',
        'address' => mb_substr(trim((string)($in['address'] ?? '')), 0, 250),
        'city' => mb_substr(trim((string)($in['city'] ?? '')), 0, 60),
        'country' => mb_substr(trim((string)($in['country'] ?? 'Türkiye')), 0, 60),
    ];
    if ($clean['name'] === '' || $clean['surname'] === '' || $clean['gsm'] === '' || $clean['address'] === '' || $clean['city'] === '') {
        return ['ok' => false, 'error' => 'Ad, soyad, telefon, adres ve şehir zorunludur.'];
    }
    if (strlen($clean['identity_number']) !== 11) {
        return ['ok' => false, 'error' => 'Kimlik numarası 11 haneli olmalı.'];
    }
    $db->prepare(
        'INSERT INTO payment_profiles (user_id, name, surname, gsm, identity_number, address, city, country, updated_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
         ON CONFLICT(user_id) DO UPDATE SET name=excluded.name, surname=excluded.surname, gsm=excluded.gsm,
           identity_number=excluded.identity_number, address=excluded.address, city=excluded.city,
           country=excluded.country, updated_at=excluded.updated_at'
    )->execute([
        $userId, $clean['name'], $clean['surname'], $clean['gsm'], $clean['identity_number'],
        $clean['address'], $clean['city'], $clean['country'], billing_now(),
    ]);
    return ['ok' => true];
}

/* ---- Checkout ---- */

/**
 * Ödeme oturumu oluşturur (kart bilgisi Covisca'ya girmez).
 * @return array{ok:bool, checkout_id?:int, token?:string, redirect_url?:string, html?:string, error?:string}
 */
function billing_checkout_create(PDO $db, int $userId, int $integrationId, string $planCode,
                                 string $period = 'monthly', string $couponCode = ''): array {
    $plan = sub_plan($db, $planCode);
    if ($plan === null || (int)$plan['is_public'] !== 1) return ['ok' => false, 'error' => 'Paket bulunamadı.'];
    if (!sub_owns_store($db, $userId, $integrationId)) return ['ok' => false, 'error' => 'Mağaza bulunamadı.'];

    $sub = sub_for_integration($db, $integrationId);
    if ($sub !== null && in_array((string)$sub['status'], ['active', 'past_due'], true)) {
        // Yenileme: aktif aboneliğin dönem bitişine ≤30 gün kalmışsa yeni ödeme kabul edilir
        // (ödeme, dönem sonuna eklenecek şekilde uygulanır). Daha erken çift ödeme engellenir.
        $endTs = sub_ts((string)($sub['current_period_end'] ?? ''));
        if ($endTs > time() + 30 * 86400) {
            return ['ok' => false, 'error' => 'Bu mağaza için zaten aktif abonelik var. Paket değişikliği kullanın.'];
        }
    }

    if (!payment_ready()) {
        return ['ok' => false, 'error' => 'Ödeme sağlayıcısı yapılandırılmadı.'];
    }
    // Gerçek sağlayıcı (mock değil): yalnız PRODUCTION modda açılır (backend kapısı; URL/API bypass edemez).
    if (payment_provider()->code() !== 'mock') {
        require_once __DIR__ . '/experience.php';
        if (!real_payment_enabled($db)) {
            return ['ok' => false, 'error' => 'Gerçek ödeme şu anda kapalı (yayın modu: ' . launch_mode($db) . ').'];
        }
    }

    $q = billing_quote($db, $userId, $plan, $period, $couponCode);
    if (empty($q['ok'])) return $q;

    $profile = billing_profile($db, $userId);
    if ($profile === null) {
        return ['ok' => false, 'error' => 'Ödeme için fatura bilgilerinizi tamamlayın.', 'need_profile' => true];
    }

    $token = payment_ref('chk');
    $now = billing_now();
    $expires = gmdate('Y-m-d H:i:s', time() + BILLING_CHECKOUT_TTL);

    $db->prepare(
        "INSERT INTO payment_checkouts (token, user_id, integration_id, plan_id, billing_period, amount, currency,
                discount, coupon_id, status, provider, price_snapshot, created_at, updated_at, expires_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending', ?, ?, ?, ?, ?)"
    )->execute([
        $token, $userId, $integrationId, (int)$plan['id'], $period, (float)$q['amount'], (string)$q['currency'],
        (float)$q['discount'], $q['coupon_id'], payment_provider()->code(),
        json_encode([
            'plan_code' => (string)$plan['code'],
            'plan_name' => (string)$plan['name'],
            'list_price' => (float)$q['list_price'],
            'price' => (float)$q['amount'],
            'currency' => (string)$q['currency'],
            'period' => $period,
            'contract_version' => COVISCA_CONTRACT_VERSION,
            'frozen_at' => $now,
        ], JSON_UNESCAPED_UNICODE),
        $now, $now, $expires,
    ]);
    $checkoutId = (int)$db->lastInsertId();
    $checkout = billing_checkout_by_token($db, $token);

    $ctx = [
        'plan' => $plan,
        'period' => $period,
        'profile' => array_merge($profile, ['email' => billing_user_email($db, $userId)]),
        'callback_url' => covisca_app_url() . '/odeme/sonuc?token=' . urlencode($token),
    ];
    $res = method_exists(payment_provider(), 'createOneTimeCheckout')
        ? payment_provider()->createOneTimeCheckout($checkout, $ctx)          // tek seferlik (manuel yenileme modeli)
        : payment_provider()->createCheckout($checkout, $ctx);                // abonelik ürünü etkinse
    if (empty($res['ok'])) {
        $db->prepare("UPDATE payment_checkouts SET status = 'failed', provider_payload = ?, updated_at = ? WHERE id = ?")
            ->execute([json_encode($res, JSON_UNESCAPED_UNICODE), billing_now(), $checkoutId]);
        return ['ok' => false, 'error' => (string)($res['error'] ?? 'Ödeme formu oluşturulamadı.')];
    }

    $db->prepare('UPDATE payment_checkouts SET provider_ref = ?, provider_payload = ?, updated_at = ? WHERE id = ?')
        ->execute([
            (string)($res['provider_ref'] ?? ''),
            json_encode(['redirect_url' => $res['redirect_url'] ?? null, 'raw' => $res['raw'] ?? null,
                         'flow' => method_exists(payment_provider(), 'createOneTimeCheckout') ? 'one_time' : 'subscription'], JSON_UNESCAPED_UNICODE),
            billing_now(),
            $checkoutId,
        ]);

    return [
        'ok' => true,
        'checkout_id' => $checkoutId,
        'token' => $token,
        'redirect_url' => $res['redirect_url'] ?? null,
        'html' => $res['html'] ?? null,
    ];
}

function billing_checkout_by_token(PDO $db, string $token): ?array {
    $st = $db->prepare('SELECT * FROM payment_checkouts WHERE token = ? LIMIT 1');
    $st->execute([$token]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function billing_user_email(PDO $db, int $userId): string {
    $st = $db->prepare('SELECT email FROM users WHERE id = ?');
    $st->execute([$userId]);
    return (string)($st->fetchColumn() ?: '');
}

/* ---- Ödeme uygulama (tek kaynak) ---- */

/**
 * Doğrulanmış ödemeyi aboneliğe uygular. Idempotent: provider_payment_id UNIQUE.
 *
 * @param array $p {
 *   provider:string, provider_payment_id:string, amount:float|null, currency:string|null,
 *   subscription_ref:string|null, checkout_token:string|null, kind:string,
 *   paid_at:string|null, raw:array
 * }
 * @return array{ok:bool, duplicate?:bool, payment_id?:int, error?:string}
 */
function billing_apply_payment(PDO $db, array $p): array {
    $provider = (string)($p['provider'] ?? payment_provider()->code());
    $ppid = trim((string)($p['provider_payment_id'] ?? ''));
    if ($ppid === '') return ['ok' => false, 'error' => 'Sağlayıcı işlem kimliği yok.'];

    // 1) Mevcut mu? (idempotency)
    $st = $db->prepare('SELECT * FROM payments WHERE provider = ? AND provider_payment_id = ? LIMIT 1');
    $st->execute([$provider, $ppid]);
    $existing = $st->fetch(PDO::FETCH_ASSOC);
    if ($existing && (string)$existing['status'] === 'paid') {
        return ['ok' => true, 'duplicate' => true, 'payment_id' => (int)$existing['id']];
    }

    // 2) Checkout / abonelik çözümle
    $checkout = null;
    if (!empty($p['checkout_token'])) {
        $checkout = billing_checkout_by_token($db, (string)$p['checkout_token']);
    }
    $sub = null;
    if (!empty($p['subscription_ref'])) {
        $st = $db->prepare('SELECT * FROM subscriptions WHERE provider_subscription_ref = ? LIMIT 1');
        $st->execute([(string)$p['subscription_ref']]);
        $sub = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }
    if ($sub === null && $checkout !== null) {
        $sub = sub_for_integration($db, (int)$checkout['integration_id']);
    }
    if ($sub === null && $checkout === null) {
        return ['ok' => false, 'error' => 'Ödemeye bağlı abonelik bulunamadı (eşleşmemiş olay).', 'unmatched' => true];
    }
    if ($checkout === null && $sub !== null && !empty($sub['integration_id'])) {
        $st = $db->prepare("SELECT * FROM payment_checkouts WHERE integration_id = ? AND status = 'pending' ORDER BY id DESC LIMIT 1");
        $st->execute([(int)$sub['integration_id']]);
        $checkout = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    $planId = $checkout !== null ? (int)$checkout['plan_id'] : (int)$sub['plan_id'];
    $plan = sub_plan_by_id($db, $planId);
    if ($plan === null) return ['ok' => false, 'error' => 'Paket bulunamadı.'];

    $period = $checkout !== null ? (string)$checkout['billing_period'] : (string)($sub['billing_period'] ?? 'monthly');
    if (!in_array($period, ['monthly', 'yearly'], true)) $period = 'monthly';

    $snapshot = $checkout !== null
        ? (json_decode((string)$checkout['price_snapshot'], true) ?: [])
        : ['price' => (float)($sub['price_snapshot'] ?? 0), 'currency' => (string)($sub['currency'] ?? 'TRY'),
           'period' => $period, 'plan_code' => (string)$plan['code'], 'contract_version' => (string)($sub['contract_version'] ?? COVISCA_CONTRACT_VERSION)];

    $amount = $p['amount'] ?? null;
    $currency = (string)($p['currency'] ?? $snapshot['currency'] ?? 'TRY');

    // 3) Tutar/para birimi doğrulaması (sağlayıcı tutar verdiyse)
    $expected = (float)($snapshot['price'] ?? 0);
    if ($amount !== null) {
        if (!payment_amount_matches($expected, (float)$amount, (string)($snapshot['currency'] ?? 'TRY'), $currency)) {
            return ['ok' => false, 'error' => 'Ödeme tutarı/para birimi beklenenle uyuşmuyor.'];
        }
    }

    // 4) Transaction: aboneliği garanti et, dönemi hesapla, ödemeyi yaz.
    $now = billing_now();
    $uidPay = $checkout !== null ? (int)$checkout['user_id'] : (int)$sub['user_id'];
    $integrationId = $checkout !== null ? (int)$checkout['integration_id'] : (int)$sub['integration_id'];

    $db->exec('BEGIN IMMEDIATE');
    try {
        // Tekrar kontrol (yarış). Başarısız kayıt varsa başarılı olayla değiştirilir.
        $st = $db->prepare('SELECT id, status FROM payments WHERE provider = ? AND provider_payment_id = ? LIMIT 1');
        $st->execute([$provider, $ppid]);
        $race = $st->fetch(PDO::FETCH_ASSOC);
        if ($race) {
            if ((string)$race['status'] === 'paid') {
                $db->exec('ROLLBACK');
                return ['ok' => true, 'duplicate' => true];
            }
            $db->prepare('DELETE FROM payments WHERE id = ?')->execute([(int)$race['id']]);
        }

        // İlk satın alımda abonelik satırı henüz yoktur: yer tutucu oluştur.
        $db->prepare(
            "INSERT OR IGNORE INTO subscriptions (user_id, integration_id, plan_id, status, provider, created_at, updated_at)
             VALUES (?, ?, ?, 'expired', ?, ?, ?)"
        )->execute([$uidPay, $integrationId, $planId, $provider, $now, $now]);

        $st = $db->prepare('SELECT * FROM subscriptions WHERE integration_id = ? LIMIT 1');
        $st->execute([$integrationId]);
        $sub = $st->fetch(PDO::FETCH_ASSOC);
        if (!$sub) {
            $db->exec('ROLLBACK');
            return ['ok' => false, 'error' => 'Abonelik oluşturulamadı.'];
        }

        $status = (string)$sub['status'];
        $isFirst = in_array($status, ['none', 'trialing', 'expired', 'canceled'], true);
        $base = $now;
        if (!$isFirst) {
            $end = (string)($sub['current_period_end'] ?? '');
            $base = ($end !== '' && sub_ts($end) > time()) ? $end : $now;
        }
        $periodEnd = billing_add_period($base, $period);

        $ins = $db->prepare(
            "INSERT INTO payments (user_id, integration_id, subscription_id, checkout_id, provider, provider_payment_id,
                    kind, amount, currency, status, paid_at, period_start, period_end, price_snapshot, contract_version, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'paid', ?, ?, ?, ?, ?, ?, ?)"
        );
        $ins->execute([
            (int)$sub['user_id'], (int)$sub['integration_id'], (int)$sub['id'],
            $checkout !== null ? (int)$checkout['id'] : null,
            $provider, $ppid, $isFirst ? 'first' : 'renewal',
            round((float)$expected, 2), (string)($snapshot['currency'] ?? 'TRY'),
            $now, $base, $periodEnd,
            json_encode($snapshot, JSON_UNESCAPED_UNICODE),
            (string)($snapshot['contract_version'] ?? COVISCA_CONTRACT_VERSION),
            $now, $now,
        ]);
        $paymentId = (int)$db->lastInsertId();

        // Aboneliği güncelle: fiyat/sözleşme dondurulur.
        $newStatus = 'active';
        $db->prepare(
            "UPDATE subscriptions SET plan_id = ?, status = ?, billing_period = ?, price_snapshot = ?, currency = ?,
                    contract_version = ?, provider = ?, provider_subscription_ref = COALESCE(?, provider_subscription_ref),
                    current_period_start = ?, current_period_end = ?, cancel_at_period_end = 0, pending_plan_id = NULL,
                    pending_billing_period = NULL, updated_at = ?
             WHERE id = ?"
        )->execute([
            $planId, $newStatus, $period, round((float)$expected, 2), (string)($snapshot['currency'] ?? 'TRY'),
            (string)($snapshot['contract_version'] ?? COVISCA_CONTRACT_VERSION), $provider,
            $p['subscription_ref'] ?? null,
            $isFirst ? $now : (string)($sub['current_period_start'] ?? $now),
            $periodEnd, $now, (int)$sub['id'],
        ]);

        $db->prepare(
            "INSERT INTO subscription_events (subscription_id, from_status, to_status, reason, meta, created_at)
             VALUES (?, ?, 'active', ?, ?, ?)"
        )->execute([
            (int)$sub['id'], $status,
            $isFirst ? 'ödeme alındı (ilk aktivasyon)' : 'yenileme ödemesi',
            json_encode(['payment_id' => $paymentId, 'provider' => $provider], JSON_UNESCAPED_UNICODE),
            $now,
        ]);

        if ($checkout !== null) {
            $db->prepare("UPDATE payment_checkouts SET status = 'paid', updated_at = ? WHERE id = ?")
                ->execute([$now, (int)$checkout['id']]);
            if ((int)$checkout['coupon_id'] > 0) {
                $db->prepare('INSERT OR IGNORE INTO coupon_redemptions (coupon_id, user_id, payment_id, created_at) VALUES (?, ?, ?, ?)')
                    ->execute([(int)$checkout['coupon_id'], (int)$sub['user_id'], $paymentId, $now]);
                $db->prepare('UPDATE coupons SET used_count = used_count + 1 WHERE id = ?')
                    ->execute([(int)$checkout['coupon_id']]);
            }
        }

        $db->exec('COMMIT');
    } catch (Throwable $e) {
        @$db->exec('ROLLBACK');
        return ['ok' => false, 'error' => 'Ödeme kaydedilemedi: ' . $e->getMessage()];
    }

    // 5) Fatura + e-postalar (transaction dışında)
    billing_invoice_create($db, $paymentId);
    billing_send_payment_emails($db, (int)$sub['id'], $paymentId, $isFirst);

    return ['ok' => true, 'payment_id' => $paymentId, 'first' => $isFirst];
}

/** Mock akışında sonuç (yalnız mock sağlayıcı etkinken). */
function billing_mock_complete(PDO $db, string $token, string $outcome): array {
    $checkout = billing_checkout_by_token($db, $token);
    if ($checkout === null) return ['ok' => false, 'error' => 'Ödeme oturumu bulunamadı.'];
    if ((string)$checkout['provider'] !== 'mock') return ['ok' => false, 'error' => 'Bu oturum mock değil.'];

    if ($outcome === 'failure') {
        $db->prepare("UPDATE payment_checkouts SET status = 'failed', updated_at = ? WHERE id = ?")
            ->execute([billing_now(), (int)$checkout['id']]);
        $sub = sub_for_integration($db, (int)$checkout['integration_id']);
        if ($sub !== null && (string)$sub['status'] === 'active') {
            sub_transition($db, (int)$sub['id'], 'past_due', 'ödeme başarısız (mock)');
        }
        billing_send_failed_email($db, (int)$checkout['user_id'], $checkout);
        return ['ok' => true, 'status' => 'failure'];
    }

    return billing_apply_payment($db, [
        'provider' => 'mock',
        'provider_payment_id' => 'mock_' . $token,
        'amount' => (float)$checkout['amount'],
        'currency' => (string)$checkout['currency'],
        'subscription_ref' => 'mock-sub_' . $token,
        'checkout_token' => $token,
        'kind' => 'first',
        'raw' => ['mock' => true],
    ]);
}

/**
 * iyzico tarayıcı dönüşü: sağlayıcıdan doğrulayıp abonelik referansını eşler.
 * İlk ödemede abonelik satırı yoksa yer tutucu oluşturulur (süre UZATILMAZ; aktivasyon webhook ile).
 */
function billing_link_callback(PDO $db, string $token): void {
    $checkout = billing_checkout_by_token($db, $token);
    if ($checkout === null || (string)$checkout['provider'] !== 'iyzico' || (string)$checkout['status'] !== 'pending') return;

    // Tek seferlik akış: iyzico form sonucunu sorgula → success ise ödemeyi uygula.
    $meta = json_decode((string)($checkout['provider_payload'] ?? ''), true) ?: [];
    if (($meta['flow'] ?? '') === 'one_time') {
        $formToken = (string)($checkout['provider_ref'] ?? '');
        if ($formToken === '' || !method_exists(payment_provider(), 'retrieveOneTime')) return;
        $r = payment_provider()->retrieveOneTime($formToken, $token);
        if (!empty($r['ok']) && ($r['paymentStatus'] ?? '') === 'SUCCESS' && ($r['paymentId'] ?? '') !== '') {
            billing_apply_payment($db, [
                'provider' => 'iyzico',
                'provider_payment_id' => (string)$r['paymentId'],
                'checkout_token' => $token,
                'amount' => (float)$r['paidPrice'],
                'currency' => (string)($r['currency'] ?? 'TRY'),
            ]);
        }
        return;
    }

    // Abonelik ürünü akışı (gelecekte otomatik yenileme açılırsa kullanılır).
    // iyzico checkoutform doğrulaması iyzico'nun FORM token'ı ile yapılır (provider_ref), Covisca token'ı ile değil.
    $formToken = (string)($checkout['provider_ref'] ?? '');
    if ($formToken === '') return;
    $verify = payment_provider()->verifyPayment($formToken);
    if (empty($verify['ok']) || ($verify['status'] ?? '') !== 'success' || empty($verify['subscription_ref'])) return;
    $subRef = (string)$verify['subscription_ref'];
    $sub = sub_for_integration($db, (int)$checkout['integration_id']);
    if ($sub === null) {
        $now = billing_now();
        $db->prepare("INSERT OR IGNORE INTO subscriptions (user_id, integration_id, plan_id, status, provider, provider_subscription_ref, created_at, updated_at)
                      VALUES (?, ?, ?, 'expired', 'iyzico', ?, ?, ?)")
            ->execute([(int)$checkout['user_id'], (int)$checkout['integration_id'], (int)$checkout['plan_id'], $subRef, $now, $now]);
        $sub = sub_for_integration($db, (int)$checkout['integration_id']);
    }
    if ($sub !== null && (string)($sub['provider_subscription_ref'] ?? '') === '') {
        $db->prepare('UPDATE subscriptions SET provider_subscription_ref = ?, updated_at = ? WHERE id = ?')
            ->execute([$subRef, billing_now(), (int)$sub['id']]);
    }
}

/* ---- Webhook ---- */

/** Ham gövdeyi doğrular, olayı deftere yazar ve işler. Idempotent. */
function billing_handle_webhook(PDO $db, array $headers, string $rawBody): array {
    $provider = payment_provider();
    $v = $provider->verifyWebhook($headers, $rawBody);
    if (empty($v['ok'])) return ['ok' => false, 'http' => 400, 'error' => (string)($v['error'] ?? 'imza geçersiz')];

    $eventId = (string)$v['event_id'];
    $type = (string)$v['type'];
    $data = (array)($v['data'] ?? []);

    try {
        $db->prepare(
            "INSERT INTO payment_events (provider, event_id, type, payload, status, received_at) VALUES (?, ?, ?, ?, 'received', ?)"
        )->execute([$provider->code(), $eventId, $type, $rawBody, billing_now()]);
    } catch (Throwable $e) {
        return ['ok' => true, 'http' => 200, 'duplicate' => true];
    }

    $res = billing_process_event($db, $provider->code(), $eventId, $type, $data);
    $status = !empty($res['ok']) ? (!empty($res['unmatched']) ? 'unmatched' : 'processed') : 'error';
    $db->prepare('UPDATE payment_events SET status = ?, error = ?, processed_at = ? WHERE provider = ? AND event_id = ?')
        ->execute([$status, $res['error'] ?? null, billing_now(), $provider->code(), $eventId]);

    return ['ok' => !empty($res['ok']), 'http' => !empty($res['ok']) ? 200 : 500, 'result' => $res];
}

/** Tek olay işleme. */
function billing_process_event(PDO $db, string $provider, string $eventId, string $type, array $data): array {
    if ($type === 'subscription.order.success') {
        $subRef = (string)($data['subscriptionReferenceCode'] ?? '');
        $orderRef = (string)($data['orderReferenceCode'] ?? '');
        if ($subRef === '' || $orderRef === '') return ['ok' => false, 'error' => 'Referans kodları eksik.'];

        $st = $db->prepare('SELECT * FROM subscriptions WHERE provider_subscription_ref = ? LIMIT 1');
        $st->execute([$subRef]);
        $sub = $st->fetch(PDO::FETCH_ASSOC);
        if (!$sub) return ['ok' => true, 'unmatched' => true];

        return billing_apply_payment($db, [
            'provider' => $provider,
            'provider_payment_id' => $orderRef,
            'amount' => null, // tutar sözleşmeden gelir
            'currency' => (string)($sub['currency'] ?? 'TRY'),
            'subscription_ref' => $subRef,
            'kind' => 'renewal',
            'raw' => $data,
        ]);
    }

    if ($type === 'subscription.order.failure') {
        $subRef = (string)($data['subscriptionReferenceCode'] ?? '');
        $orderRef = (string)($data['orderReferenceCode'] ?? '');
        if ($subRef === '') return ['ok' => false, 'error' => 'Abonelik referansı yok.'];
        $st = $db->prepare('SELECT * FROM subscriptions WHERE provider_subscription_ref = ? LIMIT 1');
        $st->execute([$subRef]);
        $sub = $st->fetch(PDO::FETCH_ASSOC);
        if (!$sub) return ['ok' => true, 'unmatched' => true];

        // Aynı sipariş için başarılı ödeme varsa geç gelen hata yok sayılır.
        $st = $db->prepare("SELECT 1 FROM payments WHERE provider = ? AND provider_payment_id = ? AND status = 'paid'");
        $st->execute([$provider, $orderRef]);
        if ($st->fetchColumn()) return ['ok' => true];

        $db->prepare(
            "INSERT OR IGNORE INTO payments (user_id, integration_id, subscription_id, provider, provider_payment_id, kind,
                    amount, currency, status, price_snapshot, contract_version, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, 'renewal', ?, ?, 'failed', ?, ?, ?, ?)"
        )->execute([
            (int)$sub['user_id'], (int)$sub['integration_id'], (int)$sub['id'], $provider, $orderRef,
            (float)($sub['price_snapshot'] ?? 0), (string)($sub['currency'] ?? 'TRY'),
            json_encode(['failed_event' => $eventId]), (string)($sub['contract_version'] ?? ''),
            billing_now(), billing_now(),
        ]);

        if (in_array((string)$sub['status'], ['active', 'trialing'], true)) {
            sub_transition($db, (int)$sub['id'], 'past_due', 'yenileme ödemesi başarısız', ['event' => $eventId]);
        }
        billing_send_failed_email($db, (int)$sub['user_id'], ['amount' => (float)($sub['price_snapshot'] ?? 0)]);
        return ['ok' => true];
    }

    if (str_contains($type, 'refund')) {
        return billing_process_refund_event($db, $provider, $data);
    }

    if (str_contains($type, 'dispute') || str_contains($type, 'chargeback')) {
        return billing_process_dispute_event($db, $provider, $data);
    }

    return ['ok' => true]; // tanınmayan olay: kayıt tutuldu, işlem yok
}

/* ---- Fatura / e-posta ---- */

function billing_invoice_create(PDO $db, int $paymentId): ?int {
    $st = $db->prepare('SELECT * FROM payments WHERE id = ? LIMIT 1');
    $st->execute([$paymentId]);
    $p = $st->fetch(PDO::FETCH_ASSOC);
    if (!$p) return null;
    $st = $db->prepare('SELECT id FROM invoices WHERE payment_id = ? LIMIT 1');
    $st->execute([$paymentId]);
    $existing = $st->fetchColumn();
    if ($existing !== false) return (int)$existing;

    $seq = (int)$db->query('SELECT COUNT(*) FROM invoices')->fetchColumn() + 1;
    $number = 'CVS-' . date('Y') . '-' . str_pad((string)$seq, 6, '0', STR_PAD_LEFT);
    try {
        $db->prepare('INSERT INTO invoices (payment_id, number, amount, vat, currency, issued_at) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$paymentId, $number, (float)$p['amount'], round((float)$p['amount'] * 20 / 120, 2), (string)$p['currency'], billing_now()]);
    } catch (Throwable $e) {
        return null;
    }
    return (int)$db->lastInsertId();
}

function billing_send_payment_emails(PDO $db, int $subscriptionId, int $paymentId, bool $isFirst): void {
    $st = $db->prepare('SELECT s.*, p.name AS plan_name, i.store_name, i.seller_id FROM subscriptions s
                        JOIN plans p ON p.id = s.plan_id JOIN integrations i ON i.id = s.integration_id
                        WHERE s.id = ?');
    $st->execute([$subscriptionId]);
    $sub = $st->fetch(PDO::FETCH_ASSOC);
    if (!$sub) return;
    $st = $db->prepare('SELECT * FROM payments WHERE id = ?');
    $st->execute([$paymentId]);
    $pay = $st->fetch(PDO::FETCH_ASSOC);
    if (!$pay) return;

    $uid = (int)$sub['user_id'];
    $email = billing_user_email($db, $uid);
    if ($email === '') return;

    $vars = [
        'CUSTOMER_NAME' => mail_customer_name($db, $uid),
        'LOGO_URL' => '',
        'YEAR' => date('Y'),
    ];

    // 06 ödeme onayı
    mail_enqueue($db, $uid, '06-odeme-onayi', $email, $vars + [
        'PLAN_NAME' => (string)$sub['plan_name'],
        'AMOUNT' => mail_money((float)$pay['amount']),
        'PAYMENT_DATE' => mail_date((string)($pay['paid_at'] ?? billing_now())),
        'TRANSACTION_ID' => (string)$pay['provider_payment_id'],
        'BILLING_URL' => covisca_app_url() . '/panel/abonelik',
    ], 'pay-ok:' . $paymentId);

    // 05 abonelik aktif (yalnız ilk)
    if ($isFirst) {
        mail_enqueue($db, $uid, '05-abonelik-aktif', $email, $vars + [
            'PLAN_NAME' => (string)$sub['plan_name'],
            'STORE_NAME' => (string)(($sub['store_name'] ?? '') !== '' ? $sub['store_name'] : ('Mağaza #' . $sub['seller_id'])),
            'BILLING_PERIOD' => (string)$sub['billing_period'] === 'yearly' ? 'Yıllık' : 'Aylık',
            'PERIOD_END' => mail_date((string)$sub['current_period_end']),
            'BILLING_URL' => covisca_app_url() . '/panel/abonelik',
        ], 'sub-active:' . $subscriptionId . ':' . (string)$sub['current_period_end']);
    }

    // 12 fatura hazır
    $st = $db->prepare('SELECT * FROM invoices WHERE payment_id = ?');
    $st->execute([$paymentId]);
    $inv = $st->fetch(PDO::FETCH_ASSOC);
    if ($inv) {
        mail_enqueue($db, $uid, '12-fatura-hazir', $email, $vars + [
            'INVOICE_NUMBER' => (string)$inv['number'],
            'INVOICE_DATE' => mail_date((string)$inv['issued_at']),
            'AMOUNT' => mail_money((float)$inv['amount']),
            'INVOICE_URL' => covisca_app_url() . '/panel/abonelik',
        ], 'invoice:' . (int)$inv['id']);
    }

    mail_process_queue($db, 20);
}

function billing_send_failed_email(PDO $db, int $userId, array $ctx): void {
    $email = billing_user_email($db, $userId);
    if ($email === '') return;
    $ent = sub_entitlements($db, $userId);
    $planName = $ent['plan'] !== null ? (string)$ent['plan']['name'] : 'Covisca';
    mail_enqueue($db, $userId, '09-odeme-basarisiz', $email, [
        'CUSTOMER_NAME' => mail_customer_name($db, $userId),
        'PLAN_NAME' => $planName,
        'AMOUNT' => mail_money((float)($ctx['amount'] ?? 0)),
        'PAYMENT_DATE' => mail_date(billing_now()),
        'BILLING_URL' => covisca_app_url() . '/panel/abonelik',
    ], 'pay-fail:' . $userId . ':' . gmdate('Y-m-d') . ':' . (string)($ctx['token'] ?? $ctx['provider_payment_id'] ?? ''));
    mail_process_queue($db, 10);
}

/* ---- İade / itiraz ---- */

function billing_refund(PDO $db, int $paymentId, float $amount, string $reason, string $actor = 'admin'): array {
    $st = $db->prepare('SELECT * FROM payments WHERE id = ? LIMIT 1');
    $st->execute([$paymentId]);
    $pay = $st->fetch(PDO::FETCH_ASSOC);
    if (!$pay) return ['ok' => false, 'error' => 'Ödeme bulunamadı.'];
    if ((string)$pay['status'] !== 'paid' && (string)$pay['status'] !== 'partially_refunded') {
        return ['ok' => false, 'error' => 'Bu ödeme iade edilebilir durumda değil.'];
    }

    $st = $db->prepare("SELECT COALESCE(SUM(amount),0) FROM refunds WHERE payment_id = ? AND status IN ('done','pending')");
    $st->execute([$paymentId]);
    $refunded = (float)$st->fetchColumn();
    $remaining = round((float)$pay['amount'] - $refunded, 2);
    $amount = round($amount, 2);
    if ($amount <= 0 || $amount > $remaining + 0.001) {
        return ['ok' => false, 'error' => 'İade tutarı kalan tutarı aşamaz (kalan: ' . number_format($remaining, 2, ',', '.') . ').'];
    }

    $res = payment_provider()->refund((string)$pay['provider_payment_id'], $amount, $reason);
    $status = !empty($res['ok']) ? 'done' : 'pending_manual';
    $db->prepare('INSERT INTO refunds (payment_id, amount, reason, status, provider_ref, created_at) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([$paymentId, $amount, $reason, $status, (string)($res['provider_ref'] ?? ''), billing_now()]);

    $newStatus = $amount >= $remaining - 0.001 ? 'refunded' : 'partially_refunded';
    $db->prepare('UPDATE payments SET status = ?, updated_at = ? WHERE id = ?')->execute([$newStatus, billing_now(), $paymentId]);

    if ($newStatus === 'refunded') {
        $st = $db->prepare('SELECT * FROM subscriptions WHERE id = ? LIMIT 1');
        $st->execute([(int)$pay['subscription_id']]);
        $sub = $st->fetch(PDO::FETCH_ASSOC);
        if ($sub && in_array((string)$sub['status'], ['active', 'past_due'], true)) {
            sub_transition($db, (int)$sub['id'], 'expired', 'tam iade', ['payment_id' => $paymentId]);
        }
    }

    billing_audit($db, $actor, 'refund.create', 'payment', $paymentId,
        ['status' => $pay['status']],
        ['amount' => $amount, 'new_status' => $newStatus, 'provider_ok' => !empty($res['ok'])]);

    return ['ok' => true, 'status' => $status, 'payment_status' => $newStatus, 'provider_error' => $res['error'] ?? null];
}

function billing_dispute_open(PDO $db, int $paymentId, float $amount, string $note = '', string $providerRef = ''): array {
    $st = $db->prepare('SELECT * FROM payments WHERE id = ?');
    $st->execute([$paymentId]);
    $pay = $st->fetch(PDO::FETCH_ASSOC);
    if (!$pay) return ['ok' => false, 'error' => 'Ödeme bulunamadı.'];

    $db->prepare('INSERT INTO disputes (payment_id, provider_ref, status, amount, note, created_at) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([$paymentId, $providerRef, 'open', $amount, $note, billing_now()]);
    $db->prepare("UPDATE payments SET status = 'disputed', updated_at = ? WHERE id = ?")->execute([billing_now(), $paymentId]);

    $st = $db->prepare('SELECT * FROM subscriptions WHERE id = ?');
    $st->execute([(int)$pay['subscription_id']]);
    $sub = $st->fetch(PDO::FETCH_ASSOC);
    if ($sub && (string)$sub['status'] === 'active') {
        sub_transition($db, (int)$sub['id'], 'suspended', 'ödeme itirazı', ['payment_id' => $paymentId]);
    }
    billing_audit($db, 'system', 'dispute.open', 'payment', $paymentId, [], ['amount' => $amount, 'note' => $note]);
    return ['ok' => true];
}

function billing_process_refund_event(PDO $db, string $provider, array $data): array {
    $ppid = (string)($data['paymentId'] ?? $data['orderReferenceCode'] ?? '');
    $amount = isset($data['refundAmount']) ? (float)$data['refundAmount'] : null;
    if ($ppid === '') return ['ok' => true];
    $st = $db->prepare('SELECT * FROM payments WHERE provider = ? AND provider_payment_id = ? LIMIT 1');
    $st->execute([$provider, $ppid]);
    $pay = $st->fetch(PDO::FETCH_ASSOC);
    if (!$pay) return ['ok' => true, 'unmatched' => true];
    $res = billing_refund($db, (int)$pay['id'], $amount ?? (float)$pay['amount'], 'sağlayıcı iade bildirimi', 'provider');
    if (empty($res['ok'])) {
        // Aşırı/işlenemez iade olayı sessizce "başarılı" sayılmaz: olay hata durumunda kalır, admin görür.
        return ['ok' => false, 'error' => (string)($res['error'] ?? 'iade olayı işlenemedi'), 'payment_id' => (int)$pay['id']];
    }
    return ['ok' => true, 'payment_id' => (int)$pay['id'], 'payment_status' => (string)($res['payment_status'] ?? '')];
}

function billing_process_dispute_event(PDO $db, string $provider, array $data): array {
    $ppid = (string)($data['paymentId'] ?? $data['orderReferenceCode'] ?? '');
    if ($ppid === '') return ['ok' => true];
    $st = $db->prepare('SELECT * FROM payments WHERE provider = ? AND provider_payment_id = ? LIMIT 1');
    $st->execute([$provider, $ppid]);
    $pay = $st->fetch(PDO::FETCH_ASSOC);
    if (!$pay) return ['ok' => true, 'unmatched' => true];
    billing_dispute_open($db, (int)$pay['id'], (float)($data['amount'] ?? $pay['amount']), 'sağlayıcı itiraz bildirimi', (string)($data['disputeId'] ?? ''));
    return ['ok' => true];
}

/* ---- Plan değişimi / iptal ---- */

function billing_change_plan(PDO $db, int $userId, int $integrationId, string $planCode,
                             string $period = 'monthly', string $actor = 'user'): array {
    $plan = sub_plan($db, $planCode);
    if ($plan === null || (int)$plan['is_public'] !== 1) return ['ok' => false, 'error' => 'Paket bulunamadı.'];
    $sub = sub_for_integration($db, $integrationId);
    if (!$sub || (int)$sub['user_id'] !== $userId) return ['ok' => false, 'error' => 'Abonelik bulunamadı.'];
    if ((string)$sub['status'] !== 'active') return ['ok' => false, 'error' => 'Yalnız aktif abonelikte paket değiştirilebilir.'];

    $curPrice = (float)($sub['price_snapshot'] ?? 0);
    $newPrice = billing_list_price($db, $userId, $plan, $period);
    $isUpgrade = $newPrice > $curPrice;

    if ($isUpgrade) {
        $old = ['plan_id' => (int)$sub['plan_id'], 'price' => $curPrice];
        $db->prepare('UPDATE subscriptions SET plan_id = ?, billing_period = ?, price_snapshot = ?, currency = ?,
                      current_period_start = ?, current_period_end = ?, updated_at = ? WHERE id = ?')
            ->execute([(int)$plan['id'], $period, $newPrice, billing_currency($plan), billing_now(),
                       billing_add_period(billing_now(), $period), billing_now(), (int)$sub['id']]);
        billing_audit($db, $actor, 'plan.upgrade', 'subscription', (int)$sub['id'], $old,
            ['plan_id' => (int)$plan['id'], 'price' => $newPrice, 'period' => $period]);
        return ['ok' => true, 'mode' => 'immediate'];
    }

    $db->prepare('UPDATE subscriptions SET pending_plan_id = ?, pending_billing_period = ?, updated_at = ? WHERE id = ?')
        ->execute([(int)$plan['id'], $period, billing_now(), (int)$sub['id']]);
    billing_audit($db, $actor, 'plan.downgrade_scheduled', 'subscription', (int)$sub['id'],
        ['plan_id' => (int)$sub['plan_id']], ['pending_plan_id' => (int)$plan['id'], 'period' => $period]);
    return ['ok' => true, 'mode' => 'period_end'];
}

/** Dönem sonunda bekleyen plan değişimini uygular. */
function billing_apply_pending_plan(PDO $db, array $sub): array {
    if ((int)($sub['pending_plan_id'] ?? 0) <= 0) return ['ok' => true];
    $plan = sub_plan_by_id($db, (int)$sub['pending_plan_id']);
    if ($plan === null) return ['ok' => false, 'error' => 'Bekleyen paket bulunamadı.'];
    $period = (string)($sub['pending_billing_period'] ?? 'monthly');
    $db->prepare('UPDATE subscriptions SET plan_id = ?, billing_period = ?, price_snapshot = ?, currency = ?,
                  pending_plan_id = NULL, pending_billing_period = NULL, updated_at = ? WHERE id = ?')
        ->execute([(int)$plan['id'], $period, billing_list_price($db, (int)$sub['user_id'], $plan, $period),
                   billing_currency($plan), billing_now(), (int)$sub['id']]);
    billing_audit($db, 'system', 'plan.downgrade_applied', 'subscription', (int)$sub['id'],
        ['pending_plan_id' => (int)$plan['id']], ['plan_id' => (int)$plan['id']]);
    return ['ok' => true];
}

/* ---- Denetim / mutabakat ---- */

function billing_audit(PDO $db, string $actor, string $action, string $entity, int $entityId,
                       array $before = [], array $after = []): void {
    $db->prepare('INSERT INTO billing_audit (actor, action, entity, entity_id, before_json, after_json, created_at)
                  VALUES (?, ?, ?, ?, ?, ?, ?)')->execute([
        $actor, $action, $entity, $entityId,
        json_encode($before, JSON_UNESCAPED_UNICODE), json_encode($after, JSON_UNESCAPED_UNICODE), billing_now(),
    ]);
}

/**
 * Yerel mutabakat: ödenen her işlem ↔ abonelik dönemi ↔ fatura ↔ iade toplamı.
 * Sağlayıcı tarafı ekstre karşılaştırması adaptörde listPayments desteklenince genişletilir.
 */
function billing_reconcile(PDO $db, string $from = '', string $to = ''): array {
    $from = $from !== '' ? $from : gmdate('Y-m-d 00:00:00', time() - 30 * 86400);
    $to = $to !== '' ? $to : billing_now();
    $st = $db->prepare('SELECT * FROM payments WHERE paid_at >= ? AND paid_at <= ? ORDER BY id');
    $st->execute([$from, $to]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);

    $checked = 0; $matched = 0; $mismatched = 0; $issues = [];
    foreach ($rows as $p) {
        $checked++;
        $problems = [];
        if ((string)$p['status'] === 'paid') {
            $st = $db->prepare('SELECT COUNT(*) FROM invoices WHERE payment_id = ?');
            $st->execute([(int)$p['id']]);
            if ((int)$st->fetchColumn() !== 1) $problems[] = 'fatura yok';
            if ((float)$p['amount'] <= 0) $problems[] = 'tutar sıfır';
            $st = $db->prepare("SELECT COALESCE(SUM(amount),0) FROM refunds WHERE payment_id = ? AND status = 'done'");
            $st->execute([(int)$p['id']]);
            if ((float)$st->fetchColumn() > (float)$p['amount'] + 0.001) $problems[] = 'iade tutarı aşıyor';
        }
        if ($problems) {
            $mismatched++;
            $issues[] = ['payment_id' => (int)$p['id'], 'provider_payment_id' => $p['provider_payment_id'], 'issues' => $problems];
        } else {
            $matched++;
        }
    }

    $report = ['issues' => $issues, 'from' => $from, 'to' => $to];
    $db->prepare('INSERT INTO reconciliation_runs (provider, from_at, to_at, checked, matched, mismatched, report_json, created_at)
                  VALUES (?, ?, ?, ?, ?, ?, ?, ?)')->execute([
        payment_provider()->code(), $from, $to, $checked, $matched, $mismatched,
        json_encode($report, JSON_UNESCAPED_UNICODE), billing_now(),
    ]);

    return ['checked' => $checked, 'matched' => $matched, 'mismatched' => $mismatched, 'issues' => $issues];
}

/** Sırası değişmiş / eşleşmemiş olayları yeniden işle (geç gelen webhook). */
function billing_retry_unmatched(PDO $db, int $limit = 50): array {
    $st = $db->prepare("SELECT * FROM payment_events WHERE status IN ('unmatched','error') ORDER BY id LIMIT " . max(1, min(200, $limit)));
    $st->execute();
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    $done = 0; $still = 0;
    foreach ($rows as $e) {
        $data = json_decode((string)$e['payload'], true);
        if (!is_array($data)) continue;
        $res = billing_process_event($db, (string)$e['provider'], (string)$e['event_id'], (string)$e['type'], $data);
        if (!empty($res['ok']) && empty($res['unmatched'])) {
            $db->prepare("UPDATE payment_events SET status = 'processed', error = NULL, processed_at = ? WHERE id = ?")
                ->execute([billing_now(), (int)$e['id']]);
            $done++;
        } else {
            $still++;
        }
    }
    return ['reprocessed' => $done, 'pending' => $still];
}

/* ---- Zamanlanmış işler (cron) ---- */
/** Deneme bitiş uyarısı (24 saat kala), yenileme hatırlatması (3 gün kala), bitiş bildirimi. */
function billing_cron(PDO $db): array {
    $stats = ['trial_warn' => 0, 'renew_warn' => 0, 'expired_mail' => 0, 'pending_plan' => 0];
    $now = time();

    $subs = $db->query("SELECT s.*, p.name AS plan_name, p.grace_days, i.store_name, i.seller_id
                        FROM subscriptions s JOIN plans p ON p.id = s.plan_id JOIN integrations i ON i.id = s.integration_id")->fetchAll(PDO::FETCH_ASSOC);

    foreach ($subs as $sub) {
        $uid = (int)$sub['user_id'];
        $email = billing_user_email($db, $uid);
        if ($email === '') continue;
        $vars = [
            'CUSTOMER_NAME' => mail_customer_name($db, $uid),
            'PLANS_URL' => covisca_app_url() . '/panel/abonelik',
            'BILLING_URL' => covisca_app_url() . '/panel/abonelik',
        ];

        if ((string)$sub['status'] === 'trialing') {
            $end = sub_ts((string)$sub['trial_ends_at']);
            if ($end > $now && $end - $now <= 86400) {
                $ok = mail_enqueue($db, $uid, '08-deneme-bitis', $email, $vars + [
                    'HOURS_LEFT' => (string)max(1, (int)ceil(($end - $now) / 3600)),
                    'TRIAL_END' => mail_date((string)$sub['trial_ends_at']),
                ], 'trial-warn:' . (int)$sub['id']);
                if ($ok !== null) $stats['trial_warn']++;
            }
            continue;
        }

        if ((string)$sub['status'] === 'active') {
            $end = sub_ts((string)$sub['current_period_end']);
            if ($end > $now && $end - $now <= 3 * 86400 && (int)$sub['cancel_at_period_end'] === 0) {
                $ok = mail_enqueue($db, $uid, '07-abonelik-yenileme', $email, $vars + [
                    'PLAN_NAME' => (string)$sub['plan_name'],
                    'RENEWAL_DATE' => mail_date((string)$sub['current_period_end']),
                    'AMOUNT' => mail_money((float)($sub['price_snapshot'] ?? 0)),
                ], 'renew-warn:' . (int)$sub['id'] . ':' . (string)$sub['current_period_end']);
                if ($ok !== null) $stats['renew_warn']++;
            }
            if ((int)($sub['pending_plan_id'] ?? 0) > 0 && $end <= $now) {
                billing_apply_pending_plan($db, $sub);
                $stats['pending_plan']++;
            }
        }

        if (in_array((string)$sub['status'], ['expired', 'canceled'], true)) {
            $ok = mail_enqueue($db, $uid, '13-abonelik-bitis', $email, $vars + [
                'PLAN_NAME' => (string)$sub['plan_name'],
                'PERIOD_END' => mail_date((string)($sub['current_period_end'] ?: $sub['trial_ends_at'])),
            ], 'sub-end:' . (int)$sub['id'] . ':' . (string)($sub['current_period_end'] ?: $sub['trial_ends_at']));
            if ($ok !== null) $stats['expired_mail']++;
        }
    }

    mail_process_queue($db, 30);
    return $stats;
}
