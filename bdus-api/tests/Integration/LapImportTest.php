<?php

namespace Tests\Integration;

use Config\Config;
use Bdus\Controllers\Lap;
use Config\ToDB;
use Adbar\Dot;
use Lap\Archive;
use Lap\Importer;
use Lap\LapException;
use Lap\Plugin;
use Tests\Support\BdusTestCase;
use Tests\Support\LapFixture as F;

/**
 * The LAP plugin on the fixture table `items`, matched on `name`: activation, preview, import,
 * merge rules (re-import, older databases, lost images), pending drawings and untrusted archives.
 */
class LapImportTest extends BdusTestCase
{
    private static string $dir;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$dir = sys_get_temp_dir() . '/bdus-lap-' . bin2hex(random_bytes(4));
        mkdir(self::$dir);
        static::$db->execInTransaction("UPDATE items SET name = 'INV_001' WHERE id = 1");
        static::$db->execInTransaction("UPDATE items SET name = 'INV_002 ' WHERE id = 2");
        Plugin::activate(static::$db, static::$cfg, 'items', Plugin::validate(static::$cfg, 'items', ['match_field' => 'name']));
        self::reloadConfig();
    }

    public static function tearDownAfterClass(): void
    {
        exec('rm -rf ' . escapeshellarg(self::$dir));
        parent::tearDownAfterClass();
    }

    private static function reloadConfig(): void
    {
        static::$cfg = new Config(new Dot(), __DIR__ . '/../fixtures/cfg/', static::$db);
    }

    private function importer(): Importer
    {
        \Auth\Authorization::setAccessProvider(fn() => \Auth\Access::forCurrentUser(static::$db, static::$cfg));

        return new Importer(static::$db, static::$cfg, \Auth\Access::forCurrentUser(static::$db, static::$cfg), self::$dir, 'items', 1);
    }

    private function upload(string $bytes): Archive
    {
        file_put_contents(self::$dir . '/upload', $bytes);

        return Archive::open(self::$dir . '/upload');
    }

    private function zip(array $entries): Archive
    {
        return $this->upload((string) file_get_contents(F::zip(self::$dir . '/in.zip', $entries)));
    }

    private function rows(string $sql): array
    {
        return static::$db->query($sql, [], 'read') ?: [];
    }

    /** The season as recorded: descriptive ids, with its images. */
    private function season(): Archive
    {
        $empty = F::drawing('', '2025-01-01T12:00:00', '2025-01-01T12:00:00');
        unset($empty['sample']['Profile']);

        return $this->zip([
            'db.json' => F::json([
                F::drawing('trench 1 sherd 1', '2025-01-01T10:00:00', '2025-01-01T10:00:00', 'photo1.png'),
                F::drawing('trench 1 sherd 2', '2025-01-01T11:00:00', '2025-01-01T11:00:00'),
                $empty,
            ]),
            '0000/photo1.png' => base64_decode(F::PNG),
        ]);
    }

    /** The same drawings later: renamed ids, and the image lost. */
    private function renamed(): string
    {
        return F::json([
            F::drawing('INV_001-D1', '2025-01-01T10:00:00', '2025-06-01T10:00:00', false),
            F::drawing('INV_002', '2025-01-01T11:00:00', '2025-06-01T10:00:00'),
        ]);
    }

    public function testActivationCreatesThePluginAndKeepsItsSettings(): void
    {
        self::reloadConfig();
        $this->assertContains('items_lap', static::$cfg->get('tables.items.plugin'));
        $this->assertSame(
            ['match_field' => 'name', 'photo_keyword' => 'lap', 'strip_suffix' => true, 'table' => 'items_lap'],
            Plugin::settings(static::$cfg, 'items')
        );
    }

    public function testUnknownMatchFieldAndBadKeywordAreRefused(): void
    {
        foreach ([['match_field' => 'nope'], ['match_field' => 'name', 'photo_keyword' => 'a,b']] as $in) {
            try {
                Plugin::validate(static::$cfg, 'items', $in);
                $this->fail('accepted');
            } catch (LapException $e) {
                $this->assertStringStartsWith('lap_', $e->getMessage());
            }
        }
    }

    /** @depends testActivationCreatesThePluginAndKeepsItsSettings */
    public function testPreviewWritesNothing(): void
    {
        $res = $this->importer()->run($this->season(), 'db.json', 's', [], false);

        $this->assertSame(2, $res['counts']['new']);
        $this->assertSame(1, $res['counts']['empty']);
        $this->assertSame(2, $res['counts']['no_record']);
        $this->assertSame([], $this->rows('SELECT id FROM bdus_lap_drawings'));
        $this->assertSame([], $this->rows("SELECT id FROM bdus_files WHERE keywords = 'lap'"));
    }

    /** @depends testPreviewWritesNothing */
    public function testImportStoresPendingDrawingsAndTaggedPhotosUnchanged(): void
    {
        $this->importer()->run($this->season(), 'db.json', 'season', [], true);

        $this->assertCount(2, $this->rows('SELECT id FROM bdus_lap_drawings WHERE record_id IS NULL'));
        $files = $this->rows("SELECT uuid, ext FROM bdus_files WHERE keywords = 'lap'");
        $this->assertCount(1, $files);
        $this->assertSame(base64_decode(F::PNG), file_get_contents(self::$dir . "/files/{$files[0]['uuid']}.png"));
    }

    /** @depends testImportStoresPendingDrawingsAndTaggedPhotosUnchanged */
    public function testImportingAgainChangesNothing(): void
    {
        $before = $this->rows('SELECT * FROM bdus_lap_drawings ORDER BY id');
        $res = $this->importer()->run($this->season(), 'db.json', 'season', [], true);

        $this->assertSame(2, $res['counts']['identical']);
        $this->assertSame($before, $this->rows('SELECT * FROM bdus_lap_drawings ORDER BY id'));
        $this->assertCount(1, $this->rows("SELECT id FROM bdus_files WHERE keywords = 'lap'"));
    }

    /** @depends testImportingAgainChangesNothing */
    public function testNewerDatabaseUpdatesAttachesAndKeepsTheImageItLost(): void
    {
        $res = $this->importer()->run($this->upload($this->renamed()), '', 'renamed', [], true);

        $this->assertSame(2, $res['counts']['updated']);
        $this->assertSame(2, $res['counts']['matched']); // suffix stripped, trailing space ignored

        $rows = $this->rows('SELECT id_link, lap_id, source, diameter FROM items_lap ORDER BY id_link');
        $this->assertSame(['INV_001-D1', 'INV_002'], array_column($rows, 'lap_id'));
        $this->assertSame([1, 2], array_map('intval', array_column($rows, 'id_link')));
        $this->assertEquals(100.0, $rows[0]['diameter']);
        $this->assertCount(1, $this->rows(
            "SELECT l.id FROM bdus_file_links l JOIN bdus_files f ON f.id = l.file_id
              WHERE f.keywords = 'lap' AND l.table_name = 'items' AND l.record_id = 1"
        ));
    }

    /** @depends testNewerDatabaseUpdatesAttachesAndKeepsTheImageItLost */
    public function testOlderDatabaseDoesNotOverwrite(): void
    {
        $res = $this->importer()->run($this->season(), 'db.json', 'season', [], true);

        $this->assertSame(2, $res['counts']['older']);
        $this->assertSame(['INV_001-D1', 'INV_002'], array_column($this->rows('SELECT lap_id FROM items_lap ORDER BY id_link'), 'lap_id'));
        $this->assertCount(2, $this->rows('SELECT id FROM items_lap'));
    }

    /** @depends testOlderDatabaseDoesNotOverwrite */
    public function testSameIdOnAnotherDrawingIsReportedAndBothAreKept(): void
    {
        $other = F::json([F::drawing('INV_002', '2026-01-01T10:00:00', '2026-01-01T10:00:00', false, 20.0)]);
        $res = $this->importer()->run($this->upload($other), '', 'other', [], true);

        $this->assertSame(1, $res['counts']['duplicate_id']);
        $this->assertCount(2, $this->rows('SELECT id FROM items_lap WHERE id_link = 2'));
    }

    /** @depends testSameIdOnAnotherDrawingIsReportedAndBothAreKept */
    public function testPendingDrawingGetsARecordOnRequestAndBothDrawingsShareIt(): void
    {
        $two = F::json([
            F::drawing('INV_900-D1', '2026-02-01T10:00:00', '2026-02-01T10:00:00'),
            F::drawing('INV_900-D2', '2026-02-01T11:00:00', '2026-02-01T11:00:00'),
        ]);
        $this->importer()->run($this->upload($two), '', 'two', [], true);
        $this->assertCount(2, $this->importer()->pending());

        $done = $this->importer()->attachPending([
            '2026-02-01T10:00:00' => ['create' => true],
            '2026-02-01T11:00:00' => ['create' => true],
        ]);

        $this->assertSame(2, $done);
        $created = $this->rows("SELECT id FROM items WHERE name = 'INV_900'");
        $this->assertCount(1, $created);
        $this->assertCount(2, $this->rows("SELECT id FROM items_lap WHERE id_link = {$created[0]['id']}"));
        $this->assertSame([], $this->importer()->pending());
    }

    /** @depends testPendingDrawingGetsARecordOnRequestAndBothDrawingsShareIt */
    public function testAFailedImportLeavesNothingBehind(): void
    {
        $zip = $this->zip([
            'db.json' => F::json([
                F::drawing('x', '2027-01-01T10:00:00', '2027-01-01T10:00:00', 'good.png'),
                F::drawing('y', '2027-01-01T11:00:00', '2027-01-01T11:00:00', 'bad.png'),
            ]),
            '0000/good.png' => base64_decode(F::PNG),
            '0000/bad.png'  => '<?php echo 1;',
        ]);
        $files = count(glob(self::$dir . '/files/*'));
        $drawings = count($this->rows('SELECT id FROM bdus_lap_drawings'));

        try {
            $this->importer()->run($zip, 'db.json', 's', [], true);
            $this->fail('accepted');
        } catch (LapException $e) {
            $this->assertSame('lap_not_an_image', $e->getMessage());
        }
        $this->assertCount($files, glob(self::$dir . '/files/*'));
        $this->assertCount($drawings, $this->rows('SELECT id FROM bdus_lap_drawings'));
    }

    public function testArchiveIsNotTrusted(): void
    {
        $zip = $this->zip([
            'db.json'              => F::json([]),
            '_backup/old.json'     => F::json([]),
            '0000/../../evil.png'  => 'x',
            'other/0000/there.png' => 'x',
        ]);
        $this->assertSame(['db.json'], $zip->databases());
        $this->assertNull($zip->resource('db.json', '../../evil.png'));
        $this->assertNull($zip->resource('db.json', 'there.png'));

        foreach (['_backup/old.json', '../db.json'] as $entry) {
            try {
                $zip->json($entry);
                $this->fail($entry);
            } catch (LapException $e) {
                $this->assertSame('lap_database_not_found', $e->getMessage());
            }
        }
    }

    public function testNeitherPickleNorTheOldFormatIsRead(): void
    {
        foreach (["\x80\x04\x95pickle" => 'lap_not_json', '{"classes":{}}' => 'lap_old_format', '{"a":1}' => 'lap_not_deposit'] as $bytes => $code) {
            try {
                $this->importer()->run($this->upload((string) $bytes), '', 's', [], false);
                $this->fail($code);
            } catch (LapException $e) {
                $this->assertSame($code, $e->getMessage());
            }
        }
    }

    /** As the interface does: sent to /api/upload in pieces, opened, imported. */
    public function testAnUploadedArchiveIsOpenedAndRemovedOnceImported(): void
    {
        $bytes = (string) file_get_contents(F::zip(self::$dir . '/in.zip', [
            'db.json' => F::json([F::drawing('INV_001', '2029-01-01T12:00:00', '2029-01-01T12:00:00')]),
        ]));
        $temp   = \Upload\Temp::forCurrentUser();
        $upload = null;
        foreach (str_split($bytes, (int) ceil(strlen($bytes) / 3)) as $i => $chunk) {
            file_put_contents(self::$dir . '/chunk', $chunk);
            $upload = $temp->addChunk($upload, $i, self::$dir . '/chunk');
        }

        $call = fn(string $method, array $post): array => $this->callController(
            $this->makeController(Lap::class, ['tb' => 'items'], $post),
            $method
        );
        $opened = $call('open', ['upload_id' => $upload]);
        $this->assertSame(['db.json'], $opened['databases']);

        $post = ['temp_id' => $opened['temp_id'], 'database' => 'db.json'];
        $this->assertSame('success', $call('preview', $post)['status']);
        $this->assertSame('lap_imported', $call('run', $post)['code']);
        $this->assertSame('upload_not_found', $call('preview', $post)['code']);
    }

    public function testRenamingTheTableKeepsPluginAndDrawings(): void
    {
        $count = fn(string $tb): int => (int) $this->rows("SELECT COUNT(*) AS n FROM bdus_lap_drawings WHERE table_name = '{$tb}'")[0]['n'];
        $this->importer()->run($this->season(), 'db.json', 'season', [], true);
        $before = $count('items');
        $this->assertGreaterThan(0, $before);

        ToDB::renameTable(static::$db, 'items', 'things');
        try {
            self::reloadConfig();
            $this->assertSame('items_lap', Plugin::tableName(static::$cfg, 'things'));
            $this->assertSame($before, $count('things'));
        } finally {
            ToDB::renameTable(static::$db, 'things', 'items');
            self::reloadConfig();
        }
    }

    public function testImportIsForAdministratorsAndActivationForSuperAdministrators(): void
    {
        $calls = [
            ['open', 20], ['preview', 20], ['run', 20], ['pending', 20], ['attach', 20],
            ['activate', 10], ['deactivate', 10],
        ];
        try {
            foreach ($calls as [$method, $privilege]) {
                $this->setPrivilege($privilege);
                $res = $this->callController($this->makeController(Lap::class, ['tb' => 'items']), $method);
                $this->assertSame('not_enough_privilege', $res['code'], $method);
            }
        } finally {
            $this->setPrivilege(1);
        }
    }

    /** One drawing, as it is after an edit made on day `$day` of 2028. */
    private function edited(string $id, string $created, int $day, array $decisions = [], string|false $photo = false): array
    {
        $zip = $this->zip(['db.json' => F::json([F::drawing($id, $created, "2028-01-0{$day}T10:00:00", $photo)])]
            + ($photo ? ['0000/' . $photo => base64_decode(F::PNG)] : []));

        return $this->importer()->run($zip, 'db.json', 'typos', $decisions, true)['items'][0];
    }

    private function recordsOf(string $uid): array
    {
        return array_map('intval', array_column($this->rows("SELECT id_link FROM items_lap WHERE lap_uid = '{$uid}'"), 'id_link'));
    }

    public function testMisspeltIdWaitsWithASuggestionAndAttachesOnceCorrected(): void
    {
        $uid  = '2027-01-01T10:00:00';
        $item = $this->edited('inv-1', $uid, 1);
        $this->assertSame('no_record', $item['match']);
        $this->assertSame(['INV_001'], $item['suggestions']);
        $pending = array_column($this->importer()->pendingReport(), null, 'uid');
        $this->assertSame(['INV_001'], $pending[$uid]['suggestions']);

        $this->assertSame('matched', $this->edited('INV_001', $uid, 2)['match']);
        $this->assertSame([1], $this->recordsOf($uid));
        $this->assertSame('identical', $this->edited('INV_001', $uid, 2)['status']);
    }

    public function testCorrectedIdMovesADrawingAttachedByTheWrongOne(): void
    {
        $uid   = '2027-02-01T10:00:00';
        $links = fn(int $record): int => count($this->rows(
            "SELECT l.id FROM bdus_file_links l JOIN bdus_files f ON f.id = l.file_id
              WHERE f.description LIKE 'LAP %' AND f.filename = 'moving' AND l.table_name = 'items' AND l.record_id = {$record}"
        ));
        $this->edited('INV_002', $uid, 1, [], 'moving.png');
        $this->assertSame([2], $this->recordsOf($uid));
        $this->assertSame(1, $links(2));

        $item = $this->edited('INV_001', $uid, 2, [], 'moving.png');
        $this->assertSame('moved', $item['match']);
        $this->assertSame(2, $item['from_record']);
        $this->assertSame([1], $this->recordsOf($uid));
        $this->assertSame([0, 1], [$links(2), $links(1)]);

        $this->assertSame('identical', $this->edited('INV_001', $uid, 2, [], 'moving.png')['status']);
        $this->assertSame('older', $this->edited('INV_002', $uid, 1, [], 'moving.png')['status']);
        $this->assertSame([1], $this->recordsOf($uid));
    }

    public function testDrawingAttachedByHandIsNeverMoved(): void
    {
        $uid = '2027-03-01T10:00:00';
        $this->edited('scribble', $uid, 1, [$uid => ['record_id' => 2]]);

        $item = $this->edited('INV_001', $uid, 2);
        $this->assertSame('attached', $item['match']);
        $this->assertTrue($item['id_differs']);
        $this->assertSame([2], $this->recordsOf($uid));
    }
}
