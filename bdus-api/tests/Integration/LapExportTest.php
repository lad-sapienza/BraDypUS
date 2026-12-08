<?php

namespace Tests\Integration;

use Adbar\Dot;
use Bdus\Controllers\Lap;
use Config\Config;
use Lap\Archive;
use Lap\Deposit;
use Lap\Drawing;
use Lap\Exporter;
use Lap\Importer;
use Lap\Plugin;
use Tests\Support\BdusTestCase;
use Tests\Support\LapFixture as F;

/**
 * The export back to the LAP: what Deposit needs to read it, and that importing it again gives the
 * same drawings and files.
 */
class LapExportTest extends BdusTestCase
{
    private const FIRST   = '2025-01-01T10:00:00';
    private const SECOND  = '2025-01-01T11:00:00';
    private const WAITING = '2025-01-01T12:00:00';

    private static string $dir;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$dir = sys_get_temp_dir() . '/bdus-lap-' . bin2hex(random_bytes(4));
        mkdir(self::$dir);
        static::$db->execInTransaction("UPDATE items SET name = 'INV_001' WHERE id = 1");
        static::$db->execInTransaction("UPDATE items SET name = 'INV_002' WHERE id = 2");
        Plugin::activate(static::$db, static::$cfg, 'items', Plugin::validate(static::$cfg, 'items', ['match_field' => 'name']));
        static::$cfg = new Config(new Dot(), __DIR__ . '/../fixtures/cfg/', static::$db);
    }

    public static function tearDownAfterClass(): void
    {
        exec('rm -rf ' . escapeshellarg(self::$dir));
        parent::tearDownAfterClass();
    }

    private function import(Archive $archive, string $database = 'db.json'): array
    {
        \Auth\Authorization::setAccessProvider(fn() => \Auth\Access::forCurrentUser(static::$db, static::$cfg));
        $importer = new Importer(static::$db, static::$cfg, \Auth\Access::forCurrentUser(static::$db, static::$cfg), self::$dir, 'items', 1);

        return $importer->run($archive, $database, 'season', [], true);
    }

    private function zip(array $entries): Archive
    {
        return Archive::open(F::zip(self::$dir . '/in-' . bin2hex(random_bytes(4)) . '.zip', $entries));
    }

    /** Two photos with the same name and different content, a reconstruction, tags, renamed classes. */
    private function season(): Archive
    {
        $settings = ['dtype' => 'DDict', 'value' => [
            'drawing' => ['show_diameter_text' => true],
            'descriptors' => ['descriptors' => [
                ['Sample.Id', 'Sample.Id'],
                ['Photo_Image', 'Sample.Drawn.Photo.Image'],
                ['RTI_Data', 'Sample.Drawn.RTI.Data'],
            ], 'descriptors_on_drawing' => []],
        ]];
        $first = F::drawing('INV_001 ç', self::FIRST, self::FIRST, 'photo.png', 100.0);
        $first['sample'] += ['Settings' => $settings, 'Reconstruction' => F::resource('recons_1.svg'), 'Lost' => F::resource('gone.svg')];
        $first['children'][] = ['Arc', ['Geometry' => F::geometry('LINESTRING(0 0, 1 1)')], [['Fabric', ['Name' => 'coarse']]]];

        $second = F::drawing('INV_002', self::SECOND, self::SECOND, 'photo.png');
        $second['children'][0][1]['Mask'] = F::geometry('POLYGON((0 0, 5 0, 5 5, 0 0))');
        $second['children'][0][1]['Image'] = ['dtype' => 'DResource', 'value' => ['file:///C:/x/0001/PHOTO.png', 'PHOTO.png', true, true]];
        $second['children'][] = ['Arc', ['Geometry' => F::geometry('LINESTRING(0 0, 2 2)')], [['Fabric', ['Name' => 'coarse']]]];

        return $this->zip([
            'db.json'           => F::json([$first, $second, F::drawing('nowhere', self::WAITING, self::WAITING)]),
            '0000/photo.png'    => base64_decode(F::PNG),
            '0000/PHOTO.png'    => base64_decode(F::PNG) . 'other',
            '0000/recons_1.svg' => '<svg xmlns="http://www.w3.org/2000/svg"/>',
        ]);
    }

    /** @return array<string, array> uid => stored drawing */
    private function stored(): array
    {
        $out = [];
        foreach (static::$db->query('SELECT uid, data FROM bdus_lap_drawings ORDER BY uid', [], 'read') ?: [] as $row) {
            $out[$row['uid']] = Drawing::unpack((string) $row['data']);
        }
        return $out;
    }

    private function export(?array $records = null): array
    {
        $path = self::$dir . '/out.zip';
        @unlink($path);

        return [(new Exporter(static::$db, self::$dir, 'items'))->write($path, $records), $path];
    }

    public function testTheExportIsADatabaseDepositCanLoad(): void
    {
        $this->import($this->season());
        [$result, $path] = $this->export();
        $this->assertSame(['drawings' => 3, 'files' => 3, 'missing' => 0], $result);

        $zip = new \ZipArchive();
        $zip->open($path);
        $text = $zip->getFromName('lap_data.json');
        $db = json_decode($text, false, 512, JSON_THROW_ON_ERROR);

        $this->assertNull($db->local_folder);
        $this->assertEquals(new \stdClass(), $db->queries);
        $this->assertSame([], $db->user_tools);
        $this->assertStringContainsString('"Radius":100.0', $text);
        $this->assertStringContainsString('"descriptors_on_drawing":[]', $text);
        $this->assertStringContainsString('INV_001 \u00e7', $text);

        $classes = array_column($db->class_relation_graph->nodes, 'data', 'id');
        $this->assertGreaterThan(max(array_column($classes, 'order')), $db->max_order);
        $members = array_column($db->class_membership_graph->nodes, 'id');
        $relations = [];
        foreach ($db->object_relation_graph->relations as $r) {
            $relations[] = "{$r->src} {$r->lbl} {$r->tgt}";
        }
        $tags = [];
        foreach ($db->object_relation_graph->nodes as $node) {
            $this->assertIsInt($node->id);
            $this->assertContains($node->id, $members);
            foreach ($node->data->descriptors as $name => $value) {
                // Deposit drops a descriptor whose name is not also a class
                $this->assertArrayHasKey($name, $classes);
                if (($value->dtype ?? null) === 'DResource') {
                    [$url, $file, $isStored] = $value->value;
                    $this->assertTrue($isStored);
                    $this->assertSame($file, basename($url));
                    $this->assertNotFalse($zip->statName(substr($url, strlen('file:///'))));
                }
            }
        }
        foreach ($db->object_relation_graph->relations as $r) {
            $this->assertContains("{$r->tgt} " . (str_starts_with($r->lbl, '~') ? substr($r->lbl, 1) : "~{$r->lbl}") . " {$r->src}", $relations);
            if ($r->lbl === 'Tagged') {
                $tags[$r->tgt] = true;
            }
        }
        $this->assertCount(1, $tags, 'the same tag is one object');
        // Classes the settings name are declared even with no object
        $this->assertContains('Data', $classes['RTI']->descriptors);

        // Names are unique even on a file system that ignores case
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = strtolower(basename($zip->getNameIndex($i)));
        }
        $this->assertSame($names, array_unique($names));
        $zip->close();
    }

    /** @depends testTheExportIsADatabaseDepositCanLoad */
    public function testImportingTheExportGivesTheSameDrawingsAndFiles(): void
    {
        $before = $this->stored();
        $look = static fn(array $d): array => [
            Drawing::hash($d),
            array_values(array_unique(array_column($d['files'], 'sha1'))),
            $d['sample']['Radius'],
            $d['sample']['Id'],
            array_column($d['children'], 'class'),
        ];
        $counts = static fn(array $drawings): array => array_map(static fn(array $d): int => count($d['files']), $drawings);

        [, $path] = $this->export();
        $res = $this->import(Archive::open($path), 'lap_data.json');
        $this->assertSame(3, $res['counts']['identical']);

        static::$db->execInTransaction('DELETE FROM bdus_lap_drawings');
        exec('rm -rf ' . escapeshellarg(self::$dir . '/lap'));
        $res = $this->import(Archive::open($path), 'lap_data.json');

        $this->assertSame(3, $res['counts']['new']);
        $after = $this->stored();
        $this->assertSame(array_keys($before), array_keys($after));
        $this->assertSame($counts($before), $counts($after));
        foreach ($before as $uid => $drawing) {
            $this->assertSame($look($drawing), $look($after[$uid]), $uid);
        }
    }

    /** @depends testImportingTheExportGivesTheSameDrawingsAndFiles */
    public function testOnlyTheDrawingsOfTheRecordsAskedFor(): void
    {
        [$result, $path] = $this->export([2]);
        $this->assertSame(1, $result['drawings']);
        $drawings = Deposit::drawings(Archive::open($path)->json('lap_data.json'));
        $this->assertSame(['INV_002'], array_column(array_column($drawings, 'sample'), 'Id'));

        $this->expectExceptionMessage('lap_nothing_to_export');
        $this->export([]);
    }

    /** An image a later database lost is in the export, on the child that shows it. */
    public function testALostImageIsPutBack(): void
    {
        $uid = '2026-01-01T10:00:00';
        $this->import($this->zip([
            'db.json'      => F::json([F::drawing('kept', $uid, $uid, 'kept.png')]),
            '0000/kept.png' => base64_decode(F::PNG),
        ]));
        $this->import($this->zip(['db.json' => F::json([F::drawing('kept', $uid, '2026-02-01T10:00:00', null)])]));

        [, $path] = $this->export();
        $archive = Archive::open($path);
        $drawings = array_column(Deposit::drawings($archive->json('lap_data.json')), null);
        foreach ($drawings as $d) {
            if ($d['sample']['Id'] === 'kept') {
                $this->assertSame('kept.png', Deposit::resourceName($d['children'][0]['d']['Image']));
                $this->assertTrue($archive->has('lap_data.json', 'kept.png'));
                return;
            }
        }
        $this->fail('not exported');
    }

    public function testALaterVersionReplacesTheReconstruction(): void
    {
        $uid = '2027-01-01T10:00:00';
        $version = function (int $day, string $svg) use ($uid): array {
            $d = F::drawing('recon', $uid, "2027-01-0{$day}T10:00:00", false, 40.0 + $day);
            $d['sample']['Reconstruction'] = F::resource('recons.svg');

            return $this->import($this->zip(['db.json' => F::json([$d]), '0000/recons.svg' => $svg]))['counts'];
        };
        $sha = fn(): string => $this->stored()[$uid]['files']['S|Reconstruction']['sha1'];

        $version(2, '<svg id="a"/>');
        $version(3, '<svg id="b"/>');
        $this->assertSame(sha1('<svg id="b"/>'), $sha());
        // Neither the same version again nor an older one changes it
        $this->assertSame(1, $version(3, '<svg id="b"/>')['identical']);
        $version(1, '<svg id="c"/>');
        $this->assertSame(sha1('<svg id="b"/>'), $sha());
    }

    public function testExportIsForAdministratorsAndFollowsTheSearch(): void
    {
        $call = fn(array $get): array => $this->callController($this->makeController(Lap::class, $get), 'export');
        try {
            $this->setPrivilege(\Auth\Authorization::UPDATE);
            $this->assertSame('not_enough_privilege', $call(['tb' => 'items'])['code']);
        } finally {
            $this->setPrivilege(1);
        }
        $this->assertSame('missing_table', $call(['tb' => 'items_lap'])['code']);
        $this->assertSame('invalid_parameters', $call(['tb' => 'items', 'q' => 'x'])['code']);
        $this->assertSame('lap_nothing_to_export', $call(['tb' => 'items', 'qt' => 'fast', 'q' => 'no such record'])['code']);
    }
}
