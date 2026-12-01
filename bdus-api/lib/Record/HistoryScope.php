<?php

/**
 * @copyright 2007-2026 Julian Bogdani
 * @license AGPL-3.0; see LICENSE
 */

namespace Record;

use Auth\Access;
use Auth\Authorization;
use Auth\CurrentUser;
use Config\Config;

/**
 * Which rows of bdus_versions the current user may see. Shared by the history page and the
 * dashboard's recent-activity block, so the rule lives in one place.
 *
 * Level Reader and above keep the whole history. A user at level Enter sees only the edits of the
 * records their groups let them read.
 */
final class HistoryScope
{
    /**
     * @return array{0: string, 1: array}  SQL predicate over bdus_versions (` AND …`, or '') and its values
     */
    public static function condition(Access $access, Config $cfg): array
    {
        $level = CurrentUser::privilege();
        if ($level === null || $level <= Authorization::READ) {
            return ['', []];
        }

        $parts  = [];
        $values = [];
        foreach ($cfg->get('tables.*.name') ?: [] as $name) {
            if (!is_string($name) || preg_match('/^[A-Za-z0-9_]+$/', $name) !== 1
                || !Authorization::can('read', table: $name)) {
                continue;
            }
            [$cond, $condValues] = $access->rowCondition('read', $name);
            if ($cond === '1=1') {
                $parts[]  = 'tb = ?';
                $values[] = $name;
            } else {
                $parts[]  = "(tb = ? AND rowid IN (SELECT id FROM {$name} WHERE {$cond}))";
                $values   = array_merge($values, [$name], $condValues);
            }
        }
        return [' AND ' . ($parts ? '(' . implode(' OR ', $parts) . ')' : '1=0'), $values];
    }
}
