---
title: Database layer
---

# Database layer

BraDypUS supports three SQL engines (SQLite, MySQL, PostgreSQL) through a
unified PDO-based abstraction. This page documents the DB layer classes and
the system tables they manage.

---

## Supported engines

| Engine | Driver | Use case |
|---|---|---|
| SQLite | `pdo_sqlite` | Default for new installs, single-file, zero-config |
| MySQL / MariaDB | `pdo_mysql` | Shared hosting, larger deployments |
| PostgreSQL | `pdo_pgsql` | Production deployments requiring ACID guarantees |

The engine is configured in `projects/{app}/config.json`:

```json
{
  "name": "myapp",
  "db_engine": "sqlite"
}
```

`db_engine` is required for non-SQLite apps; a legacy app without it is
auto-detected from `projects/{app}/db/bdus.sqlite` and the file is updated once.
For SQLite the DB file is always at `projects/{app}/db/bdus.sqlite`.
For MySQL / PostgreSQL the connection parameters (`db_host`, `db_name`,
`db_username`, `db_password`, optional `db_port`) are also in `config.json`.

---

## `DB\DB` — PDO wrapper

`DB` (implementing `DB\DBInterface`) is the central class every controller and
lib class uses for all database access. It is built once per request by
`Bdus\App` and injected into controllers. It wraps PDO with:

- Automatic engine detection and DSN construction.
- `ERRMODE_EXCEPTION` — all errors throw `DBException`.
- `EMULATE_PREPARES = false` — native prepared statements only.
- SQLite-specific pragmas: `PRAGMA encoding = "UTF-8"` and
  `PRAGMA foreign_keys = ON` on every connection.
- Monolog logging of all query errors.

### `query()` — the universal method

```php
$db->query(string $sql, array $params = [], string $type = null): mixed
```

| `$type` value | Return value |
|---|---|
| `'read'` (default) | `array` of associative rows |
| `'boolean'` | `true` \| `false` |
| `'id'` | last insert ID (string) |
| `'affected'` | row count (int) |
| integer (0, 1, …) | value of column N from the first row |

A fourth argument, `$fetch_style`, returns numeric instead of associative rows
when `true`.

All user-supplied values go through prepared statement binding — never
string-concatenated into SQL.

### Other methods

```php
$db->exec(string $sql): bool            // raw DDL (no params)
$db->execInTransaction(string $sql): bool  // DDL wrapped in a transaction
$db->beginTransaction(): void
$db->commit(): void
$db->rollBack(): void
$db->getEngine(): string                // 'sqlite' | 'mysql' | 'pgsql'
$db->getApp(): string                   // application name
$db->hasSpatialExtension(): bool        // checks ST_GeomFromText support
```

### Nested transactions

`beginTransaction()` inside an open transaction joins it instead of failing, so
a caller can wrap several writes that each open their own transaction
(`Record\Persist`) into one all-or-nothing unit:

- an inner `commit()` decides nothing: the outer one does;
- an inner `rollBack()` dooms the outer transaction, which stays open until its
  own `rollBack()`; an outer `commit()` of a doomed transaction rolls back and
  throws `RuntimeException`.

Code that never nests behaves exactly as before.

### `saveSnapshot()` — versioning

Before every write operation `Record\Persist` calls `DB::saveSnapshot()`:

```php
$db->saveSnapshot(
    tb: 'sites',
    id: 42,
    content: ['core' => [...], 'plugins' => [...]],
    operation: 'update'  // 'create' | 'update' | 'delete' | 'restore'
);
```

This inserts a row into `bdus_versions` with the full record state as JSON,
enabling unlimited undo / diff history.

Writes that change many records outside `Record\Persist` (find and replace, database actions)
read them with `Record\Snapshot::read()` and save each version in strict mode, inside the same
transaction as the write.

`tb` is the name of the table **as the request addressed it**, and `content` holds
the columns that table has: for a record edited through a registered
[view](/guide/setup/views), `bdus_versions.tb` is the view name and the snapshot
contains only the view's columns. History is therefore per name, not per base table.

---

## `DB\Inspect` — Schema introspection

`Inspect` dispatches to an engine-specific implementation and exposes a
uniform interface for reading the live schema:

```php
$inspect = new \DB\Inspect($db);
$inspect->tableColumns('sites');        // column names / definitions of the table
$inspect->tableExists('bdus_users');    // bool
$inspect->getAllTables();               // base table names (views excluded)
```

Engine implementations: `DB\Inspect\Mysql`, `DB\Inspect\Postgres`,
`DB\Inspect\Sqlite`.

### Tables and views

`Inspect` treats tables and views the same way on every engine, and can tell them apart
(<Badge type="tip" text="v5.17.0" />):

| Method | Result |
|---|---|
| `tableExists($tb)` | true for a table **or a view** (SQLite and MySQL used to differ; MySQL now filters on the current schema) |
| `isView($tb)` | true for a view (materialised views excluded) |
| `getAllTables()` | **base tables only**, on all engines |
| `tableColumns($tb)` | columns of a table or view |
| `listObjects()` | every table and view with `columns` (`fld`, `type`, `pk`), `sql` (views), `view_writable` (`none` / `probe` / `trigger`), `has_id`, `has_creator`. `bdus_*`, `sqlite_*` and SQLite virtual/shadow tables are left out |
| `foreignKeys($tb)` | single-column FOREIGN KEYs as the database declares them (`from_col`, `to_tb`, `to_col`, `on_delete`, `on_update`) |

`view_writable` is a probe, not a promise: SQLite = `trigger` if an `INSTEAD OF` trigger exists,
PostgreSQL = `trigger` or, if `information_schema.views` says updatable, `probe`, MariaDB/MySQL =
`probe` when `IS_UPDATABLE = 'YES'`. The user guide is [Database objects](/guide/setup/database-objects)
and [SQL views as tables](/guide/setup/views).

What the rest of the code does with it:

- **`Config\Activate`** registers a table or view from `listObjects()` (configuration only, no DDL):
  `analyse()` is the dry run, `activate()` writes. A view is flagged `is_view` and `view_writable`
  in the table's `extra` JSON, which `save_tb_data` preserves server-side.
- **`Config::rejectIfView()`** answers `view_not_alterable` for add/rename/delete field, rename,
  indexes, relations on either side and the system plugins. `DELETE /api/config/table/{tb}` on a view
  only removes its configuration (a view is never dropped by BraDypUS).
- **Writes.** `Record\Persist` refuses a read-only view (`ViewReadOnlyException` → `view_read_only`);
  `Auth\Authorization::setReadOnlyTables()` (set by the `Dispatcher`) makes `can()` say no for
  create/update/delete on it. On **SQLite**, `PDO::lastInsertId()` is stale after an INSERT through a
  view with an `INSTEAD OF` trigger, so `Persist` reads the new id with `MAX(id)` inside the same
  write transaction; PostgreSQL and MariaDB return the right id (`ViewInsertIdEngineTest`).
- **`DB\Validate\DbCfgAlign::cfgViewFlags()`** reports a view that became a table (or the reverse),
  lost its `id`, or whose writability changed.
- **Migrations.** Migrations never recreate a view. `Migrate::run()` drops the SQL views (SQLite only)
  just when called with `$dropLegacyViews = true`, which only `Upgrade::runMajor` does, for the v4
  leftovers. A migration that alters a base table (`ALTER TABLE … DROP/RENAME COLUMN`) can still break
  a view that references the column.

### Table life cycle

A table can be **deactivated** (`extra.active = false` in `bdus_cfg_tables`): `Config\LoadFromDB::tables()`
leaves it out, so every reader, and the relation guard that skips relations to an unknown table, see a
table that does not exist, while its configuration (fields, relations, templates) stays in the
database. `LoadFromDB::inactiveTables()` lists them; `ToDB::setActive()` flips the flag.
`DELETE /api/config/table/{tb}?keep_data=1` removes only the configuration (no `DROP`, FKs kept);
without it the table is dropped, and its `bdus_cfg_indexes` records with it (the physical indexes go with
`DROP TABLE`). A table whose plugins are on cannot be deactivated (`table_not_deactivable`); a plugin can,
and `Activate::parentIsOff()` refuses to switch it back on while its parent is off (`parent_table_inactive`).
A drop is refused while the table is in the configuration (`table_active`), while plugin tables are still configured on it (`table_has_plugins`) and for `bdus_*` names. `POST /api/config/validation/fix` only touches `bdus_*` tables and never drops a whole table.
Things that name a table without being part of its configuration (saved queries, charts, group rules)
are not touched and simply stop working while it is off.

---

## `DB\Alter` — Schema modification

`Alter` dispatches to engine-specific DDL for safe schema changes on
**user-defined tables** (for system tables, use `DB\System\Manage`).

### Column and table operations

```php
$alter = new \DB\Alter($db);
$alter->addFld('sites', 'notes', 'TEXT');
$alter->renameFld('sites', 'notes', 'description', 'TEXT');
$alter->dropFld('sites', 'description');
$alter->createMinimalTable('measurements', false);   // regular table
$alter->createMinimalTable('myplugin', true, 'sites'); // plugin + FK
$alter->dropTable('measurements');
$alter->renameTable('measurements', 'measures');
```

::: info SQLite recreation
SQLite does not support `DROP COLUMN`, `ADD CONSTRAINT`, or `DROP
CONSTRAINT` on existing tables. `DB\Alter\Sqlite` implements these
operations via the **copy-and-rename** pattern: a temporary table with
the desired schema is created, data is copied, the original is dropped,
and the temporary table is renamed. `PRAGMA foreign_keys = OFF` is set
for the duration.
:::

### FK constraint operations

Added in v5 to enforce at database level the relationships defined in
the application configuration.

```php
// Check for orphans before applying (returns count of violating rows)
$n = $alter->checkOrphans('sites', 'period_id', 'periods', 'id');

// Add FK: sites.period_id → periods.id ON DELETE RESTRICT ON UPDATE CASCADE
$alter->addForeignKey('sites', 'period_id', 'periods', 'id', 'RESTRICT', 'CASCADE');

// Query / remove
$alter->hasForeignKey('sites', 'period_id');   // bool
$alter->dropForeignKey('sites', 'period_id');
```

Supported `ON DELETE` / `ON UPDATE` policies: `CASCADE`, `RESTRICT`,
`SET NULL`, `NO ACTION`.

Self-referential FKs (`from_tb === to_tb`) are allowed; by convention
`on_delete` is forced to `RESTRICT` and `on_update` to `CASCADE`.

**Plugin tables** created via `createMinimalTable($tb, true, $pluginOf)`
automatically receive `FOREIGN KEY (id_link) REFERENCES {pluginOf}(id)
ON DELETE RESTRICT`.

### Index operations

```php
$alter->createIndex('sites', 'idx_sites_period', ['period_id'], false);  // B-tree
$alter->createIndex('sites', 'idx_sites_name_uniq', ['name'], true);     // UNIQUE
$alter->createIndex('sites', 'idx_sites_multi', ['period_id', 'type']);  // composite
$alter->dropIndex('sites', 'idx_sites_period');
```

All methods are **idempotent**: `createIndex` uses `IF NOT EXISTS`
(MySQL equivalent handled separately); `dropIndex` is a no-op if the
index is absent.

Engine implementations: `DB\Alter\Mysql`, `DB\Alter\Postgres`,
`DB\Alter\Sqlite`.

---

## `DB\System\Manage` — System table CRUD

`Manage` is the high-level CRUD layer for `bdus_*` system tables.
It knows the schema of every system table (from JSON descriptors in
`lib/DB/System/Structure/`) and can create them on demand.

### System tables

```
bdus_api_keys          — API keys (SHA-256 hashes; `revoked_at` final, `disabled_at` reversible, `privilege`, `group_id`, `user_id`, `read_only`)
bdus_cfg_app           — App-level config properties
bdus_cfg_fields        — Field configurations
bdus_cfg_geoface       — GeoFace / map layer config
bdus_cfg_indexes       — User-defined DB indexes (name, columns, unique)
bdus_cfg_relations     — FK relations: from_tb.from_col → to_tb.to_col
bdus_cfg_tables        — Table configurations
bdus_cfg_templates     — Print templates (JSON, one row per table + name)
bdus_assemblage_analyses — Saved assemblage analyses
bdus_charts            — User-defined charts
bdus_db_actions        — Database functions registered as actions (fn, tb, scope, min_level, params JSON, max_records, timeout_s)
bdus_db_action_log     — One row per run of an action, failed ones included
bdus_dashboard_blocks  — Blocks of the home page, per project / group / user (type, JSON config, position, lock_mode; one `override` row per user holds hidden blocks and own order)
bdus_file_links        — File ↔ record associations
bdus_files             — Uploaded file metadata (integer id = internal key; uuid = disk name and URLs; public flag)
bdus_group_rules       — Per-group, per-table CRUD grants (optional JSON row filter, optional `enforce` map of accepted values)
bdus_lap_drawings      — Original data of each imported LAP drawing (compressed), per table, attached to a record or waiting (unique `table_name`, `uid`)
bdus_mcp_prompts       — Prompt templates offered to MCP clients (name, title, description, arguments JSON, template, sort)
bdus_groups            — User groups (optional JSON `attrs`, read by rules as `$GROUP.<key>`)
bdus_table_locks       — Row subsets frozen against update/delete
bdus_geodata           — Geospatial features (WKT)
bdus_log               — Error / info log entries (written by LogDBHandler)
bdus_migrations        — Applied migration tracking
bdus_queries           — Saved search queries
bdus_rs                — Stratigraphic relation pairs (first/second = INTEGER record ids)
bdus_userlinks         — Manual cross-record links
bdus_users             — User accounts
bdus_user_groups       — User ↔ group membership
bdus_versions          — Record version snapshots
bdus_vocabularies      — Controlled vocabulary items
bdus_zotero_libs       — Zotero libraries configured for the app
bdus_zotero_links      — Record ↔ Zotero item links
```

### CRUD interface

```php
$mgr = new Manage($db);

// Create
$id = $mgr->addRow('bdus_vocabularies', [
    'tb' => 'sites', 'key' => 'category', 'value' => 'Settlement'
]);

// Read
$row  = $mgr->getById('bdus_users', 5);
$rows = $mgr->getBySQL('bdus_users', 'privilege <= ?', [30]);

// Update
$mgr->editRow('bdus_users', 5, ['oauth_sub' => '0000-0002-1825-0097']);

// Delete
$mgr->deleteRow('bdus_vocabularies', 12);

// Create table if not exists (idempotent)
$mgr->createTable('bdus_charts');
```

### Cross-engine schema helpers

These methods work identically on SQLite, MySQL, and PostgreSQL. Use them
instead of engine-specific catalog queries (`sqlite_master`, `PRAGMA`, etc.):

```php
$mgr->tableExists('bdus_cfg_relations');          // bool
$mgr->columnExists('bdus_users', 'oauth_sub');    // bool
$mgr->indexExistsPublic('bdus_users', 'users_email_idx'); // bool
$mgr->createIndex('bdus_geodata', 'geo_idx', ['table_link', 'id_link']); // idempotent
$mgr->addForeignKey('bdus_charts', 'charts_user_fk', 'user_id', 'bdus_users', 'id', 'CASCADE'); // idempotent
```

`addForeignKey` is idempotent: if the constraint already exists it is silently
skipped. On MySQL, `createIndex` automatically adds a prefix length `(191)`
to TEXT columns (required by the InnoDB key-length limit).

> **Engine rule:** never query `sqlite_master`, use `PRAGMA`, write
> `INSERT OR IGNORE`, or call `last_insert_rowid()` outside of an explicit
> `if ($db->getEngine() === 'sqlite')` guard. Use `$db->query($sql, $params, 'id')`
> to retrieve the last inserted ID on any engine.

---

## `DB\System\CreateApp` — New application wizard

`CreateApp` orchestrates the complete bootstrap for a new application:

1. Creates the SQLite DB file (or connects to the MySQL/PG DB).
2. Creates all `bdus_*` system tables via `Manage::createTable()`.
3. Creates the admin user in `bdus_users`.
4. Seeds `config.json` with the connection data and app name.
5. Creates the required directory structure under `projects/{app}/`.

Called by `Bdus\Controllers\NewApp::create()`.

---

## `DB\Export` — Data export

`DB\Export\Export` orchestrates export of record sets. Delegated to:

| Class | Output |
|---|---|
| `DB\Export\CSV` | Comma-separated values |
| `DB\Export\JSON` | JSON array |
| `DB\Export\XLSX` | Excel workbook (via PhpSpreadsheet) |

Called by `Bdus\Controllers\Record::exportRecords()`. The accepted formats are
listed in `DB\Export\Export::FORMATS`.

---

## `DB\Validate` — Schema validation

`Validate` runs a suite of checks and returns a structured report:

- **`DbCfgAlign`** — compares live DB columns vs. config-defined fields, checks `db_type` (system `bdus_*` tables and the `chrono_*` fuzzy-date columns are skipped: BraDypUS seeds them) and that every table has `id` and every data table (not a plugin; a view only when writable) has `creator`, as column and as configured field (`cfgCoreFields()`).
- **`SystemTables`** — verifies all required `bdus_*` tables exist.
- **`Filesystem`** — checks runtime directories exist and are writable.
- **`DumpExists`** — verifies at least one backup exists.
- **`Info`** — collects app metadata for display.

Called by `Bdus\Controllers\Config` (validation report and fixes).

---

## `DB\System\Snapshot` and `DB\Verify\MigrationVerifier`

Two helpers used by the v4 → v5 **major upgrade**:

- `Snapshot` takes a pre-upgrade copy of the project directory (a tar.gz of
  everything except `files/`, `cache/`, `backups/`, `export/`, and a raw copy of
  the SQLite file) into `projects/{app}/backups/`, so a failed upgrade can be
  rolled back by extracting the archive over the project.
- `MigrationVerifier` runs read-only integrity checks after the upgrade
  (`pass | warn | fail | skip` per check) against that baseline, e.g. row counts.

---

## `DB\LogDBHandler` — Monolog → DB

A custom Monolog handler that writes log records to `bdus_log`.
Used in production (debug mode off) so logs are visible in the admin UI.
In debug mode (`BRADYPUS_DEBUG=1`) logging falls back to `logs/error.log`.

---

## Config file location history

The `config.json` location evolved across major versions. `DB\DB` probes
candidates newest-first for backward compatibility:

| Version | Location |
|---|---|
| v5 (post-M018) | `projects/{app}/config.json` |
| v4 (post-M016) | `projects/{app}/cfg/config.json` |
| v4 (legacy) | `projects/{app}/cfg/app_data.json` |

See [DB migrations](./migrations) for the full migration history.
