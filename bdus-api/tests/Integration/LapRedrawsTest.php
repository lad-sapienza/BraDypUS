<?php

namespace Tests\Integration;

use Adbar\Dot;
use Config\Config;
use Lap\Archive;
use Lap\Exporter;
use Lap\Importer;
use Lap\Plugin;
use Lap\RecordDrawings;
use Tests\Support\BdusTestCase;
use Tests\Support\LapFixture as F;

/**
 * A piece drawn again (Lap\Redraws): with the setting on, the later drawing with the same id replaces the
 * earlier one, which is kept, hidden; with it off nothing changes. Fixture table `items`, matched on `name`.
 */
class LapRedrawsTest extends BdusTestCase
{
    private const OLD = '2025-01-01T10:00:00';
    private const NEW = '2025-09-01T10:00:00';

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

    protected function setUp(): void
    {
        static::$db->query('DELETE FROM bdus_lap_drawings', [], 'boolean');
        static::$db->query('DELETE FROM items_lap', [], 'boolean');
    }

    private function importer(bool $replace = true): Importer
    {
        \Auth\Authorization::setAccessProvider(fn() => \Auth\Access::forCurrentUser(static::$db, static::$cfg));
        $settings = Plugin::settings(static::$cfg, 'items');
        $replace && $settings['replace_by_id'] = true;

        return new Importer(
            static::$db, static::$cfg, \Auth\Access::forCurrentUser(static::$db, static::$cfg),
            self::$dir, 'items', 1, null, $settings
        );
    }

    /** A database of drawings: [id, created, modified?]. */
    private function db(array $drawings): Archive
    {
        $path = F::zip(self::$dir . '/in-' . bin2hex(random_bytes(4)) . '.zip', [
            'db.json' => F::json(array_map(static fn(array $d): array => F::drawing($d[0], $d[1], $d[2] ?? $d[1]), $drawings)),
        ]);

        return Archive::open($path);
    }

    private function import(Archive $archive, bool $replace = true, bool $write = true, array $decisions = []): array
    {
        return $this->importer($replace)->run($archive, 'db.json', 's', $decisions, $write);
    }

    /** uid => superseded_by (or null) */
    private function states(): array
    {
        $out = [];
        foreach (static::$db->query('SELECT uid, superseded_by FROM bdus_lap_drawings ORDER BY uid', [], 'read') ?: [] as $r) {
            $out[$r['uid']] = $r['superseded_by'] ?: null;
        }
        return $out;
    }

    /** Uids that have a row in the plugin table of a record. */
    private function shown(int $record): array
    {
        $uids = array_column(static::$db->query('SELECT lap_uid FROM items_lap WHERE id_link = ? ORDER BY lap_uid', [$record], 'read') ?: [], 'lap_uid');

        return array_values($uids);
    }

    public function testWithTheSettingOffBothDrawingsStay(): void
    {
        $res = $this->import($this->db([['INV_001', self::OLD], ['INV_001', self::NEW]]), false);

        $this->assertSame([self::OLD => null, self::NEW => null], $this->states());
        $this->assertSame([self::OLD, self::NEW], $this->shown(1));
        $this->assertSame(2, $res['counts']['duplicate_id']);
        $this->assertArrayNotHasKey('redraw', $res['counts']);
    }

    public function testALaterDrawingReplacesTheEarlierOneInTheSameFile(): void
    {
        $archive = $this->db([['INV_001', self::OLD], ['INV_001', self::NEW]]);

        $preview = $this->import($archive, true, false);
        $this->assertSame(1, $preview['counts']['redraw']);
        $this->assertSame(1, $preview['counts']['superseded']);
        $this->assertArrayNotHasKey('duplicate_id', $preview['counts'], 'the rule settles it');
        $this->assertSame([], $this->states(), 'a preview writes nothing');

        $this->import($archive);
        $this->assertSame([self::OLD => self::NEW, self::NEW => null], $this->states());
        $this->assertSame([self::NEW], $this->shown(1));
    }

    public function testThePreviewNamesWhatIsReplaced(): void
    {
        $this->import($this->db([['INV_001', self::OLD]]));
        $res = $this->import($this->db([['INV_001', self::NEW]]), true, false);

        $item = $res['items'][0];
        $this->assertSame(self::NEW, $item['uid']);
        $this->assertSame([['uid' => self::OLD, 'created' => '2025-01-01 10:00', 'in_file' => false]], $item['replaces']);
        $this->assertArrayNotHasKey('replaces_other_record', $item);
    }

    public function testTheOrderOfTheImportsDoesNotMatter(): void
    {
        $old = fn() => $this->db([['INV_001', self::OLD]]);
        $new = fn() => $this->db([['INV_001', self::NEW]]);

        $this->import($old());
        $this->import($new());
        $oldFirst = [$this->states(), $this->shown(1)];

        $this->setUp();
        $this->import($new());
        $this->import($old());
        $newFirst = [$this->states(), $this->shown(1)];

        $this->assertSame($oldFirst, $newFirst);
        $this->assertSame([self::OLD => self::NEW, self::NEW => null], $oldFirst[0]);
        $this->assertSame([self::NEW], $oldFirst[1]);
    }

    public function testImportingAgainChangesNothing(): void
    {
        $archive = $this->db([['INV_001', self::OLD], ['INV_001', self::NEW]]);
        $this->import($archive);
        $before = [$this->states(), $this->shown(1)];

        $res = $this->import($archive);

        $this->assertSame($before, [$this->states(), $this->shown(1)]);
        $this->assertSame(2, $res['counts']['identical']);
    }

    public function testCorrectingTheIdOfTheOldOneBringsItBack(): void
    {
        $this->import($this->db([['INV_001', self::OLD], ['INV_001', self::NEW]]));
        $this->assertSame([self::NEW], $this->shown(1));

        // Renamed in the LAP, then imported again: same creation, a later modification.
        $this->import($this->db([['INV_001-D2', self::OLD, '2025-10-01T10:00:00']]));

        $this->assertSame([self::OLD => null, self::NEW => null], $this->states());
        $this->assertSame([self::OLD, self::NEW], $this->shown(1));
    }

    public function testDifferentIdsAreNeverRedraws(): void
    {
        $this->import($this->db([['INV_001-D1', self::OLD], ['INV_001-D2', self::NEW]]));

        $this->assertSame([self::OLD => null, self::NEW => null], $this->states());
        $this->assertSame([self::OLD, self::NEW], $this->shown(1));
    }

    public function testSwitchingTheSettingRecomputesEverything(): void
    {
        $this->import($this->db([['INV_001', self::OLD], ['INV_001', self::NEW]]), false);
        $this->assertSame([self::OLD, self::NEW], $this->shown(1));

        $this->assertSame(['superseded' => 1, 'restored' => 0], $this->importer(true)->refresh());
        $this->assertSame([self::OLD => self::NEW, self::NEW => null], $this->states());
        $this->assertSame([self::NEW], $this->shown(1));

        $this->assertSame(['superseded' => 0, 'restored' => 1], $this->importer(false)->refresh());
        $this->assertSame([self::OLD => null, self::NEW => null], $this->states());
        $this->assertSame([self::OLD, self::NEW], $this->shown(1));
    }

    public function testAnEarlierDrawingOnAnotherRecordIsFlagged(): void
    {
        // Attached by hand to INV_002 although its id says INV_001.
        $this->import($this->db([['INV_001', self::OLD]]), true, true, [self::OLD => ['record_id' => 2]]);
        $this->assertSame([self::OLD], $this->shown(2));

        $res = $this->import($this->db([['INV_001', self::NEW]]), true, false);

        $this->assertTrue($res['items'][0]['replaces_other_record']);
    }

    public function testTheRecordShowsTheCurrentDrawingAndKeepsTheOlderOnes(): void
    {
        $this->import($this->db([['INV_001', self::OLD], ['INV_001', self::NEW]]));
        $drawings = new RecordDrawings(static::$db, static::$cfg, self::$dir, 'items');

        $current = $drawings->all(1);
        $older   = $drawings->older(1);

        $this->assertCount(1, $current);
        $this->assertSame('INV_001', $current[0]['caption']);
        $this->assertCount(1, $older);
        $this->assertSame('2025-09-01 10:00', $older[0]['superseded_by']);
        $this->assertSame('INV_001', $older[0]['caption']);

        $svg = $drawings->svg(1, $older[0]['id'], ['scale' => 1, 'photo' => false]);
        $this->assertStringContainsString('<svg', $svg['svg']);
    }

    public function testTheSheetsTakeOnlyTheCurrentDrawing(): void
    {
        $this->import($this->db([['INV_001', self::OLD], ['INV_001', self::NEW]]));
        $drawings = new RecordDrawings(static::$db, static::$cfg, self::$dir, 'items');

        $this->assertCount(1, iterator_to_array($drawings->forExport(1, ['scale' => 1, 'photo' => false]), false));
    }

    public function testTheExportKeepsEveryVersion(): void
    {
        $this->import($this->db([['INV_001', self::OLD], ['INV_001', self::NEW]]));
        $path = self::$dir . '/out.zip';
        @unlink($path);

        $result = (new Exporter(static::$db, self::$dir, 'items'))->write($path, [1]);

        $this->assertSame(2, $result['drawings']);
    }

    public function testWaitingDrawingsAreComparedToo(): void
    {
        $this->import($this->db([['NOBODY', self::OLD], ['NOBODY', self::NEW]]));

        $this->assertSame([self::OLD => self::NEW, self::NEW => null], $this->states());
    }

    public function testSettingIsKeptOnlyWhenOn(): void
    {
        $on = Plugin::validate(static::$cfg, 'items', ['match_field' => 'name', 'replace_by_id' => true]);
        $off = Plugin::validate(static::$cfg, 'items', ['match_field' => 'name']);

        $this->assertTrue($on['replace_by_id']);
        $this->assertArrayNotHasKey('replace_by_id', $off);
    }
}
