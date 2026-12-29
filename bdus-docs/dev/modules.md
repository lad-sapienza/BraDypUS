---
title: Controllers
---

# Controllers

In v5 each controller lives in `controllers/{Name}.php` and defines a
PSR-4 class `Bdus\Controllers\{Name}` that extends `\Bdus\Controller`.
The router (`Bdus\Router`) maps REST routes to controller::method pairs;
Composer's autoloader resolves the class.

26 controllers are currently active. They are grouped below by function.

---

## Authentication & session

### `login` — Authentication
`POST /api/auth/login` · `GET /api/auth/apps` · `GET /api/auth/refresh` · `GET /api/auth/logout`

Handles password login, JWT issue, token refresh, and logout.
`listApps()` returns the list of available applications including their
configured OAuth providers.

### `oauth` — OAuth2 / SSO
`GET /api/auth/oauth/{provider}/redirect` · `GET /api/auth/oauth/{provider}/callback`

Authorization Code flow for Google and ORCID.
See [OAuth2 / SSO](./oauth) for the full documentation.

### `confirm_super_adm_pwd` — Password confirmation
`POST /api/admin/check-password`

Used by the frontend to re-confirm the super-admin password before
destructive schema operations.

---

## Data — core CRUD

### `record` — Record management
`GET/POST/DELETE /api/record/{tb}/{id}` · `GET /api/records/{tb}` · and many sub-resources

The most important module. Handles:
- Fetching single records and paginated lists
- Creating, updating, deleting records
- File upload (`POST /api/record/{tb}/{id}/file`)
- File link-existing (`POST /api/record/{tb}/{id}/link-file`) — attaches an already-uploaded file to a record without re-uploading
- File unlink (`DELETE /api/file-link/{linkId}`) — removes the junction row only; file is preserved
- File permanent delete (`DELETE /api/file/{fileId}`)
- Stratigraphic relations (RS) — add / delete
- Manual links between records
- Record versions (history + restore)
- Export

Delegates all read logic to `Record\Read`, all write logic to `Record\Edit`.

### `search` — Search configuration
`GET /api/search/{tb}/config` · `GET /api/search/{tb}/values`

Returns the advanced search field configuration and the list of distinct
values for a given field (used for autocomplete / filter dropdowns).

### `search_replace` — Bulk find & replace
`GET /api/search-replace/tables` · `GET /api/search-replace/{tb}/fields` · `POST /api/search-replace`

`POST` runs in one transaction: it selects the rows `REPLACE()` really changes (compared byte by
byte), saves a version of each record (`saveSnapshot(..., strict: true)`; for a plugin table, of
the parent record), updates those ids and stamps the `auto` fields.

Super-admin-only bulk replace across a table column.

### `vocabularies` — Controlled vocabularies
`GET /api/vocabularies` · `POST /api/vocabularies` · `PATCH /api/vocabulary/{id}` · `DELETE /api/vocabulary/{id}` · `POST /api/vocabularies/sort`

Full CRUD + sort for vocabulary items used in `select`-type fields.

### `import` — Data import
`POST /api/import/data` · `POST /api/import/geojson` · `POST /api/import/photos` · previews

Imports records from CSV, GeoJSON, or bulk photo uploads.
Provides preview endpoints so the frontend can show a dry-run before committing.

---

## Data — reading & navigation

### `home` — Table list & migrations
`GET /api/tables` · `GET /api/migrations`

`listTables()` returns the ordered list of tables the current user can access.
`getMigrations()` returns the migration status (admin-only).

### `myHistory` — Navigation history
`GET /api/history`

Returns the recent record history for the current user (read from
`bdus_versions`), used by the frontend to populate the "Recent" dropdown.

### `saved_queries` — Saved searches
`GET/POST /api/saved-queries` · share / unshare / delete

Users can save and optionally share named search queries stored in
`bdus_queries`.

---

## Configuration & admin

### `config` — Application configuration (super-admin)
`GET/PUT /api/config/app` · `GET/POST/PUT/DELETE/PATCH /api/config/table/{tb}` · fields · relations · geoface · validation

The most complex module. Super-admin only. Manages:
- App-level properties (name, status, language, …)
- Table creation, renaming, deletion, sort order
- Field creation, renaming, deletion, property editing
- GeoFace map layer configuration
- Relation (cross-table link) management
- Schema validation and auto-fix

### `user` — User management (admin)
`GET/POST/DELETE /api/user`

Admin CRUD for `bdus_users`.

### `new_app` — Application wizard
`GET /api/new-app/status` · `POST /api/new-app`

Creates a brand-new BraDypUS application (DB + system tables + config).
`getStatus()` returns whether a fresh install is needed (no apps exist yet).
Delegates to `DB\System\CreateApp`.

### `free_sql` — Raw SQL (super-admin)
`POST /api/free-sql/verify` · `POST /api/free-sql/run`

Lets a super-admin run arbitrary SQL after re-confirming their password.
The verify step re-checks credentials; the run step executes the query.

---

### `db_actions` — Database functions as actions <Badge type="tip" text="v5.35.0" />
`GET|POST /api/config/db-actions` · `GET /api/config/db-actions/functions` · `PUT|DELETE /api/config/db-action/{id}` (super admin) ·
`GET /api/db-actions?tb=` · `GET /api/db-actions/log` · `POST /api/db-action/{id}/preview|run` (admin)

`Bdus\Controllers\DbActions` over `lib/DbAction/`: `FunctionCatalog` reads the usable functions from
the database catalogue, `Registry` stores the registrations (only what is registered can run),
`Params` types the user's values, `Selection` turns a search payload into ids (strictly: what it
does not understand is refused, never read as "everything"), `Runner` calls the function in one
transaction and versions what changed (`saveSnapshot(..., strict: true)`). In the SPA:
`DbActionsPanel.vue`, `components/dbactions/`. See the [user guide](/guide/setup/database-actions)
and the [internals](./database-actions).

---

## Visualisation & analysis

### `chart` — Charts
`GET/POST /api/charts` · `GET/POST /api/chart/data` · share / unshare / delete

Manages user-defined charts stored in `bdus_charts`.
`getData()` executes the chart query and returns the result set for the
frontend chart library.

### `geoface` — Geospatial / GeoFace
`GET /api/geoface` · `POST/PUT/DELETE /api/geoface/feature`

Reads and writes geospatial features (GeoJSON) linked to records.
`getGeoJson()` returns a FeatureCollection for the current table + filters.

---

## Presentation

### `frontpage_editor` — Welcome page
`GET /api/welcome` · `PUT /api/welcome`

Reads and writes the Markdown/HTML welcome page shown on the dashboard
(stored in `bdus_cfg_app.welcome`).

### `templates` — Print templates
`GET/POST/DELETE /api/template/{tb}/{name}` · list endpoints

CRUD for Twig-based print templates stored in `bdus_cfg_templates`.
Templates control how a record looks when printed / exported to PDF.

### `widget` — Embeddable widgets
`GET /api/widgets` · `GET /api/widget/{name}`

Lists and serves public, read-only data widgets.
See [Widget API](./widget-api) for the full documentation.

---

## System utilities

### `api` — API key management
`GET/POST /api/api-keys` · edit / disable / enable / revoke / delete

Admin CRUD for `bdus_api_keys`. Keys are stored as SHA-256 hashes;
the plain-text key is shown only once at creation. A key may belong to a user (`user_id`) and be `read_only`.

### `backup` — Database backups
`GET/POST /api/backups` · download / restore / delete

Admin operations on DB dump files in `projects/{app}/backups/`.

### `debug` — Logs
`GET /api/logs` · `POST /api/logs/purge`

Admin access to `bdus_log` entries.

### `info` — Version & app info
`GET /api/info` · `GET /api/info/app`

`getInfo()` returns the BraDypUS version (public, no auth).
`getAppInfo()` returns extended app info (authenticated).

### `file` — File management & sort

| Method | Path | Action |
|---|---|---|
| `GET` | `/api/files` | Lookup of files by `search` / `ids` (picker, drawer, preview). The files table itself is listed through `POST /api/records/bdus_files` (`File\RowExtras`, virtual `links` filter in `JsonFilter`) |
| `PATCH` | `/api/file/{fileId}` | Update file metadata (description, keywords, attribution, public) |
| `POST` | `/api/file/{fileId}/replace` | Replace the file binary, keep metadata |
| `POST` | `/api/files/sort` | Update display order of files attached to a record |
| `GET` | `/api/file/{preset}/{uuid}.{ext}` | **Public.** Addressed by the file's `uuid` (the integer id answers 404). Derived (resized) version of an image, generated on first request and cached; plain 404 on any failure |

File upload (`POST /api/record/{tb}/{id}/file`), link-existing
(`POST /api/record/{tb}/{id}/link-file`), unlink (`DELETE /api/file-link/{linkId}`),
and permanent delete (`DELETE /api/file/{fileId}`) are handled by `Record`.

### `zotero` — Zotero integration
`GET/POST/DELETE /api/zotero/lib` · `GET /api/zotero/search` · link / sync endpoints

Manages connections to Zotero libraries and citation links between records
and Zotero items. Libraries are stored in `bdus_zotero_libs`; links in
`bdus_zotero_links`. See [Zotero integration](./zotero).

### `pleiades` — Pleiades gazetteer integration
`GET /api/pleiades/search?q=` · `GET /api/pleiades/place/{id}`

Server-side proxy to the public [Pleiades](https://pleiades.stoa.org) API —
`search()` wraps `search_rss` (RSS 1.0 / RDF, no coordinates in results),
`getPlace()` wraps `places/{id}/json` (full record, including `reprPoint`).
No local persistence of its own: the linking record's `pleiades_*` columns
are written through the normal `record` save path like any other field, and
the geometry it attaches goes through the existing `geoface` endpoints —
see [Pleiades](/guide/system-plugins/pleiades). Both methods require `edit`
privilege (same threshold as Zotero's own search proxy).

---

## Controller file structure

A typical controller (v5):

```
controllers/
└── Vocabularies.php   ← class Bdus\Controllers\Vocabularies extends \Bdus\Controller
```

All methods of a controller live in one file — no sub-files, no separate
service classes (those belong in `lib/`).

---

## Adding a controller

See [Adding a new endpoint](./architecture#adding-a-new-endpoint).
