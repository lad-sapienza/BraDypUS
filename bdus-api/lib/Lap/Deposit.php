<?php

/**
 * @copyright 2007-2026 Julian Bogdani
 * @license AGPL-3.0; see LICENSE
 */

declare(strict_types=1);

namespace Lap;

/**
 * Reads the drawings out of a Deposit database saved as JSON (the format the Laser Aided Profiler
 * stores its data in). Only JSON is read: the Pickle format is never deserialised.
 *
 * A drawing is returned as it is in the source, so that nothing is lost:
 *   sample    { descriptor: value }                    the Sample object
 *   children  [ { class, rel, d: {descriptor: value}, tags: [ {class, d} ] } ]
 *   map       { logical name: physical path }          from Sample.Settings
 *
 * The LAP lets users rename classes and descriptors: `map` says where each logical value is, and
 * get() reads through it.
 */
final class Deposit
{
    /**
     * @return list<array{sample: array, children: list<array>, map: array<string, string>}>
     * @throws LapException
     */
    public static function drawings(string $json): array
    {
        $db = json_decode($json, true);
        unset($json);
        if (!is_array($db)) {
            throw new LapException('lap_not_json');
        }
        if (isset($db['classes'])) {
            throw new LapException('lap_old_format');
        }
        foreach (['object_relation_graph', 'class_membership_graph'] as $key) {
            if (!isset($db[$key]['nodes'], $db[$key]['relations'])) {
                throw new LapException('lap_not_deposit');
            }
        }

        $objects = [];
        foreach ($db['object_relation_graph']['nodes'] as $node) {
            $objects[$node['id']] = $node['data']['descriptors'] ?? $node['descriptors'] ?? [];
        }

        // Class membership: class names are strings, objects are integers.
        $classOf = [];
        $members = [];
        foreach ($db['class_membership_graph']['relations'] as $rel) {
            if (is_string($rel['src']) && is_int($rel['tgt']) && !str_starts_with((string) ($rel['lbl'] ?? ''), '~')) {
                $classOf[$rel['tgt']] ??= $rel['src'];
                $members[$rel['src']][] = $rel['tgt'];
            }
        }

        $related = [];
        foreach ($db['object_relation_graph']['relations'] as $rel) {
            if (!str_starts_with((string) $rel['lbl'], '~')) {
                $related[$rel['src']][] = [(string) $rel['lbl'], $rel['tgt']];
            }
        }
        unset($db);

        $drawings = [];
        foreach ($members[self::sampleClass($members, $objects)] ?? [] as $oid) {
            $sample = $objects[$oid] ?? [];
            $children = [];
            foreach ($related[$oid] ?? [] as [$label, $childId]) {
                $tags = [];
                foreach ($related[$childId] ?? [] as [, $tagId]) {
                    $tags[] = ['class' => $classOf[$tagId] ?? '', 'd' => $objects[$tagId] ?? []];
                }
                $children[] = [
                    'class' => $classOf[$childId] ?? '',
                    'rel'   => $label,
                    'd'     => $objects[$childId] ?? [],
                    'tags'  => $tags,
                ];
            }
            $drawings[] = ['sample' => $sample, 'children' => $children, 'map' => self::map($sample)];
        }

        return $drawings;
    }

    /** `Sample`, or, when the user renamed it, the class whose objects carry the LAP settings. */
    private static function sampleClass(array $members, array $objects): string
    {
        if (isset($members['Sample'])) {
            return 'Sample';
        }
        foreach ($members as $class => $ids) {
            foreach ($objects[$ids[0]] ?? [] as $value) {
                if (isset($value['value']['descriptors']['descriptors'])) {
                    return (string) $class;
                }
            }
        }
        throw new LapException('lap_no_drawings');
    }

    /** { logical: physical path } as declared in Sample.Settings; empty when there is none. */
    private static function map(array $sample): array
    {
        foreach ($sample as $value) {
            $pairs = $value['value']['descriptors']['descriptors'] ?? null;
            if (is_array($pairs)) {
                $map = [];
                foreach ($pairs as $pair) {
                    if (isset($pair[0], $pair[1])) {
                        $map[(string) $pair[0]] = (string) $pair[1];
                    }
                }
                return $map;
            }
        }
        return [];
    }

    /**
     * A value of the Sample, by its default descriptor name (`Id`, `Radius`, …).
     * `$logical` is the LAP's own name for it (`Custom_Id`, `Profile_Radius`, …).
     */
    public static function get(array $drawing, string $name, ?string $logical = null): mixed
    {
        $path = $drawing['map'][$logical ?? $name] ?? null;
        if ($path !== null && substr_count($path, '.') === 1) {
            $name = substr($path, strpos($path, '.') + 1);
        }
        $value = $drawing['sample'][$name] ?? null;

        // DDateTime, DGeometry and the like are wrapped: { dtype, value }
        return is_array($value) && array_key_exists('value', $value) ? $value['value'] : $value;
    }

    /** The default name (`Photo`, `Detail`, …) of a child class, whatever the user called it. */
    public static function canonicalClass(array $drawing, string $class): string
    {
        foreach ($drawing['map'] as $logical => $path) {
            $parts = explode('.', $path);
            if (count($parts) === 4 && $parts[2] === $class) {
                return explode('_', $logical)[0];
            }
        }
        return $class;
    }

    public static function isResource(mixed $value): bool
    {
        return is_array($value) && ($value['dtype'] ?? null) === 'DResource' && is_array($value['value'] ?? null);
    }

    /**
     * The name of the file a resource points to: the last part of its URL (the second element of the
     * value is the name the file had before Deposit stored it, which can differ).
     */
    public static function resourceName(array $resource): string
    {
        $url  = (string) ($resource['value'][0] ?? '');
        $path = rawurldecode((string) preg_replace('/[?#].*$/', '', $url));
        $name = basename(str_replace('\\', '/', $path));

        return $name !== '' ? $name : basename((string) ($resource['value'][1] ?? ''));
    }

    /**
     * A value as compared between two databases: numbers rounded, because the LAP rewrites
     * coordinates with a different last digit; resources left out, since a database may have lost
     * them without the drawing having changed.
     */
    public static function normalise(mixed $value): mixed
    {
        if (is_float($value)) {
            return round($value, 4);
        }
        if (is_string($value)) {
            return (string) preg_replace_callback(
                '/-?\d+\.\d+(e-?\d+)?/i',
                static fn(array $m): string => (string) (round((float) $m[0], 4) + 0.0),
                $value
            );
        }
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                if (!self::isResource($v)) {
                    $out[$k] = self::normalise($v);
                }
            }
            if (!array_is_list($value)) {
                ksort($out);
            }
            return $out;
        }
        return $value;
    }
}
