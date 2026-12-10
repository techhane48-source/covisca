<?php
declare(strict_types=1);

/*
 * covisca — ticari abonelik çekirdeği (ödeme sağlayıcısından bağımsız).
 *
 * Model:
 *   - Abonelik = TEK mağaza (integrations satırı). Kullanıcı birden çok mağaza için
 *     ayrı abonelik alabilir.
 *   - Deneme 7 gün, mağaza başına ÖMÜR BOYU 1 kez (store_trials defteri).
 *     Aynı mağaza farklı hesaplarla tekrar deneme alamaz.
 *   - Paket özellikleri ve limitleri veritabanındadır (plan_features / plan_limits);
 *     kodda fiyat/özellik sabiti yoktur.
 *   - Durumlar: trialing, active, past_due, canceled, expired, suspended.
 *   - Süre bitince veri SİLİNMEZ; yalnız erişim kapanır. Yenileme erişimi geri açar.
 */

require_once __DIR__ . '/db.php';

const SUB_STATUSES = ['trialing', 'active', 'past_due', 'canceled', 'expired', 'suspended'];

/** Özellik anahtarının müşteri dostu etiketi (bilinmiyorsa anahtar döner). */
function sub_feature_label(string $key): string {
    return SUB_FEATURES[$key] ?? $key;
}

/** Kod tarafında tanınan özellik anahtarları (hangi planda olduğu DB'de). */
const SUB_FEATURES = [
    'dashboard' => 'Temel panel',
    'orders' => 'Sipariş listesi',
    'products' => 'Ürün ve maliyet yönetimi',
    'reports.basic' => '30 günlük kâr raporları',
    'reports.advanced' => 'Gelişmiş analizler',
    'reports.penalty_detail' => 'Detaylı ceza ve iade giderleri',
    'export.excel' => 'Excel dışa aktarma',
    'promo.tools' => 'Promosyon araçları',
    'api.access' => 'API erişimi',
];

/** Durum geçiş matrisi (açık ve test edilebilir). */
const SUB_TRANSITIONS = [
    'none' => ['trialing', 'active'],
    'trialing' => ['active', 'expired', 'canceled', 'suspended'],
    'active' => ['past_due', 'canceled', 'expired', 'suspended'],
    'past_due' => ['active', 'expired', 'canceled', 'suspended'],
    'canceled' => ['active', 'expired'],
    'expired' => ['active'],
    'suspended' => ['active', 'canceled', 'expired'],
];

function sub_now(): string {
    return gmdate('Y-m-d H:i:s');
}

/** Yazma kilidi al (BEGIN IMMEDIATE); kısa süreli kilit çakışmalarında yeniden dener. */
function sub_begin(PDO $db): bool {
    for ($i = 0; $i < 6; $i++) {
        try {
            $db->exec('BEGIN IMMEDIATE');
            return true;
        } catch (Throwable $e) {
            usleep(120000 * ($i + 1));
        }
    }
    return false;
}

function sub_ts(?string $utc): int {
    if ($utc === null || $utc === '') return 0;
    try {
        return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->getTimestamp();
    } catch (Throwable $e) {
        return 0;
    }
}

/* ---- Planlar ---- */

/** @return array<int, array<string,mixed>> */
function sub_plans(PDO $db, bool $publicOnly = true): array {
    $sql = 'SELECT * FROM plans' . ($publicOnly ? ' WHERE is_public = 1 AND is_active = 1' : '') . ' ORDER BY sort_order, id';
    return $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
}

function sub_plan(PDO $db, string $code): ?array {
    $st = $db->prepare('SELECT * FROM plans WHERE code = ? LIMIT 1');
    $st->execute([$code]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function sub_plan_by_id(PDO $db, int $id): ?array {
    $st = $db->prepare('SELECT * FROM plans WHERE id = ? LIMIT 1');
    $st->execute([$id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/** @return array<string,bool> */
function sub_plan_features(PDO $db, int $planId): array {
    $st = $db->prepare('SELECT feature_key, enabled FROM plan_features WHERE plan_id = ?');
    $st->execute([$planId]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[(string)$r['feature_key']] = (int)$r['enabled'] === 1;
    }
    return $out;
}

/** @return array<string,int> */
function sub_plan_limits(PDO $db, int $planId): array {
    $st = $db->prepare('SELECT limit_key, limit_value FROM plan_limits WHERE plan_id = ?');
    $st->execute([$planId]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[(string)$r['limit_key']] = (int)$r['limit_value'];
    }
    return $out;
}

/* ---- Mağaza / abonelik ---- */

/** Mağaza kimliği (deneme defteri anahtarı). */
function sub_store_key(string $marketplace, string $sellerId): string {
    return $marketplace . ':' . trim($sellerId);
}

/** Kullanıcının veri işlemlerinde kullandığı mağaza (ilk entegrasyon). */
function sub_current_integration(PDO $db, int $userId): ?array {
    $st = $db->prepare("SELECT * FROM integrations WHERE user_id = ? ORDER BY id LIMIT 1");
    $st->execute([$userId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function sub_for_integration(PDO $db, int $integrationId): ?array {
    $st = $db->prepare('SELECT * FROM subscriptions WHERE integration_id = ? LIMIT 1');
    $st->execute([$integrationId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/** Kullanıcının tüm mağaza abonelikleri (mağaza bilgisiyle). */
function sub_user_subscriptions(PDO $db, int $userId): array {
    $st = $db->prepare(
        "SELECT s.*, i.seller_id, i.marketplace, i.store_name, p.code AS plan_code, p.name AS plan_name
         FROM subscriptions s
         JOIN integrations i ON i.id = s.integration_id
         JOIN plans p ON p.id = s.plan_id
         WHERE s.user_id = ? ORDER BY s.id"
    );
    $st->execute([$userId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** Mağaza bu hesapta mı? */
function sub_owns_store(PDO $db, int $userId, int $integrationId): bool {
    $st = $db->prepare('SELECT 1 FROM integrations WHERE id = ? AND user_id = ?');
    $st->execute([$integrationId, $userId]);
    return (bool)$st->fetchColumn();
}

/** Mağaza bu üründe deneme hakkı kullanmış mı? */
function sub_trial_used(PDO $db, string $marketplace, string $sellerId): bool {
    $st = $db->prepare('SELECT 1 FROM store_trials WHERE marketplace = ? AND seller_id = ?');
    $st->execute([$marketplace, trim($sellerId)]);
    return (bool)$st->fetchColumn();
}

/**
 * Durum geçişi: matrise uymayan geçiş reddedilir, her geçiş olay defterine yazılır.
 * @return array{ok:bool, error?:string}
 */
function sub_transition(PDO $db, int $subscriptionId, string $to, string $reason = '', array $meta = []): array {
    if (!in_array($to, SUB_STATUSES, true)) {
        return ['ok' => false, 'error' => 'Geçersiz abonelik durumu: ' . $to];
    }
    $st = $db->prepare('SELECT * FROM subscriptions WHERE id = ? LIMIT 1');
    $st->execute([$subscriptionId]);
    $sub = $st->fetch(PDO::FETCH_ASSOC);
    if (!$sub) return ['ok' => false, 'error' => 'Abonelik bulunamadı.'];

    $from = (string)$sub['status'];
    if ($from === $to) return ['ok' => true];
    $allowed = SUB_TRANSITIONS[$from] ?? [];
    if (!in_array($to, $allowed, true)) {
        return ['ok' => false, 'error' => "Geçişe izin yok: {$from} → {$to}"];
    }

    $sets = ['status = ?', 'updated_at = ?'];
    $args = [$to, sub_now()];
    if ($to === 'canceled') { $sets[] = 'canceled_at = ?'; $args[] = sub_now(); }
    if ($to === 'suspended') { $sets[] = 'suspended_at = ?'; $args[] = sub_now(); }
    $args[] = $subscriptionId;
    $db->prepare('UPDATE subscriptions SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($args);

    $db->prepare(
        'INSERT INTO subscription_events (subscription_id, from_status, to_status, reason, meta, created_at)
         VALUES (?, ?, ?, ?, ?, ?)'
    )->execute([$subscriptionId, $from, $to, $reason, json_encode($meta, JSON_UNESCAPED_UNICODE), sub_now()]);

    return ['ok' => true];
}

/** Aboneliği zamana göre günceller (deneme/period bitişi, grace). */
function sub_refresh(PDO $db, array $sub): array {
    $now = time();
    $status = (string)$sub['status'];
    $plan = sub_plan_by_id($db, (int)$sub['plan_id']);
    $graceDays = $plan !== null ? max(0, (int)$plan['grace_days']) : 3;

    if ($status === 'trialing') {
        $ends = sub_ts((string)$sub['trial_ends_at']);
        if ($ends > 0 && $now >= $ends) {
            sub_transition($db, (int)$sub['id'], 'expired', 'deneme süresi doldu');
            return sub_by_id($db, (int)$sub['id']) ?? $sub;
        }
        return $sub;
    }

    if ($status === 'active' || $status === 'canceled') {
        $periodEnd = sub_ts((string)$sub['current_period_end']);
        if ($periodEnd > 0 && $now >= $periodEnd) {
            if ((int)$sub['cancel_at_period_end'] === 1 || $status === 'canceled') {
                sub_transition($db, (int)$sub['id'], 'expired', 'dönem sonu / iptal');
            } elseif ($status === 'active') {
                sub_transition($db, (int)$sub['id'], 'past_due', 'dönem yenilenmedi');
            }
            return sub_by_id($db, (int)$sub['id']) ?? $sub;
        }
        return $sub;
    }

    if ($status === 'past_due') {
        $periodEnd = sub_ts((string)$sub['current_period_end']);
        if ($periodEnd > 0 && $now >= $periodEnd + $graceDays * 86400) {
            sub_transition($db, (int)$sub['id'], 'expired', 'grace süresi doldu');
            return sub_by_id($db, (int)$sub['id']) ?? $sub;
        }
        return $sub;
    }

    return $sub;
}

function sub_by_id(PDO $db, int $id): ?array {
    $st = $db->prepare('SELECT * FROM subscriptions WHERE id = ? LIMIT 1');
    $st->execute([$id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/** Kullanıcının erişim veren abonelik sayısı (mağaza kotası için). */
function sub_active_store_count(PDO $db, int $userId): int {
    $st = $db->prepare("SELECT COUNT(*) FROM subscriptions WHERE user_id = ? AND status IN ('trialing','active','past_due')");
    $st->execute([$userId]);
    return (int)$st->fetchColumn();
}

/**
 * Plan mağaza kotası: max_stores (-1 sınırsız). $exceptIntegration mevcut mağazayı saymaz.
 * @return array{ok:bool, error?:string}
 */
function sub_store_limit_check(PDO $db, int $userId, array $plan, int $exceptIntegration = 0): array {
    $limits = sub_plan_limits($db, (int)$plan['id']);
    $max = array_key_exists('max_stores', $limits) ? (int)$limits['max_stores'] : 0;
    if ($max < 0) return ['ok' => true];

    $st = $db->prepare(
        "SELECT COUNT(*) FROM subscriptions WHERE user_id = ? AND integration_id <> ? AND status IN ('trialing','active','past_due')"
    );
    $st->execute([$userId, $exceptIntegration]);
    $used = (int)$st->fetchColumn();
    if ($used >= $max) {
        return ['ok' => false, 'error' => 'Bu paket en fazla ' . $max . ' mağaza aboneliğine izin verir.'];
    }
    return ['ok' => true];
}

/**
 * Deneme başlatır. Aynı mağaza için daha önce deneme kullanıldıysa REDDEDER.
 * Eşzamanlı çağrılarda UNIQUE(integration_id) + BEGIN IMMEDIATE ile tek kayıt oluşur.
 *
 * @return array{ok:bool, error?:string, subscription_id?:int, trial_ends_at?:string}
 */
function sub_start_trial(PDO $db, int $userId, int $integrationId, string $planCode = 'trial'): array {
    $st = $db->prepare('SELECT * FROM integrations WHERE id = ? AND user_id = ? LIMIT 1');
    $st->execute([$integrationId, $userId]);
    $intg = $st->fetch(PDO::FETCH_ASSOC);
    if (!$intg) return ['ok' => false, 'error' => 'Mağaza bulunamadı.'];

    $plan = sub_plan($db, $planCode);
    if ($plan === null) return ['ok' => false, 'error' => 'Deneme planı tanımlı değil.'];

    $sellerId = trim((string)$intg['seller_id']);
    if ($sellerId === '') return ['ok' => false, 'error' => 'Mağaza kimliği (satıcı ID) tanımlı değil.'];

    $trialDays = max(1, (int)$plan['trial_days']);

    // Hızlı yol: zaten erişim veren bir abonelik varsa kilidi bekleme.
    $pre = sub_for_integration($db, $integrationId);
    if ($pre !== null && in_array((string)$pre['status'], ['trialing', 'active', 'past_due'], true)) {
        return ['ok' => false, 'error' => 'Bu mağaza için zaten aktif bir abonelik var.'];
    }

    $slot = sub_store_limit_check($db, $userId, $plan, $integrationId);
    if (empty($slot['ok'])) return $slot;

    if (!sub_begin($db)) {
        return ['ok' => false, 'error' => 'Sistem yoğun, lütfen birkaç saniye sonra tekrar deneyin.'];
    }
    try {
        // Aynı mağaza başka hesapta deneme kullandıysa engelle.
        $used = $db->prepare('SELECT 1 FROM store_trials WHERE marketplace = ? AND seller_id = ?');
        $used->execute([(string)$intg['marketplace'], $sellerId]);
        if ($used->fetchColumn()) {
            $db->exec('ROLLBACK');
            return ['ok' => false, 'error' => 'Bu mağaza için ücretsiz deneme daha önce kullanılmış. Devam etmek için abonelik satın alın.'];
        }

        $existing = $db->prepare('SELECT * FROM subscriptions WHERE integration_id = ? LIMIT 1');
        $existing->execute([$integrationId]);
        $cur = $existing->fetch(PDO::FETCH_ASSOC);
        if ($cur && in_array((string)$cur['status'], ['trialing', 'active', 'past_due'], true)) {
            $db->exec('ROLLBACK');
            return ['ok' => false, 'error' => 'Bu mağaza için zaten aktif bir abonelik var.'];
        }

        $now = sub_now();
        $trialEnd = gmdate('Y-m-d H:i:s', time() + $trialDays * 86400);

        if ($cur) {
            // Eski (expired/canceled) kaydı yeniden denemeye çevirmek geçiş matrisine tabidir.
            $tr = sub_transition($db, (int)$cur['id'], 'trialing', 'deneme başlatıldı');
            if (empty($tr['ok'])) { $db->exec('ROLLBACK'); return $tr; }
            $db->prepare('UPDATE subscriptions SET plan_id = ?, trial_started_at = ?, trial_ends_at = ?, updated_at = ? WHERE id = ?')
                ->execute([(int)$plan['id'], $now, $trialEnd, $now, (int)$cur['id']]);
            $subId = (int)$cur['id'];
        } else {
            $ins = $db->prepare(
                "INSERT INTO subscriptions (user_id, integration_id, plan_id, status, provider, trial_started_at, trial_ends_at, created_at, updated_at)
                 VALUES (?, ?, ?, 'trialing', 'trial', ?, ?, ?, ?)"
            );
            $ins->execute([$userId, $integrationId, (int)$plan['id'], $now, $trialEnd, $now, $now]);
            $subId = (int)$db->lastInsertId();
            $db->prepare(
                'INSERT INTO subscription_events (subscription_id, from_status, to_status, reason, meta, created_at)
                 VALUES (?, ?, ?, ?, ?, ?)'
            )->execute([$subId, 'none', 'trialing', 'deneme başlatıldı', '{}', $now]);
        }

        // Deneme hakkı mağazaya yazılır (başka hesap kullanamaz).
        $mark = $db->prepare('INSERT INTO store_trials (marketplace, seller_id, user_id, first_trial_at) VALUES (?, ?, ?, ?)');
        $mark->execute([(string)$intg['marketplace'], $sellerId, $userId, $now]);

        $db->exec('COMMIT');
        return ['ok' => true, 'subscription_id' => $subId, 'trial_ends_at' => $trialEnd];
    } catch (Throwable $e) {
        @$db->exec('ROLLBACK');
        return ['ok' => false, 'error' => 'Deneme başlatılamadı: ' . $e->getMessage()];
    }
}

/**
 * Ücretli aboneliği aktive eder (ödeme sağlayıcı webhook'u veya admin çağırır).
 * @return array{ok:bool, error?:string, subscription_id?:int}
 */
function sub_activate(PDO $db, int $userId, int $integrationId, string $planCode,
                      string $provider = 'manual', ?string $providerRef = null, ?int $days = null): array {
    $st = $db->prepare('SELECT * FROM integrations WHERE id = ? AND user_id = ? LIMIT 1');
    $st->execute([$integrationId, $userId]);
    if (!$st->fetch(PDO::FETCH_ASSOC)) return ['ok' => false, 'error' => 'Mağaza bulunamadı.'];

    $plan = sub_plan($db, $planCode);
    if ($plan === null) return ['ok' => false, 'error' => 'Paket bulunamadı.'];
    if ((int)$plan['is_public'] !== 1 && $planCode !== 'legacy') {
        return ['ok' => false, 'error' => 'Bu paket satışa açık değil.'];
    }

    $periodDays = $days !== null ? max(1, $days) : 30;
    $now = sub_now();
    $end = gmdate('Y-m-d H:i:s', time() + $periodDays * 86400);
    $periodCode = $periodDays >= 300 ? 'yearly' : 'monthly';
    $price = $periodCode === 'yearly' ? (float)$plan['price_yearly'] : (float)$plan['price_monthly'];
    $currency = in_array(strtoupper((string)($plan['currency'] ?? 'TRY')), ['TRY', 'USD', 'EUR'], true)
        ? strtoupper((string)$plan['currency']) : 'TRY';
    $contractVersion = defined('COVISCA_CONTRACT_VERSION') ? COVISCA_CONTRACT_VERSION : '2026-12-v1';

    $slot = sub_store_limit_check($db, $userId, $plan, $integrationId);
    if (empty($slot['ok'])) return $slot;

    if (!sub_begin($db)) {
        return ['ok' => false, 'error' => 'Sistem yoğun, lütfen birkaç saniye sonra tekrar deneyin.'];
    }
    try {
        $st = $db->prepare('SELECT * FROM subscriptions WHERE integration_id = ? LIMIT 1');
        $st->execute([$integrationId]);
        $cur = $st->fetch(PDO::FETCH_ASSOC);

        if ($cur) {
            $tr = sub_transition($db, (int)$cur['id'], 'active', 'ödeme onaylandı', ['provider' => $provider]);
            if (empty($tr['ok'])) { $db->exec('ROLLBACK'); return $tr; }
            $db->prepare(
                'UPDATE subscriptions SET plan_id = ?, provider = ?, provider_ref = ?,
                        current_period_start = ?, current_period_end = ?, cancel_at_period_end = 0,
                        billing_period = ?, price_snapshot = ?, currency = ?, contract_version = ?, updated_at = ?
                 WHERE id = ?'
            )->execute([(int)$plan['id'], $provider, $providerRef, $now, $end,
                        $periodCode, $price, $currency, $contractVersion, $now, (int)$cur['id']]);
            $subId = (int)$cur['id'];
        } else {
            $db->prepare(
                "INSERT INTO subscriptions (user_id, integration_id, plan_id, status, provider, provider_ref,
                        current_period_start, current_period_end, billing_period, price_snapshot, currency,
                        contract_version, created_at, updated_at)
                 VALUES (?, ?, ?, 'active', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
            )->execute([$userId, $integrationId, (int)$plan['id'], $provider, $providerRef, $now, $end,
                        $periodCode, $price, $currency, $contractVersion, $now, $now]);
            $subId = (int)$db->lastInsertId();
            $db->prepare(
                'INSERT INTO subscription_events (subscription_id, from_status, to_status, reason, meta, created_at)
                 VALUES (?, ?, ?, ?, ?, ?)'
            )->execute([$subId, 'none', 'active', 'abonelik aktive edildi', json_encode(['provider' => $provider]), $now]);
        }

        $db->exec('COMMIT');
        return ['ok' => true, 'subscription_id' => $subId];
    } catch (Throwable $e) {
        @$db->exec('ROLLBACK');
        return ['ok' => false, 'error' => 'Abonelik aktive edilemedi: ' . $e->getMessage()];
    }
}

/** İptal: dönem sonunda kapanır (veri silinmez). */
function sub_cancel(PDO $db, int $userId, int $subscriptionId): array {
    $st = $db->prepare('SELECT * FROM subscriptions WHERE id = ? AND user_id = ? LIMIT 1');
    $st->execute([$subscriptionId, $userId]);
    $sub = $st->fetch(PDO::FETCH_ASSOC);
    if (!$sub) return ['ok' => false, 'error' => 'Abonelik bulunamadı.'];
    if ((int)$sub['cancel_at_period_end'] === 1) return ['ok' => true];

    // Panelden iptal → iyzico aboneliğini de iptal et (sonraki tahsilat durur); sonuç sağlayıcıdan doğrulanır.
    $cancelMeta = [];
    if ((string)$sub['provider'] === 'iyzico' && (string)($sub['provider_subscription_ref'] ?? '') === '') {
        // Sağlayıcı abonelik referansı yok: iyzico tarafında iptal yapılamaz → açık hata (tekrar denenebilir).
        return ['ok' => false,
                'error' => 'Sağlayıcı abonelik referansı bulunamadı; iyzico tarafında iptal yapılamadı. '
                    . 'Lütfen destek ile iletişime geçin.',
                'provider_cancel' => ['ok' => false, 'error' => 'referans yok']];
    }
    if ((string)$sub['provider'] === 'iyzico' && class_exists('IyzicoPaymentProvider')) {
        try {
            $res = (new IyzicoPaymentProvider())->cancelSubscription((string)$sub['provider_subscription_ref']);
            $cancelMeta = ['provider_cancel' => ['ok' => !empty($res['ok']), 'http' => (int)($res['http'] ?? 0)]];
        } catch (Throwable $e) {
            $cancelMeta = ['provider_cancel' => ['ok' => false, 'error' => $e->getMessage()]];
        }
        if (empty($cancelMeta['provider_cancel']['ok'])) {
            // Sağlayıcı iptali başarısız: kullanıcıya başarı GÖSTERİLMEZ, cancel_at_period_end yazılmaz,
            // müşteri düğmeye tekrar basarak yeniden deneyebilir. Kurucu bildirimi de gider.
            if (function_exists('admin_notify_security')) {
                foreach ($db->query('SELECT id FROM admin_users WHERE is_active = 1 LIMIT 10') as $a) {
                    admin_notify_security($db, (int)$a['id'], 'subscription.provider_cancel_failed',
                        'iyzico iptali başarısız: abonelik #' . $subscriptionId,
                        'Sağlayıcı iptali gerçekleştirilemedi; sonraki tahsilat durmayabilir. İyzico panelinden elle iptal edin.');
                }
            }
            return ['ok' => false, 'error' => 'Sağlayıcı iptali başarısız oldu. Lütfen birkaç dakika sonra tekrar deneyin; '
                . 'sürerse bizimle iletişime geçin (destek).', 'provider_cancel' => $cancelMeta['provider_cancel']];
        }
    }

    $db->prepare('UPDATE subscriptions SET cancel_at_period_end = 1, updated_at = ? WHERE id = ?')
        ->execute([sub_now(), $subscriptionId]);
    $db->prepare(
        'INSERT INTO subscription_events (subscription_id, from_status, to_status, reason, meta, created_at)
         VALUES (?, ?, ?, ?, ?, ?)'
    )->execute([$subscriptionId, (string)$sub['status'], (string)$sub['status'], 'dönem sonunda iptal',
        json_encode($cancelMeta, JSON_UNESCAPED_UNICODE), sub_now()]);
    return ['ok' => true] + $cancelMeta;
}

/**
 * Etkin erişim durumu: mevcut mağazanın aboneliğini zamana göre tazeler.
 * @return array{status:string, plan:?array, sub:?array, integration:?array}
 */
function sub_access(PDO $db, int $userId): array {
    $intg = sub_current_integration($db, $userId);
    if (!$intg) return ['status' => 'none', 'plan' => null, 'sub' => null, 'integration' => null];

    $sub = sub_for_integration($db, (int)$intg['id']);
    if (!$sub) return ['status' => 'none', 'plan' => null, 'sub' => null, 'integration' => $intg];

    $sub = sub_refresh($db, $sub);
    $plan = sub_plan_by_id($db, (int)$sub['plan_id']);
    return ['status' => (string)$sub['status'], 'plan' => $plan, 'sub' => $sub, 'integration' => $intg];
}

/** Durum erişim veriyor mu? (deneme + aktif + grace) */
function sub_status_grants(string $status, ?array $sub = null): bool {
    if ($status === 'trialing' || $status === 'active' || $status === 'past_due') return true;
    if ($status === 'canceled' && $sub !== null) {
        return sub_ts((string)($sub['current_period_end'] ?? '')) > time();
    }
    return false;
}

/**
 * Kullanıcının mevcut mağazası için özellik/limit seti.
 * @return array{status:string, active:bool, features:array<string,bool>, limits:array<string,int>, plan:?array, sub:?array, integration:?array}
 */
function sub_entitlements(PDO $db, int $userId): array {
    $intg = sub_current_integration($db, $userId);
    if ($intg === null) {
        // Henüz mağaza bağlanmamış: temel ekranlar açık kalsın (deneme hakkı harcanmaz).
        return [
            'status' => 'none',
            'active' => true,
            'features' => ['dashboard' => true, 'orders' => true, 'products' => true],
            'limits' => ['report_days' => 7, 'max_products' => 0, 'max_stores' => 1],
            'plan' => null,
            'sub' => null,
            'integration' => null,
        ];
    }
    return sub_entitlements_for_store($db, $userId, (int)$intg['id']);
}

/**
 * Belirli bir mağaza için yetkiler (mağazalar arası erişim ayrımı).
 */
function sub_entitlements_for_store(PDO $db, int $userId, int $integrationId): array {
    $st = $db->prepare('SELECT * FROM integrations WHERE id = ? AND user_id = ? LIMIT 1');
    $st->execute([$integrationId, $userId]);
    $intg = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    if ($intg === null) {
        return ['status' => 'none', 'active' => false, 'features' => [], 'limits' => [], 'plan' => null, 'sub' => null, 'integration' => null];
    }

    $sub = sub_for_integration($db, $integrationId);
    if (!$sub) {
        return ['status' => 'none', 'active' => false, 'features' => [], 'limits' => [], 'plan' => null, 'sub' => null, 'integration' => $intg];
    }

    $sub = sub_refresh($db, $sub);
    $plan = sub_plan_by_id($db, (int)$sub['plan_id']);
    $status = (string)$sub['status'];
    $active = sub_status_grants($status, $sub);
    $features = [];
    $limits = [];
    if ($active && $plan !== null) {
        $features = sub_plan_features($db, (int)$plan['id']);
        $limits = sub_plan_limits($db, (int)$plan['id']);
    }

    return [
        'status' => $status,
        'active' => $active,
        'features' => $features,
        'limits' => $limits,
        'plan' => $plan,
        'sub' => $sub,
        'integration' => $intg,
    ];
}

function sub_can(?array $ent, string $feature): bool {
    if ($ent === null || empty($ent['active'])) return false;
    return !empty($ent['features'][$feature]);
}

/** Limit değeri: -1 = sınırsız, tanımsız = 0. */
function sub_limit(?array $ent, string $key, int $default = 0): int {
    if ($ent === null) return $default;
    return array_key_exists($key, $ent['limits']) ? (int)$ent['limits'][$key] : $default;
}

/** Rapor penceresi (gün). 0 = rapor erişimi yok. */
function sub_report_days(?array $ent): int {
    if ($ent === null || empty($ent['active'])) return 0;
    return max(0, sub_limit($ent, 'report_days', 0));
}

/**
 * Mevcut kullanıcının paketine göre rapor başlangıç sınırı.
 * Deneme 7 gün, Başlangıç 30 gün, Pro 10 yıl. Yetki yoksa null.
 * $userId/$db test edilebilirlik için enjekte edilebilir.
 */
function sub_report_floor(string $tz = 'Europe/Istanbul', ?int $userId = null, ?PDO $db = null): ?DateTimeImmutable {
    $uid = $userId ?? covisca_current_user();
    if ($uid === null) return null;
    $db = $db ?? ($GLOBALS['db'] ?? null);
    if (!$db instanceof PDO) return null;

    $days = sub_report_days(sub_entitlements($db, $uid));
    if ($days <= 0) return null;

    return (new DateTimeImmutable('now', new DateTimeZone($tz)))
        ->modify('-' . max(0, $days - 1) . ' days')
        ->setTime(0, 0);
}

/** Deneme kalan gün (yukarı yuvarlı). */
function sub_days_left(?array $sub): int {    if ($sub === null) return 0;
    $end = sub_ts((string)($sub['trial_ends_at'] ?? ''));
    if ($end <= 0) $end = sub_ts((string)($sub['current_period_end'] ?? ''));
    if ($end <= 0) return 0;
    return max(0, (int)ceil(($end - time()) / 86400));
}

/** Tüm süresi geçmiş abonelikleri tazele (cron). */
function sub_sync_all(PDO $db): array {
    $stats = ['checked' => 0, 'changed' => 0];
    $rows = $db->query("SELECT * FROM subscriptions WHERE status IN ('trialing','active','past_due','canceled')")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $r) {
        $stats['checked']++;
        $before = (string)$r['status'];
        $after = sub_refresh($db, $r);
        if ((string)$after['status'] !== $before) $stats['changed']++;
    }
    return $stats;
}

/** Abonelik olay geçmişi. */
function sub_events(PDO $db, int $subscriptionId, int $limit = 20): array {
    $st = $db->prepare('SELECT * FROM subscription_events WHERE subscription_id = ? ORDER BY id DESC LIMIT ' . max(1, min(100, $limit)));
    $st->execute([$subscriptionId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
