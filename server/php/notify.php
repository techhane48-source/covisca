<?php
declare(strict_types=1);

/*
 * covisca — günlük özet e-postası.
 * Kullanım:
 *   php notify.php            → dünü/today özetini gönderir (günde 1 kez, ayarlarda açıksa)
 *   php notify.php --force    → bugün gönderilmiş olsa da tekrar gönderir
 *   php notify.php --user=3   → yalnız bir kullanıcı
 *
 * Cron: 0 9 * * * php /home/KULLANICI/.../server/php/notify.php
 */

require_once __DIR__ . '/lib/crypto.php';
require_once __DIR__ . '/lib/db.php';
require_once __DIR__ . '/lib/settings.php';
require_once __DIR__ . '/lib/finance.php';
require_once __DIR__ . '/lib/reports.php';
require_once __DIR__ . '/lib/products.php';
require_once __DIR__ . '/lib/mailer.php';

date_default_timezone_set('Europe/Istanbul');

$force = in_array('--force', $argv, true);
$onlyUser = 0;
foreach ($argv as $a) {
    if (preg_match('/^--user=(\d+)$/', $a, $m)) $onlyUser = (int)$m[1];
}

$db = covisca_db();
$today = date('Y-m-d');
// Sabah 09:00'da gönderilen özet DÜNÜN tamamını kapsar.
$reportDay = in_array('--today', $argv, true) ? $today : date('Y-m-d', strtotime($today . ' -1 day'));
$from = $reportDay . ' 00:00:00';
$to = date('Y-m-d', strtotime($reportDay . ' +1 day')) . ' 00:00:00';

$sql = "SELECT id, email FROM users";
$args = [];
if ($onlyUser > 0) { $sql .= ' WHERE id = ?'; $args[] = $onlyUser; }
$st = $db->prepare($sql);
$st->execute($args);
$users = $st->fetchAll(PDO::FETCH_ASSOC);

$sent = 0; $skipped = 0; $failed = 0;
foreach ($users as $u) {
    $uid = (int)$u['id'];
    $s = settings_get($db, $uid);
    $cfg = mail_config($db, $uid);

    if (!mail_configured($cfg)) { $skipped++; continue; }
    if ((int)$s['mail_daily'] !== 1 && !$force) { $skipped++; continue; }
    if (!$force && (string)$s['last_daily_mail'] === $today) { $skipped++; continue; }

    $flags = (array)$s['email_flags'];
    $on = static fn(string $k): bool => (int)($flags[$k] ?? 1) === 1;

    // Günün özeti (maliyeti tam siparişler ciroya girer, iptal hariç)
    $q = $db->prepare(
        "SELECT COUNT(*) c, COALESCE(SUM(sale),0) sale, COALESCE(SUM(cost),0) cost,
                COALESCE(SUM(profit),0) profit, COALESCE(SUM(return_count),0) ret
         FROM orders WHERE user_id = ? AND marketplace = 'trendyol' AND order_date >= ? AND order_date < ?
           AND LOWER(status) NOT IN ('cancelled','unsupplied') AND cost_missing = 0"
    );
    $q->execute([$uid, $from, $to]);
    $o = $q->fetch(PDO::FETCH_ASSOC) ?: ['c' => 0, 'sale' => 0, 'cost' => 0, 'profit' => 0, 'ret' => 0];

    $missingCost = 0;
    if ($on('missing_cost')) {
        $q = $db->prepare('SELECT COUNT(*) c FROM products WHERE user_id = ? AND (cost IS NULL OR cost <= 0)');
        $q->execute([$uid]);
        $missingCost = (int)$q->fetchColumn();
    }

    $ads = 0.0;
    if ($on('ads')) {
        $q = $db->prepare("SELECT COALESCE(SUM(debt),0) d FROM finance_items
            WHERE user_id = ? AND bucket = 'ads' AND transaction_date >= ? AND transaction_date < ?");
        [$finFrom, $finTo] = finance_utc_bounds($from, $to);
        $q->execute([$uid, $finFrom, $finTo]);
        $ads = (float)$q->fetchColumn();
    }

    $profit = (float)$o['profit'];
    $sale = (float)$o['sale'];
    $margin = $sale > 0 ? $profit / $sale * 100 : 0.0;

    $rows = '';
    $row = static function (string $label, string $value, string $extra = ''): string {
        return '<tr><td style="padding:6px 0">' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8')
            . '</td><td style="text-align:right"><strong>' . $value . '</strong>'
            . ($extra !== '' ? ' <span style="color:#777;font-size:12px">' . $extra . '</span>' : '') . '</td></tr>';
    };
    $num = static fn(float $v): string => number_format($v, 2, ',', '.') . ' ₺';

    $rows .= $row('Sipariş', (string)(int)$o['c']);
    $rows .= $row('Ciro', $num($sale));
    $rows .= $row('Kâr', $num($profit), '%' . number_format($margin, 2, ',', '.'));

    // Finansal rapor: reklam/ceza/diğer düşülmüş gerçek net kâr
    if ($on('finance')) {
        $pp = period_profit_summary($db, $uid, 'trendyol', $from, $to);
        $rows .= $row('Net kâr (tüm giderler)', $num((float)$pp['real_profit']));
        $rows .= $row('Reklam + ceza + diğer', '-' . $num((float)$pp['extra']));
    }

    if ($on('returns')) {
        $ra = report_return_analysis($db, $uid, 'trendyol', $from, $to)['summary'];
        $rows .= $row('İade', (int)$ra['return_qty'] . ' adet', $num((float)$ra['return_sale']));
        $rows .= $row('İade kargo zararı', $num((float)$ra['return_cargo']));
    }

    if ($on('ads') && $ads > 0) {
        $rows .= $row('Reklam harcaması', $num($ads));
    }

    if ($on('alerts') && (float)$s['alert_min_margin'] > 0) {
        $below = 0;
        foreach (products_with_profit($db, $uid, 'trendyol') as $p) {
            if ($p['profit'] !== null && $p['cost'] !== null && (float)$p['cost'] > 0
                && (float)$p['margin'] < (float)$s['alert_min_margin']) $below++;
        }
        $rows .= $row('Marj uyarısı (eşik altı)', (string)$below, '%' . calc_format((float)$s['alert_min_margin']) . ' altı');
    }

    if ($on('missing_cost') && $missingCost > 0) {
        $rows .= $row('Maliyeti eksik ürün', (string)$missingCost);
    }

    $bestHtml = '';
    if ($on('best_products')) {
        $q = $db->prepare(
            "SELECT l.product_name, l.barcode, COALESCE(SUM(l.item_profit),0) p, COALESCE(SUM(l.quantity),0) q
             FROM order_lines l JOIN orders o ON o.id = l.order_id
             WHERE o.user_id = ? AND o.marketplace = 'trendyol' AND o.order_date >= ? AND o.order_date < ?
               AND LOWER(o.status) NOT IN ('cancelled','unsupplied') AND o.cost_missing = 0
             GROUP BY l.barcode ORDER BY p DESC LIMIT 3"
        );
        $q->execute([$uid, $from, $to]);
        $best = $q->fetchAll(PDO::FETCH_ASSOC);
        if ($best) {
            $bestHtml = '<p style="margin:16px 0 6px;font-weight:700">En kârlı ürünler</p><ul style="margin:0;padding-left:18px;font-size:13px">';
            foreach ($best as $b) {
                $bestHtml .= '<li>' . htmlspecialchars((string)($b['product_name'] !== '' ? $b['product_name'] : $b['barcode']), ENT_QUOTES, 'UTF-8')
                    . ' — ' . $num((float)$b['p']) . ' · ' . (int)$b['q'] . ' adet</li>';
            }
            $bestHtml .= '</ul>';
        }
    }

    $inner = '<p style="margin:0 0 10px">Merhaba, işte ' . htmlspecialchars($reportDay, ENT_QUOTES, 'UTF-8') . ' özeti:</p>'
        . '<table style="width:100%;border-collapse:collapse;font-size:14px">' . $rows . '</table>'
        . $bestHtml
        . '<p style="margin-top:14px"><a href="https://' . htmlspecialchars($_SERVER['HTTP_HOST'] ?? 'localhost', ENT_QUOTES, 'UTF-8')
        . '/panel" style="background:#B8431F;color:#fff;padding:10px 14px;border-radius:6px;text-decoration:none">Panele git</a></p>';

    $body = mail_wrap('covisca · günlük özet', $inner);
    $res = smtp_send($cfg, (string)$u['email'], 'covisca · günlük özet · ' . $reportDay, $body);
    if ($res['ok']) {
        settings_save($db, $uid, ['last_daily_mail' => $today]);
        $sent++;
        echo "gönderildi: {$u['email']}\n";
    } else {
        $failed++;
        fwrite(STDERR, "hata: {$u['email']} → " . (string)($res['error'] ?? '?') . "\n");
    }
}

echo "özet: gönderilen={$sent} atlanan={$skipped} hata={$failed}\n";
