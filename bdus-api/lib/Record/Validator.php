<?php

/**
 * @copyright 2007-2025 Julian Bogdani
 * @license AGPL-3.0; see LICENSE
 */

namespace Record;

use DB\DBInterface;
use Config\Config;

/**
 * Server-side validation of a record payload (core fields and plugin rows)
 * against the table configuration: shape of the payload, required fields,
 * type checks, ranges, patterns, uniqueness and lookup targets. Never writes.
 *
 * Used by Record\Save before any write; it has no knowledge of the HTTP request.
 */
class Validator
{
  /**
   * Payload fields dropped by the last payloadShapeErrors() call: physical
   * columns that are not in the configuration (`table.field`).
   *
   * @var string[]
   */
  public array $ignored = [];

  public function __construct(
    private readonly DBInterface $db,
    private readonly Config $cfg,
  ) {}

  /**
   * Is $fld a physical column of $tb that the configuration does not know?
   * (Left behind e.g. by deactivating the fuzzy-date plugin, or added by hand.)
   * Such a column is not a field of the table: the record carries it back from a
   * read, but it is never written nor validated.
   */
  private function isOrphanColumn(string $tb, string $fld): bool
  {
    if (!$this->db instanceof \DB\DB) {
      return false;
    }
    try {
      $cols = array_column((new \DB\Inspect($this->db))->tableColumns($tb), 'fld');
    } catch (\Throwable) {
      return false;
    }
    return in_array($fld, $cols, true);
  }

  /**
   * Shape of a saveRecord payload: what the client may name and with which
   * kind of values. Cleans $core and $plgs in place: unknown fields and plugins
   * are reported and removed (so the rest can still be validated; the caller must
   * not write when an error is returned), and a new plugin row never carries its
   * own `id_link`: the server links it to the record being saved.
   *
   * @param  mixed $core
   * @param  mixed $plgs
   * @return array|null  an error envelope, or null when the shape is fine
   */
  public function payloadShapeErrors(string $tb, ?int $id, mixed &$core, mixed &$plgs): ?array
  {
    if (!is_array($core) || !is_array($plgs)) {
      return ['status' => 'error', 'code' => 'invalid_payload'];
    }
    if (!$id && $core === []) {
      return ['status' => 'error', 'code' => 'parameter_missing', 'detail' => 'core'];
    }

    $this->ignored = [];
    $errors = [];
    $names  = fn(string $t): array => array_column($this->cfg->get("tables.{$t}.fields") ?: [], 'name');

    // `id` and `creator` are system fields the server sets itself (a client value is dropped).
    $coreNames = array_merge($names($tb), ['id', 'creator']);
    foreach ($core as $fld => $val) {
      if (is_string($fld) && !in_array($fld, $coreNames, true) && $this->isOrphanColumn($tb, $fld)) {
        unset($core[$fld]);
        $this->ignored[] = "{$tb}.{$fld}";
      } elseif (!is_string($fld) || !in_array($fld, $coreNames, true)) {
        unset($core[$fld]);
        $errors[] = ['field' => (string) $fld, 'label' => (string) $fld, 'rule' => 'unknown_field'];
      } elseif (is_array($val) || is_object($val)) {
        $errors[] = ['field' => $fld, 'label' => $fld, 'rule' => 'invalid_type'];
      }
    }

    $plugins = $this->cfg->get("tables.{$tb}.plugin") ?: [];
    foreach ($plgs as $plgTb => $rows) {
      if (!is_string($plgTb) || !in_array($plgTb, $plugins, true) || !is_array($rows)) {
        unset($plgs[$plgTb]);
        $errors[] = ['field' => (string) $plgTb, 'label' => (string) $plgTb, 'rule' => 'unknown_plugin'];
        continue;
      }
      $plgNames = $names($plgTb);
      foreach ($rows as $i => $row) {
        if (!is_array($row) || !is_array($row['fields'] ?? [])) {
          $errors[] = ['field' => $plgTb, 'label' => $plgTb, 'rule' => 'invalid_type'];
          continue;
        }
        if (empty($row['id'])) {
          unset($plgs[$plgTb][$i]['fields']['id_link']);
        }
        foreach ($plgs[$plgTb][$i]['fields'] ?? [] as $fld => $val) {
          if (is_string($fld) && !in_array($fld, $plgNames, true) && $this->isOrphanColumn($plgTb, $fld)) {
            unset($plgs[$plgTb][$i]['fields'][$fld]);
            $this->ignored[] = "{$plgTb}.{$fld}";
          } elseif (!is_string($fld) || !in_array($fld, $plgNames, true)) {
            unset($plgs[$plgTb][$i]['fields'][$fld]);
            $errors[] = ['field' => $plgTb . '.' . $fld, 'label' => $plgTb . '.' . $fld, 'rule' => 'unknown_field'];
          } elseif (is_array($val) || is_object($val)) {
            $errors[] = ['field' => $plgTb . '.' . $fld, 'label' => $fld, 'rule' => 'invalid_type'];
          }
        }
      }
    }

    return $errors ? ['status' => 'error', 'code' => 'validation_failed', 'errors' => $errors] : null;
  }

  /**
   * Validates core and plugin fields before saving.
   * Returns an array of error objects, empty if everything is valid.
   *
   * @param  string   $tb    Main table id
   * @param  int|null $id    Record id (null = INSERT); used for no_dupl to exclude self
   * @param  array    $core  Core field values { fieldName: value }
   * @param  array    $plgs  Plugin rows { plgTb: [ {_delete, fields: {fn: v}} ] }
   * @return array    [ { field, label, rule, ...extra }, ... ]
   */
  public function validatePayload(string $tb, ?int $id, array $core, array $plgs): array
  {
    $errors = [];

    // Build field-config map for core table
    $fieldMap = [];
    foreach ($this->cfg->get("tables.{$tb}.fields") ?: [] as $fld) {
      $fieldMap[$fld['name']] = $fld;
    }

    foreach ($core as $fldName => $value) {
      if (!isset($fieldMap[$fldName])) {
        continue;
      }
      $errors = array_merge(
        $errors,
        $this->validateFieldValue($fldName, $value, $fieldMap[$fldName], $tb, $id),
        $this->listErrors($fldName, $value, $fieldMap[$fldName], $tb, $id)
      );
    }

    // A new record must carry every required field: one that is left out of the
    // payload is as empty as one sent empty. (On update a field left out stays as it is.)
    if (!$id) {
      $errors = array_merge($errors, $this->missingRequired($fieldMap, $core, $tb));
    }

    // Plugin fields
    foreach ($plgs as $plgTb => $rows) {
      $plgMap = [];
      foreach ($this->cfg->get("tables.{$plgTb}.fields") ?: [] as $fld) {
        $plgMap[$fld['name']] = $fld;
      }
      foreach ($rows as $row) {
        if (!empty($row['_delete'])) {
          continue;
        }
        foreach ($row['fields'] ?? [] as $fldName => $value) {
          if (!isset($plgMap[$fldName])) {
            continue;
          }
          $errors = array_merge(
            $errors,
            $this->validateFieldValue($fldName, $value, $plgMap[$fldName], $plgTb, null, empty($row['id'])),
            $this->listErrors($fldName, $value, $plgMap[$fldName], $plgTb, empty($row['id']) ? null : (int) $row['id'])
          );
        }
        // A new plugin row is held to the same rule (never `id_link`: the server sets it).
        if (empty($row['id'])) {
          $errors = array_merge($errors, $this->missingRequired($plgMap, $row['fields'] ?? [], $plgTb, true));
        }
      }
    }

    return $errors;
  }

  /**
   * Required (`required` / `not_empty`) fields that a payload leaves out altogether.
   * System columns the server fills in itself are never asked of the client.
   *
   * @param  array<string,array> $fieldMap  field name => field config
   * @param  array               $values    the payload's field => value
   * A column the database cannot leave empty (NOT NULL, no default) counts as required too,
   * whatever the configuration says: the save would fail on it.
   *
   * @return array  error objects, like validateFieldValue()
   */
  private function missingRequired(array $fieldMap, array $values, string $tb, bool $isPlugin = false): array
  {
    $errors = [];
    $prefix = $isPlugin ? $tb : '';
    $auto   = \Config\AutoFields::names($this->cfg, $tb);
    foreach ($fieldMap as $name => $cfg) {
      if (in_array($name, ['id', 'creator', 'id_link'], true) || array_key_exists($name, $values)) {
        continue;
      }
      $check = $cfg['check'] ?? [];
      $check = is_string($check) ? array_filter(array_map('trim', explode(' ', $check))) : (array) $check;
      $byDb  = !in_array($name, $auto, true) && !in_array($name, ['uuid', 'ext'], true)
        && $this->columnIsRequired($tb, $name, true, null, null);
      if ($byDb || in_array('required', $check, true) || in_array('not_empty', $check, true)) {
        $errors[] = ['field' => ($prefix !== '' ? $prefix . '.' : '') . $name, 'label' => $cfg['label'] ?? $name, 'rule' => 'required'];
      }
    }
    return $errors;
  }

  /**
   * Does record $value exist in the table a lookup field (`id_from_tb`) points to?
   */
  private function lookupExists(string $target, mixed $value): bool
  {
    if (!in_array($target, $this->cfg->get('tables.*.name') ?: [], true) || !is_scalar($value)) {
      return false;
    }
    if (!preg_match('/^\d+$/', (string) $value)) {
      return false;
    }
    return !empty($this->db->query("SELECT 1 FROM {$target} WHERE id = ? LIMIT 1", [(int) $value], 'read'));
  }

  /**
   * A `select` or `multi_select` fed by a vocabulary or a static list takes only the values of
   * the list (`combo_select` is free text with suggestions). A list with no entries refuses
   * nothing. What record $id already holds stays accepted, so old data does not block a save.
   *
   * @return array  error objects, like validateFieldValue()
   */
  private function listErrors(string $fld, mixed $value, array $cfg, string $tb, ?int $id): array
  {
    $type = $cfg['type'] ?? 'text';
    if (($type !== 'select' && $type !== 'multi_select') || !is_scalar($value) || $value === '' || $value === false) {
      return [];
    }
    $allowed = $this->listValues($cfg);
    if (!$allowed || in_array((string) $value, $allowed, true)) {
      return [];
    }

    $stored = null;
    if ($id) {
      $cur    = $this->db->query("SELECT {$fld} AS v FROM {$tb} WHERE id = ?", [$id], 'read');
      $stored = isset($cur[0]['v']) ? (string) $cur[0]['v'] : null;
    }
    if ((string) $value === $stored) {
      return [];
    }

    // multi_select stores its values joined by `;`
    if ($type === 'multi_select') {
      $held = $stored === null ? [] : array_map('trim', explode(';', $stored));
      $new  = array_diff(
        array_filter(array_map('trim', explode(';', (string) $value)), fn($v) => $v !== ''),
        array_map('trim', $allowed),
        $held
      );
      if (!$new) {
        return [];
      }
    }

    return [['field' => $fld, 'label' => $cfg['label'] ?? $fld, 'rule' => 'not_in_list']];
  }

  /** @return string[] the values of the field's vocabulary or static list; empty when it has neither */
  private function listValues(array $cfg): array
  {
    $source = \Config\FieldSources::effective($cfg);
    if ($source === 'vocabulary_set') {
      $rows = $this->db->query('SELECT def FROM bdus_vocabularies WHERE voc = ?', [$cfg['vocabulary_set']], 'read') ?: [];
      return array_map(fn($r) => (string) $r['def'], $rows);
    }
    if ($source === null && !empty($cfg['dic'])) {
      return array_map('strval', array_values((array) $cfg['dic']));
    }
    return [];
  }

  /** Is $value what the record $id already holds in $fld? (Always false for a new record.) */
  private function isUnchanged(string $tb, string $fld, ?int $id, mixed $value): bool
  {
    if (!$id) {
      return false;
    }
    $cur = $this->db->query("SELECT {$fld} AS v FROM {$tb} WHERE id = ?", [$id], 'read');
    return isset($cur[0]) && (string) $cur[0]['v'] === (string) $value;
  }

  /** Why $value is not a user a `user` field accepts: a rule name, or null when it is fine. */
  private function userError(array $cfg, mixed $value): ?string
  {
    if (!is_scalar($value) || !preg_match('/^\d+$/', (string) $value)) {
      return 'user_not_found';
    }
    $id = (int) $value;
    if (empty($this->db->query('SELECT 1 FROM bdus_users WHERE id = ?', [$id], 'read'))) {
      return 'user_not_found';
    }
    if (($group = \Config\UserFields::group($cfg)) !== null
        && empty($this->db->query('SELECT 1 FROM bdus_user_groups WHERE user_id = ? AND group_id = ?', [$id, $group], 'read'))) {
      return 'user_not_in_group';
    }
    return null;
  }

  /** @var array<string,array<string,int>> table => column => max characters */
  private array $columnLengths = [];

  /**
   * Maximum length (characters) of a bounded text column (VARCHAR(n) / CHAR(n)), or null.
   * Only MySQL/MariaDB and PostgreSQL enforce it; SQLite never does, so it is not asked.
   */
  private function columnMaxLength(string $tb, string $fld): ?int
  {
    if (!isset($this->columnLengths[$tb])) {
      $this->columnLengths[$tb] = [];
      $engine = $this->db->getEngine();
      if (in_array($engine, ['mysql', 'pgsql'], true)) {
        $schema = $engine === 'mysql' ? 'DATABASE()' : 'current_schema()';
        try {
          $rows = $this->db->query(
            "SELECT column_name AS c, character_maximum_length AS l FROM information_schema.columns "
              . "WHERE table_schema = {$schema} AND table_name = ? AND character_maximum_length IS NOT NULL",
            [$tb],
            'read'
          ) ?: [];
          foreach ($rows as $r) {
            // MySQL TEXT/LONGTEXT report a byte length: only real character limits are useful.
            if ((int) $r['l'] > 0 && (int) $r['l'] < 65535) {
              $this->columnLengths[$tb][(string) $r['c']] = (int) $r['l'];
            }
          }
        } catch (\Throwable) {
          // introspection is a courtesy: the database itself stays the last guard
        }
      }
    }
    return $this->columnLengths[$tb][$fld] ?? null;
  }

  /**
   * True when the physical column cannot store an empty value: it is NOT NULL and, for a record
   * being created, has no default either (an omitted or defaulted column is filled by the database,
   * see ColumnInfo::withoutNullsDefaulted()). On update a default does not help: NULL is explicit.
   */
  private function columnIsRequired(string $tb, string $fld, bool $creating, mixed $value, ?string $cfgType): bool
  {
    $col = \Record\ColumnInfo::of($this->db, $tb)[$fld] ?? null;
    if ($col === null || !$col['notnull']) {
      return false;
    }
    // An empty string is a value a text column holds; it is NULL where the column is numeric,
    // boolean or a date (Record\ColumnValue), declared so or really so.
    if ($value !== null
        && !\Record\ColumnValue::emptyIsNull($cfgType)
        && !\Record\ColumnValue::emptyIsNull($col['type'])) {
      return false;
    }
    return !($creating && $col['has_default']);
  }

  /**
   * Validates a single field value against its config rules.
   * Returns an array of error objects (empty = valid).
   */
  public function validateFieldValue(
    string $fldName,
    mixed  $value,
    array  $cfg,
    string $tb,
    ?int   $excludeId,
    ?bool  $creating = null
  ): array {
    $creating ??= $excludeId === null;
    $errors = [];
    $label  = $cfg['label'] ?? $fldName;
    $type   = $cfg['type']  ?? 'text';

    // Normalize check tokens
    $check = $cfg['check'] ?? [];
    if (is_string($check)) {
      $check = array_values(array_filter(array_map('trim', explode(' ', $check))));
    } else {
      $check = array_values((array)$check);
    }

    $isEmpty = ($value === null || $value === '' || $value === false);

    // required / not_empty
    if ((in_array('required', $check, true) || in_array('not_empty', $check, true)) && $isEmpty) {
      $errors[] = ['field' => $fldName, 'label' => $label, 'rule' => 'required'];
    }

    // An empty value is stored as NULL in a numeric/boolean/date column (Record\ColumnValue):
    // where the column cannot hold NULL, say so as a required field, not as a database error.
    if (($value === null || (is_string($value) && trim($value) === '')) && !in_array($fldName, ['id', 'creator', 'id_link'], true)
        && !(in_array('required', $check, true) || in_array('not_empty', $check, true))
        && $this->columnIsRequired($tb, $fldName, $creating, $value, $cfg['db_type'] ?? null)) {
      $errors[] = ['field' => $fldName, 'label' => $label, 'rule' => 'required'];
    }

    // No further checks on empty values
    if ($isEmpty) {
      return $errors;
    }

    // lookup (`id_from_tb`): the id must exist in the target table, unless another source
    // (values from a column) is in force: it stores text, see Config\FieldSources. On update only
    // when the value changes, so an old record with a dangling reference stays savable.
    if (\Config\FieldSources::effective($cfg) === 'id_from_tb' && !$this->lookupExists((string) $cfg['id_from_tb'], $value)) {
      if (!$this->isUnchanged($tb, $fldName, $excludeId, $value)) {
        $errors[] = ['field' => $fldName, 'label' => $label, 'rule' => 'fk_not_found'];
      }
    }

    // user: the id of an existing user, of the field's group when it has one. Like a lookup, only
    // when the value changes on update: a user who left the group stays on the old records.
    if ($type === \Config\UserFields::TYPE) {
      $error = $this->userError($cfg, $value);
      if ($error !== null && !$this->isUnchanged($tb, $fldName, $excludeId, $value)) {
        $errors[] = ['field' => $fldName, 'label' => $label, 'rule' => $error];
      }
    }

    // int — must be a whole number
    if (in_array('int', $check, true) && !preg_match('/^-?\d+$/', (string)$value)) {
      $errors[] = ['field' => $fldName, 'label' => $label, 'rule' => 'int'];
    }

    // real — whole or decimal number, dot as separator (no comma, no exponent)
    if (in_array('real', $check, true) && !preg_match('/^-?\d+(\.\d+)?$/', (string)$value)) {
      $errors[] = ['field' => $fldName, 'label' => $label, 'rule' => 'real'];
    }

    // email
    if (in_array('email', $check, true) && !filter_var($value, FILTER_VALIDATE_EMAIL)) {
      $errors[] = ['field' => $fldName, 'label' => $label, 'rule' => 'email'];
    }

    // min / max — numeric or date (ISO string comparison for dates)
    $min = $cfg['min'] ?? null;
    $max = $cfg['max'] ?? null;

    if ($min !== null) {
      $tooSmall = ($type === 'date')
        ? ((string)$value < (string)$min)
        : (is_numeric($value) && (float)$value < (float)$min);
      if ($tooSmall) {
        $errors[] = ['field' => $fldName, 'label' => $label, 'rule' => 'min', 'min' => $min];
      }
    }
    if ($max !== null) {
      $tooBig = ($type === 'date')
        ? ((string)$value > (string)$max)
        : (is_numeric($value) && (float)$value > (float)$max);
      if ($tooBig) {
        $errors[] = ['field' => $fldName, 'label' => $label, 'rule' => 'max', 'max' => $max];
      }
    }

    // max_length
    // Without a configured limit, the physical column's own length (VARCHAR(n)) applies.
    $maxLen = $cfg['max_length'] ?? $this->columnMaxLength($tb, $fldName);
    if ($maxLen && mb_strlen((string)$value) > (int)$maxLen) {
      $errors[] = ['field' => $fldName, 'label' => $label, 'rule' => 'max_length', 'max_length' => $maxLen];
    }

    // pattern / regex — use the 'pattern' config key
    $pattern = $cfg['pattern'] ?? null;
    if ($pattern) {
      $delimited = '/' . str_replace('/', '\/', $pattern) . '/u';
      if (@preg_match($delimited, (string)$value) === 0) {
        $errors[] = ['field' => $fldName, 'label' => $label, 'rule' => 'pattern'];
      }
    }

    // no_dupl — uniqueness check in DB (excludes current record on UPDATE)
    if (in_array('no_dupl', $check, true)) {
      $sql    = "SELECT COUNT(*) as c FROM {$tb} WHERE {$fldName} = ?";
      $params = [$value];
      if ($excludeId) {
        $sql    .= ' AND id != ?';
        $params[] = $excludeId;
      }
      $count = (int)($this->db->query($sql, $params)[0]['c'] ?? 0);
      if ($count > 0) {
        $errors[] = ['field' => $fldName, 'label' => $label, 'rule' => 'no_dupl'];
      }
    }

    // valid_wkt — basic prefix check (no geometry library needed)
    if (in_array('valid_wkt', $check, true)) {
      $wktPrefixes = ['POINT', 'LINESTRING', 'POLYGON', 'MULTIPOINT',
                      'MULTILINESTRING', 'MULTIPOLYGON', 'GEOMETRYCOLLECTION'];
      $upper = strtoupper(trim((string)$value));
      $valid = false;
      foreach ($wktPrefixes as $prefix) {
        if (str_starts_with($upper, $prefix)) {
          $valid = true;
          break;
        }
      }
      if (!$valid) {
        $errors[] = ['field' => $fldName, 'label' => $label, 'rule' => 'valid_wkt'];
      }
    }

    return $errors;
  }
}
