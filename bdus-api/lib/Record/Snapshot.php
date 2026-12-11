<?php

/**
 * @copyright 2007-2026 Julian Bogdani
 * @license AGPL-3.0; see LICENSE
 */

namespace Record;

use Config\Config;
use DB\DBInterface;

/**
 * Reads records as their history stores them, many at a time: for the writes that change records
 * in bulk (database actions, find and replace).
 */
final class Snapshot
{
    /** Ids bound per statement. */
    public const CHUNK = 5000;

    /**
     * The records $ids of $tb as they are now, core row and plugin rows, keyed by id.
     *
     * With $lock (not for SQLite, which has no FOR UPDATE) the core rows stay locked until the
     * end of the transaction, and are read as they are in the database, not as the transaction
     * first saw them (MariaDB's repeatable read).
     *
     * @return array<int, array{core: array, plugins: array<string, array>}>
     */
    public static function read(DBInterface $db, Config $cfg, string $tb, array $ids, bool $lock): array
    {
        $plugins = $cfg->get("tables.{$tb}.plugin") ?: [];
        $forUpdate = $lock ? ' FOR UPDATE' : '';
        $out = [];
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            $in   = implode(', ', array_fill(0, count($chunk), '?'));
            $rows = $db->query("SELECT * FROM {$tb} WHERE id IN ({$in}){$forUpdate}", $chunk, 'read') ?: [];
            foreach ($rows as $row) {
                $out[(int) $row['id']] = ['core' => $row, 'plugins' => array_fill_keys($plugins, [])];
            }
            foreach ($plugins as $plugin) {
                $children = $db->query(
                    "SELECT * FROM {$plugin} WHERE id_link IN ({$in}) ORDER BY id",
                    $chunk,
                    'read'
                ) ?: [];
                foreach ($children as $child) {
                    if (isset($out[(int) $child['id_link']])) {
                        $out[(int) $child['id_link']]['plugins'][$plugin][] = $child;
                    }
                }
            }
        }
        return $out;
    }
}
