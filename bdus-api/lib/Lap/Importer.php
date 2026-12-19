<?php

/**
 * @copyright 2007-2026 Julian Bogdani
 * @license AGPL-3.0; see LICENSE
 */

declare(strict_types=1);

namespace Lap;

use Auth\Access;
use Config\Config;
use DB\DBInterface;
use Monolog\Logger;
use Record\Save;

/**
 * Imports the drawings of one LAP database into the table where the plugin is active.
 *
 * run() with `$write` false is the preview: the same decisions, nothing written. With `$write` true
 * everything happens in one transaction; records and plugin rows go through Record\Save.
 */
final class Importer
{
    private const IMAGE_EXT = ['jpg', 'jpeg', 'png', 'tif', 'tiff', 'webp'];
    private const OTHER_EXT = ['jpg', 'jpeg', 'png', 'tif', 'tiff', 'webp', 'svg', 'rti', 'ptm', 'zip'];

    private readonly array $settings;
    private readonly Save $save;
    private readonly string $plugin;
    /** @var array<string, list<int>> value of the match field => record ids */
    private array $records = [];
    /** @var array<string, list<string>> loose form => values of the match field */
    private array $loose = [];
    /** @var list<string> files written by the running import, removed if it fails */
    private array $written = [];
    private array $missing = [];
    /** Whether a drawing made again replaces the earlier one with the same id (see Redraws). */
    private readonly bool $replace;
    /** @var array<string, string> uid => uid of the drawing that supersedes it, as the running import sees it */
    private array $superseded = [];
    /** @var array<string, true> uids written by the running operation: their plugin row is checked at the end */
    private array $touched = [];

    public function __construct(
        private readonly DBInterface $db,
        Config $cfg,
        Access $access,
        private readonly string $projDir,
        private readonly string $tb,
        private readonly string|int $userId,
        ?Logger $log = null,
        ?array $settings = null,
    ) {
        $settings ??= Plugin::settings($cfg, $tb);
        if ($settings === null) {
            throw new LapException('lap_not_active');
        }
        $this->settings = $settings;
        $this->replace  = !empty($settings['replace_by_id']);
        $this->plugin   = Plugin::tableName($cfg, $tb);
        $this->save     = new Save($db, $cfg, $access, $log);
    }

    /**
     * @param array<string, array> $decisions uid => { skip: true } | { record_id: n } | { create: true }
     * @return array{items: list<array>, counts: array<string, int>, missing_files: list<string>}
     */
    public function run(Archive $archive, string $database, string $source, array $decisions, bool $write): array
    {
        $raw = Deposit::drawings($archive->json($database));
        $this->loadRecords();
        $this->missing = $this->written = [];

        $stored = [];
        foreach ($this->db->query('SELECT id, uid, lap_id, record_id, modified FROM bdus_lap_drawings WHERE table_name = ?', [$this->tb], 'read') ?: [] as $row) {
            $stored[$row['uid']] = $row;
        }

        // Which uids share each LAP id, here and in what was imported before.
        $sameId = [];
        foreach ($stored as $uid => $row) {
            if ((string) $row['lap_id'] !== '') {
                $sameId[$row['lap_id']][$uid] = true;
            }
        }
        $drawings = [];
        foreach ($raw as $i => $r) {
            $drawing = Drawing::build($r);
            unset($raw[$i]);
            if (Drawing::lapId($drawing) === '' && Drawing::profile($drawing) === '') {
                $drawings[] = [null, $drawing];
                continue;
            }
            $uid = Drawing::uid($drawing);
            $drawings[] = [$uid, $drawing];
            if (Drawing::lapId($drawing) !== '') {
                $sameId[Drawing::lapId($drawing)][$uid] = true;
            }
        }

        // Drawings of the same piece, made more than once: here, and with what was imported before.
        $this->superseded = $this->touched = [];
        $replaces = [];
        $inFile   = [];
        if ($this->replace) {
            $rows = [];
            foreach ($stored as $uid => $row) {
                $rows[$uid] = ['uid' => (string) $uid, 'lap_id' => (string) $row['lap_id'], 'modified' => (string) $row['modified']];
            }
            foreach ($drawings as [$uid, $drawing]) {
                if ($uid === null) {
                    continue;
                }
                $inFile[$uid] = true;
                // As Drawing::merge decides: the newer version gives the drawing, and its id.
                if (!isset($rows[$uid]) || Drawing::modified($drawing) >= $rows[$uid]['modified']) {
                    $rows[$uid] = ['uid' => $uid, 'lap_id' => Drawing::lapId($drawing), 'modified' => Drawing::modified($drawing)];
                }
            }
            $this->superseded = Redraws::resolve($rows);
            foreach ($this->superseded as $old => $current) {
                $replaces[$current][] = $old;
            }
        }

        $items = [];
        $seen  = [];
        $write && $this->db->beginTransaction();
        try {
            foreach ($drawings as $i => [$uid, $drawing]) {
                unset($drawings[$i]);
                if ($uid === null || isset($seen[$uid])) {
                    $items[] = [
                        'uid' => $uid, 'lap_id' => Drawing::lapId($drawing), 'status' => $uid === null ? 'empty' : 'repeated',
                        'created' => self::day((string) Deposit::get($drawing, 'Date_Created')),
                    ];
                    continue;
                }
                $seen[$uid] = true;
                $item = $this->one($archive, $database, $source, $uid, $drawing, $stored[$uid] ?? null, $decisions[$uid] ?? [], $write);
                if (isset($this->superseded[$uid])) {
                    $item['replaced_by'] = ['uid' => $this->superseded[$uid], 'created' => self::day($this->superseded[$uid])];
                }
                foreach ($replaces[$uid] ?? [] as $old) {
                    $item['replaces'][] = ['uid' => $old, 'created' => self::day($old), 'in_file' => isset($inFile[$old])];
                    $was = $stored[$old]['record_id'] ?? null;
                    if ($was && (int) $was !== ($item['record_id'] ?? null)) {
                        $item['replaces_other_record'] = true;
                    }
                }
                // What the rule settles is not a doubt any more.
                $item['duplicate_id'] = $item['lap_id'] !== '' && count($sameId[$item['lap_id']] ?? []) > 1
                    && !isset($item['replaced_by']) && !isset($item['replaces']);
                $items[] = $item;
            }
            $write && $this->sync();
            $write && $this->db->commit();
        } catch (\Throwable $e) {
            if ($write) {
                $this->db->rollBack();
                array_map(static fn(string $f) => @unlink($f), $this->written);
            }
            throw $e;
        }

        return [
            'items'         => $items,
            'counts'        => $this->counts($items),
            'missing_files' => array_values(array_unique($this->missing)),
        ];
    }

    private function counts(array $items): array
    {
        $counts = [];
        foreach ($items as $item) {
            foreach ([$item['status'], $item['match'] ?? null, !empty($item['duplicate_id']) ? 'duplicate_id' : null, !empty($item['id_differs']) ? 'id_differs' : null,
                isset($item['replaces']) ? 'redraw' : null, isset($item['replaced_by']) ? 'superseded' : null] as $key) {
                if ($key !== null) {
                    $counts[$key] = ($counts[$key] ?? 0) + 1;
                }
            }
        }
        return $counts;
    }

    private function one(Archive $archive, string $database, string $source, string $uid, array $incoming, ?array $row, array $decision, bool $write): array
    {
        $old = null;
        if ($row) {
            $full = $this->db->query('SELECT data, source, hash FROM bdus_lap_drawings WHERE id = ?', [(int) $row['id']], 'read')[0];
            $old  = Drawing::unpack((string) $full['data']);
            $old['files'] = array_filter($old['files'], fn(array $f): bool => $this->fileExists($f));
        }

        // What the archive can add: resources not stored yet, and those a later version replaces.
        $later = $old && Drawing::isLater($incoming, $old);
        foreach (Drawing::references($incoming) as $key => $ref) {
            if (isset($old['files'][$key]) && !($later && Drawing::ofSample($key))) {
                continue;
            }
            $ext = strtolower(pathinfo($ref['name'], PATHINFO_EXTENSION));
            if (in_array($ext, $ref['image'] ? self::IMAGE_EXT : self::OTHER_EXT, true) && $archive->has($database, $ref['name'])) {
                $incoming['files'][$key] = ['name' => $ref['name'], 'image' => $ref['image'], 'pending' => true];
            } elseif ($ref['image']) {
                $this->missing[] = $ref['name'];
            }
        }

        $merged   = Drawing::merge($old, $incoming);
        $newFiles = array_filter($merged['files'], static fn(array $f): bool => !empty($f['pending']));
        $hash     = Drawing::hash($merged);
        $isNewer  = !$old || Drawing::modified($incoming) >= Drawing::modified($old);

        $status = match (true) {
            !$old                                  => 'new',
            $hash !== $full['hash'] && $isNewer    => 'updated',
            $hash !== $full['hash'] || (bool) $newFiles => 'completed',
            !$isNewer && Drawing::hash($incoming) !== $full['hash'] => 'older',
            default                                => 'identical',
        };

        // An attached drawing stays where it is, with one exception: it was attached by its id, and
        // a newer version has a corrected id that is the one of another record.
        $recordId = $row && $row['record_id'] && $this->recordExists((int) $row['record_id']) ? (int) $row['record_id'] : null;
        $attached = $recordId !== null;
        $lapId    = Drawing::lapId($merged);
        [$match, $found] = $attached ? ['attached', $recordId] : $this->match($lapId);
        $from = null;
        if ($attached && $isNewer && $lapId !== (string) $row['lap_id'] && $this->match((string) $row['lap_id'])[1] === $recordId) {
            $other = $this->match($lapId)[1];
            if ($other !== null && $other !== $recordId) {
                [$match, $found, $from] = ['moved', $other, $recordId];
            }
        }
        $created = self::day((string) Deposit::get($incoming, 'Date_Created'));

        if (!empty($decision['skip'])) {
            return ['uid' => $uid, 'lap_id' => $lapId, 'status' => 'skipped', 'created' => $created];
        }
        if (!$attached) {
            if (!empty($decision['record_id'])) {
                if (!$this->recordExists((int) $decision['record_id'])) {
                    throw new LapException('record_not_found', $lapId);
                }
                [$match, $found] = ['chosen', (int) $decision['record_id']];
            } elseif (!empty($decision['create']) && $found === null) {
                [$match, $found] = ['create', $write ? $this->createRecord($lapId) : null];
            }
        }

        $photos = count(array_filter($merged['files'], static fn(array $f): bool => !empty($f['image'])));
        $item = [
            'uid' => $uid, 'lap_id' => $lapId, 'status' => $status, 'match' => $match,
            'record_id' => $found, 'photos' => $photos,
            'modified' => Drawing::modified($incoming), 'created' => $created,
        ];
        if ($from !== null) {
            $item['from_record'] = $from;
        }
        // It stays on its record, but its id says otherwise: worth a look.
        if ($match === 'attached' && $this->match($lapId)[1] !== $recordId) {
            $item['id_differs'] = true;
        }
        if ($match === 'no_record') {
            $item['suggestions'] = $this->suggestions($lapId);
        }

        // Nothing to write: same drawing, same files, and the attachment does not change.
        $attachNow = !$attached && $found !== null;
        if (!$write || (in_array($status, ['identical', 'older'], true) && !$attachNow)) {
            return $item;
        }

        foreach ($newFiles as $key => $file) {
            $merged['files'][$key] = $this->storeFile($archive, $database, $file);
        }
        // The source of a drawing is the database that gave its current content.
        $source = in_array($status, ['new', 'updated'], true) ? mb_substr($source, 0, 255) : (string) $full['source'];
        $hash   = Drawing::hash($merged);
        $values = [$lapId, $source, $found, Drawing::modified($merged), $hash, Drawing::pack($merged), (int) $this->userId ?: null, time()];

        if ($row) {
            $this->db->query(
                'UPDATE bdus_lap_drawings SET lap_id=?, source=?, record_id=?, modified=?, hash=?, data=?, user_id=?, updated_at=? WHERE id=?',
                [...$values, (int) $row['id']],
                'boolean'
            );
        } else {
            $this->db->query(
                'INSERT INTO bdus_lap_drawings (lap_id, source, record_id, modified, hash, data, user_id, updated_at, table_name, uid)
                 VALUES (?,?,?,?,?,?,?,?,?,?)',
                [...$values, $this->tb, $uid],
                'boolean'
            );
        }

        if ($from !== null) {
            $this->detach($from, $uid, (string) $row['lap_id']);
        }
        $this->touched[$uid] = true;
        if ($found !== null && !isset($this->superseded[$uid])) {
            $this->attach($found, $uid, $merged, $source);
        }

        return $item;
    }

    /**
     * Computes again which drawings are superseded (all of the table), after the setting changed.
     *
     * @return array{superseded: int, restored: int} how many drawings changed state
     */
    public function refresh(): array
    {
        $this->touched = [];
        $this->db->beginTransaction();
        try {
            $changed = $this->sync();
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return $changed;
    }

    /**
     * Makes what is stored agree with Redraws: `superseded_by` of every drawing and, for those that changed
     * or were written now, the row of the plugin table (only the current drawing of a piece has one).
     * Part of the caller's transaction.
     *
     * @return array{superseded: int, restored: int}
     */
    private function sync(): array
    {
        $rows = $this->db->query(
            'SELECT id, uid, lap_id, record_id, superseded_by, source FROM bdus_lap_drawings WHERE table_name = ?',
            [$this->tb],
            'read'
        ) ?: [];
        $map     = $this->replace ? Redraws::resolve($rows) : [];
        $changed = ['superseded' => 0, 'restored' => 0];

        foreach ($rows as $row) {
            $now   = $map[$row['uid']] ?? null;
            $dirty = $now !== ((string) $row['superseded_by'] !== '' ? $row['superseded_by'] : null);
            if ($dirty) {
                $this->db->query('UPDATE bdus_lap_drawings SET superseded_by = ? WHERE id = ?', [$now, (int) $row['id']], 'boolean');
            }
            if (!$dirty && !isset($this->touched[$row['uid']])) {
                continue;
            }
            $recordId = $row['record_id'] && $this->recordExists((int) $row['record_id']) ? (int) $row['record_id'] : null;
            if ($recordId !== null) {
                if ($now !== null) {
                    $this->detach($recordId, (string) $row['uid'], (string) $row['lap_id']);
                } else {
                    $data = $this->db->query('SELECT data FROM bdus_lap_drawings WHERE id = ?', [(int) $row['id']], 'read')[0]['data'];
                    $this->attach($recordId, (string) $row['uid'], Drawing::unpack((string) $data), (string) $row['source']);
                }
            }
            if ($dirty) {
                $changed[$now !== null ? 'superseded' : 'restored']++;
            }
        }
        return $changed;
    }

    /**
     * Attaches waiting drawings: to the records their id now matches, or as the caller says.
     *
     * @param array<string, array>|null $decisions null = every drawing that matches;
     *                                  uid => { record_id: n } | { create: true } otherwise
     * @return int how many were attached
     */
    public function attachPending(?array $decisions = null): int
    {
        $this->loadRecords();
        $done = 0;
        $this->touched = [];
        $this->db->beginTransaction();
        try {
            foreach ($this->pending() as $row) {
                $decision = $decisions[$row['uid']] ?? null;
                if ($decisions !== null && $decision === null) {
                    continue;
                }
                $found = null;
                if (!empty($decision['record_id'])) {
                    $found = (int) $decision['record_id'];
                    if (!$this->recordExists($found)) {
                        throw new LapException('record_not_found', (string) $row['lap_id']);
                    }
                } else {
                    [, $found] = $this->match((string) $row['lap_id']);
                    if ($found === null && !empty($decision['create'])) {
                        $found = $this->createRecord((string) $row['lap_id']);
                    }
                }
                if ($found === null) {
                    continue;
                }
                $data = $this->db->query('SELECT data FROM bdus_lap_drawings WHERE id = ?', [(int) $row['id']], 'read')[0]['data'];
                $this->db->query('UPDATE bdus_lap_drawings SET record_id = ?, updated_at = ? WHERE id = ?', [$found, time(), (int) $row['id']], 'boolean');
                $this->attach($found, (string) $row['uid'], Drawing::unpack((string) $data), (string) $row['source']);
                $this->touched[(string) $row['uid']] = true;
                $done++;
            }
            $this->sync();
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return $done;
    }

    /** Drawings with no record (never had one, or it was deleted). */
    public function pending(): array
    {
        return $this->db->query(
            "SELECT d.id, d.uid, d.lap_id, d.source, d.modified FROM bdus_lap_drawings d
              WHERE d.table_name = ? AND (d.record_id IS NULL OR NOT EXISTS (SELECT 1 FROM {$this->tb} r WHERE r.id = d.record_id))
              ORDER BY d.lap_id, d.id",
            [$this->tb],
            'read'
        ) ?: [];
    }

    /** The waiting drawings, each with the records its id may be a misspelling of. */
    public function pendingReport(): array
    {
        $this->loadRecords();

        return array_map(fn(array $row): array => $row + [
            'created'     => self::day((string) $row['uid']),
            'suggestions' => $this->suggestions((string) $row['lap_id']),
        ], $this->pending());
    }

    /**
     * Values of the match field that differ from the id only in separators, letter case or leading
     * zeros (`2026-1`, `2026_01`, `2026-001`). Only a hint: nothing is ever attached this way.
     *
     * @return list<string>
     */
    private function suggestions(string $lapId): array
    {
        $key = self::loose($this->key($lapId));

        return $key === '' ? [] : array_slice($this->loose[$key] ?? [], 0, 5);
    }

    private static function loose(string $value): string
    {
        preg_match_all('/\p{L}+|\d+/u', mb_strtolower($value), $m);

        return implode('|', array_map(
            static fn(string $part): string => ctype_digit($part) ? (ltrim($part, '0') ?: '0') : $part,
            $m[0]
        ));
    }

    private static function day(string $date): string
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}/', $date) ? str_replace('T', ' ', substr($date, 0, 16)) : '';
    }

    private function loadRecords(): void
    {
        $field = $this->settings['match_field'];
        $this->records = $this->loose = [];
        foreach ($this->db->query("SELECT id, {$field} AS v FROM {$this->tb}", [], 'read') ?: [] as $r) {
            $value = trim((string) $r['v']);
            if ($value !== '') {
                $this->records[$value][] = (int) $r['id'];
                $loose = self::loose($value);
                if ($loose !== '' && !in_array($value, $this->loose[$loose] ?? [], true)) {
                    $this->loose[$loose][] = $value;
                }
            }
        }
    }

    /** The LAP id as it is looked up in the match field. */
    private function key(string $lapId): string
    {
        return Suffix::of($this->settings)->split($lapId)[0];
    }

    /** @return array{0: string, 1: ?int} how it matched, and the record */
    private function match(string $lapId): array
    {
        if ($lapId === '') {
            return ['no_id', null];
        }
        $ids = $this->records[$lapId] ?? $this->records[$this->key($lapId)] ?? [];

        return match (count($ids)) {
            0       => ['no_record', null],
            1       => ['matched', $ids[0]],
            default => ['ambiguous', null],
        };
    }

    private function recordExists(int $id): bool
    {
        return (bool) $this->db->query("SELECT 1 FROM {$this->tb} WHERE id = ?", [$id], 'read');
    }

    private function createRecord(string $lapId): int
    {
        $value = $this->key($lapId);
        if ($value === '') {
            throw new LapException('lap_no_id_to_create');
        }
        // A second drawing of the same object goes to the record the first one just created.
        if (!empty($this->records[$value])) {
            return $this->records[$value][0];
        }
        $res = $this->save->save($this->tb, null, [$this->settings['match_field'] => $value], []);
        $this->check($res, $lapId);
        $this->records[$value] = [(int) $res['id']];

        return (int) $res['id'];
    }

    private function check(array $res, string $lapId): void
    {
        if (($res['status'] ?? '') !== 'success') {
            throw new LapException((string) ($res['code'] ?? 'error_saved'), trim($lapId . ' ' . json_encode($res['errors'] ?? $res['detail'] ?? '')));
        }
    }

    /** Writes the plugin row of a drawing. */
    private function attach(int $recordId, string $uid, array $drawing, string $source): void
    {
        $existing = $this->db->query("SELECT id FROM {$this->plugin} WHERE id_link = ? AND lap_uid = ?", [$recordId, $uid], 'read');
        $fields   = Drawing::summary($drawing) + ['source' => $source, 'lap_uid' => $uid];
        $this->check($this->save->save($this->tb, $recordId, [], [
            $this->plugin => [$existing
                ? ['id' => (int) $existing[0]['id'], 'fields' => $fields]
                : ['_isNew' => true, 'fields' => $fields]],
        ]), (string) $fields['lap_id']);
    }

    /** Takes a drawing off a record, before it is attached to another. */
    private function detach(int $recordId, string $uid, string $oldLapId): void
    {
        foreach ($this->db->query("SELECT id FROM {$this->plugin} WHERE id_link = ? AND lap_uid = ?", [$recordId, $uid], 'read') ?: [] as $row) {
            $this->check($this->save->save($this->tb, $recordId, [], [
                $this->plugin => [['id' => (int) $row['id'], '_delete' => true]],
            ]), $oldLapId);
        }
    }

    private function fileExists(array $file): bool
    {
        return !empty($file['path']) && is_file($this->projDir . '/' . $file['path']);
    }

    /**
     * Photos and other resources are working material of the drawing: they stay in the project's
     * `lap/` folder, outside the files table and the record. They are kept exactly as they are, because
     * mask, position and scale of a photo are in pixels.
     */
    private function storeFile(Archive $archive, string $database, array $file): array
    {
        $bytes = $archive->resource($database, $file['name']);
        if ($bytes === null) {
            throw new LapException('lap_bad_zip', $file['name']);
        }
        if ($file['image'] && @getimagesizefromstring($bytes) === false) {
            throw new LapException('lap_not_an_image', $file['name']);
        }
        $ext  = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        $sha1 = sha1($bytes);
        $path = "lap/files/{$sha1}.{$ext}";
        if (!is_file($this->projDir . '/' . $path)) {
            $this->write($this->projDir . '/' . $path, $bytes);
        }

        return ['name' => $file['name'], 'image' => $file['image'], 'sha1' => $sha1, 'path' => $path];
    }

    private function write(string $path, string $bytes): void
    {
        $dir = dirname($path);
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new LapException('lap_write_failed');
        }
        $this->written[] = $path;
        if (file_put_contents($path, $bytes) !== strlen($bytes)) {
            throw new LapException('lap_write_failed');
        }
    }
}
