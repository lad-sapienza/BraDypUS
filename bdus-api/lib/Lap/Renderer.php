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
 * comparing exported data with the drawings the LAP makes from them (see the LAP plugin plan).
 *
 * How it all looks is decided by Style, in millimetres on paper. Each kind of element goes into its own
 * layer, so that a drawing can still be retouched by selecting a whole layer.
 *
 * Of a photo only what the mask shows goes into the file (Cutout).
 *
 * Everything that comes from the data is escaped, cast to a number or checked: the data are untrusted.
 */
final class Renderer
{
    /** The names of our own metadata. */
    public const NAMESPACE = 'https://github.com/lad-sapienza/BraDypUS/ns/lap#';

    private const TICK        = 1.5;     // half width of the axis break mark
    private const BREAK_GAP   = 3.0;     // object mm, as the LAP, when neither style nor drawing say
    private const BREAK_LEN   = 3.0;
    private const RIM_GAP     = 5.0;
    private const LEVEL       = 0.5;     // object mm under which the end of the contour counts as flat

    /** @var list<array{0: float, 1: float}> every point the page must contain */
    private array $extent = [];
    /** @var array<string, list<string>> layer => its elements; layers are drawn in this order */
    private array $layers = [];
    private array $style = [];
    private float $font = 0.0;
    /** -1 when the section goes on the right: x of geometries and label positions are mirrored */
    private float $side = 1.0;
    private int $scale = 1;
    private string $metadata = '';
    /** y of the top of the profile, which sheets align */
    private float $top = 0.0;
    /** @var list<array{0: float, 1: float}> the points of everything but the scale bar */
    private array $withoutBar = [];

    private function __construct(private readonly array $drawing)
    {
    }

    /**
     * @param array         $drawing a stored drawing (Drawing::unpack)
     * @param array         $options scale: 1, 2, 3… (1:n); caption: string, may have several lines;
     *                               photo: bool; style: see Style;
     *                               metadata: { dc: {name: value}, bdus: {name: value}, fields: [{name, label, value}] }
     * @param callable|null $image   fn(array $file): ?string — the bytes of a stored photo
     * @throws LapException when the drawing has no profile
     */
    public static function svg(array $drawing, array $options = [], ?callable $image = null): string
    {
        return (new self($drawing))->render($options, $image);
    }

    /**
     * A drawing both as a file of its own and as a piece to be placed on a sheet (see Sheets): its
     * layers without the scale bar, the rectangle around them and the height of its rim. With `$bar` the piece
     * keeps its own scale bar, for a drawing that is not at the scale of the sheet.
     *
     * @return array{svg: string, piece: array{x: float, y: float, width: float, height: float,
     *               rim: float, metadata: string, layers: array<string, list<string>>}}
     * @throws LapException
     */
    public static function withPiece(array $drawing, array $options = [], ?callable $image = null, bool $bar = false): array
    {
        $renderer = new self($drawing);
        $svg = $renderer->render($options, $image);
        $layers = $renderer->layers;
        if (!$bar) {
            unset($layers['scalebar']);
        }
        $xs = array_column($bar ? $renderer->extent : $renderer->withoutBar, 0);
        $ys = array_column($bar ? $renderer->extent : $renderer->withoutBar, 1);

        return ['svg' => $svg, 'piece' => [
            'x'        => min($xs),
            'y'        => min($ys),
            'width'    => max($xs) - min($xs),
            'height'   => max($ys) - min($ys),
            'rim'      => $renderer->top,
            'metadata' => $renderer->metadata,
            'layers'   => $layers,
        ]];
    }

    /**
     * A scale bar alone, for a sheet: its elements, from (x, y) downwards and to the right.
     *
     * @return list<string>
     */
    public static function bar(array $style, int $scale, float $x, float $y, float $length): array
    {
        $renderer = new self([]);
        $renderer->scale = $scale;
        $renderer->style = Style::resolve($style);
        $renderer->font  = $renderer->mm($renderer->style['text']['size']);
        $renderer->scaleBar($x, $y, $length, true);

        return $renderer->layers['scalebar'] ?? [];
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
        $this->style = Style::resolve((array) ($options['style'] ?? []));
        $this->font  = $this->mm($this->style['text']['size']);
        $left = match ($this->style['layout']['side']) {
            'left'  => true,
            'right' => false,
            default => self::flag($settings['profile_on_left_side'] ?? true),
        };
        $this->side = $left ? 1.0 : -1.0;

        $radius = (float) $this->value('Radius', 'Profile_Radius');
        $rim    = self::flag($this->value('Rim', 'Profile_Rim'));
        $bottom = self::flag($this->value('Bottom', 'Profile_Bottom'));
        $rimGap = $this->style['rim']['gap'] !== null
            ? $this->mm($this->style['rim']['gap'])
            : (float) ($settings['rim_gap'] ?? self::RIM_GAP);

        $ys   = array_column($profile[0], 1);
        $top  = $this->top = min($ys);
        $base = max($ys);

        $mirrored = $radius > 0 ? $this->mirrored($profile[0], $radius, $top, $base) : [];

        $photoInFront = match ($this->style['layout']['photo']) {
            'front'  => true,
            'behind' => false,
            default  => self::flag($settings['show_photo_in_front'] ?? false),
        };
        $photos = ($options['photo'] ?? true) && $image ? $this->photos($image) : '';
        !$photoInFront && $this->emit('photos', $photos);

        $this->section($profile);
        if ($mirrored) {
            // Under a preserved base, from the lowest point inwards to the base point, the contour is
            // kept whole: the base line ends there, and cutting it would leave a hole between the two. So is
            // an end that rises by next to nothing, which is only the tracing of a flat bottom.
            $lowest = $bottom || $base - end($mirrored)[1] < self::LEVEL
                ? (int) array_search(max(array_column($mirrored, 1)), array_column($mirrored, 1), true)
                : count($mirrored) - 1;
            $this->polyline('contour', array_merge(
                self::seen(array_slice($mirrored, 0, $lowest + 1)),
                array_slice($mirrored, $lowest + 1)
            ));
        }

        if ($radius > 0) {
            $this->axis($top, $base, $rim, $bottom, $settings);
            // The rim line stops short of the section, so that it stays readable.
            $rim && $this->polyline('rim', [[$radius, $top], [-max(0.0, $radius - $rimGap), $top]]);
            if ($bottom && $mirrored) {
                $half = abs(end($mirrored)[0]);
                $this->polyline('base', [[$half, $base], [-$half, $base]]);
            }
        }

        $this->children();

        $diameter = $this->style['diameter'];
        if ($radius > 0 && ($diameter['visible'] ?? self::flag($settings['show_diameter_text'] ?? true))) {
            $cm = self::flag($settings['units_cm'] ?? true);
            $value = number_format($cm ? $radius / 5 : $radius * 2, $diameter['decimals'], $diameter['comma'] ? ',' : '.', '');
            $this->text(
                'diameter',
                $diameter['prefix'] . $value . $diameter['suffix'],
                -max(0.0, $radius - $rimGap),
                $top - $this->mm($diameter['distance'])
            );
        }

        $photoInFront && $this->emit('photos', $photos);

        $this->footer((string) ($options['caption'] ?? ''), self::flag($settings['units_cm'] ?? true));
        $this->metadata = self::metadata((array) ($options['metadata'] ?? []));

        return $this->document();
    }

    /** A length on paper, in the units of the drawing. */
    private function mm(float $onPaper): float
    {
        return $onPaper * $this->scale;
    }

    private function emit(string $layer, string $element): void
    {
        $element !== '' && $this->layers[$layer][] = $element;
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

    /**
     * The contour as seen from outside the vessel: what has another part of the contour farther from the
     * axis at the same height is behind it (the underside of an overhanging rim) and is left out, as the
     * LAP does. The line jumps level from where it disappears to where it shows again.
     *
     * @param list<array{0: float, 1: float}> $path the mirrored contour, x being the distance from the axis
     * @return list<array{0: float, 1: float}>
     */
    private static function seen(array $path): array
    {
        $levels = array_values(array_unique(array_column($path, 1)));
        sort($levels);
        $level = array_flip(array_map('strval', $levels));
        // The segment is a straight line, hence its x at any height it spans.
        $x = static fn(int $i, float $y): float => $path[$i][0]
            + ($path[$i + 1][0] - $path[$i][0]) * ($y - $path[$i][1]) / ($path[$i + 1][1] - $path[$i][1]);

        // For each band between two heights of the vertices, the outermost segment. The segments belong
        // to one side of a polygon and do not cross, so it is the same all through the band.
        $outermost = $middles = [];
        for ($i = 0; $i < count($path) - 1; $i++) {
            $a = $level[(string) $path[$i][1]];
            $b = $level[(string) $path[$i + 1][1]];
            for ($band = min($a, $b); $band < max($a, $b); $band++) {
                $middle = $x($i, ($levels[$band] + $levels[$band + 1]) / 2);
                if (!isset($outermost[$band]) || $middle > $middles[$band]) {
                    [$outermost[$band], $middles[$band]] = [$i, $middle];
                }
            }
        }

        $out = [];
        $add = static function (float $px, float $py) use (&$out): void {
            if (!$out || abs(end($out)[0] - $px) > 1e-6 || abs(end($out)[1] - $py) > 1e-6) {
                $out[] = [$px, $py];
            }
        };
        for ($i = 0; $i < count($path) - 1; $i++) {
            [[$x0, $y0], [$x1, $y1]] = [$path[$i], $path[$i + 1]];
            if ($y0 === $y1) {
                // A level stretch is hidden as far as the contour goes on both above and below it.
                $at = $level[(string) $y0];
                $behind = isset($outermost[$at - 1], $outermost[$at])
                    ? min($x($outermost[$at - 1], $y0), $x($outermost[$at], $y0))
                    : -INF;
                if (max($x0, $x1) > $behind) {
                    $add(max($x0, $behind), $y0);
                    $add(max($x1, $behind), $y1);
                }
                continue;
            }
            $a = $level[(string) $y0];
            $b = $level[(string) $y1];
            $step = $b <=> $a;
            // The bands of the segment, in the direction of the contour; consecutive ones are one stretch.
            $from = null;
            for ($n = $a; $n !== $b; $n += $step) {
                $band = $step > 0 ? $n : $n - 1;
                if ($outermost[$band] !== $i) {
                    continue;
                }
                if ($from === null) {
                    $from = $levels[$n];
                    $add($x($i, $from), $from);
                }
                $next = $n + $step;
                if ($next === $b || $outermost[$step > 0 ? $next : $next - 1] !== $i) {
                    $add($x($i, $levels[$next]), $levels[$next]);
                    $from = null;
                }
            }
        }

        return $out;
    }

    /** The axis of the vessel, with a break mark on the side that is not preserved. */
    private function axis(float $top, float $base, bool $rim, bool $bottom, array $settings): void
    {
        $style = $this->style['axis'];
        $gap = $style['break_gap'] !== null ? $this->mm($style['break_gap']) : (float) ($settings['break_gap'] ?? self::BREAK_GAP);
        $len = $style['break_length'] !== null ? $this->mm($style['break_length']) : (float) ($settings['break_length'] ?? self::BREAK_LEN);

        $this->polyline('axis', [[0, $top], [0, $base]]);
        foreach ([[!$rim, $top, -1], [!$bottom, $base, 1]] as [$broken, $y, $dir]) {
            if ($broken) {
                $this->polyline('axis', [[-self::TICK, $y], [self::TICK, $y]]);
                $this->polyline('axis', [[0, $y + $dir * $gap], [0, $y + $dir * ($gap + $len)]]);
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
            $dashed   = self::flag($d['Dashed'] ?? false);
            switch ($child['kind']) {
                case 'Detail':
                    $style  = $this->style['detail'];
                    $stroke = $style['colour'] ?? self::colour($d['Line_Color'] ?? null);
                    // The drawing says whether a detail is filled; the style may say with what.
                    $fill = self::flag($d['Filled'] ?? false)
                        ? ($style['fill'] ?? self::colour($d['Fill_Color'] ?? $d['Line_Color'] ?? null))
                        : 'none';
                    foreach (Geometry::rings($geometry) as $ring) {
                        $this->polyline('detail', $ring, $dashed, $fill, $stroke);
                    }
                    break;
                case 'Inflection':
                case 'Break':
                case 'Measure':
                    foreach (Geometry::rings($geometry) as $ring) {
                        $this->polyline(strtolower($child['kind']), $ring, $dashed);
                    }
                    break;
                case 'Annotation':
                    $at = Geometry::point($geometry);
                    if ($at && $this->style['annotation']['visible']) {
                        $this->text('annotations', (string) ($d['Name'] ?? ''), $at[0], $at[1]);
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

    /** Under the drawing: the caption, then the scale bar with its numbers. */
    private function footer(string $caption, bool $cm): void
    {
        $bar     = $this->style['scalebar'];
        $caption = $this->style['caption']['visible'] ? trim($caption) : '';
        $this->withoutBar = $this->extent;
        if (!$bar['visible'] && $caption === '') {
            return;
        }
        $xs = array_column($this->extent, 0);
        $ys = array_column($this->extent, 1);
        $width = max($xs) - min($xs);

        // A length of the object, not on paper: it is what the bar measures.
        $length = (float) ($bar['length'] ?? $this->value('ScaleBar_Length', 'ScaleBar_Length'));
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
        $y = max($ys) + $this->mm($bar['distance']) + $offset[1];
        // Digits and capitals are about this high.
        $capital = 0.72 * $this->font;

        if ($caption !== '') {
            $y += $capital;
            $this->label('caption', $caption, $x, $y);
            $y += substr_count($caption, "\n") * 1.2 * $this->font;
            $this->withoutBar = $this->extent;
            $y += $this->mm($this->style['caption']['distance']) + 0.28 * $this->font;
        }
        $bar['visible'] && $this->scaleBar($x, $y, $length, $cm);
    }

    /** Segments of 1 cm with their numbers below; `$length` is a length of the object. */
    private function scaleBar(float $x, float $y, float $length, bool $cm): void
    {
        $bar = $this->style['scalebar'];
        // Digits are about this high.
        $capital = 0.72 * $this->font;
        $height = $this->mm($bar['height']);
        $rect = function (float $x, float $w, float $h, string $fill) use ($y, $bar): void {
            $this->emit('scalebar', '<rect x="' . self::number($x) . '" y="' . self::number($y) . '" width="' . self::number($w)
                . '" height="' . self::number($h) . "\" fill=\"{$fill}\" stroke=\"{$bar['colour']}\" stroke-width=\""
                . self::number($this->mm($bar['width'])) . '"/>');
            $this->extent[] = [$x, $y];
            $this->extent[] = [$x + $w, $y + $h];
        };
        // Segments of 1 cm, alternately filled and empty, over a thin line of half height.
        $rect($x, $length, $height / 2, '#ffffff');
        for ($i = 0; $i * 10 < $length && $i < 100; $i++) {
            $rect($x + $i * 10, min(10.0, $length - $i * 10), $height, $i % 2 ? '#ffffff' : $bar['colour']);
        }

        // The bar itself never mirrors, so its numbers are placed on the page as they are.
        $baseline = $y + $height + $this->mm($bar['label_gap']) + $capital;
        $unit = $cm ? 10 : 1;
        $this->label('scalebar', '0', $x, $baseline, 'middle');
        // The first centimetre only where its number does not touch the others.
        if ($cm && $length > 10 && 10 >= $this->font && $length - 10 >= 3 * $this->font) {
            $this->label('scalebar', '1', $x + 10, $baseline, 'middle');
        }
        $end = rtrim(rtrim(number_format($length / $unit, 1, '.', ''), '0'), '.') . ($cm ? ' cm' : ' mm');
        $this->label('scalebar', $end, $x + $length, $baseline, 'middle');
    }

    private function section(array $rings): void
    {
        $style = $this->style['section'];
        $d = '';
        foreach ($rings as $ring) {
            $points = [];
            foreach ($ring as [$x, $y]) {
                // Counted even when hidden: the rest of the page is laid out around it.
                $this->extent[] = [$x * $this->side, $y];
                $points[] = self::number($x * $this->side) . ' ' . self::number($y);
            }
            $d .= 'M ' . implode(' L ', $points) . ' Z ';
        }
        if ($style['visible']) {
            $this->emit('section', '<path class="profile" d="' . trim($d) . "\" fill=\"{$style['fill']}\" fill-rule=\"evenodd\""
                . $this->stroke($style, false, $style['colour']) . '/>');
        }
    }

    /**
     * @param string      $element the style group, which is also the layer
     * @param bool        $dashed  the line is marked as dashed in the drawing
     * @param string|null $colour  instead of the one of the style
     */
    private function polyline(
        string $element,
        array $points,
        bool $dashed = false,
        string $fill = 'none',
        ?string $colour = null
    ): void {
        $style = $this->style[$element];
        if (!$style['visible']) {
            return;
        }
        $out = [];
        foreach ($points as [$x, $y]) {
            $this->extent[] = [$x * $this->side, (float) $y];
            $out[] = self::number($x * $this->side) . ' ' . self::number($y);
        }
        $this->emit($element, '<polyline points="' . implode(' ', $out) . "\" fill=\"{$fill}\""
            . $this->stroke($style, $dashed, $colour ?? $style['colour']) . '/>');
    }

    private function stroke(array $style, bool $dashed, string $colour): string
    {
        $dash = $dashed && $style['dash'] === 'solid' ? 'dashed' : $style['dash'];
        $out = " stroke=\"{$colour}\" stroke-width=\"" . self::number($this->mm($style['width'])) . '"';
        if ($dash !== 'solid') {
            $pattern = array_map(fn(float $v): string => self::number($this->mm($v)), $this->style['patterns'][$dash]);
            $out .= ' stroke-dasharray="' . implode(' ', $pattern) . '"';
        }
        return $out;
    }

    /** A label of the drawing: on the other side of the page when the section is on the right. */
    private function text(string $layer, string $text, float $x, float $y): void
    {
        $this->label($layer, $text, $x * $this->side, $y, $this->side < 0 ? 'end' : 'start');
    }

    private function label(string $layer, string $text, float $x, float $y, string $anchor = 'start'): void
    {
        $text = trim($text);
        if ($text === '') {
            return;
        }
        $style = $this->style['text'];
        foreach (preg_split('/\R/u', $text) ?: [] as $i => $row) {
            $rowY  = $y + $i * $this->font * 1.2;
            $width = mb_strlen($row) * $this->font * 0.55;
            $left  = match ($anchor) {
                'end'    => $x - $width,
                'middle' => $x - $width / 2,
                default  => $x,
            };
            $this->extent[] = [$left, $rowY - $this->font];
            $this->extent[] = [$left + $width, $rowY + $this->font * 0.3];
            $this->emit($layer, '<text x="' . self::number($x) . '" y="' . self::number($rowY) . '" font-family="'
                . htmlspecialchars($style['family'], ENT_XML1 | ENT_QUOTES, 'UTF-8')
                . '" font-size="' . self::number($this->font) . "\" text-anchor=\"{$anchor}\" fill=\"{$style['colour']}\">"
                . self::escape($row) . '</text>');
        }
    }

    private function document(): string
    {
        $xs = array_column($this->extent, 0);
        $ys = array_column($this->extent, 1);
        $margin = $this->mm(2.0);
        [$x, $y] = [min($xs) - $margin, min($ys) - $margin];
        [$w, $h] = [max($xs) - $x + $margin, max($ys) - $y + $margin];

        $body = '';
        foreach ($this->layers as $name => $elements) {
            // A group that Inkscape and others show as a layer.
            $body .= "<g id=\"{$name}\" inkscape:groupmode=\"layer\" inkscape:label=\"{$name}\">" . implode('', $elements) . '</g>';
        }

        return '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink"'
            . ' xmlns:inkscape="http://www.inkscape.org/namespaces/inkscape" viewBox="'
            . implode(' ', array_map(self::number(...), [$x, $y, $w, $h]))
            . '" width="' . self::number($w / $this->scale) . 'mm" height="' . self::number($h / $this->scale) . 'mm">'
            . $this->metadata . $body . '</svg>';
    }

    /** Invisible on paper: what the drawing is, for programs. Dublin Core, then our own names. */
    private static function metadata(array $data): string
    {
        $out = '';
        foreach (['dc', 'bdus'] as $prefix) {
            foreach ((array) ($data[$prefix] ?? []) as $name => $value) {
                if ((string) $value !== '' && preg_match('/^[a-z_]+$/', (string) $name)) {
                    $out .= "<{$prefix}:{$name}>" . self::escape((string) $value) . "</{$prefix}:{$name}>";
                }
            }
        }
        foreach ((array) ($data['fields'] ?? []) as $field) {
            $out .= '<bdus:field name="' . self::escape($field['name']) . '" label="' . self::escape($field['label']) . '">'
                . self::escape($field['value']) . '</bdus:field>';
        }
        if ($out === '') {
            return '';
        }
        return '<metadata><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#"'
            . ' xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:bdus="' . self::NAMESPACE . '">'
            . '<rdf:Description rdf:about="">' . $out . '</rdf:Description></rdf:RDF></metadata>';
    }

    private static function escape(string $text): string
    {
        // Control characters are not allowed in XML.
        $text = (string) preg_replace('/[^\x{9}\x{A}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $text);

        return htmlspecialchars($text, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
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
