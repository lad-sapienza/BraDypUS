<?php

namespace Tests\Integration;

use Adbar\Dot;
use Config\Config;
use Lap\Archive;
use Lap\Importer;
use Lap\LapException;
use Lap\Pdf;
use Lap\Plugin;
use Lap\RecordDrawings;
use Lap\Sheets;
use Tests\Support\BdusTestCase;
use Tests\Support\LapFixture as F;

/**
 * The page of the sheets (format, orientation) and the PDF written from them. The program that writes the PDF
 * is a stand-in here: it records what it is given. Fixture table `items`, matched on `name`.
 */
class LapSheetsFormatTest extends BdusTestCase
{
    private static string $dir;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$dir = sys_get_temp_dir() . '/bdus-lap-' . bin2hex(random_bytes(4));
        mkdir(self::$dir);
        static::$db->execInTransaction("UPDATE items SET name = 'INV_001' WHERE id = 1");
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
        \Auth\Authorization::setAccessProvider(fn() => \Auth\Access::forCurrentUser(static::$db, static::$cfg));
        $archive = Archive::open(F::zip(self::$dir . '/in-' . bin2hex(random_bytes(4)) . '.zip', [
            'db.json' => F::json(array_map(
                static fn(int $i): array => F::drawing('INV_001', sprintf('2025-01-%02dT10:00:00', $i), sprintf('2025-01-%02dT10:00:00', $i)),
                range(1, 40)
            )),
        ]));
        (new Importer(
            static::$db, static::$cfg, \Auth\Access::forCurrentUser(static::$db, static::$cfg),
            self::$dir, 'items', 1, null, Plugin::settings(static::$cfg, 'items')
        ))->run($archive, 'db.json', 's', [], true);
    }

    /** A program that writes a file where it is told to, keeps its arguments and, if told to, fails after writing. */
    private function standIn(int $exit = 0): string
    {
        $bin = self::$dir . '/rsvg-' . bin2hex(random_bytes(3));
        $log = $bin . '.log';
        file_put_contents($bin, "#!/bin/sh\nprintf '%s\\n' \"\$@\" > '{$log}'\n: > '{$log}.md5'\nfor a in \"\$@\"; do case \"\$a\" in --output=*) out=\"\${a#--output=}\";; --*) ;; *) md5sum < \"\$a\" | cut -c1-32 >> '{$log}.md5';; esac; done\n"
            . "printf '%%PDF-stand-in' > \"\$out\"\n" . ($exit === 0 ? '' : "echo broken >&2\n") . "exit {$exit}\n");
        chmod($bin, 0755);

        return $bin;
    }

    private function sheets(?Pdf $pdf = null): Sheets
    {
        return new Sheets(new RecordDrawings(static::$db, static::$cfg, self::$dir, 'items'), $pdf);
    }

    /** @return list<array{0: float, 1: float}> width and height in mm of each sheet */
    private function sizes(string $path): array
    {
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($path));
        $out = [];
        for ($n = 1; $zip->locateName(sprintf('sheets/sheet_%02d.svg', $n)) !== false; $n++) {
            $head = substr($zip->getFromName(sprintf('sheets/sheet_%02d.svg', $n)), 0, 600);
            preg_match('/width="([\d.]+)mm" height="([\d.]+)mm"/', $head, $m);
            // At 1:1 the units of the drawing are mm on paper: the box is the page
            preg_match('/viewBox="0 0 ([\d.]+) ([\d.]+)"/', $head, $v);
            $this->assertEqualsWithDelta((float) $m[1], (float) $v[1], 0.01);
            $this->assertEqualsWithDelta((float) $m[2], (float) $v[2], 0.01);
            $out[] = [(float) $m[1], (float) $m[2]];
        }
        $zip->close();

        return $out;
    }

    private function write(Sheets $sheets, array $options): array
    {
        $path = self::$dir . '/s-' . bin2hex(random_bytes(3)) . '.zip';
        $result = $sheets->write($path, [1], $options + ['scale' => 1, 'photo' => false], ['name' => 'Name']);

        return [$result, $path];
    }

    public function testThePageIsTheMostASheetMeasures(): void
    {
        [$a0, $p0] = $this->write($this->sheets(), []);
        [$a4, $p4] = $this->write($this->sheets(), ['format' => 'A4']);
        [$a4l, $p4l] = $this->write($this->sheets(), ['format' => 'a4', 'orientation' => 'landscape']);

        $this->assertSame(40, $a0['drawings']);
        $this->assertSame(40, $a4['drawings']);
        $this->assertGreaterThan($a0['sheets'], $a4['sheets'], 'a small page takes more sheets');
        // The page, exactly: every sheet, the last one too
        foreach ([[$p0, 841.0, 1189.0], [$p4, 210.0, 297.0], [$p4l, 297.0, 210.0]] as [$path, $width, $height]) {
            foreach ($this->sizes($path) as [$w, $h]) {
                $this->assertEqualsWithDelta($width, $w, 0.01);
                $this->assertEqualsWithDelta($height, $h, 0.01);
            }
        }
    }

    private function addDrawing(float $radius): void
    {
        $archive = Archive::open(F::zip(self::$dir . '/big-' . bin2hex(random_bytes(4)) . '.zip', [
            'db.json' => F::json([F::drawing('INV_001', '2025-03-01T10:00:00', '2025-03-01T10:00:00', false, $radius)]),
        ]));
        (new Importer(
            static::$db, static::$cfg, \Auth\Access::forCurrentUser(static::$db, static::$cfg),
            self::$dir, 'items', 1, null, Plugin::settings(static::$cfg, 'items')
        ))->run($archive, 'db.json', 's', [], true);
    }

    /** @return array{0: list<list<string>>, 1: \ZipArchive} the index, without its head, and the zip (open) */
    private function open(string $path): array
    {
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($path));
        $csv = array_map(static fn(string $l): array => str_getcsv($l, ',', '"', ''), explode("\n", trim($zip->getFromName('index.csv'), "\xEF\n")));
        array_shift($csv);

        return [$csv, $zip];
    }

    public function testADrawingThatDoesNotFitIsNeverEnlargedOrSqueezed(): void
    {
        $this->addDrawing(1000.0);
        [$result, $path] = $this->write($this->sheets(), ['format' => 'A4']);

        $this->assertSame(41, $result['drawings']);
        $this->assertSame(1, $result['oversize']);
        $this->assertSame(0, $result['reduced']);
        [$index, $zip] = $this->open($path);
        $out = array_values(array_filter($index, static fn(array $r): bool => $r[1] === ''));
        $this->assertCount(1, $out, 'listed in the index with no sheet');
        $this->assertNotSame('', $out[0][0]);
        $this->assertNotFalse($zip->locateName("drawings/{$out[0][0]}.svg"), 'and kept on its own');
        for ($n = 1; $n <= $result['sheets']; $n++) {
            $this->assertStringNotContainsString("id=\"d_{$out[0][0]}\"", $zip->getFromName(sprintf('sheets/sheet_%02d.svg', $n)));
        }
        $zip->close();
        foreach ($this->sizes($path) as [$w, $h]) {
            $this->assertEqualsWithDelta(210.0, $w, 0.01, 'the page does not grow');
        }
    }

    public function testWithReduceItIsDrawnAgainAtAScaleOfItsOwnWithItsOwnBar(): void
    {
        $this->addDrawing(1000.0);
        [$result, $path] = $this->write($this->sheets(), ['format' => 'A4', 'reduce' => '1']);

        $this->assertSame(1, $result['reduced']);
        $this->assertSame(0, $result['oversize']);
        [$index, $zip] = $this->open($path);
        $own = array_values(array_filter($index, static fn(array $r): bool => $r[4] !== '1:1'));
        $this->assertCount(1, $own);
        preg_match('/^1:(\d+)$/', $own[0][4], $m);
        $n = (int) $m[1];
        $this->assertGreaterThan(1, $n);
        $this->assertNotSame('', $own[0][1], 'it is on a sheet');

        $svg = $zip->getFromName(sprintf('sheets/sheet_%02d.svg', (int) $own[0][1]));
        $this->assertStringContainsString("id=\"d_{$own[0][0]}.scalebar\"", $svg);
        preg_match('/id="d_' . preg_quote($own[0][0], '/') . '" [^>]*transform="translate\([^)]*\) scale\(([\d.]+)\)"/', $svg, $k);
        $this->assertEqualsWithDelta(1 / $n, (float) $k[1], 0.0001);
        $this->assertSame(1, substr_count($svg, '.scalebar"'), 'the others have none of their own');
        $this->assertSame(1, substr_count($svg, 'id="scalebar"'), 'and the bar of the sheet');
        $zip->close();
    }

    public function testTheScaleBarIsAtTheBottomLeft(): void
    {
        [, $path] = $this->write($this->sheets(), ['format' => 'A4']);
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($path));
        $svg = $zip->getFromName('sheets/sheet_01.svg');
        $zip->close();

        $bar = substr($svg, (int) strpos($svg, '<g id="scalebar"'));
        $this->assertSame(1, preg_match('/<rect x="([\d.]+)" y="([\d.]+)"/', $bar, $m));
        $this->assertLessThan(30.0, (float) $m[1], 'left');
        $this->assertGreaterThan(297.0 - 30.0, (float) $m[2], 'bottom');
        $this->assertLessThan(297.0, (float) $m[2]);
    }

    public function testAFormatOrOrientationOfNoKindIsRefused(): void
    {
        foreach ([['format' => 'A5'], ['format' => 'Letter'], ['orientation' => 'sideways'], ['format' => ['A4']]] as $options) {
            try {
                $this->write($this->sheets(), $options);
                $this->fail((string) json_encode($options));
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testThePdfIsInTheZipWithOnePagePerSheet(): void
    {
        $bin = $this->standIn();
        [$result, $path] = $this->write($this->sheets(new Pdf($bin)), ['format' => 'A4', 'pdf' => '1']);

        $this->assertTrue($result['pdf']);
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($path));
        $this->assertSame('%PDF-stand-in', $zip->getFromName('plates.pdf'));
        $zip->close();

        $args = array_filter(explode("\n", (string) file_get_contents($bin . '.log')));
        $svgs = array_values(array_filter($args, static fn(string $a): bool => !str_starts_with($a, '--')));
        $this->assertCount($result['sheets'], $svgs, 'a page for each sheet');
        $this->assertContains('--format=pdf', $args);
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($path));
        $sheets = [];
        for ($n = 1; $n <= $result['sheets']; $n++) {
            $sheets[] = md5($zip->getFromName(sprintf('sheets/sheet_%02d.svg', $n)));
        }
        $zip->close();
        $this->assertSame($sheets, array_filter(explode("\n", (string) file_get_contents($bin . '.log.md5'))), 'in the order of the sheets');
        $this->assertFileDoesNotExist($svgs[0], 'temporary files are removed');
    }

    public function testWithoutThePdfTheZipHasNone(): void
    {
        [$result, $path] = $this->write($this->sheets(new Pdf($this->standIn())), ['pdf' => '0']);

        $this->assertFalse($result['pdf']);
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($path));
        $this->assertFalse($zip->locateName('plates.pdf'));
        $zip->close();
    }

    public function testAPdfIsRefusedBeforeAnythingIsDrawnWhenTheProgramIsMissing(): void
    {
        foreach ([null, new Pdf(self::$dir . '/not-there')] as $pdf) {
            $path = self::$dir . '/none.zip';
            @unlink($path);
            try {
                $this->sheets($pdf)->write($path, [1], ['pdf' => true], []);
                $this->fail('no program');
            } catch (LapException $e) {
                $this->assertSame('lap_pdf_unavailable', $e->getMessage());
            }
            $this->assertFileDoesNotExist($path);
        }
    }

    public function testAProgramThatFailsIsAnErrorAndLeavesNoFileBehind(): void
    {
        $before = glob(sys_get_temp_dir() . '/lap*') ?: [];
        try {
            $this->write($this->sheets(new Pdf($this->standIn(1))), ['pdf' => true]);
            $this->fail('the program failed');
        } catch (LapException $e) {
            $this->assertSame('lap_pdf_failed', $e->getMessage());
            $this->assertStringContainsString('broken', $e->detail);
        }
        $this->assertSame([], array_diff(glob(sys_get_temp_dir() . '/lap*') ?: [], $before), 'no temporary file is left');
    }

    public function testTheRealProgramWritesAPdfOfEverySheet(): void
    {
        $pdf = new Pdf();
        if (!$pdf->available()) {
            $this->markTestSkipped('rsvg-convert is not installed');
        }
        [$result, $path] = $this->write($this->sheets($pdf), ['format' => 'A4', 'pdf' => true]);

        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($path));
        $this->assertStringStartsWith('%PDF', (string) $zip->getFromName('plates.pdf'));
        $zip->close();
        $this->assertGreaterThan(1, $result['sheets']);
    }
}
