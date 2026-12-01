<?php

/**
 * @copyright 2007-2025 Julian Bogdani
 * @license AGPL-3.0; see LICENSE
 */

namespace Config;

/**
 * Fields whose value is the server's: `auto` in the field config says what it holds.
 *
 *  - `created_at` — date and time of the INSERT
 *  - `updated_at` — date and time of the last write (INSERT included)
 *  - `updated_by` — id of the user (null for an API key) who made the last write
 *  - `creator`    — the id of the author, which the server has always forced (marker only: the
 *                   column exists on every table, Record\Save keeps writing it)
 *
 * They are ordinary configured fields (name, label, position are the project's) that are always
 * read-only: Record\Save drops what a client sends for them and writes its own value.
 */
final class AutoFields
{
    public const KINDS = ['created_at', 'updated_at', 'updated_by', 'creator'];

    /** Database types a kind can live in. */
    private const DB_TYPES = [
        'created_at' => ['TIMESTAMP', 'DATE'],
        'updated_at' => ['TIMESTAMP', 'DATE'],
        'updated_by' => ['INTEGER'],
        'creator'    => ['INTEGER'],
    ];

    /** What "Add system fields" creates: name => [kind, label, db_type]. */
    public const STANDARD = [
        'created_at' => ['created_at', 'Created at',  'TIMESTAMP'],
        'updated_at' => ['updated_at', 'Updated at',  'TIMESTAMP'],
        'updated_by' => ['updated_by', 'Updated by',  'INTEGER'],
    ];

    /** The kind of a field definition, or null. */
    public static function kind(array $fld): ?string
    {
        $k = $fld['auto'] ?? null;
        return is_string($k) && in_array($k, self::KINDS, true) ? $k : null;
    }

    /** @return array<string,string> kind => field name, for the fields of $tb that have one */
    public static function forTable(Config $cfg, string $tb): array
    {
        $out = [];
        foreach ($cfg->get("tables.{$tb}.fields") ?: [] as $name => $fld) {
            $kind = is_array($fld) ? self::kind($fld) : null;
            if ($kind !== null && !isset($out[$kind])) {
                $out[$kind] = (string) ($fld['name'] ?? $name);
            }
        }
        return $out;
    }

    /** The names of the fields of $tb a client may not write. */
    public static function names(Config $cfg, string $tb): array
    {
        return array_values(self::forTable($cfg, $tb));
    }

    /**
     * Checks a field definition about to be saved: the kind is known, the database type fits,
     * and no other field of the table already holds it.
     *
     * @return string|null an error code, or null when fine
     */
    public static function validate(Config $cfg, string $tb, array $fld): ?string
    {
        $kind = $fld['auto'] ?? null;
        if ($kind === null || $kind === '') {
            return null;
        }
        if (!is_string($kind) || !in_array($kind, self::KINDS, true)) {
            return 'invalid_auto_field';
        }
        $dbType = strtoupper((string) ($fld['db_type'] ?? ''));
        if ($dbType !== '' && !in_array($dbType, self::DB_TYPES[$kind], true)) {
            return 'auto_field_db_type';
        }
        $other = self::forTable($cfg, $tb)[$kind] ?? null;
        if ($other !== null && $other !== ($fld['name'] ?? null)) {
            return 'auto_field_duplicate';
        }
        return null;
    }

    /** The value of a kind for a write happening now; the user comes from the current principal. */
    public static function value(string $kind): int|string|null
    {
        return match ($kind) {
            'created_at', 'updated_at' => gmdate('Y-m-d H:i:s'),
            'updated_by', 'creator'    => \Auth\CurrentUser::id() ?: null,
        };
    }

    /**
     * The server's values for a write.
     *
     * @param bool $creating true for an INSERT (created_at is written), false for an UPDATE
     * @return array<string,mixed> field name => value
     */
    public static function stamp(Config $cfg, string $tb, bool $creating): array
    {
        $out = [];
        foreach (self::forTable($cfg, $tb) as $kind => $name) {
            if ($kind === 'creator') {
                continue;   // written by Record\Save on its own, as it always was
            }
            if ($kind === 'created_at' && !$creating) {
                continue;
            }
            $out[$name] = self::value($kind);
        }
        return $out;
    }

    /** $core without the fields a client may not write. */
    public static function strip(Config $cfg, string $tb, array $core): array
    {
        foreach (self::names($cfg, $tb) as $name) {
            unset($core[$name]);
        }
        return $core;
    }
}
