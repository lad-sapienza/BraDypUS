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
 *
 * The page is what a sheet measures on paper, exactly: A0 upright unless asked otherwise (`format`,
 * `orientation`), the scale bar at the bottom left. A drawing that does not fit the page at the scale of the
 * others is never enlarged or squeezed: it stays out of the sheets, listed in the index with no sheet, and with
 * `reduce` it is drawn again at the smallest scale (1:n) at which it fits, with a scale bar and a caption of
 * its own. With `pdf` the sheets are also written, one page each, as plates.pdf.
 */
final class Sheets
{
    /**
     * Upright, millimetres on paper. A0 is large enough to work on, within what drawing programs open.
     *
     * @var array<string, array{0: float, 1: float}>
     */
    public const FORMATS = [
        'A0' => [841.0, 1189.0],
        'A1' => [594.0, 841.0],
        'A2' => [420.0, 594.0],
        'A3' => [297.0, 420.0],
        'A4' => [210.0, 297.0],
    ];
    public const DEFAULT_FORMAT = 'A0';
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
    private int $onSheet = 0;
    private int $sheets = 0;

    private int $scale = 1;
    private float $pageWidth  = 841.0;
    private float $pageHeight = 1189.0;
    /** @var list<string> the files of the sheets, in order */
    private array $sheetFiles = [];
    private bool $reduce = false;
    private int $reduced = 0;
    private int $oversize = 0;

    public function __construct(private readonly RecordDrawings $drawings, private readonly ?Pdf $pdf = null)
    {
    }

    /**
     * @param list<int> $recordIds in the order wanted; records without drawings are passed over
     * @param array     $options   scale, photo, app — see RecordDrawings::svg; and format (A0…A4), orientation
     *                             (portrait, landscape), pdf (also write plates.pdf), reduce (draw again, at a scale
     *                             of their own, the drawings that do not fit)
     * @param array     $labels    field name => label, the record columns of the index
     * @return array{drawings: int, sheets: int, skipped: int, pdf: bool, reduced: int, oversize: int}
     *         skipped: listed in the index, not drawn; reduced: drawn at a scale of their own;
     *         oversize: not on the sheets, because they do not fit (still in drawings/)
     * @throws LapException
     * @throws \InvalidArgumentException a format or an orientation that is not one of the known
     */
    public function write(string $path, array $recordIds, array $options, array $labels): array
    {
        $this->scale = max(1, min(100, (int) ($options['scale'] ?? 1)));
        $format = strtoupper((string) ($options['format'] ?? self::DEFAULT_FORMAT));
        $orientation = (string) ($options['orientation'] ?? 'portrait');
        if (!isset(self::FORMATS[$format]) || !in_array($orientation, ['portrait', 'landscape'], true)) {
            throw new \InvalidArgumentException('format');
        }
        [$this->pageWidth, $this->pageHeight] = $orientation === 'landscape'
            ? array_reverse(self::FORMATS[$format])
            : self::FORMATS[$format];
        $this->reduce = filter_var($options['reduce'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $this->reduced = $this->oversize = 0;
        $pdf = filter_var($options['pdf'] ?? false, FILTER_VALIDATE_BOOLEAN);
        if ($pdf && !$this->pdf?->available()) {
            throw new LapException('lap_pdf_unavailable');
        }

        $this->files = $this->names = $this->row = $this->groups = $this->sheetFiles = [];
        $this->rowWidth = $this->height = 0.0;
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
                    $this->place($name, $drawing['piece'], $line, $drawing['redraw']);
                    $done++;
                }
            }
            if (!$done) {
                throw new LapException('lap_nothing_to_export');
            }
            $this->endRow();
            $this->endSheet();

            // Nothing on the sheets (every drawing too large): no pages to write
            $pdf = $pdf && $this->sheets > 0;
            if ($pdf) {
                $out = tempnam(sys_get_temp_dir(), 'lappdf');
                if ($out === false) {
                    throw new LapException('lap_write_failed');
                }
                $this->files[] = $out;
                $this->pdf->convert($this->sheetFiles, $out);
                if (!$this->zip->addFile($out, 'plates.pdf')) {
                    throw new LapException('lap_write_failed');
                }
            }

            $this->zip->addFromString('index.csv', $this->csv());
            if (!$this->zip->close()) {
                throw new LapException('lap_write_failed');
            }
        } finally {
            array_map(static fn(string $f) => @unlink($f), $this->files);
        }

        return ['drawings' => $done, 'sheets' => $this->sheets, 'skipped' => $skipped, 'pdf' => $pdf, 'reduced' => $this->reduced, 'oversize' => $this->oversize];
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
    private function add(string $name, string $content): string
    {
        $file = tempnam(sys_get_temp_dir(), 'lapsvg');
        if ($file === false || file_put_contents($file, $content) === false) {
            throw new LapException('lap_write_failed');
        }
        $this->files[] = $file;
        if (!$this->zip->addFile($file, $name)) {
            throw new LapException('lap_write_failed');
        }

        return $file;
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

    /** What the scale bar takes at the bottom of a page, in mm on paper; nothing without a bar. */
    private function band(): float
    {
        $r = Style::resolve($this->drawings->style());
        if (!$r['scalebar']['visible']) {
            return 0.0;
        }

        return self::GAP + $r['scalebar']['height'] + $r['scalebar']['label_gap'] + 0.72 * $r['text']['size'];
    }

    /** What is left for rows, in mm on paper. */
    private function usable(): array
    {
        return [$this->pageWidth - 2 * self::MARGIN, $this->pageHeight - 2 * self::MARGIN - $this->band()];
    }

    /**
     * @param array         $piece
     * @param int           $line   of the index, where the number of its sheet goes
     * @param callable|null $redraw fn(int $scale): ?array — the piece at another scale, with its own scale bar
     */
    private function place(string $name, array $piece, int $line, ?callable $redraw = null): void
    {
        $item = ['name' => $name, 'piece' => $piece, 'line' => $line, 'k' => 1.0];
        if (!$this->fits($item)) {
            $item = $this->reduce ? $this->reduced($item, $redraw) : null;
            if ($item === null) {
                $this->oversize++;
                return;
            }
        }
        // A row is as high as its highest and lowest: it may not fit with this piece, though each does alone.
        if ($this->row && ($this->rowWidth + $this->mm(self::GAP) + $item['piece']['width'] * $item['k'] > $this->mm($this->usable()[0])
            || $this->rowHeight([...$this->row, $item]) > $this->mm($this->usable()[1]))) {
            $this->endRow();
        }
        $this->rowWidth += ($this->row ? $this->mm(self::GAP) : 0) + $item['piece']['width'] * $item['k'];
        $this->row[] = $item;
    }

    /** Alone on a row of the page. */
    private function fits(array $item): bool
    {
        [$width, $height] = $this->usable();

        return $item['piece']['width'] * $item['k'] <= $this->mm($width) + 1e-6
            && $this->rowHeight([$item]) <= $this->mm($height) + 1e-6;
    }

    /**
     * Drawn again at the smallest scale 1:n at which it fits, as 1:n on paper: its coordinates are those of
     * the object, so on a sheet at 1:scale it is brought to scale/n. Null when not even 1:100 is enough.
     */
    private function reduced(array $item, ?callable $redraw): ?array
    {
        if ($redraw === null) {
            return null;
        }
        [$width, $height] = $this->usable();
        $piece = $item['piece'];
        [$above, $below] = $this->extent([$item]);
        // How many times too large it is, to start from there
        $over = max($piece['width'] / $this->mm($width), ($above + $below + $this->mm(self::GAP)) / $this->mm($height));
        for ($n = max($this->scale + 1, (int) ceil($this->scale * $over) - 1); $n <= 100; $n++) {
            $again = $redraw($n);
            if ($again === null) {
                return null;
            }
            $candidate = ['piece' => $again, 'k' => $this->scale / $n] + $item;
            if ($this->fits($candidate)) {
                $this->lines[$item['line']][4] = "1:{$n}";
                $this->reduced++;

                return $candidate;
            }
        }

        return null;
    }

    /** @return array{0: float, 1: float} the most a row rises above its rims and descends below them */
    private function extent(array $row): array
    {
        return [
            max(array_map(static fn(array $r): float => ($r['piece']['rim'] - $r['piece']['y']) * $r['k'], $row)),
            max(array_map(static fn(array $r): float => ($r['piece']['y'] + $r['piece']['height'] - $r['piece']['rim']) * $r['k'], $row)),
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
            || $this->height + $this->rowHeight($this->row) > $this->mm($this->usable()[1]))) {
            $this->endSheet();
        }
        [$above] = $this->extent($this->row);
        $x   = $this->mm(self::MARGIN);
        $rim = $this->mm(self::MARGIN) + $this->height + $above;
        foreach ($this->row as $item) {
            $k = $item['k'];
            $this->groups[] = $this->group($item, $x - $k * $item['piece']['x'], $rim - $k * $item['piece']['rim']);
            $this->lines[$item['line']][1] = $this->sheets + 1;
            $x += $item['piece']['width'] * $k + $this->mm(self::GAP);
        }
        $this->height  += $this->rowHeight($this->row);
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
        $move  = 'translate(' . round($dx, 4) . ' ' . round($dy, 4) . ')' . ($item['k'] === 1.0 ? '' : ' scale(' . round($item['k'], 6) . ')');

        return "<g id=\"{$id}\" class=\"drawing\" inkscape:label=\"{$label}\" transform=\"{$move}\">{$item['piece']['metadata']}{$body}</g>";
    }

    private function endSheet(): void
    {
        if (!$this->groups) {
            return;
        }
        $style = $this->drawings->style();
        $resolved = Style::resolve($style);
        $bar = '';
        if ($resolved['scalebar']['visible']) {
            $length = (float) ($resolved['scalebar']['length'] ?? ($this->scale > 1 ? 100 : 50));
            // At the bottom left, in the margin the rows leave free
            $y = $this->pageHeight - self::MARGIN - ($this->band() - self::GAP);
            $bar = '<g id="scalebar" inkscape:label="scalebar">'
                . implode('', Renderer::bar($style, $this->scale, $this->mm(self::MARGIN + 2), $this->mm($y), $length))
                . '</g>';
        }

        $this->sheets++;
        // The page, exactly: the same size for every sheet
        $this->sheetFiles[] = $this->add(
            sprintf('sheets/sheet_%02d.svg', $this->sheets),
            '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink"'
            . ' xmlns:inkscape="http://www.inkscape.org/namespaces/inkscape" viewBox="0 0 '
            . round($this->mm($this->pageWidth), 4) . ' ' . round($this->mm($this->pageHeight), 4)
            . '" width="' . round($this->pageWidth, 4) . 'mm" height="' . round($this->pageHeight, 4) . 'mm">'
            . implode('', $this->groups) . $bar . '</svg>'
        );
        $this->groups = [];
        $this->height = 0.0;
        $this->onSheet = 0;
    }
}
