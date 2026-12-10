<?php
declare(strict_types=1);

/*
 * covisca — müşteri deneyimi çekirdeği (Aşama 3).
 *
 * Kapsam:
 *   - Hukuki metinler (sürümlü, taslak bayrağı) + açık rıza kayıtları (consents)
 *   - Pazarlama izni (varsayılan kapalı, ayrı yönetilir)
 *   - Veri dışa aktarma + hesap silme talebi (KVKK: abonelik durumu, otomatik ödeme iptali,
 *     yasal saklama, yedekleme sınırları belgelenir)
 *   - Müşteri destek talepleri (oluşturma + admin bildirimi)
 *   - Public yardım merkezi / duyurular
 *   - Onboarding ilerleme durumu (yalnız gerçek veriden türetilir; sahte metrik yok)
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/env.php';
require_once __DIR__ . '/subscription.php';

const COVISCA_LEGAL_KINDS = ['privacy', 'kvkk', 'terms', 'subscription', 'refund', 'cookie', 'distance_sales', 'digital_delivery'];

/** Hesap silme talebi sonrası veri tasfiyesi gecikmesi (gün). Yedek rotasyonuna da sinyal. */
const COVISCA_DELETE_GRACE_DAYS = 14;

/** Yayın modları: PRE_LAUNCH (inceleme/kontrollü) → BETA (davetli) → PRODUCTION (açık + gerçek ödeme). */
const COVISCA_LAUNCH_MODES = ['PRE_LAUNCH', 'BETA', 'PRODUCTION'];

/** iyzico üye iş yeri başvurusunda İletişim sayfasında zorunlu şirket alanları. */
const COVISCA_COMPANY_KEYS = [
    'company_title' => 'Ticari unvan',
    'company_address' => 'Merkez adresi',
    'company_tax_office' => 'Vergi dairesi',
    'company_tax_no' => 'Vergi numarası',
    'company_registry_no' => 'MERSİS / ticari sicil no',
    'company_phone' => 'Telefon',
    'company_kep' => 'KEP adresi (varsa)',
];


/* ---- Sistem ayarları (admin.php'den bağımsız yerel yardımcılar) ---- */

function exp_setting(PDO $db, string $key, string $default = ''): string {
    try {
        $st = $db->prepare('SELECT value FROM system_settings WHERE key = ?');
        $st->execute([$key]);
        $v = $st->fetchColumn();
        return $v === false ? $default : (string)$v;
    } catch (Throwable $e) {
        return $default;
    }
}

function exp_setting_set(PDO $db, string $key, string $value): void {
    try {
        $db->prepare("INSERT OR REPLACE INTO system_settings (key, value, updated_at) VALUES (?, ?, ?)")
            ->execute([$key, $value, gmdate('Y-m-d H:i:s')]);
    } catch (Throwable $e) { /* ayar yazılamazsa akış bozulmaz */ }
}


/* ---- Yayın modu ---- */

function launch_mode(PDO $db): string {
    $m = (string)exp_setting($db, 'launch_mode', 'PRE_LAUNCH');
    return in_array($m, COVISCA_LAUNCH_MODES, true) ? $m : 'PRE_LAUNCH';
}

function launch_mode_set(PDO $db, string $mode): array {
    if (!in_array($mode, COVISCA_LAUNCH_MODES, true)) return ['ok' => false, 'error' => 'Geçersiz yayın modu.'];
    exp_setting_set($db, 'launch_mode', $mode);
    return ['ok' => true];
}

/** Kayıt kabulü: PRODUCTION açık; PRE_LAUNCH/BETA yalnız beta davetlisi/beta üyesi e-postalar. */
function registration_open(PDO $db, string $email): array {
    $mode = launch_mode($db);
    if ($mode === 'PRODUCTION') return ['ok' => true, 'mode' => $mode];
    $email = mb_strtolower(trim($email));
    if ($email === '') return ['ok' => false, 'mode' => $mode, 'error' => 'E-posta gerekli.'];
    $st = $db->prepare('SELECT 1 FROM beta_invites WHERE email = ?');
    $st->execute([$email]);
    if ($st->fetchColumn()) return ['ok' => true, 'mode' => $mode];
    $st = $db->prepare('SELECT id FROM users WHERE email = ?');
    $st->execute([$email]);
    $uid = $st->fetchColumn();
    if ($uid && function_exists('beta_member_is') && beta_member_is($db, (int)$uid)) return ['ok' => true, 'mode' => $mode];
    return ['ok' => false, 'mode' => $mode, 'error' => 'Kayıt şu anda davet/beta ile sınırlı (' . $mode . ').'];
}

/* ---- Beta davetleri ---- */

function beta_invite_add(PDO $db, string $email, string $by = ''): array {
    $email = mb_strtolower(trim($email));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) return ['ok' => false, 'error' => 'Geçersiz e-posta.'];
    $db->prepare('INSERT OR IGNORE INTO beta_invites (email, invited_by, created_at) VALUES (?, ?, ?)')
        ->execute([$email, $by, gmdate('Y-m-d H:i:s')]);
    return ['ok' => true];
}

function beta_invite_remove(PDO $db, string $email): void {
    $db->prepare('DELETE FROM beta_invites WHERE email = ?')->execute([mb_strtolower(trim($email))]);
}

function beta_invites_list(PDO $db, int $limit = 100): array {
    return $db->query('SELECT * FROM beta_invites ORDER BY id DESC LIMIT ' . max(1, $limit))->fetchAll(PDO::FETCH_ASSOC);
}

/* ---- Ödeme kapıları (backend; URL/API bypass olamaz) ---- */

/**
 * Gerçek (iyzico) ödeme yalnız PRODUCTION modda + sağlayıcı yapılandırılmışsa açılır.
 * Mock sağlayıcı yalnız PAYMENT_MOCK_ENABLED=1 ile çalışır (geliştirme/test; üretimde kapalı).
 */
/**
 * Gerçek (iyzico) ödeme kapısı:
 *   - SAHNE SANDBOX (sandbox-api.iyzipay.com / localhost gibi canlı olmayan adres): prova çalışabilir,
 *     `iyzico_sandbox_verified` bayrağı beklemez.
 *   - CANLİ adres (api.iyzipay.com): yalnız PRODUCTION + yapılandırılmış + sandbox doğrulaması
 *     (form tutarı eşleşmesi + iptal→tahsilat durdurma) yapılmışsa açılır.
 */
function iyzico_base_is_live(): bool {
    $base = strtolower((string)covisca_env('IYZICO_BASE_URL', 'https://sandbox-api.iyzipay.com'));
    if ($base === '') return false;
    if (str_contains($base, '127.0.0.1') || str_contains($base, 'localhost')) return false;
    return str_contains($base, 'api.iyzipay.com') && !str_contains($base, 'sandbox-api.iyzipay.com');
}

function real_payment_enabled(PDO $db): bool {
    $provider = function_exists('payment_provider') ? payment_provider()->code() : 'mock';
    if ($provider === 'mock') return false;
    if (!function_exists('payment_ready') || !payment_ready()) return false;
    if (!iyzico_base_is_live()) return true; // sandbox/izole prova — bayrak beklenmez
    // CANLİ adres: üç şart birden.
    return launch_mode($db) === 'PRODUCTION'
        && exp_setting($db, 'iyzico_sandbox_verified') === '1';
}

function auto_renewal_enabled(PDO $db): bool {
    if (launch_mode($db) !== 'PRODUCTION') return false;
    // "Panelden iptal → iyzico'daki sonraki tahsilat durur" provası sandbox'ta doğrulanmadan AÇILMAZ.
    if (exp_setting($db, 'iyzico_sandbox_verified') !== '1') return false;
    return exp_setting($db, 'auto_renewal') === '1';
}

/* ---- Şirket bilgileri (iyzico İletişim gereksinimi) ---- */

function company_info(PDO $db): array {
    $out = [];
    foreach (array_keys(COVISCA_COMPANY_KEYS) as $k) {
        $out[$k] = (string)exp_setting($db, $k);
    }
    return $out;
}

function company_missing(PDO $db): array {
    $missing = [];
    foreach (COVISCA_COMPANY_KEYS as $k => $label) {
        if (trim((string)exp_setting($db, $k)) === '') $missing[$k] = $label;
    }
    return $missing;
}

function company_info_set(PDO $db, array $in): void {
    foreach (array_keys(COVISCA_COMPANY_KEYS) as $k) {
        if (array_key_exists($k, $in)) exp_setting_set($db, $k, trim((string)$in[$k]));
    }
}


/* ---- Hukuki metinler ---- */

function legal_current(PDO $db, string $kind): ?array {
    $st = $db->prepare('SELECT * FROM legal_versions WHERE kind = ? AND is_current = 1 ORDER BY id DESC LIMIT 1');
    $st->execute([$kind]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function legal_is_draft(array $row): bool {
    return (int)($row['reviewed'] ?? 1) === 0;
}

/* ---- Açık rıza kayıtları ---- */

function consents_record(PDO $db, int $userId, string $kind, string $source = 'register', string $ip = ''): void {
    $legal = legal_current($db, $kind);
    if ($legal === null) return;
    $db->prepare('INSERT OR IGNORE INTO consents (user_id, kind, version, source, ip, created_at)
                  VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([$userId, $kind, (string)$legal['version'], $source, $ip, gmdate('Y-m-d H:i:s')]);
}

/** Kayıt sırasında zorunlu metinlerin sürümünü kaydeder (pazarlama hariç). */
function consents_accept_required(PDO $db, int $userId, string $source = 'register', string $ip = ''): void {
    foreach (COVISCA_LEGAL_KINDS as $kind) {
        if ($kind !== 'refund') consents_record($db, $userId, $kind, $source, $ip);
    }
}

function consents_of(PDO $db, int $userId): array {
    $st = $db->prepare('SELECT * FROM consents WHERE user_id = ? ORDER BY kind, id');
    $st->execute([$userId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/* ---- Pazarlama izni (varsayılan: kapalı) ---- */

function marketing_consent(PDO $db, int $userId): bool {
    $st = $db->prepare('SELECT marketing_consent FROM users WHERE id = ?');
    $st->execute([$userId]);
    return (string)$st->fetchColumn() === '1';
}

function marketing_consent_set(PDO $db, int $userId, bool $granted): void {
    $db->prepare('UPDATE users SET marketing_consent = ? WHERE id = ?')
        ->execute([$granted ? 1 : 0, $userId]);
}

/* ---- Veri dışa aktarma ---- */

/**
 * Kullanıcının KENDİ verisini dışa aktarır (KVKK m.11). Başka kullanıcıya ait satır dönmez.
 * Hassas alanlar (parola hash'i, API anahtar şifreleri) dışarıda bırakılır; sadece durum bilgisi verilir.
 */
function account_data_export(PDO $db, int $userId): array {
    $q = static function (string $sql, array $p = []) use ($db): array {
        $st = $db->prepare($sql);
        $st->execute($p);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    };
    $user = $q('SELECT id, email, name, marketing_consent, created_at, last_login_at FROM users WHERE id = ?', [$userId])[0] ?? null;
    $orders = $q('SELECT id, marketplace, order_number, package_id, status, sale, cost, commission, cargo, profit, order_date
                  FROM orders WHERE user_id = ? ORDER BY id DESC LIMIT 2000', [$userId]);
    return [
        'exported_at' => gmdate('Y-m-d H:i:s') . ' UTC',
        'account' => $user,
        'billing_profile' => $q('SELECT name, surname, gsm, identity_number, address, city, country, updated_at
                                 FROM payment_profiles WHERE user_id = ?', [$userId]),
        'stores' => array_map(static function (array $r): array {
            unset($r['api_key_enc'], $r['api_secret_enc']);
            return $r;
        }, $q('SELECT * FROM integrations WHERE user_id = ?', [$userId])),
        'products' => $q('SELECT * FROM products WHERE user_id = ?', [$userId]),
        'orders' => ['summary' => (int)($db->query('SELECT COUNT(*) FROM orders WHERE user_id = ' . (int)$userId)->fetchColumn() ?: 0), 'rows' => $orders],
        'subscriptions' => $q('SELECT * FROM subscriptions WHERE user_id = ?', [$userId]),
        'subscription_events' => $q('SELECT se.* FROM subscription_events se
                                     JOIN subscriptions s ON s.id = se.subscription_id WHERE s.user_id = ?', [$userId]),
        'payments' => $q('SELECT id, provider, provider_payment_id, kind, amount, currency, status, paid_at, period_start, period_end
                          FROM payments WHERE user_id = ?', [$userId]),
        'invoices' => $q('SELECT iv.* FROM invoices iv JOIN payments p ON p.id = iv.payment_id WHERE p.user_id = ?', [$userId]),
        'refunds' => $q('SELECT r.* FROM refunds r JOIN payments p ON p.id = r.payment_id WHERE p.user_id = ?', [$userId]),
        'support_tickets' => $q('SELECT * FROM support_tickets WHERE user_id = ?', [$userId]),
        'support_messages' => $q('SELECT m.* FROM support_messages m
                                  JOIN support_tickets t ON t.id = m.ticket_id WHERE t.user_id = ?', [$userId]),
        'consents' => consents_of($db, $userId),
        'deletion_requests' => $q('SELECT id, requested_by, reason, scheduled_at, purged_at, created_at
                                   FROM account_deletions WHERE user_id = ?', [$userId]),
    ];
}

/* ---- Hesap silme talebi ---- */

function account_deletion_request(PDO $db, int $userId, string $reason = '', string $requestedBy = 'user'): array {
    $st = $db->prepare('SELECT * FROM account_deletions WHERE user_id = ? AND purged_at IS NULL LIMIT 1');
    $st->execute([$userId]);
    if ($st->fetch(PDO::FETCH_ASSOC)) return ['ok' => false, 'error' => 'Zaten açık bir silme talebiniz var.'];

    // Aktif abonelikler: otomatik ödeme (yenileme) iptal edilir; dönem sonuna kadar erişim korunur.
    $db->prepare("UPDATE subscriptions SET cancel_at_period_end = 1, updated_at = ?
                  WHERE user_id = ? AND status IN ('active','trialing') AND cancel_at_period_end = 0")
        ->execute([gmdate('Y-m-d H:i:s'), $userId]);

    $scheduled = gmdate('Y-m-d H:i:s', time() + COVISCA_DELETE_GRACE_DAYS * 86400);
    $db->prepare('INSERT INTO account_deletions (user_id, requested_by, reason, scheduled_at, created_at)
                  VALUES (?, ?, ?, ?, ?)')
        ->execute([$userId, $requestedBy, mb_substr(trim($reason), 0, 300), $scheduled, gmdate('Y-m-d H:i:s')]);
    $id = (int)$db->lastInsertId();
    return ['ok' => true, 'id' => $id, 'scheduled_at' => $scheduled];
}

function account_deletion_cancel(PDO $db, int $userId): array {
    $st = $db->prepare('SELECT id FROM account_deletions WHERE user_id = ? AND purged_at IS NULL LIMIT 1');
    $st->execute([$userId]);
    $id = $st->fetchColumn();
    if ($id === false) return ['ok' => false, 'error' => 'Açık silme talebiniz yok.'];
    $db->prepare('DELETE FROM account_deletions WHERE id = ?')->execute([(int)$id]);
    // Talep iptal edildiyse otomatik yenileme bayrağını eski haline getir (aktif aboneliklerde).
    $db->prepare("UPDATE subscriptions SET cancel_at_period_end = 0, updated_at = ?
                  WHERE user_id = ? AND status = 'active'")->execute([gmdate('Y-m-d H:i:s'), $userId]);
    return ['ok' => true];
}

function account_deletion_status(PDO $db, int $userId): ?array {
    $st = $db->prepare('SELECT * FROM account_deletions WHERE user_id = ? AND purged_at IS NULL ORDER BY id DESC LIMIT 1');
    $st->execute([$userId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/**
 * Vadesi gelen silme taleplerini işler (cron çağırır).
 * Uygulama: PII anonimleştirme + API anahtarlarının imhası + oturum iptali.
 * Finans kayıtları (sipariş/ödeme/fatura) yasal saklama için ANONİM şekilde korunur.
 * Yedeklerdeki eski kopyalar yedek rotasyonuna kadar kalabilir (kayıt dışı kopya; belgelendi).
 */
function account_deletions_process(PDO $db, int $limit = 20): array {
    $rows = $db->query("SELECT * FROM account_deletions WHERE purged_at IS NULL AND scheduled_at <= "
        . $db->quote(gmdate('Y-m-d H:i:s')) . " ORDER BY id LIMIT " . max(1, $limit))->fetchAll(PDO::FETCH_ASSOC);
    $purged = 0;
    foreach ($rows as $req) {
        $uid = (int)$req['user_id'];
        try {
            $db->beginTransaction();
            // Kimlik anonimleştirilir; satır kalır ki FK zinciri ve finans kayıtları bozulmasın.
            // session_epoch artırılır → tüm oturumlar anında geçersiz olur.
            $db->prepare("UPDATE users SET email = 'deleted-' || id || '@anonymized.invalid', name = NULL,
                          password_hash = ?, marketing_consent = 0, session_epoch = session_epoch + 1 WHERE id = ?")
                ->execute(['!' . bin2hex(random_bytes(32)), $uid]);
            $db->prepare("UPDATE integrations SET api_key_enc = '', api_secret_enc = '', status = 'deleted' WHERE user_id = ?")
                ->execute([$uid]);
            $db->prepare('UPDATE payment_profiles SET name = NULL, surname = NULL, gsm = NULL, identity_number = NULL,
                          address = NULL WHERE user_id = ?')->execute([$uid]);
            $db->prepare('UPDATE account_deletions SET purged_at = ? WHERE id = ?')
                ->execute([gmdate('Y-m-d H:i:s'), (int)$req['id']]);
            $db->commit();
            $purged++;
        } catch (Throwable $e) {
            @$db->exec('ROLLBACK'); // kısmi anonimleştirme yok: vadesi gelmiş talep sonraki turda tekrar denenir
        }
    }
    return ['purged' => $purged];
}

/* ---- Müşteri destek talepleri ---- */

function support_ticket_create(PDO $db, int $userId, string $subject, string $body, string $priority = 'normal'): array {
    $subject = trim($subject);
    $body = trim($body);
    if ($subject === '' || $body === '') return ['ok' => false, 'error' => 'Konu ve mesaj zorunludur.'];
    if (mb_strlen($subject) > 120) return ['ok' => false, 'error' => 'Konu en fazla 120 karakter olabilir.'];
    if (mb_strlen($body) > 5000) return ['ok' => false, 'error' => 'Mesaj en fazla 5000 karakter olabilir.'];
    if (!in_array($priority, ['low', 'normal', 'high', 'urgent'], true)) $priority = 'normal';
    $now = gmdate('Y-m-d H:i:s');
    $db->prepare('INSERT INTO support_tickets (user_id, subject, status, priority, created_at, updated_at)
                  VALUES (?, ?, "open", ?, ?, ?)')
        ->execute([$userId, $subject, $priority, $now, $now]);
    $tid = (int)$db->lastInsertId();
    $db->prepare('INSERT INTO support_messages (ticket_id, author_type, author_id, body, created_at) VALUES (?, "user", ?, ?, ?)')
        ->execute([$tid, $userId, $body, $now]);
    support_notify_admins($db, $tid, $subject, $body);
    return ['ok' => true, 'id' => $tid];
}

function support_ticket_reply_user(PDO $db, int $ticketId, int $userId, string $body): array {
    $st = $db->prepare('SELECT * FROM support_tickets WHERE id = ? AND user_id = ? LIMIT 1');
    $st->execute([$ticketId, $userId]);
    $t = $st->fetch(PDO::FETCH_ASSOC);
    if (!$t) return ['ok' => false, 'error' => 'Talep bulunamadı.'];
    if ((string)$t['status'] === 'closed') return ['ok' => false, 'error' => 'Kapalı talebe yanıt yazılamaz.'];
    $body = trim($body);
    if ($body === '' || mb_strlen($body) > 5000) return ['ok' => false, 'error' => 'Geçersiz mesaj.'];
    $now = gmdate('Y-m-d H:i:s');
    $db->prepare('INSERT INTO support_messages (ticket_id, author_type, author_id, body, created_at) VALUES (?, "user", ?, ?, ?)')
        ->execute([$ticketId, $userId, $body, $now]);
    $db->prepare("UPDATE support_tickets SET status = 'open', updated_at = ? WHERE id = ?")
        ->execute([$now, $ticketId]);
    support_notify_admins($db, $ticketId, (string)$t['subject'], $body);
    return ['ok' => true];
}

function support_tickets_for_user(PDO $db, int $userId): array {
    $st = $db->prepare("SELECT t.*, (SELECT MAX(m.created_at) FROM support_messages m WHERE m.ticket_id = t.id) last_at
                        FROM support_tickets t WHERE t.user_id = ? ORDER BY t.id DESC LIMIT 50");
    $st->execute([$userId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

function support_messages_for(PDO $db, int $ticketId): array {
    $st = $db->prepare('SELECT * FROM support_messages WHERE ticket_id = ? ORDER BY id');
    $st->execute([$ticketId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** Yeni talep/yanıt → tüm aktif yöneticilere admin bildirimi (e-posta bombardıman dedupe'si admin tarafında). */
function support_notify_admins(PDO $db, int $ticketId, string $subject, string $body): void {
    try {
        $admins = $db->query('SELECT id FROM admin_users WHERE is_active = 1 ORDER BY id LIMIT 10')->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return;
    }
    $preview = mb_substr(trim($body), 0, 200);
    foreach ($admins as $a) {
        if (function_exists('admin_notify_security')) {
            admin_notify_security($db, (int)$a['id'], 'support.new_ticket',
                'Yeni destek talebi #' . $ticketId . ': ' . $subject, $preview);
        }
    }
}

/* ---- Public yardım merkezi / duyurular ---- */

function help_articles_public(PDO $db): array {
    try {
        return $db->query('SELECT slug, title, category, sort_order FROM help_articles
                           WHERE is_published = 1 ORDER BY sort_order, title')->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return [];
    }
}

function help_article_public(PDO $db, string $slug): ?array {
    $st = $db->prepare('SELECT * FROM help_articles WHERE slug = ? AND is_published = 1 LIMIT 1');
    $st->execute([$slug]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/** Kullanıcının abonelik durumuna göre yayınlanmış duyurular. */
function announcements_for(PDO $db, int $userId): array {
    $ent = sub_entitlements($db, $userId);
    $status = (string)($ent['status'] ?? 'none');
    $audience = in_array($status, ['trialing'], true) ? 'trial' : ($status === 'active' || $status === 'past_due' ? 'paid' : 'none');
    $st = $db->prepare('SELECT * FROM announcements WHERE is_published = 1
                        AND (audience = "all" OR (? <> "none" AND audience = ?))
                        ORDER BY id DESC LIMIT 10');
    $st->execute([$audience, $audience]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/* ---- Onboarding (yalnız gerçek veri) ---- */

function onboarding_advice(string $error): string {
    $e = mb_strtolower($error);
    if ($e === '') return '';
    if (str_contains($e, '401') || str_contains($e, '403') || str_contains($e, 'yetki') || str_contains($e, 'unauthorized')) {
        return 'API anahtarınız yetkisiz görünüyor. Trendyol Satıcı Paneli → Ayarlar → API bölümünden anahtarların güncel olduğunu ve hesabınızın aktif satıcı olduğunu kontrol edin.';
    }
    if (str_contains($e, '429') || str_contains($e, 'hız') || str_contains($e, 'rate')) {
        return 'Trendyol hız sınırına takıldık. Sistem otomatik bekleyip tekrar dener; birkaç dakika sonra tekrar denemek de güvenlidir.';
    }
    if (str_contains($e, '404') || str_contains($e, 'satıcı')) {
        return 'Satıcı kimliği (seller id) bulunamadı. Mağaza bilgilerinizi Trendyol panelinizdeki Satıcı ID ile karşılaştırın.';
    }
    if (str_contains($e, 'timeout') || str_contains($e, 'cURL') || str_contains($e, 'network') || str_contains($e, 'bağlantı')) {
        return 'Ağ bağlantısı kurulamadı. Birkaç dakika sonra tekrar deneyin; sorun sürerse destek talebi oluşturun.';
    }
    return 'Senkronizasyon başarısız oldu. Hata: ' . mb_substr($error, 0, 160) . ' — Sorun sürerse destek talebi oluşturun.';
}

/**
 * Kurulum ilerlemesi — tüm adımlar gerçek DB durumundan türetilir; tahmin/sahte değer üretmez.
 * Adımlar: e-posta doğrulama, mağaza bağlantısı, ilk senkronizasyon, maliyet tanımı, ilk kâr raporu.
 */
function onboarding_state(PDO $db, int $userId, int $integrationId = 0): array {
    $verified = function_exists('user_is_verified') ? user_is_verified($db, $userId) : false;

    $store = null;
    if ($integrationId > 0) {
        $st = $db->prepare('SELECT * FROM integrations WHERE id = ? AND user_id = ? LIMIT 1');
        $st->execute([$integrationId, $userId]);
    } else {
        $st = $db->prepare('SELECT * FROM integrations WHERE user_id = ? ORDER BY id LIMIT 1');
        $st->execute([$userId]);
    }
    $store = $st->fetch(PDO::FETCH_ASSOC) ?: null;

    $orderCount = 0;
    $lastOrder = '';
    if ($store !== null) {
        $st = $db->prepare('SELECT COUNT(*), MAX(order_date) FROM orders WHERE user_id = ?');
        $st->execute([$userId]);
        [$orderCount, $lastOrder] = $st->fetch(PDO::FETCH_NUM);
        $orderCount = (int)$orderCount;
    }
    $costCount = 0;
    if ($store !== null) {
        $st = $db->prepare('SELECT COUNT(*) FROM products WHERE user_id = ? AND cost > 0');
        $st->execute([$userId]);
        $costCount = (int)$st->fetchColumn();
    }

    $trial = null;
    if ($store !== null) {
        $st = $db->prepare('SELECT trial_started_at, trial_ends_at, status, cancel_at_period_end FROM subscriptions WHERE integration_id = ? LIMIT 1');
        $st->execute([(int)$store['id']]);
        $trial = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    $steps = [
        ['key' => 'email', 'label' => 'E-posta doğrulama', 'done' => $verified,
         'detail' => $verified ? 'Doğrulandı.' : 'Doğrulama kodunu girin (/dogrula).', 'href' => '/dogrula'],
        ['key' => 'store', 'label' => 'Trendyol API bağlantısı', 'done' => $store !== null && (string)$store['status'] === 'ok',
         'detail' => $store === null ? 'Mağaza bağlamadınız.' : ((string)$store['status'] === 'ok' ? 'Bağlı: ' . (string)$store['store_name'] : 'Bağlantı bekliyor: ' . (string)$store['last_error']),
         'href' => '/panel/entegrasyon'],
        ['key' => 'sync', 'label' => 'İlk senkronizasyon', 'done' => $orderCount > 0 || ($store !== null && (string)$store['last_sync_at'] !== ''),
         'detail' => $orderCount > 0
             ? $orderCount . ' sipariş çekildi' . ($lastOrder ? ' (son: ' . $lastOrder . ')' : '')
             : ($store !== null && (string)$store['last_error'] !== '' ? onboarding_advice((string)$store['last_error']) : 'Henüz senkronizasyon yok.'),
         'href' => '/panel/entegrasyon'],
        ['key' => 'costs', 'label' => 'Ürün maliyeti tanımlama', 'done' => $costCount > 0,
         'detail' => $costCount > 0 ? $costCount . ' ürünün maliyeti tanımlı.' : 'Maliyeti tanımlı ürün yok; kâr hesabı için gerekli.',
         'href' => '/panel/urunler'],
        ['key' => 'report', 'label' => 'İlk kâr raporu', 'done' => $orderCount > 0 && $costCount > 0,
         'detail' => $orderCount > 0 && $costCount > 0
             ? 'Hazır — Sipariş Kârlılık Analizi.'
             : 'Sipariş + maliyet verisi birleşince kâr raporu anlamlı olur.',
         'href' => '/panel/rapor/siparis-karlilik'],
    ];
    $done = count(array_filter($steps, static fn(array $s): bool => (bool)$s['done']));
    return [
        'steps' => $steps,
        'progress' => (int)round($done / max(1, count($steps)) * 100),
        'store' => $store,
        'last_error' => (string)($store['last_error'] ?? ''),
        'advice' => onboarding_advice((string)($store['last_error'] ?? '')),
        'last_sync_at' => (string)($store['last_sync_at'] ?? ''),
        'trial' => $trial,
    ];
}
