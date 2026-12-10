<?php
declare(strict_types=1);

/*
 * covisca — admin servis katmanı (ödeme/abonelik/fiyat/iade/müşteri geçmişi).
 *
 * Not: Bu turda yalnız SERVİS katmanı hazırdır; HTTP admin paneli ve yetkilendirmesi
 * bir sonraki adımdır. Bu fonksiyonlar doğrudan çağrılmamalı, admin oturumu ile sarılmalıdır.
 */

require_once __DIR__ . '/billing.php';

/** @return array<int, array<string,mixed>> */
function admin_payments_list(PDO $db, array $f = []): array {
    $where = ['1=1'];
    $args = [];
    if (!empty($f['user_id'])) { $where[] = 'p.user_id = ?'; $args[] = (int)$f['user_id']; }
    if (!empty($f['store_id'])) { $where[] = 'p.integration_id = ?'; $args[] = (int)$f['store_id']; }
    if (!empty($f['status'])) { $where[] = 'p.status = ?'; $args[] = (string)$f['status']; }
    if (!empty($f['from'])) { $where[] = 'p.paid_at >= ?'; $args[] = (string)$f['from']; }
    if (!empty($f['to'])) { $where[] = 'p.paid_at <= ?'; $args[] = (string)$f['to']; }
    $limit = max(1, min(500, (int)($f['limit'] ?? 100)));
    $sql = "SELECT p.*, u.email, i.store_name, i.seller_id, s.status AS subscription_status
            FROM payments p
            LEFT JOIN users u ON u.id = p.user_id
            LEFT JOIN integrations i ON i.id = p.integration_id
            LEFT JOIN subscriptions s ON s.id = p.subscription_id
            WHERE " . implode(' AND ', $where) . " ORDER BY p.id DESC LIMIT $limit";
    $st = $db->prepare($sql);
    $st->execute($args);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** Kullanıcının tüm mağaza/abonelik/ödeme geçmişi. */
function admin_customer_history(PDO $db, int $userId): array {
    $st = $db->prepare('SELECT id, email, name, created_at FROM users WHERE id = ?');
    $st->execute([$userId]);
    $user = $st->fetch(PDO::FETCH_ASSOC) ?: null;

    $st = $db->prepare(
        "SELECT s.*, p.code AS plan_code, p.name AS plan_name, i.seller_id, i.store_name, i.marketplace
         FROM subscriptions s JOIN plans p ON p.id = s.plan_id JOIN integrations i ON i.id = s.integration_id
         WHERE s.user_id = ? ORDER BY s.id"
    );
    $st->execute([$userId]);
    $subs = $st->fetchAll(PDO::FETCH_ASSOC);

    $payments = admin_payments_list($db, ['user_id' => $userId, 'limit' => 200]);

    $st = $db->prepare(
        "SELECT e.* FROM payment_events e WHERE e.payload LIKE ? ORDER BY e.id DESC LIMIT 50"
    );
    $st->execute(['%"' . $userId . '"%']);
    $events = $st->fetchAll(PDO::FETCH_ASSOC);

    $st = $db->prepare('SELECT * FROM billing_audit WHERE entity = ? AND entity_id IN (SELECT id FROM subscriptions WHERE user_id = ?) ORDER BY id DESC LIMIT 50');
    $st->execute(['subscription', $userId]);
    $audit = $st->fetchAll(PDO::FETCH_ASSOC);

    return ['user' => $user, 'subscriptions' => $subs, 'payments' => $payments, 'events' => $events, 'audit' => $audit];
}

/** İade oluştur (admin). */
function admin_refund(PDO $db, int $paymentId, float $amount, string $reason, string $actor = 'admin'): array {
    return billing_refund($db, $paymentId, $amount, $reason, $actor);
}

/** Plan fiyatı güncelle — mevcut abonelerin sözleşmesi DEĞİŞMEZ. */
function admin_plan_price_update(PDO $db, int $planId, float $monthly, float $yearly, string $actor = 'admin'): array {
    $plan = sub_plan_by_id($db, $planId);
    if ($plan === null) return ['ok' => false, 'error' => 'Paket bulunamadı.'];
    if ($monthly < 0 || $yearly < 0) return ['ok' => false, 'error' => 'Fiyat negatif olamaz.'];
    $db->prepare('UPDATE plans SET price_monthly = ?, price_yearly = ?, updated_at = ? WHERE id = ?')
        ->execute([round($monthly, 2), round($yearly, 2), billing_now(), $planId]);
    billing_audit($db, $actor, 'plan.price_update', 'plan', $planId,
        ['price_monthly' => (float)$plan['price_monthly'], 'price_yearly' => (float)$plan['price_yearly']],
        ['price_monthly' => round($monthly, 2), 'price_yearly' => round($yearly, 2)]);
    return ['ok' => true];
}

/** Ürün/paket özellik ve limit düzenleme (admin). */
function admin_plan_feature_set(PDO $db, int $planId, string $feature, bool $enabled, string $actor = 'admin'): array {
    if (!isset(SUB_FEATURES[$feature])) return ['ok' => false, 'error' => 'Bilinmeyen özellik.'];
    $db->prepare('INSERT INTO plan_features (plan_id, feature_key, enabled) VALUES (?, ?, ?)
                  ON CONFLICT(plan_id, feature_key) DO UPDATE SET enabled = excluded.enabled')
        ->execute([$planId, $feature, $enabled ? 1 : 0]);
    billing_audit($db, $actor, 'plan.feature_set', 'plan', $planId, [], ['feature' => $feature, 'enabled' => $enabled]);
    return ['ok' => true];
}

function admin_plan_limit_set(PDO $db, int $planId, string $key, int $value, string $actor = 'admin'): array {
    if (!in_array($key, ['report_days', 'max_products', 'max_stores'], true)) return ['ok' => false, 'error' => 'Bilinmeyen limit.'];
    $db->prepare('INSERT INTO plan_limits (plan_id, limit_key, limit_value) VALUES (?, ?, ?)
                  ON CONFLICT(plan_id, limit_key) DO UPDATE SET limit_value = excluded.limit_value')
        ->execute([$planId, $key, $value]);
    billing_audit($db, $actor, 'plan.limit_set', 'plan', $planId, [], ['key' => $key, 'value' => $value]);
    return ['ok' => true];
}

/** Müşteriye özel fiyat. */
function admin_customer_price_set(PDO $db, int $userId, int $planId, float $price, string $note = '', string $actor = 'admin'): array {
    if ($price <= 0) return ['ok' => false, 'error' => 'Fiyat 0’dan büyük olmalı.'];
    $db->prepare('INSERT INTO customer_prices (user_id, plan_id, price, note, created_at) VALUES (?, ?, ?, ?, ?)
                  ON CONFLICT(user_id, plan_id) DO UPDATE SET price = excluded.price, note = excluded.note')
        ->execute([$userId, $planId, round($price, 2), $note, billing_now()]);
    billing_audit($db, $actor, 'customer_price.set', 'user', $userId, [], ['plan_id' => $planId, 'price' => round($price, 2)]);
    return ['ok' => true];
}

/** Kupon oluştur/güncelle. */
function admin_coupon_save(PDO $db, array $in, string $actor = 'admin'): array {
    $code = strtoupper(trim((string)($in['code'] ?? '')));
    if ($code === '') return ['ok' => false, 'error' => 'Kupon kodu gerekli.'];
    $type = (string)($in['type'] ?? 'percent') === 'fixed' ? 'fixed' : 'percent';
    $value = (float)($in['value'] ?? 0);
    if ($value <= 0) return ['ok' => false, 'error' => 'Kupon değeri 0’dan büyük olmalı.'];
    if ($type === 'percent' && $value > 100) return ['ok' => false, 'error' => 'Yüzde 100’ü aşamaz.'];

    $db->prepare(
        'INSERT INTO coupons (code, type, value, plan_code, max_uses, starts_at, ends_at, is_active, created_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
         ON CONFLICT(code) DO UPDATE SET type=excluded.type, value=excluded.value, plan_code=excluded.plan_code,
           max_uses=excluded.max_uses, starts_at=excluded.starts_at, ends_at=excluded.ends_at, is_active=excluded.is_active'
    )->execute([
        $code, $type, $value, (string)($in['plan_code'] ?? '') ?: null,
        (int)($in['max_uses'] ?? 0), (string)($in['starts_at'] ?? '') ?: null,
        (string)($in['ends_at'] ?? '') ?: null, !empty($in['is_active']) ? 1 : 0, billing_now(),
    ]);
    billing_audit($db, $actor, 'coupon.save', 'coupon', 0, [], ['code' => $code, 'type' => $type, 'value' => $value]);
    return ['ok' => true];
}

/** Sağlayıcı plan referansı eşleme. */
function admin_plan_provider_ref(PDO $db, int $planId, string $ref, string $actor = 'admin'): array {
    $db->prepare('UPDATE plans SET provider_plan_ref = ?, updated_at = ? WHERE id = ?')->execute([$ref, billing_now(), $planId]);
    billing_audit($db, $actor, 'plan.provider_ref', 'plan', $planId, [], ['provider_plan_ref' => $ref]);
    return ['ok' => true];
}

/** Aboneliği askıya al / geri aç (admin). */
function admin_subscription_status(PDO $db, int $subscriptionId, string $status, string $reason, string $actor = 'admin'): array {
    $sub = sub_by_id($db, $subscriptionId);
    if ($sub === null) return ['ok' => false, 'error' => 'Abonelik bulunamadı.'];
    $r = sub_transition($db, $subscriptionId, $status, $reason);
    if (!empty($r['ok'])) billing_audit($db, $actor, 'subscription.status', 'subscription', $subscriptionId, ['status' => $sub['status']], ['status' => $status]);
    return $r;
}

/** Mutabakat çalıştır. */
function admin_reconcile(PDO $db, string $from = '', string $to = ''): array {
    return billing_reconcile($db, $from, $to);
}
