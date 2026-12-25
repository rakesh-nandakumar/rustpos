<?php
// Draws the cases that the Rust icon renderer is compared with, using PHP's own GD.
//   php -d extension=gd migration/tools/pwa/gd-cases.php <point-filament> <testdata folder>
[, $php, $out] = $argv;
require $php.'/app/Support/Pwa/PwaIcons.php';
use App\Support\Pwa\PwaIcons;

if (! extension_loaded('gd')) { fwrite(STDERR, "run it with -d extension=gd\n"); exit(1); }

function canvas(int $w, int $h, array $rgba) {
    $im = imagecreatetruecolor($w, $h);
    imagealphablending($im, false);
    imagesavealpha($im, true);
    imagefilledrectangle($im, 0, 0, $w - 1, $h - 1, imagecolorallocatealpha($im, ...$rgba));
    imagealphablending($im, true);
    return $im;
}
function png($im): string { ob_start(); imagepng($im, null, 9); return ob_get_clean(); }
function gif($im): string { ob_start(); imagegif($im); return ob_get_clean(); }

$inputs = [];

$im = canvas(320, 90, [0, 0, 0, 127]);
imagefilledellipse($im, 45, 45, 70, 70, imagecolorallocate($im, 4, 98, 211));
imagefilledrectangle($im, 100, 30, 290, 60, imagecolorallocatealpha($im, 200, 30, 40, 50));
$inputs['wordmark.png'] = png($im);

$im = canvas(240, 240, [255, 255, 255, 0]);
imagefilledpolygon($im, [60, 40, 190, 90, 110, 200], imagecolorallocate($im, 20, 120, 60));
imagestring($im, 5, 90, 100, 'SHOP', imagecolorallocate($im, 250, 250, 250));
$inputs['padded.png'] = png($im);

$im = imagecreate(150, 100);
$clear = imagecolorallocatealpha($im, 255, 0, 255, 127);
imagecolortransparent($im, $clear);
imagefilledrectangle($im, 20, 15, 120, 80, imagecolorallocate($im, 10, 10, 10));
imagefilledellipse($im, 70, 48, 50, 40, imagecolorallocate($im, 240, 180, 0));
$inputs['palette.png'] = png($im);
$inputs['palette.gif'] = gif($im);

$im = canvas(900, 260, [0, 0, 0, 127]);
imagealphablending($im, false);
for ($x = 40; $x < 860; $x++) {
    imageline($im, $x, 30, $x, 230, imagecolorallocatealpha($im, $x % 256, 255 - ($x % 256), 128, intdiv($x, 8) % 128));
}
$inputs['gradient.png'] = png($im);

$inputs['white.png'] = png(canvas(64, 48, [255, 255, 255, 0]));

$im = canvas(9, 7, [0, 0, 0, 127]);
imagefilledrectangle($im, 2, 2, 6, 4, imagecolorallocate($im, 0, 0, 0));
$inputs['tiny.png'] = png($im);

$inputs['logo.png'] = file_get_contents($php.'/public/images/vellix-global-logo.png');

$cases = [];
$add = function (string $input, int $size, string $variant, string $background = '#ffffff', ?array $crop = null) use (&$cases, $inputs, $out) {
    $name = sprintf('%02d.png', count($cases));
    file_put_contents("$out/$name", PwaIcons::render($inputs[$input], $size, $variant, $background, $crop));
    $cases[] = compact('input', 'name', 'size', 'variant', 'background', 'crop');
};
foreach ($inputs as $name => $bytes) { file_put_contents("$out/$name", $bytes); }

$add('wordmark.png', 96, 'icon');
$add('wordmark.png', 192, 'maskable', '#0462d3');
$add('padded.png', 180, 'icon');
$add('padded.png', 96, 'maskable', '#111');
$add('palette.png', 96, 'icon', '#0462d3');
$add('palette.gif', 96, 'icon', '#0462d3');
$add('gradient.png', 192, 'icon');
$add('gradient.png', 96, 'maskable', '#222222');
$add('white.png', 96, 'icon', '#000000');
$add('tiny.png', 96, 'icon');
$add('logo.png', 180, 'icon');
$add('logo.png', 192, 'maskable');
$add('padded.png', 96, 'icon', '#ffffff', [40, 20, 120, 120]);
$add('wordmark.png', 96, 'icon', '#ffffff', [200, 40, 200, 100]);

file_put_contents("$out/cases.json", json_encode($cases, JSON_PRETTY_PRINT)."\n");
echo count($cases), " cases\n";
