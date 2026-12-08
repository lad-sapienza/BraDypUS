<?php

/**
 * @copyright 2007-2026 Julian Bogdani
 * @license AGPL-3.0; see LICENSE
 */

declare(strict_types=1);

namespace Lap;

/**
 * The drawings of a list of records, to compose plates with: a zip with
 *
 *   sheets/sheet_01.svg…  all of them at one scale, in rows, each a group that can be moved as a whole;
 *                         one scale bar per sheet. Not a finished plate: material to arrange
 *   drawings/{name}.svg   each on its own, as downloaded from the record
 *   index.csv             one row per drawing; the first column is the name of its file
 *
 * Drawings follow the order of the records; their rims are aligned along a row.
 */
final class Sheets
{
    /** A0, upright: millimetres on paper. Large enough to work on, within what drawing programs open. */
    private const WIDTH  = 841.0;
    private const HEIGHT = 1189.0;
    private const MARGIN = 10.0;
    private const GAP    = 8.0;
    /** Photos are embedded: a limit keeps a sheet light enough to be opened. */
    private const PER_SHEET = 100;

    private const FACTS = ['lap_id', 'source', 'diameter', 'rim', 'bottom', 'lid', 'eve', 'date_created', 'date_modified', 'sw_version'];

    private \ZipArchive $zip;
    /** @var list<string> temporary files, removed once the zip is closed */
    private array $files = [];
    /** @var array<string, true> */
    private array $names = [];

    /** @var list<array> the index, written at the end: sheet numbers are known when rows are placed */
    private array $lines = [];
    /** @var list<array> the pieces of the row being filled: { name, piece, line } */
    private array $row = [];
    private float $rowWidth = 0.0;
    /** @var list<string> the groups of the sheet being filled */
    private array $groups = [];
    private float $height = 0.0;
    private float $width = 0.0;
    private int $onSheet = 0;
    private int $sheets = 0;

    private int $scale = 1;

    public function __construct(private readonly RecordDrawings $drawings)
    {
    }

    /**
     * @param list<int> $recordIds in the order wanted; records without drawings are passed over
     * @param array     $options   scale, photo, app — see RecordDrawings::svg
     * @param array     $labels    field name => label, the record columns of the index
     * @return array{drawings: int, sheets: int, skipped: int} skipped: listed in the index, not drawn
     * @throws LapException
     */
    public function write(string $path, array $recordIds, array $options, array $labels): array
    {
        $this->scale = max(1, min(100, (int) ($options['scale'] ?? 1)));
        $this->files = $this->names = $this->row = $this->groups = [];
        $this->rowWidth = $this->height = $this->width = 0.0;
        $this->onSheet = $this->sheets = 0;

        $this->zip = new \ZipArchive();
        if ($this->zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new LapException('lap_write_failed');
        }
        $this->lines = [array_merge(['name', 'sheet', 'record_id', 'caption', 'scale'], self::FACTS, array_values($labels))];

        $done = $skipped = 0;
        try {
            foreach ($recordIds as $recordId) {
                foreach ($this->drawings->forExport($recordId, $options) as $drawing) {
                    $name = '';
                    $line = count($this->lines);
                    if ($drawing['svg'] !== null) {
                        $name = $this->name($drawing['caption']);
                    }
                    $this->lines[] = array_merge(
                        [$name, '', $recordId, $drawing['caption'], $name === '' ? '' : "1:{$this->scale}"],
                        array_map(static fn(string $k) => $drawing['facts'][$k] ?? '', self::FACTS),
                        array_map(static fn(string $k) => $drawing['record'][$k] ?? '', array_keys($labels))
                    );
                    if ($name === '') {
                        $skipped++;
                        continue;
                    }
                    $this->add("drawings/{$name}.svg", $drawing['svg']);
                    $this->place($name, $drawing['piece'], $line);
                    $done++;
                }
            }
            if (!$done) {
                throw new LapException('lap_nothing_to_export');
            }
            $this->endRow();
            $this->endSheet();

            $this->zip->addFromString('index.csv', $this->csv());
            if (!$this->zip->close()) {
                throw new LapException('lap_write_failed');
            }
        } finally {
            array_map(static fn(string $f) => @unlink($f), $this->files);
        }

        return ['drawings' => $done, 'sheets' => $this->sheets, 'skipped' => $skipped];
    }

    private function csv(): string
    {
        $out = fopen('php://temp', 'w+b');
        // A byte order mark, so that spreadsheets read accents right.
        fwrite($out, "\xEF\xBB\xBF");
        foreach ($this->lines as $cells) {
            fputcsv($out, $cells, ',', '"', '');
        }
        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);

        return $csv;
    }

    /** Through a file, so that the zip does not keep every drawing in memory until it is closed. */
    private function add(string $name, string $content): void
    {
        $file = tempnam(sys_get_temp_dir(), 'lapsvg');
        if ($file === false || file_put_contents($file, $content) === false) {
            throw new LapException('lap_write_failed');
        }
        $this->files[] = $file;
        if (!$this->zip->addFile($file, $name)) {
            throw new LapException('lap_write_failed');
        }
    }

    /** From the caption: a file name, also usable as an id, never used twice. */
    private function name(string $caption): string
    {
        $base = trim((string) preg_replace('/[^\p{L}\p{N}._-]+/u', '_', $caption), '._-') ?: 'drawing';
        $name = $base;
        for ($i = 2; isset($this->names[mb_strtolower($name)]); $i++) {
            $name = "{$base}-{$i}";
        }
        $this->names[mb_strtolower($name)] = true;

        return $name;
    }

    private function mm(float $onPaper): float
    {
        return $onPaper * $this->scale;
    }

    /** @param int $line of the index, where the number of its sheet goes */
    private function place(string $name, array $piece, int $line): void
    {
        $usable = $this->mm(self::WIDTH - 2 * self::MARGIN);
        if ($this->row && $this->rowWidth + $this->mm(self::GAP) + $piece['width'] > $usable) {
            $this->endRow();
        }
        $this->rowWidth += ($this->row ? $this->mm(self::GAP) : 0) + $piece['width'];
        $this->row[] = ['name' => $name, 'piece' => $piece, 'line' => $line];
    }

    /** @return array{0: float, 1: float} the most a row rises above its rims and descends below them */
    private function extent(array $row): array
    {
        return [
            max(array_map(static fn(array $r): float => $r['piece']['rim'] - $r['piece']['y'], $row)),
            max(array_map(static fn(array $r): float => $r['piece']['y'] + $r['piece']['height'] - $r['piece']['rim'], $row)),
        ];
    }

    private function rowHeight(array $row): float
    {
        return array_sum($this->extent($row)) + $this->mm(self::GAP);
    }

    private function endRow(): void
    {
        if (!$this->row) {
            return;
        }
        // A row is never split: when it does not fit, it starts the next sheet.
        if ($this->groups && ($this->onSheet + count($this->row) > self::PER_SHEET
            || $this->height + $this->rowHeight($this->row) > $this->mm(self::HEIGHT - 2 * self::MARGIN))) {
            $this->endSheet();
        }
        [$above] = $this->extent($this->row);
        $x   = $this->mm(self::MARGIN);
        $rim = $this->mm(self::MARGIN) + $this->height + $above;
        foreach ($this->row as $item) {
            $this->groups[] = $this->group($item, $x - $item['piece']['x'], $rim - $item['piece']['rim']);
            $this->lines[$item['line']][1] = $this->sheets + 1;
            $x += $item['piece']['width'] + $this->mm(self::GAP);
        }
        $this->height  += $this->rowHeight($this->row);
        $this->width    = max($this->width, $this->rowWidth);
        $this->onSheet += count($this->row);
        $this->row = [];
        $this->rowWidth = 0.0;
    }

    /** One drawing on a sheet. Ids are made its own: every drawing has the same layers. */
    private function group(array $item, float $dx, float $dy): string
    {
        $id = 'd_' . $item['name'];
        $body = '';
        foreach ($item['piece']['layers'] as $layer => $elements) {
            $elements = implode('', $elements);
            if ($layer === 'photos') {
                // Only markup of ours is in this layer: no text from the data.
                $elements = str_replace(['id="photo', 'url(#photo'], ["id=\"{$id}.photo", "url(#{$id}.photo"], $elements);
            }
            $body .= "<g id=\"{$id}.{$layer}\" class=\"{$layer}\" inkscape:label=\"{$layer}\">{$elements}</g>";
        }
        $label = htmlspecialchars($item['name'], ENT_XML1 | ENT_QUOTES, 'UTF-8');

        return "<g id=\"{$id}\" class=\"drawing\" inkscape:label=\"{$label}\" transform=\"translate("
            . round($dx, 4) . ' ' . round($dy, 4) . ")\">{$item['piece']['metadata']}{$body}</g>";
    }

    private function endSheet(): void
    {
        if (!$this->groups) {
            return;
        }
        $style = $this->drawings->style();
        $resolved = Style::resolve($style);
        $height = $this->height;
        $bar = '';
        $length = (float) ($resolved['scalebar']['length'] ?? ($this->scale > 1 ? 100 : 50));
        if ($resolved['scalebar']['visible']) {
            $bar = '<g id="scalebar" inkscape:label="scalebar">'
                . implode('', Renderer::bar($style, $this->scale, $this->mm(self::MARGIN + 2), $this->mm(self::MARGIN) + $height, $length))
                . '</g>';
            $height += $this->mm(self::GAP + $resolved['text']['size'] * 2);
        }
        // As wide and as high as what is on it: one oversized drawing makes a larger sheet.
        $width  = max($this->width, $length) + $this->mm(2 * self::MARGIN);
        $height += $this->mm(2 * self::MARGIN);

        $this->sheets++;
        $this->add(
            sprintf('sheets/sheet_%02d.svg', $this->sheets),
            '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink"'
            . ' xmlns:inkscape="http://www.inkscape.org/namespaces/inkscape" viewBox="0 0 '
            . round($width, 4) . ' ' . round($height, 4)
            . '" width="' . round($width / $this->scale, 4) . 'mm" height="' . round($height / $this->scale, 4) . 'mm">'
            . implode('', $this->groups) . $bar . '</svg>'
        );
        $this->groups = [];
        $this->height = $this->width = 0.0;
        $this->onSheet = 0;
    }
}
