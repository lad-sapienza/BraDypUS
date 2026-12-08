<?php

/**
 * @copyright 2007-2026 Julian Bogdani
 * @license AGPL-3.0; see LICENSE
 */

declare(strict_types=1);

namespace Lap;

/**
 * The part of a photo a drawing shows: cropped to the rectangle around its mask, white outside the
 * mask. So a drawing carries none of the picture it does not display, and weighs much less. The stored
 * photo is not touched.
 *
 * JPEG, because every program that opens SVG reads it.
 */
final class Cutout
{
    private const QUALITY = 90;
    /** Pixels kept around the mask, so that the white never shows along the cut. */
    private const BLEED = 2;

    /**
     * @param list<list<array{0: float, 1: float}>> $mask rings, in pixels of the image
     * @return array{bytes: string, x: int, y: int, width: int, height: int}|null where the crop
     *         starts in the original image; null when the image cannot be read or the mask is outside it
     */
    public static function make(string $bytes, array $mask): ?array
    {
        $source = @imagecreatefromstring($bytes);
        if (!$source || !$mask) {
            return null;
        }
        $points = array_merge(...$mask);
        $xs = array_column($points, 0);
        $ys = array_column($points, 1);
        $x = max(0, (int) floor(min($xs)) - self::BLEED);
        $y = max(0, (int) floor(min($ys)) - self::BLEED);
        $width  = min(imagesx($source), (int) ceil(max($xs)) + self::BLEED + 1) - $x;
        $height = min(imagesy($source), (int) ceil(max($ys)) + self::BLEED + 1) - $y;
        if ($width < 1 || $height < 1) {
            return null;
        }

        $crop = imagecreatetruecolor($width, $height);
        imagefill($crop, 0, 0, (int) imagecolorallocate($crop, 255, 255, 255));
        imagecopy($crop, $source, 0, 0, $x, $y, $width, $height);

        // Painting the polygon with the picture as a tile copies what is inside it and nothing else.
        $out = imagecreatetruecolor($width, $height);
        imagefill($out, 0, 0, (int) imagecolorallocate($out, 255, 255, 255));
        imagesettile($out, $crop);
        imagesetthickness($out, self::BLEED * 2);
        foreach ($mask as $ring) {
            if (count($ring) < 3) {
                continue;
            }
            $flat = [];
            foreach ($ring as [$px, $py]) {
                $flat[] = (int) round($px - $x);
                $flat[] = (int) round($py - $y);
            }
            imagefilledpolygon($out, $flat, IMG_COLOR_TILED);
            imagepolygon($out, $flat, IMG_COLOR_TILED);
        }

        ob_start();
        $ok = imagejpeg($out, null, self::QUALITY);
        $jpeg = (string) ob_get_clean();

        return $ok && $jpeg !== '' ? ['bytes' => $jpeg, 'x' => $x, 'y' => $y, 'width' => $width, 'height' => $height] : null;
    }
}
