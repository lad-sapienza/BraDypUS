<?php

/**
 * @copyright 2007-2025 Julian Bogdani
 * @license AGPL-3.0; see LICENSE
 */

namespace SQL\Filter;

use Config\Config;
use SQL\Fold;
use SQL\Like;

/**
 * Converts a Directus-compatible JSON filter array to a SQL WHERE clause + bound values.
 *
 * ## Main-table field condition
 *   [ "status" => ["_eq" => "active"], "name" => ["_icontains" => "pompeii"] ]
 *
 * ## Cross-table condition — plugin (id_link convention)
 *   [ "photos" => [ "description" => ["_icontains" => "amphora"] ] ]
 *   → id IN (SELECT id_link FROM photos WHERE description LIKE ?)
 *
 * ## Cross-table condition — backlinked table (explicit FK column)
 *   [ "m_msplaces" => [ "type" => ["_eq" => "discovery"] ] ]
 *   → places.id IN (SELECT place FROM m_msplaces WHERE type = ?)
 *   (requires "manuscripts:m_msplaces:place" in cfg.tables.places.backlinks)
 *
 * ## Two-hop cross-table condition (backlink → plugin_of parent)
 *   [ "m_msplaces" => [ "manuscripts" => [ "palimpsest" => ["_eq" => 1] ] ] ]
 *   → places.id IN (
 *        SELECT place FROM m_msplaces
 *        WHERE id_link IN (SELECT id FROM manuscripts WHERE palimpsest = ?)
 *      )
 *   Requires: "manuscripts:m_msplaces:place" in places.backlinks
 *           AND cfg.tables.m_msplaces.plugin_of = 'manuscripts'
 *
 * ## Lookup-field condition (id_from_tb traversal)
 *   [ "period" => [ "name" => ["_eq" => "Medieval"] ] ]
 *   → us.period IN (SELECT id FROM periods WHERE name = ?)
 *   (requires cfg.tables.us.fields.period.id_from_tb = 'periods';
 *    lookup fields store the id of the referenced record)
 *   Also works inside plugin/backlink subqueries:
 *   [ "photos" => [ "period" => [ "name" => ["_eq" => "Medieval"] ] ] ]
 *
 * ## Logical groups
 *   [ "_and" => [ [...], [...] ] ]
 *   [ "_or"  => [ [...], [...] ] ]
 *
 * ## URL bracket notation (GET)
 *   ?filter[status][_eq]=active
 *   ?filter[photos][description][_icontains]=amphora
 *   ?filter[_or][0][type][_eq]=site&filter[_or][1][type][_eq]=find
 *
 * ## Base64-encoded GET param
 *   ?filter=BASE64_JSON   (backend auto-decodes; used for URL persistence)
 *
 * Security: field names are validated against the table config allow-list.
 * All values are bound via PDO prepared-statement placeholders.
 */
class JsonFilter
{
    /** Operators supported as array keys inside a field condition. */
    public const ALLOWED_OPS = [
        '_eq', '_neq',
        '_lt', '_lte', '_gt', '_gte',
        '_contains', '_icontains', '_ncontains',
        '_starts_with', '_ends_with', '_nstarts_with', '_nends_with',
        '_in', '_nin',
        '_null', '_nnull',
        '_empty', '_nempty',       // convenience: IS NULL OR = '' / IS NOT NULL AND != ''
        '_between',                // value: [low, high]
        '_chrono_overlap',         // fuzzy-date: [low, high] with NULL ante/post quem semantics
    ];

    /** chrono_* columns added to core tables by the fuzzy-date plugin. */
    private const CHRONO_FIELDS = [
        'chrono_from', 'chrono_to', 'chrono_label', 'chrono_certainty', 'chrono_period',
    ];

    private const LOGICAL_OPS = ['_and', '_or'];

    /**
     * @param string $engine  DB engine ('sqlite' | 'mysql' | 'pgsql'), used to
     *                        make the LIKE-based operators case-insensitive on
     *                        PostgreSQL too — see \SQL\Like. Empty (the
     *                        default) keeps the plain LIKE.
     */
    public function __construct(
        private readonly Config $cfg,
        private readonly string $tb,
        private readonly string $engine = ''
    ) {}

    // ── Public API ─────────────────────────────────────────────────────────────

    /**
     * Convert a filter array to [sql_where_clause, bound_values].
     * Returns ['1=1', []] for an empty filter.
     *
     * @param  array $filter  Nested filter array
     * @return array{0: string, 1: array}
     * @throws FilterException on invalid field name, operator, or plugin reference
     */
    public function toSql(array $filter): array
    {
        if (empty($filter)) {
            return ['1=1', []];
        }
        [$parts, $values] = $this->parseNode($filter);
        if (empty($parts)) {
            return ['1=1', []];
        }
        return ['(' . implode(' AND ', $parts) . ')', $values];
    }

    // ── Parsing ───────────��────────────────────────────��───────────────────────

    /**
     * Parse one filter node — a logical group, main-table field conditions,
     * or cross-table (plugin) conditions.
     *
     * Detection rule: if a key's value object has its first sub-key starting
     * with '_', it is a field condition  → { field: { _op: val } }.
     * Otherwise the key is a related table → { plugin: { field: { _op: val } } }.
     *
     * @return array{0: string[], 1: array}  [sql_parts, values]
     */
    private function parseNode(array $node): array
    {
        $parts  = [];
        $values = [];

        foreach ($node as $key => $value) {
            if ($key === '_and') {
                [$sql, $vals] = $this->parseLogical('AND', $value);
                $parts[]      = $sql;
                $values       = array_merge($values, $vals);

            } elseif ($key === '_or') {
                [$sql, $vals] = $this->parseLogical('OR', $value);
                $parts[]      = $sql;
                $values       = array_merge($values, $vals);

            } else {
                $valueArr    = (array) $value;
                $firstSubKey = array_key_first($valueArr);

                if ($firstSubKey === null) {
                    continue;  // empty condition — skip
                }

                // A field condition has an operator-like first sub-key (_eq, _lt, …).
                // A logical op (_and/_or) as first sub-key means the key is a lookup
                // field or related table whose nested filter starts with a group.
                $subKeyIsOp = str_starts_with((string) $firstSubKey, '_')
                    && !in_array($firstSubKey, self::LOGICAL_OPS, true);

                if ($subKeyIsOp && $this->isLinksField($key)) {
                    // Virtual field of the files table: its links to records
                    foreach ($valueArr as $op => $val) {
                        [$sql, $vals] = $this->buildLinksCondition($op, $val);
                        $parts[]      = $sql;
                        $values       = array_merge($values, $vals);
                    }
                } elseif ($subKeyIsOp) {
                    // Main-table field condition: { field: { _op: val, ... } }
                    $field = $this->validateField($key);
                    $col   = $this->tb . '.' . $field;
                    foreach ($valueArr as $op => $val) {
                        if ($op === '_chrono_overlap') {
                            [$sql, $vals] = $this->buildChronoOverlap($field, $val);
                        } else {
                            [$sql, $vals] = $this->buildCondition($col, $op, $val, !$this->isTextColumn($this->tb, $field));
                        }
                        $parts[]  = $sql;
                        $values   = array_merge($values, $vals);
                    }
                } else {
                    // Nested condition. The key is either a lookup field
                    // (id_from_tb traversal) or a related table (plugin/backlink).
                    $refTb = $this->lookupRefTb($this->tb, $key);
                    if ($refTb !== null) {
                        [$sql, $vals] = $this->buildLookupCondition(
                            $this->tb . '.' . $key, $refTb, $valueArr
                        );
                    } else {
                        [$sql, $vals] = $this->buildRelatedCondition($key, $valueArr);
                    }
                    $parts[]      = $sql;
                    $values       = array_merge($values, $vals);
                }
            }
        }

        return [$parts, $values];
    }

    /** @return array{0: string, 1: array} */
    private function parseLogical(string $connector, array $items): array
    {
        $subParts = [];
        $values   = [];

        foreach ($items as $subFilter) {
            if (!is_array($subFilter)) {
                throw new FilterException("Each element of a logical group must be an array.");
            }
            [$subP, $subV] = $this->parseNode($subFilter);
            if (!empty($subP)) {
                $subParts[] = '(' . implode(' AND ', $subP) . ')';
                $values     = array_merge($values, $subV);
            }
        }

        if (empty($subParts)) {
            return ['1=1', []];
        }

        return ['(' . implode(" {$connector} ", $subParts) . ')', $values];
    }

    /**
     * Dispatches a cross-table filter condition to the appropriate subquery builder.
     *
     * Two relationship styles are supported:
     *
     * 1. **Plugin table** (id_link convention)
     *    Configured via `cfg.tables.{main}.plugin[]`.
     *    → `{main}.id IN (SELECT id_link FROM {plugin} WHERE ...)`
     *
     * 2. **Backlinked table** (explicit FK column)
     *    Configured via `cfg.tables.{main}.backlinks[]` as `"{refTb}:{viaTb}:{fkCol}"`.
     *    The filter key is matched against `viaTb`; `fkCol` is the column in `viaTb`
     *    that points back to the current table.
     *    → `{main}.id IN (SELECT {fkCol} FROM {viaTb} WHERE ...)`
     *    Example: `places` backlink `manuscripts:m_msplaces:place`
     *    → `places.id IN (SELECT place FROM m_msplaces WHERE ...)`
     *
     * @param string $relatedTb   Related table name as supplied in the filter key
     * @param array  $conditions  { field: { _op: val }, ... }
     * @return array{0: string, 1: array}
     * @throws FilterException if $relatedTb is neither a plugin nor a backlinked table
     */
    private function buildRelatedCondition(string $relatedTb, array $conditions): array
    {
        // Path 1: direct plugin (id_link convention)
        $plugins = (array) ($this->cfg->get("tables.{$this->tb}.plugin") ?? []);
        if (in_array($relatedTb, $plugins, true)) {
            return $this->buildPluginSubquery($relatedTb, $conditions);
        }

        // Path 2: backlinked table (explicit FK column)
        $fkCol = $this->findBacklinkFkCol($relatedTb);
        if ($fkCol !== null) {
            return $this->buildFkSubquery($relatedTb, $fkCol, $conditions);
        }

        throw new FilterException(
            "'{$relatedTb}' is not a plugin, backlinked table, "
            . "or lookup (id_from_tb) field of '{$this->tb}'."
        );
    }

    /**
     * Builds: `{main}.id IN (SELECT id_link FROM {plugin} WHERE ...)`
     *
     * @return array{0: string, 1: array}
     */
    private function buildPluginSubquery(string $pluginTb, array $conditions): array
    {
        [$subParts, $subValues] = $this->buildSubconditions($pluginTb, $conditions);

        if (empty($subParts)) {
            return ['1=1', []];
        }

        $sql = "{$this->tb}.id IN "
             . "(SELECT id_link FROM {$pluginTb} "
             . "WHERE " . implode(' AND ', $subParts) . ')';

        return [$sql, $subValues];
    }

    /**
     * Builds: `{main}.id IN (SELECT {fkCol} FROM {viaTb} WHERE ...)`
     *
     * Used when the related table references the current table via an explicit
     * FK column (backlink style), rather than the id_link convention.
     *
     * @return array{0: string, 1: array}
     */
    private function buildFkSubquery(string $viaTb, string $fkCol, array $conditions): array
    {
        [$subParts, $subValues] = $this->buildSubconditions($viaTb, $conditions);

        if (empty($subParts)) {
            return ['1=1', []];
        }

        $sql = "{$this->tb}.id IN "
             . "(SELECT {$fkCol} FROM {$viaTb} "
             . "WHERE " . implode(' AND ', $subParts) . ')';

        return [$sql, $subValues];
    }

    /**
     * Validates and compiles field/table conditions for a subquery on a related table.
     *
     * Each entry in $conditions is classified as one of:
     *
     * 1. **Field condition** — value's first key is a field operator (in ALLOWED_OPS):
     *    `{ field: { _eq: val } }` → compiled directly via buildCondition.
     *
     * 2. **Nested table reference** — value's first key is NOT a field operator
     *    (either a logical op `_and`/`_or`, or a bare field name):
     *    `{ nestedTb: { field: { _op: val } } }`
     *    `{ nestedTb: { _and: [ { field: { _op: val } }, … ] } }`
     *    → compiled via buildNestedCondition, which delegates to a recursive JsonFilter.
     *
     * The distinction is: field operators (`_eq`, `_lt`, …) vs logical operators
     * (`_and`, `_or`) vs non-operator keys (bare field/table names).
     * Only ALLOWED_OPS keys signal a field condition; `_and`/`_or` as a first
     * sub-key mean the enclosing key is a nested table, not a field name.
     *
     * @return array{0: string[], 1: array}  [sql_parts, bound_values]
     */
    private function buildSubconditions(string $relatedTb, array $conditions): array
    {
        $subParts  = [];
        $subValues = [];

        foreach ($conditions as $key => $opConditions) {
            $opArr    = (array) $opConditions;
            $firstKey = (string) (array_key_first($opArr) ?? '');

            if ($firstKey === '') {
                continue; // empty condition — skip
            }

            // A field condition has a field-operator (e.g. _eq, _lt) as its first key.
            // Logical operators (_and, _or) as the first key mean $key is a nested table.
            $isFieldOp = in_array($firstKey, self::ALLOWED_OPS, true);

            if ($isFieldOp) {
                // Field condition: { field: { _op: val } }
                $this->validatePluginField($relatedTb, $key);
                foreach ($opArr as $op => $val) {
                    [$condSql, $condVals] = $this->buildCondition($key, $op, $val, !$this->isTextColumn($relatedTb, $key));
                    $subParts[]  = $condSql;
                    $subValues   = array_merge($subValues, $condVals);
                }
            } else {
                // Nested reference: a lookup field of $relatedTb (id_from_tb traversal)
                // or its plugin_of parent table.
                $refTb = $this->lookupRefTb($relatedTb, $key);
                if ($refTb !== null) {
                    [$nestedSql, $nestedVals] = $this->buildLookupCondition($key, $refTb, $opArr);
                } else {
                    // { nestedTb: { field: { _op } } }  or  { nestedTb: { _and: [ … ] } }
                    [$nestedSql, $nestedVals] = $this->buildNestedCondition($relatedTb, $key, $opArr);
                }
                $subParts[]  = $nestedSql;
                $subValues   = array_merge($subValues, $nestedVals);
            }
        }

        return [$subParts, $subValues];
    }

    /**
     * Builds the WHERE fragments for a one-hop join from $viaTb to its plugin_of parent.
     *
     * This is the "second hop" when a filter traverses:
     *   main → via backlink/plugin ($viaTb) → plugin_of parent ($nestedTb)
     *
     * Example (PAThs, simple):
     *   filter[m_msplaces][manuscripts][palimpsest][_eq]=1
     *   → id_link IN (SELECT id FROM manuscripts WHERE manuscripts.palimpsest = ?)
     *
     * Example (PAThs, with logical group):
     *   filter[m_msplaces][manuscripts][_and][][chronofrom][_gt]=599
     *   filter[m_msplaces][manuscripts][_and][][chronofrom][_lt]=700
     *   → id_link IN (SELECT id FROM manuscripts WHERE (manuscripts.chronofrom > ? AND manuscripts.chronofrom < ?))
     *
     * Conditions on $nestedTb are compiled by creating a recursive JsonFilter for
     * that table, so all operators, logical groups, and field validation work correctly.
     *
     * Restriction: $nestedTb MUST equal cfg.tables.{viaTb}.plugin_of.
     * Three-or-more hops are not supported.
     *
     * @param string $viaTb      Intermediate table (e.g. 'm_msplaces')
     * @param string $nestedTb   Target table (e.g. 'manuscripts'); must be viaTb's plugin_of
     * @param array  $conditions Any filter structure valid for $nestedTb
     * @return array{0: string, 1: array}
     * @throws FilterException if $nestedTb is not viaTb's plugin_of parent
     */
    private function buildNestedCondition(string $viaTb, string $nestedTb, array $conditions): array
    {
        $pluginOf = $this->cfg->get("tables.{$viaTb}.plugin_of") ?: null;

        if ($pluginOf !== $nestedTb) {
            throw new FilterException(
                "'{$nestedTb}' is not a supported nested filter table of '{$viaTb}'. "
                . ($pluginOf
                    ? "Only '{$pluginOf}' (plugin_of parent) is supported."
                    : "'{$viaTb}' has no plugin_of parent configured.")
            );
        }

        // Delegate to a recursive JsonFilter for $nestedTb.
        // This handles all operators and logical groups (_and/_or) correctly,
        // with full field validation against the nested table's config.
        $nestedFilter = new self($this->cfg, $nestedTb);
        [$nestedSql, $nestedValues] = $nestedFilter->toSql($conditions);

        if ($nestedSql === '1=1') {
            return ['1=1', []];
        }

        $idField = $this->cfg->get("tables.{$nestedTb}.id_field") ?: 'id';

        // id_link IN (SELECT id FROM manuscripts WHERE …)
        $sql = "id_link IN "
             . "(SELECT {$idField} FROM {$nestedTb} WHERE {$nestedSql})";

        return [$sql, $nestedValues];
    }

    /**
     * Builds: `{col} IN (SELECT id FROM {refTb} WHERE ...)`
     *
     * Used for lookup fields (id_from_tb): the column stores the id of a record
     * in $refTb, so conditions on $refTb's own fields are resolved through an
     * IN-subquery. Conditions are compiled by a recursive JsonFilter for $refTb,
     * so all operators, logical groups, field validation — and further lookup
     * hops — work transparently.
     *
     * @param string $col        Qualified column ('us.period') or bare field name
     *                           when used inside a subquery context
     * @param string $refTb      Referenced table from the field's id_from_tb config
     * @param array  $conditions Any filter structure valid for $refTb
     * @return array{0: string, 1: array}
     */
    private function buildLookupCondition(string $col, string $refTb, array $conditions): array
    {
        $refFilter = new self($this->cfg, $refTb);
        [$refSql, $refValues] = $refFilter->toSql($conditions);

        if ($refSql === '1=1') {
            return ['1=1', []];
        }

        // Lookup fields store the referenced record's id (see Record\Read::getTbRecord:
        // LEFT JOIN ref ON ref.id = tb.field), so the subquery selects id.
        $sql = "{$col} IN (SELECT id FROM {$refTb} WHERE {$refSql})";

        return [$sql, $refValues];
    }

    /**
     * Returns the id_from_tb target table of $field in $tb's config,
     * or null when $field is not a configured field or has no id_from_tb.
     *
     * A non-null return also guarantees $field is a valid column name of $tb
     * (it was matched against the config allow-list), so it is safe to embed.
     */
    private function lookupRefTb(string $tb, string $field): ?string
    {
        $fields = $this->cfg->get("tables.{$tb}.fields") ?? [];
        foreach ((is_array($fields) ? $fields : []) as $f) {
            if (($f['name'] ?? null) === $field) {
                return $f['id_from_tb'] ?? null;
            }
        }
        return null;
    }

    /**
     * Returns the FK column name in $relatedTb that points back to $this->tb,
     * by scanning the backlinks config of $this->tb.
     *
     * Backlink format: "{refTb}:{viaTb}:{fkCol}"
     * We look for entries where viaTb === $relatedTb.
     *
     * Returns null if no matching backlink entry is found.
     */
    private function findBacklinkFkCol(string $relatedTb): ?string
    {
        $blData = (array) ($this->cfg->get("tables.{$this->tb}.backlinks") ?? []);
        foreach ($blData as $bl) {
            $parts = array_values(
                array_filter(array_map('trim', explode(':', (string) $bl)), 'strlen')
            );
            // parts: [0 => refTb, 1 => viaTb, 2 => fkCol]
            if (count($parts) === 3 && $parts[1] === $relatedTb) {
                return $parts[2];
            }
        }
        return null;
    }

    /**
     * Build a single SQL condition for one column + one operator + value.
     *
     * @param string $col  Qualified column (e.g. 'us.status') or bare field name
     *                     when used inside a subquery context.
     * @param bool $nonText The column is not a text column (integer, real, date…):
     *                     comparing it with '' is a type error on PostgreSQL, so
     *                     `_empty` / `_nempty` reduce to the NULL tests.
     * @return array{0: string, 1: array}
     * @throws FilterException on unknown operator or invalid value shape
     */
    private function buildCondition(string $col, string $op, mixed $val, bool $nonText = false): array
    {
        if (!in_array($op, self::ALLOWED_OPS, true)) {
            throw new FilterException("Unknown filter operator: {$op}");
        }

        $like  = Like::operator($this->engine);
        $nlike = Like::operator($this->engine, true);
        // Accent-insensitive search when enabled (SQL\Fold); otherwise the same text as ever.
        $fcol  = Fold::col($this->engine, $col);
        $fval  = Fold::val($this->engine);

        return match ($op) {
            '_eq'          => ["{$col} = ?",          [$val]],
            '_neq'         => ["{$col} != ?",          [$val]],
            '_lt'          => ["{$col} < ?",           [$val]],
            '_lte'         => ["{$col} <= ?",          [$val]],
            '_gt'          => ["{$col} > ?",           [$val]],
            '_gte'         => ["{$col} >= ?",          [$val]],
            '_contains'    => ["{$fcol} {$like} {$fval}",     ['%' . $val . '%']],
            '_icontains'   => ["{$fcol} {$like} {$fval}",     ['%' . $val . '%']],
            '_ncontains'   => ["{$fcol} {$nlike} {$fval}",    ['%' . $val . '%']],
            '_starts_with'  => ["{$fcol} {$like} {$fval}",    [$val . '%']],
            '_ends_with'    => ["{$fcol} {$like} {$fval}",    ['%' . $val]],
            '_nstarts_with' => ["{$fcol} {$nlike} {$fval}",   [$val . '%']],
            '_nends_with'   => ["{$fcol} {$nlike} {$fval}",   ['%' . $val]],
            '_in'          => $this->buildIn($col, (array) $val, false),
            '_nin'         => $this->buildIn($col, (array) $val, true),
            '_null'        => $this->isTruthy($val) ? ["{$col} IS NULL",     []] : ["{$col} IS NOT NULL", []],
            '_nnull'       => $this->isTruthy($val) ? ["{$col} IS NOT NULL", []] : ["{$col} IS NULL",     []],
            '_empty'       => $nonText ? ["{$col} IS NULL", []]     : ["({$col} IS NULL OR {$col} = '')",        []],
            '_nempty'      => $nonText ? ["{$col} IS NOT NULL", []] : ["({$col} IS NOT NULL AND {$col} != '')",  []],
            '_between'     => $this->buildBetween($col, $val),
        };
    }

    // ── Files: the virtual `links` field ───────────────────────────────────────

    /** Name of the virtual field of the files table that stands for its rows of bdus_file_links. */
    public const FILES_TABLE = 'bdus_files';
    public const LINKS_FIELD = 'links';

    private function isLinksField(string $name): bool
    {
        return $this->tb === self::FILES_TABLE && $name === self::LINKS_FIELD;
    }

    /**
     * A condition on the links of a file (rows of bdus_file_links, N-N with the records):
     *
     *   links: { _empty: true }          no link at all (an orphan)      — `_nempty: true` is the opposite
     *   links: { _eq: "tb" | _in: [...] } linked to a record of that table (or of one of them)
     *   links: { _neq: "tb" | _nin: [...] } not linked to any record of that table (or of any of them)
     *
     * Compiled to EXISTS / NOT EXISTS: a file with several links is still one row.
     *
     * @return array{0: string, 1: array}
     * @throws FilterException on an operator that makes no sense here
     */
    private function buildLinksCondition(string $op, mixed $val): array
    {
        $sub = "SELECT 1 FROM bdus_file_links fl WHERE fl.file_id = {$this->tb}.id";

        if ($op === '_empty' || $op === '_nempty') {
            $none = ($op === '_empty') === $this->isTruthy($val);
            return [($none ? 'NOT EXISTS' : 'EXISTS') . " ({$sub})", []];
        }

        if (!in_array($op, ['_eq', '_in', '_neq', '_nin'], true)) {
            throw new FilterException("Operator {$op} is not supported on the files field 'links'.");
        }

        $tables = array_values(array_filter(array_map('strval', (array) $val), fn($t) => $t !== ''));
        if (!$tables) {
            throw new FilterException("The files field 'links' needs at least one table name.");
        }
        $in = implode(', ', array_fill(0, count($tables), '?'));
        $exists = in_array($op, ['_eq', '_in'], true) ? 'EXISTS' : 'NOT EXISTS';

        return ["{$exists} ({$sub} AND fl.table_name IN ({$in}))", $tables];
    }

    // ── Helpers ────────────────────────────────────────────────────────────────

    /**
     * Whether $field of $tb holds text. Anything with a declared non-text db_type
     * (INTEGER, REAL, DATE, TIMESTAMP…) is not: the fuzzy-date chrono_from /
     * chrono_to / chrono_certainty columns and `id` are integers even when the
     * configuration does not list them.
     */
    private function isTextColumn(string $tb, string $field): bool
    {
        if ($field === 'id' || in_array($field, ['chrono_from', 'chrono_to', 'chrono_certainty'], true)) {
            return false;
        }
        $fields = $this->cfg->get("tables.{$tb}.fields") ?? [];
        foreach ((is_array($fields) ? $fields : []) as $f) {
            if (($f['name'] ?? null) === $field) {
                $dbType = strtoupper((string) ($f['db_type'] ?? ''));
                return $dbType === '' || (bool) preg_match('/^(TEXT|VARCHAR|CHAR|CLOB|JSON)/', $dbType);
            }
        }
        return true;
    }

    private function isTruthy(mixed $val): bool
    {
        if (is_bool($val)) return $val;
        if (is_int($val))  return $val !== 0;
        return !in_array(strtolower(trim((string) $val)), ['false', '0', 'no', 'off', ''], true);
    }

    private function buildIn(string $col, array $vals, bool $negate): array
    {
        if (empty($vals)) {
            return $negate ? ['1=1', []] : ['1=0', []];
        }
        $placeholders = implode(', ', array_fill(0, count($vals), '?'));
        $not          = $negate ? 'NOT ' : '';
        return ["{$col} {$not}IN ({$placeholders})", array_values($vals)];
    }

    private function buildBetween(string $col, mixed $val): array
    {
        if (!is_array($val) || count($val) !== 2) {
            throw new FilterException("_between requires a two-element array [low, high].");
        }
        return ["{$col} BETWEEN ? AND ?", [$val[0], $val[1]]];
    }

    /**
     * Chrono overlap: finds records whose fuzzy date intersects the range [low, high].
     *
     * Handles the three non-null date types:
     *   - Normal range (from ≤ high AND to ≥ low)
     *   - Ante quem   (from IS NULL AND to ≥ low)
     *   - Post quem   (to IS NULL AND from ≤ high)
     * Undated records (both NULL) never match.
     *
     * Must be applied to 'chrono_from'; pairs it automatically with 'chrono_to'.
     *
     * @param  string $field  Must be 'chrono_from'
     * @param  mixed  $val    Two-element array [low, high] (integer year values)
     * @return array{0: string, 1: array}
     * @throws FilterException on wrong field or invalid value shape
     */
    private function buildChronoOverlap(string $field, mixed $val): array
    {
        if ($field !== 'chrono_from') {
            throw new FilterException(
                "_chrono_overlap must be applied to 'chrono_from', got '{$field}'."
            );
        }
        if (!is_array($val) || count($val) !== 2) {
            throw new FilterException(
                "_chrono_overlap requires a two-element array [low, high]."
            );
        }
        [$low, $high] = [(int) $val[0], (int) $val[1]];

        $tb  = $this->tb;
        $sql = "("
             . "({$tb}.chrono_from <= ? AND {$tb}.chrono_to >= ?)"        // normal range overlap
             . " OR ({$tb}.chrono_from IS NULL AND {$tb}.chrono_to >= ?)"  // ante quem
             . " OR ({$tb}.chrono_to IS NULL AND {$tb}.chrono_from <= ?)"  // post quem
             . ")";

        return [$sql, [$high, $low, $low, $high]];
    }

    // ── Field validation ───────────────────────────────────────────────────────

    private function validateField(string $name): string
    {
        if (in_array($name, self::LOGICAL_OPS, true)) {
            throw new FilterException("'{$name}' is a logical operator, not a field name.");
        }
        if ($name === 'id') {
            return $name;
        }
        // Allow chrono_* columns when the fuzzy-date plugin is active for this table.
        if (
            in_array($name, self::CHRONO_FIELDS, true) &&
            $this->cfg->get("tables.{$this->tb}.fuzzy_date")
        ) {
            return $name;
        }
        $fields     = $this->cfg->get("tables.{$this->tb}.fields") ?? [];
        $fieldNames = array_column(is_array($fields) ? $fields : [], 'name');
        if (!in_array($name, $fieldNames, true)) {
            throw new FilterException(
                "Field '{$name}' does not exist in table '{$this->tb}'."
            );
        }
        return $name;
    }

    private function validatePluginField(string $tb, string $field): void
    {
        // Structural plugin columns are always permitted
        if (in_array($field, ['id', 'id_link'], true)) {
            return;
        }
        $fields     = $this->cfg->get("tables.{$tb}.fields") ?? [];
        $fieldNames = array_column(is_array($fields) ? $fields : [], 'name');
        if (!in_array($field, $fieldNames, true)) {
            throw new FilterException(
                "Field '{$field}' does not exist in plugin table '{$tb}'."
            );
        }
    }
}
