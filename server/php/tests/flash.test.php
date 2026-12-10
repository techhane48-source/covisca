<?php
declare(strict_types=1);

/* covisca — Flash Excel tür eşlemesi testi (L sütunu). */

require __DIR__ . '/../lib/crypto.php';
require __DIR__ . '/../lib/db.php';
require __DIR__ . '/../lib/csv.php';
require __DIR__ . '/../lib/flash.php';

$passed = 0;
$failed = 0;
function check(string $label, string $actual, string $expected): void {
    global $passed, $failed;
    if ($actual === $expected) { $passed++; }
    else { $failed++; fwrite(STDERR, "  ✗ {$label}: beklenen \"{$expected}\", alınan \"{$actual}\"\n"); }
}

check('24h türü', flash_type_label('24h'), '24 Saat');
check('3h türü', flash_type_label('3h'), '3 Saat');
check('manuel türü', flash_type_label('manual'), 'Senin Belirlediğin Flaş Fiyatı');
check('boş → manuel', flash_type_label(''), 'Senin Belirlediğin Flaş Fiyatı');
check('bilinmeyen → manuel', flash_type_label('xyz'), 'Senin Belirlediğin Flaş Fiyatı');

if ($failed > 0) {
    fwrite(STDERR, "{$failed} kontrol BAŞARISIZ.\n");
    exit(1);
}
echo "✔ PHP flash tür testi geçti: {$passed} kontrol.\n";
