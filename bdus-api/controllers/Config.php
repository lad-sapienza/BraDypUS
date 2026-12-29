<?php

namespace Bdus\Controllers;

/**
 * @copyright 2007-2022 Julian Bogdani
 * @license AGPL-3.0; see LICENSE
 */

use DB\Engines\AvailableEngines;
use DB\Validate\Validate;
use DB\System\Manage;
use \DB\Alter;

class Config extends \Bdus\Controller
{
  /** Defensive cap on chrono_density_path length — guards against pathological config. */
  private const MAX_CHRONO_DENSITY_DEPTH = 8;

  private function check_required(array $data, array $indices): array
  {
    $missing = [];
    foreach ($indices as $index) {
      if (!$data[$index]) {
        $missing[$index] = true;
      }
    }
    return $missing;
  }

  /**
   * Guards the method against non-super_admin callers.
   * Returns false and emits a JSON error if access is denied.
   */
  /**
   * The files table is the only system table whose configuration is open (its custom fields,
   * labels and options are edited like any table's); its structure is not: the table itself and
   * its system fields cannot be removed, renamed or retyped.
   */
  private function isFilesTable(?string $tb): bool
  {
    return $tb === \File\ConfigSeed::TABLE;
  }

  private function requireSuperAdmin(): bool
  {
    if (!\Auth\Authorization::can('super_admin')) {
      $this->returnJson(['status' => 'error', 'code' => 'not_enough_privilege']);
      return false;
    }
    return true;
  }

  public function save_tb_data()
  {
    if (!$this->requireSuperAdmin()) return;
    $post = $this->post;

    try {

      $post = $this->filterPost($post);

      // make indexed array for links and geoface
      if ($post['link']) {

        $post['link'] = array_values($post['link']);

        $tmp = array_values($post['link']);

        foreach ($tmp as &$link) {
          $link['fld'] = array_values($link['fld']);
        }

        $post['link'] = false;
        $post['link'] = $tmp;
      }

      if ($post['is_plugin'] == 1) {
        $missing = $this->check_required($post, ['name', 'label']);
        if (!empty($missing)) {
          throw new \Exception("Required field(s):  " . implode(', ', $missing) . " are missing");
        }
      } else if (!$post['is_plugin'] || $post['is_plugin'] == 0) {

        $missing = $this->check_required($post, ['name', 'label', 'order', 'id_field', 'preview']);
        if (!empty($missing)) {
          throw new \Exception("Required field(s):  " . implode(', ', $missing) . " are missing");
        }
      }

      if (array_key_exists('chrono_density_path', $post)) {
        $error = $this->validateChronoDensityPath($post['name'], (array) $post['chrono_density_path']);
        if ($error !== null) {
          $this->returnJson(['status' => 'error', 'code' => 'invalid_chrono_density_path', 'detail' => $error]);
          return;
        }
      }

      // `is_view` / `view_writable` are set by the activation of a database view
      // and are not editable here: carry the stored values over, whatever the
      // form posted (the table form does not know about them and would drop them).
      unset($post['is_view'], $post['view_writable']);
      if ($this->cfg->get("tables.{$post['name']}.is_view")) {
        $post['is_view']       = true;
        $post['view_writable'] = $this->cfg->get("tables.{$post['name']}.view_writable") ?: 'none';
      }

      // Plugin flags (fuzzy_date, osteology, pleiades) are switched on/off by
      // their own endpoints, and the table form does not post them: setTable()
      // replaces the whole entry, so without this a plain "Save" right after
      // activating a plugin would silently switch it off again.
      foreach (['fuzzy_date', 'osteology', 'pleiades'] as $flag) {
        unset($post[$flag]);
        if ($this->cfg->get("tables.{$post['name']}.{$flag}")) {
          $post[$flag] = true;
        }
      }

      // Same for the LAP plugin, whose entry is its settings (see Lap\Plugin).
      unset($post['lap']);
      if ($lap = $this->cfg->get("tables.{$post['name']}.lap")) {
        $post['lap'] = $lap;
      }

      // `hidden` keeps a table or view out of the interface's lists; it is served as usual.
      // Carried over when not posted, stored only when on. Never for system tables.
      // Read from the raw body: filterPost() drops 0/false, i.e. "show it again".
      $hidden = array_key_exists('hidden', $this->post)
        ? !empty($this->post['hidden'])
        : (bool) $this->cfg->get("tables.{$post['name']}.hidden");
      unset($post['hidden']);
      if ($hidden && !str_starts_with((string) $post['name'], 'bdus_')) {
        $post['hidden'] = true;
      }

      $this->cfg->setTable($post);

      // Keep bdus_cfg_relations in sync with plugin_of: this is the generic
      // table-edit endpoint, also used (e.g. by the demo seed) to attach a
      // plugin table to its parent *after* creation — Config\LoadFromDB
      // derives tables.{parent}.plugin[] from this relation, not from
      // plugin_of directly, so without this the table would silently never
      // appear as a plugin anywhere.
      if (($post['is_plugin'] ?? null) == 1) {
        $this->syncPluginRelation($post['name'], trim($post['plugin_of'] ?? ''));
      }

      $this->returnJson(['status' => 'success', 'code' => 'ok_cfg_data_updated']);
    } catch (\Throwable $e) {
      $this->log->error($e);
      $this->returnJson(['status' => 'error', 'code' => 'error_cfg_data_updated']);
    }
  }

  /**
   * Ensures bdus_cfg_relations has exactly one from_tb=$pluginTb/from_col='id_link'
   * row matching $parentTb (or none, when $parentTb is empty) — the relation
   * Config\LoadFromDB actually reads to derive tables.{parent}.plugin[].
   * No-op if already in sync. The live FK constraint is only (re)applied on
   * MySQL/PostgreSQL — same caution as M035_PluginRelationsFromPluginOf:
   * adding/changing a FK on an existing SQLite table requires a full table
   * recreation, too risky to trigger from a generic settings save.
   */
  private function syncPluginRelation(string $pluginTb, string $parentTb): void
  {
    $existing = $this->db->query(
      "SELECT to_tb FROM bdus_cfg_relations WHERE from_tb = ? AND from_col = 'id_link'",
      [$pluginTb],
      'read'
    );
    $currentParent = $existing[0]['to_tb'] ?? null;

    if ($currentParent === $parentTb || ($currentParent === null && $parentTb === '')) {
      return; // already in sync
    }

    if ($currentParent !== null) {
      $this->db->query(
        "DELETE FROM bdus_cfg_relations WHERE from_tb = ? AND from_col = 'id_link'",
        [$pluginTb],
        'boolean'
      );
    }

    if ($parentTb === '' || !$this->cfg->get("tables.$parentTb")) {
      return; // detaching, or parent not found — nothing further to link
    }

    $this->db->query(
      'INSERT INTO bdus_cfg_relations (from_tb, from_col, to_tb, to_col, on_delete, on_update)
       VALUES (?, ?, ?, ?, ?, ?)',
      [$pluginTb, 'id_link', $parentTb, 'id', 'RESTRICT', 'CASCADE'],
      'boolean'
    );

    if ($this->db->getEngine() !== 'sqlite') {
      $alter = new Alter($this->db);
      try {
        $alter->addForeignKey($pluginTb, 'id_link', $parentTb, 'id', 'RESTRICT', 'CASCADE');
        $this->saveAutoIndex($pluginTb, 'id_link', $alter);
      } catch (\Throwable $e) {
        // Best-effort — the config-level relation row above is what
        // LoadFromDB needs; the live constraint can be reapplied later
        // (e.g. via applyAllConstraints()) once any data issue is fixed.
      }
    }
  }

  /**
   * Validates a chrono_density_path chain (see Chrono::relatedViaPath()):
   * every hop must be a direct FK child of the previous table (the root table
   * for the first hop, per bdus_cfg_relations), no table may repeat (root
   * included), the chain may not exceed MAX_CHRONO_DENSITY_DEPTH, and the
   * last table in the chain must have fuzzy_date active.
   *
   * @param string $rootTb Table the path is being configured on
   * @param array  $path   Ordered list of table names
   * @return string|null   Error detail, or null when the path is valid (an
   *                        empty path is always valid — it means "automatic").
   */
  private function validateChronoDensityPath(string $rootTb, array $path): ?string
  {
    $path = array_values(array_filter($path, static fn($h) => is_string($h) && $h !== ''));

    if (empty($path)) {
      return null;
    }

    if (count($path) > self::MAX_CHRONO_DENSITY_DEPTH) {
      return "path exceeds the maximum depth of " . self::MAX_CHRONO_DENSITY_DEPTH . ' hops';
    }

    $seen     = [$rootTb => true];
    $parentTb = $rootTb;

    foreach ($path as $hopTb) {
      if (!preg_match('/^[a-zA-Z0-9_]+$/', $hopTb)) {
        return "invalid table name '{$hopTb}' in path";
      }
      if (isset($seen[$hopTb])) {
        return "table '{$hopTb}' appears more than once in the path";
      }
      $seen[$hopTb] = true;

      $rel = $this->db->query(
        'SELECT 1 FROM bdus_cfg_relations WHERE from_tb = ? AND to_tb = ?',
        [$hopTb, $parentTb],
        'read'
      );
      if (empty($rel)) {
        return "no FK relation found from '{$hopTb}' to '{$parentTb}' — check Config \u{2192} Relations";
      }

      $parentTb = $hopTb;
    }

    $leafTb = end($path);
    if (!$this->cfg->get("tables.{$leafTb}.fuzzy_date")) {
      return "the last table in the path ('{$leafTb}') must have fuzzy_date active";
    }

    return null;
  }


  /**
   * Schema changes are meaningless on a SQL view: the DDL would fail or, worse,
   * be reported as done while nothing changes. Answers with `view_not_alterable`
   * and returns true when $tb is a view, so callers can bail out before touching
   * configuration or database.
   */
  private function rejectIfView(?string $tb): bool
  {
    if (!$tb || !(new \DB\Inspect($this->db))->isView($tb)) {
      return false;
    }
    $this->returnJson(['status' => 'error', 'code' => 'view_not_alterable']);
    return true;
  }

  /**
   * Tables and views that exist in the database but are not in the
   * configuration, with whether (and why not) each can be activated.
   *
   * GET /api/config/db-objects
   * Response: { status, objects: [{name, kind, view_writable, has_id, has_creator,
   *             columns, activatable, reason}] }
   */
  public function listDbObjects(): void
  {
    if (!$this->requireSuperAdmin()) return;

    try {
      $configured = $this->cfg->get('tables.*.name') ?: [];
      $inactive   = \Config\LoadFromDB::inactiveTables($this->db);
      $objects    = [];
      $seen       = [];
      foreach ((new \DB\Inspect($this->db))->listObjects() as $o) {
        if (in_array($o['name'], $configured, true)) continue;
        $seen[$o['name']] = true;
        $reason = \Config\Activate::reason($o, $configured);
        $objects[] = [
          'inactive'      => isset($inactive[$o['name']]),
          'label'         => $inactive[$o['name']] ?? null,
          'name'          => $o['name'],
          'kind'          => $o['kind'],
          'view_writable' => $o['view_writable'],
          'has_id'        => $o['has_id'],
          'has_creator'   => $o['has_creator'],
          'columns'       => count($o['columns']),
          'activatable'   => $reason === null,
          'reason'        => $reason,
        ];
      }
      // A deactivated table whose database object is gone: still listed, so its
      // configuration can be removed.
      foreach ($inactive as $name => $label) {
        if (!isset($seen[$name])) {
          $objects[] = [
            'name' => $name, 'label' => $label, 'kind' => 'missing', 'inactive' => true,
            'view_writable' => null, 'has_id' => false, 'has_creator' => false, 'columns' => 0,
            'activatable' => false, 'reason' => 'missing_in_database',
          ];
        }
      }
      $this->returnJson(['status' => 'success', 'objects' => $objects]);
    } catch (\Throwable $e) {
      $this->log->error($e);
      $this->returnJson(['status' => 'error', 'code' => 'db_error']);
    }
  }

  /**
   * What activating one database object would create (fields, relations, view SQL).
   *
   * GET /api/config/db-objects/{name}
   */
  public function getDbObject(): void
  {
    if (!$this->requireSuperAdmin()) return;

    try {
      $this->returnJson(\Config\Activate::analyse($this->db, $this->cfg, (string) ($this->get['name'] ?? '')));
    } catch (\Throwable $e) {
      $this->log->error($e);
      $this->returnJson(['status' => 'error', 'code' => 'db_error']);
    }
  }

  /**
   * Registers a table or view that already exists in the database. Writes
   * configuration only — no DDL.
   *
   * POST /api/config/db-objects/{name}/activate
   */
  public function activateDbObject(): void
  {
    if (!$this->requireSuperAdmin()) return;

    try {
      $this->returnJson(\Config\Activate::activate($this->db, $this->cfg, (string) ($this->get['name'] ?? '')));
    } catch (\Throwable $e) {
      $this->log->error($e);
      $this->returnJson(['status' => 'error', 'code' => 'db_error']);
    }
  }

  /**
   * Switches a table on or off. Off = deactivated: its configuration is kept, but
   * the application behaves as if the table were not there (see LoadFromDB).
   * A table whose plugins are still on cannot be switched off; a plugin table can, and
   * can be switched back on only while its parent is on.
   *
   * PUT /api/config/table/{tb}/active   body: { active: bool }
   */
  public function setTableActive(): void
  {
    if (!$this->requireSuperAdmin()) return;

    $tb     = (string) ($this->get['tb'] ?? '');
    // filter_var(null, FILTER_VALIDATE_BOOLEAN) is false, not null: a missing key must be caught first.
    $active = array_key_exists('active', $this->post)
      ? filter_var($this->post['active'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)
      : null;
    if ($tb === '' || $active === null) {
      $this->returnJson(['status' => 'error', 'code' => 'parameter_missing']);
      return;
    }
    if (str_starts_with($tb, 'bdus_')) {
      $this->returnJson(['status' => 'error', 'code' => 'not_found']);
      return;
    }

    try {
      if ($active) {
        if (!array_key_exists($tb, \Config\LoadFromDB::inactiveTables($this->db))) {
          $this->returnJson(['status' => 'error', 'code' => 'not_found']);
          return;
        }
        $this->requireObjectInDatabase($tb);
        if (\Config\Activate::parentIsOff($this->db, $this->cfg, $tb)) {
          $this->returnJson(['status' => 'error', 'code' => 'parent_table_inactive']);
          return;
        }
        \Config\ToDB::setActive($this->db, $tb, true);
        $this->returnJson(['status' => 'success', 'code' => 'table_reactivated']);
        return;
      }

      if (!$this->cfg->get("tables.$tb.name")) {
        $this->returnJson(['status' => 'error', 'code' => 'not_found']);
        return;
      }
      // A table whose plugins are still on cannot go off: they would stay attached to a
      // parent that does not exist. `plugin` only lists the plugins that are on, so
      // switching them off first is enough. A plugin table can be switched off on its own.
      if (!empty($this->cfg->get("tables.$tb.plugin"))) {
        $this->returnJson(['status' => 'error', 'code' => 'table_not_deactivable']);
        return;
      }
      \Config\ToDB::setActive($this->db, $tb, false);
      $this->returnJson(['status' => 'success', 'code' => 'table_deactivated']);
    } catch (\Throwable $e) {
      $this->log->error($e);
      $this->returnJson(['status' => 'error', 'code' => 'db_error']);
    }
  }

  /**
   * Re-reads how a registered SQL view can be written and stores it, without
   * touching the rest of its configuration. The writability is probed once, when
   * the view is activated; use this after changing the view (for instance after
   * adding INSTEAD OF triggers on SQLite) instead of removing and activating it
   * again. A view that can now be written needs the same `creator` column as at
   * activation.
   *
   * POST /api/config/table/{tb}/view-writable
   * Response: { status, code: view_writable_updated, view_writable, changed }
   */
  public function refreshViewWritable(): void
  {
    if (!$this->requireSuperAdmin()) return;

    $tb = (string) ($this->get['tb'] ?? '');
    if ($tb === '' || !$this->cfg->get("tables.$tb.name")) {
      $this->returnJson(['status' => 'error', 'code' => 'not_found']);
      return;
    }
    if (!$this->cfg->get("tables.$tb.is_view")) {
      $this->returnJson(['status' => 'error', 'code' => 'not_a_view']);
      return;
    }

    try {
      $object = null;
      foreach ((new \DB\Inspect($this->db))->listObjects() as $o) {
        if ($o['name'] === $tb) {
          $object = $o;
          break;
        }
      }
      if ($object === null) {
        $this->returnJson(['status' => 'error', 'code' => 'view_not_found']);
        return;
      }
      if ($object['kind'] !== 'view') {
        $this->returnJson(['status' => 'error', 'code' => 'not_a_view']);
        return;
      }
      if (!$object['has_id']) {
        $this->returnJson(['status' => 'error', 'code' => 'missing_id_column']);
        return;
      }
      $level = $object['view_writable'];
      if ($level !== 'none' && !$object['has_creator']) {
        $this->returnJson(['status' => 'error', 'code' => 'missing_creator_column']);
        return;
      }

      $before = $this->cfg->get("tables.$tb.view_writable") ?: 'none';
      \Config\ToDB::setViewWritable($this->db, $tb, $level);
      $this->returnJson([
        'status'        => 'success',
        'code'          => 'view_writable_updated',
        'view_writable' => $level,
        'changed'       => $level !== $before,
      ]);
    } catch (\Throwable $e) {
      $this->log->error($e);
      $this->returnJson(['status' => 'error', 'code' => 'db_error']);
    }
  }

  /** Throws unless $tb still exists in the database (a table cannot be switched on without it). */
  private function requireObjectInDatabase(string $tb): void
  {
    if (!(new \DB\Inspect($this->db))->tableExists($tb)) {
      throw new \RuntimeException("{$tb} does not exist in the database");
    }
  }

  public function add_new_tb()
  {
    if (!$this->requireSuperAdmin()) return;
    $post = $this->post;

    try {
      $post = $this->filterPost($post);

      if ($post['is_plugin'] === '1') {
        $missing = $this->check_required($post, ['name', 'label']);
        if (!empty($missing)) {
          throw new \Exception("Required field(s):  " . implode(', ', $missing) . " are missing");
        }
      } else if (!$post['is_plugin'] || $post['is_plugin'] == 0) {
        $missing = $this->check_required($post, ['name', 'label']);
        if (!empty($missing)) {
          throw new \Exception("Required field(s):  " . implode(', ', $missing) . " are missing");
        }
        // Default layout fields to 'id' — the only field guaranteed to exist
        // on a brand-new table. The user can update them once real fields are added.
        if (empty($post['order']))    { $post['order']    = 'id'; }
        if (empty($post['id_field'])) { $post['id_field'] = 'id'; }
        if (empty($post['preview']))  { $post['preview']  = ['id']; }
      }

      $new_tb_name = $post['name'];

      if (!\Config\Identifier::isValid($new_tb_name)) {
        $this->returnJson(['status' => 'error', 'code' => 'invalid_db_name']);
        return;
      }

      // Reject duplicate table names before touching the config or the DB.
      $existing = array_column($this->cfg->get('tables') ?? [], 'name');
      if (in_array($new_tb_name, $existing, true)
          || array_key_exists($new_tb_name, \Config\LoadFromDB::inactiveTables($this->db))) {
        $this->returnJson(['status' => 'error', 'code' => 'tb_already_available']);
        return;
      }

      if (isset($post['hidden'])) {
        $post['hidden'] = true;
      }

      // Write table data file
      $this->cfg->setTable($post);


      $this->cfg->setFld($new_tb_name, 'id', [
        "name" => "id",
        "label" => "Id",
        "type" => "text",
        "readonly" => true,
        "db_type" => "INTEGER",
      ]);
      if ($post['is_plugin'] === '1') {
        $this->cfg->setFld($new_tb_name, 'id_link', [
          "name" => "id_link",
          "label" => "Linked id",
          "type" => "text",
          "db_type" => "INTEGER",
          "hidden" => true,
        ]);
      } else {
        $this->cfg->setFld($new_tb_name, 'creator', [
          "name" => "creator",
          "label" => "Creator",
          "type" => "text",
          "db_type" => "INTEGER",
          "readonly" => true,
        ]);
      }

      // Add table to database (pass plugin_of so the driver can add the FK constraint).
      $alter    = new Alter($this->db);
      $pluginOf = ($post['is_plugin'] === '1') ? trim($post['plugin_of'] ?? '') : '';
      $alter->createMinimalTable($new_tb_name, ($post['is_plugin'] === '1'), $pluginOf);

      // Register the plugin→parent attachment as a genuine relation so
      // Config\LoadFromDB can derive tables.{parent}.plugin[] from it (the FK
      // constraint itself was already applied above, inline, by createMinimalTable).
      if ($pluginOf !== '') {
        $this->syncPluginRelation($new_tb_name, $pluginOf);
      }

      $this->returnJson(['status' => 'success', 'code' => 'ok_cfg_data_updated', 'tb' => $new_tb_name]);
    } catch (\Throwable $e) {
      $this->log->error($e);
      $this->returnJson(['status' => 'error', 'code' => 'error_cfg_data_updated']);
    }
  }


  public function save_fld_properties()
  {
    if (!$this->requireSuperAdmin()) return;
    $post = $this->post;
    try {
      $post = $this->filterPost($post);

      // tb and fld come from URL path params (/api/config/table/{tb}/field/{fld})
      // No POST-body fallback: the API contract requires these in the URL.
      $tb  = $this->get['tb']  ?? null;
      $fld = $this->get['fld'] ?? null;
      unset($post['tb_name'], $post['fld_orig_name']);

      if (!$post['name'] || !$post['type']) {
        throw new \Exception('Both field name and field type are required');
      }
      if ($this->rejectSourceConflict($post)) return;
      if ($this->rejectAutoField($tb, $post)) return;
      if ($this->rejectUserField($post)) return;

      // A system field of the files table keeps its name, type and database type (labels,
      // hints and checks may change): the code relies on them.
      if ($this->isFilesTable($tb) && \File\Fields::isSystem((string) $fld)) {
        $current = $this->cfg->get("tables.{$tb}.fields.{$fld}") ?: [];
        foreach (['name', 'type', 'db_type'] as $keep) {
          if (isset($current[$keep])) {
            $post[$keep] = $current[$keep];
          }
        }
        $post['name'] = $fld;
      }

      $this->cfg->setFld($tb, $fld, $post);

      $this->returnJson(['status' => 'success', 'code' => 'ok_cfg_data_updated']);
    } catch (\Throwable $e) {
      $this->log->error($e);
      $this->returnJson(['status' => 'error', 'code' => 'error_cfg_data_updated']);
    }
  }

  /**
   * `get_values_from_tb`, `id_from_tb` and `vocabulary_set` are alternatives: refuses a field
   * that sets more than one (`field_source_conflict`, `detail` names them). True when refused.
   */
  private function rejectSourceConflict(array $fld): bool
  {
    $sources = \Config\FieldSources::set($fld);
    if (count($sources) < 2) {
      return false;
    }
    $this->returnJson(['status' => 'error', 'code' => 'field_source_conflict', 'detail' => implode(', ', $sources)]);
    return true;
  }

  /**
   * A `user` field holds the id of a user: the column is an integer and takes no other source of
   * values. True when refused.
   */
  private function rejectUserField(array &$post): bool
  {
    if (($post['type'] ?? null) !== \Config\UserFields::TYPE) {
      unset($post['user_group']);
      return false;
    }
    if (strtoupper((string) ($post['db_type'] ?? '')) !== 'INTEGER') {
      $this->returnJson(['status' => 'error', 'code' => 'user_field_db_type']);
      return true;
    }
    if (!empty($post['user_group'])) {
      $exists = !empty($this->db->query('SELECT 1 FROM bdus_groups WHERE id = ?', [(int) $post['user_group']], 'read'));
      if (!$exists) {
        $this->returnJson(['status' => 'error', 'code' => 'group_not_found']);
        return true;
      }
    }
    if (\Config\FieldSources::set($post)) {
      $this->returnJson(['status' => 'error', 'code' => 'field_source_conflict', 'detail' => implode(', ', \Config\FieldSources::set($post))]);
      return true;
    }
    return false;
  }

  /**
   * A field with `auto` (a system field, see Config\AutoFields) is always read-only; its kind must
   * be known, fit the database type and be held by no other field of the table. True when refused.
   * (`$post` is updated in place: the read-only flag is the server's call, not the form's.)
   */
  private function rejectAutoField(?string $tb, array &$post): bool
  {
    if (empty($post['auto'])) {
      return false;
    }
    $err = \Config\AutoFields::validate($this->cfg, (string) $tb, $post);
    if ($err !== null) {
      $this->returnJson(['status' => 'error', 'code' => $err]);
      return true;
    }
    $post['readonly'] = true;
    return false;
  }

  /**
   * POST /api/config/table/{tb}/system-fields
   * Adds the standard system fields (created_at, updated_at, updated_by) the table does not have
   * yet, and marks the table's `creator` column as the `creator` system field. Idempotent: what is
   * there is left as it is. Answers with the names of the fields it added.
   */
  public function addSystemFields(): void
  {
    if (!$this->requireSuperAdmin()) return;
    $tb = $this->get['tb'] ?? null;
    try {
      if (!$tb || !in_array($tb, $this->cfg->get('tables.*.name') ?: [], true)) {
        $this->returnJson(['status' => 'error', 'code' => 'unknown_table']);
        return;
      }
      if ($this->rejectIfView($tb)) return;
      if ($this->isFilesTable($tb) || str_starts_with($tb, 'bdus_') || $this->cfg->get("tables.{$tb}.is_plugin")) {
        $this->returnJson(['status' => 'error', 'code' => 'system_fields_not_available']);
        return;
      }

      $have    = \Config\AutoFields::forTable($this->cfg, $tb);
      $present = array_map('strval', $this->cfg->get("tables.{$tb}.fields.*.name") ?: []);
      $alter   = new Alter($this->db);
      $added   = [];

      foreach (\Config\AutoFields::STANDARD as $name => [$kind, $label, $dbType]) {
        if (isset($have[$kind])) {
          continue;
        }
        if (in_array($name, $present, true)) {
          // A column of that name is already configured: it is not touched, say so
          $this->returnJson(['status' => 'error', 'code' => 'fld_already_available', 'detail' => $name]);
          return;
        }
        $fld = ['name' => $name, 'label' => $label, 'type' => 'text', 'db_type' => $dbType, 'readonly' => true, 'auto' => $kind];
        $this->cfg->setFld($tb, $name, $fld);
        $alter->addFld($tb, $name, $dbType);
        $added[] = $name;
      }

      // The creator column is already there on every table: just mark it
      if (!isset($have['creator']) && $this->cfg->get("tables.{$tb}.fields.creator")) {
        $creator = $this->cfg->get("tables.{$tb}.fields.creator");
        $creator['auto']     = 'creator';
        $creator['readonly'] = true;
        $this->cfg->setFld($tb, 'creator', $creator);
      }

      $this->returnJson(['status' => 'success', 'code' => 'ok_cfg_data_updated', 'added' => $added]);
    } catch (\Throwable $e) {
      $this->log->error($e);
      $this->returnJson(['status' => 'error', 'code' => 'error_cfg_data_updated']);
    }
  }

  public function add_new_fld()
  {
    if (!$this->requireSuperAdmin()) return;
    $post = $this->post;
    try {
      $post = $this->filterPost($post);

      $tb  = $this->get['tb'] ?? null;
      $fld = $post['name'];
      unset($post['tb_name']);

      if ($this->rejectIfView($tb)) return;

      if (!$post['name'] || !$post['type']) {
        throw new \Exception('Both field name and field type are required');
      }
      if (!\Config\Identifier::isValid($fld)) {
        $this->returnJson(['status' => 'error', 'code' => 'invalid_db_name']);
        return;
      }
      if ($this->rejectSourceConflict($post)) return;
      if ($this->rejectAutoField($tb, $post)) return;
      if ($this->rejectUserField($post)) return;
      $available_flds = array_values($this->cfg->get("tables.$tb.fields.*.name"));
      if (in_array($fld, $available_flds)) {
        $this->returnJson(['status' => 'error', 'code' => 'fld_already_available']);
        return;
      }
      // The list of files answers with a few keys of its own
      if ($this->isFilesTable($tb) && in_array($fld, \File\Fields::RESERVED, true)) {
        $this->returnJson(['status' => 'error', 'code' => 'invalid_db_name']);
        return;
      }

      $this->cfg->setFld($tb, $fld, $post);

      $alter = new Alter($this->db);
      $alter->addFld($tb, $fld, $post['db_type']);

      $this->returnJson(['status' => 'success', 'code' => 'ok_cfg_data_updated', 'fld' => $fld]);
    } catch (\Throwable $e) {
      $this->log->error($e);
      $this->returnJson(['status' => 'error', 'code' => 'error_cfg_data_updated']);
    }
  }

  public function save_app_properties()
  {
    if (!$this->requireSuperAdmin()) return;
    $data = $this->post;
    try {
      // Checked first: a bad value must not leave the rest half saved.
      $corsOrigins = null;
      if (array_key_exists('cors_origins', $data)) {
        try {
          $corsOrigins = \Http\Cors::normalize($data['cors_origins'] ?? []);
        } catch (\InvalidArgumentException $e) {
          $this->returnJson(['status' => 'error', 'code' => 'invalid_cors_origin', 'detail' => $e->getMessage()]);
          return;
        }
      }
      if ($corsOrigins !== null) {
        // Before M070 the form sends an empty list: only a real one is an error then.
        if (!\Config\AppSettings::saveCorsOrigins($this->db, $corsOrigins) && $corsOrigins) {
          $this->returnJson(['status' => 'error', 'code' => 'error_cfg_data_updated', 'detail' => 'cors_origins']);
          return;
        }
        unset($data['cors_origins']);
        if ($data === []) {
          $this->returnJson(['status' => 'success', 'code' => 'ok_cfg_data_updated']);
          return;
        }
      }
      if (array_key_exists('accent_insensitive', $data)) {
        $accents = filter_var($data['accent_insensitive'], FILTER_VALIDATE_BOOLEAN);
        // Before M071 the form sends "off": only switching it on is an error then.
        if (!\Config\AppSettings::saveAccentInsensitive($this->db, $accents) && $accents) {
          $this->returnJson(['status' => 'error', 'code' => 'error_cfg_data_updated', 'detail' => 'accent_insensitive']);
          return;
        }
        unset($data['accent_insensitive']);
        if ($data === []) {
          $this->returnJson(['status' => 'success', 'code' => 'ok_cfg_data_updated']);
          return;
        }
      }
      // Persist color/allow_self_registration to DB (AppSettings); keep them
      // out of the YAML config, same reasoning as status/max_image_size.
      $appSettingsData = array_intersect_key($data, array_flip(['color', 'allow_self_registration']));
      if (!empty($appSettingsData)) {
        \Config\AppSettings::save($this->db, $appSettingsData);
        $data = array_diff_key($data, $appSettingsData);
      }
      // MCP settings live in bdus_cfg_app too (M052).
      if (array_key_exists('mcp', $data)) {
        if (!is_array($data['mcp']) || !\Config\AppSettings::saveMcp($this->db, $data['mcp'])) {
          $this->returnJson(['status' => 'error', 'code' => 'error_cfg_data_updated', 'detail' => 'mcp']);
          return;
        }
        unset($data['mcp']);
        // Sent alone: nothing else to save. (setMain() falls back to defaults for the
        // settings it is not given, so it must not run on an empty payload.)
        if ($data === []) {
          $this->returnJson(['status' => 'success', 'code' => 'ok_cfg_data_updated']);
          return;
        }
      }
      if (array_key_exists('imagePresets', $data)) {
        try {
          $data['imagePresets'] = \Image\Presets::normalize(is_array($data['imagePresets']) ? $data['imagePresets'] : []);
        } catch (\InvalidArgumentException $e) {
          $this->returnJson(['status' => 'error', 'code' => 'invalid_image_presets', 'detail' => $e->getMessage()]);
          return;
        }
      }
      $before = array_key_exists('imagePresets', $data)
        ? \Image\Presets::resolve((array) ($this->cfg->get('main.imagePresets') ?? []))
        : null;
      $this->cfg->setMain($data);
      if ($before !== null) {
        // A changed or removed preset invalidates every version generated from it
        $after = \Image\Presets::resolve($data['imagePresets']);
        foreach ($before as $name => $def) {
          // Only a change of how the images look invalidates them: switching a preset on/off or
          // changing who may see it keeps the cache.
          if (!isset($after[$name]) || \Image\Presets::renderKey($after[$name]) != \Image\Presets::renderKey($def)) {
            \Image\Derivative::purgePreset(PROJ_DIR, (string) $name);
          }
        }
      }
      $this->returnJson(['status' => 'success', 'code' => 'ok_cfg_data_updated']);
    } catch (\Throwable $e) {
      $this->returnJson(['status' => 'error', 'code' => 'error_cfg_data_updated']);
    }
  }


  public function delete_tb()
  {
    if (!$this->requireSuperAdmin()) return;
    $tb = $this->get['tb'];
    if (str_starts_with((string) $tb, 'bdus_')) {
      $this->returnJson(['status' => 'error', 'code' => 'not_found']);
      return;
    }
    try {
      $alter = new Alter($this->db);
      // A registered view is only *unregistered*: configuration goes, the view
      // itself stays in the database (it is not ours to drop).
      $isView = (new \DB\Inspect($this->db))->isView($tb);
      // keep_data=1: remove the configuration only. The table, its rows and its
      // foreign keys stay in the database, and it goes back to the list of
      // database objects that can be activated again.
      $keepData = filter_var($this->get['keep_data'] ?? false, FILTER_VALIDATE_BOOLEAN);

      // Drop the live FK constraint on every table that references $tb
      // (plugin children via id_link, or any normal relation) before
      // dropping $tb itself — required on MySQL/PostgreSQL, where a live FK
      // would otherwise make DROP TABLE fail. Config-level bdus_cfg_relations
      // cleanup for both sides happens inside cfg->deleteTb() below.
      $children = $this->db->query(
        'SELECT from_tb, from_col FROM bdus_cfg_relations WHERE to_tb=?',
        [$tb],
        'read'
      ) ?: [];
      // A table that is part of the configuration is in use: it is deactivated
      // (PUT …/active) or taken out of the configuration (?keep_data=1) first. The
      // interface already works this way; the API must not be a way around it.
      if (!$keepData && !$isView && $this->cfg->get("tables.{$tb}.name")) {
        $this->returnJson(['status' => 'error', 'code' => 'table_active']);
        return;
      }
      // Dropping a table whose plugin tables are still configured (on or off) would
      // leave them attached to nothing: they go first.
      if (!$keepData && !$isView) {
        foreach ($children as $child) {
          if ($child['from_col'] === 'id_link') {
            $this->returnJson(['status' => 'error', 'code' => 'table_has_plugins', 'detail' => $child['from_tb']]);
            return;
          }
        }
      }
      if (!$keepData) {
        foreach ($children as $child) {
          $alter->dropForeignKey($child['from_tb'], $child['from_col']);
        }
      }

      $this->cfg->deleteTb($tb);
      // Drop table from database
      if (!$isView && !$keepData) {
        $alter->dropTable($tb);
        // The user-defined indexes went with the table: forget their records too
        // (otherwise a table created later under the same name inherits them).
        $this->db->query('DELETE FROM bdus_cfg_indexes WHERE tb = ?', [$tb], 'boolean');
        // Same for the LAP drawings imported into it.
        if ((new Manage($this->db))->tableExists('bdus_lap_drawings')) {
          $this->db->query('DELETE FROM bdus_lap_drawings WHERE table_name = ?', [$tb], 'boolean');
        }
      }
      $this->returnJson(['status' => 'success', 'code' => 'ok_cfg_tb_delete']);
    } catch (\Throwable $th) {
      $this->returnJson(['status' => 'error', 'code' => 'error_cfg_tb_delete']);
    }
  }


  public function delete_column()
  {
    if (!$this->requireSuperAdmin()) return;
    $tb = $this->get['tb'];
    $fld = $this->get['fld'];

    if ($this->rejectIfView($tb)) return;

    // System columns every table relies on (primary key, record owner, plugin
    // attachment): removing one from the config *and* the database would break
    // reads, writes and every relation pointing at it.
    if (in_array($fld, ['id', 'creator', 'id_link'], true)
        || ($this->isFilesTable($tb) && \File\Fields::isSystem((string) $fld))) {
      $this->returnJson(['status' => 'error', 'code' => 'system_field_not_deletable']);
      return;
    }

    try {
      $this->cfg->deleteFld($tb, $fld);

      $alter = new Alter($this->db);
      $alter->dropFld($tb, $fld);

      $this->returnJson(['status' => 'success', 'code' => 'ok_cfg_column_delete']);
    } catch (\Throwable $th) {
      $this->returnJson(['status' => 'error', 'code' => 'error_cfg_clumn_delete']);
    }
  }

  public function rename_tb()
  {
    if (!$this->requireSuperAdmin()) return;
    $old_name = $this->get['tb'];
    $new_name = $this->post['new_name'] ?? null;
    if (str_starts_with((string) $old_name, 'bdus_')) {
      $this->returnJson(['status' => 'error', 'code' => 'not_found']);
      return;
    }
    if ($this->rejectIfView($old_name)) return;
    if (!\Config\Identifier::isValid($new_name)) {
      $this->returnJson(['status' => 'error', 'code' => 'invalid_db_name']);
      return;
    }
    try {
      $available_tbs = array_values($this->cfg->get('tables.*.name'));
      if (in_array($new_name, $available_tbs)) {
        throw new \Exception("Table name $new_name has already been used");
      }

      $this->cfg->renameTb($old_name, $new_name);

      $alter = new Alter($this->db);
      $alter->renameTable($old_name, $new_name);

      $this->returnJson(['status' => 'success', 'code' => 'ok_renaming_table']);
    } catch (\Throwable $e) {
      $this->log->error($e);
      $this->returnJson(['status' => 'error', 'code' => 'error_renaming_table']);
    }
  }

  public function rename_column()
  {
    if (!$this->requireSuperAdmin()) return;
    $tb       = $this->get['tb'];
    $old_name = $this->get['fld'];
    $new_name = $this->post['new_name'] ?? null;

    if ($this->rejectIfView($tb)) return;

    if ($this->isFilesTable($tb) && \File\Fields::isSystem((string) $old_name)) {
      $this->returnJson(['status' => 'error', 'code' => 'system_field_not_renamable']);
      return;
    }

    if (!\Config\Identifier::isValid($new_name)
        || ($this->isFilesTable($tb) && in_array($new_name, \File\Fields::RESERVED, true))) {
      $this->returnJson(['status' => 'error', 'code' => 'invalid_db_name']);
      return;
    }

    try {
      $available_flds = array_values($this->cfg->get("tables.$tb.fields.*.name"));
      if (in_array($new_name, $available_flds)) {
        throw new \Exception("Field name $new_name has already been used");
      }

      $this->cfg->renameFld($tb, $old_name, $new_name);

      $alter = new Alter($this->db);
      $type = $this->cfg->get("tables.$tb.fields.$old_name.db_type") ?: 'TEXT';
      $alter->renameFld($tb, $old_name, $new_name, $type);

      $this->returnJson(['status' => 'success', 'code' => 'ok_renaming_column']);
    } catch (\Throwable $e) {
      $this->log->error($e);
      $this->returnJson(['status' => 'error', 'code' => 'error_renaming_column']);
    }
  }


  public function fix()
  {
    if (!$this->requireSuperAdmin()) return;
    $action = $this->get['action'];
    $tb = $this->get['tb'];
    $col = $this->get['col'];

    // The validation report only ever proposes fixes on the system tables, and never
    // drops a whole table: anything else is refused, so this route cannot be used to
    // delete a user table (that is delete_tb's job, with its guards).
    if (!str_starts_with((string) $tb, 'bdus_')) {
      $this->returnJson(['status' => 'error', 'code' => 'not_found']);
      return;
    }
    if ($action === 'delete' && !$col) {
      $this->returnJson(['status' => 'error', 'code' => 'invalid_action']);
      return;
    }

    $sys_manage = new Manage($this->db);

    // Create table: yes create, no col
    if ($action === 'create' && !$col) {
      try {
        $sys_manage->createTable($tb);
        $this->returnJson(['status' => 'success', 'code' => 'ok_creating_table']);
      } catch (\Throwable $th) {
        $this->log->error($th);
        $this->returnJson(['status' => 'error', 'code' => 'error_creating_table']);
      }
      return;
    }
    $alter = new Alter($this->db);

    // Add column: yes create, yes col
    if ($action === 'create' && $col) {
      $str = $sys_manage->getStructure($tb);
      $type = false;
      foreach ($str as $el) {
        if ($el['name'] === $col) {
          $type = $el['type'];
        }
      }
      if ($type) {
        $alter->addFld($tb, $col, $type);
        $this->returnJson(['status' => 'success', 'code' => 'ok_adding_column']);
      } else {
        $this->returnJson(['status' => 'error', 'code' => 'col_type_not_found']);
      }
      return;

      // Drop table: yes delete, no col
    } else if ($action === 'delete' && !$col) {
      $alter->dropTable($tb);
      $this->returnJson(['status' => 'success', 'code' => 'ok_deleting_table']);
      return;

      // Drop column: yes delete, yes column
    } else if ($action === 'delete' && $col) {
      $alter->dropFld($tb, $col);
      $this->returnJson(['status' => 'success', 'code' => 'ok_deleting_column']);
      return;
    }
    $this->returnJson(['status' => 'error', 'code' => 'invalid_action']);
  }

  public function getFldList()
  {
    if (!$this->requireSuperAdmin()) return;
    $tb = $this->get['tb'];
    $this->returnJson(['status' => 'success', 'code' => 'ok', 'fields' => $this->cfg->get("tables.$tb.fields.*.label")]);
  }

  public function sortTables()
  {
    if (!$this->requireSuperAdmin()) return;
    $sortArray = $this->post['sort'] ?? $this->get['sort'] ?? [];
    if ($this->cfg->sortTables($sortArray)) {
      $this->returnJson(['status' => 'success', 'code' => 'ok_sort_update']);
    } else {
      $this->returnJson(['status' => 'error', 'code' => 'error_sort_update']);
    }
  }

  /** POST /api/config/table/{tb}/fields/sort — body {sort: [field names]}, every field once. */
  public function sortFields()
  {
    if (!$this->requireSuperAdmin()) return;
    $tb   = $this->get['tb'] ?? '';
    $sort = $this->post['sort'] ?? [];
    if (!is_array($sort) || !$this->cfg->get("tables.$tb")) {
      $this->returnJson(['status' => 'error', 'code' => 'error_sort_update']);
      return;
    }
    if ($this->cfg->sortFields($tb, $sort)) {
      $this->returnJson(['status' => 'success', 'code' => 'ok_sort_update']);
    } else {
      $this->returnJson(['status' => 'error', 'code' => 'error_sort_update']);
    }
  }

  /**
   * Activates the fuzzy-date plugin for a table.
   * Adds the five chrono_* columns to the core table if they do not yet exist,
   * then sets fuzzy_date=true in the table config.
   *
   * POST /api/config/table/{tb}/fuzzy-date
   * Response: { status, code }
   */
  public function activateFuzzyDate(): void
  {
    if (!$this->requireSuperAdmin()) return;

    $tb = $this->get['tb'] ?? '';
    if (!$tb || !$this->cfg->get("tables.$tb")) {
      $this->returnJson(['status' => 'error', 'code' => 'missing_table']);
      return;
    }
    if ($this->rejectIfView($tb)) return;

    try {
      \Config\FuzzyDate::activate($this->db, $this->cfg, $tb);
      $this->returnJson(['status' => 'success', 'code' => 'fuzzy_date_activated']);
    } catch (\Throwable $th) {
      $this->returnJson(['status' => 'error', 'code' => 'db_error', 'detail' => $th->getMessage()]);
    }
  }

  /**
   * Deactivates the fuzzy-date plugin for a table.
   * Sets fuzzy_date=false in config and removes the five chrono_* field
   * definitions so they no longer appear in the config UI.
   * DB columns are preserved to protect existing data; they can be re-exposed
   * by re-activating the plugin or deleted manually via the config field list
   * after re-activation.
   *
   * DELETE /api/config/table/{tb}/fuzzy-date
   * Response: { status, code }
   */
  public function deactivateFuzzyDate(): void
  {
    if (!$this->requireSuperAdmin()) return;

    $tb = $this->get['tb'] ?? '';
    if (!$tb) {
      $this->returnJson(['status' => 'error', 'code' => 'missing_table']);
      return;
    }

    try {
      $tbData = $this->cfg->get("tables.$tb") ?: [];
      $tbData['name']       = $tb;
      $tbData['fuzzy_date'] = false;
      unset($tbData['link']); // don't touch FK relations — only update the flag
      $this->cfg->setTable($tbData);

      // Remove the five chrono_* field definitions from config so the fields
      // no longer appear in the config field list or in the record schema.
      // DB columns are intentionally left in place (data preservation).
      $chronoNames    = ['chrono_from', 'chrono_to', 'chrono_label', 'chrono_certainty', 'chrono_period'];
      $existingFields = array_keys($this->cfg->get("tables.$tb.fields") ?: []);
      foreach ($chronoNames as $fldName) {
        if (in_array($fldName, $existingFields, true)) {
          $this->cfg->deleteFld($tb, $fldName);
        }
      }

      $this->returnJson(['status' => 'success', 'code' => 'fuzzy_date_deactivated']);

    } catch (\Throwable $th) {
      $this->returnJson(['status' => 'error', 'code' => 'db_error', 'detail' => $th->getMessage()]);
    }
  }

  /**
   * Activates the osteology plugin for a table.
   * Adds a single `osteo_data` TEXT column (stores JSON inventory per record),
   * then sets osteology=true in the table config.
   *
   * POST /api/config/table/{tb}/osteology
   * Response: { status, code }
   */
  public function activateOsteology(): void
  {
    if (!$this->requireSuperAdmin()) return;

    $tb = $this->get['tb'] ?? '';
    if (!$tb || !$this->cfg->get("tables.$tb")) {
      $this->returnJson(['status' => 'error', 'code' => 'missing_table']);
      return;
    }
    if ($this->rejectIfView($tb)) return;

    try {
      $inspect = new \DB\Inspect($this->db);
      $alter   = new \DB\Alter($this->db);

      if ($inspect->tableExists($tb)) {
        $existingNames = array_column($inspect->tableColumns($tb), 'fld');
        if (!in_array('osteo_data', $existingNames, true)) {
          $alter->addFld($tb, 'osteo_data', 'TEXT');
        }
      }

      $tbData = $this->cfg->get("tables.$tb") ?: [];
      $tbData['name']      = $tb;
      $tbData['osteology'] = true;
      unset($tbData['link']);
      $this->cfg->setTable($tbData);

      $existingFields = array_keys($this->cfg->get("tables.$tb.fields") ?: []);
      if (!in_array('osteo_data', $existingFields, true)) {
        $this->cfg->setFld($tb, 'osteo_data', [
          'name'  => 'osteo_data',
          'label' => 'Dati osteologici',
          'type'  => 'text',
          'hide'  => true,
        ]);
      }

      $this->returnJson(['status' => 'success', 'code' => 'osteology_activated']);

    } catch (\Throwable $th) {
      $this->returnJson(['status' => 'error', 'code' => 'db_error', 'detail' => $th->getMessage()]);
    }
  }

  /**
   * Deactivates the osteology plugin for a table.
   * Sets osteology=false in config; the `osteo_data` DB column is preserved.
   *
   * DELETE /api/config/table/{tb}/osteology
   * Response: { status, code }
   */
  public function deactivateOsteology(): void
  {
    if (!$this->requireSuperAdmin()) return;

    $tb = $this->get['tb'] ?? '';
    if (!$tb) {
      $this->returnJson(['status' => 'error', 'code' => 'missing_table']);
      return;
    }

    try {
      $tbData = $this->cfg->get("tables.$tb") ?: [];
      $tbData['name']      = $tb;
      $tbData['osteology'] = false;
      unset($tbData['link']);
      $this->cfg->setTable($tbData);

      $existingFields = array_keys($this->cfg->get("tables.$tb.fields") ?: []);
      if (in_array('osteo_data', $existingFields, true)) {
        $this->cfg->deleteFld($tb, 'osteo_data');
      }

      $this->returnJson(['status' => 'success', 'code' => 'osteology_deactivated']);

    } catch (\Throwable $th) {
      $this->returnJson(['status' => 'error', 'code' => 'db_error', 'detail' => $th->getMessage()]);
    }
  }

  /**
   * Activates the Pleiades gazetteer-linking plugin for a table.
   * Adds four columns to the core table if they do not yet exist, then sets
   * pleiades=true in the table config. pleiades_geo_id is bookkeeping only
   * (tracks the bdus_geodata row this plugin itself created, so cleanup never
   * touches a manually-drawn Geoface geometry on the same record) and is
   * never shown in the UI.
   *
   * POST /api/config/table/{tb}/pleiades
   * Response: { status, code }
   */
  public function activatePleiades(): void
  {
    if (!$this->requireSuperAdmin()) return;

    $tb = $this->get['tb'] ?? '';
    if (!$tb || !$this->cfg->get("tables.$tb")) {
      $this->returnJson(['status' => 'error', 'code' => 'missing_table']);
      return;
    }
    if ($this->rejectIfView($tb)) return;

    try {
      $inspect = new \DB\Inspect($this->db);
      $alter   = new \DB\Alter($this->db);

      $columns = [
        'pleiades_id'        => 'INTEGER',
        'pleiades_label'     => 'VARCHAR(200)',
        'pleiades_alt_label' => 'VARCHAR(200)',
        'pleiades_geo_id'    => 'INTEGER',
      ];

      // Only add columns when the physical table already exists in the DB.
      // The seed may call activatePleiades before the DB table is created
      // (config-only mode); in that case we skip schema changes but still
      // update the config flag below.
      if ($inspect->tableExists($tb)) {
        $existingNames = array_column($inspect->tableColumns($tb), 'fld');
        foreach ($columns as $col => $type) {
          if (!in_array($col, $existingNames, true)) {
            $alter->addFld($tb, $col, $type);
          }
        }
      }

      $tbData = $this->cfg->get("tables.$tb") ?: [];
      $tbData['name']     = $tb;
      $tbData['pleiades'] = true;
      // Drop 'link' so setTable does not call upsertRelations — this method
      // only updates the pleiades flag and must never touch FK relations.
      unset($tbData['link']);
      $this->cfg->setTable($tbData);

      // Write field definitions so the columns appear in the config field
      // list (hide=true: PleiadesSection handles display, not FieldEditor).
      $pleiadesFieldDefs = [
        'pleiades_id'        => ['name' => 'pleiades_id',        'label' => 'ID Pleiades',              'type' => 'text', 'hide' => true, 'db_type' => 'INTEGER'],
        'pleiades_label'     => ['name' => 'pleiades_label',     'label' => 'Toponimo Pleiades',         'type' => 'text', 'hide' => true],
        'pleiades_alt_label' => ['name' => 'pleiades_alt_label', 'label' => 'Toponimo alternativo',      'type' => 'text', 'hide' => true],
        'pleiades_geo_id'    => ['name' => 'pleiades_geo_id',    'label' => 'Geometria Pleiades (id)',   'type' => 'text', 'hide' => true, 'db_type' => 'INTEGER'],
      ];
      $existingFields = array_keys($this->cfg->get("tables.$tb.fields") ?: []);
      foreach ($pleiadesFieldDefs as $fldName => $fldDef) {
        if (!in_array($fldName, $existingFields, true)) {
          $this->cfg->setFld($tb, $fldName, $fldDef);
        }
      }

      $this->returnJson(['status' => 'success', 'code' => 'pleiades_activated']);

    } catch (\Throwable $th) {
      $this->returnJson(['status' => 'error', 'code' => 'db_error', 'detail' => $th->getMessage()]);
    }
  }

  /**
   * Deactivates the Pleiades plugin for a table.
   * Sets pleiades=false in config and removes the four pleiades_* field
   * definitions so they no longer appear in the config UI.
   * DB columns are preserved to protect existing data; they can be re-exposed
   * by re-activating the plugin.
   *
   * DELETE /api/config/table/{tb}/pleiades
   * Response: { status, code }
   */
  public function deactivatePleiades(): void
  {
    if (!$this->requireSuperAdmin()) return;

    $tb = $this->get['tb'] ?? '';
    if (!$tb) {
      $this->returnJson(['status' => 'error', 'code' => 'missing_table']);
      return;
    }

    try {
      $tbData = $this->cfg->get("tables.$tb") ?: [];
      $tbData['name']     = $tb;
      $tbData['pleiades'] = false;
      unset($tbData['link']); // don't touch FK relations — only update the flag
      $this->cfg->setTable($tbData);

      $pleiadesNames  = ['pleiades_id', 'pleiades_label', 'pleiades_alt_label', 'pleiades_geo_id'];
      $existingFields = array_keys($this->cfg->get("tables.$tb.fields") ?: []);
      foreach ($pleiadesNames as $fldName) {
        if (in_array($fldName, $existingFields, true)) {
          $this->cfg->deleteFld($tb, $fldName);
        }
      }

      $this->returnJson(['status' => 'success', 'code' => 'pleiades_deactivated']);

    } catch (\Throwable $th) {
      $this->returnJson(['status' => 'error', 'code' => 'db_error', 'detail' => $th->getMessage()]);
    }
  }

  /**
   * Activates the radiocarbon-dating plugin for a table.
   * Unlike fuzzy-date/osteology (which add columns to the core table), this
   * creates a genuine plugin table ({tb}_radiocarbon, id_link)
   * so that a record can carry multiple C14 determinations, and so the
   * calibrated fields remain plain indexable columns for search/filter —
   * reusing the same is_plugin/plugin_of mechanism as any user-defined
   * plugin table (e.g. "tags").
   *
   * The `radiocarbon = true` flag set on the PLUGIN table's own config (not
   * on the parent) is what lets saveRecord() recognise which plugin rows
   * need server-side calibration recompute (see Record::saveRecord()).
   *
   * POST /api/config/table/{tb}/radiocarbon
   * Response: { status, code, tb? }
   */
  public function activateRadiocarbon(): void
  {
    if (!$this->requireSuperAdmin()) return;

    $tb = $this->get['tb'] ?? '';
    if (!$tb || !$this->cfg->get("tables.$tb")) {
      $this->returnJson(['status' => 'error', 'code' => 'missing_table']);
      return;
    }
    if ($this->rejectIfView($tb)) return;

    $pluginTb = "{$tb}_radiocarbon";

    try {
      $inspect = new \DB\Inspect($this->db);
      $alter   = new \DB\Alter($this->db);

      // Idempotent: CREATE TABLE IF NOT EXISTS under the hood.
      $alter->createMinimalTable($pluginTb, true, $tb);

      // Register the plugin→parent attachment as a relation (idempotent —
      // reactivating after a deactivateRadiocarbon() call, which deletes this
      // row, restores it). This is what Config\LoadFromDB actually uses to
      // derive tables.{tb}.plugin[]; the FK constraint itself was already
      // applied above, inline, by createMinimalTable.
      $this->syncPluginRelation($pluginTb, $tb);

      $columns = [
        'lab_code'    => 'VARCHAR(100)',
        'bp'          => 'INTEGER',
        'bp_error'    => 'INTEGER',
        'material'    => 'VARCHAR(100)',
        'd13c'        => 'FLOAT',
        'curve'       => 'VARCHAR(20)',
        'cal_1s_from' => 'INTEGER',
        'cal_1s_to'   => 'INTEGER',
        'cal_2s_from' => 'INTEGER',
        'cal_2s_to'   => 'INTEGER',
        'notes'       => 'TEXT',
      ];

      $existingNames = array_column($inspect->tableColumns($pluginTb), 'fld');
      foreach ($columns as $col => $type) {
        if (!in_array($col, $existingNames, true)) {
          $alter->addFld($pluginTb, $col, $type);
        }
      }

      // Register the plugin table itself (is_plugin/plugin_of is exactly
      // what LoadFromDB uses to derive tables.{tb}.plugin[] automatically —
      // no need to touch the parent table's config at all).
      $this->cfg->setTable([
        'name'        => $pluginTb,
        'label'       => 'Datazione al radiocarbonio',
        'is_plugin'   => 1,
        'plugin_of'   => $tb,
        'radiocarbon' => true,
        'order'       => 'id',
        'id_field'    => 'id',
        'preview'     => ['lab_code'],
      ]);

      $this->cfg->setFld($pluginTb, 'id', [
        'name' => 'id', 'label' => 'Id', 'type' => 'text', 'readonly' => true, 'db_type' => 'INTEGER',
      ]);
      $this->cfg->setFld($pluginTb, 'id_link', [
        'name' => 'id_link', 'label' => 'Linked id', 'type' => 'text', 'db_type' => 'INTEGER', 'hidden' => true,
      ]);

      $calDisclaimer = 'Calcolato automaticamente (curva IntCal20). Range approssimato: '
        . 'può includere intervalli a bassa probabilità nei tratti di curva più piatti. '
        . 'Per uso in pubblicazioni scientifiche verificare con OxCal o software dedicato.';

      $fieldDefs = [
        'lab_code'    => ['label' => 'Codice laboratorio',        'type' => 'text', 'db_type' => 'VARCHAR(100)'],
        'bp'          => ['label' => 'BP',                        'type' => 'text', 'db_type' => 'INTEGER', 'check' => ['int']],
        'bp_error'    => ['label' => 'Errore (± anni)',           'type' => 'text', 'db_type' => 'INTEGER', 'check' => ['int'], 'min' => 0],
        'material'    => ['label' => 'Materiale datato',          'type' => 'text', 'db_type' => 'VARCHAR(100)'],
        'd13c'        => ['label' => 'δ13C (‰)',                  'type' => 'text', 'db_type' => 'FLOAT'],
        'curve'       => ['label' => 'Curva di calibrazione',     'type' => 'text', 'db_type' => 'VARCHAR(20)', 'def_value' => 'intcal20'],
        'cal_1s_from' => ['label' => 'Cal BP (68.2%) da',         'type' => 'text', 'db_type' => 'INTEGER', 'readonly' => true, 'info' => $calDisclaimer],
        'cal_1s_to'   => ['label' => 'Cal BP (68.2%) a',          'type' => 'text', 'db_type' => 'INTEGER', 'readonly' => true, 'info' => $calDisclaimer],
        'cal_2s_from' => ['label' => 'Cal BP (95.4%) da',         'type' => 'text', 'db_type' => 'INTEGER', 'readonly' => true, 'info' => $calDisclaimer],
        'cal_2s_to'   => ['label' => 'Cal BP (95.4%) a',          'type' => 'text', 'db_type' => 'INTEGER', 'readonly' => true, 'info' => $calDisclaimer],
        'notes'       => ['label' => 'Note',                      'type' => 'long_text'],
      ];
      foreach ($fieldDefs as $fldName => $fldDef) {
        $fldDef['name'] = $fldName;
        $this->cfg->setFld($pluginTb, $fldName, $fldDef);
      }

      $this->returnJson(['status' => 'success', 'code' => 'radiocarbon_activated', 'tb' => $pluginTb]);

    } catch (\Throwable $th) {
      $this->log->error($th);
      $this->returnJson(['status' => 'error', 'code' => 'db_error', 'detail' => $th->getMessage()]);
    }
  }

  /**
   * Deactivates the radiocarbon-dating plugin for a table.
   * Unlike activation, this does not touch the physical {tb}_radiocarbon
   * table or its data, and it never touches is_plugin — that flag marks
   * the table as plugin-shaped (id_link, special CRUD handling)
   * across the whole system, independently of which parent it's currently
   * attached to; flipping it would misclassify the table everywhere, not
   * just for this parent. The actual attachment lives in bdus_cfg_relations
   * (from_tb={tb}_radiocarbon, from_col='id_link'), so deactivation only
   * deletes that row: `Config\LoadFromDB::tables()` derives a table's
   * plugin[] list from this relation, so removing it drops {tb}_radiocarbon
   * from {tb}'s list — it stops being loaded in view/edit — without
   * changing anything else about the plugin table's own settings (the live
   * FK constraint and the `plugin_of` config value are left in place; only
   * the relation row that LoadFromDB actually reads is removed). Same
   * "config-only, data preserved" principle as
   * deactivateFuzzyDate()/deactivateOsteology(); reactivating restores the
   * relation row and the data becomes visible again. If the user wants the
   * data gone too they drop the table themselves.
   *
   * DELETE /api/config/table/{tb}/radiocarbon
   * Response: { status, code }
   */
  public function deactivateRadiocarbon(): void
  {
    if (!$this->requireSuperAdmin()) return;

    $tb = $this->get['tb'] ?? '';
    if (!$tb) {
      $this->returnJson(['status' => 'error', 'code' => 'missing_table']);
      return;
    }

    $pluginTb = "{$tb}_radiocarbon";

    try {
      $tbData = $this->cfg->get("tables.$pluginTb") ?: [];
      if (empty($tbData)) {
        $this->returnJson(['status' => 'error', 'code' => 'missing_table']);
        return;
      }

      $tbData['name']      = $pluginTb;
      $tbData['plugin_of'] = null;
      unset($tbData['link']); // don't touch FK relations — only update the attachment
      $this->cfg->setTable($tbData);

      $this->db->query(
        "DELETE FROM bdus_cfg_relations WHERE from_tb = ? AND from_col = 'id_link'",
        [$pluginTb],
        'boolean'
      );

      $this->returnJson(['status' => 'success', 'code' => 'radiocarbon_deactivated']);

    } catch (\Throwable $th) {
      $this->log->error($th);
      $this->returnJson(['status' => 'error', 'code' => 'db_error', 'detail' => $th->getMessage()]);
    }
  }

  public function save_geoface_properties()
  {
    if (!$this->requireSuperAdmin()) return;

    // Filter: keep only layers with a known type and a non-empty path.
    $layers = array_values(array_filter($this->post, function($el){
      return is_array($el)
        && in_array($el['type'] ?? '', ["wms", "local", "tiles", "maplibre_style"], true)
        && !empty($el['path']);
    }));

    try {
      $ok = \Config\GeofaceConfig::saveLayers($this->db, $layers);
      if ($ok) {
        $this->returnJson(['status' => 'success', 'code' => 'ok_geoface_updated']);
      } else {
        $this->returnJson(['status' => 'error', 'code' => 'error_geoface_updated']);
      }
    } catch (\Throwable $th) {
      $this->returnJson(['status' => 'error', 'code' => 'error_geoface_updated']);
    }
  }

  public function delete_local_geofile()
  {
    if (!$this->requireSuperAdmin()) return;
    $file = PROJ_DIR . 'geodata/' . $this->get['file'];

    try {
      @unlink($file);

      if (file_exists($file)){
        throw new \Exception("File $file not deleted");
      }

      $this->returnJson(['status' => 'success', 'code' => 'ok_geoface_updated']);
    } catch (\Throwable $th) {
      $this->returnJson(['status' => 'error', 'code' => 'error_geoface_updated']);
    }
  }

  /**
   * Upload a GeoJSON / KML / any geo-file to the geodata directory.
   * The file is stored under its original name (sanitised).
   *
   * POST multipart/form-data ?obj=config_ctrl&method=uploadGeoFile
   * Field name: "file"
   *
   * Response: { status, code, filename? }
   */
  public function uploadGeoFile(): void
  {
    if (!\Auth\Authorization::can('super_admin')) {
      $this->returnJson(['status' => 'error', 'code' => 'not_enough_privilege']);
      return;
    }

    if (empty($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
      $this->returnJson(['status' => 'error', 'code' => 'error_geoface_updated']);
      return;
    }

    $original = basename($_FILES['file']['name']);
    // Sanitise: keep only alphanumerics, dashes, underscores, dots
    $safe     = preg_replace('/[^a-zA-Z0-9._\-]/', '_', $original);
    $dest     = PROJ_DIR . 'geodata/' . $safe;

    try {
      if (!move_uploaded_file($_FILES['file']['tmp_name'], $dest)) {
        throw new \RuntimeException("move_uploaded_file failed");
      }
      $this->returnJson(['status' => 'success', 'code' => 'ok_geoface_updated', 'filename' => $safe]);
    } catch (\Throwable $e) {
      $this->log->error($e);
      $this->returnJson(['status' => 'error', 'code' => 'error_geoface_updated']);
    }
  }

  // ══════════════════════════════════════════════════════════════════════════
  // v5 JSON endpoints — additive only; all existing methods left untouched
  // ══════════════════════════════════════════════════════════════════════════

  /**
   * Returns the sorted list of configured tables.
   *
   * GET ?obj=config_ctrl&method=getTableList
   *
   * Response: { status, tables: [{name, label, is_plugin}] }
   */
  public function getTableList(): void
  {
    if (!\Auth\Authorization::can('super_admin')) {
      $this->returnJson(['status' => 'error', 'code' => 'not_enough_privilege']);
      return;
    }

    $names  = $this->cfg->get('tables.*.name') ?: [];
    $tables = [];
    foreach ($names as $name) {
      // Skip built-in system tables (bdus_files, bdus_geodata, …) — they live
      // in bdus_cfg_tables for validation purposes but must not appear in the
      // user-facing config UI.
      // The files table is the exception: its custom fields are configured here.
      if (str_starts_with($name, 'bdus_') && !$this->isFilesTable($name)) continue;

      $tables[] = [
        'system'    => str_starts_with($name, 'bdus_'),
        'name'      => $name,
        'label'     => $this->cfg->get("tables.$name.label") ?? $name,
        // Always return a string so the frontend === '1' comparison is reliable
        // regardless of whether the config came from JSON ('0'/'1') or DB (bool).
        'is_plugin' => (bool)$this->cfg->get("tables.$name.is_plugin") ? '1' : '0',
        'is_view'   => (bool)$this->cfg->get("tables.$name.is_view"),
        'hidden'    => (bool)$this->cfg->get("tables.$name.hidden"),
      ];
    }

    $this->returnJson(['status' => 'success', 'tables' => $tables]);
  }

  /**
   * The char map presets: the built-in ones and the application's own.
   *
   * GET /api/config/char-maps
   *
   * Response: { status, system: { name: [{label, value}] }, custom: { name: list | map | string } }
   * `custom` is as written (and as saved), `system` is already expanded into buttons.
   */
  public function getCharMaps(): void
  {
    if (!$this->requireSuperAdmin()) return;
    $this->returnJson([
      'status' => 'success',
      'system' => \Config\CharPalette::systemMaps(),
      'custom' => (object) \Config\AppSettings::getCharMaps($this->db),
    ]);
  }

  /**
   * Empties the cache of one derived-image preset (the versions are rebuilt when
   * requested again). Independent of the saved configuration: an old or removed
   * preset can have leftovers too.
   */
  public function purgeImagePreset(): void
  {
    if (!$this->requireSuperAdmin()) return;
    $name = (string) ($this->get['name'] ?? '');
    if (!\Image\Presets::isValidName($name)) {
      $this->returnJson(['status' => 'error', 'code' => 'parameter_invalid']);
      return;
    }
    $failed  = 0;
    $removed = \Image\Derivative::purgePreset(PROJ_DIR, $name, $failed);
    if ($failed > 0) {
      // Never report success while stale versions are still being served.
      $this->log->error("preset cache purge '{$name}': {$failed} file(s) could not be removed (check permissions of " . PROJ_DIR . "cache/{$name})");
      $this->returnJson(['status' => 'error', 'code' => 'preset_cache_purge_failed', 'removed' => $removed, 'failed' => $failed]);
      return;
    }
    $this->returnJson(['status' => 'success', 'code' => 'ok_preset_cache_purged', 'removed' => $removed]);
  }

  /**
   * Replaces the application's own char map presets.
   *
   * PUT /api/config/char-maps   { custom: { name: list | map | string } }
   *
   * A map still used by a field may be changed or removed: the field then shows
   * the new characters, or no strip.
   */
  public function saveCharMaps(): void
  {
    if (!$this->requireSuperAdmin()) return;
    $custom = $this->post['custom'] ?? null;
    if (!is_array($custom)) {
      $this->returnJson(['status' => 'error', 'code' => 'parameter_invalid']);
      return;
    }
    try {
      $clean = \Config\CharPalette::validateCustom($custom);
    } catch (\InvalidArgumentException $e) {
      $this->returnJson(['status' => 'error', 'code' => 'invalid_char_maps', 'detail' => $e->getMessage()]);
      return;
    }
    if (!\Config\AppSettings::saveCharMaps($this->db, $clean)) {
      // M056 has not been applied yet
      $this->returnJson(['status' => 'error', 'code' => 'upgrade_required']);
      return;
    }
    $this->returnJson(['status' => 'success', 'code' => 'ok_cfg_data_updated', 'custom' => (object) $clean]);
  }

  /**
   * Returns app-level settings, user list, DB engines and available languages.
   *
   * GET ?obj=config_ctrl&method=getAppProperties
   *
   * Response: { status, main, users, db_engines, langs, status_options }
   */
  public function getAppProperties(): void
  {
    if (!\Auth\Authorization::can('super_admin')) {
      $this->returnJson(['status' => 'error', 'code' => 'not_enough_privilege']);
      return;
    }

    $users = [];
    try {
      $sys_manage = new Manage($this->db);
      // getBySQLSafe: tolerates M039/M040 columns not existing yet on this
      // app (migrations apply only after a successful login) — see
      // Manage::getBySQLSafe() and Login::authenticate() for the same reasoning.
      $rows = $sys_manage->getBySQLSafe('bdus_users', '1=1', [], Manage::USERS_LATE_COLUMNS);
      foreach ($rows as $u) {
        $u['verbose_privilege'] = \Auth\Authorization::privilege($u['privilege'], 1);
        $users[] = $u;
      }
    } catch (\Throwable $e) {
      // no users table in test / fresh install — return empty list
    }

    $appSettings = \Config\AppSettings::get($this->db);

    $this->returnJson([
      'status'         => 'success',
      'main'           => array_merge(
        $this->cfg->get('main') ?: [],
        [
          'color'                   => $appSettings['color'] ?? 'indigo',
          'allow_self_registration' => (bool) ($appSettings['allow_self_registration'] ?? false),
          'mail_configured'         => \Mail\Mailer::isConfigured(),
          'mcp'                     => \Config\AppSettings::getMcp($this->db),
          'cors_origins'            => \Config\AppSettings::getCorsOrigins($this->db),
          'accent_insensitive'      => \Config\AppSettings::getAccentInsensitive($this->db),
          // Every preset the application serves, the built-in `thumb` included even when nothing is
          // stored for it, each with who may be sent it and whether it is served
          'imagePresets'            => array_values(array_map(
            fn(array $p) => $p + ['access' => 'inherit', 'enabled' => true],
            \Image\Presets::resolve((array) ($this->cfg->get('main.imagePresets') ?? []))
          )),
        ]
      ),
      'users'          => $users,
      // array_values() re-indexes to 0-based so PHP encodes these as JSON arrays, not objects
      'db_engines'     => array_values(AvailableEngines::getList()),
      'status_options' => ['on', 'frozen', 'off'],
    ]);
  }

  /**
   * Returns full config for one table (or empty defaults for "add new").
   *
   * GET ?obj=config_ctrl&method=getTableConfig[&tb=TABLE_NAME]
   *
   * Response: { status, table, field_labels, available_plugins, available_tables }
   */
  public function getTableConfig(): void
  {
    if (!\Auth\Authorization::can('super_admin')) {
      $this->returnJson(['status' => 'error', 'code' => 'not_enough_privilege']);
      return;
    }

    $tb    = $this->get['tb'] ?? '';

    // Refuse to expose system tables through the config UI (the files table excepted).
    if ($tb && str_starts_with($tb, 'bdus_') && !$this->isFilesTable($tb)) {
      $this->returnJson(['status' => 'error', 'code' => 'not_found']);
      return;
    }

    $table = $tb ? ($this->cfg->get("tables.$tb") ?: []) : [];

    // Apply same defaults as the legacy table_properties() Twig method
    if (!isset($table['name']))    $table['name']    = '';
    if (!isset($table['preview'])) $table['preview'] = [''];
    if (!isset($table['plugin']))  $table['plugin']  = [''];
    if (!isset($table['link']))    $table['link']    = [['fld' => [[]]]];

    // Normalise is_plugin to '' (no) or '1' (yes) so the frontend <Select>
    // whose options are [{value:''}, {value:'1'}] always has a matching entry,
    // regardless of whether the config came from JSON ('0'/'1') or DB (bool).
    $table['is_plugin'] = ($table['is_plugin'] ?? false) ? '1' : '';

    // For a registered view: the live definition, read-only, for the UI.
    $table['is_view'] = (bool) ($table['is_view'] ?? false);
    $table['system']  = $tb !== '' && str_starts_with((string) $tb, 'bdus_');
    if ($this->isFilesTable($tb) && !empty($table['fields']) && is_array($table['fields'])) {
      // The interface locks the structure of the system fields (name, type, removal)
      foreach ($table['fields'] as $k => $f) {
        $table['fields'][$k]['system'] = isset($f['name']) && \File\Fields::isSystem((string) $f['name']);
      }
    }
    if ($table['is_view']) {
      foreach ((new \DB\Inspect($this->db))->listObjects() as $o) {
        if ($o['name'] === $tb) {
          $table['view_sql'] = $o['sql'];
          break;
        }
      }
    }

    // Enrich each link entry with the field labels of the linked table
    foreach ($table['link'] as &$link) {
      if (!empty($link['other_tb'])) {
        $link['other_fields'] = $this->cfg->get("tables.{$link['other_tb']}.fields.*.label") ?: [];
      }
    }
    unset($link);

    // Build field_labels as {fieldName: label} so JS gets a predictable associative object.
    // cfg->get("tables.$tb.fields.*.label") returns a numerically-keyed array which
    // JSON-encodes as an array — useless for dropdowns that need field names as values.
    $fieldLabels = ['id' => 'id'];
    if ($tb) {
      foreach ($this->cfg->get("tables.$tb.fields") ?: [] as $fld) {
        if (!empty($fld['name'])) {
          $fieldLabels[$fld['name']] = $fld['label'] ?? $fld['name'];
        }
      }
    }

    // fuzzy_date lives in the 'extra' JSON column (a real boolean once merged
    // back, not the '1'/'0' string is_plugin uses) — mngTables' wildcard filter
    // does a strict string comparison and would miss it, so check per-table
    // instead (same pattern as Chrono::timeline()).
    $fuzzyDateTables = [];
    foreach ($this->cfg->get('tables.*.name') ?: [] as $tbName) {
      if ($this->cfg->get("tables.{$tbName}.fuzzy_date")) {
        $fuzzyDateTables[] = $tbName;
      }
    }

    // available_plugins and available_tables: cfg->get returns {tableName: label} keyed
    // by table name — that's already the right format for option dropdowns in the frontend.
    $this->returnJson([
      'status'            => 'success',
      'table'             => $table,
      'field_labels'      => $fieldLabels,
      'available_plugins' => $this->cfg->get('tables.*.label', 'is_plugin', '1') ?: [],
      'available_tables'  => $this->cfg->get('tables.*.label') ?: [],
      'fuzzy_date_tables' => $fuzzyDateTables,
    ]);
  }

  /**
   * Returns the field meta-schema (fld_structure.json) with vocabulary names
   * and table names injected in place of the placeholder strings.
   *
   * GET ?obj=config_ctrl&method=getFldStructure
   *
   * Response: { status, structure: { ... } }
   */
  public function getFldStructure(): void
  {
    if (!\Auth\Authorization::can('super_admin')) {
      $this->returnJson(['status' => 'error', 'code' => 'not_enough_privilege']);
      return;
    }

    $this->returnJson(['status' => 'success', 'structure' => $this->buildFldStructure()]);
  }

  /**
   * Returns the config data for one field together with the field meta-schema.
   *
   * GET ?obj=config_ctrl&method=getFldConfig&tb=TABLE&fld=FIELD
   * (fld may be omitted for "add new" — returns empty field data)
   *
   * Response: { status, field, structure }
   */
  public function getFldConfig(): void
  {
    if (!\Auth\Authorization::can('super_admin')) {
      $this->returnJson(['status' => 'error', 'code' => 'not_enough_privilege']);
      return;
    }

    $tb  = $this->get['tb']  ?? '';
    $fld = $this->get['fld'] ?? '';

    $field = ($tb && $fld) ? ($this->cfg->get("tables.$tb.fields.$fld") ?: []) : [];

    $this->returnJson([
      'status'    => 'success',
      'field'     => $field,
      'structure' => $this->buildFldStructure(),
    ]);
  }

  /**
   * Returns the geoface layer list and the list of locally stored geo-files.
   *
   * GET ?obj=config_ctrl&method=getGeoFaceConfig
   *
   * Response: { status, layers: [...], local_files: [...] }
   */
  public function getGeoFaceConfig(): void
  {
    if (!\Auth\Authorization::can('super_admin')) {
      $this->returnJson(['status' => 'error', 'code' => 'not_enough_privilege']);
      return;
    }

    $layers = \Config\GeofaceConfig::getLayers($this->db);

    $localFiles = defined('PROJ_DIR')
      ? array_values(array_diff(\Bdus\Utils::dirContent(PROJ_DIR . 'geodata') ?: [], ['index.json']))
      : [];

    $this->returnJson([
      'status'      => 'success',
      'layers'      => $layers,
      'local_files' => $localFiles,
    ]);
  }

  /**
   * Runs the full DB↔config validation and returns a structured report.
   * This is the v5 equivalent of validate_app() which returns raw HTML.
   *
   * GET ?obj=config_ctrl&method=getValidationReport
   *
   * Response: { status, report: [{status, text, suggest?, fix?}] }
   */
  public function getValidationReport(): void
  {
    if (!\Auth\Authorization::can('super_admin')) {
      $this->returnJson(['status' => 'error', 'code' => 'not_enough_privilege']);
      return;
    }

    try {
      $validate = new Validate($this->db, $this->cfg);
      $this->returnJson(['status' => 'success', 'report' => $validate->all()]);
    } catch (\Throwable $e) {
      $this->log->error($e);
      $this->returnJson(['status' => 'error', 'code' => 'error_validation', 'detail' => $e->getMessage()]);
    }
  }

  // ── Relations (dedicated panel) ──────────────────────────────────────────

  /**
   * Returns all FK relations with table labels.
   *
   * GET /api/config/relations
   *
   * Response: { status, code, data: [
   *   { id, from_tb, from_col, from_label, to_tb, to_col, to_label, on_delete, on_update }
   * ]}
   */
  public function getRelations(): void
  {
    if (!$this->requireSuperAdmin()) return;

    try {
      $rows = $this->db->query(
        'SELECT r.id, r.from_tb, r.from_col, r.to_tb, r.to_col,
                r.on_delete, r.on_update,
                tf.label AS from_label, tt.label AS to_label
           FROM bdus_cfg_relations r
      LEFT JOIN bdus_cfg_tables tf ON tf.name = r.from_tb
      LEFT JOIN bdus_cfg_tables tt ON tt.name = r.to_tb
          ORDER BY r.from_tb ASC, r.from_col ASC',
        [],
        'read'
      ) ?: [];

      $data = array_map(static function ($r) {
        return [
          'id'         => (int) $r['id'],
          'from_tb'    => $r['from_tb'],
          'from_col'   => $r['from_col'],
          'from_label' => $r['from_label'] ?? $r['from_tb'],
          'to_tb'      => $r['to_tb'],
          'to_col'     => $r['to_col'],
          'to_label'   => $r['to_label']   ?? $r['to_tb'],
          'on_delete'  => $r['on_delete']  ?? 'RESTRICT',
          'on_update'  => $r['on_update']  ?? 'CASCADE',
        ];
      }, $rows);

      $this->returnJson(['status' => 'success', 'code' => 'relations', 'data' => $data]);
    } catch (\Throwable $e) {
      $this->log->error($e);
      $this->returnJson(['status' => 'error', 'code' => 'db_error', 'detail' => $e->getMessage()]);
    }
  }

  /**
   * Creates or updates a single FK relation and applies it to the database.
   *
   * POST /api/config/relations          → create
   * PUT  /api/config/relations/{id}     → update (only to_tb, to_col, on_delete, on_update)
   *
   * Body: { from_tb, from_col, to_tb, to_col, on_delete?, on_update? }
   *
   * Self-referential relations (from_tb === to_tb) are allowed; their
   * on_delete is forced to RESTRICT and on_update to CASCADE.
   *
   * Response (create/update, no orphans):
   *   { status: 'success', code: 'relation_saved', id }
   * Response (create/update, orphans found — config saved, FK NOT applied to DB):
   *   { status: 'warning', code: 'relation_saved_orphans_found', id, orphans: N }
   */
  public function saveRelation(): void
  {
    if (!$this->requireSuperAdmin()) return;

    $id = isset($this->get['id']) ? (int) $this->get['id'] : null;

    // A foreign key can neither start from nor point to a view.
    if ($this->rejectIfView(trim($this->post['from_tb'] ?? ''))
        || $this->rejectIfView(trim($this->post['to_tb'] ?? ''))) {
      return;
    }

    try {
      // Validation, config row, FK constraint and auto-index live in
      // \Config\Relations so the DBML import applies the very same rules.
      $this->returnJson(\Config\Relations::save(
        $this->db,
        $this->cfg,
        $id,
        trim($this->post['from_tb']  ?? ''),
        trim($this->post['from_col'] ?? ''),
        trim($this->post['to_tb']    ?? ''),
        trim($this->post['to_col']   ?? ''),
        trim($this->post['on_delete'] ?? 'RESTRICT'),
        trim($this->post['on_update'] ?? 'CASCADE')
      ));
    } catch (\Throwable $e) {
      $this->log->error($e);
      $this->returnJson(['status' => 'error', 'code' => 'db_error', 'detail' => $e->getMessage()]);
    }
  }

  /**
   * Deletes a relation by id and drops the corresponding FK constraint from the DB.
   *
   * DELETE /api/config/relations/{id}
   * Response: { status, code }
   */
  public function deleteRelation(): void
  {
    if (!$this->requireSuperAdmin()) return;

    $id = (int) ($this->get['id'] ?? 0);
    if (!$id) {
      $this->returnJson(['status' => 'error', 'code' => 'parameter_missing']);
      return;
    }

    try {
      $row = $this->db->query(
        'SELECT from_tb, from_col FROM bdus_cfg_relations WHERE id=?',
        [$id], 'read'
      );
      if (empty($row)) {
        $this->returnJson(['status' => 'error', 'code' => 'not_found']);
        return;
      }

      $fromTb  = $row[0]['from_tb'];
      $fromCol = $row[0]['from_col'];
      $alter   = new \DB\Alter($this->db);

      // Drop FK and its auto-index from the database.
      $alter->dropForeignKey($fromTb, $fromCol);
      $alter->dropIndex($fromTb, "idx_{$fromTb}_{$fromCol}");

      // Remove auto-index entry from bdus_cfg_indexes.
      $this->db->query(
        'DELETE FROM bdus_cfg_indexes WHERE tb=? AND name=?',
        [$fromTb, "idx_{$fromTb}_{$fromCol}"],
        'affected'
      );

      $affected = $this->db->query(
        'DELETE FROM bdus_cfg_relations WHERE id=?',
        [$id], 'affected'
      );

      if ($affected > 0) {
        $this->returnJson(['status' => 'success', 'code' => 'relation_deleted']);
      } else {
        $this->returnJson(['status' => 'error', 'code' => 'not_found']);
      }
    } catch (\Throwable $e) {
      $this->log->error($e);
      $this->returnJson(['status' => 'error', 'code' => 'db_error', 'detail' => $e->getMessage()]);
    }
  }

  /**
   * Applies all FK constraints and indexes defined in bdus_cfg_relations and
   * bdus_cfg_indexes to the current database. Useful after a v4 migration or
   * after manually cleaning up orphan records.
   *
   * POST /api/config/apply-constraints
   *
   * Response: { status, applied: N, skipped: N, errors: [{from_tb, from_col, reason}] }
   */
  public function applyAllConstraints(): void
  {
    if (!$this->requireSuperAdmin()) return;

    $alter   = new \DB\Alter($this->db);
    $applied = 0;
    $skipped = 0;
    $errors  = [];

    try {
      // FK constraints from bdus_cfg_relations.
      $relations = $this->db->query(
        'SELECT from_tb, from_col, to_tb, to_col, on_delete, on_update FROM bdus_cfg_relations',
        [], 'read'
      ) ?: [];

      $inspect = new \DB\Inspect($this->db);
      foreach ($relations as $r) {
        if ($inspect->isView($r['from_tb']) || $inspect->isView($r['to_tb'])) {
          $skipped++;
          $errors[] = ['from_tb' => $r['from_tb'], 'from_col' => $r['from_col'], 'reason' => 'view_not_alterable'];
          continue;
        }
        $orphans = $alter->checkOrphans($r['from_tb'], $r['from_col'], $r['to_tb'], $r['to_col']);
        if ($orphans > 0) {
          $skipped++;
          $errors[] = [
            'from_tb'  => $r['from_tb'],
            'from_col' => $r['from_col'],
            'reason'   => "orphans_found:{$orphans}",
          ];
          continue;
        }
        try {
          $alter->addForeignKey(
            $r['from_tb'], $r['from_col'],
            $r['to_tb'],   $r['to_col'],
            $r['on_delete'] ?? 'RESTRICT',
            $r['on_update'] ?? 'CASCADE'
          );
          $this->saveAutoIndex($r['from_tb'], $r['from_col'], $alter);
          $applied++;
        } catch (\Throwable $e) {
          $skipped++;
          $errors[] = [
            'from_tb'  => $r['from_tb'],
            'from_col' => $r['from_col'],
            'reason'   => $e->getMessage(),
          ];
        }
      }

      // Explicit indexes from bdus_cfg_indexes (skip auto-index entries).
      $indexes = $this->db->query(
        "SELECT tb, name, columns, is_unique FROM bdus_cfg_indexes WHERE name NOT LIKE 'idx_%_%'",
        [], 'read'
      ) ?: [];

      foreach ($indexes as $idx) {
        $cols = json_decode($idx['columns'], true) ?: [];
        try {
          $alter->createIndex($idx['tb'], $idx['name'], $cols, (bool)$idx['is_unique']);
          $applied++;
        } catch (\Throwable $e) {
          $skipped++;
          $errors[] = ['from_tb' => $idx['tb'], 'from_col' => $idx['name'], 'reason' => $e->getMessage()];
        }
      }

      $this->returnJson([
        'status'  => empty($errors) ? 'success' : 'warning',
        'code'    => 'constraints_applied',
        'applied' => $applied,
        'skipped' => $skipped,
        'errors'  => $errors,
      ]);
    } catch (\Throwable $e) {
      $this->log->error($e);
      $this->returnJson(['status' => 'error', 'code' => 'db_error', 'detail' => $e->getMessage()]);
    }
  }

  // ── Indexes ───────────────────────────────────────────────────────────────

  /**
   * Returns all user-defined indexes for a table (excludes auto-generated FK indexes).
   *
   * GET /api/config/table/{tb}/indexes
   *
   * Response: { status, data: [{id, tb, name, columns[], unique}] }
   */
  public function getIndexes(): void
  {
    if (!$this->requireSuperAdmin()) return;

    $tb = $this->get['tb'] ?? '';
    if (!$tb) {
      $this->returnJson(['status' => 'error', 'code' => 'parameter_missing']);
      return;
    }

    try {
      $rows = $this->db->query(
        "SELECT id, tb, name, columns, is_unique FROM bdus_cfg_indexes WHERE tb=? ORDER BY name ASC",
        [$tb], 'read'
      ) ?: [];

      $data = array_map(static function ($r) {
        return [
          'id'      => (int) $r['id'],
          'tb'      => $r['tb'],
          'name'    => $r['name'],
          'columns' => json_decode($r['columns'], true) ?: [],
          'is_unique' => (bool) $r['is_unique'],
        ];
      }, $rows);

      $this->returnJson(['status' => 'success', 'data' => $data]);
    } catch (\Throwable $e) {
      $this->log->error($e);
      $this->returnJson(['status' => 'error', 'code' => 'db_error', 'detail' => $e->getMessage()]);
    }
  }

  /**
   * Creates a new user-defined index.
   *
   * POST /api/config/table/{tb}/indexes
   *
   * Body: { name, columns: [col1, col2, …], unique?: bool }
   * Response: { status, code, id }
   */
  public function saveIndex(): void
  {
    if (!$this->requireSuperAdmin()) return;

    $tb      = $this->get['tb'] ?? '';
    if ($this->rejectIfView($tb)) return;
    $name    = trim($this->post['name']    ?? '');
    $columns = $this->post['columns'] ?? [];
    $unique  = !empty($this->post['is_unique']) ? 1 : 0;

    if (!$tb || !$name || empty($columns)) {
      $this->returnJson(['status' => 'error', 'code' => 'parameter_missing']);
      return;
    }

    $columns = array_values(array_filter(array_map('trim', (array) $columns)));
    if (empty($columns)) {
      $this->returnJson(['status' => 'error', 'code' => 'parameter_missing']);
      return;
    }

    try {
      // Reject duplicate name for this table.
      $dup = $this->db->query(
        'SELECT id FROM bdus_cfg_indexes WHERE tb=? AND name=?',
        [$tb, $name], 'read'
      );
      if (!empty($dup)) {
        $this->returnJson(['status' => 'error', 'code' => 'index_already_exists']);
        return;
      }

      $alter = new \DB\Alter($this->db);
      $alter->createIndex($tb, $name, $columns, (bool)$unique);

      $newId = (int) $this->db->query(
        'INSERT INTO bdus_cfg_indexes (tb, name, columns, is_unique) VALUES (?,?,?,?)',
        [$tb, $name, json_encode($columns, JSON_UNESCAPED_UNICODE), $unique],
        'id'
      );

      $this->returnJson(['status' => 'success', 'code' => 'index_saved', 'id' => $newId]);
    } catch (\Throwable $e) {
      $this->log->error($e);
      $this->returnJson(['status' => 'error', 'code' => 'db_error', 'detail' => $e->getMessage()]);
    }
  }

  /**
   * Deletes a user-defined index by id.
   *
   * DELETE /api/config/table/{tb}/indexes/{id}
   * Response: { status, code }
   */
  public function deleteIndex(): void
  {
    if (!$this->requireSuperAdmin()) return;

    $tb = $this->get['tb'] ?? '';
    $id = (int)($this->get['id'] ?? 0);

    if (!$tb || !$id) {
      $this->returnJson(['status' => 'error', 'code' => 'parameter_missing']);
      return;
    }

    try {
      $row = $this->db->query(
        'SELECT name FROM bdus_cfg_indexes WHERE id=? AND tb=?',
        [$id, $tb], 'read'
      );
      if (empty($row)) {
        $this->returnJson(['status' => 'error', 'code' => 'not_found']);
        return;
      }

      $name  = $row[0]['name'];
      $alter = new \DB\Alter($this->db);
      $alter->dropIndex($tb, $name);

      $this->db->query('DELETE FROM bdus_cfg_indexes WHERE id=?', [$id], 'affected');

      $this->returnJson(['status' => 'success', 'code' => 'index_deleted']);
    } catch (\Throwable $e) {
      $this->log->error($e);
      $this->returnJson(['status' => 'error', 'code' => 'db_error', 'detail' => $e->getMessage()]);
    }
  }

  // ── Private helpers ───────────────────────────────────────────────────────

  /**
   * Creates the auto-index for a FK column (idx_{tb}_{col}) and records it
   * in bdus_cfg_indexes if not already present.
   */
  private function saveAutoIndex(string $tb, string $col, \DB\Alter $alter): void
  {
    \Config\Relations::saveAutoIndex($this->db, $tb, $col, $alter);
  }

  /**
   * Builds the field meta-schema array from fld_structure.json,
   * injecting live vocabulary names and configured table names.
   */
  private function buildFldStructure(): array
  {
    $allVoc = [];
    try {
      $sys_manage = new Manage($this->db);
      $rows = $sys_manage->getBySQL('bdus_vocabularies', '1=1 GROUP BY voc', [], ['voc']);
      $allVoc = array_column($rows, 'voc');
    } catch (\Throwable $e) {
      // no vocabularies table (fresh install / test env) — leave list empty
    }

    $tableNames = array_values($this->cfg->get('tables.*.name') ?: []);

    // Scan per-app widget files so the dropdown stays in sync automatically.
    $widgetNames = [];
    $widgetDir   = defined('PROJ_DIR') ? PROJ_DIR . 'widgets/' : null;
    if ($widgetDir && is_dir($widgetDir)) {
      foreach (glob($widgetDir . '*.js') as $file) {
        $name = pathinfo($file, PATHINFO_FILENAME);
        if (preg_match('/^[a-z0-9\-]+$/', $name)) {
          $widgetNames[] = $name;
        }
      }
      sort($widgetNames);
    }

    $raw = file_get_contents(__DIR__ . '/fld_structure.json');
    $raw = str_replace(
      [
        'list-of-system-defined-vocabularies-here',
        'list-of-available-tables-here',
        'list-of-available-widgets-here',
        'list-of-char-maps-here',
      ],
      [
        implode('","', $allVoc),
        implode('","', $tableNames),
        implode('","', $widgetNames),
        implode('","', array_merge(
          array_keys(\Config\CharPalette::PRESETS),
          array_keys(\Config\AppSettings::getCharMaps($this->db))
        )),
      ],
      $raw
    );

    $structure = json_decode($raw, true) ?? [];

    // The groups a `user` field can be limited to: {value: id, label: name}.
    try {
      $groups = $this->db->query('SELECT id, name FROM bdus_groups ORDER BY name', [], 'read') ?: [];
    } catch (\Throwable $e) {
      $groups = [];   // before the groups migration
    }
    $structure['user_group']['values'] = array_map(
      fn($g) => ['value' => (string) $g['id'], 'label' => $g['name']],
      $groups
    );

    return $structure;
  }

  /**
   * Recursively trims string values and removes null/empty elements from an array.
   */
  private function filterPost(array $arr, ?callable $callback = null): array
  {
    foreach ($arr as &$a) {
      $a = is_array($a) ? $this->filterPost($a, $callback) : trim($a);
    }
    return is_callable($callback) ? array_filter($arr, $callback) : array_filter($arr);
  }

  // ── DBML import / export ──────────────────────────────────────────────────

  /**
   * GET /api/config/dbml
   * Exports the current app configuration as an annotated DBML string.
   * Triggers a file download in the browser.
   */
  public function dbml_export(): void
  {
    if (!$this->requireSuperAdmin()) return;

    try {
      $allTables = $this->cfg->get('tables') ?? [];
      $tables    = array_filter($allTables, fn($n) => !str_starts_with($n, 'bdus_'), ARRAY_FILTER_USE_KEY);
      $vocRows  = $this->db->query(
        "SELECT voc, def, sort FROM bdus_vocabularies ORDER BY voc, sort",
        [],
        'read'
      ) ?: [];

      $relations = $this->db->query(
        "SELECT from_tb, from_col, to_tb, to_col, on_delete, on_update FROM bdus_cfg_relations ORDER BY id",
        [],
        'read'
      ) ?: [];

      $appName = $this->cfg->get('main.name') ?? '';
      $exporter = new \Bdus\DbmlExporter();
      $dbml     = $exporter->export($tables, $vocRows, $appName, $relations);

      $filename = preg_replace('/[^a-z0-9_-]/i', '_', $appName ?: 'export') . '.dbml';

      header('Content-Type: text/plain; charset=utf-8');
      header("Content-Disposition: attachment; filename=\"$filename\"");
      header('Content-Length: ' . strlen($dbml));
      echo $dbml;
      exit;
    } catch (\Throwable $e) {
      $this->log->error($e);
      $this->returnJson(['status' => 'error', 'code' => 'dbml_export_error']);
    }
  }

  /**
   * POST /api/config/dbml/preview
   * Parses the submitted DBML and returns a validation preview without writing anything.
   * Body: { dbml: "<dbml string>" }
   */
  public function dbml_preview(): void
  {
    if (!$this->requireSuperAdmin()) return;

    $dbmlText = $this->post['dbml'] ?? '';
    if (trim($dbmlText) === '') {
      $this->returnJson(['status' => 'error', 'code' => 'dbml_empty']);
      return;
    }

    try {
      $parser   = new \Bdus\DbmlParser();
      $importer = new \Bdus\DbmlImporter();
      $parsed   = $parser->parse($dbmlText);
      $preview  = $importer->preview($parsed, $this->cfg, $this->db);

      $this->returnJson(['status' => 'success', 'code' => 'ok', 'preview' => $preview]);
    } catch (\Throwable $e) {
      $this->log->error($e);
      $this->returnJson(['status' => 'error', 'code' => 'dbml_parse_error']);
    }
  }

  /**
   * POST /api/config/dbml/apply
   * Parses the DBML, validates it, and creates all tables with no hard errors.
   * Body: { dbml: "<dbml string>" }
   */
  public function dbml_apply(): void
  {
    if (!$this->requireSuperAdmin()) return;

    $dbmlText = $this->post['dbml'] ?? '';
    if (trim($dbmlText) === '') {
      $this->returnJson(['status' => 'error', 'code' => 'dbml_empty']);
      return;
    }

    try {
      $parser   = new \Bdus\DbmlParser();
      $importer = new \Bdus\DbmlImporter();
      $parsed   = $parser->parse($dbmlText);
      $result = $importer->apply($parsed, $this->cfg, $this->db);
      $this->returnJson(['status' => 'success', 'code' => 'ok', 'result' => $result]);
    } catch (\Throwable $e) {
      $this->log->error($e);
      $this->returnJson(['status' => 'error', 'code' => 'dbml_apply_error']);
    }
  }
}
