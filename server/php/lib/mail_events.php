<?php
declare(strict_types=1);

/*
 * covisca — e-posta olayları (13 şablonun gerçek tetikleyicileri).
 *
 * Bağlı olaylar:
 *   01 doğrulama          → kayıt / yeniden kod talebi
 *   02 hoş geldin         → ilk başarılı e-posta doğrulama
 *   03 şifre sıfırlama    → şifremi unuttum
 *   04 yeni giriş         → gerçek yeni cihaz oturumu
 *   10 günlük kâr raporu  → cron (gerçek senkron verisi, kullanıcı tercihi)
 *   11 Trendyol bağlantı  → senkron hatası (24 saatte en fazla 1)
 *
 * Abonelik/ödeme/fatura şablonları (05,06,07,08,09,12,13) için altyapı yok;
 * bilerek sahte olayla tetiklenmez. Motor + kuyruk hazır.
 */

require_once __DIR__ . '/mail.php';
require_once __DIR__ . '/verify.php';

/** İstanbul saatiyle şimdi. */
function mail_istanbul_now(): string {
    return (new DateTimeImmutable('now', new DateTimeZone('Europe/Istanbul')))->format('Y-m-d H:i:s');
}

/** Bugün (İstanbul) "Y-m-d". */
function mail_istanbul_today(): string {
    return (new DateTimeImmutable('now', new DateTimeZone('Europe/Istanbul')))->format('Y-m-d');
}

/**
 * 01 — Doğrulama kodu üret + gönder (doğrudan; kod kuyruğa yazılmaz).
 * @return array{ok:bool, error?:string, retry_after?:int}
 */
function mail_event_verification(PDO $db, int $userId, string $ip = ''): array {
    $st = $db->prepare('SELECT email FROM users WHERE id = ?');
    $st->execute([$userId]);
    $email = (string)($st->fetchColumn() ?: '');
    if ($email === '') return ['ok' => false, 'error' => 'Kullanıcı bulunamadı.'];

    $issued = verify_issue($db, $userId, $ip, 'verify');
    if (empty($issued['ok'])) return $issued;

    $vars = [
        'CUSTOMER_NAME' => mail_customer_name($db, $userId),
        'CODE' => (string)$issued['code'],
        'EXPIRE_MINUTES' => '5',
    ];
    $sent = mail_send_direct($db, $userId, '01-dogrulama', $email, $vars);
    if (empty($sent['ok'])) {
        return ['ok' => false, 'error' => (string)($sent['error'] ?? 'E-posta gönderilemedi.')];
    }
    return ['ok' => true];
}

/** 02 - Hoş geldin (doğrulama sonrası, bir kez). */
function mail_event_login_code(PDO $db, int $userId, string $email, string $code): bool {
    $sent = mail_send_direct($db, $userId, '01-dogrulama', $email, [
        'CUSTOMER_NAME' => mail_customer_name($db, $userId),
        'CODE' => $code,
        'EXPIRE_MINUTES' => '5',
    ]);
    return !empty($sent['ok']);
}

/** 02 - Hoş geldin (doğrulama sonrası, bir kez). */
function mail_event_welcome(PDO $db, int $userId): bool {    $st = $db->prepare('SELECT email FROM users WHERE id = ?');
    $st->execute([$userId]);
    $email = (string)($st->fetchColumn() ?: '');
    if ($email === '') return false;

    return mail_enqueue($db, $userId, '02-hos-geldin', $email, [
        'CUSTOMER_NAME' => mail_customer_name($db, $userId),
        'DASHBOARD_URL' => covisca_app_url() . '/panel',
    ], 'welcome:' . $userId) !== null;
}

/** 04 — Gerçek yeni cihaz bildirimi (günde en fazla 1). */
function mail_event_new_device(PDO $db, int $userId, string $label, string $ip): bool {
    $st = $db->prepare('SELECT email FROM users WHERE id = ?');
    $st->execute([$userId]);
    $email = (string)($st->fetchColumn() ?: '');
    if ($email === '') return false;

    $day = mail_istanbul_today();
    return mail_enqueue($db, $userId, '04-yeni-giris', $email, [
        'CUSTOMER_NAME' => mail_customer_name($db, $userId),
        'DEVICE' => $label !== '' ? $label : 'Bilinmeyen cihaz',
        'IP_ADDRESS' => $ip !== '' ? $ip : '-',
        'LOGIN_TIME' => mail_datetime(mail_istanbul_now()),
        'SECURITY_URL' => covisca_app_url() . '/panel/ayarlar?tab=guvenlik',
    ], 'device:' . $userId . ':' . $day) !== null;
}

/** 03 — Şifre sıfırlama bağlantısı (doğrudan; token kuyruğa yazılmaz). */
function mail_event_password_reset(PDO $db, int $userId, string $email, string $token): array {
    return mail_send_direct($db, $userId, '03-sifre-sifirlama', $email, [
        'CUSTOMER_NAME' => mail_customer_name($db, $userId),
        'EXPIRE_MINUTES' => '30',
        'RESET_URL' => covisca_app_url() . '/sifre-sifirla?token=' . urlencode($token),
    ]);
}

/**
 * 10 — Günlük performans raporu verisi. Sipariş yoksa veya senkron bayatsa null.
 * @return array<string,string>|null
 */
function mail_daily_report_vars(PDO $db, int $userId, string $day): ?array {
    $from = $day . ' 00:00:00';
    // Gün sonu: takvim günü İstanbul saatine göre hesaplanır (sistem saat diliminden bağımsız).
    $to = (new DateTimeImmutable($day, new DateTimeZone('Europe/Istanbul')))
        ->modify('+1 day')->format('Y-m-d') . ' 00:00:00';

    // Senkron 26 saatten eskiyse rapor gönderilmez (eksik veriyi sıfır sayma).
    $st = $db->prepare("SELECT last_sync_at FROM integrations WHERE user_id = ? AND marketplace = 'trendyol' ORDER BY id LIMIT 1");
    $st->execute([$userId]);
    $lastSync = (string)($st->fetchColumn() ?: '');
    if ($lastSync !== '' && verify_ts($lastSync) > 0 && verify_ts($lastSync) < time() - 26 * 3600) {
        return null;
    }

    $q = $db->prepare(
        "SELECT COUNT(*) c, COALESCE(SUM(sale),0) sale, COALESCE(SUM(commission),0) commission,
                COALESCE(SUM(cargo),0) cargo, COALESCE(SUM(profit),0) profit,
                COALESCE(SUM(return_delivery_loss),0) ret
         FROM orders WHERE user_id = ? AND marketplace = 'trendyol' AND order_date >= ? AND order_date < ?
           AND LOWER(status) NOT IN ('cancelled','unsupplied') AND cost_missing = 0"
    );
    $q->execute([$userId, $from, $to]);
    $o = $q->fetch(PDO::FETCH_ASSOC) ?: [];

    $count = (int)($o['c'] ?? 0);
    if ($count === 0) return null; // karar: sipariş yoksa gönderilmez

    $sale = (float)($o['sale'] ?? 0);
    $profit = (float)($o['profit'] ?? 0);
    $margin = $sale > 0 ? $profit / $sale * 100 : 0.0;

    return [
        'CUSTOMER_NAME' => mail_customer_name($db, $userId),
        'STORE_NAME' => mail_store_name($db, $userId),
        'REPORT_DATE' => mail_date($day),
        'NET_SALES' => mail_money($sale),
        'ORDER_COUNT' => (string)$count,
        'COMMISSION' => mail_money((float)($o['commission'] ?? 0)),
        'SHIPPING_COST' => mail_money((float)($o['cargo'] ?? 0)),
        'RETURN_COST' => mail_money((float)($o['ret'] ?? 0)),
        'NET_PROFIT' => mail_money($profit),
        'PROFIT_MARGIN' => mail_pct($margin),
        'REPORT_URL' => covisca_app_url() . '/panel/rapor/siparis-karlilik',
    ];
}

/**
 * 10 — Günlük raporu kuyruğa ekler. Sipariş yoksa / senkron bayatsa false.
 */
function mail_event_daily_report(PDO $db, int $userId, string $day): bool {
    $vars = mail_daily_report_vars($db, $userId, $day);
    if ($vars === null) return false;

    $st = $db->prepare('SELECT email FROM users WHERE id = ?');
    $st->execute([$userId]);
    $email = (string)($st->fetchColumn() ?: '');
    if ($email === '') return false;

    return mail_enqueue($db, $userId, '10-gunluk-kar-raporu', $email, $vars, 'daily:' . $userId . ':' . $day) !== null;
}

/**
 * 11 — Trendyol bağlantı uyarısı (entegrasyon başına 24 saatte 1).
 */
function mail_event_sync_error(PDO $db, int $userId, int $integrationId, string $error): bool {
    // 24 saat cooldown
    $st = $db->prepare('SELECT mail_error_sent_at FROM integrations WHERE id = ?');
    $st->execute([$integrationId]);
    $last = (string)($st->fetchColumn() ?: '');
    if ($last !== '' && verify_ts($last) > time() - 86400) return false;

    $st = $db->prepare('SELECT email FROM users WHERE id = ?');
    $st->execute([$userId]);
    $email = (string)($st->fetchColumn() ?: '');
    if ($email === '') return false;

    $summary = trim(preg_replace('/\s+/u', ' ', $error) ?? $error);
    if ($summary === '') $summary = 'Bilinmeyen bağlantı hatası.';
    $summary = mb_substr($summary, 0, 300);

    $st = $db->prepare('SELECT last_sync_at FROM integrations WHERE id = ?');
    $st->execute([$integrationId]);
    $lastSync = (string)($st->fetchColumn() ?: '');

    $id = mail_enqueue($db, $userId, '11-trendyol-baglanti', $email, [
        'CUSTOMER_NAME' => mail_customer_name($db, $userId),
        'STORE_NAME' => mail_store_name($db, $userId, 'trendyol', true),
        'LAST_SYNC' => $lastSync !== '' ? mail_datetime($lastSync) : 'Hiç başarılı senkron yok',
        'ERROR_SUMMARY' => $summary,
        'INTEGRATIONS_URL' => covisca_app_url() . '/panel/entegrasyon',
    ], 'syncerr:' . $integrationId . ':' . mail_istanbul_today());

    if ($id === null) return false;

    $db->prepare('UPDATE integrations SET mail_error_sent_at = ? WHERE id = ?')
        ->execute([verify_now(), $integrationId]);
    return true;
}

/**
 * 15 — Veri sağlığı hatırlatması: maliyetsiz ürün + kârı bekleyen sipariş.
 * Haftada en fazla 1 (dedupe anahtarı hafta numarası).
 */
function mail_event_data_health(PDO $db, int $userId, int $missingProducts, int $missingOrders): bool {
    if ($missingProducts <= 0 && $missingOrders <= 0) return false;

    $st = $db->prepare('SELECT email FROM users WHERE id = ?');
    $st->execute([$userId]);
    $email = (string)($st->fetchColumn() ?: '');
    if ($email === '') return false;

    return mail_enqueue($db, $userId, '14-maliyetsiz-urun', $email, [
        'CUSTOMER_NAME' => mail_customer_name($db, $userId),
        'STORE_NAME' => mail_store_name($db, $userId, 'trendyol', true),
        'MISSING_PRODUCTS' => number_format($missingProducts, 0, ',', '.'),
        'MISSING_ORDERS' => number_format($missingOrders, 0, ',', '.'),
        'PRODUCTS_URL' => covisca_app_url() . '/panel/urunler',
    ], 'nudge:' . $userId . ':' . gmdate('oW')) !== null;
}

/** 13 şablonun bağlantı durumu (panel/rapor için). */
function mail_template_coverage(): array {
    $connected = [
        '01-dogrulama' => 'Kayıt + yeniden kod talebi',
        '02-hos-geldin' => 'E-posta doğrulandı',
        '03-sifre-sifirlama' => 'Şifremi unuttum',
        '04-yeni-giris' => 'Yeni cihazdan giriş',
        '10-gunluk-kar-raporu' => 'Günlük cron',
        '11-trendyol-baglanti' => 'Senkron hatası',
        '14-maliyetsiz-urun' => 'Veri sağlığı hatırlatması (cron, haftada 1)',
    ];
    $pending = [
        '05-abonelik-aktif' => 'Abonelik altyapısı yok',
        '06-odeme-onayi' => 'Ödeme sağlayıcısı yok',
        '07-abonelik-yenileme' => 'Abonelik altyapısı yok',
        '08-deneme-bitis' => 'Deneme/plan altyapısı yok',
        '09-odeme-basarisiz' => 'Ödeme sağlayıcısı yok',
        '12-fatura-hazir' => 'Fatura altyapısı yok',
        '13-abonelik-bitis' => 'Abonelik altyapısı yok',
    ];

    $out = [];
    foreach (mail_manifest() as $id => $tpl) {
        $out[] = [
            'id' => $id,
            'subject' => (string)$tpl['subject'],
            'connected' => isset($connected[$id]),
            'note' => $connected[$id] ?? ($pending[$id] ?? ''),
        ];
    }
    return $out;
}
