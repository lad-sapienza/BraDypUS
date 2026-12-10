---
title: Database actions (plan)
---

# Database actions: plan <Badge type="tip" text="implemented, v5.35.0" />

An administrator writes functions in the application's database and **registers** them in
BraDypUS. BraDypUS offers each one as a button (on a record, or on the results of a search)
and as an API call. The logic stays in the function; BraDypUS only calls it.

Origin: EDR request 38 (2026-12-10). Nothing similar exists in 5.34.1.

This page keeps the design and the measurements. How to use the feature is in the
[user guide](/guide/setup/database-actions). Phase 0 (`--routines` in the MySQL backup, with a restore
through the `mysql` client: `DB\MysqlDump`) was done last.

## 1. Decisions

| Topic | Decision |
|---|---|
| Who runs actions (v1) | Admin (10) and super admin (1). Each action states its minimum level, default admin |
| Who registers them | Super admin |
| API keys, MCP | No |
| Engines (v1) | PostgreSQL and MariaDB/MySQL. SQLite: feature hidden, API answers `engine_not_supported` |
| Kinds | `record` (one id) and `group` (the ids of a search). An action appears in one place only |

Since admins ignore group rules and record locks, v1 has **no per-record permission check**.
`frozen` blocks actions for everybody, super admin included; `off` leaves them to the super admin.
(`Authorization::can('super_admin')` is true on a frozen app, so `frozen` is tested explicitly.)

## 2. Verified behaviour of the databases

Tried on 2026-12-10 with `postgres:16-alpine` and `mariadb:11` (binary log on).

| Behaviour | PostgreSQL | MariaDB |
|---|---|---|
| `COMMIT` inside a function | refused when called | refused when created |
| Error raised by the function | statement fails, message readable | same (`SIGNAL SQLSTATE '45000'`) |
| Time limit on a function that writes | `SET LOCAL statement_timeout` works | `max_statement_time` works |
| Signature from the catalogue | `pg_proc` | `information_schema.parameters`; `JSON` shows as `longtext` |
| Creating the function as the app's DB user | works | error 1418 with the binary log on, until the DBA sets `log_bin_trust_function_creators=1` (or the function is declared `READS SQL DATA`/`DETERMINISTIC`) |
| Default dump includes functions | yes (documented default, not tried) | **no** (needs `--routines`) |

**Not verified:** Oracle MySQL (its `max_execution_time` is documented for read-only `SELECT`
only, so the time limit probably does not apply there), timings on large groups.

## 3. Function contract

Three arguments, one JSON object back. Procedures are not accepted: only functions guarantee
that the whole call is one transaction.

| | PostgreSQL | MariaDB |
|---|---|---|
| record | `(p_id bigint, p_params jsonb, p_caller jsonb) returns jsonb` | `(p_id bigint, p_params json, p_caller json) returns json` |
| group | `(p_ids bigint[], p_params jsonb, p_caller jsonb) returns jsonb` | `(p_ids json, p_params json, p_caller json) returns json` |

* `p_params`: `{ "<name>": value }`, already validated and typed.
* `p_caller`: `{ "id", "name", "email", "level", "groups": [ids], "app", "action" }`. It is
  what BraDypUS says; a function called from `psql` can be told anything.
* Return: `{ "message": "text shown to the user" }`, optional. A failure is an **error**
  (`RAISE` / `SIGNAL`), never a field of the result: that is what rolls everything back.
* The function lives in the application's schema.

### PostgreSQL, group action: assign records to a user

```sql
create function assign_to(p_ids bigint[], p_params jsonb, p_caller jsonb)
returns jsonb language plpgsql as $$
begin
  update inscriptions set owner = (p_params->>'user')::int where id = any(p_ids);
  return jsonb_build_object('message', 'Assigned');
end $$;
```

### PostgreSQL, record action: copy fields from a reference version

```sql
create function revert_to_published(p_id bigint, p_params jsonb, p_caller jsonb)
returns jsonb language plpgsql as $$
begin
  update inscriptions i set text_epigraphic = p.text_epigraphic, language = p.language
    from inscriptions_published p
   where p.id = i.id and i.id = p_id;
  if not found then
    raise exception 'Record % has no published version', p_id;
  end if;
  return jsonb_build_object('message', 'Fields restored');
end $$;
```

### MariaDB, group action

```sql
create function assign_to(p_ids json, p_params json, p_caller json)
returns json modifies sql data
begin
  update inscriptions i
    join json_table(p_ids, '$[*]' columns (id bigint path '$')) as picked on picked.id = i.id
     set i.owner = json_value(p_params, '$.user');
  return json_object('message', 'Assigned');
end
```

Join the ids with `JSON_TABLE`, never `JSON_CONTAINS(p_ids, …)` per row: that grows with the
square of the number of records (18 s against 0.04 s on 20 000).

## 4. Registry and log

Migration `M066_create_db_actions` (`M065` is taken by the LAP branch) creates two system tables.

`bdus_db_actions`: `id`, `fn` (function name), `label`, `description`, `tb`, `scope`
(`record`|`group`), `min_level`, `params` (JSON), `max_records`, `timeout_s`, `enabled`,
`position`. Unique on (`fn`, `tb`, `scope`).

`bdus_db_action_log`: `id`, `action_id`, `fn`, `tb`, `userid`, `time`, `params`, `ids`
(JSON), `n_records`, `n_changed`, `status`, `message`, `duration_ms`. Failures are logged too,
after the rollback. A separate table, not `bdus_log`, so it can be listed and filtered.

Parameter definition: `{ name, label, type, required, options? }`, with types `text`,
`number`, `boolean`, `date`, `select` (fixed options), `user` (chosen by name, passed as id),
`vocabulary`.

Limits: application defaults of **500 records** and **30 s**, each action may override them, up
to 20 000 records and 600 s.

Measured on 2026-12-10 (local containers; one short text field and one plugin row per record;
every record changed):

| Records | PostgreSQL 16 | MariaDB 11 | PHP peak memory |
|---|---|---|---|
| 500 | 0.09 s | 0.08 s | 44 MB |
| 5 000 | 1.0 s | 1.8 s | 66 MB |
| 20 000 | 4.5 s | 21 s (about 18 s of it the slow function above) | 140 MB |

Memory is why the ceiling is 20 000: the image's PHP stops at 256 MB.

**Alternative:** keep registrations inside the table configuration. Rejected: they would
travel with DBML, which cannot carry the functions, and the log needs a table anyway.

## 5. Running an action

1. Check: engine, not an API key, level, app status, action enabled, signature still right.
2. Validate parameters.
3. Resolve the ids. For a group, the server receives **the same search payload as the record
   list** and returns every match, not only the visible page. It is read by its own strict class
   (`DbAction\Selection`), not by the list's code: the list answers the whole table to what it
   does not understand, an action has to refuse it.
4. Refuse if there are none, more than the limit, or a number different from
   `expected_count` (what the user confirmed).
5. Set the time limit and open a transaction. `SELECT … FOR UPDATE` on the target rows.
6. Read the records (core + plugin rows).
7. Call the function. Names come from the registry **and** are matched against the catalogue,
   then quoted; ids and parameters are bound, never concatenated.
8. Read the records again. For each one that **changed** (or disappeared): save the earlier
   state in `bdus_versions` (`update` / `delete`) and set `updated_at` / `updated_by` where
   the table has them.
9. Commit. Any failure, including a version that cannot be saved, rolls everything back
   (today `saveSnapshot()` only logs its own failure: actions need a strict variant).
10. Restore the time limit, write the log.

**What history does not see:** changes the function makes to other tables, to records
outside the selection, to files, links, relations or geometries, and records it creates. The
settings page and the guide must say so. "Records changed" counts the selected records only.

**Alternative:** version every selected record before the call. Simpler, but fills history
with identical versions and cannot say how many records changed.

**Not proposed:** background jobs. A call over the web server's timeout is a call over the
action's limit.

## 6. API

| Route | Level | |
|---|---|---|
| `GET /api/db-actions?tb=` | admin | actions the user can run now |
| `POST /api/db-action/{id}/preview` | admin | group: `{ search }` → `{ count, max_records }` |
| `POST /api/db-action/{id}/run` | admin | `{ id }`, or `{ search, expected_count }`; `params` |
| `GET /api/db-actions/log` | admin | the log, paginated |
| `GET /api/config/db-actions` | super admin | all registrations, each with `ok` / `function_missing` / `bad_signature` |
| `GET /api/config/db-actions/functions` | super admin | database functions with a usable signature |
| `POST /api/config/db-actions`, `PUT` / `DELETE /api/config/db-action/{id}` | super admin | |

Outcome codes: success (with `n_changed` and the function's message), `function_missing`,
`bad_signature`, `db_action_function_error` (message), `db_action_timeout`, `too_many_records`,
`count_changed`.

## 7. Interface

Every parameter of an action has its field in the interface, in both places:

* **registration** (super admin): an editor to add, order and remove parameters (name, label,
  type, required, the options of a `select`, the vocabulary);
* **run dialog** (admin): one input per parameter, of the matching kind (text, number, switch,
  date picker, menu, user chosen by name, vocabulary term).

* **Record view** (not in edit mode): an *Actions* menu.
* **Data view**: an *Actions* button on the results, beside export.
* A dialog with the parameters, the number of records and a confirmation.
* **Configuration → Database actions**: list with status, form with a menu of the functions
  found, and the contract with a template to copy.

## 8. Renames, deletions, export, backup

* A function renamed or dropped: the registration stays, marked `function_missing`, and its
  button is not shown. Nothing is deleted automatically.
* A table renamed or deleted from the configuration: registrations follow it, or go with it.
* Configuration export (DBML): registrations are not included.
* Backup: both tables are in it. Functions are in the `pg_dump`; on MariaDB/MySQL only once
  the backup passes `--routines` (**a separate fix, to be done first**).
* Cross-engine snapshot: registrations travel, functions do not and must be rewritten.

## 9. Overlaps

* **Search and replace** changes one field with a fixed rule over a whole table. Little
  overlap. (It also saves no versions: separate fix.)
* **Bulk update** (request 37) would cover "assign to a user" without any SQL, on SQLite too.
  Actions are for project logic that a field-and-value form cannot express.

## 10. Groups, later

Add `bdus_group_actions (group_id, action_id)` and let a user run an action when the level
*or* a group allows it. With group users, step 4 also checks `mayChange('update', …)` on
every selected record and refuses the whole call if one fails; locked records count as
failing. What the function does beyond the selected records stays outside any check, and the
group editor must say it. Medium cost; no change to the contract, the registry or the routes.

## 11. Phases

Each ends with tests green on PostgreSQL and MariaDB (and SQLite for the refusals).

| Phase | Content | Size |
|---|---|---|
| 0 | `--routines` in the MySQL backup | S |
| 1 | Tables, migration, catalogue reading, registry API (super admin) | M |
| 2 | Record action: run, strict versions, log, time limit | M |
| 3 | Group action: shared search builder, preview, count check, batched snapshot, timing on 100 / 500 / 5 000 records | M/L |
| 4 | Interface: record, results, settings; translations | M/L |
| 5 | Documentation: guide, API reference and OpenAPI, developer pages, `llms.txt`, changelog | S/M |

Tests: PHPUnit for authorisation, frozen/off, API key, missing or wrong function, rollback on
error and timeout, versions and restore after an action, limits, count mismatch; a hurl file
for the routes.

Release: a minor version.
