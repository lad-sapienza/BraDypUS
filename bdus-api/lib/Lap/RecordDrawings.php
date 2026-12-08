<?php

/**
 * @copyright 2007-2026 Julian Bogdani
 * @license AGPL-3.0; see LICENSE
 */

declare(strict_types=1);

namespace Lap;

use Config\Config;
use DB\DBInterface;

/**
 * The drawings attached to a record. Who may read the record is the caller's business: nothing here
 * checks it.
 */
final class RecordDrawings
{
    private readonly array $settings;

    public function __construct(
        private readonly DBInterface $db,
        Config $cfg,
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

    /** @return list<array{id: int, lap_id: string, caption: string, source: string, modified: string, photos: int}> */
    public function all(int $recordId): array
    {
        $out = [];
        foreach ($this->load($recordId) as $row) {
            $out[] = [
                'id'       => $row['id'],
                'lap_id'   => $row['lap_id'],
                'caption'  => $row['caption'],
                'source'   => $row['source'],
                'modified' => str_replace('T', ' ', substr($row['modified'], 0, 16)),
                'photos'   => count(array_filter($row['drawing']['files'], static fn(array $f): bool => !empty($f['image']))),
            ];
        }
        return $out;
    }

    /**
     * @param array $options scale, photo — see Renderer::svg
     * @return array{svg: string, caption: string}
     * @throws LapException
     */
    public function svg(int $recordId, int $drawingId, array $options): array
    {
        foreach ($this->load($recordId) as $row) {
            if ($row['id'] === $drawingId) {
                return [
                    'svg'     => Renderer::svg($row['drawing'], ['caption' => $row['caption']] + $options, $this->image(...)),
                    'caption' => $row['caption'],
                ];
            }
        }
        throw new LapException('lap_drawing_not_found');
    }

    /**
     * Oldest first, each with its caption: the value of the match field of the record, followed by the
     * `-D1`, `-D2`… of the LAP id, or by a running number when there are several drawings.
     */
    private function load(int $recordId): array
    {
        $field = $this->settings['match_field'];
        $record = $this->db->query("SELECT {$field} AS v FROM {$this->tb} WHERE id = ?", [$recordId], 'read');
        if (!$record) {
            return [];
        }
        $value = trim((string) $record[0]['v']);

        $rows = $this->db->query(
            'SELECT id, uid, lap_id, source, modified, data FROM bdus_lap_drawings WHERE table_name = ? AND record_id = ? ORDER BY uid, id',
            [$this->tb, $recordId],
            'read'
        ) ?: [];

        $used = [];
        $out  = [];
        foreach ($rows as $i => $row) {
            $lapId = (string) $row['lap_id'];
            $suffix = '';
            if (preg_match('/-D(\d+)$/i', $lapId, $m)) {
                $suffix = '-D' . $m[1];
            }
            if (count($rows) > 1 && ($suffix === '' || isset($used[$suffix]))) {
                for ($n = 1; isset($used["-D{$n}"]); $n++);
                $suffix = "-D{$n}";
            }
            $used[$suffix] = true;
            $caption = $value === '' ? $lapId : (str_ends_with(strtoupper($value), strtoupper($suffix)) ? $value : $value . $suffix);

            $out[] = [
                'id'       => (int) $row['id'],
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
