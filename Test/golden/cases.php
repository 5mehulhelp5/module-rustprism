<?php
/**
 * Makes the generated originals and the two job lists (same sizes, one target folder per side).
 *
 * usage: cases.php <work-dir>     photos already fetched into <work-dir>/photos are added as originals
 */
declare(strict_types=1);

$work = rtrim($argv[1] ?? '', '/');
$src = $work . '/src';
is_dir($src) || mkdir($src, 0775, true);

/** A picture with the traits of a photograph: smooth colour fields, hard edges, lettering, grain. */
function photo(int $width, int $height, int $seed): \GdImage
{
    mt_srand($seed);
    $small = imagecreatetruecolor(intdiv($width, 40) + 2, intdiv($height, 40) + 2);
    for ($y = 0; $y < imagesy($small); $y++) {
        for ($x = 0; $x < imagesx($small); $x++) {
            imagesetpixel($small, $x, $y, (mt_rand(20, 235) << 16) | (mt_rand(20, 235) << 8) | mt_rand(20, 235));
        }
    }
    $image = imagescale($small, $width, $height, IMG_BICUBIC);
    imageantialias($image, true);
    for ($i = 0; $i < 60; $i++) {
        $colour = imagecolorallocate($image, mt_rand(0, 255), mt_rand(0, 255), mt_rand(0, 255));
        $x = mt_rand(0, $width);
        $y = mt_rand(0, $height);
        switch ($i % 4) {
            case 0:
                imagefilledellipse($image, $x, $y, mt_rand(4, 4 + intdiv($width, 6)), mt_rand(4, 4 + intdiv($height, 6)), $colour);
                break;
            case 1:
                imageline($image, $x, $y, mt_rand(0, $width), mt_rand(0, $height), $colour);
                break;
            case 2:
                imagefilledrectangle($image, $x, $y, $x + mt_rand(4, 4 + intdiv($width, 10)), $y + mt_rand(4, 4 + intdiv($height, 10)), $colour);
                break;
            default:
                imagestring($image, 5, $x, $y, 'Resize 0123456789 abcdefg', $colour);
        }
    }
    for ($y = 0; $y < $height; $y++) {
        for ($x = 0; $x < $width; $x++) {
            $c = imagecolorat($image, $x, $y);
            $r = max(0, min(255, (($c >> 16) & 255) + mt_rand(-10, 10)));
            $g = max(0, min(255, (($c >> 8) & 255) + mt_rand(-10, 10)));
            $b = max(0, min(255, ($c & 255) + mt_rand(-10, 10)));
            imagesetpixel($image, $x, $y, ($r << 16) | ($g << 8) | $b);
        }
    }
    return $image;
}

/** An object on white, as a catalog picture: a shaded body, a label, thin lines. */
function product(int $size): \GdImage
{
    $image = imagecreatetruecolor($size, $size);
    imagefill($image, 0, 0, 0xFFFFFF);
    $half = $size / 2;
    $radius = $size * 0.38;
    for ($y = 0; $y < $size; $y++) {
        for ($x = 0; $x < $size; $x++) {
            $d = sqrt(($x - $half) ** 2 + (($y - $half) * 1.2) ** 2) / $radius;
            if ($d < 1) {
                $shade = (int)(230 - 150 * $d * $d + 20 * sin($x / 9) * cos($y / 13));
                imagesetpixel($image, $x, $y, (max(0, min(255, $shade)) << 16) | (max(0, min(255, $shade - 40)) << 8) | 60);
            }
        }
    }
    imagefilledrectangle($image, (int)($half - 200), (int)($half - 40), (int)($half + 200), (int)($half + 40), 0xF8F8F0);
    for ($i = 0; $i < 4; $i++) {
        imagestring($image, 5, (int)($half - 180), (int)($half - 32 + $i * 16), 'Catalog item 12345 / 67890', 0x202020);
    }
    for ($i = 0; $i < 20; $i++) {
        imageline($image, 40 + $i * 7, $size - 60, 300 + $i * 7, $size - 30, 0x3060C0);
    }
    return $image;
}

/** Soft-edged see-through shapes on a fully transparent ground, with one opaque block. */
function glass(int $width, int $height): \GdImage
{
    $image = imagecreatetruecolor($width, $height);
    imagealphablending($image, false);
    imagesavealpha($image, true);
    $blobs = [[0.3, 0.4, 0.35, 220, 40, 40], [0.65, 0.55, 0.4, 30, 120, 230], [0.5, 0.25, 0.2, 40, 200, 90]];
    for ($y = 0; $y < $height; $y++) {
        for ($x = 0; $x < $width; $x++) {
            $r = $g = $b = $opacity = 0.0;
            foreach ($blobs as [$cx, $cy, $reach, $br, $bg, $bb]) {
                $d = sqrt(($x / $width - $cx) ** 2 + ($y / $height - $cy) ** 2) / $reach;
                $o = max(0.0, 1 - $d);
                $r += $br * $o;
                $g += $bg * $o;
                $b += $bb * $o;
                $opacity += $o;
            }
            $alpha = 127 - (int)round(127 * min(1.0, $opacity));
            $n = max($opacity, 0.0001);
            imagesetpixel($image, $x, $y, ($alpha << 24) | ((int)min(255, $r / $n) << 16) | ((int)min(255, $g / $n) << 8) | (int)min(255, $b / $n));
        }
    }
    imagefilledrectangle($image, (int)($width * 0.75), (int)($height * 0.75), $width - 20, $height - 20, 0x00F0C020);
    imagestring($image, 5, 30, 30, 'see-through 0123456789', 0x00101010);
    return $image;
}

function chunk(string $type, string $data): string
{
    return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
}

/** An 8-bit greyscale PNG, with an alpha channel when asked, written by hand. */
function greyPng(int $width, int $height, bool $alpha): string
{
    $rows = '';
    for ($y = 0; $y < $height; $y++) {
        $rows .= "\0";
        for ($x = 0; $x < $width; $x++) {
            $rows .= chr((int)(127 + 120 * sin($x / 11) * cos($y / 7)));
            if ($alpha) {
                $rows .= chr((int)min(255, 2 * 255 * min($x, $width - $x) / $width));
            }
        }
    }
    return "\x89PNG\r\n\x1a\n" . chunk('IHDR', pack('NNCCCCC', $width, $height, 8, $alpha ? 4 : 0, 0, 0, 0))
        . chunk('IDAT', gzcompress($rows, 9)) . chunk('IEND', '');
}

/** A minimal display profile: enough to tag a file, never applied by either side. */
function profile(): string
{
    $header = pack('N', 132) . 'none' . pack('N', 0x04300000) . 'mntrRGB XYZ ' . str_repeat("\0", 12) . 'acsp' . str_repeat("\0", 28)
        . pack('NNN', 0x0000F6D6, 0x00010000, 0x0000D32D) . str_repeat("\0", 48);
    return $header . pack('N', 0);
}

function jpegWithSegment(string $jpeg, int $marker, string $payload): string
{
    return substr($jpeg, 0, 2) . "\xFF" . chr($marker) . pack('n', strlen($payload) + 2) . $payload . substr($jpeg, 2);
}

function jpegBytes(\GdImage $image, int $quality, bool $progressive = false): string
{
    imageinterlace($image, $progressive);
    ob_start();
    imagejpeg($image, null, $quality);
    return (string)ob_get_clean();
}

function pngBytes(\GdImage $image): string
{
    ob_start();
    imagepng($image);
    return (string)ob_get_clean();
}

$write = static function (string $name, string $bytes) use ($src): void {
    file_put_contents($src . '/' . $name, $bytes);
};

$write('landscape.jpg', jpegBytes(photo(2000, 1500, 11), 92));
$write('portrait.jpg', jpegBytes(photo(1200, 1800, 12), 92));
$write('progressive.jpg', jpegBytes(photo(900, 600, 13), 85, true));
$write('tiny.jpg', jpegBytes(photo(40, 30, 14), 95));
$write('product.png', pngBytes(product(1600)));
$write('glass.png', pngBytes(glass(800, 600)));
$write('tiny-glass.png', pngBytes(glass(30, 40)));
$write('grey.png', greyPng(300, 200, false));
$write('grey-alpha.png', greyPng(300, 200, true));

$rotated = jpegBytes(photo(600, 400, 15), 90);
$exif = "Exif\0\0MM\0*" . pack('N', 8) . pack('n', 1) . pack('nnNnn', 0x0112, 3, 1, 6, 0) . pack('N', 0);
$write('exif-rotated.jpg', jpegWithSegment($rotated, 0xE1, $exif));
$write('profile.jpg', jpegWithSegment(jpegBytes(photo(600, 400, 16), 90), 0xE2, "ICC_PROFILE\0\x01\x01" . profile()));
$tagged = pngBytes(photo(500, 375, 17));
$write('profile.png', substr($tagged, 0, 33) . chunk('gAMA', pack('N', 45455)) . chunk('iCCP', "display\0\0" . gzcompress(profile())) . substr($tagged, 33));

$grey = new \Imagick();
$grey->readImageBlob(jpegBytes(photo(640, 480, 18), 90));
$grey->transformImageColorspace(\Imagick::COLORSPACE_GRAY);
$grey->setImageType(\Imagick::IMGTYPE_GRAYSCALE);
$grey->setImageFormat('jpeg');
$grey->setImageCompressionQuality(90);
$write('grey.jpg', $grey->getImageBlob());

$cmyk = new \Imagick();
$cmyk->readImageBlob(jpegBytes(photo(320, 240, 19), 90));
$cmyk->transformImageColorspace(\Imagick::COLORSPACE_CMYK);
$cmyk->setImageFormat('jpeg');
$write('cmyk.jpg', $cmyk->getImageBlob());

$palette = imagecreatetruecolor(200, 150);
imagecopyresampled($palette, photo(400, 300, 20), 0, 0, 0, 0, 200, 150, 400, 300);
imagetruecolortopalette($palette, false, 64);
$write('palette.png', pngBytes($palette));

foreach (glob($work . '/photos/*.jpg') ?: [] as $fetched) {
    copy($fetched, $src . '/fetched-' . basename($fetched));
}

/** Rule sets: [width, height, keep aspect ratio, keep frame, keep transparency, constrain only, background, quality]. */
$rules = [
    'thumb' => [240, 300, true, true, true, true, [255, 255, 255], 80],
    'small' => [75, 75, true, true, true, true, [255, 255, 255], 80],
    'colour' => [300, 300, true, true, true, true, [200, 30, 60], 80],
    'noframe' => [700, 560, true, false, true, true, [255, 255, 255], 100],
    'large' => [1200, 1200, true, true, true, true, [255, 255, 255], 100],
    'enlarge' => [265, 265, true, true, true, false, [255, 255, 255], 80],
    'stretch' => [200, 100, false, true, true, true, [255, 255, 255], 80],
    'flat' => [300, 300, true, true, false, true, [240, 240, 200], 80],
];
$photoRules = ['thumb', 'small', 'colour', 'noframe', 'large'];
$plan = [
    'landscape.jpg' => [...$photoRules, 'stretch'],
    'portrait.jpg' => $photoRules,
    'progressive.jpg' => ['thumb', 'noframe'],
    'tiny.jpg' => ['thumb', 'colour', 'enlarge'],
    'product.png' => ['thumb', 'colour', 'large', 'flat'],
    'glass.png' => ['thumb', 'colour', 'noframe', 'large', 'flat', 'stretch'],
    'tiny-glass.png' => ['thumb', 'enlarge', 'flat'],
    'grey.png' => ['thumb', 'flat'],
    'grey-alpha.png' => ['thumb', 'flat'],
    'grey.jpg' => ['thumb', 'noframe'],
    'exif-rotated.jpg' => ['thumb', 'noframe'],
    'profile.jpg' => ['thumb', 'noframe'],
    'profile.png' => ['thumb', 'noframe'],
    'cmyk.jpg' => ['thumb'],
    'palette.png' => ['thumb'],
];
foreach (glob($src . '/fetched-*.jpg') ?: [] as $fetched) {
    $plan[basename($fetched)] = $photoRules;
}

foreach (['gd', 'rust'] as $side) {
    is_dir("$work/out/$side") || mkdir("$work/out/$side", 0775, true);
    $jobs = [];
    foreach ($plan as $name => $ruleNames) {
        $sizes = [];
        foreach ($ruleNames as $ruleName) {
            [$width, $height, $aspect, $frame, $transparency, $constrain, $background, $quality] = $rules[$ruleName];
            $sizes[] = [
                'target' => "$work/out/$side/" . pathinfo($name, PATHINFO_FILENAME) . ".$ruleName." . pathinfo($name, PATHINFO_EXTENSION),
                'width' => $width, 'height' => $height, 'keep_aspect_ratio' => $aspect, 'keep_frame' => $frame,
                'keep_transparency' => $transparency, 'constrain_only' => $constrain, 'background' => $background,
                'quality' => $quality,
            ];
        }
        $jobs[] = ['source' => "$src/$name", 'sizes' => $sizes];
    }
    file_put_contents("$work/jobs-$side.json", json_encode(['jobs' => $jobs]));
}
echo count($plan), " originals, ", array_sum(array_map('count', $plan)), " sizes\n";
