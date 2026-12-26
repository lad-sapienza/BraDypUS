<?php

/**
 * @copyright 2007-2026 Julian Bogdani
 * @license AGPL-3.0; see LICENSE
 */

declare(strict_types=1);

namespace Record;

use DB\DBInterface;
use SQL\Like;

/**
 * Who made the changes of the history, by name. A row of bdus_versions holds the
 * id of the user; a change made with an API key has user 0 and the id of the key
 * (`key_id`, M053), and is shown under the label of the key. A key that belongs to
 * a user (M069) records both: the change is shown as "User name (key label)".
 */
final class Authors
{
    /**
     * Adds to every row `author` (user name, key label, or "user (key label)"; null when
     * unknown) and `author_is_key`, true when only a key names the author. A label is read as it is now: renaming a key renames its
     * past changes.
     *
     * @param array  $rows     rows of bdus_versions, with `key_id` when there is one
     * @param string $userCol  key of the row holding the user id
     */
    public static function add(DBInterface $db, array $rows, string $userCol = 'userid'): array
    {
        $users = self::names($db, 'SELECT id, name FROM bdus_users', array_column($rows, $userCol));
        $keys  = self::names($db, 'SELECT id, label AS name FROM bdus_api_keys', array_column($rows, 'key_id'));

        foreach ($rows as &$row) {
            $keyId = (int) ($row['key_id'] ?? 0);
            $user  = $users[(int) ($row[$userCol] ?? 0)] ?? null;
            $key   = $keyId ? ($keys[$keyId] ?? null) : null;

            if ($keyId && $user !== null) {
                $row['author']        = $key === null ? $user : "{$user} ({$key})";
                $row['author_is_key'] = false;
                continue;
            }
            $row['author']        = $keyId ? $key : $user;
            $row['author_is_key'] = $keyId > 0;
        }
        unset($row);

        return $rows;
    }

    /**
     * The history filter by author: a number is a user id, any other text is
     * looked for in user names and key labels.
     *
     * @return array{0: string, 1: array}  SQL predicate over bdus_versions (` AND …`) and its values
     */
    public static function condition(DBInterface $db, string $search): array
    {
        if (ctype_digit($search)) {
            return [' AND userid = ?', [(int) $search]];
        }
        $like = Like::operator($db->getEngine());

        return [
            " AND (userid IN (SELECT id FROM bdus_users WHERE name {$like} ?)"
                . " OR key_id IN (SELECT id FROM bdus_api_keys WHERE label {$like} ?))",
            ["%{$search}%", "%{$search}%"],
        ];
    }

    /** id => name for the ids asked for; empty when the table cannot be read. */
    private static function names(DBInterface $db, string $select, array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (!$ids) {
            return [];
        }
        try {
            $in   = implode(',', array_fill(0, count($ids), '?'));
            $rows = $db->query("{$select} WHERE id IN ({$in})", $ids, 'read') ?: [];
        } catch (\Throwable) {
            return [];
        }

        return array_column($rows, 'name', 'id');
    }
}
