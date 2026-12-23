<?php

/**
 * Writes PHP's own answers for crates/data/tests/php_numbers.rs: how round(), number_format(),
 * (string), json_encode() and casts treat thousands of floats. Run it with production's PHP
 * version and `precision` (8.2, 14).
 *
 *   php php-numbers.php > ../../crates/data/tests/fixtures/php_numbers.tsv
 */
ini_set('precision', '14');
ini_set('serialize_precision', '-1');
mt_srand(20261223);

$bits = fn (float $f): string => bin2hex(pack('E', $f));
$values = [0.0, -0.0, 1.0, 0.1 + 0.2, 1e14, 1e15, 1e16, 123456789012345.0, 0.0001, 0.00001, 0.00012345678901234, 1e22, 1e-10, 5e-324, 1.7976931348623157e308];
foreach ([0.005, 0.015, 0.045, 0.5, 1.005, 1.015, 1.255, 2.675, 5.055, 10.235, 99.995, 1234.565, 1000000.005, 0.285, 1.45, 4.35 * 100, 1.1 * 1.1, 0.7 + 0.1, 1.955] as $v) {
    array_push($values, $v, -$v, $v * 10, $v + 100, $v * 3, $v / 3);
}
for ($i = 0; $i < 1000; $i++) {
    $values[] = mt_rand(-100000000, 100000000) / 1000;                                   // three decimals, many ending in 5
    $values[] = mt_rand(0, 9999999) / 100 * (mt_rand(0, 1000) / 1000);                    // price times quantity
    $values[] = mt_rand(0, 9999999) / 100 * (mt_rand(0, 10000) / 100) / 100;              // a percentage of a price
    $values[] = (mt_rand(0, 9999999) / 100) / mt_rand(1, 999);                            // a unit price from a total
    $values[] = (mt_rand() / mt_getrandmax() - 0.5) * 10 ** mt_rand(-8, 18);              // any size
}
foreach ($values as $v) {
    echo implode("\t", [
        $bits($v), $bits(round($v)), $bits(round($v, 1)), $bits(round($v, 2)), $bits(round($v, 3)), $bits(round($v, 4)), $bits(round($v, 6)), $bits(round($v, -2)),
        abs($v) < 1e18 ? number_format($v, 0) : '-', abs($v) < 1e18 ? number_format($v, 2) : '-', abs($v) < 1e18 ? number_format($v, 3, ',', '.') : '-',
        (string) $v, json_encode($v),
    ]), "\n";
}
foreach (['', '0', '0.0', ' 12', '12 ', '12abc', 'abc', '1e3', '1.5e3x', '.5', '5.', '-', '+7', '-0', '0x1A', '1,234.50', "\n3", '1 2', '٣', '9999999999999999999', '1e400', '--1', '-.5e1', 'e5', '1e', '1e+', 'null', 'INF'] as $s) {
    echo implode("\t", ['s', json_encode($s), (string) (int) $s, $bits((float) $s), is_numeric($s) ? '1' : '0', empty($s) ? '1' : '0']), "\n";
}
