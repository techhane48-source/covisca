<?php
declare(strict_types=1);

/*
 * covisca — kullanıcı ayarları (kâr motorunu etkileyen tercihler).
 * Şimdilik motora girenler: net KDV modu, stopaj, sipariş başına gider.
 * İade oranı / para birimi / hedef marj saklanır ama motorda kullanılmaz (sonraki faz).
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/crypto.php';

/** @return array<string, mixed> */
function settings_defaults(): array {
    return [
        'net_vat_mode' => 'floor0',   // floor0 = negatif KDV 0'a sabitlenir (melontik varsayılanı)
        'stopaj' => 1,                // 1 = stopaj hesaba katılır
        'order_expense' => 0.0,       // sipariş başına sabit gider (paketleme vb.)
        'currency' => 'TRY',
        'return_rate_enabled' => 0,
        'return_rate' => 25.0,
        'target_margin' => 25.0,
        // Uyarılar
        'alert_min_margin' => 0.0,
        'alert_disabled' => 0,
        // Ürün kârlılık listesi: kâr/maliyet mi kâr/satış mı (melontik varsayılanı: kâr/satış)
        'profit_basis' => 'margin',
        // Kâr marjı renklendirme: [min%, max%] × 8 seviye
        'margin_colors' => [
            [-100, -50], [-50, -20], [-20, -10], [-10, 0],
            [0, 10], [10, 20], [20, 50], [50, 100],
        ],
        // Eposta bildirimleri
        'email_flags' => [
            'returns' => 1, 'missing_cost' => 1, 'finance' => 1, 'alerts' => 1, 'ads' => 1,
            'commissions' => 1, 'api_missing' => 1, 'best_products' => 1, 'support' => 1,
        ],
        // SMTP (e-posta gönderimi)
        'smtp_host' => '',
        'smtp_port' => 587,
        'smtp_user' => '',
        'smtp_pass_enc' => '',
        'smtp_secure' => 'tls',  // tls | ssl | none
        'mail_from' => '',
        'mail_from_name' => 'covisca',
        'mail_daily' => 1,
        'last_daily_mail' => '',
        // XML/CSV besleme
        'feed_url' => '',
        'feed_format' => 'auto', // auto | xml | csv
        'feed_fields' => ['cost' => 1, 'stock' => 1, 'price' => 1, 'desi' => 1],
        'feed_last_run' => '',
        'feed_last_status' => '',
    ];
}

/**
 * Kullanıcı ayarları (varsayılanlarla birleşik).
 * @return array{net_vat_mode:string, stopaj:int, order_expense:float, currency:string,
 *               return_rate_enabled:int, return_rate:float, target_margin:float}
 */
function settings_get(PDO $db, int $userId): array {
    $st = $db->prepare('SELECT data FROM settings WHERE user_id = ?');
    $st->execute([$userId]);
    $raw = $st->fetchColumn();
    $data = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($data)) $data = [];
    $s = array_merge(settings_defaults(), $data);

    $mode = (string)$s['net_vat_mode'];
    if (!in_array($mode, ['floor0', 'negative'], true)) $mode = 'floor0';

    $basis = (string)($s['profit_basis'] ?? 'margin');
    if (!in_array($basis, ['ratio', 'margin'], true)) $basis = 'margin';

    $colors = $s['margin_colors'] ?? [];
    if (!is_array($colors) || count($colors) !== 8) {
        $colors = settings_defaults()['margin_colors'];
    } else {
        $clean = [];
        foreach ($colors as $pair) {
            $min = is_array($pair) ? (float)($pair[0] ?? 0) : 0.0;
            $max = is_array($pair) ? (float)($pair[1] ?? 0) : 0.0;
            $clean[] = [$min, $max];
        }
        $colors = $clean;
    }

    $flags = $s['email_flags'] ?? [];
    if (!is_array($flags)) $flags = [];
    $flags = array_merge(settings_defaults()['email_flags'], array_map('intval', $flags));

    return [
        'net_vat_mode' => $mode,
        'stopaj' => !empty($s['stopaj']) ? 1 : 0,
        'order_expense' => max(0.0, (float)$s['order_expense']),
        'currency' => (string)($s['currency'] === 'USD' ? 'USD' : ($s['currency'] === 'EUR' ? 'EUR' : 'TRY')),
        'return_rate_enabled' => !empty($s['return_rate_enabled']) ? 1 : 0,
        'return_rate' => max(0.0, min(100.0, (float)$s['return_rate'])),
        'target_margin' => (float)$s['target_margin'],
        'alert_min_margin' => max(0.0, min(100.0, (float)($s['alert_min_margin'] ?? 0))),
        'alert_disabled' => !empty($s['alert_disabled']) ? 1 : 0,
        'profit_basis' => $basis,
        'margin_colors' => $colors,
        'email_flags' => $flags,
        'smtp_host' => trim((string)($s['smtp_host'] ?? '')),
        'smtp_port' => max(1, min(65535, (int)($s['smtp_port'] ?? 587))),
        'smtp_user' => trim((string)($s['smtp_user'] ?? '')),
        'smtp_pass_enc' => (string)($s['smtp_pass_enc'] ?? ''),
        'smtp_secure' => in_array((string)($s['smtp_secure'] ?? 'tls'), ['tls', 'ssl', 'none'], true)
            ? (string)$s['smtp_secure'] : 'tls',
        'mail_from' => trim((string)($s['mail_from'] ?? '')),
        'mail_from_name' => trim((string)($s['mail_from_name'] ?? 'covisca')),
        'mail_daily' => !empty($s['mail_daily']) ? 1 : 0,
        'last_daily_mail' => (string)($s['last_daily_mail'] ?? ''),
        'feed_url' => trim((string)($s['feed_url'] ?? '')),
        'feed_format' => in_array((string)($s['feed_format'] ?? 'auto'), ['auto', 'xml', 'csv'], true)
            ? (string)$s['feed_format'] : 'auto',
        'feed_fields' => array_merge(
            ['cost' => 1, 'stock' => 1, 'price' => 1, 'desi' => 1],
            array_map('intval', (array)($s['feed_fields'] ?? []))
        ),
        'feed_last_run' => (string)($s['feed_last_run'] ?? ''),
        'feed_last_status' => (string)($s['feed_last_status'] ?? ''),
    ];
}

/**
 * Kâr marjı (%) → renk seviyesi (0..7). Eşikler ayarlardan gelir.
 * @param array<int, array{0:float,1:float}> $colors
 */
function margin_level(float $marginPct, array $colors): int {
    foreach ($colors as $i => $pair) {
        $min = (float)($pair[0] ?? 0);
        $max = (float)($pair[1] ?? 0);
        if ($marginPct >= $min && $marginPct < $max) return (int)$i;
    }
    return $marginPct < 0 ? 0 : 7;
}

/**
 * Ayarları kaydeder (verilmeyen alanlar mevcut değerini korur).
 * @param array<string, mixed> $input
 * @return array{ok:bool, error?:string}
 */
function settings_save(PDO $db, int $userId, array $input): array {
    $cur = settings_get($db, $userId);

    if (array_key_exists('net_vat_mode', $input)) {
        $mode = (string)$input['net_vat_mode'];
        if (!in_array($mode, ['floor0', 'negative'], true)) {
            return ['ok' => false, 'error' => 'Geçersiz net KDV tercihi.'];
        }
        $cur['net_vat_mode'] = $mode;
    }
    if (array_key_exists('stopaj', $input)) {
        $cur['stopaj'] = !empty($input['stopaj']) ? 1 : 0;
    }
    if (array_key_exists('order_expense', $input)) {
        $v = $input['order_expense'];
        if ($v !== '' && $v !== null) {
            if (!is_numeric(str_replace(',', '.', (string)$v))) {
                return ['ok' => false, 'error' => 'Sipariş başına gider sayı olmalı.'];
            }
            $cur['order_expense'] = max(0.0, (float)str_replace(',', '.', (string)$v));
        } else {
            $cur['order_expense'] = 0.0;
        }
    }
    if (array_key_exists('currency', $input)) {
        $c = (string)$input['currency'];
        if (!in_array($c, ['TRY', 'USD', 'EUR'], true)) {
            return ['ok' => false, 'error' => 'Geçersiz para birimi.'];
        }
        $cur['currency'] = $c;
    }
    if (array_key_exists('target_margin', $input)) {
        $v = str_replace(',', '.', (string)$input['target_margin']);
        if ($v !== '' && (!is_numeric($v) || (float)$v < 0 || (float)$v > 1000)) {
            return ['ok' => false, 'error' => 'Hedef kâr marjı 0–1000 arasında sayı olmalı.'];
        }
        $cur['target_margin'] = $v === '' ? 25.0 : (float)$v;
    }
    if (array_key_exists('alert_min_margin', $input)) {
        $v = str_replace(',', '.', (string)$input['alert_min_margin']);
        if ($v !== '' && !is_numeric($v)) {
            return ['ok' => false, 'error' => 'Minimum kâr marjı sayı olmalı.'];
        }
        $cur['alert_min_margin'] = max(0.0, min(100.0, (float)$v));
    }
    if (array_key_exists('alert_disabled', $input)) {
        $cur['alert_disabled'] = !empty($input['alert_disabled']) ? 1 : 0;
    }
    if (array_key_exists('profit_basis', $input)) {
        $b = (string)$input['profit_basis'];
        if (!in_array($b, ['ratio', 'margin'], true)) {
            return ['ok' => false, 'error' => 'Geçersiz kâr marjı çeşidi.'];
        }
        $cur['profit_basis'] = $b;
    }
    if (array_key_exists('margin_colors', $input) && is_array($input['margin_colors'])) {
        $pairs = [];
        foreach ($input['margin_colors'] as $pair) {
            if (!is_array($pair) || count($pair) < 2) continue;
            $min = (float)str_replace(',', '.', (string)$pair[0]);
            $max = (float)str_replace(',', '.', (string)$pair[1]);
            if ($min > $max) { $tmp = $min; $min = $max; $max = $tmp; }
            $pairs[] = [$min, $max];
        }
        if (count($pairs) === 8) $cur['margin_colors'] = $pairs;
    }
    if (array_key_exists('email_flags', $input) && is_array($input['email_flags'])) {
        $flags = $cur['email_flags'];
        foreach ((array)$input['email_flags'] as $k => $v) {
            if (is_string($k)) $flags[$k] = !empty($v) ? 1 : 0;
        }
        $cur['email_flags'] = array_merge(settings_defaults()['email_flags'], $flags);
    }

    // SMTP ayarları
    if (array_key_exists('smtp_host', $input)) $cur['smtp_host'] = trim((string)$input['smtp_host']);
    if (array_key_exists('smtp_port', $input)) {
        $p = (int)str_replace(' ', '', (string)$input['smtp_port']);
        if ($p < 1 || $p > 65535) return ['ok' => false, 'error' => 'SMTP portu 1–65535 arasında olmalı.'];
        $cur['smtp_port'] = $p;
    }
    if (array_key_exists('smtp_user', $input)) $cur['smtp_user'] = trim((string)$input['smtp_user']);
    if (array_key_exists('smtp_pass', $input)) {
        $pass = (string)$input['smtp_pass'];
        if ($pass !== '') $cur['smtp_pass_enc'] = covisca_encrypt($pass);
    }
    if (array_key_exists('smtp_clear_pass', $input) && !empty($input['smtp_clear_pass'])) {
        $cur['smtp_pass_enc'] = '';
    }
    if (array_key_exists('smtp_secure', $input)) {
        $sec = (string)$input['smtp_secure'];
        if (!in_array($sec, ['tls', 'ssl', 'none'], true)) return ['ok' => false, 'error' => 'Geçersiz SMTP güvenliği.'];
        $cur['smtp_secure'] = $sec;
    }
    if (array_key_exists('mail_from', $input)) {
        $from = trim((string)$input['mail_from']);
        if ($from !== '' && !filter_var($from, FILTER_VALIDATE_EMAIL)) {
            return ['ok' => false, 'error' => 'Gönderen e-posta adresi geçersiz.'];
        }
        $cur['mail_from'] = $from;
    }
    if (array_key_exists('mail_from_name', $input)) $cur['mail_from_name'] = trim((string)$input['mail_from_name']);
    if (array_key_exists('mail_daily', $input)) $cur['mail_daily'] = !empty($input['mail_daily']) ? 1 : 0;
    if (array_key_exists('last_daily_mail', $input)) $cur['last_daily_mail'] = (string)$input['last_daily_mail'];

    // XML/CSV besleme
    if (array_key_exists('feed_url', $input)) {
        $url = trim((string)$input['feed_url']);
        if ($url !== '' && !preg_match('#^https?://#i', $url)) {
            return ['ok' => false, 'error' => 'Besleme adresi http(s):// ile başlamalı.'];
        }
        $cur['feed_url'] = $url;
    }
    if (array_key_exists('feed_format', $input)) {
        $f = (string)$input['feed_format'];
        if (!in_array($f, ['auto', 'xml', 'csv'], true)) return ['ok' => false, 'error' => 'Geçersiz besleme biçimi.'];
        $cur['feed_format'] = $f;
    }
    if (array_key_exists('feed_fields', $input) && is_array($input['feed_fields'])) {
        $cur['feed_fields'] = [
            'cost' => !empty($input['feed_fields']['cost']) ? 1 : 0,
            'stock' => !empty($input['feed_fields']['stock']) ? 1 : 0,
            'price' => !empty($input['feed_fields']['price']) ? 1 : 0,
            'desi' => !empty($input['feed_fields']['desi']) ? 1 : 0,
        ];
    }
    if (array_key_exists('feed_last_run', $input)) $cur['feed_last_run'] = (string)$input['feed_last_run'];
    if (array_key_exists('feed_last_status', $input)) $cur['feed_last_status'] = (string)$input['feed_last_status'];

    $json = json_encode($cur, JSON_UNESCAPED_UNICODE);
    $db->prepare("INSERT INTO settings (user_id, data, updated_at) VALUES (?, ?, datetime('now'))
                  ON CONFLICT(user_id) DO UPDATE SET data = excluded.data, updated_at = excluded.updated_at")
        ->execute([$userId, $json]);

    return ['ok' => true];
}
