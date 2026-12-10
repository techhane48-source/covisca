<?php
declare(strict_types=1);


if (PHP_SAPI !== 'cli') { http_response_code(403); exit("Bu betik yalnızca komut satırından çalıştırılabilir.\n"); }
/*
 * covisca — dönem raporu (gerçek net kâr). Kullanım:
 *   php report-period.php <id|email> <baslangic Y-m-d> <bitis Y-m-d>   (bitis dahil)
 * Örn:
 *   php report-period.php 3 2026-11-30 2026-12-07
 */

require __DIR__ . '/lib/crypto.php';
require __DIR__ . '/lib/db.php';
require __DIR__ . '/lib/finance.php';
require __DIR__ . '/lib/engine.php';

$ref = $argv[1] ?? '';
$fromD = $argv[2] ?? '';
$toD = $argv[3] ?? '';
if ($ref === '' || $fromD === '' || $toD === '') {
    fwrite(STDERR, "Kullanım: php report-period.php <id|email> <Y-m-d> <Y-m-d>\n");
    exit(2);
}

$db = covisca_db();
covisca_migrate($db);

if (preg_match('/^\d+$/', $ref)) {
    $st = $db->prepare('SELECT id, email FROM users WHERE id = ?');
    $st->execute([(int)$ref]);
} else {
    $st = $db->prepare('SELECT id, email FROM users WHERE email = ?');
    $st->execute([$ref]);
}
$u = $st->fetch(PDO::FETCH_ASSOC);
if (!$u) { fwrite(STDERR, "Kullanıcı yok: {$ref}\n"); exit(1); }
$uid = (int)$u['id'];

$from = $fromD . ' 00:00:00';
$to = date('Y-m-d', strtotime($toD . ' +1 day')) . ' 00:00:00';

$pp = period_profit_summary($db, $uid, 'trendyol', $from, $to);
$o = $pp['orders'];

echo "DÖNEM: {$fromD} → {$toD}  (kullanıcı {$uid})\n";
printf("Sipariş: %d · Ciro: %s ₺\n", $o['count'], calc_format($o['sale']));
printf("Maliyet: %s · Komisyon: %s · Kargo: %s · Hizmet: %s · NetKDV: %s · Stopaj: %s\n",
    calc_format($o['cost']), calc_format($o['commission']), calc_format($o['cargo']),
    calc_format($o['service_fee']), calc_format($o['net_kdv']), calc_format($o['stopaj']));
printf("İşlem neti (reklam/ceza hariç): %s ₺\n", calc_format($o['profit']));
printf("Reklam: %s · Ceza: %s · Diğer: %s → toplam gider: %s ₺\n",
    calc_format($pp['ads']), calc_format($pp['penalty']), calc_format($pp['other']), calc_format($pp['extra']));
printf("GERÇEK NET KÂR: %s ₺ (marj %%%s) · tahmini komisyonlu sipariş: %d\n",
    calc_format($pp['real_profit']), calc_format($pp['real_margin']), $pp['commission_estimated']);

echo "\nKalem dökümü (dönemde düşülenler):\n";
$st = $db->prepare(
    "SELECT transaction_type, COUNT(*) n, COALESCE(SUM(debt),0) d
     FROM finance_items
     WHERE user_id=? AND marketplace='trendyol' AND transaction_date >= ? AND transaction_date < ?
       AND bucket IS NOT NULL
     GROUP BY transaction_type ORDER BY d DESC"
);
[$finFrom, $finTo] = finance_utc_bounds($from, $to);
$st->execute([$uid, $finFrom, $finTo]);
foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
    printf("  %-32s n=%-3d %s ₺\n", $r['transaction_type'], $r['n'], calc_format((float)$r['d']));
}
