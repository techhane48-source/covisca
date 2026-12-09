<?php
declare(strict_types=1);

/*
 * covisca — PHP motoru altın testi.
 * shared/golden-vectors.json'daki AYNI değerleri okur; JS motoru ile PHP motorunun
 * birebir örtüştüğünü (ikisi de melontik'in rakamlarını verdiğini) kanıtlar.
 *
 * Çalıştır: php server/php/tests/engine.test.php
 */

require __DIR__ . '/../lib/engine.php';

$goldenFile = __DIR__ . '/../../../shared/golden-vectors.json';
$golden = json_decode(file_get_contents($goldenFile), true);
if (!is_array($golden)) {
    fwrite(STDERR, "golden-vectors.json okunamadı\n");
    exit(1);
}

$failed = 0;
$passed = 0;

function money(float $x): string {
    return calc_format($x);
}

function check(string $label, string $actual, string $expected): void {
    global $passed, $failed;
    if ($actual === $expected) {
        $passed++;
    } else {
        $failed++;
        fwrite(STDERR, "  ✗ {$label}: beklenen \"{$expected}\", alınan \"{$actual}\"\n");
    }
}

/* --- compute --- */
foreach ($golden['compute'] as $case) {
    $r = calc_compute($case['input']);
    foreach ($case['expect'] as $field => $expected) {
        check("{$case['id']}.{$field}", money((float)$r[$field]), $expected);
    }
}

/* --- breakEven --- */
foreach ($golden['breakEven'] as $case) {
    $r = calc_break_even($case['input']);
    check($case['id'] . '.price', money((float)$r['price']), $case['expect']['price']);
    check($case['id'] . '.discountPct', money((float)$r['discountPct']), $case['expect']['discountPct']);
}

/* --- solvePrice --- */
foreach ($golden['solvePrice'] as $case) {
    $r = calc_solve_price($case['input'], $case['opts']);
    check($case['id'] . '.price', money((float)$r['price']), $case['expect']['price']);
}

/* --- discount --- */
foreach ($golden['discount'] as $case) {
    $r = calc_discount($case['input'], (float)$case['discount']);
    foreach ($case['expect'] as $field => $expected) {
        check($case['id'] . '.' . $field, money((float)$r[$field]), $expected);
    }
}

/* --- category rates --- */
foreach ($golden['categories'] as $c) {
    check("cat.{$c['id']}.trendyol", (string)calc_category_rate($c['id'], 'trendyol'), (string)$c['trendyol']);
    check("cat.{$c['id']}.hepsiburada", (string)calc_category_rate($c['id'], 'hepsiburada'), (string)$c['hepsiburada']);
}

/* --- biçimlendirme + tutarlılık --- */
check('format 1234.5', calc_format(1234.5), '1.234,50');
check('format -47.849', money(-47.849), '-47,85');
check('format 80.00156', money(80.00156), '80,00');
{
    $a = calc_solve_price($golden['breakEven'][0]['input'], ['profit' => 0]);
    $b = calc_break_even($golden['breakEven'][0]['input']);
    check('solvePrice(0)==breakEven', money((float)$a['price']), money((float)$b['price']));
}

if ($failed > 0) {
    fwrite(STDERR, "{$failed} kontrol BAŞARISIZ.\n");
    exit(1);
}
echo "✔ PHP motoru altın testi geçti: {$passed} kontrol.\n";
