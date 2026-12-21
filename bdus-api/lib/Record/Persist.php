<?php
/**
 * @copyright 2007-2022 Julian Bogdani
 * @license AGPL-3.0; see LICENSE
 */

namespace Record;

use DB\DBInterface;
use Config\Config;

/**
 * Persists a Record model to the database.
 *
 * Receives the model produced by Record\Read::getFull() (after optional
 * modifications by Record\Edit) and translates the _val / _delete markers
 * into INSERT / UPDATE / DELETE SQL statements.
 *
 * All SQL placeholders are positional `?` to match the rest of BraDypUS.
 */
class Persist
{
    private DBInterface $db;
    private Config $cfg;

    /** Full model array */
    private array $model;

    /** Fully-qualified table name */
    private string $tb;

    /** Current record id (null for new records, populated after INSERT) */
    private ?int $id;

    // ── Constructor & factory ────────────────────────────────────────────────

    public function __construct(array $model, DBInterface $db, Config $cfg)
    {
        $this->model  = $model;
        $this->db     = $db;
        $this->cfg    = $cfg;
        $this->tb     = $this->model['metadata']['tb_id'];
        // Persist only ever writes: a read-only view must not even get there.
        if ($this->isReadOnlyView()) {
            throw new ViewReadOnlyException($this->tb);
        }
        // rec_id may be an int, a string, or the full field array ['name'=>'id','val'=>N]
        $recId        = $this->model['metadata']['rec_id'];
        if (is_array($recId)) {
            $recId = $recId['val'] ?? null;
        }
        $this->id     = $recId ? (int) $recId : null;
    }

    /** True for a registered SQL view that cannot be written (view_writable = none). */
    private function isReadOnlyView(): bool
    {
        return (bool) $this->cfg->get("tables.{$this->tb}.is_view")
            && ($this->cfg->get("tables.{$this->tb}.view_writable") ?: 'none') === 'none';
    }

    /**
     * Persist all sections of the model and return an array of result counts.
     *
     * @param array       $model  Model as returned by Read::getFull() + Edit modifications
     * @param DBInterface $db     Active DB connection
     * @param Config      $cfg    Application config
     * @return array              ['core'=>[…], 'plugins'=>[…], 'manualLinks'=>[…], 'rs'=>[…]]
     */
    public static function all(array $model, DBInterface $db, Config $cfg): array
    {
        $instance = new self($model, $db, $cfg);

        $result = [];
        $result['core'] = $instance->persistCore();

        // After core, sync the id back into the instance so sub-sections can use it.
        // persistCore() already updates $this->id internally.

        // Each section has its own transaction, so when a later one fails the core
        // row of a record that was just created would stay behind on its own: take
        // it (and what was linked to it) away again.
        try {
            $result['plugins']     = $instance->persistPlugins();
            $result['manualLinks'] = $instance->persistManualLinks();
            $result['rs']          = $instance->persistRs();
        } catch (\Throwable $e) {
            if (empty($model['metadata']['rec_id']) && !empty($result['core']['id'])) {
                $instance->discardNewRecord((int) $result['core']['id']);
            }
            throw $e;
        }

        return $result;
    }

    /** Best effort: remove a record created by this call, and the plugin rows already linked to it. */
    private function discardNewRecord(int $id): void
    {
        foreach (array_keys($this->model['plugins'] ?? []) as $plg) {
            try {
                $this->db->query("DELETE FROM {$plg} WHERE id_link = ?", [$id], 'boolean');
            } catch (\Throwable $ignored) {
            }
        }
        try {
            $this->db->query("DELETE FROM {$this->tb} WHERE id = ?", [$id], 'boolean');
        } catch (\Throwable $ignored) {
        }
    }

    // ── Public single-section methods ────────────────────────────────────────

    /**
     * Value as it must reach the column: an empty value in a numeric, boolean, date or timestamp
     * column is stored as NULL (see Record\ColumnValue). Other types are left as they are.
     */
    private function forColumn(string $tb, string $fld, mixed $val): mixed
    {
        return ColumnValue::forColumn($this->cfg, $tb, $fld, $val, $this->db);
    }

    /**
     * Persist the core record (INSERT, UPDATE, or DELETE cascade).
     *
     * @return array  e.g. ['affected'=>1, 'id'=>42] or ['deleted'=>1] or ['affected'=>0]
     */
    public function persistCore(): array
    {
        // Full record deletion requested
        if (isset($this->model['core']['id']['_delete'])) {
            // deleteAll() snapshots the record inside its own transaction, so a
            // refused delete leaves no history entry behind.
            return $this->deleteAll();
        }

        // Collect changed fields. array_key_exists (not isset): a field
        // explicitly cleared to null must still reach the UPDATE/INSERT —
        // isset() treats a null _val as "not set" and would silently drop it,
        // leaving the old value in place on UPDATE (harmless on INSERT, where
        // an omitted nullable column just defaults to NULL anyway — that
        // masked this for years).
        $changed = [];
        foreach ($this->model['core'] as $fld => $data) {
            if (array_key_exists('_val', $data)) {
                $changed[$data['name']] = $this->forColumn($this->tb, $data['name'], $data['_val']);
            }
        }

        if (empty($changed)) {
            return ['affected' => 0];
        }

        if ($this->id) {
            // Second-pass filter: drop fields whose new value is string-equal to
            // the current DB value.  Edit::setCore() uses strict PHP !== which
            // fires on type mismatches (DB returns "5"/string, form sends 5/int).
            // Those "changes" produce a no-op UPDATE and a phantom history entry.
            $changed = array_filter(
                $changed,
                function ($newVal, string $fldName): bool {
                    $oldVal = $this->model['core'][$fldName]['val'] ?? null;
                    // Both null → no change.
                    if ($oldVal === null && ($newVal === null || $newVal === '')) {
                        return false;
                    }
                    // String comparison: "5" and 5 are equal, so no phantom entry.
                    return (string)($oldVal ?? '') !== (string)($newVal ?? '');
                },
                ARRAY_FILTER_USE_BOTH
            );

            if (empty($changed)) {
                return ['affected' => 0];
            }

            $setParts = array_map(fn($k) => "{$k} = ?", array_keys($changed));
            $sql      = "UPDATE {$this->tb} SET " . implode(', ', $setParts) . " WHERE id = ?";
            $values   = array_values($changed);
            $values[] = $this->id;

            // Snapshot and UPDATE in one transaction: if the database refuses
            // the UPDATE (constraint, trigger) the snapshot is rolled back too,
            // so a rejected save leaves no phantom history entry.
            $this->db->beginTransaction();
            try {
                // Snapshot the record as it is NOW, before the UPDATE is applied.
                $this->db->saveSnapshot(
                    $this->tb,
                    $this->id,
                    $this->buildSnapshotContent(),
                    'update'
                );
                $this->db->query($sql, $values, 'boolean');
                $this->db->commit();
            } catch (\Throwable $e) {
                $this->db->rollBack();
                throw $e;
            }

            return ['affected' => 1, 'id' => $this->id];
        } else {
            // INSERT
            // A NULL the column cannot hold but can default is left out: the default applies.
            $changed  = ColumnInfo::withoutNullsDefaulted($this->db, $this->tb, $changed);
            $fields   = array_keys($changed);
            $placeholders = implode(', ', array_fill(0, count($fields), '?'));
            $sql      = "INSERT INTO {$this->tb} (" . implode(', ', $fields) . ") VALUES ({$placeholders})";
            $values   = array_values($changed);

            if ($this->cfg->get("tables.{$this->tb}.is_view") && $this->db->getEngine() === 'sqlite') {
                // SQLite: after an INSERT through a view (INSTEAD OF trigger),
                // last_insert_rowid() reverts to its value from before the
                // trigger fired, so PDO::lastInsertId() would hand back the id
                // of some other row. Read the new id inside the same write
                // transaction instead: no other writer can get in between.
                $this->db->beginTransaction();
                try {
                    $this->db->query($sql, $values, 'boolean');
                    $row   = $this->db->query("SELECT MAX(id) AS m FROM {$this->tb}", [], 'read');
                    $newId = (int) ($row[0]['m'] ?? 0);
                    $this->db->commit();
                } catch (\Throwable $e) {
                    $this->db->rollBack();
                    throw $e;
                }
            } else {
                // Other engines: lastInsertId() is right through an updatable view
                // (checked on PostgreSQL and MariaDB — see ViewInsertIdEngineTest).
                $newId = (int) $this->db->query($sql, $values, 'id');
            }
            $this->id = $newId;

            // History entry of the creation: who, when and through which channel.
            // No content (the record as created is the record itself until it is changed).
            if ($newId > 0) {
                $this->db->saveSnapshot($this->tb, $newId, ['core' => [], 'plugins' => []], 'create');
            }

            return ['affected' => 1, 'id' => $this->id];
        }
    }

    /**
     * Persist all plugin rows (INSERT, UPDATE, DELETE) in a single transaction.
     *
     * @return array  ['inserted'=>N, 'updated'=>N, 'deleted'=>N]
     */
    public function persistPlugins(): array
    {
        $counts = ['inserted' => 0, 'updated' => 0, 'deleted' => 0];

        if (empty($this->model['plugins'])) {
            return $counts;
        }

        $this->db->beginTransaction();

        try {
            foreach ($this->model['plugins'] as $pluginName => $pluginData) {
                if (empty($pluginData['data'])) {
                    continue;
                }

                foreach ($pluginData['data'] as $row) {
                    $rowId = $row['id']['val'] ?? null;

                    // DELETE
                    if ($rowId && isset($row['id']['_delete'])) {
                        $this->db->query(
                            "DELETE FROM {$pluginName} WHERE id = ?",
                            [$rowId],
                            'boolean'
                        );
                        $counts['deleted']++;
                        continue;
                    }

                    // UPDATE
                    if ($rowId) {
                        $toWrite = [];
                        foreach ($row as $fld => $data) {
                            if (
                                in_array($fld, ['id', 'id_link'], true)
                                || !array_key_exists('_val', $data)
                            ) {
                                continue;
                            }
                            $toWrite[$fld] = $this->forColumn($pluginName, $fld, $data['_val']);
                        }

                        if (!empty($toWrite)) {
                            $setParts = array_map(fn($k) => "{$k} = ?", array_keys($toWrite));
                            $sql      = "UPDATE {$pluginName} SET " . implode(', ', $setParts) . " WHERE id = ?";
                            $values   = array_values($toWrite);
                            $values[] = $rowId;

                            $this->db->query($sql, $values, 'boolean');
                            $counts['updated']++;
                        }
                        continue;
                    }

                    // INSERT (no existing id)
                    $toWrite = [];
                    foreach ($row as $fld => $data) {
                        if (array_key_exists('_val', $data)) {
                            $toWrite[$fld] = $this->forColumn($pluginName, $fld, $data['_val']);
                        }
                    }

                    if (empty($toWrite)) {
                        continue;
                    }

                    if (!isset($toWrite['id_link'])) {
                        if (!$this->id) {
                            throw new \Exception("Cannot insert plugin row: core id not set. Persist core first.");
                        }
                        $toWrite['id_link'] = $this->id;
                    }

                    $toWrite      = ColumnInfo::withoutNullsDefaulted($this->db, $pluginName, $toWrite);
                    $fields       = array_keys($toWrite);
                    $placeholders = implode(', ', array_fill(0, count($fields), '?'));
                    $sql          = "INSERT INTO {$pluginName} (" . implode(', ', $fields) . ") VALUES ({$placeholders})";
                    $values       = array_values($toWrite);

                    $this->db->query($sql, $values, 'boolean');
                    $counts['inserted']++;
                }
            }

            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }

        return $counts;
    }

    /**
     * Persist manual links (userlinks table): INSERT, UPDATE sort, DELETE.
     *
     * @return array  ['inserted'=>N, 'updated'=>N, 'deleted'=>N]
     */
    public function persistManualLinks(): array
    {
        $counts = ['inserted' => 0, 'updated' => 0, 'deleted' => 0];

        if (empty($this->model['manualLinks'])) {
            return $counts;
        }

        foreach ($this->model['manualLinks'] as $link) {
            $key = $link['key'] ?? null;

            // DELETE
            if ($key && isset($link['_delete'])) {
                $this->db->query(
                    "DELETE FROM bdus_userlinks WHERE id = ?",
                    [$key],
                    'boolean'
                );
                $counts['deleted']++;
                continue;
            }

            // UPDATE sort
            if ($key && isset($link['_sort']) && !isset($link['_delete'])) {
                $this->db->query(
                    "UPDATE bdus_userlinks SET sort = ? WHERE id = ?",
                    [$link['_sort'], $key],
                    'boolean'
                );
                $counts['updated']++;
                continue;
            }

            // INSERT
            if (!$key && isset($link['_tb_id']) && isset($link['_ref_id'])) {
                if (!$this->id) {
                    throw new \Exception("Cannot insert manual link: core id not set. Persist core first.");
                }
                $sort = $link['_sort'] ?? null;
                $this->db->query(
                    "INSERT INTO bdus_userlinks (tb_one, id_one, tb_two, id_two, sort) VALUES (?, ?, ?, ?, ?)",
                    [$this->tb, $this->id, $link['_tb_id'], $link['_ref_id'], $sort],
                    'boolean'
                );
                $counts['inserted']++;
            }
        }

        return $counts;
    }

    /**
     * Persist record-set (RS) relations: INSERT, UPDATE, DELETE.
     *
     * @return array  ['inserted'=>N, 'updated'=>N, 'deleted'=>N]
     */
    public function persistRs(): array
    {
        $counts = ['inserted' => 0, 'updated' => 0, 'deleted' => 0];

        if (empty($this->model['rs'])) {
            return $counts;
        }

        foreach ($this->model['rs'] as $rs) {
            $rsId = $rs['id'] ?? null;

            // DELETE
            if ($rsId && isset($rs['_delete'])) {
                $this->db->query(
                    "DELETE FROM bdus_rs WHERE id = ?",
                    [$rsId],
                    'boolean'
                );
                $counts['deleted']++;
                continue;
            }

            // UPDATE
            if (
                $rsId
                && (isset($rs['_first']) || isset($rs['_second']) || isset($rs['_relation']))
            ) {
                $toWrite = [];
                if (isset($rs['_first']))    $toWrite['first']    = $rs['_first'];
                if (isset($rs['_second']))   $toWrite['second']   = $rs['_second'];
                if (isset($rs['_relation'])) $toWrite['relation'] = $rs['_relation'];

                if (!empty($toWrite)) {
                    $setParts = array_map(fn($k) => "{$k} = ?", array_keys($toWrite));
                    $sql      = "UPDATE bdus_rs SET " . implode(', ', $setParts) . " WHERE id = ?";
                    $values   = array_values($toWrite);
                    $values[] = $rsId;

                    $this->db->query($sql, $values, 'boolean');
                    $counts['updated']++;
                }
                continue;
            }

            // INSERT
            if (
                !$rsId
                && isset($rs['_first'])
                && isset($rs['_second'])
                && isset($rs['_relation'])
            ) {
                $this->db->query(
                    "INSERT INTO bdus_rs (tb, first, second, relation) VALUES (?, ?, ?, ?)",
                    [$this->tb, $rs['_first'], $rs['_second'], $rs['_relation']],
                    'boolean'
                );
                $counts['inserted']++;
            }
        }

        return $counts;
    }

    // ── Snapshot helpers ─────────────────────────────────────────────────────

    /**
     * Builds the snapshot payload for saveSnapshot().
     *
     * Captures the record state AS IT IS IN THE DATABASE right now (before the
     * current write is applied), so a future restore can reconstruct it exactly.
     *
     * Core fields are extracted from the model's `val` entries (already loaded
     * by Record\Read before any Edit modifications).  Plugin rows are re-queried
     * from the DB to get raw flat arrays — the model's plugin structure is too
     * rich and would complicate restore logic.
     *
     * @return array  ['core' => [field => value, …], 'plugins' => [tb => [rows]]]
     */
    private function buildSnapshotContent(): array
    {
        // Core: flatten {fieldname: {val: …}} → {fieldname: value}
        $core = [];
        foreach ($this->model['core'] as $fld => $data) {
            $core[$fld] = $data['val'] ?? null;
        }

        // Plugins: fetch raw current rows from DB for every plugin table
        // configured for this table (not just those present in the model —
        // a plugin with no rows simply gets an empty array in the snapshot).
        $plugins     = [];
        $pluginNames = $this->cfg->get("tables.{$this->tb}.plugin") ?: [];

        foreach ($pluginNames as $pluginName) {
            $rows = $this->db->query(
                "SELECT * FROM {$pluginName} WHERE id_link = ?",
                [$this->id]
            ) ?: [];
            $plugins[$pluginName] = $rows;
        }

        return ['core' => $core, 'plugins' => $plugins];
    }

    // ── Private helpers ──────────────────────────────────────────────────────

    /**
     * Delete the core record and all associated data in a single transaction.
     *
     * Handles:
     *  1. Core row
     *  2. All plugin rows (by id_link)
     *  3. All userlinks entries referencing this record
     *  4. All rs entries referencing this record (via the rs field configured in cfg)
     *
     * Files: the links go with the record; a file used only by it is deleted or left as an orphan
     * according to the caller's choice (`_files_on_delete` in the model; default: keep).
     *
     * @return array  ['deleted' => 1]
     */
    private function deleteAll(): array
    {
        if (!$this->id) {
            throw new \Exception("Cannot delete record: id not set.");
        }

        $this->db->beginTransaction();

        try {
            // 0. Snapshot the full record so it can be recovered later.
            $this->db->saveSnapshot(
                $this->tb,
                $this->id,
                $this->buildSnapshotContent(),
                'delete'
            );

            // 1. Delete core row
            $this->db->query(
                "DELETE FROM {$this->tb} WHERE id = ?",
                [$this->id],
                'boolean'
            );

            // 2. Delete all plugin rows
            foreach ($this->model['plugins'] as $pluginName => $pluginData) {
                $this->db->query(
                    "DELETE FROM {$pluginName} WHERE id_link = ?",
                    [$this->id],
                    'boolean'
                );
            }

            // 3. Delete userlinks in both directions
            $this->db->query(
                "DELETE FROM bdus_userlinks WHERE (tb_one = ? AND id_one = ?) OR (tb_two = ? AND id_two = ?)",
                [$this->tb, $this->id, $this->tb, $this->id],
                'boolean'
            );

            // 4. Delete RS entries
            // bdus_rs.first / second hold record ids (see Read::getRs() and the
            // RS endpoints), so match on this record's id. The old code matched
            // on the value of the configured rs field (e.g. a sigla): a text
            // value against an INTEGER column, which PostgreSQL rejects — making
            // the whole delete fail — and which on SQLite/MySQL never matched
            // anything, leaving orphaned RS rows behind (or, for a numeric field,
            // matching another record's id).
            if ($this->cfg->get("tables.{$this->tb}.rs")) {
                $this->db->query(
                    "DELETE FROM bdus_rs WHERE tb = ? AND (first = ? OR second = ?)",
                    [$this->tb, $this->id, $this->id],
                    'boolean'
                );
            }

            // 5. Handle file links
            // For each file linked to this record:
            //   - if the file is linked to other records too → remove only this link
            //   - if this is the only link → also purge the bdus_files row so that
            //     the orphaned file entry and physical file can be cleaned up.
            // Physical file deletion happens after commit (cannot roll back unlink).
            $linkedFiles = $this->db->query(
                "SELECT f.id, f.uuid, f.ext
                 FROM bdus_files f
                 INNER JOIN bdus_file_links fl ON fl.file_id = f.id
                 WHERE fl.table_name = ? AND fl.record_id = ?",
                [$this->tb, $this->id]
            ) ?: [];

            $toDeletePhysically = [];
            $orphaned           = [];
            foreach ($linkedFiles as $file) {
                $fileId = (int) $file['id'];
                $rows   = $this->db->query(
                    "SELECT COUNT(*) AS cnt FROM bdus_file_links
                     WHERE file_id = ? AND NOT (table_name = ? AND record_id = ?)",
                    [$fileId, $this->tb, $this->id]
                );
                $otherLinks = (int) ($rows[0]['cnt'] ?? 0);

                if ($otherLinks === 0) {
                    // Linked only here. What happens to it is the caller's choice: `delete`
                    // purges the bdus_files row and (after commit) the binary; `keep` leaves it
                    // as an orphan. Default: keep (never lose a file without being asked).
                    // The link itself is removed in the bulk DELETE below either way.
                    $on       = $this->model['_files_on_delete'] ?? [];
                    $decision = ($on['choices'][$fileId] ?? $on['default'] ?? 'keep') === 'delete' ? 'delete' : 'keep';
                    if ($decision === 'delete') {
                        $this->db->query(
                            "DELETE FROM bdus_files WHERE id = ?",
                            [$fileId],
                            'boolean'
                        );
                        $toDeletePhysically[] = ['id' => $fileId, 'uuid' => (string) $file['uuid'], 'ext' => (string) $file['ext']];
                    } else {
                        $orphaned[] = $fileId;
                    }
                }
            }

            // Remove all file links for this record (shared or exclusive).
            $this->db->query(
                "DELETE FROM bdus_file_links WHERE table_name = ? AND record_id = ?",
                [$this->tb, $this->id],
                'boolean'
            );

            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }

        // Delete physical files for orphaned entries — best-effort, outside the
        // transaction so a missing file never causes a rollback.
        if (defined('PROJ_DIR')) {
            foreach ($toDeletePhysically as $file) {
                \File\Store::remove(PROJ_DIR, $file['uuid'], $file['ext']);
            }
        }

        return [
            'deleted'        => 1,
            'deleted_files'  => array_column($toDeletePhysically, 'id'),
            'orphaned_files' => $orphaned,
        ];
    }
}
