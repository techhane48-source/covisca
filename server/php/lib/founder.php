<?php
declare(strict_types=1);

/*
 * covisca — kurucu yönetim araçları (Aşama 5).
 *
 *   - Feature flags: sistem bazlı (feature_flags), müşteri bazlı (customer_flags),
 *     beta üyelik (beta_members). Plan bazlı kontrol zaten plan_features ile var.
 *   - Geri bildirim merkezi (feedback_items).
 *   - Kurucu metrikleri: yalnızca gerçek tablolardan ölçülebilir değerler; sahte veri yok.
 *   - Duyuru e-postası: yalnızca pazarlama izni VEREN kullanıcılara.
 *   - Manuel demo aboneliği: deneme ömrü kilidini KURUCU yetkisiyle aşar (audited).
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/experience.php';
require_once __DIR__ . '/env.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/verify.php';

const COVISCA_FOUNDERT_FLAGS_PREFIX = 'feature.';

function founder_migrate(PDO $db): void {
    $db->exec("CREATE TABLE IF NOT EXISTS feature_flags (
        key TEXT PRIMARY KEY,
        enabled INTEGER NOT NULL DEFAULT 1,
        audience TEXT NOT NULL DEFAULT '',
        note TEXT NOT NULL DEFAULT '',
        updated_at TEXT NOT NULL DEFAULT (datetime('now'))
    )");
    $db->exec("CREATE TABLE IF NOT EXISTS customer_flags (
        user_id INTEGER NOT NULL,
        feature_key TEXT NOT NULL,
        mode TEXT NOT NULL DEFAULT 'deny',
        created_at TEXT NOT NULL DEFAULT (datetime('now')),
        PRIMARY KEY (user_id, feature_key),
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    )");
    $db->exec("CREATE TABLE IF NOT EXISTS beta_members (
        user_id INTEGER PRIMARY KEY,
        group_key TEXT NOT NULL DEFAULT 'beta',
        created_at TEXT NOT NULL DEFAULT (datetime('now')),
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    )");
    $db->exec("CREATE TABLE IF NOT EXISTS feedback_items (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL,
        message TEXT NOT NULL,
        source TEXT NOT NULL DEFAULT 'panel',
        handled_at TEXT,
        handled_by INTEGER,
        created_at TEXT NOT NULL DEFAULT (datetime('now')),
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    )");
    foreach ([['announcements', 'emailed_at', 'TEXT']] as [$t, $c, $d]) {
        $exists = false;
        foreach ($db->query("PRAGMA table_info({$t})") as $ci) {
            if ((string)$ci['name'] === $c) { $exists = true; break; }
        }
        if (!$exists) $db->exec("ALTER TABLE {$t} ADD COLUMN {$c} {$d}");
    }
}

/* ---- Feature flags ---- */

function feature_flag_set(PDO $db, string $key, bool $enabled, string $audience = '', string $note = ''): void {
    $key = strtolower(trim($key));
    if ($key === '' || !preg_match('/^[a-z0-9._-]+$/', $key)) {
        throw new InvalidArgumentException('Geçersiz flag anahtarı: ' . $key);
    }
    $audience = in_array($audience, ['', 'beta'], true) ? $audience : '';
    $db->prepare('INSERT INTO feature_flags (key, enabled, audience, note, updated_at) VALUES (?, ?, ?, ?, ?)
                  ON CONFLICT(key) DO UPDATE SET enabled = excluded.enabled, audience = excluded.audience,
                    note = excluded.note, updated_at = excluded.updated_at')
        ->execute([$key, $enabled ? 1 : 0, $audience, mb_substr($note, 0, 200), gmdate('Y-m-d H:i:s')]);
}

function feature_flag_delete(PDO $db, string $key): void {
    $db->prepare('DELETE FROM feature_flags WHERE key = ?')->execute([$key]);
}

function feature_flags_list(PDO $db): array {
    return $db->query('SELECT * FROM feature_flags ORDER BY key')->fetchAll(PDO::FETCH_ASSOC);
}

function beta_member_set(PDO $db, int $userId, bool $member): void {
    if ($member) {
        $db->prepare('INSERT OR IGNORE INTO beta_members (user_id, created_at) VALUES (?, ?)')
            ->execute([$userId, gmdate('Y-m-d H:i:s')]);
    } else {
        $db->prepare('DELETE FROM beta_members WHERE user_id = ?')->execute([$userId]);
    }
}

function beta_member_is(PDO $db, int $userId): bool {
    $st = $db->prepare('SELECT 1 FROM beta_members WHERE user_id = ?');
    $st->execute([$userId]);
    return (bool)$st->fetchColumn();
}

/**
 * Etkinlik çözümü: müşteri bayrağı > plan_features > sistem bayrağı (beta kitlesi) > varsayılan açık.
 */
function feature_enabled(PDO $db, string $key, ?int $userId = null, ?array $plan = null): bool {
    $key = strtolower(trim($key));
    if ($userId !== null) {
        $st = $db->prepare('SELECT mode FROM customer_flags WHERE user_id = ? AND feature_key = ?');
        $st->execute([$userId, $key]);
        $mode = $st->fetchColumn();
        if ($mode !== false) return (string)$mode === 'allow';
    }
    if ($plan !== null && (int)($plan['id'] ?? 0) > 0) {
        $st = $db->prepare('SELECT enabled FROM plan_features WHERE plan_id = ? AND feature_key = ?');
        $st->execute([(int)$plan['id'], $key]);
        $v = $st->fetchColumn();
        if ($v !== false) return (string)$v === '1';
    }
    $st = $db->prepare('SELECT enabled, audience FROM feature_flags WHERE key = ?');
    $st->execute([$key]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if ($row !== false) {
        if ((string)$row['audience'] === 'beta') {
            return (int)$row['enabled'] === 1 && $userId !== null && beta_member_is($db, $userId);
        }
        return (int)$row['enabled'] === 1;
    }
    return true;
}

function customer_flag_set(PDO $db, int $userId, string $key, string $mode): bool {
    if (!in_array($mode, ['allow', 'deny'], true)) return false;
    $db->prepare('INSERT INTO customer_flags (user_id, feature_key, mode, created_at) VALUES (?, ?, ?, ?)
                  ON CONFLICT(user_id, feature_key) DO UPDATE SET mode = excluded.mode')
        ->execute([$userId, strtolower(trim($key)), $mode, gmdate('Y-m-d H:i:s')]);
    return true;
}

/* ---- Geri bildirim merkezi ---- */

function feedback_add(PDO $db, int $userId, string $message, string $source = 'panel'): array {
    $message = trim($message);
    if ($message === '' || mb_strlen($message) > 2000) return ['ok' => false, 'error' => 'Geçersiz geri bildirim.'];
    $db->prepare('INSERT INTO feedback_items (user_id, message, source, created_at) VALUES (?, ?, ?, ?)')
        ->execute([$userId, $message, in_array($source, ['panel', 'email', 'admin'], true) ? $source : 'panel', gmdate('Y-m-d H:i:s')]);
    $id = (int)$db->lastInsertId();
    // Kurucuya hafif bildirim (dedupe'li).
    foreach ($db->query('SELECT id FROM admin_users WHERE is_active = 1 LIMIT 10') as $a) {
        if (function_exists('admin_notify_security')) {
            admin_notify_security($db, (int)$a['id'], 'feedback.new', 'Yeni geri bildirim #' . $id,
                mb_substr($message, 0, 180));
        }
    }
    return ['ok' => true, 'id' => $id];
}

function feedback_list(PDO $db, int $limit = 50, bool $onlyOpen = false): array {
    $where = $onlyOpen ? 'WHERE handled_at IS NULL' : '';
    return $db->query("SELECT f.*, u.email FROM feedback_items f
                       JOIN users u ON u.id = f.user_id {$where}
                       ORDER BY f.id DESC LIMIT " . max(1, $limit))->fetchAll(PDO::FETCH_ASSOC);
}

function feedback_handle(PDO $db, int $id, int $adminId, bool $handled): array {
    $st = $db->prepare('SELECT id FROM feedback_items WHERE id = ?');
    $st->execute([$id]);
    if ($st->fetchColumn() === false) return ['ok' => false, 'error' => 'Kayıt bulunamadı.'];
    $db->prepare('UPDATE feedback_items SET handled_at = ?, handled_by = ? WHERE id = ?')
        ->execute([$handled ? gmdate('Y-m-d H:i:s') : null, $handled ? $adminId : null, $id]);
    return ['ok' => true];
}

/* ---- Kurucu metrikleri (yalnız gerçek ölçülebilir veriler) ---- */

function founder_today_metrics(PDO $db): array {
    $today = gmdate('Y-m-d') . ' 00:00:00';
    $revenue = (float)($db->query("SELECT COALESCE(SUM(amount),0) FROM payments WHERE status = 'paid' AND paid_at >= " . $db->quote($today))->fetchColumn() ?: 0);
    $newMembers = (int)$db->query('SELECT COUNT(*) FROM users WHERE created_at >= ' . $db->quote($today))->fetchColumn();
    $newSubs = (int)$db->query("SELECT COUNT(*) FROM payments WHERE status = 'paid' AND kind = 'first' AND paid_at >= " . $db->quote($today))->fetchColumn();
    $lost = (int)$db->query("SELECT COUNT(*) FROM subscription_events WHERE to_status IN ('expired','canceled') AND created_at >= " . $db->quote($today))->fetchColumn();
    return ['revenue' => round($revenue, 2), 'new_members' => $newMembers, 'new_subscriptions' => $newSubs, 'lost' => $lost];
}

/** Aksiyon merkezi: başarısız ödemeler, yaklaşan yenilemeler, deneme bitenler, bağlantı sorunları. */
function founder_action_center(PDO $db): array {
    $failed = $db->query("SELECT p.id, p.provider_payment_id, p.amount, p.user_id, u.email, p.created_at
                          FROM payments p JOIN users u ON u.id = p.user_id
                          WHERE p.status = 'failed' AND p.created_at >= " . $db->quote(gmdate('Y-m-d H:i:s', time() - 7 * 86400)) . '
                          ORDER BY p.id DESC LIMIT 20')->fetchAll(PDO::FETCH_ASSOC);
    $renewals = $db->query("SELECT s.id, s.current_period_end, s.plan_id, s.user_id, u.email
                            FROM subscriptions s JOIN users u ON u.id = s.user_id
                            WHERE s.status = 'active' AND s.cancel_at_period_end = 0
                              AND s.current_period_end <> '' AND s.current_period_end <= " . $db->quote(gmdate('Y-m-d H:i:s', time() + 7 * 86400)) . '
                            ORDER BY s.current_period_end LIMIT 20')->fetchAll(PDO::FETCH_ASSOC);
    $trials = $db->query("SELECT s.id, s.trial_ends_at, s.user_id, u.email
                          FROM subscriptions s JOIN users u ON u.id = s.user_id
                          WHERE s.status = 'trialing' AND s.trial_ends_at <> ''
                            AND s.trial_ends_at <= " . $db->quote(gmdate('Y-m-d H:i:s', time() + 48 * 3600)) . '
                          ORDER BY s.trial_ends_at LIMIT 20')->fetchAll(PDO::FETCH_ASSOC);
    $conn = $db->query("SELECT id, store_name, seller_id, last_error, last_sync_at
                        FROM integrations WHERE status = 'error' OR last_error IS NOT NULL
                        ORDER BY id DESC LIMIT 20")->fetchAll(PDO::FETCH_ASSOC);
    return [
        'failed_payments' => $failed,
        'upcoming_renewals' => $renewals,
        'trials_ending' => $trials,
        'connection_issues' => $conn,
    ];
}

/** Müşteri davranışı: sadece mevcut gerçek tablolardan ölçülebilir değerler (veri minimizasyonu). */
function founder_behavior_summary(PDO $db): array {
    $topOrders = $db->query('SELECT u.id, u.email, COUNT(o.id) orders FROM users u
                             LEFT JOIN orders o ON o.user_id = u.id
                             GROUP BY u.id ORDER BY orders DESC LIMIT 10')->fetchAll(PDO::FETCH_ASSOC);
    $activeToday = (int)$db->query('SELECT COUNT(*) FROM users WHERE last_login_at >= ' . $db->quote(gmdate('Y-m-d') . ' 00:00:00'))->fetchColumn();
    return [
        'top_customers_by_orders' => $topOrders, // sipariş sayısı = ölçülebilir kullanım
        'logins_today' => $activeToday,
        'note' => 'Detaylı davranış izleme yapılmaz (veri minimizasyonu); yalnız mevcut kayıtlardan türetilir.',
    ];
}

/** Müşteri başına işlem/kapasite kullanımı (ölçülebilir kapsamda). */
function customer_usage_summary(PDO $db, int $userId): array {
    $q = static fn(string $sql): int => (int)($db->query($sql . ' WHERE user_id = ' . $userId)->fetchColumn() ?: 0);
    return [
        'orders' => $q('SELECT COUNT(*) FROM orders'),
        'order_lines' => (int)($db->query('SELECT COUNT(*) FROM order_lines l JOIN orders o ON o.id = l.order_id WHERE o.user_id = ' . $userId)->fetchColumn() ?: 0),
        'products' => $q('SELECT COUNT(*) FROM products'),
        'support_tickets' => $q('SELECT COUNT(*) FROM support_tickets'),
        'mails_sent' => (int)($db->query("SELECT COUNT(*) FROM mail_outbox WHERE user_id = {$userId} AND status = 'sent'")->fetchColumn() ?: 0),
        'storage_hint' => 'sayısal kullanım ölçüsü; disk ölçümü Hostinger tarafında ayrıdır',
    ];
}

/* ---- Duyuru e-postası (yalnız pazarlama izni verenler) ---- */

/**
 * Duyuruyu pazarlama izni olan kullanıcılara e-posta ile gönderir.
 * SMTP yapılandırılmamışsa hata döner (başarılı SAYILMAZ).
 */
function announcement_email_send(PDO $db, int $announcementId, string $actor = 'admin'): array {
    founder_migrate($db);
    $st = $db->prepare('SELECT * FROM announcements WHERE id = ?');
    $st->execute([$announcementId]);
    $a = $st->fetch(PDO::FETCH_ASSOC);
    if (!$a) return ['ok' => false, 'error' => 'Duyuru bulunamadı.'];
    if ((int)$a['is_published'] !== 1) return ['ok' => false, 'error' => 'Yalnız yayınlanmış duyuru gönderilir.'];

    $cfg = mail_config($db, 0);
    if (!function_exists('mail_configured') || !mail_configured($cfg)) {
        return ['ok' => false, 'error' => 'SMTP yapılandırılmamış; e-posta gönderilemedi (harici bağımlılık).'];
    }
    $users = $db->query('SELECT id, email FROM users WHERE marketing_consent = 1 AND email_verified_at IS NOT NULL
                         AND email NOT LIKE "deleted-%" ORDER BY id LIMIT 500')->fetchAll(PDO::FETCH_ASSOC);
    $sent = 0; $failed = 0; $errors = [];
    $rendered = [
        'subject' => '[covisca] ' . (string)$a['title'],
        'html' => '<h3>' . htmlspecialchars((string)$a['title'], ENT_QUOTES, 'UTF-8') . '</h3>'
            . '<div>' . nl2br(htmlspecialchars((string)$a['body'], ENT_QUOTES, 'UTF-8')) . '</div>'
            . '<p style="font-size:12px;color:#666">Bu e-postayı pazarlama izniniz nedeniyle alıyorsunuz; izni Hesabım ekranından kapatabilirsiniz.</p>',
        'text' => (string)$a['title'] . "\n\n" . (string)$a['body'] . "\n\n(Pazarlama izni: Hesabım ekranından kapatabilirsiniz.)",
    ];
    foreach ($users as $u) {
        try {
            $mime = mail_build_mime($rendered['html'], $rendered['text'], []);
            $r = smtp_send_mime($cfg, (string)$u['email'], $rendered['subject'], $mime['content_type'], $mime['body']);
            if (!empty($r['ok'])) $sent++; else { $failed++; $errors[] = (string)$u['email'] . ': ' . (string)($r['error'] ?? ''); }
        } catch (Throwable $e) {
            $failed++;
            $errors[] = (string)$u['email'] . ': ' . $e->getMessage();
        }
    }
    if ($sent > 0) {
        $db->prepare('UPDATE announcements SET emailed_at = ? WHERE id = ?')
            ->execute([gmdate('Y-m-d H:i:s'), $announcementId]);
    }
    return ['ok' => true, 'sent' => $sent, 'failed' => $failed, 'opt_in_total' => count($users), 'errors' => array_slice($errors, 0, 5), 'actor' => $actor];
}

/* ---- iyzico inceleme (reviewer) hesabı ---- */

/**
 * Sınırlı yetkili inceleme hesabı: sentetik demo mağazası + gerçek motorla hesaplanmış demo raporları.
 * Gerçek müşteri verisine erişemez (müşteri verisi kullanıcı bazlıdır); admin paneline giremez
 * (müşteri oturumudur, /admin → 302); gerçek ödeme yapamaz (PRE_LAUNCH kapısı). Süresiz; kurucu iptal edebilir.
 */
function reviewer_provision(PDO $db, string $actor): array {
    founder_migrate($db);
    $email = 'iyzico-review@covisca.com';
    // Önceki inceleme hesabını temizle (kendi demo verisiyle birlikte; gerçek müşteri verisine dokunmaz).
    $st = $db->prepare('SELECT id FROM users WHERE email = ?');
    $st->execute([$email]);
    $old = $st->fetchColumn();
    if ($old !== false) {
        $db->prepare('DELETE FROM users WHERE id = ?')->execute([(int)$old]);
    }
    $password = 'Review-' . bin2hex(random_bytes(8));
    $r = auth_register($db, $email, $password, 'iyzico İnceleme Hesabı');
    if (empty($r['ok'])) return ['ok' => false, 'error' => (string)($r['error'] ?? '')];
    $uid = (int)$r['id'];
    user_mark_verified($db, $uid);
    // Demo mağaza: gerçek API kimliği YOK (sync bu mağazayı atlar; entegrasyon ekranında 'demo' görünür).
    $ins = $db->prepare("INSERT INTO integrations (user_id, marketplace, seller_id, api_key_enc, api_secret_enc, status, store_name)
                         VALUES (?, 'trendyol', 'DEMO-IYZICO-REVIEW', '', '', 'demo', 'Demo Mağaza (iyzico inceleme)')");
    $ins->execute([$uid]);
    $storeId = (int)$db->lastInsertId();
    // Sentetik katalog + siparişler (gerçek motorla kâr hesaplanır).
    require_once __DIR__ . '/sync.php';
    require_once __DIR__ . '/map.php';
    sync_upsert_catalog($db, $uid, 'trendyol', [
        ['barcode' => 'DEMO-1', 'name' => 'Demo Ürün A', 'category' => 'Demo', 'price' => 250.0, 'vat_rate' => 20, 'commission_rate' => 18],
        ['barcode' => 'DEMO-2', 'name' => 'Demo Ürün B', 'category' => 'Demo', 'price' => 600.0, 'vat_rate' => 20, 'commission_rate' => 15],
    ]);
    $db->prepare("UPDATE products SET cost = 120, cargo = 40 WHERE user_id = ? AND barcode = 'DEMO-1'")->execute([$uid]);
    $db->prepare("UPDATE products SET cost = 320, cargo = 55 WHERE user_id = ? AND barcode = 'DEMO-2'")->execute([$uid]);
    $packages = [];
    $stati = ['Shipped', 'Delivered', 'Shipped', 'Cancelled', 'Shipped'];
    foreach ($stati as $i => $stat) {
        $packages[] = [
            'id' => 70000 + $i, 'orderNumber' => 'DEMO' . (100 + $i), 'status' => $stat, 'totalPrice' => $stat === 'Delivered' ? 600 : 250,
            'cargoProviderName' => 'Yurtiçi Kargo Marketplace', 'cargoDeci' => 2, 'orderDate' => (time() - ($i + 1) * 86400) * 1000,
            'lines' => [['barcode' => $stat === 'Delivered' ? 'DEMO-2' : 'DEMO-1', 'productName' => 'Demo Ürün',
                         'quantity' => 1, 'price' => $stat === 'Delivered' ? 600 : 250, 'amount' => $stat === 'Delivered' ? 600 : 250]],
        ];
    }
    $res = sync_store_orders($db, $uid, 'trendyol', map_shipment_orders(['content' => $packages]), products_by_barcode($db, $uid, 'trendyol'));
    sys_setting_set($db, 'reviewer_provisioned_at', gmdate('Y-m-d H:i:s'));
    sys_setting_set($db, 'reviewer_provisioned_by', $actor);
    return ['ok' => true, 'email' => $email, 'password' => $password, 'store_id' => $storeId, 'orders' => (int)($res['inserted'] ?? 0)];
}

function reviewer_revoke(PDO $db, string $actor): array {
    founder_migrate($db);
    $st = $db->prepare('SELECT id FROM users WHERE email = ?');
    $st->execute(['iyzico-review@covisca.com']);
    $uid = $st->fetchColumn();
    if ($uid === false) return ['ok' => false, 'error' => 'İnceleme hesabı yok.'];
    $db->prepare('DELETE FROM users WHERE id = ?')->execute([(int)$uid]);
    sys_setting_set($db, 'reviewer_provisioned_at', '');
    sys_setting_set($db, 'reviewer_provisioned_by', '');
    return ['ok' => true];
}

/* ---- Lansman ve ödeme durumu (yalnız gerçek veri) ---- */

function founder_launch_status(PDO $db): array {
    founder_migrate($db);
    $mode = launch_mode($db);
    $provider = function_exists('payment_provider') ? payment_provider()->code() : 'mock';
    $realEnabled = real_payment_enabled($db);
    $lastPaid = $db->query("SELECT p.id, p.amount, p.paid_at, u.email FROM payments p JOIN users u ON u.id = p.user_id
                            WHERE p.status = 'paid' ORDER BY p.id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: null;
    $lastFailed = $db->query("SELECT p.id, p.created_at, u.email FROM payments p JOIN users u ON u.id = p.user_id
                              WHERE p.status = 'failed' ORDER BY p.id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: null;
    $ev = $db->query("SELECT MAX(received_at) last_at, COUNT(*) c FROM payment_events WHERE received_at >= "
        . $db->quote(gmdate('Y-m-d H:i:s', time() - 86400)))->fetch(PDO::FETCH_ASSOC);
    $legal = [];
    foreach (COVISCA_LEGAL_KINDS as $k) {
        $row = legal_current($db, $k);
        $legal[$k] = $row !== null ? (legal_is_draft($row) ? 'draft' : 'reviewed') : 'missing';
    }
    $smtp = 'not_configured';
    try {
        $cfg = function_exists('mail_config') ? mail_config($db, 0) : [];
        if (function_exists('mail_configured') && mail_configured($cfg)) $smtp = 'configured';
    } catch (Throwable $e) {}
    return [
        'mode' => $mode,
        'registration' => $mode === 'PRODUCTION' ? 'open' : 'invite_only',
        'beta_invites' => (int)$db->query('SELECT COUNT(*) FROM beta_invites')->fetchColumn(),
        'real_payment' => $realEnabled ? 'enabled' : 'disabled',
        'auto_renewal' => auto_renewal_enabled($db) ? 'enabled' : 'disabled',
        'provider' => $provider,
        'iyzico_configured' => $provider !== 'mock' && (function_exists('payment_ready') ? payment_ready() : false),
        'iyzico_sandbox_url' => stripos((string)covisca_env('IYZICO_BASE_URL', ''), 'sandbox') !== false,
        'webhook_last_received' => (string)($ev['last_at'] ?? ''),
        'webhook_events_24h' => (int)($ev['c'] ?? 0),
        'last_paid_payment' => $lastPaid,
        'last_failed_payment' => $lastFailed,
        'smtp' => $smtp,
        'legal' => $legal,
        'company_missing' => company_missing($db),
        'open_blockers' => [
            'iyzico_keys' => $provider === 'mock' ? 'iyzico anahtarları bekleniyor' : null,
            'smtp_delivery' => $smtp === 'configured' ? null : 'SMTP teslim kanıtı bekleniyor',
            'legal_review' => in_array('draft', $legal, true) ? 'hukuki metinlerde uzman onayı bekliyor' : null,
            'auto_renewal_verify' => exp_setting($db, 'iyzico_sandbox_verified') === '1'
                ? null
                : 'otomatik yenileme için sandbox iptal→tahsilat provası bekliyor',
            'hostinger_verify' => 'üretim ortam doğrulaması (cron/limit/RPO-RTO) bekleniyor',
        ],
        'sandbox_verified' => exp_setting($db, 'iyzico_sandbox_verified') === '1',
        'sandbox_verified_note' => exp_setting($db, 'iyzico_sandbox_verified_note'),
    ];
}

/* ---- Manuel demo aboneliği (kurucu yetkisi) ---- */

/**
 * Deneme ömrü kilidini aşan MANUEL demo: yalnız kurucu yetkisiyle, audit kaydı zorunlu.
 * Uç: bu abonelik otomatik ödeme başlatmaz; dönem bitiminde expired'a düşer.
 */
function admin_manual_trial(PDO $db, int $userId, int $integrationId, int $days, string $actor): array {
    if ($days < 1 || $days > 90) return ['ok' => false, 'error' => 'Demo süresi 1-90 gün arası olmalı.'];
    $st = $db->prepare('SELECT * FROM integrations WHERE id = ? AND user_id = ? LIMIT 1');
    $st->execute([$integrationId, $userId]);
    $store = $st->fetch(PDO::FETCH_ASSOC);
    if (!$store) return ['ok' => false, 'error' => 'Mağaza bulunamadı.'];
    $plan = sub_plan($db, 'trial') ?? $db->query('SELECT * FROM plans ORDER BY sort_order LIMIT 1')->fetch(PDO::FETCH_ASSOC);
    if (!$plan) return ['ok' => false, 'error' => 'Plan bulunamadı.'];
    $now = gmdate('Y-m-d H:i:s');
    $end = gmdate('Y-m-d H:i:s', time() + $days * 86400);
    $db->exec('BEGIN IMMEDIATE');
    try {
        $ex = $db->prepare('SELECT id, status FROM subscriptions WHERE integration_id = ? LIMIT 1');
        $ex->execute([$integrationId]);
        $cur = $ex->fetch(PDO::FETCH_ASSOC);
        if ($cur === false) {
            $db->prepare("INSERT INTO subscriptions (user_id, integration_id, plan_id, status, provider, trial_started_at, trial_ends_at, created_at, updated_at)
                          VALUES (?, ?, ?, 'trialing', 'manual-demo', ?, ?, ?, ?)")
                ->execute([$userId, $integrationId, (int)$plan['id'], $now, $end, $now, $now]);
        } else {
            $db->prepare("UPDATE subscriptions SET plan_id = ?, status = 'trialing', provider = 'manual-demo',
                          trial_started_at = ?, trial_ends_at = ?, cancel_at_period_end = 0, updated_at = ? WHERE id = ?")
                ->execute([(int)$plan['id'], $now, $end, $now, (int)$cur['id']]);
        }
        $subId = $cur !== false ? (int)$cur['id'] : (int)$db->lastInsertId();
        $db->prepare('INSERT INTO subscription_events (subscription_id, from_status, to_status, reason, meta, created_at)
                      VALUES (?, ?, "trialing", "manuel demo (kurucu)", ?, ?)')
            ->execute([$subId, (string)($cur['status'] ?? 'none'), json_encode(['days' => $days, 'actor' => $actor], JSON_UNESCAPED_UNICODE), $now]);
        $db->exec('COMMIT');
    } catch (Throwable $e) {
        @$db->exec('ROLLBACK');
        return ['ok' => false, 'error' => 'Demo oluşturulamadı: ' . $e->getMessage()];
    }
    return ['ok' => true, 'subscription_id' => $subId, 'trial_ends_at' => $end];
}
