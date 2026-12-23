<?php

/**
 * Writes the texts that PHP and Filament make from values, for crates/admin/tests/formats.rs.
 *
 *   php formats.php <point-filament> <crates/admin/tests/fixtures/formats.json>
 */

use Illuminate\Support\Carbon;
use Illuminate\Support\Number;
use Illuminate\Support\Str;

[, $root, $out] = $argv + [2 => ''];
require "{$root}/vendor/autoload.php";
date_default_timezone_set('Asia/Colombo');
Carbon::setLocale('en');
mt_srand(20261223);

$numbers = [0, 1, -1, 12, 999, 1000, 1234567, -1234567, 9007199254740993, 0.0, -0.0, 0.5, 1.5, 2.5, -0.5, 0.005, 0.015, 0.025, 1.005, 1.015, 2.675,
    -0.001, -0.004, -0.005, -0.006, 0.0004, 0.0005, 0.0015, 0.1 + 0.2, 1234.5, 1234.565, 99.995, 999999.995, 1e15, 1.5e15, 123456789012345.67, 1e-7, 12.3456789];
for ($i = 0; $i < 300; $i++) {
    $numbers[] = mt_rand(-100000000, 100000000) / 1000;
    $numbers[] = mt_rand(0, 9999999) / 100 * (mt_rand(0, 1000) / 1000);
}
foreach (['12.50', '-0.00', '1234.5650', '100', '0.0000', ' 7', '1e3'] as $text) {
    $numbers[] = $text;
}

$fixture = ['currencies' => [], 'money' => [], 'numeric' => []];
$codes = ['XYZ', 'usd', 'rs.', 'LKRX', ''];
foreach (ResourceBundle::create('en', 'ICUDATA-curr')->get('Currencies') as $code => $names) {
    $codes[] = $code;
}
sort($codes);
foreach ($codes as $code) {
    $fixture['currencies'][] = [$code, Number::currency(1234.5, $code, 'en'), Number::currency(-1234.5678, $code, 'en')];
}
foreach ($numbers as $number) {
    $fixture['money'][] = [$number, ...array_map(fn ($code) => Number::currency($number, $code, 'en'), ['USD', 'LKR', 'JPY', 'KWD'])];
    $fixture['numeric'][] = [$number, ...array_map(fn ($places) => Number::format($number, $places, locale: 'en'), [null, 0, 2, 4, 6])];
}

$dates = ['2026-06-15 10:00:00', '2026-06-15', '2026-01-01 00:00:00', '2024-02-29 23:59:59', '1999-12-31 12:00:01', '2026-06-15T10:00:00', '2026-06-15T04:30:00Z',
    '2026-06-15T04:30:00.123456Z', '2026-06-15T10:00:00+05:30', '2026-06-15T10:00:00.000-0400', '2026-11-01 00:05:09', '2026-06-22 13:07:00', '2026-06-03 01:00:00', '2025-12-29', '2027-01-03', '2026-06-15 10:00'];
$formats = ['M j, Y', 'M j, Y H:i:s', 'd M Y', 'd M Y, H:i', 'd M Y H:i', 'M j, Y H:i T', 'Y-m-d', 'Y-m-d H:i:s', 'D, d F y', 'l jS \o\f F Y h:i:s A', 'N w z W o t L',
    'n B g G a u v e I O P p T Z U', 'c', 'r', 'H\hi\m', '\\\\Y'];
foreach ($dates as $date) {
    foreach ($formats as $format) {
        $fixture['dates'][] = [$date, $format, Carbon::parse($date)->setTimezone('Asia/Colombo')->translatedFormat($format)];
    }
}

foreach (['2026-06-15 10:00:00', '2024-03-31 00:00:00', '2026-03-01 08:30:00'] as $now) {
    Carbon::setTestNow($now);
    $moments = array_map(fn (int $seconds) => Carbon::parse($now)->addSeconds($seconds)->format('Y-m-d H:i:s'), [
        0, -1, -2, 1, 2, -59, -60, -61, -119, -120, -3599, -3600, -7199, -7200, -86399, -86400, -172799, -172800, -604799, -604800, -1209600, 60, 3600, 86400, 604800, 2592000, 31536000,
    ]);
    for ($i = 0; $i < 60; $i++) {
        $moments[] = Carbon::parse($now)->addSeconds((int) ((mt_rand() / mt_getrandmax() - 0.8) * 10 ** mt_rand(3, 8)))->format('Y-m-d H:i:s');
        $moments[] = Carbon::parse($now)->subDays(mt_rand(20, 800))->format('Y-m-d H:i:s');
    }
    foreach ($moments as $moment) {
        $fixture['since'][] = [$now, $moment, Carbon::parse($moment)->diffForHumans()];
    }
}

foreach (['', 'Tea', 'A rather long description of a product', 'Héllo wörld with accents', '紅茶と緑茶のセット販売', "Tab\there and  spaces   ", 'exactly ten', 'trailing sp ace'] as $text) {
    foreach ([5, 10, 11, 50] as $limit) {
        $fixture['limits'][] = [$text, $limit, Str::limit($text, $limit, '...')];
    }
    foreach ([1, 3, 50] as $words) {
        $fixture['words'][] = [$text, $words, Str::words($text, $words, '...')];
    }
}

$names = ['name', 'customer.name', 'main_category_id', 'mainCategory.name', 'order.customer.first_name', 'is_active', 'SKU', 'skuCode', 'total-amount', 'items_count', 'createdAt', 'data.items.unit_cost', 'meta->colour', 'Already Spaced', 'x'];
foreach ($names as $name) {
    $words = fn ($name) => (string) $name->kebab()->replace(['-', '_'], ' ')->ucfirst();
    $fixture['labels'][] = [$name, $words(str($name)->beforeLast('.')->afterLast('.')), $words(str($name)->afterLast('.')), $words(str($name)->before('.'))];
}

file_put_contents($out, json_encode($fixture, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)."\n");
