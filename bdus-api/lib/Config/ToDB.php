<?php

/**
 * @copyright 2007-2025 Julian Bogdani
 * @license AGPL-3.0; see LICENSE
 */

declare(strict_types=1);

namespace Config;

use DB\DBInterface;

/**
 * Writes table, field, and relation configuration to the database
 * (bdus_cfg_tables, bdus_cfg_fields, bdus_cfg_relations).
 * This is the DB-backed counterpart of ToFiles.
 *
 * Each method is surgical — it only writes the row(s) that changed, unlike
 * ToFiles::all() which serialises the entire in-memory state on every call.
 */
class ToDB
{
    /**
     * Table attributes stored as explicit columns; everything else → extra JSON.
     * 'link' is listed here so it is NOT stored in extra — it is handled
     * separately via upsertRelations(). 'plugin_of' has no physical column
     * (dropped by M036_DropPluginOfColumn) — it is listed here only so callers
     * that still pass it (e.g. DbmlImporter, activateRadiocarbon) don't leak it
     * into extra; the real attachment lives in bdus_cfg_relations, written by
     * Config::syncPluginRelation().
     */
    private const TABLE_COLUMNS = [
        'name', 'label', 'order', 'id_field', 'preview',
        'is_plugin', 'plugin_of', 'sort', 'link', 'fields',
    ];

    /** Field attributes stored as explicit columns; everything else → extra JSON. */
    private const FIELD_COLUMNS = ['name', 'label', 'type', 'db_type', 'sort'];

    // ── Table operations ─────────────────────────────────────────────────────

    /**
     * Inserts or updates a table row in bdus_cfg_tables, then replaces all
     * forward-link relations for this table in bdus_cfg_relations.
     *
     * The legacy `links` column in bdus_cfg_tables is always set to NULL here —
     * link data is authoritative in bdus_cfg_relations after M013.
     */
    public static function upsertTable(DBInterface $db, array $tbData): void
    {
        $name = $tbData['name'] ?? null;
        if (!$name) throw new ConfigException('Cannot upsert table with no name');

        // Determine sort: use existing value if already in DB, else MAX+1.
        $existing = $db->query(
            'SELECT id, sort FROM bdus_cfg_tables WHERE name = ?',
            [$name],
            'read'
        );

        $preview   = isset($tbData['preview'])
            ? json_encode($tbData['preview'],  JSON_UNESCAPED_UNICODE)
            : null;
        // Collect all non-standard attributes into the extra JSON column.
        $extraArr = [];
        foreach ($tbData as $k => $v) {
            if (!in_array($k, self::TABLE_COLUMNS, true)) {
                $extraArr[$k] = $v;
            }
        }
        $extra = empty($extraArr) ? null : json_encode($extraArr, JSON_UNESCAPED_UNICODE);

        if ($existing) {
            $db->query(
                'UPDATE bdus_cfg_tables
                    SET label=?, order_field=?, id_field=?, preview=?,
                        is_plugin=?, links=NULL, extra=?
                  WHERE name=?',
                [
                    $tbData['label']     ?? null,
                    $tbData['order']     ?? null,
                    $tbData['id_field']  ?? 'id',
                    $preview,
                    isset($tbData['is_plugin']) ? (int)$tbData['is_plugin'] : 0,
                    $extra,
                    $name,
                ],
                'boolean'
            );
        } else {
            $maxSort = $db->query(
                'SELECT COALESCE(MAX(sort), -1) AS mx FROM bdus_cfg_tables',
                [],
                'read'
            );
            $sort = ((int)($maxSort[0]['mx'] ?? -1)) + 1;

            $db->query(
                'INSERT INTO bdus_cfg_tables
                    (name, label, order_field, id_field, preview,
                     is_plugin, sort, links, extra)
                 VALUES (?,?,?,?,?,?,?,NULL,?)',
                [
                    $name,
                    $tbData['label']     ?? null,
                    $tbData['order']     ?? null,
                    $tbData['id_field']  ?? 'id',
                    $preview,
                    isset($tbData['is_plugin']) ? (int)$tbData['is_plugin'] : 0,
                    $sort,
                    $extra,
                ],
                'boolean'
            );
        }

        // Persist forward-link relations only when 'link' is explicitly provided.
        // After the dedicated Relations panel (v5), link editing goes through
        // saveRelation/deleteRelation and the table-form payload no longer includes
        // the 'link' key — so we must not wipe existing relations on every table save.
        if (array_key_exists('link', $tbData)) {
            self::upsertRelations($db, $name, $tbData['link']);
        }
    }

    /**
     * Replaces all FK relations originating from $fromTb.
     *
     * Each element in $links has the form:
     *   [ 'other_tb' => 'periodi', 'fld' => [ ['my'=>'col', 'other'=>'id'], … ] ]
     *
     * The fld array is expanded into individual rows in bdus_cfg_relations
     * (one row per FK column pair), using the new schema introduced by M026.
     *
     * @param string $fromTb  Source table name (holds the FK columns).
     * @param array  $links   Link definitions.
     */
    public static function upsertRelations(DBInterface $db, string $fromTb, array $links): void
    {
        // Check whether bdus_cfg_relations exists (cross-engine: direct count).
        try {
            $db->query('SELECT COUNT(*) AS cnt FROM bdus_cfg_relations WHERE 1=0', [], 'read');
        } catch (\Throwable $e) {
            return; // Table not yet created — no-op.
        }

        // Defensive: drop the legacy UNIQUE(from_tb, to_tb) index from M020 if it
        // survived (e.g. re-applied after schema change). The new schema uses
        // UNIQUE(from_tb, from_col) and allows multiple FK columns between the same
        // table pair — the old index would wrongly block those inserts.
        self::dropLegacyPairIndex($db);

        // Delete existing relations where $fromTb holds the FK column.
        $db->query('DELETE FROM bdus_cfg_relations WHERE from_tb=?', [$fromTb], 'boolean');

        // Insert one row per FK column pair.
        foreach ($links as $link) {
            $toTb = $link['other_tb'] ?? null;
            if (!$toTb) continue;

            $pairs = $link['fld'] ?? [];
            foreach ($pairs as $pair) {
                $fromCol = trim($pair['my']    ?? '');
                $toCol   = trim($pair['other'] ?? '');
                if ($fromCol === '') continue;

                $db->query(
                    'INSERT INTO bdus_cfg_relations (from_tb, from_col, to_tb, to_col, on_delete, on_update)
                     VALUES (?,?,?,?,?,?)',
                    [$fromTb, $fromCol, $toTb, $toCol, 'RESTRICT', 'CASCADE'],
                    'boolean'
                );
            }
        }
    }

    /**
     * Drops the legacy UNIQUE(from_tb, to_tb) index from M020, if it is still there.
     *
     * `DROP INDEX IF EXISTS name` is SQLite/PostgreSQL syntax: MySQL needs
     * `DROP INDEX name ON table` and has no IF EXISTS for it (MariaDB accepts it
     * only in the `ON table` form), so a bare `IF EXISTS` made every relation
     * save fail on MySQL/MariaDB with a syntax error. There the index is looked
     * up first and dropped only when present.
     */
    public static function dropLegacyPairIndex(DBInterface $db): void
    {
        if ($db->getEngine() !== 'mysql') {
            $db->exec('DROP INDEX IF EXISTS cfg_rel_unique_pair');
            return;
        }

        $found = $db->query(
            "SELECT COUNT(*) AS cnt FROM information_schema.statistics
             WHERE table_schema = DATABASE() AND table_name = 'bdus_cfg_relations'
               AND index_name = 'cfg_rel_unique_pair'",
            [],
            'read'
        );
        if ((int) ($found[0]['cnt'] ?? 0) > 0) {
            $db->exec('DROP INDEX cfg_rel_unique_pair ON bdus_cfg_relations');
        }
    }

    /**
     * Renames a table row and updates all its field, template, and relation rows.
     */
    public static function renameTable(DBInterface $db, string $oldName, string $newName): void
    {
        $db->query(
            'UPDATE bdus_cfg_tables SET name=? WHERE name=?',
            [$newName, $oldName],
            'boolean'
        );
        $db->query(
            'UPDATE bdus_cfg_fields SET table_name=? WHERE table_name=?',
            [$newName, $oldName],
            'boolean'
        );
        $db->query(
            'UPDATE bdus_cfg_templates SET table_name=? WHERE table_name=?',
            [$newName, $oldName],
            'boolean'
        );
        // Update relations where this table is the source.
        $db->query(
            'UPDATE bdus_cfg_relations SET from_tb=? WHERE from_tb=?',
            [$newName, $oldName],
            'boolean'
        );
        // Update relations where this table is the target.
        $db->query(
            'UPDATE bdus_cfg_relations SET to_tb=? WHERE to_tb=?',
            [$newName, $oldName],
            'boolean'
        );
        // LAP drawings belong to the table they were imported into.
        if ((new \DB\System\Manage($db))->tableExists('bdus_lap_drawings')) {
            $db->query('UPDATE bdus_lap_drawings SET table_name=? WHERE table_name=?', [$newName, $oldName], 'boolean');
        }
        \DbAction\Registry::renameTable($db, $oldName, $newName);
    }

    /**
     * Deletes a table row and all its associated rows (fields, templates, relations).
     */
    public static function deleteTable(DBInterface $db, string $name): void
    {
        $db->query('DELETE FROM bdus_cfg_fields    WHERE table_name=?', [$name], 'boolean');
        $db->query('DELETE FROM bdus_cfg_templates WHERE table_name=?', [$name], 'boolean');
        $db->query('DELETE FROM bdus_cfg_relations WHERE from_tb=?',    [$name], 'boolean');
        // Also clean up relations where $name is the referenced side (to_tb) —
        // e.g. a plugin table's from_tb=plugin/to_tb=$name row, or any normal
        // relation pointing at $name. Without this, deleting a table left
        // dangling bdus_cfg_relations rows referencing a table that no longer
        // exists.
        $db->query('DELETE FROM bdus_cfg_relations WHERE to_tb=?',      [$name], 'boolean');
        $db->query('DELETE FROM bdus_cfg_tables    WHERE name=?',       [$name], 'boolean');
        \DbAction\Registry::deleteTable($db, $name);
    }

    /**
     * Switches a table on or off without touching the rest of its configuration:
     * `extra.active` is false while it is off (and absent while it is on).
     * Returns false when there is no such configuration row.
     */
    public static function setActive(DBInterface $db, string $name, bool $active): bool
    {
        $rows = $db->query('SELECT extra FROM bdus_cfg_tables WHERE name = ?', [$name], 'read');
        if (empty($rows)) {
            return false;
        }
        $extra = json_decode((string) ($rows[0]['extra'] ?? ''), true);
        $extra = is_array($extra) ? $extra : [];
        if ($active) {
            unset($extra['active']);
        } else {
            $extra['active'] = false;
        }
        $db->query(
            'UPDATE bdus_cfg_tables SET extra = ? WHERE name = ?',
            [$extra ? json_encode($extra, JSON_UNESCAPED_UNICODE) : null, $name],
            'boolean'
        );
        return true;
    }

    /**
     * Stores how a registered SQL view can be written (`none` | `probe` | `trigger`)
     * in the table's `extra`, leaving the rest of its configuration alone.
     * Returns false when there is no such configuration row.
     */
    public static function setViewWritable(DBInterface $db, string $name, string $level): bool
    {
        $rows = $db->query('SELECT extra FROM bdus_cfg_tables WHERE name = ?', [$name], 'read');
        if (empty($rows)) {
            return false;
        }
        $extra = json_decode((string) ($rows[0]['extra'] ?? ''), true);
        $extra = is_array($extra) ? $extra : [];
        $extra['view_writable'] = $level;
        $db->query(
            'UPDATE bdus_cfg_tables SET extra = ? WHERE name = ?',
            [json_encode($extra, JSON_UNESCAPED_UNICODE), $name],
            'boolean'
        );
        return true;
    }

    /**
     * Sets the sort order of all tables at once.
     * $sortedNames is an ordered array of table names (first = sort 0).
     */
    public static function sortTables(DBInterface $db, array $sortedNames): void
    {
        foreach ($sortedNames as $i => $name) {
            $db->query(
                'UPDATE bdus_cfg_tables SET sort=? WHERE name=?',
                [$i, $name],
                'boolean'
            );
        }
    }

    /**
     * Sets the sort order of the fields of one table at once (first = sort 0).
     */
    public static function sortFields(DBInterface $db, string $tableName, array $sortedNames): void
    {
        foreach ($sortedNames as $i => $name) {
            $db->query(
                'UPDATE bdus_cfg_fields SET sort=? WHERE table_name=? AND name=?',
                [$i, $tableName, $name],
                'boolean'
            );
        }
    }

    // ── Field operations ─────────────────────────────────────────────────────

    /**
     * Inserts or updates a single field row.
     */
    public static function upsertField(DBInterface $db, string $tableName, array $fldData): void
    {
        $name = $fldData['name'] ?? null;
        if (!$name) throw new ConfigException('Cannot upsert field with no name');

        [$cols, $extra] = self::splitField($fldData);

        $existing = $db->query(
            'SELECT id FROM bdus_cfg_fields WHERE table_name=? AND name=?',
            [$tableName, $name],
            'read'
        );

        if ($existing) {
            $db->query(
                'UPDATE bdus_cfg_fields
                    SET label=?, type=?, db_type=?, sort=?, extra=?
                  WHERE table_name=? AND name=?',
                [
                    $cols['label'],
                    $cols['type'],
                    $cols['db_type'],
                    $cols['sort'],
                    $extra,
                    $tableName,
                    $name,
                ],
                'boolean'
            );
        } else {
            // Assign sort = MAX + 1 for this table.
            $maxSort = $db->query(
                'SELECT COALESCE(MAX(sort), -1) AS mx FROM bdus_cfg_fields WHERE table_name=?',
                [$tableName],
                'read'
            );
            $sort = isset($fldData['sort'])
                ? (int)$fldData['sort']
                : ((int)($maxSort[0]['mx'] ?? -1)) + 1;

            $db->query(
                'INSERT INTO bdus_cfg_fields
                    (table_name, name, label, type, db_type, sort, extra)
                 VALUES (?,?,?,?,?,?,?)',
                [
                    $tableName,
                    $name,
                    $cols['label'],
                    $cols['type'],
                    $cols['db_type'],
                    $sort,
                    $extra,
                ],
                'boolean'
            );
        }
    }

    /**
     * Renames a field (updates the name column and the name key in extra if present).
     */
    public static function renameField(DBInterface $db, string $tableName, string $oldName, string $newName): void
    {
        $db->query(
            'UPDATE bdus_cfg_fields SET name=? WHERE table_name=? AND name=?',
            [$newName, $tableName, $oldName],
            'boolean'
        );
    }

    /**
     * Deletes a field row.
     */
    public static function deleteField(DBInterface $db, string $tableName, string $fieldName): void
    {
        $db->query(
            'DELETE FROM bdus_cfg_fields WHERE table_name=? AND name=?',
            [$tableName, $fieldName],
            'boolean'
        );
    }

    // ── Private helpers ───────────────────────────────────────────────────────

    /**
     * Splits a field array into explicit column values + extra JSON string.
     * Returns [columns_array, extra_json_or_null].
     */
    private static function splitField(array $fldData): array
    {
        $cols  = [
            'label'   => $fldData['label']   ?? null,
            'type'    => $fldData['type']     ?? 'text',
            'db_type' => $fldData['db_type']  ?? null,
            'sort'    => isset($fldData['sort']) ? (int)$fldData['sort'] : null,
        ];

        $extra = [];
        foreach ($fldData as $k => $v) {
            if (!in_array($k, self::FIELD_COLUMNS, true)) {
                $extra[$k] = $v;
            }
        }

        return [$cols, empty($extra) ? null : json_encode($extra, JSON_UNESCAPED_UNICODE)];
    }
}
