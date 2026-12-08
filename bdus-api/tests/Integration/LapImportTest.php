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
            ['match_field' => 'name', 'suffix' => '-D{n}', 'table' => 'items_lap'],
            Plugin::settings(static::$cfg, 'items')
        );
    }

    public function testUnknownMatchFieldIsRefused(): void
    {
        foreach ([['match_field' => 'nope'], []] as $in) {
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
        $this->assertSame([], $this->kept());
    }

    /** @depends testPreviewWritesNothing */
    public function testImportStoresPendingDrawingsAndTheirPhotosUnchanged(): void
    {
        $appFiles = fn(): array => [
            $this->rows('SELECT id FROM bdus_files ORDER BY id'),
            $this->rows('SELECT id FROM bdus_file_links ORDER BY id'),
        ];
        $before = $appFiles();
        $this->importer()->run($this->season(), 'db.json', 'season', [], true);

        $this->assertCount(2, $this->rows('SELECT id FROM bdus_lap_drawings WHERE record_id IS NULL'));
        $this->assertCount(1, $this->kept());
        $this->assertSame(base64_decode(F::PNG), file_get_contents($this->kept()[0]));
        // Working material of the drawing: not a file of the application
        $this->assertSame($before, $appFiles());
    }

    /** @depends testImportStoresPendingDrawingsAndTheirPhotosUnchanged */
    public function testImportingAgainChangesNothing(): void
    {
        $before = $this->rows('SELECT * FROM bdus_lap_drawings ORDER BY id');
        $res = $this->importer()->run($this->season(), 'db.json', 'season', [], true);

        $this->assertSame(2, $res['counts']['identical']);
        $this->assertSame($before, $this->rows('SELECT * FROM bdus_lap_drawings ORDER BY id'));
        $this->assertCount(1, $this->kept());
    }

    /** @depends testImportingAgainChangesNothing */
    public function testNewerDatabaseUpdatesAttachesAndKeepsTheImageItLost(): void
    {
        $links = fn(): array => $this->rows('SELECT id FROM bdus_file_links ORDER BY id');
        $before = $links();
        $res = $this->importer()->run($this->upload($this->renamed()), '', 'renamed', [], true);

        $this->assertSame(2, $res['counts']['updated']);
        $this->assertSame(2, $res['counts']['matched']); // suffix stripped, trailing space ignored

        $rows = $this->rows('SELECT id_link, lap_id, source, diameter FROM items_lap ORDER BY id_link');
        $this->assertSame(['INV_001-D1', 'INV_002'], array_column($rows, 'lap_id'));
        $this->assertSame([1, 2], array_map('intval', array_column($rows, 'id_link')));
        $this->assertEquals(100.0, $rows[0]['diameter']);
        // The stored drawing still has the photo the newer database does not carry
        $this->assertSame(1, $this->photosOf('2025-01-01T10:00:00'));
        // Attaching a drawing to a record gives the record no file
        $this->assertSame($before, $links());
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
            // Not the bytes already kept, so that the failed import has a file of its own to remove
            '0000/good.png' => base64_decode(F::PNG) . 'other',
            '0000/bad.png'  => '<?php echo 1;',
        ]);
        $files = $this->kept();
        $drawings = count($this->rows('SELECT id FROM bdus_lap_drawings'));

        try {
            $this->importer()->run($zip, 'db.json', 's', [], true);
            $this->fail('accepted');
        } catch (LapException $e) {
            $this->assertSame('lap_not_an_image', $e->getMessage());
        }
        $this->assertSame($files, $this->kept());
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

    /** @depends testNewerDatabaseUpdatesAttachesAndKeepsTheImageItLost */
    public function testDrawingsOfARecordAreListedCaptionedAndDrawn(): void
    {
        $drawings = new \Lap\RecordDrawings(static::$db, static::$cfg, self::$dir, 'items');
        $list = array_column($drawings->all(1), null, 'lap_id');

        // The value of the match field, with the -D1 of the LAP id
        $first = $list['INV_001-D1'];
        $this->assertSame('INV_001-D1', $first['caption']);
        $this->assertSame(1, $first['photos']);
        // What the drawing says goes with it, and the schema marks the table it is also summarised in
        foreach (['diameter', 'rim', 'bottom', 'lid', 'eve', 'date_created', 'date_modified', 'sw_version'] as $key) {
            $this->assertArrayHasKey($key, $first);
        }
        $schema = (new \Config\TableSchema(static::$cfg))->describe('items');
        $this->assertTrue($schema['plugins']['items_lap']['lap']);
        $this->assertArrayNotHasKey('lap', $schema['plugins']['tags']);
        $hidden = array_column((new \Config\TableSchema(static::$cfg))->fields('items_lap'), 'hide', 'name');
        $this->assertTrue($hidden['lap_uid']);
        $this->assertFalse($hidden['lap_id']);
        // Several drawings of one record never share a caption
        $captions = array_column($drawings->all(1), 'caption');
        $this->assertSame(array_unique($captions), $captions);
        $this->assertSame(1, $drawings->recordOf($first['id']));
        $this->assertStringContainsString('>INV_001-D1</text>', $drawings->svg(1, $first['id'], [])['svg']);

        $this->expectExceptionMessage('lap_drawing_not_found');
        $drawings->svg(2, $first['id'], []);
    }

    /** @depends testNewerDatabaseUpdatesAttachesAndKeepsTheImageItLost */
    public function testTheCaptionTemplateAndTheMetadataComeFromTheRecord(): void
    {
        $drawings = new \Lap\RecordDrawings(static::$db, static::$cfg, self::$dir, 'items');
        $id = array_column($drawings->all(1), 'id', 'lap_id')['INV_001-D1'];
        $svg = $drawings->svg(1, $id, ['app' => 'demo', 'scale' => 3, 'style' => [
            'caption'  => ['template' => "{{name}} [({{nothing}})] [Ø {{ lap.diameter_cm }} cm]\nscale 1:{{scale}}"],
            'metadata' => ['fields' => ['name', 'gone'], 'rights' => 'CC BY <4.0>'],
        ]]);

        $xml = simplexml_load_string($svg['svg']);
        $xml->registerXPathNamespace('s', 'http://www.w3.org/2000/svg');
        $xml->registerXPathNamespace('dc', 'http://purl.org/dc/elements/1.1/');
        $xml->registerXPathNamespace('bdus', \Lap\Renderer::NAMESPACE);
        $this->assertSame(
            ['INV_001  Ø 10.0 cm', 'scale 1:3'],
            array_map('strval', $xml->xpath('//s:g[@id="caption"]/s:text'))
        );
        $one = static fn(string $path): string => (string) ($xml->xpath("//{$path}")[0] ?? '');
        $this->assertSame('/demo/record/items/1', $one('dc:source'));
        $this->assertSame('CC BY <4.0>', $one('dc:rights'));
        $this->assertSame('2025-01-01T10:00:00', $one('dc:identifier'));
        $this->assertSame('1:3', $one('bdus:scale'));
        // Only the chosen fields the table has
        $this->assertCount(1, $xml->xpath('//bdus:field'));
        $this->assertSame('INV_001', $one('bdus:field'));
        // The file is still named after the short caption
        $this->assertSame('INV_001-D1', $svg['caption']);
    }

    /** @depends testNewerDatabaseUpdatesAttachesAndKeepsTheImageItLost */
    public function testTheStyleIsStoredWithTheTableAndSurvivesTheSettings(): void
    {
        $stored = Plugin::saveStyle(static::$db, static::$cfg, 'items', [
            'axis' => ['colour' => '#ff0000', 'width' => 0.3], 'rim' => ['visible' => true],
        ]);
        self::reloadConfig();
        $this->assertSame(['axis' => ['colour' => '#ff0000']], $stored);
        $this->assertSame($stored, Plugin::settings(static::$cfg, 'items')['style']);

        Plugin::activate(static::$db, static::$cfg, 'items', Plugin::validate(static::$cfg, 'items', ['match_field' => 'name']));
        self::reloadConfig();
        $this->assertSame($stored, Plugin::settings(static::$cfg, 'items')['style']);

        $drawings = new \Lap\RecordDrawings(static::$db, static::$cfg, self::$dir, 'items');
        $this->assertStringContainsString('stroke="#ff0000"', $drawings->svg(1, $drawings->all(1)[0]['id'], [])['svg']);

        // Back to the defaults: nothing is kept
        Plugin::saveStyle(static::$db, static::$cfg, 'items', []);
        self::reloadConfig();
        $this->assertArrayNotHasKey('style', Plugin::settings(static::$cfg, 'items'));
    }

    public function testTheSuffixFollowsTheRuleOfTheProject(): void
    {
        $split = static fn(string $form, string $id): array => \Lap\Suffix::of(['suffix' => $form])->split($id);

        $this->assertSame(['INV_12', 2], $split('-D{n}', 'INV_12-d2'));
        $this->assertSame(['INV_12', 3], $split('_{n}', 'INV_12_3'));
        $this->assertSame(['INV 12', 4], $split(' ({n})', 'INV 12 (4)'));
        $this->assertSame(['INV_12', null], $split('.{n}', 'INV_12'));
        $this->assertSame(['INV_12-D1', null], $split('', 'INV_12-D1'));
        // Nothing would be left of the value
        $this->assertSame(['-D1', null], $split('-D{n}', '-D1'));

        foreach (['{n}', '-D', '{n}{n}', "\x01{n}", str_repeat('x', 20) . '{n}', 7] as $bad) {
            try {
                \Lap\Suffix::check($bad);
                $this->fail((string) json_encode($bad));
            } catch (LapException $e) {
                $this->assertSame('lap_suffix_invalid', $e->getMessage());
            }
        }
    }

    /** @depends testNewerDatabaseUpdatesAttachesAndKeepsTheImageItLost */
    public function testTheSettingKeepsTheSuffixAndWarnsOfAmbiguousForms(): void
    {
        $settings = Plugin::validate(static::$cfg, 'items', ['match_field' => 'name', 'suffix' => '.{n}']);
        $this->assertSame('.{n}', $settings['suffix']);
        // INV_001 and INV_002 read as drawings 1 and 2 of INV
        $this->assertSame(0, Plugin::resembling(static::$db, 'items', $settings));
        $this->assertGreaterThanOrEqual(2, Plugin::resembling(static::$db, 'items', ['suffix' => '_{n}'] + $settings));

        Plugin::activate(static::$db, static::$cfg, 'items', $settings);
        self::reloadConfig();
        try {
            // Not given: the stored one stays
            $this->assertSame('.{n}', Plugin::validate(static::$cfg, 'items', ['match_field' => 'name'])['suffix']);
        } finally {
            Plugin::activate(static::$db, static::$cfg, 'items', ['suffix' => '-D{n}'] + $settings);
            self::reloadConfig();
        }
    }

    /** @depends testNewerDatabaseUpdatesAttachesAndKeepsTheImageItLost */
    public function testDrawingsOfAListAreExportedAsSheetsFilesAndIndex(): void
    {
        $sheets = new \Lap\Sheets(new \Lap\RecordDrawings(static::$db, static::$cfg, self::$dir, 'items'));
        $path = self::$dir . '/sheets.zip';
        // Record 1 sixty times over: enough drawings for more than one sheet. 999 has none.
        $result = $sheets->write($path, [999, ...array_fill(0, 60, 1)], ['scale' => 3], ['name' => 'Name']);
        $this->assertGreaterThan(1, $result['sheets']);

        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($path));
        $this->assertSame($result['drawings'] + $result['sheets'] + 1, $zip->numFiles);

        $csv = array_map(static fn(string $l): array => str_getcsv($l, ',', '"', ''), explode("\n", trim($zip->getFromName('index.csv'), "\xEF\xBB\xBF\n")));
        $head = array_shift($csv);
        $this->assertSame(['name', 'sheet', 'record_id', 'caption', 'scale'], array_slice($head, 0, 5));
        $this->assertSame('Name', end($head));
        $this->assertSame('INV_001', end($csv[0]));
        $names = array_column($csv, 0);
        $this->assertSame($names, array_unique($names));

        $onSheets = 0;
        for ($n = 1; $n <= $result['sheets']; $n++) {
            $svg = new \DOMDocument();
            $this->assertTrue($svg->loadXML($zip->getFromName(sprintf('sheets/sheet_%02d.svg', $n))));
            $x = new \DOMXPath($svg);
            $ids = array_map(static fn($a): string => $a->value, iterator_to_array($x->query('//@id')));
            $this->assertSame($ids, array_unique($ids), 'ids are not repeated on a sheet');
            // Each drawing is one group, and the index says on which sheet it is
            $here = array_column(array_filter($csv, static fn(array $r): bool => $r[1] === (string) $n), 0);
            $groups = array_map(
                static fn($g): string => substr($g->getAttribute('id'), 2),
                iterator_to_array($x->query('//*[local-name()="g"][@class="drawing"]'))
            );
            $this->assertSame($here, $groups);
            $this->assertLessThanOrEqual(100, count($groups));
            $this->assertSame(1, $x->query('//*[local-name()="g"][@id="scalebar"]')->length);
            $this->assertSame(0, $x->query('//*[@class="drawing"]//*[@class="scalebar"]')->length);
            $onSheets += count($groups);
        }
        $this->assertSame($result['drawings'], $onSheets);
        // A drawing on its own keeps its scale bar
        $this->assertStringContainsString('id="scalebar"', $zip->getFromName("drawings/{$names[0]}.svg"));
        $zip->close();

        $this->expectExceptionMessage('lap_nothing_to_export');
        $sheets->write($path, [999], [], []);
    }

    public function testDrawingsAreOnlyForThoseWhoReadTheRecord(): void
    {
        $this->importer()->run($this->season(), 'db.json', 'season', [], true);
        $call = fn(string $method, array $get): array => $this->callController($this->makeController(Lap::class, $get), $method);
        try {
            $this->setPrivilege(\Auth\Authorization::ENTER);
            $this->assertSame('not_enough_privilege', $call('drawings', ['tb' => 'items', 'id' => 1])['code']);
            $this->assertSame('not_enough_privilege', $call('drawing', ['tb' => 'items', 'drawing' => 1])['code']);
            $this->assertSame('not_enough_privilege', $call('sheets', ['tb' => 'items'])['code']);

            $this->setPrivilege(\Auth\Authorization::READ);
            $this->assertSame('success', $call('drawings', ['tb' => 'items', 'id' => 1])['status']);
            $this->assertSame('lap_drawing_not_found', $call('drawing', ['tb' => 'items', 'drawing' => 999999])['code']);
        } finally {
            $this->setPrivilege(1);
        }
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
            ['activate', 10], ['deactivate', 10], ['getStyle', 10], ['saveStyle', 10], ['previewStyle', 10],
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

    /** The resources kept in the project's lap/ folder. */
    private function kept(): array
    {
        return glob(self::$dir . '/lap/files/*') ?: [];
    }

    /** How many photos the stored drawing has. */
    private function photosOf(string $uid): int
    {
        $data = $this->rows("SELECT data FROM bdus_lap_drawings WHERE uid = '{$uid}'")[0]['data'];

        return count(array_filter(\Lap\Drawing::unpack((string) $data)['files'], static fn(array $f): bool => $f['image']));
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
        $this->edited('INV_002', $uid, 1, [], 'moving.png');
        $this->assertSame([2], $this->recordsOf($uid));

        $item = $this->edited('INV_001', $uid, 2, [], 'moving.png');
        $this->assertSame('moved', $item['match']);
        $this->assertSame(2, $item['from_record']);
        $this->assertSame([1], $this->recordsOf($uid));
        $this->assertSame(1, $this->photosOf($uid));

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
