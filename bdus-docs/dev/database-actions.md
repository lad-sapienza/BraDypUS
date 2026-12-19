---
title: Database actions (internals)
---

# Database actions: internals <Badge type="tip" text="v5.35.0" />

How the feature works and why. Use and the function contract are in the
[user guide](/guide/setup/database-actions). Code: `lib/DbAction/`, controller `DbActions`,
tables `bdus_db_actions` and `bdus_db_action_log` (M066, [migrations](./migrations)).

## Decisions

- **Who:** an administrator (10) or a super administrator runs an action; each action states its
  minimum level. Only a super administrator registers them. API keys and MCP cannot run actions.
- **Engines:** PostgreSQL and MariaDB/MySQL. On SQLite the feature is hidden and the API answers
  `engine_not_supported`.
- **Functions, not procedures:** only a function guarantees that the whole call is one transaction.
  It receives `(id or ids, params, caller)` and returns JSON; a failure is an **error** (`RAISE` /
  `SIGNAL`), never a field of the result, because that is what rolls everything back.
- **No per-record permission check:** administrators ignore group rules and record locks. `frozen`
  blocks actions for everybody, the super administrator included (`Authorization::can('super_admin')`
  is true on a frozen app, so `frozen` is tested explicitly); `off` leaves them to the super
  administrator.
- **Registrations are not in the table configuration**: they would travel with DBML, which cannot carry
  the functions, and the log needs a table anyway.
- **No background jobs:** a call longer than the web server's timeout is a call over the action's limit.

## What was verified on the databases

Tried with `postgres:16` and `mariadb:11` (binary log on). `COMMIT` inside a function is refused (when
called on PostgreSQL, when created on MariaDB). An error raised by the function reaches the user with its
message. A time limit works (`SET LOCAL statement_timeout`; `max_statement_time`). The signature is read
from `pg_proc`, or from `information_schema.parameters` (where `JSON` shows as `longtext`). On MariaDB,
creating a function as the application's user fails with error 1418 while the binary log is on, until
`log_bin_trust_function_creators=1` is set or the function is declared `READS SQL DATA` /
`DETERMINISTIC`. A default dump includes functions on PostgreSQL but **not** on MariaDB (it needs
`--routines`: `DB\MysqlDump` does it). Not verified: Oracle MySQL (its `max_execution_time` probably does
not apply to writes) and timings on large groups.

Join the ids with `JSON_TABLE`, never `JSON_CONTAINS(p_ids, …)` per row: it grows with the square of the
number of records (18 s against 0.04 s on 20 000).

## Running an action

1. Check engine, not an API key, level, app status, action enabled, signature still right.
2. Validate the parameters.
3. Resolve the ids. For a group the server receives **the same search payload as the record list** and
   takes every match, not only the visible page. `DbAction\Selection` reads it strictly: the list answers
   the whole table to what it does not understand, an action has to refuse it.
4. Refuse if there are none, more than the limit, or a number different from `expected_count` (what the
   user confirmed).
5. Set the time limit, open a transaction, `SELECT … FOR UPDATE` the target rows.
6. Read the records (core and plugin rows), call the function (names from the registry **and** matched
   against the catalogue, then quoted; ids and parameters bound), read them again.
7. For each record that changed or disappeared: save the earlier state in `bdus_versions` and set
   `updated_at` / `updated_by` where the table has them. Any failure, including a version that cannot be
   saved, rolls everything back (a strict variant of `saveSnapshot()`).
8. Commit, restore the time limit, write the log (failures too, after the rollback).

Versioning only the records that changed, instead of every selected one, keeps history free of identical
versions and gives the count of records changed. History does **not** see what the function does to other
tables, to records outside the selection, to files, links, relations or geometries, or records it
creates; the guide says so.

Limits: 500 records and 30 s by default, an action may raise them to 20 000 and 600 s. Memory is why:
20 000 records peak at 140 MB and the image's PHP stops at 256 MB. Measured: 5 000 records in 1 to 2 s.

## Renames, deletions, export, backup

A function renamed or dropped leaves its registration, marked `function_missing`, without a button.
Registrations follow the renaming or deletion of their table. They are not in DBML. Both tables are in the
backup; functions are in the dump (on MariaDB/MySQL through `--routines`). A cross-engine snapshot carries
the registrations, not the functions.

## Not done

- **Groups:** a user could run an action when the level *or* a group allows it
  (`bdus_group_actions`). Then the run must also check `mayChange('update', …)` on every selected record
  and refuse the whole call if one fails (locked records count as failing); what the function does beyond
  the selection would stay outside any check. No change to the contract, registry or routes.
- **Bulk update** (a form that sets a field on the found records, without SQL, on SQLite too) would cover
  simple cases. Actions are for project logic a field-and-value form cannot express.
