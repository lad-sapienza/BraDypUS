<?php

/**
 * @copyright 2007-2025 Julian Bogdani
 * @license AGPL-3.0; see LICENSE
 *
 * Builds a SQL SELECT from a structured $request array.
 *
 * Required keys: tb (string)
 * Optional key:  type (string, default 'all')
 *
 * Supported types and their extra keys:
 *
 *   'all'       — no filter
 *   'fast'      — 'string': text searched across preview fields via LIKE
 *   'sqlExpert' — 'querytext': raw SQL WHERE clause (sanitised)
 *                 'join': optional SQL JOIN clause (sanitised)
 *   'filter'    — 'filter': Directus-style nested filter array
 *                   e.g. ['field' => ['_eq' => 'value'], '_and' => [[...], [...]]]
 *                   Parsed via SQL\Filter\JsonFilter.
 */


namespace SQL;

use DB\DBInterface;
use Config\Config;

class QueryFromRequest
{
  private $tb;
  private $join;
  private $fields;
  private $where;
  private $values = [];
  private $order;
  private $limit;
  private $db;
  private $cfg;
  private string $fkJoin = '';
  private array $fkSelectExtra = [];
  private array $fkOrderBy = [];

  /**
   *
   * Initializes class setting table, preview fields and where statement
   * @param array $request	array of request data
   * @param boolean $use_preview	use preview fields or all fields
   * @param boolean $resolve_fk_labels	LEFT JOIN every selected `id_from_tb`
   *   field to its referenced table's `id_field` and expose it as an
   *   aliased "@field" column (same convention as \Record\Read::getTbRecord,
   *   the single-record view) — opt-in, so callers that consume raw rows
   *   as-is (exportRecords, Chart, Geoface, AssemblageAnalysis) are unaffected.
   * @throws \Exception
   */
  public function __construct(
    DBInterface $db,
    Config $cfg,
    array $request,
    bool $use_preview = false,
    bool $resolve_fk_labels = false
  ) {
    if (!$request['tb']) {
      throw new \Exception('Missing required parameter: tb');
    }
    $this->tb = $request['tb'];

    $this->db = $db;

    $this->cfg = $cfg;

    $this->setFields($use_preview, $request['fields'] ?? false);

    $this->setWhere($request);

    if ($resolve_fk_labels) {
      $this->buildFkJoins();
    }
  }

  /**
   * For every selected field configured as a lookup (`id_from_tb`), LEFT
   * JOINs the referenced table and exposes its `id_field` as an aliased
   * "@field" column, and records the alias so setOrder() can sort on the
   * resolved label instead of the raw id.
   */
  private function buildFkJoins(): void
  {
    $fkMap      = $this->cfg->get("tables.{$this->tb}.fields.*.id_from_tb") ?: [];
    $readAccess = \Auth\Access::forCurrentUser($this->db, $this->cfg);

    // System fields that hold a user (`auto`: creator, updated_by) show the user's name.
    $autoUsers = array_flip(array_filter(
      \Config\AutoFields::forTable($this->cfg, $this->tb),
      fn($kind) => in_array($kind, ['creator', 'updated_by'], true),
      ARRAY_FILTER_USE_KEY
    ));

    foreach (array_keys($this->fields) as $fld) {
      if (isset($autoUsers[$fld])) {
        $alias = uniqid('fk');
        $this->fkJoin .= " LEFT JOIN bdus_users AS {$alias} ON {$alias}.id = {$this->tb}.{$fld} ";
        $this->fkSelectExtra[] = "{$alias}.name AS \"@{$fld}\"";
        $this->fkOrderBy[$fld] = "{$alias}.name";
        continue;
      }

      $refTb = $fkMap[$fld] ?? null;
      if (!$refTb || $refTb === $this->tb) {
        continue;
      }

      $refIdField = $this->cfg->get("tables.{$refTb}.id_field");
      if (!$refIdField) {
        continue;
      }

      // The label comes from the referenced table: skip it (the raw id stays)
      // when the principal cannot read that table at all.
      if (!$readAccess->can('read', $refTb)) {
        continue;
      }

      $alias = uniqid('fk');
      $this->fkJoin .= " LEFT JOIN {$refTb} AS {$alias} ON {$alias}.id = {$this->tb}.{$fld} ";
      $this->fkSelectExtra[] = "{$alias}.{$refIdField} AS \"@{$fld}\"";
      $this->fkOrderBy[$fld] = "{$alias}.{$refIdField}";
    }
  }

  /** Where NULLs go in a requested sort: 'first', 'last', or null for the engine's own habit. */
  private ?string $nulls = null;

  public function setNulls(?string $where): QueryFromRequest
  {
    $where       = is_string($where) ? strtolower(trim($where)) : null;
    $this->nulls = in_array($where, ['first', 'last'], true) ? $where : null;
    return $this;
  }

  /**
   * "(col IS NULL) dir, " put before a sort key: portable on every engine (the
   * NULLS FIRST/LAST syntax does not exist in MySQL). Empty when not asked for.
   */
  private function nullsKey(string $col): string
  {
    return match ($this->nulls) {
      'last'  => "({$col} IS NULL) asc, ",
      'first' => "({$col} IS NULL) desc, ",
      default => '',
    };
  }

  public function setOrder($fld = false, $type = false): ?QueryFromRequest
  {
    if (!preg_match('/(LIMIT)/', $this->where)) {
      $type = (is_string($type) && strtolower($type) === 'desc') ? 'desc' : 'asc';

      // Ignore an unknown sort column (e.g. a stale client-side preference
      // carried over from another database) instead of building
      // `ORDER BY tb.<garbage>` and letting the engine raise a 500.
      if (
        $fld
        && !preg_match('/[.(]/', (string) $fld)
        && $fld !== 'id'
        && !isset($this->knownFields()[$fld])
      ) {
        $fld = false;
      }

      if (!$fld) {
        if (preg_match('/ORDER/', $this->where)) {
          return null;
        }
        if ($this->cfg->get("tables.{$this->tb}.order")) {
          $fld = $this->tb . '.' . $this->cfg->get("tables.{$this->tb}.order");
        } else {
          $fld = $this->tb . '.id';
        }
      } else {
        // Sort on the resolved FK label (the same value now shown on screen)
        // rather than the raw id, when this field was joined by buildFkJoins().
        $fld = $this->fkOrderBy[$fld] ?? ($this->tb . '.' . $fld);
      }

      // Tie-break on the primary key (same direction, so DESC is the exact
      // reverse of ASC). Without it, rows sharing the sort value come back in
      // an engine-defined order that can differ between two LIMIT/OFFSET
      // pages — duplicates/gaps in pagination, and an id list that disagrees
      // with the visible page.
      $tieBreak = ($fld && $fld !== $this->tb . '.id') ? ", {$this->tb}.id $type" : '';

      $this->order = $fld ? ' ORDER BY ' . $this->nullsKey($fld) . "$fld $type{$tieBreak} " : '';

      if (preg_match('/ORDER/', $this->where)) {
        $this->where = preg_replace('/order\sby\s([a-z_\.]+)\s?(?:asc|desc)?/i', '', $this->where);
      }
    }
    return $this;
  }

  /**
   * Orders by several columns: [[field, 'asc'|'desc'], ...], most significant first.
   *
   * Unknown fields (and repeated ones) are ignored, as in setOrder(); when none
   * is left the default order applies. A lookup column sorts on its resolved
   * label, as in setOrder(). The primary key breaks ties in the direction of the
   * first key, so pages never overlap.
   */
  public function setOrderBy(array $pairs): ?QueryFromRequest
  {
    if (preg_match('/(LIMIT)/', $this->where)) {
      return $this;
    }

    $parts = [];
    $seen  = [];
    $first = null;
    foreach ($pairs as [$fld, $dir]) {
      if (isset($seen[$fld]) || ($fld !== 'id' && !isset($this->knownFields()[$fld]))) {
        continue;
      }
      $seen[$fld] = true;
      $dir        = (is_string($dir) && strtolower($dir) === 'desc') ? 'desc' : 'asc';
      $first    ??= $dir;
      $col        = $this->fkOrderBy[$fld] ?? ($this->tb . '.' . $fld);
      $parts[]    = $this->nullsKey($col) . $col . ' ' . $dir;
    }

    if (!$parts) {
      return $this->setOrder();
    }
    if (!isset($seen['id'])) {
      $parts[] = "{$this->tb}.id {$first}";
    }
    $this->order = ' ORDER BY ' . implode(', ', $parts) . ' ';

    if (preg_match('/ORDER/', $this->where)) {
      $this->where = preg_replace('/order\sby\s([a-z_\.]+)\s?(?:asc|desc)?/i', '', $this->where);
    }
    return $this;
  }

  public function setLimit($offset = false, $limit = false): QueryFromRequest
  {
    if (!$limit) {
      $this->limit = false;
      return $this;
    }
    if (!preg_match('/LIMIT/', $this->where)) {
      $this->limit = " LIMIT $limit " . ($offset ? " OFFSET $offset " : '');
    }

    return $this;
  }

  /**
   * Returns the resolved WHERE predicate and its bound values as a pair.
   *
   * Use this instead of calling getWhere() + getValues() separately when you
   * only need the filter predicate — e.g. chart aggregations or geo JOINs
   * that build their own SELECT statement.  QueryFromRequest always produces
   * a non-empty WHERE string (defaults to '1=1' for type=all).
   *
   * @return array{0: string, 1: array}  [$whereSql, $boundValues]
   */
  public function getWhereClause(): array
  {
    return [$this->where, $this->values];
  }

  public function getValues(): array
  {
    return $this->values;
  }

  private function getOrder()
  {
    $this->order ?:  $this->setOrder();
    return $this->order;
  }

  private function getLimit()
  {
    $this->limit  ?: $this->setLimit();
    return $this->limit;
  }
  /**
   *
   * Returns ready-to-use query string
   * @throws \Exception
   */
  public function getQuery(bool $with_values = false)
  {
    if (!$this->fields) {
      throw new \Exception('Missing required parameter: fields');
    }

    if (!$this->tb) {
      throw new \Exception('Missing required parameter: tb');
    }

    if (!$this->where) {
      throw new \Exception('Missing required parameter: where');
    }

    $sql = "SELECT " .
      $this->formatFields() .
      ($this->fkSelectExtra ? ', ' . implode(', ', $this->fkSelectExtra) : '') .
      " FROM " . $this->tb . " " .
      $this->join . $this->fkJoin .
      " WHERE " . $this->where .
      $this->getOrder() .
      $this->getLimit();

    if ($with_values) {
      return [
        $sql,
        $this->getValues()
      ];
    } else {
      return $sql;
    }
  }


  /**
   *
   * Returns no of total rows for the query string
   */
  public function getTotal(): int
  {
    list($query, $values) = $this->getQuery(true);
    $q = 'SELECT count(*) as tot FROM (' . $query . ') as ' . uniqid('a');
    $res = $this->db->query($q, $values);
    return (int)$res[0]['tot'];
  }


  /**
   * Returns array of results for query.
   */
  public function getResults(): array
  {
    return $this->db->query($this->getQuery(), $this->getValues(), 'read') ?: [];
  }

  /**
   * Same rows as getResults(), yielded one at a time (large exports).
   *
   * @return \Generator<int, array>
   */
  public function iterateResults(): \Generator
  {
    return $this->db->queryIterate($this->getQuery(), $this->getValues());
  }

  /**
   *
   * Returns array of requested (preview) fields
   */
  public function getFields()
  {
    return $this->fields;
  }


  /**
   *
   * Formats WHERE statement depending on $request parameters
   * 		type: query type [all |]
   * @param array $request
   * @throws Exception
   */
  private function setWhere($request)
  {
    switch ($request['type']) {
      case 'all':
        $this->where = ' 1=1 ';
        break;

      case 'sqlExpert':
        // Raw SQL fragments cannot be made safe by keyword stripping (#76):
        // the mode is for administrators only. Every entry point (list, export,
        // charts, geoface, RS) builds its WHERE here, so this is the one gate.
        if (!\Auth\Authorization::can('admin')) {
          throw new \Exception('not_enough_privilege: the SQL expert search is restricted to administrators');
        }
        $this->join = $this->makeSafeStatement(urldecode($request['join']));
        $safe = trim($this->makeSafeStatement(urldecode($request['querytext'])));
        // An empty querytext would produce WHERE () — a syntax error; fall back to all records
        $this->where = $safe !== '' ? '(' . $safe . ')' : '1=1';
        break;

      case 'fast':
        $this->where = '(' . $this->fast($request['string']) . ')';
        break;

      case 'filter':
        // Directus-style JSON filter: [ "field" => ["_op" => value], "_and" => [...] ]
        // Received either from a JSON POST body or from URL bracket notation
        //   ?filter[status][_eq]=active&filter[name][_icontains]=pompeii
        // which PHP natively parses into the same nested array structure.
        $filterArr = $request['filter'] ?? [];
        if (empty($filterArr)) {
          $this->where = '1=1';
          break;
        }
        $jsonFilter = new \SQL\Filter\JsonFilter($this->cfg, $this->tb, $this->db->getEngine());
        [$filterSql, $filterVals] = $jsonFilter->toSql($filterArr);
        $this->where  = $filterSql  ?: '1=1';
        $this->values = $filterVals ?: [];
        break;

      default:
        throw new \Exception('Missing required parameter: type');
        break;
    }

    $this->restrictToReadableRows();
    return;
  }

  /**
   * ANDs the current principal's row-level read condition (group rules, see
   * \Auth\Access) into the WHERE clause. Every list, search, export, chart,
   * GeoFace and assemblage query builds its predicate here, so this is the one
   * place where row visibility is enforced. Admins and users whose tier reads
   * everything get '1=1', and the clause is left untouched.
   */
  private function restrictToReadableRows(): void
  {
    [$cond, $condValues] = \Auth\Access::forCurrentUser($this->db, $this->cfg)
      ->rowCondition('read', $this->tb);

    if ($cond === '1=1') {
      return;
    }

    $this->where  = '(' . $this->where . ') AND (' . $cond . ')';
    $this->values = array_merge($this->values, $condValues);
  }

  /**
   *
   * Formats query from expert user input
   * @param string $string
   * @param boolean $limit2preview
   */
  private function fast($string, $limit2preview = false)
  {
    $fields_to_search_in = $limit2preview ? $this->getPreviewFields($this->tb) : $this->cfg->get("tables.{$this->tb}.fields.*.label");
    $db_types = $this->cfg->get("tables.{$this->tb}.fields.*.db_type") ?: [];

    $needle = '%' . urldecode($string) . '%';
    $like   = \SQL\Like::operator($this->db->getEngine());
    $array_query_core = [];
    foreach ($fields_to_search_in as $field => $label) {
      // The chrono_* columns of the fuzzy-date plugin are INTEGER whatever the config says
      // (older apps stored their field definitions without a db_type): LIKE on them fails on PostgreSQL.
      $dbType = $db_types[$field] ?? (\Config\FuzzyDate::COLUMNS[$field] ?? 'TEXT');
      if (!$this->isTextualDbType($dbType)) {
        continue;
      }
      // On PostgreSQL the real column type can differ from the configured db_type (a `date` column
      // declared TEXT): there is no `date ILIKE text`, so the column is compared as text.
      $col = $this->tb . '.' . $field;
      if ($this->db->getEngine() === 'pgsql') {
        $col = "CAST({$col} AS TEXT)";
      }
      $engine = $this->db->getEngine();
      $array_query_core[] = \SQL\Fold::col($engine, $col) . ' ' . $like . ' ' . \SQL\Fold::val($engine);
      $this->values[] = $needle;
    }
    // join partial statements; no textual field at all → match nothing
    return $array_query_core ? implode(' OR ', $array_query_core) : '1=0';
  }

  /**
   * Whether a column's db_type is safe to include in a LIKE search.
   * Non-textual types (INTEGER, FLOAT, TIMESTAMP, …) fail on Postgres because
   * `~~` (LIKE) has no implicit cast from those types, unlike SQLite/MySQL.
   */
  private function isTextualDbType(string $dbType): bool
  {
    $nonText = '/^(INTEGER|INT|BIGINT|SMALLINT|TINYINT|FLOAT|DOUBLE|DECIMAL|NUMERIC|REAL|BOOLEAN|BOOL|SERIAL|TIMESTAMP|DATE|DATETIME|TIME|GEOMETRY)\b/i';
    return !preg_match($nonText, trim($dbType));
  }

  /**
   *
   * Sets requested (preview) fields
   * @param boolean $use_preview	if false all fields will be returned
   * @param array|false custom list of fields
   * @throws \Exception
   */
  public function setFields($use_preview = false, $fields = false)
  {
    if (is_array($fields)) {
      $this->fields = $this->keepKnownFields($fields);
      return $this;
    }

    if ($use_preview) {
      $preview_array = $this->getPreviewFields($this->tb);

      if (!in_array('id', $preview_array)) {
        $preview_array = array_merge(array('id'), $preview_array);
      }

      foreach ($preview_array as $fld) {
        $col_names[$fld] = $this->cfg->get("tables.{$this->tb}.fields.$fld.label");
      }
    } else {
      $col_names = $this->cfg->get("tables.{$this->tb}.fields.*.label");
    }

    $this->fields = $this->keepKnownFields($col_names);
    return $this;
  }

  /**
   * Column names that really exist for $this->tb, as a name => name map.
   */
  private function knownFields(): array
  {
    return $this->cfg->get("tables.{$this->tb}.fields.*.name") ?: [];
  }

  /**
   * Drop map entries whose key is not a real column of $this->tb, so a stale
   * or hand-crafted request (e.g. a localStorage column preference left over
   * from a different database, where `siti` had a `nome` column) can never
   * reach the SQL string as `SELECT tb.<garbage>`.
   *
   * `id` is always kept; dotted names ("t.col") and expressions ("count(*)")
   * pass through untouched for the callers that build those on purpose. If
   * nothing survives, fall back to `id` alone rather than an empty SELECT.
   *
   * @param array $map  field name => label
   */
  private function keepKnownFields(array $map): array
  {
    $known = $this->knownFields();
    $out = [];
    foreach ($map as $name => $label) {
      if (
        $name === 'id'
        || isset($known[$name])
        || strpos((string) $name, '.') !== false
        || strpos((string) $name, '(') !== false
      ) {
        $out[$name] = $label;
      }
    }
    return $out ?: ['id' => 'id'];
  }

  /**
   *
   * Returns ready-to-use string of fields for the query statement
   * @throws \Exception
   */
  private function formatFields()
  {
    if (!$this->fields) {
      throw new \Exception('Missing required parameter: fields');
    }
    $ret = [];
    foreach (array_keys($this->fields) as $f) {
      if (!preg_match('/\./', $f) && !preg_match('/count\(/', $f)) {
        $ret[] = $this->tb . '.' . $f;
      } else {
        $ret[] = $f;
      }
    }
    return implode(', ', $ret);
  }

  private function getPreviewFields(string $tb)
  {
    return $this->cfg->get("tables.{$tb}.preview");
  }

  /**
   *
   * Cleans sql query statement from dangerouse queries
   * @param string $statement		sql query statement
   */
  public static function makeSafeStatement($statement)
  {
    return preg_replace('/update|delete|truncate|;|insert|insert|update|create|drop|file|index|alter|alter routine|create routine|execute/i', '', $statement);
  }
}
