<?php
/**
 * @copyright 2007-2026 Julian Bogdani
 * @license AGPL-3.0; see LICENSE
 */

namespace Record;

use DB\DBInterface;

/**
 * What the database itself says about the columns of a table: the real type, whether
 * NULL is refused and whether a default exists.
 *
 * The configuration (`db_type`) is what the designer declared; an existing database
 * can differ from it (a native boolean declared INTEGER, a numeric column declared TEXT,
 * a NOT NULL column the configuration knows nothing about). Writing a record must follow
 * the column, not the declaration.
 */
final class ColumnInfo
{
    /** @var \WeakMap<object, array<string, array<string, array>>> db => table => column => info */
    private static ?\WeakMap $cache = null;

    /**
     * @return array<string, array{type: string, notnull: bool, has_default: bool}>
     *         column name => info. `type` is the engine's own type name, upper case.
     *         `has_default` is true for a real default and for auto-generated values.
     *         Empty when the table cannot be introspected: the database stays the last guard.
     */
    public static function of(DBInterface $db, string $tb): array
    {
        self::$cache ??= new \WeakMap();
        if (!isset(self::$cache[$db])) {
            self::$cache[$db] = [];
        }
        $cached = self::$cache[$db];
        if (!isset($cached[$tb])) {
            $cached[$tb] = self::read($db, $tb);
            self::$cache[$db] = $cached;
        }
        return $cached[$tb];
    }

    /** Forget what was read (after a schema change). */
    public static function flush(): void
    {
        self::$cache = null;
    }

    /**
     * Drops the NULL values the table cannot hold but can default: on INSERT an omitted
     * column gets its default, an explicit NULL does not.
     *
     * @param  array<string, mixed> $values column => value
     * @return array<string, mixed>
     */
    public static function withoutNullsDefaulted(DBInterface $db, string $tb, array $values): array
    {
        $info = self::of($db, $tb);
        foreach ($values as $fld => $val) {
            if ($val === null && ($info[$fld]['notnull'] ?? false) && ($info[$fld]['has_default'] ?? false)) {
                unset($values[$fld]);
            }
        }
        return $values;
    }

    private static function read(DBInterface $db, string $tb): array
    {
        $out    = [];
        $engine = $db->getEngine();
        try {
            if ($engine === 'sqlite') {
                $rows = $db->query("PRAGMA table_info('" . str_replace("'", "''", $tb) . "')", [], 'read') ?: [];
                foreach ($rows as $r) {
                    $out[(string) $r['name']] = [
                        'type'        => strtoupper(trim((string) $r['type'])),
                        // an INTEGER PRIMARY KEY is its own rowid: it fills itself
                        'notnull'     => (int) $r['notnull'] === 1 || (int) $r['pk'] > 0,
                        'has_default' => self::isRealDefault($r['dflt_value']) || (int) $r['pk'] > 0,
                    ];
                }
            } else {
                $schema = $engine === 'mysql' ? 'DATABASE()' : 'current_schema()';
                $extra  = $engine === 'mysql' ? ', extra AS x' : ', is_identity AS x';
                $rows   = $db->query(
                    "SELECT column_name AS c, data_type AS t, is_nullable AS n, column_default AS d{$extra}"
                        . " FROM information_schema.columns WHERE table_schema = {$schema} AND table_name = ?",
                    [$tb],
                    'read'
                ) ?: [];
                foreach ($rows as $r) {
                    $x    = (string) ($r['x'] ?? '');
                    $auto = $engine === 'mysql'
                        ? stripos($x, 'auto_increment') !== false || stripos($x, 'generated') !== false
                        : strtoupper($x) === 'YES';
                    $out[(string) $r['c']] = [
                        'type'        => strtoupper(trim((string) $r['t'])),
                        'notnull'     => strtoupper((string) $r['n']) === 'NO',
                        'has_default' => self::isRealDefault($r['d']) || $auto,
                    ];
                }
            }
        } catch (\Throwable) {
            // introspection is a courtesy: the database itself stays the last guard
        }
        return $out;
    }

    /** A default that is a value. `DEFAULT NULL` (any spelling, with or without a cast) is none. */
    private static function isRealDefault(mixed $default): bool
    {
        if ($default === null) {
            return false;
        }
        return preg_match('/^\s*\(?NULL\)?(::[\w\s"\[\]]+)?\s*$/i', (string) $default) !== 1;
    }
}
