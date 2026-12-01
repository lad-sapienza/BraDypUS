---
title: Customisable dashboard (plan)
---

# Customisable dashboard: plan <Badge type="tip" text="implemented in v5.33.0 — delete this file at release" />

Design agreed 2026-12-01; **implemented** (see the notes below for what differs from this plan). Today `HomeView.vue` shows an admin-editable
Markdown welcome text plus a static grid of module cards. This plan makes the dashboard a
list of **blocks** configured per project, per [group](./groups-permissions) and per user.

::: tip Naming
The word *widget* is already taken by the [field Widget API](./widget-api). Dashboard
elements are called **blocks** everywhere (table, API, UI, i18n keys).
:::

## 1. Goals and non-goals

Goals: pin saved queries and saved charts on the home page; give a team (a group) its own
starting page; let each user add personal blocks; keep today's dashboard for anyone who
configures nothing.

Out of scope for the first release:

- blocks made of free code or HTML (XSS and maintenance);
- sharing a dashboard between projects (blocks reference ids, which differ per project);
- notifications and alerts (a counter with a colour threshold is enough);
- a free-form drag grid (a sortable list is enough).

## 2. Model

One table, `bdus_dashboard_blocks` (system table, new migration **M064**, structure file
`DB/System/Structure/dashboard_blocks.json`):

| column | notes |
|---|---|
| `id` | pk |
| `scope` | `project` \| `group` \| `user` |
| `owner_id` | group id or user id; `NULL` for `project` |
| `type` | see §3 |
| `config` | JSON, shape depends on `type` |
| `position` | integer, order inside the scope |
| `lock` | `locked` \| `hideable` (only meaningful for `project`/`group`; users may hide or reorder `hideable` blocks, never `locked` ones) |
| `last_ms`, `last_run` | duration of the last evaluation, for the "slow" badge (§5) |
| `created_by`, `created_at` | audit |

A block that *points at* a saved object stores a **reference** (`query_id` / `chart_id`),
never a copy: editing the query updates the dashboard. If the object is deleted the block
renders "no longer available" (admins see an edit/remove action), it never errors.

### Composition for one user

1. `project` blocks, by `position`;
2. then the blocks of **every group the user belongs to** (union; a user may be in several),
   by group then `position`; two blocks pointing at the same object appear once;
3. then the user's own blocks.

The user's own settings (hidden blocks, own order of `hideable` blocks) live in
`bdus_dashboard_blocks` as `scope=user` rows of type `override`, so no second table is
needed. A fresh install, or an app with no rows, gets the **default project blocks** (§4)
and looks exactly like today.

## 3. Block types (first release)

| `type` | shows | `config` |
|---|---|---|
| `query_list` | first N rows of a saved query, compact table; click opens the Data view with that query | `query_id`, `limit` (≤ 20), `columns` (optional) |
| `query_count` | one number from a saved query; optional colour threshold (`warn_above`, `danger_above`) | `query_id`, `thresholds` |
| `chart` | a saved chart, rendered inline | `chart_id` |
| `recent_activity` | latest changed records from the history | `scope` (`mine` \| `all`), `limit`, `tables` (optional) |
| `text` | Markdown (generalises the current welcome text) | `markdown` |
| `link` | shortcut: module, "new record in table X", "open map on layer Y"; the current module cards become pre-configured `link` blocks | `target` (reuse the command-palette command ids) |

Later, as new `type` values and **without migrations**: mini map (GeoFace layer + filter),
data-quality presets (empty mandatory fields, unresolved vocabulary, orphan files),
project status for admins (last backup, version, pending migrations), Zotero, chrono
timeline, pinned single records.

## 4. Defaults and compatibility

- The default project dashboard is generated, not stored: `text` (welcome content) followed
  by one `link` block per module card today. The first time an admin edits it, the rows are
  materialised. The existing `GET/PUT /api/welcome` keeps working and maps to the first
  `text` block of scope `project`.
- An admin can hide any default card, which is what makes "pre-configured blocks" work.
- No behaviour change for apps that never open the editor.

## 5. Permissions and cost

- **Every block is evaluated with the *viewer's* permissions**, never the author's. A block
  on a table the viewer cannot read is dropped silently (no error, no empty frame). Counts
  and rows go through the normal query path, so UAC, group rules, table locks and blocks
  (#78) apply unchanged.
- Who can edit what: super admin/admin edit `project`; `group` blocks are edited by admins
  (a group manager role is not part of this plan); any user who may *enter* edits their own
  `user` blocks. Referencing a saved query or chart the user cannot see is refused.
- **Limit**: at most 12 blocks per scope, 30 evaluated per user (settings constant, one
  place). Over the limit the editor refuses; the viewer shows the first 30.
- **Cost**: each block is one request, issued in parallel by the app, so a slow block never
  holds the others. `query_count` results are cached for a short TTL (value to be chosen
  when measured on the PAThs database, not guessed now). The server records `last_ms`; the
  editor shows a **slow** badge above ~1 s and the docs push towards cheap queries
  (indexed fields, no wide OR/cross-table filters).

## 6. API

All under `/api/dashboard`, all in OpenAPI (`OpenApiParityTest` enforces it):

- `GET /api/dashboard`: the composed list for the current user (types and config, no data);
- `GET /api/dashboard/blocks/{id}/data`: evaluates one block (separate so blocks load
  independently and fail independently);
- `POST /api/dashboard/blocks`, `PUT …/{id}`, `DELETE …/{id}`, `PUT /api/dashboard/order`
  (scope + ordered ids).

Not exposed through MCP: the dashboard is presentation, the assistant has no use for it,
and the saved objects it points at are reachable anyway. No entry in `llms.txt`,
`evaluate.md` or the bootstrap skill in the first release (revisit if bootstrap should seed
a project's dashboard).

## 7. Frontend

- `HomeView.vue` renders the composed list; `DashboardBlock.vue` dispatches on `type`;
  one small component per type.
- Edit mode on the home page (button for admins; for users: "Customise"). A sortable list
  (the project already ships a sortable component) plus an add/edit modal per type; no
  free grid.
- Reuse: `ChartsView` rendering for `chart`, the Data view query runner for `query_*`,
  the command-palette registry for `link`.
- i18n: all strings in the existing locale files (`dashboard_*` / `block_*` keys).

## 8. Backup, restore, upgrade

- The table is a system table: it must be in the snapshot and in restore, with a test.
  References are by id, so restoring into the same project is safe; moving to another
  project is out of scope (§1).
- M064 creates the table only; the dashboard is generated until someone edits it (§4),
  so the migration needs no data step. Add the structure file to the upgrade checks.

## 9. Tests (per write path, with mutation check)

- PHPUnit: composition (project → groups → user, duplicates, several groups); permission
  filtering (viewer cannot read the table → block absent; referenced query not visible →
  save refused); limits; locked vs hideable; deleted query/chart → "unavailable" payload;
  `last_ms` recorded.
- hurl: new phase for CRUD + order + data, run on **sqlite, mysql and pgsql**
  (`test.sh --unit --db=…` for PHPUnit; `--setup --tests` does not run it).
- Frontend: block dispatch and the empty/unavailable states.

## 10. Docs and release checklist

- User guide page (`guide/usage/dashboard.md`) with real screenshots; `dev/` page folded
  into [database](./database) and [frontend](./frontend) when implemented; entry in
  `index.md` and the sidebar.
- OpenAPI, CHANGELOG, migrations list (`dev/migrations.md`), seed: the demo app gets a few
  blocks (project: counter + chart; one group block) following the "richest records" rule.
- Check `bump-version.sh` prompts as usual (feature → minor release).

## 11. Open points

1. Short TTL for `query_count`: pick after measuring on a large database.
2. Exact `link` targets in v1 (start from the command-palette ids that need no argument,
   then "new record in table").
3. Whether `recent_activity` needs its own index on the history table (measure first).
4. A group-manager role for editing group blocks: deliberately not now.

## 12. Suggested build order

1. M064, `Dashboard` controller + composition + permission filtering + tests, empty UI.
2. `text`, `link`, default generation, replace the current Home grid (no visible change).
3. `query_count`, `query_list`, `chart`.
4. Edit mode (project, then group, then user), order, limits, slow badge.
5. `recent_activity`; docs, seed, screenshots; release.

## 13. Implementation notes (differences from the plan)

- Column `lock` is `lock_mode` (LOCK is reserved in MySQL).
- The limit is **20** blocks per scope, not 12: the materialised defaults are already 10 rows.
- Saved-query `fast` searches, filters and SQL expert searches are all supported by `query_*` blocks.
- Edit mode uses move up/down buttons, not drag and drop.
- The generated default blocks cannot be hidden or reordered by a non-administrator until the project is edited.
- `link` targets are a fixed module list (`Dashboard\Blocks::MODULES`) plus "new record in table X", not the
  command-palette registry.
- Not done: the short TTL cache for `query_count` (open point 1), an index on the history table (open point 3),
  user-guide screenshots, demo seed blocks.
