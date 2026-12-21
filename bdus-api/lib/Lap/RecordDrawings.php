<?php

/**
 * @copyright 2007-2026 Julian Bogdani
 * @license AGPL-3.0; see LICENSE
 */

declare(strict_types=1);

namespace Lap;

use Config\Config;
use DB\DBInterface;
use Record\Read;

/**
 * The drawings attached to a record. Who may read the record is the caller's business: nothing here
 * checks it.
 */
final class RecordDrawings
{
    private readonly array $settings;

    public function __construct(
        private readonly DBInterface $db,
        private readonly Config $cfg,
        private readonly string $projDir,
        private readonly string $tb,
    ) {
        $settings = Plugin::settings($cfg, $tb);
        if ($settings === null) {
            throw new LapException('lap_not_active');
        }
        $this->settings = $settings;
    }

    /** The record a drawing is attached to, or null (unknown drawing, or still waiting). */
    public function recordOf(int $drawingId): ?int
    {
        $rows = $this->db->query(
            'SELECT record_id FROM bdus_lap_drawings WHERE id = ? AND table_name = ?',
            [$drawingId, $this->tb],
            'read'
        );

        return empty($rows[0]['record_id']) ? null : (int) $rows[0]['record_id'];
    }

    /**
     * @return list<array{id: int, lap_id: string, caption: string, source: string, photos: int,
     *                    diameter: ?float, rim: ?int, bottom: ?int, lid: ?int, eve: ?float,
     *                    date_created: string, date_modified: string, sw_version: string}>
     */
    public function all(int $recordId): array
    {
        return array_map($this->describe(...), $this->load($recordId));
    }

    /**
     * The drawings of the record that a later drawing of the same piece replaced (`Lap\Redraws`), with the
     * creation date of the one that replaced them in `superseded_by`. They are kept, not shown with the others.
     *
     * @return list<array>
     */
    public function older(int $recordId): array
    {
        return array_map(fn(array $row): array => $this->describe($row) + ['superseded_by' => $row['superseded_by']], $this->load($recordId, true));
    }

    private function describe(array $row): array
    {
        $summary = Drawing::summary($row['drawing']);
        unset($summary['lap_id'], $summary['radius']);

        return [
            'id'      => $row['id'],
            'lap_id'  => $row['lap_id'],
            'caption' => $row['caption'],
            'source'  => $row['source'],
            'photos'  => count(array_filter($row['drawing']['files'], static fn(array $f): bool => !empty($f['image']))),
        ] + $summary;
    }

    /**
     * The style is the one stored for the table, unless `$options` gives another (to try it).
     *
     * @param array $options scale, photo, style — see Renderer::svg; app: its name, for the metadata
     * @return array{svg: string, caption: string} caption: the short one, which names the file
     * @throws LapException
     */
    public function svg(int $recordId, int $drawingId, array $options): array
    {
        foreach ([...$this->load($recordId), ...$this->load($recordId, true)] as $row) {
            if ($row['id'] !== $drawingId) {
                continue;
            }
            $record = $this->record($recordId);
            $svg = Renderer::svg($row['drawing'], $this->options($row, $recordId, $record, $options), $this->image(...));

            return ['svg' => $svg, 'caption' => $row['caption']];
        }
        throw new LapException('lap_drawing_not_found');
    }

    /**
     * Every drawing of a record, drawn for an export: as a file and as a piece of a sheet, with what
     * describes it. A drawing that cannot be drawn (no profile) has `svg` and `piece` null.
     *
     * `redraw(int $scale)` draws the piece again at another scale, with its own scale bar (null if it cannot
     * be drawn): for a drawing that does not fit a sheet at the scale of the others.
     *
     * @return iterable<array{caption: string, svg: ?string, piece: ?array, facts: array, record: array, redraw: callable}>
     */
    public function forExport(int $recordId, array $options): iterable
    {
        $rows = $this->load($recordId);
        if (!$rows) {
            return;
        }
        $record = $this->record($recordId);
        $values = [];
        foreach ($record as $name => $field) {
            $values[$name] = trim((string) ($field['val_label'] ?? $field['val'] ?? ''));
        }
        foreach ($rows as $row) {
            try {
                $drawn = Renderer::withPiece($row['drawing'], $this->options($row, $recordId, $record, $options), $this->image(...));
            } catch (LapException $e) {
                $drawn = ['svg' => null, 'piece' => null];
            }
            yield $drawn + [
                'redraw'  => function (int $scale) use ($row, $recordId, $record, $options): ?array {
                    try {
                        return Renderer::withPiece(
                            $row['drawing'],
                            $this->options($row, $recordId, $record, ['scale' => $scale] + $options),
                            $this->image(...),
                            true
                        )['piece'];
                    } catch (LapException) {
                        return null;
                    }
                },
                'caption' => $row['caption'],
                'facts'   => ['lap_id' => $row['lap_id'], 'source' => $row['source']] + Drawing::summary($row['drawing']),
                'record'  => $values,
            ];
        }
    }

    /** The style stored for the table, which a request may replace. */
    public function style(): array
    {
        return (array) ($this->settings['style'] ?? []);
    }

    private function record(int $recordId): array
    {
        return (new Read($recordId, null, $this->tb, $this->db, $this->cfg))->getCore() ?: [];
    }

    /** The options of Renderer for one drawing. */
    private function options(array $row, int $recordId, array $record, array $options): array
    {
        $custom = (array) ($options['style'] ?? $this->style());
        $style  = Style::resolve($custom);
        $scale  = (int) ($options['scale'] ?? 1);
        $value  = $this->values($row, $record, $style, $scale);

        $template = $style['caption']['template'];

        return [
            'style'    => $custom,
            'caption'  => $template === '' ? $row['caption'] : Caption::fill($template, $value),
            'metadata' => $this->metadata($row, $recordId, $record, $style, $value, (string) ($options['app'] ?? ''), $scale),
        ] + $options;
    }

    /**
     * What the template can name: `caption`, `scale`, `lap.…` and the fields of the record, a linked
     * value by its label.
     *
     * @return callable(string): string
     */
    private function values(array $row, array $record, array $style, int $scale): callable
    {
        $drawing = $row['drawing'];
        $number = static fn(mixed $v, float $divide = 1): string => is_numeric($v)
            ? number_format((float) $v / $divide, $style['diameter']['decimals'], $style['diameter']['comma'] ? ',' : '.', '')
            : '';
        $radius = Deposit::get($drawing, 'Radius', 'Profile_Radius');
        $own = [
            'caption'         => $row['caption'],
            'scale'           => (string) $scale,
            'lap.id'          => $row['lap_id'],
            'lap.source'      => $row['source'],
            'lap.date'        => substr((string) Deposit::get($drawing, 'Date_Created'), 0, 10),
            'lap.diameter_cm' => $number($radius, 5),
            'lap.diameter_mm' => $number(is_numeric($radius) ? 2 * $radius : null),
            'lap.eve'         => $number(Deposit::get($drawing, 'EVE', 'Profile_EVE')),
        ];

        return static fn(string $name): string => $own[$name]
            ?? trim((string) ($record[$name]['val_label'] ?? $record[$name]['val'] ?? ''));
    }

    private function metadata(array $row, int $recordId, array $record, array $style, callable $value, string $app, int $scale): array
    {
        $set = $style['metadata'];
        $path = $app === '' ? '' : "/{$app}/record/{$this->tb}/{$recordId}";
        $labels = array_column($this->cfg->get("tables.{$this->tb}.fields") ?: [], 'label', 'name');
        $fields = [];
        foreach ($set['fields'] as $name) {
            // Only fields the table still has, and only those that were chosen.
            if (isset($labels[$name]) && $value($name) !== '') {
                $fields[] = ['name' => $name, 'label' => (string) $labels[$name], 'value' => $value($name)];
            }
        }

        return [
            'dc' => [
                'title'      => $row['caption'],
                'identifier' => (string) $row['uid'],
                'source'     => $path,
                'date'       => $row['modified'],
                'creator'    => $set['creator'],
                'rights'     => $set['rights'],
                'format'     => 'image/svg+xml',
            ],
            'bdus' => [
                'application' => $app,
                'table'       => $this->tb,
                'record'      => (string) $recordId,
                'lap_id'      => $row['lap_id'],
                'scale'       => "1:{$scale}",
                'diameter_mm' => $value('lap.diameter_mm'),
            ],
            'fields' => $fields,
        ];
    }

    /**
     * Oldest first, each with its caption: the value of the match field of the record, followed by the
     * suffix of the LAP id (see Suffix), or by a running number when there are several drawings.
     */
    private function load(int $recordId, bool $superseded = false): array
    {
        $field = $this->settings['match_field'];
        $record = $this->db->query("SELECT {$field} AS v FROM {$this->tb} WHERE id = ?", [$recordId], 'read');
        if (!$record) {
            return [];
        }
        $value = trim((string) $record[0]['v']);

        $rows = $this->db->query(
            'SELECT id, uid, lap_id, source, modified, superseded_by, data FROM bdus_lap_drawings
              WHERE table_name = ? AND record_id = ? AND ' . ($superseded ? "superseded_by <> ''" : "(superseded_by IS NULL OR superseded_by = '')") . '
              ORDER BY uid, id',
            [$this->tb, $recordId],
            'read'
        ) ?: [];
        if ($superseded) {
            // Named as they were, with the date of the drawing that replaced them.
            return array_map(fn(array $row): array => [
                'id'            => (int) $row['id'],
                'uid'           => (string) $row['uid'],
                'lap_id'        => (string) $row['lap_id'],
                'caption'       => (string) $row['lap_id'],
                'source'        => (string) $row['source'],
                'modified'      => (string) $row['modified'],
                'superseded_by' => substr(str_replace('T', ' ', (string) $row['superseded_by']), 0, 16),
                'drawing'       => Drawing::unpack((string) $row['data']),
            ], $rows);
        }

        $suffix = Suffix::of($this->settings);
        $used = [];
        $out  = [];
        foreach ($rows as $row) {
            $lapId = (string) $row['lap_id'];
            // An id that is the value itself has no suffix, whatever it ends with.
            $number = strcasecmp($lapId, $value) === 0 ? null : $suffix->split($lapId)[1];
            if (count($rows) > 1 && ($number === null || isset($used[$number]))) {
                for ($number = 1; isset($used[$number]); $number++);
            }
            $number !== null && $used[$number] = true;
            $caption = $value === '' ? $lapId : $value . ($number === null ? '' : $suffix->write($number));

            $out[] = [
                'id'       => (int) $row['id'],
                'uid'      => (string) $row['uid'],
                'lap_id'   => $lapId,
                'caption'  => $caption,
                'source'   => (string) $row['source'],
                'modified' => (string) $row['modified'],
                'drawing'  => Drawing::unpack((string) $row['data']),
            ];
        }
        return $out;
    }

    /** The bytes of a stored photo; only from the project's own LAP folder. */
    private function image(array $file): ?string
    {
        $path = (string) ($file['path'] ?? '');
        if (!preg_match('~^lap/files/[0-9a-f]{40}\.[a-z]+$~', $path) || !is_file("{$this->projDir}/{$path}")) {
            return null;
        }
        $bytes = file_get_contents("{$this->projDir}/{$path}");

        return $bytes === false ? null : $bytes;
    }
}
