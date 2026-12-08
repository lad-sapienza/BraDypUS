<?php

/**
 * @copyright 2007-2026 Julian Bogdani
 * @license AGPL-3.0; see LICENSE
 */

declare(strict_types=1);

namespace Lap;

/** The geometries of a LAP drawing: WKT strings wrapped as `{dtype: DGeometry, value}`. */
final class Geometry
{
    /**
     * The point lists of a POINT, LINESTRING or POLYGON (one per ring). Empty when unreadable.
     *
     * @return list<list<array{0: float, 1: float}>>
     */
    public static function rings(mixed $value): array
    {
        $wkt = is_array($value) ? ($value['value'] ?? null) : $value;
        if (!is_string($wkt) || !preg_match_all('/\(([^()]+)\)/', $wkt, $m)) {
            return [];
        }
        $out = [];
        foreach ($m[1] as $list) {
            $ring = [];
            foreach (explode(',', $list) as $pair) {
                $xy = preg_split('/\s+/', trim($pair));
                if (count($xy) >= 2 && is_numeric($xy[0]) && is_numeric($xy[1])) {
                    $ring[] = [(float) $xy[0], (float) $xy[1]];
                }
            }
            $ring && $out[] = $ring;
        }
        return $out;
    }

    /** @return array{0: float, 1: float}|null */
    public static function point(mixed $value): ?array
    {
        return self::rings($value)[0][0] ?? null;
    }

    public static function isPolygon(mixed $value): bool
    {
        $wkt = is_array($value) ? ($value['value'] ?? '') : $value;

        return is_string($wkt) && str_starts_with(ltrim($wkt), 'POLYGON');
    }
}
