<?php

namespace Tests\Support;

/**
 * Builds small synthetic Deposit databases and LAP archives. Nothing here comes from a real project.
 */
final class LapFixture
{
    /** A 1x1 PNG. */
    public const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    public static function geometry(string $wkt): array
    {
        return ['dtype' => 'DGeometry', 'value' => $wkt];
    }

    public static function resource(string $file, string $original = ''): array
    {
        return ['dtype' => 'DResource', 'value' => ["file:///C:/somewhere%20else/0000/{$file}", $original ?: $file, true, true]];
    }

    /** A drawing; `$photo` is the stored file name, null for a photo that lost its image, false for none. */
    public static function drawing(string $id, string $created, string $modified, string|null|false $photo = false, float $radius = 50.0): array
    {
        $children = [];
        if ($photo !== false) {
            $d = ['Mask' => self::geometry('POLYGON((0 0, 10.123456789 0, 10 10, 0 0))'), 'Scale' => 0.5];
            if ($photo !== null) {
                $d['Image'] = self::resource($photo, 'original.png');
            }
            $children[] = ['Photo', $d];
        }
        return [
            'sample' => [
                'Id' => $id,
                'Radius' => $radius,
                'Rim' => 1,
                'Profile' => self::geometry('POLYGON((0 0, 1 0, 1 1, 0 0))'),
                'Date_Created' => ['dtype' => 'DDateTime', 'value' => $created],
                'Date_Modified' => ['dtype' => 'DDateTime', 'value' => $modified],
                'SW_Version' => '4.0.0',
            ],
            'children' => $children,
        ];
    }

    /** @param list<array> $drawings; a child is [class, descriptors, tags?], a tag [class, descriptors] */
    public static function json(array $drawings, string $sampleClass = 'Sample'): string
    {
        $nodes = $relations = $members = [];
        $n = 0;
        foreach ($drawings as $drawing) {
            $sid = ++$n;
            $nodes[] = ['id' => $sid, 'data' => ['descriptors' => $drawing['sample']]];
            $members[] = ['src' => $sampleClass, 'tgt' => $sid];
            foreach ($drawing['children'] as $child) {
                [$class, $descriptors] = $child;
                $cid = ++$n;
                $nodes[] = ['id' => $cid, 'data' => ['descriptors' => $descriptors]];
                $members[] = ['src' => $class, 'tgt' => $cid];
                $relations[] = ['src' => $sid, 'tgt' => $cid, 'lbl' => 'Drawn'];
                $relations[] = ['src' => $cid, 'tgt' => $sid, 'lbl' => '~Drawn'];
                foreach ($child[2] ?? [] as [$tagClass, $tag]) {
                    $tid = ++$n;
                    $nodes[] = ['id' => $tid, 'data' => ['descriptors' => $tag]];
                    $members[] = ['src' => $tagClass, 'tgt' => $tid];
                    $relations[] = ['src' => $cid, 'tgt' => $tid, 'lbl' => 'Tagged'];
                    $relations[] = ['src' => $tid, 'tgt' => $cid, 'lbl' => '~Tagged'];
                }
            }
        }
        $graph = static fn(array $no, array $re): array => ['directed' => true, 'multigraph' => true, 'graph' => [], 'nodes' => $no, 'relations' => $re];

        return json_encode([
            'object_relation_graph'  => $graph($nodes, $relations),
            'class_relation_graph'   => $graph([], []),
            'class_membership_graph' => $graph([], $members),
            'deposit_version'        => '1.0',
        ], JSON_PRESERVE_ZERO_FRACTION);   // as the LAP writes its numbers
    }

    /** @param array<string, string> $entries entry name => content */
    public static function zip(string $path, array $entries): string
    {
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        foreach ($entries as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();

        return $path;
    }
}
