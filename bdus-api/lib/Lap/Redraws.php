<?php

/**
 * @copyright 2007-2026 Julian Bogdani
 * @license AGPL-3.0; see LICENSE
 */

declare(strict_types=1);

namespace Lap;

/**
 * Which drawing is current when the same piece was drawn more than once.
 *
 * Drawings with the same LAP id (compared as it is, suffix included, after trimming) are drawings of
 * the same piece: the one created last is current and the others are superseded by it. Nothing is
 * stored as a decision: the result is computed again from the ids as they are now, so it does not
 * depend on the order of the imports, and correcting an id brings a drawing back.
 *
 * Not compared: a drawing with no id, and one whose `uid` is not a creation date (the fallback uid
 * is a hash, which says nothing about which one is later).
 */
final class Redraws
{
    /**
     * @param iterable<array{uid: string, lap_id: string}> $drawings
     * @return array<string, string> uid of the superseded drawing => uid of the one that supersedes it
     */
    public static function resolve(iterable $drawings): array
    {
        $groups = [];
        foreach ($drawings as $d) {
            $id = trim((string) $d['lap_id']);
            if ($id !== '' && self::isDate((string) $d['uid'])) {
                $groups[$id][] = $d;
            }
        }

        $out = [];
        foreach ($groups as $group) {
            if (count($group) < 2) {
                continue;
            }
            // The uid is the creation date: the latest first.
            usort($group, static fn(array $a, array $b): int => strcmp((string) $b['uid'], (string) $a['uid']));
            $current = array_shift($group);
            foreach ($group as $old) {
                $out[(string) $old['uid']] = (string) $current['uid'];
            }
        }

        return $out;
    }

    /** True for the uid of a drawing that carries its creation date (ISO 8601). */
    public static function isDate(string $uid): bool
    {
        return (bool) preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}/', $uid);
    }
}
