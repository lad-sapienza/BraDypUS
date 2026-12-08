<?php

/**
 * @copyright 2007-2026 Julian Bogdani
 * @license AGPL-3.0; see LICENSE
 */

declare(strict_types=1);

namespace Lap;

/**
 * One drawing as it is stored, and the rules to merge two versions of it. Pure functions: no
 * database and no files here.
 *
 * Shape: { sample, children: [ {class, kind, key, rel, d, tags} ], map, files: { key: {…} } }
 * `files` holds the resources that are really there, keyed `S|{descriptor}` or `{child key}|{descriptor}`.
 */
final class Drawing
{
    /** Children that carry images: a database that lost them must not remove them. */
    private const IMAGE_KINDS = ['Photo', 'RTI'];

    private const NOT_CONTENT = ['Date_Modified', 'Date_Created', 'SW_Version', 'Settings'];

    /** From what Deposit::drawings() returns. */
    public static function build(array $raw): array
    {
        $children = [];
        foreach ($raw['children'] as $child) {
            $kind = Deposit::canonicalClass($raw, $child['class']);
            // An image child is the same one as long as its mask is, wherever it is moved to.
            $identity = in_array($kind, self::IMAGE_KINDS, true) && isset($child['d']['Mask'])
                ? $child['d']['Mask']
                : $child['d'];
            $children[] = $child + [
                'kind' => $kind,
                'key'  => md5($kind . json_encode(Deposit::normalise($identity))),
            ];
        }

        return ['sample' => $raw['sample'], 'children' => $children, 'map' => $raw['map'], 'files' => []];
    }

    /**
     * The resources the drawing refers to.
     *
     * @return array<string, array{name: string, image: bool}> key => file
     */
    public static function references(array $drawing): array
    {
        $out = [];
        $add = static function (string $owner, string $kind, array $descriptors) use (&$out): void {
            foreach ($descriptors as $name => $value) {
                if (Deposit::isResource($value)) {
                    $out["{$owner}|{$name}"] = [
                        'name'  => Deposit::resourceName($value),
                        'image' => $kind === 'Photo',
                    ];
                }
            }
        };
        $add('S', 'Sample', $drawing['sample']);
        foreach ($drawing['children'] as $child) {
            $add($child['key'], $child['kind'], $child['d']);
        }
        return $out;
    }

    public static function modified(array $drawing): string
    {
        return (string) Deposit::get($drawing, 'Date_Modified');
    }

    /** Equal for two versions that draw the same thing, whatever files they still have. */
    public static function hash(array $drawing): string
    {
        $sample = array_diff_key($drawing['sample'], array_flip(self::NOT_CONTENT));
        $children = array_map(
            static fn(array $c): string => json_encode(Deposit::normalise([$c['kind'], $c['d'], $c['tags']])),
            $drawing['children']
        );
        sort($children);

        return hash('sha256', json_encode([Deposit::normalise($sample), $children]));
    }

    /**
     * Merges the stored version with an incoming one. The newer one (by Date_Modified) gives the
     * drawing; image children and files of the other one that it does not have are added to it. So
     * the result does not depend on the order in which two databases are imported.
     *
     * @param array $incoming with `files` already listing what the archive can provide
     */
    public static function merge(?array $stored, array $incoming): array
    {
        if ($stored === null) {
            return $incoming;
        }
        $newer = self::modified($incoming) >= self::modified($stored);
        [$base, $other] = $newer ? [$incoming, $stored] : [$stored, $incoming];

        $have = array_column($base['children'], 'key');
        foreach ($other['children'] as $child) {
            if (in_array($child['kind'], self::IMAGE_KINDS, true) && !in_array($child['key'], $have, true)
                // Only a child whose image is known: a moved or re-cut photo must not come back empty.
                && self::hasFile($other, $child['key'])
                && !self::sharesImage($base, $other, $child['key'])) {
                $base['children'][] = $child;
                $have[] = $child['key'];
            }
        }
        // Files already stored win over incoming copies, except the sample's own resources (the
        // reconstruction): a later version of the drawing brings its own, which replaces the old one.
        $files = $stored['files'] + $incoming['files'];
        if (self::isLater($incoming, $stored)) {
            $files = array_filter($incoming['files'], self::ofSample(...), ARRAY_FILTER_USE_KEY) + $files;
        }
        $base['files'] = array_filter(
            $files,
            static fn(string $key): bool => self::ofSample($key) || in_array(strstr($key, '|', true), $have, true),
            ARRAY_FILTER_USE_KEY
        );

        return $base;
    }

    /** True when `$a` was modified after `$b`. */
    public static function isLater(array $a, array $b): bool
    {
        return self::modified($a) > self::modified($b);
    }

    /** True for the key of a resource of the sample itself, not of one of its children. */
    public static function ofSample(string $key): bool
    {
        return str_starts_with($key, 'S|');
    }

    private static function hasFile(array $drawing, string $childKey): bool
    {
        foreach (array_keys($drawing['files']) as $key) {
            if (str_starts_with($key, $childKey . '|')) {
                return true;
            }
        }
        return false;
    }

    /** True when `$base` already has a child showing the same image file under another mask. */
    private static function sharesImage(array $base, array $other, string $childKey): bool
    {
        $names = [];
        foreach (self::references($base) as $key => $ref) {
            if (!str_starts_with($key, 'S|') && isset($base['files'][$key])) {
                $names[] = $ref['name'];
            }
        }
        foreach (self::references($other) as $key => $ref) {
            if (str_starts_with($key, $childKey . '|') && in_array($ref['name'], $names, true)) {
                return true;
            }
        }
        return false;
    }

    /** The searchable values, as written in the plugin table. */
    public static function summary(array $drawing): array
    {
        $number = static function (string $name, string $logical) use ($drawing): ?float {
            $v = Deposit::get($drawing, $name, $logical);
            return is_numeric($v) ? (float) $v : null;
        };
        $flag = static function (string $name) use ($drawing): ?int {
            $v = Deposit::get($drawing, $name, "Profile_{$name}");
            return $v === null || $v === '' ? null : (int) (bool) $v;
        };
        $radius = $number('Radius', 'Profile_Radius');

        return [
            'lap_id'        => mb_substr(self::lapId($drawing), 0, 255),
            'radius'        => $radius === null ? null : round($radius, 2),
            'diameter'      => $radius === null ? null : round($radius * 2, 2),
            'rim'           => $flag('Rim'),
            'bottom'        => $flag('Bottom'),
            'lid'           => $flag('Lid'),
            'eve'           => $number('EVE', 'Profile_EVE'),
            'date_created'  => self::minute((string) Deposit::get($drawing, 'Date_Created')),
            'date_modified' => self::minute(self::modified($drawing)),
            'sw_version'    => mb_substr((string) Deposit::get($drawing, 'SW_Version'), 0, 20),
        ];
    }

    /** `2025-01-31T10:20:30.123456` → `2025-01-31 10:20`, for reading. */
    private static function minute(string $date): string
    {
        return mb_substr(str_replace('T', ' ', $date), 0, 16);
    }

    public static function lapId(array $drawing): string
    {
        return trim((string) Deposit::get($drawing, 'Id', 'Custom_Id'));
    }

    public static function profile(array $drawing): string
    {
        return (string) Deposit::get($drawing, 'Profile', 'Profile_Geometry');
    }

    /** What identifies a drawing in every database: when it was made (ids get renamed). */
    public static function uid(array $drawing): string
    {
        $created = (string) Deposit::get($drawing, 'Date_Created');

        return $created !== '' && strlen($created) <= 64
            ? $created
            : hash('sha256', json_encode(Deposit::normalise([self::lapId($drawing), self::profile($drawing)])));
    }

    public static function pack(array $drawing): string
    {
        return base64_encode(gzencode(json_encode($drawing, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR), 6));
    }

    public static function unpack(string $data): array
    {
        return json_decode((string) gzdecode((string) base64_decode($data, true)), true, 512, JSON_THROW_ON_ERROR);
    }
}
