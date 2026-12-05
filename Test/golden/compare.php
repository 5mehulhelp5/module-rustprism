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
 * The check outside the picture area is literal: every frame pixel of the decoded files ("frame", the
 * largest difference). A JPEG is compared after decoding, where the blocks next to the picture carry
 * the picture's rounding into the frame. For information only, three more columns split a JPEG's frame
 * by distance from the picture area: "far" is the largest difference 8 pixels or more away, "near" and
 * "near99" are the largest difference and the 99th percentile within 8 pixels (per pixel, its worst
 * channel); "differ" counts the frame pixels that differ and "reach" is how many pixels the farthest
 * of them lies from the picture area.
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

/**
 * Differences of the frame pixels (those outside the picture rectangle), each pixel by its worst channel:
 * [largest anywhere, largest `margin` pixels or more from the picture, largest nearer than that, 99th
 * percentile nearer than that, number of differing pixels, distance of the farthest differing pixel from
 * the picture].
 */
function frame(string $a, string $b, int $width, int $height, array $picture, int $margin): array
{
    [$px, $py, $pw, $ph] = $picture;
    $far = 0;
    $near = array_fill(0, 256, 0);
    $nearCount = 0;
    $differing = 0;
    $reach = 0;
    for ($y = 0; $y < $height; $y++) {
        $rowA = substr($a, $y * $width * 4, $width * 4);
        $rowB = substr($b, $y * $width * 4, $width * 4);
        $inRows = $y >= $py && $y < $py + $ph;
        $nearRows = $y >= $py - $margin && $y < $py + $ph + $margin;
        if ($rowA === $rowB && !$nearRows) {
            continue;
        }
        for ($x = 0; $x < $width; $x++) {
            if ($inRows && $x >= $px && $x < $px + $pw) {
                continue;
            }
            $difference = 0;
            for ($c = 0; $c < 4; $c++) {
                $difference = max($difference, abs(ord($rowA[$x * 4 + $c]) - ord($rowB[$x * 4 + $c])));
            }
            if ($difference > 0) {
                $differing++;
                $reach = max($reach, $px - $x, $x - ($px + $pw - 1), $py - $y, $y - ($py + $ph - 1));
            }
            if ($nearRows && $x >= $px - $margin && $x < $px + $pw + $margin) {
                $near[$difference]++;
                $nearCount++;
            } else {
                $far = max($far, $difference);
            }
        }
    }
    $nearMax = 0;
    $nearP99 = 0;
    $seen = 0;
    foreach ($near as $difference => $n) {
        if ($n > 0) {
            $nearMax = $difference;
        }
        if ($seen < 0.99 * $nearCount && $seen + $n >= 0.99 * $nearCount) {
            $nearP99 = $difference;
        }
        $seen += $n;
    }
    return [max($far, $nearMax), $far, $nearMax, $nearP99, $differing, $reach];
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
        $rows[] = [$name, '-', '-', '-', '-', '-', '-', '-', '-', '-', '-', $ours['status'] . ': ' . ($ours['reason'] ?? ''), $core['status'] === 'ok' ? 'core draws it' : 'core: ' . $core['status']];
        continue;
    }
    if ($core['status'] !== 'ok') {
        $broken++;
        $rows[] = [$name, '-', '-', '-', '-', '-', '-', '-', '-', '-', '-', 'drawn where core fails', 'FAIL'];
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
        $rows[] = [$name, "{$width}x{$height} != {$ourWidth}x{$ourHeight}", '-', '-', '-', '-', '-', '-', '-', '-', sprintf('%.2f', $ratio), $formatB, 'FAIL'];
        continue;
    }
    $picture = [$core['dst_x'], $core['dst_y'], $core['dst_width'], $core['dst_height']];
    [$mean, $p99] = inside($a, $b, $width, $picture);
    $jpeg = str_starts_with($formatA, 'jpeg');
    [$frame, $far, $near, $near99, $differing, $reach] = frame($a, $b, $width, $height, $picture, 8);
    $ok = $mean <= MEAN_LIMIT && $p99 <= P99_LIMIT && $frame === 0 && $formatA === $formatB
        && (!$jpeg || str_starts_with($formatB, 'jpeg progressive')) && $ratio >= SIZE_LOW && $ratio <= SIZE_HIGH;
    $broken += $ok ? 0 : 1;
    $meanSum += $mean;
    $meanMax = max($meanMax, $mean);
    $p99Max = max($p99Max, $p99);
    $rows[] = [$name, "{$width}x{$height}", sprintf('%.2f', $mean), (string)$p99, (string)$frame, $jpeg ? (string)$far : '-', $jpeg ? (string)$near : '-', $jpeg ? (string)$near99 : '-', $jpeg ? (string)$differing : '-', $jpeg ? (string)$reach : '-', sprintf('%.2f', $ratio), $formatB . ($formatA === $formatB ? '' : " (core: $formatA)"), $ok ? 'ok' : 'FAIL'];
}

if (!$summary) {
    array_unshift($rows, ['size', 'dimensions', 'mean', 'p99', 'frame', 'far', 'near', 'near99', 'differ', 'reach', 'bytes', 'format', 'verdict']);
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
