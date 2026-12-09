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
require_once __DIR__ . '/lib/mailer.php';

date_default_timezone_set('Europe/Istanbul');

$force = in_array('--force', $argv, true);
$onlyUser = 0;
foreach ($argv as $a) {
    if (preg_match('/^--user=(\d+)$/', $a, $m)) $onlyUser = (int)$m[1];
}

$db = covisca_db();
$today = date('Y-m-d');
$from = $today . ' 00:00:00';
$to = date('Y-m-d', strtotime($today . ' +1 day')) . ' 00:00:00';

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

    // Günün özeti (maliyeti tam siparişler ciroya girer, iptal hariç)
    $q = $db->prepare(
        "SELECT COUNT(*) c, COALESCE(SUM(sale),0) sale, COALESCE(SUM(cost),0) cost,
                COALESCE(SUM(profit),0) profit, COALESCE(SUM(return_count),0) ret
         FROM orders WHERE user_id = ? AND marketplace = 'trendyol' AND order_date >= ? AND order_date < ?
           AND LOWER(status) NOT IN ('cancelled','unsupplied') AND cost_missing = 0"
    );
    $q->execute([$uid, $from, $to]);
    $o = $q->fetch(PDO::FETCH_ASSOC) ?: ['c' => 0, 'sale' => 0, 'cost' => 0, 'profit' => 0, 'ret' => 0];

    $q = $db->prepare('SELECT COUNT(*) c FROM products WHERE user_id = ? AND (cost IS NULL OR cost <= 0)');
    $q->execute([$uid]);
    $missingCost = (int)$q->fetchColumn();

    $q = $db->prepare("SELECT COALESCE(SUM(debt),0) d FROM finance_items
        WHERE user_id = ? AND bucket = 'ads' AND transaction_date >= ? AND transaction_date < ?");
    [$finFrom, $finTo] = finance_utc_bounds($from, $to);
    $q->execute([$uid, $finFrom, $finTo]);
    $ads = (float)$q->fetchColumn();

    $profit = (float)$o['profit'];
    $sale = (float)$o['sale'];
    $margin = $sale > 0 ? $profit / $sale * 100 : 0.0;

    $num = static fn(float $v): string => number_format($v, 2, ',', '.') . ' ₺';
    $inner = '<p style="margin:0 0 10px">Merhaba, işte bugünün özeti (' . htmlspecialchars($today, ENT_QUOTES, 'UTF-8') . '):</p>'
        . '<table style="width:100%;border-collapse:collapse;font-size:14px">'
        . '<tr><td style="padding:6px 0">Sipariş</td><td style="text-align:right"><strong>' . (int)$o['c'] . '</strong></td></tr>'
        . '<tr><td style="padding:6px 0">Ciro</td><td style="text-align:right"><strong>' . $num($sale) . '</strong></td></tr>'
        . '<tr><td style="padding:6px 0">Kâr</td><td style="text-align:right"><strong>' . $num($profit) . '</strong> (%' . number_format($margin, 2, ',', '.') . ')</td></tr>'
        . '<tr><td style="padding:6px 0">İade adedi</td><td style="text-align:right">' . (int)$o['ret'] . '</td></tr>'
        . '<tr><td style="padding:6px 0">Reklam harcaması</td><td style="text-align:right">' . $num($ads) . '</td></tr>'
        . '<tr><td style="padding:6px 0">Maliyeti eksik ürün</td><td style="text-align:right">' . $missingCost . '</td></tr>'
        . '</table>'
        . '<p style="margin-top:14px"><a href="https://' . htmlspecialchars($_SERVER['HTTP_HOST'] ?? 'localhost', ENT_QUOTES, 'UTF-8')
        . '/panel" style="background:#B8431F;color:#fff;padding:10px 14px;border-radius:6px;text-decoration:none">Panele git</a></p>';

    $body = mail_wrap('covisca · günlük özet', $inner);
    $res = smtp_send($cfg, (string)$u['email'], 'covisca · günlük özet · ' . $today, $body);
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
