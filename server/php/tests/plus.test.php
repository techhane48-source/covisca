<?php
declare(strict_types=1);

/* covisca — Plus seçilebilir fiyat testi: fiyat, üst limiti aşamaz. */

require __DIR__ . '/../lib/crypto.php';
require __DIR__ . '/../lib/db.php';
require __DIR__ . '/../lib/csv.php';
require __DIR__ . '/../lib/plus.php';

$passed = 0;
$failed = 0;
function check(string $label, string $actual, string $expected): void {
    global $passed, $failed;
    if ($actual === $expected) { $passed++; }
    else { $failed++; fwrite(STDERR, "  ✗ {$label}: beklenen \"{$expected}\", alınan \"{$actual}\"\n"); }
}
function fmt(?float $v): string { return $v === null ? 'null' : number_format($v, 2, '.', ''); }

check('limit altı → mevcut fiyat', fmt(plus_candidate_price(['plus_shown_price' => 806.82, 'plus_cap' => 811.24])), '806.82');
check('limit üstü → üst limit', fmt(plus_candidate_price(['plus_shown_price' => 680.12, 'plus_cap' => 582.63])), '582.63');
check('limit eşit → aynı', fmt(plus_candidate_price(['plus_shown_price' => 500.0, 'plus_cap' => 500.0])), '500.00');
check('sadece cap', fmt(plus_candidate_price(['plus_shown_price' => null, 'plus_cap' => 500.0])), '500.00');
check('sadece mevcut', fmt(plus_candidate_price(['plus_shown_price' => 500.0, 'plus_cap' => null])), '500.00');
check('ikisi de yok', fmt(plus_candidate_price(['plus_shown_price' => null, 'plus_cap' => null])), 'null');

if ($failed > 0) {
    fwrite(STDERR, "{$failed} kontrol BAŞARISIZ.\n");
    exit(1);
}
echo "✔ PHP plus komisyon testi geçti: {$passed} kontrol.\n";
