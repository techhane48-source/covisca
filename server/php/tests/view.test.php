<?php
declare(strict_types=1);

/*
 * covisca — görünüm yardımcıları altın testi (para/tarih/durum biçimi).
 */

require __DIR__ . '/../lib/view.php';

$passed = 0;
$failed = 0;
function check(string $label, string $actual, string $expected): void {
    global $passed, $failed;
    if ($actual === $expected) { $passed++; }
    else { $failed++; fwrite(STDERR, "  ✗ {$label}: beklenen \"{$expected}\", alınan \"{$actual}\"\n"); }
}

check('para: binlik + kuruş', view_money(1234.5), '1.234,50 ₺');
check('para: negatif', view_money(-20.156), '-20,16 ₺');
check('para: null', view_money(null), '—');
check('para: sembolsüz', view_money(0.0, false), '0,00');

check('yüzde', view_pct(17.123), '%17,12');
check('yüzde: null', view_pct(null), '—');

check('tarih', view_date('2026-12-08 02:46:00'), '8 Ara 2026');
check('tarih + saat', view_date('2026-12-08 02:46:00', true), '8 Ara 2026 · 02:46');
check('tarih: boş', view_date(null), '—');

check('durum: shipped', view_status('Shipped')[0], 'Sevk edildi');
check('durum: returned tonu', view_status('returned')[1], 'bad');
check('durum: bilinmeyen', view_status('Weird')[0], 'Weird');

check('kaçış', view_e('<b>&"'), '&lt;b&gt;&amp;&quot;');
check('bağlantı: boş parametre atılır', view_url('/panel', ['period' => '7', 'q' => '']), '/panel?period=7');

if ($failed > 0) {
    fwrite(STDERR, "{$failed} kontrol BAŞARISIZ.\n");
    exit(1);
}
echo "✔ PHP görünüm yardımcıları testi geçti: {$passed} kontrol.\n";
