<?php

declare(strict_types=1);

/** Look for FFmpeg testsrc2's six vertical bands at their actual positions.
 * A stale screenshot of the blue app controls must not count as decoded video.
 */
function testPattern(string $image, ?array $rect = null): ?array
{
    $crop = [];
    if ($rect) {
        [$x, $y, $right, $bottom] = $rect;
        [$w, $h] = getimagesize($image);
        $width = $right - $x;
        $height = $bottom - $y;
        if ($x < 0 || $y < 0 || $right > $w || $bottom > $h || $width <= 60 || $width > $w * .8
            || $height <= 30 || $height > $h * .4) return null;
        $crop = ['-crop', "{$width}x{$height}+$x+$y", '+repage'];
    }
    $pixels = output(['magick', $image, ...$crop, '-resize', '60x100!', '-depth', '8', 'rgb:-']);
    ensure(strlen($pixels) === 60 * 100 * 3, 'Invalid frame');
    $bands = [4, 2, 6, 1, 5, 3]; // red, green, yellow, blue, magenta, cyan
    $counts = array_fill(0, 6, 0);
    for ($i = 0; $i < strlen($pixels); $i += 3) {
        $index = intdiv(intdiv($i, 3) % 60, 10);
        $rgb = [ord($pixels[$i]), ord($pixels[$i+1]), ord($pixels[$i+2])];
        if (max($rgb) - min($rgb) < 110) continue;
        $mask = ($rgb[0] > 145 ? 4 : 0) | ($rgb[1] > 145 ? 2 : 0) | ($rgb[2] > 145 ? 1 : 0);
        if ($mask === $bands[$index]) ++$counts[$index];
    }
    if (min($counts) < 45 || array_sum($counts) < 440) return null;
    return ['image' => basename($image), 'sha256' => hash_file('sha256', $image),
        'colorSamples' => array_sum($counts), 'bands' => $counts, 'rect' => $rect];
}
