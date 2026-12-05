<?php
/**
 * Compares the pictures of both sides against fixed limits and prints one row per size.
 *
 * usage: compare.php <gd-results.json> <rust-results.json> [--summary]
 * Exit status 1 when any size breaks a limit.
 *
 * Limits: same dimensions; every pixel outside the picture area equal; inside it, per channel, mean
 * absolute difference at most 2 and 99th percentile at most 16 (of 255); JPEG progressive with the same
 * chroma sampling; PNG with the same colour type and interlacing; file size from -40 % to +15 %.
 * A size the Rust side refuses is listed and not compared: the caller draws it with its own image code.
 *
 * The check outside the picture area is literal: every frame pixel of the decoded files. A JPEG is
 * compared after decoding, where the blocks that hold both picture and frame carry the picture's
 * rounding into the frame; the column "far" shows, for information only, the largest difference in
 * frame pixels of 16 x 16 blocks that hold no picture pixel.
 */
declare(strict_types=1);

const MEAN_LIMIT = 2.0;
const P99_LIMIT = 16;
const SIZE_LOW = 0.60;
const SIZE_HIGH = 1.15;

function pixels(string $file): array
{
    $image = new \Imagick($file);
    $width = $image->getImageWidth();
    $height = $image->getImageHeight();
    $image->setImageAlphaChannel(\Imagick::ALPHACHANNEL_SET);
    $image->setImageFormat('rgba');
    $image->setImageDepth(8);
    return [$width, $height, $image->getImageBlob()];
}

/** Frame type and sampling factors of a JPEG, or bit depth, colour type and interlacing of a PNG. */
function format(string $file): string
{
    $data = (string)file_get_contents($file);
    if (str_starts_with($data, "\x89PNG")) {
        return sprintf('png depth %d type %d %s', ord($data[24]), ord($data[25]), ord($data[28]) ? 'interlaced' : 'plain');
    }
    for ($at = 2; $at + 4 < strlen($data);) {
        $marker = ord($data[$at + 1]);
        $length = unpack('n', substr($data, $at + 2, 2))[1];
        if ($marker >= 0xC0 && $marker <= 0xC2) {
            $sampling = [];
            for ($c = 0; $c < ord($data[$at + 9]); $c++) {
                $sampling[] = sprintf('%02x', ord($data[$at + 11 + $c * 3]));
            }
            return ($marker === 0xC2 ? 'jpeg progressive ' : 'jpeg sequential ') . implode('/', $sampling);
        }
        $at += 2 + $length;
    }
    return 'unknown';
}

/** Per channel: mean and 99th percentile of the absolute difference over a rectangle; the worst channel. */
function inside(string $a, string $b, int $width, array $rect): array
{
    [$x0, $y0, $w, $h] = $rect;
    $histograms = array_fill(0, 4, array_fill(0, 256, 0));
    for ($y = $y0; $y < $y0 + $h; $y++) {
        $rowA = unpack('C*', substr($a, ($y * $width + $x0) * 4, $w * 4));
        $rowB = unpack('C*', substr($b, ($y * $width + $x0) * 4, $w * 4));
        foreach ($rowA as $i => $value) {
            $histograms[($i - 1) & 3][abs($value - $rowB[$i])]++;
        }
    }
    $count = $w * $h;
    $worstMean = 0.0;
    $worstP99 = 0;
    foreach ($histograms as $histogram) {
        $sum = 0;
        $seen = 0;
        $p99 = null;
        foreach ($histogram as $difference => $n) {
            $sum += $difference * $n;
            $seen += $n;
            if ($p99 === null && $seen >= 0.99 * $count) {
                $p99 = $difference;
            }
        }
        $worstMean = max($worstMean, $sum / $count);
        $worstP99 = max($worstP99, (int)$p99);
    }
    return [$worstMean, $worstP99];
}

/** Largest difference, over all channels, of the pixels outside the rectangle `keep`. */
function outside(string $a, string $b, int $width, int $height, array $keep): int
{
    $max = 0;
    for ($y = 0; $y < $height; $y++) {
        $rowA = substr($a, $y * $width * 4, $width * 4);
        $rowB = substr($b, $y * $width * 4, $width * 4);
        if ($rowA === $rowB) {
            continue;
        }
        for ($x = 0; $x < $width; $x++) {
            if ($x >= $keep[0] && $x < $keep[0] + $keep[2] && $y >= $keep[1] && $y < $keep[1] + $keep[3]) {
                continue;
            }
            for ($c = 0; $c < 4; $c++) {
                $max = max($max, abs(ord($rowA[$x * 4 + $c]) - ord($rowB[$x * 4 + $c])));
            }
        }
    }
    return $max;
}

$gd = json_decode((string)file_get_contents($argv[1]), true, 16, JSON_THROW_ON_ERROR)['results'];
$rust = json_decode((string)file_get_contents($argv[2]), true, 16, JSON_THROW_ON_ERROR)['results'];
$summary = ($argv[3] ?? '') === '--summary';
if (count($gd) !== count($rust)) {
    fwrite(STDERR, "the two sides have different numbers of results\n");
    exit(1);
}

$rows = [];
$broken = 0;
$compared = 0;
$refused = 0;
$meanSum = 0.0;
$meanMax = 0.0;
$p99Max = 0;
foreach ($gd as $i => $core) {
    $ours = $rust[$i];
    $name = basename($core['target']);
    if ($ours['status'] !== 'ok') {
        $refused++;
        $rows[] = [$name, '-', '-', '-', '-', '-', '-', $ours['status'] . ': ' . ($ours['reason'] ?? ''), $core['status'] === 'ok' ? 'core draws it' : 'core: ' . $core['status']];
        continue;
    }
    if ($core['status'] !== 'ok') {
        $broken++;
        $rows[] = [$name, '-', '-', '-', '-', '-', '-', 'drawn where core fails', 'FAIL'];
        continue;
    }
    $compared++;
    [$width, $height, $a] = pixels($core['target']);
    [$ourWidth, $ourHeight, $b] = pixels($ours['target']);
    $formatA = format($core['target']);
    $formatB = format($ours['target']);
    $ratio = filesize($ours['target']) / filesize($core['target']);
    if ([$width, $height] !== [$ourWidth, $ourHeight]) {
        $broken++;
        $rows[] = [$name, "{$width}x{$height} != {$ourWidth}x{$ourHeight}", '-', '-', '-', '-', sprintf('%.2f', $ratio), $formatB, 'FAIL'];
        continue;
    }
    $picture = [$core['dst_x'], $core['dst_y'], $core['dst_width'], $core['dst_height']];
    [$mean, $p99] = inside($a, $b, $width, $picture);
    $jpeg = str_starts_with($formatA, 'jpeg');
    $blocks = $picture;
    if ($jpeg) {
        $left = intdiv($picture[0], 16) * 16;
        $top = intdiv($picture[1], 16) * 16;
        $blocks = [$left, $top, intdiv($picture[0] + $picture[2] + 15, 16) * 16 - $left, intdiv($picture[1] + $picture[3] + 15, 16) * 16 - $top];
    }
    $frame = outside($a, $b, $width, $height, $picture);
    $far = $jpeg ? outside($a, $b, $width, $height, $blocks) : $frame;
    $ok = $mean <= MEAN_LIMIT && $p99 <= P99_LIMIT && $frame === 0 && $formatA === $formatB
        && (!$jpeg || str_starts_with($formatB, 'jpeg progressive')) && $ratio >= SIZE_LOW && $ratio <= SIZE_HIGH;
    $broken += $ok ? 0 : 1;
    $meanSum += $mean;
    $meanMax = max($meanMax, $mean);
    $p99Max = max($p99Max, $p99);
    $rows[] = [$name, "{$width}x{$height}", sprintf('%.2f', $mean), (string)$p99, (string)$frame, $jpeg ? (string)$far : '-', sprintf('%.2f', $ratio), $formatB . ($formatA === $formatB ? '' : " (core: $formatA)"), $ok ? 'ok' : 'FAIL'];
}

if (!$summary) {
    array_unshift($rows, ['size', 'dimensions', 'mean', 'p99', 'frame', 'far', 'bytes', 'format', 'verdict']);
    $widths = [];
    foreach ($rows as $row) {
        foreach ($row as $c => $cell) {
            $widths[$c] = max($widths[$c] ?? 0, strlen($cell));
        }
    }
    foreach ($rows as $row) {
        echo rtrim(implode('  ', array_map(static fn ($cell, $c) => str_pad($cell, $widths[$c]), $row, array_keys($row)))), "\n";
    }
}
printf(
    "compared %d, refused %d, broken %d; mean of means %.3f, worst mean %.2f, worst p99 %d\n",
    $compared,
    $refused,
    $broken,
    $compared ? $meanSum / $compared : 0,
    $meanMax,
    $p99Max
);
exit($broken ? 1 : 0);
