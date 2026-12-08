<?php

/**
 * @copyright 2007-2026 Julian Bogdani
 * @license AGPL-3.0; see LICENSE
 */

declare(strict_types=1);

namespace Lap;

/**
 * The graphic norms of the drawings of a table: what Renderer draws and how. Data (the shape of a
 * sherd, whether its rim is preserved, whether a line was marked as dashed) are not style.
 *
 * Every length is in millimetres **on paper**: it is the same at 1:1 and at 1:3.
 *
 * null means "as the drawing says", that is what was saved with it in the LAP.
 */
final class Style
{
    public const DASHES = ['solid', 'dashed', 'dotted'];

    private const LINE = ['visible' => true, 'width' => 0.3, 'colour' => '#000000', 'dash' => 'solid'];

    public static function defaults(): array
    {
        return [
            'section'    => self::LINE + ['fill' => '#000000'],
            'contour'    => self::LINE,
            'axis'       => self::LINE + ['break_gap' => null, 'break_length' => null],
            'rim'        => self::LINE + ['gap' => null],
            'base'       => self::LINE,
            'inflection' => self::LINE,
            'break'      => self::LINE,
            'measure'    => self::LINE,
            'detail'     => ['colour' => null, 'fill' => null] + self::LINE,
            // How a dashed or dotted line looks: stroke and gap
            'patterns'   => ['dashed' => [2.0, 1.0], 'dotted' => [0.3, 0.8]],
            'text'       => ['family' => 'Calibri, Carlito, Arial, sans-serif', 'size' => 2.5, 'colour' => '#000000'],
            'diameter'   => ['visible' => null, 'prefix' => '', 'suffix' => '', 'decimals' => 1, 'comma' => false, 'distance' => 2.0],
            'annotation' => ['visible' => true],
            'scalebar'   => [
                'visible' => true, 'length' => null, 'height' => 1.6, 'width' => 0.2, 'colour' => '#000000',
                'distance' => 6.0, 'label_gap' => 1.2,
            ],
            'caption'    => ['visible' => true, 'distance' => 1.2],
            // side: left | right; photo: front | behind
            'layout'     => ['side' => null, 'photo' => null],
        ];
    }

    /**
     * The defaults with the given values over them.
     *
     * @param array $custom as stored or sent: { section: {width: 0.5}, … }
     * @throws LapException naming the key that is unknown or has a value that cannot be used
     */
    public static function resolve(array $custom): array
    {
        $style = self::defaults();
        foreach ($custom as $group => $values) {
            if (!isset($style[$group]) || !is_array($values)) {
                throw new LapException('lap_style_invalid', (string) $group);
            }
            foreach ($values as $key => $value) {
                if (!array_key_exists($key, $style[$group])) {
                    throw new LapException('lap_style_invalid', "{$group}.{$key}");
                }
                $style[$group][$key] = self::check($group, (string) $key, $value, $style[$group][$key])
                    ?? throw new LapException('lap_style_invalid', "{$group}.{$key}");
            }
        }
        return $style;
    }

    /** The value as used; null when it is not acceptable. A null in `$value` keeps the default. */
    private static function check(string $group, string $key, mixed $value, mixed $default): mixed
    {
        if ($value === null) {
            return $default;
        }
        $number = static fn(float $min, float $max): ?float =>
            is_numeric($value) && $value >= $min && $value <= $max ? (float) $value : null;
        $text = static fn(int $max): ?string =>
            is_string($value) && mb_strlen($value) <= $max && !preg_match('/[\x00-\x1F]/', $value) ? $value : null;
        $colour = static fn(): ?string =>
            is_string($value) && preg_match('/^#([0-9a-f]{3}|[0-9a-f]{6})$/i', $value) ? $value : null;

        if ($group === 'patterns') {
            $ok = is_array($value) && array_is_list($value) && count($value) === 2;
            foreach ($ok ? $value : [] as $n) {
                $ok = $ok && is_numeric($n) && $n > 0 && $n <= 20;
            }
            return $ok ? array_map('floatval', $value) : null;
        }

        return match ($key) {
            'visible', 'comma'          => is_bool($value) ? $value : null,
            'colour'                    => $colour(),
            'fill'                      => $value === 'none' ? 'none' : $colour(),
            'dash'                      => in_array($value, self::DASHES, true) ? $value : null,
            'width'                     => $number(0.01, 5),
            'size'                      => $number(0.5, 20),
            'height'                    => $number(0.2, 20),
            'distance', 'label_gap', 'gap', 'break_gap', 'break_length' => $number(0, 50),
            'length'                    => $number(1, 5000),
            'decimals'                  => is_int($value) && $value >= 0 && $value <= 3 ? $value : null,
            'prefix', 'suffix'          => $text(20),
            'family'                    => preg_match('/^[\p{L}\p{N} ,\'_-]{1,120}$/u', (string) $text(120)) ? $value : null,
            'side'                      => in_array($value, ['left', 'right'], true) ? $value : null,
            'photo'                     => in_array($value, ['front', 'behind'], true) ? $value : null,
            default                     => null,
        };
    }
}
