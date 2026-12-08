<?php

/**
 * @copyright 2007-2026 Julian Bogdani
 * @license AGPL-3.0; see LICENSE
 */

declare(strict_types=1);

namespace Lap;

/**
 * Draws a stored LAP drawing as SVG. One user unit is one millimetre of the object; the section is on
 * the side the drawing was saved with, the rim at the top, the axis of the vessel at x = 0.
 *
 * The geometries (profile, details, lines, photo) are placed as the LAP stores them. Axis, rim and base
 * lines, mirrored contour, labels and scale bar are not stored: their rules were reconstructed by
 * comparing exported data with the drawings the LAP makes from them (see the LAP plugin plan). The
 * layout of labels and scale bar is an approximation of it.
 *
 * Of a photo only what the mask shows goes into the file (Cutout).
 *
 * Everything that comes from the data is escaped, cast to a number or checked: the data are untrusted.
 */
final class Renderer
{
    private const LINE        = 0.3;     // printed line width, mm, at every scale
    private const DASH        = [2, 1];  // printed, mm
    private const TICK        = 1.5;     // half width of the axis break mark
    private const BREAK_GAP   = 3.0;
    private const BREAK_LEN   = 3.0;
    private const RIM_GAP     = 5.0;
    private const FONT_RATIO  = 29.2;    // drawing width / font size
    private const MIN_FONT    = 1.5;
    private const FONT_FAMILY = 'Calibri, Carlito, Arial, sans-serif';

    /** @var list<array{0: float, 1: float}> every point the page must contain */
    private array $extent = [];
    /** @var list<string> */
    private array $out = [];
    private float $line = self::LINE;
    private float $font = self::MIN_FONT;
    /** -1 when the section goes on the right: x of geometries and label positions are mirrored */
    private float $side = 1.0;
    private int $scale = 1;

    private function __construct(private readonly array $drawing)
    {
    }

    /**
     * @param array         $drawing a stored drawing (Drawing::unpack)
     * @param array         $options scale: 1, 2, 3… (1:n); caption: string; photo: bool
     * @param callable|null $image   fn(array $file): ?string — the bytes of a stored photo
     * @throws LapException when the drawing has no profile
     */
    public static function svg(array $drawing, array $options = [], ?callable $image = null): string
    {
        return (new self($drawing))->render($options, $image);
    }

    private function render(array $options, ?callable $image): string
    {
        $profile = Geometry::rings(Deposit::get($this->drawing, 'Profile', 'Profile_Geometry'));
        if (!$profile || count($profile[0]) < 3) {
            throw new LapException('lap_no_profile');
        }
        $settings = Deposit::get($this->drawing, 'Settings');
        $settings = is_array($settings) ? (array) ($settings['drawing'] ?? []) : [];

        $this->scale = max(1, min(100, (int) ($options['scale'] ?? 1)));
        $this->line  = self::LINE * $this->scale;
        $this->side  = self::flag($settings['profile_on_left_side'] ?? true) ? 1.0 : -1.0;

        $radius = (float) $this->value('Radius', 'Profile_Radius');
        $rim    = self::flag($this->value('Rim', 'Profile_Rim'));
        $bottom = self::flag($this->value('Bottom', 'Profile_Bottom'));
        $rimGap = (float) ($settings['rim_gap'] ?? self::RIM_GAP);

        $ys   = array_column($profile[0], 1);
        $top  = min($ys);
        $base = max($ys);

        $mirrored = $radius > 0 ? $this->mirrored($profile[0], $radius, $top, $base) : [];

        // The size of the labels follows the width of the drawing.
        $xs = array_merge(array_column($profile[0], 0), array_column($mirrored, 0), $radius > 0 ? [0.0, $radius] : []);
        $this->font = max(self::MIN_FONT, (max($xs) - min($xs)) / self::FONT_RATIO);

        $photoInFront = self::flag($settings['show_photo_in_front'] ?? false);
        $photos = ($options['photo'] ?? true) && $image ? $this->photos($image) : '';
        !$photoInFront && $this->out[] = $photos;

        $this->path($profile, '#000000', '#000000');
        $mirrored && $this->polyline($mirrored);

        if ($radius > 0) {
            $this->axis($top, $base, $rim, $bottom, $settings);
            // The rim line stops short of the section, so that it stays readable.
            $rim && $this->polyline([[$radius, $top], [-max(0.0, $radius - $rimGap), $top]]);
            if ($bottom && $mirrored) {
                $half = abs(end($mirrored)[0]);
                $this->polyline([[$half, $base], [-$half, $base]]);
            }
        }

        $this->children();

        if ($radius > 0 && self::flag($settings['show_diameter_text'] ?? true)) {
            $cm = self::flag($settings['units_cm'] ?? true);
            $this->text(
                number_format($cm ? $radius / 5 : $radius * 2, 1, '.', ''),
                -max(0.0, $radius - $rimGap),
                $top - (9 + 0.6 * $this->font)
            );
        }

        $photoInFront && $this->out[] = $photos;

        $this->scaleBar((string) ($options['caption'] ?? ''), self::flag($settings['units_cm'] ?? true));

        return $this->document();
    }

    private function value(string $name, string $logical): mixed
    {
        return Deposit::get($this->drawing, $name, $logical);
    }

    private static function flag(mixed $value): bool
    {
        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * The outer contour of the section, from the rim (or the top) to the base point (or the lowest
     * one), mirrored on the other side of the axis.
     *
     * @return list<array{0: float, 1: float}>
     */
    private function mirrored(array $ring, float $radius, float $top, float $base): array
    {
        if ($ring[0] === end($ring)) {
            array_pop($ring);
        }
        $nearest = static function (array $candidates, array $to) use ($ring): int {
            $best = 0;
            $min  = INF;
            foreach ($candidates as $i) {
                $d = ($ring[$i][0] - $to[0]) ** 2 + ($ring[$i][1] - $to[1]) ** 2;
                if ($d < $min) {
                    [$best, $min] = [$i, $d];
                }
            }
            return $best;
        };
        $at = static fn(float $y): array => array_keys(array_filter($ring, static fn(array $p): bool => abs($p[1] - $y) < 0.05));

        $rimPoint  = Geometry::point($this->value('Rim_Point', 'Profile_Rim_Point'));
        $basePoint = Geometry::point($this->value('Bottom_Point', 'Profile_Bottom_Point'));

        $from = $rimPoint
            ? $nearest(array_keys($ring), $rimPoint)
            : $nearest($at($top), [-$radius, $top]);
        // Without a base point: the lowest vertex.
        $to = $basePoint
            ? $nearest(array_keys($ring), $basePoint)
            : (int) array_search($base, array_column($ring, 1), true);

        // Of the two ways round the contour, the outer one is the farther from the axis.
        $n     = count($ring);
        $paths = [];
        foreach ([1, -1] as $step) {
            $path = [$ring[$from]];
            for ($i = $from; $i !== $to;) {
                $i = ($i + $step + $n) % $n;
                $path[] = $ring[$i];
            }
            $paths[] = $path;
        }
        $distance = static function (array $path): float {
            $sum = $length = 0.0;
            for ($i = 1; $i < count($path); $i++) {
                $l = hypot($path[$i][0] - $path[$i - 1][0], $path[$i][1] - $path[$i - 1][1]);
                $sum    += $l * abs($path[$i][0] + $path[$i - 1][0]) / 2;
                $length += $l;
            }
            return $length > 0 ? $sum / $length : 0.0;
        };
        $outer = $distance($paths[0]) >= $distance($paths[1]) ? $paths[0] : $paths[1];

        return array_map(static fn(array $p): array => [-$p[0], $p[1]], $outer);
    }

    /** The axis of the vessel, with a break mark on the side that is not preserved. */
    private function axis(float $top, float $base, bool $rim, bool $bottom, array $settings): void
    {
        $gap = (float) ($settings['break_gap'] ?? self::BREAK_GAP);
        $len = (float) ($settings['break_length'] ?? self::BREAK_LEN);

        $this->polyline([[0, $top], [0, $base]]);
        foreach ([[!$rim, $top, -1], [!$bottom, $base, 1]] as [$broken, $y, $dir]) {
            if ($broken) {
                $this->polyline([[-self::TICK, $y], [self::TICK, $y]]);
                $this->polyline([[0, $y + $dir * $gap], [0, $y + $dir * ($gap + $len)]]);
            }
        }
    }

    /** Details, inflection and break lines, measures and annotations, in their own order. */
    private function children(): void
    {
        $children = $this->drawing['children'];
        usort($children, static fn(array $a, array $b): int => (int) ($a['d']['Order'] ?? 0) <=> (int) ($b['d']['Order'] ?? 0));

        foreach ($children as $child) {
            $d        = $child['d'];
            $geometry = $d['Geometry'] ?? null;
            switch ($child['kind']) {
                case 'Detail':
                    $stroke = self::colour($d['Line_Color'] ?? null);
                    $fill   = self::flag($d['Filled'] ?? false) ? self::colour($d['Fill_Color'] ?? $d['Line_Color'] ?? null) : 'none';
                    $dashed = self::flag($d['Dashed'] ?? false);
                    foreach (Geometry::rings($geometry) as $ring) {
                        $this->polyline($ring, $fill, $stroke, $dashed);
                    }
                    break;
                case 'Inflection':
                case 'Break':
                case 'Measure':
                    foreach (Geometry::rings($geometry) as $ring) {
                        $this->polyline($ring, 'none', '#000000', self::flag($d['Dashed'] ?? false));
                    }
                    break;
                case 'Annotation':
                    $at = Geometry::point($geometry);
                    if ($at) {
                        $this->text((string) ($d['Name'] ?? ''), $at[0], $at[1]);
                    }
                    break;
            }
        }
    }

    /** The photos of the sherd, cut along their mask and placed beside the section. */
    private function photos(callable $image): string
    {
        $photos = array_filter($this->drawing['children'], static fn(array $c): bool => $c['kind'] === 'Photo');
        usort($photos, static fn(array $a, array $b): int => (int) ($a['d']['Order'] ?? 0) <=> (int) ($b['d']['Order'] ?? 0));

        $svg = '';
        foreach (array_values($photos) as $n => $photo) {
            $file = null;
            foreach ($this->drawing['files'] as $key => $candidate) {
                if (str_starts_with($key, $photo['key'] . '|') && !empty($candidate['image'])) {
                    $file = $candidate;
                }
            }
            $mask = Geometry::rings($photo['d']['Mask'] ?? null);
            $move = Geometry::point($photo['d']['Position'] ?? null) ?? [0.0, 0.0];
            $zoom = (float) ($photo['d']['Scale'] ?? 1);
            $bytes = $file && $mask ? $image($file) : null;
            if ($bytes === null) {
                continue;
            }
            $cut = Cutout::make($bytes, $mask);
            if ($cut === null) {
                continue;
            }

            // A point p of the image goes to c + R(angle)·scale·(p − c) + position, c being the centre
            // of the rectangle around the mask.
            $xs = array_column($mask[0], 0);
            $ys = array_column($mask[0], 1);
            [$cx, $cy] = [(min($xs) + max($xs)) / 2, (min($ys) + max($ys)) / 2];
            $angle = deg2rad((float) ($photo['d']['Angle'] ?? 0));
            [$a, $b] = [$zoom * cos($angle), $zoom * sin($angle)];
            $m = [$a, $b, -$b, $a, $cx + $move[0] - ($a * $cx - $b * $cy), $cy + $move[1] - ($b * $cx + $a * $cy)];

            foreach ($mask[0] as [$x, $y]) {
                $this->extent[] = [$m[0] * $x + $m[2] * $y + $m[4], $m[1] * $x + $m[3] * $y + $m[5]];
            }

            $matrix = 'matrix(' . implode(' ', array_map(self::number(...), $m)) . ')';
            $d = '';
            foreach ($mask as $ring) {
                $d .= 'M ' . implode(' L ', array_map(static fn(array $p): string => self::number($p[0]) . ' ' . self::number($p[1]), $ring)) . ' Z ';
            }
            $svg .= "<clipPath id=\"photo{$n}\" clipPathUnits=\"userSpaceOnUse\"><path transform=\"{$matrix}\" d=\"" . trim($d) . '"/></clipPath>'
                . "<g clip-path=\"url(#photo{$n})\"><image transform=\"{$matrix}\" x=\"{$cut['x']}\" y=\"{$cut['y']}\" "
                . "width=\"{$cut['width']}\" height=\"{$cut['height']}\" "
                . 'preserveAspectRatio="none" xlink:href="data:image/jpeg;base64,' . base64_encode($cut['bytes']) . '"/></g>';
        }
        return $svg;
    }

    private function scaleBar(string $caption, bool $cm): void
    {
        $xs = array_column($this->extent, 0);
        $ys = array_column($this->extent, 1);
        $width = max($xs) - min($xs);

        $length = (float) $this->value('ScaleBar_Length', 'ScaleBar_Length');
        if ($length <= 0 || $length > 10000) {
            $length = match (true) {
                $width < 40  => 10,
                $width < 90  => 20,
                $width < 180 => 50,
                $width < 400 => 100,
                $width < 800 => 200,
                default      => 500,
            };
        }
        $offset = Geometry::point($this->value('ScaleBar_Offset', 'ScaleBar_Offset')) ?? [0.0, 0.0];
        $x = (min($xs) + max($xs)) / 2 - $length / 2 + $offset[0];
        $y = max($ys) + 12 + $this->font + $offset[1];
        $height = max(1.0, round($this->font * 0.75));

        $rect = function (float $x, float $w, float $h, string $fill) use ($y): void {
            $this->out[] = '<rect x="' . self::number($x) . '" y="' . self::number($y) . '" width="' . self::number($w)
                . '" height="' . self::number($h) . "\" fill=\"{$fill}\" stroke=\"#000000\" stroke-width=\"" . self::number($this->line) . '"/>';
            $this->extent[] = [$x, $y];
            $this->extent[] = [$x + $w, $y + $h];
        };
        // Segments of 1 cm, alternately black and white, over a thin line of half height.
        $rect($x, $length, $height / 2, '#ffffff');
        for ($i = 0; $i * 10 < $length && $i < 100; $i++) {
            $rect($x + $i * 10, min(10.0, $length - $i * 10), $height, $i % 2 ? '#ffffff' : '#000000');
        }

        // The bar itself never mirrors, so its labels are placed on the page as they are.
        $baseline = $y + $height + $this->font;
        $unit = $cm ? 10 : 1;
        $this->label('0', $x, $baseline);
        $length > 10 && $cm && $this->label('1', $x + 10 - $this->font / 4, $baseline);
        $this->label(rtrim(rtrim(number_format($length / $unit, 1, '.', ''), '0'), '.') . ($cm ? ' cm' : ' mm'), $x + $length - $this->font, $baseline);
        $caption !== '' && $this->label($caption, $x, $y - $this->font / 4);
    }

    private function path(array $rings, string $fill, string $stroke): void
    {
        $d = '';
        foreach ($rings as $ring) {
            $points = [];
            foreach ($ring as [$x, $y]) {
                $this->extent[] = [$x * $this->side, $y];
                $points[] = self::number($x * $this->side) . ' ' . self::number($y);
            }
            $d .= 'M ' . implode(' L ', $points) . ' Z ';
        }
        $this->out[] = '<path class="profile" d="' . trim($d) . "\" fill=\"{$fill}\" fill-rule=\"evenodd\" stroke=\"{$stroke}\" stroke-width=\""
            . self::number($this->line) . '"/>';
    }

    private function polyline(array $points, string $fill = 'none', string $stroke = '#000000', bool $dashed = false): void
    {
        $out = [];
        foreach ($points as [$x, $y]) {
            $this->extent[] = [$x * $this->side, (float) $y];
            $out[] = self::number($x * $this->side) . ' ' . self::number($y);
        }
        $dash = $dashed ? ' stroke-dasharray="' . implode(' ', array_map(fn(int $v): string => self::number($v * $this->scale), self::DASH)) . '"' : '';
        $this->out[] = '<polyline points="' . implode(' ', $out) . "\" fill=\"{$fill}\" stroke=\"{$stroke}\" stroke-width=\""
            . self::number($this->line) . "\"{$dash}/>";
    }

    /** A label of the drawing: on the other side of the page when the section is on the right. */
    private function text(string $text, float $x, float $y): void
    {
        $this->label($text, $x * $this->side, $y, $this->side < 0 ? 'end' : 'start');
    }

    private function label(string $text, float $x, float $y, string $anchor = 'start'): void
    {
        $text = trim($text);
        if ($text === '') {
            return;
        }
        foreach (preg_split('/\R/u', $text) ?: [] as $i => $row) {
            $rowY  = $y + $i * $this->font * 1.2;
            $width = mb_strlen($row) * $this->font * 0.55;
            $left  = $anchor === 'end' ? $x - $width : $x;
            $this->extent[] = [$left, $rowY - $this->font];
            $this->extent[] = [$left + $width, $rowY + $this->font * 0.3];
            // Control characters are not allowed in XML.
            $row = (string) preg_replace('/[^\x{9}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $row);
            $this->out[] = '<text x="' . self::number($x) . '" y="' . self::number($rowY) . '" font-family="' . self::FONT_FAMILY
                . '" font-size="' . self::number($this->font) . "\" text-anchor=\"{$anchor}\" fill=\"#000000\">"
                . htmlspecialchars($row, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</text>';
        }
    }

    private function document(): string
    {
        $xs = array_column($this->extent, 0);
        $ys = array_column($this->extent, 1);
        $margin = max(2.0, $this->font);
        [$x, $y] = [min($xs) - $margin, min($ys) - $margin];
        [$w, $h] = [max($xs) - $x + $margin, max($ys) - $y + $margin];

        return '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" viewBox="'
            . implode(' ', array_map(self::number(...), [$x, $y, $w, $h]))
            . '" width="' . self::number($w / $this->scale) . 'mm" height="' . self::number($h / $this->scale) . 'mm">'
            . implode('', $this->out) . '</svg>';
    }

    private static function colour(mixed $value): string
    {
        return is_string($value) && preg_match('/^#[0-9a-f]{3,8}$/i', $value) ? $value : '#000000';
    }

    private static function number(int|float $value): string
    {
        return is_finite((float) $value) ? (string) (round((float) $value, 6) + 0.0) : '0';
    }
}
